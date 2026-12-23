#!/usr/bin/env bash
# Requests every main page as one anonymous visitor (shared cookie jar, so
# the visitor cookie and session carry over like in a browser) and fails if
# any of them doesn't end in HTTP 200 on this host. The PHPUnit suite only
# covers domain logic - this is what catches a dependency update that breaks
# rendering, routing or the container.
set -u

base="${1:-http://127.0.0.1:8000}"
jar="$(mktemp)"

paths=(
    /
    /training
    /tagebuch
    /tagebuch/verwalten
    /tagebuch/gruppen
    /tagebuch/hinzufuegen
    /routinen
    /routinen/hinzufuegen
    /tonart-erkennen
    /kapo-trainer
    /funktion
    /griffbrett
    /skalen-generator
    /metronom
    /verlauf
    /verlauf/gruppen
    /verlauf/export.xlsx
    /verlauf/export.pdf
    /fortschritt
    /profil
    /profil/export
    /richtig-ueben
    /login
    /datenschutz
    /impressum
    /erinnerungen/abmelden/1/ungueltig
    /erinnerungen/comeback/abmelden/1/ungueltig
    /nutzungsbestimmung
    /sitemap.xml
)

for _ in $(seq 1 30); do
    curl -s -o /dev/null "$base/" && break
    sleep 1
done

failed=0
for path in "${paths[@]}"; do
    result="$(curl -sS -L --max-redirs 5 -b "$jar" -c "$jar" -o /dev/null -w '%{http_code} %{url_effective}' "$base$path")" || result="000 (keine Verbindung)"
    code="${result%% *}"
    url="${result#* }"
    if [ "$code" = 200 ] && [[ "$url" == "$base"* ]]; then
        if [ "$url" = "$base$path" ]; then
            echo "ok    $path"
        else
            echo "ok    $path (weitergeleitet auf ${url#"$base"})"
        fi
    else
        echo "FAIL  $path -> $code $url"
        failed=1
    fi
done

exit "$failed"
