#!/bin/bash
# Radiance Academy's copy of the tutorials (radianceph docs/ACADEMY.md §API 3-4): the content export, with each step's
# start from the kept timings (tools/tutorials/timings, tools/tutorials/keep-timings.php), written to <out>/content.json;
# then the admin imports it with the videos:
#   php artisan academy:import-content <radiance-pos checkout> --timings=<checkout>/tools/tutorials/timings --media
# Reads only; changes nothing here or in the admin.
set -euo pipefail
cd "$(dirname "$0")/../.."
out=${1:?usage: tools/tutorials/publish-academy.sh <out dir>}
mkdir -p "$out"
php tools/academy-export.php content > "$out/content.json"
echo "content: $out/content.json ($(ls tools/tutorials/timings/*.json 2>/dev/null | wc -l) takes with their timing)"
echo "in the admin: php artisan academy:import-content <radiance-pos checkout> --timings=<checkout>/tools/tutorials/timings --media"
