<?php
require_once __DIR__.'/Battle.php';

final class BotForecast
{
    public static function choose(array $intel, array $user, $village, int $slot, array $army,
                                  bool $retaliation, int $population): array
    {
        global $battle;
        $limit=$retaliation ? 35 : match ($user['role']) {
            'raider'=>25, 'defender'=>15, default=>10
        };
        $tribe=(int)$user['tribe'];
        $base=($tribe-1)*10;
        $home=(int)$village->unitarray['u'.($base+$slot)];
        $maximum=$home-($slot===1 ? 8 : 4);
        $minimum=$slot===1 ? 10 : 8;
        $counts=array_unique([$minimum,$army[$slot],intdiv($maximum*3,4),$maximum]);
        $siege=$army[7] || $army[8];
        $guards=array_sum($intel['units']);
        $wall=$intel['wall']??($intel['tribe']===4 ? 0 : 5);
        $input=['a1_v'=>$tribe,'tribe'=>$intel['tribe'],'walllevel'=>$wall,
            'ew1'=>(int)$village->pop,'ew2'=>$population];
        foreach ($intel['units'] as $i=>$count) $input['a2_'.$i]=$count;
        for ($i=1;$i<=8;$i++) $input['f1_'.$i]=(int)$village->abarray["b$i"];
        $best=null;
        $safest=null;
        foreach ($siege ? [4,3] : [4] as $mode) {
            foreach ($counts as $count) {
                if ($count<$minimum || $count>$maximum) continue;
                $force=$army;
                $force[$slot]=$count;
                if ($mode===4) $force[7]=$force[8]=0;
                $post=$input;
                $post['ktyp']=$mode-3;
                foreach (array_filter($force) as $i=>$n) $post['a1_'.$i]=$n;
                // The simulator takes troop counts and zero real-world IDs.
                $result=$battle->simulate($post);
                $loss=0;
                $cost=0;
                foreach (array_filter($force) as $i=>$n) {
                    $dead=(int)$result['casualties_attacker'][$i];
                    $loss+=$dead;
                    $unit=$GLOBALS['u'.($base+$i)];
                    $cost+=$dead*($unit['wood']+$unit['clay']+$unit['iron']+$unit['crop']);
                }
                $sent=array_sum($force);
                $rate=100*$loss/$sent;
                $carry=(int)$result['bounty'];
                $loot=min($intel['stock']??$carry,$carry);
                $net=$loot-$cost;
                $label=$mode===3?'强攻':'掠夺';
                $wallLabel=$intel['wall']===null && $intel['tribe']!==4 ? '估计墙5级' : "墙{$wall}级";
                $lootLabel=$intel['stock']===null?'携带上限':'预计最多带回';
                $note="模拟{$label}：守军{$guards}，{$wallLabel}，出动{$sent}，预计损失{$loss}（".round($rate,1)."%），补兵费{$cost}，{$lootLabel}{$loot}";
                $reason=match (true) {
                    $rate>$limit=>"预计战损超过{$limit}%",
                    $result['Attack_points']<=$result['Defend_points']=>'预计攻不下目标',
                    $mode===4 && $net<=0 && !$retaliation=>'预计收益不足以覆盖补兵费',
                    default=>''
                };
                if ($reason!=='') {
                    if (!$safest || $rate<$safest['rate']) {
                        $safest=['rate'=>$rate,'note'=>$note."，暂缓：".$reason];
                    }
                    continue;
                }
                // Prefer a profitable raid. A warranted siege may pursue a
                // strategic objective when a raid would not cover its losses.
                $rank=[$net>0 && $mode===4,$mode===3,$net,-$loss,-$sent];
                if (!$best || $rank>$best['rank']) {
                    $best=['rank'=>$rank,'army'=>$force,'type'=>$mode,'note'=>$note];
                }
            }
        }
        return $best??$safest??['note'=>'可出动兵力不足，暂缓'];
    }
}
