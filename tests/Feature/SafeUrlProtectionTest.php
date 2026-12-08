<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use App\Controllers\Admin\MenuItemController;
use App\Controllers\Admin\SettingsController;
use App\Controllers\Admin\SliderController;
use App\Core\Bootstrap;

/**
 * Stored-XSS protection for URLs that end up in href attributes:
 * menu items, slider links and CTA settings must only ever store/render
 * http, https, mailto, tel or relative URLs, and every render site must
 * fall back to a safe value for legacy rows.
 */
class SafeUrlProtectionTest extends TestCase
{
    private static bool $bladeReady = false;

    public static function setUpBeforeClass(): void
    {
        putenv('PHPUNIT_TEST=1');
        $_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';

        $helpers = new \ReflectionMethod(Bootstrap::class, 'loadHelpers');
        $helpers->invoke(null);

        if (!self::$bladeReady) {
            $initBlade = new \ReflectionMethod(Bootstrap::class, 'initBlade');
            $initBlade->invoke(null);
            self::$bladeReady = true;
        }
    }

    protected function tearDown(): void
    {
        // SettingsController::update() writes baseline keys alongside the
        // tested one; clear what it may have touched.
        \Illuminate\Database\Capsule\Manager::table('settings')
            ->whereIn('key', [
                'site_name', 'header_cta_url', 'hero_primary_cta_url',
                'hero_secondary_cta_url', 'logo_enabled', 'maintenance_mode',
                'maintenance_message', 'maintenance_allowed_ips', 'contact_map_embed_url',
            ])
            ->delete();
        setting_cache_reset();
        putenv('PHPUNIT_TEST');
        parent::tearDown();
    }

    private function swapRequestData(array $data): void
    {
        $request = new \flight\net\Request();
        $request->url = '/admin';
        $request->method = 'POST';
        $request->data = new \flight\util\Collection($data);
        $request->files = new \flight\util\Collection([]);

        $engine = \Flight::app();
        $loaderProp = (new \ReflectionClass($engine))->getProperty('loader');
        $loader = $loaderProp->getValue($engine);
        $instancesProp = (new \ReflectionClass($loader))->getProperty('instances');
        $instances = $instancesProp->getValue($loader);
        $instances['request'] = $request;
        $instancesProp->setValue($loader, $instances);
    }

    private function menuItemValidation(array $raw, bool $isUpdate = false): array
    {
        $this->swapRequestData($raw);

        $method = new \ReflectionMethod(MenuItemController::class, 'getValidatedInput');
        $method->setAccessible(true);

        return $method->invoke(new MenuItemController(), $isUpdate);
    }

    public function test_safe_url_helper_rejects_unsafe_schemes_and_accepts_safe_ones()
    {
        foreach ([
            'javascript:alert(1)',
            'JavaScript:alert(1)',
            ' javascript:alert(1)',
            "java\tscript:alert(1)",
            "java\nscript:alert(1)",
            'data:text/html;base64,PHNjcmlwdD4=',
            'vbscript:msgbox',
        ] as $unsafe) {
            $this->assertSame('#', safe_url($unsafe), "must reject: $unsafe");
        }

        $this->assertSame('/about', safe_url('/about'));
        $this->assertSame('#top', safe_url('#top'));
        $this->assertSame('https://x.y', safe_url('https://x.y'));
        $this->assertSame('mailto:a@b.c', safe_url('mailto:a@b.c'));
        $this->assertSame('tel:+123', safe_url('tel:+123'));

        // Custom fallback for unsafe/empty values.
        $this->assertSame('/default', safe_url('javascript:alert(1)', '/default'));
        $this->assertSame('#', safe_url(''));
        $this->assertSame('#', safe_url(null));
    }

    public function test_menu_item_url_rejects_unsafe_schemes()
    {
        foreach ([
            'javascript:alert(1)',
            'JavaScript:alert(1)',
            ' javascript:alert(1)',
            "java\tscript:alert(1)",
            'data:text/html,<b>x</b>',
            'vbscript:msgbox',
        ] as $bad) {
            $result = $this->menuItemValidation([
                'menu_id' => 1,
                'title' => 'Evil',
                'url' => $bad,
            ]);

            $this->assertArrayHasKey('errors', $result, "url '$bad' must be rejected");
            $this->assertStringContainsString(
                'safe scheme',
                implode("\n", $result['errors'])
            );
        }
    }

    public function test_menu_item_url_accepts_relative_and_safe_schemes()
    {
        foreach (['/about', '#top', 'https://x.y', 'mailto:a@b.c', 'tel:+1'] as $good) {
            $result = $this->menuItemValidation([
                'menu_id' => 1,
                'title' => 'Ok',
                'url' => $good,
            ]);

            $this->assertArrayNotHasKey('errors', $result, "url '$good' must be accepted");
            $this->assertSame($good, $result['url']);
        }
    }

    public function test_slider_link_guard_rejects_unsafe_schemes()
    {
        $method = new \ReflectionMethod(SliderController::class, 'linkIsSafe');
        $method->setAccessible(true);

        foreach (['javascript:alert(1)', 'data:text/html,<b>x</b>', 'vbscript:msgbox'] as $bad) {
            $this->assertFalse($method->invoke(null, $bad), "$bad must be rejected");
        }

        foreach (['', '   ', '/about', 'https://x.y', 'mailto:a@b.c'] as $good) {
            $this->assertTrue($method->invoke(null, $good), "'$good' must be accepted");
        }
    }

    public function test_menu_partials_never_render_unsafe_urls()
    {
        $item = new \stdClass();
        $item->url = 'javascript:alert(1)';
        $item->title = 'Evil Item';
        $item->children = [];
        $item->page = null;

        foreach (['partials.menu', 'partials.menu-bootstrap5', 'partials.menu-bulma'] as $view) {
            $html = \Flight::get('blade')->render($view, ['items' => [$item]]);

            $this->assertStringNotContainsString('javascript:', strtolower($html), "$view leaked a javascript: URL");
            $this->assertStringContainsString('href="#"', $html, "$view must fall back to #");
            $this->assertStringContainsString('Evil Item', $html, "$view must still render the title");
        }
    }

    public function test_menu_partials_render_safe_urls_unchanged()
    {
        $item = new \stdClass();
        $item->url = '/about';
        $item->title = 'About';
        $item->children = [];
        $item->page = null;

        foreach (['partials.menu', 'partials.menu-bootstrap5', 'partials.menu-bulma'] as $view) {
            $html = \Flight::get('blade')->render($view, ['items' => [$item]]);
            $this->assertStringContainsString('href="/about"', $html, "$view must keep safe relative URLs");
        }
    }

    public function test_theme_cta_settings_are_rendered_through_safe_url()
    {
        // Source guard for the render sites of header/hero CTA settings
        // (full-theme renders are covered by ThemeRenderSanitizationTest).
        $header = file_get_contents(dirname(__DIR__, 2) . '/themes/pankhcmsstarter/views/partials/header.blade.php');
        $this->assertStringContainsString("safe_url(setting('header_cta_url'", $header);

        $home = file_get_contents(dirname(__DIR__, 2) . '/themes/pankhcmsstarter/views/site/home.blade.php');
        $this->assertStringContainsString("safe_url(setting('hero_primary_cta_url'", $home);
        $this->assertStringContainsString("safe_url(setting('hero_secondary_cta_url'", $home);

        $slider = file_get_contents(dirname(__DIR__, 2) . '/views/partials/slider.blade.php');
        $this->assertStringContainsString('safe_url($slide->link)', $slider);
    }

    public function test_settings_update_does_not_persist_unsafe_cta_url()
    {
        $this->swapRequestData([
            'site_name' => 'SafeUrl Test Site',
            'header_cta_url' => 'javascript:alert(1)',
        ]);

        \Flight::response()->status(200)->clearBody();
        SettingsController::update();

        $stored = \Illuminate\Database\Capsule\Manager::table('settings')
            ->where('key', 'header_cta_url')->value('value');
        $this->assertNotSame('javascript:alert(1)', (string) $stored, 'unsafe CTA URL must not be persisted');
    }

    public function test_settings_update_persists_safe_cta_url()
    {
        $this->swapRequestData([
            'site_name' => 'SafeUrl Test Site',
            'header_cta_url' => '/contact-us',
        ]);

        \Flight::response()->status(200)->clearBody();
        SettingsController::update();

        $stored = \Illuminate\Database\Capsule\Manager::table('settings')
            ->where('key', 'header_cta_url')->value('value');
        $this->assertSame('/contact-us', (string) $stored);
    }
}
