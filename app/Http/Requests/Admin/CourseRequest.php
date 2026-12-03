<?php

namespace App\Http\Requests\Admin;

use App\Models\Course;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class CourseRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Store (POST /courses) takes courses.create; update (PATCH
        // /courses/{slug}) takes courses.manage_details. Admins pass both
        // through Gate::before.
        $user = $this->user();
        if (! $user) {
            return false;
        }

        return $user->can($this->isMethod('POST') ? 'courses.create' : 'courses.manage_details');
    }

    public function rules(): array
    {
        $courseId = $this->route('course')?->id;

        return [
            'code' => ['required', 'string', 'max:32', Rule::unique('courses', 'code')->ignore($courseId),
                // The address is made from the code, so two codes that differ
                // only in spaces or punctuation ("BIO 1", "BIO-1") would share
                // one and the save would fail on the database instead.
                function (string $attribute, mixed $value, \Closure $fail) use ($courseId) {
                    $slug = Str::slug((string) $value);
                    if ($slug === '') {
                        $fail('The course code needs at least one letter or number.');

                        return;
                    }
                    $taken = Course::withTrashed()
                        ->where('slug', $slug)
                        ->when($courseId, fn ($q) => $q->whereKeyNot($courseId))
                        ->exists();
                    if ($taken) {
                        $fail("Another course already uses the web address \"{$slug}\". Choose a different code.");
                    }
                },
            ],
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            // Only jpeg/jpg/png/webp — no gif, bmp, svg. PublicFile
            // re-encodes to WebP on save regardless.
            'banner_image' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:5120'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }
}
