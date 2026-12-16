<?php
declare(strict_types=1);
// bron_foto (2.1.1): the original photo of a news article in /v1/nieuws (list and detail), next to afbeelding and foto_bron.
// HARD rule: afbeelding and foto_bron stay exactly as they were for every kind (112 Nieuws, politie, weather, Burgernet,
// AMBER, Vermist Kind, NL-Alert, VNOG, liveblogs); the Homey app A-Alerts reads afbeelding. In-memory SQLite, no network.
putenv('AALERTS_KEY'); putenv('PUSH_ACTIEF');
require __DIR__.'/../web/_core/aa/nieuws.php';
require __DIR__.'/../web/_core/aa/bronnen-parse.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); $GLOBALS['aaTestDb']=$db;
$db->exec("CREATE TABLE nieuws (id TEXT PRIMARY KEY, soort TEXT, bron TEXT, ref TEXT, titel TEXT, intro TEXT, plaats TEXT, lat REAL, lon REAL, url TEXT, categorie TEXT, status TEXT, niveau TEXT,
  at TEXT, updated_at INTEGER, created_at INTEGER, data TEXT, foto TEXT, hidden INTEGER DEFAULT 0, notified TEXT)");
foreach(['nieuws_updates (id INTEGER PRIMARY KEY, nieuws_id TEXT, titel TEXT, tekst TEXT, url TEXT, foto TEXT, at TEXT, created_at INTEGER)','nieuws_liveblog (id TEXT PRIMARY KEY, at INTEGER)',
  'nieuws_stockfoto (id TEXT PRIMARY KEY, foto TEXT, at INTEGER)','kv (key TEXT PRIMARY KEY, value TEXT, at INTEGER)'] as $tb)$db->exec("CREATE TABLE $tb");
$db->sqliteCreateFunction('GREATEST',fn(...$a)=>(string)max(array_map('intval',$a)),-1);
$nu=aaNow(); $i=0;
$ins=$db->prepare("INSERT INTO nieuws (id, soort, bron, ref, titel, plaats, url, categorie, status, niveau, at, updated_at, created_at, data) VALUES (?,?,?,?,?,'Apeldoorn',?,?,?,?,?,1,1,?)");
$rij=function(string $id,string $soort,string $bron,array $data,?string $cat=null,?string $status=null,?string $niveau=null,?string $url=null)use($ins,$nu,&$i){
  $ins->execute([$id,$soort,$bron,"ref$id","Titel $id",$url,$cat,$status,$niveau,(string)($nu-(++$i)*60000),json_encode($data)]); };
$p112='https://112nieuws.net/wp-content/uploads/2026/12/IMG_4097-1620x1080.jpg'; $pPol='https://www.politie.nl/binaries/w98h130/content/gallery/politie/nieuws/2026/december/02-on/x.jpg';
$rij('r-000000000001','regionaal','112nieuws',['afbeelding'=>$p112,'foto_credit'=>'John Stevens'],'brand',null,null,'https://112nieuws.net/a');
$rij('r-000000000002','regionaal','112nieuws',[],'verkeer',null,null,'https://112nieuws.net/b');                  // no feed photo
$rij('p-000000000003','politie','politie',['alineas'=>[],'bron_foto'=>$pPol],'inbraak');
$rij('p-000000000004','politie','politie',['alineas'=>[]],'getuigen');                                           // imported before 2.1.1
$rij('p-000000000005','politie','politie',['bron_foto'=>'http://www.politie.nl/x.jpg'],'algemeen');               // not https
$rij('w-000000000006','weer','knmi',[],'wind',null,'orange');
$rij('w-000000000007','weer','knmi',[],'rain','afgerond','yellow');
foreach(['burgernet','amber','vermistkind','nlalert','vnog'] as $b){ $rij(sprintf('l-%012x',$i+1),'liveblog',$b,[]); $rij(sprintf('l-%012x',$i+1),'liveblog',$b,[],null,'afgerond'); }
$rij('p-0000000000ff','politie','politie',['bron_foto'=>$pPol],'brand'); $db->exec("UPDATE nieuws SET foto = 'abcdef' WHERE id = 'p-0000000000ff'"); // own photo from the beheer
$db->exec("UPDATE nieuws SET at = '".($nu-2*86400000)."' WHERE id = 'r-000000000002'"); // not the same incident as r-1
$db->exec("INSERT INTO nieuws_liveblog (id, at) SELECT id, 1 FROM nieuws WHERE soort = 'liveblog'");
$lijst=aaListNieuws('https://api.test',null,100); $per=array_column($lijst,null,'id');
t(count($lijst)===18,'alle berichten in de lijst ('.count($lijst).')');
// 1. afbeelding and foto_bron exactly as before (the expected values were produced by the code before this change).
$verwacht=json_decode((string)file_get_contents(__DIR__.'/bron-foto-verwacht.json'),true);
foreach($verwacht as $id=>[$afb,$fb]){
  t(isset($per[$id]),"lijst: $id"); t($per[$id]['afbeelding']===$afb,"afbeelding ongewijzigd: $id ({$per[$id]['afbeelding']})"); t($per[$id]['foto_bron']===$fb,"foto_bron ongewijzigd: $id");
  $d=aaGetNieuws('https://api.test',$id); t($d['afbeelding']===$afb&&$d['foto_bron']===$fb,"detail afbeelding/foto_bron ongewijzigd: $id");
}
// 2. bron_foto and bron_foto_credit.
t($per['r-000000000001']['bron_foto']===$p112&&$per['r-000000000001']['bron_foto_credit']==='John Stevens','112 Nieuws: feedfoto met fotograaf');
t($per['r-000000000002']['bron_foto']===null&&$per['r-000000000002']['bron_foto_credit']===null,'112 Nieuws zonder feedfoto: null');
t($per['p-000000000003']['bron_foto']===$pPol&&$per['p-000000000003']['bron_foto_credit']===null,'politie: foto van politie.nl');
t($per['p-000000000004']['bron_foto']===null&&$per['p-000000000005']['bron_foto']===null,'politie zonder foto of zonder https: null');
t($per['p-0000000000ff']['bron_foto']===$pPol,'politie met eigen beheerfoto: bron_foto is nog steeds die van politie.nl');
foreach($per as $id=>$x)if(!in_array($x['soort'],['regionaal','politie'],true))t($x['bron_foto']===null&&$x['bron_foto_credit']===null,"geen bron_foto bij $id");
foreach($per as $id=>$x)t(array_key_exists('bron_foto',$x)&&array_key_exists('bron_foto_credit',$x),"velden altijd aanwezig: $id");
t(aaGetNieuws('https://api.test','p-000000000003')['bron_foto']===$pPol&&aaGetNieuws('https://api.test','r-000000000001')['bron_foto_credit']==='John Stevens','detail heeft bron_foto');
// 3. Intake: politie.nl afbeelding.url (https only) and the photo credit in a 112 Nieuws article.
t(aaPolitieFoto(['afbeelding'=>['url'=>$pPol,'alttext'=>'x']])===$pPol&&aaPolitieFoto(['afbeelding'=>['url'=>'','alttext'=>'']])===null&&aaPolitieFoto(['afbeelding'=>['url'=>'http://x/y.jpg']])===null&&aaPolitieFoto([])===null,'aaPolitieFoto');
$item=fn($c)=>'<title>x</title><content:encoded><![CDATA['.$c.']]></content:encoded>';
t(aaFeedFotoCredit112($item('<p>Tekst.</p><p>Foto: John Stevens</p>'))==='John Stevens','credit Foto:');
t(aaFeedFotoCredit112($item('<p>Tekst.</p><p>Foto&#8217;s: Persbureau de Breij</p>'))==='Persbureau de Breij','credit Foto’s:');
t(aaFeedFotoCredit112($item('<p>Geen credit hier.</p>'))===null,'geen credit: null');
echo "PASS: bron_foto erbij, afbeelding en foto_bron ongewijzigd\n";
