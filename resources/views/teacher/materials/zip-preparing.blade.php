@extends('layouts.app')

@section('title', ($material->title ?: 'Assignment').' — preparing download')

@section('content')
    {{-- Shown while BuildSubmissionZip runs. Asks the same address for a
         yes/no every two seconds, then opens it, which hands over the ZIP. --}}
    <div class="mx-auto max-w-xl space-y-4"
         x-data="{
             state: @js($failed ? 'failed' : 'building'),
             url: @js(route('submissions.download-all', $material)),
             tries: 0,
             init() { if (this.state === 'building') this.check(); },
             async check() {
                 if (++this.tries > 900) { this.state = 'failed'; return; } // half an hour
                 try {
                     const r = await fetch(this.url, { headers: { Accept: 'application/json' } });
                     const s = await r.json();
                     if (s.ready) { this.state = 'ready'; window.location = this.url; return; }
                     if (s.failed) { this.state = 'failed'; return; }
                 } catch (e) { /* a blip: keep waiting */ }
                 setTimeout(() => this.check(), 2000);
             },
         }">
        <div>
            <a href="{{ route('materials.view', $material) }}" class="text-base text-slate-900">
                &larr; Back To Submissions
            </a>
        </div>

        <div class="rounded-lg border border-slate-200 bg-white p-6 shadow-sm">
            <h1 class="text-base font-semibold text-slate-900">{{ $material->title ?: 'Assignment' }}</h1>
            <p class="mt-1 text-sm text-slate-700">
                {{ $fileCount }} {{ \Illuminate\Support\Str::plural('file', $fileCount) }},
                {{ \Illuminate\Support\Number::fileSize($totalBytes, 1) }}
            </p>

            <div class="mt-5 text-sm">
                <p x-show="state === 'building'" class="flex items-center gap-2 text-slate-900">
                    <svg class="h-4 w-4 animate-spin text-slate-700" fill="none" viewBox="0 0 24 24">
                        <circle cx="12" cy="12" r="10" stroke="currentColor" stroke-width="3" class="opacity-25"></circle>
                        <path d="M12 2a10 10 0 0 1 10 10" stroke="currentColor" stroke-width="3" stroke-linecap="round"></path>
                    </svg>
                    Putting the ZIP together. The download starts by itself when it is ready.
                </p>
                <p x-show="state === 'ready'" x-cloak class="text-slate-900">
                    Your download has started. You can go back to the submissions.
                </p>
                <div x-show="state === 'failed'" x-cloak class="space-y-3">
                    <p class="text-red-700">The ZIP could not be made. Please try again.</p>
                    <a href="{{ route('submissions.download-all', $material) }}"
                       class="inline-flex rounded-md bg-slate-900 px-3 py-1.5 text-sm font-medium text-white hover:bg-slate-800">
                        Try again
                    </a>
                </div>
            </div>
        </div>
    </div>
@endsection
