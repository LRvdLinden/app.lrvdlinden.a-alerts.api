<?php
declare(strict_types=1);
// Which Lifeliner a trauma helicopter without LIFELN callsign is (lifeliner.php, 16-12-2026): eerder (48 h), basis (take-off or
// last landing within 2 km of a base, 12 h), p2000 (one number that fits). id and registratie never change (the Homey app
// compares on id); naam gets the number, zeker only with the callsign. In-memory SQLite, no network.
putenv('AALERTS_KEY');
require __DIR__.'/../web/_core/aa/lifeliner.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); $GLOBALS['aaTestDb']=$db;
$db->exec('CREATE TABLE kv (key TEXT PRIMARY KEY, value TEXT, at INTEGER)');
$db->exec('CREATE TABLE heli_posities (heli TEXT, at INTEGER, lat REAL, lon REAL, hoogte_ft INT, snelheid_kt INT, koers INT, grond INT, PRIMARY KEY (heli, at))');
$zet=fn($k,$v)=>$db->prepare('INSERT OR REPLACE INTO kv (key, value, at) VALUES (?,?,1)')->execute([$k,json_encode($v)]);
$pos=fn($id,$at,$lat,$lon,$g)=>$db->prepare('INSERT INTO heli_posities (heli, at, lat, lon, grond) VALUES (?,?,?,?,?)')->execute([$id,$at,$lat,$lon,$g]);
$nu=1765871700000;
$heli=fn(array $x)=>$x+['id'=>'trauma-484a1b','naam'=>'Lifeliner PH-LLN','soort'=>'trauma','basis'=>null,'herkenning'=>'registratie','callsign'=>null,'registratie'=>'PH-LLN','type'=>'EC35','hex'=>'484a1b',
  'lat'=>52.0,'lon'=>5.5,'koers'=>90,'hoogte_ft'=>1500,'op_grond'=>false,'snelheid_kt'=>120,'gezien'=>'2026-12-16T08:00:00.000Z'];
$ll3=['id'=>'lifeliner3','naam'=>'Lifeliner 3','soort'=>'trauma','basis'=>'Volkel','herkenning'=>'callsign','callsign'=>'LIFELN3','registratie'=>'PH-LLN','hex'=>'484a1b','lat'=>51.7,'lon'=>5.7,'koers'=>0,'op_grond'=>false];
$zulu=['id'=>'zulu01','naam'=>'Zulu 01','soort'=>'politie','herkenning'=>'callsign','registratie'=>'PH-PXA','hex'=>'480001','lat'=>52.3,'lon'=>4.8,'op_grond'=>false];
$een=fn(array $h,?array $m=[])=>aaLlBepaal([$h],$nu,$m)[0];

// callsign: zeker, number, nothing else changes; remembered for 48 hours
$r=aaLlBepaal([$ll3,$zulu],$nu,[]);
t($r[0]['naam']==='Lifeliner 3'&&$r[0]['zeker']===true&&$r[0]['lifeliner']===3&&$r[0]['herkenning']==='callsign'&&$r[0]['id']==='lifeliner3','callsign: zeker');
t($r[1]['zeker']===true&&$r[1]['lifeliner']===null&&$r[1]['naam']==='Zulu 01','andere heli: alleen zeker/lifeliner erbij');
aaLlOnthoud([$ll3],$nu-3600000);
// sqlite has no ON DUPLICATE KEY: write the memory the way the server does, through the same keys
$zet('ll_zien:R:PH-LLN',['nr'=>3,'at'=>$nu-3600000]);
$x=$een($heli([]));
t($x['naam']==='Lifeliner 3'&&$x['herkenning']==='eerder'&&$x['zeker']===false&&$x['lifeliner']===3,'1. eerder met callsign gezien (48 uur)');
t($x['id']==='trauma-484a1b'&&$x['registratie']==='PH-LLN'&&$x['type']==='EC35'&&$x['koers']===90,'id, registratie en de rest ongewijzigd');
$r=aaLlBepaal([$ll3,$heli([])],$nu,[]); t($r[1]['naam']==='Lifeliner PH-LLN'&&$r[1]['lifeliner']===null,'nummer al in de lucht met callsign: niet nog eens');
$zet('ll_zien:R:PH-LLN',['nr'=>3,'at'=>$nu-49*3600000]); $zet('ll_zien:H:484a1b',['nr'=>3,'at'=>$nu-49*3600000]);
t($een($heli([]))['naam']==='Lifeliner PH-LLN','ouder dan 48 uur telt niet');
// 2. take-off at Volkel: ground point at the base, then airborne
$pos('trauma-484a1b',$nu-1200000,51.657,5.709,1); $pos('trauma-484a1b',$nu-900000,51.70,5.75,0); $pos('trauma-484a1b',$nu-300000,51.80,5.80,0);
$x=$een($heli([])); t($x['naam']==='Lifeliner 3'&&$x['herkenning']==='basis'&&$x['zeker']===false,'2. opgestegen bij Volkel');
$db->exec('DELETE FROM heli_posities');
// take-off without ground point: the first point after a gap counts
$pos('trauma-484a1b',$nu-7200000,52.5,6.0,0); $pos('trauma-484a1b',$nu-900000,53.121,6.581,0); $pos('trauma-484a1b',$nu-300000,53.0,6.5,0);
t($een($heli([]))['naam']==='Lifeliner 4','2. start na een gat: Eelde');
$db->exec('DELETE FROM heli_posities');
// 3. on the ground at a base now, or the last landing within 12 hours
t($een($heli(['op_grond'=>true,'lat'=>52.3345,'lon'=>4.8600]))['naam']==='Lifeliner 1','3. nu op de grond bij VUmc');
$pos('trauma-484a1b',$nu-5*3600000,51.9100,4.4710,1); $pos('trauma-484a1b',$nu-4*3600000,52.5,4.9,0);
$x=$een($heli(['op_grond'=>true,'lat'=>52.6,'lon'=>4.9])); t($x['naam']==='Lifeliner 2'&&$x['herkenning']==='basis','3. laatst geland bij Erasmus MC (5 uur geleden)');
$db->exec('DELETE FROM heli_posities'); $pos('trauma-484a1b',$nu-13*3600000,51.9100,4.4710,1);
t($een($heli(['op_grond'=>true,'lat'=>52.6,'lon'=>4.9]))['naam']==='Lifeliner PH-LLN','landing ouder dan 12 uur telt niet');
$db->exec('DELETE FROM heli_posities');
// 4. P2000: one number that fits the heading
$m=fn($nr,$lat,$lon,$min)=>['title'=>"A1 Lifeliner $nr ongeval",'full_melding'=>"A1 Lifeliner $nr",'datum_tijd'=>aaIso($nu-$min*60000),'lat'=>$lat,'lon'=>$lon,'eenheden'=>[]];
$h=$heli(['lat'=>52.0,'lon'=>5.5,'koers'=>90]);
$x=$een($h,[$m(2,52.0,6.0,10)]); t($x['naam']==='Lifeliner 2'&&$x['herkenning']==='p2000'&&$x['zeker']===false,'4. P2000: Lifeliner 2 in de koers');
t($een($h,[$m(2,52.0,6.0,10),$m(4,52.05,6.2,5)])['naam']==='Lifeliner PH-LLN','4. twee nummers passen: niet bepalen');
t($een($h,[$m(2,52.0,4.9,10)])['naam']==='Lifeliner PH-LLN','4. melding achter het toestel: past niet');
t($een($h,[$m(2,52.0,6.0,45)])['naam']==='Lifeliner PH-LLN','4. ouder dan 30 minuten telt niet');
t($een($h,[['title'=>'A1 MMT 3 inzet','full_melding'=>'','datum_tijd'=>aaIso($nu-60000),'lat'=>52.001,'lon'=>5.501,'eenheden'=>[]]])['naam']==='Lifeliner 3','4. MMT 3 op de plek');
// a learned Lifeliner id (herkenning toestel) keeps its id; without proof the name is the registration
$x=$een($heli(['id'=>'lifeliner1','naam'=>'Lifeliner 1','herkenning'=>'toestel']));
t($x['id']==='lifeliner1'&&$x['naam']==='Lifeliner PH-LLN'&&$x['herkenning']==='toestel'&&$x['zeker']===false,'geleerd toestel zonder bewijs: id blijft, naam met registratie');
// medic and foreign helicopters are left alone
$x=$een(['id'=>'medic01','naam'=>'Medic 01','soort'=>'trauma','medic'=>true,'herkenning'=>'registratie','registratie'=>'PH-X']); t($x['naam']==='Medic 01','Medic ongemoeid');
t(aaLlBasisBij(51.6564,5.7086)===3&&aaLlBasisBij(52.0,5.0)===null,'basis binnen 2 km');
echo "PASS: Lifeliner-nummer zonder callsign (eerder, basis, p2000)\n";
