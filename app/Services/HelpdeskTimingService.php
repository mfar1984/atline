<?php

namespace App\Services;

use App\Models\TicketReply;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Response and resolution times for the helpdesk reports.
 *
 * All durations are minutes of calendar time: nights, weekends and holidays count.
 */
class HelpdeskTimingService
{
    /**
     * Limit a reply query to staff. Anyone without the Client role is staff,
     * which is the same rule as ProjectAccess::isStaff().
     */
    public static function staffReplies($query)
    {
        return $query->whereHas('user', fn($q) => $q->whereDoesntHave('role', fn($r) => $r->where('name', 'Client')));
    }

    public static function clientReplies($query)
    {
        return $query->whereHas('user', fn($q) => $q->whereHas('role', fn($r) => $r->where('name', 'Client')));
    }

    /**
     * Every ticket in the query, newest first, with its durations:
     *
     * - response_minutes: created to first staff reply. Internal notes are not a reply.
     * - handling_minutes: first reply to resolved
     * - total_minutes: created to resolved
     * - waiting_minutes: created to now, only while nobody from staff has replied
     *
     * A duration is null when the ticket has not reached that point.
     */
    public function tickets($baseQuery): Collection
    {
        $firstStaffReplies = self::staffReplies(
            TicketReply::whereIn('ticket_id', (clone $baseQuery)->select('tickets.id'))
        )
            ->where('is_internal_note', false)
            ->groupBy('ticket_id')
            ->selectRaw('ticket_id, MIN(created_at) as first_reply_at')
            ->toBase()
            ->pluck('first_reply_at', 'ticket_id');

        $now = now();

        return (clone $baseQuery)
            ->select(['id', 'ticket_number', 'subject', 'status', 'status_id', 'priority_id', 'category_id', 'created_at', 'resolved_at'])
            ->with(['ticketStatus', 'ticketPriority', 'ticketCategory'])
            ->withMin('replies', 'created_at')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->each(function ($ticket) use ($firstStaffReplies, $now) {
                $staffReplyAt = $firstStaffReplies[$ticket->id] ?? null;
                $isFinished = $ticket->resolved_at || in_array($ticket->status, ['resolved', 'closed'], true);

                $ticket->response_minutes = $this->minutes($ticket->created_at, $staffReplyAt);
                $ticket->handling_minutes = $this->minutes($ticket->replies_min_created_at, $ticket->resolved_at);
                $ticket->total_minutes = $this->minutes($ticket->created_at, $ticket->resolved_at);
                $ticket->waiting_minutes = !$staffReplyAt && !$isFinished
                    ? $this->minutes($ticket->created_at, $now)
                    : null;
            });
    }

    /**
     * Figures for the printed report that the screen does not show.
     */
    public function summarize(Collection $tickets): array
    {
        $group = fn(string $relation) => $tickets
            ->filter(fn($t) => $t->$relation)
            ->groupBy(fn($t) => $t->$relation->id)
            ->sortBy(fn($rows) => $rows->first()->$relation->sort_order ?? 0)
            ->map(fn($rows) => [
                'name' => $rows->first()->$relation->name,
                'count' => $rows->count(),
                'response' => $rows->avg('response_minutes'),
                'total' => $rows->avg('total_minutes'),
            ])
            ->values();

        return [
            'durations' => [
                ['name' => 'First response', 'note' => 'Created to first staff reply'] + $this->spread($tickets->pluck('response_minutes')),
                ['name' => 'Handling', 'note' => 'First reply to resolved'] + $this->spread($tickets->pluck('handling_minutes')),
                ['name' => 'Total resolution', 'note' => 'Created to resolved'] + $this->spread($tickets->pluck('total_minutes')),
            ],
            'by_priority' => $group('ticketPriority'),
            'by_category' => $group('ticketCategory'),
            'monthly' => collect(range(5, 0))->map(function ($i) use ($tickets) {
                $month = now()->startOfMonth()->subMonths($i);
                $rows = $tickets->filter(fn($t) => $t->created_at->isSameMonth($month));

                return [
                    'month' => $month->format('M'),
                    'response' => $rows->avg('response_minutes'),
                    'total' => $rows->avg('total_minutes'),
                ];
            }),
            'waiting' => $tickets->whereNotNull('waiting_minutes')->sortByDesc('waiting_minutes')->values(),
        ];
    }

    /**
     * Minutes as days, hours and minutes, e.g. "1d 3h 20m". Zero parts are left out.
     */
    public static function format($minutes, string $empty = '-'): string
    {
        if ($minutes === null) {
            return $empty;
        }
        if ($minutes < 1) {
            return '< 1m';
        }

        $minutes = (int) round($minutes);
        $parts = array_filter([
            'd' => intdiv($minutes, 1440),
            'h' => intdiv($minutes % 1440, 60),
            'm' => $minutes % 60,
        ]);

        return implode(' ', array_map(fn($value, $unit) => $value . $unit, $parts, array_keys($parts)));
    }

    private function spread(Collection $minutes): array
    {
        $minutes = $minutes->reject(fn($m) => $m === null);

        return [
            'count' => $minutes->count(),
            'average' => $minutes->avg(),
            'median' => $minutes->median(),
            'fastest' => $minutes->min(),
            'slowest' => $minutes->max(),
        ];
    }

    private function minutes($from, $to): ?float
    {
        if (!$from || !$to) {
            return null;
        }

        return max(0, Carbon::parse($from)->diffInMinutes(Carbon::parse($to)));
    }
}
