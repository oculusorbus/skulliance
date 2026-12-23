<?php
/**
 * dhcarena-feed-harness.php -- CLI only. Stubbed connection, no database.
 *
 * REQUESTED: "a 2 column row below the current row. 1 for Outgoing and 1
 * for Incoming that shows recent battles... the battles should show the
 * player's fighters and the opponents fighters with images grayed out when
 * a fighter fell during battle... With load more buttons."
 *
 * WHY THIS IS RUN AND NOT READ. Every way of getting this wrong produces a
 * feed full of real battles that is simply about the wrong people:
 *
 *   THE SIDES ARE NOT SYMMETRICAL. On the outgoing feed I am the attacker,
 *   which is side 1 in dhc_arena_battle_fighters; on the incoming feed I am
 *   the defender, side 2. Both flip together with the column being matched
 *   against my user id, and swapping either one draws the OTHER player's
 *   Crew as mine. Nothing errors. The row still has six Fighters, a name
 *   and a result.
 *
 *   AND THE RESULT FLIPS WITH IT. dhc_arena_battles.outcome is 1 for the
 *   attacker and 2 for the defender, so a won/lost read that ignores the
 *   side reports every incoming battle backwards -- which, on the column
 *   the player has never seen before, nobody could contradict.
 *
 * So both are driven from fabricated rows where the right answer is known.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } }

require_once __DIR__ . '/harness-strip.php';
require_once __DIR__ . '/dhcarena-lib.php';

/* ---------- a connection that answers the two queries, and remembers them -- */
class AFRes {
	private $r; private $i = 0; public $num_rows = 0;
	public function __construct($rows) { $this->r = $rows; $this->num_rows = count($rows); }
	public function fetch_assoc() { return isset($this->r[$this->i]) ? $this->r[$this->i++] : null; }
}
class AFConn {
	public $battles = array();      // rows for dhc_arena_battles
	public $parts   = array();      // rows for dhc_arena_battle_fighters
	public $sql     = array();      // every statement, so the WHERE can be read
	public function real_escape_string($s) { return addslashes((string)$s); }
	public function query($q) {
		$this->sql[] = $q;
		if (strpos($q, 'FROM dhc_arena_battles') !== false) return new AFRes($this->battles);
		if (strpos($q, 'FROM dhc_arena_battle_fighters') !== false) return new AFRes($this->parts);
		return new AFRes(array());
	}
	/** The statement that read one of the two tables. */
	public function stmt($needle) {
		foreach ($this->sql as $q) if (strpos($q, $needle) !== false) return $q;
		return '';
	}
}

/** A participant row as the LEFT JOIN returns it. */
function af_part($bid, $side, $rank, $fell, $dealt, $serial = 100, $traits = '{"head":"a"}') {
	return array('battle_id' => $bid, 'side' => $side, 'fell' => $fell ? 1 : 0,
	             'dealt' => $dealt, 'rank' => $rank,
	             'serial' => $serial, 'name' => null, 'traits' => $traits);
}
/** A battle row as the query returns it. */
function af_battle($id, $outcome, $foe = 9, $age = 120) {
	return array('id' => $id, 'outcome' => $outcome, 'rounds' => 11,
	             'started_at' => '2026-12-23 09:00:00', 'ended_at' => '2026-12-23 09:04:00',
	             'foe_id' => $foe, 'foe_name' => 'rival' . $foe,
	             'foe_discord' => null, 'foe_avatar' => null, 'age' => $age);
}

/* ME is 7. In battle 50 I attacked and won; in battle 51 I was attacked and
   lost. Both are in both fixtures, so a feed that reads the wrong column
   would still return rows -- which is the point. */
$MINE_T = '{"head":"mine"}';
$FOE_T  = '{"head":"theirs"}';

echo "the outgoing feed is the battles I started, with MY Crew first\n";
$c = new AFConn();
$c->battles = array(af_battle(50, 1));
$c->parts = array(
	af_part(50, 1, 0, false, 900, 101, $MINE_T), af_part(50, 1, 1, true,  80, 102, $MINE_T),
	af_part(50, 1, 2, true,    0, 103, $MINE_T),
	af_part(50, 2, 0, true,   40, 201, $FOE_T),  af_part(50, 2, 1, true,  10, 202, $FOE_T),
	af_part(50, 2, 2, true,    0, 203, $FOE_T));
$out = dhca_recent_battles($c, 7, 'out');
ok(count($out['rows']) === 1, 'the outgoing feed returned ' . count($out['rows']) . ' battles');
$r = $out['rows'][0];
ok(strpos($c->stmt('FROM dhc_arena_battles'), 'b.attacker_id = 7') !== false,
   'the outgoing feed does not match MY id against attacker_id, so it is listing battles '
 . 'somebody else started');
ok(count($r['mine']) === 3 && count($r['theirs']) === 3,
   'the Crews did not split three and three');
ok($r['mine'][0]['traits'] === $MINE_T,
   'the outgoing feed shows the OPPONENT\'s Crew as mine. Side 1 is the attacker and on this '
 . 'feed that is me -- swap it and the row still has six Fighters, a name and a result, and '
 . 'is about the wrong people');
ok($r['theirs'][0]['traits'] === $FOE_T, 'the opponent Crew is not the opponent\'s');
ok($r['won'] === true,
   'a battle I started and won (outcome 1, the attacker) is not reported as a win');
ok($r['live'] === false, 'a finished battle is reported as still running');

echo "\nthe incoming feed is the battles sent at me, and MY Crew is still first\n";
$c2 = new AFConn();
$c2->battles = array(af_battle(51, 1));     /* outcome 1 = the ATTACKER won = I lost */
$c2->parts = array(
	af_part(51, 1, 0, false, 900, 201, $FOE_T),  af_part(51, 1, 1, false, 80, 202, $FOE_T),
	af_part(51, 1, 2, true,    0, 203, $FOE_T),
	af_part(51, 2, 0, true,   40, 101, $MINE_T), af_part(51, 2, 1, true, 10, 102, $MINE_T),
	af_part(51, 2, 2, true,    0, 103, $MINE_T));
$in = dhca_recent_battles($c2, 7, 'in');
ok(count($in['rows']) === 1, 'the incoming feed returned no battle');
$r2 = $in['rows'][0];
ok(strpos($c2->stmt('FROM dhc_arena_battles'), 'b.defender_id = 7') !== false,
   'the incoming feed does not match MY id against defender_id, so it is showing the same '
 . 'battles as the outgoing one');
ok($r2['mine'][0]['traits'] === $MINE_T,
   'the incoming feed shows the attacker\'s Crew as mine. On this side I am the DEFENDER, '
 . 'which is side 2 -- and this is the column nobody has ever seen, so nothing would '
 . 'contradict it');
ok($r2['theirs'][0]['traits'] === $FOE_T, 'the attacker\'s Crew is not shown as theirs');
ok($r2['won'] === false,
   'outcome 1 is the ATTACKER winning, so on the incoming feed it is a LOSS. Reading the '
 . 'outcome without the side reports every one of these backwards');
/* And the mirror, or the check above passes on a function that always says lost. */
$c3 = new AFConn();
$c3->battles = array(af_battle(52, 2));
$c3->parts = array(af_part(52, 2, 0, false, 10, 101, $MINE_T));
$r3 = dhca_recent_battles($c3, 7, 'in');
ok($r3['rows'][0]['won'] === true,
   'outcome 2 on the incoming feed is the defender -- me -- winning, and it is reported as '
 . 'a loss');
/* A battle still open is neither. */
$c4 = new AFConn();
$c4->battles = array(af_battle(53, 0));
$c4->parts = array();
$r4 = dhca_recent_battles($c4, 7, 'out');
ok($r4['rows'][0]['won'] === null && $r4['rows'][0]['live'] === true,
   'a battle still being played is scored as a loss, which is a defeat the player has not '
 . 'had yet');

echo "\nload more pages on an id, not an offset\n";
/*
 * A battle finishing while somebody reads page one shifts every OFFSET by
 * one, so page two repeats a row and skips another -- and only the repeat
 * is visible, which makes the skip look like it never happened. The
 * incoming column especially: those battles are fought while you are not
 * looking.
 */
$c5 = new AFConn();
$c5->battles = array(af_battle(40, 1), af_battle(39, 1));
$c5->parts = array();
dhca_recent_battles($c5, 7, 'out', 8, 41);
$q5 = $c5->stmt('FROM dhc_arena_battles');
ok(strpos($q5, 'b.id < 41') !== false,
   'the cursor is not applied, so Load more hands back the page that is already on screen');
ok(stripos($q5, 'OFFSET') === false,
   'the feed pages on OFFSET. A battle finishing between two clicks then repeats one row and '
 . 'silently drops another');
ok(strpos($q5, 'ORDER BY b.id DESC') !== false,
   'the feed is not ordered newest first, so "recent battles" is whatever order the rows '
 . 'came back in and the cursor means nothing');
/* ONE ROW MORE THAN ASKED FOR is how `more` is known. */
$c6 = new AFConn();
$c6->battles = array(af_battle(40,1), af_battle(39,1), af_battle(38,1));
$c6->parts = array();
$p = dhca_recent_battles($c6, 7, 'out', 2);
ok(count($p['rows']) === 2,
   'the probe row used to detect another page was rendered as a battle, so every page shows '
 . 'one row too many and the next page repeats it');
ok($p['more'] === true, 'there is another page and the button to reach it is not offered');
ok(strpos($c6->stmt('FROM dhc_arena_battles'), 'LIMIT 3') !== false,
   'the query does not ask for one row beyond the page, so `more` cannot be known without a '
 . 'second count over a table that only grows');
$c7 = new AFConn();
$c7->battles = array(af_battle(40,1), af_battle(39,1));
$c7->parts = array();
$p2 = dhca_recent_battles($c7, 7, 'out', 2);
ok($p2['more'] === false,
   'the last page still offers Load more, which answers with nothing and looks broken');

echo "\nboth Crews are drawn, and a Fighter that fell is greyed\n";
$html = dhca_battle_rows_html($out['rows'], 'dhc/web');
ok(substr_count($html, 'a-rf') === 6,
   'a row draws ' . substr_count($html, 'a-rf') . ' Fighters, not the six that fought. The '
 . 'whole row is the comparison between the two Crews');
ok(substr_count($html, 'a-btcrew mine') === 1 && substr_count($html, 'a-btcrew theirs') === 1,
   'the two Crews are not marked, so nothing says which three are yours');
ok(strpos($html, 'a-btcrew mine') < strpos($html, 'a-btcrew theirs'),
   'the opponent\'s Crew is drawn before yours. Yours reads first in BOTH columns -- the '
 . 'question is what you fielded, not what the ledger calls you');
/*
 * THE GREYING IS THE FEATURE. Four of the six in this fixture fell, and
 * .a-rf.fell is what greys them.
 */
ok(substr_count($html, 'class="a-rf fell"') === 5,
   'the fallen Fighters are not marked, so a wipe and a clean sweep look identical -- which '
 . 'is the one thing the row exists to show at a glance');
ok(strpos($html, 'a-rf"') !== false, 'the Fighter that survived is greyed too');
ok(substr_count($html, 'data-serial') === 6, 'the tiles cannot be opened in the panel');
ok(substr_count($html, '<img') === 6,
   'the Fighters are not drawn from their trait layers, so the row is six empty squares');

echo "\na Fighter disassembled after the battle, and a Crew that predates the ledger\n";
/*
 * dhcf_delete_fighter() is a REAL delete and the participant row outlives
 * the Fighter, so this is an ordinary state. Skipping it would draw a Crew
 * of two in a game where a Crew is always three -- the same bug the Bosses
 * feed had.
 */
$c8 = new AFConn();
$c8->battles = array(af_battle(60, 1));
$c8->parts = array(
	af_part(60, 1, 0, true, 10, null, null),
	af_part(60, 1, 1, false, 20, 105, $MINE_T),
	af_part(60, 2, 0, true, 5, 205, $FOE_T));
$g = dhca_recent_battles($c8, 7, 'out');
ok($g['rows'][0]['mine'][0]['gone'] === true,
   'a Fighter deleted since the battle is not flagged, so it is labelled with a serial that '
 . 'no longer exists');
$gh = dhca_battle_rows_html($g['rows'], 'dhc/web');
ok(substr_count($gh, 'a-rf') === 6,
   'the row draws ' . substr_count($gh, 'a-rf') . ' tiles. A Crew is always three a side: a '
 . 'disassembled Fighter still gets its square, and so does a battle fought before the '
 . 'participant ledger existed');
ok(substr_count($gh, 'a-rf fell gone') === 1 || substr_count($gh, 'gone') >= 1,
   'the disassembled Fighter is not drawn as gone');
ok(substr_count($gh, 'a-rf pending') === 3,
   'a battle with fewer than three recorded a side is not padded out, so its row is narrower '
 . 'than its neighbours and the "vs" stops lining up down the column');
ok(substr_count($gh, 'data-serial') === 2,
   'a tile with no Fighter behind it still offers a panel to open');

echo "\nhow long ago, asked of the database and not of PHP\n";
/*
 * NOT activity_ago(). dhca_crew() records the reason in full: nothing here
 * calls date_default_timezone_set(), so PHP reads php.ini's UTC while MySQL
 * takes the host's zone, which is BEHIND it -- a row written by MySQL NOW()
 * reads about four and a half hours in the past against the web server's
 * clock. A battle fought a minute ago would say "4 hours ago", consistently
 * enough to look deliberate.
 */
$lib = harness_strip_comments((string)@file_get_contents(__DIR__ . '/dhcarena-lib.php'));
ok(strpos($lib, 'TIMESTAMPDIFF(SECOND,') !== false,
   'the age of a battle is not computed in SQL, so it is being measured with PHP\'s clock '
 . 'against a timestamp MySQL wrote -- and those two are hours apart on this host');
ok(strpos($lib, 'activity_ago(') === false,
   'the feed uses activity_ago(), which does time() - strtotime() across that same gap');
ok(dhca_ago_secs(10) === 'just now' && dhca_ago_secs(-30) === 'just now',
   'a battle fought seconds ago, or a clock a little ahead, does not read as just now');
ok(dhca_ago_secs(59) === 'just now' && dhca_ago_secs(60) === '1m ago',
   'the minute boundary is wrong');
ok(dhca_ago_secs(3599) === '59m ago' && dhca_ago_secs(3600) === '1h ago',
   'the hour boundary is wrong');
ok(dhca_ago_secs(86399) === '23h ago' && dhca_ago_secs(86400) === '1d ago',
   'the day boundary is wrong');
ok(dhca_ago_secs(2592000) === '1mo ago', 'a battle a month old does not say so');

echo "\nnobody can ask for somebody else's battles\n";
$ep = harness_strip_comments((string)@file_get_contents(__DIR__ . '/ajax/dhcarena-feed.php'));
ok($ep !== '', 'the endpoint could not be read');
ok(strpos($ep, "\$_GET['side'] === 'in'") !== false && strpos($ep, "'out'") !== false,
   'the side is not narrowed to the two it can be, so a value from the query string reaches '
 . 'the statement that picks which column to match');
ok(strpos($ep, '$_GET[\'user') === false && strpos($ep, 'defender\']') === false,
   'the endpoint takes a user from the request. The feed is always the signed-in player\'s '
 . 'own, read from the session');
ok(strpos($ep, "\$_SESSION['userData']['user_id']") !== false,
   'the endpoint does not read the player from the session');
ok(strpos($ep, 'dhca_battle_rows_html(') !== false,
   'the endpoint builds its own markup instead of calling the renderer the page used, so a '
 . 'row loaded by the button drifts from the rows above it');
ok(strpos($ep, 'array_merge((array)$_SESSION, $ck)') !== false,
   'the SessionCookie restore does not merge. A raw assign here can wipe another page\'s '
 . 'session state -- see MAINTENANCE.md');
ok(strpos($ep, 'dhc_json(array(\'ok\' => false') !== false
   && strpos($ep, "include '../skulliance.php'") > strpos($ep, "dhc_json(array('ok' => false"),
   'the guest answer comes after skulliance.php, which 302s to error.php -- fetch() follows '
 . 'it into HTML and the browser reports a network error for a login state');
ok(strpos($ep, 'dhca_art_root(') !== false,
   'the endpoint resolves the art directory itself rather than through the shared lookup. '
 . 'The first draft listed two of the four candidates, which on a server using either of the '
 . 'other two draws Crews on the page and blank tiles after a click');

echo "\nthe page draws the pair, and the Fighter panel reaches both columns\n";
$pg  = (string)@file_get_contents(__DIR__ . '/dhcarena.php');
$pgc = harness_strip_comments($pg);
ok(strpos($pgc, 'class="a-duo"') !== false, 'the two-column row is not on the page');
/* `1fr` FOLLOWED BY A SEPARATOR, not at the end of the rule -- the one-column
   value sits mid-declaration, and `1fr 1fr` would match a looser pattern. */
ok(preg_match('~\.arena-wrap \.a-duo\{[^}]*grid-template-columns:1fr[;}]~', $pgc) === 1,
   'the pair has no single-column fallback, so on a phone it is two columns of six Fighters '
 . 'in half a screen each');
ok(preg_match('~@media \(min-width:760px\)\{ \.arena-wrap \.a-duo\{grid-template-columns:1fr 1fr~', $pgc) === 1,
   'the pair never becomes two columns, which is what was asked for');
ok(strpos($pgc, "dhca_recent_battles(\$conn, \$user_id, 'out')") !== false
   && strpos($pgc, "dhca_recent_battles(\$conn, \$user_id, 'in')") !== false,
   'the page does not read both sides');
/*
 * TWO GUARDS, AND THE FIRST ONE IS THE EXPENSIVE ONE. A loose search for
 * the condition matched the MARKUP guard and passed while the DATA guard
 * was gone -- caught by mutation. Without it the boss page runs both feed
 * queries on every load for a pair of columns it never draws.
 */
ok(preg_match('~if \(!\$IS_BOSS && \$user_id\)\s*\{\s*\$dhca_out = dhca_recent_battles~', $pgc) === 1,
   'the two feeds are read before anything checks the page mode, so the boss page runs both '
 . 'queries on every load for columns it does not draw');
ok(preg_match('~if \(!\$IS_BOSS && \$user_id && \(\$dhca_out~', $pgc) === 1,
   'the pair is drawn for a guest or on the boss page, where there are no battles of your '
 . 'own to list');
ok(strpos($pgc, 'dhca_battle_rows_html($rows, $ART)') !== false,
   'the page renders its first page by its own rules rather than through the shared '
 . 'renderer');
/*
 * THE FIGHTER PANEL BINDING. It was document.querySelector('.a-feed') --
 * the FIRST feed on the page -- which was fine while the boss feed was the
 * only one. On the Arena page that feed does not exist at all, and these
 * two do; and rows arriving from Load more were never in the document when
 * it ran.
 */
ok(strpos($pgc, "var feed = document.querySelector('.a-feed');") === false,
   'the Fighter panel is still bound to the first .a-feed on the page. On the Arena there '
 . 'is no boss feed, so it binds nothing -- and a row loaded by the button was not in the '
 . 'document when it ran either');
ok(preg_match("~document\.addEventListener\('click'.*?closest\('\.a-feed'\)~s", $pgc) === 1,
   'nothing delegates the Fighter panel from the document, so the new columns cannot open '
 . 'one');
/*
 * THE TWO CREWS ARE SPREAD TO THE TWO ENDS of the row and the separator
 * falls between them. Pulling the opponent right with margin-left:auto put
 * the "vs" hard against YOUR three with the whole gap after it, which reads
 * as a label on your Crew rather than as the line between two sides. Seen
 * at 609px, which is what one of these columns is on a laptop.
 */
ok(preg_match('~\.arena-wrap \.a-btcrews\{[^}]*justify-content:space-between~s', $pgc) === 1,
   'the two Crews are packed to one side instead of spread, so the separator sits against '
 . 'yours and reads as a label on it');
ok(strpos($pgc, "fetch('ajax/dhcarena-feed.php?side=") !== false,
   'the Load more button is not wired to the endpoint');
ok(strpos($pgc, "btn.getAttribute('data-last')") !== false,
   'the button does not send a cursor, so every click asks for the first page again');
ok(strpos($pgc, 'class="btn a-feedmore a-btmore"') !== false,
   'there is no Load more button on these feeds');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
