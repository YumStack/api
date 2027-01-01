<?php

namespace Tests\Feature;

use App\Services\BuildAssetGuard;
use Tests\TestCase;

class BuildAssetsGuardTest extends TestCase
{
    public function test_committed_manifest_and_assets_are_consistent(): void
    {
        $missing = app(BuildAssetGuard::class)->missingAssets();

        $this->assertSame([], $missing, 'Missing build assets: ' . implode(', ', $missing));
    }

    public function test_home_page_renders_boot_splash_and_vite_entrypoints(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('Loading Yeha Transport', false);
        $response->assertSee('/build/assets/app-', false);
    }

    public function test_missing_manifest_returns_recovery_page_instead_of_blank_html(): void
    {
        config(['frontend.build_dir' => sys_get_temp_dir() . '/yeha-missing-build-' . uniqid()]);

        $response = $this->get('/');

        $response->assertStatus(503);
        $response->assertSee('Yeha Transport is updating', false);
        $response->assertDontSee('/build/assets/app-', false);
        $this->assertSame('no-store, private', $response->headers->get('Cache-Control'));
    }

    public function test_missing_hashed_chunk_is_detected(): void
    {
        $dir = sys_get_temp_dir() . '/yeha-partial-build-' . uniqid();
        mkdir($dir . '/assets', 0777, true);

        $manifest = [
            'resources/css/app.css' => ['file' => 'assets/app.css'],
            'resources/js/app.js' => ['file' => 'assets/app.js', 'css' => ['assets/app.css']],
        ];
        file_put_contents($dir . '/manifest.json', json_encode($manifest));
        file_put_contents($dir . '/assets/app.css', 'body{}');
        file_put_contents($dir . '/assets/app.js', 'console.log(1)');

        $guard = app(BuildAssetGuard::class);
        $this->assertSame([], $guard->missingAssets($dir));

        unlink($dir . '/assets/app.js');
        $this->assertSame(['assets/app.js'], $guard->missingAssets($dir));

        unlink($dir . '/manifest.json');
        unlink($dir . '/assets/app.css');
        rmdir($dir . '/assets');
        rmdir($dir);
    }
}
