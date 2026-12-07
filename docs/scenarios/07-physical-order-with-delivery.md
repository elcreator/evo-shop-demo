# Scenario 7: physical order with delivery

**Shows:** how sCommerce delivery methods reach Dolibarr. The courier fee becomes a `SHIPPING`
service line, the delivery method becomes the order's shipping method, and the address goes into
the order's public note. Store pickup has no fee and no delivery line.

**Needs:** a running stand. The seed already made one such order, `DEMO-1001` (two mugs and a
T-shirt by courier): `bin/demo.sh status DEMO-1001`.

The demo's delivery methods (manager: **Commerce > Deliveries**):

| sCommerce method | Fee | Dolibarr shipping method (mapping) |
|---|---|---|
| `courier` | 3.90 EUR flat | Generic transport service (`TRANS`) |
| `pickup` | free | In-Store Collection (`CATCH`) |

## Steps

1. **Courier delivery.**

   ```bash
   bin/demo.sh order --items DEMO-MUG:2,DEMO-TEE:1 --delivery courier
   ```

   ```
   sCommerce: order DEMO-2xxx (#<id>), 52.80 EUR, courier, customer jana.test@example.test
     DEMO-MUG    x2   24.00 EUR  shipped
     DEMO-TEE    x1   24.90 EUR  shipped
   ...
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 52.80 EUR incl. VAT, ref_ext evo:default:order:<id>; orders with this ref_ext: 1
       SHIPPING     Delivery                     x1      3.90 EUR  service
       DEMO-MUG     Ceramic mug Tatra            x2     24.00 EUR  product
       DEMO-TEE     Organic cotton T-shirt       x1     24.90 EUR  product
   ```

   The order total is 24.00 + 24.90 + 3.90 = 52.80 EUR. sCommerce keeps the fee in the order's
   delivery data and in its total; aDolibarr adds it as a line linked to the Dolibarr service
   `SHIPPING` (aDolibarr setting `sales_order.shipping_product_ref`).

2. **Open the sales order in Dolibarr** (URL printed by the tool, or
   <http://localhost:8622/commande/list.php>). You should see:
   - *Shipping method* **Generic transport service**;
   - on the **Notes** tab, the public note: `Courier`, `Jana Testova`, `Obchodna 12`,
     `81106 Bratislava`, `SK`;
   - status **Validated**: aDolibarr validates the order against the demo warehouse
     (mapping `warehouse` default).

   Dolibarr lists the `SHIPPING` line first; the order of lines on the card follows Dolibarr's
   line ranks, not the shop order.

3. **Store pickup.**

   ```bash
   bin/demo.sh order --items DEMO-CAP:1 --delivery pickup
   ```

   ```
   sCommerce: order DEMO-2xxx (#<id>), 18.50 EUR, pickup, customer jana.test@example.test
   ...
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 18.50 EUR incl. VAT, ...
       DEMO-CAP     Baseball cap                 x1     18.50 EUR  product
   ```

   No fee, so no `SHIPPING` line; the Dolibarr order's shipping method is
   **In-Store Collection**, and the public note (**Notes** tab) names the pickup point.

4. **Stock** (optional). In Dolibarr, open a product such as `DEMO-MUG` and its **Stock** tab:
   the *Demo warehouse* holds the seeded stock of 100. Gift cards and `SHIPPING` are services
   and have no stock.

## Notes

- The tool builds the order with sCommerce's own data: each line carries
  `requires_shipping` from `sProduct::fulfilment()`, and the fee is read from the delivery
  method row. It does not drive sCommerce's storefront checkout; the demo has no storefront theme.
- Weights are stored on the products (sCommerce attribute `weight`: mug 0.35 kg, T-shirt 0.20,
  cap 0.15, poster 0.30). The flat courier fee does not use them.
