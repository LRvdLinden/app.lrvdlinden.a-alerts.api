<?php
declare(strict_types=1);
// subdienst (2.1.1): KNRM and bridge alerts get a new field subdienst (knrm | brug | null) in /v1/meldingen (list, detail,
// gebied=nl/straal, all through aaMeldingAPI) and an extra key in the push payload. dienst and every other field stay exactly
// as they were (the Homey app and older apps read them). The expected old output comes from the code before this change.
putenv('AALERTS_KEY'); putenv('PUSH_ACTIEF');
require __DIR__.'/../web/_core/aa/meldingen.php';
require __DIR__.'/../web/_core/aa/push.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$rij=fn(string $g,string $dienst,string $tekst,array $eenheden=[],int $land=0)=>['guid'=>$g,'title'=>$tekst,'full_melding'=>'P 1 '.$tekst,'dienst'=>$dienst,'prioriteit'=>'P1',
  'datum'=>1765871700000,'locatie'=>'Strand','lat'=>52.1,'lon'=>4.27,'stad'=>'Scheveningen','regio'=>'Haaglanden','capcode'=>'1234567','categorie'=>null,'grip'=>null,'opschaling'=>null,
  'eenheden'=>json_encode($eenheden),'voertuigen'=>'[]','link'=>'https://a-alerts.nl/x','views'=>0,'incident'=>null,'vlaggen'=>'','landelijk'=>$land];
$rijen=require __DIR__.'/subdienst-rijen.php';
$verwacht=json_decode((string)file_get_contents(__DIR__.'/subdienst-verwacht.json'),true);
foreach($rijen as [$r,$sd]){
  $api=aaMeldingAPI($r); $oud=$verwacht['api'][$r['guid']];
  t(array_key_exists('subdienst',$api)&&$api['subdienst']===$sd,"subdienst {$r['guid']}: ".var_export($api['subdienst'],true));
  // persalarm (2.1.1 databronnen) is another additive field: a bool, the rest stays the same.
  t(is_bool($api['persalarm']??null),"persalarm bool {$r['guid']}"); unset($api['persalarm']);
  unset($api['subdienst']); t($api===$oud,"overige velden ongewijzigd: {$r['guid']}");
  t($api['dienst']===$r['dienst'],"dienst ongewijzigd: {$r['guid']}");
  $p=aaPayloadFor($r,'nl'); $po=$verwacht['push'][$r['guid']];
  t(($p['subdienst']??null)===$sd,"push subdienst {$r['guid']}");
  unset($p['subdienst']); t(json_encode($p)===json_encode($po),"push verder ongewijzigd: {$r['guid']}");
  if($sd===null)t(!array_key_exists('subdienst',aaPayloadFor($r,'nl')),"push zonder extra key: {$r['guid']}");
}
echo "PASS: subdienst knrm/brug erbij, dienst en overige velden ongewijzigd\n";
