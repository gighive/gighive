#!/bin/sh
set -eu

# The checked-in Swagger PHP 5 already uses classic generation.
# Swagger PHP 7 needs classic mode to retain unreferenced schemas.
if vendor/bin/openapi --help 2>&1 | grep -q -- '--mode'; then
    set -- --mode classic "$@"
fi

exec vendor/bin/openapi src/ --version 3.0.0 --output docs/openapi.yaml \
    --format yaml --exclude src/Services/UploadTokenValidator.php "$@"
