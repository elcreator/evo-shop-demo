# Scenario 5: shop without sCommerce

**Shows:** aFina, aFinaStripe and aDolibarr do not need sCommerce. On a site without it:
- aFina boots with its tables, permissions and manager module;
- a card payment still gives `PaymentCaptured`;
- aDolibarr, which needs an order source to export from, stops with the code
  `ORDER_SOURCE_MISSING` instead of crashing or retrying forever.

**Needs:** a running stand. The second site runs on port 8623 with its own MariaDB and its own
worker. Dolibarr, stripe-mock and the Checkout mock are shared with the main site. Trimmed
output: see [scenario 1](01-card-payment-to-dolibarr.md).

## Steps

1. **Start the second site** (skip this step if <http://localhost:8623/> already answers).

   ```bash
   bin/demo.sh up-nosc
   ```

   This command:
   - builds `evo-shop-demo-evo-nosc:dev` from the same Dockerfile with `WITH_SCOMMERCE=0`, so
     sCommerce is not installed at all;
   - starts the site on port 8623;
   - runs its seed (`seed-nosc`), which pays an order of a shop that is not installed.

   The seed is idempotent. To see its output again without rebuilding, run only the seed
   container:

   ```bash
   bin/demo.sh compose --profile nosc run --rm --no-deps evo-nosc-seed
   ```

   ```
   Dolibarr: warehouse 1; products HOME-MUG, HOME-CANDLE, HOME-TOWEL-SAGE, HOME-TOWEL-SAND, HOME-TOWEL-WHITE, HOME-CUSHION, HOME-BLANKET, VASE-STONE, SHIPPING, ADJUSTMENT, GIFT-ADVANCE
   Dolibarr: payment types card CB 6, sepa_debit PRE 3, giftcard GIFT <n>; shipping modes TRANS 2, CATCH 1
   aFina: Stripe test connection <uuid> (webhook /afina/finance/webhooks/<uuid>), live connection <uuid> (fake key: live payments are refused on the stand)
   aFina: Dolibarr connection <uuid> (test); mappings payment_method card -> CB, sepa_debit -> PRE, giftcard -> GIFT, shipping_method courier -> TRANS, pickup -> CATCH, tax_rate SK/* -> 20 %, warehouse default, voucher_product * -> GIFT-ADVANCE; HOME-VASE (Dolibarr VASE-STONE) left unmapped
   sCommerce installed: no; aFina tables: yes; aFina permissions: 4; aFina SCommerce classes loaded: none

   == Payment without a shop
   aFina: payment <uuid> exists
   Stripe: card 4242; signed checkout.session.completed -> HTTP 200
     payment    captured, 1 PaymentCaptured
     delivery   dead after 1 attempt(s): PermanentIntegrationException: ORDER_SOURCE_MISSING: No order source is available. Install or enable an order source such as sCommerce, then redeliver.
     EVO manager http://localhost:8623/manager/
   aDolibarr: no order source -> ORDER_SOURCE_MISSING, delivery dead (redeliver after installing a shop)
   ```

   The payment is a 12.90 EUR card payment, made through aFina's `PaymentInitiator`, for order
   id `9001` of the commerce source `scommerce`, which is not installed. On a repeat run it
   `exists`, and the re-posted webhook is a duplicate: there is still one `PaymentCaptured` and
   one dead delivery.

2. **Open the manager.** <http://localhost:8623/manager/>, `admin` with the same password as the
   main site (`bin/demo.sh credentials`, line *EVO, no shop*).
   - There is no **Commerce** menu, because sCommerce is not installed.
   - **Modules > aFina** opens. Its **Overview** shows *Failed* `1` and *Failures by error code*
     `ORDER_SOURCE_MISSING 1`. Under *Components*, *aFina Finance (payments)* is **Yes**, while
     *sCommerce orders* and *sCommerce payment methods* are **No**.
   - The **Deliveries** tab lists the failed delivery of `PaymentCaptured` with the advice *No
     order source is installed. Install or enable an order source such as sCommerce, then
     redeliver.* and the buttons **Retry** and **Close without delivery**.

3. **Check Dolibarr.** No sales order comes from this site at
   <http://localhost:8622/commande/list.php>.

4. **Check again later.**

   ```bash
   bin/demo.sh verify
   ```

   With the second site running, `verify` ends with the same checks for it, without paying
   again:

   ```
   sCommerce installed: no; aFina tables: yes; aFina permissions: 4; aFina SCommerce classes loaded: none
     payment    captured, 1 PaymentCaptured
     delivery   dead after 1 attempt(s): PermanentIntegrationException: ORDER_SOURCE_MISSING: No order source is available. Install or enable an order source such as sCommerce, then redeliver.
     EVO manager http://localhost:8623/manager/
   aDolibarr: no order source -> ORDER_SOURCE_MISSING, delivery dead (redeliver after installing a shop)
   ```

## What it proves

- aFina's sCommerce adapter loads only when sCommerce is present. No class of
  `Elcreator\aFina\SCommerce` is loaded after boot and consumer registration.
- The finance layer (payments, webhooks, facts, `PaymentCaptured`) works without a shop. The
  payment here is for an order id that no shop holds.
- aDolibarr registers its consumer, gets the event, and fails it permanently, with a stable code
  and a remedy. Once a shop is installed, an operator redelivers the dead delivery
  (**Retry** in the manager).
