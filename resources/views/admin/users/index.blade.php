@extends('layouts.app')

@section('title', 'Users')

@section('content')
    @php
        $canDeleteAll = auth()->user()->can('users.delete');
        $canBulkDelete = $canDeleteAll || auth()->user()->can('users.delete_student');
    @endphp
    <div class="space-y-6"
         x-data="{
             selected: [],
             toggleAll(checked) {
                 this.selected = checked ? Array.from(document.querySelectorAll('input.user-checkbox')).map(el => el.value) : [];
             },
             deleteSelected() {
                 if (! this.selected.length) return;
                 const msg = `Delete ${this.selected.length} user(s)?\n\n`
                     + `Your own account and any admin accounts in the selection will be skipped automatically. `
                     + `Students are deleted permanently, together with their enrollments, submissions, grades and uploaded files. This cannot be undone.\n\n`
                     + `Teachers and staff are deleted permanently too. The materials, grades and feedback they left stay, without their name.`;
                 if (! confirm(msg)) return;
                 this.$refs.bulkDeleteForm.submit();
             },
         }">
        <div class="flex items-center justify-between gap-4">
            <h1 class="text-xl font-semibold text-slate-900">Users</h1>
            <div class="flex flex-wrap justify-end gap-2">
                @if ($canBulkDelete)
                    <button type="button" @click="deleteSelected()"
                            :disabled="selected.length === 0"
                            class="rounded-md bg-red-600 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-red-700 disabled:cursor-not-allowed disabled:bg-red-300 disabled:hover:bg-red-300">
                        Delete
                    </button>
                @endif
                @can('users.export')
                    <a href="{{ route('users.export', request()->only(['q', 'role', 'active', 'course'])) }}"
                       class="rounded-md bg-emerald-600 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-emerald-700">
                        Export Excel
                    </a>
                @endcan
                @can('users.create')
                    <a href="{{ route('users.create') }}"
                       class="rounded-md bg-slate-900 px-4 py-2 text-sm font-medium text-white shadow-sm hover:bg-slate-800">
                        + New User
                    </a>
                @endcan
            </div>
        </div>

        {{-- Hidden form the bulk-delete button submits (Alpine serializes selected as ids[]). --}}
        @if ($canBulkDelete)
            <form method="POST" action="{{ route('users.bulk-destroy') }}" x-ref="bulkDeleteForm" class="hidden">
                @csrf
                <template x-for="id in selected" :key="id">
                    <input type="hidden" name="ids[]" :value="id">
                </template>
            </form>
        @endif

        <form method="GET" action="{{ route('users.index') }}"
              x-data
              x-init="
                  if (sessionStorage.getItem('users-q-focus') === '1') {
                      sessionStorage.removeItem('users-q-focus');
                      const input = $el.querySelector('input[name=q]');
                      if (input) {
                          input.focus();
                          input.setSelectionRange(input.value.length, input.value.length);
                      }
                  }
              "
              class="flex flex-wrap gap-3 rounded-md border border-slate-200 bg-white p-3">
            <input type="text" name="q" placeholder="Search username or name"
                   value="{{ $filters['q'] ?? '' }}"
                   @input.debounce.500ms="sessionStorage.setItem('users-q-focus', '1'); $el.form.submit()"
                   class="min-w-0 flex-1 basis-40 rounded-md border border-slate-300 px-3 py-1.5 text-sm" />

            <select name="role" onchange="this.form.submit()"
                    class="max-w-full rounded-md border border-slate-300 px-3 py-1.5 text-sm">
                <option value="">All Roles</option>
                @foreach ($roleOptions as $r)
                    <option value="{{ $r }}" @selected(($filters['role'] ?? '') === $r)>{{ ucfirst($r) }}</option>
                @endforeach
            </select>

            <select name="course" onchange="this.form.submit()"
                    class="max-w-full rounded-md border border-slate-300 px-3 py-1.5 text-sm">
                <option value="">All Courses</option>
                @foreach ($courseOptions as $c)
                    <option value="{{ $c->id }}" @selected((string) ($filters['course'] ?? '') === (string) $c->id)>{{ $c->code }} — {{ $c->name }}</option>
                @endforeach
            </select>

            <select name="enrollment" onchange="this.form.submit()"
                    class="max-w-full rounded-md border border-slate-300 px-3 py-1.5 text-sm">
                <option value="">All Enrollment</option>
                <option value="enrolled" @selected(($filters['enrollment'] ?? '') === 'enrolled')>Enrolled</option>
                <option value="unenrolled" @selected(($filters['enrollment'] ?? '') === 'unenrolled')>Unenrolled</option>
            </select>

            <select name="active" onchange="this.form.submit()"
                    class="max-w-full rounded-md border border-slate-300 px-3 py-1.5 text-sm">
                <option value="">All Status</option>
                <option value="1" @selected(($filters['active'] ?? '') === '1')>Active</option>
                <option value="0" @selected(($filters['active'] ?? '') === '0')>Inactive</option>
            </select>

            <a href="{{ route('users.index') }}" class="rounded-md bg-red-500 px-3 py-1.5 text-sm text-white hover:bg-red-600">Clear</a>
        </form>

        <div class="overflow-x-auto rounded-lg border border-slate-200 bg-white">
            <table class="w-full min-w-[700px] text-sm [&_td]:whitespace-nowrap [&_th]:whitespace-nowrap">
                <thead class="bg-slate-50 text-left text-xs uppercase text-slate-800">
                    <tr>
                        @if ($canBulkDelete)
                            <th class="w-8 px-4 py-3">
                                {{-- Select-all: only ticks visible page — pagination boundaries left alone on purpose. --}}
                                <input type="checkbox" @change="toggleAll($event.target.checked)"
                                       class="rounded border-slate-300 text-slate-900 focus:ring-slate-500" />
                            </th>
                        @endif
                        <th class="px-4 py-3">Name</th>
                        <th class="px-4 py-3">Role</th>
                        <th class="px-4 py-3">Active</th>
                        <th class="px-4 py-3">Username</th>
                        <th class="px-4 py-3">Password</th>
                        <th class="px-4 py-3">Login count</th>
                        <th class="px-4 py-3">Last login</th>
                        <th class="px-4 py-3">Created</th>
                        <th class="px-4 py-3"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($users as $u)
                        <tr>
                            @if ($canBulkDelete)
                                <td class="px-4 py-3">
                                    {{-- Delete Student alone: a box on student rows only, so
                                         select-all cannot pick up staff. --}}
                                    @if ($canDeleteAll || $u->hasExactRoles(['student']))
                                        <input type="checkbox" x-model="selected" value="{{ $u->id }}"
                                               class="user-checkbox rounded border-slate-300 text-slate-900 focus:ring-slate-500" />
                                    @endif
                                </td>
                            @endif
                            <td class="px-4 py-3 text-slate-800">{{ $u->name }}</td>
                            <td class="px-4 py-3 text-slate-800">
                                @php $role = $u->roles->first()?->name; @endphp
                                {{ $role ? ucfirst($role) : '—' }}
                            </td>
                            <td class="px-4 py-3">
                                @if ($u->is_active)
                                    <span class="inline-flex min-w-[72px] items-center justify-center rounded-full bg-emerald-100 px-2 py-0.5 text-xs font-medium text-emerald-700">
                                        <span class="mr-1 h-1.5 w-1.5 rounded-full bg-emerald-500"></span>
                                        Active
                                    </span>
                                @else
                                    <span class="inline-flex min-w-[72px] items-center justify-center rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-700">
                                        <span class="mr-1 h-1.5 w-1.5 rounded-full bg-red-500"></span>
                                        Inactive
                                    </span>
                                @endif
                            </td>
                            <td class="px-4 py-3 font-mono text-sm text-slate-800">{{ $u->username }}</td>
                            {{-- The stored plaintext exists only for student accounts (generated
                                 logins handed out on paper, the same field the roster export
                                 shows). Staff rows stay blank whatever the column holds. --}}
                            <td class="px-4 py-3 font-mono text-sm text-slate-800">
                                @if ($role === 'student')
                                    {{ $u->plain_password ?? '—' }}
                                @endif
                            </td>
                            <td class="px-4 py-3 font-mono text-sm text-slate-800" data-login-count>{{ $u->login_count }}</td>
                            <td class="px-4 py-3 font-mono text-sm">
                                {{ $u->last_login_at?->format('Y-m-d H:i') ?? '—' }}
                            </td>
                            <td class="px-4 py-3 font-mono text-sm">
                                {{ $u->created_at->format('Y-m-d H:i') }}
                            </td>
                            <td class="px-4 py-3 text-right">
                                <div class="flex justify-end gap-2">
                                    <a href="{{ route('users.show', $u) }}"
                                       class="rounded-md bg-sky-600 px-3 py-1.5 text-xs font-medium text-white shadow-sm hover:bg-sky-700">
                                        View
                                    </a>
                                    @can('users.edit')
                                        <a href="{{ route('users.edit', $u) }}"
                                           class="rounded-md bg-emerald-600 px-3 py-1.5 text-xs font-medium text-white shadow-sm hover:bg-emerald-700">
                                            Edit
                                        </a>
                                    @endcan
                                    @can('users.deactivate')
                                        @if ($u->id !== auth()->id())
                                            @if ($u->is_active)
                                                <form method="POST" action="{{ route('users.destroy', $u) }}"
                                                      onsubmit="return confirm(@js('Deactivate '.$u->username.'? They won\'t be able to log in.'));">
                                                    @csrf @method('DELETE')
                                                    <button type="submit"
                                                            class="min-w-[96px] rounded-md bg-red-600 px-3 py-1.5 text-xs font-medium text-white shadow-sm hover:bg-red-700">
                                                        Deactivate
                                                    </button>
                                                </form>
                                            @else
                                                <form method="POST" action="{{ route('users.activate', $u) }}">
                                                    @csrf
                                                    <button type="submit"
                                                            class="min-w-[96px] rounded-md bg-amber-500 px-3 py-1.5 text-xs font-medium text-white shadow-sm hover:bg-amber-600">
                                                        Activate
                                                    </button>
                                                </form>
                                            @endif
                                        @endif
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="{{ $canBulkDelete ? 10 : 9 }}" class="px-4 py-8 text-center text-sm text-slate-400">No users match.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        <div>{{ $users->links() }}</div>
    </div>
@endsection
