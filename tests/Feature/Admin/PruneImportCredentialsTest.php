<?php

namespace Tests\Feature\Admin;

use App\Models\StudentImport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Import credential sheets, and the passwords kept in an import's result,
 * are cleared a week after the import. Everything else in the result stays.
 */
class PruneImportCredentialsTest extends TestCase
{
    use RefreshDatabase;

    private function import(int $daysAgo, string $sheet): StudentImport
    {
        Storage::disk('local')->put($sheet, 'xlsx bytes');

        $import = StudentImport::create([
            'user_id' => User::factory()->create()->id,
            'original_name' => 'students.csv', 'stored_path' => 'x', 'mode' => 'skip',
            'status' => StudentImport::STATUS_DONE,
            'credentials_path' => $sheet,
            'result' => [
                'ok' => [['name' => 'Ali', 'username' => 'ali1', 'plain_password' => 'abc123']],
                'skipped' => [], 'errors' => [['line' => 3, 'name' => 'Bad', 'reason' => 'No.']],
            ],
        ]);
        $import->forceFill(['created_at' => now()->subDays($daysAgo)])->save();

        return $import;
    }

    public function test_a_week_old_import_loses_its_sheet_and_passwords_only(): void
    {
        Storage::fake('local');
        $old = $this->import(8, 'exports/old.xlsx');
        $recent = $this->import(2, 'exports/recent.xlsx');

        $this->artisan('imports:prune-credentials')->assertSuccessful();

        Storage::disk('local')->assertMissing('exports/old.xlsx');
        $old->refresh();
        $this->assertNull($old->credentials_path);
        $this->assertSame([['name' => 'Ali', 'username' => 'ali1']], $old->result['ok']);
        $this->assertSame('No.', $old->result['errors'][0]['reason']);

        Storage::disk('local')->assertExists('exports/recent.xlsx');
        $this->assertSame('abc123', $recent->fresh()->result['ok'][0]['plain_password']);
    }

    public function test_it_is_scheduled_daily(): void
    {
        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => str_contains($e->command ?? '', 'imports:prune-credentials'));

        $this->assertCount(1, $events);
        $this->assertSame('45 3 * * *', $events->first()->expression);
    }
}
