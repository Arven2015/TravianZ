<?php
if (!defined('ADMIN') || (int)($_SESSION['access'] ?? -1) !== (int)ADMIN) {
    http_response_code(403);
    exit;
}
require_once __DIR__.'/../../GameEngine/BotPopulation.php';
$botDb = $database->dblink;
$roleLabels = ['farmer'=>NPC_ADMIN_FARMER, 'trader'=>NPC_ADMIN_TRADER, 'defender'=>NPC_ADMIN_DEFENDER,
    'raider'=>NPC_ADMIN_RAIDER, 'settler'=>NPC_ADMIN_SETTLER];
$targetLabels = [BotPopulation::HUMAN_VILLAGE=>NPC_ADMIN_HUMAN_VILLAGE, BotPopulation::BOT_VILLAGE=>NPC_ADMIN_BOT_VILLAGE,
    BotPopulation::FREE_OASIS=>NPC_ADMIN_FREE_OASIS, BotPopulation::OWNED_OASIS=>NPC_ADMIN_OWNED_OASIS];
$notice = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    csrf_verify();
    try {
        BotPopulation::save($botDb, $_POST);
        $notice = NPC_ADMIN_SAVED;
    } catch (InvalidArgumentException $e) {
        $notice = $e->getMessage();
    }
}
$settings = BotPopulation::settings($botDb);
$targets = BotPopulation::targets($settings);
$counts = BotPopulation::counts($botDb);
?>
<h2><?= e(NPC_ADMIN_TITLE) ?></h2>
<?php if ($notice): ?><p role="status"><?= e($notice) ?></p><?php endif ?>
<form id="bot-population" method="post" action="?p=botPlayers">
    <?= csrf_field() ?>
    <p><label><?= e(NPC_ADMIN_TARGET) ?> <input name="total" type="number" min="0" max="2147483647" required value="<?= (int)$settings['total'] ?>"></label></p>
    <fieldset><legend><?= e(NPC_ADMIN_INTERVAL) ?></legend>
        <label><?= e(NPC_ADMIN_MIN) ?> <input type="number" name="turn_min" min="60" max="86400" required value="<?= (int)$settings['turn_min'] ?>"></label>
        <label><?= e(NPC_ADMIN_MAX) ?> <input type="number" name="turn_max" min="60" max="86400" required value="<?= (int)$settings['turn_max'] ?>"></label>
        <p><?= e(NPC_ADMIN_INTERVAL_HELP) ?></p>
    </fieldset>
    <fieldset><legend><?= e(NPC_ADMIN_RAIDS) ?></legend>
        <input type="hidden" name="edit_raid_targets" value="1">
        <?php foreach ($targetLabels as $bit => $label): ?>
            <label><input type="checkbox" name="raid_targets[]" value="<?= $bit ?>" <?= ((int)$settings['raid_mask'] & $bit) ? 'checked' : '' ?>><?= $label ?></label>
        <?php endforeach ?>
        <p><?= e(NPC_ADMIN_RAID_HELP) ?></p>
    </fieldset>
    <p><input type="hidden" name="edit_siege" value="1">
        <label><input type="checkbox" name="siege_enabled" value="1" <?= !empty($settings['siege_enabled']) ? 'checked' : '' ?>><?= e(NPC_ADMIN_SIEGE) ?></label></p>
    <table cellpadding="5">
        <thead><tr><th><?= e(NPC_ADMIN_ROLE) ?></th><th><?= e(NPC_ADMIN_SHARE) ?></th><th><?= e(NPC_ADMIN_COUNT) ?></th><th><?= e(NPC_ADMIN_ACTIVE) ?></th></tr></thead>
        <tbody>
        <?php foreach ($roleLabels as $role => $label): ?>
            <tr><th scope="row"><?= $label ?></th><td><input aria-label="<?= e($label . " — " . NPC_ADMIN_SHARE) ?>" name="<?= $role ?>" type="number" min="0" max="100" required value="<?= (int)$settings[$role] ?>"></td>
                <td data-target><?= $targets[$role] ?></td><td><?= $counts[$role] ?></td></tr>
        <?php endforeach ?>
        </tbody>
        <tfoot><tr><th><?= e(NPC_ADMIN_TOTAL) ?></th><td data-percent>100%</td><td data-total><?= (int)$settings['total'] ?></td><td><?= array_sum($counts) ?></td></tr></tfoot>
    </table>
    <p><?= e(NPC_ADMIN_RETIRE) ?></p>
    <button><?= e(NPC_ADMIN_SAVE) ?></button>
</form>
<script>
(() => {
    const form = document.getElementById('bot-population');
    const rows = Array.from(form.querySelectorAll('tbody tr'));
    form.addEventListener('input', () => {
        const total = form.elements.total.valueAsNumber;
        const weights = rows.map(row => row.querySelector('input').valueAsNumber);
        const sum = weights.reduce((a,b) => a+b, 0);
        const min = form.elements.turn_min.valueAsNumber;
        const max = form.elements.turn_max.valueAsNumber;
        form.elements.turn_max.setCustomValidity(min > max ? <?= json_encode(NPC_ADMIN_ORDER, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?> : '');
        const valid = form.checkValidity() && sum === 100;
        form.querySelector('button').disabled = !valid;
        form.querySelector('[data-percent]').textContent = Number.isFinite(sum) ? sum+'%' : '—';
        form.querySelector('[data-total]').textContent = valid ? total : '—';
        const seats = weights.map(w => Math.floor(total*w/100));
        if (valid) {
            const order = weights.map((w,i) => ({i, remainder: total*w%100}))
                .sort((a,b) => b.remainder-a.remainder || a.i-b.i);
            const extra = total-seats.reduce((a,b) => a+b, 0);
            order.slice(0,extra).forEach(({i}) => seats[i]++);
        }
        rows.forEach((row,i) => row.querySelector('[data-target]').textContent = valid ? seats[i] : '—');
    });
})();
</script>


<h3><?= e(NPC_ADMIN_TURNS) ?></h3>
<table cellpadding="4">
<thead><tr><th><?= e(NPC_ADMIN_PLAYER) ?></th><th><?= e(NPC_ADMIN_ROLE) ?></th><th><?= e(NPC_ADMIN_VILLAGE) ?></th><th><?= e(NPC_ADMIN_AGE) ?></th><th><?= e(NPC_ADMIN_NEXT) ?></th><th><?= e(NPC_ADMIN_DECISION) ?></th></tr></thead>
<tbody>
<?php
$p=TB_PREFIX;
$sql="SELECT u.username,b.role,v.name,v.wref,t.decided,t.next_turn,t.decision
      FROM {$p}bot_players b JOIN {$p}users u ON u.id=b.uid JOIN {$p}vdata v ON v.owner=u.id
      LEFT JOIN {$p}bot_turns t ON t.id=(SELECT MAX(s.id) FROM {$p}bot_turns s WHERE s.wid=v.wref AND s.uid=b.uid)
      WHERE b.active=1 ORDER BY u.id,v.wref";
foreach ($botDb->query($sql) as $turn): ?>
<tr><td><?= e($turn['username']) ?></td><td><?= e($roleLabels[$turn['role']]) ?></td>
<td><a href="?p=village&amp;did=<?= (int)$turn['wref'] ?>"><?= e($turn['name']) ?></a></td>
<td><?= $turn['decided'] ? sprintf(NPC_ADMIN_MINUTES, (int)floor(max(0,time()-$turn['decided'])/60)) : '—' ?></td>
<td><?= ($turn['next_turn'] ?? 0)>time() ? sprintf(NPC_ADMIN_IN_MINUTES, (int)ceil(($turn['next_turn']-time())/60)) : NPC_ADMIN_DUE ?></td>
<td><?= e($turn['decision'] ?? NPC_ADMIN_WAIT) ?></td></tr>
<?php endforeach ?>
</tbody></table>

<h3><?= e(NPC_ADMIN_DIPLO) ?></h3>
<?php
$events=$botDb->query("SELECT u.username,t.decision,t.decided FROM {$p}bot_turns t JOIN {$p}users u ON u.id=t.uid
    WHERE t.decided>=UNIX_TIMESTAMP()-604800 AND (t.decision LIKE '%】建立联盟%' OR t.decision LIKE '%】邀请%'
    OR t.decision LIKE '%】加入联盟%' OR t.decision LIKE '%】拒绝联盟邀请%') ORDER BY t.id DESC LIMIT 30");
if (!$events->num_rows): ?>
<p><?= e(NPC_ADMIN_NO_EVENTS) ?></p>
<?php else: ?>
<table cellpadding="4"><thead><tr><th><?= e(NPC_ADMIN_PLAYER) ?></th><th><?= e(NPC_ADMIN_AGE) ?></th><th><?= e(NPC_ADMIN_REASON) ?></th></tr></thead><tbody>
<?php foreach ($events as $event): ?>
<tr><td><?= e($event['username']) ?></td><td><?= sprintf(NPC_ADMIN_MINUTES, (int)floor(max(0,time()-$event['decided'])/60)) ?></td><td><?= e($event['decision']) ?></td></tr>
<?php endforeach ?></tbody></table>
<?php endif ?>
