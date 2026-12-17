{{-- Rows of name + count, with a bar scaled to the largest row --}}
@php
    $sum = collect($rows)->sum('count');
    $largest = collect($rows)->max('count') ?: 1;
@endphp
<section>
    <h3>{{ $title }}</h3>
    <table class="ledger">
        @forelse($rows as $row)
        @php $share = $sum ? $row['count'] / $sum * 100 : 0; @endphp
        <tr>
            <td class="name">{{ $row['name'] }}</td>
            <td class="bar">@if($row['count'])<i style="width: {{ round($row['count'] / $largest * 100, 1) }}%"></i>@endif</td>
            <td class="num"><b>{{ $row['count'] }}</b></td>
            <td class="num pct">{{ round($share) }}%</td>
        </tr>
        @empty
        <tr><td class="muted">No data</td></tr>
        @endforelse
    </table>
</section>
