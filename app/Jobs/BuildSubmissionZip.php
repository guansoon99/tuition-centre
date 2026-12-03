<?php

namespace App\Jobs;

use App\Support\PrivateFile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipStream\CompressionMethod;
use ZipStream\ZipStream;

/**
 * Builds the "Download all submissions" ZIP in the queue worker and puts it
 * in storage, so the teacher downloads it straight from R2.
 *
 * It used to be streamed from the web request, which held one of the six
 * PHP workers for as long as the teacher's download took: a 200 MB class on
 * a slow connection kept a sixth of the site busy for minutes. Here the
 * worker that builds it is the queue's, the web request returns at once,
 * and the bytes go browser-to-R2.
 *
 * Built in a temporary file on this server, then uploaded: ZIPs are stored,
 * not compressed (the submissions are PDFs and photos already), so the
 * temporary file is the size of the class's work.
 */
class BuildSubmissionZip implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 1800;

    /**
     * @param  list<array{0:string,1:string,2:int}>  $entries  [name in zip, stored path, size]
     */
    public function __construct(
        public string $zipPath,
        public array $entries,
    ) {}

    public static function statusKey(string $zipPath): string
    {
        return 'submission-zip:'.$zipPath;
    }

    public function handle(): void
    {
        $temp = tmpfile();
        if ($temp === false) {
            throw new RuntimeException('Could not open a temporary file for the ZIP.');
        }

        try {
            $zip = new ZipStream(
                outputStream: $temp,
                sendHttpHeaders: false,
                defaultCompressionMethod: CompressionMethod::STORE,
                defaultEnableZeroHeader: true,
            );

            foreach ($this->entries as [$entryName, $storedPath]) {
                $stream = PrivateFile::readStream($storedPath);
                if ($stream === null) {
                    // Gone since the request planned it (deleted in between):
                    // left out, the same as a file missing when planning.
                    continue;
                }
                try {
                    $zip->addFileFromStream($entryName, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            }

            $zip->finish();
            rewind($temp);

            Storage::disk(PrivateFile::disk())->writeStream($this->zipPath, $temp);
        } finally {
            fclose($temp);
        }

        Cache::forget(static::statusKey($this->zipPath));
    }

    public function failed(?Throwable $e): void
    {
        Cache::put(static::statusKey($this->zipPath), 'failed', now()->addMinutes(10));
    }
}
