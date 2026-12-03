<?php

namespace App\Console\Commands;

use App\Models\HomepageBlock;
use App\Models\StudentImport;
use App\Support\HomepageContent;
use App\Support\PrivateFile;
use App\Support\PublicFile;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Uploads that are stored before anything is saved, and so can be left
 * behind when the save never happens. The course-media and submission ones
 * are handled by submissions:sweep-orphans; these two were not:
 *
 *   homepage/images/   A picture uploaded in the homepage editor is stored
 *                      the moment it is picked. Pick another, or leave
 *                      without saving, and the first one stayed for ever.
 *                      Saving already deletes pictures a save drops.
 *
 *   imports/           A student spreadsheet uploaded for an import is kept
 *                      while the admin previews it. If they never come back
 *                      to the import page, nothing removed it, and it holds
 *                      students' personal data.
 *
 *   submission-zips/   "Download all submissions" ZIPs, kept so a second
 *                      click is instant. Not leftovers exactly, but copies
 *                      of students' work with no reason to outlive the day.
 *
 * Only files older than a day are touched, so nothing someone is in the
 * middle of using goes.
 */
class SweepLeftoverUploads extends Command
{
    protected $signature = 'uploads:sweep-leftovers
                            {--hours=24 : Only remove files older than this}
                            {--dry-run : List what would be removed, delete nothing}';

    protected $description = 'Delete homepage pictures and import spreadsheets that nothing uses';

    public function handle(): int
    {
        $cutoff = now()->subHours((int) $this->option('hours'))->getTimestamp();
        $dryRun = (bool) $this->option('dry-run');

        // Homepage pictures no block points at.
        $used = [];
        foreach (HomepageBlock::all() as $block) {
            $data = $block->data ?? [];
            array_walk_recursive($data, function ($value) use (&$used) {
                if (is_string($value) && str_starts_with($value, HomepageContent::IMAGE_FOLDER.'/')) {
                    $used[$value] = true;
                }
            });
        }
        $removed = $this->sweep(
            PublicFile::disk(),
            HomepageContent::IMAGE_FOLDER,
            fn (string $path) => isset($used[$path]),
            $cutoff,
            $dryRun,
        );

        // Import spreadsheets no queued or running import still needs.
        $inUse = StudentImport::query()
            ->whereIn('status', [StudentImport::STATUS_QUEUED, StudentImport::STATUS_RUNNING])
            ->pluck('stored_path')
            ->flip();
        $removed += $this->sweep(
            'local',
            'imports',
            fn (string $path) => $inUse->has($path),
            $cutoff,
            $dryRun,
        );

        // "Download all submissions" ZIPs: copies of students' work, kept only
        // so a second click is instant. A day is plenty.
        $private = Storage::disk(PrivateFile::disk());
        foreach ($private->allFiles('submission-zips') as $path) {
            if ($private->lastModified($path) > $cutoff) {
                continue;
            }
            if ($dryRun) {
                $this->line("would delete  {$path}");
            } else {
                $private->delete($path);
                $this->line("deleted  {$path}");
            }
            $removed++;
        }

        $this->info(($dryRun ? 'Would remove ' : 'Removed ').$removed.' leftover file(s).');

        return self::SUCCESS;
    }

    private function sweep(string $diskName, string $folder, callable $isUsed, int $cutoff, bool $dryRun): int
    {
        $disk = Storage::disk($diskName);
        $count = 0;

        foreach ($disk->files($folder) as $path) {
            if ($isUsed($path) || $disk->lastModified($path) > $cutoff) {
                continue;
            }

            if ($dryRun) {
                $this->line("would delete  {$diskName}:{$path}");
            } else {
                $disk->delete($path);
                $this->line("deleted  {$diskName}:{$path}");
            }
            $count++;
        }

        return $count;
    }
}
