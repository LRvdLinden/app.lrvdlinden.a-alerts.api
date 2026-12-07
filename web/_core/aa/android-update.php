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

/**
 * New version in the App Store, per platform: a-alerts.nl/downloads/apple.json ({ios, macos}, written by the workflow
 * "App Store-versie" as soon as App Store Connect says "Ready for Distribution"). One push to the iPhones/iPads (ios)
 * or the Macs (macos) on an older build; tap opens the App Store. The first version seen per platform is only noted,
 * no push, so switching this on does not send the version that was already live.
 */
const AA_APPLE_JSON='https://a-alerts.nl/downloads/apple.json';
function aaAppleUpdateTick(int $now): array {
  $last=(int)(aaKvGet('apple_update_check')??0);
  if($now-$last<10*60000)return ['check'=>false];
  aaKvSet('apple_update_check',(string)$now);
  $ch=curl_init(AA_APPLE_JSON.'?t='.$now);
  curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>true,CURLOPT_TIMEOUT=>15,CURLOPT_USERAGENT=>'A-Alerts apple-update']);
  $body=curl_exec($ch); $st=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
  if($st===404)return ['check'=>true,'nieuw'=>false];
  if($st!==200)return ['check'=>true,'fout'=>'apple.json HTTP '.$st];
  $info=json_decode((string)$body,true); if(!is_array($info))return ['check'=>true,'fout'=>'apple.json onleesbaar'];
  $uit=['check'=>true];
  foreach(['ios'=>'iPhone en iPad','macos'=>'Mac'] as $pf=>$naam){
    $p=$info[$pf]??null; if(!is_array($p))continue;
    $versie=trim((string)($p['version']??'')); $build=(int)($p['build']??0); $url=(string)($p['url']??'');
    if(!preg_match('/^\d+(\.\d+){1,3}$/',$versie)||$build<1||!str_starts_with($url,'https://apps.apple.com/'))continue;
    $sleutel="{$versie} ({$build})"; $kv="apple_update_gepusht:$pf"; $vorige=aaKvGet($kv);
    if($vorige===$sleutel)continue;
    aaKvSet($kv,$sleutel);
    if($vorige===null){ $uit[$pf]=['basis'=>$sleutel]; continue; }
    $tokens=[];
    foreach(aaActiveDevices() as $d){
      if(aaIsFcmToken((string)$d['token'])||empty($d['enabled'])||($d['platform']??'ios')!==$pf)continue;
      if(preg_match('/\((\d+)\)/',(string)($d['app_version']??''),$m)&&(int)$m[1]>=$build)continue;
      $tokens[]=$d['token'];
    }
    $id="broadcast:apple:$pf:$versie";
    aaKvSet($id,aaJson([
      'title'=>"A-Alerts $versie (build $build) voor $naam",
      'body'=>'Er staat een nieuwe versie klaar in de App Store. Tik om bij te werken.',
      'en'=>['title'=>"A-Alerts $versie (build $build) for ".($pf==='ios'?'iPhone and iPad':'Mac'),'body'=>'A new version is ready in the App Store. Tap to update.'],
      'url'=>$url,'apple'=>['platform'=>$pf,'versie'=>$versie,'build'=>$build],'plaatsen'=>[],'ontvangers'=>count($tokens),
    ]));
    if($tokens)aaQueue($id,$tokens);
    $uit[$pf]=['versie'=>$sleutel,'toestellen'=>count($tokens)];
  }
  aaKvSet('apple_update_laatst',aaJson($uit+['at'=>aaIso($now)]));
  return $uit;
}
