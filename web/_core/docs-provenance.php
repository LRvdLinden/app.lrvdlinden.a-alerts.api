<?php
declare(strict_types=1);
/** A-Alerts endpoint provenance and visual media map; no tokens or connection secrets. */
function docsSourceIds(array $endpoint): array {
 $path=(string)$endpoint['path'];
 $group=(string)$endpoint['group'];
 // Every API response ultimately reads its own MySQL state or own API configuration,
 // but references here show the original upstream(s), not a claim of live ingestion.
 // Map layers 2.1.1 (16-12-2026).
 // Databronnen 2.1.1.
 if(str_starts_with($path,'/v1/police/news')||str_starts_with($path,'/v1/police/missing')||str_starts_with($path,'/v1/police/wanted'))return ['politie','politie_rss','mysql'];
 if(str_starts_with($path,'/v1/police/crime-map'))return ['politie_mik'];
 if(str_starts_with($path,'/v1/police/regions')||$path==='/v1/regions')return ['cbs_gebieden','cbs_politie','mysql'];
 if(str_starts_with($path,'/v1/police'))return ['cbs_politie','pdok','mysql'];
 if(str_starts_with($path,'/v1/fire'))return ['nipv','osm_posten','mysql'];
 if(str_starts_with($path,'/v1/ambulance'))return ['ambulancezorg','osm_posten','mysql'];
 if(str_starts_with($path,'/v1/emergency-services'))return ['politie','osm_posten','mysql'];
 if(str_starts_with($path,'/v1/safety-regions'))return ['vnog','veiligheidsregios','mysql'];
 if(str_starts_with($path,'/v1/helicopters/statistics')||str_starts_with($path,'/v1/helicopters/trends'))return ['adsb','p2000','mysql'];
 if(str_starts_with($path,'/v1/statistics')||str_starts_with($path,'/v1/incidents')||str_starts_with($path,'/v1/admin'))return ['p2000','cbs_politie','politie','vnog','mysql'];
 if($path==='/v1/posten')return ['osm_posten','ndw_bruggen','p2000','mysql'];
 if($path==='/v1/natuurbrand')return ['natuurbrand','mysql'];
 if(str_starts_with($path,'/v1/stookwijzer'))return ['stookwijzer','pdok','mysql'];
 if(str_starts_with($path,'/v1/bliksem'))return ['bliksem','mysql'];
 if(str_starts_with($path,'/v1/radar/frame')||$path==='/v1/radar')return ['knmi_radar','knmi_radar_forecast'];
 if(str_starts_with($path,'/v1/content'))return ['site'];
 if(str_contains($path,'/verloop'))return ['p2000','koyeb_p2000','mysql'];
 if(str_contains($path,'/routes'))return ['p2000','applemaps','pdok','mysql'];
 if(str_contains($path,'/pand'))return ['p2000','pdok','mysql'];
 if(str_contains($path,'/weather'))return ['weatherkit','mysql'];
 if(str_contains($path,'/meldingen/')||$path==='/v1/meldingen')return ['p2000','koyeb_p2000','mysql'];
 if(str_contains($path,'/waarschuwingen')||$group==='Waarschuwingen')return ['nlalert','burgernet','amber','knmi','vnog','mysql'];
 if($path==='/v1/nieuws/foto/{md5}')return ['politie','nieuws112','site','mysql'];
 if(str_contains($path,'/nieuws'))return ['politie','nieuws112','knmi','burgernet','amber','mysql'];
 if(str_contains($path,'/helikopters')||$path==='/v1/lucht')return ['adsb','mysql'];
 if(str_contains($path,'/radar'))return ['knmi_radar','mysql'];
 if(str_contains($path,'/kaart.png'))return ['mapkit','mysql'];
 if(str_contains($path,'/mapkit-token'))return ['mapkit'];
 if(str_contains($path,'/verkeer/weg')||str_contains($path,'/verkeer/drip'))return ['ndw','pdok','mysql'];
 if(str_contains($path,'/verkeer'))return ['ndw','mysql'];
 if(str_contains($path,'/posten'))return ['p2000','applemaps','mysql'];
 if($path==='/v1/veiligheidsregios')return ['pdok','site'];
 if(str_contains($path,'/uitleg'))return ['p2000','site','mysql'];
 if(str_contains($path,'/veiligheidsregio'))return ['vnog','site','mysql'];
 if(str_contains($path,'/locaties'))return ['site','mysql'];
 if(str_contains($path,'/devices')||str_contains($path,'/push')||str_contains($path,'/toestel'))return ['apns','fcm','mysql'];
 if(str_contains($path,'/status')||str_contains($path,'/health')||$path==='/')return ['mysql','p2000','koyeb_p2000'];
 if(str_contains($path,'/bronnen'))return ['mysql'];
 if($group==='Registratie & push')return ['site','apns','fcm','mysql'];
 if($group==='Beheer')return ['site','mysql'];
 return ['site','mysql'];
}
function docsMediaFor(array $endpoint):array {
 $path=(string)$endpoint['path'];$group=(string)$endpoint['group'];
 if($group==='Meldingen')return [
  ['file'=>'/images/website/icon_brandweer.png','label'=>'Brandweer'],
  ['file'=>'/images/website/marker_ambulance.png','label'=>'Ambulancemarker'],
  ['file'=>'/images/website/marker_politie.png','label'=>'Politiemarker'],
  ['file'=>'/images/website/marker_traumaheli.png','label'=>'Traumahelimarker'],
 ];
 if($group==='Waarschuwingen')return [
  ['file'=>'/images/website/icon_nlalert.png','label'=>'NL-Alert'],
  ['file'=>'/images/website/icon_burgernet.png','label'=>'Burgernet'],
  ['file'=>'/images/website/icon_amber.png','label'=>'AMBER Alert'],
  ['file'=>'/images/website/icon_knmi.png','label'=>'KNMI'],
  ['file'=>'/images/website/icon_vnog.png','label'=>'VNOG'],
 ];
 if($group==='Nieuws')return [
  ['file'=>'/images/website/nieuws/politie-brand.webp','label'=>'Politiebericht'],
  ['file'=>'/images/website/nieuws/112-brand-1.webp','label'=>'112nieuws'],
  ['file'=>'/images/website/icon_knmi.png','label'=>'KNMI-nieuws'],
 ];
 if($group==='Luchtvaart')return [
  ['file'=>'/images/aircraft/heli_lifeliner_ec135.svg','label'=>'Lifeliner EC135'],
  ['file'=>'/images/aircraft/heli_politie_aw139.svg','label'=>'Zulu AW139'],
  ['file'=>'/images/aircraft/trauma_geel.svg','label'=>'Buitenlandse traumaheli (geel)'],
  ['file'=>'/images/aircraft/trauma_rood.svg','label'=>'Buitenlandse traumaheli (rood)'],
  ['file'=>'/images/aircraft/kustwacht_aw189.svg','label'=>'Kustwacht AW189'],
  ['file'=>'/images/aircraft/chinook.svg','label'=>'Chinook'],
  ['file'=>'/images/aircraft/apache.svg','label'=>'Apache'],
 ];
 if($group==='Weer & kaarten')return [
  ['file'=>'/images/website/icon_knmi.png','label'=>'KNMI'],
  ['file'=>'/images/website/marker_brandweer.png','label'=>'Kaartmarker'],
  ['file'=>'/images/aircraft/heli_lifeliner_ec135.svg','label'=>'Helikoptersymbool'],
 ];
 if($group==='Geografie')return [
  ['file'=>'/images/website/marker_brandweer.png','label'=>'Brandweermarker'],
  ['file'=>'/images/website/marker_ambulance.png','label'=>'Ambulancemarker'],
  ['file'=>'/images/website/marker_vnog.png','label'=>'VNOG-marker'],
 ];
 if($group==='Verkeer')return [
  ['file'=>'/images/website/verkeer_file.png','label'=>'File'],
  ['file'=>'/images/website/verkeer_ongeval.png','label'=>'Ongeval'],
  ['file'=>'/images/website/verkeer_werk.png','label'=>'Werkzaamheden'],
  ['file'=>'/images/website/verkeer_flitser.png','label'=>'Flitser'],
 ];
 return [['file'=>'/images/website/aalerts-icon-180.png','label'=>'A-Alerts']];
}
