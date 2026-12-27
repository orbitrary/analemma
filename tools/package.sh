#!/bin/sh
# Build the upload ZIP from the release tree, excluding local settings, accounts and caches.
set -eu
cd "$(dirname "$0")/.."
project=$PWD
build=$(mktemp -d)
trap 'rm -rf "$build"' EXIT
mkdir -p dist "$build/app"
tree=$(git rev-parse --verify "${1:-HEAD}^{tree}")
git archive --format=tar "$tree" .htaccess composer.json composer.lock LICENSE mail-template.html.sample \
    bin/bootstrap.php bin/console assets config public src templates translations > "$build/source.tar"
cd "$build/app"
tar -xf "$build/source.tar"
printf 'APP_ENV=prod\nAPP_DEBUG=0\n' > .env
mkdir -p var

# The same Composer release builds the package and handles last-resort recovery.
composer_sha=564e8ef1c09f08d3e3244b652e61379ee5153a8ea014debce0490ac9f81ec8de
if [ -n "${COMPOSER_PHAR:-}" ]; then
    cp "$COMPOSER_PHAR" bin/composer
else
    curl -fsSL --retry 2 -o bin/composer https://getcomposer.org/download/2.11.4/composer.phar
fi
php -r 'exit(hash_file("sha256", "bin/composer") === $argv[1] ? 0 : 1);' "$composer_sha"
chmod 755 bin/composer
php bin/composer install --no-dev --no-interaction --no-progress --prefer-dist --optimize-autoloader --no-scripts
(cd vendor && zip -qr ../bin/vendor.zip .)
php -r '
$manifest = ["build" => $argv[1]];
$files = [
    "composer.json", "composer.lock", "bin/composer", "bin/vendor.zip",
    "vendor/autoload.php", "vendor/autoload_runtime.php", "vendor/composer/ClassLoader.php",
    "vendor/composer/autoload_real.php", "vendor/composer/autoload_static.php", "vendor/composer/platform_check.php",
    "vendor/symfony/runtime/SymfonyRuntime.php", "vendor/symfony/http-kernel/Kernel.php",
];
foreach (require "vendor/composer/autoload_files.php" as $path) {
    $files[] = substr($path, strlen(getcwd()) + 1);
}
foreach ($files as $file) {
    $manifest[$file] = hash_file("sha256", $file) ?: throw new RuntimeException("Missing $file");
}
file_put_contents("bin/release.json", json_encode($manifest, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
' "$tree"
zip -qr "$build/analemma.zip" .
mv "$build/analemma.zip" "$project/dist/analemma.zip"
