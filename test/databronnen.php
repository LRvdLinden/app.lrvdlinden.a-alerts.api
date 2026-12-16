<?php
declare(strict_types=1);
// Databronnen 2.1.1: register, CBS police import (real answers of dataderden.cbs.nl of 16-12-2026 in databronnen-bronnen.json),
// StatBlock format, police news (API) and RSS (wanted, witness calls, missing persons, withdrawn), VNOG and a safety-region feed,
// dedup, locations, regions with CBS codes, CSV import with validation, push settings and pushes (not during the first import),
// persalarm, P2000 statistics (messages vs incidents vs deployments), helicopter flights, sources, status components, timeline.
// In-memory SQLite with the real schema (sqlite-schema.php); no network (HTTP is answered from the fixture).
putenv('AALERTS_KEY'); putenv('PUSH_ACTIEF');
require __DIR__.'/sqlite-schema.php';
require __DIR__.'/../web/_core/aa/push.php';
require __DIR__.'/../web/_core/aa/databronnen-overig.php';
require __DIR__.'/../web/_core/aa/databronnen-stat.php';
require __DIR__.'/../web/_core/aa/databronnen-politie.php';
require __DIR__.'/../web/_core/aa/databronnen-cron.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); $GLOBALS['aaTestDb']=$db; aaTestSqliteSchema($db);
$fx=json_decode((string)file_get_contents(__DIR__.'/databronnen-bronnen.json'),true);
$GLOBALS['aaTestLandelijk']=false;
$gevraagd=[];
$GLOBALS['aaDbHttpTest']=function(string $url,array $cond)use($fx,&$gevraagd){
  $gevraagd[]=$url; $j=fn($d)=>[200,json_encode($d),['content-type'=>'application/json']]; $x=fn($s)=>[200,$s,['content-type'=>'application/rss+xml']];
  return match(true){
    str_contains($url,'47013NED/TableInfos')=>$j($fx['ti_47013']), str_contains($url,'/TableInfos')=>$j(['value'=>[['Title'=>'x','Modified'=>'2026-12-15T02:00:00','ReasonDelivery'=>'Actualisering','Period'=>'','Frequency'=>'Permaand']]]),
    str_contains($url,'47013NED/RegioS')=>$j($fx['regios_47013']), str_contains($url,'47013NED/SoortMisdrijf')=>$j($fx['soort_47013']), str_contains($url,'47013NED/Perioden')=>$j($fx['perioden_47013']),
    str_contains($url,'47013NED/TypedDataSet')&&str_contains(urldecode($url),"RegioS eq 'GM0200'")&&!str_contains(urldecode($url),'substringof')=>$j($fx['rows_gm0200']),
    str_contains($url,'/TypedDataSet')=>$j(['value'=>[]]), str_contains($url,'/RegioS')||str_contains($url,'/Perioden')||str_contains($url,'/Overlast')||str_contains($url,'/SoortMisdrijf')=>$j(['value'=>[]]),
    str_contains($url,'api.politie.nl/v4/nieuws')=>$j($fx['nieuws']+['iterator'=>['last'=>true]]), str_contains($url,'politiebureaus/all')=>$j($fx['bureaus']),
    str_contains($url,'/ob/')=>$x($fx['rss_ob']), str_contains($url,'/vp/')=>$x($fx['rss_vp']), str_contains($url,'rss.politie.nl')=>$x('<rss><channel></channel></rss>'),
    str_contains($url,'vnog.nl/api')=>$j($fx['vnog']), str_contains($url,'vrgooienvechtstreek')=>$x($fx['rss_gv']),
    str_contains($url,'www.politie.nl/gezocht/')=>[404,'',[]], default=>[404,'',[]] };
};
function aaLandelijkToestel(): bool { return (bool)$GLOBALS['aaTestLandelijk']; }

// --- register and regions
$reg=aaDbRegister();
t(count(array_filter(array_keys($reg),fn($k)=>preg_match('/^vr\d\d$/',$k)))===25,'25 bronconfiguraties voor de veiligheidsregio\'s');
t($reg['vr06']['type']==='json'&&$reg['vr14']['type']==='rss'&&$reg['vr01']['actief']===false&&$reg['vr01']['reden']!==null,'VNOG json, Gooi en Vechtstreek rss, anderen inactief met reden');
t($reg['politie_mik']['beschikbaar']===false&&$reg['nipv_brandweer']['type']==='import'&&$reg['ambulancezorg']['licentie']==='Alle rechten voorbehouden','MIK niet beschikbaar; NIPV en AZN via import');
t(aaDbGemeenteCode('Apeldoorn')==='GM0200'&&aaDbVrVan('GM0200')==='VR06'&&aaDbGemeenteCode('Den Haag')==='GM0518','gemeentecodes');
t(aaDbGeo('RAV06')['niveau']==='ambulanceregio'&&aaDbGeo('WK020001')['gemeente']==='GM0200'&&aaDbGeo('XX')===null,'geo-niveaus');
t(in_array('GM0200',aaDbGemeentenIn('VR06'),true)&&in_array('GM0200',aaDbGemeentenIn('PV25'),true)&&count(aaDbGemeentenIn('NL01'))===count(aaDbRegios()['gemeenten']),'gemeenten per regio');
t(aaDbInwoners('GM0200')>150000&&aaDbInwoners('WK020001')===null,'inwoners alleen waar CBS ze geeft');
t(aaDbGeoToegestaan('GM0200',false)&&aaDbGeoToegestaan('NL01',false)&&!aaDbGeoToegestaan('GM0363',false)&&aaDbGeoToegestaan('GM0363',true),'toegang zonder landelijk: werkgebied');
$r=aaDbRegiosLijst(['niveau'=>'veiligheidsregio']); t(count($r['regios'])===1&&$r['regios'][0]['code']==='VR06','regio\'s zonder landelijk: alleen werkgebied');
$GLOBALS['aaTestLandelijk']=true; $r=aaDbRegiosLijst(['niveau'=>'veiligheidsregio']); t(count($r['regios'])===25&&$r['regios'][5]['code']==='VR06','25 veiligheidsregio\'s met CBS-code');
t(count(aaDbRegiosLijst(['niveau'=>'gemeente','parent'=>'VR06'])['regios'])>=20&&aaDbRegiosLijst(['niveau'=>'ambulanceregio'])['regios'][0]['code']==='RAV01','gemeenten per regio en ambulanceregio\'s');

// --- statistical records: new, unchanged, correction
$id=aaStatReeks('test','ds','GM0200','Apeldoorn','gemeente','x','aantal','aantal');
t(aaStatSchrijf($id,['2026-01'=>[10,false,'1'],'2026-02'=>[0,false,'2'],'2026-03'=>[null,true,'3']])===[3,0],'drie nieuwe waarden');
t(aaStatSchrijf($id,['2026-01'=>[10,false,'1'],'2026-02'=>[0,false,'2']])===[0,0],'herhaalde sync: geen dubbele of gewijzigde records');
t(aaStatSchrijf($id,['2026-01'=>[11,false,'1']])===[0,1],'correctie wordt verwerkt');
$s=aaStatSom('test','ds',['GM0200'],'x','aantal','m');
t($s['2026-01']['waarde']===11&&$s['2026-02']['waarde']===0&&$s['2026-03']['waarde']===null&&$s['2026-03']['voorlopig']===true,'0, onbekend en voorlopig blijven apart');

// --- Politie Open Data: version check, queue, import of one municipality
t(aaPolVersie('47013NED')==='volledig'&&aaPolVersie('47013NED')===null,'nieuwe versie één keer herkend');
t(aaPolPeriode('2026MM11')==='2026-11'&&aaPolPeriode('2025JJ00')==='2025'&&aaPolPeriode('2026KW03')==='2026-K3','perioden');
t(aaPolKey('47013NED','SoortMisdrijf','0.0.0')==='0.0.0 '&&aaPolKey('47013NED','RegioS','NL01')==='NL01  ','CBS-sleutels met spaties');
[$n,$g]=aaPolImporteerGebied('47013NED','GM0200','2025'); t($n===48&&$g===0,'gemeente geïmporteerd (48 waarden)');
[$n,$g]=aaPolImporteerGebied('47013NED','GM0200','2025'); t($n===0&&$g===0,'tweede keer: niets dubbel');
$nov=aaStatSom('politie_open_data','47013NED',['GM0200'],'0.0.0','misdrijven','m','2026-11','2026-11');
t(($nov['2026-11']['waarde']??null)===766,'echte waarde Apeldoorn november 2026 (766)');
// StatBlock: needs NL01 for the "newest period"; put NL01 = the same series for the test
$nl=aaStatReeks('politie_open_data','47013NED','NL01','Nederland','land','0.0.0','misdrijven','aantal'); aaStatSchrijf($nl,['2026-11'=>[90000,false,null],'2026-10'=>[89000,false,null]]);
$GLOBALS['aaTestLandelijk']=false;
$b=aaPolStatBlock(['tab'=>'overzicht','geo'=>'GM0200']);
foreach(['bron','tab','geo','periode','gepubliceerd','gesynchroniseerd','voorlopig','beschikbaar','reden','filters','kerncijfers','reeksen','verdelingen','heatmap','kaart','tabel','items','meta'] as $k)t(array_key_exists($k,$b),"StatBlock-veld $k");
t($b['beschikbaar']===true&&$b['geo']['code']==='GM0200'&&$b['periode']['tot']==='2026-11'&&$b['bron']['licentie']==='CC BY 4.0','StatBlock politie gemeente');
$k=$b['kerncijfers'][0]; t($k['id']==='misdrijven'&&$k['kleur']==='politie'&&$k['waarde']>0&&$k['per_1000']!==null&&in_array($k['status'],['ok','nul','onbekend','niet_beschikbaar'],true),'kerncijfer met per 1.000 inwoners');
t($b['kerncijfers'][1]['status']==='onbekend','geen overlastcijfers = onbekend (niet 0)');
$p=$b["reeksen"][0]["punten"]; t(count($p)===12&&end($p)['waarde']===766&&$p[0]['label']==='dec 2025','reeks per maand');
$v=aaPolStatBlock(['tab'=>'criminaliteit','geo'=>'GM0200','vergelijk'=>'vorigjaar']); t(isset($v['reeksen'][0]['vergelijk'])&&count($v['reeksen'][0]['vergelijk'])===12,'vergelijking met vorig jaar');
t(aaPolStatBlock(['tab'=>'kaart','geo'=>'NL01'])['beschikbaar']===false,'kaart zonder gemeente: niet beschikbaar met reden');
t(aaPolStatBlock(['geo'=>'QQ'])['beschikbaar']===false,'onbekend gebied');

// --- police API news and RSS: dedup, kinds, withdrawn, images
$bron=aaDbBron('politie_api'); $r=aaDbSync('politie_api','sync','aaDbSyncPolitieApi');
t($r['ok']&&$r['nieuw']===count($fx['nieuws']['nieuwsberichten']),'politienieuws API');
$x=$db->query("SELECT * FROM bericht WHERE bron = 'politie_api' LIMIT 1")->fetch();
t(str_contains((string)$x['afbeelding'],'/binaries/content/')&&!str_contains((string)$x['afbeelding'],'w98h130')&&$x['soort']==='nieuws'&&$x['notified']==='1','grootste afbeelding; eerste import zonder push');
t(aaDbGrootsteFoto('https://www.politie.nl/binaries/thumbnail/content/gallery/a.jpg')==='https://www.politie.nl/binaries/content/gallery/a.jpg','thumbnail → origineel');
$r=aaDbSync('politie_rss','sync','aaDbSyncPolitieRss'); t($r['ok']&&$r['nieuw']>0,'politie RSS');
$soorten=$db->query("SELECT soort, COUNT(*) n FROM bericht WHERE bron = 'politie_rss' GROUP BY soort")->fetchAll(PDO::FETCH_KEY_PAIR);
t(!empty($soorten['getuigenoproep'])&&!empty($soorten['vermissing']),'soorten uit de RSS: getuigenoproep en vermissing');
t((int)$db->query("SELECT COUNT(*) FROM bericht WHERE titel = 'Deze zaak is niet meer actueel.'")->fetchColumn()===0,'"niet meer actueel" wordt nooit als nieuw bericht opgeslagen');
$vm=$db->query("SELECT * FROM bericht WHERE soort = 'vermissing' AND lat IS NOT NULL LIMIT 1")->fetch(); t($vm&&$vm['afbeelding']&&$vm['gemeente_code']!==null&&$vm['regio']!==null,'vermissing met plek, gemeente, regio en foto');
$n1=(int)$db->query('SELECT COUNT(*) FROM bericht')->fetchColumn(); aaDbSync('politie_rss','sync','aaDbSyncPolitieRss'); t((int)$db->query('SELECT COUNT(*) FROM bericht')->fetchColumn()===$n1,'herhaalde RSS: geen dubbele berichten');
// withdrawn: an item that is gone (404) is withdrawn and disappears from the lists
$ob=$db->query("SELECT id FROM bericht WHERE soort = 'getuigenoproep' LIMIT 1")->fetchColumn(); $db->exec("UPDATE bericht SET eerst_gezien = 0, gecontroleerd = NULL WHERE id = '$ob'");
aaDbControleerIngetrokken(); t($db->query("SELECT status FROM bericht WHERE id = '$ob'")->fetchColumn()==='ingetrokken','ingetrokken na 404');
$GLOBALS['aaTestLandelijk']=true; $l=aaDbBerichtenLijst(['opsporing','getuigenoproep'],[]); t(!in_array($ob,array_column($l['items'],'id'),true),'ingetrokken staat niet in de lijst');
$it=$l['items'][0]??aaDbBerichtenLijst(['vermissing'],[])['items'][0];
foreach(['id','bron','soort','titel','intro','tekst_html','plaats','gemeente_code','regio','lat','lon','gepubliceerd','bijgewerkt','status','url','afbeelding','afbeeldingen','afbeelding_credit','incident_id','updates'] as $k)t(array_key_exists($k,$it),"berichtveld $k");
$GLOBALS['aaTestLandelijk']=false; $l=aaDbBerichtenLijst(['vermissing'],[]); foreach($l['items'] as $i)t($i['regio']===null||$i['regio']==='VR06','zonder landelijk alleen werkgebied');
t(aaDbBerichtenLijst(['vermissing'],['geo'=>'GM0363'])['totaal']===0,'zonder landelijk geen ander gebied');

// --- safety regions: VNOG and Gooi en Vechtstreek
$r=aaDbSync('vr06','sync','aaDbSyncVr'); t($r['ok']&&$r['nieuw']===3,'VNOG-incidenten');
$v=$db->query("SELECT * FROM bericht WHERE id = 'vnog:".$fx['vnog'][0]['id']."'")->fetch(); t($v['regio']==='VR06'&&$v['soort']==='incident'&&count(json_decode($v['updates'],true))>0&&$v['status']==='opgelost','VNOG: updates en status');
$r=aaDbSync('vr14','sync','aaDbSyncVr'); t($r['ok']&&$r['nieuw']>0&&(int)$db->query("SELECT COUNT(*) FROM bericht WHERE bron = 'vr14' AND regio = 'VR14'")->fetchColumn()>0,'Gooi en Vechtstreek feed');
$vr=aaDbVeiligheidsregios(); t(count($vr['regios'])===25&&$vr['regios'][5]['bron']['type']==='json'&&$vr['regios'][0]['bron']['actief']===false,'GET /v1/safety-regions');

// --- push settings and pushes (not during the first import; once per message)
$db->exec("INSERT INTO devices (token, platform, environment, language, enabled, plaatsen, diensten, prioriteiten, quiet, quiet_from, quiet_to, critical, created_at, updated_at, gebied) VALUES ('tok1','ios','production','nl',1,'[]','[]','[]',0,1380,420,1,0,0,'regio')");
aaDbPushPrefsBewaar(['settings'=>['push_vnog'=>true,'push_vermissing'=>true,'push_stat_politie'=>true]],'tok1',null);
t(aaDbPushPrefsAlle()['tok1']['push_vnog']===true&&!isset(aaDbPushPrefsAlle()['tok1']['push_opsporing']),'instellingen opgeslagen (alleen wat is meegestuurd)');
t(aaDbPushPrefsUit(['x'=>1])===null,'niets meegestuurd: niets veranderd');
$nu=aaNow(); $db->prepare("INSERT INTO bericht (id, bron, soort, titel, gepubliceerd, status, regio, gemeente_code, plaats, eerst_gezien, hash) VALUES ('vnog:999','vr06','incident','Brand Apeldoorn',?, 'actief','VR06','GM0200','Apeldoorn',?, 'x')")->execute([$nu,$nu]);
aaDbAdminPatch('vr06',['notificaties'=>true]); // pushes per bron standaard uit (beheer zet ze aan)
t(aaDbPushBerichten([['vnog:999','n']])===1&&aaDbPushBerichten([['vnog:999','n']])===0,'push één keer per bericht');
$q=$db->query("SELECT guid FROM outbox WHERE token = 'tok1'")->fetchColumn(); $item=aaDbPushItem($q); $pl=aaDbPushPayload($item['databron'],'nl');
t($pl['soort']==='incident'&&$pl['bericht']==='vnog:999'&&str_contains($pl['aps']['alert']['title'],'Noord- en Oost-Gelderland'),'payload met soort en bericht');
$db->prepare("INSERT INTO bericht (id, bron, soort, titel, gepubliceerd, status, regio, eerst_gezien, hash) VALUES ('vnog:998','vr06','incident','Elders',?, 'actief','VR15',?, 'x')")->execute([$nu,$nu]);
t(aaDbPushBerichten([['vnog:998','n']])===0,'buiten het werkgebied geen push zonder landelijke toegang');
t(aaDbStatPush('politie','2026-12')===1&&aaDbStatPush('politie','2026-12')===0,'statistiekpush één keer per periode');
$pl=aaDbPushPayload(aaDbPushItem('dbs:politie:2026-12')['databron'],'nl'); t($pl['soort']==='statistiek'&&$pl['statistiek']==='politie','statistiekpayload');

// --- persalarm
t(aaIsPersalarm(['dienst'=>'politie','full_melding'=>'P 1 Persalarm Schietpartij','eenheden'=>[]])&&aaIsPersalarm(['dienst'=>'politie','full_melding'=>'x','eenheden'=>[['naam'=>'Persvoorlichting Oost-Nederland']]]),'persalarm herkend');
t(!aaIsPersalarm(['dienst'=>'brandweer','full_melding'=>'persalarm','eenheden'=>[]])&&!aaIsPersalarm(['dienst'=>'politie','full_melding'=>'P 1 Inbraak','eenheden'=>[['naam'=>'Politie Apeldoorn']]]),'geen persalarm');

// --- P2000 statistics: messages vs unique incidents vs deployments
$t0=(new DateTimeImmutable('first day of this month 10:00',new DateTimeZone('Europe/Amsterdam')))->getTimestamp()*1000;
$ins=$db->prepare("INSERT INTO meldingen (guid, title, full_melding, dienst, prioriteit, datum, stad, categorie, eenheden, created_at, incident, landelijk, vr) VALUES (?,?,?,?,?,?,?,?,?,?,?,0,6)");
$ins->execute(['g1','Woningbrand','P 1 BR woning Apeldoorn','brandweer','P1',$t0,'Apeldoorn','Woningbrand','[{"code":"0123401","naam":"TS 06-1"},{"code":"0123402","naam":"TS 06-2"}]',$t0,'inc1']);
$ins->execute(['g2','Woningbrand','P 1 BR woning Apeldoorn opschaling','brandweer','P1',$t0+60000,'Apeldoorn','Woningbrand','[{"code":"0123401","naam":"TS 06-1"},{"code":"0123403","naam":"HV 06-1"}]',$t0+60000,'inc1']);
$ins->execute(['g3','Persalarm','P 1 Persalarm schietpartij','politie','P1',$t0+120000,'Apeldoorn',null,'[{"code":"1400001","naam":"Persvoorlichting"}]',$t0+120000,null]);
$ins->execute(['g4','Test','Testoproep','brandweer',null,$t0+180000,'Apeldoorn',null,'[]',$t0+180000,null]);
$ps=aaDbP2000Stat(['tab'=>'overzicht','jaar'=>(string)gmdate('Y')]); $kc=array_column($ps['kerncijfers'],'waarde','id');
t($kc['berichten']===3&&$kc['incidenten']===2&&$kc['inzetten']===4&&$kc['persalarm']===1,'P2000: 3 berichten, 2 incidenten, 4 inzetten, 1 persalarm (test telt niet)');
t($ps['heatmap']['y'][0]==='ma'&&count($ps['heatmap']['waarden'])===7&&count($ps['heatmap']['waarden'][0])===24,'heatmap uur × dag');
$pb=aaDbP2000Stat(['tab'=>'brandweer','jaar'=>(string)gmdate('Y')]); t(array_column($pb['kerncijfers'],'waarde','id')['incidenten']===1,'tab brandweer');
t(aaDbP2000Stat(['geo'=>'GM0363'])['beschikbaar']===false,'P2000 buiten werkgebied zonder landelijk: niet beschikbaar');
$tl=aaDbTijdlijn('g1'); t($tl['incident']==='inc1'&&count($tl['meldingen'])===2&&count($tl['tijdlijn'])>=2,'tijdlijn van een incident');
$db->exec("UPDATE bericht SET incident_id = 'inc1' WHERE id = 'vnog:999'"); $tl=aaDbTijdlijn('g2'); t(in_array('vnog:999',array_column($tl['berichten'],'id'),true),'tijdlijn met gekoppeld veiligheidsregiobericht');

// --- helicopters: finished flights are recorded once
$ip=$db->prepare('INSERT INTO heli_posities (heli, at, lat, lon, hoogte_ft, snelheid_kt, koers, grond) VALUES (?,?,?,?,?,?,?,?)');
$h0=aaNow()-3*3600000; foreach([[0,1],[1,0],[2,0],[3,0],[4,0],[5,1]] as [$i,$gr])$ip->execute(['lifeliner3',$h0+$i*120000,52.2+$i*0.01,5.97,$gr?0:1500,$gr?0:120,90,$gr]);
aaDbKv('dbheli_meta',json_encode(['lifeliner3'=>['soort'=>'lifeliner','naam'=>'Lifeliner 3','heli'=>true]]));
$r=aaDbHeliVastleggen(); t($r['nieuw']===1&&aaDbHeliVastleggen()['nieuw']===0,'vlucht één keer vastgelegd');
$hs=aaDbHeliStat(['tab'=>'lifeliner']); t($hs['beschikbaar']===true&&array_column($hs['kerncijfers'],'waarde','id')['vluchten']===1,'heli-statistiek: waargenomen vluchten');
$hg=aaDbHeliStat(['tab'=>'politie','geo'=>'GM0200']); $st=array_column($hg['kerncijfers'],'status','id');
t($st['vluchten']==='nul'&&$st['gem_duur']==='onbekend'&&$st['uren']==='nul'&&str_contains((string)$hg['meta']['opmerking'],'opgebouwd sinds')&&count($hg['reeksen'][0]['punten'])>0,'heli zonder vluchten: nul/onbekend, opmerking en reeks met nullen');

// --- locations
$r=aaDbSync('politie_bureaus','sync','aaDbSyncBureaus'); t($r['ok']&&$r['nieuw']===5,'politiebureaus');
aaDbKv('lagen_posten:brandweer',json_encode([['id'=>'k1','soort'=>'brandweer','naam'=>'Kazerne Apeldoorn','lat'=>52.21,'lon'=>5.96,'plaats'=>'Apeldoorn']]));
$r=aaDbSync('osm_posten','sync','aaDbSyncOsm'); t($r['ok']&&(int)$db->query("SELECT COUNT(*) FROM hulpdienst_locatie WHERE type = 'mmt'")->fetchColumn()===4,'kazernes en 4 MMT-standplaatsen');
$GLOBALS['aaTestLandelijk']=true; $lb=aaDbLocatiesAntwoord(['type'=>'brandweer']);
t($lb['items'][0]['naam']==='Kazerne Apeldoorn'&&$lb['items'][0]['veiligheidsregio']==='VR06'&&$lb['kaart']['features'][0]['geometry']['type']==='Point','locaties met regio en kaart');
$fs=aaDbImportStat('brandweer',['tab'=>'kazernes']); t($fs['beschikbaar']===true&&$fs['kerncijfers'][0]['waarde']===1,'brandweer-tab kazernes werkt zonder import');
t(aaDbImportStat('brandweer',['tab'=>'incidenten'])['beschikbaar']===false,'brandweerincidenten zonder import: niet beschikbaar');
$mm=aaDbImportStat('ambulance',['tab'=>'mmt','geo'=>'GM0200']); t($mm['beschikbaar']===true&&count($mm['items'])===4&&$mm['geo']['code']==='NL01'&&count($mm['kaart']['features'])===4,'ambulance-tab mmt: de 4 MMT-standplaatsen');
$sv=array_column(aaDbSourcesLijst(),null,'id'); t($sv['nipv_brandweer']['verborgen']===true&&$sv['ambulancezorg']['verborgen']===true&&$sv['helikopters']['verborgen']===true&&$sv['politie_bureaus']['verborgen']===true&&$sv['politie_open_data']['verborgen']===false,'brandweer, ambulance, helikopters en locaties standaard verborgen in statistieken');
$ov0=array_column(aaDbOverview(['geo'=>'VR06'])['kerncijfers'],'doel'); t(!in_array('brandweer',$ov0,true)&&!in_array('ambulance',$ov0,true)&&!in_array('helikopters',$ov0,true)&&!in_array('locaties',$ov0,true),'overzicht zonder verborgen categorieën');
require_once __DIR__.'/../web/_core/aa/databronnen-overig.php';
foreach(['nipv_brandweer','ambulancezorg','ambulance_regionaal','helikopters','politie_bureaus','osm_posten'] as $vid)aaDbAdminPatch($vid,['verborgen'=>false]);
$sb=array_column(aaDbSourcesLijst(),null,'id'); t($sb['ambulancezorg']['beschikbaar']===true&&$sb['ambulancezorg']['gedeeltelijk']===true&&$sb['ambulancezorg']['standaard_tab']==='mmt'&&$sb['nipv_brandweer']['standaard_tab']==='kazernes','bron beschikbaar zodra een tab data heeft, met standaard_tab');
foreach(['nipv_brandweer'=>'brandweer','ambulancezorg'=>'ambulance'] as $bid=>$c)foreach($sb[$bid]['tabs'] as $tb)if($tb['beschikbaar']){ $x=aaDbImportStat($c,['tab'=>$tb['id']]); t($x['beschikbaar']===true,"tab {$c}/{$tb['id']} in sources beschikbaar = endpoint beschikbaar"); }
$ov=aaDbOverview(['geo'=>'VR06']); $doelen=array_column($ov['kerncijfers'],'doel'); t(in_array('brandweer',$doelen,true)&&in_array('ambulance',$doelen,true),'overzicht: kazernes en ambulanceposten als kerncijfer');

// --- CSV import: validation, write, no duplicates
$csv="dataset;geo_code;categorie;subcategorie;periode;waarde;eenheid\nincidenten;VR06;brand_woning;Woningbranden;2024;412;aantal\nincidenten;VR06;brand_woning;Woningbranden;2025;398;aantal\nincidenten;GM0200;brand_woning;Woningbranden;2025;61;aantal\n";
$v=aaDbImport('nipv_brandweer',null,aaDbCsvRijen($csv),'nipv.csv',false);
t($v['geldig']&&$v['rijen']===3&&$v['nieuw']===3&&$v['validatie_id']!==null&&count($v['voorbeeld'])===3&&in_array('periode',$v['kolommen'],true),'validatie');
$f=aaDbImport('nipv_brandweer',null,aaDbCsvRijen("dataset;geo_code;categorie;periode;waarde\nincidenten;XX;a;2025;1\nfoo;VR06;a;2025;1\nincidenten;VR06;a;25;x\n"),'fout.csv',false);
t(!$f['geldig']&&count($f['fouten'])===3,'validatie meldt fouten per regel');
aaDbImport('nipv_brandweer',null,aaDbCsvRijen($csv),'nipv.csv',true);
$v=aaDbImport('nipv_brandweer',null,aaDbCsvRijen($csv),'nipv.csv',false); t($v['nieuw']===0&&$v['gewijzigd']===0,'zelfde import nog eens: niets nieuw');
$fb=aaDbImportStat('brandweer',['tab'=>'incidenten','geo'=>'VR06']); t($fb['beschikbaar']===true&&$fb['kerncijfers'][0]['waarde']===398&&$fb['kerncijfers'][0]['vorige']===412,'geïmporteerde jaarcijfers met vergelijking');

// --- sources, status components, beheer
$src=aaDbSourcesLijst(); $by=array_column($src,null,'id');
foreach(['id','naam','categorie','type','url','licentie','bronvermelding','frequentie','actief','beschikbaar','reden','tabs','laatste_sync','laatste_succes','status','nieuwste_periode','oudste_periode','filters','verborgen','verborgen_tabs'] as $k)t(array_key_exists($k,$src[0]),"sources-veld $k");
t($by['politie_mik']['beschikbaar']===false&&$by['nipv_brandweer']['beschikbaar']===true&&$by['nipv_brandweer']['gedeeltelijk']===false&&$by['ambulancezorg']['beschikbaar']===true&&$by['ambulancezorg']['gedeeltelijk']===true,'beschikbaar per bron (ambulance: gedeeltelijk, alleen locaties)');
aaDbAdminPatch('nipv_brandweer',['verborgen_tabs'=>['materieel'],'interval_min'=>60,'notificaties'=>false]);
$a=array_column(aaDbSourcesLijst(true),null,'id')['nipv_brandweer']; t($a['verborgen_tabs']===['materieel']&&$a['frequentie_s']===3600&&$a['notificaties']===false&&isset($a['state']),'PATCH: verborgen tabs, interval en notificaties');
aaDbAdminPatch('vr01',['verborgen'=>true]); t(array_column(aaDbSourcesLijst(),null,'id')['vr01']['verborgen']===true,'verborgen bron');
$st=aaDbStatusStaat(aaNow()); foreach(array_column(AA_DB_STATUS_GROEP['onderdelen'],'id') as $c)t(isset($st[$c]['staat']),"statuscomponent $c");
t(!empty($st['politie_mik']['onbekend'])&&$st['politie_api']['staat']==='ok','niet koppelbare bron telt niet als storing');
$db->exec("UPDATE databron SET status = 'fout', laatste_sync = ".aaNow().", laatste_succes = ".(aaNow()-7200000).", fout = 'HTTP 500' WHERE id = 'politie_api'");
t(aaDbStatusStaat(aaNow())['politie_api']['staat']==='down','storing bij langdurige fout');
// first import: no pushes (politie_api first sync marked all as notified)
t((int)$db->query("SELECT COUNT(*) FROM bericht WHERE bron = 'politie_api' AND notified IS NULL")->fetchColumn()===0,'eerste import zonder pushes');
echo "PASS: databronnen (register, CBS, berichten, veiligheidsregio's, push, persalarm, P2000, heli, locaties, import, status)\n";
