<?php
/**
 * monstrocity-holdings-harness.php -- the theme picker leads with the
 * projects a player actually holds.
 *
 * WHY. Forty-nine themes in a dozen horizontal rows, ordered alphabetically
 * inside each. The one a player recognises is wherever the alphabet put it,
 * so finding it is a hunt. Asked for as "the themes they are most familiar
 * with show up first without having to hunt".
 *
 * THE THREE WAYS THIS GOES WRONG, and two of them are silent:
 *
 *   1. It reorders somebody who holds nothing. A logged out visitor and a
 *      failed lookup both produce an empty holdings set, and both must leave
 *      the picker exactly as it was -- byte for byte, which is what
 *      monstrocity-themes-harness.php's snapshot check enforces.
 *   2. A held theme is COPIED rather than moved, so the same artwork appears
 *      twice in one picker and the second copy reads as a different theme.
 *   3. The leading row renders empty, because the group key was created
 *      before anything was known to land in it.
 *
 * The matching and the grouping are RUN against rows this file builds. No
 * database: monstrocity_theme_held() is pure, and the grouping is reached by
 * calling the real emitter with a stub connection.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

require_once __DIR__ . '/monstrocity-themes-lib.php';

echo "-- 1. does this theme cover something they hold --\n";
$held = array('aaaa' => true, 'bbbb' => true);
ok(monstrocity_theme_held(array('policy_ids' => 'aaaa'), $held) === true,
   'an exact policy match is not recognised, which is the whole feature');
ok(monstrocity_theme_held(array('policy_ids' => 'zzzz,bbbb,yyyy'), $held) === true,
   'a theme covering SEVERAL policies is missed unless the held one is first -- most of '
 . 'the legacy themes carry a list');
ok(monstrocity_theme_held(array('policy_ids' => 'cccc'), $held) === false,
   'a theme they hold nothing from is treated as theirs');
ok(monstrocity_theme_held(array('policy_ids' => 'AAAA'), $held) === true,
   'POLICY IDS ARE HEX AND HAVE BEEN WRITTEN BOTH WAYS. A case-sensitive compare silently '
 . 'matches nothing for half the collections');
ok(monstrocity_theme_held(array('policy_ids' => ' aaaa , dddd '), $held) === true,
   'whitespace around a policy in the stored CSV defeats the match');
ok(monstrocity_theme_held(array('policy_ids' => ''), $held) === false,
   'a theme with no policies at all is claimed as held');
ok(monstrocity_theme_held(array('policy_ids' => 'aaaa'), array()) === false,
   'with NO holdings a theme still reads as held, which would reorder every visitor');
ok(monstrocity_theme_held(array(), $held) === false, 'a row with no policy_ids key throws');

echo "\n-- 2. the grouping, through the real emitter --\n";
/*
 * A stub connection that serves the theme rows. It subclasses mysqli so the
 * `instanceof mysqli` guard in monstrocity_held_policies() behaves as it does
 * in production, and it must NOT declare num_rows -- that is a real parent
 * property and touching it on an unconstructed instance throws.
 */
class MH_Res extends mysqli_result {
	public $rows; private $i = 0;
	public function __construct($rows) { $this->rows = $rows; }
	public function fetch_assoc(): ?array {
		return $this->i < count($this->rows) ? $this->rows[$this->i++] : null;
	}
}
class MH_Conn extends mysqli {
	public $themes = array();
	public function __construct($themes) { $this->themes = $themes; }
	public function query($sql, $mode = MYSQLI_STORE_RESULT): mysqli_result|bool {
		if (stripos($sql, 'FROM monstrocity_themes') !== false) return new MH_Res($this->themes);
		return false;          /* no link table, no holdings query here */
	}
}
function mh_row($slug, $group, $policy, $order) {
	return array('id' => $order, 'slug' => $slug, 'project_name' => $slug,
	             'title' => $slug, 'policy_ids' => $policy, 'orientations' => '',
	             'background' => 1, 'extension' => 'png', 'theme_group' => $group,
	             'group_order' => 1, 'req_innercircle' => 0, 'req_dev' => 0,
	             'sort_order' => $order);
}
$rows = array(
	mh_row('alpha', 'Partner Project Themes', 'aaaa', 1),
	mh_row('bravo', 'Partner Project Themes', 'cccc', 2),
	mh_row('delta', 'Partner Artist Themes',  'bbbb', 3),
	mh_row('echo',  'Partner Artist Themes',  'dddd', 4),
	/* Not liftable: a held Bonus theme stays put, and a Top Secret row must
	   never be relabelled as somebody's own -- the heading would announce
	   it. */
	mh_row('fox',   'Bonus Themes',           'eeee', 5),
);
$conn = new MH_Conn($rows);
$plain = monstrocity_themes_js($conn, true, true, array());
$mine  = monstrocity_themes_js($conn, true, true, array('aaaa' => true, 'bbbb' => true));
$YP = 'Your Project Themes'; $YA = 'Your Artist Themes';

ok(strpos($plain, 'Your ') === false,
   'A PLAYER WITH NO HOLDINGS GETS A "Your ..." ROW. Empty holdings must leave the picker '
 . 'untouched -- that is a logged out visitor and a failed lookup both');
ok(substr_count($plain, 'value: "') === 5, 'the unheld render lost or gained a theme');

ok(strpos($mine, 'group: "' . $YP . '"') !== false, 'the held PROJECT themes get no row');
ok(strpos($mine, 'group: "' . $YA . '"') !== false, 'the held ARTIST themes get no row');
ok(strpos($mine, 'group: "' . $YP . '"') < strpos($mine, 'group: "Partner'),
   'the player\'s own rows are NOT first, so they are still hunting');
ok(strpos($mine, 'group: "' . $YP . '"') < strpos($mine, 'group: "' . $YA . '"'),
   'Artist comes before Project -- the headings must follow the order '
 . 'monstrocity_yours_groups() lists them in');
ok(substr_count($mine, 'value: "') === 5,
   'DUPLICATED instead of moved: ' . substr_count($mine, 'value: "') . ' entries for 5 '
 . 'themes means the same artwork appears twice and the second copy looks like a '
 . 'different theme');
ok(substr_count($mine, 'value: "alpha"') === 1 && substr_count($mine, 'value: "delta"') === 1,
   'a held theme appears more than once');

/* The held pair must be IN the new row, and the unheld pair must not be. */
$seg = substr($mine, strpos($mine, $YP));
$seg = substr($seg, 0, strpos($seg, 'group: "') === false ? strlen($seg) : strpos($seg, 'group: "', 10));
ok(strpos($seg, 'value: "alpha"') !== false,
   'the Your Project Themes row does not contain the held project theme');
ok(strpos($seg, 'value: "delta"') === false,
   'an ARTIST theme landed in the Your Project Themes row -- the split is the point');
ok(strpos($seg, 'value: "bravo"') === false,
   'an UNHELD theme was swept into the player\'s own row');

/* A group emptied by the lift must not be emitted as an empty row. */
$one = monstrocity_themes_js($conn, true, true, array('bbbb' => true, 'dddd' => true));
ok(strpos($one, 'group: "Partner Artist Themes"') === false,
   'a group whose every theme was lifted still renders, as a heading with nothing under it');
ok(strpos($one, 'group: "Partner Project Themes"') !== false,
   'a group that still has themes was dropped');

/* NOT EVERY GROUP IS LIFTABLE. */
ok(monstrocity_yours_group('Partner Project Themes') === $YP,
   'a project theme does not map to the project row');
ok(monstrocity_yours_group('Partner Artist Themes') === $YA,
   'an artist theme does not map to the artist row');
ok(monstrocity_yours_group('Bonus Themes') === '',
   'a Bonus theme is liftable, so it leaves its own row for one that says Yours');
ok(monstrocity_yours_group('Inner Circle Top Secret Themes') === '',
   'A TOP SECRET THEME IS RELABELLED AS YOURS. The heading would announce in the picker '
 . 'something the group name exists to keep quiet');
$bonus = monstrocity_themes_js($conn, true, true, array('eeee' => true));
ok(strpos($bonus, 'group: "Bonus Themes"') !== false && strpos($bonus, 'Your ') === false,
   'holding a Bonus theme produced a Yours row for it');

echo "\n-- 3. holdings come from the database, safely --\n";
ok(monstrocity_held_policies($conn, 0) === array(),
   'a logged out visitor (user 0) triggers a holdings query at all');
ok(monstrocity_held_policies($conn, -5) === array(), 'a negative user id is not rejected');
ok(monstrocity_held_policies(null, 7) === array(),
   'a missing connection is not guarded, so the public game page fatals');
ok(monstrocity_held_policies($conn, 7) === array(),
   'A FAILED HOLDINGS QUERY IS NOT READ AS "HOLDS NOTHING". Both answers leave the order '
 . 'alone, which is the safe reading -- guessing would reshuffle a picker on a hiccup');
$src = file_get_contents(__DIR__ . '/monstrocity-themes-lib.php');
ok(preg_match('~WHERE n\.user_id = \x27? ?\. ?\$user_id~', $src)
   || strpos($src, "'. \$user_id .") !== false || strpos($src, '. $user_id .') !== false,
   'the user id is not interpolated as an integer');
ok(preg_match('~\$user_id = \(int\)\$user_id~', $src),
   'the user id is not cast to an int before going into the SQL');

echo "\n-- 4. the page asks for it --\n";
$page = file_get_contents(__DIR__ . '/monstrocity.php');
ok(preg_match('~monstrocity_themes_js\(\$conn, \$innercircle, \$dev,\s*monstrocity_held_policies\(\$conn, \$user_id\)\)~s', $page),
   'monstrocity.php does not pass the player\'s holdings, so none of the above reaches '
 . 'anybody');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
