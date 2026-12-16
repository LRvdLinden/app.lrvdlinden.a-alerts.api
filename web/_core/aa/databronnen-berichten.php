<?php
declare(strict_types=1);
/**
 * Current messages (A-Alerts 2.1.1): police news (politie API v4), wanted, witness calls and missing persons (politie RSS: the
 * API answers HTTP 500 for vermist/gezocht), and the incident pages of the safety regions (VNOG JSON, Gooi en Vechtstreek
 * feed; news feeds of IJsselland and Brabant-Zuidoost). One table bericht, the format of contract §4.
 * - Dedup: police API and RSS share the id (hash of the article address), so the same article is stored once.
 * - Withdrawn: an RSS item "Deze zaak is niet meer actueel." or an article that is gone (404/410) → status ingetrokken;
 *   lists only show actief/opgelost, never ingetrokken.
 * - Pushes: the settings push_politienieuws, push_opsporing, push_vermissing, push_getuigen, push_vnog, push_vr_incidenten,
 *   push_incident_updates, push_persalarm, push_stat_* (standard off), never during the first import of a source, once per message.
 */
require_once __DIR__.'/databronnen.php';

const AA_DB_RSS='https://rss.politie.nl/rss/';
const AA_DB_RSS_LANDELIJK=['algemeen/nb/alle-nieuwsberichten','algemeen/ob/alle-gezochtberichten','algemeen/vp/alle-vermiste-personen'];
const AA_DB_PROVINCIES=['drenthe','flevoland','fryslan','gelderland','groningen','limburg','noord-brabant','noord-holland','overijssel','utrecht','zeeland','zuid-holland'];
const AA_DB_NIET_ACTUEEL='Deze zaak is niet meer actueel.';
const AA_DB_PUSH_SLEUTELS=['push_stat_politie','push_stat_brandweer','push_stat_ambulance','push_politienieuws','push_opsporing','push_vermissing','push_getuigen','push_persalarm','push_vnog','push_vr_incidenten','push_incident_updates'];

// ------------------------------------------------------------------ helpers

function aaDbBerichtId(string $prefix, string $ref): string { return $prefix.':'.substr(sha1(strtolower(rtrim(trim($ref),'/'))),0,24); }
/** The largest variant of a politie.nl image (the API gives /binaries/w98h130/content/…; /binaries/content/… is the original). */
function aaDbGrootsteFoto(?string $u): ?string {
  $u=trim((string)$u); if(!preg_match('~^https://[^\s"<>]+$~i',$u))return null;
  return (string)preg_replace('~/binaries/(?:[a-z0-9]+|thumbnail)/content/~i','/binaries/content/',$u);
}
function aaDbHtml(string $h): string {
  $h=(string)preg_replace('~<(script|style|iframe)[^>]*>.*?</\1>~is','',$h);
  $h=strip_tags($h,'<p><br><h2><h3><h4><ul><ol><li><b><strong><i><em><a>');
  return trim((string)preg_replace('/\s+on[a-z]+\s*=\s*("[^"]*"|\'[^\']*\')/i','',$h));
}
function aaDbTekst(string $h, int $max=400): string { $t=trim((string)preg_replace('/\s+/u',' ',html_entity_decode(strip_tags(str_replace(['</p>','<br>','<br/>','<br />'],' ',$h)),ENT_QUOTES|ENT_HTML5,'UTF-8'))); return mb_strlen($t)>$max?mb_substr($t,0,$max-1).'…':$t; }
/** Kind of a police article from its address. */
function aaDbPolitieSoort(string $url): string {
  return match(true){ str_contains($url,'/gezocht/getuigenoproep/')=>'getuigenoproep', str_contains($url,'/gezocht/')=>'opsporing', str_contains($url,'/vermist/')=>'vermissing', default=>'nieuws' };
}
/** Place, municipality and region from a point or a place name. */
function aaDbPlek(?float $lat, ?float $lon, ?string $plaats): array {
  $g=aaDbGemeenteBij($lat,$lon);
  if(!$g&&$plaats){ $code=aaDbGemeenteCode($plaats); if(!$code){ foreach(aaData('woonplaatsen') as $w)if(aaDbSleutel($w[0])===aaDbSleutel($plaats)){ $code=aaDbGemeenteCode($w[1]); break; } } if($code)$g=aaDbGemeente($code)+['plaats'=>$plaats]; }
  return ['plaats'=>$plaats?:($g['plaats']??null),'gemeente_code'=>$g['code']??null,'regio'=>$g['veiligheidsregio']??null];
}
/**
 * Stores a message (insert or update). Returns 'nieuw', 'gewijzigd', 'update' (new official update on an incident) or null (unchanged).
 * A withdrawn item never overwrites the stored title/text with "niet meer actueel".
 */
function aaDbBewaarBericht(array $b, int $now): ?string {
  $oud=aaDbRows('SELECT * FROM bericht WHERE id = ?',[$b['id']])[0]??null;
  $hash=sha1(aaJson([$b['titel'],$b['intro']??null,$b['tekst_html']??null,$b['status'],$b['updates']??[],$b['afbeelding']??null,$b['bijgewerkt']??null]));
  if($oud&&$oud['hash']===$hash){ aaDb()->prepare('UPDATE bericht SET laatst_gezien = ? WHERE id = ?')->execute([$now,$b['id']]); return null; }
  $rij=['id'=>$b['id'],'bron'=>$b['bron'],'soort'=>$b['soort'],'titel'=>mb_substr($b['titel'],0,1000),'intro'=>$b['intro']??null,'tekst_html'=>$b['tekst_html']??null,'plaats'=>$b['plaats']??null,
    'gemeente_code'=>$b['gemeente_code']??null,'regio'=>$b['regio']??null,'lat'=>$b['lat']??null,'lon'=>$b['lon']??null,'gepubliceerd'=>$b['gepubliceerd'],'bijgewerkt'=>$b['bijgewerkt']??null,
    'status'=>$b['status'],'url'=>$b['url']??null,'afbeelding'=>$b['afbeelding']??null,'afbeeldingen'=>aaJson($b['afbeeldingen']??[]),'afbeelding_credit'=>$b['afbeelding_credit']??null,
    'incident_id'=>$b['incident_id']??null,'updates'=>aaJson($b['updates']??[]),'hash'=>$hash,'eerst_gezien'=>$now,'laatst_gezien'=>$now];
  if(!$oud){ aaDbUpsert('bericht',$rij,['id'],[]); return 'nieuw'; }
  if($b['status']==='ingetrokken'){ aaDb()->prepare('UPDATE bericht SET status = ?, bijgewerkt = ?, hash = ?, laatst_gezien = ? WHERE id = ?')->execute(['ingetrokken',$now,$hash,$now,$b['id']]); return 'gewijzigd'; }
  unset($rij['eerst_gezien'],$rij['bron']); if(!$rij['incident_id'])unset($rij['incident_id']);
  // The same article from API and RSS: one source may lack the image, the text or the place; never overwrite those with empty.
  foreach(['intro','tekst_html','plaats','gemeente_code','regio','lat','lon','afbeelding','afbeelding_credit'] as $k)if(($rij[$k]===null||$rij[$k]==='')&&($oud[$k]??null)!==null)$rij[$k]=$oud[$k];
  if($rij['afbeeldingen']==='[]'&&!empty($oud['afbeeldingen']))$rij['afbeeldingen']=$oud['afbeeldingen'];
  $sets=implode(', ',array_map(fn($c)=>"$c = ?",array_keys(array_diff_key($rij,['id'=>1]))));
  aaDb()->prepare("UPDATE bericht SET $sets WHERE id = ?")->execute(array_merge(array_values(array_diff_key($rij,['id'=>1])),[$b['id']]));
  return count($b['updates']??[])>count(aaParse($oud['updates'],[])?:[])?'update':'gewijzigd';
}
/** Link a regional incident to the P2000 incident: same municipality, P2000 alert at most 2 hours before / 1 hour after. */
function aaDbKoppelIncident(array $b): ?string {
  if(empty($b['gemeente_code']))return null; $naam=aaDbGemeente($b['gemeente_code'])['naam']??null; if(!$naam)return null;
  $plaatsen=[aaPlaatsKey($naam)]; if(!empty($b['plaats']))$plaatsen[]=aaPlaatsKey($b['plaats']);
  try{ $rs=aaDbRows('SELECT guid, incident, dienst, stad FROM meldingen WHERE landelijk = 0 AND datum BETWEEN ? AND ? ORDER BY datum LIMIT 300',[(int)$b['gepubliceerd']-2*3600000,(int)$b['gepubliceerd']+3600000]); }catch(Throwable){ return null; }
  $kand=array_values(array_filter($rs,fn($r)=>in_array(aaPlaatsKey($r['stad']),$plaatsen,true)));
  usort($kand,fn($x,$y)=>($y['dienst']==='brandweer')<=>($x['dienst']==='brandweer'));
  return $kand?((string)($kand[0]['incident']?:$kand[0]['guid'])):null;
}

// ------------------------------------------------------------------ politie API (nieuws)

function aaDbVanPolitieApi(array $n): ?array {
  $url=trim((string)($n['url']??'')); if($url===''||empty($n['titel']))return null;
  $loc=$n['locaties'][0]??null; $lat=is_numeric($loc['latitude']??null)?(float)$loc['latitude']:null; $lon=is_numeric($loc['longitude']??null)?(float)$loc['longitude']:null;
  $tekst=''; foreach(is_array($n['alineas']??null)?$n['alineas']:[] as $a){ if(trim((string)($a['titel']??''))!=='')$tekst.='<h2>'.htmlspecialchars((string)$a['titel']).'</h2>'; $tekst.=(string)($a['opgemaaktetekst']??''); }
  $foto=aaDbGrootsteFoto(is_array($n['afbeelding']??null)?($n['afbeelding']['url']??null):null);
  $at=aaMs(str_replace(' ','T',(string)($n['publicatiedatum']??'')).'+01:00')??aaNow();
  return ['id'=>aaDbBerichtId('politie',$url),'bron'=>'politie_api','soort'=>aaDbPolitieSoort($url),'titel'=>trim((string)$n['titel']),'intro'=>aaDbTekst((string)($n['introductie']??''),600),
    'tekst_html'=>aaDbHtml($tekst),'lat'=>$lat,'lon'=>$lon,'gepubliceerd'=>$at,'bijgewerkt'=>null,'status'=>'actief','url'=>$url,'afbeelding'=>$foto,'afbeeldingen'=>$foto?[$foto]:[],
    'afbeelding_credit'=>$foto?'Politie':null,'updates'=>[]]+aaDbPlek($lat,$lon,trim((string)($n['gebied']??''))?:null);
}
function aaDbSyncPolitieApi(array $bron): array {
  $eerste=empty($bron['state']['eerste_import_klaar']); $now=aaNow(); $tel=['nieuw'=>0,'gewijzigd'=>0,'totaal'=>0]; $push=[];
  foreach($eerste?[0,25,50,75]:[0] as $off){
    $d=aaDbJson('politie_api','https://api.politie.nl/v4/nieuws?language=nl&maxnumberofitems=25&offset='.$off);
    foreach(is_array($d['nieuwsberichten']??null)?$d['nieuwsberichten']:[] as $n){ $b=aaDbVanPolitieApi($n); if(!$b)continue; $tel['totaal']++;
      $r=aaDbBewaarBericht($b,$now); if($r==='nieuw'){ $tel['nieuw']++; if(!$eerste&&$now-$b['gepubliceerd']<6*3600000)$push[]=[$b['id'],'n']; else aaDbMarkeer($b['id']); } elseif($r)$tel['gewijzigd']++; }
    if(!empty($d['iterator']['last']))break;
  }
  aaDbPushBerichten($push);
  return $tel+['eerste_klaar'=>true];
}

// ------------------------------------------------------------------ politie RSS

/** Items of an RSS feed of politie.nl (or a WordPress feed of a safety region). */
function aaDbRssItems(string $xml): array {
  $o=[]; if(!preg_match_all('~<item>(.*?)</item>~s',$xml,$m))return $o;
  foreach($m[1] as $it){
    $tag=fn($t)=>preg_match('~<'.preg_quote($t,'~').'(?:\s[^>]*)?>(.*?)</'.preg_quote($t,'~').'>~s',$it,$x)?trim((string)preg_replace('~^<!\[CDATA\[(.*)\]\]>$~s','$1',trim($x[1]))):'';
    $alineas=[]; if(preg_match_all('~<rdf:value>(.*?)</rdf:value>~s',$it,$v))foreach($v[1] as $a)$alineas[]=(string)preg_replace('~^\s*<!\[CDATA\[(.*)\]\]>\s*$~s','$1',$a);
    $content=$tag('content:encoded'); if($content!=='')$alineas[]=$content;
    preg_match('~<media:content[^>]*url="([^"]+)"~',$it,$mc); preg_match('~<enclosure[^>]*url="([^"]+)"[^>]*type="image~',$it,$en);
    $o[]=['titel'=>html_entity_decode($tag('title'),ENT_QUOTES|ENT_HTML5,'UTF-8'),'link'=>html_entity_decode($tag('link'),ENT_QUOTES,'UTF-8'),'guid'=>$tag('guid'),
      'beschrijving'=>$tag('description'),'alineas'=>$alineas,'datum'=>aaMs($tag('dc:date')?:$tag('pubDate')),'lat'=>is_numeric($tag('geo:lat'))?(float)$tag('geo:lat'):null,
      'lon'=>is_numeric($tag('geo:long'))?(float)$tag('geo:long'):null,'foto'=>html_entity_decode($mc[1]??($en[1]??''),ENT_QUOTES,'UTF-8')?:null];
  }
  return $o;
}
function aaDbVanPolitieRss(array $x, string $bron='politie_rss'): ?array {
  $url=trim($x['link']?:$x['guid']); if($url===''||!str_starts_with($url,'https://'))return null;
  $ingetrokken=trim($x['titel'])===AA_DB_NIET_ACTUEEL;
  // "Apeldoorn - Explosie aan de …": the part before " - " is the place.
  $plaats=null; $titel=$x['titel']; if(preg_match('/^([^-–]{2,40})\s+[-–]\s+(.+)$/u',$titel,$m)){ $plaats=trim($m[1]); }
  $tekst=aaDbHtml(implode("\n",$x['alineas'])); $foto=aaDbGrootsteFoto($x['foto']);
  return ['id'=>aaDbBerichtId('politie',$url),'bron'=>$bron,'soort'=>aaDbPolitieSoort($url),'titel'=>$titel,'intro'=>aaDbTekst($x['beschrijving']?:$tekst,600),'tekst_html'=>$tekst,
    'lat'=>$x['lat'],'lon'=>$x['lon'],'gepubliceerd'=>$x['datum']??aaNow(),'bijgewerkt'=>null,'status'=>$ingetrokken?'ingetrokken':'actief','url'=>$url,'afbeelding'=>$foto,
    'afbeeldingen'=>$foto?[$foto]:[],'afbeelding_credit'=>$foto?'Politie':null,'updates'=>[]]+aaDbPlek($x['lat'],$x['lon'],$plaats);
}
/** The national feeds every run, plus four provincial feeds (wanted and missing) in turn: all provinces every 30 minutes. */
function aaDbSyncPolitieRss(array $bron): array {
  $eerste=empty($bron['state']['eerste_import_klaar']); $now=aaNow(); $tel=['nieuw'=>0,'gewijzigd'=>0,'totaal'=>0]; $push=[]; $fouten=[];
  $feeds=AA_DB_RSS_LANDELIJK; $i=(int)(aaKvGet('dbrss_i')??0);
  for($k=0;$k<($eerste?24:4);$k++){ $n=($i+$k)%24; $feeds[]=($n%2?'vp':'ob').'/provincies/'.AA_DB_PROVINCIES[intdiv($n,2)]; }
  aaDbKv('dbrss_i',(string)(($i+4)%24));
  foreach($feeds as $f){
    try{ [$st,$xml]=aaDbGet('politie_rss',AA_DB_RSS.$f.'.xml','application/rss+xml, application/xml',[],25,!$eerste); }catch(Throwable $e){ $fouten[]=$f.': '.$e->getMessage(); continue; }
    if($st===304)continue;
    foreach(aaDbRssItems($xml) as $x){ $b=aaDbVanPolitieRss($x); if(!$b)continue; $tel['totaal']++;
      if($b['status']==='ingetrokken'&&!aaDbOne('SELECT 1 FROM bericht WHERE id = ?',[$b['id']]))continue; // never seen: nothing to withdraw
      $r=aaDbBewaarBericht($b,$now);
      if($r==='nieuw'){ $tel['nieuw']++; if(!$eerste&&$now-$b['gepubliceerd']<12*3600000)$push[]=[$b['id'],'n']; else aaDbMarkeer($b['id']); } elseif($r)$tel['gewijzigd']++; }
  }
  if(count($fouten)===count($feeds))throw new RuntimeException('Geen enkele RSS-feed bereikbaar: '.($fouten[0]??''));
  if($fouten)aaDbFout('politie_rss',implode('; ',$fouten),null,'waarschuwing');
  aaDbPushBerichten($push);
  return $tel+['eerste_klaar'=>true,'detail'=>['feeds'=>count($feeds),'fouten'=>count($fouten)]];
}
/** Withdrawn cases that dropped out of the feeds: active wanted/missing items are checked on politie.nl every 6 hours (15 per run). */
function aaDbControleerIngetrokken(): int {
  $now=aaNow(); $n=0;
  $rs=aaDbRows("SELECT id, url FROM bericht WHERE bron IN ('politie_rss','politie_api') AND soort IN ('opsporing','vermissing','getuigenoproep') AND status = 'actief' AND COALESCE(gecontroleerd, eerst_gezien) < ? ORDER BY COALESCE(gecontroleerd, 0) LIMIT 15",[$now-6*3600000]);
  foreach($rs as $r){
    try{ [$st,$body]=aaDbHttp((string)$r['url'],'text/html',[],15,1); }catch(Throwable){ continue; }
    $weg=$st===404||$st===410||($st===200&&stripos($body,'niet meer actueel')!==false);
    aaDb()->prepare('UPDATE bericht SET gecontroleerd = ?'.($weg?", status = 'ingetrokken', bijgewerkt = ?":'').' WHERE id = ?')->execute($weg?[$now,$now,$r['id']]:[$now,$r['id']]);
    if($weg)$n++;
  }
  return $n;
}

// ------------------------------------------------------------------ safety regions

function aaDbVanVnog(array $inc, string $regio): ?array {
  require_once __DIR__.'/bronnen-parse.php';
  if(empty($inc['id'])||empty($inc['title']))return null;
  $gem=is_array($inc['municipalities']??null)?array_values($inc['municipalities']):[];
  $updates=[]; foreach(is_array($inc['updates']??null)?$inc['updates']:[] as $u)$updates[]=['tijd'=>null,'titel'=>trim((string)($u['title']??''))?:null,'tekst'=>aaDbTekst((string)($u['description']??''),4000),
    'afbeelding'=>is_string($u['image']??null)&&str_starts_with((string)$u['image'],'https://')?$u['image']:null];
  $at=aaVnogDatum($inc['created']??null)??aaNow(); $bij=aaVnogDatum($inc['updated']??null);
  $foto=is_string($inc['main_image']??null)&&str_starts_with((string)$inc['main_image'],'https://')?$inc['main_image']:null;
  $fotos=array_values(array_filter(array_merge([$foto],array_column($updates,'afbeelding'))));
  $plek=aaDbPlek(null,null,$gem[0]??null);
  if(preg_match('/,\s*([^,]+)$/u',(string)$inc['title'],$m)){ $p2=aaDbPlek(null,null,trim($m[1])); if($p2['gemeente_code'])$plek=$p2; }
  $b=['id'=>'vnog:'.$inc['id'],'bron'=>'vr06','soort'=>'incident','titel'=>trim((string)$inc['title']),'intro'=>aaDbTekst((string)(end($updates)['tekst']??''),600)?:null,
    'tekst_html'=>aaDbHtml(implode('',array_map(fn($u)=>($u['titel']?'<h3>'.htmlspecialchars($u['titel']).'</h3>':'').'<p>'.htmlspecialchars($u['tekst']).'</p>',$updates))),
    'gepubliceerd'=>$at,'bijgewerkt'=>$bij,'status'=>!empty($inc['status'])?'actief':'opgelost','url'=>(string)($inc['url']??''),'afbeelding'=>$fotos[0]??null,'afbeeldingen'=>$fotos,
    'afbeelding_credit'=>$fotos?'VNOG':null,'updates'=>array_map(fn($u)=>['tijd'=>$u['tijd'],'tekst'=>trim(($u['titel']?$u['titel'].': ':'').$u['tekst'])],$updates),'lat'=>null,'lon'=>null]+$plek;
  $b['regio']=$regio; if(!empty($inc['grip']))$b['grip']=$inc['grip'];
  return $b;
}
function aaDbVanVrRss(array $x, array $bron): ?array {
  $url=trim($x['link']?:$x['guid']); if($url==='')return null; $tekst=aaDbHtml(implode("\n",$x['alineas'])?:$x['beschrijving']);
  $tekst=(string)preg_replace('~<p>The post .*?appeared first on.*?</p>~s','',$tekst);
  $plek=['plaats'=>null,'gemeente_code'=>null]; if(preg_match('/\b(?:in|te)\s+([A-Z][\p{L}\'’-]+(?:\s[A-Z][\p{L}-]+)?)/u',$x['titel'],$m))$plek=aaDbPlek(null,null,$m[1]);
  $foto=$x['foto'];
  return ['id'=>aaDbBerichtId($bron['id'],$url),'bron'=>$bron['id'],'soort'=>$bron['soort']==='nieuws'?'nieuws':'incident','titel'=>$x['titel'],'intro'=>aaDbTekst($x['beschrijving']?:$tekst,600),
    'tekst_html'=>$tekst,'gepubliceerd'=>$x['datum']??aaNow(),'bijgewerkt'=>null,'status'=>'actief','url'=>$url,'afbeelding'=>$foto,'afbeeldingen'=>$foto?[$foto]:[],
    'afbeelding_credit'=>$foto?$bron['naam']:null,'updates'=>[],'lat'=>null,'lon'=>null]+$plek+['regio'=>$bron['regio']];
}
function aaDbSyncVr(array $bron): array {
  $eerste=empty($bron['state']['eerste_import_klaar']); $now=aaNow(); $tel=['nieuw'=>0,'gewijzigd'=>0,'totaal'=>0]; $push=[];
  if($bron['type']==='json'){
    // VNOG: the running incidents every run, the whole list (also closed ones) every hour and at the first import.
    $alles=$eerste||(int)(aaKvGet('dbvr_alles:'.$bron['id'])??0)<$now-3600000;
    $lijst=aaDbJson($bron['id'],$bron['url'].($alles?'':'?status=true'),30); if(!is_array($lijst))throw new RuntimeException('Geen lijst');
    if($alles)aaDbKv('dbvr_alles:'.$bron['id'],(string)$now);
    $items=array_values(array_filter(array_map(fn($i)=>is_array($i)?aaDbVanVnog($i,$bron['regio']):null,$lijst)));
    if(!$alles){ // incidents that left the running list are closed
      $ids=array_column($items,'id'); $open=aaDbRows("SELECT id FROM bericht WHERE bron = ? AND status = 'actief'",[$bron['id']]);
      foreach($open as $o)if(!in_array($o['id'],$ids,true)){ aaDb()->prepare("UPDATE bericht SET status = 'opgelost', bijgewerkt = ?, hash = NULL WHERE id = ?")->execute([$now,$o['id']]); $tel['gewijzigd']++; }
    }
  }else{
    [$st,$xml]=aaDbGet($bron['id'],$bron['url'],'application/rss+xml, application/xml',[],25,!$eerste);
    if($st===304)return $tel+['ongewijzigd'=>true,'eerste_klaar'=>true];
    $items=array_values(array_filter(array_map(fn($x)=>aaDbVanVrRss($x,$bron),aaDbRssItems($xml))));
  }
  foreach($items as $b){ $tel['totaal']++;
    if($b['soort']==='incident'&&empty($b['incident_id']))$b['incident_id']=aaDbKoppelIncident($b);
    $r=aaDbBewaarBericht($b,$now);
    if($r==='nieuw'){ $tel['nieuw']++; if(!$eerste&&$b['status']==='actief'&&$now-$b['gepubliceerd']<6*3600000)$push[]=[$b['id'],'n']; else aaDbMarkeer($b['id']); }
    elseif($r==='update'){ $tel['gewijzigd']++; if(!$eerste&&$b['status']==='actief')$push[]=[$b['id'],'u']; }
    elseif($r)$tel['gewijzigd']++;
  }
  aaDbPushBerichten($push);
  return $tel+['eerste_klaar'=>true];
}

// ------------------------------------------------------------------ API answers (contract §4)

function aaDbBerichtApi(array $r): array {
  $o=['id'=>$r['id'],'bron'=>$r['bron'],'soort'=>$r['soort'],'titel'=>$r['titel'],'intro'=>$r['intro'],'tekst_html'=>$r['tekst_html'],'plaats'=>$r['plaats'],'gemeente_code'=>$r['gemeente_code'],
    'regio'=>$r['regio'],'lat'=>$r['lat']===null?null:(float)$r['lat'],'lon'=>$r['lon']===null?null:(float)$r['lon'],'gepubliceerd'=>aaIso((int)$r['gepubliceerd']),
    'bijgewerkt'=>$r['bijgewerkt']?aaIso((int)$r['bijgewerkt']):null,'status'=>$r['status'],'url'=>$r['url'],'afbeelding'=>$r['afbeelding'],'afbeeldingen'=>aaParse($r['afbeeldingen'],[])?:[],
    'afbeelding_credit'=>$r['afbeelding_credit'],'incident_id'=>$r['incident_id'],'updates'=>aaParse($r['updates'],[])?:[]];
  $bron=aaDbRegister()[$r['bron']]??null; $o['bron_naam']=$bron['naam']??$r['bron']; $o['bronvermelding']=$bron['bronvermelding']??null;
  return $o;
}
/**
 * Lists (GET /v1/police/news, /missing-persons, /wanted, /v1/safety-regions/incidents). Without nationwide access only the working
 * area (VR06) and national items without a place. Filters: geo (GM/VR/PV code), regio (VRnn), soort, q, pagina/per_pagina, sinds.
 */
function aaDbBerichtenLijst(array $soorten, array $q, ?array $bronnen=null): array {
  $p=aaStatParams($q); $landelijk=aaDbLandelijk(); $w=["status IN ('actief','opgelost')"]; $a=[];
  $w[]='soort IN ('.implode(',',array_fill(0,count($soorten),'?')).')'; array_push($a,...$soorten);
  if($bronnen){ $w[]='bron IN ('.implode(',',array_fill(0,count($bronnen),'?')).')'; array_push($a,...$bronnen); }
  $regio=strtoupper(trim((string)($q['regio']??''))); $geo=$p['geo'];
  if($regio!==''&&preg_match('/^VR\d\d$/',$regio))$geo=$regio;
  if(!$landelijk&&$geo!==''&&!aaDbGeoToegestaan($geo,false))return ['items'=>[],'pagina'=>1,'per_pagina'=>$p['per_pagina'],'totaal'=>0,'reden'=>'Geen toegang tot dit gebied'];
  if($geo!==''){ $g=aaDbGeo($geo);
    if($g&&$g['niveau']==='veiligheidsregio'){ $w[]='regio = ?'; $a[]=$g['code']; }
    elseif($g&&in_array($g['niveau'],['gemeente','provincie','eenheid','ambulanceregio'],true)){ $gm=aaDbGemeentenIn($g['code']); if($gm){ $w[]='gemeente_code IN ('.implode(',',array_fill(0,count($gm),'?')).')'; array_push($a,...$gm); } }
  }elseif(!$landelijk){ $w[]='(regio = ? OR (regio IS NULL AND gemeente_code IS NULL))'; $a[]=AA_DB_WERKGEBIED_VR; }
  if(!empty($q['soort'])&&in_array($q['soort'],$soorten,true)){ $w[]='soort = ?'; $a[]=$q['soort']; }
  if(!empty($q['status'])&&in_array($q['status'],['actief','opgelost'],true)){ $w[]='status = ?'; $a[]=$q['status']; }
  if(!empty($q['q'])){ $w[]='titel LIKE ?'; $a[]='%'.mb_substr((string)$q['q'],0,60).'%'; }
  $sql=' FROM bericht WHERE '.implode(' AND ',$w);
  $tot=(int)aaDbOne('SELECT COUNT(*)'.$sql,$a); $off=($p['pagina']-1)*$p['per_pagina'];
  $rs=aaDbRows('SELECT *'.$sql.' ORDER BY COALESCE(bijgewerkt, gepubliceerd) DESC LIMIT '.(int)$p['per_pagina'].' OFFSET '.(int)$off,$a);
  return ['items'=>array_map('aaDbBerichtApi',$rs),'pagina'=>$p['pagina'],'per_pagina'=>$p['per_pagina'],'totaal'=>$tot,'bijgewerkt'=>aaIso(aaNow())];
}
function aaDbBerichtDetail(string $id): ?array {
  $r=aaDbRows("SELECT * FROM bericht WHERE id = ? AND status != 'ingetrokken'",[$id])[0]??null; if(!$r)return null;
  if(!aaDbLandelijk()&&$r['regio']!==null&&$r['regio']!==AA_DB_WERKGEBIED_VR)return null;
  return aaDbBerichtApi($r);
}

// ------------------------------------------------------------------ push settings and pushes

/** Settings from POST /v1/devices or /v1/installs (top level or in settings); null = nothing sent. */
function aaDbPushPrefsUit(array $body): ?array {
  $s=is_array($body['settings']??null)?$body['settings']:[]; $o=[]; $gezien=false;
  foreach(AA_DB_PUSH_SLEUTELS as $k){ $v=array_key_exists($k,$body)?$body[$k]:(array_key_exists($k,$s)?$s[$k]:null); if($v===null)continue; $gezien=true; $o[$k]=$v===true||$v===1||$v==='1'; }
  return $gezien?$o:null;
}
function aaDbPushPrefsBewaar(array $body, ?string $token=null, ?string $install=null): void {
  try{
    $p=aaDbPushPrefsUit($body); if($p===null)return;
    $k=$token?'dev:'.substr(hash('sha256',$token),0,48):($install&&preg_match('/^[0-9a-f-]{32,40}$/',$install)?'inst:'.$install:null); if(!$k)return;
    $oud=aaParse(aaDbOne('SELECT data FROM databron_push WHERE sleutel = ?',[$k])?:null,[])?:[];
    aaDbUpsert('databron_push',['sleutel'=>$k,'token'=>$token,'install_id'=>$install,'data'=>aaJson($p+$oud),'updated_at'=>aaNow()],['sleutel']);
  }catch(Throwable $e){ error_log('[aa databronnen prefs] '.$e->getMessage()); }
}
/** token => settings (device settings win over install settings). */
function aaDbPushPrefsAlle(): array {
  $inst=[]; $dev=[];
  foreach(aaDbRows('SELECT sleutel, token, install_id, data FROM databron_push') as $r){ $d=aaParse($r['data'],[])?:[]; if($r['token'])$dev[$r['token']]=$d; elseif($r['install_id'])$inst[$r['install_id']]=$d; }
  if($inst){ foreach(aaDbRows('SELECT token, install_id FROM device_install') as $r)if(isset($inst[$r['install_id']]))$dev[$r['token']]=($dev[$r['token']]??[])+$inst[$r['install_id']]; }
  return $dev;
}
/** The outbox of push.php (INSERT IGNORE: a device gets a message once). */
function aaDbQueue(string $guid, array $tokens): void { $nu=aaNow(); foreach($tokens as $t)aaDbUpsert('outbox',['guid'=>$guid,'token'=>$t,'created_at'=>$nu],['guid','token'],[]); }
function aaDbMarkeer(string $id): void { aaDb()->prepare("UPDATE bericht SET notified = '1' WHERE id = ? AND notified IS NULL")->execute([$id]); }
function aaDbPushSleutel(array $r, string $kind): ?string {
  if($kind==='u')return 'push_incident_updates';
  return match($r['soort']){ 'nieuws'=>str_starts_with($r['bron'],'politie')?'push_politienieuws':'push_vr_incidenten', 'opsporing'=>'push_opsporing', 'vermissing'=>'push_vermissing',
    'getuigenoproep'=>'push_getuigen', 'incident'=>$r['bron']==='vr06'?'push_vnog':'push_vr_incidenten', default=>null };
}
/** Does a device want this message given its area (working area, radius, chosen places, nationwide area)? */
function aaDbBerichtVoorToestel(array $d, array $r, array $landelijkeDevices): bool {
  $lat=$r['lat']!==null?(float)$r['lat']:null; $lon=$r['lon']!==null?(float)$r['lon']:null;
  if(($lat===null||$lon===null)&&$r['gemeente_code']&&($g=aaDbGemeente($r['gemeente_code']))&&$g['lat']!==null){ $lat=(float)$g['lat']; $lon=(float)$g['lon']; }
  if(isset($landelijkeDevices[$d['token']])){ $ld=$landelijkeDevices[$d['token']];
    if(($ld['gebied']??'')==='straal')return $lat!==null&&aaBinnenStraal($ld,$lat,$lon);
    if(!empty($ld['veiligheidsregios']))return $r['regio']!==null&&in_array((int)substr((string)$r['regio'],2),$ld['veiligheidsregios'],true);
    return true; }
  if($r['regio']!==AA_DB_WERKGEBIED_VR)return false;
  if(aaStraalActief($d))return $lat!==null&&aaBinnenStraal($d,$lat,$lon);
  if(!empty($d['plaatsen'])){ $naam=aaDbGemeente((string)$r['gemeente_code'])['naam']??null;
    foreach($d['plaatsen'] as $pl)if(aaPlaatsKey($pl)===aaPlaatsKey((string)$r['plaats'])||($naam&&aaPlaatsKey($pl)===aaPlaatsKey($naam)))return true; return false; }
  return true;
}
/** Queues pushes for new messages ($lijst: [[id, 'n'|'u'], …]); each message once per kind. Sending follows PUSH_ACTIEF. */
function aaDbPushBerichten(array $lijst): int {
  if(!$lijst)return 0; $n=0;
  try{
    require_once __DIR__.'/push.php'; $prefs=aaDbPushPrefsAlle(); if(!$prefs){ foreach($lijst as [$id])aaDbMarkeer($id); return 0; }
    $devs=aaActiveDevices(); $lan=aaLandelijkeDevices();
    foreach($lijst as [$id,$kind]){
      $r=aaDbRows('SELECT * FROM bericht WHERE id = ?',[$id])[0]??null; if(!$r)continue;
      if($kind==='n'&&$r['notified']!==null)continue;
      $bron=aaDbBron($r['bron']); if($bron&&!$bron['notificaties']){ aaDbMarkeer($id); continue; }
      $sleutel=aaDbPushSleutel($r,$kind); $tok=[];
      if($sleutel)foreach($devs as $d){ if(empty($d['enabled'])||empty($prefs[$d['token']][$sleutel])||aaIsQuiet($d))continue; if(aaDbBerichtVoorToestel($d,$r,$lan))$tok[]=$d['token']; }
      $h=substr(sha1($id.'|'.$kind.'|'.count(aaParse($r['updates'],[])?:[])),0,40); aaDbKv('dbpush:'.$h,aaJson(['id'=>$id,'kind'=>$kind]));
      if($tok){ aaDbQueue('db:'.$h,$tok); $n+=count($tok); }
      if($kind==='n')aaDbMarkeer($id);
    }
  }catch(Throwable $e){ error_log('[aa databronnen push] '.$e->getMessage()); }
  return $n;
}
/** New statistics period: one push per category and period, only to devices with push_stat_<categorie>. */
function aaDbStatPush(string $categorie, string $periode): int {
  $k='dbstatpush:'.$categorie.':'.$periode; if(aaKvGet($k)!==null)return 0; aaDbKv($k,'1');
  require_once __DIR__.'/push.php'; $prefs=aaDbPushPrefsAlle(); $tok=[];
  foreach(aaActiveDevices() as $d)if(!empty($d['enabled'])&&!empty($prefs[$d['token']]['push_stat_'.$categorie])&&!aaIsQuiet($d))$tok[]=$d['token'];
  if($tok)aaDbQueue('dbs:'.$categorie.':'.$periode,$tok);
  return count($tok);
}
/** The outbox item of a databronnen push (called from aaDrain): [payload builder] or null when it is gone. */
function aaDbPushItem(string $guid): ?array {
  if(str_starts_with($guid,'dbs:')){ [, $cat, $per]=array_pad(explode(':',$guid,3),3,''); return ['databron'=>['stat'=>$cat,'periode'=>$per]]; }
  $m=aaParse(aaKvGet('dbpush:'.substr($guid,3)),null); if(!is_array($m))return null;
  $r=aaDbRows("SELECT * FROM bericht WHERE id = ? AND status != 'ingetrokken'",[$m['id']])[0]??null;
  return $r?['databron'=>['bericht'=>$r,'kind'=>$m['kind']]]:null;
}
function aaDbPushPayload(array $it, ?string $lang): array {
  $nl=str_starts_with((string)($lang?:'nl'),'nl');
  if(isset($it['stat'])){ $naam=['politie'=>$nl?'politie':'police','brandweer'=>$nl?'brandweer':'fire brigade','ambulance'=>'ambulance'][$it['stat']]??$it['stat'];
    return ['aps'=>['alert'=>['title'=>$nl?"Nieuwe $naam-statistieken":"New $naam statistics",'body'=>($nl?'Cijfers over ':'Figures for ').aaStatLabel($it['periode']).($nl?' zijn gepubliceerd.':' have been published.')],
      'sound'=>'default','thread-id'=>'statistieken','interruption-level'=>'passive'],'soort'=>'statistiek','statistiek'=>$it['stat'],'periode'=>$it['periode']]; }
  $r=$it['bericht']; $kind=$it['kind'];
  $soort=['nieuws'=>$nl?'Nieuws':'News','opsporing'=>$nl?'Opsporing':'Wanted','vermissing'=>$nl?'Vermist':'Missing','getuigenoproep'=>$nl?'Getuigenoproep':'Witness appeal','incident'=>$nl?'Incident':'Incident'][$r['soort']]??'';
  $wie=str_starts_with($r['bron'],'politie')?($nl?'Politie':'Police'):(aaDbRegister()[$r['bron']]['naam']??'Veiligheidsregio');
  $up=aaParse($r['updates'],[])?:[]; $laatste=end($up);
  $titel=implode(' · ',array_filter([$wie,$kind==='u'?'Update':$soort,$r['plaats']]));
  $body=$kind==='u'&&$laatste?($r['titel'].' – '.($laatste['tekst']??'')):$r['titel'];
  $p=['aps'=>['alert'=>['title'=>mb_substr($titel,0,120),'body'=>mb_substr((string)$body,0,400)],'sound'=>'default','thread-id'=>'bericht-'.$r['id'],'interruption-level'=>'active',
    'mutable-content'=>1,'category'=>'BERICHT'],'bericht'=>$r['id'],'soort'=>$kind==='u'?'update':$r['soort'],'bron'=>$r['bron']];
  if($r['afbeelding'])$p['afbeelding']=$r['afbeelding'];
  if($r['lat']!==null){ $p['lat']=(float)$r['lat']; $p['lon']=(float)$r['lon']; }
  return $p;
}
