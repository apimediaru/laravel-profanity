#!/usr/bin/env bash
set -euo pipefail

tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp/dist"
git archive "${RELEASE_TREE:-HEAD}" | tar -xf - -C "$tmp/dist"
package=$(composer show --self --name-only)

composer create-project --no-install --no-scripts --no-interaction laravel/laravel "$tmp/app" "^${1:-13.0}"
cd "$tmp/app"
composer config repositories.release path "$tmp/dist"
COMPOSER_MIRROR_PATH_REPOS=1 composer require "$package:@dev" --update-no-dev --prefer-dist --no-interaction --no-progress

export DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array
php artisan config:cache

php -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (! $app->configurationIsCached() || ! $app->getProvider(ApiMedia\LaravelProfanity\ProfanityServiceProvider::class)) {
    throw new RuntimeException("Package discovery or config caching failed.");
}
$db = $app["db"]->connection();
$db->enableQueryLog();
$app->call(static function (ApiMedia\Profanity\Contracts\ProfanityContract $filter): void {
    if ($filter->filter("хуй.") !== "***." || ! $filter->contains("хуй.")) {
        throw new RuntimeException("Default filter is unavailable from the cached configuration.");
    }
});
if ($db->getQueryLog() !== []) {
    throw new RuntimeException("Default filter issued SQL.");
}
'

php artisan vendor:publish --tag=profanity-config
cmp "vendor/$package/config/profanity.php" config/profanity.php
php artisan vendor:publish --tag=profanity-translations
cmp "vendor/$package/lang/ru/validation.php" lang/vendor/profanity/ru/validation.php
php artisan vendor:publish --tag=profanity-migrations
php artisan migrate --force
