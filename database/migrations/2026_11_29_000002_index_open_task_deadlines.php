<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $invalid = DB::table('pg_catalog.pg_index')->whereRaw('indexrelid = to_regclass(?)', ['activities_open_due_index'])
                ->whereRaw('NOT indisvalid')->exists();
            if ($invalid) {
                DB::statement('DROP INDEX CONCURRENTLY IF EXISTS activities_open_due_index');
            }

            DB::statement("
                CREATE INDEX CONCURRENTLY IF NOT EXISTS activities_open_due_index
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
