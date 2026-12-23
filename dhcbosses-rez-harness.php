<?php
/*
 * dhcbosses-rez-harness.php — the crew resurrection.
 *
 * dhcb_rez() needs a database, so the REFUSALS are executed against a
 * stand-in connection that fails every query: every path that must not
 * resurrect has to decide so BEFORE it reaches the database, and that is
 * a property worth having rather than an accident. The paths that do
 * resurrect are pinned structurally, with the comments stripped first.
 *
 * See dhcbosses-rez-design.md for why this exists at all.
 */
require_once __DIR__ . '/dhcbosses-lib.php';

$fail = 0;
function ok($c, $w) { global $fail; if (!$c) { $fail++; echo "  FAIL  $w\n"; } }

/** A connection that answers nothing. Reaching it is the failure. */
class RezNoDb {
	public $touched = 0;
	public function query($sql) { $this->touched++; return false; }
	public function real_escape_string($s) { return $s; }
}

/** A battle in the shape dhcb_rez() reads. */
function rezb($opts = array()) {
	$foes = array();
	foreach (dhcb_bosses() as $i => $bz) {
		$foes[] = array('bossKey' => $bz['key'], 'name' => $bz['name'],
		                'hp' => isset($opts['foeHp']) ? $opts['foeHp'] : 0,
		                'maxHp' => 1000, 'hp0' => 1000, 'ko' => true);
	}
	if (isset($opts['oneUp'])) $foes[0]['hp'] = 500;
	$mine = array(array('ko' => isset($opts['allDown'])), array('ko' => true));
	return array(
		'foes' => $foes, 'mine' => $mine,
		'over' => isset($opts['over']) ? $opts['over'] : null,
		'turn' => 'foes', 'round' => 3, 'fx' => array(), 'log' => array(),
		'meta' => array('run_id' => isset($opts['noRun']) ? 0 : 77,
		                'attacker' => 5, 'day' => '2026-11-09',
		                'wave' => isset($opts['wave']) ? $opts['wave'] : 1,
		                'rez' => isset($opts['rez']) ? $opts['rez'] : 0,
		                'sent' => array('a' => 400, 'b' => 100),
		                'banked' => isset($opts['banked']) ? $opts['banked'] : 0),
	);
}

echo "\nit refuses before it ever reaches the database\n";
/*
 * EVERY ONE OF THESE IS A RUN THAT MUST END, NOT CONTINUE, and each must
 * be decided without a query -- a refusal that costs a round trip is a
 * refusal that runs on every move of every run on the platform.
 */
$cases = array(
	'the crew is down too, which is a loss and the one honest end to a run'
		=> array('allDown' => 1, 'over' => 'foes'),
	'every Fighter is KO, so there is nobody left to fight the next wave'
		=> array('allDown' => 1),
	'a boss is still standing, so this is not a cleared wave'
		=> array('oneUp' => 1),
	'the chain cap is spent'
		=> array('rez' => DHCB_REZ_MAX),
	'there is no run to resurrect into'
		=> array('noRun' => 1),
	/* A LOSS, CHECKED IN ITS OWN RIGHT. In practice over === 'foes' only
	   happens when every Fighter is already KO, so the standing-crew guard
	   below catches this too -- and did, which is why deleting this check
	   passed. Asserted separately so the explicit refusal stays explicit:
	   a verdict against the player must never be overturned by a feature
	   whose whole job is to overturn verdicts. */
	'the battle was already lost'
		=> array('over' => 'foes', 'standingAnyway' => 1),
);
foreach ($cases as $why => $opt) {
	$db = new RezNoDb();
	$b  = rezb($opt);
	/* allDown marks only the first Fighter; the fixture's second is always KO. */
	if (isset($opt['allDown'])) $b['mine'][0]['ko'] = true;
	if (isset($opt['standingAnyway'])) $b['mine'][0]['ko'] = false;
	$got = dhcb_rez($db, $b);
	ok($got === false, "dhcb_rez() resurrected when $why");
	ok($db->touched === 0, "dhcb_rez() queried the database before deciding that $why");
	ok(empty($b['fx']), "dhcb_rez() emitted a rez event when $why");
}

echo "\nboth waves are credited, damage and rounds\n";
/*
 * THE QUESTION THIS ANSWERS, asked after a week of real runs: "Are
 * players getting credited for rounds on both waves when taking the boss
 * crew down mid battle?"
 *
 * Executed rather than read. A connection that answers the three queries
 * dhcb_rez() makes on its way through lets the SUCCESS path run, and the
 * battle it leaves behind is inspected directly.
 */
class RezDb {
	public $asked = array();
	public function query($sql) {
		$this->asked[] = $sql;
		/* dhcb_week() */
		if (strpos($sql, ' AS w') !== false)  return new RezRows(array(array('w' => '2026-11-09')));
		if (strpos($sql, ' AS d') !== false)  return new RezRows(array(array('d' => '2')));
		/* dhcb_spawn()'s "is a wave standing" probe -- say yes, so it
		   stands nothing up and returns without writing. */
		if (strpos($sql, 'GROUP BY wave') !== false) {
			return new RezRows(array(array('wave' => '2', 'n' => '3', 'hp' => '9000')));
		}
		/* The next wave's bars. */
		if (strpos($sql, 'SELECT boss_key, health, max_health') !== false) {
			$out = array();
			foreach (dhcb_bosses() as $bz) {
				$out[] = array('boss_key' => $bz['key'], 'health' => '3000', 'max_health' => '3000');
			}
			return new RezRows($out);
		}
		return false;
	}
	public function real_escape_string($v) { return $v; }
}
class RezRows {
	private $r; private $i = 0;
	public function __construct($r) { $this->r = $r; }
	public function fetch_assoc() { return isset($this->r[$this->i]) ? $this->r[$this->i++] : null; }
	public $num_rows = 1;
}

$rb = rezb();                       /* every boss at 0, a Fighter standing */
$rb['mine'][0]['ko'] = false;
$rb['meta']['sent'] = array('a' => 400, 'b' => 100);
$rb['meta']['banked'] = 250;        /* an earlier segment, already banked */
$rb['round'] = 6;                   /* six rounds fought so far */
$rb['over'] = 'mine';               /* dhca_turn() called it the moment the bars emptied */

$rdb = new RezDb();
$went = dhcb_rez($rdb, $rb);
ok($went === true, 'the success path refused with every condition met');

/*
 * ROUNDS CARRY. They are counted in dhca_play() and nothing in the
 * resurrection touches them, so the figure the settle writes is the
 * whole run across every wave it crossed. Asserted because the question
 * was asked about a live week, not because it looked wrong.
 */
ok($rb['round'] === 6,
   'the round counter moved during the resurrection (' . $rb['round'] . '), so rounds are not the whole run');

/*
 * AND SO DOES DAMAGE, but only because it is BANKED. meta.sent is keyed
 * by boss_key and boss_key repeats every wave, so the new wave's ledger
 * would land on the old one's -- a chained run would report only the
 * segment it died on.
 */
ok((int) $rb['meta']['banked'] === 750,
   'the earlier segments bank to ' . $rb['meta']['banked'] . ', not 250 + 400 + 100 = 750');
ok($rb['meta']['sent'] === array(),
   'the ledger is not reset for the new wave, so the heal cap reads the previous one');
ok((int) $rb['meta']['wave'] === 2, 'the run did not advance to the next wave');
ok((int) $rb['meta']['rez'] === 1, 'the resurrection was not counted against the chain cap');
ok((int) $rb['meta']['waves'] === 1, 'waves_cleared was not incremented');

/* The verdict dhca_turn() reached is cleared, or the run ends anyway. */
ok($rb['over'] === null, 'the battle is still over, so the run ends on the frame the wave fell');
ok($rb['turn'] === 'mine', 'it is not the player\'s turn after the crew rises');

/* The board is the NEW wave, at full health and not knocked out. */
$rb_live = 0;
foreach ($rb['foes'] as $f) {
	if ((int) $f['hp'] === 3000 && (int) $f['hp0'] === 3000 && empty($f['ko'])) $rb_live++;
}
ok($rb_live === count(dhcb_bosses()),
   'only ' . $rb_live . ' of ' . count(dhcb_bosses()) . ' bosses came back standing at full health');
/* hp0 is what dhcb_finish() subtracts from, so a stale one would credit
   this run with damage the last wave took. */
ok((int) $rb['foes'][0]['hp0'] === 3000,
   'hp0 still points at the fallen wave, so the next segment measures from the wrong baseline');

/* And the client is told, with the wave it is rising to. */
$rb_fx = array();
foreach ($rb['fx'] as $fx) if (isset($fx['k']) && $fx['k'] === 'rez') $rb_fx[] = $fx;
ok(count($rb_fx) === 1, 'the resurrection emitted ' . count($rb_fx) . ' rez events, not 1');
ok(count($rb_fx) === 1 && (int) $rb_fx[0]['wave'] === 2,
   'the rez event names the wrong wave, so the hue and the bars disagree with the server');

echo "\na refusal leaves the battle exactly as it found it\n";
$db = new RezNoDb(); $b = rezb(array('oneUp' => 1)); $was = $b;
dhcb_rez($db, $b);
ok($b === $was, 'a refused resurrection still mutated the battle');

echo "\na boss that dies on the sync still makes a noise\n";
/*
 * Reported: a boss crew went down with none of the usual noise.
 *
 * dhca_hurt() emits 'ko' when the killing blow is this Crew's own, and
 * the client's handler is what plays the sound and greys the token. The
 * boss-mode sync -- which clamps the board to the shared bar -- marked a
 * boss dead with a FLAG and no event, so a boss that died there went
 * grey on the next repaint in silence. That covers a bar somebody else
 * drove to zero AND this Crew's own overkill trimmed by the clamp.
 */
$lib_sync = '';
foreach (token_get_all((string) file_get_contents(__DIR__ . '/dhcbosses-lib.php')) as $t) {
	if (is_array($t)) { if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) continue; $lib_sync .= $t[1]; }
	else $lib_sync .= $t;
}
ok(strpos($lib_sync, "array('k' => 'ko', 'side' => 'foes', 'i' => \$i)") !== false,
   'the sync marks a boss dead without emitting ko, so it dies silently and without its moment');
/* The SAME event dhca_hurt() sends, or the client needs a second handler. */
$eng = (string) file_get_contents(__DIR__ . '/dhcarena-engine.php');
ok(strpos($eng, "'k'=>'ko'") !== false,
   'the engine no longer emits ko, so the shape this is matching is gone');
/*
 * AND NOT TWICE. When the blow is this Crew's own, dhca_hurt() has
 * already set ko and emitted -- the guard above the new line is what
 * stops a second event, and a doubled ko would play the sound twice and
 * run the death twice.
 */
preg_match("~if \\(\\\$now <= 0\\) \\{(.*?)\\} elseif~s", $lib_sync, $m_ko);
$koBlk = count($m_ko) === 2 ? $m_ko[1] : '';
ok($koBlk !== '', 'the sync kill block could not be lifted');
ok($koBlk !== '' && strpos($koBlk, "if (!empty(\$b['foes'][\$i]['ko'])) continue;") !== false,
   'the already-dead guard is gone, so a boss killed by this Crew emits ko twice');
$p_guard = strpos($koBlk, "['ko'])) continue;");
$p_emit  = strpos($koBlk, "'k' => 'ko'");
ok($p_guard !== false && $p_emit !== false && $p_guard < $p_emit,
   'the ko event is emitted before the already-dead guard, so it fires twice on this Crew\'s own kill');

echo "\nthe ledger can be asked what actually happened\n";
/*
 * THE HARNESS PROVES THE RULES; ONLY THE LEDGER SAYS WHAT HAPPENED. A
 * run that chained has waves_cleared above zero and rounds spanning both
 * segments; one that ended at the kill has zero, which means dhcb_rez()
 * refused for one of its three reasons.
 */
$ab_src = (string) file_get_contents(__DIR__ . '/admin-dhcbosses.php');
ok(strpos($ab_src, 'FROM dhc_boss_runs r') !== false,
   'the Bosses admin page cannot show settled runs, so a chaining question has no evidence');
ok(strpos($ab_src, 'r.waves_cleared') !== false,
   'the runs panel does not read waves_cleared, which is the only column that says a run chained');
/*
 * AND IT SAYS SO WHEN THE COLUMN IS MISSING. The settle retries without
 * it, so an un-run migration costs the count and nothing else -- a panel
 * that quietly printed 0 for every row would look like an answer and be
 * the absence of one.
 */
ok(strpos($ab_src, "SHOW COLUMNS FROM dhc_boss_runs LIKE 'waves_cleared'") !== false,
   'the panel does not check the column exists, so a missing one reads as every run failing to chain');
ok(strpos($ab_src, 'ALTER TABLE dhc_boss_runs ADD COLUMN waves_cleared') !== false,
   'the panel reports the missing column without saying how to add it');
ok(strpos($ab_src, "'0 AS waves_cleared'") !== false,
   'the query names the column unconditionally, so the whole panel fails where it is absent');

echo "\nthe cap is a cap\n";
ok(DHCB_REZ_MAX >= 1, 'the chain cap is below one, so the feature can never fire');
ok(DHCB_REZ_MAX <= 3,
   'the chain cap is ' . DHCB_REZ_MAX . ', deep enough to push the server into '
   . round(dhcb_wave_pow(1 + DHCB_REZ_MAX), 2) . 'x-power bosses off one run');

echo "\nthe pieces the design depends on\n";
$lib = '';
foreach (token_get_all((string) file_get_contents(__DIR__ . '/dhcbosses-lib.php')) as $t) {
	if (is_array($t)) { if ($t[0] === T_COMMENT || $t[0] === T_DOC_COMMENT) continue; $lib .= $t[1]; }
	else $lib .= $t;
}
ok(strlen($lib) > 1000, 'the library could not be read, so the checks below pass on nothing');

/* THE LEDGER IS BANKED ON RESURRECTION. meta.sent is keyed by boss_key and
   boss_key repeats every wave, so without this the new wave's ledger lands
   on the old one's and a chained run reports only its last segment. */
/*
 * SCOPED TO dhcb_rez()'s OWN BODY. The reset of meta.sent is spelled
 * identically inside dhcb_commit(), which initialises it -- so a check
 * against the whole file passed with the reset deleted from the
 * resurrection, matching the other function's line instead.
 */
$rez_body = '';
if (preg_match('~function dhcb_rez\(\$conn, &\$b\) \{(.*?)\n\}~s', $lib, $m_rz)) $rez_body = $m_rz[1];
ok($rez_body !== '' && strlen($rez_body) > 800,
   'dhcb_rez() could not be lifted, so the checks below are reading nothing');

ok(strpos($rez_body, "\$b['meta']['banked'] = \$banked") !== false,
   'the ledger is not banked when the wave turns, so each segment overwrites the last');
ok(strpos($rez_body, "\$b['meta']['sent']   = array()") !== false,
   'meta.sent is not reset on resurrection, so the heal cap reads the previous wave');
ok(preg_match("~\\\$total\\s*\\+=\\s*isset\\(\\\$m\\['banked'\\]\\)~", $lib) === 1,
   'the settle ignores banked segments, so a chained run reports only the wave it died on');

/* THE COMMIT FOLLOWS THE CHAIN. dhcb_commit() targets WHERE wave = meta.wave,
   so advancing it is what makes the next segment write to the right rows. */
ok(strpos($rez_body, "\$b['meta']['wave']   = \$next") !== false,
   'the run stays on its old wave, so damage to the new one writes to the dead rows');

/* IT RUNS BEFORE THE OVER CHECK, or dhca_turn()'s verdict stands and the
   run ends on the frame the wave fell. */
$p_rez = strpos($lib, 'dhcb_rez($conn, $b)');
$p_chk = strpos($lib, 'dhca_check_over($b)');
ok($p_rez !== false && $p_chk !== false && $p_rez < $p_chk,
   'the resurrection runs after the over check, so the run ends before it can fire');
ok(strpos($rez_body, "\$b['over'] = null") !== false,
   'the resurrection never clears the verdict dhca_turn() already reached');

/* waves_cleared IS OPTIONAL AT RUNTIME. Naming a column that does not
   exist fails the statement, and losing the settle is far worse than
   losing a count. */
ok(substr_count($lib, 'UPDATE dhc_boss_runs SET $set_tail') === 2,
   'the settle names waves_cleared with no fallback, so a missing column loses the whole settle');

echo "\nthe client is handed what it needs to draw it\n";
$ui = (string) file_get_contents(__DIR__ . '/dhcarena.php');
ok(strpos($lib, "'k' => 'rez'") !== false, 'no rez event is emitted, so nothing animates');
ok(strpos($ui, "case 'rez':") !== false, 'the board has no rez handler, so the event is skipped');
/* THE CUE IS END-ALIGNED. Reversed sounds swell and CUT, and the cut is
   the landing -- starting them together puts five landings in one cue. */
ok(strpos($ui, 'REZ_LAYERS') !== false && strpos($ui, 'sfxReversed') !== false,
   'the resurrection cue is gone, or is no longer reversed');
ok(strpos($ui, 'var lead = REZ_LEN - full') !== false,
   'the cue layers are no longer end-aligned, so each one lands at its own time');
/*
 * THE CREW QUAKES WITH THE BOARD, AND IT STARTS DEAD.
 *
 * Two reports, both about the same thing: the bars repainted after the
 * board animation finished, so the characters read as reloading rather
 * than as the thing shaking the board; and the preview began from a live
 * crew, so there was no death to come back from.
 */
ok(strpos($ui, "re.classList.add('quaking')") !== false,
   'the crew does not quake with the board, so it reads as reloading after the shake');
ok(preg_match('~\.arena-wrap \.tok\.quaking\{animation:tokQuake ~', $ui) === 1,
   'the token quake keyframes are gone');
ok(preg_match('~\.arena-wrap \.tok\.quaking\.hard\{animation:tokQuakeHard ~', $ui) === 1,
   'the quake does not escalate, so the crew shakes evenly while the board builds');
/* On the SAME beat as the board, inside the same timer. */
preg_match('~bw\.classList\.add\(hard \? .shake-hard. : .shake.\);(.*?)\}, Math\.round~s', $ui, $m_beat);
ok(count($m_beat) === 2 && strpos($m_beat[1], "re.classList.add('quaking')") !== false,
   'the crew quake is not on the same beat as the board shake, so the two drift apart');

/* IT STARTS FROM THE DEAD STATE. .tok.ko is the grey and has been since
   long before this feature -- the preview has to put itself into it. */
ok(strpos($ui, 'rt.ko = true;') !== false,
   'the resurrection does not begin from the dead state, so there is nothing to come back from');
ok(strpos($ui, "re.classList.add('rez-flash')") !== false,
   'nothing flashes at the landing, so the moment passes rather than arrives');
ok(preg_match('~@keyframes tokRezFlash\{~', $ui) === 1, 'the flash keyframes are gone');
/* AND THE SEQUENCE ENDS ON THE ARRIVAL, not on another jolt. There was a
   shakeBoard() after the flash, which ended the whole thing on a beat
   belonging to the build. */
preg_match('~bw\.classList\.add\(.rez-land.\);(.*?)\}, span\);~s', $ui, $m_land);
$land = count($m_land) === 2 ? $m_land[1] : '';
ok($land !== '', 'the landing block could not be lifted');
ok($land !== '' && strpos($land, 'shakeBoard()') === false,
   'the landing shakes the board again after the flash, so the sequence ends on a jolt');

/* A BOSS DOES NOT COME APART. The collapse takes a Fighter to pieces
   trait by trait, which on one flat picture slides a rectangle off at an
   angle and leaves its jagged edge hanging. `art` is non-empty only for
   a boss -- the client already short-circuits on it elsewhere. */
ok(strpos($ui, "if (f && f.art) { flashTok(f, 'big'); return; }") !== false,
   'a boss still runs the trait-by-trait collapse, which looks wrong on a single image');
preg_match('~function killAnim\(f\)\{(.*?)\n\}~s', $ui, $m_ka);
$ka = count($m_ka) === 2 ? $m_ka[1] : '';
ok($ka !== '' && strpos($ka, 'f.art') < strpos($ka, "e.classList.add('dying')"),
   'the boss check comes after the collapse starts, so it runs anyway');

/* transform and filter only; no layout property on any frame. */
foreach (array('tokQuake', 'tokQuakeHard', 'tokRezFlash') as $kf_name) {
	preg_match('~@keyframes ' . $kf_name . '\{(.*?)\n\}~s', $ui, $m_k);
	$kf = count($m_k) === 2 ? $m_k[1] : '';
	ok($kf !== '', $kf_name . ' could not be lifted');
	foreach (array('left:', 'top:', 'width:', 'height:', 'margin') as $thrash) {
		ok($kf !== '' && strpos($kf, $thrash) === false,
		   $kf_name . ' animates ' . $thrash . ', which is a layout thrash on every frame');
	}
}
ok(preg_match('~prefers-reduced-motion: reduce\)\{\s*\.arena-wrap \.tok\.quaking,~s', $ui) === 1,
   'the crew quake ignores prefers-reduced-motion');

/*
 * THE WEEK'S CREWS ARE NOT ON SCREEN WHILE YOU PLAY.
 *
 * That panel is a boss-mode block emitted AFTER #arenaSetup closes, so
 * openBattle()'s `setup.style.display = "none"` never reached it. It
 * stayed above the board, and the board is further down the document --
 * so starting a run meant scrolling past a week of other people's Crews
 * to reach your own turn.
 *
 * Asserted OUTSIDE any media query: the .playing rules that hide the
 * heading and the DHC strip are inside the phone block, and this one is
 * about a desktop scroll.
 */
$ui_nomedia = preg_replace('~@media[^{]*\{(?:[^{}]|\{[^{}]*\})*\}~s', '', $ui);
ok(strpos($ui_nomedia, '.arena-wrap.playing .a-feed{display:none}') !== false,
   "the week's Crews stay on screen during a run, above the board, forcing a scroll to reach it");

/*
 * THE HUE HOLDS AT THE LAST STEP past wave 5, and all three places that
 * decide it have to agree: dhcb_wave_hue() for the share card and the
 * Discord embed, the panel's data-wave, and the resurrection handler.
 *
 * This was WRAPPING, and the first week to reach wave 6 showed why that
 * is wrong -- the deepest the week had ever gone came back in wave 1's
 * colours. Executed rather than matched, so the next rewrite has to stay
 * correct rather than stay recognisable.
 */
for ($hw = 1; $hw <= 20; $hw++) {
	$want = min(4, $hw - 1) * 72;
	ok(dhcb_wave_hue($hw) === $want,
	   'dhcb_wave_hue(' . $hw . ') is ' . dhcb_wave_hue($hw) . 'deg, not ' . $want . 'deg');
}
ok(dhcb_wave_hue(20) === dhcb_wave_hue(5),
   'wave 20 does not wear wave 5\'s colour, so the series wraps again somewhere');
ok(dhcb_wave_hue(6) !== dhcb_wave_hue(1),
   'wave 6 is back to wave 1\'s colour, so the deepest the week has gone looks like the shallowest');
ok(strpos($ui, 'Math.min(5, Math.max(1, e.wave))') !== false,
   'the resurrection handler no longer caps the hue, so a rez into wave 6 lands on wave 1 colours');
ok(strpos($ui, 'data-wave="<?php echo min(5, max(1, (int)$wv)); ?>"') !== false,
   'the panel no longer caps the hue the same way dhcb_wave_hue() does');
/*
 * THE PREVIEW LIVES ON THE BOARD IT ANIMATES.
 *
 * The first one was a separate admin page that iframed dhcarena.php --
 * which is the Arena LANDING page, a Crew picker with no board on it, so
 * it previewed a crew picker. Same lesson admin-chest.php already
 * records: a reveal that only happens inside a live board has to be
 * previewed inside one.
 */
ok(strpos($ui, 'window.DHCA_PLAY_FX') !== false,
   'the timeline player is not exposed, so the preview can only mock the animation');
/*
 * THE BUTTON IS KEPT, AND IT IS OFF.
 *
 * The sound and the animation are settled, so the control is one nobody
 * needs to see -- but deleting it would mean rediscovering, next time
 * either changes, why it has to live on a live board at all (practice
 * deals Fighters, and a resurrection against Fighters shows nothing).
 * DHCB_REZ_PREVIEW turns it back on.
 */
ok(strpos($ui, "id=\"rezPrev\"") !== false,
   'the in-game rez preview button is gone, so turning it back on means rebuilding it -- and '
 . 'rediscovering why it cannot live on a practice board');
ok(strpos($ui, 'DHCB_REZ_PREVIEW') !== false,
   'the preview is no longer behind its switch, so it is either always on or always gone');
ok(strpos($ui, '$IS_BOSS && defined(\'DHCB_REZ_PREVIEW\') && DHCB_REZ_PREVIEW') !== false,
   'the switch is not ANDed with boss mode, so the control can appear where there is no boss '
 . 'to resurrect');
ok(strpos($ui, 'adminIsSuper()') !== false,
   'the admin check is gone. The constant decides whether the control exists at all; the '
 . 'check decides who it exists for, and both are wanted');
/* And it is off, which is the state asked for. */
require_once __DIR__ . '/dhcbosses-lib.php';
ok(defined('DHCB_REZ_PREVIEW') && DHCB_REZ_PREVIEW === false,
   'the rez preview is switched on. It was turned off deliberately -- the sound and the '
 . 'animation are settled, and it is a control on the boss panel that nobody needs');
ok(!is_file(__DIR__ . '/admin-bossrez-preview.php'),
   'admin-bossrez-preview.php is back; it iframed the Arena landing page, which has no board');

/*
 * NO PRACTICE BOARD. Practice deals two random CREWS, so its foes are
 * Fighters with Fighter art -- the resurrection repaints foe tokens and
 * turns the boss colourway, and against Fighters that is a shake and a
 * sound with nothing that looks like a boss getting up. A preview of the
 * wrong thing is worse than no preview.
 */
ok(strpos($ui, "id=\"bossPrac\"") === false,
   'the practice board button is back; practice deals Fighters, so it cannot preview a boss rising');

/*
 * AND THE PREVIEW MUST NOT CLOBBER THE BOARD. playTimeline()'s finish()
 * ends with `S = state`, so handing it null nulled the live board: the
 * second press did nothing because S.foes was gone, and on a real run it
 * would have taken the battle down with it.
 */
ok(strpos($ui, 'playTimeline(fx || [], S, function () {})') !== false,
   'DHCA_PLAY_FX passes something other than S as the state, and finish() assigns it over the live board');
ok(strpos($ui, 'playTimeline(fx || [], null') === false,
   'DHCA_PLAY_FX passes null as the state again, which nulls S on the first preview');
/* It must not reach the server: a preview that commits is not a preview. */
preg_match('~var pv = document\.getElementById\(.rezPrev.\);(.*?)\n\}\)\(\);~s', $ui, $m_pv);
$pv = count($m_pv) === 2 ? $m_pv[1] : '';
ok($pv !== '', 'the rez preview handler could not be lifted');
ok($pv !== '' && strpos($pv, 'fetch(') === false && strpos($pv, 'XMLHttpRequest') === false,
   'the rez preview calls the server, so looking at the animation can change the week');

echo "\n" . ($fail ? "$fail FAILED\n" : "all good\n");
exit($fail ? 1 : 0);
