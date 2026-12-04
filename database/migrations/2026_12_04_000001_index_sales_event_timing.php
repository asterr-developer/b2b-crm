<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public $withinTransaction = false;

    private const NAME = 'sales_events_deal_action_created_index';

    public function up(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            $invalid = DB::table('pg_catalog.pg_index')->whereRaw('indexrelid = to_regclass(?)', ['sales_events_deal_action_created_index'])
                ->whereRaw('NOT indisvalid')->exists();
            if ($invalid) {
                DB::statement('DROP INDEX CONCURRENTLY IF EXISTS sales_events_deal_action_created_index');
            }

            DB::statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS '.self::NAME.' ON sales_events (deal_id, action, created_at)');

            return;
        }

        Schema::table('sales_events', fn (Blueprint $table) => $table->index(['deal_id', 'action', 'created_at'], self::NAME));
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('DROP INDEX CONCURRENTLY IF EXISTS '.self::NAME);

            return;
        }

        Schema::table('sales_events', fn (Blueprint $table) => $table->dropIndex(self::NAME));
    }
};
