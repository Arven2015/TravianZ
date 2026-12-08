<?php
require_once __DIR__.'/BotIdentity.php';

final class BotPopulation
{
    public const HUMAN_VILLAGE = 1;
    public const BOT_VILLAGE = 2;
    public const FREE_OASIS = 4;
    public const OWNED_OASIS = 8;
    public const RAID_TARGETS = [self::HUMAN_VILLAGE=>'真人村庄', self::BOT_VILLAGE=>'假人村庄',
        self::FREE_OASIS=>'无主绿洲', self::OWNED_OASIS=>'已占领绿洲'];

    public const ROLES = ['farmer'=>'种田派', 'trader'=>'商人派', 'defender'=>'防御派', 'raider'=>'掠夺派', 'settler'=>'扩张派'];

    public static function targets(array $settings): array
    {
        $seats = $remainders = [];
        foreach (self::ROLES as $role => $label) {
            $product = (int)$settings['total'] * (int)$settings[$role];
            $seats[$role] = intdiv($product, 100);
            $remainders[$role] = $product % 100;
        }
        arsort($remainders, SORT_NUMERIC);
        foreach (array_slice(array_keys($remainders), 0, $settings['total'] - array_sum($seats)) as $role) {
            $seats[$role]++;
        }
        return $seats;
    }

    public static function settings(mysqli $db): array
    {
        return $db->query('SELECT * FROM '.TB_PREFIX.'bot_settings WHERE id=1')->fetch_assoc();
    }

    public static function save(mysqli $db, array $input): void
    {
        $values = [];
        foreach (array_merge(['total'], array_keys(self::ROLES)) as $key) {
            $v = filter_var($input[$key] ?? null, FILTER_VALIDATE_INT,
                ['options'=>['min_range'=>0,'max_range'=>$key === 'total' ? 2147483647 : 100]]);
            if ($v === false) {
                throw new InvalidArgumentException(defined('NPC_ADMIN_BAD_TOTAL') ? NPC_ADMIN_BAD_TOTAL : 'Enter nonnegative integers and percentages from 0 to 100.');
            }
            $values[$key] = $v;
        }
        if (array_sum($values) - $values['total'] !== 100) {
            throw new InvalidArgumentException(defined('NPC_ADMIN_BAD_SUM') ? NPC_ADMIN_BAD_SUM : 'Role percentages must add up to 100%.');
        }
        $p = TB_PREFIX;
        $db->begin_transaction();
        try {
            $old = $db->query("SELECT turn_min,turn_max FROM {$p}bot_settings WHERE id=1 FOR UPDATE")->fetch_assoc();
            if (isset($input['edit_siege'])) {
                $db->execute_query("UPDATE {$p}bot_settings SET siege_enabled=? WHERE id=1",[(int)(($input['siege_enabled'] ?? '') === '1')]);
            }
            if (isset($input['edit_raid_targets'])) {
                $options=$input['raid_targets'] ?? [];
                if (!is_array($options)) throw new InvalidArgumentException(defined('NPC_ADMIN_BAD_TARGET') ? NPC_ADMIN_BAD_TARGET : 'Invalid raid target option.');
                $mask=0;
                foreach ($options as $option) {
                    $bit=filter_var($option,FILTER_VALIDATE_INT);
                    if (!isset(self::RAID_TARGETS[$bit])) throw new InvalidArgumentException(defined('NPC_ADMIN_BAD_TARGET') ? NPC_ADMIN_BAD_TARGET : 'Invalid raid target option.');
                    $mask |= $bit;
                }
                $db->execute_query("UPDATE {$p}bot_settings SET raid_mask=? WHERE id=1",[$mask]);
            }
            $interval = [];
            foreach (['turn_min','turn_max'] as $key) {
                $interval[$key] = filter_var($input[$key] ?? $old[$key], FILTER_VALIDATE_INT,
                    ['options'=>['min_range'=>60,'max_range'=>86400]]);
                if ($interval[$key] === false) throw new InvalidArgumentException(defined('NPC_ADMIN_BAD_RANGE') ? NPC_ADMIN_BAD_RANGE : 'The interval must be a whole number from 60 to 86400 seconds.');
            }
            if ($interval['turn_min'] > $interval['turn_max']) throw new InvalidArgumentException(defined('NPC_ADMIN_ORDER') ? NPC_ADMIN_ORDER : 'The minimum must not exceed the maximum.');
            $db->execute_query("UPDATE {$p}bot_settings SET total=?,farmer=?,trader=?,defender=?,raider=?,settler=?,turn_min=?,turn_max=?,next_check=0 WHERE id=1",
                [...array_values($values),...array_values($interval)]);
            if ((int)$old['turn_min'] !== $interval['turn_min'] || (int)$old['turn_max'] !== $interval['turn_max']) {
                // Only the latest decision schedules the next one. Base the new
                // delay on that decision, even if the operator saves mid-cycle.
                $db->execute_query("UPDATE {$p}bot_turns t
                    JOIN (SELECT MAX(id) id FROM {$p}bot_turns GROUP BY uid,wid) latest ON latest.id=t.id
                    SET t.next_turn=t.decided+?+FLOOR(RAND()*(? - ? + 1))",
                    [$interval['turn_min'],$interval['turn_max'],$interval['turn_min']]);
            }
            $db->commit();
        } catch (Throwable $e) {
            $db->rollback();
            throw $e;
        }
    }

    public static function counts(mysqli $db): array
    {
        $counts = array_fill_keys(array_keys(self::ROLES), 0);
        $p = TB_PREFIX;
        $result = $db->query("SELECT role,COUNT(*) AS n FROM {$p}bot_players b JOIN {$p}users u ON u.id=b.uid WHERE active=1 GROUP BY role");
        foreach ($result as $row) $counts[$row['role']] = (int)$row['n'];
        return $counts;
    }

    public static function tick($database): void
    {
        $db = $database->dblink;
        $p = TB_PREFIX;
        $due = "SELECT * FROM {$p}bot_settings WHERE id=1 AND next_check<=UNIX_TIMESTAMP()";
        if (!$db->query($due)->num_rows) return;
        $db->begin_transaction();
        try {
            $settings = $db->query($due.' FOR UPDATE')->fetch_assoc();
            if ($settings) {
                $counts = self::counts($db);
                $pending = false;
                foreach (self::targets($settings) as $role => $target) {
                    $delta = $target - $counts[$role];
                    if (!$delta) continue;
                    $pending = true;
                    if ($delta > 0) {
                        $db->execute_query("UPDATE {$p}bot_players b SET active=1 WHERE role=? AND active=0 AND EXISTS (SELECT 1 FROM {$p}users u WHERE u.id=b.uid) ORDER BY uid LIMIT 1", [$role]);
                        if (!$db->affected_rows) self::createPlayer($database, $role);
                    } else {
                        // Keep the account active until existing trips and offers settle.
                        $db->execute_query("UPDATE {$p}bot_players b SET active=0 WHERE role=? AND active=1
                            AND NOT EXISTS (SELECT 1 FROM {$p}vdata v JOIN {$p}movement m ON (m.`from`=v.wref OR m.`to`=v.wref) WHERE v.owner=b.uid AND m.proc=0)
                            AND NOT EXISTS (SELECT 1 FROM {$p}vdata v JOIN {$p}market m ON m.vref=v.wref WHERE v.owner=b.uid AND m.accept=0)
                            ORDER BY uid DESC LIMIT 1", [$role]);
                    }
                }
                $next = $pending ? time()+30 : ($settings['total'] ? time()+300 : null);
                $db->execute_query("UPDATE {$p}bot_settings SET next_check=? WHERE id=1", [$next]);
            }
            $db->commit();
        } catch (Throwable $error) {
            $db->rollback();
            throw $error;
        }
    }

    private static function createPlayer($database, string $role): void
    {
        $db = $database->dblink;
        $p = TB_PREFIX;
        $tribes = BotIdentity::tribes();
        $tribe = $tribes[random_int(0, count($tribes)-1)];
        $name = BotIdentity::name($db, $tribe);
        // Reserve an available ordinary starting tile within the same transaction.
        $start = random_int(1, (2*WORLD_MAX+1)**2);
        $tiles = "SELECT id FROM {$p}wdata WHERE occupied=0 AND fieldtype=3";
        $tile = $db->execute_query($tiles.' AND id>=? ORDER BY id LIMIT 1 FOR UPDATE', [$start])->fetch_row()
             ?? $db->query($tiles.' ORDER BY id LIMIT 1 FOR UPDATE')->fetch_row();
        if (!$tile) throw new RuntimeException('没有可用的起始村庄地块。');
        $uid = $database->register($name, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT),
            'npc-'.bin2hex(random_bytes(12)).'@example.invalid', $tribe, '');
        if (!$uid) throw new RuntimeException('创建假人账号失败。');
        $database->generateVillages([['wid'=>(int)$tile[0], 'type'=>3, 'capital'=>1,
            'pop'=>2, 'name'=>$name.'村', 'natar'=>0]], $uid, $name);
        $db->execute_query("INSERT INTO {$p}bot_players (uid,role) VALUES (?,?)", [$uid,$role]);
    }
}
