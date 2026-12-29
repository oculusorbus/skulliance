<?php
/*
 * ajax/trait-review-save.php -- one artist answer about one trait name.
 *
 * PUBLIC, like the page that calls it, and holding nothing that is worth
 * protecting with a login: an answer here is a SUGGESTION about a word.
 * Nothing is renamed, nothing is paid, and the owner reads every row
 * before anything happens to the collection.
 *
 * IT ONLY ACCEPTS TRAITS THE AUDIT ACTUALLY FLAGGED. The category and
 * slug are checked against ta_traits_to_review() rather than written as
 * given, so this cannot be used to insert rows about traits that do not
 * exist, or about anything else at all. That is the whole of the
 * validation and it is enough, because there is no other way in.
 *
 * One row per trait, replaced on each save -- the artist changing their
 * mind is the normal case, not an edge one.
 *
 * CLEARING RUNS BEFORE THE ALLOW-LIST, deliberately. A rule can change
 * and stop flagging a trait that somebody already answered, which leaves
 * a row nothing renders and the allow-list then refuses to delete. An
 * answer you can create but never withdraw is the wrong way round.
 */
include_once '../db.php';
require_once __DIR__ . '/../dhcfighters-config.php';
require_once __DIR__ . '/../lib/trait-audit-lib.php';
require_once __DIR__ . '/../admin-lib.php';

header('Content-Type: application/json');

function tr_out($ok, $why = '') {
	echo json_encode(array('ok' => $ok, 'why' => $why));
	exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') { http_response_code(405); tr_out(false, 'POST only'); }

$cat  = isset($_POST['category']) ? (string) $_POST['category'] : '';
$slug = isset($_POST['slug'])     ? (string) $_POST['slug']     : '';
$dec  = isset($_POST['decision']) ? (string) $_POST['decision'] : '';

if (!in_array($dec, array('agree', 'rename', 'keep', 'clear'), true)) tr_out(false, 'unknown decision');

/*
 * CLEARING ONE BACK OUT. Pressing the chosen button again un-chooses it.
 * Changing your mind is the normal case here, and an answer that cannot
 * be withdrawn turns a mis-tap into a decision somebody has to notice
 * and undo by hand in the database.
 */
if ($dec === 'clear') {
	ta_install($conn);
	$conn->query(sprintf("DELETE FROM dhc_trait_review WHERE category='%s' AND slug='%s'",
		$conn->real_escape_string($cat), $conn->real_escape_string($slug)));
	tr_out(true);
}

/*
 * THE ALLOW-LIST IS THE AUDIT ITSELF, plus the handful of collection-wide
 * questions, which are answered under the reserved category "_house" and
 * keyed by the question rather than by a trait.
 */
$ok = false;
if ($cat === '_house') {
	foreach (ta_conventions() as $c) if ($c['key'] === $slug) { $ok = true; break; }
} else if ($cat === '_ruleack') {
	/* The artist's verdict on a rule the owner already settled. Anyone on
	   the link may give one -- it changes nothing by itself, it only puts
	   a second opinion in front of the owner before the names freeze. */
	$ok = isset(ta_blanket_rules()[$slug]);
} else if ($cat === '_rule') {
	/* A blanket decision over one rule. Only the owner gets to make these:
	   they clear traits off the artist's list without the artist seeing
	   them, which is the owner's first pass, not a reviewer's. */
	if (!function_exists('adminIsSuper') || !adminIsSuper()) tr_out(false, 'not yours to decide');
	$ok = isset(ta_blanket_rules()[$slug]);
} else {
	foreach (ta_traits_to_review() as $r) {
		if ($r['cat'] === $cat && $r['slug'] === $slug) { $ok = true; break; }
	}
}
if (!$ok) tr_out(false, 'not a trait on the list');

$sug  = trim((string) ($_POST['suggested'] ?? ''));
$note = trim((string) ($_POST['note'] ?? ''));
$who  = trim((string) ($_POST['who'] ?? ''));

/* A rename with no name in it is not an answer, and storing it would
   show in the owner's review as a decision that says nothing. */
if ($dec === 'rename' && $sug === '') tr_out(false, 'type a name first');

/* Lengths match the column widths, cut on characters rather than bytes
   so a multi-byte name is not severed mid-character. */
$sug  = mb_substr($sug, 0, 160);
$note = mb_substr($note, 0, 500);
$who  = mb_substr($who, 0, 64);

ta_install($conn);

/* Pin down what the page was offering when they pressed Agree. */
$agreed = '';
if ($dec === 'agree') {
	foreach (ta_traits_to_review() as $r) {
		if ($r['cat'] === $cat && $r['slug'] === $slug) { $agreed = (string) $r['fix']; break; }
	}
}

$sql = sprintf(
	"INSERT INTO dhc_trait_review (category, slug, decision, suggested, note, who, agreed_to, updated_at)
	 VALUES ('%s','%s','%s','%s','%s','%s','%s', NOW())
	 ON DUPLICATE KEY UPDATE
	   decision = VALUES(decision), suggested = VALUES(suggested),
	   note = VALUES(note), who = VALUES(who), agreed_to = VALUES(agreed_to),
	   updated_at = NOW()",
	$conn->real_escape_string($cat),
	$conn->real_escape_string($slug),
	$conn->real_escape_string($dec),
	$conn->real_escape_string($sug),
	$conn->real_escape_string($note),
	$conn->real_escape_string($who),
	$conn->real_escape_string($agreed));

if (!$conn->query($sql)) {
	error_log('trait-review-save: ' . $conn->error);
	tr_out(false, 'could not save');
}
tr_out(true);
