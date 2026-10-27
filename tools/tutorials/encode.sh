#!/bin/bash
# The tutorials' videos (#103) from record.cjs's recordings, on the build server (ribs02, never the laptop):
#   tools/tutorials/encode.sh <raw dir> <out dir>
# For each <raw>/<name>.webm (+ <name>.json: the lead before the title card, the end of the end card):
#   <out>/<name>.mp4   H.264 (main, yuv420p, faststart, no sound), 1280 x 720: plays on the cashier PCs'
#                      Chrome 99/109 and on phones, autoplays muted and loops in the POS (modules/tutorials)
#   <out>/<name>.jpg   the poster: the title card
#   <out>/<name>.sheet.png  a contact sheet to check the clip by eye (not shipped)
set -euo pipefail
FFMPEG=${FFMPEG:-ffmpeg}
FFPROBE=${FFPROBE:-ffprobe}
# H.264 by x264 where the ffmpeg has it; Fedora's ffmpeg-free (ribs02) has Cisco's OpenH264 instead, by bitrate
if "$FFMPEG" -hide_banner -encoders 2>/dev/null | grep -q ' libx264 '; then
	codec=(-c:v libx264 -preset slow -crf 28 -profile:v main)
else
	codec=(-c:v libopenh264 -b:v 650k -maxrate 1200k -profile:v main -rc_mode bitrate)
fi
raw=${1:?raw dir}
out=${2:?out dir}
mkdir -p "$out"
for webm in "$raw"/*.webm; do
	name=$(basename "$webm" .webm)
	lead=0
	until=
	if [ -f "$raw/$name.json" ]; then
		lead=$(sed -nE 's/.*"lead":([0-9.]+).*/\1/p' "$raw/$name.json")
		until=$(sed -nE 's/.*"until":([0-9.]+).*/\1/p' "$raw/$name.json")
	fi
	cut=(-ss "${lead:-0}")
	[ -n "$until" ] && cut+=(-to "$until")
	nice -n 10 "$FFMPEG" -v error -y "${cut[@]}" -i "$webm" -an "${codec[@]}" -pix_fmt yuv420p \
		-movflags +faststart -vf "scale=1280:720:flags=lanczos,fps=25" "$out/$name.mp4"
	nice -n 10 "$FFMPEG" -v error -y -ss 1.2 -i "$out/$name.mp4" -frames:v 1 -q:v 4 -vf "scale=960:-2" "$out/$name.jpg"
	nice -n 10 "$FFMPEG" -v error -y -i "$out/$name.mp4" -vf "fps=1/2,scale=480:-1,tile=5x6" -frames:v 1 "$out/$name.sheet.png"
	printf '%s: %s s, %s KB\n' "$name" "$("$FFPROBE" -v error -show_entries format=duration -of csv=p=0 "$out/$name.mp4" | cut -d. -f1)" "$(( $(stat -c %s "$out/$name.mp4") / 1024 ))"
done
