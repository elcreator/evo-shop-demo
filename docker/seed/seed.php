<?php
/**
 * evo-shop-demo seed and scenario tool. Runs in the `evo-seed` container (compose.yaml), called
 * by bin/demo.sh:
 *
 *   seed                 catalogue, customers, delivery methods, connections, mappings and the
 *                        three paid demo orders; idempotent
 *   verify               the demo and scenario orders with their Dolibarr sales orders and URLs
 *   order [options]      a new order, paid with card 4242 on stripe-mock and a signed webhook
 *                        --items SKU:QTY[,SKU:QTY]  --delivery courier|pickup|none  --guest  --no-wait
 *   replay ORDER         re-post the stored checkout.session.completed (same bytes) and a
 *                        payment_intent.succeeded for the same PaymentIntent
 *   status ORDER         payment, webhook receipts, facts, events, deliveries, Dolibarr order
 *   map SKU REF          save the product_sku mapping SKU -> the Dolibarr product with ref REF
 *   unmap SKU            delete that mapping (demo reset for scenario 4)
 *   seed-nosc            the shop without sCommerce (profile nosc): kernel boots, a payment gives
 *                        PaymentCaptured, aDolibarr fails with ORDER_SOURCE_MISSING
 *   verify-nosc          the checks of seed-nosc, without paying again
 *
 * Each step that publishes or consumes aFina events runs in its own PHP process as www-data,
 * the way web requests and `afina:deliver` runs do, so it sees the consumers registered at
 * that moment. stripe-mock sends no webhooks: this tool signs Stripe-shaped events with the
 * stand's own whsec_ secret. Everything is test mode; no key here is real.
 */

declare(strict_types=1);

const SITE = 'default';
const STRIPE_ACCOUNT = 'acct_demo_shop';
const DOLIBARR_ACCOUNT = 'demo-dolibarr';
const STATE_FILE = '/var/www/html/core/custom/demo-seed.json';
const VAT_RATE = 20; // one demo rate for every line; see docs/scenarios

/**
 * The catalogue. `dolibarr` is the Dolibarr product ref; a SKU equal to its ref links by itself
 * (aDolibarr auto-link). DEMO-SOCKS has another ref there and the seed saves its product_sku
 * mapping (`mapped`); DEMO-POSTER also has another ref but stays unmapped (scenario 4).
 * `virtual` products use sCommerce's Virtual type: not shipped, no inventory.
 */
const CATALOGUE = [
    'DEMO-MUG' => ['title' => 'Ceramic mug Tatra', 'price' => '12.00', 'weight' => 0.35, 'dolibarr' => 'DEMO-MUG'],
    'DEMO-TEE' => ['title' => 'Organic cotton T-shirt', 'price' => '24.90', 'weight' => 0.20, 'dolibarr' => 'DEMO-TEE'],
    'DEMO-CAP' => ['title' => 'Baseball cap', 'price' => '18.50', 'weight' => 0.15, 'dolibarr' => 'DEMO-CAP'],
    'DEMO-SOCKS' => ['title' => 'Merino wool socks', 'price' => '9.90', 'weight' => 0.10, 'dolibarr' => 'SOCKS-MERINO', 'mapped' => true],
    'DEMO-POSTER' => ['title' => 'Art poster A2', 'price' => '15.00', 'weight' => 0.30, 'dolibarr' => 'POSTER-A2'],
    'GIFT-25' => ['title' => 'Gift card 25 EUR', 'price' => '25.00', 'virtual' => true, 'dolibarr' => 'GIFT-25'],
    'GIFT-50' => ['title' => 'Gift card 50 EUR', 'price' => '50.00', 'virtual' => true, 'dolibarr' => 'GIFT-50'],
];

/** Dolibarr services aDolibarr links its own lines to (config sales_order.*_product_ref). */
const DOLIBARR_SERVICES = ['SHIPPING' => 'Delivery', 'ADJUSTMENT' => 'Price adjustment (EVO)'];

const DELIVERIES = [
    'courier' => ['class' => 'Seiger\\sCommerce\\Delivery\\CourierDelivery', 'title' => 'Courier', 'cost' => '3.90',
        'description' => 'Delivered to your door in 1-2 working days.', 'dolibarr' => 'TRANS'],
    'pickup' => ['class' => 'Seiger\\sCommerce\\Delivery\\PickupDelivery', 'title' => 'Store pickup', 'cost' => '0.00',
        'description' => 'Pick up at Demo Shop, Obchodna 1, Bratislava.', 'dolibarr' => 'CATCH'],
];

const CUSTOMERS = [
    'jana' => ['email' => 'jana.test@example.test', 'first_name' => 'Jana', 'last_name' => 'Testova', 'phone' => '+421900000001',
        'registered' => true, 'city' => 'Bratislava', 'address' => 'Obchodna 12', 'zip' => '81106'],
    'peter' => ['email' => 'peter.guest@example.test', 'first_name' => 'Peter', 'last_name' => 'Guest', 'phone' => '+421900000002',
        'registered' => false, 'city' => 'Kosice', 'address' => 'Hlavna 5', 'zip' => '04001'],
];

/** The seed's own orders: physical with courier, mixed, and gift cards only (guest). */
const SEED_ORDERS = [
    'DEMO-1001' => ['customer' => 'jana', 'delivery' => 'courier', 'items' => [['DEMO-MUG', 2], ['DEMO-TEE', 1]]],
    'DEMO-1002' => ['customer' => 'jana', 'delivery' => 'courier', 'items' => [['DEMO-CAP', 1], ['GIFT-25', 1]]],
    'DEMO-1003' => ['customer' => 'peter', 'delivery' => 'none', 'items' => [['GIFT-50', 1]]],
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

/** @return array{status:int, json:mixed, body:string} */
function http(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_FOLLOWLOCATION => false,
    ]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        return ['status' => 0, 'json' => null, 'body' => $error];
    }
    return ['status' => $status, 'json' => json_decode((string) $raw, true), 'body' => (string) $raw];
}

function state(?array $merge = null): array
{
    $state = is_file(STATE_FILE) ? (json_decode((string) file_get_contents(STATE_FILE), true) ?: []) : [];
    if ($merge !== null) {
        $state = array_replace_recursive($state, $merge);
        file_put_contents(STATE_FILE, json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL);
        @chown(STATE_FILE, 'www-data');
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

/** @return mixed the JSON a step printed */
function stepJson(string $name, string ...$args): mixed
{
    return json_decode(trim((string) shell_exec(stepCommand($name, ...$args))), true);
}

function stepCommand(string $name, string ...$args): string
{
    return 'su -s /bin/sh www-data -c ' . escapeshellarg('php ' . escapeshellarg(__FILE__) . ' step ' . escapeshellarg($name)
        . ($args ? ' ' . implode(' ', array_map('escapeshellarg', $args)) : ''));
}

function deliverNow(): void
{
    shell_exec('cd /var/www/html/core && su -s /bin/sh www-data -c ' . escapeshellarg('php artisan afina:deliver --limit=100') . ' 2>&1');
}

/** @template T @param callable():T $probe @return T|null */
function waitFor(callable $probe, int $seconds): mixed
{
    $until = time() + $seconds;
    do {
        $value = $probe();
        if ($value) {
            return $value;
        }
        sleep(2);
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
        $products[$item['dolibarr']] = [$item['title'], $item['price'], !empty($item['virtual']) ? 1 : 0];
    }
    foreach (DOLIBARR_SERVICES as $ref => $label) {
        $products[$ref] = [$label, '0', 1];
    }
    $ids = [];
    foreach ($products as $ref => [$label, $price, $type]) {
        $id = dolibarrFind('products', "(t.ref:=:'$ref')");
        if ($id === null) {
            $created = dolibarr('POST', 'products', ['ref' => $ref, 'label' => $label, 'price' => (float) $price,
                'price_base_type' => 'TTC', 'tva_tx' => VAT_RATE, 'status' => 1, 'status_buy' => 1, 'type' => $type]);
            $id = (int) ($created['json'] ?: fail("product $ref: " . $created['body']));
            if ($type === 0) {
                dolibarr('POST', 'stockmovements', ['product_id' => $id, 'warehouse_id' => $warehouse, 'qty' => 100,
                    'type' => 0, 'movementcode' => 'DEMO', 'label' => 'Demo opening stock']);
            }
        }
        $ids[$ref] = $id;
    }

    $codes = ['card' => dolibarrDictionary('payment_types', 'CB')];
    foreach (DELIVERIES as $name => $delivery) {
        $codes[$name] = dolibarrDictionary('shipping_methods', $delivery['dolibarr']);
    }
    state(['dolibarr' => ['warehouse_id' => $warehouse, 'products' => $ids, 'codes' => $codes]]);
    say("Dolibarr: warehouse $warehouse; products " . implode(', ', array_keys($ids)) . '; payment type CB ' . $codes['card']
        . ', shipping modes ' . implode(', ', array_map(static fn($n) => DELIVERIES[$n]['dolibarr'] . ' ' . $codes[$n], array_keys(DELIVERIES))));
}

// ------------------------------------------------------------------------ Stripe (stripe-mock)

function stripe(string $method, string $path, array $form = []): array
{
    $r = http($method, rtrim((string) getenv('AFINA_STRIPE_API_BASE'), '/') . '/v1/' . $path,
        ['Authorization: Bearer ' . secretFile('STRIPE_SECRET_KEY_FILE'), 'Content-Type: application/x-www-form-urlencoded'],
        http_build_query($form));
    return $r['status'] === 200 ? $r['json'] : fail("stripe-mock $path: HTTP {$r['status']} {$r['body']}");
}

/** Card 4242 on stripe-mock: a PaymentMethod and a confirmed PaymentIntent, whose id the webhook carries. */
function cardPayment(int $amountMinor): string
{
    $method = stripe('POST', 'payment_methods', ['type' => 'card', 'card' => ['number' => '4242424242424242',
        'exp_month' => 12, 'exp_year' => (int) date('Y') + 2, 'cvc' => '123']]);
    $intent = stripe('POST', 'payment_intents', ['amount' => $amountMinor, 'currency' => 'eur',
        'payment_method' => $method['id'], 'confirm' => 'true']);
    return (string) $intent['id'];
}

/** Posts a raw Stripe event body, signed like Stripe does: t=<time>,v1=HMAC-SHA256(whsec, "t.body"). */
function postWebhook(string $body): array
{
    $t = time();
    $signature = hash_hmac('sha256', "$t.$body", secretFile('STRIPE_WEBHOOK_SECRET_FILE'));
    $url = 'http://' . (getenv('EVO_WEB_HOST') ?: 'evo') . '/afina/finance/webhooks/' . state()['connections']['stripe']['public_id'];
    return http('POST', $url, ['Content-Type: application/json', "Stripe-Signature: t=$t,v1=$signature"], $body);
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

function connection(string $provider, string $account): \Elcreator\aFina\Connections\Connection
{
    foreach (connections()->list($provider) as $existing) {
        if ($existing->accountKey() === $account && $existing->environment() === 'test') {
            return $existing;
        }
    }
    return connections()->upsert(match ($provider) {
        'stripe' => new \Elcreator\aFina\Connections\ConnectionChange('stripe', 'payment', 'test', $account, 'active',
            ['account_id' => $account, 'environment' => 'test']),
        'dolibarr' => new \Elcreator\aFina\Connections\ConnectionChange('dolibarr', 'erp', 'test', $account, 'active',
            ['base_url' => (string) getenv('DOLIBARR_URL'), 'allow_http' => true, 'site' => SITE]),
    });
}

function putMapping(string $domain, string $key, int|float|string $value): void
{
    $dolibarr = state()['connections']['dolibarr']['id'];
    $current = mappings()->getExact(new \Elcreator\aFina\Mappings\MappingQuery($domain, $key, $dolibarr, 'test'));
    if ($current === null || $current->value != $value) {
        mappings()->put(new \Elcreator\aFina\Mappings\MappingChange($domain, $key, $value, $dolibarr, 'test'));
    }
}

/** The registered customer: an EVO web user (role 0) with its attributes. */
function customerId(string $key): int
{
    $c = CUSTOMERS[$key];
    if (!$c['registered']) {
        return 0;
    }
    $id = db()->table('users')->where('username', $c['email'])->value('id');
    if ($id === null) {
        $id = db()->table('users')->insertGetId(['username' => $c['email'],
            'password' => password_hash(bin2hex(random_bytes(12)), PASSWORD_DEFAULT), 'cachepwd' => '', 'refresh_token' => '',
            'access_token' => '', 'valid_to' => null, 'verified_key' => '']);
        db()->table('user_attributes')->insert(['internalKey' => $id, 'fullname' => "{$c['first_name']} {$c['last_name']}",
            'first_name' => $c['first_name'], 'last_name' => $c['last_name'], 'email' => $c['email'], 'phone' => $c['phone'],
            'city' => $c['city'], 'street' => $c['address'], 'zip' => $c['zip'], 'country' => 'SK',
            'role' => 0, 'verified' => 1, 'createdon' => time(), 'editedon' => time()]);
    }
    return (int) $id;
}

function stepShop(): void
{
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
        db()->table('s_product_translates')->updateOrInsert(['product' => $product->id, 'lang' => 'base'],
            ['pagetitle' => $item['title'], 'created_at' => now(), 'updated_at' => now()]);
        if (isset($item['weight'])) {
            productAttribute((int) $product->id, 'weight', (string) $item['weight']);
        }
        $fulfilment = fulfilment($product);
        $products[$sku] = ['id' => (int) $product->id, 'shipping' => $fulfilment['shipping'], 'inventory' => $fulfilment['inventory']];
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
            ? ['info' => $d['description'], 'locations' => [['address' => 'Demo Shop, Obchodna 1, Bratislava']]]
            : ['info' => $d['description'], 'cities' => []], JSON_UNESCAPED_UNICODE);
        $method->save();
    }

    $customers = [];
    foreach (array_keys(CUSTOMERS) as $key) {
        $customers[$key] = customerId($key);
    }
    state(['evo' => ['products' => $products, 'customers' => $customers]]);
    foreach ($products as $sku => $p) {
        say(sprintf('sCommerce: %-11s #%-2d %-24s %6s EUR  %s', $sku, $p['id'], CATALOGUE[$sku]['title'], CATALOGUE[$sku]['price'],
            $p['shipping'] ? 'physical, shipped' : 'virtual: no shipping, no inventory'));
    }
    say('sCommerce: delivery methods courier (' . DELIVERIES['courier']['cost'] . ' EUR) and pickup (free)');
    say('EVO: registered customer ' . CUSTOMERS['jana']['email'] . " (#{$customers['jana']}); guest " . CUSTOMERS['peter']['email']);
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

/** The Stripe and Dolibarr test connections and the Dolibarr mappings. */
function stepConnections(): void
{
    $stripe = connection('stripe', STRIPE_ACCOUNT);
    if (connections()->credentials($stripe->id()) === []) {
        connections()->replaceCredentials($stripe->id(), $stripe->credentialsRevision(), [
            'secret_key' => secretFile('STRIPE_SECRET_KEY_FILE'), 'webhook_secret' => secretFile('STRIPE_WEBHOOK_SECRET_FILE')]);
    }
    $dolibarr = connection('dolibarr', DOLIBARR_ACCOUNT);
    $key = state()['dolibarr']['api_key'];
    if ((connections()->credentials($dolibarr->id())['api_key'] ?? null) !== $key) {
        connections()->replaceCredentials($dolibarr->id(), $dolibarr->credentialsRevision(), ['api_key' => $key]);
    }
    state(['connections' => ['stripe' => ['id' => $stripe->id(), 'public_id' => $stripe->publicId()],
        'dolibarr' => ['id' => $dolibarr->id(), 'public_id' => $dolibarr->publicId()]]]);

    $codes = state()['dolibarr']['codes'];
    putMapping('payment_method', 'card', $codes['card']);
    foreach (array_keys(DELIVERIES) as $name) {
        putMapping('shipping_method', $name, $codes[$name]);
    }
    putMapping('tax_rate', 'SK', VAT_RATE);
    putMapping('tax_rate', '*', VAT_RATE);
    putMapping('warehouse', 'default', state()['dolibarr']['warehouse_id']);
    foreach (CATALOGUE as $sku => $item) {
        if (!empty($item['mapped'])) {
            putMapping('product_sku', $sku, state()['dolibarr']['products'][$item['dolibarr']]);
        }
    }

    say("aFina: Stripe connection {$stripe->id()} (test, webhook /afina/finance/webhooks/{$stripe->publicId()})");
    say("aFina: Dolibarr connection {$dolibarr->id()} (test); mappings payment_method card -> CB, shipping_method courier -> TRANS,"
        . ' pickup -> CATCH, tax_rate SK/* -> ' . VAT_RATE . ' %, warehouse default, product_sku DEMO-SOCKS -> SOCKS-MERINO;'
        . ' DEMO-POSTER left unmapped (scenario 4)');
}

/** Creates the order from a spec (JSON): ref, customer, delivery, items. */
function stepOrder(string $specJson): void
{
    $spec = json_decode($specJson, true);
    $state = state();
    $order = \Seiger\sCommerce\Models\sOrder::query()->where('identifier', $spec['ref'])->first();
    if ($order === null) {
        $c = CUSTOMERS[$spec['customer']];
        $lines = [];
        $total = 0.0;
        foreach ($spec['items'] as [$sku, $qty]) {
            $p = $state['evo']['products'][$sku] ?? fail("unknown SKU $sku");
            $price = (float) CATALOGUE[$sku]['price'];
            $lines[] = ['id' => $p['id'], 'product_id' => $p['id'], 'sku' => $sku, 'title' => CATALOGUE[$sku]['title'],
                'quantity' => $qty, 'price' => $price, 'priceAsFloat' => $price, 'sumAsFloat' => round($price * $qty, 2),
                'requires_shipping' => $p['shipping'], 'tracks_inventory' => $p['inventory']];
            $total += $price * $qty;
        }
        $ships = array_filter($lines, static fn($l) => $l['requires_shipping']) !== [];
        if ($ships && $spec['delivery'] === 'none') {
            fail('a physical item needs a delivery method (courier or pickup)');
        }
        // sCommerce's own shape for an order without shipped lines (sCheckout::processOrder).
        $delivery = ['method' => '', 'required' => false, 'cost' => 0];
        if ($ships) {
            $method = \Seiger\sCommerce\Models\sDeliveryMethod::query()->where('name', $spec['delivery'])->firstOrFail();
            $cost = (float) $method->cost;
            $delivery = ['method' => $spec['delivery'], 'title' => DELIVERIES[$spec['delivery']]['title'], 'cost' => $cost,
                'required' => true, 'country' => 'SK'] + ($spec['delivery'] === 'courier'
                    ? ['city' => $c['city'], 'address' => $c['address'], 'zip' => $c['zip']]
                    : ['pickup_point_id' => 'Demo Shop, Obchodna 1, Bratislava']);
            $total += $cost;
        }
        $order = new \Seiger\sCommerce\Models\sOrder();
        $order->identifier = $spec['ref'];
        $order->user_id = $state['evo']['customers'][$spec['customer']];
        $order->user_info = ['name' => "{$c['first_name']} {$c['last_name']}", 'first_name' => $c['first_name'],
            'last_name' => $c['last_name'], 'email' => $c['email'], 'phone' => $c['phone'], 'country' => 'SK'];
        $order->delivery_info = $delivery;
        $order->payment_info = ['method' => 'stripe'];
        $order->products = $lines;
        $order->cost = round($total, 2);
        $order->currency = 'EUR';
        $order->status = 1;
        // aFina reads an order as test only when its meta says so (OrderMapper).
        $order->meta = ['integration' => ['environment' => 'test']];
        $order->save();
    }
    $delivery = $order->delivery_info['method'] ?: 'no delivery';
    state(['orders' => [$spec['ref'] => ['id' => (int) $order->id, 'total' => money($order->cost), 'delivery' => $delivery,
        'customer' => $spec['customer'], 'items' => $spec['items']]]]);
    say(sprintf('sCommerce: order %s (#%d), %s EUR, %s, %s %s', $spec['ref'], $order->id, money($order->cost), $delivery,
        $order->user_id ? 'customer' : 'guest', $order->user_info['email']));
    foreach ($order->products as $line) {
        say(sprintf('  %-11s x%d  %6s EUR  %s', $line['sku'], $line['quantity'], money($line['sumAsFloat']),
            $line['requires_shipping'] ? 'shipped' : 'virtual, not shipped'));
    }
}

function stepPay(string $ref): void
{
    $state = state();
    $order = $state['orders'][$ref];
    if (!empty($order['payment_id'])) {
        say("aFina: payment {$order['payment_id']} exists (Checkout Session {$order['checkout_session']})");
        return;
    }
    $orderId = (string) $order['id'];
    $stripe = connections()->get($state['connections']['stripe']['id']);
    $initiated = app(\Elcreator\aFina\Finance\Payments\PaymentInitiator::class)->initiate(new \Elcreator\aFina\Finance\Payments\PaymentInitiation(
        new \Elcreator\aFina\Finance\Data\ExecutionContext('test', $stripe->id(), $stripe->accountKey(), strtolower((string) \Illuminate\Support\Str::uuid())),
        new \Elcreator\aFina\Events\Money(minor($order['total']), 'EUR'), 'scommerce', 'order', $orderId, "checkout:$orderId:1", 'final', 'card',
        ['success_url' => getenv('EVO_PUBLIC_URL') . '/?paid=' . $orderId, 'cancel_url' => getenv('EVO_PUBLIC_URL') . '/?cancelled=' . $orderId]));
    $session = $initiated->result?->remotePaymentId
        ?? db()->table('afina_payments')->where('uuid', $initiated->paymentId)->value('remote_payment_id');
    if (!$session) {
        fail("payment {$initiated->paymentId} has no Checkout Session (status {$initiated->status})");
    }
    state(['orders' => [$ref => ['payment_id' => $initiated->paymentId, 'checkout_session' => $session]]]);
    say("aFina: payment {$initiated->paymentId} opened Checkout Session $session on stripe-mock ({$initiated->status})");
}

/** The checkout.session.completed Stripe would post; built once and stored, so a replay sends the same bytes. */
function stepWebhook(string $ref): void
{
    $order = state()['orders'][$ref];
    if (!empty($order['payment_id']) && ($captured = capturedEvents($order['payment_id'])) !== []) {
        say('aFina: PaymentCaptured ' . implode(', ', $captured) . ' exists (bin/demo.sh replay posts the webhook again)');
        return;
    }
    if (empty($order['webhook_body'])) {
        $intent = cardPayment(minor($order['total']));
        $event = ['id' => 'evt_demo_' . substr(hash('sha256', $order['payment_id']), 0, 24), 'object' => 'event',
            'api_version' => '2026-11-18.endive', 'type' => 'checkout.session.completed', 'livemode' => false, 'created' => time(),
            'data' => ['object' => ['id' => $order['checkout_session'], 'object' => 'checkout.session', 'mode' => 'payment',
                'status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => $intent, 'amount_total' => minor($order['total']),
                'currency' => 'eur', 'client_reference_id' => $order['payment_id'],
                'metadata' => ['afina_payment_id' => $order['payment_id']]]]];
        state(['orders' => [$ref => ['payment_intent' => $intent, 'webhook_body' => json_encode($event, JSON_UNESCAPED_SLASHES)]]]);
        $order = state()['orders'][$ref];
    }
    $r = postWebhook($order['webhook_body']);
    if ($r['status'] !== 200) {
        fail("webhook: HTTP {$r['status']} {$r['body']}");
    }
    $captured = capturedEvents($order['payment_id']);
    if ($captured === []) {
        fail("no PaymentCaptured for payment {$order['payment_id']}; the webhook answered {$r['body']}");
    }
    say("Stripe: card 4242 PaymentIntent {$order['payment_intent']}; signed checkout.session.completed -> HTTP 200");
    say('aFina: PaymentCaptured ' . implode(', ', $captured));
}

/** A Stripe retry of the same event (same bytes, new signature) and the payment_intent.succeeded Stripe also sends. */
function stepReplay(string $ref): void
{
    $order = state()['orders'][$ref] ?? fail("unknown order $ref");
    if (empty($order['webhook_body'])) {
        fail("order $ref has no webhook to replay yet");
    }
    $r = postWebhook($order['webhook_body']);
    say("Stripe retry: the same checkout.session.completed (same event id and body) -> HTTP {$r['status']}");
    $intent = ['id' => 'evt_demo_' . substr(hash('sha256', 'pi' . $order['payment_id']), 0, 24), 'object' => 'event',
        'api_version' => '2026-11-18.endive', 'type' => 'payment_intent.succeeded', 'livemode' => false, 'created' => time(),
        'data' => ['object' => ['id' => $order['payment_intent'], 'object' => 'payment_intent', 'status' => 'succeeded',
            'amount' => minor($order['total']), 'amount_received' => minor($order['total']), 'currency' => 'eur',
            'metadata' => ['afina_payment_id' => $order['payment_id']]]]];
    $r = postWebhook(json_encode($intent, JSON_UNESCAPED_SLASHES));
    say("Stripe: payment_intent.succeeded for {$order['payment_intent']} (another event id, same PaymentIntent) -> HTTP {$r['status']}");
}

/** @return list<string> PaymentCaptured event ids of a payment */
function capturedEvents(string $paymentId): array
{
    return db()->table('afina_events')->where('event_type', 'PaymentCaptured')->where('source_entity_id', $paymentId)
        ->orderBy('stream_seq')->pluck('event_id')->all();
}

/** Everything the integration did for one order, as JSON for the orchestrator. */
function stepInspect(string $ref): void
{
    $state = state();
    $order = $state['orders'][$ref] ?? null;
    if ($order === null) {
        echo json_encode(null) . PHP_EOL;
        return;
    }
    $db = db();
    $out = ['ref' => $ref, 'order' => $order];
    unset($out['order']['webhook_body']);
    if (!empty($order['payment_id'])) {
        $payment = $db->table('afina_payments')->where('uuid', $order['payment_id'])->first();
        $out['payment'] = $payment ? ['status' => $payment->status, 'captured' => money($payment->captured_minor / 100), 'currency' => $payment->currency] : null;
        $eventIds = array_filter([json_decode($order['webhook_body'] ?? 'null', true)['id'] ?? null,
            'evt_demo_' . substr(hash('sha256', 'pi' . $order['payment_id']), 0, 24)]);
        $out['receipts'] = $db->table('afina_finance_webhook_receipts')->whereIn('provider_event_id', $eventIds)
            ->get(['event_type', 'status'])->map(static fn($r) => "{$r->event_type} {$r->status}")->all();
        $out['facts'] = $payment ? $db->table('afina_transactions')->where('payment_id', $payment->id)
            ->get(['type', 'provider_fact_id'])->map(static fn($r) => "{$r->type} {$r->provider_fact_id}")->all() : [];
        $out['captured_events'] = capturedEvents($order['payment_id']);
        $out['deliveries'] = $db->table('afina_deliveries')->whereIn('event_id', $out['captured_events'] ?: [''])
            ->where('consumer_id', 'like', 'adolibarr/%')->get(['consumer_id', 'status', 'attempts', 'next_at', 'last_error'])
            ->map(static fn($r) => (array) $r)->all();
    }
    $out['dolibarr_order_id'] = isset($order['id']) && $order['id'] < 9000 ? $db->table('afina_external_refs')->where('provider', 'dolibarr')
        ->where('entity_type', 'sales_order')->where('local_id', (string) $order['id'])->where('environment', 'test')->value('external_id') : null;
    echo json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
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
    // No repository API removes a mapping; this demo reset deletes the row so scenario 4 can run again.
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

function stepOrderNone(string $ref): void
{
    state(['orders' => [$ref => ['id' => 9001, 'total' => '12.00', 'delivery' => 'none', 'customer' => 'jana', 'items' => []]]]);
    say("no shop: paying 12.00 EUR for order 9001 (commerce source scommerce, which is not installed)");
}

// --------------------------------------------------------------------------- orchestration

function inspect(string $ref): ?array
{
    return stepJson('inspect', $ref);
}

/** Runs deliveries until aDolibarr's delivery for the order settles: succeeded, dead, or retrying with an error. */
function settle(string $ref, int $seconds = 120): ?array
{
    return waitFor(static function () use ($ref) {
        deliverNow();
        $i = inspect($ref);
        $d = $i['deliveries'] ?? [];
        if ($d === []) {
            return null;
        }
        foreach ($d as $row) {
            if ($row['status'] === 'succeeded' && $i['dolibarr_order_id'] === null) {
                return null; // the reference is written in the same run; read again
            }
            if (in_array($row['status'], ['queued', 'running'], true) || ($row['status'] === 'retry' && (int) $row['attempts'] === 0)) {
                return null;
            }
        }
        return $i;
    }, $seconds);
}

function report(array $i): bool
{
    $o = $i['order'];
    $items = implode(', ', array_map(static fn($l) => "{$l[0]} x{$l[1]}", $o['items']));
    say("== Order {$i['ref']} (#{$o['id']}): {$o['total']} EUR, {$o['delivery']}, " . CUSTOMERS[$o['customer']]['email']
        . ($items !== '' ? ", $items" : ''));
    if (empty($i['payment'])) {
        say('  not paid yet');
        return false;
    }
    say("  payment    {$i['payment']['status']}, {$i['payment']['captured']} {$i['payment']['currency']} captured");
    say('  webhooks   ' . (implode('; ', $i['receipts']) ?: 'none'));
    say('  facts      ' . count($i['facts']) . ' (' . implode('; ', $i['facts']) . ')');
    say('  events     ' . count($i['captured_events']) . ' PaymentCaptured');
    foreach ($i['deliveries'] as $d) {
        $error = $d['last_error'] ? ' - ' . preg_replace('/\s+/', ' ', substr((string) $d['last_error'], 0, 220)) : '';
        $next = $d['status'] === 'retry' && $d['next_at'] ? " (next attempt {$d['next_at']} UTC)" : '';
        say("  delivery   {$d['status']} after {$d['attempts']} attempt(s)$next$error");
    }
    $evo = rtrim((string) getenv('EVO_PUBLIC_URL'), '/');
    if ($i['dolibarr_order_id'] === null) {
        say('  Dolibarr   no sales order yet');
        return false;
    }
    $doli = dolibarr('GET', 'orders/' . $i['dolibarr_order_id'])['json'] ?? [];
    $same = dolibarrList('orders', "(t.ref_ext:=:'" . ($doli['ref_ext'] ?? '-') . "')", 10);
    $status = [0 => 'draft', 1 => 'validated', 2 => 'shipment in process', 3 => 'delivered', -1 => 'canceled'][(int) ($doli['statut'] ?? 0)] ?? '?';
    say("  Dolibarr   sales order {$doli['ref']} (#{$i['dolibarr_order_id']}), $status, total " . money($doli['total_ttc'] ?? 0)
        . " EUR incl. VAT, ref_ext {$doli['ref_ext']}; orders with this ref_ext: " . count($same));
    foreach ((array) ($doli['lines'] ?? []) as $line) {
        say(sprintf('    %-12s %-28s x%s  %8s EUR  %s', $line['product_ref'] ?? '-', mb_strimwidth((string) ($line['product_label'] ?? $line['desc'] ?? ''), 0, 28),
            rtrim(rtrim((string) $line['qty'], '0'), '.'), money($line['total_ttc'] ?? 0), ((int) ($line['product_type'] ?? 0)) === 1 ? 'service' : 'product'));
    }
    // Manager URLs carry a per-session _token, so the order is reached by clicks, not a link.
    say("  EVO order  $evo/manager/ > Commerce > Orders > Test orders > #{$o['id']}");
    say('  Dolibarr   ' . rtrim((string) getenv('DOLIBARR_PUBLIC_URL'), '/') . "/commande/card.php?id={$i['dolibarr_order_id']}");
    return true;
}

function payOrder(string $ref, array $spec, bool $wait): bool
{
    step('order', json_encode(['ref' => $ref] + $spec));
    step('pay', $ref);
    step('webhook', $ref);
    if (!$wait) {
        say("Not waiting for the export; check it with: bin/demo.sh status $ref");
        return true;
    }
    $i = settle($ref) ?? inspect($ref);
    return report($i);
}

function nextRef(): string
{
    $n = (int) (state()['next_order'] ?? 2001);
    state(['next_order' => $n + 1]);
    return "DEMO-$n";
}

/** @return array{0: array, 1: bool} the order spec and whether to wait */
function parseOrderOptions(array $args): array
{
    $spec = ['customer' => 'jana', 'delivery' => 'courier', 'items' => [['DEMO-MUG', 1]]];
    $wait = true;
    for ($k = 0; $k < count($args); $k++) {
        switch ($args[$k]) {
            case '--items':
                $spec['items'] = array_map(static function ($pair) {
                    [$sku, $qty] = array_pad(explode(':', trim($pair)), 2, '1');
                    isset(CATALOGUE[strtoupper($sku)]) || fail("unknown SKU $sku; the catalogue has " . implode(', ', array_keys(CATALOGUE)));
                    return [strtoupper($sku), max(1, (int) $qty)];
                }, explode(',', (string) ($args[++$k] ?? '')));
                break;
            case '--delivery':
                $spec['delivery'] = (string) ($args[++$k] ?? '');
                in_array($spec['delivery'], ['courier', 'pickup', 'none'], true) || fail('--delivery is courier, pickup or none');
                break;
            case '--guest':
                $spec['customer'] = 'peter';
                break;
            case '--no-wait':
                $wait = false;
                break;
            default:
                fail("unknown option {$args[$k]}");
        }
    }
    $ships = array_filter($spec['items'], static fn($l) => empty(CATALOGUE[$l[0]]['virtual'])) !== [];
    if (!$ships) {
        $spec['delivery'] = 'none';
    }
    return [$spec, $wait];
}

if ($action === 'step') {
    bootEvo();
    $args = array_slice($argv, 3);
    match ($argv[2] ?? '') {
        'shop' => stepShop(),
        'connections' => stepConnections(),
        'order' => stepOrder($args[0]),
        'pay' => stepPay($args[0]),
        'webhook' => stepWebhook($args[0]),
        'replay' => stepReplay($args[0]),
        'inspect' => stepInspect($args[0]),
        'map' => stepMap($args[0], $args[1]),
        'unmap' => stepUnmap($args[0]),
        'classes' => stepClasses(),
        'order-none' => stepOrderNone($args[0]),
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
        step('shop');
        step('connections');
        $ok = true;
        foreach (SEED_ORDERS as $ref => $spec) {
            say();
            $ok = payOrder($ref, $spec, true) && $ok;
        }
        $ok || fail('a demo order did not reach Dolibarr; see above');
        say();
        say('Seed complete. bin/demo.sh credentials prints the sign-ins; docs/scenarios/ has the walkthroughs.');
        exit(0);

    case 'verify':
        $ok = true;
        foreach (array_keys(state()['orders'] ?? []) as $ref) {
            $i = inspect((string) $ref);
            $exported = $i !== null && report($i);
            $ok = ($exported || !isset(SEED_ORDERS[$ref])) && $ok;
            say();
        }
        $ok || fail('a demo order is not in Dolibarr');
        exit(0);

    case 'order':
        [$spec, $wait] = parseOrderOptions(array_slice($argv, 2));
        payOrder(nextRef(), $spec, $wait);
        exit(0);

    case 'replay':
        $ref = $argv[2] ?? fail('usage: replay ORDER');
        step('replay', $ref);
        sleep(1);
        report(settle($ref, 30) ?? inspect($ref));
        exit(0);

    case 'status':
        $ref = $argv[2] ?? fail('usage: status ORDER');
        $i = inspect($ref) ?? fail("unknown order $ref; known: " . implode(', ', array_keys(state()['orders'] ?? [])));
        report($i);
        exit(0);

    case 'map':
        step('map', $argv[2] ?? fail('usage: map SKU DOLIBARR_REF'), $argv[3] ?? fail('usage: map SKU DOLIBARR_REF'));
        exit(0);

    case 'unmap':
        step('unmap', $argv[2] ?? fail('usage: unmap SKU'));
        exit(0);

    case 'seed-nosc':
    case 'verify-nosc':
        if ($action === 'seed-nosc') {
            dolibarrSetup();
            step('connections');
        }
        step('classes');
        $ref = 'NOSC-9001';
        if ($action === 'seed-nosc') {
            say();
            say('== Payment without a shop');
            step('order-none', $ref);
            step('pay', $ref);
            step('webhook', $ref);
        }
        $i = settle($ref, 60) ?? inspect($ref);
        $d = $i['deliveries'][0] ?? fail('aDolibarr got no delivery of PaymentCaptured');
        say('  payment    ' . ($i['payment']['status'] ?? '?') . ', ' . count($i['captured_events']) . ' PaymentCaptured');
        say("  delivery   {$d['status']} after {$d['attempts']} attempt(s): " . preg_replace('/\s+/', ' ', (string) $d['last_error']));
        say('  EVO manager ' . rtrim((string) getenv('EVO_PUBLIC_URL'), '/') . '/manager/');
        if ($d['status'] !== 'dead' || !str_contains((string) $d['last_error'], 'ORDER_SOURCE_MISSING')) {
            fail('aDolibarr did not stop with ORDER_SOURCE_MISSING');
        }
        say('aDolibarr: no order source -> ORDER_SOURCE_MISSING, delivery dead (redeliver after installing a shop)');
        exit(0);
}

fail('usage: seed.php seed|verify|order|replay|status|map|unmap|seed-nosc|verify-nosc');
