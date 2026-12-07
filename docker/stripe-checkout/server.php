<?php
/**
 * Local Stripe Checkout mock of the evo-shop-demo stand (php -S router script).
 *
 * - /v1/*        proxies the Stripe API to stripe-mock. A created Checkout Session gets this
 *                service's pay page as its `url`, and the request fields stripe-mock does not echo
 *                (return URLs, metadata, amount, payment method) are stored and merged into the
 *                session on later reads.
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

if (str_starts_with($path, '/v1/')) {
    proxy($mock, $public, $path, $method);
    return;
}

if (preg_match('~^/pay/(cs_[A-Za-z0-9_]+)$~', $path, $m)) {
    $session = load($m[1]) ?? notFound();
    if ($method === 'POST') {
        pay($mock, $session, (string) ($_POST['action'] ?? 'pay'));
        return;
    }
    page($session);
    return;
}

// The stored session with the webhook bodies it sent, for the stand's seed (bin/demo.sh replay, status).
if (preg_match('~^/sessions/(cs_[A-Za-z0-9_]+)$~', $path, $m)) {
    header('Content-Type: application/json');
    echo json_encode(load($m[1]) ?? notFound(), JSON_UNESCAPED_SLASHES);
    return;
}

if ($path === '/') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><title>Stripe Checkout (local mock)</title><p>Local Stripe Checkout mock of evo-shop-demo. '
        . 'Payments are opened by the shop and land on /pay/&lt;session id&gt;.</p>';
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
    $sepa = in_array('sepa_debit', $session['allowed_payment_method_types'], true);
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
        $result = post($session, event('checkout.session.completed', $session));
        $result['status'] === 200 && !$sepa ? redirect($session['success_url']) : page($session, $result);
        return;
    }
    if ($sepa && $action === 'confirm' && $session['payment_status'] === 'unpaid' && delivered($session)) {
        $session['payment_status'] = 'paid';
        $result = post($session, event('checkout.session.async_payment_succeeded', $session));
        $result['status'] === 200 ? redirect($session['success_url']) : page($session, $result);
        return;
    }
    // Back to the shop only when it has the event; until then the page offers the resend.
    delivered($session) && $session['payment_status'] === 'paid' ? redirect($session['success_url']) : page($session);
}

/** Sessions stored before `webhook_ok` existed count as delivered. */
function delivered(array $session): bool
{
    return ($session['webhook_ok'] ?? true) === true;
}

/** @return array{type: string, body: string} the event Stripe would send for the session's current state */
function event(string $type, array $session): array
{
    $event = ['id' => 'evt_local_' . bin2hex(random_bytes(12)), 'object' => 'event', 'api_version' => API_VERSION,
        'type' => $type, 'livemode' => false, 'created' => time(),
        'data' => ['object' => ['id' => $session['id'], 'object' => 'checkout.session', 'mode' => 'payment',
            'status' => $session['status'], 'payment_status' => $session['payment_status'], 'payment_intent' => $session['payment_intent'],
            'amount_total' => $session['amount_total'], 'currency' => $session['currency'],
            'allowed_payment_method_types' => $session['allowed_payment_method_types'],
            'client_reference_id' => $session['client_reference_id'], 'metadata' => $session['metadata']]]];
    return ['type' => $type, 'body' => json_encode($event, JSON_UNESCAPED_SLASHES)];
}

/**
 * Signs and posts the event to aFina, logs the answer and saves the session: delivered on HTTP 200,
 * otherwise kept as `pending` for the resend.
 *
 * @param array{type: string, body: string} $event
 * @return array{event: string, status: int, response: string, body: string}
 */
function post(array &$session, array $event): array
{
    $state = json_decode((string) @file_get_contents('/evo-custom/demo-seed.json'), true) ?: [];
    $connection = $state['connections']['stripe']['public_id'] ?? '';
    $secret = trim((string) @file_get_contents('/run/secrets/stripe_webhook_secret'));
    $t = time();
    $signature = hash_hmac('sha256', "$t.{$event['body']}", $secret);
    $url = rtrim((string) (getenv('WEBHOOK_BASE') ?: 'http://evo'), '/') . '/afina/finance/webhooks/' . $connection;
    [$status, $response] = http('POST', $url, ['Content-Type: application/json', "Stripe-Signature: t=$t,v1=$signature"], $event['body']);
    $result = ['event' => $event['type'], 'status' => $status, 'response' => substr($response, 0, 300), 'body' => $event['body']];
    $session['log'][] = $result;
    $session['webhook_ok'] = $status === 200;
    $session['pending'] = $status === 200 ? null : $event;
    save($session);
    return $result;
}

function page(array $session, ?array $result = null): void
{
    $sepa = in_array('sepa_debit', $session['allowed_payment_method_types'], true);
    $amount = number_format($session['amount_total'] / 100, 2, '.', ' ') . ' ' . strtoupper($session['currency']);
    $h = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>Pay ' . $h($amount) . ' - Stripe Checkout (local mock)</title><style>'
        . 'body{font:16px/1.5 system-ui,sans-serif;background:#f6f9fc;color:#1a1f36;margin:0;display:grid;place-items:center;min-height:100vh}'
        . '.box{background:#fff;border-radius:12px;box-shadow:0 8px 30px rgba(50,50,93,.12);padding:32px;width:min(420px,92vw)}'
        . '.mock{font-size:12px;letter-spacing:.06em;text-transform:uppercase;color:#635bff;font-weight:600}'
        . 'h1{font-size:28px;margin:.2em 0}.field{border:1px solid #e3e8ee;border-radius:6px;padding:10px 12px;margin:8px 0;color:#425466;font-family:ui-monospace,monospace}'
        . 'button{width:100%;padding:12px;border:0;border-radius:6px;background:#635bff;color:#fff;font-size:16px;font-weight:600;cursor:pointer;margin-top:12px}'
        . 'button.secondary{background:#e3e8ee;color:#1a1f36}.note{font-size:13px;color:#697386}.status{background:#f0f4ff;border-radius:6px;padding:10px;margin-top:12px}'
        . '.status.error{background:#fff4f4;color:#a1131a}'
        . '</style></head><body><main class="box">'
        . '<div class="mock">Stripe Checkout &middot; local mock</div>'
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
    if ($result !== null) {
        echo '<p class="note">Webhook ' . $h($result['event']) . ' signed and posted to the shop: HTTP ' . $h($result['status']) . '</p>';
    }
    echo '<p class="note">Nothing here is real: stripe-mock stands in for the Stripe API, and this page signs the webhook with the stand\'s own test secret.</p></main></body></html>';
}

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
