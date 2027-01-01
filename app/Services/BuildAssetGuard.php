<?php

namespace App\Services;

/**
 * Verifies every entry and dependency declared by the Vite manifest exists on disk.
 *
 * A partial deploy (or an interrupted build with emptyOutDir) can publish Blade
 * HTML that references hashed chunks which are not present. Serving a 503 status
 * with a recovery page is preferable to returning HTML that renders a white screen.
 */
class BuildAssetGuard
{
    public const ENTRIES = ['resources/css/app.css', 'resources/js/app.js'];

    private const MAX_DEPTH = 12;

    private const MAX_NODES = 300;

    /**
     * @return list<string> Missing manifest entries or asset files (empty means healthy).
     */
    public function missingAssets(?string $buildDir = null): array
    {
        $buildDir = rtrim($buildDir ?? (string) config('frontend.build_dir', public_path('build')), '/\\');

        // Vite dev server serves from memory; there is no manifest to validate.
        if (is_file($buildDir . DIRECTORY_SEPARATOR . 'hot')) {
            return [];
        }

        $manifestPath = $buildDir . DIRECTORY_SEPARATOR . 'manifest.json';
        if (! is_file($manifestPath) || ! is_readable($manifestPath)) {
            return [$manifestPath];
        }

        $manifest = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($manifest)) {
            return [$manifestPath];
        }

        $missing = [];
        $visited = [];

        foreach (self::ENTRIES as $entry) {
            $this->walk($entry, $manifest, $buildDir, $visited, $missing, 0);
        }

        return array_values(array_unique($missing));
    }

    /**
     * @param array<string, mixed> $manifest
     * @param array<string, true> $visited
     * @param list<string> $missing
     */
    private function walk(
        string $key,
        array $manifest,
        string $buildDir,
        array &$visited,
        array &$missing,
        int $depth
    ): void {
        if ($depth > self::MAX_DEPTH || count($visited) >= self::MAX_NODES || isset($visited[$key])) {
            return;
        }
        $visited[$key] = true;

        $chunk = $manifest[$key] ?? null;
        if (! is_array($chunk) || ! isset($chunk['file']) || ! is_string($chunk['file']) || $chunk['file'] === '') {
            $missing[] = 'manifest:' . $key;

            return;
        }

        if (! $this->assetExists($buildDir, $chunk['file'])) {
            $missing[] = $chunk['file'];
        }

        foreach (['css', 'imports', 'dynamicImports'] as $field) {
            foreach ((array) ($chunk[$field] ?? []) as $dependency) {
                if (! is_string($dependency) || $dependency === '') {
                    continue;
                }
                if (str_starts_with($dependency, 'assets/')) {
                    if (! $this->assetExists($buildDir, $dependency)) {
                        $missing[] = $dependency;
                    }
                } else {
                    $this->walk($dependency, $manifest, $buildDir, $visited, $missing, $depth + 1);
                }
            }
        }
    }

    private function assetExists(string $buildDir, string $relative): bool
    {
        if (str_contains($relative, '..') || str_contains($relative, "\0")) {
            return false;
        }

        $path = $buildDir . DIRECTORY_SEPARATOR . ltrim($relative, '/\\');

        return is_file($path) && is_readable($path) && filesize($path) > 0;
    }
}
