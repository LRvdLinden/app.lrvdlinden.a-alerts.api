#!/usr/bin/env python3
"""Zet hectometerpaal.lrvdlinden.app online via de cPanel-API (HTTPS). Raakt alleen de map van dat subdomein en de
privémap hectometerpaal-prive ernaast. Stopt zonder iets te wijzigen als die map een andere site bevat.
Gebruik: python3 tools/hectometerpaal_deploy.py <map web>"""
import hashlib, io, json, os, pathlib, re, ssl, sys, time, urllib.error, urllib.parse, urllib.request, uuid, zipfile

DOMEIN = "hectometerpaal.lrvdlinden.app"
USER, TOKEN = os.getenv("VIMEXX_CPANEL_USERNAME", "").strip(), os.getenv("VIMEXX_CPANEL_API_TOKEN", "").strip()
if not USER or not TOKEN: raise SystemExit("::error::cPanel-secrets ontbreken")
WEB = pathlib.Path(sys.argv[1])
if not (WEB / "_lib/kern.php").is_file() or not (WEB / ".htaccess").is_file(): raise SystemExit("::error::Dit is niet de map web van Hectometerpaal")
BASIS = "https://cpanel04.zxcs.nl:2083"
CTX = ssl.create_default_context()
UA = "Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36"


def haal(url, data=None, soort=None, pogingen=4, kop=True):
    for i in range(pogingen):
        h = {"Accept": "application/json", "User-Agent": UA}
        if kop: h["Authorization"] = f"cpanel {USER}:{TOKEN}"
        if soort: h["Content-Type"] = soort
        try:
            with urllib.request.urlopen(urllib.request.Request(url, data=data, headers=h), context=CTX, timeout=90) as r: return r.read()
        except (urllib.error.URLError, TimeoutError, OSError) as e:
            print("  poging", i + 1, "mislukt:", getattr(e, "code", type(e).__name__), flush=True)
            if i == pogingen - 1: raise SystemExit("::error::cPanel niet bereikbaar vanaf deze runner")
            time.sleep(6 * (i + 1))


def uapi(pad, data=None, soort=None, **q):
    d = json.loads(haal(f"{BASIS}/execute/{pad}" + ("?" + urllib.parse.urlencode(q) if q else ""), data, soort))
    d = d.get("result") or d
    return d.get("data") if d.get("status") and not d.get("errors") else None


def fileop(op, bron, doel="", **extra):
    f = {"cpanel_jsonapi_user": USER, "cpanel_jsonapi_apiversion": "2", "cpanel_jsonapi_module": "Fileman", "cpanel_jsonapi_func": "fileop", "op": op, "sourcefiles": bron, "destfiles": doel, "doubledecode": "0", **extra}
    r = json.loads(haal(BASIS + "/json-api/cpanel", urllib.parse.urlencode(f).encode(), "application/x-www-form-urlencoded")).get("cpanelresult", {})
    rij = [x for x in r.get("data", []) if isinstance(x, dict)]
    return r.get("event", {}).get("result") == 1 and bool(rij) and all(x.get("result") in (1, "1") for x in rij)


def mkdir(ouder, naam):
    f = {"cpanel_jsonapi_user": USER, "cpanel_jsonapi_apiversion": "2", "cpanel_jsonapi_module": "Fileman", "cpanel_jsonapi_func": "mkdir", "path": ouder, "name": naam, "permissions": "0700"}
    haal(BASIS + "/json-api/cpanel", urllib.parse.urlencode(f).encode(), "application/x-www-form-urlencoded")


def inhoud(m):
    d = uapi("Fileman/list_files", dir=m, types="file|dir", show_hidden="1")
    return None if d is None else {x["file"] for x in d if isinstance(x, dict) and x.get("file")}


def upload(m, naam, data):
    g = "----hp" + uuid.uuid4().hex
    b = (f'--{g}\r\nContent-Disposition: form-data; name="dir"\r\n\r\n{m}\r\n--{g}\r\nContent-Disposition: form-data; name="overwrite"\r\n\r\n1\r\n'
         f'--{g}\r\nContent-Disposition: form-data; name="file-1"; filename="{naam}"\r\nContent-Type: application/octet-stream\r\n\r\n').encode() + data + f"\r\n--{g}--\r\n".encode()
    d = uapi("Fileman/upload_files", b, "multipart/form-data; boundary=" + g)
    if not isinstance(d, dict) or not d.get("succeeded"): raise SystemExit(f"::error::Uploaden van {naam} is geweigerd")


d = uapi("DomainInfo/single_domain_data", domain=DOMEIN)
d = d[0] if isinstance(d, list) and d else d
root = str((d or {}).get("documentroot", "")).rstrip("/")
if not re.fullmatch(r"/home[^/]*/[^/]+(?:/[\w.-]+)*/[\w.-]*hectometerpaal[\w.-]*", root): raise SystemExit("::error::De map van het subdomein is niet herkend, niets gewijzigd")
ouder = root.rsplit("/", 1)[0]
nu = inhoud(root)
if nu is None: raise SystemExit("::error::De map van het subdomein is niet te lezen, niets gewijzigd")
eigen = "_lib" in nu and "kern.php" in (inhoud(root + "/_lib") or set())
vreemd = nu - {"cgi-bin", ".well-known", ".ftpquota", ".htaccess", "error_log", ".user.ini", "php.ini", ".", ".."}
if vreemd and not eigen: raise SystemExit(f"::error::Er staat al iets anders in de map van het subdomein ({len(vreemd)} items), niets gewijzigd")
print("Map van het subdomein:", "bestaande versie van Hectometerpaal" if eigen else "leeg")
for v in uapi("LangPHP/php_get_vhost_versions") or []:
    if isinstance(v, dict) and v.get("vhost") == DOMEIN: print("::notice::PHP-versie:", v.get("version"))

# staan er op de site al nieuwere palen (maandelijkse bijwerking), dan blijven die staan
data_mee = True
if eigen:
    try:
        live = json.loads(haal(f"https://{DOMEIN}/data/versie.json", pogingen=1, kop=False))["datum"]
        data_mee = json.loads((WEB / "data/versie.json").read_text())["datum"] >= live
    except (SystemExit, ValueError, KeyError): pass
buf, n = io.BytesIO(), 0
with zipfile.ZipFile(buf, "w", zipfile.ZIP_DEFLATED) as z:
    for p in sorted(WEB.rglob("*")):
        r = p.relative_to(WEB)
        if p.is_symlink() or not p.is_file() or r.name == "config.php" or (r.parts[0] == "data" and not data_mee): continue
        i = zipfile.ZipInfo(str(r), time.localtime()[:6]); i.external_attr = 0o100644 << 16; i.compress_type = zipfile.ZIP_DEFLATED
        z.writestr(i, p.read_bytes()); n += 1
# de ondertekende APK uit de nieuwste uitgave van de app, alleen als het controlegetal klopt
APK = WEB.parent / "apk"
if (APK / "paalvinder.apk").is_file() and (APK / "android.json").is_file():
    a, j = (APK / "paalvinder.apk").read_bytes(), json.loads((APK / "android.json").read_text())
    if hashlib.sha256(a).hexdigest() != j.get("sha256"): raise SystemExit("::error::De APK past niet bij android.json, niets gewijzigd")
    with zipfile.ZipFile(buf, "a") as z:
        for naam, b in (("paalvinder.apk", a), ("android.json", (APK / "android.json").read_bytes())):
            i = zipfile.ZipInfo("download/" + naam, time.localtime()[:6]); i.external_attr = 0o100644 << 16; z.writestr(i, b)
    print("::notice::APK", j["versionName"], j["versionCode"])
print(f"{n} bestanden, {buf.tell() / 1e6:.1f} MB", "" if data_mee else "(palen op de site zijn nieuwer en blijven staan)", flush=True)

# privémap voor instellingen, cache en tellingen; de ZIP gaat hier tijdelijk in
prive = ouder + "/hectometerpaal-prive"
if inhoud(prive) is None: mkdir(ouder, "hectometerpaal-prive")
if inhoud(prive) is None: raise SystemExit("::error::De privémap kon niet worden gemaakt")
upload(prive, ".htaccess", b"Require all denied\n")
# de instellingen (config.php) komen uit de secrets-repo, workflow Hectometerpaal config; hier blijven ze onaangeroerd

naam = "hp-" + uuid.uuid4().hex + ".zip"
upload(prive, naam, buf.getvalue())
ok = fileop("extract", f"{prive}/{naam}", root)
fileop("unlink", f"{prive}/{naam}")
na = inhoud(root) or set()
if not {"index.php", "_lib", "assets", "data", ".htaccess"} <= na: raise SystemExit("::error::Uitpakken is niet gelukt")
print("Uitgepakt" if ok else "Uitgepakt (cPanel gaf geen bevestiging, de bestanden staan er)")


# minuuttaak voor pushmeldingen: alleen toevoegen als hij ontbreekt. Andere taken blijven ongemoeid, dat wordt nageteld.
def cron(fn, **p):
    f = {"cpanel_jsonapi_user": USER, "cpanel_jsonapi_apiversion": "2", "cpanel_jsonapi_module": "Cron", "cpanel_jsonapi_func": fn, **p}
    r = json.loads(haal(BASIS + "/json-api/cpanel", urllib.parse.urlencode(f).encode(), "application/x-www-form-urlencoded", 1 if p else 4)).get("cpanelresult", {})
    if r.get("event", {}).get("result") != 1: raise SystemExit("::error::De minuuttaak kon niet worden gelezen of gezet; de site staat wel online")
    return sorted(str(x["command"]) for x in r.get("data", []) if isinstance(x, dict) and x.get("command"))


pad = root + "/cron.php"
voor = cron("listcron")
if any(pad in c for c in voor): print("Minuuttaak staat er al")
else:
    cron("add_line", command=f"/usr/local/bin/php -q {pad} >/dev/null 2>&1 # hectometerpaal-cron", minute="*", hour="*", day="*", month="*", weekday="*")
    na = cron("listcron")
    if len(na) != len(voor) + 1 or any(c not in na for c in voor): raise SystemExit("::error::Onverwacht aantal taken na het toevoegen")
    print("::notice::Minuuttaak toegevoegd;", len(voor), "andere taken ongewijzigd")
