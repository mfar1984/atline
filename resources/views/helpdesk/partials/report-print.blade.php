{{-- Printed version of the Reports tab. Hidden on screen; when printing, it replaces the page.
     It is pushed to the end of <body>, which is what lets the print rule hide everything else. --}}
@php
    use App\Services\HelpdeskTimingService as Timing;

    $organization = $reportFilters['organization'] ?? null;
    $project = $reportFilters['project'] ?? null;
    $total = $reportStats['total_tickets'];
    $finished = $reportStats['resolved_tickets'] + $reportStats['closed_tickets'];
    [$responseStats, , $totalStats] = $reportTiming['durations'];
    $waiting = $reportTiming['waiting'];
    $isStaffReport = !($isClient ?? false);
    $scope = $organization->name ?? $project->name ?? 'All organizations';
    // Purple from the Atline logo; teal stays distinct from it for colour-blind readers
    $primary = '#86308f';
    $secondary = '#0d9488';
    $detailLimit = 40;
    $months = $monthlyTrend->pluck('month')->all();
    $durationTexts = fn($key) => $reportTiming['monthly']->map(fn($m) => Timing::format($m[$key]))->all();
@endphp
<style>
    #helpdeskPrint { display: none; }

    @page {
        size: A4 portrait;
        margin: 13mm 15mm 15mm;
        @bottom-left { content: "Helpdesk report"; font: 7.5pt Poppins, sans-serif; color: #666; }
        @bottom-right { content: "Page " counter(page) " of " counter(pages); font: 7.5pt Poppins, sans-serif; color: #666; }
    }

    @media print {
        html, body { background: #fff !important; height: auto !important; min-height: 0 !important; overflow: visible !important; }
        body > *:not(#helpdeskPrint) { display: none !important; }

        #helpdeskPrint { display: block; font: 400 8.5pt/1.45 Poppins, sans-serif; color: #111; }
        #helpdeskPrint * { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        #helpdeskPrint header { display: flex; justify-content: space-between; align-items: flex-end; gap: 24px; border-bottom: 2.5px solid {{ $primary }}; padding-bottom: 8px; }
        #helpdeskPrint header img { height: 36px; width: auto; }
        #helpdeskPrint h1 { font-size: 14pt; font-weight: 600; line-height: 1.3; }
        #helpdeskPrint h2 { color: {{ $primary }}; font-size: 12pt; font-weight: 600; margin: 0 0 8px; break-after: avoid; }
        #helpdeskPrint h3 { font-size: 9pt; font-weight: 600; border-bottom: 1px solid {{ $primary }}; padding-bottom: 3px; margin: 0; break-after: avoid; }
        #helpdeskPrint p { margin: 0; }
        #helpdeskPrint .muted, #helpdeskPrint .who { color: #555; font-size: 8pt; }
        #helpdeskPrint .who { margin-top: 8px; }
        #helpdeskPrint .empty { font-size: 11pt; margin: 12px 0 16px; }
        #helpdeskPrint .figures { display: grid; grid-template-columns: repeat(4, minmax(0, 1fr)); margin: 14px 0 20px; padding: 12px 0; background: #f8f3f9; border-radius: 6px; }
        #helpdeskPrint .figures div { padding: 0 14px; }
        #helpdeskPrint .figures div + div { border-left: 1px solid #dccbe0; }
        #helpdeskPrint .figures span, #helpdeskPrint .figures small { display: block; font-size: 7.5pt; color: #555; }
        #helpdeskPrint .figures strong { display: block; font-size: 17pt; font-weight: 600; line-height: 1.4; white-space: nowrap; }
        #helpdeskPrint b { font-weight: 600; }
        #helpdeskPrint section { break-inside: avoid; margin-bottom: 15px; }
        #helpdeskPrint section.flow { break-inside: auto; }
        #helpdeskPrint .pair { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); column-gap: 28px; }
        #helpdeskPrint .new-page { break-before: page; }
        #helpdeskPrint svg { display: block; margin-top: 4px; }
        #helpdeskPrint svg text { font-family: Poppins, sans-serif; }
        #helpdeskPrint .legend { display: flex; gap: 16px; font-size: 7.5pt; color: #555; margin-top: 6px; }
        #helpdeskPrint .legend b { display: inline-block; width: 8px; height: 8px; border-radius: 2px; margin-right: 5px; }
        /* !important: paper is narrow enough to trigger the layout's mobile table rules */
        #helpdeskPrint table { display: table !important; width: 100% !important; min-width: 0 !important; border-collapse: collapse; }
        #helpdeskPrint thead { display: table-header-group; }
        #helpdeskPrint tr { break-inside: avoid; }
        #helpdeskPrint th { text-align: left; font-weight: 400; font-size: 7.5pt !important; color: #555; padding: 4px 8px 4px 0 !important; border-bottom: 1px solid #bbb; vertical-align: bottom; }
        #helpdeskPrint td { font-size: 8.5pt !important; padding: 3.5px 8px 3.5px 0 !important; border-bottom: 1px solid #ddd; vertical-align: top; }
        #helpdeskPrint .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
        #helpdeskPrint th:last-child, #helpdeskPrint td:last-child { padding-right: 0 !important; }
        #helpdeskPrint .nowrap { white-space: nowrap; }
        #helpdeskPrint .ledger .name { width: 42%; }
        #helpdeskPrint .ledger .bar { vertical-align: middle; }
        #helpdeskPrint .ledger .bar i { display: block; height: 6px; background: {{ $primary }}; border-radius: 0 3px 3px 0; }
        #helpdeskPrint .ledger .num { width: 30px; }
        #helpdeskPrint .ledger .pct { width: 36px; color: #555; }
        #helpdeskPrint .detail td { font-size: 7.25pt !important; }
        #helpdeskPrint .note { color: #555; font-size: 7.5pt; margin-top: 5px; }
    }
</style>

<div id="helpdeskPrint" data-file-name="Helpdesk Report - {{ $scope }} - {{ now()->format('Y-m-d') }}">
    <header>
        <h1>Helpdesk report: {{ $scope }}</h1>
        <img src="{{ \App\Models\SystemSetting::logoPath() }}" alt="{{ \App\Models\SystemSetting::companyName() }}">
    </header>
    <p class="who">{{ $project ? 'Project: ' . $project->name : 'All projects' }}. Generated {{ now()->format('d M Y, H:i') }} by {{ auth()->user()->name }}.</p>

    @if($total)
    <div class="figures">
        <div>
            <span>Total tickets</span>
            <strong>{{ $total }}</strong>
            <small>{{ $total - $finished }} still active</small>
        </div>
        <div>
            <span>Resolved or closed</span>
            <strong>{{ $finished }}</strong>
            <small>{{ round($finished / $total * 100) }}% of all tickets</small>
        </div>
        <div>
            <span>Average first response</span>
            <strong>{{ Timing::format($responseStats['average']) }}</strong>
            <small>{{ $waiting->count() ? $waiting->count() . ' waiting for a first reply' : 'Created to first staff reply' }}</small>
        </div>
        <div>
            <span>Average resolution</span>
            <strong>{{ Timing::format($totalStats['average']) }}</strong>
            <small>Created to resolved</small>
        </div>
    </div>
    @else
    <p class="empty">No tickets match this report.</p>
    @endif

    <div class="pair">
        @include('helpdesk.partials.report-print.ledger', ['title' => 'Status', 'rows' => $ticketsByStatus])
        @include('helpdesk.partials.report-print.ledger', ['title' => 'Priority', 'rows' => $ticketsByPriority])
    </div>

    <section>
        <h3>Tickets created and resolved, last 6 months</h3>
        @include('helpdesk.partials.report-print.columns', [
            'title' => 'Tickets created and resolved per month',
            'labels' => $months,
            'series' => [
                ['name' => 'Created', 'color' => $primary, 'values' => $monthlyTrend->pluck('created')->all()],
                ['name' => 'Resolved', 'color' => $secondary, 'values' => $monthlyTrend->pluck('resolved')->all()],
            ],
        ])
    </section>

    @if($isStaffReport)
    <section>
        <h3>Replies, last 6 months</h3>
        @include('helpdesk.partials.report-print.columns', [
            'title' => 'Staff and client replies per month',
            'labels' => $months,
            'height' => 125,
            'series' => [
                ['name' => 'Staff', 'color' => $primary, 'values' => $replyComparison->pluck('staff')->all()],
                ['name' => 'Client', 'color' => $secondary, 'values' => $replyComparison->pluck('client')->all()],
            ],
        ])
    </section>
    @endif

    <div class="pair">
        @include('helpdesk.partials.report-print.ledger', ['title' => 'Category', 'rows' => $ticketsByCategory])
        @if($isStaffReport && !$organization && !$project)
        @include('helpdesk.partials.report-print.ledger', ['title' => 'Organizations with the most tickets', 'rows' => $topClientsByTickets])
        @endif
    </div>

    @if($total)
    <div class="new-page">
        <h2>Response and resolution time</h2>

        <section>
            <h3>Overview</h3>
            <table>
                <thead><tr><th>Measure</th><th class="num">Tickets</th><th class="num">Average</th><th class="num">Median</th><th class="num">Fastest</th><th class="num">Slowest</th></tr></thead>
                <tbody>
                    @foreach($reportTiming['durations'] as $row)
                    <tr>
                        <td><b>{{ $row['name'] }}</b> <span class="muted">{{ $row['note'] }}</span></td>
                        <td class="num">{{ $row['count'] }}</td>
                        <td class="num"><b>{{ Timing::format($row['average']) }}</b></td>
                        <td class="num">{{ Timing::format($row['median']) }}</td>
                        <td class="num">{{ Timing::format($row['fastest']) }}</td>
                        <td class="num">{{ Timing::format($row['slowest']) }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
            <p class="note">Times run around the clock, including nights, weekends and public holidays. The median is the middle ticket, so one very slow ticket does not distort it.</p>
        </section>

        <section>
            <h3>Average first response, by month created</h3>
            @include('helpdesk.partials.report-print.columns', [
                'title' => 'Average first response per month',
                'labels' => $reportTiming['monthly']->pluck('month')->all(),
                'height' => 130,
                'series' => [['name' => 'First response', 'color' => $primary, 'values' => $reportTiming['monthly']->pluck('response')->all(), 'texts' => $durationTexts('response')]],
            ])
        </section>

        <section>
            <h3>Average total resolution, by month created</h3>
            @include('helpdesk.partials.report-print.columns', [
                'title' => 'Average total resolution per month',
                'labels' => $reportTiming['monthly']->pluck('month')->all(),
                'height' => 130,
                'series' => [['name' => 'Total resolution', 'color' => $secondary, 'values' => $reportTiming['monthly']->pluck('total')->all(), 'texts' => $durationTexts('total')]],
            ])
        </section>

        @if($isStaffReport)
        <section>
            <h3>How quickly staff first reply</h3>
            @include('helpdesk.partials.report-print.columns', [
                'title' => 'Tickets by first response time',
                'labels' => $responseTimeDistribution->pluck('range')->all(),
                'height' => 110,
                'series' => [['name' => 'Tickets', 'color' => $primary, 'values' => $responseTimeDistribution->pluck('count')->all()]],
            ])
        </section>
        @endif

        <div class="pair">
            @foreach(['By priority' => 'by_priority', 'By category' => 'by_category'] as $title => $key)
            <section>
                <h3>{{ $title }}</h3>
                <table>
                    <thead><tr><th></th><th class="num">First response</th><th class="num">Total resolution</th></tr></thead>
                    <tbody>
                        @forelse($reportTiming[$key] as $row)
                        <tr><td>{{ $row['name'] }}</td><td class="num">{{ Timing::format($row['response']) }}</td><td class="num">{{ Timing::format($row['total']) }}</td></tr>
                        @empty
                        <tr><td class="muted" colspan="3">No data</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </section>
            @endforeach
        </div>
    </div>

    {{-- A short list fits under the previous section instead of leaving a page nearly empty --}}
    <div @class(['new-page' => $timedTickets->count() + $waiting->count() > 6])>
        @if($waiting->count())
        <section>
            <h3>Waiting for a first reply</h3>
            <table class="detail">
                <thead><tr><th>Ticket</th><th>Subject</th><th>Priority</th><th class="num">Created</th><th class="num">Waiting</th></tr></thead>
                <tbody>
                    @foreach($waiting->take(10) as $ticket)
                    <tr>
                        <td class="nowrap">{{ $ticket->ticket_number }}</td>
                        <td>{{ Str::limit($ticket->subject, 70) }}</td>
                        <td>{{ $ticket->ticketPriority->name ?? '-' }}</td>
                        <td class="num">{{ $ticket->created_at->format('d M Y, H:i') }}</td>
                        <td class="num"><b>{{ Timing::format($ticket->waiting_minutes) }}</b></td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
            @if($waiting->count() > 10)<p class="note">Showing the 10 longest waits of {{ $waiting->count() }}.</p>@endif
        </section>
        @endif

        <section class="flow">
            <h3>Ticket details</h3>
            <table class="detail">
                <thead><tr><th>Ticket</th><th>Subject</th><th>Priority</th><th>Status</th><th class="num">Created</th><th class="num">First response</th><th class="num">Total resolution</th></tr></thead>
                <tbody>
                    @foreach($timedTickets->take($detailLimit) as $ticket)
                    <tr>
                        <td class="nowrap">{{ $ticket->ticket_number }}</td>
                        <td>{{ Str::limit($ticket->subject, 60) }}</td>
                        <td>{{ $ticket->ticketPriority->name ?? '-' }}</td>
                        <td class="nowrap">{{ $ticket->ticketStatus->name ?? ucfirst(str_replace('_', ' ', $ticket->status)) }}</td>
                        <td class="num">{{ $ticket->created_at->format('d M Y, H:i') }}</td>
                        <td class="num">{{ Timing::format($ticket->response_minutes) }}</td>
                        <td class="num">{{ Timing::format($ticket->total_minutes) }}</td>
                    </tr>
                    @endforeach
                </tbody>
            </table>
            @if($timedTickets->count() > $detailLimit)<p class="note">Showing the latest {{ $detailLimit }} of {{ $timedTickets->count() }} tickets.</p>@endif
        </section>
    </div>
    @endif
</div>
