<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Driver;
use App\Services\DriverDocumentStorageService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DriverDocumentController extends Controller
{
    /**
     * Driver's own documents, served from the private disk after bearer-token
     * authentication (driver.token middleware).
     */
    public function mine(Request $request, DriverDocumentStorageService $storage): StreamedResponse|Response
    {
        /** @var Driver $driver */
        $driver = $request->attributes->get('driver');
        $category = (string) $request->route('category');
        $thumbnail = $request->boolean('thumb');

        return $this->respond($storage->readDocument($driver, $category, $thumbnail), $request->boolean('download'));
    }

    /**
     * Admin-authorized document access (identity and licence docs included).
     */
    public function admin(Request $request, string $driver, DriverDocumentStorageService $storage): StreamedResponse|Response
    {
        $record = Driver::findOrFail($driver);
        $category = (string) $request->route('category');
        $thumbnail = $request->boolean('thumb');

        return $this->respond(
            $storage->readDocument($record, $category, $thumbnail),
            $request->boolean('download'),
        );
    }

    /**
     * Short-lived HMAC-signed URL for non-private display photos (profile and
     * vehicle). Identity and licence documents never use this route.
     */
    public function signed(
        Request $request,
        string $driver,
        string $filename,
        DriverDocumentStorageService $storage,
    ): StreamedResponse|Response {
        $record = Driver::findOrFail($driver);
        // Signature middleware already authorized this request; allow private
        // document categories so admin previews can render in <img>/<iframe>.
        $category = $storage->categoryForFilename($record, basename($filename), true);
        if ($category === null) {
            abort(404);
        }

        return $this->respond($storage->readDocument($record, $category, false, false), false);
    }

    private function respond(?array $doc, bool $download): StreamedResponse|Response
    {
        if ($doc === null) {
            abort(404, 'Document not available.');
        }

        $headers = [
            'Content-Type' => $doc['mime'],
            'Cache-Control' => 'private, no-store, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ];
        if ($download || str_starts_with($doc['mime'], 'application/pdf')) {
            $headers['Content-Disposition'] = 'inline; filename="'.$doc['filename'].'"';
        }

        return response()->stream(function () use ($doc) {
            echo $doc['contents'];
        }, 200, $headers);
    }
}
