<?php
/**
 * Tests of the shared core (Logic, Money, Client) against a fake Store and a fake API. Included by run.php, which
 * aliases the core classes (Logic, Money, Client, Store, ApiError) into the global namespace first.
 * The same file runs in every billing-system gateway that shares this core.
 */

final class FakeStore implements Store
{
    public $rates = ['EUR' => '1.087', 'GBP' => '1.27'];   // USD per unit
    public $invoices = [];
    public $payments = [];   // payment_id => row
    public $paid = [];       // [invoice, payment_id, amount, currency]
    public $credits = [];    // [client, payment_id, amount, currency, description]
    public $logs = [];
    public $failAdd = false;

    public function source(): string { return 'testbill'; }
    public function invoice(int $id): ?array { return $this->invoices[$id] ?? null; }
    public function usdRate(string $currency): ?string { return $this->rates[$currency] ?? null; }
    public function lastPayment(int $invoiceId): ?array
    {
        $last = null;
        foreach ($this->payments as $p) {
            if ($p['invoice_id'] === $invoiceId && $p['amount'] !== null) { $last = $p; }
        }
        return $last;
    }
    public function savePayment(int $i, string $pid, string $usd, string $amt, string $cur, int $now): void
    {
        $this->payments[$pid] = ['invoice_id' => $i, 'payment_id' => $pid, 'amount_usd' => $usd, 'amount' => $amt,
                                 'currency' => $cur, 'created_at' => $now, 'recorded_at' => null];
    }
    public function claim(string $pid, int $invoiceId, int $now): bool
    {
        if (!isset($this->payments[$pid])) {
            $this->payments[$pid] = ['invoice_id' => $invoiceId, 'payment_id' => $pid, 'amount_usd' => null, 'amount' => null,
                                     'currency' => null, 'created_at' => $now, 'recorded_at' => $now];
            return true;
        }
        if ($this->payments[$pid]['recorded_at'] !== null) { return false; }
        $this->payments[$pid]['recorded_at'] = $now;
        return true;
    }
    public function unclaim(string $pid): void { $this->payments[$pid]['recorded_at'] = null; }
    public function addPayment(int $i, string $pid, string $amt, string $cur): void
    {
        if ($this->failAdd) { throw new RuntimeException('db down'); }
        $this->paid[] = [$i, $pid, $amt, $cur];
        $this->invoices[$i]['status'] = 'paid';
        $this->invoices[$i]['payable'] = false;
    }
    public function addCredit(int $c, string $pid, string $amt, string $cur, string $d): void { $this->credits[] = [$c, $pid, $amt, $cur, $d]; }
    public function log(string $level, string $message, array $context = []): void { $this->logs[] = [$level, $message, $context]; }
    public function lastLog(): string { return $this->logs ? end($this->logs)[0] . ': ' . end($this->logs)[1] : ''; }
}

/** A fake StegoPay API: keeps payments, answers create/get like the engine does. */
final class FakeApi
{
    public $payments = [];
    public $calls = [];
    public $down = false;
    private $n = 0;

    public function __invoke(string $method, string $url, array $headers, $json): array
    {
        $this->calls[] = [$method, $url, $json === null ? null : json_decode($json, true)];
        if ($this->down) { return [502, 'bad gateway']; }
        if (!in_array('Authorization: Bearer stego_test_k', $headers, true)
            && !in_array('Authorization: Bearer stego_live_k', $headers, true)) {
            return [401, '{"detail":"bad key"}'];
        }
        if ($method === 'POST' && substr($url, -12) === '/v1/payments') {
            $b = json_decode($json, true);
            if (!preg_match('/^\d{1,7}(\.\d{1,2})?$/', $b['amount_usd'])) { return [400, '{"error":"amount_usd"}']; }
            $id = 'pay_' . str_pad((string) ++$this->n, 6, '0', STR_PAD_LEFT);
            $this->payments[$id] = ['payment_id' => $id, 'status' => 'open', 'amount_usd' => $b['amount_usd'],
                                    'metadata' => $b['metadata'] ?? null, 'checkout_url' => 'https://pay.example/checkout/' . $id,
                                    'asset' => null, 'amount' => null, 'received' => '0'];
            return [200, json_encode($this->payments[$id])];
        }
        if ($method === 'GET' && preg_match('#/v1/payments/(pay_\w+)$#', $url, $m)) {
            return isset($this->payments[$m[1]]) ? [200, json_encode($this->payments[$m[1]])] : [404, '{"detail":"no such payment"}'];
        }
        return [404, '{"detail":"?"}'];
    }
}

const CORE_OPTS = ['test_mode' => '1', 'test_api_key' => 'stego_test_k', 'test_webhook_secret' => 'whsec_test',
                   'live_api_key' => 'stego_live_k', 'live_webhook_secret' => 'whsec_live', 'accept_late' => 'yes'];
const NOW = 1798700000;
const URLS = ['success' => 'https://billing.example/invoice/abc?paid', 'cancel' => 'https://billing.example/invoice/abc'];

function core_setup(array $over = []): array
{
    $o = array_merge(CORE_OPTS, $over);
    $w = new FakeStore();
    $w->invoices[42] = ['id' => 42, 'client_id' => 7, 'status' => 'unpaid', 'payable' => true, 'due' => '46.00', 'currency' => 'EUR'];
    $w->invoices[43] = ['id' => 43, 'client_id' => 7, 'status' => 'unpaid', 'payable' => true, 'due' => '10.00', 'currency' => 'USD'];
    $fake = new FakeApi();
    $s = Logic::settings($o);
    return [$o, $s, $w, $fake, new Client($s['api'], $s['key'], $fake)];
}

function signed(array $event, string $secret, int $ts = NOW): array
{
    $raw = json_encode($event);
    return [$raw, (string) $ts, hash_hmac('sha256', $ts . '.' . $raw, $secret)];
}

function paidEvent(string $pid, string $type = 'payment.paid'): array
{
    return ['event_id' => 'e1', 'type' => $type, 'created_at' => 'x', 'data' => ['payment_id' => $pid, 'status' => 'paid']];
}

/** Start a payment for invoice 42 (EUR 46.00) and make the fake API report it with $status. */
function payAndEvent(string $status = 'paid'): array
{
    [$o, $s, $w, $api, $c] = core_setup();
    Logic::startPayment(42, URLS, $s, $c, $w, NOW);
    $api->payments['pay_000001'] = array_merge($api->payments['pay_000001'],
        ['status' => $status, 'asset' => 'USDT-TRON', 'amount' => '50000000', 'received' => '50000000']);
    return [$o, $s, $w, $api, $c];
}

// ---------------------------------------------------------------- money and settings

$t('money rounds half up and refuses junk', function () {
    eq(Money::norm('12.345'), '12.35');
    eq(Money::norm('12.344'), '12.34');
    eq(Money::norm('7'), '7.00');
    foreach (['-1', '1e3', '', 'abc', '1,00', ' 1. '] as $bad) {
        try { Money::norm($bad); throw new Exception("accepted $bad"); } catch (InvalidArgumentException $e) {}
    }
    eq(Money::convert('92.00', '0.92', '1.00'), '100.00');
    eq(Money::toUsd('46.00', '1.087'), '50.00');
    foreach (['0', '-1', 'x', ''] as $bad) {
        try { Money::toUsd('1.00', $bad); throw new Exception("rate $bad"); } catch (InvalidArgumentException $e) {}
    }
});

$t('core: EUR is converted to USD; USD passes through; no rate -> refused and logged', function () {
    [, , $w] = core_setup();
    eq(Logic::toUsd('46.00', 'EUR', $w), '50.00');
    eq(Logic::toUsd('19.99', 'USD', $w), '19.99');
    $msg = throwsMsg(function () use ($w) { Logic::toUsd('10.00', 'JPY', $w); });
    ok(stripos($msg, 'stego') === false, 'brand in message');
    ok(strpos($w->lastLog(), 'error: no exchange rate from JPY') === 0, $w->lastLog());
});

$t('settings: modes, booleans, API base must be https', function () {
    $s = Logic::settings(CORE_OPTS);
    eq([$s['test'], $s['key'], $s['secret'], $s['accept_late']], [true, 'stego_test_k', 'whsec_test', true]);
    $s = Logic::settings(['test_mode' => '0'] + CORE_OPTS);
    eq([$s['test'], $s['key'], $s['secret']], [false, 'stego_live_k', 'whsec_live']);
    eq(Logic::settings(['test_mode' => true] + CORE_OPTS)['key'], 'stego_test_k');
    eq(Logic::settings(['accept_late' => '0'] + CORE_OPTS)['accept_late'], false);
    eq(Logic::settings(['accept_late' => false] + CORE_OPTS)['accept_late'], false);
    eq(Logic::settings([])['accept_late'], true);
    eq(Logic::settings([])['test'], false);
    eq(Logic::settings(['api_base' => 'http://evil'])['api'], Logic::DEFAULT_API);
    eq(Logic::settings(['api_base' => 'https://api.example.com'])['api'], 'https://api.example.com');
    eq(Logic::settings(['api_base' => 'https://x.com/@evil'])['api'], Logic::DEFAULT_API);
    eq(Logic::settings(['api_base' => 'http://127.0.0.1:9'])['api'], Logic::DEFAULT_API);
});

// ---------------------------------------------------------------- starting a payment

$t('pay: EUR invoice becomes a USD payment with the invoice in metadata', function () {
    [$o, $s, $w, $api, $c] = core_setup();
    $url = Logic::startPayment(42, URLS, $s, $c, $w, NOW);
    eq($url, 'https://pay.example/checkout/pay_000001');
    $body = $api->calls[0][2];
    eq($body['amount_usd'], '50.00');
    eq($body['metadata'], ['source' => 'testbill', 'invoice_id' => 42, 'amount' => '46.00', 'currency' => 'EUR']);
    eq($body['description'], 'Invoice #42');
    eq($body['success_url'], URLS['success']);
    eq($body['cancel_url'], URLS['cancel']);
    eq($w->payments['pay_000001']['amount_usd'], '50.00');
});

$t('pay: non-http return URLs are left out', function () {
    [$o, $s, $w, $api, $c] = core_setup();
    Logic::startPayment(42, ['success' => 'javascript:alert(1)', 'cancel' => ''], $s, $c, $w, NOW);
    ok(!isset($api->calls[0][2]['success_url']) && !isset($api->calls[0][2]['cancel_url']));
});

$t('pay: no keys, unknown, paid or cancelled invoices get no payment', function () {
    [$o, $s, $w, $api, $c] = core_setup();
    throwsMsg(function () use ($s, $c, $w) { Logic::startPayment(42, URLS, ['key' => ''] + $s, $c, $w, NOW); });
    throwsMsg(function () use ($s, $c, $w) { Logic::startPayment(42, URLS, ['secret' => ''] + $s, $c, $w, NOW); });
    throwsMsg(function () use ($s, $c, $w) { Logic::startPayment(99, URLS, $s, $c, $w, NOW); });
    $w->invoices[42]['payable'] = false;
    throwsMsg(function () use ($s, $c, $w) { Logic::startPayment(42, URLS, $s, $c, $w, NOW); });
    eq(count($api->calls), 0);
});

$t('pay: under $0.50 refused; exactly $0.50 allowed', function () {
    [$o, $s, $w, $api, $c] = core_setup();
    $w->invoices[43]['due'] = '0.49';
    throwsMsg(function () use ($s, $c, $w) { Logic::startPayment(43, URLS, $s, $c, $w, NOW); });
    eq(count($api->calls), 0);
    $w->invoices[43]['due'] = '0.50';
    Logic::startPayment(43, URLS, $s, $c, $w, NOW);
    eq($api->calls[0][2]['amount_usd'], '0.50');
});

$t('pay: clicking again reuses the open payment; a new amount, rate or an expired one starts a new one', function () {
    [$o, $s, $w, $api, $c] = core_setup();
    $a = Logic::startPayment(43, URLS, $s, $c, $w, NOW);
    $b = Logic::startPayment(43, URLS, $s, $c, $w, NOW + 60);
    eq($a, $b);
    eq(count(array_filter($api->calls, function ($x) { return $x[0] === 'POST'; })), 1);
    $api->payments['pay_000001']['status'] = 'expired';
    $d = Logic::startPayment(43, URLS, $s, $c, $w, NOW + 120);
    ok($d !== $a, 'expired reused');
    $w->invoices[43]['due'] = '12.00';
    $e = Logic::startPayment(43, URLS, $s, $c, $w, NOW + 180);
    ok($e !== $d, 'new amount reused');
    $f = Logic::startPayment(43, URLS, $s, $c, $w, NOW + 180 + 21 * 3600);
    ok($f !== $e, 'old link reused');
    $g = Logic::startPayment(42, URLS, $s, $c, $w, NOW + 200);
    $w->rates['EUR'] = '1.10';
    $h = Logic::startPayment(42, URLS, $s, $c, $w, NOW + 260);
    ok($h !== $g, 'new USD amount reused');
});

$t('pay: API down gives a customer-safe message and a log line, no key in it', function () {
    [$o, $s, $w, $api, $c] = core_setup();
    $api->down = true;
    $msg = throwsMsg(function () use ($s, $c, $w) { Logic::startPayment(43, URLS, $s, $c, $w, NOW); });
    ok(strpos($msg, 'unavailable') !== false);
    ok(stripos($msg, 'stego') === false, 'brand in message');
    ok(strpos(json_encode($w->logs), 'stego_test_k') === false, 'key logged');
    eq($w->payments, []);
});

// ---------------------------------------------------------------- webhooks

$t('webhook: paid credits the invoice once, in its own currency', function () {
    [$o, $s, $w, $api, $c] = payAndEvent();
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ok']);
    eq($w->paid, [[42, 'pay_000001', '46.00', 'EUR']]);
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW + 5), [200, 'already recorded']);   // retry
    eq(count($w->paid), 1);
    eq($w->credits, []);
});

$t('webhook: bad, stale, missing or other-secret signatures are refused', function () {
    [$o, $s, $w, $api, $c] = payAndEvent();
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    eq(Logic::webhook($raw . ' ', $ts, $sig, $s, $c, $w, NOW)[0], 401);
    eq(Logic::webhook($raw, $ts, strrev($sig), $s, $c, $w, NOW)[0], 401);
    eq(Logic::webhook($raw, $ts, null, $s, $c, $w, NOW)[0], 401);
    eq(Logic::webhook($raw, null, $sig, $s, $c, $w, NOW)[0], 401);
    eq(Logic::webhook($raw, $ts . 'x', $sig, $s, $c, $w, NOW)[0], 401);
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW + 301)[0], 401);
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW - 301)[0], 401);
    eq(Logic::webhook($raw, $ts, strtoupper($sig), $s, $c, $w, NOW + 300)[0], 200);   // hex case and the 300 s edge are fine
    [$o, $s, $w, $api, $c] = payAndEvent();
    [$raw2, $ts2, $sig2] = signed(paidEvent('pay_000001'), 'whsec_live');
    eq(Logic::webhook($raw2, $ts2, $sig2, $s, $c, $w, NOW)[0], 401);
    eq(Logic::webhook($raw, $ts, $sig, ['secret' => ''] + $s, $c, $w, NOW)[0], 401);
    eq($w->paid, []);
});

$t('webhook: the mode is chosen by which secret signed it', function () {
    [$raw, $ts, $sig] = signed(paidEvent('pay_1'), 'whsec_live');
    eq(Logic::webhookMode(CORE_OPTS, $raw, $ts, $sig, NOW)['key'], 'stego_live_k');
    [$raw, $ts, $sig] = signed(paidEvent('pay_1'), 'whsec_test');
    eq(Logic::webhookMode(CORE_OPTS, $raw, $ts, $sig, NOW)['key'], 'stego_test_k');
    [$raw, $ts, $sig] = signed(paidEvent('pay_1'), 'nope');
    eq(Logic::webhookMode(CORE_OPTS, $raw, $ts, $sig, NOW), null);
    eq(Logic::webhookMode(['live_webhook_secret' => '', 'test_webhook_secret' => ''], $raw, $ts, hash_hmac('sha256', $ts . '.' . $raw, ''), NOW), null);
});

$t('webhook: a signed "paid" event is not trusted if the API says otherwise', function () {
    [$o, $s, $w, $api, $c] = payAndEvent('pending');
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ignored']);
    eq($w->paid, []);
});

$t('webhook: event data is ignored; amount and invoice come from the API copy', function () {
    [$o, $s, $w, $api, $c] = payAndEvent();
    $ev = paidEvent('pay_000001');
    $ev['data']['metadata'] = ['source' => 'testbill', 'invoice_id' => 43, 'amount' => '9999.00', 'currency' => 'USD'];
    [$raw, $ts, $sig] = signed($ev, 'whsec_test');
    Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW);
    eq($w->paid, [[42, 'pay_000001', '46.00', 'EUR']]);
});

$t('webhook: unknown payment or API down -> retry later, nothing recorded', function () {
    [$o, $s, $w, $api, $c] = payAndEvent();
    [$raw, $ts, $sig] = signed(paidEvent('pay_999999'), 'whsec_test');
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW)[0], 503);
    [$raw, $ts, $sig] = signed(paidEvent('../../etc'), 'whsec_test');
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW)[0], 503);
    $api->down = true;
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW)[0], 503);
    eq($w->paid, []);
    $api->down = false;
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ok']);
});

$t('webhook: payments not made by this gateway (other metadata or other software) are ignored', function () {
    foreach ([['cart' => 'abc'], ['source' => 'whmcs', 'invoice_id' => 42, 'amount' => '46.00', 'currency' => 'EUR'],
              ['source' => 'testbill', 'invoice_id' => 42, 'amount' => 46, 'currency' => 'EUR'],
              ['source' => 'testbill', 'invoice_id' => 0, 'amount' => '46.00', 'currency' => 'EUR']] as $meta) {
        [$o, $s, $w, $api, $c] = payAndEvent();
        $api->payments['pay_000001']['metadata'] = $meta;
        [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
        eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ignored'], json_encode($meta));
        eq($w->paid, []);
    }
});

$t('webhook: paid twice -> second goes to account credit, once', function () {
    [$o, $s, $w, $api, $c] = payAndEvent();
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW);
    $api->payments['pay_000002'] = ['payment_id' => 'pay_000002', 'status' => 'paid', 'amount_usd' => '50.00',
                                    'metadata' => ['source' => 'testbill', 'invoice_id' => 42, 'amount' => '46.00', 'currency' => 'EUR']];
    [$raw, $ts, $sig] = signed(paidEvent('pay_000002'), 'whsec_test');
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ok']);
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'already recorded']);
    eq(count($w->paid), 1);
    eq(count($w->credits), 1);
    eq(array_slice($w->credits[0], 0, 4), [7, 'pay_000002', '46.00', 'EUR']);
});

$t('webhook: invoice cancelled before the payment landed -> account credit', function () {
    [$o, $s, $w, $api, $c] = payAndEvent();
    $w->invoices[42]['status'] = 'cancelled';
    $w->invoices[42]['payable'] = false;
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ok']);
    eq($w->paid, []);
    eq(count($w->credits), 1);
    ok(strpos($w->credits[0][4], 'already cancelled') !== false);
});

$t('webhook: late payment applied by default, held when the setting is off', function () {
    [$o, $s, $w, $api, $c] = payAndEvent('paid_late');
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001', 'payment.paid_late'), 'whsec_test');
    eq(Logic::webhook($raw, $ts, $sig, ['accept_late' => false] + $s, $c, $w, NOW), [200, 'held for review']);
    eq($w->paid, []);
    ok(strpos($w->lastLog(), 'warning: paid in full after') === 0, $w->lastLog());
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ok']);
    eq(count($w->paid), 1);
});

$t('webhook: underpaid, expired and confirming are only logged', function () {
    [$o, $s, $w, $api, $c] = payAndEvent('underpaid');
    foreach (['payment.underpaid', 'payment.expired', 'payment.confirming'] as $type) {
        [$raw, $ts, $sig] = signed(['event_id' => 'x', 'type' => $type, 'data' => ['payment_id' => 'pay_000001', 'received' => '1']], 'whsec_test');
        eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'noted']);
        eq($w->lastLog(), 'info: crypto payment ' . substr($type, 8));
    }
    [$raw, $ts, $sig] = signed(['event_id' => 'x', 'type' => 'deposit.confirmed', 'data' => []], 'whsec_test');
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ignored']);
    eq($w->paid, []);
    eq($w->credits, []);
});

$t('webhook: recording fails -> 500 and the claim is released for the retry', function () {
    [$o, $s, $w, $api, $c] = payAndEvent();
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    $w->failAdd = true;
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW)[0], 500);
    $w->failAdd = false;
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'ok']);
    eq(count($w->paid), 1);
});

$t('webhook: invoice gone or its currency changed -> logged for review, not recorded', function () {
    [$o, $s, $w, $api, $c] = payAndEvent();
    $w->invoices[42]['currency'] = 'GBP';
    [$raw, $ts, $sig] = signed(paidEvent('pay_000001'), 'whsec_test');
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'needs review']);
    unset($w->invoices[42]);
    eq(Logic::webhook($raw, $ts, $sig, $s, $c, $w, NOW), [200, 'invoice not found']);
    eq($w->paid, []);
    eq($w->credits, []);
});

$t('webhook: junk bodies', function () {
    [$o, $s, $w, $api, $c] = core_setup();
    foreach (['', 'null', '[]', '{"type":1}', '{"type":"payment.paid"}', '{"type":"payment.paid","data":"x"}'] as $raw) {
        $ts = (string) NOW;
        eq(Logic::webhook($raw, $ts, hash_hmac('sha256', $ts . '.' . $raw, 'whsec_test'), $s, $c, $w, NOW)[0], 400, $raw);
    }
});

$t('client: bad payment ids never reach the API; errors carry no key', function () {
    $api = new FakeApi();
    $c = new Client('https://api.example', 'stego_test_k', $api);
    foreach (['', 'pay_', 'pay_a/b', 'x_123', 'pay_' . str_repeat('a', 37)] as $bad) {
        try { $c->getPayment($bad); throw new Exception("accepted $bad"); } catch (ApiError $e) {}
    }
    eq($api->calls, []);
    try { (new Client('https://api.example', '', $api))->createPayment([]); throw new Exception('no key accepted'); } catch (ApiError $e) {}
    try { (new Client('https://api.example', 'stego_bad', $api))->getPayment('pay_1'); throw new Exception('401 accepted'); }
    catch (ApiError $e) { eq($e->status, 401); ok(strpos($e->getMessage(), 'stego_bad') === false); }
});

$t('powered-by line: on by default (also for installs from before the setting), off when switched off', function () {
    $on = Logic::poweredBy(Logic::settings(['live_api_key' => 'stego_live_x']));
    eq((bool) preg_match('#^<p class="crypto-powered-by" style="[^"<>]*">Powered by <a href="https://stegopay\.com" target="_blank" rel="noopener" style="[^"<>]*">StegoPay</a></p>$#', $on), true, $on);
    foreach (['yes', 'on', '1', true] as $v) {
        eq(Logic::poweredBy(Logic::settings(['powered_by' => $v] + ['live_api_key' => 'stego_live_x'])), $on, var_export($v, true));
    }
    foreach (['no', 'off', '0', '', false] as $v) {
        eq(Logic::poweredBy(Logic::settings(['powered_by' => $v] + ['live_api_key' => 'stego_live_x'])), '', var_export($v, true));
    }
});
