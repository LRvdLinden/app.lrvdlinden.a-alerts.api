<?php
declare(strict_types=1);
/**
 * Routes of the databronnen 2.1.1 (contract deel 5 §3 and §7). Read routes need the app/website token (toegang.php);
 * /v1/admin/... needs the beheer login (Bearer token of POST /v1/beheer/login). Called from routes.php before the others.
 */
function aaRouteDatabronnen(string $path): void {
  if(!preg_match('#^/v1/(statistics|police|fire|ambulance|helicopters/(statistics|trends)$|emergency-services|safety-regions|regions$|incidents/|admin/)#',$path))return;
  $method=strtoupper($_SERVER['REQUEST_METHOD']??'GET');
  if($method==='OPTIONS')aaReply(204,null);
  require_once __DIR__.'/databronnen-overig.php'; require_once __DIR__.'/databronnen-stat.php';
  $kort=['Cache-Control'=>'public, max-age=120']; $lang=['Cache-Control'=>'public, max-age=600'];
  try{
    if(str_starts_with($path,'/v1/admin/')){ aaRouteDatabronnenBeheer($path,$method); return; }
    if($method!=='GET')aaReply(405,['error'=>'Method not allowed']);
    $q=$_GET; $vary=aaDbLandelijk()?['Cache-Control'=>'private, no-store','Vary'=>'X-AAlerts-Token']:[];
    // statistics
    if($path==='/v1/statistics/sources')aaReply(200,['bijgewerkt'=>aaIso(aaNow()),'bronnen'=>aaDbSourcesLijst()],$kort);
    if($path==='/v1/statistics/overview')aaReply(200,aaDbOverview($q),$vary?:$lang);
    if($path==='/v1/statistics/p2000')aaReply(200,aaDbP2000Stat($q),$vary?:$kort);
    // police
    $polTab=['/v1/police/statistics'=>null,'/v1/police/crime'=>'criminaliteit','/v1/police/nuisance'=>'overlast','/v1/police/response-times'=>'reactietijden','/v1/police/trends'=>'trends','/v1/police/neighbourhoods'=>'wijken'];
    if(array_key_exists($path,$polTab)){ require_once __DIR__.'/databronnen-politie.php'; if($polTab[$path]!==null&&empty($q['tab']))$q['tab']=$polTab[$path];
      $b=aaPolStatBlock($q); aaReply(aaDbGeoToegestaan($b['geo']['code']??'NL01')?200:403,aaDbGeoToegestaan($b['geo']['code']??'NL01')?$b:aaStatNietBeschikbaar($b,'Geen toegang tot dit gebied.'),$vary?:$lang); }
    if($path==='/v1/police/crime-map'){ $b=aaDbBron('politie_mik'); $geo=aaDbGeo((string)($q['geo']??'NL01'))??aaDbGeo('NL01');
      $blok=aaStatNietBeschikbaar(aaStatBlock($b,'kaart',$geo,['type'=>'maand','van'=>null,'tot'=>null,'label'=>'']),(string)$b['reden']);
      $blok['meta']['alternatief']='/v1/police/statistics?tab=kaart&geo=GMnnnn (misdrijven per wijk, CBS)'; aaReply(200,$blok,$lang); }
    if($path==='/v1/police/regions'||$path==='/v1/regions'){ $q['niveau']??=$path==='/v1/police/regions'?'gemeente':'gemeente'; aaReply(200,aaDbRegiosLijst($q),$vary?:['Cache-Control'=>'public, max-age=3600']); }
    if($path==='/v1/police/news')aaReply(200,aaDbBerichtenLijst(['nieuws'],$q,['politie_api','politie_rss']),$vary?:$kort);
    if($path==='/v1/police/missing-persons')aaReply(200,aaDbBerichtenLijst(['vermissing'],$q,['politie_api','politie_rss']),$vary?:$kort);
    if($path==='/v1/police/wanted')aaReply(200,aaDbBerichtenLijst(['opsporing','getuigenoproep'],$q,['politie_api','politie_rss']),$vary?:$kort);
    $bid=null; if(preg_match('#^/v1/police/news/([\w:.-]{6,90})$#',$path,$m))$bid=$m[1]; elseif(preg_match('#^/v1/safety-regions/incidents/([\w:.-]{6,90})$#',$path,$m))$bid=$m[1];
    if($bid!==null){ $b=aaDbBerichtDetail(rawurldecode($bid)); $b?aaReply(200,$b,$vary?:$kort):aaReply(404,['error'=>'Niet gevonden']); }
    // fire brigade and ambulance
    $fire=['/v1/fire/statistics'=>null,'/v1/fire/incidents'=>'incidenten','/v1/fire/response-times'=>'opkomsttijden','/v1/fire/stations'=>'kazernes','/v1/fire/equipment'=>'materieel','/v1/fire/personnel'=>'personeel','/v1/fire/trends'=>'trends'];
    if(array_key_exists($path,$fire)){ if($fire[$path]!==null&&empty($q['tab']))$q['tab']=$fire[$path]; aaReply(200,aaDbImportStat('brandweer',$q),$vary?:$lang); }
    $amb=['/v1/ambulance/statistics'=>null,'/v1/ambulance/deployments'=>'inzetten','/v1/ambulance/response-times'=>'responstijden','/v1/ambulance/stations'=>'standplaatsen','/v1/ambulance/equipment'=>'materieel','/v1/ambulance/personnel'=>'personeel','/v1/ambulance/trends'=>'trends'];
    if(array_key_exists($path,$amb)){ if($amb[$path]!==null&&empty($q['tab']))$q['tab']=$amb[$path]; aaReply(200,aaDbImportStat('ambulance',$q),$vary?:$lang); }
    // helicopters, locations, safety regions, timeline
    if($path==='/v1/helicopters/statistics'||$path==='/v1/helicopters/trends'){ if($path==='/v1/helicopters/trends'&&empty($q['tab']))$q['tab']='trends'; aaReply(200,aaDbHeliStat($q),$vary?:$kort); }
    if($path==='/v1/emergency-services/locations')aaReply(200,aaDbLocatiesAntwoord($q),$vary?:$lang);
    if($path==='/v1/safety-regions')aaReply(200,aaDbVeiligheidsregios(),$kort);
    if($path==='/v1/safety-regions/incidents'){
      // Safety-region messages only for regions the beheer did not hide (all hidden by default: the apps have their own VNOG articles).
      $vrs=[]; foreach(aaDbBronnen() as $bid2=>$b2)if(($b2['categorie']??'')==='veiligheidsregio'&&empty($b2['verborgen']))$vrs[]=$bid2;
      aaReply(200,$vrs?aaDbBerichtenLijst(['incident','nieuws'],$q,$vrs):['items'=>[],'pagina'=>1,'per_pagina'=>0,'totaal'=>0,'reden'=>'Veiligheidsregio-berichten staan uit'],$vary?:$kort);
    }
    if(preg_match('#^/v1/incidents/([\w:.-]{6,90})/timeline$#',$path,$m)){ $t=aaDbTijdlijn(rawurldecode($m[1])); $t?aaReply(200,$t,['Cache-Control'=>'public, max-age=30']):aaReply(404,['error'=>'Niet gevonden']); }
    aaReply(404,['error'=>'Niet gevonden']);
  }catch(AaHttpError $e){ aaReply($e->status,['error'=>$e->getMessage()]); }
  catch(Throwable $e){ error_log('[aa databronnen route] '.get_class($e).' '.$e->getMessage()); aaReply(500,['error'=>'Server error']); }
}
/** /v1/admin/... (beheer login). */
function aaRouteDatabronnenBeheer(string $path, string $method): void {
  require_once __DIR__.'/beheer.php'; require_once __DIR__.'/routes-apple.php';
  $admin=aaRequireAdmin(); $door=is_string($admin['u']??null)?$admin['u']:null;
  if($method==='GET'&&$path==='/v1/admin/sources')aaReply(200,['bijgewerkt'=>aaIso(aaNow()),'bronnen'=>aaDbSourcesLijst(true),'politie_wachtrij'=>aaDbWachtrijInfo()],['Cache-Control'=>'no-store']);
  $m=null; if(preg_match('#^/v1/admin/sources/([a-z0-9_]{3,48})$#',$path,$m1))$m=[$m1[1],'']; elseif(preg_match('#^/v1/admin/sources/([a-z0-9_]{3,48})/(sync|test|response|logs)$#',$path,$m2))$m=[$m2[1],$m2[2]];
  if($m){
    [$id,$actie]=$m;
    if($actie===''&&in_array($method,['PATCH','PUT','POST'],true))aaReply(200,aaDbAdminPatch($id,aaJsonBody()),['Cache-Control'=>'no-store']);
    if($actie===''&&$method==='GET'){ foreach(aaDbSourcesLijst(true) as $x)if($x['id']===$id)aaReply(200,$x,['Cache-Control'=>'no-store']); aaReply(404,['error'=>'Onbekende bron']); }
    if($actie==='sync'&&$method==='POST')aaReply(200,aaDbAdminSync($id,aaJsonBody()),['Cache-Control'=>'no-store']);
    if($actie==='test'&&$method==='POST')aaReply(200,aaDbAdminTest($id),['Cache-Control'=>'no-store']);
    if($actie==='response'&&$method==='GET'){ if(!aaDbBron($id))aaReply(404,['error'=>'Onbekende bron']); $r=aaParse(aaKvGet('dbresp:'.$id),null); aaReply(200,$r??['opmerking'=>'Nog geen antwoord bewaard; gebruik POST …/test'],['Cache-Control'=>'no-store']); }
    if($actie==='logs'&&$method==='GET')aaReply(200,aaDbAdminLogs($id),['Cache-Control'=>'no-store']);
  }
  if($method==='POST'&&($path==='/v1/admin/import/validate'||$path==='/v1/admin/import')){
    $schrijf=$path==='/v1/admin/import'; [$rijen,$naam]=aaDbImportBestand();
    $bron=(string)($_POST['bron']??''); $ds=trim((string)($_POST['dataset']??''))?:null; $vid=preg_replace('/[^0-9a-f]/','',(string)($_POST['validatie_id']??''));
    if($rijen===null&&$schrijf&&$vid!==''){ $v=aaParse((string)@gzuncompress((string)base64_decode((string)aaKvGet('dbimport:'.$vid))),null);
      if(!is_array($v))throw new AaHttpError(410,'Validatie verlopen; valideer het bestand opnieuw');
      $res=aaDbImportSchrijf($v['bron'],$v['rijen']); aaDb()->prepare('DELETE FROM kv WHERE `key` = ?')->execute(['dbimport:'.$vid]);
      aaDb()->prepare('INSERT INTO databron_import (bron, dataset, bestand, formaat, rijen, geldig, fouten, status, door, at) VALUES (?,?,?,?,?,?,?,?,?,?)')
        ->execute([$v['bron'],(string)($v['rijen'][0]['dataset']??''),mb_substr((string)$v['naam'],0,191),strtolower(pathinfo((string)$v['naam'],PATHINFO_EXTENSION))?:null,count($v['rijen']),count($v['rijen']),null,'geimporteerd',$door,aaNow()]);
      aaReply(200,['geldig'=>true,'rijen'=>count($v['rijen'])]+$res+['fouten'=>[],'waarschuwingen'=>[],'validatie_id'=>$vid],['Cache-Control'=>'no-store']); }
    if($rijen===null)throw new AaHttpError(400,'Bestand ontbreekt (multipart veld "bestand")');
    $r=aaDbImport($bron,$ds,$rijen,(string)$naam,$schrijf,$door); aaReply($r['geldig']||!$schrijf?200:422,$r,['Cache-Control'=>'no-store']);
  }
  if($method==='GET'&&$path==='/v1/admin/imports')aaReply(200,aaDbAdminImports(),['Cache-Control'=>'no-store']);
  if($method==='GET'&&$path==='/v1/admin/safety-regions')aaReply(200,aaDbVeiligheidsregios(true),['Cache-Control'=>'no-store']);
  aaReply(404,['error'=>'Not found']);
}
function aaDbWachtrijInfo(): array {
  require_once __DIR__.'/databronnen-politie.php'; $o=[];
  foreach(aaPolWachtrij() as $ds=>$j)$o[$ds]=['modus'=>$j['modus'],'vanaf'=>$j['vanaf'],'open'=>count($j['gebieden']),'klaar'=>$j['klaar'],'nieuw'=>$j['nieuw'],'gewijzigd'=>$j['gewijzigd'],'start'=>aaIso((int)$j['start'])];
  return $o;
}
