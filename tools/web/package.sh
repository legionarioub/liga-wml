#!/bin/sh
# The folder to copy to the server (docs/research/2026-11-08-web-gs-mvp.md, "Deploy"), from a web build's site:
#   sh tools/web/package.sh build-web-gs/site /home/claude/web-gs-dist
# No game data goes in: the player's own GS Mod folder is put on the server beside it (LEIAME.md).
set -e
SITE=${1:?site folder}
DIST=${2:?dist folder}
HERE=$(cd "$(dirname "$0")" && pwd)
rm -rf "$DIST"
mkdir -p "$DIST/cm0102" "$DIST/ferramentas" "$DIST/relay" "$DIST/apache"
cp "$SITE/index.html" "$SITE/cm0102.js" "$SITE/cm0102.wasm" "$DIST/cm0102/"
gzip -9 -k -c "$SITE/cm0102.wasm" > "$DIST/cm0102/cm0102.wasm.gz"
cp "$HERE/apache/.htaccess" "$DIST/cm0102/.htaccess"
cp "$HERE/apache/game.htaccess" "$HERE/make_manifest.py" "$HERE/make_manifest.ps1" "$HERE/dist/make_manifest.bat" "$DIST/ferramentas/"
cp "$HERE/relay/game-relay.js" "$HERE/dist/start-relay.bat" "$DIST/relay/"
cp "$HERE/apache/httpd-cm0102.conf" "$DIST/apache/"
cp "$HERE/dist/LEIAME.md" "$DIST/LEIAME.md"
# Windows line ends for the text files a Windows user opens or runs.
for f in "$DIST/LEIAME.md" "$DIST/apache/httpd-cm0102.conf" "$DIST/cm0102/.htaccess" "$DIST/ferramentas/game.htaccess" \
         "$DIST/ferramentas/make_manifest.ps1"; do
    sed -i 's/\r$//; s/$/\r/' "$f"
done
( cd "$DIST" && find . -type f | sort | xargs ls -la )
