#!/bin/sh
set -e

remove-partials.sh storage

exec docker-php-entrypoint "$@"
