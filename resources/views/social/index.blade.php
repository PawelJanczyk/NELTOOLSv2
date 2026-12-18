@extends('layouts.app')
@section('title', 'Posty Facebook i Instagram')
@section('content')
@php
    $badge = ['pending' => 'missing_from_csv', 'approved' => 'existing', 'published' => 'existing', 'skipped' => 'no_stock',
        'expired' => 'no_stock', 'failed' => 'invalid', 'replaced' => 'no_stock'];
@endphp
<style>
    .so-post { display: grid; grid-template-columns: 340px 1fr; gap: 22px; }
    @media (max-width: 900px) { .so-post { grid-template-columns: 1fr; } }
    .so-post img { width: 100%; border-radius: 10px; border: 1px solid var(--border); display: block; }
    .so-post textarea { width: 100%; min-height: 190px; background: var(--panel2); border: 1px solid var(--border); color: var(--text);
        border-radius: 8px; padding: 10px 12px; font: 14px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
    .so-meta { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin-bottom: 10px; }
    .so-time { font-size: 22px; font-weight: 700; }
    .so-preview { background: var(--panel2); border: 1px solid var(--border); border-radius: 8px; padding: 10px 12px; white-space: pre-wrap; font-size: 13px; }
    details summary { cursor: pointer; color: var(--muted); font-size: 13px; margin-top: 10px; }
    .so-hist img { width: 56px; height: 70px; object-fit: cover; border-radius: 4px; }
</style>

<h1>Posty na Facebooka i Instagram</h1>
<p class="sub">Agent codziennie o {{ $settings->prepare_time }} wybiera produkty i przygotowuje posty na {{ implode(', ', $settings->times()) }} (czas polski):
    grafikę ze zdjęciem produktu, opis i zachętę do zakupu.
    @if($settings->require_approval) Każdy post czeka na Twoje „Zatwierdź”. @else Posty są zatwierdzane automatycznie. @endif</p>

@if(! $settings->metaConnected())
    <div class="banner-dry">Facebook i Instagram nie są jeszcze podłączone — posty są tylko przygotowywane. <a href="#meta">Podłącz konto Meta</a>.</div>
@elseif(! $settings->publish_enabled)
    <div class="banner-dry">Połączono z Meta, ale automatyczna publikacja jest wyłączona — zatwierdzone posty nie wyjdą same. Możesz użyć „Opublikuj teraz” albo włączyć automat <a href="#meta">niżej</a>.</div>
@else
    <div class="banner-live">Automatyczna publikacja WŁĄCZONA: zatwierdzone posty wychodzą o swoich godzinach na
        {{ collect([$settings->publish_facebook ? 'Facebooka ('.$settings->meta_page_name.')' : null, $settings->publish_instagram && $settings->ig_username ? 'Instagram (@'.$settings->ig_username.')' : null])->filter()->implode(' i ') }}.</div>
@endif

@if(! $gd)<div class="flash err">Serwer nie ma biblioteki GD z czcionkami — agent nie zrobi grafik. Napisz do Claude.</div>@endif
@if(! $ai)<div class="flash err">Brak klucza OpenAI (OPENAI_API_KEY) — agent nie napisze treści postów.</div>@endif
@if(! $schedulerOk)<div class="flash err">Harmonogram na serwerze nie odpowiada od ponad 10 minut — automatyczne przygotowanie postów nie ruszy.</div>@endif
@if($settings->last_error)<div class="flash err">Ostatnie przygotowanie postów: {!! nl2br(e($settings->last_error)) !!}</div>@endif

<div class="panel">
    <div class="row-actions">
        @if($settings->prepare_requested_at)
            <span class="btn secondary" id="so-pending"><span class="spin"></span> Przygotowuję posty… (ok. 1–2 min)</span>
        @else
            <form method="POST" action="{{ route('social.prepare') }}">@csrf
                <button class="btn" type="submit">Przygotuj posty teraz</button>
            </form>
        @endif
        <span class="muted">Brakujące posty na dziś (jeśli godziny minęły — i tak zrobi podgląd) + nowe grafiki w ramkach dla postów w starym wyglądzie. Koszt AI w tym miesiącu: {{ number_format($monthCost, 2, ',', ' ') }} zł.</span>
    </div>
</div>

<h2>Dzisiaj i następne</h2>
@forelse($today as $post)
    <div class="panel" id="post-{{ $post->id }}">
        <div class="so-post">
            <div>
                @if($post->imageUrl())<a href="{{ $post->imageUrl() }}" target="_blank"><img src="{{ $post->imageUrl() }}" alt=""></a>@endif
            </div>
            <div>
                <div class="so-meta">
                    <span class="so-time">{{ $post->scheduled_for?->setTimezone($tz)->format('d.m H:i') }}</span>
                    <span class="badge {{ $badge[$post->status] ?? 'new' }}">{{ $post->label() }}</span>
                    <span class="badge new">{{ number_format($post->price, 2, ',', ' ') }} zł</span>
                    <span class="badge new">stan {{ $post->stock }}</span>
                    @if($post->facebook_post_id)<span class="badge existing">Facebook ✓</span>@endif
                    @if($post->instagram_media_id)<span class="badge existing">Instagram ✓</span>@endif
                    @if($post->markup_percent !== null)<span class="badge new">narzut {{ $post->markup_percent }}%</span>@endif
                </div>
                <div style="margin-bottom:6px"><a href="{{ $post->productUrl('panel', $settings) }}" target="_blank">{{ $post->title }}</a></div>
                <div class="muted" style="font-size:13px;margin-bottom:12px">Dlaczego ten produkt: {{ $post->reason }}</div>
                @if($post->error_message)<div class="flash err">{{ $post->error_message }}</div>@endif
                @if($post->status === 'approved' && ! $post->facebook_post_id && ! $post->instagram_media_id)
                    <div class="muted" style="font-size:13px;margin-bottom:12px">
                        @if($canPublish && $settings->publish_enabled && $post->scheduled_for && $post->scheduled_for->isPast())
                            <span style="color:#e5a54b">⚠ Godzina minęła, a post jeszcze nie wyszedł.
                            @if(! $schedulerOk) Harmonogram (cron) na serwerze nie działa — automat nic nie robi. @endif
                            @if($publishLast) Ostatnie sprawdzenie {{ \Illuminate\Support\Carbon::createFromTimestamp($publishLast['at'])->setTimezone($tz)->format('H:i') }}: {{ $publishLast['msg'] }} @endif
                            Możesz kliknąć „Opublikuj teraz”.</span>
                        @elseif($canPublish && $settings->publish_enabled)
                            ✅ Wyjdzie automatycznie o {{ $post->scheduled_for?->setTimezone($tz)->format('H:i') }}. Jeśli się rozmyślisz — „Cofnij zatwierdzenie”.
                        @else
                            ⏸ Zatwierdzony, ale automatyczna publikacja jest wyłączona — sam nie wyjdzie (możesz użyć „Opublikuj teraz”).
                        @endif
                    </div>
                @endif

                @if(in_array($post->status, ['pending', 'approved', 'failed'], true) && ! $post->facebook_post_id && ! $post->instagram_media_id)
                    <form method="POST" action="{{ route('social.update', $post) }}">@csrf
                        <label>Treść posta (cena i dostawa wstawione automatycznie — możesz poprawić)</label>
                        <textarea name="caption">{{ $post->caption }}</textarea>
                        <div class="field" style="margin-top:8px"><label>Hasztagi</label>
                            <input type="text" name="hashtags" value="{{ $post->hashtags }}"></div>
                        <div class="row-actions">
                            <button class="btn secondary" type="submit">Zapisz zmiany w treści</button>
                        </div>
                    </form>
                    <div class="row-actions" style="margin-top:12px">
                        @if($post->status !== 'approved')
                            <form method="POST" action="{{ route('social.approve', $post) }}">@csrf<button class="btn" type="submit">Zatwierdź</button></form>
                        @else
                            <form method="POST" action="{{ route('social.unapprove', $post) }}">@csrf<button class="btn secondary" type="submit">Cofnij zatwierdzenie</button></form>
                        @endif
                        @if($canPublish)
                            <form method="POST" action="{{ route('social.publish', $post) }}" onsubmit="return confirm('Opublikować ten post teraz na Facebooku i Instagramie?')">@csrf
                                <button class="btn secondary" type="submit">Opublikuj teraz</button></form>
                        @endif
                        <form method="POST" action="{{ route('social.rewrite', $post) }}">@csrf<button class="btn secondary" type="submit">Napisz treść od nowa</button></form>
                        <form method="POST" action="{{ route('social.replace', $post) }}">@csrf<button class="btn secondary" type="submit">Inny produkt</button></form>
                        <form method="POST" action="{{ route('social.reframe', $post) }}">@csrf<button class="btn secondary" type="submit">Inna ramka</button></form>
                        <form method="POST" action="{{ route('social.skip', $post) }}">@csrf<button class="btn ghost" type="submit">Pomiń</button></form>
                    </div>
                @else
                    <div class="so-preview">{{ $post->caption }}</div>
                    @if($post->status === 'failed' && $canPublish)
                        <form method="POST" action="{{ route('social.publish', $post) }}" style="margin-top:10px">@csrf
                            <button class="btn" type="submit">Spróbuj opublikować ponownie</button></form>
                    @endif
                @endif

                <details>
                    <summary>Jak będzie wyglądał post (Facebook / Instagram)</summary>
                    <p class="muted" style="margin:8px 0 4px">Facebook (z klikalnym linkiem):</p>
                    <div class="so-preview">{{ $post->facebookText($settings) }}</div>
                    <p class="muted" style="margin:8px 0 4px">Instagram (linki w opisie nie działają):</p>
                    <div class="so-preview">{{ $post->instagramText($settings) }}</div>
                </details>
            </div>
        </div>
    </div>
@empty
    <div class="panel muted">Brak przygotowanych postów na dziś. Kliknij „Przygotuj posty teraz” albo poczekaj do {{ $settings->prepare_time }}.</div>
@endforelse

@if($history->isNotEmpty())
    <h2>Poprzednie dni</h2>
    <div class="panel so-hist">
        <table>
            <thead><tr><th></th><th>Kiedy</th><th>Produkt</th><th>Cena</th><th>Status</th></tr></thead>
            <tbody>
            @foreach($history as $post)
                <tr>
                    <td>@if($post->imageUrl())<img src="{{ $post->imageUrl() }}" alt="">@endif</td>
                    <td class="num-mono">{{ $post->scheduled_for?->setTimezone($tz)->format('d.m H:i') }}</td>
                    <td>{{ $post->title }}</td>
                    <td class="num-mono">{{ number_format($post->price, 2, ',', ' ') }} zł</td>
                    <td><span class="badge {{ $badge[$post->status] ?? 'new' }}">{{ $post->label() }}</span></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif

<h2 id="meta">Połączenie z Facebookiem i Instagramem</h2>
<div class="panel">
    @if($settings->metaConnected())
        <p>Połączono: strona <strong>{{ $settings->meta_page_name }}</strong>
            @if($settings->ig_username) i Instagram <strong>{{ '@'.$settings->ig_username }}</strong>@else <span class="muted">(bez Instagrama — strona nie ma połączonego konta firmowego)</span>@endif
            <span class="muted">· od {{ $settings->meta_connected_at?->setTimezone($tz)->format('d.m.Y H:i') }}</span></p>
        <form method="POST" action="{{ route('social.meta.publishing') }}">@csrf
            <label class="toggle field"><input type="checkbox" name="publish_enabled" value="1" @checked($settings->publish_enabled)>
                <strong>Publikuj automatycznie</strong> zatwierdzone posty o ich godzinach</label>
            <label class="toggle field"><input type="checkbox" name="publish_facebook" value="1" @checked($settings->publish_facebook)> na Facebooku</label>
            <label class="toggle field"><input type="checkbox" name="publish_instagram" value="1" @checked($settings->publish_instagram) @disabled(! $settings->ig_user_id)> na Instagramie</label>
            <button class="btn" type="submit">Zapisz</button>
        </form>
        @if($publishLast)
            <p class="muted" style="margin-top:8px">Automat publikacji — ostatnie sprawdzenie {{ \Illuminate\Support\Carbon::createFromTimestamp($publishLast['at'])->setTimezone($tz)->format('d.m H:i') }}: {{ $publishLast['msg'] }}</p>
        @elseif($settings->publish_enabled)
            <p class="muted" style="margin-top:8px">Automat publikacji jeszcze ani razu się nie uruchomił. {{ $schedulerOk ? '' : 'Harmonogram (cron) na serwerze nie działa.' }}</p>
        @endif
        <details style="margin-top:14px"><summary>Zmień token albo odłącz</summary>
            <form method="POST" action="{{ route('social.meta.token') }}" style="margin-top:10px">@csrf
                <div class="field"><label>Nowy token użytkownika systemowego</label><input type="password" name="meta_token" autocomplete="off"></div>
                <button class="btn secondary" type="submit">Zapisz nowy token</button>
            </form>
            <form method="POST" action="{{ route('social.meta.disconnect') }}" style="margin-top:10px" onsubmit="return confirm('Odłączyć Facebooka i Instagram?')">@csrf
                <button class="btn ghost" type="submit">Odłącz</button></form>
        </details>
    @else
        @if($pages)
            <form method="POST" action="{{ route('social.meta.page') }}" style="margin-bottom:18px">@csrf
                <div class="field"><label>Którą stronę podłączyć?</label>
                    <select name="page_id">@foreach($pages as $p)<option value="{{ $p['id'] }}">{{ $p['name'] }}{{ $p['ig'] ? ' — Instagram @'.$p['ig'] : ' — bez Instagrama' }}</option>@endforeach</select></div>
                <button class="btn" type="submit">Podłącz tę stronę</button>
            </form>
        @endif
        <ol style="margin-top:0;padding-left:20px;line-height:1.7">
            <li>Instagram NELHOME musi być <strong>kontem firmowym</strong> połączonym ze stroną na Facebooku
                (<a href="https://business.facebook.com/settings" target="_blank">Ustawienia firmy</a> → Konta → Konta na Instagramie).</li>
            <li>Na <a href="https://developers.facebook.com/apps" target="_blank">developers.facebook.com</a> utwórz aplikację typu „Firma” (np. NELTOOLS) przypisaną do Twojej firmy.</li>
            <li><a href="https://business.facebook.com/settings/system-users" target="_blank">Użytkownicy systemowi</a> → Dodaj (Administrator) → „Przypisz zasoby”: strona NELHOME i konto Instagram (pełna kontrola).</li>
            <li>„Wygeneruj token”: aplikacja NELTOOLS, ważność <strong>Nigdy</strong>, uprawnienia:
                <code>pages_show_list, pages_read_engagement, pages_manage_posts, instagram_basic, instagram_content_publish, business_management</code>.</li>
            <li>Wklej token poniżej. Nie wysyłaj go nikomu na czacie ani mailem.</li>
        </ol>
        <form method="POST" action="{{ route('social.meta.token') }}">@csrf
            <div class="field"><label>Token użytkownika systemowego Meta</label><input type="password" name="meta_token" autocomplete="off"></div>
            <button class="btn" type="submit">Połącz z Facebookiem i Instagramem</button>
        </form>
    @endif
</div>

<h2 id="ustawienia">Ustawienia agenta</h2>
<div class="panel">
    <form method="POST" action="{{ route('social.settings') }}">@csrf
        <div class="grid cols-2">
            <div>
                <label class="toggle field"><input type="checkbox" name="enabled" value="1" @checked($settings->enabled)> Agent włączony (codziennie przygotowuje posty)</label>
                <label class="toggle field"><input type="checkbox" name="require_approval" value="1" @checked($settings->require_approval)>
                    Posty czekają na moje „Zatwierdź” (wyłącz po ok. 2 tygodniach, gdy styl postów Ci odpowiada)</label>
                <label class="toggle field"><input type="checkbox" name="reminder_mail" value="1" @checked($settings->reminder_mail)>
                    Przypominaj e-mailem o postach do zatwierdzenia (rano lista na dziś + przed godziną posta)</label>
                <div class="field"><label>Przypomnienie przed godziną posta (minuty)</label>
                    <input type="number" name="reminder_minutes" min="5" max="600" value="{{ old('reminder_minutes', $settings->reminder_minutes ?? 60) }}"></div>
                <p class="muted" style="font-size:13px;margin:-4px 0 12px">
                    @if($reminderTo) Przypomnienia idą na <strong>{{ $reminderTo }}</strong> (zmienisz w <a href="{{ route('settings.general') }}#poczta">Ustawienia → Poczta</a>).
                    @else ⚠ Przypomnienia nie wyjdą: ustaw wysyłkę i adres w <a href="{{ route('settings.general') }}#poczta">Ustawienia → Poczta</a>. @endif</p>
                <div class="field"><label>Godziny publikacji (czas polski, po przecinku)</label>
                    <input type="text" name="post_times" value="{{ old('post_times', $settings->post_times) }}"></div>
                <div class="field"><label>Godzina przygotowania postów na dany dzień</label>
                    <input type="time" name="prepare_time" value="{{ old('prepare_time', $settings->prepare_time) }}"></div>
            </div>
            <div>
                <div class="grid cols-2">
                    <div class="field"><label>Minimalny stan produktu</label>
                        <input type="number" name="min_stock" min="1" value="{{ old('min_stock', $settings->min_stock) }}"></div>
                    <div class="field"><label>Ten sam produkt nie częściej niż co (dni)</label>
                        <input type="number" name="repeat_days" min="1" value="{{ old('repeat_days', $settings->repeat_days) }}"></div>
                </div>
                <div class="field"><label>Darmowa dostawa od (zł, 0 = nie wspominaj)</label>
                    <input type="number" name="free_shipping_from" min="0" value="{{ old('free_shipping_from', $settings->free_shipping_from) }}"></div>
                <div class="field"><label>Adres sklepu (do linków w postach)</label>
                    <input type="url" name="store_url" value="{{ old('store_url', $settings->store_url) }}"></div>
                <div class="field"><label>Hasztagi dodawane do każdego posta</label>
                    <input type="text" name="hashtags" value="{{ old('hashtags', $settings->hashtags) }}"></div>
            </div>
        </div>
        <p class="muted" style="font-size:13px">Jak agent wybiera produkty: tylko aktywne w sklepie, ze zdjęciem i stanem od podanej liczby sztuk.
            Pierwszeństwo mają produkty z wyższym narzutem, w promocji i pasujące do rosnących tematów z zakładki Trendy. W jednym dniu różne rodzaje produktów.</p>
        <button class="btn" type="submit">Zapisz ustawienia</button>
    </form>
</div>

@if($settings->prepare_requested_at)
<script>
    (function poll() {
        setTimeout(function () {
            fetch(@json(route('social.status')), {headers: {'Accept': 'application/json'}})
                .then(r => r.json())
                .then(d => { if (!d.pending) { location.href = @json(route('social.index')); } else { poll(); } })
                .catch(poll);
        }, 8000);
    })();
</script>
@endif
@endsection
