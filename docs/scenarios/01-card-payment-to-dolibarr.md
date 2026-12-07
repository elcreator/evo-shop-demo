# Scenario 1: card payment -> order paid -> Dolibarr sales order

**Shows:** the main path of the demo. Jana orders on the storefront and pays by card on Stripe
Checkout (the local mock). The mock returns her to the thank-you page and posts the signed
`checkout.session.completed`. aFina records one capture and publishes `PaymentCaptured`. The
worker writes the sCommerce ledger row, and aDolibarr exports the fully paid order as a
validated Dolibarr sales order.

**Needs:** a running stand (`bin/demo.sh up`). Sign-ins: `bin/demo.sh credentials`.

Run-specific values are written as placeholders:

- `HOME-1xxx`: the order number `bin/demo.sh order` prints;
- `#<id>`: the sCommerce order id;
- `SO<yymm>-<nnnn>` and `#<n>`: the Dolibarr ref and id;
- `<uuid>`: aFina payment ids and the Dolibarr connection id in consumer names;
- `<identifier>`: the order's long random identifier in the thank-you URL;
- `cs_test_...`: the Checkout Session id.

**Reading the output.** Every `bin/demo.sh` command runs in a one-off seed container, so its
output starts with two `Container evo-shop-demo-evo-seed-run-... Creating/Created` lines. The
output blocks in these scenarios leave them out.

## Steps

1. **Place and pay an order.**

   ```bash
   bin/demo.sh order --items HOME-MUG:1
   ```

   The command acts like Jana's browser on <http://localhost:8621/>:
   - it signs in, puts one mug in the cart and opens `/checkout/`;
   - it posts the checkout form with courier delivery and the payment method **Card**;
   - the checkout answers with a redirect to the Checkout mock (`:8624/pay/cs_test_...`);
   - it presses **Pay** there with card 4242;
   - it waits until the worker has delivered the event.

   You should see:

   ```
     storefront: order HOME-1xxx placed (test, 16.80 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8624/pay/cs_test_...
     Stripe mock: paid, the customer returns to http://localhost:8621/thank-you/?order=<identifier>
     Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
   == Order HOME-1xxx (#<id>, test): 16.80 EUR, courier, jana.test@example.test, HOME-MUG x1
     aFina      payment <uuid> card captured 16.80 EUR
     ledger     stripe-test captured 16.80; captured 16.80, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 2 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 16.80 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       HOME-MUG          Stoneware mug Tatra                x1     12.90 EUR  VAT 20 %
       SHIPPING          Delivery                           x1      3.90 EUR  VAT 20 %
     Dolibarr   http://localhost:8622/commande/card.php?id=<n>
   ```

   16.80 EUR is the mug (12.90) plus the courier fee (3.90). The order is a **test** order
   because Jana is a trusted test customer. The payment therefore went through the Stripe
   **test** connection, and the ledger row is `stripe-test`.

   The aDolibarr delivery usually shows **2 attempts**. aFina hands the same `PaymentCaptured`
   to all three consumers at once, and aDolibarr exports only orders that the shop has recorded
   as fully paid. When it runs before the sCommerce ledger consumer, it retries with
   `AWAITING_PAYMENT_RECORD` and succeeds a few seconds later. Seen with `--no-wait`, right
   after the payment:

   ```
     delivery   adolibarr/<uuid>/test/orders.v1 retry after 1 attempt(s) (next attempt <time> UTC) - RetryableIntegrationException: AWAITING_PAYMENT_RECORD: the shop has not recorded this payment of order <id> yet.
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     Dolibarr   no sales order
   ```

2. **See what the customer saw.** Open the thank-you URL that the command printed. The page
   needs no sign-in; the identifier in the URL is the key:

   ```
   Thank you, your order is paid
   Order HOME-1xxx.
   Order HOME-1xxx TEST
   Paid
   1 × Stoneware mug Tatra HOME-MUG 12.90 €
   Delivery: courier 3.90 €
   Total 16.80 €
   Payments
   stripe-test captured 16.80 €
   ```

   The stand sends no order confirmation mail; Mailpit receives only gift card mails
   ([scenario 9](09-gift-card-instant-delivery.md)).

   Sign in on <http://localhost:8621/login/> as Jana. <http://localhost:8621/account/> then lists
   the order with the same lines and payments.

3. **See the order in the shop manager.**
   - Open <http://localhost:8621/manager/> and sign in as `admin`.
   - Choose **Commerce** in the top menu. It opens on the sCommerce **Dashboard**.
   - Click the **Orders** tab. The list opens on **live** orders, where only the guest order
     `#1005` is listed.
   - Click **Test orders: N** above the list. The new order is there as `#1xxx`, Jana Testova,
     16.80 EUR, status *New*, payment *Paid*, delivery *Courier*.
   - Open the order. **Payments** shows one row: `final`, `captured`, 16.80 EUR, provider
     `stripe-test`, reference `pi_local_...`. **Additional order data** shows
     `integration.environment : test`.

4. **See the sales order in Dolibarr.** Open <http://localhost:8622/commande/list.php> and sign
   in as `admin`. The newest sales order `SO<yymm>-<nnnn>` is **Validated**, for the thirdparty
   Jana Testova, with the lines `HOME-MUG` and `SHIPPING`. Open its card (the command prints the
   URL). It shows:
   - *Ref. customer* `1xxx`, the order number without the `HOME-` prefix. The external ref
     `evo:default:order:<id>`, which aDolibarr uses to find the order again, is not shown on
     the card; the command prints it.
   - *Payment method* **Credit card**, from the mapping `payment_method` card -> CB.
   - *Shipping method* **Generic transport service**, from the mapping `shipping_method`
     courier -> TRANS.
   - On the **Notes** tab, the private note `EVO order 1xxx (#<id>)` and
     `Payment method: card`, and the public note with the delivery address
     (see [scenario 7](07-physical-order-with-delivery.md)).

5. **Check the bookkeeping again at any time.**

   ```bash
   bin/demo.sh status HOME-1xxx
   ```

   This prints the same `== Order` block as step 1, read fresh from the shop, aFina and
   Dolibarr. `status` also accepts the seeded orders, for example `bin/demo.sh status HOME-1001`
   (two mugs and a sand towel, 53.70 EUR).

## What happened inside

| Step | Where | Record |
|---|---|---|
| order placed | sCommerce `s_orders` | `meta.integration.environment = test`; aFina publishes `OrderCreated` |
| payment opened | aFina `afina_payments` | `pending`, `remote_payment_id` = the Checkout Session id |
| webhook | aFina `afina_finance_webhook_receipts` | one receipt per Stripe event id, status `done` |
| capture | aFina `afina_transactions` | one `capture`, identified by the PaymentIntent id |
| event | aFina `afina_events` | one `PaymentCaptured` (outbox) |
| ledger | sCommerce `s_order_payments` | `stripe-test captured 16.80`, delivered by `afina/scommerce/ledger.v1` |
| export | aFina `afina_deliveries` | `adolibarr/<uuid>/test/orders.v1`, `succeeded` |
| link | aFina `afina_external_refs` | `sales_order` -> the Dolibarr order id |

The worker container runs `php artisan afina:deliver` every 5 seconds. The command also runs it
while it waits, so the export is normally done when the command returns.

## Variations

- **Guest checkout.** A guest order is a **live** order. The seed placed one, `HOME-1005`
  (Peter Guest), and it was refused:

  ```
  == Order HOME-1005 (#5, live): 12.90 EUR, pickup, peter.guest@example.test, HOME-MUG x1
    checkout   payment method afina_<uuid>_card: The payment provider declined the payment. (AFINA_PAYMENT_DECLINED)
    aFina      payment <uuid> card failed 12.90 EUR
    ledger     no payments; captured 0.00, outstanding 12.90 EUR
    Dolibarr   no sales order
  ```

  In **Modules > aFina > Payments**, this payment shows `stripe · live · final · card` and
  `Failed: invalid_return_url (create)`.
- Store pickup and colour variants: [scenario 7](07-physical-order-with-delivery.md).
- SEPA Direct Debit: [scenario 11](11-sepa-debit.md).
