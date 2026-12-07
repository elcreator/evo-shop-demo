# Scenario 3: Dolibarr unreachable, then back

**Shows:** the payment does not depend on the ERP. While Dolibarr is down, the customer pays, the
order is paid in the shop's ledger and aFina records the capture. aDolibarr reports Dolibarr as
down, so aFina pauses the export consumer instead of spending its attempts (for free, however
long the outage lasts), probes Dolibarr, and the export completes exactly once when Dolibarr is
back.

**Needs:** a running stand. Placeholders and trimmed output: see
[scenario 1](01-card-payment-to-dolibarr.md).

The stand probes a paused consumer every minute (`delivery.pause.probe_minutes = 1`); the
production default is 5 minutes. With it this scenario takes about two minutes.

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

   The payment succeeds and the export consumer pauses:

   ```
     storefront: order HOME-1xxx placed (test, 52.30 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8624/pay/cs_test_...
     Stripe mock: paid, the customer returns to http://localhost:8621/thank-you/?order=<identifier>
     Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
   == Order HOME-1xxx (#<id>, test): 52.30 EUR, courier, jana.test@example.test, HOME-CANDLE x1, HOME-CUSHION x1
     aFina      payment <uuid> card captured 52.30 EUR
     ledger     stripe-test captured 52.30; captured 52.30, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 retry after 1 attempt(s) (next attempt <time> UTC) - ServiceUnavailableException: CONNECTION_UNREACHABLE: Dolibarr cannot be reached.
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     paused     adolibarr/<uuid>/test/orders.v1 since <time> UTC (inactive), next probe <time + 1 min> UTC
     Dolibarr   no sales order
   ```

   For the customer the order is complete: the thank-you page says *Thank you, your order is
   paid*. Only the ERP export is pending. The one attempt was spent before Dolibarr was asked:
   the first run found the order not yet recorded as paid in the shop (`AWAITING_PAYMENT_RECORD`).

3. **Watch it wait.** Run `bin/demo.sh status HOME-1xxx` again after a minute or two. On the walk,
   two probes later the attempt count was still `1`; only the next attempt and the next probe
   had moved on:

   ```
     delivery   adolibarr/<uuid>/test/orders.v1 retry after 1 attempt(s) (next attempt <time> UTC) - ServiceUnavailableException: CONNECTION_UNREACHABLE: Dolibarr cannot be reached.
     paused     adolibarr/<uuid>/test/orders.v1 since <time> UTC (inactive), next probe <time> UTC
   ```

   The manager shows the same thing. Sign in as `manager` and open **Modules > aFina**:
   - **Overview**: *Waiting to retry* `1`, *Failed* `0`, and under *Paused consumers* the
     `adolibarr/...` consumer, lane *Live*, reason *inactive*, *Paused at* and *Next probe*;
   - **Consumers**: the `adolibarr/...` consumer's live lane reads *Paused · inactive · since
     &lt;time&gt; · Next probe: &lt;time&gt;*, with a **Resume now** button and a *Reason* field.

   An AI agent sees it too ([scenario 13](13-mcp-agents.md)): `adolibarr.status` answers
   `dolibarr.reachable: false` with `api.code` `CONNECTION_UNREACHABLE` and
   `consumer.pause` `{"paused": true, "reason": "inactive", "next_probe_at": "..."}`;
   `adolibarr.order` `{"order": "<id>"}` answers `state: paused` with the same `pause` and the
   delivery's `error_code` `CONNECTION_UNREACHABLE`.

4. **Start Dolibarr again.**

   ```bash
   bin/demo.sh dolibarr-start
   ```

   ```
    Container evo-shop-demo-dolibarr-1 Starting
    Container evo-shop-demo-dolibarr-1 Started
   ```

   On the walk, <http://localhost:8622/> answered again within seconds.

5. **Wait for the next probe** (at most a minute on the stand), then:

   ```bash
   bin/demo.sh status HOME-1xxx
   ```

   ```
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 2 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 52.30 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       HOME-CANDLE       Soy candle Linden                  x1     18.50 EUR  VAT 20 %
       HOME-CUSHION      Linen cushion cover                x1     29.90 EUR  VAT 20 %
       SHIPPING          Delivery                           x1      3.90 EUR  VAT 20 %
   ```

   The `paused` line is gone: the probe's success lifted the pause (the worker log has
   *aFina delivery consumer resumed* with `via: probe`). Dolibarr holds exactly one order with
   this `ref_ext`.

   Instead of waiting for the probe, **Resume now** on the Consumers tab lifts the pause at once
   (recorded with your reason). The delivery still runs at its own *next attempt* time, at most a
   minute later.

Leave Dolibarr running when you are done: the other scenarios need it.

## Why it holds

- The webhook only records the payment and writes `PaymentCaptured` to the outbox. The export
  runs later in the worker (`afina:deliver`), so an ERP outage never fails a payment. The ledger
  consumer and the gift card consumer are separate deliveries and succeed at once.
- aDolibarr throws aFina's `ServiceUnavailableException` when Dolibarr cannot be reached or a
  proxy answers 502, 503 or 504. The delivery stays `retry` without spending an attempt, and the
  consumer pauses at once: no worker sends it anything but one probe delivery per probe interval.
  Such an outage wait is free however long it lasts; it never uses up the delivery's attempts.
  Errors of one order, such as an unmapped product ([scenario 4](04-unmapped-product.md)), stay
  ordinary retries that spend attempts.
- A timeout alone does not count as an outage. Before it pauses the consumer, aDolibarr asks
  Dolibarr's `GET /status` once (5 s, no retry). If Dolibarr answers, the timeout is an error of
  this one order: a plain retry that spends an attempt, so an order that keeps timing out while
  Dolibarr is up goes `dead` in the end instead of keeping the consumer paused. If it does not
  answer, the consumer pauses as above. (aDolibarr README, "Dolibarr outages"; this walk stops
  the container, which is a connection failure and pauses without the check.)
- Each Dolibarr order carries the shop order in its `ref_ext` (`evo:default:order:<id>`), and
  aFina keeps the link (`afina_external_refs`). After the outage the export produced exactly one
  order: on the walk, Dolibarr held 7 sales orders with 7 distinct `ref_ext` values.

## Note

A probe that reaches Dolibarr but fails on the order itself (an unmapped product, say) lifts the
pause as well: any answer from Dolibarr other than "down" shows it is back. The probe delivery
then retries, or goes dead, like any error of one order, and the other orders go on. On the walk,
an outage order with the unmapped `HOME-VASE` was the only export pending; the first probe after
Dolibarr was back answered `UNMAPPED_PRODUCT`, the `paused` line was gone, and the order kept
retrying with backoff until its mapping was saved ([scenario 4](04-unmapped-product.md)).
