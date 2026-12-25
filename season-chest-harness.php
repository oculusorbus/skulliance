<?php
/**
 * season-chest-harness.php -- the holiday chests, RUN rather than read.
 *
 * REQUESTED, over several passes: a Christmas chest packed with diamond,
 * items, weapons and armor for anyone who visits on the day, hued for
 * the holiday, linking to the Yearly Recap -- then a gold one for New
 * Year, then "a chest for every major holiday... Valentines day, st
 * patricks, easter, halloween, thanksgiving... Independence day", each
 * with "like a week's timeframe to claim", and admin previews for all.
 *
 * WHY THIS IS RUN. A holiday feature is the worst thing in a codebase to
 * get wrong: unobservable for 51 weeks and unrepeatable on the one that
 * matters. Every way of getting it wrong is silent:
 *
 *   PAYING TWICE. mysqli_report is OFF, so a duplicate-key insert
 *   returns false rather than throwing. A claim written as "SELECT then
 *   pay" has a window between the two, and the failure mode is handing
 *   out a thousand DIAMOND again on a double tap.
 *
 *   TWO WINDOWS OVERLAPPING. season_active() returns the first match, so
 *   the loser simply never appears. With eight holidays and more to
 *   come, this is the mistake the calendar invites.
 *
 *   A CHEST THAT IS NOT THE HOLIDAY. The source art is GREYSCALE, so the
 *   obvious hue-rotate() does nothing at all to it. It still renders; it
 *   is just a black chest, and nobody finds out until the day.
 *
 *   A PREVIEW THAT LIES. The whole point of the admin page is to see the
 *   real thing; a preview with its own payload can promise what the
 *   chest does not hold.
 *
 *   php season-chest-harness.php
 */

$fails = 0;
function ok($cond, $what) {
	global $fails;
	if (!$cond) { $fails++; echo "FAIL  $what\n"; }
}

require_once __DIR__ . '/lib/season-chest.php';

$lib   = (string) file_get_contents(__DIR__ . '/lib/season-chest.php');
$body  = (string) file_get_contents(__DIR__ . '/season-chest-body.php');
$shell = (string) file_get_contents(__DIR__ . '/season-chest.php');
$ajax  = (string) file_get_contents(__DIR__ . '/ajax/season-claim.php');
$admin = (string) file_get_contents(__DIR__ . '/admin-season.php');
$head  = (string) file_get_contents(__DIR__ . '/header.php');

$EV = season_events();

/*
 * A CONNECTION MADE OF STRING, so the resolution path can be DRIVEN.
 *
 * Everything that decides whether a member sees a chest -- season_claimed,
 * season_anniversary, season_for_user -- takes $conn, so grepping was the
 * only thing on offer and grepping is what let the anniversary chest ship
 * dead: season_claimed() required the key to be in the registry, which
 * `anniv2027` never is, so it answered "already claimed" for every member
 * every time and the chest could not appear for anybody. It rendered
 * perfectly. It simply never ran.
 *
 * This answers the four queries the library makes and nothing else.
 */
class SeasonFakeRes {
	public $num_rows; private $rows;
	public function __construct($rows) { $this->rows = $rows; $this->num_rows = count($rows); }
	public function fetch_assoc() { return array_shift($this->rows); }
}
class SeasonFakeConn {
	public $affected_rows = 1;
	public $error = '';
	public $joined = '2023-03-05 10:00:00';
	public $taken  = array();      /* event keys already claimed */
	public $gear   = true;         /* is there anything in the catalogue? */
	public $log    = array();
	public function real_escape_string($s) { return addslashes($s); }
	public function query($sql) {
		$this->log[] = $sql;
		if (strpos($sql, 'FROM season_chest') !== false) {
			preg_match("/event = '([^']*)'/", $sql, $m);
			$k = isset($m[1]) ? $m[1] : '';
			return new SeasonFakeRes(in_array($k, $this->taken, true) ? array(array('id' => 1)) : array());
		}
		if (strpos($sql, 'date_created FROM users') !== false) {
			return new SeasonFakeRes(array(array('date_created' => $this->joined)));
		}
		if (strpos($sql, 'FROM realms') !== false) return new SeasonFakeRes(array());
		if (preg_match('/FROM (weapons|armor)/', $sql, $m)) {
			if (!$this->gear) return new SeasonFakeRes(array());
			preg_match('/level = (\d+)/', $sql, $lv);
			$t = isset($lv[1]) ? (int) $lv[1] : 1;
			return new SeasonFakeRes(array(array('id' => 90 + $t, 'name' => 'Test Blade ' . $t, 'level' => $t)));
		}
		if (strpos($sql, 'SHOW TABLES') !== false) return new SeasonFakeRes(array(array('t' => 'season_chest')));
		return new SeasonFakeRes(array());
	}
}

echo "the calendar\n";
ok(count($EV) >= 8, 'there are only ' . count($EV) . ' holidays in the registry');
/* THE DAY ITSELF, AND A WEEK TO CLAIM IT. */
foreach ($EV as $k => $e) {
	$a = strtotime($e['opens']); $b = strtotime($e['closes']);
	ok($a && $b, "$k has a window that cannot be parsed, so it never opens");
	if (!$a || !$b) continue;
	$days = ($b - $a) / 86400;
	ok($days >= 6.5 && $days <= 9,
	   "$k is claimable for " . round($days, 1) . ' days. The brief was about a week -- '
	 . 'shorter and somebody who logs in at weekends loses theirs');
	ok(date('H:i:s', $a) === '00:00:00',
	   "$k does not open at midnight, so it arrives partway through its own holiday");
	ok(season_open($k, $a + 3600), "$k is not open an hour after it opens");
	ok(!season_open($k, $a - 3600), "$k is already open an hour before it should be");
	ok(!season_open($k, $b), "$k is still open at the instant it closes");
}
/* NO TWO AT ONCE. season_active() returns the first match, so an overlap
   means one holiday silently eats the other. */
$keys = array_keys($EV);
for ($i = 0; $i < count($keys); $i++) {
	for ($j = $i + 1; $j < count($keys); $j++) {
		$a = $EV[$keys[$i]]; $b = $EV[$keys[$j]];
		ok(!(strtotime($a['opens']) < strtotime($b['closes'])
		  && strtotime($b['opens']) < strtotime($a['closes'])),
		   $a['label'] . ' and ' . $b['label'] . ' overlap, so only the first will ever '
		 . 'appear and the other is dead code');
	}
}
/* The dates are the real ones. Easter is lunar and Thanksgiving is an
   ordinal weekday -- both are wrong every few years in a way nobody
   notices until the day. */
ok(isset($EV['easter2027']) && $EV['easter2027']['opens'] === '2027-03-28 00:00:00',
   'Easter 2027 is not on 28 March, which is the actual date of Easter Sunday');
ok(isset($EV['thanksgiving2027'])
   && date('N', strtotime($EV['thanksgiving2027']['opens'])) === '4'
   && (int) date('j', strtotime($EV['thanksgiving2027']['opens'])) > 21,
   'Thanksgiving 2027 is not the fourth Thursday of November');
ok(isset($EV['xmas2026']) && $EV['xmas2026']['opens'] === '2026-12-25 00:00:00',
   'Christmas does not open on Christmas Day');
/* And nothing is live on an ordinary day. */
ok(season_active('2027-05-14 12:00:00') === '',
   'a chest is live in the middle of May, so it is not a holiday present');

echo "\nevery holiday is actually coloured, and differently\n";
/*
 * THE SOURCE ART IS GREYSCALE -- a black chest with silver fittings --
 * so hue-rotate() on its own rotates nothing and the chest renders
 * exactly as it does the rest of the year. sepia() is what injects a hue
 * for the rotation to steer.
 */
$tints = array();
foreach ($EV as $k => $e) {
	ok(isset($e['tint']['chest'], $e['tint']['glow']), "$k has no tint at all");
	$pair = $e['tint']['chest'] . '|' . $e['tint']['glow'];
	ok(!in_array($pair, $tints, true),
	   $e['label'] . ' is tinted exactly like an earlier holiday, so two of them are '
	 . 'indistinguishable');
	$tints[] = $pair;
	foreach (array('chest', 'glow') as $part) {
		$f = $e['tint'][$part];
		if ($f === 'none') continue;   /* Halloween's body is the art as it is */
		ok(strpos($f, 'sepia(') !== false || strpos($f, 'hue-rotate(') === false,
		   $e['label'] . "'s $part filter rotates a hue without injecting one first. The "
		 . 'art is greyscale, so that leaves it exactly the colour it is all year');
	}
	ok(!empty($e['accent']) && $e['accent'][0] === '#', "$k has no accent colour");
	foreach (array('eyebrow', 'title', 'blurb', 'opened', 'label') as $f) {
		ok(!empty($e[$f]), "$k has no $f, so the chest would render blank copy");
	}
}
/* HALLOWEEN IS THE ONE THAT WANTS NO TINT: the art is already a black
   chest, so anything applied to the body is a worse version of it. */
ok(isset($EV['halloween2027']) && $EV['halloween2027']['tint']['chest'] === 'none',
   'the Halloween chest is tinted. It was asked for black with an orange glow, and the '
 . 'art is already black -- so the body wants no filter at all');
ok(isset($EV['halloween2027']) && strpos($EV['halloween2027']['tint']['glow'], 'sepia(') === 0,
   'the Halloween glow is not tinted orange');

echo "\nthe present, and it is rolled rather than listed\n";
/*
 * ASKED: "why aren't the items, weapons, and armor random?" They were
 * not -- the payload named the exact items and the exact tiers, so every
 * member opened a chest holding the same four things. A present whose
 * contents everybody knows before they open it is a delivery.
 */
$NAMES = season_consumable_names();
foreach ($EV as $k => $e) {
	$p = $e['payload'];
	ok(!empty($p['diamond']) && $p['diamond'] > 0, "$k pays no DIAMOND");
	foreach (array('consumables' => 'from', 'weapons' => 'tiers', 'armor' => 'tiers') as $slot => $pool) {
		ok(isset($p[$slot]['count']) && $p[$slot]['count'] > 0,
		   "$k rolls no $slot at all");
		ok(isset($p[$slot][$pool]) && count($p[$slot][$pool]) > 1,
		   "$k draws its $slot from a pool of " . (isset($p[$slot][$pool]) ? count($p[$slot][$pool]) : 0)
		 . ' -- with one option there is nothing to roll and every chest is identical');
	}
	foreach ($p['consumables']['from'] as $cid) {
		ok(isset($NAMES[$cid]),
		   "$k can roll consumable id $cid, which is not one of the seven the Factory makes "
		 . '-- it would be claimed as a blank line');
	}
}
/* DRIVEN: roll the same chest many times and it must not come out the
   same every time. */
foreach (array('xmas2026', 'halloween2027') as $k) {
	$seen = array();
	for ($i = 0; $i < 40; $i++) {
		$r = season_roll_items($EV[$k]['payload']['consumables'], $NAMES);
		$sig = array();
		foreach ($r as $x) $sig[] = $x[3] . 'x' . $x[2];
		sort($sig);
		$seen[implode(',', $sig)] = 1;
	}
	ok(count($seen) > 3,
	   "the $k items came out in only " . count($seen) . ' different combinations across 40 '
	 . 'rolls, so the chest is effectively fixed');
}
/* The roll has to total what the payload asked for. */
for ($i = 0; $i < 20; $i++) {
	$r = season_roll_items($EV['xmas2026']['payload']['consumables'], $NAMES);
	$n = 0; foreach ($r as $x) $n += $x[2];
	ok($n === $EV['xmas2026']['payload']['consumables']['count'],
	   'a roll produced ' . $n . ' items where the payload asked for '
	 . $EV['xmas2026']['payload']['consumables']['count']);
}
/* AND THE ROLL IS CARRIED, NOT REPEATED. The id travels in the tuple so
   the writer uses the very items that were named. */
ok(strpos($lib, "\$cid = intval(\$c[3]); \$qty = intval(\$c[2]);") !== false,
   'the items are rolled again when they are written, so the chest can name one set and '
 . 'deliver another');
ok(strpos($lib, "\$out['consumables'] = season_roll_items(") !== false,
   'the items are not rolled into the payload that gets shown');
/* The gear rolls its TIER, not just the row inside a fixed tier. */
ok(strpos($lib, '$tier = intval($tiers[mt_rand(0, count($tiers) - 1)]);') !== false,
   'the gear tier is fixed, so every member gets the same grade of weapon and only the '
 . 'specific sword varies');
/* The big two are the big two. If every holiday paid the same, none of
   them would feel like anything. */
ok($EV['xmas2026']['payload']['diamond'] >= 1000
   && $EV['newyear2027']['payload']['diamond'] >= 1000,
   'Christmas and New Year do not pay the headline amount');
ok($EV['valentines2027']['payload']['diamond'] < $EV['xmas2026']['payload']['diamond'],
   'every holiday pays the same as Christmas, which makes none of them special');

echo "\nthe claim is the insert, which is what makes it once\n";
ok(strpos($lib, 'UNIQUE KEY one_per_event (user_id, event)') !== false,
   'the migration has no unique key, so nothing but timing stops a double claim');
ok(strpos(season_schema(), 'UNIQUE KEY one_per_event (user_id, event)') !== false,
   'the migration the admin button runs does not carry the unique key, so the lock would '
 . 'be missing on exactly the install that used the button');
$ins = strpos($lib, 'INSERT INTO season_chest');
$pay = strpos($lib, 'updateBalance($conn, $user_id, 7, $dia)');
$gear = strpos($lib, "season_give(\$conn, \$user_id, 'weapon'");
ok($ins !== false && $pay !== false && $ins < $pay,
   'the DIAMOND is paid before the claim is recorded, so a failed insert still pays');
ok($gear !== false && $ins < $gear, 'the gear is written before the claim is recorded');
ok(preg_match('/\$ok === false \|\| \$conn->affected_rows < 1\) return \$out;/', $lib) === 1,
   'the payout does not check that the insert actually created a row -- with '
 . 'mysqli_report off a duplicate key returns false quietly, and the second claim pays');
ok(strpos($lib, 'if ($r === false) return true;') !== false,
   'a missing season_chest table reads as NOT claimed, so the feature hands out presents '
 . 'on repeat instead of going quiet');

echo "\nnothing is decided by the page\n";
ok(strpos($body, 'ajax/season-claim.php') !== false,
   'the modal does not ask the server for the present');
ok(!preg_match('/diamond\s*[:=]\s*\d{3,}/', $body),
   'the modal carries a DIAMOND number of its own. A page that computes the payload is a '
 . 'page that can be told to pay more');
ok(strpos($ajax, "REQUEST_METHOD'] ?? 'GET') !== 'POST'") !== false,
   'the claim endpoint answers GET, so a link prefetcher can open somebody\'s present');
/* AND THE CLOCK NAMES THE HOLIDAY, NOT THE CALLER. */
ok(strpos($ajax, '$sc_hit = season_for_user($conn, $sc_uid);') !== false,
   'the endpoint does not pick the chest itself');
ok(!preg_match('/\$_(POST|GET|REQUEST)\[[^\]]*(event|key)/i', $ajax),
   'the endpoint takes the holiday from the request, so somebody can claim Christmas in '
 . 'July');

echo "\nthe recap link, with a message\n";
ok(strpos($body, 'href="wrapped.php"') !== false, 'there is no link to the Yearly Recap');
ok(preg_match('/class="xm-btn xm-recap"[^>]*hidden/', $body) === 1,
   'the recap link is shown before the chest is opened, which gives away the moment');
/*
 * AND ONLY ON THE TWO CHESTS A YEAR IS THE POINT OF. "See your year" on
 * the Fourth of July is a link to a page about something else.
 */
ok(!empty($EV['xmas2026']['recap']) && !empty($EV['newyear2027']['recap']),
   'the year-end chests have lost the Yearly Recap link, which was the whole reason it '
 . 'was asked for');
$withRecap = 0;
foreach ($EV as $k => $e) if (!empty($e['recap'])) $withRecap++;
ok($withRecap === 2,
   $withRecap . ' chests carry the Yearly Recap link. It belongs on the two that mark a '
 . 'year and nowhere else');
ok(strpos($body, "if (!empty(\$season_e['recap'])):") !== false,
   'the recap link is rendered for every holiday regardless of the flag');
/* BOTH places that unhide it, not either: the reveal and the
   already-opened branch. A mutation that fixed one and broke the other
   passed an unanchored check. */
ok(substr_count($body, 'if (recap) recap.hidden = false;') === 2,
   'the reveal assumes a recap link exists, so the six chests without one throw on open '
 . 'and never reveal anything at all');
ok(strpos($body, '(recap || shut).focus();') !== false,
   'focus is moved to a recap link that six of the eight chests do not have');
ok(stripos($EV['xmas2026']['eyebrow'], 'Merry Christmas') !== false,
   'the Christmas chest carries no Christmas message');

echo "\nthe partial actually renders, which is not the same as existing\n";
/*
 * RENDERED, NOT GREPPED, and this is scar tissue.
 *
 * season-chest-body.php opens with `if (!isset($season_e) || !$season_e)
 * return;` -- it is HANDED an event, it does not look one up. The admin
 * page set only $season_preview, so every include returned instantly and
 * the page rendered ZERO chests. Every Open button then searched for a
 * wrapper that did not exist, which looks exactly like a dead button and
 * nothing in the console. The old check asserted the loop existed; it
 * said nothing about whether anything came out of it.
 */
function season_render($vars) {
	extract($vars);
	ob_start();
	include __DIR__ . '/season-chest-body.php';
	return (string) ob_get_clean();
}
/* Handed nothing, it must render nothing -- that is the guard working. */
ok(trim(season_render(array('season_preview' => 'xmas2026'))) === '',
   'the body renders markup without being handed an event, so the guard that keeps it off '
 . 'ordinary pages is not doing anything');
/* Handed an event, it must render that event. */
foreach ($EV as $k => $e) {
	$html = season_render(array('season_e' => $e, 'season_key' => $k,
	                            'season_preview' => $k));
	ok(strpos($html, 'xm-veil') !== false,
	   "the $k chest renders nothing at all when it is handed its event");
	ok(strpos($html, 'filter:' . $e['tint']['chest']) !== false,
	   "the $k chest does not carry its own chest tint, so it would come out the colour of "
	 . 'whichever holiday rendered last');
	ok(strpos($html, 'filter:' . $e['tint']['glow']) !== false,
	   "the $k chest does not carry its own glow tint");
	ok(strpos($html, $e['title']) !== false, "the $k chest does not carry its own title");
	ok(strpos($html, 'data-preview="1"') !== false,
	   "the $k preview is not marked as a preview, so opening it in the admin would try to "
	 . 'claim a real present');
	$wantRecap = !empty($e['recap']);
	ok((strpos($html, 'href="wrapped.php"') !== false) === $wantRecap,
	   "the $k chest " . ($wantRecap ? 'has lost' : 'carries') . ' the Yearly Recap link');
}
/* And the admin loop hands over all three, which is what it got wrong. */
ok(preg_match('/\$season_preview = \$as_k;\s*\n\s*\$season_key     = \$as_k;\s*\n\s*\$season_e       = \$as_e;/', $admin) === 1,
   'the admin loop does not hand the body its event, so every include returns immediately '
 . 'and the page renders no chests while looking perfectly fine');
/* THE LIVE CHEST MUST NOT SIT ON THE PREVIEW PAGE. It is claimable, and
   one stray click would spend the admin's own once-a-year claim. */
ok(strpos($admin, "define('SEASON_CHEST_RENDERED', 1);") !== false,
   'header.php will put the live, claimable chest on the preview page during a holiday, '
 . "where a stray click spends the admin's own claim");

echo "\neight on one page, which is what the admin preview needs\n";
/*
 * IDS AND A SHARED STYLESHEET BOTH BREAK AT EIGHT. Duplicated ids make
 * getElementById answer with the first, so seven chests would be driven
 * by one chest's buttons; eight copies of `.xm-closed { filter: }` means
 * the last one wins and every chest comes out the same colour.
 */
ok(strpos($body, 'id="xm-veil"') === false && strpos($body, 'id="xm-chest"') === false,
   'the chest still uses fixed ids, so eight on one page all answer to the first one');
ok(strpos($body, 'style="filter:') !== false,
   'the tint is in the stylesheet rather than on the element, so with eight chests on a '
 . 'page the last holiday wins and they all come out the same colour');
ok(strpos($body, "defined('SEASON_CHEST_CSS')") !== false,
   'the stylesheet is emitted once per chest, so the admin page carries eight copies');
ok(strpos($body, 'DOMContentLoaded') !== false,
   'the binding runs at parse time, but the stylesheet-and-script block is emitted by the '
 . 'FIRST chest only -- so on the admin page the other seven would have dead buttons');
ok(strpos($body, "veil.dataset.bound") !== false,
   'nothing stops a chest being bound twice');
/* The admin page previews EVERY holiday, not just the live one. */
ok(preg_match('/foreach \(\$as_events as \$as_k => \$as_e\) \{\s*\n\s*\$season_preview = \$as_k;/', $admin) === 1,
   'the admin page does not render every holiday, so seven of them can only be seen by '
 . 'waiting for the day');
ok(strpos($admin, "season_grant(\$conn, \$as_uid, \$as_k, true, null, \$as_e)") !== false,
   'the admin preview builds its own present instead of running the real one with the '
 . 'writes off, so it can promise what the chest does not hold');
ok(strpos($admin, "include __DIR__ . '/season-chest-body.php'") !== false,
   'the admin page renders its own copy of the modal rather than the real partial');
ok(strpos($admin, 'season_taken($conn, $as_k)') !== false,
   'the admin page does not show how many members have claimed each chest');
ok(strpos($admin, "\$as_events['anniversary'] = season_anniv_event(") !== false,
   'the admin page cannot preview the anniversary chest, which is the one nobody can reach '
 . 'by waiting for a date on a calendar');
ok(strpos($admin, '$as_clash') !== false,
   'the admin page does not warn about overlapping windows, which is the mistake a '
 . 'growing calendar invites');

echo "\nit costs nothing on the other 51 weeks\n";
ok(strpos($head, "include __DIR__ . '/season-chest.php'") !== false,
   'the chest is never included, so nobody sees it');
ok(strpos($shell, '$season_hit = season_for_user($conn, $season_uid);') !== false,
   'the shell does not ask the one function that decides which chest a member has');
/* AND THAT FUNCTION ASKS THE CLOCK FIRST. season_active() is pure
   timestamp comparison; only a day with no holiday running reaches the
   anniversary lookup, which is the one query this feature cannot avoid. */
ok(preg_match('/function season_for_user[\s\S]{0,300}?\$key = season_active\(\$now\);[\s\S]{0,260}?season_anniversary\(/', $lib) === 1,
   'the per-user resolver reaches for the database before it checks the calendar, so every '
 . 'page load on every ordinary day pays for a query to answer "no"');
ok(strpos($shell, "defined('SEASON_CHEST_RENDERED')") !== false,
   'the shell is not idempotent, so a page that includes it as well as the header renders '
 . 'two chests and two claim buttons');

echo "\nthe anniversary chest, which is on nobody's calendar\n";
/*
 * REQUESTED: "a normal chest for a user's anniversary. We have created
 * date for users that can be used." It is the only event whose window
 * differs per member, so it is BUILT rather than listed -- and it has to
 * come out the same shape as every other event or the modal, the claim
 * and the preview all need a special case.
 */
$an1 = season_anniv_event(1, '2027-03-05 00:00:00');
foreach (array('label','opens','closes','eyebrow','title','blurb','opened','accent','edge','tint','payload') as $f) {
	ok(isset($an1[$f]), "the anniversary event has no $f, so it is not shaped like a holiday");
}
ok((strtotime($an1['closes']) - strtotime($an1['opens'])) === 7 * 86400,
   'the anniversary chest is not open for the same week every holiday gets');
/* A NORMAL CHEST: the art as it is. Seven of the eight are a costume;
   this one is the chest itself. */
ok($an1['tint']['chest'] === 'none' && $an1['tint']['glow'] === 'none',
   'the anniversary chest is tinted, when a "normal chest" was what was asked for');
ok(strpos($an1['title'], '1 year') === 0,
   'the anniversary chest does not say how many years, which is the whole message');
ok(strpos(season_anniv_event(3, '2027-03-05 00:00:00')['title'], '3 years') === 0,
   'the anniversary chest does not pluralise, so year three reads as "3 year"');
/* ONE PER ANNIVERSARY, not one ever -- the key carries the year. */
ok(strpos($lib, "return array('anniv' . date('Y', \$a), season_anniv_event(\$years, \$opens));") !== false,
   'the anniversary key does not carry the year, so a member gets one anniversary chest '
 . 'in their life rather than one a year');
/* NOT IN THE FIRST YEAR, and the most recently PASSED anniversary --
   somebody who joined in December and visits on 2 January is still in
   their week, and anchoring on the current calendar year would hand
   them next December's instead. */
ok(strpos($lib, 'if ($years < 1) return null;') !== false,
   'somebody who joined last month gets an anniversary chest');
ok(strpos($lib, 'if ($a > $t) $a = mktime(') !== false,
   'the anniversary is anchored on the current calendar year, so a December member visiting '
 . 'in January is told their week has not started');
/* The endpoint and the modal must both be able to carry a built event. */
ok(strpos($lib, 'function season_grant($conn, $user_id, $key, $dry = false, $now = null, $e = null)') !== false,
   'season_grant cannot be handed an event, so the anniversary chest has to be bolted into '
 . 'the registry to work at all');
ok(strpos($ajax, '$sc_hit[1]') !== false,
   'the endpoint looks the event up by key instead of using the one it just resolved, so '
 . 'the anniversary chest resolves to nothing and pays nothing');

echo "\nand it survives the platform's own stylesheet\n";
/*
 * REPORTED: "the secondary header in the modal should be centered, not
 * left aligned" -- and that was the visible half of it. dist/flexbox.css
 * has a bare `h2` rule that also makes it UPPERCASE, teal, letter-spaced
 * and gives it a padded teal bottom border, and this modal sits on top
 * of every page on the platform.
 *
 * It never showed up while building, because every render was of the
 * partial on its own with no platform stylesheet behind it. A scoped
 * component is defined by what it OVERRIDES, so a preview that omits the
 * global sheet hides the exact bug it exists to catch.
 *
 * SO THIS READS THE GLOBAL RULE rather than restating it: every property
 * the platform's bare h2 sets must be answered by .xm-title. Add one to
 * flexbox.css and this starts failing, which is the point.
 */
$flex = @file_get_contents(__DIR__ . '/dist/flexbox.css');
ok($flex !== false, 'dist/flexbox.css could not be read, so the override cannot be checked');
if ($flex !== false && preg_match('/\bh2\s*\{([^}]*)\}/', $flex, $m)) {
	preg_match('/\.xm-title \{([^}]*)\}/', $body, $mine);
	$ours = isset($mine[1]) ? $mine[1] : '';
	/* A shorthand answers its own longhands. */
	$covers = array('padding-bottom' => 'padding', 'padding-top' => 'padding',
	                'border-bottom' => 'border', 'border-top' => 'border',
	                'margin-bottom' => 'margin', 'margin-top' => 'margin');
	foreach (explode(';', $m[1]) as $decl) {
		$decl = trim($decl);
		if ($decl === '' || strpos($decl, ':') === false) continue;
		$prop = trim(substr($decl, 0, strpos($decl, ':')));
		$ok = strpos($ours, $prop . ':') !== false
		   || (isset($covers[$prop]) && strpos($ours, $covers[$prop] . ':') !== false);
		ok($ok,
		   'the platform\'s bare h2 sets ' . $prop . ' and .xm-title does not answer it, so '
		 . 'the modal title inherits it on every page');
	}
} else {
	ok(false, 'the bare h2 rule could not be found in dist/flexbox.css');
}

echo "\nthe anniversary actually resolves, which is not the same as existing\n";
/*
 * DRIVEN, END TO END. This is the check that was missing: every piece of
 * the anniversary chest existed and was pinned, and the one question
 * nobody asked was whether a member standing on their anniversary is
 * actually offered it.
 */
$FC = new SeasonFakeConn();
$FC->joined = '2023-03-05 10:00:00';
/* On the day, three years later. */
$hit = season_for_user($FC, 42, '2026-03-05 09:00:00');
ok($hit !== null, 'a member standing on their anniversary is offered nothing at all');
ok($hit && $hit[0] === 'anniv2026',
   'the anniversary resolves to ' . ($hit ? $hit[0] : 'nothing') . ' rather than a key '
 . 'carrying the year, so it can only ever be claimed once in a lifetime');
ok($hit && $hit[1]['payload']['diamond'] > 0, 'the anniversary chest is empty');
/* Six days in: still theirs. Eight days: gone. */
ok(season_for_user($FC, 42, '2026-03-11 09:00:00') !== null,
   'the anniversary week is shorter than a week');
ok(season_for_user($FC, 42, '2026-03-13 09:00:00') === null,
   'the anniversary chest is still being offered after its week');
/* Taken: not offered again. */
$FC->taken = array('anniv2026');
ok(season_for_user($FC, 42, '2026-03-06 09:00:00') === null,
   'an anniversary chest that has been taken is offered again');
/* Next year is a different chest. */
ok(season_for_user($FC, 42, '2027-03-06 09:00:00') !== null,
   'taking one year\'s anniversary chest takes every future year\'s as well');
/* Not in the first year. */
$FC2 = new SeasonFakeConn();
$FC2->joined = '2026-03-05 10:00:00';
ok(season_for_user($FC2, 42, '2026-03-06 09:00:00') === null,
   'a member who joined days ago is handed an anniversary chest');
/* A December member visiting in January is still inside their week. */
$FC3 = new SeasonFakeConn();
$FC3->joined = '2022-12-30 10:00:00';
ok(season_for_user($FC3, 42, '2027-01-02 09:00:00') !== null,
   'a member who joined on 30 December is told their anniversary week has not started '
 . 'when they visit on 2 January');
/* And an ordinary day is nothing at all. */
ok(season_for_user($FC, 42, '2026-06-14 09:00:00') === null,
   'a chest is offered on an ordinary day in June');

/* THE PRESENT ACTUALLY COMES OUT OF IT. The preview is a dry grant, and
   a dry grant handed no event returns an empty box -- which is exactly
   what the admin page was showing. */
$an = season_anniv_event(3, '2026-03-05 00:00:00');
$dry = season_grant($FC, 42, 'anniv2026', true, null, $an);
ok($dry['diamond'] > 0, 'the anniversary preview pays no DIAMOND');
ok(count($dry['consumables']) > 0, 'the anniversary preview holds no items');
ok(count($dry['weapons']) > 0 && count($dry['armor']) > 0,
   'the anniversary preview holds no gear');
/* And by key alone it is empty, which is the bug the admin page had. */
$byKey = season_grant($FC, 42, 'anniv2026', true);
ok($byKey['diamond'] === 0,
   'this assertion is stale: looking the anniversary up by key now works, so the admin '
 . 'page no longer has to hand the event over');
ok(strpos($admin, 'season_grant($conn, $as_uid, $as_k, true, null, $as_e)') !== false,
   'the admin preview looks each event up by key, so the anniversary one -- which is in no '
 . 'registry -- previews as an empty chest');

echo "\nthe reveal is a moment, not a notification\n";
/*
 * ASKED: "why no animation like all other chest reveals?" Because there
 * was none -- the chest crossfaded open and the list appeared. The
 * platform's other chest (missions-claim-modal.php) builds, bursts and
 * flies its rewards out of the mouth, and a reward that simply appears
 * is a notification rather than a moment.
 *
 * The beats are the same ones, shorter: this arrives unannounced on a
 * holiday rather than as the payoff of a seven-day streak.
 */
foreach (array('xmShake', 'xmFlash', 'xmSpark', 'xmPulse') as $kf) {
	ok(strpos($body, '@keyframes ' . $kf) !== false, "there is no $kf animation");
	ok(preg_match('/animation:' . $kf . '\b/', $body) === 1,
	   "$kf is defined and never used, so the chest has a keyframe nobody plays");
}
foreach (array('is-shaking', 'is-bursting', 'is-open', 'is-settled') as $st) {
	ok(strpos($body, "classList.add('" . $st . "')") !== false,
	   "nothing ever puts the chest into $st, so that beat never happens");
}
/* THE BUILD RUNS WHILE THE REQUEST IS IN FLIGHT, so the wait IS the
   anticipation rather than sitting in front of it. */
ok(strpos($body, 'Promise.all([') !== false,
   'the chest shakes and only then asks the server, so a slow network is a pause after '
 . 'the build instead of being hidden inside it');
/* AND THE PRESENT FLIES OUT OF THE MOUTH. */
ok(strpos($body, "items[i].style.setProperty('--xmdx'") !== false,
   'the loot does not fly from the chest, it just appears');
ok(strpos($body, 'requestAnimationFrame') !== false,
   'the starting transform is set and read in the same frame, so the browser coalesces it '
 . 'away and nothing animates');
/* REDUCED MOTION KEEPS WHAT INFORMS AND DROPS WHAT MOVES. */
ok(preg_match('/prefers-reduced-motion: reduce\)\s*\{[\s\S]{0,900}?\.xm-chest\.is-shaking \{ animation:none; \}/', $body) === 1,
   'the viewport still shakes for somebody who asked for less movement');
ok(strpos($body, 'if (REDUCED) loot.classList.add(\'is-flying\'); else fly();') !== false
   || strpos($body, "if (REDUCED) loot.classList.add('is-flying'); else fly();") !== false,
   'reduced motion loses the loot entirely rather than losing only its flight');
ok(strpos($body, 'var SHAKE = REDUCED ? 0 : 1100;') !== false,
   'reduced motion still waits out the shake it is not being shown');

echo "\nit is handed over, not queued, and no realm is needed\n";
/*
 * THE FIRST VERSION WROTE INTO realms_logs -- the queue a night's Armory
 * and Factory production lands in -- so the present sat behind a Collect
 * button and was impossible for a member with no realm. That was reading
 * the plumbing backwards: realms_logs is only a delivery queue, and
 * claimRealmLogs() empties it by calling updateGear() and
 * updateAmount(), BOTH OF WHICH ARE KEYED ON user_id. Gear and items
 * belong to the member, which is why they can be spent in a realm or
 * taken into a Gauntlet. So the chest calls those two directly.
 */
ok(strpos($lib, 'realms_logs (realm_id, type, item_id') === false,
   'the chest still queues the present in realms_logs, so it sits behind a Collect button '
 . 'and a member with no realm cannot have it at all');
ok(strpos($lib, 'updateGear($conn, $user_id, $type, $gid, 1);') !== false,
   'the gear is not added to the member\'s own stock');
ok(strpos($lib, 'updateAmount($conn, $user_id, $cid, $qty);') !== false,
   'the items are not added to the member\'s own stock');
ok(strpos($body, 'in your stock') !== false,
   'the modal does not say the present is already theirs');
ok(strpos($body, 'collect them') === false,
   'the modal still tells somebody to go and collect their present');
ok(substr_count($body, 'if (d.realm_id > 0) {') === 0,
   'the chest still withholds the gear and items from a member with no realm, which is no '
 . 'longer true of where they land');
ok(strpos($lib, 'if (!$r || $r->num_rows === 0) continue;') !== false,
   'a gear tier with no row in the catalogue is invented rather than skipped, which '
 . 'writes a realm log line that renders blank forever');
ok(strpos($lib, "season_give(\$conn, \$user_id, 'weapon', \$out['weapons'])") !== false,
   'the gear is picked again when it is written, so the chest can name one item and '
 . 'deliver a different one');
ok(strpos($lib, 'ORDER BY RAND()') !== false,
   'every member gets an identical sword, which reads as a mailshot rather than a gift');

echo "\nthe gear is real, and looks like itself\n";
/*
 * REAL ROWS OUT OF THE REAL CATALOGUE. The id, the name and the tier all
 * come from `weapons`/`armor` -- the same two tables processArmoryDrops()
 * draws a night's gear from -- and the id is what gets written to
 * realms_logs. Nothing here invents an item.
 */
ok(preg_match('/SELECT id, name, level FROM \$table\s*\n\s*WHERE level = \$tier/', $lib) === 1,
   'the gear is not selected out of the weapons/armor catalogue, so the chest is naming '
 . 'items that may not exist');
ok(strpos($lib, "\$table = (\$table === 'weapons') ? 'weapons' : 'armor';") !== false,
   'the gear table is not pinned to the two real ones');
/* THE ICON COMES FROM THE NAME, the same way the Armory builds it. */
ok(function_exists('season_gear_icon')
   && season_gear_icon('Bone Cleaver') === 'icons/bone-cleaver.png',
   'gear icons are not derived from the name the way ajax/get-armory.php derives them, so '
 . 'a sword looks like itself in the realm and like nothing in the chest');
ok(strpos($lib, "'icon'  => season_gear_icon(\$row['name'])") !== false,
   'the picked gear carries no icon, so the chest shows a weapon as a bare line of text '
 . 'while every other reward has a picture');
/* WEAPONS AND ARMOR BOTH -- one of the two is exactly the sort of half
   change that renders fine and looks deliberate. */
ok(substr_count($body, 'pill(g.icon,') === 2,
   'the modal ignores the gear icon it was given');
ok(strpos($body, "this.src = 'icons/skull.png'") !== false,
   'a piece of gear whose art has not been drawn yet shows a broken image rather than the '
 . 'skull the rest of the platform falls back to');

/*
 * ---------------------------------------------------------------------
 * IT MAKES A NOISE, AND THE SAME NOISE AS THE OTHER CHEST.
 * ---------------------------------------------------------------------
 * ASKED: "Why doesn't the holiday chests have audio and animation like
 * the missions and gauntlet chests?" The animation was already here.
 * The sound was not, and a chest that rattles in silence reads as one
 * that is broken rather than one that is building.
 *
 * PINNED AGAINST missions-claim-modal.php RATHER THAN AGAINST A LIST OF
 * FILENAMES. Opening a chest should sound like opening a chest wherever
 * you do it, so the check is that the two agree -- a new sound chosen
 * for one of them is then a deliberate decision about both, not a
 * divergence nobody notices until somebody opens them back to back.
 */
$mcm = (string) @file_get_contents(__DIR__ . '/missions-claim-modal.php');
ok($mcm !== '', 'missions-claim-modal.php could not be read, so nothing below is comparing');
foreach (array('open', 'lid', 'tick', 'done') as $k) {
	ok(preg_match('~' . $k . ':\s*\[\x27(sounds/[^\x27]+)\x27~', $body, $a1) === 1,
	   'the holiday chest has no "' . $k . '" sound, so that beat of the reveal is silent');
	ok(preg_match('~' . $k . ':\s*\[\x27(sounds/[^\x27]+)\x27~', $mcm, $b1) === 1,
	   'the missions chest has no "' . $k . '" sound to compare against');
	if (!empty($a1[1]) && !empty($b1[1])) {
		ok($a1[1] === $b1[1],
		   'the holiday chest plays ' . $a1[1] . ' for "' . $k . '" where the missions chest '
		 . 'plays ' . $b1[1] . ' -- a holiday is a different colour, not a different instrument');
	}
}
/* AND IT IS ACTUALLY CALLED, at each of the four moments. A sound table
   nothing plays is the exact bug this is here to catch: defined is not
   used. */
ok(strpos($body, "xmSfx('open');") !== false,
   'the swell is never played, so the rattle starts in silence');
ok(strpos($body, "xmSfx('tick');") !== false,
   'the tick is never played, so nothing snaps at the end of the rattle');
ok(strpos($body, "xmSfx('lid');") !== false,
   'the lid sound is never played, so the chest bursts open silently');
ok(strpos($body, "xmSfx('done');") !== false,
   'closing the modal is silent, so the last press of the whole thing gets no answer');
/* REDUCED MOTION TAKES THE NOISE WITH IT. Somebody who asked for less
   movement did not ask for a surprise noise instead. */
ok(preg_match('~function xmSfx\(key\) \{\s*if \(REDUCED\) return;~', $body) === 1,
   'the sounds still play for somebody who asked for reduced motion');
/* AND A FAILED PLAY IS NEVER FATAL -- autoplay policy, a missing file,
   a browser with no Audio. The chest is the reveal. */
ok(strpos($body, 'if (pr && pr.catch) pr.catch(function () {});') !== false,
   'a blocked autoplay rejects an unhandled promise, which on some browsers takes the '
 . 'rest of the reveal with it');

echo "\nthe chest can be put away before it is opened\n";
/*
 * REPORTED, on Christmas morning: "now I can't go into a mission to pick
 * how many soldiers to send. It kicks me back to the main mission page
 * right away."
 *
 * The veil is position:fixed, inset:0, z-index 9000, and it opens itself
 * on EVERY page load for anybody who has not claimed. The Close button
 * was hidden until after the reveal, Escape was gated on that same
 * button being visible, and nothing listened on the backdrop -- so
 * before you opened the chest there was no way out of it. The whole
 * platform sat behind a modal, on the one day the modal exists, and a
 * tap meant for a mission landed on the veil.
 *
 * CLOSING IS NOT DECLINING, and these checks are the difference between
 * a gift and a toll gate.
 */
ok(strpos($body, 'class="xm-x"') !== false,
   'there is no close control on the chest, so a member who has not claimed cannot get past '
 . 'it -- it covers every page at z-index 9000');
ok(preg_match('~\.xm-x \{[^}]*position:absolute~', $body) === 1,
   'the close control is not positioned, so it does not sit in the card corner');
ok(preg_match('~\.xm-card \{[^}]*position:relative~s', $body) === 1,
   'the card is not a positioning context, so the absolute close control rides away from it '
 . 'when the card scrolls');
ok(strpos($body, "if (e.target === veil) xmPutAway();") !== false,
   'the backdrop does not dismiss the chest');
ok(strpos($body, "if (shut.hidden) xmPutAway(); else veil.hidden = true;") !== false,
   'Escape is still gated on the Close button, which is hidden until after the reveal -- so '
 . 'the one key everybody tries does nothing on the screen with no other exit');
/* AND ONLY THE BACKDROP: a click inside the card bubbles to the same
   listener with a different target, and selecting the blurb is a click. */
$xmBack = substr($body, strpos($body, "veil.addEventListener('click'"), 150);
ok(strpos($xmBack, 'e.target === veil') !== false,
   'any click that reaches the veil closes it, so reading the card dismisses it');
/* DISMISSING IS REMEMBERED FOR THE SESSION, or closing it achieves
   nothing: the veil re-opens on the very next page load. */
ok(strpos($body, "sessionStorage.setItem(SEEN, '1')") !== false,
   'dismissing is not remembered, so the chest re-opens on the next page load and the member '
 . 'dismisses it on every single navigation');
ok(strpos($body, "if (!PREVIEW && !xmSeen) veil.hidden = false;") !== false,
   'the remembered dismissal is written and never read, so it changes nothing');
/* PER EVENT: dismissing Christmas must not also dismiss New Year. */
ok(strpos($body, "var KEY = veil.dataset.key") !== false,
   'the dismissal is not keyed to the event, so putting one chest away hides the next one too');
/* AND THE PREVIEW IS UNAFFECTED: the admin page opens eight of these on
   purpose and must not start remembering that they were closed. */
ok(strpos($body, "if (!PREVIEW) { try { sessionStorage.setItem(SEEN") !== false,
   'the admin preview writes a dismissal, so previewing a chest hides it from the member');

echo "\n" . ($fails ? "$fails FAILED" : 'all passed') . "\n";
exit($fails ? 1 : 0);
