# Scenario 4: unmapped product, retried until the mapping is saved

**Shows:** a product the ERP cannot identify does not block the payment and is not exported
wrongly. The export stops with a clear code naming the mapping that is missing, and completes
by itself once an operator saves that mapping.

**Needs:** a running stand.

How products are matched: aDolibarr links an order line to a Dolibarr product by SKU. It uses,
in this order, a `product_sku` mapping (SKU -> Dolibarr product id), a stored link of the shop
product, and finally the Dolibarr product whose ref equals the SKU. Most demo SKUs equal their
Dolibarr refs. `DEMO-SOCKS` is stored in Dolibarr as `SOCKS-MERINO`, and the seed saves the
mapping `product_sku` DEMO-SOCKS -> SOCKS-MERINO, so
`bin/demo.sh order --items DEMO-SOCKS:2` exports at once with a `SOCKS-MERINO` line.
`DEMO-POSTER` (Art poster A2) is stored as `POSTER-A2`, and the seed saves no mapping for it,
so nothing matches.

## Steps

1. **Pay an order with the poster.**

   ```bash
   bin/demo.sh order --items DEMO-POSTER:1 --delivery pickup
   ```

   ```
   sCommerce: order DEMO-2xxx (#<id>), 15.00 EUR, pickup, customer jana.test@example.test
     DEMO-POSTER x1   15.00 EUR  shipped
   ...
     payment    captured, 15.00 EUR captured
     ...
     delivery   retry after 1 attempt(s) (next attempt <time> UTC) - RetryableIntegrationException: UNMAPPED_PRODUCT: No Dolibarr product is mapped to this SKU. [product_sku:DEMO-POSTER]
     Dolibarr   no sales order yet
   ```

   The payment is captured. The export names the missing mapping: domain `product_sku`, key
   `DEMO-POSTER`.

2. **See it keep retrying.** `bin/demo.sh status DEMO-2xxx` shows the attempt count growing,
   with the same `UNMAPPED_PRODUCT` error. Dolibarr has no order for it
   (<http://localhost:8622/commande/list.php>).

3. **Save the mapping.** aFina has no mapping screen yet, so the demo saves it through aFina's
   `MappingRepository`, as a manager screen would:

   ```bash
   bin/demo.sh map DEMO-POSTER POSTER-A2
   ```

   ```
   aFina: mapping product_sku DEMO-POSTER -> Dolibarr product POSTER-A2 (#<n>) saved for the Dolibarr test connection
   ```

4. **Wait for the next attempt** (at most a minute with the demo backoff), then:

   ```bash
   bin/demo.sh status DEMO-2xxx
   ```

   ```
     delivery   succeeded after <n> attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 15.00 EUR incl. VAT, ref_ext evo:default:order:<id>; orders with this ref_ext: 1
       POSTER-A2    Art poster A2                x1     15.00 EUR  product
   ```

   The order line points at Dolibarr's `POSTER-A2`. With store pickup there is no delivery fee,
   so there is no `SHIPPING` line; the order's shipping method is **In-Store Collection**
   (mapping `shipping_method` pickup -> CATCH).

5. **Repeat the scenario** (optional): `bin/demo.sh unmap DEMO-POSTER` deletes the mapping
   again, so the next poster order fails the same way. (aFina has no API to delete a mapping;
   this demo command removes the row.)

## Behaviour to know

- A delivery that is still in `retry` runs again on its own backoff, so the mapping takes
  effect at the next attempt.
- A delivery that already went `dead` (all attempts used up) is redelivered at once when the
  mapping it names is saved: aDolibarr listens for saved mappings and redelivers its dead
  deliveries whose error carries `[product_sku:DEMO-POSTER]`.
- The other missing-mapping codes work the same way, each naming its mapping:
  `UNMAPPED_PAYMENT_METHOD`, `UNMAPPED_SHIPPING_METHOD`, `UNMAPPED_TAX_RATE`,
  `UNMAPPED_WAREHOUSE`, `UNMAPPED_SHIPPING_PRODUCT`.
- aDolibarr's `sales_order.unmapped_line = free_text` setting would instead export such a line
  as text without a product.
