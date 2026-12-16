@php
    $dirLabel = ['rosnie' => '↑ rośnie', 'stabilny' => '→ stabilny', 'sezonowy' => '☀ sezonowy'];
@endphp
<!DOCTYPE html>
<html lang="pl"><head><meta charset="utf-8"></head>
<body style="margin:0;background:#f4f5f7;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#1d2330">
<div style="max-width:680px;margin:0 auto;padding:24px">
    <h1 style="font-size:22px;margin:0 0 4px">Trendy zakupowe NELHOME</h1>
    <p style="color:#667085;margin:0 0 18px">{{ $report->created_at->setTimezone('Europe/Warsaw')->locale('pl')->isoFormat('dddd, D MMMM YYYY, HH:mm') }}</p>
    @if($report->summary)
        <div style="background:#fff;border-radius:10px;padding:16px 18px;margin-bottom:16px;font-size:15px;line-height:1.5">{{ $report->summary }}</div>
    @endif
    @foreach($report->topics as $topic)
        <div style="background:#fff;border-radius:10px;padding:14px 18px;margin-bottom:12px">
            <div style="font-size:16px;font-weight:700">{{ $loop->iteration }}. {{ $topic->name }}</div>
            <div style="font-size:12px;color:#667085;margin:2px 0 6px">{{ $dirLabel[$topic->direction] ?? $topic->direction }}{{ $topic->basis === 'opinia_ai' ? ' · opinia AI' : ' · z danych' }}
                · pasujących produktów: {{ count($topic->products ?? []) }}</div>
            @if($topic->why)<div style="font-size:14px;line-height:1.45">{{ $topic->why }}</div>@endif
            @foreach(array_slice($topic->products ?? [], 0, 3) as $p)
                <div style="font-size:13px;color:#344054;margin-top:4px">• {{ $p['title'] }} — {{ number_format($p['price'], 2, ',', ' ') }} zł</div>
            @endforeach
        </div>
    @endforeach
    <p style="text-align:center;margin:22px 0">
        <a href="{{ route('trends.index', ['raport' => $report->id]) }}" style="background:#4f8cff;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Otwórz raport i wybierz produkty</a>
    </p>
    <p style="color:#98a2b3;font-size:12px;text-align:center">Raport z tools.kalame.pl. Nic nie zostało dodane do sklepu — produkty wybierasz w panelu.</p>
</div>
</body></html>
