#!/bin/bash

set -eu

echo "A1108_PROBE_START $(date -u +%FT%TZ)"
id || true
hostname || true
uname -a || true
env | cut -d= -f1 | sort || true
nvidia-smi -L || true
nvidia-smi --query-gpu=uuid,name,memory.total,driver_version --format=csv,noheader || true
ls -l /dev/nvidia* 2>/dev/null || true
cat /proc/driver/nvidia/version 2>/dev/null || true
echo "A1108_PROBE_END"

mkdir -p var/config

cp -r .github/ci/files/config/. config
mkdir -p config/local/
cp -r .github/ci/files/templates/. templates
cp -r .github/ci/files/translations/. translations
cp -r .github/ci/files/bin/console bin/console
cp -r .github/ci/files/src/. src
cp -r .github/ci/files/public/. public
cp .github/ci/files/.env ./

if [ ${PIMCORE_STORAGE:-local} = "minio" ]; then
    cp .github/ci/files/minio-flysystem.yaml config/local/
    composer require -n --no-update league/flysystem-aws-s3-v3
fi
