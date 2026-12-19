#!/usr/bin/env bash
#
# Builds the release zip: dist/whatconvertsleads-<version>.zip
#
# Run from anywhere:  bin/build.sh
#
# What it does:
#   1. Builds the React app, if there is one (package.json and src/index.js).
#   2. Copies the plugin to dist/whatconvertsleads/, leaving out everything in
#      .distignore (tests, phpunit config, dev tooling).
#   3. Installs PRODUCTION Composer packages only, inside the copy, so your
#      working vendor/ folder (with PHPUnit and friends) is never touched.
#      The plugin has none today (it loads its classes with its own small
#      autoloader), so it ships no vendor/ folder. If one is ever added, the
#      release gets vendor/ together with composer.json, which Plugin Check
#      requires next to a vendor/ folder.
#   4. Checks that nothing that should be excluded got through.
#   5. Zips it with the slug as the top-level folder.
#
# Needs: bash, rsync, zip, php (and npm if package.json exists, and composer
# if the plugin has production packages).

set -euo pipefail

SLUG="whatconvertsleads"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIST="$ROOT/dist"
STAGE="$DIST/$SLUG"

for tool in rsync zip php; do
	command -v "$tool" >/dev/null 2>&1 || { echo "Missing required tool: $tool" >&2; exit 1; }
done

VERSION="$(sed -nE 's/^[[:space:]]*\*[[:space:]]*Version:[[:space:]]*([^[:space:]]+).*/\1/p' "$ROOT/$SLUG.php" | head -n 1)"
[ -n "$VERSION" ] || { echo "Could not read the version from $SLUG.php" >&2; exit 1; }
ZIP="$DIST/$SLUG-$VERSION.zip"

echo "==> Building $SLUG $VERSION"

# 0. The form's phone field library is fetched by a script, not kept by hand.
#    Stop early (before any slow step) if it has not been fetched.
LIBRARY_JS="assets/vendor/intl-tel-input/js/intlTelInput.min.js"
if [ -f "$ROOT/assets/form.js" ] && [ ! -f "$ROOT/$LIBRARY_JS" ]; then
	echo "The phone number library is missing. Run:  bash bin/vendor-intl-tel-input.sh" >&2
	exit 1
fi

# 1. React build (skipped until the app's source exists).
if [ -f "$ROOT/package.json" ] && [ -f "$ROOT/src/index.js" ]; then
	command -v npm >/dev/null 2>&1 || { echo "package.json found but npm is not installed" >&2; exit 1; }
	echo "==> Building the React app"
	(cd "$ROOT" && npm ci && npm run build)
fi

# 2. Copy, leaving out .distignore entries. vendor/ is rebuilt below.
echo "==> Copying files"
mkdir -p "$DIST"
rm -rf "$STAGE" "$ZIP"
rsync -a --exclude-from="$ROOT/.distignore" --exclude='/vendor' "$ROOT/" "$STAGE/"

# 3. Production packages, only if there are any. "php" and "ext-*" entries are
#    requirements, not packages.
PRODUCTION_PACKAGES="$(php -r '$c = json_decode( file_get_contents( $argv[1] ), true ); $n = 0; foreach ( ( $c["require"] ?? array() ) as $name => $constraint ) { if ( "php" !== $name && 0 !== strpos( $name, "ext-" ) ) { ++$n; } } echo $n;' "$ROOT/composer.json")"
if [ "$PRODUCTION_PACKAGES" != "0" ]; then
	command -v composer >/dev/null 2>&1 || { echo "Missing required tool: composer (the plugin has production packages)" >&2; exit 1; }
	echo "==> Installing production Composer packages"
	cp "$ROOT/composer.json" "$STAGE/composer.json"
	[ -f "$ROOT/composer.lock" ] && cp "$ROOT/composer.lock" "$STAGE/composer.lock"
	(cd "$STAGE" && composer install --no-dev --optimize-autoloader --no-interaction --no-progress --quiet)
	# composer.json stays: Plugin Check warns about a vendor/ folder without it.
	rm -f "$STAGE/composer.lock"
else
	echo "==> No production Composer packages, so no vendor/ folder is shipped"
fi

# 4. Safety check: none of these may be in a release.
echo "==> Checking the build"
found="$(cd "$STAGE" && find . \( -name 'tests' -o -name 'phpunit*' -o -name 'composer.lock' -o -name '.git*' -o -name '.DS_Store' -o -name 'node_modules' \) -not -path './vendor/*' | sort)"
if [ -n "$found" ]; then
	echo "These should not be in the release:" >&2
	echo "$found" >&2
	exit 1
fi
if [ -d "$STAGE/vendor" ] && [ ! -f "$STAGE/composer.json" ]; then
	echo "vendor/ is in the release but composer.json is not (Plugin Check warns about that)" >&2
	exit 1
fi
if [ -d "$STAGE/vendor/phpunit" ] || [ -d "$STAGE/vendor/brain" ] || [ -d "$STAGE/vendor/mockery" ]; then
	echo "Dev packages found in vendor/" >&2
	exit 1
fi

# The library must have made it into the copy (it is under assets/vendor/, which
# is not the Composer vendor/ folder, and is not in .distignore).
if [ -f "$ROOT/assets/form.js" ]; then
	for file in "$LIBRARY_JS" assets/vendor/intl-tel-input/js/utils.js assets/vendor/intl-tel-input/css/intlTelInput.min.css assets/vendor/intl-tel-input/LICENSE assets/form.js assets/form.css; do
		[ -f "$STAGE/$file" ] || { echo "Missing from the release: $file" >&2; exit 1; }
	done
fi

# Plugin Check rejects scripts that carry their own copy of React's jsx-runtime,
# and WordPress before 6.6 has no script to load it from. The JSX files avoid it
# (see webpack.config.js); this catches a new JSX file that forgot to.
if grep -rl "jsx-runtime" "$STAGE/build" >/dev/null 2>&1; then
	echo "build/ mentions jsx-runtime. A JSX file is missing the classic-runtime comments (see webpack.config.js):" >&2
	grep -rl "jsx-runtime" "$STAGE/build" >&2
	exit 1
fi

# Without these, deleting the plugin would leave its data behind.
for file in uninstall.php includes/Uninstaller.php; do
	[ -f "$STAGE/$file" ] || { echo "Missing from the release: $file" >&2; exit 1; }
done

# The files behind the question on the Plugins screen.
if [ -f "$ROOT/assets/deactivate.js" ]; then
	for file in assets/deactivate.js assets/deactivate.css; do
		[ -f "$STAGE/$file" ] || { echo "Missing from the release: $file" >&2; exit 1; }
	done
fi

# The editor block's built files must be in the copy (the block does not exist without them).
if [ -f "$ROOT/src/form-block/block.json" ]; then
	for file in build/form-block/block.json build/form-block/index.js build/form-block/index.asset.php build/index.js build/index.asset.php; do
		[ -f "$STAGE/$file" ] || { echo "Missing from the release: $file" >&2; exit 1; }
	done
fi

# WordPress.org reads readme.txt. A missing one is an error; a leftover
# placeholder is only a warning, so a practice build still works.
[ -f "$STAGE/readme.txt" ] || { echo "Missing from the release: readme.txt" >&2; exit 1; }
if grep -q 'REPLACE_' "$STAGE/readme.txt"; then
	echo "WARNING: readme.txt still has a REPLACE_ placeholder (Contributors?). Fix it before submitting." >&2
fi

# 5. Zip.
(cd "$DIST" && zip -qr "$ZIP" "$SLUG")

echo "==> Done: $ZIP"
echo
(cd "$DIST" && unzip -l "$ZIP" | tail -n +4 | head -n -2 | awk '{print $4}' | sort | head -n 60)