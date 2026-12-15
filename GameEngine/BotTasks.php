<?php
require_once __DIR__.'/BotRaidIntel.php';
require_once __DIR__.'/BotForecast.php';


/**
 * Decisions are evaluated inside one locked village turn. Costs, construction
 * times, training and movement settlement use the same data as player actions.
 */
final class BotTasks
{
    private const RES = ['wood','clay','iron','crop'];
    private const RES_LABEL = ['wood'=>'木材','clay'=>'黏土','iron'=>'铁','crop'=>'粮食'];

    private string $forecast='';
    private array $alerts=[];
    private array $grudges=[]; // attacker IDs, strongest evidence first

    public function __construct(private $db, private $v, private $b, private array $user, private int $raidMask=15, private bool $siegeEnabled=false) {}

    private function field(int $gid, bool $highest, array $busy): int
    {
        $best = 0;
        $exists = false;
        for ($i=1; $i<=40; $i++) {
            if ((int)$this->v->resarray["f{$i}t"] !== $gid) continue;
            $exists = true;
            if (isset($busy[$i])) continue;
            if (!$best || ($highest ? $this->v->resarray["f$i"] > $this->v->resarray["f$best"] : $this->v->resarray["f$i"] < $this->v->resarray["f$best"])) $best=$i;
        }
        if ($exists || $gid<=4) return $best;
        if ($gid===16) return empty($this->v->resarray['f39t']) ? 39 : 0;
        if (in_array($gid,[31,32,33,42,43,47,50],true)) return empty($this->v->resarray['f40t']) ? 40 : 0;
        for ($i=19; $i<=38; $i++) if (!isset($busy[$i]) && !(int)$this->v->resarray["f{$i}t"]) return $i;
        return 0;
    }

    /**
     * Goals specify a building type, a target level, and (for resource fields)
     * whether every plot should reach that level. The opening milestone gives
     * each role its identity; the infrastructure floor bounds its lead.
     */
    private function priorities(string $role, int $stage, int $wall, int $residence): array
    {
        $opening = match ($role) {
            'farmer' => $this->grudges ? [[23, 3], [$wall, 2]] : [[1, 1], [2, 1], [3, 1], [4, 1]],
            'trader' => [[10, 1]],
            'defender' => [[$wall, 1], [4, 1], [11, 1], [16, 1]],
            'raider' => [[16, 1], [1, 1], [15, 3], [19, 1]],
            'settler' => [[15, 2], [2, 1], [10, 1], [11, 1]],
        };
        if ($role==='defender' && $stage>=2) $opening=array_merge($opening,[[$wall,2],[19,1]]);
        $fields = [1, 2, 3, 4];
        usort($fields, fn($a, $b) => $this->v->getProd(self::RES[$a-1]) <=> $this->v->getProd(self::RES[$b-1]));
        $foundation = [];
        foreach ($fields as $gid) $foundation[] = [$gid, $stage, true];
        $storageLevel = [1=>1, 2=>3, 3=>6][$stage];
        $foundation[] = [10, $storageLevel];
        $foundation[] = [11, $storageLevel];

        $specialty = match ($role) {
            'farmer' => [[4, 5], [8, 1]],
            'trader' => [[11, 1], [15, 3], [17, 1]],
            'defender' => [[16, 1], [15, 3], [19, 1]],
            'raider' => [[15, 3], [19, 2]],
            'settler' => [[15, 5], [10, 3], [11, 3], [16, 1], [$residence, 10]],
        };
        // Build a short role-specific opening, but do not postpone
        // the shared floor behind a whole sequence of high-level upgrades.
        // An eligible village can open its market immediately. Otherwise keep
        // one role-specific opening milestone, then work on the prerequisites.
        $starter = [[17, 1], array_shift($opening), [10, 1], [11, 1], [15, 3]];
        $starter = array_merge($starter, $opening);
        foreach ($fields as $gid) $starter[] = [$gid, 1];
        $earlySpecialty = [];
        foreach ($specialty as [$gid,$target]) $earlySpecialty[] = [$gid,min($target,3)];
        // All developed villages can trade, join an alliance and maintain a garrison.
        $community = $stage>=2 ? [[18,$this->user['alliance'] ? 1 : 3],[17,1],[16,1],[15,3],[19,1]] : [];
        $core = array_merge($starter, $community, $earlySpecialty, $foundation);
        foreach ($core as $i=>$goal) $core[$i]['core'] = true;
        if ($this->canDevelopSiege($role,$stage)) {
            $specialty=array_merge($specialty,[[15,5],[22,10],[21,1],[16,3],[22,15],[21,10]]);
        }
        $goals = array_merge($core, $specialty, $this->advancedGoals($role, $stage, $wall, $residence));
        if ($stage>=3) $goals=array_merge($goals,$this->lateGoals($role,$fields,$wall,$residence));
        foreach ($fields as $gid) $goals[] = [$gid, $this->b->levelLimit($gid), true];
        $goals[] = [10, 20];
        $goals[] = [11, 20];
        return $goals;
    }

    /** Mature villages advance in tiers so a single costly specialist building
     * does not displace all production and logistics upgrades. Each list also
     * contains the ordinary prerequisites for its advanced buildings.
     */
    private function lateGoals(string $role, array $fields, int $wall, int $residence): array
    {
        $city = match ($role) {
            'farmer' => [15, 8, 9, 5, 6, 7, 16, 37, 45, 23],
            'trader' => [17, 28, 10, 11, 15, 16, 19, 22, 12, 20, 18, 27],
            'defender' => [$wall, 19, 13, 16, 22, 15, 18, 23, 36, 46, 48, 37, 29],
            'raider' => [16, 14, 19, 22, 12, 20, 21, 15, 37, 35, 41, 29, 30, 49],
            'settler' => [$residence, 24, 15, 22, 19, 16, 18, 37, 27],
        };
        // Stonework is a capital-only defensive path. The normal requirements
        // decide between a palace and the Hun command center (and enforce one palace).
        if ($role==='defender' && $this->v->capital) {
            $city[] = (int)$this->user['tribe']===6 ? 44 : 26;
            $city[] = 34;
        }
        // Use current demand to order the role's eligible choices within a tier.
        $focus = match ($role) {
            'farmer' => [[1=>5,2=>6,3=>7,4=>8][$fields[0]]],
            'trader' => $this->db->totalMerchantUsed($this->v->wid,false)>0 ? [17,28] : [10,11],
            'defender' => $this->grudges ? [$wall,23] : [19,13],
            'raider' => $this->v->unitarray['u'.self::CAVALRY[(int)$this->user['tribe']]]>=10 ? [16,14] : [22,20],
            'settler' => $this->v->unitarray['u'.((int)$this->user['tribe']*10)]>=3 ? [24,15] : [$residence,10,11],
        };
        $city = array_unique(array_merge($focus,$city,[15,10,11,17,18,16,19]));
        $goals = [];
        if ($role!=='settler' && $this->v->capital && !$this->b->getTypeLevel(26)) $goals[]=[$residence,10];
        foreach ([5,10,15,20] as $tier) {
            foreach ($fields as $gid) $goals[] = [$gid, min($tier, $this->b->levelLimit($gid)), true];
            foreach ($city as $gid) $goals[] = [$gid, min($tier, $this->b->levelLimit($gid))];
        }
        return $goals;
    }

    /** Storage can span several plots. Prefer a great store when available;
     * finish a partially built one before spending another city plot.
     */
    private function capacityUpgrade(int $ordinary, array $busy): ?array
    {
        foreach ([$ordinary===10 ? 38 : 39, $ordinary] as $gid) {
            $limit = $this->b->levelLimit($gid);
            $best = 0;
            $empty = 0;
            $unfinished = false;
            for ($i=19; $i<=38; $i++) {
                $type = (int)$this->v->resarray["f{$i}t"];
                if (!$type && !$empty && !isset($busy[$i])) $empty=$i;
                if ($type!==$gid || $this->v->resarray["f$i"] >= $limit) continue;
                $unfinished = true;
                if (!isset($busy[$i]) && (!$best || $this->v->resarray["f$i"]>$this->v->resarray["f$best"])) $best=$i;
            }
            if (!$best && !$unfinished && $empty && $this->b->meetRequirement($gid)) $best=$empty;
            if ($best) return ['gid'=>$gid, 'slot'=>$best, 'level'=>1+(int)$this->v->resarray["f$best"],
                'cost'=>$this->b->resourceRequired($best,$gid), 'core'=>true];
        }
        return null;
    }

    /** Once large storage is unlocked, keep enough vacant capital plots to
     * pay the largest field upgrade. Count the eventual capacity of existing
     * stores, so partially built stores don't reserve a second plot twice.
     */
    private function capitalStoragePlots(): int
    {
        if (!$this->v->capital || $this->b->getTypeLevel(15)<10 ||
            (!$this->v->natar && !$this->b->hasGreatStoreArtefact())) return 0;
        $required = [10=>0,11=>0];
        for ($gid=1; $gid<=4; $gid++) {
            $limit = $this->b->levelLimit($gid);
            $lowest = $this->field($gid,false,[]);
            if (!$lowest || $this->v->resarray['f'.$lowest]>=$limit) continue;
            $cost = $GLOBALS['bid'.$gid][$limit];
            $required[10] = max($required[10],$cost['wood'],$cost['clay'],$cost['iron']);
            $required[11] = max($required[11],$cost['crop']);
        }
        for ($slot=19; $slot<=38; $slot++) {
            $gid=(int)$this->v->resarray["f{$slot}t"];
            if (!in_array($gid,[10,11,38,39],true)) continue;
            $pool=in_array($gid,[10,38],true) ? 10 : 11;
            $required[$pool]-=$GLOBALS['bid'.$gid][$this->b->levelLimit($gid)]['attri']*STORAGE_MULTIPLIER;
        }
        $plots=0;
        foreach ([10=>38,11=>39] as $pool=>$great) {
            $capacity=$GLOBALS['bid'.$great][$this->b->levelLimit($great)]['attri']*STORAGE_MULTIPLIER;
            $plots+=(int)ceil(max(0,$required[$pool])/max(1,$capacity));
        }
        return $plots;
    }

    private int $shortageMask = 0;

    public function shortageMask(): int
    {
        return $this->shortageMask;
    }

    /** Observe a normal project before changing priorities. Paid queue entries
     * and capacity limits are not evidence of inadequate field production. */
    private function productionGoals(array $plan, array $operation, int $phase): array
    {
        $incoming = $this->db->getMovement(0,$this->v->wid,1,false);
        $cost = [];
        foreach ($plan as $job) {
            $status=$this->b->canBuild($job['slot'],$job['gid']);
            if ($status===7 || $status===8) {
                $cost=$job['cost'];
                break;
            }
        }
        $scores=[];
        foreach (self::RES as $i=>$r) {
            $capacity=$r==='crop' ? $this->v->maxcrop : $this->v->maxstore;
            $available=$this->v->{'a'.$r}+array_sum(array_column($incoming,$r));
            $needed=min($capacity,($cost[$r]??0)+($operation[$r]??0));
            if ($needed>$available) $this->shortageMask |= 1<<$i;
            if ($available<$capacity*0.75) $scores[$i]=0;
        }
        if ($phase!==2 || !$scores) return [];
        $recent=$this->db->dblink->execute_query('SELECT shortage_mask,decision FROM '.TB_PREFIX.'bot_turns
            WHERE uid=? AND wid=? AND decided>=UNIX_TIMESTAMP()-86400 ORDER BY id DESC LIMIT 24',
            [$this->user['id'],$this->v->wid]);
        $minimum=max(3,(int)ceil($recent->num_rows/4));
        foreach ($recent as $row) {
            foreach ($scores as $i=>$count) {
                // Pre-upgrade rows only have the explicit wait message.
                $hit=$row['shortage_mask']===null
                    ? str_contains($row['decision'],'还缺') && preg_match('/'.self::RES_LABEL[self::RES[$i]].'[0-9]+/u',$row['decision'])
                    : ((int)$row['shortage_mask'] & (1<<$i));
                if ($hit) $scores[$i]++;
            }
        }
        arsort($scores);
        $goals=[];
        foreach ($scores as $i=>$count) {
            if ($count<$minimum) break;
            $gid=$i+1;
            $goals[]=[$gid,$this->b->levelLimit($gid),true,'core'=>true,'shortage_count'=>$count];
        }
        return $goals;
    }

    private function buildingPlan(array $goals): array
    {
        $plan = [];
        $busy = array_fill_keys(array_column($this->b->buildArray, 'field'), true);
        $reserved = $this->capitalStoragePlots();
        $vacant = 0;
        for ($i=19; $i<=38; $i++) if (empty($this->v->resarray["f{$i}t"]) && !isset($busy[$i])) $vacant++;
        foreach ($goals as $goal) {
            [$gid, $target] = $goal;
            $slot = $this->field($gid, empty($goal[2]), $busy);
            if (!$slot || isset($busy[$slot])) continue;
            if ($reserved && $vacant<=$reserved && $slot>=19 && $slot<=38 &&
                empty($this->v->resarray["f{$slot}t"]) && !in_array($gid,[10,11,38,39],true)) continue;
            $level = (int)$this->v->resarray['f'.$slot];
            if ($level >= $target || isset($plan["$slot:$gid"])) continue;
            if (!$this->v->resarray["f{$slot}t"] && !$this->b->meetRequirement($gid)) continue;
            $cost = $this->b->resourceRequired($slot, $gid);
            if (!$cost['time']) continue;
            // Capacity is a prerequisite even with endlessly replenished stock.
            // Budget the store upgrade first if the intended item cannot fit.
            foreach ([10=>max($cost['wood'],$cost['clay'],$cost['iron']), 11=>$cost['crop']] as $store=>$amount) {
                if ($amount <= ($store===10 ? $this->v->maxstore : $this->v->maxcrop)) continue;
                $upgrade=$this->capacityUpgrade($store,$busy);
                if ($upgrade) {
                    $key=$upgrade['slot'].':'.$upgrade['gid'];
                    $plan[$key] ??= $upgrade;
                }
            }
            $plan["$slot:$gid"] ??= ['gid'=>$gid, 'slot'=>$slot, 'level'=>$level+1, 'cost'=>$cost, 'core'=>!empty($goal['core']), 'shortage_count'=>$goal['shortage_count']??0];
        }
        return array_values($plan);
    }

    private function queueBuilding(array $job): string
    {
        ['gid'=>$gid, 'slot'=>$slot, 'level'=>$level, 'cost'=>$cost] = $job;
        $wid = $this->v->wid;
        $this->db->modifyResource($wid, $cost['wood'], $cost['clay'], $cost['iron'], $cost['crop'], 0);
        $this->db->addBuilding($wid, $slot, $gid, 0, time()+$cost['time'], 0, $level);
        $name = Building::procResType($gid);
        $reason=empty($job['shortage_count']) ? '' : '（近期有'.$job['shortage_count'].'轮缺'.self::RES_LABEL[self::RES[$gid-1]].'）';
        return "建设{$name}至{$level}级".$reason;
    }

    /** Budget the next two distinct improvements and the next planned operation.
     * Never spend expected deliveries. They only reduce the amount to buy.
     */
    private function reserve(array $plan, array $operation): array
    {
        $budget = array_fill_keys(self::RES, 0);
        foreach (self::RES as $r) {
            $capacity = $r === 'crop' ? $this->v->maxcrop : $this->v->maxstore;
            $needed = ($operation[$r] ?? 0) + ($plan[0]['cost'][$r] ?? 0) + ($plan[1]['cost'][$r] ?? 0);
            if ($r === 'crop') $needed += max(0, -$this->v->getProd('crop'));
            $budget[$r] = (int)min($needed, $capacity);
        }
        return $budget;
    }

    private function withdrawOffer(array $order): bool
    {
        $sql = $this->db->dblink;
        $sql->execute_query('DELETE FROM '.TB_PREFIX.'market WHERE id=? AND vref=? AND accept=0',
            [$order['id'], $this->v->wid]);
        if (!$sql->affected_rows) return false;
        $this->db->getResourcesBack($this->v->wid, $order['gtype'], $order['gamt']);
        return true;
    }

    /** Replace outstanding requests for the same resource only if the player
     * trade succeeds. A rejected trip must preserve both the order and escrow.
     */
    private function acceptOffer(int $id, array $standing, int $give): bool
    {
        global $market;
        if (!$standing) return $market->completeBotOffer($id);
        $sql = $this->db->dblink;
        $payment = 'a'.self::RES[$give-1];
        $stock = $this->v->$payment;
        $accepted = false;
        $sql->query('SAVEPOINT npc_exchange');
        try {
            foreach ($standing as $order) {
                if (!$this->withdrawOffer($order)) return false;
                if ((int)$order['gtype']===$give) $this->v->$payment += (int)$order['gamt'];
            }
            // Reload the available merchants after releasing the posted orders.
            $this->db->totalMerchantUsed($this->v->wid,false);
            $accepted = (new Market())->completeBotOffer($id);
            return $accepted;
        } finally {
            $this->v->$payment = $stock;
            if (!$accepted) $sql->query('ROLLBACK TO SAVEPOINT npc_exchange');
            $sql->query('RELEASE SAVEPOINT npc_exchange');
            $this->db->totalMerchantUsed($this->v->wid,false);
        }
    }

    private function tradeForPlan(array $reserve, bool $avoidEnemies, bool $takeOnly=false, array $replenish=[]): ?string
    {
        global $market;
        $v = $this->v;
        if (!$this->b->getTypeLevel(17)) return null;
        $market->procMarket([]); // Real merchant capacity, standing offers and confirmed deliveries.
        $need = $urgent = $surplus = $room = [];
        foreach (self::RES as $index=>$r) {
            $id = $index+1;
            $stock = (int)$v->{'a'.$r};
            $incoming = array_sum(array_column($market->recieving, $r));
            $need[$id] = max(0, $reserve[$r]-$stock-$incoming);
            // Merchants may refill inputs just consumed by an actual project.
            // This extra demand is only used to match existing offers at par or better.
            $urgent[$id]=$need[$id];
            if ($reserve[$r]>0) $need[$id]=max($need[$id],($replenish[$r]??0)-$incoming);
            $surplus[$id] = max(0, $stock-$reserve[$r]);
            $room[$id] = max(0, ($r==='crop' ? $v->maxcrop : $v->maxstore)-$stock-$incoming);
        }
        $standing = $obsolete = [];
        foreach ($market->onmarket as $order) {
            $want = (int)$order['wtype'];
            $give = (int)$order['gtype'];
            if (!$need[$want] || $need[$give] || $order['wamt']>$room[$want]) {
                $obsolete[]=$order;
            } else {
                $standing[$want][] = $order;
            }
        }

        arsort($need);
        arsort($surplus);
        $p = TB_PREFIX;
        foreach ($need as $want=>$shortage) {
            if (!$shortage) break;
            $replace = array_merge($standing[$want] ?? [], $obsolete);
            if (!$replace && $market->merchantAvail()<1) continue;
            // Cancelling a stale sale may itself return the resource we seek.
            // Count that refund before deciding to purchase more of it.
            $refunded=0;
            foreach ($replace as $order) {
                if ((int)$order['gtype']===$want) $refunded+=(int)$order['gamt'];
            }
            $shortage-=$refunded;
            if ($shortage<=0) continue;
            foreach (array_keys($surplus) as $give) {
                if ($give===$want) continue;
                $r = self::RES[$give-1];
                $funds = (int)$v->{'a'.$r};
                foreach ($replace as $order) {
                    if ((int)$order['gtype']===$give) $funds += (int)$order['gamt'];
                }
                $budget = min($funds, $give===4 ? $v->maxcrop : $v->maxstore)-$reserve[$r];
                if ($budget<=0) continue;
                // Search all useful pairs; a seller's journey limit or a stale
                // order may make even the best-priced listing unavailable.
                $offers = $this->db->dblink->execute_query("SELECT m.id,s.owner FROM {$p}market m JOIN {$p}vdata s ON s.wref=m.vref
                    WHERE m.accept=0 AND s.owner<>? AND (m.alliance=0 OR m.alliance=?)
                    AND m.gtype=? AND m.wtype=? AND m.gamt BETWEEN 1 AND ?
                    AND m.wamt BETWEEN 1 AND ? AND m.wamt<=?*LEAST(m.gamt,?)
                    ORDER BY m.wamt/LEAST(m.gamt,?), LEAST(m.gamt,?) DESC,m.id",
                    [$this->user['id'],$this->user['alliance'],$want,$give,$room[$want]-$refunded,$budget,$urgent[$want]>$refunded ? 2 : 1,$shortage,$shortage,$shortage]);
                foreach ($offers as $offer) {
                    if ($avoidEnemies && isset($this->grudges[$offer['owner']])) continue;
                    if ($this->acceptOffer((int)$offer['id'], $replace, $give)) {
                        return '接受市场挂单，用'.self::RES_LABEL[$r].'换'.self::RES_LABEL[self::RES[$want-1]];
                    }
                }
            }
        }

        if ($takeOnly) return null;
        foreach ($obsolete as $order) {
            if ($this->withdrawOffer($order)) {
                return '供需已变，撤回旧挂单并取回'.self::RES_LABEL[self::RES[(int)$order['gtype']-1]];
            }
        }
        if ($market->merchantAvail()<1 || !max($surplus)) return null;
        // A standing request is not a delivery. Keep searching player offers
        // on future turns, but do not advertise the same shortage repeatedly.
        foreach ($standing as $want=>$orders) unset($need[$want]);
        if (!$need || !max($need)) return null;
        $want = array_key_first($need);
        $give = array_key_first($surplus);
        $amt = (int)min($need[$want], $surplus[$give], $market->maxcarry, $room[$want]);
        if ($amt<=0) return null;
        $cost = array_fill(1,4,0);
        $cost[$give] = $amt;
        $this->db->modifyResource($v->wid,...[...array_values($cost),0]);
        $this->db->addMarket($v->wid,$give,$amt,$want,$amt,0,0,1,0);
        return '按发展计划挂单：用'.$amt.self::RES_LABEL[self::RES[$give-1]].'换等量'.self::RES_LABEL[self::RES[$want-1]];
    }

    private function train(int $unit,int $goal,string $why,array $keep=[]): ?string
    {
        global $technology;
        $wid=$this->v->wid; $home=(int)$this->v->unitarray["u$unit"];
        $p=TB_PREFIX;
        if ($home>=$goal || $this->db->dblink->execute_query("SELECT 1 FROM {$p}training WHERE vref=? LIMIT 1",[$wid])->num_rows) return null;
        $qty=(int)min($goal-$home,3,$technology->maxUnit($unit));
        foreach ($keep as $r=>$reserved) {
            $price=$GLOBALS['u'.$unit][$r];
            if ($price>0) $qty=min($qty,(int)floor(($this->v->{'a'.$r}-$reserved)/$price));
        }
        if ($qty<1) return null;
        $technology->trainUnit($unit,$qty);
        $row=$this->db->dblink->execute_query("SELECT amt FROM {$p}training WHERE vref=? AND unit=? LIMIT 1",[$wid,$unit])->fetch_row();
        return $row ? "训练{$row[0]}名".(match ($unit%10) {0=>'移民',1=>'步兵',7=>'冲撞车',8=>'投石车',default=>in_array($unit,BotRaidIntel::SCOUTS,true)?'侦察兵':'骑兵'})."：{$why}" : null;
    }

    /** Choose an ordinary village or its occupied oasis using the same player
     * protection checks as the rally point. Unowned oases remain an alternative. */
    private function raidTarget(string $near, string $distance,bool $hasScout): ?array
    {
        global $units;
        $p=TB_PREFIX; $sql=$this->db->dblink;
        $uid=(int)$this->user['id']; $alliance=(int)$this->user['alliance'];
        if (!$this->raidMask) return null;
        $history=BotRaidIntel::reports($sql,$uid,(int)$this->v->wid);
        $alliedEnemies=array_column($this->alerts,'attacker');
        $oasis=null;
        $alertIds=implode(',',array_map('intval',$alliedEnemies)) ?: '0';
        $width=2*WORLD_MAX+1;
        $x=(int)$this->v->coor['x']; $y=(int)$this->v->coor['y'];
        $distance="POW(LEAST(ABS(w.x-($x)),$width-ABS(w.x-($x))),2)+POW(LEAST(ABS(w.y-($y)),$width-ABS(w.y-($y))),2)";

        if ($this->raidMask & BotPopulation::FREE_OASIS) {
            $neutral="SELECT w.id FROM {$p}wdata w JOIN {$p}odata o ON o.wref=w.id
                WHERE $near AND o.owner=2 AND o.conqured=0 ORDER BY $distance,w.id";
            foreach ($sql->query($neutral) as $row) {
                $id=(int)$row['id'];
                $mission=BotRaidIntel::mission($history[$id]??[],2,$hasScout);
                if (!$mission) continue;
                $oasis=[$id,'无主绿洲','mission'=>$mission,'owner'=>2,'population'=>0,
                    'report'=>$history[$id]['scout']??null];
                break;
            }
        }
        $preferOasis=$oasis && ($oasis['mission']===4 || random_int(0,1)===0);
        if ($this->raidMask & (BotPopulation::HUMAN_VILLAGE | BotPopulation::BOT_VILLAGE | BotPopulation::OWNED_OASIS)) {
            $nearby="SELECT w.id,v.wref AS home,v.owner,v.pop,0 AS oasis,$distance AS dist
                FROM {$p}wdata w JOIN {$p}vdata v ON v.wref=w.id WHERE ($near) OR v.owner IN ($alertIds)
                UNION ALL SELECT w.id,v.wref,v.owner,v.pop,1,$distance
                FROM {$p}wdata w JOIN {$p}odata o ON o.wref=w.id
                JOIN {$p}vdata v ON v.wref=o.conqured AND v.owner=o.owner WHERE $near";
            $candidates=$sql->execute_query("SELECT t.*,bp.uid AS bot_uid FROM ($nearby) t JOIN {$p}users u ON u.id=t.owner
                LEFT JOIN {$p}bot_players bp ON bp.uid=u.id
                WHERE u.id<>? AND u.access=? AND COALESCE(u.vac_mode,0)=0 AND COALESCE(u.protect,0)<=UNIX_TIMESTAMP()
                AND (u.alliance=0 OR u.alliance<>?)
                AND NOT EXISTS (SELECT 1 FROM {$p}diplomacy d WHERE d.accepted=1 AND d.type IN (1,2)
                    AND ((d.alli1=? AND d.alli2=u.alliance) OR (d.alli2=? AND d.alli1=u.alliance)))
                ORDER BY (t.owner IN ($alertIds)) DESC,t.dist,t.id",[$uid,USER,$alliance,$alliance,$alliance]);
            $fallback=null;
            foreach ($candidates as $t) {
                $allyHelp=in_array((int)$t['owner'],$alliedEnemies);
                $enemy=$allyHelp || isset($this->grudges[(int)$t['owner']]);
                $mission=BotRaidIntel::mission($history[$t['id']]??[],(int)$t['owner'],$hasScout);
                if (!$mission || (!$enemy && $mission===1 && ($preferOasis || $fallback))) continue;
                $category=$t['oasis'] ? BotPopulation::OWNED_OASIS
                    : ($t['bot_uid']===null ? BotPopulation::HUMAN_VILLAGE : BotPopulation::BOT_VILLAGE);
                if (!($this->raidMask & $category)) continue;
                $info=null;
                if ($units->validateTargetPlayer((int)$t['home'],false,$info,$mission)!=='') continue;
                $recent=$history[$t['id']]??[];
                $report=$recent['scout']??null;
                if (!$report || $report['owner']!=(int)$t['owner']) $report=$recent['battle']??null;
                $target=['population'=>(int)$t['pop'],'report'=>$report,0=>(int)$t['id'],1=>BotPopulation::RAID_TARGETS[$category], 'mission'=>$mission,'allyHelp'=>$allyHelp,'category'=>$category, 'owner'=>(int)$t['owner']];
                if ($enemy) return [...$target,(int)$t['owner']];
                if ($mission===4 && !$this->grudges && !$alliedEnemies && !$preferOasis) return $target;
                if ($preferOasis && $oasis['mission']===4) continue;
                if ($fallback && $fallback['mission']===4) continue;
                $fallback=$target;
            }
            if ($fallback) return $fallback;
        }
        return $oasis;
    }

    private function reinforcementTarget(int $slot,int $qty): ?array
    {
        global $units;
        $wid=(int)$this->v->wid; $p=TB_PREFIX;
        $alerts=$this->user['role']==='defender' ? array_column($this->alerts,'village') : [];
        $alertIds=implode(',',array_map('intval',$alerts)) ?: '0';
        $rows=$this->db->dblink->execute_query("SELECT v.wref,
            (SELECT MAX(m.endtime) FROM {$p}movement m JOIN {$p}attacks a ON a.id=m.ref
                WHERE m.`to`=v.wref AND m.proc=0 AND m.sort_type=3 AND a.attack_type IN (3,4)) deadline
            FROM {$p}vdata v JOIN {$p}users u ON u.id=v.owner
            WHERE u.alliance=? AND v.wref<>?
            AND NOT EXISTS (SELECT 1 FROM {$p}enforcement e WHERE e.vref=v.wref AND e.`from`=?)
            AND (SELECT COUNT(*) FROM {$p}enforcement e WHERE e.vref=v.wref AND e.`from`>0)<2
            AND NOT EXISTS (SELECT 1 FROM {$p}movement m JOIN {$p}attacks a ON a.id=m.ref
                WHERE m.`to`=v.wref AND m.proc=0 AND m.sort_type=3 AND a.attack_type=2)
            HAVING deadline IS NOT NULL OR v.wref IN ($alertIds)",[$this->user['alliance'],$wid,$wid]);
        $best=null;
        foreach ($rows as $row) {
            $to=(int)$row['wref'];
            $duration=$units->getWalkingTroopsTime($wid,$to,$this->user['id'],$this->user['tribe'],["u$slot"=>$qty],1,'u');
            $duration=$this->db->getArtifactsValueInfluence($this->user['id'],$wid,2,$duration);
            $onTime=time()+$duration<(int)$row['deadline'];
            if (!$onTime && (!in_array($to,$alerts) || $duration>6*3600)) continue;
            $rank=[!$onTime,$duration];
            if (!$best || $rank<$best['rank']) $best=[0=>$to,'rank'=>$rank,'preventive'=>!$onTime];
        }
        return $best;
    }

    private function march(string $role,int $unit): ?string
    {
        global $units;
        $v=$this->v; $p=TB_PREFIX; $sql=$this->db->dblink; $wid=(int)$v->wid;
        if ($sql->execute_query("SELECT 1 FROM {$p}movement WHERE proc=0 AND ((`from`=? AND sort_type IN (3,5)) OR (`to`=? AND sort_type=4)) LIMIT 1",[$wid,$wid])->num_rows) return null;
        $x=(int)$v->coor['x']; $y=(int)$v->coor['y'];
        $near="w.x BETWEEN ".($x-12)." AND ".($x+12)." AND w.y BETWEEN ".($y-12)." AND ".($y+12);
        $distance="(w.x-($x))*(w.x-($x))+(w.y-($y))*(w.y-($y))";
        if ($role==='settler') {
            if ($v->unitarray["u$unit"]<3 || min($v->awood,$v->aclay,$v->airon,$v->acrop)<750) return null;
            $count=count($this->db->getProfileVillages($this->user['id']));
            if ($this->user['cp']<($GLOBALS['cp'.CP][$count+1]??PHP_INT_MAX)) return null;
            $safetyOrder='';
            if ($this->grudges) {
                $owners=implode(',',array_keys($this->grudges)); // integer player IDs from reports
                $width=2*WORLD_MAX+1;
                $dx="LEAST(ABS(w.x-e.x),$width-ABS(w.x-e.x))";
                $dy="LEAST(ABS(w.y-e.y),$width-ABS(w.y-e.y))";
                $safetyOrder="LEAST(36,COALESCE((SELECT MIN(POW($dx,2)+POW($dy,2)) FROM {$p}vdata ev
                    JOIN {$p}wdata e ON e.id=ev.wref WHERE ev.owner IN ($owners)),36)) DESC,";
            }
            $tile=$sql->query("SELECT w.id FROM {$p}wdata w WHERE $near AND w.occupied=0 AND w.oasistype=0 AND w.fieldtype>0 ORDER BY $safetyOrder $distance,w.id LIMIT 1")->fetch_row();
            if (!$tile) return null;
            $to=(int)$tile[0];
            $duration=$units->getWalkingTroopsTime($wid,$to,0,0,[300],0);
            $duration=$this->db->getArtifactsValueInfluence($this->user['id'],$wid,2,$duration);
            $this->db->modifyResource($wid,750,750,750,750,0);
            $this->db->modifyUnit($wid,[$unit],[3],[0]);
            $this->db->addMovement(5,$wid,$to,0,time(),time()+$duration);
            return "派出3名移民前往地块 $to 建立分村";
        }
        $cavalry=self::CAVALRY[(int)$this->user['tribe']];
        if ($role==='raider' && $v->unitarray["u$cavalry"]>=12) $unit=$cavalry;
        $slot=(($unit-1)%10)+1;
        $qty=intdiv((int)$v->unitarray["u$unit"],$role==='defender' && $this->grudges ? 4 : 2);
        if ($role==='raider' && $unit===$cavalry) $qty=(int)$v->unitarray["u$unit"]-4;
        if ($role==='defender' && $this->user['role']==='defender') {
            // Keep a standing guard; under an incoming attack, hold the entire garrison.
            $qty=min($qty,(int)$v->unitarray["u$unit"]-8);
            if ($qty>=5 && $sql->execute_query("SELECT 1 FROM {$p}movement m JOIN {$p}attacks a ON a.id=m.ref
                WHERE m.`to`=? AND m.proc=0 AND m.sort_type=3 AND a.attack_type IN (3,4) LIMIT 1",[$wid])->num_rows) return null;
        }
        if ($qty<5) return null;
        if ($role==='raider') {
            if ($qty<($unit===$cavalry?8:10)) return null;
            $scout=BotRaidIntel::SCOUTS[(int)$this->user['tribe']];
            $available=(int)$v->unitarray["u$scout"];
            $tile=$this->raidTarget($near,$distance,$available>0);
            if (!$tile) {
                if (!$available && $this->raidMask) $this->forecast='缺少可用战报或侦察兵，暂缓出兵';
                return null;
            }
            $type=$tile['mission'];
            if ($type===1) {
                $unit=$scout;
                $slot=(($unit-1)%10)+1;
                $qty=min(3,$available);
            }
        } else {
            $alliance=(int)$this->user['alliance'];
            if (!$alliance) return null;
            $tile=$this->reinforcementTarget($slot,$qty);
            $type=2;
        }
        if (!$tile) return null;
        $to=(int)$tile[0];
        $army=array_fill(1,11,0);
        $army[$slot]=$qty;
        $base=$unit-$slot;
        $targets=['ctar1'=>0,'ctar2'=>0];
        $villageTarget=in_array($tile['category']??0,[BotPopulation::HUMAN_VILLAGE,BotPopulation::BOT_VILLAGE],true);
        if ($type===4 && $villageTarget && $this->canDevelopSiege($role,self::stage((int)$v->pop))
            && ($v->unitarray['u'.($base+7)] || $v->unitarray['u'.($base+8)])
            && $this->siegeWarranted($to,$tile['owner'])) {
            $info=null;
            if ($units->validateTargetPlayer($to,false,$info,3)==='') {
                $type=3;
                foreach ([7,8] as $i) $army[$i]=min(3,(int)$v->unitarray['u'.($base+$i)]);
            }
        }
        if ($type===3 || $type===4) {
            $intel=BotRaidIntel::forces($tile['report']);
            if (!$intel) return null;
            $choice=BotForecast::choose($intel,$this->user,$v,$slot,$army,
                isset($this->grudges[$tile['owner']]),$tile['population']);
            $this->forecast=(isset($choice['army'])?'':"目标 {$to}，").$choice['note'];
            if (!isset($choice['army'])) return null;
            $army=$choice['army'];
            $qty=$army[$slot];
            $type=$choice['type'];
            if ($army[8]) {
                $targets['ctar1']=$this->b->getTypeLevel(16)>=10 ? 19 : 10;
                $units->resolveCatapultTargets($targets,['to_vid'=>$to,'u8'=>$army[8]]);
            }
        }
        $walking=[]; $ids=[]; $amounts=[];
        foreach (array_filter($army) as $i=>$count) {
            $walking["u$i"]=$count;
            $ids[]=$base+$i;
            $amounts[]=$count;
        }
        $duration=$units->getWalkingTroopsTime($wid,$to,$this->user['id'],$this->user['tribe'],$walking,1,'u');
        $duration=$this->db->getArtifactsValueInfluence($this->user['id'],$wid,2,$duration);
        if (!empty($tile['allyHelp']) && $duration>6*3600) {
            $this->forecast='盟友求援目标行军超过6小时，暂缓反击';
            return null;
        }
        $ab=$v->abarray;
        $ref=$this->db->addAttack($wid,...[...array_values($army),$type,$targets['ctar1'],$targets['ctar2'],$type===1?1:0,...array_map(fn($i)=>(int)$ab["b$i"],range(1,8))]);
        $this->db->modifyUnit($wid,$ids,$amounts,array_fill(0,count($ids),0));
        $this->db->addMovement(3,$wid,$to,$ref,time(),time()+$duration);
        if ($villageTarget && $this->db->hasBeginnerProtection($wid)) {
            $this->db->updateUserField($this->user['id'],'protect',0,1);
        }
        if ($type===2) {
            $reason=$tile['preventive']?'反复遇袭，预防性增援':'增援来袭前可抵达';
            return "盟村 {$to} {$reason}，派出{$qty}人，行军".ceil($duration/60).'分钟';
        }
        if ($type===1) return "派出{$qty}名侦察兵侦察{$tile[1]}，目标 $to";
        if (!empty($tile['allyHelp'])) return "协助盟友反击玩家 #{$tile[2]}，目标 $to".($type===3?'（强攻）':'（掠夺）');
        if ($type===3) return "依据战报强攻村庄 {$to}：护卫 {$qty}，冲撞车 {$army[7]}，投石车 {$army[8]}";
        return ($type===4?(isset($tile[2])?'反击玩家 #'.$tile[2].'，前往':'前往').$tile[1].'掠夺':'增援遭到攻击的盟村')."：{$qty}名".($slot===1?'步兵':'骑兵')."，目标 $to";
    }

    public static function stage(int $population): int
    {
        return $population>=45 ? 3 : ($population>=12 ? 2 : 1);
    }

    public function decide(string $role,int $phase=0): string
    {
        $stage=self::stage((int)$this->v->pop);
        $label=[1=>'起步',2=>'专业化',3=>'成熟'][$stage];
        $longTerm=match($role){
            'farmer'=>'磨坊与烘焙坊','trader'=>'高级市场与商栈','defender'=>'城防、驻军与增援',
            'raider'=>'马厩、工坊与骑兵','settler'=>'多村扩张与市政厅'
        };
        $memory=BotDiplomacy::attackMemory($this->db->dblink,(int)$this->user['id']);
        $this->grudges=array_filter($memory,fn($entry)=>$entry['repeated']);
        if (in_array($role,['raider','defender'],true)) {
            $this->alerts=BotRaidIntel::allyAlerts($this->db->dblink,(int)$this->user['alliance'],(int)$this->user['id']);
        }
        $result=null;
        if ($this->v->capital && $stage>=2) {
            $result=BotDiplomacy::act($this->db,$this->user,(int)$this->b->getTypeLevel(18));
        }
        $result??=$this->villageDecision($role,$stage,$phase);
        if ($this->forecast) $result.="；".$this->forecast;
        if ($memory) {
            $peer=array_key_first($memory);
            $name=$this->db->getUserField($peer,'username',0) ?: "#$peer";
            $result.="（近7天被{$name}攻击{$memory[$peer]['recent']}次";
            $result.=$this->grudges ? '，'.match($role){
                'farmer'=>'优先'.Building::procResType(23).'与城墙','trader'=>'避开仇家的挂单','defender'=>'增援最多派四分之一',
                'raider'=>'优先合法反击目标','settler'=>'选址避开仇家村庄'
            }.'）' : '，保持警戒）';
        }
        preg_match('/^.{0,240}/us',"【{$label}｜{$longTerm}】{$result}",$line);
        return $line[0];
    }

    private function advancedGoals(string $role,int $stage,int $wall,int $residence): array
    {
        if ($stage<2) return [];
        $goals=[[18,$this->user['alliance'] ? 1 : 3],[15,3],[10,1],[11,1],[17,1]];
        $goals=array_merge($goals,match($role){
            'farmer'=>[[4,5],[8,1],[10,4],[11,4]],
            'trader'=>[[17,5],[10,5],[11,4]],
            'defender'=>[[$wall,4],[19,3],[22,1],[13,2]],
            'raider'=>[[19,3],[22,5],[12,3],[20,1]],
            'settler'=>[[15,5],[$residence,10],[10,5],[11,5]],
        });
        if ($stage<3) return $goals;
        return array_merge($goals,match($role){
            'farmer'=>[[15,5],[4,10],[8,5],[9,3],[10,10],[11,10]],
            'trader'=>[[15,5],[16,1],[19,3],[22,5],[12,3],[20,10],[17,20],[28,3]],
            'defender'=>[[$wall,10],[19,10],[22,5],[13,8],[18,5]],
            'raider'=>[[10,10],[11,6],[15,5],[22,10],[20,5],[21,3],[19,8]],
            'settler'=>[[16,1],[19,3],[22,10],[15,10],[24,1],[$residence,20]],
        });
    }

    private const CAVALRY = [1=>5,2=>15,3=>24,6=>54,7=>65,8=>75,9=>85];

    private function canDevelopSiege(string $role,int $stage): bool
    {
        return $this->siegeEnabled && $role==='raider' && $stage>=3
            && ($this->raidMask & (BotPopulation::HUMAN_VILLAGE | BotPopulation::BOT_VILLAGE));
    }

    // Read the attacker's own report. The numeric prefix precedes the village
    // name, which can contain commas. A changed owner invalidates the evidence.
    private function siegeWarranted(int $to,int $owner): bool
    {
        $uid=(int)$this->user['id'];
        $p=TB_PREFIX;
        $report=$this->db->dblink->execute_query("SELECT data FROM {$p}ndata
            WHERE uid=? AND toWref=? AND time>=UNIX_TIMESTAMP()-604800 AND del=0
            AND (ntype IN (1,2,3) OR (ntype=9 AND archive IN (1,2,3)))
            ORDER BY time DESC,id DESC LIMIT 1",[$uid,$to])->fetch_assoc();
        if (!$report) return false;
        $fields=array_slice(explode(',',(string)$report['data'],31),0,30);
        if (count($fields)!==30 || count(array_filter($fields,'ctype_digit'))!==30
            || (int)$fields[0]!==$uid || (int)$fields[1]!== (int)$this->v->wid
            || (int)$fields[28]!==$owner || (int)$fields[29]!==$to) return false;
        $sent=array_sum(array_slice($fields,3,10));
        $lost=array_sum(array_slice($fields,13,10));
        $loot=array_sum(array_slice($fields,23,4));
        $capacity=(int)$fields[27];
        return $lost>0 && 3*$lost<=$sent && $capacity>0 && 2*$loot<$capacity;
    }

    private function cavalry(array $keep): ?string
    {
        return $this->researchOrTrain(self::CAVALRY[(int)$this->user['tribe']],12,'骑兵',$keep);
    }

    private function researchOrTrain(int $unit,int $goal,string $name,array $keep): ?string
    {
        global $technology,$logging;
        if ($technology->getTech($unit)) return $this->train($unit,$goal,'发展'.$name.'队',$keep);
        if (!$technology->meetRRequirement($unit) || $this->v->researching) return null;
        $cost=$GLOBALS['r'.$unit]??null;
        if (!$cost) return null;
        foreach (self::RES as $r) if ($this->v->{'a'.$r}<$cost[$r]+($keep[$r]??0)) return null;
        $wid=$this->v->wid;
        $duration=round($cost['time']*$GLOBALS['bid22'][$this->b->getTypeLevel(22)]['attri']/100/SPEED);
        $this->db->modifyResource($wid,$cost['wood'],$cost['clay'],$cost['iron'],$cost['crop'],0);
        $this->db->addResearch($wid,'t'.$unit,time()+$duration);
        $logging->addTechLog($wid,'t'.$unit,1);
        return '学院开始研究本族'.$name;
    }

    private function refreshStock(): void
    {
        $stock=$this->db->getVillage($this->v->wid,0,false);
        foreach (self::RES as $r) $this->v->{'a'.$r}=min($stock[$r],$r==='crop'?$this->v->maxcrop:$this->v->maxstore);
    }

    /** A long turn interval can refill the warehouse before the next visit.
     * Look for an existing order immediately after a real debit, when the
     * village actually has room for delivery. Never post on forecast demand.
     */
    private function restockAfterSpend(string $result,array $reserve,string $role): string
    {
        if (!$this->b->getTypeLevel(17)) return $result;
        $before=[];
        foreach (self::RES as $r) $before[$r]=(int)$this->v->{'a'.$r};
        $this->refreshStock();
        $spent=[];
        foreach (self::RES as $r) $spent[$r]=max(0,$before[$r]-(int)$this->v->{'a'.$r});
        $deal=$this->tradeForPlan($reserve,$role==='trader',true,$spent);
        return $deal ? $result.'；'.$deal : $result;
    }

    private function affordableJob(array $plan,array $keep): ?array
    {
        foreach ($plan as $job) {
            if ($this->b->canBuild($job['slot'],$job['gid'])!==8) continue;
            foreach (self::RES as $r) {
                if ($this->v->{'a'.$r}-$job['cost'][$r]<($keep[$r]??0)) continue 2;
            }
            return $job;
        }
        return null;
    }

    private function firstHero(string $role,int $stage,int $phase,array $plan,int $unit,array $reserve): ?string
    {
        $v=$this->v;
        $military=in_array($role,['raider','defender'],true);
        if (!$v->capital || $stage<($military?2:3) || $v->unitarray["u$unit"]<1
            || $v->getProd('crop')<6) return null;
        $p=TB_PREFIX; $uid=(int)$this->user['id'];
        if ($this->db->dblink->execute_query("SELECT 1 FROM {$p}hero WHERE uid=? LIMIT 1",[$uid])->num_rows) return null;
        $hasMansion=$this->b->getTypeLevel(37)>0;
        if (!$hasMansion) {
            foreach ($this->b->buildArray as $order) if ((int)$order['type']===37) return null;
            $mansion=null;
            foreach ($this->buildingPlan([[37,1]]) as $candidate) {
                if ($candidate['gid']===37) $mansion=$candidate;
            }
            if (!$mansion || !in_array($this->b->canBuild($mansion['slot'],37),[7,8],true)) return null;
        }
        $cost=$hasMansion ? $GLOBALS["u$unit"] : $mansion['cost'];
        // Keep the next feasible economic upgrade in the ordinary plan order,
        // including jobs blocked only by stock or the current build queue.
        $keep=[];
        foreach ($plan as $job) {
            if (!in_array($job['gid'],[1,2,3,4,10,11,15,17],true)) continue;
            if (!in_array($this->b->canBuild($job['slot'],$job['gid']),[2,3,7,8,9],true)) continue;
            $keep=$job['cost'];
            break;
        }
        $funded=true;
        foreach (self::RES as $r) {
            $target=$cost[$r]+($keep[$r]??0);
            if ($target>($r==='crop'?$v->maxcrop:$v->maxstore)) return null;
            $reserve[$r]=max($reserve[$r],$target);
            if ($v->{'a'.$r}<$target) $funded=false;
        }
        if ($funded && ($phase===1 || ($military && $phase===0))) {
            if (!$hasMansion && $this->b->canBuild($mansion['slot'],37)!==8) return null;
            if (!$hasMansion) return $this->queueBuilding($mansion);
            $wid=(int)$v->wid;
            $end=(int)round(time()+3*$cost['time']/SPEED);
            $this->db->modifyResource($wid,$cost['wood'],$cost['clay'],$cost['iron'],$cost['crop'],0);
            $this->db->modifyUnit($wid,[$unit],[1],[0]);
            $this->db->dblink->execute_query("INSERT INTO {$p}hero
                (uid,wref,unit,name,level,points,experience,dead,health,attack,defence,attackbonus,defencebonus,
                regeneration,trainingtime,autoregen,intraining,inrevive,lastupdate)
                VALUES (?,?,?,?,0,5,0,0,100,0,0,0,0,0,?,50,1,0,UNIX_TIMESTAMP())",
                [$uid,$wid,$unit,$this->user['username'],$end]);
            return '从本族步兵中招募英雄，已进入训练';
        }
        // Before saving for a hero, finish the early production and storage floor.
        $floor=$military?2:3;
        for ($i=1;$i<=18;$i++) if ($v->resarray["f$i"]<$floor) return null;
        if (min($this->b->getTypeLevel(10),$this->b->getTypeLevel(11))<$floor) return null;

        if ($funded && $phase!==2) return null;
        if ($job=$this->affordableJob($plan,$cost)) return $this->queueBuilding($job);
        return $this->tradeForPlan($reserve,$role==='trader') ?? '为首位英雄储备资源，同时预留下一项基础建设费用';
    }

    private function villageDecision(string $role,int $stage,int $phase): string
    {
        $v = $this->v;
        $tribe = (int)$this->user['tribe'];
        $wall = [1=>31,2=>32,3=>33,6=>43,7=>42,8=>47,9=>50][$tribe];
        $residence = $tribe===6 ? 44 : 25;
        $infantry = ($tribe-1)*10+1;
        $unit = $role==='settler' ? $tribe*10 : $infantry;
        $goal = match ($role) { 'settler'=>3, 'raider'=>24, 'defender'=>16, default=>2*$stage };
        $ready = $role==='settler' ? $this->b->getTypeLevel($residence)>=10 : $this->b->getTypeLevel(19)>=1;
        $recruit = $ready && $goal && $v->unitarray["u$unit"]<$goal ? $GLOBALS["u$unit"] : [];
        $goals = $this->priorities($role,$stage,$wall,$residence);
        if (!$this->user['alliance'] && $v->capital && $stage>=2 && $this->b->getTypeLevel(18)<3
            && BotDiplomacy::localPartner($this->db->dblink,(int)$this->user['id'])) {
            array_unshift($goals,[18,3,'core'=>true]);
        }
        $scout=BotRaidIntel::SCOUTS[$tribe];
        $needsIntel=$role==='raider' && $this->raidMask && !$v->unitarray["u$scout"]
            && ($v->unitarray["u$infantry"]>=20 || $v->unitarray['u'.self::CAVALRY[$tribe]]>=12);
        if ($needsIntel) {
            $prerequisites=[[19,3],[22,1]];
            if (in_array($scout,$GLOBALS['unitsbytype']['cavalry'],true)) {
                $prerequisites=array_merge($prerequisites,[[22,5],[12,3],[20,1]]);
            } elseif ($tribe===8) {
                $prerequisites=array_merge($prerequisites,[[22,3],[12,1]]);
            } else {
                $prerequisites[]=[15,5];
            }

        }
        // A new mansion is funded together with the first hero project.
        if (!$this->b->getTypeLevel(37)) {
            $goals=array_filter($goals,fn($g)=>$g[0]!==37);
        }
        // An expensive settler can require a larger store than the current
        // building goals. Promote that capacity, without blocking other work.
        if ($recruit && $role==='settler') {
            foreach ([10=>max($recruit['wood'],$recruit['clay'],$recruit['iron']),11=>$recruit['crop']] as $gid=>$cost) {
                if ($cost>($gid===10?$v->maxstore:$v->maxcrop)) array_unshift($goals,[$gid,$this->b->getTypeLevel($gid)+1,'core'=>true]);
            }
        }
        $plan = $this->buildingPlan($goals);
        $operation = $recruit;
        if ($v->unitarray['u'.($tribe*10)]>=3) {
            $operation = array_fill_keys(self::RES, 750); // Outbound settlers carry all four resources.
        }
        if ($role==='raider' && $stage>=3 && $this->b->getTypeLevel(20)>0) {
            global $technology;
            $cavalry = self::CAVALRY[$tribe];
            if ($technology->meetRRequirement($cavalry) && !$technology->getTech($cavalry)) {
                $operation = $GLOBALS['r'.$cavalry];
            } elseif ($technology->getTech($cavalry) && $v->unitarray['u'.$cavalry]<12) {
                $operation = $GLOBALS['u'.$cavalry];
            }
        }
        if ($this->canDevelopSiege($role,$stage)) {
            global $technology;
            foreach ([7,8] as $slot) {
                $engine=($tribe-1)*10+$slot;
                if (!$technology->meetRRequirement($engine) || $v->unitarray["u$engine"]>=3) continue;
                $cost=$GLOBALS[($technology->getTech($engine)?'u':'r').$engine];
                foreach (self::RES as $r) $operation[$r]=max($operation[$r]??0,$cost[$r]);
                break;
            }
        }
        $military = in_array($role,['defender','raider'],true);
        // Reserve one affordable batch while rebuilding a military garrison.
        $batch = $military && $recruit && $v->getProd('crop')>=2
            ? min(3,$goal-(int)$v->unitarray["u$unit"]) : 0;
        $garrisonReserve=[];
        foreach (self::RES as $r) {
            $garrisonReserve[$r]=$batch*($recruit[$r]??0);
            $operation[$r]=max($operation[$r]??0,$garrisonReserve[$r]);
        }
        $promoted=$this->productionGoals($plan,$operation,$phase);
        if ($promoted) {
            // Preserve a ready first marketplace and prevent a food crisis.
            $prefix=[[17,1,'core'=>true]];
            if ($v->getProd('crop')<=1) $prefix[]=[4,$this->b->levelLimit(4),true,'core'=>true];
            $plan=$this->buildingPlan(array_merge($prefix,$promoted,$goals));
        }
        $reserve = $this->reserve($plan,$operation);

        // Urgent reinforcement remains available even while saving for a hero.
        if ($this->user['alliance'] && $this->b->getTypeLevel(16)>0 &&
            ($result=$this->march('defender',$infantry))) return $result;

        if ($role==='trader' && ($deal=$this->tradeForPlan($reserve,true,true))) {
            // A merchant should take a good order even on its construction turn.
            // Its payment is reserved independently of the real build queue.
            if ($phase!==2) return $deal;
            $this->refreshStock();
            $job=$this->affordableJob($plan,[]);
            return $job ? $deal.'；'.$this->queueBuilding($job) : $deal;
        }
        $constructionFund=[];
        if ($role==='raider') {
            // Budget one actual upgrade before spending on units. Use a payable
            // project first; if none fits yet, save for the next stock-limited one.
            $job=$this->affordableJob($plan,[]);
            $funded=$job;
            if (!$funded) {
                foreach ($plan as $option) {
                    if ($this->b->canBuild($option['slot'],$option['gid'])===7) {
                        $funded=$option;
                        break;
                    }
                }
            }
            if ($funded) {
                foreach (self::RES as $r) {
                    $constructionFund[$r]=$funded['cost'][$r];
                    $reserve[$r]=max($reserve[$r],$constructionFund[$r]);
                }
            }
        } else {
            $job=$this->affordableJob($plan,$garrisonReserve);
        }
        if ($phase===1 && $this->canDevelopSiege($role,$stage) && $v->getProd('crop')>=2) {
            foreach ([7=>'冲撞车',8=>'投石车'] as $slot=>$name) {
                if ($result=$this->researchOrTrain(($tribe-1)*10+$slot,3,$name,$constructionFund)) return $result;
            }
        }
        if ($phase===1 && $role==='raider' && $this->raidMask && $v->getProd('crop')>=2
            && ($result=$this->researchOrTrain(BotRaidIntel::SCOUTS[$tribe],3,'侦察兵',$constructionFund))) return $result;
        if (($phase!==2 || !$job) && $role==='raider' && $this->b->getTypeLevel(16)>0 &&
            ($result=$this->march('raider',$infantry))) return $result;
        // Rebuild a minimum expedition on one military turn per cycle.
        // The raider's protected construction budget still takes precedence.
        if ($role==='raider' && $phase===0 && $this->raidMask && $ready && $v->getProd('crop')>=2
            && $v->unitarray["u$infantry"]<20 && $v->unitarray['u'.self::CAVALRY[$tribe]]<12
            && ($result=$this->train($infantry,20,'积累掠夺兵力',$constructionFund))) {
            return $this->restockAfterSpend($result,$reserve,$role);
        }
        if ($needsIntel && !$v->researching && $v->getProd('crop')>=2) {
            global $technology;
            if (!$technology->meetRRequirement($scout)) {
                // Advance the first legal prerequisite with surplus funds.
                $path=$this->buildingPlan($prerequisites);
                if ($phase!==2 && $path && ($step=$this->affordableJob($path,$constructionFund))) {
                    return $this->queueBuilding($step).'（准备侦察）';
                }
            } elseif (!$technology->getTech($scout)) {
                $research=$GLOBALS['r'.$scout];
                if (max($research['wood'],$research['clay'],$research['iron'])<=$v->maxstore
                    && $research['crop']<=$v->maxcrop) {
                    if ($result=$this->researchOrTrain($scout,3,'侦察兵',$constructionFund)) return $result;
                    // Retain one upgrade whenever it fits alongside research.
                    $fits=true;
                    foreach (self::RES as $r) {
                        $target=$research[$r]+($constructionFund[$r]??0);
                        if ($target>($r==='crop'?$v->maxcrop:$v->maxstore)) $fits=false;
                    }
                    if (!$fits && $job) return $this->queueBuilding($job);
                    if ($step=$this->affordableJob($plan,$research)) return $this->queueBuilding($step);
                    foreach (self::RES as $r) $reserve[$r]=max($reserve[$r],$research[$r]);
                    return $this->tradeForPlan($reserve,false) ?? '为侦察兵研发储备资源';
                }
            }
        }
        if ($result=$this->firstHero($role,$stage,$phase,$plan,$infantry,$reserve)) return $result;
        if ($phase!==2 || !$job) {
            $settlers=$tribe*10;
            if ($this->b->getTypeLevel(16)>0 && $v->unitarray["u$settlers"]>=3 && ($result=$this->march('settler',$settlers))) return $result;
            if ($role==='raider' && $stage>=3 && $this->b->getTypeLevel(20)>0 && ($result=$this->cavalry($constructionFund))) return $result;
            if ($recruit && $v->getProd('crop')>=2 &&
                ($result=$this->train($unit,$goal,$military?'补足作战与守备兵力':'准备本族部队',$constructionFund))) {
                return $this->restockAfterSpend($result,$reserve,$role);
            }
            if ($role==='settler' && $this->b->getTypeLevel(19)>0 && $v->getProd('crop')>=2 &&
                ($result=$this->train($infantry,2*$stage,'保护移民基地'))) return $result;
            if ($result=$this->tradeForPlan($reserve,$role==='trader')) return $result;
        }
        // Once a non-expansionist capital has its own guard, it too can
        // develop one colony through a legal residence, palace or command center.
        if ($phase===1 && $role!=='settler' && $v->capital && $stage>=3 && $v->unitarray["u$infantry"]>=$goal
            && $this->b->getTypeLevel(16)>0 && ($this->b->getTypeLevel($residence)>=10 || $this->b->getTypeLevel(26)>=10)
            && count($this->db->getProfileVillages($this->user['id']))===1 && $v->getProd('crop')>=2
            && ($result=$this->train($tribe*10,3,'准备建立分村'))) return $result;
        if ($job) {
            $result=$this->queueBuilding($job);
            $remaining=array_values(array_filter($plan,fn($other)=>$other['slot']!==$job['slot']));
            return $this->restockAfterSpend($result,$this->reserve($remaining,$operation),$role);
        }

        if ($this->b->buildArray) return '等待建设队列；本轮没有可执行的建设或交易';
        if (!$plan) return '已完成当前阶段建设目标';
        $next = $plan[0];
        $name = Building::procResType($next['gid']);
        $missing = [];
        foreach (self::RES as $r) {
            $gap = (int)ceil($next['cost'][$r]-$v->{'a'.$r});
            if ($gap>0) $missing[] = self::RES_LABEL[$r].$gap;
        }
        return '等待'.$name.($missing ? '：还缺'.implode('、',$missing) : '的建设条件');
    }
}
