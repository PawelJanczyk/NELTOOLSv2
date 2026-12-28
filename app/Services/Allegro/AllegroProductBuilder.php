<?php

namespace App\Services\Allegro;

use App\Models\AllegroOffer;
use App\Models\SyncProduct;
use App\Models\SyncSetting;
use App\Services\ShopifyClient;
use Throwable;

/**
 * Przygotowuje dane produktu dla Allegro z danych sklepu, z pomocą AI.
 *
 * Zasady:
 *  - AI tylko wybiera i przepisuje: wartości słownikowe muszą być na liście Allegro,
 *    a liczby i teksty muszą występować w tytule lub opisie produktu (dopuszczamy zmianę jednostki),
 *  - kod EAN, marka i kod producenta są wpisywane bez udziału AI,
 *  - gdy brakuje danych wymaganych, produkt nie jest wystawiany, a panel pokazuje, czego brakuje.
 */
class AllegroProductBuilder
{
    private const CONDITION = '11323'; // „Stan”; bez podania Allegro przyjmuje „Nowy”

    private const MAX_IMAGES = 16;

    /** Słowa, które Allegro dopuszcza na zdjęciach obok liczb: jednostki i marki. */
    private const IMAGE_WORDS = '/\b(vasagle|songmics|by|home|feandrea|vidaxl|mm|cm|kg|lbs?|inch(es)?|max|min|ce|fsc|gs|t[uü]v|x|l|m|g|w|v)\b/iu';

    /** @var array<string, array> parametry kategorii pobrane w tym przebiegu */
    private array $parameters = [];

    /** @var array<int, array> */
    private array $shop = [];

    public function __construct(
        private readonly AllegroClient $allegro,
        private readonly AllegroAi $ai,
        private readonly ShopifyClient $shopify,
    ) {}

    public function isConfigured(): bool
    {
        return $this->ai->isConfigured();
    }

    /** @return array{html: string, images: array<int, string>} */
    public function shopContent(AllegroOffer $o): array
    {
        if (isset($this->shop[$o->id])) {
            return $this->shop[$o->id];
        }
        $data = $this->shopify->graphql(
            'query($id: ID!) { product(id: $id) { descriptionHtml media(first: 16, query: "media_type:IMAGE") { nodes { preview { image { url } } } } } }',
            ['id' => $o->shopify_product_id],
        )['product'] ?? [];

        return $this->shop[$o->id] = [
            'html' => AllegroContent::description((string) ($data['descriptionHtml'] ?? ''), [(string) SyncSetting::current()->delivery_note]),
            'images' => array_slice(array_values(array_filter(array_map(fn ($m) => $m['preview']['image']['url'] ?? null, $data['media']['nodes'] ?? []))), 0, self::MAX_IMAGES),
        ];
    }

    /**
     * Zdjęcia wielu produktów jednym zapytaniem (do strony z zatrzymanymi).
     *
     * @param iterable<AllegroOffer> $offers
     * @return array<string, array<int, string>> produkt w Shopify => adresy zdjęć
     */
    public function photos(iterable $offers): array
    {
        $out = [];
        foreach (collect($offers)->pluck('shopify_product_id')->unique()->chunk(20) as $ids) {
            $nodes = $this->shopify->graphql('query($ids: [ID!]!) { nodes(ids: $ids) { ... on Product { id media(first: 16, query: "media_type:IMAGE") { nodes { preview { image { url } } } } } } }',
                ['ids' => $ids->values()->all()])['nodes'] ?? [];
            foreach (array_filter($nodes) as $n) {
                $out[$n['id']] = array_values(array_filter(array_map(fn ($m) => $m['preview']['image']['url'] ?? null, $n['media']['nodes'] ?? [])));
            }
        }

        return $out;
    }

    /**
     * Wybiera z katalogu Allegro ten sam produkt, co w sklepie.
     *
     * @param array<int, array> $products produkty z GET /sale/products
     * @return array{index: ?int, reason: string}
     */
    public function pickFromCatalog(AllegroOffer $o, array $products): array
    {
        $images = [];
        $add = function (string $label, string $url) use (&$images): void {
            try {
                $images[$label] = $this->ai->image($url);
            } catch (Throwable) {
                // porównujemy bez tego zdjęcia
            }
        };
        if ($shop = $this->shopContent($o)['images'][0] ?? $o->image) {
            $add('Zdjęcie z naszego sklepu', self::small($shop));
        }
        $list = '';
        foreach (array_values($products) as $i => $p) {
            $n = $i + 1;
            $params = collect($p['parameters'] ?? [])->map(fn ($x) => ($x['name'] ?? '').': '.implode(', ', (array) ($x['valuesLabels'] ?? $x['values'] ?? [])).(isset($x['valuesLabels']) ? '' : ($x['unit'] ?? '')))->implode('; ');
            $list .= "{$n}. {$p['name']} | kategoria: ".implode(' > ', array_column($p['category']['path'] ?? [], 'name'))." | {$params}\n";
            if ($i < 5 && ! empty($p['images'][0]['url'])) {
                $add("Zdjęcie produktu {$n} z katalogu", $p['images'][0]['url']);
            }
        }
        $system = 'Porównujesz produkt ze sklepu z produktami, które Allegro wskazało dla naszego kodu EAN, więc zwykle to ten sam towar. '
            .'Najpierw porównaj zdjęcia. Jeśli pokazują ten sam przedmiot (ten sam kształt i budowę), wybierz ten produkt, także gdy inaczej nazwano kolor, '
            .'zdjęcie jest inaczej ujęte, różni się kod producenta, marka to „bez marki”, nazwa jest ogólna, brakuje danych, zamieniono szerokość z głębokością '
            .'albo użyto innej jednostki (1817 mm to 181,7 cm, przelicz przed porównaniem). Vasagle, Songmics i Feandrea to marki jednego producenta. '
            .'Odrzuć produkt, gdy na zdjęciu jest wyraźnie inny model lub kolor. Takie samo zdjęcie nie wystarczy, bo karta może mieć błędne dane, '
            .'które zobaczy kupujący, dlatego dla wybranego produktu oceń osobno: '
            .'category_ok: czy nazwa i kategoria na Allegro dotyczą tego rodzaju towaru (łóżko w kategorii podstawek pod kadzidła to false); '
            .'quantity_ok: czy liczba sztuk w zestawie jest taka sama (brak danych to true); '
            .'size_ok: czy wymiary i pojemność różnią się najwyżej o 10% (brak danych to true). '
            .'Zwróć wyłącznie JSON: {"choice": numer albo 0, "category_ok": true/false, "quantity_ok": true/false, "size_ok": true/false, '
            .'"reason": "gdy coś się nie zgadza, jedno krótkie zdanie po polsku, co dokładnie"}.';
        $text = $this->facts($o)."\nKod producenta: {$o->sku}\n\nKatalog Allegro:\n".$list;
        $res = $this->ai->ask($system, $text, $images, true);
        $choice = (int) ($res['choice'] ?? 0);

        $reason = trim((string) ($res['reason'] ?? '')) ?: 'produkt w katalogu nie zgadza się z naszym';
        if ($choice < 1 || $choice > count($products)) {
            return ['index' => null, 'reason' => $reason];
        }
        if ($brand = self::foreignBrand(array_values($products)[$choice - 1])) {
            return ['index' => null, 'reason' => "karta Allegro ma markę innej firmy ({$brand})."];
        }
        foreach (['category_ok', 'quantity_ok', 'size_ok'] as $check) {
            if (($res[$check] ?? true) === false) {
                return ['index' => null, 'reason' => $reason];
            }
        }

        return ['index' => $choice - 1, 'reason' => ''];
    }

    /** Marka na karcie Allegro, jeśli należy do innej firmy niż nasi producenci. */
    private static function foreignBrand(array $product): ?string
    {
        foreach ($product['parameters'] ?? [] as $x) {
            $brand = trim((string) (((array) ($x['valuesLabels'] ?? $x['values'] ?? []))[0] ?? ''));
            if (mb_strtolower((string) ($x['name'] ?? '')) === 'marka' && $brand !== '') {
                return preg_match('/songmics|vasagle|feandrea|vidaxl|euziel|bez marki|^(inn[aey]|brak|nieokreślon[aey]|no ?name|-)$/iu', $brand) ? null : $brand;
            }
        }

        return null;
    }

    /** Uzupełnia parametry, których wymaga kategoria, a których nie ma produkt w katalogu. */
    public function completeCatalogProduct(AllegroOffer $o, array $product): array
    {
        $category = (string) ($product['category']['id'] ?? '');
        if ($category === '') {
            return [];
        }
        $have = collect($product['parameters'] ?? [])->filter(fn ($p) => ($p['values'] ?? $p['valuesIds'] ?? $p['valuesLabels'] ?? $p['rangeValue'] ?? []) !== [])
            ->pluck('id')->map(strval(...))->all();
        $missing = array_filter($this->categoryParameters($category),
            fn ($p) => self::isRequired($p) && (string) $p['id'] !== self::CONDITION && ! in_array((string) $p['id'], $have, true));
        if ($missing === []) {
            return [];
        }
        [$productParams, $offerParams] = $this->fill($o, $missing);

        return array_filter(['product' => $productParams ? ['parameters' => $productParams] : null, 'offer' => $offerParams]);
    }

    /**
     * Komplet danych do założenia nowego produktu w katalogu Allegro.
     *
     * @param array{id: string, path: string}|null $category narzucona przez Allegro; null = dobiera ją AI
     */
    public function newProduct(AllegroOffer $o, ?array $category = null): array
    {
        $category ??= $this->pickCategory($o);
        $params = array_filter($this->categoryParameters($category['id']), fn ($p) => (string) $p['id'] !== self::CONDITION
            && (self::isRequired($p) || (($p['options']['describesProduct'] ?? false) && count($p['dictionary'] ?? []) <= 150)));
        [$productParams, $offerParams] = $this->fill($o, $params);
        $name = AllegroContent::title($o->title);
        $brand = $this->brand($o);
        if ($brand && mb_stripos($name, $brand) === false && mb_strlen($name.' '.$brand) <= 75) {
            $name .= ' '.$brand;
        }

        return [
            'product' => ['name' => $name, 'category' => ['id' => $category['id']], 'parameters' => $productParams],
            'offer' => $offerParams,
            'category' => $category['path'],
        ];
    }

    /**
     * Zdjęcia, które Allegro przyjmie: bez napisów (wolno pokazać markę, liczby i jednostki).
     *
     * @param array<int, string> $urls
     * @return array<int, string>
     */
    public function cleanImages(array $urls): array
    {
        if ($urls === []) {
            return [];
        }
        // każde zdjęcie osobno: przy kilku naraz AI myli, na którym jest napis
        $clean = [];
        foreach ($urls as $url) {
            if ($this->isCleanImage($url)) {
                $clean[] = $url;
            }
        }
        // zwykły model czasem bierze napis na opakowaniu za dodany; główne zdjęcia ocenia wtedy dokładniejszy
        foreach ($clean === [] ? array_slice($urls, 0, 3) : [] as $url) {
            if ($this->isCleanImage($url, true)) {
                $clean[] = $url;
            }
        }
        if ($clean === []) {
            throw new AllegroPhotosMissing('Na wszystkich zdjęciach w sklepie są napisy, a Allegro takie odrzuca. Wybierz zdjęcia sam albo dodaj w sklepie zdjęcie bez napisów.');
        }

        return $clean;
    }

    private function isCleanImage(string $url, bool $precise = false): bool
    {
        $res = $this->ai->ask(
            'Sprawdzasz zdjęcie produktu przed wystawieniem na Allegro, które odrzuca zdjęcia z napisami i grafiką dodaną w programie graficznym. '
            .'Przepisz tylko tekst nałożony na zdjęcie (nagłówki, hasła, podpisy, wymiary, logo). Pomiń tekst, który jest częścią sfotografowanych przedmiotów: '
            .'na opakowaniach, ekranach, książkach, przyciskach. Oceń też, czy nałożono ikony, plakietki, ramki albo złożono kilka ujęć w jedną planszę. '
            .'Linie wymiarowe z liczbami i samo logo marki nie są ikonami. '
            .'Zwróć wyłącznie JSON: {"overlay_text": "tekst albo pusty", "icons": true/false}.',
            'Sprawdź to zdjęcie.', ['Zdjęcie' => $this->ai->image(self::small($url, 1000))], $precise);

        // niepełna ocena liczy się jak napis: lepiej wysłać mniej zdjęć niż stracić ofertę
        return ($res['icons'] ?? true) === false && self::isAllowedText((string) ($res['overlay_text'] ?? 'brak oceny'));
    }

    public static function isAllowedText(string $text): bool
    {
        return ! preg_match('/\p{L}{2,}/u', preg_replace(self::IMAGE_WORDS, ' ', preg_replace('/(?<=\d)(?=\p{L})/u', ' ', $text)));
    }

    /** @return array{id: string, path: string} */
    private function pickCategory(AllegroOffer $o): array
    {
        $brandless = trim(preg_replace('/\b(vasagle|songmics|feandrea|vidaxl)\b/iu', '', AllegroContent::title($o->title)));
        $short = (string) ($this->ai->ask('Podaj krótką polską nazwę rodzaju towaru, 1–3 słowa, bez marki, koloru i wymiarów, np. "szafka na buty". Zwróć wyłącznie JSON: {"name": "..."}.',
            $o->title)['name'] ?? '');
        $options = [];
        foreach (array_unique(array_filter([$brandless, trim($short)])) as $phrase) {
            $res = $this->allegro->get('/sale/matching-categories', ['name' => $phrase]);
            foreach ($res['matchingCategories'] ?? $res['matching_categories'] ?? [] as $c) {
                $path = [];
                for ($x = $c; is_array($x); $x = $x['parent'] ?? null) {
                    array_unshift($path, $x['name'] ?? '');
                }
                $options[(string) $c['id']] = implode(' > ', $path);
            }
        }
        if ($options === []) {
            throw new AllegroDataMissing('Allegro nie podpowiedziało żadnej kategorii dla tego produktu.');
        }
        $ids = array_keys($options);
        $list = implode("\n", array_map(fn ($i, $path) => ($i + 1).'. '.$path, array_keys($ids), array_values($options)));
        $choice = (int) ($this->ai->ask('Wybierz jedną kategorię Allegro, w której klient szukałby tego towaru. Zwróć wyłącznie JSON: {"choice": numer z listy albo 0, gdy żadna nie pasuje}.',
            $this->facts($o)."\n\nKategorie:\n".$list)['choice'] ?? 0);
        if (! isset($ids[$choice - 1])) {
            throw new AllegroDataMissing('Żadna z kategorii podpowiedzianych przez Allegro nie pasuje do produktu: '.implode('; ', $options).'.');
        }

        return ['id' => (string) $ids[$choice - 1], 'path' => $options[$ids[$choice - 1]]];
    }

    /**
     * @param array<int, array> $defs parametry kategorii do wypełnienia
     * @return array{0: array<int, array>, 1: array<int, array>} parametry produktu i parametry oferty
     */
    private function fill(AllegroOffer $o, array $defs): array
    {
        $values = $ask = [];
        foreach ($defs as $p) {
            $id = (string) $p['id'];
            $name = mb_strtolower((string) $p['name']);
            $own = match (true) {
                (bool) ($p['options']['isGTIN'] ?? false) || str_starts_with($name, 'ean') => $o->ean,
                $name === 'marka' => $this->brand($o),
                $name === 'kod producenta' => $o->sku,
                $name === 'kolekcja' && self::isRequired($p) => 'brak', // nasi producenci nie podają kolekcji
                default => false,
            };
            if ($own === false) {
                $ask[$id] = $p;
            } elseif ($own && $v = self::value($p, [$own], null)) {
                $values[$id] = $v;
            }
        }
        if ($ask !== []) {
            $source = $this->facts($o);
            $values += $this->answer($ask, $source);
            // czego wymaganego nie ma w opisie, bywa na zdjęciach z wymiarami od producenta
            $missing = array_filter($ask, fn ($p, $id) => self::isRequired($p) && ! isset($values[$id]), ARRAY_FILTER_USE_BOTH);
            if ($missing !== [] && $photos = $this->photoFacts($o)) {
                $values += $this->answer($missing, $source."\nDane ze zdjęć producenta:\n".$photos);
            }
        }
        $defs = collect($defs)->keyBy(fn ($p) => (string) $p['id']);
        // wartości zależne (np. model od marki) muszą pasować do wybranej wartości nadrzędnej
        foreach ($values as $id => $v) {
            $parent = (string) ($defs[$id]['options']['dependsOnParameterId'] ?? '');
            if ($parent === '' || empty($v['valuesIds'])) {
                continue;
            }
            foreach ($defs[$id]['dictionary'] ?? [] as $d) {
                $needs = $d['dependsOnValueIds'] ?? [];
                if (in_array((string) $d['id'], $v['valuesIds'], true) && $needs !== [] && ! array_intersect($needs, $values[$parent]['valuesIds'] ?? [])) {
                    unset($values[$id]);
                    break;
                }
            }
        }
        $missing = $defs->filter(fn ($p, $id) => self::isRequired($p) && ! isset($values[$id]))->pluck('name')->all();
        if ($missing !== []) {
            throw new AllegroDataMissing('Allegro wymaga danych, których nie ma w opisie w sklepie: '.implode(', ', $missing).'. Nie ma ich też na zdjęciach. Dopisz je w „Zatrzymane produkty”.');
        }
        [$product, $offer] = collect($values)->partition(fn ($v, $id) => $defs[$id]['options']['describesProduct'] ?? false);

        return [$product->values()->all(), $offer->values()->all()];
    }

    /**
     * Wartości parametrów wybrane przez AI z podanego tekstu i sprawdzone z tym tekstem.
     *
     * @param array<string, array> $ask
     * @return array<string, array>
     */
    private function answer(array $ask, string $source): array
    {
        $answers = $this->ai->ask(
            'Wypełniasz parametry produktu na Allegro wyłącznie na podstawie podanych danych. Nie zgaduj: gdy danych nie ma wprost w tekście, zwróć null. '
            .'Przy parametrze z listą wybierz wartości dokładnie tak, jak są zapisane na liście (kolor i materiał dopasuj do najbliższej pozycji). '
            .'Gdy parametr jest wymagany, a na liście jest pozycja typu „inny” lub „nie dotyczy”, użyj jej, jeśli żadna inna nie pasuje; zamiast „inny” możesz podać słowo z opisu. '
            .'Liczby podawaj bez jednostki, przeliczone na jednostkę parametru, z kropką dziesiętną. Szerokość, głębokość i wysokość dotyczą całego złożonego produktu. '
            .'Zwróć wyłącznie JSON: {"values": {"id parametru": ["wartość"] albo null}}.',
            $source."\n\nParametry:\n".implode("\n", array_map(self::describe(...), $ask)))['values'] ?? [];
        $values = [];
        foreach ($ask as $id => $p) {
            $raw = $answers[$id] ?? null;
            $raw = array_values(array_filter(array_map(fn ($v) => is_scalar($v) ? trim((string) $v) : '', (array) $raw), fn ($v) => $v !== ''));
            if ($raw !== [] && $v = self::value($p, $raw, $source)) {
                $values[$id] = $v;
            }
        }

        return $values;
    }

    /** Wymiary i dane techniczne przepisane ze zdjęć w sklepie, po jednym w wierszu. */
    private function photoFacts(AllegroOffer $o): string
    {
        $facts = [];
        foreach ($this->shopContent($o)['images'] as $url) {
            try {
                $res = $this->ai->ask('Odczytujesz dane ze zdjęcia produktu. Przepisz tylko wymiary i dane techniczne, które są napisane na zdjęciu. '
                    .'Przy każdej liczbie napisz, co dokładnie mierzy, np. „wysokość siedziska 45 cm”. Gdy nie masz pewności, co mierzy, pomiń ją. Niczego nie szacuj. '
                    .'Zwróć wyłącznie JSON: {"facts": ["...", "..."]}.',
                    'Produkt: '.$o->title, ['Zdjęcie' => $this->ai->image(self::small($url, 1000))]);
            } catch (Throwable) {
                continue; // brakujące dane i tak pokaże panel
            }
            array_push($facts, ...array_filter((array) ($res['facts'] ?? []), is_string(...)));
        }

        return implode("\n", array_unique($facts));
    }

    /** Sprawdza wartość z zasadami parametru; null = nie do przyjęcia. */
    private static function value(array $p, array $raw, ?string $source): ?array
    {
        $r = $p['restrictions'] ?? [];
        if (($r['range'] ?? false) === true) {
            return null;
        }
        $id = (string) $p['id'];
        if (($p['type'] ?? '') === 'dictionary') {
            $raw = ($r['multipleChoices'] ?? false) ? $raw : array_slice($raw, 0, 1);
            // pozycja typu „inny” wymaga podania własnej wartości
            $other = (string) ($p['options']['ambiguousValueId'] ?? '');
            $custom = ($p['options']['customValuesEnabled'] ?? false) && $other !== '';
            $ids = [];
            foreach ($raw as $v) {
                foreach ($p['dictionary'] ?? [] as $d) {
                    if (mb_strtolower(trim((string) $d['value'])) === mb_strtolower($v)) {
                        if ($custom && (string) $d['id'] === $other) {
                            break; // sama „inna” bez wartości zostałaby odrzucona
                        }
                        $ids[] = (string) $d['id'];
                        break;
                    }
                }
            }
            if ($ids !== []) {
                return ['id' => $id, 'valuesIds' => array_values(array_unique($ids))];
            }
            if (! $custom) {
                return null;
            }

            // własna wartość: dane pewne (marka) albo słowa z opisu; „inny” od AI tylko przy parametrze wymaganym
            return $source === null || mb_stripos($source, $raw[0]) !== false || self::isRequired($p)
                ? ['id' => $id, 'valuesIds' => [$other], 'values' => [mb_substr($raw[0], 0, 50)]] : null;
        }
        if (in_array($p['type'] ?? '', ['integer', 'float'], true)) {
            $v = str_replace([',', ' '], ['.', ''], $raw[0]);
            if (! is_numeric($v) || $source !== null && ! self::numberInText((float) $v, $source)) {
                return null;
            }
            $v = $p['type'] === 'integer' ? (float) round((float) $v) : round((float) $v, (int) ($r['precision'] ?? 2));
            if ((isset($r['min']) && $v < $r['min']) || (isset($r['max']) && $v > $r['max'])) {
                return null;
            }

            return ['id' => $id, 'values' => [(string) $v]];
        }
        if ($source !== null && mb_stripos($source, $raw[0]) === false) {
            return null;
        }
        $v = mb_substr($raw[0], 0, (int) ($r['maxLength'] ?? 100));

        return mb_strlen($v) < (int) ($r['minLength'] ?? 1) ? null : ['id' => $id, 'values' => [$v]];
    }

    public static function numberInText(float $v, string $text): bool
    {
        preg_match_all('/\d+(?:[.,]\d+)?/', $text, $m);
        foreach ($m[0] as $n) {
            $n = (float) str_replace(',', '.', $n);
            foreach ([1, 10, 100, 1000, 0.1, 0.01, 0.001] as $unit) {
                if (abs($n * $unit - $v) < 0.0001) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function describe(array $p): string
    {
        $line = "{$p['id']}: {$p['name']}".(empty($p['unit']) ? '' : " [{$p['unit']}]").(self::isRequired($p) ? ' (wymagany)' : '');
        if (($p['type'] ?? '') !== 'dictionary') {
            return $line.', '.(in_array($p['type'] ?? '', ['integer', 'float'], true) ? 'liczba' : 'tekst');
        }

        return $line.', '.(($p['restrictions']['multipleChoices'] ?? false) ? 'jedna lub kilka z listy: ' : 'jedna z listy: ')
            .implode(' | ', array_column(array_slice($p['dictionary'] ?? [], 0, 500), 'value'));
    }

    private static function isRequired(array $p): bool
    {
        return ($p['required'] ?? false) || ($p['requiredForProduct'] ?? false);
    }

    private function categoryParameters(string $category): array
    {
        return $this->parameters[$category] ??= $this->allegro->get("/sale/categories/{$category}/parameters")['parameters'] ?? [];
    }

    private function brand(AllegroOffer $o): ?string
    {
        if ($o->supplier === 'dropxl') {
            return 'vidaXL';
        }
        $feed = (string) SyncProduct::where('sku', $o->sku)->whereNotNull('brand')->latest('id')->value('brand');
        foreach ([$feed, $o->title] as $text) {
            if (preg_match('/\b(vasagle|feandrea|songmics)/iu', $text, $m)) {
                return mb_strtoupper($m[1]);
            }
        }

        return null;
    }

    /** Wszystko, co wiemy o produkcie; tylko na tym AI może się opierać. */
    private function facts(AllegroOffer $o): string
    {
        $feed = SyncProduct::where('sku', $o->sku)->latest('id')->first(['title', 'category']);
        $html = $this->shopContent($o)['html'];
        $text = trim(html_entity_decode(strip_tags(preg_replace('#</(p|li|h1|h2)>#', "$0\n", $html)), ENT_QUOTES | ENT_HTML5));

        return implode("\n", array_filter([
            'Nasz produkt: '.$o->title,
            'Marka: '.($this->brand($o) ?? 'nieznana'),
            $feed?->title ? 'Nazwa u producenta: '.$feed->title : null,
            $feed?->category ? 'Kategoria u producenta: '.$feed->category : null,
            'Opis: '.mb_substr($text, 0, 6000),
            $o->notes ? 'Dane dopisane przez sprzedawcę (najważniejsze): '.$o->notes : null,
        ]));
    }

    private static function small(string $url, int $width = 600): string
    {
        return str_contains($url, 'cdn.shopify.com') ? $url.(str_contains($url, '?') ? '&' : '?').'width='.$width : $url;
    }
}
