<?php
declare(strict_types=1);
/**
 * Map layers of A-Alerts 2.1.1 (new data, only additions): posts of all of the Netherlands (/v1/posten), wildfire risk per
 * safety region (/v1/natuurbrand) and lightning of the last half hour (/v1/bliksem). The data is fetched by the cron
 * (aaLagenCron, called at the end of the status run every minute, after its own work) and kept in the kv; the routes only read the kv.
 *
 * Sources (open data, no keys):
 *  - Posts: OpenStreetMap via Overpass (ODbL), daily. The regional posts of data/kazernes.json keep their id and their
 *    statistics (/v1/posten/{id}); helicopter bases come from data/locaties.json.
 *  - Bridges open/closed: NDW open data (DATEX II actueel_beeld: bridgeSwingInOperation; planningsfeed_brugopeningen for the
 *    bridges NDW knows), every 2 minutes.
 *  - Wildfire risk: the public page brandweer.nl/natuurbrandrisico (phase per safety region), hourly.
 *  - Lightning: EUMETSAT MTG Lightning Imager, Accumulated Flash Area (EUMETView WMS, open), every 5 minutes.
 */
require_once __DIR__.'/base.php';

const AA_LAGEN_UA='A-Alerts/2.0 (+https://a-alerts.nl)';
const AA_POST_SOORTEN=['brandweer','ambulance','politie','knrm','helikopter','bruggen'];
const AA_OVERPASS=['https://overpass-api.de/api/interpreter','https://overpass.kumi.systems/api/interpreter','https://maps.mail.ru/osm/tools/overpass/api/interpreter'];
const AA_NDW_ACTUEEL='https://opendata.ndw.nu/actueel_beeld.xml.gz';
const AA_NDW_BRUGPLANNING='https://opendata.ndw.nu/planningsfeed_brugopeningen.xml.gz';
const AA_NATUURBRAND_URL='https://www.brandweer.nl/natuurbrandrisico/';
const AA_BLIKSEM_WMS='https://view.eumetsat.int/geoserver/wms';
/** Lightning area (EPSG:4326) and grid: about 2 x 2 km per pixel. */
const AA_BLIKSEM_BBOX=['west'=>2.0,'east'=>8.5,'south'=>50.3,'north'=>54.0];
const AA_BLIKSEM_PX=[220,205];

function aaLagenGet(string $url, int $timeout, array $headers=[], ?string $post=null): array {
  $ch=curl_init($url);
  $o=[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>$timeout,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_ENCODING=>'',CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3,
    CURLOPT_HTTPHEADER=>array_merge(['User-Agent: '.AA_LAGEN_UA],$headers)];
  if($post!==null){ $o[CURLOPT_POST]=true; $o[CURLOPT_POSTFIELDS]=$post; }
  curl_setopt_array($ch,$o); $b=curl_exec($ch); $c=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  return [$c,is_string($b)?$b:''];
}
function aaLagenKv(string $k): ?array { $v=aaKvGet($k); $d=$v!==null?json_decode($v,true):null; return is_array($d)?$d:null; }
function aaLagenStatus(string $k, array $s): void { try{ aaKvSet('lagen_status:'.$k,aaJson($s+['at'=>aaIso(aaNow())])); }catch(Throwable){} }

// ------------------------------------------------------------------ posts

/** The Overpass query: fire, ambulance, police and KNRM stations and movable bridges of the Netherlands. */
function aaPostenQuery(): string {
  return '[out:json][timeout:110];area["ISO3166-1"="NL"][admin_level=2]->.nl;('
    .'nwr["amenity"="fire_station"](area.nl);nwr["emergency"="ambulance_station"](area.nl);nwr["amenity"="police"](area.nl);'
    .'nwr["emergency"="lifeboat_station"](area.nl);nwr["seamark:type"="rescue_station"](area.nl);'
    .'way["bridge"="movable"](area.nl);way["bridge:movable"](area.nl);node["bridge:movable"](area.nl););out center tags;';
}
/** OSM elements → posts {id, soort, naam, lat, lon, plaats}. Bridges of several ways (one per carriageway) become one. */
function aaPostenUitOsm(array $elements): array {
  $out=[]; $bruggen=[];
  foreach($elements as $e){
    if(!is_array($e))continue; $t=is_array($e['tags']??null)?$e['tags']:[];
    $lat=$e['lat']??($e['center']['lat']??null); $lon=$e['lon']??($e['center']['lon']??null);
    if(!is_numeric($lat)||!is_numeric($lon))continue;
    $osm=substr((string)($e['type']??'n'),0,1).(string)($e['id']??'');
    $soort=null;
    if(($t['amenity']??'')==='fire_station')$soort='brandweer';
    elseif(($t['emergency']??'')==='ambulance_station')$soort='ambulance';
    elseif(($t['amenity']??'')==='police')$soort='politie';
    elseif(($t['emergency']??'')==='lifeboat_station'||(($t['seamark:type']??'')==='rescue_station'&&preg_match('/knrm/i',($t['operator']??'').' '.($t['name']??'').' '.($t['seamark:rescue_station:operator']??''))))$soort='knrm';
    elseif(($t['bridge']??'')==='movable'||isset($t['bridge:movable']))$soort='bruggen';
    if($soort===null)continue;
    if($soort==='politie'&&in_array($t['police']??'',['checkpoint','barracks','training_area','range','storage','car_pound'],true))continue;
    $naam=trim((string)($t['bridge:name']??$t['name']??''));
    $plaats=aaOr(trim((string)($t['addr:city']??'')));
    $x=['id'=>'osm-'.$osm,'soort'=>$soort,'naam'=>$naam!==''?$naam:aaPostNaamStandaard($soort),'lat'=>round((float)$lat,6),'lon'=>round((float)$lon,6),'plaats'=>$plaats,'_osm'=>$osm,'_naam'=>$naam!==''];
    if($soort==='bruggen'){ $bruggen[]=$x; continue; }
    $out[]=$x;
  }
  // Bridges: ways within 80 m of each other are the same bridge (the one with a name leads).
  usort($bruggen,fn($a,$b)=>($b['_naam']<=>$a['_naam'])?:strcmp($a['id'],$b['id']));
  $samen=[];
  foreach($bruggen as $b){ foreach($samen as $s)if(aaAfstandM($s['lat'],$s['lon'],$b['lat'],$b['lon'])<80)continue 2; $samen[]=$b; }
  return array_merge($out,$samen);
}
function aaPostNaamStandaard(string $soort): string {
  return ['brandweer'=>'Brandweerkazerne','ambulance'=>'Ambulancepost','politie'=>'Politiebureau','knrm'=>'KNRM-reddingstation','bruggen'=>'Beweegbare brug','helikopter'=>'Helikopterbasis'][$soort]??'Post';
}
function aaAfstandM(float $la1, float $lo1, float $la2, float $lo2): float {
  $r=M_PI/180; $x=($lo2-$lo1)*$r*cos(($la1+$la2)/2*$r); $y=($la2-$la1)*$r; return sqrt($x*$x+$y*$y)*6371000;
}
/** Merges the OSM posts with the regional posts (their id, name and statistics win) and the helicopter bases. */
function aaPostenSamenvoegen(array $osm): array {
  $regio=[]; foreach(aaData('kazernes') as $k){ if(preg_match('/-([nwr]\d+)$/',(string)$k['id'],$m))$regio[$m[1]]=$k; }
  $uit=[]; $gezien=[];
  foreach($osm as $p){
    $k=$regio[$p['_osm']]??null;
    if($k&&$k['soort']===$p['soort']){ $p=['id'=>$k['id'],'soort'=>$k['soort'],'naam'=>$k['naam'],'lat'=>$k['lat'],'lon'=>$k['lon'],'plaats'=>$k['plaats']??$p['plaats'],'_osm'=>$p['_osm']]; $gezien[$k['id']]=true; }
    $uit[]=$p;
  }
  // Regional posts OSM did not return (renamed, retagged): always present, with their statistics.
  foreach(aaData('kazernes') as $k)if(!isset($gezien[$k['id']])&&in_array($k['soort'],AA_POST_SOORTEN,true))
    $uit[]=['id'=>$k['id'],'soort'=>$k['soort'],'naam'=>$k['naam'],'lat'=>$k['lat'],'lon'=>$k['lon'],'plaats'=>$k['plaats']??null];
  foreach(aaData('locaties')['bases']??[] as $b)
    $uit[]=['id'=>(string)$b['id'],'soort'=>'helikopter','naam'=>(string)$b['naam'],'lat'=>(float)$b['lat'],'lon'=>(float)$b['lon'],'plaats'=>null];
  return $uit;
}
/** Daily: fetch the posts of all of the Netherlands and keep them per kind in the kv. */
function aaPostenVerversen(bool $forceer=false): bool {
  $r=aaKvRow('lagen_posten:brandweer');
  if(!$forceer&&$r&&aaNow()-(int)$r['at']<23*3600000)return false;
  $laatst=(int)(aaKvGet('lagen_posten_poging')??0);
  if(!$forceer&&aaNow()-$laatst<3600000)return false; // a failed round is tried again after an hour
  // Overpass can take a minute: only at night (02:00-05:00 UTC), unless there is no list yet.
  $uur=(int)gmdate('G'); if(!$forceer&&$r&&($uur<2||$uur>=5))return false;
  aaKvSet('lagen_posten_poging',(string)aaNow());
  $q='data='.rawurlencode(aaPostenQuery()); $fout=[]; $start=microtime(true);
  foreach(AA_OVERPASS as $u){
    if(microtime(true)-$start>60)break; // at most one long wait per round: the status cron must go on
    [$c,$b]=aaLagenGet($u,120,['Accept: application/json','Content-Type: application/x-www-form-urlencoded'],$q);
    $d=$c===200?json_decode($b,true):null;
    if(is_array($d['elements']??null)&&count($d['elements'])>500){
      $alle=aaPostenSamenvoegen(aaPostenUitOsm($d['elements'])); $per=array_fill_keys(AA_POST_SOORTEN,[]);
      foreach($alle as $p){ unset($p['_osm'],$p['_naam']); $per[$p['soort']][]=$p; }
      foreach($per as $s=>$l)aaKvSet('lagen_posten:'.$s,aaJson($l));
      aaKvSet('lagen_posten_bijgewerkt',(string)aaNow());
      aaLagenStatus('posten',['ok'=>true,'bron'=>parse_url($u,PHP_URL_HOST),'n'=>count($alle)]);
      return true;
    }
    $fout[]=parse_url($u,PHP_URL_HOST).' '.$c;
  }
  aaLagenStatus('posten',['ok'=>false,'fout'=>implode('; ',$fout)]);
  return false;
}

/** NDW: the bridges NDW knows (planning feed, hourly) and the ones that are open now (actueel_beeld, every 2 minutes). */
function aaNdwBrugRecords(string $xml): array {
  $uit=[];
  if(!preg_match_all('/<sit:situationRecord\b.*?<\/sit:situationRecord>/s',$xml,$m))return $uit;
  foreach($m[0] as $r){
    if(!str_contains($r,'bridgeSwingInOperation'))continue;
    if(!preg_match('/<loc:latitude>([\d.\-]+)<\/loc:latitude>\s*<loc:longitude>([\d.\-]+)<\/loc:longitude>/',$r,$p))continue;
    $code=preg_match('/<loc:externalLocationCode>([^<]+)<\/loc:externalLocationCode>/',$r,$c)?trim($c[1]):sprintf('%.5f,%.5f',$p[1],$p[2]);
    $start=preg_match('/<com:overallStartTime>([^<]+)</',$r,$s)?aaMs($s[1]):null;
    $eind=preg_match('/<com:overallEndTime>([^<]+)</',$r,$e)?aaMs($e[1]):null;
    $kans=preg_match('/<sit:probabilityOfOccurrence>([^<]+)</',$r,$k)?$k[1]:'';
    $uit[]=['code'=>$code,'lat'=>(float)$p[1],'lon'=>(float)$p[2],'start'=>$start,'eind'=>$eind,'zeker'=>$kans==='certain'];
  }
  return $uit;
}
function aaNdwGz(string $url): ?string {
  [$c,$b]=aaLagenGet($url,20);
  if($c!==200||$b==='')return null;
  $x=str_starts_with($b,"\x1f\x8b")?@gzdecode($b):$b;
  return is_string($x)&&$x!==''?$x:null;
}
function aaBruggenVerversen(): void {
  $nu=aaNow();
  $bekend=aaLagenKv('lagen_ndw_bekend')??[];
  $r=aaKvRow('lagen_ndw_bekend');
  if(!$r||$nu-(int)$r['at']>3600000){
    $x=aaNdwGz(AA_NDW_BRUGPLANNING);
    if($x!==null){ foreach(aaNdwBrugRecords($x) as $b)$bekend[$b['code']]=[$b['lat'],$b['lon'],$nu]; }
    // Forget bridges NDW has not mentioned for 60 days.
    $bekend=array_filter($bekend,fn($v)=>$nu-(int)($v[2]??0)<60*86400000);
    aaKvSet('lagen_ndw_bekend',aaJson($bekend));
  }
  $x=aaNdwGz(AA_NDW_ACTUEEL);
  if($x===null){ aaLagenStatus('bruggen',['ok'=>false,'fout'=>'NDW actueel_beeld']); return; }
  $open=[];
  foreach(aaNdwBrugRecords($x) as $b){
    $bekend[$b['code']]=[$b['lat'],$b['lon'],$nu];
    if($b['zeker']&&($b['start']===null||$b['start']<=$nu+60000)&&($b['eind']===null||$b['eind']>$nu))$open[$b['code']]=['lat'=>$b['lat'],'lon'=>$b['lon'],'sinds'=>$b['start']];
  }
  aaKvSet('lagen_ndw_bekend',aaJson($bekend));
  aaKvSet('lagen_bruggen_open',aaJson($open));
  aaLagenStatus('bruggen',['ok'=>true,'open'=>count($open),'bekend'=>count($bekend)]);
}
/** Bridges with open (true/false/null) and sinds: an OSM bridge within 250 m of an NDW bridge gets its state. */
function aaBruggenMetStatus(array $bruggen, array $bekend, array $open): array {
  $gebruikt=[];
  foreach($bruggen as &$b){
    $best=null; $bestM=250.0;
    foreach($bekend as $code=>$v){ $m=aaAfstandM($b['lat'],$b['lon'],(float)$v[0],(float)$v[1]); if($m<$bestM){$bestM=$m;$best=(string)$code;} }
    if($best===null){ $b['open']=null; $b['sinds']=null; continue; }
    $gebruikt[$best]=true; $o=$open[$best]??null;
    $b['open']=$o!==null; $b['sinds']=$o!==null&&$o['sinds']?aaIso((int)$o['sinds']):null;
  }
  unset($b);
  // NDW bridges without an OSM bridge nearby: their own item (position only, no name in the NDW data).
  foreach($bekend as $code=>$v){ $code=(string)$code; if(isset($gebruikt[$code]))continue; $o=$open[$code]??null;
    $bruggen[]=['id'=>'ndw-'.preg_replace('/[^A-Za-z0-9]/','',$code),'soort'=>'bruggen','naam'=>aaPostNaamStandaard('bruggen'),'lat'=>(float)$v[0],'lon'=>(float)$v[1],'plaats'=>null,
      'open'=>$o!==null,'sinds'=>$o!==null&&$o['sinds']?aaIso((int)$o['sinds']):null]; }
  return $bruggen;
}
/** GET /v1/posten?soort=... */
function aaPostenAntwoord(mixed $soort): array {
  $kies=array_values(array_intersect(array_map('trim',explode(',',strtolower((string)($soort??'')))),AA_POST_SOORTEN));
  if(!$kies)$kies=AA_POST_SOORTEN;
  $bijgewerkt=aaKvGet('lagen_posten_bijgewerkt'); $volledig=$bijgewerkt!==null;
  $items=[];
  foreach($kies as $s){
    $l=aaLagenKv('lagen_posten:'.$s);
    if($l===null){ // not fetched yet: the regional posts and the helicopter bases
      $l=array_values(array_filter(aaPostenSamenvoegen([]),fn($p)=>$p['soort']===$s));
    }
    if($s==='bruggen'){ $r=aaKvRow('lagen_bruggen_open'); $vers=$r&&aaNow()-(int)$r['at']<15*60000;
      $l=aaBruggenMetStatus($l,aaLagenKv('lagen_ndw_bekend')??[],$vers?(aaLagenKv('lagen_bruggen_open')??[]):[]);
      if(!$vers)foreach($l as &$b){ $b['open']=null; $b['sinds']=null; } unset($b); }
    foreach($l as $p){ $p['stats']=!str_starts_with((string)$p['id'],'osm-')&&!str_starts_with((string)$p['id'],'ndw-')&&!str_starts_with((string)$p['id'],'basis-')&&aaPostHeeftStats((string)$p['id']);
      $items[]=$p; }
  }
  $rb=aaKvRow('lagen_bruggen_open');
  return ['bijgewerkt'=>$volledig?aaIso((int)$bijgewerkt):null,'bruggen_bijgewerkt'=>$rb?aaIso((int)$rb['at']):null,'volledig'=>$volledig,
    'bron'=>'OpenStreetMap (ODbL); bruggen open/dicht: NDW','items'=>$items];
}
function aaPostHeeftStats(string $id): bool { static $ids=null; $ids??=array_flip(array_column(aaData('kazernes'),'id')); return isset($ids[$id]); }

// ------------------------------------------------------------------ wildfire risk

const AA_NATUURBRAND_FASES=[
  1=>['naam'=>'Fase 1','kleur'=>'groen','advies'=>'Normale situatie. Wees voorzichtig met vuur in de natuur, gooi geen sigaretten of glas weg en meld verdachte situaties bij 112.'],
  2=>['naam'=>'Fase 2','kleur'=>'oranje','advies'=>'Het is al langer droog en het risico op een natuurbrand is groter. Wees extra alert, stook niet en meld verdachte zaken meteen via 112.'],
  3=>['naam'=>'Fase 3','kleur'=>'rood','advies'=>'Zeer groot risico op een natuurbrand. Volg de aanwijzingen van brandweer en terreinbeheerders op; sommige gebieden kunnen gesloten zijn.'],
];
function aaRegioSleutel(string $s): string {
  $s=mb_strtolower(trim(html_entity_decode($s,ENT_QUOTES|ENT_HTML5,'UTF-8'))); $s=strtr($s,['â'=>'a','ê'=>'e','é'=>'e','ë'=>'e','ï'=>'i','ü'=>'u','ö'=>'o']);
  return (string)preg_replace('/[^a-z]/','',$s);
}
/** Region name on the page → number 1-25 (safety regions of data/veiligheidsregios.json, plus spellings used on the page). */
function aaRegioNrVoorNaam(string $naam): ?int {
  static $m=null;
  if($m===null){ $m=[]; foreach(json_decode((string)file_get_contents(__DIR__.'/data/veiligheidsregios.json'),true)['regios']??[] as $r)$m[aaRegioSleutel((string)$r['naam'])]=(int)$r['nr'];
    $m+=['zuidlimburg'=>24,'noordlimburg'=>23,'gooivechtstreek'=>14,'hollandsmidden'=>16,'friesland'=>2]; }
  $k=aaRegioSleutel($naam); return $m[$k]??$m[str_replace('en','',$k)]??null;
}
/** The phase per safety region from the public page (div.risk with div.risk-phase "Fase N"). */
function aaNatuurbrandParse(string $html): array {
  $uit=[];
  if(!preg_match_all('/<div class="risk">\s*(.*?)\s*<div class="risk-phase">\s*Fase\s*([123])\b/su',$html,$m,PREG_SET_ORDER))return $uit;
  foreach($m as [, $naam, $fase]){ $naam=trim(strip_tags($naam)); $nr=aaRegioNrVoorNaam($naam); if($nr===null)continue; $uit[$nr]=['nr'=>$nr,'naam'=>$naam,'fase'=>(int)$fase]; }
  ksort($uit); return array_values($uit);
}
function aaNatuurbrandVerversen(): void {
  $r=aaKvRow('lagen_natuurbrand'); if($r&&aaNow()-(int)$r['at']<3600000)return;
  $oud=aaLagenKv('lagen_natuurbrand');
  if($r&&aaNow()-(int)(aaKvGet('lagen_natuurbrand_poging')??0)<600000)return;
  aaKvSet('lagen_natuurbrand_poging',(string)aaNow());
  [$c,$b]=aaLagenGet(AA_NATUURBRAND_URL,20,['Accept: text/html']);
  $l=$c===200?aaNatuurbrandParse($b):[];
  if(count($l)<20){ aaLagenStatus('natuurbrand',['ok'=>false,'fout'=>"HTTP $c, ".count($l).' regio\'s']); return; }
  // "sinds": the moment the phase of a region last changed (as far as this server has seen).
  $vorig=[]; foreach(is_array($oud['regios']??null)?$oud['regios']:[] as $x)$vorig[(int)$x['nr']]=$x;
  foreach($l as &$x){ $v=$vorig[$x['nr']]??null; $x['sinds']=$v&&(int)$v['fase']===$x['fase']?($v['sinds']??null):($v?aaIso(aaNow()):null); } unset($x);
  aaKvSet('lagen_natuurbrand',aaJson(['regios'=>$l]));
  aaLagenStatus('natuurbrand',['ok'=>true,'n'=>count($l)]);
}
/** GET /v1/natuurbrand */
function aaNatuurbrandAntwoord(): array {
  $r=aaKvRow('lagen_natuurbrand'); $d=$r?json_decode((string)$r['value'],true):null;
  $vers=$r&&aaNow()-(int)$r['at']<6*3600000&&is_array($d['regios']??null);
  $fases=[]; foreach(AA_NATUURBRAND_FASES as $f=>$x)$fases[]=['fase'=>$f]+$x;
  $regios=[]; if($vers)foreach($d['regios'] as $x)$regios[]=['nr'=>(int)$x['nr'],'naam'=>(string)$x['naam'],'fase'=>(int)$x['fase'],'sinds'=>$x['sinds']??null,'advies'=>AA_NATUURBRAND_FASES[(int)$x['fase']]['advies']];
  return ['beschikbaar'=>$vers,'bijgewerkt'=>$r?aaIso((int)$r['at']):null,'bron'=>'Brandweer Nederland','link'=>AA_NATUURBRAND_URL,'fases'=>$fases,'regios'=>$regios];
}

// ------------------------------------------------------------------ lightning

function aaBliksemWmsUrl(int $slot): string {
  $b=AA_BLIKSEM_BBOX;
  return AA_BLIKSEM_WMS.'?'.http_build_query(['SERVICE'=>'WMS','VERSION'=>'1.3.0','REQUEST'=>'GetMap','LAYERS'=>'mtg_fd:li_afa','STYLES'=>'','CRS'=>'EPSG:4326',
    'BBOX'=>$b['south'].','.$b['west'].','.$b['north'].','.$b['east'],'WIDTH'=>AA_BLIKSEM_PX[0],'HEIGHT'=>AA_BLIKSEM_PX[1],'FORMAT'=>'image/png','TRANSPARENT'=>'TRUE',
    'TIME'=>gmdate('Y-m-d\TH:i:00.000\Z',intdiv($slot,1000))]);
}
/** The coloured pixels of a lightning PNG → cells [lat, lon] (centre of the pixel). Needs GD; without GD no cells. */
function aaBliksemCellen(string $png): array {
  if(!function_exists('imagecreatefromstring'))return [];
  $im=@imagecreatefromstring($png); if(!$im)return [];
  $w=imagesx($im); $h=imagesy($im); $b=AA_BLIKSEM_BBOX; $uit=[];
  $tc=imageistruecolor($im);
  for($y=0;$y<$h;$y++)for($x=0;$x<$w;$x++){
    $c=imagecolorat($im,$x,$y); $a=$tc?(($c>>24)&0x7f):(imagecolorsforindex($im,$c)['alpha']??127);
    if($a>=120)continue;
    $uit[]=[round($b['north']-($y+0.5)*($b['north']-$b['south'])/$h,4),round($b['west']+($x+0.5)*($b['east']-$b['west'])/$w,4)];
  }
  imagedestroy($im); return $uit;
}
/** Every 5 minutes: the frames of the last half hour (the newest available one is usually 5-10 minutes old). */
function aaBliksemVerversen(): void {
  $r=aaKvRow('lagen_bliksem'); if($r&&aaNow()-(int)$r['at']<240000)return;
  $oud=aaLagenKv('lagen_bliksem'); $frames=is_array($oud['frames']??null)?$oud['frames']:[];
  $slot=intdiv(aaNow(),300000)*300000; $dir=aaBliksemDir(); $nieuwste=null; $fout=null; $fouten=0;
  for($i=1;$i<=9;$i++){
    $t=$slot-$i*300000; $k=gmdate('YmdHi',intdiv($t,1000));
    if(isset($frames[$k])){ $nieuwste??=$t; continue; }
    if($nieuwste!==null&&$t<$nieuwste-30*60000)break;
    [$c,$b]=aaLagenGet(aaBliksemWmsUrl($t),10,['Accept: image/png']);
    if($c!==200||!str_starts_with($b,"\x89PNG")){ $fout="HTTP $c"; if($c===0||++$fouten>=4)break; continue; }
    @file_put_contents("$dir/$k.png",$b);
    $frames[$k]=['at'=>$t,'cellen'=>aaBliksemCellen($b)]; $nieuwste??=$t;
  }
  if($nieuwste===null){ aaLagenStatus('bliksem',['ok'=>false,'fout'=>$fout??'geen beeld']); aaKvSet('lagen_bliksem',aaJson(['frames'=>$frames,'nieuwste'=>$oud['nieuwste']??null])); return; }
  $frames=array_filter($frames,fn($f)=>(int)$f['at']>$nieuwste-30*60000-1); ksort($frames);
  foreach(glob("$dir/*.png")?:[] as $f)if(time()-@filemtime($f)>3600)@unlink($f);
  aaKvSet('lagen_bliksem',aaJson(['frames'=>$frames,'nieuwste'=>$nieuwste]));
  aaLagenStatus('bliksem',['ok'=>true,'frames'=>count($frames),'cellen'=>array_sum(array_map(fn($f)=>count($f['cellen']),$frames))]);
}
function aaBliksemDir(): string { $d=sys_get_temp_dir().'/aalerts-bliksem-'.substr(hash('sha256',__DIR__),0,12); if(!is_dir($d))@mkdir($d,0700,true); return $d; }
/** GET /v1/bliksem */
function aaBliksemAntwoord(string $base): array {
  $r=aaKvRow('lagen_bliksem'); $d=$r?json_decode((string)$r['value'],true):null;
  $n=is_array($d)&&is_numeric($d['nieuwste']??null)?(int)$d['nieuwste']:null;
  $vers=$n!==null&&aaNow()-$n<40*60000;
  $leeg=['beschikbaar'=>false,'van'=>null,'tot'=>null,'bron'=>'EUMETSAT MTG Lightning Imager','cel_km'=>2,'cellen'=>[],'frames'=>[]];
  if(!$vers)return $leeg;
  $tot=$n+300000; $cellen=[]; $frames=[];
  foreach($d['frames'] as $k=>$f){ $at=(int)$f['at'];
    $frames[]=['at'=>aaIso($at),'url'=>"$base/v1/bliksem/$k.png"];
    foreach($f['cellen'] as [$la,$lo])$cellen[]=['lat'=>$la,'lon'=>$lo,'at'=>aaIso($at),'min'=>intdiv($n-$at,60000)]; }
  return ['beschikbaar'=>true,'van'=>aaIso($tot-30*60000),'tot'=>aaIso($tot),'bron'=>'EUMETSAT MTG Lightning Imager','cel_km'=>2,'cellen'=>$cellen,'frames'=>$frames];
}
function aaBliksemPng(string $k): never {
  $f=aaBliksemDir().'/'.preg_replace('/\D/','',$k).'.png';
  if(!is_file($f)){ http_response_code(404); header('Content-Type: application/json'); header('Access-Control-Allow-Origin: *'); echo json_encode(['error'=>'Niet gevonden']); exit; }
  http_response_code(200); header('Content-Type: image/png'); header('Cache-Control: public, max-age=3600'); header('Access-Control-Allow-Origin: *'); readfile($f); exit;
}

// ------------------------------------------------------------------ cron

/** Called at the end of every status run (every minute): each source on its own schedule, never longer than its budget. */
function aaLagenCron(): void {
  foreach(['aaBliksemVerversen','aaBruggenVerversen','aaNatuurbrandVerversen','aaPostenVerversen'] as $fn){
    if($fn==='aaBruggenVerversen'){ $r=aaKvRow('lagen_bruggen_open'); if($r&&aaNow()-(int)$r['at']<110000)continue; }
    try{ $fn(); }catch(Throwable $e){ error_log('[aa lagen '.$fn.'] '.$e->getMessage()); }
  }
  // Stookwijzer (stookwijzer.php): advice every 30 minutes, pushes, news at code rood, areas once a day.
  try{ require_once __DIR__.'/stookwijzer.php'; aaStookCron(); }catch(Throwable $e){ error_log('[aa stookwijzer] '.$e->getMessage()); }
}
