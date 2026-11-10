# The tutorials' videos (#103)

Short videos of the everyday tasks, with Sinag (the footer's, `modules/templates/views/sinag.php`) saying each step, in Taglish and in English
(#142: an English screen gets the English video, `core/Tutorials`). The POS shows
them on the Tutorials page, in the slide-over, and as Sinag's offer on the pages they are about
(`core/Tutorials.php`, `modules/tutorials`). Each video is a real run of the POS, recorded in a headless
browser on a **copy of the seeded demo with SAMPLE data**, never a client's shop. Recording, the voice and the
encoding all run on the build server (ribs02, under `/srv/build`, `TMPDIR` there too), never the laptop.

Sinag in the videos is always the **plain Sinag** (#220; owner, 2026-11-07: "The tutorials use only the plain Sinag"):
the recording shops have `SINAG_SEASON=off` in their `.env`, and `kit.cjs` copies the footer's Sinag (`[data-rpos-sinag]`)
without any season layer, as a second guard. Its faces (`t.say(text, face)`) are radianceph's (`public/images/sinag/
everyday`, `tools/sinag/export.mjs`). In the videos Sinag stands still (the kit's style): its turning rays and swaying hands change
every frame, and a take with them came out twice the size, past the 3 MB a shop's line takes (tests/TutorialsTest).

## 1. The tutorial shop (local, once)

```sh
# a new shop at dev/tenants/tutorial (its files are gitignored), language Tagalog, admin / tutorial-pw
php <<'PHP'
<?php
require 'tools/new-shop.php';
$dir = 'dev/tenants/tutorial';
@mkdir($dir, 0700, true);
file_put_contents("$dir/.env", "BASE_URL=http://127.0.0.1:8097/tutorial/\nENV=local\nDB_DRIVER=sqlite\nENCRYPTION_KEY=" . bin2hex(random_bytes(32)) . "\n");
rpos_new_shop_build("$dir/pos.sqlite", ['company' => 'Radiance Demo Pharmacy', 'address' => "123 Rizal St., Brgy. Poblacion\nLipa City, Batangas",
    'phone' => '0917 123 4567', 'email' => '', 'location' => '', 'admin_username' => 'admin',
    'admin_password_hash' => password_hash('tutorial-pw', PASSWORD_BCRYPT)], getcwd());
(new PDO("sqlite:$dir/pos.sqlite"))->exec("UPDATE app_config SET value = 'tl-PH' WHERE key = 'language_code'");
PHP
# two weeks of SAMPLE sales, customers (SC, PWD, ...), suppliers, items, a BIR machine (#111)
php tools/seed-bir-demo.php --file dev/tenants/tutorial/pos.sqlite --days 14 --yes
php -S 127.0.0.1:8097 dev/router.php     # PHP_CLI_SERVER_WORKERS=2 at most on the laptop
```

The English videos are recorded the same way on English shops: `tutorial-en` and `tutorial-en2`, made as above
with `'en-US'` for the language, so the screens in them are English too.

The cash count clips (#176; owner: on the seeded data, so the closing is seen matched against the shift's sales) are
recorded on a copy of the seeded demo built to 6 AM today (`php tools/seed-demo.php --build <dir> --until
'<today> 06:00:00' --yes` on ribs02: yesterday's shifts done at both branches, none yet today), the English one with
the shop and its people set to en-US: `cash-count` as the cashier (`TUTORIAL_USER=ana TUTORIAL_MACHINE_USER=admin`:
the owner makes the PC a BIR machine first; Benjie takes Shift 2 in the clip), then `cash-check` as the owner
(`TUTORIAL_USER=admin`) on the same file right after. Put the clean copy back before each take. The supplier order
needs a shop with no order yet.

Since #220 the recording shops have Settings > E-wallets off (`rpos_ewallets` = 0: every shop starts off, #212; the
seeded demo has it on), so the cash count is the one most shops see. `suspend` is recorded as the cashier too
(`TUTORIAL_USER=ana TUTORIAL_MACHINE_USER=admin`): a cashier sees only her own held sales (#218). `time-clock` needs the
shop's time clock on (the seeded demo's is) and opens the register first, which makes the PC its branch's time clock
(#202). `supplier-papers` attaches the Generics DR photo to the newest hand-made Negros Generics receiving (#205).

## 2. Record (on ribs02: Playwright's headless shell, `PLAYWRIGHT_BROWSERS_PATH=/srv/build/tutorials/ms-playwright`)

Since #220 every clip is recorded on ribs02 on the two seeded copies (Taglish `tut-tl`, English `tut-en`, each with
`SINAG_SEASON=off`), served by `PHP_CLI_SERVER_WORKERS=2 php -S 127.0.0.1:<port> dev/router.php`, the clean copy
(`pos.pristine.sqlite`) put back before every take.

```sh
node tools/tutorials/record.cjs <playwright-core dir> <raw dir> [clip ...]
# English: Sinag's words, the cards and the typed text in English, on the English shop; <raw>/<name>.en.webm
TUTORIAL_LANG=en TUTORIAL_BASE=http://127.0.0.1:8097/tutorial-en/ TUTORIAL_DB=$PWD/dev/tenants/tutorial-en/pos.sqlite \
  node tools/tutorials/record.cjs <playwright-core dir> <raw dir> [clip ...]
```

Each clip has its words twice, `t.l('Taglish', 'English')`; a step's words match its line in
`language/<code>/rpos_tutorials_lang.php` (the steps shown under the video).

`<playwright-core dir>`: any project's `node_modules/playwright-core` (e.g. the admin's). Playwright's video
needs its ffmpeg: `ln -s /usr/bin/ffmpeg ~/.cache/ms-playwright/ffmpeg-<n>/ffmpeg-linux` (the error names the
folder). Each clip (`clips/<name>.cjs`) becomes `<raw>/<name>.webm` and `<raw>/<name>.json` (where the title card
starts and the end card ends). Check a clip by a contact sheet:
`ffmpeg -ss <lead> -i <raw>/<name>.webm -vf "fps=1/2,scale=560:-1,tile=4x5" -frames:v 1 sheet.png`.

The kit (`kit.cjs`): the title and end cards; Sinag in a corner with a speech bubble (`t.say(text, face)`); the
pointer and a red box (`t.point`, `t.click`, `t.type`); a clean register before the title (`t.reset()`); in the
recording only, a stand-in for the browser's print window and "are you sure?" box (a headless browser shows
neither), and the live stream left out (it holds one of the local server's two workers).

## 2b. Sinag's voice (#145)

Every line Sinag says is logged with its time in `<raw>/<name>.json` (`lines`). The voice is made on ribs02 by Google
Cloud Text-to-Speech with the owner's own key (`/srv/build/tutorials/.gcp-tts.key`, put there by the owner's
`sinag-voice-key.sh`), male voices (owner: "Male, friendly"; fil-PH for Taglish, en-US for English, the best the key
has unless `VOICE_TL` / `VOICE_EN`), each line once, kept by its words. The voices are the owner's picks by ear
(fil-ph-Neural2-D, en-US-Chirp3-HD-Achird). How some words are said is in `say.json`, for the voice only: a Taglish
action word is written `i-type` and said "ee-" (its Filipino spelling, `itayp`; voice.sh stops on an i-word it
has no spelling for), and the English voice says Sinag "see-nahg" (IPA). A changed spelling makes its lines again.

```sh
rsync -a <raw>/ ribs:/srv/build/tutorials/raw/ && rsync -a tools/tutorials/voice.sh tools/tutorials/encode.sh ribs:/srv/build/tutorials/
ssh ribs 'cd /srv/build/tutorials && bash voice.sh raw voice'          # -> voice/durations.json
rsync -a ribs:/srv/build/tutorials/voice/durations.json <somewhere>/
TUTORIAL_VOICE=<somewhere>/durations.json node tools/tutorials/record.cjs ...   # again: each step waits for its words
```

The second take waits for each spoken line (without the durations, about 16 characters a second). A line whose words
change every take (a receipt's number) says it without them: `t.say(text, face, { voice: '...' })`.

## 3. Encode (on ribs02, never the laptop)

```sh
rsync -a <raw>/ ribs:/srv/build/tutorials/raw/ && rsync -a tools/tutorials/encode.sh ribs:/srv/build/tutorials/
ssh ribs 'cd /srv/build/tutorials && VOICE=voice bash encode.sh raw out'   # VOICE: lay in Sinag's voice
rsync -a --include='*.mp4' --include='*.jpg' --exclude='*' ribs:/srv/build/tutorials/out/ public/images/tutorials/
ssh ribs 'cd <checkout on ribs02> && php tools/tutorials/keep-timings.php /srv/build/tutorials/raw'   # then commit the timings
```

**Keep each published take's timing** (Radiance Academy, radianceph docs/ACADEMY.md §API 4): `<raw>/<id>.json` says
when each spoken line starts, and the Academy's player starts each step there. `tools/tutorials/keep-timings.php
<raw dir>` copies the one that made each published video (as the Academy matches it: the same steps, a length within
1.5 s) into `tools/tutorials/timings/`, committed with the videos. Never delete a raw folder before it has run.
`tools/tutorials/publish-academy.sh` then makes the Academy's content export with those timings.

A clip over about 2 minutes would pass the 3 MB a shop's line allows (tests/TutorialsTest): encode it alone with
`FPS=12 VIDEO_KBPS=110 AUDIO_KBPS=32` (the cash count of Shift 1 and Shift 2, #176: 208 s in 2.7 MB, the text still
sharp).

H.264 MP4 (Fedora's ffmpeg-free on ribs02 has OpenH264; x264 where the ffmpeg has it), 1280 × 720, no sound,
about 1–1.6 MB a clip, and a poster of the title card. The videos live in `public/images/tutorials` because every
shop folder already serves `images/` (deploy/tenant.sh). A new clip also needs its line in
`core/Tutorials::ALL` and its title, line and steps in `language/*/rpos_tutorials_lang.php` (tests/TutorialsTest).
