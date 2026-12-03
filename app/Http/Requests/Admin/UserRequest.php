<?php

namespace App\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class UserRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->hasRole('admin') ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('ic_number')) {
            $this->merge(['ic_number' => \App\Models\User::normalizeIc($this->input('ic_number'))]);
        }
    }

    public function messages(): array
    {
        return [
            'ic_number.unique' => 'Another account already has this IC number.',
        ];
    }

    public function rules(): array
    {
        $userId = $this->route('user')?->id;
        $isCreate = $this->isMethod('POST') && ! $userId;

        return [
            'username' => ['required', 'string', 'max:64',
                Rule::unique('users', 'username')->ignore($userId)],
            'name' => ['required', 'string', 'max:120'],
            // Optional, and `users.email` is nullable but UNIQUE — so a blank
            // box has to arrive as NULL, never ''. Many rows may hold NULL;
            // two holding '' collide, and it would be the *second* blank save
            // that dies on the constraint. Nothing here does that conversion:
            // the global TrimStrings + ConvertEmptyStringsToNull middleware
            // (app/Http/Kernel.php) already turns '' and '   ' into null
            // before validation runs. Removing either from the stack breaks
            // this field — UserEmailFieldTest is what would catch it.
            //
            // The unique rule sees soft-deleted rows, matching the database
            // constraint: a trashed user keeps their email, so it stays taken
            // until the account is restored or purged.
            'email' => ['nullable', 'email', 'max:255',
                Rule::unique('users', 'email')->ignore($userId)],
            'phone' => ['nullable', 'string', 'max:32'],
            // Compared without spaces or dashes (prepareForValidation), the
            // way it is stored. Soft-deleted staff count, as for email.
            'ic_number' => ['nullable', 'string', 'max:32',
                Rule::unique('users', 'ic_number')->ignore($userId)],
            'candidate_number' => ['nullable', 'string', 'max:32'],
            'role' => ['required', Rule::exists('roles', 'name')],
            'is_active' => ['nullable', 'boolean'],
            // Six, the length of a generated student password ("abd123") and
            // the same floor as the self-service change in
            // UpdatePasswordRequest. Without one an admin could set a
            // one-character password, and a student who never changes it
            // keeps it for good.
            'password' => $isCreate
                ? ['required', 'confirmed', 'string', Password::min(6)]
                : ['nullable', 'confirmed', 'string', Password::min(6)],
        ];
    }
}
