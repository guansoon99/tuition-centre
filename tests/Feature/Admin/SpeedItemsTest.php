<?php

namespace Tests\Feature\Admin;

use App\Models\Course;
use App\Models\User;
use App\Support\CourseMedia;
use App\Support\PrivateFile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class SpeedItemsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'teacher', 'student'] as $r) {
            Role::firstOrCreate(['name' => $r, 'guard_name' => 'web']);
        }
        $this->admin = User::factory()->create(['name' => 'Zed Admin']);
        $this->admin->assignRole('admin');
    }

    /** Shown about 300px wide on a course card, so stored at 800, not 1600. */
    public function test_a_course_banner_is_stored_at_most_800px_wide(): void
    {
        Storage::fake(PrivateFile::disk());
        $course = Course::factory()->create(['code' => 'BAN1', 'name' => 'Banner course']);

        $this->actingAs($this->admin)
            ->patch(route('courses.update', $course), [
                'code' => 'BAN1', 'name' => 'Banner course',
                'banner_image' => UploadedFile::fake()->image('wide.jpg', 2400, 1200),
            ])
            ->assertSessionHasNoErrors();

        $stored = Storage::disk(PrivateFile::disk())->get($course->fresh()->banner_image);
        $this->assertSame(CourseMedia::BANNER_MAX_WIDTH, getimagesizefromstring($stored)[0]);
    }

    /** Pictures in lesson text keep the wider cap. */
    public function test_other_pictures_keep_the_1600px_cap(): void
    {
        Storage::fake(PrivateFile::disk());

        $path = CourseMedia::store(UploadedFile::fake()->image('photo.jpg', 2400, 1200), 'course-media/1/materials');

        $this->assertSame(1600, getimagesizefromstring(Storage::disk(PrivateFile::disk())->get($path))[0]);
    }

    public function test_the_users_list_is_alphabetical_ignoring_case(): void
    {
        foreach (['bravo', 'Alpha', 'charlie'] as $name) {
            User::factory()->create(['name' => $name])->assignRole('student');
        }

        $this->actingAs($this->admin)->get('/users')
            ->assertOk()
            ->assertSeeInOrder(['Alpha', 'bravo', 'charlie']);
    }
}
