<?php
declare(strict_types=1);
/**
 * Helicopters (trauma, police) and the layer "Defensie en overheid" from open ADS-B sources in turn (aa/adsb-bronnen.php:
 * adsb.lol, adsb.fi, airplanes.live, OpenSky, Koyeb relay): heli.js and lucht.js.
 * One upstream request per 12 seconds for every caller together (file cache with a lock), as the Worker does with its
 * memo and edge cache. The last known positions are kept 90 seconds so the map does not flicker.
 */
require_once __DIR__.'/base.php';

const AA_HELIS=[
  ['id'=>'lifeliner1','naam'=>'Lifeliner 1','soort'=>'trauma','basis'=>'Amsterdam','callsigns'=>['LIFELN1','LIFELN01']],
  ['id'=>'lifeliner2','naam'=>'Lifeliner 2','soort'=>'trauma','basis'=>'Rotterdam','callsigns'=>['LIFELN2','LIFELN02']],
  ['id'=>'lifeliner3','naam'=>'Lifeliner 3','soort'=>'trauma','basis'=>'Volkel','callsigns'=>['LIFELN3','LIFELN03']],
  ['id'=>'lifeliner4','naam'=>'Lifeliner 4','soort'=>'trauma','basis'=>'Groningen','callsigns'=>['LIFELN4','LIFELN04']],
  ['id'=>'medic01','naam'=>'Medic 01','soort'=>'trauma','medic'=>true,'basis'=>'Leeuwarden','callsigns'=>['MEDIC01','MEDIC1'],'regs'=>['PH-OOP','PH-HOW']],
  ['id'=>'zulu01','naam'=>'Zulu 01','soort'=>'politie','callsigns'=>['ZXP01'],'regs'=>['PH-PXA']],
  ['id'=>'zulu02','naam'=>'Zulu 02','soort'=>'politie','callsigns'=>['ZXP02'],'regs'=>['PH-PXB']],
  ['id'=>'zulu03','naam'=>'Zulu 03','soort'=>'politie','callsigns'=>['ZXP03'],'regs'=>['PH-PXC']],
  ['id'=>'zulu04','naam'=>'Zulu 04','soort'=>'politie','callsigns'=>['ZXP04'],'regs'=>['PH-PXD']],
  ['id'=>'zulu05','naam'=>'Zulu 05','soort'=>'politie','callsigns'=>['ZXP05'],'regs'=>['PH-PXE']],
  ['id'=>'zulu06','naam'=>'Zulu 06','soort'=>'politie','callsigns'=>['ZXP06'],'regs'=>['PH-PXF']],
  ['id'=>'zulu24','naam'=>'Zulu 24','soort'=>'politie','callsigns'=>['ZXP24'],'regs'=>['PH-PXX']],
  ['id'=>'zulu25','naam'=>'Zulu 25','soort'=>'politie','callsigns'=>['ZXP25'],'regs'=>['PH-PXY']],
  ['id'=>'zulu26','naam'=>'Zulu 26','soort'=>'politie','callsigns'=>['ZXP26'],'regs'=>['PH-PXZ']],
];
const AA_HELI_TYPES=['EC35','EC45','A139','H135','H145','EC30','A169','H160'];
// The trauma helicopters of ANWB Medical Air Assistance (Lifeliners and reserves; checked against public photo and
// registration data). They rotate between the bases, so a registration never says which Lifeliner it is: without a
// Lifeliner callsign the helicopter is shown as "Lifeliner PH-…" (only when the feed says it is a helicopter).
const AA_LIFELINER_REGS=['PH-DOC','PH-UMC','PH-TTR','PH-LLN','PH-HVB','PH-HLP','PH-HIP','PH-ELP','PH-EMS','PH-MAA'];
/**
 * Foreign trauma helicopters (soort "buitenland"): German air rescue (callsign CHX = "Christoph") and the Belgian MUG
 * helicopters. Colour of the drawing per operator: icoon trauma_geel (ADAC Luftrettung, the orange civil-protection
 * helicopters of the federal ministry and the Belgian MUG) or trauma_rood (DRF Luftrettung and Johanniter, red/white).
 * Registrations checked against public registers and photo databases; unknown ones go by the operator in the feed.
 */
const AA_BUITENLAND_ROOD_REGS=['D-HAID','D-HDER','D-HDDN','D-HDPP','D-HBMS','D-HFLG'];
const AA_BUITENLAND_ROOD_RE='/^D-H(?:XF|DR|DS|JL)[A-Z]$/';
const AA_BUITENLAND_GEEL_REGS=['D-HBAY','D-HBKK','D-HBLN','D-HBYA','D-HBYF','D-HBYH','D-HDAC','D-HDEC','D-HDMA','D-HDOM','D-HDPS','D-HEMS',
  'D-HFJD','D-HGWD','D-HGYN','D-HHBG','D-HHIT','D-HHTS','D-HJMD','D-HKUE','D-HLCK','D-HLDM','D-HLFR','D-HLGB','D-HLIR','D-HLRG','D-HOEM','D-HOFF',
  'D-HOPI','D-HPMM','D-HRAC','D-HRTJ','D-HSAN','D-HSFB','D-HSHP','D-HSMA','D-HSWG','D-HUTH','D-HWFH','D-HWVS','D-HVBH','D-HVBJ','D-HVBO'];
const AA_BUITENLAND_GEEL_RE='/^D-H(?:YA|XA|XB|XC|ZS)[A-Z]$/';
// Belgian MUG helicopters (French-registered, flown by a contractor): Brugge (EC135) and Bra-sur-Lienne (H145).
const AA_MUG=['F-GSMU'=>'MUG Brugge','F-GMTU'=>'MUG Brugge','F-GMHC'=>'MUG Brugge','F-HBRA'=>'MUG Bra-sur-Lienne'];
/** Margin around the Netherlands within which a foreign trauma helicopter is shown (km from the nearest Dutch town). */
const AA_BUITENLAND_MARGE_KM=15.0;
const AA_AIRCRAFT_HOLD_MS=90000, AA_AIRCRAFT_STALE_MS=60000;
const AA_LUCHT_TYPES=['H47'=>['chinook','Chinook'],'H64'=>['apache','Apache'],'AS32'=>['cougar','Cougar'],'AS3B'=>['cougar','Cougar'],'NH90'=>['nh90','NH90'],
  'F35'=>['f35','F-35'],'F16'=>['f35','F-16'],'C130'=>['hercules','Hercules'],'C30J'=>['hercules','Hercules'],'A400'=>['hercules','A400M'],'PC7'=>['les','Pilatus PC-7'],'Q9'=>['reaper','MQ-9 Reaper'],'MQ9'=>['reaper','MQ-9 Reaper'],'MQ9B'=>['reaper','MQ-9B Reaper'],
  'GLF6'=>['gulfstream','Gulfstream G650'],'E390'=>['c390','C-390'],'C390'=>['c390','C-390'],'EC25'=>['caracal','Caracal'],'H225'=>['caracal','Caracal'],'A332'=>['tanker','A330 MRTT'],'A333'=>['tanker','A330 MRTT'],'PC21'=>['les','Pilatus PC-21']];
const AA_KUSTWACHT=['PH-CGD'=>'kustwacht_dash8','PH-CGE'=>'kustwacht_dash8','C-FCGE'=>'kustwacht_dash8','C-GCFK'=>'kustwacht_dash8','PH-CGA'=>'kustwacht_dash8','PH-CGB'=>'kustwacht_dash8','PH-NCG'=>'kustwacht_aw189','PH-SAR'=>'kustwacht_aw189','PH-RSQ'=>'kustwacht_aw189','PH-BSR'=>'kustwacht_aw189'];
const AA_KUSTWACHT_HEX=['486449'=>'PH-SAR','48644b'=>'PH-NCG'];
const AA_KMAR=['D-IAMT','D-IBMT'];
const AA_LUCHT_NAMEN=['GL5T'=>'Global 5000','GLF6'=>'Gulfstream G650','GLF5'=>'Gulfstream G550','A332'=>'A330 tanker','A333'=>'A330','A310'=>'A310','A343'=>'A340',
  'K35R'=>'KC-135 tanker','K35E'=>'KC-135 tanker','C17'=>'C-17','E3TF'=>'AWACS','E3CF'=>'AWACS','P8'=>'P-8 Poseidon','C295'=>'C-295','CN35'=>'CN-235',
  'EUFI'=>'Eurofighter','TOR'=>'Tornado','F18'=>'F-18','F15'=>'F-15','RFAL'=>'Rafale','HAWK'=>'Hawk','B350'=>'King Air','BE20'=>'King Air','D228'=>'Dornier 228',
  'H60'=>'Black Hawk','H53'=>'CH-53','TIGR'=>'Tiger','EC45'=>'H145M','H145'=>'H145M','LYNX'=>'Lynx','EH10'=>'Merlin','A149'=>'AW149','EC25'=>'Caracal','H225'=>'Caracal','UH1'=>'Huey'];
const AA_JAGERS=['F35','F16','EUFI','TOR','F18','F15','RFAL'];
// Dutch military registrations (letter, dash, number) and the drawing that goes with them when the feed has no type
// (the type from the feed always wins). Only ranges checked against public fleet lists: D-472…D-485 and D-601…D-606
// Chinook, Q-31…Q-50 Apache (AH-64E), S-400…S-459 Cougar, N- NH90, L-01…L-13 Pilatus PC-7, G-273/G-275/G-781/G-988
// Hercules, F-0xx F-35, J- F-16, V- Gulfstream (V-117, G650ER), T-054…T-063 A330 MRTT of the NATO MMF. Anything else
// (for instance the older Q-17/Q-26/Q-29) gets the general drawing for a helicopter or aeroplane.
function aaNlMilTekening(string $reg): ?array {
  if(!preg_match('/^([A-Z])-(\d{2,3})$/',$reg,$m))return null; $n=(int)$m[2];
  return match(true){
    $m[1]==='D'&&(($n>=472&&$n<=485)||($n>=601&&$n<=606))=>['chinook','Chinook'],
    $m[1]==='Q'&&$n>=31&&$n<=50=>['apache','Apache'],
    $m[1]==='S'&&$n>=400&&$n<=459=>['cougar','Cougar'],
    $m[1]==='N'=>['nh90','NH90'],
    $m[1]==='L'&&$n>=1&&$n<=13=>['les','Pilatus PC-7'],
    $m[1]==='G'&&in_array($n,[273,275,781,988],true)=>['hercules','Hercules'],
    $m[1]==='F'&&$n<100=>['f35','F-35'],
    $m[1]==='J'=>['f35','F-16'],
    $m[1]==='V'=>['gulfstream','Gulfstream'],
    $m[1]==='T'&&$n>=54&&$n<=63=>['tanker','A330 MRTT'],
    default=>null };
}
const AA_LUCHT_HELI=['H47','H64','AS32','AS3B','NH90','H60','EC25','H225','EC45','EC35','A139','A189','LYNX','MRF1','TIGR','H53','S61','S92','A149','AW10','EH10','UH1','B412','B06'];

/** Aircraft that are only recorded (jet.php), never shown on a map or in a list. */
const AA_NOOIT_TONEN=['4867e6'];
function aaAdsbReset(): int { return (int)($GLOBALS['aa_adsb_reset']??0); }
function aaHeliById(string $id): ?array { foreach(AA_HELIS as $h)if($h['id']===$id)return $h; return null; }
function aaIdentify(array $ac, array $learned): ?array {
  $cs=strtoupper(trim((string)($ac['flight']??''))); $reg=strtoupper(trim((string)($ac['r']??''))); $hex=strtolower(trim((string)($ac['hex']??'')));
  foreach(AA_HELIS as $h)if(($cs!==''&&in_array($cs,$h['callsigns'],true))||($reg!==''&&in_array($reg,$h['regs']??[],true)))return $h+['herkenning'=>$cs!==''&&in_array($cs,$h['callsigns'],true)?'callsign':'registratie'];
  if(preg_match('/^(?:LIFELN|LIFELINER|LIFE)0?([1-9])$/',$cs,$m)&&aaHeliById('lifeliner'.$m[1]))return aaHeliById('lifeliner'.$m[1])+['herkenning'=>'callsign'];
  if(preg_match('/^MEDIC0?([1-9])$/',$cs,$m))return (aaHeliById('medic0'.$m[1])??['id'=>'medic0'.$m[1],'naam'=>'Medic 0'.$m[1],'soort'=>'trauma','medic'=>true,'callsigns'=>[]])+['herkenning'=>'callsign'];
  if(preg_match('/^(?:ZXP|ZULU|POLITIE)0?(\d{1,2})$/',$cs,$m)){ $nr=str_pad($m[1],2,'0',STR_PAD_LEFT); return (aaHeliById('zulu'.$nr)??['id'=>'zulu'.$nr,'naam'=>'Zulu '.$nr,'soort'=>'politie','callsigns'=>[]])+['herkenning'=>'callsign']; }
  $b=aaBuitenland($ac); if($b)return $b;
  if($hex!==''&&isset($learned[$hex]))return $learned[$hex]+['herkenning'=>'toestel'];
  $owner=($ac['ownOp']??'').' '.($ac['desc']??''); $isHeli=in_array(strtoupper((string)($ac['t']??'')),AA_HELI_TYPES,true)||($ac['category']??null)==='A7';
  if($isHeli&&in_array($reg,AA_LIFELINER_REGS,true))return ['id'=>'trauma-'.($hex?:$reg),'naam'=>'Lifeliner '.$reg,'soort'=>'trauma','callsigns'=>[],'herkenning'=>'registratie'];
  if($isHeli&&str_starts_with($reg,'PH-')){
    if(preg_match('/ANWB|MEDICAL AIR|LIFELINER|TRAUMA/i',$owner))return ['id'=>'trauma-'.($hex?:$reg),'naam'=>'Lifeliner '.$reg,'soort'=>'trauma','callsigns'=>[],'herkenning'=>'operator'];
    if(preg_match('/POLITIE|POLICE|KLPD/i',$owner))return ['id'=>'politie-'.($hex?:$reg),'naam'=>'Politieheli '.$reg,'soort'=>'politie','callsigns'=>[],'herkenning'=>'operator'];
  }
  return null;
}
/** A foreign trauma helicopter (soort buitenland) by callsign, registration or operator; null otherwise. */
function aaBuitenland(array $ac): ?array {
  $cs=strtoupper(trim((string)($ac['flight']??''))); $reg=strtoupper(trim((string)($ac['r']??''))); $hex=strtolower(trim((string)($ac['hex']??'')));
  $owner=($ac['ownOp']??'').' '.($ac['desc']??''); $type=strtoupper((string)($ac['t']??''));
  $isHeli=in_array($type,array_merge(AA_HELI_TYPES,['BK17','EC55','S365','AS65']),true)||($ac['category']??null)==='A7';
  $icoon=null; $naam=null; $herkenning='registratie';
  if(in_array($reg,AA_BUITENLAND_ROOD_REGS,true)||preg_match(AA_BUITENLAND_ROOD_RE,$reg))$icoon='trauma_rood';
  elseif(in_array($reg,AA_BUITENLAND_GEEL_REGS,true)||preg_match(AA_BUITENLAND_GEEL_RE,$reg))$icoon='trauma_geel';
  elseif(isset(AA_MUG[$reg])){ $icoon='trauma_geel'; $naam=AA_MUG[$reg]; }
  elseif($isHeli&&str_starts_with($reg,'D-H')&&preg_match('/\bDRF\b|JOHANNITER/i',$owner)){ $icoon='trauma_rood'; $herkenning='operator'; }
  elseif($isHeli&&str_starts_with($reg,'D-H')&&preg_match('/ADAC|LUFTRETTUNG|BUNDESMINISTERIUM DES INNERN/i',$owner)){ $icoon='trauma_geel'; $herkenning='operator'; }
  // CHX is the ICAO telephony "Christoph" of the German air rescue: CHX18 = Christoph 18.
  if(preg_match('/^(?:CHX|CHRISTOPH)0*(\d{1,3})$/',$cs,$m)){ $naam='Christoph '.$m[1]; $herkenning='callsign'; $icoon??=(str_starts_with($reg,'D-H')&&preg_match('/\bDRF\b|JOHANNITER/i',$owner)?'trauma_rood':'trauma_geel'); }
  if(!$icoon)return null;
  if(!$naam)$naam=$reg!==''?$reg:($cs!==''?$cs:strtoupper($hex));
  return ['id'=>'buitenland-'.($hex?:strtolower(str_replace('-','',$reg))),'naam'=>$naam,'soort'=>'buitenland','icoon'=>$icoon,'callsigns'=>[],'herkenning'=>$herkenning];
}
function aaPositie(array $ac): ?array {
  if(is_numeric($ac['lat']??null)&&!is_string($ac['lat'])&&is_numeric($ac['lon']??null)&&!is_string($ac['lon']))return ['lat'=>$ac['lat'],'lon'=>$ac['lon'],'oud'=>(float)($ac['seen_pos']??($ac['seen']??0))];
  $l=$ac['lastPosition']??null;
  if(is_array($l)&&is_numeric($l['lat']??null)&&is_numeric($l['lon']??null)&&(float)($l['seen_pos']??INF)<=300)return ['lat'=>$l['lat'],'lon'=>$l['lon'],'oud'=>(float)$l['seen_pos']];
  return null;
}
function aaRond(mixed $v): ?int { return is_int($v)||is_float($v)?(int)round($v):null; }
function aaNaamSort(array $list): array { $c=new Collator('en'); usort($list,fn($a,$b)=>$c->compare($a['naam'],$b['naam'])); return $list; }
function aaFromAdsb(array $list, int $now, array $learned): array {
  $out=[];
  foreach($list as $ac){ if(!is_array($ac)||in_array(strtolower((string)($ac['hex']??'')),AA_NOOIT_TONEN,true))continue; $h=aaIdentify($ac,$learned); $p=aaPositie($ac); if(!$h||!$p)continue;
    $item=['id'=>$h['id'],'naam'=>$h['naam'],'soort'=>$h['soort']]+(!empty($h['icoon'])?['icoon'=>$h['icoon']]:[])+(!empty($h['medic'])?['medic'=>true]:[])+['basis'=>$h['basis']??null,'herkenning'=>$h['herkenning'],
      'callsign'=>trim((string)($ac['flight']??''))?:null,'registratie'=>aaOr($ac['r']??null),'type'=>aaOr($ac['t']??null),'hex'=>aaOr($ac['hex']??null),'lat'=>$p['lat'],'lon'=>$p['lon'],
      'koers'=>aaRond($ac['track']??null)??aaRond($ac['true_heading']??null),'hoogte_ft'=>aaRond($ac['alt_baro']??null),'op_grond'=>($ac['alt_baro']??null)==='ground',
      'snelheid_kt'=>aaRond($ac['gs']??null),'stijgsnelheid_fpm'=>aaRond($ac['baro_rate']??null),'gezien'=>aaIso($now-$p['oud']*1000)];
    $prev=$out[$h['id']]??null; if(!$prev||$prev['gezien']<$item['gezien'])$out[$h['id']]=$item; }
  return aaNaamSort(array_values($out));
}
function aaIsNederlands(mixed $hex): bool { $n=preg_match('/^[0-9a-f]+/i',(string)$hex,$m)?hexdec($m[0]):-1; return $n>=0x480000&&$n<=0x487fff; }
function aaLuchtSoort(array $ac, array $learned): ?array {
  $bron=strtoupper(trim((string)($ac['r']??''))); $hex=strtolower(trim((string)($ac['hex']??'')));
  $reg=$bron!==''?$bron:(AA_KUSTWACHT_HEX[$hex]??''); $type=strtoupper(trim((string)($ac['t']??''))); $owner=($ac['ownOp']??'').' '.($ac['desc']??'');
  $isHeli=in_array($type,AA_LUCHT_HELI,true)||($ac['category']??null)==='A7'; $anders=$reg!==$bron?['registratie'=>$reg]:[];
  $fl=strtoupper(trim((string)($ac['flight']??'')));
  // NATO AWACS (E-3A, Geilenkirchen, registered in Luxembourg LX-N…, Mode-S 4D03C0-4D03CF): shown worldwide like the Dutch defence.
  if(in_array($type,['E3TF','E3CF','E3A','E3'],true)||preg_match('/^4d03c[0-9a-f]$/',$hex)||str_starts_with($reg,'LX-N'))
    return ['soort'=>'navo','icoon'=>'awacs','naam'=>trim('NAVO AWACS '.$reg)]+$anders;
  // NATO Strategic Airlift Capability: the three C-17s of Pápa (Hungarian Mode-S block 470000-477FFF).
  $n=preg_match('/^[0-9a-f]{6}$/',$hex)?hexdec($hex):-1;
  if($type==='C17'&&$n>=0x470000&&$n<=0x477fff)return ['soort'=>'navo','icoon'=>'c17','naam'=>trim('NAVO C-17 (SAC) '.$reg)]+$anders;
  // NATO Alliance Ground Surveillance: RQ-4D Phoenix from Sigonella (not the American Global Hawks, Mode-S A00000-AFFFFF).
  if(in_array($type,['Q4','RQ4','GLHK'],true)&&!($n>=0xa00000&&$n<=0xafffff))return ['soort'=>'navo','icoon'=>'rq4','naam'=>trim('NAVO RQ-4D Phoenix (AGS) '.$reg)]+$anders;
  if(isset(AA_KUSTWACHT[$reg]))return ['soort'=>'kustwacht','icoon'=>AA_KUSTWACHT[$reg],'naam'=>'Kustwacht '.$reg]+$anders;
  if(preg_match('/^NCG\d{1,3}$/',$fl))return ['soort'=>'kustwacht','icoon'=>$isHeli?'kustwacht_aw189':'kustwacht_dash8','naam'=>'Kustwacht '.($reg?:trim((string)$ac['flight']))]+$anders;
  if($reg==='PH-GOV')return ['soort'=>'regering','icoon'=>'phgov','naam'=>'Regeringsvliegtuig PH-GOV'];
  if(str_starts_with($reg,'PH-')&&preg_match('/KUSTWACHT|COAST\s?GUARD/i',$owner))return ['soort'=>'kustwacht','icoon'=>$isHeli?'kustwacht_aw189':'kustwacht_dash8','naam'=>'Kustwacht '.$reg];
  if(in_array($reg,AA_KMAR,true)||preg_match('/MARECHAUSSEE/i',$owner))return ['soort'=>'kmar','icoon'=>'kmar','naam'=>trim('Marechaussee '.$reg)];
  // Dutch F-35s (Koninklijke Luchtmacht): Mode-S block 480501 and on, F-002 = 480501, F-021 = 480514 (registration number = hex - 0x480500 + 1).
  // They usually fly without ADS-B position; when one does send it (or is seen via MLAT) it is now recognised even without the military flag in the database.
  $n=preg_match('/^4805[0-9a-f]{2}$/',$hex)?hexdec($hex)-0x480500:0;
  if($n>=1&&$n<=0x5f){ $f=sprintf('F-%03d',$n+1); return ['soort'=>'defensie','icoon'=>'f35','naam'=>'F-35 '.$f]+($bron===''?['registratie'=>$f]:[]); }
  // The MQ-9 Reaper (drone, Leeuwarden) and the C-390 count as defence even without the military flag in the database (no civil ones in NL;
  // Gulfstreams, A330s and H225s also fly as civil PH- aircraft, so those need the flag).
  $milReg=preg_match('/^([A-Z])-\d{2,3}$/',$reg,$mr)?$mr[1]:null;
  if(((int)($ac['dbFlags']??0)&1||preg_match('/^NAF\d/',$fl)||$milReg!==null||in_array(AA_LUCHT_TYPES[$type][0]??'',['reaper','c390'],true))&&aaIsNederlands($hex)){
    [$icoon,$typeNaam]=AA_LUCHT_TYPES[$type]??(($type===''?aaNlMilTekening($reg):null)??[in_array($type,AA_JAGERS,true)?'f35':($isHeli?'heli':'vliegtuig'),AA_LUCHT_NAMEN[$type]??$type]);
    $naam=trim("$typeNaam $reg")?:(trim((string)($ac['flight']??''))?:'Militair toestel');
    // The A330 MRTT tankers of the NATO Multinational MRTT Fleet are registered in the Netherlands (T-0xx).
    if($icoon==='tanker')return ['soort'=>'navo','icoon'=>'tanker','naam'=>trim('NAVO MMF-tanker '.$reg)];
    return ['soort'=>'defensie','icoon'=>$icoon,'naam'=>$naam];
  }
  return $hex!==''&&isset($learned[$hex])?$learned[$hex]:null;
}
function aaLuchtLijst(array $list, int $now, array $overslaan, array $learned): array {
  $out=[];
  foreach($list as $ac){ if(!is_array($ac))continue; $hex=strtolower(trim((string)($ac['hex']??''))); $p=aaPositie($ac);
    if($hex===''||isset($overslaan[$hex])||in_array($hex,AA_NOOIT_TONEN,true)||!$p)continue; $s=aaLuchtSoort($ac,$learned); if(!$s)continue;
    // Dutch defence and the NATO AWACS: everywhere (also the worldwide /v2/mil feed, aaDefensieWereld); the coastguard over the North Sea; the rest above the Netherlands.
    $overal=$s['soort']==='navo'||($s['soort']==='defensie'&&aaIsNederlands($hex)); $off=$s['soort']==='kustwacht';
    if(!$overal&&($p['lat']<($off?50.3:50.7)||$p['lat']>($off?56.2:53.7)||$p['lon']<($off?-0.5:3.1)||$p['lon']>($off?8.3:7.3)))continue;
    $reg=$s['registratie']??aaOr($ac['r']??null); unset($s['registratie']);
    $out[$hex]=['id'=>'lucht-'.$hex]+$s+['callsign'=>trim((string)($ac['flight']??''))?:null,'registratie'=>$reg,'type'=>aaOr($ac['t']??null),'hex'=>$hex,'lat'=>$p['lat'],'lon'=>$p['lon'],
      'koers'=>aaRond($ac['track']??null)??aaRond($ac['true_heading']??null),'hoogte_ft'=>aaRond($ac['alt_baro']??null),'op_grond'=>($ac['alt_baro']??null)==='ground',
      'snelheid_kt'=>aaRond($ac['gs']??null),'gezien'=>aaIso($now-$p['oud']*1000)]; }
  return aaNaamSort(array_values($out));
}
function aaKvPrefix(string $prefix): array {
  $q=aaDb()->prepare('SELECT `key`, value FROM kv WHERE `key` LIKE ?'); $q->execute([$prefix.'%']); $o=[];
  foreach($q as $r){$v=json_decode((string)$r['value'],true); if(is_array($v))$o[substr($r['key'],strlen($prefix))]=$v;} return $o;
}
function aaRetainAircraft(array $current, array $previous, int $now): array {
  $live=[];
  foreach($current as $h){ $at=aaMs($h['gezien']??null); if(empty($h['id'])||$at===null||$now-$at>=AA_AIRCRAFT_HOLD_MS||$at>$now+10000)continue; $h['verouderd']=$now-$at>AA_AIRCRAFT_STALE_MS; $live[$h['id']]=$h; }
  foreach($previous as $h){ if(empty($h['id']))continue; $at=aaMs($h['gezien']??null); if($at===null||$now-$at>=AA_AIRCRAFT_HOLD_MS||$at>$now+10000)continue;
    $n=$live[$h['id']]??null; if(!$n||aaMs($n['gezien'])<$at){$h['verouderd']=$now-$at>AA_AIRCRAFT_STALE_MS;$live[$h['id']]=$h;} }
  return aaNaamSort(array_values($live));
}
function aaVulAan(array &$lijst, array $vorige, int $now): void {
  foreach($lijst as &$h){ $v=$vorige[$h['id']]??null; if(!$v||$now-(aaMs($v['gezien'])??0)>180000)continue;
    foreach(['koers','snelheid_kt','hoogte_ft','callsign'] as $k)if(($h[$k]??null)===null&&($v[$k]??null)!==null&&!($k==='hoogte_ft'&&$h['op_grond']))$h[$k]=$v[$k]; }
  unset($h);
}
/** heli.js helikopters(): the current picture, at most 12 seconds old. */
function aaHelikopters(): array {
  // One shared picture for the web requests and the cron (they may not share a temp folder): kept in the database.
  $now=aaNow(); $cached=aaParse(aaKvGet('adsb_cache'),null);
  $onlyRecent=fn($d)=>['helikopters'=>aaRetainAircraft($d['helikopters']??[],[],aaNow()),'lucht'=>aaRetainAircraft($d['lucht']??[],[],aaNow())]+$d;
  $geef=function($c)use($onlyRecent){unset($c['_at'],$c['_laatste']);return array_merge($c,$onlyRecent($c));};
  if(is_array($cached)&&$now-(int)($cached['_at']??0)<12000)return $geef($cached);
  // After a refusal (429) adsb.lol gets a minute of rest; meanwhile the last picture (greyed when old).
  $db=aaDb(); $lock=(int)$db->query("SELECT GET_LOCK('aalerts_adsb', 0)")->fetchColumn()===1;
  if(!$lock){ if(is_array($cached))return $geef($cached); $db->query("SELECT GET_LOCK('aalerts_adsb', 10)"); $lock=true; }
  $cached=aaParse(aaKvGet('adsb_cache'),null)?:$cached;
  if(is_array($cached)&&aaNow()-(int)($cached['_at']??0)<12000){ $db->query("SELECT RELEASE_LOCK('aalerts_adsb')"); return $geef($cached); }
  $laatste=is_array($cached)?($cached['_laatste']??[]):[];
  $snap=aaParse(aaKvGet('lucht:last-known-v1'),null); if(!is_array($snap))$snap=['helikopters'=>[],'lucht'=>[]];
  try{
    // Several open sources in turn (aa/adsb-bronnen.php), so the map keeps working when one is out of requests.
    require_once __DIR__.'/adsb-bronnen.php';
    try{ $body=aaAdsbGebied(); $bron=$body['bron']; $via=$body['via']; $code=200; }
    finally{ try{ aaKvSet('adsb_via',aaJson(['at'=>aaIso(aaNow()),'via'=>$via??'geen','http'=>$code??0])); }catch(Throwable){} }
    // The raw answer (readsb, ODbL) for GET /v1/adsb: the reserve of the old Worker when adsb.lol and adsb.fi refuse
    // its Cloudflare addresses. Only the fields it reads; positions only (no aircraft without one).
    try{ $ruw=[]; foreach($body['ac'] as $ac){ if(!is_array($ac)||(!isset($ac['lat'])&&!isset($ac['lastPosition'])))continue;
        $ruw[]=array_intersect_key($ac,array_flip(['hex','type','flight','r','t','desc','ownOp','alt_baro','alt_geom','gs','track','true_heading','baro_rate','squawk','category','lat','lon','seen_pos','seen','lastPosition','dbFlags'])); }
      aaKvSet('adsb_ruw',aaJson(['now'=>is_numeric($body['now']??null)&&(float)$body['now']>0?(int)$body['now']:aaNow(),'bron'=>$bron,'ac'=>$ruw])); }catch(Throwable){}
    $bnow=is_numeric($body['now']??null)&&(float)$body['now']>0?(int)$body['now']:aaNow();
    $learned=aaKvPrefix('heli_hex:');
    $list=aaFromAdsb($body['ac'],$bnow,$learned);
    foreach($list as $h){ if(empty($h['hex'])||$h['soort']==='buitenland'||!in_array($h['herkenning'],['callsign','registratie'],true))continue; $hex=strtolower($h['hex']);
      if(($learned[$hex]['id']??null)===$h['id'])continue;
      aaKvSet('heli_hex:'.$hex,aaJson(['id'=>$h['id'],'naam'=>$h['naam'],'soort'=>$h['soort']]+(!empty($h['medic'])?['medic'=>true]:[])+['basis'=>$h['basis']??null,'callsigns'=>[]])); }
    // Which Lifeliner (1-4) a helicopter without LIFELN callsign is (lifeliner.php): naam, herkenning, zeker, lifeliner.
    try{ require_once __DIR__.'/lifeliner.php'; aaLlOnthoud($list,$bnow); $list=aaNaamSort(aaLlBepaal($list,$bnow)); }catch(Throwable $e){ error_log('[aa lifeliner] '.$e->getMessage()); }
    $lucht=[];
    try{ $geleerd=aaKvPrefix('lucht_hex:'); $skip=[]; foreach($list as $h)$skip[strtolower((string)$h['hex'])]=true;
      $lucht=aaLuchtLijst($body['ac'],$bnow,$skip,$geleerd);
      foreach($lucht as $t)if($t['soort']!=='defensie'&&!isset($geleerd[$t['hex']]))aaKvSet('lucht_hex:'.$t['hex'],aaJson(['soort'=>$t['soort'],'icoon'=>$t['icoon'],'naam'=>$t['naam']]));
    }catch(Throwable){}
    $alles=array_merge($list,$lucht); aaVulAan($alles,$laatste,aaNow());
    $list=array_slice($alles,0,count($list)); $lucht=array_slice($alles,count($list));
    foreach($alles as $h)$laatste[$h['id']]=$h;
    foreach($laatste as $id=>$v)if(aaNow()-(aaMs($v['gezien'])??0)>600000)unset($laatste[$id]);
    foreach($list as &$h){$h['boven']=$h['op_grond']?null:(aaPlaatsBij($h['lat'],$h['lon'])['tekst']??null);} unset($h);
    foreach($lucht as &$h){$h['boven']=$h['op_grond']?null:(aaPlaatsBij($h['lat'],$h['lon'])['tekst']??null);} unset($h);
    $data=['bijgewerkt'=>aaIso(aaNow()),'bron'=>$bron,'helikopters'=>$list,'lucht'=>$lucht]; $failing=false;
  }catch(Throwable $e){
    // Why it failed, for /docs and the checks (never a key in it): HTTP code or curl error number.
    try{ aaKvSet('adsb_fout',aaJson(['at'=>aaIso(aaNow()),'fout'=>substr($e->getMessage(),0,200)])); }catch(Throwable){}
    $data=['bijgewerkt'=>aaIso(aaNow()),'bron'=>'ADS-B','helikopters'=>[],'lucht'=>[],'fout'=>true,'verouderd'=>true]; $failing=true;
  }
  $n=aaNow(); $h=aaRetainAircraft($data['helikopters'],$snap['helikopters']??[],$n); $l=aaRetainAircraft($data['lucht'],$snap['lucht']??[],$n);
  $data['helikopters']=$h; $data['lucht']=$l;
  $hasLive=false; foreach(array_merge($h,$l) as $x)if(!$x['verouderd'])$hasLive=true;
  if(!$failing&&$hasLive&&$n-(int)(aaKvRow('lucht:last-known-v1')['at']??0)>30000)aaKvSet('lucht:last-known-v1',aaJson(['helikopters'=>$h,'lucht'=>$l]));
  aaKvSet('adsb_cache',aaJson($data+['_at'=>$n,'_laatste'=>(object)$laatste]));
  if($lock)$db->query("SELECT RELEASE_LOCK('aalerts_adsb')");
  return $data;
}
