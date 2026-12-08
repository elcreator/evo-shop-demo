# The stack

This is a feature map of the packages the evo-shop-demo stand runs. Each section covers what the package's `main` branch does today, then says where the stand shows it. Scenario links point to the step-by-step walks in [scenarios](scenarios/).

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

## aFina

The integration kernel and payment layer that the other shop packages plug into.

**Integration**
- Transactional event outbox: events such as `OrderCreated` and `PaymentCaptured` are written in the same transaction as the change, with one delivery per consumer.
- `afina:deliver` worker: retries with backoff and keeps each order's events in order. While a service is down, its consumer pauses and is probed without using up attempts.
- Connections with encrypted credentials (AES-256-GCM) and mappings from site values to service values. Remote operations run at most once per idempotency key.
- sCommerce adapter: reads orders as snapshots (lines, SKUs, taxes, totals, delivery address) and publishes their changes.
- Manager module **Modules > aFina** (Overview, Connections, Deliveries, Mappings, Payments, Consumers): retry or close deliveries, save mappings, resume consumers. There are no refund or capture buttons; refunds start on the sCommerce order screen.
- `afina.*` MCP tools over the same operations. Every change needs a permission and a reason.

**Finance**
- Payment provider registry. A payment opens once per order and intent, so a retry never opens a second one.
- Provider webhooks are verified, stored as encrypted receipts and deduplicated: one capture and one `PaymentCaptured`, however often an event arrives.
- Failed and expired payments publish `PaymentFailed`, and declined attempts per order are limited.
- Internal payment sources, such as gift cards, record captures without a gateway.
- sCommerce payment methods backed by aFina connections. Test orders use the test connection, and each capture becomes a row in the sCommerce payments ledger.
- Refunds from the **Refund** button of the sCommerce order screen, with the separate permission `afina_refund`. The amount is reserved until the provider answers, so a form sent twice, or a second refund while one is unclear, never returns the same money twice. A confirmed refund publishes `PaymentRefunded` and becomes a refund row in the ledger; an unclear one is looked up at the provider again (`afina:finance:recover`).

On the stand: Integration in [02](scenarios/02-duplicate-webhook.md), [03](scenarios/03-dolibarr-unreachable.md), [04](scenarios/04-unmapped-product.md), [12](scenarios/12-afina-manager-module.md) and [13](scenarios/13-mcp-agents.md). Finance in [01](scenarios/01-card-payment-to-dolibarr.md), [06](scenarios/06-payment-method-choice.md), [11](scenarios/11-sepa-debit.md) and [15](scenarios/15-card-and-sepa-refunds.md). Without sCommerce in [05](scenarios/05-without-scommerce.md).

## aFinaStripe

The Stripe Checkout provider for aFina Finance. Card and bank details stay on Stripe's page.

- Methods `card` (immediate) and `sepa_debit` (euro only, delayed confirmation). Any other method or currency is refused before Stripe is called.
- Opens one hosted Checkout Session per payment, with return URLs to the shop.
- Checks the `Stripe-Signature` of every webhook. `checkout.session.*` and `payment_intent.*` events give exactly one capture per PaymentIntent.
- SEPA stays pending while the debit is processing, and paying again reuses the session. A bounced debit or an expired session fails the payment.
- Refunds through Stripe's Refunds API, partial ones included, for card and SEPA. A SEPA refund stays pending until `refund.updated` says it succeeded. Each refund carries the aFina refund id in its metadata, so its webhooks and a lookup by PaymentIntent find it again.
- `AFINA_STRIPE_API_BASE` sends calls made with test keys to stripe-mock.

On the stand, against the local Checkout mock: [01](scenarios/01-card-payment-to-dolibarr.md), [02](scenarios/02-duplicate-webhook.md), [05](scenarios/05-without-scommerce.md), [06](scenarios/06-payment-method-choice.md), [11](scenarios/11-sepa-debit.md), [15](scenarios/15-card-and-sepa-refunds.md).

## aDolibarr

The Dolibarr ERP connector for aFina. It exports paid shop orders as Dolibarr sales orders.

- Exports an order once it is fully paid and validates it in Dolibarr. The export carries the customer thirdparty, lines by SKU, VAT per line, shipping, the delivery address in the public note, and price adjustment lines per VAT rate when the total differs.
- Finds each order again by `ref_ext`, so a repeated export never creates a second one.
- Gift cards: a voucher line goes to a liability service at 0 % VAT, and gift card payments map to their own payment type.
- Cancels the Dolibarr order when the shop order is cancelled and refunded, if the Dolibarr order is validated, not invoiced and not shipped.
- While Dolibarr is down, the export pauses and resumes after a probe. An error in one order (an unmapped product, a tax mismatch) retries with a code and a remedy.
- Checks mapping values with Dolibarr before they are saved. If you type a ref instead of an id, it suggests the id.
- `adolibarr.*` MCP tools: status, unmapped, lookup, order, mapping.save, export.retry.

On the stand: [01](scenarios/01-card-payment-to-dolibarr.md), [03](scenarios/03-dolibarr-unreachable.md), [04](scenarios/04-unmapped-product.md), [05](scenarios/05-without-scommerce.md), [07](scenarios/07-physical-order-with-delivery.md), [08](scenarios/08-mixed-order.md), [10](scenarios/10-promo-code.md), [13](scenarios/13-mcp-agents.md), [14](scenarios/14-cancelled-refunded-order.md), [15](scenarios/15-card-and-sepa-refunds.md).

## aVoucher

Gift cards and promo codes for sCommerce shops, built on aFina.

- Gift cards are products listed by SKU. Codes are issued once per unit when the order is fully paid, then mailed to the buyer or to a named recipient.
- Codes appear on the thank-you page, in the customer account and behind a signed guest link. Only a hash, a sealed copy and the last 4 characters are stored.
- Customers pay with gift cards at checkout: the balance is held, partial payment works, and up to 3 cards combine. Each payment is an aFina internal capture plus an sCommerce ledger row, and a cancelled order credits the card back.
- Promo codes: percent or fixed amount, minimum order, SKU or category scope, usage limits, validity window and stacking. The discount is applied before the order is saved and counted once the order is paid.
- Brute-force limits per session and IP, and one answer for every invalid code.
- Artisan commands (`avoucher:giftcards`, `avoucher:promo:*`) and `avoucher.*` MCP tools.

On the stand: [08](scenarios/08-mixed-order.md), [09](scenarios/09-gift-card-instant-delivery.md), [10](scenarios/10-promo-code.md), [13](scenarios/13-mcp-agents.md), [14](scenarios/14-cancelled-refunded-order.md).

## aLatteX

A Latte 3 template engine for Evolution CMS, alongside DocumentParser and DLTemplate.

- Latte syntax and classic EVO tags (`{{chunk}}`, `[[snippet]]`, `[*tv*]`, ...) in one template.
- Templates live in the database or in `views/<alias>.latte`, with layouts, includes and chunks used as Latte partials (`chunk:Name`).
- `evo*` helper functions (chunk, snippet, TV, setting, placeholder). Document fields are available as variables.
- Compiled cache keyed by template content, a Tracy panel, and Latte highlighting and completion in the template editor.

On the stand: every storefront template is a `.latte` file in [docker/storefront/views](../docker/storefront/views/). No scenario covers it. [Demo clip](https://raw.githubusercontent.com/elcreator/videoassets/main/aLatteX/04-db-template-page.mp4).

## aSocialAuth

Sign-in for Evolution CMS: e-mail and password, social providers, or both, in one widget.

- E-mail and password sign-in, registration and password reset.
- 54 HybridAuth providers, each enabled by a config entry. Several identities can link to one account, and Google One Tap is supported.
- Snippets for the full widget (inline or modal), buttons only, credentials only, and linked identities.
- Goes through the EVO login pipeline, so a second factor configured there also covers social sign-ins. Works for web and manager users.

On the stand: customer sign-in at `/login/` in [06](scenarios/06-payment-method-choice.md). The Google button carries a placeholder client id, which Google refuses. [Demo clip](https://raw.githubusercontent.com/elcreator/videoassets/main/aSocial/01-sign-in-widget.mp4).

## aIMage

An AI image workbench in the EVO manager, working through the ai.artur.work gateway.

- Plain-language batch jobs: generate, edit, upscale, remove backgrounds. A text model plans each job and asks when something is unclear, then a background worker runs it.
- Shows estimated cost and time before you start.
- Writes results only where the manager may write, and never overwrites originals.
- Built-in image editor (Painterro) that works without a key.
- `aimage.*` MCP tools: models, estimate, files, and job create, show, reply, approve and cancel.

On the stand, against a local mock gateway: the **AIMage** module in [12](scenarios/12-afina-manager-module.md) and its tools in [13](scenarios/13-mcp-agents.md). [Demo clip](https://raw.githubusercontent.com/elcreator/videoassets/main/aIMage/14-ai-approve-progress-results.mp4).

## aDataForSeo

SEO research and one-click fixes from DataForSEO data, under **Modules > Search**.

- Checks: index coverage, technical audit, keyword demand, difficulty measured on the real top 10, rank tracking, competitors.
- Ranked "do this now" cards. Fixes are applied through sSeo (titles, descriptions, redirects) or as draft pages, and each can be undone.
- Background jobs stay within budgets. A job whose cost is unknown waits for approval.
- Demo data without an account: invented answers built around the site's own pages, with nothing leaving the server (`adfs:demo`).
- `adataforseo.*` MCP tools.

On the stand: the seed creates a demo project in demo mode. The module appears in [12](scenarios/12-afina-manager-module.md) and its tools in [13](scenarios/13-mcp-agents.md). [Demo clip](https://raw.githubusercontent.com/elcreator/videoassets/main/aDataForSeo/02-do-this-now-cards.mp4).

## aMount

Mounts cloud and remote storage in the EVO manager and offloads files to it in the background.

- Flysystem drivers for S3 and compatible stores, Google Drive, Dropbox, SFTP, WebDAV and more, installed on demand (`amount:drivers`).
- Copy or move rules for a folder, optionally on a schedule, with progress, cancel and download back.
- Offloaded public files keep their old URL. Managers can offload only what they see in the file manager.
- `amount.*` MCP tools: mounts, browse, deliver, fetch, status and more.

On the stand: the seed copies the product photos to the S3Mock bucket `evo-shop`. The module appears in [12](scenarios/12-afina-manager-module.md) and its tools in [13](scenarios/13-mcp-agents.md). [Demo clip](https://raw.githubusercontent.com/elcreator/videoassets/main/aMount/07-offload-copy.mp4).

## aEvoAST

A searchable index of an Evolution CMS project's code, for people and AI agents.

- `ast:parse` reads classes and methods from core, extras, your own code and, optionally, the docs. `ast:merge` combines them into one index.
- `ast:search "<question>"` runs a hybrid keyword and vector search. Keyword-only search needs no embeddings.
- `ast:pull` downloads a ready-made index for your Evolution CMS version and checks it against its manifest.
- Layers show what your code overrides. `merged.symbols.json` gives assistants a map of signatures.

On the stand: the seed indexes the stand's own code without embeddings, and `ast:search` runs in the terminal at `/term/`. No scenario covers it. [Demo clip](https://raw.githubusercontent.com/elcreator/videoassets/main/aEvoAST/05-search-and-read-results.mp4).

## eMCP

The MCP server layer for Evolution CMS, built on `laravel/mcp`.

- HTTP endpoint `/mcp/content` with personal access tokens. Each request runs as that token's manager, with their role and permissions.
- Token scopes (`mcp:read`, `mcp:call`, `mcp:write`, `mcp:destructive`, ...) narrow what a token can do. Tokens are managed under **Tools > MCP tokens** or with artisan.
- Built-in tools: `evo.content.*`, `evo.model.*`, `evo.elements.*`, and `evo.write.*`, which fire the same events and log as the manager.
- Other extras register their own tools.

On the stand: [13](scenarios/13-mcp-agents.md) uses the MCP Inspector with one token per user and shows a scope refusal. The **MCP tokens** page appears in [12](scenarios/12-afina-manager-module.md). [Demo clip](https://raw.githubusercontent.com/elcreator/videoassets/main/evo-mcp/09-write-update.mp4).

## sCommerce

The shop: catalogue, cart, checkout, orders and payments for Evolution CMS.

- Products, categories, attributes, filters, CSV import and export, and multiple currencies.
- Cart, checkout and one-click checkout, with courier and pickup delivery.
- Orders with status management, bulk actions, repeat orders and business order numbers.
- Payments ledger with refund recording. The order's payment status is derived from it.
- Capture, refund and cancel buttons per ledger row on the order screen, each behind its own permission, run by the order's payment method.
- Order and payment events after commit, plus extension events (taxes, checkout context, before order create) that aFina and aVoucher hook into.
- Integrations with sGallery, sSeo, sLang, sMultisite and sApi.

On the stand: [01](scenarios/01-card-payment-to-dolibarr.md), [06](scenarios/06-payment-method-choice.md), [07](scenarios/07-physical-order-with-delivery.md), [14](scenarios/14-cancelled-refunded-order.md), [15](scenarios/15-card-and-sepa-refunds.md). The **Commerce** module appears in [12](scenarios/12-afina-manager-module.md).

## sSeo

SEO fields and tools for Evolution CMS resources and sCommerce products.

- Custom title, description and keywords, plus automatic meta tags and canonical URLs.
- XML sitemap, robots.txt managed from the admin panel, and index/follow settings per page.
- 30x redirects for 404s, and HTTP(S) and www redirects.

On the stand: titles, descriptions and canonical URLs of the storefront, product pages included. No scenario covers it.

## sGallery

Media galleries for Evolution CMS resources and sCommerce products.

- Image and YouTube video attachments, with upload, sortable positions and text fields.
- Image resizing and conversion to AVIF or WEBP.
- Product galleries inside sCommerce.

On the stand: product photos (placeholder images drawn by the seed), which aMount copies to S3. No scenario covers it.

## Who talks to whom

```mermaid
flowchart LR
    subgraph shop["EVO shop :8621"]
        sf["Storefront<br/>aLatteX templates, sSeo meta,<br/>sGallery photos, aSocialAuth sign-in"]
        sc["sCommerce<br/>checkout, order, ledger"]
        av["aVoucher<br/>gift card, promo"]
        af["aFina<br/>payments, outbox"]
        st["aFinaStripe"]
        ad["aDolibarr"]
        wk["evo-worker<br/>afina:deliver"]
        mcp["eMCP<br/>/mcp/content"]
        im["aIMage"]
        am["aMount"]
        ds["aDataForSeo<br/>demo mode, no outside calls"]
        ast["aEvoAST<br/>code index"]
    end
    co["Checkout mock :8624<br/>(stripe-mock behind it)"]
    doli["Dolibarr 20 :8622"]
    mail["Mailpit :8625"]
    s3["S3Mock :8628"]
    insp["MCP Inspector :8626"]
    aim["aIMage mock gateway<br/>(local)"]

    sf -- "cart, checkout" --> sc
    sf -- "gift card / promo field" --> av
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
    insp -- "Bearer token" --> mcp
    mcp -- "afina.*" --> af
    mcp -- "adolibarr.*" --> ad
    mcp -- "avoucher.*" --> av
    mcp -- "aimage.*" --> im
    mcp -- "amount.*" --> am
    mcp -- "adataforseo.*" --> ds
    im -- "image jobs" --> aim
    am -- "copy product photos" --> s3
```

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
