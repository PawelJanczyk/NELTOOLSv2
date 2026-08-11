#!/usr/bin/env bash
# Pomocnik: dodaje wszystkie zmiany, robi commit i wypycha na GitHub.
# Użycie:  bash push.sh "opis commita"
set -e
MSG="${1:-Aktualizacja NELTOOLS}"
git add -A
git commit -m "$MSG"
git push
echo "Wypchnięto: $MSG"
