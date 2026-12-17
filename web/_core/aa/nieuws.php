<?php
declare(strict_types=1);
/** News (nieuws.js): list, article with timeline, photos. The intake of each news source follows in its own module. */
require_once __DIR__.'/base.php';

const AA_NIEUWS_SOORTEN=['politie','weer','liveblog','regionaal','stookwijzer'];
const AA_LIVE_BRONNEN=['burgernet','amber','vermistkind','nlalert','vnog'];
const AA_IMG='https://a-alerts.nl/assets/img/nieuws/';
const AA_IMG_V='?v=6';
const AA_SITE='https://a-alerts.nl/nieuws/';
const AA_STOCK_CATEGORIEEN=['algemeen','verkeer','inbraak','getuigen','drugs','brand','vermist'];
const AA_WEER_ICONEN=['fog','wind','thunderstorm','rain','snow','ice','heat','cold','waterspout','warning'];
const AA_FOTOS_112=[
  'brand'=>['js-brand-1','112-brand-4','112-brand-1','112-brand-2','112-brand-3'],
  'ambulance'=>['js-ambulance-1','js-ambulance-2','112-ambulance-4','112-ambulance-1','112-ambulance-2','112-ambulance-3','112-ambulance-5'],
  'traumaheli'=>['js-traumaheli-1','js-traumaheli-2','112-traumaheli-1'],
  'verkeer'=>['js-ambulance-2','politie-motor-2','112-ambulance-5','politie-verkeer','112-ambulance-2'],
  'politie'=>['js-politie-1','js-politieheli-1','politie-auto','politie-motor-1','politie-algemeen','politie-getuigen','politie-drugs'],
  'algemeen'=>['js-ambulance-1','js-brand-1','js-traumaheli-2','politie-auto','112-ambulance-4','112-brand-4']];
const AA_POLITIE_FOTOS=[
  'algemeen'=>['js-politie-1','politie-algemeen','js-politieheli-1','politie-auto','politie-motor-1'],'verkeer'=>['politie-verkeer','politie-motor-2','js-ambulance-2'],
  'brand'=>['politie-brand','js-brand-1','112-brand-4'],'inbraak'=>['politie-inbraak','politie-auto'],'getuigen'=>['politie-getuigen','js-politie-1','politie-motor-1'],
  'drugs'=>['politie-drugs','politie-auto'],'vermist'=>['js-politieheli-1','politie-vermist','politie-algemeen']];
const AA_NIEUWS_LIST_SQL="SELECT n.*, (SELECT MAX(at) FROM nieuws_updates u WHERE u.nieuws_id = n.id) AS laatste_update,
  EXISTS (SELECT 1 FROM nieuws_liveblog lb WHERE lb.id = n.id) AS is_liveblog,
  (SELECT foto FROM nieuws_stockfoto sf WHERE sf.id = n.id) AS stock_foto,
  (SELECT COUNT(*) FROM nieuws_updates u WHERE u.nieuws_id = n.id) AS n_updates FROM nieuws n";

/** JS parseInt(String(id).slice(2, 10), 16) || 0 */
function aaParseHexPrefix(string $s): int { return preg_match('/^[0-9a-f]+/i',$s,$m)?(int)hexdec($m[0]):0; }
function aaKiesOpId(array $lijst, mixed $id): string { return $lijst[aaParseHexPrefix(substr((string)$id,2,8))%count($lijst)]; }
function aaFoto112(array $row): string { $f=aaOr($row['stock_foto']??null)??aaKiesOpId(AA_FOTOS_112[$row['categorie']??'']??AA_FOTOS_112['algemeen'],$row['id']); return AA_IMG.$f.'.webp'.AA_IMG_V; }
function aaStockFotos(): array { $o=[]; foreach(aaDb()->query("SELECT `key`, value FROM kv WHERE `key` LIKE 'nieuws_stock:%'") as $r)$o[substr($r['key'],13)]=$r['value']; return $o; }
const AA_REGIO_BRON=['112nieuws'=>'112 Nieuws','gld'=>'Omroep Gelderland','stentor'=>'De Stentor'];
/** Photo from the source's own feed (112 Nieuws, Omroep Gelderland); null for everything else. */
function aaBronFoto(array $row): ?string {
  if(($row['soort']??'')!=='regionaal')return null;
  $d=is_array($row['_data']??null)?$row['_data']:aaParse($row['data']??null,[]);
  $u=is_array($d)?aaOr($d['afbeelding']??null):null;
  return is_string($u)&&str_starts_with($u,'https://')?$u:null;
}
/**
 * New fields (2.1.1), next to afbeelding and foto_bron, which stay exactly as they were: the original photo of the article
 * itself, else null. 112 Nieuws: the photo from their feed (data.afbeelding); politie.nl: afbeelding.url of the API
 * (data.bron_foto, from the next intake on). bron_foto_credit: the photographer or agency when the source names one.
 */
function aaBronFotoVelden(array $row): array {
  $d=is_array($row['_data']??null)?$row['_data']:aaParse($row['data']??null,[]); if(!is_array($d))$d=[];
  $foto=null; $credit=null;
  if(($row['soort']??'')==='regionaal'){ $foto=aaBronFoto($row); $credit=$foto!==null?aaOr($d['foto_credit']??null):null; }
  elseif(($row['soort']??'')==='politie'){ $u=$d['bron_foto']??null; $foto=is_string($u)&&preg_match('~^https://~i',$u)?$u:null; }
  return ['bron_foto'=>$foto,'bron_foto_credit'=>is_string($credit)?$credit:null];
}
function aaAfbeeldingVoor(array $row, string $origin, array $stock): string {
  if(!empty($row['foto']))return $origin.'/v1/nieuws/foto/'.$row['foto'];
  if($f=aaBronFoto($row))return $f;
  $live=!empty($row['is_liveblog']);
  if($row['soort']==='politie'){
    $cat=in_array($row['categorie'],AA_STOCK_CATEGORIEEN,true)?$row['categorie']:'algemeen';
    $eigen=$stock[$cat]??($stock['algemeen']??null);
    return $eigen?$origin.'/v1/nieuws/foto/'.$eigen:AA_IMG.(aaOr($row['stock_foto']??null)??aaKiesOpId(AA_POLITIE_FOTOS[$cat]??AA_POLITIE_FOTOS['algemeen'],$row['id'])).'.webp'.AA_IMG_V;
  }
  if($row['soort']==='weer'){
    $code=$row['status']==='afgerond'||$row['niveau']==='green'?'green':(in_array($row['niveau'],['yellow','orange','red'],true)?$row['niveau']:'yellow');
    return AA_IMG.'knmi-'.$code.'-'.(in_array($row['categorie'],AA_WEER_ICONEN,true)?$row['categorie']:'warning').($live?'-live':'').'.webp'.AA_IMG_V;
  }
  if($row['soort']==='regionaal')return aaFoto112($row);
  if($row['status']==='afgerond'&&in_array($row['bron'],AA_LIVE_BRONNEN,true))return AA_IMG.$row['bron'].'-afgerond.webp'.AA_IMG_V;
  return AA_IMG.$row['bron'].($live?'-live':'').'.webp'.AA_IMG_V;
}
function aaSamenvatting(array $row, string $origin, array $stock, bool $beheer=false): array {
  $at=(int)$row['at'];
  $o=['id'=>$row['id'],'soort'=>$row['soort'],'bron'=>$row['bron'],'titel'=>$row['titel'],'intro'=>aaOr($row['intro']??null),'plaats'=>aaOr($row['plaats']??null),
    'at'=>aaIso($at),'bijgewerkt'=>aaIso(max((int)($row['laatste_update']??0),$at)),
    'start'=>$row['soort']==='liveblog'?aaOr($row['start']??null,aaIso($at)):null,
    'status'=>aaOr($row['status']??null),'niveau'=>aaOr($row['niveau']??null),'categorie'=>aaOr($row['categorie']??null),
    'afbeelding'=>aaAfbeeldingVoor($row,$origin,$stock),'link'=>AA_SITE.$row['id'].'/','bron_url'=>aaOr($row['url']??null),
    'waarschuwing'=>$row['soort']==='politie'||$row['soort']==='regionaal'?null:$row['ref'],'aantal'=>$row['aantal']??null,'liveblog'=>(bool)($row['is_liveblog']??false),
    'foto_bron'=>empty($row['foto'])&&aaBronFoto($row)?(AA_REGIO_BRON[$row['bron']]??null):null,
    // Regional news opens the source's own article directly (in the app's web view).
    'extern'=>$row['soort']==='regionaal'&&!empty($row['url']),'bron_naam'=>AA_REGIO_BRON[$row['bron']]??null]+aaBronFotoVelden($row);
  if($beheer)$o['hidden']=(bool)(int)$row['hidden'];
  return $o;
}
/**
 * How long news is shown (apps, website, share pages), counted from the last update; the beheer still sees everything.
 * All news (police, 112 Nieuws, liveblogs, weather) stays 30 days.
 * Housekeeping keeps items 90 days (aaBronnenHousekeeping), so nothing is removed before it stops being shown.
 * The nationwide police news in the KV (landelijk.php, only for devices with nationwide access) is shown 30 days too.
 */
const AA_NIEUWS_DAGEN=7;
const AA_NIEUWS_DAGEN_LANG=30;
const AA_NIEUWS_DAGEN_LAND=30;
const AA_NIEUWS_SOORTEN_LANG=['politie','regionaal'];
/** Days an item of this soort is shown. */
function aaNieuwsDagen(mixed $soort=null, bool $liveblog=false): int { return AA_NIEUWS_DAGEN_LANG; }
function aaListNieuws(string $origin, mixed $soort=null, mixed $limit=null, mixed $before=null, bool $beheer=false): array {
  $lim=min(max((int)(is_numeric($limit)?$limit:0)?:40,1),100);
  $where=[$beheer?'1=1':'n.hidden = 0']; $args=[];
  if($soort==='liveblog'&&!$beheer)$where[]='EXISTS (SELECT 1 FROM nieuws_liveblog lb WHERE lb.id = n.id)';
  elseif(in_array($soort,AA_NIEUWS_SOORTEN,true)){$where[]='n.soort = ?';$args[]=$soort;}
  // Stookwijzer items (own soort since 17-12-2026, not KNMI weather) only on request: the apps show the Stookwijzer card in Actueel themselves.
  if($soort!=='stookwijzer'&&!$beheer)$where[]="n.soort <> 'stookwijzer'";
  $sort='GREATEST(n.at, COALESCE((SELECT MAX(at) FROM nieuws_updates u WHERE u.nieuws_id = n.id), 0))';
  // Only recent news, counted from the last update (so a liveblog that is still being added to stays): 30 days for every soort.
  if(!$beheer){ $where[]="$sort >= ?"; $args[]=aaNow()-AA_NIEUWS_DAGEN_LANG*86400000; }
  if($before!==null&&$before!==''){$where[]="$sort < ?";$args[]=aaMs($before)??0;}
  $q=aaDb()->prepare(AA_NIEUWS_LIST_SQL.' WHERE '.implode(' AND ',$where)." ORDER BY $sort DESC, n.created_at DESC LIMIT $lim"); $q->execute($args);
  $stock=aaStockFotos(); $out=[];
  foreach($q->fetchAll() as $r){ $d=aaParse($r['data'],[]); if(!is_array($d))$d=[];
    $r['aantal']=$r['soort']==='liveblog'?count($d['berichten']??[])+(int)$r['n_updates']:(int)$r['n_updates'];
    $r['start']=aaOr($d['start']??null); $r['_data']=$d; $out[]=aaSamenvatting($r,$origin,$stock,$beheer); }
  return $beheer?$out:aaNieuwsSamenvoegen($out);
}

/**
 * Regional news about the same incident from several sources (112 Nieuws, De Stentor, Omroep Gelderland) becomes one item:
 * the source with the highest priority leads, the others go into "ook" (title, source, link), so the apps show "Ook bij …".
 * Same incident = same place, and the same kind of incident within 3 hours, or within 8 hours the same street or enough of the same words.
 */
const AA_REGIO_VOORRANG=['112nieuws'=>0,'stentor'=>1,'gld'=>2];
function aaNieuwsWoorden(array $x): array {
  static $stop=['deze','door','voor','naar','zijn','werd','worden','wordt','heeft','hebben','meer','maar','over','onder','tegen','tussen','omdat','nadat','waar','waarbij','toen',
    'zondag','maandag','dinsdag','woensdag','donderdag','vrijdag','zaterdag','ochtend','middag','avond','nacht','einde','gekomen','actie','meldt','volgens','inmiddels','nog','niet',
    'apeldoorn','gemeente','twee','drie','vier','mensen','persoon','personen','bewoner','bewoners','ter','plaatse','sprake'];
  $t=mb_strtolower(($x['titel']??'').' '.($x['intro']??''));
  preg_match_all('/[\p{L}]{4,}/u',$t,$m);
  return array_values(array_unique(array_diff($m[0],$stop)));
}
function aaNieuwsZelfde(array $a, array $b): bool {
  if(($a['plaats']??'')!==($b['plaats']??''))return false;
  if(abs(strtotime((string)$a['at'])-strtotime((string)$b['at']))>8*3600)return false;
  // Same kind of incident (fire, traffic, ...) in the same place within 3 hours: almost always the same one.
  $cat=$a['categorie']??'algemeen';
  if($cat!=='algemeen'&&$cat===($b['categorie']??'')&&abs(strtotime((string)$a['at'])-strtotime((string)$b['at']))<=3*3600)return true;
  $wa=aaNieuwsWoorden($a); $wb=aaNieuwsWoorden($b);
  $straat='/(straat|weg|laan|plein|singel|dreef|kade|pad|steeg|park|hof|allee|veld|dijk)$/u';
  foreach(array_intersect($wa,$wb) as $w)if(mb_strlen($w)>=7&&preg_match($straat,$w))return true;
  if(!$wa||!$wb)return false;
  $sim=count(array_intersect($wa,$wb))/count(array_unique(array_merge($wa,$wb)));
  return $sim>=0.22||($sim>=0.12&&($a['categorie']??'')===($b['categorie']??'')&&($a['categorie']??'algemeen')!=='algemeen');
}
function aaNieuwsSamenvoegen(array $lijst): array {
  $uit=[];
  foreach($lijst as $x){
    if(($x['soort']??'')!=='regionaal'){ $uit[]=$x; continue; }
    $hit=null;
    foreach($uit as $i=>$g){ if(($g['soort']??'')!=='regionaal')continue;
      foreach(array_merge([$g],$g['_leden']??[]) as $lid)if(aaNieuwsZelfde($lid,$x)){$hit=$i;break 2;} }
    if($hit===null){ $x['_leden']=[]; $uit[]=$x; continue; }
    $g=$uit[$hit];
    if((AA_REGIO_VOORRANG[$x['bron']]??9)<(AA_REGIO_VOORRANG[$g['bron']]??9)){ $x['_leden']=array_merge($g['_leden'],[array_diff_key($g,['_leden'=>1])]); $uit[$hit]=$x; }
    else $uit[$hit]['_leden'][]=$x;
  }
  foreach($uit as &$g){
    if(!array_key_exists('_leden',$g))continue;
    $g['ook']=array_map(fn($l)=>['id'=>$l['id'],'bron'=>$l['bron'],'bron_naam'=>$l['bron_naam']??null,'titel'=>$l['titel'],'bron_url'=>$l['bron_url']??null,'at'=>$l['at']],$g['_leden']);
    unset($g['_leden']);
  }
  return $uit;
}
function aaGetNieuws(string $origin, string $id, bool $beheer=false): ?array {
  $q=aaDb()->prepare(AA_NIEUWS_LIST_SQL.' WHERE n.id = ?'); $q->execute([$id]); $row=$q->fetch();
  if(!$row||((int)$row['hidden']&&!$beheer))return null;
  if(!$beheer){ $q=aaDb()->prepare('SELECT MAX(at) FROM nieuws_updates WHERE nieuws_id = ?'); $q->execute([$id]);
    if(max((int)$row['at'],(int)$q->fetchColumn())<aaNow()-aaNieuwsDagen($row['soort']??null,(bool)($row['is_liveblog']??false))*86400000)return null; }
  $d=aaParse($row['data'],[]); if(!is_array($d))$d=[];
  $u=aaDb()->prepare('SELECT * FROM nieuws_updates WHERE nieuws_id = ? ORDER BY at DESC'); $u->execute([$id]);
  $eigen=array_map(fn($x)=>['id'=>(int)$x['id'],'at'=>aaIso((int)$x['at']),'soort'=>'aanvulling','door'=>'a-alerts','titel'=>aaOr($x['titel']??null),'tekst'=>(string)($x['tekst']??''),
    'foto'=>$x['foto']?$origin.'/v1/nieuws/foto/'.$x['foto']:null,'url'=>aaOr($x['url']??null)],$u->fetchAll());
  $officieel=array_map(fn($b)=>['id'=>null,'at'=>$b['at']??null,'soort'=>$b['soort']??null,'door'=>aaOr($b['door']??null,$row['bron']),'titel'=>null,'tekst'=>$b['tekst']??null,'plaats'=>aaOr($b['plaats']??null),'foto'=>null,'url'=>null],$d['berichten']??[]);
  $tijdlijn=array_merge($eigen,$officieel);
  // JS Array.sort is stable: equal times keep their order (own additions first).
  $idx=array_keys($tijdlijn); usort($idx,fn($a,$b)=>((aaMs($tijdlijn[$b]['at'])??0)<=>(aaMs($tijdlijn[$a]['at'])??0))?:($a<=>$b));
  $tijdlijn=array_map(fn($i)=>$tijdlijn[$i],$idx);
  $laatste=(int)$row['at']; foreach($tijdlijn as $t)$laatste=max($laatste,aaMs($t['at'])??0);
  $row['aantal']=count($tijdlijn); $row['laatste_update']=$laatste; $row['start']=aaOr($d['start']??null); $row['_data']=$d;
  $bron=$row['soort']==='regionaal'?(AA_REGIO_BRON[$row['bron']]??'112 Nieuws'):($row['soort']==='politie'?'politie.nl':($row['soort']==='stookwijzer'||($row['bron']??'')==='stookwijzer'?'RIVM Stookwijzer':($row['soort']==='weer'?'KNMI':($row['bron']==='burgernet'?'Burgernet':($row['bron']==='vnog'?'VNOG':'Politie (AMBER Alert)')))));
  return array_merge(aaSamenvatting($row,$origin,aaStockFotos(),$beheer),['alineas'=>$d['alineas']??[],'plaatsen'=>aaOr($d['plaatsen']??null),'tijdlijn'=>$tijdlijn,'weer'=>aaOr($d['weer']??null),'bron_naam'=>$bron]);
}
function aaFotoResponse(string $id): never {
  $q=aaDb()->prepare('SELECT mime, data FROM nieuws_fotos WHERE id = ?'); $q->execute([$id]); $r=$q->fetch();
  if(!preg_match('/^[0-9a-f]{32}$/',$id)||!$r){http_response_code(404);header('Content-Type: text/plain;charset=UTF-8');echo 'Niet gevonden';exit;}
  header('Content-Type: '.$r['mime']); header('Cache-Control: public, max-age=31536000, immutable'); header('Access-Control-Allow-Origin: *');
  echo $r['data']; exit;
}
