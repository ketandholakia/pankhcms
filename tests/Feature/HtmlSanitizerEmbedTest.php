<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use App\Controllers\Admin\SettingsController;
use App\Core\Bootstrap;
use App\Core\HtmlSanitizer;

/**
 * The iframe embed allowlist: only https sources on the exact hosts and
 * path shapes in HtmlSanitizer::EMBED_HOSTS survive sanitization, with a
 * fixed attribute set and forced security attributes. Everything else is
 * removed entirely; forms/svg/object/embed/style/script stay dropped.
 */
class HtmlSanitizerEmbedTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        putenv('PHPUNIT_TEST=1');
        $_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';

        $helpers = new \ReflectionMethod(Bootstrap::class, 'loadHelpers');
        $helpers->invoke(null);

        $initBlade = new \ReflectionMethod(Bootstrap::class, 'initBlade');
        $initBlade->invoke(null);
    }

    protected function tearDown(): void
    {
        \Illuminate\Database\Capsule\Manager::table('settings')
            ->where('key', 'contact_map_embed_url')
            ->delete();
        setting_cache_reset();
        putenv('PHPUNIT_TEST');
        parent::tearDown();
    }

    private function swapRequestData(array $data): void
    {
        $request = new \flight\net\Request();
        $request->url = '/admin/settings';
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

    public function test_is_allowed_embed_url_accepts_only_allowlisted_https_sources()
    {
        $allowed = [
            'https://www.youtube.com/embed/dQw4w9WgXcQ',
            'https://youtube.com/embed/dQw4w9WgXcQ',
            'https://www.youtube-nocookie.com/embed/xyz',
            'https://player.vimeo.com/video/76979871',
            'https://www.google.com/maps/embed?pb=abc',
            'https://www.youtube.com/embed/x?list=PL123', // query is fine
        ];
        foreach ($allowed as $url) {
            $this->assertTrue(HtmlSanitizer::isAllowedEmbedUrl($url), "must allow: $url");
        }

        $rejected = [
            '',
            'http://www.youtube.com/embed/x',              // not https
            '//www.youtube.com/embed/x',                   // protocol-relative
            'javascript:alert(1)',
            'data:text/html;base64,PHNjcmlwdD4=',
            'blob:https://www.youtube.com/x',
            'https://youtube.com.evil.com/embed/x',        // suffix host
            'https://evil.com/youtube.com/embed/x',        // allowed host only in path
            'https://www.youtube.com@evil.com/embed/x',    // userinfo
            'https://user:pass@www.youtube.com/embed/x',
            'https://www.youtube.com:8443/embed/x',        // non-default port
            'https://www.youtube.com/watch?v=x',           // wrong path
            'https://www.google.com/maps?q=NY&output=embed', // legacy maps form
            'https://maps.google.com/maps/embed?pb=abc',   // unlisted host
            'https://evil.example/embed',
            '/only-relative',
        ];
        foreach ($rejected as $url) {
            $this->assertFalse(HtmlSanitizer::isAllowedEmbedUrl($url), "must reject: $url");
        }
    }

    public function test_mixed_case_allowed_host_is_accepted()
    {
        $out = HtmlSanitizer::sanitize('<iframe src="https://WWW.YOUTUBE.COM/embed/dQw4w9WgXcQ" width="560" height="315"></iframe>');

        $this->assertStringContainsString('youtube.com/embed', strtolower($out));
        $this->assertStringContainsString('sandbox=', $out);
    }

    public function test_allowed_embeds_keep_only_permitted_attributes_and_force_security_ones()
    {
        $out = HtmlSanitizer::sanitize(
            '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" width="560" height="315" title="Intro"'
            . ' allow="autoplay; encrypted-media" style="border:0" onload="alert(1)"'
            . ' srcdoc="<p>evil</p>" id="frame" class="wide">fallback text</iframe>'
        );

        // Permitted author attributes survive.
        $this->assertStringContainsString('src="https://www.youtube.com/embed/dQw4w9WgXcQ"', $out);
        $this->assertStringContainsString('width="560"', $out);
        $this->assertStringContainsString('height="315"', $out);
        $this->assertStringContainsString('title="Intro"', $out);

        // Forced security attributes are present.
        $this->assertStringContainsString(
            'sandbox="allow-scripts allow-same-origin allow-presentation allow-popups"',
            $out
        );
        $this->assertStringContainsString('loading="lazy"', $out);
        $this->assertStringContainsString('referrerpolicy="strict-origin-when-cross-origin"', $out);

        // Everything else is gone (children included).
        $this->assertStringNotContainsString('onload', $out);
        $this->assertStringNotContainsString('style=', $out);
        $this->assertStringNotContainsString('allow="', $out);
        $this->assertStringNotContainsString('srcdoc', $out);
        $this->assertStringNotContainsString('id=', $out);
        $this->assertStringNotContainsString('fallback text', $out);
    }

    public function test_disallowed_embeds_are_removed_entirely()
    {
        $cases = [
            'http://www.youtube.com/embed/x',
            '//www.youtube.com/embed/x',
            'javascript:alert(1)',
            'data:text/html;base64,PHNjcmlwdD4=',
            'https://youtube.com.evil.com/embed/x',
            'https://evil.com/youtube.com/embed/x',
            'https://www.youtube.com@evil.com/embed/x',
            'https://www.youtube.com:8443/embed/x',
            'https://www.youtube.com/watch?v=x',
            "https://www.youtube.com/embed/x y", // interior whitespace
            '',                                   // missing src
        ];

        foreach ($cases as $src) {
            $html = '<p>keep me</p><iframe src="' . $src . '" width="560"></iframe>';
            $out = HtmlSanitizer::sanitize($html);
            $this->assertStringNotContainsString('iframe', strtolower($out), "iframe must be removed for src: $src");
            $this->assertStringNotContainsString('width=', $out, "iframe must be removed for src: $src");
            $this->assertStringContainsString('<p>keep me</p>', $out);
        }

        // srcdoc without an allowed src is removed too.
        $out = HtmlSanitizer::sanitize('<iframe srcdoc="<script>alert(2)</script>"></iframe>');
        $this->assertStringNotContainsString('iframe', strtolower($out));
        $this->assertStringNotContainsString('alert', $out);
    }

    public function test_user_sandbox_value_is_overwritten_with_the_forced_one()
    {
        $out = HtmlSanitizer::sanitize(
            '<iframe src="https://player.vimeo.com/video/76979871" sandbox="allow-scripts"></iframe>'
        );

        $this->assertStringNotContainsString('sandbox="allow-scripts"', $out);
        $this->assertStringContainsString(
            'sandbox="allow-scripts allow-same-origin allow-presentation allow-popups"',
            $out
        );
    }

    public function test_form_svg_object_embed_style_script_stay_dropped()
    {
        // Note: libxml parses <embed> as a container, so content placed
        // after it would be swallowed with it (pre-existing parser
        // behaviour, not a sanitizer regression). The safe paragraph
        // therefore goes FIRST.
        $out = HtmlSanitizer::sanitize(
            '<p>kept</p>'
            . '<form action="/x"><input name="a"></form>'
            . '<svg onload="alert(1)"><circle r="4"/></svg>'
            . '<object data="/x"></object>'
            . '<embed src="/x">'
            . '<style>p{color:red}</style>'
            . '<script>alert(3)</script>'
        );

        foreach (['<form', '<svg', '<object', '<embed', '<style', '<script', 'alert'] as $needle) {
            $this->assertStringNotContainsString(strtolower($needle), strtolower($out));
        }
        $this->assertStringContainsString('<p>kept</p>', $out);
    }

    public function test_allowed_iframe_survives_blocks_json_round_trip_and_text_partial()
    {
        $html = '<p>Before</p>'
            . '<iframe src="https://www.youtube.com/embed/dQw4w9WgXcQ" width="560" height="315" allow="autoplay" srcdoc="<p>x</p>"></iframe>'
            . '<p>After</p>';

        $json = json_encode([['type' => 'text', 'html' => $html]]);
        $roundTripped = json_decode(HtmlSanitizer::sanitizeBlocksJson($json), true)[0]['html'];

        $rendered = \Flight::get('blade')->render('page-blocks.text', [
            'block' => ['type' => 'text', 'html' => $roundTripped],
        ]);

        $this->assertStringContainsString('src="https://www.youtube.com/embed/dQw4w9WgXcQ"', $rendered);
        $this->assertStringContainsString(
            'sandbox="allow-scripts allow-same-origin allow-presentation allow-popups"',
            $rendered
        );
        $this->assertStringContainsString('<p>Before</p>', $rendered);
        $this->assertStringContainsString('<p>After</p>', $rendered);
        $this->assertStringNotContainsString('srcdoc', $rendered);
        $this->assertStringNotContainsString('allow="', $rendered);
    }

    public function test_settings_reject_unsafe_map_url_and_keep_stored_value()
    {
        // Seed a safe stored value first.
        \Illuminate\Database\Capsule\Manager::table('settings')->updateOrInsert(
            ['key' => 'contact_map_embed_url'],
            ['value' => 'https://www.google.com/maps/embed?pb=original']
        );
        setting_cache_reset();

        $this->swapRequestData(['contact_map_embed_url' => 'https://evil.example/maps/embed']);
        \Flight::response()->status(200)->clearBody();
        SettingsController::update();

        $stored = \Illuminate\Database\Capsule\Manager::table('settings')
            ->where('key', 'contact_map_embed_url')->value('value');
        $this->assertSame(
            'https://www.google.com/maps/embed?pb=original',
            (string) $stored,
            'an unsafe map URL must not overwrite the stored value'
        );
    }

    public function test_settings_accept_safe_map_url()
    {
        $this->swapRequestData(['contact_map_embed_url' => 'https://www.google.com/maps/embed?pb=newvalue']);
        \Flight::response()->status(200)->clearBody();
        SettingsController::update();

        $stored = \Illuminate\Database\Capsule\Manager::table('settings')
            ->where('key', 'contact_map_embed_url')->value('value');
        $this->assertSame('https://www.google.com/maps/embed?pb=newvalue', (string) $stored);
    }

    public function test_render_time_falls_back_to_no_map_for_unsafe_stored_url()
    {
        // Store an unsafe URL directly, re-run the blade bootstrap, and
        // read the shared variable themes would render.
        \Illuminate\Database\Capsule\Manager::table('settings')->updateOrInsert(
            ['key' => 'contact_map_embed_url'],
            ['value' => 'https://evil.example/maps/embed?pb=x']
        );
        setting_cache_reset();
        $initBlade = new \ReflectionMethod(Bootstrap::class, 'initBlade');
        $initBlade->invoke(null);

        $this->assertSame('', $this->viewFactory()->shared('contact_map_embed_url'), 'an unsafe stored map URL must render as no map');

        // A safe stored value passes through untouched.
        \Illuminate\Database\Capsule\Manager::table('settings')->updateOrInsert(
            ['key' => 'contact_map_embed_url'],
            ['value' => 'https://www.google.com/maps/embed?pb=safe']
        );
        setting_cache_reset();
        $initBlade->invoke(null);

        // initBlade builds a NEW factory each run — re-read it.
        $this->assertSame('https://www.google.com/maps/embed?pb=safe', $this->viewFactory()->shared('contact_map_embed_url'));
    }

    private function viewFactory(): \Illuminate\View\Factory
    {
        $blade = \Flight::get('blade');
        $prop = (new \ReflectionClass($blade))->getProperty('factory');
        $prop->setAccessible(true);
        return $prop->getValue($blade);
    }
}
