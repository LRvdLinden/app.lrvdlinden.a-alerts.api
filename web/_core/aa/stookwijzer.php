<?php
declare(strict_types=1);
/**
 * Stookwijzer (A-Alerts 2.1.1, only additions): the wood-burning advice of the RIVM per 4-digit postcode (PC4), code
 * geel / oranje / rood in blocks of 6 hours, from the open WMS/WFS of Atlas Leefomgeving (data.rivm.nl/geo/alo, layer
 * stookwijzer_v2; no key needed).
 *  - aaStookCron (status cron, every minute): the advice of all of the Netherlands every 30 minutes (WFS without geometry,
 *    ~1 MB), the simplified PC4 areas once a day at night (WFS in pages), pushes and the news item at code rood.
 *  - GET /v1/stookwijzer?pc4=|plaats=|lat=&lon=  and  GET /v1/stookwijzer/kaart (GeoJSON).
 *  - Push setting "stookwijzer" in POST /v1/devices or /v1/installs (body or settings), kept in kv stook_dev:* / stook_inst:*.
 */
require_once __DIR__.'/base.php';

const AA_STOOK_WFS='https://data.rivm.nl/geo/alo/wfs';
const AA_STOOK_WMS='https://data.rivm.nl/geo/alo/wms';
const AA_STOOK_LAAG='stookwijzer_v2';
const AA_STOOK_LINK='https://www.atlasleefomgeving.nl/stookwijzer';
const AA_STOOK_CODES=['geel','oranje','rood'];
const AA_STOOK_TEKST=[
  'geel'=>'Je kunt stoken. Houd rekening met je buren en stook alleen droog hout.',
  'oranje'=>'Liever niet stoken. De rook blijft hangen of waait naar de buren, en de lucht is minder schoon.',
  'rood'=>'Stook niet. De rook verspreidt zich slecht of er staat veel wind: stoken geeft nu veel overlast en gevaar.',
];
const AA_STOOK_PDOK='https://api.pdok.nl/bzk/locatieserver/search/v3_1/free';

function aaStookGet(string $url, int $timeout=25): array {
  $ch=curl_init($url);
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>$timeout,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_ENCODING=>'',CURLOPT_HTTPHEADER=>['Accept: application/json','User-Agent: A-Alerts/2.0 (+https://a-alerts.nl)']]);
  $b=curl_exec($ch); $c=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  return [$c,is_string($b)?$b:''];
}
/** 0/1/2 of the RIVM → geel/oranje/rood; anything else null. */
function aaStookCode(mixed $v): ?string { return is_numeric($v)&&isset(AA_STOOK_CODES[(int)$v])?AA_STOOK_CODES[(int)$v]:null; }
function aaStookRang(?string $code): int { $i=array_search($code,AA_STOOK_CODES,true); return $i===false?-1:(int)$i; }
/** "16-12-2026 10:00" (time in the Netherlands, as on the Atlas) → ms. */
function aaStookRuntime(mixed $s): ?int {
  if(!is_string($s)||!preg_match('/^(\d{2})-(\d{2})-(\d{4}) (\d{2}):(\d{2})$/',$s,$m))return null;
  try{ return (new DateTimeImmutable("{$m[3]}-{$m[2]}-{$m[1]} {$m[4]}:{$m[5]}:00",new DateTimeZone('Europe/Amsterdam')))->getTimestamp()*1000; }catch(Throwable){ return null; }
}
/** WFS properties of one PC4 → compact row [runtime, a0, a6, a12, a18, d0, d6, d12, d18, wind_bft, lki]. */
function aaStookRij(array $p): array {
  $d=fn($k)=>($p[$k]??null)===true||($p[$k]??null)==='true'||($p[$k]??null)==='True';
  return [(string)($p['model_runtime']??''),$p['advies_0']??null,$p['advies_6']??null,$p['advies_12']??null,$p['advies_18']??null,
    $d('definitief_0'),$d('definitief_6'),$d('definitief_12'),$d('definitief_18'),is_numeric($p['wind_bft']??null)?(int)$p['wind_bft']:null,is_numeric($p['lki']??null)?(int)$p['lki']:null];
}
/** The answer part of one PC4 from its row. */
function aaStookAdvies(array $rij): ?array {
  $t0=aaStookRuntime($rij[0]); $c0=aaStookCode($rij[1]); if($t0===null||$c0===null)return null;
  $v=[]; foreach([0,1,2,3] as $i){ $c=aaStookCode($rij[1+$i]); if($c===null)continue;
    $v[]=['code'=>$c,'van'=>aaIso($t0+$i*6*3600000),'tot'=>aaIso($t0+($i+1)*6*3600000),'definitief'=>(bool)$rij[5+$i]]; }
  return ['advies'=>['code'=>$c0,'tekst'=>AA_STOOK_TEKST[$c0],'geldig_van'=>aaIso($t0),'geldig_tot'=>aaIso($t0+6*3600000)],'verwachting'=>$v,
    'wind_bft'=>$rij[9],'lki'=>$rij[10],'bijgewerkt'=>aaIso($t0)];
}

// ------------------------------------------------------------------ data (cron)

/** Every 30 minutes: the advice of every PC4 (kv stook_data: {pc4: row}). */
function aaStookDataVerversen(bool $forceer=false): bool {
  $r=aaKvRow('stook_data'); if(!$forceer&&$r&&aaNow()-(int)$r['at']<29*60000)return false;
  $q=http_build_query(['service'=>'WFS','version'=>'2.0.0','request'=>'GetFeature','typeNames'=>'alo:'.AA_STOOK_LAAG,'outputFormat'=>'application/json',
    'propertyName'=>'pc4,model_runtime,lki,wind_bft,advies_0,advies_6,advies_12,advies_18,definitief_0,definitief_6,definitief_12,definitief_18']);
  [$c,$b]=aaStookGet(AA_STOOK_WFS.'?'.$q,40);
  $d=$c===200?json_decode($b,true):null; $uit=[];
  foreach(is_array($d['features']??null)?$d['features']:[] as $f){ $p=$f['properties']??null; if(!is_array($p)||!preg_match('/^\d{4}$/',(string)($p['pc4']??'')))continue; $uit[(string)$p['pc4']]=aaStookRij($p); }
  if(count($uit)<1000){ aaStookStatus(['ok'=>false,'fout'=>"HTTP $c, ".count($uit).' postcodes']); return false; }
  aaKvSet('stook_data',aaJson($uit));
  aaStookStatus(['ok'=>true,'n'=>count($uit),'runtime'=>reset($uit)[0]]);
  return true;
}
function aaStookStatus(array $s): void { try{ aaKvSet('lagen_status:stookwijzer',aaJson($s+['at'=>aaIso(aaNow())])); }catch(Throwable){} }
/** The advice of all PC4s (kv stook_data), read once per version of the row. */
function aaStookData(): array { return aaStookKvCache('stook_data',fn($v)=>json_decode($v,true)?:[]); }
function aaStookKvCache(string $key, callable $lees): array {
  static $c=[]; $q=aaDb()->prepare('SELECT at FROM kv WHERE `key` = ?'); $q->execute([$key]); $at=$q->fetchColumn();
  if($at===false)return []; if(isset($c[$key])&&$c[$key][0]===(string)$at)return $c[$key][1];
  $v=aaKvGet($key); $d=$v!==null?$lees($v):[]; $c[$key]=[(string)$at,is_array($d)?$d:[]]; return $c[$key][1];
}

/** Douglas-Peucker on a ring of [lon, lat] (tolerance in degrees). */
function aaStookDp(array $pts, float $tol): array {
  $n=count($pts); if($n<3)return $pts;
  $max=0.0; $idx=0; [$x1,$y1]=$pts[0]; [$x2,$y2]=$pts[$n-1]; $dx=$x2-$x1; $dy=$y2-$y1; $len=sqrt($dx*$dx+$dy*$dy);
  for($i=1;$i<$n-1;$i++){ [$x,$y]=$pts[$i]; $d=$len>0?abs($dy*$x-$dx*$y+$x2*$y1-$y2*$x1)/$len:sqrt(($x-$x1)**2+($y-$y1)**2); if($d>$max){$max=$d;$idx=$i;} }
  if($max<=$tol)return [$pts[0],$pts[$n-1]];
  $a=aaStookDp(array_slice($pts,0,$idx+1),$tol); $b=aaStookDp(array_slice($pts,$idx),$tol);
  return array_merge(array_slice($a,0,-1),$b);
}
function aaStookRing(array $ring, float $tol=0.0005): ?array {
  $pts=[]; foreach($ring as $p)if(is_array($p)&&count($p)>=2)$pts[]=[round((float)$p[0],4),round((float)$p[1],4)];
  if(count($pts)<4)return null;
  $s=aaStookDp($pts,$tol); if(count($s)<4){ $s=$pts; if(count($s)>8)$s=[$pts[0],$pts[intdiv(count($pts),3)],$pts[intdiv(2*count($pts),3)],$pts[0]]; }
  if($s[0]!==end($s))$s[]=$s[0];
  return count($s)>=4?$s:null;
}
/** Geometry → simplified polygons (list of polygons, each a list of rings), bbox and centre. */
function aaStookVorm(array $geom): ?array {
  $polys=($geom['type']??'')==='Polygon'?[$geom['coordinates']??[]]:(($geom['type']??'')==='MultiPolygon'?($geom['coordinates']??[]):[]);
  $uit=[]; $minx=INF; $miny=INF; $maxx=-INF; $maxy=-INF; $sx=0.0; $sy=0.0; $n=0;
  foreach($polys as $poly){ $rings=[]; foreach(is_array($poly)?$poly:[] as $i=>$ring){ $r=aaStookRing(is_array($ring)?$ring:[]); if($r===null){ if($i===0)continue 2; continue; } $rings[]=$r;
      if($i===0)foreach($r as [$x,$y]){ $minx=min($minx,$x); $maxx=max($maxx,$x); $miny=min($miny,$y); $maxy=max($maxy,$y); $sx+=$x; $sy+=$y; $n++; } }
    if($rings)$uit[]=$rings; }
  return $uit&&$n?['p'=>$uit,'b'=>[$minx,$miny,$maxx,$maxy],'c'=>[round($sy/$n,4),round($sx/$n,4)]]:null;
}
/** Once a day (02:00-05:00 UTC, or when missing): the simplified PC4 areas in kv stook_geo (gzip). */
function aaStookGeoVerversen(bool $forceer=false): bool {
  $r=aaKvRow('stook_geo'); $uur=(int)gmdate('G');
  if(!$forceer&&$r&&(aaNow()-(int)$r['at']<20*3600000||$uur<2||$uur>=5))return false;
  if(!$forceer&&aaNow()-(int)(aaKvGet('stook_geo_poging')??0)<3600000)return false;
  aaKvSet('stook_geo_poging',(string)aaNow());
  $alle=[]; $start=microtime(true);
  for($i=0;$i<8;$i++){
    if(microtime(true)-$start>90)break;
    $q=http_build_query(['service'=>'WFS','version'=>'2.0.0','request'=>'GetFeature','typeNames'=>'alo:'.AA_STOOK_LAAG,'outputFormat'=>'application/json','srsName'=>'EPSG:4326',
      'propertyName'=>'pc4,shape','count'=>'700','startIndex'=>(string)($i*700),'sortBy'=>'pc4']);
    [$c,$b]=aaStookGet(AA_STOOK_WFS.'?'.$q,40); if($c!==200)break;
    $d=json_decode($b,true); unset($b); $fs=is_array($d['features']??null)?$d['features']:[]; unset($d);
    foreach($fs as $f){ $pc=(string)($f['properties']['pc4']??''); if(!preg_match('/^\d{4}$/',$pc)||!is_array($f['geometry']??null))continue; $v=aaStookVorm($f['geometry']); if($v)$alle[$pc]=$v; }
    if(count($fs)<700)break;
  }
  if(count($alle)<3000){ aaStookStatus(['ok'=>false,'fout'=>'vlakken: '.count($alle)]+(aaParse(aaKvGet('lagen_status:stookwijzer'),[])?:[])); return false; }
  aaKvSet('stook_geo',base64_encode((string)gzcompress(aaJson($alle),6)));
  return true;
}
function aaStookGeo(): array { return aaStookKvCache('stook_geo',function($v){ $z=@gzuncompress((string)base64_decode($v)); return is_string($z)?(json_decode($z,true)?:[]):[]; }); }

// ------------------------------------------------------------------ places

/** PC4 → {plaats, gemeente, lat, lon} via PDOK (kept 30 days). */
function aaStookPc4Info(string $pc4): array {
  $k='stook_pc4:'.$pc4; $r=aaKvRow($k); if($r&&aaNow()-(int)$r['at']<30*86400000){ $v=json_decode((string)$r['value'],true); if(is_array($v))return $v; }
  $v=['plaats'=>null,'gemeente'=>null,'lat'=>null,'lon'=>null];
  [$c,$b]=aaStookGet(AA_STOOK_PDOK.'?'.http_build_query(['q'=>$pc4,'fq'=>'type:postcode','rows'=>1,'fl'=>'postcode,woonplaatsnaam,gemeentenaam,centroide_ll']),8);
  $d=$c===200?json_decode($b,true):null; $doc=$d['response']['docs'][0]??null;
  if(is_array($doc)&&str_starts_with((string)($doc['postcode']??''),$pc4)){
    $v['plaats']=aaOr($doc['woonplaatsnaam']??null); $v['gemeente']=aaOr($doc['gemeentenaam']??null);
    if(preg_match('/POINT\(([\d.]+) ([\d.]+)\)/',(string)($doc['centroide_ll']??''),$m)){ $v['lat']=(float)$m[2]; $v['lon']=(float)$m[1]; }
  }
  if($c===200)try{ aaKvSet($k,aaJson($v)); }catch(Throwable){}
  return $v;
}
/** Place name → [lat, lon] via PDOK (woonplaats), kept 30 days. */
function aaStookPlaatsPunt(string $plaats): ?array {
  $plaats=trim(mb_substr($plaats,0,60)); if($plaats==='')return null; $k='stook_plaats:'.mb_strtolower($plaats);
  $r=aaKvRow($k); if($r&&aaNow()-(int)$r['at']<30*86400000){ $v=json_decode((string)$r['value'],true); return is_array($v)&&isset($v[0])?$v:null; }
  [$c,$b]=aaStookGet(AA_STOOK_PDOK.'?'.http_build_query(['q'=>$plaats,'fq'=>'type:woonplaats','rows'=>1,'fl'=>'woonplaatsnaam,centroide_ll']),8);
  $d=$c===200?json_decode($b,true):null; $doc=$d['response']['docs'][0]??null; $v=null;
  if(is_array($doc)&&preg_match('/POINT\(([\d.]+) ([\d.]+)\)/',(string)($doc['centroide_ll']??''),$m))$v=[(float)$m[2],(float)$m[1]];
  if($c===200)try{ aaKvSet($k,aaJson($v??[])); }catch(Throwable){}
  return $v;
}
function aaStookInRing(array $ring, float $lat, float $lon): bool {
  $in=false; $n=count($ring);
  for($i=0,$j=$n-1;$i<$n;$j=$i++){ [$xi,$yi]=$ring[$i]; [$xj,$yj]=$ring[$j];
    if((($yi>$lat)!==($yj>$lat))&&($lon<($xj-$xi)*($lat-$yi)/(($yj-$yi)?:1e-12)+$xi))$in=!$in; }
  return $in;
}
/** The PC4 of a point: first the stored areas, otherwise the WMS of the RIVM (kept 30 days per ~100 m). */
function aaStookPc4Bij(float $lat, float $lon): ?string {
  foreach(aaStookGeo() as $pc=>$v){ [$x1,$y1,$x2,$y2]=$v['b']; if($lon<$x1||$lon>$x2||$lat<$y1||$lat>$y2)continue;
    foreach($v['p'] as $poly){ if(!aaStookInRing($poly[0],$lat,$lon))continue; $gat=false; foreach(array_slice($poly,1) as $h)if(aaStookInRing($h,$lat,$lon))$gat=true; if(!$gat)return (string)$pc; } }
  $k=sprintf('stook_punt:%.3f,%.3f',$lat,$lon); $r=aaKvRow($k); if($r&&aaNow()-(int)$r['at']<30*86400000){ $v=(string)$r['value']; return preg_match('/^\d{4}$/',$v)?$v:null; }
  $q=http_build_query(['service'=>'WMS','VERSION'=>'1.3.0','REQUEST'=>'GetFeatureInfo','QUERY_LAYERS'=>AA_STOOK_LAAG,'LAYERS'=>AA_STOOK_LAAG,'STYLES'=>'','info_format'=>'application/json',
    'feature_count'=>'1','I'=>'5','J'=>'5','WIDTH'=>'10','HEIGHT'=>'10','CRS'=>'EPSG:4326','BBOX'=>sprintf('%.5f,%.5f,%.5f,%.5f',$lat-0.00005,$lon-0.00005,$lat+0.00005,$lon+0.00005)]);
  [$c,$b]=aaStookGet(AA_STOOK_WMS.'?'.$q,10); $d=$c===200?json_decode($b,true):null; $pc=(string)($d['features'][0]['properties']['pc4']??'');
  if($c===200)try{ aaKvSet($k,preg_match('/^\d{4}$/',$pc)?$pc:''); }catch(Throwable){}
  return preg_match('/^\d{4}$/',$pc)?$pc:null;
}

// ------------------------------------------------------------------ answers

/** GET /v1/stookwijzer: [status, body]. */
function aaStookAntwoord(array $q): array {
  $pc=preg_replace('/\D/','',(string)($q['pc4']??''));
  if($pc===''&&trim((string)($q['plaats']??''))!==''){ $p=aaStookPlaatsPunt((string)$q['plaats']); if(!$p)return [404,['error'=>'Plaats niet gevonden']]; $pc=aaStookPc4Bij($p[0],$p[1])??''; }
  elseif($pc===''&&is_numeric($q['lat']??null)&&is_numeric($q['lon']??null)){
    $la=(float)$q['lat']; $lo=(float)$q['lon']; if($la<50.6||$la>53.7||$lo<3.2||$lo>7.3)return [404,['error'=>'Buiten Nederland']]; $pc=aaStookPc4Bij($la,$lo)??''; }
  $gevraagd=isset($q['pc4'])||isset($q['plaats'])||(isset($q['lat'])&&isset($q['lon']));
  if(!$gevraagd)return [400,['error'=>'Geef pc4, plaats of lat en lon']];
  if(!preg_match('/^\d{4}$/',$pc))return [404,['error'=>'Geen postcode gevonden']];
  $data=aaStookData(); $r=aaKvRow('stook_data'); $vers=$r&&aaNow()-(int)$r['at']<3*3600000;
  if(!isset($data[$pc]))return $data?[404,['error'=>'Onbekende postcode']]:[200,['beschikbaar'=>false,'pc4'=>$pc,'bron'=>'RIVM Stookwijzer','link'=>AA_STOOK_LINK]];
  $a=aaStookAdvies($data[$pc]); $info=aaStookPc4Info($pc);
  if(!$a||!$vers)return [200,['beschikbaar'=>false,'pc4'=>$pc,'plaats'=>$info['plaats'],'gemeente'=>$info['gemeente'],'bron'=>'RIVM Stookwijzer','link'=>AA_STOOK_LINK]];
  return [200,['beschikbaar'=>true,'pc4'=>$pc,'plaats'=>$info['plaats'],'gemeente'=>$info['gemeente']]+$a+['bron'=>'RIVM Stookwijzer','link'=>AA_STOOK_LINK]];
}
/** GET /v1/stookwijzer/kaart: GeoJSON of the PC4 areas with their code (default only oranje and rood). */
function aaStookKaart(array $q): array {
  $geel=($q['geel']??'')==='1'; $bb=array_map('floatval',array_filter(explode(',',(string)($q['bbox']??'')),'is_numeric')); $bb=count($bb)===4?$bb:null;
  // Without bbox only the area around Apeldoorn (17-12-2026: with code rood everywhere the whole country was 3,800 areas and made the app map hang); alles=1 for everything.
  if(!$bb&&($q['alles']??'')!=='1')$bb=[5.70,52.05,6.20,52.35];
  $data=aaStookData(); $geo=aaStookGeo(); $fs=[]; $runtime=null;
  foreach($data as $pc=>$rij){ $c=aaStookCode($rij[1]); $runtime??=aaStookRuntime($rij[0]); if($c===null||(!$geel&&$c==='geel'))continue; $v=$geo[$pc]??null; if(!$v)continue;
    if($bb&&($v['b'][2]<$bb[0]||$v['b'][0]>$bb[2]||$v['b'][3]<$bb[1]||$v['b'][1]>$bb[3]))continue;
    $fs[]=['type'=>'Feature','properties'=>['pc4'=>(string)$pc,'code'=>$c],'geometry'=>count($v['p'])===1?['type'=>'Polygon','coordinates'=>$v['p'][0]]:['type'=>'MultiPolygon','coordinates'=>$v['p']]]; }
  return ['type'=>'FeatureCollection','bijgewerkt'=>$runtime?aaIso($runtime):null,'bron'=>'RIVM Stookwijzer','vlakken'=>$geo!==[],'features'=>$fs];
}

// ------------------------------------------------------------------ push settings and pushes

/** The setting from a POST /v1/devices or /v1/installs body (top level or in settings); null = not sent. */
function aaStookPrefsUit(array $body): ?array {
  $s=array_key_exists('stookwijzer',$body)?$body['stookwijzer']:((is_array($body['settings']??null)&&array_key_exists('stookwijzer',$body['settings']))?$body['settings']['stookwijzer']:false);
  if($s===false)return null; if(!is_array($s)||empty($s['aan']))return ['aan'=>false];
  $pc=preg_replace('/\D/','',(string)($s['pc4']??'')); $num=fn($v)=>is_numeric($v)?(float)$v:null;
  return ['aan'=>true,'pc4'=>preg_match('/^\d{4}$/',$pc)?$pc:null,'plaats'=>aaOr(mb_substr(trim((string)($s['plaats']??'')),0,60)),'lat'=>$num($s['lat']??null),'lon'=>$num($s['lon']??null),
    'naam'=>aaOr(mb_substr(trim((string)($s['naam']??'')),0,40)),'vanaf'=>($s['vanaf']??'')==='rood'?'rood':'oranje','opgeheven'=>!empty($s['opgeheven'])];
}
/** Stores the setting (called from the device and install routes; never throws). */
function aaStookPrefsBewaar(array $body, ?string $token=null, ?string $install=null): void {
  try{
    $p=aaStookPrefsUit($body); if($p===null)return;
    $k=$token!==null&&$token!==''?'stook_dev:'.substr(hash('sha256',$token),0,40):($install!==null&&preg_match('/^[0-9a-f-]{32,40}$/',$install)?'stook_inst:'.$install:null); if($k===null)return;
    if(!$p['aan']){ aaDb()->prepare('DELETE FROM kv WHERE `key` = ?')->execute([$k]); return; }
    $oud=aaParse(aaKvGet($k),null); $p['token']=$token; $p['install']=$install;
    // Keep what the pushes remember (last code, last block) when the area stays the same.
    if(is_array($oud)&&($oud['pc4']??null)===$p['pc4']&&($oud['plaats']??null)===$p['plaats'])$p+=['gebied'=>$oud['gebied']??null,'laatste'=>$oud['laatste']??null,'blok'=>$oud['blok']??null];
    aaKvSet($k,aaJson($p));
  }catch(Throwable $e){ error_log('[aa stookwijzer prefs] '.$e->getMessage()); }
}
/** The PC4 of a setting (pc4, else place, else position). */
function aaStookGebied(array $p): ?string {
  if(!empty($p['pc4']))return (string)$p['pc4'];
  if(!empty($p['gebied']))return (string)$p['gebied'];
  if(!empty($p['plaats'])){ $pt=aaStookPlaatsPunt((string)$p['plaats']); if($pt)return aaStookPc4Bij($pt[0],$pt[1]); }
  if(isset($p['lat'],$p['lon']))return aaStookPc4Bij((float)$p['lat'],(float)$p['lon']);
  return null;
}
/** What to do for one setting given the current code: null (nothing) or the code to push. Updates $p (laatste, blok). */
function aaStookBesluit(array &$p, string $code, string $blok): ?string {
  $oud=$p['laatste']??null; $p['laatste']=$code; $v=aaStookRang($p['vanaf']??'oranje'); $r=aaStookRang($code);
  if($oud===null||$oud===$code)return null;                             // first time or no change: no push
  if(($p['blok']??null)===$blok)return null;                            // at most one push per block of 6 hours
  $omhoog=$r>=$v&&aaStookRang($oud)<$r;
  $terug=!empty($p['opgeheven'])&&$code==='geel'&&aaStookRang($oud)>=$v;
  if(!$omhoog&&!$terug)return null;
  $p['blok']=$blok; return $code;
}
function aaStookPayload(array $p, array $a, string $code, ?string $plaats, ?string $lang): array {
  $nl=str_starts_with((string)($lang?:'nl'),'nl'); $naam=$p['naam']??$plaats??('postcode '.($p['gebied']??''));
  $tz=new DateTimeZone('Europe/Amsterdam'); $van=(new DateTimeImmutable($a['advies']['geldig_van']))->setTimezone($tz); $tot=(new DateTimeImmutable($a['advies']['geldig_tot']))->setTimezone($tz);
  $tijd=$van->format('Y-m-d')===$tot->format('Y-m-d')?$van->format('H:i').' - '.$tot->format('H:i'):$van->format('H:i').' - '.$tot->format('j-n H:i');
  $codeEn=['geel'=>'yellow','oranje'=>'orange','rood'=>'red'][$code];
  $titel=$nl?"Stookwijzer $naam: code $code":"Wood burning advice $naam: code $codeEn";
  $tekst=$nl?AA_STOOK_TEKST[$code]." ($tijd)":['geel'=>'You can burn wood. Be considerate of your neighbours.','oranje'=>'Better not to burn wood: smoke lingers or blows to the neighbours.','rood'=>'Do not burn wood: smoke disperses badly or it is very windy.'][$code]." ($tijd)";
  return ['aps'=>['alert'=>['title'=>$titel,'body'=>$tekst],'sound'=>'default','thread-id'=>'stookwijzer','interruption-level'=>'active'],'soort'=>'stookwijzer'];
}
/** After new data: a push per setting whose area crossed its threshold. Returns the number of pushes sent. */
function aaStookPushes(): int {
  $data=aaStookData(); if(!$data)return 0; $n=0;
  $q=aaDb()->prepare("SELECT `key`, value FROM kv WHERE `key` LIKE 'stook\\_dev:%' OR `key` LIKE 'stook\\_inst:%'"); $q->execute();
  foreach($q->fetchAll() as $row){
    $p=json_decode((string)$row['value'],true); if(!is_array($p)||empty($p['aan']))continue;
    $pc=aaStookGebied($p); if($pc===null||!isset($data[$pc]))continue; $p['gebied']=$pc;
    $a=aaStookAdvies($data[$pc]); if(!$a)continue;
    $push=aaStookBesluit($p,$a['advies']['code'],$a['advies']['geldig_van']);
    try{ aaKvSet((string)$row['key'],aaJson($p)); }catch(Throwable){}
    if($push===null||!in_array(setting('PUSH_ACTIEF'),['1','eigen'],true))continue;
    try{
      require_once __DIR__.'/push.php';
      $tokens=[]; if(!empty($p['token']))$tokens[]=(string)$p['token'];
      if(!empty($p['install'])){ $t=aaDb()->prepare('SELECT token FROM device_install WHERE install_id = ?'); $t->execute([(string)$p['install']]); foreach($t->fetchAll(PDO::FETCH_COLUMN) as $tk)$tokens[]=(string)$tk; }
      $plaats=aaStookPc4Info($pc)['plaats']??null;
      foreach(array_unique($tokens) as $tk){ $d=aaGetDevice($tk); if(!$d||empty($d['enabled'])||aaIsQuiet($d))continue;
        $r=aaSendPush($d,aaStookPayload($p,$a,$push,$plaats,$d['language']??'nl'),['collapseId'=>'stookwijzer-'.$pc]); if(!empty($r['ok']))$n++; }
    }catch(Throwable $e){ error_log('[aa stookwijzer push] '.$e->getMessage()); }
  }
  return $n;
}

// ------------------------------------------------------------------ news at code rood in the working area

/** The PC4s of the working area (centre of the area inside it). */
function aaStookWerkgebied(): array {
  $o=[]; foreach(aaStookGeo() as $pc=>$v)if(aaInWerkgebied((float)$v['c'][0],(float)$v['c'][1],0.0))$o[]=(string)$pc; return $o;
}
/** One news item a day when a PC4 of the working area has code rood. Returns the id or null. */
function aaStookNieuws(): ?string {
  // Since 17-12-2026 a Stookwijzer item has its own soort (not KNMI weather); older items move along (idempotent, cheap).
  try{ aaDb()->exec("UPDATE nieuws SET soort = 'stookwijzer' WHERE bron = 'stookwijzer' AND soort <> 'stookwijzer'"); }catch(Throwable){}
  $data=aaStookData(); $rood=[];
  foreach(aaStookWerkgebied() as $pc)if(isset($data[$pc])&&aaStookCode($data[$pc][1])==='rood')$rood[]=$pc;
  if(!$rood)return null;
  $dag=(new DateTimeImmutable('now',new DateTimeZone('Europe/Amsterdam')))->format('Y-m-d');
  require_once __DIR__.'/bronnen-parse.php'; $id=aaNieuwsId('w','stookwijzer:'.$dag);
  $q=aaDb()->prepare('SELECT id FROM nieuws WHERE id = ?'); $q->execute([$id]); if($q->fetchColumn())return null;
  $a=aaStookAdvies($data[$rood[0]]); if(!$a)return null;
  $plaatsen=[]; foreach($rood as $pc){ $pl=aaStookPc4Info($pc)['plaats']??null; if($pl)$plaatsen[$pl]=true; }
  $plaatsen=array_keys($plaatsen); $waar=$plaatsen?implode(', ',array_slice($plaatsen,0,4)):'het werkgebied';
  $tz=new DateTimeZone('Europe/Amsterdam'); $van=(new DateTimeImmutable($a['advies']['geldig_van']))->setTimezone($tz)->format('H:i'); $tot=(new DateTimeImmutable($a['advies']['geldig_tot']))->setTimezone($tz)->format('H:i');
  $titel="Stookwijzer: code rood in $waar"; $intro="Het RIVM geeft code rood voor ".(count($rood)===1?'postcode '.$rood[0]:count($rood).' postcodes')." in $waar ($van - $tot). ".AA_STOOK_TEKST['rood'];
  $foto=aaStookAfbeelding(); $nu=aaNow();
  aaDb()->prepare("INSERT INTO nieuws (id, soort, bron, ref, titel, intro, plaats, lat, lon, url, categorie, status, niveau, at, updated_at, data, hidden, notified, created_at, foto)
    VALUES (?,?,?,?,?,?,?,NULL,NULL,?,?,NULL,?,?,?,?,0,'1',?,?)")
    ->execute([$id,'stookwijzer','stookwijzer',null,$titel,$intro,$plaatsen[0]??'Apeldoorn',AA_STOOK_LINK,'stookwijzer','red',$nu,$nu,
      aaJson(['alineas'=>[['titel'=>null,'tekst'=>$intro],['titel'=>'Verwachting','tekst'=>implode("\n",array_map(fn($b)=>'Code '.$b['code'].': '.(new DateTimeImmutable($b['van']))->setTimezone($tz)->format('j-n H:i').' - '.(new DateTimeImmutable($b['tot']))->setTimezone($tz)->format('H:i'),$a['verwachting']))],
        ['titel'=>null,'tekst'=>'Bron: RIVM Stookwijzer, '.AA_STOOK_LINK]],'plaatsen'=>$plaatsen,'postcodes'=>$rood]),$nu,$foto]);
  return $id;
}
/** The own image of a Stookwijzer news item (1200x630, PNG with GD) in nieuws_fotos; null without GD (then the weather image). */
function aaStookAfbeelding(): ?string {
  if(!function_exists('imagecreatetruecolor')||!function_exists('imagettftext'))return null;
  $id=md5('stookwijzer-rood-v1'); $q=aaDb()->prepare('SELECT id FROM nieuws_fotos WHERE id = ?'); $q->execute([$id]); if($q->fetchColumn())return $id;
  $w=1200; $h=630; $im=imagecreatetruecolor($w,$h);
  $bg=imagecolorallocate($im,176,24,32); $donker=imagecolorallocate($im,120,14,22); $wit=imagecolorallocate($im,255,255,255); $rook=imagecolorallocatealpha($im,255,255,255,70);
  imagefilledrectangle($im,0,0,$w,$h,$bg); imagefilledrectangle($im,0,$h-110,$w,$h,$donker);
  // chimney with smoke
  imagefilledrectangle($im,170,300,260,470,$wit); imagefilledrectangle($im,150,280,280,310,$wit);
  foreach([[215,240,70],[250,180,90],[300,120,110],[360,70,120]] as [$x,$y,$r])imagefilledellipse($im,$x,$y,$r,(int)($r*0.8),$rook);
  $font=__DIR__.'/beeld/Poppins-Bold.ttf'; $reg=__DIR__.'/beeld/Poppins-Medium.ttf';
  if(is_file($font)){ imagettftext($im,64,0,420,300,$wit,$font,'Stookwijzer'); imagettftext($im,54,0,420,390,$wit,$font,'Code rood'); }
  if(is_file($reg))imagettftext($im,28,0,60,$h-45,$wit,$reg,'Niet stoken · bron: RIVM Stookwijzer');
  ob_start(); imagepng($im,null,6); $png=(string)ob_get_clean(); imagedestroy($im);
  aaDb()->prepare('INSERT INTO nieuws_fotos (id, mime, data, at) VALUES (?,?,?,?)')->execute([$id,'image/png',$png,aaNow()]);
  return $id;
}

// ------------------------------------------------------------------ cron

/** Called from the status cron (lagen.php): data every 30 minutes, then pushes and the news item; areas once a day. */
function aaStookCron(): void {
  try{ if(aaStookDataVerversen()){ try{ aaStookPushes(); }catch(Throwable $e){ error_log('[aa stookwijzer pushes] '.$e->getMessage()); }
      try{ aaStookNieuws(); }catch(Throwable $e){ error_log('[aa stookwijzer nieuws] '.$e->getMessage()); } } }
  catch(Throwable $e){ error_log('[aa stookwijzer data] '.$e->getMessage()); }
  try{ aaStookGeoVerversen(); }catch(Throwable $e){ error_log('[aa stookwijzer geo] '.$e->getMessage()); }
}
