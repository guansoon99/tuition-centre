<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Drop `deleted_at` from the tables that used to soft delete.
 *
 * Every delete is now permanent (with its files), and anything that should
 * only disappear for a while has an on/off switch instead (is_active,
 * is_published). The columns no longer did anything.
 *
 * If a table still holds rows hidden the old way, this stops and says how
 * many rather than deleting them: a database row going here would leave its
 * files in storage with nothing pointing at them. Remove them through the
 * app first. (Production had none when this was written.)
 *
 * Rolling back adds the columns back, empty.
 */
return new class extends Migration
{
    private const TABLES = ['users', 'courses', 'sections', 'materials', 'enrollments'];

    public function up(): void
    {
        $hidden = [];
        foreach (self::TABLES as $table) {
            $count = DB::table($table)->whereNotNull('deleted_at')->count();
            if ($count > 0) {
                $hidden[] = "{$table}: {$count}";
            }
        }

        if ($hidden !== []) {
            throw new RuntimeException(
                'Rows hidden by the old soft delete still exist ('.implode(', ', $hidden).'). '
                .'Delete them for good first; this migration will not drop them without their files.'
            );
        }

        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropSoftDeletes();
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->softDeletes();
            });
        }
    }
};
