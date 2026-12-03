<?php
/**
 * Decisions are evaluated inside one locked village turn. Costs, construction
 * times, training and movement settlement use the same data as player actions.
 */
final class BotTasks
{
    private const NAMES = [1=>'伐木场',2=>'黏土坑',3=>'铁矿',4=>'农田',10=>'仓库',11=>'粮仓',
        8=>'磨坊',9=>'烘焙坊',12=>'铁匠铺',13=>'军械库',23=>'山洞',18=>'大使馆',20=>'马厩',21=>'工坊',22=>'学院',24=>'市政厅',28=>'商栈',15=>'中心大楼',16=>'集结点',17=>'市场',19=>'兵营',25=>'行宫',44=>'指挥中心'];
    private const RES = ['wood','clay','iron','crop'];
    private const RES_LABEL = ['wood'=>'木材','clay'=>'黏土','iron'=>'铁','crop'=>'粮食'];

    private array $grudges=[]; // attacker IDs, strongest evidence first

    public function __construct(private $db, private $v, private $b, private array $user, private int $raidMask=15) {}

    private function field(int $gid,bool $highest=false): int
    {
        $best = 0;
        for ($i=1; $i<=40; $i++) {
            if ((int)$this->v->resarray["f{$i}t"] !== $gid) continue;
            if (!$best || ($highest ? $this->v->resarray["f$i"] > $this->v->resarray["f$best"] : $this->v->resarray["f$i"] < $this->v->resarray["f$best"])) $best=$i;
        }
        if ($best) return $best;
        if ($gid===16) return 39;
        if ($gid>=31 && in_array($gid,[31,32,33,42,43,47,50],true)) return 40;
        for ($i=19; $i<=38; $i++) if (!(int)$this->v->resarray["f{$i}t"]) return $i;
        return 0;
    }

    private function build(int $gid, string $why, int $depth=0,bool $highest=false): string
    {
        $v=$this->v; $b=$this->b; $wid=$v->wid;
        $name=self::NAMES[$gid] ?? '城墙';
        $slot=$this->field($gid,$highest);
        if (!$slot) return "等待空地：$name";
        if (!(int)$v->resarray["f{$slot}t"] && !$b->meetRequirement($gid)) return "等待建筑前置条件：$name";
        $status=$b->canBuild($slot,$gid);
        if ($depth<2 && isset([4=>4,5=>10,6=>11][$status])) {
            $needed=[4=>4,5=>10,6=>11][$status];
            if ($gid!==$needed) return $this->build($needed,"为{$name}补足产粮或容量",$depth+1);
        }
        $cost=$b->resourceRequired($slot,$gid);
        if ($status!==8) {
            $missing=[];
            foreach (self::RES as $r) {
                $gap=(int)ceil($cost[$r]-$v->{'a'.$r});
                if ($gap>0) $missing[]=self::RES_LABEL[$r].$gap;
            }
            return $missing ? "等待{$name}：还缺".implode('、',$missing) : "等待{$name}建设条件（代码{$status}）";
        }
        $level=(int)$v->resarray["f$slot"]+1;
        $this->db->modifyResource($wid,$cost['wood'],$cost['clay'],$cost['iron'],$cost['crop'],0);
        $this->db->addBuilding($wid,$slot,$gid,0,time()+$cost['time'],0,$level);
        return "建设{$name}至{$level}级：{$why}";
    }

    private function economy(string $why): string
    {
        $rates=[];
        foreach (self::RES as $i=>$r) {
            $slot=$this->field($i+1);
            if ($this->v->resarray["f$slot"]<10) $rates[$i+1]=$this->v->getProd($r);
        }
        if (!$rates) return '资源田已达到本策略的目标';
        asort($rates);
        return $this->build(array_key_first($rates),$why);
    }

    private function trade(): ?string
    {
        $wid=$this->v->wid;
        if ($this->db->totalMerchantUsed($wid,false)>=$this->b->getTypeLevel(17)) return null;
        $stock=[];
        foreach (self::RES as $i=>$r) $stock[$i+1]=(int)$this->v->{'a'.$r};
        asort($stock);
        $want=array_key_first($stock); $give=array_key_last($stock);
        $amount=min(100,(int)floor(($stock[$give]-$stock[$want])/2),(int)floor(500*TRADER_CAPACITY));
        if ($amount<30) return null;
        $cost=[1=>0,2=>0,3=>0,4=>0]; $cost[$give]=$amount;
        $this->db->modifyResource($wid,...[...array_values($cost),0]);
        $this->db->addMarket($wid,$give,$amount,$want,$amount,0,0,1,0);
        return '市场挂单：用'.$amount.self::RES_LABEL[self::RES[$give-1]].'换等量'.self::RES_LABEL[self::RES[$want-1]];
    }

    private function train(int $unit,int $goal,string $why): ?string
    {
        global $technology;
        $wid=$this->v->wid; $home=(int)$this->v->unitarray["u$unit"];
        $p=TB_PREFIX;
        if ($home>=$goal || $this->db->dblink->execute_query("SELECT 1 FROM {$p}training WHERE vref=? LIMIT 1",[$wid])->num_rows) return null;
        $qty=(int)min($goal-$home,3,$technology->maxUnit($unit));
        if ($qty<1) return null;
        $technology->trainUnit($unit,$qty);
        $row=$this->db->dblink->execute_query("SELECT amt FROM {$p}training WHERE vref=? AND unit=? LIMIT 1",[$wid,$unit])->fetch_row();
        return $row ? "训练{$row[0]}名".($unit%10===0?'移民':($unit%10===1?'步兵':'骑兵'))."：{$why}" : null;
    }

    /** Choose an ordinary village or its occupied oasis using the same player
     * protection checks as the rally point. Unowned oases remain an alternative. */
    private function raidTarget(string $near, string $distance): ?array
    {
        global $units;
        $p=TB_PREFIX; $sql=$this->db->dblink;
        $uid=(int)$this->user['id']; $alliance=(int)$this->user['alliance'];
        if (!$this->raidMask) return null;
        $neutral="SELECT w.id FROM {$p}wdata w JOIN {$p}odata o ON o.wref=w.id
            WHERE $near AND o.owner=2 AND o.conqured=0 ORDER BY $distance,w.id LIMIT 1";
        $oasis=($this->raidMask & BotPopulation::FREE_OASIS) ? $sql->query($neutral)->fetch_row() : null;
        // Choose the target class before distance sorting: the many adjacent
        // oases would otherwise almost always hide populated villages.
        $preferOasis=$oasis && random_int(0,1)===0;
        if (($this->raidMask & (BotPopulation::HUMAN_VILLAGE | BotPopulation::BOT_VILLAGE | BotPopulation::OWNED_OASIS)) && (!$preferOasis || $this->grudges)) {
            $nearby="SELECT w.id,v.wref AS home,v.owner,0 AS oasis,$distance AS dist
                FROM {$p}wdata w JOIN {$p}vdata v ON v.wref=w.id WHERE $near
                UNION ALL SELECT w.id,v.wref,v.owner,1,$distance
                FROM {$p}wdata w JOIN {$p}odata o ON o.wref=w.id
                JOIN {$p}vdata v ON v.wref=o.conqured AND v.owner=o.owner WHERE $near";
            $candidates=$sql->execute_query("SELECT t.*,bp.uid AS bot_uid FROM ($nearby) t JOIN {$p}users u ON u.id=t.owner
                LEFT JOIN {$p}bot_players bp ON bp.uid=u.id
                WHERE u.id<>? AND u.access=? AND COALESCE(u.vac_mode,0)=0 AND COALESCE(u.protect,0)<=UNIX_TIMESTAMP()
                AND (u.alliance=0 OR u.alliance<>?)
                AND NOT EXISTS (SELECT 1 FROM {$p}diplomacy d WHERE d.accepted=1 AND d.type IN (1,2)
                    AND ((d.alli1=? AND d.alli2=u.alliance) OR (d.alli2=? AND d.alli1=u.alliance)))
                ORDER BY t.dist,t.id",[$uid,USER,$alliance,$alliance,$alliance]);
            $fallback=null;
            foreach ($candidates as $t) {
                $enemy=isset($this->grudges[(int)$t['owner']]);
                if (!$enemy && ($preferOasis || $fallback)) continue;
                $category=$t['oasis'] ? BotPopulation::OWNED_OASIS
                    : ($t['bot_uid']===null ? BotPopulation::HUMAN_VILLAGE : BotPopulation::BOT_VILLAGE);
                if (!($this->raidMask & $category)) continue;
                $info=null;
                if ($units->validateTargetPlayer((int)$t['home'],false,$info,4)!=='') continue;
                $target=[(int)$t['id'],BotPopulation::RAID_TARGETS[$category]];
                if ($enemy) return [...$target,(int)$t['owner']];
                if (!$this->grudges) return $target;
                $fallback=$target;
            }
            if ($fallback) return $fallback;
        }
        return $oasis ? [(int)$oasis[0],'无主绿洲'] : null;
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
        if ($role==='raider' && $v->unitarray["u$cavalry"]>=10) $unit=$cavalry;
        $slot=(($unit-1)%10)+1;
        $qty=intdiv((int)$v->unitarray["u$unit"],$role==='defender' && $this->grudges ? 4 : 2);
        if ($qty<5) return null;
        if ($role==='raider') {
            $tile=$this->raidTarget($near,$distance);
            $type=4;
        } else {
            $alliance=(int)$this->user['alliance'];
            if (!$alliance) return null;
            $tile=$sql->query("SELECT w.id FROM {$p}wdata w JOIN {$p}vdata v ON v.wref=w.id JOIN {$p}users u ON u.id=v.owner WHERE $near AND w.id<>$wid AND u.alliance=$alliance AND EXISTS (SELECT 1 FROM {$p}movement m JOIN {$p}attacks a ON a.id=m.ref WHERE m.`to`=w.id AND m.proc=0 AND m.sort_type=3 AND a.attack_type IN (3,4)) ORDER BY $distance LIMIT 1")->fetch_row();
            $type=2;
        }
        if (!$tile) return null;
        $to=(int)$tile[0];
        $duration=$units->getWalkingTroopsTime($wid,$to,$this->user['id'],$this->user['tribe'],["u$slot"=>$qty],1,'u');
        $duration=$this->db->getArtifactsValueInfluence($this->user['id'],$wid,2,$duration);
        $ab=$v->abarray;
        $army=array_fill(1,11,0);
        $army[$slot]=$qty;
        $ref=$this->db->addAttack($wid,...[...array_values($army),$type,0,0,0,...array_map(fn($i)=>(int)$ab["b$i"],range(1,8))]);
        $this->db->modifyUnit($wid,[$unit],[$qty],[0]);
        $this->db->addMovement(3,$wid,$to,$ref,time(),time()+$duration);
        if ($type===4 && in_array($tile[1], [BotPopulation::RAID_TARGETS[BotPopulation::HUMAN_VILLAGE],BotPopulation::RAID_TARGETS[BotPopulation::BOT_VILLAGE]], true) && $this->db->hasBeginnerProtection($wid)) {
            $this->db->updateUserField($this->user['id'],'protect',0,1);
        }
        return ($type===4?(isset($tile[2])?'反击玩家 #'.$tile[2].'，前往':'前往').$tile[1].'掠夺':'增援遭到攻击的盟村')."：{$qty}名".($slot===1?'步兵':'骑兵')."，目标 $to";
    }

    public static function stage(int $population): int
    {
        return $population>=45 ? 3 : ($population>=12 ? 2 : 1);
    }

    public function decide(string $role): string
    {
        $stage=self::stage((int)$this->v->pop);
        $label=[1=>'起步',2=>'专业化',3=>'成熟'][$stage];
        $longTerm=match($role){
            'farmer'=>'磨坊与烘焙坊','trader'=>'高级市场与商栈','defender'=>'城防与军械库',
            'raider'=>'马厩、工坊与骑兵','settler'=>'多村扩张与市政厅'
        };
        $memory=BotDiplomacy::attackMemory($this->db->dblink,(int)$this->user['id']);
        $this->grudges=array_filter($memory,fn($entry)=>$entry['repeated']);
        $result=null;
        if ($this->v->capital && $stage>=2) {
            $result=BotDiplomacy::act($this->db,$this->user,(int)$this->b->getTypeLevel(18));
        }
        $result??=$this->villageDecision($role,$stage);
        if ($memory) {
            $peer=array_key_first($memory);
            $name=$this->db->getUserField($peer,'username',0) ?: "#$peer";
            $result.="（近7天被{$name}攻击{$memory[$peer]['recent']}次";
            $result.=$this->grudges ? '，'.match($role){
                'farmer'=>'优先山洞与城墙','trader'=>'避开仇家的挂单','defender'=>'增援最多派四分之一',
                'raider'=>'优先合法反击目标','settler'=>'选址避开仇家村庄'
            }.'）' : '，保持警戒）';
        }
        return "【{$label}｜{$longTerm}】{$result}";
    }

    private function advancedGoals(string $role,int $stage,int $wall,int $residence): array
    {
        if ($stage<2) return [];
        $goals=[[18,in_array($role,['trader','defender'],true)?3:1],[15,3],[10,1],[11,1],[17,1]];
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

    private const CAVALRY = [1=>5,2=>15,3=>24,6=>54,7=>64,8=>75,9=>85];

    private function cavalry(): ?string
    {
        global $technology,$logging;
        $unit=self::CAVALRY[(int)$this->user['tribe']];
        if ($technology->getTech($unit)) return $this->train($unit,12,'发展骑兵队');
        if (!$technology->meetRRequirement($unit) || $this->v->researching) return null;
        $cost=$GLOBALS['r'.$unit]??null;
        if (!$cost) return null;
        foreach (self::RES as $r) if ($this->v->{'a'.$r}<$cost[$r]) return null;
        $wid=$this->v->wid;
        $duration=round($cost['time']*$GLOBALS['bid22'][$this->b->getTypeLevel(22)]['attri']/100/SPEED);
        $this->db->modifyResource($wid,$cost['wood'],$cost['clay'],$cost['iron'],$cost['crop'],0);
        $this->db->addResearch($wid,'t'.$unit,time()+$duration);
        $logging->addTechLog($wid,'t'.$unit,1);
        return '学院开始研究本族骑兵';
    }

    private function buyOffer(bool $avoidEnemies=false): ?string
    {
        global $market;
        $v=$this->v; $p=TB_PREFIX; $wid=(int)$v->wid;
        $stock=[];
        foreach (self::RES as $i=>$r) $stock[$i+1]=(int)$v->{'a'.$r};
        asort($stock);
        $want=array_key_first($stock); $give=array_key_last($stock);
        $budget=min(200,intdiv($stock[$give]-$stock[$want],2));
        if ($budget<30 || $this->db->totalMerchantUsed($wid,false)>=$this->b->getTypeLevel(17)) return null;
        $room=($want===4?$v->maxcrop:$v->maxstore)-$stock[$want];
        $exclude='';
        if ($avoidEnemies && $this->grudges) $exclude=' AND s.owner NOT IN ('.implode(',',array_keys($this->grudges)).')';
        $offer=$this->db->dblink->execute_query("SELECT m.id FROM {$p}market m JOIN {$p}vdata s ON s.wref=m.vref
            WHERE m.accept=0 AND m.alliance=0 AND s.owner<>? AND m.gtype=? AND m.wtype=? $exclude
            AND m.wamt BETWEEN 1 AND ? AND m.gamt BETWEEN GREATEST(30,m.wamt) AND ? ORDER BY m.id LIMIT 1",
            [$this->user['id'],$want,$give,$budget,(int)$room])->fetch_row();
        if ($offer && $market->completeBotOffer((int)$offer[0])) return '接受市场挂单，商人已出发交换'.self::RES_LABEL[self::RES[$want-1]];
        return null;
    }

    private function villageDecision(string $role,int $stage): string
    {
        $v=$this->v; $b=$this->b;
        $tribe=(int)$this->user['tribe']; $infantry=10*($tribe-1)+1;
        $wall=[1=>31,2=>32,3=>33,6=>43,7=>42,8=>47,9=>50][$tribe];
        $residence=$tribe===6?44:25;
        $goals=match($role){
            'farmer'=>[],
            'trader'=>[[10,1],[11,1],[15,3],[17,1]],
            'defender'=>[[$wall,1],[16,1],[15,3],[19,1]],
            'raider'=>[[16,1],[15,3],[19,2]],
            'settler'=>[[15,5],[10,3],[11,3],[16,1],[$residence,10]],
        };
        $reason=match($role){'farmer'=>'提高最低资源时产','trader'=>'建立贸易能力','defender'=>'准备村防和增援','raider'=>'集结掠夺队','settler'=>'为移民和分村做准备'};
        if ($role==='farmer' && $this->grudges) {
            $goals=[[23,3],[$wall,2]];
            if ($b->getTypeLevel(23)<3 || $b->getTypeLevel($wall)<2) $reason='连续遇袭，保护库存与村庄';
        }
        $goals=array_merge($goals,$this->advancedGoals($role,$stage,$wall,$residence));
        // Reserve regular building turns so repeated training and market offers
        // cannot consume every opportunity to pursue the longer-term plan.
        $buildTurn=!$b->buildArray && (intdiv(time(),180)+(int)$v->wid)%2===0;
        if ($buildTurn) {
            foreach ($goals as [$gid,$level]) {
                if ($b->getTypeLevel($gid)<$level) return $this->build($gid,$reason,0,$gid<=4);
            }
        }
        if ($stage>=2 && $b->getTypeLevel(17)>0 && ($result=$this->buyOffer($role==='trader'))) return $result;
        if ($role==='raider' && $stage>=3 && $b->getTypeLevel(20)>0 && ($result=$this->cavalry())) return $result;
        if ($role==='trader' && $b->getTypeLevel(17)>0 && ($result=$this->trade())) return $result;
        if (in_array($role,['defender','raider','settler'],true) && $b->getTypeLevel(16)>0) {
            $unit=$role==='settler'?$tribe*10:$infantry;
            if ($result=$this->march($role,$unit)) return $result;
            $ready=$role==='settler'?$b->getTypeLevel($residence)>=10:$b->getTypeLevel(19)>=1;
            if ($ready && $v->getProd('crop')>=2 && ($result=$this->train($unit,$role==='settler'?3:($role==='raider'?24:16),$reason))) return $result;
            if ($ready && $role==='settler' && $v->unitarray["u$unit"]<3) {
                $c=$GLOBALS["u$unit"];
                $needsStore=max($c['wood'],$c['clay'],$c['iron'])>$v->maxstore;
                $needsGranary=$c['crop']>$v->maxcrop;
                if ($needsStore) $goals[]=[10,$b->getTypeLevel(10)+1];
                if ($needsGranary) $goals[]=[11,$b->getTypeLevel(11)+1];
                if (!$b->buildArray && !$needsStore && !$needsGranary && $v->getProd('crop')>=2) {
                    return '为移民预留资源，等待训练费用或扩张名额';
                }
            }
        }
        if ($b->buildArray) return '等待建设队列完工：'.$reason;
        foreach ($goals as [$gid,$level]) {
            if ($b->getTypeLevel($gid)<$level) return $this->build($gid,$reason,0,$gid<=4);
        }
        return $this->economy($reason);
    }
}
