<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;

/**
 * The page builder's dependency-free editor: the asset must exist, stay
 * small, and every bundled view must point at it — with no trace of the
 * removed third-party editor anywhere in code or views.
 */
class MiniEditorTest extends TestCase
{
    private function repoPath(string $relative): string
    {
        return dirname(__DIR__, 2) . '/' . $relative;
    }

    public function test_asset_exists_is_small_and_clean()
    {
        $path = $this->repoPath('public/assets/admin/mini-editor.js');

        $this->assertFileExists($path);
        $this->assertLessThan(40 * 1024, filesize($path), 'mini-editor.js must stay under 40 KB');

        $source = file_get_contents($path);
        $this->assertStringNotContainsString('tinymce', strtolower($source), 'the header comment must not mention the removed editor');
    }

    public function test_no_references_to_the_removed_editor_remain()
    {
        $dirs = ['app', 'views', 'themes', 'routes', 'config', 'public/assets/admin'];
        $offenders = [];

        foreach ($dirs as $dir) {
            $base = $this->repoPath($dir);
            if (!is_dir($base)) {
                continue;
            }

            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($base, \FilesystemIterator::SKIP_DOTS)
            );
            foreach ($iterator as $file) {
                if (!$file->isFile()) {
                    continue;
                }
                $content = @file_get_contents($file->getPathname());
                if ($content !== false && stripos($content, 'tinymce') !== false) {
                    $offenders[] = $dir . '/' . $file->getBasename();
                }
            }
        }

        $this->assertSame(
            [],
            $offenders,
            'references to the removed editor remain in: ' . implode(', ', $offenders)
        );
    }

    public function test_builder_views_use_the_mini_editor()
    {
        foreach (['create', 'edit'] as $view) {
            $source = file_get_contents($this->repoPath('views/admin/pages/' . $view . '.blade.php'));

            $this->assertStringContainsString('src="/assets/admin/mini-editor.js"', $source, "$view must load the mini editor");
            $this->assertStringContainsString('MiniEditor.attach(', $source, "$view must attach editors to text blocks");
            $this->assertStringContainsString('MiniEditor.saveAll(', $source, "$view must save editors on submit");
            $this->assertStringContainsString('MiniEditor.detachAll(', $source, "$view must detach editors before re-rendering");
            $this->assertStringContainsString("uploadUrl: '/admin/media/upload'", $source, "$view must wire the upload endpoint");

            $this->assertStringNotContainsString('/assets/tinymce', $source, "$view must not reference the removed editor");
            $this->assertStringNotContainsString('initTinyMCEEditors', $source, "$view must not keep the old init function");
        }
    }

    public function test_builder_views_escape_block_interpolations()
    {
        foreach (['create', 'edit'] as $view) {
            $source = file_get_contents($this->repoPath('views/admin/pages/' . $view . '.blade.php'));

            $this->assertStringContainsString("escapeHtml(b.html || '')", $source, "$view must escape block html");
            $this->assertStringContainsString("escapeHtml(b.title || '')", $source, "$view must escape the hero title");

            $this->assertStringNotContainsString('> ${b.html || \'\'}</textarea>', $source, "$view must not interpolate block html raw");
            $this->assertStringNotContainsString('>${b.html || \'\'}</textarea>', $source, "$view must not interpolate block html raw");
            $this->assertStringNotContainsString('value="${b.title || \'\'}"', $source, "$view must not interpolate the hero title raw");
        }
    }

    public function test_theme_header_default_logo_path_points_to_existing_asset()
    {
        $source = file_get_contents($this->repoPath('themes/pankhcmsstarter/views/partials/header.blade.php'));

        $this->assertStringContainsString("setting('logo_path', '/assets/pankhcms_logo.png')", $source);
        $this->assertStringNotContainsString('/public/assets/tinymce', $source);

        $this->assertFileExists($this->repoPath('public/assets/pankhcms_logo.png'));
    }
}
