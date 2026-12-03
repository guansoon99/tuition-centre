<?php

namespace App\Console\Commands;

use App\Support\PrivateFile;
use App\Support\PublicFile;
use Illuminate\Console\Command;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * Nightly backup, written off this machine.
 *
 * The point of the "off this machine" part: a backup sitting in /var/backups
 * shares the fate of the thing it protects. It covers the common failure —
 * someone deletes a course, a migration goes wrong — and none of the total
 * ones: disk failure, the droplet being destroyed, a compromise that wipes
 * local files too. Those are the cases backups exist for.
 *
 * Where it goes:
 *
 *   - The `backup` disk, when BACKUP_R2_BUCKET is set: a bucket of its own
 *     with its own access key. The database dump goes under backups/, and
 *     every uploaded file (submissions, material PDFs, lesson media, and
 *     the public pictures: homepage, banners, logo) is copied under
 *     files/<disk>/. Without that copy a leaked site key, a bad delete or a
 *     lost server would take them with nothing to restore from. Copies are
 *     incremental (only files not
 *     already there) and never deleted, so a file removed from the site can
 *     still be recovered.
 *
 *   - Otherwise, as before: the backups/ folder of the private bucket, the
 *     database only.
 */
class BackupToR2 extends Command
{
    protected $signature = 'backup:run
                            {--keep=14 : Delete database backups older than this many days}
                            {--dry-run : Report what would happen, upload nothing}';

    protected $description = 'Back up the database, and uploaded files when a backup bucket is set, to R2';

    private const PREFIX = 'backups';

    private const FILES_PREFIX = 'files';

    public function handle(): int
    {
        if (! PrivateFile::canPresign()) {
            $this->error('The storage disk is not R2/S3 — there is nowhere off-machine to put this.');
            $this->line('Set FILESYSTEM_DISK=r2. Refusing rather than writing a backup to the same disk.');

            return self::FAILURE;
        }

        $separate = self::hasBackupBucket();
        $target = $separate ? 'backup' : PrivateFile::disk();

        if (! $separate) {
            $this->warn('No BACKUP_R2_BUCKET set: database only, into the site\'s own bucket.');
        }

        $dryRun = (bool) $this->option('dry-run');
        $stamp = now()->format('Y-m-d_His');
        $temp = storage_path('app/backup-tmp');

        if (! is_dir($temp) && ! mkdir($temp, 0700, true) && ! is_dir($temp)) {
            $this->error("Could not create {$temp}");

            return self::FAILURE;
        }

        $artefacts = [];

        try {
            $artefacts[] = $this->dumpDatabase($temp, $stamp);

            foreach ($artefacts as $file) {
                $key = self::PREFIX.'/'.basename($file);
                $size = number_format(filesize($file) / 1024, 1).' KB';

                if ($dryRun) {
                    $this->line("would upload  {$key}  ({$size})");

                    continue;
                }

                // Streamed, so a large dump is not held in memory.
                $handle = fopen($file, 'rb');
                try {
                    Storage::disk($target)->put($key, $handle);
                } finally {
                    fclose($handle);
                }

                $this->line("uploaded  {$key}  ({$size})");
            }
        } finally {
            // The local copies are working files, not the backup.
            foreach ($artefacts as $file) {
                @unlink($file);
            }
        }

        if ($separate) {
            foreach ($this->fileSources() as $source) {
                $this->copyFiles($source, Storage::disk('backup'), $dryRun);
            }
        }

        $this->prune(Storage::disk($target), (int) $this->option('keep'), $dryRun);

        // Dumps written to the old place before the backup bucket existed
        // age out on the same schedule rather than staying for ever.
        if ($separate) {
            $this->prune(Storage::disk(PrivateFile::disk()), (int) $this->option('keep'), $dryRun);
        }

        $this->info($dryRun ? 'Dry run complete.' : 'Backup complete.');

        return self::SUCCESS;
    }

    public static function hasBackupBucket(): bool
    {
        return filled(config('filesystems.disks.backup.bucket'))
            && filled(config('filesystems.disks.backup.key'));
    }

    /**
     * The disks uploads live on, each once: the private bucket, and the
     * disk public pictures (homepage, banners, logo) are saved to. That one
     * is often this server's own disk, which is exactly why it needs a copy
     * elsewhere: it goes down with the server.
     */
    private function fileSources(): array
    {
        $disks = [PrivateFile::disk()];
        $public = PublicFile::disk();

        if ($public !== PrivateFile::disk()) {
            $disks[] = $public;
        }

        return $disks;
    }

    /**
     * Copy every file on $source not yet in the backup, under files/<source>/.
     * The source's own backups/ folder (old dumps) is not copied.
     */
    private function copyFiles(string $source, Filesystem $backup, bool $dryRun): void
    {
        $from = Storage::disk($source);
        $prefix = self::FILES_PREFIX.'/'.$source.'/';

        // One listing of what is already there, rather than a check per file.
        $have = array_flip($backup->allFiles(rtrim($prefix, '/')));

        $copied = 0;
        $bytes = 0;

        foreach ($from->allFiles() as $path) {
            if (str_starts_with($path, self::PREFIX.'/') || isset($have[$prefix.$path])) {
                continue;
            }

            $size = (int) $from->size($path);

            if ($dryRun) {
                $this->line("would copy  {$source}:{$path}");
            } else {
                $stream = $from->readStream($path);
                if ($stream === null || $stream === false) {
                    $this->warn("could not read  {$source}:{$path}");

                    continue;
                }

                try {
                    $backup->writeStream($prefix.$path, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            }

            $copied++;
            $bytes += $size;
        }

        $this->line(sprintf(
            'files     %s: %d new file(s), %s MB %s',
            $source,
            $copied,
            number_format($bytes / 1048576, 2),
            $dryRun ? 'would be copied' : 'copied',
        ));
    }

    /**
     * Dump the database, whichever driver is in use.
     *
     * SQLite is the dev database and is a single file, so it is simply copied.
     * MySQL needs mysqldump; --single-transaction matters, because without it
     * the dump locks tables and the site stalls behind the nightly backup.
     */
    private function dumpDatabase(string $temp, string $stamp): string
    {
        $connection = config('database.default');
        $config = config("database.connections.{$connection}");

        if ($config['driver'] === 'sqlite') {
            $out = "{$temp}/db-{$stamp}.sqlite";
            copy($config['database'], $out);
            $this->line('dumped    sqlite database file');

            return $out;
        }

        $out = "{$temp}/db-{$stamp}.sql";

        $process = new Process([
            'mysqldump',
            '--single-transaction',
            '--quick',
            '--host='.$config['host'],
            '--port='.$config['port'],
            '--user='.$config['username'],
            '--password='.$config['password'],
            $config['database'],
        ]);
        $process->setTimeout(600);
        $process->run(function ($type, $buffer) use ($out) {
            if ($type === Process::OUT) {
                file_put_contents($out, $buffer, FILE_APPEND);
            }
        });

        if (! $process->isSuccessful()) {
            throw new \RuntimeException('mysqldump failed: '.trim($process->getErrorOutput()));
        }

        $this->line('dumped    mysql database');

        return $out;
    }

    /**
     * Delete database backups older than the retention window.
     *
     * Without this they accumulate forever — the whole point of a nightly job
     * is that it runs unattended, so it has to clean up after itself. Only
     * backups/ is pruned; copied files are kept.
     */
    private function prune(Filesystem $disk, int $keepDays, bool $dryRun): void
    {
        $cutoff = now()->subDays($keepDays)->getTimestamp();
        $removed = 0;

        foreach ($disk->files(self::PREFIX) as $path) {
            if ($disk->lastModified($path) >= $cutoff) {
                continue;
            }

            if ($dryRun) {
                $this->line("would delete  {$path}");
            } else {
                $disk->delete($path);
                $this->line("deleted   {$path}");
            }
            $removed++;
        }

        $this->line("retention {$keepDays} days — {$removed} old backup(s) ".($dryRun ? 'would be removed' : 'removed'));
    }
}
