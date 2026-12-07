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
| `docker/evo/entrypoint.sh` | installs EVO on first start, writes DB config, aFina key and demo settings, migrates; roles `web`, `worker`, `seed` |
| `docker/evo/worker.sh` | `afina:deliver` and the CMS scheduler every 5 seconds |
| `docker/seed/seed.php` | the seed and every scenario command; mounted read-only into the seed container |
| `docs/scenarios/*.md` | one walkthrough per scenario |

## Making another demo

1. Copy the repository and rename the compose project: `name:` in `compose.yaml`, the
   `-p evo-shop-demo` in `bin/demo.sh`, the image names (`<project>-evo:dev`,
   `<project>-evo-nosc:dev`) and the `evo-shop-demo-*` prefix in `check_ports`.
2. Pick a free block of three ports (see [Conventions](#conventions)) and set them in
   `.env.example` and as the defaults in `compose.yaml`.
3. Change the packages: add or remove build contexts in `compose.yaml` (`additional_contexts`),
   the matching `COPY --from=` lines and the `composer update` package list in the Dockerfile,
   and both `docker/evo/composer.*.json` files. Add the new `*_SRC` variables to `.env.example`
   and to the `PACKAGES=packagist` override in `bin/demo.sh`.
4. Add the external system the demo talks to as a service in `compose.yaml`, with its secrets
   generated in `make_secrets` (`bin/demo.sh`) and declared under `secrets:`.
5. Rewrite the data part of `docker/seed/seed.php`: the constants at the top (catalogue,
   deliveries, customers, seed orders) and the steps that create connections and mappings. Keep
   the helpers (`step`, `state`, `http`, `postWebhook`, `settle`) and the rule that every step
   which publishes or consumes aFina events runs in its own PHP process.
6. Keep the seed idempotent: look things up by a natural key (SKU, ref, email, order identifier)
   before creating them, and keep ids in the state file (`core/custom/demo-seed.json`).
7. Write one `docs/scenarios/NN-name.md` per scenario with numbered steps, the exact command or
   click, and the output to expect. Walk each one on a fresh stand (`destroy`, `up`) before you
   commit, and document only what you saw.

## Conventions

- **Compose project and names.** One project per demo (`name:` in `compose.yaml`). Built images
  are named and tagged `<project>-<service>:dev`; pulled images keep a pinned tag where one
  exists (`dolibarr/dolibarr:20.0.4`, `mariadb:10.11`). Never reuse an image tag of another
  stack: a rebuild would change that stack too.
- **Ports.** Bind to `127.0.0.1` only, in a block of consecutive ports per demo: this one uses
  8621 (shop), 8622 (ERP), 8623 (shop variant). `bin/demo.sh up` refuses to start when another
  container holds one of them.
- **Secrets.** Generated per stand by `bin/demo.sh` into `secrets/` (gitignored), written once
  and passed to containers as compose secrets (`*_FILE` variables), never as plain environment
  values. Payment keys are fakes accepted only by the mock (`sk_test_demo...`, `whsec_demo...`).
  Nothing secret and no real key is ever committed.
- **Paths.** Committed files hold relative paths only. Machine-specific paths go into `.env`.
- **Package checkouts are read-only.** They are build contexts: the Dockerfile copies them and
  drops their `vendor/`, `tmp/`, `.git` and `composer.lock`. Composer never runs in them.
- **Test mode everywhere.** Orders carry `meta.integration.environment = test`, connections are
  `test`, Stripe calls go to stripe-mock through `AFINA_STRIPE_API_BASE` (honoured for test keys
  only).
- **Demo-only settings** are written by `docker/evo/entrypoint.sh` into
  `core/custom/config/cms/settings/` and commented as such. Here: aFina's delivery backoff is
  5 s doubling up to 60 s with 30 attempts (defaults 30 s, 6 h, 8), and aDolibarr's main
  currency is set to EUR so the API key needs no admin read.
- **Scope.** Every command acts on the compose project only (`down`, `destroy` use
  `-p evo-shop-demo`); no `prune`, no `--remove-orphans`.

## Package versions

The image takes Evolution CMS from `EVO_SRC` (an EVO 3.5.x tree with `core/composer.json`) and the
elcreator packages either from local working copies or from Packagist. sCommerce always comes
from Packagist (`seiger/scommerce ^1.4.2`).

### Local working copies (`PACKAGES=local`)

Set the paths in `.env`, relative to this repository. Any checkout or worktree works, on any
branch:

```
PACKAGES=local
EVO_SRC=../evolution
AFINA_SRC=../aFina
AFINASTRIPE_SRC=../aFinaStripe
ADOLIBARR_SRC=../aDolibarr
```

Then `bin/demo.sh up` rebuilds the EVO image from the current state of those copies, including
uncommitted changes. The image build prints the installed versions to
`/usr/local/share/demo-packages.txt`:

```bash
bin/demo.sh compose exec evo cat /usr/local/share/demo-packages.txt
```

The Dockerfile sets Composer's `platform.php` to 8.4.0 inside the image copy, because sCommerce
needs PHP 8.4 while an EVO checkout may pin an older platform for its own tests.

### Packagist (`PACKAGES=packagist`)

Once aFina, aFinaStripe and aDolibarr are published, change one line in `.env`:

```
PACKAGES=packagist
```

and run `bin/demo.sh up`. The image then uses `docker/evo/composer.packagist.json`, which requires
the packages with `*` (the newest stable release, or the newest dev version while none is
stable). Pin versions there, for example `"elcreator/afina": "^1.0"`. `bin/demo.sh` points the
three package build contexts at the empty folder `docker/evo/no-package`, so the `*_SRC` lines
can stay in `.env`.

This mode is not tested yet: the packages were not on Packagist when the demo was written.

### Mixing

To take one package from Packagist and keep the others local, move its entry from the
`repositories` list of `docker/evo/composer.local.json` and give it a version constraint
instead of `*@dev`. The build context of that package is then copied but unused.

### Evolution CMS

`EVO_SRC` must be an EVO 3.5.x tree, for example a clone of the `3.5.x` branch of
<https://github.com/evolution-cms/evolution> (with or without `core/vendor`). The demo was built
on 3.5.12.
