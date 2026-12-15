<?php
declare(strict_types=1);
// Nationwide access per device (aa/landelijk.php): alerts outside the working area (landelijk = 1) must never reach ordinary
// users, the website, Homey, widgets or the statistics. Part 1 reads every query in the code; part 2 runs the real
// functions on an in-memory SQLite database. No network, no MariaDB.
putenv('AALERTS_KEY'); putenv('PUSH_ACTIEF'); putenv('LANDELIJK_OPSLAAN');
require __DIR__.'/../web/_core/aa/landelijk.php';
require __DIR__.'/../web/_core/aa/beheer.php';
require __DIR__.'/../web/_core/aa/heli-lib.php';
require __DIR__.'/../web/_core/aa/uitleg.php';
require __DIR__.'/../web/_core/aa/bronnen-parse.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }

// ------------------------------------------------------------------ 1. every query on meldingen in the code
$web=realpath(__DIR__.'/../web');
$it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($web,FilesystemIterator::SKIP_DOTS));
// Queries that read meldingen without returning alerts to anyone outside the beheer/private routes, or that are not ours.
$vrij=[
  'aa/meldingen.php'=>['SELECT guid FROM meldingen WHERE guid IN','FROM meldingen m LEFT JOIN overrides o ON o.guid = m.guid";','COALESCE(MAX(volgorde),0)+1 AS v FROM meldingen'],
  'private-api.php'=>['FROM meldingen GROUP BY bron','$own=$db->prepare('],   // READ_TOKEN only (private comparison)
  'aa/d1.php'=>['aaD1('],                                                      // the remote D1 copy, not this table
];
$geteld=0; $gw=0;
$vrijW=[
  'aa/bronnen.php'=>["WHERE w.id = ?'","SELECT 1 FROM waarschuwingen LIMIT 1","SELECT start_at FROM waarschuwingen WHERE id = ?","WHERE bron = 'burgernet' AND status = 'actief'",
    "WHERE w.bron IN ('amber', 'vermistkind') AND w.status = 'actief'","WHERE bron = 'vnog'","WHERE bron = 'knmi' AND end_at >= ? AND status","COALESCE(MAX(volgorde),0)+1 AS v FROM waarschuwingen",
    "DELETE FROM waarschuwingen","(SELECT id FROM waarschuwingen)","WHERE bron = 'burgernet' AND updated_at > ? ORDER BY updated_at DESC LIMIT 6"],
  'docs-status.php'=>['FROM waarschuwingen WHERE bron = ?'],   // private status (docs login), counts only
];
foreach($it as $f){
  if($f->getExtension()!=='php')continue;
  $rel=substr($f->getPathname(),strlen($web.'/_core/')); $regels=file($f->getPathname()); $src=implode('',$regels);
  preg_match_all('/\b(FROM|JOIN)\s+meldingen\b/i',$src,$hits,PREG_OFFSET_CAPTURE);
  foreach($hits[0] as [$x,$pos]){
    $geteld++;
    // The statement: from FROM/JOIN to the end of the SQL string (the first terminator), at most 900 characters.
    $rest=substr($src,$pos,900); $eind=strlen($rest);
    foreach(["');","\");","';","\";","',[","\",[","')->","\")->",'->execute'] as $term){ $k=strpos($rest,$term); if($k!==false&&$k<$eind)$eind=$k; }
    $stmt=substr($rest,0,$eind); $regelNr=substr_count(substr($src,0,$pos),"\n")+1; $r=$regels[$regelNr-1];
    $ok=str_contains($stmt,'landelijk');
    foreach($vrij[$rel]??[] as $v)if(str_contains($r,$v))$ok=true;
    if(str_contains($r,'const AA_SELECT_BASIS'))$ok=true;
    t($ok,"query zonder landelijk-filter: $rel:$regelNr ".trim($r));
  }
  // Warnings: the same rule. The intake (bronnen.php) reads its own rows to compare and end them; those never go to users.
  preg_match_all('/\b(FROM|JOIN)\s+waarschuwingen\b/i',$src,$hits,PREG_OFFSET_CAPTURE);
  foreach($hits[0] as [$x,$pos]){
    $gw++; $rest=substr($src,$pos,900); $eind=strlen($rest);
    foreach(["');","\");","';","\";","',[","\",[","')->","\")->",'->execute'] as $term){ $k=strpos($rest,$term); if($k!==false&&$k<$eind)$eind=$k; }
    $stmt=substr($rest,0,$eind); $regelNr=substr_count(substr($src,0,$pos),"\n")+1; $r=$regels[$regelNr-1];
    $ok=str_contains($stmt,'landelijk')||str_contains($r,'const AA_PUBLIC_SELECT_BASIS');
    foreach($vrijW[$rel]??[] as $v)if(str_contains($r,$v))$ok=true;
    t($ok,"waarschuwing-query zonder landelijk-filter: $rel:$regelNr ".trim($r));
  }
  if(!in_array($rel,['aa/landelijk.php','aa/waarschuwingen.php'],true))t(!str_contains($src,'AA_PUBLIC_SELECT_ALLE')&&!str_contains($src,'AA_PUBLIC_SELECT_BASIS'),"AA_PUBLIC_SELECT_ALLE/BASIS buiten landelijk.php/waarschuwingen.php: $rel");
  if(preg_match_all('/aaGetWarning\([^()]*(\([^()]*\)[^()]*)*\)/',$src,$mm))foreach($mm[0] as $call)if(preg_match('/,\s*true\s*\)$/',$call))t(in_array($rel,['aa/push.php','aa/routes.php'],true),"aaGetWarning met landelijk buiten push/routes: $rel $call");
  if($rel!=='aa/landelijk.php')t(!str_contains($src,"'nieuws_land"),"landelijk nieuws (kv) buiten landelijk.php: $rel");
  t(!preg_match('/AA_SELECT(_ALLE)?\s*\.\s*([\'"])\s*WHERE/',$src),"AA_SELECT gevolgd door WHERE (moet AND zijn): $rel");
  if(!in_array($rel,['aa/landelijk.php','aa/meldingen.php'],true))t(!str_contains($src,'AA_SELECT_ALLE'),"AA_SELECT_ALLE buiten landelijk.php/meldingen.php: $rel");
  if($rel!=='aa/meldingen.php')t(!str_contains($src,'AA_SELECT_BASIS'),"AA_SELECT_BASIS buiten meldingen.php: $rel");
  // aaGetMelding with access to nationwide alerts: only the push drain, the routes after the device check, and uitleg (pass-through).
  if(preg_match_all('/aaGetMelding\(([^()]|\([^()]*\))*\)/',$src,$mm))foreach($mm[0] as $call){
    if(substr_count($call,',')>=2&&!str_contains($call,'string $guid'))t(in_array($rel,['aa/push.php','aa/routes.php','aa/uitleg.php'],true),"aaGetMelding met landelijk buiten push/routes/uitleg: $rel $call");
  }
}
t($geteld>=30,"alle queries op meldingen gevonden ($geteld)");
t($gw>=20,"alle queries op waarschuwingen gevonden ($gw)");
$routes=file_get_contents($web.'/_core/aa/routes.php');
foreach(preg_split('/\n/',$routes) as $r)if(str_contains($r,',true)')&&(str_contains($r,'aaGetMelding')||str_contains($r,'aaUitlegVoor')))t(str_contains($r,'aaLandelijkToestel()'),'landelijke melding in routes alleen na aaLandelijkToestel(): '.trim($r));
t(str_contains($routes,"aaListMeldingenGebied(")&&preg_match("/\\(\\\$gebied==='nl'\\|\\|\\\$gebied==='straal'\\)&&aaLandelijkToestel\\(\\)/",$routes)===1,'gebied alleen na aaLandelijkToestel()');
t(substr_count($routes,'AA_LANDELIJK_HEADERS')>=6,'landelijke antwoorden zijn nooit cachebaar');
t(AA_LANDELIJK_HEADERS['Cache-Control']==='private, no-store','private, no-store');
t(str_contains($routes,"aaListWarningsGebied(")&&str_contains($routes,"aaListNieuwsGebied(")&&str_contains($routes,"aaGetNieuwsLandelijk("),'routes voor waarschuwingen en nieuws met gebied');
foreach(['aaListWarningsGebied(','aaListNieuwsGebied(','aaGetNieuwsLandelijk(',"aaGetWarning(rawurldecode(\$m[1]),true)"] as $fn)
  foreach(preg_split('/\n/',$routes) as $r)if(str_contains($r,$fn))t(str_contains($r,'aaLandelijkToestel()')||preg_match('/^\s*(try\{ )?aaReply\(200,aaList/',$r)===1,"$fn alleen na aaLandelijkToestel(): ".trim($r));
t(substr_count($routes,"if((\$gebied==='nl'||\$gebied==='straal')&&aaLandelijkToestel())")===3,'meldingen, waarschuwingen en nieuws met gebied alleen na aaLandelijkToestel()');


// ------------------------------------------------------------------ 2. the functions on a real (SQLite) database
if(!in_array('sqlite',PDO::getAvailableDrivers(),true)){ echo "PASS (alleen statisch, geen pdo_sqlite): $geteld queries gecontroleerd\n"; exit(0); }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$GLOBALS['aaTestDb']=$db;
$db->exec("CREATE TABLE meldingen (guid TEXT PRIMARY KEY, title TEXT NOT NULL, full_melding TEXT, dienst TEXT, prioriteit TEXT, datum INTEGER NOT NULL, locatie TEXT, lat REAL, lon REAL,
  stad TEXT, regio TEXT, capcode TEXT, categorie TEXT, grip TEXT, opschaling TEXT, eenheden TEXT, voertuigen TEXT, link TEXT, views INTEGER NOT NULL DEFAULT 0,
  created_at INTEGER NOT NULL, incident TEXT, vlaggen TEXT, dedup_key TEXT, bron TEXT, volgorde INTEGER, landelijk INTEGER NOT NULL DEFAULT 0)");
$db->exec("CREATE TABLE overrides (guid TEXT PRIMARY KEY, hidden INTEGER NOT NULL DEFAULT 0, title TEXT, categorie TEXT, locatie TEXT, lat REAL, lon REAL, updated_at INTEGER)");
$db->exec("CREATE TABLE installs (id TEXT PRIMARY KEY, platform TEXT NOT NULL, model TEXT, os_version TEXT, app_version TEXT, build TEXT, apple_login INTEGER NOT NULL DEFAULT 0,
  push INTEGER NOT NULL DEFAULT 0, language TEXT, first_seen INTEGER NOT NULL, last_seen INTEGER NOT NULL, landelijk INTEGER NOT NULL DEFAULT 0, landelijk_sinds INTEGER)");
$db->exec("CREATE TABLE devices (token TEXT PRIMARY KEY, platform TEXT, environment TEXT, language TEXT, app_version TEXT, enabled INTEGER, plaatsen TEXT, diensten TEXT, prioriteiten TEXT,
  quiet INTEGER, quiet_from INTEGER, quiet_to INTEGER, critical INTEGER, radius_km REAL, lat REAL, lon REAL, created_at INTEGER, updated_at INTEGER, eigen INTEGER DEFAULT 0,
  via_worker INTEGER DEFAULT 0, gebied TEXT NOT NULL DEFAULT 'regio')");
$db->exec("CREATE TABLE device_install (token TEXT PRIMARY KEY, install_id TEXT NOT NULL, at INTEGER)");
$db->exec("CREATE TABLE device_prefs (token TEXT PRIMARY KEY, data TEXT NOT NULL, updated_at INTEGER)");
$db->exec("CREATE TABLE kv (key TEXT PRIMARY KEY, value TEXT, at INTEGER)");

$nu=aaNow();
$ins=$db->prepare('INSERT INTO meldingen (guid, title, full_melding, dienst, prioriteit, datum, lat, lon, stad, eenheden, voertuigen, created_at, incident, landelijk, vlaggen) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
$rij=fn($g,$titel,$dienst,$min,$lat,$lon,$stad,$land,$inc=null,$vl=null)=>$ins->execute([$g,$titel,$titel,$dienst,'P 1',$nu-$min*60000,$lat,$lon,$stad,'[{"code":"0123456","naam":"TS"}]','[]',$nu-$min*60000,$inc,$land,$vl]);
$rij('regio-0001-aaaa','P 1 BR woning Apeldoorn','brandweer',5,52.21,5.97,'Apeldoorn',0,'regio-0001-aaaa');
$rij('regio-0002-aaaa','A1 Reanimatie Apeldoorn','ambulance',8,null,null,'Apeldoorn',0,'regio-0001-aaaa');
$rij('land-0001-bbbbb','P 1 BR woning Rotterdam','brandweer',3,51.92,4.48,'Rotterdam',1,'regio-0001-aaaa');   // incident set on purpose: must still not leak
$rij('land-0002-bbbbb','A1 Lifeliner Groningen','traumaheli',6,53.22,6.57,'Groningen',1);
$dc=aaLandelijkCentrum('Deventer'); $rij('land-0003-bbbbb','P 2 Gaslucht Deventer','brandweer',4,$dc[0],$dc[1],'Deventer',1,null,'plaatscentrum'); // as aaIngestLandelijk stores it

$gids=fn(array $l)=>array_column($l,'guid');
// The normal list, details, incident history, uitleg, views, heli: only the working area.
t($gids(aaListMeldingen())===['regio-0001-aaaa','regio-0002-aaaa'],'gewone lijst zonder landelijke meldingen');
t($gids(aaListMeldingen(1000,null,'Rotterdam'))===[],'ook niet via ?plaats=');
t($gids(aaListMeldingen(1000,null,null,'0123456'))===['regio-0001-aaaa','regio-0002-aaaa'],'ook niet via ?eenheid=');
t(aaGetMelding('land-0001-bbbbb')===null&&aaGetMelding('land-0001-bbbbb',true)===null,'details van landelijke melding: 404 (ook in beheer)');
t(aaGetMelding('regio-0001-aaaa')['guid']==='regio-0001-aaaa','details regionaal');
t($gids(aaIncidentMeldingen('regio-0001-aaaa'))===['regio-0002-aaaa','regio-0001-aaaa'],'incidentverloop zonder landelijke melding');
t(aaUitlegVoor('land-0001-bbbbb')===null,'uitleg landelijk: 404');
t(aaAddView('land-0001-bbbbb')===null,'view op landelijke melding telt niet');
t(!in_array('land-0002-bbbbb',$gids(aaRecenteHeliMeldingen($nu)),true),'helikopter-koppeling zonder landelijke melding');
foreach(aaListMeldingen() as $m)t(!isset($m['landelijk']),'geen landelijk-veld bij regionale melding');

// Device recognition: header + install with landelijk = 1 (and a valid token when the gate is on).
$db->exec("INSERT INTO installs (id, platform, model, os_version, app_version, build, push, language, first_seen, last_seen) VALUES
  ('a06bad13-1111-4222-8333-444455556666','ios','iPhone16,2','26.2','2.1.0','130',1,'nl',1,$nu),
  ('b0000000-1111-4222-8333-444455556666','android','Pixel 9','16','2.1.0','88',0,'nl',1,".($nu-1000).")");
$probeer=function(?string $id){ if($id===null)unset($_SERVER['HTTP_X_AALERTS_INSTALLATIE']); else $_SERVER['HTTP_X_AALERTS_INSTALLATIE']=$id;
  return aaInstallLandelijk(aaInstallIdUitHeader()); };  // aaLandelijkToestel() without its per-request cache
t(!$probeer(null),'zonder header niet landelijk');
t(!$probeer('a06bad13-1111-4222-8333-444455556666'),'gewoon toestel niet landelijk');
t(!$probeer('zzz'),'ongeldige header niet landelijk');

// Beheer: list, search and switch.
$b=aaBeheerToestellen([]); t($b['totaal']===2&&$b['toestellen'][0]['code']==='A06B-AD13','beheer: lijst, nieuwste eerst');
t($b['toestellen'][0]['push']===true&&$b['toestellen'][0]['landelijk']===false&&$b['toestellen'][0]['landelijk_sinds']===null,'beheer: velden');
t(aaBeheerToestellen(['zoek'=>'A06B-AD13'])['totaal']===1&&aaBeheerToestellen(['zoek'=>'a06bad'])['totaal']===1,'beheer: zoek op code met en zonder streepje');
t(aaBeheerToestellen(['zoek'=>'pixel'])['totaal']===1&&aaBeheerToestellen(['zoek'=>'android'])['totaal']===1,'beheer: zoek op model en platform');
$aan=aaZetLandelijk(['id'=>'a06bad13-1111-4222-8333-444455556666','aan'=>true]);
t($aan['landelijk']===true&&is_string($aan['landelijk_sinds']),'beheer: landelijk aan');
t(aaBeheerToestellen(['landelijk'=>'1'])['totaal']===1,'beheer: filter alleen landelijk');
t($probeer('A06BAD13-1111-4222-8333-444455556666'),'landelijk toestel herkend (hoofdletters)');
try{ aaZetLandelijk(['id'=>'c0000000-1111-4222-8333-444455556666','aan'=>true]); t(false,'onbekend toestel'); }catch(AaHttpError $e){ t($e->status===404,'onbekend toestel: 404'); }
try{ aaZetLandelijk(['id'=>'a06bad13-1111-4222-8333-444455556666','aan'=>'ja']); t(false,'aan moet bool'); }catch(AaHttpError $e){ t($e->status===400,'aan moet bool: 400'); }

// With the token gate on, the header alone is not enough.
putenv('AALERTS_KEY=testsleutel'); $_SERVER['HTTP_X_AALERTS_INSTALLATIE']='a06bad13-1111-4222-8333-444455556666'; unset($_SERVER['HTTP_X_AALERTS_TOKEN']);
t(!aaLandelijkToestel(),'zonder geldige token geen landelijke toegang');
putenv('AALERTS_KEY');

// Nationwide lists (only reached after aaLandelijkToestel()).
t($gids(aaListMeldingenGebied('nl'))===['land-0001-bbbbb','land-0003-bbbbb','regio-0001-aaaa','land-0002-bbbbb','regio-0002-aaaa'],'gebied=nl: alles, nieuwste eerst');
t($gids(aaListMeldingenGebied('nl',2))===['land-0001-bbbbb','land-0003-bbbbb'],'gebied=nl: limit');
t($gids(aaListMeldingenGebied('nl',100,aaIso($nu-4*60000)))===['regio-0001-aaaa','land-0002-bbbbb','regio-0002-aaaa'],'gebied=nl: before');
$r=aaListMeldingenGebied('straal',100,null,52.2,6.0,25);
t($gids($r)===['land-0003-bbbbb','regio-0001-aaaa','regio-0002-aaaa'],'gebied=straal: 25 km rond Apeldoorn (incl. plaatscentra)');
t(aaListMeldingenGebied('nl')[0]['landelijk']===true&&aaListMeldingenGebied('nl')[0]['provincie']==='','landelijke melding gemarkeerd');
t(($r[0]['plaatscentrum']??false)===true,'landelijk zonder coördinaat: plaatscentrum');
t($gids(aaListMeldingenGebied('straal',100,null,51.92,4.48,5))===['land-0001-bbbbb'],'gebied=straal: Rotterdam 5 km');
try{ aaListMeldingenGebied('straal',100,null,null,null,25); t(false,'straal zonder plek'); }catch(AaGebiedFout){}
t(aaGetMelding('land-0001-bbbbb',false,true)['landelijk']===true,'details landelijk alleen met vlag');

// Parsing: the stream parser keeps outside alerts apart, the old one still drops them.
$k=['id'=>'0f0f0f0f-1111-2222-3333-444455556666','stad'=>'Rotterdam','p2000'=>'P 1 BR woning Rotterdam','timestamp'=>intdiv($nu,1000)-30,'dienst'=>'brandweer','capcodes'=>[]];
t(aaFromKoyeb($k)===null,'aaFromKoyeb laat buiten werkgebied weg');
t(aaFromStroomAlle($k)['landelijk']===1,'aaFromStroomAlle markeert landelijk');
t(aaFromStroomAlle(['stad'=>'Apeldoorn']+$k)['landelijk']===0&&aaFromKoyeb(['stad'=>'Apeldoorn']+$k)!==null,'werkgebied ongewijzigd');
t(aaLandelijkCentrum('Deventer')!==null&&aaLandelijkCentrum('Bestaat Niet')===null,'plaatscentrum landelijk');

// Push: nationwide alerts only to devices with nationwide access and gebied nl/straal.
$dev=$db->prepare("INSERT INTO devices (token, platform, environment, language, enabled, plaatsen, diensten, prioriteiten, quiet, quiet_from, quiet_to, critical, radius_km, lat, lon, created_at, updated_at, eigen, gebied)
  VALUES (?,?,?,?,1,?,'[]','[]',0,1380,420,1,?,?,?,1,1,1,?)");
$dev->execute(['tok-gewoon','ios','production','nl','["Apeldoorn"]',null,null,null,'regio']);
$dev->execute(['tok-gewoon-nl','ios','production','nl','[]',null,null,null,'nl']);            // asks nl, but its install has no access
$dev->execute(['tok-land-nl','ios','production','nl','["Apeldoorn"]',null,null,null,'nl']);
$dev->execute(['tok-land-straal','ios','production','nl','["Apeldoorn"]',20,51.9,4.5,'straal']);
$dev->execute(['tok-land-regio','ios','production','nl','["Apeldoorn"]',null,null,null,'regio']);
$db->exec("INSERT INTO device_install (token, install_id, at) VALUES ('tok-gewoon','b0000000-1111-4222-8333-444455556666',1),('tok-gewoon-nl','b0000000-1111-4222-8333-444455556666',1),
  ('tok-land-nl','a06bad13-1111-4222-8333-444455556666',1),('tok-land-straal','a06bad13-1111-4222-8333-444455556666',1),('tok-land-regio','a06bad13-1111-4222-8333-444455556666',1)");
$rotterdam=['guid'=>'land-0001-bbbbb','title'=>'BR woning Rotterdam','full_melding'=>'P 1 BR woning Rotterdam','dienst'=>'brandweer','prioriteit'=>'P1','datum'=>$nu,'stad'=>'Rotterdam','lat'=>51.92,'lon'=>4.48,'landelijk'=>1,'eenheden'=>[]];
$groningen=['guid'=>'land-0002-bbbbb','stad'=>'Groningen','lat'=>53.22,'lon'=>6.57,'title'=>'Lifeliner','dienst'=>'traumaheli']+$rotterdam;
$apeldoorn=['guid'=>'regio-0001-aaaa','stad'=>'Apeldoorn','lat'=>52.21,'lon'=>5.97,'landelijk'=>0]+$rotterdam;
$o=aaOntvangersVoorMelding($rotterdam); sort($o);
t($o===['tok-land-nl','tok-land-straal'],'landelijke melding: alleen landelijke toestellen met nl/straal ('.implode(',',$o).')');
t(aaOntvangersVoorMelding($groningen)===['tok-land-nl'],'straal: alleen binnen de straal');
$o=aaOntvangersVoorMelding($apeldoorn); sort($o);
t($o===['tok-gewoon','tok-gewoon-nl','tok-land-nl','tok-land-regio'],'regionale melding: zoals nu, plus nl (straal buiten bereik) ('.implode(',',$o).')');
$db->exec("UPDATE devices SET diensten = '[\"ambulance\"]' WHERE token = 'tok-land-nl'");
t(aaOntvangersVoorMelding($rotterdam)===['tok-land-straal'],'diensten-filter blijft gelden bij nl');
$db->exec("UPDATE devices SET diensten = '[]' WHERE token = 'tok-land-nl'");
$db->exec("INSERT INTO device_prefs (token, data) VALUES ('tok-land-nl','{\"verbergTest\":true}')");
t(!in_array('tok-land-nl',aaOntvangersVoorMelding(['full_melding'=>'Testoproep Rotterdam']+$rotterdam),true),'verborgen soorten blijven gelden');

// ------------------------------------------------------------------ deel 2: waarschuwingen
$db->exec("CREATE TABLE waarschuwingen (id TEXT PRIMARY KEY, bron TEXT NOT NULL, titel TEXT, tekst TEXT, tekst_en TEXT, plaats TEXT, niveau TEXT, soort TEXT, start_at INTEGER NOT NULL,
  end_at INTEGER, status TEXT NOT NULL, gebied TEXT, lat REAL, lon REAL, link TEXT, first_seen INTEGER NOT NULL, updated_at INTEGER NOT NULL, notified TEXT, volgorde INTEGER, landelijk INTEGER NOT NULL DEFAULT 0)");
$db->exec("CREATE TABLE waarschuwing_overrides (id TEXT PRIMARY KEY, hidden INTEGER NOT NULL DEFAULT 0, ended_at INTEGER, updated_at INTEGER)");
$db->exec("CREATE TABLE waarschuwing_knmi (id TEXT PRIMARY KEY, data TEXT)");
$wi=$db->prepare("INSERT INTO waarschuwingen (id, bron, titel, tekst, plaats, niveau, start_at, status, gebied, lat, lon, first_seen, updated_at, landelijk) VALUES (?,?,?,?,?,?,?,'actief',?,?,?,1,1,?)");
$vierkant=fn($la,$lo)=>json_encode([[[$lo-0.05,$la-0.05],[$lo+0.05,$la-0.05],[$lo+0.05,$la+0.05],[$lo-0.05,$la+0.05],[$lo-0.05,$la-0.05]]]);
$wi->execute(['nlalert:regio','nlalert','NL-Alert Apeldoorn','Ramen dicht',null,null,$nu-60000,$vierkant(52.21,5.97),52.21,5.97,0]);
$wi->execute(['nlalert:rdam','nlalert','NL-Alert Rotterdam','Ramen dicht',null,null,$nu-50000,$vierkant(51.92,4.48),51.92,4.48,1]);
$wi->execute(['burgernet:9999','burgernet','Vermist in Groningen','Let op',  'Groningen',null,$nu-40000,null,53.22,6.57,1]);
$wi->execute(['knmi:1:2026:noord-holland','knmi','Wind','Zware windstoten','Noord-Holland','orange',$nu-30000,$vierkant(52.6,4.8),52.6,4.8,1]);
$wids=fn(array $l)=>array_column($l,'id');
t($wids(aaListWarnings())===['nlalert:regio'],'gewone waarschuwingenlijst zonder landelijke');
t(aaGetWarning('nlalert:rdam')===null&&aaGetWarning('burgernet:9999')===null,'details van landelijke waarschuwing: 404');
$o=aaGetWarning('knmi:1:2026:noord-holland'); t($o===null||(($o['opgeheven']??false)===true&&!isset($o['landelijk'])&&$o['plaats']===null),'landelijke KNMI voor gewoon toestel: 404 of het algemene "opgeheven"-antwoord');
$o=aaGetWarning('knmi:7:2026-12-15T06:00:00Z:noord-holland'); t($o===null||!isset($o['landelijk']),'echte KNMI-id per provincie: geen inhoud');
t($wids(aaListWarningsGebied('nl'))===['knmi:1:2026:noord-holland','burgernet:9999','nlalert:rdam','nlalert:regio'],'gebied=nl: alle waarschuwingen');
t(aaListWarningsGebied('nl')[0]['landelijk']===true&&!isset(aaListWarningsGebied('nl')[3]['landelijk']),'landelijk-veld alleen bij landelijke waarschuwing');
t($wids(aaListWarningsGebied('straal',null,false,false,51.95,4.5,10))===['nlalert:rdam'],'gebied=straal: raakt de cirkel');
t($wids(aaListWarningsGebied('straal',null,false,false,53.2,6.55,5))===['burgernet:9999'],'gebied=straal: punt binnen de straal');
t(aaGetWarning('nlalert:rdam',true)['landelijk']===true,'detail landelijk alleen met vlag');
// Push of warnings: outside the working area only to devices with nationwide access.
foreach(['tok-gewoon','tok-gewoon-nl','tok-land-nl','tok-land-straal','tok-land-regio'] as $tk)$db->exec("INSERT OR REPLACE INTO device_prefs (token, data) VALUES ('$tk','{\"nlalert\":true,\"burgernet\":false,\"knmi\":[\"orange\",\"red\"]}')");
$o=aaOntvangersVoorWaarschuwing(['id'=>'nlalert:rdam','kind'=>'n'],aaGetWarning('nlalert:rdam',true)); sort($o);
t($o===['tok-land-nl','tok-land-straal'],'landelijke NL-Alert: alleen landelijke toestellen (nl en straal rond Rotterdam) ('.implode(',',$o).')');
t(aaOntvangersVoorWaarschuwing(['id'=>'burgernet:9999','kind'=>'n'],aaGetWarning('burgernet:9999',true))===[],'Burgernet staat standaard uit, ook landelijk');
$db->exec("INSERT OR REPLACE INTO device_prefs (token, data) VALUES ('tok-land-nl','{\"nlalert\":true,\"burgernet\":true,\"knmi\":[\"orange\",\"red\"]}')");
t(aaOntvangersVoorWaarschuwing(['id'=>'burgernet:9999','kind'=>'n'],aaGetWarning('burgernet:9999',true))===['tok-land-nl'],'Burgernet landelijk met voorkeur aan, alleen nl (straal ligt bij Rotterdam)');
t(aaOntvangersVoorWaarschuwing(['id'=>'knmi:1:2026:noord-holland','kind'=>'n'],aaGetWarning('knmi:1:2026:noord-holland',true))===['tok-land-nl'],'KNMI landelijk: voorkeur niveau oranje, niet in straal Rotterdam');
$o=aaOntvangersVoorWaarschuwing(['id'=>'nlalert:regio','kind'=>'n'],aaGetWarning('nlalert:regio')); sort($o);
t(in_array('tok-gewoon',$o,true)&&in_array('tok-land-regio',$o,true),'regionale NL-Alert: zoals nu naar gewone toestellen');
// Parsers: outside the working area is only kept with $alle.
$ring=[[4.4,51.9],[4.5,51.9],[4.5,52.0],[4.4,52.0],[4.4,51.9]]; $tekst=implode(' ',array_map(fn($p)=>$p[1].','.$p[0],$ring));
$a=['id'=>'abc','area'=>$tekst,'message'=>'Test. Ramen dicht.','start_at'=>'2026-12-15T07:00:00Z','type'=>'alert'];
t(aaFromNlAlert($a,$nu)===null&&aaFromNlAlert($a,$nu,true)['land']===1,'NL-Alert buiten werkgebied alleen met alle');
$b=['location'=>'Rotterdam','report'=>'Vermist: man in Rotterdam','link'=>'https://www.burgernet.nl/burgernet/123456','date'=>'15-12-2026','time'=>'08:00'];
t(aaFromBurgernet($b,$nu)===null&&aaFromBurgernet($b,$nu,true)['land']===1&&aaFromBurgernet($b,$nu,true)['plaats']==='Rotterdam','Burgernet buiten werkgebied alleen met alle');
t(aaFromBurgernet(['location'=>'Apeldoorn']+$b,$nu)['land']===0,'Burgernet Apeldoorn ongewijzigd');
$knmi=['warning_events'=>[['id'=>7,'label'=>'Wind','periods'=>[['starts_at'=>'2026-12-15T06:00:00Z','ends_at'=>'2026-12-15T20:00:00Z','parts'=>[
  ['level'=>'orange','area_description'=>'Noord-Holland','geometry'=>['type'=>'Polygon','coordinates'=>[[[4.5,52.4],[5.0,52.4],[5.0,52.9],[4.5,52.9],[4.5,52.4]]]]],
  ['level'=>'yellow','area_description'=>'Gelderland','geometry'=>['type'=>'Polygon','coordinates'=>[[[5.6,51.9],[6.5,51.9],[6.5,52.4],[5.6,52.4],[5.6,51.9]]]]]]]]]]];
$r=aaFromKnmi($knmi,$nu); $l=aaFromKnmiLandelijk($knmi,$nu);
t(count($r)===1&&$r[0]['niveau']==='yellow'&&empty($r[0]['land']),'KNMI regionaal: alleen Gelderland (ongewijzigd)');
t(count($l)===1&&$l[0]['niveau']==='orange'&&$l[0]['land']===1&&$l[0]['plaats']==='Noord-Holland'&&str_ends_with($l[0]['id'],':noord-holland'),'KNMI landelijk: per provincie, eigen id');

// ------------------------------------------------------------------ deel 2: nieuws (kv, nooit in de nieuwstabel)
$db->exec("CREATE TABLE nieuws (id TEXT PRIMARY KEY, soort TEXT, bron TEXT, ref TEXT, titel TEXT, intro TEXT, plaats TEXT, lat REAL, lon REAL, url TEXT, categorie TEXT, status TEXT, niveau TEXT,
  at INTEGER, updated_at INTEGER, created_at INTEGER, data TEXT, foto TEXT, hidden INTEGER DEFAULT 0, notified TEXT)");
foreach(['nieuws_updates (id INTEGER PRIMARY KEY, nieuws_id TEXT, titel TEXT, tekst TEXT, url TEXT, foto TEXT, at INTEGER, created_at INTEGER)','nieuws_liveblog (id TEXT PRIMARY KEY, at INTEGER)','nieuws_stockfoto (id TEXT PRIMARY KEY, foto TEXT, at INTEGER)'] as $tb)$db->exec("CREATE TABLE $tb");
if(method_exists($db,'sqliteCreateFunction'))$db->sqliteCreateFunction('GREATEST',fn(...$a)=>(string)max($a),-1); // text: PDO binds the bound times as text (13 digits, so the order holds)
$db->exec("INSERT INTO nieuws (id, soort, bron, titel, plaats, at, updated_at, created_at, data) VALUES ('p-000000000001','politie','politie','Inbraak Apeldoorn','Apeldoorn',".($nu-3600000).",1,1,'{}')");
$pol=['id'=>'p-00000000000a','bronId'=>'x1','titel'=>'Overval Rotterdam','intro'=>'Getuigen gezocht','alineas'=>[['titel'=>null,'tekst'=>'Tekst']],'at'=>$nu-600000,'url'=>'https://www.politie.nl/x',
  'plaats'=>'Rotterdam','plaatsen'=>[],'gebied'=>'Rotterdam','lat'=>51.92,'lon'=>4.48,'categorie'=>'algemeen','landelijk'=>true];
$db->prepare('INSERT INTO kv (key, value, at) VALUES (?,?,?)')->execute(['nieuws_land:p-00000000000a',json_encode($pol),$nu]);
$db->prepare('INSERT INTO kv (key, value, at) VALUES (?,?,?)')->execute(['nieuws_land_lijst:nl',json_encode(['p-00000000000a']),$nu]);
$nids=fn(array $l)=>array_column($l,'id');
t($nids(aaListNieuws('https://x'))===['p-000000000001'],'gewone nieuwslijst zonder landelijk nieuws');
t(aaGetNieuws('https://x','p-00000000000a')===null,'detail landelijk nieuws niet via gewone route');
t($nids(aaListNieuwsGebied('https://x','nl'))===['p-00000000000a','p-000000000001'],'gebied=nl: politienieuws van heel Nederland erbij');
t(aaListNieuwsGebied('https://x','nl')[0]['landelijk']===true,'landelijk nieuws gemarkeerd');
t(aaGetNieuwsLandelijk('https://x','p-00000000000a')['alineas'][0]['tekst']==='Tekst','detail landelijk nieuws (alleen na toegangscontrole in routes)');
t(aaLandelijkOnderdelen()[0]==='p2000'&&in_array('waarschuwingen',aaLandelijkOnderdelen(),true)&&in_array('nieuws',aaLandelijkOnderdelen(),true),'toegang: onderdelen');

// ------------------------------------------------------------------ deel 3: veiligheidsregio's (regios=<nr>,<nr>)
$db->exec('ALTER TABLE meldingen ADD COLUMN vr INTEGER NULL'); $db->exec('ALTER TABLE devices ADD COLUMN veiligheidsregios TEXT NULL');
$db->exec('UPDATE meldingen SET vr = 6 WHERE landelijk = 0');
t(aaVrAanvullen()===3,'regionummer aangevuld voor landelijke meldingen');
t((int)$db->query("SELECT vr FROM meldingen WHERE guid = 'land-0001-bbbbb'")->fetchColumn()===17&&(int)$db->query("SELECT vr FROM meldingen WHERE guid = 'land-0002-bbbbb'")->fetchColumn()===1,'Rotterdam 17, Groningen 1');
t(aaVrVan(52.21,5.97)===6&&aaVrVan(48.0,2.0)===null&&aaVrNaam('Veiligheidsregio Rotterdam-Rijnmond')===17,'punt-in-polygoon en regionaam');
t(aaRegiosParam('17, 6,abc,99,6')===[6,17]&&aaRegiosParam('')===[],'regios-parameter');
t($gids(aaListMeldingenGebied('nl',100,null,null,null,null,[17]))===['land-0001-bbbbb'],'meldingen regios=17');
t($gids(aaListMeldingenGebied('nl',100,null,null,null,null,[6]))===['regio-0001-aaaa','regio-0002-aaaa'],'meldingen regios=6: het werkgebied');
t($gids(aaListMeldingenGebied('nl',100,null,null,null,null,[1,17]))===['land-0001-bbbbb','land-0002-bbbbb'],'meldingen regios=1,17');
t($gids(aaListMeldingenGebied('straal',100,null,51.92,4.48,5,[1]))===[],'regios combineert met straal');
t($wids(aaListWarningsGebied('nl',null,false,false,null,null,null,[17]))===['nlalert:rdam'],'waarschuwingen regios=17 (gebied raakt de regio)');
t($wids(aaListWarningsGebied('nl',null,false,false,null,null,null,[6]))===['nlalert:regio'],'waarschuwingen regios=6');
t($wids(aaListWarningsGebied('nl',null,false,false,null,null,null,[1]))===['burgernet:9999'],'waarschuwingen regios=1 (punt)');
t($nids(aaListNieuwsGebied('https://x','nl',null,null,null,null,null,null,[17]))===['p-00000000000a'],'nieuws regios=17');
t($nids(aaListNieuwsGebied('https://x','nl',null,null,null,null,null,null,[6]))===['p-000000000001'],'nieuws regios=6');
// Push with chosen regions (only devices with access and gebied nl/straal).
$db->exec("UPDATE devices SET veiligheidsregios = '1' WHERE token = 'tok-land-nl'");
t(!in_array('tok-land-nl',aaOntvangersVoorMelding($rotterdam+['vr'=>17]),true)&&in_array('tok-land-nl',aaOntvangersVoorMelding($groningen+['vr'=>1]),true),'push: alleen meldingen in de gekozen regio');
t(!in_array('tok-land-nl',aaOntvangersVoorMelding($apeldoorn),true),'push: werkgebied telt als regio 6');
t(!in_array('tok-land-nl',aaOntvangersVoorWaarschuwing(['id'=>'nlalert:rdam','kind'=>'n'],aaGetWarning('nlalert:rdam',true)),true),'push waarschuwing: buiten gekozen regio');
$db->exec("UPDATE devices SET veiligheidsregios = NULL WHERE token = 'tok-land-nl'");
$d=aaDeviceFrom(['token'=>str_repeat('ab',32),'gebied'=>'nl','veiligheidsregios'=>[17,'6',99]],true); t($d['veiligheidsregios']===[6,17],'registratie: veiligheidsregios bovenaan');
$d=aaDeviceFrom(['token'=>str_repeat('ab',32),'settings'=>['gebied'=>'straal','radius_km'=>150,'lat'=>52.2,'lon'=>5.9,'veiligheidsregios'=>[6]]],true); t($d['veiligheidsregios']===[6]&&$d['radius_km']===150,'registratie: in settings, Mijn buurt tot 150 km');
$d=aaDeviceFrom(['token'=>str_repeat('ab',32),'gebied'=>'nl','veiligheidsregios'=>[17]],false); t($d['veiligheidsregios']===[]&&$d['gebied']==='regio','gewoon toestel: veiligheidsregios genegeerd');

aaZetLandelijk(['id'=>'a06bad13-1111-4222-8333-444455556666','aan'=>false]);
t(aaOntvangersVoorMelding($rotterdam)===[],'toegang uit: geen enkele landelijke push meer');
$o=aaOntvangersVoorMelding($apeldoorn); sort($o);
t($o===['tok-gewoon','tok-gewoon-nl','tok-land-nl','tok-land-regio'],'toegang uit: terug naar regio-gedrag (straal-toestel valt met zijn straal rond Rotterdam af, zoals nu) ('.implode(',',$o).')');
t(!$probeer('a06bad13-1111-4222-8333-444455556666'),'toegang uit: niet meer landelijk');

// Registration: gebied and radius > 100 km only count for an install with access.
$tok=str_repeat('ab',32);
$d=aaDeviceFrom(['token'=>$tok,'gebied'=>'nl','settings'=>['radius_km'=>150,'lat'=>52.2,'lon'=>5.9]],false);
t($d['gebied']==='regio'&&$d['radius_km']===null,'gewoon toestel: gebied genegeerd, straal max 100 zoals nu');
$d=aaDeviceFrom(['token'=>$tok,'gebied'=>'straal','settings'=>['radius_km'=>150,'lat'=>52.2,'lon'=>5.9]],true);
t($d['gebied']==='straal'&&$d['radius_km']===150,'landelijk toestel: straal tot 150 km');
$d=aaDeviceFrom(['token'=>$tok,'settings'=>['gebied'=>'nl']],true); t($d['gebied']==='nl','gebied ook in settings');

echo "PASS: landelijke meldingen alleen voor toestellen met landelijke toegang ($geteld queries gecontroleerd)\n";
