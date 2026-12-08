<?php

// Environment, paths and translation.
// Loaded by app/Helpers/functions.php (composer "files" autoload).

if (!function_exists('base_path')) {
    /**
     * Return the base path of the project. Illuminate's SQLiteConnector
     * may call this helper when resolving relative paths.
     */
    function base_path(string $path = ''): string
    {
        $base = dirname(__DIR__, 2);
        return $path !== '' ? $base . DIRECTORY_SEPARATOR . ltrim($path, DIRECTORY_SEPARATOR) : $base;
    }
}

if (!function_exists('__')) {
    function __($key, $default = null)
    {
        return \App\Core\Translator::get($key, $default);
    }
}

if (!function_exists("env")) {
    function env($key, $default = null)
    {
        $value = null;

        if (is_string($key)) {
            if (array_key_exists($key, $_ENV)) {
                $value = $_ENV[$key];
            } elseif (array_key_exists($key, $_SERVER)) {
                $value = $_SERVER[$key];
            } else {
                $envValue = getenv($key);
                if ($envValue !== false) {
                    $value = $envValue;
                }
            }
        }

        if ($value === null) {
            return $default;
        }

        switch (strtolower($value)) {
            case "true":
            case "(true)":
                return true;
            case "false":
            case "(false)":
                return false;
            case "empty":
            case "(empty)":
                return "";
            case "null":
            case "(null)":
                return;
        }

        if (
            defined("STDIN") &&
            strlen($value) > 1 &&
            $value[0] === '"' &&
            $value[strlen($value) - 1] === '"'
        ) {
            return substr($value, 1, -1);
        }

        return $value;
    }
}

if (!function_exists('app_base_path')) {
    /**
     * The URL path the app is mounted at, from APP_URL, without a
     * trailing slash: "" for root installs, "/site" for
     * APP_URL=https://example.com/site.
     */
    function app_base_path(): string
    {
        return rtrim((string) (parse_url((string) env('APP_URL', ''), PHP_URL_PATH) ?? ''), '/');
    }
}

if (!function_exists('app_url_path')) {
    /**
     * Prefix an app-relative path ("/_v") with the base path, giving the
     * path a browser must request ("/site/_v" in a subdirectory install).
     */
    function app_url_path(string $path): string
    {
        return app_base_path() . '/' . ltrim($path, '/');
    }
}

if (!function_exists('app_request_path')) {
    /**
     * The request path relative to the app base path. APP_URL may point
     * at a subdirectory (https://example.com/site), in which case
     * /site/admin resolves to /admin. The base is stripped only on a
     * segment boundary, so /sitemap is not mistaken for /site + map.
     */
    function app_request_path(?string $uri = null): string
    {
        $path = parse_url($uri ?? ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';

        $basePath = app_base_path();
        if ($basePath !== '' && ($path === $basePath || str_starts_with($path, $basePath . '/'))) {
            $path = substr($path, strlen($basePath));
        }

        return $path === '' ? '/' : $path;
    }
}

if (!function_exists('path_in_section')) {
    /**
     * Whether an app-relative path is $section itself or lies beneath it,
     * matching whole segments: /admin and /admin/pages are in "/admin",
     * a public page at /administration is not.
     */
    function path_in_section(string $path, string $section): bool
    {
        $section = '/' . trim($section, '/');
        return $path === $section || str_starts_with($path, $section . '/');
    }
}

if (!function_exists('env_escape')) {
    /**
     * Escape a value for a double-quoted phpdotenv entry: backslashes
     * first, then quotes, then $ (variable interpolation), then newlines
     * as \n escape sequences. Used by the web installer.
     */
    function env_escape(string $value): string
    {
        $value = str_replace('\\', '\\\\', trim($value));
        $value = str_replace('"', '\"', $value);
        $value = str_replace('$', '\\$', $value);
        $value = str_replace("\r\n", '\n', $value);
        $value = str_replace(["\r", "\n"], '\n', $value);
        return '"' . $value . '"';
    }
}
