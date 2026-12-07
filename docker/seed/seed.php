<?php
/**
 * evo-shop-demo seed and scenario tool. Runs in the `evo-seed` container (compose.yaml), called
 * by bin/demo.sh:
 *
 *   seed                 the Hearth & Co. shop: pages and Latte templates, catalogue with photos,
 *                        customers and the shop manager, connections, payment methods, mappings,
 *                        promo code, MCP tokens, aMount/aDataForSeo/aEvoAST demo data, and the
 *                        demo orders placed through the storefront; idempotent
 *   verify               the demo orders with their payments and Dolibarr sales orders, the gift
 *                        card mail, the MCP tools of both tokens and the package checks
 *   order [options]      a new storefront order (see parseOrderOptions), paid on the Stripe mock
 *   pay ORDER [METHOD]   the Checkout mock URL that pays what an order still owes (card|sepa_debit)
 *   replay ORDER         re-post the order's last Stripe webhook (same bytes, new signature)
 *   status ORDER         payment, ledger, deliveries, Dolibarr order
 *   refund ORDER [AMOUNT|rest] [--twice]
 *                        the admin refunds the order's card or SEPA payment on the order screen
 *                        (--twice: the same form posted again, as a double click)
 *   refund-confirm ORDER the bank confirms the order's pending SEPA refunds on the Checkout mock
 *   map SKU REF          save the product_sku mapping SKU -> the Dolibarr product with ref REF
 *   unmap SKU            delete that mapping (demo reset for the unmapped product scenario)
 *   tokens               the eMCP tokens of the admin and the shop manager
 *   seed-nosc            the shop without sCommerce (profile nosc): kernel boots, a payment gives
 *                        PaymentCaptured, aDolibarr fails with ORDER_SOURCE_MISSING
 *   verify-nosc          the checks of seed-nosc, without paying again
 *
 * Each step that touches EVO runs in its own PHP process as www-data, like web requests and
 * `afina:deliver`. Storefront orders go over HTTP with a cookie jar, the way a browser places them.
 * Everything that moves money is test mode on stripe-mock; no key here is real.
 */

declare(strict_types=1);

const SITE = 'default';
const STRIPE_ACCOUNT = 'acct_demo_shop';
const DOLIBARR_ACCOUNT = 'demo-dolibarr';
const STATE_FILE = '/var/www/html/core/custom/demo-seed.json';
const VAT_RATE = 20; // one demo rate for every line; see docs/scenarios
const PROMO_CODE = 'HOME10';

/**
 * The catalogue. `dolibarr` is the Dolibarr product ref: a SKU equal to its ref links by itself
 * (aDolibarr auto-link). HOME-TOWEL is sold in three colours whose variant SKUs are the Dolibarr
 * refs (docker/evo/demo-package Variants). HOME-VASE has another ref there and stays unmapped
 * (the unmapped product scenario). Gift cards are Virtual products and go to Dolibarr as vouchers.
 */
const CATALOGUE = [
    'HOME-MUG' => ['title' => 'Stoneware mug Tatra', 'price' => '12.90', 'weight' => 0.35, 'categories' => ['kitchen'],
        'intro' => 'Hand-glazed stoneware, 350 ml, dishwasher safe.', 'shape' => 'mug', 'colours' => ['#c9b8a3', '#8a5a3b']],
    'HOME-CANDLE' => ['title' => 'Soy candle Linden', 'price' => '18.50', 'weight' => 0.40, 'categories' => ['bedroom', 'gifts'],
        'intro' => 'Linden blossom and cedar, 40 hours, in a reusable glass.', 'shape' => 'candle', 'colours' => ['#e8dcc8', '#b08d57']],
    'HOME-TOWEL' => ['title' => 'Waffle cotton towel', 'price' => '24.00', 'weight' => 0.45, 'categories' => ['bedroom'],
        'intro' => 'Organic cotton waffle weave, 70 × 140 cm. Three colours.', 'shape' => 'towel',
        'colours' => ['#9caf88', '#d8c3a5', '#f4f1ea'], 'variants' => ['HOME-TOWEL-SAGE', 'HOME-TOWEL-SAND', 'HOME-TOWEL-WHITE']],
    'HOME-CUSHION' => ['title' => 'Linen cushion cover', 'price' => '29.90', 'weight' => 0.30, 'categories' => ['bedroom'],
        'intro' => 'Stonewashed linen, 50 × 50 cm, hidden zip.', 'shape' => 'cushion', 'colours' => ['#a7b3b8', '#5f6f75']],
    'HOME-BLANKET' => ['title' => 'Merino wool blanket', 'price' => '79.00', 'weight' => 1.20, 'categories' => ['bedroom'],
        'intro' => 'Woven merino, 130 × 180 cm, made in Slovakia.', 'shape' => 'blanket', 'colours' => ['#7d8f6e', '#4b5a40']],
    'HOME-VASE' => ['title' => 'Stoneware vase Dune', 'price' => '34.00', 'weight' => 0.90, 'categories' => ['kitchen'],
        'intro' => 'Matte sand glaze, 24 cm tall.', 'shape' => 'vase', 'colours' => ['#d6c6b0', '#a8957e'], 'dolibarr' => 'VASE-STONE'],
    'GIFT-25' => ['title' => 'Gift card 25 €', 'price' => '25.00', 'virtual' => true, 'categories' => ['gifts'],
        'intro' => 'A code by email right after payment. Pays for anything in the shop.', 'shape' => 'gift', 'colours' => ['#3b4a33', '#e8a94a']],
    'GIFT-50' => ['title' => 'Gift card 50 €', 'price' => '50.00', 'virtual' => true, 'categories' => ['gifts'],
        'intro' => 'A code by email right after payment. Pays for anything in the shop.', 'shape' => 'gift', 'colours' => ['#8a5a3b', '#f4f1ea']],
];

const CATEGORIES = [
    'kitchen' => ['title' => 'Kitchen', 'intro' => 'Mugs and vases for the slow morning.'],
    'bedroom' => ['title' => 'Bedroom & bath', 'intro' => 'Towels, cushions, blankets, candles.'],
    'gifts' => ['title' => 'Gifts', 'intro' => 'Gift cards by email, and candles that travel well.'],
];

/** Storefront pages: alias => [title, template alias]. All are uncached: the header shows the cart and the user. */
const PAGES = [
    'cart' => ['Cart', 'shop-cart'],
    'checkout' => ['Checkout', 'shop-checkout'],
    'thank-you' => ['Thank you', 'shop-thank-you'],
    'pay' => ['Pay your order', 'shop-pay'],
    'account' => ['Your account', 'shop-account'],
    'login' => ['Sign in', 'shop-login'],
    'not-found' => ['Page not found', 'shop-page'],
];

const TEMPLATES = [
    'shop-home' => 'Shop: home', 'shop-category' => 'Shop: category', 's_commerce_product' => 'Shop: product (sCommerce)',
    'shop-cart' => 'Shop: cart', 'shop-checkout' => 'Shop: checkout', 'shop-thank-you' => 'Shop: thank you',
    'shop-pay' => 'Shop: pay', 'shop-account' => 'Shop: account', 'shop-login' => 'Shop: sign in', 'shop-page' => 'Shop: page',
];

/** Dolibarr services aDolibarr links its own lines to; GIFT-ADVANCE is the voucher liability of gift cards (0 % VAT). */
const DOLIBARR_SERVICES = ['SHIPPING' => ['Delivery', VAT_RATE], 'ADJUSTMENT' => ['Price adjustment (EVO)', VAT_RATE],
    'GIFT-ADVANCE' => ['Gift card sold (voucher liability)', 0]];

const DELIVERIES = [
    'courier' => ['class' => 'Seiger\\sCommerce\\Delivery\\CourierDelivery', 'title' => 'Courier', 'cost' => '3.90',
        'description' => 'Delivered to your door in 1-2 working days.', 'dolibarr' => 'TRANS'],
    'pickup' => ['class' => 'Seiger\\sCommerce\\Delivery\\PickupDelivery', 'title' => 'Pickup in Bratislava', 'cost' => '0.00',
        'description' => 'Ready the next working day at Obchodna 1, Bratislava.', 'dolibarr' => 'CATCH'],
];

/** Jana is the trusted test customer (her orders are test orders); Peter checks out as a guest. */
const CUSTOMERS = [
    'jana' => ['email' => 'jana.test@example.test', 'first_name' => 'Jana', 'last_name' => 'Testova', 'phone' => '+421900000001',
        'registered' => true, 'city' => 'Bratislava', 'street' => 'Obchodna 12', 'zip' => '81106'],
    'peter' => ['email' => 'peter.guest@example.test', 'first_name' => 'Peter', 'last_name' => 'Guest', 'phone' => '+421900000002',
        'registered' => false, 'city' => 'Kosice', 'street' => 'Hlavna 5', 'zip' => '04001'],
];

const MANAGER = ['username' => 'manager', 'email' => 'manager@example.test', 'name' => 'Mira Manager', 'role' => 'Shop manager'];

/** aFina permissions of the shop manager: view and manage, never refund or capture. */
const MANAGER_EXTRA_PERMISSIONS = ['afina_view', 'afina_manage', 'emcp', 'exec_module', 'stask', 'scommerce_payment_record'];

/** Money actions the shop manager never gets. */
const MONEY_PERMISSIONS = ['afina_refund', 'afina_capture', 'scommerce_payment_refund', 'scommerce_payment_capture', 'scommerce_payment_cancel'];

/** The Refund button of the order screen needs both: sCommerce shows it, aFina runs it. */
const REFUND_PERMISSIONS = ['scommerce_payment_refund', 'afina_refund'];

/**
 * The demo orders, placed through the storefront in this order (HOME-1001 ... once the database is fresh):
 * a card order, a gift card purchase, a promo order paid partly with that gift card, a SEPA order,
 * and a guest order (live: refused, the stand's live Stripe key is fake).
 */
const SEED_ORDERS = [
    'card' => ['customer' => 'jana', 'delivery' => 'courier', 'method' => 'card', 'items' => [['HOME-MUG', 2], ['HOME-TOWEL-SAND', 1]]],
    'giftcard' => ['customer' => 'jana', 'delivery' => 'courier', 'method' => 'card', 'items' => [['GIFT-50', 1], ['HOME-CANDLE', 1]]],
    'partial' => ['customer' => 'jana', 'delivery' => 'pickup', 'method' => 'giftcard', 'promo' => PROMO_CODE, 'giftcard' => 'from:giftcard',
        'rest' => 'card', 'items' => [['HOME-BLANKET', 1]]],
    'sepa' => ['customer' => 'jana', 'delivery' => 'courier', 'method' => 'sepa_debit', 'items' => [['HOME-CUSHION', 1]]],
    'guest' => ['customer' => 'peter', 'delivery' => 'pickup', 'method' => 'card', 'items' => [['HOME-MUG', 1]], 'expect' => 'unpaid'],
    // Refunded by the admin on the order screen (seedRefunds): one mug, then the rest, then cancelled.
    'refund' => ['customer' => 'jana', 'delivery' => 'courier', 'method' => 'card', 'items' => [['HOME-MUG', 2], ['HOME-CANDLE', 1]]],
    // The towel refunded, the delivery kept: pending until the bank confirms on the Checkout mock.
    'sepa_refund' => ['customer' => 'jana', 'delivery' => 'courier', 'method' => 'sepa_debit', 'items' => [['HOME-TOWEL-WHITE', 1]]],
];

/** What the admin refunds of the refund orders, in this order (amounts in EUR; `rest` is what is left). */
const SEED_REFUNDS = [
    'refund' => [['partial', '12.90', 'One mug came back broken'], ['full', 'rest', 'requested_by_customer']],
    'sepa_refund' => [['partial', '24.00', 'Towel returned']],
];

$action = $argv[1] ?? 'seed';

// ------------------------------------------------------------------ helpers (no EVO needed)

function say(string $line = ''): void
{
    fwrite(STDOUT, $line . PHP_EOL);
}

function fail(string $line): never
{
    fwrite(STDERR, 'FAILED: ' . $line . PHP_EOL);
    exit(1);
}

function secretFile(string $env): string
{
    $file = (string) getenv($env);
    $value = $file !== '' && is_readable($file) ? trim((string) file_get_contents($file)) : '';
    return $value !== '' ? $value : fail("$env is not readable");
}

/** @return array{status:int, json:mixed, body:string, headers:array<string,string>} */
function http(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30, ?string $cookies = null): array
{
    $ch = curl_init($url);
    $responseHeaders = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$responseHeaders): int {
            if (str_contains($line, ':')) {
                [$k, $v] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($k))] = trim($v);
            }
            return strlen($line);
        },
    ]);
    if ($cookies !== null) {
        curl_setopt($ch, CURLOPT_COOKIEFILE, $cookies);
        curl_setopt($ch, CURLOPT_COOKIEJAR, $cookies);
    }
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        return ['status' => 0, 'json' => null, 'body' => $error, 'headers' => []];
    }
    return ['status' => $status, 'json' => json_decode((string) $raw, true), 'body' => (string) $raw, 'headers' => $responseHeaders];
}

function state(?array $merge = null): array
{
    $state = is_file(STATE_FILE) ? (json_decode((string) file_get_contents(STATE_FILE), true) ?: []) : [];
    if ($merge !== null) {
        $state = array_replace_recursive($state, $merge);
        file_put_contents(STATE_FILE, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
        @chown(STATE_FILE, 'www-data');
        @chmod(STATE_FILE, 0640);
    }
    return $state;
}

/** Runs one step of this script in a fresh PHP process, as www-data like the site itself. */
function step(string $name, string ...$args): void
{
    passthru(stepCommand($name, ...$args), $code);
    if ($code !== 0) {
        fail("step $name exited with $code");
    }
}

/** @return mixed the JSON a step printed on its last line */
function stepJson(string $name, string ...$args): mixed
{
    $out = trim((string) shell_exec(stepCommand($name, ...$args)));
    $lines = explode("\n", $out);
    return json_decode((string) end($lines), true);
}

function stepCommand(string $name, string ...$args): string
{
    return 'su -s /bin/sh www-data -c ' . escapeshellarg('php ' . escapeshellarg(__FILE__) . ' step ' . escapeshellarg($name)
        . ($args ? ' ' . implode(' ', array_map('escapeshellarg', $args)) : ''));
}

function artisan(string $command): string
{
    // Steps already run as www-data, where su would wait for a password.
    $run = posix_geteuid() === 0 ? 'su -s /bin/sh www-data -c ' . escapeshellarg("php artisan $command") : "php artisan $command";
    return (string) shell_exec("cd /var/www/html/core && $run 2>&1");
}

function deliverNow(): void
{
    artisan('afina:deliver --limit=100');
}

/** @template T @param callable():T $probe @return T|null */
function waitFor(callable $probe, int $seconds, int $pause = 2): mixed
{
    $until = time() + $seconds;
    do {
        $value = $probe();
        if ($value) {
            return $value;
        }
        sleep($pause);
    } while (time() < $until);
    return null;
}

function money(string|float|int $amount): string
{
    return number_format((float) $amount, 2, '.', '');
}

function minor(string|float|int $amount): int
{
    return (int) round(((float) $amount) * 100);
}

/** SKU of the catalogue product a (variant) SKU belongs to, and the cart option id of the variant. */
function productOf(string $sku): array
{
    $sku = strtoupper($sku);
    if (isset(CATALOGUE[$sku])) {
        return [$sku, 0];
    }
    foreach (CATALOGUE as $product => $item) {
        $index = array_search($sku, $item['variants'] ?? [], true);
        if ($index !== false) {
            return [$product, $index + 1];
        }
    }
    fail("unknown SKU $sku; the catalogue has " . implode(', ', array_keys(CATALOGUE)) . ' and the towel colours '
        . implode(', ', CATALOGUE['HOME-TOWEL']['variants']));
}

function publicUrl(): string
{
    return rtrim((string) getenv('EVO_PUBLIC_URL'), '/');
}

// ---------------------------------------------------------------- Dolibarr (over its REST API)

function dolibarrUrl(string $path): string
{
    return rtrim((string) getenv('DOLIBARR_URL'), '/') . '/api/index.php/' . ltrim($path, '/');
}

function dolibarr(string $method, string $path, ?array $body = null): array
{
    $key = state()['dolibarr']['api_key'] ?? fail('no Dolibarr API key yet: run the seed first');
    $headers = ['Accept: application/json', 'DOLAPIKEY: ' . $key];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    return http($method, dolibarrUrl($path), $headers, $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR));
}

/** @return list<array<string,mixed>> */
function dolibarrList(string $path, string $filter, int $limit = 10): array
{
    $r = dolibarr('GET', $path . '?' . http_build_query(['sqlfilters' => $filter, 'limit' => $limit]));
    return $r['status'] === 200 && is_array($r['json']) ? array_values($r['json']) : [];
}

function dolibarrFind(string $path, string $filter): ?int
{
    $rows = dolibarrList($path, $filter, 1);
    return isset($rows[0]['id']) ? (int) $rows[0]['id'] : (isset($rows[0]['rowid']) ? (int) $rows[0]['rowid'] : null);
}

function dolibarrDictionary(string $dictionary, string $code): int
{
    foreach (dolibarrList('setup/dictionary/' . $dictionary, "(t.code:=:'$code')") as $row) {
        $id = (int) ($row['id'] ?? $row['rowid'] ?? 0);
        if ($id > 0) {
            return $id;
        }
    }
    fail("Dolibarr dictionary $dictionary has no code $code");
}

/**
 * A "Gift card" payment type: aVoucher records a gift card payment as an aFina capture with the
 * method code giftcard, which aDolibarr maps like any payment method. Dolibarr's REST API cannot add
 * dictionary entries, so this one row goes in through its database.
 */
function dolibarrGiftCardType(): int
{
    $pdo = new PDO('mysql:host=' . (getenv('DOLIBARR_DB_HOST') ?: 'dolibarr-db') . ';dbname=dolibarr;charset=utf8mb4', 'dolibarr',
        secretFile('DOLIBARR_DB_PASSWORD_FILE'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $find = $pdo->prepare("SELECT id FROM llx_c_paiement WHERE code = 'GIFT' AND entity = 1");
    $find->execute();
    if (!($id = (int) $find->fetchColumn())) {
        $pdo->exec("INSERT INTO llx_c_paiement (entity, code, libelle, type, active, position) VALUES (1, 'GIFT', 'Gift card', 2, 1, 0)");
        $id = (int) $pdo->lastInsertId();
    }
    return $id;
}

function dolibarrSetup(): void
{
    $login = waitFor(static function () {
        $r = http('POST', dolibarrUrl('login'), ['Content-Type: application/json', 'Accept: application/json'],
            json_encode(['login' => 'admin', 'password' => secretFile('DOLIBARR_ADMIN_PASSWORD_FILE')]));
        return $r['status'] === 200 ? $r : null;
    }, 180) ?? fail('the Dolibarr login API did not answer');
    // The demo uses the admin's API key (Dolibarr makes one at the first login call).
    state(['dolibarr' => ['api_key' => (string) $login['json']['success']['token']]]);

    $warehouse = dolibarrFind('warehouses', "(t.ref:=:'Demo warehouse')")
        ?? (int) (dolibarr('POST', 'warehouses', ['label' => 'Demo warehouse', 'statut' => 1])['json'] ?: fail('warehouse'));

    $products = [];
    foreach (CATALOGUE as $sku => $item) {
        if (!empty($item['virtual'])) {
            continue; // gift cards go to the voucher liability service
        }
        foreach ($item['variants'] ?? [$item['dolibarr'] ?? $sku] as $i => $ref) {
            $label = isset($item['variants']) ? $item['title'] . ', ' . ['sage', 'sand', 'chalk white'][$i] : $item['title'];
            $products[$ref] = [$label, $item['price'], 0, VAT_RATE];
        }
    }
    foreach (DOLIBARR_SERVICES as $ref => [$label, $rate]) {
        $products[$ref] = [$label, '0', 1, $rate];
    }
    $ids = [];
    foreach ($products as $ref => [$label, $price, $type, $rate]) {
        $id = dolibarrFind('products', "(t.ref:=:'$ref')");
        if ($id === null) {
            $created = dolibarr('POST', 'products', ['ref' => $ref, 'label' => $label, 'price' => (float) $price,
                'price_base_type' => 'TTC', 'tva_tx' => $rate, 'status' => 1, 'status_buy' => 1, 'type' => $type]);
            $id = (int) ($created['json'] ?: fail("product $ref: " . $created['body']));
            if ($type === 0) {
                dolibarr('POST', 'stockmovements', ['product_id' => $id, 'warehouse_id' => $warehouse, 'qty' => 100,
                    'type' => 0, 'movementcode' => 'DEMO', 'label' => 'Demo opening stock']);
            }
        }
        $ids[$ref] = $id;
    }

    $codes = ['card' => dolibarrDictionary('payment_types', 'CB'), 'sepa_debit' => dolibarrDictionary('payment_types', 'PRE'),
        'giftcard' => dolibarrGiftCardType()];
    foreach (DELIVERIES as $name => $delivery) {
        $codes[$name] = dolibarrDictionary('shipping_methods', $delivery['dolibarr']);
    }
    state(['dolibarr' => ['warehouse_id' => $warehouse, 'products' => $ids, 'codes' => $codes]]);
    say("Dolibarr: warehouse $warehouse; products " . implode(', ', array_keys($ids)));
    say("Dolibarr: payment types card CB {$codes['card']}, sepa_debit PRE {$codes['sepa_debit']}, giftcard GIFT {$codes['giftcard']};"
        . ' shipping modes ' . implode(', ', array_map(static fn($n) => DELIVERIES[$n]['dolibarr'] . ' ' . $codes[$n], array_keys(DELIVERIES))));
}

// ------------------------------------------------------------------------ Stripe (stripe-mock)

/** Posts a raw Stripe event body, signed like Stripe does: t=<time>,v1=HMAC-SHA256(whsec, "t.body"). */
function postWebhook(string $body): array
{
    $t = time();
    $signature = hash_hmac('sha256', "$t.$body", secretFile('STRIPE_WEBHOOK_SECRET_FILE'));
    $url = 'http://' . (getenv('EVO_WEB_HOST') ?: 'evo') . '/afina/finance/webhooks/' . state()['connections']['stripe']['public_id'];
    return http('POST', $url, ['Content-Type: application/json', "Stripe-Signature: t=$t,v1=$signature"], $body);
}

function stripe(string $method, string $path, array $form = []): array
{
    $r = http($method, rtrim((string) getenv('AFINA_STRIPE_API_BASE'), '/') . '/v1/' . $path,
        ['Authorization: Bearer ' . secretFile('STRIPE_SECRET_KEY_FILE'), 'Content-Type: application/x-www-form-urlencoded'],
        http_build_query($form));
    return $r['status'] === 200 ? $r['json'] : fail("stripe-mock $path: HTTP {$r['status']} {$r['body']}");
}

/** The shop without sCommerce has its own connection: the seed pays with card 4242 and signs the webhook itself. */
function noscWebhook(string $paymentId, string $session, int $amountMinor): array
{
    $pm = stripe('POST', 'payment_methods', ['type' => 'card', 'card' => ['number' => '4242424242424242', 'exp_month' => 12,
        'exp_year' => (int) date('Y') + 2, 'cvc' => '123']]);
    $pi = stripe('POST', 'payment_intents', ['amount' => $amountMinor, 'currency' => 'eur', 'payment_method' => $pm['id'], 'confirm' => 'true']);
    $event = ['id' => 'evt_demo_' . substr(hash('sha256', $paymentId), 0, 24), 'object' => 'event', 'api_version' => '2026-11-18.endive',
        'type' => 'checkout.session.completed', 'livemode' => false, 'created' => time(),
        'data' => ['object' => ['id' => $session, 'object' => 'checkout.session', 'mode' => 'payment', 'status' => 'complete',
            'payment_status' => 'paid', 'payment_intent' => $pi['id'], 'amount_total' => $amountMinor, 'currency' => 'eur',
            'client_reference_id' => $paymentId, 'metadata' => ['afina_payment_id' => $paymentId]]]];
    return postWebhook(json_encode($event, JSON_UNESCAPED_SLASHES));
}

function checkoutMock(): string
{
    return rtrim((string) (getenv('STRIPE_CHECKOUT_URL') ?: 'http://stripe-checkout:8080'), '/');
}

/** The Checkout mock as the browser reaches it. */
function checkoutMockPublic(): string
{
    return rtrim((string) (getenv('STRIPE_CHECKOUT_PUBLIC_URL') ?: 'http://localhost:8624'), '/');
}

/** The refunds of a Checkout Session's PaymentIntent, read from the Refunds API like aFinaStripe's findRefund(). */
function mockRefunds(string $session): array
{
    $intent = (string) (http('GET', checkoutMock() . "/sessions/$session")['json']['payment_intent'] ?? '');
    if ($intent === '') {
        return [];
    }
    $r = http('GET', checkoutMock() . '/v1/refunds?' . http_build_query(['payment_intent' => $intent, 'limit' => 100]),
        ['Authorization: Bearer ' . secretFile('STRIPE_SECRET_KEY_FILE')]);
    return $r['status'] === 200 ? (array) ($r['json']['data'] ?? []) : fail("Refunds API of the Checkout mock: HTTP {$r['status']} {$r['body']}");
}

/**
 * What the customer does on the Checkout mock's pay page: pay (card, or SEPA submitted), then SEPA
 * settles. Returns the URL Checkout sends the customer back to.
 */
function mockPay(string $session, bool $sepa): ?string
{
    $r = http('POST', checkoutMock() . "/pay/$session", ['Content-Type: application/x-www-form-urlencoded'], 'action=pay');
    if (!in_array($r['status'], [200, 303], true)) {
        fail("Checkout mock pay: HTTP {$r['status']} " . substr($r['body'], 0, 300));
    }
    $back = $r['headers']['location'] ?? null;
    if ($sepa) {
        $r = http('POST', checkoutMock() . "/pay/$session", ['Content-Type: application/x-www-form-urlencoded'], 'action=confirm');
        in_array($r['status'], [200, 303], true) || fail("Checkout mock confirm: HTTP {$r['status']}");
        $back ??= $r['headers']['location'] ?? null;
    }
    $stored = http('GET', checkoutMock() . "/sessions/$session")['json'] ?? [];
    foreach ((array) ($stored['log'] ?? []) as $hook) {
        say("  Stripe mock: signed {$hook['event']} -> aFina webhook HTTP {$hook['status']}");
        $hook['status'] === 200 || fail('the aFina webhook refused the event: ' . ($hook['response'] ?? ''));
    }
    $back !== null || fail('Stripe Checkout sent the customer nowhere after paying');
    say("  Stripe mock: paid, the customer returns to $back");
    str_starts_with($back, publicUrl() . '/thank-you/?order=') || fail('Stripe Checkout does not return to the storefront thank-you page');
    return $back;
}

// ------------------------------------------------------------- the storefront, like a browser

/** A browser on the storefront: one cookie jar (one EVO session). */
final class Shopper
{
    private string $jar;
    private string $base;

    public function __construct(public readonly string $name)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'shop');
        $this->base = 'http://' . (getenv('EVO_WEB_HOST') ?: 'evo');
    }

    public function get(string $path): array
    {
        return http('GET', $this->base . $path, ['Accept: text/html'], null, 30, $this->jar);
    }

    public function token(): string
    {
        $page = $this->get('/');
        preg_match('~<meta name="csrf-token" content="([^"]*)"~', $page['body'], $m) || fail("no CSRF token on the home page (HTTP {$page['status']})");
        return html_entity_decode($m[1]);
    }

    public function json(string $path, array $data): array
    {
        return http('POST', $this->base . $path, ['Content-Type: application/json', 'Accept: application/json',
            'X-CSRF-TOKEN: ' . $this->token()], json_encode($data), 60, $this->jar);
    }

    public function form(string $path, array $data, bool $withToken = true): array
    {
        if ($withToken) {
            $data['_token'] = $this->token();
        }
        return http('POST', $this->base . $path, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query($data), 60, $this->jar);
    }

    public function login(string $login, string $password): void
    {
        $r = $this->form('/asocialauth/credentials/login', ['login' => $login, 'password' => $password, 'return' => '/account/']);
        $account = $this->get('/account/');
        str_contains($account['body'], 'Signed in as') || fail("$login could not sign in (login HTTP {$r['status']}: "
            . substr(strip_tags($r['body']), 0, 200) . ')');
    }
}

/** A browser in the EVO manager, signed in as one manager user: the order screen of Commerce and its buttons. */
final class ManagerSession
{
    private string $jar;
    private string $base;
    private string $token;

    public function __construct(public readonly string $username, string $password)
    {
        $this->jar = tempnam(sys_get_temp_dir(), 'mgr');
        $this->base = 'http://' . (getenv('EVO_WEB_HOST') ?: 'evo');
        http('GET', "$this->base/manager/", [], null, 30, $this->jar);
        http('POST', "$this->base/manager/?a=0", [...$this->origin(), 'Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['username' => $username, 'password' => $password, 'ajax' => 1, 'rememberme' => 0]), 30, $this->jar);
        $page = http('GET', "$this->base/manager/", [], null, 30, $this->jar);
        preg_match('~name="csrf-token" content="([^"]+)"~', $page['body'], $m)
            || fail("$username could not sign in to the EVO manager (HTTP {$page['status']})");
        $this->token = html_entity_decode($m[1]);
    }

    /**
     * The payments ledger of the order screen: per row its columns and, if this user is offered it,
     * the refund form (nonce and the refundable amount it is prefilled with).
     *
     * @return list<array{id: int, kind: string, status: string, amount: string, provider: string, refund: ?string, refundable: ?string}>
     */
    public function payments(int $orderId): array
    {
        $page = http('GET', $this->module() . "&get=order&i=$orderId", [], null, 30, $this->jar);
        str_contains($page['body'], 'data-order-payments') || fail("the order screen of order #$orderId did not open for $this->username (HTTP {$page['status']})");
        preg_match_all('~<tr data-payment="(\d+)"[^>]*>(.*?)</tr>~s', $page['body'], $rows, PREG_SET_ORDER);
        return array_map(static function (array $row): array {
            preg_match_all('~<td[^>]*>(.*?)</td>~s', $row[2], $cells);
            $cell = static fn (int $n) => trim(preg_replace('~\s+~', ' ', strip_tags($cells[1][$n] ?? '')));
            preg_match('~data-payment-form="refund">.*?data-payment-amount value="([0-9.]*)".*?data-payment-action="refund" data-nonce="([0-9a-f]+)"~s', $row[2], $form);
            return ['id' => (int) $row[1], 'kind' => $cell(1), 'status' => $cell(2), 'amount' => $cell(3), 'provider' => $cell(4),
                'refund' => $form[2] ?? null, 'refundable' => $form[1] ?? null];
        }, $rows);
    }

    /** What the Refund button posts (sCommerce orderPaymentAction): the answer's success, state and message. */
    public function refund(int $orderId, int $paymentId, string $nonce, string $amount, string $reason): array
    {
        $r = http('POST', $this->module() . '&get=orderPaymentAction', [...$this->origin(), 'Accept: application/json', 'X-Requested-With: XMLHttpRequest',
            'Content-Type: application/x-www-form-urlencoded'], http_build_query(['_token' => $this->token, 'action' => 'refund',
            'order' => $orderId, 'payment' => $paymentId, 'nonce' => $nonce, 'amount' => $amount, 'reason' => $reason]), 60, $this->jar);
        return ['http' => $r['status']] + (is_array($r['json']) ? $r['json'] : ['success' => false, 'message' => substr(strip_tags($r['body']), 0, 300)]);
    }

    /** Saves the order screen with a new status, the other fields as they are (sCommerce orderSave). */
    public function setStatus(int $orderId, int $status): void
    {
        $r = http('POST', $this->module() . "&get=orderSave&i=$orderId", [...$this->origin(), 'Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['_token' => $this->token, 'status' => $status, 'back' => "&get=order&i=$orderId"]), 60, $this->jar);
        in_array($r['status'], [200, 302, 303], true) || fail("saving order #$orderId as $this->username: HTTP {$r['status']}");
    }

    /** The manager refuses a POST whose Origin and Referer are not the site's published address. */
    private function origin(): array
    {
        return ['Origin: ' . publicUrl(), 'Referer: ' . publicUrl() . '/manager/'];
    }

    /** The Commerce module; a module's id is the md5 of its (English) name. */
    private function module(): string
    {
        return "$this->base/manager/index.php?a=112&_token=" . rawurlencode($this->token) . '&id=' . md5('Commerce');
    }
}

// ------------------------------------------------------------------------- EVO-side steps

function bootEvo(): void
{
    define('EVO_API_MODE', true);
    define('IN_INSTALL_MODE', false);
    define('IN_MANAGER_MODE', true);
    chdir('/var/www/html/core');
    require '/var/www/html/core/bootstrap.php';
    evo();
}

function db(): \Illuminate\Database\Connection
{
    return \Illuminate\Support\Facades\DB::connection();
}

function connections(): \Elcreator\aFina\Connections\ConnectionRepository
{
    return app(\Elcreator\aFina\Connections\ConnectionRepository::class);
}

function mappings(): \Elcreator\aFina\Mappings\MappingRepository
{
    return app(\Elcreator\aFina\Mappings\MappingRepository::class);
}

function connection(string $provider, string $account, string $environment = 'test'): \Elcreator\aFina\Connections\Connection
{
    foreach (connections()->list($provider) as $existing) {
        if ($existing->accountKey() === $account && $existing->environment() === $environment) {
            return $existing;
        }
    }
    return connections()->upsert(match ($provider) {
        'stripe' => new \Elcreator\aFina\Connections\ConnectionChange('stripe', 'payment', $environment, $account, 'active',
            ['account_id' => $account, 'environment' => $environment]),
        'dolibarr' => new \Elcreator\aFina\Connections\ConnectionChange('dolibarr', 'erp', 'test', $account, 'active',
            ['base_url' => (string) getenv('DOLIBARR_URL'), 'allow_http' => true, 'site' => SITE]),
    });
}

function putMapping(string $domain, string $key, int|float|string|array $value): void
{
    $dolibarr = state()['connections']['dolibarr']['id'];
    $current = mappings()->getExact(new \Elcreator\aFina\Mappings\MappingQuery($domain, $key, $dolibarr, 'test'));
    if ($current === null || $current->value != $value) {
        mappings()->put(new \Elcreator\aFina\Mappings\MappingChange($domain, $key, $value, $dolibarr, 'test'));
    }
}

function setting(string $name, string $value): void
{
    db()->table('system_settings')->updateOrInsert(['setting_name' => $name], ['setting_value' => $value]);
}

function templateId(string $alias): int
{
    return (int) db()->table('site_templates')->where('templatealias', $alias)->value('id');
}

/** A document, found by alias and parent; created or updated to the given fields. */
function page(string $alias, int $parent, array $fields): int
{
    $now = time();
    $fields += ['published' => 1, 'cacheable' => 0, 'searchable' => 1, 'richtext' => 0, 'hidemenu' => 0, 'isfolder' => 0,
        'type' => 'document', 'contentType' => 'text/html', 'alias_visible' => 1, 'editedon' => $now];
    $id = db()->table('site_content')->where('alias', $alias)->where('parent', $parent)->where('deleted', 0)->value('id');
    if ($id === null) {
        $id = db()->table('site_content')->insertGetId($fields + ['alias' => $alias, 'parent' => $parent, 'createdon' => $now,
            'publishedon' => $now, 'content' => '', 'introtext' => '', 'createdby' => 1, 'editedby' => 1, 'publishedby' => 1]);
    } else {
        db()->table('site_content')->where('id', $id)->update($fields);
    }
    return (int) $id;
}

/** Templates (aLatteX file templates in views/), pages, categories, and the site settings. */
function stepSite(): void
{
    foreach (TEMPLATES as $alias => $name) {
        if (templateId($alias) === 0) {
            db()->table('site_templates')->insert(['templatename' => $name, 'templatealias' => $alias, 'description' => 'views/' . $alias . '.latte',
                'content' => '', 'selectable' => 1, 'createdon' => time(), 'editedon' => time()]);
        }
        // Template code lives in views/<alias>.latte, pinned to Latte (Evolution CMS 3.5 template source "file").
        $schema = db()->getSchemaBuilder();
        db()->table('site_templates')->where('templatealias', $alias)->update(array_filter([
            'templatesource' => $schema->hasColumn('site_templates', 'templatesource') ? 'file' : null,
            'templatefileextension' => $schema->hasColumn('site_templates', 'templatefileextension') ? 'latte' : null]));
    }
    $root = 1;
    // The start page's alias stays out of the category and product URLs (/kitchen/home-mug/).
    db()->table('site_content')->where('id', $root)->update(['pagetitle' => 'Hearth & Co.', 'longtitle' => 'Home goods, made to last',
        'alias' => 'home', 'alias_visible' => 0,
        'template' => templateId('shop-home'), 'cacheable' => 0, 'published' => 1, 'content' => '', 'editedon' => time()]);
    $categories = [];
    $i = 1;
    foreach (CATEGORIES as $alias => $c) {
        $categories[$alias] = page($alias, $root, ['pagetitle' => $c['title'], 'introtext' => $c['intro'], 'isfolder' => 1,
            'template' => templateId('shop-category'), 'menuindex' => $i++]);
    }
    $pages = [];
    foreach (PAGES as $alias => [$title, $template]) {
        $pages[$alias] = page($alias, 0, ['pagetitle' => $title, 'template' => templateId($template), 'hidemenu' => 1, 'menuindex' => 50 + $i++,
            'searchable' => $alias === 'not-found' ? 0 : 1,
            'content' => $alias === 'not-found' ? '<p>We could not find this page. <a href="/">Back to the shop</a>.</p>' : '']);
    }
    $settings = [
        'site_name' => 'Hearth & Co.', 'friendly_urls' => '1', 'use_alias_path' => '1', 'friendly_url_suffix' => '/',
        'chunk_processor' => 'aLatteX', 'error_page' => (string) $pages['not-found'], 'unauthorized_page' => (string) $pages['login'],
        'site_start' => (string) $root, 'server_protocol' => 'http',
        // Every mail of the shop goes to Mailpit.
        'email_method' => 'smtp', 'smtp_host' => 'mailpit', 'smtp_port' => '1025', 'smtp_auth' => '0', 'smtp_secure' => 'none',
        'smtp_autotls' => '0', 'emailsender' => 'shop@hearth.example.test',
    ];
    foreach ($settings as $name => $value) {
        setting($name, $value);
    }
    evo()->clearCache('full');
    state(['evo' => ['categories' => $categories, 'pages' => $pages]]);
    say('EVO: Latte templates ' . implode(', ', array_keys(TEMPLATES)) . '; categories ' . implode(', ', array_keys($categories))
        . '; pages ' . implode(', ', array_keys($pages)) . '; chunk processor aLatteX; mail to Mailpit');
}

/** A simple product picture drawn with GD (the stand's own artwork, no third-party photos). */
function drawProduct(string $file, string $shape, string $background, string $accent, string $label): void
{
    $w = 800;
    $img = imagecreatetruecolor($w, $w);
    $rgb = static fn(string $hex) => array_map('hexdec', str_split(ltrim($hex, '#'), 2));
    $c = static fn(string $hex, int $alpha = 0) => imagecolorallocatealpha($img, ...[...$rgb($hex), $alpha]);
    $bg = $rgb($background);
    $light = sprintf('#%02x%02x%02x', min(255, $bg[0] + 40), min(255, $bg[1] + 40), min(255, $bg[2] + 40));
    imagefilledrectangle($img, 0, 0, $w, $w, $c($light));
    imagefilledrectangle($img, 0, 560, $w, $w, $c($background));
    $main = $c($accent);
    $shade = $c('#000000', 100);
    imagefilledellipse($img, 400, 600, 420, 60, $shade);
    switch ($shape) {
        case 'mug':
            imagefilledrectangle($img, 270, 300, 500, 590, $main);
            imagesetthickness($img, 28);
            imagearc($img, 520, 440, 120, 150, 270, 90, $main);
            break;
        case 'candle':
            imagefilledrectangle($img, 300, 330, 500, 590, $main);
            imagefilledrectangle($img, 300, 330, 500, 360, $c('#ffffff', 70));
            imagesetthickness($img, 5);
            imageline($img, 400, 330, 400, 290, $c('#2b2723'));
            imagefilledellipse($img, 400, 270, 34, 60, $c('#e8a94a'));
            break;
        case 'towel':
            imagefilledrectangle($img, 230, 250, 570, 590, $main);
            for ($y = 270; $y < 590; $y += 24) {
                imageline($img, 230, $y, 570, $y, $c('#000000', 115));
            }
            imagefilledrectangle($img, 230, 520, 570, 545, $c('#ffffff', 80));
            break;
        case 'cushion':
            imagefilledpolygon($img, [220, 330, 400, 280, 580, 330, 600, 590, 200, 590], $main);
            imagefilledellipse($img, 400, 440, 30, 30, $c('#000000', 100));
            break;
        case 'blanket':
            for ($i = 0; $i < 4; $i++) {
                imagefilledrectangle($img, 200, 470 - $i * 50, 600, 510 - $i * 50, $i % 2 ? $c($background) : $main);
            }
            imagefilledrectangle($img, 200, 510, 600, 590, $main);
            break;
        case 'vase':
            imagefilledellipse($img, 400, 480, 260, 240, $main);
            imagefilledrectangle($img, 350, 230, 450, 400, $main);
            imagefilledellipse($img, 400, 232, 120, 30, $c('#000000', 90));
            break;
        case 'gift':
            imagefilledrectangle($img, 160, 300, 640, 590, $main);
            imagefilledrectangle($img, 380, 300, 420, 590, $c($background));
            imagefilledrectangle($img, 160, 420, 640, 455, $c($background));
            break;
    }
    $font = 5;
    imagestring($img, $font, 40, 40, 'Hearth & Co.', $c('#2b2723'));
    imagestring($img, $font, 40, 740, $label, $c('#2b2723'));
    @mkdir(dirname($file), 0775, true);
    imagejpeg($img, $file, 86);
    imagedestroy($img);
}

/** Catalogue (sCommerce products, categories, sGallery photos, sSeo meta), deliveries, people. */
function stepShop(): void
{
    $categories = state()['evo']['categories'];
    $products = [];
    foreach (CATALOGUE as $sku => $item) {
        $product = \Seiger\sCommerce\Models\sProduct::query()->where('sku', $sku)->first() ?? new \Seiger\sCommerce\Models\sProduct();
        $product->sku = $sku;
        $product->alias = strtolower($sku);
        $product->price_regular = (float) $item['price'];
        $product->currency = 'EUR';
        $product->published = 1;
        $product->availability = 1;
        $product->mode = !empty($item['virtual']) ? \Seiger\sCommerce\Models\sProduct::MODE_VIRTUAL : \Seiger\sCommerce\Models\sProduct::MODE_SIMPLE;
        $product->inventory = !empty($item['virtual']) ? 0 : max(100, (int) $product->inventory);
        $product->save();
        $id = (int) $product->id;

        db()->table('s_product_translates')->updateOrInsert(['product' => $id, 'lang' => 'base'], ['pagetitle' => $item['title'],
            'introtext' => $item['intro'], 'content' => '<p>' . htmlspecialchars($item['intro']) . '</p><p>Every Hearth &amp; Co. piece is a demo product of evo-shop-demo; nothing is shipped.</p>',
            'created_at' => now(), 'updated_at' => now()]);
        foreach ($item['categories'] as $position => $alias) {
            db()->table('s_product_category')->updateOrInsert(['product' => $id, 'category' => $categories[$alias]],
                productCategoryFields($position));
        }
        if (isset($item['weight'])) {
            productAttribute($id, 'weight', (string) $item['weight']);
        }

        // Photos: one per towel colour, else a front and a second view; the first is the cover.
        $files = [];
        $colours = $item['colours'];
        $views = isset($item['variants']) ? $colours : [$colours[0], $colours[1]];
        foreach ($views as $n => $colour) {
            $file = strtolower($sku) . '-' . ($n + 1) . '.jpg';
            $path = "/var/www/html/assets/sgallery/product/$id/$file";
            if (!is_file($path)) {
                $label = $item['title'] . (isset($item['variants']) ? ' - ' . ['Sage', 'Sand', 'Chalk white'][$n] : '');
                drawProduct($path, $item['shape'], isset($item['variants']) ? '#e9dfd1' : $colours[1 - $n], isset($item['variants']) ? $colour : $colour, $label);
            }
            $files[] = $file;
        }
        galleryRows($id, $files, $item['title']);
        $product->cover = "assets/sgallery/product/$id/{$files[0]}";
        $product->save();
        seoMeta($id, $item);

        $fulfilment = fulfilment($product);
        $products[$sku] = ['id' => $id, 'shipping' => $fulfilment['shipping'], 'inventory' => $fulfilment['inventory'],
            'url' => (string) $product->link];
    }

    foreach (DELIVERIES as $name => $d) {
        $method = \Seiger\sCommerce\Models\sDeliveryMethod::query()->where('name', $name)->first() ?? new \Seiger\sCommerce\Models\sDeliveryMethod();
        $method->name = $name;
        $method->class = $d['class'];
        $method->active = true;
        $method->position = array_search($name, array_keys(DELIVERIES), true);
        $method->title = json_encode(['base' => $d['title'], 'en' => $d['title']], JSON_UNESCAPED_UNICODE);
        $method->description = json_encode(['base' => $d['description'], 'en' => $d['description']], JSON_UNESCAPED_UNICODE);
        $method->cost = (float) $d['cost'];
        $method->currency = 'EUR';
        $method->settings = json_encode($name === 'pickup'
            ? ['info' => $d['description'], 'locations' => [['address' => 'Hearth & Co., Obchodna 1, Bratislava']]]
            : ['info' => $d['description'], 'cities' => []], JSON_UNESCAPED_UNICODE);
        $method->save();
    }

    $jana = webUser(CUSTOMERS['jana'], secretFile('JANA_PASSWORD_FILE'));
    [$role, $manager] = shopManager();
    $administrator = adminRefunds();
    state(['evo' => ['products' => $products, 'customers' => ['jana' => $jana, 'peter' => 0], 'manager' => ['id' => $manager, 'role' => $role]]]);
    foreach ($products as $sku => $p) {
        say(sprintf('sCommerce: %-12s #%-2d %-26s %6s EUR  %s', $sku, $p['id'], CATALOGUE[$sku]['title'], CATALOGUE[$sku]['price'], $p['url']));
    }
    say('sCommerce: towel colours HOME-TOWEL-SAGE/SAND/WHITE (cart options 1-3); photos in sGallery; meta in sSeo');
    say('sCommerce: delivery methods courier (' . DELIVERIES['courier']['cost'] . ' EUR) and pickup (free)');
    say('EVO: customer ' . CUSTOMERS['jana']['email'] . " (#$jana, trusted test customer); guest " . CUSTOMERS['peter']['email']);
    say('EVO: manager user ' . MANAGER['username'] . " (#$manager), role " . MANAGER['role'] . " (#$role) with " . implode(', ', MANAGER_EXTRA_PERMISSIONS)
        . '; without ' . implode(', ', MONEY_PERMISSIONS));
    say("EVO: role Administrator (#$administrator) may refund on the order screen: " . implode(', ', REFUND_PERMISSIONS));
}

/** Pivot fields of s_product_category, whose columns differ between sCommerce versions. */
function productCategoryFields(int $position): array
{
    $fields = [];
    $schema = db()->getSchemaBuilder();
    if ($schema->hasColumn('s_product_category', 'position')) {
        $fields['position'] = $position;
    }
    if ($schema->hasColumn('s_product_category', 'scope')) {
        $fields['scope'] = $position === 0 ? 'primary' : 'secondary';
    }
    return $fields;
}

function galleryRows(int $productId, array $files, string $title): void
{
    if (!db()->getSchemaBuilder()->hasTable('s_galleries')) {
        return;
    }
    foreach ($files as $position => $file) {
        $row = ['parent' => $productId, 'item_type' => 'product', 'file' => $file];
        $id = db()->table('s_galleries')->where($row)->value('id');
        if ($id === null) {
            $id = db()->table('s_galleries')->insertGetId($row + ['block' => '1', 'position' => $position, 'type' => 'image',
                'created_at' => now(), 'updated_at' => now()]);
        }
        if (db()->getSchemaBuilder()->hasTable('s_gallery_fields')) {
            db()->table('s_gallery_fields')->updateOrInsert(['key' => $id, 'lang' => 'base'],
                ['alt' => $title, 'title' => $title, 'created_at' => now(), 'updated_at' => now()]);
        }
    }
}

function seoMeta(int $productId, array $item): void
{
    if (!class_exists(\Seiger\sSeo\Facades\sSeo::class)) {
        return;
    }
    \Seiger\sSeo\Facades\sSeo::updateSeoFields(['resource_id' => $productId, 'resource_type' => 'product', 'lang' => 'base',
        'meta_title' => $item['title'] . ' · Hearth & Co.', 'meta_description' => $item['intro'], 'robots' => 'index,follow']);
}

/** A registered storefront customer: an EVO web user (role 0) who can sign in (verified). */
function webUser(array $c, string $password, ?string $username = null): int
{
    $username ??= $c['email'];
    $id = db()->table('users')->where('username', $username)->value('id');
    $hash = evo()->getPasswordHash()->HashPassword($password);
    if ($id === null) {
        $id = db()->table('users')->insertGetId(['username' => $username, 'password' => $hash, 'cachepwd' => '',
            'refresh_token' => '', 'access_token' => '', 'valid_to' => null, 'verified_key' => '']);
        db()->table('user_attributes')->insert(['internalKey' => $id, 'fullname' => "{$c['first_name']} {$c['last_name']}",
            'first_name' => $c['first_name'], 'last_name' => $c['last_name'], 'email' => $c['email'], 'phone' => $c['phone'],
            'mobilephone' => '', 'city' => $c['city'], 'street' => $c['street'], 'zip' => $c['zip'], 'country' => 'SK', 'state' => '',
            'fax' => '', 'photo' => '', 'sessionid' => '', 'role' => 0, 'verified' => 1, 'createdon' => time(), 'editedon' => time()]);
    } else {
        db()->table('users')->where('id', $id)->update(['password' => $hash]);
    }
    return (int) $id;
}

/** The "Shop manager" role (the Publisher role's permissions plus the shop's) and its user. */
function shopManager(): array
{
    $role = db()->table('user_roles')->where('name', MANAGER['role'])->value('id');
    if ($role === null) {
        $role = db()->table('user_roles')->insertGetId(['name' => MANAGER['role'],
            'description' => 'Orders, catalogue and aFina payments (view and manage; no refunds or captures)']);
    }
    $publisher = (int) (db()->table('user_roles')->where('name', 'Publisher')->value('id') ?? 3);
    $permissions = array_unique(array_merge(
        db()->table('role_permissions')->where('role_id', $publisher)->pluck('permission')->all(), MANAGER_EXTRA_PERMISSIONS));
    $permissions = array_values(array_diff($permissions, MONEY_PERMISSIONS));
    foreach ($permissions as $permission) {
        db()->table('role_permissions')->updateOrInsert(['role_id' => $role, 'permission' => $permission], ['updated_at' => now()]);
    }
    db()->table('role_permissions')->where('role_id', $role)->whereIn('permission', MONEY_PERMISSIONS)->delete();

    $user = webUser(['email' => MANAGER['email'], 'first_name' => 'Mira', 'last_name' => 'Manager', 'phone' => '', 'city' => '',
        'street' => '', 'zip' => ''], secretFile('MANAGER_PASSWORD_FILE'), MANAGER['username']);
    db()->table('user_attributes')->where('internalKey', $user)->update(['role' => $role, 'fullname' => MANAGER['name']]);
    return [(int) $role, $user];
}

/** aFina never gives `afina_refund` to a role by itself (a money action is an explicit grant); the stand grants it to the Administrator. */
function adminRefunds(): int
{
    $role = (int) (db()->table('user_roles')->where('name', 'Administrator')->value('id') ?? 1);
    foreach (REFUND_PERMISSIONS as $permission) {
        db()->table('role_permissions')->updateOrInsert(['role_id' => $role, 'permission' => $permission], ['updated_at' => now()]);
    }
    return $role;
}

/** The refund permissions per role, for verify: the Administrator holds both, the Shop manager none. */
function stepPermissions(): void
{
    $roles = ['admin' => (int) (db()->table('user_roles')->where('name', 'Administrator')->value('id') ?? 1),
        'manager' => (int) db()->table('user_roles')->where('name', MANAGER['role'])->value('id')];
    echo json_encode(array_map(static fn (int $role) => db()->table('role_permissions')->where('role_id', $role)
        ->whereIn('permission', MONEY_PERMISSIONS)->orderBy('permission')->pluck('permission')->all(), $roles)) . PHP_EOL;
}

/** @return array{shipping: bool, inventory: bool} what sCommerce decides for a line of this product */
function fulfilment(\Seiger\sCommerce\Models\sProduct $product): array
{
    if (method_exists($product, 'fulfilment')) {
        return $product->fulfilment();
    }
    $physical = !in_array((int) $product->mode, [\Seiger\sCommerce\Models\sProduct::MODE_VIRTUAL, 7], true);
    return ['shipping' => $physical, 'inventory' => $physical];
}

/** Stores a value of a global numeric attribute (sCommerce keeps weight and size as attributes). */
function productAttribute(int $productId, string $alias, string $value): void
{
    $attribute = db()->table('s_attributes')->where('alias', $alias)->value('id');
    if ($attribute === null || !db()->getSchemaBuilder()->hasTable('s_product_attribute_values')) {
        return;
    }
    db()->table('s_product_attribute_values')->updateOrInsert(['product' => $productId, 'attribute' => $attribute],
        ['valueid' => 0, 'value' => $value]);
}

/** Stripe (test and live), Dolibarr, the Dolibarr mappings, and the sCommerce payment methods. */
function stepConnections(): void
{
    $stripe = connection('stripe', STRIPE_ACCOUNT);
    if (connections()->credentials($stripe->id()) === []) {
        connections()->replaceCredentials($stripe->id(), $stripe->credentialsRevision(), [
            'secret_key' => secretFile('STRIPE_SECRET_KEY_FILE'), 'webhook_secret' => secretFile('STRIPE_WEBHOOK_SECRET_FILE')]);
    }
    // aFina adds sCommerce methods only from a live connection. Its key is fake and api.stripe.com
    // resolves to nowhere on the stand: live (guest) payments are refused, test orders use the test one.
    $live = connection('stripe', STRIPE_ACCOUNT, 'live');
    if (connections()->credentials($live->id()) === []) {
        connections()->replaceCredentials($live->id(), $live->credentialsRevision(), [
            'secret_key' => 'sk_live_' . str_repeat('0', 8) . 'fake_demo_key_never_valid', 'webhook_secret' => 'whsec_fake_live_demo']);
    }
    $dolibarr = connection('dolibarr', DOLIBARR_ACCOUNT);
    $key = state()['dolibarr']['api_key'];
    if ((connections()->credentials($dolibarr->id())['api_key'] ?? null) !== $key) {
        connections()->replaceCredentials($dolibarr->id(), $dolibarr->credentialsRevision(), ['api_key' => $key]);
    }
    state(['connections' => ['stripe' => ['id' => $stripe->id(), 'public_id' => $stripe->publicId()],
        'stripe_live' => ['id' => $live->id(), 'public_id' => $live->publicId()],
        'dolibarr' => ['id' => $dolibarr->id(), 'public_id' => $dolibarr->publicId()]]]);

    $codes = state()['dolibarr']['codes'];
    foreach (['card', 'sepa_debit', 'giftcard'] as $method) {
        putMapping('payment_method', $method, $codes[$method]);
    }
    foreach (array_keys(DELIVERIES) as $name) {
        putMapping('shipping_method', $name, $codes[$name]);
    }
    putMapping('tax_rate', 'SK', VAT_RATE);
    putMapping('tax_rate', '*', VAT_RATE);
    putMapping('warehouse', 'default', state()['dolibarr']['warehouse_id']);
    putMapping('voucher_product', '*', state()['dolibarr']['products']['GIFT-ADVANCE']);

    say("aFina: Stripe test connection {$stripe->id()} (webhook /afina/finance/webhooks/{$stripe->publicId()}),"
        . " live connection {$live->id()} (fake key: live payments are refused on the stand)");
    say("aFina: Dolibarr connection {$dolibarr->id()} (test); mappings payment_method card -> CB, sepa_debit -> PRE, giftcard -> GIFT,"
        . ' shipping_method courier -> TRANS, pickup -> CATCH, tax_rate SK/* -> ' . VAT_RATE . ' %, warehouse default,'
        . ' voucher_product * -> GIFT-ADVANCE; HOME-VASE (Dolibarr VASE-STONE) left unmapped');
}

/** The payment methods, in checkout order: card, SEPA (both from the live Stripe connection), gift card. */
function paymentMethods(): void
{
    $live = state()['connections']['stripe_live']['id'];
    foreach ([['card', 'Card', 1], ['sepa_debit', 'SEPA Direct Debit', 2]] as [$method, $title, $position]) {
        say('  ' . trim(artisan("afina:scommerce-payment-method $live $method --position=$position --title=" . escapeshellarg($title))));
    }
    say('  ' . trim(artisan('avoucher:giftcards:payment-method')));
}

function stepPromo(): void
{
    // The console kernel is not booted in a step: commands run through artisan.
    if (!str_contains(artisan('avoucher:promo:stats'), PROMO_CODE)) {
        say('aVoucher: ' . trim(artisan('avoucher:promo:create ' . escapeshellarg('Welcome 10 %') . ' --code=' . PROMO_CODE
            . ' --percent=10 --max-uses-per-customer=5')));
    }
    say('aVoucher: promo code ' . PROMO_CODE . ' (10 % off goods); gift cards GIFT-25 and GIFT-50 issue codes on payment');
}

/** eMCP tokens: the admin (every tool) and the shop manager (aFina view and manage). Plain text only in the state file. */
function stepTokens(): void
{
    $state = state();
    $out = [];
    foreach (['admin' => 1, 'manager' => $state['evo']['manager']['id']] as $who => $userId) {
        $existing = $state['mcp'][$who] ?? null;
        $valid = $existing !== null && db()->table('emcp_tokens')->where('id', $existing['id'])->whereNull('revoked_at')->exists();
        if (!$valid) {
            $user = \EvolutionCMS\Models\User::query()->findOrFail($userId);
            $scopes = $who === 'admin' ? ['mcp:read', 'mcp:call', 'mcp:write'] : ['mcp:read', 'mcp:call'];
            $issued = app(\EvolutionCMS\eMCP\Services\TokenService::class)->issue($user, "evo-shop-demo $who", $scopes, null);
            $existing = ['id' => $issued['token']->id ?? $issued['id'] ?? null, 'token' => $issued['plaintext'], 'scopes' => $scopes, 'user' => $userId];
        }
        $out[$who] = $existing;
    }
    state(['mcp' => $out]);
    say('eMCP: tokens for admin (' . implode(' ', $out['admin']['scopes']) . ') and shop manager (' . implode(' ', $out['manager']['scopes'])
        . '); endpoint ' . publicUrl() . '/mcp/content; bin/demo.sh credentials prints them');
}

/** aMount (S3 backup of the product photos), aDataForSeo (offline demo project), aEvoAST (index of the templates). */
function stepExtras(): void
{
    $admin = 1;
    $mounts = new \Elcreator\aMount\Services\Mounts(\Elcreator\aMount\Services\Actor::for($admin));
    $mount = \Elcreator\aMount\Models\Mount::query()->where('name', 'S3 backup (S3Mock)')->first();
    if ($mount === null) {
        $mount = $mounts->create(['name' => 'S3 backup (S3Mock)', 'driver' => 's3', 'scope' => 'site', 'config' => [
            'bucket' => 'evo-shop', 'region' => 'eu-central-1', 'endpoint' => 'http://s3:9090', 'use_path_style_endpoint' => true,
            'path_style' => true, 'key' => 'demo', 'secret' => 'demo-s3mock-accepts-any-secret', 'root' => 'backup'], 'options' => []]);
    }
    $rule = \Elcreator\aMount\Models\Rule::query()->where('mount_id', $mount->id)->first();
    if ($rule === null) {
        $rule = (new \Elcreator\aMount\Services\Rules(\Elcreator\aMount\Services\Actor::for($admin)))->create([
            'mount' => $mount->uuid, 'local_path' => 'assets/sgallery', 'remote_path' => 'sgallery', 'mode' => 'copy',
            'min_age' => 0, 'interval_minutes' => 0, 'name' => 'Product photos to S3']);
    }
    $run = (new \Elcreator\aMount\Services\Runs())->start($rule, $admin, 'manual');
    say("aMount: mount \"{$mount->name}\" (S3Mock bucket evo-shop), rule assets/sgallery -> s3 copy, run {$run->id} started");

    $out = artisan('adfs:demo --run --domain=' . escapeshellarg(parse_url(publicUrl(), PHP_URL_HOST) . ':' . parse_url(publicUrl(), PHP_URL_PORT)));
    say('aDataForSeo: demo project (offline demo data, nothing leaves the stand) - ' . preg_replace('/\s+/', ' ', mb_strimwidth(trim($out), 0, 300)));

    // No Ollama on the stand: symbol maps and a keyword index, no embeddings.
    $out = artisan('ast:parse --path=/var/www/html/core/vendor/evo-shop-demo/stand --layer=local --name=evo-shop-demo/stand --no-embeddings');
    say('aEvoAST: index of the stand package (keyword only) - ' . preg_replace('/\s+/', ' ', mb_strimwidth(trim($out), 0, 200)));
    // ast:search reads only the merged index (AST_OUTPUT_PATH in compose.yaml: on the shared storage volume).
    $out = artisan('ast:merge');
    $merged = is_file('/var/www/html/core/' . (getenv('AST_OUTPUT_PATH') ?: '.ast') . '/merged.embeddings.bin');
    say('aEvoAST: merged index ' . ($merged ? 'written' : 'MISSING') . ' - ' . preg_replace('/\s+/', ' ', mb_strimwidth(trim($out), 0, 200)));
    $merged || fail('ast:merge wrote no index, so ast:search would fail');
}

/** Everything about one order, as JSON for the orchestrator. ORDER is the number (HOME-1001), an id or an identifier. */
function stepInspect(string $ref): void
{
    $order = findOrder($ref);
    if ($order === null) {
        echo json_encode(null) . PHP_EOL;
        return;
    }
    $db = db();
    $summary = (new \Seiger\sCommerce\Payment\PaymentFlow())->summary($order);
    // sCommerce still shows the total as due on a cancelled order whose payments were all returned; nothing is owed.
    $cancelled = (int) $order->status === \Seiger\sCommerce\Models\sOrder::ORDER_STATUS_CANCELED
        && (int) $order->payment_status === \Seiger\sCommerce\Models\sOrder::PAYMENT_STATUS_REFUNDED;
    $out = [
        'id' => (int) $order->id,
        'number' => \Seiger\sCommerce\Services\OrderReferenceFormatter::referenceWithPrefix($order->reference) ?? (string) $order->id,
        'identifier' => (string) $order->identifier,
        'environment' => (string) ($order->meta['integration']['environment'] ?? 'live'),
        'email' => (string) ($order->user_info['email'] ?? ''),
        'user_id' => (int) $order->user_id,
        'total' => money($order->cost),
        'delivery' => (string) ($order->delivery_info['method'] ?? '') ?: 'none',
        'payment_method' => (string) ($order->payment_info['method'] ?? ''),
        'payment_message' => (string) ($order->payment_info['message'] ?? ''),
        'payment_code' => (string) ($order->payment_info['error_code'] ?? ''),
        'promo' => $order->meta['avoucher']['promo']['total'] ?? null,
        'lines' => array_map(static fn($l) => ['sku' => $l['sku'] ?? '', 'quantity' => (int) ($l['quantity'] ?? 1), 'sum' => money($l['sumAsFloat'] ?? 0)],
            (array) $order->products),
        'status' => (int) $order->status,
        'payment_status' => (int) $order->payment_status,
        'cancelled_refunded' => $cancelled,
        'captured' => money($summary->capturedMinor / 100),
        'refunded' => money($summary->refundedMinor / 100),
        'outstanding' => money($cancelled ? 0 : $summary->outstandingMinor() / 100),
        'ledger' => $db->table('s_order_payments')->where('order_id', $order->id)->orderBy('id')->get()
            ->map(static fn($p) => "{$p->provider} {$p->status} " . money($p->amount))->all(),
        'ledger_refunds' => $db->table('s_order_payments')->where('order_id', $order->id)->where('kind', 'refund')->orderBy('id')->get()
            ->map(static fn($p) => ['provider' => $p->provider, 'status' => $p->status, 'amount' => money($p->amount), 'reference' => $p->provider_ref])->all(),
    ];
    $payments = $db->table('afina_payments')->where('commerce_source', 'scommerce')->where('order_local_id', (string) $order->id)->orderBy('id')->get();
    $out['afina'] = $payments->map(static fn($p) => ['uuid' => $p->uuid, 'status' => $p->status, 'stage' => $p->status === 'pending' ? ($p->pending_stage ?? null) : null,
        'method' => $p->method_code ?? '',
        'remote' => $p->remote_payment_id, 'amount' => money(($p->amount_minor ?? 0) / 100), 'environment' => $p->environment])->all();
    // aFina's refunds of these payments (the order screen's Refund button), with the provider's refund id.
    $out['refunds'] = $db->getSchemaBuilder()->hasTable('afina_refunds')
        ? $db->table('afina_refunds as r')->join('afina_payments as p', 'p.id', '=', 'r.payment_id')
            ->whereIn('p.uuid', $payments->pluck('uuid')->all() ?: [''])->orderBy('r.id')
            ->get(['r.uuid', 'r.status', 'r.amount_minor', 'r.provider_refund_id', 'p.remote_payment_id'])
            ->map(static fn ($r) => ['uuid' => $r->uuid, 'status' => $r->status, 'amount' => money($r->amount_minor / 100),
                'provider_refund_id' => $r->provider_refund_id, 'session' => $r->remote_payment_id])->all()
        : [];
    $captured = $db->table('afina_events')->where('event_type', 'PaymentCaptured')
        ->whereIn('source_entity_id', $payments->pluck('uuid')->all() ?: [''])->pluck('event_id')->all();
    $out['captured_events'] = $captured;
    $out['deliveries'] = $db->table('afina_deliveries')->whereIn('event_id', $captured ?: [''])
        ->get(['consumer_id', 'status', 'attempts', 'next_at', 'last_error'])->map(static fn($r) => (array) $r)->all();
    // Consumers aFina paused because their service is down (aFina K26), with the next probe.
    $out['paused'] = $db->getSchemaBuilder()->hasTable('afina_consumer_pauses')
        ? $db->table('afina_consumer_pauses')->whereIn('consumer_id', array_column($out['deliveries'], 'consumer_id') ?: [''])->whereNotNull('paused_at')
            ->get(['consumer_id', 'reason', 'paused_at', 'probe_at'])->map(static fn($r) => (array) $r)->all()
        : [];
    // aDolibarr's answers to the order's OrderUpdated events that tried to cancel its Dolibarr order (D11).
    $updates = $db->table('afina_events')->where('event_type', 'OrderUpdated')->where('source_entity_type', 'order')
        ->where('source_entity_id', (string) $order->id)->pluck('event_id')->all();
    $out['cancellation'] = $db->table('afina_deliveries')->whereIn('event_id', $updates ?: [''])->where('consumer_id', 'like', 'adolibarr/%')
        ->orderBy('created_at')->get(['consumer_id', 'status', 'attempts', 'last_error', 'remote_receipt', 'updated_at'])
        ->map(static fn($r) => ['consumer_id' => $r->consumer_id, 'status' => $r->status, 'attempts' => (int) $r->attempts, 'last_error' => $r->last_error,
            'outcome' => json_decode((string) $r->remote_receipt, true)['cancel']['outcome'] ?? null, 'at' => (string) $r->updated_at])
        // Open deliveries count only on a cancelled order: on any other they end as skips.
        ->filter(static fn($r) => $r['outcome'] !== null
            || ($r['status'] !== 'succeeded' && (int) $order->status === \Seiger\sCommerce\Models\sOrder::ORDER_STATUS_CANCELED))
        ->values()->all();
    $out['dolibarr_order_id'] = $db->table('afina_external_refs')->where('provider', 'dolibarr')->where('entity_type', 'sales_order')
        ->where('local_id', (string) $order->id)->where('environment', $out['environment'])->value('external_id');
    $out['giftcards'] = $db->getSchemaBuilder()->hasTable('avoucher_gift_cards')
        ? $db->table('avoucher_gift_cards')->where('order_source', 'scommerce')->where('order_local_id', (string) $order->id)->count() : 0;
    echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
}

function findOrder(string $ref): ?\Seiger\sCommerce\Models\sOrder
{
    $q = \Seiger\sCommerce\Models\sOrder::query()->whereNull('deleted_at');
    if (preg_match('~^[A-Z]+-(\d+)$~i', $ref, $m)) {
        return (clone $q)->where('reference', $m[1])->first();
    }
    return ctype_digit($ref) ? (clone $q)->find((int) $ref) : (clone $q)->where('identifier', $ref)->first();
}

function stepMap(string $sku, string $ref): void
{
    app(\Elcreator\aFina\Events\SubscriptionRegistry::class); // registers aDolibarr's mapping listener in this process
    $id = state()['dolibarr']['products'][$ref] ?? null;
    if ($id === null) {
        fail("no Dolibarr product with ref $ref in the demo");
    }
    putMapping('product_sku', $sku, (int) $id);
    say("aFina: mapping product_sku $sku -> Dolibarr product $ref (#$id) saved for the Dolibarr test connection");
}

function stepUnmap(string $sku): void
{
    // No repository API removes a mapping; this demo reset deletes the row so the scenario can run again.
    $n = db()->table('afina_mappings')->where('domain', 'product_sku')->where('source_key', $sku)
        ->where('connection_id', state()['connections']['dolibarr']['id'])->delete();
    say($n ? "aFina: mapping product_sku $sku deleted" : "aFina: no product_sku mapping for $sku");
}

/** Without sCommerce: no adapter class of aFina may be loaded, not even by resolving consumers. */
function stepClasses(): void
{
    app(\Elcreator\aFina\Events\SubscriptionRegistry::class);
    $loaded = array_values(array_filter(get_declared_classes(), static fn($c) => str_starts_with($c, 'Elcreator\\aFina\\SCommerce\\')));
    $tables = db()->getSchemaBuilder()->hasTable('afina_events') && db()->getSchemaBuilder()->hasTable('afina_payments');
    $permissions = db()->table('permissions')->where('key', 'like', 'afina_%')->count();
    say('sCommerce installed: ' . (class_exists('Seiger\\sCommerce\\Models\\sOrder') ? 'yes' : 'no')
        . "; aFina tables: " . ($tables ? 'yes' : 'no') . "; aFina permissions: $permissions"
        . '; aFina SCommerce classes loaded: ' . ($loaded ? implode(', ', $loaded) : 'none'));
    if (!$tables || ($loaded !== [] && !class_exists('Seiger\\sCommerce\\Models\\sOrder', false))) {
        fail('aFina did not boot cleanly without sCommerce');
    }
}

/** No shop: aFina pays an order id of a shop that is not installed (PaymentInitiator, like the main-branch seed). */
function stepNoscPay(): void
{
    $state = state();
    if (!empty($state['nosc']['payment_id'])) {
        say("aFina: payment {$state['nosc']['payment_id']} exists");
        return;
    }
    $stripe = connections()->get($state['connections']['stripe']['id']);
    $initiated = app(\Elcreator\aFina\Finance\Payments\PaymentInitiator::class)->initiate(new \Elcreator\aFina\Finance\Payments\PaymentInitiation(
        new \Elcreator\aFina\Finance\Data\ExecutionContext('test', $stripe->id(), $stripe->accountKey(), strtolower((string) \Illuminate\Support\Str::uuid())),
        new \Elcreator\aFina\Events\Money(1290, 'EUR'), 'scommerce', 'order', '9001', 'checkout:9001:1', 'final', 'card',
        ['success_url' => publicUrl() . '/?paid=9001', 'cancel_url' => publicUrl() . '/?cancelled=9001']));
    $session = $initiated->result?->remotePaymentId
        ?? db()->table('afina_payments')->where('uuid', $initiated->paymentId)->value('remote_payment_id');
    $session || fail("payment {$initiated->paymentId} has no Checkout Session (status {$initiated->status})");
    state(['nosc' => ['payment_id' => $initiated->paymentId, 'session' => $session]]);
    say("no shop: paying 12.90 EUR for order 9001 (commerce source scommerce, not installed): payment {$initiated->paymentId}, session $session");
}

function stepNoscInspect(): void
{
    $id = state()['nosc']['payment_id'] ?? '';
    $db = db();
    $payment = $db->table('afina_payments')->where('uuid', $id)->first();
    $captured = $db->table('afina_events')->where('event_type', 'PaymentCaptured')->where('source_entity_id', $id)->pluck('event_id')->all();
    echo json_encode(['status' => $payment->status ?? null, 'captured_events' => $captured,
        'deliveries' => $db->table('afina_deliveries')->whereIn('event_id', $captured ?: [''])->where('consumer_id', 'like', 'adolibarr/%')
            ->get(['consumer_id', 'status', 'attempts', 'last_error'])->map(static fn($r) => (array) $r)->all()]) . PHP_EOL;
}

// --------------------------------------------------------------------------- orchestration

function inspect(string $ref): ?array
{
    return stepJson('inspect', $ref);
}

/** Runs deliveries until the order's payment captures have settled in the ledger and in Dolibarr. */
function settle(string $ref, int $seconds = 120): ?array
{
    return waitFor(static function () use ($ref) {
        deliverNow();
        $i = inspect($ref);
        if ($i === null || $i['deliveries'] === []) {
            return null;
        }
        // A paused consumer (its service is down) waits for its next probe: settled for now.
        $paused = array_column($i['paused'] ?? [], 'consumer_id');
        foreach ($i['deliveries'] as $row) {
            if (str_starts_with($row['consumer_id'], 'adolibarr/') && $row['status'] === 'succeeded' && $i['dolibarr_order_id'] === null) {
                return null; // the reference is written in the same run; read again
            }
            if (in_array($row['status'], ['queued', 'running'], true)
                || ($row['status'] === 'retry' && (int) $row['attempts'] === 0 && !in_array($row['consumer_id'], $paused, true))) {
                return null;
            }
            // aDolibarr ran before the sCommerce ledger consumer recorded the capture: it retries in seconds.
            if ($row['status'] === 'retry' && str_contains((string) $row['last_error'], 'AWAITING_PAYMENT_RECORD')) {
                return null;
            }
        }
        return $i;
    }, $seconds);
}

function report(array $i): bool
{
    $lines = implode(', ', array_map(static fn($l) => "{$l['sku']} x{$l['quantity']}", $i['lines']));
    say("== Order {$i['number']} (#{$i['id']}, {$i['environment']}): {$i['total']} EUR, {$i['delivery']}, {$i['email']}, $lines");
    if ($i['promo'] !== null) {
        say('  promo      ' . PROMO_CODE . ' applied (meta.avoucher.promo)');
    }
    if ($i['payment_message'] !== '' && (float) $i['captured'] < (float) $i['total']) {
        say("  checkout   payment method {$i['payment_method']}: {$i['payment_message']}" . ($i['payment_code'] !== '' ? " ({$i['payment_code']})" : ''));
    }
    foreach ($i['afina'] as $p) {
        say("  aFina      payment {$p['uuid']} {$p['method']} {$p['status']}" . ($p['stage'] ? " ({$p['stage']})" : '') . " {$p['amount']} EUR");
    }
    foreach ($i['refunds'] ?? [] as $r) {
        say("  refund     {$r['amount']} EUR {$r['status']} (aFina), Stripe refund " . ($r['provider_refund_id'] ?? '-')
            . ($r['status'] === 'pending' ? '; the bank confirms it on ' . checkoutMockPublic() . "/pay/{$r['session']}" : ''));
    }
    say('  ledger     ' . ($i['ledger'] ? implode('; ', $i['ledger']) : 'no payments') . "; captured {$i['captured']}"
        . ((float) ($i['refunded'] ?? 0) > 0 ? ", refunded {$i['refunded']}" : '') . ", outstanding {$i['outstanding']} EUR");
    if ($i['giftcards'] > 0) {
        say("  aVoucher   {$i['giftcards']} gift card(s) issued");
    }
    foreach ($i['deliveries'] as $d) {
        $error = $d['last_error'] ? ' - ' . preg_replace('/\s+/', ' ', substr((string) $d['last_error'], 0, 220)) : '';
        $next = $d['status'] === 'retry' && $d['next_at'] ? " (next attempt {$d['next_at']} UTC)" : '';
        say(sprintf('  delivery   %-32s %s after %d attempt(s)%s%s', $d['consumer_id'], $d['status'], $d['attempts'], $next, $error));
    }
    foreach ($i['paused'] ?? [] as $p) {
        say("  paused     {$p['consumer_id']} since {$p['paused_at']} UTC ({$p['reason']}), next probe {$p['probe_at']} UTC");
    }
    if (!empty($i['cancelled_refunded'])) {
        say('  shop       order cancelled and fully refunded (sCommerce status 9, payment status 6): nothing due');
    }
    foreach ($i['cancellation'] ?? [] as $d) {
        $error = $d['last_error'] ? ' - ' . preg_replace('/\s+/', ' ', substr((string) $d['last_error'], 0, 220)) : '';
        say(sprintf('  cancel     %-32s %s after %d attempt(s)%s%s', $d['consumer_id'], $d['status'], $d['attempts'],
            $d['outcome'] ? " ({$d['outcome']})" : '', $error));
    }
    if ($i['dolibarr_order_id'] === null) {
        say('  Dolibarr   no sales order');
        return false;
    }
    $doli = dolibarr('GET', 'orders/' . $i['dolibarr_order_id'])['json'] ?? [];
    $status = [0 => 'draft', 1 => 'validated', 2 => 'shipment in process', 3 => 'delivered', -1 => 'canceled'][(int) ($doli['statut'] ?? 0)] ?? '?';
    say("  Dolibarr   sales order {$doli['ref']} (#{$i['dolibarr_order_id']}), $status, total " . money($doli['total_ttc'] ?? 0)
        . " EUR incl. VAT, ref_client {$doli['ref_client']}, ref_ext {$doli['ref_ext']}");
    foreach ((array) ($doli['lines'] ?? []) as $line) {
        say(sprintf('    %-17s %-34s x%s  %8s EUR  VAT %s %%', $line['product_ref'] ?? '-', mb_strimwidth((string) ($line['product_label'] ?? $line['desc'] ?? ''), 0, 34),
            rtrim(rtrim((string) $line['qty'], '0'), '.'), money($line['total_ttc'] ?? 0), rtrim(rtrim((string) ($line['tva_tx'] ?? ''), '0'), '.')));
    }
    say('  Dolibarr   ' . rtrim((string) getenv('DOLIBARR_PUBLIC_URL'), '/') . "/commande/card.php?id={$i['dolibarr_order_id']}");
    return true;
}

/** Jana's browser, signed in (one per run, so her session keeps the gift card holds and the last order). */
function jana(): Shopper
{
    static $jana = null;
    if ($jana === null) {
        $jana = new Shopper('jana');
        $jana->login(CUSTOMERS['jana']['email'], secretFile('JANA_PASSWORD_FILE'));
    }
    return $jana;
}

/** Gift card codes in Mailpit for an address, newest first. */
function mailedCodes(string $email): array
{
    $mailpit = rtrim((string) (getenv('MAILPIT_URL') ?: 'http://mailpit:8025'), '/');
    $list = http('GET', $mailpit . '/api/v1/search?' . http_build_query(['query' => "to:$email", 'limit' => 50]))['json']['messages'] ?? [];
    $codes = [];
    foreach ($list as $message) {
        $body = http('GET', $mailpit . '/api/v1/message/' . $message['ID'])['json'] ?? [];
        preg_match_all('~\bTEST-[A-Z0-9]{4}(?:-[A-Z0-9]{4})+\b~', ($body['Text'] ?? '') . ' ' . strip_tags($body['HTML'] ?? ''), $m);
        foreach ($m[0] as $code) {
            $codes[$code] = $message['Subject'] ?? '';
        }
    }
    return $codes;
}

/**
 * Places an order through the storefront like a browser: the checkout opens the payment and sends
 * the customer to Stripe Checkout (the mock), where the seed presses Pay. What a gift card leaves
 * due is paid from the order's pay page (sCommerce pay-order). Returns the order number.
 */
function storefrontOrder(array $spec, bool $wait = true, ?string $key = null): ?string
{
    $guest = $spec['customer'] !== 'jana';
    $shopper = $guest ? new Shopper($spec['customer']) : jana();
    $c = CUSTOMERS[$spec['customer']];
    $shopper->json('/scommerce/remove-from-cart', ['productId' => 'all']);
    foreach ($spec['items'] as [$sku, $qty]) {
        [$product, $option] = productOf($sku);
        $id = state()['evo']['products'][$product]['id'];
        $r = $shopper->json('/scommerce/add-to-cart', ['productId' => $id, 'optionId' => $option, 'quantity' => $qty, 'trigger' => 'buy']);
        ($r['json']['success'] ?? false) || fail("add-to-cart $sku: HTTP {$r['status']} " . substr($r['body'], 0, 300));
    }
    $checkout = $shopper->get('/checkout/');
    $checkout['status'] === 200 || fail("checkout page HTTP {$checkout['status']}");
    if (!empty($spec['promo'])) {
        $r = $shopper->form('/avoucher/promo', ['promo_code' => $spec['promo']]);
        say("  storefront: promo {$spec['promo']} -> HTTP {$r['status']} " . ($r['json']['message'] ?? ''));
        $r['status'] === 200 || fail('the promo code was not accepted');
    }
    if (!empty($spec['giftcard'])) {
        $code = $spec['giftcard'];
        if (str_starts_with($code, 'from:')) {
            $codes = array_keys(mailedCodes($c['email']));
            $code = $codes[0] ?? fail('no gift card code in Mailpit for ' . $c['email']);
        }
        $r = $shopper->form('/avoucher/giftcard', ['giftcard_code' => $code]);
        say('  storefront: gift card ' . preg_replace('~-[A-Z0-9]{4}-[A-Z0-9]{4}-~', '-****-****-', $code) . " -> HTTP {$r['status']} " . ($r['json']['message'] ?? ''));
        $r['status'] === 200 || fail('the gift card was not accepted: ' . substr($r['body'], 0, 300));
    }
    $methods = paymentKeys($checkout['body']);
    $method = $methods[$spec['method']] ?? fail("payment method {$spec['method']} is not offered at checkout; offered: " . implode(', ', array_keys($methods)));
    $data = ['user' => ['first_name' => $c['first_name'], 'last_name' => $c['last_name'], 'email' => $c['email'], 'phone' => $c['phone'],
        'address' => ['street' => $c['street'], 'city' => $c['city'], 'zip' => $c['zip'], 'country' => 'SK']],
        'payment' => ['method' => $method]];
    $shipped = array_filter($spec['items'], static fn($l) => empty(CATALOGUE[productOf($l[0])[0]]['virtual'])) !== [];
    if ($shipped) {
        $data['delivery'] = ['method' => $spec['delivery']];
        if ($spec['delivery'] === 'courier') {
            // As the storefront's checkout script: the courier delivers to the customer's address.
            $data['delivery'] += ['courier' => ['street' => $c['street'], 'city' => $c['city']], 'zip' => $c['zip'], 'country' => 'SK'];
        }
    }
    $r = $shopper->json('/scommerce/set-order-data', $data);
    ($r['json']['success'] ?? false) || fail('set-order-data: HTTP ' . $r['status'] . ' ' . substr($r['body'], 0, 400));
    $r = $shopper->json('/scommerce/process-order', []);
    $placed = $r['json'] ?? [];
    isset($placed['order']) || fail('process-order: HTTP ' . $r['status'] . ' ' . substr($r['body'], 0, 400));
    $i = inspect((string) ($placed['order']['identifier'] ?? '')) ?? fail('the placed order is not in the database');
    say("  storefront: order {$i['number']} placed ({$i['environment']}, {$i['total']} EUR): checkout answered "
        . ($placed['success'] ? 'success' : 'payment refused') . ' - ' . ($placed['message'] ?? '') . (isset($placed['error_code']) ? " ({$placed['error_code']})" : '')
        . (isset($placed['redirectTo']) ? "; redirect {$placed['redirectTo']}" : ''));
    if ($key !== null) {
        state(['orders' => [$key => ['number' => $i['number'], 'identifier' => $i['identifier'], 'id' => $i['id'], 'customer' => $spec['customer'],
            'expect' => $spec['expect'] ?? 'paid']]]);
    }
    state(['refs' => [$i['number'] => ['identifier' => $i['identifier'], 'id' => $i['id'], 'customer' => $spec['customer']]]]);

    if (in_array($spec['expect'] ?? 'paid', ['unpaid', 'open'], true)) {
        return $i['number'];
    }
    if ((float) $i['outstanding'] > 0) {
        $redirect = (string) ($placed['redirectTo'] ?? '');
        if (!$placed['success'] || !str_contains($redirect, '/pay/cs_')) {
            // A gift card covered part of it (redirect to the pay page): pay the rest there.
            $rest = $spec['rest'] ?? $spec['method'];
            $restKey = $methods[$rest] ?? fail("payment method $rest is not offered");
            $r = $shopper->json('/scommerce/pay-order/' . rawurlencode($restKey), ['order' => $i['identifier']]);
            $redirect = (string) ($r['json']['redirectTo'] ?? '');
            say("  storefront: pay page, $rest for the rest -> HTTP {$r['status']}" . ($redirect !== '' ? "; redirect $redirect" : ' ' . substr($r['body'], 0, 300)));
        }
        preg_match('~/pay/(cs_[A-Za-z0-9_]+)~', $redirect, $m) || fail("order {$i['number']}: no Stripe Checkout redirect");
        $back = mockPay($m[1], ($spec['rest'] ?? $spec['method']) === 'sepa_debit' || $spec['method'] === 'sepa_debit');
    }
    if (!$wait) {
        return $i['number'];
    }
    // The ledger row, the gift card and the Dolibarr export are aFina deliveries.
    $i = waitFor(static function () use ($i) {
        deliverNow();
        $now = inspect($i['identifier']);
        return $now !== null && (float) $now['outstanding'] <= 0 ? $now : null;
    }, 90) ?? fail("order {$i['number']} is not paid in the ledger: " . json_encode(inspect($i['identifier'])));
    settle($i['identifier']);
    $virtual = array_filter($spec['items'], static fn($l) => !empty(CATALOGUE[productOf($l[0])[0]]['virtual'])) !== [];
    if ($virtual && !empty($back)) {
        // The browser lands on the thank-you page, which shows the codes of the order this session placed.
        // The cards are issued once the order is fully paid; until then the page says they are being issued.
        $path = parse_url($back, PHP_URL_PATH) . '?' . parse_url($back, PHP_URL_QUERY);
        $codes = waitFor(static function () use ($shopper, $path) {
            deliverNow();
            preg_match_all('~\bTEST-[A-Z0-9]{4}(?:-[A-Z0-9]{4})+\b~', $shopper->get($path)['body'], $m);
            return array_values(array_unique($m[0])) ?: null;
        }, 60) ?? [];
        say('  storefront: thank-you page shows ' . count($codes) . ' gift card code(s)'
            . ($codes ? ': ' . implode(', ', array_map(static fn($c) => preg_replace('~-[A-Z0-9]{4}-[A-Z0-9]{4}-~', '-****-****-', $c), $codes)) : ''));
        $codes !== [] || fail('the thank-you page shows no gift card code: '
            . preg_replace('~\s+~', ' ', mb_strimwidth(strip_tags((string) preg_replace('~^.*<main[^>]*>|</main>.*$~s', '', $shopper->get($path)['body'])), 0, 400)));
    }
    return $i['number'];
}

/** @return array<string, string> method code (card, sepa_debit, giftcard, ...) => sCommerce key, from the checkout form */
function paymentKeys(string $html): array
{
    preg_match_all('~name="payment\[method\]" value="([^"]+)"~', $html, $m);
    $keys = [];
    foreach ($m[1] as $key) {
        $code = match (true) {
            str_contains($key, 'sepa') => 'sepa_debit',
            str_contains($key, 'giftcard') => 'giftcard',
            str_contains($key, 'card') => 'card',
            default => $key,
        };
        $keys[$code] = html_entity_decode($key);
    }
    return $keys;
}

/** The admin's browser in the EVO manager (one per run). */
function admin(): ManagerSession
{
    static $admin = null;
    return $admin ??= new ManagerSession('admin', secretFile('EVO_ADMIN_PASSWORD_FILE'));
}

/**
 * The admin refunds a refund order on its order screen, step by step as SEED_REFUNDS lists, each step
 * once (state). The first form is posted twice, as a double click or a browser retry sends it. A SEPA
 * refund is then confirmed by the bank on the Checkout mock; the card order is cancelled at the end.
 */
function seedRefunds(string $key): void
{
    $order = state()['orders'][$key];
    foreach (SEED_REFUNDS[$key] as $n => [$step, $amount, $reason]) {
        if (!empty(state()['orders'][$key]['refunds'][$step])) {
            continue;
        }
        // A run that stopped after the refund was made (a webhook refused, the seed killed) left no flag:
        // the n-th refund aFina holds is this step's, so finish it instead of refunding again.
        $made = array_values(array_filter(inspect($order['number'])['refunds'], static fn ($r) => $r['status'] !== 'failed'));
        if (isset($made[$n])) {
            say("  manager: refund {$made[$n]['amount']} EUR of {$order['number']} was made by an earlier run ({$made[$n]['status']}); finishing it");
            settleRefunds($order['number']);
            state(['orders' => [$key => ['refunds' => [$step => true]]]]);
            continue;
        }
        $answer = managerRefund($order, $amount, $reason, $n === 0);
        if ($answer['state'] === 'pending') {
            bankConfirmsRefunds($order['number']);
        }
        state(['orders' => [$key => ['refunds' => [$step => true]]]]);
    }
    if ($key === 'refund' && empty(state()['orders'][$key]['cancelled'])) {
        admin()->setStatus((int) $order['id'], 9); // sOrder::ORDER_STATUS_CANCELED
        say("  manager: admin sets {$order['number']} to Canceled");
        waitFor(static function () use ($order) {
            deliverNow();
            return array_filter(inspect($order['number'])['cancellation'], static fn ($c) => $c['outcome'] === 'cancelled') ?: null;
        }, 90) ?? fail("aDolibarr did not cancel the Dolibarr order of {$order['number']}");
        state(['orders' => [$key => ['cancelled' => true]]]);
    }
}

/** One Refund on the order screen as the admin, on the order's card or SEPA row; `rest` refunds what is left. Returns the answer. */
function managerRefund(array $order, string $amount, string $reason, bool $twice): array
{
    $rows = array_values(array_filter(admin()->payments((int) $order['id']), static fn ($r) => $r['refund'] !== null && str_starts_with($r['provider'], 'stripe')));
    $row = $rows[0] ?? fail("the order screen of {$order['number']} offers the admin no Refund on a Stripe row");
    $amount = $amount === 'rest' ? (string) $row['refundable'] : $amount;
    $before = count(inspect($order['number'])['refunds']);
    $first = admin()->refund((int) $order['id'], $row['id'], $row['refund'], $amount, $reason);
    say("  manager: admin refunds $amount EUR of the {$row['provider']} row ({$row['amount']}) -> HTTP {$first['http']} "
        . ($first['state'] ?? '-') . ': ' . ($first['message'] ?? ''));
    ($first['success'] ?? false) || fail('the refund was refused');
    $refunds = inspect($order['number'])['refunds'];
    $refund = end($refunds) ?: fail('aFina recorded no refund');
    sayHooks(refundHooks($refund['session'], (string) $refund['provider_refund_id'], 2));
    if ($twice) {
        $again = admin()->refund((int) $order['id'], $row['id'], $row['refund'], $amount, $reason);
        $count = count(inspect($order['number'])['refunds']) - $before;
        $atMock = count(mockRefunds($refund['session'])) - $before;
        say("  manager: the same form posted again (double click) -> HTTP {$again['http']} " . ($again['state'] ?? '-')
            . "; refunds of this form: $count at aFina, $atMock at the Stripe mock");
        (($again['state'] ?? '') === $first['state'] && $count === 1 && $atMock === 1) || fail('the second post of the same form refunded again');
    }
    return $first;
}

/** The webhooks the Checkout mock posted for one refund, once it has posted at least $count (they go out after its answer). */
function refundHooks(string $session, string $refundId, int $count): array
{
    return waitFor(static function () use ($session, $refundId, $count) {
        $log = mockRefund($session, $refundId)['log'] ?? [];
        return count($log) >= $count ? $log : null;
    }, 20, 1) ?? fail("the Checkout mock posted fewer than $count webhooks for refund $refundId");
}

function sayHooks(array $log): void
{
    foreach ($log as $hook) {
        say("  Stripe mock: signed {$hook['event']} -> aFina webhook HTTP {$hook['status']}");
        $hook['status'] === 200 || fail('the aFina webhook refused the event: ' . ($hook['response'] ?? ''));
    }
}

/** The bank confirms the order's pending SEPA refunds on the Checkout mock; waits until they are in the ledger. */
function bankConfirmsRefunds(string $number): void
{
    foreach (array_filter(inspect($number)['refunds'], static fn ($r) => $r['status'] === 'pending') as $r) {
        $id = (string) $r['provider_refund_id'];
        if ((mockRefund($r['session'], $id)['status'] ?? '') !== 'pending') {
            continue; // the bank confirmed it already; aFina gets refund.updated from a resend
        }
        say("  Stripe mock: refund $id pending; the bank confirms it on " . checkoutMockPublic() . "/pay/{$r['session']}");
        http('POST', checkoutMock() . "/pay/{$r['session']}", ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['action' => 'refund_confirm', 'refund' => $id]));
        $updated = waitFor(static fn () => array_values(array_filter(mockRefund($r['session'], $id)['log'] ?? [], static fn ($h) => $h['event'] === 'refund.updated')) ?: null, 20, 1)
            ?? fail("the Checkout mock sent no refund.updated for refund $id");
        sayHooks($updated);
    }
    waitFor(static function () use ($number) {
        deliverNow();
        $i = inspect($number);
        $made = array_filter($i['refunds'], static fn ($r) => $r['status'] !== 'failed');
        return !array_filter($made, static fn ($r) => $r['status'] !== 'confirmed')
            && count($i['ledger_refunds']) >= count($made) ? $i : null;
    }, 90) ?? fail("the refunds of $number did not reach the sCommerce ledger: " . json_encode(inspect($number)['refunds']));
}

/** Finishes refunds an earlier run made: webhooks the Checkout mock still holds go out again, then as bankConfirmsRefunds. */
function settleRefunds(string $number): void
{
    foreach (inspect($number)['refunds'] as $r) {
        $id = (string) $r['provider_refund_id'];
        if ((mockRefund((string) $r['session'], $id)['undelivered'] ?? 0) > 0) {
            say("  Stripe mock: refund $id has webhooks aFina did not take; Resend refund webhooks");
            http('POST', checkoutMock() . "/pay/{$r['session']}", ['Content-Type: application/x-www-form-urlencoded'],
                http_build_query(['action' => 'refund_resend', 'refund' => $id]));
            (mockRefund((string) $r['session'], $id)['undelivered'] ?? 0) === 0 || fail("aFina still refuses the webhooks of refund $id");
        }
    }
    bankConfirmsRefunds($number);
}

/** One refund as the Checkout mock's session page reports it: the refund, its webhook log and how many wait for a resend. */
function mockRefund(string $session, string $id): ?array
{
    foreach ((array) (http('GET', checkoutMock() . "/sessions/$session")['json']['refunds'] ?? []) as $refund) {
        if ($refund['id'] === $id) {
            return $refund;
        }
    }
    return null;
}

/**
 * The refund orders: aFina, the Checkout mock's Refunds API and the sCommerce ledger list the same
 * refunds, one per form; the money permissions of both roles, in the database and on the order screen.
 */
function verifyRefunds(): bool
{
    $ok = true;
    $line = static function (bool $good, string $what) use (&$ok): void {
        say(($good ? '  ok    ' : '  FAIL  ') . $what);
        $ok = $good && $ok;
    };
    say('== Refunds');
    foreach (SEED_REFUNDS as $key => $steps) {
        $o = state()['orders'][$key] ?? null;
        if ($o === null) {
            $line(false, "no $key order yet: run the seed");
            continue;
        }
        $i = inspect($o['number']);
        $mock = [];
        foreach (array_unique(array_column($i['refunds'], 'session')) as $session) {
            foreach (mockRefunds($session) as $refund) {
                $mock[$refund['id']] = $refund;
            }
        }
        $ledger = array_column($i['ledger_refunds'], null, 'reference');
        foreach ($i['refunds'] as $r) {
            $remote = $mock[$r['provider_refund_id']] ?? null;
            $row = $ledger[$r['provider_refund_id']] ?? null;
            $line($r['status'] === 'confirmed' && ($remote['status'] ?? '') === 'succeeded' && ($remote['amount'] ?? 0) === minor($r['amount'])
                && $row !== null && $row['amount'] === $r['amount'] && $row['status'] === 'refunded',
                "{$o['number']}: refund {$r['amount']} EUR {$r['provider_refund_id']}: aFina {$r['status']}, Refunds API of the Stripe mock "
                . ($remote['status'] ?? 'missing') . ', sCommerce ledger ' . ($row ? "{$row['provider']} {$row['status']} {$row['amount']}" : 'missing'));
        }
        $line(count($i['refunds']) === count($steps) && count($mock) === count($steps),
            "{$o['number']}: " . count($steps) . ' refund form(s), ' . count($i['refunds']) . ' aFina refund(s), ' . count($mock)
            . ' at the Stripe mock (the double-posted form counted once)');
    }
    $roles = stepJson('permissions');
    $line(array_diff(REFUND_PERMISSIONS, $roles['admin'] ?? []) === [] && ($roles['manager'] ?? null) === [],
        'roles: Administrator ' . implode(', ', $roles['admin'] ?? []) . '; Shop manager ' . (implode(', ', $roles['manager'] ?? []) ?: 'no money permission'));
    $card = (int) (state()['orders']['card']['id'] ?? 0);
    $offered = static fn (ManagerSession $user) => count(array_filter($user->payments($card), static fn ($r) => $r['refund'] !== null));
    $manager = new ManagerSession(MANAGER['username'], secretFile('MANAGER_PASSWORD_FILE'));
    $line($offered(admin()) === 1 && $offered($manager) === 0, 'order screen of ' . (state()['orders']['card']['number'] ?? '?')
        . ': Refund offered to admin on ' . $offered(admin()) . ' row, to the Shop manager on ' . $offered($manager));
    return $ok;
}

function nextKey(): string
{
    $n = (int) (state()['next_order'] ?? 1);
    state(['next_order' => $n + 1]);
    return "extra-$n";
}

/** @return array{0: array, 1: bool} the order spec and whether to wait */
function parseOrderOptions(array $args): array
{
    $spec = ['customer' => 'jana', 'delivery' => 'courier', 'method' => 'card', 'items' => [['HOME-MUG', 1]]];
    $wait = true;
    for ($k = 0; $k < count($args); $k++) {
        switch ($args[$k]) {
            case '--items':
                $spec['items'] = array_map(static function ($pair) {
                    [$sku, $qty] = array_pad(explode(':', trim($pair)), 2, '1');
                    productOf($sku);
                    return [strtoupper($sku), max(1, (int) $qty)];
                }, explode(',', (string) ($args[++$k] ?? '')));
                break;
            case '--delivery':
                $spec['delivery'] = (string) ($args[++$k] ?? '');
                in_array($spec['delivery'], ['courier', 'pickup'], true) || fail('--delivery is courier or pickup');
                break;
            case '--method':
                $spec['method'] = (string) ($args[++$k] ?? '');
                in_array($spec['method'], ['card', 'sepa_debit', 'giftcard'], true) || fail('--method is card, sepa_debit or giftcard');
                break;
            case '--giftcard':
                $spec['giftcard'] = strtoupper((string) ($args[++$k] ?? ''));
                $spec['method'] = 'giftcard';
                $spec['rest'] = 'card';
                break;
            case '--promo':
                $spec['promo'] = strtoupper((string) ($args[++$k] ?? ''));
                break;
            case '--guest':
                $spec['customer'] = 'peter';
                $spec['expect'] = 'unpaid';
                break;
            case '--no-wait':
                $wait = false;
                break;
            case '--unpaid':
                // Leaves the customer on the payment page, for the step-by-step walks.
                $spec['expect'] = 'open';
                break;
            default:
                fail("unknown option {$args[$k]}");
        }
    }
    return [$spec, $wait];
}

/** An initialized MCP session on eMCP with a token: [url, headers], or ['error' => ...]. */
function mcpSession(string $token): array
{
    $url = 'http://' . (getenv('EVO_WEB_HOST') ?: 'evo') . '/mcp/content';
    $headers = ['Content-Type: application/json', 'Accept: application/json, text/event-stream', "Authorization: Bearer $token"];
    $init = http('POST', $url, $headers, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'initialize', 'params' => [
        'protocolVersion' => '2025-06-18', 'capabilities' => new stdClass(), 'clientInfo' => ['name' => 'evo-shop-demo-seed', 'version' => '1']]]));
    if ($init['status'] !== 200) {
        return ['error' => "initialize HTTP {$init['status']} " . substr($init['body'], 0, 200)];
    }
    $session = $init['headers']['mcp-session-id'] ?? null;
    if ($session) {
        $headers[] = "Mcp-Session-Id: $session";
    }
    return [$url, $headers];
}

/** One JSON-RPC call in an MCP session; the answer may come as JSON or as a server-sent event. */
function mcpRequest(array $mcp, string $method, array|stdClass $params, int $id): array
{
    $r = http('POST', $mcp[0], $mcp[1], json_encode(['jsonrpc' => '2.0', 'id' => $id, 'method' => $method, 'params' => $params]));
    return ($r['json'] ?? (preg_match('~data: (\{.*\})~', $r['body'], $m) ? json_decode($m[1], true) : null))
        ?? ['error' => "$method HTTP {$r['status']} " . substr($r['body'], 0, 200)];
}

/** Calls an MCP tool; returns its JSON answer, or ['error' => ...]. */
function mcpCall(string $token, string $tool, array $arguments): array
{
    $mcp = mcpSession($token);
    if (isset($mcp['error'])) {
        return $mcp;
    }
    $json = mcpRequest($mcp, 'tools/call', ['name' => $tool, 'arguments' => $arguments], 2);
    $text = $json['result']['content'][0]['text'] ?? null;
    if ($text === null || !empty($json['result']['isError'])) {
        return ['error' => "$tool: " . substr(json_encode($json['error'] ?? $json['result'] ?? $json), 0, 300)];
    }
    return json_decode($text, true) ?? ['error' => "$tool: not JSON: " . substr($text, 0, 200)];
}

/** Calls an MCP tool list with a token; returns the tool names. */
function mcpTools(string $token): array
{
    $mcp = mcpSession($token);
    if (isset($mcp['error'])) {
        return $mcp;
    }
    // tools/list is paginated (Laravel MCP: 15 per page); follow nextCursor.
    $names = [];
    $cursor = null;
    for ($page = 2; $page < 50; $page++) {
        $json = mcpRequest($mcp, 'tools/list', $cursor === null ? new stdClass() : ['cursor' => $cursor], $page);
        if (!isset($json['result']['tools'])) {
            return ['error' => 'tools/list: ' . substr(json_encode($json), 0, 200)];
        }
        array_push($names, ...array_map(static fn($t) => $t['name'], $json['result']['tools']));
        $cursor = $json['result']['nextCursor'] ?? null;
        if ($cursor === null || $cursor === '') {
            break;
        }
    }
    return $names;
}

function inspectorCatalogue(): void
{
    $mcp = state()['mcp'];
    $file = '/inspector-home/mcp.json';
    $url = publicUrl() . '/mcp/content';
    $servers = ['evo-shop-manager' => ['type' => 'streamable-http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer ' . $mcp['manager']['token']]],
        'evo-shop-admin' => ['type' => 'streamable-http', 'url' => $url, 'headers' => ['Authorization' => 'Bearer ' . $mcp['admin']['token']]]];
    if (is_dir(dirname($file))) {
        file_put_contents($file, json_encode(['mcpServers' => $servers], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
        chmod($file, 0644);
        say('MCP Inspector: servers evo-shop-manager and evo-shop-admin in its catalogue (' . $url . ')');
    }
}

/** The cart's Remove takes one towel colour out, not every colour of the towel (the stand's /shop/cart/remove-line). */
function cartRemoveCheck(): void
{
    $shopper = new Shopper('cart-check');
    $id = state()['evo']['products']['HOME-TOWEL']['id'];
    foreach (['HOME-TOWEL-SAGE' => 2, 'HOME-TOWEL-SAND' => 3] as $sku => $quantity) {
        $r = $shopper->json('/scommerce/add-to-cart', ['productId' => $id, 'optionId' => productOf($sku)[1], 'quantity' => $quantity, 'trigger' => 'buy']);
        ($r['json']['success'] ?? false) || fail("cart check: add-to-cart $sku: HTTP {$r['status']} " . substr($r['body'], 0, 200));
    }
    $r = $shopper->json('/shop/cart/remove-line', ['product' => $id, 'option' => productOf('HOME-TOWEL-SAGE')[1]]);
    ($r['json']['success'] ?? false) || fail("cart check: remove-line HTTP {$r['status']} " . substr($r['body'], 0, 200));
    preg_match_all('~<small>(HOME-TOWEL-[A-Z]+)</small>~', $shopper->get('/cart/')['body'], $m);
    $quantity = array_sum(array_map(static fn($i) => (int) $i['quantity'], $r['json']['miniCart']['items'] ?? []));
    ($m[1] === ['HOME-TOWEL-SAND'] && $quantity === 3)
        || fail('cart check: Remove on the sage towel line left ' . (implode(', ', $m[1]) ?: 'nothing') . " (quantity $quantity) instead of the 3 sand towels");
    say('Cart: Remove on the sage towel line keeps the 3 sand towels in the cart');
}

if ($action === 'step') {
    bootEvo();
    $args = array_slice($argv, 3);
    match ($argv[2] ?? '') {
        'site' => stepSite(),
        'shop' => stepShop(),
        'connections' => stepConnections(),
        'payment-methods' => paymentMethods(),
        'promo' => stepPromo(),
        'tokens' => stepTokens(),
        'extras' => stepExtras(),
        'inspect' => stepInspect($args[0]),
        'map' => stepMap($args[0], $args[1]),
        'unmap' => stepUnmap($args[0]),
        'classes' => stepClasses(),
        'permissions' => stepPermissions(),
        'nosc-pay' => stepNoscPay(),
        'nosc-inspect' => stepNoscInspect(),
        default => fail('unknown step ' . ($argv[2] ?? '')),
    };
    exit(0);
}

if (!is_file(STATE_FILE) && in_array($action, ['seed', 'seed-nosc'], true)) {
    state([]);
}

switch ($action) {
    case 'seed':
        dolibarrSetup();
        step('site');
        step('shop');
        artisan('cache:clear-full'); // pages, aliases and settings for the web container
        step('connections');
        say('sCommerce payment methods:');
        step('payment-methods');
        step('promo');
        step('tokens');
        inspectorCatalogue();
        step('extras');
        cartRemoveCheck();
        $ok = true;
        foreach (SEED_ORDERS as $key => $spec) {
            say();
            if (!empty(state()['orders'][$key]['number'])) {
                $number = state()['orders'][$key]['number'];
                say("Order $key exists: $number");
            } else {
                say("-- Demo order: $key");
                $number = storefrontOrder($spec, true, $key);
            }
            if (isset(SEED_REFUNDS[$key])) {
                seedRefunds($key);
            }
            $i = inspect($number);
            $exported = report($i);
            $ok = (($spec['expect'] ?? 'paid') === 'unpaid' ? (float) $i['captured'] === 0.0 : $exported) && $ok;
        }
        $ok || fail('a demo order did not end as expected; see above');
        say();
        say('Seed complete. bin/demo.sh credentials prints the sign-ins and tokens; docs/scenarios/ has the walkthroughs.');
        exit(0);

    case 'verify':
        $ok = true;
        foreach (state()['orders'] ?? [] as $key => $o) {
            $i = inspect($o['number']) ?? fail("order $key ({$o['number']}) is gone");
            $exported = report($i);
            // A cancelled, fully refunded order is settled: nothing is due, whatever its expectation was.
            $expect = $i['cancelled_refunded'] ? 'settled' : ($o['expect'] ?? SEED_ORDERS[$key]['expect'] ?? 'paid');
            // An order left open on its payment page may have been paid since.
            $ok = match ($expect) { 'unpaid' => (float) $i['captured'] === 0.0, 'open', 'settled' => true, default => $exported } && $ok;
            say();
        }
        $ok = verifyRefunds() && $ok;
        say();
        $codes = mailedCodes(CUSTOMERS['jana']['email']);
        say('Mailpit: ' . count($codes) . ' gift card code(s) mailed to ' . CUSTOMERS['jana']['email']
            . ($codes ? ' (' . implode(', ', array_unique($codes)) . ')' : ''));
        $ok = $codes !== [] && $ok;
        foreach (['manager', 'admin'] as $who) {
            $tools = mcpTools(state()['mcp'][$who]['token']);
            $afina = array_values(array_filter($tools, static fn($t) => is_string($t) && str_starts_with($t, 'afina')));
            say("eMCP $who token: " . (isset($tools['error']) ? $tools['error'] : count($tools) . ' tools, ' . count($afina) . ' aFina: ' . implode(', ', $afina)));
            $ok = !isset($tools['error']) && $afina !== [] && $ok;
        }
        $ok || fail('a check failed; see above');
        exit(0);

    case 'e2e':
        // A fresh order, every hop asserted: storefront checkout, card on the Stripe mock, signed webhook,
        // sCommerce ledger, Dolibarr export, gift card code mailed to Mailpit, the MCP tools.
        $email = CUSTOMERS['jana']['email'];
        $before = mailedCodes($email);
        say('== End-to-end: a fresh order of a mug and a 25 EUR gift card, by card');
        $number = storefrontOrder(['customer' => 'jana', 'delivery' => 'courier', 'method' => 'card',
            'items' => [['HOME-MUG', 1], ['GIFT-25', 1]]], true, nextKey());
        $i = settle($number) ?? inspect($number);
        $exported = report($i);
        $doli = $i['dolibarr_order_id'] !== null ? (dolibarr('GET', 'orders/' . $i['dolibarr_order_id'])['json'] ?? []) : [];
        $mailed = waitFor(static function () use ($email, $before) {
            deliverNow();
            return array_diff_key(mailedCodes($email), $before) ?: null;
        }, 60) ?? [];
        $tools = [];
        foreach (['manager', 'admin'] as $who) {
            $tools[$who] = mcpTools(state()['mcp'][$who]['token']);
        }
        $mcpOrder = mcpCall(state()['mcp']['admin']['token'], 'adolibarr.order', ['order' => (string) $i['id']]);
        $checks = [
            'paid by card on the Stripe mock, webhook accepted' => in_array('card', array_column($i['afina'], 'method'), true),
            "sCommerce ledger: captured {$i['captured']} of {$i['total']} EUR" => $i['ledger'] !== [] && (float) $i['outstanding'] <= 0
                && (float) $i['captured'] === (float) $i['total'],
            'Dolibarr: validated sales order ' . ($doli['ref'] ?? '-') => $exported && (int) ($doli['statut'] ?? 0) >= 1,
            "aVoucher: {$i['giftcards']} gift card issued" => $i['giftcards'] >= 1,
            'Mailpit: new gift card code mailed to ' . $email . ' (' . implode(', ', array_map(static fn($c) => preg_replace('~-[A-Z0-9]{4}-[A-Z0-9]{4}-~', '-****-****-', $c), array_keys($mailed))) . ')' => $mailed !== [],
            'eMCP: tools/list for both tokens (afina, adolibarr, avoucher)' => array_reduce($tools, static fn($ok, $names) => $ok && !isset($names['error'])
                && array_filter($names, static fn($t) => str_starts_with($t, 'afina.')) && array_filter($names, static fn($t) => str_starts_with($t, 'adolibarr.'))
                && array_filter($names, static fn($t) => str_starts_with($t, 'avoucher.')), true),
            'eMCP: adolibarr.order says ' . ($mcpOrder['state'] ?? json_encode($mcpOrder)) => ($mcpOrder['state'] ?? '') === 'exported',
        ];
        say();
        say("== End-to-end result for {$i['number']}");
        foreach ($checks as $what => $ok) {
            say(($ok ? '  ok    ' : '  FAIL  ') . $what);
        }
        in_array(false, $checks, true) && fail('the end-to-end check failed; see above');
        exit(0);

    case 'order':
        [$spec, $wait] = parseOrderOptions(array_slice($argv, 2));
        $number = storefrontOrder($spec, $wait, nextKey());
        $number !== null && report(inspect($number));
        exit(0);

    case 'pay':
        $ref = $argv[2] ?? fail('usage: pay ORDER [card|sepa_debit]');
        $i = inspect($ref) ?? fail("unknown order $ref");
        (float) $i['outstanding'] > 0 || fail("{$i['number']} is paid; nothing is due");
        say("{$i['outstanding']} EUR due on {$i['number']}. Open the order's pay page, choose a method and pay on the Stripe Checkout mock:");
        say('  ' . publicUrl() . '/pay/?order=' . rawurlencode($i['identifier']));
        say('Test orders only: a live order (guest) is refused, the live Stripe key is fake.');
        exit(0);

    case 'replay':
        $ref = $argv[2] ?? fail('usage: replay ORDER');
        $i = inspect($ref) ?? fail("unknown order $ref");
        $session = end($i['afina'])['remote'] ?? fail("order $ref has no Stripe payment");
        $stored = http('GET', checkoutMock() . "/sessions/$session")['json'] ?? fail("the Checkout mock has no session $session");
        $hook = end($stored['log']) ?: fail("session $session sent no webhook yet");
        $r = postWebhook($hook['body']);
        say("Stripe retry: the same {$hook['event']} (same event id and body, new signature) -> HTTP {$r['status']} {$r['body']}");
        sleep(1);
        report(settle($ref, 30) ?? inspect($ref));
        exit(0);

    case 'refund':
        // The admin presses Refund on the order's card or SEPA row, as on the order screen.
        $ref = $argv[2] ?? fail('usage: refund ORDER [AMOUNT|rest] [--twice]');
        $i = inspect($ref) ?? fail("unknown order $ref");
        $options = array_slice($argv, 3);
        $answer = managerRefund(['id' => $i['id'], 'number' => $i['number']], (string) (array_values(array_diff($options, ['--twice']))[0] ?? 'rest'),
            'requested_by_customer', in_array('--twice', $options, true));
        deliverNow();
        report(inspect($ref));
        if ($answer['state'] === 'pending') {
            say("The bank confirms a SEPA refund later: bin/demo.sh refund-confirm {$i['number']}, or the button on the Checkout mock.");
        }
        exit(0);

    case 'refund-confirm':
        $ref = $argv[2] ?? fail('usage: refund-confirm ORDER');
        bankConfirmsRefunds((inspect($ref) ?? fail("unknown order $ref"))['number']);
        report(inspect($ref));
        exit(0);

    case 'status':
        $ref = $argv[2] ?? fail('usage: status ORDER');
        report(inspect($ref) ?? fail("unknown order $ref; known: " . implode(', ', array_keys(state()['refs'] ?? []))));
        exit(0);

    case 'map':
        step('map', $argv[2] ?? fail('usage: map SKU DOLIBARR_REF'), $argv[3] ?? fail('usage: map SKU DOLIBARR_REF'));
        exit(0);

    case 'unmap':
        step('unmap', $argv[2] ?? fail('usage: unmap SKU'));
        exit(0);

    case 'tokens':
        foreach (state()['mcp'] ?? [] as $who => $t) {
            say(sprintf('%-8s %s  (%s)', $who, $t['token'], implode(' ', $t['scopes'])));
        }
        exit(0);

    case 'seed-nosc':
    case 'verify-nosc':
        if ($action === 'seed-nosc') {
            dolibarrSetup();
            step('connections');
        }
        step('classes');
        if ($action === 'seed-nosc') {
            say();
            say('== Payment without a shop');
            step('nosc-pay');
            $r = noscWebhook(state()['nosc']['payment_id'], state()['nosc']['session'], 1290);
            say("Stripe: card 4242; signed checkout.session.completed -> HTTP {$r['status']}");
        }
        $i = waitFor(static function () {
            deliverNow();
            $i = stepJson('nosc-inspect');
            $d = $i['deliveries'][0] ?? null;
            return $d !== null && in_array($d['status'], ['dead', 'succeeded'], true) ? $i : null;
        }, 60) ?? stepJson('nosc-inspect');
        $d = $i['deliveries'][0] ?? fail('aDolibarr got no delivery of PaymentCaptured');
        say('  payment    ' . ($i['status'] ?? '?') . ', ' . count($i['captured_events']) . ' PaymentCaptured');
        say("  delivery   {$d['status']} after {$d['attempts']} attempt(s): " . preg_replace('/\s+/', ' ', (string) $d['last_error']));
        say('  EVO manager ' . publicUrl() . '/manager/');
        if ($d['status'] !== 'dead' || !str_contains((string) $d['last_error'], 'ORDER_SOURCE_MISSING')) {
            fail('aDolibarr did not stop with ORDER_SOURCE_MISSING');
        }
        say('aDolibarr: no order source -> ORDER_SOURCE_MISSING, delivery dead (redeliver after installing a shop)');
        exit(0);
}

fail('usage: seed.php seed|verify|e2e|order|pay|replay|status|refund|refund-confirm|map|unmap|tokens|seed-nosc|verify-nosc');
