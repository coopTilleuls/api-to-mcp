#!/bin/sh
# Usage: prepare.sh <source dir> <destination dir>
# Turns the source tree into the production application embedded in the static binary.
# With the same source and destination the tree is prepared in place (the Docker context is already filtered by .dockerignore).
set -eu

src=$(cd "$1" && pwd)
mkdir -p "$2"
dest=$(cd "$2" && pwd)

if [ "$src" != "$dest" ]; then
	rsync -a --exclude=.git --exclude=build/ --exclude=dist/ --exclude-from="$src/.dockerignore" "$src/" "$dest/"
fi

cd "$dest"
export APP_ENV=prod APP_DEBUG=0 COMPOSER_ALLOW_SUPERUSER=1 COMPOSER_MIRROR_PATH_REPOS=1

mkdir -p var/cache var/log var/share
composer install --prefer-dist --no-dev --no-progress --no-scripts --optimize-autoloader --classmap-authoritative
composer dump-env prod
composer run-script --no-dev post-install-cmd

find vendor -type d \( -name Tests -o -name tests -o -name docs \) -prune -exec rm -rf {} +
find vendor -type f \( -name '*.md' -o -name 'phpunit.xml*' \) -delete

# The embedded app is extracted to a path unknown at build time: nothing may be warmed here
rm -rf var/cache/* var/log/* var/share/*

# A Caddyfile at the root of the embedded app is what `php-server` serves (its flags are then ignored)
cp frankenphp/Caddyfile.static Caddyfile
rm -rf frankenphp build
