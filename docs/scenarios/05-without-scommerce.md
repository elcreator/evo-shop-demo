# Scenario 5: shop without sCommerce

**Shows:** aFina, aFinaStripe and aDolibarr do not need sCommerce. On a site without it, the
kernel boots with its tables and permissions, card payments still give `PaymentCaptured`, and
aDolibarr, which needs an order source to export from, stops with the code
`ORDER_SOURCE_MISSING` instead of crashing or retrying forever.

**Needs:** a running stand (`bin/demo.sh up`); Dolibarr and stripe-mock are shared.

## Steps

1. **Start the second site.**

   ```bash
   bin/demo.sh up-nosc
   ```

   This builds `evo-shop-demo-evo-nosc:dev` from the same Dockerfile with
   `WITH_SCOMMERCE=0` (sCommerce is not installed at all), starts it on port 8623 with its own
   MariaDB, and runs its check. The end of the output:

   ```
   sCommerce installed: no; aFina tables: yes; aFina permissions: 4; aFina SCommerce classes loaded: none

   == Payment without a shop
   no shop: paying 12.00 EUR for order 9001 (commerce source scommerce, which is not installed)
   aFina: payment <uuid> opened Checkout Session cs_test_... on stripe-mock (pending)
   Stripe: card 4242 PaymentIntent pi_...; signed checkout.session.completed -> HTTP 200
   aFina: PaymentCaptured <event id>
     payment    captured, 1 PaymentCaptured
     delivery   dead after 1 attempt(s): PermanentIntegrationException: ORDER_SOURCE_MISSING: No order source is available. Install or enable an order source such as sCommerce, then redeliver. Remedy: aDolibarr::global.error_order_source_missing
     EVO manager http://localhost:8623/manager/
   aDolibarr: no order source -> ORDER_SOURCE_MISSING, delivery dead (redeliver after installing a shop)
   ```

2. **Open the manager.** <http://localhost:8623/manager/>, `admin` with the same password as
   the main site (`bin/demo.sh credentials`). The manager works; there is no **Commerce**
   menu, because sCommerce is not installed.

3. **Check Dolibarr.** No new sales order appeared at <http://localhost:8622/commande/list.php>.

4. **Check again later.**

   ```bash
   bin/demo.sh verify
   ```

   With the second site running, `verify` ends with the same checks for it (without paying
   again).

## What it proves

- aFina's sCommerce adapter loads only when sCommerce is present: no class of
  `Elcreator\aFina\SCommerce` is loaded after boot and consumer registration.
- The finance layer (payments, webhooks, facts, `PaymentCaptured`) works without a shop. The
  payment here is for an order id no shop holds.
- aDolibarr registers its consumer, gets the event, and fails it as a permanent failure with a
  stable code and remedy. Once a shop is installed, an operator redelivers the dead delivery.
