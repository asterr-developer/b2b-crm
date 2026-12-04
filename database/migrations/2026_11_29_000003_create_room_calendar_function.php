<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        DB::unprepared(<<<'SQL'
            CREATE FUNCTION crm_room_calendar(
                room_type_id bigint, check_in date, check_out date,
                as_of timestamp without time zone, excluded_ids bigint[]
            )
            RETURNS TABLE (night date, capacity integer, used bigint, available bigint, adjusted boolean)
            LANGUAGE plpgsql STABLE SECURITY INVOKER
            AS $function$
            BEGIN
                RETURN QUERY
                WITH active AS MATERIALIZED (
                    SELECT greatest(a.arrival_on, check_in) AS first_night,
                           least(a.departure_on, check_out) AS last_night,
                           a.rooms
                    FROM hotel_allocations AS a
                    WHERE a.hotel_room_type_id = room_type_id
                      AND a.arrival_on < check_out AND a.departure_on > check_in
                      AND (a.status = 'booked' OR (a.status = 'held' AND a.expires_at > as_of))
                      AND a.id <> ALL(excluded_ids)
                ),
                changes AS (
                    SELECT edge.day, sum(edge.delta) AS delta
                    FROM active AS a
                    CROSS JOIN LATERAL (VALUES (a.first_night, a.rooms), (a.last_night, -a.rooms)) AS edge(day, delta)
                    GROUP BY edge.day
                ),
                nights AS (
                    SELECT check_in + offset_day AS day
                    FROM generate_series(0, check_out - check_in - 1) AS series(offset_day)
                ),
                occupancy AS (
                    SELECT n.day, sum(coalesce(c.delta, 0)) OVER (ORDER BY n.day ROWS UNBOUNDED PRECEDING)::bigint AS used
                    FROM nights AS n
                    LEFT JOIN changes AS c ON c.day = n.day
                )
                SELECT o.day, coalesce(override.capacity, category.capacity), o.used,
                       greatest(0, coalesce(override.capacity, category.capacity) - o.used),
                       override.night IS NOT NULL
                FROM occupancy AS o
                JOIN hotel_room_types AS category ON category.id = room_type_id
                LEFT JOIN hotel_capacity_overrides AS override
                    ON override.hotel_room_type_id = category.id AND override.night = o.day
                ORDER BY o.day;
            END;
            $function$;
            SQL);
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::unprepared('DROP FUNCTION crm_room_calendar(bigint, date, date, timestamp without time zone, bigint[])');
        }
    }
};
