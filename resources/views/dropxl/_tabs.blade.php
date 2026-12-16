{{-- Zakładki modułu DropXL --}}
<nav class="dxl-tabs">
    <a href="{{ route('dropxl.index') }}" class="{{ request()->routeIs('dropxl.index') ? 'active' : '' }}">1. Kategorie i synchronizacja</a>
    <a href="{{ route('dropxl.products') }}" class="{{ request()->routeIs('dropxl.products') ? 'active' : '' }}">2. Pobrane produkty</a>
    <a href="{{ route('dropxl.prices') }}" class="{{ request()->routeIs('dropxl.prices') ? 'active' : '' }}">3. Ceny i filtry</a>
    <a href="{{ route('dropxl.import') }}" class="{{ request()->routeIs('dropxl.import') ? 'active' : '' }}">4. Import do Shopify</a>
    <a href="{{ route('dropxl.reports') }}" class="{{ request()->routeIs('dropxl.report*') ? 'active' : '' }}">5. Raporty</a>
</nav>
<style>
    .dxl-tabs { display:flex; gap:6px; flex-wrap:wrap; margin: 0 0 16px; border-bottom: 1px solid var(--border); }
    .dxl-tabs a { padding: 9px 14px; border-radius: 8px 8px 0 0; color: var(--muted); text-decoration: none; border: 1px solid transparent; border-bottom: none; margin-bottom: -1px; }
    .dxl-tabs a.active { color: inherit; background: var(--panel); border-color: var(--border); font-weight: 600; }
    .dxl-tabs a:hover { color: inherit; }
</style>
