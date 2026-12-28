<?php

namespace Tests\Feature;

use App\Models\Driver;
use App\Models\DriverRegistrationToken;
use App\Models\DriverUpload;
use App\Services\DriverDocumentStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DriverDocumentStorageTest extends TestCase
{
    use RefreshDatabase;

    public function test_temp_upload_stores_private_file_and_compresses_image(): void
    {
        Storage::fake('local');
        config(['filesystems.default' => 'local']);

        $service = app(DriverDocumentStorageService::class);
        $token = 'regtoken_'.str_repeat('a', 32);
        $tokenHash = hash('sha256', $token);
        $registrationId = 'reg_test123';

        DriverRegistrationToken::create([
            'id' => $registrationId,
            'token_hash' => $tokenHash,
            'phone' => '+251911000000',
            'expires_at' => now()->addHour(),
        ]);

        $img = imagecreatetruecolor(2400, 1800);
        $white = imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, 0, 2400, 1800, $white);
        ob_start();
        imagejpeg($img, null, 95);
        $jpeg = ob_get_clean();
        imagedestroy($img);

        $file = UploadedFile::fake()->createWithContent('id_front.jpg', $jpeg);
        $result = $service->storeTemp($file, 'nationalIdFrontImage', $registrationId, $tokenHash);

        $upload = $result['upload'];
        $this->assertSame('nationalIdFrontImage', $upload->category);
        $this->assertSame($registrationId, $upload->registration_id);
        $this->assertSame($tokenHash, $upload->upload_token_hash);
        Storage::disk('local')->assertExists($upload->path);
        $this->assertStringStartsWith('driver-registration/temp/'.$registrationId.'/', $upload->path);
        $this->assertLessThanOrEqual(strlen($jpeg), $upload->processed_size);
        $this->assertGreaterThan(0, $upload->processed_size);
    }

    public function test_pdf_upload_is_preserved_without_modification(): void
    {
        Storage::fake('local');
        config(['filesystems.default' => 'local']);

        $service = app(DriverDocumentStorageService::class);
        $pdf = "%PDF-1.4\n1 0 obj\n<<>>\nendobj\n%%EOF";
        $file = UploadedFile::fake()->createWithContent('vehicle.pdf', $pdf);
        $result = $service->storeTemp($file, 'libreImage', 'reg_pdf', hash('sha256', str_repeat('b', 32)));

        $upload = $result['upload'];
        $stored = Storage::disk('local')->get($upload->path);
        $this->assertSame($pdf, $stored);
        $this->assertSame(strlen($pdf), $upload->processed_size);
        $this->assertFalse($result['compressed']);
    }

    public function test_promote_approved_moves_files_to_permanent_private_folder_and_cleans_temp(): void
    {
        Storage::fake('local');
        config(['filesystems.default' => 'local']);

        $service = app(DriverDocumentStorageService::class);
        $driver = Driver::create([
            'id' => 'drv_test1',
            'company_id' => 'comp_yeha',
            'name' => 'Test Driver',
            'phone' => '+251911000001',
            'vehicle_model' => 'Toyota Corolla',
            'vehicle_color' => 'White',
            'vehicle_type' => 'sedan',
            'plate_number' => 'TG-12345',
            'driving_license_number' => 'LIC123',
            'verification_status' => 'pending',
            'availability' => 'offline',
            'registration_id' => 'reg_promote',
            'registration_token_hash' => hash('sha256', str_repeat('c', 32)),
        ]);

        // Minimal valid JPEG.
        $img = imagecreatetruecolor(100, 80);
        $w = imagecolorallocate($img, 255, 255, 255);
        imagefilledrectangle($img, 0, 0, 100, 80, $w);
        ob_start(); imagejpeg($img, null, 85); $jpeg = ob_get_clean(); imagedestroy($img);
        $pdf = "%PDF-1.4\n%%EOF";

        foreach ([
            ['profileImage', 'p.jpg', $jpeg],
            ['nationalIdFrontImage', 'idf.jpg', $jpeg],
            ['nationalIdBackImage', 'idb.jpg', $jpeg],
            ['driverLicenseImage', 'lf.jpg', $jpeg],
            ['driverLicenseBackImage', 'lb.jpg', $jpeg],
            ['libreImage', 'v.pdf', $pdf],
            ['carImage', 'c.jpg', $jpeg],
        ] as [$category, $name, $bytes]) {
            $upload = $service->storeTemp(
                UploadedFile::fake()->createWithContent($name, $bytes),
                $category,
                'reg_promote',
                $driver->registration_token_hash,
                $driver->id,
            )['upload'];
            $upload->used_by_driver_id = $driver->id;
            $upload->used_at = now();
            $upload->save();
        }

        $service->promoteApproved($driver->fresh());
        $driver = $driver->fresh();

        $this->assertSame('assets/profile/drivers/drv_test1/profile.webp', $driver->avatar_url);
        $this->assertSame('assets/profile/drivers/drv_test1/driving_license_back.jpg', $driver->driver_license_back_image);
        $this->assertSame('assets/profile/drivers/drv_test1/vehicle_registration.pdf', $driver->libre_image);

        Storage::disk('local')->assertExists('assets/profile/drivers/drv_test1/profile.webp');
        Storage::disk('local')->assertExists('assets/profile/drivers/drv_test1/national_id_front.jpg');
        Storage::disk('local')->assertExists('assets/profile/drivers/drv_test1/driving_license_back.jpg');
        Storage::disk('local')->assertExists('assets/profile/drivers/drv_test1/vehicle_registration.pdf');
        Storage::disk('local')->assertExists('assets/profile/drivers/drv_test1/thumbs/profile_thumb.jpg');

        // Temp files are cleaned after successful promotion.
        $this->assertSame(0, DriverUpload::where('used_by_driver_id', $driver->id)->whereNull('permanent_path')->count());
        $this->assertDatabaseHas('driver_documents', [
            'driver_id' => $driver->id,
            'doc_type' => 'driving_license_back',
            'status' => 'verified',
        ]);
    }

    public function test_cleanup_removes_only_expired_unused_temp_uploads(): void
    {
        Storage::fake('local');
        config(['filesystems.default' => 'local']);
        $service = app(DriverDocumentStorageService::class);

        $expired = DriverUpload::create([
            'upload_uuid' => 'u_expired',
            'upload_token_hash' => hash('sha256', 'x'),
            'registration_id' => 'reg_old',
            'category' => 'profileImage',
            'disk' => 'local',
            'path' => 'driver-registration/temp/reg_old/old.jpg',
            'expires_at' => now()->subHour(),
        ]);
        Storage::disk('local')->put($expired->path, 'old');

        $pending = DriverUpload::create([
            'upload_uuid' => 'u_pending',
            'upload_token_hash' => hash('sha256', 'y'),
            'registration_id' => 'reg_pending',
            'category' => 'profileImage',
            'disk' => 'local',
            'path' => 'driver-registration/temp/reg_pending/new.jpg',
            'expires_at' => now()->addHour(),
        ]);
        Storage::disk('local')->put($pending->path, 'new');

        $result = $service->cleanupExpired();

        Storage::disk('local')->assertMissing($expired->path);
        Storage::disk('local')->assertExists($pending->path);
        $this->assertDatabaseMissing('driver_uploads', ['upload_uuid' => 'u_expired']);
        $this->assertDatabaseHas('driver_uploads', ['upload_uuid' => 'u_pending']);
        $this->assertSame(1, $result['expired_uploads']);
    }
}
