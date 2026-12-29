<?php
declare(strict_types=1);
// Planned pushes (gepland.php): yearly New Year wish at local midnight, sent once, queued for Apple and Android,
// English text for other languages, collapse id, next year planned again. In-memory SQLite with the real schema.
putenv('AALERTS_KEY'); putenv('PUSH_ACTIEF');
require __DIR__.'/sqlite-schema.php';
require __DIR__.'/../web/_core/aa/gepland.php';
require_once __DIR__.'/../web/_core/aa/push.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
// SQLite has no INSERT IGNORE / ON DUPLICATE KEY: translate the two forms the push code uses.
class GeplandTestPdo extends PDO { public function prepare(string $q, array $o=[]): PDOStatement|false {
  $q=str_replace('INSERT IGNORE','INSERT OR IGNORE',$q);
  if(str_contains($q,'ON DUPLICATE KEY UPDATE'))$q='REPLACE'.substr(preg_replace('/\s+ON DUPLICATE KEY UPDATE.*$/s','',$q),6);
  return parent::prepare($q,$o); } }
$db=new GeplandTestPdo('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
aaTestSqliteSchema($db); $GLOBALS['aaTestDb']=$db;
$ms=fn(string $s)=>(new DateTimeImmutable($s,new DateTimeZone('Europe/Amsterdam')))->getTimestamp()*1000;
$iso=fn(int $m)=>(new DateTimeImmutable('@'.intdiv($m,1000)))->setTimezone(new DateTimeZone('Europe/Amsterdam'))->format('Y-m-d H:i');

// times: next New Year at local midnight, one year later stays at 00:00
t($iso(aaVolgendNieuwjaar($ms('2026-12-29 12:10')))==='2027-01-01 00:00','volgend nieuwjaar 2027 00:00 lokaal');
t($iso(aaVolgendNieuwjaar($ms('2027-01-01 00:00:30')))==='2028-01-01 00:00','na middernacht: het jaar erna');
t($iso(aaVolgendJaar($ms('2027-01-01 00:00')))==='2028-01-01 00:00','jaarlijks herhalen houdt 00:00');
t(aaGeplandTekst('Fijn {jaar}',$ms('2027-01-01 00:00'))==='Fijn 2027','{jaar} wordt het nieuwe jaar');

// devices: one Apple (Dutch), one Android (English), one switched off
$now=$ms('2026-12-29 12:10');
$dev=$db->prepare("INSERT INTO devices (token, platform, environment, language, enabled, plaatsen, diensten, prioriteiten, created_at, updated_at) VALUES (?,?,?,?,?,'[]','[]','[]',?,?)");
$dev->execute([str_repeat('a',64),'ios','production','nl',1,$now,$now]); $dev->execute(['fcm:abc123','android','fcm','en',1,$now,$now]); $dev->execute([str_repeat('b',64),'ios','production','nl',0,$now,$now]);

// first tick creates the New Year wish once and sends nothing yet
t(aaGeplandTick($now)===0,'29 december: nog niets verstuurd');
$l=aaGeplandLijst(); t(count($l)===1&&$l[0]['id']==='nieuwjaar'&&$l[0]['herhaal']==='jaarlijks'&&$iso(aaMs($l[0]['op']))==='2027-01-01 00:00','nieuwjaarswens ingepland op 1-1-2027 00:00');
t(str_contains($l[0]['body'],'gezond en veilig')&&$l[0]['en']['title']==='Happy New Year!','Nederlandse en Engelse tekst');
t(aaGeplandTick($ms('2026-12-31 23:59'))===0,'23:59: nog niet');

// at 00:00: queued for the two active devices, with the year filled in
t(aaGeplandTick($ms('2027-01-01 00:00'))===2,'00:00: naar beide actieve toestellen (Apple en Android)');
$o=$db->query("SELECT guid, token FROM outbox ORDER BY token")->fetchAll(); t(count($o)===2&&str_starts_with($o[0]['guid'],'broadcast:'),'in de wachtrij');
$b=json_decode((string)aaKvGet($o[0]['guid']),true);
t($b['body']==='Team A-Alerts wenst je een gelukkig en bovenal een gezond en veilig 2027.'&&$b['collapse']==='gepland-nieuwjaar-'.$ms('2027-01-01 00:00'),'tekst met 2027 en collapse-id');
$p=aaBroadcastPayload($b,'en'); t($p['aps']['alert']['body']==='Team A-Alerts wishes you a happy and above all a healthy and safe 2027.','Engels voor Engelse toestellen');
t(aaBroadcastPayload($b,'nl')['aps']['alert']['title']==='Gelukkig nieuwjaar!','Nederlands voor Nederlandse toestellen');

// sent once; next year planned again
t(aaGeplandTick($ms('2027-01-01 00:01'))===0,'niet nog een keer');
t($iso(aaMs(aaGeplandLijst()[0]['op']))==='2028-01-01 00:00','volgend jaar weer ingepland');

// beheer: change, a one-off plan, remove; removed New Year wish does not come back
$e=aaGeplandOpslaan(['title'=>'Test','body'=>'Eenmalig','op'=>'2027-01-01T10:00:00Z']); t(strlen($e['id'])===12,'eenmalig inplannen');
t(aaGeplandTick($ms('2027-01-01 11:00'))===2&&count(aaGeplandLijst())===1,'eenmalig verstuurd en daarna weg');
t(aaGeplandVerwijder('nieuwjaar')&&aaGeplandLijst()===[],'nieuwjaarswens verwijderen');
aaGeplandTick($ms('2027-02-01 12:00')); t(aaGeplandLijst()===[],'verwijderd blijft verwijderd');
try{ aaGeplandOpslaan(['title'=>'x','body'=>'y','op'=>'2020-01-01T00:00:00Z']); t(false,'verleden geweigerd'); }catch(AaHttpError $x){ t(true,'verleden geweigerd'); }

// stale moment (server down for more than 6 hours) is skipped, not sent at noon
aaGeplandOpslaan(['title'=>'Laat','body'=>'Te laat','op'=>'2027-03-01T00:00:00+01:00','herhaal'=>'jaarlijks'],'laat');
$db->exec('DELETE FROM outbox'); t(aaGeplandTick($ms('2027-03-01 12:00'))===0&&$iso(aaMs(aaGeplandLijst()[0]['op']))==='2028-03-01 00:00','te laat: overgeslagen, volgend jaar wel');
echo "gepland ok\n";
