<?php
// Fixture alerts for test/subdienst.php: [row, expected subdienst].
return [
  [$rij('k1','kustwacht','KNRM Scheveningen alarm persoon te water'),'knrm'],
  [$rij('k2','kustwacht','Reddingboot uitruk Hoek van Holland'),'knrm'],
  [$rij('k3','onbekend','Alarmering RB 12 vaartuig in problemen'),'knrm'],
  [$rij('k4','kustwacht','Boot vermist bij strand'),'knrm'],
  [$rij('k5','brandweer','Waterongeval persoon te water',[['code'=>'1500999','naam'=>'KNRM Katwijk']]),'knrm'],
  [$rij('k6','onbekend','Uitruk RMV-WSC Noordwijk'),'knrm'],
  [$rij('b1','onbekend','Brugwachter gevraagd Wilhelminabrug'),'brug'],
  [$rij('b2','onbekend','Storing brug Zwolle-IJsselkanaal'),'brug'],
  [$rij('b3','onbekend','Brugbediening defect Spaarndam'),'brug'],
  [$rij('n1','brandweer','Brand woning Brugstraat Apeldoorn'),null],
  [$rij('n2','brandweer','Ongeval wegvervoer op brug A1'),null],
  [$rij('n3','brandweer','Boot te water gelaten oefening'),null],
  [$rij('n4','ambulance','A1 Ambulance Kerkstraat'),null],
  [$rij('n5','kustwacht','Kustwacht helikopter inzet',[],1),null],
];
