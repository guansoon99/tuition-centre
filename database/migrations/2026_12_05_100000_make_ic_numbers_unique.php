<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One account per IC number, so a re-import cannot create the same student
 * twice. Existing values are first put in the stored form (no spaces or
 * dashes, blank as NULL) — see User::normalizeIc().
 *
 * If two accounts already share an IC, this stops and says how many, rather
 * than picking one to change: which account is the real one is a decision
 * for an admin. (Production had no IC numbers at all when this was written.)
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('users')->whereNotNull('ic_number')->orderBy('id')
            ->select(['id', 'ic_number'])
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $clean = User::normalizeIc($row->ic_number);
                    if ($clean !== $row->ic_number) {
                        DB::table('users')->where('id', $row->id)->update(['ic_number' => $clean]);
                    }
                }
            });

        $shared = DB::table('users')->whereNotNull('ic_number')
            ->select('ic_number')->groupBy('ic_number')->havingRaw('count(*) > 1')
            ->get()->count();

        if ($shared > 0) {
            throw new RuntimeException(
                "{$shared} IC number(s) are on more than one account. Fix those accounts, then migrate again."
            );
        }

        Schema::table('users', function (Blueprint $table) {
            $table->unique('ic_number');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['ic_number']);
        });
    }
};
