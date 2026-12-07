#!/usr/bin/env bash
# EVO container start. Roles share core/custom and assets/ (named volumes: the package provider
# list, the seed state, the readiness marker, product photos):
#   web (default)  installs Evolution CMS on MariaDB at first start, publishes and migrates the
#                  packages, installs the Latte storefront, starts ttyd (/term/) and the aIMage
#                  local mock, runs Apache
#   worker, seed   wait for the web container, then run their command
# Every role writes its own DB config (the database outlives the container), the aFina key and
# the demo settings.
set -euo pipefail

SITE=/var/www/html
CORE=$SITE/core
ROLE="${EVO_ROLE:-web}"
PREFIX="${EVO_DB_PREFIX:-evo_}"
READY="$CORE/custom/.demo-ready"
SHARE=/usr/local/share/evo-demo

log() { printf '[evo %s] %s\n' "$ROLE" "$*" >&2; }
secret() { tr -d '\r\n' < "$1"; }
as_www() { su -s /bin/bash www-data -c "$*"; }
artisan() { (cd "$CORE" && as_www "php artisan $*"); }

DB_PASSWORD="$(secret "$EVO_DB_PASSWORD_FILE")"
db() { MYSQL_PWD="$DB_PASSWORD" mariadb -h "$EVO_DB_HOST" -u "$EVO_DB_USER" -N -B "$EVO_DB_NAME" "$@"; }

until db -e 'SELECT 1' >/dev/null 2>&1; do log "waiting for MariaDB"; sleep 2; done

installed() { [ -n "$(db -e "SHOW TABLES LIKE '${PREFIX}site_content'")" ]; }

write_db_config() {
    php -r '
        $tpl = @file_get_contents("/var/www/html/install/stubs/files/config/database/connections/default.tpl")
            ?: file_get_contents("/usr/local/share/evo-demo/default.tpl");
        $values = ["database_type" => "mysql", "database_server" => getenv("EVO_DB_HOST"), "database_port" => "3306",
            "database_name" => getenv("EVO_DB_NAME"), "user_name" => getenv("EVO_DB_USER"), "password" => $argv[1],
            "connection_charset" => "utf8mb4", "connection_collation" => "utf8mb4_unicode_520_ci",
            "table_prefix" => getenv("EVO_DB_PREFIX") ?: "evo_"];
        foreach ($values as $k => $v) { $tpl = str_replace("[+$k+]", addcslashes((string) $v, "\x27\\\\"), $tpl); }
        $tpl = str_replace("[+database_engine+]", ", \x27innodb\x27", $tpl); // PHP code, not a quoted value
        file_put_contents("/var/www/html/core/config/database/connections/default.php", $tpl);
    ' "$DB_PASSWORD"
}

# Keep the config template: the installer's folder is removed on the web container.
mkdir -p "$SHARE"
[ -f "$SITE/install/stubs/files/config/database/connections/default.tpl" ] \
    && cp "$SITE/install/stubs/files/config/database/connections/default.tpl" "$SHARE/default.tpl"

if [ "$ROLE" = web ]; then
    rm -f "$READY"
    if ! installed; then
        log "installing Evolution CMS on MariaDB"
        rm -f "$CORE/config/database/connections/default.php"
        (cd "$SITE/install" && php cli-install.php --typeInstall=1 --databaseType=mysql \
            --databaseServer="$EVO_DB_HOST" --database="$EVO_DB_NAME" --databaseUser="$EVO_DB_USER" \
            --databasePassword="$DB_PASSWORD" --tablePrefix="$PREFIX" \
            --cmsAdmin="${EVO_ADMIN_USER:-admin}" --cmsAdminEmail="${EVO_ADMIN_EMAIL:-admin@example.test}" \
            --cmsPassword="$(secret "$EVO_ADMIN_PASSWORD_FILE")" --language=en --removeInstall=n --skipComposer=y < /dev/null)
    fi
else
    until [ -f "$READY" ]; do log "waiting for the web container"; sleep 3; done
fi

[ -f "$CORE/config/database/connections/default.php" ] || write_db_config
# The CMS boots only with the installer's marker, which a fresh container of an installed site lacks.
[ -f "$CORE/.install" ] || date +%s > "$CORE/.install"
rm -rf "$SITE/install"

# aFina's credential key (aFina README, "Secrets") as a file, so web and CLI both see it.
secret "$AFINA_SECRET_FILE" > "$CORE/custom/afina.secret"
chmod 0640 "$CORE/custom/afina.secret"
settings="$CORE/custom/config/cms/settings"
mkdir -p "$settings"
public_url="${EVO_PUBLIC_URL:-http://localhost:8621}"
cat > "$settings/aFina.php" <<PHP
<?php
// Written by the demo entrypoint. Demo only: short retries, so the failure scenarios settle in
// seconds instead of minutes, and a paused consumer (Dolibarr down) probes every minute instead of
// every 5. Stripe Checkout returns the customer to the storefront's thank-you page, or on cancel to
// the order's pay page; the site URL is the published one (the CMS site_url is the container's).
return ['delivery' => ['backoff_base_seconds' => 5, 'backoff_max_seconds' => 60, 'max_attempts' => 30,
        'pause' => ['probe_minutes' => 1]],
    'scommerce' => ['enabled' => true, 'site_url' => '$public_url/',
        'return_urls' => ['success' => '/thank-you/?order={identifier}', 'cancel' => '/pay/?order={identifier}']]];
PHP
cat > "$settings/aDolibarr.php" <<'PHP'
<?php
// Written by the demo entrypoint: the demo API key needs no admin read of MAIN_MONNAIE; gift cards
// are multi-purpose vouchers, exported at 0 % VAT to the product of the voucher_product mapping.
$c = require '/var/www/html/core/vendor/elcreator/adolibarr/config/aDolibarr.php';
$c['currency']['main'] = 'EUR';
$c['sales_order']['voucher_skus'] = ['GIFT-*'];
return ['currency' => $c['currency'], 'sales_order' => $c['sales_order']];
PHP
if [ -d "$CORE/vendor/elcreator/avoucher" ]; then
    cat > "$settings/aVoucher.php" <<PHP
<?php
// Written by the demo entrypoint: the gift card SKUs, and the page where a customer pays the rest
// of an order the gift card did not cover.
\$c = require '/var/www/html/core/vendor/elcreator/avoucher/config/aVoucher.php';
\$c['gift_cards']['skus'] = ['GIFT-25', 'GIFT-50'];
\$c['redeem']['rest_url'] = '$public_url/pay/?order={order}';
return ['gift_cards' => \$c['gift_cards'], 'redeem' => \$c['redeem']];
PHP
    cat > "$settings/demoStand.php" <<'PHP'
<?php
// Written by the demo entrypoint: customers whose storefront orders are test orders (docker/evo/demo-package).
return ['test_users' => ['jana.test@example.test']];
PHP
    cat > "$settings/aSocialAuth.php" <<'PHP'
<?php
// Written by the demo entrypoint. Password sign-in for customers; the Google button shows with
// placeholder keys and reaches Google's authorization endpoint, which refuses the unknown client
// (no OAuth app on a local stand).
$c = require '/var/www/html/core/vendor/elcreator/asocialauth/config/aSocialAuth.php';
$c['enable'] = true;
$c['context'] = 'web';
$c['registration']['enable'] = true;
$c['credentials']['register'] = true;
$c['redirects']['web'] = '/account/';
$c['providers']['google']['enabled'] = true;
$c['providers']['google']['keys'] = ['id' => 'demo-client-id.apps.googleusercontent.com', 'secret' => 'demo-secret'];
return $c;
PHP
    cat > "$settings/aIMage.php" <<'PHP'
<?php
// Written by the demo entrypoint: aIMage talks to the LOCAL MOCK gateway (docker/aimage-mock),
// never to ai.artur.work. The mock accepts only keys starting with "mock-".
return ['gateway' => ['base_url' => 'http://evo:9300/api/v1', 'key' => 'mock-demo-key', 'timeout' => 60,
    'connect_timeout' => 5, 'catalog_ttl' => 3600]];
PHP
    cat > "$settings/aDataForSeo.php" <<'PHP'
<?php
// Written by the demo entrypoint: DataForSEO in demo mode (invented answers, nothing leaves the
// stand) and the CMS task queue, as the package's own tests run it.
$c = require '/var/www/html/core/vendor/elcreator/adataforseo/config/aDataForSeo.php';
$c['api']['env'] = 'demo';
$c['queue']['driver'] = 'system';
$c['queue']['pingback'] = false;
return ['api' => $c['api'], 'queue' => $c['queue']];
PHP
    cat > "$settings/aMount.php" <<'PHP'
<?php
// Written by the demo entrypoint: the CMS task queue (system:task-worker in the worker).
$c = require '/var/www/html/core/vendor/elcreator/amount/config/aMount.php';
$c['queue']['driver'] = 'system';
return ['queue' => $c['queue']];
PHP
fi
chown -R www-data:www-data "$CORE/custom" "$CORE/storage" "$CORE/config" "$SITE/assets"

rm -f "$CORE/storage/cache/env.php"
# Quiet: its provider list would land in every bin/demo.sh command's output.
(cd "$CORE" && as_www "php artisan package:discover" >/dev/null)

if [ "$ROLE" = web ]; then
    log "publishing package assets and migrating"
    if [ -d "$CORE/vendor/seiger/scommerce" ]; then
        artisan "vendor:publish --provider='Seiger\\sCommerce\\sCommerceServiceProvider' --force" >/dev/null
        artisan "vendor:publish --provider='Seiger\\sGallery\\sGalleryServiceProvider'" >/dev/null
        artisan "vendor:publish --tag=stask" >/dev/null
        artisan "vendor:publish --tag=evo-ui --force" >/dev/null
        artisan "vendor:publish --provider='Seiger\\sSeo\\sSeoServiceProvider' --force" | tail -n 1
        artisan "vendor:publish --provider='Elcreator\\aIMage\\aIMageServiceProvider' --force" | tail -n 1
        artisan "vendor:publish --provider='Elcreator\\aDataForSeo\\aDataForSeoServiceProvider' --force" | tail -n 1
        artisan "vendor:publish --provider='Elcreator\\aMount\\aMountServiceProvider' --force" | tail -n 1
        artisan "vendor:publish --provider='Elcreator\\aEvoAST\\aEvoASTServiceProvider'" | tail -n 1
        artisan "vendor:publish --provider='EvolutionCMS\\eMCP\\eMCPServiceProvider' --tag=emcp-config" | tail -n 1
        artisan "vendor:publish --provider='EvolutionCMS\\eMCP\\eMCPServiceProvider' --tag=emcp-mcp-config" | tail -n 1
        as_www "php $SHARE/scommerce-settings.php"
        as_www "php $SHARE/emcp-settings.php"
        # The Latte storefront (aLatteX file templates); sCommerce's publish above re-creates its Blade product view.
        cp "$SHARE"/views/*.latte "$SITE/views/" && rm -f "$SITE/views/s_commerce_product.blade.php"
        mkdir -p "$SITE/assets/shop" && cp -r "$SHARE"/shop-assets/. "$SITE/assets/shop/"
        chown -R www-data:www-data "$SITE/views" "$SITE/assets/shop"
    fi
    artisan "migrate --force"
    artisan "cache:clear-full" >/dev/null 2>&1 || true
    rm -f "$CORE/storage/cache/env.php" # the config cache, rebuilt with the settings above

    if [ -f "$SHARE/aimage-mock.php" ]; then
        (cd "$SITE" && su -s /bin/sh www-data -c "php -S 0.0.0.0:9300 $SHARE/aimage-mock.php" > /tmp/aimage-mock.log 2>&1 &)
    fi
    if [ -n "${TERM_PASSWORD_FILE:-}" ] && [ -f "$TERM_PASSWORD_FILE" ]; then
        su -s /bin/sh www-data -c "ttyd -i lo -p 7681 -b /term -W -c 'term:$(secret "$TERM_PASSWORD_FILE")' \
            -t fontSize=15 -t disableLeaveAlert=true -t titleFixed='evo-shop-demo core shell' /usr/local/bin/term-shell.sh" \
            > /tmp/ttyd.log 2>&1 &
    fi

    touch "$READY" && chown www-data:www-data "$READY"
    log "ready on ${EVO_PUBLIC_URL:-http://localhost}/ (manager: /manager/)"
fi

exec "$@"
