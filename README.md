# Crypto payments for Paymenter (StegoPay)

Your customers pay invoices in crypto on a hosted checkout. The money goes straight to your own wallets; your
signer holds the keys. Invoices are paid only from signed webhooks, after the payment is read back through the API.

> **Beta.** Tested end to end in a real Paymenter 1.6.3 install against StegoPay in test mode. Start in test mode
> and tell us what breaks.

Requires Paymenter 1.x and PHP's `bcmath` extension.

## Install
1. Copy `extensions/Gateways/StegoPay/` into the same folder of your Paymenter install.
2. In the admin area, **Extensions > Gateways > New gateway**. Name it **Cryptocurrency** (that name is what customers
   see) and pick **StegoPay** as the gateway.
3. Tick **Test mode**, paste your test API key and test webhook signing secret, and save.
4. In the StegoPay dashboard, set the webhook URL to `https://<your Paymenter>/extensions/gateways/stegopay/webhook`
   (also shown on the gateway's settings). Test and live webhooks can share it.
5. Pay a test invoice, check it turns Paid, then add your live keys and untick test mode.

If the gateway doesn't show up in the list, run `php artisan optimize:clear`.

Customers pick "Cryptocurrency" (with a generic payment icon) and press Pay. The payment window then shows the amount,
a **Continue to payment** button and, under it, a small, muted "Powered by StegoPay" line that links to stegopay.com.
The button takes them to StegoPay's hosted checkout. Paymenter's list of payment methods has no room for that line, so
this one extra click is where it lives. It is on by default; tick **Hide "Powered by StegoPay"** and the step is
skipped: customers go straight to the checkout, with nothing that names StegoPay before it.

## Settings
| Setting | |
|---|---|
| Test mode | Start payments with the test key. No real money moves. |
| Live / test API key | `stego_live_…` / `stego_test_…` from the StegoPay dashboard. Stored encrypted. |
| Live / test webhook signing secret | From the webhook you set up in step 4. |
| Accept late payments | On (default): pay the invoice when the full amount arrives after the 30-minute price quote ran out. Off: such payments are only logged for you to check. |
| Hide "Powered by StegoPay" | Off (default): the amount, a "Continue to payment" button and the small "Powered by StegoPay" line under it, before the checkout. On: straight to the checkout. Gateways set up before version 0.2.0 show the line until you tick this. |

## Currencies
Payments are priced in US dollars. Paymenter keeps no exchange rates, so an invoice in another currency is converted
with the European Central Bank's daily rate from frankfurter.dev, cached for an hour. If no rate can be had, the
customer is told to try again later and the reason goes to Paymenter's log. The invoice is credited in its own
currency: a EUR 46.00 invoice is recorded as EUR 46.00.

## What happens when
| Case | Result |
|---|---|
| Customer picks Cryptocurrency and pays | A checkout for what remains on the invoice is created (USD 0.50 minimum) and they are sent to it (after **Continue to payment**, unless the "Powered by" line is hidden). Paying again reuses the same checkout while it is open and the amount is unchanged. |
| Paid in full | A succeeded transaction is added to the invoice; its transaction id is the StegoPay payment id, and Paymenter marks the invoice paid. This happens once, however often the webhook repeats. |
| Part of the invoice was paid another way meanwhile (credit, another gateway) | Only what is still owed goes on the invoice; the rest goes to the client's credit |
| Paid after the price quote ran out | Paid (setting **Accept late payments**); off: logged for you to check |
| Paid twice (two checkouts), or the invoice was cancelled meanwhile | Added to the client's credit, in the invoice's currency |
| Underpaid / expired / still confirming | Logged; the invoice stays unpaid |
| A webhook with a bad or old signature | Refused (HTTP 401) |
| StegoPay's API can't be reached when a payment arrives | Answered 503, and StegoPay sends the webhook again later |

Every step is written to Paymenter's log (`storage/logs`), lines starting with "StegoPay:".

**Refunds:** crypto can't be sent back from here. Refund from your wallet, then record it in Paymenter (or give the
client credit).

Saved payment methods (automatic charges) aren't supported: crypto can't be pulled from a wallet. Recurring invoices
are paid one by one like any other invoice.

## Changelog
See [CHANGELOG.md](CHANGELOG.md).

## Tests
```
php tests/run.php        # the shared core and the extension against a stand-in Paymenter; no Paymenter needed
```
`tests/e2e/send_webhook.php` posts a signed webhook to a local install, the way StegoPay does.

## License
Apache-2.0 (see [LICENSE](LICENSE)). Paymenter itself is MIT; an extension is a separate work that only calls
Paymenter's classes, and Apache-2.0 is compatible with MIT, so nothing in Paymenter requires another licence. Apache-2.0
matches the FOSSBilling gateway and adds an explicit patent grant.
