<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * Subdirectory installs (APP_URL=https://host/site) must resolve request
 * paths relative to the base path. public/index.php used to test the raw
 * REQUEST_URI against "/admin", so /site/admin was not recognised as the
 * admin panel and maintenance mode answered it with a 503 — locking
 * administrators out of the switch that turns maintenance off.
 */
class SubdirectoryRequestPathTest extends TestCase
{
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->envBackup = [
            'APP_URL' => $_ENV['APP_URL'] ?? null,
            'REQUEST_URI' => $_SERVER['REQUEST_URI'] ?? null,
        ];
    }

    protected function tearDown(): void
    {
        if ($this->envBackup['APP_URL'] === null) {
            unset($_ENV['APP_URL']);
        } else {
            $_ENV['APP_URL'] = $this->envBackup['APP_URL'];
        }
        if ($this->envBackup['REQUEST_URI'] === null) {
            unset($_SERVER['REQUEST_URI']);
        } else {
            $_SERVER['REQUEST_URI'] = $this->envBackup['REQUEST_URI'];
        }
        parent::tearDown();
    }

    public function test_base_path_is_stripped_for_subdirectory_installs()
    {
        $_ENV['APP_URL'] = 'https://example.com/site';

        $this->assertSame('/admin', app_request_path('/site/admin'));
        $this->assertSame('/admin/pages', app_request_path('/site/admin/pages?x=1'));
        $this->assertSame('/', app_request_path('/site'));
        $this->assertSame('/', app_request_path('/site/'));
    }

    public function test_base_path_is_stripped_on_segment_boundaries_only()
    {
        $_ENV['APP_URL'] = 'https://example.com/site';

        // "/sitemap" starts with "/site" but is not inside it.
        $this->assertSame('/sitemap', app_request_path('/sitemap'));
    }

    public function test_root_installs_keep_the_path_unchanged()
    {
        foreach (['', 'https://example.com', 'https://example.com/'] as $appUrl) {
            $_ENV['APP_URL'] = $appUrl;
            $this->assertSame('/admin/login', app_request_path('/admin/login'), "APP_URL=$appUrl");
            $this->assertSame('/', app_request_path('/'), "APP_URL=$appUrl");
        }
    }

    public function test_defaults_to_the_current_request_uri()
    {
        $_ENV['APP_URL'] = 'https://example.com/site';
        $_SERVER['REQUEST_URI'] = '/site/install/step2';

        $this->assertSame('/install/step2', app_request_path());
    }

    public function test_sections_match_whole_segments()
    {
        $this->assertTrue(path_in_section('/admin', '/admin'));
        $this->assertTrue(path_in_section('/admin/', '/admin'));
        $this->assertTrue(path_in_section('/admin/settings', '/admin'));
        $this->assertTrue(path_in_section('/admin/settings', 'admin'));

        // A public page slugged "administration" is not the admin panel.
        $this->assertFalse(path_in_section('/administration', '/admin'));
        $this->assertFalse(path_in_section('/installer-guide', '/install'));
        $this->assertFalse(path_in_section('/', '/admin'));
    }

    public function test_front_controller_uses_base_path_aware_section_checks()
    {
        $index = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');

        $this->assertStringContainsString('$requestPath = app_request_path();', $index);
        $this->assertStringContainsString("path_in_section(\$requestPath, '/admin')", $index);
        $this->assertStringContainsString("path_in_section(\$requestPath, '/install')", $index);
        $this->assertStringNotContainsString("str_contains(\$path, '/admin')", $index);
    }
}
