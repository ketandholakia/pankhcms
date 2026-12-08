<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * app/Helpers/functions.php is a loader: composer's "files" autoload
 * includes it on every entry point (web, CLI scripts, installer, tests)
 * and it pulls in the topic files. These tests keep that structure
 * honest after the split of the former 1,000-line helper file.
 */
class HelperFilesTest extends TestCase
{
    private const TOPIC_FILES = [
        'core.php', 'content.php', 'security.php', 'login_throttle.php',
        'settings.php', 'theme.php', 'seo.php',
    ];

    private function helpersDir(): string
    {
        return dirname(__DIR__, 2) . '/app/Helpers';
    }

    public function test_loader_requires_every_topic_file_and_defines_nothing_itself()
    {
        $loader = (string) file_get_contents($this->helpersDir() . '/functions.php');

        foreach (self::TOPIC_FILES as $file) {
            $this->assertFileExists($this->helpersDir() . '/' . $file);
            $this->assertStringContainsString("require_once __DIR__ . '/$file';", $loader);
        }
        $this->assertDoesNotMatchRegularExpression(
            '/^\s*function\s/m',
            $loader,
            'functions.php only loads topic files; add helpers to the matching topic file'
        );
    }

    public function test_each_helper_is_defined_once_behind_a_matching_guard()
    {
        $seen = [];
        foreach (self::TOPIC_FILES as $file) {
            $src = (string) file_get_contents($this->helpersDir() . '/' . $file);
            preg_match_all(
                "/if \\(!function_exists\\(['\"]([A-Za-z_]+)['\"]\\)\\) \\{\\s*(?:\\/\\*\\*.*?\\*\\/\\s*)?function ([A-Za-z_]+)\\(/s",
                $src,
                $matches,
                PREG_SET_ORDER
            );
            $this->assertNotEmpty($matches, "$file defines no guarded helpers");

            foreach ($matches as [, $guard, $function]) {
                $this->assertSame($function, $guard, "$file: function_exists() guard must name the function it defines");
                $this->assertArrayNotHasKey($function, $seen, "$function is defined in both {$seen[$function]} and $file");
                $seen[$function] = $file;
            }
        }
    }

    public function test_core_helpers_are_available_through_the_autoloader()
    {
        foreach ([
            'env', 'app_request_path', 'safe_url', 'escape_like', 'unique_slug',
            'client_ip', 'csrf_token', 'password_policy_errors',
            'login_throttle_register_failure', 'settings_all', 'setting',
            'setting_cache_dir', 'render_page_blocks', 'seo_title', 'canonical_url',
        ] as $function) {
            $this->assertTrue(function_exists($function), "$function() must be loaded by composer's files autoload");
        }
    }
}
