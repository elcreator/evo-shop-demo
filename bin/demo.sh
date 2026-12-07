#!/usr/bin/env bash
# evo-shop-demo stand control.
#
#   bin/demo.sh up          checks, .env, secrets, build (or pull), start, seed, verify, then print
#                           every URL and sign-in; run it again at any time (idempotent)
#   bin/demo.sh reset       destroy, then up: the stand from scratch (built images are kept)
#   bin/demo.sh up-nosc     also build, start and check the shop without sCommerce   :8623
#   bin/demo.sh seed        run the seed again (idempotent)
#   bin/demo.sh verify      every stand URL, the demo orders, their payments, Dolibarr orders, the
#                           gift card mail and the MCP tools of both tokens
#   bin/demo.sh e2e         a fresh order end to end: storefront checkout, card on the Stripe mock,
#                           webhook, sCommerce ledger, Dolibarr export, gift card mail, MCP tools
#   bin/demo.sh credentials print the stand-local sign-ins and tokens
#   bin/demo.sh pin         move docker/evo/sources.lock to the current main of every package
#   bin/demo.sh down        stop the stand (volumes and secrets stay)
#   bin/demo.sh destroy     stop it and delete its volumes, secrets and seed state
#
# Scenario commands (docs/scenarios/):
#   bin/demo.sh order [--items SKU:QTY,...] [--delivery courier|pickup] [--method card|sepa_debit|giftcard]
#                     [--giftcard CODE] [--promo CODE] [--guest] [--no-wait] [--unpaid]
#   bin/demo.sh pay ORDER        the storefront pay page of an order that still owes money
#   bin/demo.sh replay ORDER     re-post the order's last Stripe webhook (same bytes, new signature)
#   bin/demo.sh status ORDER     payment, ledger, deliveries and the Dolibarr order of ORDER
#   bin/demo.sh refund ORDER [AMOUNT|rest] [--twice]
#                                the admin refunds the card or SEPA payment on the order screen
#   bin/demo.sh refund-confirm ORDER   the bank confirms the pending SEPA refunds on the Stripe mock
#   bin/demo.sh map SKU REF      save the product_sku mapping SKU -> Dolibarr product REF
#   bin/demo.sh unmap SKU        delete that mapping again (to repeat the unmapped product scenario)
#   bin/demo.sh dolibarr-stop | dolibarr-start
#   bin/demo.sh compose ...      any docker compose command on this project
#
# Settings live in .env (copied from .env.example on first run); the environment wins over .env,
# e.g. COMPOSE_PROJECT_NAME=evo-shop-demo-ci DEMO_SHOP_PORT=8721 ... for a second stand. Secrets are
# per project: secrets/ for evo-shop-demo, secrets/projects/<project>/ for any other.
# DEMO_IMAGES=ghcr pulls the published images instead of building them.
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
docker="${DOCKER:-docker.exe}"
command -v "$docker" >/dev/null 2>&1 || docker=docker
export MSYS_NO_PATHCONV=1 # Git Bash / MSYS2: keep container paths such as /demo/seed.php unchanged

die() { echo "error: $*" >&2; exit 1; }

[ -f "$root/.env" ] || { cp "$root/.env.example" "$root/.env"; echo "Created .env from .env.example."; }

load_env() { # KEY=VALUE lines of .env, unless the environment already sets KEY
    local line key
    while IFS= read -r line || [ -n "$line" ]; do
        line="${line%$'\r'}"
        [[ "$line" =~ ^([A-Za-z_][A-Za-z0-9_]*)=(.*)$ ]] || continue
        key="${BASH_REMATCH[1]}"
        [ -n "${!key+x}" ] || export "$key=${BASH_REMATCH[2]}"
    done < "$root/.env"
}
load_env

project="${COMPOSE_PROJECT_NAME:-evo-shop-demo}"
[[ "$project" =~ ^[a-z0-9][a-z0-9_-]*$ ]] || die "COMPOSE_PROJECT_NAME may hold only a-z, 0-9, - and _ (got $project)"
export COMPOSE_PROJECT_NAME="$project" PACKAGES="${PACKAGES:-github}"

# The default project keeps the original secrets/, so a stand set up before per-project secrets keeps them.
if [ "$project" = evo-shop-demo ]; then
    secrets_rel=secrets
else
    secrets_rel="secrets/projects/$project"
fi
secrets="$root/$secrets_rel"
export DEMO_SECRETS_DIR="./$secrets_rel" # compose.yaml: the files behind the compose secrets

if [ "${DEMO_IMAGES:-build}" = ghcr ]; then
    export DEMO_IMAGE_PREFIX="${DEMO_IMAGE_PREFIX:-ghcr.io/elcreator/evo-shop-demo}" DEMO_IMAGE_TAG="${DEMO_IMAGE_TAG:-main}"
else
    export DEMO_IMAGE_PREFIX="${DEMO_IMAGE_PREFIX:-$project}" DEMO_IMAGE_TAG="${DEMO_IMAGE_TAG:-dev}"
fi

package_vars=(AFINA_SRC AFINASTRIPE_SRC ADOLIBARR_SRC AVOUCHER_SRC ALATTEX_SRC ASOCIALAUTH_SRC AIMAGE_SRC
    ADATAFORSEO_SRC AMOUNT_SRC AEVOAST_SRC EMCP_SRC SSEO_SRC SGALLERY_SRC)

case "$PACKAGES" in
    github)
        # Everything comes from docker/evo/sources.lock: no local tree is read.
        for v in EVO_SRC "${package_vars[@]}"; do export "$v=docker/evo/no-package"; done
        ;;
    packagist)
        for v in "${package_vars[@]}"; do export "$v=docker/evo/no-package"; done
        ;;
    local)
        # A path package has no version of its own; sCommerce needs seiger/sgallery ^1.5. Give the copies
        # in the image "<major>.<minor>.x-dev" from the checkout's latest tag.
        versions=""
        for pair in sGallery:SGALLERY_SRC sSeo:SSEO_SRC; do
            var="${pair#*:}"
            src="${!var:-}"
            tag="$( (cd "$root" && git -C "${src:-.}" describe --tags --abbrev=0) 2>/dev/null || true)" # relative: MSYS_NO_PATHCONV
            if [[ "$tag" =~ ^v?([0-9]+)\.([0-9]+) ]]; then versions+="${pair%%:*}=${BASH_REMATCH[1]}.${BASH_REMATCH[2]}.x-dev "; fi
        done
        export PACKAGE_VERSIONS="${versions% }"
        ;;
    *) die "PACKAGES is github, local or packagist (got $PACKAGES)" ;;
esac

compose() { # relative paths from the repository root, so no shell path conversion is involved
    (cd "$root" && "$docker" compose -p "$project" -f compose.yaml "$@")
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

secret_names=(evo_db_password evo_db_root_password evo_admin_password dolibarr_db_password dolibarr_db_root_password
    dolibarr_admin_password dolibarr_instance_id afina_secret stripe_secret_key stripe_webhook_secret jana_password
    manager_password term_password inspector_token)

adopt_shared_secrets() { # a second stand started before per-project secrets used secrets/; keep its credentials
    local name
    if [ "$project" = evo-shop-demo ] || [ -d "$secrets" ] || [ ! -s "$root/secrets/evo_db_password" ]; then return 0; fi
    [ -n "$("$docker" volume ls -q --filter "label=com.docker.compose.project=$project" 2>/dev/null)" ] || return 0
    mkdir -p "$secrets"
    for name in "${secret_names[@]}"; do
        if [ -f "$root/secrets/$name" ]; then cp -p "$root/secrets/$name" "$secrets/$name"; fi
    done
    echo "Copied the shared secrets/ of the existing stand $project into $secrets_rel/."
}

remove_secrets() { # only this project's files: secrets/ also holds the folders of the other projects
    local name
    for name in "${secret_names[@]}"; do rm -f "$secrets/$name"; done
    if [ "$project" != evo-shop-demo ]; then rm -rf "$secrets"; fi
}

make_secrets() {
    adopt_shared_secrets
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

port() { # $1 variable, $2 default: the environment, then .env (loaded above), then the default
    printf '%s' "${!1:-$2}"
}

stand_ports() {
    echo "$(port DEMO_SHOP_PORT 8621) $(port DEMO_DOLIBARR_PORT 8622) $(port DEMO_STRIPE_CHECKOUT_PORT 8624)" \
        "$(port DEMO_MAILPIT_PORT 8625) $(port DEMO_INSPECTOR_PORT 8626) $(port DEMO_INSPECTOR_SANDBOX_PORT 8627) $(port DEMO_S3_PORT 8628)"
}

check_docker() {
    command -v "$docker" >/dev/null 2>&1 || die "Docker is not installed (https://docs.docker.com/get-docker/)."
    "$docker" info >/dev/null 2>&1 || die "Docker is installed but not running, or this user may not use it."
    "$docker" compose version >/dev/null 2>&1 || die "Docker Compose v2 (\`docker compose\`) is missing; update Docker."
}

check_disk() { # the first build needs room for the images; later runs only a little
    local need=6 free dir
    [ -n "$("$docker" image ls -q "$DEMO_IMAGE_PREFIX-evo:$DEMO_IMAGE_TAG" 2>/dev/null)" ] && need=1
    for dir in "$root" "$("$docker" info --format '{{.DockerRootDir}}' 2>/dev/null || true)"; do
        if [ -z "$dir" ] || [ ! -d "$dir" ]; then continue; fi
        free="$(df -Pk "$dir" 2>/dev/null | awk 'NR==2 {print int($4 / 1048576)}')"
        [ -n "$free" ] || continue
        [ "$free" -ge "$need" ] || die "only $free GB free on the disk of $dir; the stand needs about $need GB more."
    done
}

check_ports() { # refuse to start when a port is taken by something that is not this stand
    local p owner
    for p in "$@"; do
        owner="$("$docker" ps --filter "publish=$p" --format '{{.Label "com.docker.compose.project"}} {{.Names}}' | head -n1)"
        if [ -n "$owner" ] && [ "${owner%% *}" != "$project" ]; then
            die "port $p is used by container ${owner#* }; set another port in .env (DEMO_*_PORT)."
        fi
        if [ -z "$owner" ] && (exec 3<>"/dev/tcp/127.0.0.1/$p") 2>/dev/null; then
            die "port $p is used by another program; set another port in .env (DEMO_*_PORT)."
        fi
    done
}

github_token() { # GITHUB_TOKEN, else the token of a signed-in gh; only ever passed as the build secret
    if [ -z "${GITHUB_TOKEN:-}" ] && command -v gh >/dev/null 2>&1; then
        GITHUB_TOKEN="$(gh auth token 2>/dev/null || true)"
    fi
    export GITHUB_TOKEN="${GITHUB_TOKEN:-}"
}

check_sources() { # every GitHub row of sources.lock is readable, before a long build fails on one
    local source repo commit code denied=""
    while read -r _ source repo _ commit _; do
        [ "$source" = github ] || continue
        if [ -n "$GITHUB_TOKEN" ]; then
            code="$(printf 'Authorization: Bearer %s\n' "$GITHUB_TOKEN" | curl -s -o /dev/null -w '%{http_code}' -m 30 -H @- \
                "https://api.github.com/repos/$repo/commits/$commit" || true)"
        else
            code="$(curl -sI -o /dev/null -w '%{http_code}' -m 30 "https://codeload.github.com/$repo/tar.gz/$commit" || true)"
        fi
        case "$code" in
            200) ;;
            000) die "cannot reach GitHub ($repo); the build needs network access." ;;
            *) denied+=" $repo" ;;
        esac
    done < <(tr -d '\r' < "$root/docker/evo/sources.lock" | grep -vE '^(#|name[[:space:]]|[[:space:]]*$)')
    [ -z "$denied" ] && return
    if [ -z "$GITHUB_TOKEN" ]; then
        die "these repositories cannot be read without a token:$denied
  Set GITHUB_TOKEN to a token with read access to them, or sign in with \`gh auth login\`, and run again."
    fi
    die "the GitHub token cannot read:$denied (or the pinned commit is gone; bin/demo.sh pin updates sources.lock)."
}

seed() { compose run --rm --no-deps evo-seed php /demo/seed.php "$@"; }

check_url() { # $1 label, $2 URL, $3 text the page must contain, or "HTTP <code>"; extra curl options after that
    local label="$1" url="$2" expect="$3" body code ok=0
    shift 3
    body="$(curl -sS -m 30 -w '\n%{http_code}' "$@" "$url" 2>&1 || true)"
    code="${body##*$'\n'}"
    if [[ "$expect" == "HTTP "* ]]; then
        [ "$code" = "${expect#HTTP }" ] && ok=1
    elif [ "$code" = 200 ] && grep -qF -- "$expect" <<<"$body"; then
        ok=1
    fi
    if [ "$ok" = 1 ]; then
        printf '  ok    %-22s %s (HTTP %s)\n' "$label" "$url" "$code"
    else
        printf '  FAIL  %-22s %s (HTTP %s, expected "%s")\n' "$label" "$url" "$code" "$expect"
        url_failures=$((url_failures + 1))
    fi
}

verify_urls() {
    local shop product
    shop="http://localhost:$(port DEMO_SHOP_PORT 8621)"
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
        printf '  ok    %-22s %s\n' "Google sign-in" "302 to accounts.google.com (placeholder client id)"
    else
        printf '  FAIL  %-22s %s\n' "Google sign-in" "${google:-no answer}"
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
    local shop jar page
    shop="http://localhost:$(port DEMO_SHOP_PORT 8621)"
    # A relative path: curl may be a native Windows build, which MSYS paths such as /tmp do not reach.
    mkdir -p "$root/tmp" && cd "$root" && jar="tmp/manager-cookies-$project.txt"
    curl -sS -m 30 -c "$jar" -b "$jar" "$shop/manager/" >/dev/null
    curl -sS -m 30 -c "$jar" -b "$jar" -X POST "$shop/manager/?a=0" -H "Referer: $shop/manager/" -H "Origin: $shop" \
        --data-urlencode "username=manager" --data-urlencode "password=$(cat "$secrets/manager_password")" -d ajax=1 -d rememberme=0 >/dev/null
    # A routing module lives at modules/<md5 of its name>.
    page="$(curl -sS -m 30 -c "$jar" -b "$jar" "$shop/manager/modules/$(printf aFina | md5sum | cut -c1-32)")"
    rm -f "$jar"
    echo "== aFina manager module (signed in as the Shop manager)"
    if grep -q "aFina · Overview" <<<"$page"; then
        echo "  ok    Modules > aFina: $(grep -oE '>(Overview|Connections|Deliveries|Mappings|Payments|Consumers)<' <<<"$page" | tr -d '<>' | sort -u | tr '\n' ' ')"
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
        printf '  %-8s %s tools\n' "$who" "$(grep -o '"name": *"[^"]*"' <<<"$tools" | wc -l | tr -d ' ')"
        for prefix in afina adolibarr avoucher; do
            names="$(grep -o "\"name\": *\"$prefix\.[^\"]*\"" <<<"$tools" | cut -d'"' -f4 | tr '\n' ' ')"
            printf '           %-10s %s\n' "$prefix" "${names:-none}"
            [ -n "$names" ] || { echo "  the $who token lists no $prefix.* tool: ${tools:0:300}" >&2; exit 1; }
        done
    done
}

verify() {
    verify_urls
    verify_manager_module
    verify_inspector
    seed verify
    if [ -n "$(compose --profile nosc ps -q evo-nosc 2>/dev/null)" ]; then
        compose --profile nosc run --rm --no-deps evo-nosc-seed php /demo/seed.php verify-nosc
    fi
}

credentials() {
    local shop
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
    echo "EVO, no shop   http://localhost:$(port DEMO_SHOP_NOSC_PORT 8623)/manager/   admin / $(cat "$secrets/evo_admin_password")   (after bin/demo.sh up-nosc)"
    echo "eMCP endpoint  $shop/mcp/content   (Authorization: Bearer <token>)"
    seed tokens | sed 's/^/  token /'
}

images() { # build the stand's images, or pull the published ones (DEMO_IMAGES=ghcr)
    if [ "${DEMO_IMAGES:-build}" = ghcr ]; then
        compose pull "$@" || die "cannot pull $DEMO_IMAGE_PREFIX-*:$DEMO_IMAGE_TAG. If the GHCR packages need a sign-in:
  gh auth token | $docker login ghcr.io -u <your GitHub user> --password-stdin"
        return
    fi
    if [ "$PACKAGES" = github ]; then
        github_token
        check_sources
    fi
    compose build "$@"
}

up() {
    check_docker
    check_disk
    make_secrets
    # shellcheck disable=SC2046
    check_ports $(stand_ports)
    images evo stripe-checkout inspector
    compose up -d --no-build --wait --wait-timeout 900
    seed seed
    verify
    echo
    echo "== The stand is ready (compose project $project)"
    credentials
}

host_path() { # a directory as the docker client sees it (Git Bash: a Windows drive path)
    (cd "$1" && { pwd -W 2>/dev/null || pwd; })
}

case "${1:-help}" in
    up)
        up
        ;;
    reset)
        compose --profile nosc down -v
        remove_secrets
        up
        ;;
    up-nosc)
        check_docker
        make_secrets
        check_ports "$(port DEMO_SHOP_NOSC_PORT 8623)"
        images evo-nosc
        compose --profile nosc up -d --no-build --wait --wait-timeout 900
        compose --profile nosc run --rm --no-deps evo-nosc-seed
        ;;
    seed)
        seed seed
        ;;
    verify)
        verify
        ;;
    e2e)
        seed e2e
        ;;
    credentials)
        credentials
        ;;
    pin)
        github_token
        "$docker" run --rm -e GITHUB_TOKEN -v "$(host_path "$root/docker/evo"):/w" -w /w php:8.4-cli-alpine \
            php sources.php pin sources.lock
        ;;
    order | pay | replay | status | refund | refund-confirm | map | unmap | tokens)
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
        remove_secrets
        ;;
    compose)
        shift
        compose "$@"
        ;;
    help | -h | --help)
        sed -n '2,35p' "$0" | sed 's/^# \{0,1\}//'
        ;;
    *)
        echo "Unknown command $1; see bin/demo.sh help" >&2
        exit 2
        ;;
esac
