<?php
declare(strict_types=1);
/** Test helper: the tables of web/_core/aa/schema.sql as SQLite (in-memory), so tests run against the real schema. */
function aaTestSqliteSchema(PDO $db): void {
  $sql=(string)file_get_contents(__DIR__.'/../web/_core/aa/schema.sql');
  foreach(preg_split('/;\s*\n/',$sql) as $part){
    $st=trim((string)preg_replace('/^\s*--[^\n]*\n/m','',$part)); if($st==='')continue;
    if(str_starts_with($st,'CREATE TABLE IF NOT EXISTS')){
      $st=preg_replace('/\)\s*ENGINE=.*$/s',')',$st);
      $st=preg_replace('/^\s*dedup_hash[^\n]*\n/m','',$st);
      $st=preg_replace('/,\s*UNIQUE KEY meldingen_dedup \(dedup_hash\)/','',$st);
      $st=preg_replace('/,\s*UNIQUE KEY \w+ \(/',', UNIQUE (',$st);
      $st=preg_replace('/,\s*KEY \w+ \([^)]*\)/','',$st);
      $st=preg_replace('/BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY|BIGINT AUTO_INCREMENT PRIMARY KEY/','INTEGER PRIMARY KEY AUTOINCREMENT',$st);
      $st=str_replace('`key`','"key"',$st);
      $db->exec($st);
    }elseif(preg_match('/^ALTER TABLE (\w+) ADD COLUMN IF NOT EXISTS (.+)$/s',$st,$m)){ try{ $db->exec("ALTER TABLE {$m[1]} ADD COLUMN {$m[2]}"); }catch(Throwable){} }
  }
}
