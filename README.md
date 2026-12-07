# evo-shop-demo

A runnable demo of the open-source Evolution CMS commerce stack in **direct mode**: an EVO shop
takes card payments and every paid order lands in the ERP as a sales order, with no hosted
service in between.

| Part | What it does here |
|---|---|
| [Evolution CMS](https://github.com/evolution-cms/evolution) 3.5 on PHP 8.4, MariaDB | the site and its manager |
| [sCommerce](https://packagist.org/packages/seiger/scommerce) (`seiger/scommerce ^1.4.2`, Packagist) | catalogue, delivery methods, orders |
| aFina | integration kernel: connections, mappings, payments, the event outbox and deliveries |
| aFinaStripe | Stripe Checkout provider for aFina, here against `stripe/stripe-mock` |
| aDolibarr | exports paid orders to Dolibarr as validated sales orders |
| [Dolibarr](https://www.dolibarr.org/) 20, MariaDB | the ERP |

The shop sells physical goods with delivery (courier with a flat fee, or store pickup) and gift
cards, which are sCommerce products of the **Virtual** type: not shipped, no inventory.

The demo is meant to be read and reused. Every scenario in [docs/scenarios](docs/scenarios) has
numbered steps, the command or click for each, and the output you should see.
[docs/reuse.md](docs/reuse.md) explains how to build another demo from this one.

## How a paid order travels

```mermaid
flowchart LR
    subgraph shop["EVO shop :8621"]
        sc["sCommerce<br/>order"]
        af["aFina<br/>payments, outbox"]
        st["aFinaStripe"]
        ad["aDolibarr<br/>consumer"]
        wk["evo-worker<br/>afina:deliver"]
    end
    sm["stripe-mock<br/>(Stripe API)"]
    doli["Dolibarr 20 :8622"]
    seed["seed / bin/demo.sh<br/>signs Stripe webhooks"]

    sc -- "pay order" --> af
    af --> st
    st -- "Checkout Session" --> sm
    seed -- "checkout.session.completed<br/>Stripe-Signature" --> af
    af -- "PaymentCaptured<br/>(outbox)" --> wk
    wk --> ad
    ad -- "REST API: thirdparty,<br/>sales order, validate" --> doli
    ad -. "reads the order" .-> sc
```

1. The order is created in sCommerce and paid: aFina opens a payment, and aFinaStripe creates a
   Stripe Checkout Session (here on stripe-mock).
2. Stripe calls the webhook `POST /afina/finance/webhooks/{connection public id}` with a
   signed `checkout.session.completed`. stripe-mock sends no webhooks, so the seed signs and
   posts the event itself, with the stand's `whsec_` secret.
3. aFinaStripe verifies the signature; aFina records one capture fact and publishes one
   `PaymentCaptured` event through its outbox.
4. The worker (`php artisan afina:deliver`) hands the event to aDolibarr, which reads the order
   from sCommerce, finds or creates the customer, maps products, delivery, payment method and tax,
   and creates and validates the sales order in Dolibarr (`ref_ext` `evo:default:order:<id>`).

Failures are retried with backoff and never produce a second order: see the scenarios.

## Requirements

- Docker with Compose v2 (`docker compose`). On Windows, run `bin/demo.sh` from Git Bash or
  MSYS2; it calls `docker.exe`.
- About 3 GB of disk for the images and free ports 8621, 8622 and 8623 on 127.0.0.1.
- Network access during the image build (Composer installs sCommerce from Packagist).
- Local working copies of Evolution CMS 3.5.x, aFina, aFinaStripe and aDolibarr until those
  packages are on Packagist (see [Package sources](#package-sources)).

## Quick start

```bash
cp .env.example .env      # then set the package paths in .env (bin/demo.sh does the copy too)
bin/demo.sh up            # secrets, build, start, seed: about 5-10 minutes the first time
bin/demo.sh credentials   # the stand-local sign-ins
bin/demo.sh verify        # the demo orders and their Dolibarr sales orders, with URLs
```

`up` ends with the three seeded orders, each with its Dolibarr sales order.

```bash
bin/demo.sh up-nosc       # optional: the same shop without sCommerce on :8623 (scenario 5)
```

## URLs and sign-ins

All ports are bound to 127.0.0.1. Passwords are generated per stand into `secrets/`
(gitignored); `bin/demo.sh credentials` prints them.

| | URL | Sign in |
|---|---|---|
| EVO manager | <http://localhost:8621/manager/> | `admin` / `secrets/evo_admin_password` |
| sCommerce orders | manager menu **Commerce > Orders**, then **Test orders** (demo orders are test orders) | |
| sCommerce products, deliveries | **Commerce > Products**, **Commerce > Deliveries** | |
| Dolibarr | <http://localhost:8622/> | `admin` / `secrets/dolibarr_admin_password` |
| Dolibarr sales orders | <http://localhost:8622/commande/list.php> | |
| EVO without sCommerce | <http://localhost:8623/manager/> | `admin` / `secrets/evo_admin_password` |

<http://localhost:8621/> is EVO's default start page: the demo has no storefront theme. Orders
are placed with `bin/demo.sh order`, which creates the sCommerce order and pays it through
aFina's PHP API, the same calls a checkout makes. Manager pages carry a per-session token, so
the docs give click paths instead of deep links.

## What the seed creates

`bin/demo.sh seed` is idempotent; `up` runs it.

| | |
|---|---|
| Catalogue | `DEMO-MUG` Ceramic mug 12.00, `DEMO-TEE` Organic cotton T-shirt 24.90, `DEMO-CAP` Baseball cap 18.50, `DEMO-SOCKS` Merino wool socks 9.90, `DEMO-POSTER` Art poster A2 15.00 (physical, with weights); `GIFT-25` 25.00 and `GIFT-50` 50.00 (Virtual). Prices in EUR, VAT included. |
| Delivery | `courier` 3.90 EUR flat, `pickup` free (store pickup) |
| Customers | registered `jana.test@example.test`; guest `peter.guest@example.test` |
| Dolibarr | a warehouse with stock, the same products by ref (`DEMO-SOCKS` is `SOCKS-MERINO` there, `DEMO-POSTER` is `POSTER-A2`), services `GIFT-25`, `GIFT-50`, `SHIPPING`, `ADJUSTMENT` |
| aFina | a Stripe test connection (fake `sk_test_` key, `whsec_` secret) and a Dolibarr test connection (the Dolibarr admin's API key) |
| Mappings | `payment_method` card -> CB; `shipping_method` courier -> TRANS, pickup -> CATCH; `tax_rate` SK and `*` -> 20 %; `warehouse` default; `product_sku` DEMO-SOCKS -> SOCKS-MERINO. The other SKUs equal their Dolibarr refs and link by themselves; `DEMO-POSTER` is left unmapped for scenario 4. |
| Orders | `DEMO-1001` physical, courier (Jana); `DEMO-1002` mixed: cap + gift card, courier (Jana); `DEMO-1003` gift card only, no delivery (guest) |

Each order is paid with card 4242 through a stripe-mock Checkout Session and a signed
`checkout.session.completed`, and exported to Dolibarr.

## Scenarios

| # | Scenario | |
|---|---|---|
| 1 | [Card payment -> order paid -> Dolibarr sales order](docs/scenarios/01-card-payment-to-dolibarr.md) | |
| 2 | [Duplicate webhook and replay: one payment, one Dolibarr order](docs/scenarios/02-duplicate-webhook.md) | |
| 3 | [Dolibarr unreachable, then back](docs/scenarios/03-dolibarr-unreachable.md) | |
| 4 | [Unmapped product: retry until the mapping is saved](docs/scenarios/04-unmapped-product.md) | |
| 5 | [Shop without sCommerce](docs/scenarios/05-without-scommerce.md) | |
| 6 | [Payment methods chosen in sCommerce](docs/scenarios/06-payment-method-choice.md) | coming with aFina K18 |
| 7 | [Physical order with delivery](docs/scenarios/07-physical-order-with-delivery.md) | |
| 8 | [Mixed order: physical goods and a gift card](docs/scenarios/08-mixed-order.md) | |
| 9 | [Gift card delivered instantly after payment](docs/scenarios/09-gift-card-instant-delivery.md) | not implemented yet |

## Stripe webhook events

Against real Stripe, point a webhook endpoint at
`https://<your site>/afina/finance/webhooks/{connection public id}` and subscribe it to the events
aFinaStripe handles:

- `checkout.session.completed`
- `checkout.session.async_payment_succeeded`
- `checkout.session.async_payment_failed`
- `checkout.session.expired`
- `payment_intent.succeeded`

The signature is `Stripe-Signature: t=<unix time>,v1=<HMAC-SHA256 of "t.body" with the whsec_ secret>`.
The demo seed builds exactly that header.

## Stop and reset

```bash
bin/demo.sh down          # stop; volumes and secrets stay, `up` resumes
bin/demo.sh destroy       # stop and delete volumes, secrets and seed state; `up` starts fresh
```

Both act on the compose project `evo-shop-demo` only.

## Package sources

aFina, aFinaStripe and aDolibarr are not on Packagist yet, so the image copies local working
copies (build contexts) and installs them with Composer path repositories. Their paths live in
`.env`, relative to this repository:

```
PACKAGES=local
EVO_SRC=../evolution
AFINA_SRC=../aFina
AFINASTRIPE_SRC=../aFinaStripe
ADOLIBARR_SRC=../aDolibarr
```

Composer runs only inside the image build; the working copies are never modified. Once the
packages are published, set `PACKAGES=packagist` in `.env` and run `bin/demo.sh up`: the image
then requires them from Packagist with the constraints in `docker/evo/composer.packagist.json`.
Details in [docs/reuse.md](docs/reuse.md#package-versions).

## Not real

Everything is test mode. The Stripe key and webhook secret are generated fakes accepted only by
stripe-mock, the customers use `example.test` addresses, and the companies are invented.

## License

[GPL-3.0](LICENSE)
