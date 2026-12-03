<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * backup:run with and without a separate backup bucket. The database dump
 * is a copy of whatever file the sqlite connection names, so the test points
 * it at a scratch file rather than the in-memory test database.
 */
class BackupCommandTest extends TestCase
{
    private string $dbFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dbFile = tempnam(sys_get_temp_dir(), 'db');
        file_put_contents($this->dbFile, 'SQLite format 3 pretend');
        config([
            'database.connections.sqlite.database' => $this->dbFile,
            'filesystems.default' => 'r2',
            'filesystems.uploads_disk' => 'r2_public',
        ]);

        Storage::fake('r2');
        Storage::fake('r2_public');
        Storage::fake('backup');
        // Storage::fake swaps the disk but leaves the config; canPresign()
        // reads the driver from config, which stays s3.
    }

    protected function tearDown(): void
    {
        @unlink($this->dbFile);
        parent::tearDown();
    }

    private function useBackupBucket(): void
    {
        config([
            'filesystems.disks.backup.bucket' => 'tuition-backup',
            'filesystems.disks.backup.key' => 'test-key',
        ]);
    }

    public function test_with_a_backup_bucket_the_dump_and_every_upload_go_there(): void
    {
        $this->useBackupBucket();
        Storage::disk('r2')->put('course-media/1/materials/a.webp', 'img');
        Storage::disk('r2')->put('course-media/1/assignments/9/3/essay.pdf', 'pdf');
        Storage::disk('r2')->put('backups/db-old.sql', 'old dump');
        Storage::disk('r2_public')->put('banners/b.webp', 'banner');

        $this->artisan('backup:run')->assertSuccessful();

        $backup = Storage::disk('backup');
        $this->assertCount(1, $backup->files('backups'));
        $backup->assertExists('files/r2/course-media/1/materials/a.webp');
        $backup->assertExists('files/r2/course-media/1/assignments/9/3/essay.pdf');
        $backup->assertExists('files/r2_public/banners/b.webp');
        // Old dumps in the site bucket are not copied as "files".
        $backup->assertMissing('files/r2/backups/db-old.sql');
        // Nothing new written to the site's own bucket.
        $this->assertSame(['backups/db-old.sql'], Storage::disk('r2')->files('backups'));
    }

    public function test_public_pictures_on_the_servers_own_disk_are_copied_too(): void
    {
        // Production's setup: public pictures on this server's disk, which
        // would be lost with the server if nothing copied them off it.
        config(['filesystems.uploads_disk' => 'public']);
        Storage::fake('public');
        $this->useBackupBucket();
        Storage::disk('public')->put('homepage/images/hero.webp', 'hero');
        Storage::disk('public')->put('banner-slides/s1.webp', 'slide');
        Storage::disk('r2')->put('course-media/1/materials/a.webp', 'img');

        $this->artisan('backup:run')->assertSuccessful();

        $backup = Storage::disk('backup');
        $backup->assertExists('files/public/homepage/images/hero.webp');
        $backup->assertExists('files/public/banner-slides/s1.webp');
        $backup->assertExists('files/r2/course-media/1/materials/a.webp');
    }

    public function test_files_already_copied_are_not_copied_again_and_deleted_ones_are_kept(): void
    {
        $this->useBackupBucket();
        Storage::disk('r2')->put('course-media/1/materials/a.webp', 'first');
        $this->artisan('backup:run')->assertSuccessful();

        // Changed in the backup to prove the second run leaves it alone.
        Storage::disk('backup')->put('files/r2/course-media/1/materials/a.webp', 'kept');
        Storage::disk('r2')->delete('course-media/1/materials/a.webp');
        Storage::disk('r2')->put('course-media/1/materials/b.webp', 'second');

        $this->artisan('backup:run')->assertSuccessful();

        $this->assertSame('kept', Storage::disk('backup')->get('files/r2/course-media/1/materials/a.webp'));
        Storage::disk('backup')->assertExists('files/r2/course-media/1/materials/b.webp');
    }

    public function test_without_a_backup_bucket_it_works_as_before(): void
    {
        Storage::disk('r2')->put('course-media/1/materials/a.webp', 'img');

        $this->artisan('backup:run')
            ->expectsOutputToContain('No BACKUP_R2_BUCKET set')
            ->assertSuccessful();

        $this->assertCount(1, Storage::disk('r2')->files('backups'));
        $this->assertSame([], Storage::disk('backup')->allFiles());
    }
}
