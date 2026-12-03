<?php

namespace App\Console\Commands;

use App\Models\Submission;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * Students were soft-deleted until December 2026: hidden, with their
 * enrollments, submissions and files kept. Deleting a student now removes
 * them for good (User::deleteForGood). This removes the ones hidden the old
 * way, the same way. Soft-deleted teachers and staff are left alone.
 */
class PurgeDeletedStudents extends Command
{
    protected $signature = 'users:purge-deleted-students {--dry-run : Count what would be removed, delete nothing}';

    protected $description = 'Permanently remove students that were deleted before student deletes became permanent';

    public function handle(): int
    {
        $students = User::onlyTrashed()
            ->with('roles')
            ->orderBy('id')
            ->get()
            ->filter(fn (User $u) => $u->isStudentOnly());

        $staff = User::onlyTrashed()->count() - $students->count();

        if ($students->isEmpty()) {
            $this->info("No deleted students left to remove. {$staff} deleted staff account(s) are kept.");

            return self::SUCCESS;
        }

        $submissions = Submission::whereIn('user_id', $students->pluck('id'))->count();
        $this->line(sprintf(
            '%d deleted student(s), with %d submission(s) between them. %d deleted staff account(s) are kept.',
            $students->count(),
            $submissions,
            $staff,
        ));

        if ($this->option('dry-run')) {
            $this->info('Dry run: nothing deleted.');

            return self::SUCCESS;
        }

        $bar = $this->output->createProgressBar($students->count());
        foreach ($students as $student) {
            $student->deleteForGood();
            $bar->advance();
        }
        $bar->finish();
        $this->newLine();

        $this->info("Removed {$students->count()} student(s).");

        return self::SUCCESS;
    }
}
