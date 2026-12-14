<?php
declare(strict_types=1);
/** Routes of the motorway picture (verkeer-weg.php). Called from routes.php (aaRoute) before the other modules. */
function aaRouteVerkeer(string $path): void {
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
