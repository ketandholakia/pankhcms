<?php

namespace App\Controllers\Admin;

use App\Core\Uploads;
use App\Models\Media;
use Exception;

class MediaController
{
    public function index(): void
    {
        $query = Media::orderBy('created_at', 'desc');
        $search = $_GET['search'] ?? '';
        $type = $_GET['type'] ?? '';
        $date = $_GET['date'] ?? '';
        if ($search) {
            $like = '%' . escape_like((string) $search) . '%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw("original_name LIKE ? ESCAPE '|'", [$like])
                  ->orWhereRaw("filename LIKE ? ESCAPE '|'", [$like])
                  ->orWhereRaw("title LIKE ? ESCAPE '|'", [$like])
                  ->orWhereRaw("alt LIKE ? ESCAPE '|'", [$like])
                  ->orWhereRaw("description LIKE ? ESCAPE '|'", [$like]);
            });
        }
        if ($type) {
            $query->whereRaw("mime_type LIKE ? ESCAPE '|'", [escape_like((string) $type) . '%']);
        }
        if ($date) {
            $query->whereDate('created_at', $date);
        }

        // Hand-rolled pagination, same style as the admin pages index.
        $perPage = 50;
        $pageNum = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
        $total = (int) $query->count();
        $media = $query->skip(($pageNum - 1) * $perPage)->take($perPage)->get();
        $paginator = [
            'current' => $pageNum,
            'last' => max(1, (int) ceil($total / $perPage)),
            'total' => $total,
            'perPage' => $perPage,
        ];
        echo \Flight::get('blade')->render('admin.media.index', compact('media', 'search', 'type', 'date', 'paginator'));
    }

    public function upload(): void
    {
        // Validation and storage rules live in App\Core\Uploads ("media"
        // profile: images + PDF, 20 MB, images must decode).
        $file = $_FILES['file'] ?? null;
        $stored = Uploads::store($file, 'media');
        if (!$stored['ok']) {
            $this->jsonResponse(['error' => $stored['error'] . '.'], $stored['status']);
            return;
        }

        try {
            $media = self::recordUpload($file, $stored);
        } catch (\Throwable $e) {
            @unlink($stored['path']);
            error_log('Media upload: failed to create media record: ' . $e->getMessage());
            $this->jsonResponse(['error' => 'Failed to save.'], 500);
            return;
        }
        $this->jsonResponse(['success' => true, 'media' => $media], 201);
    }

    /**
     * Create the media-library row for a file stored by
     * App\Core\Uploads::store(), so it is listed in the media grid and
     * covered by the "still in use" delete guard. Shared by
     * MediaController::upload() and the editor image endpoint
     * (UploadController).
     *
     * @param array $file   the $_FILES entry (for the original name)
     * @param array $stored a successful Uploads::store() result
     */
    public static function recordUpload(array $file, array $stored): Media
    {
        return Media::create([
            'filename' => $stored['filename'],
            'original_name' => isset($file['name']) ? substr((string) $file['name'], 0, 255) : null,
            'mime_type' => $stored['mime'],
            'size' => $stored['size'],
            'url' => $stored['url'],
        ]);
    }

    public function delete($id): void
    {
        $media = Media::find($id);
        if (!$media) {
            $this->jsonResponse(['error' => 'Media not found.'], 404);
            return;
        }

        // Content-integrity guard: a media file that is still referenced
        // by pages, global blocks or settings must not be deleted — the
        // references would instantly become broken images.
        $references = $this->findMediaReferences($media);
        if ($references !== []) {
            $this->jsonResponse([
                'error' => 'This file is still in use and was not deleted. Remove it from the places listed first.',
                'references' => $references,
            ], 409);
            return;
        }

        // Resolve the file from the stored filename; the base directory
        // comes from the media URL prefix — editor uploads live in
        // public/uploads/editor/, everything else in public/uploads/media/.
        // Never trust the stored path directly: verify with realpath
        // containment before unlinking.
        $url = (string) $media->url;
        if (str_starts_with($url, '/uploads/editor/')) {
            $mediaDir = dirname(__DIR__, 3) . '/public/uploads/editor/';
        } else {
            $mediaDir = dirname(__DIR__, 3) . '/public/uploads/media/';
        }
        $dirReal = realpath($mediaDir);
        $fileReal = $dirReal === false
            ? false
            : realpath($mediaDir . basename((string) $media->filename));
        if ($fileReal !== false && is_file($fileReal) && str_starts_with($fileReal, $dirReal . DIRECTORY_SEPARATOR)) {
            unlink($fileReal);
        }
        $media->delete();
        \App\Middleware\PageCache::clear();
        $this->jsonResponse(['success' => true]);
    }

    /**
     * Find live content that references this media file's URL. Scans:
     * page featured_image (exact) + page content_json/content and global
     * block content (boundary-aware substring, so "/a.png" never matches
     * "/a.png.png"-style names or filename fragments), and every settings
     * value (logo_path, favicon_path, og images, ...).
     *
     * @return string[] human-readable reference descriptions; empty = safe to delete
     */
    private function findMediaReferences(Media $media): array
    {
        $url = trim((string) $media->url);
        if ($url === '') {
            return [];
        }

        $references = [];

        foreach (\App\Models\Page::select('id', 'title', 'slug', 'featured_image', 'content', 'content_json')->get() as $page) {
            if ((string) $page->featured_image === $url) {
                $references[] = 'Page "' . $page->title . '" (featured image)';
                continue;
            }
            if (self::contentReferencesUrl((string) $page->content_json, $url)
                || self::contentReferencesUrl((string) $page->content, $url)) {
                $references[] = 'Page "' . $page->title . '" (content)';
            }
        }

        foreach (\App\Models\GlobalBlock::select('id', 'title', 'content')->get() as $block) {
            if (self::contentReferencesUrl((string) $block->content, $url)) {
                $references[] = 'Global block "' . $block->title . '"';
            }
        }

        try {
            foreach (\Illuminate\Database\Capsule\Manager::table('settings')->get() as $setting) {
                if (self::contentReferencesUrl((string) $setting->value, $url)) {
                    $references[] = 'Setting "' . $setting->key . '"';
                }
            }
        } catch (\Throwable $e) {
            // Settings table unavailable: do not block deletion on it.
        }

        return $references;
    }

    /**
     * Whether $haystack references exactly $url. Matches the full URL and
     * its site-relative form ("uploads/media/x.png" without the leading
     * slash, as hand-authored markup may write it). Every occurrence must
     * be followed by a non-name character (end, quote, space, ?, #, /,
     * >, ...) — a longer filename that merely extends a shorter one
     * (abc1234.png vs abc123.png) is NOT a match, so deletion is never
     * blocked by filename-substring false positives. The relative needle
     * additionally requires a non-name character BEFORE it, so
     * "photo-uploads/media/x.png" cannot match either.
     *
     * JSON-encoded content stores "/" as "\/", so the match also runs
     * against the backslash-unescaped form of the haystack; otherwise
     * every block-encoded reference would be invisible.
     */
    public static function contentReferencesUrl(string $haystack, string $url): bool
    {
        if ($url === '' || $haystack === '') {
            return false;
        }

        $needles = [$url];
        $relative = ltrim($url, '/');
        if ($relative !== $url) {
            $needles[] = $relative;
        }

        $haystacks = [$haystack, str_replace('\\', '', $haystack)];

        foreach ($haystacks as $candidate) {
            foreach ($needles as $index => $needle) {
                $offset = 0;
                while (($pos = strpos($candidate, $needle, $offset)) !== false) {
                    $next = $candidate[$pos + strlen($needle)] ?? '';
                    $prev = $pos > 0 ? $candidate[$pos - 1] : '';
                    $nameChars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789._-';

                    $rightOk = $next === '' || !str_contains($nameChars, $next);
                    // The full path carries its own "/" boundary; the
                    // relative form needs an explicit left check so a
                    // longer prefixed path ("photo-uploads/...") cannot match.
                    $leftOk = $index === 0 || $prev === '' || !str_contains($nameChars, $prev);

                    if ($rightOk && $leftOk) {
                        return true;
                    }
                    $offset = $pos + 1;
                }
            }
        }

        return false;
    }

    public function picker(): void
    {
        $query = Media::orderBy('created_at', 'desc');
        $search = $_GET['search'] ?? '';
        $type = $_GET['type'] ?? '';
        $date = $_GET['date'] ?? '';
        if ($search) {
            $like = '%' . escape_like((string) $search) . '%';
            $query->where(function ($q) use ($like) {
                $q->whereRaw("original_name LIKE ? ESCAPE '|'", [$like])
                  ->orWhereRaw("filename LIKE ? ESCAPE '|'", [$like])
                  ->orWhereRaw("title LIKE ? ESCAPE '|'", [$like])
                  ->orWhereRaw("alt LIKE ? ESCAPE '|'", [$like])
                  ->orWhereRaw("description LIKE ? ESCAPE '|'", [$like]);
            });
        }
        if ($type) {
            $query->whereRaw("mime_type LIKE ? ESCAPE '|'", [escape_like((string) $type) . '%']);
        }
        if ($date) {
            $query->whereDate('created_at', $date);
        }

        $perPage = 50;
        $pageNum = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
        $total = (int) $query->count();
        $media = $query->skip(($pageNum - 1) * $perPage)->take($perPage)->get();
        if (isset($_GET['ajax'])) {
            // Render only the media grid for AJAX
            foreach ($media as $item) {
                echo '<div class="col-6 col-md-3 col-lg-2 mb-3">';
                echo '<div class="card">';
                if (strpos($item->mime_type, 'image/') === 0) {
                    echo '<img src="' . htmlspecialchars((string) $item->url, ENT_QUOTES, 'UTF-8') . '" class="card-img-top" style="height:120px;object-fit:cover">';
                } else {
                    echo '<div class="card-body text-center"><span class="text-muted">' . htmlspecialchars($item->mime_type) . '</span></div>';
                }
                echo '<div class="card-body p-2 text-center">';
                echo '<button type="button" class="btn btn-sm btn-success media-picker-select-btn" data-id="' . (int) $item->id . '" data-url="' . htmlspecialchars((string) $item->url, ENT_QUOTES, 'UTF-8') . '">Select</button>';
                echo '</div></div></div>';
            }
            exit;
        }
        $paginator = [
            'current' => $pageNum,
            'last' => max(1, (int) ceil($total / $perPage)),
            'total' => $total,
            'perPage' => $perPage,
        ];
        echo \Flight::get('blade')->render('admin.media.picker', compact('media', 'paginator'));
    }

    private function jsonResponse(array $data, int $status = 200): void
    {
        // Flight::json() re-sets the response status from its $code
        // parameter (default 200) — the status must travel WITH the json
        // call, not be set beforehand, or error responses ship as 200.
        \Flight::json($data, $status);
    }
}
