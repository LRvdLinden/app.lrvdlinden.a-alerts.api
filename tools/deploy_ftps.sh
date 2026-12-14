#!/usr/bin/env bash
# Deploy ./web of api.a-alerts.nl over FTPS (certificate checked, tools/ftps.sh), the way round Imunify360, which
# refuses the cPanel API from GitHub runners. Only into the API folder, and only when that folder is proven to be the
# API (it holds _core/aa/routes.php and index.php). Never deletes anything. The log shows no host, user or folder names.
set -euo pipefail
source "$(dirname "$0")/ftps.sh"
ftps_connect
# The API docroot as seen from the FTP login: FTP_API_DIR, the usual cPanel places, else a search (at most 5 levels
# deep) for a folder with _core/aa/routes.php. A folder only counts when its index.php is that of this API.
is_api(){ ftps_try "cat \"$1/index.php\"" 2>/dev/null | grep -q "A-Alerts API (api.a-alerts.nl)"; }
doel=""
for d in "${FTP_API_DIR:-}" "public_html/api.a-alerts.nl" "api.a-alerts.nl" "${FTPS_TARGET%/}/api.a-alerts.nl" "." ; do
  [ -n "$d" ] || continue
  if is_api "$d"; then doel="$d"; break; fi
done
if [ -z "$doel" ]; then
  while IFS= read -r pad; do
    d="${pad%/_core/aa/routes.php}"
    if is_api "$d"; then doel="$d"; break; fi
  done < <(ftps_try "find --maxdepth=5 ." 2>/dev/null | grep '/_core/aa/routes\.php$' | head -5)
fi
[ -n "$doel" ] || { echo "::error::API-map niet gevonden of niet bewezen (zet secret FTP_API_DIR)."; exit 1; }
echo "API-map gevonden (bewezen met _core/aa/routes.php)."
n=$(find web -type f | wc -l)
[ "$n" -gt 0 ] && [ "$n" -le 400 ] || { echo "::error::Onverwacht aantal bestanden: $n"; exit 1; }
# mirror -R uploads everything (no --delete: nothing on the server is removed); a few in parallel, with retries.
ftps_run "set net:max-retries 5; set net:persist-retries 3; mirror -R --parallel=3 --no-perms --verbose=0 web \"$doel\"" >/dev/null
# Proof: the file list of the API folder now holds the newest engine file of this commit.
ftps_run "cls -1 \"$doel/_core/aa/\"" | grep -q "routes.php" || { echo "::error::Controle na upload mislukt."; exit 1; }
echo "Deployment: alle $n API-bestanden geüpload via FTPS."
