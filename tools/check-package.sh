#!/bin/sh
# Exercise both recovery paths in a disposable copy. The final install needs network access.
set -eu
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
unzip -q "${1:-dist/analemma.zip}" -d "$work/app"
cd "$work/app"
test -f .htaccess
test -f public/.htaccess
test -x bin/composer
test ! -e vendor/bin/phpunit
test ! -e .env.local
test ! -e var/storage
grep -qx 'APP_ENV=prod' .env
grep -qx 'APP_DEBUG=0' .env

export ANALEMMA_RESVG_BINARY=gd
offline() {
    php -d disable_functions=proc_open bin/console analemma:setup
}

offline
cp var/storage/settings.json "$work/settings.json"
# A replacement package must ignore a stale container without losing private application state.
test -d var/cache/prod-*
printf '\n' >> bin/release.json
mv vendor "$work/initial"
offline
set -- var/cache/prod-*
test "$#" -eq 2
cmp vendor/autoload.php "$work/initial/autoload.php"
printf 'broken' > vendor/autoload_runtime.php
offline
cmp vendor/autoload_runtime.php "$work/initial/autoload_runtime.php"
test -f var/vendor-before-repair-*/autoload_runtime.php

# With neither recovery method available, fail cleanly and retain the installed tree.
printf 'corrupt backup' > bin/vendor.zip
mv vendor/symfony/deprecation-contracts/function.php "$work/function.php"
printf 'keep' > vendor/marker
if offline; then
    echo 'Unexpected success with both recovery paths disabled.' >&2
    exit 1
fi
test -f vendor/marker
mv var/repair.failed "$work/failed"
php bin/console analemma:setup
cmp vendor/symfony/deprecation-contracts/function.php "$work/function.php"
cmp var/storage/settings.json "$work/settings.json"
test ! -e vendor/marker
echo 'Upload package and both recovery methods work.'
