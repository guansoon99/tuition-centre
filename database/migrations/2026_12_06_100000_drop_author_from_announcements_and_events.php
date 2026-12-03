<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Drop the author column from announcements and events.
 *
 * Nothing ever showed it, and its foreign key cascaded: permanently
 * deleting the account that posted an announcement or event deleted the
 * post with it. Removing the column removes that link.
 *
 * Rolling back adds the column back empty and nullable (the authors are
 * gone), clearing rather than cascading on delete.
 */
return new class extends Migration
{
    private const TABLES = ['announcements', 'events'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('created_by_user_id');
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            });
        }
    }
};
