<?php

use App\Http\Controllers\GoogleDriveController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('app');
});

Route::get('/google-drive/auth', [GoogleDriveController::class, 'redirectToGoogle']);
Route::get('/google-drive/callback', [GoogleDriveController::class, 'handleCallback']);

// SPA fallback for Vue Router history mode.
Route::fallback(function (Request $request) {
    $path = ltrim($request->path(), '/');
    $isApi = $path === 'api' || str_starts_with($path, 'api/');
    $isSanctum = $path === 'sanctum' || str_starts_with($path, 'sanctum/');

    if ($isApi || $isSanctum || $request->expectsJson()) {
        abort(404);
    }

    return view('app');
});
