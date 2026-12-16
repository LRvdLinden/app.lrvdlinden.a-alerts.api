#!/usr/bin/env python3
"""Maakt web/_core/aa/data/regios.json voor GET /v1/regions en de filters van de statistieken (A-Alerts 2.1.1).

Bron: CBS "Gebieden in Nederland" (opendata.cbs.nl, OData, CC BY 4.0), standaard tabel 86247NED (indeling 2026):
per gemeente de CBS-code, naam, provincie, veiligheidsregio, regionale eenheid (politie), GGD-regio en het inwonertal.
Het middelpunt van een gemeente is het gemiddelde van haar woonplaatsen uit data/woonplaatsen.json.
Ambulanceregio's (RAVnn) vallen samen met de veiligheidsregio's (VRnn) en krijgen hetzelfde nummer.
Gebruik: python3 tools/regios_maken.py [tabel]   (standaard 86247NED)
"""
import json, os, sys, urllib.request

TABEL = sys.argv[1] if len(sys.argv) > 1 else "86247NED"
URL = (f"https://opendata.cbs.nl/ODataApi/OData/{TABEL}/TypedDataSet?$format=json&$select="
       "RegioS,Naam_2,Code_28,Naam_29,Code_48,Naam_49,Code_30,Naam_31,Code_16,Naam_17,Inwonertal_56")
HIER = os.path.dirname(os.path.abspath(__file__))
DATA = os.path.join(HIER, "..", "web", "_core", "aa", "data")


def lees(url):
    with urllib.request.urlopen(urllib.request.Request(url, headers={"User-Agent": "A-Alerts/2.1 (+https://a-alerts.nl)"}), timeout=60) as r:
        return json.load(r)


def main():
    rijen = lees(URL)["value"]
    wp = json.load(open(os.path.join(DATA, "woonplaatsen.json"), encoding="utf8"))
    punten = {}
    for naam, gem, lat, lon in wp:
        punten.setdefault(gem, []).append((lat, lon))
    s = lambda v: (v or "").strip()
    gemeenten, prov, vr, re_ = [], {}, {}, {}
    for r in rijen:
        code = s(r["RegioS"])
        if not code.startswith("GM"):
            continue
        naam = s(r["Naam_2"])
        pts = punten.get(naam) or []
        lat = round(sum(p[0] for p in pts) / len(pts), 4) if pts else None
        lon = round(sum(p[1] for p in pts) / len(pts), 4) if pts else None
        g = {"code": code, "naam": naam, "provincie": s(r["Code_28"]), "veiligheidsregio": s(r["Code_48"]),
             "eenheid": s(r["Code_30"]), "ggd": s(r["Code_16"]), "inwoners": r.get("Inwonertal_56"), "lat": lat, "lon": lon}
        gemeenten.append(g)
        prov[g["provincie"]] = s(r["Naam_29"])
        vr[g["veiligheidsregio"]] = s(r["Naam_49"])
        re_[g["eenheid"]] = s(r["Naam_31"])
    gemeenten.sort(key=lambda g: g["naam"])
    def groep(namen, veld):
        out = []
        for code, naam in sorted(namen.items()):
            leden = [g for g in gemeenten if g[veld] == code]
            pts = [(g["lat"], g["lon"]) for g in leden if g["lat"] is not None]
            out.append({"code": code, "naam": naam, "inwoners": sum((g["inwoners"] or 0) for g in leden),
                        "lat": round(sum(p[0] for p in pts) / len(pts), 4) if pts else None,
                        "lon": round(sum(p[1] for p in pts) / len(pts), 4) if pts else None})
        return out
    uit = {"bron": f"CBS Gebieden in Nederland ({TABEL})", "licentie": "CC BY 4.0", "indeling": TABEL,
           "provincies": groep(prov, "provincie"), "veiligheidsregios": groep(vr, "veiligheidsregio"),
           "eenheden": groep(re_, "eenheid"), "gemeenten": gemeenten}
    with open(os.path.join(DATA, "regios.json"), "w", encoding="utf8") as f:
        json.dump(uit, f, ensure_ascii=False, separators=(",", ":"))
    print(len(gemeenten), "gemeenten,", len(prov), "provincies,", len(vr), "veiligheidsregio's,", len(re_), "eenheden")


if __name__ == "__main__":
    main()
