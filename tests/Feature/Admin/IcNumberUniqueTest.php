<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\StudentImporter;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/** One account per IC number, however it is typed. */
class IcNumberUniqueTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['admin', 'teacher', 'student'] as $r) {
            Role::firstOrCreate(['name' => $r, 'guard_name' => 'web']);
        }
        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'username' => 'new_person', 'name' => 'New Person', 'role' => 'student',
            'password' => 'longpassword', 'password_confirmation' => 'longpassword',
        ], $overrides);
    }

    private function import(array $rows, bool $createEveryone = false): array
    {
        return app(StudentImporter::class)->processRows($rows, dryRun: false, allowDuplicates: $createEveryone);
    }

    public function test_it_is_stored_without_spaces_or_dashes(): void
    {
        $this->actingAs($this->admin)
            ->post('/users', $this->payload(['ic_number' => ' 010203-14-5678 ']))
            ->assertRedirect('/users');

        $this->assertSame('010203145678', User::where('username', 'new_person')->value('ic_number'));
        $this->assertNull(User::factory()->create(['ic_number' => ' '])->ic_number);
    }

    public function test_the_same_ic_typed_differently_is_refused_on_the_form(): void
    {
        User::factory()->create(['ic_number' => '010203145678']);

        $this->actingAs($this->admin)
            ->post('/users', $this->payload(['ic_number' => '010203-14-5678']))
            ->assertSessionHasErrors(['ic_number' => 'Another account already has this IC number.']);
    }

    public function test_saving_an_account_with_its_own_ic_is_fine(): void
    {
        $user = User::factory()->create(['username' => 'keeper', 'ic_number' => '010203145678']);
        $user->assignRole('student');

        $this->actingAs($this->admin)
            ->patch("/users/{$user->id}", $this->payload([
                'username' => 'keeper', 'ic_number' => '010203-14-5678',
                'password' => '', 'password_confirmation' => '',
            ]))
            ->assertSessionHasNoErrors();
    }

    public function test_the_database_refuses_a_second_copy_too(): void
    {
        User::factory()->create(['ic_number' => '010203145678']);

        $this->expectException(UniqueConstraintViolationException::class);
        User::factory()->create(['ic_number' => '010203-14-5678']);
    }

    public function test_import_rejects_an_ic_that_already_has_an_account_even_with_create_everyone(): void
    {
        User::factory()->create(['ic_number' => '010203145678']);

        $result = $this->import([
            ['name' => 'Same Person Again', 'ic_number' => '010203-14-5678'],
            ['name' => 'Someone New', 'ic_number' => '990101-01-1234'],
        ], createEveryone: true);

        $this->assertCount(1, $result['ok']);
        $this->assertStringContainsString('already belongs to an account', $result['errors'][0]['reason']);
        $this->assertSame('990101011234', User::where('name', 'Someone New')->value('ic_number'));
    }

    public function test_import_rejects_the_same_ic_twice_in_one_file(): void
    {
        $result = $this->import([
            ['name' => 'First Row', 'ic_number' => '010203145678'],
            ['name' => 'Second Row', 'ic_number' => '010203 14 5678'],
        ]);

        $this->assertCount(1, $result['ok']);
        $this->assertStringContainsString('Duplicate IC number in this file (first seen at line 2)', $result['errors'][0]['reason']);
    }

    /** Create Everyone still does its job: same name, different person. */
    public function test_two_people_with_one_name_and_different_ics_both_go_in(): void
    {
        $result = $this->import([
            ['name' => 'Tan Wei Ming', 'ic_number' => '010203145678'],
            ['name' => 'Tan Wei Ming', 'ic_number' => '020304145678'],
        ], createEveryone: true);

        $this->assertCount(2, $result['ok']);
    }

    /** A deleted student is gone for good, so their IC can come back. */
    public function test_a_deleted_students_ic_is_free_again(): void
    {
        $gone = User::factory()->create(['ic_number' => '010203145678']);
        $gone->assignRole('student');
        $gone->deleteForGood();

        $result = $this->import([['name' => 'Returning', 'ic_number' => '010203145678']]);

        $this->assertCount(1, $result['ok']);
    }
}
