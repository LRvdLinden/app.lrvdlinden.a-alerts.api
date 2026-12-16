<?php
declare(strict_types=1);
// Docs complete (16-12-2026): every route in the code is in docs-catalog.php and every documented route exists; each entry has
// a description, an example answer and a token statement; the public login page says nothing about nationwide access.
putenv('AALERTS_KEY');
require __DIR__.'/../web/_core/private-api.php';
require __DIR__.'/../web/_core/docs.php';
$routes=require __DIR__.'/../web/_core/docs-catalog.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$cat=[]; foreach($routes as $r){ t(!isset($cat[$r['method'].' '.$r['path']]),'dubbel: '.$r['method'].' '.$r['path']); $cat[$r['method'].' '.$r['path']]=$r; }
// 1. code → docs: literal paths and regex routes of the router files
$code=''; foreach(array_merge(glob(__DIR__.'/../web/_core/aa/routes*.php'),[__DIR__.'/../web/_core/aa/overdracht.php',__DIR__.'/../web/_core/install.php']) as $f)$code.=file_get_contents($f);
preg_match_all("/\\\$path===?'(\\/[^']*)'/",$code,$m1); preg_match_all("/preg_match\\('#\\^(\\/v1\\/[^#]+)\\$#'/",$code,$m2);
$docRe=[]; foreach($routes as $r)if(!isset($r['host']))$docRe[]='#^'.preg_replace('/\\\\\{[^}]+\\\\\}/','[^/]+',preg_quote($r['path'],'#')).'$#';
foreach(array_unique($m1[1]) as $p){ if(str_starts_with($p,'/docs'))continue; $hit=false; foreach($docRe as $re)if(preg_match($re,$p))$hit=true; t($hit,"route in de code maar niet in de docs: $p"); }
foreach(array_unique($m2[1]) as $re){
  $p=preg_replace_callback('/\(([a-z|]+)\)/',fn($m)=>explode('|',$m[1])[0],$re);                 // (routes|pand) → routes
  $p=preg_replace('/\(\/\\\\d\{12\}\\\\\.png\)\?/','',$p);                                         // optional part of /v1/bliksem
  $p=preg_replace('/(\[[^\]]*\]|\\\\[dw])(\{\d+(,\d+)?\}|\+|\*)?/','X',$p);                         // classes → X
  $p=str_replace(['(',')','\\'],'',$p);
  $hit=false; foreach($docRe as $d)if(preg_match($d,$p))$hit=true; t($hit,"regexroute in de code maar niet in de docs: $re ($p)"); }
// 2. docs → code: every /v1 path of the docs has a literal part in the code
foreach($routes as $r){ if(isset($r['host'])||$r['path']==='/')continue; $deel=preg_split('/\{[^}]+\}/',$r['path'])[0];
  $bestaat=str_contains(str_replace('\\','',$code),rtrim($deel,'/'))||str_contains((string)file_get_contents(__DIR__.'/../web/_core/private-api.php'),"'".trim(substr($deel,4),'/')."'");
  t($bestaat,'in de docs maar niet in de code: '.$r['method'].' '.$r['path']); }
// 3. every entry complete
foreach($routes as $r){ $k=$r['method'].' '.$r['path'];
  t(trim((string)$r['description'])!==''&&trim((string)$r['title'])!=='',"beschrijving: $k"); t(isset($r['example']),"voorbeeldantwoord: $k");
  t(in_array($r['status'],['supported','partial','planned'],true),"status: $k"); $a=docsAuth($r); t($a['label']!==''&&in_array($a['kind'],['geen','token','token-mild','bearer','beheer','eenmalig'],true),"token: $k"); }
foreach(['GET /v1/posten','GET /v1/natuurbrand','GET /v1/bliksem','GET /v1/radar','GET /v1/nieuws','GET /v1/content/{type}','GET /v1/meldingen','GET /v1/verkeer/weg'] as $k)t(isset($cat[$k]),"verplicht: $k");
t(str_contains(json_encode($cat['GET /v1/nieuws']['example']),'bron_foto_credit')&&str_contains($cat['GET /v1/nieuws']['description'],'30 dagen'),'nieuws: 30 dagen en bron_foto');
t(str_contains(json_encode($cat['GET /v1/radar']['example']),'verwachting')&&str_contains(json_encode($cat['GET /v1/content/{type}']['example']),'content_en')&&str_contains(json_encode($cat['GET /v1/meldingen']['example']),'subdienst'),'radar, content, meldingen: nieuwe velden');
t(docsAuth($cat['GET /v1/posten'])['kind']==='token'&&docsAuth($cat['GET /v1/natuurbrand'])['kind']==='geen'&&docsAuth($cat['GET /v1/eigen'])['kind']==='bearer'&&docsAuth($cat['GET /v1/beheer/me'])['kind']==='beheer'&&docsAuth($cat['GET /v1/helikopters'])['kind']==='token-mild','tokenregels volgen de echte poort');
// 4. the public login page: nothing about nationwide access
ob_start(); try{ (function(){ $f=new ReflectionFunction('docsRenderLogin'); })(); }finally{ ob_end_clean(); }
$src=(string)file_get_contents(__DIR__.'/../web/_core/docs.php'); preg_match('/function docsRenderLogin.*?\n}\n/s',$src,$lm);
t(isset($lm[0])&&!preg_match('/landelijk|heel nederland/i',$lm[0]),'loginpagina zonder landelijke toegang');
t(str_contains($src,'if(!$logged){unset($_SESSION[\'docs_user\']);docsRenderLogin('),'alles na het inloggen');
echo "PASS: docs compleet (".count($routes)." routes)\n";
