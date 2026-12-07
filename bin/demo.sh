#!/usr/bin/env bash
# evo-shop-demo stand control (compose project `evo-shop-demo`).
#
#   bin/demo.sh up          secrets (once), build, start, seed the shop (ports 8621-8628, see README)
#   bin/demo.sh up-nosc     also build, start and check the shop without sCommerce   :8623
#   bin/demo.sh seed        run the seed again (idempotent)
#   bin/demo.sh verify      every stand URL, the demo orders, their payments, Dolibarr orders, the
#                           gift card mail and the MCP tools of both tokens
#   bin/demo.sh credentials print the stand-local sign-ins and tokens
#   bin/demo.sh down        stop the stand (volumes and secrets stay)
#   bin/demo.sh destroy     stop it and delete its volumes, secrets and seed state
#
# Scenario commands (docs/scenarios/):
#   bin/demo.sh order [--items SKU:QTY,...] [--delivery courier|pickup] [--method card|sepa_debit|giftcard]
#                     [--giftcard CODE] [--promo CODE] [--guest] [--no-wait] [--unpaid]
#   bin/demo.sh pay ORDER        the storefront pay page of an order that still owes money
#   bin/demo.sh replay ORDER     re-post the order's last Stripe webhook (same bytes, new signature)
#   bin/demo.sh status ORDER     payment, ledger, deliveries and the Dolibarr order of ORDER
#   bin/demo.sh map SKU REF      save the product_sku mapping SKU -> Dolibarr product REF
#   bin/demo.sh unmap SKU        delete that mapping again (to repeat the unmapped product scenario)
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

package_vars=(AFINA_SRC AFINASTRIPE_SRC ADOLIBARR_SRC AVOUCHER_SRC ALATTEX_SRC ASOCIALAUTH_SRC AIMAGE_SRC
    ADATAFORSEO_SRC AMOUNT_SRC AEVOAST_SRC EMCP_SRC SSEO_SRC SGALLERY_SRC)

# PACKAGES=packagist ignores the working copies: point their build contexts at the empty folder.
if grep -qE '^PACKAGES=packagist' "$root/.env"; then
    for v in "${package_vars[@]}"; do export "$v=docker/evo/no-package"; done
else
    # A path package has no version of its own; sCommerce needs seiger/sgallery ^1.5. Give the copies
    # in the image "<major>.<minor>.x-dev" from the checkout's latest tag.
    versions=""
    for pair in sGallery:SGALLERY_SRC sSeo:SSEO_SRC; do
        src="$(grep -E "^${pair#*:}=" "$root/.env" | tail -n1 | cut -d= -f2- | tr -d '\r')"
        tag="$(cd "$root" && git -C "${src:-.}" describe --tags --abbrev=0 2>/dev/null || true)" # relative: MSYS_NO_PATHCONV
        if [[ "$tag" =~ ^v?([0-9]+)\.([0-9]+) ]]; then versions+="${pair%%:*}=${BASH_REMATCH[1]}.${BASH_REMATCH[2]}.x-dev "; fi
    done
    export PACKAGE_VERSIONS="${versions% }"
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
    # Sign-ins of the stand's customer and shop manager, the browser terminal and the Inspector UI.
    secret jana_password "$(random 12)"
    secret manager_password "$(random 12)"
    secret term_password "$(random 12)"
    secret inspector_token "$(random 24)"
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
        if [ -z "$owner" ] && (exec 3<>"/dev/tcp/127.0.0.1/$p") 2>/dev/null; then
            echo "Port $p is used by another program; change the port in .env." >&2
            exit 1
        fi
    done
}

stand_ports() {
    echo "$(port DEMO_SHOP_PORT 8621) $(port DEMO_DOLIBARR_PORT 8622) $(port DEMO_STRIPE_CHECKOUT_PORT 8624)"         "$(port DEMO_MAILPIT_PORT 8625) $(port DEMO_INSPECTOR_PORT 8626) $(port DEMO_INSPECTOR_SANDBOX_PORT 8627) $(port DEMO_S3_PORT 8628)"
}

seed() { compose run --rm --no-deps evo-seed php /demo/seed.php "$@"; }

check_url() { # $1 label, $2 URL, $3 text the page must contain, or "HTTP <code>"; extra curl options after that
    local label="$1" url="$2" expect="$3" body code ok=0
    shift 3
    body="$(curl -sS -m 30 -w '
%{http_code}' "$@" "$url" 2>&1 || true)"
    code="${body##*$'
'}"
    if [[ "$expect" == "HTTP "* ]]; then
        [ "$code" = "${expect#HTTP }" ] && ok=1
    elif [ "$code" = 200 ] && grep -qF -- "$expect" <<<"$body"; then
        ok=1
    fi
    if [ "$ok" = 1 ]; then
        printf '  ok    %-22s %s (HTTP %s)
' "$label" "$url" "$code"
    else
        printf '  FAIL  %-22s %s (HTTP %s, expected "%s")
' "$label" "$url" "$code" "$expect"
        url_failures=$((url_failures + 1))
    fi
}

verify_urls() {
    local shop="http://localhost:$(port DEMO_SHOP_PORT 8621)" product
    url_failures=0
    product="$(curl -sS -m 30 "$shop/kitchen/" | grep -o 'href="[^"]*home-mug/*"' | head -n1 | cut -d'"' -f2 || true)"
    echo "== Stand URLs"
    check_url "storefront home" "$shop/" "Slow mornings and warm evenings"
    check_url "category" "$shop/kitchen/" "Stoneware mug Tatra"
    check_url "product" "$shop${product:-/kitchen/home-mug/}" "Add to cart"
    check_url "product, colours" "$shop/bedroom/home-towel/" "Chalk white"
    check_url "cart" "$shop/cart/" "Your cart"
    check_url "checkout" "$shop/checkout/" "Checkout"
    check_url "sign in" "$shop/login/" "password"
    check_url "Google sign-in button" "$shop/login/" "/asocialauth/google"
    # The OAuth boundary: the button leads to Google's authorization endpoint with the placeholder client.
    local google
    google="$(curl -sS -m 30 -D - "$shop/asocialauth/google/?return=%2Faccount%2F" 2>&1 | tr -d '\r' | grep -iE '^(HTTP/|location:)' || true)"
    if grep -q ' 302' <<<"$google" && grep -qi '^location: https://accounts.google.com/o/oauth2/.*client_id=demo-client-id' <<<"$google"; then
        printf '  ok    %-22s %s
' "Google sign-in" "302 to accounts.google.com (placeholder client id)"
    else
        printf '  FAIL  %-22s %s
' "Google sign-in" "${google:-no answer}"
        url_failures=$((url_failures + 1))
    fi
    check_url "manager" "$shop/manager/" "Evolution"
    check_url "terminal (no password)" "$shop/term/" "HTTP 401"
    check_url "terminal" "$shop/term/" "ttyd" -u "term:$(cat "$secrets/term_password")"
    check_url "Dolibarr" "http://localhost:$(port DEMO_DOLIBARR_PORT 8622)/" "Dolibarr"
    check_url "Stripe Checkout mock" "http://localhost:$(port DEMO_STRIPE_CHECKOUT_PORT 8624)/" "Checkout mock"
    check_url "Mailpit" "http://localhost:$(port DEMO_MAILPIT_PORT 8625)/" "Mailpit"
    check_url "MCP Inspector" "http://localhost:$(port DEMO_INSPECTOR_PORT 8626)/?MCP_INSPECTOR_API_TOKEN=$(cat "$secrets/inspector_token")" "<div id=\"root\""
    check_url "S3Mock bucket" "http://localhost:$(port DEMO_S3_PORT 8628)/evo-shop" "ListBucketResult"
    check_url "eMCP (no token)" "$shop/mcp/content" "HTTP 401" -X POST
    [ "$url_failures" -eq 0 ] || { echo "$url_failures URL check(s) failed" >&2; exit 1; }
}

verify_manager_module() { # aFina's manager module, as the Shop manager sees it
    local shop="http://localhost:$(port DEMO_SHOP_PORT 8621)" jar page
    # A relative path: curl may be a native Windows build, which MSYS paths such as /tmp do not reach.
    mkdir -p "$root/tmp" && cd "$root" && jar="tmp/manager-cookies.txt"
    curl -sS -m 30 -c "$jar" -b "$jar" "$shop/manager/" >/dev/null
    curl -sS -m 30 -c "$jar" -b "$jar" -X POST "$shop/manager/?a=0" -H "Referer: $shop/manager/" -H "Origin: $shop"         --data-urlencode "username=manager" --data-urlencode "password=$(cat "$secrets/manager_password")" -d ajax=1 -d rememberme=0 >/dev/null
    # A routing module lives at modules/<md5 of its name>.
    page="$(curl -sS -m 30 -c "$jar" -b "$jar" "$shop/manager/modules/$(printf aFina | md5sum | cut -c1-32)")"
    rm -f "$jar"
    echo "== aFina manager module (signed in as the Shop manager)"
    if grep -q "aFina · Overview" <<<"$page"; then
        echo "  ok    Modules > aFina: $(grep -oE '>(Overview|Connections|Deliveries|Mappings|Payments|Consumers)<' <<<"$page" | tr -d '<>' | sort -u | tr '
' ' ')"
    else
        echo "  FAIL  Modules > aFina did not open for the Shop manager" >&2
        exit 1
    fi
}

verify_inspector() { # the MCP Inspector, as the AI client, lists the tools each token may use
    local who tools prefix names
    echo "== MCP Inspector (CLI mode of the same Inspector, servers from its catalogue)"
    for who in manager admin; do
        tools="$(compose exec -T inspector mcp-inspector --cli --server "evo-shop-$who" --method tools/list 2>&1 || true)"
        printf '  %-8s %s tools
' "$who" "$(grep -o '"name": *"[^"]*"' <<<"$tools" | wc -l | tr -d ' ')"
        for prefix in afina adolibarr avoucher; do
            names="$(grep -o "\"name\": *\"$prefix\.[^\"]*\"" <<<"$tools" | cut -d'"' -f4 | tr '
' ' ')"
            printf '           %-10s %s
' "$prefix" "${names:-none}"
            [ -n "$names" ] || { echo "  the $who token lists no $prefix.* tool: ${tools:0:300}" >&2; exit 1; }
        done
    done
}

case "${1:-help}" in
    up)
        make_secrets
        # shellcheck disable=SC2046
        check_ports $(stand_ports)
        compose build evo stripe-checkout inspector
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
        verify_urls
        verify_manager_module
        verify_inspector
        seed verify
        if [ -n "$(compose --profile nosc ps -q evo-nosc 2>/dev/null)" ]; then
            compose --profile nosc run --rm --no-deps evo-nosc-seed php /demo/seed.php verify-nosc
        fi
        ;;
    credentials)
        shop="http://localhost:$(port DEMO_SHOP_PORT 8621)"
        echo "Storefront     $shop/"
        echo "  customer     jana.test@example.test / $(cat "$secrets/jana_password")   (trusted test customer: test orders)"
        echo "EVO manager    $shop/manager/"
        echo "  admin        admin / $(cat "$secrets/evo_admin_password")"
        echo "  shop manager manager / $(cat "$secrets/manager_password")   (role Shop manager: aFina view + manage)"
        echo "Terminal       $shop/term/   term / $(cat "$secrets/term_password")"
        echo "Dolibarr       http://localhost:$(port DEMO_DOLIBARR_PORT 8622)/   admin / $(cat "$secrets/dolibarr_admin_password")"
        echo "Stripe mock    http://localhost:$(port DEMO_STRIPE_CHECKOUT_PORT 8624)/   (local Checkout mock: card 4242, SEPA DE89...)"
        echo "Mailpit        http://localhost:$(port DEMO_MAILPIT_PORT 8625)/"
        echo "MCP Inspector  http://localhost:$(port DEMO_INSPECTOR_PORT 8626)/?MCP_INSPECTOR_API_TOKEN=$(cat "$secrets/inspector_token")"
        echo "S3 (S3Mock)    http://localhost:$(port DEMO_S3_PORT 8628)/evo-shop   (any key and secret)"
        echo "EVO, no shop   http://localhost:$(port DEMO_SHOP_NOSC_PORT 8623)/manager/   admin / $(cat "$secrets/evo_admin_password")"
        echo "eMCP endpoint  $shop/mcp/content   (Authorization: Bearer <token>)"
        seed tokens | sed 's/^/  token /'
        ;;
    order | pay | replay | status | map | unmap | tokens)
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
