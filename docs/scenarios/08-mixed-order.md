# Scenario 8: mixed order, physical goods and a gift card

**Shows:** one order with a shipped product and a gift card, and a gift-card-only order without
any delivery. Gift cards are sCommerce products of the **Virtual** type: not shipped and not
counted against inventory.

**Needs:** a running stand. The seed already made both kinds: `DEMO-1002` (cap + 25 EUR gift
card, courier) and `DEMO-1003` (50 EUR gift card, guest, no delivery).

## The gift card products

In the manager, **Commerce > Products**, open `GIFT-25` or `GIFT-50`: the product type is
**Virtual**.
The type is selectable because the stand enables it in **Commerce > Settings**, *Available
types* (sCommerce offers only Simple and Grouped by default).

sCommerce decides per line whether it ships and whether it counts inventory
(`sProduct::fulfilment()`, which a `sCommerce.ResolveProductFulfilment` listener can override):
Virtual and Service products do neither. The flags are stored on each order line as
`requires_shipping` and `tracks_inventory`. An order with no shipped line needs no delivery
method and no address; sCommerce then stores the delivery as
`{"method": "", "required": false, "cost": 0}`.

## Steps

1. **Mixed order.**

   ```bash
   bin/demo.sh order --items DEMO-CAP:1,GIFT-25:1 --delivery courier
   ```

   ```
   sCommerce: order DEMO-2xxx (#<id>), 47.40 EUR, courier, customer jana.test@example.test
     DEMO-CAP    x1   18.50 EUR  shipped
     GIFT-25     x1   25.00 EUR  virtual, not shipped
   ...
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 47.40 EUR incl. VAT, ref_ext evo:default:order:<id>; orders with this ref_ext: 1
       SHIPPING     Delivery                     x1      3.90 EUR  service
       DEMO-CAP     Baseball cap                 x1     18.50 EUR  product
       GIFT-25      Gift card 25 EUR             x1     25.00 EUR  service
   ```

   The courier fee is charged once for the shipped cap. In Dolibarr the gift card line is a
   **service** line (aDolibarr sends lines that need no shipping with product type 1) linked to
   the Dolibarr service `GIFT-25`.

2. **Gift cards only, as a guest.**

   ```bash
   bin/demo.sh order --items GIFT-50:1 --guest
   ```

   ```
   sCommerce: order DEMO-2xxx (#<id>), 50.00 EUR, no delivery, guest peter.guest@example.test
     GIFT-50     x1   50.00 EUR  virtual, not shipped
   ...
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 50.00 EUR incl. VAT, ...
       GIFT-50      Gift card 50 EUR             x1     50.00 EUR  service
   ```

   With only virtual lines the tool picks no delivery method by itself. In Dolibarr the order
   has no `SHIPPING` line and no shipping method, and it is validated like the others. The
   customer is the guest Peter Guest: aDolibarr creates a Dolibarr thirdparty from the order's
   contact data (name, email, phone; no address is needed).

3. **Open both orders in Dolibarr** (<http://localhost:8622/commande/list.php>). The
   gift-card-only order's public note (**Notes** tab) holds just the customer name, since there
   is no delivery address.

## Observed limitations (aDolibarr D05)

- **One VAT rate per order.** aDolibarr takes the rate from the `tax_rate` mapping for the
  delivery country and applies it to every line, so the gift card line carries 20 % VAT like the
  goods. In many EU countries a multi-purpose voucher is not taxed when sold, only when
  redeemed; per-product tax treatment is not available in aDolibarr yet.
- **Gift cards are exported as products sold.** Nothing marks them as vouchers or issues a code;
  see [scenario 9](09-gift-card-instant-delivery.md).
