<?php
/**
 * lib/verify-admin-lib.php -- re-verify one player's wallets, on demand,
 * and say what happened.
 *
 * WHY THIS EXISTS. A player spent a day with no fighters and an NFT
 * count stuck at 17 of 26, and the only thing anybody could tell him was
 * "press Refresh and wait". Nothing on this side could see whether his
 * wallets had been read at all, run the verification for him, or say
 * afterwards whether it had worked. The answer came from guessing about
 * the nightly pass.
 *
 * The cause is fixed (verifyNFTs() no longer ends the process on one
 * unreadable wallet, so nobody is stranded by somebody else's timeout)
 * but the blind spot is its own problem: when a player says their NFTs
 * are missing, the founder needs to look, act and report back in one
 * screen.
 *
 * CARDANO ONLY, AND THE PAGE SAYS SO. verifyNFTs() is the Cardano
 * verifier; XRPL and Solana have their own siblings with their own
 * signatures. Cardano is where the policies, the Diamond Skulls and
 * every reported fault are, so this does that one properly rather than
 * three badly.
 *
 * IT CANNOT LEAVE SOMEBODY WORSE OFF. The run clears the player's rows
 * before rebuilding them, exactly as the nightly pass does, so a crash
 * or a timeout halfway would empty an account. The held ids are
 * snapshotted first and a shutdown handler puts them back if the rebuild
 * does not finish -- the same guard wallet-ajax.php uses on the player's
 * own Refresh button, for the same reason.
 */

if (!defined('VA_CARDANO')) define('VA_CARDANO', 1);
if (!defined('VA_POLYGON'))   define('VA_POLYGON',   4);
if (!defined('VA_ROBINHOOD')) define('VA_ROBINHOOD', 5);

/**
 * THE CHAINS A PLAYER CAN HOLD SOMETHING ON, and how to re-verify each.
 *
 * REPORTED: "pigman has 38 nfts and it's showing 26... the verify player
 * thing on admin is saying nothing is different according to the chain."
 * Then: "his nfts are on robinhood chain, not cardano."
 *
 * Which is the whole bug. This tool only ever ran the Cardano verifier,
 * so for a player whose NFTs are somewhere else it faithfully re-read a
 * chain they hold nothing on, found it unchanged, and reported "nothing
 * is different" -- a true answer to a question nobody asked. The page
 * now runs every chain the player actually has a wallet on.
 *
 * `run` is null for Cardano because its runner needs the address list
 * and the failure array; the EVM ones are self-contained per-user passes
 * that already exist.
 */
function va_chains() {
	return array(
		VA_CARDANO   => array('label' => 'Cardano',        'run' => null),
		VA_POLYGON   => array('label' => 'Polygon',        'run' => 'poly_verify_user'),
		VA_ROBINHOOD => array('label' => 'Robinhood Chain','run' => 'rh_verify_user'),
	);
}

/**
 * Put unowned NFTs on one chain back to one player.
 *
 * FOR A WIPE THAT ALREADY HAPPENED, where the snapshot is long gone --
 * the rows still exist, they are simply at user_id = 0. It is a judgement
 * call and it is the admin's: if nobody else has been cleared on this
 * chain recently then every unowned row on it is this player's, and if
 * somebody has, it is not. So this COUNTS FIRST and only assigns when
 * told to, rather than quietly doing it.
 *
 * $apply = false answers "how many would this move?".
 */
function va_restore_unowned($conn, $user_id, $chain, $apply = false) {
	$user_id = (int) $user_id;
	$chain   = (int) $chain;
	if ($user_id <= 0 || !($conn instanceof mysqli)) return 0;
	$r = @$conn->query("SELECT COUNT(*) AS n FROM nfts
	                     WHERE user_id = 0 AND blockchain_id = $chain");
	if (!($r instanceof mysqli_result)) return 0;
	$row = $r->fetch_assoc();
	$n = (int) $row['n'];
	if ($apply && $n > 0) {
		@$conn->query("UPDATE nfts SET user_id = $user_id
		                WHERE user_id = 0 AND blockchain_id = $chain");
		error_log('admin verify: restored ' . $n . ' unowned NFT(s) on chain ' . $chain
		        . ' to user ' . $user_id);
	}
	return $n;
}

/** The EVM chains, which all share one keypair. */
function va_evm_chains() {
	if (function_exists('evm_chains')) return evm_chains();
	return array(VA_POLYGON, VA_ROBINHOOD);
}

/**
 * The chains this player could be holding on.
 *
 * AN EVM ADDRESS IS AN EVM ADDRESS, and missing that is what made the
 * first version of this useless for the player it was built for.
 * Reported with a screenshot: pigman's row list showed Cardano and
 * Polygon and no Robinhood at all -- because his EVM wallet was linked
 * under Polygon's blockchain_id while his Robinhood holdings are stamped
 * with Robinhood's. So the one chain his NFTs are actually on had no
 * button, on the page built to run exactly that pass.
 *
 * rh_verify_user() has always known this -- it reads wallets from every
 * EVM chain, with the note "nobody reconnects a wallet they have already
 * connected" -- and this now agrees with it. One EVM wallet offers every
 * EVM chain; Cardano is still matched exactly, because a Cardano stake
 * address is not an EVM address.
 */
function va_player_chains($conn, $user_id) {
	$out = array();
	if (!($conn instanceof mysqli)) return $out;
	$ids = implode(',', array_map('intval', array_keys(va_chains())));
	$res = @$conn->query("SELECT DISTINCT blockchain_id FROM wallets
	                       WHERE user_id = " . (int) $user_id . "
	                         AND blockchain_id IN ($ids) AND stake_address != ''");
	if (!($res instanceof mysqli_result)) return $out;
	$have = array();
	while ($row = $res->fetch_assoc()) $have[] = (int) $row['blockchain_id'];

	$evm = va_evm_chains();
	$anyEvm = (bool) array_intersect($have, $evm);
	foreach (array_keys(va_chains()) as $chain) {
		if (in_array($chain, $have, true)) { $out[] = $chain; continue; }
		if ($anyEvm && in_array($chain, $evm, true)) $out[] = $chain;
	}
	sort($out);
	return $out;
}

/** Find a player by username, discord id, or numeric user id. */
function va_find_user($conn, $needle) {
	if (!($conn instanceof mysqli)) return null;
	$needle = trim((string) $needle);
	if ($needle === '') return null;
	$esc = $conn->real_escape_string($needle);
	$sql = "SELECT id, username, discord_id FROM users
	         WHERE username = '$esc' OR discord_id = '$esc'"
	     . (ctype_digit($needle) ? " OR id = " . (int) $needle : '')
	     . " LIMIT 1";
	$res = @$conn->query($sql);
	if (!($res instanceof mysqli_result) || !$res->num_rows) return null;
	return $res->fetch_assoc();
}

/** That player's stake addresses on one chain. */
function va_wallets($conn, $user_id, $chain = VA_CARDANO) {
	$out = array();
	if (!($conn instanceof mysqli)) return $out;
	/*
	 * FOR AN EVM CHAIN, ANY EVM WALLET COUNTS -- the same keypair holds
	 * on all of them, and asking only for rows stamped with this one
	 * chain reports a player as having no wallet on the very chain their
	 * NFTs are on. See va_player_chains().
	 */
	$chain = (int) $chain;
	$evm   = array_map('intval', va_evm_chains());
	$where = in_array($chain, $evm, true)
	       ? 'blockchain_id IN (' . implode(',', $evm) . ')'
	       : 'blockchain_id = ' . $chain;
	$res = @$conn->query("SELECT DISTINCT stake_address FROM wallets
	                       WHERE user_id = " . (int) $user_id . "
	                         AND $where
	                         AND stake_address != ''");
	if (!($res instanceof mysqli_result)) return $out;
	while ($row = $res->fetch_assoc()) $out[] = $row['stake_address'];
	return $out;
}

/** The NFT row ids that player owns on one chain, right now. */
function va_owned_ids($conn, $user_id, $chain = VA_CARDANO) {
	$out = array();
	if (!($conn instanceof mysqli)) return $out;
	$res = @$conn->query("SELECT id FROM nfts
	                       WHERE user_id = " . (int) $user_id . "
	                         AND blockchain_id = " . (int) $chain);
	if (!($res instanceof mysqli_result)) return $out;
	while ($row = $res->fetch_assoc()) $out[] = (int) $row['id'];
	return $out;
}

/**
 * WHO LOOKS STRANDED: a connected wallet on this chain and nothing owned
 * on it.
 *
 * This is the list that would have found the reported fault without
 * anybody having to complain. It is not proof -- somebody can genuinely
 * have sold up, and a pass running right now empties everyone for a few
 * minutes, which is why the page shows the verify-window state beside
 * it.
 */
function va_stranded($conn, $chain = VA_CARDANO, $limit = 50) {
	$out = array();
	if (!($conn instanceof mysqli)) return $out;
	$limit = max(1, min(200, (int) $limit));
	/*
	 * NOT EXISTS, NOT A LEFT JOIN AND A HAVING.
	 *
	 * REPORTED: "the admin menu loads on verify player, the content just
	 * doesn't load on mobile. It loads on browser but takes a bit to
	 * render." The menu comes out because this runs AFTER the header is
	 * flushed -- so the stall was always going to look like a page that
	 * half-arrives.
	 *
	 * The old shape LEFT JOINed the whole of `nfts` to the whole of
	 * `users`, grouped every row and only then threw away everybody who
	 * owns something. The LIMIT bought nothing: the aggregate has to be
	 * finished before there is anything to take fifty of.
	 *
	 * NOT EXISTS short-circuits on the first NFT a player owns, on the
	 * user_id index, and the set it walks is only people who have
	 * connected a wallet on this chain rather than everybody who has ever
	 * signed up.
	 */
	$res = @$conn->query("SELECT u.id, u.username, COUNT(DISTINCT w.id) AS wallets
	                        FROM users u
	                        INNER JOIN wallets w
	                           ON w.user_id = u.id
	                          AND w.blockchain_id = " . (int) $chain . "
	                          AND w.stake_address != ''
	                       WHERE NOT EXISTS (
	                             SELECT 1 FROM nfts n
	                              WHERE n.user_id = u.id
	                                AND n.blockchain_id = " . (int) $chain . "
	                              LIMIT 1)
	                       GROUP BY u.id, u.username
	                       ORDER BY wallets DESC, u.username ASC
	                       LIMIT $limit");
	if (!($res instanceof mysqli_result)) return $out;
	while ($row = $res->fetch_assoc()) {
		$out[] = array(
			'id'       => (int) $row['id'],
			'username' => (string) $row['username'],
			'wallets'  => (int) $row['wallets'],
		);
	}
	return $out;
}

/**
 * Re-verify one player's Cardano wallets. Returns a report, never throws.
 *
 * $run is injected so the harness can drive every outcome -- a wallet
 * that fails, a run that gains rows, one that loses them -- without
 * Koios, a session or a database.
 */
function va_run_user($conn, $user_id, $run = null, $chain = VA_CARDANO) {
	$user_id = (int) $user_id;
	$chain   = (int) $chain;
	$chains  = va_chains();
	$label   = isset($chains[$chain]) ? $chains[$chain]['label'] : ('chain ' . $chain);
	$rep = array(
		'ok' => false, 'why' => '', 'user_id' => $user_id,
		'chain' => $chain, 'label' => $label,
		'wallets' => 0, 'before' => 0, 'after' => 0,
		'gained' => 0, 'lost' => 0, 'failed' => array(), 'seconds' => 0,
	);
	if ($user_id <= 0) { $rep['why'] = 'No player.'; return $rep; }

	$addresses = va_wallets($conn, $user_id, $chain);
	$rep['wallets'] = count($addresses);
	if (!$addresses) {
		$rep['why'] = 'That player has no ' . $label . ' wallet connected, so there is '
		            . 'nothing to verify there.';
		return $rep;
	}

	$held = va_owned_ids($conn, $user_id, $chain);
	$rep['before'] = count($held);

	/*
	 * THE SAME SAFETY NET THE PLAYER'S OWN REFRESH HAS. Clearing comes
	 * first, so anything that stops the rebuild -- a timeout, a fatal --
	 * would leave the account empty. This puts yesterday's answer back if
	 * the rebuild does not finish, and only ever un-does OUR clear: it
	 * touches rows that are still at 0.
	 */
	$done = false;
	if ($conn instanceof mysqli && $held) {
		register_shutdown_function(function () use ($conn, $user_id, $held, &$done) {
			if ($done) return;
			@$conn->query("UPDATE nfts SET user_id = $user_id WHERE user_id = 0 AND id IN ("
			            . implode(',', $held) . ")");
			error_log('admin verify: rebuild did not finish for user ' . $user_id
			        . '; restored ' . count($held) . ' NFT(s).');
		});
	}

	$started = microtime(true);
	$failed  = array();
	if ($run === null) {
		/*
		 * EACH CHAIN RE-VERIFIES ITSELF. Cardano's runner is written out
		 * here because verifyNFTs() needs the address list and somewhere
		 * to report failed addresses; the EVM chains already have a
		 * self-contained per-user pass, and calling theirs rather than
		 * re-implementing it is what stops this drifting from what the
		 * player's own Refresh does.
		 */
		if ($chain === VA_CARDANO) {
			$run = function ($conn, $addresses, &$failed) use ($user_id) {
				require_once dirname(__DIR__) . '/lib/verify-window.php';
				skl_verify_window_open();
				removeUser($conn, $user_id, VA_CARDANO);
				verifyNFTs($conn, $addresses, getPolicies($conn), getNFTAssetIDs($conn),
				           array(), 0, $failed);
				skl_verify_window_close();
			};
		} else if (isset($chains[$chain]['run']) && $chains[$chain]['run']) {
			$fn = $chains[$chain]['run'];
			$run = function ($conn, $addresses, &$failed) use ($user_id, $fn, &$rep) {
				$base = dirname(__DIR__);
				if (is_file($base . '/verify-polygon.php'))   require_once $base . '/verify-polygon.php';
				if (is_file($base . '/verify-robinhood.php')) require_once $base . '/verify-robinhood.php';
				if (!function_exists($fn)) { $failed[] = $fn . '() is not available'; return; }
				/* These open and close the verify window themselves, and
				   clear only this player's rows -- see their own notes. */
				$out = $fn($conn, $user_id, 90);
				if (is_array($out) && empty($out['ok'])) {
					$failed[] = isset($out['message']) && $out['message'] !== ''
					          ? $out['message'] : 'the chain could not be read just now';
				}
			};
		} else {
			$rep['why'] = 'There is no verifier for ' . $label . '.';
			return $rep;
		}
	}
	try {
		$run($conn, $addresses, $failed);
	} catch (Throwable $e) {
		$rep['why'] = 'The run stopped: ' . $e->getMessage();
		error_log('admin verify: ' . $e->getMessage());
		return $rep;      /* the shutdown handler restores what was held */
	}
	$done = true;

	$now = va_owned_ids($conn, $user_id, $chain);

	/*
	 * A REBUILD THAT CAME BACK WITH NOTHING IS A BAD READ, NOT A SALE.
	 *
	 * This cost a real player 26 NFTs before it existed. The Robinhood
	 * pass read his wallet, returned zero, reported no failure, and the
	 * clear stood -- and the report said, in words, "if they have not
	 * sold, that is a bad read rather than a change". It said the right
	 * thing and did nothing about it.
	 *
	 * Going from SOMETHING to EXACTLY NOTHING on a manual single-player
	 * refresh is overwhelmingly a chain that could not be read properly
	 * rather than somebody who sold their entire collection in the last
	 * few minutes. Losing some is a normal outcome and is left alone;
	 * losing all of it is refused and put straight back.
	 *
	 * The snapshot is already in hand -- it is the same one the shutdown
	 * handler above would have used -- so this costs one UPDATE and only
	 * ever touches rows this run itself zeroed.
	 */
	$restored = 0;
	if ($held && !$now) {
		$ids = implode(',', array_map('intval', $held));
		@$conn->query("UPDATE nfts SET user_id = $user_id
		                WHERE user_id = 0 AND id IN ($ids)");
		$restored = count($held);
		$now = va_owned_ids($conn, $user_id, $chain);
		error_log('admin verify: ' . $label . ' rebuild for user ' . $user_id
		        . ' returned nothing against ' . $restored . ' held; restored.');
	}

	$rep['seconds']  = round(microtime(true) - $started, 1);
	$rep['after']    = count($now);
	$rep['gained']   = count(array_diff($now, $held));
	$rep['lost']     = count(array_diff($held, $now));
	$rep['restored'] = $restored;
	$rep['failed']   = is_array($failed) ? array_values(array_unique($failed)) : array();
	if ($restored) {
		$rep['failed'][] = 'the chain returned nothing at all, so the ' . $restored
		                 . ' NFTs they held were put back rather than taken away';
	}
	$rep['ok']       = true;
	return $rep;
}

/**
 * The report in words, because the numbers alone do not say whether to
 * worry. Four outcomes and they mean different things: new NFTs found,
 * nothing changed, rows lost (a genuine sale, or a bad read), and a
 * wallet that could not be read at all.
 */
function va_says($rep) {
	if (!$rep['ok']) return $rep['why'] !== '' ? $rep['why'] : 'The run did not complete.';
	$bits = array();
	$bits[] = 'Read ' . $rep['wallets'] . ' wallet' . ($rep['wallets'] === 1 ? '' : 's')
	        . ' in ' . $rep['seconds'] . 's.';
	if ($rep['failed']) {
		$bits[] = count($rep['failed']) . ' of them could not be read, so that part of their '
		        . 'collection keeps whatever the last good pass gave it. Try again in a few '
		        . 'minutes before concluding anything.';
	}
	if ($rep['gained'] > 0 && $rep['lost'] === 0) {
		$bits[] = 'Found ' . $rep['gained'] . ' NFT' . ($rep['gained'] === 1 ? '' : 's')
		        . ' they did not have before. Now holding ' . $rep['after'] . '.';
	} elseif ($rep['lost'] > 0 && $rep['gained'] === 0) {
		$bits[] = 'They no longer hold ' . $rep['lost'] . ' NFT' . ($rep['lost'] === 1 ? '' : 's')
		        . ' they had before, and nothing new came back. If they have not sold, that is '
		        . 'a bad read rather than a change.';
	} elseif ($rep['gained'] > 0 || $rep['lost'] > 0) {
		$bits[] = $rep['gained'] . ' found, ' . $rep['lost'] . ' gone. Now holding '
		        . $rep['after'] . ', from ' . $rep['before'] . '.';
	} else {
		$bits[] = 'Nothing changed: still ' . $rep['after'] . '. The chain agrees with what we '
		        . 'already had.';
	}
	return implode(' ', $bits);
}
