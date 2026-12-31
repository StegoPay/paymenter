<?php
/**
 * The gateway's logic, free of the billing system (that lives in the Store), so it can be tested on its own.
 *
 * Flow: paying an invoice creates (or reuses) a hosted-checkout payment priced in US dollars and sends the
 * customer there. Webhooks come back signed; a paid payment is read back through the API with our own key
 * before the invoice is credited, and each payment is recorded once.
 */

namespace StegoPay\Paymenter;

final class Logic
{
    const VERSION = '0.2.0';
    const POWERED_BY_URL = 'https://stegopay.com';
    const DEFAULT_API = 'https://api.stegopay.com';
    const MIN_USD = '0.50';
    const REUSE_SECONDS = 20 * 3600;   // payment links last 24 h; start a new one well before that
    const SIG_MAX_AGE = 300;
    const OPEN = ['open', 'pending', 'confirming', 'underpaid_pending'];

    /** The settings for one mode (the active one unless $test says), from the gateway's options. */
    public static function settings(array $o, ?bool $test = null): array
    {
        $yes = function ($v, string $default) {
            if (is_bool($v)) {
                return $v;
            }
            return in_array(strtolower(trim((string) ($v ?? $default))), ['yes', 'on', '1', 'true'], true);
        };
        if ($test === null) {
            $test = $yes($o['test_mode'] ?? null, 'no');
        }
        return [
            'test' => $test,
            'key' => trim((string) ($test ? ($o['test_api_key'] ?? '') : ($o['live_api_key'] ?? ''))),
            'secret' => trim((string) ($test ? ($o['test_webhook_secret'] ?? '') : ($o['live_webhook_secret'] ?? ''))),
            'accept_late' => $yes($o['accept_late'] ?? null, 'yes'),
            'powered_by' => $yes($o['powered_by'] ?? null, 'yes'),
            'api' => self::apiBase(trim((string) ($o['api_base'] ?? ''))),
        ];
    }

    /**
     * The small, muted "Powered by StegoPay" line shown under the payment option at checkout, or '' when the merchant
     * switched it off. Fixed HTML: nothing in it comes from the shop or the buyer.
     */
    public static function poweredBy(array $s): string
    {
        if (empty($s['powered_by'])) {
            return '';
        }
        return '<p class="crypto-powered-by" style="margin:4px 0 0;font-size:12px;line-height:1.4;opacity:.7">Powered by '
            . '<a href="' . self::POWERED_BY_URL . '" target="_blank" rel="noopener" style="color:inherit;text-decoration:underline">StegoPay</a></p>';
    }

    private static function apiBase(string $base): string
    {
        if (preg_match('#^https://[a-z0-9.-]+(:\d+)?$#i', $base)) {
            return $base;
        }
        // Local tests only: plain http to this machine, when the server's environment allows it.
        if (getenv('STEGOPAY_ALLOW_LOCAL_HTTP') === '1' && preg_match('#^http://127\.0\.0\.1:\d+$#', $base)) {
            return $base;
        }
        return self::DEFAULT_API;
    }

    /** Invoice amount -> US dollars. Throws \RuntimeException with a customer-safe message. */
    public static function toUsd(string $amount, string $currency, Store $w): string
    {
        if ($currency === 'USD') {
            return Money::norm($amount);
        }
        $rate = $w->usdRate($currency);
        if ($rate === null) {
            $w->log('error', 'no exchange rate from ' . $currency . ' to US dollars');
            throw new \RuntimeException('This payment method is not available for this invoice right now. Please try again later or contact us.');
        }
        return Money::toUsd(Money::norm($amount), $rate);
    }

    /**
     * The invoice's checkout link: a payment made for it in the last 20 hours with the same amounts and still
     * open, or a new one. Throws \RuntimeException with a customer-safe message.
     *
     * @param array $urls ['success' => back to the invoice after paying, 'cancel' => back to the invoice]
     */
    public static function startPayment(int $invoiceId, array $urls, array $s, Client $api, Store $w, int $now): string
    {
        if ($s['key'] === '' || $s['secret'] === '') {
            throw new \RuntimeException('This payment method is not set up yet. Please choose another one.');
        }
        $inv = $w->invoice($invoiceId);
        if (!$inv) {
            throw new \RuntimeException('Invoice not found.');
        }
        if (!$inv['payable']) {
            throw new \RuntimeException('This invoice is not awaiting payment.');
        }
        $amount = Money::norm($inv['due']);
        $currency = (string) $inv['currency'];
        $usd = self::toUsd($amount, $currency, $w);
        if (Money::cmp($usd, self::MIN_USD) < 0) {
            throw new \RuntimeException('This amount is too small to pay in crypto.');
        }

        $last = $w->lastPayment($invoiceId);
        if ($last && $last['amount_usd'] === $usd && $last['amount'] === $amount && $last['currency'] === $currency
            && $now - (int) $last['created_at'] < self::REUSE_SECONDS) {
            try {
                $p = $api->getPayment($last['payment_id']);
                if (in_array($p['status'] ?? '', self::OPEN, true)) {
                    return (string) $p['checkout_url'];
                }
            } catch (ApiError $e) {
                // fall through and start a new payment
            }
        }

        $body = [
            'amount_usd' => $usd,
            'description' => 'Invoice #' . $invoiceId,
            'metadata' => ['source' => $w->source(), 'invoice_id' => $invoiceId, 'amount' => $amount, 'currency' => $currency],
        ];
        foreach (['success' => 'success_url', 'cancel' => 'cancel_url'] as $k => $field) {
            if (isset($urls[$k]) && preg_match('#^https?://#i', (string) $urls[$k])) {
                $body[$field] = (string) $urls[$k];
            }
        }
        try {
            $p = $api->createPayment($body);
        } catch (ApiError $e) {
            $w->log('error', 'could not create the payment: ' . $e->getMessage(), ['invoice' => $invoiceId]);
            throw new \RuntimeException('Crypto payments are unavailable right now. Please try again in a few minutes.');
        }
        $w->savePayment($invoiceId, (string) $p['payment_id'], $usd, $amount, $currency, $now);
        $w->log('info', sprintf('payment %s started for invoice #%d: %s USD (%s %s)', $p['payment_id'], $invoiceId, $usd, $amount, $currency));
        return (string) $p['checkout_url'];
    }

    // ------------------------------------------------------------------ webhooks

    public static function verify(string $raw, ?string $ts, ?string $sig, string $secret, int $now): bool
    {
        return $secret !== '' && $ts !== null && $sig !== null && preg_match('/^\d{1,12}$/', $ts)
            && abs($now - (int) $ts) <= self::SIG_MAX_AGE
            && hash_equals(hash_hmac('sha256', $ts . '.' . $raw, $secret), strtolower(trim($sig)));
    }

    /** Settings of the mode (live or test) whose webhook secret signed this request, or null. */
    public static function webhookMode(array $o, string $raw, ?string $ts, ?string $sig, int $now): ?array
    {
        foreach ([false, true] as $test) {
            $s = self::settings($o, $test);
            if (self::verify($raw, $ts, $sig, $s['secret'], $now)) {
                return $s;
            }
        }
        return null;
    }

    /** Returns [http status, short text]. */
    public static function webhook(string $raw, ?string $ts, ?string $sig, array $s, Client $api, Store $w, int $now): array
    {
        if (!self::verify($raw, $ts, $sig, $s['secret'], $now)) {
            return [401, 'bad signature'];
        }
        $ev = json_decode($raw, true);
        if (!is_array($ev) || !is_string($ev['type'] ?? null) || !is_array($ev['data'] ?? null)) {
            return [400, 'bad body'];
        }
        $type = $ev['type'];
        if (strpos($type, 'payment.') !== 0) {
            return [200, 'ignored'];
        }
        $pid = (string) ($ev['data']['payment_id'] ?? '');
        if (!in_array($type, ['payment.paid', 'payment.paid_late'], true)) {
            $w->log('info', 'crypto payment ' . substr($type, 8), self::summary($ev['data']));
            return [200, 'noted'];
        }

        // Don't trust the webhook's copy: read the payment back with our own key.
        try {
            $p = $api->getPayment($pid);
        } catch (ApiError $e) {
            return [503, 'could not confirm the payment'];   // retried later
        }
        $status = (string) ($p['status'] ?? '');
        $meta = is_array($p['metadata'] ?? null) ? $p['metadata'] : [];
        $invoiceId = (int) ($meta['invoice_id'] ?? 0);
        if (!in_array($status, ['paid', 'paid_late'], true) || ($meta['source'] ?? null) !== $w->source() || $invoiceId <= 0
            || !is_string($meta['amount'] ?? null) || !is_string($meta['currency'] ?? null)) {
            $w->log('warning', 'webhook ignored: not a paid payment from this gateway', self::summary($p));
            return [200, 'ignored'];
        }
        if ($status === 'paid_late' && !$s['accept_late']) {
            $w->log('warning', 'paid in full after the price quote ran out; not applied (setting "Accept late payments" is off). '
                . 'Check the amount and add the payment by hand if it is right.', ['invoice' => $invoiceId] + self::summary($p));
            return [200, 'held for review'];
        }
        $amount = Money::norm($meta['amount']);
        $inv = $w->invoice($invoiceId);
        if (!$inv) {
            $w->log('error', 'paid, but the invoice no longer exists; add the payment by hand', ['invoice' => $invoiceId] + self::summary($p));
            return [200, 'invoice not found'];
        }
        if ($inv['currency'] !== $meta['currency']) {
            $w->log('error', 'paid, but the invoice\'s currency changed since the payment started; add the payment by hand',
                    ['invoice' => $invoiceId] + self::summary($p));
            return [200, 'needs review'];
        }
        if (!$w->claim($pid, $invoiceId, $now)) {
            return [200, 'already recorded'];
        }
        try {
            if ($inv['payable']) {
                $w->addPayment($invoiceId, $pid, $amount, $meta['currency']);
                $w->log('info', 'invoice #' . $invoiceId . ' paid: ' . $amount . ' ' . $meta['currency'], self::summary($p));
            } else {
                // Paid twice (two checkouts), or the invoice was cancelled: keep the money as account credit.
                $w->addCredit((int) $inv['client_id'], $pid, $amount, $meta['currency'],
                              'Crypto payment ' . $pid . ' for invoice #' . $invoiceId . ', which was already ' . $inv['status']);
                $w->log('warning', 'invoice #' . $invoiceId . ' was already ' . $inv['status'] . ': ' . $amount . ' '
                        . $meta['currency'] . ' added to the client\'s credit', self::summary($p));
            }
        } catch (\Throwable $e) {
            $w->unclaim($pid);
            $w->log('error', 'could not record the payment: ' . $e->getMessage(), ['invoice' => $invoiceId]);
            return [500, 'could not record'];
        }
        return [200, 'ok'];
    }

    public static function summary(array $d): array
    {
        $out = [];
        foreach (['payment_id', 'status', 'amount_usd', 'asset', 'amount', 'received', 'overpaid'] as $k) {
            if (isset($d[$k]) && is_scalar($d[$k])) {
                $out[$k] = (string) $d[$k];
            }
        }
        return $out;
    }
}
