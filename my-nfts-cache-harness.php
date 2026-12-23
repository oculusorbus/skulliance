<?php
/**
 * my-nfts-cache-harness.php -- the "save these artworks" button on My NFTs.
 *
 * WHAT THIS IS REALLY GUARDING. ajax/cache-nft-image.php already had a
 * caller: every image that failed to load called it automatically, and on a
 * page where many failed at once those parallel requests saturated PHP-FPM
 * and locked the site. That path was cut back to showing a skull
 * (healNFT in skulliance.js still only does that).
 *
 * The button calls the same endpoint again, and is safe only because of the
 * shape: bounded by the page, strictly one request in flight, and started by
 * a person. Every one of those is checked below, because losing any of them
 * re-creates an outage rather than a bug.
 */
$fails = 0;
function ok($c, $w) { global $fails; if (!$c) { $fails++; echo "FAIL  $w\n"; } else echo "ok    $w\n"; }

$src = file_get_contents(__DIR__ . '/my-nfts.php');
/*
 * A SECOND COPY WITH THE COMMENTS GONE, for the checks that count call
 * sites. This file explains itself at length and names both getIPFS() and
 * cacheNFTImage() in prose -- counting those as calls said the page did
 * things it does not do, and would have gone on saying so after the real
 * calls were removed. harness-strip.php is the repo's stripper; the naive
 * regex every harness used to inline eats `accept="image/*"` and takes
 * kilobytes of live code with it.
 */
require_once __DIR__ . '/harness-strip.php';
$code = harness_strip_comments($src);

echo "-- the page knows which NFTs have no local copy --\n";
ok(strpos($src, '$mn_uncached = array();') !== false, 'it keeps a list of them');
ok(preg_match('/foreach \(\$mn_rows as \$r\) \{/', $src), 'built in a pass over the rows');
ok(strpos($src, "strpos(\$url, '/staking/images/nfts/') === 0") !== false,
   'and decides by what mn_art() returned, not a second glob');
/*
 * THE SINGLE CALL SITE MOVED, it did not multiply. mn_art() answers from a
 * directory read when the page is drawing a whole collection out of one
 * directory and hands everything else to getIPFS() -- which is still the
 * only thing that knows about data: URIs, self-hosted art and which gateway
 * the fallback is this month. One call site there, none here.
 */
$mnlib = harness_strip_comments(file_get_contents(__DIR__ . '/lib/my-nfts-lib.php'));
ok(strpos($code, 'getIPFS(') === false,
   'the page does not call getIPFS itself (' . substr_count($code, 'getIPFS(') . ' call sites)');
ok(substr_count($mnlib, 'getIPFS(') === 1,
   'mn_art() calls it exactly once (' . substr_count($mnlib, 'getIPFS(') . ')');
ok(strpos($src, 'mn_thumb_art($r["ipfs"], $r["collection_id"], $r["project_id"], MN_GRID_PX)') !== false,
   'and the grid draws from a thumbnail, through the bulk directory read');
/*
 * The uncached test still means what it meant. A thumbnail only ever
 * exists when the original is already local, so a thumbnail URL is a local
 * URL -- and a picture with no local copy still comes back as the gateway
 * and is still counted.
 */
ok(strpos($mnlib, "if (!isset(\$idx[\$key])) return mn_art(\$ipfs, \$cid, \$pid);") !== false,
   'because art with no local copy is handed straight back as the gateway URL');
ok(strpos($src, "strpos((string)\$r[\"ipfs\"], 'data:image') !== false") !== false,
   'an inline data URI is not counted -- there is no file to fetch');

echo "\n-- the button only exists when there is something to do --\n";
ok(preg_match('/if \(\$mn_uncached\):/', $src), 'the button is inside a guard on that list');
ok(substr_count($src, 'if ($mn_uncached):') === 2,
   'and so are the modal and its script (' . substr_count($src, 'if ($mn_uncached):') . ' guards)');
ok(strpos($src, 'count($mn_uncached)') !== false, 'the count is shown on it');

echo "\n-- it reuses the endpoint rather than caching inline --\n";
ok(strpos($src, "ajax/cache-nft-image.php") !== false, 'it posts to the shared endpoint');
ok(strpos($code, 'cacheNFTImage(') === false,
   'and does NOT call the cache library itself, which would bypass the rate limit');
$ep = file_get_contents(__DIR__ . '/ajax/cache-nft-image.php');
ok(strpos($ep, 'rl_max') !== false, 'the endpoint still rate-limits');
ok(strpos($ep, 'SELECT n.ipfs') !== false, 'and still reads the CID from the database, not the client');

echo "\n-- STRICTLY SERIAL, which is the whole reason this is safe --\n";
/*
 * The runner is a function that calls itself only from a completion handler.
 * What must never appear is a loop that fires them all: that is precisely
 * what took the site down before.
 */
$i = strpos($src, "btn.addEventListener('click'");
$j = strpos($src, '})();', $i);
$run = substr($src, $i, $j - $i);
ok($run !== '', 'the click handler is there to read');
ok(substr_count($run, 'xhr.send(') === 1, 'exactly one send() in the whole runner');
ok(substr_count($run, 'new XMLHttpRequest()') === 1, 'and one request object');
ok(!preg_match('/(for|while)\s*\([^)]*\)\s*\{[^}]*xhr/s', $run),
   'no loop wraps the request');
ok(!preg_match('/ids\.(forEach|map)\s*\(/', $run),
   'the id list is never iterated to fire requests');
ok(strpos($run, 'function step()') !== false, 'it steps instead');
ok(preg_match('/done\+\+;.*?step\(\);/s', $run),
   'and the next step only happens after one finishes');
ok(strpos($run, 'Promise.all') === false, 'nothing is run in parallel');
ok(strpos($run, 'btn.disabled = true') !== false, 'the button disables while it runs');
ok(strpos($run, 'btn.disabled = false') !== false, '...and comes back afterwards');

echo "\n-- A TIMEOUT STOPS THE RUN. It must never advance it. --\n";
/*
 * THIS ONE TOOK THE SITE DOWN, so it is the assertion that matters most in
 * this file.
 *
 * record() moves to the next NFT. Calling it from ontimeout meant the
 * browser abandoned a request THE SERVER WAS STILL WORKING ON and
 * immediately started another: thirteen timeouts left thirteen requests
 * running at once, PHP-FPM ran out of workers, and the site answered 503.
 * The loop was serial only while the server kept up.
 *
 * Abandoning a request says nothing about whether it finished, so the only
 * safe reading is that work is still in flight -- halt, and say so.
 */
ok(strpos($run, 'xhr.ontimeout') !== false, 'a timeout is handled');
ok(preg_match('/ontimeout\s*=\s*function[^}]*halt\(/s', $run),
   'and it HALTS');
ok(!preg_match('/ontimeout\s*=\s*function[^}]*record\(/s', $run),
   '...it does not record-and-continue, which is what piled requests up');
ok(preg_match('/onerror\s*=\s*function[^}]*halt\(/s', $run),
   'a request that never arrived halts too');
ok(strpos($run, 'function halt(') !== false, 'halt exists');
ok(preg_match('/function halt\([^)]*\)\s*\{[^}]*stopped = true;/s', $run),
   'and it sets the stop flag rather than calling step()');
ok(!preg_match('/function halt\([^)]*\)\s*\{[^}]*step\(\);/s', $run),
   '...never step()');
ok(strpos($run, 'if (stopped) { finish(); return; }') !== false,
   'and step() refuses to run once stopped');

echo "\n-- the client is the LAST thing to give up --\n";
/* If the browser can time out before the server finishes, abandoning is
   possible at all. It must not be, in normal operation. */
preg_match('/xhr\.timeout = (\d+);/', $run, $ct);
$client_ms = $ct ? (int)$ct[1] : 0;
$ep2 = file_get_contents(__DIR__ . '/ajax/cache-nft-image.php');
preg_match('/set_time_limit\((\d+)\)/', $ep2, $sl);
$server_s = $sl ? (int)$sl[1] : 0;
preg_match('/^\s*(\d+)\s*\/\/ max_fetch_seconds/m', $ep2, $mf);
$fetch_s = $mf ? (int)$mf[1] : 0;
ok($client_ms > 0 && $server_s > 0, "both caps are readable (client {$client_ms}ms, server {$server_s}s)");
ok($client_ms > $server_s * 1000,
   "the browser waits longer than the server's cap ({$client_ms}ms > {$server_s}000ms)");
ok($fetch_s > 0 && $fetch_s < $server_s,
   "and the fetch budget sits inside it ({$fetch_s}s < {$server_s}s)");

echo "\n-- the server keeps a budget it can actually enforce --\n";
/* set_time_limit does not count time outside PHP, so neither curl nor
   Imagick was ever bounded by it. */
$icl = harness_strip_comments(file_get_contents(__DIR__ . '/lib/image-cache-lib.php'));
ok(strpos($icl, '$_fetch_started = microtime(true);') !== false,
   'the library times its own fetch');
ok(strpos($icl, 'microtime(true) - $_fetch_started) > $budget') !== false,
   'and checks the budget BEFORE starting Imagick, which set_time_limit cannot bound');
$ii = strpos($icl, '> $budget');
$ij = strpos($icl, 'new Imagick()', $ii);
ok($ii !== false && $ij !== false && $ii < $ij, 'the check comes first');
ok(strpos(substr($icl, $ii, $ij - $ii), 'file_put_contents') !== false,
   'and it still writes the bytes rather than giving up -- an unresized copy beats none');

echo "\n-- the server caps how much of this runs at once --\n";
/*
 * The per-IP rate limit never prevented an outage and could not: it counts
 * requests per minute, not requests in flight, and it is per address so it
 * cannot see the rest of the platform. Thirty slow requests in a minute is
 * inside its limit and is also every worker the account has.
 */
$ep3 = harness_strip_comments(file_get_contents(__DIR__ . '/ajax/cache-nft-image.php'));
ok(strpos($ep3, 'LOCK_EX | LOCK_NB') !== false, 'slots are taken with a NON-BLOCKING lock');
ok(strpos($ep3, "'status' => 'busy'") !== false, 'and a full house is refused as busy');
/* The refusal has to be GUARDED BY THE LOCK. "the busy string exists" stayed
   true with the condition replaced by false, which is the cap removed. */
ok(preg_match('/if \(!\$cc_held\) \{/', $ep3),
   'the refusal fires when no slot was taken');
ok(preg_match('/if \(!\$cc_held\) \{[^}]*busy/s', $ep3),
   '...and that is the branch the busy reply is in');
$bi = strpos($ep3, "'status' => 'busy'");
$bj = strpos($ep3, 'exit;', $bi);
ok($bj !== false && ($bj - $bi) < 400, 'the refusal exits immediately, freeing the worker');
/* There are two shutdown handlers in this file -- one is the fatal reporter.
   The slot's release has to be the one that closes over the lock. */
ok(preg_match('/register_shutdown_function\(function \(\) use \(\$cc_held\)/', $ep3),
   'the slot is released by a shutdown handler holding it');
ok(preg_match('/use \(\$cc_held\)[^}]*LOCK_UN/s', $ep3), '...which unlocks it');
/* flock is released by the kernel on exit, which a counter file would not be. */
ok(strpos($ep3, 'flock') !== false && strpos($ep3, 'file_put_contents(sys_get_temp_dir() . \'/nft-cache-slot') === false,
   'held as a lock rather than a counter, so a killed worker cannot strand a slot');
$ci = strpos($ep3, '$cc_slots = ');
ok($ci !== false, 'the cap is a named number');
preg_match('/\$cc_slots = (\d+)/', $ep3, $cs);
ok($cs && (int)$cs[1] >= 1 && (int)$cs[1] <= 6,
   'and a small one (' . ($cs ? $cs[1] : '?') . '), since each slot can hold a worker for ' . $server_s . 's');
/* It must be taken BEFORE the expensive work, or it caps nothing. */
ok(strpos($ep3, '$cc_slots') < strpos($ep3, 'cacheNFTImage('),
   'taken before any caching starts');

echo "\n-- and the client treats busy as back-pressure, not failure --\n";
ok(strpos($run, "d.status === 'busy'") !== false, 'busy is recognised');
ok(preg_match("/busy'[^}]*setTimeout\(step/s", $run), 'and waits, rather than recording a failure');
/* The ONCE is the point: a busy server retried forever is the pile-up again
   in slow motion. "retried[id] appears" stayed true with the guard removed. */
ok(strpos($run, "!retried[id]") !== false, 'the retry is guarded');
ok(preg_match("/!retried\[id\]\)/", $run),
   'so a back-off reply is retried once and once only');
ok(preg_match("/'ratelimited'\)\s*&&\s*!retried/", $run),
   'and the rate limit backs off the same way, rather than counting as a failure');
ok(strpos($run, 'retried[id] = true;') !== false, 'and the id is marked as having had its turn');
ok(!preg_match("/busy'[^}]*streak/s", $run), 'it does not count toward the three-strikes breaker');

echo "\n-- and it can always be called off --\n";
ok(strpos($src, 'id="mn-cache-stop"') !== false, 'there is a stop button');
ok(strpos($run, 'stopBtn.hidden = false;') !== false, 'shown while a run is going');
ok(strpos($run, 'stopped = true; stopBtn.hidden = true;') !== false, 'and it stops the run');
ok(strpos($run, 'streak >= 3') !== false,
   'three consecutive failures also stop it, rather than grinding through two dozen');

echo "\n-- every outcome the endpoint can return is reported --\n";
/* The endpoint's own statuses, from lib/image-cache-lib.php's contract. */
foreach (array('cached', 'exists', 'skipped', 'error') as $st) {
	ok(strpos($run, "'" . $st . "'") !== false, "  '$st' is handled");
}
ok(strpos($run, 'd.message') !== false, "a failure's reason is shown, not just that it failed");
ok(strpos($run, 'xhr.ontimeout') !== false, 'a timeout is reported');
ok(strpos($run, 'xhr.onerror') !== false, 'so is a request that never arrived');
ok(strpos($run, 'catch (e) {}') !== false || strpos($run, 'try { d = JSON.parse') !== false,
   'and a reply that is not JSON does not throw');
ok(strpos($run, 'img.src = url') !== false, 'a saved image is swapped in without a reload');

echo "\n-- the results modal is its own, not the announcement one --\n";
ok(strpos($src, 'id="mn-cache-veil"') !== false, 'it has its own veil');
ok(strpos($run, 'myModal') === false, 'and never touches #myModal');
ok(strpos($src, 'renderVisibility') !== false, 'the visibility prompt is still there, untouched');
$veilCss = '';
if (preg_match('/\.mn-cache-veil\{([^}]*)\}/', $src, $vm)) $veilCss = $vm[1];
preg_match('/z-index:\s*(\d+)/', $veilCss, $zm);
ok($zm && (int)$zm[1] > 200, 'it clears the navbar (z-index ' . ($zm ? $zm[1] : '?') . ')');

echo "\n-- the NFT panel --\n";
/*
 * A card used to go straight to a block explorer. The panel takes the click,
 * but the anchor and its href must survive: middle-click, "open in new tab"
 * and a visitor with no JavaScript all still have to land somewhere.
 */
ok(strpos($src, 'data-nft-open=') !== false, 'cards are marked as openable');
/* Read the whole opening tag rather than matching attribute values: the
   values are PHP echoes containing their own double quotes, so [^"]* stops
   inside one and the pattern never matches whatever the markup says. */
$ai = strpos($src, '<a class="nft-art"');
$aj = strpos($src, 'rel="noopener"', $ai);
$tag = ($ai !== false && $aj !== false) ? substr($src, $ai, $aj - $ai) : '';
ok($tag !== '', 'the card anchor is there to read');
ok(strpos($tag, 'data-nft-open=') !== false, 'it is marked as openable');
ok(strpos($tag, 'href="') !== false, 'and still carries a real href to the explorer');
ok(strpos($tag, 'nftExplorerUrl(') !== false, 'built by the chain-aware helper');
ok(strpos($src, 'nftExplorerUrl(') !== false, 'which is the chain-aware one, not a hardcoded pool.pm');
$pi = strpos($src, "document.addEventListener('click'");
$pj = strpos($src, '})();', $pi);
$panel = substr($src, $pi, $pj - $pi);
ok($panel !== '', 'the panel handler is there to read');
ok(strpos($panel, 'e.metaKey || e.ctrlKey || e.shiftKey || e.altKey') !== false,
   'a modified click is left alone, so open-in-new-tab still works');
ok(strpos($panel, 'e.button !== 0') !== false, 'and so is a middle click');
ok(strpos($panel, 'e.preventDefault()') !== false, 'a plain click opens the panel instead');
ok(strpos($panel, 'closest(') !== false, 'bound once by delegation, not per card');

echo "\n-- it asks the endpoint, which decides who may look --\n";
ok(strpos($panel, 'ajax/nft-dossier.php?nft_id=') !== false, 'the panel fetches the dossier');
$dos = file_get_contents(__DIR__ . '/ajax/nft-dossier.php');
$lib = file_get_contents(__DIR__ . '/lib/nft-dossier.php');
ok(strpos($dos, "\$_SESSION['userData']['user_id']") !== false, 'the endpoint knows who is asking');
/*
 * NOT "the word visibility appears" -- that stayed true with the gate
 * commented out. What matters is that the not-mine branch actually REFUSES:
 * a comparison against the public setting, and an exit behind it.
 */
$bi = strpos($dos, 'if (!$mine) {');
$bj = strpos($dos, "\n}", $bi);
$gate = ($bi !== false && $bj !== false) ? substr($dos, $bi, $bj - $bi) : '';
ok($gate !== '', 'the not-mine branch is there to read');
ok(preg_match('/\$vis\s*!=\s*2|\$vis\s*!==\s*2/', $gate),
   "it compares the owner's visibility against the public setting");
ok(strpos($gate, 'exit;') !== false, 'and exits rather than falling through');
ok(preg_match('/\$vis[^;]*\)\s*\{[^}]*exit;/s', $gate),
   'with the exit INSIDE the check, not merely nearby');
ok(strpos($gate, 'private') !== false, 'and says why');
ok(strpos($dos, 'SELECT visibility FROM users') !== false, 'read from the owner, not the caller');
ok(strpos($lib, 'visibility') === false,
   'while the library does NOT -- one place decides, so the two cannot disagree');
ok(strpos($lib, 'INSERT') === false && strpos($lib, 'UPDATE') === false
   && strpos($lib, 'DELETE') === false, 'and the library only reads');
/* Every surface the user asked to see. */
foreach (array('missions_nfts' => 'missions', 'gauntlets_nfts' => 'gauntlets',
               'diamond_skulls' => 'diamond skulls', 'soldiers' => 'realms') as $tbl => $what) {
	ok(strpos($lib, $tbl) !== false, "  it reads $what ($tbl)");
}
ok(strpos($lib, 'function _nftd_rows') !== false, 'through one guarded reader');
ok(strpos($lib, 'if (!$res) return array();') !== false,
   'which survives a table this deployment does not have');

echo "\n-- and it is the big view of the artwork --\n";
ok(strpos($src, '.nftd-art img{max-width:100%;max-height:58vh') !== false,
   'the art leads, bounded by the viewport so a tall piece does not push the rest off');
ok(strpos($panel, 'd.image') === false && strpos($src, 'esc(d.image)') !== false,
   'drawn from the resolved url the grid uses');
ok(strpos($src, "this.src=\\'/staking/icons/skull.png\\'") !== false,
   'with the same skull fallback as everywhere else');

echo "\n-- every file that calls a shared helper also loads it --\n";
/*
 * THIS ONE SHIPPED, AND IT BROKE THE NIGHTLY.
 *
 * lib/image-cache-lib.php has always called ipfs_gateways() and never
 * required the file that defines it. It survived because db.php requires
 * that file INSIDE ensureNFTImageCached(), so anything which happened to
 * call that first had the function by luck -- and the nightly pass
 * (image-cache.php) calls neither, so every NFT with an IPFS CID died on an
 * undefined function. The pass was not "missing some"; it was failing on
 * all of them bar the self-hosted-URL rows.
 *
 * A dependency satisfied by whoever happens to include you first is not
 * satisfied. The rule: a file that CALLS it must REQUIRE it.
 */
require_once __DIR__ . '/harness-strip.php';
$shared = array(
	'ipfs_gateways'  => 'lib/ipfs-gateways.php',
);
foreach ($shared as $fn => $home) {
	$callers = array();
	foreach (glob(__DIR__ . '/*.php') as $f) $callers[] = $f;
	foreach (glob(__DIR__ . '/lib/*.php') as $f) $callers[] = $f;
	foreach (glob(__DIR__ . '/ajax/*.php') as $f) $callers[] = $f;
	$checked = 0;
	foreach ($callers as $f) {
		$name = str_replace(__DIR__ . '/', '', $f);
		if (substr($name, -12) === '-harness.php') continue;   // harnesses assert about it
		if ($name === $home) continue;                          // the definition itself
		$code = harness_strip_comments(file_get_contents($f));
		if (strpos($code, $fn . '()') === false) continue;       // does not call it
		$checked++;
		ok(preg_match('~require(_once)?\s*.{0,40}' . preg_quote(basename($home), '~') . '~', $code) === 1,
		   "  $name calls $fn() and requires " . basename($home));
	}
	ok($checked > 0, "found $checked callers of $fn() to check");
}

echo "\n-- drilling into one collection --\n";
$db = harness_strip_comments(file_get_contents(__DIR__ . '/db.php'));

/* The filter has to reach the QUERY. Narrowing in PHP after the fact would
   page wrongly: the pager counts rows the query returned. */
ok(strpos($db, '$collection_id = 0) {') !== false
   || strpos($db, '$collection_id = 0){') !== false,
   'getNFTsData takes a collection, last and optional');
ok(substr_count($db, 'nfts.collection_id = " . $coll') === 2,
   'both queries narrow on it (' . substr_count($db, 'nfts.collection_id = " . $coll') . ')');
/* WHERE "" . " AND x" is a syntax error, not a filter. */
ok(substr_count($db, '$lead = ($user_filter !== ""') === 2,
   'and neither can emit a WHERE that opens with AND');
ok(strpos($src, 'getNFTsData($conn, $mn_filter, "", $mn_page, $mn_per, $mn_coll)') !== false,
   'the page lists with the folder it is standing in');
/*
 * AND COUNTS WITHOUT ASKING AGAIN. The count used to be a second query with
 * the same WHERE, which is a pager's way of finding out how many pages it
 * needs. mn_tree() already knows how many are in every collection, so a
 * disagreement between the two is no longer possible -- there is one of
 * them.
 */
ok(strpos($code, 'countNFTs(') === false,
   'and does not count with a second query -- the tree already said');
ok(strpos($src, '$mn_pages = (int)ceil($mn_total / $mn_per);') !== false,
   'the pager is sized from that same number');

echo "\n-- folders, not a pair of dropdowns --\n";
ok(strpos($src, "require_once __DIR__ . '/lib/my-nfts-lib.php';") !== false,
   'the page loads the folder library');
ok(strpos($src, 'mn_level($filterby,') !== false,
   'and asks it which level this request lands on');
/*
 * The two selects are gone and must stay gone -- not because a select is
 * bad, but because each one is now a screen. Leaving either behind means
 * two controls for one decision that can disagree about where you are.
 */
ok(strpos($code, 'filterNFTs(') === false,
   'the shared project select is not drawn here -- its form carries no view=all');
ok(strpos($src, 'class="mn-crumbs"') !== false, 'the trail is what replaced the pair');
/*
 * EXCEPT ON THE WALL, which is offered as the page the folders replaced and
 * has to actually be one. Both selects live inside that guard and nowhere
 * else, or the folder screens grow a second way to say where they are.
 */
$fl = strpos($src, "if (\$mn_flat && \$mn_tree):");
$fe = strpos($src, "<?php endif; ?>\n\n      <?php if (\$mn_user && \$mn_tree", $fl);
ok($fl !== false && $fe !== false, 'the filter bar is behind a guard on the flat view');
$bar = substr($src, $fl, $fe - $fl);
ok(strpos($bar, 'id="mn-proj-sel"') !== false && strpos($bar, 'id="mn-coll-sel"') !== false,
   'and carries both of the old controls');
ok(substr_count($src, 'id="mn-proj-sel"') === 1 && substr_count($src, 'id="mn-coll-sel"') === 1,
   'which exist nowhere else on the page');
/* Changing the project must not keep a collection belonging to one it is no
   longer in. The project form carrying no collection field is what makes
   that true, rather than something to remember. */
$pf = substr($bar, strpos($bar, 'id="mn-projform"'), strpos($bar, '</form>', strpos($bar, 'id="mn-projform"')) - strpos($bar, 'id="mn-projform"'));
ok(strpos($pf, 'name="collection"') === false,
   'and switching project clears the collection');
ok(substr_count($bar, 'name="view" value="all"') === 2,
   'both forms stay on the wall rather than landing back in the folders');

echo "\n-- every link is written in one place --\n";
/*
 * EVERY pagination link, not a count of the ones I happened to write.
 *
 * This asserted exactly two and passed, because two was all I had patched:
 * Prev and Next carried the collection and the NUMBERED page links did not,
 * so clicking "3" dropped you back to the whole project. A count encodes
 * the mistake it is supposed to catch. The property is that no link on this
 * page is assembled by hand at all.
 */
preg_match_all('/<a class="page-btn" href="<\?php echo ([^;]*);/', $src, $hrefs);
ok(count($hrefs[1]) >= 3, 'found the pagination links (' . count($hrefs[1]) . ')');
$bare = array_values(array_filter($hrefs[1], function ($e) { return strpos($e, 'mn_url(') === false; }));
ok(!$bare, 'every one of them comes from mn_url()'
   . ($bare ? ' -- these do not: ' . implode(', ', $bare) : ''));
ok(strpos($code, 'my-nfts.php?filterby=') === false,
   'and no link anywhere on the page is spelled out by hand');
ok(strpos($mnlib, "return 'my-nfts.php' . (\$q ? '?' . implode('&', \$q) : '');") !== false,
   'mn_url builds the query from parts, so a missing one is a missing part');

echo "\n-- the save-artwork run is bounded by the BATCH, not the page --\n";
/*
 * These were the same number for as long as a page was 27 NFTs. A folder
 * view draws a collection whole, so if the button is still bounded by what
 * is on screen it quietly becomes a 108-request run against an endpoint
 * whose rate limit is the only reason any of this is safe.
 */
preg_match('/\$mn_per\s*=\s*(\d+)/', $src, $mp);
preg_match('/\$mn_batch\s*=\s*(\d+)/', $src, $mb);
ok(!empty($mp[1]) && !empty($mb[1]), 'both numbers are readable (page ' . ($mp[1] ?? '?')
   . ', batch ' . ($mb[1] ?? '?') . ')');
ok((int)($mb[1] ?? 0) > 0 && (int)($mb[1] ?? 0) <= (int)($mp[1] ?? 0),
   'the batch is a cap on the page, not the other way round');
ok(strpos($src, '$mn_todo = array_slice($mn_uncached, 0, $mn_batch);') !== false,
   'one click takes that many and no more');
ok(strpos($src, "implode(',', \$mn_todo)") !== false,
   'and the button carries exactly that slice');
ok(strpos($src, 'count($mn_todo)') !== false, 'the number on it is what it will attempt');
ok(strpos($src, 'run it again for the rest') !== false,
   'and it says so when there are more than it will take');

echo "\n-- artwork that is not a picture --\n";
/*
 * REPORTED FROM THE PERPs MINT. Its pre-reveal artwork is a 13MB MP4, which
 * the gateways serve perfectly: filebase and pinata both answer 200 with
 * video/mp4. The holder saw "[ERROR] All gateways failed" and a broken
 * image, and concluded the platform could not reach IPFS.
 *
 * TWO SEPARATE FAULTS, one in the fetch and one in the panel.
 */
$cache = file_get_contents(__DIR__ . '/lib/image-cache-lib.php');

/* 1. THE RACE DISCARDED THE RESPONSE AND CALLED IT A FAILURE. It skipped
      video/audio/application mimes without recording that anything had
      answered, so every gateway "failed" and the [SKIP] branch further
      down -- which says exactly the right thing -- was unreachable for
      any CID that only exists on a gateway. */
ok(preg_match('/\$skipped\s*=\s*\$mime/', $cache) === 1,
   '_fetchRace() still throws away a non-image response without remembering it, so a video '
 . 'is reported as every gateway failing');
ok(preg_match("/'skipped'\s*=>\s*\\\$skipped/", $cache) === 1,
   'the race does not pass the skipped mime back, so the caller cannot tell the difference');
ok(preg_match('/!\$race\[.ok.\]\s*&&\s*!empty\(\$race\[.skipped.\]\)/', $cache) === 1,
   '_doCacheFetch() does not turn a raced skip into a skip, so it falls through to '
 . '"All gateways failed"');
/* The order matters: the skip test has to come BEFORE the generic failure. */
$iskip = strpos($cache, "!empty(\$race['skipped'])");
$ifail = strpos($cache, 'All gateways failed for');
ok($iskip !== false && $ifail !== false && $iskip < $ifail,
   'the generic failure is checked first, so the skip can never be reached');

/* 2. THE PANEL HAD NOWHERE TO GO. An <img> cannot show an MP4 and the
      browser is the only thing that knows -- an IPFS URL carries no
      extension to guess from. */
ok(strpos($src, 'function nftdArt(') !== false,
   'there is no artwork fallback chain at all');
$art = '';
if (preg_match('/function nftdArt\(.*?\n  \}/s', $src, $am)) $art = $am[0];
ok($art !== '', 'nftdArt() could not be read out of my-nfts.php');
ok(strpos($art, "createElement('video')") !== false,
   'the panel never tries a video, so every video NFT is a broken image');
ok(strpos($art, 'icons/skull.png') !== false,
   'and nothing catches the case where it is neither, so a broken video shows a broken glyph');
ok(strpos($art, 'v.muted = true') !== false && strpos($art, 'v.loop = true') !== false,
   'the artwork video is not muted and looping -- a tile that plays sound once is not artwork');
ok(strpos($art, 'img.complete && img.naturalWidth === 0') !== false,
   'an image that was ALREADY broken in cache fires no error event, so the fallback never '
 . 'runs for the second look at the same NFT');

/* 3. AND THE REFRESH BUTTON MUST NOT UNDO IT. Its first version set
      img.onerror = null before swapping the src, which left a failing
      refresh showing a broken glyph with no fallback at all. */
ok(!preg_match('/img\.onerror = null;\s*img\.src = j\.image/', $src),
   'the refresh clears onerror before swapping the artwork, which disables the fallback it '
 . 'was just given');
ok(preg_match('/nftdArt\(j\.image/', $src) === 1,
   'the refresh does not re-wire the fallback after swapping, so a refreshed video shows '
 . 'nothing');

/* 4. THE ZOOM HAS TO OPEN IT TOO. A selector that only knew <img> meant
      the one kind of artwork people most want full screen was the one
      kind that would not open. */
ok(strpos($src, ".nftd-art img, .nftd-art video") !== false,
   'clicking a video artwork does not open it full screen');
ok(preg_match('/zv\.pause\(\);\s*zv\.removeAttribute\(.src.\)/', $src) === 1,
   'the zoomed video keeps its decoded frames after closing, which is the same memory leak '
 . 'the still image drops its src to avoid');

echo "\ndownloaded art is never thrown away\n";
/*
 * REPORTED FROM THE SAVE ARTWORK SCREEN: "0 of 1 saved", with
 * `Imagick failed ... time limit exceeded @ GetImagePixelCache`. That is
 * ImageMagick's own RESOURCETYPE_TIME, set to whatever is left of the
 * web budget after the gateway race -- so a slow gateway leaves the
 * resize five seconds and the resize loses. The BYTES WERE FINE. They
 * were in $body, and the catch returned an error and dropped them.
 *
 * The same trade is already made further up the function for a payload
 * over 8MB: an unresized copy is on disk, loads locally, and is the
 * original art rather than nothing. A failed resize is that situation
 * arrived at differently.
 *
 * It matters more than it did: uncached art is served from a gateway at
 * full size, and full-size art in a 64px box is what takes iPhones off
 * the Barracks page. nft_thumb() can only shrink a picture we hold.
 */
/* COMMENT-STRIPPED, and not for tidiness: the note explaining this fix is
   longer than the code it explains, so a fixed window from the catch
   keyword fell short of the lines being checked and two of these failed
   against a correct file. */
require_once __DIR__ . '/harness-strip.php';
$icl = harness_strip_comments((string) @file_get_contents(__DIR__ . '/lib/image-cache-lib.php'));
ok($icl !== '', 'lib/image-cache-lib.php could not be read');
$catchAt = strpos($icl, '} catch (Exception $e) {');
$catch   = $catchAt === false ? '' : substr($icl, $catchAt, 900);
ok($catch !== '', 'the Imagick catch block could not be found');
ok(strpos($catch, 'file_put_contents($filepath, $body)') !== false,
   'a failed resize throws the downloaded art away again. The bytes are already in memory and '
 . 'writing them unresized is the trade this file already makes for an oversized payload');
$writeAt = strpos($catch, 'file_put_contents($filepath, $body)');
$errAt   = strpos($catch, "'status' => 'error'");
ok($writeAt !== false && $errAt !== false && $writeAt < $errAt,
   'the error is returned before the art is written, so the write can never happen');
ok(strpos($catch, "'status' => 'cached'") !== false,
   'the salvaged copy is not reported as cached, so the caller keeps treating it as a failure '
 . 'and the picture is fetched from the gateway again next time');
ok(stripos($catch, 'unresized') !== false,
   'the message does not say the copy is unresized, which is the one thing that distinguishes '
 . 'it from a clean save when somebody reads the log');
/* And the thumbnailer is what makes an unresized copy harmless. */
ok(strpos($icl, 'nft-thumb.php') !== false,
   'nothing makes a thumb when art is cached, so an unresized original is served at full size '
 . 'into a 64px box -- which is the fault this is all downstream of');

echo "\n" . ($fails ? "$fails FAILED\n" : "all passed\n");
exit($fails ? 1 : 0);
