<?php

namespace App\Console\Commands;

use App\Models\StudentImport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * An import's credentials sheet, and the passwords kept in its result for the
 * results page, are for handing out logins right after the import. Kept for
 * ever they are a pile of readable student passwords on the server. After a
 * week the sheet is deleted and the passwords are taken out of the result;
 * the rest of the result (who was created, skipped, failed) stays.
 *
 * An admin who needs a student's password later still has it on the
 * student's row, encrypted, where the course and user lists show it.
 */
class PruneImportCredentials extends Command
{
    protected $signature = 'imports:prune-credentials {--days=7 : Keep credentials this many days}';

    protected $description = 'Delete import credential sheets and stored passwords older than a week';

    public function handle(): int
    {
        $cutoff = now()->subDays(max(0, (int) $this->option('days')));
        $pruned = 0;

        StudentImport::query()
            ->where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->chunkById(100, function ($imports) use (&$pruned) {
                foreach ($imports as $import) {
                    $result = $import->result;
                    $hadPasswords = false;

                    if (is_array($result) && isset($result['ok']) && is_array($result['ok'])) {
                        foreach ($result['ok'] as $i => $row) {
                            if (is_array($row) && array_key_exists('plain_password', $row)) {
                                unset($result['ok'][$i]['plain_password']);
                                $hadPasswords = true;
                            }
                        }
                    }

                    if (! $import->credentials_path && ! $hadPasswords) {
                        continue;
                    }

                    if ($import->credentials_path) {
                        Storage::disk('local')->delete($import->credentials_path);
                    }

                    $import->forceFill([
                        'credentials_path' => null,
                        'result' => $result,
                    ])->save();
                    $pruned++;
                }
            });

        $this->info("Cleared credentials from {$pruned} import(s).");

        return self::SUCCESS;
    }
}
