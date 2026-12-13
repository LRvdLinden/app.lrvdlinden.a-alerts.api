<?php
// Aircraft recorded worldwide, three times a minute: PH-UTL (Max Verstappen, hex 4867e6; never shown in A-Alerts) and PH-GOV
// (the government aircraft) by registration, and the Belgian SAR NH90 RN-01 (112Heli only) by hex. Positions only go into the table jet_posities. From airplanes.live,
// adsb.fi or adsb.lol (within its daily budget), see aa/adsb-bronnen.php.
declare(strict_types=1);
require_once __DIR__ . '/adsb-bronnen.php';

const AA_JETS = [
  ['hex' => '4867e6', 'registratie' => 'PH-UTL', 'soort' => 'bijzonder', 'icoon' => 'verstappen', 'naam' => 'Max Verstappen (PH-UTL)'],
  ['hex' => null, 'registratie' => 'PH-GOV', 'soort' => 'regering', 'icoon' => 'phgov', 'naam' => 'Regeringsvliegtuig PH-GOV'],
  // The Belgian SAR NH90 RN-01 (Koksijde), for 112Heli: looked up by hex (its registration is not always in the feeds);
  // like Max only in /v1/lucht with ?bijzonder=1, so the A-Alerts map stays Dutch.
  ['hex' => '44f6a0', 'registratie' => 'RN-01', 'soort' => 'defensie', 'icoon' => 'nh90', 'naam' => 'SAR RN-01', 'opHex' => true, 'alleen112' => true],
];


/** Returns how many new positions were stored. */
function aaJetTick(): int {
  $db = aaDb(); $nieuw = 0;
  foreach (AA_JETS as $jet) {
    // airplanes.live, adsb.fi, then adsb.lol within its daily budget (aa/adsb-bronnen.php).
    [$body, $bron, $code] = !empty($jet['opHex']) ? aaAdsbHex($jet['hex']) : aaAdsbRegistratie($jet['registratie']);
    if (!is_array($body)) { aaKvSet('jet_fout', aaJson(['at' => aaIso(aaNow()), 'toestel' => $jet['registratie'], 'bron' => $bron, 'http' => $code])); $ronde[$jet['registratie']] = ['bron' => $bron, 'http' => $code]; continue; }
    $now = (int)$body['now'];
    foreach ($body['ac'] as $ac) {
      if (!is_array($ac)) continue;
      $zelfde = strtoupper(trim((string)($ac['r'] ?? ''))) === $jet['registratie'] || ($jet['hex'] && strtolower((string)($ac['hex'] ?? '')) === $jet['hex']);
      if (!$zelfde) continue;
      $p = aaPositie($ac); if (!$p) continue;
      $at = $now - (int)round($p['oud'] * 1000);
      $grond = ($ac['alt_baro'] ?? null) === 'ground';
      $st = $db->prepare('INSERT IGNORE INTO jet_posities (hex, registratie, callsign, type, at, lat, lon, hoogte_ft, op_grond, snelheid_kt, koers, stijgsnelheid_fpm, squawk, bron, ontvangen)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
      $st->execute([strtolower((string)($ac['hex'] ?? $jet['hex'] ?? '')), $jet['registratie'], trim((string)($ac['flight'] ?? '')) ?: null, aaOr($ac['t'] ?? null),
        $at, $p['lat'], $p['lon'], $grond ? 0 : aaRond($ac['alt_baro'] ?? null), $grond ? 1 : 0, aaRond($ac['gs'] ?? null),
        aaRond($ac['track'] ?? null) ?? aaRond($ac['true_heading'] ?? null), aaRond($ac['baro_rate'] ?? null), aaOr($ac['squawk'] ?? null), $bron, aaNow()]);
      $nieuw += $st->rowCount();
    }
    $ronde[$jet['registratie']] = ['bron' => $bron, 'http' => $code ?? null];
  }
  aaKvSet('jet_laatste', aaJson(['at' => aaIso(aaNow()), 'nieuw' => $nieuw, 'per_toestel' => $ronde ?? []]));
  return $nieuw;
}

/**
 * Dutch defence and the NATO AWACS worldwide: once a minute the list of all military aircraft (/v2/mil), kept in kv
 * "defensie_wereld" in the /v1/lucht format; /v1/lucht adds them (aaDefensieWereldToestellen).
 */
function aaDefensieWereldTick(): int {
  require_once __DIR__ . '/lucht.php';
  if (aaNow() - (int)(aaKvGet('defensie_wereld_at') ?? 0) < 55000) return 0;
  aaKvSet('defensie_wereld_at', (string)aaNow());
  [$body, $bron, $code] = aaAdsbMil();
  if (!is_array($body)) { aaKvSet('defensie_wereld_fout', aaJson(['at' => aaIso(aaNow()), 'bron' => $bron, 'http' => $code])); return 0; }
  $now = (int)$body['now'];
  $lijst = array_values(array_filter(aaLuchtLijst($body['ac'], $now, [], []), fn($t) => $t['soort'] === 'navo' || ($t['soort'] === 'defensie' && aaIsNederlands($t['hex']))));
  foreach ($lijst as &$t) { $t['wereldwijd'] = true; } unset($t);
  aaKvSet('defensie_wereld', aaJson(['at' => aaNow(), 'bron' => $bron, 'toestellen' => $lijst]));
  return count($lijst);
}
/** The worldwide defence aircraft of the last minute and a half (empty when the feed is older). */
function aaDefensieWereldToestellen(): array {
  $d = aaParse(aaKvGet('defensie_wereld'), null);
  if (!is_array($d) || aaNow() - (int)($d['at'] ?? 0) > 150000) return [];
  return array_values(array_filter($d['toestellen'] ?? [], fn($t) => aaNow() - (aaMs($t['gezien'] ?? null) ?? 0) < 180000));
}

/**
 * The jets as /v1/lucht aircraft, worldwide, last known position of the past 10 minutes, same fields as the other aircraft.
 * PH-GOV is always in /v1/lucht (also for A-Alerts itself); Max only with ?bijzonder=1 (112Heli), never on the A-Alerts map.
 */
function aaJetToestellen(bool $metBijzonder): array {
  $out = [];
  $q = aaDb()->prepare('SELECT * FROM jet_posities WHERE registratie = ? AND at >= ? ORDER BY at DESC LIMIT 1');
  foreach (AA_JETS as $jet) {
    if (($jet['soort'] === 'bijzonder' || !empty($jet['alleen112'])) && !$metBijzonder) continue;
    $q->execute([$jet['registratie'], aaNow() - 600000]); $r = $q->fetch(); if (!$r) continue;
    $out[] = ['id' => 'lucht-' . $r['hex'], 'soort' => $jet['soort'], 'icoon' => $jet['icoon'], 'naam' => $jet['naam'],
      'callsign' => $r['callsign'] ?: null, 'registratie' => $jet['registratie'], 'type' => $r['type'] ?: null, 'hex' => $r['hex'],
      'lat' => (float)$r['lat'], 'lon' => (float)$r['lon'], 'koers' => $r['koers'] === null ? null : (int)$r['koers'],
      'hoogte_ft' => $r['hoogte_ft'] === null ? null : (int)$r['hoogte_ft'], 'op_grond' => (bool)$r['op_grond'],
      'snelheid_kt' => $r['snelheid_kt'] === null ? null : (int)$r['snelheid_kt'], 'gezien' => aaIso((int)$r['at']), 'wereldwijd' => true];
  }
  return $out;
}
