<?php

namespace App\Services;

use App\Models\Deal;
use App\Models\DealActivity;
use App\Models\GroupRequest;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class HotelWaitlist
{
    public function __construct(private HotelInventory $inventory) {}

    public function keep(User $actor, array $data): void
    {
        DB::transaction(function () use ($actor, $data) {
            $group = GroupRequest::visibleTo($actor)->lockForUpdate()->findOrFail($data['group']);
            $deal = $group->deal_id ? Deal::visibleTo($actor)->findOrFail($group->deal_id) : null;
            $category = DB::table('hotel_room_types')->where('department_id', $group->department_id)->find($data['category']);
            abort_unless($category, 404);
            if (!$deal || $deal->closed_at || !$this->hasValidDates($group) || $this->hasAllocation($group->id)) {
                throw ValidationException::withMessages(['group' => 'Нужна открытая связанная сделка с датами и без действующего резерва.']);
            }
            $row = DB::table('hotel_waitlist')->where('group_request_id', $group->id)->first();
            if ($row) {
                if ((int) $row->hotel_room_type_id === (int) $data['category'] && (int) $row->rooms === (int) $data['rooms']) {
                    return;
                }
                throw ValidationException::withMessages(['group' => 'Заявка уже в листе ожидания. Снимите её перед изменением категории или количества.']);
            }
            DB::table('hotel_waitlist')->insert([
                'group_request_id' => $group->id, 'hotel_room_type_id' => $category->id, 'rooms' => $data['rooms'],
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }, 5);
    }

    public function change(User $actor, int $entry, string $action): void
    {
        DB::transaction(function () use ($actor, $entry, $action) {
            $row = DB::table('hotel_waitlist')->find($entry);
            abort_unless($row, 404);
            $group = GroupRequest::visibleTo($actor)->lockForUpdate()->findOrFail($row->group_request_id);
            $row = DB::table('hotel_waitlist')->lockForUpdate()->find($entry);
            if (!$row) {
                return;
            }
            if ($action === 'reserve') {
                $this->inventory->reserve($actor, $group->id, [
                    'category' => $row->hotel_room_type_id, 'rooms' => $row->rooms,
                    'hours' => HotelInventory::rules($group->department_id)['hold_hours'],
                ]);
            }
            DealActivity::where('automation_key', 'hotel-waitlist:'.$entry)->whereNull('completed_at')->update(['completed_at' => now()]);
            DB::table('hotel_waitlist')->where('id', $entry)->delete();
        }, 5);
    }

    public function notifyAvailable(): int
    {
        $sent = 0;
        DB::table('hotel_waitlist')->whereNull('notified_at')->chunkById(50, function ($rows) use (&$sent) {
            foreach ($rows as $candidate) {
                $notified = DB::transaction(function () use ($candidate) {
                    $group = GroupRequest::whereKey($candidate->group_request_id)->lockForUpdate()->first();
                    $row = DB::table('hotel_waitlist')->lockForUpdate()->find($candidate->id);
                    if (!$group || !$row || $row->notified_at || !$group->deal_id || !$this->hasValidDates($group) || $this->hasAllocation($group->id)) {
                        return false;
                    }
                    $deal = Deal::where('department_id', $group->department_id)->lockForUpdate()->find($group->deal_id);
                    $category = DB::table('hotel_room_types')->where('department_id', $group->department_id)->find($row->hotel_room_type_id);
                    if (!$deal || $deal->closed_at || !$category
                        || min(array_column($this->inventory->calendar($category, $group->arrival_on, $group->departure_on), 'available')) < $row->rooms) {
                        return false;
                    }
                    DealActivity::firstOrCreate(['automation_key' => 'hotel-waitlist:'.$row->id], [
                        'deal_id' => $deal->id, 'kind' => 'task', 'body' => 'Проверить освободившиеся номера: '.$category->name,
                        'due_at' => now(),
                    ]);
                    DB::table('hotel_waitlist')->where('id', $row->id)->update(['notified_at' => now(), 'updated_at' => now()]);
                    return true;
                }, 5);
                $sent += (int) $notified;
            }
        });
        return $sent;
    }

    private function hasValidDates(GroupRequest $group): bool
    {
        return $group->arrival_on && $group->departure_on && $group->arrival_on >= today()->toDateString()
            && $group->departure_on > $group->arrival_on
            && CarbonImmutable::parse($group->arrival_on)->diffInDays($group->departure_on) <= 366;
    }

    private function hasAllocation(int $group): bool
    {
        return DB::table('hotel_allocations')->where('group_request_id', $group)->where(fn ($query) => $query
            ->where('status', 'booked')->orWhere(fn ($held) => $held->where('status', 'held')->where('expires_at', '>', now())))->exists();
    }
}
