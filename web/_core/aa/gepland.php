<?php
/** Planned pushes for everyone (beheer): sent by the status cron once their time has come, optionally every year. */
declare(strict_types=1);
require_once __DIR__.'/beheer.php';

const AA_GEPLAND_PREFIX='gepland:';

function aaGeplandTz(): DateTimeZone { return new DateTimeZone('Europe/Amsterdam'); }
/** Local midnight of 1 January after the given moment, in ms. */
function aaVolgendNieuwjaar(?int $ms=null): int {
  $nu=(new DateTimeImmutable('@'.intdiv($ms??aaNow(),1000)))->setTimezone(aaGeplandTz());
  return (new DateTimeImmutable(((int)$nu->format('Y')+1).'-01-01 00:00:00',aaGeplandTz()))->getTimestamp()*1000;
}
/** The same local date and time one year later (keeps 00:00 across summer and winter time). */
function aaVolgendJaar(int $ms): int {
  $d=(new DateTimeImmutable('@'.intdiv($ms,1000)))->setTimezone(aaGeplandTz());
  return $d->modify('+1 year')->getTimestamp()*1000;
}
function aaGeplandTekst(string $s, int $ms): string {
  return str_replace('{jaar}',(new DateTimeImmutable('@'.intdiv($ms,1000)))->setTimezone(aaGeplandTz())->format('Y'),$s);
}
function aaGeplandLijst(): array {
  $o=[];
  foreach(aaBhRows("SELECT `key`, value FROM kv WHERE `key` LIKE 'gepland:%' ORDER BY `key`") as $r){
    $d=json_decode((string)$r['value'],true); if(!is_array($d))continue;
    $o[]=['id'=>substr($r['key'],strlen(AA_GEPLAND_PREFIX)),'op'=>aaIso((int)$d['op']),'herhaal'=>$d['herhaal']??null,'title'=>$d['title'],'body'=>$d['body'],
      'en'=>$d['en']??null,'plaatsen'=>$d['plaatsen']??[],'laatst_verstuurd'=>isset($d['laatst'])?aaIso((int)$d['laatst']):null];
  }
  usort($o,fn($a,$b)=>strcmp($a['op'],$b['op'])); return $o;
}
/** Create or change a planned push. Body: title, body, op (ISO time), herhaal ('jaarlijks' or null), optional en {title, body}, plaatsen. */
function aaGeplandOpslaan(array $b, ?string $id=null): array {
  $title=mb_substr(trim((string)($b['title']??'')),0,120); $text=mb_substr(trim((string)($b['body']??'')),0,1000);
  if($title===''||$text==='')throw new AaHttpError(400,'Titel en tekst zijn verplicht');
  $op=aaMs($b['op']??null); if($op===null)throw new AaHttpError(400,'Tijdstip (op) ontbreekt of klopt niet');
  if($op<aaNow()-60000)throw new AaHttpError(400,'Het tijdstip ligt in het verleden');
  $en=null; if(is_array($b['en']??null)){ $et=mb_substr(trim((string)($b['en']['title']??'')),0,120); $eb=mb_substr(trim((string)($b['en']['body']??'')),0,1000); if($et!==''&&$eb!=='')$en=['title'=>$et,'body'=>$eb]; }
  $id=$id??bin2hex(random_bytes(6)); if(!preg_match('/^[a-z0-9-]{3,40}$/',$id))throw new AaHttpError(400,'Ongeldig id');
  $oud=json_decode((string)aaKvGet(AA_GEPLAND_PREFIX.$id),true);
  aaKvSet(AA_GEPLAND_PREFIX.$id,aaJson(['title'=>$title,'body'=>$text,'en'=>$en,'op'=>$op,'herhaal'=>($b['herhaal']??null)==='jaarlijks'?'jaarlijks':null,
    'plaatsen'=>is_array($b['plaatsen']??null)?array_values($b['plaatsen']):[],'laatst'=>is_array($oud)?($oud['laatst']??null):null]));
  foreach(aaGeplandLijst() as $g)if($g['id']===$id)return $g;
  return ['id'=>$id];
}
function aaGeplandVerwijder(string $id): bool {
  $q=aaDb()->prepare('DELETE FROM kv WHERE `key` = ?'); $q->execute([AA_GEPLAND_PREFIX.$id]); return $q->rowCount()>0;
}
/** The yearly New Year wish: created once; after that beheer can change or remove it (it is not created again). */
function aaGeplandNieuwjaarAanmaken(int $now): void {
  if(aaKvGet('gepland_nieuwjaar_aangemaakt')!==null)return;
  aaKvSet(AA_GEPLAND_PREFIX.'nieuwjaar',aaJson(['title'=>'Gelukkig nieuwjaar!','body'=>'Team A-Alerts wenst je een gelukkig en bovenal een gezond en veilig {jaar}.',
    'en'=>['title'=>'Happy New Year!','body'=>'Team A-Alerts wishes you a happy and above all a healthy and safe {jaar}.'],
    'op'=>aaVolgendNieuwjaar($now),'herhaal'=>'jaarlijks','plaatsen'=>[],'laatst'=>null]));
  aaKvSet('gepland_nieuwjaar_aangemaakt',(string)$now);
}
/** Called every minute by the status cron. Returns how many pushes were queued. */
function aaGeplandTick(int $now): int {
  aaGeplandNieuwjaarAanmaken($now); $n=0;
  foreach(aaBhRows("SELECT `key`, value FROM kv WHERE `key` LIKE 'gepland:%'") as $r){
    $d=json_decode((string)$r['value'],true); if(!is_array($d)||(int)($d['op']??0)>$now)continue;
    $op=(int)$d['op'];
    // A moment that passed more than 6 hours ago (server was down) is not sent any more: a New Year wish at noon makes no sense.
    if($now-$op<6*3600000){
      $id=substr($r['key'],strlen(AA_GEPLAND_PREFIX));
      $en=$d['en']?['title'=>aaGeplandTekst($d['en']['title'],$op),'body'=>aaGeplandTekst($d['en']['body'],$op)]:null;
      $res=aaBroadcast(['title'=>aaGeplandTekst($d['title'],$op),'body'=>aaGeplandTekst($d['body'],$op),'en'=>$en,'plaatsen'=>$d['plaatsen']??[],
        'collapse'=>'gepland-'.$id.'-'.$op]);
      $n+=(int)($res['queued']??0); $d['laatst']=$now;
    }
    if(($d['herhaal']??null)==='jaarlijks'){ $v=$op; while($v<=$now)$v=aaVolgendJaar($v); $d['op']=$v; aaKvSet($r['key'],aaJson($d)); }
    else aaDb()->prepare('DELETE FROM kv WHERE `key` = ?')->execute([$r['key']]);
  }
  return $n;
}
