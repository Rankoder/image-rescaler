#!/bin/sh
set -e

# A failure here must not keep the container from starting
bin/console app:storage:remove-partials || echo "Warning: the partial files could not be removed" >&2

exec docker-php-entrypoint "$@"
