#!/usr/bin/env bash
#
# Sets the plugin version everywhere it appears: the plugin header and the WATCHTOWER_APM_VERSION
# constant in watchtower-apm.php, and the Stable tag in readme.txt.
#
# Usage: bin/set-version.sh 1.2.3

set -euo pipefail

version="${1:-}"

if [[ ! "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]]; then
    echo "Usage: $0 X.Y.Z[-prerelease]" >&2
    exit 1
fi

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
main="$root/watchtower-apm.php"
readme="$root/readme.txt"

# Portable in-place edit (GNU and BSD sed differ on -i).
edit() {
    local file="$1" expression="$2" tmp
    tmp="$(mktemp)"
    sed -E "$expression" "$file" > "$tmp"
    cat "$tmp" > "$file"
    rm -f "$tmp"
}

edit "$main" "s/^( \* Version: +).+$/\1$version/"
edit "$main" "s/^define\('WATCHTOWER_APM_VERSION', '[^']+'\);/define('WATCHTOWER_APM_VERSION', '$version');/"
edit "$readme" "s/^(Stable tag: +).+$/\1$version/"

grep -q "^ \* Version: *$version\$" "$main" || { echo "Plugin header not updated" >&2; exit 1; }
grep -q "^define('WATCHTOWER_APM_VERSION', '$version');" "$main" || { echo "Version constant not updated" >&2; exit 1; }
grep -q "^Stable tag: $version\$" "$readme" || { echo "Stable tag not updated" >&2; exit 1; }
