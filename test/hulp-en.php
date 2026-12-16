<?php
declare(strict_types=1);
// Help in English (A-Alerts 2.1.1): /v1/content/hulp passes title_en/content_en on; ?lang=en gives them as title/content.
// In-memory SQLite, the repo copy of hulp.json is put in $GLOBALS['aaTestHulpRepo'] (no network).
putenv('AALERTS_KEY');
require __DIR__.'/../web/_core/aa/vast.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); $GLOBALS['aaTestDb']=$db;
$db->exec('CREATE TABLE kv (key TEXT PRIMARY KEY, value TEXT, at INTEGER)');
// 1. Without a repo copy (tests): the file that comes with the server, unchanged and without English.
$h=aaContentFor('hulp');
t(($h['title']??'')!==''&&($h['content']??'')!==''&&!isset($h['title_en'])&&!isset($h['content_en'])&&!isset($h['lang']),'zonder Engels: zoals nu');
$GLOBALS['aaTestLang']='en'; $h=aaContentFor('hulp'); unset($GLOBALS['aaTestLang']);
t($h['lang']==='nl'&&str_starts_with($h['content'],'<p>Hier'),'?lang=en zonder Engels: Nederlands, lang nl');
// 2. Repo copy with English.
$GLOBALS['aaTestHulpRepo']=['title'=>'Hulp','content'=>'<p>NL</p>','title_en'=>'Help','content_en'=>'<p>EN</p>','version'=>'2026-12-16','source_name'=>'A-Alerts'];
$h=aaContentFor('hulp');
t($h['title']==='Hulp'&&$h['content']==='<p>NL</p>'&&$h['title_en']==='Help'&&$h['content_en']==='<p>EN</p>'&&!isset($h['lang']),'velden title_en/content_en doorgegeven');
$GLOBALS['aaTestLang']='en'; $h=aaContentFor('hulp');
t($h['title']==='Help'&&$h['content']==='<p>EN</p>'&&$h['lang']==='en'&&$h['content_en']==='<p>EN</p>','?lang=en: Engels als title/content');
$GLOBALS['aaTestLang']='en-GB'; t(aaContentFor('hulp')['lang']==='en','?lang=en-GB'); $GLOBALS['aaTestLang']='nl'; $h=aaContentFor('hulp');
t($h['content']==='<p>NL</p>'&&$h['lang']==='nl','?lang=nl: Nederlands'); unset($GLOBALS['aaTestLang']);
// 3. Empty English = no English.
$GLOBALS['aaTestHulpRepo']=['title'=>'Hulp','content'=>'<p>NL</p>','title_en'=>'','content_en'=>' ','version'=>'2026-12-16'];
$h=aaContentFor('hulp'); t(!isset($h['title_en'])&&!isset($h['content_en']),'leeg Engels weggelaten');
// 4. A beheer text without English (older than the release copy is replaced, newer keeps its Dutch and gets the English of the file).
$GLOBALS['aaTestHulpRepo']=['title'=>'Hulp','content'=>'<p>NL</p>','title_en'=>'Help','content_en'=>'<p>EN</p>','version'=>'2026-12-16'];
$db->prepare('INSERT INTO kv (key, value, at) VALUES (?,?,1)')->execute(['content:hulp',json_encode(['title'=>'Hulp beheer','content'=>'<p>Beheer</p>','updated_at'=>'2026-12-20T10:00:00Z'])]);
$h=aaContentFor('hulp'); t($h['content']==='<p>Beheer</p>'&&$h['content_en']==='<p>EN</p>','beheertekst nieuwer: Nederlands uit beheer, Engels uit het bestand');
$db->exec("UPDATE kv SET value = '".json_encode(['title'=>'Oud','content'=>'<p>Oud</p>','updated_at'=>'2026-12-01T10:00:00Z'])."' WHERE key = 'content:hulp'");
$h=aaContentFor('hulp'); t($h['content']==='<p>NL</p>'&&$h['content_en']==='<p>EN</p>','beheertekst ouder: de nieuwe tekst uit het bestand');
// 5. A broken repo copy falls back to the file that comes with the server.
$GLOBALS['aaTestHulpRepo']=['title'=>'x']; $db->exec("DELETE FROM kv");
t(str_starts_with(aaContentFor('hulp')['content'],'<p>Hier'),'kapotte repo-kopie: meegeleverd bestand');
// Other texts unchanged.
t(!isset(aaContentFor('privacy')['lang'])&&!isset(aaContentFor('privacy')['content_en']),'andere teksten ongewijzigd');
echo "PASS: hulp in het Engels\n";
