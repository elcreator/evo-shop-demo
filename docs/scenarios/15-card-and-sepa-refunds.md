# Scenario 15: card and SEPA refunds from the order screen

**Shows:** the admin refunds a card payment from the sCommerce order screen, first in part and
then the rest. sCommerce hands the refund to aFina, aFinaStripe creates it at Stripe (the
Checkout mock's Refunds API), and the signed refund webhooks come back to aFina. A SEPA refund
stays pending until the bank confirms it. A double click creates one refund, not two. The Shop
manager has no Refund button.

**Needs:** a running, seeded stand. Placeholders and trimmed output: see
[scenario 1](01-card-payment-to-dolibarr.md). `re_local_...` is a refund id of the Checkout
mock, `<nonce>` the per-page token of a Refund button.

How it works:

- Every captured row in the order's *Payments* block has its own amount field, a reason and a
  **Refund** button. The button posts the row and the page's nonce to sCommerce, which passes
  the refund to the aFina card or SEPA method (`DelegatedPaymentOperationsInterface`).
- aFina reserves the amount in `afina_refunds` before it calls the provider, so a second refund
  cannot take more than is left, even while the first is still pending. The idempotency key
  comes from the order, the row and the nonce. A second post of the same form returns the
  first answer and starts no second refund. aFinaStripe sends Stripe an `Idempotency-Key`
  derived from the same key, and the mock answers a repeated key with the first refund.
- The mock answers `POST /v1/refunds` first, then posts the signed `refund.created` and
  `charge.refunded`. aFina records the refund fact from `refund.created` (or later from
  `refund.updated`) and publishes `PaymentRefunded`. The worker writes the `refund` row of the
  sCommerce ledger.
- Refunding needs two permissions: `scommerce_payment_refund` shows the button and
  `afina_refund` lets aFina carry it out. The seed gives both to the Administrator role and
  neither to the Shop manager.

The seed already walks this on two orders of its own, the last two it places:

- a card order gets a 12.90 refund posted twice, then the rest, and is then cancelled;
- a SEPA order gets a 24.00 refund that the bank confirms.

`bin/demo.sh verify` checks both under `== Refunds`. The steps below do the same on new orders.

## Steps

1. **Place a card order.**

   ```bash
   bin/demo.sh order --items HOME-MUG:2,HOME-CANDLE:1
   ```

   It is paid on the Checkout mock: `ledger stripe-test captured 48.20`.

2. **Refund one mug as the admin.** Sign in to `http://localhost:8621/manager/` as `admin`
   (`bin/demo.sh credentials`), open **Modules > Commerce**, then the order. The `stripe-test`
   row reads:

   ```
   1  final  captured  48.20 EUR  stripe-test  pi_local_...  [48.20] [Reason] [Refund]
   ```

   Set the amount to `12.90`, type a reason and press **Refund**. The same from the command line,
   posting the form twice as a double click would:

   ```bash
   bin/demo.sh refund HOME-1xxx 12.90 --twice
   ```

   ```
     manager: admin refunds 12.90 EUR of the stripe-test row (48.20 EUR) -> HTTP 200 succeeded: The payment action is completed.
     Stripe mock: signed refund.created -> aFina webhook HTTP 200
     Stripe mock: signed charge.refunded -> aFina webhook HTTP 200
     manager: the same form posted again (double click) -> HTTP 200 succeeded; refunds of this form: 1 at aFina, 1 at the Stripe mock
   == Order HOME-1xxx (#<id>, test): 48.20 EUR, courier, jana.test@example.test, HOME-MUG x2, HOME-CANDLE x1
     aFina      payment <uuid> card captured 48.20 EUR
     refund     12.90 EUR confirmed (aFina), Stripe refund re_local_...
     ledger     stripe-test captured 48.20; stripe-test refunded 12.90; captured 48.20, refunded 12.90, outstanding 12.90 EUR
   ```

   A card refund is confirmed at once and its ledger row is written right away. The order
   screen lists it under the payment:

   ```
   1  final   captured  48.20 EUR  stripe-test  pi_local_...                 [35.30] [Reason] [Refund]
   2  refund  refunded  12.90 EUR  stripe-test  re_local_... ↳ pi_local_...
   Order total: 48.20 EUR · Paid: 35.30 EUR · Balance due: 12.90 EUR
   ```

   The 12.90 *Balance due* is not owed by anyone; see [Known limits](#known-limits). The refunds of
   the order's PaymentIntent are in the mock's Refunds API (with the stand's test secret key):

   ```bash
   curl -s -H "Authorization: Bearer $(cat secrets/stripe_secret_key)"      "http://localhost:8624/v1/refunds?payment_intent=pi_local_..."
   ```

   The mock's home page `http://localhost:8624/` lists every refund it holds.

   The double click is safe only within one page: a reloaded page has a new nonce, so pressing
   Refund again after a reload is a new refund of what is left.

3. **Refund the rest.** Reload the order; the amount field now offers `35.30`. Press **Refund**,
   or:

   ```bash
   bin/demo.sh refund HOME-1xxx
   ```

   ```
     refund     12.90 EUR confirmed (aFina), Stripe refund re_local_...
     refund     35.30 EUR confirmed (aFina), Stripe refund re_local_...
     ledger     stripe-test captured 48.20; stripe-test refunded 12.90; stripe-test refunded 35.30; captured 48.20, refunded 48.20, outstanding 0.00 EUR
   ```

   The payment row has no amount field and no Refund button any more, and the mock refuses
   another refund of that PaymentIntent with `charge_already_refunded`.

4. **Cancel the order.** Set its status to **Canceled** and save. The order is cancelled and
   refunded in full, so aDolibarr cancels the Dolibarr sales order, as in
   [scenario 14](14-cancelled-refunded-order.md):

   ```
     shop       order cancelled and fully refunded (sCommerce status 9, payment status 6): nothing due
     cancel     adolibarr/<uuid>/test/orders.v1 succeeded after 1 attempt(s) (cancelled)
     Dolibarr   sales order SO<yymm>-<nnnn> (#<n>), canceled, total 48.20 EUR incl. VAT, ...
   ```

   The order screen still says `Paid: 0.00 EUR · Balance due: 48.20 EUR` (see Known limits).
   The other order works too: cancel first, then refund. The Dolibarr order is cancelled once
   the last refund lands.

5. **Refund a SEPA payment.** `bin/demo.sh order --method sepa_debit` pays and confirms the debit
   on the mock ([scenario 11](11-sepa-debit.md) shows the steps). Then refund the towel:

   ```bash
   bin/demo.sh order --items HOME-TOWEL-WHITE:1 --method sepa_debit
   bin/demo.sh refund HOME-1xxx 24.00
   ```

   ```
     manager: admin refunds 24.00 EUR of the stripe-test row (27.90 EUR) -> HTTP 202 pending: The payment provider accepted the request. The result is recorded when the provider confirms it. aFina sent the refund; the provider confirms it later.
     Stripe mock: signed refund.created -> aFina webhook HTTP 200
     Stripe mock: signed charge.refunded -> aFina webhook HTTP 200
     refund     24.00 EUR pending (aFina), Stripe refund re_local_...; the bank confirms it on http://localhost:8624/pay/cs_test_...
     ledger     stripe-test captured 27.90; captured 27.90, outstanding 0.00 EUR
   ```

   On the order screen the manager reads the same *pending* message. The ledger has no refund
   row yet, and the 24.00 stay reserved: a second refund of the full 27.90 is refused with
   "The amount is more than is left to refund, counting refunds that are still in progress."

6. **The bank confirms the refund.** Open the session page the output names (or the mock's home
   page). Under *Refunds* it reads:

   ```
   24.00 EUR pending  re_local_...
   The SEPA refund is processing; at Stripe the bank takes several business days.
   [Bank confirms the refund (send refund.updated)]
   ```

   Press the button, or:

   ```bash
   bin/demo.sh refund-confirm HOME-1xxx
   ```

   ```
     Stripe mock: signed refund.updated -> aFina webhook HTTP 200
     refund     24.00 EUR confirmed (aFina), Stripe refund re_local_...
     ledger     stripe-test captured 27.90; stripe-test refunded 24.00; captured 27.90, refunded 24.00, outstanding 24.00 EUR
   ```

   If aFina did not take a refund webhook, the page offers **Resend refund webhooks**. The bank
   cannot confirm a refund before the shop has its `refund.created`.

7. **Read the refund over MCP.** `afina.payment.list` with `order=<id>` (MCP Inspector, server
   `evo-shop-manager`) lists the payment with `refunded_minor: 2400`, a `refund` fact and the
   refund itself:

   ```json
   "refunds": [{ "status": "confirmed", "amount_minor": 2400, "provider_refund_id": "re_local_...", "source": "afina" }]
   ```

8. **The Shop manager has no Refund button.** Sign in as `manager` and open the same order: the
   rows have no amount field and no button. The Shop manager role lacks
   `scommerce_payment_refund` and `afina_refund`. If you grant them in **Users > Roles**, sign in
   again: the manager session keeps the permissions it had at sign-in.

## Known limits

- **Gift card plus card.** sCommerce asks the order's payment method which actions a row
  supports, and an order paid partly by gift card stores the gift card as its method. On such an
  order (for example HOME-BLANKET paid 25.00 by gift card and 54.00 by card) neither row has a
  Refund button. Cancelling the order puts the 25.00 back on the gift card (aVoucher, as in
  scenario 14), but the card part cannot be refunded from the order screen. The order never
  becomes fully refunded, so the Dolibarr order stays validated.
- **Balance due after a refund.** sCommerce computes the balance as the order total minus what
  was paid net of refunds, whatever the order status. Every refund shows up as *Balance due* on
  the order screen, also on a cancelled order. After the 24.00 SEPA refund above, the customer's
  pay page even says "Partly paid, 24.00 € to pay" and offers to pay again, although nobody owes
  anything.

Both are limits of sCommerce 1.4.2, not of aFina or the stand.

## Why it holds

| Check | Result |
|---|---|
| Card refund, partial then the rest | two `re_local_...` at the mock, both `confirmed` at aFina, two `refunded` ledger rows |
| Double click | same answer, one refund at aFina and at the mock (same nonce) |
| SEPA refund | `pending` until `refund.updated`; no ledger row before; the amount stays reserved |
| Shop manager | no `scommerce_payment_refund`, no `afina_refund`, no Refund button |
| Cancel after a full refund | Dolibarr sales order cancelled |
