<!DOCTYPE html>
<html lang="pl"><head><meta charset="utf-8"></head>
<body style="margin:0;background:#f4f5f7;font-family:-apple-system,Segoe UI,Roboto,Arial,sans-serif;color:#1d2330">
<div style="max-width:620px;margin:0 auto;padding:24px">
    <h1 style="font-size:22px;margin:0 0 4px">
        @if($kind === 'soon') Za chwilę mija godzina posta @else Posty na dziś czekają na Twoje „Zatwierdź” @endif
    </h1>
    <p style="color:#667085;margin:0 0 18px">Niezatwierdzony post nie wyjdzie na Facebooka ani Instagram.</p>
    @foreach($posts as $post)
        <div style="background:#fff;border-radius:10px;padding:14px;margin-bottom:12px">
            <table role="presentation" cellpadding="0" cellspacing="0" style="width:100%"><tr>
                <td style="width:120px;vertical-align:top">
                    @if($post->imageUrl())<img src="{{ $post->imageUrl() }}" width="108" style="border-radius:6px;display:block" alt="">@endif
                </td>
                <td style="vertical-align:top;padding-left:12px">
                    <div style="font-weight:700;font-size:16px">{{ $post->scheduled_for?->setTimezone('Europe/Warsaw')->format('H:i') }}</div>
                    <div style="margin:4px 0">{{ $post->title }}</div>
                    <div style="color:#667085;font-size:14px">{{ number_format((float) $post->price, 2, ',', ' ') }} zł</div>
                </td>
            </tr></table>
        </div>
    @endforeach
    <p style="text-align:center;margin:22px 0">
        <a href="{{ route('social.index') }}" style="background:#092b50;color:#fff;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:600">Otwórz posty i zatwierdź</a>
    </p>
    <p style="color:#98a2b3;font-size:12px;text-align:center">Przypomnienie z tools.kalame.pl. Wyłączysz je w zakładce Social → Ustawienia agenta.</p>
</div>
</body></html>
