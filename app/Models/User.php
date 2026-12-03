<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable
{
    use HasFactory, HasRoles, Notifiable;

    protected $fillable = [
        'username',
        'name',
        'email',
        'phone',
        'ic_number',
        'candidate_number',
        'password',
        'plain_password',
        'is_active',
        'last_login_at',
        'login_count',
        'notes',
    ];

    protected $hidden = [
        'password',
        'plain_password',
        'remember_token',
    ];

    protected $casts = [
        'last_login_at' => 'datetime',
        'login_count' => 'integer',
        'is_active' => 'boolean',
        'password' => 'hashed',
        // Kept so an admin can tell a student the password the centre issued.
        // Encrypted with APP_KEY so a database dump or backup alone doesn't
        // hand out every student's login.
        'plain_password' => 'encrypted',
    ];

    /**
     * IC numbers are unique, so "010203-14-5678" and "010203145678" must be
     * the same value: stored without spaces or dashes, upper-cased (passport
     * numbers have letters), and blank as NULL — the unique index allows any
     * number of NULLs but only one ''.
     */
    public static function normalizeIc(?string $ic): ?string
    {
        $ic = strtoupper(str_replace([' ', '-'], '', trim((string) $ic)));

        return $ic === '' ? null : $ic;
    }

    protected function icNumber(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::make(
            set: fn (?string $value) => static::normalizeIc($value),
        );
    }

    /**
     * A student account and nothing else. The Delete Student permission
     * reaches only these.
     */
    public function isStudentOnly(): bool
    {
        return $this->hasExactRoles(['student']);
    }

    /**
     * Remove an account completely: the row, everything the database
     * cascades from it (enrollments and teacher memberships, submissions
     * with their file and feedback rows, course views, collapsed sections,
     * student imports), the files those rows pointed at in storage,
     * notifications and roles.
     *
     * What a staff member made stays: materials, grades and feedback keep
     * existing with their uploader/grader cleared by the foreign keys, and
     * announcements and events record no author at all.
     *
     * Feedback files go too: they hang off the student's submission, and
     * once the submission row is gone nothing could ever reach or remove
     * them.
     *
     * Rows first, then files, the same order as Material::deleteForGood: if
     * the storage delete fails partway, the worst case is a file nothing
     * points at (swept by submissions:sweep-orphans), never a row pointing at
     * a missing file.
     */
    public function deleteForGood(): void
    {
        $submissionIds = Submission::where('user_id', $this->id)->select('id');
        // "Download all" ZIPs of assignments they handed in contain their work.
        $assignmentIds = Submission::where('user_id', $this->id)->distinct()->pluck('material_id');
        $paths = array_merge(
            SubmissionFile::whereIn('submission_id', $submissionIds)->pluck('file_path')->all(),
            FeedbackFile::whereIn('submission_id', $submissionIds)->pluck('file_path')->all(),
        );
        // Spreadsheets this account imported, and the credential sheets made
        // from them: their rows cascade away, so nothing else would find them.
        $importPaths = StudentImport::where('user_id', $this->id)->get(['stored_path', 'credentials_path'])
            ->flatMap(fn ($import) => [$import->stored_path, $import->credentials_path])
            ->filter()->values()->all();

        // No session to clear: sessions are files, and a session whose user
        // no longer exists is logged out on its next request.
        \Illuminate\Support\Facades\DB::transaction(function () {
            $this->notifications()->delete();

            // HasRoles detaches roles and permissions on delete.
            $this->delete();
        });

        foreach ([
            \App\Support\Cache\CacheKeys::userEnrolled($this->id),
            \App\Support\Cache\CacheKeys::userRecent($this->id),
            \App\Support\Cache\CacheKeys::userCourseMemberships($this->id),
        ] as $key) {
            \Illuminate\Support\Facades\Cache::forget($key);
        }

        foreach ($paths as $path) {
            \App\Support\PrivateFile::forget($path);
        }
        foreach ($importPaths as $path) {
            \Illuminate\Support\Facades\Storage::disk('local')->delete($path);
        }
        foreach ($assignmentIds as $assignmentId) {
            \Illuminate\Support\Facades\Storage::disk(\App\Support\PrivateFile::disk())
                ->deleteDirectory(\App\Http\Controllers\Teacher\SubmissionController::zipFolder($assignmentId));
        }
    }

    /**
     * Student-side memberships. Named `enrollments` for backwards compat —
     * the underlying `enrollments` table now also holds teacher rows
     * (`role_on_course='teacher'`), so this relationship scopes to students.
     * For teacher memberships use taughtCourses(); for a generic "any
     * membership regardless of role" use courseMemberships().
     */
    public function enrollments(): HasMany
    {
        return $this->hasMany(Enrollment::class)->where('role_on_course', Enrollment::ROLE_STUDENT);
    }

    /**
     * All course memberships regardless of role — student rows AND teacher
     * rows. Use when you want to answer "is this user linked to any course?"
     * (e.g. the /users enrollment filter, where 'unenrolled' should mean
     * "not linked to any course as either student or teacher").
     */
    public function courseMemberships(): HasMany
    {
        return $this->hasMany(Enrollment::class);
    }

    public function enrolledCourses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'enrollments')
            ->wherePivot('role_on_course', Enrollment::ROLE_STUDENT)
            ->withPivot(['is_active', 'enrolled_at', 'expires_at', 'last_accessed_at', 'role_on_course'])
            ->withTimestamps();
    }

    public function taughtCourses(): BelongsToMany
    {
        return $this->belongsToMany(Course::class, 'enrollments')
            ->wherePivot('role_on_course', Enrollment::ROLE_TEACHER)
            ->withPivot(['is_active', 'enrolled_at', 'expires_at', 'last_accessed_at', 'role_on_course'])
            ->withTimestamps();
    }

    public function uploadedMaterials(): HasMany
    {
        return $this->hasMany(Material::class, 'uploaded_by_user_id');
    }

    /**
     * Notifications query filtered by the announcement visibility window
     * stored in `data->starts_at` and `data->ends_at` (nullable both sides).
     */
    public function visibleAnnouncements()
    {
        $now = now();

        // A deactivated announcement is hidden from everyone, the admin's
        // own home page included. The admin list is the one place it still
        // appears, with its status and an Activate button. The image route
        // delegates here too, so the picture goes with the listing.
        $q = \App\Models\Announcement::query()
            ->where('is_active', true)
            ->where(function ($q) use ($now) {
                $q->whereNull('starts_at')->orWhere('starts_at', '<=', $now);
            })
            ->where(function ($q) use ($now) {
                $q->whereNull('ends_at')->orWhere('ends_at', '>=', $now);
            });

        // Admin sees every announcement (matches the current send-a-copy-
        // to-admins behavior). Ordered by admin-controlled drag position.
        if ($this->hasRole('admin')) {
            return $q->orderBy('sort_order')->orderBy('id');
        }

        // Reuse the cached membership set — same data teaches()/isEnrolledIn()
        // hit, so this call is free after the first authenticated request.
        $membership = $this->courseMembershipIds();
        $enrolledIds = array_keys($membership['enrolled']);
        $taughtIds = $membership['taught'];
        $relatedIds = array_values(array_unique(array_merge($enrolledIds, $taughtIds)));
        $userRoles = $this->getRoleNames()->all();

        return $q->where(function ($sub) use ($relatedIds, $userRoles) {
            // audience='all', no course scope → everyone sees
            $sub->where(function ($qq) {
                $qq->where('audience', 'all')->whereNull('course_id');
            });

            // audience='all', course-scoped → user is enrolled in OR teaches that course
            if (! empty($relatedIds)) {
                $sub->orWhere(function ($qq) use ($relatedIds) {
                    $qq->where('audience', 'all')->whereIn('course_id', $relatedIds);
                });
            }

            // audience=<role>, no course scope → user has that role
            if (! empty($userRoles)) {
                $sub->orWhere(function ($qq) use ($userRoles) {
                    $qq->whereIn('audience', $userRoles)->whereNull('course_id');
                });
            }

            // audience=<role>, course-scoped → user has that role AND related to that course
            if (! empty($userRoles) && ! empty($relatedIds)) {
                $sub->orWhere(function ($qq) use ($userRoles, $relatedIds) {
                    $qq->whereIn('audience', $userRoles)->whereIn('course_id', $relatedIds);
                });
            }
        })->orderBy('sort_order')->orderBy('id');
    }

    public function teaches(Course $course): bool
    {
        return in_array($course->id, $this->courseMembershipIds()['taught'], true);
    }

    public function isEnrolledIn(Course $course, bool $activeOnly = true): bool
    {
        // Fast path: cached active memberships.
        if ($activeOnly) {
            $enrolled = $this->courseMembershipIds()['enrolled'];
            if (! array_key_exists($course->id, $enrolled)) {
                return false;
            }
            $expiresAt = $enrolled[$course->id];
            return $expiresAt === null || \Carbon\Carbon::parse($expiresAt)->isFuture();
        }

        // Rare path — inactive rows aren't in the cache, fall back to DB.
        return $this->enrollments()->where('course_id', $course->id)->exists();
    }

    /**
     * Cached lookup of this user's course memberships. Returns:
     *
     *   [
     *     'taught'   => [1, 5, 8],                  // course IDs, role=teacher, active
     *     'enrolled' => [3 => null, 7 => '2027-01-01'],
     *                                               // course_id => expires_at ISO string
     *                                               // (or null for no expiry), role=student, active
     *   ]
     *
     * Consumed by teaches(), isEnrolledIn(), and visibleAnnouncements() —
     * turns 3-5 per-request queries into one on cache miss, zero on hit.
     * Busted by EnrollmentObserver whenever a membership changes.
     */
    public function courseMembershipIds(): array
    {
        return \Illuminate\Support\Facades\Cache::remember(
            \App\Support\Cache\CacheKeys::userCourseMemberships($this->id),
            \App\Support\Cache\CacheKeys::TTL_COURSE_MEMBERSHIPS,
            function () {
                $rows = \App\Models\Enrollment::query()
                    ->where('user_id', $this->id)
                    ->where('is_active', true)
                    ->get(['course_id', 'role_on_course', 'expires_at']);

                $taught = [];
                $enrolled = [];
                foreach ($rows as $r) {
                    if ($r->role_on_course === \App\Models\Enrollment::ROLE_TEACHER) {
                        $taught[] = $r->course_id;
                    } elseif ($r->role_on_course === \App\Models\Enrollment::ROLE_STUDENT) {
                        $enrolled[$r->course_id] = $r->expires_at?->toIso8601String();
                    }
                }

                return ['taught' => $taught, 'enrolled' => $enrolled];
            }
        );
    }
}
