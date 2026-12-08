<?php

namespace Tests\Feature;

use PHPUnit\Framework\TestCase;
use App\Controllers\Admin\BackupController;
use App\Controllers\Admin\MediaController;
use App\Models\Media;

/**
 * Path-handling guards for the backup admin (download/delete/restore
 * resolve only real .zip files inside storage/backups/) and the media
 * delete endpoint (unlinks only files that resolve inside
 * public/uploads/media/).
 */
class BackupPathGuardTest extends TestCase
{
    private string $backupDir;

    private string $mediaDir;

    protected function setUp(): void
    {
        parent::setUp();
        putenv('PHPUNIT_TEST=1');

        $root = dirname(__DIR__, 2);
        $this->backupDir = $root . '/storage/backups/';
        $this->mediaDir = $root . '/public/uploads/media/';

        if (!is_dir($this->backupDir)) {
            mkdir($this->backupDir, 0755, true);
        }
        if (!is_dir($this->mediaDir)) {
            mkdir($this->mediaDir, 0755, true);
        }

        \Flight::response()->status(200)->clearBody();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->backupDir . 'guard-*.zip') ?: [] as $file) {
            @unlink($file);
        }
        @unlink(dirname(__DIR__, 2) . '/storage/escape.zip');
        foreach (glob($this->mediaDir . 'guard-*.png') ?: [] as $file) {
            @unlink($file);
        }
        @unlink(dirname(__DIR__, 2) . '/public/uploads/escape.png');
        unset($_POST['file'], $_GET['file'], $_POST['confirm']);
        putenv('PHPUNIT_TEST');
        parent::tearDown();
    }

    private function resolve(string $filename): ?string
    {
        $method = new \ReflectionMethod(BackupController::class, 'resolveBackupFile');
        $method->setAccessible(true);
        return $method->invoke(new BackupController(), $filename);
    }

    public function test_resolve_accepts_only_real_zips_inside_backup_dir()
    {
        file_put_contents($this->backupDir . 'guard-ok.zip', 'dummy');
        file_put_contents($this->backupDir . 'guard-not.txt', 'x');
        mkdir($this->backupDir . 'guard-dir.zip', 0755, true);

        $resolved = $this->resolve('guard-ok.zip');
        $this->assertNotNull($resolved, 'a real zip inside the dir must resolve');
        $this->assertStringStartsWith(realpath($this->backupDir), $resolved);

        $this->assertNull($this->resolve('guard-not.txt'), 'non-zip files must be rejected');
        $this->assertNull($this->resolve('guard-dir.zip'), 'directories must be rejected (is_file)');
        $this->assertNull($this->resolve('missing.zip'), 'missing files must be rejected');

        // basename() strips traversal first; the remaining name resolves
        // inside the dir or not at all.
        file_put_contents(dirname(__DIR__, 2) . '/storage/escape.zip', 'dummy');
        $this->assertNull($this->resolve('../escape.zip'), 'traversal names must not resolve outside');

        rmdir($this->backupDir . 'guard-dir.zip');
    }

    public function test_download_returns_404_for_invalid_names()
    {
        $controller = new BackupController();

        \Flight::response()->status(200)->clearBody();
        $controller->download('missing.zip');
        $this->assertSame(404, \Flight::response()->status(), 'missing file must 404');

        \Flight::response()->status(200)->clearBody();
        $controller->download('guard-not.txt');
        $this->assertSame(404, \Flight::response()->status(), 'non-zip must 404');
    }

    public function test_delete_removes_a_valid_backup_and_redirects()
    {
        file_put_contents($this->backupDir . 'guard-del.zip', 'dummy');

        (new BackupController())->delete('guard-del.zip');

        $this->assertFileDoesNotExist($this->backupDir . 'guard-del.zip');
        $this->assertSame(303, \Flight::response()->status());
    }

    public function test_delete_returns_404_for_invalid_names()
    {
        (new BackupController())->delete('missing.zip');
        $this->assertSame(404, \Flight::response()->status());

        \Flight::response()->status(200)->clearBody();
        (new BackupController())->delete('not-a-zip.txt');
        $this->assertSame(404, \Flight::response()->status());
    }

    public function test_restore_returns_404_for_invalid_names()
    {
        $_POST['file'] = 'missing.zip';
        (new BackupController())->restore();
        $this->assertSame(404, \Flight::response()->status());

        \Flight::response()->status(200)->clearBody();
        $_GET['file'] = 'missing.zip';
        (new BackupController())->restorePage();
        $this->assertSame(404, \Flight::response()->status());

        unset($_POST['file'], $_GET['file']);
    }

    public function test_media_delete_unlinks_file_inside_media_dir()
    {
        file_put_contents($this->mediaDir . 'guard-del.png', 'x');

        $media = Media::create([
            'filename' => 'guard-del.png',
            'original_name' => 'guard-del.png',
            'mime_type' => 'image/png',
            'size' => 1,
            'url' => '/uploads/media/guard-del.png',
        ]);

        try {
            (new MediaController())->delete($media->id);

            $this->assertFileDoesNotExist($this->mediaDir . 'guard-del.png');
            $this->assertNull(Media::find($media->id), 'the media row must be deleted');
        } finally {
            $media->delete();
        }
    }

    public function test_media_delete_cannot_escape_the_media_dir()
    {
        // A tampered/legacy row whose filename points outside the media
        // directory: the target file must survive the delete.
        file_put_contents(dirname(__DIR__, 2) . '/public/uploads/escape.png', 'x');

        $media = Media::create([
            'filename' => '../escape.png',
            'original_name' => 'escape.png',
            'mime_type' => 'image/png',
            'size' => 1,
            'url' => '/uploads/media/escape.png',
        ]);

        try {
            (new MediaController())->delete($media->id);

            $this->assertFileExists(
                dirname(__DIR__, 2) . '/public/uploads/escape.png',
                'a file outside public/uploads/media/ must never be unlinked'
            );
            $this->assertNull(Media::find($media->id), 'the row itself is still deleted');
        } finally {
            $media->delete();
        }
    }
}
