<?php
declare(strict_types=1);
/**
 * New Android version: one push to every Android device with push on, "A-Alerts 2.0.7 (build 104) voor Android",
 * tap opens the APK download. Read from a-alerts.nl/downloads/android.json (written by the Android build), checked
 * every 10 minutes from the status cron. Only a new versionName gives a push, not a rebuild of the same version;
 * devices that already run this build or newer are skipped.
 */
require_once __DIR__.'/push.php';

const AA_ANDROID_JSON='https://a-alerts.nl/downloads/android.json';

function aaAndroidUpdateTick(int $now): array {
  $r=aaAndroidUpdateCheck($now);
  if(!empty($r['check']))aaKvSet('android_update_laatst',aaJson($r+['at'=>aaIso($now)]));
  return $r;
}
function aaAndroidUpdateCheck(int $now): array {
  $last=(int)(aaKvGet('android_update_check')??0);
  if($now-$last<10*60000)return ['check'=>false];
  aaKvSet('android_update_check',(string)$now);
  $get=function(string $url,bool $head=false){ $ch=curl_init($url);
    curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_TIMEOUT=>15,CURLOPT_NOBODY=>$head,CURLOPT_USERAGENT=>'A-Alerts android-update']);
    $b=curl_exec($ch); $st=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch); return [$st,$b]; };
  [$st,$body]=$get(AA_ANDROID_JSON.'?t='.$now);
  if($st!==200)return ['check'=>true,'fout'=>'android.json HTTP '.$st];
  $info=json_decode((string)$body,true);
  $versie=is_array($info)?trim((string)($info['version']??'')):''; $build=(int)($info['build']??0); $url=(string)($info['url']??'');
  if(!preg_match('/^\d+(\.\d+){1,3}$/',$versie)||$build<1||!str_starts_with($url,'https://a-alerts.nl/'))return ['check'=>true,'fout'=>'android.json onvolledig'];
  if(aaKvGet('android_update_gepusht')===$versie)return ['check'=>true,'nieuw'=>false,'versie'=>$versie];
  // The APK must really be there before anyone is sent to it.
  [$apk]=$get($url,true);
  if($apk!==200)return ['check'=>true,'fout'=>'APK HTTP '.$apk];

  $tokens=[];
  foreach(aaActiveDevices() as $d){
    if(!aaIsFcmToken((string)$d['token'])||empty($d['enabled']))continue;
    // "2.0.6 (97)": the build between brackets; a device that already has this build or newer gets nothing.
    if(preg_match('/\((\d+)\)/',(string)($d['app_version']??''),$m)&&(int)$m[1]>=$build)continue;
    $tokens[]=$d['token'];
  }
  $id='broadcast:android:'.$versie;
  aaKvSet($id,aaJson([
    'title'=>"A-Alerts $versie (build $build) voor Android",
    'body'=>'Er staat een nieuwe versie van de app klaar. Tik om de APK te downloaden en te installeren.',
    'en'=>['title'=>"A-Alerts $versie (build $build) for Android",'body'=>'A new version of the app is ready. Tap to download and install the APK.'],
    'url'=>$url,'android'=>['versie'=>$versie,'build'=>$build],'plaatsen'=>[],'ontvangers'=>count($tokens),
  ]));
  if($tokens)aaQueue($id,$tokens);
  aaKvSet('android_update_gepusht',$versie);
  return ['check'=>true,'nieuw'=>true,'versie'=>$versie,'build'=>$build,'toestellen'=>count($tokens)];
}
