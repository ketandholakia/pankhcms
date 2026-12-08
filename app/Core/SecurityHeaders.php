<?php

namespace App\Core;

/**
 * Site-wide security headers shared by every response path.
 *
 * public/index.php registers these through Flight's before('start')
 * hook, but the anonymous page cache serves requests BEFORE the
 * framework starts — PageCache::serveEarlyIfPossible() must send the
 * same headers itself, so the logic lives here and is called from both
 * places. The admin CSP stays in public/index.php: /admin is excluded
 * from the page cache, so it only ever ships through the normal path.
 */
class SecurityHeaders
{
    /**
     * Send the site-wide security headers for the current request.
     */
    public static function send(): void
    {
        foreach (self::headers() as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    /**
     * The HSTS policy: env-configurable so operators can opt out of
     * includeSubDomains (HSTS is domain-wide, including sibling
     * subdomains — enabling it here forces HTTPS on EVERY subdomain for
     * the max-age duration once a visitor's browser sees the header, so
     * a sibling service without HTTPS breaks). Defaults preserve the
     * previous behavior: one year with includeSubDomains. Setting
     * HSTS_MAX_AGE=0 disables the header entirely (the RFC-correct
     * opt-out).
     *
     * @return array<string, string>
     */
    public static function headers(): array
    {
        $headers = [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
        ];

        $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
        if ($isHttps) {
            $hsts = self::hstsValue();
            if ($hsts !== null) {
                $headers['Strict-Transport-Security'] = $hsts;
            }
        }

        return $headers;
    }

    /**
     * The Strict-Transport-Security header value, or null when HSTS is
     * disabled (max-age 0).
     */
    public static function hstsValue(): ?string
    {
        $maxAge = (int) env('HSTS_MAX_AGE', 31536000);
        if ($maxAge <= 0) {
            return null;
        }

        $includeSubDomains = filter_var(
            (string) env('HSTS_INCLUDE_SUBDOMAINS', 'true'),
            FILTER_VALIDATE_BOOL
        );

        return 'max-age=' . $maxAge . ($includeSubDomains ? '; includeSubDomains' : '');
    }

    /**
     * The Content-Security-Policy for the admin panel. 'unsafe-inline'
     * covers the bundled page-builder editor and the inline admin views; the
     * Tailwind Play CDN hosts the style engine the bundled admin views
     * load (<script src="https://cdn.tailwindcss.com">), so it must be
     * allowlisted in script-src or every admin page renders unstyled.
     * frame-src mirrors HtmlSanitizer's embed allowlist (the three embed
     * services = five exact origins) so admin previews of allowed embeds
     * render. CSP_EXTRA_SCRIPT_SRC appends additional script sources
     * (space/comma-separated) for operators embedding extra scripts;
     * bundling Tailwind locally instead is the way to drop the CDN.
     */
    public static function adminContentSecurityPolicy(): string
    {
        $extra = trim((string) env('CSP_EXTRA_SCRIPT_SRC', ''));
        if ($extra !== '') {
            $extra = ' ' . implode(' ', array_filter(array_map('trim', preg_split('/[\s,]+/', $extra) ?: [])));
        }

        return "default-src 'self'; script-src 'self' 'unsafe-inline' https://cdn.tailwindcss.com{$extra}; "
            . "style-src 'self' 'unsafe-inline'; img-src 'self' data: blob:; font-src 'self' data:; "
            . "connect-src 'self'; frame-src 'self' https://www.youtube.com https://youtube.com https://www.youtube-nocookie.com https://player.vimeo.com https://www.google.com; "
            . "object-src 'none'; base-uri 'self'; form-action 'self'";
    }
}
