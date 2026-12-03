<?php

namespace App\Models;

use App\Support\CourseMedia;
use App\Support\PrivateFile;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Material extends Model
{
    use HasFactory, SoftDeletes;

    public const TYPE_PDF = 'pdf';
    public const TYPE_EXTERNAL_LINK = 'external_link';
    /**
     * Called "Media" in the UI. Stored as 'text' until 2026-08-24, when the
     * label and the value were brought back into line — see the
     * rename_material_text_type_to_media migration, which rewrites existing
     * rows. Section::TYPE_TEXT and Announcement::TYPE_TEXT are different
     * things and still hold 'text'.
     */
    public const TYPE_MEDIA = 'media';

    /**
     * How far "Move right" can indent a resource: one level. Indented or not,
     * so the menu offers exactly one of Move right / Move left.
     */
    public const MAX_INDENT = 1;
    /**
     * Media in every respect but the icon and the label.
     *
     * Same rich-text body, same inline rendering, same validation — it exists
     * so a teacher can mark a block as an announcement and have it read that
     * way in the list. Anything that treats TYPE_MEDIA as "a body to render"
     * must handle this alongside it.
     *
     * Unrelated to the Announcement model, which is the site-wide notice
     * system with its own table, audience and schedule.
     */
    public const TYPE_ANNOUNCEMENT = 'announcement';
    public const TYPE_PAGE = 'page';
    public const TYPE_COUNTDOWN = 'countdown';
    public const TYPE_ASSIGNMENT = 'assignment';

    /**
     * The colour a countdown card can be painted, keyed by what is stored in
     * materials.countdown_theme.
     *
     * The class strings are written out in full and never assembled from
     * parts. Tailwind builds its stylesheet by scanning source files for
     * literal class names — this file is in the content globs — so
     * "from-{$colour}-500" would find nothing and the gradient would compile
     * to no CSS whatsoever, with no error anywhere to say so.
     *
     * Keys are stable: they are in the database. Labels and colours can move.
     */
    public const COUNTDOWN_THEMES = [
        'indigo' => ['label' => 'Blue & purple', 'classes' => 'from-blue-500 via-indigo-500 to-purple-600'],
        'ocean' => ['label' => 'Blue', 'classes' => 'from-blue-600 via-blue-500 to-sky-400'],
        'violet' => ['label' => 'Purple', 'classes' => 'from-fuchsia-400 via-purple-500 to-violet-600'],
        'sunset' => ['label' => 'Orange', 'classes' => 'from-rose-400 via-orange-400 to-amber-400'],
        'mint' => ['label' => 'Green', 'classes' => 'from-lime-400 via-emerald-400 to-teal-400'],
        'rose' => ['label' => 'Pink', 'classes' => 'from-rose-400 via-pink-500 to-fuchsia-500'],
    ];

    public const COUNTDOWN_THEME_DEFAULT = 'indigo';

    /** The gradient classes for this material, falling back to the default. */
    public function countdownThemeClasses(): string
    {
        $key = $this->countdown_theme;

        return (self::COUNTDOWN_THEMES[$key] ?? self::COUNTDOWN_THEMES[self::COUNTDOWN_THEME_DEFAULT])['classes'];
    }

    /**
     * Submission limits. Single source of truth — the presign endpoint, the
     * register endpoint, the teacher form and the student UI all read these,
     * so a cap can never be enforced in one place and advertised in another.
     */
    public const DEFAULT_MAX_FILE_SIZE_MB = 50;

    public const MAX_FILE_SIZE_MB = 5120;   // R2's single-part PUT ceiling (5 GiB)

    public const DEFAULT_MAX_FILES = 5;

    /**
     * Accepted submission types, extension => canonical MIME.
     *
     * The extension is not decoration: for Office documents it is the only
     * thing that can tell Word from PowerPoint. See resolveSubmissionMime().
     */
    public const SUBMISSION_TYPES = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    /**
     * The same list as MIME types, for the presign whitelist and the file
     * picker's accept attribute. Written out rather than derived because a
     * class constant cannot call a function; SubmissionFileTypeTest asserts
     * the two never drift apart.
     */
    public const SUBMISSION_MIME_TYPES = [
        'application/pdf',
        'image/jpeg',
        'image/png',
        'image/webp',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    ];

    /**
     * What a content sniff may legitimately return for an Office file it
     * cannot pin down, and the extensions each may stand in for.
     *
     * Both cases are limitations of libmagic, verified against real files
     * rather than assumed:
     *
     *  - OOXML (.docx/.pptx) is a ZIP. libmagic identifies it by finding the
     *    "word/" or "ppt/" entry near the start, and gives up beyond a fixed
     *    distance — a .docx with ~5KB of anything before word/document.xml
     *    reports application/zip even when the WHOLE file is read, so no
     *    larger sniff window fixes this.
     *  - Legacy .doc/.ppt are OLE2 compound files. Both report
     *    application/CDFV2; the format carries nothing that separates Word
     *    from PowerPoint at this level.
     *
     * So the sniff proves the container, and the extension picks the label.
     * The extension is ours, not the student's: it comes from the whitelisted
     * Content-Type they declared at presign, and the key is bound to their own
     * prefix. The residual case is a student storing a renamed .zip as their
     * own submission, which is theirs to get wrong.
     */
    private const CONTAINER_MIME_TYPES = [
        'application/zip' => ['docx', 'pptx'],
        'application/CDFV2' => ['doc', 'ppt'],
        'application/x-ole-storage' => ['doc', 'ppt'],
        'application/vnd.ms-office' => ['doc', 'ppt'],
    ];

    /**
     * Decide what a submitted file really is, or null to reject it.
     *
     * $sniffed is what the bytes say, $extension what the file is called.
     * A sniff that names an accepted type is taken at its word; otherwise the
     * bytes must at least be the right kind of container for the extension.
     */
    public static function resolveSubmissionMime(?string $sniffed, string $extension): ?string
    {
        $ext = strtolower(ltrim($extension, '.'));

        if (! isset(self::SUBMISSION_TYPES[$ext])) {
            return null;
        }

        if ($sniffed !== null && in_array($sniffed, self::SUBMISSION_MIME_TYPES, true)) {
            return $sniffed;
        }

        $standsInFor = self::CONTAINER_MIME_TYPES[$sniffed] ?? null;

        return ($standsInFor !== null && in_array($ext, $standsInFor, true))
            ? self::SUBMISSION_TYPES[$ext]
            : null;
    }

    /** MIME types the sniff may return for something we will accept. */
    public static function sniffableSubmissionMimeTypes(): array
    {
        return array_values(array_unique(array_merge(
            self::SUBMISSION_MIME_TYPES,
            array_keys(self::CONTAINER_MIME_TYPES),
        )));
    }

    protected $fillable = [
        'section_id',
        'title',
        'type',
        'file_path',
        'external_url',
        'body',
        'target_date',
        'due_date',
        'max_file_size_mb',
        'max_files',
        'file_size_bytes',
        'sort_order',
        'is_published',
        'published_at',
        'uploaded_by_user_id',
        'countdown_theme',
        'indent',
    ];

    /**
     * The body as pages show it.
     *
     * Bodies saved before uploads used plain paths can hold the server's IP
     * or the bare domain; they read back as paths (CourseMedia::relativeUrls).
     *
     * Images load only when they come into view. A course page holds every
     * week, most of them folded away, and without this every image in every
     * past week was fetched on each visit. The editor drops the attribute
     * again, so it never ends up saved.
     */
    protected function body(): Attribute
    {
        return Attribute::get(fn (?string $value) => CourseMedia::lazyImages(CourseMedia::relativeUrls($value)));
    }

    protected $casts = [
        'is_published' => 'boolean',
        'published_at' => 'datetime',
        'indent' => 'integer',
        'target_date' => 'datetime',
        'due_date' => 'datetime',
        'file_size_bytes' => 'integer',
        'max_file_size_mb' => 'integer',
        'max_files' => 'integer',
    ];

    public function section(): BelongsTo
    {
        return $this->belongsTo(Section::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function submissions(): HasMany
    {
        return $this->hasMany(Submission::class);
    }

    /**
     * Delete this material for good, with every file that belongs to it:
     * its PDF, the images and video in its body that no other lesson uses,
     * and, for an assignment, the work students submitted and the feedback
     * returned on it. The submission rows go with the material through the
     * foreign keys.
     *
     * Materials used to be soft-deleted, which hid them but kept everything,
     * including student work nobody could reach any more. The SoftDeletes
     * trait stays only so rows hidden that way can still be found and
     * removed with this.
     *
     * Rows first, then files: if the delete fails nothing is lost, and the
     * paths are collected before the rows that list them disappear.
     */
    public function deleteForGood(): void
    {
        $courseId = Section::withTrashed()->whereKey($this->section_id)->value('course_id');
        $embedded = CourseMedia::filenamesIn($this->getRawOriginal('body'));

        $submissionIds = Submission::where('material_id', $this->id)->select('id');
        $paths = array_merge(
            array_filter([$this->file_path]),
            SubmissionFile::whereIn('submission_id', $submissionIds)->pluck('file_path')->all(),
            FeedbackFile::whereIn('submission_id', $submissionIds)->pluck('file_path')->all(),
        );

        $this->forceDelete();

        foreach ($paths as $path) {
            PrivateFile::forget($path);
        }
        \Illuminate\Support\Facades\Storage::disk(PrivateFile::disk())
            ->deleteDirectory(\App\Http\Controllers\Teacher\SubmissionController::zipFolder($this->id));

        if ($courseId) {
            CourseMedia::purgeUnreferenced($courseId, $embedded, $this->id);
        }
    }

    public function isAssignment(): bool
    {
        return $this->type === self::TYPE_ASSIGNMENT;
    }

    public function isPastDue(): bool
    {
        return $this->due_date !== null && $this->due_date->isPast();
    }

    /** Per-file submission cap in bytes, falling back to the default. */
    public function maxFileSizeBytes(): int
    {
        return ($this->max_file_size_mb ?: self::DEFAULT_MAX_FILE_SIZE_MB) * 1024 * 1024;
    }

    /** How many files a student may attach to this assignment in total. */
    public function maxFiles(): int
    {
        return $this->max_files ?: self::DEFAULT_MAX_FILES;
    }
}
