<?php
declare(strict_types=1);
/**
 * P2000 alerts: storage and API shape (db.js), incident linking (incident.js), hectometre posts and street centres
 * (hm.js), station figures (posten.js) and the intake (index.js ingestParsed). Pushes are queued only when PUSH_ACTIEF
 * is "1" in the private configuration: while the Worker is production, a second sender would notify everyone twice.
 */
require_once __DIR__.'/base.php';

const AA_SELECT_BASIS="SELECT m.guid, COALESCE(o.title, m.title) AS title, m.full_melding, m.dienst, m.prioriteit, m.datum,
  COALESCE(o.locatie, m.locatie) AS locatie, COALESCE(o.lat, m.lat) AS lat, COALESCE(o.lon, m.lon) AS lon, m.stad, m.regio,
  m.capcode, COALESCE(o.categorie, m.categorie) AS categorie, m.grip, m.opschaling, m.eenheden, m.voertuigen, m.link, m.views, m.incident, m.vlaggen,
  COALESCE(o.hidden, 0) AS hidden, (o.guid IS NOT NULL) AS edited, m.landelijk
  FROM meldingen m LEFT JOIN overrides o ON o.guid = m.guid";
/**
 * Every alert query for users, the website, Homey, widgets, statistics and the beheer starts with AA_SELECT: it already
 * ends in "WHERE m.landelijk = 0", so callers add their conditions with " AND ...". Alerts outside the working area
 * (landelijk = 1) are only read through AA_SELECT_ALLE, in landelijk.php and the push drain, after the device check.
 */
const AA_SELECT=AA_SELECT_BASIS." WHERE m.landelijk = 0";
const AA_SELECT_ALLE=AA_SELECT_BASIS." WHERE 1 = 1";

/**
 * Sub-service of an alert (2.1.1, new field next to dienst, which stays as it is): 'knrm' (lifeboats, also when alerted via
 * the Coastguard), 'brug' (bridge keepers, bridge operation or a bridge failure) or null. From the text, the units and the
 * abbreviations of data/afkortingen-extra.json (RMV, RMV-WSC and RMT-KHV are KNRM units).
 */
function aaSubdienst(array $m): ?string {
  $eenheden=is_array($m['eenheden']??null)?$m['eenheden']:(aaParse($m['eenheden']??null)?:[]);
  $namen=[]; foreach(is_array($eenheden)?$eenheden:[] as $u)if(is_array($u))$namen[]=(string)($u['naam']??'').' '.(string)($u['omschrijving']??'');
  $t=implode(' ',[(string)($m['title']??''),(string)($m['full_melding']??''),(string)($m['categorie']??''),implode(' ',$namen)]);
  if(preg_match('/\bKNRM\b|\breddingsboo?t|\breddingboo?t|\bRB\s?\d{1,3}\b|\bRMV(?:-WSC)?\b|\bRMT-KHV\b|\blifeboat\b/iu',$t))return 'knrm';
  if(($m['dienst']??null)==='kustwacht'&&preg_match('/\bboot\b|\breddingstation\b|\bstation\s+[A-Z]/iu',$t))return 'knrm';
  if(preg_match('/\bbrugwachters?\b|\bbrugbedien|\bbrugbedieningscentrale\b|\bbrug\b.{0,40}\b(bediening|storing|defect|klemt|vast)\b|\b(storing|defect)\b.{0,40}\bbrug\b/iu',$t))return 'brug';
  return null;
}
function aaNum(mixed $v): int|float|null { if($v===null)return null; $f=(float)$v; return floor($f)==$f&&abs($f)<1e15?(int)$f:$f; }
/** db.js toAPI */
function aaMeldingAPI(?array $row): ?array {
  if(!$row)return null;
  $has=$row['lat']!==null&&$row['lon']!==null&&is_numeric($row['lat'])&&is_numeric($row['lon'])&&(float)$row['lat']!=0.0&&(float)$row['lon']!=0.0;
  $town=!$has?aaWoonplaatsCentrum($row['stad']):null;
  $out=['id'=>$row['guid'],'guid'=>$row['guid'],'title'=>$row['title'],'full_melding'=>$row['full_melding'],'dienst'=>$row['dienst'],
    'prioriteit'=>$row['prioriteit'],'datum_tijd'=>aaIso((int)$row['datum']),'locatie'=>$row['locatie'],
    'lat'=>$town['lat']??aaNum($row['lat']),'lon'=>$town['lon']??aaNum($row['lon'])];
  $landelijk=(int)($row['landelijk']??0)===1;
  if($town||($landelijk&&str_contains((string)($row['vlaggen']??''),'plaatscentrum')))$out['plaatscentrum']=true;
  $out+=['stad'=>$row['stad'],'regio'=>$row['regio'],'provincie'=>$landelijk?'':'Gelderland','capcode'=>$row['capcode'],'categorie'=>$row['categorie'],
    'grip'=>$row['grip'],'opschaling'=>$row['opschaling'],'eenheden'=>aaParse($row['eenheden']),'voertuigen'=>aaParse($row['voertuigen']),
    'link'=>$row['link'],'views'=>(int)$row['views'],'incident'=>$row['incident']??null];
  if(str_contains((string)($row['vlaggen']??''),'groot'))$out['groot']=true;
  $hm=aaHmPaal($row['title']??''); if($hm)$out['hm']=$hm;
  if(array_key_exists('hidden',$row)){$out['hidden']=(bool)(int)$row['hidden'];$out['edited']=(bool)(int)$row['edited'];}
  if($landelijk)$out['landelijk']=true;
  $out['subdienst']=aaSubdienst($row); // 2.1.1: knrm | brug | null (dienst unchanged)
  // 2.1.1 databronnen: persalarm of the police (additive, rule in aaIsPersalarm).
  $out['persalarm']=aaIsPersalarm(['dienst'=>$row['dienst'],'full_melding'=>$row['full_melding'],'title'=>$row['title'],'eenheden'=>$out['eenheden']]);
  return $out;
}
// ------------------------------------------------------------------ persalarm (P2000)

/**
 * Persalarm: a P2000 message of the police meant for the press. Rule: service politie and (a unit or capcode name contains
 * pers/persalarm/persvoorlichting/woordvoer(ing), or the text says persalarm). Documented in web/docs and contract §9.
 */
function aaIsPersalarm(array $m): bool {
  if(($m['dienst']??null)!=='politie')return false;
  if(preg_match('/\bpersalarm\b/iu',(string)(($m['full_melding']??'')?:($m['title']??''))))return true;
  foreach(is_array($m['eenheden']??null)?$m['eenheden']:[] as $e){ $t=mb_strtolower(trim(($e['naam']??'').' '.($e['type']??'')));
    if(preg_match('/\bpers(alarm|voorlichting|dienst)?\b|woordvoer/u',$t))return true; }
  return false;
}

function aaListMeldingen(mixed $limit=null, mixed $before=null, mixed $plaats=null, mixed $eenheid=null): array {
  $lim=min(max((int)($limit?:300),1),1000);
  $w=' AND COALESCE(o.hidden, 0) = 0'; $arg=[];
  if($before!==null&&$before!==''){ $w.=' AND m.datum < ?'; $arg[]=aaMs($before)??0; }
  // ?plaats= (place of the alert, without case or dashes) and ?eenheid= (capcode of a unit): for the place and unit pages.
  $pk=aaPlaatsKey(mb_substr((string)($plaats??''),0,60));
  if($pk!==''){ $w.=" AND LOWER(REPLACE(m.stad,'-',' ')) = ?"; $arg[]=$pk; }
  $code=substr((string)preg_replace('/\D/','',(string)($eenheid??'')),0,12);
  if($code!==''){ $w.=' AND m.eenheden LIKE ?'; $arg[]='%"'.$code.'"%'; }
  $q=aaDb()->prepare(AA_SELECT.$w.' ORDER BY m.datum DESC, m.volgorde ASC LIMIT '.$lim); $q->execute($arg);
  $uit=array_map('aaMeldingAPI',$q->fetchAll());
  if($code!=='')$uit=array_values(array_filter($uit,function($m)use($code){ foreach($m['eenheden']??[] as $u)if(is_array($u)&&preg_replace('/\D/','',(string)($u['code']??''))===$code)return true; return false; }));
  return $uit;
}
/** $landelijk: also an alert outside the working area; only for a device with nationwide access (landelijk.php) and the push drain. */
function aaGetMelding(string $guid, bool $includeHidden=false, bool $landelijk=false): ?array {
  $q=aaDb()->prepare(($landelijk?AA_SELECT_ALLE:AA_SELECT).' AND m.guid = ?'); $q->execute([$guid]); $row=$q->fetch();
  if(!$row||((int)$row['hidden']&&!$includeHidden))return null;
  return aaMeldingAPI($row);
}
function aaIncidentMeldingen(string $incident): array {
  $q=aaDb()->prepare(AA_SELECT.' AND m.incident = ? AND COALESCE(o.hidden, 0) = 0 ORDER BY m.datum ASC LIMIT 40'); $q->execute([$incident]);
  return array_map('aaMeldingAPI',$q->fetchAll());
}
function aaAddView(string $guid): ?int {
  aaDb()->prepare('UPDATE meldingen SET views = views + 1 WHERE guid = ? AND landelijk = 0')->execute([$guid]);
  $q=aaDb()->prepare('SELECT views FROM meldingen WHERE guid = ? AND landelijk = 0'); $q->execute([$guid]); $v=$q->fetchColumn();
  return $v===false?null:(int)$v;
}
function aaInsertMelding(array $m): bool {
  $landelijk=!empty($m['landelijk'])?1:0;
  $st=aaDb()->prepare('INSERT IGNORE INTO meldingen (guid, title, full_melding, dienst, prioriteit, datum, locatie, lat, lon, stad, regio, capcode,
    categorie, grip, opschaling, eenheden, voertuigen, link, created_at, incident, vlaggen, dedup_key, bron, landelijk, vr) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
  $st->execute([$m['guid'],$m['title']??'',$m['full_melding']??null,($m['dienst']??'')?:'onbekend',$m['prioriteit']??null,(int)$m['datum'],$m['locatie']??null,
    $m['lat']??null,$m['lon']??null,$m['stad']??null,$m['regio']??null,$m['capcode']??null,$m['categorie']??null,$m['grip']??null,$m['opschaling']??null,
    aaJson($m['eenheden']??[]),aaJson($m['voertuigen']??[]),$m['link']??null,$m['created_at']??aaNow(),$m['incident']??null,($m['vlaggen']??'')?:null,$m['dedup_key']??null,$m['bron']??null,$landelijk,$landelijk?(int)($m['vr']??0):6]);
  $ok=$st->rowCount()>0;
  // Nationwide alerts keep volgorde NULL: the MAX() below reads the whole table, too much for their volume.
  if($ok&&!$landelijk)aaDb()->prepare('UPDATE meldingen SET volgorde = (SELECT v FROM (SELECT COALESCE(MAX(volgorde),0)+1 AS v FROM meldingen) x) WHERE guid = ? AND volgorde IS NULL')->execute([$m['guid']]);
  return $ok;
}

// ------------------------------------------------------------------ incident.js
function aaNorm(mixed $s): string { $s=Normalizer::normalize(mb_strtolower((string)($s??'')),Normalizer::FORM_D); return (string)preg_replace('/[^a-z0-9]/','',(string)preg_replace('/\p{Mn}/u','',(string)$s)); }
function aaHasStreet(array $m): bool { return aaHasStreetLoc($m['locatie']??null); }
function aaPlaats(array $m): string { return aaNorm($m['stad']??'')?:'apeldoorn'; }
function aaLos(array $m): bool { return in_array(strtoupper((string)($m['prioriteit']??'')),['B1','B2','B3'],true)||preg_match('/herbezet|kazerneren|proefalarm/i',(string)($m['title']??''))===1; }
/** incident.js nummers: the ride number ("Rit 356390") and the GMS number ("GMS 888026", or the six digits at the end of a police call or a contact request). */
function aaNummers(array $m): array {
  $t=(string)(($m['title']??'')?:($m['full_melding']??'')); $uit=[];
  if(preg_match('/\bRit\s*:?\s*(\d{5,7})\b/i',$t,$r))$uit['rit']=(int)$r[1];
  if(preg_match('/\bGMS\s*:?\s*(\d{5,7})\b/i',$t,$g))$uit['gms']=(int)$g[1];
  elseif(!isset($uit['rit'])&&((($m['dienst']??null)==='politie')||preg_match('/\bcontact\s+(oc|meldkamer)\b/i',$t))&&preg_match('/\b(\d{6})\s*$/',$t,$g))$uit['gms']=(int)$g[1];
  return $uit;
}
/** incident.js nummerScore: the same ride or GMS number within two hours; ride numbers 1 to 3 apart within 5 minutes for the same call in the same place. */
function aaNummerScore(array $m, array $o): int {
  $a=aaNummers($m); $b=aaNummers($o); $dt=abs($o['datum']-$m['datum']);
  if($dt>120*60000)return 0;
  if((!empty($a['rit'])&&$a['rit']===($b['rit']??null))||(!empty($a['gms'])&&$a['gms']===($b['gms']??null)))return 4;
  if(!empty($a['rit'])&&!empty($b['rit'])&&abs($a['rit']-$b['rit'])<=3&&$dt<=5*60000&&aaPlaats($m)===aaPlaats($o)&&aaSoortAmbu($m)!==null&&aaSoortAmbu($m)===aaSoortAmbu($o))return 3;
  return 0;
}
function aaScore(array $m, array $o): int {
  if(aaLos($m)||aaLos($o))return 0;
  $n=aaNummerScore($m,$o); if($n)return $n+(($o['dienst']??null)!==($m['dienst']??null)?1:0);
  $groot=($m['grip']??null)||($m['opschaling']??null)||($o['grip']??null)||($o['opschaling']??null);
  if(abs($o['datum']-$m['datum'])>($groot?120:45)*60000)return 0;
  $s=0;
  if(aaHasStreet($m)&&aaHasStreet($o)&&aaPlaats($m)===aaPlaats($o)&&aaNorm($m['locatie'])===aaNorm($o['locatie']))$s+=3;
  elseif(aaHasStreet($m)&&aaHasStreet($o)&&($m['lat']??null)!==null&&($o['lat']??null)!==null&&aaDistanceKm((float)$m['lat'],(float)$m['lon'],(float)$o['lat'],(float)$o['lon'])<=0.35)$s+=2;
  $codes=[]; foreach($m['eenheden']??[] as $u)if(!empty($u['code']))$codes[$u['code']]=true;
  foreach($o['eenheden']??[] as $u)if(!empty($u['code'])&&isset($codes[$u['code']])){$s+=2;break;}
  if(!$s)return 0;
  return $s+(($o['dienst']??null)!==($m['dienst']??null)?1:0);
}
function aaSoortAmbu(array $m): ?string { $t=(string)($m['title']??''); return preg_match('/reanimatie/i',$t)?'reanimatie':(preg_match('/\bHV\s+weg\b|\bVKO\b|aanrijding|ongeval/i',$t)?'verkeer':null); }
function aaAmbuZonderAdres(array $m): bool { return ($m['dienst']??null)==='ambulance'&&!aaHasStreet($m)&&!aaLos($m)&&aaSoortAmbu($m)!==null; }
function aaMetAdres(array $m, ?string $soort): bool {
  if(!aaHasStreet($m)||aaLos($m))return false; $t=(string)($m['title']??'');
  return $soort==='reanimatie'?preg_match('/reanimatie/i',$t)===1:(($m['dienst']??null)!=='ambulance'&&preg_match('/aanrijding|ongeval|\bVKO\b|\bHV\s+weg\b|beknel|voertuig/i',$t)===1);
}
function aaZonderAdres(array $m, array $bekend): ?string {
  $dichtbij=fn($o)=>$o['guid']!==$m['guid']&&abs($o['datum']-$m['datum'])<=300000&&aaPlaats($o)===aaPlaats($m);
  $een=function(array $k){$i=[];foreach($k as $o)$i[($o['incident']??null)?:$o['guid']]=true;return count($i)===1?array_key_first($i):null;};
  if(aaAmbuZonderAdres($m)){
    $soort=aaSoortAmbu($m);
    $adres=array_filter($bekend,fn($o)=>$dichtbij($o)&&aaMetAdres($o,$soort));
    if($adres)return $een($adres);
    return $soort==='reanimatie'?$een(array_filter($bekend,fn($o)=>$dichtbij($o)&&aaAmbuZonderAdres($o)&&aaSoortAmbu($o)===$soort)):null;
  }
  foreach(['reanimatie','verkeer'] as $soort)
    if(aaMetAdres($m,$soort))return $een(array_filter($bekend,fn($o)=>$dichtbij($o)&&aaAmbuZonderAdres($o)&&aaSoortAmbu($o)===$soort));
  return null;
}
function aaAdresVan(string $incident, array $lijst): ?array {
  $k=array_values(array_filter($lijst,fn($o)=>((($o['incident']??null)?:$o['guid'])===$incident)&&aaHasStreet($o)&&($o['lat']??null)!==null));
  usort($k,fn($a,$b)=>$a['datum']<=>$b['datum']); return $k[0]??null;
}
/** Gives every new alert its incident (by reference). */
function aaKenToe(array &$nieuw, array $eerder): void {
  $bekend=$eerder; $idx=array_keys($nieuw);
  usort($idx,fn($a,$b)=>$nieuw[$a]['datum']<=>$nieuw[$b]['datum']);
  foreach($idx as $i){
    $m=&$nieuw[$i]; $best=null; $bs=0;
    foreach($bekend as $o){
      if($o['guid']===$m['guid'])continue;
      $s=aaScore($m,$o);
      if($s>$bs||($s===$bs&&$s>0&&$best&&abs($o['datum']-$m['datum'])<abs($best['datum']-$m['datum']))){$best=$o;$bs=$s;}
    }
    $m['incident']=$bs>=3&&$best?(($best['incident']??null)?:$best['guid']):(aaZonderAdres($m,$bekend)?:$m['guid']);
    if($m['incident']!==$m['guid']&&aaAmbuZonderAdres($m)){
      $bron=aaAdresVan($m['incident'],$bekend);
      if($bron){$m['lat']=$bron['lat'];$m['lon']=$bron['lon'];$m['locatie']=$bron['locatie'];}
    }
    $bekend[]=$m; unset($m);
  }
}
function aaRij(array $r): array { $r['datum']=(int)$r['datum']; $r['eenheden']=aaParse($r['eenheden']??null); $r['lat']=$r['lat']===null?null:(float)$r['lat']; $r['lon']=$r['lon']===null?null:(float)$r['lon']; return $r; }
function aaRecenteVoorIncident(?int $tot=null): array {
  $q=aaDb()->prepare('SELECT guid, title, dienst, prioriteit, datum, locatie, lat, lon, stad, grip, opschaling, eenheden, incident FROM meldingen WHERE landelijk = 0 AND datum > ? ORDER BY datum DESC LIMIT 150');
  $q->execute([($tot??aaNow())-125*60000]); return array_map('aaRij',$q->fetchAll());
}
function aaIncidentHerstel(): int {
  $q=aaDb()->prepare('SELECT guid, title, dienst, prioriteit, datum, locatie, lat, lon, stad, grip, opschaling, eenheden, incident FROM meldingen WHERE landelijk = 0 AND datum > ? ORDER BY datum ASC LIMIT 400');
  $q->execute([aaNow()-6*3600000]); $alle=array_map('aaRij',$q->fetchAll());
  $upd=aaDb()->prepare('UPDATE meldingen SET incident = ? WHERE guid = ?');
  foreach($alle as &$m){
    if(($m['incident']??null)!==$m['guid'])continue;
    foreach($alle as $o)if($o['guid']!==$m['guid']&&($o['incident']??null)===$m['guid'])continue 2;
    if($m['dienst']!=='ambulance'||aaHasStreet($m))continue;
    $inc=aaZonderAdres($m,array_filter($alle,fn($o)=>!empty($o['incident'])));
    if($inc&&$inc!==$m['guid']){$m['incident']=$inc;$upd->execute([$inc,$m['guid']]);}
  } unset($m);
  $pos=aaDb()->prepare('UPDATE meldingen SET lat = ?, lon = ?, locatie = ? WHERE guid = ?');
  foreach($alle as &$m){
    if(!aaAmbuZonderAdres($m)||empty($m['incident']))continue;
    $g=$m['guid']; $soort=aaSoortAmbu($m);
    $bron=aaAdresVan($m['incident'],array_filter($alle,fn($o)=>$o['guid']!==$g&&aaMetAdres($o,$soort)));
    if(!$bron)continue;
    $m['lat']=$bron['lat'];$m['lon']=$bron['lon'];$m['locatie']=$bron['locatie'];
    $pos->execute([$bron['lat'],$bron['lon'],$bron['locatie'],$g]);
  } unset($m);
  $zonder=array_values(array_filter($alle,fn($r)=>empty($r['incident'])));
  if(!$zonder)return 0;
  aaKenToe($zonder,array_values(array_filter($alle,fn($r)=>!empty($r['incident']))));
  $u=aaDb()->prepare('UPDATE meldingen SET incident = ? WHERE guid = ? AND incident IS NULL');
  foreach($zonder as $m)$u->execute([$m['incident'],$m['guid']]);
  return count($zonder);
}

// ------------------------------------------------------------------ hm.js
const AA_MIDDEN=[52.2112,5.9699];
function aaPdok(string $url): ?array {
  $ch=curl_init($url);
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>8,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_HTTPHEADER=>['Accept: application/json','User-Agent: A-Alerts/2.0 (+https://a-alerts.nl)']]);
  $b=curl_exec($ch); $c=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  if($c!==200||!is_string($b))throw new RuntimeException('HTTP '.$c);
  $d=json_decode($b,true); return is_array($d)?$d:null;
}
/**
 * The hectometre post in the text: "A50 Re 123,4", "A1 Li hm 45.2", "A12 HRR 34,5" and "N304 - Otterloseweg 21,0" (the
 * form of the regional dispatch: road, dash, street name, post). The side (Re/Li, HRR/HRL) is kept for the label;
 * PDOK has one point per post for both carriageways, so the side does not move the point.
 */
function aaHmPaal(mixed $tekst): ?array {
  if(!preg_match('/(?<![\p{L}\d])([AN])\s?(\d{1,3})(?![\d,.])(?:\s*[-–]\s*[\p{L}][\p{L}\'.\- ]{1,40}?)?\s+(?:(Re|Li|R|L|HRR|HRL|HR[RL]?|rechts|links)\s+)?(?:hm\s*)?(\d{1,3})[,.](\d)(?![\d,.])/iu',(string)$tekst,$m))return null;
  $z=strtolower($m[3]??'');
  $zijde=in_array($z,['re','r','hrr','rechts'],true)?'Re':(in_array($z,['li','l','hrl','links'],true)?'Li':null);
  $weg=strtoupper($m[1]).$m[2]; $hm=(int)$m[4]*10+(int)$m[5];
  return ['weg'=>$weg,'hm'=>$hm,'zijde'=>$zijde,'tekst'=>$weg.($zijde?' '.$zijde:'').' hm '.intdiv($hm,10).','.($hm%10)];
}
function aaPunt(mixed $s): ?array { return preg_match('/POINT\((-?[\d.]+) (-?[\d.]+)\)/',(string)$s,$m)?[(float)$m[2],(float)$m[1]]:null; }
/**
 * The post itself, anywhere in the Netherlands (no radius around Apeldoorn or the region). PDOK gives one point per
 * road + hectometre for both carriageways, so the side (Re/Li) does not change the point. Choice:
 * 1. posts without a letter (the letters a–d are slip roads and parallel lanes): exactly one → that one;
 * 2. several (the same number on far-apart parts of a road): the one nearest to the place of the alert, but only when
 *    it is clearly nearest (less than half the distance of the next one);
 * 3. only letters: when they lie within 1 km of each other, the first one; otherwise by place as in 2.
 * Not unambiguous → no point (no guess).
 */
function aaKiesPaal(array $docs, mixed $stad=null): ?array {
  $p=[]; foreach($docs as $d){$pt=aaPunt($d['centroide_ll']??''); if(!$pt||$pt[0]<50.7||$pt[0]>53.7||$pt[1]<3.2||$pt[1]>7.3)continue; $p[]=['letter'=>$d['hectometerletter']??'','lat'=>$pt[0],'lon'=>$pt[1]];}
  if(!$p)return null;
  $zonder=array_values(array_filter($p,fn($x)=>$x['letter']===''));
  $kies=function(array $k)use($stad): ?array {
    if(count($k)===1)return $k[0];
    $c=$stad?aaWoonplaatsCentrum($stad):null; if(!$c)return null;
    usort($k,fn($a,$b)=>aaDistanceKm($a['lat'],$a['lon'],(float)$c['lat'],(float)$c['lon'])<=>aaDistanceKm($b['lat'],$b['lon'],(float)$c['lat'],(float)$c['lon']));
    $d0=aaDistanceKm($k[0]['lat'],$k[0]['lon'],(float)$c['lat'],(float)$c['lon']); $d1=aaDistanceKm($k[1]['lat'],$k[1]['lon'],(float)$c['lat'],(float)$c['lon']);
    return $d0<$d1/2?$k[0]:null;
  };
  if($zonder)$k=$kies($zonder);
  else{ $dicht=true; foreach($p as $x)if(aaDistanceKm($x['lat'],$x['lon'],$p[0]['lat'],$p[0]['lon'])>1){$dicht=false;break;} $k=$dicht?$p[0]:$kies($p); }
  return $k?[round($k['lat'],5),round($k['lon'],5)]:null;
}
function aaKvPunt(string $key): array|false|null { $v=aaKvGet($key); if($v===null||$v==='')return false; return $v==='-'?null:array_map('floatval',explode(',',$v)); }
function aaHmPunt(array $paal, mixed $stad=null): ?array {
  // hm2: since 22-11-2026 the whole country (hm: was 60 km around Apeldoorn, so a miss there may be a hit now).
  // The place is in the key because it can decide between two posts with the same number.
  $key='hm3:'.$paal['weg'].'|'.$paal['hm'].'|'.aaPlaatsKey($stad); $oud=aaKvPunt($key); if($oud!==false)return $oud;
  try{ $d=aaPdok('https://api.pdok.nl/bzk/locatieserver/search/v3_1/free?q='.$paal['weg'].'&fq=type:hectometerpaal&fq=wegnummer:'.$paal['weg'].'&fq=hectometernummer:'.$paal['hm'].'&rows=10&fl=weergavenaam,centroide_ll,hectometerletter');
    $p=aaKiesPaal($d['response']['docs']??[],$stad); }catch(Throwable){return null;}
  aaKvSet($key,$p?implode(',',$p):'-'); return $p;
}
function aaAlleenStraat(mixed $l): bool { $s=trim((string)($l??'')); return mb_strlen($s)>=4&&!preg_match('/\d/',$s); }
function aaKiesStraat(array $docs, string $straat, string $stad): ?array {
  $wil=mb_strtolower("$straat, $stad");
  foreach($docs as $d){ if(mb_strtolower((string)($d['weergavenaam']??''))!==$wil)continue; $pt=aaPunt($d['centroide_ll']??''); if(!$pt)continue;
    if(aaDistanceKm($pt[0],$pt[1],AA_MIDDEN[0],AA_MIDDEN[1])<=60)return [round($pt[0],5),round($pt[1],5)]; }
  return null;
}
function aaStraatPunt(mixed $locatie, mixed $stad): ?array {
  if(!aaAlleenStraat($locatie))return null;
  $straat=trim((string)$locatie); $plaats=trim((string)($stad?:'Apeldoorn'));
  $key='straat:'.mb_strtolower($straat).'|'.mb_strtolower($plaats); $oud=aaKvPunt($key); if($oud!==false)return $oud;
  try{ $d=aaPdok('https://api.pdok.nl/bzk/locatieserver/search/v3_1/free?q='.rawurlencode("$straat $plaats").'&fq=type:weg&rows=5&fl=weergavenaam,centroide_ll');
    $p=aaKiesStraat($d['response']['docs']??[],$straat,$plaats); }catch(Throwable){return null;}
  aaKvSet($key,$p?implode(',',$p):'-'); return $p;
}
function aaHmHerstel(int $max=5, int $uren=48, int $rijen=40): int {
  $q=aaDb()->prepare("SELECT guid, title, stad, lat, lon FROM meldingen WHERE landelijk = 0 AND datum > ? AND (title REGEXP 'A[0-9].*[0-9][,.][0-9]' OR title REGEXP 'N[0-9].*[0-9][,.][0-9]') ORDER BY datum DESC LIMIT ".(int)$rijen);
  $q->execute([aaNow()-$uren*3600000]); $n=0; $u=aaDb()->prepare('UPDATE meldingen SET lat = ?, lon = ? WHERE guid = ?');
  foreach($q->fetchAll() as $r){ if($n>=$max)break; $paal=aaHmPaal($r['title']); if(!$paal)continue; $p=aaHmPunt($paal,$r['stad']);
    if(!$p||((float)$r['lat']===$p[0]&&(float)$r['lon']===$p[1]))continue; $u->execute([$p[0],$p[1],$r['guid']]); $n++; }
  return $n;
}
/**
 * Count for the check: alerts of the last $dagen days with a hectometre post in the text, how many have any point,
 * and how many are on the point of that post (looked up at PDOK when not known yet, so "before" is a real measurement).
 */
function aaHmTelling(int $dagen): array {
  $q=aaDb()->prepare("SELECT title, stad, lat, lon FROM meldingen WHERE landelijk = 0 AND datum > ? AND (title REGEXP '[AN] ?[0-9]+.*[0-9][,.][0-9]')"); $q->execute([aaNow()-$dagen*86400000]);
  $met=0; $plek=0; $opPaal=0; $vindbaar=0;
  foreach($q->fetchAll() as $r){ $p=aaHmPaal($r['title']); if(!$p)continue; $met++; if($r['lat']!==null)$plek++;
    $pt=aaHmPunt($p,$r['stad']); if(!is_array($pt))continue; $vindbaar++;
    if($r['lat']!==null&&abs((float)$r['lat']-$pt[0])<1e-4&&abs((float)$r['lon']-$pt[1])<1e-4)$opPaal++; }
  return ['met_paal'=>$met,'met_plek'=>$plek,'paal_gevonden'=>$vindbaar,'op_paal'=>$opPaal];
}
/**
 * Once: the alerts of the last 30 days with a hectometre post get a place again (whole country since 22-11-2026),
 * measured before and after (kv hm_herstel_30d_v2). Called from the intake and from the cron bronnen, so it also runs
 * on a quiet night.
 */
function aaHmEenmalig(): void {
  if(aaKvGet('hm_herstel_30d_v2')!==null)return;
  try{ $voor=aaHmTelling(30); $n=aaHmHerstel(400,30*24,2000); $na=aaHmTelling(30);
    aaKvSet('hm_herstel_30d_v2',aaJson(['at'=>aaIso(aaNow()),'bijgewerkt'=>$n,'voor'=>$voor,'na'=>$na])); }catch(Throwable $e){ error_log('[aa hm30] '.$e->getMessage()); }
}
function aaStraatHerstel(int $max=6): int {
  $q=aaDb()->prepare("SELECT guid, title, locatie, stad, lat, lon FROM meldingen WHERE landelijk = 0 AND datum > ? AND locatie IS NOT NULL AND locatie != '' AND locatie NOT REGEXP '[0-9]' AND (vlaggen IS NULL OR vlaggen NOT LIKE '%kruising%') ORDER BY datum DESC LIMIT 30");
  $q->execute([aaNow()-6*3600000]); $n=0; $u=aaDb()->prepare('UPDATE meldingen SET lat = ?, lon = ? WHERE guid = ?');
  foreach($q->fetchAll() as $r){ if($n>=$max)break; if(aaHmPaal($r['title']))continue; $p=aaStraatPunt($r['locatie'],$r['stad']);
    if(!$p||((float)$r['lat']===$p[0]&&(float)$r['lon']===$p[1]))continue; $u->execute([$p[0],$p[1],$r['guid']]); $n++; }
  return $n;
}
function aaCategorieHerstel(): void {
  $q=aaDb()->prepare("SELECT guid, title, full_melding, dienst, prioriteit, categorie, locatie FROM meldingen WHERE landelijk = 0 AND datum > ? AND dienst != 'ambulance' ORDER BY datum DESC LIMIT 150");
  $q->execute([aaNow()-2*86400000]); $u=aaDb()->prepare('UPDATE meldingen SET categorie = ? WHERE guid = ?');
  foreach($q->fetchAll() as $r){ $n=aaCategorie($r['dienst'],$r['prioriteit'],(string)(($r['full_melding']??'')?:($r['title']??'')),$r['locatie']); if($n&&$n!==$r['categorie'])$u->execute([$n,$r['guid']]); }
}

// ------------------------------------------------------------------ posten.js
function aaHeeftAlias(string $tekst, string $alias): bool {
  $e=implode('[-\s]',array_map(fn($p)=>preg_quote($p,'/'),preg_split('/[-\s]/u',mb_strtolower($alias))));
  return preg_match('/(^|[^a-z])'.$e.'([^a-z]|$)/u',$tekst)===1;
}
function aaGenoemdePosten(array $m): array {
  $soort=['brandweer'=>'brandweer','ambulance'=>'ambulance','politie'=>'politie'][$m['dienst']??'']??null; if(!$soort)return [];
  $d=[]; foreach($m['eenheden']??[] as $u)$d[]=$u['naam']??''; foreach($m['voertuigen']??[] as $v)$d[]=is_array($v)?($v['label']??''):'';
  $d[]=($m['full_melding']??'')?:($m['title']??''); $tekst=mb_strtolower(implode(' | ',$d));
  return array_values(array_filter(aaData('kazernes'),function($k)use($soort,$tekst){ if(($k['soort']??'')!==$soort)return false; foreach($k['aliassen']??[] as $a)if(aaHeeftAlias($tekst,$a))return true; return false; }));
}
function aaEigenVanPost(array $m, array $post): array {
  $mijn=function($s)use($post){foreach($post['aliassen']??[] as $a)if(aaHeeftAlias(mb_strtolower((string)($s??'')),$a))return true;return false;};
  $v=[];foreach($m['voertuigen']??[] as $x)if(is_array($x)&&!empty($x['nrb'])&&$mijn($x['label']??''))$v[]=[$x['nrb'],(string)preg_replace('/^.*? - /','',(string)$x['label'],1)];
  $c=[];foreach($m['eenheden']??[] as $u)if(!empty($u['code'])&&$mijn($u['naam']??''))$c[]=[$u['code'],(string)preg_replace('/\s*\(.*\)\s*$/','',(string)$u['naam'])];
  return ['voertuigen'=>$v,'capcodes'=>$c];
}
function aaNoteerPosten(array $meldingen): int {
  $ins=aaDb()->prepare('INSERT IGNORE INTO post_inzet (post, incident, at) VALUES (?, ?, ?)'); $n=0; $info=[];
  foreach($meldingen as $m)foreach(aaGenoemdePosten($m) as $p){
    $ins->execute([$p['id'],($m['incident']??null)?:$m['guid'],(int)$m['datum']]); $n++;
    $e=aaEigenVanPost($m,$p); if($e['voertuigen']||$e['capcodes']){$info[$p['id']]['voertuigen']=array_merge($info[$p['id']]['voertuigen']??[],$e['voertuigen']);$info[$p['id']]['capcodes']=array_merge($info[$p['id']]['capcodes']??[],$e['capcodes']);}
  }
  foreach($info as $id=>$nieuw){
    $key='post_info:'.$id; $oud=aaParse(aaKvGet($key),null)?:['voertuigen'=>[],'capcodes'=>[]]; $anders=false;
    foreach($nieuw['voertuigen']??[] as [$nr,$l])if(($oud['voertuigen'][$nr]??null)!==$l){$oud['voertuigen'][$nr]=$l;$anders=true;}
    foreach($nieuw['capcodes']??[] as [$c,$nm])if(($oud['capcodes'][$c]??null)!==$nm){$oud['capcodes'][$c]=$nm;$anders=true;}
    if($anders)aaKvSet($key,aaJson(['voertuigen'=>(object)$oud['voertuigen'],'capcodes'=>(object)$oud['capcodes']]));
  }
  return $n;
}

// ------------------------------------------------------------------ index.js ingestParsed
function aaKnownGuids(array $guids): array {
  if(!$guids)return []; $q=aaDb()->prepare('SELECT guid FROM meldingen WHERE guid IN ('.implode(',',array_fill(0,count($guids),'?')).')'); $q->execute(array_values($guids));
  return array_flip($q->fetchAll(PDO::FETCH_COLUMN));
}
/** New alerts → stored, linked, placed. Returns the alerts that were actually added. */
function aaIngestParsed(array $parsed, int $budget=45): array {
  $known=aaKnownGuids(array_column($parsed,'guid'));
  $unique=[]; $cand=aaDb()->prepare('SELECT guid, datum, stad, dienst, full_melding, title, capcode FROM meldingen WHERE landelijk = 0 AND datum BETWEEN ? AND ? AND stad = ? AND dienst = ? ORDER BY datum DESC LIMIT 60');
  foreach($parsed as $m){
    if(isset($known[$m['guid']]))continue;
    $m['dedup_key']=aaDedupKey($m);
    $cand->execute([$m['datum']-120000,$m['datum']+120000,$m['stad'],$m['dienst']]);
    foreach($cand->fetchAll() as $o)if(aaSameDispatch($m,$o))continue 2;
    foreach($unique as $o)if(aaSameDispatch($m,$o))continue 2;
    $unique[]=$m;
  }
  $fresh=$unique;
  foreach($fresh as &$m){
    $paal=aaHmPaal($m['title']); $hp=$paal&&$budget-->20?aaHmPunt($paal,$m['stad']??null):null;
    if($hp){[$m['lat'],$m['lon']]=$hp;continue;}
    if(str_contains((string)($m['vlaggen']??''),'kruising')&&($m['lat']??null)!==null)continue;
    $sp=!empty($m['locatie'])&&$budget-->20?aaStraatPunt($m['locatie'],$m['stad']):null;
    if($sp){[$m['lat'],$m['lon']]=$sp;continue;}
    // Apple Maps geocoding of an address with a number: follows with the Apple module (MAPS keys in the private config).
  } unset($m);
  if($fresh){ try{ aaKenToe($fresh,array_values(array_filter(aaRecenteVoorIncident(),fn($r)=>!empty($r['incident'])))); }catch(Throwable){ foreach($fresh as &$m)$m['incident']??=$m['guid']; unset($m);} }
  $added=[]; foreach($fresh as $m)if(aaInsertMelding($m))$added[]=$m;
  if($added){ try{aaNoteerPosten($added);}catch(Throwable $e){error_log('[aa posten] '.$e->getMessage());} }
  // Pushes for new, recent alerts (oldest first), as the Worker; sent at once when PUSH_ACTIEF allows it.
  $recent=array_values(array_filter($added,fn($m)=>aaNow()-$m['datum']<15*60000)); usort($recent,fn($a,$b)=>$a['datum']<=>$b['datum']);
  if($recent&&in_array(setting('PUSH_ACTIEF'),['1','eigen'],true)&&is_file(__DIR__.'/push.php')){
    try{ require_once __DIR__.'/push.php'; foreach($recent as $m)aaQueueMelding($m); aaDrain(); }catch(Throwable $e){ error_log('[aa push] '.$e->getMessage()); }
  }
  $last=(int)(aaKvGet('aa_herstel_at')??0);
  if($added||aaNow()-$last>15*60000){
    aaKvSet('aa_herstel_at',(string)aaNow());
    aaHmEenmalig();
    foreach(['aaHmHerstel','aaStraatHerstel','aaCategorieHerstel','aaIncidentHerstel'] as $f){try{$f();}catch(Throwable $e){error_log('[aa '.$f.'] '.$e->getMessage());}}
  }
  return $added;
}
