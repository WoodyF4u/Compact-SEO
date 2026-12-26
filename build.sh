#!/usr/bin/env bash
# Builds the installable Joomla package: dist/pkg_compactseo-<version>.zip
# Usage: ./build.sh 0.1.0   (without an argument the version in pkg_compactseo.xml is used)
set -euo pipefail

ROOT="$(cd "$(dirname "$0")" && pwd)"
VERSION="${1:-$(sed -n 's:.*<version>\(.*\)</version>.*:\1:p' "$ROOT/pkg_compactseo.xml" | head -1)}"
VERSION="${VERSION#v}"
DATE="$(date -u +%Y-%m-%d)"

if ! [[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+([.-][0-9A-Za-z.-]+)?$ ]]; then
  echo "Invalid version: $VERSION (use e.g. 0.1.0 or v0.1.0)" >&2
  exit 1
fi

BUILD="$(mktemp -d)"
trap 'rm -rf "$BUILD"' EXIT
mkdir -p "$BUILD/packages" "$ROOT/dist"

cp -R "$ROOT/com_compactseo" "$ROOT/plg_system_compactseo" "$ROOT/plg_task_compactseo" "$ROOT/plg_quickicon_compactseo" "$ROOT/plg_editors-xtd_compactseo" "$BUILD/"
cp "$ROOT/pkg_compactseo.xml" "$ROOT/pkg_script.php" "$BUILD/"

# One version everywhere: the manifests, and the asset file (cache-busting of CSS/JS).
for manifest in "$BUILD/pkg_compactseo.xml" "$BUILD/com_compactseo/compactseo.xml" \
                "$BUILD/plg_system_compactseo/compactseo.xml" "$BUILD/plg_task_compactseo/compactseo.xml" \
                "$BUILD/plg_quickicon_compactseo/compactseo.xml" "$BUILD/plg_editors-xtd_compactseo/compactseo.xml"; do
  sed -i.bak -e "s:<version>[^<]*</version>:<version>$VERSION</version>:" \
             -e "s:<creationDate>[^<]*</creationDate>:<creationDate>$DATE</creationDate>:" "$manifest"
  rm -f "$manifest.bak"
done
sed -i.bak -e "s#\"version\": \"[^\"]*\"#\"version\": \"$VERSION\"#" "$BUILD/com_compactseo/media/joomla.asset.json"
rm -f "$BUILD/com_compactseo/media/joomla.asset.json.bak"

(cd "$BUILD/com_compactseo" && zip -qrX "$BUILD/packages/com_compactseo.zip" compactseo.xml script.php administrator site media)
(cd "$BUILD/plg_system_compactseo" && zip -qrX "$BUILD/packages/plg_system_compactseo.zip" .)
(cd "$BUILD/plg_task_compactseo" && zip -qrX "$BUILD/packages/plg_task_compactseo.zip" .)
(cd "$BUILD/plg_quickicon_compactseo" && zip -qrX "$BUILD/packages/plg_quickicon_compactseo.zip" .)
(cd "$BUILD/plg_editors-xtd_compactseo" && zip -qrX "$BUILD/packages/plg_editors-xtd_compactseo.zip" .)

OUT="$ROOT/dist/pkg_compactseo-$VERSION.zip"
rm -f "$OUT"
(cd "$BUILD" && zip -qrX "$OUT" pkg_compactseo.xml pkg_script.php packages)

# Update information for Joomla's update system (and site monitors). The package manifest points to
# https://github.com/<owner>/<repo>/releases/latest/download/updates.xml, so this file is attached to every release.
REPO="${GITHUB_REPOSITORY:-WoodyF4u/Compact-SEO}"
TAG="${RELEASE_TAG:-v$VERSION}"
SHA512="$(sha512sum "$OUT" | cut -d' ' -f1)"
cat > "$ROOT/dist/updates.xml" <<XML
<?xml version="1.0" encoding="utf-8"?>
<updates>
	<update>
		<name>Compact SEO</name>
		<description>Compact SEO $VERSION</description>
		<element>pkg_compactseo</element>
		<type>package</type>
		<client>site</client>
		<version>$VERSION</version>
		<infourl title="Compact SEO $VERSION">https://github.com/$REPO/releases/tag/$TAG</infourl>
		<downloads>
			<downloadurl type="full" format="zip">https://github.com/$REPO/releases/download/$TAG/pkg_compactseo-$VERSION.zip</downloadurl>
		</downloads>
		<sha512>$SHA512</sha512>
		<maintainer>Wouter (Woody F4u)</maintainer>
		<maintainerurl>https://github.com/$REPO</maintainerurl>
		<targetplatform name="joomla" version="(5|6)\..*"/>
		<php_minimum>8.1</php_minimum>
	</update>
</updates>
XML

echo "Built $OUT and dist/updates.xml"
