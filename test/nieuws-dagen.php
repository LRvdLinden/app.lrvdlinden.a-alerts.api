<?php
declare(strict_types=1);
// News windows (A-Alerts 2.1.1): all news (politie.nl, 112 Nieuws, liveblogs, weather) stays 30 days in /v1/nieuws
// and /v1/nieuws/{id}; housekeeping does not remove anything before 90 days. In-memory SQLite, no network.
putenv('AALERTS_KEY'); putenv('PUSH_ACTIEF');
require __DIR__.'/../web/_core/aa/nieuws.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); $GLOBALS['aaTestDb']=$db;
$db->exec("CREATE TABLE nieuws (id TEXT PRIMARY KEY, soort TEXT, bron TEXT, ref TEXT, titel TEXT, intro TEXT, plaats TEXT, lat REAL, lon REAL, url TEXT, categorie TEXT, status TEXT, niveau TEXT,
  at TEXT, updated_at INTEGER, created_at INTEGER, data TEXT, foto TEXT, hidden INTEGER DEFAULT 0, notified TEXT)");
foreach(['nieuws_updates (id INTEGER PRIMARY KEY, nieuws_id TEXT, titel TEXT, tekst TEXT, url TEXT, foto TEXT, at TEXT, created_at INTEGER)','nieuws_liveblog (id TEXT PRIMARY KEY, at INTEGER)',
  'nieuws_stockfoto (id TEXT PRIMARY KEY, foto TEXT, at INTEGER)','kv (key TEXT PRIMARY KEY, value TEXT, at INTEGER)'] as $tb)$db->exec("CREATE TABLE $tb");
// Times as TEXT (13 digits, so the order holds): PDO hands integers to a PHP SQLite function as 32 bits.
$db->sqliteCreateFunction('GREATEST',fn(...$a)=>(string)max(array_map('intval',$a)),-1);
$nu=aaNow(); $dag=86400000;
$ins=$db->prepare("INSERT INTO nieuws (id, soort, bron, titel, plaats, at, updated_at, created_at, data) VALUES (?,?,?,?,'Apeldoorn',?,?,?,'{}')");
$rijen=['p-000000000001'=>['politie','politie',10],'p-000000000002'=>['politie','politie',29],'p-000000000003'=>['politie','politie',31],
  'r-000000000004'=>['regionaal','112nieuws',20],'r-000000000005'=>['regionaal','112nieuws',35],
  'l-000000000006'=>['liveblog','burgernet',3],'l-000000000007'=>['liveblog','burgernet',8],
  'w-000000000008'=>['weer','knmi',5],'w-000000000009'=>['weer','knmi',9],'p-00000000000a'=>['politie','politie',10],
  'l-00000000000b'=>['liveblog','burgernet',33],'w-00000000000c'=>['weer','knmi',40]];
foreach($rijen as $id=>[$s,$b,$d])$ins->execute([$id,$s,$b,"Bericht $id",$nu-$d*$dag,$nu-$d*$dag,$nu-$d*$dag]);
$db->exec("INSERT INTO nieuws_liveblog (id, at) VALUES ('p-00000000000a', 1)"); // a police item marked as liveblog in the beheer: also 30 days
$ids=fn(array $l)=>array_column($l,'id'); sort($rijen);
$lijst=$ids(aaListNieuws('https://x',null,100)); sort($lijst);
t($lijst===['l-000000000006','l-000000000007','p-000000000001','p-000000000002','p-00000000000a','r-000000000004','w-000000000008','w-000000000009'],'lijst: alles 30 dagen ('.implode(',',$lijst).')');
$po=$ids(aaListNieuws('https://x','politie',100)); sort($po); t($po===['p-000000000001','p-000000000002','p-00000000000a'],'soort=politie: 30 dagen');
t($ids(aaListNieuws('https://x','regionaal',100))===['r-000000000004'],'soort=regionaal: 30 dagen');
$lb=$ids(aaListNieuws('https://x','liveblog',100)); sort($lb); t($lb===['p-00000000000a'],'soort=liveblog: politiebericht-als-liveblog van 10 dagen blijft (30 dagen) ('.implode(',',$lb).')');
t(aaGetNieuws('https://x','p-000000000002')!==null&&aaGetNieuws('https://x','r-000000000004')!==null,'detail politie 29 dagen en 112 Nieuws 20 dagen');
t(aaGetNieuws('https://x','p-000000000003')===null&&aaGetNieuws('https://x','r-000000000005')===null,'detail na 30 dagen: 404');
t(aaGetNieuws('https://x','l-000000000007')!==null&&aaGetNieuws('https://x','w-000000000009')!==null&&aaGetNieuws('https://x','p-00000000000a')!==null,'detail liveblog/weer 8-10 dagen: blijft');
t(aaGetNieuws('https://x','l-00000000000b')===null&&aaGetNieuws('https://x','w-00000000000c')===null,'detail liveblog/weer na 30 dagen: 404');
t(aaGetNieuws('https://x','l-000000000006')!==null,'detail liveblog 3 dagen');
// A police item updated (aanvulling) 2 days ago counts from that update.
$db->prepare("INSERT INTO nieuws_updates (nieuws_id, tekst, at, created_at) VALUES ('p-000000000003','x',?,?)")->execute([$nu-2*$dag,$nu]);
t(in_array('p-000000000003',$ids(aaListNieuws('https://x','politie',100)),true)&&aaGetNieuws('https://x','p-000000000003')!==null,'gerekend vanaf de laatste update');
t(count($ids(aaListNieuws('https://x',null,100,null,true)))===12,'beheer ziet alles');
t(aaNieuwsDagen('politie')===30&&aaNieuwsDagen('regionaal')===30&&aaNieuwsDagen('liveblog')===30&&aaNieuwsDagen('weer')===30&&aaNieuwsDagen('politie',true)===30,'aaNieuwsDagen');
$land=(string)file_get_contents(__DIR__.'/../web/_core/aa/landelijk.php');
t(AA_NIEUWS_DAGEN_LAND===30&&!str_contains($land,'AA_NIEUWS_DAGEN*')&&substr_count($land,'AA_NIEUWS_DAGEN_LAND')>=3,'landelijk politienieuws (KV) ook 30 dagen, opruiming na 31 dagen');
t(preg_match_all("/'maxnumberofitems'=>'(\\d+)'/",$land.file_get_contents(__DIR__.'/../web/_core/aa/bronnen.php'),$mx)>=2&&max(array_map('intval',$mx[1]))<=25,'politie-API: hoogstens 25 per verzoek (meer geeft HTTP 400)');
// Housekeeping must not remove anything shown: 90 days > 30 days.
t(str_contains((string)file_get_contents(__DIR__.'/../web/_core/aa/bronnen.php'),'$grens=$n-90*86400000'),'opruiming pas na 90 dagen');
echo "PASS: nieuws 30 dagen (politie, 112 Nieuws, liveblog, weer)\n";
