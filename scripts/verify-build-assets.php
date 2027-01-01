<?php

require __DIR__ . '/../vendor/autoload.php';

$app = require_once __DIR__ . '/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$missing = $app->make(App\Services\BuildAssetGuard::class)->missingAssets();

if ($missing !== []) {
    fwrite(STDERR, "Vite build assets incomplete:\n - " . implode("\n - ", $missing) . "\n");
    exit(1);
}

echo "Vite build assets verified\n";
