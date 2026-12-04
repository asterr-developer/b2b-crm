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
            DB::statement('CREATE INDEX CONCURRENTLY '.self::NAME.' ON sales_events (deal_id, action, created_at)');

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
