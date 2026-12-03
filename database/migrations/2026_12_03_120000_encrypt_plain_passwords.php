<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * users.plain_password becomes encrypted (the User model casts it). The
 * column grows to text, since an encrypted value runs past 255 characters,
 * and the rows already there are encrypted in place.
 *
 * Safe to re-run: a value that already decrypts is left alone.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('plain_password')->nullable()->change();
        });

        DB::table('users')->whereNotNull('plain_password')->orderBy('id')
            ->select(['id', 'plain_password'])
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    try {
                        Crypt::decryptString($row->plain_password);

                        continue;
                    } catch (DecryptException) {
                    }

                    DB::table('users')->where('id', $row->id)
                        ->update(['plain_password' => Crypt::encryptString($row->plain_password)]);
                }
            });
    }

    public function down(): void
    {
        DB::table('users')->whereNotNull('plain_password')->orderBy('id')
            ->select(['id', 'plain_password'])
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    try {
                        $plain = Crypt::decryptString($row->plain_password);
                    } catch (DecryptException) {
                        continue;
                    }

                    DB::table('users')->where('id', $row->id)->update(['plain_password' => $plain]);
                }
            });

        Schema::table('users', function (Blueprint $table) {
            $table->string('plain_password')->nullable()->change();
        });
    }
};
