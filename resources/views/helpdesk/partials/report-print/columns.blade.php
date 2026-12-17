{{-- Grouped columns as plain SVG, so they print sharply without Chart.js.
     $series: [['name', 'color', 'values' => [], 'texts' => []], ...] --}}
@php
    $width = 640;
    $height = $height ?? 150;
    $base = $height - 20;
    $top = 16;
    $max = collect($series)->flatMap(fn($s) => $s['values'])->max() ?: 1;
    $slot = $width / max(count($labels), 1);
    $bar = 22;
    // Long labels such as "1d 3h 20m" need columns further apart than plain counts do
    $gap = $gap ?? 2;
    $group = count($series) * $bar + (count($series) - 1) * $gap;
@endphp
@if(count($series) > 1)
<p class="legend">@foreach($series as $s)<span><b style="background: {{ $s['color'] }}"></b>{{ $s['name'] }}</span>@endforeach</p>
@endif
<svg viewBox="0 0 {{ $width }} {{ $height }}" width="100%" role="img" aria-label="{{ $title }}">
    @foreach($labels as $i => $label)
        @foreach($series as $j => $s)
        @php
            $value = $s['values'][$i] ?? 0;
            $barHeight = $value / $max * ($base - $top);
            $x = round($slot * $i + ($slot - $group) / 2 + $j * ($bar + $gap), 1);
            $y = round($base - $barHeight, 1);
            $r = min(3, $barHeight);
        @endphp
        @if($value)
        <path d="M{{ $x }} {{ $base }}V{{ $y + $r }}Q{{ $x }} {{ $y }} {{ $x + $r }} {{ $y }}H{{ $x + $bar - $r }}Q{{ $x + $bar }} {{ $y }} {{ $x + $bar }} {{ $y + $r }}V{{ $base }}Z" fill="{{ $s['color'] }}"/>
        @endif
        <text x="{{ $x + $bar / 2 }}" y="{{ $y - 4 }}" text-anchor="middle" font-size="10" fill="#111">{{ $s['texts'][$i] ?? $value }}</text>
        @endforeach
        <text x="{{ $slot * $i + $slot / 2 }}" y="{{ $height - 5 }}" text-anchor="middle" font-size="10" fill="#555">{{ $label }}</text>
    @endforeach
    <path d="M0 {{ $base }}H{{ $width }}" stroke="#999" stroke-width="1"/>
</svg>
