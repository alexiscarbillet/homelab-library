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
    # Clean up \
    apt-get purge -y git gnupg2 unzip ; \
    apt-get autoremove -y ; \
    apt-get clean ; \
    rm -rf /var/lib/apt/lists/* ; \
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
    # The base image grants cap_net_bind_service to frankenphp; the homelab pod \
    # drops every capability (it listens on 8080), and exec of a binary asking \
    # for a capability outside the bounding set fails with EPERM. \
    setcap -r /usr/local/bin/frankenphp ; \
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

HEALTHCHECK CMD curl --fail http://localhost:80/ || exit 1

ENTRYPOINT ["sh", "/app/public/docker/entrypoint.sh" ]