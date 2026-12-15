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
        if (!$job && str_contains($msg,'训练')) continue;
        check((bool)$job,"Missing building: $msg");
        $gid=(int)$job['type']; $built[]=$gid;
        $database->finishBuildingLevel($wid,$job['field'],$job['level'],$gid);
        $database->deleteBuildings($wid,[$job['id']]);
        if (!array_diff([1,2,3,4,10,11,17],$built)) break;
    }
    $marketTurn=array_search(17,$built,true);
    check($marketTurn!==false && $marketTurn<=5,"Late starting market: $wid");
    check($built[0]===$opening && !array_diff([1,2,3,4,10,11,17],$built), "Role/foundation mismatch: $wid");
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
        if (!$job && (str_contains($msg,'训练') || str_contains($msg,'挂单'))) continue;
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

// Separate the order-book fixture from the naturally posted opening offers above.
$db->query('DELETE FROM eco_market');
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

/** Late-game fixtures advance only the clock/stock and completed levels.
 * All decisions, prerequisite checks, costs and new queue entries are real. */
function matureVillage(int $wid, array $city, bool $capital=true): void {
    global $db;
    $db->query("DELETE FROM eco_bdata WHERE wid=$wid");
    $db->query("UPDATE eco_vdata SET pop=150,capital=".(int)$capital.",maxstore=2200000,maxcrop=2200000 WHERE wref=$wid");
    $slots=[];
    for ($i=1;$i<=18;$i++) $slots[]="f$i=".($capital?20:10);
    $next=19;
    foreach ($city as $gid=>$level) {
        if ($gid===16) $slot=39;
        elseif ($gid===32) $slot=40;
        else $slot=$next++;
        $slots[]="f{$slot}t=$gid,f$slot=$level";
    }
    for ($i=$next;$i<=38;$i++) $slots[]="f{$i}t=0,f$i=0";
    $db->query('UPDATE eco_fdata SET '.implode(',',$slots)." WHERE vref=$wid");
    stock($wid,2200000,2200000,2200000,2200000);
}
function nextJob(int $wid): array {
    global $db;
    // These late-game scenarios exercise the dedicated construction turn.
    $db->query("UPDATE eco_bot_turns SET turn_phase=1 WHERE wid=$wid ORDER BY id DESC LIMIT 1");
    runTurn($wid);
    return one("SELECT id,field,type,level FROM eco_bdata WHERE wid=$wid ORDER BY id LIMIT 1");
}
$common=[15=>20,16=>20,10=>20,11=>20,17=>20,18=>20];
$farm=$common+[19=>20,25=>20,8=>5,9=>5,5=>5,6=>5,7=>5,37=>20,23=>10];
// A legal 1x-storage capital: seven great warehouses and four great
// granaries, in addition to the two ordinary stores. Use actual table
// capacities rather than assigning an unreachable balance to a small town.
require_once 'GameEngine/Data/buidata.php';
$capitalLayout=$common+[19=>20,8=>5,9=>5,5=>5];
matureVillage(201,$capitalLayout);
$db->query("INSERT INTO eco_artefacts(vref,owner,type,size,active,del) VALUES(201,101,6,1,1,0)");
$empty=19+count($capitalLayout)-1; // The rally point uses its dedicated slot.
foreach ([38=>7,39=>4] as $store=>$copies) {
    for ($i=0;$i<$copies;$i++,$empty++) {
        check($empty<=38,'Fixture exceeded legal building plots');
        $db->query("UPDATE eco_fdata SET f{$empty}t=$store,f$empty=20 WHERE vref=201");
    }
}
$capacity=($bid10[20]['attri']+7*$bid38[20]['attri'])*STORAGE_MULTIPLIER;
$grain=($bid11[20]['attri']+4*$bid39[20]['attri'])*STORAGE_MULTIPLIER;
$db->query("UPDATE eco_vdata SET maxstore=$capacity,maxcrop=$grain WHERE wref=201");
$fields=one('SELECT * FROM eco_fdata WHERE vref=201');
foreach ([1,2,3,4] as $gid) {
    $slot=1;
    while ((int)$fields["f{$slot}t"]!==$gid) $slot++;
    $db->query("UPDATE eco_fdata SET f$slot=10 WHERE vref=201");
    for ($level=11;$level<=20;$level++) {
        stock(201,$capacity,$capacity,$capacity,$grain);
        $job=nextJob(201);
        check($job && (int)$job['field']===$slot && (int)$job['level']===$level, "Missing capital GID $gid L$level: ".json_encode($job));
        $database->finishBuildingLevel(201,$slot,$level,$gid);
        $database->deleteBuildings(201,[$job['id']]);
    }
}
check(!nextJob(201),'Capital exceeded game caps or selected an ineligible tribal building');
$db->query("DELETE FROM eco_artefacts WHERE owner=101");
matureVillage(201,$farm,false);
check(!nextJob(201),'Ordinary village queued level 11 or an illegal building');
echo "All four capital field types queued levels 11 through 20; ordinary village stopped at 10\n";

matureVillage(201,$farm);
check(!nextJob(201),'Teutons planned Egyptian waterworks on an available plot');
$db->query("UPDATE eco_users SET tribe=7 WHERE id=101");
$special=nextJob(201);
check($special && (int)$special['type']===45,'Eligible Egyptian farmer did not build waterworks');
$db->query("UPDATE eco_users SET tribe=2 WHERE id=101");
echo "Tribal building excluded for Teutons and unlocked for Egyptians\n";

// Five distinct mature cities, each with a previously uncovered or capped target.
foreach ([
    201=>[$farm,5,4], 202=>[$common+[25=>20,28=>3,19=>20,22=>20,12=>20,20=>20,27=>20],28,3],
    203=>[$common+[32=>20,19=>20,13=>8,22=>20,23=>10,46=>20,37=>20,26=>20,34=>20],13,8],
    204=>[$common+[25=>20,19=>20,22=>20,12=>20,20=>20,21=>20,37=>20,35=>10],14,0],
    205=>[$common+[25=>20,24=>1,22=>20,19=>20,37=>20,27=>20],24,1],
] as $wid=>[$city,$gid,$level]) {
    if ($level) $city[$gid]=$level;
    matureVillage($wid,$city);
    $db->query("UPDATE eco_units SET u11=30,u15=15,u20=3 WHERE vref=$wid");
    $db->query("UPDATE eco_tdata SET t15=1 WHERE vref=$wid");
    $job=nextJob($wid);
    check($job && (int)$job['type']===$gid && (int)$job['level']===$level+1, "Unexpected mature goal at $wid: ".json_encode($job));
}
echo "All five roles continued their own mature construction paths\n";

// A full store isn't an expandable plot. Reserve a new plot, then upgrade
// that unfinished store; the great store is only an option with its artefact.
matureVillage(201,$farm);
$db->query("UPDATE eco_fdata SET f1=19 WHERE vref=201");
$db->query("UPDATE eco_vdata SET maxstore=80000,maxcrop=80000 WHERE wref=201");
stock(201,80000,80000,80000,80000);
$job=nextJob(201);
check($job && (int)$job['type']===10 && (int)$job['level']===1,'Expected second ordinary warehouse');
$database->finishBuildingLevel(201,$job['field'],1,10);
$database->deleteBuildings(201,[$job['id']]);
$next=nextJob(201);
check($next && $next['field']===$job['field'] && (int)$next['level']===2,'Did not finish existing second store');
$database->deleteBuildings(201,[$next['id']]);
$db->query("INSERT INTO eco_artefacts(vref,owner,type,size,active,del) VALUES(201,101,6,1,1,0)");
$great=nextJob(201);
check($great && (int)$great['type']===38,'Storage artefact did not unlock great warehouse');
echo "Capacity bottleneck: extra warehouse, upgrade of same plot, and artefact-gated great warehouse verified\n";

// A funded merchant can take a player offer even when construction is possible.
// Military and civilian villages both have training turns and retain build turns.
foreach ([201=>'farmer',203=>'defender',204=>'raider'] as $wid=>$role) {
    matureVillage($wid,$common+[19=>2,32=>1]);
    $db->query("UPDATE eco_units SET u11=0,u15=0,u20=0 WHERE vref=$wid");
    $db->query("DELETE FROM eco_training WHERE vref=$wid");
    $db->query("UPDATE eco_bot_turns SET turn_phase=2 WHERE wid=$wid ORDER BY id DESC LIMIT 1");
    $msg=runTurn($wid);
    check(str_contains($msg,'训练') && one("SELECT amt FROM eco_training WHERE vref=$wid")['amt']>0,"$role did not recruit: $msg");
    $db->query("UPDATE eco_bot_turns SET turn_phase=1 WHERE wid=$wid ORDER BY id DESC LIMIT 1");
    check(nextJob($wid)!==[],"$role did not retain construction");
}
$db->query('DELETE FROM eco_market');
matureVillage(202,[15=>3,10=>1,11=>1,17=>3]);
stock(202,10000,100,9000,10000);
$liveOffer=$database->addMarket(206,2,100,1,100,0,0,1,0);
$msg=runTurn(202);
check(str_contains($msg,'接受市场挂单') && !one("SELECT id FROM eco_market WHERE id=$liveOffer"),'Merchant did not seize a useful player order');
echo "Role rotation: civilian and military training, construction, and merchant matching verified\n";

// With a four-hour interval grain may refill between turns. A funded defender
// can spend grain on actual troops, then buy that newly consumed amount from
// an existing seller in the same turn. Check escrow and real merchant trips.
matureVillage(203,[15=>3,10=>1,11=>1,17=>2,16=>1,19=>1,32=>1]);
$db->query('DELETE FROM eco_market');
$db->query('DELETE FROM eco_training WHERE vref=203');
$db->query('UPDATE eco_units SET u11=0 WHERE vref=203');
$db->query('UPDATE eco_vdata SET pop=25,maxstore=1200,maxcrop=1200 WHERE wref=203');
stock(203,1200,1200,1200,1200);
$db->query('UPDATE eco_bot_turns SET turn_phase=2 WHERE wid=203 ORDER BY id DESC LIMIT 1');
$sale=$database->addMarket(206,4,90,1,90,0,0,1,0);
$msg=runTurn(203);
check(str_contains($msg,'训练') && str_contains($msg,'接受市场挂单'),"Missing post-recruitment restock: $msg");
check(!one("SELECT id FROM eco_market WHERE id=$sale") && one('SELECT amt FROM eco_training WHERE vref=203')['amt']>0,'Training and trade not both persisted');
check(one('SELECT COUNT(*) n FROM eco_movement WHERE sort_type=0 AND ((`from`=203 AND `to`=206) OR (`from`=206 AND `to`=203))')['n']>=2,'Missing reciprocal deliveries');
echo "Defender recruited and bought real replacement supplies in the same turn\n";
// If withdrawing an obsolete grain sale already covers that same shortage,
// do not also buy grain from the remaining seller.
$db->query('DELETE FROM eco_market');
$db->query('DELETE FROM eco_movement WHERE `to`=203 AND sort_type=0');
$database->addBuilding(203,26,15,0,time()+86400,0,4);
$db->query('UPDATE eco_units SET u11=20 WHERE vref=203');
stock(203,1200,1200,1200,0);
$own=$database->addMarket(203,4,1200,1,1200,0,0,1,0);
$other=$database->addMarket(206,4,90,1,90,0,0,1,0);
$msg=runTurn(203);
check(str_contains($msg,'撤回旧挂单') && one("SELECT id FROM eco_market WHERE id=$other"),"Bought grain already in escrow: $msg");

// Defenders can act on an existing alliance relationship before development.
$db->query("UPDATE eco_users SET alliance=0 WHERE id IN (102,103)");
$db->query("UPDATE eco_fdata SET f37t=18,f37=3 WHERE vref=203");
$db->query("UPDATE eco_fdata SET f37t=18,f37=1 WHERE vref=202");
foreach ([[102,103],[103,102]] as [$from,$to]) {
    $db->execute_query(
        "INSERT INTO eco_ndata(uid,ntype,data,time) VALUES(?,10,?,UNIX_TIMESTAMP())",
        [$to,"$from,1,100,0,0,0"]);
}
$db->query("UPDATE eco_wdata SET x=80 WHERE id=202");
runTurn(203);
check(!one('SELECT id FROM eco_alidata WHERE leader=103'),'Distant pair founded at two points');
$db->query("UPDATE eco_wdata SET x=1 WHERE id=202");
check(str_contains(runTurn(203),'建立联盟'),'Defender did not found an alliance with an eligible partner');
check(str_contains(runTurn(202),'加入联盟'),'Trader did not join its trusted defender');
$allies=one('SELECT COUNT(DISTINCT alliance) n,MIN(alliance) aid FROM eco_users WHERE id IN (102,103)');
check((int)$allies['n']===1 && (int)$allies['aid']>0,'Alliance membership was not persisted');
echo "Defender founded alliance, trader accepted trusted invitation\n";


foreach ([201,204,205,208] as $wid) {
    $uid=$wid-100;
    matureVillage($wid,$common);
    $db->execute_query("UPDATE eco_users SET alliance=0 WHERE id=?",[$uid]);
    for ($i=0;$i<2;$i++) $db->execute_query("INSERT INTO eco_ndata(uid,ntype,data,time) VALUES(?,10,?,UNIX_TIMESTAMP())",[$uid,"109,209,100,0,0,0"]);
    check(str_contains(runTurn($wid),'建立联盟'),"Shared founding rule failed for $wid");
}
// 203 and 202 joined the same real fixture alliance above.
$db->query('UPDATE eco_wdata SET x=16 WHERE id=202');
$db->query('UPDATE eco_units SET u11=14 WHERE vref=203');
$ref=$database->addAttack(206,1,0,0,0,0,0,0,0,0,0,0,4,0,0,0);
$database->addMovement(3,206,202,$ref,time(),time()+18000);
$ref=$database->addAttack(206,1,0,0,0,0,0,0,0,0,0,0,4,0,0,0);
$database->addMovement(3,206,203,$ref,time(),time()+3600);
runTurn(203);
check((int)one('SELECT u11 FROM eco_units WHERE vref=203')['u11']===14,'Defender sent away troops under attack');
$db->query('UPDATE eco_movement SET proc=1 WHERE `to`=203 AND sort_type=3');
$msg=runTurn(203);
check(str_contains($msg,'增援') && (int)one('SELECT u11 FROM eco_units WHERE vref=203')['u11']===8,"Failed to reinforce and leave eight guards: $msg");
$db->query('UPDATE eco_wdata SET x=1 WHERE id=202');
echo "Equal alliance eligibility across roles; defender held under attack and reinforced with six of fourteen\n";


foreach ([201=>1,202=>2] as $wid=>$expected) {
    matureVillage($wid,[15=>3,10=>1,11=>1,16=>1,17=>1,18=>3,19=>1]);
    $db->query("UPDATE eco_vdata SET pop=25,maxstore=1200,maxcrop=1200 WHERE wref=$wid");
    $db->query('UPDATE eco_fdata SET '.implode(',',array_map(fn($i)=>"f$i=1",range(1,18)))." WHERE vref=$wid");
    stock($wid,600,600,600,600);
    for ($i=0;$i<24;$i++) {
        $mask=$i<12 ? 1<<($expected-1) : 0;
        $db->execute_query('INSERT INTO eco_bot_turns (uid,wid,decided,next_turn,decision,turn_phase,shortage_mask) VALUES(?,?,UNIX_TIMESTAMP(),0,?,1,?)',
            [$wid-100,$wid,'fixture',$mask]);
    }
    $job=nextJob($wid);
    check($job && (int)$job['type']===$expected,"Village $wid ignored its own shortage history");
    check(str_contains(one("SELECT decision FROM eco_bot_turns WHERE wid=$wid ORDER BY id DESC LIMIT 1")['decision'],'近期有12轮缺'),'Missing shortage explanation');
}
$db->query('DELETE FROM eco_bdata WHERE wid=201');
stock(201,0,0,0,1200);
runTurn(201);
$mask=(int)one('SELECT shortage_mask FROM eco_bot_turns WHERE wid=201 ORDER BY id DESC LIMIT 1')['shortage_mask'];
check(($mask & 7)===7 && !($mask & 8),'Incorrect post-migration shortage observation');
echo "Per-village shortage history and structured observations verified\n";

matureVillage(204,$common+[19=>10,22=>15,21=>10]);
$db->query("UPDATE eco_users SET protect=0,alliance=0 WHERE id IN (104,106)");
$db->query("UPDATE eco_bot_settings SET raid_mask=1,siege_enabled=1");
$db->query("DELETE FROM eco_training WHERE vref=204");
$db->query("DELETE FROM eco_research WHERE vref=204");
$db->query("UPDATE eco_units SET u17=0,u18=0 WHERE vref=204");
foreach ([17,18] as $engine) {
    $db->query("UPDATE eco_bot_turns SET turn_phase=0 WHERE wid=204");
    $msg=runTurn(204);
    check((bool)one("SELECT id FROM eco_research WHERE vref=204 AND tech='t$engine'"),"Missing research for $engine: $msg");
    $db->query("DELETE FROM eco_research WHERE vref=204");
    $db->query("UPDATE eco_tdata SET t$engine=1 WHERE vref=204");
    $db->query("UPDATE eco_bot_turns SET turn_phase=0 WHERE wid=204");
    $msg=runTurn(204);
    check((int)(one("SELECT amt FROM eco_training WHERE vref=204 AND unit=$engine")['amt']??0)===3,"Missing workshop batch: $msg");
    $db->query("DELETE FROM eco_training WHERE vref=204");
    $db->query("UPDATE eco_units SET u$engine=3 WHERE vref=204");
}
function scoutFixture(int $guards,int $stock=1000): void {
    global $database;
    $report=[104,204,2,...array_fill(0,25,0),106,206,'Target','','','',2,$guards,...array_fill(0,210,0)];
    $database->addNotice(104,206,0,18,'Scout',implode(',',$report).',<img class="r1">'.$stock.'<img class="r2">0<img class="r3">0<img class="r4">0');
}
scoutFixture(0);
foreach ([[null,0,1,4],[2,900,1,4],[6,0,1,0],[2,0,0,0],[2,0,1,3]] as [$loss,$loot,$enabled,$type]) {
    if ($loss!==null) {
        $report=[104,204,2,10,...array_fill(0,9,0),$loss,...array_fill(0,9,0),$loot,0,0,0,1000,106,206,'Village 206'];
        $database->addNotice(104,206,0,2,'Fixture',implode(',',$report));
    }
    if ($type===3) {
        $db->query("UPDATE eco_ndata SET time=UNIX_TIMESTAMP()-22000 WHERE uid=104 AND toWref=206");
        scoutFixture(0,0);
    }
    $db->query("UPDATE eco_bot_settings SET siege_enabled=$enabled");
    $db->query("UPDATE eco_units SET u11=24,u15=0,u17=3,u18=3 WHERE vref=204");
    $db->query("UPDATE eco_bot_turns SET turn_phase=2 WHERE wid=204");
    $db->query("UPDATE eco_movement SET proc=1 WHERE `from`=204 OR `to`=204");
    $msg=runTurn(204);
    $attack=one("SELECT a.* FROM eco_attacks a JOIN eco_movement m ON m.ref=a.id
        WHERE m.sort_type=3 AND m.proc=0 AND m.`from`=204 AND m.`to`=206");
    check((int)($attack['attack_type']??0)===$type,"Unexpected march for $loss/$loot/$enabled: $msg");
    if (!$type) continue;
    $machines=$type===3 ? 3 : 0;
    check((int)$attack['t7']===$machines && (int)$attack['t8']===$machines && (int)$attack['ctar1']===($machines?19:0),'Invalid siege loadout or target');
    $home=one('SELECT u11,u17,u18 FROM eco_units WHERE vref=204');
    check((int)$home['u11']===24-(int)$attack['t1'] && (int)$home['u11']>=8 && (int)$home['u17']===3-$machines && (int)$home['u18']===3-$machines,'Incorrect garrison debit');
}
$db->query("DELETE FROM eco_ndata WHERE uid=104");
$db->query("UPDATE eco_bot_settings SET siege_enabled=0");
foreach ([[12,0,null],[24,1,null],[24,0,30],[24,4,2]] as [$homeCount,$expected,$guards]) {
    $db->query("UPDATE eco_units SET u11=$homeCount,u14=3,u15=0 WHERE vref=204");
    $db->query("UPDATE eco_bot_turns SET turn_phase=2 WHERE wid=204");
    $db->query("UPDATE eco_movement SET proc=1 WHERE `from`=204");
    if ($guards!==null) {
        scoutFixture($guards);
    }
    $msg=runTurn(204);
    $a=one("SELECT a.* FROM eco_movement m JOIN eco_attacks a ON a.id=m.ref WHERE m.proc=0 AND m.sort_type=3 AND m.`from`=204");
    check((int)($a['attack_type']??0)===$expected,"Unexpected scout decision: $msg");
    if ($guards!==null) check(str_contains($msg,'模拟') && str_contains($msg,'补兵费'),"Missing forecast: $msg");
    if ($guards===30) check(str_contains($msg,'暂缓'),'Unfavorable forecast was not explained');
    if ($guards===2) check((int)$a['t1']>=10 && (int)$a['t1']<=16,'Simulated army exceeded its limit');
    if ($expected===1) check((int)$a['t4']===3 && !$a['t1'] && $a['spy']==1,'Wrong scout payload');
}
echo "Small force held, scout dispatched and defender count evaluated\n";
$db->query("UPDATE eco_bot_settings SET raid_mask=4");
$db->query("UPDATE eco_bot_turns SET turn_phase=2 WHERE wid=204");
$db->query("UPDATE eco_movement SET proc=1 WHERE `from`=204");
$db->query("UPDATE eco_units SET u17=3,u18=3 WHERE vref=204");
runTurn(204);
check(!one("SELECT moveid FROM eco_movement WHERE proc=0 AND sort_type=3 AND `from`=204 AND `to`=206"),'Siege bypassed target permissions');
echo "Siege research, workshop training, report decisions, target mask and army debits verified\n";

matureVillage(211,[15=>5,18=>1,17=>1]);
$db->query('DELETE FROM eco_ndata WHERE uid IN (102,103,111)');
$database->addNotice(102,0,0,10,'Delivery','111,1,100,0,0,0');
check(str_contains(runTurn(202),'向盟主推荐 #111'),'Ordinary member failed to recommend trusted candidate');
check(!one('SELECT id FROM eco_ali_invite WHERE uid=111'),'Member sent an invitation directly');
runTurn(202);
check((int)one('SELECT COUNT(*) n FROM eco_bot_referrals WHERE member=102 AND candidate=111')['n']===1,'Duplicate referral');
check(str_contains(runTurn(203),'采纳成员 #102'),'Leader ignored the referral without personal contacts');
$inv=one('SELECT i.sender,r.member FROM eco_ali_invite i JOIN eco_bot_referrals r ON r.invitation=i.id WHERE i.uid=111');
check((int)$inv['sender']===103 && (int)$inv['member']===102,'Invitation attribution lost');
runTurn(211);
check((int)one('SELECT alliance FROM eco_users WHERE id=111')['alliance']===0,'One-sided referral bypassed mutual trust');
$database->addNotice(111,0,0,10,'Delivery','102,1,100,0,0,0');
check(str_contains(runTurn(211),'信任推荐人 #102'),'Candidate failed to join via trusted member');
check((int)one('SELECT COUNT(*) n FROM eco_users WHERE alliance='.(int)$allies['aid'])['n']===3,'Missing third member');
echo "Two-point referral and mutual acceptance verified\n";

matureVillage(212,[15=>5,18=>3,17=>1]);
$db->query("DELETE FROM eco_ndata WHERE uid=112");
$database->addNotice(112,0,0,10,'Delivery','110,1,100,0,0,0');
runTurn(212);
check(!one('SELECT id FROM eco_alidata WHERE leader=112'),'Two points allowed founding');
$database->addNotice(103,0,0,10,'Delivery','112,1,100,0,0,0');
check(str_contains(runTurn(203),'邀请Player112'),'Two points did not allow direct invitation');
$db->query("DELETE FROM eco_ndata WHERE uid=103");
$database->addNotice(112,0,0,10,'Delivery','103,1,100,0,0,0');
runTurn(212);
check((int)one('SELECT alliance FROM eco_users WHERE id=112')['alliance']===0,'Expired reverse trust ignored');
$database->addNotice(103,0,0,10,'Delivery','112,1,100,0,0,0');
check(str_contains(runTurn(212),'加入联盟'),'Direct mutual invitation failed');

matureVillage(204,$common+[19=>2]);
$db->query("UPDATE eco_units SET u11=0,u15=0 WHERE vref=204");
$db->query("UPDATE eco_bot_settings SET raid_mask=0,siege_enabled=0");
$db->query("DELETE FROM eco_training WHERE vref=204");
$field=one("SELECT * FROM eco_fdata WHERE vref=204");
foreach (range(1,18) as $slot) {
    if ((int)$field["f{$slot}t"]===1) break;
}
$db->query("UPDATE eco_fdata SET f$slot=0 WHERE vref=204");
// Exactly one level-one woodcutter; a three-infantry reserve used to veto it.
stock(204,40,100,50,60);
$job=nextJob(204);
check((int)($job['field']??0)===$slot,'Raider withheld the construction budget for infantry');
echo "Raider funded its resource field with an incomplete garrison\n";

$db->query("UPDATE eco_bot_settings SET raid_mask=0,siege_enabled=0");
$db->query("DELETE FROM eco_ndata");
$db->query("UPDATE eco_users SET alliance=0");
foreach (range(201,205) as $wid) {
    $uid=$wid-100;
    matureVillage($wid,$common+[19=>3]);
    $db->query("UPDATE eco_units SET u11=5 WHERE vref=$wid");
    $db->query("UPDATE eco_bot_turns SET turn_phase=0 WHERE wid=$wid");
    runTurn($wid);
    $m=one("SELECT * FROM eco_bdata WHERE wid=$wid AND type=37");
    check(!empty($m),"Missing first mansion for village $wid");
    $database->finishBuildingLevel($wid,$m['field'],1,37);
    $database->deleteBuildings($wid,[$m['id']]);
    $db->query("UPDATE eco_fdata SET f1=2 WHERE vref=$wid"); // A resource field still needs upgrading.
    stock($wid,95,75,40,40); // Just the cost of the Teuton base troop.
    $db->query("UPDATE eco_bot_turns SET turn_phase=0 WHERE wid=$wid");
    runTurn($wid);
    check(!one("SELECT heroid FROM eco_hero WHERE uid=$uid"),'Consumed the protected infrastructure budget');
    stock($wid,200000,200000,200000,200000);
    $db->query("UPDATE eco_units SET u11=5 WHERE vref=$wid");
    $db->query("UPDATE eco_bot_turns SET turn_phase=0 WHERE wid=$wid");
    $msg=runTurn($wid);
    $h=one("SELECT * FROM eco_hero WHERE uid=$uid");
    check((int)($h['unit']??0)===11 && (int)$h['intraining']===1 && $h['trainingtime']>time() && (int)$h['wref']===$wid,"Missing hero: $msg");
    check((int)one("SELECT u11 FROM eco_units WHERE vref=$wid")['u11']===4,'Hero did not consume exactly one infantry');
    $db->query("UPDATE eco_bot_turns SET turn_phase=0 WHERE wid=$wid");
    runTurn($wid);
    check((int)one("SELECT COUNT(*) n FROM eco_hero WHERE uid=$uid")['n']===1,'Duplicate hero');
}
echo "All five roles built a mansion, preserved infrastructure funds and recruited exactly one hero\n";

require_once 'GameEngine/Data/hero_full.php';
require_once 'GameEngine/Automation/AutomationHero.php';
$db->query("UPDATE eco_hero SET trainingtime=UNIX_TIMESTAMP()-1 WHERE uid BETWEEN 101 AND 105");
$upkeep=new class { use AutomationHero { updateHero as public finishHeroTraining; } };
$upkeep->finishHeroTraining();
check((int)one("SELECT COUNT(*) n FROM eco_hero h JOIN eco_units u ON u.vref=h.wref
    WHERE h.uid BETWEEN 101 AND 105 AND h.intraining=0 AND h.dead=0 AND u.hero=1")['n']===5,'Training did not produce five stationed heroes');
echo "Normal upkeep completed first-hero training for all five roles\n";

$db->query("UPDATE eco_users SET alliance=".(int)$allies['aid'].",alliance_joined=0 WHERE id IN (102,103,104)");
$db->query("UPDATE eco_movement SET proc=1");
$db->query("UPDATE eco_units SET u11=24,u14=0,u15=0 WHERE vref IN (203,204)");
$db->query("UPDATE eco_bot_turns SET turn_phase=2 WHERE wid IN (203,204)");
$db->query("UPDATE eco_bot_settings SET raid_mask=1,siege_enabled=0");
for ($i=0;$i<2;$i++) $database->addNotice(102,202,0,5,'Raid','106,206,2');
check(str_contains(runTurn(203),'增援'),'Repeated attacks did not trigger allied reinforcement');
scoutFixture(0);
check(str_contains(runTurn(204),'协助盟友反击玩家 #106'),'Repeated attacks did not trigger allied response');
$db->query("UPDATE eco_movement SET proc=1");
$db->query("UPDATE eco_units SET u11=24 WHERE vref=204");
$db->query("UPDATE eco_bot_turns SET turn_phase=2 WHERE wid=204");
$db->query("UPDATE eco_bot_settings SET raid_mask=4");
runTurn(204);
check(!one("SELECT moveid FROM eco_movement WHERE proc=0 AND sort_type=3 AND `from`=204"),'Alliance alert bypassed raid mask');
$db->query("UPDATE eco_bot_settings SET raid_mask=1");
$db->query("UPDATE eco_bot_turns SET turn_phase=2 WHERE wid=204");
$report=[104,204,2,12,...array_fill(0,9,0),12,...array_fill(0,14,0),106,206,'Target'];
$database->addNotice(104,206,0,3,'Wipeout',implode(',',$report),time()-36000);
runTurn(204);
check(!one("SELECT moveid FROM eco_movement WHERE proc=0 AND sort_type=3 AND `from`=204"),'Alliance alert bypassed defeat cooldown');
echo "Repeated attacks triggered allied support and legal retaliation, respecting mask and defeat cooldown\n";

$other=(int)one("SELECT id FROM eco_alidata WHERE leader=101")['id'];
$db->query("UPDATE eco_users SET alliance=$other,alliance_joined=0 WHERE id=101");
$db->query("DELETE FROM eco_ndata");
$db->query('UPDATE eco_users SET alliance_joined=0 WHERE id=102');
for ($i=0;$i<3;$i++) $database->addNotice(102,202,0,5,'Raid','101,201,2');
check(str_contains(runTurn(203),'敌对状态'),'Repeated raids did not trigger hostility');
$db->query("UPDATE eco_ndata SET time=UNIX_TIMESTAMP()-90000 WHERE uid=102");
check(str_contains(runTurn(203),'互不侵犯'),'Quiet period did not permit ceasefire');
$db->query('DELETE FROM eco_ndata');
for ($i=0;$i<3;$i++) {
    $database->addNotice(102,202,0,10,'Trade','101,201,100,0,0,0');
    $database->addNotice(101,201,0,10,'Trade','102,202,100,0,0,0');
}
check(str_contains(runTurn(203),'结盟'),'Mutual trade did not upgrade pact');
check((int)one('SELECT COUNT(*) n FROM eco_diplomacy WHERE accepted=1 AND type=1')['n']===1,'Duplicate or unaccepted pact');
echo "Regional founding, cross-map reinforcement and inter-alliance diplomacy verified\n";
