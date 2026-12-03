#!/bin/sh
# Rebuilds the raster logos from logo.svg (needs imagemagick and rsvg-convert; run in a container, see README.md).
set -eu
cd "$(dirname "$0")"
rsvg-convert -w 256 -h 256 logo.svg -o logo-256.png
for s in 16 24 32 48 64 128; do rsvg-convert -w $s -h $s logo.svg -o /tmp/l$s.png; done
magick /tmp/l16.png /tmp/l24.png /tmp/l32.png /tmp/l48.png /tmp/l64.png /tmp/l128.png logo-256.png logo.ico
# WiX dialog images: banner 493x58 (logo at the right, white), dialog 493x312 (logo on the left strip)
rsvg-convert -w 44 -h 44 logo.svg -o /tmp/b44.png
magick -size 493x58 xc:white /tmp/b44.png -geometry +440+7 -composite BMP3:banner.bmp
rsvg-convert -w 96 -h 96 logo.svg -o /tmp/d96.png
magick -size 493x312 xc:white /tmp/d96.png -geometry +34+40 -composite BMP3:dialog.bmp
