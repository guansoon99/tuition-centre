<?php

namespace App\Services;

use App\Models\Course;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use Throwable;

class StudentImporter
{
    /** The columns of an import file, in the order the sample file has them. */
    public const ROW_COLUMNS = ['name', 'phone', 'email', 'ic_number', 'candidate_number', 'course_code', 'expires_at'];

    public function __construct(
        private readonly UsernameGenerator $usernames,
        private readonly PasswordGenerator $passwords,
    ) {}

    public function preview(UploadedFile $file): array
    {
        return $this->processRows($this->parseFile($file), dryRun: true);
    }

    public function import(UploadedFile $file): array
    {
        return $this->processRows($this->parseFile($file), dryRun: false);
    }

    /**
     * Returns an array of associative rows keyed by the header row (lowercased).
     */
    public function parseFile(UploadedFile $file): array
    {
        $sheets = Excel::toArray(new \stdClass, $file);

        if (empty($sheets) || empty($sheets[0])) {
            return [];
        }

        $rows = $sheets[0];
        $header = array_map(
            fn ($v) => strtolower(trim((string) $v)),
            array_shift($rows)
        );

        $records = [];
        foreach ($rows as $row) {
            if (empty(array_filter($row, fn ($v) => $v !== null && $v !== ''))) {
                continue;
            }

            $record = [];
            foreach ($header as $i => $col) {
                $record[$col] = $row[$i] ?? null;
            }

            // Normalise expires_at so whatever Excel handed us (a plain
            // YYYY-MM-DD string, a DateTimeInterface, or a numeric date
            // serial) becomes a YYYY-MM-DD string that Carbon can parse.
            $record['expires_at'] = $this->normaliseDate($record['expires_at'] ?? null);

            $records[] = $record;
        }

        return $records;
    }

    /**
     * Turn whatever the spreadsheet handed us into a YYYY-MM-DD string.
     * Accepts: DateTimeInterface, Excel serial numbers, and a wide range
     * of hand-typed formats (2027-01-31, 31/01/2027, 31-1-2027, etc).
     * Unknown/garbage input is returned as-is so processRows() can flag
     * it as an "Invalid expires_at" error instead of silently accepting.
     */
    private function normaliseDate(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d');
        }

        if (is_numeric($value) && (float) $value > 0) {
            try {
                return ExcelDate::excelToDateTimeObject((float) $value)->format('Y-m-d');
            } catch (Throwable) {
                // Fall through to string parsing below.
            }
        }

        $str = trim((string) $value);
        if ($str === '') {
            return null;
        }

        // Try each format explicitly. We prefer ISO / D-M-Y since the app
        // is Malaysia-based (dd/mm/yyyy is the local convention). The
        // strict format→re-format→compare check rejects overflow like
        // 32/01/2027 that PHP would otherwise silently roll over.
        $formats = [
            'Y-m-d', 'Y/m/d', 'Y.m.d',
            'd-m-Y', 'd/m/Y', 'd.m.Y',
            'd-m-y', 'd/m/y', 'd.m.y',
            'Y-n-j', 'Y/n/j',
            'j-n-Y', 'j/n/Y',
        ];

        foreach ($formats as $fmt) {
            $d = Carbon::createFromFormat($fmt, $str);
            if ($d !== false && $d->format($fmt) === $str) {
                return $d->format('Y-m-d');
            }
        }

        // Last resort — Carbon's fuzzy parse handles named-month input
        // like "Jan 31, 2027" or "31 January 2027".
        try {
            return Carbon::parse($str)->format('Y-m-d');
        } catch (Throwable) {
            return $str;
        }
    }

    /**
     * Process parsed rows. Returns ['ok' => [...], 'skipped' => [...], 'errors' => [...]].
     * Each 'ok' row in import mode includes username + plain_password for the credentials export.
     */
    /**
     * @param  callable|null  $onProgress  called with (rows done, rows total) before
     *                                     each row and once at the end; the
     *                                     background job feeds the progress bar from it
     */
    public function processRows(array $records, bool $dryRun, bool $allowDuplicates = false, ?callable $onProgress = null): array
    {
        if ($dryRun) {
            return $this->walkRows($records, true, $allowDuplicates, $onProgress);
        }

        // All rows or none. A run that dies partway (the 2026-09-11 timeouts)
        // used to leave every row it had reached, and re-running the file
        // then created those people again under fresh usernames. Row-level
        // problems are still collected, not thrown, so a bad row costs one
        // row; only a failure of the run itself rolls everything back.
        return DB::transaction(fn () => $this->walkRows($records, false, $allowDuplicates, $onProgress));
    }

    private function walkRows(array $records, bool $dryRun, bool $allowDuplicates, ?callable $onProgress = null): array
    {
        $results = ['ok' => [], 'skipped' => [], 'errors' => []];
        $coursesByCode = [];
        $total = count($records);

        // Pre-load existing names (case-insensitive) so we can flag duplicates
        // without hitting the DB once per row.
        $existingNames = User::pluck('name')
            ->map(fn ($n) => mb_strtolower(trim((string) $n)))
            ->filter()
            ->flip();
        $seenInBatch = [];

        // Emails, unlike names, are a hard database constraint — and it is a
        // UNIQUE index, which sees soft-deleted rows. withTrashed() is what
        // keeps a trashed student's address from getting past this check and
        // blowing up the INSERT instead of being reported as a bad row.
        $existingEmails = User::withTrashed()
            ->whereNotNull('email')
            ->pluck('email')
            ->map(fn ($e) => mb_strtolower(trim((string) $e)))
            ->filter()
            ->flip();
        $seenEmails = [];

        // IC numbers, the same way: a UNIQUE index, so withTrashed(). Unlike
        // a shared name, a shared IC is the same person for certain, so it
        // is an error even when the admin picked "Create Everyone" — that
        // button is for two different people with one name.
        $existingIcs = User::withTrashed()
            ->whereNotNull('ic_number')
            ->pluck('ic_number')
            ->flip();
        $seenIcs = [];

        foreach ($records as $idx => $row) {
            if ($onProgress !== null) {
                $onProgress($idx, $total);
            }

            $line = $idx + 2;

            $name = trim((string) ($row['name'] ?? ''));
            $courseCode = trim((string) ($row['course_code'] ?? ''));

            if ($name === '') {
                $results['errors'][] = [
                    'line' => $line,
                    'name' => $name,
                    'reason' => 'Missing required field (name).',
                ];
                continue;
            }

            $course = null;
            if ($courseCode !== '') {
                // One lookup per distinct code, not per row: a 500-row file
                // for one course used to run the same query 500 times.
                // Same query as before, so matching is unchanged.
                if (! array_key_exists($courseCode, $coursesByCode)) {
                    $coursesByCode[$courseCode] = Course::where('code', $courseCode)->first();
                }
                $course = $coursesByCode[$courseCode];
                if (! $course) {
                    $results['errors'][] = [
                        'line' => $line,
                        'name' => $name,
                        'reason' => "Course code '{$courseCode}' does not exist.",
                    ];
                    continue;
                }
            }

            try {
                $expiresAt = ! empty($row['expires_at'])
                    ? Carbon::parse($row['expires_at'])
                    : null;
            } catch (Throwable) {
                $results['errors'][] = [
                    'line' => $line,
                    'name' => $name,
                    'reason' => 'Invalid expires_at — use YYYY-MM-DD.',
                ];
                continue;
            }

            // Email is optional, so a blank cell is simply no email. When one
            // is given it has to be usable, and it has to be free — checked
            // here rather than at INSERT so a bad address costs one row
            // instead of throwing mid-import.
            //
            // Note this runs before the dry-run branch: the preview is where
            // an admin should find out, not after the import has run.
            $email = trim((string) ($row['email'] ?? ''));
            $email = $email !== '' ? $email : null;

            if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $results['errors'][] = [
                    'line' => $line,
                    'name' => $name,
                    'reason' => "Invalid email '{$email}'.",
                ];
                continue;
            }

            $emailKey = $email !== null ? mb_strtolower($email) : null;

            if ($emailKey !== null && isset($existingEmails[$emailKey])) {
                $results['errors'][] = [
                    'line' => $line,
                    'name' => $name,
                    // Deliberately vague about *who* holds it: the match may
                    // be a soft-deleted account the admin cannot see.
                    'reason' => "Email '{$email}' is already in use.",
                ];
                continue;
            }

            if ($emailKey !== null && isset($seenEmails[$emailKey])) {
                $results['errors'][] = [
                    'line' => $line,
                    'name' => $name,
                    'reason' => "Duplicate email in this file (first seen at line {$seenEmails[$emailKey]}).",
                ];
                continue;
            }

            $icNumber = User::normalizeIc((string) ($row['ic_number'] ?? ''));

            if ($icNumber !== null && isset($existingIcs[$icNumber])) {
                $results['errors'][] = [
                    'line' => $line,
                    'name' => $name,
                    // Vague about who, as for email.
                    'reason' => "IC number '{$icNumber}' already belongs to an account.",
                ];
                continue;
            }

            if ($icNumber !== null && isset($seenIcs[$icNumber])) {
                $results['errors'][] = [
                    'line' => $line,
                    'name' => $name,
                    'reason' => "Duplicate IC number in this file (first seen at line {$seenIcs[$icNumber]}).",
                ];
                continue;
            }

            // Detect duplicate names — either against existing users or
            // against earlier rows in the same file. When $allowDuplicates
            // is true (admin picked "Create everyone anyway"), we still
            // track duplicates but let them through.
            $nameKey = mb_strtolower($name);
            $isDbDuplicate = isset($existingNames[$nameKey]);
            $isBatchDuplicate = isset($seenInBatch[$nameKey]);

            if ($isDbDuplicate && ! $allowDuplicates) {
                $results['skipped'][] = [
                    'line' => $line,
                    'name' => $name,
                    'course' => $course?->code,
                    'reason' => "A user named '{$name}' already exists.",
                ];
                continue;
            }
            if ($isBatchDuplicate && ! $allowDuplicates) {
                $results['skipped'][] = [
                    'line' => $line,
                    'name' => $name,
                    'course' => $course?->code,
                    'reason' => "Duplicate name in this file (first seen at line {$seenInBatch[$nameKey]}).",
                ];
                continue;
            }
            $seenInBatch[$nameKey] = $line;

            // Claimed only once the row is going ahead, so a row dropped for a
            // duplicate name does not reserve its address against later rows.
            // Recorded in dry runs too — otherwise the preview would pass a
            // file that the real import then rejects halfway through.
            if ($emailKey !== null) {
                $seenEmails[$emailKey] = $line;
            }
            if ($icNumber !== null) {
                $seenIcs[$icNumber] = $line;
            }

            if ($dryRun) {
                $results['ok'][] = [
                    'line' => $line,
                    'name' => $name,
                    'course' => $course?->code,
                ];
                continue;
            }

            $username = $this->usernames->generateForStudent();
            $password = $this->passwords->generate();

            $phone = trim((string) ($row['phone'] ?? ''));
            $candidateNumber = trim((string) ($row['candidate_number'] ?? ''));

            $user = User::create([
                'username' => $username,
                'name' => $name,
                'email' => $email,
                'phone' => $phone !== '' ? $phone : null,
                'ic_number' => $icNumber,
                'candidate_number' => $candidateNumber !== '' ? $candidateNumber : null,
                'password' => $password,
                'plain_password' => $password, // students only — this is the student import path.
                'is_active' => true,
            ]);
            $user->assignRole('student');

            if ($course) {
                $user->enrolledCourses()->attach($course->id, [
                    'enrolled_at' => now(),
                    'expires_at' => $expiresAt,
                    'is_active' => true,
                ]);
            }

            $results['ok'][] = [
                'line' => $line,
                'name' => $name,
                'username' => $username,
                'plain_password' => $password,
                'course' => $course?->code,
            ];
        }

        // Each error keeps its whole row, so the admin can download the rows
        // that failed, correct them and upload just those again.
        foreach ($results['errors'] as $i => $error) {
            $results['errors'][$i]['row'] = array_intersect_key(
                $records[$error['line'] - 2],
                array_flip(self::ROW_COLUMNS),
            );
        }

        if ($onProgress !== null) {
            $onProgress($total, $total);
        }

        return $results;
    }
}
