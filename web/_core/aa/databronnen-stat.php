<?php
declare(strict_types=1);
/**
 * StatBlocks of the own data (P2000, helicopters), of the imported sources (NIPV fire brigade, ambulance care), the overview
 * of all services and the list of sources (contract §2/§3). Figures from different sources are never added up.
 */
require_once __DIR__.'/databronnen.php';
require_once __DIR__.'/databronnen-berichten.php';
require_once __DIR__.'/meldingen.php';

const AA_DB_WEEKDAGEN=['ma','di','wo','do','vr','za','zo'];

// ------------------------------------------------------------------ periods of the own data (ms)

/** [van_ms, tot_ms, type, label] from jaar/maand/van/tot; default this year up to now. */
function aaDbPeriodeMs(array $p): array {
  $tz=new DateTimeZone('Europe/Amsterdam'); $nu=new DateTimeImmutable('now',$tz);
  $d=fn($s)=>preg_match('/^\d{4}-\d{2}-\d{2}$/',(string)$s)?new DateTimeImmutable($s.' 00:00:00',$tz):(preg_match('/^\d{4}-\d{2}$/',(string)$s)?new DateTimeImmutable($s.'-01 00:00:00',$tz):null);
  if($p['van']&&$p['tot']&&($a=$d($p['van']))&&($b=$d($p['tot']))){ $b=strlen($p['tot'])===7?$b->modify('+1 month'):$b->modify('+1 day');
    return [$a->getTimestamp()*1000,min($b->getTimestamp()*1000,aaNow()),'aangepast',$a->format('j-n-Y').' – '.$b->modify('-1 day')->format('j-n-Y')]; }
  if($p['jaar']&&$p['maand']){ $a=new DateTimeImmutable(sprintf('%04d-%02d-01',$p['jaar'],$p['maand']),$tz); return [$a->getTimestamp()*1000,min($a->modify('+1 month')->getTimestamp()*1000,aaNow()),'maand',aaStatLabel($a->format('Y-m'))]; }
  $j=$p['jaar']??(int)$nu->format('Y'); $a=new DateTimeImmutable("$j-01-01",$tz);
  return [$a->getTimestamp()*1000,min($a->modify('+1 year')->getTimestamp()*1000,aaNow()),'jaar',(string)$j];
}

// ------------------------------------------------------------------ P2000

/** Municipality code of a place name of a P2000 message (woonplaatsen.json), cached per name. */
function aaDbStadGemeente(?string $stad): ?string {
  static $m=null; if($m===null){ $m=[]; foreach(aaData('woonplaatsen') as $w)$m[aaPlaatsKey($w[0])]??=aaDbGemeenteCode($w[1]); }
  $k=aaPlaatsKey((string)$stad); return $k===''?null:($m[$k]??aaDbGemeenteCode($stad));
}
function aaDbP2000Rijen(int $van, int $tot, bool $landelijk, ?array $geo): array {
  $rs=aaDbRows('SELECT m.guid, m.incident, m.dienst, m.prioriteit, m.datum, m.stad, COALESCE(o.categorie, m.categorie) AS categorie, m.eenheden, m.full_melding,
    COALESCE(o.title, m.title) AS title, m.vr, m.landelijk FROM meldingen m LEFT JOIN overrides o ON o.guid = m.guid
    WHERE m.datum >= ? AND m.datum < ? AND COALESCE(o.hidden, 0) = 0'.($landelijk?'':' AND m.landelijk = 0'),[$van,$tot]);
  require_once __DIR__.'/statistiek.php';
  $o=[];
  foreach($rs as $r){ if(aaStatTelNiet($r))continue;
    if($geo){ $gm=aaDbStadGemeente($r['stad']);
      if($geo['niveau']==='veiligheidsregio'||$geo['niveau']==='ambulanceregio'){ $vr=$r['vr']!==null?sprintf('VR%02d',(int)$r['vr']):aaDbVrVan($gm); if($vr!=='VR'.substr($geo['code'],-2))continue; }
      elseif($geo['niveau']!=='land'){ if(!$gm||!in_array($gm,aaDbGemeentenIn($geo['code']),true))continue; } }
    $o[]=$r; }
  return $o;
}
function aaDbP2000Overig(string $d): bool { return !in_array($d,['politie','brandweer','ambulance'],true); }
/** GET /v1/statistics/p2000?tab=… : messages, unique incidents and deployments apart; persalarm; per hour/day/week/month/year. */
function aaDbP2000Stat(array $q): array {
  $p=aaStatParams($q); $b=aaDbBron('p2000'); $landelijk=aaDbLandelijk();
  $tab=array_key_exists($p['tab'],AA_DB_TABS['p2000'])?$p['tab']:'overzicht';
  $geoCode=$p['geo']?:($landelijk?'NL01':AA_DB_WERKGEBIED_VR); $geo=aaDbGeo($geoCode)??aaDbGeo(AA_DB_WERKGEBIED_VR);
  [$van,$tot,$type,$label]=aaDbPeriodeMs($p);
  if($tab==='trends'){ $van=(new DateTimeImmutable('@'.intdiv($tot,1000)))->modify('-24 months')->getTimestamp()*1000; $type='maand'; $label='laatste 24 maanden'; }
  $blok=aaStatBlock($b,$tab,$geo,['type'=>$type,'van'=>aaIso($van),'tot'=>aaIso($tot),'label'=>$label]);
  $blok['gepubliceerd']=null; $blok['gesynchroniseerd']=aaIso(aaNow());
  $blok['filters']=['geo:veiligheidsregio','geo:gemeente','geo:plaats','periode:jaar','periode:maand','periode:week','periode:dag','periode:aangepast','categorie:dienst','categorie:prioriteit','vergelijk:vorige','vergelijk:vorigjaar'];
  if(!$landelijk)$blok['filters']=array_values(array_diff($blok['filters'],['geo:land']));
  if(!aaDbGeoToegestaan($geo['code'],$landelijk))return aaStatNietBeschikbaar($blok,'Geen toegang tot dit gebied.');
  $sleutel='p2000|'.$tab.'|'.$geo['code'].'|'.$van.'|'.intdiv($tot,600000).'|'.(int)$landelijk.'|'.($p['vergelijk']??'').'|'.($q['plaats']??'');
  return aaStatCache($sleutel,600000,function()use($blok,$tab,$geo,$van,$tot,$landelijk,$p,$q){
    $tz=new DateTimeZone('Europe/Amsterdam');
    $rows=aaDbP2000Rijen($van,$tot,$landelijk,$geo['niveau']==='land'?null:$geo);
    if(!empty($q['plaats'])){ $pk=aaPlaatsKey((string)$q['plaats']); $rows=array_values(array_filter($rows,fn($r)=>aaPlaatsKey($r['stad'])===$pk)); }
    $filter=['politie'=>fn($r)=>$r['dienst']==='politie','brandweer'=>fn($r)=>$r['dienst']==='brandweer','ambulance'=>fn($r)=>$r['dienst']==='ambulance','overige'=>fn($r)=>aaDbP2000Overig((string)$r['dienst'])][$tab]??null;
    if($filter)$rows=array_values(array_filter($rows,$filter));
    $kleur=in_array($tab,['politie','brandweer','ambulance'],true)?$tab:'p2000';
    $tel=aaDbP2000Tel($rows,$tz,$van,$tot);
    // Comparison: the previous period of the same length, or the same period a year earlier.
    $vorige=null;
    if($p['vergelijk']){ [$vv,$vt]=$p['vergelijk']==='vorigjaar'?[$van-365*AA_DB_DAG,$tot-365*AA_DB_DAG]:[$van-($tot-$van),$van];
      $vr=aaDbP2000Rijen($vv,$vt,$landelijk,$geo['niveau']==='land'?null:$geo); if($filter)$vr=array_values(array_filter($vr,$filter)); $vorige=aaDbP2000Tel($vr,$tz,$vv,$vt); }
    $blok['kerncijfers']=[aaStatKern('berichten','P2000-berichten',$tel['berichten'],'aantal',$kleur,$vorige['berichten']??null,null,['uitleg'=>'Elke alarmering telt'] ),
      aaStatKern('incidenten','Unieke incidenten',$tel['incidenten'],'aantal',$kleur,$vorige['incidenten']??null,null,['uitleg'=>'Meerdere alarmeringen voor hetzelfde incident tellen één keer']),
      aaStatKern('inzetten','Inzetten van eenheden',$tel['inzetten'],'aantal',$kleur,$vorige['inzetten']??null,null,['uitleg'=>'Elke gealarmeerde eenheid per incident']),
      aaStatKern('persalarm','Persalarm politie',$tel['persalarm'],'aantal','politie',$vorige['persalarm']??null)];
    $lang=$tot-$van>100*AA_DB_DAG;
    $reeks=$lang?$tel['per_maand']:$tel['per_dag'];
    $blok['reeksen']=[['id'=>$lang?'per_maand':'per_dag','label'=>$lang?'Incidenten per maand':'Incidenten per dag','type'=>'staaf','eenheid'=>'aantal','kleur'=>$kleur,
      'punten'=>array_map(fn($k,$v)=>['x'=>$k,'label'=>$lang?aaStatLabel($k):$k,'waarde'=>$v,'voorlopig'=>false],array_keys($reeks),$reeks)],
      ['id'=>'per_uur','label'=>'Incidenten per uur','type'=>'staaf','eenheid'=>'aantal','kleur'=>$kleur,'punten'=>array_map(fn($h,$v)=>['x'=>(string)$h,'label'=>sprintf('%02d:00',$h),'waarde'=>$v],array_keys($tel['per_uur']),$tel['per_uur'])],
      ['id'=>'per_weekdag','label'=>'Drukste dagen','type'=>'staaf','eenheid'=>'aantal','kleur'=>$kleur,'punten'=>array_map(fn($d,$v)=>['x'=>AA_DB_WEEKDAGEN[$d],'label'=>AA_DB_WEEKDAGEN[$d],'waarde'=>$v],array_keys($tel['per_weekdag']),$tel['per_weekdag'])],
      ['id'=>'per_week','label'=>'Incidenten per week','type'=>'lijn','eenheid'=>'aantal','kleur'=>$kleur,'punten'=>array_map(fn($k,$v)=>['x'=>$k,'label'=>aaStatLabel($k),'waarde'=>$v],array_keys($tel['per_week']),$tel['per_week'])]];
    $blok['heatmap']=['x'=>array_map('strval',range(0,23)),'y'=>AA_DB_WEEKDAGEN,'waarden'=>$tel['heatmap']];
    $top=fn(array $a,int $n=15)=>array_slice($a,0,$n,true);
    $vd=fn(string $id,string $lbl,array $a,string $type='hbar')=>['id'=>$id,'label'=>$lbl,'type'=>$type,'items'=>array_map(fn($k,$v)=>['id'=>(string)$k,'label'=>(string)$k,'waarde'=>$v,'aandeel'=>array_sum($a)?round($v/array_sum($a)*100,1):null],array_keys($a),$a)];
    switch($tab){
      case 'overzicht': $blok['verdelingen']=[$vd('dienst','Per hulpdienst',$tel['per_dienst'],'donut'),$vd('soort','Meest voorkomende incidenttypen',$top($tel['per_categorie']))]; break;
      case 'prioriteiten': $blok['verdelingen']=[$vd('prioriteit','Per prioriteit',$tel['per_prioriteit'],'donut')]; foreach($tel['prio_dienst'] as $d=>$pr)$blok['verdelingen'][]=$vd('prioriteit_'.$d,'Prioriteit '.$d,$pr); break;
      case 'locaties': $blok['verdelingen']=[$vd('plaats','Per plaats',$top($tel['per_plaats'],25)),$vd('gemeente','Per gemeente',$top($tel['per_gemeente'],25)),$vd('veiligheidsregio','Per veiligheidsregio',$tel['per_vr'])]; break;
      case 'trends': $blok['reeksen']=[$blok['reeksen'][0]]; $jaren=$tel['per_jaar'];
        $blok['reeksen'][]=['id'=>'per_jaar','label'=>'Incidenten per jaar','type'=>'staaf','eenheid'=>'aantal','kleur'=>$kleur,'punten'=>array_map(fn($k,$v)=>['x'=>$k,'label'=>$k,'waarde'=>$v],array_keys($jaren),$jaren)];
        $blok['verdelingen']=[$vd('dienst','Per hulpdienst',$tel['per_dienst'],'donut')]; break;
      default: $blok['verdelingen']=[$vd('soort','Meest voorkomende incidenttypen',$top($tel['per_categorie'])),$vd('prioriteit','Per prioriteit',$tel['per_prioriteit'],'donut'),$vd('plaats','Per plaats',$top($tel['per_plaats'],15))];
    }
    $eerste=aaDbOne('SELECT MIN(datum) FROM meldingen WHERE landelijk = 0');
    $blok['meta']['gegevens_sinds']=$eerste?aaIso((int)$eerste):null;
    if($landelijk)$blok['meta']['opmerking']='Meldingen buiten het werkgebied worden 7 dagen bewaard.';
    if(!$rows)$blok['kerncijfers'][0]['status']='nul';
    return $blok;
  });
}
/** Counts of a set of P2000 rows (incidents = distinct incident; deployments = distinct unit per incident). */
function aaDbP2000Tel(array $rows, DateTimeZone $tz, int $van, int $tot): array {
  $inc=[]; $inz=[]; $pers=0; $perUur=array_fill(0,24,0); $perWd=array_fill(0,7,0); $heat=array_fill(0,7,array_fill(0,24,0));
  $perDag=[]; $perMaand=[]; $perWeek=[]; $perJaar=[]; $dienst=[]; $prio=[]; $cat=[]; $plaats=[]; $gem=[]; $vr=[]; $prioDienst=[];
  for($t=$van;$t<$tot;$t+=AA_DB_DAG){ $dt=(new DateTimeImmutable('@'.intdiv($t,1000)))->setTimezone($tz); $perDag[$dt->format('Y-m-d')]=0; $perMaand[$dt->format('Y-m')]=0; }
  foreach($rows as $r){
    $k=(string)($r['incident']?:$r['guid']); $nieuw=!isset($inc[$k]); $inc[$k]=true;
    $eh=aaParse($r['eenheden']??null,[])?:[]; foreach($eh as $e){ $c=preg_replace('/\D/','',(string)($e['code']??'')); if($c!=='')$inz[$k.'|'.$c]=true; }
    if(aaIsPersalarm(['dienst'=>$r['dienst'],'full_melding'=>$r['full_melding'],'title'=>$r['title'],'eenheden'=>$eh]))$pers++;
    if(!$nieuw)continue; // the charts count incidents, not every alert
    $dt=(new DateTimeImmutable('@'.intdiv((int)$r['datum'],1000)))->setTimezone($tz); $h=(int)$dt->format('G'); $wd=(int)$dt->format('N')-1;
    $perUur[$h]++; $perWd[$wd]++; $heat[$wd][$h]++;
    $perDag[$dt->format('Y-m-d')]=($perDag[$dt->format('Y-m-d')]??0)+1; $perMaand[$dt->format('Y-m')]=($perMaand[$dt->format('Y-m')]??0)+1;
    $w=$dt->format('o').'-W'.$dt->format('W'); $perWeek[$w]=($perWeek[$w]??0)+1; $perJaar[$dt->format('Y')]=($perJaar[$dt->format('Y')]??0)+1;
    $d=(string)($r['dienst']?:'onbekend'); $dienst[$d]=($dienst[$d]??0)+1;
    $pr=strtoupper(trim((string)$r['prioriteit'])); if($pr!==''){ $prio[$pr]=($prio[$pr]??0)+1; $prioDienst[$d][$pr]=($prioDienst[$d][$pr]??0)+1; }
    $c=trim((string)$r['categorie']); if($c!=='')$cat[$c]=($cat[$c]??0)+1;
    $s=trim((string)$r['stad']); if($s!==''){ $plaats[$s]=($plaats[$s]??0)+1; $g=aaDbStadGemeente($s); if($g){ $n=aaDbGemeente($g)['naam']??$g; $gem[$n]=($gem[$n]??0)+1; } }
    $v=$r['vr']!==null&&(int)$r['vr']>0?(AA_DB_VR_NAMEN[(int)$r['vr']]??null):(($g=aaDbStadGemeente($r['stad']))?(AA_DB_VR_NAMEN[(int)substr((string)aaDbVrVan($g),2)]??null):null);
    if($v)$vr[$v]=($vr[$v]??0)+1;
  }
  foreach([&$dienst,&$prio,&$cat,&$plaats,&$gem,&$vr] as &$a)arsort($a); unset($a); ksort($prio); ksort($perWeek); ksort($perJaar);
  return ['berichten'=>count($rows),'incidenten'=>count($inc),'inzetten'=>count($inz),'persalarm'=>$pers,'per_uur'=>$perUur,'per_weekdag'=>$perWd,'heatmap'=>$heat,'per_dag'=>$perDag,
    'per_maand'=>$perMaand,'per_week'=>$perWeek,'per_jaar'=>$perJaar,'per_dienst'=>$dienst,'per_prioriteit'=>$prio,'per_categorie'=>$cat,'per_plaats'=>$plaats,'per_gemeente'=>$gem,'per_vr'=>$vr,'prio_dienst'=>$prioDienst];
}

// ------------------------------------------------------------------ helicopters

const AA_DB_HELI_SOORTEN=['lifeliner'=>'Lifeliner en traumahelikopters','politie'=>'Politie (Zulu)','defensie'=>'Defensie','kustwacht'=>'Kustwacht','overige'=>'Overige'];
/** Remembers the kind of every aircraft id seen (from the shared ADS-B picture), so flights can be classified later. */
function aaDbHeliMetaBijwerken(): array {
  $meta=aaParse(aaKvGet('dbheli_meta'),[])?:[];
  $c=aaParse(aaKvGet('adsb_cache'),null);
  if(is_array($c)){ require_once __DIR__.'/heli-lib.php';
    foreach(array_merge($c['helikopters']??[],$c['lucht']??[]) as $h){ if(empty($h['id']))continue;
      $s=(string)($h['soort']??''); $naam=(string)($h['naam']??$h['id']);
      $soort=match(true){ $s==='trauma'=>'lifeliner', $s==='politie'=>'politie', $s==='defensie'=>'defensie', $s==='kustwacht'=>'kustwacht', default=>'overige' };
      $meta[$h['id']]=['soort'=>$soort,'naam'=>$naam,'heli'=>aaIsHeliToestel($h),'registratie'=>$h['registratie']??null,'type'=>$h['type']??null]; }
    aaDbKv('dbheli_meta',aaJson((object)$meta)); }
  return $meta;
}
/** Hourly: finished flights of the last 48 hours of positions → heli_vlucht (only helicopters). Returns [nieuw, totaal]. */
function aaDbHeliVastleggen(): array {
  require_once __DIR__.'/heli-lib.php';
  $meta=aaDbHeliMetaBijwerken(); $n=0; $t=0; $nu=aaNow();
  $ids=aaDbRows('SELECT DISTINCT heli FROM heli_posities WHERE at >= ?',[$nu-AA_SPOOR_KEEP_MS]);
  foreach($ids as $x){ $id=(string)$x['heli']; $m=$meta[$id]??null;
    $isHeli=$m?!empty($m['heli']):(bool)preg_match('/^(lifeliner|trauma|politie|zulu|medic)/',$id);
    if(!$isHeli)continue;
    $soort=$m['soort']??(str_starts_with($id,'politie')||str_starts_with($id,'zulu')?'politie':'lifeliner'); if(str_starts_with($id,'buitenland'))$soort='overige';
    $rows=array_reverse(array_map('aaPosRij',aaDbRows('SELECT * FROM heli_posities WHERE heli = ? AND at >= ? ORDER BY at DESC LIMIT 20000',[$id,$nu-AA_SPOOR_KEEP_MS])));
    foreach(aaVluchtenUit($rows,$nu) as $v){ if(empty($v['einde'])||$v['duur_min']<2)continue; $t++;
      $start=aaMs($v['start']); if(aaDbOne('SELECT 1 FROM heli_vlucht WHERE heli = ? AND start = ?',[$id,$start]))continue;
      $plek=aaDbGemeenteBij((float)$v['van']['lat'],(float)$v['van']['lon']);
      aaDbUpsert('heli_vlucht',['heli'=>$id,'start'=>$start,'eind'=>aaMs($v['einde']),'duur_min'=>(int)$v['duur_min'],'soort'=>$soort,'naam'=>$m['naam']??$id,'afstand_km'=>(float)$v['afstand_km'],
        'max_hoogte_ft'=>(int)$v['max_hoogte_ft'],'van_lat'=>(float)$v['van']['lat'],'van_lon'=>(float)$v['van']['lon'],'naar_lat'=>(float)$v['naar']['lat'],'naar_lon'=>(float)$v['naar']['lon'],
        'regio'=>$plek['veiligheidsregio']??null,'gemeente'=>$plek['naam']??null,'vastgelegd'=>$nu],['heli','start'],[]); $n++; }
  }
  return ['nieuw'=>$n,'gewijzigd'=>0,'totaal'=>$t];
}
/** GET /v1/helicopters/statistics?tab=… : observed flights (not deployments), and the P2000 trauma helicopter alerts apart. */
function aaDbHeliStat(array $q): array {
  $p=aaStatParams($q); $b=aaDbBron('helikopters'); $landelijk=aaDbLandelijk();
  $tab=array_key_exists($p['tab'],AA_DB_TABS['helikopters'])?$p['tab']:'overzicht';
  $geo=aaDbGeo($p['geo']?:'NL01')??aaDbGeo('NL01'); [$van,$tot,$type,$label]=aaDbPeriodeMs($p);
  if($tab==='trends'){ $van=(new DateTimeImmutable('@'.intdiv($tot,1000)))->modify('-24 months')->getTimestamp()*1000; $label='laatste 24 maanden'; }
  $blok=aaStatBlock($b,$tab,$geo,['type'=>$type,'van'=>aaIso($van),'tot'=>aaIso($tot),'label'=>$label]);
  $blok['filters']=['geo:land','geo:veiligheidsregio','geo:gemeente','periode:jaar','periode:maand','periode:aangepast','categorie:soort','vergelijk:vorige','vergelijk:vorigjaar'];
  if(!aaDbGeoToegestaan($geo['code'],$landelijk))return aaStatNietBeschikbaar($blok,'Geen toegang tot dit gebied.');
  $eerste=aaDbOne('SELECT MIN(start) FROM heli_vlucht');
  if(!$eerste)return aaStatNietBeschikbaar($blok,'Vluchten worden vastgelegd vanaf de invoering van deze statistiek; er is nog geen afgeronde vlucht.');
  return aaStatCache('heli|'.$tab.'|'.$geo['code'].'|'.$van.'|'.intdiv($tot,600000).'|'.($p['vergelijk']??''),600000,function()use($blok,$tab,$geo,$van,$tot,$p,$eerste){
    $w=['start >= ?','start < ?']; $a=[$van,$tot];
    if(isset(AA_DB_HELI_SOORTEN[$tab])){ $w[]='soort = ?'; $a[]=$tab; }
    if($geo['niveau']==='veiligheidsregio'){ $w[]='regio = ?'; $a[]=$geo['code']; }
    elseif($geo['niveau']!=='land'){ $namen=array_map(fn($g)=>aaDbGemeente($g)['naam'],aaDbGemeentenIn($geo['code'])); if($namen){ $w[]='gemeente IN ('.implode(',',array_fill(0,count($namen),'?')).')'; array_push($a,...$namen); } }
    $rs=aaDbRows('SELECT * FROM heli_vlucht WHERE '.implode(' AND ',$w).' ORDER BY start',$a);
    $tz=new DateTimeZone('Europe/Amsterdam'); $perDag=[]; $perMaand=[]; $perJaar=[]; $perToestel=[]; $perSoort=[]; $perRegio=[]; $duur=0; $toestellen=[];
    foreach($rs as $r){ $dt=(new DateTimeImmutable('@'.intdiv((int)$r['start'],1000)))->setTimezone($tz);
      $perDag[$dt->format('Y-m-d')]=($perDag[$dt->format('Y-m-d')]??0)+1; $perMaand[$dt->format('Y-m')]=($perMaand[$dt->format('Y-m')]??0)+1; $perJaar[$dt->format('Y')]=($perJaar[$dt->format('Y')]??0)+1;
      $perToestel[$r['naam']]=($perToestel[$r['naam']]??0)+1; $perSoort[AA_DB_HELI_SOORTEN[$r['soort']]??$r['soort']]=($perSoort[AA_DB_HELI_SOORTEN[$r['soort']]??$r['soort']]??0)+1;
      if($r['regio']){ $vn=AA_DB_VR_NAMEN[(int)substr($r['regio'],2)]??$r['regio']; $perRegio[$vn]=($perRegio[$vn]??0)+1; }
      $duur+=(int)$r['duur_min']; $toestellen[$r['heli']]=true; }
    arsort($perToestel); arsort($perSoort); arsort($perRegio);
    $vorige=null; if($p['vergelijk']){ [$vv,$vt]=$p['vergelijk']==='vorigjaar'?[$van-365*AA_DB_DAG,$tot-365*AA_DB_DAG]:[$van-($tot-$van),$van]; $a2=$a; $a2[0]=$vv; $a2[1]=$vt; $vorige=(int)aaDbOne('SELECT COUNT(*) FROM heli_vlucht WHERE '.implode(' AND ',$w),$a2); }
    $n=count($rs);
    $blok['kerncijfers']=[aaStatKern('vluchten','Waargenomen vluchten',$n,'aantal','heli',$vorige,null,['uitleg'=>'Een waargenomen vlucht is geen hulpdienstinzet']),
      aaStatKern('toestellen','Waargenomen helikopters',count($toestellen),'aantal','heli'),aaStatKern('gem_duur','Gemiddelde vluchtduur',$n?round($duur/$n,1):null,'minuten','heli'),
      aaStatKern('uren','Vlieguren',round($duur/60,1),'uur','heli')];
    if(in_array($tab,['overzicht','lifeliner'],true)){
      // Trauma helicopter alerts in P2000: deployments, counted apart (never added to the flights).
      $mr=aaDbP2000Rijen($van,$tot,false,null); require_once __DIR__.'/heli-lib.php'; $inc=[];
      foreach($mr as $r){ $m=['dienst'=>$r['dienst'],'title'=>$r['title'],'full_melding'=>$r['full_melding'],'eenheden'=>aaParse($r['eenheden'],[])?:[]]; if(aaIsHeliMelding($m))$inc[(string)($r['incident']?:$r['guid'])]=true; }
      $blok['kerncijfers'][]=aaStatKern('p2000_inzetten','Traumaheli-alarmeringen (P2000, werkgebied)',count($inc),'aantal','p2000',null,null,['bron'=>'P2000']);
    }
    // Every day/month from the first recorded flight up to now (0 = no flight observed, before that = not recorded).
    $vanaf=max($van,(int)$eerste); for($t=$vanaf;$t<$tot;$t+=AA_DB_DAG){ $dt=(new DateTimeImmutable('@'.intdiv($t,1000)))->setTimezone($tz); $perDag[$dt->format('Y-m-d')]??=0; $perMaand[$dt->format('Y-m')]??=0; }
    ksort($perDag); ksort($perMaand);
    $lang=$tot-$van>100*AA_DB_DAG; $r=$lang?$perMaand:$perDag;
    $blok['reeksen']=[['id'=>$lang?'per_maand':'per_dag','label'=>$lang?'Vluchten per maand':'Vluchten per dag','type'=>'staaf','eenheid'=>'aantal','kleur'=>'heli','punten'=>array_map(fn($k,$v)=>['x'=>$k,'label'=>$lang?aaStatLabel($k):$k,'waarde'=>$v],array_keys($r),$r)]];
    if($tab==='trends')$blok['reeksen'][]=['id'=>'per_jaar','label'=>'Vluchten per jaar','type'=>'staaf','eenheid'=>'aantal','kleur'=>'heli','punten'=>array_map(fn($k,$v)=>['x'=>$k,'label'=>$k,'waarde'=>$v],array_keys($perJaar),$perJaar)];
    $vd=fn($id,$lbl,$arr,$t='hbar')=>['id'=>$id,'label'=>$lbl,'type'=>$t,'items'=>array_map(fn($k,$v)=>['id'=>(string)$k,'label'=>(string)$k,'waarde'=>$v,'aandeel'=>$n?round($v/$n*100,1):null],array_keys($arr),$arr)];
    $blok['verdelingen']=[$vd('toestel','Meest waargenomen toestellen',array_slice($perToestel,0,15,true)),$vd('regio','Per veiligheidsregio (vertrekpunt)',$perRegio)];
    if($tab==='overzicht'||$tab==='trends')array_unshift($blok['verdelingen'],$vd('soort','Per soort',$perSoort,'donut'));
    if($tab==='vluchten')$blok['items']=array_map(fn($r)=>['heli'=>$r['heli'],'naam'=>$r['naam'],'soort'=>$r['soort'],'start'=>aaIso((int)$r['start']),'einde'=>aaIso((int)$r['eind']),'duur_min'=>(int)$r['duur_min'],
      'afstand_km'=>(float)$r['afstand_km'],'gemeente'=>$r['gemeente'],'regio'=>$r['regio']],array_slice(array_reverse($rs),0,100));
    if((int)$eerste>$van)$blok['meta']['opmerking']='De vluchtstatistiek wordt opgebouwd sinds '.aaTijdTekst((int)$eerste).': eerdere vluchten zijn niet vastgelegd. Een waargenomen vlucht is geen hulpdienstinzet.';
    if(!$n)$blok['meta']['opmerking']=($blok['meta']['opmerking']??'').' Geen vluchten waargenomen in dit gebied en deze periode.';
    $blok['meta']['gegevens_sinds']=aaIso((int)$eerste); $blok['gesynchroniseerd']=!empty($blok['gesynchroniseerd'])?$blok['gesynchroniseerd']:aaIso(aaNow());
    return $blok;
  });
}

// ------------------------------------------------------------------ fire brigade and ambulance (imported data) + locations

/** Category → [dataset, categorie] of the imported long format per tab. */
const AA_DB_IMPORT_TABS=[
  'brandweer'=>['incidenten'=>['incidenten',null],'branden'=>['incidenten','brand'],'hulpverlening'=>['incidenten','hulpverlening'],'opkomsttijden'=>['reactietijden',null],
    'materieel'=>['materieel',null],'personeel'=>['personeel',null],'bijzonder'=>['bijzonder',null],'kazernes_cijfers'=>['kazernes',null]],
  'ambulance'=>['inzetten'=>['inzetten',null],'urgenties'=>['inzetten',null],'responstijden'=>['responstijden',null],'mmt'=>['mmt',null],'rapid'=>['rapid',null],'first'=>['first',null],
    'materieel'=>['materieel',null],'personeel'=>['personeel',null]],
];
/** GET /v1/fire/statistics and /v1/ambulance/statistics. */
function aaDbImportStat(string $cat, array $q): array {
  $p=aaStatParams($q); $tabs=AA_DB_TABS[$cat]; $tab=array_key_exists($p['tab'],$tabs)?$p['tab']:'overzicht';
  $bronIds=$cat==='brandweer'?['nipv_brandweer']:['ambulancezorg','ambulance_regionaal'];
  $b=aaDbBron($bronIds[0]); $geo=aaDbGeo($p['geo']?:'NL01')??aaDbGeo('NL01');
  $blok=aaStatBlock($b,$tab,$geo,['type'=>'jaar','van'=>null,'tot'=>null,'label'=>'']);
  $blok['filters']=['geo:land','geo:veiligheidsregio','geo:gemeente','periode:jaar','categorie:soort','vergelijk:vorigjaar','vergelijk:geo'];
  if($cat==='ambulance')array_splice($blok['filters'],2,0,['geo:ambulanceregio']);
  if(!aaDbGeoToegestaan($geo['code']))return aaStatNietBeschikbaar($blok,'Geen toegang tot dit gebied.');
  // Locations (own data) work without import.
  $locTab=['kazernes'=>'brandweer','standplaatsen'=>'ambulance','kaart'=>$cat==='brandweer'?'brandweer':'ambulance','mmt'=>'mmt'][$tab]??null;
  if($locTab!==null&&($tab!=='mmt'||!aaDbHeeftImport($bronIds,'mmt'))){
    require_once __DIR__.'/databronnen-overig.php';
    $types=$tab==='mmt'?['mmt']:($tab==='kaart'&&$cat==='ambulance'?['ambulance','mmt']:[$locTab]);
    // The four MMT bases (Lifeliners) each cover a large part of the country: always the national picture.
    $lb=aaDbLocatiesBlok($types,$tab==='mmt'?aaDbGeo('NL01'):$geo,$tab);
    $uit=array_merge($blok,array_intersect_key($lb,array_flip(['bron','kerncijfers','verdelingen','kaart','items','beschikbaar','reden','gesynchroniseerd'])));
    $uit['periode']=['type'=>'aangepast','van'=>null,'tot'=>null,'label'=>'Actueel'];
    if($tab==='mmt'){ $uit['geo']=aaDbGeo('NL01'); $uit['meta']['opmerking']='De vier MMT-standplaatsen (Lifeliners) werken landelijk; ze staan altijd allemaal in deze lijst.'; }
    return $uit;
  }
  $rows=aaDbRows('SELECT r.dataset, r.categorie, r.subcategorie, r.meting, r.eenheid, r.geo_code, w.periode, w.waarde, w.voorlopig, w.gepubliceerd FROM stat_reeks r JOIN stat_waarde w ON w.reeks = r.id
    WHERE r.bron IN ('.implode(',',array_fill(0,count($bronIds),'?')).')',$bronIds);
  if(!$rows)return aaStatNietBeschikbaar($blok,(string)$b['reden']);
  [$ds,$catFilter]=$tab==='overzicht'||$tab==='trends'?[null,null]:(AA_DB_IMPORT_TABS[$cat][$tab]??[null,null]);
  if($tab==='kazernes')[$ds,$catFilter]=AA_DB_IMPORT_TABS[$cat]['kazernes_cijfers']??[null,null];
  $codes=$geo['niveau']==='land'?['NL01']:[$geo['code']];
  $sel=array_values(array_filter($rows,fn($r)=>in_array($r['geo_code'],$codes,true)&&($ds===null||$r['dataset']===$ds)&&($catFilter===null||str_starts_with((string)$r['categorie'],$catFilter))));
  // A region without its own rows: the sum of its municipalities (only for counts, never for times or percentages).
  if(!$sel&&$geo['niveau']!=='gemeente'){ $gm=aaDbGemeentenIn($geo['code']);
    $sel=array_values(array_filter($rows,fn($r)=>in_array($r['geo_code'],$gm,true)&&$r['eenheid']==='aantal'&&($ds===null||$r['dataset']===$ds)&&($catFilter===null||str_starts_with((string)$r['categorie'],$catFilter)))); }
  if(!$sel)return aaStatNietBeschikbaar($blok,'Geen geïmporteerde cijfers voor dit gebied en onderdeel.');
  $jaren=array_values(array_unique(array_column($sel,'periode'))); sort($jaren); $laatste=$p['jaar']&&in_array((string)$p['jaar'],$jaren,true)?(string)$p['jaar']:end($jaren);
  $idx=array_search($laatste,$jaren,true); $vorig=$idx>0?$jaren[$idx-1]:null;
  $blok['periode']=['type'=>aaStatPeriodeType($laatste)==='j'?'jaar':'maand','van'=>$laatste,'tot'=>$laatste,'label'=>aaStatLabel($laatste)];
  $kleur=$cat; $per=[];
  foreach($sel as $r){ $k=$r['dataset'].'|'.$r['categorie'].'|'.$r['meting'].'|'.$r['eenheid']; $per[$k]['label']=trim(($r['subcategorie']?:$r['categorie']).($r['meting']!=='aantal'&&$r['meting']!=='waarde'?' – '.$r['meting']:''));
    $per[$k]['eenheid']=$r['eenheid']; $per[$k]['w'][$r['periode']]=($per[$k]['w'][$r['periode']]??0)+($r['waarde']===null?0:(float)$r['waarde']); $per[$k]['v'][$r['periode']]=($per[$k]['v'][$r['periode']]??false)||(bool)$r['voorlopig'];
    $per[$k]['n'][$r['periode']]=($per[$k]['n'][$r['periode']]??0)+($r['waarde']===null?0:1); $blok['gepubliceerd']=$r['gepubliceerd']?aaIso((int)$r['gepubliceerd']):$blok['gepubliceerd']; }
  foreach(array_slice($per,0,12,true) as $k=>$x){ $w=($x['n'][$laatste]??0)>0?$x['w'][$laatste]:null; $vw=$vorig!==null&&($x['n'][$vorig]??0)>0?$x['w'][$vorig]:null;
    $blok['kerncijfers'][]=aaStatKern(substr(md5($k),0,10),$x['label'],$w,(string)$x['eenheid'],$kleur,$vw,$geo['code'],['voorlopig'=>(bool)($x['v'][$laatste]??false)]);
    if(!empty($x['v'][$laatste]))$blok['voorlopig']=true;
    $blok['reeksen'][]=['id'=>substr(md5($k),0,10),'label'=>$x['label'],'type'=>count($jaren)>1?'lijn':'staaf','eenheid'=>$x['eenheid'],'kleur'=>$kleur,
      'punten'=>array_map(fn($j)=>['x'=>$j,'label'=>aaStatLabel($j),'waarde'=>($x['n'][$j]??0)>0?$x['w'][$j]:null,'voorlopig'=>(bool)($x['v'][$j]??false)],$jaren)]; }
  $blok['meta']['opmerking']='Jaarcijfers: de bron publiceert per jaar; dit zijn geen actuele maandcijfers.';
  return $blok;
}
function aaDbHeeftImport(array $bronnen, string $dataset): bool { return (bool)aaDbOne('SELECT 1 FROM stat_reeks WHERE bron IN ('.implode(',',array_fill(0,count($bronnen),'?')).') AND dataset = ? LIMIT 1',array_merge($bronnen,[$dataset])); }

// ------------------------------------------------------------------ sources and overview

/** Tabs of a category with beschikbaar (what really has data or a working connection). */
function aaDbTabsVoor(string $cat, array $bronnen): array {
  $o=[]; $heeft=fn(array $ids,?string $ds=null)=>(bool)aaDbOne('SELECT 1 FROM stat_reeks WHERE bron IN ('.implode(',',array_fill(0,count($ids),'?')).')'.($ds?' AND dataset = ?':'').' LIMIT 1',$ds?array_merge($ids,[$ds]):$ids);
  $loc=fn(string $t)=>(bool)aaDbOne('SELECT 1 FROM hulpdienst_locatie WHERE type = ? AND actief = 1 LIMIT 1',[$t]);
  foreach(AA_DB_TABS[$cat] as $id=>$label){
    $b=match($cat){
      'politie'=>$id==='kaart'||$id==='wijken'?$heeft(['politie_open_data'],'47013NED'):$heeft(['politie_open_data'],$id==='overlast'?'47021NED':($id==='reactietijden'?'47008NED':'47013NED')),
      'brandweer'=>match($id){ 'kazernes','kaart'=>$loc('brandweer'), 'overzicht','trends'=>$heeft(['nipv_brandweer']), default=>$heeft(['nipv_brandweer'],AA_DB_IMPORT_TABS['brandweer'][$id][0]??$id) },
      'ambulance'=>match($id){ 'standplaatsen','kaart'=>$loc('ambulance'), 'mmt'=>$loc('mmt')||$heeft(['ambulancezorg','ambulance_regionaal'],'mmt'), 'overzicht','trends'=>$heeft(['ambulancezorg','ambulance_regionaal']),
        default=>$heeft(['ambulancezorg','ambulance_regionaal'],AA_DB_IMPORT_TABS['ambulance'][$id][0]??$id) },
      'helikopters'=>(bool)aaDbOne('SELECT 1 FROM heli_vlucht LIMIT 1'),
      'locaties'=>$id==='overzicht'||$id==='kaart'?(bool)aaDbOne('SELECT 1 FROM hulpdienst_locatie LIMIT 1'):$loc($id),
      default=>true };
    $o[]=['id'=>$id,'label'=>$label,'beschikbaar'=>$b];
  }
  return $o;
}
/** GET /v1/statistics/sources (contract §3), also the basis of the beheer list. */
function aaDbSourcesLijst(bool $beheer=false): array {
  $alle=aaDbBronnen(); $o=[];
  $catTabs=['p2000'=>'p2000','politie_open_data'=>'politie','nipv_brandweer'=>'brandweer','ambulancezorg'=>'ambulance','ambulance_regionaal'=>'ambulance','helikopters'=>'helikopters','politie_bureaus'=>'locaties','osm_posten'=>'locaties'];
  $tabCache=[];
  foreach($alle as $id=>$b){
    $st=$b['state']; $tabCat=$catTabs[$id]??null; $tabs=[];
    if($tabCat){ $tabCache[$tabCat]??=aaDbTabsVoor($tabCat,$alle); $tabs=$tabCache[$tabCat]; }
    foreach($tabs as &$t){ if(in_array($t['id'],$b['verborgen_tabs'],true)||(isset($b['features'][$t['id']])&&$b['features'][$t['id']]===false))$t['beschikbaar']=false; } unset($t);
    $heeftData=$tabs?(bool)array_filter($tabs,fn($t)=>$t['beschikbaar']):true;
    // An import source is available once it has its own figures; its category may still show tabs from other data (locations).
    $eigen=$b['type']!=='import'||(bool)aaDbOne('SELECT 1 FROM stat_reeks WHERE bron = ? LIMIT 1',[$id]);
    // A category with at least one tab with data (fire stations, ambulance posts, MMT) is shown, also before an import:
    // then gedeeltelijk:true and the reason stays in opmerking.
    $beschikbaar=$b['actief']&&!$b['verborgen']&&$heeftData&&($eigen&&$b['beschikbaar']||$b['type']==='import');
    $gedeeltelijk=$beschikbaar&&!$eigen;
    $x=['id'=>$id,'naam'=>$b['naam'],'categorie'=>$b['categorie'],'type'=>$b['type'],'url'=>$b['url'],'licentie'=>$b['licentie'],'bronvermelding'=>$b['bronvermelding'],
      'frequentie'=>aaDbFrequentieTekst($b),'frequentie_s'=>(int)$b['frequentie_s'],'actief'=>(bool)$b['actief'],'beschikbaar'=>$beschikbaar,
      'reden'=>$beschikbaar?null:($b['verborgen']?'Verborgen in het beheer':($b['reden']??(!$b['actief']?'Uitgeschakeld':null))),'verborgen'=>$b['verborgen'],'verborgen_tabs'=>$b['verborgen_tabs'],
      'gedeeltelijk'=>$gedeeltelijk,'opmerking'=>$gedeeltelijk?$b['reden']:null,
      'tabs'=>$tabs,'standaard_tab'=>(array_values(array_filter($tabs,fn($t)=>$t['beschikbaar']))[0]['id']??null),'laatste_sync'=>!empty($st['laatste_sync'])?aaIso((int)$st['laatste_sync']):null,'laatste_succes'=>!empty($st['laatste_succes'])?aaIso((int)$st['laatste_succes']):null,
      'status'=>aaDbStatusVanBron($b)['status'],'nieuwste_periode'=>$st['nieuwste_periode']??null,'oudste_periode'=>$st['oudste_periode']??null,
      'filters'=>aaDbFiltersVan($b),'regio'=>$b['regio']??null];
    if($beheer){
      $x+=['website'=>$b['website']??null,'voorwaarden'=>$b['voorwaarden']??null,'opmerking'=>$b['opmerking']??null,'datasets'=>$b['datasets']??null,'features'=>(object)$b['features'],
        'notificaties'=>$b['notificaties'],'config'=>(object)($b['config']??[]),'interval_min'=>(int)round($b['frequentie_s']/60),
        'state'=>['laatste_sync'=>isset($st['laatste_sync'])?(int)$st['laatste_sync']:null,'laatste_succes'=>isset($st['laatste_succes'])?(int)$st['laatste_succes']:null,
          'volgende_sync'=>isset($st['volgende_sync'])?(int)$st['volgende_sync']:null,'duur_ms'=>isset($st['duur_ms'])?(int)$st['duur_ms']:null,'gepubliceerd'=>isset($st['gepubliceerd'])?(int)$st['gepubliceerd']:null,
          'status'=>$st['status']??null,'fout'=>$st['fout']??null,'eerste_import_klaar'=>(bool)($st['eerste_import_klaar']??false)],
        'records_nieuw'=>(int)($st['records_nieuw']??0),'records_gewijzigd'=>(int)($st['records_gewijzigd']??0),'records_totaal'=>(int)($st['records_totaal']??0),
        'nieuwste'=>$st['nieuwste_periode']??null,'oudste'=>$st['oudste_periode']??null,
        'volgende_sync'=>!empty($st['volgende_sync'])?aaIso((int)$st['volgende_sync']):null,'duur_ms'=>isset($st['duur_ms'])?(int)$st['duur_ms']:null,
        'fouten_24u'=>(int)aaDbOne('SELECT COUNT(*) FROM databron_fout WHERE bron = ? AND at > ?',[$id,aaNow()-AA_DB_DAG])];
    }
    $o[]=$x;
  }
  return $o;
}
function aaDbFrequentieTekst(array $b): string {
  $s=(int)$b['frequentie_s']; if($b['type']==='import')return 'Handmatige import (beheer)'; if($s<=0)return $b['id']==='p2000'?'Realtime':'Eenmalig';
  return match(true){ $s<3600=>'Elke '.intdiv($s,60).' minuten', $s<86400=>'Elk uur', $s<604800=>'Dagelijks', default=>'Wekelijks' };
}
function aaDbFiltersVan(array $b): array {
  return match($b['categorie']){
    'politie'=>$b['id']==='politie_open_data'?['geo:land','geo:provincie','geo:veiligheidsregio','geo:gemeente','geo:wijk','geo:buurt','periode:maand','periode:jaar','periode:aangepast','categorie:soort_misdrijf','categorie:soort_overlast','vergelijk:vorige','vergelijk:vorigjaar','vergelijk:geo']:['geo:veiligheidsregio','geo:gemeente'],
    'brandweer'=>['geo:land','geo:veiligheidsregio','geo:gemeente','periode:jaar','vergelijk:vorigjaar'],
    'ambulance'=>['geo:land','geo:veiligheidsregio','geo:ambulanceregio','geo:gemeente','periode:jaar','vergelijk:vorigjaar'],
    'p2000'=>['geo:veiligheidsregio','geo:gemeente','geo:plaats','periode:jaar','periode:maand','periode:week','periode:dag','periode:aangepast','categorie:dienst','categorie:prioriteit','vergelijk:vorige','vergelijk:vorigjaar'],
    'helikopters'=>['geo:land','geo:veiligheidsregio','geo:gemeente','periode:jaar','periode:maand','periode:aangepast','categorie:soort','vergelijk:vorige','vergelijk:vorigjaar'],
    'locaties'=>['geo:land','geo:veiligheidsregio','geo:gemeente','categorie:type'],
    'veiligheidsregio'=>['geo:veiligheidsregio','geo:gemeente'],
    default=>[] };
}
/**
 * Status of one source: operational | degraded_performance | partial_outage | major_outage | maintenance, plus wacht_op_publicatie
 * (a yearly/monthly dataset without new figures is planned, never an outage) and niet_beschikbaar (no lawful automatic link).
 */
function aaDbStatusVanBron(array $b, ?int $now=null): array {
  $now??=aaNow(); $st=$b['state'];
  if(!$b['actief'])return ['status'=>'uit','staat'=>'ok','onbekend'=>true,'detail'=>$b['reden']??'Uitgeschakeld'];
  if(!$b['beschikbaar']||$b['type']==='html')return ['status'=>'niet_beschikbaar','staat'=>'ok','onbekend'=>true,'detail'=>$b['reden']];
  if($b['type']==='import'){ $n=(int)aaDbOne('SELECT COUNT(*) FROM stat_reeks WHERE bron = ?',[$b['id']]);
    return $n?['status'=>'wacht_op_publicatie','staat'=>'ok','detail'=>'Geïmporteerde jaarcijfers; nieuwe cijfers volgens publicatie van de bron']:['status'=>'niet_beschikbaar','staat'=>'ok','onbekend'=>true,'detail'=>$b['reden']]; }
  if(empty($st['laatste_sync']))return ['status'=>'onbekend','staat'=>'ok','onbekend'=>true,'detail'=>'Nog niet gesynchroniseerd'];
  $freq=max(300,(int)$b['frequentie_s'])*1000; $ok=(int)($st['laatste_succes']??0);
  if(($st['status']??'')==='fout'){ $sinds=$now-$ok;
    $staat=$ok&&$sinds<3*$freq?'warn':'down';
    return ['status'=>$staat==='warn'?'degraded_performance':'major_outage','staat'=>$staat,'detail'=>'Ophalen mislukt sinds '.aaTijdTekst((int)$st['laatste_sync']).($ok?'; laatste goede gegevens van '.aaTijdTekst($ok):''),'fout'=>$st['fout']??null]; }
  if(($b['maandelijks']??false)||($b['jaarlijks']??false))return ['status'=>'operational','staat'=>'ok','wacht_op_publicatie'=>($st['status']??'')==='ongewijzigd','detail'=>'Laatste controle '.aaTijdTekst((int)$st['laatste_sync']).(!empty($st['nieuwste_periode'])?', cijfers t/m '.aaStatLabel((string)$st['nieuwste_periode']):'')];
  return ['status'=>'operational','staat'=>'ok','detail'=>'Laatste synchronisatie '.aaTijdTekst((int)$st['laatste_sync'])];
}
function aaTijdTekst(int $ms): string { return (new DateTimeImmutable('@'.intdiv($ms,1000)))->setTimezone(new DateTimeZone('Europe/Amsterdam'))->format('j-n H:i'); }

/** GET /v1/statistics/overview: key figures per source, each with its own period and source; never added up. */
function aaDbOverview(array $q): array {
  $p=aaStatParams($q); $landelijk=aaDbLandelijk(); $geoCode=$p['geo']?:($landelijk?'NL01':AA_DB_WERKGEBIED_VR); $geo=aaDbGeo($geoCode)??aaDbGeo(AA_DB_WERKGEBIED_VR);
  $blok=aaStatBlock(['id'=>'overzicht','naam'=>'Alle hulpdiensten','url'=>'https://a-alerts.nl/','licentie'=>'Per bron','bronvermelding'=>'Zie de bron per kerncijfer','state'=>[]],'overzicht',$geo,['type'=>'aangepast','van'=>null,'tot'=>null,'label'=>'Per bron verschillend']);
  if(!aaDbGeoToegestaan($geo['code'],$landelijk))return aaStatNietBeschikbaar($blok,'Geen toegang tot dit gebied.');
  $kort=function(array $sb,string $doel,array $ids)use(&$blok){
    if(empty($sb['beschikbaar']))return; foreach($sb['kerncijfers'] as $k)if(in_array($k['id'],$ids,true)){
      $blok['kerncijfers'][]=$k+['doel'=>$doel,'periode'=>$sb['periode'],'bron'=>$sb['bron']['naam'],'bronvermelding'=>$sb['bron']['bronvermelding'],'gepubliceerd'=>$sb['gepubliceerd'],'gesynchroniseerd'=>$sb['gesynchroniseerd']]; } };
  $q2=['geo'=>$geo['code'],'jaar'=>$p['jaar']]+$q;
  try{ $kort(aaDbP2000Stat(['tab'=>'overzicht']+$q2),'p2000',['berichten','incidenten','persalarm']); }catch(Throwable $e){ error_log('[aa overview p2000] '.$e->getMessage()); }
  try{ require_once __DIR__.'/databronnen-politie.php'; $kort(aaPolStatBlock(['tab'=>'overzicht','geo'=>$geo['niveau']==='veiligheidsregio'||$geo['niveau']==='gemeente'||$geo['niveau']==='land'||$geo['niveau']==='provincie'?$geo['code']:'NL01']),'politie',['misdrijven','overlast','binnen15']); }catch(Throwable $e){ error_log('[aa overview politie] '.$e->getMessage()); }
  $verb=static function(string $cat):bool{ foreach(aaDbBronnen() as $b)if(($b['categorie']??'')===$cat&&empty($b['verborgen']))return false; return true; };
  if(!$verb('brandweer'))try{ $f=aaDbImportStat('brandweer',['tab'=>'incidenten']+$q2); if(empty($f['beschikbaar']))$f=aaDbImportStat('brandweer',['tab'=>'kazernes']+$q2); $kort($f,'brandweer',array_slice(array_column($f['kerncijfers'],'id'),0,3)); }catch(Throwable){}
  if(!$verb('ambulance'))try{ $a=aaDbImportStat('ambulance',['tab'=>'inzetten']+$q2); if(empty($a['beschikbaar']))$a=aaDbImportStat('ambulance',['tab'=>'standplaatsen']+$q2); $kort($a,'ambulance',array_slice(array_column($a['kerncijfers'],'id'),0,3)); }catch(Throwable){}
  if(!$verb('helikopters'))try{ $kort(aaDbHeliStat(['tab'=>'overzicht']+$q2),'helikopters',['vluchten']); }catch(Throwable $e){ error_log('[aa overview heli] '.$e->getMessage()); }
  if(!$verb('locaties'))try{ require_once __DIR__.'/databronnen-overig.php'; $l=aaDbLocatiesBlok(['politie','brandweer','ambulance','mmt'],$geo,'overzicht'); $kort($l,'locaties',array_column($l['kerncijfers'],'id')); }catch(Throwable){}
  $blok['meta']['opmerking']='Cijfers uit verschillende bronnen worden niet opgeteld: een incident kan in meerdere bronnen voorkomen en de bronnen meten over verschillende perioden.';
  return $blok;
}
