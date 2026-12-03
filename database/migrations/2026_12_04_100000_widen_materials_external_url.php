<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Share links from Google Drive, YouTube and the like run past 255
 * characters once they carry tracking parameters. MySQL refused them with
 * "Data too long" and the teacher got an error page (SQLite, used locally,
 * ignores the length, so nothing caught it). 2048 matches the validation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('materials', function (Blueprint $table) {
            $table->string('external_url', 2048)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('materials', function (Blueprint $table) {
            $table->string('external_url')->nullable()->change();
        });
    }
};
