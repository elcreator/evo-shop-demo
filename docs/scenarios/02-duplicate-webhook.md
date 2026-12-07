# Scenario 2: duplicate webhook and replay give one payment and one Dolibarr order

**Shows:** Stripe delivers webhooks at least once and retries them. A retry of a webhook that was
already processed must not record money twice, publish a second `PaymentCaptured` or create a
second sales order.

**Needs:** a running stand and a paid order, for example from
[scenario 1](01-card-payment-to-dolibarr.md). `HOME-1xxx` below is that order's number. Any paid
card or SEPA order works, the seeded `HOME-1001` too. Placeholders and trimmed output: see
scenario 1.

## Steps

1. **Note the starting point.**

   ```bash
   bin/demo.sh status HOME-1xxx
   ```

   ```
   == Order HOME-1xxx (#<id>, test): 16.80 EUR, courier, jana.test@example.test, HOME-MUG x1
     aFina      payment <uuid> card captured 16.80 EUR
     ledger     stripe-test captured 16.80; captured 16.80, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 2 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 16.80 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       ...
   ```

2. **Replay the webhook.**

   ```bash
   bin/demo.sh replay HOME-1xxx
   ```

   The command reads the last webhook that the Checkout mock sent for the order's Checkout
   Session. It posts the same body again to aFina's webhook endpoint, with a fresh, valid
   `Stripe-Signature`. To aFina this is exactly a Stripe retry: the same event id and the same
   body. You should see:

   ```
   Stripe retry: the same checkout.session.completed (same event id and body, new signature) -> HTTP 200 {"status":"duplicate"}
   == Order HOME-1xxx (#<id>, test): 16.80 EUR, courier, jana.test@example.test, HOME-MUG x1
     aFina      payment <uuid> card captured 16.80 EUR
     ledger     stripe-test captured 16.80; captured 16.80, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 2 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, ...
   ```

   aFina answers **200** with `{"status":"duplicate"}`. A 200 tells Stripe to stop retrying.
   Nothing else moves: the ledger still holds one row, the delivery lines and attempt counts
   are unchanged, and the Dolibarr order is the same.

3. **Run it again.** A second `bin/demo.sh replay HOME-1xxx` gives exactly the same output.

4. **A SEPA order.** For a SEPA order the last webhook is the second one,
   `checkout.session.async_payment_succeeded` ([scenario 11](11-sepa-debit.md)):

   ```bash
   bin/demo.sh replay HOME-1004
   ```

   ```
   Stripe retry: the same checkout.session.async_payment_succeeded (same event id and body, new signature) -> HTTP 200 {"status":"duplicate"}
   ```

5. **Check Dolibarr.** <http://localhost:8622/commande/list.php> lists one sales order per shop
   order. Search the list for *Ref. customer* `1xxx`: there is still exactly one.

## Why it holds

- **Receipts.** aFina stores one receipt per provider event id
  (`afina_finance_webhook_receipts`). A webhook whose event id and body match a stored receipt
  is answered 200 `duplicate` without new work. On the stand the table holds one row per event
  the mock sent, however often you replay.
- **Facts.** A capture is identified by the PaymentIntent id. A second message about the same
  PaymentIntent would find the same fact (`afina_transactions` holds one `capture` per payment).
- **Events.** `PaymentCaptured` is published only for a new fact, so there is one event per
  capture, and one delivery per consumer.
- **Export.** aDolibarr keeps the link to the Dolibarr order (`afina_external_refs`) and gives
  the order the `ref_ext` `evo:default:order:<id>`. On the walk, after replays of card and SEPA
  orders and a Dolibarr outage ([scenario 3](03-dolibarr-unreachable.md)), Dolibarr held 17
  sales orders with 17 distinct `ref_ext` values.
