<?php
/**
 * admin-nft-refresh.php -- re-read a collection's metadata after a reveal.
 *
 * WHY THIS IS A PAGE AND NOT A SCRIPT. The owner reads this panel from a
 * phone as often as not, and a reveal is the kind of thing that happens
 * while nobody is at a terminal.
 *
 * WHAT IS BROKEN WITHOUT IT. processNFT() writes nfts.name and nfts.ipfs
 * exactly once, at createNFT(), and the only repair in the platform triggers
 * on an EMPTY image. So every row created while a collection was still
 * pre-reveal keeps the placeholder name and the placeholder picture
 * permanently -- confidently wrong, which no "missing image" check can see.
 *
 * PERPs is the case that prompted it. On the day it sold out, all 6,000
 * tokens returned the same tokenURI, whose document is
 * {"name":"PERPs","image":"ipfs://bafybei...fuzu"}: one grey square and a
 * name with no token number in it, for every holder.
 *
 * RESUMABLE BY ID, not by a timestamp column. The sweep carries the last row
 * id it touched and asks for `id > that`, so every press advances whether
 * the token read or not -- a cursor on metadata_at would hand the same
 * unreadable token back forever and the rest of the collection would never
 * be reached. 6,000 tokens is one document fetch each once a collection is
 * revealed, which is not a web request, so the page does a batch per press
 * and offers to keep pressing.
 *
 * ONLY THE CHAINS WHOSE METADATA CAN MOVE. Cardano CIP-25 lives in the mint
 * transaction and an XRPL NFToken's URI is fixed at mint, so a refresh there
 * would spend the public gateways writing back what is already stored.
 * nft_refresh_supported() is the one place that says which.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php
require_once __DIR__ . '/lib/nft-refresh-lib.php';

$MSG = array('ok' => array(), 'err' => array());

/* Only the collections a refresh can do anything for. */
$CHAINS = adm_chains($conn);
$cols   = array();
$ids    = nft_refresh_chains();
if ($ids) {
	$r = @$conn->query("SELECT c.id, c.name, c.policy, c.blockchain_id, p.name AS project_name,
	                           COUNT(n.id) AS held
	                      FROM collections c
	                      LEFT JOIN projects p ON p.id = c.project_id
	                      LEFT JOIN nfts n ON n.collection_id = c.id
	                     WHERE c.blockchain_id IN (" . implode(',', array_map('intval', $ids)) . ")
	                     GROUP BY c.id ORDER BY c.blockchain_id, c.name");
	while ($r instanceof mysqli_result && ($row = $r->fetch_assoc())) $cols[(int)$row['id']] = $row;
}

$cid   = (int)($_REQUEST['collection'] ?? 0);
$after = (int)($_REQUEST['after'] ?? 0);
$done  = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $cid > 0) {
	if (!adminIsSuper()) { http_response_code(403); exit; }
	if (!isset($cols[$cid])) {
		$MSG['err'][] = 'That collection is not on a chain whose metadata can change.';
	} else {
		$col = $cols[$cid];
		set_time_limit(0);
		/* The next slice, by id. LIMIT is the batch, not the collection. */
		$batch = array();
		$q = @$conn->query("SELECT id, asset_id FROM nfts
		                     WHERE collection_id = $cid AND id > $after
		                     ORDER BY id ASC LIMIT " . (int)NFT_REFRESH_BATCH);
		while ($q instanceof mysqli_result && ($row = $q->fetch_assoc())) $batch[] = $row;

		if (!$batch) {
			$done = array('finished' => true, 'read' => 0, 'changed' => 0, 'same' => 0,
			              'failed' => 0, 'last' => $after);
			$MSG['ok'][] = 'Nothing left to read. The sweep is finished.';
		} else {
			$assets = array(); $last = $after;
			foreach ($batch as $row) {
				$last = (int)$row['id'];
				$aid  = (string)$row['asset_id'];
				if (strpos($aid, ':') === false) continue;   // not an EVM asset id
				$assets[$aid] = (int)substr($aid, strpos($aid, ':') + 1);
			}
			$res = nft_refresh_evm($conn, (int)$col['blockchain_id'], $col['policy'], $assets,
				/* The budget is the page's, not the chain's: a slice that runs
				   long is better cut short than left to the gateway timeout,
				   because the cursor means the rest is one more press away. */
				array('deadline' => time() + 100));
			$done = array('finished' => false,
			              'read'    => (int)$res['read'],
			              'changed' => (int)$res['changed'],
			              'same'    => (int)$res['same'],
			              'failed'  => count($res['failed']),
			              'last'    => $last);
			if (empty($res['ok']))
				$MSG['err'][] = 'No node answered for that chain, so nothing was read.';
			else
				$MSG['ok'][] = sprintf('Read %d, updated %d, already current %d, unreadable %d.',
					$done['read'], $done['changed'], $done['same'], $done['failed']);
			$after = $last;
		}
	}
}

/* How much is left, for the bar. */
$total = 0; $left = 0;
if ($cid > 0 && isset($cols[$cid])) {
	$t = @$conn->query("SELECT COUNT(*) AS n FROM nfts WHERE collection_id = $cid");
	if ($t instanceof mysqli_result && ($row = $t->fetch_assoc())) $total = (int)$row['n'];
	$t = @$conn->query("SELECT COUNT(*) AS n FROM nfts WHERE collection_id = $cid AND id > $after");
	if ($t instanceof mysqli_result && ($row = $t->fetch_assoc())) $left = (int)$row['n'];
}

include 'header.php';
admin_chrome('nftrefresh');
?>
<h1>Refresh Artwork</h1>

<?php foreach ($MSG['err'] as $m): ?><div class="flash error"><?php echo htmlspecialchars($m); ?></div><?php endforeach; ?>
<?php foreach ($MSG['ok']  as $m): ?><div class="flash"><?php echo htmlspecialchars($m); ?></div><?php endforeach; ?>

<p class="adm-note">Re-reads each token's metadata from the chain and rewrites the
name and picture we stored from it. Run it after a collection reveals: an NFT
first verified while the collection was still showing placeholder art keeps that
placeholder forever otherwise, because the name and the image are written once
when the row is created.</p>
<p class="adm-note">There is no image cache to clear afterwards. Thumbnails and
saved originals are keyed on the stored image id, so a changed picture simply has
no cache entry yet.</p>

<?php if (!$cols): ?>
  <p class="adm-note">No collections are registered on a chain whose metadata can
  change. Cardano and XRPL metadata is fixed when the NFT is minted, so there is
  nothing to re-read there.</p>
<?php else: ?>

<form method="get" action="admin-nft-refresh.php" class="adm-pick">
  <label for="collection">Collection</label>
  <select name="collection" id="collection" onchange="this.form.submit()">
    <option value="0">&mdash; pick a collection &mdash;</option>
    <?php foreach ($cols as $k => $c): ?>
      <option value="<?php echo $k; ?>" <?php echo $k === $cid ? 'selected' : ''; ?>>
        <?php echo htmlspecialchars($c['name']); ?>
        (<?php echo htmlspecialchars($CHAINS[(int)$c['blockchain_id']] ?? $c['blockchain_id']); ?>,
        <?php echo (int)$c['held']; ?> rows)
      </option>
    <?php endforeach; ?>
  </select>
  <noscript><button type="submit">Open</button></noscript>
</form>

<?php if ($cid > 0 && isset($cols[$cid])):
	$c = $cols[$cid]; ?>
  <div class="adm-card">
    <h2><?php echo htmlspecialchars($c['name']); ?></h2>
    <p class="adm-note">
      <?php echo htmlspecialchars($CHAINS[(int)$c['blockchain_id']] ?? ''); ?> &middot;
      <code><?php echo htmlspecialchars($c['policy']); ?></code>
    </p>
    <p><strong><?php echo $total - $left; ?></strong> of <strong><?php echo $total; ?></strong>
       rows read this sweep<?php if ($left): ?>, <strong><?php echo $left; ?></strong> to go<?php endif; ?>.</p>

    <form method="post" action="admin-nft-refresh.php" id="sweep">
      <input type="hidden" name="collection" value="<?php echo $cid; ?>">
      <input type="hidden" name="after" value="<?php echo $after; ?>">
      <button type="submit" <?php echo $left ? '' : 'disabled'; ?>>
        <?php echo $after ? 'Read the next' : 'Start - read the first'; ?>
        <?php echo (int)NFT_REFRESH_BATCH; ?>
      </button>
    </form>
    <?php if ($after): ?>
      <p class="adm-note"><a href="admin-nft-refresh.php?collection=<?php echo $cid; ?>">Start
      this collection again from the beginning</a></p>
    <?php endif; ?>

    <?php /* KEEP PRESSING, so 6,000 tokens is one decision rather than fifty.
             Plain JS on the form that is already there, so the page works
             identically with scripting off -- the owner presses the button
             fifty times instead, which is slower and not broken. */ ?>
    <?php if ($left): ?>
    <p class="adm-note">
      <label><input type="checkbox" id="sweep-auto"> Keep going until it is done</label>
      <span id="sweep-say"></span>
    </p>
    <script>
    (function () {
      var box = document.getElementById('sweep-auto');
      var say = document.getElementById('sweep-say');
      if (!box) return;
      /* Survives the reloads this does: each batch is a real POST, so the
         only way to stay switched on is to remember it. sessionStorage, not
         a URL flag, so a shared link cannot start a sweep. */
      try { if (sessionStorage.getItem('sweepAuto') === '1' + <?php echo $cid; ?>) box.checked = true; } catch (e) {}
      box.addEventListener('change', function () {
        try {
          if (box.checked) sessionStorage.setItem('sweepAuto', '1' + <?php echo $cid; ?>);
          else sessionStorage.removeItem('sweepAuto');
        } catch (e) {}
        if (box.checked) go();
      });
      function go() {
        if (say) say.textContent = ' — next batch in a moment…';
        /* A beat between batches: these are public gateways and a tight
           loop is how a sweep turns into a rate limit. */
        setTimeout(function () { document.getElementById('sweep').submit(); }, 1500);
      }
      if (box.checked) go();
    })();
    </script>
    <?php endif; ?>
  </div>
<?php endif; ?>
<?php endif; ?>

</div></div>
<?php include 'admin-css.php'; ?>
