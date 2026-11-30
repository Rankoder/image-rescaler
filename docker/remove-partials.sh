#!/bin/sh
set -eu

dir="${1:?Usage: remove-partials.sh <directory>}"
[ -d "$dir" ] || exit 0

# Orphaned partial files left if a process or container was killed mid-copy
find "$dir" -maxdepth 2 -type f -name '.[0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f]-*' -delete
