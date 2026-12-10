#!/usr/bin/env bash
# ts/rpos*.ts -> public/js/rpos*.js, as the pages load them (#291). esbuild only drops the types (target chrome99: the
# cashier PCs' Chrome 99 to 109); tsc checks them. On ribs02 or CI, never the laptop (the owner's build rule).
#   tools/build-js.sh            build public/js (readable; tests, the dev server, the tutorial recordings)
#   tools/build-js.sh --check    tsc (strict) first, then build
#   OUT=<dir> MINIFY=1 tools/build-js.sh    what the release ships (.github/workflows/deploy.yml)
set -euo pipefail
cd "$(dirname "$0")/.."
if [ ! -x node_modules/.bin/esbuild ] || [ ! -x node_modules/.bin/tsc ]; then
    npm ci --ignore-scripts --no-audit --no-fund --loglevel=error
fi
if [ "${1:-}" = "--check" ]; then
    node_modules/.bin/tsc -p tsconfig.json
fi
out="${OUT:-public/js}"
# esbuild's own settings, not tsconfig.json's: its "strict" would add a "use strict" line on top of every file (each
# already says it inside its own function), and the release must be byte for byte what tools/js-same.mjs checked
raw='{"compilerOptions":{"useDefineForClassFields":true}}'
mkdir -p "$out"
node_modules/.bin/esbuild ts/rpos*.ts --target=chrome99 --log-level=warning --tsconfig-raw="$raw" --outdir="$out" ${MINIFY:+--minify}
for f in "$out"/rpos*.js; do node --check "$f"; done
