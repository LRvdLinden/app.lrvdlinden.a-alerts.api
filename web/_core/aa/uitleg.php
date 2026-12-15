<?php
declare(strict_types=1);
/**
 * GET /v1/meldingen/{guid}/uitleg: "Wat betekent deze melding?"
 *
 * soort        the kind of alert, following the national alert classification of the dispatch centres (brandweer, politie and
 *              where useful ambulance), with a title and explanation in A-Alerts' own words (nl + en); null when unknown.
 * afkortingen  every abbreviation in the pager text once, in order of appearance: priority (P 1, A1, B2 ...), dispatch code
 *              (BON-03), the terms from /v1/afkortingen and the unit codes at the end of the text (062631) with their unit.
 * delen        the pager text cut into pieces; joined they are exactly the text as it came in. A piece with an id is an abbreviation.
 *
 * Unit codes: the six or seven digits at the end of a fire service text belong to a unit. Which unit is learned from the stored
 * alerts themselves (which units were paged together with that code), refreshed every six hours in kv.
 * The pure functions (aaUitlegSoort, aaUitlegMaak, aaUitlegCodesUit) need no database, so test/uitleg.php can run them.
 */
require_once __DIR__.'/afkortingen.php';

const AA_UITLEG_BRON='De soort melding volgt de landelijke indeling van de meldkamers. De uitleg is van A-Alerts, geen officiële tekst.';
const AA_UITLEG_BRON_EN='The kind of alert follows the national classification used by the dispatch centres. The explanation is written by A-Alerts and is not an official text.';

/** Groups: [nl, en]. */
function aaUitlegGroepen(): array {
  return [
    'brand'=>['Brand','Fire'],
    'alarm'=>['Automatische melding','Automatic alarm'],
    'milieu'=>['Milieu en gevaarlijke stoffen','Environment and hazardous substances'],
    'ongeval'=>['Ongevallen','Accidents'],
    'water'=>['Ongevallen op het water','Water incidents'],
    'hulp'=>['Hulpverlening en dienstverlening','Assistance and services'],
    'natuur'=>['Weer en natuur','Weather and nature'],
    'gezondheid'=>['Gezondheid','Health'],
    'orde'=>['Veiligheid en openbare orde','Safety and public order'],
    'meldkamer'=>['Meldkamer en organisatie','Dispatch and organisation'],
  ];
}

/**
 * Kinds of alerts. [id, dienst (null = any, the alert's own service is shown), group, title nl, title en, explanation nl, explanation en,
 * patterns (case-insensitive, on the text without priority, dispatch code and street), optional explanations per variant].
 * Order matters: the first kind whose pattern matches wins, so specific kinds come before general ones.
 */
function aaUitlegSoorten(): array {
  return [
    // ---- Dispatch and organisation
    ['intrekken','brandweer','meldkamer','Alarmering ingetrokken','Alert cancelled','De meldkamer trekt een eerdere alarmering in: de brandweer hoeft niet (meer) te gaan, bijvoorbeeld omdat de melding loos bleek.','The dispatch centre cancels an earlier alert: the fire service does not need to go (any more), for example because it was a false alarm.',['/^\(?\s*intrekken\s+alarm[^)]*\)?\s*$/i']],
    ['herbezetting','brandweer','meldkamer','Herbezetting van een kazerne','Fire station re-staffed','Een andere ploeg bezet tijdelijk een kazerne, zodat dat gebied gedekt blijft terwijl de eigen ploeg elders bezig is. Geen incident op dit adres.','Another crew temporarily staffs a fire station so the area stays covered while its own crew is busy elsewhere. No incident at this address.',['/\bherbezet(\.|ting)?/i','/\bkazerneren\b/i']],
    ['proefalarm',null,'meldkamer','Proefalarm','Test alert','Een test van de piepers en de alarmering. Er is niets aan de hand.','A test of the pagers and the alerting system. Nothing is happening.',['/\bproef\s*alarm/i','/\btest\s*(oproep|alarm|bericht)/i']],
    ['oefening',null,'meldkamer','Oefening','Exercise','Een geplande oefening van de hulpdiensten. Geen echte inzet.','A planned exercise of the emergency services. Not a real call.',['/\boefening\b/i']],
    ['contact',null,'meldkamer','Verzoek om contact met de meldkamer','Request to contact dispatch','De meldkamer vraagt deze eenheid of functionaris om te bellen, bijvoorbeeld voor overleg of informatie. Dit is geen inzet op zich.','The dispatch centre asks this unit or officer to call in, for example to discuss something or pass on information. This is not a call-out in itself.',['/\b(graag|gaarne|svp|aub|bel|bellen)\b.{0,40}?\b(oc|mk[abp]|meldkamer|contact|conta\w*)\b/i','/^\s*(telefonisch\s+)?contact\s+(met\s+)?(oc|mk[abp]|meldkamer)\b/i','/\bconta\w*\b.{0,25}?\b(oc|mk[abp]|meldkamer)\b/i']],
    ['vws','ambulance','meldkamer','Voorwaardenscheppende rit','Coverage move','Een ambulance rijdt naar een andere post, zodat er in de omgeving een wagen klaarstaat terwijl andere ambulances bezet zijn. Er is geen spoedgeval op deze plek.','An ambulance moves to another station so a vehicle is ready in the area while other ambulances are busy. There is no emergency at this place.',['/\bVWS\b/']],

    // ---- Health
    ['reanimatie','ambulance','gezondheid','Reanimatie','Resuscitation','Iemand heeft waarschijnlijk een hartstilstand. De ambulance gaat met de hoogste spoed; vaak komen brandweer of politie ook met een AED.','Someone is probably in cardiac arrest. The ambulance responds at the highest urgency; fire service or police often come with an AED as well.',['/\breanim/i']],
    ['reanimatie-brw','brandweer','gezondheid','Reanimatie: brandweer met AED','Resuscitation: fire crew with AED','Iemand heeft waarschijnlijk een hartstilstand. De brandweer gaat met een AED, omdat die soms eerder ter plaatse is dan de ambulance, en helpt bij de reanimatie.','Someone is probably in cardiac arrest. The fire service goes with an AED because it can sometimes arrive before the ambulance, and helps with the resuscitation.',['/\breanim/i']],
    ['reanimatie',null,'gezondheid','Reanimatie','Resuscitation','Iemand heeft waarschijnlijk een hartstilstand. De ambulance gaat met de hoogste spoed; politie of brandweer komen vaak met een AED om te helpen.','Someone is probably in cardiac arrest. The ambulance responds at the highest urgency; police or fire service often come with an AED to help.',['/\breanim/i']],
    ['ass-ambu','brandweer','hulp','Assistentie ambulance','Assisting the ambulance','De brandweer helpt het ambulancepersoneel, bijvoorbeeld met tillen, een patiënt naar beneden brengen of het vrijmaken van de weg.','The fire service helps the ambulance crew, for example with lifting, bringing a patient down or clearing the way.',['/\bass(\.|istentie)\s*amb(u|ulance)\b/i',],['afhijsen'=>['De brandweer helpt de ambulance om een patiënt naar beneden te brengen, bijvoorbeeld met de hoogwerker of autoladder als de trap te smal is.','The fire service helps the ambulance bring a patient down, for example with an aerial platform or ladder when the stairs are too narrow.'],'tilassistentie'=>['De brandweer helpt het ambulancepersoneel met het tillen of verplaatsen van een patiënt.','The fire service helps the ambulance crew lift or move a patient.']]],
    ['ass-politie','ambulance','hulp','Ambulance bij de politie','Ambulance assisting the police','De politie vraagt een ambulance, bijvoorbeeld voor iemand die gewond of onwel is bij een politie-inzet.','The police request an ambulance, for example for someone who is injured or unwell during a police call.',['/\bass(\.|istentie)\s*pol(\.|itie)?/i']],
    ['ass-politie',null,'hulp','Assistentie politie','Assisting the police','De brandweer helpt de politie, bijvoorbeeld met licht, een zichtscherm, gereedschap of tillen.','The fire service helps the police, for example with lighting, a privacy screen, tools or lifting.',['/\bass(\.|istentie)\s*pol(\.|itie)?/i']],
    ['ass-overig',null,'hulp','Assistentie aan een andere dienst','Assisting another service','De brandweer helpt een andere dienst of instantie, zoals de gemeente, een netbeheerder of een waterschap.','The fire service helps another service or authority, such as the municipality, a grid operator or a water board.',['/\bass(\.|istentie)\s*(gemeente|derden|overig|waterschap|ggd|rws)/i']],

    // ---- Automatic alarms
    ['oms-gevstof',null,'alarm','Automatische melding gevaarlijke stof','Automatic hazardous substance alarm','Een meetsysteem in een bedrijf meldt dat er mogelijk een gevaarlijke stof vrijkomt, bijvoorbeeld ammoniak in een koelhuis. De brandweer gaat met spoed kijken en meten.','A detection system in a company reports that a hazardous substance may be leaking, for example ammonia in a cold store. The fire service goes urgently to check and measure.',['/\b(oms|autom\.?)\s*(gev\.?|gevaarlijke)\s*stof/i']],
    ['oms-handmelder',null,'alarm','Handbrandmelder ingedrukt','Manual fire alarm activated','Iemand heeft in een gebouw een handbrandmelder (de rode drukknop) ingedrukt of ingeslagen. De brandweer gaat altijd kijken of er brand is.','Someone pressed or broke a manual fire alarm call point (the red button) in a building. The fire service always goes to check for fire.',['/\b(oms\s*)?handmelder\b/i']],
    ['oms-sprinkler',null,'alarm','Automatische melding: sprinkler of technische installatie','Automatic alarm: sprinkler or technical system','Een sprinkler- of andere technische installatie in een gebouw geeft een alarm door. De brandweer gaat kijken wat er aan de hand is.','A sprinkler or other technical system in a building raises an alarm. The fire service goes to see what is going on.',['/\b(oms\s*)?(sprinkler|beheers?systeem|blusinstallatie)/i']],
    ['oms',null,'alarm','Automatische brandmelding','Automatic fire alarm','Een rookmelder of andere brandmelder in een gebouw is afgegaan en het alarm komt automatisch bij de meldkamer binnen (OMS). Vaak is het loos alarm, maar de brandweer gaat altijd kijken.','A smoke or fire detector in a building went off and the alarm arrives automatically at the dispatch centre (OMS). It is often a false alarm, but the fire service always checks.',['/\boms\b/i','/\bautom(\.|atische)\s*(brand)?(melding|alarm)/i','/\bpac\s*brand/i','/\bbrandmeldinstallatie\b|\bBMI\b/i']],
    ['rookmelder',null,'alarm','Rookmelder gaat af','Smoke alarm sounding','Een rookmelder in een woning piept en er reageert niemand, of de bewoners vertrouwen het niet. De brandweer komt kijken of er brand is.','A smoke alarm is sounding in a home and nobody responds, or the residents are worried. The fire service comes to check for fire.',['/\brookmelder/i']],
    ['co-melder',null,'milieu','Koolmonoxidemelder gaat af','Carbon monoxide alarm','Een CO-melder is afgegaan. Koolmonoxide is een giftig gas dat je niet ruikt of ziet, vaak door een slecht werkende kachel of cv-ketel. De brandweer meet of het gas er is en ventileert.','A carbon monoxide alarm went off. CO is a poisonous gas you cannot smell or see, often from a faulty heater or boiler. The fire service measures whether the gas is present and ventilates.',['/\bco[\s-]*melder/i','/\bkoolmonoxide/i']],

    // ---- Fire
    ['br-woning',null,'brand','Woningbrand','House fire','Er brandt iets in of aan een woning of flat. De brandweer gaat met spoed en kijkt eerst of er nog mensen binnen zijn.','Something is on fire in or at a house or flat. The fire service responds urgently and first checks whether anyone is still inside.',['/\bbr(\.|and)?\s*(woning|woonhuis|flat|appartement|portiek)/i','/\bwoningbrand\b/i'],['schoorsteen'=>['Er is brand in een schoorsteen of rookkanaal. Dat kan overslaan naar het dak of de zolder, dus de brandweer komt kijken en blust.','There is a fire in a chimney or flue. It can spread to the roof or attic, so the fire service comes to check and extinguish it.'],'keuken'=>['Er is brand in de keuken van een woning, bijvoorbeeld in een pan of apparaat. De brandweer gaat met spoed.','There is a fire in the kitchen of a home, for example in a pan or appliance. The fire service responds urgently.']]],
    ['br-zorg',null,'brand','Brand in een zorginstelling','Fire in a care facility','Er is brand in een gebouw waar mensen zorg krijgen, zoals een ziekenhuis of verpleeghuis. Omdat bewoners vaak niet zelf weg kunnen, gaat er meteen extra brandweer.','There is a fire in a building where people receive care, such as a hospital or nursing home. Because residents often cannot leave by themselves, extra fire crews go straight away.',['/\bbr(\.|and)?\s*(zorg|gezondheidszorg|ziekenhuis|verpleeg|gezondheid)/i']],
    ['br-logies',null,'brand','Brand in een hotel of logiesgebouw','Fire in a hotel or lodging','Er is brand in een gebouw waar mensen slapen die er niet wonen, zoals een hotel, vakantiepark of hostel. De brandweer let extra op mensen die nog binnen kunnen zijn.','There is a fire in a building where people sleep who do not live there, such as a hotel, holiday park or hostel. The fire service pays extra attention to people who may still be inside.',['/\bbr(\.|and)?\s*(logies|hotel|recreatie|vakantie)/i']],
    ['br-gebouw',null,'brand','Brand in een gebouw','Building fire','Er brandt iets in een gebouw zoals een bedrijf, winkel, school, kantoor of sporthal. De brandweer gaat met spoed.','Something is on fire in a building such as a company, shop, school, office or sports hall. The fire service responds urgently.',['/\bbr(\.|and)?\s*(gebouw|bedrijf|industrie|winkel|kantoor|school|onderwijs|horeca|sport|bijeenkomst|kerk|opslag|loods|cel|detentie|bedrijfs)/i','/\b(gebouw|bedrijfs|industrie)brand\b/i']],
    ['br-agrarisch',null,'brand','Brand in een stal of agrarisch gebouw','Barn or farm building fire','Er is brand in een stal, schuur of ander gebouw van een boerderij. Soms zijn er dieren in gevaar.','There is a fire in a barn, shed or other farm building. Sometimes animals are in danger.',['/\bbr(\.|and)?\s*(agrarisch|stal|veestal|boerderij|hooi|landbouw)/i','/\bstalbrand\b/i']],
    ['br-bijgebouw',null,'brand','Brand in een schuur of bijgebouw','Shed or outbuilding fire','Er is brand in een schuur, garage, tuinhuis of ander bijgebouw bij een woning.','There is a fire in a shed, garage, summer house or other outbuilding next to a home.',['/\bbr(\.|and)?\s*(bijgebouw|schuur|garage|tuinhuis|berging|carport)/i']],
    ['br-wegvervoer',null,'brand','Voertuigbrand','Vehicle fire','Er brandt een voertuig, zoals een auto, bus of vrachtwagen, op straat of langs de weg.','A vehicle such as a car, bus or lorry is on fire in the street or by the road.',['/\bbr(\.|and)?\s*(wegvervoer|voertuig|auto|bus|vrachtwagen|vrachtauto|motor|scooter|caravan)/i','/\b(voertuig|auto)brand\b/i']],
    ['br-spoor',null,'brand','Brand bij het spoor','Railway fire','Er is brand in of bij een trein of het spoor. Het treinverkeer moet vaak worden stilgelegd voordat de brandweer kan beginnen.','There is a fire in or near a train or the railway. Train traffic often has to be stopped before the fire service can start.',['/\bbr(\.|and)?\s*(spoor|trein)/i']],
    ['br-water',null,'brand','Brand op het water','Fire on the water','Er is brand op een boot, schip of in een haven.','There is a fire on a boat, ship or in a harbour.',['/\bbr(\.|and)?\s*(scheepvaart|vaartuig|schip|boot|pleziervaart|haven)/i']],
    ['br-lucht',null,'brand','Brand bij een vliegtuig of luchthaven','Aircraft or airport fire','Er is brand bij een vliegtuig, helikopter of op een luchthaven.','There is a fire involving an aircraft, helicopter or at an airport.',['/\bbr(\.|and)?\s*(luchtvaart|vliegtuig|helikopter)/i']],
    ['br-container',null,'brand','Containerbrand','Container fire','Er brandt een (afval)container, kliko of ondergrondse container. Meestal klein, maar het kan overslaan naar een gebouw of auto.','A (waste) container, wheelie bin or underground container is on fire. Usually small, but it can spread to a building or car.',['/\bbr(\.|and)?\s*(container|afvalbak|kliko|prullenbak|vuilnis)/i','/\bcontainerbrand\b/i']],
    ['br-natuur',null,'brand','Natuurbrand','Wildfire','Er brandt bos, heide, gras of veen. Bij droog weer en wind kan zo\'n brand zich snel uitbreiden.','Forest, heath, grass or peat is on fire. In dry, windy weather such a fire can spread quickly.',['/\bbr(\.|and)?\s*(natuur|bos|heide|veen|duin|riet|gras|graan|akker|weiland)/i','/\bnatuurbrand\b/i']],
    ['br-buiten',null,'brand','Buitenbrand','Outdoor fire','Er brandt iets buiten, zoals een berm, struiken, afval of een hoop hout. Meestal klein, maar de brandweer blust het om uitbreiding te voorkomen.','Something is burning outside, such as a verge, bushes, rubbish or a pile of wood. Usually small, but the fire service puts it out to stop it spreading.',['/\bbr(\.|and)?\s*(berm|bosschage|buiten|afval|straatmeubilair|vuur|hout|bult)/i','/\bbuitenbrand\b/i','/^\s*berm\/bosschage\b/i']],
    ['brandgerucht',null,'brand','Brandgerucht','Smell of burning','Iemand ruikt een brandlucht of ziet rook, maar weet niet waar het vandaan komt. De brandweer gaat op zoek naar de oorzaak.','Someone smells burning or sees smoke but does not know where it comes from. The fire service searches for the cause.',['/\bbrandgerucht/i','/\brookontwikkeling\b|\brook(melding|waarneming)\b/i']],
    ['nacontrole',null,'brand','Nacontrole','Follow-up check','De brandweer komt terug op een plek waar eerder brand was, om te controleren of alles echt uit is en niet opnieuw kan oplaaien.','The fire service returns to a place where there was a fire earlier, to check that it is really out and cannot flare up again.',['/\bnacontrole\b/i']],
    ['explosie',null,'brand','Explosie','Explosion','Er is een explosie gehoord of gemeld. De hulpdiensten gaan met spoed en kijken of er gewonden, brand of instortingsgevaar is.','An explosion was heard or reported. The emergency services respond urgently and check for injuries, fire or risk of collapse.',['/\bexplosie\b/i']],
    ['brand',null,'brand','Brand','Fire','Er is brand gemeld. De brandweer gaat met spoed om te blussen en mensen in veiligheid te brengen.','A fire has been reported. The fire service responds urgently to put it out and get people to safety.',['/\bBR\b/','/\bbrand\b/i']],

    // ---- Environment and hazardous substances
    ['stank',null,'milieu','Stankoverlast','Unpleasant smell','Iemand ruikt een vreemde of hinderlijke lucht. De brandweer gaat kijken en meten waar het vandaan komt en of het gevaarlijk is.','Someone smells a strange or unpleasant odour. The fire service goes to check and measure where it comes from and whether it is dangerous.',['/\bstank(\/hind\.?\s*lucht|overlast)?\b/i','/\bhind(\.|erlijke)\s*lucht/i','/\bgeurhinder\b/i'],['gaslucht binnen'=>['Iemand ruikt binnen een gaslucht. De brandweer komt met spoed meten of er gas vrijkomt en of het pand veilig is.','Someone smells gas indoors. The fire service comes urgently to measure whether gas is leaking and whether the building is safe.'],'gaslucht buiten'=>['Iemand ruikt buiten een gaslucht. De brandweer meet waar het gas vandaan komt en of de omgeving veilig is.','Someone smells gas outdoors. The fire service measures where the gas comes from and whether the area is safe.'],'gaslucht'=>['Iemand ruikt een gaslucht. De brandweer komt meten of er gas vrijkomt en of het veilig is.','Someone smells gas. The fire service comes to measure whether gas is leaking and whether it is safe.'],'binnen'=>['Iemand ruikt binnen een vreemde of hinderlijke lucht. De brandweer gaat kijken en meten waar het vandaan komt en of het gevaarlijk is.','Someone smells a strange or unpleasant odour indoors. The fire service goes to check and measure where it comes from and whether it is dangerous.']]],
    ['gaslekkage',null,'milieu','Gaslekkage','Gas leak','Er lekt of ruikt gas, bijvoorbeeld na graafwerk of bij een leiding in huis. De brandweer meet, zet het gebied af als dat nodig is en de netbeheerder sluit het lek af.','Gas is leaking or can be smelled, for example after digging or at a pipe in a house. The fire service measures, cordons off the area if needed and the grid operator closes the leak.',['/\bgas\s*lek(kage)?\b/i','/\bgaslek(kage)?\b/i','/\b(gaslucht)\b(?!\))/i']],
    ['gevstof',null,'milieu','Incident met een gevaarlijke stof','Hazardous substance incident','Er komt mogelijk een gevaarlijke stof vrij, zoals een chemicalie, ammoniak of een onbekende vloeistof. De brandweer meet en adviseert de omgeving, soms met een specialist gevaarlijke stoffen.','A hazardous substance may be leaking, such as a chemical, ammonia or an unknown liquid. The fire service measures and advises the area, sometimes with a hazardous materials specialist.',['/\b(gev\.?|gevaarlijke)\s*stof/i','/\bchemisch/i','/\bammoniak\b/i']],
    ['olie',null,'milieu','Verontreiniging','Pollution','Er ligt olie, brandstof of een andere vervuiling op de weg of in het water. Die wordt afgezet en opgeruimd, zodat niemand uitglijdt en het milieu wordt beschermd.','There is oil, fuel or other pollution on the road or in the water. It is cordoned off and cleaned up so nobody slips and the environment is protected.',['/\b(wegdek|oppervlakte(water)?)\s*verontreiniging/i','/\bverontreiniging\b/i','/\bolie\s*(op|in|spoor|vlek|lekkage)\b/i','/\bmilieu(incident|verontreiniging)?\b/i']],
    ['asbest',null,'milieu','Asbest vrijgekomen','Asbestos released','Er is mogelijk asbest vrijgekomen, bijvoorbeeld na een brand of bij sloopwerk. Het gebied wordt afgezet tot een specialist het heeft onderzocht.','Asbestos may have been released, for example after a fire or during demolition. The area is cordoned off until a specialist has examined it.',['/\basbest\b/i']],

    // ---- Accidents
    ['ongeval-letsel','ambulance','ongeval','Verkeersongeval met gewonden','Road accident with injuries','Er is een verkeersongeval gebeurd waarbij iemand gewond is. De ambulance gaat met spoed; vaak komen ook politie en soms brandweer.','A road accident has happened in which someone is injured. The ambulance responds urgently; police and sometimes the fire service usually come as well.',['/\bHV\s+weg\b/i','/\bVKO\b/','/\b(ongeval|aanrijding)\b/i']],
    ['ongeval-beknelling',null,'ongeval','Verkeersongeval met beknelling','Road accident with someone trapped','Iemand zit na een ongeval vast in een voertuig. De brandweer gaat met hydraulisch gereedschap om de persoon te bevrijden, samen met ambulance en politie.','Someone is trapped in a vehicle after an accident. The fire service brings hydraulic tools to free the person, together with ambulance and police.',['/\b(ongeval|aanrijding).{0,30}\bbeknel/i','/\bbeknel(ling|d)\b/i']],
    ['ongeval-wegvervoer',null,'ongeval','Verkeersongeval','Road accident','Er is een ongeval op de weg. De brandweer komt helpen, bijvoorbeeld om mensen uit een voertuig te halen, lekkende brandstof op te ruimen of de plek veilig te maken.','There has been an accident on the road. The fire service comes to help, for example to get people out of a vehicle, clean up leaking fuel or make the scene safe.',['/\bongeval\s*wegvervoer/i','/\bHV\s+weg\b/i','/\bverkeersongeval\b/i','/\bVKO\b/']],
    ['aanrijding-letsel',null,'ongeval','Aanrijding met letsel','Collision with injuries','Er is een aanrijding gebeurd waarbij iemand gewond is. De politie regelt het verkeer, helpt de gewonden en zoekt uit wat er gebeurde.','A collision has happened in which someone is injured. The police direct traffic, help the injured and find out what happened.',['/\baanr(ijding|\.)?\s*(met\s*)?letsel/i'],['ecall'=>['Er is een aanrijding met mogelijk gewonden. Een auto heeft zelf automatisch alarm geslagen (eCall). De politie gaat kijken en regelt de hulp.','There has been a collision with possible injuries. A car raised the alarm automatically (eCall). The police go to check and arrange help.']]],
    ['aanrijding-materieel',null,'ongeval','Aanrijding met schade','Collision with damage only','Er is een aanrijding gebeurd met alleen schade aan voertuigen. De politie kan komen om het verkeer te regelen en gegevens op te nemen.','A collision has happened with damage to vehicles only. The police may come to direct traffic and take details.',['/\baanr(ijding|\.)?\s*(met\s*)?(materi[eë]le?\s*schade|materieel|uitsluitend)/i']],
    ['aanrijding-vlucht',null,'ongeval','Doorrijden na een aanrijding','Hit-and-run','Iemand is na een aanrijding doorgereden. De politie zoekt naar de bestuurder en het voertuig.','Someone drove off after a collision. The police search for the driver and the vehicle.',['/\b(doorrijden|vluchtmisdrijf|aanrijding\s*\(?vlucht)/i']],
    ['ongeval-spoor',null,'ongeval','Ongeval op het spoor','Railway accident','Er is een ongeval met een trein of op het spoor, bijvoorbeeld een aanrijding met een persoon of voertuig. Het treinverkeer wordt stilgelegd.','There has been an accident involving a train or on the railway, for example a collision with a person or vehicle. Train traffic is stopped.',['/\bongeval\s*spoor/i','/\b(aanrijding|ongeval)\s*(trein|spoor)/i','/\bspoorongeval\b/i']],
    ['ongeval-lucht',null,'ongeval','Ongeval met een vliegtuig','Aircraft accident','Er is een ongeval met een vliegtuig, helikopter, zweefvliegtuig of luchtballon, of het dreigt. De hulpdiensten gaan met spoed.','An aircraft, helicopter, glider or balloon has crashed or is in trouble. The emergency services respond urgently.',['/\bongeval\s*luchtvaart/i','/\b(vliegtuig|luchtvaart)\s*(ongeval|incident|neergestort)/i','/\bluchtvaartuig\b/i']],
    ['ongeval-gevstof',null,'ongeval','Ongeval met een gevaarlijke stof','Accident involving a hazardous substance','Bij een ongeval is mogelijk een gevaarlijke stof betrokken, bijvoorbeeld een tankwagen. De brandweer meet en houdt afstand tot duidelijk is wat het is.','A hazardous substance may be involved in an accident, for example a tanker. The fire service measures and keeps its distance until it is clear what it is.',['/\bongeval\s*(gev\.?|gevaarlijke)\s*stof/i']],
    ['instorting',null,'ongeval','Instorting','Collapse','Een gebouw, muur, dak of ander bouwwerk is (gedeeltelijk) ingestort of dreigt in te storten. De brandweer kijkt of er mensen onder liggen en maakt de plek veilig.','A building, wall, roof or other structure has (partly) collapsed or is about to. The fire service checks whether anyone is trapped and makes the scene safe.',['/\binstort(ing|ingsgevaar)?\b/i']],
    ['ongeval',null,'ongeval','Ongeval','Accident','Er is een ongeval gemeld. De hulpdiensten gaan kijken wat er nodig is.','An accident has been reported. The emergency services go to see what is needed.',['/\bongeval\b/i','/\baanrijding\b/i']],

    // ---- Water
    ['persoon-water',null,'water','Persoon te water','Person in the water','Iemand is in het water gevallen of in nood in het water. De brandweer gaat met spoed, vaak met duikers of een boot.','Someone has fallen into the water or is in difficulty in it. The fire service responds urgently, often with divers or a boat.',['/\b(persoon|pers\.?)\s*(te|in\s*het)\s*water\b/i','/\bPTW\b/','/\bdrenkeling\b/i','/\bverdrinking\b/i']],
    ['voertuig-water',null,'water','Voertuig te water','Vehicle in the water','Een auto of ander voertuig is in het water terechtgekomen. Omdat er mensen in kunnen zitten, gaan duikers van de brandweer met spoed.','A car or other vehicle has ended up in the water. Because people may be inside, fire service divers respond urgently.',['/\b(voertuig|auto)\s*te\s*water\b/i','/\bVTW\b/']],
    ['dier-water',null,'water','Dier te water','Animal in the water','Een dier, zoals een hond, paard of koe, is in het water gevallen en komt er zelf niet uit. De brandweer helpt het dier eruit.','An animal such as a dog, horse or cow has fallen into the water and cannot get out by itself. The fire service helps it out.',['/\bdier\s*te\s*water\b/i','/\b(paard|koe|hond|schaap)\s*te\s*water\b/i']],
    ['ongeval-water',null,'water','Ongeval op het water','Incident on the water','Er is een ongeval op of in het water, bijvoorbeeld met een boot. De brandweer gaat, vaak met een boot of duikers.','There is an incident on or in the water, for example with a boat. The fire service responds, often with a boat or divers.',['/\bongeval\s*(op\s*)?water/i','/\bvaartuig\s*in\s*(nood|problemen)/i','/\bwaterongeval\b/i','/\bscheepvaart\b/i']],
    ['ijs',null,'water','Persoon door het ijs','Person through the ice','Iemand is door het ijs gezakt. De brandweer gaat met spoed met reddingsmiddelen voor ijs en water.','Someone has fallen through the ice. The fire service responds urgently with ice and water rescue equipment.',['/\b(door\s*het\s*ijs|ijsongeval|ijsredding)\b/i']],

    // ---- Assistance and services
    ['liftopsluiting',null,'hulp','Liftopsluiting','People trapped in a lift','Er zitten mensen vast in een lift. De brandweer helpt hen eruit als de liftmonteur niet snel genoeg kan komen of als iemand niet kan wachten.','People are trapped in a lift. The fire service gets them out when the lift engineer cannot come quickly enough or someone cannot wait.',['/\blift\s*opsluiting\b/i','/\bopsluiting\s*lift\b/i','/\bliftopsluiting\b/i']],
    ['buitensluiting',null,'hulp','Buitensluiting','Locked out','Iemand kan een woning niet in terwijl dat wel dringend moet, bijvoorbeeld omdat er iemand hulp nodig heeft binnen of een pan op het vuur staat. De brandweer opent de deur.','Someone cannot get into a home while it is urgent, for example because someone inside needs help or a pan is on the stove. The fire service opens the door.',['/\bbuiten\s*(sluiting|gesloten)\b/i']],
    ['persoon-vast',null,'hulp','Persoon vast of bekneld','Person stuck','Iemand zit ergens vast, bijvoorbeeld met een hand of been in een hek of machine. De brandweer bevrijdt de persoon.','Someone is stuck somewhere, for example with a hand or leg in a fence or machine. The fire service frees them.',['/\b(persoon|pers\.?)\s*(vast|bekneld|in\s*problemen)\b/i','/\bbekneld\b/i']],
    ['dier',null,'hulp','Dier in problemen','Animal in trouble','Een dier zit vast of is in gevaar, bijvoorbeeld in een boom, sloot of afvoer. De brandweer helpt als het niet anders kan.','An animal is stuck or in danger, for example in a tree, ditch or drain. The fire service helps when there is no other way.',['/\bdier(en)?\s*(in\s*(problemen|nood)|vast|bevrijden|redding)/i','/\b(kat|hond|paard|koe|vogel|zwaan|ree|schaap)\s*(vast|in\s*(nood|problemen))/i','/\bdierredding\b/i']],
    ['dienstverlening',null,'hulp','Dienstverlening','Service call','De brandweer helpt met iets dat geen spoed heeft maar wel hun materieel of kennis vraagt, zoals een deur openen, iets verwijderen of een gevaarlijke situatie opheffen.','The fire service helps with something that is not urgent but needs their equipment or skills, such as opening a door, removing something or ending a dangerous situation.',['/\bdienstverlening\b/i','/\bhulpverlening\s*(algemeen|overig)\b/i']],
    ['waterlekkage',null,'hulp','Waterlekkage','Water leak','Er lekt water in een gebouw, bijvoorbeeld uit een gesprongen leiding. De brandweer helpt het water te stoppen en de schade te beperken.','Water is leaking in a building, for example from a burst pipe. The fire service helps stop the water and limit the damage.',['/\bwater\s*lek(kage)?\b/i','/\bwaterlekkage\b/i','/\bgesprongen\s*leiding\b/i']],
    ['gevaarlijke-situatie',null,'hulp','Gevaarlijke situatie','Dangerous situation','Er is iets dat gevaar kan opleveren voor mensen, zoals losse delen aan een gebouw of een kapotte boom. De brandweer maakt het veilig.','Something could put people in danger, such as loose parts of a building or a broken tree. The fire service makes it safe.',['/\bgevaarlijke\s*situatie\b/i','/\b(losse|loshangende)\s*(dakpannen|gevelplaat|delen|onderdelen)/i','/\bbouwval\b/i']],

    // ---- Weather and nature
    ['stormschade',null,'natuur','Stormschade','Storm damage','Door harde wind is er schade, zoals een omgewaaide boom, losse dakpannen of een wegwaaiend dak. De brandweer maakt de situatie veilig.','Strong wind has caused damage, such as a fallen tree, loose roof tiles or a roof blowing away. The fire service makes the situation safe.',['/\bstorm\s*schade\b/i','/\bstormschade\b/i','/\bstorm\b/i']],
    ['boom',null,'natuur','Omgevallen boom of tak','Fallen tree or branch','Er ligt een boom of grote tak op de weg, op een huis of hangt gevaarlijk. De brandweer zaagt hem weg of maakt het veilig.','A tree or large branch is lying on the road or a house, or is hanging dangerously. The fire service saws it away or makes it safe.',['/\b(boom|tak|takken)\s*(op|over|dreigt|om|gevallen|afgebroken)/i','/\bomgevallen\s*boom\b/i']],
    ['wateroverlast',null,'natuur','Wateroverlast','Flooding','Er staat te veel water op straat, in een kelder of in een gebouw, vaak na zware regen. De brandweer pompt het weg als dat nodig is.','Too much water is in the street, a basement or a building, often after heavy rain. The fire service pumps it away if needed.',['/\bwater\s*overlast\b/i','/\bwateroverlast\b/i','/\boverstroming\b/i']],
    ['dijk',null,'natuur','Dijk of kade in gevaar','Dike or quay at risk','Een dijk of kade is beschadigd of dreigt door te breken. De hulpdiensten en het waterschap houden de situatie in de gaten.','A dike or quay is damaged or at risk of breaching. The emergency services and the water board are monitoring the situation.',['/\b(dijk|kade)\s*(doorbraak|verschuiving|schade|bewaking)/i']],

    // ---- Police
    ['steekincident',null,'orde','Steekincident','Stabbing','Iemand is mogelijk gestoken. De politie gaat met spoed, samen met de ambulance.','Someone may have been stabbed. The police respond urgently, together with the ambulance.',['/\bsteek(incident|partij|wond)\b/i']],
    ['schietincident',null,'orde','Schietincident','Shooting','Er is mogelijk geschoten. De politie gaat met spoed en zet de omgeving af.','Shots may have been fired. The police respond urgently and cordon off the area.',['/\bschiet(incident|partij)\b/i','/\bschoten\s*gelost\b/i']],
    ['overval',null,'orde','Overval','Robbery','Er is een overval op een winkel, woning of persoon. De politie gaat met spoed.','A shop, home or person has been robbed. The police respond urgently.',['/\b(overval|beroving|straatroof)\b/i']],
    ['inbraak',null,'orde','Inbraak','Burglary','Er wordt mogelijk ingebroken of er is ingebroken. De politie gaat kijken en zoekt naar verdachten.','A burglary may be in progress or has happened. The police go to check and look for suspects.',['/\b(woning|bedrijfs|auto)?inbraak\b/i','/\binbraak(alarm)?\b/i']],
    ['huiselijk',null,'orde','Huiselijk geweld','Domestic violence','Er is mogelijk geweld binnen een gezin of relatie. De politie gaat met spoed.','There may be violence within a family or relationship. The police respond urgently.',['/\bhuiselijk\s*geweld\b/i']],
    ['geweld',null,'orde','Geweld of vechtpartij','Violence or fight','Er wordt gevochten of iemand wordt mishandeld. De politie gaat met spoed.','People are fighting or someone is being assaulted. The police respond urgently.',['/\b(vechtpartij|mishandeling|openlijk\s*geweld|geweld)\b/i']],
    ['bedreiging',null,'orde','Bedreiging','Threat','Iemand wordt bedreigd, bijvoorbeeld met een wapen. De politie gaat met spoed.','Someone is being threatened, for example with a weapon. The police respond urgently.',['/\bbedreiging\b/i','/\bwapen(bezit)?\b/i']],
    ['ruzie',null,'orde','Ruzie of burenruzie','Dispute','Er is een hoogoplopende ruzie, bijvoorbeeld tussen buren. De politie komt om de rust terug te brengen.','There is a heated dispute, for example between neighbours. The police come to restore calm.',['/\b(buren)?ruzie\b/i']],
    ['verdacht',null,'orde','Verdachte situatie','Suspicious situation','Iemand ziet iets verdachts, zoals een persoon die rondloopt bij auto\'s of woningen. De politie gaat kijken.','Someone sees something suspicious, such as a person walking around cars or houses. The police go to check.',['/\bverdacht(e)?\s*(situatie|persoon|personen|voertuig|object|pakket)\b/i']],
    ['vermissing',null,'orde','Vermissing','Missing person','Iemand wordt vermist. De politie zoekt, soms met hulp van brandweer, honden of een drone.','Someone is missing. The police search, sometimes with help from the fire service, dogs or a drone.',['/\bvermis(sing|t)\b/i','/\bzoek(actie|en)\s*(persoon|naar)/i']],
    ['demonstratie',null,'orde','Demonstratie','Demonstration','Er is een demonstratie of manifestatie. De politie is er om alles rustig en veilig te laten verlopen.','There is a demonstration or rally. The police are there to keep things calm and safe.',['/\b(demonstratie|manifestatie)\b/i']],
    ['evenement',null,'orde','Evenement','Event','Er is een evenement waar de hulpdiensten bij betrokken zijn, zoals een festival of wedstrijd.','There is an event involving the emergency services, such as a festival or match.',['/\bevenement\b/i']],
    ['overlast',null,'orde','Overlast','Nuisance','Er is overlast, bijvoorbeeld door jongeren, geluid of een verward persoon. De politie gaat kijken.','There is a nuisance, for example from young people, noise or a confused person. The police go to check.',['/\b(jongeren|geluids|drugs)?overlast\b/i','/\bverward(e)?\s*(persoon|man|vrouw)\b/i']],
    ['achtervolging',null,'orde','Achtervolging','Pursuit','De politie achtervolgt een voertuig of persoon en vraagt andere eenheden om te helpen.','The police are pursuing a vehicle or person and ask other units to help.',['/\bachtervolging\b/i']],
    ['verkeer',null,'orde','Verkeershinder','Traffic obstruction','Er is iets op of bij de weg dat het verkeer hindert of gevaarlijk maakt, zoals een voorwerp, dier of kapot voertuig.','Something on or near the road is obstructing traffic or making it dangerous, such as an object, an animal or a broken-down vehicle.',['/\bverkeers?\s*(hinder|stremming|regelen|situatie)\b/i','/\bvoorwerp\s*op\s*(de\s*)?weg\b/i','/\bspookrijder\b/i']],
  ];
}

/** Known variant words between brackets after the kind: [nl in the title, en] ('' = leave out). */
function aaUitlegVariantWoorden(): array {
  return ['binnen'=>['binnen','indoors'],'buiten'=>['buiten','outdoors'],'gaslucht'=>['gaslucht','gas smell'],'schoorsteen'=>['schoorsteen','chimney'],
    'flat'=>['flat','flat'],'keuken'=>['keuken','kitchen'],'zolder'=>['zolder','attic'],'auto'=>['auto','car'],'personenauto'=>['personenauto','car'],
    'vrachtauto'=>['vrachtwagen','lorry'],'vrachtwagen'=>['vrachtwagen','lorry'],'bus'=>['bus','bus'],'motor'=>['motor','motorcycle'],'fiets'=>['fiets','bicycle'],
    'land-/bouwvoert'=>['landbouw- of bouwvoertuig','farm or construction vehicle'],'deur openen'=>['deur openen','opening a door'],
    'tilassistentie'=>['tillen','lifting'],'afhijsen'=>['patiënt naar beneden brengen','bringing a patient down'],'zichtscherm'=>['zichtscherm','privacy screen'],
    'ophalen zichtscherm'=>['zichtscherm ophalen','collecting a privacy screen'],'ondergronds'=>['ondergronds','underground'],'letsel'=>['met letsel','with injuries'],
    'herbezetting'=>['',''],'reanimatie'=>['reanimatie','resuscitation'],'boot'=>['boot','boat'],'caravan'=>['caravan','caravan'],'scooter'=>['scooter','scooter'],
    'beknelling'=>['beknelling','someone trapped'],'water'=>['water','water'],'kat'=>['kat','cat'],'hond'=>['hond','dog'],'paard'=>['paard','horse'],'koe'=>['koe','cow'],
    'vogel'=>['vogel','bird'],'ecall'=>['',''],'eCall'=>['',''],'eCall:'=>['',''],'schuur'=>['schuur','shed'],'garage'=>['garage','garage'],'woning'=>['woning','home'],
    'kelder'=>['kelder','basement'],'dak'=>['dak','roof'],'boom'=>['boom','tree'],'trein'=>['trein','train'],'tankwagen'=>['tankwagen','tanker']];
}

/** Brand size prefixes: (Kleine BR) ... [regex, nl, en]. */
const AA_UITLEG_GROOTTE=[['/\(\s*zeer\s+grote\s+br(and)?\s*\)/i','zeer grote brand','very large fire'],['/\(\s*grote\s+br(and)?\s*\)/i','grote brand','large fire'],
  ['/\(\s*middel\s*br(and)?\s*\)/i','middelbrand','medium-sized fire'],['/\(\s*kleine\s+br(and)?\s*\)/i','kleine brand','small fire']];

/** Priority at the start of the text: [term as written, id, key in /v1/afkortingen] or null. */
function aaUitlegPrio(string $t): ?array {
  if(preg_match('/^\s*(P\s?([1-3]))\b/i',$t,$m,PREG_OFFSET_CAPTURE))return [$m[1][0],$m[1][1],'p'.$m[2][0],'P'.$m[2][0]];
  if(preg_match('/^\s*(PRIO\s*([1-5]))\b/i',$t,$m,PREG_OFFSET_CAPTURE))return [$m[1][0],$m[1][1],'prio'.$m[2][0],'P'.$m[2][0]];
  if(preg_match('/^\s*(([AB])([0-3]))\b/i',$t,$m,PREG_OFFSET_CAPTURE))return [$m[1][0],$m[1][1],strtolower($m[1][0]),strtoupper($m[1][0])];
  return null;
}

/** Dispatch code like BON-03: [nl, en]. */
function aaUitlegMeldkamer(string $code): array {
  $p=strtoupper(explode('-',$code)[0]);
  $bekend=['BON'=>['Meldkamer Oost-Nederland in Apeldoorn, brandweer','Oost-Nederland dispatch centre in Apeldoorn, fire service','Noord- en Oost-Gelderland, IJsselland en Twente','Noord- en Oost-Gelderland, IJsselland and Twente']];
  if(isset($bekend[$p])){[$n,$e,$gn,$ge]=$bekend[$p];
    return ["Code van de meldkamer die de brandweer alarmeerde: $n (voor $gn). Het nummer erachter is intern voor de meldkamer en zegt niets over de soort melding.",
            "Code of the dispatch centre that alerted the fire service: $e (for $ge). The number after it is internal to the dispatch centre and says nothing about the kind of alert."];}
  return ['Code van de meldkamer die deze oproep verstuurde. Het nummer erachter is intern voor de meldkamer.','Code of the dispatch centre that sent this alert. The number after it is internal to the dispatch centre.'];
}

/** The text that is shown and cut: the pager text as it came in. */
function aaUitlegTekst(array $m): string { $t=(string)($m['full_melding']??''); return trim($t)!==''?$t:(string)($m['title']??''); }

/** Offsets of the unit codes at the end: [[code, offset], ...] (only digits starting with 0, not after GMS/Rit). */
function aaUitlegCodesInTekst(string $t): array {
  if(!preg_match('/((?:\s+0\d{5,6})+)\s*$/',$t,$m,PREG_OFFSET_CAPTURE))return [];
  $voor=substr($t,0,$m[1][1]);
  if(preg_match('/\b(GMS|Rit|Ambu)\s*:?\s*$/i',$voor))return [];
  preg_match_all('/0\d{5,6}/',$m[1][0],$c,PREG_OFFSET_CAPTURE);
  return array_map(fn($x)=>[$x[0],$m[1][1]+$x[1]],$c[0]);
}

/** Short name of a unit from its pager label: "Bemanning TS beroeps (Apeldoorn Centrum)" -> "TS beroeps Apeldoorn Centrum". */
function aaUitlegEenheidNaam(string $naam): string {
  $n=trim((string)preg_replace('/^Bemanning\s+/i','',$naam));
  $n=(string)preg_replace('/\s*\(([^)]+)\)\s*$/',' $1',$n);
  return trim((string)preg_replace('/\s+/',' ',$n));
}
/** Preference when several units come with a code: the crew of a vehicle first, officers and station codes last. */
function aaUitlegEenheidRang(string $naam): int {
  if(preg_match('/^Bemanning\b/i',$naam))return 0;
  if(preg_match('/^(Vrijwilligers|First Responders|OvD|HOvD|CvD|Piket|Adviseur|AGS)\b/i',$naam))return 1;
  if(preg_match('/^(Kazernecode|Postcommandant|Bevelvoerder|Kazernetechniek|Herbezetting)\b/i',$naam))return 3;
  return 2;
}
/** Picks a unit name from [naam => score]; null when it is a tie between unrelated units. */
function aaUitlegKies(array $scores): ?string {
  if(!$scores)return null; arsort($scores); $top=reset($scores); if($top<0.25)return null;
  $dicht=array_filter($scores,fn($s)=>$s>=$top*0.8);
  uksort($dicht,fn($a,$b)=>[aaUitlegEenheidRang($a),-$dicht[$a],$a]<=>[aaUitlegEenheidRang($b),-$dicht[$b],$b]);
  $namen=array_keys($dicht); $eerste=$namen[0];
  if(count($namen)>1&&aaUitlegEenheidRang($eerste)>=2&&aaUitlegEenheidRang($namen[1])===aaUitlegEenheidRang($eerste)){
    // Same rank: only fine when they share the station between brackets.
    preg_match('/\(([^)]+)\)\s*$/',$eerste,$a); preg_match('/\(([^)]+)\)\s*$/',$namen[1],$b);
    if(($a[1]??'x')!==($b[1]??'y'))return null;
  }
  return aaUitlegEenheidNaam($eerste);
}

/** Learns code -> unit name from stored alerts: rows of ['full_melding'=>..., 'eenheden'=>[...]] (eenheden as array or JSON). */
function aaUitlegCodesUit(iterable $rows): array {
  $cc=[]; $uc=[]; $co=[];
  foreach($rows as $r){
    $codes=array_unique(array_column(aaUitlegCodesInTekst((string)($r['full_melding']??'')),0)); if(!$codes)continue;
    $e=$r['eenheden']??[]; if(is_string($e))$e=json_decode($e,true)?:[];
    $units=[]; foreach($e as $u)if(is_array($u)&&!empty($u['naam']))$units[(string)$u['naam']]=true;
    foreach($codes as $c)$cc[$c]=($cc[$c]??0)+1;
    foreach($units as $u=>$_)$uc[$u]=($uc[$u]??0)+1;
    foreach($codes as $c)foreach($units as $u=>$_)$co[$c][$u]=($co[$c][$u]??0)+1;
  }
  $uit=[];
  foreach($co as $c=>$per){ $s=[]; foreach($per as $u=>$n)$s[$u]=($n/$cc[$c])*($n/$uc[$u]); $naam=aaUitlegKies($s); if($naam!==null)$uit[(string)$c]=$naam; }
  ksort($uit); return $uit;
}
/** The learned code map, from the last 90 days, refreshed every 6 hours in kv. */
function aaUitlegCodes(): array {
  static $c=null; if($c!==null)return $c;
  try{
    $r=aaKvRow('uitleg_codes_v1');
    if($r&&$r['at']>aaNow()-6*3600000){$c=aaParse((string)$r['value'],[]);return $c;}
    $q=aaDb()->prepare("SELECT full_melding, eenheden FROM meldingen WHERE landelijk = 0 AND datum > ? AND full_melding REGEXP ' 0[0-9]{5,6}[[:space:]]*$' ORDER BY datum DESC LIMIT 20000");
    $q->execute([aaNow()-90*86400000]);
    $c=aaUitlegCodesUit($q->fetchAll());
    aaKvSet('uitleg_codes_v1',aaJson($c));
  }catch(Throwable $e){ error_log('[aa uitleg] '.$e->getMessage()); $c=$c??[]; }
  return $c;
}

/** Masks the street in the text (same length, so offsets stay the same) to keep street names out of the recognition. */
function aaUitlegMasker(string $t, mixed $locatie): string {
  $l=trim((string)($locatie??'')); if(mb_strlen($l)<4)return $t;
  return (string)preg_replace_callback('/'.preg_quote($l,'/').'/iu',fn($m)=>str_repeat(' ',strlen($m[0])),$t);
}

/**
 * Recognises the kind. $t = the pager text, $start = offset where the kind may start (after priority and dispatch code).
 * Returns [soort for the API, [from, to] span of the kind in the text] or [null, null].
 */
function aaUitlegSoort(string $t, ?string $dienst, mixed $locatie=null, int $start=0): array {
  $kern=aaUitlegMasker($t,$locatie);
  // Unit codes at the end never count.
  $codes=aaUitlegCodesInTekst($kern); if($codes)$kern=substr($kern,0,$codes[0][1]);
  $kern=str_repeat(' ',$start).substr($kern,$start);
  $groepen=aaUitlegGroepen();
  // A cancelled alert: "(Intrekken Alarm Brw) OMS brandmelding ..." -> the kind after it, marked as cancelled.
  $intrek=null;
  if(preg_match('/\(\s*intrekken\s+alarm[^)]*\)/i',$kern,$im,PREG_OFFSET_CAPTURE)){ $intrek=[$im[0][1],$im[0][1]+strlen($im[0][0])]; $kern=substr_replace($kern,str_repeat(' ',strlen($im[0][0])),$im[0][1],strlen($im[0][0])); }
  $grootte=null;
  foreach(AA_UITLEG_GROOTTE as [$re,$gn,$ge])if(preg_match($re,$kern,$gm,PREG_OFFSET_CAPTURE)){ $grootte=[$gn,$ge,$gm[0][1],$gm[0][1]+strlen($gm[0][0])]; $kern=substr_replace($kern,str_repeat(' ',strlen($gm[0][0])),$gm[0][1],strlen($gm[0][0])); break; }
  $hit=null;
  foreach(aaUitlegSoorten() as $s){
    [$id,$sd]=$s; if($sd!==null&&$sd!==$dienst)continue;
    foreach($s[7] as $re)if(preg_match($re,$kern,$m,PREG_OFFSET_CAPTURE)){ $hit=[$s,$m[0][1],$m[0][1]+strlen($m[0][0])]; break 2; }
  }
  if(!$hit&&$intrek){ foreach(aaUitlegSoorten() as $s)if($s[0]==='intrekken'){$hit=[$s,$intrek[0],$intrek[1]];$intrek=null;break;} }
  if(!$hit)return [null,null];
  [$s,$van,$tot]=$hit;
  // Variants: brackets directly after the kind, e.g. "Stank/hind. lucht (gaslucht) (binnen)".
  $woorden=aaUitlegVariantWoorden(); $nl=[]; $en=[]; $sleutels=[]; $enMist=false;
  $rest=substr($kern,$tot);
  while(preg_match('/^\s*\(([^()]{1,60})\)/',$rest,$vm)){
    $tot+=strlen($vm[0]); $rest=substr($rest,strlen($vm[0]));
    $inhoud=trim($vm[1]," :");
    // Unit or officer codes between brackets (OVD-B, AGS, Pel. Log. 1) are no variant.
    if($inhoud===''||!preg_match('/\p{Ll}/u',$inhoud)||preg_match('/^(pel\.|coord\.)/i',$inhoud))continue;
    $bn=[]; $be=[]; $onbekend=false;
    foreach(preg_split('/\s*,\s*/',$inhoud) as $w){
      $k=mb_strtolower(trim($w," :")); if($k==='')continue; $sleutels[]=$k;
      if(isset($woorden[$k])){ if($woorden[$k][0]!==''){$bn[]=$woorden[$k][0];$be[]=$woorden[$k][1];} }
      elseif(preg_match('/^[\p{L} \/-]{2,30}$/u',$k)){ $bn[]=$k; $onbekend=true; }
    }
    if($bn){ $nl[]=implode(', ',$bn); if(!$onbekend)$en[]=implode(', ',$be); else $enMist=true; }
  }
  // The kind's own words in the brackets add nothing ("Ass. Ambu (reanimatie)" stays apart; "Herbezet. (herbezetting)" is left out above).
  $titel=$s[3]; $titelEn=$s[4]; $uitleg=$s[5]; $uitlegEn=$s[6];
  if($nl){ $titel.=': '.implode(' ',array_unique($nl)); }
  if($en&&!$enMist){ $titelEn.=': '.implode(' ',array_unique($en)); }
  $per=$s[8]??[];
  if($per){
    $kandidaten=[implode(' ',$sleutels)]; foreach($sleutels as $k)$kandidaten[]=$k;
    foreach($kandidaten as $k)if(isset($per[$k])){[$uitleg,$uitlegEn]=$per[$k];break;}
  }
  if($grootte&&$s[2]==='brand'){ $titel.=' ('.$grootte[0].')'; $titelEn.=' ('.$grootte[1].')';
    $uitleg.=' De meldkamer schaalt op naar een '.$grootte[0].', dus er gaan meer brandweerwagens.'; $uitlegEn.=' Dispatch has scaled up to a '.$grootte[1].', so more fire engines are sent.'; }
  if($intrek&&$s[0]!=='intrekken'){ $titel='Ingetrokken: '.$titel; $titelEn='Cancelled: '.$titelEn;
    $uitleg='De meldkamer heeft deze alarmering ingetrokken: de eenheden hoeven niet (meer) te gaan. Het ging om: '.lcfirst($uitleg);
    $uitlegEn='Dispatch has cancelled this alert: the units do not need to go (any more). It was about: '.lcfirst($uitlegEn); }
  [$gn,$ge]=$groepen[$s[2]];
  $soort=['id'=>$s[0],'dienst'=>$s[1]??($dienst?:null),'groep'=>$gn,'titel'=>$titel,'uitleg'=>$uitleg,'titel_en'=>$titelEn,'uitleg_en'=>$uitlegEn,'groep_en'=>$ge];
  return [$soort,[$van,$tot]];
}

/** Abbreviation id: lower case letters and digits only ("hind." -> "hind", "P 1" -> "p1"). */
function aaUitlegId(string $term): string { return (string)preg_replace('/[^a-z0-9]/','',mb_strtolower(class_exists('Normalizer')?(Normalizer::normalize($term,Normalizer::FORM_D)?:$term):$term)); }

/**
 * Builds the whole answer for one alert (array as from aaGetMelding) and the learned code map. No database access.
 */
function aaUitlegMaak(array $m, array $codeMap=[]): array {
  $t=aaUitlegTekst($m); $dienst=$m['dienst']??null; $len=strlen($t);
  $treffers=[]; // [from, to, id, term, nl, en]
  $bezet=function(int $a,int $b)use(&$treffers):bool{ foreach($treffers as $x)if($a<$x[1]&&$b>$x[0])return true; return false; };
  $lijst=[]; foreach(aaAfkortingen()['items'] as $a)$lijst[$a['term']]=$a;
  $start=0;
  // 1. Priority.
  if($p=aaUitlegPrio($t)){ $def=$lijst[$p[3]]??($lijst[strtoupper($p[3])]??null);
    if($def){ $treffers[]=[$p[1],$p[1]+strlen($p[0]),$p[2],$p[0],$def['uitleg'],$def['uitleg_en']]; $start=$p[1]+strlen($p[0]); } }
  // 2. Dispatch code right after it (BON-03).
  if(preg_match('/\G\s*([A-Z]{2,4}-\d{2})\b/',$t,$mk,PREG_OFFSET_CAPTURE,$start)){
    [$n,$e]=aaUitlegMeldkamer($mk[1][0]); $treffers[]=[$mk[1][1],$mk[1][1]+strlen($mk[1][0]),aaUitlegId($mk[1][0]),$mk[1][0],$n,$e]; $start=$mk[1][1]+strlen($mk[1][0]); }
  // 3. Unit codes at the end.
  $eenheden=[]; foreach(($m['eenheden']??[]) as $u)if(is_array($u)&&!empty($u['naam']))$eenheden[(string)$u['naam']]=1.0;
  $codes=aaUitlegCodesInTekst($t);
  foreach($codes as [$c,$o]){
    $naam=$codeMap[$c]??(count($codes)===1?aaUitlegKies($eenheden):null);
    // A 6-digit capcode 0RRNNNN-style (0 + region + number) is also the unit's call sign: 062641 = 06-2641.
    $rn=strlen($c)===6?' Roepnummer '.substr($c,0,2).'-'.substr($c,2).'.':''; $rnEn=$rn!==''?' Call sign '.substr($c,0,2).'-'.substr($c,2).'.':'';
    $treffers[]=[$o,$o+strlen($c),'cap'.$c,$c,
      ($naam?"Capcode van de gealarmeerde eenheid: $naam.":'Capcode van een gealarmeerde eenheid of groep. Welke precies is (nog) niet bekend.').$rn,
      ($naam?"Capcode of the alerted unit: $naam.":'Capcode of an alerted unit or group. Which one exactly is not known (yet).').$rnEn];
  }
  // 4. The kind.
  [$soort,$span]=aaUitlegSoort($t,$dienst,$m['locatie']??null,$start);
  // 5. Terms from /v1/afkortingen and the extra terms; longest first, never overlapping, never the priority codes (A1 is also a motorway).
  $termen=[];
  foreach($lijst as $a){ if(($a['in_tekst']??true)===false||preg_match('/^([AB][0-3]|P[1-3])$/',$a['term']))continue; $termen[]=[$a['term'],$a['uitleg'],$a['uitleg_en'],(bool)$a['hoofdletters']]; }
  usort($termen,fn($a,$b)=>mb_strlen($b[0])<=>mb_strlen($a[0]));
  $zoek=aaUitlegMasker($t,$m['locatie']??null);
  foreach($termen as [$term,$nl,$en,$hoofd]){
    $re='/(?<![\p{L}\p{N}])'.preg_quote($term,'/').(preg_match('/[\p{L}\p{N}]$/u',$term)?'(?![\p{L}\p{N}])':'').'/u'.($hoofd?'':'i');
    if(!preg_match_all($re,$zoek,$mm,PREG_OFFSET_CAPTURE))continue;
    foreach($mm[0] as [$w,$o]){
      $a=$o; $b=$o+strlen($w); if($bezet($a,$b))continue;
      // A plain word inside the kind (Liftopsluiting, Nacontrole) is already explained by the kind itself.
      if($span&&$a>=$span[0]&&$a<$span[1]&&!$hoofd&&!str_contains($term,'.')&&mb_strlen($term)>5)continue;
      $treffers[]=[$a,$b,aaUitlegId($term),substr($t,$a,$b-$a),$nl,$en];
    }
  }
  usort($treffers,fn($a,$b)=>$a[0]<=>$b[0]);
  $delen=[]; $afk=[]; $pos=0;
  foreach($treffers as [$a,$b,$id,$term,$nl,$en]){
    if($a<$pos)continue;
    if($a>$pos)$delen[]=['t'=>substr($t,$pos,$a-$pos)];
    $delen[]=['t'=>substr($t,$a,$b-$a),'id'=>$id]; $pos=$b;
    if(!isset($afk[$id]))$afk[$id]=['id'=>$id,'term'=>$term,'uitleg'=>$nl,'uitleg_en'=>$en];
  }
  if($pos<$len)$delen[]=['t'=>substr($t,$pos)];
  return ['soort'=>$soort,'afkortingen'=>array_values($afk),'delen'=>$delen,'bron'=>AA_UITLEG_BRON,'bron_en'=>AA_UITLEG_BRON_EN];
}

/** Route handler: 404 for unknown or hidden alerts. */
function aaUitlegVoor(string $guid, bool $landelijk=false): ?array {
  $m=aaGetMelding($guid,false,$landelijk); if(!$m)return null;
  return aaUitlegMaak($m,aaUitlegCodes());
}
