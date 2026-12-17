#!/usr/bin/env bash
#
# Builds the installable plugin zip: build/watchtower-apm-<version>.zip, holding a single
# watchtower-apm/ folder with only the files that ship (everything not listed in .distignore).
#
# Usage: bin/build-zip.sh [output-dir]

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
out="${1:-$root/build}"
slug="watchtower-apm"

version="$(sed -n -E "s/^define\('WATCHTOWER_APM_VERSION', '([^']+)'\);/\1/p" "$root/$slug.php")"

if [[ -z "$version" ]]; then
    echo "Could not read WATCHTOWER_APM_VERSION from $slug.php" >&2
    exit 1
fi

header="$(sed -n -E 's/^ \* Version: +(.+)$/\1/p' "$root/$slug.php")"
stable="$(sed -n -E 's/^Stable tag: +(.+)$/\1/p' "$root/readme.txt")"

if [[ "$header" != "$version" || "$stable" != "$version" ]]; then
    echo "Version mismatch: constant $version, plugin header '$header', readme.txt Stable tag '$stable'" >&2
    exit 1
fi

for tool in rsync zip; do
    command -v "$tool" >/dev/null || { echo "$tool is required" >&2; exit 1; }
done

stage="$(mktemp -d)"
trap 'rm -rf "$stage"' EXIT

rsync -a --exclude-from="$root/.distignore" "$root/" "$stage/$slug/"

mkdir -p "$out"
out="$(cd "$out" && pwd)"
zip_path="$out/$slug-$version.zip"
rm -f "$zip_path"

(cd "$stage" && zip -q -r -X "$zip_path" "$slug")

echo "$zip_path"
