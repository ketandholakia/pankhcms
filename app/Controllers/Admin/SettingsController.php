<?php

namespace App\Controllers\Admin;

use App\Core\Uploads;
use Illuminate\Database\Capsule\Manager as Capsule;

class SettingsController
{
    public static function index()
    {
        // Load all relevant settings
        $keys = [
            'site_name', 'site_tagline', 'site_url', 'admin_email', 'logo_path', 'favicon_path', 'logo_enabled',
            'default_language', 'timezone', 'date_format', 'time_format',
            'maintenance_mode', 'maintenance_message', 'maintenance_allowed_ips',
            'contact_map_embed_url', 'sidebar_search_shortcut',
            'header_cta_label', 'header_cta_url',
            'hero_intro_text', 'hero_primary_cta_label', 'hero_primary_cta_url',
            'hero_secondary_cta_label', 'hero_secondary_cta_url'
        ];
        $settings = \Illuminate\Database\Capsule\Manager::table('settings')
            ->whereIn('key', $keys)
            ->pluck('value', 'key')
            ->toArray();
        $app_url = $_ENV['APP_URL']
            ?? $_SERVER['APP_URL']
            ?? (getenv('APP_URL') ?: 'http://localhost');
        echo \Flight::get('blade')->render('admin.settings.index', compact('settings', 'app_url'));
    }

    public static function breadcrumbsIndex()
    {
        $defaults = self::getBreadcrumbDefaults();
        echo \Flight::get('blade')->render('admin.settings.breadcrumbs', compact('defaults'));
    }

    public static function breadcrumbsUpdate()
    {
        if (!Capsule::schema()->hasTable('settings')) {
            \Flight::redirect('/admin/settings/breadcrumbs?status=settings-missing');
            return;
        }

        $data = \Flight::request()->data->getData();

        $map = [
            'breadcrumbs_enabled' => $data['enabled'] ?? '0', // Checkbox value
            'breadcrumbs_type' => $data['type'] ?? 'auto',
            'breadcrumbs_show_home' => $data['show_home'] ?? '0', // Checkbox value
            'breadcrumbs_home_label' => $data['home_label'] ?? 'Home',
            'breadcrumbs_separator' => $data['separator'] ?? '/',
            'breadcrumbs_schema' => $data['schema'] ?? '0', // Checkbox value
        ];

        foreach ($map as $key => $value) {
            Capsule::table('settings')->updateOrInsert(['key' => $key], ['value' => $value]);
        }

        setting_cache_clear();

        \Flight::redirect('/admin/settings/breadcrumbs?status=updated');
    }

    /**
     * Handles the POST request to update general site settings.
     */
    public static function update()
    {
        // Ensure the settings table exists before attempting to update
        if (!Capsule::schema()->hasTable('settings')) {
            \Flight::redirect('/admin/settings?status=settings-missing');
            return;
        }

        $data = \Flight::request()->data->getData();
        $files = \Flight::request()->files->getData(); // Get uploaded files

        $settingsToUpdate = [];
        // Handle logo_enabled checkbox
        $settingsToUpdate['logo_enabled'] = !empty($data['logo_enabled']) && $data['logo_enabled'] == '1' ? '1' : '0';
        $redirectStatus = 'updated'; // Default success status

        // Logo and favicon go through App\Core\Uploads ("logo" and
        // "favicon" profiles), which sniffs the type, enforces the size
        // cap and requires images to decode. The replaced file is
        // deleted only after the new one is stored.
        foreach (['logo' => 'logo_path', 'favicon' => 'favicon_path'] as $kind => $settingKey) {
            $file = $files[$kind . '_upload'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $stored = Uploads::store($file, $kind);
            if (!$stored['ok']) {
                $redirectStatus = in_array($stored['code'], [Uploads::ERR_INVALID_TYPE, Uploads::ERR_INVALID_IMAGE], true)
                    ? $kind . '-invalid-type'
                    : $kind . '-upload-failed';
                continue;
            }

            $settingsToUpdate[$settingKey] = $stored['url'];
            self::deleteReplacedSettingsFile((string) Capsule::table('settings')->where('key', $settingKey)->value('value'));
        }


        // Process other form fields. Note: 'site_url' is readonly in the form, so it's not included here.
        $formKeys = [
            'site_name', 'site_tagline', 'admin_email', 'default_language', 'timezone',
            'date_format', 'time_format', 'sidebar_search_shortcut',
            'header_cta_label', 'header_cta_url',
            'hero_intro_text', 'hero_primary_cta_label', 'hero_primary_cta_url',
            'hero_secondary_cta_label', 'hero_secondary_cta_url',
        ];
        foreach ($formKeys as $key) {
            if (isset($data[$key])) {
                $settingsToUpdate[$key] = $data[$key];
            }
        }

        // CTA settings are rendered into href attributes; reject unsafe
        // URL schemes (javascript:, data:, ...) — an invalid value is
        // not persisted and the redirect status flags it.
        foreach (['header_cta_url', 'hero_primary_cta_url', 'hero_secondary_cta_url'] as $urlKey) {
            if (isset($settingsToUpdate[$urlKey])) {
                $value = trim((string) $settingsToUpdate[$urlKey]);
                if ($value !== '' && !\App\Core\HtmlSanitizer::isSafeUrl($value)) {
                    $redirectStatus = 'invalid-url';
                    unset($settingsToUpdate[$urlKey]);
                }
            }
        }

        // Note: 'show_theme_credit' is now managed from Theme settings.

        // Maintenance settings
        $settingsToUpdate['maintenance_mode'] = !empty($data['maintenance_mode']) && $data['maintenance_mode'] == '1' ? '1' : '0';
        $settingsToUpdate['maintenance_message'] = isset($data['maintenance_message'])
            ? trim((string) $data['maintenance_message'])
            : 'We are upgrading our website. Please check back soon.';
        $settingsToUpdate['maintenance_allowed_ips'] = isset($data['maintenance_allowed_ips'])
            ? trim((string) $data['maintenance_allowed_ips'])
            : '';
        $settingsToUpdate['contact_map_embed_url'] = isset($data['contact_map_embed_url'])
            ? trim((string) $data['contact_map_embed_url'])
            : '';

        // The map URL renders into an <iframe>: only allowlisted embed
        // sources (Google Maps embeds) are accepted. An unsafe value is
        // not persisted — the stored value keeps working — and the
        // redirect status flags it.
        if (
            $settingsToUpdate['contact_map_embed_url'] !== ''
            && !\App\Core\HtmlSanitizer::isAllowedEmbedUrl($settingsToUpdate['contact_map_embed_url'])
        ) {
            $redirectStatus = 'invalid-map-url';
            unset($settingsToUpdate['contact_map_embed_url']);
        }

        // Update or insert settings in a transaction for atomicity
        Capsule::transaction(function () use ($settingsToUpdate) {
            foreach ($settingsToUpdate as $key => $value) {
                Capsule::table('settings')->updateOrInsert(
                    ['key' => $key],
                    ['value' => $value]
                );
            }
        });

        setting_cache_clear();
        \App\Middleware\PageCache::clear();

        \Flight::redirect('/admin/settings?status=' . $redirectStatus);
    }

    /**
     * Remove the logo/favicon file a new upload replaced. Only plain
     * files directly under /uploads/settings/ are ever deleted.
     */
    private static function deleteReplacedSettingsFile(string $oldPath): void
    {
        if ($oldPath === '' || !str_starts_with($oldPath, '/uploads/settings/') || str_contains($oldPath, '..')) {
            return;
        }
        $oldFile = Uploads::uploadsRoot() . substr($oldPath, strlen('/uploads'));
        if (is_file($oldFile)) {
            @unlink($oldFile);
        }
    }

    private static function getBreadcrumbDefaults(): array
    {
        $keys = [
            'breadcrumbs_enabled', 'breadcrumbs_type', 'breadcrumbs_show_home',
            'breadcrumbs_home_label', 'breadcrumbs_separator', 'breadcrumbs_schema',
        ];

        $settings = Capsule::table('settings')->whereIn('key', $keys)->pluck('value', 'key')->toArray();

        return [
            'enabled' => $settings['breadcrumbs_enabled'] ?? '0',
            'type' => $settings['breadcrumbs_type'] ?? 'auto',
            'show_home' => $settings['breadcrumbs_show_home'] ?? '0',
            'home_label' => $settings['breadcrumbs_home_label'] ?? 'Home',
            'separator' => $settings['breadcrumbs_separator'] ?? '/',
            'schema' => $settings['breadcrumbs_schema'] ?? '0',
        ];
    }
}
