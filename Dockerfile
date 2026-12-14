FROM dunglas/frankenphp:php8.6 AS inventory-base

# Environment variables
ENV APP_ENV=prod
ENV PUID=1001
ENV PGID=1001
ENV USER=homelab-inventory
ENV FRANKENPHP_SERVER_NAME=":80"
ENV COMPOSER_ALLOW_SUPERUSER=1

COPY ./ /app/public
COPY ./docker/Caddyfile /etc/caddy/Caddyfile

# Install some basics dependencies
RUN set -eux ; \
    # Add User and Group \
    addgroup --gid "$PGID" "$USER" ; \
    adduser --gecos '' --no-create-home --disabled-password --uid "$PUID" --gid "$PGID" "$USER" ; \
    # Install packages \
    # No chromium (nor the libnss3/nss-plugin-pem it needs): it was ~3,000 of the \
    # image's Trivy findings. Without it ScrapingBrowser::isAvailable() is false and \
    # HtmlScraper fetches with the HTTP client (same private-network block), so \
    # scrapers no longer render JavaScript. Dockerfile.dev keeps it for the browser tests. \
    apt-get update -qq ; \
    # Debian security fixes newer than the base image (Trivy: ~30 fixable findings). \
    apt-get upgrade -qqy --no-install-recommends ; \
    apt-get install -qqy --no-install-recommends \
    curl \
    gnupg2 \
    ca-certificates \
    git \
    unzip \
    openssl \
    supervisor ; \
    # Install PHP extensions \
    install-php-extensions opcache pdo_pgsql pdo_mysql intl gd zip curl sockets mbstring ; \
    #Install composer dependencies \
    curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer ; \
    cd /app/public ; \
    cp .env.example .env ; \
    COMPOSER_MEMORY_LIMIT=-1 composer install --classmap-authoritative ; \
    COMPOSER_MEMORY_LIMIT=-1 composer clearcache ; \
    # Dump translation files for javascript \
    cd /app/public ; \
    php bin/console app:translations:dump ; \
    # The base image grants cap_net_bind_service to frankenphp; the homelab pod \
    # drops every capability (it listens on 8080), and exec of a binary asking \
    # for a capability outside the bounding set fails with EPERM. \
    setcap -r /usr/local/bin/frankenphp ; \
    # Clean up: keep only what runs. The base image keeps $PHPIZE_DEPS for compiling \
    # extensions and marks nearly every package manual (gcc-14, cpp, binutils, \
    # linux-libc-dev, m4, gnupg...), so purging by name keeps missing some. As the \
    # docker-library/php images do: mark everything auto, then manual only the \
    # runtime tools below and the packages owning a library that something under \
    # /usr/local (PHP, its extensions, FrankenPHP) links against; remove the rest. \
    # supervisor keeps python3; curl is the image HEALTHCHECK (and libcurl for PHP). \
    apt-get purge -y git gnupg2 unzip ; \
    apt-mark auto '.*' > /dev/null ; \
    apt-mark manual bash ca-certificates curl media-types netbase supervisor tzdata > /dev/null ; \
    find /usr/local -type f \( -executable -o -name '*.so*' \) -exec ldd '{}' ';' 2>/dev/null \
        | awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) next; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
        | sort -u | xargs -r dpkg-query --search 2>/dev/null \
        | awk -F': ' '!/^diversion / { n = split($1, p, ", "); for (i = 1; i <= n; i++) print p[i] }' \
        | sort -u | xargs -r apt-mark manual > /dev/null ; \
    apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false ; \
    # Fail the build if build tooling survived, or if the purge took anything PHP, \
    # FrankenPHP or supervisord needs ("! cmd" would not stop set -e, hence the ifs). \
    for b in gcc cc cpp ld as make ; do \
        if command -v "$b" ; then echo "$b is still installed" ; exit 1 ; fi ; \
    done ; \
    if dpkg -s linux-libc-dev >/dev/null 2>&1 ; then echo "linux-libc-dev is still installed" ; exit 1 ; fi ; \
    if ldd /usr/local/bin/frankenphp /usr/local/bin/php "$(php -r 'echo ini_get("extension_dir");')"/*.so | grep 'not found' ; then exit 1 ; fi ; \
    for m in opcache pdo_pgsql pdo_mysql intl gd zip curl sockets mbstring openssl sodium ; do \
        php -m | grep -qix "$m" || php -m | grep -qix "zend $m" || { echo "missing PHP module $m" ; exit 1 ; } ; \
    done ; \
    frankenphp version ; \
    supervisord --version ; \
    curl --version | head -n 1 ; \
    # apt itself may be gone now (not essential, nothing needs it at runtime). \
    rm -rf /var/cache/apt/* /var/lib/apt/lists/* ; \
    rm -rf /usr/local/bin/composer ; \
    rm -rf /app/public/public/uploads ; \
    mkdir -p /uploads ; \
    ln -s /uploads /app/public/public/uploads ; \
    # Set permissions \
    chown -R "$USER":"$USER" /app/public ; \
    chown -R "$USER":0 /app/public/var /uploads /data /config ; \
    chgrp 0 /app/public /app/public/config ; \
    chmod -R g=u /app/public/var /uploads /data /config ; \
    chmod g=u /app/public /app/public/config ; \
    chmod +x /app/public/docker/entrypoint.sh ; \
    mkdir /run/php ; \
    # Add PHP config files \
    cp /app/public/docker/php.ini /usr/local/etc/php/conf.d/php.ini

FROM node:26-bookworm AS build-node

WORKDIR /app

COPY ./assets/ ./assets
COPY --from=inventory-base /app/public/assets/js/translations /app/assets/js/translations

WORKDIR /app/assets

RUN set -eux ; \
    npm install -g corepack ; \
    corepack enable ; \
    yarn --version ; \
    yarn install ; \
    yarn build ;

FROM inventory-base AS inventory-final

COPY --from=build-node /app/public/build/ /app/public/public/build/

VOLUME /uploads

EXPOSE 80
EXPOSE 443

WORKDIR /app/public

HEALTHCHECK CMD case "$FRANKENPHP_SERVER_NAME" in :[0-9]*) PORT="${FRANKENPHP_SERVER_NAME#:}" ;; *) PORT=80 ;; esac ; curl --fail "http://localhost:$PORT/" || exit 1

ENTRYPOINT ["sh", "/app/public/docker/entrypoint.sh" ]