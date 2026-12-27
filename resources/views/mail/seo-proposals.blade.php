<!DOCTYPE html>
<html lang="pl"><head><meta charset="utf-8"></head>
<body style="margin:0;background:#f4f5f7;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#1d2330">
<div style="max-width:620px;margin:0 auto;padding:24px">
    <h1 style="font-size:22px;margin:0 0 4px">Propozycje SEO czekają na Twoją decyzję</h1>
    <p style="color:#667085;margin:0 0 18px">W sklepie nic się nie zmieni, dopóki ich nie zatwierdzisz.</p>
    @foreach($proposals as $p)
        <div style="background:#fff;border-radius:10px;padding:14px 18px;margin-bottom:12px">
            <div style="font-weight:700">{{ $p->product_title }}</div>
            @if(isset($p->after['title']))<div style="margin-top:4px">Nowy tytuł: {{ $p->after['title'] }}</div>@endif
            <div style="color:#667085;font-size:13px;margin-top:4px">{{ collect($p->issues)->keys()->map(fn ($k) => \App\Services\Seo\SeoAuditor::LABELS[$k] ?? $k)->implode(' · ') }}</div>
        </div>
    @endforeach
    <p style="text-align:center;margin:22px 0">
        <a href="{{ route('seo.index') }}" style="background:#092b50;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Zobacz i zatwierdź</a>
    </p>
    <p style="color:#98a2b3;font-size:12px;text-align:center">Wiadomość z tools.kalame.pl. Wyłączysz ją w zakładce SEO → Ustawienia agenta.</p>
</div>
</body></html>
