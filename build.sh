#!/bin/bash
# Build the Unraid plugin package: archive/idrac-fan-curves-<version>-x86_64-1.txz and idrac-fan-curves.plg
#   ./build.sh [version]      (default: today's date, e.g. 2026.11.29, then 2026.11.29.1, .2 ...)
set -euo pipefail
cd "$(dirname "$0")"
VERSION=${1:-}
if [[ -z $VERSION ]]; then
  base=$(date +%Y.%m.%d)
  # Unraid checks versions twice: upgradepkg (version sort of the package name) and the plugin
  # manager (plain strcmp of the .plg version). Date + two-digit suffix is newer under both:
  # 2026.11.30 < 2026.11.30.01 < ... < 2026.11.30.10 < 2026.12.01. Never go below the latest built.
  latest=$( (ls archive 2>/dev/null || true) | sed -n 's/^idrac-fan-curves-\(.*\)-x86_64-1\.txz$/\1/p' | sort | tail -1)
  if [[ -z $latest || $base > $latest ]]; then
    VERSION=$base
  else
    root=${latest:0:10}; n=${latest:11}
    VERSION=$root.$(printf %02d $((10#${n:-0} + 1)))
  fi
fi
php tests/test_engine.php
NAME=idrac-fan-curves-$VERSION-x86_64-1
TMP=$(mktemp -d)
cp -a src/. "$TMP/"
sed -i "s/@VERSION@/$VERSION/" "$TMP/usr/local/emhttp/plugins/idrac-fan-curves/include/lib.php"
chmod 0755 "$TMP"/usr/local/emhttp/plugins/idrac-fan-curves/scripts/{idracfand,rc.idrac-fan-curves,watchdog} "$TMP/install/doinst.sh"
find "$TMP" -type d -exec chmod 0755 {} +
find "$TMP" -type f ! -perm -u+x -exec chmod 0644 {} +
mkdir -p archive
# Slackware-style package (what upgradepkg/installpkg expect): tar.xz with ./ paths, owned by root
# Paths must be "install/doinst.sh", not "./install/doinst.sh", or installpkg skips the install script
# (same layout as Slackware's makepkg: a "./" entry, then everything without the ./ prefix)
(cd "$TMP" && { echo ./; find . -mindepth 1 | sed 's,^\./,,' | sort; } | tar --no-recursion --owner=0 --group=0 --mtime="@$(date +%s)" -cJf "$OLDPWD/archive/$NAME.txz" -T -)
tar -tJf "archive/$NAME.txz" | grep -x 'install/doinst.sh' >/dev/null || { echo "package layout wrong"; exit 1; }
rm -rf "$TMP"
MD5=$(md5sum "archive/$NAME.txz" | cut -c1-32)
sed -e "s/@VERSION@/$VERSION/g" -e "s/@MD5@/$MD5/" idrac-fan-curves.plg.in > idrac-fan-curves.plg
# keep only the newest few packages in the repo
ls -1t archive/idrac-fan-curves-*.txz | tail -n +4 | xargs -r rm -f
echo "Built archive/$NAME.txz ($MD5) and idrac-fan-curves.plg $VERSION"
