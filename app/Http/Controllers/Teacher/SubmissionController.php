<?php

namespace App\Http\Controllers\Teacher;

use App\Exports\SubmissionStatusExport;
use App\Http\Controllers\Controller;
use App\Jobs\BuildSubmissionZip;
use App\Models\Course;
use App\Models\Material;
use App\Models\Submission;
use App\Support\PrivateFile;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SubmissionController extends Controller
{
    /**
     * Save (or clear) a student's grade + comment. The teacher must own the
     * course the submission belongs to. Empty grade + empty comment clears
     * the grading — useful for undoing a wrong entry.
     */
    public function grade(Request $request, Submission $submission): RedirectResponse|Response
    {
        $material = $submission->material;
        $course = $material->section->course;
        $user = $request->user();

        if (! $user->teaches($course) && ! $user->hasRole('admin')) {
            abort(403, Course::NOT_A_TEACHER_MESSAGE);
        }

        $data = $request->validate([
            'grade' => ['nullable', 'string', 'max:32'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $grade = trim($data['grade'] ?? '');
        $comment = trim($data['comment'] ?? '');
        $hasGrading = $grade !== '' || $comment !== '';

        $submission->update([
            'grade' => $grade !== '' ? $grade : null,
            'comment' => $comment !== '' ? $comment : null,
            'graded_at' => $hasGrading ? now() : null,
            'graded_by_user_id' => $hasGrading ? $user->id : null,
        ]);

        // The grading modal posts this over fetch and stays open, so it wants
        // an answer rather than a page — a redirect would be followed and pull
        // the whole roster back for nothing.
        if ($request->expectsJson()) {
            return response()->noContent();
        }

        return redirect()
            ->route('materials.view', $material)
            ->with('status', $hasGrading ? 'Grade saved.' : 'Grade cleared.');
    }

    /**
     * Body of the grading modal, fetched when it opens.
     *
     * Same reasoning as the material edit modal: a class of thirty students
     * would otherwise ship thirty copies of this form, with thirty file
     * inputs, before anyone clicked anything.
     */
    public function gradeModal(Request $request, Submission $submission): View
    {
        $material = $submission->material;
        $user = $request->user();

        if (! $user->teaches($material->section->course) && ! $user->hasRole('admin')) {
            abort(403, Course::NOT_A_TEACHER_MESSAGE);
        }

        $submission->load(['student', 'files', 'feedbackFiles']);

        return view('teacher.materials._grade-modal-body', [
            'submission' => $submission,
            'material' => $material,
        ]);
    }

    /**
     * Every submitted file for this assignment as one ZIP, a folder per
     * student (zipEntries() decides the layout).
     *
     * Built in the background (BuildSubmissionZip) and kept in storage under
     * a name taken from exactly which files go in, so:
     *   - the first click queues the build and shows a page that waits for
     *     it, then starts the download itself;
     *   - later clicks, while nobody has submitted anything new, get the
     *     same ZIP straight away;
     *   - a new or changed submission changes the name, so a stale ZIP is
     *     never handed out.
     * The download itself goes browser-to-R2; no PHP worker is held for it.
     * Kept ZIPs are removed after a day (uploads:sweep-leftovers).
     *
     * Asked with Accept: application/json (the waiting page), it only
     * answers whether the ZIP is ready.
     */
    public function downloadAll(Request $request, Material $material): Response|RedirectResponse|StreamedResponse|View|JsonResponse
    {
        $this->assertMayDownload($request, $material);

        $submissions = Submission::with(['student', 'files'])
            ->where('material_id', $material->id)
            ->get()
            ->filter(fn ($s) => $s->files->isNotEmpty())
            ->values();

        if ($submissions->isEmpty()) {
            return $request->expectsJson()
                ? response()->json(['ready' => false, 'failed' => true])
                : back()->withErrors(['zip' => 'No submissions to download yet.']);
        }

        $entries = $this->zipEntries($submissions);
        $zipPath = self::zipFolder($material->id).'/'.sha1(json_encode($entries)).'.zip';
        $statusKey = BuildSubmissionZip::statusKey($zipPath);
        $disk = Storage::disk(PrivateFile::disk());

        if (! $disk->exists($zipPath) && Cache::get($statusKey) !== 'failed'
            && Cache::add($statusKey, 'building', now()->addHour())) {
            // Only the first click queues it. With the sync queue (tests,
            // local) it is built right here, and the check below finds it.
            BuildSubmissionZip::dispatch($zipPath, $entries);
        }

        $ready = $disk->exists($zipPath);
        $failed = ! $ready && Cache::get($statusKey) === 'failed';

        if ($request->expectsJson()) {
            return response()->json(['ready' => $ready, 'failed' => $failed]);
        }

        if ($ready) {
            return PrivateFile::download($zipPath, $this->downloadName($material, 'zip'), 'application/zip');
        }

        if ($failed) {
            // Let the next click try again.
            Cache::forget($statusKey);
        }

        return view('teacher.materials.zip-preparing', [
            'material' => $material,
            'failed' => $failed,
            'fileCount' => count($entries),
            'totalBytes' => array_sum(array_column($entries, 2)),
        ]);
    }

    /** Where an assignment's built ZIPs are kept. */
    public static function zipFolder(int $materialId): string
    {
        return 'submission-zips/'.$materialId;
    }

    /**
     * The ZIP layout: an [entry path, stored file path, size in bytes] triple
     * for every file that is actually in storage, one folder per student,
     * uploads with the same name inside a folder de-duplicated "foo (2).pdf"
     * as Windows and macOS do. The size comes from storage, not the row, so
     * the length announced to the browser is the length that gets sent.
     *
     * @param  \Illuminate\Support\Collection<int,\App\Models\Submission>  $submissions
     * @return list<array{0:string,1:string,2:int}>
     */
    private function zipEntries($submissions): array
    {
        $entries = [];
        $usedFolders = [];

        foreach ($submissions as $submission) {
            $base = $this->safeName($submission->student->name ?? '', 'unknown');
            // Two students with the same safe name: disambiguate with id.
            $folder = $base;
            if (in_array($folder, $usedFolders, true)) {
                $folder = $base.'_'.$submission->student->id;
            }
            $usedFolders[] = $folder;

            $usedInFolder = [];

            foreach ($submission->files as $file) {
                // Missing from storage: skipped, as before. One round trip per
                // file, which also doubles as the existence check.
                $size = PrivateFile::size($file->file_path);
                if ($size === null) {
                    continue;
                }
                // Strip path separators so a crafted upload like "../foo.pdf"
                // cannot escape its folder.
                $safeName = str_replace(['/', '\\'], '_', $file->original_name);

                $uniqueName = $safeName;
                if (in_array($uniqueName, $usedInFolder, true)) {
                    $ext = pathinfo($safeName, PATHINFO_EXTENSION);
                    $stem = pathinfo($safeName, PATHINFO_FILENAME);
                    $suffix = $ext !== '' ? '.'.$ext : '';
                    $n = 2;
                    do {
                        $uniqueName = $stem.' ('.$n.')'.$suffix;
                        $n++;
                    } while (in_array($uniqueName, $usedInFolder, true));
                }
                $usedInFolder[] = $uniqueName;

                $entries[] = [$folder.'/'.$uniqueName, $file->file_path, $size];
            }
        }

        return $entries;
    }

    /**
     * The roster as a spreadsheet: who has handed in and who has not.
     *
     * Unlike downloadAll this is useful precisely when nothing has been
     * submitted, so it never refuses on an empty assignment — an export
     * listing every student as "Not submitted" is the chasing list.
     */
    public function downloadStatus(Request $request, Material $material): BinaryFileResponse
    {
        $this->assertMayDownload($request, $material);

        return Excel::download(
            new SubmissionStatusExport($material),
            $this->downloadName($material, 'xlsx'),
        );
    }

    /** Both downloads are named after the assignment; only the extension differs. */
    private function downloadName(Material $material, string $extension): string
    {
        return $this->safeName((string) $material->title, 'assignment').'.'.$extension;
    }

    /**
     * Turn user-entered text into something safe to use as a file or folder
     * name, keeping as much of it as possible.
     *
     * Deliberately NOT Str::slug. Slug strips non-ASCII outright, which here
     * meant Chinese assignment titles produced an empty filename, and — worse
     * — every Chinese-named student landed in a ZIP folder called "unknown",
     * disambiguated only by user id. Both are the common case in this school,
     * not an edge case.
     *
     * Removed instead: path separators, so a name cannot point elsewhere;
     * control characters; and the set Windows refuses in a name, so a title
     * like "Homework: Week 1" stays saveable. Spaces, Chinese and ordinary
     * punctuation all survive — the ZIP stores UTF-8 entry names, and the
     * filename is RFC 5987-encoded into Content-Disposition.
     */
    private function safeName(string $raw, string $fallback): string
    {
        $name = basename(str_replace('\\', '/', $raw));
        $name = preg_replace('/[[:cntrl:]]/u', '', $name) ?? '';
        $name = str_replace(['"', '*', '/', ':', '<', '>', '?', '\\', '|'], '', $name);
        $name = trim($name, " .\t");

        return $name !== '' ? Str::limit($name, 150, '') : $fallback;
    }

    /**
     * Both downloads expose the whole class's work, so both are limited to
     * staff on this course. Shared rather than repeated: a check that exists
     * twice is a check that eventually only gets fixed once.
     */
    private function assertMayDownload(Request $request, Material $material): void
    {
        $user = $request->user();

        if (! $user->teaches($material->section->course) && ! $user->hasRole('admin')) {
            abort(403, Course::NOT_A_TEACHER_MESSAGE);
        }

        if ($material->type !== Material::TYPE_ASSIGNMENT) {
            abort(404);
        }
    }
}
