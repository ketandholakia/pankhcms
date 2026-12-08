<?php

namespace App\Core;

/**
 * Allowlist HTML sanitizer for untrusted rich text (page/block content).
 *
 * Only safe tags and attributes survive; URL attributes are restricted to
 * http, https, mailto and tel schemes (relative URLs are kept). Event
 * handlers, scripts, styles and other active content are removed.
 *
 * <iframe> is the one deliberate exception: embeds from a NARROW https
 * host+path allowlist (YouTube, Vimeo, Google Maps) survive with every
 * attribute except src/title/width/height/allowfullscreen stripped and
 * loading/referrerpolicy/sandbox forced. Every other iframe is removed
 * entirely. Forms, objects, embeds and styles stay removed.
 */
class HtmlSanitizer
{
    /** Tags removed together with their content. */
    private const DROP_WITH_CONTENT = [
        'script', 'style', 'object', 'embed', 'noscript',
        'template', 'svg', 'math', 'title', 'head', 'form', 'base', 'meta',
        'link', 'applet', 'frame', 'frameset', 'xmp', 'plaintext',
    ];

    /**
     * The only embed sources a surviving <iframe> may point at: exact
     * lowercased host => required path prefix. https URLs only — extend
     * here to allow a new embed provider (and mirror it in
     * SecurityHeaders::adminContentSecurityPolicy's frame-src so admin
     * previews keep working).
     */
    private const EMBED_HOSTS = [
        'www.youtube.com' => '/embed/',
        'youtube.com' => '/embed/',
        'www.youtube-nocookie.com' => '/embed/',
        'player.vimeo.com' => '/video/',
        'www.google.com' => '/maps/embed',
    ];

    /** The only attributes a surviving <iframe> keeps from the author. */
    private const EMBED_ATTRS = ['src', 'title', 'width', 'height', 'allowfullscreen'];

    /** Tags kept as-is. Unknown tags are unwrapped (children kept). */
    private const ALLOWED_TAGS = [
        'p', 'br', 'hr', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'del', 'ins',
        'sub', 'sup', 'small', 'mark', 'abbr', 'cite', 'q', 'span', 'div',
        'blockquote', 'pre', 'code', 'kbd', 'samp', 'var',
        'ul', 'ol', 'li', 'dl', 'dt', 'dd',
        'a', 'img', 'figure', 'figcaption', 'picture', 'source',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td',
        'caption', 'colgroup', 'col',
        'video', 'audio', 'track', 'details', 'summary', 'time', 'address',
        'iframe',
    ];

    /** Attributes allowed on every element. */
    private const GLOBAL_ATTRS = ['class', 'title', 'lang', 'dir'];

    /** Attributes allowed per tag (merged with the global set). */
    private const TAG_ATTRS = [
        'a' => ['href', 'target', 'rel', 'name', 'hreflang'],
        'img' => ['src', 'srcset', 'sizes', 'alt', 'width', 'height', 'loading', 'decoding'],
        'iframe' => ['src', 'title', 'width', 'height', 'allowfullscreen'],
        'source' => ['src', 'srcset', 'sizes', 'media', 'type'],
        'video' => ['src', 'poster', 'width', 'height', 'controls', 'preload', 'muted', 'loop'],
        'audio' => ['src', 'controls', 'preload', 'loop'],
        'track' => ['src', 'kind', 'srclang', 'label'],
        'ol' => ['start', 'reversed', 'type'],
        'li' => ['value'],
        'th' => ['colspan', 'rowspan', 'scope', 'headers', 'abbr'],
        'td' => ['colspan', 'rowspan', 'headers'],
        'col' => ['span'],
        'colgroup' => ['span'],
        'time' => ['datetime'],
        'abbr' => ['title'],
        'blockquote' => ['cite'],
        'q' => ['cite'],
        'del' => ['cite', 'datetime'],
        'ins' => ['cite', 'datetime'],
        'details' => ['open'],
    ];

    /** URL-carrying attributes that must pass the scheme check. */
    private const URL_ATTRS = ['href', 'src', 'cite', 'poster', 'srcset'];

    public static function sanitize(string $html): string
    {
        $html = trim($html);
        if ($html === '') {
            return '';
        }

        $doc = new \DOMDocument();
        libxml_use_internal_errors(true);
        // The XML prolog forces UTF-8 parsing regardless of meta tags.
        $ok = $doc->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>', LIBXML_NOWARNING | LIBXML_NOERROR);
        libxml_clear_errors();
        if (!$ok) {
            // Fail closed: escaped text is always safe.
            return htmlspecialchars($html, ENT_QUOTES, 'UTF-8');
        }

        $out = '';
        $body = $doc->getElementsByTagName('body')->item(0);
        if ($body !== null) {
            $children = iterator_to_array($body->childNodes ?? []);
            foreach ($children as $child) {
                self::sanitizeNode($child);
            }
            foreach ($body->childNodes as $child) {
                $out .= $doc->saveHTML($child);
            }
        }

        return trim($out);
    }

    /**
     * Sanitize the rich-text fields ('html', 'text') of a content_blocks
     * JSON document. Non-string values and other keys pass through.
     * The JSON is re-encoded WITHOUT JSON_UNESCAPED_SLASHES so forward
     * slashes (e.g. "</script>") are emitted as "<\/script>".
     */
    public static function sanitizeBlocksJson(string $json): string
    {
        $blocks = json_decode($json, true);
        if (!is_array($blocks)) {
            return '[]';
        }

        $walk = function (array &$arr) use (&$walk): void {
            foreach ($arr as $key => &$value) {
                if (is_array($value)) {
                    $walk($value);
                } elseif (is_string($value) && in_array($key, ['html', 'text'], true)) {
                    $value = self::sanitize($value);
                }
            }
            unset($value);
        };
        $walk($blocks);

        return json_encode($blocks, JSON_UNESCAPED_UNICODE) ?: '[]';
    }

    private static function sanitizeNode(\DOMNode $node): void
    {
        if ($node->nodeType === XML_COMMENT_NODE) {
            $node->parentNode?->removeChild($node);
            return;
        }

        if ($node->nodeType !== XML_ELEMENT_NODE) {
            return;
        }

        $tag = strtolower($node->nodeName);

        if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
            $node->parentNode?->removeChild($node);
            return;
        }

        if (!in_array($tag, self::ALLOWED_TAGS, true)) {
            // Unknown tag: unwrap so inline content survives, then keep
            // sanitizing the (now re-parented) children.
            $children = iterator_to_array($node->childNodes ?? []);
            self::unwrap($node);
            foreach ($children as $child) {
                self::sanitizeNode($child);
            }
            return;
        }

        self::sanitizeAttributes($node, $tag);

        // iframes are the single embed exception: only allowlisted hosts
        // and paths survive, with a fixed attribute set and forced
        // security attributes. Everything else about the tag is dropped.
        if ($tag === 'iframe') {
            if (!self::isAllowedEmbedUrl((string) $node->getAttribute('src'))) {
                $node->parentNode?->removeChild($node);
                return;
            }

            foreach (iterator_to_array($node->attributes ?? []) as $attr) {
                if (!in_array(strtolower($attr->nodeName), self::EMBED_ATTRS, true)) {
                    $node->removeAttributeNode($attr);
                }
            }
            $node->setAttribute('loading', 'lazy');
            $node->setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
            $node->setAttribute('sandbox', 'allow-scripts allow-same-origin allow-presentation allow-popups');

            // An iframe never renders its children.
            while ($node->firstChild !== null) {
                $node->removeChild($node->firstChild);
            }
            return;
        }

        // Iterate a copy: children may be removed while walking.
        $children = iterator_to_array($node->childNodes ?? []);
        foreach ($children as $child) {
            self::sanitizeNode($child);
        }
    }

    private static function sanitizeAttributes(\DOMElement $node, string $tag): void
    {
        $allowed = array_merge(self::GLOBAL_ATTRS, self::TAG_ATTRS[$tag] ?? []);

        foreach (iterator_to_array($node->attributes ?? []) as $attr) {
            $name = strtolower($attr->nodeName);
            $value = (string) $attr->nodeValue;

            // Strip every event handler and anything namespaced.
            if (str_starts_with($name, 'on') || !in_array($name, $allowed, true)) {
                $node->removeAttributeNode($attr);
                continue;
            }

            if (in_array($name, self::URL_ATTRS, true)) {
                // srcset is a comma-separated list of "url descriptor"
                // candidates — every candidate must pass the scheme
                // check individually.
                $safe = $name === 'srcset'
                    ? self::isSafeSrcset($value)
                    : self::isSafeUrl($value);
                if (!$safe) {
                    $node->removeAttributeNode($attr);
                    continue;
                }
                if ($name === 'href' && $node->getAttribute('target') === '_blank') {
                    $node->setAttribute('rel', 'noopener noreferrer');
                }
            }
        }
    }

    /**
     * Accept only http, https, mailto, tel or scheme-less (relative) URLs.
     */
    public static function isSafeUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }

        // Control characters and whitespace are ignored by some parsers
        // when resolving schemes; strip them before inspecting.
        $clean = preg_replace('/[\x00-\x20\x7f]/', '', $url) ?? '';
        if ($clean === '') {
            return false;
        }

        if (str_contains($clean, ':')) {
            $scheme = strtolower(substr($clean, 0, strpos($clean, ':')));
            return in_array($scheme, ['http', 'https', 'mailto', 'tel'], true);
        }

        // "//host" inherits the page scheme; everything else is relative.
        return true;
    }

    /**
     * Whether $url may be used as an <iframe> embed source: an https URL
     * whose exact lowercased host and path prefix both match the
     * EMBED_HOSTS allowlist. Rejects http, protocol-relative, javascript:,
     * data:, blob:, userinfo (user@host), non-default ports, and any URL
     * carrying whitespace or control characters. Used by the sanitizer's
     * iframe handling and reusable by views/controllers (e.g. the contact
     * map setting).
     */
    public static function isAllowedEmbedUrl(string $url): bool
    {
        $url = trim($url);
        if ($url === '') {
            return false;
        }

        // Whitespace or control characters anywhere inside the URL are a
        // parser-confusion vector — reject outright.
        if (preg_match('/[\x00-\x20\x7f]/', $url)) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }

        // https only: no http, no protocol-relative "//host", no other
        // schemes (javascript:, data:, blob: ...).
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }

        // Credentials and non-default ports never belong on an embed.
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if (isset($parts['port'])) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || preg_match('/[\x00-\x20\x7f]/', $host)) {
            return false;
        }

        $path = (string) ($parts['path'] ?? '');
        foreach (self::EMBED_HOSTS as $allowedHost => $pathPrefix) {
            if ($host === $allowedHost && str_starts_with($path, $pathPrefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Validate a srcset value: it is a comma-separated list of
     * "url [descriptor]" candidates (e.g. "a.png 480w, b.png 2x"), and
     * EVERY candidate must individually pass the URL scheme check —
     * checking only the first would leave "a.png, javascript:..." live.
     */
    public static function isSafeSrcset(string $value): bool
    {
        foreach (explode(',', $value) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '') {
                return false;
            }

            // The URL is the first whitespace-separated token; the rest
            // ("480w", "2x", ...) is the descriptor.
            $parts = preg_split('/\s+/', $candidate) ?: [];
            $url = $parts[0] ?? '';

            if (!self::isSafeUrl($url)) {
                return false;
            }
        }

        return true;
    }

    private static function unwrap(\DOMNode $node): void
    {
        $parent = $node->parentNode;
        if ($parent === null) {
            return;
        }

        $children = iterator_to_array($node->childNodes ?? []);
        foreach ($children as $child) {
            $parent->insertBefore($child, $node);
        }
        $parent->removeChild($node);
    }
}
