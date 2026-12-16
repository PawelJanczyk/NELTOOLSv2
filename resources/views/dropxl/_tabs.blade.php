{{-- Zakładki modułu DropXL --}}
<nav class="dxl-tabs">
    <a href="{{ route('dropxl.index') }}" class="{{ request()->routeIs('dropxl.index') ? 'active' : '' }}">1. Kategorie i synchronizacja</a>
    <a href="{{ route('dropxl.products') }}" class="{{ request()->routeIs('dropxl.products') ? 'active' : '' }}">2. Pobrane produkty</a>
    <a href="{{ route('dropxl.prices') }}" class="{{ request()->routeIs('dropxl.prices') ? 'active' : '' }}">3. Ceny i filtry</a>
    <a href="{{ route('dropxl.import') }}" class="{{ request()->routeIs('dropxl.import') ? 'active' : '' }}">4. Import do Shopify</a>
    <a href="{{ route('dropxl.reports') }}" class="{{ request()->routeIs('dropxl.report*') ? 'active' : '' }}">5. Raporty</a>
</nav>
@php($dxlImp = app(\App\Services\DropXl\DropXlImportService::class))
@if(! request()->routeIs('dropxl.import') && $dxlImp->isRunning())
    @php($dxlSt = $dxlImp->status())
    <a href="{{ route('dropxl.import') }}" class="dxl-running" id="dxl-running">
        <span class="spin"></span> <strong>Import w toku:</strong> <span id="dxl-run-text">{{ $dxlSt['done'] ?? 0 }} z {{ $dxlSt['limit'] ?? '?' }}</span>
        <span class="dxl-mini"><span id="dxl-run-fill" style="width:{{ ($dxlSt['limit'] ?? 0) ? round(100 * ($dxlSt['done'] ?? 0) / $dxlSt['limit']) : 0 }}%"></span></span>
        <span class="muted">— zobacz szczegóły →</span>
    </a>
    <script>
    (function () {
        async function t() {
            try {
                const d = await (await fetch(@json(route('dropxl.import.status')), {headers: {'Accept': 'application/json'}})).json();
                if (!d.running) { document.getElementById('dxl-run-text').textContent = 'zakończony — odśwież stronę'; return; }
                document.getElementById('dxl-run-text').textContent = (d.done || 0) + ' z ' + (d.limit || '?');
                document.getElementById('dxl-run-fill').style.width = (d.limit ? Math.round(100 * d.done / d.limit) : 0) + '%';
            } catch (e) {}
            setTimeout(t, 3000);
        }
        setTimeout(t, 3000);
    })();
    </script>
@endif
<style>
    .dxl-tabs { display:flex; gap:6px; flex-wrap:wrap; margin: 0 0 16px; border-bottom: 1px solid var(--border); }
    .dxl-tabs a { padding: 9px 14px; border-radius: 8px 8px 0 0; color: var(--muted); text-decoration: none; border: 1px solid transparent; border-bottom: none; margin-bottom: -1px; }
    .dxl-tabs a.active { color: inherit; background: var(--panel); border-color: var(--border); font-weight: 600; }
    .dxl-tabs a:hover { color: inherit; }
    .dxl-running { display:flex; align-items:center; gap:10px; margin:-6px 0 14px; padding:10px 14px; border-radius:8px;
        background:rgba(59,130,246,.15); border:1px solid var(--accent); color:inherit; text-decoration:none; }
    .dxl-mini { flex:0 0 160px; height:8px; background:var(--panel2); border-radius:4px; overflow:hidden; }
    .dxl-mini > span { display:block; height:8px; background:var(--accent); }
</style>
