<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use App\Controllers\Admin\MediaController;
use App\Controllers\Admin\PageController;
use App\Core\Bootstrap;
use App\Models\Media;
use App\Models\Page;

/**
 * Admin searches use LIKE with user-supplied terms: %, _ and \ must be
 * escaped (with a portable "ESCAPE '|'" clause) so a search for "100%"
 * matches only titles containing a literal "100%", and searches cannot
 * scan whole tables via wildcard-only terms.
 */
class LikeEscapingTest extends TestCase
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
        unset($_GET['q'], $_GET['search'], $_GET['page'], $_GET['type']);
        parent::tearDown();
    }

    private function searchPages(string $q): string
    {
        $_GET['q'] = $q;
        unset($_GET['page'], $_GET['type']);

        ob_start();
        (new PageController())->index();
        return (string) ob_get_clean();
    }

    private function searchMedia(string $search): string
    {
        $_GET['search'] = $search;
        unset($_GET['page'], $_GET['type'], $_GET['date']);

        ob_start();
        (new MediaController())->index();
        return (string) ob_get_clean();
    }

    public function test_escape_like_escapes_wildcards_and_backslash()
    {
        $this->assertSame('plain', escape_like('plain'));
        $this->assertSame('100|%', escape_like('100%'));
        $this->assertSame('a|_b', escape_like('a_b'));
        $this->assertSame('x|\\y', escape_like('x\\y'));
        // The escape marker itself is escaped so a literal "|" still matches.
        $this->assertSame('a||b', escape_like('a|b'));
    }

    public function test_percent_search_matches_only_literal_percent_titles()
    {
        $a = Page::create([
            'title' => '100% Discount',
            'slug' => 'like-esc-percent',
            'type' => 'page',
            'status' => 'draft',
            'content_json' => '[]',
        ]);
        $b = Page::create([
            'title' => '100x Discount',
            'slug' => 'like-esc-times',
            'type' => 'page',
            'status' => 'draft',
            'content_json' => '[]',
        ]);

        try {
            $html = $this->searchPages('100%');

            $this->assertStringContainsString('100% Discount', $html, 'literal 100% must match');
            $this->assertStringNotContainsString('100x Discount', $html, 'the % must not act as a wildcard');
        } finally {
            $a->delete();
            $b->delete();
        }
    }

    public function test_underscore_search_matches_only_literal_underscore_titles()
    {
        $a = Page::create([
            'title' => 'a_b Title',
            'slug' => 'like-esc-underscore',
            'type' => 'page',
            'status' => 'draft',
            'content_json' => '[]',
        ]);
        $b = Page::create([
            'title' => 'axb Title',
            'slug' => 'like-esc-x',
            'type' => 'page',
            'status' => 'draft',
            'content_json' => '[]',
        ]);

        try {
            $html = $this->searchPages('a_b');

            $this->assertStringContainsString('a_b Title', $html);
            $this->assertStringNotContainsString('axb Title', $html, 'the _ must not act as a wildcard');
        } finally {
            $a->delete();
            $b->delete();
        }
    }

    public function test_content_json_is_not_searched()
    {
        // Searching the unindexed JSON blob was removed: the search
        // covers title/slug only.
        $page = Page::create([
            'title' => 'Needle Free Page',
            'slug' => 'like-esc-content',
            'type' => 'page',
            'status' => 'draft',
            'content_json' => json_encode(['hidden' => 'secretzsq']),
        ]);

        try {
            $html = $this->searchPages('secretzsq');
            $this->assertStringNotContainsString('Needle Free Page', $html, 'content_json must not be searched');
        } finally {
            $page->delete();
        }
    }

    public function test_media_search_matches_only_literal_percent_names()
    {
        $m1 = Media::create([
            'filename' => 'like-esc-a.png',
            'original_name' => 'Report 100%.png',
            'mime_type' => 'image/png',
            'size' => 10,
            'url' => '/uploads/media/like-esc-a.png',
        ]);
        $m2 = Media::create([
            'filename' => 'like-esc-b.png',
            'original_name' => 'Report 100x.png',
            'mime_type' => 'image/png',
            'size' => 10,
            'url' => '/uploads/media/like-esc-b.png',
        ]);

        try {
            $html = $this->searchMedia('100%');

            $this->assertStringContainsString('Report 100%.png', $html);
            $this->assertStringNotContainsString('Report 100x.png', $html);
        } finally {
            $m1->delete();
            $m2->delete();
        }
    }
}
