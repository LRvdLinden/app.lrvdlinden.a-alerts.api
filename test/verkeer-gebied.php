<?php
declare(strict_types=1);
// /v1/verkeer with gebied=nl|straal (aa/verkeer-lib.php, aa/routes-verkeer.php): nationwide traffic only for a device with
// nationwide access; every other request gets exactly the regional answer of routes-lucht.php (body identical), and an
// answer with gebied is never cacheable. Each request runs in its own PHP process (aaReply ends the process). No network.
putenv('AALERTS_KEY'); putenv('VERKEER_URL'); putenv('VERKEER_TOKEN');
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
const LAND='a06bad13-1111-4222-8333-444455556666', GEWOON='b0000000-1111-4222-8333-444455556666';

if(($argv[1]??'')==='--verzoek'){
  // ------------------------------------------------------------------ child: one request
  $v=json_decode($argv[2],true); $_GET=$v['get']; $_SERVER['REQUEST_METHOD']='GET'; if($v['id']??null)$_SERVER['HTTP_X_AALERTS_INSTALLATIE']=$v['id'];
  function aaReply(int $status, mixed $body, array $extra=[]): never { echo json_encode(['status'=>$status,'body'=>$body,'headers'=>$extra],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES); exit; }
  require __DIR__.'/../web/_core/aa/base.php';
  $db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); $GLOBALS['aaTestDb']=$db;
  $db->exec("CREATE TABLE kv (key TEXT PRIMARY KEY, value TEXT, at INTEGER)");
  $db->exec("CREATE TABLE installs (id TEXT PRIMARY KEY, landelijk INTEGER NOT NULL DEFAULT 0)");
  $db->exec("INSERT INTO installs (id, landelijk) VALUES ('".LAND."',1),('".GEWOON."',0)");
  $nu=$v['nu']; // one moment for every request of this test, so the answers can be compared byte for byte
  $it=fn($id,$lat,$lon,$regio=null,$lijn=null)=>array_filter(['id'=>$id,'soort'=>'werk','titel'=>'Werk','lat'=>$lat,'lon'=>$lon,'lijn'=>$lijn,'regio'=>$regio],fn($x)=>$x!==null);
  $regioItems=[$it('apd-1',52.21,5.96),$it('apd-2',52.18,6.0)];
  $nlItems=[$it('apd-1',52.21,5.96,true),$it('apd-2',52.18,6.0,true),$it('rdam-1',51.92,4.48,false),$it('gron-1',53.22,6.57,false),$it('lijn-1',52.0,5.0,false,[[5.0,52.0],[5.96,52.30]])];
  $basis=['bijgewerkt'=>$nu,'opgehaald'=>$nu,'gepland'=>[$it('apd-g',52.2,5.95)],'flitsers'=>[['id'=>'osm:1','lat'=>52.2,'lon'=>5.9,'max'=>50,'soort'=>'flitser']],'reistijden'=>[['id'=>'A1-hrl','weg'=>'A1','minuten'=>15]]];
  $kv=$db->prepare('INSERT INTO kv (key, value, at) VALUES (?,?,?)'); $at=aaNow();
  $kv->execute(['verkeer',aaJson(['etag'=>'"r"','at'=>$at,'data'=>$basis+['items'=>$regioItems]]),$at]);
  $kv->execute(['verkeer_nl',aaJson(['etag'=>'"n"','at'=>$at,'data'=>$basis+['items'=>$nlItems,'landelijk'=>true]]),$at]);
  $kv->execute(['verkeer_nl_extra',aaJson(['etag'=>'"x"','at'=>$at,'data'=>['landelijk'=>true,'gepland'=>[$it('apd-g',52.2,5.95,true),$it('utr-g',52.09,5.12,false)],
    'flitsers'=>[['id'=>'osm:1','lat'=>52.2,'lon'=>5.9,'regio'=>true],['id'=>'osm:2','lat'=>51.44,'lon'=>5.47,'regio'=>false]]]]),$at]);
  $pad=$v['pad']??'/v1/verkeer';
  require __DIR__.'/../web/_core/aa/routes-verkeer.php'; aaRouteVerkeer($pad);
  require __DIR__.'/../web/_core/aa/routes-lucht.php'; aaRouteLucht($pad);
  echo json_encode(['status'=>0]); exit;
}

// ------------------------------------------------------------------ parent: the scenarios
$NU=gmdate('Y-m-d\TH:i:s\Z');
function vraag(array $get, ?string $id=null, string $pad='/v1/verkeer'): array {
  $uit=shell_exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' --verzoek '.escapeshellarg(json_encode(['get'=>$get,'id'=>$id,'pad'=>$pad,'nu'=>$GLOBALS['NU']])).' 2>&1');
  $r=json_decode((string)$uit,true); t(is_array($r),'antwoord leesbaar: '.substr((string)$uit,0,300)); return $r;
}
$ids=fn($r,$k='items')=>array_column($r['body'][$k],'id');
$zonder=fn($b)=>json_encode($b);

$regio=vraag([]); $regioL=vraag(['landelijk'=>'1']); $regioBb=vraag(['landelijk'=>'1','bbox'=>'4,51.5,5,52.5']);
t($regio['status']===200&&$ids($regio)===['apd-1','apd-2'],'gewone route: regio');
t($regio['headers']['Cache-Control']==='public, max-age=60','gewone route blijft cachebaar zoals nu');
t(count($regioL['body']['items'])===5&&$regioL['body']['landelijk']===true,'landelijk=1 (laag) werkt zoals nu');

// An ordinary device (or no header) with gebied: exactly the regional answer, never cacheable.
foreach([[null,['gebied'=>'nl']],[GEWOON,['gebied'=>'nl']],[GEWOON,['gebied'=>'straal','lat'=>'51.9','lon'=>'4.5','km'=>'150']],[GEWOON,['gebied'=>'straal']],
  ['ffffffff-1111-4222-8333-444455556666',['gebied'=>'nl']],[LAND,['gebied'=>'regio']],[GEWOON,['gebied'=>'nl','regios'=>'17']]] as [$id,$q]){
  $r=vraag($q,$id); $naam=json_encode([$id,$q]);
  t($r['status']===200,"gewoon 200 $naam");
  t($zonder($r['body'])===$zonder($regio['body']),"gewoon toestel krijgt exact de regio $naam");
  t(($r['headers']['Cache-Control']??'')==='private, no-store',"met gebied nooit cachebaar $naam");
}
foreach([[GEWOON,['gebied'=>'nl','landelijk'=>'1']],[null,['gebied'=>'straal','landelijk'=>'1','bbox'=>'4,51.5,5,52.5']]] as [$id,$q]){
  $r=vraag($q,$id); $verwacht=isset($q['bbox'])?$regioBb:$regioL;
  t($zonder($r['body'])===$zonder($verwacht['body']),'gewoon toestel met landelijk=1 en gebied: zoals landelijk=1 nu '.json_encode($q));
}

// A device with nationwide access.
$nl=vraag(['gebied'=>'nl'],LAND);
t($nl['status']===200&&$ids($nl)===['apd-1','apd-2','rdam-1','gron-1','lijn-1'],'nl: alles');
t(($nl['headers']['Cache-Control']??'')==='private, no-store','nl: private, no-store');
t($nl['body']['items'][2]['landelijk']===true&&!isset($nl['body']['items'][0]['landelijk']),'nl: landelijk-markering alleen buiten de regio');
t($ids($nl,'gepland')===['apd-g','utr-g']&&$ids($nl,'flitsers')===['osm:1','osm:2'],'nl: gepland en flitsers van heel Nederland');
t($nl['body']['gebied']===['soort'=>'nl']&&$nl['body']['landelijk']===true,'nl: gebied in het antwoord');
$st=vraag(['gebied'=>'straal','lat'=>'51.92','lon'=>'4.47','km'=>'10'],LAND);
t($ids($st)===['rdam-1']&&$ids($st,'gepland')===[]&&$ids($st,'flitsers')===[],'straal Rotterdam 10 km');
$st=vraag(['gebied'=>'straal','lat'=>'52.30','lon'=>'5.96','km'=>'5'],LAND);
t(in_array('lijn-1',$ids($st),true)&&!in_array('rdam-1',$ids($st),true),'straal raakt een lijn');
$st=vraag(['gebied'=>'straal','lat'=>'52.2','lon'=>'5.95','km'=>'999'],LAND); t($st['body']['gebied']['km']==150,'km maximaal 150');
$st=vraag(['gebied'=>'straal','lat'=>'52.2','lon'=>'5.95'],LAND); t($st['body']['gebied']['km']==25,'km standaard 25');
$f=vraag(['gebied'=>'straal','lon'=>'5.9'],LAND); t($f['status']===400&&($f['headers']['Cache-Control']??'')==='private, no-store','straal zonder lat: 400');
// regios= (safety regions, landelijk.php): Rotterdam-Rijnmond is 17, the working area counts as 6.
$r=vraag(['gebied'=>'nl','regios'=>'17'],LAND); t($ids($r)===['rdam-1'],'regios=17: alleen Rotterdam');
$r=vraag(['gebied'=>'nl','regios'=>'6'],LAND); t($ids($r)===['apd-1','apd-2','lijn-1'],'regios=6: het werkgebied (en de lijn die erin eindigt)');
// The motorway picture is not touched.
$w=vraag(['gebied'=>'nl'],LAND,'/v1/verkeer/weg'); t($w['status']!==200||!isset($w['body']['gebied']),'/v1/verkeer/weg ongewijzigd');
echo "verkeer-gebied ok\n";
