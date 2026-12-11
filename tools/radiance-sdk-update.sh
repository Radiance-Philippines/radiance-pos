#!/usr/bin/env bash
# Copies the PHP part of the Radiance SDK at a release tag into core/lib/radiance-sdk (this app has no Composer).
# Usage: tools/radiance-sdk-update.sh v0.2.0    Then run the tests on ribs02 and commit core/lib/radiance-sdk.
set -euo pipefail
tag="${1:?usage: $0 <tag, e.g. v0.2.0>}"
[[ "$tag" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "not a release tag: $tag" >&2; exit 2; }
root="$(cd "$(dirname "$0")/.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT
git -c advice.detachedHead=false clone -q --depth 1 --branch "$tag" https://github.com/Radiance-Philippines/radiance-sdk.git "$tmp/sdk"
dest="$root/core/lib/radiance-sdk"
rm -rf "$dest/src"
cp -r "$tmp/sdk/php/src" "$dest/src"
rm -rf "$dest/src/Id/Laravel"
cp "$tmp/sdk/LICENSE-MIT" "$dest/LICENSE"
printf '%s %s\n' "${tag#v}" "$(git -C "$tmp/sdk" rev-parse --short HEAD)" > "$dest/VERSION"
echo "core/lib/radiance-sdk is now $(cat "$dest/VERSION")"
