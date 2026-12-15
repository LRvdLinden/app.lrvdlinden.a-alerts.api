<?php
declare(strict_types=1);
// "Wat betekent deze melding?" (aa/uitleg.php): kind, abbreviations and pieces of real pager texts, without database or network.
require __DIR__.'/../web/_core/aa/uitleg.php';
function t(bool $ok,string $naam):void{ if(!$ok){fwrite(STDERR,"FAIL: $naam\n");exit(1);} }
$tcap=['Bevelvoerder beroeps (Apeldoorn Centrum)','Kazernetechniek (Apeldoorn Centrum)','Bemanning TS beroeps (Apeldoorn Centrum)'];
$mk=fn(string $tekst,string $dienst='brandweer',?string $loc=null,array $units=[])=>['guid'=>'x','title'=>$tekst,'full_melding'=>$tekst,'dienst'=>$dienst,'locatie'=>$loc,
  'eenheden'=>array_map(fn($n)=>['code'=>'0804406','naam'=>$n],$units)];
$soort=fn(string $tekst,string $dienst='brandweer',?string $loc=null)=>aaUitlegMaak($mk($tekst,$dienst,$loc))['soort'];

// The learned code map: which unit comes with a code.
$rijen=[];
for($i=0;$i<5;$i++)$rijen[]=['full_melding'=>"P 2 BON-01 Nacontrole Straat Apeldoorn 062631",'eenheden'=>json_encode(array_map(fn($n)=>['naam'=>$n],$tcap))];
$rijen[]=['full_melding'=>"P 1 BON-01 Reanimatie Straat Apeldoorn 062651",'eenheden'=>[['naam'=>'Bemanning HW (Apeldoorn Centrum)'],['naam'=>'Kazernetechniek (Apeldoorn Centrum)']]];
$rijen[]=['full_melding'=>"P 1 BON-01 BR woning Straat Apeldoorn 069801",'eenheden'=>[['naam'=>'Team Brandonderzoek'],['naam'=>'Infocode middel incident']]];
$map=aaUitlegCodesUit($rijen);
t(($map['062631']??'')==='TS beroeps Apeldoorn Centrum','062631 is de TS beroeps');
t(($map['062651']??'')==='HW Apeldoorn Centrum','062651 is de hoogwerker');
t(!isset($map['069801']),'gelijkspel tussen losse eenheden geeft geen naam');

// The contract example.
$tekst='P 1 BON-03 Stank/hind. lucht (gaslucht) (binnen) Prof. Einthovenstraat Apeldoorn 062641';
$u=aaUitlegMaak($mk($tekst,'brandweer','Prof. Einthovenstraat'),['062641'=>'TS Apeldoorn Centrum']);
t($u['soort']['titel']==='Stankoverlast: gaslucht binnen','titel met varianten');
t($u['soort']['groep']==='Milieu en gevaarlijke stoffen'&&$u['soort']['dienst']==='brandweer','groep en dienst');
t(str_contains($u['soort']['uitleg'],'binnen een gaslucht'),'uitleg voor gaslucht binnen');
t($u['soort']['titel_en']==='Unpleasant smell: gas smell indoors','Engelse titel');
t(implode('',array_column($u['delen'],'t'))===$tekst,'delen vormen samen de tekst');
t(array_column($u['afkortingen'],'id')===['p1','bon03','hind','cap062641'],'afkortingen in volgorde');
t($u['delen'][0]===['t'=>'P 1','id'=>'p1']&&$u['delen'][2]===['t'=>'BON-03','id'=>'bon03'],'prioriteit en meldkamercode als deel');
t(str_contains($u['afkortingen'][3]['uitleg'],'TS Apeldoorn Centrum'),'capcode met eenheid');
t(str_contains($u['afkortingen'][1]['uitleg'],'Oost-Nederland'),'BON is Meldkamer Oost-Nederland');
t(isset($u['bron'],$u['bron_en']),'bron');
foreach($u['delen'] as $d)if(isset($d['id']))t(in_array($d['id'],array_column($u['afkortingen'],'id'),true),'ieder id staat in afkortingen');

// Recognition of the common kinds from the last weeks.
foreach([
  ['P 2 BON-03 Nacontrole Rentmeestersveld Apeldoorn 063231','nacontrole'],
  ['P 1 BON-05 BR woning Fortunalaan Apeldoorn 062631','br-woning'],
  ['P 2 BON-02 OMS brandmelding Hietveld Het Gebouw 5 Stoppelbergweg Beekbergen 062941','oms'],
  ['P 2 BON-03 OMS handmelder Bloezem Woonzorg bv Villa Kerschoten Kelvinstraat Apeldoorn 062631','oms-handmelder'],
  ['P 1 BON-03 OMS gev. stof Grolleman Coldstore Ecofactorij Apeldoorn 063331','oms-gevstof'],
  ['P 1 BON-06 Ongeval wegvervoer Eerbeekseweg De Steek Loenen 069991 063141','ongeval-wegvervoer'],
  ['P 2 BON-06 Liftopsluiting Koning Lodewijklaan Apeldoorn 062631','liftopsluiting'],
  ['P 2 BON-03 Ass. Ambu (tilassistentie) Pieter Saenredamstraat Apeldoorn 062631','ass-ambu'],
  ['P 2 BON-02 Ass. Politie (tilassistentie) Mauvestraat Apeldoorn 062631','ass-politie'],
  ['P 1 BON-06 Reanimatie Veenhuizerweg Apeldoorn 062631','reanimatie-brw'],
  ['P 2 BON-01 Stormschade De Visserstraat Apeldoorn 062651','stormschade'],
  ['P 3 BON-04 Wateroverlast Laan van Orden Apeldoorn 062631','wateroverlast'],
  ['P 2 BON-01 CO-melder Blekemeer Uddel 062541','co-melder'],
  ['P 2 BON-07 Brandgerucht Koninginnelaan Apeldoorn 062631','brandgerucht'],
  ['P 1 BON-12 BR wegvervoer (vrachtauto) A1 Re 79,8 Ugchelen 062541','br-wegvervoer'],
  ['P 2 BON-01 BR berm/bosschage Beatrijsgaarde Apeldoorn 063231','br-buiten'],
  ['P 2 BON-04 BR container Mgr. Nolensstraat Apeldoorn 062631','br-container'],
  ['P 3 BON-08 Dienstverlening (deur openen) Wilhelmina Druckerstraat Apeldoorn 062631','dienstverlening'],
  ['P 2  Herbezet./kazerneren (herbezetting) Kazerne Apeldoorn Centrum Ber. Vosselmanstraat Apeldoorn','herbezetting'],
  ['P 3  Contact MKB (Coord. MKB) Meldkamer Oost-Nederland Europaweg Apeldoorn','contact'],
  ['P 1 BON-02 Dier te water Kanaal Noord Apeldoorn 062631','dier-water'],
  ['P 1 BON-02 Persoon te water Kanaal Noord Apeldoorn 062631','persoon-water'],
  ['P 1 BON-02 Gaslekkage (binnen) Hoofdstraat Apeldoorn 062631','gaslekkage'],
] as [$tx,$id]){ $s=$soort($tx); t(($s['id']??null)===$id,"$tx -> $id (kreeg ".($s['id']??'null').")"); }
t($soort('Aanrijding letsel A50 Re 208,2 Apeldoorn 236192','politie')['id']==='aanrijding-letsel','politie: aanrijding letsel');
t($soort('Graag contact OC Apeldoorn GMS 225433','politie')['id']==='contact','politie: contactverzoek');
t($soort('A1 Ambu 06122 - Ugchelen Rit 386255','ambulance')===null,'gewone ambulancerit: geen soort');
t($soort('A2 Ambu 06104 VWS Apeldoorn Rit 385001','ambulance')['id']==='vws','VWS');

// Specific titles: variants, fire size and a cancelled alert.
t($soort('P 1 BON-02 (Kleine BR) BR woning (schoorsteen) Deventerstraat Apeldoorn 062651 062631')['titel']==='Woningbrand: schoorsteen (kleine brand)','schoorsteen, kleine brand');
t($soort('P 1 BON-04 (Middel BR) BR logies Keizerskroon De Hotel Koningstraat Apeldoorn 062651')['titel']==='Brand in een hotel of logiesgebouw (middelbrand)','middelbrand');
$s=$soort('P 2 (Intrekken Alarm Brw) OMS brandmelding Oranjeborg Loenen Beekbergerweg Loenen');
t($s['titel']==='Ingetrokken: Automatische brandmelding'&&str_contains($s['uitleg'],'ingetrokken'),'ingetrokken alarm');

// Unit codes only at the end, never a GMS or ride number; A1 as motorway is no priority.
t(aaUitlegCodesInTekst('Graag contact OC Apeldoorn GMS 025433')===[],'GMS-nummer is geen capcode');
t(aaUitlegCodesInTekst('Aanrijding letsel A50 Re 208,2 Apeldoorn 236192')===[],'politienummer is geen capcode');
$u=aaUitlegMaak($mk('P 1 BON-12 BR wegvervoer (vrachtauto) A1 Re 79,8 Ugchelen 062541'));
t(!in_array('a1',array_column($u['afkortingen'],'id'),true)&&in_array('re',array_column($u['afkortingen'],'id'),true),'A1 is hier de snelweg');
// Without the code map, a single code takes the unit from the alert itself.
$u=aaUitlegMaak($mk('P 2 BON-03 Nacontrole Dennenkamp Apeldoorn 062631','brandweer','Dennenkamp',$tcap));
t(str_contains(end($u['afkortingen'])['uitleg'],'TS beroeps Apeldoorn Centrum'),'eenheid uit de melding zelf');
// A word that is the kind itself is not listed again.
t(!in_array('liftopsluiting',array_column(aaUitlegMaak($mk('P 2 BON-06 Liftopsluiting Koning Lodewijklaan Apeldoorn 062631'))['afkortingen'],'id'),true),'soortwoord niet dubbel');
// Text without full_melding falls back to the title; the pieces always join to the text.
$u=aaUitlegMaak(['title'=>'Ambu 06122 - Ugchelen Rit 386255','full_melding'=>null,'dienst'=>'ambulance','eenheden'=>[]]);
t(implode('',array_column($u['delen'],'t'))==='Ambu 06122 - Ugchelen Rit 386255'&&$u['soort']===null,'terugval op titel');
// Every kind has a known group and texts in both languages.
$g=aaUitlegGroepen(); $ids=[];
foreach(aaUitlegSoorten() as $s){ t(isset($g[$s[2]])&&$s[3]!==''&&$s[4]!==''&&$s[5]!==''&&$s[6]!==''&&$s[7],'soort '.$s[0].' compleet'); foreach($s[7] as $re)t(@preg_match($re,'')!==false,'regex '.$s[0]); $ids[$s[0]]=true; }
echo 'PASS: uitleg ('.count($ids)." soorten)\n";
