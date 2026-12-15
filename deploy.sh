#!/usr/bin/env bash
# Bezpieczne wdrożenie NELTOOLS (tools.kalame.pl) na serwerze cyber_Folks.
#
# Zwykle uruchamia je GitHub Actions (.github/workflows/deploy.yml) przez SSH.
# Ręcznie, na serwerze:
#   bash deploy.sh                 -> wdroż najnowszy kod z gałęzi produkcyjnej
#   bash deploy.sh cofnij          -> wróć do wersji sprzed ostatniego wdrożenia
#   bash deploy.sh cofnij <commit> -> wróć do wskazanego commita
#
# Zasady (nie zmieniać bez uzgodnienia):
#  - tylko "fast-forward" (git merge --ff-only), nigdy nie nadpisuje lokalnych zmian,
#  - przed każdą zmianą kopia kodu (tar.gz), przed migracjami kopia bazy (mysqldump),
#  - migracje tylko gdy przyszły nowe pliki migracji,
#  - NIGDY "php artisan optimize:clear" ani "cache:clear" (kasują zapisany token Shopify),
#  - .env nie jest ruszany.
#
# Cały skrypt jest w funkcji main, żeby bash wczytał go w całości zanim
# git podmieni ten plik na dysku.

main() {
  set -euo pipefail

  local APP_DIR="${NELTOOLS_APP_DIR:-/home/joniu/apps/neltools-v2}"
  local BRANCH="${NELTOOLS_BRANCH:-serwer-2026-12-15}"
  local BACKUP_DIR="${NELTOOLS_BACKUP_DIR:-$HOME/neltools-kopie}"
  local STAMP; STAMP="$(date +%Y%m%d-%H%M%S)"
  local MODE="${1:-wdroz}"
  local TARGET_ARG="${2:-}"

  log() { echo "[$(date +%H:%M:%S)] $*"; }
  fail() { echo "BŁĄD: $*" >&2; exit 1; }

  cd "$APP_DIR" || fail "brak katalogu $APP_DIR"
  mkdir -p "$BACKUP_DIR"

  # Jedno wdrożenie naraz.
  exec 9>"$BACKUP_DIR/.deploy.lock"
  flock -n 9 || fail "inne wdrożenie właśnie trwa"

  local CURRENT_BRANCH; CURRENT_BRANCH="$(git rev-parse --abbrev-ref HEAD)"
  [ "$CURRENT_BRANCH" = "$BRANCH" ] || fail "serwer jest na gałęzi '$CURRENT_BRANCH', oczekiwano '$BRANCH'. Nic nie zmieniono."

  local OLD; OLD="$(git rev-parse HEAD)"
  local NEW

  if [ "$MODE" = "cofnij" ]; then
    if [ -n "$TARGET_ARG" ]; then
      NEW="$(git rev-parse --verify "${TARGET_ARG}^{commit}")" || fail "nie znam commita $TARGET_ARG"
    else
      [ -f "$BACKUP_DIR/poprzednia-wersja.txt" ] || fail "brak zapisu poprzedniej wersji; podaj commit: bash deploy.sh cofnij <commit>"
      NEW="$(cat "$BACKUP_DIR/poprzednia-wersja.txt")"
    fi
    log "COFANIE: $(git log -1 --format='%h %s' "$OLD")  ->  $(git log -1 --format='%h %s' "$NEW")"
  elif [ "$MODE" = "wdroz" ]; then
    log "Pobieram zmiany z GitHuba (gałąź $BRANCH)..."
    git fetch --quiet origin "$BRANCH"
    NEW="$(git rev-parse FETCH_HEAD)"
    if [ "$OLD" = "$NEW" ]; then
      log "Serwer ma już najnowszą wersję: $(git log -1 --format='%h %s' HEAD). Nic do zrobienia."
      return 0
    fi
    git merge-base --is-ancestor "$OLD" "$NEW" \
      || fail "wersja na serwerze ($OLD) nie jest częścią historii GitHuba. Wdrożenie przerwane, nic nie zmieniono."
    log "Nowe zmiany:"
    git log --format='   %h %s' "$OLD..$NEW"
  else
    fail "nieznany tryb '$MODE' (dozwolone: wdroz, cofnij)"
  fi

  # Ostrzeżenie o lokalnych zmianach (git i tak nie pozwoli ich nadpisać).
  if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    log "Uwaga: na serwerze są lokalne zmiany w plikach (zostaną zachowane):"
    git status --short --untracked-files=no | sed 's/^/   /'
  fi

  # 1) Kopia kodu (bez vendor i logów).
  local CODE_BACKUP="$BACKUP_DIR/kod-$STAMP-$(git rev-parse --short "$OLD").tgz"
  log "Kopia kodu -> $CODE_BACKUP"
  # kod wyjścia 1 = "plik zmienił się w trakcie" (np. log) - kopia i tak jest dobra
  tar -czf "$CODE_BACKUP" --warning=no-file-changed --exclude='./vendor' --exclude='./node_modules' \
    --exclude='./storage/logs' -C "$APP_DIR" . || [ $? -eq 1 ] || fail "kopia kodu nie powiodła się; nic nie zmieniono"

  # 2) Czy przychodzą zmiany w migracjach / composer.lock?
  local MIGRATIONS_CHANGED COMPOSER_CHANGED
  MIGRATIONS_CHANGED="$(git diff --name-only "$OLD" "$NEW" -- database/migrations || true)"
  COMPOSER_CHANGED="$(git diff --name-only "$OLD" "$NEW" -- composer.lock || true)"

  # 3) Kopia bazy przed migracjami.
  if [ "$MODE" = "wdroz" ] && [ -n "$MIGRATIONS_CHANGED" ]; then
    local DB_BACKUP="$BACKUP_DIR/baza-$STAMP.sql.gz"
    log "Są nowe migracje, robię kopię bazy -> $DB_BACKUP"
    local DBINFO
    DBINFO="$(php -r '
      require "vendor/autoload.php";
      $app = require "bootstrap/app.php";
      $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
      $c = config("database.connections.".config("database.default"));
      echo implode("\n", [$c["driver"] ?? "", $c["host"] ?? "", $c["port"] ?? "", $c["database"] ?? "", $c["username"] ?? "", $c["password"] ?? ""]);
    ')" || fail "nie udało się odczytać ustawień bazy; migracje wstrzymane, nic nie zmieniono"
    local DB_DRIVER DB_HOST DB_PORT DB_NAME DB_USER DB_PASS
    { read -r DB_DRIVER; read -r DB_HOST; read -r DB_PORT; read -r DB_NAME; read -r DB_USER; IFS= read -r DB_PASS || true; } <<<"$DBINFO"
    case "$DB_DRIVER" in
      mysql|mariadb)
        local DUMP_BIN; DUMP_BIN="$(command -v mysqldump || command -v mariadb-dump || true)"
        [ -n "$DUMP_BIN" ] || fail "brak mysqldump na serwerze; migracje wstrzymane, nic nie zmieniono"
        # Aplikacja łączy się z bazą przez PHP; mysqldump może zostać rozpoznany przez serwer bazy
        # inaczej (np. jako '::1' zamiast 'localhost'). Próbujemy po kolei: jak w .env, przez gniazdo
        # lokalne (localhost), przez 127.0.0.1. Pierwsza udana kopia wygrywa.
        local dump_ok=""
        local -a variants=("-h $DB_HOST -P ${DB_PORT:-3306}")
        case "$DB_HOST" in
          localhost|127.0.0.1|::1|"") variants+=("" "--protocol=TCP -h 127.0.0.1 -P ${DB_PORT:-3306}") ;;
        esac
        local v
        for v in "${variants[@]}"; do
          # shellcheck disable=SC2086
          if MYSQL_PWD="$DB_PASS" "$DUMP_BIN" --single-transaction --quick --no-tablespaces \
               $v -u "$DB_USER" "$DB_NAME" 2>"$BACKUP_DIR/.dump-err" | gzip > "$DB_BACKUP"; then
            dump_ok=1
            break
          fi
          log "Próba kopii bazy (${v:-gniazdo lokalne}) nieudana: $(head -c 300 "$BACKUP_DIR/.dump-err")"
        done
        rm -f "$BACKUP_DIR/.dump-err"
        if [ -z "$dump_ok" ]; then
          rm -f "$DB_BACKUP"
          fail "kopia bazy nie powiodła się; migracje wstrzymane, nic nie zmieniono"
        fi
        ;;
      sqlite)
        cp "$DB_NAME" "$BACKUP_DIR/baza-$STAMP.sqlite" ;;
      *)
        fail "nieznany typ bazy '$DB_DRIVER'; migracje wstrzymane, nic nie zmieniono" ;;
    esac
  fi

  # 4) Podmiana kodu.
  if [ "$MODE" = "wdroz" ]; then
    git merge --ff-only --quiet "$NEW" || fail "git merge --ff-only nie przeszedł (pewnie lokalne zmiany w tych samych plikach). Kod bez zmian."
  else
    git reset --keep "$NEW" || fail "git reset --keep nie przeszedł (lokalne zmiany w tych samych plikach). Kod bez zmian."
  fi
  echo "$OLD" > "$BACKUP_DIR/poprzednia-wersja.txt"

  # 5) Biblioteki PHP tylko gdy zmienił się composer.lock.
  if [ -n "$COMPOSER_CHANGED" ]; then
    command -v composer >/dev/null || fail "zmienił się composer.lock, a na serwerze nie ma composera. Cofnij: bash deploy.sh cofnij"
    log "composer install..."
    composer install --no-dev --optimize-autoloader --no-interaction
  fi

  # 6) Migracje (tylko przy wdrażaniu i tylko gdy przyszły nowe).
  if [ "$MODE" = "wdroz" ] && [ -n "$MIGRATIONS_CHANGED" ]; then
    log "Migracje bazy..."
    php artisan migrate --force
  elif [ "$MODE" = "cofnij" ] && [ -n "$MIGRATIONS_CHANGED" ]; then
    log "UWAGA: cofnięty kod różni się migracjami. Baza NIE została cofnięta automatycznie."
    log "Kopie bazy: ls $BACKUP_DIR/baza-*"
  fi

  # 7) Odświeżenie skompilowanych plików. Bez optimize:clear / cache:clear (token Shopify!).
  php artisan view:clear >/dev/null
  if [ -f bootstrap/cache/config.php ]; then php artisan config:cache >/dev/null; fi
  if ls bootstrap/cache/routes-*.php >/dev/null 2>&1; then php artisan route:cache >/dev/null; fi
  chmod -R ug+rw storage bootstrap/cache 2>/dev/null || true

  log "GOTOWE. Na serwerze działa teraz: $(git log -1 --format='%h %s (%ad)' --date=short HEAD)"
  log "Poprzednia wersja: $(git rev-parse --short "$OLD"). Cofnięcie: bash deploy.sh cofnij"
}

main "$@"
