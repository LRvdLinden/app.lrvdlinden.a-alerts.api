<?php
declare(strict_types=1);
/** Routes of the motorway picture (verkeer-weg.php) and of /v1/verkeer with gebied (verkeer-lib.php). Called from routes.php (aaRoute) before the other modules. */
function aaRouteVerkeer(string $path): void {
  // /v1/toegang lists "verkeer" in its onderdelen once aaVerkeerGebiedKlaar() exists (verkeer-lib.php).
  if($path==='/v1/toegang'){ require_once __DIR__.'/verkeer-lib.php'; return; }
  // GET /v1/verkeer with gebied (A-Alerts 2.1.0): nationwide for a device with access, otherwise exactly the region
  // (the same answer as routes-lucht.php gives, landelijk=1 and bbox included). Never cacheable.
  if($path==='/v1/verkeer'&&strtoupper($_SERVER['REQUEST_METHOD']??'GET')==='GET'&&(string)($_GET['gebied']??'')!==''){
    require_once __DIR__.'/verkeer-lib.php'; require_once __DIR__.'/landelijk.php';
    $hdr=AA_LANDELIJK_HEADERS; $gebied=(string)$_GET['gebied'];
    try{
      if(($gebied==='nl'||$gebied==='straal')&&aaLandelijkToestel())aaReply(200,aaVerkeerGebied($_GET),$hdr);
      $bb=array_map('floatval',array_filter(explode(',',(string)($_GET['bbox']??'')),'is_numeric')); $bb=count($bb)===4?$bb:null;
      aaReply(200,aaVerkeer(($_GET['landelijk']??'')==='1',$bb),$hdr);
    }catch(AaGebiedFout $e){ aaReply(400,['error'=>$e->getMessage()],$hdr); }
    catch(Throwable $e){ error_log('[aa verkeer gebied] '.get_class($e).' '.$e->getMessage()); aaReply(500,['error'=>'Server error'],$hdr); }
  }
  if(!str_starts_with($path,'/v1/verkeer/'))return;
  $method=strtoupper($_SERVER['REQUEST_METHOD']??'GET');
  if($method==='OPTIONS')aaReply(204,null);
  if($method!=='GET')return;
  require_once __DIR__.'/verkeer-weg.php';
  try{
    if($path==='/v1/verkeer/weg'){
      $base='https://'.preg_replace('/[^a-z0-9.:-]/i','',(string)($_SERVER['HTTP_HOST']??'api.a-alerts.nl'));
      // Private: the answer depends on a token, so no shared cache may keep it.
      aaReply(200,aaVerkeerWeg($_GET,$base),['Cache-Control'=>'private, max-age=30']);
    }
    if(preg_match('#^/v1/verkeer/drip/([\w-]{8,64})\.png$#',$path,$m))aaVerkeerDripPng($m[1]);
  }catch(AaHttpFout $e){
    aaReply($e->status,['error'=>$e->getMessage()]);
  }catch(Throwable $e){
    error_log('[aa verkeer weg] '.get_class($e).' '.$e->getMessage());
    aaReply(500,['error'=>'Server error']);
  }
}
