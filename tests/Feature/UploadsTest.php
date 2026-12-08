<?php

namespace Tests\Feature;

use App\Core\Uploads;
use PHPUnit\Framework\TestCase;

/**
 * App\Core\Uploads is the single validation/storage path for every admin
 * upload (editor, media library, slider, logo, favicon). These tests pin
 * the shared rules so the controllers cannot drift apart again: content
 * sniffing over filenames, per-profile allowlists and size caps, images
 * must decode, random names in the profile's directory.
 */
class UploadsTest extends TestCase
{
    /** 1x1 transparent PNG. */
    private const PNG_B64 =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==';

    /** @var string[] */
    private array $cleanup = [];

    protected function tearDown(): void
    {
        foreach ($this->cleanup as $path) {
            @unlink($path);
        }
        $this->cleanup = [];
        parent::tearDown();
    }

    private function tempFile(string $content, string $name = 'upload.bin'): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'uploads-test-');
        file_put_contents($tmp, $content);
        $this->cleanup[] = $tmp;
        return ['name' => $name, 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($content)];
    }

    private function png(): string
    {
        return base64_decode(self::PNG_B64);
    }

    private function store(array $file, string $profile): array
    {
        $result = Uploads::store($file, $profile, false);
        if ($result['ok']) {
            $this->cleanup[] = $result['path'];
        }
        return $result;
    }

    public static function imageProfiles(): array
    {
        return [
            'editor' => ['editor', '#^/uploads/editor/[0-9a-f]{32}\.png$#'],
            'media' => ['media', '#^/uploads/media/[0-9a-f]{32}\.png$#'],
            'slider' => ['slider', '#^/uploads/slider/[0-9a-f]{32}\.png$#'],
            'logo' => ['logo', '#^/uploads/settings/logo_[0-9a-f]{32}\.png$#'],
            'favicon' => ['favicon', '#^/uploads/settings/favicon_[0-9a-f]{32}\.png$#'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('imageProfiles')]
    public function test_real_png_is_stored_under_every_profile(string $profile, string $urlPattern)
    {
        $result = $this->store($this->tempFile($this->png(), 'photo.png'), $profile);

        $this->assertTrue($result['ok'], "$profile must accept a real PNG: " . ($result['error'] ?? ''));
        $this->assertMatchesRegularExpression($urlPattern, $result['url']);
        $this->assertFileExists($result['path']);
        $this->assertSame('image/png', $result['mime']);
        $this->assertSame(strlen($this->png()), $result['size']);
    }

    public function test_extension_comes_from_content_not_the_client_filename()
    {
        // A real PNG named .php is stored as .png.
        $result = $this->store($this->tempFile($this->png(), 'shell.php'), 'media');

        $this->assertTrue($result['ok']);
        $this->assertStringEndsWith('.png', $result['url']);
    }

    public function test_text_is_rejected_by_every_profile()
    {
        foreach (array_keys(Uploads::PROFILES) as $profile) {
            $result = $this->store($this->tempFile("<?php echo 'x';", 'evil.jpg'), $profile);
            $this->assertFalse($result['ok'], "$profile must reject non-image text");
            $this->assertSame(Uploads::ERR_INVALID_TYPE, $result['code']);
            $this->assertSame(400, $result['status']);
        }
    }

    public function test_spoofed_image_header_must_decode()
    {
        // finfo says image/gif from the magic bytes; getimagesize cannot
        // decode it. Every image profile — including slider and logo,
        // which previously trusted extension or MIME alone — rejects it.
        foreach (['editor', 'media', 'slider', 'logo'] as $profile) {
            $result = $this->store($this->tempFile('GIF89aXX', 'evil.gif'), $profile);
            $this->assertFalse($result['ok'], "$profile must reject an undecodable image");
            $this->assertSame(Uploads::ERR_INVALID_IMAGE, $result['code']);
        }
    }

    public function test_pdf_is_accepted_by_the_media_library_only()
    {
        $pdf = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

        $media = $this->store($this->tempFile($pdf, 'doc.pdf'), 'media');
        $this->assertTrue($media['ok'], 'media library must accept PDFs: ' . ($media['error'] ?? ''));
        $this->assertStringEndsWith('.pdf', $media['url']);

        foreach (['editor', 'slider', 'logo', 'favicon'] as $profile) {
            $result = $this->store($this->tempFile($pdf, 'doc.pdf'), $profile);
            $this->assertFalse($result['ok'], "$profile must reject PDFs");
            $this->assertSame(Uploads::ERR_INVALID_TYPE, $result['code']);
        }
    }

    public function test_size_cap_is_enforced_per_profile_from_the_file_on_disk()
    {
        // Over the favicon cap (512 KB) but well under the media cap.
        $big = $this->png() . str_repeat("\0", 600 * 1024);

        // The array's size claims a tiny file; the size on disk wins.
        $file = $this->tempFile($big, 'big.png');
        $file['size'] = 10;

        $result = $this->store($file, 'favicon');
        $this->assertFalse($result['ok']);
        $this->assertSame(Uploads::ERR_TOO_LARGE, $result['code']);
        $this->assertSame(413, $result['status']);
    }

    public function test_php_upload_errors_are_reported()
    {
        $file = $this->tempFile($this->png());

        $file['error'] = UPLOAD_ERR_INI_SIZE;
        $this->assertSame(Uploads::ERR_TOO_LARGE, $this->store($file, 'editor')['code']);

        $file['error'] = UPLOAD_ERR_PARTIAL;
        $this->assertSame(Uploads::ERR_INVALID_UPLOAD, $this->store($file, 'editor')['code']);

        $this->assertSame(Uploads::ERR_NO_FILE, $this->store([], 'editor')['code']);
        $this->assertSame(Uploads::ERR_NO_FILE, Uploads::store(null, 'editor', false)['code']);
    }

    public function test_real_requests_require_a_php_upload()
    {
        // With the production default, a plain file on disk is not an
        // upload and must be refused (is_uploaded_file()).
        $result = Uploads::store($this->tempFile($this->png()), 'editor');

        $this->assertFalse($result['ok']);
        $this->assertSame(Uploads::ERR_INVALID_UPLOAD, $result['code']);
    }

    public function test_unknown_profile_is_a_programming_error()
    {
        $this->expectException(\InvalidArgumentException::class);
        Uploads::store($this->tempFile($this->png()), 'nope', false);
    }

    public function test_upload_controllers_have_no_validation_of_their_own()
    {
        // Guard against re-growing a second upload path: only
        // App\Core\Uploads may move uploaded files or sniff their type.
        $root = dirname(__DIR__, 2) . '/app';
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->getExtension() !== 'php' || str_ends_with($file->getPathname(), 'Core' . DIRECTORY_SEPARATOR . 'Uploads.php')) {
                continue;
            }
            $src = (string) file_get_contents($file->getPathname());
            $this->assertStringNotContainsString('move_uploaded_file', $src, $file->getPathname() . ' must store uploads via App\Core\Uploads');
            $this->assertStringNotContainsString('FILEINFO_MIME_TYPE', $src, $file->getPathname() . ' must validate uploads via App\Core\Uploads');
        }
    }
}
