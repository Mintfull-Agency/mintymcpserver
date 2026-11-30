#!/usr/bin/env bash
# Builds the distributable zip (back-office upload) from the current git HEAD.
# vendor/ is committed with production dependencies only (composer build-vendor),
# so the archive is the committed tree minus the export-ignore entries.
#
# Output: dist/mintymcpserver-${VERSION}.zip, with a single mintymcpserver/ folder at the root.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "${ROOT}"

if [ -n "$(git status --porcelain)" ]; then
    echo "✗ Working tree is dirty. Commit (or stash) before building." >&2
    git status --short >&2
    exit 1
fi

VERSION=$(grep -oE "this->version = '[^']+'" mintymcpserver.php | head -1 | sed "s/.*'\([^']*\)'/\1/")
mkdir -p dist
OUTPUT="${ROOT}/dist/mintymcpserver-${VERSION}.zip"
rm -f "${OUTPUT}"
git archive --format=zip --prefix=mintymcpserver/ HEAD -o "${OUTPUT}"

echo "✓ Built ${OUTPUT} ($(du -h "${OUTPUT}" | cut -f1), commit $(git rev-parse --short HEAD))"
