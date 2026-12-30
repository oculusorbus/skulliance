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
		$c = array('provider' => '', 'pinata_jwt' => '', 'nftstorage_key' => '');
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
			include $dir . 'pinata_credentials.php';
			if ((string) $pinata_jwt !== '') $c['pinata_jwt'] = (string) $pinata_jwt;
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
function ipfs_pin($path, $name = '') {
	if (!is_file($path)) return array('ok' => false, 'cid' => '', 'error' => 'no such file');
	if (!ipfs_configured()) return array('ok' => false, 'cid' => '', 'error' => 'no IPFS provider configured');

	$c = ipfs_config();
	$name = $name !== '' ? $name : basename($path);

	switch ($c['provider']) {
		case 'pinata':     $r = ipfs_pin_pinata($path, $name, $c['pinata_jwt']); break;
		case 'nftstorage': $r = ipfs_pin_nftstorage($path, $c['nftstorage_key']); break;
		default:           return array('ok' => false, 'cid' => '', 'error' => 'unknown provider');
	}
	if (!$r['ok']) return $r;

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
	@mkdir(ipfs_vault(), 0775, true);
	@copy($path, ipfs_vault() . '/' . $r['cid'] . '.png');
	$r['provider'] = $c['provider'];
	return $r;
}

function ipfs_pin_pinata($path, $name, $jwt) {
	$ch = curl_init('https://api.pinata.cloud/pinning/pinFileToIPFS');
	curl_setopt_array($ch, array(
		CURLOPT_POST           => true,
		CURLOPT_RETURNTRANSFER => true,
		CURLOPT_TIMEOUT        => 180,
		CURLOPT_HTTPHEADER     => array('Authorization: Bearer ' . $jwt),
		CURLOPT_POSTFIELDS     => array(
			'file'          => new CURLFile($path, 'image/png', $name),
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
 * READ IT BACK. A pin that cannot be fetched is not a pin.
 *
 * Only the HEAD and only the size, so this stays cheap enough to run on
 * every mint. Gateways are slow and occasionally lie about a cold CID,
 * so a failure here is reported rather than fatal -- the caller decides
 * whether to proceed, and dhcmint only proceeds when it succeeds.
 */
function ipfs_verify($cid, $expectBytes = 0, $timeout = 45) {
	$gateways = array(
		'https://ipfs.io/ipfs/',
		'https://cloudflare-ipfs.com/ipfs/',
		'https://dweb.link/ipfs/',
	);
	foreach ($gateways as $g) {
		$ch = curl_init($g . $cid);
		curl_setopt_array($ch, array(
			CURLOPT_NOBODY         => true,
			CURLOPT_FOLLOWLOCATION => true,
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => (int) $timeout,
		));
		curl_exec($ch);
		$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
		$len  = (int) curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD);
		curl_close($ch);
		if ($code >= 200 && $code < 300) {
			if ($expectBytes > 0 && $len > 0 && abs($len - $expectBytes) > 1024) {
				return array('ok' => false, 'gateway' => $g,
				             'error' => "gateway served $len bytes, expected about $expectBytes");
			}
			return array('ok' => true, 'gateway' => $g, 'error' => '');
		}
	}
	return array('ok' => false, 'gateway' => '', 'error' => 'no gateway served it');
}
