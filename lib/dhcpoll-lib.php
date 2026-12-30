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
		/*
		 * "FAIR", NOT "WOULD YOU PAY". The second asks people to guess the
		 * lowest number we might accept, and they answer accordingly. The
		 * first asks what the thing is worth, which is the question we
		 * actually need answered -- and it is the one somebody can answer
		 * generously without feeling fleeced for doing it.
		 */
		'title' => 'What feels like a fair price to mint a Fighter?',
		'intro' => 'Minting puts your Fighter on Cardano, in your own wallet, for good. '
		         . 'We have not set the price yet - this is us asking first. '
		         . 'Drag it to whatever you think is fair.',
		/*
		/*
		 * WHAT THE MONEY BUYS, WHICH IS NOT THE TOKEN.
		 *
		 * The artist's share is what would fund NEW traits -- so the price is
		 * really a budget for how fast the collection grows, and somebody
		 * pricing it without knowing that is answering a smaller question
		 * than the one being asked.
		 *
		 * THE TRUE VERSION OF THE PAST IS THE BETTER PITCH. A draft said
		 * "every piece in the assembler was commissioned this way", which was
		 * wrong twice: the original traits came from the DHC2 collection, and
		 * nothing has ever been funded by mint money because the mint has
		 * never run.
		 *
		 * What is true is stronger. THREE BATCHES have been paid for already,
		 * by donation rather than by anything the collection earned -- so
		 * the question is not whether this works, it is how fast it can go
		 * once it finally pays for itself. Reaching for the false version
		 * would have traded that away for nothing.
		 *
		 * WHO DONATED IS DELIBERATELY NOT SAID. It is somebody else's
		 * business to disclose, and this is a claim about money on a page
		 * every player reads -- two drafts were already wrong about this
		 * history, so the line stays at what is certainly true.
		 *
		 * Said separately from the intro because it is the part that changes
		 * the answer, and burying it in a paragraph about wallets is how it
		 * gets skimmed.
		 */
		'why'   => 'Most of what you pay goes straight to Maxingo, who draws the traits. '
		         . 'Three batches have been paid for so far by donation - the collection has '
		         . 'never earned anything, and this would be the first. It goes on '
		         . 'commissioning more. The more that goes his way, the faster new traits '
		         . 'arrive: less a fee than a budget for how fast this grows.',
		/*
		 * THE DISCOUNT LINE IS SHOWN BEFORE VOTING, because most of the people
		 * answering will not pay the list price and an answer given without
		 * knowing that is an answer to a different question.
		 */
		/*
		 * THE DISCOUNT LINE LEADS WITH WHO PAYS FOR IT.
		 *
		 * Said plainly because it is the part people get wrong, and getting
		 * it wrong changes their answer: a holder who thinks their discount
		 * comes out of the artist's share either feels bad about using it or
		 * prices lower to compensate. Discounts are capped at exactly the
		 * treasury's share, so the artist is paid in full on the most
		 * discounted mint on the platform -- which is a fact about the
		 * arithmetic, not a promise.
		 */
		'note'  => 'Discounts come out of the Skulliance treasury\'s share only - they never '
		         . 'reduce what Maxingo is paid. Members 5% off, Elite 10%, Inner Circle 15%, '
		         . '5% more per Diamond Skull, 5% for holding the original DHC2 collection, '
		         . 'up to 25% in total.',
		/*
		 * A SLIDER, NOT A LIST OF PRICES.
		 *
		 * Rungs anchor. Whatever numbers we print, people pick from them and
		 * cluster near the middle of them -- so a ladder can mostly confirm
		 * the range we already had in mind. A slider asks what they think is
		 * fair and lets them say it.
		 *
		 * IT STARTS UNSET, which is the part that matters. A thumb parked at
		 * the midpoint is the same anchor as a list with a middle, so there
		 * is no value and no number until they move it, and nothing to submit
		 * until they do.
		 *
		 * THE CEILING IS GENEROUS ON PURPOSE. Somebody who would pay well
		 * over the odds because most of it goes to the artist is exactly the
		 * signal a tight range hides, and the median barely moves for where
		 * the end sits as long as few people reach it.
		 *
		 * AND "I WOULD NOT MINT" IS NOT A PRICE, so it is not on the slider.
		 * Zero means "only if it is free", which is a different person from
		 * one who would not do it at any price, and treating them as the same
		 * answer loses the only distinction that changes what we do next.
		 */
		'type' => 'slider',
		'min'  => 0,
		/*
		 * 100, NOT 50. The ceiling is a claim about what we think the top of
		 * the range is, and a tight one quietly tells generous people their
		 * answer is off the scale. Few will reach it, and the median barely
		 * moves for where it sits.
		 */
		'max'  => 100,
		'step' => 1,
		'refuse' => array('id' => 'no', 'label' => 'I would not mint at any price'),
	);
}

/** ADA for a dollar figure at the live rate, or '' if no rate can be had. */
function dhcpoll_ada_label($usd) {
	static $rate = null;
	if ($rate === null) {
		$rate = 0;
		if (!function_exists('adaprice_usd')) @include_once __DIR__ . '/adaprice-lib.php';
		if (function_exists('adaprice_usd')) {
			$p = adaprice_usd();
			if (!empty($p['ok'])) $rate = (float) $p['usd'];
		}
	}
	if ($rate <= 0 || $usd <= 0) return '';
	$n = (int) round($usd / $rate);
	/* Rounded: "161 ADA" claims a precision the rate does not have and will
	   be wrong by tomorrow anyway. */
	if ($n >= 100) $n = (int) (round($n / 5) * 5);
	return number_format($n) . ' ADA at today\'s rate';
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

	/*
	 * A NUMBER IN RANGE, OR THE REFUSAL. There is no list of options to check
	 * against any more, so the range IS the validation -- and it is checked
	 * here rather than trusted from a slider, because the slider is markup
	 * and anybody can post whatever they like.
	 */
	if ($choice !== $poll['refuse']['id']) {
		if (!preg_match('/^\d{1,4}$/', (string) $choice)) return false;
		$n = (int) $choice;
		if ($n < (int) $poll['min'] || $n > (int) $poll['max']) return false;
		$choice = (string) $n;   /* canonical: "07" and "7" must not be two answers */
	}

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
	$out = array('total' => 0, 'holders' => 0, 'by' => array(),
	             'median' => null, 'median_holders' => null, 'refused' => 0);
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

	/*
	 * THE MEDIAN IS THE HEADLINE, NOT THE MEAN.
	 *
	 * One person dragging to the ceiling to be generous, or to zero to make a
	 * point, moves an average and barely touches a median. The number that
	 * decides a price should not be movable by two people with strong
	 * opinions.
	 *
	 * REFUSALS ARE EXCLUDED FROM IT, because "I would not mint at any price"
	 * is not a low price -- counting it as zero drags the answer down and
	 * says "charge less", when what those people are saying is that price is
	 * not the lever.
	 */
	$all = array(); $held = array();
	$r = @$conn->query(sprintf(
		"SELECT choice, fighters FROM dhc_poll_votes
		 WHERE slug='%s' AND choice REGEXP '^[0-9]+$'",
		$conn->real_escape_string($slug)));
	if ($r) while ($x = $r->fetch_assoc()) {
		$all[] = (int) $x['choice'];
		if ((int) $x['fighters'] > 0) $held[] = (int) $x['choice'];
	}
	$out['median']         = dhcpoll_median($all);
	$out['median_holders'] = dhcpoll_median($held);
	$out['refused']        = isset($out['by']['no']) ? (int) $out['by']['no']['all'] : 0;
	$out['priced']         = count($all);
	return $out;
}

/** Middle value, or null for nothing. Even counts take the lower of the two. */
function dhcpoll_median($vals) {
	if (!$vals) return null;
	sort($vals);
	return (int) $vals[(int) floor((count($vals) - 1) / 2)];
}

/** The artist's share of a mint, for the breakdown under the slider. */
function dhcpoll_artist_share($conn) {
	require_once __DIR__ . '/dhcmint-state.php';
	/* preprod and mainnet share a figure in practice; the poll is about the
	   real one, so it asks for mainnet and falls back to the default. */
	return function_exists('dhcmint_artist_share') ? dhcmint_artist_share($conn, 'mainnet') : 75;
}

/** ADA per dollar for the live readout, or 0 if no price can be had. */
function dhcpoll_rate() {
	if (!function_exists('adaprice_usd')) @include_once __DIR__ . '/adaprice-lib.php';
	if (!function_exists('adaprice_usd')) return 0;
	$p = adaprice_usd();
	return !empty($p['ok']) ? (float) $p['usd'] : 0;
}

/**
 * What THIS person would actually pay, as a percentage off.
 *
 * Shown while they drag, because it changes the answer: somebody who knows
 * they are Inner Circle with Diamond Skulls is pricing a different thing from
 * somebody paying list, and a poll that hides it collects two incompatible
 * answers in one column.
 *
 * Returns array('percent','parts') -- the parts are itemised because "25%
 * off" with no reason reads as an arbitrary number, and "5% for your first
 * Diamond Skull" is the line that makes somebody want a second.
 */
function dhcpoll_viewer_discount($conn, $userId) {
	require_once __DIR__ . '/dhcmint-state.php';
	if (!function_exists('dhcmint_discount') || $userId <= 0) {
		return array('percent' => 0, 'parts' => array());
	}
	$d = dhcmint_discount($conn, $userId, 'mainnet');
	return array('percent' => (int) ($d['percent'] ?? 0), 'parts' => $d['parts'] ?? array(),
	             'raw' => (int) ($d['raw'] ?? 0), 'cap' => (int) ($d['cap'] ?? 0),
	             'capped' => !empty($d['capped']));
}

/** How many live Fighters this user has, for the record kept with their vote. */
function dhcpoll_fighter_count($conn, $userId) {
	$r = @$conn->query(sprintf(
		"SELECT COUNT(*) n FROM dhc_fighters
		 WHERE user_id=%d AND invalid=0 AND disassembled_at IS NULL", (int) $userId));
	return $r && $r->num_rows ? (int) $r->fetch_assoc()['n'] : 0;
}
