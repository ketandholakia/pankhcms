<?php

// Theme assets, view resolution and block rendering.
// Loaded by app/Helpers/functions.php (composer "files" autoload).

if (!function_exists('theme_asset')) {
    function theme_asset(string $file): string
    {
        return \App\Core\Theme::asset($file);
    }
}

if (!function_exists('theme_view')) {
    /**
     * Resolve the first existing view from a list, with theme->default fallback.
     *
     * @param string $view Primary view name
     * @param string[] $fallbacks Additional view names
     */
    function theme_view(string $view, array $fallbacks = []): string
    {
        $blade = \Flight::get('blade');
        $candidates = array_merge([$view], $fallbacks);
        foreach ($candidates as $candidate) {
            if ($blade && method_exists($blade, 'exists') && $blade->exists($candidate)) {
                return $candidate;
            }
        }
        return $view;
    }
}

if (!function_exists('render_block')) {
    /**
     * Render a theme block by type.
     *
     * Usage: {!! render_block($block['type'], $block['settings'] ?? []) !!}
     */
    function render_block(string $type, $data = []): string
    {
        $type = trim($type);
        if ($type === '') {
            return '';
        }

        $view = theme_view('blocks.' . $type);

        $vars = [];
        if (is_array($data)) {
            // If associative, pass keys as variables; otherwise expose as $data
            $isAssoc = array_keys($data) !== range(0, count($data) - 1);
            $vars = $isAssoc ? $data : ['data' => $data];
        } else {
            $vars = ['data' => $data];
        }

        try {
            return (string) \Flight::get('blade')->render($view, $vars);
        } catch (\Throwable $e) {
            return '';
        }
    }
}

if (!function_exists('render_page_blocks')) {
    function render_page_blocks($blocks): string
    {
        if (!is_array($blocks)) {
            return '';
        }

        $html = '';
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }

            $type = trim((string) ($block['type'] ?? ''));
            if ($type === '' || $type === '__custom_fields') {
                continue;
            }

            $view = theme_view('page-blocks.' . $type);
            if (!\Flight::get('blade')->exists($view)) {
                continue;
            }

            try {
                $html .= (string) \Flight::get('blade')->render($view, ['block' => $block]);
            } catch (\Throwable $e) {
                error_log('render_page_blocks: failed to render block [' . $type . ']: ' . $e->getMessage());
            }
        }

        return $html;
    }
}
