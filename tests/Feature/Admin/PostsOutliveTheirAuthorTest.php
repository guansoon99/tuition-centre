<?php

namespace Tests\Feature\Admin;

use App\Models\Announcement;
use App\Models\Event;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Announcements and events are not tied to the account that posted them:
 * removing that account for good leaves the posts in place.
 */
class PostsOutliveTheirAuthorTest extends TestCase
{
    use RefreshDatabase;

    public function test_neither_table_records_an_author(): void
    {
        $this->assertFalse(Schema::hasColumn('announcements', 'created_by_user_id'));
        $this->assertFalse(Schema::hasColumn('events', 'created_by_user_id'));
    }

    public function test_posts_survive_their_author_being_deleted_for_good(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        $author = User::factory()->create(['is_active' => true]);
        $author->assignRole('admin');

        $this->actingAs($author)->post(route('announcements.store'), [
            'title' => 'Notice',
            'type' => Announcement::TYPE_TEXT,
            'body' => 'Hello',
            'audience' => 'all',
        ])->assertSessionHasNoErrors();

        $this->actingAs($author)->postJson('/calendar/events', [
            'title' => 'Sports Day',
            'date' => now()->addWeek()->format('Y-m-d'),
        ])->assertOk();

        $this->assertSame(1, Announcement::count());
        $this->assertSame(1, Event::count());

        $author->forceDelete();

        $this->assertSame(1, Announcement::count());
        $this->assertSame(1, Event::count());
    }
}
