# Scenario 2: duplicate webhook and replay give one payment and one Dolibarr order

**Shows:** Stripe delivers webhooks at least once and retries them; it also sends
`payment_intent.succeeded` next to `checkout.session.completed` for the same payment. None of
this may record money twice or create a second sales order.

**Needs:** a running stand and a paid order, for example from [scenario 1](01-card-payment-to-dolibarr.md).
`DEMO-2xxx` below is that order's number (any `DEMO-…` order works, also `DEMO-1001`).

## Steps

1. **Note the starting point.**

   ```bash
   bin/demo.sh status DEMO-2xxx
   ```

   ```
     webhooks   checkout.session.completed done
     facts      1 (capture pi_...)
     events     1 PaymentCaptured
     delivery   succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, ... orders with this ref_ext: 1
   ```

2. **Replay the webhooks.**

   ```bash
   bin/demo.sh replay DEMO-2xxx
   ```

   The tool posts two requests to the webhook endpoint, each with a fresh valid
   `Stripe-Signature`:
   - the stored `checkout.session.completed`, byte for byte (a Stripe retry: same event id,
     same body);
   - a `payment_intent.succeeded` for the same PaymentIntent (another event id, carrying the
     `afina_payment_id` metadata the Checkout Session copied onto the intent).

   You should see:

   ```
   Stripe retry: the same checkout.session.completed (same event id and body) -> HTTP 200
   Stripe: payment_intent.succeeded for pi_... (another event id, same PaymentIntent) -> HTTP 200
   == Order DEMO-2xxx (#<id>): ...
     payment    captured, 15.90 EUR captured
     webhooks   checkout.session.completed done; payment_intent.succeeded done
     facts      1 (capture pi_...)
     events     1 PaymentCaptured
     delivery   succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, ... orders with this ref_ext: 1
   ```

   Both requests are answered 200, so Stripe stops retrying. There is one receipt per Stripe
   event id, still **one** capture fact, **one** `PaymentCaptured`, the same single delivery,
   and Dolibarr holds **one** order with this `ref_ext`.

3. **Run it again.** `bin/demo.sh replay DEMO-2xxx` a second time gives exactly the same
   output: the counts do not move.

4. **Check Dolibarr.** <http://localhost:8622/commande/list.php> still lists one sales order
   for this payment; no new order appeared.

## Why it holds

- **Receipts** are unique per provider, account, environment and Stripe event id. The retry of
  the same event id with the same body finds its receipt and is answered 200 without new work.
  (The same event id with a *different* body would be quarantined, never applied.)
- **Facts** are identified by the PaymentIntent id on both paths:
  `checkout.session.completed` and `payment_intent.succeeded` both yield the capture
  `pi_...`, so the second one is a duplicate of the first.
- **Events** are published only for a new fact, so there is one `PaymentCaptured`.
- **Export**: with one event there is one delivery to aDolibarr. aDolibarr also keeps the link
  to the Dolibarr order (`afina_external_refs`) and, after an attempt with an unclear outcome,
  looks the order up by `ref_ext` before creating one, so a redelivery adopts the existing
  order instead of making a second.
