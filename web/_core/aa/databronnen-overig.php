<?php
declare(strict_types=1);
/**
 * A-Alerts 2.1.1 databronnen, the rest: public locations of the emergency services, regions with CBS codes, the 25 safety
 * regions, the timeline of an incident, CSV/XLSX imports (NIPV, ambulance care), the status components and the beheer actions.
 */
require_once __DIR__.'/databronnen.php';
require_once __DIR__.'/databronnen-berichten.php';

// ------------------------------------------------------------------ locations

const AA_DB_LOC_TYPES=['politie'=>'Politiebureaus','brandweer'=>'Brandweerkazernes','ambulance'=>'Ambulanceposten','mmt'=>'MMT-standplaatsen','overig'=>'Overige locaties'];
function aaDbLocatieRij(array $x, int $nu): array {
  $plek=aaDbGemeenteBij($x['lat']??null,$x['lon']??null);
  return $x+['gemeente_code'=>$plek['code']??null,'gemeente'=>$plek['naam']??null,'regio'=>$plek['veiligheidsregio']??null,'bijgewerkt'=>$nu,'actief'=>1];
}
/** Writes the locations of one source; the ones that are gone become inactive. Returns counts. */
function aaDbLocatiesSchrijf(string $bron, array $rijen): array {
  $nu=aaNow(); $n=0; $g=0; $ids=[];
  $oud=[]; foreach(aaDbRows('SELECT id, naam, lat, lon, adres, openingstijden, afbeelding, actief FROM hulpdienst_locatie WHERE bron = ?',[$bron]) as $r)$oud[$r['id']]=$r;
  foreach($rijen as $x){ $x=aaDbLocatieRij($x+['bron'=>$bron],$nu); $ids[$x['id']]=true; $o=$oud[$x['id']]??null;
    if($o&&$o['naam']===$x['naam']&&(string)$o['adres']===(string)($x['adres']??'')&&abs((float)$o['lat']-(float)$x['lat'])<1e-6&&abs((float)$o['lon']-(float)$x['lon'])<1e-6&&(string)$o['openingstijden']===(string)($x['openingstijden']??'')&&(string)$o['afbeelding']===(string)($x['afbeelding']??'')&&(int)$o['actief']===1)continue;
    aaDbUpsert('hulpdienst_locatie',$x,['id']); $o?$g++:$n++; }
  foreach($oud as $id=>$o)if(!isset($ids[$id])&&(int)$o['actief']===1){ aaDb()->prepare('UPDATE hulpdienst_locatie SET actief = 0, bijgewerkt = ? WHERE id = ?')->execute([$nu,$id]); $g++; }
  return ['nieuw'=>$n,'gewijzigd'=>$g,'totaal'=>count($rijen)];
}
/** Police stations from the politie API (all pages of /v4/politiebureaus/all). */
function aaDbSyncBureaus(array $b): array {
  $rijen=[];
  for($off=0;$off<2000;$off+=100){
    $d=aaDbJson('politie_bureaus','https://api.politie.nl/v4/politiebureaus/all?language=nl&offset='.$off,40);
    foreach(is_array($d['politiebureaus']??null)?$d['politiebureaus']:[] as $p){ $loc=$p['locaties'][0]??null; if(!is_numeric($loc['latitude']??null)||empty($p['naam']))continue;
      $ad=is_array($p['bezoekadres']??null)?$p['bezoekadres']:[]; $foto=aaDbGrootsteFoto((string)($p['afbeelding']['url']??''));
      $rijen[]=['id'=>'politie-'.substr((string)($p['uid']??sha1((string)$p['naam'])),0,36),'type'=>'politie','naam'=>trim((string)$p['naam']),'adres'=>trim((string)($ad['postadres']??''))?:null,
        'postcode'=>trim((string)($ad['postcode']??''))?:null,'plaats'=>trim((string)($ad['plaats']??''))?:null,'lat'=>round((float)$loc['latitude'],6),'lon'=>round((float)$loc['longitude'],6),
        'openingstijden'=>aaDbTekst((string)($p['openingstijden']??''),1000)?:null,'info'=>aaDbTekst((string)($p['extrainformatie']??''),1000)?:null,'telefoon'=>trim((string)($p['telefoonnummer']??''))?:null,
        'url'=>str_replace('https://api.politie.nl/','https://www.politie.nl/',(string)($p['url']??''))?:null,'afbeelding'=>$foto,'bron_id'=>(string)($p['uid']??'')]; }
    if(!empty($d['iterator']['last'])||empty($d['politiebureaus']))break;
  }
  if(!$rijen)throw new RuntimeException('Geen politiebureaus ontvangen');
  return aaDbLocatiesSchrijf('politie_bureaus',$rijen);
}
/** Fire stations and ambulance posts of the map layer Posten (OpenStreetMap, lagen.php) and the MMT bases (Lifeliners). */
function aaDbSyncOsm(array $b): array {
  $rijen=[];
  foreach(['brandweer'=>'brandweer','ambulance'=>'ambulance','knrm'=>'overig'] as $soort=>$type){
    $l=aaParse(aaKvGet('lagen_posten:'.$soort),[])?:[];
    foreach($l as $p)if(isset($p['lat'],$p['lon'],$p['id']))$rijen[]=['id'=>'osm-'.$type.'-'.preg_replace('/[^\w-]/','',(string)$p['id']),'type'=>$type,'naam'=>(string)($p['naam']??AA_DB_LOC_TYPES[$type]),
      'plaats'=>$p['plaats']??null,'lat'=>(float)$p['lat'],'lon'=>(float)$p['lon'],'bron_id'=>(string)$p['id'],'info'=>$soort==='knrm'?'KNRM-reddingstation':null];
  }
  foreach(aaData('locaties')['bases']??[] as $x){ $mmt=(bool)array_filter($x['heli']??[],fn($h)=>str_starts_with($h,'lifeliner'));
    if(!$mmt&&empty($x['heli']))continue;
    $rijen[]=['id'=>'mmt-'.$x['id'],'type'=>$mmt?'mmt':'overig','naam'=>(string)$x['naam'],'lat'=>(float)$x['lat'],'lon'=>(float)$x['lon'],'bron_id'=>$x['id'],
      'info'=>$mmt?'Standplaats van het Mobiel Medisch Team (traumahelikopter)':'Helikopterbasis'];
  }
  if(!$rijen)throw new RuntimeException('Nog geen posten-data (kaartlaag Posten)');
  return aaDbLocatiesSchrijf('osm_posten',$rijen);
}
function aaDbLocatieApi(array $r): array {
  $bron=aaDbRegister()[$r['bron']]??null;
  return ['id'=>$r['id'],'type'=>$r['type'],'naam'=>$r['naam'],'adres'=>$r['adres'],'postcode'=>$r['postcode'],'plaats'=>$r['plaats'],'gemeente'=>$r['gemeente'],'gemeente_code'=>$r['gemeente_code'],
    'veiligheidsregio'=>$r['regio'],'lat'=>$r['lat']===null?null:(float)$r['lat'],'lon'=>$r['lon']===null?null:(float)$r['lon'],'openingstijden'=>$r['openingstijden'],'info'=>$r['info'],
    'telefoon'=>$r['telefoon'],'url'=>$r['url'],'afbeelding'=>$r['afbeelding'],'afbeeldingen'=>$r['afbeelding']?[$r['afbeelding']]:[],'bron'=>$bron['naam']??$r['bron'],
    'bronvermelding'=>$bron['bronvermelding']??null,'licentie'=>$bron['licentie']??null];
}
/** StatBlock with the locations of some types in an area (key figures per type, distribution per region, map, list). */
function aaDbLocatiesBlok(array $types, array $geo, string $tab, ?array $p=null): array {
  $b=aaDbBron('politie_bureaus'); $blok=aaStatBlock($b,$tab,$geo,['type'=>'aangepast','van'=>null,'tot'=>null,'label'=>'Actueel']);
  $blok['bron']=['id'=>'hulpdienstlocaties','naam'=>'Hulpdienstlocaties','url'=>'https://a-alerts.nl/','licentie'=>'CC0 (politie.nl) en ODbL (OpenStreetMap)','bronvermelding'=>'Bron: politie.nl, © OpenStreetMap-bijdragers'];
  $blok['filters']=['geo:land','geo:veiligheidsregio','geo:gemeente','categorie:type'];
  $w=['actief = 1','type IN ('.implode(',',array_fill(0,count($types),'?')).')']; $a=$types;
  if($geo['niveau']==='veiligheidsregio'||$geo['niveau']==='ambulanceregio'){ $w[]='regio = ?'; $a[]='VR'.substr($geo['code'],-2); }
  elseif($geo['niveau']!=='land'){ $gm=aaDbGemeentenIn($geo['code']); if($gm){ $w[]='gemeente_code IN ('.implode(',',array_fill(0,count($gm),'?')).')'; array_push($a,...$gm); } }
  $rs=aaDbRows('SELECT * FROM hulpdienst_locatie WHERE '.implode(' AND ',$w).' ORDER BY type, naam',$a);
  if(!$rs&&!aaDbOne('SELECT 1 FROM hulpdienst_locatie LIMIT 1'))return aaStatNietBeschikbaar($blok,'De locaties worden nog voor het eerst opgehaald.');
  $kl=['politie'=>'politie','brandweer'=>'brandweer','ambulance'=>'ambulance','mmt'=>'heli','overig'=>'overig'];
  foreach($types as $t){ $n=count(array_filter($rs,fn($r)=>$r['type']===$t)); $blok['kerncijfers'][]=aaStatKern('aantal_'.$t,AA_DB_LOC_TYPES[$t]??$t,$n,'aantal',$kl[$t]??'overig'); }
  $perVr=[]; foreach($rs as $r){ $v=$r['regio']?(AA_DB_VR_NAMEN[(int)substr($r['regio'],2)]??$r['regio']):'Onbekend'; $perVr[$v]=($perVr[$v]??0)+1; } arsort($perVr);
  $blok['verdelingen']=[['id'=>'veiligheidsregio','label'=>'Per veiligheidsregio','type'=>'hbar','items'=>array_map(fn($k,$v)=>['id'=>$k,'label'=>$k,'waarde'=>$v,'aandeel'=>count($rs)?round($v/count($rs)*100,1):null],array_keys($perVr),$perVr)]];
  $blok['kaart']=['type'=>'FeatureCollection','features'=>array_map(fn($r)=>['type'=>'Feature','geometry'=>['type'=>'Point','coordinates'=>[(float)$r['lon'],(float)$r['lat']]],
    'properties'=>['id'=>$r['id'],'type'=>$r['type'],'naam'=>$r['naam'],'kleur'=>$kl[$r['type']]??'overig']],array_values(array_filter($rs,fn($r)=>$r['lat']!==null)))];
  $p??=['pagina'=>1,'per_pagina'=>100]; $blok['items']=array_map('aaDbLocatieApi',array_slice($rs,($p['pagina']-1)*$p['per_pagina'],$p['per_pagina']));
  $blok['meta']['totaal']=count($rs); $blok['meta']['pagina']=$p['pagina']; $blok['meta']['per_pagina']=$p['per_pagina'];
  $last=aaDbOne('SELECT MAX(bijgewerkt) FROM hulpdienst_locatie'); $blok['gesynchroniseerd']=$last?aaIso((int)$last):null;
  return $blok;
}
/** GET /v1/emergency-services/locations?type=&geo=&tab= */
function aaDbLocatiesAntwoord(array $q): array {
  $p=aaStatParams($q); $landelijk=aaDbLandelijk();
  $type=(string)($q['type']??''); $tab=array_key_exists($p['tab'],AA_DB_TABS['locaties'])?$p['tab']:'overzicht';
  $types=isset(AA_DB_LOC_TYPES[$type])?[$type]:(in_array($tab,['politie','brandweer','ambulance','mmt'],true)?[$tab]:array_keys(AA_DB_LOC_TYPES));
  $geo=aaDbGeo($p['geo']?:($landelijk?'NL01':AA_DB_WERKGEBIED_VR))??aaDbGeo(AA_DB_WERKGEBIED_VR);
  if(!aaDbGeoToegestaan($geo['code'],$landelijk)){ $b=aaDbLocatiesBlok($types,aaDbGeo(AA_DB_WERKGEBIED_VR),$tab,$p); return aaStatNietBeschikbaar(array_merge($b,['items'=>[],'kaart'=>null,'geo'=>$geo]),'Geen toegang tot dit gebied.'); }
  return aaDbLocatiesBlok($types,$geo,$tab,$p);
}

// ------------------------------------------------------------------ regions

/** GET /v1/regions?niveau=&parent=&q= : [{code, naam, niveau, parent, lat, lon}] with CBS codes; only what this device may see. */
function aaDbRegiosLijst(array $q): array {
  $niveau=(string)($q['niveau']??'gemeente'); $parent=strtoupper(trim((string)($q['parent']??''))); $zoek=aaDbSleutel((string)($q['q']??'')); $landelijk=aaDbLandelijk();
  $R=aaDbRegios(); $o=[];
  $add=function(string $code,string $naam,string $niv,?string $par,$lat,$lon,array $extra=[])use(&$o){ $o[]=['code'=>$code,'naam'=>$naam,'niveau'=>$niv,'parent'=>$par,'lat'=>$lat,'lon'=>$lon]+$extra; };
  switch($niveau){
    case 'land': $add('NL01','Nederland','land',null,52.2,5.3); break;
    case 'provincie': foreach($R['provincies'] as $x)$add($x['code'],$x['naam'],'provincie','NL01',$x['lat'],$x['lon'],['inwoners'=>$x['inwoners']]); break;
    case 'veiligheidsregio': foreach($R['veiligheidsregios'] as $x)$add($x['code'],$x['naam'],'veiligheidsregio','NL01',$x['lat'],$x['lon'],['nr'=>(int)substr($x['code'],2),'inwoners'=>$x['inwoners']]); break;
    case 'ambulanceregio': foreach($R['veiligheidsregios'] as $x)$add('RAV'.substr($x['code'],2),'Ambulanceregio '.$x['naam'],'ambulanceregio','NL01',$x['lat'],$x['lon'],['veiligheidsregio'=>$x['code']]); break;
    case 'eenheid': foreach($R['eenheden'] as $x)$add($x['code'],$x['naam'],'eenheid','NL01',$x['lat'],$x['lon']); break;
    case 'gemeente': $in=$parent!==''?array_flip(aaDbGemeentenIn($parent)):null;
      foreach($R['gemeenten'] as $g)if($in===null||isset($in[$g['code']]))$add($g['code'],$g['naam'],'gemeente',$g['veiligheidsregio'],$g['lat'],$g['lon'],['provincie'=>$g['provincie'],'veiligheidsregio'=>$g['veiligheidsregio'],'eenheid'=>$g['eenheid'],'inwoners'=>$g['inwoners']]); break;
    case 'wijk': case 'buurt':
      if(!preg_match($niveau==='wijk'?'/^GM\d{4}$/':'/^(GM\d{4}|WK\d{6})$/',$parent))throw new AaHttpError(400,$niveau==='wijk'?'parent=GMnnnn is verplicht':'parent=GMnnnn of WKnnnnnn is verplicht');
      require_once __DIR__.'/databronnen-politie.php';
      $pre=$niveau==='wijk'?'WK'.substr($parent,2,4):'BU'.substr($parent,2);
      $midden=[]; if($niveau==='wijk'){ $v=aaParse(aaKvGet('pol_vorm:'.$parent),[])?:[]; foreach($v as $f)$midden[$f['properties']['code']]=$f['properties']['midden']??null; }
      foreach(aaPolDimensie('47022NED','WijkenEnBuurten') as $code=>$x)if(str_starts_with($code,$pre)&&strlen($code)===($niveau==='wijk'?8:10))
        $add($code,$x['titel'],$niveau,$niveau==='wijk'?$parent:'WK'.substr($code,2,6),$midden[$code][0]??null,$midden[$code][1]??null);
      break;
    case 'plaats': foreach(aaData('woonplaatsen') as $w){ $gm=aaDbGemeenteCode($w[1]); if($parent!==''&&$gm!==$parent&&!in_array($gm,aaDbGemeentenIn($parent),true))continue; $add('WP:'.$w[0],$w[0],'plaats',$gm,$w[2],$w[3],['gemeente'=>$w[1]]); } break;
    default: throw new AaHttpError(400,'Onbekend niveau');
  }
  if($zoek!=='')$o=array_values(array_filter($o,fn($x)=>str_contains(aaDbSleutel($x['naam']),$zoek)||str_contains(strtolower($x['code']),strtolower(trim((string)$q['q'])))));
  if(!$landelijk)$o=array_values(array_filter($o,fn($x)=>$x['niveau']==='plaats'?($x['parent']!==null&&aaDbGeoToegestaan($x['parent'],false)):aaDbGeoToegestaan($x['code'],false)));
  return ['niveau'=>$niveau,'parent'=>$parent?:null,'bron'=>aaDbRegios()['bron']??'CBS','regios'=>$o];
}

// ------------------------------------------------------------------ safety regions

/** GET /v1/safety-regions: the 25 regions with their own source configuration and status. */
function aaDbVeiligheidsregios(bool $beheer=false): array {
  $R=[]; foreach(aaDbRegios()['veiligheidsregios'] as $x)$R[$x['code']]=$x; $o=[];
  foreach(AA_DB_VR_NAMEN as $nr=>$naam){ $code=sprintf('VR%02d',$nr); $b=aaDbBron(sprintf('vr%02d',$nr)); $st=aaDbStatusVanBron($b);
    $x=['code'=>$code,'nr'=>$nr,'naam'=>$naam,'website'=>$b['website'],'ambulanceregio'=>'RAV'.sprintf('%02d',$nr),'inwoners'=>$R[$code]['inwoners']??null,'lat'=>$R[$code]['lat']??null,'lon'=>$R[$code]['lon']??null,
      'gemeenten'=>count(aaDbGemeentenIn($code)),'bron'=>['id'=>$b['id'],'type'=>$b['type'],'url'=>$b['type']==='html'?null:$b['url'],'soort'=>$b['soort'],'actief'=>(bool)$b['actief'],'reden'=>$b['actief']?null:$b['reden']],
      'status'=>$st['status'],'laatste_sync'=>!empty($b['state']['laatste_succes'])?aaIso((int)$b['state']['laatste_succes']):null,
      'berichten'=>(int)aaDbOne("SELECT COUNT(*) FROM bericht WHERE bron = ? AND status != 'ingetrokken'",[$b['id']])];
    if($beheer)$x['fout']=$b['state']['fout']??null;
    $o[]=$x; }
  return ['bijgewerkt'=>aaIso(aaNow()),'regios'=>$o];
}
/** The table veiligheidsregio (code, name, website, source id), kept in step with the register. */
function aaDbVrTabel(): void {
  $nu=aaNow(); foreach(AA_DB_VR_NAMEN as $nr=>$naam)aaDbUpsert('veiligheidsregio',['code'=>sprintf('VR%02d',$nr),'nr'=>$nr,'naam'=>$naam,'website'=>AA_DB_VR_BRONNEN[$nr]['website'],'bron_id'=>sprintf('vr%02d',$nr),'bijgewerkt'=>$nu],['code']);
}

// ------------------------------------------------------------------ timeline

/** GET /v1/incidents/{id}/timeline: the P2000 alerts of the incident with linked official messages (police, safety region, persalarm). */
function aaDbTijdlijn(string $id): ?array {
  require_once __DIR__.'/meldingen.php';
  // Only alerts of the working area: alerts outside it have no incident linking (they are read through /v1/meldingen/{guid}/verloop).
  $m=aaGetMelding($id); $meldingen=[]; $incident=null; $berichten=[];
  if($m){ $incident=$m['incident']?:$m['guid']; $meldingen=$m['incident']?aaIncidentMeldingen($m['incident']):[$m]; }
  else{ $q=aaDb()->prepare(AA_SELECT.' AND m.incident = ? AND COALESCE(o.hidden, 0) = 0 ORDER BY m.datum ASC LIMIT 40'); $q->execute([$id]); $meldingen=array_map('aaMeldingAPI',$q->fetchAll()); if($meldingen)$incident=$id; }
  if(!$meldingen){ $b=aaDbRows("SELECT * FROM bericht WHERE id = ? AND status != 'ingetrokken'",[$id])[0]??null; if(!$b)return null; $berichten=[$b]; $incident=$b['incident_id'];
    if($incident){ $q=aaDb()->prepare(AA_SELECT.' AND (m.incident = ? OR m.guid = ?) AND COALESCE(o.hidden, 0) = 0 ORDER BY m.datum ASC LIMIT 40'); $q->execute([$incident,$incident]); $meldingen=array_map('aaMeldingAPI',$q->fetchAll()); } }
  $keys=array_values(array_unique(array_filter(array_merge([$incident],array_column($meldingen,'guid')))));
  if($keys)$berichten=array_merge($berichten,aaDbRows("SELECT * FROM bericht WHERE status != 'ingetrokken' AND incident_id IN (".implode(',',array_fill(0,count($keys),'?')).')',$keys));
  $gezien=[]; $berichten=array_values(array_filter($berichten,function($b)use(&$gezien){ if(isset($gezien[$b['id']]))return false; return $gezien[$b['id']]=true; }));
  $tl=[];
  foreach($meldingen as $x)$tl[]=['tijd'=>$x['datum_tijd'],'soort'=>!empty($x['persalarm'])?'persalarm':'p2000','bron'=>'p2000','titel'=>$x['title'],'tekst'=>$x['full_melding'],'url'=>null,'id'=>$x['guid'],'dienst'=>$x['dienst']];
  foreach($berichten as $b){ $api=aaDbBerichtApi($b);
    $tl[]=['tijd'=>$api['gepubliceerd'],'soort'=>$api['soort'],'bron'=>$api['bron'],'bron_naam'=>$api['bron_naam'],'titel'=>$api['titel'],'tekst'=>$api['intro'],'url'=>$api['url'],'id'=>$api['id']];
    foreach($api['updates'] as $u)$tl[]=['tijd'=>$u['tijd']??$api['bijgewerkt']??$api['gepubliceerd'],'soort'=>'update','bron'=>$api['bron'],'bron_naam'=>$api['bron_naam'],'titel'=>$api['titel'],'tekst'=>$u['tekst']??'','url'=>$api['url'],'id'=>$api['id']]; }
  usort($tl,fn($a,$b)=>strcmp((string)$a['tijd'],(string)$b['tijd']));
  return ['id'=>$id,'incident'=>$incident,'meldingen'=>$meldingen,'berichten'=>array_map('aaDbBerichtApi',$berichten),'tijdlijn'=>$tl,
    'persalarm'=>(bool)array_filter($meldingen,fn($x)=>!empty($x['persalarm']))];
}

// ------------------------------------------------------------------ CSV / XLSX import (NIPV, ambulance care)

const AA_DB_IMPORT_KOLOMMEN=['dataset','geo_code','geo_naam','categorie','subcategorie','meting','periode','waarde','eenheid','voorlopig'];
const AA_DB_EENHEDEN=['aantal','%','minuten','seconden','uur','euro','fte','per_1000','waarde'];
/** Rows of an XLSX (first sheet) without libraries: ZipArchive + the sheet and shared strings XML. */
function aaDbXlsxRijen(string $bestand): array {
  if(!class_exists('ZipArchive'))throw new AaHttpError(415,'Excel wordt op deze server niet ondersteund; lever CSV aan');
  $z=new ZipArchive(); if($z->open($bestand)!==true)throw new AaHttpError(400,'Geen geldig Excel-bestand');
  $ss=[]; $x=$z->getFromName('xl/sharedStrings.xml');
  if($x!==false&&preg_match_all('~<si>(.*?)</si>~s',$x,$m))foreach($m[1] as $si){ preg_match_all('~<t[^>]*>(.*?)</t>~s',$si,$t); $ss[]=html_entity_decode(implode('',$t[1]),ENT_QUOTES|ENT_XML1,'UTF-8'); }
  $sheet=$z->getFromName('xl/worksheets/sheet1.xml'); $z->close(); if($sheet===false)throw new AaHttpError(400,'Het eerste werkblad ontbreekt');
  $rijen=[];
  if(preg_match_all('~<row[^>]*>(.*?)</row>~s',$sheet,$rm))foreach($rm[1] as $row){ $r=[];
    if(preg_match_all('~<c r="([A-Z]+)\d+"([^>]*?)(?:/>|>(.*?)</c>)~s',$row,$cm,PREG_SET_ORDER))foreach($cm as $c){
      $col=0; foreach(str_split($c[1]) as $ch)$col=$col*26+ord($ch)-64; $col--;
      $v=preg_match('~<v>(.*?)</v>~s',$c[3]??'',$vm)?$vm[1]:(preg_match('~<t[^>]*>(.*?)</t>~s',$c[3]??'',$tm)?$tm[1]:'');
      if(str_contains($c[2],'t="s"'))$v=$ss[(int)$v]??''; $r[$col]=html_entity_decode((string)$v,ENT_QUOTES|ENT_XML1,'UTF-8'); }
    if($r){ $max=max(array_keys($r)); $rijen[]=array_map(fn($i)=>$r[$i]??'',range(0,$max)); } }
  return $rijen;
}
function aaDbCsvRijen(string $tekst): array {
  $tekst=preg_replace('/^\xEF\xBB\xBF/','',$tekst); $eerste=strtok($tekst,"\n");
  $sep=substr_count((string)$eerste,';')>substr_count((string)$eerste,',')?';':(substr_count((string)$eerste,"\t")>substr_count((string)$eerste,',')?"\t":',');
  $o=[]; $f=fopen('php://temp','r+'); fwrite($f,$tekst); rewind($f);
  while(($r=fgetcsv($f,0,$sep,'"','\\'))!==false)if($r!==[null])$o[]=$r; fclose($f); return $o;
}
/**
 * Validates an import file against the long format (columns AA_DB_IMPORT_KOLOMMEN; dataset may come from the form).
 * Returns the answer of POST /v1/admin/import/validate; with $schrijf=true it also writes (POST /v1/admin/import).
 */
function aaDbImport(string $bron, ?string $dataset, array $rijen, string $naam, bool $schrijf, ?string $door=null): array {
  $b=aaDbBron($bron); if(!$b||$b['type']!=='import')throw new AaHttpError(400,'Deze bron kent geen import (alleen nipv_brandweer, ambulancezorg, ambulance_regionaal)');
  if(!$rijen)throw new AaHttpError(400,'Leeg bestand');
  $kop=array_map(fn($k)=>aaDbSleutel(str_replace(' ','_',(string)$k)),array_shift($rijen)); $kop=array_map(fn($k)=>str_replace(' ','_',$k),$kop);
  if(in_array('jaar',$kop,true)&&!in_array('periode',$kop,true))$kop[array_search('jaar',$kop,true)]='periode';
  $fouten=[]; $waarsch=[]; $ok=[]; $ontbreekt=array_diff(['geo_code','categorie','periode','waarde'],$kop); if(!$dataset&&!in_array('dataset',$kop,true))$ontbreekt[]='dataset';
  if($ontbreekt)return ['geldig'=>false,'rijen'=>count($rijen),'nieuw'=>0,'gewijzigd'=>0,'fouten'=>['Verplichte kolommen ontbreken: '.implode(', ',$ontbreekt)],'waarschuwingen'=>[],'voorbeeld'=>[],'kolommen'=>$kop,'validatie_id'=>null,'verwacht'=>AA_DB_IMPORT_KOLOMMEN];
  $sets=array_keys($b['datasets']??[]);
  foreach($rijen as $i=>$r){ $x=[]; foreach($kop as $k=>$c)$x[$c]=trim((string)($r[$k]??'')); $regel=$i+2;
    if(implode('',$x)==='')continue;
    $x['dataset']=$x['dataset']??''?:(string)$dataset;
    if($sets&&!in_array($x['dataset'],$sets,true)){ $fouten[]="Regel $regel: onbekende dataset '{$x['dataset']}' (".implode(', ',$sets).')'; continue; }
    $gc=strtoupper($x['geo_code']); if(preg_match('/^\d{4}$/',$gc))$gc='GM'.$gc; $g=aaDbGeo($gc);
    if(!$g){ $fouten[]="Regel $regel: onbekende CBS-code '{$x['geo_code']}'"; continue; }
    $per=$x['periode']; if(preg_match('/^(\d{4})[-\/ ]?(\d{1,2})$/',$per,$m)&&(int)$m[2]>=1&&(int)$m[2]<=12)$per=sprintf('%04d-%02d',$m[1],$m[2]);
    if(!preg_match('/^\d{4}(-\d{2}|-K[1-4])?$/',$per)){ $fouten[]="Regel $regel: periode '{$x['periode']}' moet JJJJ, JJJJ-MM of JJJJ-Kn zijn"; continue; }
    $w=str_replace([' ',"\u{00A0}"],'',$x['waarde']); if(preg_match('/^-?\d{1,3}(\.\d{3})+(,\d+)?$/',$w))$w=str_replace('.','',$w); $w=str_replace(',','.',$w);
    if($w!==''&&!is_numeric($w)){ $fouten[]="Regel $regel: waarde '{$x['waarde']}' is geen getal"; continue; }
    if($w==='')$waarsch[]="Regel $regel: geen waarde (wordt 'onbekend', niet 0)";
    $eh=mb_strtolower($x['eenheid']??''?:'aantal'); if(!in_array($eh,AA_DB_EENHEDEN,true)){ $fouten[]="Regel $regel: eenheid '$eh' (toegestaan: ".implode(', ',AA_DB_EENHEDEN).')'; continue; }
    if($x['categorie']===''){ $fouten[]="Regel $regel: categorie ontbreekt"; continue; }
    $ok[]=['dataset'=>$x['dataset'],'geo'=>$g,'geo_naam'=>($x['geo_naam']??'')?:$g['naam'],'categorie'=>mb_substr(aaDbSleutel($x['categorie'])?:$x['categorie'],0,48),'subcategorie'=>($x['subcategorie']??'')?:$x['categorie'],
      'meting'=>mb_substr(($x['meting']??'')?:'aantal',0,64),'periode'=>$per,'waarde'=>$w===''?null:(float)$w,'eenheid'=>$eh,'voorlopig'=>in_array(mb_strtolower($x['voorlopig']??''),['1','ja','j','true','voorlopig'],true)];
    if(count($fouten)>200)break; }
  // Dry run: how many values are new or changed.
  $nieuw=0; $gew=0;
  foreach($ok as $x){ $rid=aaDbOne('SELECT id FROM stat_reeks WHERE bron = ? AND dataset = ? AND geo_code = ? AND categorie = ? AND meting = ?',[$bron,$x['dataset'],$x['geo']['code'],$x['categorie'],$x['meting']]);
    $oud=$rid?aaDbRows('SELECT waarde FROM stat_waarde WHERE reeks = ? AND periode = ?',[$rid,$x['periode']])[0]??null:null;
    if(!$oud)$nieuw++; elseif(($oud['waarde']===null?null:(float)$oud['waarde'])!==$x['waarde'])$gew++; }
  $geldig=!$fouten&&$ok;
  $uit=['geldig'=>$geldig,'rijen'=>count($ok),'nieuw'=>$nieuw,'gewijzigd'=>$gew,'fouten'=>array_slice($fouten,0,100),'waarschuwingen'=>array_slice($waarsch,0,100),
    'voorbeeld'=>array_map(fn($x)=>['dataset'=>$x['dataset'],'geo_code'=>$x['geo']['code'],'geo_naam'=>$x['geo_naam'],'categorie'=>$x['categorie'],'subcategorie'=>$x['subcategorie'],'meting'=>$x['meting'],
      'periode'=>$x['periode'],'waarde'=>$x['waarde'],'eenheid'=>$x['eenheid'],'voorlopig'=>$x['voorlopig']],array_slice($ok,0,10)),'kolommen'=>$kop,'validatie_id'=>null];
  if($geldig&&!$schrijf){ $vid=bin2hex(random_bytes(8)); aaDbKv('dbimport:'.$vid,base64_encode(gzcompress(aaJson(['bron'=>$bron,'naam'=>$naam,'rijen'=>$ok])))); $uit['validatie_id']=$vid; }
  $status=$schrijf?($geldig?'geimporteerd':'mislukt'):($geldig?'gevalideerd':'afgekeurd');
  if($schrijf&&$geldig)aaDbImportSchrijf($bron,$ok);
  aaDb()->prepare('INSERT INTO databron_import (bron, dataset, bestand, formaat, rijen, geldig, fouten, status, door, at) VALUES (?,?,?,?,?,?,?,?,?,?)')
    ->execute([$bron,(string)($dataset?:($ok[0]['dataset']??'')),mb_substr($naam,0,191),strtolower(pathinfo($naam,PATHINFO_EXTENSION))?:null,count($rijen),count($ok),$fouten?aaJson(array_slice($fouten,0,100)):null,$status,$door,aaNow()]);
  return $uit;
}
/** Writes validated rows; a new (later) period after the first import gives the statistics push. */
function aaDbImportSchrijf(string $bron, array $ok): array {
  $b=aaDbBron($bron); $voor=$b['state']['nieuwste_periode']??null; $groep=[];
  foreach($ok as $x)$groep[$x['dataset'].'|'.$x['geo']['code'].'|'.$x['categorie'].'|'.$x['meting']][]=$x;
  $n=0; $g=0; $nieuwste=$voor; $oudste=$b['state']['oudste_periode']??null;
  foreach($groep as $rij){ $x=$rij[0]; $id=aaStatReeks($bron,$x['dataset'],$x['geo']['code'],$x['geo_naam'],$x['geo']['niveau'],$x['categorie'],$x['meting'],$x['eenheid'],$x['subcategorie']);
    $w=[]; foreach($rij as $y){ $w[$y['periode']]=[$y['waarde'],$y['voorlopig'],null]; $nieuwste=$nieuwste===null||strcmp($y['periode'],$nieuwste)>0?$y['periode']:$nieuwste; $oudste=$oudste===null||strcmp($y['periode'],$oudste)<0?$y['periode']:$oudste; }
    [$a,$c]=aaStatSchrijf($id,$w,aaNow()); $n+=$a; $g+=$c; }
  $eerste=empty($b['state']['eerste_import_klaar']);
  aaDbSync($bron,'import',fn()=>['nieuw'=>$n,'gewijzigd'=>$g,'totaal'=>count($ok),'nieuwste'=>$nieuwste,'oudste'=>$oudste,'gepubliceerd'=>aaNow(),'eerste_klaar'=>true]);
  if(!$eerste&&$voor!==null&&$nieuwste>$voor){ try{ aaDbStatPush($b['categorie'],$nieuwste); }catch(Throwable $e){ aaDbFout($bron,'push: '.$e->getMessage()); } }
  return ['nieuw'=>$n,'gewijzigd'=>$g];
}

// ------------------------------------------------------------------ sync dispatcher (cron and beheer)

function aaDbSyncFunctie(array $b): ?callable {
  return match(true){
    $b['id']==='politie_open_data'=>function($b){ require_once __DIR__.'/databronnen-politie.php'; return aaPolSync($b); },
    $b['id']==='politie_api'=>'aaDbSyncPolitieApi', $b['id']==='politie_rss'=>'aaDbSyncPolitieRss', $b['id']==='politie_bureaus'=>'aaDbSyncBureaus', $b['id']==='osm_posten'=>'aaDbSyncOsm',
    $b['id']==='helikopters'=>function($b){ require_once __DIR__.'/databronnen-stat.php'; return aaDbHeliVastleggen(); },
    $b['categorie']==='veiligheidsregio'&&in_array($b['type'],['json','rss'],true)=>'aaDbSyncVr',
    default=>null };
}
function aaDbSyncNu(string $id, string $soort='sync'): array {
  $b=aaDbBron($id); if(!$b)throw new AaHttpError(404,'Onbekende bron');
  $fn=aaDbSyncFunctie($b); if(!$fn)return ['ok'=>true,'nieuw'=>0,'gewijzigd'=>0,'totaal'=>0,'opmerking'=>$b['type']==='import'?'Deze bron wordt via een import bijgewerkt':'Deze bron heeft geen automatische koppeling'];
  return aaDbSync($id,$soort,$fn);
}

// ------------------------------------------------------------------ status page (contract §7)

const AA_DB_STATUS_GROEP=['id'=>'databronnen','naam'=>'Databronnen en statistieken','naam_en'=>'Data sources and statistics','onderdelen'=>[
  ['id'=>'politie_api','naam'=>'Politie API','naam_en'=>'Police API'],['id'=>'politie_rss','naam'=>'Politie RSS','naam_en'=>'Police RSS'],
  ['id'=>'politie_open_data','naam'=>'Politie Open Data','naam_en'=>'Police open data'],['id'=>'politie_mik','naam'=>'Politie Misdaad in Kaart','naam_en'=>'Police crime map'],
  ['id'=>'nipv','naam'=>'NIPV Brandweer','naam_en'=>'NIPV fire brigade'],['id'=>'ambulancezorg','naam'=>'Ambulancezorg Nederland','naam_en'=>'Ambulance care Netherlands'],
  ['id'=>'ambulance_regionaal','naam'=>'Regionale ambulancevoorzieningen','naam_en'=>'Regional ambulance services'],['id'=>'veiligheidsregios','naam'=>'Overige veiligheidsregio\'s','naam_en'=>'Other safety regions'],
  ['id'=>'hulpdienstlocaties','naam'=>'Hulpdienstlocaties','naam_en'=>'Emergency service locations'],['id'=>'statistieken_api','naam'=>'Statistieken API','naam_en'=>'Statistics API'],
  ['id'=>'synchronisatie','naam'=>'Synchronisatieservices','naam_en'=>'Synchronisation services']]];
const AA_DB_NIVEAU=['ok'=>'operational','warn'=>'degraded_performance','partial'=>'partial_outage','down'=>'major_outage','maint'=>'maintenance'];
/**
 * The state of the new components for status.php (staat ok|warn|down like the others, onbekend = not counted). A source that
 * waits for its next publication is ok ("wacht op publicatie"); a source without a lawful link is not counted.
 */
function aaDbStatusStaat(int $now): array {
  $alle=aaDbBronnen(); $s=[];
  $een=function(array $ids)use($alle,$now){ $st=[]; foreach($ids as $id)if(isset($alle[$id]))$st[]=aaDbStatusVanBron($alle[$id],$now)+['naam'=>$alle[$id]['naam']];
    $tel=array_filter($st,fn($x)=>empty($x['onbekend'])); if(!$tel)return ['staat'=>'ok','onbekend'=>true,'detail'=>$st[0]['detail']??null,'detail_en'=>null,'niveau_detail'=>$st[0]['status']??'onbekend'];
    $down=array_filter($tel,fn($x)=>$x['staat']==='down'); $warn=array_filter($tel,fn($x)=>$x['staat']==='warn');
    $staat=$down&&count($down)===count($tel)?'down':($down||$warn?'warn':'ok'); $erg=array_values($down?:$warn)[0]??array_values($tel)[0];
    $o=['staat'=>$staat,'detail'=>$erg['detail']??null,'detail_en'=>null,'fout'=>$erg['fout']??null,'wacht_op_publicatie'=>(bool)array_filter($tel,fn($x)=>!empty($x['wacht_op_publicatie']))];
    if($down&&count($down)<count($tel))$o['niveau']='partial_outage';
    return $o; };
  $s['politie_api']=$een(['politie_api']); $s['politie_rss']=$een(['politie_rss']); $s['politie_open_data']=$een(['politie_open_data']); $s['politie_mik']=$een(['politie_mik']);
  $s['nipv']=$een(['nipv_brandweer']); $s['ambulancezorg']=$een(['ambulancezorg']); $s['ambulance_regionaal']=$een(['ambulance_regionaal']);
  $s['veiligheidsregios']=$een(array_values(array_filter(array_keys($alle),fn($id)=>preg_match('/^vr\d\d$/',$id)&&$id!=='vr06')));
  $s['hulpdienstlocaties']=$een(['politie_bureaus','osm_posten']);
  try{ aaDb()->query('SELECT 1 FROM stat_reeks LIMIT 1')->fetchColumn(); $s['statistieken_api']=['staat'=>'ok','detail'=>null,'detail_en'=>null]; }catch(Throwable $e){ $s['statistieken_api']=['staat'=>'down','detail'=>'Statistiektabellen niet bereikbaar','detail_en'=>'Statistics tables unavailable']; }
  $c=(int)(aaKvGet('dbcron_at')??0);
  $s['synchronisatie']=!$c?['staat'=>'ok','onbekend'=>true,'detail'=>null,'detail_en'=>null]:($now-$c>60*60000?['staat'=>'down','detail'=>'Synchronisatie staat stil sinds '.aaTijdNL($c),'detail_en'=>'Sync stopped at '.aaTijdNL($c)]
    :($now-$c>20*60000?['staat'=>'warn','detail'=>'Synchronisatie loopt achter','detail_en'=>'Sync is behind']:['staat'=>'ok','detail'=>'Laatste ronde '.aaAgo($now-$c).' geleden','detail_en'=>'Last run '.aaAgoEn($now-$c).' ago']));
  return $s;
}

// ------------------------------------------------------------------ beheer actions (contract §7)

/** PATCH /v1/admin/sources/{id}: actief, verborgen, interval_min or frequentie_s, features (object), verborgen_tabs (list), notificaties, config (url/type/soort of a safety region). */
function aaDbAdminPatch(string $id, array $body): array {
  $b=aaDbBron($id); if(!$b)throw new AaHttpError(404,'Onbekende bron'); $st=[]; $cfg=$b['config']??[];
  if(array_key_exists('actief',$body)){ if(!is_bool($body['actief']))throw new AaHttpError(400,'actief moet true of false zijn'); $st['actief']=$body['actief']?1:0; if($body['actief'])$st['volgende_sync']=0; }
  $freq=isset($body['frequentie_s'])?(int)$body['frequentie_s']:(isset($body['interval_min'])?(int)$body['interval_min']*60:null);
  if($freq!==null){ if($freq<300||$freq>31*86400)throw new AaHttpError(400,'Interval tussen 5 minuten en 31 dagen'); $st['frequentie_s']=$freq; }
  if(array_key_exists('features',$body)){ if(!is_array($body['features']))throw new AaHttpError(400,'features moet een object zijn'); $f=[]; foreach($body['features'] as $k=>$v)if(is_string($k)&&is_bool($v))$f[mb_substr($k,0,40)]=$v; $st['features']=aaJson((object)$f); }
  if(array_key_exists('notificaties',$body)){ $n=$body['notificaties']; $st['notificaties']=is_bool($n)?($n?1:0):(is_array($n)&&array_key_exists('aan',$n)?(!empty($n['aan'])?1:0):throw new AaHttpError(400,'notificaties moet true of false zijn')); }
  if(array_key_exists('verborgen',$body))$cfg['verborgen']=(bool)$body['verborgen'];
  if(array_key_exists('verborgen_tabs',$body)){ if(!is_array($body['verborgen_tabs']))throw new AaHttpError(400,'verborgen_tabs moet een lijst zijn'); $cfg['verborgen_tabs']=array_values(array_filter($body['verborgen_tabs'],fn($t)=>is_string($t)&&mb_strlen($t)<40)); }
  if(is_array($body['config']??null)&&$b['categorie']==='veiligheidsregio'){ $c=$body['config'];
    if(isset($c['url'])){ $u=trim((string)$c['url']); if($u!==''&&!preg_match('~^https://[^\s]+$~',$u))throw new AaHttpError(400,'url moet met https:// beginnen'); $cfg['url']=$u?:null; }
    if(isset($c['type'])&&in_array($c['type'],['rss','json'],true))$cfg['type']=$c['type']; if(isset($c['soort'])&&in_array($c['soort'],['incident','nieuws'],true))$cfg['soort']=$c['soort']; }
  $st['config']=aaJson((object)array_filter($cfg,fn($v)=>$v!==null));
  aaDbState($id,$st);
  require_once __DIR__.'/databronnen-stat.php'; foreach(aaDbSourcesLijst(true) as $x)if($x['id']===$id)return $x;
  return ['id'=>$id];
}
/** POST /v1/admin/sources/{id}/sync, also {historisch:true, vanaf, tot} for a historical import. */
function aaDbAdminSync(string $id, array $body): array {
  if(!empty($body['historisch'])){
    if($id!=='politie_open_data')throw new AaHttpError(400,'Historische import is er voor Politie Open Data; NIPV en ambulancezorg gaan via een bestandsimport');
    require_once __DIR__.'/databronnen-politie.php';
    $vanaf=max(2012,(int)substr((string)($body['vanaf']??'2012'),0,4)); $tot=isset($body['tot'])?substr((string)$body['tot'],0,10):null;
    foreach(['47013NED','47021NED','47008NED'] as $ds){ aaPolStart($ds,'volledig'); $w=aaPolWachtrij(); $w[$ds]['vanaf']=(string)$vanaf; if($tot)$w[$ds]['tot']=$tot; aaPolWachtrijZet($w); }
    aaDbState($id,['volgende_sync'=>0]);
    return ['ok'=>true,'gestart'=>true,'vanaf'=>$vanaf,'tot'=>$tot,'opmerking'=>'De import loopt in delen mee met de synchronisatie (elke 5 minuten); voortgang in /v1/admin/sources.'];
  }
  set_time_limit(90);
  return aaDbSyncNu($id,'handmatig');
}
/** POST /v1/admin/sources/{id}/test: one request to the source, nothing stored. */
function aaDbAdminTest(string $id): array {
  $b=aaDbBron($id); if(!$b)throw new AaHttpError(404,'Onbekende bron');
  $url=match($b['id']){ 'politie_open_data'=>AA_POL_API_TEST, 'politie_rss'=>AA_DB_RSS.AA_DB_RSS_LANDELIJK[0].'.xml', 'politie_bureaus'=>'https://api.politie.nl/v4/politiebureaus/all?language=nl&offset=0',
    'politie_api'=>'https://api.politie.nl/v4/nieuws?language=nl&maxnumberofitems=1&offset=0', default=>(string)$b['url'] };
  $t=microtime(true);
  try{ [$st,$body,$hdr]=aaDbHttp($url,'*/*',[],20,1); return ['ok'=>$st>=200&&$st<300,'url'=>$url,'status'=>$st,'duur_ms'=>(int)round((microtime(true)-$t)*1000),'bytes'=>strlen($body),'content_type'=>$hdr['content-type']??null,'voorbeeld'=>mb_substr($body,0,2000)]; }
  catch(Throwable $e){ return ['ok'=>false,'url'=>$url,'status'=>null,'duur_ms'=>(int)round((microtime(true)-$t)*1000),'fout'=>$e->getMessage()]; }
}
const AA_POL_API_TEST='https://dataderden.cbs.nl/ODataApi/OData/47013NED/TableInfos?$format=json';
function aaDbAdminLogs(string $id): array {
  if(!aaDbBron($id))throw new AaHttpError(404,'Onbekende bron');
  return ['fouten'=>array_map(fn($r)=>['at'=>aaIso((int)$r['at']),'niveau'=>$r['niveau'],'bericht'=>$r['bericht'],'context'=>aaParse($r['context'],$r['context'])],aaDbRows('SELECT * FROM databron_fout WHERE bron = ? ORDER BY at DESC LIMIT 100',[$id])),
    'syncs'=>array_map(fn($r)=>['soort'=>$r['soort'],'start'=>aaIso((int)$r['start']),'eind'=>$r['eind']?aaIso((int)$r['eind']):null,'ok'=>(bool)(int)$r['ok'],'nieuw'=>(int)$r['records_nieuw'],
      'gewijzigd'=>(int)$r['records_gewijzigd'],'totaal'=>(int)$r['records_totaal'],'fout'=>$r['fout'],'detail'=>aaParse($r['detail'],null)],aaDbRows('SELECT * FROM databron_sync WHERE bron = ? ORDER BY start DESC LIMIT 50',[$id])),
    'versies'=>aaDbRows('SELECT dataset, versie, gewijzigd_bron, reden, at FROM databron_dataset_versie WHERE bron = ? ORDER BY at DESC LIMIT 50',[$id])];
}
function aaDbAdminImports(): array {
  return ['imports'=>array_map(fn($r)=>['id'=>(int)$r['id'],'bron'=>$r['bron'],'dataset'=>$r['dataset'],'bestand'=>$r['bestand'],'formaat'=>$r['formaat'],'rijen'=>(int)$r['rijen'],'geldig'=>(int)$r['geldig'],
    'fouten'=>aaParse($r['fouten'],[])?:[],'status'=>$r['status'],'door'=>$r['door'],'at'=>aaIso((int)$r['at'])],aaDbRows('SELECT * FROM databron_import ORDER BY at DESC LIMIT 100')),'kolommen'=>AA_DB_IMPORT_KOLOMMEN,'eenheden'=>AA_DB_EENHEDEN];
}
/** Reads an uploaded file (multipart field "bestand") or JSON {bestand_base64, naam}. Returns [rows, name]. */
function aaDbImportBestand(): array {
  $f=$_FILES['bestand']??null;
  if(is_array($f)&&($f['error']??1)===UPLOAD_ERR_OK){ if(($f['size']??0)>10*1024*1024)throw new AaHttpError(413,'Bestand groter dan 10 MB'); $pad=(string)$f['tmp_name']; $naam=(string)$f['name']; }
  else{ $j=json_decode((string)file_get_contents('php://input',false,null,0,15*1024*1024),true); $data=is_array($j)?base64_decode((string)($j['bestand_base64']??''),true):false;
    if(!$data)return [null,null]; $pad=tempnam(sys_get_temp_dir(),'aaimp'); file_put_contents($pad,$data); $naam=(string)($j['naam']??'import.csv'); $_POST+=array_intersect_key($j,array_flip(['bron','dataset','validatie_id'])); }
  $ext=strtolower(pathinfo($naam,PATHINFO_EXTENSION)); $kop=(string)file_get_contents($pad,false,null,0,4);
  $rijen=$ext==='xlsx'||str_starts_with($kop,"PK\x03\x04")?aaDbXlsxRijen($pad):($ext==='xls'?throw new AaHttpError(415,'Oud Excel-formaat (.xls): sla op als .xlsx of .csv'):aaDbCsvRijen((string)file_get_contents($pad)));
  return [$rijen,$naam];
}
