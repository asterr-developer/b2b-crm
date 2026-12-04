<?php

namespace App\Http\Controllers;

use App\Models\Deal;
use App\Models\DealActivity;
use App\Services\SalesForecast;
use DateTimeImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class SalesReportController extends Controller
{
    public function __invoke(Request $request, SalesForecast $forecast): Response
    {
        $period = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'capture' => ['nullable', 'date_format:Y-m-d'],
            'metric' => ['nullable', Rule::in(['response', 'client_reply', 'approval', 'overdue', 'lost'])],
        ]);
        $visible = Deal::visibleTo($request->user());
        $visible->when($period['from'] ?? null, fn ($query, $from) => $query->where('created_at', '>=', $from.' 00:00:00'));
        $visible->when($period['to'] ?? null, fn ($query, $to) => $query->where('created_at', '<', (new DateTimeImmutable($to))->modify('+1 day')->format('Y-m-d 00:00:00')));
        $overdue = DealActivity::query()->whereIn('deal_id', (clone $visible)->select('id'))
            ->where('kind', 'task')->whereNull('completed_at')->where('due_at', '<', now());
        $transitions = DB::table('deal_transitions')
            ->whereIn('deal_id', (clone $visible)->select('id'))
            ->selectRaw('to_stage, COUNT(DISTINCT deal_id) AS reached')
            ->groupBy('to_stage')->pluck('reached', 'to_stage');

        $total = (clone $visible)->count();
        $previous = $total;
        $labels = PipelineController::stageLabels($request->user());
        $conversion = [];
        foreach (['new', 'qualified', 'proposal', 'won'] as $stage) {
            $reached = $stage === 'new' ? $total : (int) ($transitions[$stage] ?? 0);
            $conversion[] = ['stage' => $labels[$stage], 'count' => $reached, 'percent' => $previous ? round(100 * $reached / $previous, 1) : null];
            $previous = $reached;
        }

        $losses = (clone $visible)->where('stage', 'lost')
            ->selectRaw('loss_reason, COUNT(*) AS count')->groupBy('loss_reason')->orderByDesc('count')->get();
        $actual = (clone $visible)->where('stage', 'won')->whereNotNull('closed_at')
            ->selectRaw('substr(CAST(closed_at AS TEXT), 1, 7) AS month, SUM(amount) AS amount, COUNT(*) AS count')
            ->groupBy('month')->orderBy('month')->get();

        $events = DB::table('sales_events')->whereColumn('deal_id', 'deals.id')->selectRaw('MIN(created_at)');
        $firstReply = DB::table('inbound_replies')->join('proposals', 'proposals.id', '=', 'inbound_replies.proposal_id')
            ->whereColumn('proposals.deal_id', 'deals.id')->whereNotNull('proposals.sent_at')
            ->whereColumn('inbound_replies.received_at', '>=', 'proposals.sent_at')
            ->orderBy('inbound_replies.received_at')->orderBy('inbound_replies.id')->limit(1);
        $timing = (clone $visible)->select('id', 'title', 'created_at')
            ->selectSub((clone $events)->where('action', 'proposal.send'), 'first_response')
            ->selectSub((clone $events)->where('action', 'proposal.created'), 'first_submission')
            ->selectSub((clone $events)->where('action', 'proposal.approve'), 'first_approval')
            ->selectSub((clone $firstReply)->select('proposals.sent_at'), 'reply_sent')
            ->selectSub((clone $firstReply)->select('inbound_replies.received_at'), 'first_reply')
            ->toBase();
        $metrics = [
            'response' => ['start' => 'created_at', 'end' => 'first_response', 'label' => 'До первой отправки КП'],
            'client_reply' => ['start' => 'reply_sent', 'end' => 'first_reply', 'label' => 'До первого письма клиента'],
            'approval' => ['start' => 'first_submission', 'end' => 'first_approval', 'label' => 'До первого согласования КП'],
        ];
        $selected = $period['metric'] ?? null;
        $details = null;
        $aggregated = null;
        if (DB::getDriverName() === 'pgsql') {
            // OFFSET 0 keeps PostgreSQL from expanding the timing subqueries into every aggregate.
            $summary = DB::query()->fromSub((clone $timing)->offset(0), 'timed');
            foreach ($metrics as $key => $metric) {
                $start = $metric['start'];
                $end = $metric['end'];
                $summary->selectRaw("COUNT(*) FILTER (WHERE $end >= $start) AS {$key}_count")
                    ->selectRaw("AVG(EXTRACT(EPOCH FROM ($end - $start))) FILTER (WHERE $end >= $start) AS {$key}_seconds");
            }
            $aggregated = $summary->first();
        }
        foreach ($metrics as $key => &$metric) {
            $timed = DB::query()->fromSub($timing, 'timed')->whereNotNull($metric['start'])->whereNotNull($metric['end'])
                ->whereColumn($metric['end'], '>=', $metric['start']);
            if ($aggregated !== null) {
                $count = (int) $aggregated->{$key.'_count'};
                $minutes = $count ? round((float) $aggregated->{$key.'_seconds'} / 60, 1) : null;
            } else {
                $count = 0;
                $seconds = 0;
                foreach ((clone $timed)->select($metric['start'], $metric['end'])->cursor() as $row) {
                    $start = new DateTimeImmutable($row->{$metric['start']});
                    $end = new DateTimeImmutable($row->{$metric['end']});
                    $seconds += $end->getTimestamp() - $start->getTimestamp();
                    $seconds += ((int) $end->format('u') - (int) $start->format('u')) / 1_000_000;
                    $count++;
                }
                $minutes = $count ? round($seconds / ($count * 60), 1) : null;
            }
            $metric += ['count' => $count, 'minutes' => $minutes];
            if ($selected === $key) {
                $details = $timed->select(['id', 'title', $metric['start'].' as started_at', $metric['end'].' as ended_at'])
                    ->orderByDesc('id')->paginate(20)->withQueryString();
            }
        }
        unset($metric);
        if ($selected === 'overdue') {
            $details = (clone $overdue)->join('deals', 'deals.id', '=', 'deal_activities.deal_id')
                ->orderBy('deal_activities.due_at')->orderBy('deal_activities.id')
                ->paginate(20, ['deals.id', 'deals.title', 'deal_activities.body as description', 'deal_activities.due_at as started_at'])->withQueryString();
        }
        if ($selected === 'lost') {
            $details = (clone $visible)->where('stage', 'lost')->orderByDesc('id')
                ->paginate(20, ['id', 'title', 'loss_reason as description', 'closed_at as ended_at'])->withQueryString();
        }

        return Inertia::render('Reports', [
            'conversion' => $conversion,
            'losses' => $losses,
            'forecast' => (object) $forecast->current($visible),
            'forecastHistory' => $forecast->history($request->user(), $period['capture'] ?? null),
            'actual' => $actual,
            'period' => $period,
            'bottlenecks' => $metrics,
            'bottleneckDetails' => $details,
            'overdueCount' => (clone $overdue)->count(),
            'overdueTasks' => $overdue->with('deal:id,title')->orderBy('due_at')->orderBy('id')->limit(10)->get(),
        ]);
    }
}
