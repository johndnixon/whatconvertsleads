#!/usr/bin/env bash
#
# Copies the phone number library (intl-tel-input) into the plugin.
#
# The copied files are committed, so a clone does not need this. Run it only if
# you change VERSION below (and commit the result):
#
#   bash bin/vendor-intl-tel-input.sh
#
# It downloads exactly that version from npm, refuses to continue unless the
# download matches the checksum npm publishes for it, and copies only the files
# the form uses into assets/vendor/intl-tel-input/. The copies are NOT edited
# or re-minified, so they can be compared with the original package.
#
# Needs: npm, tar, openssl.

set -euo pipefail

VERSION="29.5.13"
# The checksum npm publishes for this exact version. To get it for another
# version:  npm view intl-tel-input@<version> dist.integrity
INTEGRITY="sha512-fEMFwYgwmTWW2kyPclI/9z5TrCEigs7U51vWOaoU9X9DIzPVnCjdVuwmLfyUsTZz5GMhn9lVtV0ZDFToFyGVcQ=="

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEST="$ROOT/assets/vendor/intl-tel-input"

for tool in npm tar openssl; do
	command -v "$tool" >/dev/null 2>&1 || { echo "Missing tool: $tool" >&2; exit 1; }
done

WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

echo "Downloading intl-tel-input $VERSION ..."
( cd "$WORK" && npm pack "intl-tel-input@$VERSION" --silent >/dev/null )

TARBALL="$(ls "$WORK"/intl-tel-input-*.tgz)"
ACTUAL="sha512-$(openssl dgst -sha512 -binary "$TARBALL" | openssl base64 -A)"

if [ "$ACTUAL" != "$INTEGRITY" ]; then
	echo "The download does not match the expected checksum. Nothing was copied." >&2
	echo "  expected: $INTEGRITY" >&2
	echo "  actual:   $ACTUAL" >&2
	exit 1
fi
echo "Checksum matches."

mkdir -p "$WORK/unpacked"
tar -xzf "$TARBALL" -C "$WORK/unpacked"
SRC="$WORK/unpacked/package"

mkdir -p "$DEST/js" "$DEST/css" "$DEST/img"

# The form's script loads these (see LIBRARY_DIR in assets/form.js).
cp "$SRC/dist/js/intlTelInput.min.js"  "$DEST/js/"
cp "$SRC/dist/js/utils.js"             "$DEST/js/"
cp "$SRC/dist/css/intlTelInput.min.css" "$DEST/css/"
cp "$SRC/dist/img/flags.webp"          "$DEST/img/"
cp "$SRC/dist/img/flags@2x.webp"       "$DEST/img/"
cp "$SRC/LICENSE"                      "$DEST/LICENSE"

cat > "$DEST/README.txt" <<TXT
intl-tel-input $VERSION
License: MIT (see LICENSE)
Source:  https://github.com/jackocnr/intl-tel-input
Package: https://www.npmjs.com/package/intl-tel-input/v/$VERSION

These are unmodified copies of files from that npm package:
  js/intlTelInput.min.js   dist/js/intlTelInput.min.js
  js/utils.js              dist/js/utils.js   (Google libphonenumber rules, Apache-2.0, in the file header)
  css/intlTelInput.min.css dist/css/intlTelInput.min.css
  img/flags.webp           dist/img/flags.webp
  img/flags@2x.webp        dist/img/flags@2x.webp

They are loaded only when a visitor touches the phone field of the form.
To update or re-create them: bash bin/vendor-intl-tel-input.sh
TXT

echo "Done. Files are in assets/vendor/intl-tel-input/"