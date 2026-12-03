<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dates people type in, which can be far in the future, move from TIMESTAMP
 * to DATETIME. MySQL's TIMESTAMP ends in January 2038, so an expiry of
 * 2099-12-31 ("never") was refused with an error page.
 *
 * The stored values don't change: the app writes and reads them as plain
 * Asia/Kuala_Lumpur wall-clock strings on a connection with one fixed zone,
 * and MySQL converts TIMESTAMP to DATETIME in that same zone. Due dates and
 * submission times were DATETIME already.
 */
return new class extends Migration
{
    /** @var array<string, string[]> */
    private array $columns = [
        'enrollments' => ['expires_at'],
        'sections' => ['target_date', 'scheduled_at'],
        'materials' => ['target_date'],
        'announcements' => ['starts_at', 'ends_at'],
    ];

    public function up(): void
    {
        foreach ($this->columns as $table => $columns) {
            Schema::table($table, function (Blueprint $t) use ($columns) {
                foreach ($columns as $column) {
                    $t->dateTime($column)->nullable()->change();
                }
            });
        }
    }

    public function down(): void
    {
        foreach ($this->columns as $table => $columns) {
            Schema::table($table, function (Blueprint $t) use ($columns) {
                foreach ($columns as $column) {
                    $t->timestamp($column)->nullable()->change();
                }
            });
        }
    }
};
