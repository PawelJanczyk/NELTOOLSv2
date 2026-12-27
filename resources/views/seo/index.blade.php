@extends('layouts.app')
@section('title', 'Agent SEO')
@section('content')
@php
    $badge = ['applied' => 'existing', 'rejected' => 'no_stock', 'reverted' => 'missing_from_csv'];
    $names = ['title' => 'Tytuł produktu', 'intro' => 'Wstęp na początku opisu', 'seo_title' => 'Tytuł w wynikach Google', 'seo_description' => 'Opis w wynikach Google'];
    $summary = $settings->last_summary;
    $money = fn ($v) => number_format((float) $v, 2, ',', ' ');
@endphp
<style>
    .se-field { border-top: 1px solid var(--border); padding: 14px 0; }
    .se-field textarea { width: 100%; background: var(--panel2); border: 1px solid var(--border); color: var(--text); border-radius: 8px;
        padding: 10px 12px; font: 14px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; resize: vertical; }
    .se-old { color: var(--muted); font-size: 14px; margin: 6px 0 8px; overflow-wrap: anywhere; }
    .se-meta { display: flex; gap: 8px; flex-wrap: wrap; align-items: center; margin: 8px 0 14px; }
    .se-count { display: flex; justify-content: space-between; gap: 12px; padding: 9px 12px; border: 1px solid var(--border); border-radius: 8px;
        background: var(--panel2); color: var(--text); }
    .se-count.active { border-color: var(--accent); }
    .se-field .toggle { color: var(--text); font-size: 14px; font-weight: 600; margin: 0; }
</style>

<h1>Agent SEO</h1>
<p class="sub">Codziennie od {{ $settings->run_time }} sprawdza cały sklep i przygotowuje najwyżej {{ $settings->daily_proposals }} propozycje poprawek,
    zaczynając od produktów z najwyższym szacowanym zyskiem. W sklepie nic się nie zmienia bez Twojego zatwierdzenia.</p>

@if(! $settings->enabled)<div class="banner-dry">Agent jest wyłączony i nie działa automatycznie. Włączysz go w <a href="#ustawienia">ustawieniach</a>.</div>@endif
@if(! $settings->hasKey())<div class="banner-dry">Audyt działa, ale agent nie pisze jeszcze propozycji. Wklej klucz Claude API w <a href="#ustawienia">ustawieniach</a>.</div>@endif
@if(! $writes)<div class="banner-dry">Zapisy do sklepu są zablokowane na serwerze, więc zatwierdzanie nie zadziała (SHOPIFY_ENABLE_WRITES).</div>@endif
@if(! $schedulerOk)<div class="flash err">Harmonogram na serwerze nie odpowiada od ponad 10 minut. Agent nie ruszy sam.</div>@endif
@if($settings->last_error)<div class="flash err">Ostatni przebieg: {!! nl2br(e($settings->last_error)) !!}</div>@endif

<div class="panel">
    <div class="row-actions">
        @if($settings->requested_at)
            <span class="btn secondary"><span class="spin"></span> Sprawdzam sklep…</span>
        @else
            <form method="POST" action="{{ route('seo.run') }}">@csrf<button class="btn" type="submit">Sprawdź sklep teraz</button></form>
        @endif
        <span class="muted">Ostatni audyt: {{ $settings->last_audit_at?->setTimezone($tz)->format('d.m.Y H:i') ?? 'jeszcze nie było' }}.
            Koszt AI w tym miesiącu: {{ $money($monthCost) }} zł.</span>
    </div>
</div>

<h2>Do zatwierdzenia ({{ $pending->count() }})</h2>
@forelse($pending as $p)
    @php
        $mine = (int) old('proposal') === $p->id;
        $val = fn (string $f) => $mine ? old($f, $p->after[$f]) : $p->after[$f];
        $on = fn (string $f) => ! $mine || in_array($f, (array) old('fields', []), true);
    @endphp
    <div class="panel" id="propozycja-{{ $p->id }}">
        <a href="{{ $p->url() }}" target="_blank" style="font-size:17px;font-weight:600">{{ $p->product_title }}</a>
        <div class="se-meta">
            <span class="badge new">{{ $money($p->price) }} zł</span>
            <span class="badge new">szac. zysk {{ $money($p->profit) }} zł</span>
            @foreach($p->issues as $code => $detail)<span class="badge missing_from_csv">{{ $labels[$code] ?? $code }}@if($detail !== '') ({{ \Illuminate\Support\Str::limit($detail, 60) }})@endif</span>@endforeach
        </div>
        @if($p->error_message)<div class="flash err">{{ $p->error_message }}</div>@endif
        <form method="POST" action="{{ route('seo.approve', $p) }}">@csrf
            @foreach($names as $f => $name)
                @isset($p->after[$f])
                    <div class="se-field">
                        <label class="toggle"><input type="checkbox" name="fields[]" value="{{ $f }}" @checked($on($f))> {{ $name }}</label>
                        <div class="se-old">Było: {{ ($p->before[$f] ?? '') !== '' ? $p->before[$f] : 'brak' }}</div>
                        <textarea name="{{ $f }}" aria-label="{{ $name }}" rows="{{ $f === 'intro' ? 12 : 2 }}" maxlength="{{ $limits[$f] }}">{{ $val($f) }}</textarea>
                        @if($f === 'intro')<div class="se-old">Obecny opis i specyfikacja zostają pod wstępem bez zmian. Punkt listy zaczyna się od „- ”.</div>@endif
                    </div>
                @endisset
            @endforeach
            @if(! empty($p->after['alts']))
                <div class="se-field">
                    <label class="toggle"><input type="checkbox" name="fields[]" value="alts" @checked($on('alts'))> Opisy zdjęć ({{ count($p->after['alts']) }}, teraz puste)</label>
                    @foreach($p->after['alts'] as $id => $alt)
                        <input type="text" name="alts[{{ $id }}]" aria-label="Opis zdjęcia {{ $loop->iteration }}" maxlength="{{ $limits['alt'] }}" style="margin-top:8px"
                            value="{{ $mine ? (old('alts')[$id] ?? $alt) : $alt }}">
                    @endforeach
                </div>
            @endif
            <div class="row-actions">
                <button class="btn" type="submit" @disabled($p->status !== 'pending')>Zatwierdź i zapisz w sklepie</button>
                <button class="btn ghost" type="submit" formaction="{{ route('seo.reject', $p) }}" @disabled($p->status !== 'pending')>Odrzuć</button>
            </div>
        </form>
    </div>
@empty
    <div class="panel muted">Nic nie czeka na decyzję.</div>
@endforelse

<h2 id="audyt">Wynik audytu</h2>
<div class="panel">
    @if($summary)
        <p style="margin-top:0">Sprawdzono: produkty {{ $summary['checked']['product'] }}, kategorie {{ $summary['checked']['collection'] }},
            strony {{ $summary['checked']['page'] }}, poradniki {{ $summary['checked']['article'] }}. Kliknij problem, żeby zobaczyć listę.</p>
        <div class="grid cols-3">
            @foreach($labels as $code => $label)
                @if($summary['issues'][$code] ?? 0)
                    <a class="se-count {{ $issue === $code ? 'active' : '' }}" href="{{ route('seo.index', ['problem' => $code]) }}#audyt"><span>{{ $label }}</span><strong class="num-mono">{{ $summary['issues'][$code] }}</strong></a>
                @endif
            @endforeach
        </div>
        @foreach($summary['notes'] as $note)<p class="muted" style="font-size:13px;margin-bottom:0">{{ $note }}</p>@endforeach
    @else
        <span class="muted">Audytu jeszcze nie było.</span>
    @endif
    @if($items)
        <table style="margin-top:18px">
            <thead><tr><th>{{ $labels[$issue] }}</th><th>Szczegół</th><th>Cena</th><th>Szac. zysk</th></tr></thead>
            <tbody>
            @foreach($items as $i)
                <tr><td><a href="{{ $i->url() }}" target="_blank">{{ $i->title }}</a>@if($i->kind === 'collection') <span class="muted">(kategoria)</span>@endif</td>
                    <td>{{ $i->issues[$issue] }}</td>
                    <td class="num-mono">{{ $i->price !== null ? $money($i->price).' zł' : '' }}</td>
                    <td class="num-mono">{{ $i->profit !== null ? $money($i->profit).' zł' : '' }}</td></tr>
            @endforeach
            </tbody>
        </table>
        <div class="pagination">
            @if($items->previousPageUrl())<a href="{{ $items->previousPageUrl() }}">Poprzednia</a>@endif
            <span>Strona {{ $items->currentPage() }} z {{ $items->lastPage() }}</span>
            @if($items->nextPageUrl())<a href="{{ $items->nextPageUrl() }}">Następna</a>@endif
        </div>
    @endif
</div>

@if($history->isNotEmpty())
    <h2>Historia</h2>
    <div class="panel">
        <table>
            <thead><tr><th>Kiedy</th><th>Produkt</th><th>Zmiana</th><th>Status</th><th></th></tr></thead>
            <tbody>
            @foreach($history as $p)
                <tr>
                    <td class="num-mono">{{ $p->decided_at?->setTimezone($tz)->format('d.m H:i') }}</td>
                    <td><a href="{{ $p->url() }}" target="_blank">{{ $p->applied['title'] ?? $p->product_title }}</a>
                        @if($p->error_message)<div style="color:#ffbe4d">{{ $p->error_message }}</div>@endif</td>
                    <td>{{ collect($p->applied ?? [])->keys()->map(fn ($f) => \App\Services\Seo\SeoPublisher::NAMES[$f])->implode(', ') }}</td>
                    <td><span class="badge {{ $badge[$p->status] ?? 'new' }}">{{ $p->label() }}</span></td>
                    <td>@if($p->status === 'applied')<form method="POST" action="{{ route('seo.revert', $p) }}">@csrf<button class="btn ghost" type="submit">Cofnij</button></form>@endif</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
@endif

<h2 id="ustawienia">Ustawienia agenta</h2>
<div class="panel">
    <form method="POST" action="{{ route('seo.settings') }}">@csrf
        <div class="grid cols-2">
            <div>
                <label class="toggle field"><input type="checkbox" name="enabled" value="1" @checked($settings->enabled)> Agent włączony (codzienny audyt i propozycje)</label>
                <label class="toggle field"><input type="checkbox" name="notify_mail" value="1" @checked($settings->notify_mail)> Wysyłaj e-mail, gdy są nowe propozycje</label>
                <p class="muted" style="font-size:13px;margin:-4px 0 12px">
                    @if($mailTo) E-mail idzie na <strong>{{ $mailTo }}</strong> (zmienisz w <a href="{{ route('settings.general') }}#poczta">Ustawienia → Poczta</a>).
                    @else E-mail nie wyjdzie: ustaw wysyłkę i adres w <a href="{{ route('settings.general') }}#poczta">Ustawienia → Poczta</a>. @endif</p>
                <div class="field"><label for="se-key">Klucz Claude API</label>
                    <input id="se-key" type="password" name="claude_key" autocomplete="new-password" placeholder="{{ $settings->hasKey() ? 'zapisany, zostaw puste, żeby nie zmieniać' : 'sk-ant-…' }}">
                    <p class="muted" style="font-size:13px;margin:6px 0 0">Utworzysz go na <a href="https://platform.claude.com/settings/keys" target="_blank">platform.claude.com → API keys</a>. Zapisuje się zaszyfrowany i nie jest nigdzie pokazywany.</p></div>
            </div>
            <div>
                <div class="field"><label for="se-model">Model</label>
                    <select id="se-model" name="model">@foreach($models as $id => $m)<option value="{{ $id }}" @selected(old('model', $settings->model) === $id)>{{ $m[0] }}</option>@endforeach</select></div>
                <div class="field"><label for="se-time">Godzina codziennego przebiegu (czas polski)</label>
                    <input id="se-time" type="time" name="run_time" value="{{ old('run_time', $settings->run_time) }}"></div>
                <div class="field"><label for="se-count">Ile propozycji dziennie (1–10)</label>
                    <input id="se-count" type="number" name="daily_proposals" min="1" max="10" value="{{ old('daily_proposals', $settings->daily_proposals) }}"></div>
                <div class="field"><label for="se-repeat">Ten sam produkt nie częściej niż co (dni)</label>
                    <input id="se-repeat" type="number" name="repeat_days" min="7" max="365" value="{{ old('repeat_days', $settings->repeat_days) }}"></div>
            </div>
        </div>
        <button class="btn" type="submit">Zapisz ustawienia</button>
    </form>
</div>

@if($settings->requested_at)
<script>
    (function poll() {
        setTimeout(function () {
            fetch(@json(route('seo.status')), {headers: {'Accept': 'application/json'}})
                .then(r => r.json())
                .then(d => { if (!d.pending) { location.href = @json(route('seo.index')); } else { poll(); } })
                .catch(poll);
        }, 10000);
    })();
</script>
@endif
@endsection
