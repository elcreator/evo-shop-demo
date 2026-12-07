# The demo's EVO image: Evolution CMS 3.5.x on PHP 8.4 + Apache with sCommerce (Packagist),
# aFina, aFinaStripe and aDolibarr. The CMS tree and the three elcreator packages come in as
# named build contexts (compose.yaml, paths from .env). Composer runs here, in the image,
# never in those checkouts. The site is installed on MariaDB at first start (entrypoint.sh).
FROM php:8.4-apache-bookworm

RUN apt-get update && apt-get install -y --no-install-recommends \
        git unzip curl mariadb-client libzip-dev libpng-dev libjpeg-dev libfreetype6-dev libicu-dev \
    && docker-php-ext-configure gd --with-jpeg --with-freetype \
    && docker-php-ext-install -j"$(nproc)" gd zip intl opcache pdo_mysql bcmath exif \
    && a2enmod rewrite \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2.10 /usr/bin/composer /usr/bin/composer
ENV COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MEMORY_LIMIT=-1 COMPOSER_HOME=/tmp/composer

COPY docker/evo/apache.conf /etc/apache2/sites-available/000-default.conf
RUN printf 'memory_limit=512M\ndate.timezone=UTC\n' > /usr/local/etc/php/conf.d/evo.ini

# local: the packages are the working copies below. packagist: they come from Packagist and
# these contexts are ignored (compose points them at an empty folder by default).
ARG PACKAGES=local
# 0 builds the same site without sCommerce (compose profile `nosc`).
ARG WITH_SCOMMERCE=1

# Package working copies, without their own vendor/, tmp/ or VCS metadata.
COPY --from=afina . /packages/aFina
COPY --from=afinastripe . /packages/aFinaStripe
COPY --from=adolibarr . /packages/aDolibarr
RUN rm -rf /packages/*/vendor /packages/*/tmp /packages/*/.git /packages/*/composer.lock /packages/*/.gitkeep \
    && if [ "$PACKAGES" = local ]; then \
        for p in aFina aFinaStripe aDolibarr; do \
            [ -f "/packages/$p/composer.json" ] || { echo "PACKAGES=local but the $p build context has no composer.json: set its path in .env" >&2; exit 1; }; \
        done; \
    elif [ "$PACKAGES" != packagist ]; then echo "PACKAGES must be local or packagist" >&2; exit 1; fi

WORKDIR /var/www/html
COPY --from=evo . /var/www/html/
COPY docker/evo/composer.${PACKAGES}.json /var/www/html/core/custom/composer.json
# sCommerce needs PHP ^8.4; the CMS checkout may pin an older platform for its own tests. The
# packages of core/custom/composer.json are merged in by wikimedia/composer-merge-plugin.
RUN test -f core/composer.json || { echo "The evo build context is not an Evolution CMS 3.5 tree: set EVO_SRC in .env" >&2; exit 1; } \
    && rm -f .git && cp ht.access .htaccess \
    && cd core \
    && composer config platform.php 8.4.0 \
    && shop=seiger/scommerce \
    && if [ "$WITH_SCOMMERCE" != 1 ]; then shop= && php -r '$f = "custom/composer.json"; $j = json_decode(file_get_contents($f), true); unset($j["require"]["seiger/scommerce"]); file_put_contents($f, json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));'; fi \
    && composer update --no-dev --no-scripts --no-interaction --minimal-changes --with-all-dependencies \
        $shop elcreator/afina elcreator/afinastripe elcreator/adolibarr \
    && composer dump-autoload -o --no-dev --no-scripts \
    && (composer show --no-dev 2>/dev/null | grep -E '^(seiger/scommerce|elcreator/)' > /usr/local/share/demo-packages.txt || true) \
    && chown -R www-data:www-data /var/www/html

COPY docker/evo/entrypoint.sh /usr/local/bin/evo-entrypoint.sh
COPY docker/evo/worker.sh /usr/local/bin/evo-worker.sh
COPY docker/evo/scommerce-settings.php /usr/local/share/evo-demo/scommerce-settings.php
RUN chmod +x /usr/local/bin/evo-entrypoint.sh /usr/local/bin/evo-worker.sh

ENTRYPOINT ["/usr/local/bin/evo-entrypoint.sh"]
CMD ["apache2-foreground"]
