#!/usr/bin/env bash
# EVO container start. Roles share core/custom (a named volume: the package provider list,
# the seed state, the readiness marker):
#   web (default)  installs Evolution CMS on MariaDB at first start, migrates, runs Apache
#   worker, seed   wait for the web container, then run their command
# Every role writes its own DB config (the database outlives the container), the aFina key
# and the demo settings.
set -euo pipefail

SITE=/var/www/html
CORE=$SITE/core
ROLE="${EVO_ROLE:-web}"
PREFIX="${EVO_DB_PREFIX:-evo_}"
READY="$CORE/custom/.demo-ready"

log() { printf '[evo %s] %s\n' "$ROLE" "$*" >&2; }
secret() { tr -d '\r\n' < "$1"; }
as_www() { su -s /bin/bash www-data -c "$*"; }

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
mkdir -p /usr/local/share/evo-demo
[ -f "$SITE/install/stubs/files/config/database/connections/default.tpl" ] \
    && cp "$SITE/install/stubs/files/config/database/connections/default.tpl" /usr/local/share/evo-demo/default.tpl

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
mkdir -p "$CORE/custom/config/cms/settings"
cat > "$CORE/custom/config/cms/settings/aFina.php" <<'PHP'
<?php
// Written by the demo entrypoint. Demo only: short retries, so the failure scenarios settle in
// seconds instead of minutes, and enough attempts that a stopped Dolibarr does not bury them.
return ['delivery' => ['backoff_base_seconds' => 5, 'backoff_max_seconds' => 60, 'max_attempts' => 30]];
PHP
cat > "$CORE/custom/config/cms/settings/aDolibarr.php" <<'PHP'
<?php
// Written by the demo entrypoint: the demo API key needs no admin read of MAIN_MONNAIE.
return ['currency' => ['main' => 'EUR']];
PHP
chown -R www-data:www-data "$CORE/custom" "$CORE/storage" "$CORE/config" "$SITE/assets"

rm -f "$CORE/storage/cache/env.php"
(cd "$CORE" && as_www "php artisan package:discover" | tail -n 2)

if [ "$ROLE" = web ]; then
    log "publishing package assets and migrating"
    if [ -d "$CORE/vendor/seiger/scommerce" ]; then
        (cd "$CORE" \
            && as_www "php artisan vendor:publish --provider='Seiger\\sCommerce\\sCommerceServiceProvider' --force" \
            && as_www "php artisan vendor:publish --provider='Seiger\\sGallery\\sGalleryServiceProvider'" \
            && as_www "php artisan vendor:publish --tag=stask" \
            && as_www "php artisan vendor:publish --tag=evo-ui --force") >/dev/null
        as_www "php /usr/local/share/evo-demo/scommerce-settings.php"
    fi
    (cd "$CORE" && as_www "php artisan migrate --force")
    (cd "$CORE" && as_www "php artisan cache:clear-full" >/dev/null 2>&1) || true
    rm -f "$CORE/storage/cache/env.php" # the config cache, rebuilt with the settings above
    touch "$READY" && chown www-data:www-data "$READY"
    log "ready on ${EVO_PUBLIC_URL:-http://localhost}/ (manager: /manager/)"
fi

exec "$@"
