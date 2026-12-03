<?php

namespace Tests\Feature\Admin;

use App\Models\HomepageBlock;
use App\Models\StudentImport;
use App\Models\User;
use App\Support\PublicFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Homepage pictures and import spreadsheets that were stored but never used. */
class SweepLeftoverUploadsTest extends TestCase
{
    use RefreshDatabase;

    private function age(string $disk, string $path, int $hours): void
    {
        touch(Storage::disk($disk)->path($path), now()->subHours($hours)->getTimestamp());
    }

    public function test_unused_old_leftovers_go_and_everything_in_use_or_recent_stays(): void
    {
        $public = PublicFile::disk();
        Storage::fake($public);
        Storage::fake('local');

        foreach (['used', 'unused', 'fresh'] as $name) {
            Storage::disk($public)->put("homepage/images/{$name}.webp", 'img');
        }
        HomepageBlock::updateOrCreate(['key' => 'reviews'], ['data' => [
            'items' => [['name' => 'A', 'stars' => 5, 'image' => 'homepage/images/used.webp', 'quote' => 'Good']],
        ]]);
        $this->age($public, 'homepage/images/used.webp', 48);
        $this->age($public, 'homepage/images/unused.webp', 48);

        Storage::disk('local')->put('imports/abandoned.xlsx', 'x');
        Storage::disk('local')->put('imports/running.xlsx', 'x');
        $this->age('local', 'imports/abandoned.xlsx', 48);
        $this->age('local', 'imports/running.xlsx', 48);
        StudentImport::create([
            'user_id' => User::factory()->create()->id, 'original_name' => 'r.xlsx',
            'stored_path' => 'imports/running.xlsx', 'mode' => 'skip', 'status' => StudentImport::STATUS_RUNNING,
        ]);

        $this->artisan('uploads:sweep-leftovers')->assertSuccessful();

        Storage::disk($public)->assertExists('homepage/images/used.webp');
        Storage::disk($public)->assertMissing('homepage/images/unused.webp');
        Storage::disk($public)->assertExists('homepage/images/fresh.webp');
        Storage::disk('local')->assertMissing('imports/abandoned.xlsx');
        Storage::disk('local')->assertExists('imports/running.xlsx');
    }
}
