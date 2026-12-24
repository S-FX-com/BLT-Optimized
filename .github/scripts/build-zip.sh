#!/usr/bin/env bash
#
# Build the installable plugin zip: blt-optimized-<version>.zip, containing a
# single blt-optimized/ folder.
#
# Usage: .github/scripts/build-zip.sh <version> [output-dir]
#
# Run from the repository root. Leaves the working tree untouched: everything
# is assembled under build/ (ignored by git).

set -euo pipefail

version="${1:?usage: build-zip.sh <version> [output-dir]}"
out_dir="${2:-.}"

if ! [[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
	echo "build-zip: '$version' is not an x.y.z version." >&2
	exit 1
fi

root="$(pwd)"
work="$root/build"
stage="$work/blt-optimized"
rm -rf "$work"
mkdir -p "$stage" "$out_dir"
out_dir="$(cd "$out_dir" && pwd)"

# 1. The plugin's files, minus everything in .distignore. The update checker
#    is committed under plugin-update-checker/ and ships as part of the plugin.
rsync -a --exclude-from="$root/.distignore" "$root/" "$stage/"

# 2. Refuse to ship a zip that could not update itself or that disagrees with
#    the version being released.
fail() {
	echo "build-zip: $1" >&2
	exit 1
}

[ -f "$stage/plugin-update-checker/plugin-update-checker.php" ] || fail "the update checker is missing from the build."
[ -f "$stage/blt-optimized.php" ] || fail "blt-optimized.php is missing from the build."
[ -f "$stage/uninstall.php" ] || fail "uninstall.php is missing from the build."
[ -f "$stage/readme.txt" ] || fail "readme.txt is missing from the build."

grep -qE "^ \* Version:\s+${version//./\\.}\s*$" "$stage/blt-optimized.php" || fail "the Version header is not ${version}."
grep -qF "define( 'BLT_OPTIMIZED_VERSION', '${version}' );" "$stage/blt-optimized.php" || fail "BLT_OPTIMIZED_VERSION is not ${version}."
grep -qE "^Stable tag: ${version//./\\.}\s*$" "$stage/readme.txt" || fail "the Stable tag is not ${version}."

for leaked in worker blt-family-smoke.php .github .git tests DESIGN.md README.md; do
	[ ! -e "$stage/$leaked" ] || fail "'$leaked' must not ship in the plugin zip."
done

# Every PHP file that ships must parse.
while IFS= read -r -d '' file; do
	php -l "$file" >/dev/null || fail "syntax error in ${file#"$stage/"}."
done < <(find "$stage" -name '*.php' -print0)

# 3. Zip it.
zip_name="blt-optimized-${version}.zip"
rm -f "$out_dir/$zip_name"
(cd "$work" && zip -qr "$out_dir/$zip_name" blt-optimized)

echo "Built $out_dir/$zip_name ($(du -h "$out_dir/$zip_name" | cut -f1))"
