<?php

// The settings table, its per-request memo and its file cache.
// Loaded by app/Helpers/functions.php (composer "files" autoload).

if (!function_exists('setting_cache_dir')) {
    function setting_cache_dir(): string
    {
        return dirname(__DIR__, 2) . '/storage/cache/settings/';
    }
}

if (!function_exists('setting_cache_path')) {
    function setting_cache_path(): string
    {
        return setting_cache_dir() . 'settings.json';
    }
}

if (!function_exists('setting_cache_clear')) {
    function setting_cache_clear(): void
    {
        $file = setting_cache_path();
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

if (!function_exists('setting_cache_reset')) {
    /**
     * Drop the in-memory settings snapshot (and the disk cache) so the
     * next setting() call re-reads from the database. Long-running CLI
     * scripts and tests need this after settings change underneath them.
     */
    function setting_cache_reset(): void
    {
        setting_cache_clear();
        unset($GLOBALS['_pankhcms_settings_cache']);
    }
}

if (!function_exists('setting_cache_read')) {
    function setting_cache_read(): ?array
    {
        $file = setting_cache_path();
        if (!is_file($file)) {
            return null;
        }

        $raw = @file_get_contents($file);
        if ($raw === false || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}

if (!function_exists('setting_cache_write')) {
    function setting_cache_write(array $settings): void
    {
        $dir = setting_cache_dir();
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        $file = setting_cache_path();
        $fp = fopen($file, 'c+');
        if ($fp === false) {
            return;
        }

        if (flock($fp, LOCK_EX)) {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            fflush($fp);
            flock($fp, LOCK_UN);
        }

        fclose($fp);
    }
}

if (!function_exists('settings_all')) {
    function settings_all(): array
    {
        // One snapshot per request, shared with setting()/setting_cache_reset().
        $settings = $GLOBALS['_pankhcms_settings_cache'] ?? null;
        if (is_array($settings)) {
            return $settings;
        }

        try {
            $cached = setting_cache_read();
            if (is_array($cached)) {
                $settings = $cached;
            } elseif (\Illuminate\Database\Capsule\Manager::schema()->hasTable('settings')) {
                $settings = \Illuminate\Database\Capsule\Manager::table('settings')->pluck('value', 'key')->toArray();
                setting_cache_write($settings);
            } else {
                $settings = [];
            }
        } catch (\Throwable $e) {
            $settings = []; // settings table not ready
        }

        $GLOBALS['_pankhcms_settings_cache'] = $settings;
        return $settings;
    }
}

if (!function_exists('setting')) {
    function setting(string $key, $default = null)
    {
        return settings_all()[$key] ?? $default;
    }
}
