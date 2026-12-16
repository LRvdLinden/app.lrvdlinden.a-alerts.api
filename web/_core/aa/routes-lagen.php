<?php
declare(strict_types=1);
/**
 * Routes of the map layers 2.1.1 (lagen.php): GET /v1/posten (token, like /v1/posten/{id}), /v1/natuurbrand, /v1/bliksem and
 * /v1/bliksem/{yyyymmddhhmm}.png. New endpoints only; /v1/posten/{id} and /v1/locaties stay in routes.php as they are.
 * Called from routes.php (aaRoute) before the other routes.
 */
function aaRouteLagen(string $path): void {
  if($path!=='/v1/posten'&&$path!=='/v1/natuurbrand'&&$path!=='/v1/stookwijzer'&&$path!=='/v1/stookwijzer/kaart'&&!preg_match('#^/v1/bliksem(/\d{12}\.png)?$#',$path))return;
  $method=strtoupper($_SERVER['REQUEST_METHOD']??'GET');
  if($method==='OPTIONS')aaReply(204,null);
  if($method!=='GET')aaReply(405,['error'=>'Method not allowed']);
  try{
    require_once __DIR__.'/lagen.php';
    $base='https://'.preg_replace('/[^a-z0-9.:-]/i','',(string)($_SERVER['HTTP_HOST']??'api.a-alerts.nl'));
    if($path==='/v1/posten')aaReply(200,aaPostenAntwoord($_GET['soort']??null),['Cache-Control'=>'public, max-age=60']);
    // Stookwijzer (stookwijzer.php): advice per PC4 and the map layer.
    if($path==='/v1/stookwijzer'){ require_once __DIR__.'/stookwijzer.php'; [$st,$body]=aaStookAntwoord($_GET); aaReply($st,$body,['Cache-Control'=>'public, max-age=300']); }
    if($path==='/v1/stookwijzer/kaart'){ require_once __DIR__.'/stookwijzer.php'; aaReply(200,aaStookKaart($_GET),['Cache-Control'=>'public, max-age=600']); }
    if($path==='/v1/natuurbrand')aaReply(200,aaNatuurbrandAntwoord(),['Cache-Control'=>'public, max-age=300']);
    if($path==='/v1/bliksem')aaReply(200,aaBliksemAntwoord($base),['Cache-Control'=>'public, max-age=60']);
    if(preg_match('#^/v1/bliksem/(\d{12})\.png$#',$path,$m))aaBliksemPng($m[1]);
  }catch(Throwable $e){
    error_log('[aa lagen route] '.get_class($e).' '.$e->getMessage());
    aaReply(500,['error'=>'Server error']);
  }
}
