# Scenario 6: the admin enables payment methods in sCommerce, the customer picks one

> **Not available yet.** This scenario comes with aFina card **K18**, the payment-method bridge
> between sCommerce and aFina, which is not released. The stand does not run it. The steps below
> describe the intended flow so the scenario can be added once K18 lands; they are not tested.

**Will show:** payment methods are managed where shop admins expect them, in sCommerce. Each
aFina payment connection offers its methods (card, and later others) as sCommerce payment
methods; the admin switches them on or off, orders and names them, and the customer chooses one
at checkout. Payment status flows back into sCommerce's own payments ledger.

## Today

Without K18 the demo pays orders directly through aFina's `PaymentInitiator`
(`bin/demo.sh order`); sCommerce's payment methods list does not show the Stripe connection,
and the sCommerce order's payment status is not updated from aFina.

## Intended steps (with K18)

1. **Add the method from the connection.** An admin action (planned as an artisan command and
   a manager button) creates one sCommerce payment method row per aFina connection and method
   code, for example *Card (Stripe test)* for the demo's Stripe connection. Repeating the action
   changes nothing: a method the admin switched off stays off.

2. **Enable, order and name it.** In the manager: **Commerce > Payments**. The new method
   appears next to sCommerce's own methods. Switch it on, drag it to the top, give it a title
   and description per language.

3. **Disable another method.** Switch off a method (for example cash on delivery); it
   disappears from checkout at once.

4. **Customer checkout.** On the storefront checkout, the customer sees only the enabled
   methods in the admin's order, picks *Card*, and is sent to Stripe Checkout (here stripe-mock).
   The amount comes from the order on the server, never from the browser.

5. **Payment confirmed.** The signed `checkout.session.completed` arrives as in
   [scenario 1](01-card-payment-to-dolibarr.md). In addition to the Dolibarr export, the
   capture is written to sCommerce's payments ledger, so **Commerce > Orders** shows the order as
   paid.

6. **Test and live stay apart.** A test order only ever uses a test connection of the chosen
   provider; a live order a live one.

## What the demo will need

- A storefront checkout page (sCommerce `sCheckout`) on the demo site, since today orders are
  created by the seed tool.
- A seed step that adds the payment method from the Stripe test connection and a second,
  disabled method, to show the admin's choice.
- A `bin/demo.sh` command that places an order through the checkout with a chosen method.
