-- A-Alerts API on MariaDB: the same tables and columns as the Cloudflare Worker (p2000-apeldoorn/worker/schema.sql),
-- so the logic and the answers can be ported one to one. Times are unix milliseconds, as in the Worker.
-- Only CREATE TABLE IF NOT EXISTS: running it again changes nothing.
CREATE TABLE IF NOT EXISTS meldingen (
  guid VARCHAR(64) NOT NULL PRIMARY KEY,
  title TEXT NOT NULL,
  full_melding TEXT,
  dienst VARCHAR(32),
  prioriteit VARCHAR(8),
  datum BIGINT NOT NULL,
  locatie VARCHAR(255),
  lat DOUBLE,
  lon DOUBLE,
  stad VARCHAR(96),
  regio VARCHAR(128),
  capcode VARCHAR(32),
  categorie VARCHAR(128),
  grip VARCHAR(16),
  opschaling VARCHAR(128),
  eenheden MEDIUMTEXT,
  voertuigen MEDIUMTEXT,
  link VARCHAR(512),
  views INT NOT NULL DEFAULT 0,
  created_at BIGINT NOT NULL,
  incident VARCHAR(64),
  vlaggen VARCHAR(64),
  dedup_key TEXT,
  dedup_hash CHAR(64) AS (SHA2(dedup_key,256)) PERSISTENT,
  bron VARCHAR(16),
  UNIQUE KEY meldingen_dedup (dedup_hash),
  KEY meldingen_datum (datum),
  KEY meldingen_incident (incident),
  KEY meldingen_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS devices (
  token VARCHAR(255) NOT NULL PRIMARY KEY,
  platform VARCHAR(16) NOT NULL,
  environment VARCHAR(16) NOT NULL,
  language VARCHAR(8),
  app_version VARCHAR(32),
  enabled TINYINT NOT NULL DEFAULT 1,
  plaatsen TEXT NOT NULL,
  diensten TEXT NOT NULL,
  prioriteiten TEXT NOT NULL,
  quiet TINYINT NOT NULL DEFAULT 0,
  quiet_from INT NOT NULL DEFAULT 1380,
  quiet_to INT NOT NULL DEFAULT 420,
  critical TINYINT NOT NULL DEFAULT 1,
  radius_km DOUBLE,
  lat DOUBLE,
  lon DOUBLE,
  created_at BIGINT NOT NULL,
  updated_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS outbox (
  guid VARCHAR(64) NOT NULL, token VARCHAR(255) NOT NULL, created_at BIGINT NOT NULL, PRIMARY KEY (guid, token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS weather (guid VARCHAR(64) NOT NULL PRIMARY KEY, data MEDIUMTEXT NOT NULL, fetched_at BIGINT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS kv (`key` VARCHAR(191) NOT NULL PRIMARY KEY, value MEDIUMTEXT, at BIGINT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS overrides (
  guid VARCHAR(64) NOT NULL PRIMARY KEY, hidden TINYINT NOT NULL DEFAULT 0, title TEXT, categorie VARCHAR(128), locatie VARCHAR(255),
  lat DOUBLE, lon DOUBLE, updated_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS installs (
  id VARCHAR(96) NOT NULL PRIMARY KEY, platform VARCHAR(16) NOT NULL, model VARCHAR(96), os_version VARCHAR(32), app_version VARCHAR(32),
  build VARCHAR(32), apple_login TINYINT NOT NULL DEFAULT 0, push TINYINT NOT NULL DEFAULT 0, language VARCHAR(8),
  first_seen BIGINT NOT NULL, last_seen BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS install_days (day VARCHAR(10) NOT NULL, id VARCHAR(96) NOT NULL, PRIMARY KEY (day, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS visits (
  day VARCHAR(10) NOT NULL, visitor VARCHAR(96) NOT NULL, pages INT NOT NULL DEFAULT 1, device VARCHAR(32), PRIMARY KEY (day, visitor)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS pageviews (day VARCHAR(10) NOT NULL, path VARCHAR(191) NOT NULL, n INT NOT NULL DEFAULT 0, PRIMARY KEY (day, path)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS admin_devices (
  token VARCHAR(255) NOT NULL PRIMARY KEY, environment VARCHAR(16) NOT NULL, platform VARCHAR(16), created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS waarschuwingen (
  id VARCHAR(191) NOT NULL PRIMARY KEY, bron VARCHAR(32) NOT NULL, titel TEXT, tekst MEDIUMTEXT, tekst_en MEDIUMTEXT, plaats VARCHAR(96),
  niveau VARCHAR(16), soort VARCHAR(96), start_at BIGINT NOT NULL, end_at BIGINT, status VARCHAR(16) NOT NULL, gebied MEDIUMTEXT,
  lat DOUBLE, lon DOUBLE, link VARCHAR(512), first_seen BIGINT NOT NULL, updated_at BIGINT NOT NULL, notified VARCHAR(16),
  KEY waarschuwingen_start (start_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS waarschuwing_knmi (id VARCHAR(191) NOT NULL PRIMARY KEY, data MEDIUMTEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS device_prefs (token VARCHAR(255) NOT NULL PRIMARY KEY, data MEDIUMTEXT NOT NULL, updated_at BIGINT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS waarschuwing_overrides (id VARCHAR(191) NOT NULL PRIMARY KEY, hidden TINYINT NOT NULL DEFAULT 0, ended_at BIGINT, updated_at BIGINT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS admin_prefs (token VARCHAR(255) NOT NULL PRIMARY KEY, bronnen INT NOT NULL DEFAULT 1, updated_at BIGINT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS downloads (
  day VARCHAR(10) NOT NULL, app VARCHAR(32) NOT NULL, version VARCHAR(32) NOT NULL, visitor VARCHAR(96) NOT NULL, at BIGINT NOT NULL,
  PRIMARY KEY (day, app, version, visitor)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS heli_posities (
  heli VARCHAR(40) NOT NULL, at BIGINT NOT NULL, lat DOUBLE NOT NULL, lon DOUBLE NOT NULL,
  hoogte_ft INT, snelheid_kt INT, koers INT, grond TINYINT NOT NULL DEFAULT 0, PRIMARY KEY (heli, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Housekeeping deletes by age alone (48 hours of positions); without this index each run reads the whole table.
CREATE INDEX IF NOT EXISTS heli_posities_at ON heli_posities (at);
CREATE TABLE IF NOT EXISTS status_dag (
  onderdeel VARCHAR(48) NOT NULL, dag VARCHAR(10) NOT NULL, ok INT NOT NULL DEFAULT 0, warn INT NOT NULL DEFAULT 0,
  down INT NOT NULL DEFAULT 0, maint INT NOT NULL DEFAULT 0, PRIMARY KEY (onderdeel, dag)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS status_push (
  bucket BIGINT NOT NULL, platform VARCHAR(16) NOT NULL, ok INT NOT NULL DEFAULT 0, fail INT NOT NULL DEFAULT 0,
  lat_sum BIGINT NOT NULL DEFAULT 0, lat_n INT NOT NULL DEFAULT 0, PRIMARY KEY (bucket, platform)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS status_incidenten (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, titel TEXT NOT NULL, titel_en TEXT, soort VARCHAR(32) NOT NULL, onderdelen TEXT NOT NULL,
  start_at BIGINT NOT NULL, eind_at BIGINT, gepland_start BIGINT, gepland_eind BIGINT, updates MEDIUMTEXT NOT NULL,
  created_at BIGINT NOT NULL, updated_at BIGINT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS melding_routes (guid VARCHAR(64) NOT NULL PRIMARY KEY, data MEDIUMTEXT NOT NULL, at BIGINT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS melding_feedback (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, guid VARCHAR(96) NOT NULL, reden VARCHAR(48) NOT NULL, toelichting TEXT, lat DOUBLE, lon DOUBLE,
  platform VARCHAR(16), bron VARCHAR(32), at BIGINT NOT NULL, status VARCHAR(16) NOT NULL DEFAULT 'open', KEY melding_feedback_at (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS device_install (
  token VARCHAR(255) NOT NULL PRIMARY KEY, install_id VARCHAR(96) NOT NULL, at BIGINT NOT NULL, KEY device_install_id (install_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS nieuws (
  id VARCHAR(64) NOT NULL PRIMARY KEY, soort VARCHAR(16) NOT NULL, bron VARCHAR(32) NOT NULL, ref VARCHAR(191),
  titel TEXT NOT NULL, intro MEDIUMTEXT, plaats VARCHAR(96), lat DOUBLE, lon DOUBLE, url VARCHAR(512),
  categorie VARCHAR(96), status VARCHAR(16), niveau VARCHAR(16),
  at BIGINT NOT NULL, updated_at BIGINT NOT NULL, created_at BIGINT NOT NULL,
  data MEDIUMTEXT, foto VARCHAR(96), hidden TINYINT NOT NULL DEFAULT 0, notified VARCHAR(16),
  KEY nieuws_at (at), KEY nieuws_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS nieuws_updates (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, nieuws_id VARCHAR(64) NOT NULL, titel TEXT, tekst MEDIUMTEXT, url VARCHAR(512), foto VARCHAR(96),
  at BIGINT NOT NULL, created_at BIGINT NOT NULL, KEY nieuws_updates_n (nieuws_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS nieuws_liveblog (id VARCHAR(64) NOT NULL PRIMARY KEY, at BIGINT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS nieuws_stockfoto (id VARCHAR(64) NOT NULL PRIMARY KEY, foto VARCHAR(191) NOT NULL, at BIGINT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS nieuws_fotos (id VARCHAR(96) NOT NULL PRIMARY KEY, mime VARCHAR(48) NOT NULL, data LONGBLOB NOT NULL, at BIGINT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS widget_sites (site VARCHAR(191) NOT NULL PRIMARY KEY, widgets TEXT, eerst BIGINT NOT NULL, laatst BIGINT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS widget_views (site VARCHAR(191) NOT NULL, dag VARCHAR(10) NOT NULL, n INT NOT NULL DEFAULT 0, PRIMARY KEY (site, dag)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS widget_blok (site VARCHAR(191) NOT NULL PRIMARY KEY, at BIGINT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS post_inzet (post VARCHAR(96) NOT NULL, incident VARCHAR(64) NOT NULL, at BIGINT NOT NULL, PRIMARY KEY (post, incident)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Order of rows with the same time, as the Worker database returns them (its rowid), then the own insert order.
ALTER TABLE meldingen ADD COLUMN IF NOT EXISTS volgorde BIGINT NULL;
ALTER TABLE waarschuwingen ADD COLUMN IF NOT EXISTS volgorde BIGINT NULL;
-- Text columns wide enough for everything the Worker stores (SQLite TEXT has no length): nothing is ever cut off.
ALTER TABLE meldingen MODIFY COLUMN locatie TEXT, MODIFY COLUMN stad VARCHAR(191), MODIFY COLUMN regio TEXT, MODIFY COLUMN categorie TEXT, MODIFY COLUMN opschaling TEXT, MODIFY COLUMN link TEXT, MODIFY COLUMN grip VARCHAR(64), MODIFY COLUMN vlaggen TEXT, MODIFY COLUMN capcode VARCHAR(191);
ALTER TABLE waarschuwingen MODIFY COLUMN plaats TEXT, MODIFY COLUMN niveau VARCHAR(64), MODIFY COLUMN soort TEXT, MODIFY COLUMN link TEXT, MODIFY COLUMN notified TEXT, MODIFY COLUMN bron VARCHAR(64);
ALTER TABLE nieuws MODIFY COLUMN ref TEXT, MODIFY COLUMN plaats TEXT, MODIFY COLUMN url TEXT, MODIFY COLUMN categorie TEXT, MODIFY COLUMN status VARCHAR(64), MODIFY COLUMN niveau VARCHAR(64), MODIFY COLUMN foto VARCHAR(191), MODIFY COLUMN notified TEXT, MODIFY COLUMN bron VARCHAR(64), MODIFY COLUMN soort VARCHAR(64);
ALTER TABLE nieuws_updates MODIFY COLUMN url TEXT, MODIFY COLUMN foto VARCHAR(191);
ALTER TABLE overrides MODIFY COLUMN categorie TEXT, MODIFY COLUMN locatie TEXT;
ALTER TABLE devices MODIFY COLUMN language VARCHAR(64), MODIFY COLUMN app_version VARCHAR(191), MODIFY COLUMN platform VARCHAR(64), MODIFY COLUMN environment VARCHAR(64);
ALTER TABLE installs MODIFY COLUMN model TEXT, MODIFY COLUMN os_version TEXT, MODIFY COLUMN app_version TEXT, MODIFY COLUMN build TEXT, MODIFY COLUMN language VARCHAR(64), MODIFY COLUMN platform VARCHAR(64);
ALTER TABLE visits MODIFY COLUMN device TEXT;
ALTER TABLE melding_feedback MODIFY COLUMN reden VARCHAR(191), MODIFY COLUMN platform VARCHAR(64), MODIFY COLUMN bron VARCHAR(191), MODIFY COLUMN status VARCHAR(64);
ALTER TABLE status_incidenten MODIFY COLUMN soort VARCHAR(191);
ALTER TABLE downloads MODIFY COLUMN app VARCHAR(96), MODIFY COLUMN version VARCHAR(96);
ALTER TABLE admin_devices MODIFY COLUMN environment VARCHAR(64), MODIFY COLUMN platform VARCHAR(64);
ALTER TABLE nieuws_fotos MODIFY COLUMN mime VARCHAR(191);
ALTER TABLE status_dag MODIFY COLUMN onderdeel VARCHAR(191);
-- Devices that registered with this API themselves (the TestFlight app on api.a-alerts.nl): kept by the D1 copy, and the
-- only ones that get pushes while PUSH_ACTIEF is "eigen" (the Worker still serves everybody else).
ALTER TABLE devices ADD COLUMN IF NOT EXISTS eigen TINYINT NOT NULL DEFAULT 0;
-- Registered through the old Worker address (it only passes requests on since 21-11-2026): an old app version. Only
-- such a device can be signed off through that address; app 2.0.2+ signs off there once and must keep its registration.
ALTER TABLE devices ADD COLUMN IF NOT EXISTS via_worker TINYINT NOT NULL DEFAULT 0;

-- Positions of one private jet that is only recorded (never shown on a map in A-Alerts): PH-UTL (hex 4867e6).
CREATE TABLE IF NOT EXISTS jet_posities (
  id BIGINT AUTO_INCREMENT PRIMARY KEY,
  hex VARCHAR(8) NOT NULL,
  registratie VARCHAR(16) NULL,
  callsign VARCHAR(16) NULL,
  type VARCHAR(8) NULL,
  at BIGINT NOT NULL,
  lat DOUBLE NOT NULL,
  lon DOUBLE NOT NULL,
  hoogte_ft INT NULL,
  op_grond TINYINT NOT NULL DEFAULT 0,
  snelheid_kt INT NULL,
  koers INT NULL,
  stijgsnelheid_fpm INT NULL,
  squawk VARCHAR(8) NULL,
  bron VARCHAR(16) NOT NULL,
  ontvangen BIGINT NOT NULL,
  UNIQUE KEY jet_hex_at (hex, at),
  KEY jet_at (at)
);

-- Nationwide access per device (beheer only). meldingen.landelijk = 1: an alert outside the working area, kept 7 days and
-- only shown to devices whose install has landelijk = 1. Every other query reads landelijk = 0 (AA_SELECT in meldingen.php).
ALTER TABLE meldingen ADD COLUMN IF NOT EXISTS landelijk TINYINT NOT NULL DEFAULT 0;
CREATE INDEX IF NOT EXISTS meldingen_landelijk_datum ON meldingen (landelijk, datum);
CREATE INDEX IF NOT EXISTS meldingen_lat ON meldingen (lat);
ALTER TABLE installs ADD COLUMN IF NOT EXISTS landelijk TINYINT NOT NULL DEFAULT 0;
ALTER TABLE installs ADD COLUMN IF NOT EXISTS landelijk_sinds BIGINT NULL;
CREATE INDEX IF NOT EXISTS installs_landelijk ON installs (landelijk);
CREATE INDEX IF NOT EXISTS installs_last_seen ON installs (last_seen);
-- Push area of a device: regio (as before), nl or straal; only effective while its install has landelijk = 1.
ALTER TABLE devices ADD COLUMN IF NOT EXISTS gebied VARCHAR(8) NOT NULL DEFAULT 'regio';
CREATE INDEX IF NOT EXISTS devices_gebied ON devices (gebied);
-- Warnings outside the working area (NL-Alert, Burgernet, Vermist Kind, KNMI per province): landelijk = 1, only for devices
-- with nationwide access. Every other query reads landelijk = 0 (AA_PUBLIC_SELECT in waarschuwingen.php).
ALTER TABLE waarschuwingen ADD COLUMN IF NOT EXISTS landelijk TINYINT NOT NULL DEFAULT 0;
CREATE INDEX IF NOT EXISTS waarschuwingen_landelijk_start ON waarschuwingen (landelijk, start_at);
-- Safety region (1-25, data/veiligheidsregios.json) of an alert: working area 6, nationwide by point or region name, 0 unknown.
ALTER TABLE meldingen ADD COLUMN IF NOT EXISTS vr TINYINT NULL;
CREATE INDEX IF NOT EXISTS meldingen_vr ON meldingen (vr, datum);
-- Chosen safety regions of a device with nationwide access ("1,6,17"; empty = the whole country).
ALTER TABLE devices ADD COLUMN IF NOT EXISTS veiligheidsregios VARCHAR(100) NULL;

-- ------------------------------------------------------------------ 2.1.1 Databronnen en statistieken (databronnen*.php)
-- Only new tables and new columns: nothing existing changes, running it again changes nothing.
-- State of every external source (the definitions live in databronnen.php; this row keeps beheer settings and sync state).
CREATE TABLE IF NOT EXISTS databron (
  id VARCHAR(48) NOT NULL PRIMARY KEY, actief TINYINT NULL, frequentie_s INT NULL, features MEDIUMTEXT, notificaties TINYINT NULL, config MEDIUMTEXT,
  etag VARCHAR(255), last_modified VARCHAR(64), gepubliceerd BIGINT, laatste_sync BIGINT, laatste_succes BIGINT, volgende_sync BIGINT, duur_ms INT,
  records_nieuw INT NOT NULL DEFAULT 0, records_gewijzigd INT NOT NULL DEFAULT 0, records_totaal INT NOT NULL DEFAULT 0, status VARCHAR(24), fout TEXT,
  nieuwste_periode VARCHAR(16), oudste_periode VARCHAR(16), eerste_import_klaar TINYINT NOT NULL DEFAULT 0, updated_at BIGINT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Metadata and versions of the datasets of a source (CBS TableInfos Modified, reason of delivery, period).
CREATE TABLE IF NOT EXISTS databron_dataset (
  bron VARCHAR(48) NOT NULL, dataset VARCHAR(48) NOT NULL, titel TEXT, gewijzigd_bron VARCHAR(40), reden VARCHAR(64), periode VARCHAR(40), frequentie VARCHAR(40),
  metadata MEDIUMTEXT, versie INT NOT NULL DEFAULT 0, opgehaald BIGINT, PRIMARY KEY (bron, dataset)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS databron_dataset_versie (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, bron VARCHAR(48) NOT NULL, dataset VARCHAR(48) NOT NULL, versie INT NOT NULL, gewijzigd_bron VARCHAR(40), reden VARCHAR(64),
  at BIGINT NOT NULL, KEY databron_dataset_versie_ds (bron, dataset)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Statistical records: one series per source, dataset, area, category and measure; one value per period. Together they hold
-- bron, dataset, extern id, geo niveau/code/naam, categorie, subcategorie, waarde, eenheid, periode, publicatie-, import- en wijzigingsdatum en voorlopig.
CREATE TABLE IF NOT EXISTS stat_reeks (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, bron VARCHAR(48) NOT NULL, dataset VARCHAR(48) NOT NULL, geo_niveau VARCHAR(16) NOT NULL, geo_code VARCHAR(16) NOT NULL,
  geo_naam VARCHAR(191), categorie VARCHAR(48) NOT NULL, subcategorie VARCHAR(96), meting VARCHAR(64) NOT NULL, eenheid VARCHAR(32), aangemaakt BIGINT,
  UNIQUE KEY stat_reeks_uniek (bron, dataset, geo_code, categorie, meting), KEY stat_reeks_geo (geo_code), KEY stat_reeks_cat (bron, dataset, categorie)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS stat_waarde (
  reeks BIGINT NOT NULL, periode VARCHAR(10) NOT NULL, periode_type CHAR(1) NOT NULL, waarde DOUBLE NULL, extern_id VARCHAR(40), voorlopig TINYINT NOT NULL DEFAULT 0,
  gepubliceerd BIGINT, geimporteerd BIGINT NOT NULL, gewijzigd BIGINT NOT NULL, PRIMARY KEY (reeks, periode), KEY stat_waarde_periode (periode)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Messages of the police (API and RSS) and the safety regions: news, missing persons, wanted, witness calls, incidents.
CREATE TABLE IF NOT EXISTS bericht (
  id VARCHAR(80) NOT NULL PRIMARY KEY, bron VARCHAR(32) NOT NULL, soort VARCHAR(24) NOT NULL, titel TEXT NOT NULL, intro MEDIUMTEXT, tekst_html MEDIUMTEXT,
  plaats VARCHAR(191), gemeente_code VARCHAR(8), regio VARCHAR(6), lat DOUBLE, lon DOUBLE, gepubliceerd BIGINT NOT NULL, bijgewerkt BIGINT, status VARCHAR(16) NOT NULL,
  url TEXT, afbeelding TEXT, afbeeldingen MEDIUMTEXT, afbeelding_credit VARCHAR(191), incident_id VARCHAR(64), updates MEDIUMTEXT, hash CHAR(40),
  eerst_gezien BIGINT NOT NULL, laatst_gezien BIGINT, gecontroleerd BIGINT, notified VARCHAR(16),
  KEY bericht_soort (soort, status, gepubliceerd), KEY bericht_bron (bron, gepubliceerd), KEY bericht_regio (regio, gepubliceerd), KEY bericht_gemeente (gemeente_code), KEY bericht_incident (incident_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Public locations of the emergency services (police stations, fire stations, ambulance posts, MMT bases).
CREATE TABLE IF NOT EXISTS hulpdienst_locatie (
  id VARCHAR(96) NOT NULL PRIMARY KEY, type VARCHAR(16) NOT NULL, naam VARCHAR(191) NOT NULL, adres VARCHAR(191), postcode VARCHAR(12), plaats VARCHAR(96),
  gemeente_code VARCHAR(8), gemeente VARCHAR(96), regio VARCHAR(6), lat DOUBLE, lon DOUBLE, openingstijden TEXT, info TEXT, telefoon VARCHAR(48), url TEXT,
  afbeelding TEXT, bron VARCHAR(48) NOT NULL, bron_id VARCHAR(96), bijgewerkt BIGINT NOT NULL, actief TINYINT NOT NULL DEFAULT 1,
  KEY hulpdienst_locatie_type (type, actief), KEY hulpdienst_locatie_regio (regio), KEY hulpdienst_locatie_gemeente (gemeente_code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- The 25 safety regions with their own source configuration (state lives in databron under id vr01..vr25).
CREATE TABLE IF NOT EXISTS veiligheidsregio (
  code VARCHAR(6) NOT NULL PRIMARY KEY, nr INT NOT NULL, naam VARCHAR(96) NOT NULL, website VARCHAR(191), bron_id VARCHAR(48) NOT NULL, bijgewerkt BIGINT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- History of every sync, historical import and file import.
CREATE TABLE IF NOT EXISTS databron_sync (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, bron VARCHAR(48) NOT NULL, soort VARCHAR(16) NOT NULL, start BIGINT NOT NULL, eind BIGINT, ok TINYINT NOT NULL DEFAULT 0,
  records_nieuw INT NOT NULL DEFAULT 0, records_gewijzigd INT NOT NULL DEFAULT 0, records_totaal INT NOT NULL DEFAULT 0, http_status INT, fout TEXT, detail MEDIUMTEXT,
  KEY databron_sync_bron (bron, start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS databron_import (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, bron VARCHAR(48) NOT NULL, dataset VARCHAR(48) NOT NULL, bestand VARCHAR(191), formaat VARCHAR(8), rijen INT NOT NULL DEFAULT 0,
  geldig INT NOT NULL DEFAULT 0, fouten MEDIUMTEXT, status VARCHAR(16) NOT NULL, door VARCHAR(96), at BIGINT NOT NULL, KEY databron_import_at (at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS databron_fout (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY, bron VARCHAR(48) NOT NULL, at BIGINT NOT NULL, niveau VARCHAR(8) NOT NULL, bericht TEXT NOT NULL, context MEDIUMTEXT,
  KEY databron_fout_bron (bron, at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Push settings of 2.1.1 per device token or install (push_stat_politie, push_politienieuws, ...; standard off).
CREATE TABLE IF NOT EXISTS databron_push (
  sleutel VARCHAR(191) NOT NULL PRIMARY KEY, token VARCHAR(255), install_id VARCHAR(96), data TEXT NOT NULL, updated_at BIGINT NOT NULL, KEY databron_push_install (install_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
-- Completed helicopter flights (the positions themselves are kept 48 hours): the basis of the helicopter statistics.
CREATE TABLE IF NOT EXISTS heli_vlucht (
  heli VARCHAR(40) NOT NULL, start BIGINT NOT NULL, eind BIGINT NOT NULL, duur_min INT NOT NULL, soort VARCHAR(16) NOT NULL, naam VARCHAR(96), afstand_km DOUBLE,
  max_hoogte_ft INT, van_lat DOUBLE, van_lon DOUBLE, naar_lat DOUBLE, naar_lon DOUBLE, regio VARCHAR(6), gemeente VARCHAR(96), vastgelegd BIGINT NOT NULL,
  PRIMARY KEY (heli, start), KEY heli_vlucht_start (start), KEY heli_vlucht_soort (soort, start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
