<?php
declare(strict_types=1);
// Map layers 2.1.1 (lagen.php, routes-lagen.php, radar frames in kaart-lib.php): new data only, existing endpoints unchanged.
// In-memory SQLite, fixtures instead of the network.
putenv('AALERTS_KEY'); putenv('KNMI_WMS_KEY');
require __DIR__.'/../web/_core/aa/lagen.php';
require __DIR__.'/../web/_core/aa/kaart-lib.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); $GLOBALS['aaTestDb']=$db;
$db->exec('CREATE TABLE kv (key TEXT PRIMARY KEY, value TEXT, at INTEGER)');
$zet=fn(string $k,mixed $v,?int $at=null)=>$db->prepare('INSERT OR REPLACE INTO kv (key, value, at) VALUES (?,?,?)')->execute([$k,is_string($v)?$v:json_encode($v),$at??aaNow()]);
$nu=aaNow();

// ---------------------------------------------------------------- posts
$k0=aaData('kazernes')[0]; preg_match('/-([nwr])(\d+)$/',$k0['id'],$km);
$el=[
  ['type'=>['n'=>'node','w'=>'way','r'=>'relation'][$km[1]],'id'=>(int)$km[2],'lat'=>$k0['lat'],'lon'=>$k0['lon'],'tags'=>['amenity'=>$k0['soort']==='brandweer'?'fire_station':($k0['soort']==='politie'?'police':'x'),'emergency'=>$k0['soort']==='ambulance'?'ambulance_station':'x','name'=>'Andere naam']],
  ['type'=>'node','id'=>1,'lat'=>52.0,'lon'=>4.3,'tags'=>['amenity'=>'fire_station','name'=>'Kazerne Den Haag','addr:city'=>'Den Haag']],
  ['type'=>'way','id'=>2,'center'=>['lat'=>51.97,'lon'=>4.12],'tags'=>['emergency'=>'lifeboat_station','name'=>'KNRM Hoek van Holland']],
  ['type'=>'node','id'=>3,'lat'=>53.0,'lon'=>4.8,'tags'=>['seamark:type'=>'rescue_station','operator'=>'KNRM']],
  ['type'=>'node','id'=>4,'lat'=>53.1,'lon'=>4.9,'tags'=>['seamark:type'=>'rescue_station','operator'=>'Iemand anders']],
  ['type'=>'node','id'=>5,'lat'=>52.1,'lon'=>5.1,'tags'=>['amenity'=>'police','police'=>'checkpoint']],
  ['type'=>'way','id'=>10,'center'=>['lat'=>53.277184,'lon'=>6.75718],'tags'=>['bridge'=>'movable','bridge:movable'=>'bascule','name'=>'Brug A']],
  ['type'=>'way','id'=>11,'center'=>['lat'=>53.2774,'lon'=>6.7573],'tags'=>['bridge'=>'movable']],                       // same bridge, other carriageway
  ['type'=>'way','id'=>12,'center'=>['lat'=>52.5,'lon'=>5.5],'tags'=>['bridge:movable'=>'swing','name'=>'Brug B']],
  ['type'=>'node','id'=>13,'tags'=>['amenity'=>'police']],                                                              // no position
];
$osm=aaPostenUitOsm($el); $per=[]; foreach($osm as $p)$per[$p['soort']][]=$p;
t(count($per['bruggen'])===2&&$per['bruggen'][0]['naam']==='Brug A','bruggen: rijbanen samengevoegd, naam leidt');
t(count($per['knrm'])===2,'KNRM: lifeboat_station en rescue_station van KNRM (niet van een ander)');
t(!array_filter($osm,fn($p)=>$p['_osm']==='n5'||$p['_osm']==='n13'),'politie-checkpoint en element zonder plek overgeslagen');
$alle=aaPostenSamenvoegen($osm); $ids=array_column($alle,null,'id');
t(isset($ids[$k0['id']])&&$ids[$k0['id']]['naam']===$k0['naam']&&!isset($ids['osm-'.$km[1].$km[2]]),'regionale post houdt eigen id en naam');
foreach(aaData('kazernes') as $k)t(isset($ids[$k['id']]),'elke regionale post blijft erin: '.$k['id']);
t(count(array_filter($alle,fn($p)=>$p['soort']==='helikopter'))===count(aaData('locaties')['bases']),'helikopterbases uit locaties.json');
// stored per kind, as the cron does
$p2=array_fill_keys(AA_POST_SOORTEN,[]); foreach($alle as $p){ unset($p['_osm'],$p['_naam']); $p2[$p['soort']][]=$p; }
foreach($p2 as $s=>$l)$zet('lagen_posten:'.$s,$l); $zet('lagen_posten_bijgewerkt',(string)$nu);
// bridges: NDW knows the first bridge and it is open; the second is unknown; an NDW bridge without OSM bridge gets its own item
$zet('lagen_ndw_bekend',['NLOSK000600352900141'=>[53.277184,6.75718,$nu],'NLXYZ1'=>[51.5,3.9,$nu]]);
$zet('lagen_bruggen_open',['NLOSK000600352900141'=>['lat'=>53.277184,'lon'=>6.75718,'sinds'=>$nu-60000]]);
$a=aaPostenAntwoord('bruggen'); $b=array_column($a['items'],null,'naam');
t($a['volledig']===true&&$a['bijgewerkt']!==null&&$a['bruggen_bijgewerkt']!==null,'posten: bijgewerkt');
t($b['Brug A']['open']===true&&$b['Brug A']['sinds']===aaIso($nu-60000),'brug open met sinds');
t($b['Brug B']['open']===null&&$b['Brug B']['sinds']===null,'brug zonder NDW: onbekend (null)');
t(count(array_filter($a['items'],fn($x)=>str_starts_with($x['id'],'ndw-')&&$x['open']===false))===1,'NDW-brug zonder OSM-brug: eigen item, dicht');
foreach($a['items'] as $x)t(array_keys($x)===['id','soort','naam','lat','lon','plaats','open','sinds','stats'],'brugvelden: '.implode(',',array_keys($x)));
$a=aaPostenAntwoord('ambulance,politie'); t($a['items']&&!array_diff(array_unique(array_column($a['items'],'soort')),['ambulance','politie']),'soort met komma');
foreach($a['items'] as $x)t(array_keys($x)===['id','soort','naam','lat','lon','plaats','stats']&&$x['stats']===aaPostHeeftStats($x['id']),'postvelden + stats: '.$x['id']);
t(count(array_filter(aaPostenAntwoord(null)['items'],fn($x)=>$x['stats']))===count(aaData('kazernes')),'stats precies bij de regionale posten');
// old NDW state (older than 15 minutes): open unknown
$db->exec("UPDATE kv SET at = ".($nu-20*60000)." WHERE key = 'lagen_bruggen_open'");
foreach(aaPostenAntwoord('bruggen')['items'] as $x)t($x['open']===null,'verouderde brugstatus: null');
// before the first Overpass round: the regional posts and the bases
$db->exec("DELETE FROM kv WHERE key LIKE 'lagen_posten%'");
$a=aaPostenAntwoord(null); t($a['volledig']===false&&count(array_filter($a['items'],fn($x)=>$x['soort']!=='bruggen'))===count(aaData('kazernes'))+count(aaData('locaties')['bases']),'zonder Overpass: regionale posten en bases');

// ---------------------------------------------------------------- NDW
$rec=fn($type,$kans,$start,$eind,$lat,$lon,$code)=>'<sit:situationRecord xsi:type="sit:GeneralNetworkManagement" id="x"><sit:probabilityOfOccurrence>'.$kans.'</sit:probabilityOfOccurrence><sit:validity><com:validityTimeSpecification><com:overallStartTime>'.$start.'</com:overallStartTime>'.($eind?'<com:overallEndTime>'.$eind.'</com:overallEndTime>':'').'</com:validityTimeSpecification></sit:validity><sit:locationReference><loc:externalReferencing><loc:externalLocationCode>'.$code.'</loc:externalLocationCode></loc:externalReferencing><loc:pointByCoordinates><loc:pointCoordinates><loc:latitude>'.$lat.'</loc:latitude><loc:longitude>'.$lon.'</loc:longitude></loc:pointCoordinates></loc:pointByCoordinates></sit:locationReference><sit:generalNetworkManagementType>'.$type.'</sit:generalNetworkManagementType></sit:situationRecord>';
$x=$rec('bridgeSwingInOperation','certain','2026-12-16T07:59:36.896762259Z',null,'53.277184','6.75718','NLOSK1').$rec('roadClosed','certain','2026-12-16T07:00:00Z',null,'52','5','NLX').$rec('bridgeSwingInOperation','riskOf','2026-12-17T03:20:00Z','2026-12-17T03:26:00Z','52.47147','4.813427','NLZAD2');
$r=aaNdwBrugRecords($x); t(count($r)===2&&$r[0]['code']==='NLOSK1'&&$r[0]['zeker']&&$r[0]['start']===aaMs('2026-12-16T07:59:36.896Z')&&!$r[1]['zeker']&&$r[1]['eind']!==null,'NDW: alleen brugopeningen, met tijden en zekerheid');

// ---------------------------------------------------------------- wildfire risk
$namen=['Fryslân','Utrecht','Midden- en West-Brabant','Noord- en Oost-Gelderland','Flevoland','Brabant-Zuidoost','Brabant-Noord','Haaglanden','Hollands Midden','Gelderland-Midden','Gooi- en Vechtstreek',
  'IJsselland','Drenthe','Groningen','Rotterdam-Rijnmond','Zuid-Holland-Zuid','Limburg-Noord','Zeeland','Zuid-Limburg','Gelderland-Zuid','Twente','Noord-Holland-Noord','Zaanstreek-Waterland','Amsterdam-Amstelland','Kennemerland'];
$html=''; foreach($namen as $i=>$n)$html.='<div class="risk"> '.htmlspecialchars($n).' <div class="risk-phase"> Fase '.($n==='Noord- en Oost-Gelderland'?3:($i%2?2:1)).' </div> </div>';
$l=aaNatuurbrandParse($html); t(array_column($l,'nr')===range(1,25),'natuurbrand: alle 25 regio\'s herkend (zoals op de pagina gespeld)');
t(array_column($l,null,'nr')[6]['fase']===3,'fase per regio');
$zet('lagen_natuurbrand',['regios'=>array_map(fn($x)=>$x+['sinds'=>null],$l)]);
$a=aaNatuurbrandAntwoord(); t($a['beschikbaar']&&count($a['regios'])===25&&array_column($a['fases'],'kleur')===['groen','oranje','rood']&&$a['regios'][5]['advies']===AA_NATUURBRAND_FASES[3]['advies'],'natuurbrand-antwoord');
foreach($a['regios'] as $x)t(array_keys($x)===['nr','naam','fase','sinds','advies'],'natuurbrandvelden');
$db->exec("DELETE FROM kv WHERE key = 'lagen_natuurbrand'"); t(aaNatuurbrandAntwoord()['beschikbaar']===false&&aaNatuurbrandAntwoord()['regios']===[],'natuurbrand zonder data: niet beschikbaar');

// ---------------------------------------------------------------- lightning
[$w,$h]=AA_BLIKSEM_PX; $im=imagecreatetruecolor($w,$h); imagesavealpha($im,true); imagealphablending($im,false);
imagefill($im,0,0,imagecolorallocatealpha($im,0,0,0,127)); imagesetpixel($im,0,0,imagecolorallocatealpha($im,255,0,0,0)); imagesetpixel($im,$w-1,$h-1,imagecolorallocatealpha($im,255,200,0,0));
ob_start(); imagepng($im); $png=(string)ob_get_clean();
$c=aaBliksemCellen($png); $bb=AA_BLIKSEM_BBOX;
t(count($c)===2&&abs($c[0][0]-$bb['north'])<0.02&&abs($c[0][1]-$bb['west'])<0.02&&abs($c[1][0]-$bb['south'])<0.02&&abs($c[1][1]-$bb['east'])<0.02,'bliksem: pixels naar cellen (hoeken)');
t(abs(($bb['east']-$bb['west'])/$w*68-2)<0.3&&abs(($bb['north']-$bb['south'])/$h*111-2)<0.3,'bliksemcellen ongeveer 2 km');
t(str_contains(aaBliksemWmsUrl(1765871700000),'TIME=2025-12-16T07%3A55%3A00.000Z')&&str_contains(aaBliksemWmsUrl(1765871700000),'LAYERS=mtg_fd%3Ali_afa'),'bliksem: WMS-adres');
$n=intdiv($nu,300000)*300000-600000;
$zet('lagen_bliksem',['nieuwste'=>$n,'frames'=>[gmdate('YmdHi',intdiv($n-600000,1000))=>['at'=>$n-600000,'cellen'=>[[52.2,5.9]]],gmdate('YmdHi',intdiv($n,1000))=>['at'=>$n,'cellen'=>[[52.21,5.97],[52.23,5.97]]]]]);
$a=aaBliksemAntwoord('https://api.test');
t($a['beschikbaar']&&count($a['cellen'])===3&&$a['cellen'][0]['min']===10&&$a['cellen'][2]['min']===0&&$a['tot']===aaIso($n+300000)&&$a['van']===aaIso($n+300000-1800000),'bliksem-antwoord met ouderdom');
t($a['frames'][1]['url']==='https://api.test/v1/bliksem/'.gmdate('YmdHi',intdiv($n,1000)).'.png','bliksemframe-url');
$zet('lagen_bliksem',['nieuwste'=>$n-3600000,'frames'=>[]]); t(aaBliksemAntwoord('https://x')['beschikbaar']===false,'oude bliksem: niet beschikbaar');

// ---------------------------------------------------------------- radar (existing answer unchanged, frames added)
t(aaRadarInfo('https://x')===['beschikbaar'=>false],'radar zonder sleutel: ongewijzigd');
$obs=intdiv($nu,300000)*300000-300000; $f=aaRadarFrames('https://api.test',$obs,$obs);
t(count($f)===25&&count(array_filter($f,fn($x)=>$x['verwachting']))===12&&$f[12]['at']===aaIso($obs)&&!$f[12]['verwachting']&&$f[24]['at']===aaIso($obs+3600000),'radarframes: uur terug + uur verwachting');
t(str_ends_with($f[24]['url'],'.png?ref='.gmdate('YmdHi',intdiv($obs,1000)))&&str_contains($f[0]['tiles'],'/{z}/{x}/{y}.png'),'radarframe-urls');
t(count(aaRadarFrames('https://x',$obs,null))===13&&count(aaRadarFrames('https://x',$obs,$obs-3600000))===13,'geen (verse) verwachting: alleen het afgelopen uur');
t(aaRadarStempel(gmdate('YmdHi',intdiv($obs,1000)))===$obs&&aaRadarStempel(gmdate('YmdHi',intdiv($obs+60000,1000)))===null&&aaRadarStempel('202001010000')===null,'radarstempel');
$q=aaRadarFrameQuery([0,0,1,1],256,256,$obs+600000,$obs); t(str_contains($q,'DATASET=radar_forecast')&&str_contains($q,'LAYERS=precipitationfc')&&str_contains($q,'DIM_reference_time='),'verwachting uit radar_forecast');
$q=aaRadarFrameQuery([0,0,1,1],256,256,$obs,null); t(str_contains($q,'DATASET=radar_reflectivity_composites')&&str_contains($q,'LAYERS=precipitation&'),'waarneming uit radar_reflectivity_composites');

// ---------------------------------------------------------------- routes: new paths only
$src=(string)file_get_contents(__DIR__.'/../web/_core/aa/routes-lagen.php');
require_once __DIR__.'/../web/_core/aa/routes-lagen.php';
foreach(['/v1/posten/ambulance-n2684319038','/v1/locaties','/v1/radar','/v1/meldingen','/v1/nieuws','/v1/waarschuwingen','/v1/helikopters','/v1/kaart'] as $p){ aaRouteLagen($p); t(true,"$p niet door lagen"); }
t(str_contains((string)file_get_contents(__DIR__.'/../web/_core/aa/routes.php'),"preg_match('#^/v1/posten/([\\w-]{3,60})$#'"),'/v1/posten/{id} ongewijzigd');
echo "PASS: kaartlagen (posten, bruggen, natuurbrand, bliksem, radarframes)\n";
