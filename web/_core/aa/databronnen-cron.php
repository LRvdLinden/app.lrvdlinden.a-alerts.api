<?php
declare(strict_types=1);
/**
 * Cron "databronnen" (every 5 minutes, php databronnen.php): every source that is due, each on its own (a failing source never
 * stops the others), the open historical import of Politie Open Data in pieces, withdrawn cases, housekeeping and the pushes.
 */
require_once __DIR__.'/databronnen-overig.php';
require_once __DIR__.'/databronnen-stat.php';

function aaDbCron(int $budget=160): array {
  $t0=microtime(true); $now=aaNow(); $uit=[];
  aaDbKv('dbcron_at',(string)$now);
  if((int)(aaKvGet('dbvr_tabel')??0)<$now-AA_DB_DAG){ try{ aaDbVrTabel(); aaDbKv('dbvr_tabel',(string)$now); }catch(Throwable $e){ $uit['vr_tabel']=$e->getMessage(); } }
  // Fast sources first (messages), then the heavy ones.
  $volgorde=['politie_api','politie_rss']; foreach(array_keys(aaDbRegister()) as $id)if(preg_match('/^vr\d\d$/',$id))$volgorde[]=$id;
  array_push($volgorde,'helikopters','politie_bureaus','osm_posten','politie_open_data');
  foreach($volgorde as $id){
    if(microtime(true)-$t0>$budget){ $uit[$id]='later'; continue; }
    $b=aaDbBron($id); if(!$b)continue;
    $open=false; if($id==='politie_open_data'){ require_once __DIR__.'/databronnen-politie.php'; $open=(bool)aaPolWachtrij(); }
    if(!aaDbDue($b,$now)&&!($open&&$b['actief'])){ continue; }
    $fn=aaDbSyncFunctie($b); if(!$fn)continue;
    if($id==='politie_open_data'&&!aaDbDue($b,$now))$fn=fn($b)=>aaPolSync($b,false); // only work on the queue
    $r=aaDbSync($id,'sync',$fn); $uit[$id]=$r['ok']?('ok +'.$r['nieuw'].' ~'.$r['gewijzigd']):('fout: '.$r['fout']);
  }
  // The kind of each aircraft id (for the flight statistics) from the shared ADS-B picture, every run.
  try{ aaDbHeliMetaBijwerken(); }catch(Throwable $e){ $uit['heli_meta']='fout: '.$e->getMessage(); }
  if(microtime(true)-$t0<$budget){ try{ $uit['ingetrokken']=aaDbControleerIngetrokken(); }catch(Throwable $e){ $uit['ingetrokken']='fout: '.$e->getMessage(); } }
  if((int)gmdate('i')<5){ try{ aaDbOpruimen($now); }catch(Throwable $e){ $uit['opruimen']='fout: '.$e->getMessage(); } }
  if(in_array(setting('PUSH_ACTIEF'),['1','eigen'],true)){ try{ require_once __DIR__.'/push.php'; $uit['push']=aaDrain(200); }catch(Throwable $e){ $uit['push']='fout: '.$e->getMessage(); } }
  aaDbKv('dbcron_rapport',aaJson(['at'=>aaIso(aaNow()),'duur_s'=>round(microtime(true)-$t0,1)]+$uit));
  return $uit;
}
/** Hourly: caches, old logs and withdrawn messages (statistics and active messages stay). */
function aaDbOpruimen(int $now): void {
  $d=aaDb();
  $d->prepare("DELETE FROM kv WHERE `key` LIKE 'dbstat:%' AND at < ?")->execute([$now-AA_DB_DAG]);
  $d->prepare("DELETE FROM kv WHERE (`key` LIKE 'dbpush:%' OR `key` LIKE 'dbimport:%') AND at < ?")->execute([$now-7*AA_DB_DAG]);
  $d->prepare('DELETE FROM databron_fout WHERE at < ?')->execute([$now-90*AA_DB_DAG]);
  $d->prepare('DELETE FROM databron_sync WHERE start < ?')->execute([$now-90*AA_DB_DAG]);
  // Withdrawn wanted/missing cases: gone from the lists at once, removed completely after 30 days.
  $d->prepare("DELETE FROM bericht WHERE status = 'ingetrokken' AND COALESCE(bijgewerkt, eerst_gezien) < ?")->execute([$now-30*AA_DB_DAG]);
  $d->prepare("DELETE FROM bericht WHERE soort IN ('nieuws','incident') AND COALESCE(bijgewerkt, gepubliceerd) < ?")->execute([$now-365*AA_DB_DAG]);
}
