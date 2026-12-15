<?php
declare(strict_types=1);
// GET /v1/veiligheidsregios data (aa/data/veiligheidsregios.json): 25 regions, colours, label points inside, small size.
require __DIR__.'/../web/_core/aa/veiligheidsregios.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$d=aaVeiligheidsregios(); $r=$d['regios']??[];
t(count($r)===25,'25 regio\'s');
t(array_column($r,'nr')===range(1,25),'nummers 1 tot en met 25');
t($r[0]['naam']==='Groningen'&&$r[5]['naam']==='Noord- en Oost-Gelderland'&&$r[24]['naam']==='Flevoland','officiële namen');
t(count(array_unique(array_column($r,'kleur')))===25,'25 verschillende kleuren');
t(($d['bron']??'')!=='','bron');
t(filesize(AA_VR_BESTAND)<300*1024,'kleiner dan 300 KB');
function binnen(array $ring,float $lat,float $lon):bool{ $c=false; for($i=0,$j=count($ring)-1;$i<count($ring);$j=$i++){ [$yi,$xi]=$ring[$i];[$yj,$xj]=$ring[$j];
  if(($yi>$lat)!==($yj>$lat)&&$lon<($xj-$xi)*($lat-$yi)/($yj-$yi)+$xi)$c=!$c; } return $c; }
foreach($r as $x){
  t(preg_match('/^#[0-9A-F]{6}$/',$x['kleur'])===1,'kleur '.$x['naam']);
  t(count($x['vlakken'])>=1,'vlakken '.$x['naam']);
  $in=false; foreach($x['vlakken'] as $v){ t(count($v)>=4,'ring '.$x['naam']); foreach($v as $p)t(count($p)===2&&$p[0]>50.7&&$p[0]<53.6&&$p[1]>3.3&&$p[1]<7.3,'punt [lat, lon] in NL'); if(binnen($v,$x['lat'],$x['lon']))$in=true; }
  t($in,'labelpunt binnen '.$x['naam']);
}
// Apeldoorn is in Noord- en Oost-Gelderland.
$in=false; foreach($r[5]['vlakken'] as $v)if(binnen($v,52.211,5.969))$in=true; t($in,'Apeldoorn in VNOG');
echo "PASS: veiligheidsregio's\n";
