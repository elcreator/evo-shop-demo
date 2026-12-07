# Scenario 4: unmapped product, retried until the mapping is saved

**Shows:** a product the ERP cannot identify does not block the payment and is not exported
wrongly. The export stops with a code that names the missing mapping, the manager lists it as
a missing mapping, and the export completes by itself once the mapping is saved.

**Needs:** a running stand. Placeholders and trimmed output: see
[scenario 1](01-card-payment-to-dolibarr.md).

How products are matched: aDolibarr links an order line to a Dolibarr product by SKU. A
`product_sku` mapping (SKU -> Dolibarr product id) wins. Otherwise the Dolibarr product whose ref
equals the SKU is used. Every Hearth & Co. SKU equals its Dolibarr ref (towel colours included:
`HOME-TOWEL-SAGE`, `-SAND`, `-WHITE`), except `HOME-VASE` (Stoneware vase Dune). Dolibarr
stores the vase as `VASE-STONE`, and the seed saves no mapping for it, so nothing matches.

## Steps

1. **Pay an order with the vase.**

   ```bash
   bin/demo.sh order --items HOME-VASE:1 --delivery pickup
   ```

   ```
     storefront: order HOME-1xxx placed (test, 34.00 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8624/pay/cs_test_...
     Stripe mock: paid, the customer returns to http://localhost:8621/thank-you/?order=<identifier>
     Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
   == Order HOME-1xxx (#<id>, test): 34.00 EUR, pickup, jana.test@example.test, HOME-VASE x1
     aFina      payment <uuid> card captured 34.00 EUR
     ledger     stripe-test captured 34.00; captured 34.00, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 retry after 2 attempt(s) (next attempt <time> UTC) - RetryableIntegrationException: UNMAPPED_PRODUCT: No Dolibarr product is mapped to this SKU. [product_sku:HOME-VASE]
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   no sales order
   ```

   The payment is captured and the shop's ledger is paid. The export names the missing
   mapping: domain `product_sku`, key `HOME-VASE`.

2. **See it in the manager.** Sign in as `manager` (or `admin`) and open
   **Modules > aFina > Mappings**. Under **Missing mappings**:

   ```
   Domain        Site value   Error code         Failed deliveries
   product_sku   HOME-VASE    UNMAPPED_PRODUCT   1
   ```

   The row has a *Service value* field, a *Reason* field and a **Save mapping** button. The
   Service value of a `product_sku` mapping is the **numeric Dolibarr product id**, not the
   product's ref. aDolibarr checks the value with Dolibarr before aFina saves it: the id must
   exist, and a ref is refused with the matching id as the suggestion. Type `VASE-STONE` with any
   reason and press **Save mapping**. Nothing is saved, and the page says:

   ```
   Please check the form. Enter the numeric Dolibarr id, not the ref or code: product 8 has the ref or code VASE-STONE.
   ```

   On a freshly seeded stand the vase is product `8`. `bin/demo.sh map` (step 3) prints the id
   as `#<n>`. Typing that id and pressing **Save mapping** saves it. The page says *Mapping saved.
   Deliveries queued again: 0.* because the delivery is still in `retry` and its next attempt
   picks the mapping up; on the walk the order was exported within a minute (step 4). The row
   then says *Mapped now; retry the deliveries if they did not restart.* To walk
   step 3 with the command instead, skip the form or delete the mapping again with
   `bin/demo.sh unmap HOME-VASE`.

   An AI agent sees the same list with the MCP tool `adolibarr.unmapped`
   ([scenario 13](13-mcp-agents.md)):

   ```
   "missing": [ { "domain": "product_sku", "key": "HOME-VASE", "error_code": "UNMAPPED_PRODUCT",
                  "mapped_now": false, "deliveries": { "dead": 0, "retry": 1 }, "orders": [ "<id>" ], ... } ]
   ```

   `bin/demo.sh status HOME-1xxx` shows the attempt count growing, with the same
   `UNMAPPED_PRODUCT` error. Dolibarr has no order for it.

3. **Save the mapping.** The command saves it through aFina's `MappingRepository`. It looks up
   the Dolibarr product id by its ref, so it stores the id, as the form does:

   ```bash
   bin/demo.sh map HOME-VASE VASE-STONE
   ```

   ```
   aFina: mapping product_sku HOME-VASE -> Dolibarr product VASE-STONE (#<n>) saved for the Dolibarr test connection
   ```

4. **Wait for the next attempt** (at most a minute with the demo backoff; on the walk it took
   under 50 seconds), then:

   ```bash
   bin/demo.sh status HOME-1xxx
   ```

   ```
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 4 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 34.00 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       VASE-STONE        Stoneware vase Dune                x1     34.00 EUR  VAT 20 %
   ```

   The order line points at Dolibarr's `VASE-STONE`. Store pickup has no fee, so there is no
   `SHIPPING` line. The order's shipping method is **In-Store Collection** (mapping
   `shipping_method` pickup -> CATCH). **Missing mappings** in the manager says again
   *No failed delivery is waiting for a mapping.*

5. **Reset the scenario.** Delete the mapping again, so the next vase order fails the same way
   and the stand is back as seeded:

   ```bash
   bin/demo.sh unmap HOME-VASE
   ```

   ```
   aFina: mapping product_sku HOME-VASE deleted
   ```

   A second `unmap` prints `aFina: no product_sku mapping for HOME-VASE`. The command deletes the
   database row directly. In the product, a mapping is deleted with the **Delete** button in
   **Modules > aFina > Mappings**, or with the MCP tool `afina.mapping.delete`.

## Behaviour to know

- A delivery that is still in `retry` runs again on its own backoff, so the mapping takes
  effect at the next attempt.
- When all attempts are used up, the delivery goes `dead`. Saving the mapping it names
  redelivers it: the manager says so above the list (*Saving a missing mapping retries the
  deliveries that failed on it*).
- The other missing-mapping codes work the same way, each naming its mapping. Examples are
  `UNMAPPED_PAYMENT_METHOD` and `UNMAPPED_SHIPPING_METHOD`.
- Every save is checked with Dolibarr first: in the manager form, with `afina.mapping.save` and
  with `adolibarr.mapping.save`. Product, voucher product and warehouse values must be ids that
  exist in Dolibarr; payment and shipping method values must be ids from Dolibarr's dictionaries.
  A ref or dictionary code is refused and the matching id is suggested (`suggested_value` over
  MCP). Tax values are checked for shape only. If Dolibarr cannot be asked (down, key or rights
  refused), nothing is saved either (`afina.mapping_unchecked`).
- `adolibarr.status` (MCP) reports the export setting `"unmapped_line": "fail"`. That is why
  the line is not exported as free text.
