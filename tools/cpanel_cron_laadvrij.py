#!/usr/bin/env python3
"""Cronjob van Laadvrij (laadvrij.lrvdlinden.app) op dezelfde hosting. MODUS: bekijken (wijzigt niets), toevoegen (alleen als hij
ontbreekt), herstellen (alleen het pad van de ene Laadvrij-regel, en alleen als dat pad niet bestaat). Andere cronjobs worden
nooit gewijzigd; stats = de cronjob van stats.lrvdlinden.app (elke 15 minuten) toevoegen als hij ontbreekt. Na elke wijziging wordt dat gecontroleerd. Toont alleen regels van Laadvrij en Stats."""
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

if MODUS == "bekijken" and paden["stats.lrvdlinden.app"]:
    # Laatste keer dat Stats zijn databases bijwerkte (alleen naam en tijd, nooit inhoud).
    web = paden["stats.lrvdlinden.app"].rsplit("/api/", 1)[0]
    ouder = web.rsplit("/", 1)[0]
    mappen = [web, ouder, ouder.rsplit("/", 1)[0]]
    for m in list(mappen):
        for x in uapi("Fileman/list_files", dir=m, types="dir", show_hidden="1") or []:
            if isinstance(x, dict) and "stats" in str(x.get("file", "")):
                mappen.append(m + "/" + x["file"])
    for m in dict.fromkeys(mappen):
        for x in uapi("Fileman/list_files", dir=m, types="file", show_hidden="1") or []:
            if isinstance(x, dict) and re.fullmatch(r"stats-[\w-]+\.sqlite(-wal)?", str(x.get("file", ""))):
                print("  bijgewerkt", time.strftime("%d-%m %H:%M:%S UTC", time.gmtime(int(x.get("mtime") or 0))), x["file"])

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
if MODUS == "herstellen":
    pad = paden["laadvrij.lrvdlinden.app"]
    mijn = [x for x in nu if re.search(r"/laadvrij\.lrvdlinden\.app/beheer/api/cron\.php", str(x["command"]))]
    if not pad or len(mijn) != 1:
        raise SystemExit("NIET_EENDUIDIG (niets gewijzigd)")
    oud = str(mijn[0]["command"])
    m = re.search(r"\S+/beheer/api/cron\.php", oud)
    if m.group(0) == pad:
        raise SystemExit("PAD_KLOPT_AL (niets gewijzigd)")
    if bestaat(m.group(0).rsplit("/", 1)[0], "cron.php"):
        raise SystemExit("OUDE_PAD_BESTAAT_OOK (niets gewijzigd)")
    print("Oude pad bestaat niet op de hosting; pad herstellen.")
    velden = {k: str(mijn[0][k]) for k in ("minute", "hour", "day", "month", "weekday")}
    cp2("edit_line", 1, linekey=str(mijn[0]["linekey"]), command=oud.replace(m.group(0), pad), **velden)
    na = lijst()
    print("Na herstellen:")
    toon(na)
    rest = lambda r: sorted(str(x["command"]) for x in r if "laadvrij" not in str(x["command"]))
    if len(na) != len(nu) or rest(na) != rest(nu) or not any(pad in str(x["command"]) for x in na):
        raise SystemExit("ONVERWACHT_RESULTAAT")
    print("Andere cronjobs ongewijzigd:", len(rest(na)))
if MODUS == "stats":
    pad = paden["stats.lrvdlinden.app"]
    if any("stats.lrvdlinden" in str(x["command"]) for x in nu):
        raise SystemExit("ER_STAAT_AL_EEN_REGEL (niets gewijzigd)")
    if not pad:
        raise SystemExit("CRON_PHP_NIET_GEVONDEN (niets gewijzigd)")
    cp2("add_line", 1, command=f"/usr/local/bin/php -q {pad} >/dev/null 2>&1", minute="*/15", hour="*", day="*", month="*", weekday="*")
    na = lijst()
    print("Na toevoegen:")
    toon(na)
    oud, nieuw = (sorted(str(x["command"]) for x in r) for r in (nu, na))
    if len(nieuw) != len(oud) + 1 or any(c not in nieuw for c in oud):
        raise SystemExit("ONVERWACHT_RESULTAAT")
    print("Andere cronjobs ongewijzigd:", len(oud))
print("KLAAR")
