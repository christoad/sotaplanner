#!/bin/bash
# Builds the site's Ink and wash icons (confirmed by Chris 2026-12-08) into assets/icons/ink/.
# Each icon is two white PNGs with alpha, 200 px: NAME-line.png (ink lines) and NAME-fill.png (grey wash).
# Pages color them: lines take the text color, the wash is #DEDCD1 on light pages, 16% white on dark ones.
# Icons8 sources (pack claude-hand-drawn, ids in icons8.json) come from img.icons8.com PNG previews.
# Run from the project root: bash research/icons/build_ink_icons.sh
set -e
OUT=assets/icons/ink
TMP=$(mktemp -d)
L='(0.3*r(X,Y)+0.59*g(X,Y)+0.11*b(X,Y))'
split() {  # $1 = color PNG, $2 = name: ink-dark pixels become the line layer, the rest the wash
  ffmpeg -nostdin -loglevel error -y -i "$1" -vf "format=rgba,geq=r=255:g=255:b=255:a='alpha(X,Y)*clip((215-$L)/165,0,1)'" "$OUT/$2-line.png"
  ffmpeg -nostdin -loglevel error -y -i "$1" -vf "format=rgba,geq=r=255:g=255:b=255:a='alpha(X,Y)*(1-clip((215-$L)/165,0,1))'" "$OUT/$2-fill.png"
}
whiten() { ffmpeg -nostdin -loglevel error -y -i "$1" -vf "format=rgba,geq=r=255:g=255:b=255:a='alpha(X,Y)'" "$2"; }
# Icons8 drawings
for p in "hike 2kuSJookCGGy" "cell XVZmmq6sqrGD" "weather Jo0fkrDI8Pe5" "tower 9z84HVsp9LyV"; do
  set -- $p
  curl -sf -o "$TMP/$1.png" "https://img.icons8.com/?id=$2&format=png&size=200"
  split "$TMP/$1.png" "$1"
done
# Our own drawings (SVG from make_custom_icons.py, rasterized so Safari and Chrome draw them the same)
python3 research/icons/make_custom_icons.py "$TMP" >/dev/null
for p in "summit x-summit" "travel x-wagon" "trail x-map" "radio x-radio" "badge x-badge"; do
  set -- $p
  for layer in line fill; do
    rsvg-convert -w 200 -h 200 "$TMP/$2-$layer.svg" -o "$TMP/$1-$layer-black.png"
    whiten "$TMP/$1-$layer-black.png" "$OUT/$1-$layer.png"
  done
done
# RFI: the tower with a round hole cut at its lower right corner, and the "!" badge in the hole
for layer in line fill; do
  ffmpeg -nostdin -loglevel error -y -i "$OUT/tower-$layer.png" -i "$OUT/badge-$layer.png" -filter_complex \
    "[0:v]format=rgba,geq=r=255:g=255:b=255:a='if(lt(hypot(X-154,Y-154),46),0,alpha(X,Y))'[t];[t][1:v]overlay=format=auto,format=rgba" \
    "$OUT/rfi-$layer.png"
done
rm "$OUT"/tower-*.png "$OUT"/badge-*.png
rm -rf "$TMP"
ls "$OUT"
