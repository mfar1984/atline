<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use App\Models\TicketStatus;
use Illuminate\Console\Command;

/**
 * Repairs tickets assigned before the assign action kept status_id in step:
 * their status says in_progress while status_id still points elsewhere.
 */
class SyncAssignedTicketStatus extends Command
{
    protected $signature = 'helpdesk:sync-assigned-status {--apply : Save the changes instead of only listing them}';

    protected $description = 'Fix assigned tickets whose status_id was not moved to In Progress';

    public function handle(): int
    {
        $inProgress = TicketStatus::where('name', 'In Progress')->first();

        if (!$inProgress) {
            $this->error('No ticket status named "In Progress" was found. Nothing was changed.');
            return self::FAILURE;
        }

        $tickets = Ticket::with('ticketStatus')
            ->where('status', 'in_progress')
            ->where(fn($q) => $q->whereNull('status_id')->orWhere('status_id', '!=', $inProgress->id))
            ->orderBy('id')
            ->get();

        if ($tickets->isEmpty()) {
            $this->info('No tickets need fixing.');
            return self::SUCCESS;
        }

        $this->table(['Ticket', 'Shown as', 'Will become'], $tickets->map(fn($ticket) => [
            $ticket->ticket_number,
            $ticket->ticketStatus->name ?? '-',
            $inProgress->name,
        ]));

        if (!$this->option('apply')) {
            $this->warn("{$tickets->count()} ticket(s) need fixing. Nothing was changed. Run again with --apply to save.");
            return self::SUCCESS;
        }

        // toBase() leaves updated_at alone: this is a repair, not ticket activity
        $updated = Ticket::whereIn('id', $tickets->pluck('id'))->toBase()->update(['status_id' => $inProgress->id]);
        $this->info("{$updated} ticket(s) fixed.");

        return self::SUCCESS;
    }
}
