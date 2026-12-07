# Scenario 7: physical order with delivery

**Shows:** how sCommerce delivery methods reach Dolibarr. The courier fee becomes a `SHIPPING`
service line, and the delivery method becomes the order's shipping method. Store pickup has no
fee and no delivery line. Towel colours are separate Dolibarr products.

**Needs:** a running stand. Placeholders and trimmed output: see
[scenario 1](01-card-payment-to-dolibarr.md). The seed already made one such order, `HOME-1001`
(two mugs and a sand towel by courier): `bin/demo.sh status HOME-1001`.

The delivery methods (manager: **Commerce > Deliveries**):

| sCommerce method | Title at checkout | Fee | Dolibarr shipping method (mapping) |
|---|---|---|---|
| `courier` | Courier | 3.90 EUR flat | Generic transport service (`TRANS`) |
| `pickup` | Pickup in Bratislava | free | In-Store Collection (`CATCH`) |

## Steps

1. **Courier delivery, with a towel colour.** On the storefront the towel
   (<http://localhost:8621/bedroom/home-towel/>) has three colours: sage, sand and chalk white.
   Each colour has its own SKU, `HOME-TOWEL-SAGE`, `-SAND` or `-WHITE`, which is also its
   Dolibarr ref.

   ```bash
   bin/demo.sh order --items HOME-CUSHION:1,HOME-TOWEL-SAGE:2 --delivery courier
   ```

   ```
     storefront: order HOME-1xxx placed (test, 81.80 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8624/pay/cs_test_...
     Stripe mock: paid, the customer returns to http://localhost:8621/thank-you/?order=<identifier>
     Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
   == Order HOME-1xxx (#<id>, test): 81.80 EUR, courier, jana.test@example.test, HOME-TOWEL-SAGE x2, HOME-CUSHION x1
     aFina      payment <uuid> card captured 81.80 EUR
     ledger     stripe-test captured 81.80; captured 81.80, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 2 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 81.80 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       HOME-TOWEL-SAGE   Waffle cotton towel, sage          x2     48.00 EUR  VAT 20 %
       HOME-CUSHION      Linen cushion cover                x1     29.90 EUR  VAT 20 %
       SHIPPING          Delivery                           x1      3.90 EUR  VAT 20 %
     Dolibarr   http://localhost:8622/commande/card.php?id=<n>
   ```

   The total is 48.00 + 29.90 + 3.90 = 81.80 EUR. sCommerce stores the fee in the order's
   delivery data (`{"method":"courier","cost":3.9}`) and in its total. aDolibarr adds the fee
   as a line linked to the Dolibarr service `SHIPPING`. The thank-you page and the account page
   show `Delivery: courier 3.90 €`.

2. **Open the sales order in Dolibarr** (the URL the command printed, or
   <http://localhost:8622/commande/list.php>). You should see:
   - *Shipping method* **Generic transport service**;
   - *Payment method* **Credit card**;
   - status **Validated**: aDolibarr validates the order against the demo warehouse (mapping
     `warehouse` default);
   - the line descriptions *Waffle cotton towel, sage*, *Linen cushion cover* and `courier` (the
     `SHIPPING` line);
   - on the **Notes** tab, the public note with the delivery address:

     ```
     Obchodna 12
     81106 Bratislava
     SK
     ```

     The storefront sends Jana's checkout address as the delivery's own fields
     (`delivery_info`: `{"method":"courier","address":"Obchodna 12","city":"Bratislava","zip":"81106","country":"SK","cost":3.9}`),
     and aDolibarr's public note template reads `{delivery.address}`, `{delivery.zip}`,
     `{delivery.city}` and `{delivery.country}`. A pickup order has no address and an empty
     public note.

3. **Store pickup.**

   ```bash
   bin/demo.sh order --items HOME-CANDLE:1 --delivery pickup
   ```

   ```
   == Order HOME-1xxx (#<id>, test): 18.50 EUR, pickup, jana.test@example.test, HOME-CANDLE x1
     aFina      payment <uuid> card captured 18.50 EUR
     ledger     stripe-test captured 18.50; captured 18.50, outstanding 0.00 EUR
     ...
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 18.50 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       HOME-CANDLE       Soy candle Linden                  x1     18.50 EUR  VAT 20 %
   ```

   There is no fee, so there is no `SHIPPING` line. The Dolibarr order's shipping method is
   **In-Store Collection**. The thank-you page shows `Delivery: pickup free`.

4. **Stock** (optional). In Dolibarr, open a product such as `HOME-MUG` and its **Stock** tab.
   The *Demo warehouse* holds the seeded stock of 100 for every product. Validating a sales
   order does not move stock; on the walk every product still showed 100 after several orders.
   `SHIPPING`, `ADJUSTMENT` and `GIFT-ADVANCE` are services and have no stock.

## Notes

- **Prices at checkout.** The **Delivery** section of `/checkout/` shows *Courier* `3.90 €` and
  *Pickup in Bratislava* `free`. `sCheckout::getDeliveries()` returns no price, so the stand's
  `Storefront::checkout()` reads the flat cost of each method from Commerce > Deliveries.
- **Name and title in the note.** aDolibarr's default template also has `{delivery.title}`,
  `{user.name}` and `{delivery.pickup_point_id}`; the stand's orders carry none of them, so
  those lines stay out. The thirdparty Jana Testova has no address of her own: aDolibarr keeps
  the address with the order only.
