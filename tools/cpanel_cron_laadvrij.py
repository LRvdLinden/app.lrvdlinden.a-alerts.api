#!/usr/bin/env python3
"""Cronjob van Laadvrij (laadvrij.lrvdlinden.app) op dezelfde hosting: bekijken en, met MODUS=toevoegen, alleen die ene regel
toevoegen als hij ontbreekt. Wijzigt of verwijdert nooit een bestaande regel. Toont alleen regels van Laadvrij en Stats."""
import json, os, re, ssl, time, urllib.error, urllib.parse, urllib.request

USER = os.getenv("VIMEXX_CPANEL_USERNAME", "")
TOKEN = os.getenv("VIMEXX_CPANEL_API_TOKEN", "")
MODUS = os.getenv("MODUS", "bekijken")
if not USER or not TOKEN:
    raise SystemExit("CPANEL_SECRETS_ONTBREKEN")
BASIS = "https://cpanel04.zxcs.nl:2083"
HEAD = {"Authorization": f"cpanel {USER}:{TOKEN}", "Accept": "application/json"}
CTX = ssl.create_default_context()


def haal(url, data=None, pogingen=5):
    for i in range(pogingen):
        try:
            req = urllib.request.Request(url, data=data, headers=HEAD, method="POST" if data else "GET")
            with urllib.request.urlopen(req, context=CTX, timeout=30) as r:
                return json.load(r)
        except (urllib.error.URLError, TimeoutError, ValueError, OSError) as e:
            fout = getattr(e, "code", type(e).__name__)
            print("  poging", i + 1, "mislukt:", fout)
            time.sleep(8)
    raise SystemExit("CPANEL_NIET_BEREIKBAAR")


def uapi(pad, **q):
    d = haal(f"{BASIS}/execute/{pad}?{urllib.parse.urlencode(q)}")
    d = d.get("result", d)
    return d.get("data") if d.get("status") else None


def cp2(fn, pogingen=5, **p):
    form = {"cpanel_jsonapi_user": USER, "cpanel_jsonapi_apiversion": "2", "cpanel_jsonapi_module": "Cron", "cpanel_jsonapi_func": fn, **p}
    r = haal(BASIS + "/json-api/cpanel", urllib.parse.urlencode(form).encode(), pogingen).get("cpanelresult", {})
    if r.get("event", {}).get("result") != 1:
        raise SystemExit("CRON_API_" + fn + "_GEWEIGERD")
    return [x for x in r.get("data", []) if isinstance(x, dict)]


def lijst():
    return [x for x in cp2("listcron") if x.get("command")]


def toon(rijen):
    n = 0
    for x in rijen:
        c = str(x["command"])
        if re.search(r"laadvrij|stats\.lrvdlinden", c):
            n += 1
            print("  ", *(x.get(k) for k in ("minute", "hour", "day", "month", "weekday")), re.sub(r"(key=)[^\s\"'&]+", r"\1***", c))
    print("  regels van Laadvrij/Stats:", n, "van", len(rijen), "in totaal")


def map_van(domein):
    d = uapi("DomainInfo/single_domain_data", domain=domein)
    d = d[0] if isinstance(d, list) and d else d
    return str((d or {}).get("documentroot", "")).rstrip("/")


def bestaat(m, naam):
    d = uapi("Fileman/list_files", dir=m, types="file")
    return any(isinstance(x, dict) and x.get("file") == naam for x in (d or []))


paden = {}
for domein, sub in (("laadvrij.lrvdlinden.app", "/beheer/api"), ("stats.lrvdlinden.app", "/api")):
    m = map_van(domein)
    ok = bool(re.fullmatch(r"/home[^/]*/[^/]+(?:/[A-Za-z0-9_.-]+)+", m)) and bestaat(m + sub, "cron.php")
    paden[domein] = m + sub + "/cron.php" if ok else ""
    print(domein, "->", m or "niet op deze hosting", "| cron.php:", "aanwezig" if ok else "NIET GEVONDEN")

print("Cronjobs nu:")
nu = lijst()
toon(nu)

if MODUS == "toevoegen":
    pad = paden["laadvrij.lrvdlinden.app"]
    if any("laadvrij" in str(x["command"]) for x in nu):
        raise SystemExit("ER_STAAT_AL_EEN_REGEL (niets gewijzigd)")
    if not pad:
        raise SystemExit("CRON_PHP_NIET_GEVONDEN (niets gewijzigd)")
    # Een enkele poging: na een time-out kan de regel er al staan; de lijst hieronder laat dat zien.
    cp2("add_line", 1, command=f"/usr/local/bin/php -q {pad} >/dev/null 2>&1 # laadvrij-cron", minute="*", hour="*", day="*", month="*", weekday="*")
    print("Na toevoegen:")
    na = lijst()
    toon(na)
    if len(na) != len(nu) + 1:
        raise SystemExit("ONVERWACHT_AANTAL_REGELS")
print("KLAAR")
