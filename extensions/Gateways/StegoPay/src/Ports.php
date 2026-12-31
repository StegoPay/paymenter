<?php
/**
 * The two things the store needs from Paymenter, kept small so the store can be tested without Laravel.
 * Laravel.php has the real versions.
 */

namespace StegoPay\Paymenter;

/** Plain SQL on Paymenter's database. */
interface Sql
{
    /** Run a statement; returns the number of rows it changed. Throws on a duplicate key. */
    public function run(string $sql, array $params = []): int;

    /** The first column of the first row, or null. */
    public function one(string $sql, array $params = []);

    /** The first row as an array, or null. */
    public function row(string $sql, array $params = []): ?array;
}

/** Paymenter's invoices, credits, log, cache and HTTP client. */
interface Billing
{
    /** ['id', 'user_id', 'status' (pending, paid, cancelled, draft), 'remaining' (decimal string), 'currency'] or null. */
    public function invoice(int $id): ?array;

    /** Add a succeeded transaction to the invoice with the payment id as its transaction id (Paymenter marks it paid when nothing remains). */
    public function recordPayment(int $invoiceId, string $paymentId, string $amount): void;

    /** Add to the user's credit in that currency. */
    public function addCredit(int $userId, string $currency, string $amount): void;

    public function log(string $level, string $message, array $context = []): void;

    public function cacheGet(string $key): ?string;

    public function cachePut(string $key, string $value, int $seconds): void;

    /** [http status, body]; [0, ''] when the request failed. */
    public function httpGet(string $url): array;
}
