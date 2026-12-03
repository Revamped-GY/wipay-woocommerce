#!/usr/bin/env bash
# Checks the plugin and builds the release files in build/.
set -euo pipefail
cd "$(dirname "$0")/.."

slug=revamped-wipay-woocommerce
version=$(sed -nE 's/^ \* Version:[[:space:]]*//p' "$slug.php")
constant=$(sed -nE "s/.*define\('RGY_WIPAY_WC_VERSION', '([^']+)'.*/\1/p" "$slug.php")
stable=$(sed -nE 's/^Stable tag:[[:space:]]*//p' readme.txt)

[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Version '$version' is not X.Y.Z." >&2; exit 1; }
[[ "$version" == "$constant" && "$version" == "$stable" ]] || { echo "Header $version, constant $constant and Stable tag $stable differ." >&2; exit 1; }
grep -qF "## [$version]" CHANGELOG.md || { echo "CHANGELOG.md has no entry for $version." >&2; exit 1; }
grep -qF "= $version =" readme.txt || { echo "readme.txt has no changelog entry for $version." >&2; exit 1; }

find . -name '*.php' -not -path './build/*' -print0 | xargs -0 -n1 php -l >/dev/null
if command -v node >/dev/null; then
    for script in assets/js/*.js assets/admin/*.js; do node --check "$script"; done
fi
for test in tests/run-*.php; do php "$test"; done

rm -rf build
mkdir -p "build/$slug"
cp -R "$slug.php" uninstall.php readme.txt LICENSE includes assets languages "build/$slug/"
chmod -R u=rwX,go=rX "build/$slug"

zip_name="$slug-v$version.zip"
(
    cd build
    zip -qrX "$zip_name" "$slug"
    sha256sum "$zip_name" > "$zip_name.sha256"
    # The fixed name keeps releases/latest/download/revamped-wipay-woocommerce.zip working.
    cp "$zip_name" "$slug.zip"
    rm -r "$slug"
)

awk -v heading="## [$version]" '
    index($0, heading) == 1 { found = 1; next }
    found && /^## \[/ { exit }
    found { print }
' CHANGELOG.md | sed '/./,$!d' > build/release-notes.md

echo "Built build/$zip_name"
