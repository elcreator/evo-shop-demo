<?php
/**
 * Shared by the Checkout mock tests: starts the mock (server.php) and a stub of stripe-mock and of
 * aFina's webhook endpoint (stub.php), each on php -S with a scratch store, and the helpers to drive them.
 */

declare(strict_types=1);

$work = sys_get_temp_dir() . '/checkout-mock-test-' . bin2hex(random_bytes(4));
mkdir("$work/store", 0777, true);
mkdir("$work/stub", 0777, true);
$stubPort = freePort();
$mockPort = freePort();
// Several workers, as in the image, so requests overlap (php -S supports them on Linux and macOS only).
$workers = PHP_OS_FAMILY === 'Windows' ? [] : ['PHP_CLI_SERVER_WORKERS' => '4'];
$servers = [
    serve($stubPort, __DIR__ . '/stub.php', ['STUB_DIR' => "$work/stub"] + $workers),
    serve($mockPort, dirname(__DIR__) . '/server.php', ['STORE_DIR' => "$work/store", 'STRIPE_MOCK_URL' => "http://127.0.0.1:$stubPort",
        'WEBHOOK_BASE' => "http://127.0.0.1:$stubPort", 'PUBLIC_URL' => "http://127.0.0.1:$mockPort"] + $workers),
];
register_shutdown_function(static function () use ($servers, $work): void {
    foreach ($servers as $process) {
        proc_terminate($process);
    }
    exec(PHP_OS_FAMILY === 'Windows' ? 'rmdir /s /q ' . escapeshellarg($work) : 'rm -rf ' . escapeshellarg($work));
});
waitFor($stubPort);
waitFor($mockPort);
aFinaAnswers(200);

$failures = 0;
function check(bool $ok, string $what): void
{
    global $failures;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . PHP_EOL;
    $failures += $ok ? 0 : 1;
}

function finish(): never
{
    global $failures;
    echo $failures === 0 ? "All checks passed.\n" : "$failures check(s) failed.\n";
    exit($failures === 0 ? 0 : 1);
}

/** A stored Checkout Session, open by default; $fields overrides (e.g. a paid one with its payment_intent). */
function session(string $id, bool $sepa, array $fields = []): void
{
    global $work;
    file_put_contents("$work/store/$id.json", json_encode($fields + ['id' => $id, 'success_url' => 'http://shop.test/thank-you/?order=1',
        'cancel_url' => 'http://shop.test/checkout/', 'client_reference_id' => 'p1', 'metadata' => ['afina_payment_id' => 'p1'],
        'currency' => 'eur', 'amount_total' => 1290, 'name' => 'Order', 'allowed_payment_method_types' => [$sepa ? 'sepa_debit' : 'card'],
        'status' => 'open', 'payment_status' => 'unpaid', 'payment_intent' => null, 'url' => '']));
}

function stored(string $id): array
{
    global $work;
    return json_decode((string) file_get_contents("$work/store/$id.json"), true);
}

/** The HTTP status aFina's webhook endpoint answers with, after $delay seconds. */
function aFinaAnswers(int $status, float $delay = 0): void
{
    global $work;
    file_put_contents("$work/stub/status", "$status $delay");
}

/** @return list<array> the webhook events aFina received */
function hooks(): array
{
    global $work;
    return array_map(static fn($l) => json_decode($l, true), array_values(array_filter(explode("\n", (string) @file_get_contents("$work/stub/hooks")))));
}

function forgetHooks(): void
{
    global $work;
    @unlink("$work/stub/hooks");
}

/** @return array{0: int, 1: string, 2: string, 3: array<string, string>} status, Location, body, headers (lowercase names) */
function request(string $method, string $path, array $form = [], array $headers = []): array
{
    global $mockPort;
    $ch = curl_init("http://127.0.0.1:$mockPort$path");
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HEADER => true, CURLOPT_TIMEOUT => 20,
        CURLOPT_HTTPHEADER => $headers] + ($method === 'POST' ? [CURLOPT_POSTFIELDS => http_build_query($form)] : []));
    $response = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $size = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $names = [];
    foreach (explode("\r\n", substr($response, 0, $size)) as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $names[strtolower(trim($name))] = trim($value);
        }
    }
    return [$status, $names['location'] ?? '', substr($response, $size), $names];
}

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
