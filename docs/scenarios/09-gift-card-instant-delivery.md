# Scenario 9: gift card delivered instantly after payment

> **Not implemented yet.** Gift card issuance and online delivery do not exist in any of the
> packages: sCommerce has the Virtual product type (not shipped, no inventory), but nothing
> issues gift card codes or delivers them. This scenario will come with a future card. The
> steps below describe the intended behaviour; the stand does not run them.

**Will show:** a customer buys a gift card and receives a unique code right after the payment
is confirmed, on the thank-you page, in their account and by email, exactly once, whatever the
payment provider sends.

## Today

`bin/demo.sh order --items GIFT-25:1` sells the gift card as a Virtual product: the payment is
captured and the line is exported to Dolibarr as a service line
([scenario 8](08-mixed-order.md)). No code is created and nothing is sent to the customer.

## Intended steps

1. **Buy a gift card.** The customer orders `GIFT-50` (alone or with physical goods) and pays by
   card. No delivery method or address is asked for a gift-card-only order.

2. **Payment confirmed.** The signed `checkout.session.completed` arrives and aFina publishes
   `PaymentCaptured`, as in [scenario 1](01-card-payment-to-dolibarr.md).

3. **Code issued once.** A consumer of `PaymentCaptured` issues one unique code per gift card
   unit of the order (quantity 2 gives two codes), with its value and currency, and stores it
   with the order line. The code is issued only for a captured payment, never for a pending one.

4. **Shown and sent.** The thank-you page and the customer's account show the code(s) as soon
   as they exist; an email with the code goes to the order's email address (for guests too).

5. **Replay changes nothing.** Replaying the webhook (`bin/demo.sh replay`,
   [scenario 2](02-duplicate-webhook.md)) or a `payment_intent.succeeded` for the same payment
   issues no second code and sends no second email: issuance is keyed to the order line and
   the single `PaymentCaptured`.

6. **Accounting.** The Dolibarr export of the gift card line is unchanged in this scenario;
   voucher-specific tax treatment is a separate topic (see the limitations in scenario 8).

## What the demo will need

- The issuing package and its settings (code format, email template).
- A seed step for an email catcher (for example Mailpit) so the email can be shown.
- `bin/demo.sh status` lines for the issued codes and the sent email.
