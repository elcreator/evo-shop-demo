# Development

CI, ready-made images and package sources for people working on the stand or on the packages.

## Continuous integration

[.github/workflows/stand.yml](../.github/workflows/stand.yml) runs on every push and pull request,
nightly and by hand:

- a fast job: `shellcheck bin/demo.sh`, `docker compose config`, the links of README and docs,
  `sources.lock`, the Checkout mock's tests (webhook resend, refunds) and the stand package's unit tests;
- the stand job: `bin/demo.sh up` from a clean checkout on `ubuntu-latest` (PACKAGES=github),
  `bin/demo.sh verify`, then `bin/demo.sh e2e`. On a failure it uploads the compose logs and the
  `verify` output as the artifact `stand-logs`.

The stand job and the evo images read the package repositories with the repository secret
`DEMO_REPO_TOKEN` (a fine-grained token with **Contents: read**). Without it (or in a pull request
from a fork) they say so in the run summary and skip.

## Ready-made images (optional)

[.github/workflows/images.yml](../.github/workflows/images.yml) publishes the stand's images from
`main`, and only from CI: `ghcr.io/elcreator/evo-shop-demo-evo` (the shop with its storefront and
the aIMage mock gateway; the seed and the worker run on it), `-evo-nosc`, `-stripe-checkout` and
`-inspector`, each tagged `main` and with the commit sha. The same command then pulls instead of
building:

```bash
DEMO_IMAGES=ghcr bin/demo.sh up                       # tag main
DEMO_IMAGES=ghcr DEMO_IMAGE_TAG=<sha> bin/demo.sh up  # an exact commit
```

The GHCR packages follow the repository's visibility. If a pull is refused, sign in first:
`gh auth token | docker login ghcr.io -u <your GitHub user> --password-stdin` (the token needs
`read:packages`).

## For package developers

`PACKAGES` in `.env` picks where Evolution CMS and the packages come from:

| `PACKAGES` | Sources |
|---|---|
| `github` (default) | [docker/evo/sources.lock](../docker/evo/sources.lock): repository, ref and commit of the CMS tree and of every package. A row whose code is in a Packagist release installs from Packagist; the others are GitHub tarballs of the commit, installed as Composer path packages. |
| `local` | your working copies, as build contexts: `EVO_SRC` and the `*_SRC` paths in `.env` |
| `packagist` | Packagist, with the constraints in `docker/evo/composer.packagist.json` (the CMS tree still from `EVO_SRC`) |

`bin/demo.sh pin` moves `sources.lock` to the current head of every package's `main` (Evolution
CMS: `3.5.x`; sCommerce and sGallery: their newest release) and chooses Packagist or GitHub per
row. Commit the result to move the stand and CI forward.

For `local`, the paths are relative to this repository (see `.env.example` for the full list):

```
PACKAGES=local
EVO_SRC=../evolution
AFINA_SRC=../aFina
AFINASTRIPE_SRC=../aFinaStripe
ADOLIBARR_SRC=../aDolibarr
AVOUCHER_SRC=../aVoucher
...
```

Point them at the branch you work on (a worktree works). Composer runs only inside the image
build; the checkouts are never modified. Details in
[docs/reuse.md](reuse.md#package-versions).
