#!/usr/bin/env bash
# evo-shop-demo stand control (compose project `evo-shop-demo`).
#
#   bin/demo.sh up          secrets (once), build, start, seed the shop     :8621 + Dolibarr :8622
#   bin/demo.sh up-nosc     also build, start and check the shop without sCommerce   :8623
#   bin/demo.sh seed        run the seed again (idempotent)
#   bin/demo.sh verify      print the demo orders, their Dolibarr sales orders and the URLs
#   bin/demo.sh credentials print the stand-local sign-ins
#   bin/demo.sh down        stop the stand (volumes and secrets stay)
#   bin/demo.sh destroy     stop it and delete its volumes, secrets and seed state
#
# Scenario commands (docs/scenarios/):
#   bin/demo.sh order [--items SKU:QTY,...] [--delivery courier|pickup|none] [--guest] [--no-wait]
#   bin/demo.sh replay ORDER     re-post the stored webhook and a payment_intent.succeeded
#   bin/demo.sh status ORDER     payment, events, deliveries and the Dolibarr order of ORDER
#   bin/demo.sh map SKU REF      save the product_sku mapping SKU -> Dolibarr product REF
#   bin/demo.sh unmap SKU        delete that mapping again (to repeat scenario 4)
#   bin/demo.sh dolibarr-stop | dolibarr-start
#   bin/demo.sh compose ...      any docker compose command on this project
#
# Local package paths and ports live in .env (copied from .env.example on first run).
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
secrets="$root/secrets"
docker="${DOCKER:-docker.exe}"
command -v "$docker" >/dev/null 2>&1 || docker=docker
export MSYS_NO_PATHCONV=1 # Git Bash / MSYS2: keep container paths such as /demo/seed.php unchanged

[ -f "$root/.env" ] || { cp "$root/.env.example" "$root/.env"; echo "Created .env from .env.example; check the package paths in it."; }

# PACKAGES=packagist ignores the working copies: point their build contexts at the empty folder.
if grep -qE '^PACKAGES=packagist' "$root/.env"; then
    export AFINA_SRC=docker/evo/no-package AFINASTRIPE_SRC=docker/evo/no-package ADOLIBARR_SRC=docker/evo/no-package
fi

compose() { # relative paths from the repository root, so no shell path conversion is involved
    (cd "$root" && "$docker" compose -p evo-shop-demo -f compose.yaml "$@")
}

random() { # $1 bytes -> url-safe text
    head -c "$1" /dev/urandom | base64 | tr -d '\n=' | tr '+/' '-_'
}

secret() { # $1 name, $2 value - written once, never overwritten
    local file="$secrets/$1"
    if [ ! -s "$file" ]; then
        printf '%s' "$2" > "$file"
        chmod 0644 "$file" # read by the container users (mysql, www-data); the folder is gitignored
    fi
}

make_secrets() {
    mkdir -p "$secrets"
    secret evo_db_password "$(random 24)"
    secret evo_db_root_password "$(random 24)"
    secret evo_admin_password "$(random 12)"
    secret dolibarr_db_password "$(random 24)"
    secret dolibarr_db_root_password "$(random 24)"
    secret dolibarr_admin_password "$(random 12)"
    secret dolibarr_instance_id "$(random 24)"
    # aFina's credential key: 32 random bytes, base64 (aFina README, "Secrets").
    secret afina_secret "$(head -c 32 /dev/urandom | base64 | tr -d '\n')"
    # Fake Stripe credentials: stripe-mock accepts any sk_test_ key; the webhook secret is only
    # shared between the seed (which signs) and aFinaStripe (which verifies). Nothing is real.
    secret stripe_secret_key "sk_test_demo$(random 24 | tr -d '_-')"
    secret stripe_webhook_secret "whsec_demo$(random 24 | tr -d '_-')"
}

port() { # $1 variable, $2 default
    local value
    value="$(grep -E "^$1=" "$root/.env" | tail -n1 | cut -d= -f2- | tr -d '\r')"
    printf '%s' "${value:-$2}"
}

check_ports() { # refuse to start when a port is taken by something that is not this stand
    local p owner
    for p in "$@"; do
        owner="$("$docker" ps --filter "publish=$p" --format '{{.Names}}' | head -n1)"
        if [ -n "$owner" ] && [[ "$owner" != evo-shop-demo-* ]]; then
            echo "Port $p is used by container $owner; change the port in .env." >&2
            exit 1
        fi
    done
}

seed() { compose run --rm --no-deps evo-seed php /demo/seed.php "$@"; }

case "${1:-help}" in
    up)
        make_secrets
        check_ports "$(port DEMO_SHOP_PORT 8621)" "$(port DEMO_DOLIBARR_PORT 8622)"
        compose build evo
        compose up -d --wait --wait-timeout 900
        seed seed
        ;;
    up-nosc)
        make_secrets
        check_ports "$(port DEMO_SHOP_NOSC_PORT 8623)"
        compose --profile nosc build evo-nosc
        compose --profile nosc up -d --wait --wait-timeout 900
        compose --profile nosc run --rm --no-deps evo-nosc-seed
        ;;
    seed)
        seed seed
        ;;
    verify)
        seed verify
        if [ -n "$(compose --profile nosc ps -q evo-nosc 2>/dev/null)" ]; then
            compose --profile nosc run --rm --no-deps evo-nosc-seed php /demo/seed.php verify-nosc
        fi
        ;;
    credentials)
        echo "EVO manager   http://localhost:$(port DEMO_SHOP_PORT 8621)/manager/   admin / $(cat "$secrets/evo_admin_password")"
        echo "Dolibarr      http://localhost:$(port DEMO_DOLIBARR_PORT 8622)/            admin / $(cat "$secrets/dolibarr_admin_password")"
        echo "EVO, no shop  http://localhost:$(port DEMO_SHOP_NOSC_PORT 8623)/manager/   admin / $(cat "$secrets/evo_admin_password")"
        ;;
    order | replay | status | map | unmap)
        seed "$@"
        ;;
    dolibarr-stop)
        compose stop dolibarr
        ;;
    dolibarr-start)
        compose start dolibarr
        ;;
    down)
        compose --profile nosc down
        ;;
    destroy)
        compose --profile nosc down -v
        rm -rf "$secrets"
        ;;
    compose)
        shift
        compose "$@"
        ;;
    help | -h | --help)
        sed -n '2,21p' "$0" | sed 's/^# \{0,1\}//'
        ;;
    *)
        echo "Unknown command $1; see bin/demo.sh help" >&2
        exit 2
        ;;
esac
