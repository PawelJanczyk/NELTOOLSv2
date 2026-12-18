@php
    $s = $report->summary ?? [];
    $items = $report->items ?? [];
    $labels = \App\Models\DropxlReport::RESULTS;
    $problems = array_values(array_filter($items, fn ($i) => in_array($i['result'] ?? '', ['failed', 'skipped', 'warn'], true)));
@endphp
<!DOCTYPE html>
<html lang="pl"><head><meta charset="utf-8"></head>
<body style="margin:0;background:#f4f5f7;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#1d2330">
<div style="max-width:680px;margin:0 auto;padding:24px">
    <h1 style="font-size:22px;margin:0 0 4px">Import DropXL zakończony</h1>
    <p style="color:#667085;margin:0 0 18px">{{ ($report->finished_at ?? $report->created_at)->setTimezone('Europe/Warsaw')->format('d.m.Y H:i') }}
        @if(($report->state ?? '') !== 'completed') · <strong>przerwany ({{ $report->state }})</strong>@endif</p>
    <div style="background:#fff;border-radius:10px;padding:16px 18px;margin-bottom:16px;font-size:16px;line-height:1.7">
        ✓ Dodano do sklepu: <strong>{{ (int) ($s['created'] ?? 0) }}</strong><br>
        Pominięto: <strong>{{ (int) ($s['skipped'] ?? 0) }}</strong><br>
        ✗ Błędy: <strong>{{ (int) ($s['failed'] ?? 0) }}</strong>
    </div>
    @if($problems)
        <div style="background:#fff;border-radius:10px;padding:14px 18px;margin-bottom:16px">
            <div style="font-weight:700;margin-bottom:6px">Pominięte i błędy (pierwsze {{ min(30, count($problems)) }})</div>
            @foreach(array_slice($problems, 0, 30) as $i)
                <div style="font-size:13px;margin:3px 0">{{ $labels[$i['result']] ?? $i['result'] }} — {{ $i['title'] ?? $i['sku'] ?? '' }}@if(! empty($i['message'])): <span style="color:#667085">{{ $i['message'] }}</span>@endif</div>
            @endforeach
        </div>
    @endif
    <p style="text-align:center;margin:22px 0">
        <a href="{{ route('dropxl.report', $report) }}" style="background:#4f8cff;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Otwórz pełny raport</a>
    </p>
    <p style="color:#98a2b3;font-size:12px;text-align:center">Raport z tools.kalame.pl. Wyłączysz go w Ustawienia → Poczta.</p>
</div>
</body></html>
