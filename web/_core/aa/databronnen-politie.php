<?php
declare(strict_types=1);
/**
 * Politie Open Data (data.politie.nl, published by CBS on dataderden.cbs.nl, CC BY 4.0) – sync and StatBlocks.
 *
 * Checked on 16-12-2026 (TableInfos):
 *   47013NED misdrijven per gemeente (maand + jaar, 2012-nov 2026, 59 soorten, indeling 2026; also NL01, PVnn, REnn)
 *   47021NED overlast per gemeente (9 soorten, 2012-nov 2026)
 *   47008NED reactietijd Prio 1 per gemeente en eenheid (maand, 2015-nov 2026)
 *   47022NED misdrijven per wijk en buurt, maand (2012-okt 2026)  ┐ only on request (18.609 areas: a full
 *   47018NED misdrijven per wijk en buurt, jaar (2012-2025)        │ import is too heavy for the server),
 *   47024NED overlast per wijk en buurt (2012-nov 2026)            ┘ cached until the dataset changes
 *
 * Choice (documented in web/docs): all municipalities, provinces, police units and the country are imported from 2012
 * (monthly for 20 core categories, yearly for all 59 categories, all overlast types, all Prio 1 measures); wards and
 * neighbourhoods are fetched when asked for and kept. The historical import runs in pieces (a few areas per cron run).
 * A new publication (TableInfos Modified) updates the last 24 months; a redesign ("Herontwerp") imports everything again.
 */
require_once __DIR__.'/databronnen.php';

const AA_POL_API='https://dataderden.cbs.nl/ODataApi/OData/';
const AA_POL_FEED='https://dataderden.cbs.nl/ODataFeed/OData/';
const AA_POL_BRON='politie_open_data';
/** Categories with monthly figures per municipality (the tabs need them); the other categories are yearly. */
const AA_POL_KERN=['0.0.0','1.1.1','1.1.2','1.2.1','1.2.2','1.2.3','1.2.4','1.2.5','1.4.1','1.4.2','1.4.3','1.4.4','1.4.5','1.4.6','1.4.7','2.1.1','2.2.1','2.5.1','2.5.2','3.1.1'];
/** Tab → categories (CBS soort misdrijf codes). */
const AA_POL_TAB_CATS=[
  'diefstal'=>['1.2.1'=>'Diefstal uit/vanaf voertuigen','1.2.2'=>'Diefstal van motorvoertuigen (autodiefstal)','1.2.3'=>'Fietsendiefstal (brom-, snor-, fietsen)','1.2.4'=>'Zakkenrollerij','1.2.5'=>'Diefstal van overige voertuigen','2.5.2'=>'Winkeldiefstal'],
  'inbraken'=>['1.1.1'=>'Woninginbraak (incl. pogingen)','1.1.2'=>'Inbraak box, garage, schuur','2.5.1'=>'Inbraak bedrijven en instellingen'],
  'geweld'=>['1.4.5'=>'Mishandeling','1.4.4'=>'Bedreiging','1.4.3'=>'Openlijk geweld','1.4.6'=>'Straatroof','1.4.7'=>'Overval','1.4.1'=>'Zedendelicten','1.4.2'=>'Moord, doodslag'],
];
const AA_POL_OVERLAST=['0.0.0'=>'Totaal overlast','E33'=>'Overlast door verward persoon (onbegrepen gedrag)','E35'=>'Jeugdoverlast','E38'=>'Overlast alcohol/drugs','E41'=>'Overlast zwervers',
  'F010'=>'Openbare dronkenschap','M061'=>'Geluidshinder horeca','M062'=>'Geluidshinder evenement','M22'=>'Geluidshinder overig'];
const AA_POL_PRIO=['Totaal_2'=>['totaal','Prio 1-meldingen','aantal'],'Reactietijd0Tot15Minuten_3'=>['binnen15','0-15 minuten','aantal'],'Reactietijd15Tot30Minuten_4'=>['15_30','15-30 minuten','aantal'],
  'Reactietijd30Tot45Minuten_5'=>['30_45','30-45 minuten','aantal'],'Reactietijd45Tot60Minuten_6'=>['45_60','45-60 minuten','aantal'],'Reactietijd60Tot120Minuten_7'=>['60_120','60-120 minuten','aantal'],
  'ReactietijdMeerDan120Minuten_8'=>['meer120','Meer dan 120 minuten','aantal'],'ReactietijdFoutiefOnbekend_9'=>['onbekend','Foutief/onbekend','aantal'],'Reactietijd0Tot15MinutenRelatief_1'=>['pct_binnen15','Binnen 15 minuten','%']];

// ------------------------------------------------------------------ CBS OData

function aaPolPeriode(string $p): ?string {
  $p=trim($p);
  if(preg_match('/^(\d{4})MM(\d{2})$/',$p,$m))return $m[1].'-'.$m[2];
  if(preg_match('/^(\d{4})JJ00$/',$p,$m))return $m[1];
  if(preg_match('/^(\d{4})KW0?(\d)$/',$p,$m))return $m[1].'-K'.$m[2];
  return null;
}
function aaPolGeoNiveau(string $c): string { return match(true){ str_starts_with($c,'NL')=>'land', str_starts_with($c,'PV')=>'provincie', str_starts_with($c,'RE')=>'eenheid', str_starts_with($c,'LD')=>'landsdeel', str_starts_with($c,'WK')=>'wijk', str_starts_with($c,'BU')=>'buurt', default=>'gemeente' }; }
/** All rows of a query, following odata.nextLink (ODataFeed has no 10.000-row limit per answer). */
function aaPolRows(string $ds, string $query, int $maxPaginas=12): array {
  $url=AA_POL_FEED.$ds.'/TypedDataSet?$format=json&'.$query; $uit=[];
  for($i=0;$i<$maxPaginas&&$url;$i++){
    $d=aaDbJson(AA_POL_BRON,$url,45); if(!is_array($d)||!isset($d['value']))throw new RuntimeException("Onverwacht antwoord van CBS ($ds)");
    foreach($d['value'] as $r)$uit[]=$r; $url=$d['odata.nextLink']??null;
  }
  return $uit;
}
function aaPolQ(string $filter, ?string $select=null): string { return '$filter='.rawurlencode($filter).($select?'&$select='.$select:''); }
/** Dimension keys of a dataset (with the trailing spaces CBS uses) and titles. Kept in the dataset metadata. */
function aaPolDimensie(string $ds, string $dim): array {
  $meta=aaPolMeta($ds); if(isset($meta['dim'][$dim]))return $meta['dim'][$dim];
  $d=aaDbJson(AA_POL_BRON,AA_POL_API.$ds.'/'.$dim.'?$format=json&$select=Key,Title'.($dim==='Perioden'?',Status':''),45);
  $o=[]; foreach($d['value']??[] as $x)$o[trim((string)$x['Key'])]=['key'=>(string)$x['Key'],'titel'=>trim((string)($x['Title']??'')),'status'=>$x['Status']??null];
  $meta['dim'][$dim]=$o; aaPolMetaZet($ds,$meta); return $o;
}
/** Metadata of a dataset (dimensions are large: kept per request). */
function aaPolMeta(string $ds): array {
  if(isset($GLOBALS['aaPolMetaCache'][$ds]))return $GLOBALS['aaPolMetaCache'][$ds];
  $r=aaDbRows('SELECT metadata FROM databron_dataset WHERE bron = ? AND dataset = ?',[AA_POL_BRON,$ds])[0]??null;
  return $GLOBALS['aaPolMetaCache'][$ds]=$r?(aaParse($r['metadata'],[])?:[]):[];
}
function aaPolMetaZet(string $ds, array $meta): void {
  if(!aaDbOne('SELECT 1 FROM databron_dataset WHERE bron = ? AND dataset = ?',[AA_POL_BRON,$ds]))aaDbUpsert('databron_dataset',['bron'=>AA_POL_BRON,'dataset'=>$ds,'versie'=>0,'opgehaald'=>aaNow()],['bron','dataset'],[]);
  aaDb()->prepare('UPDATE databron_dataset SET metadata = ? WHERE bron = ? AND dataset = ?')->execute([aaJson($meta),AA_POL_BRON,$ds]);
  $GLOBALS['aaPolMetaCache'][$ds]=$meta;
}
/** Key with CBS padding for a filter ('0.0.0' → '0.0.0 '). */
function aaPolKey(string $ds, string $dim, string $code): string { $d=aaPolDimensie($ds,$dim); return $d[$code]['key']??$code; }

/**
 * Checks TableInfos of a dataset: a new version (Modified changed) is recorded and returns the update mode:
 * null (nothing new), 'bijwerken' (last 24 months) or 'volledig' (first import or redesign).
 */
function aaPolVersie(string $ds): ?string {
  $ti=aaDbJson(AA_POL_BRON,AA_POL_API.$ds.'/TableInfos?$format=json',30)['value'][0]??null; if(!is_array($ti))throw new RuntimeException("Geen TableInfos voor $ds");
  $oud=aaDbRows('SELECT * FROM databron_dataset WHERE bron = ? AND dataset = ?',[AA_POL_BRON,$ds])[0]??null;
  $mod=(string)($ti['Modified']??''); $reden=(string)($ti['ReasonDelivery']??'');
  if($oud&&$oud['gewijzigd_bron']===$mod&&(int)$oud['versie']>0)return null;
  $versie=(int)($oud['versie']??0)+1;
  aaDbUpsert('databron_dataset',['bron'=>AA_POL_BRON,'dataset'=>$ds,'titel'=>(string)($ti['Title']??''),'gewijzigd_bron'=>$mod,'reden'=>$reden,'periode'=>(string)($ti['Period']??''),
    'frequentie'=>(string)($ti['Frequency']??''),'versie'=>$versie,'opgehaald'=>aaNow()],['bron','dataset'],['titel','gewijzigd_bron','reden','periode','frequentie','versie','opgehaald']);
  aaDb()->prepare('INSERT INTO databron_dataset_versie (bron, dataset, versie, gewijzigd_bron, reden, at) VALUES (?,?,?,?,?,?)')->execute([AA_POL_BRON,$ds,$versie,$mod,$reden,aaNow()]);
  // Dimensions may change with a new version (areas, categories): read them again.
  $meta=aaPolMeta($ds); unset($meta['dim']); $meta['modified']=$mod; aaPolMetaZet($ds,$meta);
  return !$oud||(int)($oud['versie']??0)===0||stripos($reden,'herontwerp')!==false?'volledig':'bijwerken';
}
function aaPolGepubliceerd(string $ds): ?int { $m=aaDbOne('SELECT gewijzigd_bron FROM databron_dataset WHERE bron = ? AND dataset = ?',[AA_POL_BRON,$ds]); return $m?aaMs($m.'+01:00'):null; }

// ------------------------------------------------------------------ import queue (historical import in pieces)

/** The areas of an import: the country, provinces, police units and the municipalities of 2026 that the dataset has. */
function aaPolGebieden(string $ds): array {
  $dim=aaPolDimensie($ds,'RegioS'); $huidig=array_flip(array_column(aaDbRegios()['gemeenten'],'code'));
  return array_values(array_filter(array_keys($dim),fn($c)=>$c==='NL01'||preg_match('/^(PV|RE)\d\d$/',$c)&&!str_starts_with($c,'RE99')||isset($huidig[$c])));
}
function aaPolWachtrij(): array { return aaParse(aaKvGet('pol_wachtrij'),[])?:[]; }
function aaPolWachtrijZet(array $w): void { aaDbKv('pol_wachtrij',aaJson((object)$w)); }
/** Starts (or restarts) the import of a dataset. */
function aaPolStart(string $ds, string $modus): void {
  $w=aaPolWachtrij(); $vanaf=$modus==='volledig'?'2012':(string)((int)gmdate('Y')-2);
  $w[$ds]=['modus'=>$modus,'vanaf'=>$vanaf,'gebieden'=>aaPolGebieden($ds),'klaar'=>0,'nieuw'=>0,'gewijzigd'=>0,'start'=>aaNow()];
  aaPolWachtrijZet($w);
}
/** Imports one area of a dataset. Returns [nieuw, gewijzigd]. */
function aaPolImporteerGebied(string $ds, string $geo, string $vanaf): array {
  $key=aaPolKey($ds,'RegioS',$geo); $titel=aaPolDimensie($ds,'RegioS')[$geo]['titel']??$geo; $niv=aaPolGeoNiveau($geo);
  $pf=fn($p)=>"Perioden ge '".$vanaf."JJ00'"; $gep=aaPolGepubliceerd($ds); $status=aaPolDimensie($ds,'Perioden');
  $voorlopig=fn($p)=>stripos((string)($status[$p]['status']??''),'voorlopig')!==false;
  $per=[]; // [categorie|meting|eenheid => [periode => [waarde, voorlopig, extern]]]
  if($ds==='47013NED'){
    $cats=implode(' or ',array_map(fn($c)=>"SoortMisdrijf eq '".aaPolKey($ds,'SoortMisdrijf',$c)."'",AA_POL_KERN));
    $rows=array_merge(aaPolRows($ds,aaPolQ("RegioS eq '$key' and ($cats) and ".$pf(0),'ID,SoortMisdrijf,Perioden,GeregistreerdeMisdrijven_1')),
      aaPolRows($ds,aaPolQ("RegioS eq '$key' and substringof('JJ',Perioden) and ".$pf(0),'ID,SoortMisdrijf,Perioden,GeregistreerdeMisdrijven_1')));
    foreach($rows as $r){ $p=aaPolPeriode((string)$r['Perioden']); if(!$p)continue; $per[trim((string)$r['SoortMisdrijf']).'|misdrijven|aantal'][$p]=[$r['GeregistreerdeMisdrijven_1'],$voorlopig(trim((string)$r['Perioden'])),(string)$r['ID']]; }
  }elseif($ds==='47021NED'){
    foreach(aaPolRows($ds,aaPolQ("RegioS eq '$key' and ".$pf(0),'ID,Overlast,Perioden,GeregistreerdeOverlast_1')) as $r){ $p=aaPolPeriode((string)$r['Perioden']); if(!$p)continue;
      $per[trim((string)$r['Overlast']).'|overlast|aantal'][$p]=[$r['GeregistreerdeOverlast_1'],$voorlopig(trim((string)$r['Perioden'])),(string)$r['ID']]; }
  }elseif($ds==='47008NED'){
    $v=max(2015,(int)$vanaf);
    foreach(aaPolRows($ds,aaPolQ("RegioS eq '$key' and Perioden ge '{$v}MM01'")) as $r){ $p=aaPolPeriode((string)$r['Perioden']); if(!$p)continue;
      foreach(AA_POL_PRIO as $veld=>[$m,,$eh])if(array_key_exists($veld,$r))$per["prio1|$m|$eh"][$p]=[$r[$veld],$voorlopig(trim((string)$r['Perioden'])),(string)$r['ID']]; }
  }
  $n=0; $g=0;
  foreach($per as $k=>$waarden){ [$cat,$meting,$eh]=explode('|',$k);
    [$a,$b]=aaStatSchrijf(aaStatReeks(AA_POL_BRON,$ds,$geo,$titel,$niv,$cat,$meting,$eh),$waarden,$gep); $n+=$a; $g+=$b; }
  return [$n,$g];
}
/** Works on the queue for at most $budget seconds. Returns totals. */
function aaPolVerwerk(int $budget=50): array {
  $t0=microtime(true); $w=aaPolWachtrij(); $n=0; $g=0; $klaar=[];
  foreach($w as $ds=>&$job){
    while($job['gebieden']&&microtime(true)-$t0<$budget){
      $geo=array_shift($job['gebieden']);
      try{ [$a,$b]=aaPolImporteerGebied($ds,$geo,$job['vanaf']); $n+=$a; $g+=$b; $job['nieuw']+=$a; $job['gewijzigd']+=$b; $job['klaar']++; }
      catch(Throwable $e){ $job['fouten']=($job['fouten']??0)+1; aaDbFout(AA_POL_BRON,"$ds $geo: ".$e->getMessage()); if(($job['fouten']??0)<=20)$job['gebieden'][]=$geo; else break; }
    }
    if(!$job['gebieden'])$klaar[]=$ds;
    if(microtime(true)-$t0>=$budget)break;
  } unset($job);
  foreach($klaar as $ds){ aaDbKv('pol_klaar:'.$ds,aaJson(['at'=>aaNow(),'modus'=>$w[$ds]['modus'],'nieuw'=>$w[$ds]['nieuw'],'gewijzigd'=>$w[$ds]['gewijzigd']])); unset($w[$ds]); }
  aaPolWachtrijZet($w);
  return ['nieuw'=>$n,'gewijzigd'=>$g,'klaar'=>$klaar,'open'=>array_map(fn($j)=>count($j['gebieden']),$w)];
}
/** Newest and oldest period stored for the main dataset (monthly). */
function aaPolPerioden(): array {
  $r=aaDbRows("SELECT MIN(w.periode) AS o, MAX(w.periode) AS n FROM stat_reeks r JOIN stat_waarde w ON w.reeks = r.id WHERE r.bron = ? AND r.dataset = '47013NED' AND r.geo_code = 'NL01' AND r.categorie = '0.0.0' AND w.periode_type = 'm'",[AA_POL_BRON])[0]??[];
  return ['oudste'=>$r['o']??null,'nieuwste'=>$r['n']??null];
}
/**
 * The sync of Politie Open Data (cron): daily a check of the three datasets; while an import is open every run works on it.
 * The first complete import sets eerste_import_klaar (no push before); a later new month gives the statistics push.
 */
function aaPolSync(array $b, bool $check=true): array {
  $detail=[]; $nieuweVersie=false;
  if($check){
    foreach(['47013NED','47021NED','47008NED'] as $ds){ $m=aaPolVersie($ds); if($m){ aaPolStart($ds,$m); $detail[$ds]=$m; $nieuweVersie=true; } }
    foreach(['47022NED','47018NED','47024NED'] as $ds){ try{ if(aaPolVersie($ds))aaDb()->prepare("DELETE FROM kv WHERE `key` LIKE ?")->execute(['pol_lazy:'.$ds.':%']); }catch(Throwable $e){ $detail[$ds]='fout: '.$e->getMessage(); } }
  }
  $voor=aaPolPerioden(); $r=aaPolVerwerk(50); $na=aaPolPerioden();
  $open=array_sum($r['open']); $klaar=!$open&&$na['nieuwste']!==null;
  $res=['nieuw'=>$r['nieuw'],'gewijzigd'=>$r['gewijzigd'],'totaal'=>$r['nieuw']+$r['gewijzigd'],'detail'=>$detail+['open'=>$r['open'],'klaar'=>$r['klaar']],
    'nieuwste'=>$na['nieuwste'],'oudste'=>$na['oudste'],'gepubliceerd'=>aaPolGepubliceerd('47013NED'),'ongewijzigd'=>!$nieuweVersie&&!$r['nieuw']&&!$r['gewijzigd']];
  // While the import is open the cron comes back in 5 minutes; otherwise the next check follows the frequency (daily).
  if($open)$res['volgende_s']=300;
  if($klaar){
    $res['eerste_klaar']=true;
    if(!empty($b['state']['eerste_import_klaar'])&&$voor['nieuwste']!==null&&$na['nieuwste']>$voor['nieuwste']){
      try{ require_once __DIR__.'/databronnen-berichten.php'; aaDbStatPush('politie',$na['nieuwste']); }catch(Throwable $e){ aaDbFout(AA_POL_BRON,'push: '.$e->getMessage()); }
    }
  }
  return $res;
}

// ------------------------------------------------------------------ wards and neighbourhoods (on request, cached)

/** Figures of every ward of a municipality (or every neighbourhood of a ward) for one year from 47018NED (and 47024NED for overlast). */
function aaPolWijkTabel(string $parent, int $jaar): array {
  $k='pol_lazy:47018NED:'.$parent.':'.$jaar; $c=aaParse(aaKvGet($k),null); if(is_array($c))return $c;
  $sub=str_starts_with($parent,'GM')?'WK'.substr($parent,2,4):'BU'.substr($parent,2,6);
  $ds='47018NED'; $tot=aaPolKey($ds,'SoortMisdrijf','0.0.0'); $woon=aaPolKey($ds,'SoortMisdrijf','1.1.1');
  $rows=aaPolRows($ds,aaPolQ("substringof('$sub',WijkenEnBuurten) and (SoortMisdrijf eq '$tot' or SoortMisdrijf eq '$woon') and (Perioden eq '{$jaar}JJ00' or Perioden eq '".($jaar-1)."JJ00')",'WijkenEnBuurten,SoortMisdrijf,Perioden,GeregistreerdeMisdrijven_1'));
  $namen=aaPolDimensie($ds,'WijkenEnBuurten'); $o=[];
  foreach($rows as $r){ $code=trim((string)$r['WijkenEnBuurten']); if(!str_starts_with($code,$sub))continue; if(str_starts_with($sub,'WK')&&strlen($code)!==8)continue;
    $o[$code]??=['code'=>$code,'naam'=>$namen[$code]['titel']??$code,'misdrijven'=>null,'vorig_jaar'=>null,'woninginbraak'=>null];
    $j=(int)substr((string)$r['Perioden'],0,4); $soort=trim((string)$r['SoortMisdrijf']); $w=$r['GeregistreerdeMisdrijven_1'];
    if($soort==='0.0.0'){ if($j===$jaar)$o[$code]['misdrijven']=$w; else $o[$code]['vorig_jaar']=$w; } elseif($j===$jaar)$o[$code]['woninginbraak']=$w; }
  $o=array_values($o); usort($o,fn($a,$b)=>($b['misdrijven']??-1)<=>($a['misdrijven']??-1));
  try{ aaDbKv($k,aaJson($o)); }catch(Throwable){}
  return $o;
}
/** Monthly figures of one ward or neighbourhood (47022NED misdrijven, 47024NED overlast), cached. [categorie => [periode => waarde]] */
function aaPolWijkReeks(string $code, string $ds): array {
  $k='pol_lazy:'.$ds.':'.$code; $c=aaParse(aaKvGet($k),null); if(is_array($c))return $c;
  $key=aaPolKey($ds,'WijkenEnBuurten',$code); $o=[];
  if($ds==='47022NED'){ $cats=implode(' or ',array_map(fn($c)=>"SoortMisdrijf eq '".aaPolKey($ds,'SoortMisdrijf',$c)."'",AA_POL_KERN));
    foreach(aaPolRows($ds,aaPolQ("WijkenEnBuurten eq '$key' and ($cats)",'SoortMisdrijf,Perioden,GeregistreerdeMisdrijven_1')) as $r){ $p=aaPolPeriode((string)$r['Perioden']); if($p)$o[trim((string)$r['SoortMisdrijf'])][$p]=$r['GeregistreerdeMisdrijven_1']; } }
  else foreach(aaPolRows($ds,aaPolQ("WijkenEnBuurten eq '$key'",'Overlast,Perioden,GeregistreerdeOverlast_1')) as $r){ $p=aaPolPeriode((string)$r['Perioden']); if($p)$o[trim((string)$r['Overlast'])][$p]=$r['GeregistreerdeOverlast_1']; }
  try{ aaDbKv($k,aaJson($o)); }catch(Throwable){}
  return $o;
}
/** Ward shapes of a municipality from PDOK (CBS wijken en buurten), simplified; cached 30 days. GeoJSON features without values. */
function aaPolWijkVormen(string $gm): array {
  $k='pol_vorm:'.$gm; $r=aaKvRow($k); if($r&&aaNow()-(int)$r['at']<30*AA_DB_DAG){ $d=json_decode((string)$r['value'],true); if(is_array($d))return $d; }
  require_once __DIR__.'/stookwijzer.php';
  $f=[]; foreach(['2025','2024'] as $j){
    try{ $d=aaDbJson(AA_POL_BRON,"https://api.pdok.nl/cbs/wijken-en-buurten-$j/ogc/v1/collections/wijken/items?f=json&limit=200&gemeentecode=$gm",40); }catch(Throwable){ continue; }
    foreach($d['features']??[] as $x){ $v=aaStookVorm($x['geometry']??[]); if(!$v)continue;
      $coords=array_map(fn($poly)=>$poly,$v['p']); $f[]=['type'=>'Feature','properties'=>['code'=>(string)($x['properties']['wijkcode']??''),'naam'=>(string)($x['properties']['wijknaam']??''),
        'inwoners'=>is_numeric($x['properties']['aantal_inwoners']??null)&&(int)$x['properties']['aantal_inwoners']>=0?(int)$x['properties']['aantal_inwoners']:null,'midden'=>$v['c']],
        'geometry'=>count($coords)===1?['type'=>'Polygon','coordinates'=>$coords[0]]:['type'=>'MultiPolygon','coordinates'=>$coords]]; }
    if($f)break;
  }
  try{ aaDbKv($k,aaJson($f)); }catch(Throwable){}
  return $f;
}

// ------------------------------------------------------------------ StatBlocks

/** Period choice: [type, van, tot, label] from the request; default the last 12 published months. */
function aaPolPeriodeKeuze(array $p, ?string $nieuwste): array {
  $nieuwste??=gmdate('Y-m');
  if($p['van']&&$p['tot']&&preg_match('/^\d{4}-\d{2}/',$p['van'])&&preg_match('/^\d{4}-\d{2}/',$p['tot'])){ $v=substr($p['van'],0,7); $t=substr($p['tot'],0,7); return ['aangepast',$v,$t,aaStatLabel($v).' – '.aaStatLabel($t)]; }
  if($p['jaar']&&$p['maand']){ $m=sprintf('%04d-%02d',$p['jaar'],$p['maand']); return ['maand',$m,$m,aaStatLabel($m)]; }
  if($p['jaar']){ $v=$p['jaar'].'-01'; $t=min($p['jaar'].'-12',$nieuwste); return ['jaar',$v,$t,(string)$p['jaar'].($t<$p['jaar'].'-12'?' (t/m '.aaStatLabel($t).')':'')]; }
  $t=$nieuwste; $d=new DateTimeImmutable($t.'-01'); $v=$d->modify('-11 months')->format('Y-m');
  return ['maand',$v,$t,aaStatLabel($v).' – '.aaStatLabel($t)];
}
function aaPolVerschuif(string $ym, int $maanden): string { return (new DateTimeImmutable($ym.'-01'))->modify(($maanden>=0?'+':'').$maanden.' months')->format('Y-m'); }
function aaPolMaanden(string $van, string $tot): int { [$a,$b]=[explode('-',$van),explode('-',$tot)]; return ((int)$b[0]-(int)$a[0])*12+(int)$b[1]-(int)$a[1]+1; }

/** Monthly series of one category over a set of municipalities/areas (from the stored values). */
function aaPolReeks(string $ds, array $geo, string $cat, string $meting, string $van, string $tot): array { return aaStatSom(AA_POL_BRON,$ds,$geo,$cat,$meting,'m',$van,$tot); }
function aaPolSom(array $reeks): ?float { $s=null; foreach($reeks as $r)if($r['waarde']!==null)$s=($s??0)+$r['waarde']; return $s; }
/** The codes to sum for a requested area: CBS has NL01, PVnn, REnn and GMnnnn itself; a safety region or RAV is the sum of its municipalities. */
function aaPolGeoCodes(string $geo): array { $g=strtoupper($geo); if($g==='NL01'||preg_match('/^(PV|RE)\d\d$/',$g)||str_starts_with($g,'GM'))return [$g]; return aaDbGemeentenIn($g); }
function aaPolPunten(array $reeks, string $van, string $tot): array {
  $o=[]; for($m=$van;$m<=$tot;$m=aaPolVerschuif($m,1)){ $r=$reeks[$m]??null; $o[]=['x'=>$m,'label'=>aaStatLabel($m),'waarde'=>$r['waarde']??null,'voorlopig'=>$r['voorlopig']??false]; } return $o;
}

/** GET /v1/police/statistics?tab=… (and the aliases). */
function aaPolStatBlock(array $q): array {
  $p=aaStatParams($q); $b=aaDbBron(AA_POL_BRON);
  $geoCode=$p['geo']?:'NL01'; $geo=aaDbGeo($geoCode);
  $tab=array_key_exists($p['tab'],AA_DB_TABS['politie'])?$p['tab']:'overzicht';
  if(!$geo)return aaStatNietBeschikbaar(aaStatBlock($b,$tab,['niveau'=>'onbekend','code'=>$geoCode,'naam'=>null],['type'=>'maand','van'=>null,'tot'=>null,'label'=>'']),'Onbekend gebied: gebruik een CBS-code (NL01, PVnn, VRnn, GMnnnn, WKnnnnnn, BUnnnnnnnn).');
  $per=aaPolPerioden();
  [$type,$van,$tot,$label]=aaPolPeriodeKeuze($p,$per['nieuwste']);
  $blok=aaStatBlock($b,$tab,$geo,['type'=>$type,'van'=>$van,'tot'=>$tot,'label'=>$label]);
  $blok['filters']=['geo:land','geo:provincie','geo:veiligheidsregio','geo:eenheid','geo:gemeente','geo:wijk','geo:buurt','periode:maand','periode:jaar','periode:aangepast','categorie:soort_misdrijf','categorie:soort_overlast','vergelijk:vorige','vergelijk:vorigjaar','vergelijk:geo'];
  if($tab==='kaart'&&$geo['niveau']!=='gemeente'&&$geo['niveau']!=='wijk')return aaStatNietBeschikbaar($blok,'De kaart toont de wijken van één gemeente: kies een gemeente.');
  if($per['nieuwste']===null&&!in_array($geo['niveau'],['wijk','buurt'],true))return aaStatNietBeschikbaar($blok,'De eerste import van Politie Open Data loopt nog.');
  $kl='politie';
  // Wards and neighbourhoods: monthly figures on request (47022NED/47024NED); the comparison of wards (tab wijken) below.
  if(in_array($geo['niveau'],['wijk','buurt'],true)&&$tab!=='wijken'&&$tab!=='kaart')return aaPolWijkBlok($blok,$geo,$tab,$van,$tot);
  $codes=aaPolGeoCodes($geo['code']);
  $vgl=fn(string $v,string $t)=>$p['vergelijk']==='vorigjaar'?[aaPolVerschuif($v,-12),aaPolVerschuif($t,-12)]:[aaPolVerschuif($v,-aaPolMaanden($v,$t)),aaPolVerschuif($t,-aaPolMaanden($v,$t))];
  [$vv,$vt]=$vgl($van,$tot);
  $kern=function(string $ds,string $cat,string $meting,string $lbl,string $id)use($codes,$van,$tot,$vv,$vt,$geo,$kl){
    $nu=aaPolSom(aaPolReeks($ds,$codes,$cat,$meting,$van,$tot)); $was=aaPolSom(aaPolReeks($ds,$codes,$cat,$meting,$vv,$vt));
    return aaStatKern($id,$lbl,$nu,'aantal',$kl,$was,$geo['code']);
  };
  $lijn=function(string $ds,string $cat,string $meting,string $id,string $lbl)use($codes,$van,$tot,$vv,$vt,$p,$kl){
    $r=['id'=>$id,'label'=>$lbl,'type'=>'lijn','eenheid'=>'aantal','kleur'=>$kl,'punten'=>aaPolPunten(aaPolReeks($ds,$codes,$cat,$meting,$van,$tot),$van,$tot)];
    if($p['vergelijk']){ $r['vergelijk']=array_map(fn($x)=>['x'=>$x['x'],'label'=>$x['label'],'waarde'=>$x['waarde']],aaPolPunten(aaPolReeks($ds,$codes,$cat,$meting,$vv,$vt),$vv,$vt)); }
    return $r;
  };
  $verdeling=function(array $cats,string $id,string $lbl,string $ds='47013NED',string $meting='misdrijven')use($codes,$van,$tot){
    $items=[]; $som=0.0; foreach($cats as $c=>$naam){ $w=aaPolSom(aaPolReeks($ds,$codes,$c,$meting,$van,$tot)); $items[]=['id'=>$c,'label'=>$naam,'waarde'=>$w===null?null:(int)$w]; $som+=(float)$w; }
    foreach($items as &$i)$i['aandeel']=$som>0&&$i['waarde']!==null?round($i['waarde']/$som*100,1):null; unset($i);
    usort($items,fn($a,$b)=>($b['waarde']??-1)<=>($a['waarde']??-1));
    return ['id'=>$id,'label'=>$lbl,'type'=>'hbar','items'=>$items];
  };
  $vglGeo=function(string $ds,string $cat,string $meting)use($p,$geo,$van,$tot){
    $o=[]; foreach(array_merge([$geo['code']],$p['vergelijk_geo']) as $g){ $gg=aaDbGeo($g); if(!$gg||!aaDbGeoToegestaan($g))continue; $w=aaPolSom(aaPolReeks($ds,aaPolGeoCodes($g),$cat,$meting,$van,$tot)); $inw=aaDbInwoners($g);
      $o[]=['code'=>$gg['code'],'naam'=>$gg['naam'],'waarde'=>$w===null?null:(int)$w,'per_1000'=>$w!==null&&$inw?round($w/$inw*1000,2):null]; }
    return count($o)>1?['kolommen'=>['naam','waarde','per_1000'],'rijen'=>$o]:null;
  };
  $catNamen=[]; foreach(aaPolDimensieVeilig('47013NED','SoortMisdrijf') as $c=>$x)$catNamen[$c]=preg_replace('/^\d+(\.\d+)+\s+/','',$x['titel']);
  switch($tab){
    case 'overzicht':
      $blok['kerncijfers']=[$kern('47013NED','0.0.0','misdrijven','Geregistreerde misdrijven','misdrijven'),$kern('47021NED','0.0.0','overlast','Geregistreerde overlast','overlast'),
        $kern('47013NED','1.1.1','misdrijven','Woninginbraken','woninginbraak'),$kern('47008NED','prio1','totaal','Prio 1-meldingen','prio1')];
      $pct=aaPolPrioPct($codes,$van,$tot); $blok['kerncijfers'][]=aaStatKern('binnen15','Prio 1 binnen 15 minuten',$pct,'%',$kl,aaPolPrioPct($codes,$vv,$vt));
      $blok['reeksen']=[$lijn('47013NED','0.0.0','misdrijven','misdrijven_maand','Misdrijven per maand'),$lijn('47021NED','0.0.0','overlast','overlast_maand','Overlast per maand')];
      $blok['verdelingen']=[$verdeling(array_intersect_key($catNamen,array_flip(array_diff(AA_POL_KERN,['0.0.0']))),'soort','Per soort misdrijf')];
      break;
    case 'criminaliteit':
      $blok['kerncijfers']=[$kern('47013NED','0.0.0','misdrijven','Geregistreerde misdrijven','misdrijven')];
      $blok['reeksen']=[$lijn('47013NED','0.0.0','misdrijven','per_maand','Per maand')];
      // All 59 categories: yearly values (the year of the period end).
      $jaar=substr($tot,0,4); $alle=aaStatPerCategorie(AA_POL_BRON,'47013NED',$codes,'misdrijven',$jaar);
      if(!$alle){ $jaar=(string)((int)$jaar-1); $alle=aaStatPerCategorie(AA_POL_BRON,'47013NED',$codes,'misdrijven',$jaar); }
      unset($alle['0.0.0']); arsort($alle); $som=array_sum(array_filter($alle));
      $blok['verdelingen']=[['id'=>'soort_jaar','label'=>"Per soort misdrijf ($jaar)",'type'=>'hbar','items'=>array_values(array_map(fn($c,$w)=>['id'=>$c,'label'=>$catNamen[$c]??$c,'waarde'=>$w===null?null:(int)$w,'aandeel'=>$som>0&&$w!==null?round($w/$som*100,1):null],array_keys($alle),$alle))]];
      $blok['tabel']=$vglGeo('47013NED','0.0.0','misdrijven');
      break;
    case 'diefstal': case 'inbraken': case 'geweld':
      $cats=AA_POL_TAB_CATS[$tab];
      foreach($cats as $c=>$naam)$blok['kerncijfers'][]=$kern('47013NED',$c,'misdrijven',$naam,$c);
      foreach($cats as $c=>$naam)$blok['reeksen'][]=$lijn('47013NED',$c,'misdrijven',$c,$naam);
      $blok['verdelingen']=[$verdeling($cats,$tab,'Verdeling')];
      $blok['tabel']=$vglGeo('47013NED',array_key_first($cats),'misdrijven');
      if($tab==='inbraken')$blok['meta']['opmerking']='Pogingen tot woninginbraak zijn in deze bron meegeteld bij woninginbraak en niet apart beschikbaar.';
      break;
    case 'overlast':
      foreach(AA_POL_OVERLAST as $c=>$naam)$blok['kerncijfers'][]=$kern('47021NED',$c,'overlast',$naam,$c);
      $blok['reeksen']=[$lijn('47021NED','0.0.0','overlast','overlast','Overlast per maand')];
      $blok['verdelingen']=[$verdeling(array_diff_key(AA_POL_OVERLAST,['0.0.0'=>1]),'soort_overlast','Per soort overlast','47021NED','overlast')];
      $blok['tabel']=$vglGeo('47021NED','0.0.0','overlast');
      break;
    case 'reactietijden':
      $blok['kerncijfers']=[$kern('47008NED','prio1','totaal','Prio 1-meldingen','prio1'),aaStatKern('binnen15','Binnen 15 minuten',aaPolPrioPct($codes,$van,$tot),'%',$kl,aaPolPrioPct($codes,$vv,$vt))];
      $blok['reeksen']=[$lijn('47008NED','prio1','totaal','prio1','Prio 1-meldingen per maand'),
        ['id'=>'pct_binnen15','label'=>'% binnen 15 minuten','type'=>'lijn','eenheid'=>'%','kleur'=>$kl,'punten'=>aaPolPrioPctPunten($codes,$van,$tot)]];
      $items=[]; foreach(AA_POL_PRIO as $veld=>[$m,$lbl,$eh])if($eh==='aantal'&&$m!=='totaal'){ $w=aaPolSom(aaPolReeks('47008NED',$codes,'prio1',$m,$van,$tot)); $items[]=['id'=>$m,'label'=>$lbl,'waarde'=>$w===null?null:(int)$w]; }
      $s=array_sum(array_map(fn($i)=>(int)$i['waarde'],$items)); foreach($items as &$i)$i['aandeel']=$s>0&&$i['waarde']!==null?round($i['waarde']/$s*100,1):null; unset($i);
      $blok['verdelingen']=[['id'=>'reactietijd','label'=>'Reactietijd Prio 1','type'=>'donut','items'=>$items]];
      $blok['meta']['opmerking']='De bron geeft het aandeel binnen 15 minuten; een norm per gemeente staat er niet in.';
      break;
    case 'trends':
      $jaren=[]; foreach(aaStatSom(AA_POL_BRON,'47013NED',$codes,'0.0.0','misdrijven','j') as $j=>$r)$jaren[]=['x'=>$j,'label'=>$j,'waarde'=>$r['waarde']===null?null:(int)$r['waarde'],'voorlopig'=>$r['voorlopig']];
      $blok['reeksen'][]=['id'=>'misdrijven_jaar','label'=>'Misdrijven per jaar','type'=>'staaf','eenheid'=>'aantal','kleur'=>$kl,'punten'=>$jaren];
      foreach(['1.1.1'=>'Woninginbraak','1.2.3'=>'Fietsendiefstal','1.4.5'=>'Mishandeling','2.2.1'=>'Vernieling'] as $c=>$naam){ $pts=[]; foreach(aaStatSom(AA_POL_BRON,'47013NED',$codes,$c,'misdrijven','j') as $j=>$r)$pts[]=['x'=>$j,'label'=>$j,'waarde'=>$r['waarde']===null?null:(int)$r['waarde']]; $blok['reeksen'][]=['id'=>$c,'label'=>$naam,'type'=>'lijn','eenheid'=>'aantal','kleur'=>$kl,'punten'=>$pts]; }
      $ov=[]; foreach(aaStatSom(AA_POL_BRON,'47021NED',$codes,'0.0.0','overlast','j') as $j=>$r)$ov[]=['x'=>$j,'label'=>$j,'waarde'=>$r['waarde']===null?null:(int)$r['waarde']];
      $blok['reeksen'][]=['id'=>'overlast_jaar','label'=>'Overlast per jaar','type'=>'staaf','eenheid'=>'aantal','kleur'=>$kl,'punten'=>$ov];
      $blok['periode']=['type'=>'jaar','van'=>$jaren[0]['x']??null,'tot'=>end($jaren)['x']??null,'label'=>($jaren[0]['x']??'').' – '.(end($jaren)['x']??'')];
      if(count($jaren)>=2){ $a=$jaren[count($jaren)-1]; $v=$jaren[count($jaren)-2]; $blok['kerncijfers'][]=aaStatKern('jaar','Misdrijven '.$a['x'],$a['waarde'],'aantal',$kl,$v['waarde'],$geo['code']); }
      break;
    case 'wijken': case 'kaart':
      $gm=$geo['niveau']==='gemeente'?$geo['code']:($geo['gemeente']??null);
      if(!$gm||!in_array($geo['niveau'],['gemeente','wijk'],true))return aaStatNietBeschikbaar($blok,'Wijken en buurten: kies een gemeente (of een wijk voor de buurten).');
      $jaar=(int)min(substr($tot,0,4),(string)((int)gmdate('Y')-1)); $parent=$geo['niveau']==='wijk'&&$tab==='wijken'?$geo['code']:$gm;
      try{ $rijen=aaPolWijkTabel($parent,$jaar); }catch(Throwable $e){ return aaStatNietBeschikbaar($blok,'CBS is nu niet bereikbaar; probeer het later opnieuw.'); }
      $blok['periode']=['type'=>'jaar','van'=>(string)$jaar,'tot'=>(string)$jaar,'label'=>(string)$jaar];
      $blok['tabel']=['kolommen'=>['naam','misdrijven','vorig_jaar','woninginbraak'],'rijen'=>$rijen];
      $blok['verdelingen']=[['id'=>'per_gebied','label'=>'Misdrijven per '.(str_starts_with($parent,'GM')?'wijk':'buurt')." ($jaar)",'type'=>'hbar','items'=>array_map(fn($r)=>['id'=>$r['code'],'label'=>$r['naam'],'waarde'=>$r['misdrijven']],array_slice($rijen,0,30))]];
      if($tab==='kaart'){
        $vormen=aaPolWijkVormen($gm); $per=[]; foreach(aaPolWijkTabel($gm,$jaar) as $r)$per[$r['code']]=$r;
        if(!$vormen)return aaStatNietBeschikbaar($blok,'De wijkgrenzen (PDOK) zijn nu niet bereikbaar.');
        foreach($vormen as &$f){ $r=$per[$f['properties']['code']]??null; $f['properties']['waarde']=$r['misdrijven']??null; $f['properties']['woninginbraak']=$r['woninginbraak']??null;
          $f['properties']['per_1000']=($r['misdrijven']??null)!==null&&!empty($f['properties']['inwoners'])?round($r['misdrijven']/$f['properties']['inwoners']*1000,1):null; } unset($f);
        $blok['kaart']=['type'=>'FeatureCollection','features'=>$vormen];
        $blok['meta']['kaart_bron']='Wijkgrenzen: CBS/PDOK Wijken en Buurten (CC BY 4.0)';
      }
      break;
  }
  return $blok;
}
/** Dimension titles without throwing (empty when CBS is unreachable and nothing is cached). */
function aaPolDimensieVeilig(string $ds, string $dim): array { try{ return aaPolDimensie($ds,$dim); }catch(Throwable){ return []; } }
/** Share within 15 minutes over a period: sum(0-15) / sum(totaal), never an average of percentages. */
function aaPolPrioPct(array $codes, string $van, string $tot): ?float {
  $a=aaPolSom(aaPolReeks('47008NED',$codes,'prio1','binnen15',$van,$tot)); $t=aaPolSom(aaPolReeks('47008NED',$codes,'prio1','totaal',$van,$tot));
  return $a!==null&&$t?round($a/$t*100,1):null;
}
function aaPolPrioPctPunten(array $codes, string $van, string $tot): array {
  $a=aaPolReeks('47008NED',$codes,'prio1','binnen15',$van,$tot); $t=aaPolReeks('47008NED',$codes,'prio1','totaal',$van,$tot); $o=[];
  for($m=$van;$m<=$tot;$m=aaPolVerschuif($m,1)){ $x=$a[$m]['waarde']??null; $y=$t[$m]['waarde']??null; $o[]=['x'=>$m,'label'=>aaStatLabel($m),'waarde'=>$x!==null&&$y?round($x/$y*100,1):null]; }
  return $o;
}
/** StatBlock of one ward or neighbourhood (monthly, on request). */
function aaPolWijkBlok(array $blok, array $geo, string $tab, string $van, string $tot): array {
  try{ $m=aaPolWijkReeks($geo['code'],'47022NED'); $o=in_array($tab,['overzicht','overlast','trends'],true)?aaPolWijkReeks($geo['code'],'47024NED'):[]; }
  catch(Throwable $e){ return aaStatNietBeschikbaar($blok,'CBS is nu niet bereikbaar; probeer het later opnieuw.'); }
  $namen=aaPolDimensieVeilig('47022NED','WijkenEnBuurten'); $blok['geo']['naam']=$namen[$geo['code']]['titel']??$geo['code'];
  if(!$m&&!$o)return aaStatNietBeschikbaar($blok,'Geen cijfers voor dit gebied in de bron.');
  $laatste=$m?(string)max(array_map(fn($x)=>max(array_map('strval',array_keys($x))),array_filter($m))):$tot; if($tot>$laatste){ $tot=$laatste; $van=aaPolVerschuif($tot,-11); $blok['periode']=['type'=>'maand','van'=>$van,'tot'=>$tot,'label'=>aaStatLabel($van).' – '.aaStatLabel($tot)]; }
  $som=function(array $r)use($van,$tot){ $s=null; foreach($r as $p=>$w)if(strlen((string)$p)===7&&$p>=$van&&$p<=$tot&&$w!==null)$s=($s??0)+$w; return $s; };
  $pts=function(array $r)use($van,$tot){ $o=[]; for($x=$van;$x<=$tot;$x=aaPolVerschuif($x,1))$o[]=['x'=>$x,'label'=>aaStatLabel($x),'waarde'=>$r[$x]??null,'voorlopig'=>false]; return $o; };
  $cats=match($tab){ 'diefstal','inbraken','geweld'=>AA_POL_TAB_CATS[$tab], 'overlast'=>[], default=>['0.0.0'=>'Geregistreerde misdrijven','1.1.1'=>'Woninginbraak'] };
  foreach($cats as $c=>$naam){ $blok['kerncijfers'][]=aaStatKern($c,$naam,$som($m[$c]??[]),'aantal','politie'); $blok['reeksen'][]=['id'=>$c,'label'=>$naam,'type'=>'lijn','eenheid'=>'aantal','kleur'=>'politie','punten'=>$pts($m[$c]??[])]; }
  if($o){ $blok['kerncijfers'][]=aaStatKern('overlast','Geregistreerde overlast',$som($o['0.0.0']??[]),'aantal','politie'); $blok['reeksen'][]=['id'=>'overlast','label'=>'Overlast per maand','type'=>'lijn','eenheid'=>'aantal','kleur'=>'politie','punten'=>$pts($o['0.0.0']??[])]; }
  if($tab==='reactietijden')return aaStatNietBeschikbaar($blok,'Reactietijden zijn er per gemeente, niet per wijk of buurt.');
  return $blok;
}
