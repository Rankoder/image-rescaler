#!/bin/sh
set -e

composer install --no-interaction

input_dir="${INPUT_DIR:-storage/input}"
mkdir -p storage "$input_dir" var/cache var/log
# Orphans of a killed process; a failure here must not keep the container from starting
bin/console app:storage:remove-partials || echo "Warning: the partial files could not be removed" >&2
# The sample images; -n keeps an image the user replaced or added under the same name
cp -n resources/images/* "$input_dir"/
chown www-data:www-data storage "$input_dir" "$input_dir"/*
chown -R www-data:www-data var

exec docker-php-entrypoint "$@"
