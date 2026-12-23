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

$info          = getArmoryInfo($conn, $realm_id);
$armory_level  = $info['armory_level'];
$drops         = $info['drops_per_night'];
$soldiers      = $info['soldiers'];
$inventory     = $info['inventory'];
$logs          = getUnclaimedRealmLogs($conn, $realm_id, array('weapon', 'armor'));
$claim_types   = array('weapon', 'armor');

$per_page       = 10;
$total_soldiers = count($soldiers);
$total_pages    = max(1, ceil($total_soldiers / $per_page));
$page           = max(1, min($total_pages, intval($_GET['page'] ?? 1)));
$soldiers_page  = array_slice($soldiers, ($page - 1) * $per_page, $per_page);
?>
<div class="soldiers-stat-row">
    <div class="soldiers-stat">
        <span class="soldiers-stat-label">Armory Level</span>
        <span class="soldiers-stat-value"><?php echo $armory_level; ?></span>
    </div>
    <div class="soldiers-stat">
        <span class="soldiers-stat-label">Gear Drops / Day</span>
        <span class="soldiers-stat-value"><?php echo $armory_level == 1 ? '1' : '1–' . $drops; ?></span>
    </div>
    <div class="soldiers-stat">
        <span class="soldiers-stat-label">Armed Soldiers</span>
        <span class="soldiers-stat-value">
            <?php
            $armed = 0;
            foreach ($soldiers as $s) { if ($s['weapon_id'] || $s['armor_id']) $armed++; }
            echo $armed . ' / ' . count($soldiers);
            ?>
        </span>
    </div>
</div>
<p style="font-size:0.82rem;opacity:0.6;margin-top:12px;">
    The Armory generates <strong><?php echo $armory_level == 1 ? '1 gear drop' : '1–' . $drops . ' gear drops'; ?> per day</strong> (random), distributed nightly
    into your inventory. Equip gear to your soldiers from the inventory below.
</p>

<?php include 'realm-log-panel.php'; ?>

<?php
$weapons = array_filter($inventory, fn($i) => $i['type'] === 'weapon');
$armors  = array_filter($inventory, fn($i) => $i['type'] === 'armor');
usort($weapons, fn($a,$b) => $b['weapon_level'] - $a['weapon_level']);
usort($armors,  fn($a,$b) => $b['armor_level']  - $a['armor_level']);
?>
<?php if (!empty($inventory)): ?>
<div style="margin-top:14px;display:flex;align-items:center;justify-content:space-between;">
    <strong style="font-size:0.85rem;">Gear Inventory</strong>
    <?php if (!empty($soldiers)): ?>
    <button class="small-button" onclick="autoEquipGear()">Auto-Equip All</button>
    <?php endif; ?>
</div>
<div class="gear-inventory-row" style="margin-top:8px;display:flex;gap:12px;">
    <?php foreach (array('Weapons' => $weapons, 'Armor' => $armors) as $label => $group): ?>
    <?php if (!empty($group)): ?>
    <div style="flex:1;min-width:0;">
        <div style="font-size:0.72rem;opacity:0.5;text-transform:uppercase;letter-spacing:0.04em;margin-bottom:5px;"><?php echo $label; ?></div>
        <div style="display:flex;flex-direction:column;gap:5px;">
        <?php foreach ($group as $item):
            $name      = $label === 'Weapons' ? $item['weapon_name'] : $item['armor_name'];
            $level     = $label === 'Weapons' ? $item['weapon_level'] : $item['armor_level'];
            $icon_file = strtolower(str_replace(' ', '-', $name)) . '.png';
        ?>
        <div style="display:flex;align-items:center;gap:7px;font-size:0.8rem;background:rgba(255,255,255,0.04);border-radius:6px;padding:5px 8px;">
            <img class="icon" src="icons/<?php echo $icon_file; ?>" onerror="this.src='icons/skull.png'" style="width:20px;height:20px;" />
            <span style="flex:1;">Lv<?php echo $level; ?> <?php echo htmlspecialchars($name); ?></span>
            <span style="opacity:0.5;">×<?php echo $item['quantity']; ?></span>
        </div>
        <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
    <?php endforeach; ?>
</div>
<?php else: ?>
<p style="opacity:0.55;font-size:0.85rem;margin-top:12px;">No gear in inventory. Claim nightly drops to receive weapons and armor.</p>
<?php endif; ?>

<?php if (!empty($soldiers)): ?>
<div style="margin-top:14px;">
    <strong style="font-size:0.85rem;">Soldier Loadout</strong>
    <div id="armory-soldiers-grid" class="soldiers-grid" style="margin-top:8px;">
    <?php foreach ($soldiers_page as $s):
        list($img_src, $img_heal) = nft_card_src(getIPFS($s['ipfs'], $s['collection_id'], $s['project_id']));
        $loc_map       = array(1=>'Active Duty', 2=>'Tower', 3=>'On Raid');
        $loc_label     = $loc_map[intval($s['location'])] ?? 'Active Duty';
        $loc_class_map = array(1=>'status-ready', 2=>'status-deployed', 3=>'status-deployed');
        $status_class  = $loc_class_map[intval($s['location'])] ?? '';
    ?>
    <div class="soldier-card">
        <img class="soldier-nft-img" data-nft-id="<?php echo (int) $s['nft_id']; ?>"<?php if ($img_heal) echo ' data-heal="1"'; ?> width="64" height="64" loading="lazy" decoding="async" src="<?php echo htmlspecialchars($img_src); ?>" onerror="this.src='icons/skull.png'" />
        <div class="soldier-name"><?php echo htmlspecialchars($s['nft_name']); ?></div>
        <div class="soldier-status <?php echo $status_class; ?>"><?php echo $loc_label; ?></div>
        <div class="soldier-gear-row" style="margin-top:4px;width:100%;">
            <?php if ($s['weapon_id']): ?>
            <div class="soldier-gear-slot">
                <span class="gear-label"><?php echo htmlspecialchars($s['weapon_name']); ?></span>
                <img class="icon" src="icons/<?php echo strtolower(str_replace(' ', '-', $s['weapon_name'])); ?>.png" onerror="this.src='icons/skull.png'" style="width:20px;height:20px;" />
                <span class="gear-label">Lv<?php echo $s['weapon_level']; ?></span>
            </div>
            <?php else: ?><div class="gear-empty">No Weapon</div><?php endif; ?>
            <?php if ($s['armor_id']): ?>
            <div class="soldier-gear-slot">
                <span class="gear-label"><?php echo htmlspecialchars($s['armor_name']); ?></span>
                <img class="icon" src="icons/<?php echo strtolower(str_replace(' ', '-', $s['armor_name'])); ?>.png" onerror="this.src='icons/skull.png'" style="width:20px;height:20px;" />
                <span class="gear-label">Lv<?php echo $s['armor_level']; ?></span>
            </div>
            <?php else: ?><div class="gear-empty">No Armor</div><?php endif; ?>
        </div>
    </div>
    <?php endforeach; ?>
    </div>
    <?php if ($total_pages > 1): ?>
    <div style="display:flex;align-items:center;justify-content:center;gap:8px;margin-top:12px;font-size:0.82rem;">
        <?php if ($page > 1): ?>
        <button class="small-button" onclick="goArmoryPage(1)">&#171; First</button>
        <button class="small-button" onclick="goArmoryPage(<?php echo $page - 1; ?>)">&#8249; Prev</button>
        <?php else: ?>
        <button class="small-button" disabled style="opacity:0.3;">&#171; First</button>
        <button class="small-button" disabled style="opacity:0.3;">&#8249; Prev</button>
        <?php endif; ?>
        <span style="opacity:0.6;"><?php echo $page; ?> / <?php echo $total_pages; ?></span>
        <?php if ($page < $total_pages): ?>
        <button class="small-button" onclick="goArmoryPage(<?php echo $page + 1; ?>)">Next &#8250;</button>
        <button class="small-button" onclick="goArmoryPage(<?php echo $total_pages; ?>)">Last &#187;</button>
        <?php else: ?>
        <button class="small-button" disabled style="opacity:0.3;">Next &#8250;</button>
        <button class="small-button" disabled style="opacity:0.3;">Last &#187;</button>
        <?php endif; ?>
    </div>
    <?php endif; ?>
</div>
<?php else: ?>
<p style="opacity:0.55;font-size:0.85rem;margin-top:12px;">No soldiers in Barracks yet. Enlist soldiers to receive gear drops.</p>
<?php endif; ?>

<div style="margin-top:14px;">
    <strong style="font-size:0.85rem;">Gear Drop Rates (Level <?php echo $armory_level; ?>)</strong>
    <p style="font-size:0.78rem;opacity:0.55;margin:6px 0 0;">Each night, your armory rolls <strong><?php echo $drops == 1 ? '1 drop' : '1–' . $drops . ' drops'; ?></strong> at random, then each drop rolls its tier from the table below. Low roll nights are normal.</p>
    <?php
    $tier_odds = array(
        1 => array(1=>55, 2=>30, 3=>15),
        2 => array(1=>55, 2=>30, 3=>15),
        3 => array(1=>35, 2=>30, 3=>20, 4=>10, 5=>5),
        4 => array(1=>35, 2=>30, 3=>20, 4=>10, 5=>5),
        5 => array(1=>15, 2=>18, 3=>20, 4=>18, 5=>15, 6=>8, 7=>5, 8=>1),
        6 => array(1=>15, 2=>18, 3=>20, 4=>18, 5=>15, 6=>8, 7=>5, 8=>1),
        7 => array(1=>8, 2=>10, 3=>14, 4=>16, 5=>18, 6=>16, 7=>10, 8=>5, 9=>2, 10=>1),
        8 => array(1=>8, 2=>10, 3=>14, 4=>16, 5=>18, 6=>16, 7=>10, 8=>5, 9=>2, 10=>1),
    );
    $odds = ($armory_level >= 9)
        ? array(1=>5, 2=>8, 3=>12, 4=>15, 5=>20, 6=>18, 7=>12, 8=>6, 9=>3, 10=>1)
        : ($tier_odds[min(8, $armory_level)] ?? array(1=>100));
    ?>
    <div style="margin-top:8px;display:flex;flex-direction:column;gap:4px;">
        <?php foreach ($odds as $tier => $pct): ?>
        <div style="display:flex;align-items:center;gap:8px;font-size:0.8rem;">
            <span style="width:52px;opacity:0.55;">Tier <?php echo $tier; ?></span>
            <div style="flex:1;height:6px;background:rgba(255,255,255,0.08);border-radius:3px;overflow:hidden;">
                <div style="height:100%;width:<?php echo $pct; ?>%;background:<?php echo $tier >= 9 ? '#ff9944' : ($tier >= 7 ? '#00c8a0' : 'rgba(255,255,255,0.3)'); ?>;border-radius:3px;"></div>
            </div>
            <span style="width:32px;text-align:right;opacity:0.7;"><?php echo $pct; ?>%</span>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php $conn->close(); ?>
