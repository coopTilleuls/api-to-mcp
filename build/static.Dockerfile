# check=skip=InvalidDefaultArgInFrom
#syntax=docker/dockerfile:1

ARG FRANKENPHP_VERSION
ARG BUILDER_DIGEST

FROM dunglas/frankenphp:1-php8.5 AS app

ENV COMPOSER_ALLOW_SUPERUSER=1
ENV COMPOSER_MIRROR_PATH_REPOS=1

WORKDIR /app

RUN install-php-extensions @composer

COPY --link build/prepare.sh /usr/local/bin/prepare-app
COPY --link . ./

RUN --mount=type=cache,target=/root/.cache/composer prepare-app /app /app

FROM dunglas/frankenphp:static-builder-musl-${FRANKENPHP_VERSION}@${BUILDER_DIGEST} AS builder

ARG PHP_VERSION=8.5
ARG PHP_EXTENSIONS=apcu,ctype,curl,dom,fileinfo,filter,iconv,intl,mbstring,opcache,openssl,pcntl,posix,session,simplexml,tokenizer,xml,xmlreader,xmlwriter,zlib
ARG PHP_EXTENSION_LIBS=
ARG MIMALLOC=

ENV PHP_VERSION=${PHP_VERSION}
ENV PHP_EXTENSIONS=${PHP_EXTENSIONS}
ENV PHP_EXTENSION_LIBS=${PHP_EXTENSION_LIBS}
ENV MIMALLOC=${MIMALLOC}

WORKDIR /go/src/app

COPY --from=app /app dist/app

RUN --mount=type=secret,id=github_token,env=GITHUB_TOKEN,required=false EMBED=dist/app/ ./build-static.sh

RUN mkdir /out && cp dist/frankenphp-linux-* /out/api-to-mcp

FROM scratch AS binary

COPY --from=builder /out/api-to-mcp /api-to-mcp
