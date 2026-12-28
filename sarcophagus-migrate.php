<?php
/**
 * sarcophagus-migrate.php -- creates the table Sarcophagus scores live in.
 *
 * WHY A PAGE AND NOT A CLI SCRIPT. The platform's other migrations are CLI
 * (dhc-trait-migrate.php and friends) because they are one-off data repairs
 * run by someone with a shell. This one is a single CREATE TABLE IF NOT
 * EXISTS that the owner needs to be able to run from a phone at four in the
 * morning, so it is a page he can open.
 *
 * SAFE TO VISIT REPEATEDLY. Everything here is IF NOT EXISTS, nothing is
 * dropped, nothing is written to any existing row, and the page reports what
 * it found rather than assuming. Admin only -- the same gate the tile
 * foundry uses.
 *
 * The schema is also written out in db.php above sarcophagusFinalizeRun(),
 * which is where someone will look for it.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();

$page_title_override = 'Sarcophagus migration';
include 'header.php';

$sm_steps = array();

/* ------------------------------------------------------------------ *
 * ?purge=1 -- removes THIS admin's own rows from the last two hours.
 *
 * Verifying the save path end to end means writing a real row, and a
 * fabricated score sitting on a board on its launch day is worse than
 * not verifying at all. So the check has a way to clean up after
 * itself, and it is scoped three ways: the signed-in admin's own
 * user_id, the last two hours, and nothing else. It cannot reach
 * another player's game or yesterday's.
 *
 * It does NOT refund the CARBON those rows paid. A thousand points is
 * not worth a second write path into the ledger, and the credit is
 * honest anyway -- the game really was finished, by whoever was
 * testing it.
 * ------------------------------------------------------------------ */
if (isset($_GET['purge'])) {
	$sm_uid = (int) $_SESSION['userData']['user_id'];
	if ($sm_uid > 0 && $conn->query("DELETE FROM sarcophagus_runs WHERE user_id = $sm_uid AND created_at >= (NOW() - INTERVAL 2 HOUR)")) {
		$sm_steps[] = array(true, 'purged ' . (int) $conn->affected_rows . ' of your own rows from the last two hours');
	} else {
		$sm_steps[] = array(false, 'purge failed: ' . htmlspecialchars($conn->error));
	}
}

/* ------------------------------------------------------------------ *
 * The table.
 * ------------------------------------------------------------------ */
$sm_create = "
CREATE TABLE IF NOT EXISTS sarcophagus_runs (
  id            INT AUTO_INCREMENT PRIMARY KEY,
  user_id       INT NOT NULL,
  score         BIGINT NOT NULL,
  best_floor    TINYINT NOT NULL DEFAULT 0,
  skulls        INT NOT NULL DEFAULT 0,
  raids         INT NOT NULL DEFAULT 0,
  wardens       INT NOT NULL DEFAULT 0,
  secs          INT NOT NULL DEFAULT 0,
  carbon_earned INT NOT NULL DEFAULT 0,
  reward        TINYINT NOT NULL DEFAULT 0,
  created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  INDEX (user_id),
  INDEX (reward),
  INDEX (score)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";

$sm_existed = false;
$r = $conn->query("SHOW TABLES LIKE 'sarcophagus_runs'");
if ($r && $r->num_rows > 0) $sm_existed = true;

if ($conn->query($sm_create) === TRUE) {
	$sm_steps[] = array(true, $sm_existed
		? 'sarcophagus_runs already existed -- left exactly as it was'
		: 'sarcophagus_runs created');
} else {
	$sm_steps[] = array(false, 'CREATE TABLE failed: ' . htmlspecialchars($conn->error));
}

/* ------------------------------------------------------------------ *
 * What is actually there now. Reported rather than assumed, because a
 * migration that only says "done" is a migration you have to go and
 * check by hand anyway.
 * ------------------------------------------------------------------ */
$sm_cols = array();
$r = $conn->query("SHOW COLUMNS FROM sarcophagus_runs");
if ($r) { while ($row = $r->fetch_assoc()) $sm_cols[$row['Field']] = $row['Type']; }

$sm_want = array('id','user_id','score','best_floor','skulls','raids','wardens','secs','carbon_earned','reward','created_at');
$sm_missing = array_values(array_diff($sm_want, array_keys($sm_cols)));

/* An older install could have the table without the stat columns. Add
   any that are missing rather than making the owner work out which. */
foreach ($sm_missing as $col) {
	$type = array(
		'best_floor' => 'TINYINT NOT NULL DEFAULT 0',
		'skulls'     => 'INT NOT NULL DEFAULT 0',
		'raids'      => 'INT NOT NULL DEFAULT 0',
		'wardens'    => 'INT NOT NULL DEFAULT 0',
		'secs'       => 'INT NOT NULL DEFAULT 0',
	);
	if (!isset($type[$col])) continue;   /* never invent a key column */
	if ($conn->query("ALTER TABLE sarcophagus_runs ADD COLUMN $col " . $type[$col]) === TRUE) {
		$sm_steps[] = array(true, "added missing column `$col`");
	} else {
		$sm_steps[] = array(false, "could not add `$col`: " . htmlspecialchars($conn->error));
	}
}

$r = $conn->query("SHOW COLUMNS FROM sarcophagus_runs");
$sm_cols = array();
if ($r) { while ($row = $r->fetch_assoc()) $sm_cols[$row['Field']] = $row['Type']; }

$sm_rows = 0;
$r = $conn->query("SELECT COUNT(*) AS c FROM sarcophagus_runs");
if ($r && ($row = $r->fetch_assoc())) $sm_rows = (int) $row['c'];

$sm_ok = true;
foreach ($sm_steps as $st) if (!$st[0]) $sm_ok = false;
foreach ($sm_want as $w) if (!isset($sm_cols[$w])) $sm_ok = false;
?>
<div class="row">
	<div class="main">
		<h1>Sarcophagus migration</h1>

		<p style="font-size:1.1rem;">
			<?php if ($sm_ok): ?>
				✅ <strong>sarcophagus_runs is ready.</strong>
				<?php echo number_format($sm_rows); ?> row<?php echo $sm_rows === 1 ? '' : 's'; ?> so far.
			<?php else: ?>
				⚠️ <strong>Something is not right</strong> — see below.
			<?php endif; ?>
		</p>

		<h3>What this run did</h3>
		<ul>
			<?php foreach ($sm_steps as $st): ?>
				<li><?php echo $st[0] ? '✅' : '❌'; ?> <?php echo $st[1]; ?></li>
			<?php endforeach; ?>
		</ul>

		<h3>Columns</h3>
		<ul>
			<?php foreach ($sm_want as $w): ?>
				<li><?php echo isset($sm_cols[$w]) ? '✅' : '❌'; ?>
					<code><?php echo htmlspecialchars($w); ?></code>
					<?php if (isset($sm_cols[$w])): ?>
						<span style="opacity:.6"><?php echo htmlspecialchars($sm_cols[$w]); ?></span>
					<?php endif; ?>
				</li>
			<?php endforeach; ?>
		</ul>

		<p style="opacity:.75">Safe to re-run. Nothing here drops or rewrites anything.</p>
		<p style="opacity:.75"><a href="sarcophagus-migrate.php?purge=1">Purge my test rows</a>
		   &mdash; deletes only your own games from the last two hours, for clearing
		   a verification run off the board. It does not refund their CARBON.</p>
		<p><a href="pinball.php">Play Sarcophagus</a> &nbsp;·&nbsp; <a href="leaderboards.php">Leaderboards</a></p>
	</div>
</div>
</html>
