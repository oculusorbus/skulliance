<?php
/*
 * The tournament, for players.
 *
 * Enrol once and stay in the pool until you pause -- re-signing up
 * every cycle loses the people who simply missed the window, and the
 * freshness filter in dhcat_pool() already drops anyone who drifted
 * away. Confirmation is asked for ONCE, when a bracket is about to
 * form, because that is the only moment when "yes I am around" means
 * anything.
 *
 * Nothing here schedules anybody. It suggests an hour when the two
 * players' histories say that hour is real, and it never penalises a
 * missed suggestion -- only the round deadline decides a forfeit.
 */
include 'db.php';
include 'message.php';
include 'verify.php';
include 'skulliance.php';
require_once __DIR__ . '/dhcarena-lib.php';
require_once __DIR__ . '/dhcarena-tournament-db.php';
require_once __DIR__ . '/dhcarena-bracket-render.php';

$user_id = intval($_SESSION['userData']['user_id'] ?? 0);
$missing = dhcat_schema_missing($conn);
$flash   = '';

if (!$missing && !dhcat_off($conn) && $_SERVER['REQUEST_METHOD'] === 'POST') {
	$a = $_POST['action'] ?? '';
	if ($a === 'join') {
		dhcat_enrol($conn, $user_id, true);
		/*
		 * AND WHAT IS LEFT TO DO.
		 *
		 * It said "You are in the pool." and stopped, which reads as
		 * finished -- and the card it lands on then says "You are in" as
		 * well. A player joined, read both, and never scrolled to the
		 * card asking them to confirm, so the tournament sat one short
		 * of drawing with somebody in the pool who believed they had
		 * entered it. Two messages saying "in" and the actual
		 * requirement below the fold.
		 */
		$jt = dhcat_current($conn);
		$flash = ($jt && (int)($jt['status'] ?? -1) === 0)
			? 'You are in the pool. One step left: a tournament is forming right now, '
			  . 'so confirm for it and you will be seeded when it draws.'
			: 'You are in the pool. You will be asked to confirm when a tournament forms.';
	}
	elseif ($a === 'pause') { dhcat_enrol($conn, $user_id, false); $flash = 'Paused. Nothing will be scheduled for you.'; }
	elseif ($a === 'confirm') {
		$tour = dhcat_current($conn);
		if (!$tour) {
			$flash = 'There is no tournament forming right now.';
		} elseif (dhcat_confirm($conn, (int)($tour['id'] ?? 0), $user_id, $cwhy)) {
			$flash = 'Confirmed. You will be seeded when the bracket draws.';
		} else {
			/* It used to say "Confirmed" either way, including when the
			   write matched no rows at all. */
			$flash = 'Could not confirm: ' . $cwhy . '.';
		}
	} elseif ($a === 'ack') {
		$mid = (int)($_POST['match_id'] ?? 0);
		$m = @$conn->query("SELECT a_id,b_id FROM dhc_tournament_matches WHERE id=$mid LIMIT 1");
		if ($m && $m->num_rows) {
			$row = $m->fetch_assoc();
			$col = ((int)$row['a_id'] === $user_id) ? 'a_ack' : (((int)$row['b_id'] === $user_id) ? 'b_ack' : '');
			if ($col) { @$conn->query("UPDATE dhc_tournament_matches SET $col=1 WHERE id=$mid"); $flash = 'Noted. Your opponent can see you are planning to be there.'; }
		}
	}
	/*
	 * THE MESSAGE HAS TO SURVIVE THE REDIRECT.
	 *
	 * $flash is a local variable and the next line ends the request, so
	 * every message this block produced was discarded before anything
	 * rendered. Post/Redirect/Get is right; throwing the result away
	 * with it is what made a working button look like a dead one.
	 */
	$_SESSION['tn_flash'] = $flash;
	header('Location: dhcarena-tournament.php'); exit;
}
if (isset($_SESSION['tn_flash'])) {
	$flash = (string)$_SESSION['tn_flash'];
	unset($_SESSION['tn_flash']);
}

$pool  = ($missing || dhcat_off($conn)) ? array() : dhcat_pool($conn);
/* Set once the roster is read, below: being in the pool with a
   tournament forming that you have NOT confirmed for is the one state
   on this page that needs something from the player. */
$needConfirm = false;
$off   = $missing ? false : dhcat_off($conn);
$state = ($missing || $off) ? 'out' : dhcat_enrolled($conn, $user_id);
$tour     = $missing ? null  : dhcat_current($conn);
$done  = null;
if (!$missing && !$tour) {
	$r = @$conn->query("SELECT * FROM dhc_tournaments WHERE status=2 ORDER BY id DESC LIMIT 1");
	$done = ($r && $r->num_rows) ? $r->fetch_assoc() : null;
}

/* The bracket, if one is running. */
/* Sweep deadlines and advance finished rounds before reading anything, so
   this page shows the bracket as it stands rather than as it stood when an
   admin last pressed a button. Throttled and guarded inside; wrapped here
   because a tournament bug must not take the page down with it. */
try { dhcat_tick($conn); } catch (\Throwable $e) {}

$rounds = array(); $size = 0; $mine = null; $people = array(); $confirmed = array();
if ($tour) {
	$size = (int)($tour['size'] ?? 0);
	$r = @$conn->query(
		"SELECT p.user_id, p.seed, p.confirmed_at, u.username, u.discord_id, u.avatar
		   FROM dhc_tournament_players p INNER JOIN users u ON u.id = p.user_id
		  WHERE p.tournament_id=" . (int)($tour['id'] ?? 0));
	if ($r) while ($row = $r->fetch_assoc()) {
		$people[(int)$row['user_id']] = array(
			'id' => (int)$row['user_id'], 'username' => $row['username'],
			'discord_id' => $row['discord_id'], 'avatar' => $row['avatar'],
			'seed' => (int)$row['seed']);
		if ($row['confirmed_at']) $confirmed[] = (int)$row['user_id'];
	}
	/* The same test the Arena page asks, so the two cannot disagree
	   about what is still owed. */
	$needConfirm = dhcat_needs_confirm($conn, $user_id);
	if ($size > 0) {
		$byRound = array();
		foreach (dhcat_matches($conn, (int)($tour['id'] ?? 0)) as $m) $byRound[(int)$m['round']][] = $m;
		ksort($byRound);
		foreach ($byRound as $ri => $ms) {
			$row = array();
			foreach ($ms as $m) {
				$a = isset($people[(int)$m['a_id']]) ? $people[(int)$m['a_id']] : null;
				$b = isset($people[(int)$m['b_id']]) ? $people[(int)$m['b_id']] : null;
				$when = '';
				if ((int)$m['status'] === 1)      $when = 'played';
				elseif ((int)$m['status'] === 2)  $when = 'forfeit';
				elseif ((int)$m['status'] === 3)  $when = 'bye';
				elseif ($m['slot_hour'] !== null) $when = 'suggested ' . dhcas_hour_label((int)$m['slot_hour']);
				else                              $when = 'play any time';
				$row[] = array('a' => $a, 'b' => $b, 'winner_id' => $m['winner_id'],
					'a_crew' => json_decode((string)$m['a_crew'], true) ?: array(),
					'b_crew' => json_decode((string)$m['b_crew'], true) ?: array(),
					'when' => $when);
				if ($m['winner_id'] === null && ((int)$m['a_id'] === $user_id || (int)$m['b_id'] === $user_id))
					$mine = $m;
			}
			$rounds[$ri] = $row;
		}
	}
}
include 'header.php';
?>
<style>
/*
 * PAGE CHROME, MATCHING THE REST OF DHC.
 *
 * This page was built on its own and looked it, beside Fighters,
 * Collection and Rivalries: a 1000px column centred in a 2000px
 * container, a 2rem uppercase teal title centred above a centred
 * lede, and cards whose contents were centred too. Every other DHC
 * page is a full-width left-aligned masthead with a 22px Archivo
 * Black title, a small subtitle beside it and counts hard right.
 *
 * NO MAX-WIDTH OF ITS OWN. The platform's .container already caps at
 * 2000px and centres, so capping again just made this page narrower
 * than the nav strip above it -- the same note dhcfighters.php
 * carries, for the same mistake.
 *
 * AND EVERYTHING RESTATES text-align:left, because flexbox.css sets
 * text-align:center on .main and on a bare `a`. That is why the
 * centring was there: not a choice, an inheritance.
 */
.tn-wrap { padding: 14px; max-width: 100%; margin: 0 auto; overflow-x: clip;
  text-align: left;
  --ink:#07111d; --panel:#0a1929; --panel2:#0d1e2e; --line:#1b3346;
  --bone:#e8eaed; --dim:#7a9eb0; --ochre:#00c8a0; }
/* The family comes from dhc-type.php, which owns it for every DHC
   surface. Naming it again here is how two pages one tab apart end
   up on different faces. */
.tn-wrap h1 { font-weight:400; margin:0; font-size:22px; color:var(--bone);
  text-align:left; text-transform:none; letter-spacing:.02em;
  border-bottom:0; padding-bottom:0; }
/* One row across the full width: title and blurb take what they need,
   the counts sit hard right, so the band is used rather than leaving
   two thirds of it empty. */
.tn-top { display:flex; flex-wrap:wrap; align-items:center;
  justify-content:space-between; gap:12px 28px; margin:0 0 16px; }
.tn-intro { flex:1 1 420px; min-width:0; }
.tn-head { display:flex; flex-wrap:wrap; align-items:baseline; gap:8px 14px; margin:0 0 4px; }
.tn-head .sub { font-size:12px; opacity:.65; }
.tn-lede { color:var(--dim); font-size:11.5px; line-height:1.6; margin:0; text-align:left; }
/* flex:0 1 auto + min-width:0, not 0 0 auto: a tile row that cannot
   shrink keeps its max-content width and pushes the page sideways on
   a phone instead of wrapping. */
.tn-stats { display:flex; flex-wrap:wrap; gap:8px; margin:0; flex:0 1 auto; min-width:0; }
.tn-stat { border:1px solid var(--line); border-radius:3px; padding:7px 12px;
  min-width:0; flex:0 1 auto; }
.tn-stat b { display:block; font-size:17px; font-variant-numeric:tabular-nums;
  white-space:nowrap; color:var(--bone); }
.tn-stat span { font-size:9.5px; letter-spacing:.12em; text-transform:uppercase;
  opacity:.6; white-space:nowrap; }
@media (max-width:520px){
  .tn-stats { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); width:100%; }
  .tn-stat { padding:6px 8px; }
  .tn-stat b { font-size:15px; }
  .tn-stat span { white-space:normal; letter-spacing:.06em; line-height:1.2;
    overflow-wrap:anywhere; }
}
/* The one thing the page needs from you, above everything it only
   tells you. Ochre edge and a filled button, because every other block
   on this page is a statement and this is a question. */
.tn-act { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between;
  gap:12px 20px; border:1px solid var(--ochre); border-radius:3px; padding:14px 16px;
  margin-bottom:14px; text-align:left;
  background:linear-gradient(135deg,rgba(0,200,160,.14),rgba(0,200,160,.02) 60%),var(--panel2); }
.tn-act > div { flex:1 1 320px; min-width:0; }
.tn-act strong { display:block; font-size:14px; color:var(--bone); margin-bottom:3px; }
.tn-act span { display:block; font-size:11.5px; line-height:1.55; color:var(--dim); }
.tn-act form { flex:0 0 auto; }
@media (max-width:520px){ .tn-act form, .tn-act .tn-btn { width:100%; } }
.tn-card { background: var(--panel2); border: 1px solid var(--line);
           border-radius: 3px; padding: 16px; margin-bottom: 14px; text-align: left; }
.tn-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(320px,1fr));
  gap:14px; align-items:start; }
.tn-grid .tn-card { margin-bottom:0; }
.tn-flash { background: rgba(0,200,160,.12); border-left: 3px solid #00c8a0;
            padding: 10px 12px; font-size: .85rem; margin-bottom: 14px; }
.tn-btn { background: var(--msp-fill, linear-gradient(180deg, rgba(255,255,255,.26) 0,
            rgba(255,255,255,.05) 46%, rgba(0,0,0,.16) 100%)), #00c8a0;
          color: #07111d; border: 0; padding: 12px 24px; font-weight: 700;
          cursor: pointer; letter-spacing: .04em; }
.tn-btn.ghost { background: rgba(255,255,255,.07); color: rgba(255,255,255,.75);
                border: 1px solid rgba(255,255,255,.18); }
.tn-k { font-size: .68rem; text-transform: uppercase; letter-spacing: .1em;
        color: rgba(255,255,255,.4); margin-bottom: 6px; }
.tn-big { font-size: 1.1rem; font-weight: 700; color: #fff; }
.tn-note { font-size: .78rem; color: rgba(255,255,255,.45); margin-top: 8px; }
.tn-ready-box { margin-top: 10px; padding: 10px 12px; background: rgba(0,0,0,.25);
                border: 1px solid rgba(255,255,255,.12); font-size: .85rem; }
.tn-here { margin-top: 6px; color: #00c8a0; font-weight: 700; }
.tn-sql { background: #07141d; border: 1px solid rgba(255,255,255,.12); padding: 12px;
          overflow-x: auto; font: .72rem/1.5 monospace; white-space: pre; color: #9fd8ff; }
</style>
<?php require_once __DIR__ . '/dhc-type.php'; dhc_type_styles(); ?>
<?php include 'dhcarena-bracket-css.php'; ?>
<?php
/*
 * STRAIGHT INTO .container, THE WAY EVERY OTHER DHC PAGE DOES IT.
 *
 * This was wrapped in .row > .main, and flexbox.css gives .main
 * `padding: 20px; text-align: center`. Two consequences, both
 * reported:
 *
 *   The nav strip moved. dhcfighters.php and rivalries.php put their
 *   wrapper straight in the container, so their strip starts at the
 *   14px page padding. Here it started 34px in and lower down, and
 *   the submenu jumped every time you crossed between DHC tabs.
 *
 *   And it is where the centring came from. Restating text-align on
 *   each component was treating the symptom; the cause was one
 *   inherited rule from a wrapper this page did not need.
 */
?>
<div class="tn-wrap">
<?php $dhcnav_at = 'tournament'; $dhcnav_guest = false; include 'dhc-nav.php'; ?>
	<?php
	/* The tiles say where the tournament actually is, which is what
	   somebody opening this tab came to find out. Same shape and
	   wording style as the Arena's and the Fighters' counts. */
	$tnState = ($state === 'in') ? 'In' : (($state === 'paused') ? 'Paused' : 'Out');
	$tnRound = ($tour && (int)($tour['status'] ?? -1) === 1)
	           ? dhcat_round_name((int)($tour['size'] ?? 0), (int)($tour['round'] ?? 0))
	           : (($tour ? 'Forming' : 'None'));
	?>
	<div class="tn-top">
		<div class="tn-intro">
			<div class="tn-head">
				<h1>Arena Tournament</h1>
				<span class="sub">paired on when you play</span>
			</div>
			<p class="tn-lede">Real-time matches against other players, paired with people
			   who play when you do. Nothing is on a schedule you have to keep, and missing
			   a suggested hour is never a forfeit.</p>
		</div>
		<div class="tn-stats">
			<div class="tn-stat"><b><?php echo htmlspecialchars($tnState); ?></b><span>You</span></div>
			<div class="tn-stat"><b><?php echo count($confirmed); ?></b><span>Confirmed</span></div>
			<div class="tn-stat"><b><?php echo (int)DHCAT_MIN_PLAYERS; ?></b><span>To draw</span></div>
			<div class="tn-stat"><b><?php echo htmlspecialchars($tnRound); ?></b><span>Stage</span></div>
		</div>
	</div>

	<?php if ($flash): ?><div class="tn-flash"><?php echo htmlspecialchars($flash); ?></div><?php endif; ?>

	<?php if ($off): ?>
		<div class="tn-card">
			<div class="tn-k">Paused</div>
			<div class="tn-big">Tournaments are off for the moment</div>
			<p class="tn-note">Nothing is scheduled and nothing will be pinged. The Arena
			   itself is unaffected, so challenge anyone as usual.</p>
		</div>
	<?php elseif ($missing): ?>
		<?php
		/*
		 * A PLAYER IS NOT SHOWN THE SCHEMA.
		 *
		 * This branch used to print the table names and the whole CREATE
		 * TABLE script to whoever opened the page. That was written when
		 * the only way here was an admin typing the URL; it is on the DHC
		 * nav now, so the first person to hit it during a half-finished
		 * migration is a player, and what they get is a wall of SQL and
		 * the map of a table they cannot do anything about.
		 */
		require_once __DIR__ . '/admin-lib.php';
		$tn_rights = function_exists('adminRights') ? adminRights() : array('ok' => false);
		?>
		<div class="tn-card">
			<div class="tn-k">Not set up yet</div>
			<?php if (!empty($tn_rights['ok'])): ?>
				<p class="tn-note">These tables do not exist: <?php echo htmlspecialchars(implode(', ', $missing)); ?></p>
				<div class="tn-sql"><?php echo htmlspecialchars(dhcat_schema_sql()); ?></div>
			<?php else: ?>
				<div class="tn-big">Tournaments are not running yet</div>
				<p class="tn-note">Nothing to join for the moment. The Arena itself is
				   unaffected, so challenge anyone as usual.</p>
			<?php endif; ?>
		</div>
	<?php elseif (!$off): ?>

	<?php if ($needConfirm): ?>
		<?php /*
		       * THE OUTSTANDING ACTION GOES FIRST.
		       *
		       * The confirm button lived in the "A tournament is forming"
		       * card, which is the second card down -- below the fold on a
		       * phone. Somebody joined the pool, was told twice that they
		       * were in, and never saw it. Where the one thing a page needs
		       * from you sits is not a detail.
		       */ ?>
		<div class="tn-act">
			<div>
				<strong>You are not in this tournament yet.</strong>
				<span>One tap confirms you for the bracket forming now. Missing a
				      suggested hour is never a forfeit, and you can still pause
				      after this one.</span>
			</div>
			<form method="POST">
				<input type="hidden" name="action" value="confirm">
				<button class="tn-btn" type="submit">I'm in</button>
			</form>
		</div>
	<?php endif; ?>

	<?php /* Side by side rather than stacked: two cards of one line each,
	         full width on a 2000px container, is the same wasted band the
	         centred column had. auto-fit means they stack on their own at
	         phone width with no second breakpoint. */ ?>
	<div class="tn-grid">
	<div class="tn-card">
		<div class="tn-k">Your place in the pool</div>
		<?php if ($state === 'in'): ?>
			<?php /* "You are in" is true of the POOL and was being read as true
			         of the tournament. While a confirmation is outstanding the
			         headline says which of the two it means. */ ?>
			<div class="tn-big"><?php echo $needConfirm ? 'In the pool' : 'You are in'; ?></div>
			<p class="tn-note"><?php echo $needConfirm
				? 'Being in the pool is not the same as being in a tournament. You are asked '
				  . 'to confirm each one, which is what the prompt above is for.'
				: 'You will be invited to confirm whenever a bracket is about to draw.'; ?>
			   Pause any time, for holidays or a busy week, and nothing will be
			   scheduled for you until you come back.</p>
			<form method="POST" style="margin-top:10px">
				<input type="hidden" name="action" value="pause">
				<button class="tn-btn ghost" type="submit">Pause me</button>
			</form>
		<?php else: ?>
			<div class="tn-big"><?php echo $state === 'paused' ? 'Paused' : 'Not in the pool'; ?></div>
			<p class="tn-note">Join once and stay in. You are only ever asked again right
			   before a bracket draws, so a tournament never starts without you saying
			   you are around.</p>
			<form method="POST" style="margin-top:10px">
				<input type="hidden" name="action" value="join">
				<button class="tn-btn" type="submit">Join the pool</button>
			</form>
		<?php endif; ?>
		<?php /* OUTSIDE THE BRANCH, because it matters most to somebody
		         who has NOT joined: a pool of one is a tournament that will
		         not draw, and "who else is in" is the thing that decides
		         whether a person bothers. It was inside the already-in
		         branch first, which showed it only to people who no longer
		         needed convincing. */ ?>
		<?php if ($pool): ?>
			<div style="margin-top:14px">
				<?php $tnr_people = $pool; $tnr_label = 'In the pool';
				      include __DIR__ . '/dhcarena-tournament-roster.php'; ?>
			</div>
		<?php endif; ?>
	</div>

	<?php if ($tour && (int)($tour['status'] ?? -1) === 0): ?>
		<div class="tn-card">
			<div class="tn-k">A tournament is forming</div>
			<?php
			/*
			 * THE NUMBER SHOWN IS THE ONE THAT DRAWS THE BRACKET.
			 *
			 * This read "1 of 8", which is DHCAT_TARGET -- the size the
			 * bracket aims for, not what it waits for. DHCAT_MIN_PLAYERS
			 * is 4, so the tournament could have drawn at half the number
			 * the page was telling people to go and find.
			 */
			$cN = count($confirmed); $cNeed = max(0, DHCAT_MIN_PLAYERS - $cN);
			?>
			<div class="tn-big"><?php echo $cN; ?>
				confirmed<?php echo $cNeed ? ', ' . $cNeed . ' more to draw' : ''; ?></div>
			<?php $iAmIn = in_array($user_id, $confirmed, true); ?>
			<?php if ($iAmIn): ?>
				<p class="tn-note">You are confirmed. The bracket draws once enough players are in.</p>
			<?php elseif ($state === 'in'): ?>
				<p class="tn-note">Confirm that you are around over the next few days and you
				   will be seeded when it draws.</p>
				<form method="POST" style="margin-top:10px">
					<input type="hidden" name="action" value="confirm">
					<button class="tn-btn" type="submit">I'm in</button>
				</form>
			<?php else: ?>
				<?php /* Offering "I'm in" to somebody who has not joined the pool
				         is a button that cannot work. Ask for the step that is
				         actually missing instead. */ ?>
				<p class="tn-note">Join the pool and you can confirm for this one.</p>
			<?php endif; ?>
			<?php /* Faces, because "1 confirmed" does not tell you whether
			         anybody you know is in it -- which is the thing that
			         decides whether somebody else bothers. */ ?>
			<div style="margin-top:14px">
				<?php $tnr_people = $people; $tnr_confirmed = $confirmed;
				      include __DIR__ . '/dhcarena-tournament-roster.php'; ?>
			</div>
		</div>
	<?php endif; ?>
	</div><?php /* .tn-grid */ ?>

	<?php echo dhcas_local_script(); ?>
	<?php if ($mine):
		$opp = ((int)$mine['a_id'] === $user_id) ? (int)$mine['b_id'] : (int)$mine['a_id'];
		$oppP = isset($people[$opp]) ? $people[$opp] : null;
		$mineAck = ((int)$mine['a_id'] === $user_id) ? (int)$mine['a_ack'] : (int)$mine['b_ack'];
		$oppAck  = ((int)$mine['a_id'] === $user_id) ? (int)$mine['b_ack'] : (int)$mine['a_ack']; ?>
		<div class="tn-card">
			<div class="tn-k">Your match</div>
			<div class="tn-big">vs <?php echo $oppP ? htmlspecialchars($oppP['username']) : 'TBD'; ?></div>
			<p class="tn-note">
				<?php if ($mine['slot_hour'] !== null):
					/* Labelled CT and anchored to its next occurrence, so the
					   browser can restate it locally. Without the label a
					   reader outside Chicago silently reads the wrong hour. */
					$slotTs = dhcas_next_hour_ts((int)$mine['slot_hour']); ?>
					You two are both usually around
					<strong><?php echo dhcas_time_html($slotTs,
						dhcas_hour_label((int)$mine['slot_hour']) . ' CT'); ?></strong>,
					so that is the suggestion. Miss it and it simply rolls to the same time tomorrow.
				<?php else: ?>
					Your hours do not line up on one clear slot, so there is no suggested
					time. Play whenever you are both on.
				<?php endif; ?>
				<?php if ($oppAck): ?><br><strong>They have said they will be there.</strong>
				<?php else: ?><br>They have not confirmed a time yet, so treat it as tentative.<?php endif; ?>
				<?php /* THE ONE THAT ACTUALLY COSTS A MATCH. Precise to the
				         second and previously unlabelled, so a reader outside
				         Chicago was hours wrong about the only thing here that
				         forfeits. */
					$dlTs = dhcas_ct_to_ts($mine['deadline']); ?>
				<?php /* THE PAGE NEVER SAID HOW TO PLAY IT. A bracket match is an
				         ordinary live Arena fight between the two of you --
				         dhcal_finish() hands the result to the bracket on its own --
				         but nothing here said so, so the buttons read as a flow that
				         must exist somewhere and does not. */ ?>
				<br>Play them in the Arena the normal way and the result is recorded
				here automatically. There is no separate tournament mode, and the
				first match the two of you finish is the one that counts.
				<br>Deadline <?php echo $dlTs
					? dhcas_time_html($dlTs, (string)$mine['deadline'] . ' CT')
					: htmlspecialchars((string)$mine['deadline'] . ' CT'); ?>. Missing the
				suggested hour is never a forfeit; only the deadline is.
			</p>
			<div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px;align-items:center">
				<?php if (!$mineAck): ?>
				<form method="POST"><input type="hidden" name="action" value="ack">
					<input type="hidden" name="match_id" value="<?php echo (int)$mine['id']; ?>">
					<button class="tn-btn ghost" type="submit">I'll be there</button></form>
				<?php endif; ?>
				<button class="tn-btn ghost" type="button" id="tn-ready">I'm here now</button>
				<?php /* Straight to the Arena with them already selected. It does not
				         skip the Crew or their acceptance -- a live match needs both --
				         but it removes hunting the same name out of the rival list,
				         and it makes the two pages visibly one flow. */ ?>
				<a class="tn-btn" href="dhcarena.php?vs=<?php echo (int)$opp; ?>"
				   style="text-decoration:none;display:inline-block">Challenge
				   <?php echo $oppP ? htmlspecialchars($oppP['username']) : 'them'; ?></a>
			</div>
			<?php /* THE READY CLOCK, SHOWN. It decides the match if the
			         deadline passes, so the player watches it climb
			         rather than discovering it afterwards. */ ?>
			<div class="tn-ready-box" id="tn-ready-box" hidden>
				<div><span class="tn-k" style="margin:0">Waiting</span>
					<strong id="tn-you">0m</strong> &middot; them <strong id="tn-them">0m</strong></div>
				<div id="tn-here" class="tn-here" hidden>They are here now. Go and play.</div>
				<p class="tn-note" style="margin-top:6px">This does not start anything &mdash;
				   it is only what decides the match if the deadline passes with it unplayed.
				   Leave the page and it stops counting.</p>
			</div>
			<script>
			(function () {
				var btn = document.getElementById('tn-ready');
				var box = document.getElementById('tn-ready-box');
				if (!btn) return;
				var MID = <?php echo (int)$mine['id']; ?>, on = false, timer = null;
				function mins(s) { return Math.floor(s / 60) + 'm'; }
				function tick() {
					var body = new URLSearchParams(); body.append('match_id', MID);
					fetch('ajax/arena-tournament-ready.php', { method: 'POST',
						credentials: 'same-origin',
						headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
						body: body.toString() })
					  .then(function (r) { return r.json(); })
					  .then(function (j) {
						document.getElementById('tn-you').textContent  = mins(j.you || 0);
						document.getElementById('tn-them').textContent = mins(j.them || 0);
						document.getElementById('tn-here').hidden = !j.opponent_here;
					  }).catch(function () {});
				}
				btn.addEventListener('click', function () {
					on = !on;
					btn.textContent = on ? 'Stop waiting' : "I'm here now";
					btn.classList.toggle('ghost', !on);
					box.hidden = !on;
					if (on) { tick(); timer = setInterval(tick, <?php echo DHCAT_READY_TICK * 1000; ?>); }
					else { clearInterval(timer); timer = null; }
				});
				/* Stop counting the moment the tab goes away, so the clock
				   is time actually spent waiting, not time logged in. */
				document.addEventListener('visibilitychange', function () {
					if (document.hidden && timer) { clearInterval(timer); timer = null; }
					else if (!document.hidden && on && !timer) timer = setInterval(tick, <?php echo DHCAT_READY_TICK * 1000; ?>);
				});
			})();
			</script>
		</div>
	<?php endif; ?>

	<?php if ($rounds): ?>
		<div class="tn-card">
			<div class="tn-k">The bracket</div>
			<?php dhcab_render($rounds, $size, $user_id); ?>
		</div>
	<?php elseif ($done): ?>
		<div class="tn-card">
			<div class="tn-k">Last tournament</div>
			<div class="tn-big">Winner: <?php
				$w = @$conn->query("SELECT username FROM users WHERE id=" . (int)$done['winner_id'] . " LIMIT 1");
				echo htmlspecialchars(($w && $w->num_rows) ? $w->fetch_assoc()['username'] : 'unknown'); ?></div>
			<p class="tn-note">A new one forms as soon as enough of the pool confirms.</p>
		</div>
	<?php endif; ?>

	<?php endif; ?>
</div>
