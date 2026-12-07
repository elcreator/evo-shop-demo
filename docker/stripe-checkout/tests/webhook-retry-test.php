<?php
/**
 * The Checkout mock keeps an undelivered webhook: while aFina answers 503 the customer stays on the pay
 * page with "Resend webhook", and the resend (same event) brings the customer back to the shop.
 *
 *   php docker/stripe-checkout/tests/webhook-retry-test.php      (PHP 8.3+ with curl; no Docker)
 */

declare(strict_types=1);

$work = sys_get_temp_dir() . '/checkout-mock-test-' . bin2hex(random_bytes(4));
mkdir("$work/store", 0777, true);
mkdir("$work/stub", 0777, true);
$stubPort = freePort();
$mockPort = freePort();
$servers = [
    serve($stubPort, __DIR__ . '/stub.php', ['STUB_DIR' => "$work/stub"]),
    serve($mockPort, dirname(__DIR__) . '/server.php', ['STORE_DIR' => "$work/store", 'STRIPE_MOCK_URL' => "http://127.0.0.1:$stubPort",
        'WEBHOOK_BASE' => "http://127.0.0.1:$stubPort", 'PUBLIC_URL' => "http://127.0.0.1:$mockPort"]),
];
register_shutdown_function(static function () use ($servers, $work): void {
    foreach ($servers as $process) {
        proc_terminate($process);
    }
    exec(PHP_OS_FAMILY === 'Windows' ? 'rmdir /s /q ' . escapeshellarg($work) : 'rm -rf ' . escapeshellarg($work));
});
waitFor($stubPort);
waitFor($mockPort);

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

function session(string $id, bool $sepa): void
{
    global $work;
    file_put_contents("$work/store/$id.json", json_encode(['id' => $id, 'success_url' => 'http://shop.test/thank-you/?order=1',
        'cancel_url' => 'http://shop.test/checkout/', 'client_reference_id' => 'p1', 'metadata' => ['afina_payment_id' => 'p1'],
        'currency' => 'eur', 'amount_total' => 1290, 'name' => 'Order', 'allowed_payment_method_types' => [$sepa ? 'sepa_debit' : 'card'],
        'status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null, 'url' => '']));
}

function stored(string $id): array
{
    global $work;
    return json_decode((string) file_get_contents("$work/store/$id.json"), true);
}

function aFinaAnswers(int $status): void
{
    global $work;
    file_put_contents("$work/stub/status", (string) $status);
}

/** @return list<array> the webhook events aFina received */
function hooks(): array
{
    global $work;
    return array_map(static fn($l) => json_decode($l, true), array_values(array_filter(explode("\n", (string) @file_get_contents("$work/stub/hooks")))));
}

/** @return array{0: int, 1: string, 2: string} status, Location, body */
function request(string $method, string $path, array $form = []): array
{
    global $mockPort;
    $ch = curl_init("http://127.0.0.1:$mockPort$path");
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20]
        + ($method === 'POST' ? [CURLOPT_POSTFIELDS => http_build_query($form)] : []));
    $response = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    preg_match('~^Location:\s*(\S+)~mi', substr($response, 0, $size), $m);
    return [$status, $m[1] ?? '', substr($response, $size)];
}

echo "Card, aFina answers 503:\n";
session('cs_card', false);
aFinaAnswers(503);
[$status, $location, $body] = request('POST', '/pay/cs_card', ['action' => 'pay']);
check($status === 200 && $location === '', "pay stays on the mock (HTTP $status" . ($location ? ", Location $location" : '') . ')');
check(str_contains($body, 'Resend webhook'), 'the page offers "Resend webhook"');
check(stored('cs_card')['webhook_ok'] === false && stored('cs_card')['payment_status'] === 'paid', 'the session is paid with webhook_ok false');
[$status, $location, $body] = request('GET', '/pay/cs_card');
check($status === 200 && str_contains($body, 'Resend webhook'), 'coming back to the page still offers the resend');
[$status, $location] = request('POST', '/pay/cs_card', ['action' => 'pay']);
check($location === '' && count(hooks()) === 1, 'pressing Pay again neither pays twice nor returns to the shop');
[$status, $location] = request('POST', '/pay/cs_card', ['action' => 'resend']);
check($status === 200 && $location === '' && count(hooks()) === 2, 'a resend while aFina still answers 503 stays on the mock');
aFinaAnswers(200);
[$status, $location] = request('POST', '/pay/cs_card', ['action' => 'resend']);
check($status === 303 && $location === 'http://shop.test/thank-you/?order=1', "the resend after aFina is back returns to the shop (HTTP $status)");
$hooks = hooks();
check(count($hooks) === 3 && count(array_unique(array_column($hooks, 'id'))) === 1 && $hooks[2]['type'] === 'checkout.session.completed',
    'all three posts carried the same checkout.session.completed event');
check(stored('cs_card')['webhook_ok'] === true && stored('cs_card')['pending'] === null, 'the session is delivered');
[$status, $location] = request('POST', '/pay/cs_card', ['action' => 'pay']);
check($status === 303 && count(hooks()) === 3, 'a delivered session sends the customer back without posting again');

echo "SEPA, both webhooks first answered 503:\n";
@unlink("$work/stub/hooks");
session('cs_sepa', true);
aFinaAnswers(503);
[, $location, $body] = request('POST', '/pay/cs_sepa', ['action' => 'pay']);
check($location === '' && str_contains($body, 'Resend webhook') && !str_contains($body, 'id="confirm"'), 'no bank confirmation before the shop has the completed event');
[, $location, $body] = request('POST', '/pay/cs_sepa', ['action' => 'confirm']);
check($location === '' && count(hooks()) === 1, 'confirm is refused while the completed event is undelivered');
aFinaAnswers(200);
[$status, $location, $body] = request('POST', '/pay/cs_sepa', ['action' => 'resend']);
check($status === 200 && $location === '' && str_contains($body, 'id="confirm"'), 'after the resend the debit waits for the bank');
aFinaAnswers(503);
[, $location, $body] = request('POST', '/pay/cs_sepa', ['action' => 'confirm']);
check($location === '' && str_contains($body, 'Resend webhook') && stored('cs_sepa')['pending']['type'] === 'checkout.session.async_payment_succeeded',
    'async_payment_succeeded answered 503: kept for the resend');
aFinaAnswers(200);
[$status, $location] = request('POST', '/pay/cs_sepa', ['action' => 'resend']);
check($status === 303 && $location === 'http://shop.test/thank-you/?order=1', 'its resend returns to the shop');
$types = array_column(hooks(), 'type');
check($types === ['checkout.session.completed', 'checkout.session.completed', 'checkout.session.async_payment_succeeded',
    'checkout.session.async_payment_succeeded'], 'events in order: ' . implode(', ', $types));

echo $failures === 0 ? "All checks passed.\n" : "$failures check(s) failed.\n";
exit($failures === 0 ? 0 : 1);

function freePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) stream_socket_get_name($socket, false), strrpos((string) stream_socket_get_name($socket, false), ':') + 1);
    fclose($socket);
    return $port;
}

/** @return resource */
function serve(int $port, string $router, array $env)
{
    $process = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $router], [0 => ['pipe', 'r'], 1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'],
        2 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w']], $pipes, null, $env + getenv());
    is_resource($process) || exit("cannot start php -S on $port\n");
    return $process;
}

function waitFor(int $port): void
{
    for ($i = 0; $i < 50; $i++) {
        if ($s = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2)) {
            fclose($s);
            return;
        }
        usleep(100000);
    }
    exit("php -S on $port did not start\n");
}
