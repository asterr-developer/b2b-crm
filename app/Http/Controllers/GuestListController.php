<?php

namespace App\Http\Controllers;

use App\Models\GroupRequest;
use App\Models\SalesEvent;
use App\Models\User;
use App\Services\GuestWorkbook;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class GuestListController extends Controller
{
    public function show(Request $request, int $allocation)
    {
        [$group, $rooms, $anchor, $archived] = $this->booking($request->user(), $allocation, history: true);
        $versions = DB::table('hotel_guest_lists as lists')->leftJoin('users', 'users.id', '=', 'lists.created_by')
            ->where('lists.allocation_id', $anchor)->orderByDesc('lists.version')->get(['version', 'lists.created_at', 'users.name']);
        $version = $request->validate(['version' => ['nullable', 'integer', 'min:1']])['version'] ?? $versions->first()?->version;
        $current = $version === null ? null : DB::table('hotel_guest_lists')->where('allocation_id', $anchor)->where('version', $version)->first();
        abort_if($version !== null && ! $current, 404);

        return Inertia::render('GuestList', [
            'booking' => ['id' => $anchor, 'title' => $group->title, 'guests' => $group->guests, 'arrival_on' => $archived->arrival_on ?? $group->arrival_on, 'departure_on' => $archived->departure_on ?? $group->departure_on],
            'archived' => $archived !== null,
            'rooms' => $rooms, 'versions' => $versions, 'selectedVersion' => $current?->version,
            'guests' => $current ? json_decode($current->guests, true, flags: JSON_THROW_ON_ERROR) : [],
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    public function preview(Request $request, int $allocation)
    {
        [$group, $rooms, $anchor] = $this->booking($request->user(), $allocation);
        $data = $this->input($request);

        return response()->json([
            'guests' => $this->parse($data['csv'], $rooms->keyBy('id')->all(), $group),
            'version' => (int) DB::table('hotel_guest_lists')->where('allocation_id', $anchor)->max('version'),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $allocation)
    {
        $data = $this->input($request, true);
        $user = $request->user();
        $anchor = DB::transaction(function () use ($user, $data, $allocation) {
            [$group, $rooms, $anchor] = $this->booking($user, $allocation, true);
            $guests = $this->parse($data['csv'], $rooms->keyBy('id')->all(), $group);
            $latest = DB::table('hotel_guest_lists')->where('allocation_id', $anchor)->latest('version')->first();
            if ($latest && json_decode($latest->guests, true, flags: JSON_THROW_ON_ERROR) === $guests) {
                return $anchor;
            }
            if ((int) ($latest?->version ?? 0) !== (int) $data['version']) {
                throw ValidationException::withMessages(['csv' => 'Список уже обновили. Повторите предпросмотр перед сохранением.']);
            }
            $version = (int) ($latest?->version ?? 0) + 1;
            DB::table('hotel_guest_lists')->insert([
                'allocation_id' => $anchor, 'version' => $version, 'guests' => json_encode($guests, JSON_THROW_ON_ERROR),
                'created_by' => $user->id, 'created_at' => now(),
            ]);
            SalesEvent::record($user, 'hotel.guest_list_saved', ['version' => $version, 'count' => count($guests)], $group->deal_id, $group->id);

            return $anchor;
        }, 5);

        return to_route('hospitality.guests', $anchor);
    }

    private function booking(User $user, int $allocation, bool $lock = false, bool $history = false): array
    {
        $row = DB::table('hotel_allocations')->find($allocation);
        abort_unless($row, 404);
        $allowed = $user->worksInLodging() ? GroupRequest::where('department_id', $user->department_id) : GroupRequest::visibleTo($user);
        $group = $allowed->when($lock, fn ($query) => $query->lockForUpdate())->findOrFail($row->group_request_id);
        $rooms = DB::table('hotel_allocations as allocation')->join('hotel_room_types as category', 'category.id', '=', 'allocation.hotel_room_type_id')
            ->where('allocation.group_request_id', $group->id)->orderBy('allocation.id')
            ->select('allocation.id', 'allocation.rooms', 'allocation.arrival_on', 'allocation.departure_on', 'category.property', 'category.name');
        if ($history && in_array($row->status, ['replaced', 'cancelled'], true)
            && DB::table('hotel_guest_lists')->where('allocation_id', $allocation)->exists()) {
            $archivedRooms = $rooms->where('allocation.status', $row->status)
                ->where('allocation.confirmed_proposal_id', $row->confirmed_proposal_id)
                ->where('allocation.arrival_on', $row->arrival_on)
                ->where('allocation.departure_on', $row->departure_on)->get();

            return [$group, $archivedRooms, $allocation, $row];
        }

        $activeRooms = $rooms->where('allocation.status', 'booked')
            ->where('allocation.departure_on', '>', today('Europe/Moscow')->toDateString())->get();
        abort_unless($activeRooms->contains('id', $allocation), 404);

        return [$group, $activeRooms, $activeRooms->last()->id, null];
    }

    private function input(Request $request, bool $save = false): array
    {
        $data = $request->validate([
            'csv' => ['required_without:workbook', 'nullable', 'string', 'max:150000'],
            'workbook' => ['required_without:csv', 'nullable', 'file', 'extensions:xlsx', 'max:600'],
            ...($save ? ['version' => ['required', 'integer', 'min:0']] : []),
        ]);
        if ($request->hasFile('workbook')) {
            $data['csv'] = app(GuestWorkbook::class)->csv($request->file('workbook'));
        }

        return $data;
    }

    private function validDate(string $value): bool
    {
        return preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    private function parse(string $csv, array $rooms, GroupRequest $group): array
    {
        if (! mb_check_encoding($csv, 'UTF-8') || str_contains($csv, "\0")) {
            throw ValidationException::withMessages(['csv' => 'Сохраните CSV в кодировке UTF-8.']);
        }
        $csv = preg_replace('/^\xEF\xBB\xBF/', '', $csv);
        $file = fopen('php://temp', 'w+');
        fwrite($file, $csv);
        rewind($file);
        try {
            $firstLine = fgets($file);
            rewind($file);
            $separator = str_contains($firstLine ?: '', ';') ? ';' : ',';
            $header = fgetcsv($file, separator: $separator, escape: '');
            $withDates = $header === ['name', 'allocation', 'room', 'arrival', 'departure'];
            if (! $withDates && $header !== ['name', 'allocation', 'room']) {
                throw ValidationException::withMessages(['csv' => 'Первая строка должна содержать name,allocation,room. При необходимости добавьте arrival,departure.']);
            }
            $guests = [];
            $seen = [];
            $line = 1;
            while (($row = fgetcsv($file, separator: $separator, escape: '')) !== false) {
                $line++;
                if ($row === [null]) {
                    continue;
                }
                [$name, $allocation, $room, $arrival, $departure] = array_pad(array_map(fn ($column) => trim((string) $column), $row), 5, '');
                if (count($row) !== ($withDates ? 5 : 3) || $name === '' || mb_strlen($name) > 160 || preg_match('/[\p{Cc}\p{Cf}]/u', $name)
                    || ! isset($rooms[$allocation]) || ! ctype_digit($room) || (int) $room < 1 || (int) $room > $rooms[$allocation]->rooms) {
                    throw ValidationException::withMessages(['csv' => 'Запись '.$line.': проверьте имя, позицию брони и номер комнаты в пределах позиции.']);
                }
                $position = $rooms[$allocation];
                if ($withDates && (! $this->validDate($arrival) || ! $this->validDate($departure)
                    || $arrival >= $departure || $arrival < $position->arrival_on || $departure > $position->departure_on)) {
                    throw ValidationException::withMessages(['csv' => 'Запись '.$line.': даты должны входить в период забронированной позиции.']);
                }
                $key = mb_strtolower(preg_replace('/\s+/u', ' ', $name));
                $key .= ':'.(int) $allocation.':'.(int) $room;
                if (isset($seen[$key])) {
                    throw ValidationException::withMessages(['csv' => 'Запись '.$line.': повторяет запись '.$seen[$key].'.']);
                }
                $seen[$key] = $line;
                $guests[] = ['name' => $name, 'allocation' => (int) $allocation, 'room' => (int) $room, ...($withDates ? compact('arrival', 'departure') : [])];
                if (count($guests) > (int) $group->guests) {
                    throw ValidationException::withMessages(['csv' => 'Число гостей в CSV превышает число гостей в брони.']);
                }
            }
            if ($guests === []) {
                throw ValidationException::withMessages(['csv' => 'Добавьте хотя бы одного гостя.']);
            }

            return $guests;
        } finally {
            fclose($file);
        }
    }
}
