#!/bin/bash

set -eu

mkdir -p var/config

cp -r .github/ci/files/config/. config
mkdir -p config/local/
cp -r .github/ci/files/templates/. templates
cp -r .github/ci/files/translations/. translations
cp -r .github/ci/files/bin/console bin/console
cp -r .github/ci/files/src/. src
cp -r .github/ci/files/public/. public
cp .github/ci/files/.env ./

# The test configuration pins the database server version for the jobs which have no database at all (static analysis),
# because DBAL would have to connect to pick its platform. A pinned value cannot be right for every database of the
# matrix: '10.11' is a MySQL version to DBAL, so a MariaDB server gets the MySQL platform, whose table options query
# does not find the default collation of MariaDB >= 11.4 (utf8mb4_uca1400_ai_ci) and fails. With a database at hand
# DBAL detects the platform of the server itself.
if [ -n "${PIMCORE_TEST_DB_DSN:-}" ]; then
    sed -i "/^ *server_version: '10.11'$/d" config/packages/test/config.yaml
    if grep -q "server_version" config/packages/test/config.yaml; then
        echo "The server_version pin of the test configuration was not removed" >&2
        exit 1
    fi
fi

if [ ${PIMCORE_STORAGE:-local} = "minio" ]; then
    cp .github/ci/files/minio-flysystem.yaml config/local/
    composer require -n --no-update league/flysystem-aws-s3-v3
fi
