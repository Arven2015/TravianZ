<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
require 'GameEngine/Database.php';
require 'GameEngine/BotPopulation.php';
$db=$database->dblink;
$p=TB_PREFIX;
if ($argc===1) {
    $db->query("DELETE FROM {$p}bot_turns WHERE decided < UNIX_TIMESTAMP()-604800 LIMIT 10000");
    $db->query("DELETE FROM {$p}bot_referrals WHERE created<UNIX_TIMESTAMP()-604800 LIMIT 10000");
    $due=$db->query("SELECT v.wref FROM {$p}bot_players b JOIN {$p}vdata v ON v.owner=b.uid
        LEFT JOIN {$p}bot_turns t ON t.id=(SELECT s.id FROM {$p}bot_turns s WHERE s.wid=v.wref AND s.uid=b.uid ORDER BY s.id DESC LIMIT 1)
        WHERE b.active=1 AND COALESCE(t.next_turn,0)<=UNIX_TIMESTAMP() ORDER BY COALESCE(t.next_turn,0),v.wref LIMIT 80");
    $failed=false;
    foreach ($due as $row) {
        passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' '.(int)$row['wref'],$status);
        if ($status!==0) $failed=true;
    }
    exit($failed?1:0);
}

$wid=filter_var($argv[1],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!$wid) exit(1);
define('BOT_VILLAGE_WORKER',true);
require 'GameEngine/Data/buidata.php';
require 'GameEngine/Data/unitdata.php';
require 'GameEngine/Data/cp.php';
require 'GameEngine/Data/resdata.php';
require_once 'GameEngine/Logging.php';
require_once 'GameEngine/BotDiplomacy.php';
require 'GameEngine/Lang/loader.php';
tz_load_language(LANG);
require_once 'GameEngine/AllianceBonus.php';
require_once 'GameEngine/HeroBattleBonus.php';
require_once 'GameEngine/Generator.php';
require_once 'GameEngine/Village.php';
require_once 'GameEngine/BotTasks.php';
$db->begin_transaction();
try {
    $settings=$db->query("SELECT * FROM {$p}bot_settings WHERE id=1 LOCK IN SHARE MODE")->fetch_assoc();
    $actor=$db->execute_query("SELECT b.role,u.id,u.username,u.tribe,u.alliance,u.cp,u.plus,u.b1,u.b2,u.b3,u.b4
        FROM {$p}vdata v JOIN {$p}bot_players b ON b.uid=v.owner JOIN {$p}users u ON u.id=b.uid
        WHERE v.wref=? AND b.active=1 AND u.access=? FOR UPDATE",[$wid,USER])->fetch_assoc();
    if (!$actor) { $db->rollback(); exit; }
    $last=$db->execute_query("SELECT next_turn,turn_phase FROM {$p}bot_turns WHERE wid=? AND uid=? ORDER BY id DESC LIMIT 1",[$wid,$actor['id']])->fetch_row();
    if ($last && $last[0]>time()) { $db->rollback(); exit; }
    $phase = $last && $last[1]!==null ? ((int)$last[1]+1)%3 : $wid%3;
    // Don't initiate new business while this account is waiting to retire.
    $target=BotPopulation::targets($settings)[$actor['role']];
    $rank=$db->execute_query("SELECT COUNT(*) FROM {$p}bot_players WHERE active=1 AND role=? AND uid<=?",[$actor['role'],$actor['id']])->fetch_row()[0];
    $shortageMask=null;
    if ($rank>$target) {
        $result='等待已有行军和交易结束后停用';
    } else {
        $_SESSION=['wid'=>$wid];
        $session=(object)['uid'=>(int)$actor['id'],'tribe'=>(int)$actor['tribe'],'villages'=>[$wid],
            'isAdmin'=>false,'alliance'=>(int)$actor['alliance'],'plus'=>$actor['plus']>time(),'cp'=>$actor['cp']];
        for ($i=1;$i<=4;$i++) $session->{'bonus'.$i}=$actor['b'.$i]>time();
        $db->execute_query("SELECT vref FROM {$p}units WHERE vref=? FOR UPDATE",[$wid]);
        $village=new Village();
        $village->tick();
        $building=new Building();
        $tasks=new BotTasks($database,$village,$building,$actor,(int)$settings['raid_mask'],(bool)($settings['siege_enabled'] ?? false));
        $result=$tasks->decide($actor['role'],$phase);
        $shortageMask=$tasks->shortageMask();
    }
    $db->execute_query("INSERT INTO {$p}bot_turns (uid,wid,decided,next_turn,decision,turn_phase,shortage_mask) VALUES (?,?,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()+?,?,?,?)",
        [$actor['id'],$wid,random_int((int)$settings['turn_min'],(int)$settings['turn_max']),$result,$phase,$shortageMask]);
    $db->commit();
    echo "$wid $result\n";
} catch(Throwable $error) {
    $db->rollback();
    fwrite(STDERR,"Village $wid: ".$error->getMessage()." at ".$error->getFile().':'.$error->getLine()."\n");
    exit(1);
}
