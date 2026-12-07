# Scenario 14: cancelled and refunded order, cancelled in Dolibarr

**Shows:** when the shop manager cancels a paid order and all of its money goes back, aDolibarr
cancels the Dolibarr sales order it exported. It does so once, only for its own order, and only
while nothing has happened to that order in Dolibarr yet. Anything else is left to the operator,
with a code that says why.

**Needs:** a running stand and a gift card with at least 12.90 EUR on it. Placeholders and
trimmed output: see [scenario 1](01-card-payment-to-dolibarr.md). Codes are masked as
`TEST-****-****-XXXX-XXXX`; [scenario 9](09-gift-card-instant-delivery.md) shows how to buy a
card (`bin/demo.sh order --items GIFT-25:1`) and where its code is mailed.

How it works: aVoucher credits a gift card back when its order is cancelled
(`sCommerce.OrderCancelled`, aVoucher `redeem.credit_on_cancel`). The ledger then gets a `refund`
row and sCommerce sets the payment status to *Refunded*. Each change of the order is an aFina
`OrderUpdated` event. aDolibarr's order consumer cancels the Dolibarr order when an event
reports status `9` (canceled) and payment status `6` (refunded). It reads the order from the shop
again before it acts (aDolibarr config `sales_order.cancel_on_refund`, `cancel_statuses`,
`refunded_statuses`).

## Steps

1. **Pay an order with the gift card.** Pass the full code; it covers the whole 12.90 EUR, so
   nothing is paid by card:

   ```bash
   bin/demo.sh order --items HOME-MUG:1 --delivery pickup --giftcard TEST-XXXX-XXXX-XXXX-XXXX
   ```

   ```
     storefront: gift card TEST-****-****-XXXX-XXXX -> HTTP 200 The gift card has been added.
     storefront: order HOME-1xxx placed (test, 12.90 EUR): checkout answered success - sCommerce::order.success
   == Order HOME-1xxx (#<id>, test): 12.90 EUR, pickup, jana.test@example.test, HOME-MUG x1
     aFina      payment <uuid> giftcard captured 12.90 EUR
     ledger     giftcard-test captured 12.90; captured 12.90, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 12.90 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
   ```

2. **Cancel it in the manager.** Sign in as `manager` (or `admin`) and open **Commerce**. Open
   the order, set **Status** to **Canceled** and save. Leave the payment status as it is. The
   card is credited back on its own.

3. **See the result** (the worker delivers the events within seconds):

   ```bash
   bin/demo.sh status HOME-1xxx
   ```

   ```
     ledger     giftcard-test captured 12.90; giftcard-test refunded 12.90; captured 12.90, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 1 attempt(s)
     shop       order cancelled and fully refunded (sCommerce status 9, payment status 6): nothing due
     cancel     adolibarr/<uuid>/test/orders.v1 succeeded after 1 attempt(s) (cancelled)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), canceled, total 12.90 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
   ```

   The Dolibarr order now has status `-1` (*Canceled* on its card page). The `cancel` line is
   aDolibarr's answer to the order's `OrderUpdated` events. Saving the status gave two events:
   the first still said *Paid* and was skipped (`not_cancelled`); the second came with the
   refund and cancelled the order. Only answers that tried to cancel are listed. A later change
   of the cancelled order adds a line with `(unchanged)`; on the walk, a new phone number saved on
   the order did that, and Dolibarr was not written to again. The order
   manager in sCommerce still shows the total as *Balance due*; `status` and `verify` count a
   cancelled, fully refunded order as settled.

   The gift card has its 12.90 EUR back. `avoucher.giftcards` (MCP, `--tool-arg last4=XXXX`)
   shows it in the card's journal:

   ```
   { "action": "credited", "actor": "scommerce-cancel",
     "data": { "redemption": "<uuid>", "credit": "<uuid>", "amount_minor": 1290, "currency": "EUR",
               "order_source": "scommerce", "order_local_id": "<id>", "reason": "order cancelled" } }
   ```

4. **The agent's view.** `adolibarr.order` ([scenario 13](13-mcp-agents.md)) reports the
   cancelled export:

   ```bash
   bin/demo.sh compose exec -T inspector mcp-inspector --cli --server evo-shop-manager --method tools/call --tool-name adolibarr.order --tool-arg order=<id>
   ```

   ```
   "state": "cancelled",
   "export":   { "dolibarr_order_id": <n>, "ref": "SO<yymm>-<nnnn>", "state": "cancelled", "verified": true, "adopted": false },
   "dolibarr": { "id": <n>, "ref": "SO<yymm>-<nnnn>", "status": -1, "status_label": "canceled", ... }
   ```

   `adolibarr.status` shows the setting under `export`:
   `"cancel_on_refund": {"enabled": true, "off_reason": null, "cancel_statuses": [9], "refunded_statuses": [6]}`.

## When the Dolibarr order is not cancelled

The delivery goes `dead` with its code, and the manager's
**Deliveries** tab shows the remedy. The operator handles the order in Dolibarr and then closes
the delivery.

- **Already shipped.** A shipment was created and validated in Dolibarr before the cancel, so
  the order is *shipment in process*:

  ```
    cancel     adolibarr/<uuid>/test/orders.v1 dead after 1 attempt(s) - PermanentIntegrationException: ORDER_CANCEL_BLOCKED: Dolibarr order SO<yymm>-<nnnn> is being shipped, so it was not cancelled; cancel or credit it in Dolibarr.
  ```

  A draft shipment is enough. The order is still *validated*, but it has a shipment:
  `ORDER_CANCEL_BLOCKED: Dolibarr order SO<yymm>-<nnnn> has shipments, so it was not cancelled`.
  By aDolibarr's rules, an invoiced order, a draft, a closed order or an order without this
  export's `ref_ext` is blocked the same way; those were not walked on the stand.
- **Validation moved stock.** If Dolibarr takes stock out when an order is validated
  (`STOCK_CALCULATE_ON_VALIDATE_ORDER`), only Dolibarr's own Cancel puts it back:

  ```
    cancel     adolibarr/<uuid>/test/orders.v1 dead after 1 attempt(s) - PermanentIntegrationException: ORDER_CANCEL_STOCK: Validating Dolibarr order SO<yymm>-<nnnn> moved stock, which only Dolibarr's own Cancel returns; cancel it in Dolibarr.
  ```

  The stand's Dolibarr does not set this constant. Its stock moves only through the seed's
  opening stock, so the main path above cancels. For the walk, the constant was set to `1` in
  Dolibarr's `llx_const`, and the validation of the next order logged a stock movement *Order
  SO<yymm>-<nnnn> validated* (-1). The constant was then deleted again.
- **Cancelled, not refunded.** A card order cancelled in the manager keeps its Stripe payment.
  The stand offers no refund of a card payment in the manager ([scenario 12](12-afina-manager-module.md)).
  Its payment status stays *Paid*, every event is skipped (`not_cancelled`) and the Dolibarr order
  stays *validated*.

## Why it holds

- **The shop decides, at the moment of the cancel.** The event only names the order. aDolibarr
  reads the order from sCommerce again and cancels only if it is still cancelled and refunded.
- **Only its own order.** The Dolibarr order must carry this export's `ref_ext`
  (`evo:default:order:<id>`) and be *validated*, not invoiced and without shipments.
- **Once.** A cancelled export is final. Later events answer `unchanged`, and a replayed
  capture does not validate the order again.
- **Written and read back.** Dolibarr's REST API has no cancel call, so aDolibarr writes the
  status with `PUT orders/{id}` and reads it back (`ORDER_CANCEL_FAILED` if Dolibarr did not keep
  it). On Dolibarr 20.0.4 the status stays at `-1`. This skips Dolibarr's `ORDER_CANCEL`
  trigger, which is why an order whose validation moved stock is refused instead.
- **Rights.** The stand's API key is the Dolibarr admin's. It can read orders, their shipments
  (`orders/{id}/shipment`) and `setup/conf/STOCK_CALCULATE_ON_VALIDATE_ORDER`. A non-admin API
  user needs the sales order rights (read, create/modify) and the shipment read right. To read the
  constant, its login must be the one set in Dolibarr's `API_LOGINS_ALLOWED_FOR_CONST_READ`. The
  mapping check reads products, warehouses and the payment and shipping dictionaries.
