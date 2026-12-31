<?php
/**
 * Tests without Paymenter: the shared core against a fake store and API, then the extension against a stand-in
 * Paymenter (tests/fakes.php). Run: php tests/run.php
 */

require __DIR__ . '/../extensions/Gateways/StegoPay/core/Money.php';
require __DIR__ . '/../extensions/Gateways/StegoPay/core/Client.php';
require __DIR__ . '/../extensions/Gateways/StegoPay/core/Store.php';
require __DIR__ . '/../extensions/Gateways/StegoPay/core/Logic.php';
require __DIR__ . '/../extensions/Gateways/StegoPay/src/Ports.php';
require __DIR__ . '/fakes.php';
require __DIR__ . '/../extensions/Gateways/StegoPay/StegoPay.php';

use App\Exceptions\DisplayException;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Paymenter\Extensions\Gateways\StegoPay\StegoPay;
use StegoPay\Paymenter\PaymenterStore;

foreach (['Client', 'Logic', 'Money', 'Store', 'ApiError'] as $c) {
    class_alias('StegoPay\\Paymenter\\' . $c, $c);
}

$tests = [];
$t = function (string $name, callable $f) use (&$tests) { $tests[$name] = $f; };
function ok($cond, string $msg = '') { if (!$cond) { throw new Exception('assert failed ' . $msg); } }
function eq($a, $b, string $msg = '') { if ($a !== $b) { throw new Exception("expected " . var_export($b, true) . ", got " . var_export($a, true) . " $msg"); } }
function throwsMsg(callable $f): string { try { $f(); } catch (RuntimeException $e) { return $e->getMessage(); } throw new Exception('did not throw'); }

require __DIR__ . '/core_tests.php';

// ================================================================ the Paymenter extension

/** Settings as Paymenter hands them over: boolean settings as bools, a setting that was never saved as null. */
const PM_CONFIG = ['test_mode' => true, 'test_api_key' => 'stego_test_k', 'test_webhook_secret' => 'whsec_test',
                   'live_api_key' => 'stego_live_k', 'live_webhook_secret' => 'whsec_live', 'accept_late' => '1'];

/** User 5 has invoice 42 (EUR 46.00, pending) and invoice 43 (USD 10.00, pending). */
function pm_world(array $config = []): array
{
    $billing = new FakeBilling();
    $billing->invoices[42] = ['id' => 42, 'user_id' => 5, 'status' => 'pending', 'total' => 46.00, 'currency' => 'EUR'];
    $billing->invoices[43] = ['id' => 43, 'user_id' => 5, 'status' => 'pending', 'total' => 10.00, 'currency' => 'USD'];
    $sql = new FakeSql();
    $api = new FakeApi();
    $g = new StegoPay(array_merge(PM_CONFIG, $config));
    $g->transport = $api;
    $g->clock = function () { return NOW; };
    $g->store = new PaymenterStore($sql, $billing);
    return [$g, $billing, $sql, $api];
}

function pm_hook(StegoPay $g, array $event, string $secret = 'whsec_test', int $ts = NOW): array
{
    $raw = json_encode($event);
    $r = $g->webhook(new Request($raw, ['X-Stego-Timestamp' => (string) $ts, 'X-Stego-Signature' => hash_hmac('sha256', $ts . '.' . $raw, $secret)]));
    return [$r->status, $r->body];
}

/** World with a started payment for invoice 42 that the fake API now reports as $status. */
function pm_paid(string $status = 'paid', array $config = []): array
{
    [$g, $billing, $sql, $api] = pm_world($config);
    $g->pay(new Invoice(42), 46.0);
    $api->payments['pay_000001']['status'] = $status;
    return [$g, $billing, $sql, $api];
}

function displayMsg(callable $f): string { try { $f(); } catch (DisplayException $e) { return $e->getMessage(); } throw new Exception('no DisplayException'); }

$t('pm config: keys are encrypted password fields; setup note gives the webhook URL and the customer-facing name', function () {
    $c = (new StegoPay())->getConfig();
    $by = array_column($c, null, 'name');
    foreach (['live_api_key', 'live_webhook_secret', 'test_api_key', 'test_webhook_secret'] as $f) {
        eq([$by[$f]['type'], $by[$f]['encrypted']], ['password', true], $f);
    }
    eq([$by['test_mode']['type'], $by['test_mode']['database_type']], ['checkbox', 'boolean']);
    eq($by['accept_late']['database_type'], 'boolean');
    eq($by['accept_late']['default'], true);
    ok(strpos($by['setup']['label'], 'https://panel.example/extensions/gateways/stegopay/webhook') !== false);
    ok(strpos($by['setup']['label'], '"Cryptocurrency"') !== false);
    // before the first StegoPay gateway exists its route isn't registered: the form must still open
    $GLOBALS['route_missing'] = true;
    try {
        $c = array_column((new StegoPay())->getConfig(), null, 'name');
    } finally {
        $GLOBALS['route_missing'] = false;
    }
    ok(strpos($c['setup']['label'], 'https://panel.example/extensions/gateways/stegopay/webhook') !== false, $c['setup']['label']);
});

$t('pm pay: EUR 46.00 invoice -> USD 50.00 at the ECB rate, back to the invoice, returns the checkout URL', function () {
    [$g, $billing, $sql, $api] = pm_world(['hide_powered_by' => true]);
    $url = $g->pay(new Invoice(42), 46.0);
    eq($url, 'https://pay.example/checkout/pay_000001');
    $body = $api->calls[0][2];
    eq($body['amount_usd'], '50.00');
    eq($body['metadata'], ['source' => 'paymenter', 'invoice_id' => 42, 'amount' => '46.00', 'currency' => 'EUR']);
    eq($body['success_url'], 'https://panel.example/invoices/42?checkPayment=true');
    eq($body['cancel_url'], 'https://panel.example/invoices/42');
    eq($billing->http, ['https://api.frankfurter.dev/v1/latest?base=EUR&symbols=USD']);
    eq($g->pay(new Invoice(42), 46.0), $url);   // reused, and the rate came from the cache
    eq(count($billing->http), 1);
    $g->pay(new Invoice(43), 10.0);
    eq(count($billing->http), 1);   // USD needs no rate
    eq(end($api->calls)[2]['amount_usd'], '10.00');
});

$t('pm config: "Hide Powered by StegoPay" is a checkbox, off by default (an unsaved one reads the same), says what it does', function () {
    // Paymenter's edit form shows a setting a gateway never saved as unticked, so the box must mean "hide":
    // a gateway from before this setting shows the line and an unticked box, and saving it keeps the line.
    $by = array_column((new StegoPay())->getConfig(), null, 'name');
    eq(isset($by['powered_by']), false);
    eq([$by['hide_powered_by']['type'], $by['hide_powered_by']['database_type'], $by['hide_powered_by']['default']], ['checkbox', 'boolean', false]);
    ok(stripos($by['hide_powered_by']['label'], 'Powered by StegoPay') !== false);
    ok(stripos($by['hide_powered_by']['description'], 'Continue to payment') !== false, 'explains the extra step');
});

$t('pm pay, line on (default, also never saved): a "Continue to payment" step with the line, button to the same checkout', function () {
    foreach ([[], ['hide_powered_by' => null], ['hide_powered_by' => false], ['hide_powered_by' => '0']] as $over) {
        [$g, $billing, $sql, $api] = pm_world($over);
        $v = $g->pay(new Invoice(42), 46.0);
        ok($v instanceof FakeView, 'a view, not a redirect: ' . var_export($over, true));
        eq($v->name, 'gateways.stegopay::pay');
        eq($v->data['url'], 'https://pay.example/checkout/pay_000001');
        eq($v->data['invoice']->id, 42);
        eq($v->data['poweredBy'], Logic::poweredBy(['powered_by' => true]));
        eq(count($api->calls), 1);   // the checkout is started exactly as before
        eq($api->calls[0][2]['amount_usd'], '50.00');
        eq($api->calls[0][2]['success_url'], 'https://panel.example/invoices/42?checkPayment=true');
    }
    // the button's link is the URL the gateway redirected to before (line off), and paying again reuses it
    [$g, , , $api] = pm_world();
    [$off, , , $apiOff] = pm_world(['hide_powered_by' => true]);
    eq($g->pay(new Invoice(42), 46.0)->data['url'], $off->pay(new Invoice(42), 46.0));
    eq($api->calls, $apiOff->calls);
    eq($g->pay(new Invoice(42), 46.0)->data['url'], 'https://pay.example/checkout/pay_000001');
});

$t('pm pay, line off: no extra step, straight to the checkout as before', function () {
    foreach ([true, '1'] as $hide) {   // Paymenter hands boolean settings back as bools
        [$g, $billing, $sql, $api] = pm_world(['hide_powered_by' => $hide]);
        eq($g->pay(new Invoice(42), 46.0), 'https://pay.example/checkout/pay_000001');
    }
});

$t('pm pay, line on: a payment that cannot start still shows the customer the message, no step', function () {
    [$g, $billing] = pm_world();
    $billing->ratesDown = true;
    ok(strpos(displayMsg(function () use ($g) { $g->pay(new Invoice(42), 46.0); }), 'not available') !== false);
});

$t('pm view: amount, a "Continue to payment" link to the checkout, the line under it; StegoPay only in the line', function () {
    $file = __DIR__ . '/../extensions/Gateways/StegoPay/resources/views/pay.blade.php';
    ok(is_file($file), 'view exists');
    $b = file_get_contents($file);
    ok(strpos($b, '$invoice->formattedRemaining') !== false, 'shows the amount');
    ok((bool) preg_match('#<a href="\{\{ \$url \}\}"[^>]*>\s*Continue to payment\s*</a>#', $b), 'button links to the escaped checkout URL');
    ok(strpos($b, '{!! $poweredBy !!}') > strpos($b, 'Continue to payment'), 'line under the button');
    eq(stripos($b, 'stegopay'), false, 'the brand comes only from the switchable line');
    $src = file_get_contents(__DIR__ . '/../extensions/Gateways/StegoPay/StegoPay.php');
    ok(strpos($src, "View::addNamespace('gateways.stegopay', __DIR__ . '/resources/views')") !== false, 'boot registers the views');
});

$t('pm pay: partly paid invoice -> only the remaining amount is asked', function () {
    [$g, $billing, $sql, $api] = pm_world();
    $billing->transactions[] = [42, null, '10.00'];   // paid with credit earlier
    $g->pay(new Invoice(42), 36.0);
    eq($api->calls[0][2]['metadata']['amount'], '36.00');
    eq($api->calls[0][2]['amount_usd'], '39.13');
});

$t('pm pay: no rate, paid or cancelled invoice, missing keys -> message for the customer, no payment', function () {
    [$g, $billing, $sql, $api] = pm_world();
    $billing->ratesDown = true;
    $msg = displayMsg(function () use ($g) { $g->pay(new Invoice(42), 46.0); });
    ok(strpos($msg, 'not available') !== false && stripos($msg, 'stego') === false, $msg);
    ok(strpos(json_encode($billing->logs), 'exchange rate lookup failed for EUR') !== false);
    foreach (['paid', 'cancelled', 'draft'] as $status) {
        $billing->invoices[43]['status'] = $status;
        ok(strpos(displayMsg(function () use ($g) { $g->pay(new Invoice(43), 10.0); }), 'not awaiting payment') !== false, $status);
    }
    [$g2] = pm_world(['test_api_key' => null]);
    ok(strpos(displayMsg(function () use ($g2) { $g2->pay(new Invoice(43), 10.0); }), 'not set up') !== false);
    eq($api->calls, []);
});

$t('pm rates: bad answers are not used or cached; a cached rate is used', function () {
    [$g, $billing, $sql] = pm_world();
    $s = new PaymenterStore($sql, $billing);
    eq($s->usdRate('XYZ'), null);
    eq($s->usdRate('eur'), null);
    eq($billing->cache, []);
    eq($s->usdRate('EUR'), '1.087');
    eq($billing->cache, ['stegopay_usd_per_eur' => '1.087']);
    $billing->cache['stegopay_usd_per_gbp'] = 'junk';
    eq($s->usdRate('GBP'), '1.27');
    $billing->rates['EUR'] = 2.0;
    eq($s->usdRate('EUR'), '1.087');
});

$t('pm webhook: paid -> transaction id = payment id, invoice paid, once however often it repeats', function () {
    [$g, $billing, $sql, $api] = pm_paid();
    eq(pm_hook($g, paidEvent('pay_000001')), [200, 'ok']);
    eq($billing->transactions, [[42, 'pay_000001', '46.00']]);
    eq($billing->invoices[42]['status'], 'paid');
    eq(pm_hook($g, paidEvent('pay_000001')), [200, 'already recorded']);
    eq(pm_hook($g, paidEvent('pay_000001')), [200, 'already recorded']);
    eq(count($billing->transactions), 1);
    eq($billing->credits, []);
});

$t('pm webhook: bad or missing signature, or a premature "paid" -> nothing recorded', function () {
    [$g, $billing, $sql, $api] = pm_paid('open');
    eq(pm_hook($g, paidEvent('pay_000001'), 'wrong'), [401, 'bad signature']);
    $r = $g->webhook(new Request(json_encode(paidEvent('pay_000001')), []));
    eq([$r->status, $r->body], [401, 'bad signature']);
    eq(pm_hook($g, paidEvent('pay_000001'), 'whsec_test', NOW - 400)[0], 401);
    eq(pm_hook($g, paidEvent('pay_000001')), [200, 'ignored']);
    eq($billing->transactions, []);
});

$t('pm webhook: live-mode webhook accepted while in test mode (shared URL); payments of other software ignored', function () {
    [$g, $billing, $sql, $api] = pm_paid('paid', ['test_mode' => false]);
    eq(strpos(json_encode($api->calls), 'stego_test_k'), false);
    [$g2] = pm_world();
    $g2->transport = $api;
    $g2->store = $g->store;
    eq(pm_hook($g2, paidEvent('pay_000001'), 'whsec_live'), [200, 'ok']);
    $api->payments['pay_000001']['metadata']['source'] = 'fossbilling';
    eq(pm_hook($g2, paidEvent('pay_000001'), 'whsec_live'), [200, 'ignored']);
});

$t('pm webhook: paid twice or cancelled meanwhile -> credit in the invoice currency', function () {
    [$g, $billing, $sql, $api] = pm_paid();
    pm_hook($g, paidEvent('pay_000001'));
    $api->payments['pay_000002'] = ['payment_id' => 'pay_000002', 'status' => 'paid', 'amount_usd' => '50.00',
                                    'metadata' => ['source' => 'paymenter', 'invoice_id' => 42, 'amount' => '46.00', 'currency' => 'EUR']];
    eq(pm_hook($g, paidEvent('pay_000002')), [200, 'ok']);
    eq(count($billing->transactions), 1);
    eq($billing->credits, ['5:EUR' => '46.00']);

    [$g, $billing, $sql, $api] = pm_paid();
    $billing->invoices[42]['status'] = 'cancelled';
    eq(pm_hook($g, paidEvent('pay_000001')), [200, 'ok']);
    eq($billing->transactions, []);
    eq($billing->credits, ['5:EUR' => '46.00']);
});

$t('pm webhook: part of the invoice was paid another way meanwhile -> the rest of the payment becomes credit', function () {
    [$g, $billing, $sql, $api] = pm_paid();
    $billing->transactions[] = [42, null, '16.00'];
    eq(pm_hook($g, paidEvent('pay_000001')), [200, 'ok']);
    eq($billing->transactions[1], [42, 'pay_000001', '30.00']);
    eq($billing->invoices[42]['status'], 'paid');
    eq($billing->credits, ['5:EUR' => '16.00']);
    ok(strpos(json_encode($billing->logs), 'needed only 30.00 EUR') !== false);
});

$t('pm webhook: late payment held when the setting is off; on by default when never saved', function () {
    foreach (['0', false] as $off) {   // Paymenter hands boolean settings back as bools
        [$g, $billing, $sql, $api] = pm_paid('paid_late', ['accept_late' => $off]);
        eq(pm_hook($g, paidEvent('pay_000001', 'payment.paid_late')), [200, 'held for review']);
        eq($billing->transactions, []);
    }
    [$g, $billing, $sql, $api] = pm_paid('paid_late', ['accept_late' => null]);
    eq(pm_hook($g, paidEvent('pay_000001', 'payment.paid_late')), [200, 'ok']);
    eq(count($billing->transactions), 1);
});

$t('pm webhook: API down -> 503 for StegoPay to retry, then recorded once', function () {
    [$g, $billing, $sql, $api] = pm_paid();
    $api->down = true;
    eq(pm_hook($g, paidEvent('pay_000001'))[0], 503);
    $api->down = false;
    eq(pm_hook($g, paidEvent('pay_000001')), [200, 'ok']);
    eq(count($billing->transactions), 1);
});

$t('pm store: table creation is repeatable; a payment this install never saved can still be claimed once', function () {
    $sql = new FakeSql();
    $s = new PaymenterStore($sql, new FakeBilling());
    PaymenterStore::ensureTable($sql);
    eq($s->claim('pay_x', 42, NOW), true);
    eq($s->claim('pay_x', 42, NOW), false);
    $s->unclaim('pay_x');
    eq($s->claim('pay_x', 42, NOW), true);
    eq($s->lastPayment(42), null);
    $s->savePayment(42, 'pay_a', '50.00', '46.00', 'EUR', NOW);
    $s->savePayment(42, 'pay_b', '55.00', '50.60', 'EUR', NOW + 10);
    eq($s->lastPayment(42)['payment_id'], 'pay_b');
    eq($s->lastPayment(42)['amount_usd'], '55.00');
    eq($s->invoice(99), null);
});

$failed = 0;
foreach ($tests as $name => $f) {
    try {
        $f();
        echo "ok   $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL $name: " . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
    }
}
echo count($tests) - $failed . " passed, $failed failed\n";
exit($failed ? 1 : 0);
