#!/usr/bin/env bash
# Bump the plugin version (header + NVMS_VERSION) and print the new one.
#   bin/bump-version.sh [patch|minor|major]   (default: patch)
set -euo pipefail

FILE="$(dirname "$0")/../neziskovky-dobrovolnici.php"
PART=${1:-patch}

current=$(sed -nE 's/^ \* Version: +([0-9]+\.[0-9]+\.[0-9]+)$/\1/p' "$FILE")
[ -n "$current" ] || { echo "Version header not found" >&2; exit 1; }
IFS=. read -r major minor patch <<< "$current"

case "$PART" in
	major) next="$((major + 1)).0.0" ;;
	minor) next="$major.$((minor + 1)).0" ;;
	patch) next="$major.$minor.$((patch + 1))" ;;
	*) echo "Unknown part: $PART (patch|minor|major)" >&2; exit 1 ;;
esac

# Portable in-place edit (GNU + BSD sed differ on -i).
tmp=$(mktemp)
sed -E "s/^( \* Version: +)$current\$/\1$next/; s/define\( 'NVMS_VERSION', '$current' \);/define( 'NVMS_VERSION', '$next' );/" "$FILE" > "$tmp"
cat "$tmp" > "$FILE" && rm -f "$tmp"

[ "$(grep -c "$next" "$FILE")" = 2 ] || { echo "Failed to update both version spots" >&2; exit 1; }
echo "$next"
