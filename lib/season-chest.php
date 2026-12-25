<?php
/**
 * lib/season-chest.php -- a present for anyone who turns up on a holiday.
 *
 * One chest per member per holiday. It holds DIAMOND, consumables, and
 * weapons and armor dropped straight into their realm's unclaimed log --
 * the same place a night's Armory and Factory production lands, so it
 * arrives somewhere they already know how to collect from.
 *
 * ---------------------------------------------------------------------
 * IT IS A REGISTRY, NOT A CHEST.
 * ---------------------------------------------------------------------
 * "We could actually do a chest for every major holiday." So adding one
 * is an entry in season_events() and nothing else: a window, a tint, a
 * line of copy and a payload. No new table, no new endpoint, no new
 * modal, no new admin page, no new harness.
 *
 * Eight are seeded: Christmas, New Year, Valentine's, St Patrick's,
 * Easter, Independence Day, Halloween and Thanksgiving. Each is open for
 * A WEEK from the day itself, which is the difference between a present
 * and a trap -- somebody who only logs in at weekends should not lose
 * theirs to a calendar.
 *
 * ---------------------------------------------------------------------
 * THE CLAIM IS THE INSERT, AND THAT IS THE WHOLE RACE CONDITION STORY.
 * ---------------------------------------------------------------------
 * The marker row goes in FIRST, behind a UNIQUE KEY on (user_id, event),
 * and the present is only paid if that insert actually created a row.
 * Two tabs, a double tap, a retried request -- the second insert loses
 * to the index and pays nothing.
 *
 * This matters more than it looks, because `mysqli_report` is OFF
 * platform-wide: a duplicate-key insert does not throw, it quietly
 * returns false. Code that checked "have they claimed?" with a SELECT
 * and then paid would have a window between the two, and the failure
 * mode is handing out a thousand DIAMOND twice. There is no window here
 * -- the database decides, once.
 *
 * ---------------------------------------------------------------------
 * IT IS HANDED OVER, NOT QUEUED. AND NOTHING NEEDS A REALM.
 * ---------------------------------------------------------------------
 * The first version wrote rows into `realms_logs` -- the queue a night's
 * Armory and Factory production lands in -- which meant the present sat
 * behind a Collect button and, worse, was impossible for a member with
 * no realm.
 *
 * That was reading the plumbing backwards. `realms_logs` is only a
 * DELIVERY QUEUE; claimRealmLogs() empties it by calling updateGear()
 * and updateAmount(), and BOTH OF THOSE ARE KEYED ON user_id. Gear and
 * consumables belong to the member, not to their realm -- which is why
 * they can be spent in a realm or taken into a Gauntlet.
 *
 * So the chest calls those two directly. The member simply has the
 * weapons and armor the moment they open it, realm or no realm, and
 * there is no second button between a present and the person it is
 * for.
 *
 * ---------------------------------------------------------------------
 * MIGRATION. One table, no changes to any existing one. admin-season.php
 * can create it with a button, because the owner is routinely on a phone
 * and these go live on a specific morning -- "run this SQL" is not a
 * deployment plan for a present.
 * ---------------------------------------------------------------------
 *
 * EVERY READ FAILS CLOSED. A question that cannot be answered -- no
 * table, no connection, no session -- reads as "already claimed", so a
 * missing migration makes the feature silent rather than making it hand
 * out presents on repeat. Same rule lib/return-gift.php follows.
 */

/* ---- THE CALENDAR ----------------------------------------------------
 *
 * All times are SERVER time. Each window is explicit rather than
 * computed from a date, so a holiday can be widened, narrowed or moved
 * in one line -- and admin-season.php prints every window, says which is
 * open now, and refuses to let two overlap.
 *
 * `recap` adds the Yearly Recap link, and only Christmas and New Year
 * have it: a year is the thing those two mark, and "see your year" on
 * the Fourth of July is a link to a page about something else.
 *
 * `tint` is a pair of CSS filters: one for the chest, one for the glow.
 * The source art is GREYSCALE -- a black chest with silver fittings --
 * so hue-rotate() on its own rotates nothing at all. sepia() is what
 * injects a hue for the rotation to steer. Get that wrong and the chest
 * still renders; it is just the same black chest it is all year, and
 * nobody finds out until the holiday.
 */
function season_events() {
	return array(

		'xmas2026' => array(
			'label'   => 'Christmas',
			'opens'   => '2026-12-25 00:00:00',
			'closes'  => '2027-01-01 00:00:00',   /* through to New Year, for stragglers */
			'eyebrow' => 'Merry Christmas from Skulliance',
			'title'   => 'There&rsquo;s something under the tree',
			'blurb'   => 'Thank you for a year of sieges, raids, crypts and very '
			           . 'questionable skull-based decisions. Open it.',
			'opened'  => 'Happy Christmas. Here is what was in it.',
			'accent'  => '#5ec07f',
			'edge'    => 'rgba(214,58,58,.45)',
			/* THE YEARLY RECAP, on the two chests where a year is the
			   thing being marked. Offering "see your year" at Easter is a
			   link to a page about something else. */
			'recap'   => true,
			'tint'    => array(
				'chest' => 'sepia(1) saturate(7) hue-rotate(-30deg) brightness(.95)',
				'glow'  => 'sepia(1) saturate(6) hue-rotate(55deg)',
			),
			'payload' => array(
				'diamond'     => 1000,
				'consumables' => array('count' => 4, 'from' => array(1, 3, 5, 6, 7)),
				'weapons'     => array('count' => 2, 'tiers' => array(3, 4, 5)),
				'armor'       => array('count' => 2, 'tiers' => array(3, 4, 5)),
			),
		),

		'newyear2027' => array(
			'label'   => 'New Year',
			'opens'   => '2027-01-01 00:00:00',
			'closes'  => '2027-01-08 00:00:00',
			'eyebrow' => 'Happy New Year from Skulliance',
			'title'   => 'A gold chest to start the year',
			'blurb'   => 'A new year, a clean board and everything still to play for. '
			           . 'Take this with you.',
			'opened'  => 'Here&rsquo;s to the new year. Here is what was in it.',
			'accent'  => '#ffd98a',
			'edge'    => 'rgba(255,200,90,.5)',
			'recap'   => true,
			/* GOLD. Barely rotated off sepia's own hue and brightened --
			   a big rotation here lands on brass or lime, not on gold. */
			'tint'    => array(
				'chest' => 'sepia(1) saturate(4) hue-rotate(2deg) brightness(1.18)',
				'glow'  => 'sepia(1) saturate(3) hue-rotate(5deg) brightness(1.25)',
			),
			'payload' => array(
				'diamond'     => 1000,
				'consumables' => array('count' => 4, 'from' => array(1, 3, 5, 6, 7)),
				'weapons'     => array('count' => 2, 'tiers' => array(4, 5)),
				'armor'       => array('count' => 2, 'tiers' => array(4, 5)),
			),
		),


		/* ---- the rest of the year ------------------------------------
		 *
		 * A SMALLER PRESENT THAN THE BIG TWO, deliberately. Christmas and
		 * New Year pay a thousand DIAMOND; if every holiday did, none of
		 * them would feel like anything. These are a quarter of that with
		 * one piece of gear each -- a nice surprise on the day rather
		 * than an eighth income stream.
		 *
		 * Dates are the real ones for 2027: Easter Sunday is 28 March and
		 * US Thanksgiving is the fourth Thursday, 25 November. These are
		 * explicit rather than computed because Easter is a lunar
		 * calculation and Thanksgiving is an ordinal weekday -- both of
		 * them are the kind of thing that is wrong once every few years
		 * in a way nobody notices until the day.
		 */

		'valentines2027' => array(
			'label'   => "Valentine's Day",
			'opens'   => '2027-02-14 00:00:00',
			'closes'  => '2027-02-21 00:00:00',
			'eyebrow' => 'Happy Valentine\'s Day',
			'title'   => 'Somebody left you something',
			'blurb'   => 'Skulls are not known for their warmth. Consider this an exception.',
			'opened'  => 'With love, from the crypt. Here is what was in it.',
			'accent'  => '#ff8fb0',
			'edge'    => 'rgba(255,120,160,.45)',
			'tint'    => array(
				'chest' => 'sepia(1) saturate(7) hue-rotate(-38deg) brightness(1.12)',
				'glow'  => 'sepia(1) saturate(8) hue-rotate(-52deg) brightness(1.1)',
			),
			'payload' => array(
				'diamond'     => 250,
				'consumables' => array('count' => 2, 'from' => array(1, 2, 3, 4, 6)),
				'weapons'     => array('count' => 1, 'tiers' => array(2, 3, 4)),
				'armor'       => array('count' => 1, 'tiers' => array(2, 3, 4)),
			),
		),

		'stpatricks2027' => array(
			'label'   => "St Patrick's Day",
			'opens'   => '2027-03-17 00:00:00',
			'closes'  => '2027-03-24 00:00:00',
			'eyebrow' => 'Happy St Patrick\'s Day',
			'title'   => 'The luck is in the box',
			'blurb'   => 'No pot, no rainbow, no leprechaun. Just a chest, which is better.',
			'opened'  => 'The luck held. Here is what was in it.',
			'accent'  => '#5ec07f',
			'edge'    => 'rgba(60,170,90,.5)',
			'tint'    => array(
				'chest' => 'sepia(1) saturate(5) hue-rotate(58deg) brightness(1.02)',
				'glow'  => 'sepia(1) saturate(6) hue-rotate(62deg) brightness(1.1)',
			),
			'payload' => array(
				'diamond'     => 250,
				'consumables' => array('count' => 2, 'from' => array(1, 2, 3, 4, 6)),
				'weapons'     => array('count' => 1, 'tiers' => array(2, 3, 4)),
				'armor'       => array('count' => 1, 'tiers' => array(2, 3, 4)),
			),
		),

		'easter2027' => array(
			'label'   => 'Easter',
			'opens'   => '2027-03-28 00:00:00',   /* Easter Sunday 2027 */
			'closes'  => '2027-04-04 00:00:00',
			'eyebrow' => 'Happy Easter',
			'title'   => 'One very large egg',
			'blurb'   => 'It is a chest, technically. Nobody is going to check.',
			'opened'  => 'Found it. Here is what was in it.',
			'accent'  => '#c9a8ff',
			'edge'    => 'rgba(190,160,255,.45)',
			'tint'    => array(
				'chest' => 'sepia(1) saturate(3) hue-rotate(-75deg) brightness(1.25)',
				'glow'  => 'sepia(1) saturate(3) hue-rotate(28deg) brightness(1.3)',
			),
			'payload' => array(
				'diamond'     => 250,
				'consumables' => array('count' => 2, 'from' => array(1, 2, 3, 4, 6)),
				'weapons'     => array('count' => 1, 'tiers' => array(2, 3, 4)),
				'armor'       => array('count' => 1, 'tiers' => array(2, 3, 4)),
			),
		),

		'independence2027' => array(
			'label'   => 'Independence Day',
			'opens'   => '2027-07-04 00:00:00',
			'closes'  => '2027-07-11 00:00:00',
			'eyebrow' => 'Happy Fourth of July',
			'title'   => 'Something loud for the fourth',
			'blurb'   => 'Fireworks are temporary. DIAMOND is not.',
			'opened'  => 'Happy Fourth. Here is what was in it.',
			'accent'  => '#7fb2ff',
			'edge'    => 'rgba(200,60,60,.5)',
			/* Red chest, blue glow. Blue is the far side of the wheel
			   from sepia, hence the big rotation. */
			'tint'    => array(
				'chest' => 'sepia(1) saturate(7) hue-rotate(-28deg) brightness(1.02)',
				'glow'  => 'sepia(1) saturate(6) hue-rotate(175deg) brightness(1.05)',
			),
			'payload' => array(
				'diamond'     => 250,
				'consumables' => array('count' => 2, 'from' => array(1, 3, 4, 5, 6)),
				'weapons'     => array('count' => 1, 'tiers' => array(3, 4, 5)),
				'armor'       => array('count' => 1, 'tiers' => array(3, 4, 5)),
			),
		),

		'halloween2027' => array(
			'label'   => 'Halloween',
			'opens'   => '2027-10-31 00:00:00',
			'closes'  => '2027-11-07 00:00:00',
			'eyebrow' => 'Happy Halloween',
			'title'   => 'This one is on theme',
			'blurb'   => 'A chest with a skull on it, on the night of the year it makes '
			           . 'the most sense. Finally.',
			'opened'  => 'Trick handled. Here is the treat.',
			'accent'  => '#ff9b3d',
			'edge'    => 'rgba(255,140,40,.55)',
			/*
			 * BLACK CHEST, ORANGE GLOW -- and the black is the art exactly
			 * as it is. The source is already a black chest with silver
			 * fittings, so Halloween is the one holiday of the eight that
			 * wants NO tint on the body at all; anything else is a worse
			 * version of what is already there. Only the glow is steered.
			 */
			'tint'    => array(
				'chest' => 'none',
				'glow'  => 'sepia(1) saturate(8) hue-rotate(-12deg) brightness(1.2)',
			),
			'payload' => array(
				'diamond'     => 250,
				'consumables' => array('count' => 2, 'from' => array(1, 3, 4, 5, 6)),
				'weapons'     => array('count' => 1, 'tiers' => array(3, 4, 5)),
				'armor'       => array('count' => 1, 'tiers' => array(3, 4, 5)),
			),
		),

		'thanksgiving2027' => array(
			'label'   => 'Thanksgiving',
			'opens'   => '2027-11-25 00:00:00',   /* fourth Thursday 2027 */
			'closes'  => '2027-12-02 00:00:00',
			'eyebrow' => 'Happy Thanksgiving',
			'title'   => 'Thanks for turning up all year',
			'blurb'   => 'You held walls, cleared crypts and lost a frankly alarming '
			           . 'number of guardians. We noticed.',
			'opened'  => 'Much obliged. Here is what was in it.',
			'accent'  => '#e0a95c',
			'edge'    => 'rgba(200,140,60,.5)',
			/* RUSSET, NOT GOLD. At a small rotation this landed close
			   enough to the New Year chest that the two were hard to tell
			   apart side by side -- so it is pushed toward brown and
			   dimmed, which is the right direction for autumn anyway. */
			'tint'    => array(
				'chest' => 'sepia(1) saturate(5) hue-rotate(-20deg) brightness(.9)',
				'glow'  => 'sepia(1) saturate(4) hue-rotate(-14deg) brightness(1.0)',
			),
			'payload' => array(
				'diamond'     => 250,
				'consumables' => array('count' => 2, 'from' => array(1, 3, 4, 5, 6)),
				'weapons'     => array('count' => 1, 'tiers' => array(3, 4, 5)),
				'armor'       => array('count' => 1, 'tiers' => array(3, 4, 5)),
			),
		),

	);
}

/* ---- AND ONE THAT IS NOT ON THE CALENDAR -----------------------------
 *
 * REQUESTED: "a normal chest for a user's anniversary. We have created
 * date for users that can be used."
 *
 * THE ONLY EVENT WHOSE WINDOW IS DIFFERENT FOR EVERY MEMBER, which is
 * why it is built rather than listed: there is no row that could sit in
 * season_events() and be right for more than one person. Everything
 * downstream -- the modal, the claim, the lock, the admin preview --
 * takes an event array and does not care where it came from, so this
 * returns one of exactly the same shape.
 *
 * A NORMAL CHEST. No tint on either layer: the art as it is, with its
 * own teal light. Seven of the eight holidays are a costume; this one is
 * the chest itself, which is the right note for "you have been here a
 * year".
 *
 * NOT IN THE FIRST YEAR. An anniversary is a year having passed, so
 * somebody who joined last month gets nothing -- and the key carries the
 * calendar year, so it is one chest per anniversary rather than one ever.
 */
function season_anniv_event($years, $opens) {
	$years = max(1, intval($years));
	$n = $years . ($years === 1 ? ' year' : ' years');
	return array(
		'label'   => 'Anniversary',
		'opens'   => $opens,
		'closes'  => date('Y-m-d H:i:s', strtotime($opens) + 7 * 86400),
		'eyebrow' => 'Happy anniversary',
		'title'   => $n . ' on Skulliance',
		'blurb'   => 'You joined us ' . $n . ' ago and you are still here, which is either '
		           . 'loyalty or stubbornness. Either way, this is for you.',
		'opened'  => 'Here is to the next one. Here is what was in it.',
		'accent'  => '#5ee0c8',
		'edge'    => 'rgba(94,224,200,.45)',
		'tint'    => array('chest' => 'none', 'glow' => 'none'),
		'payload' => array(
			'diamond'     => 500,
			'consumables' => array('count' => 3, 'from' => array(1, 3, 4, 5, 6, 7)),
			'weapons'     => array('count' => 1, 'tiers' => array(3, 4, 5)),
			'armor'       => array('count' => 1, 'tiers' => array(3, 4, 5)),
		),
	);
}

/**
 * Is it this member's anniversary week? Returns array($key, $event) or null.
 *
 * THE WINDOW IS THE SAME WEEK EVERY HOLIDAY GETS, starting at midnight
 * on the day itself.
 *
 * A 29 FEBRUARY SIGNUP lands on 1 March in a common year, because
 * mktime overflows the day rather than refusing it. That is the right
 * answer -- the alternative is somebody receiving an anniversary chest
 * three times a decade.
 */
function season_anniversary($conn, $user_id, $now = null) {
	$user_id = intval($user_id);
	if ($user_id <= 0) return null;
	$t = ($now === null) ? time() : (is_int($now) ? $now : strtotime($now));
	if (!$t) return null;

	$r = $conn->query("SELECT date_created FROM users WHERE id = $user_id LIMIT 1");
	if (!$r || $r->num_rows === 0) return null;      /* unknown: no chest */
	$row = $r->fetch_assoc();
	$joined = strtotime((string) $row['date_created']);
	if (!$joined) return null;

	/*
	 * THE ANNIVERSARY THAT HAS MOST RECENTLY PASSED, not this calendar
	 * year's -- somebody who joined in December and visits on 2 January
	 * is still inside their week, and anchoring on the current year
	 * would hand them next December's chest instead.
	 */
	$y = (int) date('Y', $t);
	$a = mktime(0, 0, 0, (int) date('n', $joined), (int) date('j', $joined), $y);
	if ($a > $t) $a = mktime(0, 0, 0, (int) date('n', $joined), (int) date('j', $joined), $y - 1);

	$years = (int) date('Y', $a) - (int) date('Y', $joined);
	if ($years < 1) return null;                     /* not yet a year */
	if ($t < $a || $t >= $a + 7 * 86400) return null;

	$opens = date('Y-m-d H:i:s', $a);
	return array('anniv' . date('Y', $a), season_anniv_event($years, $opens));
}

/* The seven the Factory makes and the daily reward pays, by id. */
function season_consumable_names() {
	return array(
		1 => array('Random Reward',  'icons/random-reward.png'),
		2 => array('25% Success',    'icons/25-success.png'),
		3 => array('Fast Forward',   'icons/fast-forward.png'),
		4 => array('50% Success',    'icons/50-success.png'),
		5 => array('75% Success',    'icons/75-success.png'),
		6 => array('Double Rewards', 'icons/double-rewards.png'),
		7 => array('100% Success',   'icons/100-success.png'),
	);
}

/** One event by key, or null. */
function season_event($key) {
	$all = season_events();
	return isset($all[$key]) ? $all[$key] : null;
}

/** Is a given event's window open? `$now` is for the harness and the preview. */
function season_open($key, $now = null) {
	$e = season_event($key);
	if (!$e) return false;
	$t = ($now === null) ? time() : (is_int($now) ? $now : strtotime($now));
	$a = strtotime($e['opens']);
	$b = strtotime($e['closes']);
	if (!$t || !$a || !$b) return false;          /* unparseable: closed */
	return ($t >= $a && $t < $b);
}

/**
 * Which chest is live right now, or ''.
 *
 * FIRST MATCH WINS, and the harness refuses to let two windows overlap
 * -- with a growing calendar that is the mistake waiting to happen, and
 * the symptom would be one holiday silently eating another.
 */
function season_active($now = null) {
	foreach (season_events() as $key => $e) {
		if (season_open($key, $now)) return $key;
	}
	return '';
}

/** The migration, in one place, so the admin button and the header agree. */
function season_schema() {
	return "CREATE TABLE IF NOT EXISTS season_chest (
  id           INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  user_id      INT NOT NULL,
  event        VARCHAR(32) NOT NULL,
  diamond      INT NOT NULL DEFAULT 0,
  realm_id     INT NOT NULL DEFAULT 0,
  date_created DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY one_per_event (user_id, event),
  INDEX (event)
)";
}

/**
 * Does the table exist?
 *
 * SEPARATE FROM season_claimed(), which deliberately cannot tell the
 * difference between "no table" and "already claimed" -- it fails
 * closed, which is right for the member-facing path and useless for an
 * admin trying to find out why nothing is happening.
 */
function season_table_ready($conn) {
	$r = $conn->query("SHOW TABLES LIKE 'season_chest'");
	return ($r !== false && $r->num_rows > 0);
}

/**
 * Has this member already had this one?
 *
 * FAILS CLOSED: a query that cannot run answers "yes, already had it".
 */
function season_claimed($conn, $user_id, $key) {
	$user_id = intval($user_id);
	/*
	 * THE KEY DOES NOT HAVE TO BE IN THE REGISTRY, and requiring it was a
	 * bug that cost the whole anniversary feature: `anniv2027` is built
	 * per member and is in no list, so `!season_event($key)` answered
	 * "already claimed" for every member every time and the chest could
	 * never appear for anybody. It renders perfectly; it simply never
	 * runs. All this needs is a key it can safely put in a WHERE.
	 */
	if ($user_id <= 0 || !is_string($key) || $key === '') return true;
	$k = $conn->real_escape_string($key);
	$r = $conn->query("SELECT id FROM season_chest
	                   WHERE user_id = $user_id AND event = '$k' LIMIT 1");
	if ($r === false) return true;                /* no table yet: silent */
	return $r->num_rows > 0;
}

/** How many have been taken, for the admin page. 0 if it cannot be asked. */
function season_taken($conn, $key) {
	$k = $conn->real_escape_string($key);
	$r = $conn->query("SELECT COUNT(*) AS n FROM season_chest WHERE event = '$k'");
	if (!$r || $r->num_rows === 0) return 0;
	$row = $r->fetch_assoc();
	return intval($row['n']);
}

/** The realm this member's gear would go to, or 0. */
function season_realm_id($conn, $user_id) {
	$user_id = intval($user_id);
	if ($user_id <= 0) return 0;
	$r = $conn->query("SELECT id FROM realms
	                   WHERE user_id = $user_id AND active = 1 LIMIT 1");
	if (!$r || $r->num_rows === 0) return 0;
	$row = $r->fetch_assoc();
	return intval($row['id']);
}

/*
 * The realm is RECORDED but no longer GATES anything -- it is useful to
 * know afterwards how many of these went to members without one.
 */

/** Open, signed in, and not already taken. */
function season_eligible($conn, $user_id, $key, $now = null) {
	if (intval($user_id) <= 0) return false;
	if (!season_open($key, $now)) return false;
	return !season_claimed($conn, $user_id, $key);
}

/**
 * WHICH CHEST IS WAITING FOR THIS MEMBER, if any.
 *
 * Returns array($key, $event) or null. The calendar first, then their
 * own anniversary -- so a member whose anniversary falls on Halloween
 * gets Halloween this year and their anniversary chest next year rather
 * than losing one of the two silently. Both are one-per-member-per-key,
 * so nothing is lost permanently either way.
 *
 * EVERY CALLER GOES THROUGH THIS. The modal and the claim endpoint ask
 * the same question of the same function, or the thing that is shown and
 * the thing that is paid can differ.
 */
function season_for_user($conn, $user_id, $now = null) {
	$user_id = intval($user_id);
	if ($user_id <= 0) return null;
	$key = season_active($now);
	if ($key !== '' && !season_claimed($conn, $user_id, $key)) {
		return array($key, season_event($key));
	}
	$an = season_anniversary($conn, $user_id, $now);
	if ($an && !season_claimed($conn, $user_id, $an[0])) return $an;
	return null;
}

/**
 * Take it.
 *
 * Returns the same shape whether it paid or not, so a caller never has
 * to branch on null: ['claimed' => bool, 'event' => string,
 * 'diamond' => int, 'realm_id' => int,
 * 'consumables' => [[name, icon, qty]],
 * 'weapons' => [[id,name,level]], 'armor' => [[id,name,level]]].
 *
 * `$dry` builds the present and pays nothing, which is what the admin
 * preview runs on -- the preview cannot drift from the real thing,
 * because it IS the real thing with the writes switched off.
 */
function season_grant($conn, $user_id, $key, $dry = false, $now = null, $e = null) {
	$user_id = intval($user_id);
	/*
	 * THE EVENT CAN BE HANDED IN, because the anniversary one is built
	 * per member and is not in the registry to be looked up. Everything
	 * below treats it identically.
	 */
	if ($e === null) $e = season_event($key);
	$out = array('claimed' => false, 'event' => (string) $key, 'diamond' => 0,
	             'realm_id' => 0, 'consumables' => array(),
	             'weapons' => array(), 'armor' => array());
	if (!$e) return $out;

	$pay   = $e['payload'];
	$names = season_consumable_names();

	$realm_id = season_realm_id($conn, $user_id);
	$out['realm_id'] = $realm_id;

	/*
	 * THE PRESENT IS ROLLED ONCE, HERE, and the same roll is both shown
	 * and written. Two rolls -- one to display and one to pay -- is how a
	 * chest ends up naming a sword it did not hand over.
	 *
	 * The tuple carries the consumable id as well as its name and icon,
	 * so the writer below does not have to look anything up again.
	 */
	$out['consumables'] = season_roll_items($pay['consumables'], $names);
	$out['diamond'] = intval($pay['diamond']);
	/*
	 * THE GEAR IS NAMED, NOT COUNTED.
	 *
	 * "2 weapons" is a number; "Bone Cleaver (T4)" is a present. The rows
	 * are picked here, once, and the SAME picks are both shown and
	 * written -- so the chest cannot name one thing and deliver another,
	 * which two separate ORDER BY RAND() queries certainly would.
	 */
	$out['weapons'] = season_pick($conn, 'weapons', $pay['weapons']);
	$out['armor']   = season_pick($conn, 'armor',   $pay['armor']);

	if ($dry) { $out['claimed'] = true; return $out; }

	/* An event handed in brings its own window; one from the registry is
	   checked against it. Either way it must not already be taken. */
	$openNow = isset($e['opens'], $e['closes'])
	         ? (($now === null ? time() : (is_int($now) ? $now : strtotime($now))) >= strtotime($e['opens'])
	            && ($now === null ? time() : (is_int($now) ? $now : strtotime($now))) < strtotime($e['closes']))
	         : false;
	if (!$openNow || season_claimed($conn, $user_id, $key)) return $out;

	/*
	 * THE LOCK. Everything below this line runs at most once per member
	 * per event, because the UNIQUE KEY says so. An insert that loses the
	 * race returns false and we leave without paying anything.
	 */
	$k   = $conn->real_escape_string($key);
	$dia = intval($pay['diamond']);
	$ok  = $conn->query("INSERT INTO season_chest (user_id, event, diamond, realm_id)
	                     VALUES ($user_id, '$k', $dia, $realm_id)");
	if ($ok === false || $conn->affected_rows < 1) return $out;

	/* DIAMOND -- project_id 7 -- for everyone, realm or not. */
	if ($dia > 0) {
		updateBalance($conn, $user_id, 7, $dia);
		logCredit($conn, $user_id, $dia, 7);
	}

	/*
	 * STRAIGHT INTO THE MEMBER'S OWN STOCK -- the same two calls
	 * claimRealmLogs() makes when somebody presses Collect, so the chest
	 * ends where a collected drop ends and nothing new had to be
	 * invented. The very items and the very gear rows that were named
	 * above, so the chest cannot show one thing and hand over another.
	 */
	foreach ($out['consumables'] as $c) {
		$cid = intval($c[3]); $qty = intval($c[2]);
		if ($cid > 0 && $qty > 0) updateAmount($conn, $user_id, $cid, $qty);
	}
	season_give($conn, $user_id, 'weapon', $out['weapons']);
	season_give($conn, $user_id, 'armor',  $out['armor']);

	$out['claimed'] = true;
	return $out;
}

/**
 * Roll the consumables.
 *
 * ASKED: "why aren't the items, weapons, and armor random?" They were
 * not -- the payload named the exact items and the exact tiers, so every
 * member opened a chest holding the same four things and only the
 * specific sword of a tier varied. A present everybody knows the
 * contents of before they open it is a delivery.
 *
 * `count` picks are drawn from `from`, with repeats allowed and then
 * ADDED UP, so two of something is a possible and pleasant outcome
 * rather than a bug. The roll happens once per claim, in season_grant(),
 * and the result is what is both shown and written.
 */
function season_roll_items($spec, $names) {
	$count = isset($spec['count']) ? intval($spec['count']) : 0;
	$from  = isset($spec['from']) && is_array($spec['from']) ? array_values($spec['from']) : array();
	$rolled = array();
	for ($i = 0; $i < $count && $from; $i++) {
		$cid = intval($from[mt_rand(0, count($from) - 1)]);
		if (!isset($names[$cid])) continue;
		$rolled[$cid] = isset($rolled[$cid]) ? $rolled[$cid] + 1 : 1;
	}
	$out = array();
	foreach ($rolled as $cid => $qty) {
		$out[] = array($names[$cid][0], $names[$cid][1], $qty, $cid);
	}
	return $out;
}

/**
 * The icon for a piece of gear, from its name.
 *
 * THE SAME RULE THE ARMORY ALREADY USES: ajax/get-armory.php builds
 * `icons/<name, lowercased, spaces to hyphens>.png` and falls back to
 * the skull. Deriving it the same way here means a sword looks like
 * itself in the chest and in the realm it lands in -- and that a new
 * weapon added to the catalogue needs no change in this file.
 */
function season_gear_icon($name) {
	return 'icons/' . strtolower(str_replace(' ', '-', trim((string) $name))) . '.png';
}

/**
 * Pick the actual gear rows, by tier, and name them.
 *
 * THESE ARE REAL ROWS OUT OF THE REAL CATALOGUE -- `weapons` and
 * `armor`, the same two tables processArmoryDrops() draws a night's gear
 * from and the same two getUnclaimedRealmLogs() joins to put a name on a
 * drop. Nothing here invents an item: the id, the name and the tier all
 * come out of the table, that id is what updateGear() adds to the
 * member's own stock, and the name is what they are shown.
 *
 * A TIER WITH NO ROW IS SKIPPED, NOT FAKED. processArmoryDrops() does
 * the same: the catalogue is data, and inventing an item_id for a tier
 * nobody has defined writes a realm log line that renders blank forever.
 * Skipping gives an honestly lighter chest rather than one that promises
 * an item which does not exist.
 *
 * ORDER BY RAND() so the same tier is not the same sword for everybody.
 * A present everyone got an identical copy of reads as a mailshot.
 */
function season_pick($conn, $table, $spec) {
	$table = ($table === 'weapons') ? 'weapons' : 'armor';
	$count = isset($spec['count']) ? intval($spec['count']) : 0;
	$tiers = isset($spec['tiers']) && is_array($spec['tiers'])
	       ? array_values($spec['tiers']) : array();
	$out = array();
	for ($i = 0; $i < $count && $tiers; $i++) {
		/* A TIER PER PIECE, then a row of that tier. Rolling the tier is
		   what makes two members' chests actually differ; rolling only
		   the row inside a fixed tier meant everyone got the same grade
		   of weapon every time. */
		$tier = intval($tiers[mt_rand(0, count($tiers) - 1)]);
		$r = $conn->query("SELECT id, name, level FROM $table
		                   WHERE level = $tier ORDER BY RAND() LIMIT 1");
		if (!$r || $r->num_rows === 0) continue;
		$row = $r->fetch_assoc();
		$out[] = array('id'    => intval($row['id']),
		               'name'  => (string) $row['name'],
		               'level' => intval($row['level']),
		               'icon'  => season_gear_icon($row['name']));
	}
	return $out;
}

/** Those exact rows into the member's own gear, one at a time. */
function season_give($conn, $user_id, $type, $picks) {
	$user_id = intval($user_id);
	$type    = ($type === 'weapon') ? 'weapon' : 'armor';
	foreach ($picks as $g) {
		$gid = intval($g['id']);
		if ($gid <= 0) continue;
		updateGear($conn, $user_id, $type, $gid, 1);
	}
}
