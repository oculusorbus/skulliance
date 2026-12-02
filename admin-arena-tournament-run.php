<?php
/*
 * Running the Arena tournament: open enrolment, draw the bracket,
 * advance rounds, settle deadlines.
 *
 * Every action here is one the system will eventually do on a cron.
 * They are buttons first on purpose -- the first few tournaments are
 * the experiment, and watching each step by hand is how we learn
 * whether the pairing actually produces matches that get played
 * before any of it runs unattended.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();
require_once __DIR__ . '/dhcarena-lib.php';
require_once __DIR__ . '/dhcarena-tournament-db.php';
require_once __DIR__ . '/dhcarena-bracket-render.php';

$msgs = array();
$missing = dhcat_schema_missing($conn);

if ($missing && $_SERVER['REQUEST_METHOD'] === 'POST')
	$msgs[] = 'That did nothing: the tables below do not exist yet, so every action is '
	        . 'skipped. Run the script first.';

if (!$missing && $_SERVER['REQUEST_METHOD'] === 'POST') {
	$a = $_POST['action'] ?? '';
	if ($a === 'open') {
		$id = dhcat_open($conn, $why);
		if ($id)      $msgs[] = "Opened enrolment (tournament #$id).";
		else          $msgs[] = "Did not open enrolment -- $why";
		if ($why && $id) $msgs[] = $why;
		if ($id) { dhcat_invite($conn, $id); $msgs[] = 'Invited everyone in the pool to confirm.'; }
	} elseif ($a === 'invite') {
		$tour = dhcat_current($conn);
		if ($tour) { dhcat_invite($conn, (int)$tour['id']); $msgs[] = 'Pool re-invited.'; }
	} elseif ($a === 'start') {
		$tour = dhcat_current($conn);
		$why = $tour ? dhcat_start($conn, (int)$tour['id']) : 'nothing forming';
		$msgs[] = $why === '' ? 'Bracket drawn.' : "Could not draw: $why";
	} elseif ($a === 'sweep') {
		$tour = dhcat_current($conn);
		$n = $tour ? dhcat_sweep_deadlines($conn, (int)$tour['id']) : 0;
		$msgs[] = "$n match(es) settled on the deadline.";
	} elseif ($a === 'advance') {
		$tour = dhcat_current($conn);
		$why = $tour ? dhcat_advance_round($conn, (int)$tour['id']) : 'nothing running';
		$msgs[] = $why === '' ? 'Round advanced.' : "Not yet: $why";
	} elseif ($a === 'abandon') {
		/* The unstick. A tournament that cannot be drawn or advanced --
		   a bad draw, a wrong-shaped row, an experiment being redone --
		   must be closable without reaching for SQL. */
		$t0 = dhcat_current($conn);
		if ($t0 && isset($t0['id'])) {
			dhcat_q($conn, "UPDATE dhc_tournaments SET status=2, ended_at=NOW()
			                 WHERE id=" . (int)$t0['id']);
			$msgs[] = 'Closed. You can open enrolment again.';
		} else {
			/* No usable id means the row is unreadable: clear whatever is
			   sitting in the open states so the page is usable again. */
			dhcat_q($conn, "UPDATE dhc_tournaments SET status=2 WHERE status IN (0,1)");
			$msgs[] = 'Cleared the open tournaments. If that row was malformed, drop and '
			        . 're-create the table using the script above.';
		}
	} elseif ($a === 'kill') {
		dhcat_set_off($conn, true);
		$msgs[] = 'Tournaments are OFF. Nothing writes, pings or hands off. The Arena is untouched.';
	} elseif ($a === 'revive') {
		dhcat_set_off($conn, false);
		$msgs[] = 'Tournaments are back on.';
	} elseif ($a === 'notify') {
		$tour = dhcat_current($conn);
		$n = $tour ? dhcat_notify_sweep($conn, (int)$tour['id']) : 0;
		$msgs[] = "$n message(s) sent. Each kind goes once per match and is flagged as it goes, "
		        . "and the round's pairings also go to the Arena channel with both players mentioned.";
		/* A member with DMs closed is not a member who ignored you. */
		$un = dhcat_unreachable();
		if ($un) {
			$names = array();
			foreach ($un as $uid) $names[] = dhcat_name($conn, $uid);
			$msgs[] = 'Could not DM: ' . implode(', ', $names)
			        . '. They have DMs from server members turned off, so the channel post is '
			        . 'the only thing that reached them. Do not read a missed match from them '
			        . 'as not turning up.';
		}
	} elseif ($a === 'winner') {
		$mid = (int)($_POST['match_id'] ?? 0); $w = (int)($_POST['winner'] ?? 0);
		$msgs[] = dhcat_record($conn, $mid, $w) ? 'Result recorded.' : 'Already decided.';
	}
}

$tour = $missing ? null : dhcat_current($conn);
$pool = $missing ? array() : dhcat_pool($conn);
$people = array(); $confirmed = array(); $rounds = array(); $size = 0;
if ($tour) {
	$size = (int)($tour['size'] ?? 0);
	$r = @$conn->query("SELECT p.user_id,p.seed,p.confirmed_at,u.username,u.discord_id,u.avatar
	                      FROM dhc_tournament_players p INNER JOIN users u ON u.id=p.user_id
	                     WHERE p.tournament_id=" . (int)$tour['id']);
	if ($r) while ($row = $r->fetch_assoc()) {
		$people[(int)$row['user_id']] = array('id'=>(int)$row['user_id'],'username'=>$row['username'],
			'discord_id'=>$row['discord_id'],'avatar'=>$row['avatar'],'seed'=>(int)$row['seed']);
		if ($row['confirmed_at']) $confirmed[] = (int)$row['user_id'];
	}
	$byRound = array();
	foreach (dhcat_matches($conn, (int)$tour['id']) as $m) $byRound[(int)$m['round']][] = $m;
	ksort($byRound);
	foreach ($byRound as $ri => $ms) {
		$row = array();
		foreach ($ms as $m) $row[] = array(
			'a' => $people[(int)$m['a_id']] ?? null, 'b' => $people[(int)$m['b_id']] ?? null,
			'winner_id' => $m['winner_id'], 'a_crew'=>array(), 'b_crew'=>array(),
			'when' => (int)$m['status'] === 3 ? 'bye'
			        : ($m['winner_id'] ? 'done' : ($m['slot_hour'] !== null
			          ? dhcas_hour_label((int)$m['slot_hour']) : 'any time')));
		$rounds[$ri] = $row;
	}
}
include 'header.php';
admin_chrome('arenatourney');
?>
<style>
.ar-wrap { max-width: 1040px; margin: 0 auto; padding: 18px 16px 60px; }
.ar-wrap h1 { font-size: 1.5rem; margin: 0 0 6px; }
.ar-msg { background: rgba(0,200,160,.12); border-left: 3px solid #00c8a0;
          padding: 9px 12px; font-size: .84rem; margin-bottom: 8px; }
.ar-card { background: rgba(255,255,255,.04); border: 1px solid rgba(255,255,255,.1);
           padding: 14px; margin-bottom: 14px; }
.ar-k { font-size: .66rem; text-transform: uppercase; letter-spacing: .1em;
        color: rgba(255,255,255,.4); margin-bottom: 6px; }
.ar-go { background: #00c8a0; color: #07111d; border: 0; padding: 10px 16px;
         font-weight: 700; cursor: pointer; margin-right: 6px; }
.ar-go.ghost { background: rgba(255,255,255,.08); color: #fff;
               border: 1px solid rgba(255,255,255,.2); }
/* Reported as "nothing happens when I hit Open enrolment" -- it was
   disabled and looked identical to a live button. */
.ar-go[disabled] { opacity: .35; cursor: not-allowed; }
.ar-sql { background: #07141d; border: 1px solid rgba(255,255,255,.12); padding: 12px;
          overflow-x: auto; font: .72rem/1.5 monospace; white-space: pre; color: #9fd8ff; }
.ar-note { font-size: .78rem; color: rgba(255,255,255,.45); }
</style>
<?php include 'dhcarena-bracket-css.php'; ?>
<div class="ar-wrap">
	<h1>Arena tournament</h1>
	<?php foreach ($msgs as $m): ?><div class="ar-msg"><?php echo htmlspecialchars($m); ?></div><?php endforeach; ?>
	<?php $errs = function_exists('dhcat_errors') ? dhcat_errors() : array(); ?>
	<?php if ($errs): ?>
		<div class="ar-card" style="border-color:#e05555">
			<div class="ar-k">Queries that failed on this request</div>
			<p class="ar-note">These are suppressed in normal operation, which is why a
			   broken action looked like a button that did nothing.</p>
			<?php foreach ($errs as $e): ?>
				<div class="ar-sql" style="margin-top:6px"><?php echo htmlspecialchars($e); ?></div>
			<?php endforeach; ?>
		</div>
	<?php endif; ?>

	<?php $wrong = $missing ? array() : dhcat_columns_wrong($conn); ?>
	<?php if ($wrong): ?>
		<div class="ar-card" style="border-color:#e05555">
			<div class="ar-k">A table exists but is the wrong shape</div>
			<p class="ar-note">CREATE TABLE IF NOT EXISTS does nothing when the name is
			   already taken, whatever its columns are -- so a leftover table passes the
			   existence check and then every read of it comes back empty. Drop these and
			   re-run the script, or add the missing columns.</p>
			<?php foreach ($wrong as $tbl => $info): ?>
				<p class="ar-note" style="margin-top:8px"><strong><?php echo htmlspecialchars($tbl); ?></strong>
				   is missing: <code><?php echo htmlspecialchars(implode(', ', $info['missing'])); ?></code><br>
				   it currently has: <code><?php echo htmlspecialchars(implode(', ', $info['have'])); ?></code></p>
				<div class="ar-sql">DROP TABLE `<?php echo htmlspecialchars($tbl); ?>`;</div>
			<?php endforeach; ?>
			<div class="ar-sql" style="margin-top:8px"><?php echo htmlspecialchars(dhcat_schema_sql()); ?></div>
		</div>
	<?php endif; ?>
	<?php if (!$missing && dhcat_live_missing($conn)): ?>
		<div class="ar-card">
			<div class="ar-k">One column still missing</div>
			<p class="ar-note">dhc_arena_live has no <code>guest_crew</code>. The tournament
			   works without it; the bracket just cannot show what the guest fielded.</p>
			<div class="ar-sql"><?php echo htmlspecialchars(dhcat_live_sql()); ?></div>
		</div>
	<?php endif; ?>
	<?php if ($missing): ?>
		<div class="ar-card">
			<div class="ar-k">Create these first</div>
			<p class="ar-note">Missing: <?php echo htmlspecialchars(implode(', ', $missing)); ?>.
			   Until they exist, mysqli returns false for every query against them without
			   throwing, so the buttons below would report success and discard the work.</p>
			<div class="ar-sql"><?php echo htmlspecialchars(dhcat_schema_sql()); ?></div>
		</div>
	<?php else: ?>
		<?php $isOff = dhcat_off($conn); ?>
		<div class="ar-card" <?php echo $isOff ? 'style="border-color:#e05555"' : ''; ?>>
			<div class="ar-k">The switch</div>
			<p class="ar-note"><?php echo $isOff
				? 'OFF. Nothing writes, pings or hands off, and the player page says so. The Arena is unaffected either way.'
				: 'ON. If anything goes wrong mid-tournament, stop it here -- no deploy needed.'; ?></p>
			<form method="POST" style="margin-top:8px">
				<input type="hidden" name="action" value="<?php echo $isOff ? 'revive' : 'kill'; ?>">
				<button class="ar-go<?php echo $isOff ? '' : ' ghost'; ?>">
					<?php echo $isOff ? 'Turn tournaments back on' : 'Stop everything'; ?></button>
			</form>
		</div>

		<?php
		/*
		 * THE PANEL ITSELF, NOT A PICTURE OF IT.
		 *
		 * This is the same file dhcarena.php includes, so what is
		 * reviewed here is literally what a player sees -- a second copy
		 * for the preview would drift from the real one and then the
		 * review would be of the wrong thing.
		 *
		 * All three states at once, because the two quiet ones are only
		 * reachable by actually being in the pool and are otherwise
		 * never looked at.
		 */
		?>
		<div class="ar-card">
			<div class="ar-k">What a player sees on the Arena page</div>
			<p class="ar-note" style="margin:0 0 12px">Live copy, pulled from the same
			   partial the Arena includes. Tell me what to change and it changes in
			   both places.</p>
			<?php foreach (array(
				'out'    => 'Not in the pool (the invitation)',
				'needs'  => 'In the pool, has not confirmed for the tournament forming',
				'match'  => 'Drawn against somebody, match not yet played',
				'in'     => 'Already in the pool',
				'paused' => 'Paused',
			) as $tnp_k => $tnp_label): ?>
				<p class="ar-note" style="margin:14px 0 6px;color:rgba(255,255,255,.75)">
					<?php echo htmlspecialchars($tnp_label); ?></p>
				<?php
				/* 'needs' is not an enrolment state -- it is being in the pool
				   with a confirmation outstanding, which is the state the
				   fourth player was stuck in without knowing. */
				$tnp_state = in_array($tnp_k, array('needs', 'match'), true) ? 'in' : $tnp_k;
				$tnp_needs = ($tnp_k === 'needs');
				/* A stand-in match, so the owner can read the wording without
				   a real bracket running. Same reason the partial is shared
				   at all: review the thing players actually get. */
				$tnp_match = ($tnp_k === 'match') ? array(
					'opponent'  => 'g_fx_',
					'slot_hour' => 1,
					'opp_ack'   => 1,
					'deadline'  => date('Y-m-d H:i:s', time() + DHCAT_ROUND_HOURS * 3600),
				) : null;
				include __DIR__ . '/dhcarena-tournament-promo.php';
				?>
			<?php endforeach; ?>
		</div>

		<div class="ar-card">
			<div class="ar-k">State</div>
			<?php $fun = dhcat_pool_funnel($conn); ?>
			<p class="ar-note">
				Pool: <strong><?php echo count($pool); ?></strong> eligible and unpaused.
				<?php if (!count($pool)): ?>
					<br><span style="color:#ffc46b">Nobody is eligible. Where they go:</span>
					<?php echo (int)$fun['enrolled']; ?> opted in,
					<?php echo (int)$fun['unpaused']; ?> of those not paused,
					<?php echo (int)$fun['recent']; ?> signed in within 30 days,
					<?php echo (int)$fun['eligible']; ?> own <?php echo DHCA_CREW_SIZE; ?>+ Fighters.
					<br><strong><?php echo (int)$fun['addressable']; ?></strong> more could join today
					and have not opted in -- that is who there is to invite.
				<?php endif; ?>
				<?php if ($tour): ?>
					Tournament #<?php echo (int)($tour['id'] ?? 0); ?>,
					<?php echo (int)($tour['status'] ?? 0) === 0 ? 'forming' : 'running round ' . ((int)($tour['round'] ?? 0) + 1); ?>,
					<strong><?php echo count($confirmed); ?></strong> confirmed.
				<?php else: ?> Nothing open. <?php endif; ?>
			</p>
			<?php
			/*
			 * A DISABLED BUTTON MUST NAME THE LIVE ONE.
			 *
			 * "Open enrollment is disabled" was the right behaviour said
			 * badly: Open enrolment CREATES a tournament, so one already
			 * open correctly locks it, and the useful information is not
			 * why that button is dead but which button isn't. A forming
			 * tournament is not closed to newcomers either -- the pool can
			 * still confirm -- so saying enrolment was closed was simply
			 * wrong.
			 */
			$why = array(); $next = '';
			$st = (int)($tour['status'] ?? -1);
			$nc = count($confirmed);
			if (!$tour) {
				$why[] = 'Nothing is open yet.';
				$next  = 'Open enrolment -- it creates the tournament and DMs the pool to confirm.';
			} elseif ($st === 0) {
				$why[] = 'Open enrolment is for creating a tournament, and #'
				       . (int)($tour['id'] ?? 0) . ' already exists, so it is locked. '
				       . 'The pool can still confirm in the meantime.';
				$next  = ($nc >= DHCAT_MIN_PLAYERS)
					? 'Draw bracket -- ' . $nc . ' have confirmed, and ' . DHCAT_MIN_PLAYERS . ' is the minimum.'
					: 'Wait, or Re-invite pool. Drawing needs ' . DHCAT_MIN_PLAYERS
					  . ' confirmed and only ' . $nc . ' ' . ($nc === 1 ? 'has' : 'have') . ' so far.';
			} elseif ($st === 1) {
				$why[] = 'Tournament #' . (int)($tour['id'] ?? 0) . ' is already running, so nothing '
				       . 'that sets one up is available.';
				$next  = 'Send due pings, Settle deadlines, then Advance round once the round is decided.';
			} else {
				$why[] = 'There is a row in dhc_tournaments with status ' . $st
				       . ', which is neither forming (0) nor running (1), yet it came back as '
				       . 'the current tournament. That is a bug, not a state.';
				$next  = 'Close it, then open a fresh one.';
			}
			if ($tour && !isset($tour['status']))
				$why[] = 'That row has no status column -- the table is the wrong shape. Keys found: '
				       . implode(', ', array_keys($tour)) . '. Drop the table and re-run the script.';
			?>
			<p class="ar-note" style="margin:6px 0 4px"><?php echo htmlspecialchars(implode(' ', $why)); ?></p>
			<?php if ($next): ?>
				<p class="ar-note" style="margin:0 0 10px;color:#00c8a0">
					Next: <?php echo htmlspecialchars($next); ?></p>
			<?php endif; ?>
			<form method="POST" style="margin-top:10px;display:inline">
				<input type="hidden" name="action" value="open">
				<button class="ar-go" <?php echo $tour ? 'disabled' : ''; ?>>Open enrolment</button></form>
			<form method="POST" style="display:inline"><input type="hidden" name="action" value="invite">
				<button class="ar-go ghost" <?php echo $tour ? '' : 'disabled'; ?>>Re-invite pool</button></form>
			<form method="POST" style="display:inline"><input type="hidden" name="action" value="start">
				<button class="ar-go" <?php echo ($tour && (int)($tour['status'] ?? -1) === 0) ? '' : 'disabled'; ?>>Draw bracket</button></form>
			<form method="POST" style="display:inline"><input type="hidden" name="action" value="sweep">
				<button class="ar-go ghost" <?php echo ($tour && (int)($tour['status'] ?? -1) === 1) ? '' : 'disabled'; ?>>Settle deadlines</button></form>
			<form method="POST" style="display:inline"><input type="hidden" name="action" value="advance">
				<button class="ar-go ghost" <?php echo ($tour && (int)($tour['status'] ?? -1) === 1) ? '' : 'disabled'; ?>>Advance round</button></form>
			<form method="POST" style="display:inline"
			      onsubmit="return confirm('Close this tournament without a winner?');">
				<input type="hidden" name="action" value="abandon">
				<button class="ar-go ghost" <?php echo $tour ? '' : 'disabled'; ?>>Close it</button></form>
			<form method="POST" style="display:inline"><input type="hidden" name="action" value="notify">
				<button class="ar-go ghost" <?php echo ($tour && (int)($tour['status'] ?? -1) === 1) ? '' : 'disabled'; ?>>Send due pings</button></form>
			<?php /* BELOW the controls, not inside them: dropped between two
			         of the inline forms it cut the button row in half. */ ?>
			<?php if ($tour && $people): ?>
				<div style="margin-top:16px">
					<?php $tnr_people = $people; $tnr_confirmed = $confirmed;
					      include __DIR__ . '/dhcarena-tournament-roster.php'; ?>
				</div>
			<?php endif; ?>
			<?php /* The pool is who COULD be drawn in, which is a different
			         question from who is in this one -- and when enrolment is
			         open it is the list you are waiting on. */ ?>
			<?php if ($pool): ?>
				<div style="margin-top:16px">
					<?php $tnr_people = $pool; $tnr_label = 'In the pool';
					      include __DIR__ . '/dhcarena-tournament-roster.php'; ?>
				</div>
			<?php endif; ?>
		</div>

		<?php if ($rounds): ?>
			<div class="ar-card"><div class="ar-k">Bracket</div>
				<?php dhcab_render($rounds, $size, 0); ?></div>
			<div class="ar-card">
				<div class="ar-k">Record a result by hand</div>
				<p class="ar-note">For the first tournaments, while the live hand-off is watched.</p>
				<?php foreach (dhcat_matches($conn, (int)$tour['id'], (int)$tour['round']) as $m):
					if ($m['winner_id'] !== null) continue; ?>
					<form method="POST" style="margin:6px 0">
						<input type="hidden" name="action" value="winner">
						<input type="hidden" name="match_id" value="<?php echo (int)$m['id']; ?>">
						<?php echo htmlspecialchars($people[(int)$m['a_id']]['username'] ?? '?'); ?>
						vs <?php echo htmlspecialchars($people[(int)$m['b_id']]['username'] ?? '?'); ?>
						<button class="ar-go ghost" name="winner" value="<?php echo (int)$m['a_id']; ?>">A wins</button>
						<button class="ar-go ghost" name="winner" value="<?php echo (int)$m['b_id']; ?>">B wins</button>
					</form>
				<?php endforeach; ?>
			</div>
		<?php endif; ?>
	<?php endif; ?>
</div>
<?php include 'admin-css.php'; ?>
