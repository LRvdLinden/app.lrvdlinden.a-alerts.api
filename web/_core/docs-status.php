<?php
declare(strict_types=1);
/**
 * Live state of the own A-Alerts API for /docs. Only reads: the database (kv, tables, collector runs), which module
 * files are deployed and which settings are present (names only, never values). Nothing here claims more than the
 * server can show: a part counts as running only with a recent sign of life in the database.
 */
require_once __DIR__.'/private-api.php';

function docsNowMs(): int { return (int)floor(microtime(true)*1000); }
function docsKv(PDO $db, string $key): ?string {
  try{ $q=$db->prepare('SELECT value FROM kv WHERE `key` = ?'); $q->execute([$key]); $v=$q->fetchColumn(); return $v===false?null:(string)$v; }catch(Throwable){ return null; }
}
function docsKvAt(PDO $db, string $key): ?int {
  try{ $q=$db->prepare('SELECT at FROM kv WHERE `key` = ?'); $q->execute([$key]); $v=$q->fetchColumn(); return $v===false||$v===null?null:(int)$v; }catch(Throwable){ return null; }
}
function docsMsOf(?string $v): ?int { if($v===null||$v==='')return null; if(ctype_digit($v))return (int)$v; $t=strtotime($v); return $t===false?null:$t*1000; }
function docsScalar(PDO $db, string $sql, array $args=[]): mixed {
  try{ $q=$db->prepare($sql); $q->execute($args); $v=$q->fetchColumn(); return $v===false?null:$v; }catch(Throwable){ return null; }
}
function docsTableExists(PDO $db, string $t): bool { return docsScalar($db,'SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?',[$t])>0; }
/** "3 min geleden", "2 uur geleden", "20-11 14:05". */
function docsAgo(?int $ms): string {
  if(!$ms)return 'nog nooit';
  $s=max(0,intdiv(docsNowMs()-$ms,1000));
  if($s<90)return $s.' s geleden';
  if($s<5400)return round($s/60).' min geleden';
  if($s<172800)return round($s/3600).' uur geleden';
  return (new DateTimeImmutable('@'.intdiv($ms,1000)))->setTimezone(new DateTimeZone('Europe/Amsterdam'))->format('d-m-Y H:i');
}
/** Module file of the own engine present on this server. */
function docsModule(string $file): bool { return is_file(__DIR__.'/aa/'.$file); }
/** Route of the catalog served by the own engine: all literal parts of its path occur in one deployed route file. */
function docsRouteInEngine(array $route): bool {
  static $files=null;
  // Regex escapes are removed first, so '\.png$' in a route pattern reads as '.png$'.
  if($files===null){ $files=[]; foreach(glob(__DIR__.'/aa/routes*.php')?:[] as $f)$files[]=str_replace('\\','',(string)file_get_contents($f)); }
  // The own API routes of this server (status, sources, comparison, mirror) live in private-api.php.
  if(($route['group']??'')==='Eigen API'&&($route['status']??'')==='supported')return true;
  // Pages of a-alerts.nl (website/p): made there in PHP from the public routes of this server.
  if(($route['group']??'')==='Website')return true;
  $parts=array_values(array_filter(preg_split('/\{[^}]+\}/',(string)$route['path']),fn($p)=>$p!==''&&$p!=='/'));
  // Root route "/": no literal part, so look for its exact path check.
  if(!$parts){ foreach($files as $code)if(str_contains($code,"\$path==='".(string)$route['path']."'"))return true; return false; }
  foreach($files as $code){
    $all=true;
    foreach($parts as $p){
      // A part that ends a path segment must end there in the code too ("/routes" is not "/routes-lucht.php").
      $re=str_ends_with($p,'/')?'~'.preg_quote($p,'~').'~':'~'.preg_quote($p,'~').'(?=[$\'"#?/(])~';
      if(!preg_match($re,$code)){$all=false;break;}
    }
    if($all)return true;
  }
  return false;
}
/** Changes of the API, newest first (shown on the docs overview). */
function docsApiWijzigingen(): array {
  return [
    ['datum'=>'16-12-2026','punten'=>[
      'Nieuw: GET /v1/posten (posten van heel Nederland: brandweer, ambulance, politie, KNRM, helikopterbases en beweegbare bruggen met open/dicht via NDW).',
      'Nieuw: GET /v1/natuurbrand (fase per veiligheidsregio) en GET /v1/bliksem met /v1/bliksem/{yyyymmddhhmm}.png (EUMETSAT, laatste half uur).',
      'Nieuw in /v1/radar: tijd en frames (afgelopen uur en verwachting voor het komende uur) met /v1/radar/frame/… voor beelden en tegels. Radar werkt weer (de KNMI weigerde verzoeken zonder User-Agent).',
      '/v1/nieuws en /v1/nieuws/{id}: alles 30 dagen zichtbaar; nieuwe velden bron_foto en bron_foto_credit.',
      '/v1/content/hulp: title_en en content_en, en ?lang=en.',
      '/v1/meldingen: nieuw veld subdienst (knrm, brug of null); dienst ongewijzigd. Pushes van zulke meldingen krijgen subdienst als extra sleutel.',
      'Docs: bij elk endpoint staat of een token nodig is, met een voorbeeldantwoord.',
      'Nieuw: Stookwijzer van het RIVM: GET /v1/stookwijzer (advies per postcode, plaats of plek, met verwachting in blokken van 6 uur), GET /v1/stookwijzer/kaart (kaartlaag), pushes via de instelling stookwijzer bij POST /v1/devices of /v1/installs, en een nieuwsitem bij code rood in het werkgebied.',
      'Stookwijzer-nieuws heeft sinds 17-12-2026 een eigen soort stookwijzer (geen KNMI-weer meer): niet in de gewone lijst van GET /v1/nieuws en niet naar Homey; op te vragen met soort=stookwijzer, bron_naam is RIVM Stookwijzer.',
      'Nieuw (databronnen 2.1.1): statistieken in één StatBlock-formaat: /v1/statistics/sources, /overview, /p2000 (berichten, unieke incidenten en inzetten apart, persalarm), /v1/police/statistics (Politie Open Data vanaf 2012, wijk en buurt op aanvraag), /v1/fire/statistics en /v1/ambulance/statistics (import via het beheer), /v1/helicopters/statistics (waargenomen vluchten), /v1/emergency-services/locations, /v1/regions (CBS-codes).',
      'Nieuw (databronnen 2.1.1): berichten van politie en veiligheidsregio\'s: /v1/police/news, /missing-persons, /wanted (ingetrokken zaken verdwijnen), /v1/safety-regions en /v1/safety-regions/incidents, en /v1/incidents/{id}/timeline. P2000-meldingen hebben het nieuwe veld persalarm; nieuwe pushschakelaars push_* bij POST /v1/devices en /v1/installs.',
      'Nieuw (databronnen 2.1.1): beheer onder /v1/admin/... (bronnen, synchroniseren, historische import, testen, laatste response, foutlogs, CSV/XLSX-import met validatie) en de groep databronnen op /v1/status.',
      '/v1/helikopters: een Lifeliner zonder LIFELN-callsign krijgt waar mogelijk zijn nummer (herkenning eerder, basis of p2000) en de nieuwe velden zeker en lifeliner; id en registratie blijven gelijk.',
    ]],
  ];
}
function docsSet(string $k): bool { return setting($k)!==''; }

/** Everything /docs shows live. Every block carries a state: live, overname, deels, gepland, fout, uit. */
function docsLiveState(): array {
  $now=docsNowMs(); $out=['db'=>false,'bronnen'=>[],'onderdelen'=>[],'tabellen'=>[],'config'=>[],'fout'=>null];
  try{ $db=privateDb(); $db->query('SELECT 1'); $out['db']=true; }catch(Throwable $e){ $out['fout']='Database niet bereikbaar'; return $out; }
  $aa=docsTableExists($db,'meldingen')&&docsTableExists($db,'kv');

  // --- tables
  foreach(['meldingen'=>'P2000-meldingen','waarschuwingen'=>'Waarschuwingen','nieuws'=>'Nieuwsartikelen','nieuws_updates'=>'Nieuwsaanvullingen','devices'=>'Toestellen (push)',
    'device_prefs'=>'Pushvoorkeuren','installs'=>'Installaties','post_inzet'=>'Kazerne-inzetten','heli_posities'=>'Vliegposities','overrides'=>'Beheercorrecties',
    'melding_feedback'=>'Gemelde fouten','weather'=>'Weer-cache','melding_routes'=>'Routes-cache','status_incidenten'=>'Statusincidenten','kv'=>'Sleutel/waarde'] as $t=>$label)
    $out['tabellen'][]=['tabel'=>$t,'label'=>$label,'aantal'=>docsTableExists($db,$t)?(int)docsScalar($db,"SELECT COUNT(*) FROM `$t`"):null];

  // --- collector runs of the first PHP collectors (api_collector_runs)
  $runs=[];
  try{ foreach($db->query("SELECT r.source, UNIX_TIMESTAMP(r.finished_at)*1000 AS at_ms, r.ok, r.error_code, r.total FROM api_collector_runs r JOIN (SELECT source, MAX(id) AS id FROM api_collector_runs GROUP BY source) m ON m.id = r.id") as $r)$runs[$r['source']]=$r; }catch(Throwable){}
  $run=function(string $src)use($runs){ $r=$runs[$src]??null; return $r?['at'=>$r['at_ms']!==null?(int)$r['at_ms']:null,'ok'=>(int)$r['ok']===1,'fout'=>$r['error_code'],'n'=>(int)$r['total']]:null; };

  // --- P2000 via own Koyeb intake
  $kStart=docsMsOf(docsKv($db,'aa_koyeb_start')); $kMsg=docsMsOf(docsKv($db,'koyeb_last_message')); $kAdd=docsMsOf(docsKv($db,'koyeb_last_added'));
  $kErr=docsMsOf(docsKv($db,'koyeb_last_error')); $kErrT=docsKv($db,'koyeb_last_error_text');
  $nKoyeb=$aa?(int)docsScalar($db,"SELECT COUNT(*) FROM meldingen WHERE bron = 'koyeb' AND landelijk = 0"):0;
  $p2State=$kMsg&&$now-$kMsg<180000?'live':($kStart?'fout':'gepland');
  // Nationwide alerts (landelijk = 1): only for devices with nationwide access from the beheer, kept 7 days.
  $nLand=$aa?(int)(docsScalar($db,'SELECT COUNT(*) FROM meldingen WHERE landelijk = 1')??0):0; $stroom=json_decode((string)docsKv($db,'p2000_stroom'),true);
  $tLand=is_array($stroom['totaal']??null)?$stroom['totaal']:null; $uLand=is_array($stroom['uren']??null)?max(1,count($stroom['uren'])):1;
  $landTekst=' · Buiten het werkgebied (alleen voor toestellen met landelijke toegang, 7 dagen bewaard): '.$nLand.' opgeslagen'
    .($tLand?', stroom ±'.(int)round(((int)($tLand['buiten']??0))/$uLand).' items/uur buiten en ±'.(int)round(((int)($tLand['werkgebied']??0))/$uLand).'/uur binnen het werkgebied (laatste '.$uLand.' uur)':'');
  $login=null; if(is_file(__DIR__.'/aa/koyeb-login.php')){ require_once __DIR__.'/aa/koyeb-login.php'; $login=aaKoyebVerbinding()['soort']??null; }
  $loginTekst=$login==='website'?'Aanmelding: website-login met code van de beheerder van de stream (vers tijdstempel per verbinding)':($login==='homey'?'Aanmelding: eigen Homey-identiteit (reserve, zonder P2000_CODE)':'Aanmelding: niet ingesteld');
  $out['bronnen'][]=['id'=>'p2000','naam'=>'P2000 · eigen Koyeb-inname','icoon'=>'/images/website/icon_brandweer.png','staat'=>$p2State,
    'laatst'=>$kMsg,'detail'=>$loginTekst.' · Laatste nieuwe melding uit het werkgebied: '.docsAgo($kAdd).' · '.$nKoyeb.' meldingen zelf binnengehaald sinds '.($kStart?docsAgo($kStart):'—').$landTekst
      .($kErr&&(!$kMsg||$kErr>$kMsg)?' · laatste fout: '.(string)$kErrT:'')];
  $pp=$run('p2000.page');
  $out['bronnen'][]=['id'=>'p2000page','naam'=>'P2000 · p2000.page (eigen poller)','icoon'=>'/images/website/icon_ambulance.png','staat'=>'uit','laatst'=>$pp['at']??null,
    'detail'=>'Gepauzeerd: de persoonlijke sleutel staat maar een beperkt aantal IP-adressen toe. Meldingen komen via de eigen Koyeb-inname.'];

  // --- D1 copy of the Worker database
  $d1=json_decode((string)docsKv($db,'aa_d1'),true); $d1=is_array($d1)?$d1:[];
  $d1Last=max(docsMsOf($d1['vol_bezig']??null)??0,...array_map(fn($v)=>docsMsOf((string)$v)??0,array_values(is_array($d1['klein']??null)?$d1['klein']:[0])));
  $out['bronnen'][]=['id'=>'d1','naam'=>'Overname oude Worker-database (D1, afgerond)','icoon'=>'/images/website/aalerts-icon-180.png',
    'staat'=>setting('WORKER_SPIEGEL')==='0'?'uit':(!empty($d1['fout'])?'fout':(!empty($d1['vol_klaar'])?($d1Last&&$now-$d1Last<1200000?'overname':'fout'):($d1?'deels':'gepland'))),'laatst'=>$d1Last?:null,
    'detail'=>setting('WORKER_SPIEGEL')==='0'?'Afgerond: sinds 21-11-2026 draait alles hier; de oude Worker en zijn D1-database zijn op 27-11-2026 verwijderd. De laatste kopie staat in de database.':((!empty($d1['vol_klaar'])?'Volledige kopie klaar: '.docsAgo(docsMsOf($d1['vol_klaar'])).'. ':'Volledige kopie loopt nog. ')
      .'Waarschuwingen elke 5 min, toestellen/nieuws/teksten elke 15 min.'.(!empty($d1['fout'])?' Fout: '.$d1['fout']:''))];

  $k5=docsMsOf((string)(($d1['klein']??[])[5]??($d1['klein']??[])['5']??'')); $k15=docsMsOf((string)(($d1['klein']??[])[15]??($d1['klein']??[])['15']??''));
  // --- warnings per source: own intake module present, else data from the D1 copy
  // Own intake of warnings and news (aa/bronnen.php): "actief" writes and reports in kv aa_bronnen; "proef" only reads the
  // sources, compares with the stored data and reports in kv aa_bronnen_proef. Only a recent "actief" report counts as live.
  $actief=json_decode((string)docsKv($db,'aa_bronnen'),true); $proef=json_decode((string)docsKv($db,'aa_bronnen_proef'),true);
  $eigenBronnen=is_array($actief)&&$now-(int)($actief['at_ms']??0)<300000;
  $proefRecent=!$eigenBronnen&&is_array($proef)&&$now-(int)($proef['at_ms']??0)<1500000;
  $proefTekst=function(string $b)use($proef,$proefRecent){ if(!$proefRecent)return ''; $r=$proef[$b]??null; $v=is_array($r)?(int)($r['verschillen']??0):0;
    return ' Proefdraai eigen inname ('.docsAgo((int)$proef['at_ms']).'): '.($v?"$v verschillen met de huidige gegevens":'geen verschillen').'; schrijft nog niets.'; };
  foreach([['nlalert','NL-Alert','/images/website/logo_nlalert.png'],['burgernet','Burgernet','/images/website/icon_burgernet.png'],['knmi','KNMI-weerwaarschuwingen','/images/website/icon_knmi.png'],
           ['amber','AMBER Alert','/images/website/logo_amber.png'],['vermistkind','Vermist Kind Alert','/images/website/icon_vermistkind.png'],['vnog','VNOG (Veiligheidsregio)','/images/website/logo_vnog.png']] as [$b,$naam,$ico]){
    $n=$aa?(int)docsScalar($db,'SELECT COUNT(*) FROM waarschuwingen WHERE bron = ?',[$b]):0;
    $act=$aa?(int)docsScalar($db,"SELECT COUNT(*) FROM waarschuwingen WHERE bron = ? AND status != 'beeindigd'",[$b]):0;
    $last=$aa?(int)(docsScalar($db,'SELECT MAX(updated_at) FROM waarschuwingen WHERE bron = ?',[$b])??0):0;
    $r=$run($b==='vermistkind'||$b==='amber'?'kind':$b);
    $out['bronnen'][]=['id'=>$b,'naam'=>$naam,'icoon'=>$ico,'staat'=>$eigenBronnen?'live':($k5&&$now-$k5<1200000?'overname':($d1?'fout':'gepland')),'laatst'=>$eigenBronnen?(int)$actief['at_ms']:$k5,
      'detail'=>"$n opgeslagen, $act actief, laatste wijziging ".docsAgo($last?:null).'. '.($eigenBronnen?'Eigen inname actief.':'Eigen inname meldt zich niet (laatste rapport ouder dan 5 minuten).'.$proefTekst($b==='amber'||$b==='vermistkind'?'kind':$b))];
  }
  // --- news per kind
  foreach([['politie','Politie.nl-nieuws','/images/website/icon_politie.png','politie'],['regionaal','112nieuws (regionaal)','/images/website/nieuws/112-brand-1.webp','112nieuws'],
           ['weer','KNMI-weerartikelen','/images/website/icon_knmi.png',null],['liveblog','Liveblogs','/images/website/icon_burgernet.png',null]] as [$s,$naam,$ico,$src]){
    $n=$aa?(int)docsScalar($db,'SELECT COUNT(*) FROM nieuws WHERE soort = ?',[$s]):0;
    $last=$aa?(int)(docsScalar($db,'SELECT MAX(updated_at) FROM nieuws WHERE soort = ?',[$s])??0):0;
    $r=$src?$run($src):null;
    $out['bronnen'][]=['id'=>'nieuws-'.$s,'naam'=>$naam,'icoon'=>$ico,'staat'=>$eigenBronnen?'live':($k15&&$now-$k15<2400000?'overname':($d1?'fout':'gepland')),'laatst'=>$eigenBronnen?(int)$actief['at_ms']:$k15,
      'detail'=>"$n artikelen, laatste wijziging ".docsAgo($last?:null).'. '.($eigenBronnen?'Eigen inname actief.':'Eigen inname meldt zich niet (laatste rapport ouder dan 5 minuten).'.($proefRecent?' Eigen inname draait als proef en schrijft nog niets.':''))];
  }
  // --- aircraft (open ADS-B sources in turn)
  $heliPos=$aa?(int)(docsScalar($db,'SELECT MAX(at) FROM heli_posities')??0):0;
  $snap=docsKvAt($db,'lucht:last-known-v1');
  $lucht=docsModule('routes-lucht.php');
  $via=json_decode((string)(docsKv($db,'adsb_via')??''),true); $fout=json_decode((string)(docsKv($db,'adsb_fout')??''),true);
  $viaAt=is_array($via)?docsMsOf((string)($via['at']??'')):null; $foutAt=is_array($fout)?docsMsOf((string)($fout['at']??'')):null;
  $viaOk=is_array($via)&&(int)($via['http']??0)===200;
  $namen=['adsb.lol'=>'adsb.lol','adsb.fi'=>'adsb.fi','airplanes.live'=>'airplanes.live','opensky'=>'OpenSky Network','koyeb'=>'de eigen Koyeb-dienst (reserve)'];
  $viaTekst=is_array($via)?'Laatste opvraag '.docsAgo($viaAt).' bij '.($namen[$via['via']??'']??'geen bron').' · HTTP '.(int)($via['http']??0).'. ':'';
  $bs=json_decode((string)(docsKv($db,'adsb_bronnen')??''),true); $perBron=[];
  if(is_array($bs))foreach($bs as $id=>$r){ if(!is_array($r)||!isset($namen[$id]))continue;
    $perBron[]=$namen[$id].': '.(isset($r['rust_tot'])&&$r['rust_tot']>$now?'in rust':'HTTP '.(int)($r['http']??0)).($id==='adsb.lol'?' ('.(int)($r['vandaag']??0).' van 400 vandaag)':''); }
  $out['bronnen'][]=['id'=>'adsb','naam'=>'Helikopters & luchtvaart (ADS-B)','icoon'=>'/images/website/heli_lifeliner.png',
    'staat'=>$lucht&&$viaOk&&$viaAt&&$now-$viaAt<180000?'live':($lucht&&$viaAt&&$now-$viaAt<180000?'fout':($lucht?'deels':'gepland')),'laatst'=>$viaAt?:($lucht?(max($snap??0,$heliPos)?:null):null),
    'detail'=>$viaTekst.($perBron?'Bronnen: '.implode(' · ',$perBron).'. ':'').'adsb.fi, airplanes.live en adsb.lol (hoogstens 400 opvragen per dag, verspreid over de dag) wisselen elkaar af; een bron die weigert rust even. Reserve: OpenSky Network en de eigen Koyeb-dienst. Laatste vastgelegde positie: '.docsAgo($heliPos?:null).'.'
      .(is_array($fout)&&$foutAt&&(!$viaOk||$foutAt>($viaAt??0))?' Laatste fout: '.(string)($fout['fout']??'').' ('.docsAgo($foutAt).').':'')];
  // --- hectometre posts, figures and share images (22-11-2026)
  $hm30=json_decode((string)(docsKv($db,'hm_herstel_30d_v2')??''),true);
  $hmN=0; $statN=0; try{ $hmN=(int)$db->query("SELECT COUNT(*) FROM kv WHERE `key` LIKE 'hm3:%'")->fetchColumn(); $statN=(int)$db->query("SELECT COUNT(*) FROM kv WHERE `key` LIKE 'stat:%'")->fetchColumn(); }catch(Throwable){}
  $beelden=count(glob(__DIR__.'/cache/beeld-*.png')?:[]); $tegels=count(glob(__DIR__.'/cache/tegel-*.png')?:[]);
  $out['bronnen'][]=['id'=>'hm','naam'=>'Hectometerpalen, statistieken en deelafbeeldingen','icoon'=>'/images/website/marker_brandweer.png',
    'staat'=>'live','laatst'=>is_array($hm30)?docsMsOf($hm30['at']??null):null,
    'detail'=>'Hectometerpalen (PDOK, heel Nederland): '.$hmN.' palen opgezocht en bewaard.'
      .(is_array($hm30)?' Eenmalige herplaatsing van 30 dagen op '.date('j-n H:i',(int)((docsMsOf($hm30['at']??null)??0)/1000)).': '.(int)($hm30['bijgewerkt']??0).' meldingen bijgewerkt; '.(int)($hm30['voor']['met_paal']??0).' met een paal in de tekst, waarvan '.(int)($hm30['voor']['paal_gevonden']??0).' eenduidig bij PDOK; op de paal vóór '.(int)($hm30['voor']['op_paal']??0).', na '.(int)($hm30['na']['op_paal']??0).'.':' Herplaatsing van 30 dagen volgt bij de volgende inname.')
      .' Statistieken: '.$statN.' vragen in de cache (15 minuten). Deelafbeeldingen: '.$beelden.' in de cache (14 dagen), '.$tegels.' kaarttegels van PDOK BRT (30 dagen).'];
  // --- traffic
  $vk=docsKvAt($db,'verkeer');
  $out['bronnen'][]=['id'=>'verkeer','naam'=>'Verkeer (NDW, flitsers, werkzaamheden)','icoon'=>'/images/website/verkeer_file.png',
    'staat'=>!docsSet('VERKEER_URL')?'gepland':($vk&&$now-$vk<900000&&docsModule('routes-lucht.php')?'live':(docsModule('routes-lucht.php')?'deels':'gepland')),'laatst'=>docsModule('routes-lucht.php')?$vk:null,
    'detail'=>(docsSet('VERKEER_URL')?'Eigen cron (elke minuut) haalt de verkeerslijst op bij de eigen Koyeb-dienst (NDW open data en vaste flitsers). ':'Bron nog niet ingesteld. ')
      .'Laatst bijgewerkt: '.docsAgo($vk).'; NDW laatst gelezen: '.docsAgo(docsMsOf(docsKv($db,'verkeer_vers'))).'. '
      .(function()use($db){ $at=docsMsOf(docsKv($db,'verkeer_weg_at')); $w=json_decode((string)(docsKv($db,'verkeer_weg')??''),true);
        return 'Snelwegbeeld (/v1/verkeer/weg): '.(is_array($w)?count($w['matrix']??[]).' matrixborden, '.count($w['tekstborden']??[]).' tekstborden, '.count($w['file']??[]).' filestukken per rijbaan en '.count($w['palen']??[]).' hectometerpalen in heel Nederland':'nog niet binnen').'; laatst opgehaald: '.docsAgo($at).'.'; })()];
  // --- map layers 2.1.1 (lagen.php: status per source in kv lagen_status:<bron>) and the rain radar
  foreach([['posten','Kaartlaag Posten (OpenStreetMap)','/images/website/icon_brandweer.png',26*3600000,'Eén keer per dag \'s nachts.'],
           ['bruggen','Bruggen open/dicht (NDW)','/images/website/verkeer_file.png',600000,'Elke 2 minuten.'],
           ['natuurbrand','Natuurbrandrisico (Brandweer Nederland)','/images/website/icon_brandweer.png',2*3600000,'Elk uur.'],
           ['bliksem','Bliksem (EUMETSAT MTG)','/images/website/icon_knmi.png',900000,'Elke 5 minuten.'],
           ['stookwijzer','Stookwijzer (RIVM)','/images/website/icon_brandweer.png',3600000,'Advies elke 30 minuten, postcodevlakken één keer per dag.']] as [$id,$naam,$ico,$vers,$ritme]){
    $ls=json_decode((string)(docsKv($db,'lagen_status:'.$id)??''),true); $at=is_array($ls)?docsMsOf((string)($ls['at']??'')):null;
    $ok=is_array($ls)&&!empty($ls['ok']);
    $extra=!is_array($ls)?'Nog niet opgehaald.':($ok?(isset($ls['n'])?$ls['n'].' items. ':'').(isset($ls['open'])?$ls['open'].' bruggen open, '.(int)($ls['bekend']??0).' bekend bij NDW. ':'').(isset($ls['frames'])?$ls['frames'].' beelden, '.(int)($ls['cellen']??0).' cellen. ':''):'Laatste fout: '.(string)($ls['fout']??'onbekend').'. ');
    if($id==='posten'&&!docsKv($db,'lagen_posten_bijgewerkt'))$extra.='De landelijke lijst is er nog niet: /v1/posten geeft nu alleen de regionale posten en de helikopterbases. ';
    $out['bronnen'][]=['id'=>'lagen-'.$id,'naam'=>$naam,'icoon'=>$ico,'staat'=>!is_array($ls)?'gepland':($ok&&$at&&$now-$at<$vers?'live':($ok?'deels':'fout')),'laatst'=>$at,'detail'=>$extra.$ritme];
  }
  $rf=null; $rfF=sys_get_temp_dir().'/aalerts-radar-'.substr(hash('sha256',__DIR__.'/aa'),0,12).'/tijden.json'; if(is_file($rfF))$rf=json_decode((string)file_get_contents($rfF),true);
  $out['bronnen'][]=['id'=>'radar','naam'=>'Neerslagradar en verwachting (KNMI)','icoon'=>'/images/website/icon_knmi.png',
    'staat'=>is_array($rf)&&!empty($rf['obs'])?'live':(docsSet('KNMI_WMS_KEY')?'deels':'gepland'),'laatst'=>is_array($rf)&&!empty($rf['obs'])?(int)$rf['obs']:null,
    'detail'=>is_array($rf)&&!empty($rf['obs'])?'Nieuwste radarbeeld '.docsAgo((int)$rf['obs']).'; verwachting '.(!empty($rf['ref'])?'uit de run van '.date('H:i',intdiv((int)$rf['ref'],1000)):'niet beschikbaar').'. Tijdbalk: afgelopen uur + komende uur.':'Nog geen tijdbalk opgevraagd sinds de laatste start (de tijden worden pas bij een verzoek op /v1/radar opgehaald).'];
  // --- Apple services and push
  $apple=docsModule('routes-apple.php');
  $wAt=$aa?(int)(docsScalar($db,'SELECT MAX(fetched_at) FROM weather')??0):0; $rAt=$aa?(int)(docsScalar($db,'SELECT MAX(at) FROM melding_routes')??0):0;
  $out['bronnen'][]=['id'=>'apple','naam'=>'Apple-diensten (WeatherKit, Maps, MapKit JS)','icoon'=>'/images/website/route_applemaps.png',
    // Own activity: weather or routes fetched after the copy of the Worker database was made.
    'staat'=>$apple&&max($wAt,$rAt)>(docsMsOf($d1['vol_klaar']??null)??PHP_INT_MAX)?'live':($apple?'deels':'gepland'),'laatst'=>max($wAt,$rAt)?:null,
    'detail'=>'Sleutels '.(docsSet('WEB_WEATHERKIT_P8')&&docsSet('MAPS_SERVER_API_P8')&&docsSet('WEB_MAPKIT_JS_P8')?'aanwezig':'nog niet compleet').'. '.($apple?'Eigen routes staan op de server.':'Eigen routes nog in aanbouw.')];
  $pm=setting('PUSH_ACTIEF'); $push=$pm==='1'||$pm==='eigen';
  $nEigen=0; try{ $nEigen=(int)$db->query('SELECT COUNT(*) FROM devices WHERE eigen = 1 AND enabled = 1')->fetchColumn(); }catch(Throwable){}
  $pushAt=null; try{ $pushAt=(int)$db->query('SELECT MAX(bucket) FROM status_push')->fetchColumn()?:null; }catch(Throwable){}
  $out['bronnen'][]=['id'=>'push','naam'=>'Pushmeldingen (APNs, FCM)','icoon'=>'/images/website/aalerts-icon-180.png',
    'staat'=>$push?'live':(docsModule('push.php')?'uit':'gepland'),'laatst'=>$pushAt,
    'detail'=>($pm==='1'?'Versturen staat aan voor alle toestellen.':($pm==='eigen'?"Versturen naar toestellen die zich zelf bij deze API hebben aangemeld (nu $nEigen): de Apple-apps vanaf 2.0.2 (build 106) en Android vanaf 2.0.2. Alle soorten: P2000, NL-Alert, Burgernet, KNMI, AMBER Alert, Vermist Kind Alert, VNOG en politienieuws. Oudere app-versies die zich alleen bij de oude Worker aanmeldden, krijgen pas weer pushmeldingen na een update (de Worker is op 27-11-2026 verwijderd).":'Versturen staat uit (PUSH_ACTIEF).')).' Sleutels '.(docsSet('APN_P8_CERT')&&docsSet('FCM_SERVICE_ACCOUNT')?'aanwezig':'nog niet compleet').'.'];

  $staat=function(string $id)use(&$out){ foreach($out['bronnen'] as $b)if($b['id']===$id)return $b['staat']; return null; };
  // --- building blocks of the migration
  $schema=docsKv($db,'aa_schema')!==null;
  $out['onderdelen']=[
    ['naam'=>'Eigen database (MariaDB)','staat'=>$schema?'live':'gepland','uitleg'=>$schema?'Schema geïnstalleerd.':'Nog niet geïnstalleerd.'],
    ['naam'=>'P2000-inname zonder Cloudflare','staat'=>$p2State,'uitleg'=>'Eigen WebSocket naar Koyeb, elke minuut via cron, met plaatsfilter, ontdubbeling en incidentkoppeling.'],
    ['naam'=>'Meldingen, waarschuwingen, nieuws en vaste routes','staat'=>docsModule('meldingen.php')&&docsModule('waarschuwingen.php')&&docsModule('nieuws.php')?'live':'deels','uitleg'=>'Alle leesroutes draaien in de eigen motor op deze server.'],
    ['naam'=>'Eigen inname waarschuwingen en nieuws','staat'=>$eigenBronnen?'live':($proefRecent?'deels':'gepland'),'uitleg'=>$eigenBronnen?'Eigen inname schrijft zelf (NL-Alert, Burgernet, KNMI, Amber/Vermist Kind, VNOG, politie.nl, 112nieuws).':($proefRecent?'Draait als proef: leest alle bronnen en vergelijkt met de huidige gegevens, schrijft nog niets.':'Eigen inname meldt zich niet; zie de bronnen hierboven.')],
    ['naam'=>'Helikopters, luchtvaart, verkeer en radar','staat'=>$staat('adsb')==='live'&&$staat('verkeer')==='live'?'live':($lucht?'deels':'gepland'),
      'uitleg'=>$lucht?'Module staat op de server. Live zodra zowel de eigen vliegtuigdata als het eigen verkeer recent binnenkomen (zie hierboven).':'In aanbouw.'],
    ['naam'=>'Apple-diensten, toestellen, statistieken en beheer','staat'=>$staat('apple')==='live'?'live':($apple?'deels':'gepland'),
      'uitleg'=>$apple?'Module staat op de server. Live zodra de eigen motor zelf weer of routes heeft opgehaald.':'In aanbouw.'],
    ['naam'=>'Pushmeldingen','staat'=>$push?'live':(docsModule('push.php')?'uit':'gepland'),'uitleg'=>'Alle pushmeldingen (P2000, waarschuwingen, nieuws, helikopters en beheer) gaan via deze server.'],
    ['naam'=>'Overstap van de apps en site naar api.a-alerts.nl','staat'=>setting('PUSH_ACTIEF')==='1'?'live':'gepland','uitleg'=>'Sinds 21-11-2026: alles draait hier; de oude Worker op workers.dev is op 27-11-2026 verwijderd.'],
  ];
  // --- settings present (names only)
  foreach(['P2000_PAGE_API_URL'=>'P2000.page','P2000_CODE'=>'Koyeb-aanmelding (website)','KOYEB_SUBPROTOCOL'=>'Koyeb-reserve (Homey)','VERKEER_URL'=>'Verkeer','ADSB_LOL_API_KEY'=>'adsb.lol','KNMI_WMS_KEY'=>'KNMI radar',
    'APN_P8_CERT'=>'APNs','FCM_SERVICE_ACCOUNT'=>'FCM','WEB_WEATHERKIT_P8'=>'WeatherKit','MAPS_SERVER_API_P8'=>'Apple Maps','WEB_MAPKIT_JS_P8'=>'MapKit JS',
    'HOMEY_WEBHOOK_ID'=>'Homey','BEHEER_USER'=>'Beheer-login','CLOUDFLARE_API_TOKEN'=>'D1-overname (afgerond)'] as $k=>$label)$out['config'][]=['label'=>$label,'aanwezig'=>docsSet($k)];
  return $out;
}
