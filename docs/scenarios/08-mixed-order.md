# Scenario 8: mixed order, goods and a gift card

**Shows:** one order with shipped goods and a gift card. The goods go to Dolibarr as sales lines
at 20 % VAT. The gift card is not a sale but a voucher liability: it goes to the Dolibarr
service `GIFT-ADVANCE` at **0 % VAT**. aVoucher issues the card's code once the order is paid.

**Needs:** a running stand. Placeholders and trimmed output: see
[scenario 1](01-card-payment-to-dolibarr.md). The seed already made one such order, `HOME-1002`
(candle + 50 EUR gift card, courier): `bin/demo.sh status HOME-1002`.

## The gift card products

`GIFT-25` and `GIFT-50` are sCommerce products of the **Virtual** type (manager:
**Commerce > Products**). They are not shipped and not counted against inventory. sCommerce
decides this per line and stores the flags on each order line. An order of gift cards only
needs no delivery method and no address.

aDolibarr treats every SKU matching `GIFT-*` as a voucher (`adolibarr.status` over MCP:
`"voucher_skus": ["GIFT-*"]`). The mapping `voucher_product` `*` -> `GIFT-ADVANCE` names the
Dolibarr service. That service is *Gift card sold (voucher liability)*, VAT 0 %. Dolibarr has no
`GIFT-25` or `GIFT-50` product.

## Steps

1. **Mixed order.**

   ```bash
   bin/demo.sh order --items HOME-MUG:2,GIFT-25:1 --delivery courier
   ```

   ```
     storefront: order HOME-1xxx placed (test, 54.70 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8624/pay/cs_test_...
     Stripe mock: paid, the customer returns to http://localhost:8621/thank-you/?order=<identifier>
     Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
     storefront: thank-you page shows 1 gift card code(s): TEST-****-****-XXXX-XXXX
   == Order HOME-1xxx (#<id>, test): 54.70 EUR, courier, jana.test@example.test, HOME-MUG x2, GIFT-25 x1
     aFina      payment <uuid> card captured 54.70 EUR
     ledger     stripe-test captured 54.70; captured 54.70, outstanding 0.00 EUR
     aVoucher   1 gift card(s) issued
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 2 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 54.70 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       HOME-MUG          Stoneware mug Tatra                x2     25.80 EUR  VAT 20 %
       GIFT-ADVANCE      Gift card sold (voucher liability) x1     25.00 EUR  VAT 0 %
       SHIPPING          Delivery                           x1      3.90 EUR  VAT 20 %
     Dolibarr   http://localhost:8622/commande/card.php?id=<n>
   ```

   The total is 25.80 + 25.00 + 3.90 = 54.70 EUR. The courier fee is charged once, for the
   shipped mugs. The command masks the middle of the code; the full code is in the browser
   session that placed the order, and in Mailpit ([scenario 9](09-gift-card-instant-delivery.md)).

2. **Open the order in Dolibarr** (the URL the command printed). The lines are:

   | Product | Type | VAT | Amount incl. VAT | Description |
   |---|---|---|---|---|
   | `HOME-MUG` | product | 20 % | 25.80 | Stoneware mug Tatra |
   | `GIFT-ADVANCE` | service | 0 % | 25.00 | Gift card 25 € |
   | `SHIPPING` | service | 20 % | 3.90 | courier |

   The VAT of the order is the VAT of the mugs and the delivery only. The line description keeps
   the shop's product title (*Gift card 25 €*), so the order still says which card was sold.

3. **See the order in the shop.** The thank-you page and Jana's account
   (<http://localhost:8621/account/>) list `1 × Gift card 25 € GIFT-25 25.00 €` next to the
   mugs. Under **Your gift cards**, the account lists the new card (masked here):

   ```
   TEST-****-****-XXXX-XXXX
   Value: 25.00 EUR
   Test card: not valid for real purchases
   ```

## Notes

- A gift card bought in a test order is a test card: its code starts with `TEST-`, and the
  account and the mail say *Test card: not valid for real purchases*.
- A gift card only order needs no delivery: see [scenario 9](09-gift-card-instant-delivery.md),
  step 1.
- Paying with a gift card is a payment, not a line. It shows up as payment type **Gift card**
  (`GIFT`) on the Dolibarr order, never as a `GIFT-ADVANCE` line
  ([scenario 9](09-gift-card-instant-delivery.md), steps 4 and 5).
