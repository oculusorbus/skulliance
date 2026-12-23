<?php
/* nft_thumb(): a 128px copy of the picture for a 64px box. The full
   size is 1000x941 -- 3.8MB of decoded bitmap each, and ten of them in
   one burst is what was taking iPhones off the Barracks page. Falls
   back to the original whenever it cannot make one. */
require_once __DIR__ . '/../lib/nft-thumb.php';

include '../db.php';
include '../skulliance.php';

if (!isset($_SESSION['userData']['user_id'])) exit;
$realm_id = getRealmID($conn);
if (!$realm_id) exit;

$crypt_level  = intval(getRealmLocationLevel($conn, $realm_id, 6));
$res_hours    = getCryptResurrectionHours($conn, $realm_id);
$res_days     = $res_hours / 24;
$crypt_ff     = hasLocationFastForward($conn, $realm_id, 6);
$soldiers     = getCryptSoldiers($conn, $realm_id);
$eligible_count = 0;
foreach ($soldiers as $s) { if ($s['eligible']) $eligible_count++; }
$now = time();
?>
<div class="soldiers-stat-row">
    <div class="soldiers-stat">
        <span class="soldiers-stat-label">Crypt Level</span>
        <span class="soldiers-stat-value"><?php echo $crypt_level; ?></span>
    </div>
    <div class="soldiers-stat">
        <span class="soldiers-stat-label">Resurrection Time<?php if ($crypt_ff): ?> <span style="color:#ffc800;font-size:0.7rem;" title="Fast Forward active">⚡</span><?php endif; ?></span>
        <span class="soldiers-stat-value"><?php echo ($res_days == floor($res_days)) ? intval($res_days) : $res_days; ?> <?php echo $res_days == 1 ? 'Day' : 'Days'; ?></span>
    </div>
    <div class="soldiers-stat">
        <span class="soldiers-stat-label">Dead Soldiers</span>
        <span class="soldiers-stat-value"><?php echo count($soldiers); ?></span>
    </div>
</div>
<?php if ($eligible_count > 0): ?>
<div style="margin-bottom:12px;">
    <button class="button" onclick="resurrectAllSoldiers()">Resurrect All (<?php echo $eligible_count; ?> Ready)</button>
</div>
<?php endif; ?>
<div class="soldiers-grid" id="crypt-soldiers-grid">
<?php foreach ($soldiers as $s):
    list($img_src, $img_heal) = nft_card_src(getIPFS($s['ipfs'], $s['collection_id'], $s['project_id']));
    $ready_at  = strtotime($s['ready_at']);
    $secs_left = $ready_at - $now;
?>
<div class="coffin-wrapper">
<div class="coffin-card <?php echo $s['eligible'] ? 'soldier-ready' : 'soldier-dead'; ?>" data-soldier-id="<?php echo $s['soldier_id']; ?>">
    <img class="soldier-nft-img" data-nft-id="<?php echo (int) $s['nft_id']; ?>"<?php if ($img_heal) echo ' data-heal="1"'; ?> width="64" height="64" loading="lazy" decoding="async" src="<?php echo htmlspecialchars($img_src); ?>" onerror="this.src='icons/skull.png'" style="opacity:<?php echo $s['eligible'] ? '1' : '0.5'; ?>;"/>
    <div class="soldier-name"><?php echo htmlspecialchars($s['nft_name']); ?></div>
    <div class="soldier-status <?php echo $s['eligible'] ? 'status-ready' : 'status-dead'; ?>">
        <?php if ($s['eligible']): ?>
            Ready to Resurrect
        <?php else:
            $d = floor($secs_left / 86400);
            $h = floor(($secs_left % 86400) / 3600);
            echo $d . "d " . $h . "h remaining";
        endif; ?>
    </div>
</div>
</div>
<?php endforeach; ?>
<?php if (empty($soldiers)): ?>
<p style="opacity:0.55;font-size:0.85rem;">The Crypt is empty. No fallen soldiers.</p>
<?php endif; ?>
</div>
<?php $conn->close(); ?>
