# NELTOOLS 2.0 — synchronizacja Songmics → Shopify (NELHOME.pl)

Czyste repo Laravel 12 zbudowane pod jeden główny proces:

**Songmics CSV → porównanie ze Shopify → aktualizacja stanów/cen → nowe produkty (draft) → raport**

## Stan projektu (etap 1 z MVP)

Zrobione i przetestowane:
- `app/Services/SongmicsCsvParser.php` — dedykowany parser pliku songmics-product-2b (31 kolumn),
  walidacja formatu, obsługa BOM, deduplikacja SKU, statusy invalid. Wspólny dla URL i uploadu.
- `app/Services/PriceCalculator.php` — rabat dostawcy (18%) → marża → zaokrąglenie
  (none / x.99 / 4.99-9.99 / 9.99 / pełne zł).
- Migracje: `sync_settings`, `sync_runs`, `sync_products`, `missing_products`.
- Modele: SyncSetting, SyncRun, SyncProduct, MissingProduct.
- Testy jednostkowe: `./vendor/bin/phpunit tests/Unit` (17 testów).

Zweryfikowane na realnym pliku: 5430 produktów, 0 błędów parsowania.

## Następne etapy
1. ShopifyClient (GraphQL Admin API 2026-04) — pobranie produktów/wariantów z paginacją.
2. ProductMatcher — porównanie po SKU → Origin SKU → EAN, wykrywanie possible_match.
3. SongmicsSyncService + `php artisan songmics:sync` + scheduler.
4. Panel: ustawienia, Uruchom teraz, raport różnic, historia, eksport CSV.
5. Zapisy do Shopify (stock dla existing, nowe jako draft) — dopiero po testach dry-run.

## Zasady bezpieczeństwa (nie łamać!)
- `SHOPIFY_ENABLE_WRITES=false` dopóki raporty dry-run nie zostaną zatwierdzone.
- Żadnych duplikatów — porównanie po SKU/Origin SKU/EAN przed jakimkolwiek tworzeniem.
- Nowe produkty tylko jako **draft**.
- Nie aktualizujemy tytułów, opisów, handle, zdjęć, SEO istniejących produktów.
- Produkty zniknięte z CSV: stock 0, bez usuwania (ochrona Google Merchant Center).
- Produkty bez zdjęć pomijamy.
- Product Category = samo ID taksonomii (np. `hg-10-16-1-6-2`), bez prefiksu gid://.

## Deploy na cyberFolks
Aplikacja: `/home/joniu/apps/nelhome-tools-v2` (proponowana nowa ścieżka).
Przy rsync do `public_html/tools` NIE nadpisywać `.htaccess` ani `index.php`:

```
rsync -av --exclude='.htaccess' --exclude='index.php' public/ /home/joniu/domains/kalame.pl/public_html/tools/
```

## Lokalne uruchomienie
```
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate
php artisan serve
```
