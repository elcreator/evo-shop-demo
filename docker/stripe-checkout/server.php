<?php
/**
 * Local Stripe Checkout mock of the evo-shop-demo stand (php -S router script).
 *
 * - /v1/*        proxies the Stripe API to stripe-mock. A created Checkout Session gets this
 *                service's pay page as its `url`, and the request fields stripe-mock does not echo
 *                (return URLs, metadata, amount, payment method) are stored and merged into the
 *                session on later reads.
 * - /v1/refunds  answered here, as stripe-mock only returns one fixture: a refund of a paid session's
 *                PaymentIntent gets its own `re_` id and is stored. A repeated Idempotency-Key returns
 *                the first answer; GET lists the refunds of a PaymentIntent. After the answer the mock
 *                posts the signed refund.created and charge.refunded. A card refund succeeds at once,
 *                a SEPA refund stays `pending` until "Bank confirms the refund" on the pay page or the
 *                home page posts refund.updated (succeeded).
 * - /pay/{id}    the hosted payment page a customer is redirected to. "Pay" confirms a PaymentIntent
 *                on stripe-mock, signs the webhook Stripe would send with the stand's whsec_ secret,
 *                posts it to aFina and sends the browser to the success URL once the shop answered
 *                200. Otherwise the session keeps the undelivered event (`webhook_ok` false) and the
 *                page offers "Resend webhook" (the same event, signed again, as Stripe's retries).
 *                SEPA Direct Debit is delayed as at Stripe: the session completes unpaid, and a second
 *                button posts the bank's checkout.session.async_payment_succeeded.
 *
 * Test mode only: nothing here talks to Stripe. The secret key is whatever aFinaStripe sends.
 */

declare(strict_types=1);

define('STORE', getenv('STORE_DIR') ?: '/data/sessions');
const API_VERSION = '2026-11-18.endive';
/** Statuses whose amount is no longer refundable on the charge. */
const REFUND_HOLDS = ['pending', 'succeeded', 'requires_action'];

$mock = rtrim((string) (getenv('STRIPE_MOCK_URL') ?: 'http://stripe-mock:12111'), '/');
$public = rtrim((string) (getenv('PUBLIC_URL') ?: 'http://localhost:8624'), '/');
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if (!is_dir(STORE)) {
    mkdir(STORE, 0777, true);
}

if ($path === '/health') {
    echo 'ok';
    return;
}

if ($path === '/v1/refunds' || str_starts_with($path, '/v1/refunds/')) {
    refunds($path, $method);
    return;
}

if (str_starts_with($path, '/v1/')) {
    proxy($mock, $public, $path, $method);
    return;
}

if (preg_match('~^/pay/(cs_[A-Za-z0-9_]+)$~', $path, $m)) {
    $session = load($m[1]) ?? notFound();
    $action = (string) ($_POST['action'] ?? 'pay');
    if ($method === 'POST' && str_starts_with($action, 'refund_')) {
        refundAction($session, $action, (string) ($_POST['refund'] ?? ''));
        return;
    }
    if ($method === 'POST') {
        pay($mock, $session, $action);
        return;
    }
    page($session);
    return;
}

// The stored session with the webhook bodies it sent and its refunds, for the stand's seed (bin/demo.sh replay, status).
if (preg_match('~^/sessions/(cs_[A-Za-z0-9_]+)$~', $path, $m)) {
    $session = load($m[1]) ?? notFound();
    $session['refunds'] = array_map(static fn (array $r) => publicRefund($r) + ['log' => $r['_log'], 'undelivered' => count($r['_pending'])],
        refundsOf((string) ($session['payment_intent'] ?? '')));
    header('Content-Type: application/json');
    echo json_encode($session, JSON_UNESCAPED_SLASHES);
    return;
}

if ($path === '/') {
    home();
    return;
}

notFound();

// ---------------------------------------------------------------------------------------------

function proxy(string $mock, string $public, string $path, string $method): void
{
    $body = file_get_contents('php://input') ?: '';
    $query = $_SERVER['QUERY_STRING'] ?? '';
    $headers = [];
    foreach (['Authorization', 'Idempotency-Key', 'Stripe-Version', 'Stripe-Account', 'Content-Type'] as $name) {
        $key = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
        $value = $_SERVER[$key] ?? ($name === 'Content-Type' ? ($_SERVER['CONTENT_TYPE'] ?? null) : null);
        if ($value !== null && $value !== '') {
            $headers[] = "$name: $value";
        }
    }
    [$status, $response] = http($method, $mock . $path . ($query !== '' ? "?$query" : ''), $headers, $method === 'GET' ? null : $body);

    $json = json_decode($response, true);
    if ($method === 'POST' && $path === '/v1/checkout/sessions' && $status === 200 && is_array($json)) {
        parse_str($body, $params);
        $line = $params['line_items'][0] ?? [];
        $session = [
            'id' => $json['id'],
            'success_url' => (string) ($params['success_url'] ?? ''),
            'cancel_url' => (string) ($params['cancel_url'] ?? ''),
            'client_reference_id' => $params['client_reference_id'] ?? null,
            'metadata' => (array) ($params['metadata'] ?? []),
            'currency' => strtolower((string) ($line['price_data']['currency'] ?? 'eur')),
            'amount_total' => (int) ($line['price_data']['unit_amount'] ?? 0) * (int) ($line['quantity'] ?? 1),
            'name' => (string) ($line['price_data']['product_data']['name'] ?? 'Order'),
            'allowed_payment_method_types' => array_values((array) ($params['allowed_payment_method_types'] ?? ['card'])),
            'status' => 'open',
            'payment_status' => 'unpaid',
            'payment_intent' => null,
            'url' => "$public/pay/{$json['id']}",
        ];
        save($session);
        $json = merge($json, $session);
    } elseif ($method === 'GET' && preg_match('~^/v1/checkout/sessions/(cs_[A-Za-z0-9_]+)$~', $path, $m) && is_array($json)
        && ($session = load($m[1])) !== null) {
        $json = merge($json, $session);
    }

    http_response_code($status ?: 502);
    header('Content-Type: application/json');
    echo is_array($json) ? json_encode($json, JSON_UNESCAPED_SLASHES) : $response;
}

/** stripe-mock answers with fixture values; the stored request fields win. */
function merge(array $json, array $session): array
{
    foreach (['success_url', 'cancel_url', 'client_reference_id', 'metadata', 'currency', 'amount_total',
        'allowed_payment_method_types', 'status', 'payment_status', 'payment_intent', 'url'] as $key) {
        $json[$key] = $session[$key];
    }
    $json['mode'] = 'payment';
    $json['livemode'] = false;
    if ($session['status'] !== 'open') {
        $json['url'] = null;
    }
    return $json;
}

function pay(string $mock, array $session, string $action): void
{
    $sepa = isSepa($session);
    if ($action === 'cancel') {
        redirect($session['cancel_url']);
    }
    if ($action === 'resend' && !delivered($session)) {
        $result = post($session, $session['pending']);
        // Delivered: a card payment, or a paid SEPA debit, returns to the shop; a submitted SEPA debit waits for the bank.
        $result['status'] === 200 && $session['payment_status'] === 'paid' ? redirect($session['success_url']) : page($session, $result);
        return;
    }
    if ($session['status'] === 'open' && $action === 'pay') {
        $key = 'Authorization: Bearer ' . (getenv('STRIPE_MOCK_KEY') ?: 'sk_test_local_mock');
        $form = $sepa
            ? ['type' => 'sepa_debit', 'sepa_debit' => ['iban' => 'DE89370400440532013000'], 'billing_details' => ['name' => 'Demo customer', 'email' => 'customer@example.test']]
            : ['type' => 'card', 'card' => ['number' => '4242424242424242', 'exp_month' => 12, 'exp_year' => (int) date('Y') + 2, 'cvc' => '123']];
        [, $pm] = http('POST', "$mock/v1/payment_methods", [$key], http_build_query($form));
        [, $pi] = http('POST', "$mock/v1/payment_intents", [$key], http_build_query(['amount' => $session['amount_total'],
            'currency' => $session['currency'], 'payment_method' => json_decode($pm, true)['id'] ?? '', 'confirm' => 'true',
            'payment_method_types' => [$sepa ? 'sepa_debit' : 'card']]));
        $session['payment_intent'] = (string) (json_decode($pi, true)['id'] ?? 'pi_local_' . bin2hex(random_bytes(8)));
        $session['status'] = 'complete';
        $session['payment_status'] = $sepa ? 'unpaid' : 'paid';
        $result = post($session, sessionEvent('checkout.session.completed', $session));
        $result['status'] === 200 && !$sepa ? redirect($session['success_url']) : page($session, $result);
        return;
    }
    if ($sepa && $action === 'confirm' && $session['payment_status'] === 'unpaid' && delivered($session)) {
        $session['payment_status'] = 'paid';
        $result = post($session, sessionEvent('checkout.session.async_payment_succeeded', $session));
        $result['status'] === 200 ? redirect($session['success_url']) : page($session, $result);
        return;
    }
    // Back to the shop only when it has the event; until then the page offers the resend.
    delivered($session) && $session['payment_status'] === 'paid' ? redirect($session['success_url']) : page($session);
}

function isSepa(array $session): bool
{
    return in_array('sepa_debit', $session['allowed_payment_method_types'], true);
}

/** Sessions stored before `webhook_ok` existed count as delivered. */
function delivered(array $session): bool
{
    return ($session['webhook_ok'] ?? true) === true;
}

/** @return array{type: string, body: string} a Stripe event about $object */
function event(string $type, array $object): array
{
    $event = ['id' => 'evt_local_' . bin2hex(random_bytes(12)), 'object' => 'event', 'api_version' => API_VERSION,
        'type' => $type, 'livemode' => false, 'created' => time(), 'data' => ['object' => $object]];
    return ['type' => $type, 'body' => json_encode($event, JSON_UNESCAPED_SLASHES)];
}

/** @return array{type: string, body: string} the event Stripe would send for the session's current state */
function sessionEvent(string $type, array $session): array
{
    return event($type, ['id' => $session['id'], 'object' => 'checkout.session', 'mode' => 'payment',
        'status' => $session['status'], 'payment_status' => $session['payment_status'], 'payment_intent' => $session['payment_intent'],
        'amount_total' => $session['amount_total'], 'currency' => $session['currency'],
        'allowed_payment_method_types' => $session['allowed_payment_method_types'],
        'client_reference_id' => $session['client_reference_id'], 'metadata' => $session['metadata']]);
}

/**
 * Signs an event with the stand's webhook secret and posts it to aFina's webhook URL of the Stripe connection.
 *
 * @param array{type: string, body: string} $event
 * @return array{event: string, status: int, response: string, body: string}
 */
function deliver(array $event): array
{
    $state = json_decode((string) @file_get_contents('/evo-custom/demo-seed.json'), true) ?: [];
    $connection = $state['connections']['stripe']['public_id'] ?? '';
    $secret = trim((string) @file_get_contents('/run/secrets/stripe_webhook_secret'));
    $t = time();
    $signature = hash_hmac('sha256', "$t.{$event['body']}", $secret);
    $url = rtrim((string) (getenv('WEBHOOK_BASE') ?: 'http://evo'), '/') . '/afina/finance/webhooks/' . $connection;
    [$status, $response] = http('POST', $url, ['Content-Type: application/json', "Stripe-Signature: t=$t,v1=$signature"], $event['body']);
    return ['event' => $event['type'], 'status' => $status, 'response' => substr($response, 0, 300), 'body' => $event['body']];
}

/**
 * Posts a session event, logs the answer and saves the session: delivered on HTTP 200, otherwise
 * kept as `pending` for the resend.
 *
 * @param array{type: string, body: string} $event
 * @return array{event: string, status: int, response: string, body: string}
 */
function post(array &$session, array $event): array
{
    $result = deliver($event);
    $session['log'][] = $result;
    $session['webhook_ok'] = $result['status'] === 200;
    $session['pending'] = $result['status'] === 200 ? null : $event;
    save($session);
    return $result;
}

// ------------------------------------------------------------------------------------ refunds

/** POST /v1/refunds, GET /v1/refunds?payment_intent=..., GET /v1/refunds/{id} */
function refunds(string $path, string $method): void
{
    if (!preg_match('~^Bearer [sr]k_test_~', (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? ''))) {
        stripeError(401, null, 'Invalid API Key provided: the local mock accepts test keys only.');
    }
    if ($method === 'POST' && $path === '/v1/refunds') {
        createRefund((string) (file_get_contents('php://input') ?: ''), trim((string) ($_SERVER['HTTP_IDEMPOTENCY_KEY'] ?? '')));
        return;
    }
    if ($method === 'GET' && $path === '/v1/refunds') {
        listRefunds($_GET);
        return;
    }
    if ($method === 'GET' && preg_match('~^/v1/refunds/(re_[A-Za-z0-9_]+)$~', $path, $m)) {
        $refund = loadRefund($m[1]) ?? stripeError(404, 'resource_missing', "No such refund: '{$m[1]}'", 'id');
        reply(200, publicRefund($refund));
        return;
    }
    stripeError(404, null, "Unrecognized request URL ($method: $path).");
}

/**
 * Refunds (part of) a paid session's PaymentIntent. The idempotency record and the refund are written
 * under one lock, so a request repeated with the same key, also concurrently, gets the first answer and
 * no second refund. The webhooks go out after the answer, as at Stripe; the refund's hooks lock is taken
 * before the refund is visible, so the bank cannot confirm it while they are on their way.
 */
function createRefund(string $body, string $key): void
{
    $lock = fopen(STORE . '/.refunds.lock', 'c');
    flock($lock, LOCK_EX);
    $idempotency = $key !== '' ? STORE . '/idem_' . hash('sha256', $key) . '.json' : null;
    if ($idempotency !== null && is_file($idempotency)) {
        $first = json_decode((string) file_get_contents($idempotency), true);
        flock($lock, LOCK_UN);
        if (!hash_equals($first['request'], hash('sha256', $body))) {
            stripeError(400, null, "Keys for idempotent requests can only be used with the same parameters they were first used with. Try using a key other than '$key' if you meant to execute a different request.",
                null, 'idempotency_error');
        }
        // Stripe replays the first response as it was, not the refund as it is now (records of older mocks lack it).
        reply(200, $first['response'] ?? publicRefund(loadRefund($first['refund']) ?? notFound()), ['Idempotent-Replayed: true', "Idempotency-Key: $key"]);
        return;
    }

    parse_str($body, $params);
    $intent = (string) ($params['payment_intent'] ?? '');
    $intent !== '' || unlockAnd($lock, static fn () => stripeError(400, 'parameter_missing', 'Missing required param: payment_intent.', 'payment_intent'));
    $session = sessionByIntent($intent)
        ?? unlockAnd($lock, static fn () => stripeError(400, 'resource_missing', "No such payment_intent: '$intent'", 'payment_intent'));
    $charge = chargeId($intent);
    $session['payment_status'] === 'paid'
        || unlockAnd($lock, static fn () => stripeError(400, 'charge_not_refundable', "Charge $charge has not succeeded yet and cannot be refunded."));
    $left = $session['amount_total'] - refundedOf($intent);
    $left > 0 || unlockAnd($lock, static fn () => stripeError(400, 'charge_already_refunded', "Charge $charge has already been refunded."));
    $amount = isset($params['amount']) ? (string) $params['amount'] : (string) $left;
    ctype_digit($amount) && (int) $amount > 0
        || unlockAnd($lock, static fn () => stripeError(400, 'parameter_invalid_integer', 'Invalid positive integer', 'amount'));
    (int) $amount <= $left || unlockAnd($lock, static fn () => stripeError(400, 'amount_too_large',
        sprintf('Refund amount (%.2f) is greater than unrefunded amount on charge (%.2f)', (int) $amount / 100, $left / 100), 'amount'));

    $refund = [
        'id' => 're_local_' . bin2hex(random_bytes(12)),
        'object' => 'refund',
        'amount' => (int) $amount,
        'balance_transaction' => null,
        'charge' => $charge,
        'created' => time(),
        'currency' => $session['currency'],
        'metadata' => (array) ($params['metadata'] ?? []),
        'payment_intent' => $intent,
        'reason' => isset($params['reason']) ? (string) $params['reason'] : null,
        // SEPA Direct Debit refunds take days at Stripe; card refunds succeed at once.
        'status' => isSepa($session) ? 'pending' : 'succeeded',
        '_session' => $session['id'],
        '_seq' => hrtime(true),
        '_log' => [],
        '_pending' => [],
    ];
    $hooks = hooksLock($refund['id']);
    saveRefund($refund);
    if ($idempotency !== null) {
        file_put_contents($idempotency, json_encode(['request' => hash('sha256', $body), 'refund' => $refund['id'], 'response' => publicRefund($refund)]));
    }
    flock($lock, LOCK_UN);

    reply(200, publicRefund($refund), $key !== '' ? ["Idempotency-Key: $key"] : []);
    deliverRefund($refund['id'], ['refund.created', 'charge.refunded']);
    flock($hooks, LOCK_UN);
}

/** @param array<string, mixed> $query payment_intent, limit (1-100, default 10), starting_after */
function listRefunds(array $query): void
{
    $intent = isset($query['payment_intent']) ? (string) $query['payment_intent'] : null;
    $limit = max(1, min(100, (int) ($query['limit'] ?? 10)));
    $all = $intent !== null ? refundsOf($intent) : allRefunds();
    if (isset($query['starting_after'])) {
        $at = array_search((string) $query['starting_after'], array_column($all, 'id'), true);
        $all = $at === false ? [] : array_slice($all, $at + 1);
    }
    reply(200, ['object' => 'list', 'data' => array_map('publicRefund', array_slice($all, 0, $limit)),
        'has_more' => count($all) > $limit, 'url' => '/v1/refunds']);
}

/** Buttons of the pay page and the home page: the bank confirms a pending SEPA refund, or its webhooks go out again. */
function refundAction(array $session, string $action, string $id): void
{
    if ((loadRefund($id)['_session'] ?? null) !== $session['id']) {
        notFound();
    }
    // Waits for webhooks of this refund still on their way (the first ones go out after the API answer).
    $hooks = hooksLock($id); // held until the script ends
    $refund = loadRefund($id);
    if ($action === 'refund_resend' && $refund['_pending'] !== []) {
        page($session, resendRefund($id));
        return;
    }
    // As for the debit itself: no confirmation before the shop has the earlier events of this refund.
    if ($action === 'refund_confirm' && $refund['status'] === 'pending' && $refund['_pending'] === []) {
        updateRefund($id, static function (array $r): array {
            $r['status'] = 'succeeded';
            return $r;
        });
        page($session, deliverRefund($id, ['refund.updated']));
        return;
    }
    page($session);
}

/**
 * Posts events about one refund in order and keeps every answer on the refund record (never on the
 * session, whose log is the payment's). An event the shop did not take, and every event after it,
 * waits for "Resend refund webhooks".
 *
 * @param list<string> $types
 * @return array{event: string, status: int, response: string, body: string}|null the last answer
 */
function deliverRefund(string $id, array $types): ?array
{
    $last = null;
    foreach ($types as $type) {
        $refund = loadRefund($id);
        $event = event($type, $type === 'charge.refunded' ? chargeObject($refund) : publicRefund($refund));
        if ($refund['_pending'] !== []) {
            updateRefund($id, static fn (array $r) => ['_pending' => [...$r['_pending'], $event]] + $r);
            continue;
        }
        $last = deliver($event);
        $result = $last;
        updateRefund($id, static fn (array $r) => ['_log' => [...$r['_log'], $result],
            '_pending' => $result['status'] === 200 ? [] : [$event]] + $r);
    }
    return $last;
}

/** @return array{event: string, status: int, response: string, body: string}|null */
function resendRefund(string $id): ?array
{
    $last = null;
    foreach (loadRefund($id)['_pending'] as $event) {
        $last = deliver($event);
        $result = $last;
        updateRefund($id, static fn (array $r) => ['_log' => [...$r['_log'], $result],
            '_pending' => $result['status'] === 200 ? array_slice($r['_pending'], 1) : $r['_pending']] + $r);
        if ($last['status'] !== 200) {
            break;
        }
    }
    return $last;
}

/** The Charge of a refunded PaymentIntent, as charge.refunded carries it (without the refunds list, as Stripe sends it by default). */
function chargeObject(array $refund): array
{
    $session = load($refund['_session']) ?? [];
    $refunded = refundedOf($refund['payment_intent']);
    return ['id' => $refund['charge'], 'object' => 'charge', 'amount' => $session['amount_total'] ?? 0,
        'amount_captured' => $session['amount_total'] ?? 0, 'amount_refunded' => $refunded, 'captured' => true, 'paid' => true,
        'refunded' => $refunded >= ($session['amount_total'] ?? 0), 'status' => 'succeeded', 'currency' => $refund['currency'],
        'payment_intent' => $refund['payment_intent'], 'livemode' => false,
        // Stripe copies the PaymentIntent's metadata (from Checkout) onto its Charge.
        'metadata' => (object) ($session['metadata'] ?? [])];
}

function publicRefund(array $refund): array
{
    $refund = array_filter($refund, static fn ($key) => !str_starts_with((string) $key, '_'), ARRAY_FILTER_USE_KEY);
    $refund['metadata'] = (object) $refund['metadata'];
    return $refund;
}

function chargeId(string $intent): string
{
    return 'ch_local_' . substr(hash('sha256', $intent), 0, 24);
}

function sessionByIntent(string $intent): ?array
{
    foreach (glob(STORE . '/cs_*.json') ?: [] as $file) {
        $session = json_decode((string) file_get_contents($file), true);
        if (is_array($session) && ($session['payment_intent'] ?? null) === $intent) {
            return $session;
        }
    }
    return null;
}

/** @return list<array> every stored refund, newest first */
function allRefunds(): array
{
    $refunds = array_values(array_filter(array_map(static fn ($f) => json_decode((string) file_get_contents($f), true),
        glob(STORE . '/re_*.json') ?: []), 'is_array'));
    usort($refunds, static fn ($a, $b) => $b['_seq'] <=> $a['_seq']);
    return $refunds;
}

/** @return list<array> the refunds of a PaymentIntent, newest first */
function refundsOf(string $intent): array
{
    return $intent === '' ? [] : array_values(array_filter(allRefunds(), static fn ($r) => $r['payment_intent'] === $intent));
}

/** Minor units already given back or on their way back. */
function refundedOf(string $intent): int
{
    return array_sum(array_map(static fn ($r) => in_array($r['status'], REFUND_HOLDS, true) ? $r['amount'] : 0, refundsOf($intent)));
}

function loadRefund(string $id): ?array
{
    $file = STORE . "/$id.json";
    return preg_match('~^re_[A-Za-z0-9_]+$~', $id) && is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
}

function saveRefund(array $refund): void
{
    file_put_contents(STORE . "/{$refund['id']}.json", json_encode($refund, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

/** Read, change and write one refund under the refunds lock (the webhooks of a refund and its buttons may overlap). */
function updateRefund(string $id, callable $change): void
{
    $lock = fopen(STORE . '/.refunds.lock', 'c');
    flock($lock, LOCK_EX);
    saveRefund($change(loadRefund($id)));
    flock($lock, LOCK_UN);
}

/**
 * One refund's webhooks go out one delivery at a time, in order: the first ones after the API answer,
 * then a confirmation or a resend.
 *
 * @return resource
 */
function hooksLock(string $id)
{
    $lock = fopen(STORE . "/$id.lock", 'c');
    flock($lock, LOCK_EX);
    return $lock;
}

/** @param resource $lock */
function unlockAnd($lock, callable $then): never
{
    flock($lock, LOCK_UN);
    $then();
    exit;
}

/** A Stripe API error body: https://docs.stripe.com/api/errors */
function stripeError(int $status, ?string $code, string $message, ?string $param = null, string $type = 'invalid_request_error'): never
{
    reply($status, ['error' => array_filter(['type' => $type, 'code' => $code, 'message' => $message, 'param' => $param],
        static fn ($v) => $v !== null)]);
    exit;
}

/** A complete JSON answer, flushed, so the client is done before the mock goes on (with the webhooks). */
function reply(int $status, array $json, array $headers = []): void
{
    $body = json_encode($json, JSON_UNESCAPED_SLASHES);
    ignore_user_abort(true);
    http_response_code($status);
    header('Content-Type: application/json');
    header('Content-Length: ' . strlen($body));
    header('Connection: close');
    header('Stripe-Version: ' . API_VERSION);
    foreach ($headers as $header) {
        header($header);
    }
    echo $body;
    // php.ini-development's output_buffering would hold the answer until the script ends.
    while (ob_get_level() > 0) {
        ob_end_flush();
    }
    flush();
}

// -------------------------------------------------------------------------------------- pages

function page(array $session, ?array $result = null): void
{
    $sepa = isSepa($session);
    $amount = euros($session['amount_total'], $session['currency']);
    $h = 'h';
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo head('Pay ' . $amount . ' - Stripe Checkout (local mock)')
        . '<main class="box"><div class="mock">Stripe Checkout &middot; local mock</div>'
        . '<p class="note">' . $h($session['name']) . '</p><h1>' . $h($amount) . '</h1>';
    if ($session['status'] === 'open') {
        echo $sepa
            ? '<p>SEPA Direct Debit</p><div class="field">IBAN DE89 3704 0044 0532 0130 00</div><div class="field">Demo customer</div>'
            : '<p>Card</p><div class="field">4242 4242 4242 4242</div><div class="field">12 / ' . ((int) date('y') + 2) . ' &nbsp; CVC 123</div>';
        echo '<form method="post"><input type="hidden" name="action" value="pay"><button id="pay">Pay ' . $h($amount) . '</button></form>'
            . '<form method="post"><input type="hidden" name="action" value="cancel"><button class="secondary" id="cancel">Cancel and return to the shop</button></form>';
    } elseif (!delivered($session)) {
        $last = end($session['log']) ?: ['status' => 0];
        echo '<div class="status error" id="undelivered">The shop has not confirmed the webhook ' . $h($session['pending']['type'] ?? '')
            . ' (last answer HTTP ' . $h($last['status']) . '). Stripe would retry it; send it again once the shop is reachable.</div>'
            . '<form method="post"><input type="hidden" name="action" value="resend"><button id="resend">Resend webhook</button></form>';
    } elseif ($sepa && $session['payment_status'] === 'unpaid') {
        echo '<div class="status" id="pending">Mandate accepted. The debit is processing; at Stripe this takes several business days.</div>'
            . '<form method="post"><input type="hidden" name="action" value="confirm"><button id="confirm">Bank confirms the debit (send async_payment_succeeded)</button></form>';
    } else {
        echo '<div class="status">Paid.</div><p><a href="' . $h($session['success_url']) . '">Back to the shop</a></p>';
    }
    $refunds = refundsOf((string) ($session['payment_intent'] ?? ''));
    if ($refunds !== []) {
        echo '<h2 id="refunds">Refunds</h2>' . implode('', array_map('refundRow', $refunds));
    }
    if ($result !== null) {
        echo '<p class="note">Webhook ' . $h($result['event']) . ' signed and posted to the shop: HTTP ' . $h($result['status']) . '</p>';
    }
    echo '<p class="note">Nothing here is real: stripe-mock stands in for the Stripe API, and this page signs the webhook with the stand\'s own test secret.</p></main></body></html>';
}

/** The home page: what the mock is, and every refund with its buttons (a pending SEPA refund waits here for the bank). */
function home(): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $refunds = allRefunds();
    echo head('Stripe Checkout (local mock)') . '<main class="box wide"><div class="mock">Stripe Checkout &middot; local mock</div>'
        . '<p>Local Stripe Checkout mock of evo-shop-demo. Payments are opened by the shop and land on /pay/&lt;session id&gt;.</p>'
        . '<h2 id="refunds">Refunds</h2>'
        . ($refunds === [] ? '<p class="note">No refund yet. Refunds are started from the order screen of the shop manager.</p>'
            : implode('', array_map(static fn ($r) => refundRow($r, true), $refunds)))
        . '</main></body></html>';
}

function refundRow(array $refund, bool $withSession = false): string
{
    $h = 'h';
    $id = $h($refund['id']);
    $form = static fn (string $action, string $label, string $buttonId) => '<form method="post" action="/pay/' . $h($refund['_session'])
        . '"><input type="hidden" name="action" value="' . $action . '"><input type="hidden" name="refund" value="' . $id . '">'
        . '<button id="' . $buttonId . '-' . $id . '">' . $label . '</button></form>';
    $html = '<div class="refund" data-refund="' . $id . '"><p><strong>' . $h(euros($refund['amount'], $refund['currency'])) . '</strong> '
        . '<span class="badge ' . $h($refund['status']) . '">' . $h($refund['status']) . '</span><br><code>' . $id . '</code>'
        . ($withSession ? ' &middot; <a href="/pay/' . $h($refund['_session']) . '">' . $h($refund['payment_intent']) . '</a>' : '') . '</p>';
    if ($refund['_pending'] !== []) {
        $last = end($refund['_log']) ?: ['status' => 0];
        $html .= '<div class="status error">The shop has not confirmed ' . $h(json_decode($refund['_pending'][0]['body'], true)['type'] ?? '')
            . ' (last answer HTTP ' . $h($last['status']) . ').</div>' . $form('refund_resend', 'Resend refund webhooks', 'resend-refund');
    } elseif ($refund['status'] === 'pending') {
        $html .= '<div class="status">The SEPA refund is processing; at Stripe the bank takes several business days.</div>'
            . $form('refund_confirm', 'Bank confirms the refund (send refund.updated)', 'confirm-refund');
    }
    return $html . '</div>';
}

function head(string $title): string
{
    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . h($title) . '</title><style>'
        . 'body{font:16px/1.5 system-ui,sans-serif;background:#f6f9fc;color:#1a1f36;margin:0;display:grid;place-items:center;min-height:100vh}'
        . '.box{background:#fff;border-radius:12px;box-shadow:0 8px 30px rgba(50,50,93,.12);padding:32px;width:min(420px,92vw);margin:24px 0}'
        . '.box.wide{width:min(640px,92vw)}'
        . '.mock{font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:#635bff;font-weight:600}'
        . 'h1{font-size:28px;margin:.2em 0}h2{font-size:18px;margin:1.4em 0 .4em}.field{border:1px solid #e3e8ee;border-radius:6px;padding:10px 12px;margin:8px 0;color:#425466;font-family:ui-monospace,monospace}'
        . 'button{width:100%;padding:12px;border:0;border-radius:6px;background:#635bff;color:#fff;font-size:16px;font-weight:600;cursor:pointer;margin-top:12px}'
        . 'button.secondary{background:#e3e8ee;color:#1a1f36}.note{font-size:13px;color:#697386}.status{background:#f0f4ff;border-radius:6px;padding:10px;margin-top:12px}'
        . '.status.error{background:#fff4f4;color:#a1131a}.refund{border-top:1px solid #e3e8ee;padding:8px 0}code{font-size:13px}'
        . '.badge{font-size:12px;border-radius:4px;padding:1px 6px;background:#e3e8ee}.badge.succeeded{background:#d7f7c2;color:#05690d}.badge.pending{background:#fcedb9;color:#a82c00}'
        . '</style></head><body>';
}

function h(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES);
}

function euros(int $minor, string $currency): string
{
    return number_format($minor / 100, 2, '.', ' ') . ' ' . strtoupper($currency);
}

// ------------------------------------------------------------------------------------ storage

/** @return array{0: int, 1: string} */
function http(string $method, string $url, array $headers, ?string $body): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => $headers, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5]);
    if ($body !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    }
    $response = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    return [$status, $response === false ? '' : (string) $response];
}

function load(string $id): ?array
{
    $file = STORE . "/$id.json";
    return is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
}

function save(array $session): void
{
    file_put_contents(STORE . "/{$session['id']}.json", json_encode($session, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function redirect(string $url): never
{
    header('Location: ' . ($url !== '' ? $url : '/'), true, 303);
    exit;
}

function notFound(): never
{
    http_response_code(404);
    echo 'Not found';
    exit;
}
