#!/usr/bin/env python3
"""Install only A-Alerts API collector cron jobs. Does not modify unrelated crontab entries."""
import json,os,re,ssl,urllib.parse,urllib.request,urllib.error,sys
USER=os.getenv("VIMEXX_CPANEL_USERNAME","")
TOKEN=os.getenv("VIMEXX_CPANEL_API_TOKEN","")
PHP=os.getenv("AALERTS_PHP_BIN","/usr/local/bin/php")
if not USER or not TOKEN:raise SystemExit("CPANEL_SECRETS_MISSING")
if PHP not in ("/usr/local/bin/php","/usr/bin/php"):raise SystemExit("UNAPPROVED_PHP_BINARY")
CTX=ssl.create_default_context()
HEAD={"Authorization":f"cpanel {USER}:{TOKEN}","Accept":"application/json"}
def cp2(mod,fn,**params):
 form={"cpanel_jsonapi_user":USER,"cpanel_jsonapi_apiversion":"2","cpanel_jsonapi_module":mod,"cpanel_jsonapi_func":fn,**params}
 req=urllib.request.Request("https://cpanel04.zxcs.nl:2083/json-api/cpanel",data=urllib.parse.urlencode(form).encode(),headers=HEAD,method="POST")
 with urllib.request.urlopen(req,context=CTX,timeout=30) as resp:raw=json.load(resp).get("cpanelresult",{})
 if raw.get("event",{}).get("result")!=1:raise RuntimeError(mod+"/"+fn+" unavailable")
 return raw.get("data",[])
req=urllib.request.Request("https://cpanel04.zxcs.nl:2083/execute/DomainInfo/single_domain_data?domain=api.a-alerts.nl",headers=HEAD)
with urllib.request.urlopen(req,context=CTX,timeout=25) as resp:
 _antwoord=json.load(resp)
 # UAPI answers with data at the top level ("result" only exists behind some proxies).
 dom=_antwoord.get("result",_antwoord).get("data",{})
if isinstance(dom,list):dom=dom[0] if dom else {}
root=str(dom.get("documentroot","")) if isinstance(dom,dict) else ""
if not re.fullmatch(r"/home[^/]*/[^/]+/(?:[A-Za-z0-9_.-]+/)*api\.a-alerts\.nl/?",root) and not ("api.a-alerts.nl" in root and re.fullmatch(r"/home[^/]*/[^/]+/[A-Za-z0-9_.-]+(?:/[A-Za-z0-9_.-]+)*",root)):
 raise RuntimeError("ISOLATED_DOCROOT_NOT_PROVEN")
script=root.rstrip("/")+"/_core/collect.php"
known=cp2("Cron","listcron")
if not isinstance(known,list):raise RuntimeError("CRON_LIST_UNEXPECTED")
existing=[str(x.get("command","")) for x in known if isinstance(x,dict)]
jobs=[
 ("p2000","*", "*/1"),("alerts","*", "*/5"),("air","*", "*/5"),
 ("traffic","*", "*/5"),("news","*", "*/15"),("reference","*", "*/15"),("worker","*", "*/1"),("koyeb","*", "*/1"),("d1","*", "*/1"),("bronnen","*", "*/1")]
# Aircraft (positions, status, call-outs) and traffic of the own engine.
jobs+=[("heli","*", "*/1"),("verkeer","*", "*/1")]
# Status (minute bars, website check, beheer pushes) and the push outbox (sends only when PUSH_ACTIEF is "1").
jobs+=[("status","*", "*/1")]
# 2.1.1 Databronnen (police, safety regions, statistics, locations): every 5 minutes; each source keeps its own interval inside.
jobs+=[("databronnen","*", "*/5")]
# Paused groups get no cron job and an existing one is removed. p2000: the p2000.page key is personal and limited to
# a number of IP addresses; the production Worker polls it already, so a second poller from this server can lock it out.
# The first test collectors of collect.php (alerts, news, air, traffic, reference) are replaced by the engine in
# aa/ (bronnen, heli, verkeer) and are paused: they only added load (adsb.lol refuses the host when asked too often).
# Since the switch (21-11-2026) the Worker only passes requests on to this server: its mirror (worker) and the D1
# copy (d1) would read this server back, so they are paused too.
PAUSED={x for x in os.getenv("AALERTS_CRON_PAUSED","p2000,alerts,news,air,traffic,reference,worker,d1").split(",") if x}
for row in sorted([x for x in known if isinstance(x,dict)],key=lambda x:-int(x.get("count") or 0)):
 tag=re.search(r"# aalerts-api-([a-z0-9]+)\s*$",str(row.get("command","")))
 if not tag or tag.group(1) not in PAUSED:continue
 gone=cp2("Cron","remove_line",line=str(row.get("count")),linekey=str(row.get("linekey","")))
 if not isinstance(gone,list) or not any(isinstance(x,dict) and str(x.get("status"))=="1" for x in gone):
  raise RuntimeError("CRON_REMOVE_FAILED_"+tag.group(1))
 print("CRON_REMOVED",tag.group(1))
for group,hour,minute in jobs:
 if group in PAUSED:
  print("CRON_PAUSED",group)
  continue
 # Every group with its own script in web/_core/aa/<group>.php runs that script; the others run collect.php <group>.
 target=(root.rstrip("/")+"/_core/aa/"+group+".php") if os.path.isfile(os.path.join(os.path.dirname(os.path.abspath(__file__)),"..","web","_core","aa",group+".php")) and group not in ("lucht",) else script+" "+group
 command=PHP+" -q "+target+" >/dev/null 2>&1 # aalerts-api-"+group
 if command in existing:
  print("CRON_EXISTS",group)
  continue
 # Stop rather than duplicating a cron that was configured with different binary/path.
 if any("aalerts-api-"+group in x for x in existing):raise RuntimeError("CRON_CONFLICT_"+group)
 result=cp2("Cron","add_line",command=command,day="*",hour=hour,minute=minute,month="*",weekday="*")
 if not isinstance(result,list) or not result or not any(isinstance(x,dict) and str(x.get("status"))=="1" for x in result):
  raise RuntimeError("CRON_CREATE_FAILED_"+group)
 print("CRON_CREATED",group)
print("CRON_SETUP_COMPLETED")
