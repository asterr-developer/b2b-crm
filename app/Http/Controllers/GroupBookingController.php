<?php

namespace App\Http\Controllers;

use App\Models\GroupRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class GroupBookingController extends Controller
{
    public function show(Request $request, int $group)
    {
        $user = $request->user();
        $visible = $user->worksInLodging()
            ? GroupRequest::where('department_id', $user->department_id)
            : GroupRequest::visibleTo($user);
        $booking = $visible->with(['company:id,name', 'contact:id,name', 'assignee:id,name'])->findOrFail($group);
        $positions = DB::table('hotel_allocations as a')->join('hotel_room_types as r', 'r.id', '=', 'a.hotel_room_type_id')
            ->where('a.group_request_id', $group)->orderByDesc('a.id')
            ->get(['a.id', 'a.status', 'a.rooms', 'a.arrival_on', 'a.departure_on', 'a.expires_at', 'a.confirmed_proposal_id', 'r.name', 'r.property']);
        $active = $positions->first(fn ($row) => $row->status === 'booked' && $row->departure_on > today('Europe/Moscow')->toDateString());
        $guestList = $active ? DB::table('hotel_guest_lists')->where('allocation_id', $active->id)->latest('version')->value('guests') : null;
        $archived = $positions->whereIn('status', ['replaced', 'cancelled']);
        $archivedAnchors = DB::table('hotel_guest_lists')->whereIn('allocation_id', $archived->pluck('id'))
            ->distinct()->pluck('allocation_id')->flip();

        $payments = $booking->deal_id ? DB::table('deal_payments')->where('deal_id', $booking->deal_id)
            ->orderBy('due_on')->get(['kind', 'amount', 'due_on', 'paid_at']) : collect();
        $activities = DB::table('sales_events as e')->leftJoin('users as u', 'u.id', '=', 'e.user_id')
            ->where('e.group_request_id', $group)
            ->whereIn('e.action', ['hotel.handoff_transferred', 'hotel.handoff_accepted', 'hotel.handoff_returned'])
            ->latest('e.id')->limit(10)->get(['e.action', 'e.created_at', 'u.name']);

        return Inertia::render('GroupBooking', [
            'booking' => $booking->only(['id', 'title', 'arrival_on', 'departure_on', 'guests', 'notes', 'company', 'contact', 'assignee']),
            'dealId' => $user->worksInLodging() ? null : $booking->deal_id,
            'archivedGuestLists' => $archived->filter(fn ($row) => $archivedAnchors->has($row->id))->values()
                ->map(fn ($row) => ['allocation' => $row->id, 'arrival_on' => $row->arrival_on, 'departure_on' => $row->departure_on]),
            'positions' => $positions, 'payments' => $payments, 'handoff' => $activities,
            'guestList' => $active ? ['allocation' => $active->id, 'count' => count(json_decode($guestList ?? '[]', true, flags: JSON_THROW_ON_ERROR))] : null,
            'today' => today('Europe/Moscow')->toDateString(), 'generatedAt' => now()->toISOString(),
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }
}
