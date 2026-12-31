<?php
/**
 * Store backed by Paymenter: its invoices and credits (through Billing) and a small table of our own payments.
 */

namespace StegoPay\Paymenter;

final class PaymenterStore implements Store
{
    const TABLE = 'stegopay_payments';
    const RATES = 'https://api.frankfurter.dev/v1/latest';   // European Central Bank reference rates, daily
    const RATE_TTL = 3600;

    /** @var Sql */
    private $sql;
    /** @var Billing */
    private $billing;

    public function __construct(Sql $sql, Billing $billing)
    {
        $this->sql = $sql;
        $this->billing = $billing;
        self::ensureTable($sql);
    }

    public static function ensureTable(Sql $sql): void
    {
        // Portable SQL (MySQL, MariaDB, SQLite). The unique key doubles as the index for lookups by invoice.
        $sql->run('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' ('
            . 'payment_id VARCHAR(64) NOT NULL PRIMARY KEY, '
            . 'invoice_id BIGINT NOT NULL, '
            . 'amount_usd DECIMAL(18,2) NULL, '
            . 'amount DECIMAL(18,2) NULL, '
            . 'currency VARCHAR(3) NULL, '
            . 'created_at BIGINT NOT NULL, '
            . 'recorded_at BIGINT NULL, '
            . 'UNIQUE (invoice_id, payment_id))');
    }

    public function source(): string
    {
        return 'paymenter';
    }

    public function invoice(int $id): ?array
    {
        $inv = $this->billing->invoice($id);
        if (!$inv) {
            return null;
        }
        $remaining = (float) $inv['remaining'];
        return [
            'id' => (int) $inv['id'],
            'client_id' => (int) $inv['user_id'],
            'status' => (string) $inv['status'],
            'payable' => $inv['status'] === 'pending' && $remaining > 0,
            'due' => number_format(max(0, $remaining), 2, '.', ''),
            'remaining' => $remaining,
            'currency' => strtoupper((string) $inv['currency']),
        ];
    }

    /** Paymenter keeps no exchange rates, so: the European Central Bank's daily rate, cached for an hour. */
    public function usdRate(string $currency): ?string
    {
        if (!preg_match('/^[A-Z]{3}$/', $currency)) {
            return null;
        }
        $key = 'stegopay_usd_per_' . strtolower($currency);
        $cached = $this->billing->cacheGet($key);
        if (is_string($cached) && preg_match('/^\d+(\.\d+)?$/', $cached)) {
            return $cached;
        }
        [$status, $body] = $this->billing->httpGet(self::RATES . '?base=' . $currency . '&symbols=USD');
        $usd = $status === 200 ? (json_decode((string) $body, true)['rates']['USD'] ?? null) : null;
        if (!is_numeric($usd) || (float) $usd <= 0) {
            $this->log('error', 'exchange rate lookup failed for ' . $currency, ['http' => $status]);
            return null;
        }
        $rate = rtrim(rtrim(sprintf('%.8F', (float) $usd), '0'), '.');
        $this->billing->cachePut($key, $rate, self::RATE_TTL);
        return $rate;
    }

    public function lastPayment(int $invoiceId): ?array
    {
        $row = $this->sql->row('SELECT * FROM ' . self::TABLE
            . ' WHERE invoice_id = ? AND amount IS NOT NULL ORDER BY created_at DESC LIMIT 1', [$invoiceId]);
        if (!$row) {
            return null;
        }
        return ['payment_id' => (string) $row['payment_id'], 'amount_usd' => Money::norm($row['amount_usd']),
                'amount' => Money::norm($row['amount']), 'currency' => (string) $row['currency'],
                'created_at' => (int) $row['created_at']];
    }

    public function savePayment(int $invoiceId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void
    {
        $this->sql->run('INSERT INTO ' . self::TABLE
            . ' (payment_id, invoice_id, amount_usd, amount, currency, created_at) VALUES (?, ?, ?, ?, ?, ?)',
            [$paymentId, $invoiceId, $amountUsd, $amount, $currency, $now]);
    }

    public function claim(string $paymentId, int $invoiceId, int $now): bool
    {
        $n = $this->sql->run('UPDATE ' . self::TABLE . ' SET recorded_at = ? WHERE payment_id = ? AND recorded_at IS NULL', [$now, $paymentId]);
        if ($n === 1) {
            return true;
        }
        if ($this->sql->one('SELECT 1 FROM ' . self::TABLE . ' WHERE payment_id = ?', [$paymentId])) {
            return false;   // already recorded
        }
        try {   // a payment this install didn't save (e.g. lost row): the primary key lets only one caller in
            $this->sql->run('INSERT INTO ' . self::TABLE . ' (payment_id, invoice_id, created_at, recorded_at) VALUES (?, ?, ?, ?)',
                            [$paymentId, $invoiceId, $now, $now]);
            return true;
        } catch (\Exception $e) {
            return false;
        }
    }

    public function unclaim(string $paymentId): void
    {
        $this->sql->run('UPDATE ' . self::TABLE . ' SET recorded_at = NULL WHERE payment_id = ?', [$paymentId]);
    }

    /**
     * The payment goes on the invoice. If part of the invoice was paid another way meanwhile (credit, another
     * gateway), only what is still owed goes on it and the rest becomes credit, so the invoice never shows overpaid.
     */
    public function addPayment(int $invoiceId, string $paymentId, string $amount, string $currency): void
    {
        $inv = $this->invoice($invoiceId);
        $owed = Money::norm(number_format(max(0, (float) ($inv['remaining'] ?? 0)), 2, '.', ''));
        if (Money::cmp($amount, $owed) <= 0) {
            $this->billing->recordPayment($invoiceId, $paymentId, $amount);
            return;
        }
        $extra = Money::round(bcsub($amount, $owed, 2));
        if (Money::cmp($owed, '0') > 0) {
            $this->billing->recordPayment($invoiceId, $paymentId, $owed);
        }
        $this->billing->addCredit((int) $inv['client_id'], $currency, $extra);
        $this->log('warning', 'invoice #' . $invoiceId . ' needed only ' . $owed . ' ' . $currency . ' of payment ' . $paymentId
            . '; the other ' . $extra . ' ' . $currency . ' was added to the client\'s credit');
    }

    public function addCredit(int $clientId, string $paymentId, string $amount, string $currency, string $description): void
    {
        $this->billing->addCredit($clientId, $currency, $amount);
    }

    public function log(string $level, string $message, array $context = []): void
    {
        $this->billing->log(in_array($level, ['info', 'warning', 'error'], true) ? $level : 'info', 'StegoPay: ' . $message, $context);
    }
}
