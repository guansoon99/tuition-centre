<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AnnouncementImageController;
use App\Http\Controllers\CourseMediaController;
use App\Http\Controllers\Admin\AnnouncementController;
use App\Http\Controllers\Admin\BannerController;
use App\Http\Controllers\Admin\HomepageController;
use App\Http\Controllers\Admin\ContactController;
use App\Http\Controllers\Admin\CourseController as AdminCourseController;
use App\Http\Controllers\Admin\EventController;
use App\Http\Controllers\Admin\CourseTeacherController;
use App\Http\Controllers\Admin\EnrollmentController;
use App\Http\Controllers\Admin\ImportStudentsController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Student\CourseController;
use App\Http\Controllers\Student\HomeController;
use App\Http\Controllers\Student\MaterialController;
use App\Http\Controllers\Student\SubmissionController;
use App\Http\Controllers\Teacher\MaterialController as TeacherMaterialController;
use App\Http\Controllers\Teacher\SectionController as TeacherSectionController;
use App\Http\Controllers\Teacher\FeedbackFileController as TeacherFeedbackFileController;
use App\Http\Controllers\Teacher\SubmissionController as TeacherSubmissionController;
use Illuminate\Support\Facades\Route;

// Public landing (guests) + dashboard (auth) — controller branches on auth state.
// `active` middleware still runs so a deactivated logged-in user gets kicked out.
Route::middleware('active')->get('/', [HomeController::class, 'index'])->name('home');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store']);
});

Route::middleware(['auth', 'active'])->group(function () {
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');

    Route::get('/account', [AccountController::class, 'show'])->name('account.show');
    Route::post('/account/password', [AccountController::class, 'updatePassword'])->name('account.password');

    // Embedded lesson media. The URL is saved into the editor's HTML, so it
    // must stay stable — hence the course id rather than its slug, which
    // changes when a course is renamed. Grants nothing by itself: every hit is
    // authorised, then redirected to a short-lived signed URL.
    Route::get('/courses/{course:id}/media/{folder}/{file}', [CourseMediaController::class, 'show'])
        ->whereNumber('course')
        ->whereIn('folder', \App\Support\CourseMedia::SERVED_FOLDERS)
        ->where('file', '[A-Za-z0-9\-]+\.[A-Za-z0-9]+')
        ->name('course-media.show');

    // Announcement images live on the private disk — this is the only way to
    // fetch one, and it checks the caller is in the announcement's audience.
    Route::get('/announcement-images/{announcement}', [AnnouncementImageController::class, 'show'])
        ->name('announcements.image');

    Route::get('/materials/{material}', [MaterialController::class, 'view'])->name('materials.view');
    Route::get('/materials/{material}/download', [MaterialController::class, 'download'])->name('materials.download');
    Route::get('/materials/{material}/demo', [MaterialController::class, 'demoPlaceholder'])
        ->name('materials.demo-placeholder');
    Route::get('/materials/{material}/stream', [MaterialController::class, 'demoStream'])
        ->name('materials.demo-stream');

    // Assignment submissions — student uploads / removes / downloads own files;
    // teacher can also download any file for the assignments they own.
    // Direct-to-R2 upload, in two steps: presign hands the browser a URL to
    // PUT to, register accepts the object once it has landed. Both are needed
    // — the file bypasses this server entirely in between.
    // Rate-limited per user: each presign is a URL that can park a file in
    // the bucket until the orphan sweep finds it. 60 a minute is far more
    // than a student submitting several files ever needs.
    Route::post('/assignments/{material}/presign', [SubmissionController::class, 'presign'])
        ->middleware('throttle:60,1')->name('submissions.presign');
    Route::post('/assignments/{material}/register', [SubmissionController::class, 'register'])
        ->middleware('throttle:60,1')->name('submissions.register');
    // Fallback for disks that cannot presign (dev) and networks that block
    // the R2 endpoint (some schools). Bytes pass through PHP here.
    Route::post('/assignments/{material}/upload', [SubmissionController::class, 'upload'])
        ->name('submissions.upload');
    Route::delete('/submission-files/{file}', [SubmissionController::class, 'destroyFile'])
        ->name('submission-files.destroy');
    Route::get('/submission-files/{file}/download', [SubmissionController::class, 'download'])
        ->name('submission-files.download');
    // Feedback the teacher returned. Readable by the student it belongs to,
    // which is why it is here rather than in the staff-only group below.
    Route::get('/feedback-files/{file}/download', [TeacherFeedbackFileController::class, 'download'])
        ->name('feedback-files.download');

    // -----------------------------------------------------------------
    // Courses
    // -----------------------------------------------------------------

    // /courses/create + POST /courses must come before /courses/{slug}.
    // Creating a course takes the courses.create permission; admins pass
    // every permission check. Static /courses/create stays ahead of the
    // /{course:slug} routes below.
    Route::middleware('permission:courses.create')->group(function () {
        Route::get('/courses/create', [AdminCourseController::class, 'create'])->name('courses.create');
        Route::post('/courses', [AdminCourseController::class, 'store'])->name('courses.store');
    });

    // Permanent bulk delete — gated by the delegatable courses.delete
    // permission (admin bypasses everything via the policy `before` hook
    // in the usual way). Hard removes courses + cascades sections /
    // materials / enrollments and cleans up their files.
    Route::middleware('permission:courses.delete')->group(function () {
        Route::post('/courses/bulk-destroy', [AdminCourseController::class, 'bulkDestroy'])->name('courses.bulk-destroy');
    });

    // Full course list (admin dashboard) — needs courses.view to see every
    // course including inactive ones. Teachers without this permission
    // reach their own courses via the Home page instead.
    Route::middleware('permission:courses.view')->group(function () {
        Route::get('/courses', [AdminCourseController::class, 'index'])->name('courses.index');
    });

    // Course edit page — auth only at the route layer so the controller can
    // apply the per-course policy: admin OR courses.view users open any
    // course; teachers can open active courses they teach. Per-tab actions
    // inside are still gated by the finer perms further below.
    Route::get('/courses/{course:slug}/edit', [AdminCourseController::class, 'edit'])->name('courses.edit');

    // Course content view — auth only; CoursePolicy@view decides who passes.
    Route::get('/courses/{course:slug}', [CourseController::class, 'show'])->name('courses.show');

    // Per-user fold state for a section (persists across devices).
    Route::post('/sections/{section}/toggle-fold', [CourseController::class, 'toggleFold'])
        ->name('sections.toggle-fold');

    // Section + material CRUD — `sections.manage` permission + teaches() scope
    // enforced by the policy.
    Route::middleware('permission:sections.manage')->group(function () {
        Route::get('/courses/{course:slug}/sections/create', [TeacherSectionController::class, 'create'])->name('sections.create');
        Route::post('/courses/{course:slug}/sections', [TeacherSectionController::class, 'store'])->name('sections.store');
        Route::post('/courses/{course:slug}/sections/quick-insert', [TeacherSectionController::class, 'quickInsert'])
            ->name('sections.quick-insert');
        // Course-scoped on purpose. The endpoints these replace took no course
        // and checked only the sections.manage permission, so any teacher
        // holding it could upload media unattached to a course they teach.
        Route::post('/courses/{course:id}/media/image', [CourseMediaController::class, 'uploadImage'])
            ->whereNumber('course')->name('course-media.upload-image');
        // Video goes direct to R2 like submissions do — a lesson video is the
        // one upload here large enough that proxying it would hold a worker
        // for the whole transfer and hit Cloudflare's 100MB ceiling.
        Route::post('/courses/{course:id}/media/presign-video', [CourseMediaController::class, 'presignVideo'])
            ->middleware('throttle:30,1')->whereNumber('course')->name('course-media.presign-video');
        Route::post('/courses/{course:id}/media/register-video', [CourseMediaController::class, 'registerVideo'])
            ->middleware('throttle:30,1')->whereNumber('course')->name('course-media.register-video');
        Route::post('/courses/{course:id}/media/video', [CourseMediaController::class, 'uploadVideo'])
            ->whereNumber('course')->name('course-media.upload-video');
        Route::get('/sections/{section}/edit', [TeacherSectionController::class, 'edit'])->name('sections.edit');
        Route::patch('/sections/{section}', [TeacherSectionController::class, 'update'])->name('sections.update');
        // Visibility flip from the section menu. The edit form does the same
        // through its Status select; this is the one-click version.
        Route::post('/sections/{section}/hide', [TeacherSectionController::class, 'hide'])->name('sections.hide');
        Route::post('/sections/{section}/unhide', [TeacherSectionController::class, 'unhide'])->name('sections.unhide');
        Route::delete('/sections/{section}', [TeacherSectionController::class, 'destroy'])->name('sections.destroy');

        Route::get('/sections/{section}/materials/create', [TeacherMaterialController::class, 'create'])->name('materials.create');
        Route::get('/sections/{section}/materials/create-modal', [TeacherMaterialController::class, 'createModal'])
            ->name('materials.create-modal');
        Route::post('/sections/{section}/materials', [TeacherMaterialController::class, 'store'])->name('materials.store');
        Route::patch('/sections/{section}/materials/reorder', [TeacherMaterialController::class, 'reorder'])->name('materials.reorder');
        Route::get('/materials/{material}/edit', [TeacherMaterialController::class, 'edit'])->name('materials.edit');
        // Fragment for the edit modal on the Materials tab — loaded on open
        // so the page doesn't ship one copy per material.
        Route::get('/materials/{material}/edit-modal', [TeacherMaterialController::class, 'editModal'])
            ->name('materials.edit-modal');
        // Same arrangement for sections: the edit form is fetched on open
        // rather than shipped once per section with the page.
        Route::get('/sections/{section}/edit-modal', [TeacherSectionController::class, 'editModal'])
            ->name('sections.edit-modal');
        Route::patch('/materials/{material}', [TeacherMaterialController::class, 'update'])->name('materials.update');
        // The material menu's one-click actions. Hide/Show is the edit form's
        // Published checkbox; Move right/left is an indent.
        Route::post('/materials/{material}/hide', [TeacherMaterialController::class, 'hide'])->name('materials.hide');
        Route::post('/materials/{material}/unhide', [TeacherMaterialController::class, 'unhide'])->name('materials.unhide');
        Route::post('/materials/{material}/move-right', [TeacherMaterialController::class, 'moveRight'])->name('materials.move-right');
        Route::post('/materials/{material}/move-left', [TeacherMaterialController::class, 'moveLeft'])->name('materials.move-left');
        Route::delete('/materials/{material}', [TeacherMaterialController::class, 'destroy'])->name('materials.destroy');

        Route::patch('/submissions/{submission}/grade', [TeacherSubmissionController::class, 'grade'])
            ->name('submissions.grade');
        // Fragment for the grading modal — loaded on open, so a large roster
        // does not ship one copy of the form per student.
        Route::get('/submissions/{submission}/grade-modal', [TeacherSubmissionController::class, 'gradeModal'])
            ->name('submissions.grade-modal');
        Route::get('/assignments/{material}/download-all', [TeacherSubmissionController::class, 'downloadAll'])
            ->name('submissions.download-all');
        Route::get('/assignments/{material}/download-status', [TeacherSubmissionController::class, 'downloadStatus'])
            ->name('submissions.download-status');

        Route::post('/submissions/{submission}/feedback-files', [TeacherFeedbackFileController::class, 'store'])
            ->name('feedback-files.store');
        Route::delete('/feedback-files/{file}', [TeacherFeedbackFileController::class, 'destroy'])
            ->name('feedback-files.destroy');
    });

    // Course staff management — admins only.
    Route::middleware('permission:courses.manage_teachers')->group(function () {
        Route::post('/courses/{course:slug}/teachers', [CourseTeacherController::class, 'store'])
            ->name('courses.teachers.store');
        Route::delete('/courses/{course:slug}/teachers/{user}', [CourseTeacherController::class, 'destroy'])
            ->name('courses.teachers.destroy');
    });

    // Enrollment management — `courses.manage_students` + teaches() scope.
    Route::middleware('permission:courses.manage_students')->group(function () {
        Route::post('/courses/{course:slug}/enrollments', [EnrollmentController::class, 'store'])
            ->name('courses.enrollments.store');
        Route::post('/courses/{course:slug}/enrollments/import', [EnrollmentController::class, 'bulkImport'])
            ->name('courses.enrollments.import');
        Route::get('/courses/{course:slug}/enrollments/import/template', [EnrollmentController::class, 'importTemplate'])
            ->name('courses.enrollments.import.template');
        Route::patch('/courses/{course:slug}/enrollments/{enrollment}', [EnrollmentController::class, 'update'])
            ->name('courses.enrollments.update');
        Route::delete('/courses/{course:slug}/enrollments/{enrollment}', [EnrollmentController::class, 'destroy'])
            ->name('courses.enrollments.destroy');
    });

    // Course field edits (code, name, description, banner).
    Route::middleware('permission:courses.manage_details')->group(function () {
        Route::patch('/courses/{course:slug}', [AdminCourseController::class, 'update'])->name('courses.update');
    });
    Route::middleware('permission:courses.activate')->group(function () {
        // destroy = soft-deactivate; activate = re-enable.
        Route::delete('/courses/{course:slug}', [AdminCourseController::class, 'destroy'])->name('courses.destroy');
        Route::post('/courses/{course:slug}/activate', [AdminCourseController::class, 'activate'])->name('courses.activate');
    });

    // Users — /users/create must come before /users/{user} to avoid the
    // slug route catching it.
    Route::middleware('permission:users.create')->group(function () {
        Route::get('/users/create', [AdminUserController::class, 'create'])->name('users.create');
        Route::post('/users', [AdminUserController::class, 'store'])->name('users.store');
    });
    Route::middleware('permission:users.export')->group(function () {
        Route::get('/users/export', [AdminUserController::class, 'export'])->name('users.export');
    });
    Route::middleware('permission:users.view')->group(function () {
        Route::get('/users', [AdminUserController::class, 'index'])->name('users.index');
        Route::get('/users/{user}', [AdminUserController::class, 'show'])->name('users.show');
    });
    Route::middleware('permission:users.edit')->group(function () {
        Route::get('/users/{user}/edit', [AdminUserController::class, 'edit'])->name('users.edit');
        Route::patch('/users/{user}', [AdminUserController::class, 'update'])->name('users.update');
    });
    Route::middleware('permission:users.deactivate')->group(function () {
        Route::delete('/users/{user}', [AdminUserController::class, 'destroy'])->name('users.destroy');
        Route::post('/users/{user}/activate', [AdminUserController::class, 'activate'])->name('users.activate');
    });

    // Permanent bulk delete — separate permission from deactivate. Either
    // Delete (any role) or Delete Student (students only) opens the door;
    // the controller enforces which accounts each may actually remove, plus
    // the safety rules (can't delete self, can't delete admin users).
    Route::middleware('permission:users.delete|users.delete_student')->group(function () {
        Route::post('/users/bulk-destroy', [AdminUserController::class, 'bulkDestroy'])->name('users.bulk-destroy');
    });

    // Homepage — edited on the page itself. View opens the page in the back
    // office as visitors see it; Edit adds the controls and the saves.
    Route::middleware('permission:homepage.view|homepage.edit')->group(function () {
        Route::get('/homepage/edit', [HomepageController::class, 'edit'])->name('homepage.edit');
    });
    Route::middleware('permission:homepage.edit')->group(function () {
        Route::post('/homepage/upload-image', [HomepageController::class, 'uploadImage'])->name('homepage.upload-image');
        Route::put('/homepage/{block}', [HomepageController::class, 'update'])->name('homepage.update');
    });

    // Banner — split per-action so admins can grant view/create/edit/delete separately.
    // Static /banner/create MUST come before the /{slide} show route to avoid
    // being caught by the parameterised route.
    Route::middleware('permission:banner.create')->group(function () {
        Route::get('/banner/create', [BannerController::class, 'create'])->name('banner.create');
        Route::post('/banner', [BannerController::class, 'store'])->name('banner.store');
    });
    Route::middleware('permission:banner.view')->group(function () {
        Route::get('/banner', [BannerController::class, 'index'])->name('banner.index');
    });
    Route::middleware('permission:banner.edit')->group(function () {
        // Static /banner/reorder MUST come before /{slide} to avoid collision.
        Route::patch('/banner/reorder', [BannerController::class, 'reorder'])->name('banner.reorder');
        Route::get('/banner/{slide}/edit', [BannerController::class, 'edit'])->name('banner.edit');
        Route::patch('/banner/{slide}', [BannerController::class, 'update'])->name('banner.update');
        // Status: hide a slide without deleting it. Two routes rather than a
        // toggle, so a double-submit cannot flip it straight back.
        Route::post('/banner/{slide}/deactivate', [BannerController::class, 'deactivate'])->name('banner.deactivate');
        Route::post('/banner/{slide}/activate', [BannerController::class, 'activate'])->name('banner.activate');
    });
    Route::middleware('permission:banner.delete')->group(function () {
        Route::delete('/banner/{slide}', [BannerController::class, 'destroy'])->name('banner.destroy');
    });

    // Website Settings
    Route::middleware('permission:settings.view')->group(function () {
        Route::get('/settings', [SettingsController::class, 'show'])->name('settings.show');
    });
    Route::middleware('permission:settings.edit')->group(function () {
        Route::patch('/settings', [SettingsController::class, 'update'])->name('settings.update');
    });

    // Contacts — per-action permissions (contact.view / .create / .edit / .delete).
    Route::middleware('permission:contact.view')->group(function () {
        Route::get('/contacts', [ContactController::class, 'index'])->name('contacts.index');
    });
    Route::middleware('permission:contact.create')->group(function () {
        // Static /contacts/create MUST come before /{contact} to avoid parameter collision.
        Route::get('/contacts/create', [ContactController::class, 'create'])->name('contacts.create');
        Route::post('/contacts', [ContactController::class, 'store'])->name('contacts.store');
    });
    Route::middleware('permission:contact.edit')->group(function () {
        // Static /contacts/reorder before /{contact} for the same reason.
        Route::patch('/contacts/reorder', [ContactController::class, 'reorder'])->name('contacts.reorder');
        Route::get('/contacts/{contact}/edit', [ContactController::class, 'edit'])->name('contacts.edit');
        Route::patch('/contacts/{contact}', [ContactController::class, 'update'])->name('contacts.update');
        Route::post('/contacts/{contact}/deactivate', [ContactController::class, 'deactivate'])->name('contacts.deactivate');
        Route::post('/contacts/{contact}/activate', [ContactController::class, 'activate'])->name('contacts.activate');
    });
    Route::middleware('permission:contact.delete')->group(function () {
        Route::delete('/contacts/{contact}', [ContactController::class, 'destroy'])->name('contacts.destroy');
    });

    // Calendar — viewing is open to any authenticated user. CUD is gated
    // per-action via calendar.create / .edit / .delete.
    Route::get('/calendar', [EventController::class, 'index'])->name('calendar.index');
    Route::get('/calendar/events', [EventController::class, 'events'])->name('calendar.events');
    Route::middleware('permission:calendar.create')->group(function () {
        Route::post('/calendar/events', [EventController::class, 'store'])->name('calendar.events.store');
    });
    Route::middleware('permission:calendar.edit')->group(function () {
        Route::patch('/calendar/events/{event}', [EventController::class, 'update'])->name('calendar.events.update');
    });
    Route::middleware('permission:calendar.delete')->group(function () {
        Route::delete('/calendar/events/{event}', [EventController::class, 'destroy'])->name('calendar.events.destroy');
    });

    // Announcements — split per-action.
    // Static /announcements/create MUST come before the /{announcement} show
    // route to avoid being caught by the parameterised route.
    Route::middleware('permission:announcements.create')->group(function () {
        Route::get('/announcements/create', [AnnouncementController::class, 'create'])->name('announcements.create');
        Route::post('/announcements', [AnnouncementController::class, 'store'])->name('announcements.store');
    });
    Route::middleware('permission:announcements.view')->group(function () {
        Route::get('/announcements', [AnnouncementController::class, 'index'])->name('announcements.index');
    });
    Route::middleware('permission:announcements.edit')->group(function () {
        // Static /announcements/reorder MUST come before /{announcement} to avoid collision.
        Route::patch('/announcements/reorder', [AnnouncementController::class, 'reorder'])->name('announcements.reorder');
        Route::get('/announcements/{announcement}/edit', [AnnouncementController::class, 'edit'])->name('announcements.edit');
        Route::patch('/announcements/{announcement}', [AnnouncementController::class, 'update'])->name('announcements.update');
        // Status: hide an announcement from every recipient without deleting it.
        Route::post('/announcements/{announcement}/deactivate', [AnnouncementController::class, 'deactivate'])->name('announcements.deactivate');
        Route::post('/announcements/{announcement}/activate', [AnnouncementController::class, 'activate'])->name('announcements.activate');
    });
    Route::middleware('permission:announcements.delete')->group(function () {
        Route::delete('/announcements/{announcement}', [AnnouncementController::class, 'destroy'])->name('announcements.destroy');
    });

    // Roles — split per-action. Static /roles/create MUST come before the
    // /roles/{role}/edit slug routes to avoid slug collisions.
    Route::middleware('permission:roles.create')->group(function () {
        Route::get('/roles/create', [RoleController::class, 'create'])->name('roles.create');
        Route::post('/roles', [RoleController::class, 'store'])->name('roles.store');
    });
    Route::middleware('permission:roles.view')->group(function () {
        Route::get('/roles', [RoleController::class, 'index'])->name('roles.index');
    });
    Route::middleware('permission:roles.edit')->group(function () {
        Route::get('/roles/{role}/edit', [RoleController::class, 'edit'])->name('roles.edit');
        Route::patch('/roles/{role}', [RoleController::class, 'update'])->name('roles.update');
    });
    Route::middleware('permission:roles.delete')->group(function () {
        Route::delete('/roles/{role}', [RoleController::class, 'destroy'])->name('roles.destroy');
    });

    // Import students
    Route::middleware('permission:users.import')->group(function () {
        Route::get('/import-students', [ImportStudentsController::class, 'show'])->name('import.show');
        Route::get('/import-students/sample', [ImportStudentsController::class, 'downloadSample'])->name('import.sample');
        Route::post('/import-students/preview', [ImportStudentsController::class, 'preview'])->name('import.preview');
        Route::post('/import-students/run', [ImportStudentsController::class, 'run'])->name('import.run');
        Route::post('/import-students/cancel', [ImportStudentsController::class, 'cancel'])->name('import.cancel');
        // The run is a background job; the page polls this until it is done.
        Route::get('/import-students/status/{import}', [ImportStudentsController::class, 'status'])
            ->whereNumber('import')->name('import.status');
        Route::get('/import-students/errors', [ImportStudentsController::class, 'downloadPreviewErrors'])->name('import.preview-errors');
        Route::get('/import-students/errors/{import}', [ImportStudentsController::class, 'downloadErrors'])
            ->whereNumber('import')->name('import.errors');
        Route::get('/import-students/credentials/{import}', [ImportStudentsController::class, 'downloadCredentials'])
            ->whereNumber('import')->name('import.credentials');
    });
});
