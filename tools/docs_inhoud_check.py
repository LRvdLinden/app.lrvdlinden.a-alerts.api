#!/usr/bin/env python3
"""Logs in on /docs and checks that the new routes and sources are shown. Prints only yes/no per item, never content or secrets."""
import http.cookiejar,os,re,ssl,sys,urllib.parse,urllib.request
u=os.getenv("AALERTS_DOCS_USERNAME","");p=os.getenv("AALERTS_DOCS_PASSWORD","")
if not u or not p:sys.exit("DOCS_TEST_SECRETS_MISSING")
base="https://api.a-alerts.nl"
op=urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()),urllib.request.HTTPSHandler(context=ssl.create_default_context()))
html=op.open(base+"/docs/",timeout=20).read().decode("utf-8","replace")
csrf=re.search(r'name="csrf" value="([0-9a-f]{48})"',html)
if not csrf:sys.exit("NO_CSRF")
body=op.open(urllib.request.Request(base+"/docs/login",data=urllib.parse.urlencode({"username":u,"password":p,"csrf":csrf.group(1)}).encode(),method="POST",headers={"Content-Type":"application/x-www-form-urlencoded","Origin":base}),timeout=25).read().decode("utf-8","replace")
if 'action="/docs/logout"' not in body:sys.exit("LOGIN_FAILED")
pages={"index":body}
for r in ["GET /v1/statistics/sources","GET /v1/statistics/overview","GET /v1/police/statistics","GET /v1/police/missing-persons","GET /v1/fire/statistics","GET /v1/ambulance/statistics","GET /v1/helicopters/statistics","GET /v1/emergency-services/locations","GET /v1/safety-regions/incidents","GET /v1/regions","GET /v1/incidents/{id}/timeline","GET /v1/admin/sources","POST /v1/admin/import","GET /v1/meldingen","POST /v1/devices","GET /v1/status","GET /v1/statistics/p2000","GET /v1/police/wanted","POST /v1/admin/import/validate","GET /v1/police/crime-map","GET /v1/fire/stations","GET /v1/ambulance/stations"]:
  try:pages[r]=op.open(base+"/docs/?route="+urllib.parse.quote(r),timeout=25).read().decode("utf-8","replace")
  except Exception as e:pages[r]="";print("PAGINA_FOUT",r,type(e).__name__)
alles="\n".join(pages.values())
for k in ["/v1/statistics/sources","/v1/statistics/p2000","/v1/police/news","/v1/police/wanted","/v1/fire/statistics","/v1/ambulance/statistics","/v1/helicopters/statistics","/v1/emergency-services/locations","/v1/safety-regions","/v1/regions","/timeline","/v1/admin/sources","/v1/admin/import/validate","persalarm","push_persalarm","push_vermissing","Politie Open Data","NIPV","Beheer databronnen","Berichten","Statistieken","X-AAlerts-Token"]:
  print("DOCS_BEVAT",repr(k),k in alles)
for r,h in pages.items():print("ROUTEPAGINA",r,len(h)>1000)
