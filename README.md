# NELTOOLS 2.0 — synchronizacja Songmics → Shopify (NELHOME.pl)

Czyste repo Laravel 12 zbudowane pod jeden główny proces:

**Songmics CSV → porównanie ze Shopify → aktualizacja stanów/cen → nowe produkty (draft) → raport**

## Stan projektu (etap 3 z MVP — panel gotowy)

Zrobione i przetestowane (40 testów):
- **Parser** `SongmicsCsvParser` — 31 kolumn, walidacja, BOM, deduplikacja SKU.
- **Ceny** `PriceCalculator` — rabat → marża → zaokrąglenie (5 trybów).
- **Shopify** `ShopifyClient` — GraphQL Admin API 2026-04, paginacja, rate limity, bezpiecznik zapisów.
- **Matcher** `ProductMatcher` — SKU → Origin SKU → EAN, wykrywanie possible_match (O(n)).
- **Orkiestracja** `SongmicsSyncService` + komenda `php artisan songmics:sync` + scheduler.
- **Panel webowy** (Blade, bez builda — działa na czystym PHP):
  - logowanie admina (ADMIN_EMAIL / ADMIN_PASSWORD),
  - Dashboard z bannerem trybu (dry-run / live) i statystykami,
  - Synchronizacja: Uruchom teraz / Test pobrania / Import ręczny CSV,
  - Ustawienia: URL, rabat, marża, zaokrąglenie (z podglądem ceny na żywo), automat, produkty zniknięte,
  - Raporty: historia + szczegóły z filtrowaniem po statusie i eksportem CSV.

Zweryfikowane na realnym pliku: 5430 produktów, e2e dry-run w 7,3 s.

## Następne etapy
1. `ProductCreator` — realne tworzenie draftów nowych produktów w Shopify (Product Category jako ID taksonomii).
2. Ekran decyzji dla `possible_match` (to ten sam / dodaj jako nowy / pomiń).
3. Logika archiwizacji produktów znikniętych po X dniach.
4. Pierwszy dry-run na żywym sklepie z prawdziwym tokenem (zapisy dalej wyłączone).

## Pierwsze uruchomienie panelu
```
composer install
cp .env.example .env && php artisan key:generate
touch database/database.sqlite && php artisan migrate
# ustaw w .env: ADMIN_EMAIL, ADMIN_PASSWORD
php artisan serve
```
Wejdź na http://127.0.0.1:8000/login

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
