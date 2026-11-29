<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement("
                CREATE INDEX CONCURRENTLY activities_open_due_index
                ON deal_activities (due_at, id DESC) INCLUDE (deal_id)
                WHERE kind = 'task' AND completed_at IS NULL
            ");
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS activities_open_due_index');
        }
    }
};
