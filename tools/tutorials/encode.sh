#!/bin/bash
# The tutorials' videos (#103) from record.cjs's recordings, on the build server (ribs02, never the laptop):
#   tools/tutorials/encode.sh <raw dir> <out dir>
# For each <raw>/<name>.webm (+ <name>.json: the lead before the title card, the end of the end card):
#   <out>/<name>.mp4   H.264 (main, yuv420p, faststart), 1280 x 720, with Sinag's voice (AAC 64k mono) when
#                      VOICE=<voice dir> has it (voice.sh, #145), else silent: plays on the cashier PCs' Chrome 99/109
#                      and on phones; in the POS it plays once with its voice when opened (modules/tutorials)
#   <out>/<name>.jpg   the poster: the title card
#   <out>/<name>.sheet.png  a contact sheet to check the clip by eye (not shipped)
set -euo pipefail
FFMPEG=${FFMPEG:-ffmpeg}
FFPROBE=${FFPROBE:-ffprobe}
# H.264 by x264 where the ffmpeg has it; Fedora's ffmpeg-free (ribs02) has Cisco's OpenH264 instead, by bitrate
# A long clip (#176: Shift 1 and Shift 2, 3+ minutes) still has to stay under 3 MB for a shop's line
# (tests/TutorialsTest): FPS (25), VIDEO_KBPS (650, OpenH264's bitrate) and AUDIO_KBPS (64) can be lowered for it.
FPS=${FPS:-25}
AUDIO_KBPS=${AUDIO_KBPS:-64}
if "$FFMPEG" -hide_banner -encoders 2>/dev/null | grep -q ' libx264 '; then
	codec=(-c:v libx264 -preset slow -crf "${CRF:-28}" -profile:v main)
else
	codec=(-c:v libopenh264 -b:v "${VIDEO_KBPS:-650}k" -maxrate 1200k -profile:v main -rc_mode bitrate)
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
	# Sinag's voice (#145): each line's speech (voice.sh, VOICE=<voice dir>) laid in where it was said; none: silent
	mapfile -t voiced < <(python3 - "$raw/$name.json" "${VOICE:-}" "${lead:-0}" <<'PY'
import hashlib, json, os, sys
meta_file, voice, lead = sys.argv[1], sys.argv[2], float(sys.argv[3])
if not voice or not os.path.exists(meta_file) or not os.path.exists(os.path.join(voice, 'voices.json')):
    sys.exit(0)
meta = json.load(open(meta_file))
name = json.load(open(os.path.join(voice, 'voices.json'))).get(meta.get('lang', 'tl'), '')
for line in meta.get('lines', []):
    mp3 = os.path.join(voice, meta.get('lang', 'tl'), hashlib.sha1((name + '|' + line['text']).encode()).hexdigest() + '.mp3')
    at = int(round((line['at'] - lead) * 1000))
    if os.path.exists(mp3) and at >= 0:
        print(mp3)
        print(at)
PY
)
	audio_in=()
	filters=''
	mix=''
	n=0
	for ((i = 0; i < ${#voiced[@]}; i += 2)); do
		n=$((n + 1))
		audio_in+=(-i "${voiced[i]}")
		filters+="[$n:a]aresample=24000,adelay=${voiced[i+1]}:all=1[v$n];"
		mix+="[v$n]"
	done
	if [ "$n" -gt 0 ]; then
		# the voice padded to the clip's length exactly, and the output that long: ffmpeg 8's -shortest with an endless
		# apad failed at random ("No space left on device", error -28) with the disk nowhere near full
		if [ -n "$until" ]; then
			dur=$(awk -v a="$until" -v b="${lead:-0}" 'BEGIN { printf "%.3f", a - b }')
		else
			dur=$(awk -v a="$("$FFPROBE" -v error -show_entries format=duration -of csv=p=0 "$webm")" -v b="${lead:-0}" 'BEGIN { printf "%.3f", a - b }')
		fi
		nice -n 10 "$FFMPEG" -v error -y "${cut[@]}" -i "$webm" "${audio_in[@]}" \
			-filter_complex "${filters}${mix}amix=inputs=$n:normalize=0:dropout_transition=0,apad=whole_dur=${dur},loudnorm=I=-16:TP=-1.5:LRA=11[voice]" \
			-map 0:v -map "[voice]" -t "$dur" "${codec[@]}" -pix_fmt yuv420p -c:a aac -b:a "${AUDIO_KBPS}k" -ac 1 -ar 24000 \
			-movflags +faststart -vf "scale=1280:720:flags=lanczos,fps=${FPS}" "$out/$name.mp4"
	else
		nice -n 10 "$FFMPEG" -v error -y "${cut[@]}" -i "$webm" -an "${codec[@]}" -pix_fmt yuv420p \
			-movflags +faststart -vf "scale=1280:720:flags=lanczos,fps=${FPS}" "$out/$name.mp4"
	fi
	nice -n 10 "$FFMPEG" -v error -y -ss 1.2 -i "$out/$name.mp4" -frames:v 1 -q:v 4 -vf "scale=960:-2" "$out/$name.jpg"
	nice -n 10 "$FFMPEG" -v error -y -i "$out/$name.mp4" -vf "fps=1/2,scale=480:-1,tile=5x6" -frames:v 1 "$out/$name.sheet.png"
	printf '%s: %s s, %s KB\n' "$name" "$("$FFPROBE" -v error -show_entries format=duration -of csv=p=0 "$out/$name.mp4" | cut -d. -f1)" "$(( $(stat -c %s "$out/$name.mp4") / 1024 ))"
done
