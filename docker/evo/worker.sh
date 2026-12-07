#!/usr/bin/env bash
# The demo's EVO worker: aFina deliveries (the aDolibarr export, aVoucher gift cards), the CMS
# task queue (aIMage, aDataForSeo, aMount jobs) and the CMS scheduler (afina:jobs:drain and the
# packages' own schedules). A new PHP process per round, so a connection or mapping saved by the
# seed is picked up within seconds.
cd /var/www/html/core
as_www() { su -s /bin/sh www-data -c "$1"; }
round=0
while true; do
    as_www 'php artisan afina:deliver --limit=100' | grep -v 'claimed 0,' || true
    if [ -d vendor/elcreator/aimage ]; then
        as_www 'php artisan system:task-worker --once --silent' >/dev/null 2>&1 || true
        # Abandoned checkouts free their gift card holds and promo reservations (aVoucher README).
        [ $((round % 12)) -eq 0 ] && { as_www 'php artisan avoucher:giftcards:release-holds' >/dev/null 2>&1 || true; }
    fi
    as_www 'php artisan schedule:run' >/dev/null 2>&1 || true
    round=$((round + 1))
    sleep "${EVO_WORKER_INTERVAL:-5}"
done
