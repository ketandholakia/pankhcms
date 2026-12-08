<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use App\Core\Bootstrap;

/**
 * The starter theme's block partials print block content as raw HTML —
 * they must pass it through sanitize_html() in EVERY render path:
 * a model-shaped $block (->content) and the blocks_html() data shape
 * ($data['text']), so <script>, event handlers and javascript: URLs
 * from legacy/imported rows never reach the page.
 */
class ThemeBlockSanitizationTest extends TestCase
{
    private const EVIL_CONTENT =
        '<p>Safe block paragraph</p>'
        . '<script>alert(1)</script>'
        . '<img src=x onerror=alert(2)>'
        . '<a href="javascript:alert(3)">evil link</a>'
        . '<strong>block bold</strong>';

    private const BLOCK_VIEWS = [
        'blocks.custom',
        'blocks.hero',
        'blocks.faq',
        'blocks.cta',
        'blocks.gallery',
        'blocks.team',
        'blocks.testimonials',
        'blocks.contact',
    ];

    public static function setUpBeforeClass(): void
    {
        putenv('PHPUNIT_TEST=1');
        $_SERVER['REQUEST_URI'] = $_SERVER['REQUEST_URI'] ?? '/';

        $helpers = new \ReflectionMethod(Bootstrap::class, 'loadHelpers');
        $helpers->invoke(null);

        $initBlade = new \ReflectionMethod(Bootstrap::class, 'initBlade');
        $initBlade->invoke(null);
    }

    private function assertSanitized(string $view, string $html): void
    {
        $this->assertStringNotContainsString('<script>alert', $html, "$view leaked an inline script tag");
        $this->assertStringNotContainsString('alert(1)', $html, "$view leaked script content");
        $this->assertStringNotContainsString('onerror', $html, "$view leaked an event handler");
        $this->assertStringNotContainsString('javascript:', $html, "$view leaked a javascript: URL");

        $this->assertStringContainsString('Safe block paragraph', $html, "$view dropped safe content");
        $this->assertStringContainsString('<strong>block bold</strong>', $html, "$view mangled safe markup");
    }

    public function test_block_partials_sanitize_model_shaped_content()
    {
        foreach (self::BLOCK_VIEWS as $view) {
            $html = \Flight::get('blade')->render($view, [
                'block' => (object) [
                    'title' => 'Block Title',
                    'content' => self::EVIL_CONTENT,
                ],
            ]);

            $this->assertSanitized($view, $html);
            $this->assertStringContainsString('Block Title', $html, "$view must render the title");
        }
    }

    public function test_block_partials_sanitize_blocks_html_data_shape()
    {
        // blocks_html() passes string content through render_string_block()
        // into $data['text'] — the partial must sanitize it again and must
        // not fatal on the missing $block variable.
        foreach (self::BLOCK_VIEWS as $view) {
            $html = \Flight::get('blade')->render($view, [
                'data' => [
                    'title' => 'Data Block Title',
                    'text' => self::EVIL_CONTENT,
                    'block' => null,
                ],
            ]);

            $this->assertSanitized($view, $html);
            $this->assertStringContainsString('Data Block Title', $html, "$view must render the data-shape title");
        }
    }

    public function test_block_partials_render_empty_without_crashing_when_no_variables()
    {
        // Neither $block nor $data present: the ?? fallbacks must keep the
        // partial rendering (empty) instead of warning/fataling.
        foreach (self::BLOCK_VIEWS as $view) {
            $html = \Flight::get('blade')->render($view, []);
            $this->assertStringContainsString('<section', $html, "$view must render an empty section shell");
        }
    }
}
