<?php

namespace App\Http\Controllers;

use App\Models\DropxlCatalogRun;
use App\Models\DropxlImport;
use App\Models\DropxlPick;
use App\Models\DropxlCategory;
use App\Models\DropxlProduct;
use App\Models\DropxlSetting;
use App\Services\DropXl\DropXlCatalogService;
use App\Services\DropXl\DropXlImportService;
use App\Services\DropXl\DropXlPricing;
use App\Services\PriceCalculator;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class DropXlController extends Controller
{
    public function index(DropXlCatalogService $catalog): View
    {
        $catalog->failStaleRuns();
        $settings = DropxlSetting::current();
        $categories = DropxlCategory::orderByDesc('product_count')->orderBy('path')->get();
        $children = $categories->groupBy(fn ($c) => $c->parent_path ?? '');
        $selectedPaths = $categories->where('selected', true)->pluck('path')->all();

        // Szacunek: produkty w wybranych kategoriach (bez podwójnego liczenia, gdy wybrano też nadrzędną).
        $effective = array_filter($selectedPaths, function (string $path) use ($selectedPaths): bool {
            foreach ($selectedPaths as $other) {
                if ($other !== $path && str_starts_with($path, $other.' > ')) {
                    return false;
                }
            }

            return true;
        });
        $byPath = $categories->keyBy('path');
        $selectedCount = 0;
        $selectedInStock = 0;
        foreach ($effective as $p) {
            $selectedCount += $byPath[$p]->product_count;
            $selectedInStock += $byPath[$p]->in_stock_count;
        }

        return view('dropxl.index', [
            'roots' => $children[''] ?? collect(),
            'children' => $children,
            'lastRun' => DropxlCatalogRun::latest('id')->first(),
            'progress' => $catalog->progress(DropxlCatalogRun::latest('id')->first()),
            'schedulerLastSeen' => $catalog->schedulerLastSeen(),
            'schedulerOk' => $catalog->schedulerWorks(),
            'lastDone' => DropxlCatalogRun::where('status', 'completed')->latest('id')->first(),
            'configured' => (bool) $settings->feedUrl(),
            'feedUrlMasked' => DropxlSetting::mask($settings->feedUrl()),
            'offerUrlMasked' => DropxlSetting::mask($settings->offerUrl()),
            'feedFromEnv' => ! $settings->feed_url && config('neltools.dropxl.feed_url'),
            'selectedCount' => $selectedCount,
            'selectedInStock' => $selectedInStock,
            'storedCount' => DropxlProduct::count(),
        ]);
    }

    public function saveSelection(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'paths' => ['array'],
            'paths.*' => ['string', 'max:500'],
        ]);
        $paths = array_values(array_unique($data['paths'] ?? []));

        DropxlCategory::query()->update(['selected' => false]);
        if ($paths !== []) {
            DropxlCategory::whereIn('path', $paths)->update(['selected' => true]);
        }

        return redirect()->route('dropxl.index')->with('status',
            'Zapisano wybór kategorii ('.count($paths).'). Produkty z nich pojawią się po najbliższym pobraniu katalogu.');
    }

    public function prices(Request $request, DropXlPricing $pricing): View
    {
        $settings = DropxlSetting::current();
        $result = $pricing->candidates($settings);
        $items = $result['items'];

        $sort = $request->query('sort', 'margin');
        $sorters = [
            'margin' => fn ($a, $b) => $a['margin_percent'] <=> $b['margin_percent'],
            'profit' => fn ($a, $b) => $a['profit_net'] <=> $b['profit_net'],
            'price' => fn ($a, $b) => $b['price'] <=> $a['price'],
            'stock' => fn ($a, $b) => $b['stock'] <=> $a['stock'],
        ];
        usort($items, $sorters[$sort] ?? $sorters['margin']);

        $perPage = 50;
        $page = max(1, (int) $request->query('page', 1));
        $paginator = new LengthAwarePaginator(
            $pricing->withDetails(array_slice($items, ($page - 1) * $perPage, $perPage)),
            count($items), $perPage, $page,
            ['path' => route('dropxl.prices'), 'query' => ['sort' => $sort]],
        );

        $profits = array_column($items, 'profit_net');
        $margins = array_column($items, 'margin_percent');

        return view('dropxl.prices', [
            'settings' => $settings,
            'roundingModes' => PriceCalculator::ROUNDING_MODES,
            'categories' => DropxlCategory::where('selected', true)->orderBy('path')->get(),
            'rows' => $paginator,
            'excluded' => $result['excluded'],
            'total' => $result['total'],
            'count' => count($items),
            'avgProfit' => $profits ? array_sum($profits) / count($profits) : 0,
            'avgMargin' => $margins ? array_sum($margins) / count($margins) : 0,
            'sort' => $sort,
            'overrides' => $pricing->categoryOverrides(),
        ]);
    }

    public function savePrices(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'price_mode' => ['required', 'in:markup_b2b,vs_webshop'],
            'vat_percent' => ['required', 'numeric', 'min:0', 'max:50'],
            'markup_percent' => ['required', 'numeric', 'min:0', 'max:1000'],
            'webshop_correction_percent' => ['required', 'numeric', 'min:-90', 'max:200'],
            'rounding_mode' => ['required', 'in:'.implode(',', PriceCalculator::ROUNDING_MODES)],
            'min_profit_pln' => ['required', 'numeric', 'min:0'],
            'min_stock' => ['required', 'integer', 'min:0'],
            'exclude_pallet' => ['nullable', 'boolean'],
            'max_packages' => ['nullable', 'integer', 'min:1'],
            'min_price' => ['nullable', 'numeric', 'min:0'],
            'max_price' => ['nullable', 'numeric', 'min:0'],
            'max_per_category' => ['nullable', 'integer', 'min:1'],
            'category_markup' => ['array'],
            'category_markup.*' => ['nullable', 'numeric', 'min:0', 'max:1000'],
        ]);

        $categoryMarkup = $data['category_markup'] ?? [];
        unset($data['category_markup']);
        $data['exclude_pallet'] = $request->boolean('exclude_pallet');

        DropxlSetting::current()->update($data);

        foreach ($categoryMarkup as $id => $value) {
            DropxlCategory::whereKey((int) $id)->update(['markup_percent' => ($value === null || $value === '') ? null : (float) $value]);
        }

        return redirect()->route('dropxl.prices')->with('status', 'Zapisano zasady cen i filtry.');
    }

    /** Przycisk „Synchronizuj DropXL teraz” — zlecenie wykona harmonogram w tle. */
    public function sync(DropXlCatalogService $catalog): RedirectResponse
    {
        if (! $catalog->isConfigured()) {
            return redirect()->route('dropxl.index')->withErrors(['dropxl' => 'Najpierw wpisz link do pliku DropXL w sekcji „Źródło danych”.']);
        }
        $run = $catalog->requestSync();
        $started = $run->status === 'queued' && $catalog->launchInBackground();

        return redirect()->route('dropxl.index')->with('status', $started
            ? 'Synchronizacja uruchomiona. Postęp widać poniżej (cały plik ma ok. 430 tys. produktów, trwa to kilkanaście minut).'
            : 'Synchronizacja zlecona — ruszy, gdy podejmie ją harmonogram serwera. Postęp widać poniżej.');
    }

    /** Postęp synchronizacji (JSON) — odpytywany przez panel co 3 sekundy. */
    public function status(DropXlCatalogService $catalog): JsonResponse
    {
        $catalog->failStaleRuns();

        return response()->json($catalog->progress(DropxlCatalogRun::latest('id')->first()));
    }

    public function cancel(DropXlCatalogService $catalog): RedirectResponse
    {
        $n = $catalog->cancel();

        return redirect()->route('dropxl.index')->with('status', $n ? 'Synchronizacja anulowana.' : 'Nic nie było w toku.');
    }

    public function saveSources(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'feed_url' => ['nullable', 'url', 'starts_with:https://', 'max:1000'],
            'offer_url' => ['nullable', 'url', 'starts_with:https://', 'max:1000'],
            'clear_feed_url' => ['nullable', 'boolean'],
            'clear_offer_url' => ['nullable', 'boolean'],
        ]);
        $settings = DropxlSetting::current();
        $update = [];
        foreach (['feed_url', 'offer_url'] as $f) {
            if ($request->boolean('clear_'.$f)) {
                $update[$f] = null;
            } elseif (! empty($data[$f])) {
                $update[$f] = trim($data[$f]);  // puste pole = bez zmian
            }
        }
        if ($update !== []) {
            $settings->update($update);
        }

        return redirect()->route('dropxl.index')->with('status', 'Zapisano źródło danych DropXL.');
    }

    /** Zakładka „Import do Shopify” — podgląd kolejnych produktów, przycisk testowego importu, historia. */
    public function import(DropXlImportService $import): View
    {
        return view('dropxl.import', [
            'blocker' => $import->blocker(),
            'next' => $import->nextCandidates(10),
            'status' => $import->status(),
            'running' => $import->isRunning(),
            'imports' => DropxlImport::latest('id')->paginate(50),
            'counts' => DropxlImport::selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status'),
            'gpsrMissing' => ! DropxlSetting::current()->gpsr_manufacturer,
            'categoryRows' => $this->categoryRows(),
            'mode' => DropxlSetting::current()->import_mode,
            'newStatus' => $import->publishesActive() ? 'active' : 'draft',
            'channels' => $import->channelNames(),
            'pickedTotal' => DropxlPick::count(),
            'pickedWaiting' => $import->pickedWaiting(),
            'lastReport' => \App\Models\DropxlReport::latest('id')->first(['id', 'kind', 'state', 'finished_at', 'summary']),
            'skipReasons' => $this->skipReasons(),
            'offer' => app(\App\Services\DropXl\DropXlOfferSync::class)->status(),
            'offerEvery' => (int) (DropxlSetting::current()->offer_every_hours ?: 3),
            'offerConfigured' => app(\App\Services\DropXl\DropXlOfferSync::class)->isConfigured(),
        ]);
    }

    public function saveImportMode(Request $request): RedirectResponse
    {
        $data = $request->validate(['import_mode' => ['required', 'in:picked,all']]);
        DropxlSetting::current()->update($data);

        return redirect()->route('dropxl.import')->with('status', $data['import_mode'] === 'all'
            ? 'Import weźmie wszystkie produkty z wybranych kategorii (po filtrach).'
            : 'Import weźmie tylko produkty zaznaczone w „Pobranych produktach”.');
    }

    public function saveOfferInterval(Request $request): RedirectResponse
    {
        $data = $request->validate(['offer_every_hours' => ['required', 'in:1,2,3,4,6,12']]);
        DropxlSetting::current()->update(['offer_every_hours' => (int) $data['offer_every_hours']]);

        return redirect()->route('dropxl.import')->with('status', 'Stany i ceny będą aktualizowane co '.$data['offer_every_hours'].' h.');
    }

    /** Przycisk „Aktualizuj stany i ceny teraz”. */
    public function runOffer(DropXlCatalogService $catalog): RedirectResponse
    {
        $sync = app(\App\Services\DropXl\DropXlOfferSync::class);
        if (! $sync->isConfigured()) {
            return redirect()->route('dropxl.import')->withErrors(['import' => 'Brak linku do pliku stanów i cen (zakładka 1 → Źródło danych).']);
        }
        if ($sync->isBusy()) {
            return redirect()->route('dropxl.import')->with('status', 'Aktualizacja stanów i cen już trwa — postęp w ramce „Stany i ceny”.');
        }
        // Nigdy w żądaniu przeglądarki (limit czasu serwera) — zlecenie dla procesu na serwerze.
        $sync->request();
        $catalog->launchInBackground('dropxl:offer --zlecone', 'dropxl-offer.log');

        return redirect()->route('dropxl.import')->with('status', 'Przeliczanie cen i stanów zlecone — ruszy na serwerze w ciągu minuty, możesz zamknąć stronę.');
    }

    public function offerStatus(): JsonResponse
    {
        $sync = app(\App\Services\DropXl\DropXlOfferSync::class);

        return response()->json($sync->status() + ['busy' => $sync->isBusy()]);
    }

    /**
     * Wiersze tabeli „kategoria DropXL → kategoria Shopify / kolekcja / tagi”:
     * wybrane kategorie i ich podkategorie (do 3. poziomu), które mają pobrane produkty.
     */
    /** Powody pominięcia / błędów, zgrupowane: powód => liczba. */
    private function skipReasons(): array
    {
        $out = [];
        foreach (DropxlImport::whereIn('status', ['skipped', 'failed'])->get(['status', 'message']) as $i) {
            $m = (string) $i->message;
            $reason = match (true) {
                $i->status === 'failed' => 'Błąd Shopify (spróbujemy ponownie przy następnym imporcie)',
                str_starts_with($m, 'Już jest w sklepie') => 'Już jest w sklepie (to samo SKU lub EAN) — bez duplikatu',
                default => $m ?: 'Inny powód',
            };
            $out[$reason] = ($out[$reason] ?? 0) + 1;
        }
        arsort($out);

        return $out;
    }

    private function categoryRows(): array
    {
        $taxonomy = app(\App\Services\DropXl\DropXlTaxonomy::class);
        // Liczniki zbierane raz: każda ścieżka produktu dolicza się do siebie i do wszystkich przodków
        // (wcześniej: każda kategoria × każda ścieżka — przy tysiącach kategorii trwało to wiele sekund).
        $countByPath = [];
        $googleByPath = [];
        foreach (DropxlProduct::query()->toBase()
            ->selectRaw('category_path, google_category_id, count(*) as n')
            ->groupBy('category_path', 'google_category_id')->get() as $st) {
            $acc = [];
            $n = (int) $st->n;
            $g = (string) $st->google_category_id;
            foreach (explode(' > ', (string) $st->category_path) as $seg) {
                $acc[] = $seg;
                $k = implode(' > ', $acc);
                $countByPath[$k] = ($countByPath[$k] ?? 0) + $n;
                $googleByPath[$k][$g] = ($googleByPath[$k][$g] ?? 0) + $n;
            }
        }
        $selected = DropxlCategory::where('selected', true)->pluck('path')->all();
        $rows = [];
        foreach (DropxlCategory::orderBy('path')->get() as $c) {
            $count = $countByPath[$c->path] ?? 0;
            if ($count === 0) {
                continue;
            }
            $inSelection = false;
            foreach ($selected as $s) {
                if ($c->path === $s || str_starts_with($c->path, $s.' > ')) {
                    $inSelection = true;
                    break;
                }
            }
            if (! $inSelection) {
                continue;
            }
            $google = $googleByPath[$c->path];
            arsort($google);
            $names = [];
            foreach (array_slice(array_keys($google), 0, 3) as $g) {
                $names[] = $taxonomy->name($taxonomy->shopifyCategoryFor((string) $g)) ?? 'brak dopasowania (wyszukiwanie po nazwie)';
            }
            $rows[] = ['category' => $c, 'count' => $count, 'shopify' => array_values(array_unique($names)), 'more' => max(0, count($google) - 3)];
        }

        return $rows;
    }

    public function saveCollections(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'collection' => ['array'], 'collection.*' => ['nullable', 'string', 'max:255'],
            'tags' => ['array'], 'tags.*' => ['nullable', 'string', 'max:500'],
        ]);
        foreach ($data['collection'] ?? [] as $id => $title) {
            DropxlCategory::whereKey((int) $id)->update([
                'collection_title' => trim((string) $title) ?: null,
                'extra_tags' => trim((string) ($data['tags'][$id] ?? '')) ?: null,
            ]);
        }

        return redirect()->route('dropxl.import')->with('status', 'Zapisano kolekcje i tagi dla kategorii.');
    }

    public function repairImported(DropXlImportService $import): RedirectResponse
    {
        @set_time_limit(300);
        try {
            $r = $import->repairCreated();
        } catch (\Throwable $e) {
            return redirect()->route('dropxl.import')->withErrors(['import' => $e->getMessage()]);
        }

        return redirect()->route('dropxl.import')->with('status',
            "Uzupełniono {$r['updated']} szkiców (kategoria, waga, kolekcja)".($r['failed'] ? ", błędy: {$r['failed']}" : '').($r['missing'] ? ", brak w katalogu: {$r['missing']}" : '').'.');
    }

    public function runImport(Request $request, DropXlImportService $import, DropXlCatalogService $catalog): RedirectResponse
    {
        if ($reason = $import->blocker()) {
            return redirect()->route('dropxl.import')->withErrors(['import' => $reason]);
        }
        if ($import->isRunning()) {
            return redirect()->route('dropxl.import')->with('status', 'Import już trwa — postęp widać poniżej.');
        }
        $choice = (string) $request->input('limit', 'wszystkie');
        $picked = DropxlSetting::current()->import_mode !== 'all';
        $available = $picked ? $import->pickedWaiting() : count($import->nextCandidates(1000));
        $count = $choice === 'wszystkie' ? $available : min($available, in_array((int) $choice, [10, 50, 100, 250], true) ? (int) $choice : 10);
        if ($count <= 0) {
            return redirect()->route('dropxl.import')->withErrors(['import' => 'Brak zaznaczonych produktów do importu.']);
        }
        $import->startJob($count);
        // Proces w tle na serwerze; jeśli nie wystartuje, podejmie go harmonogram (co minutę) albo ta strona.
        $catalog->launchInBackground('dropxl:import --kolejka', 'dropxl-import.log');

        return redirect()->route('dropxl.import')->with('status', "Import {$count} produktów ruszył i działa na serwerze — możesz zamknąć stronę, nie przerwie się.");
    }

    /** Krok importu wykonywany przez otwartą stronę, gdy proces w tle nie żyje (zapas na wypadek braku procesu w tle). */
    public function importStep(DropXlImportService $import): JsonResponse
    {
        if ($import->pendingLeft() > 0 && ! $import->workerAlive()) {
            @set_time_limit(120);
            try {
                $import->work(null, 3);
            } catch (\Throwable $e) {
                // błąd jest już w statusie
            }
        }

        return response()->json($import->status() + ['running' => $import->isRunning(), 'left' => $import->pendingLeft()]);
    }

    /** Cena pojedynczego produktu: własny narzut albo stała cena (puste = usuń). */
    public function savePriceRule(Request $request, DropXlPricing $pricing): JsonResponse
    {
        $data = $request->validate([
            'sku' => ['required', 'string', 'max:64', 'exists:dropxl_products,sku'],
            'markup_percent' => ['nullable', 'numeric', 'min:-50', 'max:500'],
            'fixed_price' => ['nullable', 'numeric', 'min:1', 'max:1000000'],
        ]);
        $markup = $data['markup_percent'] ?? null;
        $fixed = $data['fixed_price'] ?? null;
        if ($markup === null && $fixed === null) {
            \App\Models\DropxlPriceRule::where('sku', $data['sku'])->delete();
        } else {
            \App\Models\DropxlPriceRule::updateOrCreate(['sku' => $data['sku']], ['markup_percent' => $fixed !== null ? null : $markup, 'fixed_price' => $fixed]);
        }
        $p = DropxlProduct::where('sku', $data['sku'])->firstOrFail();
        $pricing->productRules(true);
        $q = $pricing->quoteFor($p->sku, $p->category_path, (float) $p->b2b_price, $p->webshop_price, DropxlSetting::current(), $pricing->categoryOverrides());

        return response()->json([
            'price' => $q['price'], 'price_text' => number_format($q['price'], 2, ',', ' ').' zł',
            'profit_text' => number_format($q['profit_net'], 0, ',', ' '),
            'cheaper' => $p->webshop_price !== null && $q['price'] < $p->webshop_price,
            'imported' => DropxlImport::where('sku', $p->sku)->where('status', 'created')->exists(),
        ]);
    }

    /** Zaznacz / odznacz pojedynczy produkt od razu (bez przycisku „Zapisz”). */
    public function togglePick(Request $request): JsonResponse
    {
        $data = $request->validate(['sku' => ['required', 'string', 'max:64'], 'on' => ['required', 'boolean']]);
        if ($data['on']) {
            DropxlPick::firstOrCreate(['sku' => $data['sku']]);
        } else {
            DropxlPick::where('sku', $data['sku'])->delete();
        }

        return response()->json(['ok' => true, 'total' => DropxlPick::count()]);
    }

    public function reports(): View
    {
        return view('dropxl.reports', ['reports' => \App\Models\DropxlReport::select(['id', 'kind', 'state', 'started_at', 'finished_at', 'summary'])
            ->latest('id')->paginate(30)]);
    }

    public function report(\App\Models\DropxlReport $report, Request $request): View
    {
        $items = collect($report->items ?? []);
        $counts = $items->countBy('result')->all();
        $filter = (string) $request->query('wynik', '');
        if ($filter !== '') {
            $items = $items->where('result', $filter);
        }

        return view('dropxl.report', ['report' => $report, 'items' => $items->values(), 'counts' => $counts, 'filter' => $filter]);
    }

    public function cancelImport(DropXlImportService $import): RedirectResponse
    {
        $import->cancel();

        return redirect()->route('dropxl.import')->with('status', 'Zatrzymuję import — skończy bieżący produkt i stanie.');
    }

    public function saveNewStatus(Request $request): RedirectResponse
    {
        $data = $request->validate(['new_status' => ['required', 'in:active,draft']]);
        DropxlSetting::current()->update($data);

        return redirect()->route('dropxl.import')->with('status', $data['new_status'] === 'active'
            ? 'Nowe produkty będą od razu aktywne i opublikowane w kanałach jak Songmics.'
            : 'Nowe produkty będą trafiać jako szkice, bez publikacji.');
    }

    public function activateImported(DropXlImportService $import, DropXlCatalogService $catalog): RedirectResponse
    {
        if ($reason = $import->blocker()) {
            return redirect()->route('dropxl.import')->withErrors(['import' => $reason]);
        }
        if ($import->isRunning()) {
            return redirect()->route('dropxl.import')->with('status', 'Import już trwa.');
        }
        $n = DropxlImport::where('status', 'created')->whereNotNull('shopify_product_id')->whereNull('missing_since')->count();
        $import->markQueued($n, 'activate');
        if (! $catalog->launchInBackground('dropxl:import --aktywuj', 'dropxl-import.log')) {
            @set_time_limit(300);
            try {
                $import->activateCreated();
            } catch (\Throwable $e) {
                return redirect()->route('dropxl.import')->withErrors(['import' => $e->getMessage()]);
            }
        }

        return redirect()->route('dropxl.import')->with('status', 'Aktywuję wcześniej utworzone szkice i publikuję je w kanałach.');
    }

    public function importStatus(DropXlImportService $import): JsonResponse
    {
        return response()->json($import->status() + ['running' => $import->isRunning(), 'left' => $import->pendingLeft(), 'alive' => $import->workerAlive()]);
    }

    public function saveGpsr(Request $request): RedirectResponse
    {
        $data = $request->validate(['gpsr_manufacturer' => ['nullable', 'string', 'max:1000']]);
        DropxlSetting::current()->update(['gpsr_manufacturer' => trim((string) ($data['gpsr_manufacturer'] ?? '')) ?: null]);

        return redirect()->route('dropxl.products')->with('status', 'Zapisano dane producenta do sekcji GPSR.');
    }

    /** Filtry listy pobranych produktów (wspólne dla widoku i „zaznacz wszystkie z filtra”). */
    private function productQuery(Request $request)
    {
        $q = DropxlProduct::query();
        $category = (string) $request->input('kategoria', '');
        if ($category !== '') {
            $q->where(fn ($w) => $w->where('category_path', $category)->orWhere('category_path', 'like', $category.' > %'));
        }
        $search = trim((string) $request->input('szukaj', ''));
        if ($search !== '') {
            foreach (preg_split('/\s+/u', $search) as $word) {
                $q->where(fn ($w) => $w->where('title', 'like', '%'.$word.'%')->orWhere('sku', $word)->orWhere('ean', $word));
            }
        }
        if (is_numeric($request->input('cena_od'))) {
            $q->where('webshop_price', '>=', (float) $request->input('cena_od'));
        }
        if (is_numeric($request->input('cena_do'))) {
            $q->where('webshop_price', '<=', (float) $request->input('cena_do'));
        }
        if ($request->boolean('dostepne')) {
            $q->where('stock', '>', 0);
        }
        $picked = DropxlPick::query()->select('sku');
        if ($request->input('wybrane') === 'tak') {
            $q->whereIn('sku', $picked);
        } elseif ($request->input('wybrane') === 'nie') {
            $q->whereNotIn('sku', $picked);
        }

        return $q;
    }

    /** Zmienia się po każdej zakończonej synchronizacji katalogu (i przy zmianie liczby produktów). */
    private function catalogCacheKey(): string
    {
        $run = DropxlCatalogRun::where('status', 'completed')->latest('id')->first(['id', 'finished_at']);

        return ($run?->id ?? 0).'-'.($run?->finished_at?->timestamp ?? 0).'-'.DropxlProduct::count();
    }

    public const PER_PAGE_OPTIONS = [48, 100, 200];

    /** Ile produktów na stronie: wybór z listy, zapamiętany w sesji (domyślnie 100). */
    private function perPage(Request $request): int
    {
        $n = (int) $request->query('na_stronie', 0);
        if (in_array($n, self::PER_PAGE_OPTIONS, true)) {
            $request->session()->put('dropxl_per_page', $n);

            return $n;
        }
        $saved = (int) $request->session()->get('dropxl_per_page', 100);

        return in_array($saved, self::PER_PAGE_OPTIONS, true) ? $saved : 100;
    }

    /** Pobrane produkty: siatka z miniaturami, filtrami i checkboxami „do importu”. */
    public function products(Request $request): View
    {
        $perPage = $this->perPage($request);
        $products = $this->productQuery($request)->orderByDesc('stock')->orderBy('sku')->paginate($perPage)->withQueryString();
        $skus = $products->pluck('sku')->all();

        // Liczniki zależą tylko od pobranego katalogu — liczymy je raz po każdej synchronizacji, nie przy każdym kliknięciu.
        $catalogKey = $this->catalogCacheKey();
        $paths = \Illuminate\Support\Facades\Cache::remember('dropxl:product_paths:'.$catalogKey, 21600, function (): array {
            // Podkategorie do filtra: wszystkie ścieżki pobranych produktów i ich przodkowie.
            $paths = [];
            foreach (DropxlProduct::query()->toBase()->selectRaw('category_path, count(*) as n')->groupBy('category_path')->get() as $row) {
                $acc = [];
                foreach (explode(' > ', (string) $row->category_path) as $seg) {
                    $acc[] = $seg;
                    $k = implode(' > ', $acc);
                    $paths[$k] = ($paths[$k] ?? 0) + (int) $row->n;
                }
            }
            ksort($paths);

            return $paths;
        });

        return view('dropxl.products', [
            'products' => $products,
            'categories' => $paths,
            'filters' => $request->only(['kategoria', 'szukaj', 'cena_od', 'cena_do', 'dostepne', 'wybrane']),
            'pickedOnPage' => DropxlPick::whereIn('sku', $skus)->pluck('sku')->flip()->all(),
            'importedOnPage' => DropxlImport::whereIn('sku', $skus)->pluck('status', 'sku')->all(),
            'pickedTotal' => DropxlPick::count(),
            'settings' => DropxlSetting::current(),
            'gpsr' => app(\App\Services\DropXl\DropXlGpsr::class),
            'pricing' => $pricing = app(DropXlPricing::class), // jedna instancja: reguły cen wczytane raz, nie dla każdego produktu
            'overrides' => $pricing->categoryOverrides(),
            'rules' => $pricing->productRules(),
            // Kontrola: ile zapisanych produktów nadal zawiera nazwę hurtowni (powinno być 0).
            'brandLeaks' => \Illuminate\Support\Facades\Cache::remember('dropxl:brand_leaks:'.$catalogKey, 21600, fn (): int => DropxlProduct::where(function ($q): void {
                foreach (['title', 'description_html', 'properties_html', 'brand', 'color', 'size'] as $col) {
                    $q->orWhere($col, 'like', '%vida%xl%')->orWhere($col, 'like', '%vdxl%');
                }
            })->count()),
        ]);
    }

    /** Zapis checkboxów z jednej strony listy. */
    public function savePicks(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'visible' => ['array'], 'visible.*' => ['string', 'max:64'],
            'picked' => ['array'], 'picked.*' => ['string', 'max:64'],
        ]);
        $visible = $data['visible'] ?? [];
        $picked = array_values(array_intersect($data['picked'] ?? [], $visible));
        DropxlPick::whereIn('sku', array_diff($visible, $picked))->delete();
        foreach ($picked as $sku) {
            DropxlPick::firstOrCreate(['sku' => $sku]);
        }

        return redirect()->to(url()->previous())->with('status', 'Zapisano wybór na tej stronie. Wybranych do importu: '.DropxlPick::count().'.');
    }

    /** Zaznacz / odznacz wszystkie produkty pasujące do bieżącego filtra. */
    public function pickFiltered(Request $request): RedirectResponse
    {
        $skus = $this->productQuery($request)->limit(5000)->pluck('sku');
        if ($request->input('akcja') === 'odznacz') {
            DropxlPick::whereIn('sku', $skus)->delete();
            $msg = 'Odznaczono '.$skus->count().' produktów.';
        } else {
            $existing = DropxlPick::whereIn('sku', $skus)->pluck('sku')->flip();
            $now = now();
            $rows = $skus->reject(fn ($s) => isset($existing[$s]))->map(fn ($s) => ['sku' => $s, 'created_at' => $now, 'updated_at' => $now])->values()->all();
            foreach (array_chunk($rows, 500) as $chunk) {
                DropxlPick::insert($chunk);
            }
            $msg = 'Zaznaczono '.count($rows).' produktów'.($skus->count() >= 5000 ? ' (limit 5000 na raz)' : '').'.';
        }

        return redirect()->route('dropxl.products', $request->only(['kategoria', 'szukaj', 'cena_od', 'cena_do', 'dostepne', 'wybrane']))
            ->with('status', $msg.' Wybranych do importu: '.DropxlPick::count().'.');
    }
}
