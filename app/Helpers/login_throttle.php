<?php

// File-based login throttling (per IP+account and per account).
// Loaded by app/Helpers/functions.php (composer "files" autoload).

if (!function_exists('login_throttle_key')) {
    function login_throttle_key(string $identifier, string $ip): string
    {
        $identifier = strtolower(trim($identifier));
        $ip = trim($ip);
        return hash('sha256', 'ip|' . $identifier . '|' . $ip);
    }
}

if (!function_exists('login_throttle_key_account')) {
    /**
     * Per-account throttle key — deliberately independent of the client
     * IP so an attacker rotating IPs cannot bypass per-account lockouts.
     */
    function login_throttle_key_account(string $identifier): string
    {
        return hash('sha256', 'acct|' . strtolower(trim($identifier)));
    }
}

if (!function_exists('login_throttle_prune')) {
    /**
     * Remove throttle files untouched for more than a day. Cheap enough
     * to call opportunistically (e.g. on failed logins).
     */
    function login_throttle_prune(int $maxAgeSeconds = 86400): void
    {
        $path = dirname(__DIR__, 2) . '/storage/cache/login_throttle/';
        if (!is_dir($path)) {
            return;
        }

        $cutoff = time() - $maxAgeSeconds;
        foreach (glob($path . '*.json') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < $cutoff) {
                @unlink($file);
            }
        }
    }
}

if (!function_exists('login_throttle_read')) {
    function login_throttle_read(string $key): array
    {
        $path = dirname(__DIR__, 2) . '/storage/cache/login_throttle/';
        $file = $path . $key . '.json';
        if (!is_file($file)) {
            return [];
        }

        $raw = file_get_contents($file);
        if ($raw === false) {
            return [];
        }

        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }
}

if (!function_exists('login_throttle_write')) {
    function login_throttle_write(string $key, array $data): void
    {
        $path = dirname(__DIR__, 2) . '/storage/cache/login_throttle/';
        if (!is_dir($path)) {
            mkdir($path, 0755, true);
        }

        $file = $path . $key . '.json';
        $fp = fopen($file, 'c+');
        if ($fp === false) {
            return;
        }

        if (flock($fp, LOCK_EX)) {
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, json_encode($data));
            fflush($fp);
            flock($fp, LOCK_UN);
        }

        fclose($fp);
    }
}

if (!function_exists('login_throttle_clear')) {
    function login_throttle_clear(string $key): void
    {
        $file = dirname(__DIR__, 2) . '/storage/cache/login_throttle/' . $key . '.json';
        if (is_file($file)) {
            unlink($file);
        }
    }
}

if (!function_exists('login_throttle_check')) {
    function login_throttle_check(string $key): array
    {
        $now = time();
        $data = login_throttle_read($key);
        $lockUntil = (int) ($data['lock_until'] ?? 0);

        if ($lockUntil > $now) {
            return ['allowed' => false, 'retry_after' => $lockUntil - $now];
        }

        return ['allowed' => true, 'retry_after' => 0];
    }
}

if (!function_exists('login_throttle_enforce_cap')) {
    /**
     * Global cap on throttle files: when more than \$max exist, delete
     * the oldest (by modification time) until only \$keep remain. An
     * attacker hammering login/reset endpoints with rotating identifiers
     * creates fresh files that login_throttle_prune() (1-day staleness)
     * never touches, so the directory also needs a size bound.
     *
     * @return int the number of files removed
     */
    function login_throttle_enforce_cap(int $max = 5000, int $keep = 4000): int
    {
        $dir = dirname(__DIR__, 2) . '/storage/cache/login_throttle/';
        $files = glob($dir . '*.json') ?: [];
        if (count($files) <= $max) {
            return 0;
        }

        usort($files, fn ($a, $b) => filemtime($a) <=> filemtime($b));

        $removed = 0;
        $excess = count($files) - $keep;
        for ($i = 0; $i < $excess; $i++) {
            if (is_file($files[$i]) && @unlink($files[$i])) {
                $removed++;
            }
        }

        return $removed;
    }
}

if (!function_exists('login_throttle_register_failure')) {
    function login_throttle_register_failure(string $key, int $maxAttempts = 5, int $window = 900): array
    {
        $now = time();

        $data = login_throttle_read($key);
        $first = (int) ($data['first'] ?? $now);
        $count = (int) ($data['count'] ?? 0);

        if ($now - $first > $window) {
            $first = $now;
            $count = 0;
        }

        $count++;

        $lockUntil = 0;
        if ($count > $maxAttempts) {
            $delay = (int) min(1800, pow(2, $count - $maxAttempts));
            $lockUntil = $now + $delay;
        }

        $data = [
            'first' => $first,
            'count' => $count,
            'lock_until' => $lockUntil,
            'last' => $now,
        ];

        login_throttle_write($key, $data);

        // Opportunistic cleanup of stale throttle files and, since fresh
        // flood files are never 'stale', the global size cap.
        if (random_int(1, 50) === 1) {
            login_throttle_prune();
            login_throttle_enforce_cap();
        }

        return ['locked' => $lockUntil > $now, 'retry_after' => max(0, $lockUntil - $now)];
    }
}
