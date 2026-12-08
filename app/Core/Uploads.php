<?php

namespace App\Core;

/**
 * The one place uploaded files are validated and stored.
 *
 * Every admin upload (editor images, media library, slider images, site
 * logo, favicon) goes through store() with a named profile, so the
 * rules cannot drift apart between controllers:
 *
 *  - the request must be a real PHP upload (is_uploaded_file), unless
 *    the caller is a test passing a temp file;
 *  - size is capped per profile;
 *  - the type is detected from the file contents (finfo), never from
 *    the client's filename or Content-Type, and must be in the
 *    profile's allowlist; the stored extension comes from that list;
 *  - every image must actually decode (getimagesize), which blocks
 *    polyglots and truncated payloads whose magic bytes spoof an image;
 *  - files get random names under public/uploads/<dir>/ with 0644
 *    permissions.
 *
 * To accept a new type or add an upload location, edit PROFILES.
 */
final class Uploads
{
    private const IMAGES = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
    ];

    /**
     * dir: subdirectory of public/uploads; prefix: filename prefix;
     * max: size cap in bytes; types: MIME => stored extension.
     */
    public const PROFILES = [
        'editor' => ['dir' => 'editor', 'prefix' => '', 'max' => 5 * 1024 * 1024, 'types' => self::IMAGES],
        'media' => ['dir' => 'media', 'prefix' => '', 'max' => 20 * 1024 * 1024, 'types' => self::IMAGES + ['application/pdf' => 'pdf']],
        'slider' => ['dir' => 'slider', 'prefix' => '', 'max' => 10 * 1024 * 1024, 'types' => self::IMAGES],
        'logo' => ['dir' => 'settings', 'prefix' => 'logo_', 'max' => 2 * 1024 * 1024, 'types' => self::IMAGES],
        'favicon' => ['dir' => 'settings', 'prefix' => 'favicon_', 'max' => 512 * 1024, 'types' => [
            'image/png' => 'png',
            'image/x-icon' => 'ico',
            'image/vnd.microsoft.icon' => 'ico',
        ]],
    ];

    /** Machine-readable failure codes (see store()'s return shape). */
    public const ERR_NO_FILE = 'no_file';
    public const ERR_INVALID_UPLOAD = 'invalid_upload';
    public const ERR_TOO_LARGE = 'too_large';
    public const ERR_INVALID_TYPE = 'invalid_type';
    public const ERR_INVALID_IMAGE = 'invalid_image';
    public const ERR_SAVE_FAILED = 'save_failed';

    private const FAILURES = [
        self::ERR_NO_FILE => [400, 'No file'],
        self::ERR_INVALID_UPLOAD => [400, 'Invalid upload'],
        self::ERR_TOO_LARGE => [413, 'File too large'],
        self::ERR_INVALID_TYPE => [400, 'Invalid type'],
        self::ERR_INVALID_IMAGE => [400, 'Invalid image'],
        self::ERR_SAVE_FAILED => [500, 'Failed to save'],
    ];

    /**
     * Validate and store one entry of $_FILES under a profile.
     *
     * $requireUploadedFile is true for real requests; tests pass false
     * so a plain temp file can stand in for a PHP upload.
     *
     * @return array{ok: true, status: int, url: string, filename: string, path: string, mime: string, size: int}
     *       | array{ok: false, status: int, code: string, error: string}
     */
    public static function store(?array $file, string $profile, bool $requireUploadedFile = true): array
    {
        if (!isset(self::PROFILES[$profile])) {
            throw new \InvalidArgumentException('Unknown upload profile: ' . $profile);
        }
        $rules = self::PROFILES[$profile];

        if ($file === null || !isset($file['tmp_name']) || (string) $file['tmp_name'] === '') {
            return self::fail(self::ERR_NO_FILE);
        }
        if (isset($file['error']) && (int) $file['error'] !== UPLOAD_ERR_OK) {
            return self::fail(in_array((int) $file['error'], [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? self::ERR_TOO_LARGE
                : self::ERR_INVALID_UPLOAD);
        }

        $tmpPath = (string) $file['tmp_name'];
        if ($requireUploadedFile ? !is_uploaded_file($tmpPath) : !is_file($tmpPath)) {
            return self::fail(self::ERR_INVALID_UPLOAD);
        }

        // The size on disk is authoritative; the array's size is only
        // what PHP reported for the request.
        $size = (int) (@filesize($tmpPath) ?: 0);
        if ($size > $rules['max']) {
            return self::fail(self::ERR_TOO_LARGE);
        }

        $mime = (string) ((new \finfo(FILEINFO_MIME_TYPE))->file($tmpPath) ?: '');
        if (!isset($rules['types'][$mime])) {
            return self::fail(self::ERR_INVALID_TYPE);
        }

        // finfo only reads magic bytes — an image must also decode.
        if (str_starts_with($mime, 'image/') && @getimagesize($tmpPath) === false) {
            return self::fail(self::ERR_INVALID_IMAGE);
        }

        $dir = self::uploadsRoot() . '/' . $rules['dir'];
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return self::fail(self::ERR_SAVE_FAILED);
        }

        $filename = $rules['prefix'] . bin2hex(random_bytes(16)) . '.' . $rules['types'][$mime];
        $path = $dir . '/' . $filename;

        $moved = $requireUploadedFile
            ? @move_uploaded_file($tmpPath, $path)
            : @rename($tmpPath, $path);
        if (!$moved) {
            return self::fail(self::ERR_SAVE_FAILED);
        }
        @chmod($path, 0644);

        return [
            'ok' => true,
            'status' => 200,
            'url' => '/uploads/' . $rules['dir'] . '/' . $filename,
            'filename' => $filename,
            'path' => $path,
            'mime' => $mime,
            'size' => $size,
        ];
    }

    public static function uploadsRoot(): string
    {
        return dirname(__DIR__, 2) . '/public/uploads';
    }

    private static function fail(string $code): array
    {
        [$status, $message] = self::FAILURES[$code];
        return ['ok' => false, 'status' => $status, 'code' => $code, 'error' => $message];
    }
}
