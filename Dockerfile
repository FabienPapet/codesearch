# syntax=docker/dockerfile:1

########## Stage 1 : binaries Zoekt (go) ##########
FROM golang:1.26 AS zoekt
WORKDIR /src
RUN git clone --depth=1 https://github.com/sourcegraph/zoekt .
RUN go build -trimpath -ldflags="-s -w" -o /out/zoekt-webserver ./cmd/zoekt-webserver && \
    go build -trimpath -ldflags="-s -w" -o /out/zoekt-git-index ./cmd/zoekt-git-index

########## Stage 2 : dépendances PHP ##########
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock symfony.lock ./
RUN composer install --no-dev --no-scripts --no-progress --prefer-dist --no-interaction

########## Stage 3 : runtime ##########
FROM php:8.6-cli
ARG APP_ENV=prod
ENV APP_ENV=${APP_ENV} \
    APP_DEBUG=0

# git (clonage des dépôts) + universal-ctags (symboles sym:) + curl (diagnostics)
RUN apt-get update && \
    apt-get install -y --no-install-recommends git ca-certificates curl universal-ctags && \
    rm -rf /var/lib/apt/lists/*

COPY --from=zoekt /out/zoekt-webserver /out/zoekt-git-index /usr/local/bin/
COPY --from=vendor /usr/bin/composer /usr/bin/composer

COPY . /app
WORKDIR /app

# APP_SECRET n'est qu'un placeholder de build (le vrai vient de l'env au runtime) :
# il sert uniquement à préchauffer le cache prod pendant le build.
RUN composer dump-autoload --no-dev --optimize --no-interaction && \
    APP_SECRET=build-placeholder php bin/console cache:warmup --env=prod --no-interaction || true

VOLUME /app/data
EXPOSE 8080 6070

ENTRYPOINT ["/app/docker/entrypoint.sh"]
