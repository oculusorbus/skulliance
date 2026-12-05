<?php
/**
 * lib/my-nfts-lib.php -- the folder tree behind My NFTs.
 *
 * WHY A TREE AND NOT A PAGER. nfts.collection_id -> collections.project_id
 * -> projects is the shape of the data and the sort order of every query
 * that has ever listed it. Paging cut an arbitrary line through that: page
 * three of 1,483 NFTs is not a thing anybody was looking for. Folders are
 * what the rows already are.
 *
 * The page asks this file three questions:
 *
 *   What do they hold, grouped       -- mn_tree()
 *   Which level are we on            -- mn_level()
 *   What goes on the front of a tile -- mn_thumbs() / mn_stack()
 *
 * Everything that decides anything is a pure function over arrays, so
 * my-nfts-folders-harness.php can drive the whole navigation -- including
 * the cases nobody has an account for, like a staker holding exactly one
 * collection -- without a database.
 */

/* Five, like pool.pm. Enough for the stack to read as a pile rather than a
   pair, few enough that the one in front is still clearly one picture. */
if (!defined('MN_STACK_MAX')) define('MN_STACK_MAX', 5);

/*
 * WHERE THE SIX FOUNDING PROJECTS STOP.
 *
 * db.php has three answers to "what is core" -- getProjects('founding') is
 * 1..6, getProjects('core') is <= 7, and getNFTsData()'s `filterby=core` is
 * IN(1,2,3,4,5,6) -- so this file says which one it means rather than
 * implying it with a bare 6. It is the founding six: the projects whose
 * points are the platform's own.
 */
if (!defined('MN_FOUNDING_MAX')) define('MN_FOUNDING_MAX', 6);

/**
 * WHAT THEY HOLD, one row per collection.
 *
 * One GROUP BY over an indexed user_id, which is cheaper than the COUNT +
 * LIMIT pair it replaces, and it answers every level at once: the counts
 * and nightly rates on the project tiles are these rows summed, and the
 * figures in the masthead are all of them summed.
 *
 * ORDER COMES OUT OF mn_tree_sort(), not out of here. The query orders
 * anyway, so a reader of the SQL is not told something untrue and the
 * grouping is stable; but what the tiles are actually sorted by is a pure
 * function with a harness on it, because "which folder is first" is a
 * decision and not a side effect of a FIELD() list.
 *
 * GROUP BY names every selected column rather than leaning on c.id being a
 * primary key: ONLY_FULL_GROUP_BY resolves that through a join on some
 * servers and not others, and this has to run on whatever the host gives us.
 */
function mn_tree($conn, $uid) {
	$uid = (int)$uid;
	if ($uid <= 0) return array();
	$sql = "SELECT p.id AS project_id, p.name AS project_name, p.currency AS currency,
	               c.id AS collection_id, c.name AS collection_name, c.rate AS rate,
	               COUNT(*) AS n
	          FROM nfts n
	          INNER JOIN collections c ON c.id = n.collection_id
	          INNER JOIN projects    p ON p.id = c.project_id
	         WHERE n.user_id = $uid
	      GROUP BY p.id, p.name, p.currency, c.id, c.name, c.rate
	      ORDER BY IF(p.id <= " . MN_FOUNDING_MAX . ", " . MN_FOUNDING_MAX . " - p.id, 100 + p.id), c.name";
	$res  = $conn->query($sql);
	$rows = array();
	if ($res) while ($r = $res->fetch_assoc()) $rows[] = $r;
	return mn_tree_build($rows);
}

/** The same rows as a project => collections tree. Pure. */
function mn_tree_build($rows) {
	$tree = array();
	foreach ($rows as $r) {
		$pid = (int)$r['project_id'];
		$cid = (int)$r['collection_id'];
		$n   = (int)$r['n'];
		/* The rate is per NFT per night and lives on the COLLECTION, so a
		   project's nightly yield is every collection's rate times how many
		   of it they hold -- not a project rate, which does not exist. */
		$night = $n * (float)$r['rate'];
		if (!isset($tree[$pid])) {
			$tree[$pid] = array(
				'id'       => $pid,
				'name'     => (string)$r['project_name'],
				'currency' => (string)$r['currency'],
				'n'        => 0,
				'night'    => 0.0,
				'colls'    => array(),
			);
		}
		$tree[$pid]['n']     += $n;
		$tree[$pid]['night'] += $night;
		$tree[$pid]['colls'][$cid] = array(
			'id'         => $cid,
			'project_id' => $pid,
			'name'     => (string)$r['collection_name'],
			'rate'     => (float)$r['rate'],
			'currency' => (string)$r['currency'],
			'n'        => $n,
			'night'    => $night,
		);
	}
	return mn_tree_sort($tree);
}

/**
 * FOUNDING FIRST, THEN ALPHABETICAL -- and the second half is the fix.
 *
 * The tail used to be id order, which is the order the projects were
 * onboarded in: meaningless to a holder, and getting steadily more
 * meaningless as the list grows past forty. Every other project list on the
 * platform is already alphabetical -- getProjects() ends in ORDER BY name
 * ASC whichever set you ask it for -- so this was the odd one out.
 *
 * The founding six keep 6..1, which is the order they are in everywhere
 * else and is not alphabetical for a reason.
 *
 * ANYTHING THAT IS NEITHER goes in the alphabetical half, which is where
 * ids 7 and 15 land -- db.php counts them as neither founding nor partner,
 * so they have no order of their own to keep and name is the better answer
 * for them too.
 *
 * COLLECTIONS ARE SORTED HERE AS WELL, so the whole shape of the tree is
 * decided in one readable place rather than half here and half in an ORDER
 * BY two functions away.
 */
function mn_tree_sort($tree) {
	uasort($tree, 'mn_project_cmp');
	foreach ($tree as $pid => $p) {
		uasort($tree[$pid]['colls'], function ($a, $b) {
			return strnatcasecmp($a['name'], $b['name']);
		});
	}
	return $tree;
}

function mn_project_cmp($a, $b) {
	$af = ((int)$a['id'] <= MN_FOUNDING_MAX);
	$bf = ((int)$b['id'] <= MN_FOUNDING_MAX);
	if ($af !== $bf) return $af ? -1 : 1;
	if ($af) return (int)$b['id'] - (int)$a['id'];
	/* strnatcasecmp, not strcasecmp: "Season 2" belongs before "Season 10". */
	return strnatcasecmp($a['name'], $b['name']);
}

/** Every NFT they hold, summed. */
function mn_tree_total($tree) {
	$n = 0;
	foreach ($tree as $p) $n += (int)$p['n'];
	return $n;
}

/**
 * What the whole holding earns a night, by currency, biggest first.
 *
 * The masthead used to add up the 27 rows that happened to be on screen and
 * label the answer "(page)", because a pager is all it had. Nothing is a
 * page any more, so the figure can be the real one.
 */
function mn_tree_night($tree) {
	$out = array();
	foreach ($tree as $p) {
		$c = $p['currency'];
		$out[$c] = (isset($out[$c]) ? $out[$c] : 0) + $p['night'];
	}
	arsort($out);
	return $out;
}

/**
 * WHICH LEVEL ARE WE ON -- the only navigation decision this page makes.
 *
 * Takes the request as it arrives and returns where it actually lands:
 *
 *   projects     the folder grid
 *   collections  one project's folders
 *   nfts         the pictures, which is the only level that can page
 *
 * TWO RULES, and the second is the one worth having a function for.
 *
 * NOTHING IS OBEYED THAT THEY DO NOT HOLD. A project id typed into the
 * address bar for a project they own nothing in, or a collection id from
 * somebody else's shared link, drops back to the level above instead of
 * drawing an empty grid with somebody else's name on it.
 *
 * A LEVEL WITH ONE CHILD IS SKIPPED. A folder you click to be shown one
 * folder is a click that exists to be clicked. The old collection dropdown
 * already refused to draw itself for a single collection -- "a select with
 * one option is furniture" -- and this is the same rule for the same reason,
 * applied at both levels: a staker in one project lands on its collections,
 * and if that project holds one collection they land on the pictures.
 *
 * 'auto' says a level was skipped, so the crumbs can still show the whole
 * path and the back link can go somewhere that is not where they are.
 */
function mn_level($filterby, $coll, $tree, $flat = false) {
	$at = array('level' => 'projects', 'project' => 0, 'collection' => 0, 'auto' => false);
	if (!$tree) return $at;

	/* 'core' and 'None' are the shared project control's words for "more
	   than one project", which is what the folder grid is. Only a number
	   names a folder. */
	$pid = (is_numeric($filterby) && (int)$filterby > 0) ? (int)$filterby : 0;
	$cid = (int)$coll;

	if ($pid && !isset($tree[$pid])) { $pid = 0; $cid = 0; }
	if (!$pid) $cid = 0;                                   /* a collection is never loose */
	if ($cid && !isset($tree[$pid]['colls'][$cid])) $cid = 0;

	/*
	 * THE FLAT VIEW KEEPS WHAT SURVIVED THAT and skips everything below.
	 *
	 * It used to throw the filter away, which made "view all as one grid"
	 * a wall with no way to narrow it -- so it was not, as promised, the
	 * page the folders replaced. It has the same two filters that page had.
	 *
	 * Below is where the skipping lives, and it must not reach here: a
	 * level with one child is worth skipping when you asked for folders,
	 * and never when you asked for everything.
	 */
	if ($flat) return array('level' => 'nfts', 'project' => $pid,
	                        'collection' => $cid, 'auto' => false);

	if (!$pid && count($tree) === 1) {
		$pid = (int)key($tree);
		$at['auto'] = true;
	}
	if ($pid && !$cid && count($tree[$pid]['colls']) === 1) {
		$cids = array_keys($tree[$pid]['colls']);
		$cid  = (int)$cids[0];
		$at['auto'] = true;
	}

	$at['project']    = $pid;
	$at['collection'] = $cid;
	$at['level']      = $cid ? 'nfts' : ($pid ? 'collections' : 'projects');
	return $at;
}

/**
 * WRITE DOWN WHERE WE ARE, in one place.
 *
 * Every link on the page comes through here -- the folders, the trail, and
 * every one of the pager's buttons. That last one is the reason it exists
 * rather than being written out at each site: the old pager carried the
 * project on Prev and Next and not on the NUMBERED links, so clicking "3"
 * silently widened back out to the whole project. A link that cannot be
 * written by hand cannot be written wrong by hand.
 */
function mn_url($project = 0, $collection = 0, $flat = false, $page = 0) {
	$q = array();
	/* view=all and a project are not alternatives: the flat view has the
	   same two filters the old page had, and they have to be in the link
	   or a filtered wall is not something you can send or come back to. */
	if ($flat) $q[] = 'view=all';
	if ((int)$project)    $q[] = 'filterby=' . (int)$project;
	if ((int)$collection) $q[] = 'collection=' . (int)$collection;
	if ((int)$page > 1)   $q[] = 'page=' . (int)$page;
	return 'my-nfts.php' . ($q ? '?' . implode('&', $q) : '');
}

/**
 * UP TO FIVE PICTURES PER COLLECTION, for the fronts of the tiles.
 *
 * One query for every tile on the screen rather than one per tile: at the
 * project level a screen can carry fifteen folders over forty collections,
 * and forty round trips to fetch five rows each is forty round trips.
 *
 * It reads every row the staker holds and throws most of them away, which
 * looks wasteful and is not: it is a single indexed scan of two small
 * columns, against the alternative of a window function this MySQL may not
 * have or a GROUP_CONCAT whose 1024-byte truncation would corrupt the first
 * inline data: URI it met.
 */
function mn_thumbs($conn, $uid, $max = MN_STACK_MAX) {
	$uid = (int)$uid;
	$out = array();
	if ($uid <= 0) return $out;
	$res = $conn->query("SELECT collection_id, ipfs FROM nfts
	                      WHERE user_id = $uid
	                   ORDER BY collection_id, id");
	if ($res) while ($r = $res->fetch_assoc()) {
		$cid = (int)$r['collection_id'];
		if (isset($out[$cid]) && count($out[$cid]) >= $max) continue;
		$out[$cid][] = (string)$r['ipfs'];
	}
	return $out;
}

/**
 * THE PILE ON THE FRONT OF A TILE.
 *
 * A collection folder shows its own first few. A PROJECT folder takes one
 * from each collection IN THE ORDER THOSE COLLECTIONS ARE SHOWN IN, which
 * is by name, before it takes a second from any of them --
 * so a project with five collections shows five different collections
 * rather than five of whichever one sorts first -- the pile is a picture of
 * what is inside the folder, and five near-identical pieces from one
 * collection is a worse picture of that than five unlike ones.
 *
 * Returns the ids alongside the CID because resolving a picture to a local
 * file needs the collection and project it belongs to.
 */
function mn_stack($node, $thumbs, $max = MN_STACK_MAX) {
	$out = array();
	if (isset($node['colls'])) {
		$lists = array();
		foreach ($node['colls'] as $cid => $c)
			if (!empty($thumbs[$cid])) $lists[$cid] = $thumbs[$cid];
		for ($i = 0; $i < $max && count($out) < $max; $i++) {
			foreach ($lists as $cid => $list) {
				if (!isset($list[$i])) continue;
				$out[] = array('ipfs' => $list[$i], 'collection_id' => (int)$cid,
				               'project_id' => (int)$node['id']);
				if (count($out) >= $max) break;
			}
		}
		return $out;
	}
	$cid  = (int)$node['id'];
	$list = isset($thumbs[$cid]) ? array_slice($thumbs[$cid], 0, $max) : array();
	foreach ($list as $ipfs)
		$out[] = array('ipfs' => $ipfs, 'collection_id' => $cid,
		               'project_id' => (int)$node['project_id']);
	return $out;
}

/**
 * ONE DIRECTORY LISTING INSTEAD OF A HUNDRED GLOBS.
 *
 * getIPFS() answers "is there a local copy" with a glob per NFT, and a glob
 * whose only wildcard is the extension still reads the whole directory. At
 * 27 rows a page that was 27 reads of a directory that can hold ten
 * thousand files. A collection view is one directory, so reading it once
 * and asking the array is the same answer for a fraction of the work.
 *
 * ONLY WHEN IT PAYS. Building the index costs the same read plus an array
 * of every filename in there, so it is worth it for a page drawing a whole
 * collection out of one directory and NOT for a tile taking one picture out
 * of each of forty. mn_art()'s $bulk argument is which of those two the
 * caller is -- see the single getIPFS() call below, which is still the only
 * one on this page's side of the line.
 */
function mn_local_index($project_id, $collection_id) {
	static $seen = array();
	$key = (int)$project_id . '/' . (int)$collection_id;
	if (isset($seen[$key])) return $seen[$key];
	$out = array();
	$dir = dirname(__DIR__) . '/images/nfts/' . (int)$project_id . '/' . (int)$collection_id;
	$dh  = @opendir($dir);
	if ($dh) {
		while (($f = readdir($dh)) !== false) {
			$dot = strrpos($f, '.');
			if ($dot === false || $dot === 0) continue;
			$stem = substr($f, 0, $dot);
			/* glob() returns sorted, and two extensions can share a stem.
			   Keeping the first alphabetically picks what glob picked. */
			if (!isset($out[$stem]) || strcmp($f, $out[$stem]) < 0) $out[$stem] = $f;
		}
		closedir($dh);
	}
	return $seen[$key] = $out;
}

/*
 * WHAT A FOLDER TILE IS ALLOWED TO WEIGH.
 *
 * Measured on the real projects screen before any of this existed: 184
 * pictures, 498 MEGABYTES. 33 of them were GIFs and those alone were 394MB
 * -- 12MB each on average, the largest 67MB -- and every one of them was
 * also animating, forty-odd postage stamps moving at once behind the names
 * you are trying to read.
 *
 * Both halves of that are the same mistake: a folder tile was loading the
 * ARTWORK, full size, to draw it 90 pixels wide. A 320px static copy is
 * around 20KB, so the same screen is a few megabytes and holds still.
 *
 * 320 AND NOT 90, because the tile grows with the column and a phone is
 * drawing it at 2x.
 */
if (!defined('MN_THUMB_PX'))     define('MN_THUMB_PX', 320);
/*
 * AND A BIGGER ONE FOR THE GRID OF ACTUAL NFTs.
 *
 * That grid was left on the full artwork on purpose, and then a project
 * with a single collection -- which is skipped straight past -- turned out
 * to BE the first screen for its holders: twelve full-size GIFs, animating,
 * exactly the thing that was reported. A card is drawn around 190px, so 640
 * is sharp at 2x with room to spare, and the artwork at its own size is
 * still one click away in the dossier and the full-screen view.
 */
if (!defined('MN_GRID_PX'))      define('MN_GRID_PX', 640);
/*
 * MADE ON DEMAND AND STRICTLY RATIONED. A holder opening this page for the
 * first time would otherwise convert every picture they own in one request.
 * Whatever is not made this time falls back to the original and gets made
 * on a later load, so the page is never waiting on this and never broken by
 * it. Both caps, because eight small PNGs and eight 60MB GIFs are not the
 * same amount of work.
 */
if (!defined('MN_THUMB_MAX'))    define('MN_THUMB_MAX', 8);
if (!defined('MN_THUMB_SECS'))   define('MN_THUMB_SECS', 2.5);
/*
 * WHAT THE CATCH-UP PASS GETS, which is the same budget an order of
 * magnitude bigger, because it runs AFTER the response has gone out.
 *
 * Eight a request looked prudent and was not: a screen with 184 pictures
 * on it needed twenty-three visits to settle, and in the meantime the
 * complaint stands. Nobody waits on these, so the only real limit is not
 * tying up a worker.
 */
if (!defined('MN_THUMB_LATER_MAX'))  define('MN_THUMB_LATER_MAX', 120);
if (!defined('MN_THUMB_LATER_SECS')) define('MN_THUMB_LATER_SECS', 25.0);
/* An NFT minted at 6000x6000 is 144MB of truecolor before anything is
   drawn. Skipped rather than risking the whole request on it. */
if (!defined('MN_THUMB_PIXELS')) define('MN_THUMB_PIXELS', 25000000);

/**
 * THE PICTURE FOR A FOLDER TILE: small, still, and local or nothing.
 *
 * Falls back to mn_art() whenever there is no thumbnail yet -- no local
 * original to make one from, the budget spent, GD refusing the file. The
 * tile is never empty; it is just heavier until a later load catches up.
 */
function mn_thumb_art($ipfs, $collection_id, $project_id, $px = MN_THUMB_PX) {
	$pid = (int)$project_id; $cid = (int)$collection_id; $px = (int)$px;
	if ($pid <= 0) return mn_art($ipfs, $cid, $pid);
	$idx = mn_local_index($pid, $cid);
	$key = md5((string)$ipfs);
	/* No local copy means no first frame to read and no pixels to shrink.
	   Caching the original is what the save-artwork button is for. */
	if (!isset($idx[$key])) return mn_art($ipfs, $cid, $pid);

	$root = dirname(__DIR__);
	$src  = $root . '/images/nfts/' . $pid . '/' . $cid . '/' . $idx[$key];
	/* THE SIZE IS IN THE PATH. Two screens want two sizes of the same
	   picture, and a cache with one name for both serves whichever was
	   asked for first. */
	$tail = 'images/nfts/thumbs/' . $px . '/' . $pid . '/' . $cid . '/' . $key . '.jpg';
	$dst  = $root . '/' . $tail;

	$have = @filemtime($dst);
	/* A re-uploaded original leaves a thumbnail of the old one behind, and
	   it would never be reconsidered without this. */
	if ($have && $have >= (int)@filemtime($src)) return '/staking/' . $tail . '?v=' . $have;

	if (mn_thumb_budget_left()) {
		if (mn_thumb_make($src, $dst, $px)) {
			$mt = @filemtime($dst);
			return '/staking/' . $tail . ($mt ? '?v=' . $mt : '');
		}
	} else {
		/* Out of budget is the one failure worth coming back to: the file
		   is there and readable, we simply ran out of this request. */
		mn_thumb_defer($src, $dst, $px);
	}
	return mn_art($ipfs, $cid, $pid, true);
}

/** Is there room to make another one in this request? */
function mn_thumb_budget_left() {
	if (!isset($GLOBALS['mn_thumb_began'])) $GLOBALS['mn_thumb_began'] = microtime(true);
	if (!isset($GLOBALS['mn_thumb_made']))  $GLOBALS['mn_thumb_made']  = 0;
	$max  = isset($GLOBALS['mn_thumb_max'])  ? $GLOBALS['mn_thumb_max']  : MN_THUMB_MAX;
	$secs = isset($GLOBALS['mn_thumb_secs']) ? $GLOBALS['mn_thumb_secs'] : MN_THUMB_SECS;
	if ($GLOBALS['mn_thumb_made'] >= $max) return false;
	if (microtime(true) - $GLOBALS['mn_thumb_began'] > $secs) return false;
	return true;
}

/**
 * MAKE THE REST AFTER THE PAGE HAS GONE OUT.
 *
 * Eight a request is all a visitor should ever wait for, and a screen with
 * 184 pictures on it then needs twenty-three visits to settle -- during
 * which it is still the slow, animating page somebody complained about.
 *
 * So the ones that did not fit are done in a shutdown pass, after
 * litespeed_finish_request() has released the browser. That call is the
 * one thing on this server that genuinely defers work past the response;
 * the belief that nothing could is recorded in MAINTENANCE.md and was
 * about fastcgi_finish_request(), which this SAPI does not have.
 * webhooks.php owns the release and it is idempotent, so this borrows it
 * rather than keeping a second copy of a thing that is easy to get wrong.
 */
function mn_thumb_defer($src, $dst, $px) {
	if (!mn_thumb_defers(PHP_SAPI, !empty($GLOBALS['mn_thumb_cli']))) return;
	if (!isset($GLOBALS['mn_thumb_queue'])) {
		$GLOBALS['mn_thumb_queue'] = array();
		register_shutdown_function('mn_thumb_catchup');
	}
	/* Keyed, because five tiles can want the same picture. */
	$GLOBALS['mn_thumb_queue'][$dst] = array($src, $dst, (int)$px);
}

/**
 * Should this one wait for the response, or is there no response to wait
 * for? Pure, and separate from the queue, so a harness can put both answers
 * through it -- the same shape as skl_discord_defers(), and for the same
 * reason.
 *
 * ON CLI THERE IS NOTHING TO DEFER PAST: a cron that exits immediately
 * would run its shutdown function straight away, which is not deferral, it
 * is the same work in a worse place. $forced is how the harness asserts the
 * queue fills, and nothing in the platform sets it.
 */
function mn_thumb_defers($sapi, $forced = false) {
	if ($sapi !== 'cli') return true;
	return (bool)$forced;
}

function mn_thumb_catchup() {
	if (empty($GLOBALS['mn_thumb_queue'])) return;
	$jobs = $GLOBALS['mn_thumb_queue'];
	$GLOBALS['mn_thumb_queue'] = array();
	if (function_exists('skl_discord_release')) skl_discord_release();
	@set_time_limit((int)MN_THUMB_LATER_SECS + 30);
	/* A fresh, much larger budget: nobody is waiting on these now. */
	$GLOBALS['mn_thumb_began'] = microtime(true);
	$GLOBALS['mn_thumb_made']  = 0;
	$GLOBALS['mn_thumb_max']   = MN_THUMB_LATER_MAX;
	$GLOBALS['mn_thumb_secs']  = MN_THUMB_LATER_SECS;
	foreach ($jobs as $j) {
		if (!mn_thumb_budget_left()) break;
		try { mn_thumb_make($j[0], $j[1], $j[2]); }
		catch (Throwable $e) { error_log('my-nfts thumb: ' . $e->getMessage()); }
	}
}

/**
 * One first frame, scaled down, flattened, written atomically.
 *
 * THE FIRST FRAME IS FREE: imagecreatefromgif() reads one image out of an
 * animated GIF and knows nothing about the rest, so "stop it animating" and
 * "stop it weighing 67MB" are the same operation and neither needs a
 * library the server does not have.
 *
 * JPEG OUT, whatever went in. Transparency is composited onto #07111d,
 * which is the colour of the card it will be drawn on, so a PNG with alpha
 * looks identical and costs a quarter as much as keeping the channel.
 */
function mn_thumb_make($src, $dst, $px = MN_THUMB_PX) {
	if (!mn_thumb_budget_left()) return false;
	/* The ATTEMPT is what costs time, so a failure spends budget too. */
	$GLOBALS['mn_thumb_made']++;
	$px = max(1, (int)$px);

	@mkdir(dirname($dst), 0775, true);
	/* Written beside and renamed: a half-finished file under the name the
	   page is already asking for is a broken picture served to somebody. */
	$tmp = $dst . '.' . getmypid() . '.tmp';

	$ok = mn_thumb_imagick($src, $tmp, $px);
	if (!$ok) $ok = mn_thumb_gd($src, $tmp, $px);
	if (!$ok) { @unlink($tmp); return false; }
	if (!@rename($tmp, $dst)) { @unlink($tmp); return false; }

	/*
	 * THE THUMBNAIL WEARS THE ORIGINAL'S TIMESTAMP, and it has to.
	 *
	 * Staleness is "older than what it was made from", so a thumbnail
	 * stamped with the time it was MADE is still older than an original
	 * whose mtime is ahead of the clock -- a file copied with its times
	 * preserved, a server a few seconds off -- and it would be rebuilt on
	 * every request forever, silently, inside the budget. Wearing the
	 * source's time makes the test exact, and makes the ?v= on the URL
	 * change when and only when the artwork does.
	 */
	$mt = (int)@filemtime($src);
	if ($mt) @touch($dst, $mt);
	return true;
}

/**
 * IMAGICK FIRST, WHERE THERE IS ONE, because GD cannot read an animated
 * WebP at all -- not even its first frame. imagecreatefromwebp() simply
 * returns false, so those tiles kept the original and kept moving, which
 * is how this was reported.
 *
 * `[0]` is the whole trick: it decodes frame zero and never allocates the
 * rest, so a 200-frame loop costs one frame of memory.
 *
 * Returns false rather than throwing when the extension is absent, and
 * then GD has its turn. Nothing here depends on Imagick existing.
 */
function mn_thumb_imagick($src, $tmp, $px) {
	if (!class_exists('Imagick')) return false;
	try {
		$im = new Imagick();
		$im->readImage($src . '[0]');
		$w = (int)$im->getImageWidth();
		$h = (int)$im->getImageHeight();
		if ($w < 1 || $h < 1) { $im->clear(); return false; }
		/* Alpha onto the colour of the card it will be drawn on, so a JPEG
		   of a transparent PNG looks the same and costs a quarter. */
		$flat = new Imagick();
		$flat->newImage($w, $h, new ImagickPixel('#07111d'));
		$flat->compositeImage($im, Imagick::COMPOSITE_OVER, 0, 0);
		$im->clear();
		if ($w > $px || $h > $px) $flat->thumbnailImage($px, $px, true);
		$flat->setImageFormat('jpeg');
		$flat->setImageCompressionQuality(82);
		$ok = (bool)$flat->writeImage($tmp);
		$flat->clear();
		return $ok;
	} catch (Throwable $e) {
		return false;
	}
}

/** The same thing in GD, which is what the server is known to have. */
function mn_thumb_gd($src, $tmp, $px) {
	if (!function_exists('imagecreatetruecolor') || !function_exists('imagejpeg')) return false;
	$info = @getimagesize($src);
	if (!$info || empty($info[0]) || empty($info[1])) return false;
	$w = (int)$info[0]; $h = (int)$info[1];
	/* An NFT minted at 6000x6000 is 144MB of truecolor before anything is
	   drawn. Skipped rather than risking the whole request on it. */
	if ($w * $h > MN_THUMB_PIXELS) return false;

	switch ((int)$info[2]) {
		/* imagecreatefromgif() reads ONE frame out of an animated GIF and
		   knows nothing about the rest, which is why stopping the movement
		   and stopping the weight are the same operation. */
		case IMAGETYPE_GIF:  $im = function_exists('imagecreatefromgif')  ? @imagecreatefromgif($src)  : false; break;
		case IMAGETYPE_JPEG: $im = function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($src) : false; break;
		case IMAGETYPE_PNG:  $im = function_exists('imagecreatefrompng')  ? @imagecreatefrompng($src)  : false; break;
		/* An animated WebP lands here and GD returns false for it. That is
		   what mn_thumb_imagick() is in front of this for. */
		case IMAGETYPE_WEBP: $im = function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($src) : false; break;
		default: return false;
	}
	if (!$im) return false;

	/* Never enlarged. A 90px mint drawn at 320 is not a better thumbnail. */
	$scale = $px / max($w, $h);
	if ($scale > 1) $scale = 1;
	$tw = max(1, (int)round($w * $scale));
	$th = max(1, (int)round($h * $scale));

	$out = @imagecreatetruecolor($tw, $th);
	if (!$out) return false;
	imagefilledrectangle($out, 0, 0, $tw, $th, imagecolorallocate($out, 7, 17, 29));
	imagecopyresampled($out, $im, 0, 0, 0, 0, $tw, $th, $w, $h);
	/* NO imagedestroy(). It has done nothing since PHP 8.0 and is deprecated
	   in 8.5, where the notice prints in front of whatever is being written
	   -- dropship-art.php learned that and dropship-share-harness.php pins
	   it. The handles are freed when this function returns. */
	$im = null;
	$ok = @imagejpeg($out, $tmp, 82);
	$out = null;
	return (bool)$ok;
}

/**
 * The URL for one picture: the local copy when there is one, and whatever
 * getIPFS() says when there is not.
 *
 * The local branch is the only thing duplicated from getIPFS(), and it is
 * the stable half: md5 of the CID, the extension on disk, and the mtime
 * cache-buster that stops a re-uploaded image hiding behind a browser's old
 * copy. Everything else -- an inline data: URI, a collection that hosts its
 * own art over https, which gateway the fallback is this month -- is still
 * answered in one place by the function that owns it.
 */
function mn_art($ipfs, $collection_id, $project_id, $bulk = false) {
	if ($bulk && (int)$project_id > 0) {
		$idx = mn_local_index($project_id, $collection_id);
		$k   = md5((string)$ipfs);
		if (isset($idx[$k])) {
			/* The repo root IS /staking/, which is why the path on disk and
			   the path in the URL share everything after it. */
			$tail = (int)$project_id . '/' . (int)$collection_id . '/' . $idx[$k];
			$mt   = @filemtime(dirname(__DIR__) . '/images/nfts/' . $tail);
			return '/staking/images/nfts/' . $tail . ($mt ? '?v=' . $mt : '');
		}
	}
	return getIPFS($ipfs, $collection_id, $project_id);
}
