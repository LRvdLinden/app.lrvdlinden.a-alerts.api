<?php
declare(strict_types=1);
// Stookwijzer (2.1.1): advice per PC4 from the RIVM (fixture = real answers of data.rivm.nl/geo/alo of 16-12-2026), map layer,
// push decisions (threshold, back to geel, one per block), payload with soort, news item at code rood. In-memory SQLite, no network.
putenv('AALERTS_KEY'); putenv('PUSH_ACTIEF');
require __DIR__.'/../web/_core/aa/stookwijzer.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); $GLOBALS['aaTestDb']=$db;
$db->exec('CREATE TABLE kv (key TEXT PRIMARY KEY, value TEXT, at INTEGER)');
$db->exec("CREATE TABLE nieuws (id TEXT PRIMARY KEY, soort TEXT, bron TEXT, ref TEXT, titel TEXT, intro TEXT, plaats TEXT, lat REAL, lon REAL, url TEXT, categorie TEXT, status TEXT, niveau TEXT,
  at INTEGER, updated_at INTEGER, created_at INTEGER, data TEXT, foto TEXT, hidden INTEGER DEFAULT 0, notified TEXT)");
$db->exec('CREATE TABLE nieuws_fotos (id TEXT PRIMARY KEY, mime TEXT, data BLOB, at INTEGER)');
$zet=fn($k,$v,$at=null)=>$db->prepare('INSERT OR REPLACE INTO kv (key, value, at) VALUES (?,?,?)')->execute([$k,is_string($v)?$v:json_encode($v),$at??aaNow()]);
$fx=json_decode((string)file_get_contents(__DIR__.'/stookwijzer-rivm.json'),true);

// rows and advice from the real WFS properties
$data=[]; foreach($fx['props']['features'] as $f)$data[$f['properties']['pc4']]=aaStookRij($f['properties']);
t(count($data)===3&&$data['1011'][0]==='16-12-2026 10:00'&&$data['1011'][9]===4&&$data['1011'][10]===1&&$data['1011'][5]===true&&$data['1011'][7]===false,'rij uit de WFS');
$a=aaStookAdvies($data['1011']);
t($a['advies']['code']==='geel'&&$a['advies']['geldig_van']==='2026-12-16T09:00:00.000Z'&&$a['advies']['geldig_tot']==='2026-12-16T15:00:00.000Z','advies: code en tijdvak (modelrun in Nederlandse tijd)');
t(count($a['verwachting'])===4&&$a['verwachting'][3]['van']==='2026-12-17T03:00:00.000Z'&&$a['verwachting'][2]['definitief']===false&&$a['wind_bft']===4&&$a['lki']===1,'verwachting in 4 blokken van 6 uur');
t(aaStookCode(1)==='oranje'&&aaStookCode('2')==='rood'&&aaStookCode(null)===null&&aaStookCode(5)===null,'codes 0/1/2');
// areas: simplified and found back by point
$geo=[]; foreach($fx['geo']['features'] as $f){ $v=aaStookVorm($f['geometry']); t($v!==null,'vorm '.$f['properties']['pc4']); $geo[$f['properties']['pc4']]=$v; }
$raw=count($fx['geo']['features'][0]['geometry']['coordinates'][0]); $simp=count($geo['1011']['p'][0][0]);
t($simp<=$raw&&$simp>=4&&$geo['1011']['p'][0][0][0]===end($geo['1011']['p'][0][0]),'vereenvoudigd en gesloten');
$zet('stook_geo',base64_encode(gzcompress(json_encode($geo))));
$c=$geo['1012']['c']; t(aaStookPc4Bij($c[0],$c[1])==='1012','punt in het vlak → pc4');
// answer, with PDOK place cached
$data['1013'][1]=2; $data['1012'][1]=1; $zet('stook_data',$data);
$zet('stook_pc4:1011',['plaats'=>'Amsterdam','gemeente'=>'Amsterdam','lat'=>52.37,'lon'=>4.9]);
[$st,$b]=aaStookAntwoord(['pc4'=>'1011']);
t($st===200&&$b['beschikbaar']===true&&$b['pc4']==='1011'&&$b['plaats']==='Amsterdam'&&$b['gemeente']==='Amsterdam'&&$b['advies']['code']==='geel'&&count($b['verwachting'])===4&&$b['bron']==='RIVM Stookwijzer','GET /v1/stookwijzer?pc4=');
t(array_keys($b)===['beschikbaar','pc4','plaats','gemeente','advies','verwachting','wind_bft','lki','bijgewerkt','bron','link'],'velden');
[$st,$b]=aaStookAntwoord(['lat'=>(string)$c[0],'lon'=>(string)$c[1]]); t($st===200&&$b['pc4']==='1012'&&$b['advies']['code']==='oranje','GET ?lat&lon');
t(aaStookAntwoord([])[0]===400&&aaStookAntwoord(['pc4'=>'9999'])[0]===404&&aaStookAntwoord(['lat'=>'48','lon'=>'2'])[0]===404,'400/404');
$db->exec("UPDATE kv SET at = ".(aaNow()-4*3600000)." WHERE key = 'stook_data'"); t(aaStookAntwoord(['pc4'=>'1011'])[1]['beschikbaar']===false,'oude data: niet beschikbaar');
// map layer: default only oranje/rood, ?geel=1 all, bbox
$k=aaStookKaart(['alles'=>'1']); t($k['type']==='FeatureCollection'&&$k['vlakken']===true&&array_column(array_column($k['features'],'properties'),'pc4')===['1012','1013'],'kaart: alleen oranje en rood');
t(count(aaStookKaart(['geel'=>'1','alles'=>'1'])['features'])===3&&aaStookKaart(['geel'=>'1','bbox'=>'6,52,7,53'])['features']===[],'kaart: geel=1 en bbox');
t(aaStookKaart([])['features']===[],'kaart: zonder bbox alleen rond Apeldoorn (testvlakken liggen in Amsterdam)');
t($k['features'][1]['properties']['code']==='rood'&&in_array($k['features'][0]['geometry']['type'],['Polygon','MultiPolygon'],true),'kaart: code en vorm');
// push setting and decisions
t(aaStookPrefsUit(['x'=>1])===null&&aaStookPrefsUit(['stookwijzer'=>null])===['aan'=>false],'instelling: niet meegestuurd / uit');
$p=aaStookPrefsUit(['settings'=>['stookwijzer'=>['aan'=>true,'pc4'=>'7311','naam'=>'Apeldoorn','vanaf'=>'oranje','opgeheven'=>true]]]);
t($p['pc4']==='7311'&&$p['vanaf']==='oranje'&&$p['opgeheven']===true&&$p['naam']==='Apeldoorn','instelling uit settings');
t(aaStookBesluit($p,'geel','b1')===null,'eerste keer: geen push');
t(aaStookBesluit($p,'oranje','b2')==='oranje','geel → oranje: push');
t(aaStookBesluit($p,'rood','b2')===null,'zelfde blok: geen tweede push');
t(aaStookBesluit($p,'geel','b3')==='geel','terug naar geel met opgeheven: push');
$p2=['vanaf'=>'rood','opgeheven'=>false,'laatste'=>'geel']; t(aaStookBesluit($p2,'oranje','b1')===null&&aaStookBesluit($p2,'rood','b2')==='rood'&&aaStookBesluit($p2,'geel','b3')===null,'vanaf rood, zonder opgeheven');
$zet('stook_dev:'.substr(hash('sha256','tok123'),0,40),['aan'=>true,'pc4'=>'1012']);
aaStookPrefsBewaar(['stookwijzer'=>['aan'=>false]],'tok123',null); t((int)$db->query("SELECT COUNT(*) FROM kv WHERE key LIKE 'stook_dev:%'")->fetchColumn()===0,'uitzetten verwijdert de instelling van dat toestel');
$pl=aaStookPayload(['naam'=>'Apeldoorn'],$a,'oranje','Apeldoorn','nl');
t($pl['aps']['alert']['title']==='Stookwijzer Apeldoorn: code oranje'&&str_contains($pl['aps']['alert']['body'],'(10:00 - 16:00)')&&$pl['soort']==='stookwijzer','payload met soort');
// news at code rood in the working area: pc4 1013 placed in Apeldoorn for the test
$geo['1013']['c']=[52.2112,5.9699]; $zet('stook_geo',base64_encode(gzcompress(json_encode($geo)))); $zet('stook_data',$data);
$zet('stook_pc4:1013',['plaats'=>'Apeldoorn','gemeente'=>'Apeldoorn','lat'=>52.21,'lon'=>5.97]);
$id=aaStookNieuws_test(); t($id!==null,'nieuwsitem bij code rood');
$n=$db->query("SELECT * FROM nieuws")->fetch();
t($n['soort']==='stookwijzer'&&$n['bron']==='stookwijzer'&&$n['categorie']==='stookwijzer'&&$n['ref']===null&&$n['notified']==='1'&&str_contains($n['titel'],'code rood in Apeldoorn'),'nieuwsitem: soort stookwijzer, categorie stookwijzer, geen push');
t(!function_exists('imagecreatetruecolor')||($n['foto']!==null&&(int)$db->query("SELECT COUNT(*) FROM nieuws_fotos")->fetchColumn()===1),'eigen afbeelding');
t(aaStookNieuws_test()===null,'één per dag');
echo "PASS: Stookwijzer (advies, kaart, push, nieuws)\n";
function aaStookNieuws_test(): ?string { return aaStookNieuws(); }
