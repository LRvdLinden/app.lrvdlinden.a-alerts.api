<?php
declare(strict_types=1);
// "Mijn buurt" (radius_km with lat/lon): no push from outside the radius, for every device and every push path (Léon, 15-12-2026).
// Without a radius everything stays as it was. No database for the matching; an in-memory SQLite for the news push.
putenv('PUSH_ACTIEF'); putenv('AALERTS_KEY');
require __DIR__.'/../web/_core/aa/beheer.php';
require __DIR__.'/../web/_core/aa/bronnen-parse.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$nu=aaNow();
$dev=fn(array $x=[])=>$x+['token'=>'t','enabled'=>1,'plaatsen'=>[],'diensten'=>[],'prioriteiten'=>[],'quiet'=>0,'quiet_from'=>1380,'quiet_to'=>420,'critical'=>1,'radius_km'=>10.0,'lat'=>52.21,'lon'=>5.97];
$zonder=$dev(['radius_km'=>null,'lat'=>null,'lon'=>null]);
$m=fn(array $x=[])=>$x+['guid'=>'g','title'=>'BR woning','full_melding'=>'P 1 BR woning','dienst'=>'brandweer','prioriteit'=>'P1','datum'=>$nu,'stad'=>'Apeldoorn','lat'=>52.21,'lon'=>5.97,
  'capcode'=>'0123456','eenheden'=>[['code'=>'0123456','naam'=>'TS']],'locatie'=>'Straat'];
$ver=$m(['lat'=>52.40,'lon'=>6.40,'stad'=>'Deventer']);   // about 35 km away
$geenPlek=$m(['lat'=>null,'lon'=>null]);
$volg=['capcodes'=>['0123456']];

// (1) followed capcode
t(aaMeldingWanted($dev(),$volg,$m()),'capcode binnen de straal');
t(!aaMeldingWanted($dev(),$volg,$ver),'capcode buiten de straal: geen push');
t(!aaMeldingWanted($dev(),$volg,$geenPlek),'capcode zonder coördinaat bij straal: geen push');
t(aaMeldingWanted($zonder,$volg,$ver),'zonder straal: capcode volgen zoals nu');
// profiles keep the radius
$prof=['profielen'=>[['id'=>'a','actief'=>true,'diensten'=>[],'plaatsen'=>[],'prioriteiten'=>[],'altijd'=>true,'van'=>0,'tot'=>0,'dagen'=>[1,2,3,4,5,6,7],'nlalert'=>true,'burgernet'=>true,'knmi'=>['orange']]]];
t(!aaMeldingWanted($dev(),$prof,$ver)&&aaMeldingWanted($dev(),$prof,$m()),'profielen: alleen binnen de straal');
// (2) groot incident
$groot=['groot'=>['aan'=>true,'plaatsen'=>[]]]; $gm=fn($x)=>['grip'=>'1']+$x;
t(aaGrootWanted($dev(),$groot,$gm($m())),'groot incident binnen de straal');
t(!aaGrootWanted($dev(),$groot,$gm($ver))&&!aaGrootWanted($dev(),$groot,$gm($geenPlek)),'groot incident buiten de straal of zonder plek: geen push');
t(aaGrootWanted($zonder,$groot,$gm($ver)),'zonder straal: groot incident zoals nu');
// (3) warnings without area and point, Burgernet just outside, VNOG without place
$p=['nlalert'=>true,'burgernet'=>true,'knmi'=>['yellow','orange','red'],'vnog'=>true,'vermistkind'=>true,'amber'=>true];
t(!aaWithinRadius($dev(),['bron'=>'nlalert','gebied'=>null,'lat'=>null,'lon'=>null]),'waarschuwing zonder gebied en punt: niet binnen de straal');
t(!aaWantsPush($dev(),$p,['bron'=>'vnog','gebied'=>null,'lat'=>null,'lon'=>null,'plaats'=>'Apeldoorn']),'VNOG zonder plek bij straal: geen push');
t(!aaWantsPush($dev(),$p,['bron'=>'burgernet','gebied'=>null,'lat'=>52.21,'lon'=>6.12,'plaats'=>'Apeldoorn']),'Burgernet net buiten de straal (geen marge meer)');
t(aaWantsPush($dev(),$p,['bron'=>'burgernet','gebied'=>null,'lat'=>52.22,'lon'=>5.98,'plaats'=>'Apeldoorn']),'Burgernet binnen de straal');
t(aaWantsPush($zonder,$p,['bron'=>'vnog','gebied'=>null,'lat'=>null,'lon'=>null,'plaats'=>'Apeldoorn']),'zonder straal: VNOG zoals nu');
$knmi=['bron'=>'knmi','niveau'=>'orange','gebied'=>[[[6.5,52.4],[6.9,52.4],[6.9,52.6],[6.5,52.6],[6.5,52.4]]],'lat'=>52.5,'lon'=>6.7];
t(!aaWarningWanted($dev(),$p,$knmi)&&!aaWarningWanted($dev(),$prof+$p,$knmi),'KNMI-gebied buiten de straal (ook met profielen): geen push');
// (4) Vermist Kind
$kind=fn($la,$lo,$km)=>['bron'=>'vermistkind','gebied'=>[aaCircleRing(['lat'=>$la,'lon'=>$lo,'km'=>$km])],'lat'=>$la,'lon'=>$lo];
t(!aaWantsPush($dev(),$p,$kind(51.92,4.48,5)),'Vermist Kind ver weg: geen push bij straal');
t(aaWantsPush($dev(),$p,$kind(52.25,6.0,3)),'Vermist Kind dat de straal raakt');
t(aaWantsPush($zonder,$p,$kind(51.92,4.48,5)),'zonder straal: Vermist Kind zoals nu');
t(aaWantsPush($dev(),$p,['bron'=>'amber','gebied'=>null,'lat'=>null,'lon'=>null]),'AMBER Alert ongewijzigd (landelijk, voorgelegd aan Léon)');

// (5) news pushes (politie, 112, liveblog without warning)
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); $GLOBALS['aaTestDb']=$db;
$db->exec("CREATE TABLE nieuws (id TEXT PRIMARY KEY, soort TEXT, bron TEXT, ref TEXT, titel TEXT, plaats TEXT, lat REAL, lon REAL, data TEXT, hidden INTEGER DEFAULT 0)");
$db->exec("CREATE TABLE devices (token TEXT PRIMARY KEY, platform TEXT, environment TEXT, language TEXT, enabled INTEGER, plaatsen TEXT, diensten TEXT, prioriteiten TEXT, quiet INTEGER, quiet_from INTEGER,
  quiet_to INTEGER, critical INTEGER, radius_km REAL, lat REAL, lon REAL, eigen INTEGER DEFAULT 1)");
$db->exec("CREATE TABLE waarschuwingen (id TEXT PRIMARY KEY, bron TEXT, titel TEXT, tekst TEXT, tekst_en TEXT, plaats TEXT, niveau TEXT, soort TEXT, start_at INTEGER, end_at INTEGER, status TEXT,
  gebied TEXT, lat REAL, lon REAL, link TEXT, first_seen INTEGER, updated_at INTEGER, notified TEXT, volgorde INTEGER, landelijk INTEGER DEFAULT 0)");
$db->exec("CREATE TABLE waarschuwing_overrides (id TEXT PRIMARY KEY, hidden INTEGER DEFAULT 0, ended_at INTEGER, updated_at INTEGER)");
$db->exec("CREATE TABLE waarschuwing_knmi (id TEXT PRIMARY KEY, data TEXT)");
$db->exec("CREATE TABLE device_prefs (token TEXT PRIMARY KEY, data TEXT, updated_at INTEGER)");
$db->exec("INSERT INTO devices VALUES ('buurt','ios','production','nl',1,'[]','[]','[]',0,1380,420,1,10,52.21,5.97,1),('alles','ios','production','nl',1,'[]','[]','[]',0,1380,420,1,NULL,NULL,NULL,1)");
$db->exec("INSERT INTO device_prefs VALUES ('buurt','{\"nieuwsPolitie\":true,\"nieuwsRegio\":true,\"nieuwsLiveblog\":true}',1),('alles','{\"nieuwsPolitie\":true,\"nieuwsRegio\":true,\"nieuwsLiveblog\":true}',1)");
$db->exec("INSERT INTO nieuws VALUES ('p-000000000001','politie','politie','x','Inbraak','Apeldoorn',52.21,5.97,'{}',0),('p-000000000002','politie','politie','y','Inbraak','Uddel',52.26,5.77,'{}',0),
  ('r-000000000003','regionaal','112nieuws','z','Brand','Onbekend',NULL,NULL,'{}',0),('l-000000000004','liveblog','burgernet','burgernet:x','Zoekactie','Rotterdam',NULL,NULL,'{}',0),('l-000000000005','liveblog','burgernet','burgernet:y','Zoekactie','Apeldoorn',NULL,NULL,'{}',0)");
$o=fn($id)=>(function($x){sort($x);return $x;})(aaNieuwsOntvangers($id));
t($o('p-000000000001')===['alles','buurt'],'politienieuws binnen de straal');
t($o('p-000000000002')===['alles'],'politienieuws buiten de straal: alleen toestel zonder straal');
t($o('r-000000000003')===['alles'],'112-nieuws zonder plek: niet naar toestel met straal');
t($o('l-000000000004')===['alles'],'liveblog zonder waarschuwing buiten de straal: niet naar toestel met straal');
t($o('l-000000000005')===['alles','buurt'],'liveblog zonder waarschuwing in de straal (plaatscentrum)');
echo "PASS: Mijn buurt laat niets van buiten de straal door\n";
