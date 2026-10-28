#!/bin/bash
# Sinag's voice for the tutorials (#145), on ribs02 (never the laptop): every line the recordings said
# (<raw>/<name>.json "lines", record.cjs) made into speech once by Google Cloud Text-to-Speech with the owner's key
# (/srv/build/tutorials/.gcp-tts.key, set by the owner's own script), kept by its words in <voice>/<lang>/<sha1>.mp3,
# and <voice>/durations.json (lang -> words -> seconds) for record.cjs (TUTORIAL_VOICE) to wait for each line.
#   bash voice.sh <raw dir> <voice dir>
# Voices: the male ones the owner chose (dialog 2026-10-28: "Male, friendly"); VOICE_TL / VOICE_EN to pick another.
set -euo pipefail
RAW=${1:?raw dir}
VOICE=${2:?voice dir}
KEY_FILE=${KEY_FILE:-/srv/build/tutorials/.gcp-tts.key}
API=https://texttospeech.googleapis.com/v1
[ -s "$KEY_FILE" ] || { echo "no key: the owner's sinag-voice-key.sh puts it in $KEY_FILE"; exit 2; }
mkdir -p "$VOICE/tl" "$VOICE/en"
HDR=$(mktemp); chmod 600 "$HDR"; trap 'rm -f "$HDR"' EXIT
printf 'X-Goog-Api-Key: %s\n' "$(cat "$KEY_FILE")" > "$HDR"
# the voice of each language: the owner's pick, else the best male voice the key has (Chirp 3 HD, Neural2, WaveNet)
pick() {
	curl -sS -H @"$HDR" "$API/voices?languageCode=$1" | python3 -c '
import json, sys
v = json.load(sys.stdin).get("voices", [])
tier = lambda n: 0 if "Chirp3-HD" in n else 1 if "Neural2" in n else 2 if "Wavenet" in n else 3
m = sorted([x["name"] for x in v if x.get("ssmlGender") == "MALE"], key=lambda n: (tier(n), n))
print(m[0] if m else "")'
}
TL=${VOICE_TL:-$(pick fil-PH)}
EN=${VOICE_EN:-$(pick en-US)}
[ -n "$TL" ] && [ -n "$EN" ] || { echo "no male voice found for fil-PH or en-US"; exit 3; }
echo "voices: tl=$TL en=$EN"
python3 - "$RAW" "$VOICE" "$TL" "$EN" "$HDR" "$API" <<'PY'
import base64, glob, hashlib, json, os, subprocess, sys, urllib.request
raw, voice, tl, en, hdr, api = sys.argv[1:]
key = open(hdr).read().split(': ', 1)[1].strip()
names = {'tl': ('fil-PH', tl), 'en': ('en-US', en)}
durations_file = os.path.join(voice, 'durations.json')
durations = json.load(open(durations_file)) if os.path.exists(durations_file) else {'tl': {}, 'en': {}}
made = 0
for f in sorted(glob.glob(os.path.join(raw, '*.json'))):
    meta = json.load(open(f))
    lang = meta.get('lang', 'tl')
    code, name = names[lang]
    for line in meta.get('lines', []):
        words = line['text']
        sha = hashlib.sha1((name + '|' + words).encode()).hexdigest()
        mp3 = os.path.join(voice, lang, sha + '.mp3')
        if not os.path.exists(mp3):
            body = json.dumps({'input': {'text': words}, 'voice': {'languageCode': code, 'name': name},
                               'audioConfig': {'audioEncoding': 'MP3', 'speakingRate': 1.0, 'sampleRateHertz': 24000}}).encode()
            req = urllib.request.Request(api + '/text:synthesize', data=body, headers={'Content-Type': 'application/json', 'X-Goog-Api-Key': key})
            with urllib.request.urlopen(req, timeout=60) as r:
                open(mp3, 'wb').write(base64.b64decode(json.load(r)['audioContent']))
            made += 1
        if words not in durations.setdefault(lang, {}):
            sec = subprocess.run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', mp3], capture_output=True, text=True).stdout.strip()
            durations[lang][words] = round(float(sec), 2)
json.dump(durations, open(durations_file, 'w'), ensure_ascii=False, indent=1)
print('made', made, 'new lines;', sum(len(v) for v in durations.values()), 'in all ->', durations_file)
PY
# which voice made which file: the encoder finds a line's speech by the same name|words hash
printf '{"tl":"%s","en":"%s"}\n' "$TL" "$EN" > "$VOICE/voices.json"
