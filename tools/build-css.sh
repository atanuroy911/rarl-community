#!/usr/bin/env bash
# Builds assets/css/site.css and admin.css from the class names used in the code.
# Runs on every deploy; needs php and node. The files are not kept in git: on a
# development copy leave them out, or styles you add won't show until the next build.
set -euo pipefail
cd "$(dirname "$0")/.."
mkdir -p assets/css
IN="$(mktemp)"; printf '@tailwind base;@tailwind components;@tailwind utilities;' > "$IN"
T() { npx --yes tailwindcss@3.4.17 "$@"; }
T --help >/dev/null   # fetch it once, then build both side by side
RARL_CSS=site  T -c tools/tailwind.config.js -i "$IN" -o assets/css/site.css  --minify & P1=$!
RARL_CSS=admin T -c tools/tailwind.config.js -i "$IN" -o assets/css/admin.css --minify & P2=$!
wait $P1; wait $P2
for n in site admin; do
  [ "$(wc -c < "assets/css/$n.css")" -gt 20000 ] || { echo "assets/css/$n.css looks incomplete"; exit 1; }
  echo "assets/css/$n.css: $(wc -c < "assets/css/$n.css") bytes, $(gzip -c "assets/css/$n.css" | wc -c) compressed"
done
rm -f "$IN"
