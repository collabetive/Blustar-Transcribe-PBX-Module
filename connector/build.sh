#!/usr/bin/env bash
set -euo pipefail

REGISTRY="collabetive-1.tail90e289.ts.net:5000"
IMAGE_NAME="blustar-transcribe-connector"
TAG="${1:-latest}"
FULL_IMAGE="${REGISTRY}/${IMAGE_NAME}:${TAG}"

cd "$(dirname "$0")"
docker build -t "${FULL_IMAGE}" .
docker push "${FULL_IMAGE}"

echo "Built and pushed ${FULL_IMAGE}"
