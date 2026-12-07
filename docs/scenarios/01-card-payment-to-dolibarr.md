# Scenario 1: card payment -> order paid -> Dolibarr sales order

**Shows:** the main path of the demo. A shop order is paid by card through Stripe Checkout, the
signed Stripe webhook makes aFina record the capture and publish `PaymentCaptured`, and
aDolibarr turns the paid order into a validated Dolibarr sales order.

**Needs:** a running stand (`bin/demo.sh up`). Sign-ins: `bin/demo.sh credentials`.

Run-specific values are written as placeholders: `DEMO-2xxx` is the order number
`bin/demo.sh order` prints, `#<id>` the sCommerce order id, `SO<yymm>-<nnnn>` the Dolibarr ref.

## Steps

1. **Place and pay an order.**

   ```bash
   bin/demo.sh order --items DEMO-MUG:1
   ```

   The tool creates the sCommerce order for the registered customer Jana with courier delivery,
   asks aFina to open the payment (aFinaStripe creates a Checkout Session on stripe-mock), pays
   with card 4242 and posts the `checkout.session.completed` Stripe would send, signed with the
   stand's `whsec_` secret. You should see:

   ```
   sCommerce: order DEMO-2xxx (#<id>), 15.90 EUR, courier, customer jana.test@example.test
     DEMO-MUG    x1   12.00 EUR  shipped
   aFina: payment <uuid> opened Checkout Session cs_test_... on stripe-mock (pending)
   Stripe: card 4242 PaymentIntent pi_...; signed checkout.session.completed -> HTTP 200
   aFina: PaymentCaptured <event id>
   == Order DEMO-2xxx (#<id>): 15.90 EUR, courier, jana.test@example.test, DEMO-MUG x1
     payment    captured, 15.90 EUR captured
     webhooks   checkout.session.completed done
     facts      1 (capture pi_...)
     events     1 PaymentCaptured
     delivery   succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 15.90 EUR incl. VAT, ref_ext evo:default:order:<id>; orders with this ref_ext: 1
       SHIPPING     Delivery                     x1      3.90 EUR  service
       DEMO-MUG     Ceramic mug Tatra            x1     12.00 EUR  product
   ```

   15.90 EUR is the mug (12.00) plus the courier fee (3.90).

2. **See the order in the shop.** Open <http://localhost:8621/manager/>, sign in as `admin`,
   choose **Commerce** in the manager menu, then **Orders**. Demo orders are test orders: click
   **Test orders** above the list. Order `#<id>` is there with customer Jana Testova and 15.90.
   Open it to see the line `DEMO-MUG` and the courier delivery.

3. **See the sales order in Dolibarr.** Open <http://localhost:8622/commande/list.php> and sign
   in as `admin`. The newest sales order `SO<yymm>-<nnnn>` is **Validated**, for the thirdparty
   Jana Testova, with the lines `DEMO-MUG` and `SHIPPING`. The order card
   (`http://localhost:8622/commande/card.php?id=<n>`, printed by the tool) shows:
   - *Ref. customer* `<id>`: the sCommerce order id (aDolibarr uses the id because the order
     snapshot carries no separate business reference). The external ref
     `evo:default:order:<id>`, which aDolibarr uses to find the order again, is not shown on the
     card; the tool prints it;
   - *Payment method* **Credit card** (mapping `payment_method` card -> CB) and *Shipping method*
     **Generic transport service** (mapping `shipping_method` courier -> TRANS);
   - on the order's **Notes** tab: a public note with the delivery address, and a private note
     `EVO order <id> (#<id>)`, `Payment method: card`.

4. **Check the bookkeeping again at any time.**

   ```bash
   bin/demo.sh status DEMO-2xxx
   ```

   prints the same block as step 1, read fresh from aFina and Dolibarr.

## What happened inside

| Step | Where | Record |
|---|---|---|
| order saved | sCommerce `s_orders` | aFina publishes `OrderCreated` from the model event |
| payment opened | aFina `afina_payments` | status `pending`, `remote_payment_id` = the Checkout Session id |
| webhook | aFina `afina_finance_webhook_receipts` | one receipt per Stripe event id, status `done` |
| capture | aFina `afina_transactions` | one capture fact, identity = the PaymentIntent id |
| event | aFina `afina_events` | one `PaymentCaptured` (outbox) |
| export | aFina `afina_deliveries` | consumer `adolibarr/<connection>/test/orders.v1`, `succeeded` |
| link | aFina `afina_external_refs` | `sales_order` -> the Dolibarr order id |

The worker container runs `php artisan afina:deliver` every 5 seconds; the tool also runs it
right after the webhook, so the export is done when the command returns.

## Variations

- Guest checkout: `bin/demo.sh order --items DEMO-TEE:1 --guest` (customer Peter Guest, no EVO
  account; aDolibarr creates a thirdparty from the order's contact data).
- Store pickup instead of courier: [scenario 7](07-physical-order-with-delivery.md).
- Physical goods with a gift card: [scenario 8](08-mixed-order.md).
