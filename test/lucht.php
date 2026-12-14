<?php
declare(strict_types=1);
// Recognition of the aircraft in /v1/helikopters and /v1/lucht (aa/lucht.php), without database or network.
require __DIR__.'/../web/_core/aa/heli-lib.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$id=fn(array $ac)=>aaIdentify($ac,[]);
$h=$id(['hex'=>'3ddc8a','flight'=>'CHX18 ','r'=>'D-HYAK','t'=>'H135']);
t(($h['soort']??'')==='buitenland'&&$h['naam']==='Christoph 18'&&$h['icoon']==='trauma_geel','Christoph 18 ADAC geel');
$h=$id(['hex'=>'3ddc8b','flight'=>'CHX053','r'=>'D-HXFB','t'=>'EC45']);
t(($h['icoon']??'')==='trauma_rood'&&$h['naam']==='Christoph 53','D-HXFB is DRF rood, voorloopnullen weg');
$h=$id(['hex'=>'3ddc8c','r'=>'D-HDMA','t'=>'EC35']);
t(($h['naam']??'')==='D-HDMA'&&$h['icoon']==='trauma_geel'&&$h['id']==='buitenland-3ddc8c','D-HDMA zonder callsign');
$h=$id(['hex'=>'3ddc8d','r'=>'D-HQQQ','t'=>'EC45','ownOp'=>'DRF Stiftung Luftrettung']);
t(($h['icoon']??'')==='trauma_rood'&&$h['herkenning']==='operator','onbekende DRF via operator');
$h=$id(['hex'=>'3ddc8e','r'=>'D-HJLB','t'=>'EC45']);
t(($h['icoon']??'')==='trauma_rood','Johanniter rood');
$h=$id(['hex'=>'39ab12','r'=>'F-HBRA','t'=>'EC45']);
t(($h['naam']??'')==='MUG Bra-sur-Lienne'&&$h['icoon']==='trauma_geel','Belgische MUG');
t($id(['hex'=>'3c0001','r'=>'D-HABC','t'=>'R44'])===null,'gewone Duitse heli niet');
$h=$id(['hex'=>'484111','r'=>'PH-HOW','t'=>'EC45']);
t(($h['id']??'')==='medic01','PH-HOW is Medic 01');
$h=$id(['hex'=>'484112','r'=>'PH-TTR','t'=>'EC35']);
t(($h['naam']??'')==='Lifeliner PH-TTR'&&$h['soort']==='trauma','Lifeliner op registratie');
$h=$id(['hex'=>'484112','flight'=>'LIFELN2','r'=>'PH-TTR','t'=>'EC35']);
t(($h['id']??'')==='lifeliner2','callsign gaat voor registratie');
t(aaBuitenlandInBeeld(['lat'=>51.85,'lon'=>6.2])&&!aaBuitenlandInBeeld(['lat'=>50.94,'lon'=>6.96])&&!aaBuitenlandInBeeld(['lat'=>51.45,'lon'=>7.6]),'NL plus marge, niet Keulen of Dortmund');
$s=fn(array $ac)=>aaLuchtSoort($ac,[]);
t(($s(['hex'=>'480c11','r'=>'D-472'])['icoon']??'')==='chinook','D- is Chinook');
t(($s(['hex'=>'480c12','r'=>'Q-32'])['icoon']??'')==='apache','Q- is Apache');
t(($s(['hex'=>'480c13','r'=>'T-055'])['soort']??'')==='navo','T- is NAVO MMF');
t(($s(['hex'=>'480c14','r'=>'G-273','t'=>'C130'])['icoon']??'')==='hercules','G-273 Hercules');
t(($s(['hex'=>'c0ffee','r'=>'C-GCFK'])['soort']??'')==='kustwacht','C-GCFK Kustwacht');
t(($s(['hex'=>'480c15','r'=>'PH-CGB'])['icoon']??'')==='kustwacht_dash8','PH-CGB Kustwacht');
t($s(['hex'=>'4ca123','r'=>'D-472'])===null,'buitenlandse hex met D-nummer is geen Defensie');
t(($s(['hex'=>'480c16','r'=>'V-117'])['icoon']??'')==='gulfstream','V-117 Gulfstream');
t(($s(['hex'=>'480c17','r'=>'Q-17'])['icoon']??'')==='vliegtuig','Q-17 zonder type niet als Apache');
t(($s(['hex'=>'480c18','r'=>'Q-17','t'=>'PC7'])['icoon']??'')==='les','type uit de feed gaat voor');
t(($s(['hex'=>'480c19','r'=>'S-441'])['icoon']??'')==='cougar','S-441 Cougar');
echo "PASS: luchtvaart-herkenning\n";
