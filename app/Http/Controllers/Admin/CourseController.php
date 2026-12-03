<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\CourseRequest;
use App\Models\Course;
use App\Models\Material;
use App\Models\Section;
use App\Models\Submission;
use App\Models\FeedbackFile;
use App\Models\SubmissionFile;
use App\Support\Cache\CacheKeys;
use App\Support\CourseMedia;
use Illuminate\Support\Facades\Storage;
use App\Support\PrivateFile;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class CourseController extends Controller
{
    public function index(Request $request): View
    {
        // Route middleware already enforces courses.view — anyone who reaches
        // this action is meant to see every course, active or not. (visibleTo
        // is used by the student-facing widgets, which need is_active=true.)
        $query = Course::query()
            ->withCount(['teachers', 'students', 'sections']);

        if ($search = $request->string('q')->trim()->value()) {
            $query->where(function ($q) use ($search) {
                $q->where('code', 'like', "%{$search}%")
                    ->orWhere('name', 'like', "%{$search}%");
            });
        }

        if ($request->filled('active')) {
            $query->where('is_active', $request->boolean('active'));
        }

        $courses = $query->orderByDesc('created_at')->paginate(25)->withQueryString();

        return view('admin.courses.index', [
            'courses' => $courses,
            'filters' => $request->only(['q', 'active']),
        ]);
    }

    public function create(): View
    {
        return view('admin.courses.create');
    }

    public function store(CourseRequest $request): RedirectResponse
    {
        $data = $request->validated();
        unset($data['banner_image']);

        $data['is_active'] = $request->boolean('is_active', true);
        $data['slug'] = Str::slug($data['code']);

        $course = Course::create($data);

        // Stored after the insert: the banner is filed under the course id,
        // which does not exist until the row does.
        if ($request->hasFile('banner_image')) {
            $course->update([
                'banner_image' => CourseMedia::store(
                    $request->file('banner_image'),
                    CourseMedia::bannerFolder($course->id),
                    CourseMedia::BANNER_MAX_WIDTH,
                ),
            ]);
        }

        return redirect()
            ->route('courses.edit', $course)
            ->with('status', "Course {$course->code} created.");
    }

    public function edit(Request $request, Course $course): View
    {
        // Admins and users with the courses.view permission (course managers)
        // can open the edit page for any course, active or not. Teachers
        // without courses.view can only open ACTIVE courses they teach.
        $user = $request->user();
        $this->authorizeCourseScope($request, $course);

        // One tab per request. The page used to render all four and switch
        // them client-side, which meant every load carried every tab: 150
        // materials plus 80 enrolment rows plus two 200-row candidate lists,
        // close to a megabyte, whichever tab you had actually asked for.
        // ?tab= is already in the URL and every redirect back here sets it,
        // so the tab is known before anything is loaded.
        $tabPermissions = [
            'details' => 'courses.manage_details',
            'teachers' => 'courses.manage_teachers',
            'students' => 'courses.manage_students',
            'materials' => 'sections.manage',
        ];

        $requestedTab = $request->string('tab')->value();
        if ($requestedTab && isset($tabPermissions[$requestedTab])) {
            // Asked for explicitly: 403 rather than quietly showing another
            // tab, so a missing permission is visible as such.
            abort_unless($user->can($tabPermissions[$requestedTab]), 403);
            $activeTab = $requestedTab;
        } else {
            // First tab the user may see, in nav order.
            $activeTab = collect($tabPermissions)
                ->keys()
                ->first(fn ($tab) => $user->can($tabPermissions[$tab]), 'details');
        }

        // The nav badges need counts for every tab; only the active tab
        // needs the rows themselves.
        $course->loadCount(['teachers', 'students', 'sections']);

        $teacherCandidates = collect();
        $studentCandidates = collect();
        $enrollments = collect();
        $studentSearch = '';

        if ($activeTab === 'teachers') {
            $course->load('teachers');
            $teacherCandidates = \App\Models\User::query()
                ->where('is_active', true)
                ->whereDoesntHave('roles', fn ($q) => $q->whereIn('name', ['admin', 'student']))
                ->whereNotIn('id', $course->teachers->pluck('id'))
                ->orderBy('name')
                ->limit(200)
                ->get(['id', 'username', 'name']);
        }

        if ($activeTab === 'students') {
            // Already-enrolled students are left out with a subquery rather
            // than by loading every one of them just to collect their ids;
            // the table below loads them once, through $enrollments.
            // enrollments() is the student rows only.
            $studentCandidates = \App\Models\User::role('student')
                ->where('is_active', true)
                ->whereNotIn('id', $course->enrollments()->select('user_id'))
                ->orderBy('username')
                ->limit(200)
                ->get(['id', 'username', 'name']);

            // Same search as /users: a substring of the username or the name.
            // Server-side rather than filtering rows in the browser, so it
            // works the same on a course with 300 students as with 8.
            $studentSearch = $request->string('q')->trim()->value();

            // whereHas('user') drops rows whose student has been soft deleted
            // - the enrollment survives (nothing cascades on a soft delete)
            // but ->user resolves to null, which the table would fatal on.
            $enrollments = $course->enrollments()
                ->whereHas('user', function ($u) use ($studentSearch) {
                    if ($studentSearch !== '') {
                        $u->where(function ($q) use ($studentSearch) {
                            $q->where('username', 'like', "%{$studentSearch}%")
                                ->orWhere('name', 'like', "%{$studentSearch}%");
                        });
                    }
                })
                ->with('user')
                ->orderByDesc('enrolled_at')
                ->get();
        }

        if ($activeTab === 'materials') {
            $course->load('sections.materials');
            // Lazy scheduled release: no cron, the page load is the trigger.
            // Only the materials tab shows sections, so only it needs this;
            // the student course page runs the same check on its own.
            $course->releaseDueSections();
        }

        return view('admin.courses.edit', [
            'course' => $course,
            'activeTab' => $activeTab,
            'teacherCandidates' => $teacherCandidates,
            'studentCandidates' => $studentCandidates,
            'enrollments' => $enrollments,
            'studentSearch' => $studentSearch,
        ]);
    }

    public function update(CourseRequest $request, Course $course): RedirectResponse
    {
        $this->authorizeCourseScope($request, $course);

        $data = $request->validated();

        // Old banner deleted only after the row is saved — see the note in
        // SettingsController::update. Deleting first loses the existing image
        // if storing the replacement fails.
        $replaced = null;

        if ($request->hasFile('banner_image')) {
            $replaced = $course->banner_image;
            $data['banner_image'] = CourseMedia::store(
                $request->file('banner_image'),
                CourseMedia::bannerFolder($course->id),
                CourseMedia::BANNER_MAX_WIDTH,
            );
        } else {
            unset($data['banner_image']);
        }

        // Switching a course on or off is its own permission. Without it the
        // field is ignored, so a form without the box can't deactivate a
        // course by leaving it out.
        if ($request->user()->can('courses.activate')) {
            $data['is_active'] = $request->boolean('is_active');
        } else {
            unset($data['is_active']);
        }
        $data['slug'] = Str::slug($data['code']);

        $course->update($data);

        if ($course->wasChanged('is_active')) {
            $this->bustCourseCaches($course);
        }

        CourseMedia::forget($replaced);

        return redirect()
            ->route('courses.edit', $course)
            ->with('status', 'Course updated.');
    }

    public function destroy(Request $request, Course $course): RedirectResponse
    {
        $this->authorizeCourseScope($request, $course);

        $course->update(['is_active' => false]);
        $this->bustCourseCaches($course);

        return redirect()
            ->route('courses.index')
            ->with('status', "Course {$course->code} deactivated.");
    }

    /**
     * Permanent bulk delete — admin only. Hard-deletes the selected courses
     * and lets the FK chain clear everything below them:
     *
     *   courses → sections → materials → submissions → submission_files
     *   courses → enrollments / course_views / announcements / access_logs
     *
     * This MUST be forceDelete(), not delete(). Course uses SoftDeletes, and
     * a soft delete emits `UPDATE courses SET deleted_at = ...` — an UPDATE,
     * which fires no ON DELETE CASCADE at all. Every child row would stay
     * live while we removed their files, and the course would go on squatting
     * its unique slug/code so the admin could never reuse that code.
     *
     * Order matters: caches and file paths are both read from rows the delete
     * destroys, so they're gathered first. Files are unlinked only after the
     * transaction commits — if the delete fails we want the files still on
     * disk (recoverable) rather than gone with the rows intact.
     *
     * Not reversible — grades and submissions go too. The UI wraps this in a
     * strong confirmation.
     */
    public function bulkDestroy(Request $request): RedirectResponse
    {
        // Route middleware already gates on 'courses.delete' permission.
        // Defence in depth: re-check here in case the route is ever hit
        // through a different middleware stack (queued jobs, tests, etc).
        abort_unless($request->user()->can('courses.delete'), 403);

        $data = $request->validate([
            'ids' => ['required', 'array', 'min:1'],
            'ids.*' => ['integer', 'exists:courses,id'],
        ]);

        $courses = Course::whereIn('id', $data['ids'])->get();
        if ($courses->isEmpty()) {
            return redirect()->back(fallback: route('courses.index'));
        }
        $courseIds = $courses->pluck('id')->all();

        // --- 1. Bust caches while the membership rows still exist. ---
        foreach ($courses as $course) {
            $this->bustCourseCaches($course);
        }

        // --- 2. Collect every file path the cascade is about to orphan. ---
        // withTrashed() throughout: a soft-deleted section or material is
        // still a real row that the cascade will remove, and its file is
        // still on disk. Miss it here and the row vanishes with the only
        // reference to that file — it leaks forever.

        $sectionIds = Section::withTrashed()
            ->whereIn('course_id', $courseIds)
            ->pluck('id');

        $materialIds = Material::withTrashed()
            ->whereIn('section_id', $sectionIds)
            ->pluck('id');

        $materialPaths = Material::withTrashed()
            ->whereIn('id', $materialIds)
            ->whereNotNull('file_path')
            ->pluck('file_path')
            ->all();

        $submissionIds = Submission::whereIn('material_id', $materialIds)->select('id');

        $submissionPaths = SubmissionFile::whereIn('submission_id', $submissionIds)
            ->whereNotNull('file_path')
            ->pluck('file_path')
            ->all();

        // Feedback files are stored per course too, and nothing else will
        // reclaim them once the course rows are gone.
        $submissionPaths = array_merge($submissionPaths, FeedbackFile::whereIn('submission_id', $submissionIds)
            ->whereNotNull('file_path')
            ->pluck('file_path')
            ->all());

        // --- 3. Drop the rows. The FK chain clears everything downstream. ---
        DB::transaction(function () use ($courseIds) {
            Course::whereIn('id', $courseIds)->forceDelete();
        });

        // --- 4. DB is committed — now free the disk. ---
        // Banners live on the public uploads disk; materials and submissions
        // are private and live on the default disk.
        foreach ([...$materialPaths, ...$submissionPaths] as $path) {
            PrivateFile::forget($path);
        }

        // Images and video embedded in lesson text. These are not in any
        // column — the only reference is a URL inside the rich-text body, so
        // the path-collecting queries above never saw them. The whole course
        // is gone, so the whole folder goes.
        foreach ($courseIds as $courseId) {
            Storage::disk(CourseMedia::disk())
                ->deleteDirectory(CourseMedia::folder($courseId));
        }

        // Return to the exact filtered URL the admin was on — Laravel's
        // back() uses the session's previous URL, which is the /courses
        // page (with its ?q=&active=… query string) that submitted this POST.
        return redirect()->back(fallback: route('courses.index'));
    }

    public function activate(Request $request, Course $course): RedirectResponse
    {
        // An inactive course is the whole point here, so only the teaching
        // check applies, not the active one.
        $this->authorizeCourseScope($request, $course, mustBeActive: false);

        $course->update(['is_active' => true]);
        $this->bustCourseCaches($course);

        return redirect()
            ->route('courses.index')
            ->with('status', "Course {$course->code} activated.");
    }

    /**
     * Which courses a user may manage at all. Admins and course managers
     * (courses.view) reach every course; anyone else only ACTIVE courses
     * they teach. The route permission says what they may do; this says to
     * which course, so a teacher allowed to edit course details can't edit
     * someone else's course by changing the slug in the URL.
     */
    private function authorizeCourseScope(Request $request, Course $course, bool $mustBeActive = true): void
    {
        $user = $request->user();
        if ($user->hasRole('admin') || $user->can('courses.view')) {
            return;
        }

        abort_unless($user->teaches($course), 403, Course::NOT_A_TEACHER_MESSAGE);
        if ($mustBeActive) {
            abort_unless($course->is_active, 403);
        }
    }

    private function bustCourseCaches(Course $course): void
    {
        // Every user linked to this course (student OR teacher) sees it
        // through Course::visibleTo(), which is cached under userEnrolled
        // on the Home page. One pass over all memberships covers both.
        foreach ($course->courseMemberships()->pluck('user_id')->unique() as $userId) {
            Cache::forget(CacheKeys::userEnrolled($userId));
            Cache::forget(CacheKeys::userRecent($userId));
            Cache::forget(CacheKeys::userCourseMemberships($userId));
        }
    }
}
