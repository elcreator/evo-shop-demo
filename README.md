# evo-shop-demo

```bash
git clone https://github.com/elcreator/evo-shop-demo.git
cd evo-shop-demo
bin/demo.sh up
```

[![stand](https://github.com/elcreator/evo-shop-demo/actions/workflows/stand.yml/badge.svg)](https://github.com/elcreator/evo-shop-demo/actions/workflows/stand.yml)

`bin/demo.sh up` checks Docker, the ports and the disk, writes `.env` and per-stand secrets,
builds the images from the package commits pinned in
[docker/evo/sources.lock](docker/evo/sources.lock), starts everything, seeds the shop, runs
`verify` and prints every URL and sign-in. The first run builds the images and takes a while;
run it again at any time, it only does what is missing. `bin/demo.sh reset` starts over from scratch.

## What to open

| | |
|---|---|
| Storefront | <http://localhost:8621/>: sign in as `jana.test@example.test` (password printed by `up`) and buy with card `4242 4242 4242 4242` |
| EVO manager | <http://localhost:8621/manager/>: `admin`, or `manager` (role Shop manager) |
| Dolibarr ERP | <http://localhost:8622/>: every paid order arrives as a sales order |
| Mailpit | <http://localhost:8625/>: gift card codes and order mails |
| Stripe Checkout mock | <http://localhost:8624/>: the pay page the shop sends customers to |
| MCP Inspector | <http://localhost:8626/> (link with token printed by `up`): the shop's MCP tools as an AI agent sees them |
| Terminal | <http://localhost:8621/term/> |

`bin/demo.sh credentials` prints the sign-ins again; [URLs and sign-ins](docs/stand.md#urls-and-sign-ins) has
the details and [Scenarios](#scenarios) the walkthroughs. [Videos](docs/videos.md): every flow in short clips.

## Requirements

- Docker with Compose v2, and at least 6 GB of free disk for the first build (`up` checks it). On Windows, run
  `bin/demo.sh` from Git Bash (or MSYS2); it calls `docker.exe`.
- The ports 8621-8628 free on 127.0.0.1 (other ports: set `DEMO_*_PORT` in `.env`).
- Network access during the build (GitHub, Packagist, Docker Hub).

## The stack in short

Each package below is described in [docs/stack.md](docs/stack.md): what its main branch does today
and where the stand shows it.

- **Shop:** Evolution CMS 3.5, sCommerce (catalogue, cart, checkout, orders, payments ledger),
  sGallery, sSeo, aLatteX (Latte templates), aSocialAuth (customer sign-in).
- **Money and ERP:** aFina (connections, mappings, payments, event outbox, deliveries),
  aFinaStripe (Stripe Checkout: card, SEPA), aVoucher (gift cards, promo codes), aDolibarr
  (paid orders to Dolibarr).
- **AI and tools:** eMCP (MCP endpoint), aIMage (AI image jobs), aDataForSeo (SEO research),
  aMount (S3 and other storage), aEvoAST (code index for agents).

## About

A runnable demo of the open-source Evolution CMS commerce stack: **Hearth & Co.**, a small
home-goods shop with an English storefront written in Latte, card and SEPA payments through
Stripe Checkout, gift cards and promo codes, and every paid order exported to the Dolibarr ERP.
Everything runs locally in Docker, in test mode, with no hosted service in between.

The demo is meant to be read and reused. Every scenario in [docs/scenarios](docs/scenarios) has
numbered steps, the command or click for each, and the output you should see.
[docs/reuse.md](docs/reuse.md) explains how to build another demo from this one.

## Commands

```bash
bin/demo.sh up            # the whole stand; idempotent
bin/demo.sh credentials   # every URL, sign-in and token of this stand
bin/demo.sh verify        # every URL, the demo orders, Dolibarr, the gift card mail, the MCP tools
bin/demo.sh e2e           # a fresh order end to end: checkout, card on the mock, webhook, ledger,
                          # Dolibarr export, gift card mail, MCP tools
bin/demo.sh reset         # delete the stand's data and secrets, then up again
bin/demo.sh help          # everything else (scenario commands, down, destroy, compose ...)
```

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
| 15 | [Card and SEPA refunds from the order screen](docs/scenarios/15-card-and-sepa-refunds.md) |

## Documentation

- [The stand](docs/stand.md): services and ports, URLs and sign-ins, the storefront, what the seed creates, mocks, stand workarounds, stop and reset
- [The stack](docs/stack.md): every package, what it does here and how a paid order travels
- [Scenarios](docs/scenarios): step-by-step walkthroughs
- [Reusing this demo](docs/reuse.md): layout, conventions, package versions
- [Development](docs/development.md): continuous integration, ready-made images, package sources
- [Videos](docs/videos.md)

## Videos

[![Card payment](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/03-card-payment.webp)](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-shop-demo/03-card-payment.mp4)

More: [every flow in short clips](docs/videos.md)

## Not real

Everything is test mode. The Stripe keys and webhook secret are generated fakes accepted only by
the mocks, the customers use `example.test` addresses, and the companies are invented.

## License

[GPL-3.0](LICENSE)
