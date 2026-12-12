<?php
/** Decisions use only reports delivered to the raider or its current allies. */
final class BotRaidIntel
{
    public const SCOUTS = [1=>4,2=>14,3=>23,6=>52,7=>64,8=>74,9=>82];

    public static function allyAlerts(mysqli $sql,int $alliance,int $uid): array
    {
        if (!$alliance) return [];
        $p=TB_PREFIX;
        // Repeated incoming reports act as a temporary request for help.
        $rows=$sql->execute_query("SELECT n.toWref village,CAST(SUBSTRING_INDEX(n.data,',',1) AS UNSIGNED) attacker
            FROM {$p}users u JOIN {$p}bot_players b ON b.uid=u.id AND b.active=1
            JOIN {$p}ndata n ON n.uid=u.id JOIN {$p}vdata v ON v.wref=n.toWref AND v.owner=u.id
            WHERE u.alliance=? AND u.id<>? AND n.ntype IN (4,5,6,7) AND n.del=0
            AND n.time>=GREATEST(UNIX_TIMESTAMP()-86400,COALESCE(u.alliance_joined,0))
            GROUP BY n.toWref,attacker HAVING COUNT(*)>=2 ORDER BY MAX(n.time) DESC",[$alliance,$uid]);
        return $rows->fetch_all(MYSQLI_ASSOC);
    }

    public static function reports(mysqli $sql,int $uid,int $wid): array
    {
        $rows=$sql->execute_query("SELECT toWref,IF(ntype=9,archive,ntype) kind,data,time
            FROM ".TB_PREFIX."ndata WHERE uid=? AND del=0 AND time>=UNIX_TIMESTAMP()-86400
            AND IF(ntype=9,archive,ntype) IN (1,2,3,18,19,21) ORDER BY time DESC,id DESC",[$uid]);
        $history=[];
        foreach ($rows as $row) {
            $to=(int)$row['toWref'];
            $kind=(int)$row['kind'];
            $key=$kind>=18?'scout':'battle';
            if (isset($history[$to][$key])) continue;
            $fields=explode(',', $row['data'], 246);
            if (count(array_filter(array_slice($fields,0,30),'ctype_digit'))!==30) continue;
            if ((int)($fields[0]??0)!==$uid || (int)($fields[1]??0)!==$wid || (int)($fields[29]??0)!==$to) continue;
            $history[$to][$key]=['time'=>(int)$row['time'],'owner'=>(int)$fields[28],'kind'=>$kind,'fields'=>$fields];
        }
        return $history;
    }

    // The report contains ten groups (own troops and nine reinforcement
    // tribes), each with a tribe marker, ten sent counts and ten losses.
    private static function defenders(array $f): ?int
    {
        if (count($f)<245 || array_slice($f,31,3)!==['','','']) return null;
        $total=0;
        for ($i=35;$i<245;$i+=21) {
            $counts=array_slice($f,$i,10);
            if (count(array_filter($counts,'ctype_digit'))!==10) return null;
            $total+=array_sum($counts);
        }
        return $total;
    }

    public static function mission(array $history,int $owner,int $strength,bool $hasScout): int
    {
        $battle=$history['battle']??null;
        $scout=$history['scout']??null;
        if ($battle && $battle['owner']===$owner) {
            if ($battle['kind']===3) return 0;
            $f=$battle['fields'];
            $replacement=0;
            for ($i=1;$i<=10;$i++) {
                $unit=$GLOBALS['u'.(((int)$f[2]-1)*10+$i)]??[];
                foreach (['wood','clay','iron','crop'] as $r) $replacement+=(int)$f[12+$i]*($unit[$r]??0);
            }
            if (time()-$battle['time']<21600 && $replacement>array_sum(array_slice($f,23,4))) return 0;
        }
        if ($scout && $scout['owner']===$owner && time()-$scout['time']<21600) {
            if ($scout['kind']===19) return 0;
            $guards=self::defenders($scout['fields']);
            return $guards!==null && $guards*2<=$strength ? 4 : 0;
        }
        if ($hasScout) return 1;
        // Unscouted wildlife wiped out every early expedition.
        return $owner===2 ? 0 : 4;
    }
}
