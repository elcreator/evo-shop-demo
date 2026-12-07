#!/usr/bin/env bash
# The demo's EVO worker: aFina deliveries (the aDolibarr export) and the CMS scheduler
# (afina:jobs:drain and friends). A new PHP process per round, so a connection or mapping
# saved by the seed is picked up within seconds.
cd /var/www/html/core
while true; do
    su -s /bin/sh www-data -c 'php artisan afina:deliver --limit=100' | grep -v 'claimed 0,' || true
    su -s /bin/sh www-data -c 'php artisan schedule:run' >/dev/null 2>&1 || true
    sleep "${EVO_WORKER_INTERVAL:-5}"
done
