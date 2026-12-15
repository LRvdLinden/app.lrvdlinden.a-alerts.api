<?php
declare(strict_types=1);
/**
 * Nationwide access per device. The beheer gives one install (installs.landelijk = 1) access to the alerts of the whole
 * country; every other device, the website, Homey, widgets and the statistics keep seeing the working area only.
 *
 * - Storage: the P2000 intake also keeps alerts outside the working area, with meldingen.landelijk = 1, no geocoding, no
 *   incident linking and no other processing; they are deleted after 7 days (aaOpruimenLandelijk).
 * - Recognition: header X-AAlerts-Installatie (the full install id) next to the token. Only an install with
 *   landelijk = 1 counts; without the header, or for any other install, everything behaves as before.
 * - Reading: only the functions in this file and the push drain use AA_SELECT_ALLE; everything else reads AA_SELECT
 *   (landelijk = 0). Answers with nationwide alerts are never cacheable (private, no-store).
 */
require_once __DIR__.'/meldingen.php';
require_once __DIR__.'/toegang.php';
require_once __DIR__.'/waarschuwingen.php';
require_once __DIR__.'/nieuws.php';

const AA_LANDELIJK_BEWAAR_MS=7*86400000;
const AA_LANDELIJK_HEADERS=['Cache-Control'=>'private, no-store','Vary'=>'X-AAlerts-Installatie, X-AAlerts-Token'];

/** The install id from the header, lower case, or null when absent or malformed. */
function aaInstallIdUitHeader(): ?string {
  $id=strtolower(trim((string)($_SERVER['HTTP_X_AALERTS_INSTALLATIE']??'')));
  return preg_match('/^[0-9a-f-]{32,40}$/',$id)?$id:null;
}
function aaInstallLandelijk(?string $id): bool {
  if($id===null||!preg_match('/^[0-9a-f-]{32,40}$/',$id))return false;
  try{ $q=aaDb()->prepare('SELECT landelijk FROM installs WHERE id = ?'); $q->execute([$id]); return (int)$q->fetchColumn()===1; }catch(Throwable){ return false; }
}
/** This request comes from a device with nationwide access: a valid token (when the gate is on) and a landelijk install. */
function aaLandelijkToestel(): bool {
  static $c=null; if($c!==null)return $c;
  $id=aaInstallIdUitHeader(); if($id===null)return $c=false;
  if(setting('AALERTS_KEY')!==''&&!aaTokenGeldig((string)($_SERVER['HTTP_X_AALERTS_TOKEN']??'')))return $c=false;
  return $c=aaInstallLandelijk($id);
}

/** Centre of a Dutch place by name (only when the name is unique in the country), for alerts without a coordinate. */
function aaLandelijkCentrum(mixed $stad): ?array {
  static $m=null;
  if($m===null){ $m=[]; foreach(aaData('woonplaatsen') as $p){ $k=aaPlaatsKey($p[0]); $m[$k]=isset($m[$k])?false:[(float)$p[2],(float)$p[3]]; } }
  $k=aaPlaatsKey($stad); return $k!==''&&is_array($m[$k]??null)?$m[$k]:null;
}

/**
 * GET /v1/meldingen?gebied=nl|straal for a device with nationwide access (the caller checks aaLandelijkToestel()).
 * nl: every alert (working area + nationwide), newest first, limit/before paging as the normal list.
 * straal: alerts with a coordinate within $km (1–150) of lat/lon (bounding box in SQL, then haversine), last 30 days.
 */
function aaListMeldingenGebied(string $gebied, mixed $limit=null, mixed $before=null, mixed $lat=null, mixed $lon=null, mixed $km=null): array {
  $lim=min(max((int)($limit?:300),1),1000);
  $w=' AND COALESCE(o.hidden, 0) = 0'; $arg=[];
  if($before!==null&&$before!==''){ $w.=' AND m.datum < ?'; $arg[]=aaMs($before)??0; }
  if($gebied!=='straal'){
    $q=aaDb()->prepare(AA_SELECT_ALLE.$w.' ORDER BY m.datum DESC, m.volgorde ASC LIMIT '.$lim); $q->execute($arg);
    return array_map('aaMeldingAPI',$q->fetchAll());
  }
  $la=is_numeric($lat)?(float)$lat:NAN; $lo=is_numeric($lon)?(float)$lon:NAN;
  if(!is_finite($la)||!is_finite($lo)||$la<-90||$la>90||$lo<-180||$lo>180)throw new AaGebiedFout('lat en lon zijn verplicht bij gebied=straal');
  $k=is_numeric($km)?(float)$km:25.0; $k=max(1.0,min(150.0,$k));
  $dLat=$k/110.57; $dLon=$k/max(1.0,111.32*cos($la*M_PI/180));
  // Alerts of the working area without a coordinate get their place centre in the API (aaMeldingAPI): include those places too.
  $centra=[]; foreach(aaPlaatsen() as $p)if(!empty($p['woonplaats'])&&is_numeric($p['lat']??null)&&is_numeric($p['lon']??null)&&aaDistanceKm($la,$lo,(float)$p['lat'],(float)$p['lon'])<=$k)foreach(aaKeysOf($p) as $x)$centra[$x]=true;
  $plek='(m.lat BETWEEN ? AND ? AND m.lon BETWEEN ? AND ?)'; $parg=[$la-$dLat,$la+$dLat,$lo-$dLon,$lo+$dLon];
  if($centra){ $plek='('.$plek." OR (m.lat IS NULL AND m.landelijk = 0 AND LOWER(REPLACE(m.stad,'-',' ')) IN (".implode(',',array_fill(0,count($centra),'?')).')))'; $parg=array_merge($parg,array_keys($centra)); }
  $w.=' AND m.datum > ? AND '.$plek; $arg=array_merge($arg,[aaNow()-30*86400000],$parg);
  $q=aaDb()->prepare(AA_SELECT_ALLE.$w.' ORDER BY m.datum DESC, m.volgorde ASC LIMIT '.min(2000,$lim*2)); $q->execute($arg);
  $uit=[];
  foreach($q->fetchAll() as $r){ $m=aaMeldingAPI($r);
    if($m['lat']===null||$m['lon']===null||aaDistanceKm($la,$lo,(float)$m['lat'],(float)$m['lon'])>$k)continue;
    $uit[]=$m; if(count($uit)>=$lim)break; }
  return $uit;
}
final class AaGebiedFout extends RuntimeException {}

/**
 * Stores alerts outside the working area (landelijk = 1): no geocoding, no incident, no stations, no Homey. A coordinate
 * from the stream, or else the centre of the place when the name is unique. Returns the alerts that were added.
 */
function aaIngestLandelijk(array $parsed): array {
  if(!$parsed||setting('LANDELIJK_OPSLAAN')==='0')return [];
  $known=aaKnownGuids(array_column($parsed,'guid')); $added=[]; $gezien=[];
  foreach($parsed as $m){
    if(isset($known[$m['guid']])||isset($gezien[$m['guid']]))continue; $gezien[$m['guid']]=true;
    $m['landelijk']=1; $m['incident']=null; $m['dedup_key']??=aaDedupKey($m);
    if(($m['lat']??null)===null||($m['lon']??null)===null){
      $c=aaLandelijkCentrum($m['stad']??''); $m['lat']=null; $m['lon']=null;
      if($c){ [$m['lat'],$m['lon']]=$c; $m['vlaggen']=trim(implode(',',array_filter([$m['vlaggen']??null,'plaatscentrum'])),','); }
    }
    try{ if(aaInsertMelding($m))$added[]=$m; }catch(Throwable $e){ error_log('[aa landelijk insert] '.$e->getMessage()); }
  }
  // Pushes only to devices with nationwide access and gebied nl/straal (push.php), only for recent alerts.
  $recent=array_values(array_filter($added,fn($m)=>aaNow()-$m['datum']<15*60000));
  if($recent&&in_array(setting('PUSH_ACTIEF'),['1','eigen'],true)&&is_file(__DIR__.'/push.php')){
    try{ require_once __DIR__.'/push.php'; if(!aaLandelijkeDevices())return $added; usort($recent,fn($a,$b)=>$a['datum']<=>$b['datum']); $n=0; foreach($recent as $m)$n+=aaQueueMelding($m); if($n)aaDrain(); }catch(Throwable $e){ error_log('[aa landelijk push] '.$e->getMessage()); }
  }
  return $added;
}

/** Housekeeping: nationwide alerts older than 7 days go (in batches, by the index on landelijk + datum). */
function aaOpruimenLandelijk(int $batch=5000, int $rondes=10): int {
  $n=0; $st=aaDb()->prepare('DELETE FROM meldingen WHERE landelijk = 1 AND datum < ? LIMIT '.max(1,$batch));
  for($i=0;$i<$rondes;$i++){ $st->execute([aaNow()-AA_LANDELIJK_BEWAAR_MS]); $d=$st->rowCount(); $n+=$d; if($d<$batch)break; }
  return $n;
}

/**
 * Measurement of the stream per hour (kv p2000_stroom): items in the stream, in the working area, outside it, and the
 * nationwide alerts actually added. Kept for 48 hours; written once per cron run.
 */
function aaStroomNoteer(int $items, int $werkgebied, int $buiten, int $landelijkNieuw): void {
  if(!$items&&!$landelijkNieuw)return;
  $d=aaParse(aaKvGet('p2000_stroom'),[]); $uren=is_array($d['uren']??null)?$d['uren']:[];
  $uur=gmdate('Y-m-d\TH',intdiv(aaNow(),1000)); $u=$uren[$uur]??['items'=>0,'werkgebied'=>0,'buiten'=>0,'landelijk_nieuw'=>0];
  $u['items']+=$items; $u['werkgebied']+=$werkgebied; $u['buiten']+=$buiten; $u['landelijk_nieuw']+=$landelijkNieuw; $uren[$uur]=$u;
  ksort($uren); $uren=array_slice($uren,-48,null,true);
  $tot=['items'=>0,'werkgebied'=>0,'buiten'=>0,'landelijk_nieuw'=>0]; foreach($uren as $x)foreach($tot as $k=>$_)$tot[$k]+=(int)($x[$k]??0);
  aaKvSet('p2000_stroom',aaJson(['bijgewerkt'=>aaIso(aaNow()),'uren'=>(object)$uren,'totaal'=>$tot,'sinds'=>array_key_first($uren)]));
}

// ------------------------------------------------------------------ deel 2: waarschuwingen, nieuws, onderdelen

/** What the server delivers nationwide for a device with access (GET /v1/toegang "onderdelen"). */
function aaLandelijkOnderdelen(): array {
  $o=['p2000','waarschuwingen','nieuws','lucht'];
  // Traffic follows its own module: listed once that module supports gebied (hook aaVerkeerGebiedKlaar, or "gebied" in its routes).
  $v=false; if(function_exists('aaVerkeerGebiedKlaar'))$v=(bool)aaVerkeerGebiedKlaar();
  else foreach(['routes-verkeer.php','verkeer-lib.php'] as $f){ $p=__DIR__.'/'.$f; if(is_file($p)&&str_contains((string)file_get_contents($p),"'gebied'")){$v=true;break;} }
  if($v)array_splice($o,3,0,['verkeer']);
  return $o;
}

/** Parse and clamp the circle of gebied=straal (km 1–150, default 25), or throw AaGebiedFout. */
function aaGebiedCirkel(mixed $lat, mixed $lon, mixed $km): array {
  $la=is_numeric($lat)?(float)$lat:NAN; $lo=is_numeric($lon)?(float)$lon:NAN;
  if(!is_finite($la)||!is_finite($lo)||$la<-90||$la>90||$lo<-180||$lo>180)throw new AaGebiedFout('lat en lon zijn verplicht bij gebied=straal');
  $k=is_numeric($km)?(float)$km:25.0; return [$la,$lo,max(1.0,min(150.0,$k))];
}

/**
 * GET /v1/waarschuwingen?gebied=nl|straal for a device with nationwide access: the same list as now (days, kind, vnog)
 * plus the warnings outside the working area; straal = only warnings that touch the circle (area, circle or point).
 */
function aaListWarningsGebied(string $gebied, mixed $days=null, bool $kind=false, bool $vnog=false, mixed $lat=null, mixed $lon=null, mixed $km=null): array {
  $cirkel=$gebied==='straal'?aaGebiedCirkel($lat,$lon,$km):null;
  $n=is_numeric($days)?(float)$days:0; $since=aaNow()-(int)(min($n?:7,30)*AA_DAY);
  $q=aaDb()->prepare(AA_PUBLIC_SELECT_ALLE." AND (COALESCE(w.end_at, w.start_at) >= ? OR w.status != 'beeindigd') ORDER BY w.start_at DESC, w.volgorde DESC LIMIT 400"); $q->execute([$since]);
  $out=[];
  foreach($q->fetchAll() as $r){ if(!$kind&&in_array($r['bron'],AA_KIND_BRONNEN,true))continue; if(!$vnog&&$r['bron']==='vnog')continue;
    $w=aaWarningAPI(aaWithOverride($r)); if($cirkel&&!aaWarningRaaktCirkel($w,$cirkel[0],$cirkel[1],$cirkel[2]))continue; $out[]=$w; }
  return $out;
}

/**
 * Police news outside the working area, fetched on request (only for devices with nationwide access) and kept in kv,
 * never in the news table (so the website, Homey and pushes never see it). One request per place every 10 minutes:
 * nl = the latest of the whole country; straal = around lat/lon rounded to 0.05 degrees and km rounded to 5.
 */
function aaPolitieLandelijk(?array $cirkel): array {
  require_once __DIR__.'/bronnen-parse.php';
  $sleutel=$cirkel?sprintf('%.2f,%.2f,%d',round($cirkel[0]*20)/20,round($cirkel[1]*20)/20,(int)(ceil($cirkel[2]/5)*5)):'nl';
  $lk='nieuws_land_lijst:'.$sleutel; $r=aaKvRow($lk); $oud=$r?aaParse((string)$r['value'],[]):null;
  if(!$r||aaNow()-(int)$r['at']>10*60000){
    aaKvSet($lk,aaJson(is_array($oud)?$oud:[])); // claims the round (others keep the old list meanwhile)
    try{
      $q=['language'=>'nl','maxnumberofitems'=>'50','offset'=>'0']; if($cirkel){ [$la,$lo,$k]=explode(',',$sleutel); $q+=['lat'=>$la,'lon'=>$lo,'radius'=>$k]; }
      $ch=curl_init('https://api.politie.nl/v4/nieuws?'.http_build_query($q));
      curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_ENCODING=>'',CURLOPT_HTTPHEADER=>['Accept: application/json','User-Agent: A-Alerts/2.0 (+https://a-alerts.nl)']]);
      $b=curl_exec($ch); $c=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
      if($c===204)$b='{"nieuwsberichten":[]}'; elseif($c<200||$c>=300)throw new RuntimeException('HTTP '.$c);
      $ids=[];
      foreach((json_decode((string)$b,true)['nieuwsberichten']??[]) as $n){ $p=aaPolitieItem($n,true); if(!$p)continue;
        $id=aaNieuwsId('p',$p['bronId']); $ids[]=$id; $ik='nieuws_land:'.$id; $nieuw=aaJson(['id'=>$id]+$p);
        $bestaand=aaKvRow($ik); if(!$bestaand||$bestaand['value']!==$nieuw)aaKvSet($ik,$nieuw); }
      aaKvSet($lk,aaJson($ids)); $oud=$ids;
    }catch(Throwable $e){ error_log('[aa politie landelijk] '.$e->getMessage()); }
  }
  $uit=[]; foreach(is_array($oud)?$oud:[] as $id){ $v=aaParse(aaKvGet('nieuws_land:'.$id),null); if(is_array($v))$uit[]=$v; }
  return $uit;
}
/** News row shape (as aaSamenvatting expects it) for a police item from aaPolitieLandelijk. */
function aaPolitieRij(array $p): array {
  return ['id'=>$p['id'],'soort'=>'politie','bron'=>'politie','ref'=>$p['bronId'],'titel'=>$p['titel'],'intro'=>$p['intro'],'plaats'=>$p['plaats'],'lat'=>$p['lat'],'lon'=>$p['lon'],
    'url'=>$p['url'],'categorie'=>$p['categorie'],'status'=>null,'niveau'=>null,'at'=>(int)$p['at'],'foto'=>null,'stock_foto'=>null,'is_liveblog'=>0,'n_updates'=>0,'laatste_update'=>null,
    'hidden'=>0,'aantal'=>0,'data'=>null,'_data'=>['alineas'=>$p['alineas']??[],'plaatsen'=>$p['plaatsen']??[]]];
}
/** Place of a news item (coordinate, else the centre of its place), or null. */
function aaNieuwsPlek(array $x): ?array {
  if(isset($x['_lat'],$x['_lon'])&&$x['_lat']!==null&&$x['_lon']!==null)return [(float)$x['_lat'],(float)$x['_lon']];
  $c=aaWoonplaatsCentrum($x['plaats']??''); if($c)return [(float)$c['lat'],(float)$c['lon']];
  $c=aaLandelijkCentrum($x['plaats']??''); return $c?:null;
}
/**
 * GET /v1/nieuws?gebied=nl|straal for a device with nationwide access: the normal list plus police news of the whole
 * country (nl) or around the circle (straal; then the normal items only when their place lies within the circle or
 * they have no place, such as weather articles). Newest first, limit/before as the normal list.
 */
function aaListNieuwsGebied(string $origin, string $gebied, mixed $soort=null, mixed $limit=null, mixed $before=null, mixed $lat=null, mixed $lon=null, mixed $km=null): array {
  $cirkel=$gebied==='straal'?aaGebiedCirkel($lat,$lon,$km):null;
  $lim=min(max((int)(is_numeric($limit)?$limit:0)?:40,1),100);
  $gewoon=aaListNieuws($origin,$soort,100,$before);
  if($cirkel){
    $plekken=[]; foreach(aaDb()->query('SELECT id, lat, lon FROM nieuws WHERE lat IS NOT NULL AND at > '.(aaNow()-8*86400000))->fetchAll() as $r)$plekken[$r['id']]=[(float)$r['lat'],(float)$r['lon']];
    $gewoon=array_values(array_filter($gewoon,function($x)use($cirkel,$plekken){
      if(!in_array($x['soort'],['politie','regionaal'],true)&&empty($x['plaats']))return true;
      $p=$plekken[$x['id']]??aaNieuwsPlek($x); if(!$p)return !in_array($x['soort'],['politie','regionaal'],true);
      return aaDistanceKm($cirkel[0],$cirkel[1],$p[0],$p[1])<=$cirkel[2]; }));
  }
  $land=[];
  if($soort===null||$soort===''||$soort==='politie'){
    $bekend=array_flip(array_column($gewoon,'id')); $stock=aaStockFotos(); $grens=aaNow()-AA_NIEUWS_DAGEN*86400000; $voor=$before!==null&&$before!==''?(aaMs($before)??PHP_INT_MAX):PHP_INT_MAX;
    foreach(aaPolitieLandelijk($cirkel) as $p){
      if(isset($bekend[$p['id']])||(int)$p['at']<$grens||(int)$p['at']>=$voor)continue;
      if($cirkel){ $pl=$p['lat']!==null?[(float)$p['lat'],(float)$p['lon']]:aaNieuwsPlek(['plaats'=>$p['plaats']]); if($pl&&aaDistanceKm($cirkel[0],$cirkel[1],$pl[0],$pl[1])>$cirkel[2])continue; }
      $land[]=aaSamenvatting(aaPolitieRij($p),$origin,$stock)+['landelijk'=>true];
    }
  }
  $alles=array_merge($gewoon,$land);
  usort($alles,fn($a,$b)=>strcmp((string)$b['bijgewerkt'],(string)$a['bijgewerkt']));
  return array_slice($alles,0,$lim);
}
/** GET /v1/nieuws/{id} of a nationwide police item (only for a device with nationwide access). */
function aaGetNieuwsLandelijk(string $origin, string $id): ?array {
  $p=aaParse(aaKvGet('nieuws_land:'.$id),null); if(!is_array($p)||(int)($p['at']??0)<aaNow()-AA_NIEUWS_DAGEN*86400000)return null;
  return array_merge(aaSamenvatting(aaPolitieRij($p),$origin,aaStockFotos()),['alineas'=>$p['alineas']??[],'plaatsen'=>aaOr($p['plaatsen']??null),'tijdlijn'=>[],'weer'=>null,'bron_naam'=>'politie.nl','landelijk'=>true]);
}
/** Housekeeping of the nationwide police news in kv (older than 8 days). */
function aaOpruimenNieuwsLandelijk(): int {
  $q=aaDb()->prepare("DELETE FROM kv WHERE `key` LIKE 'nieuws_land%' AND at < ?"); $q->execute([aaNow()-8*86400000]); return $q->rowCount();
}
