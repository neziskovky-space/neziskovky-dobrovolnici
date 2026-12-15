#!/usr/bin/env bash
# Write the next plugin version (header + NVMS_VERSION) and print it.
#   bin/bump-version.sh [patch|minor|major|none] [base]
# base: version to bump from (CI passes the latest tag); default = version in the file.
# Used by CI to stamp the release into the deployed files; main itself is never changed.
set -euo pipefail

FILE="$(dirname "$0")/../neziskovky-dobrovolnici.php"
PART=${1:-patch}

current=$(sed -nE 's/^ \* Version: +([0-9]+\.[0-9]+\.[0-9]+)$/\1/p' "$FILE")
[ -n "$current" ] || { echo "Version header not found" >&2; exit 1; }
base=${2:-$current}
[[ "$base" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Bad base version: $base" >&2; exit 1; }
IFS=. read -r major minor patch <<< "$base"

case "$PART" in
	major) next="$((major + 1)).0.0" ;;
	minor) next="$major.$((minor + 1)).0" ;;
	patch) next="$major.$minor.$((patch + 1))" ;;
	none)  next="$base" ;;
	*) echo "Unknown part: $PART (patch|minor|major|none)" >&2; exit 1 ;;
esac

# Portable in-place edit (GNU + BSD sed differ on -i).
tmp=$(mktemp)
sed -E "s/^( \* Version: +)$current\$/\1$next/; s/define\( 'NVMS_VERSION', '$current' \);/define( 'NVMS_VERSION', '$next' );/" "$FILE" > "$tmp"
cat "$tmp" > "$FILE" && rm -f "$tmp"

[ "$(grep -cF "'$next'" "$FILE")" = 1 ] && grep -qE "^ \* Version: +$next\$" "$FILE" || { echo "Failed to update both version spots" >&2; exit 1; }
echo "$next"
