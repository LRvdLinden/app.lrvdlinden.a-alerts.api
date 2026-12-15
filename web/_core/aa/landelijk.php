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
