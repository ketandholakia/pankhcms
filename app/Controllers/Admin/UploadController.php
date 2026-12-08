<?php

namespace App\Controllers\Admin;

use App\Core\Uploads;

class UploadController
{
    public static function image()
    {
        header('Content-Type: application/json; charset=utf-8');

        $result = self::storeImage($_FILES['file'] ?? null, true);

        if (!$result['ok']) {
            http_response_code($result['status']);
            echo json_encode(['error' => $result['error']]);
            return;
        }

        echo json_encode(['url' => $result['url']]);
    }

    /**
     * Store a file that is already on disk (not a PHP upload) through the
     * editor rules. Kept so tests can drive the endpoint's logic with
     * temp files.
     *
     * @return array{ok: bool, status: int, error?: string, url?: string}
     */
    public static function storeUploadedImage(string $tmpPath, array $file): array
    {
        return self::storeImage(['tmp_name' => $tmpPath] + $file, false);
    }

    /**
     * Validate and store an editor image (App\Core\Uploads "editor"
     * profile), then register it in the media library so it shows up in
     * the grid and is covered by the "still in use" delete guard. If the
     * record cannot be created the file would be an orphan the media
     * grid can never manage — remove it and fail the upload.
     */
    private static function storeImage(?array $file, bool $requireUploadedFile): array
    {
        $stored = Uploads::store($file, 'editor', $requireUploadedFile);
        if (!$stored['ok']) {
            return $stored;
        }

        try {
            MediaController::recordUpload($file, $stored);
        } catch (\Throwable $e) {
            @unlink($stored['path']);
            error_log('Editor upload: failed to create media record: ' . $e->getMessage());
            return ['ok' => false, 'status' => 500, 'error' => 'Failed to save'];
        }

        return ['ok' => true, 'status' => 200, 'url' => $stored['url']];
    }
}
