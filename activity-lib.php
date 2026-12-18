<?PHP
/*
 * ACTIVITY FEED -- the platform's own copy of what Skull Bot announces.
 *
 * WHY THIS IS A LOG AND NOT A QUERY. The obvious way to build a "recent
 * activity" page is to read the tables the events live in -- missions run,
 * battles fought, store purchases -- and merge them by date. That does not
 * work here, and the reason is worth keeping: a large share of what Skull
 * Bot announces is assembled at announce time and stored nowhere. A monthly
 * leaderboard standing, a raid outcome summary, a trait-drop line that names
 * the roll -- those exist as a sentence in a Discord embed and as nothing
 * else. Reconstructing them would mean re-deriving each one from whatever
 * partial state survived, differently for every feature, forever.
 *
 * So the feed is written where the sentence already exists: discordmsg()
 * hands us the embed it just posted. One writer, 100+ call sites covered,
 * and a new feature that announces anything is in the feed the day it ships
 * without touching this file.
 *
 * The cost is that history starts empty. There is no backfill and there
 * cannot be a faithful one, for the reason above.
 *
 * TWO RULES THIS FILE MUST NOT BREAK:
 *
 * 1. LOGGING CAN NEVER BREAK AN ANNOUNCE. By the time discordmsg() runs, the
 *    thing being announced has already happened -- the battle is resolved,
 *    the CARBON is paid, the trait is in the ledger. A warning from here
 *    would print into whatever page or AJAX response carried that result
 *    back to the player (display_errors is ON platform-wide), and a fatal
 *    would take the response down entirely. Everything below is wrapped and
 *    silenced, and a missing table simply means no rows -- the feature is
 *    inert until the table exists rather than noisy.
 *
 * 2. ONLY WHAT DISCORD ACTUALLY RECEIVED. The write happens after a 2xx, not
 *    before the post. An unconfigured webhook, a 401 from a rotated URL, a
 *    400 from an over-length embed -- none of those reached anybody, so none
 *    of them belong in a feed whose whole premise is "this was announced".
 *
 * NO mysqlnd on this server: mysqli_stmt::get_result() is a FATAL here, so
 * every read below is $conn->query() with intval()/real_escape_string().
 * See multichain.md for the same constraint written up at length.
 */

/* avatar_url() -- required here rather than relied on from a caller: these are
   libraries, and a page that includes one without db.php would fatal on an
   undefined function at render time. require_once, so the usual path where
   db.php already pulled it in costs nothing. */
require_once __DIR__ . '/avatar-lib.php';
/* Days of history kept. Pruned by activity_prune(), called from the nightly
   job -- see verify.php. The feed is a "what's happening" wall, not an
   archive: the tables behind each event remain the record of it. */
define('ACTIVITY_RETAIN_DAYS', 120);

/* How many cards one page of the wall shows. */
define('ACTIVITY_PAGE_SIZE', 60);

/*
 * The acting user, for the "My activity" filter.
 *
 * Resolved from the session rather than threaded through 100+ discordmsg()
 * call sites. That is accurate for the overwhelming majority of announces
 * because of how they are triggered: a player runs a mission, wins a battle,
 * buys from the store, and the announce fires inside that player's own
 * request. Cron-driven announces (nightly verify, monthly leaderboards) have
 * no session at all and correctly record 0.
 *
 * It is NOT accurate for an announce made about player X from inside an
 * admin's request. Those are rare, and the consequence is bounded: one row
 * missing from one player's "Mine" filter. A caller that cares can pass
 * $actor_id to discordmsg() explicitly and override this.
 *
 * THE SECOND PLAYER IS NEVER GUESSABLE. A DHC Arena result is one
 * announcement about two players, and only one of them owns the request. The
 * opponent has to be passed in: discordmsg()'s $actor_id2, which lands in
 * activity.user_id2 and makes the row match BOTH players' "Mine" filter -- the
 * defender sees the battle they lost. A two-sided announce that doesn't pass it
 * still works; it just only shows up for the player who triggered it.
 */
function activity_actor() {
	if (!isset($_SESSION['userData']['user_id'])) return 0;
	$uid = (int) $_SESSION['userData']['user_id'];
	return $uid > 0 ? $uid : 0;
}

/*
 * Record one announcement. Called from discordmsg() AFTER a successful post.
 *
 * Returns true if a row was written, false otherwise -- and false is a
 * perfectly normal outcome (no table yet, no $conn in this context). The
 * caller ignores it; the return exists so the harness can assert on it.
 */
function activity_log($channel, $title, $description, $url, $imageurl, $thumbnail, $color, $author, $footer, $user_id = 0, $user_id2 = 0, $weight = 1) {
	global $conn;

	try {
		if (!isset($conn) || !($conn instanceof mysqli)) return false;

		/* Discord renders an embed with no title and no description as an
		   empty box; a card with neither is equally useless, and a few
		   internal posts are exactly that. Nothing to mirror. */
		$title       = trim((string) $title);
		$description = trim((string) $description);
		if ($title === '' && $description === '') return false;

		$author_name = '';
		$author_icon = '';
		if (is_array($author)) {
			if (isset($author['name']))     $author_name = (string) $author['name'];
			if (isset($author['icon_url'])) $author_icon = (string) $author['icon_url'];
		}
		$footer_text = (is_array($footer) && isset($footer['text'])) ? (string) $footer['text'] : '';

		/* Column widths mirror the schema. Truncating here rather than
		   letting MySQL do it keeps the behaviour identical whether or not
		   the server runs in strict mode -- in strict mode an over-length
		   value is an ERROR, not a truncation, which would mean losing the
		   row for a long image URL. */
		$cols = array(
			'channel'     => array($channel,      32),
			'title'       => array($title,        255),
			'description' => array($description,  4000),
			'url'         => array($url,          512),
			'image_url'   => array($imageurl,     512),
			'thumbnail'   => array($thumbnail,    512),
			'color'       => array($color,        8),
			'author_name' => array($author_name,  190),
			'author_icon' => array($author_icon,  512),
			'footer_text' => array($footer_text,  255),
		);
		$esc = array();
		foreach ($cols as $k => $cv) {
			$v = (string) $cv[0];
			if (mb_strlen($v) > $cv[1]) $v = mb_substr($v, 0, $cv[1]);
			$esc[$k] = $conn->real_escape_string($v);
		}

		$uid  = (int) $user_id;
		$uid2 = (int) $user_id2;
		if ($uid  < 0) $uid  = 0;
		if ($uid2 < 0) $uid2 = 0;
		/* Same player on both sides is a caller slip, not a two-sided event.
		   Left in place it would be harmless for the OR filter but would make
		   "who else was involved" lie on the card. */
		if ($uid2 === $uid) $uid2 = 0;

		/* HOW MANY ACTIONS THIS ONE ROW STANDS FOR. At least one -- a row
		   worth nothing is a row that should not have been written -- and
		   capped, because the column is a SMALLINT and a runaway caller
		   must not turn one announce into a five-figure day. */
		$w = (int) $weight;
		if ($w < 1)     $w = 1;
		if ($w > 10000) $w = 10000;
		$wcol = activity_has_weight($conn) ? ', weight'   : '';
		$wval = activity_has_weight($conn) ? ', ' . $w    : '';

		$sql = "INSERT INTO activity
			(channel, title, description, url, image_url, thumbnail, color,
			 author_name, author_icon, footer_text, user_id, user_id2, created_at" . $wcol . ")
			VALUES (
			 '".$esc['channel']."', '".$esc['title']."', '".$esc['description']."',
			 '".$esc['url']."', '".$esc['image_url']."', '".$esc['thumbnail']."',
			 '".$esc['color']."', '".$esc['author_name']."', '".$esc['author_icon']."',
			 '".$esc['footer_text']."', ".$uid.", ".$uid2.", NOW()" . $wval . ")";

		/* @ because the table may not exist yet: mysqli_report is OFF
		   platform-wide so query() returns false rather than throwing, but
		   display_errors is ON and a warning would still print into the
		   response that carried the player's result back to them. */
		return @$conn->query($sql) ? true : false;

	} catch (\Throwable $e) {
		/* Deliberately total. See rule 1 in the header. */
		return false;
	}
}

/*
 * One page of the wall, newest first.
 *
 * $channel '' means every channel. $scope narrows to one player -- see the
 * three-scope note in the body. Ordered and paged by id, not created_at: id is the
 * insertion order, it is unique, and two announces inside the same second
 * are common enough (a leaderboard run posts a dozen) that a created_at sort
 * would shuffle them between pages.
 */
function activity_recent($conn, $limit = ACTIVITY_PAGE_SIZE, $before_id = 0, $channel = '', $user_id = 0, $scope = 'all') {
	$out = array();
	if (!($conn instanceof mysqli)) return $out;

	$limit = (int) $limit;
	if ($limit < 1)   $limit = 1;
	if ($limit > 200) $limit = 200;

	$where = array();
	if ((int) $before_id > 0) $where[] = "id < " . (int) $before_id;
	if ($channel !== '')      $where[] = "channel = '" . $conn->real_escape_string($channel) . "'";
	/*
	 * THREE SCOPES THAT DO NOT OVERLAP.
	 *
	 *   all        -- the whole platform.
	 *   mine       -- things I did.            user_id  = me
	 *   involving  -- things done TO me.       user_id2 = me
	 *
	 * "involving" IS STRICTLY PASSIVE -- it is not a superset of "mine", and
	 * that is a deliberate reversal. It shipped as `user_id OR user_id2`, the
	 * conventional "everything about me" reading, and in use the two tabs
	 * were nearly the same list: almost everything a player is party to, they
	 * also started, so the second tab mostly reprinted the first and the
	 * handful of rows worth seeing were buried in it.
	 *
	 * Strictly passive, the three tabs partition the feed. A Gauntlet run
	 * against one of your NFTs, an Arena battle fought while you were
	 * offline, a challenge someone sent you, a bid that won your auction --
	 * things you did not do and would otherwise never have known about -- are
	 * the entire contents of this tab, which is the only reason to have it.
	 *
	 * This depends on every two-sided announce putting the ACTOR in user_id
	 * and the counterparty in user_id2. See activity-schema.md for the table
	 * of who goes where; getting a pair the wrong way round now hides a row
	 * from one player and misfiles it for the other, where before the OR
	 * quietly absorbed the mistake.
	 */
	$uid = (int) $user_id;
	if ($uid > 0) {
		if ($scope === 'mine') {
			$where[] = "user_id = " . $uid;
		} else if ($scope === 'involving') {
			$where[] = "user_id2 = " . $uid;
		}
		/* Any other $scope -- including 'all' -- means no user filter. */
	}
	$w = $where ? ' WHERE ' . implode(' AND ', $where) : '';

	$r = @$conn->query("SELECT id, channel, title, description, url, image_url,
		thumbnail, color, author_name, author_icon, footer_text, user_id, user_id2, created_at
		FROM activity" . $w . " ORDER BY id DESC LIMIT " . $limit);
	if (!$r) return $out;
	while ($row = $r->fetch_assoc()) $out[] = $row;
	return $out;
}

/*
 * The channels that actually have rows, for the filter dropdown.
 *
 * Derived from the data rather than from discordmsg()'s hard-coded channel
 * list on purpose: that list carries dead channels (general, member, elite,
 * innercircle no longer post anything) and channels whose webhook credential
 * was never added, and offering a filter that can only ever return nothing
 * is worse than not offering it.
 */
function activity_channels($conn) {
	$out = array();
	if (!($conn instanceof mysqli)) return $out;
	$r = @$conn->query("SELECT channel, COUNT(*) AS n FROM activity
		WHERE channel != '' GROUP BY channel ORDER BY channel ASC");
	if (!$r) return $out;
	while ($row = $r->fetch_assoc()) $out[$row['channel']] = (int) $row['n'];
	return $out;
}

/* Drop anything past the retention window. Returns rows deleted, or -1 if
   the delete could not run at all (no table, no connection). */
function activity_prune($conn, $days = ACTIVITY_RETAIN_DAYS) {
	if (!($conn instanceof mysqli)) return -1;
	$days = (int) $days;
	if ($days < 1) $days = 1;
	$ok = @$conn->query("DELETE FROM activity
		WHERE created_at < DATE_SUB(NOW(), INTERVAL " . $days . " DAY)");
	if (!$ok) return -1;
	return (int) $conn->affected_rows;
}

/*
 * Human label for a channel. The raw values are webhook keys, not words a
 * player has ever seen -- "dhcfighters", "cryptconquest", "dailyrewards".
 * Anything not listed falls back to a title-cased version of the key, so a
 * new channel reads acceptably on day one without an edit here.
 */
function activity_channel_label($channel) {
	static $map = array(
		'realms'        => 'Realms',
		'raids'         => 'Raids',
		'dailyrewards'  => 'Daily Rewards',
		'missions'      => 'Missions',
		'skullswap'     => 'Skull Swap',
		'monstrocity'   => 'Monstrocity',
		'bossbattles'   => 'Boss Battles',
		'store'         => 'Store',
		'auctions'      => 'Auctions',
		'raffles'       => 'Raffles',
		'delegations'   => 'Delegations',
		'gauntlet'      => 'Gauntlets',
		'cryptcrawl'    => 'Crypt Crawl',
		'cryptconquest' => 'Crypt Conquest',
		'obscura'       => 'Obscura',
		'guardians'     => 'Realm Guardians',
		'dhcfighters'   => 'DHC Fighters',
		'dhcarena'      => 'DHC Arena',
		'skullracer'    => 'Skull Racer',
		'general'       => 'General',
		'member'        => 'Members',
		'elite'         => 'Elite',
		'innercircle'   => 'Inner Circle',
	);
	if ($channel === '') return 'Platform';
	if (isset($map[$channel])) return $map[$channel];
	return ucwords(str_replace(array('-', '_'), ' ', $channel));
}

/*
 * "3 minutes ago". Cards are read as a stream, so relative time is what
 * carries the meaning -- an absolute timestamp goes in the title attribute
 * for anyone who wants the exact moment.
 */
function activity_ago($datetime) {
	$t = strtotime((string) $datetime);
	if (!$t) return '';
	$d = time() - $t;
	/* No clamp on a negative $d, deliberately. A created_at in the future
	   (clock skew between the web and database hosts, which is a real thing
	   here) falls into the < 60 branch below and reads "just now", which is
	   the right answer. An `if ($d < 0) $d = 0;` guard was here first and
	   mutation testing proved it unreachable -- nothing could break it
	   because nothing depended on it. */
	if ($d < 60)    return 'just now';
	if ($d < 3600)  { $n = (int) floor($d / 60);    return $n . ' minute'  . ($n == 1 ? '' : 's') . ' ago'; }
	if ($d < 86400) { $n = (int) floor($d / 3600);  return $n . ' hour'    . ($n == 1 ? '' : 's') . ' ago'; }
	if ($d < 2592000) { $n = (int) floor($d / 86400); return $n . ' day'   . ($n == 1 ? '' : 's') . ' ago'; }
	return date('M j, Y', $t);
}

/*
 * Discord ids -> platform usernames, for a whole page of cards at once.
 *
 * WHY THIS EXISTS. Descriptions are written for Discord, where <@id> renders
 * as the member's name. On the web it is a raw snowflake, so activity_format()
 * replaced it with the word "a member" -- which produced, on a real Gauntlets
 * card, "a member was defeated by a member (mato_b13)". Two different players,
 * both erased, in a sentence whose whole content was which of them won.
 *
 * So the ids are looked up instead. ONE query for the entire page, not one per
 * card: a Gauntlets or leaderboard run posts a dozen announcements naming the
 * same handful of people, and a per-card lookup would be dozens of round trips
 * to answer the same question.
 *
 * "a member" survives as the fallback for an id with no account here -- a
 * Discord member who never linked, or a player since deleted.
 */
function activity_mention_names($conn, $rows) {
	$out = array();
	if (!($conn instanceof mysqli) || !$rows) return $out;

	$ids = array();
	foreach ($rows as $r) {
		if (empty($r['description'])) continue;
		if (preg_match_all('/<@!?(\d{5,25})>/', (string) $r['description'], $m)) {
			foreach ($m[1] as $id) $ids[$id] = true;
		}
	}
	if (!$ids) return $out;

	/* Digits only by construction (the pattern above), so this cannot carry a
	   quote -- escaped anyway rather than relying on a regex two functions
	   away staying that way. */
	$esc = array();
	foreach (array_keys($ids) as $id) $esc[] = "'" . $conn->real_escape_string($id) . "'";

	$r = @$conn->query("SELECT discord_id, username FROM users
		WHERE discord_id IN (" . implode(',', $esc) . ")");
	if (!$r) return $out;
	while ($row = $r->fetch_assoc()) {
		if ((string) $row['username'] === '') continue;
		$out[(string) $row['discord_id']] = (string) $row['username'];
	}
	return $out;
}

/**
 * One Discord timestamp, as text a web page can show.
 *
 * Styles are Discord's: t short time, T long time, d short date, D long
 * date, f date and time, F full, R relative. Anything else falls to f,
 * which is what Discord does with a bare <t:unix>.
 *
 * Wrapped in <time> with the machine readable instant on it, so the markup
 * says what the words mean even where nothing reads it back.
 */
function activity_timestamp($unix, $style = 'f') {
	$unix = (int) $unix;
	if ($unix <= 0) return '';

	if ($style === 'R') {
		$d    = $unix - time();
		$ago  = $d < 0;
		$n    = abs($d);
		$step = array(array(31536000, 'year'), array(2592000, 'month'), array(86400, 'day'),
		              array(3600, 'hour'), array(60, 'minute'));
		$txt  = 'just now';
		foreach ($step as $u) {
			if ($n >= $u[0]) {
				$v   = (int) floor($n / $u[0]);
				$txt = $v . ' ' . $u[1] . ($v === 1 ? '' : 's');
				$txt = $ago ? $txt . ' ago' : 'in ' . $txt;
				break;
			}
		}
		if ($txt === 'just now' && !$ago && $n >= 5) $txt = 'in a moment';
	} else {
		/* The zone is named on anything absolute. A reader three timezones
		   away cannot do anything with "4:30 PM" on its own. */
		$fmt = array('t' => 'g:i A T', 'T' => 'g:i:s A T', 'd' => 'j/n/Y',
		             'D' => 'j F Y',   'f' => 'j F Y, g:i A T',
		             'F' => 'l, j F Y, g:i A T');
		$txt = date(isset($fmt[$style]) ? $fmt[$style] : $fmt['f'], $unix);
	}

	return '<time datetime="' . htmlspecialchars(date('c', $unix), ENT_QUOTES, 'UTF-8') . '">'
	     . htmlspecialchars($txt, ENT_QUOTES, 'UTF-8') . '</time>';
}

/*
 * Discord markdown -> HTML, for the card body.
 *
 * Every description in the platform is written for Discord, so they are full
 * of **bold**, *italic*, `code`, [text](url) and <@discord_id> mentions. Left
 * raw they render as literal asterisks. This handles the subset that actually
 * appears; anything else degrades to plain text, which is fine.
 *
 * ORDER MATTERS: htmlspecialchars() runs FIRST and the markdown is applied to
 * the escaped string afterwards, so the only tags in the output are the ones
 * built here. A description can contain a player-supplied name (realm names,
 * Fighter names), so this is the XSS boundary for the whole page.
 */
function activity_format($text, $names = array()) {
	$s = htmlspecialchars((string) $text, ENT_QUOTES, 'UTF-8');

	/* <@1234...> -- a Discord mention. Resolved to the platform username when
	   we have one (see activity_mention_names(), which looks up a whole page
	   in one query), and only otherwise flattened to a neutral word.
	   NOTE the entity form: htmlspecialchars() has already run, so the
	   angle brackets are &lt; / &gt; by the time this sees them. The
	   replacement is escaped because a username is player-supplied. */
	$s = preg_replace_callback('/&lt;@!?(\d+)&gt;/', function ($m) use ($names) {
		return isset($names[$m[1]])
			? '<strong>' . htmlspecialchars($names[$m[1]], ENT_QUOTES, 'UTF-8') . '</strong>'
			: 'a member';
	}, $s);
	/* <#123> channel and <:name:123> emoji refs, same reasoning. */
	$s = preg_replace('/&lt;#\d+&gt;/', '', $s);
	$s = preg_replace('/&lt;a?:(\w+):\d+&gt;/', ':$1:', $s);

	/*
	 * <t:1794508433:R> -- a Discord timestamp, which only Discord renders.
	 *
	 * Reported from the live feed: an Infiltration target announcement came
	 * through reading "+2 rungs until <t:1794508433:t> (<t:1794508433:R>)".
	 * Discord turns those into a local wall clock and a live countdown; the
	 * web feed is not Discord and printed the markup.
	 *
	 * Handled HERE rather than by sending the feed a different string,
	 * because every description on this platform is written for Discord and
	 * the next one to use a timestamp should not have to remember this.
	 *
	 * Rendered on the server, at request time, which is exactly right for a
	 * relative form -- the page is built fresh on every load, so "in 5
	 * hours" is true when it is printed. The absolute forms carry the zone,
	 * because a bare wall clock means nothing to a reader somewhere else.
	 */
	$s = preg_replace_callback('/&lt;t:(\d{1,15})(?::([tTdDfFR]))?&gt;/',
		function ($m) { return activity_timestamp((int) $m[1], isset($m[2]) ? $m[2] : 'f'); }, $s);

	/* [text](url) -- only http(s), and the href is re-escaped. */
	$s = preg_replace_callback(
		'/\[([^\]]{1,200})\]\((https?:\/\/[^\s)]{1,500})\)/',
		function ($m) {
			return '<a href="' . htmlspecialchars(html_entity_decode($m[2], ENT_QUOTES, 'UTF-8'), ENT_QUOTES, 'UTF-8')
			     . '" target="_blank" rel="noopener">' . $m[1] . '</a>';
		},
		$s);

	$s = preg_replace('/`([^`]{1,200})`/', '<code>$1</code>', $s);
	$s = preg_replace('/\*\*([^*]{1,500})\*\*/', '<strong>$1</strong>', $s);
	$s = preg_replace('/(?<!\*)\*([^*\n]{1,500})\*(?!\*)/', '<em>$1</em>', $s);
	$s = preg_replace('/__([^_]{1,500})__/', '<u>$1</u>', $s);

	return nl2br($s, false);
}

/*
 * ============================================================
 * THE DAILY DIGEST
 * ============================================================
 *
 * One day of the platform, reduced to the few things a poster can show:
 * what happened, what it looked like, and who did it.
 *
 * WHY THIS LIVES HERE AND NOT IN A DOZEN FEATURES. The digest needs art
 * from missions, raids, realms, Gauntlets, the Arena, Fighters, auctions
 * and raffles, every player who turned up, and a count of each kind of
 * thing. Assembling that from the feature tables means eight joins against
 * eight schemas that share no shape -- and several of them do not keep the
 * picture at all, only the ids it was built from.
 *
 * The activity table already has every one of those, because it was written
 * from the announcement: image, avatar, name, channel, timestamp. So the
 * digest is three queries against one table, and a feature that starts
 * announcing something tomorrow is in the collage tomorrow with no work.
 *
 * Inherited from that: history starts when the table did, and anything
 * never announced is not here. See activity-schema.md.
 */

/* Art small enough to be an ornament is not art. /icons/ is the platform's
   ornament directory -- currency marks, chain marks -- and a 128px glyph
   blown up into a collage tile is the same mistake the feed already made
   once. See the .ac-shot.is-mark note in feed.php. */
define('ACTIVITY_DIGEST_ART',     48);   // art tiles offered to the canvas
define('ACTIVITY_DIGEST_PLAYERS', 24);   // players offered for shout-outs

/*
 * Everything the collage can draw for one day.
 *
 * $day is 'YYYY-MM-DD' in the server's own timezone -- the same clock the
 * created_at column is written with, so "today" means the same thing here
 * as it does on the feed.
 */
/**
 * Channels whose activity must never reach anything published.
 *
 * Returns a quoted, escaped list for an SQL IN (), never an empty string --
 * `NOT IN ()` is a syntax error, so the list always has at least one entry.
 *
 * One place, because the next thing that leaves the platform will want the
 * same exclusion and should not have to rediscover which channels are
 * private. See infiltration-design.md for why this one is.
 */
/**
 * DOES A ROW CARRY HOW MANY THINGS IT STANDS FOR?
 *
 * One announcement is not always one action. "Start All Free" launches
 * every ready mission a player has and posts ONE embed -- the real one
 * from yesterday read "launched 41 missions" and listed all 41 -- and the
 * daily digest counted it as a single thing they did. A player who ran 41
 * missions and two raids opened the card and read "I did 2 things".
 *
 * So the row records what it stands for. Not parsed back out of the
 * sentence: the count is known at the moment the announce is built, and
 * reading it back out of prose would break the first time somebody edits
 * the wording.
 *
 * DETECTED, NOT ASSUMED, because nothing in the app creates tables or
 * columns -- see the note at the top of activity-schema.md. Before the
 * ALTER is run every row is worth one, which is exactly what the platform
 * did before this existed; after it, batches count for what they are.
 */
function activity_has_weight($conn) {
	static $has = null;
	if ($has !== null) return $has;
	if (!($conn instanceof mysqli)) return $has = false;
	/* A stub connection -- the harness has one -- answers every query with
	   true, and `true->num_rows` is a notice plus a wrong answer. Only a
	   real result set counts as an answer. */
	$r = @$conn->query("SHOW COLUMNS FROM `activity` LIKE 'weight'");
	return $has = ($r instanceof mysqli_result && $r->num_rows > 0);
}

/** COUNT(*) or SUM(weight), depending on what the table can do. */
function activity_weight_sql($conn, $alias = '') {
	$a = $alias !== '' ? $alias . '.' : '';
	return activity_has_weight($conn)
		? "COALESCE(SUM({$a}weight), 0)"
		: "COUNT(*)";
}

function activity_private_channels() {
	return array('infiltrations');
}
function activity_private_channels_sql($conn) {
	$q = array();
	foreach (activity_private_channels() as $c) {
		$q[] = "'" . ($conn instanceof mysqli ? $conn->real_escape_string($c) : $c) . "'";
	}
	return $q ? implode(',', $q) : "''";
}

function activity_digest($conn, $day) {
	$out = array(
		'day'      => $day,
		'total'    => 0,
		'channels' => array(),
		'art'      => array(),
		'players'  => array(),
	);
	if (!($conn instanceof mysqli)) return $out;

	if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $day)) return $out;
	$d = $conn->real_escape_string($day);
	/* A half-open range on created_at, NOT DATE(created_at) = '...'. The
	   function form cannot use idx_created, so on a table holding months of
	   announcements it reads every row to answer "what happened today". */
	$win = "created_at >= '$d 00:00:00' AND created_at < DATE_ADD('$d 00:00:00', INTERVAL 1 DAY)";
	/*
	 * AND NOTHING FROM A CHANNEL THAT MAY NOT BE PUBLISHED.
	 *
	 * This page exists to be downloaded and posted -- that is the whole
	 * point of it, and it is the one artefact here that leaves the
	 * platform. Infiltration must not: the X posts it runs on stay
	 * ordinary posts, and a poster counting "11 infiltrations" undoes
	 * that in a single image.
	 *
	 * Filtered HERE rather than by not logging it, because the on-site
	 * feed is behind the login and should keep showing it. The digest is
	 * the surface that goes outside; the feed is not.
	 */
	$win .= " AND channel NOT IN (" . activity_private_channels_sql($conn) . ")";

	/* ---- what kinds of thing, and how many ---- */
	$r = @$conn->query("SELECT channel, COUNT(*) AS n FROM activity
		WHERE $win GROUP BY channel ORDER BY n DESC");
	if ($r) while ($row = $r->fetch_assoc()) {
		$n = (int) $row['n'];
		$out['total'] += $n;
		$out['channels'][] = array(
			'key'   => (string) $row['channel'],
			'label' => activity_channel_label((string) $row['channel']),
			'n'     => $n,
		);
	}
	if (!$out['total']) return $out;

	/* ---- the pictures ----
	   DISTINCT on the url: a board that posts twelve results carries one
	   piece of art twelve times, and a collage of the same tile twelve
	   times is not a collage. MIN(id) keeps the first appearance so the
	   ordering below is stable for a given day. */
	/*
	 * WHAT IS NOT ALLOWED IN THE COLLAGE, AND WHY.
	 *
	 * Each of these is excluded by URL rather than by channel, because in
	 * every case the channel cannot tell the difference. They are still
	 * COUNTED -- the tally line names each feature and its total -- so
	 * nothing is hidden from the day, only from the pictures.
	 *
	 *   /icons/    the ornament directory: currency marks, chain marks. A
	 *              128px glyph stretched into a collage tile is the mistake
	 *              the Activity feed already made once.
	 *
	 *   /250/      a DHC TRAIT DROP, <art>/250/<category>/<slug>.png: one
	 *              shoulder plate on a flat ground, a mask, a background
	 *              swatch. They are the most frequent announcement on the
	 *              platform, so the collage filled up with disembodied
	 *              armour while the Fighters people actually built were
	 *              crowded out. An ASSEMBLED Fighter posts dhcrenders/, is
	 *              a character, and stays.
	 *
	 *   /racing/   Skull Racer's box art. Three fixed promo images, and
	 *              they are AI-generated where every other picture on the
	 *              platform is Maxingo's hand-drawn work -- side by side in
	 *              one collage the difference is the first thing you see,
	 *              and the poster is marketing for the hand-drawn work. The
	 *              whole directory, so art added to it later is covered too.
	 */
	$r = @$conn->query("SELECT image_url, MIN(id) AS first_id, MIN(channel) AS channel,
		MIN(title) AS title, MIN(author_name) AS author_name, COUNT(*) AS n
		FROM activity
		WHERE $win AND image_url != ''
		  AND image_url NOT LIKE '%/icons/%'
		  AND image_url NOT LIKE '%/250/%'
		  AND image_url NOT LIKE '%/racing/images/%'
		GROUP BY image_url
		ORDER BY first_id ASC
		/* OVER-FETCHED, because the fold below is what actually decides
		   how many pictures there are: grouping on the url alone leaves
		   the same picture in more than once (see activity_art_key), and
		   trimming those after a tight LIMIT would hand back a short
		   collage instead of a full one. */
		LIMIT " . (ACTIVITY_DIGEST_ART * 4));
	$rows = array();
	if ($r) while ($row = $r->fetch_assoc()) $rows[] = $row;
	foreach (activity_art_dedupe($rows, ACTIVITY_DIGEST_ART) as $row) {
		$src = activity_digest_src((string) $row['image_url']);
		if ($src === '') continue;
		$out['art'][] = array(
			'src'     => $src,
			'channel' => (string) $row['channel'],
			'label'   => activity_channel_label((string) $row['channel']),
			'title'   => (string) $row['title'],
			'who'     => (string) $row['author_name'],
		);
	}

	/* ---- the people ----
	 *
	 * GROUPED BY user_id, NOT BY author_name. author_name is the embed's
	 * author LINE, and it is not the person: the daily-reward announce
	 * writes "president_crypto · Day 6 of 7" while every other announce
	 * writes the bare username, so the same player arrived as two rows and
	 * the shout-out row printed them twice. Seen on a real day -- four of
	 * twelve faces were duplicates.
	 *
	 * user_id is the person. The join is INNER, so a cron announce with no
	 * actor (user_id 0) drops out, which is right: a leaderboard payout is
	 * not somebody turning up. The name and avatar come from the users table
	 * rather than from whatever the embed happened to say, so they are
	 * canonical and identical for every channel.
	 *
	 * Ranked by how much they did -- the row is short and the busiest day
	 * belongs at the front of it.
	 */
	$r = @$conn->query("SELECT u.id, u.username, u.discord_id, u.avatar, COUNT(*) AS n
		FROM activity a
		INNER JOIN users u ON u.id = a.user_id
		WHERE $win AND a.user_id > 0
		GROUP BY u.id, u.username, u.discord_id, u.avatar
		ORDER BY n DESC, u.username ASC
		LIMIT " . ACTIVITY_DIGEST_PLAYERS);
	if ($r) while ($row = $r->fetch_assoc()) {
		$name = (string) $row['username'];
		if ($name === '') continue;
		/* Same shape the announces build, so the poster shows the face
		   Discord shows. .png, matching db.php's $dr_avatar_url. */
		$av = ((string) $row['discord_id'] !== '' && (string) $row['avatar'] !== '')
			? avatar_url($row['discord_id'], $row['avatar'])
			: '';
		$out['players'][] = array(
			'name'   => $name,
			'avatar' => activity_digest_src($av),
			'n'      => (int) $row['n'],
		);
	}

	return $out;
}

define('ACTIVITY_PDIGEST_ART', 12);   // art tiles on a player's own poster

/**
 * ONE PLAYER'S DAY, for the modal they get on their next visit.
 *
 * The platform digest answers "what happened yesterday"; this answers "what
 * did YOU do yesterday", and it reads the same table for the same reason:
 * activity is written from the ANNOUNCEMENT, so every feature that announces
 * is already in it and a feature that starts announcing tomorrow is in this
 * tomorrow with nothing added here. Per-feature tables would be eight joins
 * across eight unrelated schemas, several of which never kept the picture.
 *
 * Returns total 0 when they did nothing, which is the caller's signal to
 * show no modal at all. A poster saying "you did nothing yesterday" is worse
 * than silence.
 *
 * $day is a Y-m-d string and is pattern-checked before it reaches SQL.
 */
function activity_player_digest($conn, $user_id, $day) {
	$out = array('day' => $day, 'total' => 0, 'channels' => array(), 'art' => array(),
	             'name' => '', 'avatar' => '', 'streak' => 0, 'best' => null);
	$user_id = (int) $user_id;
	if (!($conn instanceof mysqli) || $user_id <= 0) return $out;
	if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $day)) return $out;

	$d = $conn->real_escape_string($day);
	/* A half-open range on created_at, never DATE(created_at) = -- the
	   function form cannot use idx_created and would read the whole table.
	   Same reason activity_digest() does it this way. */
	$win = "a.created_at >= '$d 00:00:00'
	        AND a.created_at < DATE_ADD('$d 00:00:00', INTERVAL 1 DAY)
	        AND a.user_id = $user_id";
	/*
	 * AND NOT FROM A PRIVATE CHANNEL -- the same exclusion the day's
	 * digest makes, and here it matters MORE.
	 *
	 * This one carries a Share on X button. The admin poster at least
	 * passes through a person deciding to post it; this hands a member a
	 * card listing their day by channel and a button that puts it on X.
	 * A player who infiltrated that morning would have posted the word
	 * "Infiltrations" to the very platform the feature is quiet about.
	 */
	$win .= " AND a.channel NOT IN (" . activity_private_channels_sql($conn) . ")";

	/* SUM(weight), not COUNT(*): one "Start All Free" row stands for every
	   mission it launched, and the player did all of them. */
	$r = @$conn->query("SELECT a.channel, " . activity_weight_sql($conn, 'a') . " AS n
	                      FROM activity a
	                     WHERE $win GROUP BY a.channel ORDER BY n DESC");
	if ($r) while ($row = $r->fetch_assoc()) {
		$n = (int) $row['n'];
		$out['total'] += $n;
		$out['channels'][] = array(
			'key'   => (string) $row['channel'],
			'label' => activity_channel_label((string) $row['channel']),
			'n'     => $n,
		);
	}
	if (!$out['total']) return $out;

	/* Who they are, for the poster. Canonical from users, not from whatever
	   an embed's author line happened to say -- see activity_digest()'s note
	   on why that line is not the person. */
	$r = @$conn->query("SELECT username, discord_id, avatar, streak
	                      FROM users WHERE id = $user_id LIMIT 1");
	if ($r && ($u = $r->fetch_assoc())) {
		$out['name']   = (string) $u['username'];
		$out['streak'] = (int) $u['streak'];
		$av = ((string) $u['discord_id'] !== '' && (string) $u['avatar'] !== '')
			? avatar_url($u['discord_id'], $u['avatar']) : '';
		$out['avatar'] = activity_digest_src($av);
	}

	/*
	 * THEIR OWN PICTURES, with the same exclusions the platform collage
	 * uses and for the same reasons: /icons/ is ornament, /250/ is a bare
	 * trait on a flat ground, /racing/images/ is AI-generated box art
	 * beside hand-drawn work. All three are still COUNTED above -- hidden
	 * from the pictures, not from the day.
	 */
	$r = @$conn->query("SELECT a.image_url, MIN(a.id) AS first_id, MIN(a.channel) AS channel,
	                           MIN(a.title) AS title
	                      FROM activity a
	                     WHERE $win AND a.image_url != ''
	                       AND a.image_url NOT LIKE '%/icons/%'
	                       AND a.image_url NOT LIKE '%/250/%'
	                       AND a.image_url NOT LIKE '%/racing/images/%'
	                  GROUP BY a.image_url
	                  ORDER BY first_id ASC
	                  /* Over-fetched for the fold below, exactly as the
	                     platform collage is. */
	                     LIMIT " . (ACTIVITY_PDIGEST_ART * 4));
	$rows = array();
	if ($r) while ($row = $r->fetch_assoc()) $rows[] = $row;
	foreach (activity_art_dedupe($rows, ACTIVITY_PDIGEST_ART) as $row) {
		$src = activity_digest_src((string) $row['image_url']);
		if ($src === '') continue;
		$out['art'][] = array(
			'src'   => $src,
			'label' => activity_channel_label((string) $row['channel']),
			'title' => (string) $row['title'],
		);
	}

	/* The headline: whichever feature they did most of. The poster leads
	   with it and the share text quotes it, so a day reads as a thing they
	   did rather than a number. */
	if ($out['channels']) $out['best'] = $out['channels'][0];

	return $out;
}

/*
 * Make a stored image url safe for a CANVAS to draw.
 *
 * THE WHOLE COLLAGE HANGS ON THIS. A canvas that has drawn a cross-origin
 * image without CORS is tainted, and toBlob() then throws -- so the failure
 * is not a missing tile, it is no download at all, discovered at the end.
 * js/flyer-builder.js carries the same warning for the same reason.
 *
 * Three cases:
 *
 *   - OUR OWN HOST, stored absolute. Returned RELATIVE. This is not
 *     cosmetic: the login cookie has no domain, so the admin may be on
 *     www.skulliance.io while the announce wrote https://skulliance.io/...,
 *     and those are different ORIGINS to a canvas even though they are the
 *     same site. A relative path is same-origin by construction, whichever
 *     host the page was opened on.
 *
 *   - DISCORD'S CDN, which is where every avatar comes from. Kept absolute
 *     and drawn with crossOrigin="anonymous"; it answers with
 *     access-control-allow-origin: *, verified against the live host rather
 *     than assumed.
 *
 *   - ANYTHING ELSE. Dropped. An arbitrary third-party host that does not
 *     send CORS headers taints the canvas and costs the whole poster, and
 *     there is no way to find that out before drawing it.
 */
/**
 * One key per PICTURE, not per url.
 *
 * GROUP BY image_url IS NOT ENOUGH and the collage showed it: the same
 * Fighter appeared twice in one strip. A locally cached NFT is served as
 * /staking/images/nfts/<project>/<collection>/<md5 of the ipfs value>.<ext>
 * WITH A ?v=<mtime> CACHE-BUSTER on the end (see getIPFS() in db.php), so
 * re-uploading the art gives the identical file two urls and two rows, and
 * the group keeps both. The same NFT announced before and after it was
 * cached is worse still: once as a gateway url and once as a local path,
 * which have nothing textually in common at all.
 *
 * So: drop the query string, and reduce both forms to the hash the cache
 * keys on. getIPFS() hashes nfts.ipfs AS STORED, which may or may not
 * carry an "ipfs/" prefix that the gateway url has had stripped -- so a
 * gateway url yields BOTH candidate hashes and either one matching a
 * cached path is the same picture.
 *
 * Returns a string to group on. Anything it does not recognise keys on its
 * own url, which is the behaviour it replaces.
 */
function activity_art_key($url) {
	$u = trim((string) $url);
	if ($u === '') return '';
	/* The cache-buster is not part of the picture. */
	$q = strpos($u, '?');
	if ($q !== false) $u = substr($u, 0, $q);

	/*
	 * OUR OWN HOST, EITHER SPELLING, AND WITH OR WITHOUT /staking.
	 *
	 * www.skulliance.io and skulliance.io are the same server and the same
	 * picture, and the platform writes BOTH into activity.image_url:
	 * realms.php announces a new realm with the www form while the raid and
	 * upgrade announces in db.php use the bare one. For a realm theme --
	 * which is not an NFT path and not a gateway url, so it falls through
	 * to keying on the url itself -- that is two keys for one image, and
	 * the poster drew the same skull twice. Reported from a real X share:
	 * eight Realms actions in a day, both writers hit, two identical tiles.
	 *
	 * Normalised the same way activity_digest_src() normalises what it
	 * DRAWS, which is why the duplicate was visibly identical: the two rows
	 * already resolved to one src by the time they reached the canvas, and
	 * only the key still told them apart.
	 */
	$u = preg_replace('~^https?://(?:www\.)?skulliance\.io~i', '', $u);
	if ($u !== '' && $u[0] !== '/' && !preg_match('~^[a-z][a-z0-9+.-]*:~i', $u)) $u = '/' . $u;
	$u = preg_replace('~^/staking/~i', '/', $u);

	/* A cached NFT: .../images/nfts/<project>/<collection>/<hash>.<ext> */
	if (preg_match('~/images/nfts/\d+/\d+/([0-9a-f]{32})\.[a-z0-9]+$~i', $u, $m)) {
		return 'nft:' . strtolower($m[1]);
	}

	/* A gateway url: the last path segment is the CID. Both hashings,
	   because the stored value may have carried an "ipfs/" prefix. */
	if (preg_match('~^https?://~i', $u) && preg_match('~/([A-Za-z0-9]{40,})/?$~', $u, $m)) {
		/* BOTH alternatives carry the prefix. Without it the second one
		   is a bare hash while a cached path keys as "nft:<hash>", so it
		   could never match and half the gateway/cached pairs stayed
		   duplicated -- which the harness caught and I had not. */
		return 'nft:' . md5($m[1]) . '|nft:' . md5('ipfs/' . $m[1]);
	}

	return strtolower($u);
}

/**
 * Fold a list of rows down to one per picture, keeping the first of each.
 *
 * The keys from activity_art_key() can be ALTERNATIVES ("a|b"), because a
 * gateway url cannot know which way its CID was hashed into the cache. Two
 * rows match when they share any alternative, so a seen-set of individual
 * alternatives is what this tracks rather than the whole key.
 */
function activity_art_dedupe($rows, $limit) {
	$seen = array();
	$out  = array();
	foreach ($rows as $row) {
		$key = activity_art_key(isset($row['image_url']) ? $row['image_url'] : '');
		if ($key === '') continue;
		$alts = explode('|', $key);
		$hit  = false;
		foreach ($alts as $a) if (isset($seen[$a])) { $hit = true; break; }
		if ($hit) continue;
		foreach ($alts as $a) $seen[$a] = true;
		$out[] = $row;
		if (count($out) >= $limit) break;
	}
	return $out;
}

function activity_digest_src($url) {
	$url = trim((string) $url);
	if ($url === '') return '';

	if (preg_match('~^https?://(?:www\.)?skulliance\.io/staking/(.+)$~i', $url, $m)) return $m[1];
	if (preg_match('~^https?://(?:www\.)?skulliance\.io/(.+)$~i', $url, $m))         return '/' . $m[1];
	/* Already relative. Guard against a protocol-relative //evil.com/x,
	   which is NOT a local path however much it looks like one. */
	if ($url[0] !== '/' && strpos($url, '//') !== 0 && !preg_match('~^[a-z][a-z0-9+.-]*:~i', $url)) return $url;
	if (strpos($url, '//') === 0) return '';
	if (preg_match('~^/(?!/)~', $url)) return $url;

	if (preg_match('~^https://cdn\.discordapp\.com/~i', $url)) return $url;

	return '';
}
