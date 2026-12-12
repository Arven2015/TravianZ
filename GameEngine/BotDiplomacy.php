<?php
final class BotDiplomacy
{
    private const FOUND_TRUST = 4;
    private const JOIN_TRUST = 2;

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

    // A member can vouch for a candidate, but only the leader issues the invite.
    private static function inviteReferral($db,int $aid,int $leader,array $contacts): ?string
    {
        $p=TB_PREFIX; $sql=$db->dblink;
        $rows=$sql->execute_query("SELECT r.member,r.candidate FROM {$p}bot_referrals r
            JOIN {$p}users m ON m.id=r.member AND m.alliance=r.alliance
            JOIN {$p}bot_players bm ON bm.uid=m.id AND bm.active=1
            JOIN {$p}users u ON u.id=r.candidate AND u.alliance=0
            JOIN {$p}bot_players b ON b.uid=u.id AND b.active=1
            WHERE r.alliance=? AND r.invitation IS NULL AND r.created>=UNIX_TIMESTAMP()-604800 AND u.access=?
            ORDER BY r.created,r.member,r.candidate",[$aid,USER]);
        foreach ($rows as $row) {
            $member=(int)$row['member']; $peer=(int)$row['candidate'];
            if (($contacts[$peer]['attack']??0) || $db->getInvitation2($peer,$aid)) continue;
            $c=self::contacts($sql,$member)[$peer]??null;
            if (!$c || $c['attack'] || $c['score']<self::JOIN_TRUST) continue;
            $db->sendInvitation($peer,$aid,$leader);
            $invite=$sql->insert_id;
            $sql->execute_query("UPDATE {$p}bot_referrals SET invitation=? WHERE alliance=? AND member=? AND candidate=?",
                [$invite,$aid,$member,$peer]);
            $db->insertAlliNotice($aid,"盟主采纳成员 #{$member} 的推荐，邀请玩家 #$peer");
            return "采纳成员 #$member 的推荐并邀请 #$peer";
        }
        return null;
    }

    public static function act($db, array $actor, int $embassy): ?string
    {
        $uid=(int)$actor['id']; $aid=(int)$actor['alliance']; $p=TB_PREFIX; $sql=$db->dblink;
        $contacts=self::contacts($sql,$uid);
        if (!$aid) {
            // Prefer the most trusted inviter. Recheck the actual alliance and
            // capacity under a lock before changing the membership.
            $invites=$sql->execute_query("SELECT i.id,i.sender,i.alliance,m.id sponsor FROM {$p}ali_invite i
                JOIN {$p}users u ON u.id=i.sender AND u.alliance=i.alliance
                LEFT JOIN {$p}bot_referrals r ON r.invitation=i.id AND r.alliance=i.alliance AND r.candidate=i.uid AND r.created>=UNIX_TIMESTAMP()-604800
                LEFT JOIN {$p}users m ON m.id=r.member AND m.alliance=i.alliance WHERE i.uid=? AND i.accept=0 ORDER BY i.id",[$uid])->fetch_all(MYSQLI_ASSOC);
            $trust=fn($inv)=>max($contacts[$inv['sender']]['score']??0,$contacts[$inv['sponsor']]['score']??0);
            usort($invites,fn($a,$b)=>$trust($b)<=>$trust($a));
            foreach ($invites as $inv) {
                $c=$contacts[$inv['sender']]??null;
                $sponsor=$contacts[$inv['sponsor']]??null;
                if (($c['attack']??0) || ($sponsor['attack']??0)) {
                    $c=($c['attack']??0) ? $c : $sponsor;
                    $db->removeInvitation($inv['id']);
                    return '拒绝联盟邀请：'.self::reason($c);
                }
                if (!$embassy || $trust($inv)<self::JOIN_TRUST) continue;
                // Both scores must belong to the same pair. Recheck both
                // directions when the invite is accepted, even for old invites.
                $senderBack=self::contacts($sql,(int)$inv['sender'])[$uid]??null;
                $sponsorBack=$inv['sponsor'] ? (self::contacts($sql,(int)$inv['sponsor'])[$uid]??null) : null;
                if (($senderBack['attack']??0) || ($sponsorBack['attack']??0)) {
                    $db->removeInvitation($inv['id']);
                    return '拒绝联盟邀请：近7天曾攻击邀请人或推荐人';
                }
                $direct=min($c['score']??0,$senderBack['score']??0);
                $referred=min($sponsor['score']??0,$sponsorBack['score']??0);
                if (max($direct,$referred)<self::JOIN_TRUST) continue;
                $via=$referred>$direct;
                if ($via) $c=$sponsor;
                $ally=$sql->execute_query("SELECT id,tag,`max` FROM {$p}alidata WHERE id=? FOR UPDATE",[$inv['alliance']])->fetch_assoc();
                if (!$ally || $db->countAllianceMembers($ally['id'],false)>=$ally['max']) continue;
                $aid=(int)$ally['id'];
                $db->updateUserField($uid,'alliance',$aid,1);
                $db->updateUserField($uid,'alliance_joined',time(),1);
                // Release outstanding invitations from competing alliances.
                $sql->execute_query("DELETE FROM {$p}ali_invite WHERE uid=? AND accept=0",[$uid]);
                $db->createAlliPermissions($uid,$aid,'',0,0,0,0,0,0,0,0);
                $db->procAllyPop($aid);
                $db->insertAlliNotice($aid,"成员 #$uid 接受邀请加入联盟");
                return "加入联盟 {$ally['tag']}：".($via?"信任推荐人 #{$inv['sponsor']}，":"").self::reason($c);
            }
        }
        if (!$aid && (!$contacts || $embassy<3)) return null;
        if ($aid) {
            $ally=$sql->execute_query("SELECT leader,`max` FROM {$p}alidata WHERE id=? FOR UPDATE",[$aid])->fetch_assoc();
            if (!$ally || $db->countAllianceMembers($aid,false)+count($db->getAliInvitations($aid)) >= $ally['max']) return null;
            $isLeader=(int)$ally['leader']===$uid;
            if ($isLeader && ($action=self::inviteReferral($db,$aid,$uid,$contacts))) return $action;
        }
        foreach ($contacts as $peer=>$c) {
            if ($c['score']<($aid ? self::JOIN_TRUST : self::FOUND_TRUST) || $c['attack']) continue;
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
                if (!$isLeader) {
                    $sql->execute_query("INSERT IGNORE INTO {$p}bot_referrals (alliance,member,candidate,created)
                        VALUES (?,?,?,UNIX_TIMESTAMP())",[$aid,$uid,$peer]);
                    if (!$sql->affected_rows) continue;
                    $db->insertAlliNotice($aid,"成员 #$uid 向盟主推荐玩家 #$peer");
                    return "向盟主推荐 #{$peer}：".self::reason($c);
                }
                $action='邀请';
            }
            $db->sendInvitation($peer,$aid,$uid);
            $db->insertAlliNotice($aid,"已向玩家 #$peer 发出邀请");
            return $action.$candidate[0].'：'.self::reason($c);
        }
        return null;
    }
}
