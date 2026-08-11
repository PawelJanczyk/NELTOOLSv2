#!/usr/bin/env bash
# Bezpieczny deploy NELTOOLS na cyberFolks.
# Uruchamiać na serwerze w katalogu aplikacji.
set -e

BRANCH="${1:-main}"
APP_DIR="/home/joniu/apps/nelhome-tools-v2"
PUBLIC_DIR="/home/joniu/domains/kalame.pl/public_html/tools"

cd "$APP_DIR"

git fetch origin
git checkout -B "$BRANCH" "origin/$BRANCH"

composer install --no-dev --optimize-autoloader
php artisan migrate --force

php artisan optimize:clear
php artisan config:clear
php artisan view:clear
php artisan route:clear

chmod -R ug+rw storage bootstrap/cache

# UWAGA: --exclude chroni .htaccess i index.php przed nadpisaniem (ustawienia PHP 8.2)
rsync -av \
  --exclude='.htaccess' \
  --exclude='index.php' \
  "$APP_DIR/public/" \
  "$PUBLIC_DIR/"

echo "Deploy zakończony (branch: $BRANCH)."
