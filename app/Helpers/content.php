<?php

// Slugs, HTML/URL/LIKE sanitizing and menu trees.
// Loaded by app/Helpers/functions.php (composer "files" autoload).

use App\Models\Page;

if (!function_exists('build_menu_tree')) {
    function build_menu_tree($items, $parent = null)
    {
        $branch = [];
        foreach ($items as $item) {
            if ($item->parent_id == $parent) {
                $children = build_menu_tree($items, $item->id);
                if ($children) {
                    $item->children = $children;
                }
                $branch[] = $item;
            }
        }
        return $branch;
    }
}

if (!function_exists("generate_slug")) {
    function generate_slug($text)
    {
        // Convert to lowercase
        $text = strtolower($text);

        // Replace non letters/digits with hyphen
        $text = preg_replace("/[^a-z0-9]+/", "-", $text);

        // Remove duplicate hyphens
        $text = trim($text, "-");

        return $text ?: "page";
    }
}

if (!function_exists('sanitize_html')) {
    /**
     * Sanitize untrusted HTML with an allowlist (no scripts, no event
     * handlers, only http/https/mailto/tel URLs).
     */
    function sanitize_html(string $html): string
    {
        return \App\Core\HtmlSanitizer::sanitize($html);
    }
}

if (!function_exists('safe_url')) {
    /**
     * Defence-in-depth for stored URLs echoed into href/src attributes:
     * return the URL only when it passes the scheme allowlist (http,
     * https, mailto, tel, or a relative path); otherwise the fallback.
     * Blocks javascript:, data:, vbscript: and control-character
     * obfuscations from old rows or plugins that bypass save-time
     * validation.
     */
    function safe_url(?string $url, string $fallback = '#'): string
    {
        $url = trim((string) $url);
        if ($url !== '' && \App\Core\HtmlSanitizer::isSafeUrl($url)) {
            return $url;
        }

        return $fallback;
    }
}

if (!function_exists('escape_like')) {
    /**
     * Escape a user-supplied value for use inside a LIKE pattern with an
     * explicit ESCAPE clause, so %, _ and \ match literally instead of
     * acting as wildcards. The pipe character is the escape marker
     * because a literal backslash cannot be written as the ESCAPE
     * character in SQL text that works on both SQLite and MySQL (MySQL
     * treats backslashes as escapes inside string literals, SQLite does
     * not). Use the matching "ESCAPE '|'" clause in whereRaw().
     */
    function escape_like(string $value): string
    {
        return strtr($value, [
            '\\' => '|\\',
            '%' => '|%',
            '_' => '|_',
            '|' => '||',
        ]);
    }
}

if (!function_exists("unique_slug")) {
    function unique_slug($title, $id = null)
    {
        $slug = generate_slug($title);
        $original = $slug;
        $i = 1;

        while (true) {
            $query = Page::where("slug", $slug);

            // Ignore current page when editing
            if ($id) {
                $query->where("id", "!=", $id);
            }

            if (!$query->exists()) {
                return $slug;
            }

            $slug = $original . "-" . $i++;
        }
    }
}
