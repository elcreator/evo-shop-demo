# The demo's EVO image: Evolution CMS 3.5.x on PHP 8.4 + Apache with sCommerce and the open a* stack.
# Composer runs here, in the image, never in a checkout. The site is installed on MariaDB at first
# start (entrypoint.sh).
#
# PACKAGES picks where the CMS tree and the packages come from (stage sources-<PACKAGES>):
#   github     sources.lock: GitHub tarballs by commit, or Packagist releases (no local files needed;
#              the build secret github_token reads private repositories, never stored in a layer)
#   local      the named build contexts (compose.yaml, paths from .env)
#   packagist  Packagist, with docker/evo/composer.packagist.json; the CMS tree from the evo context
ARG PACKAGES=github

FROM php:8.4-cli-alpine AS sources-github
COPY docker/evo/sources.php docker/evo/sources.lock docker/evo/composer.github.json /fetch/
RUN --mount=type=secret,id=github_token,required=false \
    php /fetch/sources.php fetch /fetch/sources.lock /fetch/composer.github.json

FROM scratch AS sources-local
COPY --from=evo . /evo/
COPY --from=afina . /packages/aFina
COPY --from=afinastripe . /packages/aFinaStripe
COPY --from=adolibarr . /packages/aDolibarr
COPY --from=avoucher . /packages/aVoucher
COPY --from=alattex . /packages/aLatteX
COPY --from=asocialauth . /packages/aSocialAuth
COPY --from=aimage . /packages/aIMage
COPY --from=adataforseo . /packages/aDataForSeo
COPY --from=amount . /packages/aMount
COPY --from=aevoast . /packages/aEvoAST
COPY --from=emcp . /packages/eMCP
COPY --from=sseo . /packages/sSeo
COPY --from=sgallery . /packages/sGallery
COPY docker/evo/composer.local.json /composer.json

FROM scratch AS sources-packagist
COPY --from=evo . /evo/
COPY docker/evo/no-package /packages/
COPY docker/evo/composer.packagist.json /composer.json

FROM sources-${PACKAGES} AS sources

FROM php:8.4-apache-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip curl jq mariadb-client libzip-dev libpng-dev libjpeg-dev libwebp-dev libfreetype6-dev libicu-dev \
    && docker-php-ext-configure gd --with-jpeg --with-webp --with-freetype \
    && docker-php-ext-install -j"$(nproc)" gd zip intl opcache pdo_mysql bcmath exif \
    && a2enmod rewrite headers proxy proxy_http proxy_wstunnel \
    && rm -rf /var/lib/apt/lists/*

# ttyd (the browser terminal at /term/), a static release binary: Debian bookworm has no package.
ARG TTYD_VERSION=1.7.7
RUN curl -fsSL -o /usr/local/bin/ttyd "https://github.com/tsl0922/ttyd/releases/download/${TTYD_VERSION}/ttyd.x86_64"     && chmod +x /usr/local/bin/ttyd && ttyd --version

COPY --from=composer:2.10 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 COMPOSER_HOME=/tmp/composer

COPY docker/evo/apache.conf /etc/apache2/sites-available/000-default.conf
# Apache also listens on the published shop port, so the MCP Inspector (same network namespace)
# reaches the site at the URL the browser uses. SetEnvIf hands Bearer tokens to PHP (eMCP).
RUN printf 'ServerName localhost\nSetEnvIf Authorization "(.*)" HTTP_AUTHORIZATION=$1\n' > /etc/apache2/conf-enabled/evo-demo.conf \
    && printf 'memory_limit=512M\ndate.timezone=UTC\nupload_max_filesize=32M\npost_max_size=32M\n' > /usr/local/etc/php/conf.d/evo.ini

ARG PACKAGES
# 0 builds the same site without sCommerce and with only aFina, aFinaStripe and aDolibarr
# (compose profile `nosc`).
ARG WITH_SCOMMERCE=1
# PACKAGES=local: "name=version ..." for path packages whose dependants need a version (bin/demo.sh
# derives them from the checkouts' tags), e.g. "sGallery=1.8.x-dev".
ARG PACKAGE_VERSIONS=""

# Package sources, without their own vendor/, tmp/ or VCS metadata.
COPY --from=sources /packages/ /packages/
COPY docker/evo/demo-package /packages/demo-stand
RUN rm -rf /packages/*/vendor /packages/*/tmp /packages/*/.git /packages/*/composer.lock /packages/.gitkeep /packages/*/.gitkeep \
    && if [ "$PACKAGES" = local ]; then \
        for p in aFina aFinaStripe aDolibarr aVoucher aLatteX aSocialAuth aIMage aDataForSeo aMount aEvoAST eMCP sSeo sGallery; do \
            [ -f "/packages/$p/composer.json" ] || { echo "PACKAGES=local but the $p build context has no composer.json: set its path in .env" >&2; exit 1; }; \
        done; \
        for pv in $PACKAGE_VERSIONS; do \
            php -r '[$p, $v] = explode("=", $argv[1], 2); $f = "/packages/$p/composer.json"; $j = json_decode(file_get_contents($f), true); $j["version"] = $v; file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));' "$pv"; \
        done; \
    elif [ "$PACKAGES" != packagist ] && [ "$PACKAGES" != github ]; then echo "PACKAGES must be github, local or packagist" >&2; exit 1; fi

WORKDIR /var/www/html
COPY --from=sources /evo/ /var/www/html/
COPY --from=sources /composer.json /var/www/html/core/custom/composer.json
# sCommerce needs PHP ^8.4; the CMS checkout may pin an older platform for its own tests. The platform
# is the image's own PHP: roave/security-advisories (CMS require-dev) refuses PHP releases with
# known advisories, e.g. any 8.4 below 8.4.28. The
# packages of core/custom/composer.json are merged in by wikimedia/composer-merge-plugin. The GitHub
# token, when there is one, only lifts Composer's GitHub download limits; it is not written anywhere.
RUN --mount=type=secret,id=github_token,required=false \
    { test -f core/composer.json || { echo "The CMS tree has no core/composer.json (PACKAGES=local or packagist: set EVO_SRC in .env)" >&2; exit 1; }; } \
    && t="$(cat /run/secrets/github_token 2>/dev/null || true)" \
    && if [ -n "$t" ]; then export COMPOSER_AUTH="{\"github-oauth\":{\"github.com\":\"$t\"}}"; fi \
    && rm -f .git && cp ht.access .htaccess \
    && cd core \
    && composer config platform.php "$(php -r 'echo PHP_VERSION;')" \
    && if [ "$WITH_SCOMMERCE" != 1 ]; then php -r '$f = "custom/composer.json"; $j = json_decode(file_get_contents($f), true); $keep = ["elcreator/afina", "elcreator/afinastripe", "elcreator/adolibarr"]; $j["require"] = array_intersect_key($j["require"], array_flip($keep)); file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));'; fi \
    && composer update --no-dev --no-scripts --no-interaction --minimal-changes --with-all-dependencies \
        $(php -r 'echo implode(" ", array_keys(json_decode(file_get_contents("custom/composer.json"), true)["require"]));') \
    && composer dump-autoload -o --no-dev --no-scripts \
    && (composer show --no-dev 2>/dev/null | grep -E '^(seiger/|elcreator/|evolution-cms/emcp|evo-shop-demo/|laravel/mcp)' > /usr/local/share/demo-packages.txt || true) \
    && chown -R www-data:www-data /var/www/html

# The storefront: Latte templates (aLatteX file templates) and their CSS and JS; the entrypoint
# copies them into views/ and assets/shop/ (assets/ is a volume shared with the worker).
COPY docker/storefront/views/ /usr/local/share/evo-demo/views/
COPY docker/storefront/assets/ /usr/local/share/evo-demo/shop-assets/
# The aIMage local mock gateway and the model catalogue it serves (aIMage's own test fixture).
COPY docker/aimage-mock/mock-gateway.php /usr/local/share/evo-demo/aimage-mock.php
RUN models="$(ls /packages/aIMage/tests/fixtures/models.json core/vendor/elcreator/aimage/tests/fixtures/models.json 2>/dev/null | head -n1)" \
    && if [ -n "$models" ]; then cp "$models" /usr/local/share/evo-demo/aimage-models.json; \
    else echo '{"data":[]}' > /usr/local/share/evo-demo/aimage-models.json; fi

COPY docker/evo/entrypoint.sh /usr/local/bin/evo-entrypoint.sh
COPY docker/evo/worker.sh /usr/local/bin/evo-worker.sh
COPY docker/evo/term-shell.sh /usr/local/bin/term-shell.sh
COPY docker/evo/scommerce-settings.php docker/evo/emcp-settings.php /usr/local/share/evo-demo/
RUN chmod +x /usr/local/bin/evo-entrypoint.sh /usr/local/bin/evo-worker.sh /usr/local/bin/term-shell.sh

ENTRYPOINT ["/usr/local/bin/evo-entrypoint.sh"]
CMD ["apache2-foreground"]
