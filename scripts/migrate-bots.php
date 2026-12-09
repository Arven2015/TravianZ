<?php
// Upgrade an existing world. Fresh worlds use the same definitions in struct.sql.
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require 'GameEngine/Database.php';
$schema = file_get_contents('var/db/struct.sql');
foreach (['bot_settings','bot_players','bot_turns','bot_referrals'] as $table) {
    if (!preg_match('/CREATE TABLE IF NOT EXISTS `%PREFIX%'.$table.'`\s*\([^;]+;/s', $schema, $match)) {
        throw new RuntimeException("Missing schema definition for $table");
    }
    $database->dblink->query(str_replace('%PREFIX%', TB_PREFIX, $match[0]));
}
$table = TB_PREFIX.'bot_settings';
$database->dblink->query("ALTER TABLE `$table`
    ADD COLUMN IF NOT EXISTS turn_min int unsigned NOT NULL DEFAULT 90,
    ADD COLUMN IF NOT EXISTS turn_max int unsigned NOT NULL DEFAULT 160,
    ADD COLUMN IF NOT EXISTS siege_enabled tinyint unsigned NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS raid_mask tinyint unsigned NOT NULL DEFAULT 15");
$database->dblink->query("INSERT IGNORE INTO `$table` (id) VALUES (1)");
$database->dblink->query('ALTER TABLE '.TB_PREFIX.'bot_turns ADD COLUMN IF NOT EXISTS turn_phase tinyint unsigned DEFAULT NULL');
$database->dblink->query('ALTER TABLE '.TB_PREFIX.'bot_turns ADD COLUMN IF NOT EXISTS shortage_mask tinyint unsigned DEFAULT NULL');
echo "NPC tables are ready.\n";
