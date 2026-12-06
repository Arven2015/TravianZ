<?php
final class BotDiplomacy
{
    // Interpret only reports delivered to this account. Outgoing transfer and
    // reinforcement copies identify the actor as the sender and are skipped.
    public static function contacts(mysqli $sql, int $uid): array
    {
        $p=TB_PREFIX;
        $rows=$sql->execute_query("SELECT ntype,SUBSTRING_INDEX(data, ',', 6) AS data FROM {$p}ndata WHERE uid=? AND time>=UNIX_TIMESTAMP()-604800
            AND ntype IN (4,5,6,7,8,10,11,12,13)",[$uid]);
        $contacts=[];
        foreach ($rows as $row) {
            $type=(int)$row['ntype'];
            $parts=explode(',',$row['data']);
            $peer=(int)($parts[$type===8?1:0]??0);
            if ($peer<=3 || $peer===$uid) continue;
            $key=$type===8?'support':($type<=7?'attack':'delivery');
            if ($key==='delivery' && array_sum(array_map('intval',array_slice($parts,2,4)))<30) continue;
            $contacts[$peer]??=['support'=>0,'attack'=>0,'delivery'=>0];
            $contacts[$peer][$key]++;
        }
        foreach ($contacts as &$c) {
            $c['score']=min(10,2*$c['delivery'])+min(12,4*$c['support'])-8*$c['attack'];
        }
        unset($c);
        uasort($contacts,fn($a,$b)=>$b['score']<=>$a['score']);
        return $contacts;
    }

    /** Two hits no more than seven days apart start a grudge. Keep it until
     * seven quiet days have passed since that player's most recent hit. */
    public static function attackMemory(mysqli $sql, int $uid): array
    {
        $week=7*86400;
        $now=time();
        $rows=$sql->execute_query("SELECT SUBSTRING_INDEX(data, ',', 1) AS attacker,time
            FROM ".TB_PREFIX."ndata WHERE uid=? AND ntype IN (4,5,6,7) AND time BETWEEN ? AND ?
            ORDER BY time,id",[$uid,$now-2*$week,$now]);
        $memory=[];
        foreach ($rows as $row) {
            $peer=(int)$row['attacker']; $when=(int)$row['time'];
            if ($peer<=3 || $peer===$uid) continue;
            if (!isset($memory[$peer]) || $when-$memory[$peer]['last']>$week) {
                $memory[$peer]=['last'=>$when,'recent'=>0,'repeated'=>false];
            } else {
                $memory[$peer]['repeated']=true;
            }
            $memory[$peer]['last']=$when;
            if ($when >= $now-$week) $memory[$peer]['recent']++;
        }
        $memory=array_filter($memory,fn($entry)=>$entry['recent']>0);
        uasort($memory,fn($a,$b)=>[$b['repeated'],$b['recent'],$b['last']] <=> [$a['repeated'],$a['recent'],$a['last']]);
        return $memory;
    }

    private static function reason(array $c): string
    {
        return "近7天到货{$c['delivery']}次、增援{$c['support']}次、遇袭{$c['attack']}次";
    }

    public static function act($db, array $actor, int $embassy): ?string
    {
        $uid=(int)$actor['id']; $aid=(int)$actor['alliance']; $p=TB_PREFIX; $sql=$db->dblink;
        $contacts=self::contacts($sql,$uid);
        if (!$aid) {
            // Prefer the most trusted inviter. Recheck the actual alliance and
            // capacity under a lock before changing the membership.
            $invites=$sql->execute_query("SELECT i.id,i.sender,i.alliance FROM {$p}ali_invite i JOIN {$p}users u ON u.id=i.sender AND u.alliance=i.alliance WHERE i.uid=? AND i.accept=0 ORDER BY i.id",[$uid])->fetch_all(MYSQLI_ASSOC);
            usort($invites,fn($a,$b)=>($contacts[$b['sender']]['score']??0)<=>($contacts[$a['sender']]['score']??0));
            foreach ($invites as $inv) {
                $c=$contacts[$inv['sender']]??null;
                if (!$c) continue;
                if ($c['attack']) {
                    $db->removeInvitation($inv['id']);
                    return '拒绝联盟邀请：'.self::reason($c);
                }
                if ($c['score']<4 || !$embassy) continue;
                $ally=$sql->execute_query("SELECT id,tag,`max` FROM {$p}alidata WHERE id=? FOR UPDATE",[$inv['alliance']])->fetch_assoc();
                if (!$ally || $db->countAllianceMembers($ally['id'],false)>=$ally['max']) continue;
                $aid=(int)$ally['id'];
                $db->updateUserField($uid,'alliance',$aid,1);
                $db->updateUserField($uid,'alliance_joined',time(),1);
                $db->removeInvitation($inv['id']);
                $db->createAlliPermissions($uid,$aid,'',0,0,0,0,0,0,0,0);
                $db->procAllyPop($aid);
                $db->insertAlliNotice($aid,"成员 #$uid 接受邀请加入联盟");
                return "加入联盟 {$ally['tag']}：".self::reason($c);
            }
        }
        if (!$contacts || (!$aid && $embassy<3)) return null;
        if ($aid) {
            $ally=$sql->execute_query("SELECT leader,`max` FROM {$p}alidata WHERE id=? FOR UPDATE",[$aid])->fetch_assoc();
            if (!$ally || $ally['leader']!=$uid || $db->countAllianceMembers($aid,false)+count($db->getAliInvitations($aid)) >= $ally['max']) return null;
        }
        $threshold = !$aid && !in_array($actor['role'],['defender','trader'],true) ? 8 : 4;
        foreach ($contacts as $peer=>$c) {
            if ($c['score']<$threshold || $c['attack']) continue;
            $candidate=$sql->execute_query("SELECT u.username FROM {$p}users u JOIN {$p}bot_players b ON b.uid=u.id WHERE u.id=? AND u.access=? AND u.alliance=0 AND b.active=1",[$peer,USER])->fetch_row();
            if (!$candidate) continue;
            if (!$aid) {
                $tag='G'.strtoupper(base_convert((string)$uid,10,36));
                $name='Guild of '.$db->getUserField($uid,'username',0);
                if ($db->aExist($tag,'tag') || $db->aExist($name,'name')) continue;
                $aid=$db->createAlliance($tag,$name,$uid,$GLOBALS['bid18'][$embassy]['attri']);
                $db->updateUserField($uid,'alliance',$aid,1);
                $db->updateUserField($uid,'alliance_joined',0,1);
                $db->createAlliPermissions($uid,$aid,'Alliance founder',1,1,1,1,1,1,1,1);
                $db->procAllyPop($aid);
                $db->insertAlliNotice($aid,"创盟者 #$uid 建立联盟");
                if (defined('NEW_FUNCTIONS_MILESTONES') && NEW_FUNCTIONS_MILESTONES) $db->recordMilestoneIfFirst('first_alliance',$uid,0,$tag.' - '.$name);
                $action="建立联盟 $tag 并邀请";
            } else {
                if ($db->getInvitation2($peer,$aid)) continue;
                $action='邀请';
            }
            $db->sendInvitation($peer,$aid,$uid);
            $db->insertAlliNotice($aid,"已向玩家 #$peer 发出邀请");
            return $action.$candidate[0].'：'.self::reason($c);
        }
        return null;
    }
}
