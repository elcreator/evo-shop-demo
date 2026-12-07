#!/usr/bin/env bash
# Relative links in Markdown files point at files or folders that exist.
#   .github/scripts/check-links.sh README.md docs
set -euo pipefail

broken=0
while IFS= read -r file; do
    dir="$(dirname "$file")"
    while IFS= read -r target; do
        target="${target%%#*}"
        [ -n "$target" ] || continue
        if [ ! -e "$dir/$target" ]; then
            echo "$file: broken link to $target"
            broken=$((broken + 1))
        fi
    done < <(grep -oE '\]\([^)[:space:]]+' "$file" | sed 's/^](//' | grep -vE '^(https?:|mailto:|#)' || true)
done < <(find "$@" -name '*.md' -type f)

[ "$broken" -eq 0 ] || { echo "$broken broken link(s)"; exit 1; }
echo "all relative links resolve"
