<?php

namespace Tests\Feature\Admin;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The search box on the course edit page's students tab. Same rule as
 * /users: a substring of the username or the name. It filters the table in
 * the browser as you type (no reload, so the cursor stays in the box); a
 * ?q= in the address opens the tab already narrowed, rows that do not
 * match hidden before the page shows.
 */
class CourseStudentsSearchTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Course $course;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['admin', 'teacher', 'student'] as $r) {
            Role::firstOrCreate(['name' => $r, 'guard_name' => 'web']);
        }

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->course = Course::factory()->create(['is_active' => true]);

        foreach ([['aiman_r', 'Aiman Rashid'], ['beatrice_k', 'Beatrice Koh'], ['chong_wl', 'Chong Wei Lun']] as [$username, $name]) {
            $student = User::factory()->create(['username' => $username, 'name' => $name]);
            $student->assignRole('student');
            Enrollment::create([
                'course_id' => $this->course->id, 'user_id' => $student->id,
                'role_on_course' => Enrollment::ROLE_STUDENT, 'is_active' => true, 'enrolled_at' => now(),
            ]);
        }
    }

    private function studentsTab(string $q = '')
    {
        return $this->actingAs($this->admin)
            ->get(route('courses.edit', ['course' => $this->course, 'tab' => 'students', 'q' => $q]));
    }

    /** @return array<string,bool> username => shown */
    private function rows($response): array
    {
        preg_match_all('/<tr data-student-row\s+data-username="([^"]+)"[^>]*?(style="display: none")?\s*>/', $response->getContent(), $m, PREG_SET_ORDER);

        return collect($m)->mapWithKeys(fn ($r) => [$r[1] => empty($r[2])])->all();
    }

    public function test_without_a_search_every_student_is_listed(): void
    {
        $response = $this->studentsTab()->assertOk();

        $this->assertSame(['aiman_r' => true, 'beatrice_k' => true, 'chong_wl' => true], $this->rows($response));
    }

    public function test_searching_by_username_narrows_the_list(): void
    {
        $response = $this->studentsTab('beat')->assertOk()->assertSeeText('1 of 3 match');

        $this->assertSame(['aiman_r' => false, 'beatrice_k' => true, 'chong_wl' => false], $this->rows($response));
    }

    public function test_searching_by_name_narrows_the_list_ignoring_case(): void
    {
        $response = $this->studentsTab('wei LUN')->assertOk();

        $this->assertSame(['aiman_r' => false, 'beatrice_k' => false, 'chong_wl' => true], $this->rows($response));
    }

    public function test_no_match_says_so_rather_than_no_students_enrolled(): void
    {
        $this->studentsTab('zzz')->assertOk()
            ->assertSee('No students match')
            ->assertDontSee('No students enrolled')
            ->assertSeeText('0 of 3 match');
    }

    /** Typing filters in place: the box no longer submits the page. */
    public function test_the_box_filters_in_the_browser_instead_of_reloading(): void
    {
        $this->studentsTab()->assertOk()
            ->assertSee('x-model="q" @input="filter()"', false)
            ->assertSee('@submit.prevent="filter()"', false)
            ->assertDontSee('$el.form.submit()', false);
    }

    public function test_the_search_form_stays_on_the_students_tab(): void
    {
        $this->studentsTab('beat')->assertOk()
            ->assertSee('name="tab" value="students"', false)
            ->assertSee('value="beat"', false);
    }

    public function test_the_search_leaves_the_enroll_dropdown_alone(): void
    {
        // The search is for the table. A student not yet enrolled must still
        // be offered in the Enroll form whatever the box says.
        $outsider = User::factory()->create(['username' => 'dina_o', 'name' => 'Dina Ong']);
        $outsider->assignRole('student');

        $this->studentsTab('beat')->assertOk()->assertSee('dina_o');
    }
}
