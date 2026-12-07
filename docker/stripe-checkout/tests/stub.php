<?php
// Router of the test stub (php -S): stripe-mock's two calls and aFina's webhook endpoint, which answers
// with the status in $STUB_DIR/status and appends every webhook body to $STUB_DIR/hooks.
$dir = getenv('STUB_DIR');
$path = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
header('Content-Type: application/json');
if ($path === '/v1/payment_methods') {
    echo '{"id":"pm_test"}';
} elseif ($path === '/v1/payment_intents') {
    echo '{"id":"pi_test"}';
} elseif (str_starts_with($path, '/afina/finance/webhooks/')) {
    file_put_contents("$dir/hooks", file_get_contents('php://input') . "\n", FILE_APPEND);
    http_response_code((int) trim((string) file_get_contents("$dir/status")));
    echo '{}';
} else {
    http_response_code(404);
}
