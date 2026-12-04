<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\GroupRequest;
use App\Services\HotelWaitlist;
use App\Services\HotelInventory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class HospitalityWorkController extends Controller
{
    public function arrivals(Request $request)
    {
        $user = $request->user();
        $period = $request->validate(['period' => 'nullable|in:today,tomorrow,week'])['period'] ?? 'week';
        $today = today('Europe/Moscow');
        $from = $period === 'tomorrow' ? $today->copy()->addDay() : $today;
        $to = $period === 'week' ? $today->copy()->addDays(6) : $from;
        $groups = $user->worksInLodging()
            ? GroupRequest::where('department_id', $user->department_id)
            : GroupRequest::visibleTo($user);
        $rows = GroupRequest::whereIn('group_requests.id', $groups->select('id'))
            ->leftJoin('companies', 'companies.id', '=', 'group_requests.company_id')
            ->leftJoin('users', 'users.id', '=', 'group_requests.assignee_id')
            ->whereBetween('group_requests.arrival_on', [$from->toDateString(), $to->toDateString()])
            ->addSelect('group_requests.id', 'group_requests.deal_id', 'group_requests.title', 'group_requests.arrival_on',
                'group_requests.departure_on', 'group_requests.guests', 'group_requests.notes', 'companies.name as company', 'users.name as assignee')
            ->selectSub(DB::table('hotel_allocations')->whereColumn('group_request_id', 'group_requests.id')->where('status', 'booked')
                ->selectRaw('MAX(id)'), 'allocation')
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('hotel_allocations')
                ->whereColumn('group_request_id', 'group_requests.id')->where('status', 'booked'))
            ->orderBy('group_requests.arrival_on')->orderBy('group_requests.id')->paginate(25)->withQueryString();

        $ids = $rows->getCollection()->pluck('id');
        $deals = $rows->getCollection()->pluck('deal_id')->filter();
        $bookings = DB::table('hotel_allocations as a')->join('hotel_room_types as room', 'room.id', '=', 'a.hotel_room_type_id')
            ->whereIn('a.group_request_id', $ids)->where('a.status', 'booked')->orderBy('a.id')
            ->get(['a.id', 'a.group_request_id', 'a.rooms', 'a.hotel_room_type_id', 'a.confirmed_proposal_id', 'room.name', 'room.property'])
            ->groupBy('group_request_id');
        $anchors = $bookings->map(fn ($positions) => $positions->last()->id);
        $guests = DB::table('hotel_guest_lists')->whereIn('allocation_id', $anchors->values())
            ->select('allocation_id')->selectRaw('MAX(version) as version')->groupBy('allocation_id')->pluck('version', 'allocation_id');
        $payments = DB::table('deal_payments')->whereIn('deal_id', $deals)->orderBy('kind')
            ->get(['deal_id', 'kind', 'amount', 'due_on', 'revision', 'paid_at'])->groupBy('deal_id');
        $tasks = DB::table('deal_activities')->whereIn('deal_id', $deals)->where('kind', 'task')->whereNull('completed_at')
            ->where(fn ($query) => $query->whereNull('automation_key')->orWhere('automation_key', 'not like', 'hotel-handoff:%'))
            ->distinct()->pluck('deal_id')->flip();
        $recentEvents = DB::table('sales_events')->leftJoin('users', 'users.id', '=', 'sales_events.user_id')
            ->whereIn('sales_events.group_request_id', $ids)
            ->whereIn('sales_events.action', ['hotel.handoff_transferred', 'hotel.handoff_accepted', 'hotel.handoff_returned'])
            ->select('sales_events.id', 'sales_events.group_request_id', 'sales_events.action', 'sales_events.details',
                'sales_events.created_at', 'users.name')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY sales_events.group_request_id ORDER BY sales_events.id DESC) AS position');
        $events = DB::query()->fromSub($recentEvents, 'events')->where('position', '<=', 10)
            ->orderByDesc('id')->get()->groupBy('group_request_id');

        $rows->through(function ($row) use ($bookings, $anchors, $guests, $payments, $tasks, $events) {
            $plan = $payments->get($row->deal_id, collect());
            $positions = $bookings->get($row->id, collect());
            $snapshot = HotelInventory::handoffSnapshot($positions, $plan, $row);
            $row->context = hash('sha256', json_encode($snapshot, JSON_THROW_ON_ERROR));
            $row->issues = array_values(array_filter([
                !$guests->has($anchors->get($row->id, 0)) ? 'Нет списка гостей' : null,
                $plan->contains(fn ($payment) => $payment->kind === 'deposit' && !$payment->paid_at) ? 'Аванс не отмечен' : null,
                $tasks->has($row->deal_id) ? 'Есть открытые задачи' : null,
            ]));
            $history = $events->get($row->id, collect())->values()->map(fn ($event) => [
                'action' => $event->action, 'at' => $event->created_at, 'name' => $event->name,
                'details' => json_decode($event->details, true, flags: JSON_THROW_ON_ERROR),
            ]);
            $last = $history->first();
            $row->history = $history->map(fn ($event) => [
                'action' => $event['action'], 'at' => $event['at'], 'name' => $event['name'],
                'details' => ['reason' => $event['details']['reason'] ?? null],
            ]);
            $row->state = !$last ? 'pending' : (($last['details']['context'] ?? null) === $row->context
                ? $last['action'] : 'changed');
            $labels = ['dates' => 'Даты или число гостей', 'rooms' => 'Состав брони', 'payments' => 'Условия оплаты'];
            $row->changes = $row->state === 'changed' ? array_values(array_filter($labels,
                fn ($key) => ($last['details']['snapshot'][$key] ?? null) !== $snapshot[$key], ARRAY_FILTER_USE_KEY)) : [];
            $row->rooms = $positions->map(fn ($position) => [
                'id' => $position->id, 'name' => $position->name, 'property' => $position->property, 'count' => $position->rooms,
            ]);
            $row->payments = $plan->map(fn ($payment) => [
                'kind' => $payment->kind, 'amount' => $payment->amount, 'due_on' => $payment->due_on, 'paid' => $payment->paid_at !== null,
            ]);

            return $row;
        });

        return Inertia::render('Arrivals', [
            'arrivals' => $rows, 'period' => $period,
            'canReview' => $user->worksInLodging() || $user->leadsSalesDepartment(),
            'canTransfer' => !$user->worksInLodging() && $user->department_id !== null,
        ]);
    }

    public function waitlist(Request $request)
    {
        $user = $request->user();
        $visible = GroupRequest::visibleTo($user);
        return Inertia::render('HotelWaitlist', [
            'entries' => DB::table('hotel_waitlist as w')->join('group_requests as g', 'g.id', '=', 'w.group_request_id')
                ->join('hotel_room_types as r', 'r.id', '=', 'w.hotel_room_type_id')
                ->whereIn('g.id', (clone $visible)->select('id'))->latest('w.id')->paginate(25, [
                    'w.id', 'w.rooms', 'w.notified_at', 'g.title', 'g.arrival_on', 'g.departure_on', 'r.name as category',
                ]),
            'requests' => $visible->whereNotNull('deal_id')->where('arrival_on', '>=', today('Europe/Moscow')->toDateString())
                ->orderBy('arrival_on')->limit(100)->get(['id', 'title', 'arrival_on']),
            'categories' => DB::table('hotel_room_types')->where('department_id', $user->department_id)->orderBy('name')->get(['id', 'name', 'property']),
        ]);
    }

    public function saveWaitlist(Request $request, HotelWaitlist $waitlist)
    {
        $data = $request->validate(['group' => 'required|integer|min:1', 'category' => 'required|integer|min:1', 'rooms' => 'required|integer|between:1,10000']);
        $waitlist->keep($request->user(), $data);
        return to_route('hospitality.waitlist');
    }

    public function changeWaitlist(Request $request, int $entry, HotelWaitlist $waitlist)
    {
        $data = $request->validate(['action' => 'required|in:reserve,cancel']);
        $waitlist->change($request->user(), $entry, $data['action']);
        return to_route('hospitality.waitlist');
    }

    public function rates(Request $request)
    {
        $this->lead($request);
        $user = $request->user();
        return Inertia::render('CompanyRates', [
            'rates' => DB::table('company_room_rates as rate')->join('companies as c', 'c.id', '=', 'rate.company_id')
                ->join('hotel_room_types as r', 'r.id', '=', 'rate.hotel_room_type_id')
                ->where('c.department_id', $user->department_id)->where('r.department_id', $user->department_id)
                ->latest('rate.id')->paginate(25, ['rate.*', 'c.name as company', 'r.name as category', 'r.property']),
            'companies' => Company::availableTo($user)->orderBy('name')->get(['id', 'name']),
            'categories' => DB::table('hotel_room_types')->where('department_id', $user->department_id)->orderBy('name')->get(['id', 'name', 'property']),
        ]);
    }

    public function saveRate(Request $request)
    {
        $this->lead($request);
        $data = $request->validate([
            'company_id' => 'required|integer|min:1', 'hotel_room_type_id' => 'required|integer|min:1',
            'starts_on' => 'required|date_format:Y-m-d', 'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on',
            'price' => 'required|decimal:0,2|min:0.01|max:99999999.99',
        ]);
        DB::transaction(function () use ($data, $request) {
            Company::availableTo($request->user())->lockForUpdate()->findOrFail($data['company_id']);
            abort_unless(DB::table('hotel_room_types')->where('department_id', $request->user()->department_id)->find($data['hotel_room_type_id']), 404);
            $rates = DB::table('company_room_rates')->where('company_id', $data['company_id'])->where('hotel_room_type_id', $data['hotel_room_type_id']);
            $identical = fn ($query) => $query->where('starts_on', $data['starts_on'])->where('ends_on', $data['ends_on']);
            if ((clone $rates)->where('starts_on', '<=', $data['ends_on'])->where('ends_on', '>=', $data['starts_on'])->whereNot($identical)->exists()) {
                throw ValidationException::withMessages(['starts_on' => 'Период пересекается с действующим тарифом для этой компании и категории.']);
            }
            DB::table('company_room_rates')->upsert([$data + ['created_at' => now(), 'updated_at' => now()]],
                ['company_id', 'hotel_room_type_id', 'starts_on', 'ends_on'], ['price', 'updated_at']);
        }, 5);
        return to_route('hospitality.rates');
    }

    public function discrepancies(Request $request)
    {
        $this->lead($request);
        $rows = DB::table('erp_payment_discrepancies as e')->leftJoin('users', 'users.id', '=', 'e.resolved_by')
            ->where('e.department_id', $request->user()->department_id)->orderByRaw('CASE WHEN e.resolved_at IS NULL THEN 0 ELSE 1 END')
            ->latest('e.id')->paginate(25, ['e.id', 'e.deal_id', 'e.kind', 'e.details', 'e.created_at', 'e.resolved_at', 'e.resolution', 'users.name']);
        $rows->through(function ($row) {
            $row->details = json_decode($row->details, true, flags: JSON_THROW_ON_ERROR);
            return $row;
        });
        return Inertia::render('PaymentDiscrepancies', ['discrepancies' => $rows]);
    }

    public function resolveDiscrepancy(Request $request, int $entry)
    {
        $this->lead($request);
        $data = $request->validate(['resolution' => 'required|string|max:1000']);
        $rows = DB::table('erp_payment_discrepancies')->where('department_id', $request->user()->department_id)->where('id', $entry);
        abort_unless((clone $rows)->exists(), 404);
        $rows->whereNull('resolved_at')->update(['resolved_at' => now(), 'resolved_by' => $request->user()->id, 'resolution' => $data['resolution']]);
        return to_route('hospitality.discrepancies');
    }

    private function lead(Request $request): void
    {
        abort_unless($request->user()->leadsSalesDepartment(), 403);
    }
}
