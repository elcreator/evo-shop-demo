# Scenario 9: gift card bought, mailed and redeemed

**Shows:** the whole life of a gift card.
- The customer buys a card and gets a unique code right after the payment is captured: on the
  thank-you page, by mail and in her account.
- She pays a later order with it, first in full, then in part, with the rest paid by card.
- The balance goes down with each use and never below zero.

**Needs:** a running stand. Placeholders and trimmed output: see
[scenario 1](01-card-payment-to-dolibarr.md). Codes are masked here as
`TEST-****-****-XXXX-XXXX`. The seed already went through this once: `HOME-1002` bought a 50 EUR
card, and `HOME-1003` spent all of it.

## Steps

1. **Buy a gift card.**

   ```bash
   bin/demo.sh order --items GIFT-50:1
   ```

   ```
     storefront: order HOME-1xxx placed (test, 50.00 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8624/pay/cs_test_...
     Stripe mock: paid, the customer returns to http://localhost:8621/thank-you/?order=<identifier>
     Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
     storefront: thank-you page shows 1 gift card code(s): TEST-****-****-XXXX-XXXX
   == Order HOME-1xxx (#<id>, test): 50.00 EUR, none, jana.test@example.test, GIFT-50 x1
     aFina      payment <uuid> card captured 50.00 EUR
     ledger     stripe-test captured 50.00; captured 50.00, outstanding 0.00 EUR
     aVoucher   1 gift card(s) issued
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 2 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 50.00 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       GIFT-ADVANCE      Gift card sold (voucher liability) x1     50.00 EUR  VAT 0 %
   ```

   The order has no delivery (`none`) because it holds only a Virtual product. In Dolibarr the
   card is a voucher liability at 0 % VAT ([scenario 8](08-mixed-order.md)). The code is issued
   by aVoucher's consumer `avoucher/test/giftcards.v1` once the order is fully paid. The
   command reloads the thank-you page until the code appears.

2. **The code on the thank-you page.** The thank-you page shows the codes of the order only to
   the browser session that placed it (aVoucher's `[!aVoucherCodes!]`, uncached). Opened from
   another browser, the same URL shows the order and its payment, without codes.

3. **The code in Mailpit.** Open <http://localhost:8625/>. The newest message is from
   `shop@hearth.example.test` to `jana.test@example.test`, subject
   **Your gift card from Hearth & Co.**:

   ```
   Thank you for your order. Here are your gift cards:

   *TEST-****-****-XXXX-XXXX* 50.00 EUR Test card: not valid for real purchases

   You can also view your gift cards online for 30 days: Show my gift cards ( http://localhost:8621/avoucher/codes/<token> )

   Keep this email: the code is all you need to pay with the card.

   Hearth & Co.
   ```

   One mail per paid order with gift cards. `bin/demo.sh verify` counts them:
   `Mailpit: N gift card code(s) mailed to jana.test@example.test`.

   **Show my gift cards** opens a signed page with the order's cards, valid for 30 days and
   without a sign-in. The link carries the shop's published address (`EVO_SITE_HOSTNAMES`), as
   the mail is sent by the worker, which has no request to take the host from.

4. **Redeem it in full.** Copy the full code from Mailpit, then:

   ```bash
   bin/demo.sh order --items HOME-MUG:1 --delivery pickup --giftcard TEST-XXXX-XXXX-XXXX-XXXX
   ```

   The command enters the code in the checkout's **Gift card** field (`/avoucher/giftcard`) and
   picks the payment method **Gift card**. The card covers the whole order, so no Stripe page
   opens:

   ```
     storefront: gift card TEST-****-****-XXXX-XXXX -> HTTP 200 The gift card has been added.
     storefront: order HOME-1xxx placed (test, 12.90 EUR): checkout answered success - sCommerce::order.success
   == Order HOME-1xxx (#<id>, test): 12.90 EUR, pickup, jana.test@example.test, HOME-MUG x1
     aFina      payment <uuid> giftcard captured 12.90 EUR
     ledger     giftcard-test captured 12.90; captured 12.90, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 1 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 12.90 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       HOME-MUG          Stoneware mug Tatra                x1     12.90 EUR  VAT 20 %
   ```

   aVoucher recorded the gift card payment through aFina (method `giftcard`), the same way as a
   Stripe capture. The Dolibarr order has payment type **Gift card** (`GIFT`). The card has
   37.10 EUR left.

5. **Redeem the rest, pay the difference by card.**

   ```bash
   bin/demo.sh order --items HOME-BLANKET:1 --delivery courier --giftcard TEST-XXXX-XXXX-XXXX-XXXX
   ```

   ```
     storefront: gift card TEST-****-****-XXXX-XXXX -> HTTP 200 The gift card has been added.
     storefront: order HOME-1xxx placed (test, 82.90 EUR): checkout answered success - sCommerce::order.success; redirect http://localhost:8621/pay/?order=<identifier>
     storefront: pay page, card for the rest -> HTTP 200; redirect http://localhost:8624/pay/cs_test_...
     Stripe mock: paid, the customer returns to http://localhost:8621/thank-you/?order=<identifier>
     Stripe mock: signed checkout.session.completed -> aFina webhook HTTP 200
   == Order HOME-1xxx (#<id>, test): 82.90 EUR, courier, jana.test@example.test, HOME-BLANKET x1
     aFina      payment <uuid> giftcard captured 37.10 EUR
     aFina      payment <uuid> card captured 45.80 EUR
     ledger     giftcard-test captured 37.10; stripe-test captured 45.80; captured 82.90, outstanding 0.00 EUR
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 2 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     delivery   adolibarr/<uuid>/test/orders.v1 succeeded after 2 attempt(s)
     delivery   afina/scommerce/ledger.v1        succeeded after 1 attempt(s)
     delivery   avoucher/test/giftcards.v1       succeeded after 1 attempt(s)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), validated, total 82.90 EUR incl. VAT, ref_client 1xxx, ref_ext evo:default:order:<id>
       HOME-BLANKET      Merino wool blanket                x1     79.00 EUR  VAT 20 %
       SHIPPING          Delivery                           x1      3.90 EUR  VAT 20 %
   ```

   The card paid its remaining 37.10 EUR. The checkout then sent the customer to the order's pay
   page (`/pay/?order=<identifier>`), where she chose **Card** for the remaining 45.80 EUR.

   There are two payments and two `PaymentCaptured` events, so each consumer appears twice.
   aDolibarr exports only a fully paid order, so it made **one** sales order, after the card
   payment. The Dolibarr payment type is **Gift card**, the order's checkout method.

6. **The account page.** Sign in on <http://localhost:8621/login/> as Jana and open
   <http://localhost:8621/account/>. **Your gift cards** lists every card she bought, for
   example:

   ```
   TEST-****-****-XXXX-XXXX
   Value: 50.00 EUR
   Balance: 0.00 EUR
   Test card: not valid for real purchases
   ```

   **Your orders** shows each order's payments, for the blanket:
   `giftcard-test captured 37.10 €` and `stripe-test captured 45.80 €`.

7. **A spent or wrong code is refused.**

   ```bash
   bin/demo.sh order --items HOME-MUG:1 --delivery pickup --giftcard TEST-XXXX-XXXX-XXXX-XXXX   # the spent card
   ```

   ```
   FAILED: the gift card was not accepted: {"success":false,"message":"This gift card has no balance available right now.","error_code":"GIFTCARD_NO_BALANCE","cards":[]}
     storefront: gift card TEST-****-****-XXXX-XXXX -> HTTP 422 This gift card has no balance available right now.
   ```

   An unknown code gives `HTTP 422 This gift card code cannot be used. Check the code and try
   again later.` (`GIFTCARD_INVALID`). In both cases no order is placed.

## Why it holds

- **Issued once.** Codes are issued by a consumer of `PaymentCaptured`, keyed to the order.
  `bin/demo.sh replay` of the gift card order ([scenario 2](02-duplicate-webhook.md)) is
  answered `duplicate`. On the walk the order still had `1 gift card(s) issued` afterwards, and
  Mailpit got no new message.
- **A gift card is a payment.** Redemption goes through aFina like a Stripe capture (internal
  source `giftcard`, ledger row `giftcard-test`). The order total and the Dolibarr lines stay the
  same however the order was paid.
- **The balance is the limit.** A code with no balance is refused at the checkout, before an
  order exists.
