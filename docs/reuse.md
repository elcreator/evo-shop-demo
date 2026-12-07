# Reusing this demo

This stand is a template for further demos of the Evolution CMS integration packages. This page
lists what to change for a new demo, the conventions to keep, and how to point the stand at
other package versions.

## Layout

| File | Role |
|---|---|
| `compose.yaml` | services, named images, ports, secrets, volumes; profile `nosc` for the shop without sCommerce, profiles `tools` and `nosc-tools` for the seed containers |
| `.env.example` | package sources and ports; `bin/demo.sh` copies it to `.env` (gitignored) |
| `bin/demo.sh` | the only entry point: secrets, build, start, seed, scenarios, stop, destroy |
| `docker/evo/Dockerfile` | EVO 3.5 on PHP 8.4 + Apache; copies the package build contexts and runs Composer in the image |
| `docker/evo/composer.local.json`, `composer.packagist.json` | the packages merged into the EVO core (`core/custom/composer.json`), one file per `PACKAGES` mode |
| `docker/evo/entrypoint.sh` | installs EVO on first start, writes DB config, aFina key and demo settings, publishes package configs, copies the storefront, migrates, starts the aIMage mock and ttyd; roles `web`, `worker`, `seed` |
| `docker/evo/worker.sh` | `afina:deliver`, the CMS task queue, gift card hold release and the scheduler, every 5 seconds |
| `docker/evo/demo-package/` | the stand's own glue (`evo-shop-demo/stand`): trusted test customers, towel colours as variant SKUs, the `Storefront` helper the templates call; unit tests in `tests/` |
| `docker/storefront/` | the Latte templates (`views/`) and CSS, JS and icons (`assets/`) of the storefront |
| `docker/stripe-checkout/` | the Stripe Checkout mock: pay page, session state, signed webhooks; proxies the API to stripe-mock |
| `docker/aimage-mock/` | the local mock of aIMage's gateway |
| `docker/inspector/` | the MCP Inspector image |
| `docker/seed/seed.php` | the seed and every scenario command; mounted read-only into the seed container |
| `docs/scenarios/*.md` | one walkthrough per scenario |

## Making another demo

1. Copy the repository and rename the compose project: `name:` in `compose.yaml`, the
   `-p evo-shop-demo` in `bin/demo.sh`, the image names (`<project>-evo:dev`,
   `<project>-evo-nosc:dev`) and the `evo-shop-demo-*` prefix in `check_ports`.
2. Pick a free block of ports (see [Conventions](#conventions)) and set them in `.env.example`,
   as the defaults in `compose.yaml` and in `stand_ports` (`bin/demo.sh`).
3. Change the packages: add or remove build contexts in `compose.yaml` (`additional_contexts`),
   the matching `COPY --from=` lines and the `composer update` package list in the Dockerfile,
   and both `docker/evo/composer.*.json` files. Add the new `*_SRC` variables to `.env.example`
   and to the `PACKAGES=packagist` override in `bin/demo.sh`.
4. Add the external system the demo talks to as a service in `compose.yaml`, with its secrets
   generated in `make_secrets` (`bin/demo.sh`) and declared under `secrets:`.
5. Rewrite the data part of `docker/seed/seed.php`: the constants at the top (catalogue,
   categories, pages, deliveries, customers, seed orders) and the steps that create connections
   and mappings. Keep the helpers (`step`, `state`, `http`, `Shopper`, `mockPay`, `settle`) and
   the rule that every step which publishes or consumes aFina events runs in its own PHP process.
   Orders go through the storefront over HTTP (`Shopper`), the way a browser places them.
6. Restyle or replace the storefront in `docker/storefront/`: templates are Latte files named
   after the EVO template alias; the seed creates the templates (source "file", extension
   `latte`) and the pages.
7. Keep the seed idempotent: look things up by a natural key (SKU, ref, email, order identifier)
   before creating them, and keep ids in the state file (`core/custom/demo-seed.json`).
8. Write one `docs/scenarios/NN-name.md` per scenario with numbered steps, the exact command or
   click, and the output to expect. Walk each one on a fresh stand (`destroy`, `up`) before you
   commit, and document only what you saw.

## Conventions

- **Compose project and names.** One project per demo (`name:` in `compose.yaml`). Built images
  are named and tagged `<project>-<service>:dev`; pulled images keep a pinned tag where one
  exists (`dolibarr/dolibarr:20.0.4`, `mariadb:10.11`). Never reuse an image tag of another
  stack: a rebuild would change that stack too.
- **Ports.** Bind to `127.0.0.1` only, in a block of consecutive ports per demo: this one uses
  8621 (shop), 8622 (ERP), 8623 (shop variant), 8624 (Checkout mock), 8625 (Mailpit), 8626 and
  8627 (MCP Inspector), 8628 (S3Mock). `bin/demo.sh up` refuses to start when another container
  or any other process holds one of them.
- **Secrets.** Generated per stand by `bin/demo.sh` into `secrets/` (gitignored;
  `secrets/projects/<project>/` for a second compose project, `DEMO_SECRETS_DIR` in
  `compose.yaml`), written once and passed to containers as compose secrets (`*_FILE` variables), never as plain environment
  values. Payment keys are fakes accepted only by the mock (`sk_test_demo...`, `whsec_demo...`).
  Paid APIs (aIMage, aDataForSeo) run against local mocks. Nothing secret and no real key is ever
  committed.
- **Paths.** Committed files hold relative paths only. Machine-specific paths go into `.env`.
- **Package checkouts are read-only.** They are build contexts: the Dockerfile copies them and
  drops their `vendor/`, `tmp/`, `.git` and `composer.lock`. Composer never runs in them.
- **Test mode everywhere.** Orders carry `meta.integration.environment = test`, connections are
  `test`, Stripe calls go to stripe-mock through `AFINA_STRIPE_API_BASE` (honoured for test keys
  only).
- **Demo-only settings** are written by `docker/evo/entrypoint.sh` into
  `core/custom/config/cms/settings/` and commented as such. Here: aFina's delivery backoff is
  5 s doubling up to 60 s with 30 attempts (defaults 30 s, 6 h, 8) and a paused consumer probes
  every minute (default 5); aFina's sCommerce return
  URLs point at the storefront's thank-you and pay pages, with the published site URL; aDolibarr's
  main currency is EUR (the API key needs no admin read) and `GIFT-*` are voucher SKUs; aVoucher's
  gift card SKUs and "pay the rest" page; the test customers; aSocialAuth with placeholder Google
  keys; aIMage on the local mock; aDataForSeo in demo mode; the CMS task queue for aMount and
  aDataForSeo. sCommerce order references start at `HOME-1001`, and its checkout rate limit is
  100 orders per 10 minutes per IP instead of 10 (the seed and the scenarios place many orders
  from one address).
- **Scope.** Every command acts on the compose project only (`down`, `destroy` use
  `-p evo-shop-demo`); no `prune`, no `--remove-orphans`.

## Package versions

`PACKAGES` in `.env` picks the sources (stage `sources-<PACKAGES>` of `docker/evo/Dockerfile`).

### Pinned commits (`PACKAGES=github`, the default)

`docker/evo/sources.lock` has one row per source: name, `github` or `packagist`, repository, ref,
commit, Composer package and version. The build stage runs `docker/evo/sources.php fetch`: the
`github` rows (and the Evolution CMS tree) are downloaded as GitHub tarballs of their commit and
installed as path packages, the `packagist` rows are required at their exact version, on top of
`docker/evo/composer.github.json`. `bin/demo.sh pin` rewrites the lock from the current heads
(`sources.php pin`) and picks `packagist` whenever a release has the same code as the head, so
only docs, tests or CI files differ.

A GitHub token, when there is one, reaches the build as the BuildKit secret `github_token` (compose takes it from
`GITHUB_TOKEN`, which `bin/demo.sh` fills from `gh auth token` when unset). The secret is only
mounted into the RUN steps that download; it is never written to a layer.

### Other modes

With `local` or `packagist` the image takes Evolution CMS from `EVO_SRC` (an EVO 3.5.x tree with
`core/composer.json`) and the elcreator packages, sGallery, sSeo and eMCP either from local working
copies or from Packagist. sCommerce always comes from Packagist (`seiger/scommerce ^1.4.2`).

### Local working copies (`PACKAGES=local`)

Set the paths in `.env`, relative to this repository. Any checkout or worktree works, on any
branch; the demo is meant to run on the newest branch of each package. The variables are
`EVO_SRC`, `AFINA_SRC`, `AFINASTRIPE_SRC`, `ADOLIBARR_SRC`, `AVOUCHER_SRC`, `ALATTEX_SRC`,
`ASOCIALAUTH_SRC`, `AIMAGE_SRC`, `ADATAFORSEO_SRC`, `AMOUNT_SRC`, `AEVOAST_SRC`, `EMCP_SRC`,
`SSEO_SRC` and `SGALLERY_SRC` (see `.env.example`).

Then `bin/demo.sh up` rebuilds the EVO image from the current state of those copies, including
uncommitted changes; use a clean worktree to build from a commit. Path packages that others
require by version (sGallery, sSeo) get a `version` derived from their checkout's tags by
`bin/demo.sh` (`PACKAGE_VERSIONS`). The image build prints the installed versions to
`/usr/local/share/demo-packages.txt`:

```bash
bin/demo.sh compose exec evo cat /usr/local/share/demo-packages.txt
```

The Dockerfile sets Composer's `platform.php` to the image's own PHP version inside the image copy,
because sCommerce needs PHP 8.4 while an EVO checkout may pin an older platform for its own tests, and
`roave/security-advisories` refuses PHP releases with known advisories.

### Packagist (`PACKAGES=packagist`)

Once the packages are published, change one line in `.env`:

```
PACKAGES=packagist
```

and run `bin/demo.sh up`. The image then uses `docker/evo/composer.packagist.json`, which requires
the packages with `*` (the newest stable release, or the newest dev version while none is
stable). Pin versions there, for example `"elcreator/afina": "^1.0"`. `bin/demo.sh` points the
package build contexts at the empty folder `docker/evo/no-package`, so the `*_SRC` lines can stay
in `.env`. The stand's own package (`docker/evo/demo-package`) stays a path package.

This mode is not tested yet: the packages were not on Packagist when the demo was written.

### Mixing

To take one package from Packagist and keep the others local, move its entry from the
`repositories` list of `docker/evo/composer.local.json` and give it a version constraint
instead of `*@dev`. The build context of that package is then copied but unused.

### Evolution CMS

`EVO_SRC` must be an EVO 3.5.x tree, for example a clone of the `3.5.x` branch of
<https://github.com/evolution-cms/evolution> (with or without `core/vendor`). The demo was built
on 3.5.12.
