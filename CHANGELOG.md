# Changelog

## 0.2.0 (2026-12-31)
- A small, muted "Powered by StegoPay" line, linking to stegopay.com. Paymenter's list of payment methods has no room
  for it, so after customers pick Cryptocurrency and press Pay, the payment window shows the amount, a
  **Continue to payment** button to the same hosted checkout as before, and the line under it.
- New setting **Hide "Powered by StegoPay"** (off by default, also for gateways set up before this version): tick it to
  skip the step and send customers straight to the checkout, as in 0.1.0.
- The payment method's name ("Cryptocurrency"), the gateway id and the webhook URL are unchanged.

## 0.1.0 (2026-12-31)
- First release: invoice payments in crypto through StegoPay's hosted checkout, paid from signed webhooks.
