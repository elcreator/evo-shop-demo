# Scenario 10: promo code HOME10

**Shows:** a promo code is a discount, not a payment. `HOME10` takes 10 % off the goods (prices
include VAT): the order total is lower and the customer pays less. Dolibarr gets the discount as
a negative `ADJUSTMENT` line, which carries 20 % VAT like the goods. Delivery is not
discounted.

**Needs:** a running stand. Placeholders and trimmed output: see
[scenario 1](01-card-payment-to-dolibarr.md). The seed created the promotion *Welcome 10 %* with
the code `HOME10` (10 %, at most 5 uses per customer). The seeded `HOME-1003` used it together
with a gift card.

## Steps

1. **Order with the code.**

   ```bash
   bin/demo.sh order --items HOME-CUSHION:2 --delivery courier --promo HOME10
   ```

   The command enters the code in the checkout's **Promo code** field (`/avoucher/promo`) before
   placing the order:

   ```
     storefront: promo HOME10 -> HTTP 200 The promo code has been added.
     storefront: order HOME-1xxx placed (test, 57.72 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8624/pay/cs_test_...
     Stripe mock: paid, the customer returns to http://localhost:8621/thank-you/?order=<identifier>
     Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
   == Order HOME-1xxx (#<id>, test): 57.72 EUR, courier, jana.test@example.test, HOME-CUSHION x2
     promo      HOME10 applied (meta.avoucher.promo)
     aFina      payment <uuid> card captured 57.72 EUR
     ledger     stripe-test captured 57.72; captured 57.72, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 2 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 57.72 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       HOME-CUSHION      Linen cushion cover                x2     59.80 EUR  VAT 20 %
       ADJUSTMENT        Price adjustment (EVO)             x1     -5.98 EUR  VAT 20 %
       SHIPPING          Delivery                           x1      3.90 EUR  VAT 20 %
   ```

   Goods 59.80 EUR, minus 10 % (5.98), plus the courier fee 3.90, gives **57.72 EUR**. That is
   what Stripe charged. The checkout's summary warns: *A promo code lowers the order total; the
   cart total above stays undiscounted.*

2. **The order in Dolibarr.** The goods lines keep their list prices. The discount is a separate
   line linked to the service `ADJUSTMENT` (*Price adjustment (EVO)*), at 20 % VAT like the
   goods it reduces. The order total equals the amount paid.

3. **The order in the shop.** The thank-you page and Jana's account show the discount as its own
   line, for example on the seeded `HOME-1003`:

   ```
   Order HOME-1003 TEST
   Paid
   1 × Merino wool blanket HOME-BLANKET 79.00 €
   Delivery: pickup free
   Promo discount −7.90 €
   Total 71.10 €
   Payments
   giftcard-test captured 50.00 €
   stripe-test captured 21.10 €
   ```

   `HOME-1003` also shows that a promo code and a gift card combine. The discount lowers the
   total first (79.00 - 7.90 = 71.10). Then the gift card pays 50.00 of it, and the card pays
   the rest. In Dolibarr this order has the lines `HOME-BLANKET` 79.00 and `ADJUSTMENT` -7.90
   (`bin/demo.sh status HOME-1003`).

4. **Usage statistics.**

   ```bash
   bin/demo.sh compose exec -T evo su -s /bin/sh www-data -c 'cd core && php artisan avoucher:promo:stats'
   ```

   ```
   +----+--------------+---------+----------+--------+------+----------+-------+--------------+-----------+-------------+--------+
   | id | name         | status  | discount | codes  | used | reserved | limit | per customer | given     | test orders | window |
   +----+--------------+---------+----------+--------+------+----------+-------+--------------+-----------+-------------+--------+
   | 1  | Welcome 10 % | running | 10 %     | HOME10 | 2    | 0        | -     | 5            | 13.88 EUR | 2           | … - …  |
   +----+--------------+---------+----------+--------+------+----------+-------+--------------+-----------+-------------+--------+
   ```

   *used* and *given* count every order with the code. After the seed and step 1 that is 2 uses
   and 7.90 + 5.98 = 13.88 EUR. Agents read the same figures with the MCP tools
   `avoucher.promos` and `avoucher.promo.stats`.

5. **An unknown code is refused.**

   ```bash
   bin/demo.sh order --items HOME-MUG:1 --promo NOPE10
   ```

   ```
     storefront: promo NOPE10 -> HTTP 422 This promo code cannot be used. Check the code and try again later.
   FAILED: the promo code was not accepted
   ```

   The checkout refuses the code, and the command stops there (exit code 1); no order is placed. On the storefront, aVoucher's promo code
   field shows the refusal and the customer can still place the order without a discount.

## Why it holds

- **On the goods.** The discount is 10 % of the goods total (59.80 incl. VAT -> 5.98) and is
  stored in the order (`meta.avoucher.promo`). The Dolibarr line for it carries 20 % VAT, so
  the order's VAT falls with it. sCommerce's order total already includes it, so aFina opens
  the payment for the discounted amount.
- **One adjustment line.** aDolibarr sends the goods at list price. Whatever the shop total
  differs by, it books on `ADJUSTMENT` (`adolibarr.status`: `"total_mismatch":
  "adjustment_line"`). The Dolibarr total therefore always matches the money received.
- **A discount is not a payment.** A gift card pays an order and appears in the ledger; a promo
  code changes what is owed and never appears in the ledger.
