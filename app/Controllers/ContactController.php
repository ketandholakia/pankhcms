<?php

namespace App\Controllers;

use App\Models\ContactMessage;
use Flight;

class ContactController
{
    /**
     * Display the contact form.
     */
    public static function show()
    {
        session_init();

        // Math captcha; the expected answer lives only in the session.
        $captcha = self::issueCaptcha();

        echo Flight::get('blade')->render('site.contact', [
            'captcha_a' => $captcha['a'],
            'captcha_b' => $captcha['b'],
        ]);
    }

    /**
     * Create a fresh math captcha question and remember the expected
     * answer in the session. Called by show() and after every submission
     * attempt (failed or successful) so each question can be answered at
     * most once — a wrong guess cannot be retried against the same
     * question, and a spent question is replaced immediately.
     */
    private static function issueCaptcha(): array
    {
        $a = random_int(1, 9);
        $b = random_int(1, 9);
        $_SESSION['contact_captcha_expected'] = (string) ($a + $b);

        return ['a' => $a, 'b' => $b];
    }

    /**
     * Handle the contact form submission.
     */
    public static function submit()
    {
        session_init();

        $request = Flight::request();
        $data = $request->data;

        // Array values would fatal the string handling below (trim() on
        // an array throws a TypeError) — reject them with a clean 422.
        foreach (['name', 'email', 'subject', 'message', 'captcha', 'website'] as $field) {
            if (isset($data->{$field}) && is_array($data->{$field})) {
                Flight::json(['error' => 'Invalid submission.'], 422);
                return;
            }
        }

        $errors = [];

        $ip = client_ip();

        // Per-IP rate limiting before any expensive work.
        if (!self::checkRateLimit($ip)) {
            Flight::json(['error' => 'Too many messages submitted. Please try again later.'], 429);
            return;
        }

        $name = trim((string) ($data->name ?? ''));
        $email = trim((string) ($data->email ?? ''));
        $subject = trim((string) ($data->subject ?? ''));
        $message = trim((string) ($data->message ?? ''));
        $providedCaptcha = trim((string) ($data->captcha ?? ''));

        if (!empty($data->website)) {
            // Honeypot filled in — treat as spam but stay silent about it.
            self::registerHit($ip);
            Flight::json(['error' => 'Invalid submission.'], 422);
            return;
        }

        if ($name === '') {
            $errors[] = 'Name is required.';
        }
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $errors[] = 'A valid email address is required.';
        }
        if ($message === '') {
            $errors[] = 'A message is required.';
        }

        // Max lengths keep stored messages (and notification emails)
        // bounded.
        if (mb_strlen($name) > 100) {
            $errors[] = 'Name must not exceed 100 characters.';
        }
        if (mb_strlen($email) > 254) {
            $errors[] = 'Email must not exceed 254 characters.';
        }
        if (mb_strlen($subject) > 200) {
            $errors[] = 'Subject must not exceed 200 characters.';
        }
        if (mb_strlen($message) > 5000) {
            $errors[] = 'Message must not exceed 5000 characters.';
        }

        $expectedCaptcha = isset($_SESSION['contact_captcha_expected']) ? (string) $_SESSION['contact_captcha_expected'] : '';
        $captchaFailed = false;
        if ($expectedCaptcha === '' || $providedCaptcha === '' || !hash_equals($expectedCaptcha, $providedCaptcha)) {
            $captchaFailed = true;
            $errors[] = 'Captcha answer is incorrect.';
        }

        if (!empty($errors)) {
            self::registerHit($ip);

            $response = ['error' => implode(' ', $errors)];
            if ($captchaFailed) {
                // The old question is burned either way — hand back a
                // fresh one so the form stays usable without a reload.
                $response['captcha'] = self::issueCaptcha();
            }

            Flight::json($response, 422);
            return;
        }

        self::registerHit($ip);

        // Privacy: store the anonymized IP by default (last IPv4 octet
        // / IPv6 interface identifier removed, same as page-view
        // tracking). Set CONTACT_STORE_FULL_IP=true only if the
        // message inbox genuinely needs the full address (abuse reports
        // to providers); the tradeoff is keeping identifying data for
        // every submitter instead of a /24-ish prefix.
        // env() dotenv-casts the literal true to a boolean — compare
        // through filter_var so both 'true' and true work.
        $storedIp = filter_var((string) env('CONTACT_STORE_FULL_IP', 'false'), FILTER_VALIDATE_BOOL)
            ? $ip
            : \App\Core\VisitTracker::anonymizeIp($ip);

        ContactMessage::create([
            'name'       => $name,
            'email'      => $email,
            'subject'    => $subject,
            'message'    => $message,
            'ip'         => $storedIp !== '' ? $storedIp : $ip,
            'user_agent' => (string) ($request->user_agent ?? ''),
        ]);

        self::sendContactNotificationEmail(
            $name,
            $email,
            $subject,
            $message,
            $ip,
            (string) ($request->user_agent ?? '')
        );

        // The question just answered is spent; issue the next one now so
        // the success JSON can carry it to the form without a reload.
        $freshCaptcha = self::issueCaptcha();

        Flight::json(['success' => true, 'captcha' => $freshCaptcha]);
    }

    /**
     * Simple per-IP file rate limit: max 5 submissions per 10 minutes.
     */
    private static function checkRateLimit(string $ip): bool
    {
        $data = self::readRateLimit($ip);
        return (int) $data['count'] < 5;
    }

    private static function registerHit(string $ip): void
    {
        $now = time();
        $window = 600; // 10 minutes

        $data = self::readRateLimit($ip);
        if ($now - (int) $data['first'] > $window) {
            $data = ['first' => $now, 'count' => 0];
        }
        $data['count'] = (int) $data['count'] + 1;

        $path = dirname(__DIR__, 2) . '/storage/cache/contact_rate/';
        if (!is_dir($path)) {
            @mkdir($path, 0755, true);
        }

        $file = $path . hash('sha256', 'contact|' . $ip) . '.json';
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

    private static function readRateLimit(string $ip): array
    {
        $file = dirname(__DIR__, 2) . '/storage/cache/contact_rate/' . hash('sha256', 'contact|' . $ip) . '.json';
        if (!is_file($file)) {
            return ['first' => time(), 'count' => 0];
        }

        $decoded = json_decode((string) @file_get_contents($file), true);
        return is_array($decoded) ? $decoded : ['first' => time(), 'count' => 0];
    }

    private static function sendContactNotificationEmail(
        string $name,
        string $email,
        string $subject,
        string $message,
        string $ip,
        string $userAgent
    ): void {
        $recipient = trim((string) setting('admin_email', ''));
        if ($recipient === '' || !filter_var($recipient, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $safeName = str_replace(["\r", "\n"], ' ', $name);
        $safeEmail = filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : 'no-reply@localhost';
        $siteName = (string) setting('site_name', 'PankhCMS');
        // Subject and site name end up in mail headers; strip CR/LF to
        // prevent header injection.
        $safeSubject = str_replace(["\r", "\n"], ' ', $subject);
        $safeSiteName = str_replace(["\r", "\n"], ' ', $siteName);
        $mailSubject = '[' . $safeSiteName . '] New Contact Message';
        if ($safeSubject !== '') {
            $mailSubject .= ': ' . $safeSubject;
        }

        $bodyLines = [
            'You received a new contact form submission.',
            '',
            'Name: ' . $name,
            'Email: ' . $email,
            'Subject: ' . ($subject !== '' ? $subject : '-'),
            'IP: ' . ($ip !== '' ? $ip : '-'),
            'User Agent: ' . ($userAgent !== '' ? $userAgent : '-'),
            '',
            'Message:',
            $message,
        ];
        $body = implode("\n", $bodyLines);

        // From is the configured site address (SMTP relays reject other
        // senders); the submitter's address travels in Reply-To and the
        // body. Mailer::send strips CR/LF from every header-bound value.
        \App\Core\Mailer::send($recipient, $mailSubject, $body, [
            'reply_to' => $safeEmail,
        ]);
    }
}