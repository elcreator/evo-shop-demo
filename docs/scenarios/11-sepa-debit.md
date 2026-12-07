# Scenario 11: SEPA Direct Debit (asynchronous)

**Shows:** with SEPA Direct Debit, Stripe completes the Checkout Session before the money
arrives. The order may count as paid only when the bank confirms the debit.

| Webhook | aFina | Shop ledger | Dolibarr |
|---|---|---|---|
| `checkout.session.completed` (`payment_status: unpaid`) | payment stays `pending` | no row | no order |
| `checkout.session.async_payment_succeeded` | one capture, `PaymentCaptured` | `stripe-test captured` | sales order with payment type *Direct Debit* |

**Needs:** a running stand. Placeholders and trimmed output: see
[scenario 1](01-card-payment-to-dolibarr.md). The seeded `HOME-1004` (cushion, courier) was paid
this way: `bin/demo.sh status HOME-1004`.

At Stripe the debit takes several business days. The Checkout mock makes it a second button,
so you decide when the bank confirms.

## Steps

### A. In one go

1. **Order and pay by SEPA.**

   ```bash
   bin/demo.sh order --items HOME-TOWEL-WHITE:1 --method sepa_debit
   ```

   The command presses **Pay** on the Checkout mock (IBAN `DE89 3704 0044 0532 0130 00`), then
   at once the bank's confirmation:

   ```
     storefront: order HOME-1xxx placed (test, 27.90 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8624/pay/cs_test_...
     Stripe mock: paid, the customer returns to http://localhost:8621/thank-you/?order=<identifier>
     Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
     Stripe mock: signed checkout.session.async_payment_succeeded -> aFina webhook HTTP 200
   == Order HOME-1xxx (#<id>, test): 27.90 EUR, courier, jana.test@example.test, HOME-TOWEL-WHITE x1
     aFina      payment <uuid> sepa_debit captured 27.90 EUR
     ledger     stripe-test captured 27.90; captured 27.90, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 2 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 27.90 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       HOME-TOWEL-WHITE  Waffle cotton towel, chalk white   x1     24.00 EUR  VAT 20 %
       SHIPPING          Delivery                           x1      3.90 EUR  VAT 20 %
   ```

   Two signed webhooks, one capture. Unlike a card payment, the mock keeps a SEPA customer on
   its page after **Pay** and sends her back to the thank-you page only after the bank's
   confirmation.

### B. Step by step, as a browser

2. **Place the order.** Sign in on <http://localhost:8621/login/> as Jana, put the cushion
   (<http://localhost:8621/bedroom/home-cushion/>) in the cart, open `/checkout/`, choose
   **SEPA Direct Debit** and place the order. The browser goes to the Checkout mock:

   ```
   Stripe Checkout · local mock
   Order <id>
   33.80 EUR
   SEPA Direct Debit
   IBAN DE89 3704 0044 0532 0130 00
   Demo customer
   [Pay 33.80 EUR]  [Cancel and return to the shop]
   ```

   Without a browser, `bin/demo.sh order --items HOME-CUSHION:1 --method sepa_debit --unpaid`
   places the same order and stops at this page (open the `redirect` URL it prints).

   Run `bin/demo.sh status HOME-1xxx`. The order number is the newest order in Jana's account,
   <http://localhost:8621/account/>.

   ```
   == Order HOME-1xxx (#<id>, test): 33.80 EUR, courier, jana.test@example.test, HOME-CUSHION x1
     aFina      payment <uuid> sepa_debit pending (awaiting_customer) 33.80 EUR
     ledger     no payments; captured 0.00, outstanding 33.80 EUR
     Dolibarr   no sales order
   ```

   `awaiting_customer` is aFina's `pending_stage`: the payment page is open and nothing was
   submitted yet. A customer who leaves the page here and opens the thank-you page
   (`/thank-you/?order=<identifier>`) reads:

   ```
   Thank you, your order is placed
   Order HOME-1xxx. The payment was not completed yet.
   Pay 33.80 € with another method
   ```

3. **Press Pay.** The mock posts `checkout.session.completed` with `payment_status: unpaid` and
   stays on its page:

   ```
   Mandate accepted. The debit is processing; at Stripe this takes several business days.
   [Bank confirms the debit (send async_payment_succeeded)]
   Webhook checkout.session.completed signed and posted to the shop: HTTP 200
   ```

   Nothing is captured yet: `status` shows `sepa_debit pending (processing)`, `no payments` and
   `no sales order`. The order's thank-you page (`/thank-you/?order=<identifier>`) says:

   ```
   Thank you, your order is placed
   Order HOME-1xxx. Your payment is on its way: your bank is confirming it, and this page shows the order as paid once it has.
   Order HOME-1xxx TEST
   Awaiting payment
   ```

   There is no *Pay with another method* button any more: the debit is on its way, and a second
   payment would charge the customer twice.

4. **Press "Bank confirms the debit".** The mock posts
   `checkout.session.async_payment_succeeded` and sends the browser to
   `http://localhost:8621/thank-you/?order=<identifier>` (HTTP 303). A few seconds later:

   ```
   == Order HOME-1xxx (#<id>, test): 33.80 EUR, courier, jana.test@example.test, HOME-CUSHION x1
     aFina      payment <uuid> sepa_debit captured 33.80 EUR
     ledger     stripe-test captured 33.80; captured 33.80, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 retry after 1 attempt(s) (next attempt <time> UTC) - RetryableIntegrationException: AWAITING_PAYMENT_RECORD: the shop has not recorded this payment of order <id> yet.
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   no sales order
   ```

   and after the next attempt (seconds later):

   ```
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 2 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 33.80 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       HOME-CUSHION      Linen cushion cover                x1     29.90 EUR  VAT 20 %
       SHIPPING          Delivery                           x1      3.90 EUR  VAT 20 %
   ```

5. **Check the payment.** In **Modules > aFina > Payments** the payment reads
   `33.80 EUR · captured`, `stripe · test · final · sepa_debit`, *Provider id* `cs_test_...`.
   It has one fact, `capture 33.80 EUR`, and under *In connected services* the Dolibarr
   `sales_order`. The Dolibarr order has payment type **Direct Debit** (mapping
   `payment_method` sepa_debit -> PRE).

6. **Replay the confirmation.** `bin/demo.sh replay HOME-1xxx` re-posts the last webhook, the
   `async_payment_succeeded`:

   ```
   Stripe retry: the same checkout.session.async_payment_succeeded (same event id and body, new signature) -> HTTP 200 {"status":"duplicate"}
   ```

   There is still one capture ([scenario 2](02-duplicate-webhook.md)).

## Why it holds

- **Captured means money.** `checkout.session.completed` with `payment_status: unpaid` leaves
  the payment `pending`, without a fact. Only `async_payment_succeeded` gives the capture and
  `PaymentCaptured`. Everything driven by that event waits for the bank: the ledger row, gift
  card codes and the Dolibarr export.
- **Two events, one capture.** The two webhooks have their own event ids and receipts
  (`afina_finance_webhook_receipts` shows `checkout.session.completed` and
  `checkout.session.async_payment_succeeded`, both `done`).

## Note

While the debit is processing, the shop's ledger has no payment yet. aFina's payment stays
`pending` until the bank confirms, and its `pending_stage` tells the two halves apart:
`awaiting_customer` from the moment the Checkout Session opens, `processing` once the provider
reports the submitted mandate (aFinaStripe's PENDING fact on `checkout.session.completed` with
`payment_status: unpaid`). The thank-you page reads it through
`CheckoutPayments::orderPayment($identifier)` and offers another payment method only while the
payment was not submitted.
