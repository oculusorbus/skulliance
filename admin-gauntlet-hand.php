<?php
/*
 * admin-gauntlet-hand.php -- why a player has no hand to deal.
 *
 * WHY: "Your fighters are resting... Why am I seeing this? I have over
 * 1500 nfts staked."
 *
 * The page that said it is not wrong about WHAT it found -- it re-draws
 * with the weekly exclusion lifted and only says "rested" when that
 * finds cards -- but it cannot say which of the four numbers between
 * owning an NFT and being dealt it went to zero. There are four, and
 * only one of them is "you have played everything":
 *
 *   1. NFTs the sweep has recorded against this account at all
 *   2. of those, the ones in a collection the Gauntlet ACCEPTS
 *      (collections.profile = 1 -- a staked NFT in a collection that is
 *      not flagged is invisible to this game, however many you hold)
 *   3. minus the ones already played in an UNREWARDED run
 *   4. and whether the planner can build a hand out of what is left
 *
 * THE EXCLUSION IS NOT A WEEK, WHICH IS THE PART WORTH CHECKING. It is
 * every encounter in a run with reward = 0, and reward is flipped by
 * resetGauntlets() when the weekly payout runs. If a payout is missed
 * the exclusion simply keeps growing, so a player who has played every
 * week since can run out of fighters permanently -- and the page would
 * still say "they are back in 15 hours", which would not be true.
 *
 * So this prints the four numbers and the age of the oldest unrewarded
 * run, which is the one that tells those two stories apart.
 *
 * READ ONLY. It draws nothing, spends nothing and resets nothing.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
require_once __DIR__ . '/avatar-lib.php';
admin_require();

$gh_name = trim((string) ($_GET['u'] ?? ''));
$gh_uid  = 0; $gh_user = null;
if ($gh_name !== '') {
	$r = @$conn->query("SELECT id, username, discord_id, avatar FROM users
	                     WHERE username = '" . $conn->real_escape_string($gh_name) . "' LIMIT 1");
	if ($r && $r->num_rows) { $gh_user = $r->fetch_assoc(); $gh_uid = (int) $gh_user['id']; }
} else {
	$gh_uid = (int) ($_SESSION['userData']['user_id'] ?? 0);
	$r = @$conn->query("SELECT id, username, discord_id, avatar FROM users WHERE id = $gh_uid LIMIT 1");
	if ($r && $r->num_rows) $gh_user = $r->fetch_assoc();
}

/** One scalar, or 0. */
function gh_one($conn, $sql) {
	$r = @$conn->query($sql);
	if (!$r || !$r->num_rows) return 0;
	$row = $r->fetch_row();
	return $row[0] === null ? 0 : $row[0];
}

$gh = array();
if ($gh_uid > 0) {
	$prof = gauntletProfileWhere($conn, 'c');
	$gh['owned'] = (int) gh_one($conn, "SELECT COUNT(*) FROM nfts WHERE user_id = $gh_uid");
	$gh['eligible'] = (int) gh_one($conn,
		"SELECT COUNT(*) FROM nfts n INNER JOIN collections c ON c.id = n.collection_id
		  WHERE n.user_id = $gh_uid $prof");
	$gh['used'] = gauntletGetUsedNFTIds($conn, $gh_uid);
	$gh['usedN'] = count($gh['used']);
	/* How many of the USED ones are still eligible and still held -- the
	   number that actually subtracts. An NFT sold since it was played is
	   in the used list and is not in the inventory either way. */
	$gh['usedLive'] = $gh['usedN'] === 0 ? 0 : (int) gh_one($conn,
		"SELECT COUNT(*) FROM nfts n INNER JOIN collections c ON c.id = n.collection_id
		  WHERE n.user_id = $gh_uid $prof AND n.id IN (" . implode(',', array_map('intval', $gh['used'])) . ")");
	$gh['left'] = max(0, $gh['eligible'] - $gh['usedLive']);
	$gh['hand'] = gauntletPickHandNFTs($conn, $gh_uid, GAUNTLET_HAND_SIZE, $gh['used']);
	$gh['handIgnoring'] = gauntletPickHandNFTs($conn, $gh_uid, GAUNTLET_HAND_SIZE, array());
	$gh['why'] = gauntletWhyNoHand($conn, $gh_uid);

	/* The age of the oldest run still carrying reward = 0. Anything older
	   than a week means a payout has been missed and the exclusion has
	   stopped being weekly. */
	$gh['oldest'] = gh_one($conn,
		"SELECT MIN(created_at) FROM gauntlets WHERE user_id = $gh_uid AND reward = 0");
	$gh['openRuns'] = (int) gh_one($conn,
		"SELECT COUNT(*) FROM gauntlets WHERE user_id = $gh_uid AND reward = 0");
	/* And platform-wide, because a missed payout is not one player's
	   problem -- it is everybody's, and this is the fastest way to see it. */
	$gh['oldestAll'] = gh_one($conn, "SELECT MIN(created_at) FROM gauntlets WHERE reward = 0");
	$gh['openAll']   = (int) gh_one($conn, "SELECT COUNT(*) FROM gauntlets WHERE reward = 0");

	/* What the player holds, by collection, and whether the Gauntlet can
	   see it. This is where "1500 staked" usually goes. */
	$gh['cols'] = array();
	$r = @$conn->query("
		SELECT c.id, c.name, c.profile, COUNT(*) AS n
		  FROM nfts n INNER JOIN collections c ON c.id = n.collection_id
		 WHERE n.user_id = $gh_uid
		 GROUP BY c.id, c.name, c.profile
		 ORDER BY n DESC");
	if ($r) while ($row = $r->fetch_assoc()) $gh['cols'][] = $row;
}

include 'header.php';
admin_chrome('gauntlethand');
?>
<?php include 'admin-css.php'; ?>
<style>
.gh-heads{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 16px}
.gh-heads>div{flex:1 1 150px;padding:12px 14px;background:#07111d;
  border:1px solid rgba(0,200,160,.18)}
.gh-heads>div.bad{border-color:rgba(255,92,92,.5)}
.gh-heads span{display:block;font-size:.64rem;letter-spacing:.12em;
  text-transform:uppercase;color:#7e97aa}
.gh-heads b{display:block;margin:4px 0 2px;font-size:1.5rem;line-height:1;
  color:#00c8a0;font-variant-numeric:tabular-nums}
.gh-heads>div.bad b{color:#ff5c5c}
.gh-heads i{font-style:normal;font-size:.74rem;color:#7e97aa}
.adm-table td{font-variant-numeric:tabular-nums}
.gh-no{color:#ff5c5c}.gh-yes{color:#00c8a0}
</style>

<h1 class="adm-h1">GAUNTLET - WHY NO HAND</h1>
<p class="adm-note">
  Every number between owning an NFT and being dealt it. Read only.
  &middot; <a href="gauntlets.php">the game</a>
</p>

<div class="adm-card">
  <form method="get" style="margin:0">
    <label class="adm-note" style="display:block;margin:0 0 6px">Player (blank for you)</label>
    <input class="adm-input" type="text" name="u" value="<?php echo htmlspecialchars($gh_name); ?>"
           placeholder="username" style="font:inherit;padding:8px 10px;min-width:16rem">
    <button class="adm-btn" type="submit">Look</button>
  </form>
</div>

<?php if ($gh_uid <= 0): ?>
  <div class="adm-card"><p class="adm-note"><b class="warn">No such player.</b></p></div>
<?php else: ?>

<div class="gh-heads">
  <div><span>NFTs held</span><b><?php echo number_format($gh['owned']); ?></b>
       <i>on this account</i></div>
  <div class="<?php echo $gh['eligible'] ? '' : 'bad'; ?>">
    <span>The Gauntlet accepts</span><b><?php echo number_format($gh['eligible']); ?></b>
    <i>collections flagged profile</i></div>
  <div><span>Already played</span><b><?php echo number_format($gh['usedLive']); ?></b>
       <i>of those, in open runs</i></div>
  <div class="<?php echo $gh['left'] ? '' : 'bad'; ?>">
    <span>Left to deal</span><b><?php echo number_format($gh['left']); ?></b></div>
  <div class="<?php echo count($gh['hand']) ? '' : 'bad'; ?>">
    <span>Hand it can draw</span><b><?php echo count($gh['hand']); ?></b>
    <i>of <?php echo (int) GAUNTLET_HAND_SIZE; ?></i></div>
</div>

<div class="adm-card">
  <h4>What the page would say, and whether it is true</h4>
  <p class="adm-note">
    gauntletWhyNoHand() answers
    <b><?php echo htmlspecialchars((string) $gh['why']['reason']); ?></b>.
    Ignoring the weekly exclusion it can draw
    <b><?php echo count($gh['handIgnoring']); ?></b> cards; applying it,
    <b><?php echo count($gh['hand']); ?></b>.
  </p>
  <?php
  $gh_stale = $gh['oldest'] && (time() - strtotime((string) $gh['oldest'])) > 8 * 86400;
  ?>
  <p class="adm-note">
    Oldest unrewarded run on this account:
    <b class="<?php echo $gh_stale ? 'warn' : 'ok-dot'; ?>"><?php
      echo $gh['oldest'] ? htmlspecialchars((string) $gh['oldest']) : 'none'; ?></b>
    across <b><?php echo number_format($gh['openRuns']); ?></b> open runs.
    Platform-wide the oldest is
    <b><?php echo $gh['oldestAll'] ? htmlspecialchars((string) $gh['oldestAll']) : 'none'; ?></b>
    across <b><?php echo number_format($gh['openAll']); ?></b>.
  </p>
  <?php if ($gh_stale): ?>
    <p class="adm-note"><b class="warn">THE EXCLUSION HAS STOPPED BEING WEEKLY.</b>
      An unrewarded run older than eight days means resetGauntlets() has not flipped
      it, so every NFT played since then is still excluded and will stay excluded.
      The countdown on the game page is telling the player they come back on
      Thursday, which is not true until that payout actually runs.</p>
  <?php endif; ?>
</div>

<div class="adm-card">
  <h4>What they hold, and what the Gauntlet can see</h4>
  <p class="adm-note">
    A staked NFT in a collection that is not flagged <b>profile</b> is invisible to
    this game however many of them there are. This is usually where a big number
    turns into a small one.
  </p>
  <div class="adm-tablewrap">
  <table class="adm-table">
    <tr><th>Collection</th><th>Held</th><th>Eligible</th></tr>
    <?php foreach ($gh['cols'] as $c): ?>
      <tr>
        <td><?php echo htmlspecialchars((string) $c['name']); ?></td>
        <td><?php echo number_format((int) $c['n']); ?></td>
        <td class="<?php echo $c['profile'] ? 'gh-yes' : 'gh-no'; ?>">
          <?php echo $c['profile'] ? 'yes' : 'no'; ?></td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$gh['cols']): ?><tr><td colspan="3">Nothing held.</td></tr><?php endif; ?>
  </table>
  </div>
</div>
<?php endif; ?>
</html>
