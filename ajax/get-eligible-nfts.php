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

$project_id    = isset($_GET['project_id'])    ? intval($_GET['project_id'])    : 0;
$collection_id = isset($_GET['collection_id']) ? intval($_GET['collection_id']) : 0;
$nfts = getEligibleEnlistNFTs($conn, $realm_id, $project_id, $collection_id);

/*
 * IDS ONLY, FOR AUTO FILL.
 *
 * autoFillBarracks() asks this endpoint for the whole list and never
 * shows it -- it reads the slot costs out of the markup with
 * $('<div>').html(html) to decide who to enlist. Building those <img>
 * tags starts every download anyway, detached or not, so Auto Fill was
 * pulling the full-size art for every eligible NFT a player owns in
 * order to read two numbers off it. On a phone that is the same memory
 * spike that was taking people off the Barracks page entirely.
 */
/* ONE RULE FOR THE SLOT COST, because the ids reply and the card below
   have to agree -- a partner NFT costs two barracks slots and a core one
   costs one, and two copies of that is a number that can drift. */
if (!function_exists('enlist_slot_cost')) {
	function enlist_slot_cost($n) {
		return ($n['project_id'] > 7 && $n['project_id'] != 15) ? 2 : 1;
	}
}

if (!empty($_GET['ids'])) {
	header('Content-Type: application/json');
	$out = array();
	foreach ($nfts as $n) {
		$out[] = array('nft_id' => (int) $n['nft_id'], 'slots' => enlist_slot_cost($n));
	}
	echo json_encode($out);
	$conn->close();
	exit;
}

/*
 * A PAGE AT A TIME, like the Barracks beside it.
 *
 * MEASURED, and it is the reason this is here: each card renders the
 * NFT at 1000x941 inside a 64px box -- 570KB on the wire and 3.8MB of
 * decoded bitmap each. A player with twenty-six of one collection was
 * loading ninety-nine megabytes of pictures into a grid six rows tall,
 * and iOS answers a spike like that by throwing the page away and going
 * back. loading="lazy" cannot save it: at 64px the whole grid sits
 * inside the browser's own lookahead, so every one of them loads.
 *
 * Twelve, because that is two full rows on a phone and three on a
 * desktop, and because the Barracks next door pages at ten.
 */
$per_page    = 12;
$total       = count($nfts);
$total_pages = max(1, (int) ceil($total / $per_page));
$page        = max(1, min($total_pages, intval(isset($_GET['page']) ? $_GET['page'] : 1)));
$nfts_page   = array_slice($nfts, ($page - 1) * $per_page, $per_page);
?>
<div class="soldiers-grid" id="enlist-picker-grid">
<?php foreach ($nfts_page as $n):
    list($img_src, $img_heal) = nft_card_src(getIPFS($n['ipfs'], $n['collection_id'], $n['project_id']));
    $is_partner = (enlist_slot_cost($n) === 2);
?>
<div class="soldier-card enlist-candidate" data-nft-id="<?php echo $n['nft_id']; ?>" data-slots="<?php echo $is_partner ? 2 : 1; ?>" data-project-id="<?php echo $n['project_id']; ?>" data-project-name="<?php echo htmlspecialchars($n['project_name']); ?>" data-collection-id="<?php echo $n['collection_id']; ?>" data-collection-name="<?php echo htmlspecialchars($n['collection_name']); ?>" onclick="toggleEnlistSelect(this)">
    <img class="soldier-nft-img" data-nft-id="<?php echo (int) $n['nft_id']; ?>"<?php if ($img_heal) echo ' data-heal="1"'; ?> width="64" height="64" loading="lazy" decoding="async" src="<?php echo htmlspecialchars($img_src); ?>" onerror="this.src='icons/skull.png'" />
    <div class="soldier-name"><?php echo htmlspecialchars($n['nft_name']); ?></div>
    <?php if ($is_partner): ?><div class="soldier-badge partner-badge">2 slots</div><?php endif; ?>
    <div class="soldier-status"><?php echo htmlspecialchars($n['project_name']); ?></div>
</div>
<?php endforeach; ?>
<?php if (empty($nfts)): ?>
<p style="opacity:0.55;font-size:0.85rem;">No eligible NFTs. All owned NFTs are already enlisted or on missions.</p>
<?php endif; ?>
</div>
<?php if ($total_pages > 1): ?>
<?php /* The same pager the Barracks uses next door, so paging reads the
         same in both dialogs. Selections survive it: the caller
         re-applies them from _enlistSelectedIds after every load. */ ?>
<div style="display:flex;align-items:center;justify-content:center;gap:8px;margin-top:12px;font-size:0.82rem;flex-wrap:wrap;">
    <?php if ($page > 1): ?>
    <button class="small-button" onclick="goEnlistPage(1)">&#171; First</button>
    <button class="small-button" onclick="goEnlistPage(<?php echo $page - 1; ?>)">&#8249; Prev</button>
    <?php endif; ?>
    <span style="opacity:0.6;"><?php echo $page; ?> / <?php echo $total_pages; ?>
        &middot; <?php echo (int) $total; ?> eligible</span>
    <?php if ($page < $total_pages): ?>
    <button class="small-button" onclick="goEnlistPage(<?php echo $page + 1; ?>)">Next &#8250;</button>
    <button class="small-button" onclick="goEnlistPage(<?php echo $total_pages; ?>)">Last &#187;</button>
    <?php endif; ?>
</div>
<?php endif; ?>
<?php $conn->close(); ?>
