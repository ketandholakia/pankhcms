<?php

namespace App\Controllers\Admin;

use Flight;
use App\Core\BackupManager;

class BackupController
{
    private string $backupDir;

    public function __construct()
    {
        $this->backupDir = dirname(__DIR__, 3) . '/storage/backups/';
    }

    /**
     * Show backup page
     */
    public function index()
    {
        $files = glob($this->backupDir . '*.zip') ?: [];

        echo Flight::get('blade')->render('admin.backups.index', [
            'backups' => $files
        ]);
    }

    /**
     * Create backup
     */
    public function create()
    {
        $config = require dirname(__DIR__, 3) . '/config/database.php';

        $manager = new BackupManager(
            $config['connections'][$config['default']]
        );

        $type  = $_POST['type']  ?? 'full';
        $notes = $_POST['notes'] ?? '';

        if ($type === 'database') {
            $manager->createDatabaseBackup($notes);
        } else {
            $manager->createFullBackup($notes);
        }

        Flight::redirect('/admin/backups');
    }

    /**
     * Resolve a backup filename to a real .zip file path inside the
     * backups directory. Returns null for anything else — missing files,
     * non-zip names, or traversal attempts that resolve outside the
     * directory — so callers can 404 without ever touching the file.
     */
    private function resolveBackupFile(string $filename): ?string
    {
        $filename = basename($filename);
        if ($filename === '' || strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== 'zip') {
            return null;
        }

        $dirReal = realpath($this->backupDir);
        if ($dirReal === false) {
            return null;
        }

        $fileReal = realpath($dirReal . DIRECTORY_SEPARATOR . $filename);
        if ($fileReal === false || !is_file($fileReal) || !str_starts_with($fileReal, $dirReal . DIRECTORY_SEPARATOR)) {
            return null;
        }

        return $fileReal;
    }

    private function haltNotFound(): void
    {
        // Mirror the CSRF convention: don't exit under PHPUnit so tests
        // can assert on the 404 response.
        Flight::halt(404, 'Backup not found', empty(getenv('PHPUNIT_TEST')));
    }

    /**
     * Download backup
     */
    public function download($filename)
    {
        $file = $this->resolveBackupFile((string) $filename);

        if ($file === null) {
            $this->haltNotFound();
            return;
        }

        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($file) . '"');
        readfile($file);
        exit;
    }

    /**
     * Delete backup
     */
    public function delete($filename)
    {
        $file = $this->resolveBackupFile((string) $filename);

        if ($file === null) {
            $this->haltNotFound();
            return;
        }

        unlink($file);

        Flight::redirect('/admin/backups');
    }

    /**
     * Confirmation page for restoring a backup (database only).
     */
    public function restorePage()
    {
        $file = $this->resolveBackupFile((string) ($_GET['file'] ?? ''));

        if ($file === null) {
            $this->haltNotFound();
            return;
        }

        echo Flight::get('blade')->render('admin.backups.restore', ['filename' => basename($file)]);
    }

    /**
     * Restore the database from the given backup after explicit
     * confirmation. A verified recovery backup of the live database is
     * taken first; if the restore fails, the database is automatically
     * returned to its pre-restore state. Maintenance mode is enabled for
     * the duration.
     */
    public function restore()
    {
        $file = $this->resolveBackupFile((string) ($_POST['file'] ?? ''));

        if ($file === null) {
            $this->haltNotFound();
            return;
        }
        $filename = basename($file);

        if (($_POST['confirm'] ?? '') !== 'yes') {
            Flight::redirect('/admin/backups/restore?file=' . urlencode($filename) . '&error=confirm');
            return;
        }

        $config = require dirname(__DIR__, 3) . '/config/database.php';

        try {
            $manager = new BackupManager(
                $config['connections'][$config['default']]
            );
            $manager->restoreFromZipWithRecovery($file);

            Flight::redirect('/admin/backups?status=restored');
        } catch (\Throwable $e) {
            error_log('Backup restore failed: ' . $e->getMessage());
            Flight::redirect('/admin/backups/restore?file=' . urlencode($filename) . '&error=restore_failed');
        }
    }
}
