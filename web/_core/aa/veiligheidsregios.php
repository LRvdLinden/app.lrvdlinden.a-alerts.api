<?php
declare(strict_types=1);
/**
 * GET /v1/veiligheidsregios: the 25 safety regions as a map layer (number, name, fixed colour, label point, simplified borders).
 * The data file is made by tools/veiligheidsregios_maken.py from the CBS gebiedsindelingen (PDOK); it changes at most once a year,
 * so the answer is cached for a day with an ETag (If-None-Match gives 304 without a body).
 */
const AA_VR_BESTAND=__DIR__.'/data/veiligheidsregios.json';

/** The data as an array (for tests and other modules). */
function aaVeiligheidsregios(): array { return json_decode((string)file_get_contents(AA_VR_BESTAND),true)?:['regios'=>[]]; }

function aaVeiligheidsregiosRoute(): never {
  $etag='"vr-'.substr((string)md5_file(AA_VR_BESTAND),0,16).'"';
  $extra=['Cache-Control'=>'public, max-age=86400','ETag'=>$etag];
  $vraag=trim((string)($_SERVER['HTTP_IF_NONE_MATCH']??''));
  if($vraag!==''&&in_array($etag,array_map('trim',explode(',',$vraag)),true))aaReply(304,null,$extra);
  http_response_code(200);
  header('Content-Type: application/json; charset=utf-8');
  header('Access-Control-Allow-Origin: *');
  header('Access-Control-Allow-Headers: content-type, authorization, x-aalerts-token, if-none-match'); header('Access-Control-Expose-Headers: ETag');
  header('Access-Control-Allow-Methods: GET, OPTIONS');
  header('X-AAlerts-Bron: eigen');
  foreach($extra as $k=>$v)header($k.': '.$v);
  readfile(AA_VR_BESTAND);
  exit;
}
