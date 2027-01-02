<?php

namespace App\Services;

use App\Models\Driver;
use App\Models\DriverDocument;
use App\Models\DriverRegistrationToken;
use App\Models\DriverUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Private document storage for driver registration and approval.
 *
 * Temporary uploads live in storage/app/private/driver-registration/temp/{registrationId}
 * and are owned by a verified registration session. On admin approval they are
 * promoted into storage/app/private/assets/driver/image/{driverId}/images using
 * canonical filenames, with thumbnails for images and full DB metadata.
 *
 * Identity and licence documents are never written to the public disk and are
 * only served by authenticated, authorized API endpoints.
 */
class DriverDocumentStorageService
{
    public const DISK = 'local';

    public const MAX_ORIGINAL_BYTES = 5 * 1024 * 1024; // 5 MB

    public const TEMP_ROOT = 'assets/driver/temp';

    public const PERMANENT_ROOT = 'assets/driver/image';

    /** category => [column, canonicalBase, canonicalExt, isPrivate, thumbnail] */
    public const CATEGORIES = [
        'profileImage' => ['avatar_url', 'profile', 'webp', false, true],
        'nationalIdFrontImage' => ['national_id_front_image', 'national_id_front', 'jpg', true, true],
        'nationalIdBackImage' => ['national_id_back_image', 'national_id_back', 'jpg', true, true],
        'driverLicenseImage' => ['driver_license_image', 'driving_license_front', 'jpg', true, true],
        'driverLicenseBackImage' => ['driver_license_back_image', 'driving_license_back', 'jpg', true, true],
        'libreImage' => ['libre_image', 'vehicle_registration', 'pdf', true, false],
        'insuranceImage' => ['insurance_image', 'insurance', 'jpg', true, true],
        'carImage' => ['car_image', 'vehicle', 'webp', false, true],
    ];

    public const DOC_TYPES = [
        'profileImage' => 'profile_photo',
        'nationalIdFrontImage' => 'national_id_front',
        'nationalIdBackImage' => 'national_id_back',
        'driverLicenseImage' => 'driving_license_front',
        'driverLicenseBackImage' => 'driving_license_back',
        'libreImage' => 'vehicle_registration',
        'insuranceImage' => 'insurance',
        'carImage' => 'vehicle_photo',
    ];

    private const MAGIC = [
        'jpeg' => "\xFF\xD8\xFF",
        'png' => "\x89PNG\r\n\x1a\n",
        'webp' => 'RIFF',
        'pdf' => '%PDF-',
    ];

    private const EXT_TO_TYPE = [
        'jpg' => 'jpeg',
        'jpeg' => 'jpeg',
        'png' => 'png',
        'webp' => 'webp',
        'pdf' => 'pdf',
    ];

    /**
     * Verifies the uploaded bytes, compresses images where useful (PDFs are
     * never modified) and stores the processed file in the private temp folder
     * belonging to the registration session.
     *
     * @return array{upload: DriverUpload, originalBytes: int, compressed: bool}
     */
    public function storeTemp(
        UploadedFile $file,
        string $category,
        string $registrationId,
        string $tokenHash,
        ?string $ownerDriverId = null,
    ): array {
        if (! isset(self::CATEGORIES[$category])) {
            abort(422, 'Unsupported document category.');
        }

        $originalBytes = $file->getSize() ?: 0;
        if ($originalBytes <= 0 || $originalBytes > self::MAX_ORIGINAL_BYTES) {
            abort(422, 'File must be between 1 byte and 5 MB.');
        }

        $raw = file_get_contents($file->getRealPath());
        if ($raw === false || $raw === '') {
            abort(422, 'Uploaded file is empty or unreadable.');
        }

        $detected = $this->detectType($raw);
        if ($detected === null) {
            abort(422, 'Unsupported or invalid file content. Use JPG, PNG, WebP or PDF.');
        }

        $ext = strtolower((string) $file->getClientOriginalExtension());
        $expectedType = self::EXT_TO_TYPE[$ext] ?? null;
        if ($expectedType === null) {
            abort(422, 'Unsupported file extension. Use JPG, JPEG, PNG, WebP or PDF.');
        }
        if ($expectedType !== $detected) {
            abort(422, 'File extension does not match its actual content.');
        }

        $declaredMime = strtolower((string) $file->getMimeType());
        $allowedMime = $detected === 'pdf' ? 'application/pdf' : 'image/'.$detected;
        if ($declaredMime !== $allowedMime && ! ($detected === 'jpeg' && $declaredMime === 'image/jpg')) {
            abort(422, 'File MIME type does not match its actual content.');
        }

        $targetFormat = self::CATEGORIES[$category][2] === 'webp' ? 'webp' : 'jpeg';
        $processed = $raw;
        $processedMime = $allowedMime;
        $processedExt = $ext;
        $compressed = false;

        if ($detected !== 'pdf') {
            [$processed, $processedMime, $processedExt, $compressed] = $this->processImage(
                $raw,
                $detected,
                $targetFormat,
                $category,
            );
        } else {
            // A PDF is stored byte-for-byte; never re-encode or truncate it.
            if (! str_contains(substr($raw, -4096), '%%EOF')) {
                abort(422, 'PDF appears corrupted or incomplete.');
            }
        }

        $uuid = (string) Str::uuid();
        $path = self::TEMP_ROOT.'/'.$registrationId.'/'.$category.'_'.$uuid.'.'.$processedExt;

        if (! Storage::disk(self::DISK)->put($path, $processed)) {
            throw new RuntimeException('Could not store temporary document.');
        }

        $upload = DriverUpload::create([
            'upload_uuid' => $uuid,
            'upload_token_hash' => $tokenHash,
            'registration_id' => $registrationId,
            'owner_driver_id' => $ownerDriverId,
            'category' => $category,
            'original_name' => Str::limit((string) $file->getClientOriginalName(), 240, ''),
            'mime_type' => $allowedMime,
            'file_size' => strlen($raw),
            'processed_mime_type' => $processedMime,
            'processed_size' => strlen($processed),
            'disk' => self::DISK,
            'path' => $path,
            'expires_at' => now()->addDay(),
        ]);

        return [
            'upload' => $upload,
            'originalBytes' => strlen($raw),
            'compressed' => $compressed,
        ];
    }

    public function detectType(string $raw): ?string
    {
        if (str_starts_with($raw, self::MAGIC['pdf'])) {
            return 'pdf';
        }
        foreach (['jpeg', 'png'] as $type) {
            if (str_starts_with($raw, self::MAGIC[$type])) {
                return $type;
            }
        }
        if (str_starts_with($raw, 'RIFF') && substr($raw, 8, 4) === 'WEBP') {
            return 'webp';
        }

        return null;
    }

    /**
     * @return array{0: string, 1: string, 2: string, 3: bool} [bytes, mime, ext, changed]
     */
    private function processImage(string $raw, string $type, string $targetFormat, string $category): array
    {
        $origMime = 'image/'.$type;
        $origExt = $type === 'jpeg' ? 'jpg' : $type;
        if (! function_exists('imagecreatefromstring')) {
            return [$raw, $origMime, $origExt, false];
        }

        $source = @imagecreatefromstring($raw);
        if ($source === false) {
            abort(422, 'Image content is corrupted or unreadable.');
        }

        $maxDim = in_array($category, ['nationalIdFrontImage', 'nationalIdBackImage', 'driverLicenseImage', 'driverLicenseBackImage'], true)
            ? 2000 : 1600;
        $width = imagesx($source);
        $height = imagesy($source);
        $needsResize = max($width, $height) > $maxDim;
        $needsConvert = ($targetFormat === 'webp' && $type !== 'webp')
            || ($targetFormat === 'jpeg' && $type !== 'jpeg');

        if (! $needsResize && ! $needsConvert) {
            imagedestroy($source);
            if ($type === 'webp' || function_exists('imagewebp')) {
                // Still attempt WebP/JPEG quality re-encode to reduce size.
            }

            return [$raw, $origMime, $origExt, false];
        }

        $scale = min(1, $maxDim / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        if ($canvas === false) {
            imagedestroy($source);
            return [$raw, $origMime, $origExt, false];
        }

        if ($targetFormat === 'webp' || $type === 'png' || $type === 'webp') {
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
            imagefilledrectangle($canvas, 0, 0, $newWidth, $newHeight, $transparent);
        } else {
            $white = imagecolorallocate($canvas, 255, 255, 255);
            imagefilledrectangle($canvas, 0, 0, $newWidth, $newHeight, $white);
        }

        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        $encoded = null;
        if ($targetFormat === 'webp' && function_exists('imagewebp')) {
            ob_start();
            imagewebp($canvas, null, 80);
            $encoded = ob_get_clean();
            $mime = 'image/webp';
            $ext = 'webp';
        } elseif (function_exists('imagejpeg')) {
            ob_start();
            imagejpeg($canvas, null, 82);
            $encoded = ob_get_clean();
            $mime = 'image/jpeg';
            $ext = 'jpg';
        }
        imagedestroy($canvas);
        imagedestroy($source);

        if ($encoded === false || $encoded === null || $encoded === '') {
            return [$raw, $origMime, $origExt, false];
        }

        // Keep original when compression did not help (never enlarge uploads).
        if (strlen($encoded) >= strlen($raw) && ! $needsConvert) {
            return [$raw, $origMime, $origExt, false];
        }

        return [$encoded, $mime, $ext, $encoded !== $raw];
    }

    /**
     * Generates a small JPEG thumbnail for an image's bytes.
     */
    public function makeThumbnail(string $raw): ?string
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagejpeg')) {
            return null;
        }
        $source = @imagecreatefromstring($raw);
        if ($source === false) {
            return null;
        }
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, 320 / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));
        $canvas = imagecreatetruecolor($newWidth, $newHeight);
        if ($canvas === false) {
            imagedestroy($source);
            return null;
        }
        $white = imagecolorallocate($canvas, 255, 255, 255);
        imagefilledrectangle($canvas, 0, 0, $newWidth, $newHeight, $white);
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
        ob_start();
        imagejpeg($canvas, null, 72);
        $thumb = ob_get_clean();
        imagedestroy($canvas);
        imagedestroy($source);

        return $thumb === false || $thumb === '' ? null : $thumb;
    }

    /**
     * Promotes a driver's approved uploads into the permanent private folder.
     * File movements and DB updates are transaction-safe and recoverable: any
     * failure rolls back both DB changes and filesystem writes.
     *
     * @return array<string, array<string, mixed>>
     */
    public function promoteApproved(Driver $driver): array
    {
        $lock = Cache::lock('driver-doc-promote:'.$driver->id, 120);
        if (! $lock->get()) {
            return [];
        }

        try {
            $disk = Storage::disk(self::DISK);
            $uploads = DriverUpload::query()
                ->where('used_by_driver_id', $driver->id)
                ->whereNotNull('used_at')
                ->orderBy('created_at')
                ->get()
                ->groupBy('category');

            $permanentDir = self::PERMANENT_ROOT.'/'.$driver->id;
            $thumbsDir = $permanentDir.'/thumbs';
            $written = [];
            $backups = [];
            $metadata = is_array($driver->document_metadata) ? $driver->document_metadata : [];
            $columnUpdates = [];

            try {
                DB::transaction(function () use (
                    $uploads, $driver, $disk, $permanentDir, $thumbsDir,
                    &$written, &$backups, &$metadata, &$columnUpdates
                ) {
                    foreach (self::CATEGORIES as $category => [$column, $base, $canonicalExt, $isPrivate, $withThumb]) {
                        /** @var DriverUpload|null $upload */
                        $upload = $uploads->get($category)?->last();
                        if (! $upload || ! $disk->exists($upload->path)) {
                            continue;
                        }

                        $contents = $disk->get($upload->path);
                        if ($contents === null || $contents === '') {
                            continue;
                        }

                        $detected = $this->detectType($contents);
                        $ext = $detected === 'pdf' ? 'pdf' : $canonicalExt;
                        // If GD is unavailable, keep the real image format instead
                        // of mislabelling PNG bytes as .webp/.jpg.
                        if ($detected !== null && $detected !== 'pdf' && ! function_exists('imagecreatefromstring')) {
                            $ext = $detected === 'jpeg' ? 'jpg' : $detected;
                        }
                        $filename = $detected === 'pdf' ? $base.'.pdf' : $base.'.'.$ext;
                        $targetPath = $permanentDir.'/'.$filename;
                        $mime = $detected === 'pdf' ? 'application/pdf'
                            : ($ext === 'webp' ? 'image/webp' : 'image/jpeg');

                        if ($disk->exists($targetPath) && $disk->get($targetPath) !== $contents) {
                            $backupPath = $targetPath.'.bak_'.Str::lower(Str::random(8));
                            $disk->put($backupPath, $disk->get($targetPath));
                            $backups[] = [$backupPath, $targetPath];
                        }

                        if (! $disk->put($targetPath, $contents)) {
                            throw new RuntimeException("Failed to promote {$category}.");
                        }
                        $written[] = $targetPath;

                        $thumbPath = null;
                        if ($withThumb && $detected !== 'pdf') {
                            $thumb = $this->makeThumbnail($contents);
                            if ($thumb !== null) {
                                $thumbPath = $thumbsDir.'/'.$base.'_thumb.jpg';
                                if ($disk->exists($thumbPath)) {
                                    $backupPath = $thumbPath.'.bak_'.Str::lower(Str::random(8));
                                    $disk->put($backupPath, $disk->get($thumbPath));
                                    $backups[] = [$backupPath, $thumbPath];
                                }
                                if (! $disk->put($thumbPath, $thumb)) {
                                    throw new RuntimeException("Failed to create thumbnail for {$category}.");
                                }
                                $written[] = $thumbPath;
                            }
                        }

                        $entry = [
                            'path' => $targetPath,
                            'filename' => $filename,
                            'mime_type' => $mime,
                            'size' => strlen($contents),
                            'original_name' => $upload->original_name,
                            'upload_uuid' => $upload->upload_uuid,
                            'thumbnail_path' => $thumbPath,
                            'is_private' => $isPrivate,
                            'uploaded_at' => $upload->created_at?->toISOString(),
                            'promoted_at' => now()->toISOString(),
                        ];
                        $metadata[$category] = $entry;
                        $columnUpdates[$column] = $targetPath;

                        $upload->permanent_path = $targetPath;
                        $upload->thumbnail_path = $thumbPath;
                        $upload->used_by_driver_id = $driver->id;
                        if ($upload->used_at === null) {
                            $upload->used_at = now();
                        }
                        $upload->save();

                        DriverDocument::updateOrCreate(
                            ['driver_id' => $driver->id, 'doc_type' => self::DOC_TYPES[$category]],
                            [
                                'id' => 'doc_'.Str::lower(Str::random(12)),
                                'company_id' => $driver->company_id,
                                'status' => 'verified',
                                'file_url' => $targetPath,
                                'file_name' => $filename,
                                'verified_at' => now(),
                            ]
                        );
                    }

                    if (! empty($columnUpdates)) {
                        $columnUpdates['document_metadata'] = $metadata;
                        $driver->fill($columnUpdates);
                        $driver->save();
                    }
                });
            } catch (Throwable $e) {
                // Recover filesystem state so a failed approval can be retried.
                foreach ($written as $path) {
                    if ($disk->exists($path)) {
                        $disk->delete($path);
                    }
                }
                foreach ($backups as [$backupPath, $targetPath]) {
                    if ($disk->exists($backupPath)) {
                        $disk->move($backupPath, $targetPath);
                    }
                }
                throw $e;
            }

            $this->cleanClaimedTempFiles($driver->id);
            Cache::forget('driver-documents:'.$driver->id);

            return $metadata;
        } finally {
            $lock->release();
        }
    }

    /**
     * Claims all temporary uploads belonging to a registration session for the
     * newly created/updated driver, validating ownership, category and content.
     *
     * @param  array<string, string>|null  $uploadIds  legacy explicit id mapping
     * @return array<string, DriverUpload>
     */
    public function claimRegistrationUploads(
        Driver $driver,
        string $registrationId,
        string $tokenHash,
        ?array $uploadIds = null,
    ): array {
        $query = DriverUpload::query()
            ->where('registration_id', $registrationId)
            ->where('upload_token_hash', $tokenHash)
            ->lockForUpdate();

        if (! empty($uploadIds)) {
            $query->whereIn('upload_uuid', array_values($uploadIds));
        }

        $claimed = [];
        foreach ($query->get() as $upload) {
            if ($upload->used_at !== null && $upload->used_by_driver_id !== $driver->id) {
                abort(422, 'Upload already belongs to another driver.');
            }
            if ($upload->owner_driver_id && $upload->owner_driver_id !== $driver->id) {
                abort(403, 'Upload does not belong to this registration.');
            }
            if (isset(self::CATEGORIES[$upload->category]) && ! Storage::disk(self::DISK)->exists($upload->path)) {
                abort(422, 'Uploaded file is missing. Please upload it again.');
            }
            if ($upload->expires_at && $upload->expires_at->isPast()) {
                abort(422, 'Upload expired. Please upload the file again.');
            }

            $upload->used_by_driver_id = $driver->id;
            $upload->used_at = $upload->used_at ?: now();
            $upload->save();
            $claimed[$upload->category] = $upload;
        }

        return $claimed;
    }

    /**
     * Removes temp files for uploads already promoted to permanent storage,
     * plus empty registration temp directories. Never touches pending/rejected
     * registrations' uploads.
     */
    public function cleanClaimedTempFiles(?string $driverId = null): int
    {
        $disk = Storage::disk(self::DISK);
        $query = DriverUpload::query()
            ->whereNotNull('permanent_path')
            ->whereNotNull('used_at');
        if ($driverId !== null) {
            $query->where('used_by_driver_id', $driverId);
        }

        $deleted = 0;
        $emptiedDirs = [];
        foreach ($query->get() as $upload) {
            if ($upload->path && $disk->exists($upload->path)) {
                $disk->delete($upload->path);
                $deleted++;
                $emptiedDirs[] = dirname($upload->path);
            }
        }

        foreach (array_unique($emptiedDirs) as $dir) {
            if (str_starts_with($dir, self::TEMP_ROOT.'/') && count($disk->files($dir)) === 0) {
                @$disk->deleteDirectory($dir);
            }
        }

        return $deleted;
    }

    /**
     * Scheduled cleanup for abandoned/expired temp uploads and registration
     * tokens. Active pending/rejected registrations are never deleted early.
     */
    public function cleanupExpired(): array
    {
        $disk = Storage::disk(self::DISK);
        $expired = DriverUpload::query()
            ->whereNull('used_at')
            ->whereNull('permanent_path')
            ->where('expires_at', '<', now())
            ->get();

        $deletedFiles = 0;
        $emptiedDirs = [];
        foreach ($expired as $upload) {
            if ($upload->path && $disk->exists($upload->path)) {
                $disk->delete($upload->path);
                $deletedFiles++;
                $emptiedDirs[] = dirname($upload->path);
            }
            $upload->delete();
        }
        foreach (array_unique($emptiedDirs) as $dir) {
            if (str_starts_with($dir, self::TEMP_ROOT.'/') && count($disk->files($dir)) === 0) {
                @$disk->deleteDirectory($dir);
            }
        }

        $deletedTokens = DriverRegistrationToken::query()
            ->where('expires_at', '<', now())
            ->delete();

        $deletedOrphans = $this->deleteOrphanedTempFiles();

        return [
            'expired_uploads' => $expired->count(),
            'deleted_files' => $deletedFiles,
            'deleted_tokens' => $deletedTokens,
            'deleted_orphan_files' => $deletedOrphans,
        ];
    }

    /**
     * Deletes temp files/directories with no matching DB upload record.
     */
    public function deleteOrphanedTempFiles(): int
    {
        $disk = Storage::disk(self::DISK);
        if (! $disk->directoryExists(self::TEMP_ROOT)) {
            return 0;
        }
        $known = DriverUpload::query()->pluck('path')->flip();
        $deleted = 0;
        foreach ($disk->allFiles(self::TEMP_ROOT) as $path) {
            if (! $known->has($path)) {
                $disk->delete($path);
                $deleted++;
            }
        }
        foreach ($disk->directories(self::TEMP_ROOT) as $dir) {
            if (count($disk->allFiles($dir)) === 0) {
                @$disk->deleteDirectory($dir);
            }
        }

        return $deleted;
    }

    /**
     * Removes a permanently deleted driver's document files, thumbnails,
     * temporary registration files and document records. Trip history,
     * payments and other business records are intentionally untouched.
     */
    public function deleteDriverFiles(Driver $driver): array
    {
        $disk = Storage::disk(self::DISK);
        $driverId = $driver->id;
        $registrationId = $driver->registration_id;

        $uploads = DriverUpload::query()
            ->where('used_by_driver_id', $driverId)
            ->when($registrationId, fn ($q) => $q->orWhere('registration_id', $registrationId))
            ->get();

        $deletedFiles = 0;
        foreach ($uploads as $upload) {
            if ($upload->path && $disk->exists($upload->path)) {
                $disk->delete($upload->path);
                $deletedFiles++;
            }
            if ($upload->thumbnail_path && $disk->exists($upload->thumbnail_path)) {
                $disk->delete($upload->thumbnail_path);
                $deletedFiles++;
            }
            $upload->delete();
        }

        $permanentDir = self::PERMANENT_ROOT.'/'.$driverId;
        if ($disk->directoryExists($permanentDir)) {
            $deletedFiles += count($disk->allFiles($permanentDir));
            $disk->deleteDirectory($permanentDir);
        }
        if ($registrationId) {
            $tempDir = self::TEMP_ROOT.'/'.$registrationId;
            if ($disk->directoryExists($tempDir)) {
                $deletedFiles += count($disk->allFiles($tempDir));
                $disk->deleteDirectory($tempDir);
            }
        }

        $deletedDocuments = DriverDocument::where('driver_id', $driverId)->delete();
        DriverRegistrationToken::query()
            ->where('driver_id', $driverId)
            ->when($registrationId, fn ($q) => $q->orWhere('id', $registrationId))
            ->delete();
        Cache::forget('driver-documents:'.$driverId);

        return ['files' => $deletedFiles, 'documents' => $deletedDocuments];
    }

    /**
     * Resolves a private permanent document for an authenticated response.
     *
     * @return array{contents: string, mime: string, filename: string}|null
     */
    public function readDocument(Driver $driver, string $category, bool $thumbnail = false, bool $publicOnly = false): ?array
    {
        if (! isset(self::CATEGORIES[$category])) {
            return null;
        }
        [$column, $base, , $isPrivate] = self::CATEGORIES[$category];
        if ($publicOnly && $isPrivate) {
            return null;
        }

        $metadata = is_array($driver->document_metadata) ? $driver->document_metadata : [];
        $entry = $metadata[$category] ?? null;
        $path = $thumbnail ? ($entry['thumbnail_path'] ?? null) : ($entry['path'] ?? $driver->{$column});
        $disk = Storage::disk(self::DISK);

        // Pending registrations: files live in temp until admin approval.
        if ((! is_string($path) || $path === '' || ! $disk->exists($path)) && ! $thumbnail) {
            $upload = DriverUpload::query()
                ->where('used_by_driver_id', $driver->id)
                ->where('category', $category)
                ->orderByDesc('id')
                ->first();
            if ($upload && is_string($upload->path) && $upload->path !== '') {
                $path = $upload->path;
                $entry = [
                    'mime_type' => $upload->processed_mime_type ?: $upload->mime_type,
                    'filename' => $upload->original_name ?: basename($upload->path),
                ];
            }
        }

        if (! is_string($path) || $path === '') {
            return null;
        }

        $allowedPermanent = self::PERMANENT_ROOT.'/'.$driver->id.'/';
        $allowedTemp = self::TEMP_ROOT.'/'.($driver->registration_id ?: '__none__').'/';
        $isAllowed = str_starts_with($path, $allowedPermanent) || str_starts_with($path, $allowedTemp);
        if (! $isAllowed) {
            return null;
        }

        if (! $disk->exists($path)) {
            return null;
        }
        $contents = $disk->get($path);
        if ($contents === null) {
            return null;
        }

        $mime = $thumbnail ? 'image/jpeg'
            : ($entry['mime_type'] ?? ($this->detectType($contents) === 'pdf' ? 'application/pdf' : 'application/octet-stream'));
        $filename = $thumbnail ? $base.'_thumb.jpg' : ($entry['filename'] ?? basename($path));

        return ['contents' => $contents, 'mime' => $mime, 'filename' => $filename];
    }

    /**
     * Converts a private relative path into a short-lived signed URL so
     * existing image widgets (driver app, passenger app, admin) keep working
     * without exposing any file on the public disk.
     */
    public function signedUrl(Driver $driver, string $category, bool $allowPrivate = false): ?string
    {
        if (! isset(self::CATEGORIES[$category])) {
            return null;
        }
        [$column, $base, $canonicalExt, $isPrivate] = self::CATEGORIES[$category];
        if ($isPrivate && ! $allowPrivate) {
            return null;
        }
        $doc = $this->readDocument($driver, $category, false, false);
        if ($doc === null) {
            return null;
        }
        // Keep the signed path extensionless: nginx static-file location blocks
        // match image/PDF extensions and would return their own 404 before PHP.
        // Pending/temp and promoted files both resolve through this same base.
        $params = ['driver' => $driver->id, 'filename' => $base];
        if ($doc['mime'] === 'application/pdf') {
            $params['format'] = 'pdf';
        }

        try {
            return \Illuminate\Support\Facades\URL::temporarySignedRoute(
                'driver.document.signed',
                now()->addMinutes(30),
                $params,
            );
        } catch (Throwable $e) {
            Log::warning('Could not sign driver document URL: '.$e->getMessage());
            return null;
        }
    }

    /**
     * Maps a signed URL filename back to its category for this driver.
     * Signed routes are authorization-bearing, so private categories may be
     * resolved when the request signature is valid.
     */
    public function categoryForFilename(Driver $driver, string $filename, bool $allowPrivate = false): ?string
    {
        $metadata = is_array($driver->document_metadata) ? $driver->document_metadata : [];
        foreach (self::CATEGORIES as $category => [$column, $base, $canonicalExt, $isPrivate]) {
            if ($isPrivate && ! $allowPrivate) {
                continue;
            }
            $entry = $metadata[$category] ?? null;
            $candidates = array_filter([
                $base,
                $base.'.'.$canonicalExt,
                $base.'.jpg',
                $base.'.webp',
                $base.'.png',
                $base.'.pdf',
                is_array($entry) ? ($entry['filename'] ?? null) : null,
                is_string($driver->{$column} ?? null) ? basename($driver->{$column}) : null,
            ]);
            foreach ($candidates as $candidate) {
                if (hash_equals(basename((string) $candidate), $filename)) {
                    return $category;
                }
            }
        }

        return null;
    }
}
