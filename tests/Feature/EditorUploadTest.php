<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use App\Controllers\Admin\UploadController;
use App\Models\Media;

/**
 * The page-builder editor image endpoint must verify that an upload
 * really decodes as an image (not just that its magic bytes look like
 * one), and must register every stored file in the media library so the
 * "still in use" delete guard covers it.
 */
class EditorUploadTest extends TestCase
{
    /** 1x1 transparent PNG. */
    private const ONE_BY_ONE_PNG_B64 =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** @var string[] files created in public/uploads/editor/ by a test */
    private array $createdPaths = [];

    /** @var int[] Media rows created by a test */
    private array $mediaIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        putenv('PHPUNIT_TEST=1');
    }

    protected function tearDown(): void
    {
        foreach ($this->createdPaths as $path) {
            @unlink($path);
        }
        $this->createdPaths = [];

        if ($this->mediaIds !== []) {
            Media::whereIn('id', $this->mediaIds)->delete();
            $this->mediaIds = [];
        }

        putenv('PHPUNIT_TEST');
        parent::tearDown();
    }

    private function tempFile(string $content): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'editor-upload-');
        file_put_contents($tmp, $content);
        return $tmp;
    }

    private function track(string $url): string
    {
        $path = dirname(__DIR__, 2) . '/public' . $url;
        $this->createdPaths[] = $path;
        return $path;
    }

    public function test_valid_png_is_stored_and_registered_in_media_library()
    {
        $tmp = $this->tempFile(base64_decode(self::ONE_BY_ONE_PNG_B64));

        $result = UploadController::storeUploadedImage($tmp, [
            'name' => 'photo.png',
            'size' => strlen(base64_decode(self::ONE_BY_ONE_PNG_B64)),
        ]);

        $this->assertTrue($result['ok'], 'a real PNG must be accepted: ' . ($result['error'] ?? ''));
        $this->assertMatchesRegularExpression('#^/uploads/editor/[0-9a-f]{32}\.png$#', $result['url']);

        $path = $this->track($result['url']);
        $this->assertFileExists($path);

        $media = Media::where('url', $result['url'])->first();
        $this->assertNotNull($media, 'editor uploads must appear in the media library');
        $this->mediaIds[] = $media->id;
        $this->assertSame('image/png', $media->mime_type);
        $this->assertSame('photo.png', $media->original_name);
        $this->assertNotNull($media->filename);
        $this->assertNotNull($media->size);

        @unlink($tmp);
    }

    public function test_spoofed_gif_without_decodable_payload_is_rejected()
    {
        // finfo() classifies anything starting with "GIF8" as image/gif,
        // but the file is too truncated for getimagesize() to decode —
        // the image-verification step must reject it.
        $tmp = $this->tempFile('GIF89aXX');

        $result = UploadController::storeUploadedImage($tmp, [
            'name' => 'evil.gif',
            'size' => 8,
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame(400, $result['status']);
        $this->assertSame('Invalid image', $result['error'], 'rejection must come from the image decode check, not the MIME check');
        $this->assertSame(0, Media::where('original_name', 'evil.gif')->count());

        @unlink($tmp);
    }

    public function test_plain_text_file_is_rejected_by_mime_check()
    {
        $tmp = $this->tempFile('just text, not an image');

        $result = UploadController::storeUploadedImage($tmp, [
            'name' => 'notes.txt',
            'size' => 22,
        ]);

        $this->assertFalse($result['ok']);
        $this->assertSame(400, $result['status']);
        $this->assertSame('Invalid type', $result['error']);

        @unlink($tmp);
    }

    public function test_stored_file_permissions_are_0644()
    {
        $tmp = $this->tempFile(base64_decode(self::ONE_BY_ONE_PNG_B64));

        $result = UploadController::storeUploadedImage($tmp, [
            'name' => 'permcheck.png',
            'size' => strlen(base64_decode(self::ONE_BY_ONE_PNG_B64)),
        ]);
        $this->assertTrue($result['ok']);
        $path = $this->track($result['url']);

        clearstatcache(true, $path);

        // Some filesystems (e.g. drvfs mounts) ignore chmod entirely —
        // detect that with a control file so the assertion does not
        // false-fail there.
        $control = $path . '.permcheck';
        file_put_contents($control, 'x');
        $this->createdPaths[] = $control;
        @chmod($control, 0600);
        clearstatcache(true, $control);
        if ((fileperms($control) & 0777) !== 0600) {
            @unlink($tmp);
            $this->markTestSkipped('Filesystem does not honor chmod; cannot assert 0644.');
        }

        $this->assertSame(0644, fileperms($path) & 0777);

        @unlink($tmp);
    }

    public function test_editor_uploads_are_covered_by_media_references_guard()
    {
        // MediaController::contentReferencesUrl must find an editor
        // upload's URL in page content, because the file now has a media
        // row and the delete guard scans by URL.
        $tmp = $this->tempFile(base64_decode(self::ONE_BY_ONE_PNG_B64));
        $result = UploadController::storeUploadedImage($tmp, ['name' => 'guarded.png', 'size' => 70]);
        $this->assertTrue($result['ok']);
        $this->track($result['url']);
        $media = Media::where('url', $result['url'])->first();
        $this->assertNotNull($media);
        $this->mediaIds[] = $media->id;

        $this->assertTrue(
            \App\Controllers\Admin\MediaController::contentReferencesUrl(
                '<img src="' . $result['url'] . '">',
                $result['url']
            )
        );

        @unlink($tmp);
    }

    public function test_media_delete_removes_editor_upload_files()
    {
        // Editor uploads live in public/uploads/editor/, not
        // public/uploads/media/ — the delete endpoint must derive the
        // directory from the media URL prefix.
        $editorDir = dirname(__DIR__, 2) . '/public/uploads/editor/';
        if (!is_dir($editorDir)) {
            mkdir($editorDir, 0755, true);
        }
        $file = $editorDir . 'delete-me.png';
        file_put_contents($file, 'x');
        $this->createdPaths[] = $file;

        $media = Media::create([
            'filename' => 'delete-me.png',
            'original_name' => 'delete-me.png',
            'mime_type' => 'image/png',
            'size' => 1,
            'url' => '/uploads/editor/delete-me.png',
        ]);
        $this->mediaIds[] = $media->id;

        (new \App\Controllers\Admin\MediaController())->delete($media->id);

        $this->assertFileDoesNotExist($file, 'an editor upload must be deleted from public/uploads/editor/');
        $this->assertNull(Media::find($media->id), 'the media row must be deleted');
        $this->mediaIds = array_diff($this->mediaIds, [$media->id]);
    }

    public function test_failed_media_record_removes_the_saved_file()
    {
        // If the media-library insert fails, the already-moved file would
        // become an orphan no grid row can ever manage — the upload must
        // clean it up and report failure.
        $tmp = $this->tempFile(base64_decode(self::ONE_BY_ONE_PNG_B64));

        $editorDir = dirname(__DIR__, 2) . '/public/uploads/editor/';
        if (!is_dir($editorDir)) {
            mkdir($editorDir, 0755, true);
        }
        $before = glob($editorDir . '*') ?: [];

        // The test bootstrap runs without an event dispatcher (nothing
        // binds 'events' in the Capsule container), so model events are
        // dead. Wire one explicitly, then fail the record insert through
        // a creating hook — the same seam storeUploadedImage's try/catch
        // guards.
        \Illuminate\Database\Eloquent\Model::setEventDispatcher(
            new \Illuminate\Events\Dispatcher()
        );
        Media::creating(function () {
            throw new \RuntimeException('simulated media record failure');
        });

        try {
            $result = UploadController::storeUploadedImage($tmp, [
                'name' => 'orphan.png',
                'size' => strlen(base64_decode(self::ONE_BY_ONE_PNG_B64)),
            ]);
        } finally {
            Media::flushEventListeners();
            \Illuminate\Database\Eloquent\Model::unsetEventDispatcher();
        }

        $this->assertFalse($result['ok'], 'upload must fail when the media record cannot be created');
        $this->assertSame(500, $result['status']);
        $this->assertSame('Failed to save', $result['error']);

        $leftovers = array_values(array_diff(glob($editorDir . '*') ?: [], $before));
        $this->assertSame([], $leftovers, 'no orphan file may remain in public/uploads/editor/');
        $this->assertSame(0, Media::where('original_name', 'orphan.png')->count());

        @unlink($tmp);
    }
}
