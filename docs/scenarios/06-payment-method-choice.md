# Scenario 6: payment methods at checkout

**Shows:** payment methods are managed where shop admins expect them, in sCommerce. aFina offers
the methods of a Stripe connection (card, SEPA Direct Debit) as sCommerce payment methods, and
aVoucher adds the gift card. The customer picks one at checkout. The rows come from the
**live** Stripe connection; a test order is paid through the **test** connection of the same
provider.

**Needs:** a running stand. Sign-ins: `bin/demo.sh credentials` (Jana's password is on the line
`customer jana.test@example.test / ...`).

## Steps

1. **Sign in as Jana.** Open <http://localhost:8621/login/>, enter `jana.test@example.test` and
   her password. The account page says *Signed in as Jana Testova (jana.test@example.test)*
   and *Your orders are test orders on this stand (trusted test customer)*.

2. **Open the checkout with something in the cart.** Add a product, for example the mug on
   <http://localhost:8621/kitchen/home-mug/> (**Add to cart**), and open
   <http://localhost:8621/checkout/>. A banner on top reads *Test mode: your orders are test
   orders, paid on the local Stripe mock. No real money moves.* The **Payment** section lists:

   ```
   Payment
   Card               Stripe
   SEPA Direct Debit  Stripe
   Gift card
   ```

   Card is preselected. In the form, the methods are the radio values
   `afina_<live connection public id>_card`, `afina_<live connection public id>_sepa_debit` and
   `giftcard`. Next to the summary are the **Gift card** and **Promo code** fields
   ([scenarios 9](09-gift-card-instant-delivery.md) and [10](10-promo-code.md)). With an empty
   cart the page only says *Your cart is empty*.

   A guest (signed out) sees the same three methods, without the test mode banner. A guest
   order is a live order.

3. **Pay with a method.** `bin/demo.sh order` takes the method from the same checkout form:

   ```bash
   bin/demo.sh order --items HOME-MUG:1                       # Card
   bin/demo.sh order --items HOME-CUSHION:1 --method sepa_debit
   ```

   For a card order (Jana, test) the result is `aFina payment <uuid> card captured`, ledger row
   `stripe-test`. In **Modules > aFina > Payments** the payment reads `stripe · test · final ·
   card`. The row the customer chose belongs to the live connection; aFina paid the test order
   on the test connection. The seeded guest order `HOME-1005` shows the other side:
   `stripe · live · final · card`, failed ([scenario 1](01-card-payment-to-dolibarr.md),
   Variations).

4. **The manager's list.** Sign in to <http://localhost:8621/manager/> as `admin` (or `manager`)
   and open **Commerce > Payments**:

   ```
   Method type                      Payment method name  Position  Mode
   aFina payment (stripe · card)        Card                 1     Published
   aFina payment (stripe · sepa_debit)  SEPA Direct Debit    2     Published
   Gift card (giftcard)                 Gift card            3     Published
   Bank Invoice (bank_invoice)          Bank invoice         4     Un-published
   Cash (cash)                          Cash                 5     Un-published
   ```

   Each row has an **Edit** button: title, position and on/off are edited here, in sCommerce.
   sCommerce's own Bank invoice and Cash methods are switched off, so the checkout does not
   offer them. **Modules > aFina > Connections**, section *sCommerce payment methods*, lists the
   two aFina rows (`card`, `sepa_debit`) with *Enabled Yes* and *Checkout Available*, and says
   *Titles, order and on/off are edited in sCommerce.*

5. **Add a method from a connection.** The seed created the rows with aFina's command (and
   aVoucher's for the gift card). Run the command in the shop container as `www-data`:

   ```bash
   bin/demo.sh compose exec -T evo su -s /bin/sh www-data -c 'cd core && php artisan afina:scommerce-payment-method --help'
   ```

   ```
   Description:
     Add a sCommerce payment method from an aFina payment connection (idempotent).

   Usage:
     afina:scommerce-payment-method [options] [--] <connection> <method>

   Arguments:
     connection                 aFina connection id or public id
     method                     Method code the provider offers, e.g. card or paypal

   Options:
         --inactive             Create the row switched off
         --position[=POSITION]  List position; default after the last method
         --title[=TITLE]        English title; default from the method code
   ```

   The connection ids are shown in **Modules > aFina > Connections**: `stripe <uuid>` with
   type `payment` and environment `live`. Running the command again for a method that exists
   changes nothing:

   ```bash
   bin/demo.sh compose exec -T evo su -s /bin/sh www-data -c 'cd core && php artisan afina:scommerce-payment-method <live connection id> card'
   ```

   ```
   [afina:scommerce-payment-method] exists afina_<live public id>_card (id 1, active).
   ```

   With the test connection the command refuses (exit code 1), before it creates anything:

   ```
   [afina:scommerce-payment-method] Add payment methods from the live connection; test orders use the test connection of the same provider.
   ```

   aVoucher's counterpart is `php artisan avoucher:giftcards:payment-method`:

   ```
   [avoucher:giftcards:payment-method] exists giftcard (id 3, active).
   ```

   AI agents use the MCP tools `afina.scommerce.payment_method.list` (read) and
   `afina.scommerce.payment_method.add` (write) for the same thing
   ([scenario 13](13-mcp-agents.md)).

## Why it holds

- **One row per live connection and method.** A test row would never take a live order, so
  aFina refuses to add one. For a test order (Jana's, `meta.integration.environment = test`),
  aFina switches to the test connection of the same provider. On the stand that connection uses
  the Stripe mock. The live connection has a fake key and is never reached.
- **The amount comes from the shop.** The browser sends only the chosen method. aFina opens the
  payment for the order total that sCommerce computed, and the Checkout Session carries it.
- **The status flows back into sCommerce.** The capture becomes a row in sCommerce's payments
  ledger (`stripe-test captured ...`), and **Commerce > Orders** shows the order as *Paid*.

## Notes

- The **Payment methods** filter in **Commerce > Orders** lists only *SEPA Direct Debit* and
  *Gift card*. The two aFina methods share the filter value `afina`, so the card and SEPA rows
  collapse into one entry.
- On the walk, **Commerce > Payments** printed two debug dumps above the page:
  `Interface "Doctrine\Common\Cache\Cache" not found` and
  `Interface "Spatie\Dropbox\RefreshableTokenProvider" not found`.
