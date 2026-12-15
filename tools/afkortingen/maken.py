import re,json,sys,subprocess
import os
D=os.path.dirname(os.path.abspath(__file__))+"/"
def load(f):
  f=f if f.startswith('/') else D+f
  d={}
  for l in open(f):
    l=l.rstrip('\n')
    if l: k,nl,en=l.split('|'); d[k]=(nl,en)
  return d
T=load('tokens.txt'); S=load('suf.txt')
codes=list(dict.fromkeys(x.strip() for x in open(D+'codes.txt').read().strip().replace('‐','-').split('|')))
have=set(json.loads(subprocess.check_output(['php','-r','require "'+D+'../../web/_core/aa/afkortingen.php"; echo json_encode(array_column(array_filter(aaAfkortingen()["items"],fn($i)=>$i["in_tekst"]??true),"term"));'])))
haveU={h.upper() for h in have}
MAN={
 'A0':None,'A1':None,'A2':None,'B1':None,'B2':None,'PRIO1':None,'PRIO2':None,'PRIO3':None,'GRIP':None,
 'A1 (OMS)':('Automatische brandmelding met de hoogste prioriteit: een handmelder of sprinkler is afgegaan.','Automatic fire alarm, highest priority: manual call point or sprinkler.'),
 'A2 (OMS)':('Automatische brandmelding van een rookmelder of sprinkler.','Automatic fire alarm from a smoke detector or sprinkler.'),
 'A3 (OMS)':('Automatische melding van een andere installatie, zoals gas- of ammoniakdetectie, gasblussing of inbraak.','Automatic alarm from another system, such as gas detection or intrusion.'),
 'A1 (Ambulance)':('Ambulance met spoed, met zwaailicht en sirene.','Ambulance with lights and sirens.'),
 'A2 (Ambulance)':('Ambulance met spoed, zonder zwaailicht en sirene.','Urgent ambulance without lights and sirens.'),
 'BR 1':('Brandmelding met hoge urgentie.','Fire call, high urgency.'),
 'BR 2':('Brandmelding met normale urgentie.','Fire call, normal urgency.'),
 'BR 3':('Brandmelding met lage urgentie.','Fire call, low urgency.'),
 'GRIP 1':('Opschaling ter plaatse: de hulpdiensten werken samen in een CoPI.','Scale-up on scene: services work together in an on-scene team.'),
 'GRIP 2':('Regionale opschaling: ook het regionale crisisteam (ROT) doet mee.','Regional scale-up with the regional crisis team.'),
 'GRIP 3':('Opschaling waarbij de burgemeester met een beleidsteam meebeslist.','Scale-up with the mayor and a policy team.'),
 'GRIP 4':('Opschaling over meerdere gemeenten met het regionale beleidsteam.','Scale-up across municipalities with the regional policy team.'),
 'CVA <3> 3 UUR':('Beroerte waarbij het verschil telt of de klachten korter of langer dan 3 uur geleden begonnen.','Stroke where onset within or beyond 3 hours matters.'),
 'CA Dienst':('Chemisch adviesdienst: adviseert bij incidenten met chemische stoffen.','Chemical advisory service.'),
 'CHIR/ORTHO':('Chirurgie of orthopedie: behandeling van botten en gewrichten.','Surgery or orthopaedics.'),
 'AC-B':('Algemeen commandant brandweer in het regionale crisisteam.','Fire service commander in the regional crisis team.'),
 'AC-CC':('Algemeen commandant crisiscommunicatie in het regionale crisisteam.','Crisis communication commander in the regional team.'),
 'AC-HB':('Algemeen commandant van het havenbedrijf.','Port authority commander.'),
 'C-VE':('Coördinator verkenningseenheden.','Reconnaissance coordinator.'),
 'VL-U':('Voorlichtingsunit.','Public information unit.'),
 'O-BAC / MPL':('Officier van het brandweeractiecentrum of meetplanleider.','Fire action centre officer or measurement plan leader.'),
 'AS/SBV':('Autospuit die ook schuim kan blussen.','Pumper with foam capability.'),
 'VC-BT':('Autospuit die ook schuim kan blussen.','Pumper with foam capability.'),
 'SLH+DPA':('Slangencontainer samen met een dompelpompaanhanger.','Hose container with a submersible pump trailer.'),
 'TS - VEB':('Tankautospuit die ook als verkenningseenheid werkt.','Fire engine used as a reconnaissance unit.'),
 'PM HSNS':('Personeel- en materieelwagen van het spoorteam voor hoog- en normaalspanning.','Crew vehicle of the rail voltage team.'),
 'TS-T-#NB':('Terreinvaardige tankautospuit voor natuurbranden, in een afwijkende uitvoering.','Special all-terrain wildfire engine.'),
 'TS-RO':('Tankautospuit die ook bij rellen en ordeverstoringen kan worden ingezet.','Fire engine equipped for riots.'),
 'TS-SK':('Tankautospuit met extra slagkracht.','Fire engine with extra capacity.'),
 'COH-B':('Commandocontainer voor de bestrijding van tank(put)branden.','Command container for storage tank fires.'),
 'DA-AC-B':('Dienstauto van de algemeen commandant brandweer.','Car of the fire service commander.'),
 'DV-AC-B':('Dienstvoertuig van de algemeen commandant brandweerzorg.','Vehicle of the fire service commander.'),
 'DV-AC':('Dienstvoertuig van de algemeen commandant.','Vehicle of the general commander.'),
 'CVD-G':('Commandant van dienst geneeskundige zorg.','Medical commander on duty.'),
 'VC-2':('Verbindings- en commandowagen.','Command and communications vehicle.'),
 'VC-3':('Verbindings- en commandowagen.','Command and communications vehicle.'),
 'BMH-SBH':('Haakarmcontainer met materieel om voertuigen of constructies te stabiliseren.','Stabilisation equipment container.'),
}
SPLIT={'BIN / BINBR':['BIN','BINBR'],'BUI / BUITBR':['BUI','BUITBR']}
POL={'AT','ATBR','DSI','FO','OCP'}
AMB={'AAA','AAAA','ACUTE BUIK','ANGIO','AP','ASTMA CARDIALE','BABYLANCE','BLS','CABG','CAG','CARA','CARDIOCHIRURGIE','CARDIOLOGIE','CCU','CEH','CGV','CHIR','CHIR/ORTHO','COLLAPS','COMATEUS','COPD','CPA','CVA','CVA <3> 3 UUR','DIA','LCPS','MKA','ZCC','VWS','B','A1 (Ambulance)','A2 (Ambulance)','AM','ALS','CVD-G','RDGBW'}
NUL={'C2000','GRIP 1','GRIP 2','GRIP 3','GRIP 4','CTPI','IOC','IFV','MIK','OSC','ROL','AOV','ARB','AFD','ASS','BURGER','TCO','CCO','DROC','DCU','OINC','PW','HB','RPA','LG','RMV','RMV-WSC','RMT-KHV','NRV','OG','DF','GPC','DMD','IC-ROT','IM-GBT','IM-ROT','IMO','IM-COPI','IMC','L-COPI','GIM','GIM-ROT','GIMCOPI','MCU','LCU','ICU','OCM'}
kort=lambda s:s.split(':')[0].split(' (')[0]
out=[];miss=set()
def add(term,nl,en):
  if term in have or term.upper() in haveU: return
  d='politie' if term in POL else 'ambulance' if term in AMB else None if term in NUL else 'brandweer'
  out.append({'term':term,'uitleg':nl,'uitleg_en':en,'dienst':d})
for c in codes:
  if c in MAN:
    if MAN[c]: add(c,*MAN[c])
    continue
  if c in SPLIT:
    for x in SPLIT[c]: add(x,T[x][0]+'.',T[x][1]+'.')
    continue
  m=re.match(r'^(.*) \(A/H\)$',c)
  if m:
    h=T[m.group(1)]; add(c,kort(h[0])+', op een aanhanger of in een haakarmcontainer.',kort(h[1])+', on a trailer or hook-lift container.'); continue
  if c in T: add(c,T[c][0]+'.',T[c][1]+'.'); continue
  p=[x for x in re.split(r'[-/ ]+',c) if x]
  if p[0] not in T: miss.add(p[0]); continue
  nl=[];en=[]
  for s in p[1:]:
    v=S.get(s) or (T.get(s) and (kort(T[s][0]).lower() if not s.isupper() or len(s)>1 else T[s][0],kort(T[s][1])))
    if not v: miss.add(s); break
    if isinstance(v,tuple) and s not in S: v=(kort(T[s][0])[0].lower()+kort(T[s][0])[1:],kort(T[s][1])[0].lower()+kort(T[s][1])[1:])
    nl.append(v[0]);en.append(v[1])
  else:
    add(c,f"{kort(T[p[0]][0])} ({', '.join(nl)}).",f"{kort(T[p[0]][1])} ({', '.join(en)}).")
print(len(out),'nieuw; ontbreekt:',sorted(miss),file=sys.stderr)
json.dump(out,open(D+'../../web/_core/aa/data/afkortingen-extra.json','w'),ensure_ascii=False,indent=0)
