#!/bin/sh
set -eu

# The checked-in Swagger PHP 5 already uses classic generation.
# Swagger PHP 7 needs classic mode to retain unreferenced schemas.
swagger_major=$(php -r 'require "vendor/autoload.php"; echo (int) Composer\InstalledVersions::getVersion("zircote/swagger-php");')
if [ "$swagger_major" -eq 7 ]; then
    set -- --mode classic "$@"
fi

exec vendor/bin/openapi src/ --version 3.0.0 --output docs/openapi.yaml \
    --format yaml --exclude src/Services/UploadTokenValidator.php "$@"
