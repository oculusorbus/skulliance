<?php
/**
 * homepage-data.php — read-only figures for the public homepage.
 *
 * WHY THIS EXISTS RATHER THAN include 'db.php'.
 *
 * The homepage is included by the WordPress theme (see the header of
 * homepage.php), so anything it pulls in is loaded INSIDE WordPress. db.php
 * must not be, for three reasons that are all demonstrable:
 *
 *   include 'credentials/db_credentials.php'
 *       Relative, so it resolves against the CURRENT WORKING DIRECTORY --
 *       which under WordPress is the WP root, not /staking. It fails
 *       outright: "Failed to open stream: No such file or directory".
 *
 *   ini_set('display_errors', 1) and display_startup_errors
 *       Turns error output ON for the public front page. Every notice from
 *       WordPress or any plugin after that point is printed to visitors.
 *       This is the one that would actually embarrass you.
 *
 *   session_start() when a session cookie is present
 *       Writes a session file per visitor, and most WordPress page caches
 *       refuse to cache a response once a session exists -- so the homepage
 *       could quietly stop being cached at all.
 *
 * Plus 704KB and 426 functions parsed on a page that needs five numbers.
 *
 * A NOTE ON NAME COLLISIONS, because it is the argument people reach for
 * first and it is the weakest one here: 420 of those 426 functions are
 * camelCase, and WordPress core is snake_case and mostly wp_-prefixed, so
 * core cannot clash. Only six are lowercase -- alert, burn, craft,
 * fireworks, shatter, array_sort_by_column -- and none are core functions.
 * A plugin could still define one, and a duplicate is a fatal, but that is a
 * possibility rather than the reason to keep db.php out.
 *
 * So this is a deliberately tiny, self-contained alternative: absolute
 * paths, its own connection, every name prefixed hp_, no sessions, no error
 * display, and read-only.
 *
 * NOTHING HERE MAY BREAK THE HOMEPAGE. Every function returns a caller-
 * supplied fallback if the database is unreachable, slow, or the query
 * fails. A marketing page that 500s because a stat could not be counted is
 * a far worse outcome than one showing a rounded number from last week.
 *
 * USAGE, from homepage.php:
 *
 *     require_once __DIR__ . '/homepage-data.php';
 *     $staked = hp_stat_nfts_staked();          // int, 0 if unavailable
 *     echo number_format($staked);
 */

if (!defined('HP_CACHE_TTL'))  define('HP_CACHE_TTL', 300);   // 5 minutes
if (!defined('HP_DB_TIMEOUT')) define('HP_DB_TIMEOUT', 3);    // seconds

/**
 * The connection, opened once per request and only if something asks.
 *
 * Returns null rather than throwing. A short connect timeout matters more
 * here than anywhere else on the platform: this runs on the page everyone
 * lands on, and a database having a bad minute must cost a stale number
 * rather than a hung request.
 */
function hp_db() {
	static $conn = false;
	if ($conn !== false) return $conn;
	$conn = null;
	try {
		$cred = __DIR__ . '/credentials/db_credentials.php';
		if (!is_readable($cred)) return null;
		/* Scoped so the credential variables do not leak into the caller --
		   this file is included into WordPress's global scope. */
		$vals = (static function ($path) {
			include $path;
			return compact('servername', 'username', 'password', 'dbname');
		})($cred);
		if (empty($vals['servername'])) return null;

		/* mysqli throws by default from PHP 8.1. Off for this connection only
		   -- a homepage stat is not worth an exception reaching a visitor. */
		$prev = mysqli_report(MYSQLI_REPORT_OFF);
		$c = mysqli_init();
		if (!$c) { mysqli_report($prev); return null; }
		$c->options(MYSQLI_OPT_CONNECT_TIMEOUT, HP_DB_TIMEOUT);
		$ok = @$c->real_connect($vals['servername'], $vals['username'],
		                        $vals['password'], $vals['dbname']);
		mysqli_report($prev);
		if (!$ok) return null;
		$conn = $c;
	} catch (Throwable $e) {
		$conn = null;
	}
	return $conn;
}

/**
 * WHERE ONE KEY LIVES, and the three things the admin side needs.
 *
 * The path was built inside hp_cached() and nothing else could name it,
 * so "the homepage is showing a five-minute-old copy" was a fact only
 * this file knew. A testimonial approved on the platform appears to the
 * founder immediately and to a visitor up to five minutes later, and
 * with nothing able to say which of those you were looking at, the only
 * reading available was that it had not published at all.
 *
 * So: the path, the timestamp, and a way to drop it.
 */
function hp_cache_key($key) {
	return preg_replace('/[^a-z0-9_]/i', '', (string)$key);
}

function hp_cache_file($key) {
	return sys_get_temp_dir() . '/hp-stat-' . hp_cache_key($key) . '.txt';
}

/** When that key was last written, as a unix time. 0 = never. */
function hp_cache_when($key) {
	$f = hp_cache_file($key);
	if (!is_readable($f)) return 0;
	$t = @filemtime($f);
	return $t === false ? 0 : (int)$t;
}

/**
 * Drop every key starting with $prefix, so the next visitor reads the
 * database. The prefix rather than the exact key because the limit is
 * part of the name -- hp_testimonials(60) caches as `testimonials_60`,
 * and a caller asking for a different number writes a second file.
 *
 * Returns how many were removed, which is the only evidence available
 * that it did anything.
 */
function hp_cache_forget($prefix) {
	$pre = hp_cache_key($prefix);
	if ($pre === '') return 0;
	$hit = @glob(sys_get_temp_dir() . '/hp-stat-' . $pre . '*.txt');
	if (!is_array($hit)) return 0;
	$n = 0;
	foreach ($hit as $f) if (@unlink($f)) $n++;
	return $n;
}

/**
 * One scalar, cached on disk.
 *
 * THE CACHE IS THE POINT, not an optimisation. Without it every visitor and
 * every crawler runs a COUNT over the nfts table, and the homepage is the
 * most-hit page on the domain. Five minutes is far fresher than the manual
 * copy-paste this replaces, which was however old the last deploy was.
 *
 * A stale value is served when the query fails, so a database blip shows
 * last week's number instead of a zero -- a homepage that suddenly claims
 * nothing is staked is worse than one that is slightly behind.
 */
function hp_cached($key, callable $query, $fallback = 0) {
	$file = hp_cache_file($key);

	$cached = null;
	if (is_readable($file)) {
		$raw = @file_get_contents($file);
		if ($raw !== false && $raw !== '') {
			$cached = $raw;
			if (time() - (int)@filemtime($file) < HP_CACHE_TTL) return $cached;
		}
	}

	try {
		$conn = hp_db();
		if ($conn !== null) {
			$val = $query($conn);
			if ($val !== null) {
				@file_put_contents($file, (string)$val, LOCK_EX);
				return $val;
			}
		}
	} catch (Throwable $e) { /* fall through to the stale value */ }

	/* Touch the file so a hard-down database is not re-queried on every hit
	   for the next five minutes. */
	if ($cached !== null) { @touch($file); return $cached; }
	return $fallback;
}

/** Helper: first column of the first row, or null. */
function hp_scalar($conn, $sql) {
	$r = @$conn->query($sql);
	if (!$r || !$r->num_rows) return null;
	$row = $r->fetch_row();
	return isset($row[0]) ? $row[0] : null;
}

/* ---- the figures ---------------------------------------------------- */

/** NFTs currently staked — a real owner, on any chain. */
function hp_stat_nfts_staked($fallback = 0) {
	return (int)hp_cached('nfts_staked', function ($c) {
		return hp_scalar($c, "SELECT COUNT(*) FROM nfts WHERE user_id > 0");
	}, $fallback);
}

/** Collections earning rewards. */
function hp_stat_collections($fallback = 0) {
	return (int)hp_cached('collections', function ($c) {
		return hp_scalar($c, "SELECT COUNT(*) FROM collections");
	}, $fallback);
}

/** Artists — projects with at least one collection, which is what a visitor
 *  would count. A project row with nothing under it is not an artist yet. */
function hp_stat_artists($fallback = 0) {
	return (int)hp_cached('artists', function ($c) {
		return hp_scalar($c, "SELECT COUNT(DISTINCT project_id) FROM collections");
	}, $fallback);
}

/**
 * The chains staking actually runs on, with how much is on each.
 *
 * READ FROM THE DATABASE RATHER THAN LISTED, and that is the whole point
 * of it existing. The homepage named its chains in four separate hand-
 * written strings, and when Solana shipped only three got updated -- one
 * still read "built on Cardano with the XRP Ledger alongside it" months
 * later. A band of logos maintained by hand would be the fifth place to
 * go stale, and the most visible.
 *
 * A CHAIN WITH NO COLLECTIONS IS NOT ADVERTISED. blockchains can carry a
 * row that has been set up but has nothing on it yet -- that is a
 * configuration step, not a chain this platform stakes. Same rule as
 * hp_dhc_fighters(): a marketing section with empty frames is worse than
 * one section shorter.
 *
 * Ordered by how much is on each, so Cardano leads because it genuinely
 * does rather than because it is hardcoded first.
 *
 * Returns a list of ['slug','name','collections','projects'], or the
 * caller's fallback. The caller renders nothing on an empty list.
 */
function hp_chains($fallback = array()) {
	$raw = hp_cached('chains', function ($c) {
		$r = @$c->query(
			"SELECT b.slug, b.name,
			        COUNT(DISTINCT col.id)         AS collections,
			        COUNT(DISTINCT col.project_id) AS projects
			   FROM blockchains b
			   INNER JOIN collections col ON col.blockchain_id = b.id
			  WHERE b.active = 1
			  GROUP BY b.id, b.slug, b.name
			  ORDER BY collections DESC, b.id ASC");
		if (!$r) return null;
		$out = array();
		while ($row = $r->fetch_assoc()) {
			$slug = preg_replace('/[^a-z0-9-]/', '', strtolower((string)$row['slug']));
			if ($slug === '') continue;
			$out[] = array(
				'slug'        => $slug,
				'name'        => (string)$row['name'],
				'collections' => (int)$row['collections'],
				'projects'    => (int)$row['projects'],
			);
		}
		/* null, not '[]', so hp_cached() keeps the last good answer rather
		   than caching an empty band over it for five minutes. */
		return $out ? json_encode($out) : null;
	}, '');

	$list = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
	return is_array($list) ? $list : $fallback;
}

/**
 * The project currency icons, for a marquee of who stakes here.
 *
 * THE ICONS, NOT THE FLYERS. A wall of partner flyers is the obvious thing
 * to put here and it costs 42MB: those files are 1-3MB each at 1500px, and
 * a marquee renders them into 148px tiles. homepage.php pulled its own
 * flyer wall above the fold for exactly this reason and left a note saying
 * to bring it back only with resized sources. The currency icons are 6-8KB
 * each, white on transparent, and 150px is the size they are specified at
 * -- they are the asset this is for.
 *
 * DIAMOND and CARBON are the platform's own currencies rather than a
 * partner's, so they are left out of a strip that is about who joined;
 * skullswap.php excludes them from its tile set on the same grounds.
 *
 * Returns array of array('currency' => ..., 'name' => ...). The caller
 * builds the url, because the path is the caller's business and this is
 * the file that knows the query.
 */
function hp_project_icons($fallback = array()) {
	$raw = hp_cached('projecticons', function ($c) {
		$r = @$c->query(
			"SELECT LOWER(currency) AS currency, MIN(name) AS name
			   FROM projects
			  WHERE currency NOT IN ('DIAMOND','CARBON') AND currency != ''
			  GROUP BY LOWER(currency)
			  ORDER BY currency ASC");
		if (!$r) return null;
		$out = array();
		while ($row = $r->fetch_assoc()) {
			/* The currency becomes a FILENAME, so anything that is not a
			   plain token is dropped rather than escaped -- an icon path is
			   not the place to find out a currency had a slash in it. */
			$cur = preg_replace('/[^a-z0-9_-]/', '', strtolower((string)$row['currency']));
			if ($cur === '') continue;
			$out[] = array('currency' => $cur, 'name' => (string)$row['name']);
		}
		/* null, not '[]', so a failed query keeps the last good list rather
		   than caching an empty strip over it for five minutes. */
		return $out ? json_encode($out) : null;
	}, '');

	$list = (is_string($raw) && $raw !== '') ? json_decode($raw, true) : null;
	return is_array($list) ? $list : $fallback;
}

/**
 * One player's display name, for a page that has been handed their id.
 *
 * NOT CACHED, deliberately. hp_cached() keeps one file per key and this key
 * would be a user id, so caching it would scatter a file per invite code
 * that ever gets clicked. It is a primary-key lookup behind a condition
 * that is false for almost every visitor -- only an arrival carrying a
 * referral code reaches it at all.
 *
 * Returns '' when there is no such user or no database, and the caller
 * falls back to wording that names nobody.
 */
function hp_username($user_id) {
	$user_id = (int) $user_id;
	if ($user_id <= 0) return '';
	try {
		$c = hp_db();
		if ($c === null) return '';
		/* No mysqlnd on this host: query() and fetch_assoc(), never
		   get_result(). The id is cast above. */
		$r = @$c->query('SELECT username FROM users WHERE id = ' . $user_id . ' LIMIT 1');
		if (!$r || !$r->num_rows) return '';
		$row = $r->fetch_assoc();
		return trim((string) $row['username']);
	} catch (Throwable $e) { return ''; }
}

/** Wallets linked, across every chain. */
function hp_stat_wallets($fallback = 0) {
	return (int)hp_cached('wallets', function ($c) {
		return hp_scalar($c, "SELECT COUNT(*) FROM wallets");
	}, $fallback);
}

/* ---- DHC Fighters, for the public game page --------------------------- */

/**
 * Real player-built Fighters, newest first, for the scrolling strips on
 * dhcfighters-landing.php.
 *
 * REAL ONES, NOT MOCKUPS. The page's claim is that people build these, so
 * showing invented combinations would be both a lie and worse art -- players
 * make stranger and better Fighters than a random generator does.
 *
 * Returns a list of ['name' => string, 'traits' => array, 'layers' => array],
 * already ordered for drawing by dhcf_layer_order() when that is available.
 * Empty list on any failure, and the caller renders the section only when it
 * has something -- a marketing page with empty frames is worse than one
 * section shorter.
 *
 * Disassembled Fighters are excluded: their row survives so the build cannot
 * be replayed as new, but the Fighter no longer exists and showing it would
 * advertise something nobody can go and look at.
 */
function hp_dhc_fighters($limit = 24) {
	$limit = max(1, min(60, (int)$limit));
	$raw = hp_cached('dhc_fighters_' . $limit, function ($c) use ($limit) {
		$sql = "SELECT name, serial, traits FROM dhc_fighters
		         WHERE disassembled_at IS NULL AND invalid = 0 AND traits <> ''
		         ORDER BY id DESC LIMIT " . $limit;
		$r = @$c->query($sql);
		if (!$r) return null;
		$out = array();
		while ($row = $r->fetch_assoc()) {
			$t = json_decode($row['traits'], true);
			if (!is_array($t) || !$t) continue;
			$out[] = array(
				'name'   => ($row['name'] !== null && $row['name'] !== '')
				          ? $row['name'] : ('#' . $row['serial']),
				/* The canonical renderer names its file by serial + a hash of
				   the traits, so the serial has to travel with the Fighter. */
				'serial' => (int)$row['serial'],
				'traits' => $t,
			);
		}
		/* Cached as JSON because hp_cached() stores a scalar. */
		return json_encode($out);
	}, '');

	$list = $raw !== '' ? json_decode($raw, true) : array();
	if (!is_array($list)) return array();

	/* The draw order has per-trait exceptions -- a companion under the arms,
	   arms behind the torso -- so it comes from dhcf_layer_order() when the
	   config is loadable, and never from a hardcoded list here. Two lists
	   that can disagree about what a Fighter looks like is the bug that
	   already cost the Arena its effects. */
	$have_order = function_exists('dhcf_layer_order');
	if (!$have_order) {
		$cfg = __DIR__ . '/dhcfighters-config.php';
		if (is_readable($cfg)) { @include_once $cfg; $have_order = function_exists('dhcf_layer_order'); }
	}
	foreach ($list as $i => $f) {
		$list[$i]['layers'] = $have_order ? dhcf_layer_order($f['traits']) : array_keys($f['traits']);
	}
	return $list;
}

/**
 * PEOPLE currently staking, not NFTs.
 *
 * Distinct owners of a staked NFT. It is the stronger number of the two on
 * a homepage: a pile of assets says the platform is big, a count of people
 * says somebody else already decided this was worth doing. It also cannot
 * be inflated by one whale with a thousand pieces, which is exactly why it
 * is the honest one to show.
 */
/**
 * Approved testimonials, for the homepage.
 *
 * SAME RULES AS THE PLATFORM'S OWN WALL, re-stated here rather than
 * shared, because this file must not pull in testimonials-lib.php:
 * that would reach db.php through avatar_url(), and the whole reason
 * this file exists is keeping db.php out of WordPress. The three
 * conditions are the ones that decide whether a stranger may read a
 * testimonial -- approved, current, not withdrawn -- and they are
 * asserted against the library's own query so the two cannot drift.
 *
 * edited_body first, exactly like the platform: the founder may tidy
 * wording for readability, and the tidy is what publishes.
 *
 * The avatar URL is built here for the same reason, from the same CDN
 * and the same two columns avatar_url() uses.
 */
function hp_testimonials($limit = 6) {
	/* The homepage asks for all of them; this is the rail that stops
	   a runaway query, not an editorial limit. */
	$limit = max(1, min(60, (int)$limit));
	$raw = hp_cached('testimonials_' . $limit, function ($c) use ($limit) {
		/* The column arrived in an ALTER, so an install without it
		   still works and simply publishes the player's own words. */
		$hasEdit = false;
		$col = @$c->query("SHOW COLUMNS FROM testimonials LIKE 'edited_body'");
		if ($col && $col->num_rows > 0) $hasEdit = true;
		$sql = "SELECT t.body, " . ($hasEdit ? "t.edited_body," : "NULL AS edited_body,") . "
		               t.created_date, users.username, users.discord_id, users.avatar
		        FROM testimonials t
		        INNER JOIN users ON users.id = t.user_id
		        WHERE t.status = 'approved' AND t.is_current = 1
		          AND t.visibility <> 'private'
		        ORDER BY t.created_date DESC LIMIT " . $limit;
		$r = @$c->query($sql);
		if (!$r) return null;
		$out = array();
		while ($row = $r->fetch_assoc()) {
			$body = trim((string)$row['edited_body']);
			if ($body === '') $body = trim((string)$row['body']);
			if ($body === '') continue;
			$av = '';
			$id = trim((string)$row['discord_id']);
			$hash = trim((string)$row['avatar']);
			if (preg_match('/^[0-9]{5,25}$/', $id) && preg_match('/^[A-Za-z0-9_]{8,64}$/', $hash)) {
				$ext = (strpos($hash, 'a_') === 0) ? 'gif' : 'png';
				$av  = 'https://cdn.discordapp.com/avatars/' . $id . '/' . $hash . '.' . $ext . '?size=128';
			}
			$out[] = array('body' => $body, 'name' => (string)$row['username'], 'avatar' => $av);
		}
		return json_encode($out);
	}, '');

	$list = $raw !== '' ? json_decode($raw, true) : array();
	return is_array($list) ? $list : array();
}

function hp_stat_stakers($fallback = 0) {
	return (int)hp_cached('stakers', function ($c) {
		return hp_scalar($c, "SELECT COUNT(DISTINCT user_id) FROM nfts WHERE user_id > 0");
	}, $fallback);
}

/** Blockchains actually carrying a collection, so this says 2 only once XRPL
 *  really has one rather than because a row exists in `blockchains`. */
function hp_stat_chains($fallback = 1) {
	return (int)hp_cached('chains', function ($c) {
		return hp_scalar($c, "SELECT COUNT(DISTINCT blockchain_id) FROM collections");
	}, $fallback);
}
