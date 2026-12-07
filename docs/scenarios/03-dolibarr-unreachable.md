# Scenario 3: Dolibarr unreachable, then back

**Shows:** the payment does not depend on the ERP. While Dolibarr is down, the customer pays, the
order is paid in the shop's ledger and aFina records the capture. Only the Dolibarr export waits
and retries, and it completes exactly once when Dolibarr is back.

**Needs:** a running stand. Placeholders and trimmed output: see
[scenario 1](01-card-payment-to-dolibarr.md).

The stand shortens aFina's retry backoff for demos: 5 s doubling up to 60 s, 30 attempts. The
production defaults are 30 s, 6 h and 8 attempts. With the demo backoff this scenario takes
about two minutes.

## Steps

1. **Stop Dolibarr.**

   ```bash
   bin/demo.sh dolibarr-stop
   ```

   ```
    Container evo-shop-demo-dolibarr-1 Stopping
    Container evo-shop-demo-dolibarr-1 Stopped
   ```

   <http://localhost:8622/> no longer answers.

2. **Pay an order while Dolibarr is down.**

   ```bash
   bin/demo.sh order --items HOME-CANDLE:1,HOME-CUSHION:1
   ```

   The payment succeeds and the export retries:

   ```
     storefront: order HOME-1xxx placed (test, 52.30 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8624/pay/cs_test_...
     Stripe mock: paid, the customer returns to http://localhost:8621/thank-you/?order=<identifier>
     Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
   == Order HOME-1xxx (#<id>, test): 52.30 EUR, courier, jana.test@example.test, HOME-CANDLE x1, HOME-CUSHION x1
     aFina      payment <uuid> card captured 52.30 EUR
     ledger     stripe-test captured 52.30; captured 52.30, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 retry after 2 attempt(s) (next attempt <time> UTC) - RetryableIntegrationException: CONNECTION_UNREACHABLE: Dolibarr cannot be reached.
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   no sales order
   ```

   For the customer the order is complete: the thank-you page says *Thank you, your order is
   paid*. Only the ERP export is pending.

3. **Watch it retry.** Run `bin/demo.sh status HOME-1xxx` again after half a minute or so. The
   attempt count grows and the next attempt moves further out, while the error stays
   `CONNECTION_UNREACHABLE`:

   ```
     delivery   adolibarr/<uuid>/test/orders.v1 retry after 4 attempt(s) (next attempt <time> UTC) - RetryableIntegrationException: CONNECTION_UNREACHABLE: Dolibarr cannot be reached.
     Dolibarr   no sales order
   ```

   The manager shows the same thing. Sign in as `manager` and open **Modules > aFina**:
   - **Overview**, under *Queue*: *Waiting to retry* `1`, *Failed* `0`;
   - **Consumers**: the `adolibarr/...` consumer shows *Waiting to retry: 1*.

4. **Start Dolibarr again.**

   ```bash
   bin/demo.sh dolibarr-start
   ```

   ```
    Container evo-shop-demo-dolibarr-1 Starting
    Container evo-shop-demo-dolibarr-1 Started
   ```

   On the walk, <http://localhost:8622/> answered again within seconds. Give it up to a minute.

5. **Wait for the next attempt** (at most a minute with the demo backoff), then:

   ```bash
   bin/demo.sh status HOME-1xxx
   ```

   ```
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 5 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 52.30 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       HOME-CANDLE       Soy candle Linden                  x1     18.50 EUR  VAT 20 %
       HOME-CUSHION      Linen cushion cover                x1     29.90 EUR  VAT 20 %
       SHIPPING          Delivery                           x1      3.90 EUR  VAT 20 %
   ```

   The attempt count depends on how long Dolibarr was down. Dolibarr holds exactly one order
   with this `ref_ext`.

Leave Dolibarr running when you are done: the other scenarios need it.

## Why it holds

- The webhook only records the payment and writes `PaymentCaptured` to the outbox. The export
  runs later in the worker (`afina:deliver`), so an ERP outage never fails a payment. The ledger
  consumer and the gift card consumer are separate deliveries and succeed at once.
- `CONNECTION_UNREACHABLE` is a retryable failure. The delivery goes to `retry` with exponential
  backoff instead of `dead`.
- Each Dolibarr order carries the shop order in its `ref_ext` (`evo:default:order:<id>`), and
  aFina keeps the link (`afina_external_refs`). After five attempts the export produced exactly
  one order: on the walk, Dolibarr held 17 sales orders with 17 distinct `ref_ext` values.
