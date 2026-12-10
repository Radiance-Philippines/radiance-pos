#!/bin/bash
# The DR reader's bundle and files (#144), built on ribs02 (never the laptop):
#   ssh ribs 'bash -s' < tools/ocr/build.sh     (after rsync -a tools/ocr/ ribs:/srv/build/rpos-ocr/kit/)
# Out: /srv/build/rpos-ocr/out/
#   rpos-ocr.min.js                      the bundle -> public/js/lib/ocr/ (in the repo, versioned with the code)
#   site/  PP-OCRv6_tiny_det.ort, PP-OCRv6_tiny_rec.ort, ppocrv6_tiny_dict.txt, ort-wasm-simd-threaded.mjs|.wasm,
#          .htaccess                     -> the site's /rpos-ocr/v6-tiny/ once (tools/ocr/README.md)
set -euo pipefail
D=/srv/build/rpos-ocr
cd "$D"
cp kit/package.json package.json
[ -f kit/package-lock.json ] && cp kit/package-lock.json package-lock.json
nice -n 10 npm ci --no-audit --no-fund --ignore-scripts >/dev/null 2>&1 || nice -n 10 npm install --no-audit --no-fund --ignore-scripts >/dev/null
cp package-lock.json kit/package-lock.json
rm -rf out && mkdir -p out/site
# the WebAssembly build of onnxruntime-web only (no WebGPU/WebGL: smaller, the same on every PC)
nice -n 10 npx esbuild kit/entry.mjs --bundle --minify --format=iife --platform=browser --target=chrome99,firefox100,safari15 \
	--alias:onnxruntime-web=onnxruntime-web/wasm --legal-comments=eof --outfile=out/rpos-ocr.min.js --log-level=warning
B=https://huggingface.co/snowfluke/ppu-paddle-ocr-models/resolve/main
for p in detection/ort/PP-OCRv6_tiny_det.ort recognition/ort/PP-OCRv6_tiny_rec.ort recognition/ppocrv6_tiny_dict.txt; do
	[ -s "models/$(basename "$p")" ] || curl --proto '=https' --proto-redir '=https' -sSfL -o "models/$(basename "$p")" "$B/$p"
	cp "models/$(basename "$p")" out/site/
done
cp node_modules/onnxruntime-web/dist/ort-wasm-simd-threaded.mjs node_modules/onnxruntime-web/dist/ort-wasm-simd-threaded.wasm out/site/
cat > out/site/.htaccess <<'HT'
# the DR reader's models and runtime (radiance-pos #144): the right types for a browser to load them, kept a year
AddType text/javascript .mjs
AddType application/wasm .wasm
AddType application/octet-stream .ort
<IfModule mod_headers.c>
Header set Cache-Control "public, max-age=31536000, immutable"
Header set X-Content-Type-Options "nosniff"
</IfModule>
HT
( cd out && sha256sum rpos-ocr.min.js site/* ) > out/SHA256SUMS
ls -la out out/site
