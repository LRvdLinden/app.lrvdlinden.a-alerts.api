#!/usr/bin/env python3
"""Maakt web/_core/aa/data/veiligheidsregios.json voor GET /v1/veiligheidsregios.

Bron: CBS gebiedsindelingen (PDOK WFS), laag veiligheidsregio_gegeneraliseerd. Alleen buitenringen,
vereenvoudigd met Douglas-Peucker, punten [lat, lon] met 4 decimalen, kleine eilandjes weg,
een labelpunt binnen de grootste ring en een vaste kleur per regio (buurregio's verschillen duidelijk).
Gebruik: python3 tools/veiligheidsregios_maken.py [jaar]   (standaard 2025)
"""
import json, math, sys, urllib.request, os

JAAR = sys.argv[1] if len(sys.argv) > 1 else "2025"
URL = (f"https://service.pdok.nl/cbs/gebiedsindelingen/{JAAR}/wfs/v1_0?service=WFS&version=2.0.0&request=GetFeature"
       "&typeNames=gebiedsindelingen:veiligheidsregio_gegeneraliseerd&outputFormat=application/json&srsName=EPSG:4326")
UIT = os.path.join(os.path.dirname(__file__), "..", "web", "_core", "aa", "data", "veiligheidsregios.json")
TOL = 0.0012          # graden breedte (~130 m)
MIN_OPP = 0.0004      # graden^2 (~3 km^2): kleinere eilandjes vallen weg (behalve de grootste ring)
COS = math.cos(math.radians(52.2))

# 25 goed onderscheidbare kleuren; de toewijzing hieronder zorgt dat buurregio's ver uit elkaar liggen.
PALET = ["#2F6FDE", "#E0452B", "#2E9E52", "#9B4DCA", "#E8A317", "#159FA8", "#D6337A", "#6B8E23",
         "#C0612B", "#3D4FB8", "#B8860B", "#1F8A70", "#E25D9A", "#5A6E7F", "#8F3B1D", "#4C9BE8",
         "#A23E9E", "#73A942", "#D9822B", "#2B5F75", "#C23B3B", "#7A5CC2", "#3FA34D", "#B5527A", "#8A6D1E"]


def dp(pts, tol):
    if len(pts) < 3:
        return pts
    keep = [False] * len(pts); keep[0] = keep[-1] = True; stack = [(0, len(pts) - 1)]
    while stack:
        a, b = stack.pop(); ax, ay = pts[a][0] * COS, pts[a][1]; bx, by = pts[b][0] * COS, pts[b][1]
        dx, dy = bx - ax, by - ay; n = math.hypot(dx, dy); best, idx = -1.0, -1
        for i in range(a + 1, b):
            px, py = pts[i][0] * COS, pts[i][1]
            d = abs(dy * (px - ax) - dx * (py - ay)) / n if n else math.hypot(px - ax, py - ay)
            if d > best: best, idx = d, i
        if best > tol:
            keep[idx] = True; stack += [(a, idx), (idx, b)]
    return [p for p, k in zip(pts, keep) if k]


def opp(r):
    return abs(sum(r[i][0] * r[i - 1][1] - r[i - 1][0] * r[i][1] for i in range(len(r)))) / 2 * COS


def binnen(r, x, y):
    c = False; j = len(r) - 1
    for i in range(len(r)):
        xi, yi = r[i]; xj, yj = r[j]
        if (yi > y) != (yj > y) and x < (xj - xi) * (y - yi) / (yj - yi) + xi: c = not c
        j = i
    return c


def randafstand(r, x, y):
    best = 1e9
    for i in range(len(r)):
        (x1, y1), (x2, y2) = r[i - 1], r[i]
        ax, ay, bx, by, px = x1 * COS, y1, x2 * COS, y2, x * COS
        dx, dy = bx - ax, by - ay; t = max(0, min(1, ((px - ax) * dx + (y - ay) * dy) / (dx * dx + dy * dy or 1)))
        best = min(best, math.hypot(px - ax - t * dx, y - ay - t * dy))
    return best


def labelpunt(r):
    xs = [p[0] for p in r]; ys = [p[1] for p in r]; best = None
    for i in range(1, 40):
        for j in range(1, 40):
            x = min(xs) + (max(xs) - min(xs)) * i / 40; y = min(ys) + (max(ys) - min(ys)) * j / 40
            if binnen(r, x, y):
                d = randafstand(r, x, y)
                if not best or d > best[0]: best = (d, x, y)
    return best[1], best[2]


def main():
    data = json.load(urllib.request.urlopen(URL, timeout=120))
    regios = []
    for f in sorted(data["features"], key=lambda f: int(f["properties"]["statcode"][2:])):
        g = f["geometry"]; polys = g["coordinates"] if g["type"] == "MultiPolygon" else [g["coordinates"]]
        ringen = sorted((dp(p[0], TOL) for p in polys), key=opp, reverse=True)
        ringen = [r for i, r in enumerate(ringen) if len(r) >= 4 and (i == 0 or opp(r) >= MIN_OPP)]
        x, y = labelpunt(ringen[0])
        regios.append({"nr": int(f["properties"]["statcode"][2:]), "naam": f["properties"]["statnaam"],
                       "lat": round(y, 4), "lon": round(x, 4),
                       "_ringen": ringen})
    # Buren: regio's met punten binnen ~1 km van elkaar.
    def buren(a, b):
        pa = {(round(p[0] * 50), round(p[1] * 80)) for r in a["_ringen"] for p in r}
        return any((round(p[0] * 50) + dx, round(p[1] * 80) + dy) in pa for r in b["_ringen"] for p in r for dx in (-1, 0, 1) for dy in (-1, 0, 1))
    nb = {r["nr"]: {s["nr"] for s in regios if s is not r and buren(r, s)} for r in regios}
    def rgb(h): return tuple(int(h[i:i + 2], 16) for i in (1, 3, 5))
    def verschil(a, b): return math.dist(rgb(a), rgb(b))
    vrij = list(PALET); kleur = {}
    for r in sorted(regios, key=lambda r: -len(nb[r["nr"]])):
        bezet = [kleur[n] for n in nb[r["nr"]] if n in kleur]
        k = max(vrij, key=lambda c: min((verschil(c, b) for b in bezet), default=999)); vrij.remove(k); kleur[r["nr"]] = k
    uit = {"bijgewerkt": f"CBS gebiedsindelingen {JAAR}", "bron": "CBS/PDOK gebiedsindeling veiligheidsregio's", "regios": []}
    for r in regios:
        uit["regios"].append({"nr": r["nr"], "naam": r["naam"], "kleur": kleur[r["nr"]], "lat": r["lat"], "lon": r["lon"],
                              "vlakken": [[[round(p[1], 4), round(p[0], 4)] for p in ring] for ring in r["_ringen"]]})
    tekst = json.dumps(uit, ensure_ascii=False, separators=(",", ":"))
    open(UIT, "w", encoding="utf-8").write(tekst + "\n")
    print(len(uit["regios"]), "regio's,", len(tekst) // 1024, "KB,", sum(len(v) for r in uit["regios"] for v in r["vlakken"]), "punten")


if __name__ == "__main__":
    main()
