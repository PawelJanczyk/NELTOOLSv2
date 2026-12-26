# NELTOOLS 2.0 — synchronizacja Songmics → Shopify (NELHOME.pl)

Czyste repo Laravel 12 zbudowane pod jeden główny proces:

**Songmics CSV → porównanie ze Shopify → aktualizacja stanów/cen → nowe produkty (draft) → raport**

## Stan projektu (etap 4 — tworzenie produktów)

Zrobione i przetestowane (52 testy):
- Parser, kalkulator cen, ShopifyClient (GraphQL), matcher z filtrem dostawcy (vidaXL pomijany).
- **ProductContentBuilder** — buduje tytuł (czyszczenie z SKU/marki/sztucznych kolorów),
  opis z doklejoną marką NELHOME.pl, tagi z kategorii. Reguła „gotowy do publikacji"
  (zdjęcie + cena + kategoria + stock>0 → active; brak czegoś → draft).
- **ShopifyClient::createProduct** — realne tworzenie produktu (wariant, cena, stan, zdjęcia, status).
- **Limit tworzenia na przebieg** — bezpieczny test pierwszej partii (np. 5 szt.).
- Panel: pełny (dashboard, synchronizacja, ustawienia, raporty, eksport CSV).
- Bezpiecznik zapisów: `SHOPIFY_ENABLE_WRITES` — dry-run dopóki false.

Zweryfikowane na żywym sklepie NELHOME.pl (dry-run): 5430 w CSV, 2073 vidaXL pominięte,
1126 missing, 1356 existing, 4074 do dodania.

## Następny etap (5)
- Warstwa AI (GPT-4.1 mini): przełączniki tytuły/opisy ON/OFF, wyliczanie kosztu przed
  uruchomieniem, tryb testowy na kilku produktach.
- Mapowanie kategorii Songmics → taksonomia Shopify (ID typu hg-...).
- Ekran decyzji dla possible_match.

## Oznaczenie dostawcy
Każdy produkt ma ukryte metapole `nelhome.supplier` (np. `songmics`, w przyszłości `dropxl`).
Klient go nie widzi. Produkty z pliku Songmics są oznaczane przy tworzeniu, a starsze
dostają oznaczenie przy pierwszej synchronizacji, w której zostaną dopasowane po SKU.
Zerowanie stanu i draft „zniknionych z pliku” dotyczą WYŁĄCZNIE produktów oznaczonych `songmics`.

## DropXL (w budowie)
Etap 1: `php artisan dropxl:catalog` (codziennie o DROPXL_CATALOG_TIME) pobiera katalog z adresu
`DROPXL_FEED_URL` (.env — link zawiera prywatny klucz), czyta ZIP strumieniowo (~430 tys. produktów,
~1,5 min), buduje drzewo kategorii z licznikami i zapisuje produkty tylko z kategorii zaznaczonych
w panelu (zakładka DropXL). Nic nie wysyła do Shopify. Wymaga rozszerzenia PHP `zip`.

## Zasady bezpieczeństwa (nie łamać!)
- `SHOPIFY_ENABLE_WRITES=false` dopóki raporty dry-run nie zostaną zatwierdzone.
- Żadnych duplikatów — porównanie po SKU/Origin SKU/EAN przed jakimkolwiek tworzeniem.
- Nowe produkty tylko jako **draft**.
- Nie aktualizujemy tytułów, opisów, handle, zdjęć, SEO istniejących produktów.
- Produkty zniknięte z CSV: stock 0, bez usuwania (ochrona Google Merchant Center).
- Produkty bez zdjęć pomijamy.
- Product Category = samo ID taksonomii (np. `hg-10-16-1-6-2`), bez prefiksu gid://.

## Allegro
Zakładka `Allegro`: oferty z wybranych produktów (po SKU), osobna cena (procent albo stała), stany i ceny co 15 min, zamówienia do Shopify.
- Logowanie i klucze w panelu. `ALLEGRO_SANDBOX=true` w `.env` przełącza na środowisko próbne Allegro.
- Zamówienia mają w Shopify tag i źródło `allegro`. Raporty reklam powinny je pomijać.
- Shopify: aplikacja potrzebuje `write_orders` i `read_orders`.
- Ręcznie: `php artisan allegro:sync --teraz`.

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
