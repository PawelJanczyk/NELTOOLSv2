{{-- Zakładki działu Songmics / Vasagle (wszystko, co dotyczy tego dostawcy, w jednym miejscu) --}}
<nav class="sgm-tabs">
    <a href="{{ route('dashboard') }}" class="{{ request()->routeIs('dashboard') ? 'active' : '' }}">Przegląd</a>
    <a href="{{ route('sync.index') }}" class="{{ request()->routeIs('sync.*') ? 'active' : '' }}">Synchronizacja</a>
    <a href="{{ route('reports.index') }}" class="{{ request()->routeIs('reports.*') ? 'active' : '' }}">Raporty</a>
    <a href="{{ route('prices.index') }}" class="{{ request()->routeIs('prices.*') ? 'active' : '' }}">Zmiany cen</a>
    <a href="{{ route('history.index') }}" class="{{ request()->routeIs('history.*') ? 'active' : '' }}">Historia produktu</a>
    <a href="{{ route('settings.edit') }}" class="{{ request()->routeIs('settings.edit') ? 'active' : '' }}">Ustawienia Songmics</a>
</nav>
<style>
    .sgm-tabs { display:flex; gap:6px; flex-wrap:wrap; margin: 0 0 16px; border-bottom: 1px solid var(--border); }
    .sgm-tabs a { padding: 9px 14px; border-radius: 8px 8px 0 0; color: var(--muted); text-decoration: none; border: 1px solid transparent; border-bottom: none; margin-bottom: -1px; }
    .sgm-tabs a.active { color: inherit; background: var(--panel); border-color: var(--border); font-weight: 600; }
    .sgm-tabs a:hover { color: inherit; }
</style>
