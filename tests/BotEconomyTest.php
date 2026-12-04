<?php
/**
 * Integration scenarios for a fresh disposable test world, using the regular
 * turn worker, real MariaDB tables, normal construction prices and Market.
 * Set NPC_TEST_WORLD to that installation, SQL_DB to npc_economy_fixture*
 * and TB_PREFIX to eco_. Load mysqli in the CLI php.ini (also used by children).
 */
if (PHP_SAPI !== 'cli') exit;
$world = getenv('NPC_TEST_WORLD');
if (!$world || !chdir($world)) throw new RuntimeException('Set NPC_TEST_WORLD to a disposable test installation.');
require 'GameEngine/Database.php';
if (!str_starts_with(SQL_DB,'npc_economy_fixture') || TB_PREFIX!=='eco_') throw new RuntimeException('Refusing a non-fixture world');
$db = $database->dblink;
if ($db->query('SELECT id FROM eco_users WHERE id>5 LIMIT 1')->num_rows) throw new RuntimeException('Use a fresh fixture world.');

function check(bool $condition,string $message): void {
    if (!$condition) throw new RuntimeException($message);
}
function runTurn(int $wid): string {
    global $db;
    $db->query("UPDATE eco_bot_turns SET next_turn=0 WHERE wid=$wid");
    $proc=proc_open([PHP_BINARY,'scripts/bot-turn.php',(string)$wid],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
    $out=stream_get_contents($pipes[1]); $err=stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    check(proc_close($proc)===0 && trim($err)==='', "Worker $wid failed: $err $out");
    return trim($out);
}
function stock(int $wid,int $wood,int $clay,int $iron,int $crop): void {
    global $db;
    $db->execute_query('UPDATE eco_vdata SET wood=?,clay=?,iron=?,crop=?,lastupdate=UNIX_TIMESTAMP() WHERE wref=?',[$wood,$clay,$iron,$crop,$wid]);
}
function one(string $sql): array {
    global $db;
    return $db->query($sql)->fetch_assoc() ?? [];
}
$roles=['farmer','trader','defender','raider','settler','human','human','trader','trader','trader','trader','trader'];
foreach ($roles as $i=>$role) {
    $uid=101+$i; $wid=201+$i; $x=$i===6?90:$i;
    $db->execute_query('INSERT INTO eco_users(id,username,email,tribe,access) VALUES(?,?,?,2,2)',[$uid,"Player$uid","p$uid@example.invalid"]);
    $db->execute_query('INSERT INTO eco_wdata(id,fieldtype,oasistype,x,y,occupied) VALUES(?,3,0,?,0,0)',[$wid,$x]);
    $database->generateVillages([['wid'=>$wid,'type'=>3,'capital'=>1,'pop'=>2,'name'=>"Village $wid",'natar'=>0]],$uid,"Player$uid");
    if ($role!=='human') $db->execute_query('INSERT INTO eco_bot_players(uid,role) VALUES(?,?)',[$uid,$role]);
}
$db->query('UPDATE eco_bot_settings SET total=50,farmer=20,trader=20,defender=20,raider=20,settler=20,raid_mask=0');
foreach ([201=>1,202=>10,203=>32,204=>16,205=>15] as $wid=>$opening) {
    $built=[];
    for ($i=0;$i<24;$i++) {
        // Advance each successfully paid job to completion and replenish stock,
        // holding population constant to exercise a single stage deterministically.
        stock($wid,750,750,750,750);
        $msg=runTurn($wid);
        $job=one("SELECT id,field,type,level FROM eco_bdata WHERE wid=$wid");
        check((bool)$job,"Missing building: $msg");
        $gid=(int)$job['type']; $built[]=$gid;
        $database->finishBuildingLevel($wid,$job['field'],$job['level'],$gid);
        $database->deleteBuildings($wid,[$job['id']]);
        if (!array_diff([1,2,3,4,10,11],$built)) break;
    }
    check($built[0]===$opening && !array_diff([1,2,3,4,10,11],$built), "Role/foundation mismatch: $wid");
    echo $roles[$wid-201].' '.implode(',',$built)."\n";
}
// At the next population milestone, every resource plot and both stores
// must progress even on the military and expansion paths.
foreach (range(201,205) as $wid) {
    $db->query("UPDATE eco_vdata SET pop=20 WHERE wref=$wid");
    for ($step=0; $step<60; $step++) {
        $fields=one("SELECT * FROM eco_fdata WHERE vref=$wid");
        $minimum=min(array_map(fn($i)=>(int)$fields['f'.$i],range(1,18)));
        $stores=[];
        for ($i=19; $i<=38; $i++) $stores[(int)$fields["f{$i}t"]]=(int)$fields["f$i"];
        if ($minimum>=2 && ($stores[10]??0)>=3 && ($stores[11]??0)>=3) break;
        stock($wid,750,750,750,750);
        $msg=runTurn($wid);
        $job=one("SELECT id,field,type,level FROM eco_bdata WHERE wid=$wid");
        check((bool)$job,"Stalled before the shared level-two floor: $msg");
        $database->finishBuildingLevel($wid,$job['field'],$job['level'],$job['type']);
        $database->deleteBuildings($wid,[$job['id']]);
    }
    check($step<60,"Shared infrastructure was starved at village $wid");
}
echo "All five roles: every resource field at level 2+, warehouse and granary at level 3+\n";

// Trader cannot afford the warehouse but can pay for the granary exactly.
stock(208,80,100,70,20);
runTurn(208);
check((int)one('SELECT type FROM eco_bdata WHERE wid=208')['type']===11,'Did not skip unaffordable warehouse');
check((int)one('SELECT wood+clay+iron+crop remaining FROM eco_vdata WHERE wref=208')['remaining']===0,'Incorrect construction cost');

foreach ([209,210,211] as $wid) {
    $db->query("UPDATE eco_fdata SET f19t=17,f19=2,f20t=10,f20=1,f21t=11,f21=1,f26=3 WHERE vref=$wid");
    $database->addBuilding($wid,26,15,0,time()+86400,0,4);
}
stock(209,750,0,150,600);
runTurn(209);
$a=one('SELECT * FROM eco_market WHERE vref=209');
check((int)$a['gtype']===1 && (int)$a['wtype']===2 && $a['wamt']>0,'Expected wood for clay');
runTurn(209);
check((int)one('SELECT COUNT(*) n FROM eco_market WHERE vref=209')['n']===1,'Repeated outstanding demand');
stock(209,300,500,750,0);
runTurn(209);
check(!one('SELECT * FROM eco_market WHERE vref=209'),'Obsolete order not withdrawn');
runTurn(209);
$b=one('SELECT * FROM eco_market WHERE vref=209');
check((int)$b['gtype']===3 && (int)$b['wtype']===4,'Expected iron for crop');
echo "Stock reversal: 1->2 ({$a['wamt']}), then 3->4 ({$b['wamt']})\n";

// Human sellers post three unsuitable orders, then a suitable order payable
// in crop even though wood is our largest surplus. Check real trade effects.
stock(210,750,0,150,550);
$badReserve=$database->addMarket(206,2,100,3,120,0,0,1,0);
$wrongGood=$database->addMarket(206,1,60,4,50,0,0,1,0);
$tooFar=$database->addMarket(207,2,90,4,40,1,0,1,0);
$valid=$database->addMarket(206,2,90,4,60,0,0,1,0);
$msg=runTurn(210);
check(str_contains($msg,'接受市场挂单'),"Order not accepted: $msg");
foreach ([$badReserve,$wrongGood,$tooFar] as $id) check((bool)one("SELECT id FROM eco_market WHERE id=$id"),"Accepted unsuitable offer $id");
check(!one("SELECT id FROM eco_market WHERE id=$valid"),'Accepted offer still open');
check((int)one('SELECT crop FROM eco_vdata WHERE wref=210')['crop']===490,'Incorrect price charged');
check((int)one('SELECT COUNT(*) n FROM eco_movement WHERE sort_type=0 AND (`from`=210 OR `to`=210)')['n']===2,'Missing two merchant trips');
echo "Player order accepted; reserve, commodity, and trip-time rejections verified\n";
// After 90 clay are on the way the remaining need is smaller than an
// otherwise identical village's. Offers should reflect the confirmed cargo.
$db->query('DELETE FROM eco_market WHERE vref IN (206,207)');
runTurn(210);
stock(211,750,0,150,490);
runTurn(211);
$inbound=one('SELECT wamt FROM eco_market WHERE vref=210');
$without=one('SELECT wamt FROM eco_market WHERE vref=211');
check((int)$without['wamt']-(int)($inbound['wamt']??0)===90,'Incoming trade shipment counted incorrectly');
check((int)one('SELECT COUNT(*) n FROM eco_bdata WHERE wid=210')['n']===1,'Duplicate build in a full queue');
echo "Incoming cargo deducted from new demand; occupied queue preserved\n";


$wid=212;
$db->query("UPDATE eco_fdata SET f19t=17,f19=1,f20t=10,f20=1,f21t=11,f21=1,f26=3 WHERE vref=$wid");
$database->addBuilding($wid,26,15,0,time()+86400,0,4);
$db->query("DELETE FROM eco_market WHERE vref IN (209,210,211)");
stock($wid,250,0,130,100);
runTurn($wid);
$standing=one("SELECT * FROM eco_market WHERE vref=$wid");
check((int)$standing['gtype']===1 && (int)$standing['wtype']===2,'Missing standing request');
$before=(int)one("SELECT wood FROM eco_vdata WHERE wref=$wid")['wood'];
$far=$database->addMarket(207,2,80,1,80,1,0,1,0);
runTurn($wid);
check(one("SELECT id FROM eco_market WHERE id=".(int)$standing['id']) && (int)one("SELECT wood FROM eco_vdata WHERE wref=$wid")['wood']===$before,'Failed match lost escrow');
$local=$database->addMarket(206,2,80,1,80,0,0,1,0);
check(str_contains(runTurn($wid),'接受市场挂单'),'Single merchant did not take a later matching order');
check(!one("SELECT id FROM eco_market WHERE id=$local") && !one("SELECT id FROM eco_market WHERE vref=$wid") && one("SELECT id FROM eco_market WHERE id=$far"),'Standing offer replacement was inconsistent');
check((int)one("SELECT wood FROM eco_vdata WHERE wref=$wid")['wood']===170,'Refund or reserve incorrect on replacement');
echo "Single-merchant replacement and failed-match rollback verified\n";
