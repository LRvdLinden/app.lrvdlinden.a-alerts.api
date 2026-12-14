<?php
declare(strict_types=1);
// The area filter of /v1/verkeer/weg (aa/verkeer-weg.php), without database or network.
// Optional: php test/verkeer-weg.php <weg.json> (a real GET /weg of the verkeer service) for a check against live data.
require __DIR__.'/../web/_core/aa/verkeer-weg.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$d=['bijgewerkt'=>'2026-12-14T19:01:00Z',
  'palen'=>[['weg'=>'A1','km'=>85.0,'zijde'=>'Re','lat'=>52.200,'lon'=>5.950,'richting'=>80.0],['weg'=>'A1','km'=>85.0,'zijde'=>'Li','lat'=>52.2003,'lon'=>5.950,'richting'=>260.0],['weg'=>'A1','km'=>120.0,'zijde'=>'Re','lat'=>52.25,'lon'=>6.40]],
  'matrix'=>[['id'=>'A1-R-85.000','weg'=>'A1','km'=>85.0,'zijde'=>'Re','lat'=>52.2001,'lon'=>5.951,'richting'=>80.0,'rijstroken'=>[['nr'=>1,'beeld'=>'kruis']]]],
  'tekstborden'=>[['id'=>'0260bf7e-c16f','lat'=>52.201,'lon'=>5.94,'regels'=>[],'afbeelding'=>'d2375ff2ae'],['id'=>'ver-weg-01','lat'=>51.5,'lon'=>4.5,'regels'=>['FILE']]],
  'file'=>[['weg'=>'A1','zijde'=>'Re','niveau'=>'stilstaand','snelheid'=>8,'lengte'=>3.0,'lijn'=>[[52.19,5.90],[52.20,5.95]]],['weg'=>'A2','zijde'=>'Li','niveau'=>'langzaam','snelheid'=>40,'lengte'=>1.0,'lijn'=>[[51.0,5.8],[51.01,5.8]]]]];
$r=aaVerkeerWegFilter($d,aaVerkeerWegGebied(['lat'=>'52.2','lon'=>'5.95','r'=>'3000']),'https://api.a-alerts.nl');
t(count($r['palen'])===2&&count($r['matrix'])===1&&count($r['tekstborden'])===1&&count($r['file'])===1,'alles rond het punt');
t($r['tekstborden'][0]['afbeelding']==='https://api.a-alerts.nl/v1/verkeer/drip/0260bf7e-c16f.png?v=d2375ff2ae','afbeelding-url');
$r=aaVerkeerWegFilter($d,aaVerkeerWegGebied(['bbox'=>'6.3,52.2,6.5,52.3']),'https://x');
t($r['palen']===[]&&$r['matrix']===[]&&$r['file']===[],'paal zonder iets actiefs valt weg');
foreach([['bbox'=>'4,51,6,53'],['lat'=>'40','lon'=>'5'],['lat'=>'52'],['bbox'=>'1,2,3']] as $q){ $fout=false; try{aaVerkeerWegGebied($q);}catch(AaHttpFout $e){$fout=$e->status===400;} t($fout,'400 voor '.json_encode($q)); }
$g=aaVerkeerWegGebied(['lat'=>'52.2','lon'=>'5.95','r'=>'99999']); t(abs(($g[2]-$g[0])*111200-12000)<10,'r maximaal 6000 m');
if(isset($argv[1])){
  $live=json_decode((string)file_get_contents($argv[1]),true);
  $m=$live['matrix'][0]; $r=aaVerkeerWegFilter($live,aaVerkeerWegGebied(['lat'=>(string)$m['lat'],'lon'=>(string)$m['lon'],'r'=>'3000']),'https://api.a-alerts.nl');
  t(count($r['matrix'])>=1&&count($r['palen'])>=2,'live: bord met palen');
  echo 'live ',$m['id'],': palen ',count($r['palen']),', matrix ',count($r['matrix']),', tekstborden ',count($r['tekstborden']),', file ',count($r['file']),"\n";
}
echo "verkeer-weg ok\n";
