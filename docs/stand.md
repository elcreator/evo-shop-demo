# The stand

What runs on the stand, where to sign in, what the seed creates and what is mocked.

## Services and ports

All ports are bound to 127.0.0.1. `bin/demo.sh up` refuses to start when one of them is taken.

| Port | Service |
|---|---|
| 8621 | the shop: storefront, EVO manager, terminal at `/term/`, eMCP at `/mcp/content` |
| 8622 | Dolibarr |
| 8623 | the same EVO without sCommerce (optional, `bin/demo.sh up-nosc`) |
| 8624 | Stripe Checkout mock (pay page and API proxy to `stripe/stripe-mock`) |
| 8625 | Mailpit: every mail the shop sends |
| 8626, 8627 | MCP Inspector (official web UI) and its proxy |
| 8628 | S3Mock, bucket `evo-shop` |

## URLs and sign-ins

Passwords and tokens are generated per stand into `secrets/` (gitignored; a second stand gets
`secrets/projects/<project>/`); `bin/demo.sh credentials` prints them all.

| | URL | Sign in |
|---|---|---|
| Storefront | <http://localhost:8621/> | customer `jana.test@example.test` / `secrets/jana_password`, or as a guest |
| EVO manager | <http://localhost:8621/manager/> | `admin` / `secrets/evo_admin_password` |
| EVO manager, shop manager | same | `manager` / `secrets/manager_password` (role **Shop manager**) |
| Terminal (ttyd, in `core/`) | <http://localhost:8621/term/> | `term` / `secrets/term_password` |
| Dolibarr | <http://localhost:8622/> | `admin` / `secrets/dolibarr_admin_password` |
| Stripe Checkout mock | <http://localhost:8624/> | none |
| Mailpit | <http://localhost:8625/> | none |
| MCP Inspector | `http://localhost:8626/?MCP_INSPECTOR_API_TOKEN=<secrets/inspector_token>` | servers `evo-shop-manager`, `evo-shop-admin` are preconfigured |
| S3Mock | <http://localhost:8628/evo-shop> | any key and secret |

**Users.** `admin` is the EVO administrator. `manager` has the role *Shop manager*: the
manager, sCommerce, and aFina's `afina_view` and `afina_manage` permissions, but no money
actions (no refunds, no captures). Refunds are the admin's, on the order screen. Jana is a registered customer marked as a **trusted test
customer**: her orders are test orders, paid on the Stripe mock. A guest checkout is a live
order, and it is refused before anything leaves the stand: aFinaStripe requires `https` return URLs
for live payments (the stand runs on `http://localhost`), and the live key is a fake anyway.

**eMCP tokens.** The seed issues two personal access tokens: `admin` (scopes `mcp:read mcp:call
mcp:write`) and `manager` (`mcp:read mcp:call`). The Inspector's catalogue holds both.

## The storefront

| Page | URL |
|---|---|
| Home: categories and products | <http://localhost:8621/> |
| Category | <http://localhost:8621/kitchen/>, `/bedroom/`, `/gifts/` |
| Product (towel with three colours) | <http://localhost:8621/bedroom/home-towel/> |
| Cart | <http://localhost:8621/cart/> |
| Checkout: address, delivery, payment method, gift card and promo code | <http://localhost:8621/checkout/> |
| Thank you (with the gift card codes of the order) | `/thank-you/?order=<identifier>` |
| Pay what an order still owes | `/pay/?order=<identifier>` |
| Account: orders and gift cards | <http://localhost:8621/account/> |
| Sign in | <http://localhost:8621/login/> |

The checkout lists the payment methods sCommerce reports as available: **Card** and **SEPA
Direct Debit** (aFina, from the live Stripe connection; a test order is paid on the test
connection) and **Gift card** (aVoucher). Pay with card `4242 4242 4242 4242` or IBAN
`DE89 3704 0044 0532 0130 00` on the Checkout mock; Stripe Checkout then sends the customer back to
the thank-you page, and the mock posts the signed webhook Stripe would send.

## What the seed creates

`bin/demo.sh seed` is idempotent; `up` runs it.

| | |
|---|---|
| Catalogue | `HOME-MUG` Stoneware mug 12.90, `HOME-CANDLE` Soy candle 18.50, `HOME-TOWEL` Waffle towel 24.00 (sage, sand, chalk white: Dolibarr `HOME-TOWEL-SAGE/SAND/WHITE`), `HOME-CUSHION` Linen cushion cover 29.90, `HOME-BLANKET` Merino blanket 79.00, `HOME-VASE` Stoneware vase 34.00 (deliberately unmapped: Dolibarr `VASE-STONE`), `GIFT-25`, `GIFT-50` (Virtual). EUR, VAT 20 % included. |
| Categories | Kitchen, Bedroom & bath, Gifts |
| Photos | simple placeholder images drawn by the seed with PHP GD (no third-party photos; no licence needed) |
| Delivery | `courier` 3.90 EUR, `pickup` free |
| Payment methods | Card, SEPA Direct Debit (aFina, live Stripe connection), Gift card (aVoucher) |
| Promo | `HOME10`: 10 % off goods |
| Users | `admin`, `manager` (Shop manager), customer Jana (trusted test customer), guest Peter |
| Dolibarr | a warehouse with stock, the products by ref, services `SHIPPING`, `ADJUSTMENT`, `GIFT-ADVANCE` (gift card liability, 0 % VAT), payment type `GIFT` (Gift card) |
| aFina | Stripe test and live connections (fake keys), Dolibarr test connection; mappings `payment_method` card -> CB, sepa_debit -> PRE, giftcard -> GIFT; `shipping_method` courier -> TRANS, pickup -> CATCH; `tax_rate` SK and `*` -> 20 %; `warehouse` default; `voucher_product` * -> GIFT-ADVANCE |
| Orders | through the storefront, like a browser: `HOME-1001` card (Jana); `HOME-1002` candle + gift card 50, card, code mailed; `HOME-1003` blanket with `HOME10` and that gift card, the rest by card; `HOME-1004` SEPA; `HOME-1005` guest, refused (live); then a card order refunded in two steps and cancelled, and a SEPA order with a 24.00 refund the bank confirmed |
| Extras | eMCP tokens and the Inspector catalogue; aMount S3 copy of the photos; aDataForSeo demo project; aEvoAST index of the stand's code (parsed and merged into `core/storage/ast`, `AST_OUTPUT_PATH`) |

## Mocks

| Real thing | On the stand |
|---|---|
| Stripe API and Checkout | `stripe/stripe-mock` behind a small Checkout mock (`docker/stripe-checkout`): a pay page, the session state stripe-mock lacks, and signed webhooks. Until the shop answers a webhook with 200 the customer stays on the pay page, which offers **Resend webhook** (the same event, as Stripe's retries). Its Refunds API keeps each refund, answers a repeated `Idempotency-Key` with the first refund and posts signed refund webhooks; a SEPA refund stays pending until **Bank confirms the refund**. aFinaStripe sends test-key calls there through `AFINA_STRIPE_API_BASE`. |
| Mail | Mailpit |
| S3 | S3Mock |
| ai.artur.work (aIMage) | **local mock** gateway (`docker/aimage-mock`), key `mock-demo-key` |
| DataForSEO (aDataForSeo) | the package's own demo mode: **local mock** answers |
| Google sign-in | placeholder OAuth keys: the button reaches Google's authorization endpoint, which refuses the unknown client |

## Stand workarounds

These work around gaps outside the stand; each is marked in the code:

- **The Gift card payment type in Dolibarr.** Dolibarr's REST API cannot add entries to the payment
  types dictionary, so the seed inserts `GIFT` (Gift card) through Dolibarr's database. On a real
  Dolibarr, add it under Setup > Dictionaries > Payment methods.
- **sSeo's lowercase redirect.** sSeo answers every path with a capital letter with a 301 to the
  lowercased path, which breaks aVoucher's signed gift card links. `docker/evo/scommerce-settings.php`
  adds `avoucher` and `asocialauth` to sSeo's `redirect_skip_prefixes`.
- **Links from the worker.** Gift card mails are sent by the queue worker, which has no request
  to take the host and port from; `EVO_SITE_HOSTNAMES` in `compose.yaml` pins them to the published
  address.
- **Removing one towel colour from the cart.** sCommerce's `remove-from-cart` takes a product id
  only and drops every colour of it. The cart's Remove button calls the stand's
  `POST /shop/cart/remove-line` (`CartLines` in `docker/evo/demo-package`), which removes the
  product and adds its other colours back with their quantities; the seed checks it on every run.
- **The courier's zip and country.** The storefront sends the customer's street and city in
  sCommerce's own courier fields (`delivery.courier.street`, `city`), which aFina lifts into the
  order snapshot for aDolibarr's public note. sCommerce's courier has no zip or country field, so
  those two go as flat `delivery.zip` and `delivery.country`, and `StandServiceProvider` adds the
  validation rules sCommerce needs to keep them. The checkout reads the delivery prices from the delivery methods, as
  `sCheckout::getDeliveries()` returns none.

## Stop and reset

```bash
bin/demo.sh down          # stop; volumes and secrets stay, `up` resumes
bin/demo.sh destroy       # stop and delete volumes, secrets and seed state; `up` starts fresh
bin/demo.sh reset         # destroy, then up
```

All of them act on the stand's compose project only (`COMPOSE_PROJECT_NAME`, default
`evo-shop-demo`), including its secrets: `secrets/` for `evo-shop-demo`,
`secrets/projects/<project>/` for any other, so resetting one stand never changes the passwords of
another. A second stand on the same machine needs its own project name and ports, set in the
environment or in its `.env`:

```bash
COMPOSE_PROJECT_NAME=evo-shop-demo-2 DEMO_SHOP_PORT=8721 DEMO_DOLIBARR_PORT=8722 DEMO_SHOP_NOSC_PORT=8723 \
DEMO_STRIPE_CHECKOUT_PORT=8724 DEMO_MAILPIT_PORT=8725 DEMO_INSPECTOR_PORT=8726 \
DEMO_INSPECTOR_SANDBOX_PORT=8727 DEMO_S3_PORT=8728 bin/demo.sh up
```
