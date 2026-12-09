#!/bin/sh
set -e

composer install --no-interaction

input_dir="${INPUT_DIR:-storage/input}"
mkdir -p storage "$input_dir" var/cache var/log
remove-partials.sh storage
# The sample images; -n keeps an image the user replaced or added under the same name
cp -n resources/images/* "$input_dir"/
chown www-data:www-data storage "$input_dir" "$input_dir"/*
chown -R www-data:www-data var

exec docker-php-entrypoint "$@"
