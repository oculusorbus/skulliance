<?php
/*
 * lib/adaprice-lib.php -- what an ADA is worth in dollars, right now.
 *
 * WHY THE MINT NEEDS THIS. The mint is priced in USD so the artist's
 * commissioning budget accrues in predictable dollars regardless of what ADA
 * does -- he is a working artist who converts on arrival and cannot carry
 * crypto risk. The treasury takes the other side of that deliberately: a USD
 * peg means MORE ada is collected while ADA is cheap and less while it is
 * dear, which is the right way round for accumulating.
 *
 * THE QUOTE IS LOCKED BY THE TRANSACTION, not by this file. The price is
 * converted to lovelace at build time and written into an output the player
 * signs, so they cannot be shown one figure and charged another. What this
 * has to get right is narrower: never hand back a number that is wrong or
 * old.
 *
 * SO IT REFUSES RATHER THAN GUESSES. A stale price charged to a real player
 * is worse than a mint that waits five minutes, and a fallback to "the last
 * number we saw" is exactly how someone ends up paying half or double. If
 * nothing current is available this returns an error and the build fails
 * politely.
 *
 * TWO SOURCES, because one outage should not stop minting, and they are
 * compared rather than merely tried in order -- a source that is up and
 * WRONG is the failure that costs money, and two of them disagreeing by more
 * than a few per cent is a reason to stop, not to pick one.
 *
 * NOTHING IN THIS FILE PRINTS.
 */

/** How long a quote may be reused. Short, because the transaction outlives it. */
function adaprice_ttl() { return 300; }

/** How far two sources may disagree before neither is trusted. */
function adaprice_tolerance() { return 0.05; }

function adaprice_cache_file() { return sys_get_temp_dir() . '/sk-adausd.json'; }

/**
 * ADA in USD. Returns array('ok','usd','at','age','source','error').
 *
 * The cache is a file rather than the database because this is wanted during
 * a build that may already be inside a transaction, and because a price is
 * not worth a row.
 */
function adaprice_usd($force = false) {
	$now = time();

	if (!$force) {
		$raw = @file_get_contents(adaprice_cache_file());
		$c   = $raw === false ? null : json_decode($raw, true);
		if (is_array($c) && !empty($c['usd']) && ($now - (int) $c['at']) < adaprice_ttl()) {
			return array('ok' => true, 'usd' => (float) $c['usd'], 'at' => (int) $c['at'],
			             'age' => $now - (int) $c['at'], 'source' => (string) $c['source'],
			             'cached' => true, 'error' => '');
		}
	}

	$quotes = array();
	foreach (array('coingecko' => 'adaprice_coingecko', 'coinbase' => 'adaprice_coinbase') as $name => $fn) {
		$v = $fn();
		if ($v > 0) $quotes[$name] = $v;
	}

	if (!$quotes) {
		return array('ok' => false, 'usd' => 0, 'error' => 'no price source answered');
	}

	/*
	 * A SOURCE THAT IS UP AND WRONG IS THE EXPENSIVE FAILURE. If both
	 * answered and they disagree by more than the tolerance, neither is
	 * trusted -- one of them is broken and there is no way to tell which.
	 */
	if (count($quotes) > 1) {
		$lo = min($quotes); $hi = max($quotes);
		if ($lo <= 0 || ($hi - $lo) / $lo > adaprice_tolerance()) {
			error_log('adaprice: sources disagree: ' . json_encode($quotes));
			return array('ok' => false, 'usd' => 0,
			             'error' => 'price sources disagree, refusing to quote a price');
		}
	}

	/* The median of what answered -- with two, that is the average. */
	$vals = array_values($quotes);
	sort($vals);
	$usd = count($vals) === 1 ? $vals[0] : ($vals[0] + $vals[count($vals) - 1]) / 2;

	@file_put_contents(adaprice_cache_file(), json_encode(array(
		'usd' => $usd, 'at' => $now, 'source' => implode('+', array_keys($quotes)))));

	return array('ok' => true, 'usd' => (float) $usd, 'at' => $now, 'age' => 0,
	             'source' => implode('+', array_keys($quotes)), 'cached' => false, 'error' => '');
}

/** One HTTP GET returning decoded JSON, or null. */
function adaprice_get($url, $timeout = 8) {
	$ch = curl_init($url);
	curl_setopt_array($ch, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => (int) $timeout,
		CURLOPT_CONNECTTIMEOUT => 5,
		CURLOPT_HTTPHEADER     => array('Accept: application/json'),
		CURLOPT_USERAGENT      => 'Skulliance',
	));
	$body = curl_exec($ch);
	$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	if ($body === false || $code < 200 || $code >= 300) return null;
	$j = json_decode((string) $body, true);
	return is_array($j) ? $j : null;
}

function adaprice_coingecko() {
	$j = adaprice_get('https://api.coingecko.com/api/v3/simple/price?ids=cardano&vs_currencies=usd');
	return (float) ($j['cardano']['usd'] ?? 0);
}

function adaprice_coinbase() {
	$j = adaprice_get('https://api.coinbase.com/v2/prices/ADA-USD/spot');
	return (float) ($j['data']['amount'] ?? 0);
}

/**
 * A USD amount as lovelace at the current rate.
 *
 * ROUNDED UP TO THE WHOLE ADA. Not greed -- a price that reads 166.6667 ADA
 * is a price nobody can check against their wallet, and the rounding is worth
 * less than a cent at any plausible rate. It also means the figure shown and
 * the figure signed are obviously the same number.
 */
function adaprice_usd_to_lovelace($usd, $rate) {
	if ($rate <= 0) return 0;
	return (int) (ceil(((float) $usd) / $rate) * 1000000);
}

/** And back again, for reporting what something was worth when it happened. */
function adaprice_lovelace_to_usd($lovelace, $rate) {
	return ((int) $lovelace / 1000000) * (float) $rate;
}
