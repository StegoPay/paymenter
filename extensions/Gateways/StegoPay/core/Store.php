<?php
/**
 * Everything the gateway needs from the billing system, behind one interface so the logic can be tested
 * without it.
 */

namespace StegoPay\Paymenter;

interface Store
{
    /** Short name of the billing system, written into each payment's metadata so payments made by other software are ignored. */
    public function source(): string;

    /**
     * ['id', 'client_id', 'status', 'payable' (bool: awaiting payment), 'due' (decimal string still to pay),
     *  'currency' (code)] or null.
     */
    public function invoice(int $id): ?array;

    /** US dollars per one unit of $currency, as a plain decimal string, or null when no rate can be had right now. */
    public function usdRate(string $currency): ?string;

    /** The newest payment this gateway made for the invoice: ['payment_id', 'amount_usd', 'amount', 'currency', 'created_at' (unix)] or null. */
    public function lastPayment(int $invoiceId): ?array;

    public function savePayment(int $invoiceId, string $paymentId, string $amountUsd, string $amount, string $currency, int $now): void;

    /** Atomically mark a payment as recorded. True only for the one caller that gets to record it. */
    public function claim(string $paymentId, int $invoiceId, int $now): bool;

    /** Undo claim() when recording failed, so a retried webhook can try again. */
    public function unclaim(string $paymentId): void;

    /** Record the payment against the invoice in the invoice's currency, with the payment id as the transaction id. */
    public function addPayment(int $invoiceId, string $paymentId, string $amount, string $currency): void;

    /** Add money to the client's account credit (paid twice, or the invoice was cancelled meanwhile). */
    public function addCredit(int $clientId, string $paymentId, string $amount, string $currency, string $description): void;

    /** The billing system's log. $level: info, warning or error. */
    public function log(string $level, string $message, array $context = []): void;
}
