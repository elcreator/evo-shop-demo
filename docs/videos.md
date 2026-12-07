# Videos

Short clips of this stand, recorded from its own Docker stack: the storefront, the seller's screens,
the aFina module, AI agents through eMCP, Dolibarr and the console. Payments run on the local Stripe
Checkout mock, so no real money moves. Click a clip for the MP4. The files live in
[elcreator/videoassets](https://github.com/elcreator/videoassets/tree/main/evo-shop-demo);
[COVERAGE.md](https://github.com/elcreator/videoassets/blob/main/evo-shop-demo/COVERAGE.md) maps every planned scenario to a clip.

## The buyer

### 1. Catalogue and cart
A product page with its colour options (sCommerce cart options) and the cart with prices including 20 % VAT.

[![Catalogue and cart](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/01-storefront-to-cart.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/01-storefront-to-cart.mp4)

### 2. Payment methods at checkout
Details filled in from the account; card and SEPA Direct Debit come from aFina, the gift card from aVoucher, in the order the admin set.

[![Payment methods at checkout](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/02-checkout-payment-methods.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/02-checkout-payment-methods.mp4)

### 3. Card payment
Stripe Checkout (the local mock) takes the payment, the signed webhook reaches aFina, the worker books it and the thank-you page turns paid.

[![Card payment](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/03-card-payment.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/03-card-payment.mp4)

### 4. SEPA Direct Debit
The second method: the mandate is accepted and the debit is processing until the bank confirms it; then the order is paid.

[![SEPA Direct Debit](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/04-sepa-debit.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/04-sepa-debit.mp4)

### 5. Buying a gift card
Nothing to ship. Once paid, aVoucher issues the code at once: on the thank-you page and by email.

[![Buying a gift card](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/05-buy-gift-card.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/05-buy-gift-card.mp4)

### 6. A gift card at checkout
The card pays up to its balance; the order waits for the rest on its *Pay your order* page.

[![Gift card at checkout](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/06-gift-card-at-checkout.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/06-gift-card-at-checkout.mp4)

### 7. Paying the rest
The part the gift card did not cover is paid by card: two payments, one paid order.

[![Paying the rest](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/07-pay-the-rest.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/07-pay-the-rest.mp4)

### 8. Promo code
`HOME10` takes 10 % off the goods before tax; a gift card in the cart is not discounted.

[![Promo code](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/08-promo-code.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/08-promo-code.mp4)

### 9. Signing in at checkout
A returning customer signs in with aSocialAuth and comes back to the checkout with her details filled in.

[![Sign in at checkout](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/09-sign-in-at-checkout.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/09-sign-in-at-checkout.mp4)

## The seller: sCommerce

### 10. Test orders apart
Commerce > Orders lists live orders; the trusted test customer's orders, paid on the Stripe mock, sit under *Test orders*.

[![Test orders](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/10-test-orders.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/10-test-orders.mp4)

### 11. The order's payments ledger
HOME-1001 paid by card: one captured row, recorded by aFina from the signed webhook.

[![Payments ledger](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/11-order-payments-ledger.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/11-order-payments-ledger.mp4)

### 12. Two payments, one order
HOME-1003: a gift card and a card, two ledger rows, balance due 0.00.

[![Two payments](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/12-order-two-payments.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/12-order-two-payments.mp4)

### 13. Switching a payment method off
SEPA is unpublished in sCommerce without losing its settings; the checkout no longer offers it.

[![Disable a payment method](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/13-disable-payment-method.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/13-disable-payment-method.mp4)

### 14. Renaming a payment method
Title and brand text are edited in sCommerce; the storefront shows them.

[![Rename a payment method](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/14-rename-payment-method.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/14-rename-payment-method.mp4)

## The seller: the aFina module

### 15. Overview
Workers running, queue empty, nothing failed; aFina Finance and sCommerce detected.

[![aFina overview](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/15-afina-overview.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/15-afina-overview.mp4)

### 16. Connections without secrets
Stripe test and live and Dolibarr: credentials present, never shown; the Stripe methods offered to the sCommerce checkout.

[![aFina connections](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/16-afina-connections.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/16-afina-connections.mp4)

### 17. A failed delivery with a remedy
Filtered by `UNMAPPED_PRODUCT`: two orders cannot reach Dolibarr because HOME-VASE has no Dolibarr product mapped.

[![Failed deliveries](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/17-afina-failed-deliveries.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/17-afina-failed-deliveries.mp4)

### 18. Retry with a reason
A dead delivery is queued again, recorded with the reason.

[![Retry a delivery](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/18-afina-retry-delivery.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/18-afina-retry-delivery.mp4)

### 19. Close without delivery
The irreversible way out asks for a reason and a confirmation. Not submitted here: the order is fixed next.

[![Close without delivery](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/19-afina-close-without-delivery.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/19-afina-close-without-delivery.mp4)

### 20. A mapping fixes the export
The missing product is listed under *Missing mappings*. The ref `VASE-STONE` is refused, with its id 8 suggested; saving Dolibarr product 8 lets the waiting orders through.

[![Mapping fix](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/20-afina-mapping-fix.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/20-afina-mapping-fix.mp4)

### 21. Payments of an order
Order 3: a gift card and a card payment with their provider facts and the Dolibarr order; no customer data.

[![Payments by order](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/21-afina-payments-by-order.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/21-afina-payments-by-order.mp4)

### 22. Consumers
One per connected service. The live lane pauses itself when a service is down; the history lane is paused here by hand, with a reason.

[![Consumers](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/22-afina-consumers.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/22-afina-consumers.mp4)

### 23. The shop manager
Signed in as `manager`: the same module, payments to read, mappings and retries to repair.

[![Shop manager](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/23-shop-manager-repairs.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/23-shop-manager-repairs.mp4)

### 24. Role permissions
Users > Roles > Shop manager: view and manage aFina; refunds and captures are separate permissions, off.

[![Role permissions](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/24-role-permissions.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/24-role-permissions.mp4)

### 25. A site without sCommerce
The same stack on port 8623 without sCommerce: a payment arrived, aDolibarr has no order source, and the remedy says to install sCommerce and redeliver.

[![Without sCommerce](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/25-no-scommerce.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/25-no-scommerce.mp4)

## AI agents through eMCP (MCP Inspector)

### 26. The stack's tools
The shop manager's token: 78 tools of aFina, aDolibarr, aVoucher and the stack, the same actions as the module.

[![MCP tools](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/26-mcp-tools-list.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/26-mcp-tools-list.mp4)

### 27. Shop health
`afina.health`: workers running, queue empty, nothing dead.

[![MCP health](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/27-mcp-health.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/27-mcp-health.mp4)

### 28. Is the order in Dolibarr?
`adolibarr.order`: exported as SO2612-0003, validated and verified against Dolibarr.

[![Order in the ERP](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/28-mcp-order-in-erp.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/28-mcp-order-in-erp.mp4)

### 29. Payments of an order
`afina.payments`: two captured payments, no customer data.

[![MCP payments](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/29-mcp-payments-by-order.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/29-mcp-payments-by-order.mp4)

### 30. Payment methods
`afina.scommerce.payment_methods`: card and SEPA, both available.

[![MCP payment methods](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/30-mcp-payment-methods.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/30-mcp-payment-methods.mp4)

### 31. A gift card by its last 4 characters
`avoucher.giftcards`: masked code, balance and journal, never the code.

[![Gift card lookup](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/31-mcp-gift-card-lookup.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/31-mcp-gift-card-lookup.mp4)

### 32. The manager's token cannot write
A write tool with the shop manager's token: HTTP 403 `scope_denied`, nothing changed.

[![Write denied](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/32-mcp-manager-write-denied.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/32-mcp-manager-write-denied.mp4)

### 33. Pausing the history lane
The admin agent pauses Dolibarr's history lane with a reason; live orders still flow.

[![History pause](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/33-mcp-history-pause.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/33-mcp-history-pause.mp4)

### 34. Promo statistics
`avoucher.promo.stats`: used, reserved and discount given, test orders counted apart.

[![Promo stats](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/34-mcp-promo-stats.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/34-mcp-promo-stats.mp4)

### 35. No secrets for agents
Even the admin agent sees `has_credentials: true`, never the keys.

[![No secrets](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/35-mcp-no-secrets.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/35-mcp-no-secrets.mp4)

### 36. Destructive tools need their own scope
The admin token calls a destructive tool: refused, it lacks `mcp:destructive`.

[![Destructive gate](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/36-mcp-destructive-gate.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/36-mcp-destructive-gate.mp4)

## Dolibarr

### 37. One sales order per paid order
Lines by SKU with their VAT, delivery included, validated, with the shop order number as the customer reference.

[![Dolibarr sales order](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/37-dolibarr-sales-order.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/37-dolibarr-sales-order.mp4)

### 38. A gift card is an advance
A candle and a 50 EUR gift card: the card is sold at 0 % VAT; VAT is due when it is spent on goods.

[![Gift card liability](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/38-dolibarr-gift-card-liability.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/38-dolibarr-gift-card-liability.mp4)

### 39. Promo before VAT, gift card as payment
HOME10 lowers the price before VAT; the gift card is the payment method, not a discount.

[![Promo and gift card](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/39-dolibarr-promo-and-gift-card.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/39-dolibarr-promo-and-gift-card.mp4)

### 40. The agent finds the unmapped product
A new vase order is not in Dolibarr; `adolibarr.unmapped` names HOME-VASE and the remedy.

[![Agent diagnoses](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/40-mcp-diagnose-unmapped.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/40-mcp-diagnose-unmapped.mp4)

### 41. The admin agent saves the mapping
`adolibarr.mapping.save` with the ref `VASE-STONE` is refused with `suggested_value: 8`; saved again with product 8 and a reason, and the order retries by itself.

[![Agent saves mapping](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/41-mcp-agent-saves-mapping.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/41-mcp-agent-saves-mapping.mp4)

### 42. Dolibarr down: the export pauses
Dolibarr was stopped and a customer paid (off camera). The export consumer pauses instead of spending attempts, and probes every minute.

[![Outage paused](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/42-dolibarr-outage-paused.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/42-dolibarr-outage-paused.mp4)

### 43. The agent sees the pause
`adolibarr.order` for the order paid during the same outage: state paused, Dolibarr down, next probe due.

[![Order paused](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/43-mcp-order-paused.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/43-mcp-order-paused.mp4)

### 44. Dolibarr back: exported once
Dolibarr was started again (off camera); the next probe lifted the pause and the order arrived as exactly one sales order.

[![Back and exported once](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/44-dolibarr-back-exported-once.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/44-dolibarr-back-exported-once.mp4)

## The console

### 45. Gift cards of an order, and a resend
`avoucher:giftcards` shows only the last 4 characters; `--resend` mails the same code again, nothing new issued.

[![Gift cards CLI](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/45-gift-cards-cli.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/45-gift-cards-cli.mp4)

### 46. Two mails, one code
Mailpit: the first mail and the resent one carry the same card.

[![Gift card mail](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/46-gift-card-mail.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/46-gift-card-mail.mp4)

### 47. A promo campaign
`avoucher:promo:create` WINTER15 (15 %, once per customer), then 100 single-use codes written to a file, never to the screen.

[![Promo campaign](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/47-promo-campaign.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/47-promo-campaign.mp4)

### 48. Promo statistics and disabling
Usage per promotion, then WINTER15 is disabled with a reason, its codes with it.

[![Promo stats and disable](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/48-promo-stats-disable.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/48-promo-stats-disable.mp4)

### 49. The shop's code for agents
aEvoAST: `ast:search` over the stand's code in keyword mode (no embeddings on the stand).

[![aEvoAST search](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/49-ast-search.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/49-ast-search.mp4)

## The rest of the a* stack

### 50. aIMage on a local mock
An image job for the homepage slider; the planner (local mock gateway, no paid model) asks before it spends anything.

[![aIMage local mock](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/50-aimage-local-mock.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/50-aimage-local-mock.mp4)

### 51. aDataForSeo in demo mode
What to fix on the shop, in order of effect, each finding with how to fix it (local mock answers).

[![aDataForSeo demo mode](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/51-seo-demo-mode.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/51-seo-demo-mode.mp4)

### 52. Product photos on S3
aMount copied the 17 product photos to S3Mock; the mount tests as working.

[![aMount](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/52-amount-photos-on-s3.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/52-amount-photos-on-s3.mp4)

### 53. The payment list is a Latte partial
aLatteX: the storefront is Latte templates; the payment list reads the fields aFina adds and skips unavailable methods.

[![aLatteX partial](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/53-alattex-payment-partial.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/53-alattex-payment-partial.mp4)

## Gift card only, and a cancelled order

### 54. An order paid only with a gift card
A mug paid in full with a gift card: in Dolibarr the line keeps its 20 % VAT and the payment method is *Gift card*.

[![Gift card only order](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/54-dolibarr-gift-card-only-order.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/54-dolibarr-gift-card-only-order.mp4)

### 55. Cancelling credits the gift card back
The admin cancels an order paid with a gift card; aVoucher books a refund row in the order's ledger and the money is back on the card.

[![Cancel credits the gift card](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/55-cancel-credits-gift-card.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/55-cancel-credits-gift-card.mp4)

### 56. The Dolibarr order is cancelled too
The same order, cancelled and fully refunded in the shop: aDolibarr cancels the sales order it exported. It touches only its own validated order that is not shipped or invoiced.

[![Dolibarr order cancelled](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/56-dolibarr-order-cancelled.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/56-dolibarr-order-cancelled.mp4)

## Screenshots

| | |
|---|---|
| ![Product page](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/screenshots/01-storefront-product.png) | ![Checkout payment methods](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/screenshots/02-checkout-payment-methods.png) |
| ![Thank-you page with the gift card](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/screenshots/03-thank-you-gift-card.png) | ![Order payments ledger](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/screenshots/04-order-payments-ledger.png) |
| ![aFina deliveries with the remedy](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/screenshots/05-afina-deliveries-remedy.png) | ![aFina mappings](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/screenshots/06-afina-mappings.png) |
| ![Dolibarr order with VAT](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/screenshots/07-dolibarr-order-vat.png) | ![MCP tools in the Inspector](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/screenshots/08-mcp-tools-list.png) |
| ![Gift card mails in Mailpit](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/screenshots/09-gift-card-mail.png) | |
