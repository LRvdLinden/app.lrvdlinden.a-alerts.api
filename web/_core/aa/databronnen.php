<?php
declare(strict_types=1);
/**
 * A-Alerts 2.1.1 – databronnen (official open data of police, fire brigade, ambulance care and the safety regions).
 * This file: the register of every source (licence, attribution, frequency, tabs), its state in the database (table databron),
 * the HTTP client with ETag/Last-Modified and retry, the sync framework (one failing source never touches another one and the
 * last good data stays), the error log, the region file (CBS codes) and the storage of statistical records.
 * Run as CLI it is the cron "databronnen" (every 5 minutes, see databronnen-cron.php).
 * No secrets here: every source is public and needs no key.
 */
require_once __DIR__.'/base.php';

const AA_DB_UA='A-Alerts/2.1 (+https://a-alerts.nl)';
const AA_DB_DAG=86400000;
const AA_DB_VR_NAMEN=[1=>'Groningen',2=>'Fryslân',3=>'Drenthe',4=>'IJsselland',5=>'Twente',6=>'Noord- en Oost-Gelderland',7=>'Gelderland-Midden',
  8=>'Gelderland-Zuid',9=>'Utrecht',10=>'Noord-Holland Noord',11=>'Zaanstreek-Waterland',12=>'Kennemerland',13=>'Amsterdam-Amstelland',14=>'Gooi en Vechtstreek',
  15=>'Haaglanden',16=>'Hollands Midden',17=>'Rotterdam-Rijnmond',18=>'Zuid-Holland Zuid',19=>'Zeeland',20=>'Midden- en West-Brabant',21=>'Brabant-Noord',
  22=>'Brabant-Zuidoost',23=>'Limburg-Noord',24=>'Zuid-Limburg',25=>'Flevoland'];
/**
 * Public channels of the 25 safety regions as checked on 16-12-2026: only VNOG has a JSON interface, Gooi en Vechtstreek an
 * incident feed, IJsselland and Brabant-Zuidoost a news feed. The others only have web pages (no feed or API): they get a
 * configuration that stays inactive until the beheer enters a feed.
 */
const AA_DB_VR_BRONNEN=[
  1=>['website'=>'https://veiligheidsregiogroningen.nl/actueel/'],2=>['website'=>'https://www.veiligheidsregiofryslan.nl/over-veiligheidsregio-fryslan/nieuwsoverzicht'],
  3=>['website'=>'https://www.vrd.nl/actueel/'],4=>['website'=>'https://www.vrijsselland.nl/nieuws','type'=>'rss','url'=>'https://www.vrijsselland.nl/feed/','soort'=>'nieuws'],
  5=>['website'=>'https://www.vrtwente.nl/actueel'],6=>['website'=>'https://www.vnog.nl/incidenten','type'=>'json','url'=>'https://www.vnog.nl/api/v1/incidents','soort'=>'incident'],
  7=>['website'=>'https://vggm.nl/'],8=>['website'=>'https://vrgz.nl/incidenten/'],9=>['website'=>'https://vru.nl/incidenten/'],10=>['website'=>'https://www.vrnhn.nl/actueel'],
  11=>['website'=>'https://www.veiligheidsregiozaanstreekwaterland.nl/'],12=>['website'=>'https://www.vrk.nl/nieuws'],13=>['website'=>'https://www.vraa.nl/'],
  14=>['website'=>'https://www.vrgooienvechtstreek.nl/incidenten/','type'=>'rss','url'=>'https://www.vrgooienvechtstreek.nl/incidenten/feed/','soort'=>'incident'],
  15=>['website'=>'https://www.vrh.nl/nieuws'],16=>['website'=>'https://www.vrhm.nl/'],17=>['website'=>'https://vr-rr.nl/'],18=>['website'=>'https://www.zhzveilig.nl/'],
  19=>['website'=>'https://www.veiligheidsregiozeeland.nl/nieuws'],20=>['website'=>'https://www.vrmwb.nl/actueel'],21=>['website'=>'https://www.vrbn.nl/nieuws'],
  22=>['website'=>'https://www.vrbzo.nl/actueel/','type'=>'rss','url'=>'https://www.vrbzo.nl/actueel/feed/','soort'=>'nieuws'],
  23=>['website'=>'https://www.vrln.nl/nieuws'],24=>['website'=>'https://www.vrzl.nl/'],25=>['website'=>'https://www.veiligheidsregioflevoland.nl/actueel/'],
];

// ------------------------------------------------------------------ the register

/** Tabs per statistics category (id => label), in the order of the contract. */
const AA_DB_TABS=[
  'p2000'=>['overzicht'=>'Overzicht','politie'=>'Politie','brandweer'=>'Brandweer','ambulance'=>'Ambulance','overige'=>'Overige','prioriteiten'=>'Prioriteiten','locaties'=>'Locaties','trends'=>'Trends'],
  'politie'=>['overzicht'=>'Overzicht','criminaliteit'=>'Criminaliteit','diefstal'=>'Diefstal','inbraken'=>'Inbraken','geweld'=>'Geweld','overlast'=>'Overlast','reactietijden'=>'Reactietijden',
    'wijken'=>'Wijken en buurten','trends'=>'Trends','kaart'=>'Kaart'],
  'brandweer'=>['overzicht'=>'Overzicht','incidenten'=>'Incidenten','branden'=>'Branden','hulpverlening'=>'Hulpverlening','opkomsttijden'=>'Opkomsttijden','kazernes'=>'Kazernes',
    'materieel'=>'Materieel','personeel'=>'Personeel','bijzonder'=>'Bijzondere incidenten','trends'=>'Trends','kaart'=>'Kaart'],
  'ambulance'=>['overzicht'=>'Overzicht','inzetten'=>'Inzetten','urgenties'=>'Urgenties','responstijden'=>'Responstijden','mmt'=>'MMT','rapid'=>'Rapid responders','first'=>'First responders',
    'standplaatsen'=>'Standplaatsen','materieel'=>'Materieel','personeel'=>'Personeel','trends'=>'Trends','kaart'=>'Kaart'],
  'helikopters'=>['overzicht'=>'Overzicht','lifeliner'=>'Lifeliner','politie'=>'Politie','defensie'=>'Defensie','kustwacht'=>'Kustwacht','overige'=>'Overige','vluchten'=>'Vluchten','trends'=>'Trends'],
  'locaties'=>['overzicht'=>'Overzicht','politie'=>'Politie','brandweer'=>'Brandweer','ambulance'=>'Ambulance','mmt'=>'MMT','kaart'=>'Kaart'],
];

/**
 * Every source with its fixed facts. frequentie_s is the default interval (beheer can change it). status: the component on
 * the status page. jaarlijks: a source that publishes once a year (never "down" because there are no new figures).
 */
function aaDbRegister(): array {
  static $r=null; if($r!==null)return $r;
  $cbs='CC BY 4.0'; $pol='Bron: Politie / CBS (data.politie.nl)';
  $r=[
    'p2000'=>['naam'=>'P2000','categorie'=>'p2000','type'=>'stream','url'=>'https://a-alerts.nl/','licentie'=>'Eigen verwerking van openbare P2000-berichten',
      'bronvermelding'=>'Bron: P2000 (eigen verwerking A-Alerts)','frequentie_s'=>0,'actief'=>true,'status'=>'p2000','intern'=>true],
    'politie_open_data'=>['naam'=>'Politie Open Data (CBS)','categorie'=>'politie','type'=>'odata','url'=>'https://data.politie.nl/','licentie'=>$cbs,'bronvermelding'=>$pol,
      'frequentie_s'=>86400,'actief'=>true,'status'=>'politie_open_data','maandelijks'=>true,
      'datasets'=>['47013NED'=>'Geregistreerde misdrijven per gemeente','47021NED'=>'Geregistreerde overlast per gemeente','47008NED'=>'Reactietijd Prio 1-meldingen',
        '47022NED'=>'Misdrijven per wijk en buurt (maand)','47018NED'=>'Misdrijven per wijk en buurt (jaar)','47024NED'=>'Overlast per wijk en buurt'],
      'voorwaarden'=>['commercieel'=>true,'automatisch'=>true,'opslaan'=>true,'herpubliceren'=>true,'rate_limit'=>'Max. 10.000 rijen per verzoek (CBS OData); geen sleutel','bewaartermijn'=>'Geen']],
    'politie_api'=>['naam'=>'Politie API','categorie'=>'politie','type'=>'api','url'=>'https://api.politie.nl/v4/nieuws','licentie'=>'CC0 1.0 (politie.nl API)',
      'bronvermelding'=>'Bron: politie.nl','frequentie_s'=>300,'actief'=>true,'status'=>'politie_api',
      'voorwaarden'=>['commercieel'=>true,'automatisch'=>true,'opslaan'=>true,'herpubliceren'=>true,'rate_limit'=>'Max. 25 berichten per verzoek','bewaartermijn'=>'Ingetrokken berichten tijdig verwijderen'],
      'opmerking'=>'Nieuws en politiebureaus werken; vermist, gezocht en urgentpolitiebericht geven HTTP 500 (16-12-2026), die komen uit de RSS-feeds.'],
    'politie_rss'=>['naam'=>'Politie RSS','categorie'=>'politie','type'=>'rss','url'=>'https://www.politie.nl/rss','licentie'=>'Openbare RSS-feeds van politie.nl',
      'bronvermelding'=>'Bron: politie.nl','frequentie_s'=>300,'actief'=>true,'status'=>'politie_rss',
      'voorwaarden'=>['commercieel'=>true,'automatisch'=>true,'opslaan'=>true,'herpubliceren'=>true,'rate_limit'=>'Feeds 10 minuten gecachet; ~10 items per feed','bewaartermijn'=>'Ingetrokken zaken tijdig verwijderen']],
    'politie_mik'=>['naam'=>'Politie Misdaad in Kaart','categorie'=>'politie','type'=>'html','url'=>'https://www.politie.nl/mijn-buurt/misdaad-in-kaart','licentie'=>'Geen open licentie',
      'bronvermelding'=>'Bron: politie.nl','frequentie_s'=>0,'actief'=>false,'status'=>'politie_mik','beschikbaar'=>false,
      'reden'=>'Misdaad in Kaart heeft geen openbare API of feed; de pagina laadt gegevens via een interne, niet-gedocumenteerde interface. De kaart gebruikt daarom de wijk- en buurtcijfers van Politie Open Data.'],
    'politie_bureaus'=>['naam'=>'Politiebureaus (politie API)','categorie'=>'locaties','type'=>'api','url'=>'https://api.politie.nl/v4/politiebureaus/all','licentie'=>'CC0 1.0',
      'bronvermelding'=>'Bron: politie.nl','frequentie_s'=>604800,'actief'=>true,'status'=>'hulpdienstlocaties'],
    'osm_posten'=>['naam'=>'Kazernes en ambulanceposten (OpenStreetMap)','categorie'=>'locaties','type'=>'intern','url'=>'https://www.openstreetmap.org/','licentie'=>'ODbL 1.0',
      'bronvermelding'=>'© OpenStreetMap-bijdragers','frequentie_s'=>604800,'actief'=>true,'status'=>'hulpdienstlocaties'],
    'nipv_brandweer'=>['naam'=>'NIPV Brandweer kerncijfers','categorie'=>'brandweer','type'=>'import','url'=>'https://kerncijfers.nipv.nl/viewer/','licentie'=>$cbs,
      'bronvermelding'=>'Bron: NIPV, Kerncijfers Veiligheidsregio\'s','frequentie_s'=>604800,'actief'=>true,'status'=>'nipv','jaarlijks'=>true,
      'datasets'=>['incidenten'=>'Brandweerincidenten (vanaf 2019)','reactietijden'=>'Reactie- en opkomsttijden (vanaf 2019)','kazernes'=>'Kazernes (vanaf 2018)',
        'materieel'=>'Materieel (vanaf 2023)','personeel'=>'Personeel (vanaf 2021)','bijzonder'=>'Bijzondere incidenten'],
      'reden'=>'Wacht op import uit de NIPV-kerncijfers: de Swing-viewer heeft geen openbare API (de OData-dienst vraagt een login); export als CSV of Excel kan via het beheer worden ingelezen.',
      'voorwaarden'=>['commercieel'=>true,'automatisch'=>false,'opslaan'=>true,'herpubliceren'=>true,'rate_limit'=>'n.v.t. (handmatige export)','bewaartermijn'=>'Geen']],
    'ambulancezorg'=>['naam'=>'Ambulancezorg Nederland (Sectorkompas)','categorie'=>'ambulance','type'=>'import','url'=>'https://sectorkompas.ambulancezorg.nl/','licentie'=>'Alle rechten voorbehouden',
      'bronvermelding'=>'Bron: Ambulancezorg Nederland','frequentie_s'=>604800,'actief'=>true,'status'=>'ambulancezorg','jaarlijks'=>true,
      'datasets'=>['inzetten'=>'Inzetten per urgentie','responstijden'=>'Responstijden','personeel'=>'Personeel','materieel'=>'Materieel','mmt'=>'MMT-inzetten','first'=>'First responders','rapid'=>'Rapid responders'],
      'reden'=>'Geen open data: het Sectorkompas staat onder "alle rechten voorbehouden" en heeft geen API of download. Cijfers alleen via een import in het beheer, met toestemming of uit een openbaar rapport.',
      'voorwaarden'=>['commercieel'=>false,'automatisch'=>false,'opslaan'=>false,'herpubliceren'=>false,'rate_limit'=>'n.v.t.','bewaartermijn'=>'n.v.t.']],
    'ambulance_regionaal'=>['naam'=>'Regionale ambulancevoorzieningen (RAV)','categorie'=>'ambulance','type'=>'import','url'=>'https://wittekruis.nl/','licentie'=>'Per RAV-rapport',
      'bronvermelding'=>'Bron: regionale ambulancevoorziening','frequentie_s'=>604800,'actief'=>true,'status'=>'ambulance_regionaal','jaarlijks'=>true,
      'datasets'=>['inzetten'=>'Inzetten per gemeente','responstijden'=>'Responstijden per gemeente'],
      'reden'=>'De RAV-rapporten zijn PDF\'s (beeld, geen tekst) zonder open licentie; cijfers alleen via een import in het beheer.'],
    'helikopters'=>['naam'=>'Helikoptergegevens (ADS-B)','categorie'=>'helikopters','type'=>'intern','url'=>'https://a-alerts.nl/','licentie'=>'ODbL 1.0 (ADS-B-netwerken)',
      'bronvermelding'=>'Bron: eigen waarnemingen uit open ADS-B','frequentie_s'=>3600,'actief'=>true,'status'=>'heli'],
    'cbs_gebieden'=>['naam'=>'CBS Gebieden in Nederland','categorie'=>'regio','type'=>'odata','url'=>'https://opendata.cbs.nl/','licentie'=>$cbs,'bronvermelding'=>'Bron: CBS',
      'frequentie_s'=>0,'actief'=>true,'status'=>'statistieken_api','intern'=>true],
  ];
  foreach(AA_DB_VR_NAMEN as $nr=>$naam){
    $c=AA_DB_VR_BRONNEN[$nr]; $id=sprintf('vr%02d',$nr); $heeft=!empty($c['url']);
    $r[$id]=['naam'=>'Veiligheidsregio '.$naam,'categorie'=>'veiligheidsregio','type'=>$c['type']??'html','url'=>$c['url']??$c['website'],'website'=>$c['website'],
      'licentie'=>'Openbare berichten van de veiligheidsregio','bronvermelding'=>'Bron: Veiligheidsregio '.$naam,'frequentie_s'=>300,'actief'=>$heeft,
      'status'=>$nr===6?'vnog':'veiligheidsregios','regio'=>sprintf('VR%02d',$nr),'soort'=>$c['soort']??'incident',
      'reden'=>$heeft?null:'Geen feed of API: alleen een webpagina ('.$c['website'].'). Activeer zodra er een openbare feed is.'];
  }
  foreach($r as $id=>&$b){ $b['id']=$id; $b+=['beschikbaar'=>true,'reden'=>null,'jaarlijks'=>false,'maandelijks'=>false,'intern'=>false]; } unset($b);
  return $r;
}

// ------------------------------------------------------------------ database helpers (MariaDB and the SQLite of the tests)

function aaDbSqlite(): bool { return aaDb()->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'; }
/** INSERT ... ON DUPLICATE KEY UPDATE (MariaDB) or ON CONFLICT (SQLite). $update: the columns to overwrite. */
function aaDbUpsert(string $tabel, array $rij, array $sleutel, ?array $update=null): void {
  $cols=array_keys($rij); $update??=array_values(array_diff($cols,$sleutel));
  $sql='INSERT INTO '.$tabel.' ('.implode(', ',$cols).') VALUES ('.implode(',',array_fill(0,count($cols),'?')).')';
  if($update){
    $sql.=aaDbSqlite()?' ON CONFLICT('.implode(', ',$sleutel).') DO UPDATE SET '.implode(', ',array_map(fn($c)=>"$c = excluded.$c",$update))
      :' ON DUPLICATE KEY UPDATE '.implode(', ',array_map(fn($c)=>"$c = VALUES($c)",$update));
  }elseif(aaDbSqlite())$sql=preg_replace('/^INSERT/','INSERT OR IGNORE',$sql); else $sql=preg_replace('/^INSERT/','INSERT IGNORE',$sql);
  aaDb()->prepare($sql)->execute(array_values($rij));
}
/** kv write that works on MariaDB and on the SQLite of the tests (same row as aaKvSet). */
function aaDbKv(string $key, string $value): void { aaDbUpsert('kv',['`key`'=>$key,'value'=>$value,'at'=>aaNow()],['`key`']); }
function aaDbRows(string $sql, array $args=[]): array { $q=aaDb()->prepare($sql); $q->execute($args); return $q->fetchAll(PDO::FETCH_ASSOC); }
function aaDbOne(string $sql, array $args=[]): mixed { $q=aaDb()->prepare($sql); $q->execute($args); return $q->fetchColumn(); }

// ------------------------------------------------------------------ source state

/** One source: the register merged with the state and beheer settings in the database. */
function aaDbBron(string $id): ?array {
  $reg=aaDbRegister()[$id]??null; if(!$reg)return null;
  $row=null; try{ $q=aaDb()->prepare('SELECT * FROM databron WHERE id = ?'); $q->execute([$id]); $row=$q->fetch(PDO::FETCH_ASSOC)?:null; }catch(Throwable){}
  return aaDbBronUit($reg,$row);
}
function aaDbBronUit(array $reg, ?array $row): array {
  $b=$reg; $b['state']=$row??[]; $cfg=[];
  if($row){
    if($row['actief']!==null)$b['actief']=(bool)(int)$row['actief'];
    if($row['frequentie_s']!==null)$b['frequentie_s']=(int)$row['frequentie_s'];
    $cfg=aaParse($row['config']??null,[]); if(is_array($cfg)&&$cfg){ $b['config']=$cfg; foreach(['url','type','soort'] as $k)if(!empty($cfg[$k]))$b[$k]=$cfg[$k]; }
    if(!empty($cfg['url'])&&$b['categorie']==='veiligheidsregio')$b['reden']=null;
  }
  $b['features']=aaParse($row['features']??null,[])?:[];
  // Beheer: hide the whole source or single tabs in apps and website (kept in config).
  // Statistics pages for fire, ambulance, helicopters and locations are hidden by default (owner's choice, 16-12-2026); the beheer can turn them back on.
  $cfgV=(isset($cfg)&&is_array($cfg))?$cfg:[];
  $b['verborgen']=array_key_exists('verborgen',$cfgV)?!empty($cfgV['verborgen']):in_array($b['categorie'],['brandweer','ambulance','helikopters','locaties','veiligheidsregio'],true); $b['verborgen_tabs']=array_values(array_filter((array)($cfgV['verborgen_tabs']??[]),'is_string'));
  $b['notificaties']=$row===null||$row['notificaties']===null?false:(bool)(int)$row['notificaties'];
  return $b;
}
/** Every source (one query). */
function aaDbBronnen(): array {
  $rows=[]; try{ foreach(aaDb()->query('SELECT * FROM databron')->fetchAll(PDO::FETCH_ASSOC) as $r)$rows[$r['id']]=$r; }catch(Throwable){}
  $o=[]; foreach(aaDbRegister() as $id=>$reg)$o[$id]=aaDbBronUit($reg,$rows[$id]??null); return $o;
}
function aaDbState(string $id, array $velden): void {
  $velden['updated_at']=aaNow(); $velden=['id'=>$id]+$velden;
  aaDbUpsert('databron',$velden,['id']);
}
/** The source is switched on and its next sync is due (or forced). */
function aaDbDue(array $b, int $now, bool $forceer=false): bool {
  if(!$b['actief']||!empty($b['intern']))return false;
  if($forceer)return true;
  $v=(int)($b['state']['volgende_sync']??0); return $v===0||$now>=$v;
}

// ------------------------------------------------------------------ error log and sync history

function aaDbFout(string $bron, string $bericht, mixed $context=null, string $niveau='fout'): void {
  try{ aaDb()->prepare('INSERT INTO databron_fout (bron, at, niveau, bericht, context) VALUES (?,?,?,?,?)')
    ->execute([$bron,aaNow(),$niveau,mb_substr($bericht,0,1000),$context===null?null:mb_substr(is_string($context)?$context:aaJson($context),0,20000)]); }
  catch(Throwable $e){ error_log('[aa databron fout] '.$bron.' '.$bericht); }
}
/**
 * Runs one sync of a source: records the run, catches every error (the source gets status "fout" and keeps its data), and
 * sets the next run. $fn returns ['nieuw','gewijzigd','totaal', optional 'nieuwste','oudste','gepubliceerd','etag','last_modified','ongewijzigd','http','detail','volgende_s'].
 */
function aaDbSync(string $id, string $soort, callable $fn): array {
  $b=aaDbBron($id); if(!$b)return ['ok'=>false,'fout'=>'onbekende bron'];
  $start=aaNow(); $sid=null;
  try{ aaDb()->prepare('INSERT INTO databron_sync (bron, soort, start) VALUES (?,?,?)')->execute([$id,$soort,$start]); $sid=(int)aaDb()->lastInsertId(); }catch(Throwable){}
  $res=['nieuw'=>0,'gewijzigd'=>0,'totaal'=>0]; $ok=false; $fout=null;
  try{ $r=$fn($b); if(is_array($r))$res=$r+$res; $ok=true; }
  catch(Throwable $e){ $fout=mb_substr($e->getMessage(),0,500); aaDbFout($id,$fout,['soort'=>$soort]); }
  $eind=aaNow(); $freq=max(60,(int)($res['volgende_s']??$b['frequentie_s']??300));
  // After a failure: try again sooner (but at most every 5 minutes), never hammering the source.
  $volgende=$ok?$eind+$freq*1000:$eind+min($freq,max(300,intdiv($freq,4)))*1000;
  $st=['laatste_sync'=>$start,'volgende_sync'=>$volgende,'duur_ms'=>$eind-$start,'status'=>$ok?(!empty($res['ongewijzigd'])?'ongewijzigd':'ok'):'fout','fout'=>$ok?null:$fout];
  if($ok){
    $st+=['laatste_succes'=>$eind,'records_nieuw'=>(int)$res['nieuw'],'records_gewijzigd'=>(int)$res['gewijzigd']];
    if(!empty($res['totaal']))$st['records_totaal']=(int)$res['totaal'];
    foreach(['nieuwste'=>'nieuwste_periode','oudste'=>'oudste_periode','gepubliceerd'=>'gepubliceerd','etag'=>'etag','last_modified'=>'last_modified'] as $k=>$col)if(isset($res[$k])&&$res[$k]!=='')$st[$col]=$res[$k];
    if(!empty($res['eerste_klaar']))$st['eerste_import_klaar']=1;
  }
  try{ aaDbState($id,$st); }catch(Throwable $e){ error_log('[aa databron state] '.$e->getMessage()); }
  if($sid){ try{ aaDb()->prepare('UPDATE databron_sync SET eind = ?, ok = ?, records_nieuw = ?, records_gewijzigd = ?, records_totaal = ?, http_status = ?, fout = ?, detail = ? WHERE id = ?')
      ->execute([$eind,$ok?1:0,(int)$res['nieuw'],(int)$res['gewijzigd'],(int)$res['totaal'],isset($res['http'])?(int)$res['http']:null,$fout,isset($res['detail'])?mb_substr(aaJson($res['detail']),0,20000):null,$sid]); }catch(Throwable){} }
  return ['ok'=>$ok,'fout'=>$fout,'duur_ms'=>$eind-$start]+$res;
}

// ------------------------------------------------------------------ HTTP (ETag, Last-Modified, retry)

/** Test hook: the tests put a callable in $GLOBALS['aaDbHttpTest'] (url, headers) => [status, body, headers]. */
function aaDbHttp(string $url, string $accept='application/json', array $cond=[], int $timeout=25, int $pogingen=2): array {
  if(isset($GLOBALS['aaDbHttpTest']))return ($GLOBALS['aaDbHttpTest'])($url,$cond);
  $p=parse_url($url); if(($p['scheme']??'')!=='https'||empty($p['host']))throw new RuntimeException('Alleen https-bronnen');
  $laatste='';
  for($i=0;$i<$pogingen;$i++){
    if($i>0)usleep(800000*$i);
    $hdr=[]; $ch=curl_init($url);
    $h=['Accept: '.$accept,'User-Agent: '.AA_DB_UA]; if(!empty($cond['etag']))$h[]='If-None-Match: '.$cond['etag']; if(!empty($cond['last_modified']))$h[]='If-Modified-Since: '.$cond['last_modified'];
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_MAXREDIRS=>3,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>$timeout,CURLOPT_ENCODING=>'',
      CURLOPT_HTTPHEADER=>$h,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_REDIR_PROTOCOLS=>CURLPROTO_HTTPS,
      CURLOPT_HEADERFUNCTION=>function($c,$line)use(&$hdr){ $kv=explode(':',$line,2); if(count($kv)===2)$hdr[strtolower(trim($kv[0]))]=trim($kv[1]); return strlen($line); }]);
    $body=curl_exec($ch); $st=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); $err=curl_errno($ch)?curl_error($ch):''; curl_close($ch);
    if($body!==false&&$st>0&&$st<500&&$st!==429)return [$st,(string)$body,$hdr];
    $laatste=$err!==''?$err:'HTTP '.$st;
    if($st===429)break; // never retry a rate limit in the same run
  }
  throw new RuntimeException('Bron onbereikbaar: '.$laatste);
}
/** GET that must answer 200 (or 304 with $cond); keeps a sample of the last response for the beheer ("API-response bekijken"). */
function aaDbGet(string $bron, string $url, string $accept='application/json', array $cond=[], int $timeout=25, bool $voorwaardelijk=false): array {
  // Conditional GET: the ETag/Last-Modified of the previous answer of this address; 304 = nothing new (no download).
  $ck='dbetag:'.substr(sha1($url),0,32);
  if($voorwaardelijk&&!$cond){ $c=aaParse(aaKvGet($ck),null); if(is_array($c))$cond=$c; }
  [$st,$body,$hdr]=aaDbHttp($url,$accept,$cond,$timeout);
  if($st===304)return [304,'',$hdr];
  if($voorwaardelijk&&$st===200&&(!empty($hdr['etag'])||!empty($hdr['last-modified']))){ try{ aaDbKv($ck,aaJson(['etag'=>$hdr['etag']??null,'last_modified'=>$hdr['last-modified']??null])); }catch(Throwable){} }
  if($st!==200)throw new RuntimeException("HTTP $st voor ".parse_url($url,PHP_URL_HOST).parse_url($url,PHP_URL_PATH));
  try{ aaDbKv('dbresp:'.$bron,aaJson(['at'=>aaIso(aaNow()),'url'=>$url,'status'=>$st,'content_type'=>$hdr['content-type']??null,'etag'=>$hdr['etag']??null,
    'last_modified'=>$hdr['last-modified']??null,'bytes'=>strlen($body),'voorbeeld'=>mb_substr($body,0,20000)])); }catch(Throwable){}
  return [$st,$body,$hdr];
}
function aaDbJson(string $bron, string $url, int $timeout=25): mixed {
  [, $body]=aaDbGet($bron,$url,'application/json',[],$timeout); $d=json_decode($body,true);
  if($d===null&&trim($body)!=='null')throw new RuntimeException('Geen geldige JSON van '.parse_url($url,PHP_URL_HOST));
  return $d;
}

// ------------------------------------------------------------------ regions (CBS codes)

/** data/regios.json (tools/regios_maken.py, CBS Gebieden in Nederland). */
function aaDbRegios(): array { static $r=null; return $r??=json_decode((string)file_get_contents(__DIR__.'/data/regios.json'),true)?:['gemeenten'=>[],'provincies'=>[],'veiligheidsregios'=>[],'eenheden'=>[]]; }
function aaDbGemeente(string $code): ?array { static $m=null; if($m===null){$m=[];foreach(aaDbRegios()['gemeenten'] as $g)$m[$g['code']]=$g;} return $m[$code]??null; }
/** Municipality code for a name (case and accents ignored, "Den Haag" = 's-Gravenhage). */
function aaDbGemeenteCode(?string $naam): ?string {
  static $m=null;
  if($m===null){ $m=[]; foreach(aaDbRegios()['gemeenten'] as $g)$m[aaDbSleutel($g['naam'])]=$g['code']; $m['den haag']=$m[aaDbSleutel("'s-Gravenhage")]??null; $m['den bosch']=$m[aaDbSleutel("'s-Hertogenbosch")]??null; }
  $k=aaDbSleutel((string)$naam); return $k===''?null:($m[$k]??null);
}
function aaDbSleutel(string $s): string {
  $s=class_exists('Normalizer')?(string)Normalizer::normalize($s,Normalizer::FORM_KD):$s; $s=(string)preg_replace('/\p{Mn}/u','',$s);
  $s=mb_strtolower(trim($s)); $s=(string)preg_replace('/\s*\((gem|gld|nh|zh|l|li|nb|o|u|fr|gr|dr|fl|z|ov)\.?\)\s*$/u','',$s);
  return trim((string)preg_replace('/[^a-z0-9\']+/u',' ',str_replace('-',' ',$s)));
}
/** Municipality for a point: nearest place (woonplaatsen.json) → its municipality. */
function aaDbGemeenteBij(?float $lat, ?float $lon): ?array {
  if($lat===null||$lon===null)return null; $p=aaPlaatsBij($lat,$lon); if(!$p)return null;
  $code=aaDbGemeenteCode($p['gemeente']); return $code?aaDbGemeente($code)+['plaats'=>$p['plaats']]:null;
}
/** Safety region code (VRnn) of a municipality code. */
function aaDbVrVan(?string $gm): ?string { return $gm?(aaDbGemeente($gm)['veiligheidsregio']??null):null; }
/** Every municipality code in a region (NL01, PVnn, VRnn, RAVnn, REnn, GMnnnn). */
function aaDbGemeentenIn(string $geo): array {
  $geo=strtoupper($geo); $veld=match(true){ str_starts_with($geo,'PV')=>'provincie', str_starts_with($geo,'VR')=>'veiligheidsregio', str_starts_with($geo,'RAV')=>'veiligheidsregio', str_starts_with($geo,'RE')=>'eenheid', default=>null };
  if($geo==='NL01'||$geo==='NL')return array_column(aaDbRegios()['gemeenten'],'code');
  if(str_starts_with($geo,'GM'))return aaDbGemeente($geo)?[$geo]:[];
  if(str_starts_with($geo,'RAV'))$geo='VR'.substr($geo,3);
  if($veld===null)return [];
  return array_values(array_map(fn($g)=>$g['code'],array_filter(aaDbRegios()['gemeenten'],fn($g)=>$g[$veld]===$geo)));
}
/** Name and level of a code; null when unknown. */
function aaDbGeo(string $code): ?array {
  $c=strtoupper(trim($code)); if($c===''||$c==='NL'||$c==='NL01')return ['niveau'=>'land','code'=>'NL01','naam'=>'Nederland'];
  $zoek=function(string $lijst,string $c){ foreach(aaDbRegios()[$lijst] as $x)if($x['code']===$c)return $x; return null; };
  if(str_starts_with($c,'PV')&&($x=$zoek('provincies',$c)))return ['niveau'=>'provincie','code'=>$c,'naam'=>$x['naam']];
  if(str_starts_with($c,'VR')&&($x=$zoek('veiligheidsregios',$c)))return ['niveau'=>'veiligheidsregio','code'=>$c,'naam'=>$x['naam']];
  if(str_starts_with($c,'RAV')&&($x=$zoek('veiligheidsregios','VR'.substr($c,3))))return ['niveau'=>'ambulanceregio','code'=>$c,'naam'=>'Ambulanceregio '.$x['naam']];
  if(preg_match('/^RE\d\d$/',$c)&&($x=$zoek('eenheden',$c)))return ['niveau'=>'eenheid','code'=>$c,'naam'=>$x['naam']];
  if(str_starts_with($c,'GM')&&($g=aaDbGemeente($c)))return ['niveau'=>'gemeente','code'=>$c,'naam'=>$g['naam']];
  if(preg_match('/^WK\d{6}$/',$c))return ['niveau'=>'wijk','code'=>$c,'naam'=>null,'gemeente'=>'GM'.substr($c,2,4)];
  if(preg_match('/^BU\d{8}$/',$c))return ['niveau'=>'buurt','code'=>$c,'naam'=>null,'gemeente'=>'GM'.substr($c,2,4),'wijk'=>'WK'.substr($c,2,6)];
  return null;
}
/** Population (CBS) of a region for "per 1.000 inwoners"; null when unknown (never estimated). */
function aaDbInwoners(string $geo): ?int {
  $g=aaDbGeo($geo); if(!$g)return null;
  if(in_array($g['niveau'],['wijk','buurt'],true))return null;
  $n=0; foreach(aaDbGemeentenIn($g['code']) as $gm)$n+=(int)(aaDbGemeente($gm)['inwoners']??0); return $n?:null;
}

// ------------------------------------------------------------------ access (nationwide access per device)

/** The area a device may see without nationwide access: the working area (Noord- en Oost-Gelderland). */
const AA_DB_WERKGEBIED_VR='VR06';
function aaDbLandelijk(): bool { try{ if(!function_exists('aaLandelijkToestel'))require_once __DIR__.'/landelijk.php'; return aaLandelijkToestel(); }catch(Throwable){ return false; } }
/** May this device ask for figures of $geo? Without nationwide access: the country as a whole, Gelderland, the working area and everything in it. */
function aaDbGeoToegestaan(string $geo, ?bool $landelijk=null): bool {
  $landelijk??=aaDbLandelijk(); if($landelijk)return true;
  $g=aaDbGeo($geo); if(!$g)return false;
  if($g['code']==='NL01'||$g['code']===AA_DB_WERKGEBIED_VR||$g['code']==='RAV06'||$g['code']==='PV25')return true;
  $gm=$g['niveau']==='gemeente'?$g['code']:($g['gemeente']??null);
  return $gm!==null&&aaDbVrVan($gm)===AA_DB_WERKGEBIED_VR;
}

// ------------------------------------------------------------------ statistical records

/** Id of a series (created when new). */
function aaStatReeks(string $bron, string $dataset, string $geoCode, ?string $geoNaam, string $geoNiveau, string $categorie, string $meting, ?string $eenheid=null, ?string $sub=null): int {
  static $cache=[]; $k="$bron|$dataset|$geoCode|$categorie|$meting"; if(isset($cache[$k])&&empty($GLOBALS['aaTestDb']))return $cache[$k];
  $q=aaDb()->prepare('SELECT id FROM stat_reeks WHERE bron = ? AND dataset = ? AND geo_code = ? AND categorie = ? AND meting = ?'); $q->execute([$bron,$dataset,$geoCode,$categorie,$meting]);
  $id=$q->fetchColumn();
  if($id===false){
    aaDbUpsert('stat_reeks',['bron'=>$bron,'dataset'=>$dataset,'geo_niveau'=>$geoNiveau,'geo_code'=>$geoCode,'geo_naam'=>$geoNaam,'categorie'=>$categorie,'subcategorie'=>$sub,'meting'=>$meting,'eenheid'=>$eenheid,'aangemaakt'=>aaNow()],
      ['bron','dataset','geo_code','categorie','meting'],[]);
    $q->execute([$bron,$dataset,$geoCode,$categorie,$meting]); $id=$q->fetchColumn();
  }
  return $cache[$k]=(int)$id;
}
/** Period key → type: 2026-11 (m), 2026 (j), 2026-K3 (k), 2026-W03 (w), 2026-11-30 (d). */
function aaStatPeriodeType(string $p): string { return match(true){ (bool)preg_match('/^\d{4}$/',$p)=>'j', (bool)preg_match('/^\d{4}-\d{2}$/',$p)=>'m', (bool)preg_match('/^\d{4}-K\d$/',$p)=>'k', (bool)preg_match('/^\d{4}-W\d{2}$/',$p)=>'w', default=>'d' }; }
/**
 * Writes the values of one series: only new or changed values (corrections of earlier figures overwrite and get a new
 * "gewijzigd"). $waarden: periode => [waarde|null, voorlopig(bool), extern_id|null]. Returns [nieuw, gewijzigd].
 */
function aaStatSchrijf(int $reeks, array $waarden, ?int $gepubliceerd=null): array {
  if(!$waarden)return [0,0];
  $q=aaDb()->prepare('SELECT periode, waarde, voorlopig FROM stat_waarde WHERE reeks = ?'); $q->execute([$reeks]);
  $oud=[]; foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$oud[$r['periode']]=$r;
  $nu=aaNow(); $nieuw=0; $gew=0;
  $ins=aaDb()->prepare('INSERT INTO stat_waarde (reeks, periode, periode_type, waarde, extern_id, voorlopig, gepubliceerd, geimporteerd, gewijzigd) VALUES (?,?,?,?,?,?,?,?,?)');
  $upd=aaDb()->prepare('UPDATE stat_waarde SET waarde = ?, voorlopig = ?, extern_id = ?, gepubliceerd = ?, gewijzigd = ? WHERE reeks = ? AND periode = ?');
  $tx=!aaDb()->inTransaction(); if($tx)aaDb()->beginTransaction();
  try{
    foreach($waarden as $p=>[$w,$v,$ext]){
      $p=(string)$p; $w=$w===null?null:(float)$w; $v=$v?1:0;
      if(!isset($oud[$p])){ $ins->execute([$reeks,$p,aaStatPeriodeType($p),$w,$ext,$v,$gepubliceerd,$nu,$nu]); $nieuw++; continue; }
      $ow=$oud[$p]['waarde']===null?null:(float)$oud[$p]['waarde'];
      if($ow===$w||($ow!==null&&$w!==null&&abs($ow-$w)<1e-9)){ if((int)$oud[$p]['voorlopig']!==$v){ $upd->execute([$w,$v,$ext,$gepubliceerd,$nu,$reeks,$p]); $gew++; } continue; }
      $upd->execute([$w,$v,$ext,$gepubliceerd,$nu,$reeks,$p]); $gew++;
    }
    if($tx)aaDb()->commit();
  }catch(Throwable $e){ if($tx&&aaDb()->inTransaction())aaDb()->rollBack(); throw $e; }
  return [$nieuw,$gew];
}
/** A whole number as int (JSON 766, not 766.0), otherwise the float. */
function aaStatGetal(float $w): int|float { return floor($w)==$w&&abs($w)<1e15?(int)$w:$w; }
/**
 * Values of a category for a set of areas, summed per period (areas without a value do not count; no value at all = null,
 * so 0 and "unknown" stay apart). $perioden: null = all. Returns [periode => ['waarde'=>, 'voorlopig'=>bool, 'n'=>areas]].
 */
function aaStatSom(string $bron, string $dataset, array $geo, string $categorie, string $meting, ?string $type=null, ?string $van=null, ?string $tot=null): array {
  if(!$geo)return [];
  $sql='SELECT w.periode, SUM(w.waarde) AS s, MAX(w.voorlopig) AS v, COUNT(w.waarde) AS n FROM stat_reeks r JOIN stat_waarde w ON w.reeks = r.id
    WHERE r.bron = ? AND r.dataset = ? AND r.categorie = ? AND r.meting = ? AND r.geo_code IN ('.implode(',',array_fill(0,count($geo),'?')).')';
  $args=array_merge([$bron,$dataset,$categorie,$meting],array_values($geo));
  if($type!==null){ $sql.=' AND w.periode_type = ?'; $args[]=$type; }
  if($van!==null){ $sql.=' AND w.periode >= ?'; $args[]=$van; }
  if($tot!==null){ $sql.=' AND w.periode <= ?'; $args[]=$tot; }
  $sql.=' GROUP BY w.periode ORDER BY w.periode';
  $o=[]; foreach(aaDbRows($sql,$args) as $r)$o[$r['periode']]=['waarde'=>(int)$r['n']>0?aaStatGetal((float)$r['s']):null,'voorlopig'=>(bool)(int)$r['v'],'n'=>(int)$r['n']];
  return $o;
}
/** All categories of one measure for a set of areas in one period: [categorie => waarde]. */
function aaStatPerCategorie(string $bron, string $dataset, array $geo, string $meting, string $periode): array {
  if(!$geo)return [];
  $rows=aaDbRows('SELECT r.categorie, SUM(w.waarde) AS s, COUNT(w.waarde) AS n FROM stat_reeks r JOIN stat_waarde w ON w.reeks = r.id WHERE r.bron = ? AND r.dataset = ? AND r.meting = ? AND w.periode = ?
    AND r.geo_code IN ('.implode(',',array_fill(0,count($geo),'?')).') GROUP BY r.categorie',array_merge([$bron,$dataset,$meting,$periode],array_values($geo)));
  $o=[]; foreach($rows as $r)$o[$r['categorie']]=(int)$r['n']>0?aaStatGetal((float)$r['s']):null; return $o;
}

// ------------------------------------------------------------------ StatBlock (contract §2)

function aaDbKleur(string $cat): string { return ['politie'=>'politie','brandweer'=>'brandweer','ambulance'=>'ambulance','helikopters'=>'heli','p2000'=>'p2000'][$cat]??'overig'; }
/** An empty StatBlock of a source and tab; the builders fill it. */
function aaStatBlock(array $bron, string $tab, array $geo, array $periode, array $extra=[]): array {
  $st=$bron['state']??[];
  return array_merge(['bron'=>['id'=>$bron['id'],'naam'=>$bron['naam'],'url'=>$bron['url'],'licentie'=>$bron['licentie'],'bronvermelding'=>$bron['bronvermelding']],
    'tab'=>$tab,'geo'=>['niveau'=>$geo['niveau'],'code'=>$geo['code'],'naam'=>$geo['naam']],'periode'=>$periode,
    'gepubliceerd'=>!empty($st['gepubliceerd'])?aaIso((int)$st['gepubliceerd']):null,'gesynchroniseerd'=>!empty($st['laatste_succes'])?aaIso((int)$st['laatste_succes']):null,
    'voorlopig'=>false,'beschikbaar'=>true,'reden'=>null,'filters'=>[],'kerncijfers'=>[],'reeksen'=>[],'verdelingen'=>[],'heatmap'=>null,'kaart'=>null,'tabel'=>null,'items'=>null,
    'meta'=>['cache_tot'=>aaIso(aaNow()+600000),'volgende_sync'=>!empty($st['volgende_sync'])?aaIso((int)$st['volgende_sync']):null]],$extra);
}
/** A key figure with status ok|nul|onbekend|niet_beschikbaar and the change against $vorige. */
function aaStatKern(string $id, string $label, mixed $waarde, string $eenheid, string $kleur, mixed $vorige=null, ?string $geo=null, array $extra=[]): array {
  $w=$waarde===null?null:(is_float($waarde)&&floor($waarde)==$waarde&&abs($waarde)<1e15?(int)$waarde:$waarde);
  $v=$vorige===null?null:(is_float($vorige)&&floor($vorige)==$vorige?(int)$vorige:$vorige);
  $pct=$w!==null&&$v!==null&&(float)$v!=0.0?round(((float)$w-(float)$v)/abs((float)$v)*100,1):null;
  $inw=$geo!==null&&$eenheid==='aantal'?aaDbInwoners($geo):null;
  return array_merge(['id'=>$id,'label'=>$label,'waarde'=>$w,'eenheid'=>$eenheid,'status'=>$w===null?'onbekend':((float)$w==0.0?'nul':'ok'),'vorige'=>$v,'verandering_pct'=>$pct,
    'per_1000'=>$inw&&$w!==null?round((float)$w/$inw*1000,2):null,'kleur'=>$kleur],$extra);
}
const AA_DB_MAANDEN=['jan','feb','mrt','apr','mei','jun','jul','aug','sep','okt','nov','dec'];
function aaStatLabel(string $p): string {
  if(preg_match('/^(\d{4})-(\d{2})$/',$p,$m))return AA_DB_MAANDEN[(int)$m[2]-1].' '.$m[1];
  if(preg_match('/^(\d{4})-K(\d)$/',$p,$m))return 'K'.$m[2].' '.$m[1];
  if(preg_match('/^(\d{4})-W(\d{2})$/',$p,$m))return 'week '.(int)$m[2].' '.$m[1];
  return $p;
}
/** Not available: the StatBlock says why (the app hides the tab). */
function aaStatNietBeschikbaar(array $block, string $reden): array { $block['beschikbaar']=false; $block['reden']=$reden; return $block; }

/** Request parameters of the statistics endpoints (contract §2), cleaned. */
function aaStatParams(array $q): array {
  $s=fn($k,$n=24)=>mb_substr(trim((string)($q[$k]??'')),0,$n);
  $geo=strtoupper($s('geo',12)); $jaar=(int)$s('jaar',4); $maand=(int)$s('maand',2);
  $vgl=$s('vergelijk',12); $vgeo=array_values(array_filter(array_map(fn($x)=>strtoupper(trim($x)),explode(',',$s('vergelijk_geo',200))),fn($x)=>$x!==''&&aaDbGeo($x)!==null));
  return ['tab'=>$s('tab',24)?:'overzicht','geo'=>$geo!==''?$geo:'','periode'=>in_array($s('periode'),['jaar','maand','week','dag'],true)?$s('periode'):'',
    'jaar'=>$jaar>=2000&&$jaar<=2100?$jaar:null,'maand'=>$maand>=1&&$maand<=12?$maand:null,'van'=>$s('van',10)?:null,'tot'=>$s('tot',10)?:null,
    'categorie'=>$s('categorie',48)?:null,'vergelijk'=>in_array($vgl,['vorige','vorigjaar'],true)?$vgl:null,'vergelijk_geo'=>array_slice($vgeo,0,8),
    'pagina'=>max(1,(int)($q['pagina']??1)),'per_pagina'=>max(1,min(100,(int)($q['per_pagina']??25)))];
}
/** Cached answer (kv, 10 minutes, key = endpoint + parameters + data version). */
function aaStatCache(string $key, int $ttlMs, callable $maak): array {
  $k='dbstat:'.substr(hash('sha256',$key),0,40);
  try{ $r=aaKvRow($k); if($r&&aaNow()-(int)$r['at']<$ttlMs){ $d=json_decode((string)$r['value'],true); if(is_array($d))return $d; } }catch(Throwable){}
  $d=$maak(); try{ aaDbKv($k,aaJson($d)); }catch(Throwable){}
  return $d;
}

// ------------------------------------------------------------------ cron entry (php databronnen.php)
if(PHP_SAPI==='cli'&&realpath($_SERVER['SCRIPT_FILENAME']??'')===realpath(__FILE__)){
  $lock=fopen(sys_get_temp_dir().'/aalerts-databronnen-'.substr(hash('sha256',__DIR__),0,12).'.lock','c');
  if(!$lock||!flock($lock,LOCK_EX|LOCK_NB))exit(0);
  set_time_limit(280);
  try{ aaEnsureSchema(aaDb()); require_once __DIR__.'/databronnen-cron.php'; echo 'databronnen '.json_encode(aaDbCron(),JSON_UNESCAPED_UNICODE)."\n"; }
  catch(Throwable $e){ error_log('[aa databronnen] '.$e->getMessage()); fwrite(STDERR,'databronnen '.get_class($e)."\n"); exit(1); }
}
