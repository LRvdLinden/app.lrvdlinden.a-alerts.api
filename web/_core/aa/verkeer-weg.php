<?php
declare(strict_types=1);
/**
 * Motorway picture around an incident (A-Alerts 2.1.0): hectometre posts, matrix signs (MSI), text panels (DRIP) and
 * jams per carriageway. The verkeer service (Koyeb) reads the NDW open data and serves all of the Netherlands on
 * GET /weg; the cron "verkeer" fetches it once a minute (ETag) into kv "verkeer_weg". This file answers
 *   GET /v1/verkeer/weg?lat=&lon=&r=           around a point, r in metres (default 3000, at most 6000)
 *   GET /v1/verkeer/weg?bbox=minLon,minLat,maxLon,maxLat   (at most about 15 x 15 km)
 *   GET /v1/verkeer/drip/<id>.png              the image of a text panel (fetched from the service, cached on disk)
 * /v1/verkeer/weg always needs a valid X-AAlerts-Token (toegang.php); nothing is answered without one.
 */
require_once __DIR__.'/base.php';
if(!class_exists('AaHttpFout')){ final class AaHttpFout extends RuntimeException { public function __construct(public int $status, string $m){ parent::__construct($m); } } }

const AA_WEG_MAX_R=6000;
const AA_WEG_MAX_BBOX_KM=16.0;

/** From the cron (verkeer.php, after aaVerkeerRun): GET /weg of the service into kv, only when it changed. */
function aaVerkeerWegRun(): array {
  if(setting('VERKEER_URL')===''||setting('VERKEER_TOKEN')==='')return ['ok'=>false,'reden'=>'niet ingesteld'];
  $etag=aaKvGet('verkeer_weg_etag');
  $hdr=['Authorization: Bearer '.setting('VERKEER_TOKEN'),'Accept: application/json']; if($etag)$hdr[]='If-None-Match: '.$etag;
  $headers=[];
  $ch=curl_init(rtrim(setting('VERKEER_URL'),'/').'/weg');
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>20,CURLOPT_CONNECTTIMEOUT=>6,CURLOPT_ENCODING=>'',CURLOPT_HTTPHEADER=>$hdr,
    CURLOPT_HEADERFUNCTION=>function($c,$l)use(&$headers){$p=explode(':',$l,2);if(count($p)===2)$headers[strtolower(trim($p[0]))]=trim($p[1]);return strlen($l);}]);
  $body=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  $now=aaNow();
  if($code===304){ aaKvSet('verkeer_weg_at',(string)$now); return ['ok'=>true,'nieuw'=>false]; }
  if($code<200||$code>=300)throw new RuntimeException('weg HTTP '.$code);
  $d=json_decode((string)$body,true);
  if(!is_array($d)||!is_array($d['matrix']??null)||!is_array($d['palen']??null))throw new RuntimeException('weg: geen geldig antwoord');
  aaKvSet('verkeer_weg',(string)$body); aaKvSet('verkeer_weg_etag',(string)($headers['etag']??'')); aaKvSet('verkeer_weg_at',(string)$now);
  return ['ok'=>true,'nieuw'=>true,'matrix'=>count($d['matrix']),'tekstborden'=>count($d['tekstborden']??[]),'file'=>count($d['file']??[]),'palen'=>count($d['palen'])];
}

/** The whole picture, decoded once per version (a small cache file next to the other temp files of the engine). */
function aaVerkeerWegData(): ?array {
  $etag=(string)aaKvGet('verkeer_weg_etag');
  $f=sys_get_temp_dir().'/aalerts-weg-'.substr(hash('sha256',__DIR__),0,12).'.json';
  $c=is_file($f)?json_decode((string)@file_get_contents($f),true):null;
  if(is_array($c)&&($c['etag']??null)===$etag&&$etag!=='')return $c['data'];
  $raw=aaKvGet('verkeer_weg'); $d=$raw?json_decode($raw,true):null;
  if(!is_array($d))return null;
  @file_put_contents($f.'.tmp',json_encode(['etag'=>$etag,'data'=>$d],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)); @rename($f.'.tmp',$f);
  return $d;
}

/** The area from the query: [minLat, minLon, maxLat, maxLon, fn(lat, lon): bool]; AaHttpFout 400 when wrong. */
function aaVerkeerWegGebied(array $q): array {
  $num=fn($k)=>isset($q[$k])&&is_numeric($q[$k])?(float)$q[$k]:null;
  if(isset($q['bbox'])&&$q['bbox']!==''){
    $b=array_map('trim',explode(',',(string)$q['bbox']));
    if(count($b)!==4||count(array_filter($b,'is_numeric'))!==4)throw new AaHttpFout(400,'bbox moet minLon,minLat,maxLon,maxLat zijn');
    [$w,$z,$o,$n]=array_map('floatval',$b);
    if($w>$o)[$w,$o]=[$o,$w]; if($z>$n)[$z,$n]=[$n,$z];
    if($z<50||$n>54.5||$w<2.5||$o>8)throw new AaHttpFout(400,'bbox ligt niet in Nederland');
    $hKm=($n-$z)*111.2; $bKm=($o-$w)*111.2*cos(deg2rad(($z+$n)/2));
    if($hKm>AA_WEG_MAX_BBOX_KM||$bKm>AA_WEG_MAX_BBOX_KM)throw new AaHttpFout(400,'Gebied te groot (maximaal ongeveer 15 x 15 km)');
    return [$z,$w,$n,$o,fn($la,$lo)=>$la>=$z&&$la<=$n&&$lo>=$w&&$lo<=$o];
  }
  $lat=$num('lat'); $lon=$num('lon');
  if($lat===null||$lon===null)throw new AaHttpFout(400,'Geef lat en lon (met r in meters) of bbox');
  if($lat<50||$lat>54.5||$lon<2.5||$lon>8)throw new AaHttpFout(400,'Punt ligt niet in Nederland');
  $r=$num('r')??3000.0; $r=max(100.0,min((float)AA_WEG_MAX_R,$r));
  $dLat=$r/111200; $dLon=$r/(111200*cos(deg2rad($lat)));
  $cos=cos(deg2rad($lat));
  return [$lat-$dLat,$lon-$dLon,$lat+$dLat,$lon+$dLon,function($la,$lo)use($lat,$lon,$r,$cos){ $x=($lo-$lon)*111200*$cos; $y=($la-$lat)*111200; return $x*$x+$y*$y<=$r*$r; }];
}

/** GET /v1/verkeer/weg: the picture in the area, lists empty when nothing is going on there (or the data is old). */
function aaVerkeerWeg(array $q, string $base): array {
  if(setting('AALERTS_KEY')==='')throw new AaHttpFout(503,'Niet beschikbaar'); // without the token gate this route stays shut
  $gebied=aaVerkeerWegGebied($q);
  $d=aaVerkeerWegData();
  if(!$d)return ['bijgewerkt'=>null,'palen'=>[],'matrix'=>[],'tekstborden'=>[],'file'=>[]];
  // Older than 10 minutes (service or cron stuck): nothing rather than an old picture.
  $at=(int)(aaKvGet('verkeer_weg_at')??0);
  if(!$at||aaNow()-$at>10*60000)return ['bijgewerkt'=>$d['bijgewerkt']??null,'verouderd'=>true,'palen'=>[],'matrix'=>[],'tekstborden'=>[],'file'=>[]];
  return aaVerkeerWegFilter($d,$gebied,$base);
}
/** The part of the picture in the area (pure, no database: also used by test/verkeer-weg.php). */
function aaVerkeerWegFilter(array $d, array $gebied, string $base): array {
  $in=$gebied[4];
  $punt=fn($x)=>is_array($x)&&is_numeric($x['lat']??null)&&is_numeric($x['lon']??null)&&$in((float)$x['lat'],(float)$x['lon']);
  $matrix=array_values(array_filter($d['matrix']??[],$punt));
  $tekst=[];
  foreach($d['tekstborden']??[] as $t){
    if(!$punt($t))continue;
    if(!empty($t['afbeelding']))$t['afbeelding']=$base.'/v1/verkeer/drip/'.rawurlencode((string)$t['id']).'.png?v='.rawurlencode((string)$t['afbeelding']);
    else unset($t['afbeelding']);
    $tekst[]=$t;
  }
  // A jam counts when a point of its line lies in the area (bbox: in the box; point: within r).
  $file=array_values(array_filter($d['file']??[],function($f)use($in){ foreach($f['lijn']??[] as $p)if(is_array($p)&&count($p)>=2&&$in((float)$p[0],(float)$p[1]))return true; return false; }));
  // Posts only when something is going on in the area.
  $palen=($matrix||$file||$tekst)?array_values(array_filter($d['palen']??[],$punt)):[];
  return ['bijgewerkt'=>$d['bijgewerkt']??null,'palen'=>$palen,'matrix'=>$matrix,'tekstborden'=>$tekst,'file'=>$file];
}

/** GET /v1/verkeer/drip/<id>.png: the panel image, from the service, cached on disk for 2 minutes per id. */
function aaVerkeerDripPng(string $id): never {
  $dir=sys_get_temp_dir().'/aalerts-drip-'.substr(hash('sha256',__DIR__),0,12); if(!is_dir($dir))@mkdir($dir,0700,true);
  $f=$dir.'/'.preg_replace('/[^\w-]/','',$id).'.png';
  $png=null;
  if(is_file($f)&&time()-filemtime($f)<120)$png=(string)file_get_contents($f);
  if($png===null&&setting('VERKEER_URL')!==''&&setting('VERKEER_TOKEN')!==''){
    $ch=curl_init(rtrim(setting('VERKEER_URL'),'/').'/drip/'.rawurlencode($id).'.png');
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.setting('VERKEER_TOKEN')]]);
    $b=curl_exec($ch); $code=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if($code===200&&is_string($b)&&str_starts_with($b,"\x89PNG")){ $png=$b; @file_put_contents($f.'.tmp',$b); @rename($f.'.tmp',$f); }
    elseif(is_file($f))$png=(string)file_get_contents($f); // the service is busy: the last image is better than none
  }
  if($png===null){ http_response_code(404); header('Content-Type: application/json; charset=utf-8'); header('Access-Control-Allow-Origin: *'); header('Cache-Control: no-store'); echo '{"error":"Geen afbeelding"}'; exit; }
  http_response_code(200); header('Content-Type: image/png'); header('Access-Control-Allow-Origin: *'); header('X-AAlerts-Bron: eigen');
  header('Cache-Control: public, max-age='.(isset($_GET['v'])?'3600':'60')); header('Content-Length: '.strlen($png));
  echo $png; exit;
}
