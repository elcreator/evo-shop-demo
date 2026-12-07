# evo-shop-demo

A runnable demo of the open-source Evolution CMS commerce stack: **Hearth & Co.**, a small
home-goods shop with an English storefront written in Latte, card and SEPA payments through
Stripe Checkout, gift cards and promo codes, and every paid order exported to the Dolibarr ERP.
Everything runs locally in Docker, in test mode, with no hosted service in between.

The demo is meant to be read and reused. Every scenario in [docs/scenarios](docs/scenarios) has
numbered steps, the command or click for each, and the output you should see.
[docs/reuse.md](docs/reuse.md) explains how to build another demo from this one.

## Packages and what they do here

| Package | Used for |
|---|---|
| [Evolution CMS](https://github.com/evolution-cms/evolution) 3.5 on PHP 8.4, MariaDB | the site and its manager |
| [sCommerce](https://packagist.org/packages/seiger/scommerce) (Packagist) | catalogue, towel colours as cart options, cart, checkout, delivery methods, orders, the payments ledger, order references `HOME-1001...` |
| sGallery | product photos |
| sSeo | page titles, descriptions and canonical URLs (product meta included) |
| aLatteX | every storefront template is a Latte file (`docker/storefront/views/`), EVO tags included |
| aSocialAuth | customer sign-in with a password; the Google button sends the browser to Google's authorization endpoint with a placeholder client id, where Google refuses the unknown client (no OAuth app on a local stand) |
| aFina | integration kernel: connections, mappings, payments, the event outbox and deliveries; offers the Stripe methods to sCommerce; the **aFina** manager module (Modules > aFina) |
| aFinaStripe | Stripe Checkout provider for aFina: card and SEPA Direct Debit (asynchronous), against the local Checkout mock |
| aVoucher | gift cards (`GIFT-25`, `GIFT-50`): codes mailed after payment, redeemed at checkout as a payment, partial use; promo code `HOME10` |
| aDolibarr | exports fully paid orders to Dolibarr as validated sales orders (lines, VAT, shipping, discount, gift card liability, payment type), cancels them when the shop order is cancelled and refunded, and checks mapping values with Dolibarr before they are saved |
| eMCP | MCP endpoint `/mcp/content` for AI agents, with the tools of aFina, aDolibarr, aVoucher, aIMage, aMount and aDataForSeo |
| aIMage | AI image jobs, against a **local mock** gateway (no ai.artur.work account on a local stand) |
| aDataForSeo | SEO research in DataForSEO's **demo mode** (invented answers, nothing leaves the stand) |
| aMount | copies product photos to S3 (S3Mock) |
| aEvoAST | code index of the site for agents (`php artisan ast:parse` and `ast:merge`, no embeddings on the stand; `ast:search` in the terminal) |
| [Dolibarr](https://www.dolibarr.org/) 20, MariaDB | the ERP |

Not on the stand: aPhalcon, aSync (the hosted sync service) and aFinaBuymeacoffee.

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

## Requirements

- Docker with Compose v2. On Windows, run `bin/demo.sh` from Git Bash or MSYS2; it calls
  `docker.exe`.
- About 4 GB of disk for the images, and the ports above free.
- Network access during the image build (Composer, ttyd release binary).
- Local checkouts of Evolution CMS 3.5.x and of the packages until they are on Packagist (see
  [Package sources](#package-sources)).

## Quick start

```bash
cp .env.example .env      # then set the package paths in .env (bin/demo.sh does the copy too)
bin/demo.sh up            # secrets, build, start, seed: about 10 minutes the first time
bin/demo.sh credentials   # every URL, sign-in and token of this stand
bin/demo.sh verify        # every URL, the demo orders, Dolibarr, the gift card mail, the MCP tools
```

## URLs and sign-ins

Passwords and tokens are generated per stand into `secrets/` (gitignored);
`bin/demo.sh credentials` prints them all.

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
actions (no refunds, no captures). Jana is a registered customer marked as a **trusted test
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

## How a paid order travels

```mermaid
flowchart LR
    subgraph shop["EVO shop :8621"]
        sc["sCommerce<br/>checkout, order, ledger"]
        av["aVoucher<br/>gift card, promo"]
        af["aFina<br/>payments, outbox"]
        st["aFinaStripe"]
        ad["aDolibarr"]
        wk["evo-worker<br/>afina:deliver"]
    end
    co["Checkout mock :8624<br/>(stripe-mock behind it)"]
    doli["Dolibarr 20 :8622"]
    mail["Mailpit :8625"]

    sc -- "card / SEPA" --> af
    sc -- "gift card" --> av
    af --> st
    st -- "Checkout Session" --> co
    co -- "signed checkout.session.*<br/>webhook" --> af
    av -- "capture (giftcard)" --> af
    af -- "PaymentCaptured (outbox)" --> wk
    wk -- "ledger row" --> sc
    wk -- "gift card codes" --> av
    av --> mail
    wk -- "fully paid order" --> ad
    ad -- "REST API" --> doli
```

1. The customer checks out. For card or SEPA, aFina opens a payment and aFinaStripe creates a
   Checkout Session with return URLs to the storefront; the browser goes to the Checkout mock.
2. The customer pays. The mock posts a signed `checkout.session.completed` (SEPA: then
   `checkout.session.async_payment_succeeded`) to
   `POST /afina/finance/webhooks/{connection public id}` and returns the customer to
   `/thank-you/?order=<identifier>`.
3. aFina records one capture and publishes one `PaymentCaptured` through its outbox. A gift card
   payment is recorded the same way (internal source `giftcard`).
4. The worker (`php artisan afina:deliver`) delivers the event: the sCommerce ledger row,
   aVoucher's gift card codes (mailed to Mailpit) and, once the order is fully paid, aDolibarr's
   sales order (`ref_ext` `evo:default:order:<id>`).

Failures are retried with backoff and never produce a second order. While Dolibarr is down the
export consumer pauses, for free however long the outage lasts, and resumes as soon as a probe
gets an answer from Dolibarr: see the scenarios.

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
| Orders | through the storefront, like a browser: `HOME-1001` card (Jana); `HOME-1002` candle + gift card 50, card, code mailed; `HOME-1003` blanket with `HOME10` and that gift card, the rest by card; `HOME-1004` SEPA; `HOME-1005` guest, refused (live) |
| Extras | eMCP tokens and the Inspector catalogue; aMount S3 copy of the photos; aDataForSeo demo project; aEvoAST index of the stand's code (parsed and merged into `core/storage/ast`, `AST_OUTPUT_PATH`) |

## Scenarios

| # | Scenario |
|---|---|
| 1 | [Card payment -> order paid -> Dolibarr sales order](docs/scenarios/01-card-payment-to-dolibarr.md) |
| 2 | [Duplicate webhook and replay: one payment, one Dolibarr order](docs/scenarios/02-duplicate-webhook.md) |
| 3 | [Dolibarr unreachable, then back](docs/scenarios/03-dolibarr-unreachable.md) |
| 4 | [Unmapped product: retry until the mapping is saved](docs/scenarios/04-unmapped-product.md) |
| 5 | [Shop without sCommerce](docs/scenarios/05-without-scommerce.md) |
| 6 | [Payment methods at checkout](docs/scenarios/06-payment-method-choice.md) |
| 7 | [Physical order with delivery](docs/scenarios/07-physical-order-with-delivery.md) |
| 8 | [Mixed order: goods and a gift card](docs/scenarios/08-mixed-order.md) |
| 9 | [Gift card: bought, mailed, redeemed](docs/scenarios/09-gift-card-instant-delivery.md) |
| 10 | [Promo code](docs/scenarios/10-promo-code.md) |
| 11 | [SEPA Direct Debit (asynchronous)](docs/scenarios/11-sepa-debit.md) |
| 12 | [The aFina manager module](docs/scenarios/12-afina-manager-module.md) |
| 13 | [AI agents over MCP](docs/scenarios/13-mcp-agents.md) |
| 14 | [Cancelled and refunded order: cancelled in Dolibarr](docs/scenarios/14-cancelled-refunded-order.md) |

## Mocks

| Real thing | On the stand |
|---|---|
| Stripe API and Checkout | `stripe/stripe-mock` behind a small Checkout mock (`docker/stripe-checkout`): a pay page, the session state stripe-mock lacks, and signed webhooks. aFinaStripe sends test-key calls there through `AFINA_STRIPE_API_BASE`. |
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
```

Both act on the compose project `evo-shop-demo` only.

## Package sources

The elcreator packages are not on Packagist yet, so the image copies local checkouts (build
contexts) and installs them with Composer path repositories. Their paths live in `.env`, relative
to this repository (see `.env.example` for the full list):

```
PACKAGES=local
EVO_SRC=../evolution
AFINA_SRC=../aFina
AFINASTRIPE_SRC=../aFinaStripe
ADOLIBARR_SRC=../aDolibarr
AVOUCHER_SRC=../aVoucher
...
```

Point them at the newest branch of each package (a worktree works). Composer runs only inside the
image build; the checkouts are never modified. Once the packages are published, set
`PACKAGES=packagist` in `.env` and run `bin/demo.sh up`: the image then requires them from
Packagist with the constraints in `docker/evo/composer.packagist.json`. Details in
[docs/reuse.md](docs/reuse.md#package-versions).

## Not real

Everything is test mode. The Stripe keys and webhook secret are generated fakes accepted only by
the mocks, the customers use `example.test` addresses, and the companies are invented.

## License

[GPL-3.0](LICENSE)
