<?php
/*
 * lib/dhcpoll-lib.php -- one question, asked in the platform, answered once.
 *
 * WHY THIS EXISTS. The mint price has to be decided by the people who would
 * pay it, and the artist asked the same thing independently: "maybe we could
 * ask collectors how much are they willing to pay". Discord answers that with
 * whoever is awake and loudest; the DHC pages answer it with the people who
 * actually hold Fighters, each of them once, signed in, countable.
 *
 * SLUG-KEYED, BECAUSE A SECOND POLL COSTS NOTHING THIS WAY and a second
 * single-purpose table costs a schema. The question itself lives in PHP
 * rather than the database: there is one of them, it is written once, and a
 * CMS for a thing with one row is a CMS nobody maintains.
 *
 * WHAT IT RECORDS BESIDES THE ANSWER. How many Fighters the voter had at the
 * moment they voted. "What would you pay" from somebody with eleven Fighters
 * and from somebody with none are different facts, and a single percentage
 * that mixes them answers nothing. Captured at vote time rather than read
 * later, because the roster moves.
 *
 * NOBODY IS ASKED TWICE. A vote can be CHANGED -- people reconsider, and a
 * poll that locks the first instinct measures the instinct rather than the
 * opinion -- but the panel does not reappear once answered or dismissed.
 *
 * NOTHING IN THIS FILE PRINTS.
 */

/** Rows are tiny and this is read on every DHC page, so it installs lazily. */
function dhcpoll_install($conn) {
	static $done = false;
	if ($done) return true;
	$done = true;
	@$conn->query(
		"CREATE TABLE IF NOT EXISTS dhc_poll_votes (
			slug       VARCHAR(40)  NOT NULL,
			user_id    INT UNSIGNED NOT NULL,
			choice     VARCHAR(40)  NOT NULL,
			fighters   INT UNSIGNED NOT NULL DEFAULT 0,
			created_at DATETIME     NOT NULL,
			updated_at DATETIME     NOT NULL,
			PRIMARY KEY (slug, user_id),
			KEY by_choice (slug, choice)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	return true;
}

/**
 * The poll that is open, or null.
 *
 * ONE AT A TIME, ON PURPOSE. Two questions on the same strip is a survey, and
 * a survey is something people close rather than answer.
 */
function dhcpoll_current() {
	return array(
		'slug'  => 'mint-price-2026-12',
		'title' => 'What would you pay to mint a Fighter?',
		'intro' => 'Minting puts your Fighter on Cardano, in your own wallet, for good. '
		         . 'Most of what you pay goes straight to Maxingo, who draws every trait. '
		         . 'We have not set the price yet - this is us asking first.',
		/*
		 * THE DISCOUNT LINE IS SHOWN BEFORE VOTING, because most of the people
		 * answering will not pay the list price and an answer given without
		 * knowing that is an answer to a different question.
		 */
		'note'  => 'Holders pay less: 5% off for Members, 10% Elite, 20% Inner Circle, '
		         . 'and 1% more per Diamond Skull, up to 25% off.',
		/*
		 * HIGHEST FIRST. Some order has to be chosen and every order biases;
		 * descending at least stops the cheapest option being where the eye
		 * comes to rest.
		 *
		 * AND THE LAST OPTION IS THE IMPORTANT ONE. Without "I would not mint
		 * at any price" the poll cannot tell cheap-enough from not-interested,
		 * and those call for opposite decisions -- one says lower the price,
		 * the other says the price is not the problem.
		 */
		'options' => array(
			array('id' => '20', 'label' => '$20',  'sub' => 'about 160 ADA today'),
			array('id' => '15', 'label' => '$15',  'sub' => 'about 125 ADA today'),
			array('id' => '12', 'label' => '$12',  'sub' => 'about 100 ADA today'),
			array('id' => '8',  'label' => '$8',   'sub' => 'about 65 ADA today'),
			array('id' => 'no', 'label' => 'I would not mint', 'sub' => 'at any price'),
		),
	);
}

/** Is this poll taking answers? Closed by default, like the mint gate. */
function dhcpoll_is_open($conn) {
	$r = @$conn->query("SELECT v FROM dhc_mint_settings WHERE k='poll_open'");
	$row = $r ? $r->fetch_assoc() : null;
	return $row && (string) $row['v'] === 'yes';
}

function dhcpoll_set_open($conn, $open) {
	return (bool) @$conn->query(sprintf(
		"INSERT INTO dhc_mint_settings (k,v) VALUES ('poll_open','%s')
		 ON DUPLICATE KEY UPDATE v = VALUES(v)", $open ? 'yes' : 'no'));
}

/** This user's answer, or '' if they have not given one. */
function dhcpoll_answer($conn, $slug, $userId) {
	if ($userId <= 0) return '';
	dhcpoll_install($conn);
	$r = @$conn->query(sprintf(
		"SELECT choice FROM dhc_poll_votes WHERE slug='%s' AND user_id=%d LIMIT 1",
		$conn->real_escape_string($slug), (int) $userId));
	if (!$r || !$r->num_rows) return '';
	return (string) $r->fetch_assoc()['choice'];
}

/**
 * Record a vote. Returns false if the choice is not one of the options.
 *
 * THE CHOICE IS CHECKED AGAINST THE POLL, not merely escaped. A value that is
 * safe to store is not the same as a value that means anything, and a poll
 * with a write-in option nobody designed is a poll with a bar chart nobody
 * can read.
 */
function dhcpoll_vote($conn, $slug, $userId, $choice, $fighters = 0) {
	$poll = dhcpoll_current();
	if (!$poll || $poll['slug'] !== $slug || $userId <= 0) return false;

	$valid = false;
	foreach ($poll['options'] as $o) if ($o['id'] === $choice) $valid = true;
	if (!$valid) return false;

	dhcpoll_install($conn);
	return (bool) @$conn->query(sprintf(
		"INSERT INTO dhc_poll_votes (slug, user_id, choice, fighters, created_at, updated_at)
		 VALUES ('%s',%d,'%s',%d,NOW(),NOW())
		 ON DUPLICATE KEY UPDATE choice=VALUES(choice), fighters=VALUES(fighters),
		                         updated_at=NOW()",
		$conn->real_escape_string($slug), (int) $userId,
		$conn->real_escape_string($choice), (int) $fighters));
}

/**
 * Results: choice => array('all', 'holders', 'none').
 *
 * SPLIT BY WHETHER THEY HOLD ANYTHING TO MINT. The headline number mixes
 * people who would be buying with people who are answering about somebody
 * else's purchase, and those are not the same evidence.
 */
function dhcpoll_results($conn, $slug) {
	dhcpoll_install($conn);
	$out = array('total' => 0, 'holders' => 0, 'by' => array());
	$r = @$conn->query(sprintf(
		"SELECT choice, COUNT(*) n, SUM(fighters > 0) h
		 FROM dhc_poll_votes WHERE slug='%s' GROUP BY choice",
		$conn->real_escape_string($slug)));
	if (!$r) return $out;
	while ($row = $r->fetch_assoc()) {
		$n = (int) $row['n']; $h = (int) $row['h'];
		$out['by'][(string) $row['choice']] = array('all' => $n, 'holders' => $h, 'none' => $n - $h);
		$out['total']   += $n;
		$out['holders'] += $h;
	}
	return $out;
}

/** How many live Fighters this user has, for the record kept with their vote. */
function dhcpoll_fighter_count($conn, $userId) {
	$r = @$conn->query(sprintf(
		"SELECT COUNT(*) n FROM dhc_fighters
		 WHERE user_id=%d AND invalid=0 AND disassembled_at IS NULL", (int) $userId));
	return $r && $r->num_rows ? (int) $r->fetch_assoc()['n'] : 0;
}
