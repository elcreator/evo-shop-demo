# Scenario 3: Dolibarr unreachable, then back

**Shows:** the payment does not depend on the ERP. While Dolibarr is down, the order is paid and
recorded; the export waits and retries, and once Dolibarr is back it completes exactly once.

**Needs:** a running stand.

The stand shortens aFina's retry backoff for demos (5 s doubling up to 60 s, 30 attempts;
production defaults are 30 s, 6 h and 8 attempts), so this scenario takes about two minutes.

## Steps

1. **Stop Dolibarr.**

   ```bash
   bin/demo.sh dolibarr-stop
   ```

   <http://localhost:8622/> no longer answers.

2. **Pay an order while Dolibarr is down.**

   ```bash
   bin/demo.sh order --items DEMO-TEE:1,DEMO-CAP:1
   ```

   You should see the payment succeed and the export retry:

   ```
   sCommerce: order DEMO-2xxx (#<id>), 47.30 EUR, courier, customer jana.test@example.test
   ...
   aFina: PaymentCaptured <event id>
   == Order DEMO-2xxx (#<id>): 47.30 EUR, courier, ...
     payment    captured, 47.30 EUR captured
     webhooks   checkout.session.completed done
     facts      1 (capture pi_...)
     events     1 PaymentCaptured
     delivery   retry after 1 attempt(s) (next attempt <time> UTC) - RetryableIntegrationException: CONNECTION_UNREACHABLE: Dolibarr cannot be reached.
     Dolibarr   no sales order yet
   ```

   The customer's payment is complete; only the ERP export is pending.

3. **Watch it retry.** Run `bin/demo.sh status DEMO-2xxx` a few times. The attempt count grows
   and the next attempt moves further out; the error stays `CONNECTION_UNREACHABLE`.

4. **Start Dolibarr again.**

   ```bash
   bin/demo.sh dolibarr-start
   ```

   Dolibarr needs up to a minute to answer again.

5. **Wait for the next attempt** (at most a minute with the demo backoff), then:

   ```bash
   bin/demo.sh status DEMO-2xxx
   ```

   ```
     delivery   succeeded after <n> attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 47.30 EUR incl. VAT, ref_ext evo:default:order:<id>; orders with this ref_ext: 1
       SHIPPING     Delivery                     x1      3.90 EUR  service
       DEMO-TEE     Organic cotton T-shirt       x1     24.90 EUR  product
       DEMO-CAP     Baseball cap                 x1     18.50 EUR  product
   ```

   The attempt count depends on how long Dolibarr was down. There is exactly one order with
   this `ref_ext`.

## Why it holds

- The webhook only records the payment and writes `PaymentCaptured` to the outbox; the export
  runs later in the worker (`afina:deliver`), so an ERP outage never fails a payment.
- `CONNECTION_UNREACHABLE` is a retryable failure: the delivery goes to `retry` with
  exponential backoff instead of `dead`.
- Before creating an order after an unclear attempt, aDolibarr asks Dolibarr for the order's
  `ref_ext`, so a retry adopts an order that a timed-out attempt may already have created.
