<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use App\Core\SecurityHeaders;

/**
 * The admin-panel CSP must stay strict while allowlisting what the
 * bundled admin views actually load: the Tailwind Play CDN hosts the
 * style engine (<script src="https://cdn.tailwindcss.com">), so without
 * it in script-src every admin page renders unstyled.
 */
class AdminCspHeaderTest extends TestCase
{
    private ?string $envBackup = null;

    protected function setUp(): void
    {
        parent::setUp();
        putenv('PHPUNIT_TEST=1');
        $this->envBackup = getenv('CSP_EXTRA_SCRIPT_SRC') ?: null;
    }

    protected function tearDown(): void
    {
        if ($this->envBackup === null) {
            putenv('CSP_EXTRA_SCRIPT_SRC');
        } else {
            putenv('CSP_EXTRA_SCRIPT_SRC=' . $this->envBackup);
        }
        putenv('PHPUNIT_TEST');
        parent::tearDown();
    }

    public function test_admin_csp_allowlists_the_tailwind_cdn()
    {
        $csp = SecurityHeaders::adminContentSecurityPolicy();

        $this->assertStringContainsString("script-src 'self' 'unsafe-inline' https://cdn.tailwindcss.com", $csp);
        // Styles injected by the CDN's JIT compiler stay covered.
        $this->assertStringContainsString("style-src 'self' 'unsafe-inline'", $csp);
        // The rest of the policy stays conservative.
        $this->assertStringContainsString("object-src 'none'", $csp);
        $this->assertStringContainsString('default-src \'self\'', $csp);
    }

    public function test_frame_src_contains_exactly_self_and_the_embed_hosts()
    {
        putenv('CSP_EXTRA_SCRIPT_SRC=');

        $csp = SecurityHeaders::adminContentSecurityPolicy();

        // The admin editor can preview allowed embeds; frame-src mirrors
        // HtmlSanitizer::EMBED_HOSTS (the three embed services = five
        // exact origins) and nothing else.
        $frameSrc = '';
        if (preg_match("/frame-src ([^;]+);/", $csp, $m)) {
            $frameSrc = $m[1];
        }
        $sources = array_values(array_filter(explode(' ', $frameSrc)));
        $this->assertSame([
            "'self'",
            'https://www.youtube.com',
            'https://youtube.com',
            'https://www.youtube-nocookie.com',
            'https://player.vimeo.com',
            'https://www.google.com',
        ], $sources);
    }

    public function test_admin_csp_has_no_extra_sources_by_default()
    {
        putenv('CSP_EXTRA_SCRIPT_SRC=');

        $csp = SecurityHeaders::adminContentSecurityPolicy();

        $this->assertStringNotContainsString('analytics', $csp);
        // Exactly one host beyond 'self'/'unsafe-inline' in script-src.
        $scriptSrc = '';
        if (preg_match("/script-src ([^;]+);/", $csp, $m)) {
            $scriptSrc = $m[1];
        }
        $sources = array_values(array_filter(explode(' ', $scriptSrc)));
        $this->assertSame(["'self'", "'unsafe-inline'", 'https://cdn.tailwindcss.com'], $sources);
    }

    public function test_admin_csp_appends_env_extra_script_sources()
    {
        putenv('CSP_EXTRA_SCRIPT_SRC=https://analytics.example, https://matomo.example');

        $csp = SecurityHeaders::adminContentSecurityPolicy();

        $this->assertStringContainsString(
            "script-src 'self' 'unsafe-inline' https://cdn.tailwindcss.com https://analytics.example https://matomo.example;",
            $csp
        );
    }
}
