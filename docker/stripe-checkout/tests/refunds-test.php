<?php
/**
 * The Checkout mock's Refunds API: unique refunds of a paid session's PaymentIntent, the first answer
 * again for a repeated Idempotency-Key, the list by PaymentIntent, the signed refund webhooks after the
 * answer, and a SEPA refund that stays pending until the bank confirms it on the pay page.
 *
 *   php docker/stripe-checkout/tests/refunds-test.php      (PHP 8.3+ with curl; no Docker)
 */

declare(strict_types=1);

require __DIR__ . '/harness.php';

/** @return array{0: int, 1: array, 2: array<string, string>} status, JSON, headers */
function api(string $method, string $path, array $form = [], ?string $key = null, bool $auth = true): array
{
    $headers = array_values(array_filter([$auth ? 'Authorization: Bearer sk_test_unit' : null, $key !== null ? "Idempotency-Key: $key" : null]));
    [$status, , $body, $names] = request($method, $path, $form, $headers);
    return [$status, json_decode($body, true) ?? [], $names];
}

/** Waits until aFina got $count webhooks in all; returns them. */
function hooksUntil(int $count): array
{
    for ($i = 0; $i < 100 && count(hooks()) < $count; $i++) {
        usleep(100000);
    }
    return hooks();
}

$meta = ['afina_refund' => '0b7a1f9e-0000-4000-8000-000000000001', 'afina_payment' => 'p1'];

echo "Card refunds:\n";
session('cs_card', false, ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_card', 'webhook_ok' => true, 'log' => []]);
[$status] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_card', 'amount' => 500], 'k1', false);
check($status === 401, "no test key: HTTP $status");

aFinaAnswers(200, 1.5);
$started = microtime(true);
[$status, $first, $headers] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_card', 'amount' => 500, 'metadata' => $meta, 'reason' => 'requested_by_customer'], 'k1');
$took = microtime(true) - $started;
check($status === 200 && str_starts_with($first['id'] ?? '', 're_local_') && $first['object'] === 'refund' && $first['status'] === 'succeeded'
    && $first['amount'] === 500 && $first['currency'] === 'eur' && $first['payment_intent'] === 'pi_card' && str_starts_with($first['charge'], 'ch_local_')
    && $first['metadata'] === $meta && $first['reason'] === 'requested_by_customer' && is_int($first['created']),
    'a partial card refund succeeds with its own re_ id and the metadata echoed');
check($took < 1.2, sprintf('the answer comes before the webhooks (%.1f s while aFina takes 1.5 s per webhook)', $took));
$hooks = hooksUntil(2);
check(array_column($hooks, 'type') === ['refund.created', 'charge.refunded'], 'then refund.created and charge.refunded: ' . implode(', ', array_column($hooks, 'type')));
check(($hooks[0]['data']['object']['id'] ?? '') === $first['id'] && $hooks[0]['data']['object']['status'] === 'succeeded'
    && $hooks[0]['data']['object']['metadata'] === $meta, 'refund.created carries the refund with its metadata');
$charge = $hooks[1]['data']['object'] ?? [];
check($charge['object'] === 'charge' && $charge['amount_refunded'] === 500 && $charge['refunded'] === false
    && $charge['metadata'] === ['afina_payment_id' => 'p1'] && !isset($charge['refunds']), 'charge.refunded: 5.00 of 12.90 refunded, the payment metadata, no refunds list');

aFinaAnswers(200);
[$status, $again, $headers] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_card', 'amount' => 500, 'metadata' => $meta, 'reason' => 'requested_by_customer'], 'k1');
usleep(500000);
check($status === 200 && $again === $first && ($headers['idempotent-replayed'] ?? '') === 'true' && count(hooks()) === 2,
    'the same request with the same Idempotency-Key: the first answer, no second refund, no webhook');
[$status, $error] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_card', 'amount' => 600, 'metadata' => $meta], 'k1');
check($status === 400 && ($error['error']['type'] ?? '') === 'idempotency_error', 'the same key with other parameters: idempotency_error');
[$status, $error] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_card', 'amount' => 1000], 'k2');
check($status === 400 && ($error['error']['code'] ?? '') === 'amount_too_large', 'more than is left (7.90): amount_too_large');
[$status, $rest] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_card', 'metadata' => ['afina_refund' => 'r2']], 'k3');
check($status === 200 && $rest['amount'] === 790 && $rest['id'] !== $first['id'], 'without an amount the rest is refunded (7.90)');
$hooks = hooksUntil(4);
check(($hooks[3]['data']['object']['refunded'] ?? null) === true && $hooks[3]['data']['object']['amount_refunded'] === 1290, 'charge.refunded now says refunded in full');
[$status, $error] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_card', 'amount' => 1], 'k4');
check($status === 400 && ($error['error']['code'] ?? '') === 'charge_already_refunded', 'a refunded charge: charge_already_refunded');
[$status, $error] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_unknown', 'amount' => 1], 'k5');
check($status === 400 && ($error['error']['code'] ?? '') === 'resource_missing', 'an unknown PaymentIntent: resource_missing');

[$status, $list] = api('GET', '/v1/refunds?payment_intent=pi_card&limit=100');
check($status === 200 && $list['object'] === 'list' && $list['has_more'] === false && $list['url'] === '/v1/refunds'
    && array_column($list['data'], 'id') === [$rest['id'], $first['id']], 'GET /v1/refunds?payment_intent= lists both, newest first');
[, $page1] = api('GET', '/v1/refunds?payment_intent=pi_card&limit=1');
[, $page2] = api('GET', '/v1/refunds?payment_intent=pi_card&limit=1&starting_after=' . $rest['id']);
check($page1['has_more'] === true && array_column($page2['data'], 'id') === [$first['id']] && $page2['has_more'] === false, 'limit and starting_after page through them');
[$status, $one] = api('GET', '/v1/refunds/' . $first['id']);
check($status === 200 && $one === $first, 'GET /v1/refunds/{id}');
[, $session] = api('GET', '/sessions/cs_card');
check(($session['log'] ?? []) === [] && count($session['refunds'] ?? []) === 2 && $session['refunds'][1]['log'][0]['event'] === 'refund.created',
    "the session's own webhook log stays the payment's; /sessions shows the refunds with theirs");

echo "SEPA refund, pending until the bank confirms:\n";
forgetHooks();
session('cs_unpaid', true, ['status' => 'complete', 'payment_status' => 'unpaid', 'payment_intent' => 'pi_unpaid', 'webhook_ok' => true, 'log' => []]);
[$status, $error] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_unpaid', 'amount' => 100], 'k6');
check($status === 400 && ($error['error']['code'] ?? '') === 'charge_not_refundable', 'a debit still processing cannot be refunded');
session('cs_sepa', true, ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_sepa', 'amount_total' => 2000, 'webhook_ok' => true, 'log' => []]);
[$status, $sepa] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_sepa', 'amount' => 2000, 'metadata' => $meta], 'k7');
check($status === 200 && $sepa['status'] === 'pending', 'a SEPA refund starts pending');
$hooks = hooksUntil(2);
check(array_column($hooks, 'type') === ['refund.created', 'charge.refunded'] && $hooks[0]['data']['object']['status'] === 'pending', 'refund.created (pending) and charge.refunded');
[, , $body] = request('GET', '/pay/cs_sepa');
check(str_contains($body, 'id="confirm-refund-' . $sepa['id'] . '"'), 'the pay page offers "Bank confirms the refund"');
[, , $body] = request('GET', '/');
check(str_contains($body, 'id="confirm-refund-' . $sepa['id'] . '"') && str_contains($body, 'action="/pay/cs_sepa"'), 'so does the home page, with every refund');
aFinaAnswers(503);
[$status, , $body] = request('POST', '/pay/cs_sepa', ['action' => 'refund_confirm', 'refund' => $sepa['id']]);
[, $now] = api('GET', '/v1/refunds/' . $sepa['id']);
check($now['status'] === 'succeeded' && str_contains($body, 'id="resend-refund-' . $sepa['id'] . '"') && array_slice(hooks(), -1)[0]['type'] === 'refund.updated',
    'confirmed: succeeded, refund.updated answered 503, the page offers "Resend refund webhooks"');
aFinaAnswers(200);
[, , $body] = request('POST', '/pay/cs_sepa', ['action' => 'refund_resend', 'refund' => $sepa['id']]);
$updates = array_values(array_filter(hooks(), static fn ($h) => $h['type'] === 'refund.updated'));
check(count($updates) === 2 && $updates[0]['id'] === $updates[1]['id'] && $updates[1]['data']['object']['status'] === 'succeeded'
    && !str_contains($body, 'resend-refund-') && !str_contains($body, 'confirm-refund-'), 'the resend carries the same refund.updated (succeeded); nothing is left to press');
check((stored('cs_sepa')['log'] ?? []) === [], 'none of it went into the session log');
[$status, $replay, $headers] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_sepa', 'amount' => 2000, 'metadata' => $meta], 'k7');
check($status === 200 && $replay === $sepa && $replay['status'] === 'pending' && ($headers['idempotent-replayed'] ?? '') === 'true',
    'a retry with the first key after the confirmation replays the first answer (pending), as Stripe does');

echo "SEPA refund whose refund.created was not taken:\n";
forgetHooks();
session('cs_sepa2', true, ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_sepa2', 'webhook_ok' => true, 'log' => []]);
aFinaAnswers(503);
[, $late] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_sepa2', 'amount' => 300], 'k8');
hooksUntil(1);
usleep(300000);
[, , $body] = request('POST', '/pay/cs_sepa2', ['action' => 'refund_confirm', 'refund' => $late['id']]);
[, $now] = api('GET', '/v1/refunds/' . $late['id']);
check(count(hooks()) === 1 && $now['status'] === 'pending' && str_contains($body, 'resend-refund-'),
    'charge.refunded waits behind it, and the bank cannot confirm before the shop has it');
aFinaAnswers(200);
request('POST', '/pay/cs_sepa2', ['action' => 'refund_resend', 'refund' => $late['id']]);
request('POST', '/pay/cs_sepa2', ['action' => 'refund_confirm', 'refund' => $late['id']]);
check(array_column(hooks(), 'type') === ['refund.created', 'refund.created', 'charge.refunded', 'refund.updated'],
    'the resend posts both in order, then the confirmation: ' . implode(', ', array_column(hooks(), 'type')));

echo "SEPA refund confirmed while its first webhooks are on their way:
";
if (PHP_OS_FAMILY === 'Windows') {
    echo "  skip  php -S has no PHP_CLI_SERVER_WORKERS on Windows, so the two requests cannot overlap
";
} else {
    forgetHooks();
    session('cs_sepa3', true, ['status' => 'complete', 'payment_status' => 'paid', 'payment_intent' => 'pi_sepa3', 'webhook_ok' => true, 'log' => []]);
    aFinaAnswers(200, 0.8);
    [, $quick] = api('POST', '/v1/refunds', ['payment_intent' => 'pi_sepa3', 'amount' => 300, 'metadata' => $meta], 'k9');
    request('POST', '/pay/cs_sepa3', ['action' => 'refund_confirm', 'refund' => $quick['id']]);
    $hooks = hooksUntil(3);
    check(array_column($hooks, 'type') === ['refund.created', 'charge.refunded', 'refund.updated'] && $hooks[0]['data']['object']['status'] === 'pending',
        'the confirmation waits for refund.created (pending) and charge.refunded: ' . implode(', ', array_column($hooks, 'type')));
    aFinaAnswers(200);
}

finish();
