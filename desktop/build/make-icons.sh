#!/usr/bin/env bash
# Rebuilds desktop/icons: the outlines of public/favicon.svg in the colours of
# public/logo/line-ledger-logo.png (both are what lineledger.ca serves), on a white
# tile. The logo is the look we want, but its icon is only 128 pixels tall. Run it on a Mac
# (needs rsvg-convert, magick and iconutil) and commit the result.
set -euo pipefail
cd "$(dirname "$0")/../.."

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# The two shapes, without the favicon's background and wrapper. The blue one gets
# the logo's two blues, and an edge to cover the dark hairline around it.
glyph=$(tr '\n' ' ' < public/favicon.svg | sed -E 's/^<svg[^>]*><rect[^>]*\/>//; s/<\/svg>[[:space:]]*$//; s/fill="#2d3e50"/fill="#2C3E50"/; s/fill="#21c6de"/fill="url(#b)" stroke="url(#b)" stroke-width="45"/')

# tile OFFSET SIZE RADIUS OUTFILE
tile() {
    local scale
    scale=$(echo "scale=6; $2 / 64" | bc)
    cat > "$4" <<SVG
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1024 1024" width="1024" height="1024">
<defs><linearGradient id="t" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#ffffff"/><stop offset="1" stop-color="#eef3f7"/></linearGradient>
<linearGradient id="b" gradientUnits="userSpaceOnUse" x1="0" y1="0" x2="10639" y2="0"><stop offset="0.5" stop-color="#00B8D4"/><stop offset="0.5" stop-color="#4DD0E1"/></linearGradient></defs>
<rect x="$1" y="$1" width="$2" height="$2" rx="$3" fill="url(#t)" stroke="#0f1b2a" stroke-opacity="0.12" stroke-width="4"/>
<g transform="translate($1 $1) scale($scale)">$glyph</g>
</svg>
SVG
}

# macOS leaves a margin around the tile; Windows and Linux fill the square.
tile 100 824 185 desktop/icons/icon-mac.svg
tile 8 1008 200 desktop/icons/icon.svg

mkdir "$work/icon.iconset"
for size in 16 32 128 256 512; do
    rsvg-convert -w $size -h $size desktop/icons/icon-mac.svg -o "$work/icon.iconset/icon_${size}x${size}.png"
    rsvg-convert -w $((size * 2)) -h $((size * 2)) desktop/icons/icon-mac.svg -o "$work/icon.iconset/icon_${size}x${size}@2x.png"
done
iconutil -c icns "$work/icon.iconset" -o desktop/icons/icon.icns

rsvg-convert -w 1024 -h 1024 desktop/icons/icon.svg -o desktop/icons/icon.png
for size in 16 24 32 48 64 128 256; do
    rsvg-convert -w $size -h $size desktop/icons/icon.svg -o "$work/$size.png"
done
magick "$work"/{16,24,32,48,64,128,256}.png desktop/icons/icon.ico
