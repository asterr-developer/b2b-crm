<?php

namespace App\Http\Controllers;

use App\Models\Deal;
use App\Models\DealActivity;
use App\Models\Proposal;
use App\Models\SalesEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class ProposalReviewController extends Controller
{
    public function show(Request $request, Proposal $proposal)
    {
        abort_unless(in_array($proposal->status, ['sent', 'answered'], true), 404);
        $snapshot = $proposal->snapshot;
        $deal = Deal::findOrFail($proposal->deal_id);

        return Inertia::render('ProposalReview', [
            'proposal' => [
                'version' => $proposal->version, 'title' => $snapshot['title'], 'company' => $snapshot['company'],
                'items' => $snapshot['items'], 'total' => $snapshot['total_minor'], 'discount' => $snapshot['discount'],
                'bookingChange' => $snapshot['booking_change'] ?? null, 'rooms' => $snapshot['stay_rooms'] ?? [],
            ],
            'decision' => $proposal->customer_decision,
            'canRespond' => $this->canRespond($deal, $proposal),
        ])->toResponse($request)->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function respond(Request $request, Proposal $proposal)
    {
        $data = $request->validate([
            'decision' => ['required', 'in:accepted,changes_requested'],
            'comment' => ['required_if:decision,changes_requested', 'nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($proposal, $data) {
            $deal = Deal::lockForUpdate()->findOrFail($proposal->deal_id);
            $proposal->refresh();
            if ($proposal->customer_decision === $data['decision']) {
                return;
            }
            abort_unless($this->canRespond($deal, $proposal), 409, 'Ответ уже сохранён или предложение больше недоступно.');
            $proposal->update(['status' => 'answered', 'customer_decision' => $data['decision']]);
            DealActivity::where('automation_key', 'proposal-follow-up:'.$proposal->id)
                ->whereNull('completed_at')->update(['completed_at' => now()]);
            $accepted = $data['decision'] === 'accepted';
            $comment = $data['comment'] ?? null;
            DealActivity::updateOrCreate(['automation_key' => ($accepted ? 'proposal-accepted:' : 'proposal-revise:').$proposal->id], [
                'deal_id' => $deal->id, 'user_id' => $deal->assignee_id, 'kind' => 'task',
                'body' => ($accepted ? 'Клиент принял предложение №' : 'Клиент запросил правки к предложению №').$proposal->version
                    .($comment ? '. '.$comment : ''),
                'due_at' => now()->addDay(), 'completed_at' => null,
            ]);
            SalesEvent::record(null, 'proposal.customer_response', [
                'version' => $proposal->version, 'decision' => $data['decision'], 'comment' => $comment,
            ], $deal->id);
        }, 3);

        return redirect($request->fullUrl(), 303)->header('Cache-Control', 'private, no-store');
    }

    private function canRespond(Deal $deal, Proposal $proposal): bool
    {
        return $proposal->status === 'sent' && $proposal->customer_decision === null
            && $deal->stage !== 'lost' && ($deal->stage !== 'won' || isset($proposal->snapshot['booking_change']))
            && $proposal->id === Proposal::where('deal_id', $deal->id)->latest('version')->value('id');
    }
}
