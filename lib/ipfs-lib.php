<?php
/*
 * lib/ipfs-lib.php -- pinning a Fighter's picture.
 *
 * WHY THIS IS A SEAM AND NOT A PROVIDER. The mint pipeline needs one
 * thing from IPFS: hand it a PNG, get back a CID that will still
 * resolve in five years. Which company does that is a billing decision
 * and not an architectural one, and it was still open when this was
 * written -- so this file defines the shape and ships two providers,
 * and picking one is a credentials file rather than a rewrite.
 *
 * A CID IS FOREVER IN A WAY THE PROVIDER IS NOT. The token's metadata
 * says ipfs://<cid> and that string is immutable once minted. If the
 * pinning service disappears, the CID is still correct -- content
 * addressing means anyone holding the bytes can serve them, including
 * us. So the thing that actually matters is KEEPING THE BYTES, not
 * keeping the account: dhc/mint/images/ holds every file we ever
 * pinned, named by CID, and that directory is the real backup. A
 * provider is a convenience; the directory is the insurance.
 *
 * VERIFY, DO NOT TRUST. Every pin is read back through a public
 * gateway before the CID is accepted, because a provider that accepted
 * the upload and silently stored nothing produces a token pointing at
 * a void, and we would not find out until a buyer did.
 *
 * NOTHING IN THIS FILE PRINTS.
 */

/*
 * TWO FILES, ONE JOB EACH, which is how the rest of credentials/ is
 * arranged -- koios, deploy and anvil each have their own.
 *
 *   credentials/ipfs_credentials.php   WHICH provider is in use
 *       $ipfs_provider = 'pinata';     // or 'nftstorage', or '' for none
 *
 *   credentials/pinata_credentials.php  Pinata's own secrets
 *       $pinata_jwt        = '...';     // the only one this code sends
 *       $pinata_api_key    = '...';     // the older auth pair -- see below
 *       $pinata_api_secret = '...';
 *
 * ONLY THE JWT IS USED. Pinata issues three values with a key and they
 * are not three parts of one credential: the api key and secret are the
 * OLDER way to authenticate the same endpoints, an alternative to the
 * JWT rather than an addition to it. They are read here so the file can
 * hold everything Pinata handed over, and then not sent.
 *
 * Nothing has a default provider on purpose. An unconfigured pipeline
 * must refuse to mint, not quietly pick one.
 */
function ipfs_config() {
	static $c = null;
	if ($c === null) {
		$c = array('provider' => '', 'pinata_jwt' => '', 'nftstorage_key' => '',
		           'pinata_gateway' => '');
		$dir = dirname(__DIR__) . '/credentials/';

		if (is_file($dir . 'ipfs_credentials.php')) {
			$ipfs_provider = ''; $ipfs_pinata_jwt = ''; $ipfs_nftstorage_key = '';
			include $dir . 'ipfs_credentials.php';
			$c['provider']       = (string) $ipfs_provider;
			$c['pinata_jwt']     = (string) $ipfs_pinata_jwt;
			$c['nftstorage_key'] = (string) $ipfs_nftstorage_key;
		}

		/* Pinata's own file wins where both define a JWT, so moving the
		   secret out of the shared file is enough on its own. */
		if (is_file($dir . 'pinata_credentials.php')) {
			$pinata_jwt = ''; $pinata_api_key = ''; $pinata_api_secret = '';
			$pinata_gateway = '';
			include $dir . 'pinata_credentials.php';
			if ((string) $pinata_jwt !== '')     $c['pinata_jwt'] = (string) $pinata_jwt;
			if ((string) $pinata_gateway !== '') $c['pinata_gateway'] = rtrim((string) $pinata_gateway, '/');
		}

		/*
		 * A PROVIDER'S CREDENTIALS FILE, WITH A LIVE KEY IN IT, IS THE
		 * CHOICE. Splitting the secrets into per-provider files made it
		 * possible to upload pinata_credentials.php and still be told
		 * "no provider configured", because $ipfs_provider lived in the
		 * other file -- a trap of my own making, found by doing exactly
		 * that.
		 *
		 * This is not the implicit default the header warns against. That
		 * warning is about picking a provider when NOTHING is configured;
		 * this fires only when exactly one provider has a usable key, so
		 * there is nothing to guess between. Two sets of credentials and
		 * no explicit choice still refuses.
		 */
		if ($c['provider'] === '') {
			$have = array();
			if ($c['pinata_jwt'] !== '')     $have[] = 'pinata';
			if ($c['nftstorage_key'] !== '') $have[] = 'nftstorage';
			if (count($have) === 1) $c['provider'] = $have[0];
		}
	}
	return $c;
}

/** Why pinning is not ready, in a sentence that names the fix. */
function ipfs_why_not() {
	$c = ipfs_config();
	if (ipfs_configured()) return '';
	if ($c['provider'] === '') {
		if ($c['pinata_jwt'] !== '' && $c['nftstorage_key'] !== '') {
			return 'two providers have keys -- set $ipfs_provider to choose';
		}
		return 'no provider configured and no credentials file carries a key';
	}
	return $c['provider'] . ' is selected but its key is blank'
	     . ($c['provider'] === 'pinata' ? ' -- credentials/pinata_credentials.php wants $pinata_jwt' : '');
}

function ipfs_provider() { return ipfs_config()['provider']; }

/*
 * FREE-TIER FILE CAPS, which is what actually runs out.
 *
 * Space is never the constraint -- a 5 GB tier holds thousands of
 * Fighters -- but both Pinata and Filebase cap the free plan at 500
 * PINNED FILES, and that is the number the mint walks towards. Written
 * down so the admin page can warn before it arrives rather than after.
 *
 * Running out is not an emergency: ipfs:// is a fingerprint, not an
 * address at a company, so moving to another provider changes nothing
 * in any token already minted. Old files keep their addresses, new
 * files go elsewhere, every NFT resolves the same.
 *
 * 0 means no published file cap.
 */
function ipfs_file_cap($provider = null) {
	$caps = array('pinata' => 500, 'filebase' => 500, 'nftstorage' => 0, 'lighthouse' => 0);
	$p = $provider === null ? ipfs_provider() : $provider;
	return $caps[$p] ?? 0;
}

/**
 * The BYTE cap, which is the one that actually runs out first.
 *
 * Pinata's free tier is 500 files AND 1 GB, and only the file count was ever
 * recorded here -- so headroom was measured against the limit that does not
 * bind. At the mint's old 4.44 MB per image the gigabyte was gone after 225
 * mints with 275 file slots still showing free. Lossless WebP moved that to
 * 428, which is better and still storage-bound.
 */
function ipfs_byte_cap($provider = null) {
	$caps = array('pinata' => 1073741824, 'filebase' => 5368709120,
	              'nftstorage' => 0, 'lighthouse' => 0);
	$p = $provider === null ? ipfs_provider() : $provider;
	return $caps[$p] ?? 0;
}

/**
 * What the PROVIDER says is pinned, across the whole account.
 *
 * NOT WHAT WE THINK WE PINNED. dhcmint_pin_usage() counts distinct CIDs in
 * our own mint rows, which misses everything else in the account -- this one
 * had sixteen files and 24.68 MB already, none of them mints. Measuring our
 * own contribution and calling it the account's usage is how a quota is
 * exhausted by something nobody was counting.
 *
 * Needs the userPinnedDataTotal permission on the key.
 */
function ipfs_account_usage() {
	$c = ipfs_config();
	if ($c['provider'] !== 'pinata' || $c['pinata_jwt'] === '') {
		return array('ok' => false, 'error' => 'no provider that can be asked');
	}
	$ch = curl_init('https://api.pinata.cloud/data/userPinnedDataTotal');
	curl_setopt_array($ch, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => 20,
		CURLOPT_HTTPHEADER     => array('Authorization: Bearer ' . $c['pinata_jwt']),
	));
	$body = curl_exec($ch);
	$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$j    = json_decode((string) $body, true);

	if ($code === 401 || $code === 403) {
		return array('ok' => false, 'error' => 'the key cannot read account usage - enable '
		                                     . 'userPinnedDataTotal on it');
	}
	if ($code < 200 || $code >= 300 || !is_array($j)) {
		return array('ok' => false, 'error' => "usage unreadable, HTTP $code");
	}
	return array('ok' => true, 'error' => '',
	             'files' => (int) ($j['pin_count'] ?? 0),
	             'bytes' => (int) ($j['pin_size_total'] ?? 0));
}

function ipfs_configured() {
	$c = ipfs_config();
	if ($c['provider'] === 'pinata')      return $c['pinata_jwt'] !== '';
	if ($c['provider'] === 'nftstorage')  return $c['nftstorage_key'] !== '';
	return false;
}

/** Where every pinned file is kept, named by CID. The real backup. */
function ipfs_vault() { return dirname(__DIR__) . '/dhc/mint/images'; }

/*
 * A CID looks like one. Not a full multihash parse -- just enough to
 * refuse an error page or an empty string, which is what a failing
 * provider actually returns.
 */
function ipfs_cid_plausible($cid) {
	return (bool) preg_match('/^(Qm[1-9A-HJ-NP-Za-km-z]{44}|b[a-z2-7]{58,})$/', (string) $cid);
}

/**
 * Pin a file. Returns array('ok','cid','error').
 *
 * On success the file is also copied into the vault under its CID, so
 * we can re-pin it anywhere later without rebuilding it.
 */
/**
 * The providers to try, in order.
 *
 * The explicitly chosen one first, then anything else with a usable key. A
 * second provider is therefore configured rather than coded: add its
 * credentials and it becomes the fallback, with no deploy and nothing else to
 * change.
 */
function ipfs_provider_chain() {
	$c = ipfs_config();
	$have = array();
	if ($c['pinata_jwt'] !== '')     $have[] = 'pinata';
	if ($c['nftstorage_key'] !== '') $have[] = 'nftstorage';

	$first = $c['provider'];
	if ($first !== '' && in_array($first, $have, true)) {
		return array_merge(array($first), array_values(array_diff($have, array($first))));
	}
	return $have;
}

function ipfs_pin($path, $name = '') {
	if (!is_file($path)) return array('ok' => false, 'cid' => '', 'error' => 'no such file');
	if (!ipfs_configured()) return array('ok' => false, 'cid' => '', 'error' => 'no IPFS provider configured');

	$c = ipfs_config();
	$name = $name !== '' ? $name : basename($path);

	/*
	 * EVERY CONFIGURED PROVIDER, IN ORDER, UNTIL ONE TAKES IT.
	 *
	 * A CID is a hash of the BYTES, so the same image pinned anywhere
	 * produces the same ipfs:// URI. That is what makes this safe: moving to
	 * another provider changes nothing about any token already minted -- no
	 * datum to rewrite, no metadata to correct, nobody to tell. The failover
	 * is invisible by construction rather than by effort.
	 *
	 * THE OLD PROVIDER STILL HAS TO STAY ALIVE. Filling Pinata and moving on
	 * does not free Pinata -- it is holding the artwork of everything minted
	 * so far, and closing that account would break those tokens. Falling
	 * through is about where the NEXT file goes, never about abandoning the
	 * last one.
	 */
	$errors = array();
	$r = null;
	foreach (ipfs_provider_chain() as $p) {
		switch ($p) {
			case 'pinata':     $try = ipfs_pin_pinata($path, $name, $c['pinata_jwt']); break;
			case 'nftstorage': $try = ipfs_pin_nftstorage($path, $c['nftstorage_key']); break;
			default:           $try = array('ok' => false, 'cid' => '', 'error' => 'no adapter'); break;
		}
		if (!empty($try['ok'])) { $r = $try; $r['provider'] = $p; break; }
		$errors[] = $p . ': ' . (string) ($try['error'] ?? 'failed');
		error_log('ipfs: ' . $p . ' would not take it (' . (string) ($try['error'] ?? '') . ')');
	}
	if ($r === null) {
		return array('ok' => false, 'cid' => '', 'error' => $errors
			? 'no provider would store it - ' . implode('; ', $errors)
			: 'no IPFS provider configured');
	}

	if (!ipfs_cid_plausible($r['cid'])) {
		error_log('ipfs: provider returned something that is not a CID');
		return array('ok' => false, 'cid' => '', 'error' => 'provider returned a malformed CID');
	}

	/*
	 * THE VAULT IS THE INSURANCE. Every pinned file is kept here named
	 * by its CID, so a provider going away costs an upload rather than
	 * the artwork. Without it, "we can just switch providers" is only
	 * true for files we still happen to have.
	 */
	/* KEEP THE REAL EXTENSION. This said .png always, which was true until the
	   mint moved to lossless WebP -- and the vault is the thing that makes
	   "we can just switch providers" true, so a vault full of mislabelled
	   files is insurance that does not pay out. */
	@mkdir(ipfs_vault(), 0775, true);
	$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
	@copy($path, ipfs_vault() . '/' . $r['cid'] . ($ext !== '' ? '.' . $ext : ''));
	return $r;
}

/** The media type of a file we are about to pin, from its extension. */
function ipfs_media_type($path) {
	$ext = strtolower(pathinfo((string) $path, PATHINFO_EXTENSION));
	$map = array('webp' => 'image/webp', 'png' => 'image/png',
	             'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif');
	return isset($map[$ext]) ? $map[$ext] : 'application/octet-stream';
}

function ipfs_pin_pinata($path, $name, $jwt) {
	$ch = curl_init('https://api.pinata.cloud/pinning/pinFileToIPFS');
	curl_setopt_array($ch, array(
		CURLOPT_POST           => true,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => 180,
		CURLOPT_HTTPHEADER     => array('Authorization: Bearer ' . $jwt),
		CURLOPT_POSTFIELDS     => array(
			/*
			 * THE TYPE FOLLOWS THE FILE. This said image/png always, which
			 * was true until the mint moved to lossless WebP -- and a pin
			 * declared as PNG while holding WebP bytes is a gateway serving
			 * the wrong Content-Type to every viewer of that token.
			 */
			'file'          => new CURLFile($path, ipfs_media_type($path), $name),
			'pinataMetadata' => json_encode(array('name' => $name)),
		),
	));
	$body = curl_exec($ch);
	$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	$j = json_decode((string) $body, true);
	if ($code < 200 || $code >= 300 || !is_array($j)) {
		error_log("ipfs pinata: HTTP $code");
		return array('ok' => false, 'cid' => '', 'error' => "pinata HTTP $code");
	}
	return array('ok' => true, 'cid' => (string) ($j['IpfsHash'] ?? ''), 'error' => '');
}

function ipfs_pin_nftstorage($path, $key) {
	$ch = curl_init('https://api.nft.storage/upload');
	curl_setopt_array($ch, array(
		CURLOPT_POST           => true,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => 180,
		CURLOPT_HTTPHEADER     => array('Authorization: Bearer ' . $key,
		                                'Content-Type: image/png'),
		CURLOPT_POSTFIELDS     => file_get_contents($path),
	));
	$body = curl_exec($ch);
	$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	$j = json_decode((string) $body, true);
	if ($code < 200 || $code >= 300 || !is_array($j)) {
		error_log("ipfs nftstorage: HTTP $code");
		return array('ok' => false, 'cid' => '', 'error' => "nft.storage HTTP $code");
	}
	return array('ok' => true, 'cid' => (string) ($j['value']['cid'] ?? ''), 'error' => '');
}

/*
 * DID THE PROVIDER ACTUALLY KEEP IT.
 *
 * This is the authoritative check and it runs first. Asking Pinata
 * whether it holds the CID is weaker evidence than fetching the bytes
 * from somewhere else -- it is the same party answering for its own
 * work -- but it is immediate and it catches the failure that actually
 * happens: an upload that returns 200 and stores nothing.
 *
 * pinList is why that permission was enabled on the key. The key still
 * cannot unpin.
 */
function ipfs_pin_exists($cid) {
	$c = ipfs_config();
	if ($c['provider'] !== 'pinata' || $c['pinata_jwt'] === '') {
		return array('ok' => false, 'known' => false, 'error' => 'no provider that can be asked');
	}
	$url = 'https://api.pinata.cloud/data/pinList?status=pinned&hashContains='
	     . rawurlencode($cid) . '&pageLimit=1';
	$ch = curl_init($url);
	curl_setopt_array($ch, array(
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => 25,
		CURLOPT_HTTPHEADER     => array('Authorization: Bearer ' . $c['pinata_jwt']),
	));
	$body = curl_exec($ch);
	$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	if ($code < 200 || $code >= 300) {
		error_log("ipfs pinList: HTTP $code");
		return array('ok' => false, 'known' => false, 'error' => "pinList HTTP $code");
	}
	$j = json_decode((string) $body, true);
	$n = (int) ($j['count'] ?? 0);
	return array('ok' => $n > 0, 'known' => true,
	             'error' => $n > 0 ? '' : 'the provider does not list this CID as pinned');
}

/*
 * AND CAN ANYONE ELSE FETCH IT YET.
 *
 * ADVISORY, NOT A GATE, for two reasons learned the hard way. The
 * gateways this server can actually use are a MEASURED list in
 * lib/ipfs-gateways.php -- ipfs.io, dweb.link, nftstorage.link and
 * w3s.link all answer this host with 429, and Pinata's own gateway
 * answers 301, so the obvious choices are the wrong ones. This file
 * originally hard-coded three of the bad ones and failed every mint.
 *
 * The second reason is propagation: a CID pinned seconds ago is not on
 * a third-party gateway yet, because that gateway has to go and find
 * it first. A fresh pin failing here means "not yet", and treating
 * that as "never" blocks a mint that is perfectly fine.
 */
function ipfs_verify($cid, $expectBytes = 0, $timeout = 12) {
	require_once __DIR__ . '/ipfs-gateways.php';

	/*
	 * OUR OWN DEDICATED GATEWAY FIRST, when there is one. A Pinata
	 * account gets a private subdomain -- not the shared
	 * gateway.pinata.cloud, which the measurement found answering this
	 * server with 301 -- and it serves our own pins immediately, with
	 * none of the propagation wait that makes a fresh CID look missing
	 * everywhere else. It is a public URL, not a secret, but it lives
	 * with the Pinata config because it is account-specific.
	 */
	$list = ipfs_gateways();
	$mine = ipfs_config()['pinata_gateway'];
	if ($mine !== '') array_unshift($list, $mine . '/ipfs/');

	$tried = array();
	foreach ($list as $g) {
		$ch = curl_init($g . $cid);
		curl_setopt_array($ch, array(
			CURLOPT_NOBODY         => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => (int) $timeout,
			CURLOPT_CONNECTTIMEOUT => 6,
		));
		curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$len  = (int) curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
		curl_close($ch);
		$tried[] = parse_url($g, PHP_URL_HOST) . ':' . $code;
		if ($code >= 200 && $code < 300) {
			if ($expectBytes > 0 && $len > 0 && abs($len - $expectBytes) > 2048) {
				return array('ok' => false, 'gateway' => $g, 'tried' => $tried,
				             'error' => "served $len bytes, expected about $expectBytes");
			}
			return array('ok' => true, 'gateway' => $g, 'tried' => $tried, 'error' => '');
		}
	}
	return array('ok' => false, 'gateway' => '', 'tried' => $tried,
	             'error' => 'no gateway served it yet (' . implode(' ', $tried) . ')');
}

/**
 * Unpin a CID, so a superseded image stops consuming the quota.
 *
 * THE KEY MUST HAVE unpin ENABLED. It deliberately did not: a key that cannot
 * delete cannot delete the wrong thing, which was the right default while
 * nothing ever needed deleting. Updating a Fighter's datum orphans its
 * previous artwork, and the free tier is 500 files, so now something does.
 *
 * NOTHING HERE DECIDES WHETHER A CID IS SAFE TO REMOVE. That question needs
 * the mint records and belongs to dhcmint_cid_in_use(); this only does what
 * it is told. Keeping the decision and the deletion in separate places is the
 * point -- an unpin of a live CID breaks every token pointing at it, with no
 * way back except re-uploading bytes we may no longer have.
 */
function ipfs_unpin($cid) {
	$c = ipfs_config();
	if ($c['provider'] !== 'pinata' || $c['pinata_jwt'] === '') {
		return array('ok' => false, 'error' => 'no provider that can unpin');
	}
	if (!ipfs_cid_plausible($cid)) return array('ok' => false, 'error' => 'that is not a CID');

	$ch = curl_init('https://api.pinata.cloud/pinning/unpin/' . rawurlencode($cid));
	curl_setopt_array($ch, array(
		CURLOPT_CUSTOMREQUEST  => 'DELETE',
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => 30,
		CURLOPT_HTTPHEADER     => array('Authorization: Bearer ' . $c['pinata_jwt']),
	));
	$body = curl_exec($ch);
	$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);

	if ($code >= 200 && $code < 300) return array('ok' => true, 'error' => '');
	/* Already gone is the outcome we wanted, not a failure. */
	if ($code === 404) return array('ok' => true, 'error' => '', 'already' => true);
	if ($code === 401 || $code === 403) {
		return array('ok' => false, 'error' => 'the Pinata key is not allowed to unpin - '
		                                     . 'enable that permission on it');
	}
	error_log("ipfs unpin $cid: HTTP $code " . mb_substr((string) $body, 0, 120));
	return array('ok' => false, 'error' => "unpin failed, HTTP $code");
}
