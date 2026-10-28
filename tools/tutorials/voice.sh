#!/bin/bash
# Sinag's voice for the tutorials (#145), on ribs02 (never the laptop): every line the recordings said
# (<raw>/<name>.json "lines", record.cjs) made into speech once by Google Cloud Text-to-Speech with the owner's key
# (/srv/build/tutorials/.gcp-tts.key, set by the owner's own script), kept by its words in <voice>/<lang>/<sha1>.mp3,
# and <voice>/durations.json (lang -> words -> seconds) for record.cjs (TUTORIAL_VOICE) to wait for each line.
#   bash voice.sh <raw dir> <voice dir>
# Voices: the owner's picks (dialogs 2026-10-28: "Male, friendly", then by ear): fil-ph-Neural2-D for Taglish,
# en-US-Chirp3-HD-Achird for English; VOICE_TL / VOICE_EN for another. How some words are said: say.json (voice only).
# A line is made again when what is sent for it changes (a new spelling or voice): <voice>/said.json.
set -euo pipefail
RAW=${1:?raw dir}
VOICE=${2:?voice dir}
KEY_FILE=${KEY_FILE:-/srv/build/tutorials/.gcp-tts.key}
SAY=${SAY:-$(dirname "$0")/say.json}
API=https://texttospeech.googleapis.com/v1
[ -s "$KEY_FILE" ] || { echo "no key: the owner's sinag-voice-key.sh puts it in $KEY_FILE"; exit 2; }
[ -s "$SAY" ] || { echo "no $SAY (how Sinag says some words)"; exit 2; }
mkdir -p "$VOICE/tl" "$VOICE/en"
HDR=$(mktemp); chmod 600 "$HDR"; trap 'rm -f "$HDR"' EXIT
printf 'X-Goog-Api-Key: %s\n' "$(cat "$KEY_FILE")" > "$HDR"
TL=${VOICE_TL:-fil-ph-Neural2-D}
EN=${VOICE_EN:-en-US-Chirp3-HD-Achird}
echo "voices: tl=$TL en=$EN"
python3 - "$RAW" "$VOICE" "$TL" "$EN" "$HDR" "$API" "$SAY" <<'PY'
import base64, glob, hashlib, json, os, re, subprocess, sys, urllib.request
raw, voice, tl, en, hdr, api, say_file = sys.argv[1:]
key = open(hdr).read().split(': ', 1)[1].strip()
names = {'tl': ('fil-PH', tl), 'en': ('en-US', en)}
say = json.load(open(say_file))
spell = {k.lower(): v for k, v in say.get('tl', {}).get('spell', {}).items()}
ipa = say.get('en', {}).get('ipa', {})
missing = set()

def spoken(lang, words):
    """What is sent for a line: its words with the voice-only spellings (tl), the sounds of some words (en)."""
    inp = {'text': words}
    if lang == 'tl':
        def one(m):
            w = m.group(0)
            if w.lower() not in spell:
                missing.add(w.lower())
                return w
            s = spell[w.lower()]
            return s[0].upper() + s[1:] if w[0].isupper() else s
        inp['text'] = re.sub(r'\b[iI]-[A-Za-z]+', one, words)
    else:
        prons = [{'phrase': p, 'phoneticEncoding': 'PHONETIC_ENCODING_IPA', 'pronunciation': s} for p, s in ipa.items() if p in words]
        if prons:
            inp['customPronunciations'] = {'pronunciations': prons}
    return inp

durations_file = os.path.join(voice, 'durations.json')
durations = json.load(open(durations_file)) if os.path.exists(durations_file) else {'tl': {}, 'en': {}}
said_file = os.path.join(voice, 'said.json')
said = json.load(open(said_file)) if os.path.exists(said_file) else {}
metas = [json.load(open(f)) for f in sorted(glob.glob(os.path.join(raw, '*.json')))]
for meta in metas:
    for line in meta.get('lines', []):
        spoken(meta.get('lang', 'tl'), line['text'])
if missing:
    sys.exit('no voice spelling in say.json (tl.spell) for: ' + ', '.join(sorted(missing)))
made = 0
for meta in metas:
    lang = meta.get('lang', 'tl')
    code, name = names[lang]
    for line in meta.get('lines', []):
        words = line['text']
        sha = hashlib.sha1((name + '|' + words).encode()).hexdigest()
        mp3 = os.path.join(voice, lang, sha + '.mp3')
        inp = spoken(lang, words)
        sent = json.dumps(inp, ensure_ascii=False, sort_keys=True)
        if not os.path.exists(mp3) or said.get(sha) != sent:
            body = json.dumps({'input': inp, 'voice': {'languageCode': code, 'name': name},
                               'audioConfig': {'audioEncoding': 'MP3', 'speakingRate': 1.0, 'sampleRateHertz': 24000}}).encode()
            req = urllib.request.Request(api + '/text:synthesize', data=body, headers={'Content-Type': 'application/json', 'X-Goog-Api-Key': key})
            with urllib.request.urlopen(req, timeout=60) as r:
                open(mp3, 'wb').write(base64.b64decode(json.load(r)['audioContent']))
            said[sha] = sent
            durations.setdefault(lang, {}).pop(words, None)
            made += 1
        if words not in durations.setdefault(lang, {}):
            sec = subprocess.run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', mp3], capture_output=True, text=True).stdout.strip()
            durations[lang][words] = round(float(sec), 2)
json.dump(durations, open(durations_file, 'w'), ensure_ascii=False, indent=1)
json.dump(said, open(said_file, 'w'), ensure_ascii=False, indent=1)
print('made', made, 'new lines;', sum(len(v) for v in durations.values()), 'in all ->', durations_file)
PY
# which voice made which file: the encoder finds a line's speech by the same name|words hash
printf '{"tl":"%s","en":"%s"}\n' "$TL" "$EN" > "$VOICE/voices.json"
