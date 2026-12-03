<?php

namespace App\Console\Commands;

use App\Models\Material;
use App\Models\Submission;
use Illuminate\Console\Command;

/**
 * Materials were soft-deleted until December 2026: hidden, with their PDFs
 * and any student submissions kept but unreachable. Deleting now removes
 * them for good (Material::deleteForGood). This removes the ones hidden
 * the old way, the same way.
 */
class PurgeDeletedMaterials extends Command
{
    protected $signature = 'materials:purge-deleted {--dry-run : List what would be removed, delete nothing}';

    protected $description = 'Permanently remove materials that were deleted before deletes became permanent';

    public function handle(): int
    {
        $materials = Material::onlyTrashed()->orderBy('id')->get();

        if ($materials->isEmpty()) {
            $this->info('No deleted materials left to remove.');

            return self::SUCCESS;
        }

        $submissions = Submission::whereIn('material_id', $materials->pluck('id'))->count();
        $this->line(sprintf(
            '%d deleted material(s), with %d student submission(s) between them.',
            $materials->count(),
            $submissions,
        ));

        foreach ($materials as $material) {
            $label = sprintf('#%d %s (%s, deleted %s)',
                $material->id,
                $material->title ?: '(untitled)',
                $material->type,
                $material->deleted_at?->format('Y-m-d'),
            );

            if ($this->option('dry-run')) {
                $this->line("would remove  {$label}");

                continue;
            }

            $material->deleteForGood();
            $this->line("removed  {$label}");
        }

        $this->info($this->option('dry-run') ? 'Dry run: nothing deleted.' : 'Done.');

        return self::SUCCESS;
    }
}
