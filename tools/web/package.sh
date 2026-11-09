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
# Cliente da liga: a mesma página com a barra da liga (site/liga-client.js).
cp "$HERE/site/liga-client.js" "$DIST/cm0102/"
sed -e 's#<title>[^<]*</title>#<title>CM 01/02 · Liga</title>#' -e 's#</body>#<script src="liga-client.js"></script>\n</body>#' \
    "$DIST/cm0102/index.html" > "$DIST/cm0102/liga.html"
# Site da liga (PHP), sem config.php nem banco local.
mkdir -p "$DIST/liga"
( cd "$HERE/liga" && tar cf - --exclude=config.php --exclude='*.sqlite*' --exclude='uploads/shots' --exclude='uploads/var' --exclude='uploads/logos' . ) | ( cd "$DIST/liga" && tar xf - )
cp "$HERE/dist/LEIAME.md" "$DIST/LEIAME.md"
# Windows line ends for the text files a Windows user opens or runs.
cp "$HERE/dist/LEIAME-LIGA.md" "$DIST/LEIAME-LIGA.md"
# O mediador da liga (o exe vem do build -DRECOMP_PURE=ON -DRECOMP_LIGA=ON, à parte).
mkdir -p "$DIST/mediador"
cp "$HERE/mediador/mediador.js" "$HERE/mediador/mediador.sample.json" "$HERE/mediador/start-mediador.bat" "$DIST/mediador/"
cp "$HERE/dist/LEIAME-MEDIADOR.md" "$DIST/LEIAME-MEDIADOR.md"
for f in "$DIST/LEIAME.md" "$DIST/LEIAME-LIGA.md" "$DIST/LEIAME-MEDIADOR.md" "$DIST/liga/config.sample.php" "$DIST/apache/httpd-cm0102.conf" "$DIST/cm0102/.htaccess" "$DIST/ferramentas/game.htaccess" \
         "$DIST/ferramentas/make_manifest.ps1"; do
    sed -i 's/\r$//; s/$/\r/' "$f"
done
( cd "$DIST" && find . -type f | sort | xargs ls -la )
