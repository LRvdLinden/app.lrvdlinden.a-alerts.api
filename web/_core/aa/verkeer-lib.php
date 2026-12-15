<?php
declare(strict_types=1);
/**
 * Traffic (verkeer.js): the small result of the A-Alerts verkeer service (NDW open data, speed cameras from OSM),
 * fetched once a minute by the own cron with ETag, stored in kv "verkeer" exactly like the Worker.
 */
require_once __DIR__.'/base.php';

/** kv.js kvWrite: only when the value changed, heartbeat keys at most once per interval. */
function aaLKvWrite(string $key, ?string $value, ?int $now=null): void {
  $now??=aaNow(); $iv=0;
  foreach([['/^(cron_run|feed_ok)$/',90000],['/^status_heli_ok$/',120000],['/^(bron_ok:.+|status_weer_ok)$/',240000],['/^verkeer$/',120000],['/^verkeer_vers$/',120000]] as [$re,$ms])if(preg_match($re,$key)){$iv=$ms;break;}
  $old=aaKvRow($key);
  if($old&&$old['value']===$value)return;
  if($old&&$now-(int)$old['at']<$iv)return;
  aaDb()->prepare('INSERT INTO kv (`key`, value, at) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE value = VALUES(value), at = VALUES(at)')->execute([$key,$value,$now]);
}
function aaVerkeerConfigured(): bool { return setting('VERKEER_URL')!==''&&setting('VERKEER_TOKEN')!==''; }
function aaVerkeerLees(string $key='verkeer'): ?array { $v=aaKvGet($key); $d=$v?json_decode($v,true):null; return is_array($d)?$d:null; }
/**
 * GET /v1/verkeer: the region (as always). ?landelijk=1: all of the Netherlands, every item with "regio": true/false;
 * optional bbox=west,south,east,north (degrees) to get only what is on the map.
 */
function aaVerkeer(bool $landelijk=false, ?array $bbox=null): array {
  $v=$landelijk?(aaVerkeerLees('verkeer_nl')??aaVerkeerLees()):aaVerkeerLees();
  $r=aaVerkeerUit($v);
  if($landelijk){ $r['landelijk']=true;
    if($bbox){ [$w,$z,$o,$n]=$bbox; $r['items']=array_values(array_filter($r['items'],fn($i)=>!empty($i['regio'])||(is_numeric($i['lat']??null)&&is_numeric($i['lon']??null)&&$i['lat']>=$z&&$i['lat']<=$n&&$i['lon']>=$w&&$i['lon']<=$o))); } }
  return $r;
}
function aaVerkeerUit(?array $v): array {
  if(!$v||empty($v['data']))return ['beschikbaar'=>aaVerkeerConfigured(),'bijgewerkt'=>null,'items'=>[],'gepland'=>[],'flitsers'=>[],'reistijden'=>[]];
  $d=$v['data']; $vers=aaKvGet('verkeer_vers');
  $t=array_values(array_filter([$d['opgehaald']??null,$vers],fn($x)=>aaOr($x)!==null)); sort($t,SORT_STRING); $opgehaald=$t?end($t):null;
  $oud=aaNow()-((aaMs($opgehaald)??0)?:((int)($v['at']??0)))>15*60000;
  return ['beschikbaar'=>true,'bijgewerkt'=>$d['bijgewerkt']??null,'verouderd'=>$oud,'items'=>$oud?[]:($d['items']??[]),'gepland'=>aaOr($d['gepland']??null)??[],'flitsers'=>aaOr($d['flitsers']??null)??[],'reistijden'=>$oud?[]:(aaOr($d['reistijden']??null)??[]),
    'bron'=>'NDW open data (Rijkswaterstaat, provincies en gemeenten); flitsers © OpenStreetMap-bijdragers'];
}
/** verkeerRun: once a minute from the cron. */
function aaVerkeerRun(): array {
  if(!aaVerkeerConfigured())return ['ok'=>false,'reden'=>'niet ingesteld'];
  $now=aaNow();
  try{
    $oud=aaVerkeerLees();
    $hdr=['Authorization: Bearer '.setting('VERKEER_TOKEN'),'Accept: application/json']; if(!empty($oud['etag']))$hdr[]='If-None-Match: '.$oud['etag'];
    $headers=[];
    // All of the Netherlands in one request (items with "regio"); the region list is cut from it below.
    $ch=curl_init(rtrim(setting('VERKEER_URL'),'/').'/verkeer?landelijk=1');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_ENCODING=>'',CURLOPT_HTTPHEADER=>$hdr,
      CURLOPT_HEADERFUNCTION=>function($c,$l)use(&$headers){$p=explode(':',$l,2);if(count($p)===2)$headers[strtolower(trim($p[0]))]=trim($p[1]);return strlen($l);}]);
    $body=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    $ndwOud=function($o)use($now){$t=aaMs($o)??0;return $t&&$now-$t>600000?$now-$t:0;};
    $vers=$headers['x-opgehaald']??null;
    if($code===304){ $o=$vers??($oud['data']['opgehaald']??null); if($vers)aaLKvWrite('verkeer_vers',$vers,$now); $r=['ok'=>true,'nieuw'=>false,'ndwOud'=>$ndwOud($o)]; }
    else{
      if($code<200||$code>=300)throw new RuntimeException('verkeer HTTP '.$code);
      $data=json_decode((string)$body,true); if(!is_array($data)||!is_array($data['items']??null)||!array_is_list($data['items']))throw new RuntimeException('verkeer: geen lijst');
      if(empty($data['flitsers'])&&!empty($oud['data']['flitsers']))$data['flitsers']=$oud['data']['flitsers'];
      // A service without the national list sends the region only (no "landelijk"): then both lists are the region.
      $regio=$data; if(!empty($data['landelijk'])){ $regio['items']=array_values(array_filter($data['items'],fn($i)=>($i['regio']??true)!==false)); unset($regio['landelijk']);
        foreach($regio['items'] as &$i)unset($i['regio']); unset($i); }
      aaLKvWrite('verkeer',aaJson(['etag'=>$headers['etag']??null,'at'=>aaNow(),'data'=>$regio]));
      aaLKvWrite('verkeer_nl',aaJson(['etag'=>$headers['etag']??null,'at'=>aaNow(),'data'=>$data]));
      if(!empty($data['opgehaald']))aaLKvWrite('verkeer_vers',(string)$data['opgehaald'],$now);
      $r=['ok'=>true,'nieuw'=>true,'items'=>count($data['items']),'ndwOud'=>$ndwOud($data['opgehaald']??null)];
    }
    if($r['ndwOud'])aaLKvWrite('bron_fout:verkeer','NDW-gegevens zijn '.(int)round($r['ndwOud']/60000).' min oud',$now); else aaLKvWrite('bron_ok:verkeer',(string)$now,$now);
    return $r;
  }catch(Throwable $e){ aaLKvWrite('bron_fout:verkeer',$e->getMessage(),$now); throw $e; }
}

// ------------------------------------------------------------------ heel Nederland voor landelijke toestellen (A-Alerts 2.1.0)
/**
 * Devices with nationwide access (landelijk.php, aaLandelijkToestel) ask GET /v1/verkeer?gebied=nl or
 * ?gebied=straal&lat=&lon=&km= (km 1–150, default 25), optionally with regios=<nr>,<nr> (safety regions 1–25). Everybody else gets the region exactly as before. Sources:
 * kv "verkeer_nl" (current picture + jams of all of NL, every item with "regio"), kv "verkeer_nl_extra" (planned works and
 * speed cameras of all of NL, from the service's /verkeer/nl, fetched by the cron with ETag) and the travel times per area,
 * asked of the service on request (only these devices ask) and kept a minute per area in a temp file.
 */
function aaVerkeerGebiedKlaar(): bool { return true; }

/** The area of a request: ['soort'=>'nl'] or ['soort'=>'straal','lat'=>..,'lon'=>..,'km'=>..]; AaGebiedFout (400) when straal lacks lat/lon. */
function aaVerkeerGebiedUit(array $q): array {
  if(($q['gebied']??'')!=='straal')return ['soort'=>'nl'];
  $la=is_numeric($q['lat']??null)?(float)$q['lat']:NAN; $lo=is_numeric($q['lon']??null)?(float)$q['lon']:NAN;
  if(!is_finite($la)||!is_finite($lo)||$la<-90||$la>90||$lo<-180||$lo>180)throw new AaGebiedFout('lat en lon zijn verplicht bij gebied=straal');
  $km=is_numeric($q['km']??null)?(float)$q['km']:25.0;
  return ['soort'=>'straal','lat'=>$la,'lon'=>$lo,'km'=>max(1.0,min(150.0,$km))];
}
/** An item (point and/or line [lon, lat]) lies within the circle. */
function aaVerkeerInStraal(array $i, array $g): bool {
  if(is_numeric($i['lat']??null)&&is_numeric($i['lon']??null)&&aaDistanceKm($g['lat'],$g['lon'],(float)$i['lat'],(float)$i['lon'])<=$g['km'])return true;
  foreach((is_array($i['lijn']??null)?$i['lijn']:[]) as $p)if(is_array($p)&&is_numeric($p[0]??null)&&is_numeric($p[1]??null)&&aaDistanceKm($g['lat'],$g['lon'],(float)$p[1],(float)$p[0])<=$g['km'])return true;
  return false;
}
/**
 * An item lies in one of the safety regions (regios=, landelijk.php aaVrVan): its point, or a point of its line (at most
 * 12 checked). Items of the working area ("regio" not false) belong to region 6, as the alerts do.
 */
function aaVerkeerInRegios(array $i, array $regios): bool {
  if(($i['regio']??true)!==false&&in_array(6,$regios,true))return true;
  $vr=aaVrVan($i['lat']??null,$i['lon']??null); if($vr!==null&&in_array($vr,$regios,true))return true;
  $lijn=is_array($i['lijn']??null)?array_values($i['lijn']):[]; $stap=max(1,intdiv(count($lijn),12));
  for($k=0;$k<count($lijn);$k+=$stap){ $p=$lijn[$k]; if(is_array($p)&&($v=aaVrVan($p[1]??null,$p[0]??null))!==null&&in_array($v,$regios,true))return true; }
  return false;
}
/** Items of the area (and of the regions, when given), every item outside the region marked "landelijk": true ("regio" kept). */
function aaVerkeerFilter(array $items, array $g): array {
  $uit=[]; $regios=$g['regios']??[];
  foreach($items as $i){ if(!is_array($i))continue; if($g['soort']==='straal'&&!aaVerkeerInStraal($i,$g))continue;
    if($regios&&!aaVerkeerInRegios($i,$regios))continue;
    if(($i['regio']??true)===false)$i['landelijk']=true; $uit[]=$i; }
  return $uit;
}
/** Travel times of the area from the service (?nl=1 or ?lat&lon&km), a minute per rounded area; [] when the service fails. */
function aaVerkeerReistijdenGebied(array $g): ?array {
  if(!aaVerkeerConfigured())return null;
  $qs=$g['soort']==='nl'?'nl=1':http_build_query(['lat'=>round($g['lat'],2),'lon'=>round($g['lon'],2),'km'=>(int)round($g['km'])]);
  $f=sys_get_temp_dir().'/aalerts-rt-'.substr(hash('sha256',__DIR__.'|'.$qs),0,16).'.json';
  if(is_file($f)&&time()-(int)filemtime($f)<60){ $d=json_decode((string)@file_get_contents($f),true); if(is_array($d))return $d; }
  $ch=curl_init(rtrim(setting('VERKEER_URL'),'/').'/reistijden?'.$qs);
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_ENCODING=>'',
    CURLOPT_HTTPHEADER=>['Authorization: Bearer '.setting('VERKEER_TOKEN'),'Accept: application/json']]);
  $body=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  $d=$code===200?json_decode((string)$body,true):null;
  if(!is_array($d)||!is_array($d['reistijden']??null))return null;
  $r=$d['reistijden']; @file_put_contents($f,json_encode($r,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),LOCK_EX);
  return $r;
}
/** GET /v1/verkeer?gebied=nl|straal for a device with nationwide access (the caller checks aaLandelijkToestel()). */
function aaVerkeerGebied(array $q): array {
  $g=aaVerkeerGebiedUit($q); $regios=aaRegiosParam($q['regios']??null); if($regios)$g['regios']=$regios;
  $r=aaVerkeerUit(aaVerkeerLees('verkeer_nl')??aaVerkeerLees());
  $x=aaVerkeerLees('verkeer_nl_extra'); $extra=is_array($x['data']??null)?$x['data']:null;
  $r['items']=aaVerkeerFilter($r['items'],$g);
  $r['gepland']=aaVerkeerFilter($extra&&is_array($extra['gepland']??null)?$extra['gepland']:$r['gepland'],$g);
  $r['flitsers']=aaVerkeerFilter($extra&&is_array($extra['flitsers']??null)?$extra['flitsers']:$r['flitsers'],$g);
  if(empty($r['verouderd'])){ $rt=aaVerkeerReistijdenGebied($g); if($rt!==null)$r['reistijden']=$regios?array_values(array_filter($rt,fn($x)=>is_array($x)&&aaVerkeerInRegios(['regio'=>false]+$x,$regios))):$rt; }
  $r['landelijk']=true; $r['gebied']=$g;
  return $r;
}
/** Cron: planned works and speed cameras of all of NL (service /verkeer/nl) into kv "verkeer_nl_extra", with ETag (mostly 304). */
function aaVerkeerNlRun(): array {
  if(!aaVerkeerConfigured())return ['ok'=>false,'reden'=>'niet ingesteld'];
  $oud=aaVerkeerLees('verkeer_nl_extra'); $headers=[];
  $hdr=['Authorization: Bearer '.setting('VERKEER_TOKEN'),'Accept: application/json']; if(!empty($oud['etag']))$hdr[]='If-None-Match: '.$oud['etag'];
  $ch=curl_init(rtrim(setting('VERKEER_URL'),'/').'/verkeer/nl');
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_ENCODING=>'',CURLOPT_HTTPHEADER=>$hdr,
    CURLOPT_HEADERFUNCTION=>function($c,$l)use(&$headers){$p=explode(':',$l,2);if(count($p)===2)$headers[strtolower(trim($p[0]))]=trim($p[1]);return strlen($l);}]);
  $body=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  if($code===304)return ['ok'=>true,'nieuw'=>false];
  if($code!==200)return ['ok'=>false,'code'=>$code];
  $d=json_decode((string)$body,true); if(!is_array($d)||!is_array($d['gepland']??null)||!is_array($d['flitsers']??null))return ['ok'=>false,'reden'=>'geen lijst'];
  // A service that has no national cameras yet (Overpass busy) sends the region's: keep the previous national list then.
  if(count($d['flitsers'])<count($oud['data']['flitsers']??[])/2)$d['flitsers']=$oud['data']['flitsers'];
  aaLKvWrite('verkeer_nl_extra',aaJson(['etag'=>$headers['etag']??null,'at'=>aaNow(),'data'=>$d]));
  return ['ok'=>true,'nieuw'=>true,'gepland'=>count($d['gepland']),'flitsers'=>count($d['flitsers'])];
}
