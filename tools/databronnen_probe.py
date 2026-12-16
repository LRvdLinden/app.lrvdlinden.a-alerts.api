#!/usr/bin/env python3
"""Probe of all databronnen endpoints with the app token: prints per endpoint/tab the status and counts (no secrets)."""
import json,os,sys,time,hmac,hashlib,urllib.request,urllib.parse
K=os.getenv("AALERTS_KEY","");B="https://api.a-alerts.nl/"
if not K:sys.exit("NO_KEY")
def get(p,q=None):
    u=B+p+("?"+urllib.parse.urlencode(q) if q else "")
    pl="a.%d"%int(time.time());tok=pl+"."+hmac.new(K.encode(),pl.encode(),hashlib.sha256).hexdigest()
    r=urllib.request.Request(u,headers={"X-AAlerts-Token":tok,"User-Agent":"A-Alerts-probe/1"})
    try:
        with urllib.request.urlopen(r,timeout=60) as x:return x.status,json.loads(x.read() or b"null")
    except urllib.error.HTTPError as e:
        try:return e.code,json.loads(e.read() or b"null")
        except Exception:return e.code,None
    except Exception as e:return 0,str(e)
def tel(d):
    if not isinstance(d,dict):return f"type={type(d).__name__}"
    k=d.get("kerncijfers") or [];r=d.get("reeksen") or [];v=d.get("verdelingen") or [];it=d.get("items");kaart=d.get("kaart") or {}
    kn=sum(1 for x in k if isinstance(x,dict) and x.get("waarde") is not None)
    rp=sum(len(x.get("punten") or []) for x in r if isinstance(x,dict))
    vi=sum(len(x.get("items") or []) for x in v if isinstance(x,dict))
    return f"beschikbaar={d.get('beschikbaar')} kern={kn}/{len(k)} reeksen={len(r)}({rp}p) verdeling={len(v)}({vi}) items={len(it) if isinstance(it,list) else it} kaart={len(kaart.get('features') or []) if isinstance(kaart,dict) else '-'} heatmap={'ja' if d.get('heatmap') else 'nee'} tabel={'ja' if d.get('tabel') else 'nee'} reden={str(d.get('reden'))[:80]} keys={sorted(d.keys())[:25]}"
s,src=get("v1/statistics/sources");print("SOURCES",s,type(src).__name__, (list(src.keys()) if isinstance(src,dict) else ''))
lijst=src.get("bronnen") if isinstance(src,dict) else src
if isinstance(src,dict) and lijst is None:
    for k,v in src.items():
        if isinstance(v,list):lijst=v;break
for b in lijst or []:
    print("BRON",b.get("id"),b.get("categorie"),"beschikbaar=",b.get("beschikbaar"),"status=",b.get("status"),"tabs=",[(t.get("id"),t.get("beschikbaar")) for t in b.get("tabs") or []])
paden={"p2000":"v1/statistics/p2000","politie":"v1/police/statistics","brandweer":"v1/fire/statistics","ambulance":"v1/ambulance/statistics","helikopters":"v1/helicopters/statistics"}
tabs={"p2000":["overzicht","politie","brandweer","ambulance","overige","prioriteiten","locaties","trends"],
"politie":["overzicht","criminaliteit","diefstal","inbraken","geweld","overlast","reactietijden","wijken","trends","kaart"],
"brandweer":["overzicht","incidenten","branden","hulpverlening","opkomsttijden","kazernes","materieel","personeel","bijzonder","trends","kaart"],
"ambulance":["overzicht","inzetten","urgenties","responstijden","mmt","rapid","first","standplaatsen","materieel","personeel","trends","kaart"],
"helikopters":["overzicht","lifeliner","politie","defensie","kustwacht","overige","vluchten","trends"]}
for geo in ["GM0200","VR06","NL01"]:
    s,d=get("v1/statistics/overview",{"geo":geo,"jaar":"2026"});print("OVERVIEW",geo,s,tel(d))
    for c,p in paden.items():
        for t in tabs[c]:
            s,d=get(p,{"tab":t,"geo":geo,"jaar":"2026"});print("STAT",geo,c,t,s,tel(d))
    for t in ["","politie","brandweer","ambulance","mmt","overig"]:
        q={"geo":geo};
        if t:q["type"]=t
        s,d=get("v1/emergency-services/locations",q);print("LOC",geo,t or "alle",s,tel(d))
for p,q in [("v1/regions",{"niveau":"gemeente"}),("v1/regions",{"niveau":"wijk","parent":"GM0200"}),("v1/police/news",{}),("v1/police/missing-persons",{}),("v1/police/wanted",{}),("v1/safety-regions",{}),("v1/safety-regions/incidents",{"regio":"VR06"})]:
    s,d=get(p,q);n=len(d) if isinstance(d,list) else {k:(len(v) if isinstance(v,list) else v) for k,v in (d or {}).items()} if isinstance(d,dict) else d
    print("LIST",p,q,s,str(n)[:300])
if os.getenv("DUMP"):
    for p,q in [("v1/emergency-services/locations",{"geo":"GM0200"}),("v1/fire/statistics",{"tab":"kazernes","geo":"GM0200"}),("v1/ambulance/statistics",{"tab":"standplaatsen","geo":"GM0200"}),("v1/statistics/overview",{"geo":"GM0200","jaar":"2026"}),("v1/police/statistics",{"tab":"overzicht","geo":"GM0200","jaar":"2026"}),("v1/police/statistics",{"tab":"kaart","geo":"GM0200"}),("v1/helicopters/statistics",{"tab":"overzicht","geo":"NL01"}),("v1/statistics/p2000",{"tab":"overzicht","geo":"GM0200"}),("v1/police/news",{}),("v1/safety-regions/incidents",{"regio":"VR06","per_pagina":"2"}),("v1/statistics/sources",{})]:
        s,d=get(p,q)
        if isinstance(d,dict) and isinstance(d.get("kaart"),dict):d["kaart"]["features"]=(d["kaart"].get("features") or [])[:2]
        if isinstance(d,dict) and isinstance(d.get("items"),list):d["items"]=d["items"][:2]
        if isinstance(d,dict) and isinstance(d.get("bronnen"),list):d["bronnen"]=d["bronnen"][:3]
        print("DUMP",p,json.dumps(q),json.dumps(d,ensure_ascii=False)[:200000])
