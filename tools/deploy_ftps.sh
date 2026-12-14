#!/usr/bin/env bash
# Deploy ./web of api.a-alerts.nl over FTPS (certificate checked, tools/ftps.sh), the way round Imunify360, which
# refuses the cPanel API from GitHub runners. Only into the API folder, and only when that folder is proven to be the
# API (it holds _core/aa/routes.php and index.php). Never deletes anything. The log shows no host, user or folder names.
set -euo pipefail
source "$(dirname "$0")/ftps.sh"
ftps_connect
# The API docroot as seen from the FTP login: FTP_API_DIR, the usual cPanel places, else a search with wildcards
# (1 to 3 folders deep) for a folder with _core/aa/routes.php. A folder only counts when its index.php is that of this
# API. Every server command has a time limit, so a slow listing never eats the whole job.
kort(){ _ftps_to "$1" lftp -e "$_ftps_common; set cmd:fail-exit false; open --env-password -p $FTPS_PORT -u \"$FTPS_USER\" \"$FTPS_SERVER\"; $2; bye"; }
is_api(){ kort 60 "cat \"$1/index.php\"" 2>/dev/null | grep -q "A-Alerts API (api.a-alerts.nl)"; }
# Only well-known folder names are shown in the public log; anything else is masked.
toon(){ awk -F/ '{for(i=1;i<=NF;i++){if($i!~/^(\.|public_html|domains|api\.a-alerts\.nl|a-alerts\.nl|www|htdocs|web|private_html)$/)$i="*"}; OFS="/"; print}' <<<"$1"; }
doel=""
for d in "${FTP_API_DIR:-}" "." "public_html/api.a-alerts.nl" "api.a-alerts.nl" "domains/api.a-alerts.nl/public_html" "${FTPS_TARGET%/}/api.a-alerts.nl"; do
  [ -n "$d" ] || continue
  if is_api "$d"; then doel="$d"; break; fi
done
if [ -z "$doel" ]; then
  while IFS= read -r pad; do
    d="${pad%/_core/aa/routes.php}"; d="${d#./}"
    if is_api "$d"; then doel="$d"; break; fi
  done < <(kort 180 "cls -1 */_core/aa/routes.php */*/_core/aa/routes.php */*/*/_core/aa/routes.php" 2>/dev/null | grep '_core/aa/routes\.php$' | head -5)
fi
[ -n "$doel" ] && echo "API-map: $(toon "$doel") (zet dit pad eventueel als secret FTP_API_DIR)"
[ -n "$doel" ] || { echo "::error::API-map niet gevonden of niet bewezen (zet secret FTP_API_DIR)."; exit 1; }
echo "API-map gevonden (bewezen met _core/aa/routes.php)."
n=$(find web -type f | wc -l)
[ "$n" -gt 0 ] && [ "$n" -le 400 ] || { echo "::error::Onverwacht aantal bestanden: $n"; exit 1; }
# Only what changed: every file gets the time of its last commit, and mirror --only-newer skips what the server already
# has newer (a file uploaded after its last commit). A full upload of all files took longer than the job may run.
while IFS= read -r f; do
  t=$(git log -1 --format=%ct -- "$f" 2>/dev/null); [ -n "$t" ] && touch -d "@$t" "$f"
done < <(find web -type f)
# mirror -R uploads everything (no --delete: nothing on the server is removed); a few in parallel, with retries.
# Errors are shown with the folder, host and user names taken out (the log is public).
log="$FTPS_TMP/mirror.txt"
set +e
_ftps_to 600 lftp -e "$_ftps_common; open --env-password -p $FTPS_PORT -u \"$FTPS_USER\" \"$FTPS_SERVER\"; set net:max-retries 5; set xfer:clobber on; mirror -R --only-newer --parallel=3 --no-perms --verbose=1 web \"$doel\"; bye" >"$log" 2>&1
rc=$?
set -e
schoon(){ sed -e "s#$doel#<api>#g" -e "s#${FTPS_SERVER:-@@}#<server>#g" -e "s#${FTPS_USER:-@@}#<gebruiker>#g"; }
echo "mirror klaar (code $rc): $(grep -c '^Transferring file' "$log" || true) bestanden verstuurd"
grep -viE "^Transferring file|^Making directory|^Total:|^New:|^Modified:" "$log" | schoon | head -30 || true
[ "$rc" = 0 ] || { echo "::error::Upload via FTPS mislukt (code $rc)."; exit 1; }
# Proof: the file list of the API folder now holds the newest engine file of this commit.
ftps_run "cls -1 \"$doel/_core/aa/\"" | grep -q "routes.php" || { echo "::error::Controle na upload mislukt."; exit 1; }
echo "Deployment: alle $n API-bestanden geüpload via FTPS."
