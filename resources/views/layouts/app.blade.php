<!DOCTYPE html>
<html lang="pl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'NELTOOLS') — NELHOME.pl</title>
    <style>
        :root {
            --bg: #0f1115; --panel: #171a21; --panel2: #1e222b; --border: #2a2f3a;
            --text: #e6e8ec; --muted: #9aa2b1; --accent: #4f8cff; --accent2: #3a6fd8;
            --green: #2fbf71; --amber: #f5a623; --red: #e5484d; --purple: #9d6bff;
        }
        * { box-sizing: border-box; }
        body { margin: 0; background: var(--bg); color: var(--text);
            font: 15px/1.5 -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
        a { color: var(--accent); text-decoration: none; }
        a:hover { text-decoration: underline; }
        .wrap { max-width: 1200px; margin: 0 auto; padding: 0 20px; }
        header.topbar { background: var(--panel); border-bottom: 1px solid var(--border);
            position: sticky; top: 0; z-index: 10; }
        .topbar .wrap { display: flex; align-items: center; gap: 24px; height: 58px; }
        .brand { font-weight: 700; font-size: 17px; letter-spacing: .3px; }
        .brand span { color: var(--accent); }
        nav.main { display: flex; gap: 4px; flex: 1; }
        nav.main a { color: var(--muted); padding: 8px 14px; border-radius: 8px; font-weight: 500; }
        nav.main a:hover { background: var(--panel2); color: var(--text); text-decoration: none; }
        nav.main a.active { background: var(--accent); color: #fff; }
        .logout { color: var(--muted); font-size: 14px; }
        main { padding: 28px 0 60px; }
        h1 { font-size: 24px; margin: 0 0 4px; }
        h2 { font-size: 18px; margin: 28px 0 12px; }
        .sub { color: var(--muted); margin: 0 0 24px; }
        .panel { background: var(--panel); border: 1px solid var(--border); border-radius: 12px;
            padding: 22px; margin-bottom: 18px; }
        .grid { display: grid; gap: 16px; }
        .grid.cols-2 { grid-template-columns: 1fr 1fr; }
        .grid.cols-3 { grid-template-columns: repeat(3, 1fr); }
        .grid.cols-4 { grid-template-columns: repeat(4, 1fr); }
        @media (max-width: 800px) { .grid.cols-2, .grid.cols-3, .grid.cols-4 { grid-template-columns: 1fr; } }
        label { display: block; font-size: 13px; color: var(--muted); margin: 0 0 6px; font-weight: 500; }
        input[type=text], input[type=email], input[type=password], input[type=url],
        input[type=number], input[type=time], select {
            width: 100%; background: var(--panel2); border: 1px solid var(--border); color: var(--text);
            padding: 10px 12px; border-radius: 8px; font-size: 14px; }
        input:focus, select:focus { outline: none; border-color: var(--accent); }
        .field { margin-bottom: 16px; }
        .btn { display: inline-flex; align-items: center; gap: 8px; background: var(--accent);
            color: #fff; border: none; padding: 10px 18px; border-radius: 8px; font-size: 14px;
            font-weight: 600; cursor: pointer; }
        .btn:hover { background: var(--accent2); text-decoration: none; }
        .btn.secondary { background: var(--panel2); border: 1px solid var(--border); color: var(--text); }
        .btn.secondary:hover { background: var(--border); }
        .btn.ghost { background: transparent; border: 1px solid var(--border); color: var(--muted); }
        .btn.danger { background: var(--red); }
        .row-actions { display: flex; gap: 10px; flex-wrap: wrap; align-items: center; }
        .stat { background: var(--panel2); border: 1px solid var(--border); border-radius: 10px; padding: 16px; }
        .stat .num { font-size: 28px; font-weight: 700; }
        .stat .lbl { color: var(--muted); font-size: 13px; margin-top: 2px; }
        table { width: 100%; border-collapse: collapse; font-size: 13px; }
        th, td { text-align: left; padding: 9px 10px; border-bottom: 1px solid var(--border); }
        th { color: var(--muted); font-weight: 600; font-size: 12px; text-transform: uppercase; letter-spacing: .4px; }
        tbody tr:hover { background: var(--panel2); }
        .badge { display: inline-block; padding: 3px 9px; border-radius: 20px; font-size: 12px; font-weight: 600; }
        .badge.new { background: rgba(79,140,255,.15); color: #7fa8ff; }
        .badge.existing { background: rgba(47,191,113,.15); color: #4fd68c; }
        .badge.possible_match { background: rgba(157,107,255,.15); color: #b998ff; }
        .badge.no_stock { background: rgba(154,162,177,.15); color: var(--muted); }
        .badge.missing_from_csv { background: rgba(245,166,35,.15); color: #ffbe4d; }
        .badge.invalid { background: rgba(229,72,77,.15); color: #ff6b6f; }
        .flash { padding: 12px 16px; border-radius: 10px; margin-bottom: 18px; font-weight: 500; }
        .flash.ok { background: rgba(47,191,113,.12); border: 1px solid rgba(47,191,113,.35); color: #6fe0a0; }
        .flash.err { background: rgba(229,72,77,.12); border: 1px solid rgba(229,72,77,.35); color: #ff8589; }
        .banner-dry { background: linear-gradient(90deg, rgba(245,166,35,.18), rgba(245,166,35,.06));
            border: 1px solid rgba(245,166,35,.4); color: #ffcf7a; padding: 10px 16px; border-radius: 10px;
            margin-bottom: 18px; font-weight: 600; font-size: 14px; }
        .banner-live { background: linear-gradient(90deg, rgba(229,72,77,.2), rgba(229,72,77,.06));
            border: 1px solid rgba(229,72,77,.5); color: #ff9296; padding: 10px 16px; border-radius: 10px;
            margin-bottom: 18px; font-weight: 700; font-size: 14px; }
        .muted { color: var(--muted); }
        .toggle { display: flex; align-items: center; gap: 10px; cursor: pointer; }
        .toggle input { width: auto; }
        .pill-filter { display: inline-flex; gap: 6px; flex-wrap: wrap; margin-bottom: 16px; }
        .pill-filter a { padding: 6px 12px; border-radius: 20px; background: var(--panel2);
            border: 1px solid var(--border); color: var(--muted); font-size: 13px; font-weight: 500; }
        .pill-filter a.active { background: var(--accent); color: #fff; border-color: var(--accent); }
        .pagination { display: flex; gap: 4px; margin-top: 16px; flex-wrap: wrap; }
        .pagination a, .pagination span { padding: 6px 11px; border-radius: 7px; background: var(--panel2);
            border: 1px solid var(--border); font-size: 13px; }
        .login-wrap { max-width: 380px; margin: 80px auto; }
        .num-mono { font-variant-numeric: tabular-nums; }
        .err-list { color: #ff8589; font-size: 13px; margin: 6px 0 0; padding-left: 18px; }
    </style>
</head>
<body>
@if(session('admin_authenticated'))
    <header class="topbar">
        <div class="wrap">
            <div class="brand">NEL<span>TOOLS</span></div>
            <nav class="main">
                @php($inSongmics = request()->routeIs('dashboard', 'sync.*', 'reports.*', 'prices.*', 'history.*', 'settings.edit', 'settings.update', 'settings.preview'))
                <a href="{{ route('dashboard') }}" class="{{ $inSongmics ? 'active' : '' }}">Songmics / Vasagle</a>
                <a href="{{ route('dropxl.index') }}" class="{{ request()->routeIs('dropxl.*') ? 'active' : '' }}">DropXL</a>
                <a href="{{ route('allegro.index') }}" class="{{ request()->routeIs('allegro.*') ? 'active' : '' }}">Allegro</a>
                <a href="{{ route('trends.index') }}" class="{{ request()->routeIs('trends.*', 'google.*') ? 'active' : '' }}">Trendy</a>
                <a href="{{ route('social.index') }}" class="{{ request()->routeIs('social.*') ? 'active' : '' }}">Social</a>
                <a href="{{ route('seo.index') }}" class="{{ request()->routeIs('seo.*') ? 'active' : '' }}">SEO</a>
                <a href="{{ route('settings.general') }}" class="{{ request()->routeIs('settings.general', 'settings.channels') ? 'active' : '' }}">Ustawienia</a>
            </nav>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="logout" style="background:none;border:none;cursor:pointer">Wyloguj</button>
            </form>
        </div>
    </header>
@endif
<main>
    <div class="wrap">
        @if(session('status'))
            <div class="flash ok">{{ session('status') }}</div>
        @endif
        @if($errors->any())
            <div class="flash err">
                @foreach($errors->all() as $error){{ $error }}@if(!$loop->last)<br>@endif @endforeach
            </div>
        @endif
        @yield('content')
        @if(defined('LARAVEL_START'))
            <p class="muted" style="font-size:12px;margin-top:28px;text-align:right">Strona przygotowana w {{ number_format(microtime(true) - LARAVEL_START, 1, ',', ' ') }} s</p>
        @endif
    </div>
</main>
<div id="busy-bar" hidden><span class="spin"></span><span id="busy-text">Pracuję… proszę czekać</span></div>
<style>
    #busy-bar { position:fixed; top:0; left:0; right:0; z-index:9999; display:flex; align-items:center; justify-content:center; gap:10px;
        padding:12px 16px; background:var(--accent, #3b82f6); color:#fff; font-weight:600; box-shadow:0 2px 12px rgba(0,0,0,.3); }
    #busy-bar[hidden] { display:none; }
    #busy-bar .spin, button .spin { width:16px; height:16px; border:2px solid rgba(255,255,255,.4); border-top-color:#fff; border-radius:50%;
        display:inline-block; animation:busy-spin .8s linear infinite; vertical-align:-3px; }
    @keyframes busy-spin { to { transform:rotate(360deg); } }
    button.is-busy { opacity:.75; cursor:progress; }
    a.is-loading { opacity:.7; cursor:progress; }
    #busy-bar::after { content:""; position:absolute; left:0; bottom:0; height:3px; width:30%; background:rgba(255,255,255,.85);
        animation:busy-slide 1.2s ease-in-out infinite; }
    @keyframes busy-slide { 0% { left:-30%; } 100% { left:100%; } }
</style>
<script>
(function () {
    // Każde kliknięcie, które wysyła formularz: od razu widoczny pasek u góry + przycisk zablokowany z kręciołkiem.
    function busy(form, submitter) {
        const btn = submitter || form.querySelector('button[type=submit], button:not([type])');
        const bar = document.getElementById('busy-bar');
        const label = (btn && btn.textContent.trim()) || '';
        document.getElementById('busy-text').textContent = label ? '„' + label + '” — pracuję, proszę czekać…' : 'Pracuję… proszę czekać';
        bar.hidden = false;
        if (btn) {
            btn.classList.add('is-busy');
            btn.dataset.label = btn.innerHTML;
            btn.innerHTML = '<span class="spin"></span> ' + btn.innerHTML;
            setTimeout(() => { btn.disabled = true; }, 0); // po wysłaniu, żeby wartość przycisku poszła z formularzem
        }
    }
    document.addEventListener('submit', function (e) {
        if (e.defaultPrevented) return;
        busy(e.target, e.submitter);
    });
    // Formularze wysyłane z JS (np. onchange="this.form.submit()") nie wywołują zdarzenia submit.
    const orig = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () { busy(this, null); return orig.call(this); };
    // Przejście do innej zakładki / strony: od razu widać, że coś się dzieje.
    document.addEventListener('click', function (e) {
        if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
        const a = e.target.closest && e.target.closest('a[href]');
        if (!a || a.target === '_blank' || a.hasAttribute('download') || a.dataset.noBusy !== undefined) return;
        const url = new URL(a.href, location.href);
        if (url.origin !== location.origin) return;
        if (url.pathname === location.pathname && url.search === location.search && url.hash) return; // kotwica na tej samej stronie
        const bar = document.getElementById('busy-bar');
        const label = (a.textContent || '').trim().replace(/\s+/g, ' ').slice(0, 60);
        document.getElementById('busy-text').textContent = label ? 'Otwieram „' + label + '”…' : 'Ładuję stronę…';
        bar.hidden = false;
        a.classList.add('is-loading');
        // Gdyby strona się nie zmieniła (np. pobieranie pliku) — po 20 s chowamy pasek.
        setTimeout(function () { bar.hidden = true; a.classList.remove('is-loading'); }, 20000);
    });
    // Powrót przyciskiem „wstecz” — zdejmij pasek.
    window.addEventListener('pageshow', function () {
        document.getElementById('busy-bar').hidden = true;
        document.querySelectorAll('a.is-loading').forEach((a) => a.classList.remove('is-loading'));
        document.querySelectorAll('button.is-busy').forEach((b) => { b.disabled = false; b.classList.remove('is-busy'); if (b.dataset.label) b.innerHTML = b.dataset.label; });
    });
})();
</script>
</body>
</html>
