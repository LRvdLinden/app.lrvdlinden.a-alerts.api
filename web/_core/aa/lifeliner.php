<?php
declare(strict_types=1);
/**
 * Which Lifeliner (1-4) a trauma helicopter is when it does not send a LIFELN callsign (16-12-2026).
 * The ANWB helicopters rotate between the bases, so the registration alone never says it. In this order:
 *  1. eerder:  this registration or hex sent a LIFELN callsign in the last 48 hours (kept in kv ll_zien:*).
 *  2. basis:   the current flight started within 2 km of a base of that Lifeliner.
 *  3. basis:   the last time on the ground (within 12 hours, or now) was within 2 km of such a base.
 *  4. p2000:   a P2000 call-out of the last 30 minutes names "Lifeliner N" (or MMT N) and only one such number fits the
 *              heading or the distance.
 * Output on each helicopter (only additions; id and registratie stay as they were): naam "Lifeliner N" when found,
 * herkenning callsign | eerder | basis | p2000 for the Lifeliners, zeker (true only for callsign) and lifeliner (1-4 or null).
 * Not found: naam stays "Lifeliner PH-…".
 */
require_once __DIR__.'/base.php';

/** Bases per Lifeliner [lat, lon]: the base itself (data/locaties.json) plus the hospital the coordinator named. */
const AA_LL_BASES=[
  1=>[[52.3343,4.8597]],                         // Amsterdam UMC (VUmc)
  2=>[[51.9569,4.4372],[51.90992,4.47082]],      // Rotterdam The Hague Airport, Erasmus MC
  3=>[[51.6564,5.7086],[51.82346,5.86291]],      // Vliegbasis Volkel, Radboudumc Nijmegen
  4=>[[53.1197,6.5794],[53.22191,6.57627]],      // Groningen Airport Eelde, UMCG
];
const AA_LL_BASIS_KM=2.0;
const AA_LL_EERDER_MS=48*3600000;
const AA_LL_GROND_MS=12*3600000;
const AA_LL_P2000_MS=30*60000;

function aaLlKm(float $la1, float $lo1, float $la2, float $lo2): float {
  $r=M_PI/180; $x=($lo2-$lo1)*$r*cos(($la1+$la2)/2*$r); $y=($la2-$la1)*$r; return sqrt($x*$x+$y*$y)*6371.0;
}
function aaLlKoers(float $la1, float $lo1, float $la2, float $lo2): float {
  $r=M_PI/180; $y=sin(($lo2-$lo1)*$r)*cos($la2*$r); $x=cos($la1*$r)*sin($la2*$r)-sin($la1*$r)*cos($la2*$r)*cos(($lo2-$lo1)*$r);
  return fmod(atan2($y,$x)/$r+360,360);
}
/** The Lifeliner whose base is within 2 km of this point, or null. */
function aaLlBasisBij(float $lat, float $lon): ?int {
  $best=null; $bestKm=AA_LL_BASIS_KM;
  foreach(AA_LL_BASES as $nr=>$plekken)foreach($plekken as [$la,$lo]){ $d=aaLlKm($lat,$lon,$la,$lo); if($d<=$bestKm){ $bestKm=$d; $best=$nr; } }
  return $best;
}
function aaLlNrVanId(string $id): ?int { return preg_match('/^lifeliner([1-4])$/',$id,$m)?(int)$m[1]:null; }
/** A trauma helicopter of the ANWB that is not recognised by its callsign. */
function aaLlKandidaat(array $h): bool {
  if(($h['soort']??null)!=='trauma'||!empty($h['medic'])||($h['herkenning']??null)==='callsign')return false;
  $id=(string)($h['id']??''); return str_starts_with($id,'trauma-')||aaLlNrVanId($id)!==null;
}
/** Remembers registration and hex of every Lifeliner seen with its callsign (refreshed at most every 10 minutes). */
function aaLlOnthoud(array $list, int $now): void {
  foreach($list as $h){
    if(($h['herkenning']??null)!=='callsign')continue; $nr=aaLlNrVanId((string)($h['id']??'')); if($nr===null)continue;
    foreach(['R:'.strtoupper((string)($h['registratie']??'')),'H:'.strtolower((string)($h['hex']??''))] as $k){
      if(strlen($k)<4)continue; $oud=aaParse(aaKvGet('ll_zien:'.$k),null);
      if(is_array($oud)&&(int)($oud['nr']??0)===$nr&&$now-(int)($oud['at']??0)<600000)continue;
      try{ aaKvSet('ll_zien:'.$k,aaJson(['nr'=>$nr,'at'=>$now])); }catch(Throwable){}
    }
  }
}
/** Step 1. */
function aaLlEerder(array $h, int $now): ?int {
  foreach(['R:'.strtoupper((string)($h['registratie']??'')),'H:'.strtolower((string)($h['hex']??''))] as $k){
    if(strlen($k)<4)continue; $v=aaParse(aaKvGet('ll_zien:'.$k),null);
    if(is_array($v)&&$now-(int)($v['at']??0)<=AA_LL_EERDER_MS&&isset(AA_LL_BASES[(int)($v['nr']??0)]))return (int)$v['nr'];
  }
  return null;
}
/** Steps 2 and 3 from the trail (heli_posities, last 12 hours, old to new) and the current position. */
function aaLlUitSpoor(array $h, array $rijen): ?int {
  $grond=!empty($h['op_grond']);
  if($grond&&isset($h['lat'],$h['lon'])){ $nr=aaLlBasisBij((float)$h['lat'],(float)$h['lon']); if($nr!==null)return $nr; }
  if(!$grond&&$rijen){
    // Start of the current flight: back from the newest point while airborne and without long gaps; the ground point before it counts as the start.
    $i=count($rijen)-1; $start=null;
    while($i>=0){ $r=$rijen[$i];
      if((int)$r['grond']){ $start=$r; break; }
      if($i>0&&(int)$rijen[$i]['at']-(int)$rijen[$i-1]['at']>20*60000){ $start=$r; break; }
      $start=$r; $i--; }
    if($start){ $nr=aaLlBasisBij((float)$start['lat'],(float)$start['lon']); if($nr!==null)return $nr; }
  }
  // The last time on the ground within 12 hours.
  for($i=count($rijen)-1;$i>=0;$i--)if((int)$rijen[$i]['grond']){ return aaLlBasisBij((float)$rijen[$i]['lat'],(float)$rijen[$i]['lon']); }
  return null;
}
/** Step 4: the numbers named in call-outs of the last 30 minutes; only when exactly one fits heading or distance. */
function aaLlUitP2000(array $h, array $meldingen, array $bezet, int $now): ?int {
  if(!isset($h['lat'],$h['lon']))return null; $past=[];
  foreach($meldingen as $m){
    $at=aaMs($m['datum_tijd']??null)??0; if($now-$at>AA_LL_P2000_MS||($m['lat']??null)===null)continue;
    $t=implode(' ',[(string)($m['title']??''),(string)($m['full_melding']??''),implode(' ',array_map(fn($u)=>is_array($u)?(string)($u['naam']??''):'',is_array($m['eenheden']??null)?$m['eenheden']:[]))]);
    if(!preg_match_all('/\b(?:life\s*liner|mmt)\s*0?([1-4])\b/i',$t,$x))continue;
    $d=aaLlKm((float)$h['lat'],(float)$h['lon'],(float)$m['lat'],(float)$m['lon']);
    $koersOk=($h['koers']??null)!==null&&empty($h['op_grond'])&&abs(fmod(aaLlKoers((float)$h['lat'],(float)$h['lon'],(float)$m['lat'],(float)$m['lon'])-(float)$h['koers']+540,360)-180)<=40;
    if($d<=3||$koersOk)foreach(array_unique($x[1]) as $nr)if(!isset($bezet[(int)$nr]))$past[(int)$nr]=true;
  }
  return count($past)===1?(int)array_key_first($past):null;
}
/** Sets naam, herkenning, zeker and lifeliner on the list of /v1/helikopters (see the top of this file). */
function aaLlBepaal(array $list, int $now, ?array $meldingen=null): array {
  $bezet=[]; foreach($list as $h)if(($h['herkenning']??null)==='callsign'&&($nr=aaLlNrVanId((string)($h['id']??'')))!==null)$bezet[$nr]=true;
  foreach($list as &$h){
    $h['zeker']=($h['herkenning']??null)==='callsign';
    $h['lifeliner']=($h['herkenning']??null)==='callsign'?aaLlNrVanId((string)($h['id']??'')):null;
    if(!aaLlKandidaat($h))continue;
    $nr=null; $hoe=null;
    $e=aaLlEerder($h,$now); if($e!==null&&!isset($bezet[$e])){ $nr=$e; $hoe='eerder'; }
    if($nr===null){ try{
        $q=aaDb()->prepare('SELECT at, lat, lon, grond FROM heli_posities WHERE heli = ? AND at >= ? ORDER BY at ASC'); $q->execute([(string)$h['id'],$now-AA_LL_GROND_MS]);
        $s=aaLlUitSpoor($h,$q->fetchAll()); if($s!==null&&!isset($bezet[$s])){ $nr=$s; $hoe='basis'; }
      }catch(Throwable){} }
    if($nr===null){ try{
        if($meldingen===null){ require_once __DIR__.'/heli-lib.php'; $meldingen=aaRecenteHeliMeldingen($now); }
        $p=aaLlUitP2000($h,$meldingen,$bezet,$now); if($p!==null){ $nr=$p; $hoe='p2000'; }
      }catch(Throwable){ $meldingen=[]; } }
    $reg=trim((string)($h['registratie']??''));
    if($nr!==null){ $h['naam']='Lifeliner '.$nr; $h['herkenning']=$hoe; $h['lifeliner']=$nr; $bezet[$nr]=true; }
    elseif($reg!=='')$h['naam']='Lifeliner '.$reg;
  }
  unset($h);
  return $list;
}
