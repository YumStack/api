<?php

namespace App\Services;

use App\Models\SystemSetting;

/**
 * Driver map provider selection, stored in the shared system_settings table.
 * Defaults come from config/services.php so env-driven map settings stay the
 * single source of truth until an administrator overrides them.
 */
final class DriverMapSettings
{
    public const PROVIDERS = ['yeha', 'google'];

    private const KEYS = [
        'driver_map_provider',
        'driver_map_tile_url',
        'driver_map_min_zoom',
        'driver_map_max_zoom',
        'driver_map_attribution',
    ];

    /** @return array<string, mixed> */
    public function current(): array
    {
        $rows = SystemSetting::query()
            ->whereIn('key', self::KEYS)
            ->get(['key', 'value', 'updated_at'])
            ->keyBy('key');

        $get = static function (string $key, mixed $default) use ($rows): mixed {
            $row = $rows->get($key);
            if ($row === null) {
                return $default;
            }
            $decoded = json_decode((string) $row->value, true);
            return json_last_error() === JSON_ERROR_NONE ? $decoded : $row->value;
        };

        $provider = trim((string) $get('driver_map_provider', 'yeha'));
        if (!in_array($provider, self::PROVIDERS, true)) {
            $provider = 'yeha';
        }

        $defaultTileUrl = (string) config('services.map.tile_url', 'https://map.yehatransport.com/styles/basic-preview/{z}/{x}/{y}.png');
        $tileUrl = trim((string) $get('driver_map_tile_url', $defaultTileUrl));
        if (!preg_match('#^https://#i', $tileUrl)) {
            $tileUrl = $defaultTileUrl;
        }

        $minZoom = (int) $get('driver_map_min_zoom', config('services.map.min_zoom', 8));
        $maxZoom = (int) $get('driver_map_max_zoom', config('services.map.max_zoom', 16));
        if ($minZoom < 1 || $minZoom > 22) {
            $minZoom = (int) config('services.map.min_zoom', 8);
        }
        if ($maxZoom < $minZoom || $maxZoom > 22) {
            $maxZoom = max($minZoom, (int) config('services.map.max_zoom', 16));
        }

        $defaultAttribution = (string) config('services.map.attribution', '© OpenMapTiles © OpenStreetMap contributors');
        $attribution = trim((string) $get('driver_map_attribution', $defaultAttribution));
        if ($attribution === '') {
            $attribution = $defaultAttribution;
        }

        $updatedAt = $rows->max(static fn ($row) => $row->updated_at);

        return [
            'driver_map_provider' => $provider,
            'driver_map_tile_url' => $tileUrl,
            'driver_map_min_zoom' => $minZoom,
            'driver_map_max_zoom' => $maxZoom,
            'driver_map_attribution' => $attribution,
            'active_provider' => $provider,
            'updated_at' => $updatedAt?->toISOString(),
        ];
    }

    /** @param array<string, mixed> $data @return array<string, mixed> */
    public function update(array $data): array
    {
        SystemSetting::setValue('driver_map_provider', $data['provider']);
        SystemSetting::setValue('driver_map_tile_url', $data['tile_url']);
        SystemSetting::setValue('driver_map_min_zoom', (int) $data['min_zoom']);
        SystemSetting::setValue('driver_map_max_zoom', (int) $data['max_zoom']);
        SystemSetting::setValue('driver_map_attribution', $data['attribution']);

        return $this->current();
    }
}
