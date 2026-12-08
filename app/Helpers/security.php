<?php

// Client IP resolution, password policy, sessions and CSRF.
// Loaded by app/Helpers/functions.php (composer "files" autoload).

if (!function_exists('cidr_match')) {
    function cidr_match(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr, 2);
        if (count($parts) !== 2) {
            return false;
        }

        [$subnet, $bits] = $parts;
        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $bits = (int) $bits;
        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $bytes = intdiv($bits, 8);
        $remainder = $bits % 8;

        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) {
            return false;
        }

        if ($remainder > 0) {
            $mask = (0xFF << (8 - $remainder)) & 0xFF;
            return ((ord($ipBin[$bytes]) ^ ord($subnetBin[$bytes])) & $mask) === 0;
        }

        return true;
    }
}

if (!function_exists('ip_in_list')) {
    /**
     * Match an IP against a list of literal IPs and CIDR ranges.
     */
    function ip_in_list(string $ip, array $list): bool
    {
        foreach ($list as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            if (str_contains($entry, '/')) {
                if (cidr_match($ip, $entry)) {
                    return true;
                }
            } elseif (strcasecmp($ip, $entry) === 0) {
                return true;
            }
        }
        return false;
    }
}

if (!function_exists('client_ip')) {
    /**
     * Resolve the client IP. Exactly ONE forwarding header is ever
     * trusted, chosen by TRUSTED_PROXY_HEADER (X-Forwarded-For by
     * default; X-Real-IP and CF-Connecting-IP are also allowed), and it
     * is only honored when REMOTE_ADDR itself is a trusted proxy
     * (TRUSTED_PROXIES, comma-separated IPs/CIDRs). Reading several
     * headers at once would let a client pick whichever header the
     * proxy does not overwrite. For X-Forwarded-For the rightmost
     * untrusted address in the chain is returned, so a client cannot
     * spoof an arbitrary IP by injecting extra entries.
     */
    function client_ip(): string
    {
        $remote = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';

        $trustedRaw = trim((string) env('TRUSTED_PROXIES', ''));
        if ($trustedRaw === '') {
            return $remote;
        }

        $trusted = array_map('trim', explode(',', $trustedRaw));
        if (!ip_in_list($remote, $trusted)) {
            return $remote;
        }

        // Only the configured header is read; an unknown configured
        // header falls back to REMOTE_ADDR rather than guessing.
        $allowedHeaders = ['X-FORWARDED-FOR', 'X-REAL-IP', 'CF-CONNECTING-IP'];
        $header = strtoupper(trim((string) env('TRUSTED_PROXY_HEADER', 'X-Forwarded-For')));
        if (!in_array($header, $allowedHeaders, true)) {
            return $remote;
        }
        $serverKey = 'HTTP_' . str_replace('-', '_', $header);
        $raw = trim((string) ($_SERVER[$serverKey] ?? ''));
        if ($raw === '') {
            return $remote;
        }

        if ($header === 'X-FORWARDED-FOR') {
            // Walk from the rightmost (closest to our proxy) backwards;
            // the first address that is not itself a trusted proxy is
            // the client.
            $chain = array_map('trim', explode(',', $raw));
            for ($i = count($chain) - 1; $i >= 0; $i--) {
                $candidate = $chain[$i];
                if (!filter_var($candidate, FILTER_VALIDATE_IP)) {
                    continue;
                }
                if (!ip_in_list($candidate, $trusted)) {
                    return $candidate;
                }
            }
            return $remote;
        }

        // Single-value headers (X-Real-IP, CF-Connecting-IP): the value
        // is set by the trusted proxy itself, so accept a valid IP that
        // is not one of our own proxies.
        if (filter_var($raw, FILTER_VALIDATE_IP) && !ip_in_list($raw, $trusted)) {
            return $raw;
        }

        return $remote;
    }
}

if (!function_exists('password_policy_errors')) {
    function password_policy_errors(string $password): array
    {
        $errors = [];
        if (strlen($password) < 10) {
            $errors[] = 'Password must be at least 10 characters.';
        }
        if (!preg_match('/[a-z]/', $password)) {
            $errors[] = 'Password must include a lowercase letter.';
        }
        if (!preg_match('/[A-Z]/', $password)) {
            $errors[] = 'Password must include an uppercase letter.';
        }
        if (!preg_match('/\d/', $password)) {
            $errors[] = 'Password must include a number.';
        }
        if (!preg_match('/[^a-zA-Z0-9]/', $password)) {
            $errors[] = 'Password must include a symbol.';
        }

        return $errors;
    }
}

if (!function_exists('session_init')) {
    function session_init(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }

        $appUrl = (string) env('APP_URL', '');
        $isSecure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
            || str_starts_with($appUrl, 'https://');

        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.cookie_samesite', 'Lax');
        ini_set('session.cookie_secure', $isSecure ? '1' : '0');

        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'domain' => '',
            'secure' => $isSecure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);

        session_start();
    }
}

if (!function_exists('csrf_token')) {
    function csrf_token(): string
    {
        session_init();

        if (empty($_SESSION['_csrf_token']) || !is_string($_SESSION['_csrf_token'])) {
            $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['_csrf_token'];
    }
}

if (!function_exists('csrf_field')) {
    function csrf_field(): string
    {
        $token = csrf_token();
        return '<input type="hidden" name="_csrf" value="' . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
    }
}

if (!function_exists('csrf_verify')) {
    function csrf_verify(): bool
    {
        session_init();

        $expected = $_SESSION['_csrf_token'] ?? '';
        if (!is_string($expected) || $expected === '') {
            return false;
        }

        $provided = $_POST['_csrf']
            ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? null);

        if (!is_string($provided) || $provided === '') {
            return false;
        }

        return hash_equals($expected, $provided);
    }
}

if (!function_exists('csrf_require')) {
    function csrf_require(): void
    {
        if (csrf_verify()) {
            return;
        }

        $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
        $isJson = str_contains($accept, 'application/json')
            || (($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'XMLHttpRequest');

        // Mirror Flight's own convention: don't exit under PHPUnit so
        // tests can assert on the 403 response.
        $actuallyExit = empty(getenv('PHPUNIT_TEST'));

        if (class_exists('Flight')) {
            if ($isJson) {
                \Flight::response()->status(403);
                \Flight::json(['error' => 'CSRF token mismatch'], 403);
                if ($actuallyExit) {
                    exit;
                }
                return;
            }

            \Flight::halt(403, 'CSRF token mismatch', $actuallyExit);
            if ($actuallyExit) {
                exit;
            }
            return;
        }

        http_response_code(403);
        echo 'CSRF token mismatch';
        if ($actuallyExit) {
            exit;
        }
    }
}
