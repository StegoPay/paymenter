<?php
/**
 * Crypto payments for Paymenter through StegoPay (non-custodial: the money goes straight to the merchant's own
 * wallets, the merchant's signer holds the keys).
 *
 * Customers pick the gateway on an invoice and pay on a hosted checkout. Invoices are paid only from signed
 * webhooks, after the payment is read back through the API.
 *
 * SPDX-License-Identifier: Apache-2.0
 */

namespace Paymenter\Extensions\Gateways\StegoPay;

require_once __DIR__ . '/core/Money.php';
require_once __DIR__ . '/core/Client.php';
require_once __DIR__ . '/core/Store.php';
require_once __DIR__ . '/core/Logic.php';
require_once __DIR__ . '/src/Ports.php';
require_once __DIR__ . '/src/PaymenterStore.php';
require_once __DIR__ . '/src/Laravel.php';

use App\Attributes\ExtensionMeta;
use App\Classes\Extension\Gateway;
use App\Exceptions\DisplayException;
use App\Models\Invoice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use StegoPay\Paymenter\Client;
use StegoPay\Paymenter\LaravelBilling;
use StegoPay\Paymenter\LaravelSql;
use StegoPay\Paymenter\Logic;
use StegoPay\Paymenter\PaymenterStore;
use StegoPay\Paymenter\Store;

#[ExtensionMeta(
    name: 'StegoPay',
    description: 'Crypto payments through StegoPay. Customers pay on a hosted checkout; the money goes straight to your own wallets.',
    version: '0.2.0',
    author: 'StegoPay',
    url: 'https://stegopay.com',
)]
class StegoPay extends Gateway
{
    const NAME = 'StegoPay';
    const WEBHOOK_PATH = '/extensions/gateways/stegopay/webhook';

    /** @var callable|null  HTTP transport for tests: fn(method, url, headers, body): [status, body] */
    public $transport = null;

    /** @var callable  the clock, for tests */
    public $clock = 'time';

    /** @var Store|null  for tests */
    public $store = null;

    public function boot()
    {
        require __DIR__ . '/routes.php';
        View::addNamespace('gateways.stegopay', __DIR__ . '/resources/views');
    }

    public function getConfig($values = [])
    {
        $url = $this->webhookUrl();
        return [
            ['name' => 'setup', 'type' => 'placeholder',
             'label' => 'Set your StegoPay webhook URL to ' . $url . ' (test and live webhooks can share it). '
                 . 'Name this gateway "Cryptocurrency": that name is what customers see.'],
            ['name' => 'test_mode', 'label' => 'Test mode', 'type' => 'checkbox', 'database_type' => 'boolean', 'default' => false,
             'description' => 'Start payments with the test key. No real money moves.'],
            ['name' => 'live_api_key', 'label' => 'Live API key', 'type' => 'password', 'encrypted' => true, 'required' => false,
             'description' => 'stego_live_… from the StegoPay dashboard.'],
            ['name' => 'live_webhook_secret', 'label' => 'Live webhook signing secret', 'type' => 'password', 'encrypted' => true, 'required' => false],
            ['name' => 'test_api_key', 'label' => 'Test API key', 'type' => 'password', 'encrypted' => true, 'required' => false,
             'description' => 'stego_test_…'],
            ['name' => 'test_webhook_secret', 'label' => 'Test webhook signing secret', 'type' => 'password', 'encrypted' => true, 'required' => false],
            ['name' => 'accept_late', 'label' => 'Accept late payments', 'type' => 'checkbox', 'database_type' => 'boolean', 'default' => true,
             'description' => 'Mark the invoice paid when the full amount arrives after the 30-minute price quote ran out. Off: such payments are only logged.'],
            // A "hide" box, not a "show" one: Paymenter's edit form shows a setting a gateway never saved as unticked.
            ['name' => 'hide_powered_by', 'label' => 'Hide "Powered by StegoPay"', 'type' => 'checkbox', 'database_type' => 'boolean', 'default' => false,
             'description' => 'Unticked (default): customers see the amount, a "Continue to payment" button and a small "Powered by StegoPay" line under it before they go to the checkout. Ticked: no extra step, customers go straight to the checkout.'],
        ];
    }

    /** All settings, read here so Paymenter's config() resolves this gateway when called from the webhook route. */
    private function options(): array
    {
        $o = [];
        foreach (['test_mode', 'live_api_key', 'live_webhook_secret', 'test_api_key', 'test_webhook_secret', 'accept_late', 'api_base'] as $k) {
            $o[$k] = $this->config($k);
        }
        if ($o['accept_late'] === null) {
            unset($o['accept_late']);   // never saved (a gateway made before this setting existed): the default, on
        }
        $o['powered_by'] = $this->config('hide_powered_by') ? 'no' : 'yes';   // never saved: shown
        return $o;
    }

    /**
     * Start (or reuse) the checkout. With the "Powered by" line on (the default), the payment window shows the amount,
     * a "Continue to payment" button to the checkout and the line under it; switched off, the customer is sent
     * straight to the checkout. Apart from that line, nothing here names the payment company.
     *
     * @param  float  $total  Paymenter's remaining amount; the store reads it again from the invoice.
     * @return string|\Illuminate\Contracts\View\View  a URL Paymenter redirects to, or the view it shows
     */
    public function pay(Invoice $invoice, $total)
    {
        $s = Logic::settings($this->options());
        $back = route('invoices.show', $invoice);
        try {
            $url = Logic::startPayment((int) $invoice->id, ['success' => $back . '?checkPayment=true', 'cancel' => $back],
                                       $s, $this->client($s), $this->store(), ($this->clock)());
        } catch (\RuntimeException $e) {
            throw new DisplayException($e->getMessage());
        }
        if (!$s['powered_by']) {
            return $url;
        }
        return view('gateways.stegopay::pay', ['invoice' => $invoice, 'url' => $url, 'poweredBy' => Logic::poweredBy($s)]);
    }

    /** Signed webhooks from StegoPay (live and test share this URL). */
    public function webhook(Request $request)
    {
        $raw = (string) $request->getContent();
        $ts = $request->header('X-Stego-Timestamp');
        $sig = $request->header('X-Stego-Signature');
        $now = ($this->clock)();
        $s = Logic::webhookMode($this->options(), $raw, $ts, $sig, $now);
        [$code, $text] = $s === null ? [401, 'bad signature']
            : Logic::webhook($raw, $ts, $sig, $s, $this->client($s), $this->store(), $now);
        return response($text, $code)->header('Content-Type', 'text/plain');
    }

    /** The route only exists once a StegoPay gateway exists (boot() adds it), so the admin's first visit builds the URL by hand. */
    public function webhookUrl(): string
    {
        try {
            return route('extensions.gateways.stegopay.webhook');
        } catch (\Throwable $e) {
            return function_exists('url') ? url(self::WEBHOOK_PATH) : self::WEBHOOK_PATH;
        }
    }

    private function client(array $s): Client
    {
        return new Client($s['api'], $s['key'], $this->transport);
    }

    private function store(): Store
    {
        return $this->store ?? new PaymenterStore(new LaravelSql(), new LaravelBilling(self::NAME));
    }
}
