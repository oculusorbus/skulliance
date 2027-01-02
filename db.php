<?php
/*
 * THE PLATFORM'S DAY STARTS AT MIDNIGHT CENTRAL, AND PHP HAS TO KNOW THAT.
 *
 * Nothing here called date_default_timezone_set(), so PHP took php.ini's
 * zone, which is UTC on this host -- while MySQL stamps every date_created
 * with the host clock, which is Central. The platform therefore ran two
 * calendars five hours apart, and between 19:00 Central and midnight they
 * disagreed about what day it was.
 *
 * That window was a live economy exploit. getDailyRewardEligibility()
 * compared a MySQL-written date against a PHP-computed "yesterday": claim
 * at 19:15 Central and MySQL writes the 21st, PHP already believes it is
 * the 22nd, so the claim reads as yesterday's and the button comes straight
 * back. Not once -- EVERY time, because the comparison is date against
 * date, so each new claim lands on a date PHP has already moved past.
 * Unlimited claims, five hours a night. The same skew showed the player
 * digest a day early and put the Next Reward countdown five hours out.
 *
 * php.ini IS NOT IN THIS REPOSITORY AND CHANGES WHEN THE PHP VERSION DOES
 * -- a cPanel version switch hands the domain a fresh ini -- so the zone is
 * pinned here, where it is version-controlled and survives the next
 * upgrade. Central because that is what the platform already says it runs
 * on: Drop Ship locks its week in "Thursday at 4pm CST".
 *
 * IT DOES NOT MAKE THE SQL COMPARISONS SAFE, and must not be relied on for
 * that. A date written by one clock and read by another is wrong whenever
 * the two are configured apart, which is a thing an ini edit can do again
 * at any time. Cooldowns and day boundaries are compared IN SQL -- see
 * verifyYesterdaysRewards() below, the soldier sweeps, and dhca_crew() in
 * dhcarena-lib.php, which is where this was first diagnosed.
 */
date_default_timezone_set('America/Chicago');
/* One stable cache-busting token for every static asset; see the file. */
require_once __DIR__ . '/lib/asset-version.php';

require_once __DIR__ . '/daily-streak-lib.php';
include 'credentials/db_credentials.php';
include_once 'role.php';
/* avatar_url(): one spelling of a Discord avatar URL for the whole platform.
   Here because db.php is what every page already has, and because db.php
   itself renders two of them (the realms map). It defines functions and
   constants only -- no output, no queries -- so it is safe this early. */
require_once __DIR__ . '/avatar-lib.php';
/* koios_headers(): one copy of the bearer, read from the credentials file
   and left out once it expires. See lib/koios.php. */
require_once __DIR__ . '/lib/koios.php';
/* theme_thumb(): the realm picture at the size a card shows it. */
require_once __DIR__ . '/lib/image-thumb.php';

// Only resume an existing session — don't manufacture a fresh one for
// every cookieless visitor. Bots and scrapers don't preserve cookies,
// so calling session_start() unconditionally was creating one orphan
// file in /tmp per request. Login flows (process-oauth.php) still
// call session_start() explicitly and create the cookie there.
//
// Also start a session when SessionCookie is present: mobile browsers
// (iOS Safari ITP, PWA standalone) routinely drop PHPSESSID while
// keeping the 6-month SessionCookie. Without a server session, AJAX
// writes to $_SESSION (e.g. mission consumable selection) don't
// persist — skulliance.php's cookie write runs before the mutation.
if (isset($_COOKIE[session_name()]) || isset($_COOKIE['SessionCookie'])) {
    session_start();
}

/*
 * An invite link on the way in. Here, and not in header.php, because it
 * sets a cookie and db.php is included before anything has been output --
 * and because the link can land on any page at all. It does nothing
 * without a ?r= on the request.
 *
 * A COOKIE RATHER THAN THE QUERY STRING: signing in leaves for Discord and
 * returns through process-oauth.php, so a parameter on the landing page is
 * gone by the time anyone is logged in to credit.
 */
if (isset($_GET['r']) && is_file(__DIR__ . '/lib/referral-lib.php')) {
    require_once __DIR__ . '/lib/referral-lib.php';
    ref_capture();
}

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL ^ E_NOTICE);  


if(isset($_SESSION['userData']['discord_id'])){
	if($_SESSION['userData']['discord_id'] == $discordid_oculusorbus) {
		//$dbname = $dbbametest;
	}
}

// PHP 8.1 changed mysqli's default error-reporting mode to throw a
// mysqli_sql_exception on any query error, instead of the pre-8.1 default
// of just returning false. This codebase was written entirely against the
// old behavior -- literally every query result across db.php is guarded
// with `if ($result && $result->num_rows > 0)` or equivalent, never a
// try/catch -- so on 8.1+ a real query error (a schema drift, a stale
// reference, any edge case in a specific account's own data) throws
// straight past every one of those guards and fatals the whole request
// instead of gracefully degrading the way the code clearly intends.
// Confirmed as the likely cause of reports like "missions won't load" /
// "the Realms Manage button is dead" for specific long-standing accounts:
// a fatal partway through page render truncates the response before the
// script tags defining the page's own JS functions are ever sent, so
// buttons that render fine end up with no handler bound to them at all.
// Restoring the legacy behavior here (once, platform-wide) is the correct
// fix rather than adding try/catch at every one of hundreds of call
// sites -- MYSQLI_REPORT_OFF is what mysqli defaulted to before 8.1, and
// what this codebase's own error-handling style has always assumed.
mysqli_report(MYSQLI_REPORT_OFF);

// Create connection
$conn = new mysqli($servername, $username, $password, $dbname);
// Check connection
if ($conn->connect_error) {
  die("Connection failed: " . $conn->connect_error);
}

/**
 * WHICH SKULLIANCE PROJECT'S POINTS A DROP SHIP GAME PAYS INTO.
 *
 * Keyed by Drop Ship's project id. It lives HERE, on the side that owns
 * the currencies, and is deliberately not taken from the request: the
 * block below has NO AUTHENTICATION -- see its own comment -- so letting
 * the caller name the target project would turn "credit one of two
 * balances" into "credit any balance".
 */
function dropshipRewardProjects() {
	return array(
		1 => 2,     // Drop Ship      -> DREAD
		2 => 2,     // Dread City     -> DREAD
		3 => 2,     // Filthy Mermaid -> DREAD
		4 => 21,    // Oculus Lounge  -> MOON
		5 => 9,     // DHC2 Fighters  -> MAXI (Maxingo)
	);
}

/*
 * Handle the weekly Drop Ship theme rewards: DREAD, MOON and MAXI.
 *
 * ONE MAP, which is the whole point of dropshipRewardProjects() above. A
 * theme is paid by adding a row to it and nothing else -- this used to be a
 * second hardcoded list of project ids, and Filthy Mermaid shipped a weekly
 * cycle that paid nobody because only one of the two lists was updated.
 *
 * UNAUTHENTICATED, AND THAT IS A KNOWN HOLE. This runs at include time and
 * db.php is included by every page, so an unsigned POST of three fields to
 * any url on the platform credits somebody's balance, repeatably. It
 * predates this comment; it is written down here rather than left for the
 * next person to find. The fix is a shared secret between the two apps
 * (they already share credentials/), which is a deploy change and so a
 * decision rather than a tidy-up.
 *
 * Until then: the target project is chosen HERE from the map above, never
 * from the request, so the blast radius stays two currencies rather than
 * every project on the platform.
 */
if(isset($_POST['discord_id']) && isset($_POST['rank']) && isset($_POST['project_id'])) {
	// Lookup user by discord id
	$user_id = getUserIdFromDiscordId($conn, $_POST['discord_id']);
	// If user exists, add DREAD or MOON reward based on rank in game to balance and log credit in transaction history
	if($user_id != false){
		$subtotal = 0;
		if($_POST['rank'] == 1){
			$subtotal = 1000;
		}else if($_POST['rank'] == 2){
			$subtotal = 500;
		}else if($_POST['rank'] == 3){
			$subtotal = 250;
		}
		/* An unmapped game pays nothing, rather than falling through with
		   $project_id undefined and crediting project 0. */
		$ds_map = dropshipRewardProjects();
		$ds_from = (int)$_POST['project_id'];
		if (isset($ds_map[$ds_from]) && $subtotal > 0) {
			$project_id = $ds_map[$ds_from];
			updateBalance($conn, $user_id, $project_id, $subtotal);
			logCredit($conn, $user_id, $subtotal, $project_id);
		}
	}
}

// ── Merchandise encryption helpers ─────────────────────────
// IMPORTANT: Replace MERCH_ENCRYPT_KEY with a real random 32-character secret
// and store it in credentials/db_credentials.php or a dedicated config file.
// Never commit the real key to version control.
if (!defined('MERCH_ENCRYPT_KEY')) {
    define('MERCH_ENCRYPT_KEY',    'REPLACE_ME_32_CHAR_SECRET_KEY_XX'); // TODO: set real key
}
define('MERCH_ENCRYPT_CIPHER', 'AES-256-CBC');

/* Guarded here as well as in verify-xrpl.php and xaman.php: db.php is included
   by every page, most of which never load the XRPL files, and an undefined
   constant is a fatal in PHP 8. All three guards, so any include order works. */
if (!defined('XRPL_CHAIN_ID')) define('XRPL_CHAIN_ID', 2);
if (!defined('SOLANA_CHAIN_ID')) define('SOLANA_CHAIN_ID', 3);
if (!defined('POLYGON_CHAIN_ID')) define('POLYGON_CHAIN_ID', 4);
/* Robinhood Chain -- Arbitrum Orbit, EVM chain 4663. Verified against the
   live node before this was written: eth_chainId 0x1237, and Multicall3 is
   deployed at the canonical address, which is what lets verify-polygon.php's
   owner map read it unchanged. See verify-robinhood.php. */
if (!defined('ROBINHOOD_CHAIN_ID')) define('ROBINHOOD_CHAIN_ID', 5);

/*
 * Gateway used for an NFT image that is not cached locally yet. See getIPFS().
 * Overridable in credentials/db_credentials.php.
 *
 * THIS IS THE SECOND TIME THIS CONSTANT HAS HAD TO MOVE, which is the
 * useful thing to know about it. It was ipfs.io, which started answering
 * 429 for this server; it became Pinata because Pinata served every one
 * of the first XRPL holder's twenty NFTs. As of 2026-10-06 Pinata
 * answers 000/301 here and serves nothing -- found when the first
 * Polygon NFT staked correctly and showed a broken image pointing at it.
 *
 * Measured the same way each time, now by polygon-probe.php's gateways
 * step: a CID pinned everywhere AND the one actually wanted, so "this
 * gateway refuses us" can be told from "this gateway has not got it".
 * Of seven, filebase alone serves Danketsu's art.
 *
 * It is ONE name and it will rot again. The real fix is the local cache
 * -- this only has to hold until image-cache.php stores the file, which
 * is what the browser should be hitting. Keep it the same host that
 * heads lib/ipfs-gateways.php, and re-measure rather than guess:
 *   php polygon-probe.php step=gateways
 */
if (!defined('IPFS_FALLBACK_GATEWAY')) {
    define('IPFS_FALLBACK_GATEWAY', 'https://ipfs.filebase.io/ipfs/');
}

// ── Printful OAuth credentials ──────────────────────────────
// Define these in credentials/db_credentials.php with your real values.
if (!defined('PRINTFUL_CLIENT_ID')) {
    define('PRINTFUL_CLIENT_ID',     'your-printful-client-id');
}
if (!defined('PRINTFUL_CLIENT_SECRET')) {
    define('PRINTFUL_CLIENT_SECRET', 'your-printful-client-secret');
}
if (!defined('PRINTFUL_REDIRECT_URI')) {
    define('PRINTFUL_REDIRECT_URI',  'https://skulliance.io/staking/ajax/merch-oauth-callback.php');
}

function merchEncrypt($data) {
    $iv = openssl_random_pseudo_bytes(16);
    return base64_encode($iv . openssl_encrypt($data, MERCH_ENCRYPT_CIPHER, MERCH_ENCRYPT_KEY, 0, $iv));
}

function merchDecrypt($data) {
    $raw = base64_decode($data);
    $iv  = substr($raw, 0, 16);
    return openssl_decrypt(substr($raw, 16), MERCH_ENCRYPT_CIPHER, MERCH_ENCRYPT_KEY, 0, $iv);
}

// ── Printful token refresh ──────────────────────────────────
function printfulRefreshToken($conn, $user_id, $refresh_token_enc) {
    $refresh_token = merchDecrypt($refresh_token_enc);
    $ch = curl_init('https://www.printful.com/oauth/token');
    curl_setopt($ch, CURLOPT_POST, 1);
    curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query([
        'grant_type'    => 'refresh_token',
        'refresh_token' => $refresh_token,
        'client_id'     => PRINTFUL_CLIENT_ID,
        'client_secret' => PRINTFUL_CLIENT_SECRET,
    ]));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
    $resp = curl_exec($ch);
    curl_close($ch);
    $data = json_decode($resp, true);
    if (empty($data['access_token'])) return false;
    $new_access  = merchEncrypt($data['access_token']);
    $new_refresh = !empty($data['refresh_token']) ? merchEncrypt($data['refresh_token']) : $refresh_token_enc;
    $expires_at  = date('Y-m-d H:i:s', time() + intval($data['expires_in'] ?? 3600));
    $uid = intval($user_id);
    $na  = $conn->real_escape_string($new_access);
    $nr  = $conn->real_escape_string($new_refresh);
    $conn->query("UPDATE merch_accounts SET printful_access_token='$na', printful_refresh_token='$nr', token_expires_at='$expires_at', updated_at=NOW() WHERE user_id=$uid LIMIT 1");
    return $data['access_token'];
}

// ── Printful API call with auto-refresh ────────────────────
function printfulApiCall($conn, $user_id, $method, $endpoint, $payload = null, $store_id = null) {
    $uid     = intval($user_id);
    $acct_res = $conn->query("SELECT printful_access_token, printful_refresh_token, token_expires_at FROM merch_accounts WHERE user_id=$uid LIMIT 1");
    if (!$acct_res || $acct_res->num_rows === 0) return false;
    $acct = $acct_res->fetch_assoc();

    // Refresh if expired
    $token = null;
    $needs_refresh = (!empty($acct['token_expires_at']) && strtotime($acct['token_expires_at']) <= time());
    if ($needs_refresh) {
        $token = printfulRefreshToken($conn, $uid, $acct['printful_refresh_token']);
        if (!$token) return false;
    } else {
        $token = merchDecrypt($acct['printful_access_token']);
    }

    $result = _printfulCurl($method, $endpoint, $token, $payload, $store_id);

    // Retry once on 401 with a fresh token
    if ($result['http'] === 401 && !empty($acct['printful_refresh_token'])) {
        $token = printfulRefreshToken($conn, $uid, $acct['printful_refresh_token']);
        if (!$token) return false;
        $result = _printfulCurl($method, $endpoint, $token, $payload, $store_id);
    }

    if ($result['http'] >= 200 && $result['http'] < 300) {
        return json_decode($result['body'], true);
    }
    return ['_error' => true, '_http' => $result['http'], '_body' => $result['body']];
}

function _printfulCurl($method, $endpoint, $token, $payload = null, $store_id = null) {
    $url = 'https://api.printful.com' . $endpoint;
    $ch  = curl_init($url);
    $headers = [
        'Authorization: Bearer ' . $token,
        'Content-Type: application/json',
    ];
    if ($store_id) {
        $headers[] = 'X-PF-Store-Id: ' . intval($store_id);
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_TIMEOUT, 20);

    $method = strtoupper($method);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($payload) ? $payload : json_encode($payload));
    } elseif ($method === 'DELETE') {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'DELETE');
    } elseif ($method === 'GET') {
        // default
    } else {
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        if ($payload !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($payload) ? $payload : json_encode($payload));
        }
    }

    $body = curl_exec($ch);
    $http = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['http' => $http, 'body' => $body];
}

// ── Merch: archive all active listings for an NFT that left wallet ──
function verifyMerchListings($conn) {
    // ── 1. Archive listings where the NFT left the wallet ────────
    $sql = "
        SELECT mp.id AS listing_id, mp.printful_product_id, mp.user_id,
               nfts.name AS nft_name, collections.name AS collection_name,
               users.discord_id
        FROM merch_products mp
        INNER JOIN nfts        ON nfts.id        = mp.nft_id
        INNER JOIN collections ON collections.id = nfts.collection_id
        LEFT JOIN  users        ON users.id       = mp.user_id
        WHERE mp.status = 'active'
          AND nfts.user_id != mp.user_id
    ";
    $result = $conn->query($sql);
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $listing_id = intval($row['listing_id']);
            $pf_prod_id = intval($row['printful_product_id']);
            $discord_id = $row['discord_id'] ?? '';

            if ($pf_prod_id > 0) {
                $store_r = $conn->query("SELECT store_id FROM merch_product_stores WHERE merch_product_id = $listing_id LIMIT 1");
                $store_id = ($store_r && $sr = $store_r->fetch_assoc()) ? intval($sr['store_id']) : null;
                printfulApiCall($conn, $row['user_id'], 'DELETE', '/store/products/' . $pf_prod_id, null, $store_id);
            }

            $conn->query("UPDATE merch_products SET status = 'archived', updated_at = NOW() WHERE id = $listing_id LIMIT 1");
            $conn->query("UPDATE merch_product_stores SET status = 'archived' WHERE merch_product_id = $listing_id");

            if ($discord_id) {
                discordmsg(
                    '&#127758; Merch Listing Archived',
                    "<@{$discord_id}> Your merch listing for **{$row['nft_name']}** ({$row['collection_name']}) has been archived because the NFT is no longer in your wallet.",
                    '', 'https://skulliance.io/staking/merch.php', 'general'
                );
            }
        }
    }

    // ── 2. Archive listings where the product was deleted on Printful ──
    // Checks active listings against Printful; 404 = deleted by user, auto-archive.
    $sql2 = "
        SELECT mp.id AS listing_id, mp.printful_product_id, mp.user_id,
               nfts.name AS nft_name, collections.name AS collection_name,
               users.discord_id
        FROM merch_products mp
        INNER JOIN nfts        ON nfts.id        = mp.nft_id
        INNER JOIN collections ON collections.id = nfts.collection_id
        INNER JOIN merch_accounts ma ON ma.user_id = mp.user_id
        LEFT JOIN  users        ON users.id       = mp.user_id
        WHERE mp.status = 'active'
          AND mp.printful_product_id > 0
    ";
    $result2 = $conn->query($sql2);
    if ($result2) {
        while ($row = $result2->fetch_assoc()) {
            $listing_id = intval($row['listing_id']);
            $pf_prod_id = intval($row['printful_product_id']);

            $store_r  = $conn->query("SELECT store_id FROM merch_product_stores WHERE merch_product_id = $listing_id LIMIT 1");
            $store_id = ($store_r && $sr = $store_r->fetch_assoc()) ? intval($sr['store_id']) : null;

            $check = printfulApiCall($conn, $row['user_id'], 'GET', '/store/products/' . $pf_prod_id, null, $store_id);

            // 404 or explicit error with 404 code = product gone from Printful
            if (!empty($check['_error']) && $check['_http'] === 404) {
                $conn->query("UPDATE merch_products SET status = 'archived', updated_at = NOW() WHERE id = $listing_id LIMIT 1");
                $conn->query("UPDATE merch_product_stores SET status = 'archived' WHERE merch_product_id = $listing_id");

                $discord_id = $row['discord_id'] ?? '';
                if ($discord_id) {
                    discordmsg(
                        '&#127758; Merch Listing Archived',
                        "<@{$discord_id}> Your merch listing for **{$row['nft_name']}** ({$row['collection_name']}) has been archived because the product was removed from Printful.",
                        '', 'https://skulliance.io/staking/merch.php', 'general'
                    );
                }
            }
        }
    }
}

// Verify NFTs required for Membership
function verifyMembershipNFTs($conn, $roles){
	$sql = "SELECT DISTINCT projects.id AS project_id FROM nfts INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON collections.project_id = projects.id WHERE nfts.user_id='".$_SESSION['userData']['user_id']."' AND project_id IN('7','6','5','4','3','2','1')";
	$result = $conn->query($sql);
	
	$status = array();
	$status["crypties"] = false;
	$status["kimosabe"] = false;
	$status["sinder"] = false;
	$status["hype"] = false;
	$status["ohhmeed"] = false;
	$status["galactico"] = false;
	$status["diamond"] = false;
	
	if ($result->num_rows > 0) {
  	  while($row = $result->fetch_assoc()) {
    	if($row["project_id"] == "7"){
    		$status["diamond"] = true;
			// Diamond Skull Role
			if(!in_array("1097916579250978907", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "1097916579250978907");
			}
    	}
      	if($row["project_id"] == "6"){
      		$status["crypties"] = true;
			// Crypties Role
			if(!in_array("944816668327166002", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "944816668327166002");
			}
      	}
      	if($row["project_id"] == "5"){
      		$status["kimosabe"] = true;
			// Kimosabe Role
			if(!in_array("944817126705885234", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "944817126705885234");
			}
      	}
      	if($row["project_id"] == "4"){
    		$status["sinder"] = true;
			// Sinder Role
			if(!in_array("944817421976490056", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "944817421976490056");
			}
      	}
      	if($row["project_id"] == "3"){
      		$status["hype"] = true;
			// HYPE Role
			if(!in_array("952215678100852807", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "952215678100852807");
			}
      	}
      	if($row["project_id"] == "2"){
      		$status["ohhmeed"] = true;
			// Ohh Meed Role
			if(!in_array("944816868911370290", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "944816868911370290");
			}
      	}
      	if($row["project_id"] == "1"){
    		$status["galactico"] = true;
			// Galactico Role
			if(!in_array("944817486124171324", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "944817486124171324");
			}
      	}
  	  }
	}
	return $status;
}

// Verify Ritual NFT roles
function verifyRitualNFTs($conn, $roles){
	$sql = "SELECT DISTINCT collections.name AS collection_name FROM nfts INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON collections.project_id = projects.id WHERE nfts.user_id='".$_SESSION['userData']['user_id']."' AND project_id = '22'";
	$result = $conn->query($sql);
	
	$status = array();
	$status["BOGEYMAN"] = false;
	$status["RITUAL"] = false;
	$status["V/H/S"] = false;
	$status["JOHN DOE"] = false;
	$status["BEELZEBUB"] = false;
	$status["SKADA"] = false;
	$status["Nemonium x Ritual"] = false;
	
	if ($result->num_rows > 0) {
  	  while($row = $result->fetch_assoc()) {
    	if($row["collection_name"] == "BOGEYMAN"){
			$status["BOGEYMAN"] = true;
			if(!in_array("1258837960413937695", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "1258837960413937695", "", "1235869893664964608");
			}
		}
    	if($row["collection_name"] == "RITUAL"){
			$status["RITUAL"] = true;
			if(!in_array("1258838665304735785", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "1258838665304735785", "", "1235869893664964608");
			}
		}
    	if($row["collection_name"] == "V/H/S"){
			$status["V/H/S"] = true;
			if(!in_array("1258838325280641075", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "1258838325280641075", "", "1235869893664964608");
			}
		}
    	if($row["collection_name"] == "JOHN DOE"){
			$status["JOHN DOE"] = true;
			if(!in_array("1258838187929899018", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "1258838187929899018", "", "1235869893664964608");
			}
		}
    	if($row["collection_name"] == "BEELZEBUB"){
			$status["BEELZEBUB"] = true;
			if(!in_array("1258839170194079949", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "1258839170194079949", "", "1235869893664964608");
			}
		}
    	if($row["collection_name"] == "SKADA"){
			$status["SKADA"] = true;
			if(!in_array("1258848946248220702", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "1258848946248220702", "", "1235869893664964608");
			}
		}
    	if($row["collection_name"] == "Nemonium x Ritual"){
			$status["Nemonium x Ritual"] = true;
			if(!in_array("1259251384998690866", $roles)){
				assignRole($_SESSION['userData']['discord_id'], "1259251384998690866", "", "1235869893664964608");
			}
		}
	  }
    }
	return $status;
}

// Get NFT Collection Leaderboard Visibility
function getVisibility($conn){
	if(isset($_SESSION['userData']['user_id'])){
		$sql = "SELECT visibility FROM users WHERE id = '".$_SESSION['userData']['user_id']."'";
		$result = $conn->query($sql);
	
		if ($result->num_rows > 0) {
		  // output data of each row
		  while($row = $result->fetch_assoc()) {
		    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
	    	return $row["visibility"];
		  }
		} else {
		  //echo "0 results";
		}
	}
}

// Get NFT Collection Leaderboard Visibility by Username
function getVisibilityByUsername($conn, $username){
	$username = $conn->real_escape_string($username);
	$sql = "SELECT visibility FROM users WHERE username = '".$username."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	return $row["visibility"];
	  }
	} else {
	  //echo "0 results";
	}
}

// Update NFT Collection Leaderboard Visibility
function updateVisibility($conn, $visibility){
	$sql = "UPDATE users SET visibility='".$visibility."' WHERE id='".$_SESSION['userData']['user_id']."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Update Discord Message Status
function updateDiscordMessageStatus($conn, $discord_id, $status){
	$discord_id = preg_replace('/[^0-9]/', '', $discord_id);
	$status = (int)$status;
	$sql = "UPDATE users SET message='".$status."' WHERE discord_id='".$discord_id."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Update Discord Reaction Status
function updateDiscordReactionStatus($conn, $discord_id, $status){
	$discord_id = preg_replace('/[^0-9]/', '', $discord_id);
	$status = (int)$status;
	$sql = "UPDATE users SET reaction='".$status."' WHERE discord_id='".$discord_id."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Reset Discord Message and Reaction Status
function resetDiscordStatus($conn){
	$sql = "UPDATE users SET message='0', reaction='0' WHERE id='".$_SESSION['userData']['user_id']."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Get Discord Message and Reaction Status
function getDiscordStatus($conn, $discord_id){
	$discord_id = preg_replace('/[^0-9]/', '', $discord_id);
	$sql = "SELECT message, reaction FROM users WHERE discord_id='".$discord_id."'";
	$result = $conn->query($sql);
	
	$status = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
    	$status['message'] = $row['message'];
		$status['reaction'] = $row['reaction'];
	  }
	} else {
	  //echo "0 results";
	}
	return $status;
}

// Get all users
function getUsers($conn){
	$sql = "SELECT * FROM users";
	$result = $conn->query($sql);
	
	$users = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	$users[$row["id"]] = array();
		$users[$row["id"]]["discord_id"] = $row["discord_id"];
		$users[$row["id"]]["username"] = $row["username"];
	  }
	  return $users;
	} else {
	  //echo "0 results";
	}
	
}

// Get user ID by stake address for cron job verification
function getUserId($conn, $address){
	$address = $conn->real_escape_string($address);
	$sql = "SELECT user_id FROM wallets WHERE stake_address='".$address."'";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	return strval($row["user_id"]);
	  }
	} else {
	  //echo "0 results";
	}
}

// Get user ID from discord id for Drop Ship rewards
function getUserIdFromDiscordId($conn, $discord_id){
	$discord_id = preg_replace('/[^0-9]/', '', $discord_id);
	$sql = "SELECT id FROM users WHERE discord_id='".$discord_id."'";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	return strval($row["id"]);
	  }
	} else {
	  //echo "0 results";
	  return false;
	}
}

// Get first user wallet address to send purchases to
/*
 * CARDANO ONLY. This is a DELIVERY ADDRESS -- unscoped, a user whose primary
 * wallet is XRPL would have purchases addressed to an r-address. Same gap as
 * getAddresses(), and the consequence is not a failed API call.
 */
function getAddress($conn, $blockchain_id = 1){
	$sql = "SELECT address, main FROM wallets WHERE user_id='".$_SESSION['userData']['user_id']."'"
	     . " AND blockchain_id = ".(int)$blockchain_id." ORDER BY main DESC";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	return $row["address"];
	  }
	} else {
	  //echo "0 results";
	}
}

// Get all wallets for user
function getWallets($conn){
	$sql = "SELECT id, stake_address, address, main, blockchain_id FROM wallets WHERE user_id='".$_SESSION['userData']['user_id']."'";
	$result = $conn->query($sql);
	
    $wallets = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
	    $wallet = array();
	    $wallet["address"] = $row["address"];
		$wallet["main"] = $row["main"];
		/* So the page can link the address at the right explorer. An XRPL
		   r-address on pool.pm is a dead link. */
		$wallet["blockchain_id"] = isset($row["blockchain_id"]) ? (int)$row["blockchain_id"] : 1;
    	$wallets[$row["id"]] = $wallet;
	  }
	} else {
	  //echo "0 results";
	}
	return $wallets;
}

// Set primary wallet
function setPrimaryWallet($conn, $wallet_id){
	// Reset all wallets
	$sql = "UPDATE wallets SET main='0' WHERE user_id='".$_SESSION['userData']['user_id']."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
	// Set primary wallet
	$sql = "UPDATE wallets SET main='1' WHERE id='".$wallet_id."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Get project info
function getProjectInfo($conn, $project_id){
	$sql = "SELECT name, currency, discord_id, divider FROM projects WHERE id='".$project_id."'";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  $project = array();
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	$project["name"] = $row["name"];
		$project["currency"] = $row["currency"];
		$project["discord_id"] = $row["discord_id"];
		$project["divider"] = $row["divider"];
		return $project;
	  }
	} else {
	  //echo "0 results";
	}
}

// Get projects
function getProjects($conn, $type=""){
	$where = " ";
	if($type == "founding"){
		$where = " WHERE id BETWEEN 1 AND 6";   // the 6 founding artists (marketing/core points)
	}
	if($type == "core"){
		$where = " WHERE id <= 7";
	}
	if($type == "partner"){
		$where = " WHERE id > 7 && id != 15";
	}
	$sql = "SELECT id, name, currency, discord_id FROM projects".$where." ORDER by name ASC";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  $projects = array();
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
	    $projects[$row["id"]] = array();
    	$projects[$row["id"]]["name"] = $row["name"];
		$projects[$row["id"]]["currency"] = $row["currency"];
		$projects[$row["id"]]["discord_id"] = $row["discord_id"];
	  }
	  return $projects;
	} else {
	  //echo "0 results";
	}
}

// Verify yesterday's rewards
function verifyYesterdaysRewards($conn){
	$sql = "SELECT id FROM transactions WHERE user_id='".$_SESSION['userData']['user_id']."' AND DATE(date_created) >= DATE_SUB(CURDATE(), INTERVAL 1 DAY) AND DATE(date_created) < CURDATE()";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	return true;
	  }
	} else {
	  //echo "0 results";
	  return false;
	}
}

// Get current daily reward streak
function getCurrentDailyRewardStreak($conn) {
	$sql = "SELECT streak FROM users WHERE id ='".$_SESSION['userData']['user_id']."'";
	$result = $conn->query($sql);
	
	$streak = 0;
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	$streak = $row["streak"];
	  }
	} else {
	  //echo "0 results";
	}
	return $streak;
}

// Increment daily reward streak
function incrementDailyRewardStreak($conn) {
	$current_streak = getCurrentDailyRewardStreak($conn);
	$current_streak++;
	$streak = $current_streak;
	// If streak reaches 7 days (or more cuz something fucked up), reset to zero
	if($streak >= 7){
		$streak = 0;
	}
	$sql = "UPDATE users SET streak='".$streak."' WHERE id='".$_SESSION['userData']['user_id']."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
	return $current_streak;
}

// Reset daily reward streak
function resetDailyRewardStreak($conn) {
	$sql = "UPDATE users SET streak='0' WHERE id='".$_SESSION['userData']['user_id']."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

/*
 * Has this player already claimed today?
 *
 * ASKED ENTIRELY OF MYSQL, because the row it is asking about was written
 * by MySQL. This used to read date_created back and compare it against a
 * PHP-computed "yesterday", and the two clocks are not required to agree --
 * php.ini said UTC while the host said Central, so for the five hours
 * between 19:00 Central and midnight PHP was already on tomorrow's date.
 *
 * A claim made in that window was stamped with today's Central date, read
 * as yesterday's by PHP, and the button came back. Not once but EVERY
 * time: the comparison is date against date, so every fresh claim landed
 * on a date PHP had already moved past. Unlimited daily rewards, five
 * hours a night, bounded only by how fast the page could be refreshed.
 *
 * db.php now pins the zone, which closes the gap -- and this still does
 * not depend on it. php.ini is not in the repository and a cPanel PHP
 * version switch replaces it, so an eligibility test that is only correct
 * while two config files agree is one bad upgrade from being an exploit
 * again. CURDATE() is MySQL's own idea of today, compared against a value
 * MySQL wrote: one clock, no gap to open.
 *
 * NULL means no bonus transaction has ever been written, which is a first
 * claim rather than an error, so it is eligible. A missing session user is
 * NOT -- it used to fall through the same branch and hand out a reward
 * that updateBalance() then credited to user id 0.
 */
function getDailyRewardEligibility($conn){
	$uid = isset($_SESSION['userData']['user_id']) ? (int)$_SESSION['userData']['user_id'] : 0;
	if ($uid <= 0) return false;
	$sql = "SELECT MAX(date_created) AS last_claim,
	               MAX(date_created) >= CURDATE() AS claimed_today
	        FROM transactions WHERE user_id = " . $uid . " AND bonus = '1'";
	$result = $conn->query($sql);
	/* A failed query must not read as "never claimed". */
	if (!$result) return false;
	$row = $result->fetch_assoc();
	if (!$row || $row['last_claim'] === null) return true;   /* first ever claim */
	return !((int)$row['claimed_today'] === 1);
}

/*
 * The most recent daily-reward claim, or null if there has never been one.
 *
 * THE OLD QUERY DID NOT COMPUTE A MAXIMUM. It was
 *
 *   SELECT id, MAX(date_created) ... GROUP BY id
 *
 * and id is the primary key, so every row is its own group and MAX() is a
 * no-op over one value. It returned EVERY bonus transaction the player has
 * ever had, one per row, and the loop below simply kept whichever came
 * last. That only happened to be the newest because nothing had yet made
 * the server return them in another order; no ORDER BY was ever present to
 * say so. MySQL dropped GROUP BY's implicit sort in 8.0, and the row order
 * is the optimiser's to choose either way.
 *
 * Grouping removed, so one row comes back and MAX() means what it says.
 */
function getMaxDateCreated($conn){
	$uid = isset($_SESSION['userData']['user_id']) ? (int)$_SESSION['userData']['user_id'] : 0;
	if ($uid <= 0) return null;
	$sql = "SELECT MAX(date_created) AS date_created FROM transactions
	        WHERE user_id = " . $uid . " AND bonus = '1'";
	$result = $conn->query($sql);
	if (!$result) return null;
	$row = $result->fetch_assoc();
	/* MAX() over no rows is one row holding NULL, not zero rows. */
	return ($row && $row['date_created'] !== null) ? $row['date_created'] : null;
}

// Get random daily reward for user
function getRandomReward($conn){
	$eligibility = getDailyRewardEligibility($conn);
	if($eligibility){
		$projects = array();
		$project = array();
		$projects = getProjects($conn, $type="");
		$project_id = rand(1, count($projects));
		$project = $projects[$project_id];
		$current_streak = incrementDailyRewardStreak($conn);
		$reward_tiers = getRewardTiers();
		$project["day"] = $current_streak;
		$project["amount"] = $reward_tiers[$current_streak];
		updateBalance($conn, $_SESSION['userData']['user_id'], $project_id, $project["amount"]);
		logCredit($conn, $_SESSION['userData']['user_id'], $project["amount"], $project_id, $crafting=0, $bonus=1);
		getDailyConsumable($conn, $current_streak);

		/*
		 * THE DISCORD POST DOES NOT HAPPEN HERE ANY MORE.
		 *
		 * discordmsg() is a synchronous curl POST with an 8 second timeout,
		 * and it used to sit between the player pressing Claim and the reply
		 * that redraws the strip -- so every claim waited on a third party,
		 * and a bad minute at Discord's end was a claim that appeared to
		 * hang. Reported as "the daily reward claim is a bit slow".
		 *
		 * Deferring it past the response is NOT an option on this server:
		 * see cryptcrawlFlushPendingSideEffects() below for the three
		 * attempts that failed in production (fastcgi_finish_request, then
		 * X-Accel-Buffering plus an explicit flush). The only thing that
		 * works here is a SEPARATE request the browser makes once it has
		 * already painted -- ajax/daily-reward-announce.php.
		 *
		 * What is left behind is a marker, not a message: the announcement
		 * text is built server-side at flush time by dailyRewardAnnounce(),
		 * so a client can ask for its own claim to be announced and nothing
		 * else. Time-stamped because skulliance.php serialises $_SESSION into
		 * a six-month cookie, and anything stranded here would otherwise ride
		 * along in it indefinitely -- the same trap dhcf_unseen documents.
		 */
		$_SESSION['dr_announce'] = array(
			'day'      => (int)$current_streak,
			'amount'   => $project['amount'],
			'currency' => $project['currency'],
			'at'       => time(),
		);

		/*
		 * EVERY DAY PAYS A TRAIT, AND THE DAY SETS THE TABLE.
		 *
		 * It used to be day seven only. Completing the full streak is the one
		 * thing on this platform a player can achieve without ever opening a
		 * game, so it is the way in for the members who only claim dailies and
		 * run missions -- but six days of showing up bought nothing, which is
		 * the wrong shape for a habit. It wants paying as it forms.
		 *
		 * The DAY, not a flat table: dhcf_table_for() reads the bands in
		 * dhcfighters-config.php, so day one is an ordinary drop and day seven
		 * is placement_1, the best table there is. The ladder lives in the
		 * config beside every other game's, not in a number here.
		 *
		 * A wildcard, because it should be able to be anything.
		 *
		 * ONE PER DAY, and not because of this line: dhcf_award() counts this
		 * source's drops since CURDATE() against cap 1. The claim is already
		 * once a day, so the cap is the guarantee underneath rather than the
		 * rule -- a second route to the same award could not double it.
		 *
		 * Awarded here, inside the claim that earns it, so it cannot be
		 * replayed by re-requesting anything. Buffered and guarded like every
		 * other drop: this function's JSON reply must survive a Discord
		 * outage, a missing webhook or a notice from the notifier.
		 */
		/*
		 * THE STARTER PACK, AND IT RUNS FIRST.
		 *
		 * A new member's first claim pays one trait, and one trait
		 * assembles nothing -- DHCF_REQUIRED is background, torso and
		 * head. So a member with NO trait ledger at all also gets those
		 * three, and can go straight to the assembler and save a Fighter
		 * instead of finding out they cannot.
		 *
		 * BEFORE the streak award below, not after: the test for "brand
		 * new" is an empty dhc_trait_drops, and the streak trait awarded
		 * in this same claim would fill it. Read afterwards, nobody is
		 * ever new.
		 *
		 * Buffered and guarded exactly like the award beneath it: this
		 * function's JSON reply must survive a missing file, a Discord
		 * outage or a notice from the notifier.
		 */
		$dhc_starter = array();
		if (is_file(__DIR__ . '/lib/starter-traits.php')) {
			ob_start();
			require_once __DIR__ . '/dhcfighters-lib.php';
			require_once __DIR__ . '/lib/starter-traits.php';
			$dhc_starter = starter_grant($conn, (int)$_SESSION['userData']['user_id']);
			ob_end_clean();
			/* Handed back with the claim so the three reveal immediately,
			   which is the whole point: the prompt to go and build is the
			   moment they are holding the pieces. */
			if ($dhc_starter) $project['dhc_starter'] = $dhc_starter;
		}

		if ($current_streak >= 1 && is_file(__DIR__ . '/dhcfighters-lib.php')) {
			ob_start();
			require_once __DIR__ . '/dhcfighters-lib.php';
			$dhc_streak_drop = dhcf_award(
				$conn, $_SESSION['userData']['user_id'], 'wildcard', 'dailystreak',
				'day ' . (int)$current_streak . ' of 7',
				dhcf_table_for('dailystreak', (int)$current_streak)
			);
			ob_end_clean();
			// Handed back in the claim's own response so the reveal can fire the
			// moment the streak completes, rather than on some later page load.
			if ($dhc_streak_drop) $project['dhc_drop'] = $dhc_streak_drop;
		}

		return $project;
	}
}

/**
 * Announce a claimed daily reward on Discord.
 *
 * Split out of getRandomReward() so the claim can answer the browser without
 * waiting on an 8-second curl timeout. Called from
 * ajax/daily-reward-announce.php, a request the player is not waiting on.
 *
 * TAKES THE FOUR FACTS AND DERIVES THE REST. The caller hands over what the
 * claim actually paid; everything else -- the item name, the total, the
 * player's identity -- is read here from the database and the session, so a
 * client cannot dictate what gets posted to Discord by tampering with the
 * marker it triggers this with.
 */
function dailyRewardAnnounce($conn, $day, $amount, $currency) {
	if (!function_exists('discordmsg')) return;
	$day = (int)$day;
	if ($day < 1 || $day > 7) return;

	$day_consumables = array(1=>7, 2=>4, 3=>5, 4=>3, 5=>2, 6=>6, 7=>1);
	$con_id  = $day_consumables[$day];
	$con_res = $conn->query("SELECT name FROM consumables WHERE id='".$con_id."'");
	$con_row = $con_res ? $con_res->fetch_assoc() : null;
	$con_name = $con_row ? $con_row['name'] : '';
	$total_res = $conn->query("SELECT COUNT(id) AS total FROM transactions WHERE user_id='".$_SESSION['userData']['user_id']."' AND bonus='1'");
	$total_row = $total_res ? $total_res->fetch_assoc() : null;
	$total_claims = $total_row ? (int)$total_row['total'] : 0;
	$dr_username   = !empty($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : (!empty($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : 'Unknown');
	$dr_discord_id = isset($_SESSION['userData']['discord_id']) ? $_SESSION['userData']['discord_id'] : '';
	$dr_avatar     = isset($_SESSION['userData']['avatar'])     ? $_SESSION['userData']['avatar']     : '';
	$dr_avatar_url = ($dr_discord_id && $dr_avatar) ? avatar_url($dr_discord_id, $dr_avatar) : "";
	$dr_profile    = "https://skulliance.io/staking/profile.php?username=".urlencode($dr_username);
	$dr_mention    = $dr_discord_id ? "<@".$dr_discord_id.">" : $dr_username;
	$streak_bar    = str_repeat("🔥", $day).str_repeat("⬜", 7 - $day);
	$currency_icon = "https://skulliance.io/staking/icons/".strtolower(str_replace("$", "", $currency)).".png";
	$dr_desc  = $dr_mention." claimed their [daily reward](".$dr_profile.")!\n\n";
	$dr_desc .= "📅 **Streak:** Day ".$day." of 7　".$streak_bar."\n";
	$dr_desc .= "💰 **Reward:** ".$amount." ".$currency."\n";
	$dr_desc .= "🎁 **Bonus Item:** ".$con_name."\n";
	$dr_desc .= "🏆 **Total Claims:** ".$total_claims;
	$dr_author = array("name" => $dr_username." · Day ".$day." of 7", "icon_url" => $dr_avatar_url, "url" => $dr_profile);
	discordmsg("🌟 Daily Reward Claimed", $dr_desc, $currency_icon, "https://skulliance.io/staking", "dailyrewards", $dr_avatar_url, "FFD700", $dr_author);
}

// Get daily consumable reward for user
function getDailyConsumable($conn, $current_streak){
	$consumables = array();
	$consumables[1] = 7; // Random Reward
	$consumables[2] = 4; // 25% Success
	$consumables[3] = 5; // Fast Forward
	$consumables[4] = 3; // 50% Success
	$consumables[5] = 2; // 75% Success
	$consumables[6] = 6; // Double Rewards
	$consumables[7] = 1; // 100% Success
	$consumable_id = $consumables[$current_streak];
	updateAmount($conn, $_SESSION['userData']['user_id'], $consumable_id, 1);
}

// Reward tiers
/* getRewardTiers(), dailyStreakAmounts() and dailyStreakAmountSql() moved to
   daily-streak-lib.php, required at the top of this file: activity-sources-lib.php
   needs them too and must not have to pull in a database connection to get them. */


// Get streak rewards
function getStreakRewards($conn) {
	$current_streak = getCurrentDailyRewardStreak($conn);
	$sql = "SELECT currency, amount FROM transactions INNER JOIN projects ON projects.id = transactions.project_id WHERE user_id ='".$_SESSION['userData']['user_id']."' AND bonus = '1' ORDER BY date_created DESC LIMIT ".$current_streak;
	$result = $conn->query($sql);
	
	$days = array();
	$index = $current_streak;
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	$days[$index] = array();
		$days[$index]["day"] = $index;
		$days[$index]["currency"] = $row["currency"];
		$days[$index]["amount"] = $row["amount"];
		$index--;
	  }
	  ksort($days);
	} else {
	  //echo "0 results";
	}
	return $days;
}

// Get completed daily rewards streak
function getCompletedRewards($conn) {
	$current_streak = getCurrentDailyRewardStreak($conn);
	if($current_streak == 0){
		$current_streak = 7;
	}
	$sql = "SELECT currency, amount FROM transactions INNER JOIN projects ON projects.id = transactions.project_id WHERE user_id ='".$_SESSION['userData']['user_id']."' AND bonus = '1' ORDER BY date_created DESC LIMIT ".$current_streak;
	$result = $conn->query($sql);
	
	$rewards = array();
	$index = $current_streak;
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		$rewards[$index] = array();
	    $rewards[$index]["day"] = $index;
		$rewards[$index]["currency"] = $row["currency"];
		$rewards[$index]["amount"] = $row["amount"];
		$index--;
	  }
	  ksort($rewards);
	} else {
	  //echo "0 results";
	}
	return $rewards;
}

// Get number of streaks completed
function getStreaksTotal($conn) {
	$sql = "SELECT COUNT(id) AS streaks FROM transactions WHERE user_id ='".$_SESSION['userData']['user_id']."' AND bonus = '1' AND ".dailyStreakAmountSql();
	
	$result = $conn->query($sql);
	
	$streaks = 0;
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		$streaks = $row["streaks"];
	  }
	} else {
	  //echo "0 results";
	  $streaks = 0;
	}
	return $streaks;
}

// Get number of streaks completed
/*
function getStreaksTotal($conn) {
	$sql = "SELECT streak FROM users WHERE id ='".$_SESSION['userData']['user_id']."'";
	
	$result = $conn->query($sql);
	
	$streaks = 0;
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		$streak = $row["streak"];
	  }
	} else {
	  //echo "0 results";
	  $streak = 0;
	}
	return $streak;
}*/

// Get mission info
function getMission($conn, $mission_id){
	$sql = "SELECT title, description, cost, reward, project_id, duration, currency, name FROM missions INNER JOIN quests ON quests.id = missions.quest_id INNER JOIN projects ON projects.id = quests.project_id WHERE missions.id = '".$mission_id."'";
	
	$result = $conn->query($sql);
	
	$mission = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  $mission["title"] = $row["title"]; 
		  $mission["description"] = $row["description"];
		  $mission["cost"] = $row["cost"];
		  $mission["reward"] = $row["reward"];
		  $mission["duration"] = $row["duration"];
		  $mission["currency"] = $row["currency"];
		  $mission["project"] = $row["name"];
	  }
	  return $mission;
	} else {
	  //echo "0 results";
	}
}

// Get max mission levels for successfully completed missions by project
function getMissionLevels($conn) {
	$sql = "SELECT level, project_id FROM missions INNER JOIN quests ON quests.id = missions.quest_id WHERE status = '1' AND user_id = '".$_SESSION['userData']['user_id']."'";
	
	$result = $conn->query($sql);
	
	$levels = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  if(!isset($levels[$row["project_id"]])){
		  	$levels[$row["project_id"]] = $row["level"];
	  	  }else{
			  if($row["level"] > $levels[$row["project_id"]]){
			  	$levels[$row["project_id"]] = $row["level"];
			  }
	  	  }
	  }
  	}else{
  		
  	}
	return $levels;
}


function getMissionsFilters($conn, $quest_id, $projects) {
	$eligible = "";
	$sql = "SELECT DISTINCT projects.id, projects.name, projects.currency AS currency FROM quests INNER JOIN projects ON projects.id = quests.project_id ORDER BY projects.id";
	
	$result = $conn->query($sql);

	// Unlock progress per project, for the little bar under each icon.
	//
	// A project's missions are a ladder of quest LEVELS. Completing level N
	// unlocks N+1, so "unlocked" is max-completed + 1, capped at the top
	// level -- the same rule autoMissions() uses for $has_locked, kept
	// identical on purpose so the bar can never disagree with whether the
	// game will actually let you launch the next one.
	//
	// Two queries total, not two per project: the level ceilings in one
	// grouped query, the user's completed levels in one more (the same
	// getMissionLevels() the rest of missions uses).
	//
	// Guarded on being logged in. getMissionLevels() interpolates
	// $_SESSION['userData']['user_id'] straight into SQL, so calling it for
	// a logged-out visitor would build a broken query -- and a guest has no
	// progress to show anyway. No session, no bars, everything else renders
	// exactly as before.
	$mf_logged_in = isset($_SESSION['userData']['user_id']) && (int)$_SESSION['userData']['user_id'] > 0;
	$mf_max_level = array();
	$mf_completed = array();
	if ($mf_logged_in) {
		$mf_lr = $conn->query("SELECT project_id, MAX(level) AS max_level FROM quests GROUP BY project_id");
		if ($mf_lr) {
			while ($mf_row = $mf_lr->fetch_assoc()) {
				$mf_max_level[(int)$mf_row['project_id']] = (int)$mf_row['max_level'];
			}
		}
		$mf_completed = getMissionLevels($conn);
	}

	echo "<div class='missions-filters'>";
	/*
	echo "<div class='missions-filter' onclick='toggleMissions(\"block\");hideLockedMissions();selectProjectFilter(0);toggleSections(\"quests\");'>All</div>";
	echo "<div class='missions-filter' onclick='toggleMissions(\"block\");hideLockedMissions();selectProjectFilter(0);hideIneligibleMissions();toggleSections(\"quests\");'>Eligible</div>";*/
	if($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			$eligible = checkMissionInventory($conn, $row["id"]) ? " eligible" : "";
			//echo "<div class='missions-filter".$eligible."' onclick='getQuests(".$row["id"].");toggleMissions(\"none\");showMissions(".$row["id"].");selectProjectFilter(".$row["id"].");toggleSections(\"quests\");'>".$row["name"]."</div>";
			$pid       = (int)$row["id"];
			$mf_total  = isset($mf_max_level[$pid]) ? $mf_max_level[$pid] : 0;
			$mf_done   = isset($mf_completed[$pid]) ? (int)$mf_completed[$pid] : 0;
			// +1 because clearing a level unlocks the next; capped at the top.
			$mf_open   = $mf_total > 0 ? min($mf_done + 1, $mf_total) : 0;
			// (int) so the value interpolated into the style attribute is
			// always a plain integer -- round() returns a float, and a
			// stray "33.333333%" in inline CSS is not worth risking.
			$mf_pct    = $mf_total > 0 ? (int)round(($mf_open / $mf_total) * 100) : 0;
			$mf_full   = ($mf_total > 0 && $mf_open >= $mf_total);

			// Progress folded into the EXISTING tooltip rather than a second
			// title attribute -- one hover, one label, and it degrades to
			// just the project name when there's nothing to report.
			$mf_label  = htmlspecialchars($row["name"]);
			$mf_bar    = "";
			if ($mf_logged_in && $mf_total > 0) {
				$mf_label .= " -- " . $mf_open . "/" . $mf_total . " unlocked" . ($mf_full ? " (complete)" : "");
				$mf_bar    = "<div class='mf-progress" . ($mf_full ? " complete" : "") . "'>"
				           . "<div class='mf-progress-fill' style='width:" . $mf_pct . "%'></div></div>";
			}

			echo "<div class='missions-filter".$eligible."' data-tooltip='".$mf_label."' onclick='getQuests(".$row["id"].");selectProjectFilter(".$row["id"].");toggleSections(\"quests\");'><img src='icons/".strtolower($row["currency"]).".png'/>".$mf_bar."</div>";
		}
	}
	echo "</div>";
}

// See if user has qualifying NFTs for a particular mission that are not already on an active mission
function checkMissionInventory($conn, $project_id){
	$sql = "SELECT nfts.id FROM nfts INNER JOIN collections ON collections.id = nfts.collection_id WHERE collections.project_id = '".$project_id."' AND nfts.user_id = '".$_SESSION['userData']['user_id']."'
		AND nfts.asset_id NOT IN (
			SELECT nfts2.asset_id FROM missions_nfts
			INNER JOIN nfts nfts2 ON nfts2.id = missions_nfts.nft_id
			INNER JOIN missions ON missions.id = missions_nfts.mission_id
			WHERE missions.status = '0' AND missions.user_id = '".$_SESSION['userData']['user_id']."'
		)";
	
	$result = $conn->query($sql);
	
	if($result->num_rows > 0) {
		return true;
	}else{
		return false;
	}
}

// See if there is more than one mission available for a project
function getQuestProjectID($conn, $quest_id){
	$sql = "SELECT project_id FROM quests WHERE quest_id = '".$quest_id."'";
	
	$result = $conn->query($sql);
	
	if($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			return $row['project_id'];
		}
	}else{

	}
}

// Get missions
function getMissions($conn, $quest_id, $project_id) {
	$where = "";
	if(isset($project_id)){
		$_SESSION['userData']['project_id'] = $project_id;
		$where = "WHERE projects.id = '".$project_id."'";
	}else{
		$project_id = 1;
	}
	if(isset($_SESSION['userData']['project_id'])){
		$project_id = $_SESSION['userData']['project_id'];
	}
	//CASE WHEN quests.id = '".$quest_id."' THEN 1 ELSE 2 END
	$sql = "SELECT quests.id, title, description, cost, reward, project_id, duration, level, currency, name, extension FROM quests INNER JOIN projects ON projects.id = quests.project_id ".$where." ORDER BY projects.id, level ASC";
	
	$result = $conn->query($sql);
	
	$levels = getMissionLevels($conn);
	$quest_ids = array();
	$locked_quest_ids = array();
	$ineligible_quest_ids = array();
	echo "<div id='quests'>";
	echo "<div class='nfts'>";
	if($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	  	$max_level = 0;
    	$class = "";
		$title = $row["title"];
		$image = "images/missions/".strtolower(str_replace(" ", "-", $row["title"]));
		if($row["extension"] != "mp4"){
			$extension = $row["extension"];
		}else{
			$extension = "gif";
		}
		$style = "background-image: url(".$image.".$extension)";
		$quest_ids[$row["id"]] = $row["id"];
		if(!checkMissionInventory($conn, $row["project_id"])){
			$ineligible_quest_ids[$row["id"]] = $row["id"];
		}
		//$class = " highlight";
		if(isset($levels[$row["project_id"]])){
			$max_level = $levels[$row["project_id"]];
		}
		if(($max_level+1) >= $row["level"]){
			echo "<div class='nft project-".$row["project_id"].(($row["project_id"] == 37)?" aeoniumsky":"")."' id='quest-".$row["id"]."'>";
    		echo "<div class='nft-data".$class." mission-data' onclick='document.getElementById(\"submit-".$row["id"]."\").click()' style='".$style."'>";
		}else{
			$locked_quest_ids[$row["id"]] = $row["id"];
			// Removed display none from this div
			echo "<div class='nft project-".$row["project_id"].(($row["project_id"] == 37)?" aeoniumsky":"")."' id='quest-".$row["id"]."'>";
			if($_SESSION['userData']['discord_id'] != '772831523899965440'){
				echo "<div class='nft-data".$class." mission-data disabled'>";
				$title = preg_replace('/[0-9_-]/', '#', preg_replace('/[a-zA-Z_-]/', '?', $row["title"]));
				$image = "icons/padlock";
			}else{
	    		//echo "<div class='nft-data".$class." mission-data' onclick='document.getElementById(\"submit-".$row["id"]."\").click()' style='".$style."'>";
				
				echo "<div class='nft-data".$class." mission-data disabled' onclick='document.getElementById(\"submit-".$row["id"]."\").click()'>";
				//echo "<div class='nft-data".$class." mission-data disabled'>";
				$title = preg_replace('/[0-9_-]/', '#', preg_replace('/[a-zA-Z_-]/', '?', $row["title"]));
				$image = "icons/padlock";
			}
		}
		echo "<span class='nft-name'>".$title."</span>";
		echo "<span class='nft-image'><img class='mission-image' src='".$image.(($row["project_id"] == 37 && $image != "icons/padlock")?".gif":".png")."'/></span>";
		//echo "<span class='nft-level'><strong>Description</strong><br>".$row["description"]."</span>";
		echo "<span class='nft-level'><strong>Project</strong><br>".$row["name"]."</span>";
		echo "<span class='nft-level'><strong>Cost</strong><br>".number_format($row["cost"])." ".$row["currency"]."</span>";
		echo "<span class='nft-level'><strong>Reward</strong><br>".number_format($row["reward"])." ".$row["currency"]."</span>";
		echo "<span class='nft-level'><strong>Duration</strong><br>".$row["duration"]." Day(s)</span>";
		echo "<span class='nft-level'><strong>Level</strong><br>".$row["level"]."</span>";
		if(($max_level+1) >= $row["level"] || $_SESSION['userData']['discord_id'] == '772831523899965440'){
			echo"
			<form action='missions.php#inventory' method='post'>
			  <input type='hidden' id='quest_id' name='quest_id' value='".$row["id"]."'>
			  <input type='hidden' id='project_id' name='project_id' value='".$row["project_id"]."'>
			  <input style='display:none' id='submit-".$row["id"]."' class='small-button' type='submit' value='Select Mission'>
			</form>";
		}
		echo "</div></div>";
	  }
	} else {
	  //echo "0 results";
	}
	echo "</div></div>";
	/*
	echo "<script type='text/javascript'>";
	if(isset($_SESSION['userData']['project_id'])){
		echo "toggleMissions('none');";
		echo "showMissions(".$_SESSION['userData']['project_id'].");";
	}
	echo "function toggleMissions(visibility){";
	foreach($quest_ids AS $id => $quest_id){
		echo "document.getElementById('quest-".$quest_id."').style.display = visibility;";
	}
	echo "}";
	echo "function hideLockedMissions(){";
	foreach($locked_quest_ids AS $id => $quest_id){
		echo "document.getElementById('quest-".$quest_id."').style.display = 'none';";
	}
	echo "}";
	echo "function hideIneligibleMissions(){";
	foreach($ineligible_quest_ids AS $id => $quest_id){
		echo "document.getElementById('quest-".$quest_id."').style.display = 'none';";
	}
	echo "}";
	echo "function showMissions(project_id){";
	echo "var projects = document.getElementsByClassName('project-'+project_id);";
	echo "
	for (var i = 0; i < projects.length; i ++) {
	    projects[i].style.display = 'block';
	}";
	echo "}";
	echo "</script>";*/
}

// Get Current Missions for User
function getCurrentMissions($conn){
	$projects = array();
	/*
	$sql = "SELECT missions.id AS mission_id, quest_id, title, projects.name AS project_name, cost, reward, currency, level, missions.created_date, duration, COUNT(nft_id) AS total_nfts, SUM(rate) AS success_rate 
	FROM missions INNER JOIN quests ON missions.quest_id = quests.id INNER JOIN projects ON projects.id = quests.project_id LEFT JOIN missions_nfts ON missions.id = missions_nfts.mission_id LEFT JOIN nfts ON nfts.id = missions_nfts.nft_id LEFT JOIN collections ON collections.id = nfts.collection_id 
	WHERE status = 0 AND missions.user_id = '".$_SESSION['userData']['user_id']."' GROUP BY missions.id ORDER BY level ASC, missions.created_date ASC";*/
	
	// AI optimized query to speed things up as much as possible, original query with nft left joins that was problematic is above
	$sql = "SELECT
    m.id AS mission_id, 
    m.quest_id, 
    q.title, 
    p.name AS project_name, 
    q.cost, 
    q.reward, 
    p.currency, 
    m.created_date, 
    q.duration, 
    m.status,
	COUNT(mn.nft_id) AS total_nfts, 
	SUM(c.rate) AS success_rate 
	FROM missions m
	INNER JOIN quests q ON m.quest_id = q.id
	INNER JOIN projects p ON p.id = q.project_id
	LEFT JOIN missions_nfts mn ON m.id = mn.mission_id
	LEFT JOIN nfts n ON n.id = mn.nft_id
	LEFT JOIN collections c ON c.id = n.collection_id
	WHERE m.status = '0' AND m.user_id = '".$_SESSION['userData']['user_id']."'
	GROUP BY m.id 
	ORDER BY m.created_date ASC;";
	
	$result = $conn->query($sql);
	
	$completed_missions = array();

	if ($result->num_rows > 0) {
   	  $projects = renderStartAllFreeEligibleMissionsButton($conn);
	  renderStartAutoMissionsButton($conn);
	  // Maxingo holders only, and it hides itself when the roster is fully
	  // deployed -- see renderMaxMaxiMissionsButton().
	  renderMaxMaxiMissionsButton($conn);
	  echo "<div class='mc-list'>";
	  // output data of each row
	  $rows = array();
	  while($row = $result->fetch_assoc()) {
		// Handle consumables for each mission
	  	$consumables = array();
	  	$random_reward = false;
		$success_rate = 0;
		$fast_forward = false;
	  	$consumables_sql = "SELECT consumable_id FROM missions_consumables WHERE mission_id ='".$row["mission_id"]."';";
	  	$consumables_result = $conn->query($consumables_sql);
	
	  	if ($consumables_result->num_rows > 0) {
	  	  // output data of each row
	  	  while($consumables_row = $consumables_result->fetch_assoc()) {
	  		  $consumables[$consumables_row["consumable_id"]] = $consumables_row["consumable_id"];
	  	  }
	    }
	  	foreach($consumables AS $id => $consumable_id){
	  		if($consumable_id == 1){
	  			$success_rate += 100;
	  		}else if($consumable_id == 2){
	  			$success_rate += 75;
	  		}else if($consumable_id == 3){
	  			$success_rate += 50;
	  		}else if($consumable_id == 4){
	  			$success_rate += 25;
	  		}else if($consumable_id == 6){
	  			$row["reward"] = $row["reward"]*2;
	  		}else if($consumable_id == 5){
	  			$fast_forward = true;
	  		}
	  	}  
		
		$created_date = "";
		if($fast_forward == true){
			$created_date = strtotime('-'.ceil($row["duration"]/2).' day', strtotime($row["created_date"]));
		}else{
			$created_date = strtotime($row["created_date"]);
		}
  		$date = strtotime('+'.$row["duration"].' day', $created_date);
  		$remaining = $date - time();
		$days_remaining = floor(($remaining / 86400));
  		$hours_remaining = floor(($remaining % 86400) / 3600);
  		$minutes_remaining = floor(($remaining % 3600) / 60);
		if($date > time()){
			$time_message = "<span class='countdown' data-deadline='".$date."'>".$days_remaining."d ".$hours_remaining."h ".$minutes_remaining."m 0s</span>";
			$completed = "In Progress";
		}else{
			$time_message = "0d 0h 0m 0s";
			$completed = "Completed";
			//$completed = "<input type='button' class='small-button' value='Claim' onclick='completeMission(".$row["mission_id"].", ".$row["quest_id"].");this.style.display=\"none\";'/>";
			$completed_missions[$row["mission_id"]] = $row["quest_id"];
		}
		$consumables = getMissionConsumables($conn, $row["mission_id"]);
		$decimal = $days_remaining.".".(($hours_remaining<10)?"0".$hours_remaining:$hours_remaining).(($minutes_remaining<10)?"0".$minutes_remaining:$minutes_remaining).$row["mission_id"];
		// Calculate progress percentage
		if($completed == "Completed"){
			$percentage = 100;
		}else{
			$percentage = 100-((($days_remaining+($hours_remaining/24)+($minutes_remaining/1440)) / $row["duration"])*100);
		}
		$rows[$decimal] = "";
		// Card wrapper (id used by JS for success/failure class and hide on retreat)
		$rows[$decimal] .= "<div class='mc-card' id='mission-row-".$row["mission_id"]."'>";

		// Header row: icons | title + consumables | time + action
		$rows[$decimal] .= "<div class='mc-header'>";

		// Mission icon only
		$rows[$decimal] .= "<div class='mc-icons'>";
		$rows[$decimal] .= "<img class='mc-mission-icon' title='".$row["title"]."' src='images/missions/".strtolower(str_replace(" ", "-", $row["title"])).".png'/>";
		$rows[$decimal] .= "</div>";

		// Title only in body
		$rows[$decimal] .= "<div class='mc-body'>";
		$rows[$decimal] .= "<span class='mc-title'>".$row["title"]."</span>";
		$rows[$decimal] .= "</div>"; // mc-body

		// Time left + retreat/claim button
		$rows[$decimal] .= "<div class='mc-aside'>";
		$rows[$decimal] .= "<span class='mc-time-label'>".(($completed == "In Progress") ? "Time Left" : "Complete")."</span>";
		$rows[$decimal] .= "<span class='mc-time'>".$time_message."</span>";
		$rows[$decimal] .= "<div id='mission-result-".$row["mission_id"]."' class='mc-result'>";
		if($completed == "In Progress"){
			$rows[$decimal] .= "<input type='button' id='retreat-button-".$row["mission_id"]."'  class='small-button' value='Retreat' onclick='retreat(\"".$row["mission_id"]."\", \"".$row["quest_id"]."\");'/>"; 
		}else{
			$rows[$decimal] .= "<span class='mc-claim-label'>".$completed."</span>";
		}
		$rows[$decimal] .= "</div>"; // mc-result
		$rows[$decimal] .= "</div>"; // mc-aside
		$rows[$decimal] .= "</div>"; // mc-header

		// Stats strip
		$rows[$decimal] .= "<div class='mc-stats'>";
		$rows[$decimal] .= "<div class='mc-stat'><div class='mc-stat-label'>Cost</div><div class='mc-stat-val'>".number_format($row["cost"])."&nbsp;".$row["currency"]."</div></div>";
		$rows[$decimal] .= "<div class='mc-stat'><div class='mc-stat-label'>Reward</div><div id='mission-reward-".$row["mission_id"]."' class='mc-stat-val'>".number_format($row["reward"])." <span id='currency-".$row["mission_id"]."'>".$row["currency"]."</span></div></div>";
		$rows[$decimal] .= "<div class='mc-stat'><div class='mc-stat-label'>NFTs</div><div class='mc-stat-val'>".$row["total_nfts"]."</div></div>";
		$rows[$decimal] .= "<div class='mc-stat'><div class='mc-stat-label'>Success</div><div class='mc-stat-val'>".(($success_rate+$row["success_rate"]))."%</div></div>";
		$rows[$decimal] .= "<div class='mc-stat'><div class='mc-stat-label'>Duration</div><div class='mc-stat-val'>".$row["duration"]."&nbsp;".(($row["duration"] == 1) ? "Day" : "Days")."</div></div>";
		$rows[$decimal] .= "</div>"; // mc-stats

		// Items row: project/points icon first, then consumables (anchored above progress bar)
		// Project icon is outside consumable-{id} so JS innerHTML replacement on claim doesn't wipe it
		$rows[$decimal] .= "<div class='mc-items'>";
		$rows[$decimal] .= "<img class='mc-currency-icon icon' title='".$row["currency"]."' style='border:0px;' src='icons/".strtolower($row["currency"]).".png'/>";
		$rows[$decimal] .= "<div id='consumable-".$row["mission_id"]."' class='mc-consumables-inner'>";
		if(is_array($consumables)){
			foreach($consumables AS $consumable_id => $consumable_name){
				$rows[$decimal] .= "<img title='".$consumable_name."' class='icon consumable' src='icons/".strtolower(str_replace("%", "", str_replace(" ", "-", $consumable_name))).".png'/>";
			}
		}
		$rows[$decimal] .= "</div>";
		$rows[$decimal] .= "</div>";

		// Progress bar (separate ID for JS hide on retreat)
		$rows[$decimal] .= "<div class='mc-progress' id='mission-progress-".$row["mission_id"]."'>";
		$rows[$decimal] .= "<div class='mc-progress-fill' style='width:".$percentage."%;' ></div>";
		$rows[$decimal] .= "</div>";

		$rows[$decimal] .= "</div>"; // mc-card
	  }
	  ksort($rows);
	  foreach($rows AS $duration => $output){
		  echo $output;
	  }
	  echo "</div><br>";
	  //json_encode(
	  if(!empty($completed_missions)){
		  $mission_ids = "";
		  $quest_ids = "";
		  foreach($completed_missions AS $mission_id => $quest_id){
			  $mission_ids = $mission_ids.",".$mission_id;
			  $quest_ids = $quest_ids.",".$quest_id;
		  }
		  $mission_ids = substr($mission_ids, 1);
		  $quest_ids = substr($quest_ids, 1);
		  echo "<span id='claim-missions-button'><input type='button' class='button' value='Claim Missions' onclick='completeMissions(\"".$mission_ids."\", \"".$quest_ids."\");document.getElementById(\"claim-missions-button\").style.display=\"none\";'/><br><br></span>";
		  echo "<script type='text/javascript'>
			  document.getElementById('current-missions-container').insertBefore(document.getElementById('claim-missions-button'), document.getElementById('current-missions-container').firstChild);
		  	  </script>";
  	  }
	} else {
	  //echo "0 results";
	}
	return $projects;
}

// Get missions inventory
function getInventory($conn, $project_id, $quest_id) {
	$total_rates = 100;
	$threshold = 100;
	// Only evaluate project NFT holdings whether in missions or not when balancing for multiple runs
	if(!isset($_POST['maximize'])){
		// Check if there's existing missions deployed. If so, factor those into total rates calculation so that balancing is accurate
		$sql = "SELECT SUM(rate), nft_id AS total_mission_rates FROM missions_nfts INNER JOIN missions ON missions.id = missions_nfts.mission_id INNER JOIN quests ON quests.id = missions.quest_id 
			    INNER JOIN nfts ON nfts.id = missions_nfts.nft_id INNER JOIN collections ON collections.id = nfts.collection_id WHERE status = '0' AND missions.user_id = '".$_SESSION['userData']['user_id']."' AND quests.project_id = '".$project_id."'";
	
		$result = $conn->query($sql);
	
		$total_mission_rates = 0;
		if ($result->num_rows > 0) {
			while($row = $result->fetch_assoc()) {
				$total_mission_rates = $row["total_mission_rates"];
			}
			//$threshold = 100;
		}else{
		
		}
	
		// If no missions deployed, check if total rates divided by 2 or 3 is greater than 100. If so, make threshold half or a third of total rates to try and balance out missions for whales
		$sql = "SELECT SUM(rate) AS total_rates FROM nfts INNER JOIN collections ON collections.id = nfts.collection_id WHERE user_id = '".$_SESSION['userData']['user_id']."' AND collections.project_id = '".$project_id."';";

		$result = $conn->query($sql);

		if ($result->num_rows > 0) {
			while($row = $result->fetch_assoc()) {
				$total_rates = $row["total_rates"];
				$total_rates = $total_rates + $total_mission_rates;
				$double = ceil($total_rates/2);
				$triple = ceil($total_rates/3);
				if($total_rates > 100 && $double < 100){
					$threshold = $double;
				}else if($total_rates > 100 && $triple < 100){
					$threshold = $triple;
				}else{
					$threshold = 100;
				}
			}
		}
	}
	
	$sql = "SELECT nfts.id, asset_id, asset_name, ipfs, rate, collection_id FROM nfts INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id WHERE project_id = '".$project_id."' AND user_id = '".$_SESSION['userData']['user_id']."' AND asset_id 
		NOT IN(
        SELECT asset_id
        FROM missions_nfts INNER JOIN nfts ON nfts.id = missions_nfts.nft_id INNER JOIN missions ON missions.id = missions_nfts.mission_id WHERE status = '0' AND missions.user_id = '".$_SESSION['userData']['user_id']."') 
		ORDER BY collection_id ASC, rate DESC";
	
	$result = $conn->query($sql);
	
	$rate_tally = 0;
	$quest = getQuestInfo($conn, $quest_id);
	$balance = "";
	$balance = getBalance($conn, $project_id);
	echo "<h2>".$quest["title"]."</h2>";
	echo "<ul>";
	$extension = $quest["extension"];
	$filename = "images/missions/".strtolower(str_replace("'", "", str_replace(" ", "-", $quest["title"])));
	echo "<li class='role no-border-style'>";
	if($extension == "mp4"){
		echo "<video width='100%' height='100%' controls muted autoplay loop poster='".$filename.".gif'>
  		  		<source src='".$filename.".".$extension."' type='video/mp4'>
				Your browser does not support the video tag.	
			  </video>";
	}else{
		echo "<img class='mission-image' width='100%' src='".$filename.".".$extension."'/>";
	}
	echo "</li>";
	echo "<li class='role'>".$quest["description"]."</li>";
	echo "<li class='role'><strong>Project:</strong>&nbsp;".$quest["project"]."</li>";
	if($balance != ""){
		echo "<li class='role'><strong>Balance:</strong>&nbsp;".number_format($balance)." ".$quest["currency"]."</li>";
	}else{
		echo "<li class='role'><strong>Balance:</strong>&nbsp;NO ".$quest["currency"]."</li>";
	}
	echo "<li class='role'><strong>Cost:</strong>&nbsp;".number_format($quest["cost"])." ".$quest["currency"]."</li>";
	echo "<li class='role'><strong>Reward:</strong>&nbsp;".number_format($quest["reward"])." ".$quest["currency"]."</li>";
	if($quest["duration"] != 0){
		echo "<li class='role'><strong>Net Reward Per Day:</strong>&nbsp;".number_format(($quest["reward"]-$quest["cost"])/$quest["duration"])." ".$quest["currency"]."</li>";
	}
	echo "<li class='role'><strong>Duration:</strong>&nbsp;".$quest["duration"]." Day(s)</li>";
	echo "<li class='role'><strong>Level:</strong>&nbsp;".$quest["level"]."</li>";
	if ($result->num_rows > 0) {
		echo "<li class='role'><strong>Success Rate:</strong>&nbsp;<span id='success-rate'>Loading...</span>%</li>";
		echo "<li class='role no-border-style'>";
		if($balance == ""){
			updateBalance($conn, $_SESSION['userData']['user_id'], $project_id, 0);
			$balance = 0;
		}
		if($balance >= $quest["cost"]){
			echo "<input type='button' class='button' value='Start Mission' onclick='startMission();'/>";
		}else{
			echo "You need ".number_format($quest["cost"]-$balance)." more ".$quest["currency"]." to start this mission.";
		}
		echo "</li>";
		echo "</ul>";
		echo "<h2>Inventory</strong></h2>";
		echo "<ul>";
		echo "<li class='role'><input style='padding:12px;' type='button' class='small-button' value='Clear All Selections' onclick='clearAllSelections();'/></li>";
		
		$consumables = array();
		$consumables = getCurrentAmounts($conn);
		foreach($consumables AS $id => $consumable){
			if($consumable["amount"] != 0){
				echo "<li class='role'>";
				echo "<input id='consumable-".$id."' type='button' class='small-button' value='Select' onclick='processConsumable(this.value, ".$id.");' />&nbsp;";
				echo "<img class='icon' src='icons/".strtolower(str_replace("%", "", str_replace(" ", "-", $consumable["name"]))).".png'/>";
				echo $consumable["name"].":&nbsp;<span id='amount-".$id."'>".$consumable["amount"]."</span>";
				echo "</li>";
			}
		}
		
		// Toggle Maximization and Balancing Inventory Selection Buttons
		if($total_rates >= 100){
			  if(!isset($_POST['maximize']) && !isset($_POST['balance'])){
				  renderInventoryButton("maximize", $quest_id, $project_id);
			  }else{
				  if(!isset($_POST['maximize'])){
					  renderInventoryButton("maximize", $quest_id, $project_id);
			  	  }
				  if(!isset($_POST['balance'])){
					  renderInventoryButton("balance", $quest_id, $project_id);
				  }
		  	  }
		}
		$nft_ids = array();
		while($row = $result->fetch_assoc()) {
			echo "<li class='role'>";
			$nft_ids[$row["id"]] = $row["id"];
			if(($rate_tally+$row["rate"]) <= $threshold){
				$rate_tally += $row["rate"];
				$_SESSION['userData']['mission']['nfts'][$row["id"]] = $row["rate"];
				?><input style='float:right' type='button' id='button-<?php echo $row["id"]; ?>' class='small-button activated' value='Remove' onclick='processMissionNFT(this.value, <?php echo $row["id"]; ?>, <?php echo $row["rate"]; ?>);'/>&nbsp;<?php
			}else{
				?><input style='float:right' type='button' id='button-<?php echo $row["id"]; ?>' class='small-button' value='Select' onclick='processMissionNFT(this.value, <?php echo $row["id"]; ?>, <?php echo $row["rate"]; ?>);'/>&nbsp;<?php
			}
			echo renderIPFS($row["ipfs"], $row["collection_id"], getIPFS($row["ipfs"], $row["collection_id"], $project_id), true, $row["id"]);
			echo substr($row["asset_name"], 0, 12)." (+".$row["rate"]."%)";
			echo "</li>";
		}
		echo "</ul>";
		if(!empty($nft_ids)){
			echo "<script type='text/javascript'>";
			echo "function clearAllSelections(){";
				foreach($consumables AS $id => $consumable){
					if($consumable["amount"] != 0){
						echo "document.getElementById('consumable-".$id."').value = 'Select';";
						echo "document.getElementById('consumable-".$id."').classList.remove('activated');";
						echo "document.getElementById('amount-".$id."').innerHTML = '".$consumable["amount"]."';";
					}
				}
			
				foreach($nft_ids AS $id => $nft_id){
					echo "document.getElementById('button-".$nft_id."').value = 'Select';";
					echo "document.getElementById('button-".$nft_id."').classList.remove('activated');";
				}
				echo "document.getElementById('success-rate').innerHTML = 0;";
				echo "var xhttp = new XMLHttpRequest();";
				echo "xhttp.open('GET', 'ajax/clear-all-selections.php', true);";
				echo "xhttp.send();";
			echo "}";
			
			echo "function clearSuccessRate(){";
				foreach($consumables AS $id => $consumable){
					if($consumable["amount"] != 0){
						// Clear only success rate items
						if($id <= 4){
							echo "document.getElementById('consumable-".$id."').value = 'Select';";
							echo "document.getElementById('consumable-".$id."').classList.remove('activated');";
							echo "document.getElementById('amount-".$id."').innerHTML = '".$consumable["amount"]."';";
						}
					}
				}
				foreach($nft_ids AS $id => $nft_id){
					echo "document.getElementById('button-".$nft_id."').value = 'Select';";
					echo "document.getElementById('button-".$nft_id."').classList.remove('activated');";
				}
				echo "document.getElementById('success-rate').innerHTML = 0;";
				echo "var xhttp = new XMLHttpRequest();";
				echo "xhttp.open('GET', 'ajax/clear-success-rate.php', true);";
				echo "xhttp.send();";
			echo "}";
			echo "</script>";
		}
		return $rate_tally;
	}
}

// Render Inventory selection maximazation and balancing toggle buttons
function renderInventoryButton($selection, $quest_id, $project_id){
  echo "<li class='role no-border-style'>
  <form action='missions.php#inventory' method='post'>
		    <input type='hidden' id='quest_id' name='quest_id' value='".$quest_id."'>
    <input type='hidden' id='project_id' name='project_id' value='".$project_id."'>
	<input type='hidden' id='".$selection."' name='".$selection."' value='".$selection."'/>";
	if($selection == "balance"){
		echo "<input type='submit' class='small-button' style='padding:12px;' value='Balance Multiple Missions Inventory'/>";
	}else{
		echo "<input type='submit' class='small-button' style='padding:12px;' value='Maximize Single Mission Inventory'/>";
	}
  echo "
  </form>
  </li><br>";
}

function getQuestInfo($conn, $quest_id){
	$sql = "SELECT title, description, extension, cost, reward, duration, level, project_id, projects.name, currency FROM quests INNER JOIN projects ON projects.id = quests.project_id WHERE quests.id ='".$quest_id."';";
	$result = $conn->query($sql);
	
	$quest = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  $quest["title"] = $row["title"];
		  $quest["cost"] = $row["cost"];
		  $quest["reward"] = $row["reward"];
		  $quest["project"] = $row["name"];
		  $quest["currency"] = $row["currency"];
		  $quest["duration"] = $row["duration"];
		  $quest["level"] = $row["level"];
		  $quest["description"] = $row["description"];
		  $quest["extension"] = $row["extension"];
	  }
	  return $quest;
    }
}

function startMission($conn){
	if(!isset($_SESSION['userData']['mission']['nfts']) && 
	  (!isset($_SESSION['userData']['mission']['consumables'][1]) && !isset($_SESSION['userData']['mission']['consumables'][2]) && !isset($_SESSION['userData']['mission']['consumables'][3]) && !isset($_SESSION['userData']['mission']['consumables'][4]) )){
		echo 'Your selected consumable items were not saved properly. Your mission did not start and nothing has been deducted from your balances. Please hard refresh the webpage and try again.';
	}else{
		if(isset($_SESSION['userData']['mission']['quest_id']) && isset($_SESSION['userData']['user_id'])){
		
			$sql = "SELECT title, cost, reward, duration, extension, project_id, currency FROM quests INNER JOIN projects ON projects.id = quests.project_id WHERE quests.id ='".$_SESSION['userData']['mission']['quest_id']."';";
			$result = $conn->query($sql);

			$reward = 0; $duration = 0; $extension = 'png';
			if ($result->num_rows > 0) {
			  // output data of each row
			  while($row = $result->fetch_assoc()) {
				  $title = $row["title"];
				  $project_id = $row["project_id"];
				  $cost = $row["cost"];
				  $currency = $row["currency"];
				  $reward = $row["reward"];
				  $duration = $row["duration"];
				  $extension = $row["extension"];
			  }
		    }
		
			$balance = getBalance($conn, $project_id);
			if($balance >= $cost){
				$sql = "INSERT INTO missions (quest_id, user_id)
				VALUES ('".$_SESSION['userData']['mission']['quest_id']."', '".$_SESSION['userData']['user_id']."');";
		
				$mission_id = 0;
				if ($conn->query($sql) === TRUE) {
					//echo "New record created successfully";
					$sql = "SELECT MAX(id) AS mission_id FROM missions WHERE user_id ='".$_SESSION['userData']['user_id']."' AND quest_id = '".$_SESSION['userData']['mission']['quest_id']."'";
					$result = $conn->query($sql);
			
					if ($result->num_rows > 0) {
					  // output data of each row
					  while($row = $result->fetch_assoc()) {
						  $mission_id = $row["mission_id"];
					  }
				    }else{
		    	
				    }
					if($mission_id > 0){
						if($cost > 0){
							updateBalance($conn, $_SESSION['userData']['user_id'], $project_id, -$cost);
							logDebit($conn, $_SESSION['userData']['user_id'], 0, $cost, $project_id, 0, $mission_id);
						}
						if(isset($_SESSION['userData']['mission']['nfts'])){
							foreach($_SESSION['userData']['mission']['nfts'] AS $nft_id => $rate){
								$sql = "INSERT INTO missions_nfts (mission_id, nft_id)
								VALUES ('".$mission_id."', '".$nft_id."')";

								if ($conn->query($sql) === TRUE) {
								  //echo "New record created successfully";
								} else {
								  //echo "Error: " . $sql . "<br>" . $conn->error;
								}
							}
						}
						if(isset($_SESSION['userData']['mission']['consumables'])){
							foreach($_SESSION['userData']['mission']['consumables'] AS $id => $consumable_id){
								$sql = "INSERT INTO missions_consumables (mission_id, consumable_id)
								VALUES ('".$mission_id."', '".$consumable_id."')";

								if ($conn->query($sql) === TRUE) {
								  //echo "New record created successfully";
								  updateAmount($conn, $_SESSION['userData']['user_id'], $consumable_id, -1);
								} else {
								  //echo "Error: " . $sql . "<br>" . $conn->error;
								}
							}
						}
						// Discord webhook — manual mission embark
						$m_username   = !empty($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : (!empty($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : 'Unknown');
						$m_discord    = isset($_SESSION['userData']['discord_id']) ? $_SESSION['userData']['discord_id'] : '';
						$m_avatar     = isset($_SESSION['userData']['avatar']) ? $_SESSION['userData']['avatar'] : '';
						$m_avatar_url = ($m_discord && $m_avatar) ? avatar_url($m_discord, $m_avatar) : "";
						$m_profile    = "https://skulliance.io/staking/profile.php?username=".urlencode($m_username);
						$m_slug       = strtolower(str_replace("'", "", str_replace(" ", "-", $title)));
						$m_image_url  = "https://skulliance.io/staking/images/missions/".$m_slug.".".$extension;
						$m_nft_rate   = 0;
						if(isset($_SESSION['userData']['mission']['nfts'])){
							foreach($_SESSION['userData']['mission']['nfts'] AS $_nid => $_rate){ $m_nft_rate += $_rate; }
						}
						$m_boost_map  = array(1 => 100, 2 => 75, 3 => 50, 4 => 25);
						$m_boost      = 0; $m_extras = array();
						if(isset($_SESSION['userData']['mission']['consumables'])){
							foreach($_SESSION['userData']['mission']['consumables'] AS $_slot => $_cid){
								if(isset($m_boost_map[$_cid])){ $m_boost += $m_boost_map[$_cid]; }
								else { $_en = $conn->query("SELECT name FROM consumables WHERE id='".$_cid."'"); if($_en && $_en->num_rows > 0) $m_extras[] = $_en->fetch_assoc()['name']; }
							}
						}
						if($m_boost > 0) array_unshift($m_extras, "+".$m_boost."% Success");
						$m_success    = min(100, $m_nft_rate + $m_boost);
						$m_nft_count  = isset($_SESSION['userData']['mission']['nfts']) ? count($_SESSION['userData']['mission']['nfts']) : 0;
						$m_mention    = $m_discord ? "<@".$m_discord.">" : $m_username;
						$m_desc       = $m_mention." has embarked on a mission!\n\n";
						$m_desc      .= "📜 **Quest:** ".$title."\n";
						$m_desc      .= "💰 **Cost:** ".number_format($cost)." ".$currency." → **Reward:** ".number_format($reward)." ".$currency."\n";
						$m_desc      .= "⏱️ **Duration:** ".$duration.($duration == 1 ? " day" : " days")."\n";
						$m_desc      .= "🎯 **Success Rate:** ".$m_success."%\n";
						$m_desc      .= "🦴 **NFTs Deployed:** ".$m_nft_count;
						if(!empty($m_extras)) $m_desc .= "\n🎒 **Items:** ".implode(", ", $m_extras);
						$m_author = array("name" => $m_username, "icon_url" => $m_avatar_url, "url" => $m_profile);
						discordmsg("⚔️ Mission Embarked", $m_desc, $m_image_url, "https://skulliance.io/staking/missions.php", "missions", $m_avatar_url, "FF6B35", $m_author);
					}
				} else {
				  //echo "Error: " . $sql . "<br>" . $conn->error;
				}
				unset($_SESSION['userData']['mission']);
				//echo $title." Mission successfully started!";
			}else{
				echo "You do not have enough ".$currency." to start the ".$title." Mission.\r\n".
					 "You have ".$balance." ".$currency.".\r\n".
					 "You need ".$cost." ".$currency.".";
			}
		}else{
			echo "No Session";
		}
	}
}

function startAllFreeEligibleMissions($conn){
	static $sf_depth = 0;
	static $sf_titles = array();
	$sf_depth++;

	$rate_flag = "false";
	
	// Get all level 1 quests
	$sql = "SELECT id, title, cost, project_id FROM quests WHERE level = '1'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
		// output data of each row
		while($row = $result->fetch_assoc()) {
			$sf_quest_title = $row['title'];
			// Get all user NFTs for a specific project that aren't currently deployed in missions
			$nft_sql = "SELECT nfts.id, asset_id, asset_name, ipfs, rate, collection_id FROM nfts INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id WHERE project_id = '".$row['project_id']."' AND user_id = '".$_SESSION['userData']['user_id']."' AND asset_id
				NOT IN(
			      SELECT asset_id
			      FROM missions_nfts INNER JOIN nfts ON nfts.id = missions_nfts.nft_id INNER JOIN missions ON missions.id = missions_nfts.mission_id WHERE status = '0' AND missions.user_id = '".$_SESSION['userData']['user_id']."') 
				ORDER BY collection_id ASC, rate DESC";

			$nft_result = $conn->query($nft_sql);
			if ($nft_result->num_rows > 0) {
				// Create a new mission
				$mission_sql = "INSERT INTO missions (quest_id, user_id)
				VALUES ('".$row['id']."', '".$_SESSION['userData']['user_id']."');";
	
				$mission_id = 0;
				if ($conn->query($mission_sql) === TRUE) {
					// Get newly created mission id
					$max_sql = "SELECT MAX(id) AS mission_id FROM missions WHERE user_id ='".$_SESSION['userData']['user_id']."' AND quest_id = '".$row['id']."'";
					$max_result = $conn->query($max_sql);

					if ($max_result->num_rows > 0) {
						// output data of each row
						while($max_row = $max_result->fetch_assoc()) {
						  $mission_id = $max_row["mission_id"];
						}
				    }else{
	
				    }
					if($mission_id > 0){
						$sf_titles[] = $sf_quest_title;
						$rate_tally = 0;
						while($nft_row = $nft_result->fetch_assoc()) {
							$rate_tally += $nft_row["rate"];
							if($rate_tally <= 100){
								// Associate NFT with mission
								$mission_nft_sql = "INSERT INTO missions_nfts (mission_id, nft_id)
								VALUES ('".$mission_id."', '".$nft_row['id']."')";

								if ($conn->query($mission_nft_sql) === TRUE) {
								  //echo "New record created successfully";
								} else {
								  //echo "Error: " . $sql . "<br>" . $conn->error;
								}
							}else{
								$rate_flag = "true";
							}
						} // End while
					} // End if
				} // End if
			} // End if
		} // End while
    } // End if
	if($rate_flag == "true"){
		startAllFreeEligibleMissions($conn);
	}
	$sf_depth--;
	if($sf_depth === 0 && !empty($sf_titles)){
		$sf_username   = !empty($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : (!empty($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : 'Unknown');
		$sf_discord    = isset($_SESSION['userData']['discord_id']) ? $_SESSION['userData']['discord_id'] : '';
		$sf_avatar     = isset($_SESSION['userData']['avatar']) ? $_SESSION['userData']['avatar'] : '';
		$sf_avatar_url = ($sf_discord && $sf_avatar) ? avatar_url($sf_discord, $sf_avatar) : "";
		$sf_profile    = "https://skulliance.io/staking/profile.php?username=".urlencode($sf_username);
		$sf_mention    = $sf_discord ? "<@".$sf_discord.">" : $sf_username;
		$sf_count      = count($sf_titles);
		$sf_desc       = $sf_mention." used **Start All Free** and launched **".$sf_count."** mission".($sf_count != 1 ? "s" : "")."!\n\n";
		$sf_budget     = 1800 - strlen($sf_desc);
		$sf_truncated  = false;
		foreach(array_count_values($sf_titles) as $sf_t => $sf_n){
			$sf_line = "• ".$sf_t.($sf_n > 1 ? " x".$sf_n : "")."\n";
			if(strlen($sf_line) > $sf_budget){ $sf_truncated = true; break; }
			$sf_desc .= $sf_line; $sf_budget -= strlen($sf_line);
		}
		if($sf_truncated) $sf_desc .= "*(and more...)*";
		$sf_author = array("name" => $sf_username, "icon_url" => $sf_avatar_url, "url" => $sf_profile);
		discordmsg("🚀 Start All Free", $sf_desc, "", "https://skulliance.io/staking/missions.php", "missions", $sf_avatar_url, "4A90D9", $sf_author, null, "", null, 0,
			/* WEIGHT: this one post stands for every mission the button
			   launched -- 41 of them in the case that prompted it. Activity
			   feed only; Discord never sees it. */
			$sf_count);
		$sf_titles = array();
	}
}

function renderStartAllFreeEligibleMissionsButton($conn){
	$projects = array();
    $display = "none";
	$nft_ids = "";
	$sql = "SELECT asset_id, project_id
	          FROM missions_nfts INNER JOIN missions ON missions.id = missions_nfts.mission_id INNER JOIN nfts ON nfts.id = missions_nfts.nft_id INNER JOIN collections ON nfts.collection_id = collections.id WHERE status = '0' AND missions.user_id = '".$_SESSION['userData']['user_id']."'";
	$result = $conn->query($sql);
	if ($result->num_rows > 0) {
		$results = $result->fetch_all();
		$pairings = array();
		foreach($results AS $index => $pairing){
			if(isset($pairings[$pairing[1]])){
				$pairings[$pairing[1]] .= "'".$pairing[0]."',";
			}else{
				$pairings[$pairing[1]] = "'".$pairing[0]."',";
			}
		}
  	}
	
	$sql = "SELECT id, project_id FROM quests WHERE level = '1'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		$asset_ids = "";
		if(isset($pairings[$row['project_id']])){
			$asset_ids = " AND asset_id NOT IN(".substr_replace($pairings[$row['project_id']], "", -1).")";
		}
	  	$nft_sql = "SELECT asset_id, collection_id FROM nfts INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id WHERE project_id = '".$row['project_id']."' AND user_id = '".$_SESSION['userData']['user_id']."'".$asset_ids;
	  	$nft_result = $conn->query($nft_sql);
		if ($nft_result->num_rows > 0) {
	  		$projects[$row['project_id']] = true;
		}
	  }
	  if(!empty($projects)){
		  $display = "block";
  	  }
	}
	echo "<span style='display:".$display."' id='startFreeMissionsForm'>
	<button type='button' class='button' data-tooltip='Instantly enlists all your available NFTs into free (Level 1) missions at no cost. Great for keeping idle NFTs productive without spending any points.' onclick='startFreeMissionsAjax(this)'>Start All Free</button>
	</span><br>";
	return $projects;
}

// ── Auto Missions ─────────────────────────────────────────────────────────────

// Find the best NFT + item loadout targeting 100% combined success rate.
// Tries all subsets of available 25/50/75% items, packs NFTs greedily into the
// remaining budget, and picks the combo with the highest combined rate.
// Never produces an item-only loadout (always requires at least 1 NFT).
// Returns ['nfts' => [nft_id => rate, ...], 'items' => [consumable_id, ...], 'rate' => int]
function findBestMissionLoadout($available_nfts, $consumable_amounts) {
	// Success consumable IDs → their rate contribution (excludes 100% item id=1)
	$success_items = [4 => 25, 3 => 50, 2 => 75];

	// Only consider items the user actually has in stock
	$in_stock = [];
	foreach ($success_items as $id => $rate) {
		if (isset($consumable_amounts[$id]) && (int)$consumable_amounts[$id]['amount'] > 0) {
			$in_stock[$id] = $rate;
		}
	}

	// Generate every subset of in-stock success items (including empty = no items)
	$item_ids = array_keys($in_stock);
	$n        = count($item_ids);
	$combos   = [];
	for ($mask = 0; $mask < (1 << $n); $mask++) {
		$combo_ids  = [];
		$combo_rate = 0;
		for ($bit = 0; $bit < $n; $bit++) {
			if ($mask & (1 << $bit)) {
				$combo_ids[] = $item_ids[$bit];
				$combo_rate += $in_stock[$item_ids[$bit]];
			}
		}
		// Skip combos that hit 100% on their own — no room for NFTs
		if ($combo_rate < 100) {
			$combos[] = ['ids' => $combo_ids, 'rate' => $combo_rate];
		}
	}

	// Sort highest item coverage first so we try the most-filling combos first
	usort($combos, function($a, $b) { return $b['rate'] - $a['rate']; });

	$best = ['nfts' => [], 'items' => [], 'rate' => 0, 'nft_count' => 0];

	foreach ($combos as $combo) {
		$nft_budget = 100 - $combo['rate'];

		// Pack NFTs highest-rate-first up to the remaining budget
		$assigned = [];
		$nft_sum  = 0;
		foreach ($available_nfts as $nft) {
			if ($nft_sum + $nft['rate'] <= $nft_budget) {
				$assigned[$nft['id']] = $nft['rate'];
				$nft_sum += $nft['rate'];
			}
		}

		// Never send items without at least one NFT
		if (empty($assigned)) continue;

		$combined  = $nft_sum + $combo['rate'];
		$nft_count = count($assigned);

		// Prefer higher combined rate; on a tie prefer the loadout that uses more NFTs
		if ($combined > $best['rate'] ||
			($combined === $best['rate'] && $nft_count > $best['nft_count'])) {
			$best = [
				'nfts'      => $assigned,
				'items'     => $combo['ids'],
				'rate'      => $combined,
				'nft_count' => $nft_count,
			];
		}
	}

	return $best;
}

// Insert one mission row and link NFTs + consumables. Returns mission_id or 0.
function _launchAutoMission($conn, $user_id, $quest_id, $cost, $project_id, $loadout, $extra_items) {
	$sql = "INSERT INTO missions (quest_id, user_id) VALUES ('$quest_id', '$user_id')";
	if (!$conn->query($sql)) return 0;

	$id_result  = $conn->query("SELECT MAX(id) AS mid FROM missions WHERE user_id='$user_id' AND quest_id='$quest_id'");
	$mission_id = 0;
	if ($id_result && $id_result->num_rows > 0) {
		$mission_id = (int)$id_result->fetch_assoc()['mid'];
	}
	if (!$mission_id) return 0;

	if ($cost > 0) {
		updateBalance($conn, $user_id, $project_id, -$cost);
		logDebit($conn, $user_id, 0, $cost, $project_id, 0, $mission_id);
	}

	foreach ($loadout['nfts'] as $nft_id => $rate) {
		$conn->query("INSERT INTO missions_nfts (mission_id, nft_id) VALUES ('$mission_id', '$nft_id')");
	}

	$all_consumables = array_merge($loadout['items'], $extra_items);
	foreach ($all_consumables as $consumable_id) {
		if ($conn->query("INSERT INTO missions_consumables (mission_id, consumable_id) VALUES ('$mission_id', '$consumable_id')")) {
			updateAmount($conn, $user_id, $consumable_id, -1);
		}
	}

	return $mission_id;
}

// Main entry point: loops over every project, builds optimal loadouts, and
// launches missions until NFTs or balance run out.
function startAutoMissions($conn) {
	if (!isset($_SESSION['userData']['user_id'])) return;
	$user_id = $_SESSION['userData']['user_id'];
	$auto_launched = [];

	// Max quest level per project
	$max_quest_levels = [];
	$mlr = $conn->query("SELECT project_id, MAX(level) AS max_level FROM quests GROUP BY project_id");
	if ($mlr) {
		while ($row = $mlr->fetch_assoc()) {
			$max_quest_levels[(int)$row['project_id']] = (int)$row['max_level'];
		}
	}
	if (empty($max_quest_levels)) return;

	// User's max successfully completed level per project
	$completed_levels = getMissionLevels($conn);

	foreach (array_keys($max_quest_levels) as $project_id) {
		$max_completed      = isset($completed_levels[$project_id]) ? (int)$completed_levels[$project_id] : 0;
		$max_unlocked_level = $max_completed + 1;
		$max_quest_level    = $max_quest_levels[$project_id];
		$has_locked         = ($max_unlocked_level < $max_quest_level);

		while (true) {
			// Re-query available NFTs each iteration so newly-locked ones are excluded
			$nft_sql = "SELECT nfts.id, collections.rate AS rate
			            FROM nfts
			            INNER JOIN collections ON collections.id = nfts.collection_id
			            WHERE collections.project_id = '$project_id'
			              AND nfts.user_id = '$user_id'
			              AND nfts.asset_id NOT IN (
			                  SELECT n2.asset_id
			                  FROM missions_nfts
			                  INNER JOIN nfts n2 ON n2.id = missions_nfts.nft_id
			                  INNER JOIN missions m ON m.id = missions_nfts.mission_id
			                  WHERE m.status = '0' AND m.user_id = '$user_id'
			              )
			            ORDER BY collections.rate DESC";
			$nft_result     = $conn->query($nft_sql);
			$available_nfts = [];
			if ($nft_result && $nft_result->num_rows > 0) {
				while ($row = $nft_result->fetch_assoc()) {
					$available_nfts[] = ['id' => (int)$row['id'], 'rate' => (int)$row['rate']];
				}
			}
			if (empty($available_nfts)) break;

			$balance = (int)getBalance($conn, $project_id);

			// Highest affordable unlocked quest
			$quest_result = $conn->query(
				"SELECT id, cost, level, title FROM quests
				 WHERE project_id = '$project_id' AND level <= '$max_unlocked_level'
				 ORDER BY level DESC"
			);
			$target_quest = null;
			if ($quest_result) {
				while ($qrow = $quest_result->fetch_assoc()) {
					if ($balance >= (int)$qrow['cost']) {
						$target_quest = $qrow;
						break;
					}
				}
			}
			if (!$target_quest) break;

			$is_max_mission   = ((int)$target_quest['level'] === $max_quest_level);
			$consumable_amounts = getCurrentAmounts($conn);
			$loadout          = findBestMissionLoadout($available_nfts, $consumable_amounts);

			if (empty($loadout['nfts'])) break;

			$quest_id     = (int)$target_quest['id'];
			$quest_title  = $target_quest['title'];
			$cost         = (int)$target_quest['cost'];
			$use_fallback = false;

			if ($loadout['rate'] < 90) {
				// Fall back to level 1 — free gamble with remaining NFTs
				$l1r = $conn->query(
					"SELECT id, cost, title FROM quests WHERE project_id = '$project_id' AND level = '1' LIMIT 1"
				);
				if ($l1r && $l1r->num_rows > 0) {
					$l1row = $l1r->fetch_assoc();
					if ($balance >= (int)$l1row['cost']) {
						$quest_id     = (int)$l1row['id'];
						$quest_title  = $l1row['title'];
						$cost         = (int)$l1row['cost'];
						$use_fallback = true;
					} else {
						break;
					}
				} else {
					break;
				}
			}

			// Fast Forward + Double Reward only when missions remain to unlock,
			// not on the max quest, and not on a level-1 fallback
			$extra_items = [];
			if ($has_locked && !$is_max_mission && !$use_fallback) {
				if (isset($consumable_amounts[5]) && (int)$consumable_amounts[5]['amount'] > 0) {
					$extra_items[] = 5; // Fast Forward
				}
				if (isset($consumable_amounts[6]) && (int)$consumable_amounts[6]['amount'] > 0) {
					$extra_items[] = 6; // Double Reward
				}
			}

			$mission_id = _launchAutoMission($conn, $user_id, $quest_id, $cost, $project_id, $loadout, $extra_items);
			if (!$mission_id) break;
			$auto_launched[] = $quest_title;
		}
	}

	// Discord webhook — auto missions summary
	if(!empty($auto_launched)){
		$am_username   = !empty($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : (!empty($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : 'Unknown');
		$am_discord    = isset($_SESSION['userData']['discord_id']) ? $_SESSION['userData']['discord_id'] : '';
		$am_avatar     = isset($_SESSION['userData']['avatar']) ? $_SESSION['userData']['avatar'] : '';
		$am_avatar_url = ($am_discord && $am_avatar) ? avatar_url($am_discord, $am_avatar) : "";
		$am_profile    = "https://skulliance.io/staking/profile.php?username=".urlencode($am_username);
		$am_mention    = $am_discord ? "<@".$am_discord.">" : $am_username;
		$am_count      = count($auto_launched);
		$am_desc       = $am_mention." used **Start All Auto** and launched **".$am_count."** mission".($am_count != 1 ? "s" : "")."!\n\n";
		$am_budget     = 1800 - strlen($am_desc);
		$am_truncated  = false;
		foreach(array_count_values($auto_launched) as $am_t => $am_n){
			$am_line = "• ".$am_t.($am_n > 1 ? " x".$am_n : "")."\n";
			if(strlen($am_line) > $am_budget){ $am_truncated = true; break; }
			$am_desc .= $am_line; $am_budget -= strlen($am_line);
		}
		if($am_truncated) $am_desc .= "*(and more...)*";
		$am_author = array("name" => $am_username, "icon_url" => $am_avatar_url, "url" => $am_profile);
		discordmsg("🤖 Start All Auto", $am_desc, "", "https://skulliance.io/staking/missions.php", "missions", $am_avatar_url, "9B59B6", $am_author, null, "", null, 0,
			/* WEIGHT: this one post stands for every mission the button
			   launched -- 41 of them in the case that prompted it. Activity
			   feed only; Discord never sees it. */
			$am_count);
	}
}

// Render the Start All Auto button. Visible only when the user has available NFTs.
function renderStartAutoMissionsButton($conn) {
	if (!isset($_SESSION['userData']['user_id'])) return;
	$user_id = $_SESSION['userData']['user_id'];
	$display = 'none';

	$sql = "SELECT COUNT(*) AS cnt
	        FROM nfts
	        INNER JOIN collections ON collections.id = nfts.collection_id
	        INNER JOIN quests ON quests.project_id = collections.project_id
	        WHERE nfts.user_id = '$user_id'
	          AND nfts.asset_id NOT IN (
	              SELECT n2.asset_id
	              FROM missions_nfts
	              INNER JOIN nfts n2 ON n2.id = missions_nfts.nft_id
	              INNER JOIN missions m ON m.id = missions_nfts.mission_id
	              WHERE m.status = '0' AND m.user_id = '$user_id'
	          )";
	$result = $conn->query($sql);
	if ($result) {
		$row = $result->fetch_assoc();
		if ((int)$row['cnt'] > 0) $display = 'block';
	}

	echo "<span style='display:$display' id='startAutoMissionsForm'>
	<button type='button' class='button' data-tooltip='Automatically builds the best mission load-outs across all your projects, picking the highest-reward missions your NFTs and points balance can support. Systematically deploys Random Reward and 25-75% Success Rate items on completed campaigns, plus Fast Forward and Double Rewards on top of those for uncompleted ones. Ideal for maximizing point returns and guaranteeing item drops in one click.' onclick='startAutoMissionsAjax(this)'>Start All Auto</button>
	</span><br>";
}

/* ------------------------------------------------------------------ *
 * MAX MAXI -- three missions on every unlocked Maxingo level from 2 up, in one
 * click. Twenty-seven missions with all ten levels open.
 *
 * A trait farm, deliberately. Maxingo missions are the platform's one drop
 * source that is not a game, and the DHC daily cap is three traits a day from
 * missions however many are claimed -- so the value here is not volume, it is
 * SPREAD. Each level has its own duration, so a trio launched on the same day
 * comes due on a different day from every other level's trio.
 *
 * Level 1 is left out for that same reason -- see MAX_MAXI_MIN_LEVEL.
 *
 * IT WAS TWO, AND THE REASONING FOR THAT WAS WRONG IN PRACTICE.
 *
 * The third slot was being left for the routine free run, so that two
 * coming due plus one free made exactly three. The owner, who has run this
 * button many more times than it has been reasoned about: Max Maxi has to
 * go FIRST, because the 100% item needs the roster home -- which is
 * precisely why there are fewer free missions left to send afterwards. So
 * the third trait did not reliably arrive, and when it did it came off a
 * LOWER level, which rolls on a worse table (see DHCF_GAMES['maxingo']).
 *
 * Three of the deepest level available beats two of it plus one of
 * something shallow. The cap is filled either way; this fills it with the
 * better rolls.
 *
 * AND THE CAP IS SPENT ON WHAT IS CHOSEN, NOT ON WHAT COMES DUE. Missions
 * are collected one at a time rather than all at once, so the player
 * decides which three of the day's completions are claimed. That is what
 * makes the whole argument about leaving a slot free beside the point:
 * nothing is competing for a slot, because nothing is claimed by
 * accident. Three deep ones ready means three deep ones taken.
 *
 * MAX_MAXI_PER_LEVEL is the one place the number lives.
 *
 * Every mission goes out with a 100% Success item (id 1), which guarantees the
 * completion and sends no NFTs -- the item is the whole loadout. The NFTs still
 * have to be HOME for it to be applied, though, so this must run before Start
 * All Free or Start All Auto deploys them. See maxMaxiAvailableNfts(). Fast
 * Forward (5) and Double Rewards (6) ride along when they are in stock and are
 * simply skipped when they are not: running short of those costs speed and
 * points, not the trait. Running out of 100% items stops the run, because
 * without one the mission is a gamble and the point of this button is that it
 * is not.
 *
 * Highest level first. If the 100% items run out part way, the ones that got
 * launched should be the ones worth the most -- deeper Maxingo levels both pay
 * better and roll the trait on a better table (see DHCF_GAMES['maxingo']).
 * ------------------------------------------------------------------ */

/*
 * Level 1 is excluded: it is an instant claim, so its pair would come due the
 * moment it launched and take two of the day's three trait slots immediately --
 * the slots the deeper levels are being launched to fill on their own due days.
 */
define('MAX_MAXI_MIN_LEVEL', 2);

/*
 * How many go out on each unlocked level. Three, the owner's call, which
 * is twenty-seven missions with all ten levels open rather than
 * eighteen -- and he is aware of what it does to the cap.
 *
 * A CONSTANT RATHER THAN A LITERAL IN THE LOOP, because the number is
 * referenced by the comments above, by missions.md and by two harness
 * notes, and a bare `$i < 3` is exactly how those drift from it.
 */
define('MAX_MAXI_PER_LEVEL', 3);

/** The Maxingo project id, or 0 if the DHC config is not installed. */
function maxMaxiProjectId() {
	// Required BEFORE the constant is named: PHP 8 throws on an undefined
	// constant, so testing it in the same expression that loads its definition
	// would fatal rather than degrade. Same reason the Maxingo trait award in
	// completeMission() orders its require this way.
	if (!is_file(__DIR__ . '/dhcfighters-config.php')) return 0;
	require_once __DIR__ . '/dhcfighters-config.php';
	return defined('DHCF_MAXINGO_PROJECT') ? (int)DHCF_MAXINGO_PROJECT : 0;
}

/**
 * How many Maxingo NFTs the player holds that are not already out on a mission.
 *
 * NOT merely an entitlement check -- this is a hard requirement of the 100%
 * Success item. The item can only be applied while the project's NFTs are home
 * and available, but applying it does NOT send them on the mission: they stay
 * available, which is the whole reason twenty missions can go out on one
 * roster. That is the farm.
 *
 * It is also why ORDER MATTERS. Start All Free and Start All Auto deploy those
 * same NFTs, and once they are out there is nothing left for the 100% item to
 * be applied against. Max Maxi has to run first. The button hiding itself the
 * moment the roster is fully deployed is what enforces that in practice --
 * after a Start All there is nothing to click.
 *
 * Checked once per run rather than per mission, correctly: nothing in this run
 * deploys an NFT, so a roster that is available at the start stays available.
 */
function maxMaxiAvailableNfts($conn, $project_id) {
	if (!isset($_SESSION['userData']['user_id']) || $project_id <= 0) return 0;
	$user_id = (int)$_SESSION['userData']['user_id'];
	$sql = "SELECT COUNT(*) AS cnt
	        FROM nfts
	        INNER JOIN collections ON collections.id = nfts.collection_id
	        WHERE collections.project_id = '$project_id'
	          AND nfts.user_id = '$user_id'
	          AND nfts.asset_id NOT IN (
	              SELECT n2.asset_id
	              FROM missions_nfts
	              INNER JOIN nfts n2 ON n2.id = missions_nfts.nft_id
	              INNER JOIN missions m ON m.id = missions_nfts.mission_id
	              WHERE m.status = '0' AND m.user_id = '$user_id'
	          )";
	$result = $conn->query($sql);
	if (!$result) return 0;
	$row = $result->fetch_assoc();
	return $row ? (int)$row['cnt'] : 0;
}

/**
 * Deepest Maxingo level currently open: one past the deepest cleared, capped at
 * what exists. Shared by the launcher and the button so the two cannot drift --
 * a button that offers a run the launcher will refuse is worse than no button.
 */
function maxMaxiUnlockedLevel($conn, $project_id) {
	if (!isset($_SESSION['userData']['user_id']) || $project_id <= 0) return 0;
	$max_quest_level = 0;
	$mlr = $conn->query("SELECT MAX(level) AS max_level FROM quests WHERE project_id = '$project_id'");
	if ($mlr && $mlr->num_rows > 0) $max_quest_level = (int)$mlr->fetch_assoc()['max_level'];
	if ($max_quest_level <= 0) return 0;

	$completed_levels = getMissionLevels($conn);
	$max_completed    = isset($completed_levels[$project_id]) ? (int)$completed_levels[$project_id] : 0;
	return min($max_completed + 1, $max_quest_level);
}

function startMaxMaxiMissions($conn) {
	if (!isset($_SESSION['userData']['user_id'])) return;
	$user_id    = (int)$_SESSION['userData']['user_id'];
	$project_id = maxMaxiProjectId();
	if ($project_id <= 0) return;

	// Server-side entitlement. The button being hidden is not a boundary --
	// a stale page or a direct hit on the endpoint bypasses it entirely.
	if (maxMaxiAvailableNfts($conn, $project_id) <= 0) return;

	$max_unlocked = maxMaxiUnlockedLevel($conn, $project_id);
	if ($max_unlocked < MAX_MAXI_MIN_LEVEL) return;

	// LEVEL 2 UP. Level 1 is an instant claim -- it comes due the moment it is
	// launched, so its pair would take two of the day's three trait slots
	// straight away instead of on a due day of its own. That is the opposite of
	// what the staggering is for, and it would eat the slots the deeper levels
	// are being launched to fill.
	//
	// Highest first -- see the block comment.
	$quests = array();
	$qr = $conn->query("SELECT id, level, cost, title FROM quests
	                    WHERE project_id = '$project_id'
	                      AND level >= '" . MAX_MAXI_MIN_LEVEL . "' AND level <= '$max_unlocked'
	                    ORDER BY level DESC");
	if ($qr) while ($q = $qr->fetch_assoc()) $quests[] = $q;
	if (empty($quests)) return;

	/*
	 * Stock is tracked locally as it is spent. getCurrentAmounts() is a
	 * snapshot and _launchAutoMission() decrements through updateAmount(), so
	 * re-reading per mission would be twenty extra round trips -- and trusting
	 * the stale snapshot would let the run spend items it no longer has.
	 */
	$amounts = getCurrentAmounts($conn);
	$stock = array();
	foreach (array(1, 5, 6) as $cid) {
		$stock[$cid] = isset($amounts[$cid]) ? (int)$amounts[$cid]['amount'] : 0;
	}

	$launched   = array();
	$short_cash = false;

	foreach ($quests as $quest) {
		for ($i = 0; $i < MAX_MAXI_PER_LEVEL; $i++) {
			// No 100% item, no mission. This is the one item the button cannot
			// substitute for: without it the mission is a gamble, and a farm
			// that sometimes fails is not what this promises.
			if ($stock[1] <= 0) break 2;

			$cost = (int)$quest['cost'];
			if ($cost > 0 && (int)getBalance($conn, $project_id) < $cost) {
				// Skip rather than stop: costs climb with level, so a balance
				// that cannot reach this one may still cover a shallower level
				// further down the loop.
				$short_cash = true;
				continue 2;
			}

			$extra_items = array();
			if ($stock[5] > 0) $extra_items[] = 5;   // Fast Forward
			if ($stock[6] > 0) $extra_items[] = 6;   // Double Rewards

			// The 100% item IS the loadout -- no NFTs, by design.
			$loadout = array('nfts' => array(), 'items' => array(1), 'rate' => 100, 'nft_count' => 0);

			$mission_id = _launchAutoMission($conn, $user_id, (int)$quest['id'], $cost, $project_id, $loadout, $extra_items);
			if (!$mission_id) break 2;

			$stock[1]--;
			foreach ($extra_items as $cid) $stock[$cid]--;
			$launched[] = 'L' . (int)$quest['level'] . ' ' . $quest['title'];
		}
	}

	if (empty($launched)) return;

	$mm_username   = !empty($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : (!empty($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : 'Unknown');
	$mm_discord    = isset($_SESSION['userData']['discord_id']) ? $_SESSION['userData']['discord_id'] : '';
	$mm_avatar     = isset($_SESSION['userData']['avatar']) ? $_SESSION['userData']['avatar'] : '';
	$mm_avatar_url = ($mm_discord && $mm_avatar) ? avatar_url($mm_discord, $mm_avatar) : "";
	$mm_profile    = "https://skulliance.io/staking/profile.php?username=".urlencode($mm_username);
	$mm_mention    = $mm_discord ? "<@".$mm_discord.">" : $mm_username;
	$mm_count      = count($launched);
	$mm_desc       = $mm_mention." used **Start Max Maxi** and launched **".$mm_count."** mission".($mm_count != 1 ? "s" : "")."!\n\n";
	$mm_budget     = 1800 - strlen($mm_desc);
	$mm_truncated  = false;
	foreach (array_count_values($launched) as $mm_t => $mm_n) {
		$mm_line = "• ".$mm_t.($mm_n > 1 ? " x".$mm_n : "")."\n";
		if (strlen($mm_line) > $mm_budget) { $mm_truncated = true; break; }
		$mm_desc .= $mm_line; $mm_budget -= strlen($mm_line);
	}
	if ($mm_truncated) $mm_desc .= "*(and more...)*";
	if ($short_cash) $mm_desc .= "\n*Some levels were skipped -- not enough points.*";
	$mm_author = array("name" => $mm_username, "icon_url" => $mm_avatar_url, "url" => $mm_profile);
	discordmsg("⚡ Start Max Maxi", $mm_desc, "", "https://skulliance.io/staking/missions.php", "missions", $mm_avatar_url, "F5A623", $mm_author, null, "", null, 0,
			/* WEIGHT: this one post stands for every mission the button
			   launched -- 41 of them in the case that prompted it. Activity
			   feed only; Discord never sees it. */
			$mm_count);
}

function renderMaxMaxiMissionsButton($conn) {
	if (!isset($_SESSION['userData']['user_id'])) return;
	$project_id = maxMaxiProjectId();
	if ($project_id <= 0) return;

	// Maxingo holders only, and only while some of the roster is still home.
	if (maxMaxiAvailableNfts($conn, $project_id) <= 0) return;
	// Nothing to launch until level 2 is open, and a button that does nothing
	// when clicked is worse than one that is not there.
	if (maxMaxiUnlockedLevel($conn, $project_id) < MAX_MAXI_MIN_LEVEL) return;

	/*
	 * SHORT ON PURPOSE. The tooltip is a fixed-width ::after pinned above the
	 * button, so every extra sentence grows it upward -- the first version of
	 * this ran off the top of the window and under the browser chrome, where
	 * none of it could be read. The full explanation lives in the Skull Paper;
	 * this says what the button does, the one thing you can get wrong, and the
	 * cadence.
	 */
	$tip = 'Two missions on every unlocked Maxingo level from 2 up, each with a 100% Success item, plus Fast Forward '
	     . 'and Double Rewards when you have them. Use it BEFORE the Start All buttons -- those send out the NFTs the '
	     . '100% item needs. Once a day is the cadence; twice in a day wastes traits. Full details in the Skull Paper.';

	echo "<span id='startMaxMaxiMissionsForm'>
	<button type='button' class='button tooltip-below' data-tooltip='" . htmlspecialchars($tip, ENT_QUOTES) . "' onclick='startMaxMaxiMissionsAjax(this)'>Start Max Maxi</button>
	</span><br>";
}

function completeMission($conn, $mission_id, $quest_id){
	if(isset($_SESSION['userData']['user_id'])){
		// level comes along for the ride: a Maxingo mission's level decides how
		// good the trait drop below is, and this is the one query that has it.
		$sql = "SELECT title, reward, project_id, currency, level FROM quests INNER JOIN projects ON projects.id = quests.project_id WHERE quests.id ='".$quest_id."';";
		$result = $conn->query($sql);
		
		$title = "";
		$reward = 0;
		$project_id = 0;
		$currency = "";
		$quest_level = 0;
		if ($result->num_rows > 0) {
		  // output data of each row
		  while($row = $result->fetch_assoc()) {
			  $title = $row["title"];
			  $reward = $row["reward"];
			  $project_id = $row["project_id"];
			  $currency = $row["currency"];
			  $quest_level = intval($row["level"]);
		  }
	    }
		
		$sql = "SELECT SUM(rate) AS success_rate FROM missions_nfts INNER JOIN nfts ON nfts.id = missions_nfts.nft_id INNER JOIN collections ON collections.id = nfts.collection_id WHERE mission_id ='".$mission_id."';";
		$result = $conn->query($sql);
		
		if ($result->num_rows > 0) {
		  // output data of each row
		  while($row = $result->fetch_assoc()) {
			  $success_rate = $row["success_rate"];
		  }
	    }
		
		$consumables = array();
		$random_reward = false;
		$sql = "SELECT consumable_id FROM missions_consumables WHERE mission_id ='".$mission_id."';";
		$result = $conn->query($sql);
		
		if ($result->num_rows > 0) {
		  // output data of each row
		  while($row = $result->fetch_assoc()) {
			  $consumables[$row["consumable_id"]] = $row["consumable_id"];
		  }
	    }
		foreach($consumables AS $id => $consumable_id){
			if($consumable_id == 1){
				$success_rate += 100;
			}else if($consumable_id == 2){
				$success_rate += 75;
			}else if($consumable_id == 3){
				$success_rate += 50;
			}else if($consumable_id == 4){
				$success_rate += 25;
			}else if($consumable_id == 6){
				$reward = $reward*2;
			}else if($consumable_id == 7){
				$projects = array();
				$projects = getProjects($conn, $type="");
				$project_id = rand(1, count($projects));
			}
		}
		
		// Failure = 2, Success = 1
		$success = 2;
		$chance = $success_rate;
		if(rand(1,100) <= (int)$chance){
			$success = 1;
		}
		
		// Check to see if mission has failed 4 times in a row. If so, force a successful result for mission 5
		$sql = "SELECT SUM(status) AS status_total FROM (SELECT status FROM missions WHERE user_id ='".$_SESSION['userData']['user_id']."' AND quest_id = '".$quest_id."' ORDER BY id DESC LIMIT 5) AS subquery";
		$result = $conn->query($sql);
		
		$status_total = 0;
		if ($result->num_rows > 0) {
		  // output data of each row
		  while($row = $result->fetch_assoc()) {
			  $status_total = $row["status_total"];
		  }
		  if($status_total == 8){
			  $success = 1;
		  }
	    }
		
		$sql = "UPDATE missions SET status='".$success."' WHERE id='".$mission_id."' AND user_id = '".$_SESSION['userData']['user_id']."'";
		if ($conn->query($sql) === TRUE) {
		  //echo "New record created successfully";
		} else {
		  //echo "Error: " . $sql . "<br>" . $conn->error;
		}

		/*
		 * DHC FIGHTERS TRAIT, on a successful Maxingo mission.
		 *
		 * His own missions paying his own trait art, and the level decides the
		 * odds -- the deeper ones are harder to unlock, so they should be worth
		 * more. A wildcard, since a mission is not tied to any one part of a
		 * Fighter.
		 *
		 * Success only ($success === 1): a failed mission has already cost the
		 * player their consumables.
		 *
		 * Buffered, because this runs inside AJAX endpoints that emit JSON and
		 * display_errors is on platform-wide. The reveal happens on whatever
		 * page they load next -- dhcf_award() parks unseen drops in the session
		 * and header.php carries the modal everywhere.
		 */
		// The require comes BEFORE any reference to DHCF_MAXINGO_PROJECT: PHP 8
		// throws on an undefined constant, so testing it in the same condition
		// that loads its definition would fatal every successful mission on the
		// platform, not only Maxingo's.
		if ($success == 1 && is_file(__DIR__ . '/dhcfighters-lib.php')) {
			ob_start();
			require_once __DIR__ . '/dhcfighters-lib.php';
			if (intval($project_id) === DHCF_MAXINGO_PROJECT
			    && $quest_level >= dhcf_floor('maxingo')) {
				/*
				 * Every successful Maxingo mission pays, at every level -- most
				 * stakers have already unlocked all ten, and paying only first
				 * clears would have shut them out entirely.
				 *
				 * What stops the farm is the daily cap inside dhcf_award(): three
				 * traits a day from missions however many are claimed, so running
				 * ten across every level and timeframe still yields three.
				 */
				dhcf_award($conn, intval($_SESSION['userData']['user_id']), 'wildcard', 'maxingo',
					'mission level ' . $quest_level,
					dhcf_table_for('maxingo', $quest_level));
			}
			ob_end_clean();
		}
		
		/* Still deciding on whether this is the best approach. Considering archiving mission nft and consumable data in a separate table for reference.
	  	// Delete Mission NFTs since they are unecessary after a mission is completed and take up a ton of table space which degrades query performance
    	$sql = "DELETE FROM missions_nfts WHERE mission_id = '".$mission_id."'";
    	if ($conn->query($sql) === TRUE) {
    	  //echo "Record deleted successfully";
    	} else {
    	  //echo "Error: " . $sql . "<br>" . $conn->error;
    	}
	
	  	// Delete Mission Consumables since they are unecessary after a mission is completed and take up a ton of table space which degrades query performance
    	$sql = "DELETE FROM missions_consumables WHERE mission_id = '".$mission_id."'";
    	if ($conn->query($sql) === TRUE) {
    	  //echo "Record deleted successfully";
    	} else {
    	  //echo "Error: " . $sql . "<br>" . $conn->error;
    	}
		*/
		
		$mission_result = array();
		$project = getProjectInfo($conn, $project_id);
		$mission_result["currency"] = $project["currency"];
		
		// If success, update balance and log credit transaction
		if($success == 1){
		    $random = 0;
		    $consumables = array();
		    $consumables = getConsumables($conn);
		    $consumable_ranges = array();
		    $consumable_ranges = getConsumableRanges($conn);
		    $random = rand(1, 100);
		    $consumable_id = 0;
		    foreach($consumable_ranges AS $id => $range){
		  	  foreach($range AS $start => $end){
		  		  if($random >= $start && $random <= $end){
		  			  $consumable_id = $id;
		  		  }
		  	  }
		    }
			updateAmount($conn, $_SESSION['userData']['user_id'], $consumable_id, 1);
			updateBalance($conn, $_SESSION['userData']['user_id'], $project_id, $reward);
			logCredit($conn, $_SESSION['userData']['user_id'], $reward, $project_id, 0, 0, $mission_id);
			$mission_result["status"] = "SUCCESS";
			$mission_result["consumable"] = strtolower(str_replace("%", "", str_replace(" ", "-", $consumables[$consumable_id])));
		}else if($success == 2){
			$mission_result["status"] = "FAILURE";
			$mission_result["consumable"] = "";
		}
		return $mission_result;
	}else{
		echo "No Session";
	}
}

// Retreat from mission, refund cost, and restore all consumable items. Remove mission, mission NFTs, mission consumables, and mission transaction history.
function retreatMission($conn, $mission_id, $quest_id){
	$cost = 0;
	$project_id = 0;
	$currency = "";
	
	// Verify that the mission for current user is still in progress
	$sql = "SELECT * FROM missions WHERE id = '".$mission_id."' AND status = '0' AND user_id = '".$_SESSION['userData']['user_id']."'";
	$result = $conn->query($sql);
	if ($result->num_rows > 0) {
		echo "Your Retreat was successful.\r\n\r\n";
		
	  	// output data of each row
	  	$sql = "DELETE FROM missions WHERE id = '".$mission_id."' AND user_id = '".$_SESSION['userData']['user_id']."'";
	  	if ($conn->query($sql) === TRUE) {
	  	  	//echo "Record deleted successfully";
	  	} else {
			// echo "Record was not deleted";
	  	}
	
	  	// Get quest cost, project id, and currency
	  	$sql = "SELECT title, extension, currency, cost, project_id FROM quests INNER JOIN projects ON projects.id = quests.project_id WHERE quests.id = '".$quest_id."'";
	  	$rm_title = ""; $rm_ext = "png";
	  	$result = $conn->query($sql);
	  	if ($result->num_rows > 0) {
	  	  // output data of each row
	  	  while($row = $result->fetch_assoc()) {
	  	    $cost = $row["cost"];
	  		$project_id = $row["project_id"];
	  		$currency = $row["currency"];
	  		$rm_title = $row["title"];
	  		$rm_ext   = $row["extension"];
	  	  }
	  	} else {
	  	  //echo "0 results";
	  	}
	
	  	// Restore mission cost if not zero
	  	if($cost != 0 && $project_id != 0){
	  		echo $cost." ".$currency." Refunded\r\n";
	  		updateBalance($conn, $_SESSION['userData']['user_id'], $project_id, $cost);
	  	}
	
	  	// Restore consumable items
	  	$rm_restored_items = array();
	  	$sql = "SELECT name, consumable_id FROM missions_consumables INNER JOIN consumables ON consumables.id = missions_consumables.consumable_id WHERE mission_id = '".$mission_id."'";
	  	$result = $conn->query($sql);
	  	if ($result->num_rows > 0) {
	  	  // output data of each row
	  	  while($row = $result->fetch_assoc()) {
	  		echo $row["name"]." Restored\r\n";
	  		$rm_restored_items[] = $row["name"];
	  	    updateAmount($conn, $_SESSION['userData']['user_id'], $row["consumable_id"], 1);
	  	  }
	  	} else {
	  	  //echo "0 results";
	  	}

	  	// Discord webhook — mission retreat
	  	$rm_username   = !empty($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : (!empty($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : 'Unknown');
	  	$rm_discord    = isset($_SESSION['userData']['discord_id']) ? $_SESSION['userData']['discord_id'] : '';
	  	$rm_avatar     = isset($_SESSION['userData']['avatar']) ? $_SESSION['userData']['avatar'] : '';
	  	$rm_avatar_url = ($rm_discord && $rm_avatar) ? avatar_url($rm_discord, $rm_avatar) : "";
	  	$rm_profile    = "https://skulliance.io/staking/profile.php?username=".urlencode($rm_username);
	  	$rm_slug       = strtolower(str_replace("'", "", str_replace(" ", "-", $rm_title)));
	  	$rm_image_url  = $rm_title ? "https://skulliance.io/staking/images/missions/".$rm_slug.".".$rm_ext : "";
	  	$rm_mention    = $rm_discord ? "<@".$rm_discord.">" : $rm_username;
	  	$rm_desc       = $rm_mention." has retreated from a mission.\n\n";
	  	$rm_desc      .= "📜 **Quest:** ".$rm_title."\n";
	  	if($cost > 0) $rm_desc .= "💰 **Refunded:** ".$cost." ".$currency."\n";
	  	if(!empty($rm_restored_items)) $rm_desc .= "🎒 **Items Restored:** ".implode(", ", $rm_restored_items);
	  	$rm_author = array("name" => $rm_username, "icon_url" => $rm_avatar_url, "url" => $rm_profile);
	  	discordmsg("🏳️ Mission Retreated", $rm_desc, $rm_image_url, "https://skulliance.io/staking/missions.php", "missions", $rm_avatar_url, "888888", $rm_author);

	  	// Delete Mission NFTs
    	$sql = "DELETE FROM missions_nfts WHERE mission_id = '".$mission_id."'";
    	if ($conn->query($sql) === TRUE) {
    	  //echo "Record deleted successfully";
    	} else {
    	  //echo "Error: " . $sql . "<br>" . $conn->error;
    	}
	
	  	// Delete Mission Consumables
    	$sql = "DELETE FROM missions_consumables WHERE mission_id = '".$mission_id."'";
    	if ($conn->query($sql) === TRUE) {
    	  //echo "Record deleted successfully";
    	} else {
    	  //echo "Error: " . $sql . "<br>" . $conn->error;
    	}

	  	// Delete Mission Transaction History
    	$sql = "DELETE FROM transactions WHERE mission_id = '".$mission_id."'";
    	if ($conn->query($sql) === TRUE) {
    	  //echo "Record deleted successfully";
    	} else {
    	  //echo "Error: " . $sql . "<br>" . $conn->error;
    	}
	} else {
	    echo "Your Retreat was unsuccessful.\r\n\r\nPlease refresh the webpage and try again.";
	}
}

// Get user amounts for all consumables
function getCurrentAmounts($conn){
	if(isset($_SESSION['userData']['user_id'])){
		$sql = "SELECT amount, name, consumables.id AS consumable_id FROM amounts INNER JOIN consumables ON amounts.consumable_id = consumables.id WHERE user_id = '".$_SESSION['userData']['user_id']."' ORDER BY consumables.id ASC";
		$result = $conn->query($sql);
	
		$consumables = array();
		if ($result->num_rows > 0) {
		  // output data of each row
		  while($row = $result->fetch_assoc()) {
		    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
	        $consumables[$row["consumable_id"]] = array();
			$consumables[$row["consumable_id"]]["name"] = $row["name"];
			$consumables[$row["consumable_id"]]["amount"] = $row["amount"];
		  }
		} else {
		  //echo "0 results";
		}
		return $consumables;
	}
}

// Get current amount for user for a specific consumable
function getCurrentAmount($conn, $user_id, $consumable_id){
	$user_id       = intval($user_id);
	$consumable_id = intval($consumable_id);
	$result = $conn->query("SELECT COALESCE(SUM(amount), 0) AS total FROM amounts WHERE user_id = $user_id AND consumable_id = $consumable_id");
	if ($result) return intval($result->fetch_assoc()['total']);
	return 0;
}

// Update specific user amount for a specific consumable
function updateAmount($conn, $user_id, $consumable_id, $subtotal){
	$user_id       = intval($user_id);
	$consumable_id = intval($consumable_id);
	$subtotal      = intval($subtotal);
	// Collapse duplicate rows: sum all amounts into the lowest-id row, delete the rest
	$agg = $conn->query("SELECT MIN(id) AS keep_id, COALESCE(SUM(amount), 0) AS total FROM amounts WHERE user_id = $user_id AND consumable_id = $consumable_id");
	if ($agg && ($row = $agg->fetch_assoc()) && $row['keep_id'] !== null) {
		$new_total = max(0, intval($row['total']) + $subtotal);
		$keep_id   = intval($row['keep_id']);
		$conn->query("UPDATE amounts SET amount = $new_total WHERE id = $keep_id");
		$conn->query("DELETE FROM amounts WHERE user_id = $user_id AND consumable_id = $consumable_id AND id != $keep_id");
	} else if ($subtotal > 0) {
		$conn->query("INSERT INTO amounts (amount, user_id, consumable_id) VALUES ($subtotal, $user_id, $consumable_id)");
	}
}

// Get consumable ranges for probability of rewards
function getConsumableRanges($conn){
	$sql = "SELECT id, rate FROM consumables ORDER BY rate ASC";
	$result = $conn->query($sql);
	
	$consumables = array();
	$total = 0;
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  $consumables[$row["id"]] = array();
     	  $consumables[$row["id"]][$total+1] = $row["rate"]+$total;
		  $total += $row["rate"];
	  }
	  return $consumables;
    }
}

// Get consumables ids and names
function getConsumables($conn){
	$sql = "SELECT id, name FROM consumables";
	$result = $conn->query($sql);
	
	$consumables = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  $consumables[$row["id"]] = $row["name"];
	  }
	  return $consumables;
    }
}

function getMissionConsumables($conn, $mission_id){
	$sql = "SELECT consumables.id AS consumable_id, name FROM consumables INNER JOIN missions_consumables ON consumables.id = missions_consumables.consumable_id WHERE missions_consumables.mission_id = '".$mission_id."' ORDER BY consumables.id ASC";
	$result = $conn->query($sql);
	
	$consumables = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  $consumables[$row["consumable_id"]] = $row["name"];
	  }
	  return $consumables;
    }
}

// Check if user already exists, if not... create them.
function checkUser($conn) {
	if(isset($_SESSION['userData']['discord_id'])){
		$sql = "SELECT id, discord_id, username FROM users WHERE discord_id='".$_SESSION['userData']['discord_id']."'";
		$result = $conn->query($sql);

		if ($result->num_rows > 0) {
		  // output data of each row
		  while($row = $result->fetch_assoc()) {
		    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
	    	$_SESSION['userData']['user_id'] = strval($row["id"]);
			updateUser($conn);
		  }
		} else {
		  //echo "0 results";
		  createUser ($conn, $_SESSION);
		}
	}
}

// Create a user that has visited the site for the first time.
function createUser($conn) {
	$cu_discord_id = preg_replace('/[^0-9]/', '', $_SESSION['userData']['discord_id']);
	$cu_avatar     = $conn->real_escape_string($_SESSION['userData']['avatar']);
	$cu_name       = $conn->real_escape_string($_SESSION['userData']['name']);
	$sql = "INSERT INTO users (discord_id, avatar, username)
	VALUES ('".$cu_discord_id."', '".$cu_avatar."', '".$cu_name."')";

	if ($conn->query($sql) !== TRUE) {
		/*
		 * A DUPLICATE HERE IS NOT AN ERROR, and since users.discord_id
		 * gained a UNIQUE index it is the expected outcome of a race:
		 * checkUser() SELECTs, finds nothing, and two simultaneous
		 * logins both arrive here. Before the index they both inserted
		 * and the account forked -- an identity bug that would surface
		 * weeks later as a lost streak. Now the loser fails, falls
		 * through, and the checkUser() below picks up the row the
		 * winner wrote. The race resolves to one account by itself.
		 *
		 * EVERYTHING ELSE IS WORTH KNOWING ABOUT. This branch used to be
		 * a commented-out echo, so a genuine failure -- a full disk, a
		 * dropped connection, a column that stopped accepting what we
		 * send it -- looked exactly like success and the player got a
		 * session with no account behind it. Logged, never echoed: this
		 * runs inside the OAuth callback, where output breaks the
		 * redirect and leaks whatever was printed.
		 */
		$cu_err = $conn->errno;
		if ($cu_err !== 1062) {          /* 1062 = duplicate key, i.e. the race */
			error_log('createUser: insert failed (' . $cu_err . ') ' . $conn->error);
		}
	}
	// Immediately check user to set session variable and prevent first run errors
	checkUser($conn);
	initializeBalances($conn);
}

// Get username
function getUsername($conn) {
	$sql = "SELECT username FROM users WHERE id='".$_SESSION['userData']['user_id']."'";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
		return $row["username"];
	  }
	} else {
	  //echo "0 results";
	}
}

// Get discord ID
function getDiscordID($conn) {
	$sql = "SELECT discord_id FROM users WHERE id='".$_SESSION['userData']['user_id']."'";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
		return $row["discord_id"];
	  }
	} else {
	  //echo "0 results";
	}
}

// Update user to maintain current username
function updateUser($conn) {
	$uu_name   = $conn->real_escape_string($_SESSION['userData']['name']);
	$uu_avatar = $conn->real_escape_string($_SESSION['userData']['avatar']);
	$sql = "UPDATE users SET username='".$uu_name."', avatar='".$uu_avatar."' WHERE id='".$_SESSION['userData']['user_id']."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

/*
 * Create address for user.
 *
 * $blockchain_id is last and defaults to 1 (Cardano), so every existing caller
 * is unchanged. An XRPL account goes in BOTH columns: stake_address because
 * getAllAddresses() reads that one and the verifier needs it, address because
 * on XRPL there is no separate payment address to distinguish it from -- the
 * account IS the address.
 */
function createAddress($conn, $stake_address, $address, $blockchain_id = 1, $method = null) {
	$stake_address = $conn->real_escape_string($stake_address);
	$address       = $conn->real_escape_string($address);
	/* HOW it was proved, because the paths differ: a Xaman link is read from
	   Xaman's API server-side, while a browser extension simply reports an
	   address. Recording it costs a column and makes the distinction
	   answerable later; not recording it makes it unrecoverable. */
	$m = ($method === null) ? "NULL" : "'".$conn->real_escape_string($method)."'";
	$sql = "INSERT INTO wallets (stake_address, address, user_id, blockchain_id, link_method)
	VALUES ('".$stake_address."', '".$address."', '".$_SESSION['userData']['user_id']."', '".(int)$blockchain_id."', ".$m.")";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Check user's Cardano address
/*
 * Link a stake address to the logged-in user, and SAY WHAT HAPPENED.
 *
 * This used to return nothing and do nothing when the stake address already
 * existed -- including when it belonged to a DIFFERENT account. The caller then
 * reported "Wallet connected!" regardless, so a wallet already claimed
 * elsewhere looked like a success and simply never appeared in the user's list.
 *
 * Returns: 'added' | 'exists_mine' | 'exists_other' | 'claimed' | 'no_session'
 * Both existing callers previously ignored the return, so adding one is safe.
 */
function checkAddress($conn, $stake_address, $address) {
	if(!isset($_SESSION['userData']['user_id'])) return 'no_session';

	$me = intval($_SESSION['userData']['user_id']);
	/*
	 * CARDANO ONLY, and this is not a theoretical guard.
	 *
	 * An XRPL r-address reached this function and was stored with
	 * blockchain_id 1, because createAddress() below is called without one
	 * and defaults to Cardano. The Cardano verifier then handed it to Koios
	 * every night, which answered
	 *
	 *   Failed to decode Bech32 string: Parse(Char(InvalidChar('i')))
	 *
	 * -- Ripple's base58 alphabet contains 'i' and bech32 does not -- four
	 * times, with a Discord alert each time. The row is not Cardano and can
	 * never become Cardano, so the place to stop it is where it arrives.
	 *
	 * A Cardano stake address is bech32 and begins stake1/addr1 (stake_test1
	 * and addr_test1 on testnet, allowed so a test wallet is not rejected
	 * with a confusing message).
	 */
	if (!preg_match('/^(stake|addr)(_test)?1[0-9a-z]{10,}$/i', trim((string)$stake_address)))
		return 'invalid';

	$stake_address = $conn->real_escape_string($stake_address);
	$sql = "SELECT id, user_id FROM wallets WHERE stake_address='".$stake_address."' LIMIT 1";
	$result = $conn->query($sql);

	if ($result && $result->num_rows > 0) {
		$row   = $result->fetch_assoc();
		$owner = intval($row['user_id']);
		if ($owner === $me) return 'exists_mine';
		// An orphaned row (no owner) would otherwise lock this wallet out of
		// every account forever, so claim it rather than refusing.
		if ($owner <= 0) {
			$conn->query("UPDATE wallets SET user_id='".$me."' WHERE id='".intval($row['id'])."'");
			return 'claimed';
		}
		return 'exists_other';
	}

	createAddress($conn, $stake_address, $address);
	return 'added';
}

// Get user wallet addresses
/*
 * ONE USER'S ADDRESSES ON ONE CHAIN.
 *
 * This was unscoped, and every caller is the CARDANO verifier -- so a user
 * with an XRPL wallet had their r-address handed to Koios, which answered
 *
 *   Failed to decode Bech32 string: Parse(Char(InvalidChar('i')))
 *
 * four times with a Discord alert each. Not the nightly cron: this is the
 * INTERACTIVE path, so it fired whenever that user connected or refreshed a
 * wallet, which is why the alert arrived in the middle of the day.
 *
 * Defaults to 1 so every existing caller keeps the behaviour it wanted --
 * they were all asking for Cardano, they just had no way to say so.
 */
function getAddresses($conn, $blockchain_id = 1) {
	$sql = "SELECT stake_address FROM wallets WHERE user_id='".$_SESSION['userData']['user_id']."'"
	     . " AND blockchain_id = ".(int)$blockchain_id;
	$result = $conn->query($sql);
	
    $addresses = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	$addresses[] = $row["stake_address"];
	  }
	} else {
	  //echo "0 results";
	}
	return $addresses;
}

// Get user wallet addresses based on discord ID
function getAddressesDiscord($conn) {
	/* DELIBERATELY NOT chain-scoped, unlike its neighbours. Its only caller
	   asks "does this person have a wallet at all", and an XRPL-only holder
	   does. Scoping it to Cardano would bounce them off the pages they just
	   linked a wallet to reach. */
	$sql = "SELECT stake_address FROM wallets INNER JOIN users ON wallets.user_id = users.id WHERE users.discord_id='".$_SESSION['userData']['discord_id']."'";
	$result = $conn->query($sql);
	
    $addresses = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	$addresses[] = $row["stake_address"];
	  }
	} else {
	  //echo "0 results";
	}
	return $addresses;
}

// Get all addresses 
/*
 * Addresses to verify, for one chain.
 *
 * A Cardano stake address and an XRPL account live in the same column and are
 * told apart by wallets.blockchain_id -- handing either verifier the other
 * chain's addresses would produce a pass where every lookup fails, which
 * reads as "everybody sold everything".
 *
 * Defaults to 1 so the existing cron is unchanged.
 */
/*
 * $blockchain_id MAY BE A LIST, and that exists for the EVM chains.
 *
 * An address on Robinhood Chain IS an address on Polygon -- same keypair,
 * same string, and a browser wallet reports it identically. A player who
 * linked MetaMask for Danketsu has already given us the address that will
 * hold their PERPs, so scoping the Robinhood pass strictly to its own
 * blockchain_id would make every one of them connect the identical wallet
 * a second time, on mint day, or read as holding nothing.
 *
 * So the EVM passes ask for every EVM chain's wallets and stamp the rows
 * they write with their own chain -- see $chain_id in verifyNFTsPolygon().
 * Nothing about the single-chain callers changes: an int still means one
 * chain.
 *
 * NOT A UNION ACROSS ALL CHAINS. A Cardano stake address is not an EVM
 * address and feeding one to an eth_call is a wasted round trip at best;
 * the caller names the chains it can actually read.
 */
function getAllAddresses($conn, $blockchain_id = 1){
	$ids = array();
	foreach ((array)$blockchain_id as $one) { $one = (int)$one; if ($one > 0) $ids[$one] = 1; }
	if (!$ids) $ids = array(1 => 1);
	$bc = implode(',', array_keys($ids));
	$sql = "
		-- Active users: logged in within the last month
		SELECT DISTINCT w.stake_address FROM wallets w
		JOIN users u ON u.id = w.user_id
		WHERE w.blockchain_id IN ($bc) AND u.last_login >= NOW() - INTERVAL 1 MONTH

		UNION

		-- Always include Diamond Skull owners (collection_id = 16) regardless of last login
		SELECT DISTINCT w.stake_address FROM wallets w
		JOIN nfts n ON n.user_id = w.user_id
		WHERE w.blockchain_id IN ($bc) AND n.collection_id = 16

		UNION

		-- Always include owners of NFTs delegated to any Diamond Skull regardless of last login
		-- (Diamond Skulls are Cardano; these legs simply find nobody on another chain,
		--  which is correct rather than something to special-case.)
		SELECT DISTINCT w.stake_address FROM wallets w
		JOIN nfts n ON n.user_id = w.user_id
		JOIN diamond_skulls ds ON ds.nft_id = n.id
		WHERE w.blockchain_id IN ($bc)
	";
	$result = $conn->query($sql);

	$addresses = array();
	if ($result->num_rows > 0) {
	  while($row = $result->fetch_assoc()) {
    	$addresses[] = $row["stake_address"];
	  }
	}
	return $addresses;
}

// Get all collection policies
function getPolicies($conn){
	$sql = "SELECT policy FROM collections";
	$result = $conn->query($sql);
	
    $policies = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	$policies[] = $row["policy"];
	  }
	} else {
	  //echo "0 results";
	}
	return $policies;
}

// Get collection id
function getCollectionId($conn, $policy){
	$policy = $conn->real_escape_string($policy);
	$sql = "SELECT id FROM collections WHERE policy='".$policy."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	return $row["id"];
	  }
	} else {
	  //echo "0 results";
	}
}

// Get all collection policies and ids
/*
 * One setting off the blockchains row, with a fallback.
 *
 * The node and the IPFS gateway live in the database rather than in code so a
 * flaky endpoint can be swapped without a deploy -- point api_base at another
 * cluster and the next cron pass uses it. Falls back if the table does not
 * exist yet, so code deployed ahead of the migration still runs.
 */
function getChainSetting($conn, $blockchain_id, $field, $default = '') {
	$ok = array('api_base' => 1, 'explorer_nft' => 1, 'ipfs_gateway' => 1, 'marketplace_url' => 1);
	if (!isset($ok[$field])) return $default;
	$res = @$conn->query("SELECT `$field` FROM blockchains WHERE id = ".(int)$blockchain_id." LIMIT 1");
	if (!$res || !$res->num_rows) return $default;
	$row = $res->fetch_assoc();
	return ($row[$field] === null || $row[$field] === '') ? $default : $row[$field];
}

/* Collection lookup for one chain. An XRPL pass matching a Cardano policy is
   impossible in practice but the scope costs nothing and makes it impossible
   by construction. 0 means every chain, for callers that want the lot. */
function getCollectionIDs($conn, $blockchain_id = 0){
	$where = $blockchain_id ? " WHERE blockchain_id = ".(int)$blockchain_id : "";
	$sql = "SELECT id, policy FROM collections".$where;
	$result = $conn->query($sql);
	
	$collections = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	$collections[$row["policy"]] = $row["id"];
	  }
	} else {
	  //echo "0 results";
	}
	return $collections;
}

// Create NFT
/*
 * $blockchain_id is last and defaults to 1 (Cardano) so every existing caller
 * is untouched -- but it has to exist, because nfts.blockchain_id has DEFAULT 1
 * and an XRPL row inserted without it would quietly claim to be Cardano. That
 * is the kind of wrong that never errors and is found months later by a query
 * that returns the wrong chain's assets.
 */
function createNFT($conn, $asset_id, $asset_name, $name, $ipfs, $collection_id, $user_id, $blockchain_id = 1){
	$sql = "INSERT INTO nfts (asset_id, asset_name, name, ipfs, collection_id, user_id, blockchain_id)
	VALUES ('".$asset_id."', '".mysqli_real_escape_string($conn, $asset_name)."', '".mysqli_real_escape_string($conn, $name)."', '".$ipfs."', '".$collection_id."', '".$user_id."', '".(int)$blockchain_id."')";
	if ($conn->query($sql) === TRUE) {
  	  $last_id = $conn->insert_id;
  	  return $last_id;
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	  return false;
	}
}

/*
 * Repair a row whose metadata never resolved.
 *
 * processNFT() writes name and ipfs exactly once, at createNFT(). When the
 * gateways were having a bad minute the row was created with the synthesised
 * "XRPL #<serial>" name and no image, and nothing ever went back for it --
 * the image cache could not help either, because it caches a CID and there
 * was no CID to cache. This is what goes back for it.
 *
 * Name only moves when there is something better to write; the caller
 * already refuses to call this with a fallback. The image is allowed to stay
 * empty, because plenty of NFTs legitimately have none.
 */
/*
 * TWO FAULTS MADE THIS A NO-OP FOR MOST OF WHAT CALLS IT, and neither one
 * reported anything -- the callers count a repair and log the number.
 *
 *   1. THE CHAIN WAS HARDCODED. The WHERE pinned blockchain_id to XRPL
 *      while THREE crawls call this: verify-xrpl.php, verify-solana.php and
 *      verify-polygon.php (which Robinhood Chain reuses, as chain 5). On
 *      those other three the UPDATE matched nothing at all, so every row
 *      whose image failed to read on the night it first appeared kept an
 *      empty ipfs forever and the repair written for it had never once
 *      worked. The crawls had already SPENT the network calls to fetch the
 *      document. $blockchain_id defaults to XRPL so the original caller is
 *      unchanged.
 *
 *   2. IT ONLY UNDERSTOOD ipfs:// IMAGES. processNFT() handles four shapes
 *      -- an inline SVG, an absolute https URL, an ipfs:// URI, a bare CID
 *      -- each branch there because of a real poisoned column. This had
 *      only the third, and wrote NOTHING for the other three, so repairing
 *      an https-hosted image was a no-op even on XRPL. It shares
 *      nft_image_column() with nothing else yet, but the harness pins the
 *      two together.
 *
 * The name still only moves when there is something better to write; the
 * caller already refuses to call this with a fallback. The image is allowed
 * to stay empty, because plenty of NFTs legitimately have none.
 */
function updateNFTMetadata($conn, $asset_id, $name, $ipfs, $blockchain_id = null) {
	if ($blockchain_id === null) $blockchain_id = XRPL_CHAIN_ID;
	$asset_id = $conn->real_escape_string($asset_id);
	$name     = $conn->real_escape_string($name);
	$cid = function_exists('nft_image_column')
		? nft_image_column($ipfs)
		/* lib/nft-metadata-lib.php is not loaded on every entry point, and a
		   repair is not worth a fatal: the old single shape is the floor. */
		: (($ipfs !== '' && strpos($ipfs, 'ipfs://') === 0) ? substr($ipfs, 7) : '');
	$cid = $conn->real_escape_string($cid);
	$set = "name = '".$name."'";
	if ($cid !== '') $set .= ", ipfs = '".$cid."'";
	return (bool)$conn->query("UPDATE nfts SET ".$set."
	               WHERE asset_id = '".$asset_id."'
	                 AND blockchain_id = ".(int)$blockchain_id);
}

// Update NFT for user
function updateNFT($conn, $asset_id, $user_id) {
	$sql = "UPDATE nfts SET user_id='".$user_id."' WHERE asset_id='".$asset_id."' AND user_id = '0' ORDER BY created_date LIMIT 1";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Force-update NFT ownership regardless of current owner — used for Diamond Skull NFTs
// which are never zeroed by removeUsers to avoid the circular dependency in getAllAddresses Leg 2.
function forceUpdateNFT($conn, $asset_id, $user_id) {
	$asset_id = $conn->real_escape_string($asset_id);
	$user_id  = intval($user_id);
	$conn->query("UPDATE nfts SET user_id='$user_id' WHERE asset_id='$asset_id' LIMIT 1");
}

// Zero out protected NFTs (Diamond Skulls + delegated) whose owner's wallet was
// processed this verification run but the NFT was not found in any wallet.
// This closes the gap left by never zeroing protected NFTs: if a skull or
// delegated NFT was sold/moved to an unregistered wallet, we detect it here.
function cleanupOrphanedProtectedNFTs($conn, $addresses, $nft_owners) {
    if (empty($addresses)) return;

    // Resolve stake addresses to user_ids for the processed wallets
    $addr_safe = array_map([$conn, 'real_escape_string'], $addresses);
    $addr_list = "'" . implode("','", $addr_safe) . "'";
    $uid_res = $conn->query("SELECT DISTINCT user_id FROM wallets WHERE stake_address IN ($addr_list) AND user_id != 0");
    if (!$uid_res || $uid_res->num_rows === 0) return;
    $processed_uids = [];
    while ($row = $uid_res->fetch_assoc()) $processed_uids[] = intval($row['user_id']);
    $uid_list = implode(',', $processed_uids);

    // Get all protected NFTs currently owned by processed users
    $result = $conn->query("
        SELECT n.id, n.asset_id, n.user_id
        FROM nfts n
        WHERE n.user_id IN ($uid_list)
          AND n.user_id != 0
          AND (
              n.collection_id = 16
              OR EXISTS (SELECT 1 FROM diamond_skulls ds WHERE ds.nft_id = n.id)
          )
    ");
    if (!$result) return;

    // Any protected NFT whose user_id-asset_id pair wasn't confirmed during
    // this run means the NFT was not found in any processed wallet — zero it.
    $to_zero = [];
    while ($row = $result->fetch_assoc()) {
        $key = $row['user_id'] . '-' . $row['asset_id'];
        if (!in_array($key, $nft_owners)) {
            $to_zero[] = intval($row['id']);
        }
    }

    if (!empty($to_zero)) {
        $ids = implode(',', $to_zero);
        $conn->query("UPDATE nfts SET user_id = 0 WHERE id IN ($ids)");
    }
}

// Check if NFT is already owned by user
function checkNFTOwner($conn, $asset_id, $user_id){
	$sql = "SELECT ipfs FROM nfts WHERE asset_id='".$asset_id."' AND user_id = '".$user_id."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  return true;
	} else {
	  //echo "0 results";
	  return false;
	}
}

// Generate array of concatenated user ids and asset ids to reduce db queries
function getNFTOwners($conn){
	$sql = "SELECT asset_id, user_id FROM nfts WHERE user_id != '0'";
	$result = $conn->query($sql);
	
    $nft_owners = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	$nft_owners[] = $row["user_id"]."-".$row["asset_id"];
	  }
	} else {
	  //echo "0 results";
	}
	return $nft_owners;
}

// Check if available NFT
function checkAvailableNFT($conn, $asset_id){
	$sql = "SELECT user_id FROM nfts WHERE asset_id='".$asset_id."' AND user_id = '0' LIMIT 1";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  return true;
	} else {
	  //echo "0 results";
	  return false;
	}
}

/*
 * Remove NFT user ids in preparation for a cron verification pass.
 *
 * SCOPED TO ONE CHAIN, and that is not optional. This clears ownership for
 * everyone about to be re-verified and relies on the verifier putting it all
 * back. With two chains verifying in separate passes, an unscoped clear means
 * the Cardano run zeroes every XRPL row and nothing ever restores them: every
 * XRPL holder silently loses their staking overnight, with no error anywhere.
 *
 * Defaults to 1 so the existing Cardano cron is unchanged by this parameter
 * existing. See multichain.md §5a.
 */
function removeUsers($conn, $blockchain_id = 1){
	// Only clear NFT ownership for users who are about to be re-verified:
	// active users (logged in within last month), Diamond Skull owners, and delegators.
	// Inactive users retain their NFT associations for leaderboard history.
	// Derived table wrapper required because legs 2+3 reference nfts, the table being updated.
	$bc = (int)$blockchain_id;
	$sql = "
		UPDATE nfts SET user_id = 0
		WHERE blockchain_id = $bc
		AND collection_id != 16
		AND id NOT IN (SELECT nft_id FROM diamond_skulls)
		AND user_id IN (
			SELECT user_id FROM (
				SELECT id AS user_id FROM users
				WHERE last_login >= NOW() - INTERVAL 1 MONTH

				UNION

				SELECT DISTINCT user_id FROM nfts
				WHERE collection_id = 16

				UNION

				SELECT DISTINCT n.user_id FROM nfts n
				JOIN diamond_skulls ds ON ds.nft_id = n.id
			) AS active_users
		)
	";

	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Remove specific user from their NFTs
/*
 * Clear one user's NFT ownership before re-verifying THEM, which is what a
 * wallet connect does.
 *
 * SCOPED TO ONE CHAIN, for the same reason removeUsers() is -- and this one is
 * worse, because it fires interactively rather than nightly. Unscoped, somebody
 * connecting a Cardano wallet would have their XRPL NFTs zeroed by a pass that
 * only re-verifies Cardano, and nothing would put them back until the next
 * night. Defaults to 1 so existing callers are unchanged.
 */
function removeUser($conn, $user_id, $blockchain_id = 1){
	/*
	 * SAY THAT OWNERSHIP IS IN FLIGHT, here rather than at the call sites.
	 *
	 * Same hazard as the nightly pass and the same cost -- skulliance.php
	 * reads this table on my-nfts.php and dashboard.php and deletes the
	 * Discord roles it cannot justify, so anything reading between this
	 * UPDATE and the verifyNFTs() that restores it decides from an empty
	 * answer. Shorter than the cron's window and scoped to one person, but
	 * it fires INTERACTIVELY: a wallet connect is slow enough that an
	 * impatient refresh lands inside it, and the refresh is a second
	 * request that reads what this one has just cleared.
	 *
	 * IN THE FUNCTION, because there are six call sites across five files
	 * and the next one will not remember. skl_verify_window_open()
	 * registers a shutdown close, so the window ends with the request even
	 * if the restore throws -- and the three-hour expiry catches the rest.
	 *
	 * The callers that restore immediately close it explicitly, so the
	 * window is a few seconds rather than the rest of the page.
	 */
	require_once __DIR__ . '/lib/verify-window.php';
	skl_verify_window_open();
	$sql = "UPDATE nfts set	user_id = 0 WHERE user_id = '".$user_id."'
	        AND blockchain_id = '".(int)$blockchain_id."'";
	
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Render IPFS
// Fetch and cache a single NFT image from IPFS if not already locally cached.
// Returns true if the image is now cached, false on failure.
function ensureNFTImageCached($ipfs, $collection_id, $project_id) {
    if (empty($ipfs) || $project_id <= 0) return false;
    if (str_contains($ipfs, 'data:image/svg+xml;base64')) return true; // inline, no file needed

    $dir = __DIR__ . '/images/nfts/' . intval($project_id) . '/' . intval($collection_id) . '/';
    $md5 = md5($ipfs);

    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    if (!empty(glob($dir . $md5 . '.*'))) return true; // already cached

    $clean = preg_replace('#^ipfs/#', '', $ipfs);
    /* ONE list, in lib/ipfs-gateways.php. ORDER MATTERS HERE: this walks
     * them in turn at a 25s timeout each, where lib/image-cache-lib.php
     * races. Only ajax/merch-debug.php calls this, which is why nobody
     * noticed it spending 100 seconds to fail. */
    require_once __DIR__ . '/lib/ipfs-gateways.php';
    $gateways = ipfs_gateways();

    foreach ($gateways as $gw) {
        $ch = curl_init($gw . $clean);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt($ch, CURLOPT_TIMEOUT, 25);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['User-Agent: Mozilla/5.0']);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ct   = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        if ($body === false || $code <= 0 || $code >= 400) continue;

        $mime    = trim(explode(';', $ct)[0]);
        $ext_map = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/svg+xml' => 'svg', 'image/webp' => 'webp', 'image/gif' => 'gif'];
        $ext     = $ext_map[$mime] ?? 'jpg';

        if (file_put_contents($dir . $md5 . '.' . $ext, $body) !== false) return true;
    }
    return false;
}

/*
 * WHERE TO SEND SOMEBODY TO LOOK AT THEIR NFT.
 *
 * pool.pm was hardcoded everywhere, which is right for Cardano and a dead
 * link for an XRPL NFTokenID -- the first XRPL holder's whole showcase
 * pointed at a Cardano explorer that has never heard of any of it.
 *
 * The blockchains table already has explorer_nft as a printf template for
 * exactly this, so it is read from there and cached for the request. One
 * query per page rather than one per NFT: this is called inside a render
 * loop, and a query per tile is how a gallery page gets slow.
 *
 * The hardcoded defaults are the answer when the column is empty, so this
 * never returns a broken href even on a database that predates the column.
 */
/**
 * Where to buy or sell one of these, by chain.
 *
 * SEPARATE FROM THE EXPLORER because they answer different questions: one
 * proves the thing exists, the other offers it for sale.
 *
 * The panel used to build this itself and hardcoded xrp.cafe -- though it was
 * guarded on marketplace_slug, which Cardano collections do not carry, so
 * nobody was ever sent to the wrong marketplace. The effect was quieter: a
 * Cardano holder simply never saw a Marketplace link at all.
 *
 * Cardano keys on the POLICY, which is what wayup addresses a collection by
 * and what a collector checks a listing against. XRPL keys on the slug it was
 * given. Anything else returns '' and the link is simply not drawn, which is
 * the honest answer for a chain whose marketplace nobody has told us about.
 */
function nftMarketUrl($blockchain_id, $policy = '', $slug = '') {
	$bid = (int) $blockchain_id;
	if ($bid === 1) {
		$policy = preg_replace('/[^0-9a-fA-F]/', '', (string) $policy);
		return $policy !== '' ? 'https://www.wayup.io/collection/' . $policy : '';
	}
	if ($bid === 2) {
		$slug = trim((string) $slug);
		return $slug !== '' ? 'https://xrp.cafe/collection/' . rawurlencode($slug) : '';
	}
	return '';
}

function nftExplorerUrl($conn, $asset_id, $blockchain_id = 1) {
	static $tpl = null;
	if ($tpl === null) {
		$tpl = array(1 => 'https://pool.pm/%s', 2 => 'https://xrp.cafe/nft/%s');
		$r = @$conn->query("SELECT id, explorer_nft FROM blockchains WHERE explorer_nft <> ''");
		while ($r && $row = $r->fetch_assoc()) {
			if (strpos($row['explorer_nft'], '%s') !== false)
				$tpl[(int)$row['id']] = $row['explorer_nft'];
		}
	}
	$bid = (int)$blockchain_id;
	/*
	 * A POLYGON ASSET ID IS TWO THINGS, and a one-placeholder template
	 * cannot express it. nfts.asset_id holds 'contract:tokenId' (the
	 * token id alone is unique only within its contract) and OpenSea
	 * wants them as separate path segments, so this is built rather than
	 * substituted. A template in blockchains.explorer_nft still wins, for
	 * the reason that column exists.
	 */
	/*
	 * EVERY EVM CHAIN HAS THE TWO-PART PROBLEM, not only Polygon, and
	 * Robinhood Chain found that out the expensive way: its blockchains
	 * row carries explorer_nft = '.../token/%s', which is the COLLECTION
	 * page, so every PERPs token linked to
	 * robinhoodchain.blockscout.com/token/0xabc%3A12 -- a dead page built
	 * out of a URL-encoded colon.
	 *
	 * /item/polygon/, not /assets/matic/. The old shape still works by
	 * redirect, but a redirect is a round trip and the canonical form is
	 * what OpenSea serves today -- verified by loading the old one and
	 * watching it land on the new. Blockscout's instance URL was read off
	 * the live explorer for the PERPs test mint.
	 */
	$evm_item = array(
		POLYGON_CHAIN_ID   => 'https://opensea.io/item/polygon/',
		ROBINHOOD_CHAIN_ID => 'https://robinhoodchain.blockscout.com/token/',
	);
	/*
	 * AND THE BUILT-IN WINS HERE, where it used to defer to the column.
	 * A one-placeholder template cannot address a two-part id at all, so
	 * deferring to it was never an override, only a broken link -- which
	 * is exactly what chain 5 shipped with. The column still decides for
	 * every chain whose asset id is one thing.
	 */
	if (isset($evm_item[$bid])) {
		$p = explode(':', (string)$asset_id, 2);
		if (count($p) === 2 && $p[0] !== '' && $p[1] !== '') {
			$mid = $bid === ROBINHOOD_CHAIN_ID ? '/instance/' : '/';
			return $evm_item[$bid] . rawurlencode($p[0]) . $mid . rawurlencode($p[1]);
		}
		/* NOTHING, not a Cardano link. An asset id with no colon on an EVM
		   chain is a bad row, and the fall-through below would send it to
		   pool.pm. Gating this branch on the colon instead of the chain
		   put it back there for one commit; the polygon harness caught it. */
		return '';
	}
	$t = isset($tpl[$bid]) ? $tpl[$bid] : $tpl[1];
	/* str_replace, not sprintf: the template comes from a database column, and
	   a stray '%' in one is a ValueError in PHP 8 -- a broken page instead of
	   a broken link. */
	return str_replace('%s', rawurlencode($asset_id), $t);
}

/*
 * And where to send them to look at the WALLET. Not a template column,
 * because there is no explorer_account and adding one would be a migration
 * to run in the middle of an incident -- these are the two we support.
 */
/*
 * MARKETPLACE LINK FOR A COLLECTION ROW, so somebody who likes a reward rate
 * can go and buy into it.
 *
 * Cardano keys on the policy id, which IS the marketplace's identifier.
 * XRPL does not work that way: xrp.cafe addresses a collection by a SLUG the
 * artist chose ("bootlegs"), which cannot be derived from issuer:taxon --
 * there is no lookup for it in their API either way round. So the slug is
 * stored on the row, and when it is absent this falls back to the artist's
 * xrp.cafe profile, which is a real page listing their work rather than a
 * guess at a URL.
 *
 * Returns '' when there is nothing safe to link to, and the caller renders
 * plain text -- the same choice the Cardano path already made for a
 * malformed policy, because a dead link reads as a broken platform while
 * plain text reads as missing data.
 */
/**
 * WHICH MARKETPLACE, AND WHICH IDENTIFIER. Two different questions, and
 * they were tangled together.
 *
 * The MARKETPLACE is a property of the CHAIN -- wayup for Cardano,
 * xrp.cafe for XRPL, Tensor for Solana -- and it now lives in
 * blockchains.marketplace_url beside explorer_nft, which is the same kind
 * of thing and already a column. That split was accidental: explorer_nft
 * got one and this did not, so switching marketplace was a deploy. Now it
 * is an edit, which matters the day a marketplace goes down.
 *
 * The IDENTIFIER is a property of the COLLECTION. Cardano and Solana use
 * the on-chain id itself. XRPL does NOT: xrp.cafe addresses a collection
 * by an artist-chosen slug ("bootlegs", "moneyhorse", "vipasana") that
 * cannot be derived from issuer:taxon in either direction, which is why
 * collections.marketplace_slug exists and why twenty-one of them had to
 * be hunted by hand. Those are four different values on four collections
 * of the same chain, so the slug can never move to the chain row.
 *
 * Rule: prefer the slug, fall back to the on-chain id, and validate the
 * id per chain -- a malformed one produces a dead link, and a dead link
 * reads as a broken platform where plain text reads as missing data.
 *
 * $conn is optional and last so no existing call site changes. Without it
 * the built-in templates below apply, which are the values the three
 * chains shipped with.
 */
function collectionMarketUrl($policy, $blockchain_id = 1, $slug = null, $conn = null) {
	static $builtin = array(
		1 => 'https://www.wayup.io/collection/%s',
		2 => 'https://xrp.cafe/collection/%s',
		3 => 'https://www.tensor.trade/trade/%s',
		/* OpenSea addresses a collection by ITS OWN slug, never by the
		   contract -- see the Polygon branch below for what happens
		   without one. */
		4 => 'https://opensea.io/collection/%s',
		/* Robinhood Chain collections ARE on OpenSea -- the PERPs test
		   mint is opensea.io/collection/perps-test-mint -- so the same
		   slug template applies. The no-slug fallback below is
		   Blockscout rather than Rarible, which does not index this
		   chain. */
		5 => 'https://opensea.io/collection/%s',
	);
	$bid    = (int)$blockchain_id;
	$policy = trim((string)$policy);
	$slug   = trim((string)$slug);

	$tpl = isset($builtin[$bid]) ? $builtin[$bid] : '';
	if ($conn !== null) {
		$fromdb = getChainSetting($conn, $bid, 'marketplace_url', '');
		if ($fromdb !== '' && strpos($fromdb, '%s') !== false) $tpl = $fromdb;
	}
	if ($tpl === '') return '';

	/* str_replace, not sprintf: the template comes from a database column
	   and a stray '%' in one is a ValueError in PHP 8 -- a broken page
	   instead of a broken link. Same reasoning as nftExplorerUrl(). */
	$link = function($id) use ($tpl) { return str_replace('%s', rawurlencode($id), $tpl); };

	/*
	 * A SLUG ONLY APPLIES WHERE THE MARKETPLACE ACCEPTS ONE.
	 *
	 * xrp.cafe addresses a collection by an artist-chosen slug and
	 * Tensor takes either a slug or the collection address, so on those
	 * two a slug is the better identifier. WAYUP ADDRESSES BY POLICY AND
	 * NOTHING ELSE -- a slug there produces wayup.io/collection/<slug>,
	 * which is a dead link.
	 *
	 * The pre-refactor code had this right by accident, because each
	 * chain had its own branch and the Cardano one simply never looked
	 * at the slug. Flattening them into one template made the slug apply
	 * everywhere, which is a trap rather than a feature: no Cardano
	 * collection has a slug today (checked -- all 263 live links are
	 * 56-hex policies), so it would sit latent until somebody filled the
	 * field in and quietly broke that collection's link.
	 */
	$slug_chains = array(XRPL_CHAIN_ID => 1, SOLANA_CHAIN_ID => 1, POLYGON_CHAIN_ID => 1,
	                     ROBINHOOD_CHAIN_ID => 1);
	if (isset($slug_chains[$bid]) && $slug !== ''
	    && preg_match('/^[a-z0-9][a-z0-9._-]{0,63}$/i', $slug)) return $link($slug);

	if ($bid === XRPL_CHAIN_ID) {
		/* No slug: not every collection on the ledger has a marketplace
		   page -- two of the first twenty-one did not. The issuer's
		   profile is the nearest honest thing, and it is chain-specific
		   enough that no template can express it. */
		$issuer = strpos($policy, ':') !== false ? strstr($policy, ':', true) : '';
		if (preg_match('/^r[1-9A-HJ-NP-Za-km-z]{24,34}$/', $issuer))
			return 'https://xrp.cafe/profile/' . rawurlencode($issuer);
		return '';
	}
	if ($bid === POLYGON_CHAIN_ID) {
		/*
		 * No slug: OpenSea addresses a collection ONLY by its own slug,
		 * so feeding it a contract address produces a dead link -- the
		 * wayup trap again. Rarible addresses by contract and works
		 * without one (verified against Danketsu), so it is the nearest
		 * honest thing, exactly as the issuer profile is on XRPL.
		 */
		$c = strtolower(trim($policy));
		return preg_match('/^0x[0-9a-f]{40}$/', $c)
			? 'https://rarible.com/collection/polygon/' . rawurlencode($c) . '/items' : '';
	}
	if ($bid === ROBINHOOD_CHAIN_ID) {
		/* No slug: Blockscout's token page, which is the collection, and
		   the only place on this chain that addresses one by contract.
		   Same choice as Polygon's Rarible fallback and for the same
		   reason -- OpenSea knows a collection only by its own slug. */
		$c = strtolower(trim($policy));
		return preg_match('/^0x[0-9a-f]{40}$/', $c)
			? 'https://robinhoodchain.blockscout.com/token/' . rawurlencode($c) : '';
	}
	if ($bid === SOLANA_CHAIN_ID) {
		/* Validated by DECODING: base58 carries no checksum, so a
		   truncated address is still legal-looking. */
		if (function_exists('sol_base58_decode')) {
			if (strlen(sol_base58_decode($policy)) === 32) return $link($policy);
			return '';
		}
		return preg_match('/^[1-9A-HJ-NP-Za-km-z]{32,44}$/', $policy) ? $link($policy) : '';
	}
	/* Cardano: 56 hex characters, or nothing. */
	return preg_match('/^[0-9a-f]{56}$/i', $policy) ? $link($policy) : '';
}

function accountExplorerUrl($address, $blockchain_id = 1) {
	/* A chain each, and no silent default to Cardano: pool.pm given a
	   Solana address renders a "not found" page, which reads as the
	   platform having lost somebody's wallet rather than as a wrong link. */
	if ((int)$blockchain_id === SOLANA_CHAIN_ID)
		return 'https://solscan.io/account/' . rawurlencode($address);
	if ((int)$blockchain_id === POLYGON_CHAIN_ID)
		return 'https://polygonscan.com/address/' . rawurlencode($address);
	/* Robinhood Chain runs a Blockscout instance; there is no Etherscan
	   for it. Without this branch a PERPs holder's own wallet link went to
	   pool.pm -- the Cardano fall-through this function's header warns
	   about, reading as the platform having lost their wallet. */
	if ((int)$blockchain_id === ROBINHOOD_CHAIN_ID)
		return 'https://robinhoodchain.blockscout.com/address/' . rawurlencode($address);
	return ((int)$blockchain_id === XRPL_CHAIN_ID)
		? 'https://bithomp.com/en/explorer/' . rawurlencode($address)
		: 'https://pool.pm/' . rawurlencode($address);
}

function getIPFS($ipfs, $collection_id, $project_id = 0){
	if(str_contains($ipfs, "data:image/svg+xml;base64")){
		return $ipfs;
	}
	/*
	 * An absolute URL is the picture, not a CID to hang off a gateway.
	 *
	 * nfts.ipfs holds a bare CID for every Cardano and XRPL row, and a whole
	 * https URL for a collection that hosts its art itself (Solana's OMEN
	 * serves from omenati.com). Checked BEFORE the local-cache lookup would
	 * be wrong -- the cache keys on md5($ipfs), which works for either form,
	 * so the cached copy still wins when there is one and this is only the
	 * fallback. See processNFT() in verify.php for the other half.
	 */
	$ipfs_is_url = (bool)preg_match('~^https?://~i', (string)$ipfs);
	// Check for locally cached image first
	if($project_id > 0){
		$matches = glob(__DIR__ . '/images/nfts/' . $project_id . '/' . $collection_id . '/' . md5($ipfs) . '.*');
		if(!empty($matches)){
			$ext = pathinfo($matches[0], PATHINFO_EXTENSION);
			// mtime cache-buster so a re-uploaded image (same path, same ext)
			// doesn't get masked by the browser's prior cached copy.
			$mtime = @filemtime($matches[0]);
			$bust = $mtime ? '?v=' . $mtime : '';
			return '/staking/images/nfts/' . $project_id . '/' . $collection_id . '/' . md5($ipfs) . '.' . $ext . $bust;
		}
	}
	/*
	 * Fall back to a public IPFS gateway.
	 *
	 * NOT ipfs.io. It answers 429 for this server's IP, and so does
	 * dweb.link -- same operator -- so the fallback was a GUARANTEED broken
	 * image for anything not yet cached. That is invisible for Cardano,
	 * where everything was cached years ago, and it is the entire first
	 * impression for a new XRPL holder: measured on the first one's twenty
	 * NFTs, ipfs.io and dweb.link 429, cloudflare-ipfs is dead, and Pinata
	 * served every one.
	 *
	 * This is a STOPGAP until image-cache.php stores the file locally, which
	 * is what the browser should be hitting. The constant is overridable in
	 * credentials/ so a gateway going bad is a config change, not a deploy.
	 */
	if($ipfs_is_url){
		return $ipfs;
	}
	$ipfs = str_replace("ipfs/", "", $ipfs);
	return IPFS_FALLBACK_GATEWAY . $ipfs;
}

// Render IPFS
function renderIPFS($ipfs, $collection_id, $ipfs_format, $icon=false, $nft_id=0){
	$class = "";
	if($icon){
		$class = "class='icon' ";
	}
	if(!str_contains($ipfs, "data:image/svg+xml;base64")){
		$ipfs = str_replace("ipfs/", "", $ipfs);
	}
	// When nft_id is known, swap the direct skull-fallback for a self-heal call
	// that kicks the cache script, swaps in the newly-cached local image on
	// success, and falls back to the skull icon if caching fails.
	$on_error = $nft_id > 0
		? "healNFT(this, ".intval($nft_id).");"
		: "this.src=\"/staking/icons/skull.png\";";
	$style = ($collection_id == 260) ? "style='min-height:165px' " : "";
	$nft_id_attr = $nft_id > 0 ? "data-nft-id='".intval($nft_id)."' " : "";
	return "<span class='nft-image'><img ".$style.$class.$nft_id_attr."loading='lazy' onError='".$on_error."' src='".$ipfs_format."'/></span>";
}

// Get NFTs associated with a Diamond Skull
function getDiamondSkullNFTs($conn, $diamond_skull_id, $project_id, $projects, $project_names){
	$sql = "SELECT nfts.id AS nfts_id, asset_name, nfts.name AS nfts_name, ipfs, collections.id AS collection_id, projects.name AS project_name, nfts.user_id AS user_id, users.username AS username, rate FROM diamond_skulls INNER JOIN nfts ON nfts.id = diamond_skulls.nft_id INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON collections.project_id = projects.id JOIN users ON users.id = nfts.user_id WHERE diamond_skulls.diamond_skull_id = '".$diamond_skull_id."' AND collections.project_id = '".$project_id."'";
	$result = $conn->query($sql);
	
	$diamond_skull_owner = verifyDiamondSkullOwner($conn, $diamond_skull_id);
	
    $nftcounter = 0;
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
		$nftcounter++;
	    echo "<div class='diamond'><div class='diamond-data'>";
		echo "<span class='nft-name'>".substr($row["asset_name"], 0, 19)."</span>";
		echo renderIPFS($row["ipfs"], $row["collection_id"], getIPFS($row["ipfs"], $row["collection_id"], $project_id), false, $row["nfts_id"]);
		echo "<span class='nft-level'><strong>".$row["username"]."</strong></span>";
		echo "<span class='nft-level'><br><strong>".$row["rate"]." CARBON</strong></span>";
		if($_SESSION['userData']['user_id'] == $row["user_id"] || $diamond_skull_owner == true){
		?>
			<form id="nftRemovalForm" action="diamond-skulls.php#diamond-skull" method="post">
			  <input type="hidden" id="remove_nft_id" name="remove_nft_id" value="<?php echo $row["nfts_id"];?>">
			  <input type="submit" value="Remove" class="small-button">
			</form>
		<?php
		}
		echo "</div></div>";
	  }
	} else {
	  //echo "0 results";
	}
	while($nftcounter < $projects[$project_id]){
	    echo "<div class='diamond'><div class='diamond-data'>";
		echo "<span class='nft-name'>".$project_names[$project_id]."<br><br>Delegation Available</span>";
		echo "</div></div>";
		$nftcounter++;
	}
}

// Verify Diamond Skull ownership
function verifyDiamondSkullOwner($conn, $diamond_skull_id){
	$sql = "SELECT user_id FROM nfts WHERE nfts.id ='".$diamond_skull_id."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  if($_SESSION['userData']['user_id'] == $row["user_id"]){
			  return true;
	  	  }else{
			  return false;
	  	  }
	  }
	} else {
	  //echo "0 results";
	}
}

// Get NFT project ID
function getNFTProjectID($conn, $nft_id){
	$sql = "SELECT projects.id AS project_id FROM nfts INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON projects.id = collections.project_id WHERE nfts.id ='".$nft_id."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  return $row["project_id"];
	  }
	} else {
	  //echo "0 results";
	}
}

// Check whether NFT has already been delegated to a Diamond Skull
function checkNFTDelegationStatus($conn, $nft_id){
	$sql = "SELECT nft_id FROM diamond_skulls WHERE nft_id ='".$nft_id."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  return true;
	  }
	} else {
	  //echo "0 results";
	  return false;
	}
}

// Check Diamond Skull Project Availability
function checkDiamondSkullProjectAvailability($conn, $diamond_skull_id, $project_id, $projects){
	$sql = "SELECT COUNT(diamond_skulls.id) AS diamond_skull_index_total, nfts.id AS nft_id, projects.id AS project_id FROM diamond_skulls INNER JOIN nfts ON diamond_skulls.nft_id = nfts.id INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON collections.project_id = projects.id WHERE diamond_skull_id = '".$diamond_skull_id."' AND projects.id ='".$project_id."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    if($row["diamond_skull_index_total"] < $projects[$project_id]){
	    	return true;
	    }else{
	    	return false;
	    }
	  }
	} else {
	  //echo "0 results";
	  return true;
	}
}

// Add Diamond Skull NFT Association
function addDiamondSkullNFT($conn, $diamond_skull_id, $nft_id){
	$sql = "INSERT INTO diamond_skulls (diamond_skull_id, nft_id)
	VALUES ('".$diamond_skull_id."', '".$nft_id."')";

	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	  sendDiamondSkullNFTNotification($conn, $diamond_skull_id, $nft_id, $action="add");
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Remove Diamond Skull NFT Association
function removeDiamondSkullNFT($conn, $diamond_skull_id, $nft_id){
	$sql = "DELETE FROM diamond_skulls WHERE diamond_skull_id = '".$diamond_skull_id."' AND nft_id = '".$nft_id."'";

	if ($conn->query($sql) === TRUE) {
	  //echo "Record deleted successfully";
	  sendDiamondSkullNFTNotification($conn, $diamond_skull_id, $nft_id, $action="remove");
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Get NFT User ID 
function getNFTUserID($conn, $nft_id){
	$sql = "SELECT user_id FROM nfts WHERE nfts.id ='".$nft_id."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  return $row["user_id"];
	  }
	} else {
	  //echo "0 results";
	}
}

// Send Discord Message regarding addition or removal of Diamond Skull delegation
function sendDiamondSkullNFTNotification($conn, $diamond_skull_id, $nft_id, $action){
	// Adjust DB query to handle user id of zero for unstaked NFTs
	if(getNFTUserID($conn, $diamond_skull_id) != 0){
		$sql = "SELECT nfts.name AS nft_name, ipfs, username, discord_id FROM nfts INNER JOIN users ON users.id = nfts.user_id WHERE nfts.id ='".$diamond_skull_id."'";
	}else{
		$sql = "SELECT nfts.name AS nft_name, ipfs FROM nfts WHERE nfts.id ='".$diamond_skull_id."'";
	}
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  $diamond_skull_name = $row["nft_name"];
		  $diamond_skull_image = $row["ipfs"];
		  if(isset($row["username"])){
		  	$diamond_skull_owner = $row["username"];
	  	  }else{
	  	  	$diamond_skull_owner = "Unknown Owner";
	  	  }
		  if(isset($row["discord_id"])){
		  	$diamond_skull_discord_id = "<@".$row["discord_id"].">";
	  	  }else{
	  	  	$diamond_skull_discord_id = "Unknown Owner";
	  	  }
	  }
	} else {
	  //echo "0 results";
	  $diamond_skull_name = "Unstaked Diamond Skull";
	  $diamond_skull_owner = "Unknown Owner";
	  $diamond_skull_discord_id = "Unknown Owner";
	}
	
	// Adjust DB query to handle user id of zero for unstaked NFTs
	if(getNFTUserID($conn, $nft_id) != 0){
		$sql = "SELECT nfts.name AS nft_name, ipfs, username, users.discord_id AS discord_id, collection_id, project_id FROM nfts INNER JOIN users ON users.id = nfts.user_id INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON projects.id = collections.project_id WHERE nfts.id ='".$nft_id."'";
	}else{
		$sql = "SELECT nfts.name AS nft_name, ipfs, collection_id, project_id FROM nfts INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON projects.id = collections.project_id WHERE nfts.id ='".$nft_id."'";
	}
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  $nft_name = $row["nft_name"];
		  $nft_image = $row["ipfs"];
		  if(isset($row["username"])){
			  $nft_owner = $row["username"];
		  }else{
		  	  $nft_owner = "Unknown Owner";
		  }
		  if(isset($row["discord_id"])){
		  	$nft_discord_id = "<@".$row["discord_id"].">";
	  	  }else{
	  	  	$nft_discord_id = "Unknown Owner";
	  	  }
		  $collection_id = $row["collection_id"];
		  $project_id = $row["project_id"];
	  }
	} else {
	  $nft_name = "Unstaked NFT";
	  $nft_image = "";
	  $nft_owner = "Unknown Owner";
	  $nft_discord_id = "Unknown Owner";
	  $project_id = 0;
	}
	
	$title_verbiage = "";
	$verbiage = "";
	if($action == "add"){
		$title_verbiage = "Delegation";
		$verbiage = "\r\n\r\ndelegated to\r\n\r\n";
	}else if($action == "remove"){
		$title_verbiage = "Removal";
		$verbiage = "\r\n\r\nremoved from\r\n\r\n";
	}
	$title = "Diamond Skull ".$title_verbiage;
	$description = $nft_discord_id.": ".$nft_name.$verbiage.$diamond_skull_discord_id.": ".$diamond_skull_name;
	if($project_id == 6){
		//$imageurl = getIPFS($nft_image, $collection_id);
	}else{
		// Too resource intensive
		//$imageurl = "https://www.skulliance.io/staking/image.php?ipfs=".str_replace("ipfs/", "", $nft_image);
	}
	// Defaulting to IPFS even though it doesn't work for animated GIFs
	$imageurl = getIPFS($nft_image, $collection_id, $project_id);
	discordmsg($title, $description, $imageurl, "https://skulliance.io/staking", "delegations");
}

// The viewer's own NFTs delegated to each Diamond Skull, per project:
// [diamond_skull_id][project_id] => count. Drives the glow on the slot skulls,
// which marks the ones you filled yourself on your own skull.
function getMyDiamondSkullDelegations($conn, $user_id){
	$out = array();
	$sql = "SELECT diamond_skull_id, project_id, COUNT(*) AS n FROM diamond_skulls INNER JOIN nfts ON nfts.id = diamond_skulls.nft_id INNER JOIN collections ON nfts.collection_id = collections.id WHERE nfts.user_id = '".(int)$user_id."' GROUP BY diamond_skull_id, project_id";
	$result = $conn->query($sql);
	if ($result) while ($row = $result->fetch_assoc()) {
		$out[$row["diamond_skull_id"]][$row["project_id"]] = (int)$row["n"];
	}
	return $out;
}

// Get total delegations for Diamond Skulls
function getDiamondSkullTotals($conn){
	$sql = "SELECT diamond_skull_id, nft_id, project_id FROM diamond_skulls INNER JOIN nfts ON nfts.id = diamond_skulls.nft_id INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON projects.id = collections.project_id";
	$result = $conn->query($sql);
	
	$diamond_skull_totals = array();
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  if(!isset($diamond_skull_totals[$row["diamond_skull_id"]])){
		  	$diamond_skull_totals[$row["diamond_skull_id"]] = array();
	  	  }
		  if(!isset($diamond_skull_totals[$row["diamond_skull_id"]][$row["project_id"]])){
		  	$diamond_skull_totals[$row["diamond_skull_id"]][$row["project_id"]] = 0;
		  }
		  $diamond_skull_totals[$row["diamond_skull_id"]][$row["project_id"]]++;
	  }
	  return $diamond_skull_totals;
	} else {
	  //echo "0 results";
	  return null;
	}
}

// Get total delegations for Project
function getProjectDelegationTotals($conn){
	$sql = "SELECT nft_id, project_id FROM diamond_skulls INNER JOIN nfts ON nfts.id = diamond_skulls.nft_id INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON projects.id = collections.project_id";
	$result = $conn->query($sql);
	
	$project_delegation_totals = array();
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  if(!isset($project_delegation_totals[$row["project_id"]])){
		  	$project_delegation_totals[$row["project_id"]] = 0;
		  }
		  $project_delegation_totals[$row["project_id"]]++;
	  }
	  return $project_delegation_totals;
	} else {
	  //echo "0 results";
	  return null;
	}
}

// Get total delegators for Project
function getProjectDelegatorTotals($conn){
	$sql = "SELECT COUNT(DISTINCT user_id) AS user_total, project_id FROM diamond_skulls INNER JOIN nfts ON nfts.id = diamond_skulls.nft_id INNER JOIN users ON nfts.user_id = users.id INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON projects.id = collections.project_id GROUP BY project_id";
	$result = $conn->query($sql);
	
	$project_delegator_totals = array();
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  if(!isset($project_delegator_totals[$row["project_id"]])){
		  	$project_delegator_totals[$row["project_id"]] = 0;
		  }
		  $project_delegator_totals[$row["project_id"]] = $row["user_total"];
	  }
	  return $project_delegator_totals;
	} else {
	  //echo "0 results";
	  return null;
	}
}

// Get total delegators
function getDelegatorTotal($conn){
	$sql = "SELECT COUNT(DISTINCT user_id) AS user_total FROM diamond_skulls INNER JOIN nfts ON nfts.id = diamond_skulls.nft_id INNER JOIN users ON nfts.user_id = users.id INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON projects.id = collections.project_id";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  return $row["user_total"];
	  }
	} else {
	  //echo "0 results";
	  return null;
	}
}




// Get total rewards for Diamond Skulls delegation
function getDiamondSkullsDelegationRewards($conn){
	// Track Rewards by User ID for Delegators AND Diamond Skull Owners
	$sql = "SELECT diamond_skull_id, nft_id, rate FROM diamond_skulls INNER JOIN nfts ON nfts.id = diamond_skulls.nft_id INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id";
	$result = $conn->query($sql);

	$delegator_rewards = array();

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  // Delegator Rewards
		  if(!isset($delegator_rewards[$row["diamond_skull_id"]])){
		  	$delegator_rewards[$row["diamond_skull_id"]] = 0;
		  }
		  $delegator_rewards[$row["diamond_skull_id"]] = $row["rate"]+$delegator_rewards[$row["diamond_skull_id"]];
	  }
	} else {
	  //echo "0 results";
	}
	return $delegator_rewards;
}

// Get Diamond Skulls with NFTs Delegated by User
function getDelegatedDiamondSkulls($conn){
	$sql = "SELECT DISTINCT diamond_skull_id FROM diamond_skulls INNER JOIN nfts ON nfts.id = diamond_skulls.nft_id WHERE nfts.user_id='".$_SESSION['userData']['user_id']."'";
	$result = $conn->query($sql);
	
	$diamond_skull_ids = "";
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  $diamond_skull_ids = $diamond_skull_ids.$row["diamond_skull_id"].",";
	  }
	  return rtrim($diamond_skull_ids, ",");
	} else {
	  //echo "0 results";
	  return $diamond_skull_ids;
	}
}

// Get NFT asset ids
/*
 * The "assets we already have rows for" map, used by processNFT() to decide
 * between updating an owner and creating a row.
 *
 * Scoped for the same reason as removeUsers(): an XRPL pass handed the Cardano
 * asset ids would compare against the wrong ledger. Defaults to every chain so
 * any existing caller behaves exactly as before.
 */
function getNFTAssetIDs($conn, $blockchain_id = 0){
	$where = $blockchain_id ? " WHERE blockchain_id = ".(int)$blockchain_id : "";
	$sql = "SELECT id, asset_id FROM nfts".$where;
	$result = $conn->query($sql);
	
	$asset_ids = array();
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  $asset_ids[$row["id"]] = $row["asset_id"];
	  }
	} else {
	  //echo "0 results";
	}
	return $asset_ids;
}

// Get NFTs
/*
 * THE SAME ROWS getNFTs() RENDERS, RETURNED INSTEAD OF ECHOED.
 *
 * getNFTs() builds a query and then echoes markup for it, which is why a
 * page like my-nfts.php is 120 lines that shows almost nothing you can
 * edit -- the design lives in the data layer. Three pages call it in three
 * different display modes, so rewriting it is not worth the risk.
 *
 * This is additive: same filters, same ORDER BY, same columns, no output.
 * A page that wants to own its own markup calls this; getNFTs() is
 * untouched and showcase.php / diamond-skulls.php keep working exactly as
 * they did. Each page migrated this way is one fewer caller, and when the
 * last one goes getNFTs() can follow it.
 *
 * Signature mirrors getNFTs()'s leading arguments on purpose -- a caller
 * swapping one for the other should not have to re-read the parameters.
 */
/*
 * $collection_id, added last and defaulting to 0, so every existing caller
 * is untouched -- the same additive pattern this file already uses for
 * getItemsData() and the missions reads.
 *
 * It narrows WITHIN a project rather than replacing the project filter: My
 * NFTs offers it only once a project is chosen, and a collection belongs to
 * exactly one project, so the two can only agree or return nothing.
 */
function getNFTsData($conn, $filterby = "", $advanced_filter = "", $page = 1, $per_page = 0, $collection_id = 0) {
	if (!isset($_SESSION['userData']['user_id'])) return array();

	if ($filterby != "None" && $filterby != "" && $filterby != "core") {
		$filterby = "project_id = '".$filterby."' ";
	} else if ($filterby == "core") {
		$filterby = "project_id IN(1,2,3,4,5,6) ";
	} else {
		$filterby = "";
	}
	$user_filter = "";
	if ($advanced_filter == "all") {
		$user_filter = "";
	} else if ($advanced_filter == "my" || $advanced_filter == "") {
		$user_filter = "user_id = '".$_SESSION['userData']['user_id']."'";
	} else if ($advanced_filter != "") {
		$user_filter = "username = '".$conn->real_escape_string($advanced_filter)."'";
	}
	$and = (($filterby != "None" && $filterby != "") && $user_filter != "") ? " AND " : "";

	/*
	 * Cast, not escaped: it is an id and nothing else should reach the query.
	 *
	 * The leading AND is conditional because there is a combination with no
	 * preceding condition at all -- advanced_filter 'all' with no project --
	 * and "WHERE  AND collection_id = 9" is a syntax error, not a filter. No
	 * caller does that today; the next one would have found out the hard way.
	 */
	$coll = (int)$collection_id;
	$coll_sql = '';
	if ($coll > 0) {
		$lead = ($user_filter !== "" || $filterby !== "") ? " AND " : "";
		$coll_sql = $lead . "nfts.collection_id = " . $coll;
	}

	$limit = "";
	if ($per_page > 0) {
		$offset = (max(1, (int)$page) - 1) * (int)$per_page;
		$limit = " LIMIT " . (int)$per_page . " OFFSET " . (int)$offset;
	}
	$sql = "SELECT asset_id, asset_name, nfts.name AS nfts_name, ipfs, collection_id, nfts.blockchain_id AS blockchain_id, nfts.id AS nfts_id, collections.rate AS rate, projects.currency AS currency, projects.id AS project_id, projects.name AS project_name, collections.name AS collection_name, users.username AS username FROM nfts INNER JOIN users ON users.id = nfts.user_id INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON collections.project_id = projects.id WHERE ".$user_filter.$and.$filterby.$coll_sql." ORDER BY FIELD(project_id,6,5,4,3,2,1,7,8,9,10,11,12,13,14,15,16,17,18,19,20,21,22,23,24,25,26,27,28,29,30,31,32,33,34,35,36,37,38,39,40,41,42,43,44,45,46,47,48,49,50), collection_id".$limit;
	$res = $conn->query($sql);
	$out = array();
	if ($res) while ($row = $res->fetch_assoc()) $out[] = $row;
	return $out;
}

function getNFTs($conn, $filterby="", $advanced_filter="", $diamond_skull=false, $diamond_skull_id="", $core_projects=false, $diamond_skull_totals="", $page=1, $per_page=0){
	global $projects, $project_names;
	if(isset($_SESSION['userData']['user_id'])){
		if($filterby != "None" && $filterby != "" && $filterby != "core"){
			$filterby = "project_id = '".$filterby."' ";
		}else if($filterby == "core"){
			$filterby = "project_id IN(1,2,3,4,5,6) ";
		}else{
			$filterby = "";
		}
		$user_filter = "";
		if($advanced_filter == "all"){
			$user_filter = "";
		}else if($advanced_filter == "my" || $advanced_filter == ""){
			$user_filter = "user_id = '".$_SESSION['userData']['user_id']."'";
		}else if($advanced_filter == "delegated"){
			$diamond_skull_ids = getDelegatedDiamondSkulls($conn);
			if($diamond_skull_ids != ""){
				$user_filter = "nfts.id IN(".$diamond_skull_ids.")";
			}
		}else if($advanced_filter == "all delegated"){
			$user_filter = "nfts.id IN(SELECT diamond_skull_id FROM diamond_skulls)";
		}else if($advanced_filter == "empty"){
			$user_filter = "nfts.id NOT IN(SELECT diamond_skull_id FROM diamond_skulls)";
		}else if($advanced_filter == "open"){
			// Started but not full: at least one delegation, fewer than the
			// skull's total slots. Empty skulls have their own filter above.
			// The cap is the sum of the per-project slots in skulliance.php's
			// $projects (1+2+3+4+4+5); a delegation past a project's own cap
			// is refused by checkDiamondSkullProjectAvailability(), so a
			// plain count against the total is exact.
			$slot_total = 0;
			foreach($projects AS $slots) if(is_int($slots)) $slot_total += $slots;
			if($slot_total < 1) $slot_total = 19;
			$user_filter = "nfts.id IN(SELECT diamond_skull_id FROM diamond_skulls GROUP BY diamond_skull_id HAVING COUNT(*) < ".$slot_total.")";
		}else if($advanced_filter != ""){
			$user_filter = "username = '".$advanced_filter."'";
		}
		$and = "";
		if(($filterby != "None" && $filterby != "") && $user_filter != ""){
			$and = " AND ";
		}
		$diamond_skull_filter = "";
		if($diamond_skull_id != ""){
			$diamond_skull_filter = " AND nfts.id = '".$diamond_skull_id."'";
			$user_filter = "";
			$and = "";
		}
		if($diamond_skull == true){
			$delegator_rewards = getDiamondSkullsDelegationRewards($conn);
			$my_delegations = getMyDiamondSkullDelegations($conn, $_SESSION['userData']['user_id']);
		}
		
		$core_where = "";
		if($core_projects == true){
			$core_where = "AND nfts.id NOT IN(SELECT nft_id FROM diamond_skulls)";
		}
		
		$limit = "";
		if($per_page > 0){
			$offset = ($page - 1) * $per_page;
			$limit = " LIMIT " . $per_page . " OFFSET " . $offset;
		}
		$sql = "SELECT asset_id, asset_name, nfts.name AS nfts_name, ipfs, collection_id, nfts.blockchain_id AS blockchain_id, nfts.id AS nfts_id, collections.rate AS rate, projects.currency AS currency, projects.id AS project_id, projects.name AS project_name, collections.name AS collection_name, users.username AS username, nfts.user_id AS owner_id FROM nfts INNER JOIN users ON users.id = nfts.user_id INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON collections.project_id = projects.id WHERE ".$user_filter.$and.$filterby.$diamond_skull_filter.$core_where." ORDER BY FIELD(project_id,6,5,4,3,2,1,7,8,9,10,11,12,13,14,15,16,17,18,19,20,21,22,23,24,25,26,27,28,29,30,31,32,33,34,35,36,37,38,39,40,41,42,43,44,45,46,47,48,49,50), collection_id".$limit;
		$result = $conn->query($sql);

		if ($result->num_rows > 0) {
		  // output data of each row
		  while($row = $result->fetch_assoc()) {
			if($diamond_skull == true){
				echo "<div class='nft'><div class='diamond-skull-data'>";
			}else{
		    	echo "<div class='nft'><div class='nft-data'>";
			}
			echo "<span class='nft-name'>".$row["nfts_name"]."</span>";
			echo "<a href='".nftExplorerUrl($conn, $row["asset_id"], isset($row["blockchain_id"]) ? $row["blockchain_id"] : 1)."' target='_blank' rel='noopener'>".renderIPFS($row["ipfs"], $row["collection_id"], getIPFS($row["ipfs"], $row["collection_id"], $row["project_id"]), false, $row["nfts_id"])."</a>";
			if($diamond_skull == false){
				echo "<span class='nft-level'><strong>Project</strong><br>".$row["project_name"]."</span>";
				echo "<span class='nft-level'><strong>Collection</strong><br>".$row["collection_name"]."</span>";
				echo "<span class='nft-level'><strong>Reward Rate</strong><br>".$row["rate"]." ".$row["currency"]."</span>";
			}else if($diamond_skull == true){
				echo "<span class='nft-level'><strong>Owner</strong><br>".$row["username"]."</span>";
				global $skull_ranks;
				if(!empty($skull_ranks) && preg_match('/#(\d+)/', $row["nfts_name"], $skm)){
					$skn = (int)$skm[1];
					if(isset($skull_ranks[$skn])){
						echo "<span class='nft-level'><strong>Rarity Rank</strong><br>#".$skull_ranks[$skn]." of 100</span>";
					}
				}
				if($diamond_skull_id == ""){
				?>
				<form id="diamondSkullsForm" action="diamond-skulls.php" method="post">
				  <input type="hidden" id="diamond_skull_id" name="diamond_skull_id" value="<?php echo $row["nfts_id"];?>">
				  <input type="submit" value="Select" class="small-button">
				</form>
				<?php
				}
				if(isset($diamond_skull_totals[$row["nfts_id"]])){
					ksort($diamond_skull_totals[$row["nfts_id"]]);
					
					$carbon_count = 0;
					$project_rows = "";
					$previous_project_id = 0;
					foreach($diamond_skull_totals[$row["nfts_id"]] AS $project_id => $total){
						$status = "";
						if($projects[$project_id] == $total){
							$status = "Full"; 
							$carbon_count++;
						}else{
							$status = "Open"; 
						}
						if($previous_project_id != 0){
							if(($project_id - $previous_project_id) > 1){
								for ($x = 1; $x < ($project_id - $previous_project_id); $x++) {
									$project_rows = $project_rows."<tr><td align='left'>".$project_names[$project_id-$x]."</td><td align='right'>&nbsp;</td><td align='right'>Empty</td></tr>";
								}
							}
						}else{
							if($project_id > 1){
								for ($x = 1; $x < $project_id; $x++) {
									$project_rows = $project_rows."<tr><td align='left'>".$project_names[$x]."</td><td align='right'>&nbsp;</td><td align='right'>Empty</td></tr>";
								}
							}
						}
						// Your own delegations glow, but only on your own skull;
						// a slot another staker filled stays plain.
						$mine = 0;
						if($row["owner_id"] == $_SESSION['userData']['user_id'] && isset($my_delegations[$row["nfts_id"]][$project_id])){
							$mine = min($total, $my_delegations[$row["nfts_id"]][$project_id]);
						}
						$skulls = "";
						for ($x = 0; $x < $total; $x++) {
							$skulls = $skulls.($x < $mine ? "<span class='ds-mine'>💀</span>" : "💀");
						}
						$project_rows = $project_rows."<tr><td align='left'>".$project_names[$project_id]."</td><td align='right'>".$skulls."</td><td align='right'>".$status."</td></tr>";
						$previous_project_id = $project_id;
					}
					if($previous_project_id < 6){
						for ($x = ($previous_project_id+1); $x <= 6; $x++) {
							$project_rows = $project_rows."<tr><td align='left'>".$project_names[$x]."</td><td align='right'>&nbsp;</td><td align='right'>Empty</td></tr>";
						}
					}
					echo "<br><img class='carbon-icon' src='icons/carbon".$carbon_count.".png'/><br><br>";
					echo "<table><tr><th width='40%' align='left'>Project</th><th width='40%' align='right'>NFTs</th><th width='20%' align='right'>Status</th></tr>";
					echo $project_rows;
					echo "</table>";
					echo "<span class='nft-level'><br><strong>CARBON Rewards</strong>: ".$delegator_rewards[$row["nfts_id"]]." of 38</span>";
				}else{
					echo "<br><img class='carbon-icon' src='icons/carbon0.png'/>";
					echo "<span class='nft-level'><br><strong>All Slots Available</strong></span>";
					echo "<span class='nft-level'><br><strong>CARBON Rewards</strong>: 0 of 38</span>";
				}
			}
			if($core_projects == true){
				?>
				<form id="coreProjectsForm" action="diamond-skulls.php#diamond-skull" method="post">
				  <input type="hidden" id="nft_id" name="nft_id" value="<?php echo $row["nfts_id"];?>">
				  <input type="hidden" name="delegate_nft" value="1">
				  <input type="submit" value="Delegate" class="small-button">
				</form>
				<?php
			}
			echo "</div></div>";
		  }
		} else {
		  //echo "0 results";
		  echo "<p>You do not have any qualifying NFTs.</p>";
		}
	}
}

// Count NFTs for pagination (mirrors getNFTs WHERE logic)
/* $collection_id last and optional, as getNFTsData() -- showcase.php calls
   this with three arguments and must keep working. The count has to narrow
   with the list or the pager offers pages that are not there. */
function countNFTs($conn, $filterby="", $advanced_filter="", $collection_id = 0){
	if(!isset($_SESSION['userData']['user_id'])) return 0;
	if($filterby != "None" && $filterby != "" && $filterby != "core"){
		$filterby_sql = "project_id = '".$filterby."' ";
	}else if($filterby == "core"){
		$filterby_sql = "project_id IN(1,2,3,4,5,6) ";
	}else{
		$filterby_sql = "";
	}
	if($advanced_filter == "all"){
		$user_filter = "";
	}else if($advanced_filter != ""){
		$user_filter = "username = '".mysqli_real_escape_string($conn, $advanced_filter)."'";
	}else{
		$user_filter = "nfts.user_id = '".$_SESSION['userData']['user_id']."'";
	}
	$and = ($filterby_sql != "" && $user_filter != "") ? " AND " : "";
	/* Conditional AND, for the same reason as getNFTsData(). */
	$coll = (int)$collection_id;
	$coll_sql = '';
	if ($coll > 0) {
		$lead = ($user_filter !== "" || $filterby_sql !== "") ? " AND " : "";
		$coll_sql = $lead . "nfts.collection_id = " . $coll;
	}
	$sql = "SELECT COUNT(*) AS total FROM nfts
		INNER JOIN users ON users.id = nfts.user_id
		INNER JOIN collections ON nfts.collection_id = collections.id
		INNER JOIN projects ON collections.project_id = projects.id
		WHERE ".$user_filter.$and.$filterby_sql.$coll_sql;
	$result = $conn->query($sql);
	if($result && $row = $result->fetch_assoc()){
		return (int)$row['total'];
	}
	return 0;
}

// Create item
function createItem($conn, $name, $image_url, $price, $quantity, $project_id, $override=0){
	$sql = "INSERT INTO items (name, image_url, price, quantity, project_id, override)
	VALUES ('".mysqli_real_escape_string($conn, $name)."', '".mysqli_real_escape_string($conn, $image_url)."', '".$price."', '".$quantity."', '".$project_id."', '".$override."')";

	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Update item
function updateItem($conn, $item_id, $name, $image_url, $price, $quantity, $project_id){
	$sql = "UPDATE items SET name='".mysqli_real_escape_string($conn, $name)."', image_url='".mysqli_real_escape_string($conn, $image_url)."', price='".$price."', quantity='".$quantity."' WHERE id='".$item_id."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

/*
 * WHO MAY EDIT WHICH LISTING -- asked in ONE place, by both the page that
 * draws the button and the endpoint that does the write.
 *
 * Two answers, because there are two kinds of editor:
 *
 *   'super'    user 1. Every listing, every field.
 *   'projects' a partner creator. The listings credited to a project THEY
 *              own, and only the fields they could have submitted.
 *
 * OWNERSHIP IS BY PROJECT, because there is nothing else to go on: `items`
 * records no submitter, so the only link between a listing and a person is
 * projects.discord_id -- which is exactly the link renderItemSubmissionForm()
 * already uses to decide who may submit at all. A creator can own more than
 * one project, so this returns a set rather than an id.
 *
 * Returning the SAME ANSWER to both callers is the point. A page that
 * decides for itself which buttons to draw, and an endpoint that decides
 * for itself which writes to accept, are two rules that will disagree
 * eventually -- and the one that matters is the endpoint's, so the other
 * would drift into drawing buttons that fail.
 */
function storeItemEditRights($conn){
	$out = array('super' => false, 'projects' => array());

	$user_id = isset($_SESSION['userData']['user_id']) ? (int)$_SESSION['userData']['user_id'] : 0;
	if ($user_id <= 0) return $out;

	if ($user_id === 1) { $out['super'] = true; }

	$discord = isset($_SESSION['userData']['discord_id']) ? (string)$_SESSION['userData']['discord_id'] : '';
	if ($discord === '') return $out;

	$projects = getProjects($conn);
	if (!is_array($projects)) return $out;
	foreach ($projects as $id => $p) {
		/* Loose compare on purpose: discord ids are 18-digit strings that
		   have been stored as both string and int across this codebase. */
		if (isset($p['discord_id']) && $p['discord_id'] != '' && $p['discord_id'] == $discord)
			$out['projects'][(int)$id] = true;
	}
	return $out;
}

/*
 * ADMIN EDIT, and the only writer that can change an item after listing.
 *
 * updateItem() above is dead code -- nothing calls it -- and it covers
 * four of the eight columns a listing actually has. Left in place rather
 * than widened, because a dead function that still compiles is harmless
 * and rewriting one changes the meaning of a name somebody may yet grep.
 *
 * ONLY THE FIELDS PASSED ARE WRITTEN. $f is whitelisted here, not at the
 * caller, so a new key appearing in a POST body cannot become a new SET
 * clause; anything not on this list is dropped silently.
 *
 * The AUTHORISATION CHECK IS NOT HERE. It belongs at the endpoint, where
 * there is a session to check it against -- see ajax/item-edit.php. This
 * function assumes its caller already earned the right to call it.
 */
function adminUpdateItem($conn, $item_id, $f){
	$item_id = (int)$item_id;
	if ($item_id <= 0) return array('success' => false, 'message' => 'Invalid item.');

	$text = array('name', 'image_url');
	$nums = array('price', 'quantity', 'project_id', 'secondary_project_id', 'featured');

	/* WHICH OF THOSE ARE REALLY ON `items` IS ASKED, NOT ASSUMED. The store
	   query reads `secondary_project_id` and `featured` unprefixed out of a
	   join, so nothing in this repo proves which side of the join owns them
	   -- and an UPDATE naming a column that lives on `projects` fails the
	   whole statement, taking the name and image edit down with it.
	   SHOW COLUMNS, not information_schema: the cPanel user gets #1044 on
	   information_schema, so a guard written against it would pass on the
	   one server it exists to protect. */
	$have = array();
	$cols = $conn->query("SHOW COLUMNS FROM items");
	if ($cols) while ($c = $cols->fetch_assoc()) $have[$c['Field']] = true;
	if ($have) {
		$text = array_values(array_filter($text, function($k) use ($have) { return isset($have[$k]); }));
		$nums = array_values(array_filter($nums, function($k) use ($have) { return isset($have[$k]); }));
	}

	$set = array();
	foreach ($text as $k)
		if (array_key_exists($k, $f))
			$set[] = "`$k` = '" . mysqli_real_escape_string($conn, (string)$f[$k]) . "'";
	foreach ($nums as $k)
		if (array_key_exists($k, $f))
			$set[] = "`$k` = '" . (float)$f[$k] . "'";

	if (!$set) return array('success' => false, 'message' => 'Nothing to change.');

	$sql = "UPDATE items SET " . implode(', ', $set) . " WHERE id = '$item_id' LIMIT 1";
	if ($conn->query($sql) !== TRUE)
		return array('success' => false, 'message' => 'Database error: ' . $conn->error);

	return array('success' => true);
}

// Get items for store
/*
 * THE SAME ITEMS getItems() RENDERS, RETURNED INSTEAD OF ECHOED.
 *
 * Same additive pattern as getNFTsData(): identical filter, query and
 * ORDER BY, plus the per-item things the card needs and cannot work out
 * for itself -- the payment options, the viewer's balance against each
 * one, whether they can afford it and whether they already bought it.
 * That arithmetic stays here because it is business logic; only the
 * markup moves to the page.
 *
 * getItems() is left alone. It has one caller today and no second one is
 * wanted, but leaving it working means store.php can be reverted in a
 * single line if anything about the new page is wrong.
 *
 * renderBuyButton() is untouched and still called from the page: it emits
 * a form that posts a purchase, which is exactly the kind of thing that
 * should not be duplicated into a template.
 */
function getItemsData($conn, $filterby = "") {
	if ($filterby != "0" && $filterby != "exclusive") {
		$filterby = is_numeric($filterby) ? "AND project_id = '".(int)$filterby."' " : "";
	} else if ($filterby == "exclusive") {
		$filterby = "AND featured = '1' ";
	} else {
		$filterby = "";
	}

	$bal = array(); $purchased = array();
	$logged_in = isset($_SESSION['userData']['user_id']);
	if ($logged_in) {
		$uid = (int)$_SESSION['userData']['user_id'];
		$br = $conn->query("SELECT project_id, balance FROM balances WHERE user_id = '$uid'");
		if ($br) while ($b = $br->fetch_assoc()) $bal[(int)$b['project_id']] = (float)$b['balance'];
		$pr = $conn->query("SELECT DISTINCT item_id FROM transactions WHERE user_id = '$uid' AND type = 'debit' AND item_id > 0");
		if ($pr) while ($p = $pr->fetch_assoc()) $purchased[(int)$p['item_id']] = true;
	}

	$sql = "SELECT items.id AS item_id, items.name AS item_name, image_url, price, quantity, project_id, secondary_project_id, projects.name AS project_name, projects.currency AS currency, divider, featured FROM items INNER JOIN projects ON projects.id = items.project_id WHERE quantity != 0 ".$filterby." ORDER BY featured DESC, projects.id, items.name ASC";
	$res = $conn->query($sql);
	$out = array();
	if (!$res) return $out;

	while ($row = $res->fetch_assoc()) {
		$pid   = (int)$row['project_id'];
		$price = (float)$row['price'];
		$div   = (float)($row['divider'] ?: 1);

		$options = array();
		$options[] = array('project_id' => $pid, 'currency' => $row['currency'], 'price' => $price);
		if ($row['secondary_project_id'] != 0) {
			$sec = getProjectInfo($conn, $row['secondary_project_id']);
			$options[] = array('project_id' => (int)$row['secondary_project_id'],
			                   'currency' => $sec['currency'], 'price' => $price);
		}
		if ($pid != 7) {
			$options[] = array('project_id' => 7, 'currency' => 'DIAMOND', 'price' => $price / $div);
		}

		$row['owned'] = $logged_in && isset($purchased[(int)$row['item_id']]);
		foreach ($options as $i => $opt) {
			$ub = isset($bal[$opt['project_id']]) ? $bal[$opt['project_id']] : 0;
			$options[$i]['balance']    = $ub;
			$options[$i]['can_afford'] = (!$logged_in || $ub >= $opt['price']);
		}
		$row['options']   = $options;
		$row['logged_in'] = $logged_in;
		/* Cheapest route the viewer can actually take, so the card can say
		   what it costs THEM rather than listing three prices. */
		$row['affordable'] = false;
		foreach ($options as $opt) if ($opt['can_afford']) { $row['affordable'] = true; break; }
		$out[] = $row;
	}
	return $out;
}

function getItems($conn, $page, $filterby=""){
	global $conn;
	if($filterby != "0" && $filterby != "exclusive"){
		$filterby = is_numeric($filterby) ? "AND project_id = '".(int)$filterby."' " : "";
	}else if($filterby == "exclusive"){
		$filterby = "AND featured = '1' ";
	}else{
		$filterby = "";
	}

	// Load all user balances keyed by project_id, and set of purchased item IDs
	$bal = [];
	$purchased = [];
	$logged_in = isset($_SESSION['userData']['user_id']);
	if($logged_in){
		$uid = (int)$_SESSION['userData']['user_id'];
		$br = $conn->query("SELECT project_id, balance FROM balances WHERE user_id = '$uid'");
		if($br) while($b = $br->fetch_assoc()) $bal[(int)$b['project_id']] = (float)$b['balance'];
		$pr = $conn->query("SELECT DISTINCT item_id FROM transactions WHERE user_id = '$uid' AND type = 'debit' AND item_id > 0");
		if($pr) while($p = $pr->fetch_assoc()) $purchased[(int)$p['item_id']] = true;
	}

	$sql = "SELECT items.id AS item_id, items.name AS item_name, image_url, price, quantity, project_id, secondary_project_id, projects.name AS project_name, projects.currency AS currency, divider, featured FROM items INNER JOIN projects ON projects.id = items.project_id WHERE quantity != 0 ".$filterby." ORDER BY featured DESC, projects.id, items.name ASC";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  $nftcounter = 0;
	  $uri = $_SERVER['REQUEST_URI'];
	  $class = str_contains($uri, "store.php") ? "store-item" : "offering";
	  while($row = $result->fetch_assoc()) {
		$nftcounter++;
		$pid   = (int)$row['project_id'];
		$price = (float)$row['price'];
		$div   = (float)($row['divider'] ?: 1);
	    echo "<div class='nft ".$class."'><div class='nft-data'>";
		echo "<span class='nft-name'>".$row["item_name"]."</span>";
		echo "<span class='nft-image'><img loading='lazy' onError='this.src=\"/staking/icons/skull.png\";' src='".$row["image_url"]."' style='cursor:zoom-in;' onclick='openStoreImageModal(this.src, this.closest(\".nft-data\").querySelector(\".nft-name\").textContent)'/></span>";
		echo "<span class='nft-level'><strong>Project</strong><br>".$row["project_name"]."</span>";
		echo "<span class='nft-level'><strong>Quantity</strong><br>".$row["quantity"]."</span>";

		// Build payment options for this item
		$options = [];
		$options[] = ['project_id' => $pid, 'currency' => $row['currency'], 'price' => $price];
		if($row['secondary_project_id'] != 0){
			$sec = getProjectInfo($conn, $row['secondary_project_id']);
			$options[] = ['project_id' => (int)$row['secondary_project_id'], 'currency' => $sec['currency'], 'price' => $price];
		}
		if($pid != 7){
			$options[] = ['project_id' => 7, 'currency' => 'DIAMOND', 'price' => $price / $div];
		}

		// Show user's relevant balances
		if($logged_in){
			echo "<span class='nft-level'><strong>Your Balance</strong><br>";
			foreach($options as $opt){
				$user_bal = $bal[$opt['project_id']] ?? 0;
				$icon = strtolower($opt['currency']);
				echo "<img src='icons/{$icon}.png' style='height:14px;vertical-align:middle;margin-right:3px;'>";
				echo number_format($user_bal) . " " . $opt['currency'] . "<br>";
			}
			echo "</span>";
		}

		// Render buy buttons, disabled if user can't afford or already purchased
		$already_purchased = $logged_in && isset($purchased[(int)$row['item_id']]);
		if($already_purchased){
			echo "<span class='nft-level' style='color:#00c8a0;font-weight:bold;'>&#10003; Already Purchased</span>";
		}
		foreach($options as $opt){
			$user_bal   = $bal[$opt['project_id']] ?? 0;
			$can_afford = !$logged_in || $user_bal >= $opt['price'];
			$verbiage   = "BUY: " . number_format($opt['price']) . " " . $opt['currency'];
			renderBuyButton($row["item_id"], $opt['project_id'], $verbiage, $pid, $page, !$can_afford || $already_purchased);
		}

		echo "</div></div>";
	  }
	} else {
	  echo "<p>There are no items available.</p><p>Please contact the project to request more staking incentives.</p><p><img src='images/empty.gif'/></p>";
	}
}

// Render buy button for item
function renderBuyButton($id, $project_id, $verbiage, $primary_project_id, $page, $disabled=false){
	global $conn;
	if($disabled){
		echo "
	<form onsubmit='return false;' action='".$page.".php#store' method='post'>
	  <input type='hidden' id='item_id' name='item_id' value='".$id."'>
	  <input type='hidden' id='project_id' name='project_id' value='".$project_id."'>
	  <input type='hidden' id='primary_project_id' name='primary_project_id' value='".$primary_project_id."'>
	  <button type='button' class='small-button' disabled style='opacity:0.4;cursor:not-allowed;'>".htmlspecialchars($verbiage)."</button>
	</form>";
	}else{
		echo "
	<form onsubmit='return false;' action='".$page.".php#store' method='post'>
	  <input type='hidden' id='item_id' name='item_id' value='".$id."'>
	  <input type='hidden' id='project_id' name='project_id' value='".$project_id."'>
	  <input type='hidden' id='primary_project_id' name='primary_project_id' value='".$primary_project_id."'>
	  <button type='button' class='small-button' onclick='confirmForm(this.form, \"Purchase this item?\")'>".htmlspecialchars($verbiage)."</button>
	</form>";
	}
}

// Get item information
function getItemInfo($conn, $item_id, $project_id){
	global $conn;
	$sql = "SELECT items.id AS item_id, projects.id AS project_id, secondary_project_id, items.name AS item_name, image_url, price, projects.name AS project_name, currency, override FROM items INNER JOIN projects ON projects.id = items.project_id WHERE items.id = '".$item_id."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  $item = array();
	  while($row = $result->fetch_assoc()) {  
		$item["name"] = $row["item_name"];
		$item["image_url"] = $row["image_url"];
		if($project_id == 7){
			$item["currency"] = "DIAMOND";
		}else if($project_id == $row["secondary_project_id"]){
			$project = getProjectInfo($conn, $row["secondary_project_id"]);
			$item["currency"] = $project["currency"];
		}
		else{
			$item["currency"] = $row["currency"];
		}
		$item["project"] = $row["project_name"];
		$item["override"] = $row["override"];
		return $item;
	  }
	} else {
	  //echo "0 results";
	}
}

// Get item quantity
function getItemQuantity($conn, $item_id){
	$sql = "SELECT id, quantity FROM items WHERE id = '".$item_id."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {  
		return $row["quantity"];
	  }
	} else {
	  //echo "0 results";
	}
}

// Update item quantity
function updateQuantity($conn, $item_id){
	$quantity = getItemQuantity($conn, $item_id);
	$quantity = $quantity - 1;
	$sql = "UPDATE items SET quantity = '".$quantity."' WHERE id='".$item_id."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Get item price
function getItemPrice($conn, $item_id){
	$sql = "SELECT id, price FROM items WHERE id = '".$item_id."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {  
		return $row["price"];
	  }
	} else {
	  //echo "0 results";
	}
}

// Get user balance
function getBalance($conn, $project_id){
	$sql = "SELECT balance FROM balances WHERE user_id = '".$_SESSION['userData']['user_id']."' AND project_id = '".$project_id."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {  
		return $row["balance"];
	  }
	} else {
	  //echo "0 results";
	}
}

// Render JS alert message
function alert($message){
	$safe = json_encode($message);
	echo "<script type='text/javascript'>window.onload = function(){ openNotify(".$safe."); };</script>";
}

// Zero out all currency upon user creation
function initializeBalances($conn){
	$sql = "SELECT id FROM projects";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
		$sql = "INSERT INTO balances (balance, user_id, project_id)
		VALUES ('0', '".$_SESSION['userData']['user_id']."', '".$row["id"]."')";

		if ($conn->query($sql) === TRUE) {
		  //echo "New record created successfully";
		} else {
		  //echo "Error: " . $sql . "<br>" . $conn->error;
		}
	  }
	} else {
	  //echo "0 results";
	}
}


// Deploy staking daily staking rewards
function updateBalances($conn, $diamond_skull_bonus=false){
	$sql = "SELECT user_id, collection_id, collections.rate AS rate, collections.project_id AS project_id FROM nfts INNER JOIN collections ON nfts.collection_id = collections.id INNER JOIN projects ON collections.project_id = projects.id";
	$result = $conn->query($sql);
	
	$subtotals = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		if(!isset($subtotals[$row["user_id"]])){
			$subtotals[$row["user_id"]] = array();
		}
		if(!isset($subtotals[$row["user_id"]][$row["project_id"]])){
			$subtotals[$row["user_id"]][$row["project_id"]] = 0;
		}
		// Double Diamond Skull rewards if bonus is activated
		if($diamond_skull_bonus == true && $row["project_id"] == 7){
			$row["rate"] = $row["rate"]*2;
		}
		$current_rate = $subtotals[$row["user_id"]][$row["project_id"]];
		$subtotals[$row["user_id"]][$row["project_id"]] = strval($current_rate) + strval($row["rate"]);
	  }
	} else {
	  //echo "0 results";
	}
   	processSubtotals($conn, $subtotals);
}

// Cycle through user ids and submit subtotals for each project to current balances
function processSubtotals($conn, $subtotals){
	$sql = "SELECT id AS user_id FROM users";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
		if(isset($subtotals[$row["user_id"]])){
	    	foreach($subtotals[$row["user_id"]] AS $project_id => $subtotal){
				updateBalance($conn, $row["user_id"], $project_id, $subtotal);
				logCredit($conn, $row["user_id"], $subtotal, $project_id);
			}
		}
	  }
	} else {
	  //echo "0 results";
	}
}

// Deploy and Verify Diamond Skull Rewards for Delegators and Owners
function deployDiamondSkullRewards($conn, $percentages){
	// Populate Diamond Skull Owners
	$sql = "SELECT diamond_skull_id, user_id FROM diamond_skulls INNER JOIN nfts ON nfts.id = diamond_skulls.diamond_skull_id";
	$result = $conn->query($sql);
	
	$diamond_skull_owners = array();

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()){
		  // If no owner, remove all NFTs delegated to the Diamond Skull
		  if($row["user_id"] == 0){
		  	removeDiamondSkullNFTs($conn, $row["diamond_skull_id"]);
	  	  }else{
	  	  	$diamond_skull_owners[$row["diamond_skull_id"]] = $row["user_id"];
	  	  }
	  }
	} else {
	  //echo "0 results";
	}
	
	// Track Rewards by User ID for Delegators AND Diamond Skull Owners
	$sql = "SELECT diamond_skull_id, nft_id, rate, user_id, project_id FROM diamond_skulls INNER JOIN nfts ON nfts.id = diamond_skulls.nft_id INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id";
	$result = $conn->query($sql);
	
	$delegator_rewards = array();

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		  // If NFT has no owner, remove NFT delegation to Diamond Skull
		  if($row["user_id"] == 0){
			  removeDiamondSkullNFT($conn, $row["diamond_skull_id"], $row["nft_id"]);
		  }else{
			  // If project delegation is at 100%, double reward rates
			  if($percentages[$row["project_id"]] == 100){
			  	$row["rate"] = $row["rate"]+2;
			  }
			  // Delegator Rewards
			  if(!isset($delegator_rewards[$row["user_id"]])){
			  	$delegator_rewards[$row["user_id"]] = 0;
			  }
			  $delegator_rewards[$row["user_id"]] = $row["rate"]+$delegator_rewards[$row["user_id"]];
			  // Diamond Skull Rewards
			  if(!isset($delegator_rewards[$diamond_skull_owners[$row["diamond_skull_id"]]])){
			  	$delegator_rewards[$diamond_skull_owners[$row["diamond_skull_id"]]] = 0;
			  }
			  $delegator_rewards[$diamond_skull_owners[$row["diamond_skull_id"]]] = $row["rate"]+$delegator_rewards[$diamond_skull_owners[$row["diamond_skull_id"]]];
		  }
	  }
	} else {
	  //echo "0 results";
	}
	
	// Diamond Skull project ID for CARBON
	$project_id = 15;
	foreach($delegator_rewards AS $delegator_id => $subtotal){
		updateBalance($conn, $delegator_id, $project_id, $subtotal);
		logCredit($conn, $delegator_id, $subtotal, $project_id);
	}
}

// Remove all NFT Delegations from a Diamond Skull
function removeDiamondSkullNFTs($conn, $diamond_skull_id){
	$sql = "SELECT nft_id, diamond_skull_id FROM diamond_skulls WHERE diamond_skull_id = '".$diamond_skull_id."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()){
		  // Remove each NFT Delegation for this Diamond Skull
		  removeDiamondSkullNFT($conn, $row["diamond_skull_id"], $row["nft_id"]);
	  }
	} else {
	  //echo "0 results";
	}
}

// Get current balance for user for a specific project
function getCurrentBalance($conn, $user_id, $project_id){
	if($project_id == 0){
		$sql = "SELECT SUM(balance) AS balance FROM balances WHERE user_id = '".$user_id."'";
	}else{
		$sql = "SELECT balance FROM balances WHERE user_id = '".$user_id."' AND project_id = '".$project_id."'";
	}
	$result = $conn->query($sql);
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	return $row["balance"];
	  }
	} else {
	  //echo "0 results";
	    return "false";
	}
}

// Update specific user balance for a project
function updateBalance($conn, $user_id, $project_id, $subtotal){
	$current_balance = getCurrentBalance($conn, $user_id, $project_id);
	if($current_balance !== "false"){
		$total = $subtotal + $current_balance;
		$sql = "UPDATE balances SET balance = '".$total."' WHERE user_id='".$user_id."' AND project_id='".$project_id."'";
		if ($conn->query($sql) === TRUE) {
		  //echo "New record created successfully";
		} else {
		  //echo "Error: " . $sql . "<br>" . $conn->error;
		}
	}else{
		$sql = "INSERT INTO balances (balance, user_id, project_id)
		VALUES ('".$subtotal."', '".$user_id."', '".$project_id."')";

		if ($conn->query($sql) === TRUE) {
		  //echo "New record created successfully";
		} else {
		  //echo "Error: " . $sql . "<br>" . $conn->error;
		}
	}
}

// Get user balances for all projects
function getBalances($conn, $skulliance=true){
	if(isset($_SESSION['userData']['user_id'])){
		$project_filter = "";
		if($skulliance == true){
			$project_filter = " AND (project_id <= '7' OR project_id = '15')";
		}else{
			$project_filter = " AND project_id > '7' AND project_id != '15'";
		}
		$sql = "SELECT balance, project_id, projects.currency AS currency FROM balances INNER JOIN projects ON balances.project_id = projects.id WHERE user_id = '".$_SESSION['userData']['user_id']."' ".$project_filter;
		$result = $conn->query($sql);
	
		$balances = array();
		if ($result->num_rows > 0) {
		  // output data of each row
		  while($row = $result->fetch_assoc()) {
		    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
	        $balances[$row["currency"]] = $row["balance"];
		  }
		} else {
		  //echo "0 results";
		}
		return $balances;
	}
}

// Get minimum balance for crafting
function getMinimumBalance($conn){
	$sql = "SELECT balance, project_id FROM balances WHERE user_id = '".$_SESSION['userData']['user_id']."' AND project_id < '7' ORDER BY balance ASC LIMIT 1";
	$result = $conn->query($sql);
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	return $row["balance"];
	  }
	} else {
	  //echo "0 results";
	}
}

// Craft DIAMOND
function craft($conn, $balance){
	$sql = "SELECT balance, project_id FROM balances INNER JOIN projects ON balances.project_id = projects.id WHERE user_id = '".$_SESSION['userData']['user_id']."' AND project_id < '7'";
	$result = $conn->query($sql);
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	updateBalance($conn, $_SESSION['userData']['user_id'], $row["project_id"], -$balance);
		logDebit($conn, $_SESSION['userData']['user_id'], 0, $balance, $row["project_id"], 1);
	  }
	} else {
	  //echo "0 results";
	}
	updateBalance($conn, $_SESSION['userData']['user_id'], 7, $balance);
	logCredit($conn, $_SESSION['userData']['user_id'], $balance, 7, 1);
}

// Shatter DIAMOND
function shatter($conn, $balance){
	$sql = "SELECT balance, project_id FROM balances INNER JOIN projects ON balances.project_id = projects.id WHERE user_id = '".$_SESSION['userData']['user_id']."' AND project_id < '7'";
	$result = $conn->query($sql);
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
    	updateBalance($conn, $_SESSION['userData']['user_id'], $row["project_id"], $balance);
		logCredit($conn, $_SESSION['userData']['user_id'], $balance, $row["project_id"], 1);
	  }
	} else {
	  //echo "0 results";
	}
	updateBalance($conn, $_SESSION['userData']['user_id'], 7, -$balance);
	logDebit($conn, $_SESSION['userData']['user_id'], 0, $balance, 7, 1);
}

// Burn CARBON, Craft DIAMOND
function burn($conn, $balance, $project_id){
	// Update CARBON Balance and Log Debit
    updateBalance($conn, $_SESSION['userData']['user_id'], $project_id, -$balance);
	logDebit($conn, $_SESSION['userData']['user_id'], 0, $balance, $project_id, 1);
	// Update DIAMOND Balance and Log Credit
	updateBalance($conn, $_SESSION['userData']['user_id'], 7, ($balance/100));
	logCredit($conn, $_SESSION['userData']['user_id'], ($balance/100), 7, 1);
}


// Log a specific user credit for nightly rewards
function logCredit($conn, $user_id, $amount, $project_id, $crafting=0, $bonus=0, $mission_id=0, $location_id=0, $raid_id=0, $gauntlet_encounter_id=0) {
	$sql = "INSERT INTO transactions (type, user_id, amount, project_id, crafting, bonus, mission_id, location_id, raid_id, gauntlet_encounter_id)
	VALUES ('credit', '".$user_id."', '".$amount."', '".$project_id."', '".$crafting."', '".$bonus."', '".$mission_id."', '".$location_id."', '".$raid_id."', '".$gauntlet_encounter_id."')";

	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Log a specific user debit for an item purchase
function logDebit($conn, $user_id, $item_id, $amount, $project_id, $crafting=0, $mission_id=0, $location_id=0, $raid_id=0) {
	$sql = "INSERT INTO transactions (type, user_id, item_id, amount, project_id, crafting, mission_id, location_id, raid_id)
	VALUES ('debit', '".$user_id."', '".$item_id."', '".$amount."', '".$project_id."', '".$crafting."', '".$mission_id."', '".$location_id."', '".$raid_id."')";

	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Display transaction history for user
function transactionHistory($conn) {
	if(isset($_SESSION['userData']['user_id'])){
		$sql = "SELECT transactions.type, amount, items.name, crafting, bonus, mission_id, location_id, raid_id, transactions.date_created, projects.currency AS currency, projects.name AS project_name, transactions.project_id AS project_id FROM transactions 
			    LEFT JOIN items ON transactions.item_id = items.id LEFT JOIN projects ON projects.id = transactions.project_id 
		        WHERE transactions.user_id='".$_SESSION['userData']['user_id']."' ORDER BY date_created DESC LIMIT 1000";
		$result = $conn->query($sql);
	
		echo "<table cellspacing='0' id='transactions'><tr><th align='left'>Date</th><th align='left'>Time</th><th align='center'>Type</th><th align='center'>Amount</th><th align='center'>Icon</th><th align='left'>Description</th></tr>";
		while($row = $result->fetch_assoc()) {
			$currency = "<img class='icon' src='icons/".strtolower($row["currency"]).".png'/>";
			$type = "<img class='icon' src='icons/".$row["type"].".png'/>";
			echo "<tr class='".$row["type"]."'>";
			$date = date("n-j-Y",strtotime("-1 hour", strtotime($row["date_created"])));
			$time = date("g:ia",strtotime("-1 hour", strtotime($row["date_created"])));
			if ($row["type"] == "credit"){
	    		echo "<td>".$date."</td><td>".$time."</td><td align='center'>".$type."</td><td align='center'>".number_format($row["amount"])." ".$row["currency"]."</td><td align='center'>";
				echo $currency;
				echo "</td><td>";
				if($row["crafting"] == 0){
					if($row["bonus"] == 1){
						echo "Daily Reward: ".$row["project_name"];
					}else if($row["mission_id"] != 0){
						$mission = getMission($conn, $row["mission_id"]);
						echo "Mission Reward: ".$mission["title"];
					}else if($row["raid_id"] != 0){
						echo "Raid Reward: Offense Success";
					}else{
						echo "Staking Reward: ".$row["project_name"];
					}
				}else{
					echo "Crafting";
				}
				echo "</td>";
			}else if ($row["type"] == "debit"){
				echo "<td>".$date."</td><td>".$time."</td><td align='center'>".$type."</td><td align='center'>".number_format($row["amount"])." ".$row["currency"]."</td>";
				echo "<td align='center'><img class='icon' src='icons/".strtolower($row["currency"]).".png'/></td>";
				if($row["crafting"] != 0){
					echo "<td>Crafting</td>";
				}
				if($row["name"] != ""){
					echo "<td>NFT Purchase: ".$row["name"]."</td>";
				}
				if($row["mission_id"] != 0){
					$mission = getMission($conn, $row["mission_id"]);
					echo "<td>Mission Cost: ".$mission["title"]."</td>";
				}
				if($row["location_id"] != 0){
					$locations = getLocationInfo($conn);
					echo "<td>Realm Upgrade: ".ucfirst($locations[$row["location_id"]]['name'])."</td>";
				}
				if($row["raid_id"] != 0){
					echo "<td>Raid Deduction: Defense Failure</td>";
				}
				
			}
			echo "</tr>";
	  	}
		echo "</table>";
	}
}

// Check transaction history for previous item purchase
function checkTransaction($conn, $item_id){
	$sql = "SELECT id FROM transactions WHERE user_id = '".$_SESSION['userData']['user_id']."' AND item_id='".$item_id."'";
	$result = $conn->query($sql);
	if ($result->num_rows > 0) {
	  // output data of each row
	  return true;
	  //echo "0 results";
	}else{
	  return false;
	}
}

// Get total NFTs staked
function getTotalNFTs($conn, $project_id=0){
	$where = "";
	$inner_join = "";
	if($project_id != 0){
		if($project_id == "15"){
			$inner_join = "INNER JOIN diamond_skulls ON diamond_skulls.nft_id = nfts.id ";
		}else{
			$where = "WHERE collections.project_id = '".$project_id."'";
		}
	}
	$sql = "SELECT COUNT(nfts.id) as total FROM nfts INNER JOIN users ON nfts.user_id=users.id INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id ".$inner_join.$where." AND nfts.user_id != '0'";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		echo "<ul class='leaderboard'><li><strong>Total NFTs Staked: </strong>".number_format($row["total"])."<br>";
	  }
	}
	
	$sql = "SELECT COUNT(DISTINCT user_id) as total FROM nfts INNER JOIN users ON nfts.user_id=users.id INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id ".$inner_join.$where." AND nfts.user_id != '0'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		echo "<strong>Total Stakers: </strong>".number_format($row["total"])."</li></ul>";
	  }
	}
}


// Get total NFTs staked count
function getTotalNFTCount($conn, $project_id=0){
	$where = "";
	$inner_join = "";
	if($project_id != 0){
		if($project_id == "15"){
			$inner_join = "INNER JOIN diamond_skulls ON diamond_skulls.nft_id = nfts.id ";
		}else{
			$where = "WHERE collections.project_id = '".$project_id."'";
		}
	}
	$sql = "SELECT COUNT(nfts.id) as total FROM nfts INNER JOIN users ON nfts.user_id=users.id INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id ".$inner_join.$where." AND nfts.user_id != '0'";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		echo number_format($row["total"]);
	  }
	}
}

// Get total Diamond Skulls staked
function getTotalDiamondSkulls($conn){
	$sql = "SELECT COUNT(nfts.id) as total FROM nfts INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id WHERE projects.id = '7' AND user_id != '0'";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
		return $row["total"];
	  }
	}
}

// Evaluate project delegation percentages and determine if Diamond Skulls get a bonus
function getDiamondSkullBonus($percentages){
	$bonus = true;
	foreach($percentages AS $project_id => $percentage){
		if($percentage < 100){
			$bonus = false;
		}
	}
	return $bonus;
}

// Calculate project delegation percentages based off of max/current delegations
function getProjectDelegationPercentages($conn){
	$diamond_skull_count = getTotalDiamondSkulls($conn);
	
	$max_delegations = array();
	$max_delegations[1] = $diamond_skull_count;
	$max_delegations[2] = $diamond_skull_count*2;
	$max_delegations[3] = $diamond_skull_count*3;
	$max_delegations[4] = $diamond_skull_count*4;
	$max_delegations[5] = $diamond_skull_count*4;
	$max_delegations[6] = $diamond_skull_count*5;
	
	$percentages = array();
	$project_delegations = getProjectDelegationTotals($conn);
	foreach($project_delegations AS $project_id => $total){
		$percentages[$project_id] = round($total/$max_delegations[$project_id]*100);
	}
	return $percentages;
}

function fireworks(){}

// Universal leaderboard renderer — called by all check*Leaderboard functions
// Realm Power leaderboard: ranks ACTIVE realms by total location levels
// (sum across the seven gameplay locations) so the strongest realms are
// visible at a glance without browsing the realms map. There is no fixed
// maximum: purchased upgrades cap at level 10 per location, but the raid
// defense reward (updateRealmLocationLevel credit) raises locations past
// 10 without limit, so strong defenders climb beyond 70 total over time.
// Offense/Defense chips use the same calculated ratings the realms list
// shows.
function checkRealmsLeaderboard($conn){
	$sql = "SELECT realms.id AS realm_id, realms.name AS realm_name, users.id AS user_id,
	               users.username, users.avatar, users.discord_id, users.visibility,
	               projects.currency AS currency,
	               COALESCE(SUM(realms_locations.level), 0) AS total_levels
	        FROM realms
	        INNER JOIN users ON users.id = realms.user_id
	        INNER JOIN projects ON projects.id = realms.project_id
	        LEFT JOIN realms_locations ON realms_locations.realm_id = realms.id
	             AND realms_locations.location_id IN (1,2,3,4,5,6,7)
	        WHERE realms.active = '1'
	        GROUP BY realms.id
	        ORDER BY total_levels DESC, realms.name ASC";
	$result = $conn->query($sql);
	if (!$result || $result->num_rows == 0) return;

	$lb_rows = [];
	$leaderboardCounter = 0;
	$last_total = -1;
	$third_total = -1;
	while($row = $result->fetch_assoc()) {
		$leaderboardCounter++;
		$total = intval($row['total_levels']);
		// Shared-rank trophy logic, same pattern as the other boards
		$trophy = "";
		if($leaderboardCounter == 1){
			$trophy = "first";
		}else if($leaderboardCounter == 2){
			if($last_total != $total){ $trophy = "second"; } else { $trophy = "first"; $leaderboardCounter--; }
		}else if($leaderboardCounter == 3){
			if($last_total != $total){ $trophy = "third"; $third_total = $total; } else { $trophy = "second"; $leaderboardCounter--; }
		}else if($leaderboardCounter > 3 && $third_total == $total){
			$trophy = "third"; $leaderboardCounter--;
		}else if($leaderboardCounter > 3 && $last_total == $total){
			$leaderboardCounter--;
		}
		if($leaderboardCounter <= 3){
			global $leaderboard_top3;
			$leaderboard_top3[] = ['username'=>$row['username'],'discord_id'=>$row['discord_id'],'avatar'=>$row['avatar'],'visibility'=>$row['visibility'],'score'=>'Level '.number_format($total)];
		}
		$highlight = (isset($_SESSION['userData']['user_id']) && $row['user_id'] == $_SESSION['userData']['user_id']);
		$offense = calculateRaidOffense($conn, $row['realm_id']);
		$defense = calculateRaidDefense($conn, $row['realm_id']);
		$avatar_url = avatar_url($row["discord_id"], $row["avatar"]);
		$name_html = htmlspecialchars($row['realm_name'])." <span style='opacity:.6'>&middot;</span> <a href='profile.php?username=".urlencode($row["username"])."'>".htmlspecialchars($row["username"])."</a>";
		$stats = [
			'Faction' => $row['currency'],
			'Level'   => number_format($total),
			'Offense' => "Lv ".$offense,
			'Defense' => "Lv ".$defense,
		];
		$lb_rows[] = ['rank'=>$leaderboardCounter,'trophy'=>$trophy,'avatar_url'=>$avatar_url,'name'=>$name_html,'highlight'=>$highlight,'stats'=>$stats];
		$last_total = $total;
	}
	// 'lb-list-wide' lets the identity column (realm name + owner) show in full
	// on desktop, since realm names run longer than the usual single username.
	renderLeaderboardList($lb_rows, 'lb-list-wide');
}

function renderLeaderboardList($rows, $listClass = '') {
    if(empty($rows)) return;
    echo "<div class='lb-list".($listClass !== '' ? ' '.$listClass : '')."'>";
    foreach($rows as $row) {
        $hl = !empty($row['highlight']) ? ' lb-highlight' : '';
        echo "<div class='lb-row".$hl."'>";
        // Rank / trophy
        echo "<div class='lb-rank'>";
        if(!empty($row['trophy'])) {
            echo "<img class='lb-trophy' src='/staking/icons/".$row['trophy'].".png'/>";
        } else {
            $n = intval($row['rank']);
            echo "<span class='lb-rank-num'>".($n<10?'0':'').$n.".</span>";
        }
        echo "</div>";
        // Identity
        echo "<div class='lb-ident'>";
        $av_url = !empty($row['avatar_url']) ? htmlspecialchars($row['avatar_url']) : '/staking/icons/skull.png';
        echo "<img class='lb-avatar".(!empty($row['faction'])?' lb-faction-icon':'')."' src='".$av_url."' onerror=\"this.src='/staking/icons/skull.png'\" loading='lazy'/>";
        echo "<span class='lb-name'>".$row['name']."</span>";
        echo "</div>";
        // Stats chips
        echo "<div class='lb-stats'>";
        foreach($row['stats'] as $label => $value) {
            echo "<div class='lb-stat'><div class='lb-stat-label'>".htmlspecialchars($label)."</div><div class='lb-stat-val'>".$value."</div></div>";
        }
        if(!empty($row['reward'])) {
            echo "<div class='lb-stat lb-reward'><div class='lb-stat-label'>Reward</div><div class='lb-stat-val'>".$row['reward']."</div></div>";
        }
        echo "</div>"; // lb-stats
        echo "</div>"; // lb-row
    }
    echo "</div>"; // lb-list
}

// Check leaderboard for discord and site display
function checkLeaderboard($conn, $clean, $project_id=0) {
	$where = "";
	$inner_join = "";
	if($project_id != 0){
		if($project_id == '15'){
			$inner_join = "INNER JOIN diamond_skulls ON diamond_skulls.nft_id = nfts.id ";
		}else{
			$where = "WHERE collections.project_id = '".$project_id."'";
		}
	}
	$sql = "SELECT nfts.id, nfts.user_id, COUNT(nfts.id) as total, users.username, users.visibility, users.discord_id AS discord_id, avatar, projects.id AS project_id, projects.discord_id AS project_discord_id, currency FROM nfts INNER JOIN users ON nfts.user_id=users.id INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id ".$inner_join.$where." GROUP BY nfts.user_id ORDER BY total DESC";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
	  // output data of each row
		// Clean output for discord leaderboard
		if($clean == "true") {
			$leaderboardCounter = 0;
			while($row = $result->fetch_assoc()) {
				$leaderboardCounter++;
				//$level = floor($row["total"]/100);
				echo $leaderboardCounter.". ".$row["username"].": ".$row["total"]." NFTs\n";
			}
		// Formatted output for website leaderboard
		} else {
			$fireworks = false;
			$leaderboardCounter = 0;
			$last_total = 0;
			$third_total = 0;
		  	//echo "<ul class='leaderboard'>";
			$lb_rows = [];
		  	while($row = $result->fetch_assoc()) {
				// Filter out project owners
				if(($row["discord_id"] == $row["project_discord_id"] && $row["project_discord_id"] != "772831523899965440" && $row["project_discord_id"] != "578386308406181918") || ($project_id == '5' && $row["discord_id"] == "183841115286405121")){
					// Do not generate row for project owners unless Oculus Orbus and filter out Kimosabe
				}else{
					$leaderboardCounter++;
					if($leaderboardCounter <= 3){ global $leaderboard_top3; $leaderboard_top3[] = ['username'=>$row['username'],'discord_id'=>$row['discord_id'],'avatar'=>$row['avatar'],'visibility'=>$row['visibility'],'score'=>number_format($row['total']).' NFTs']; }
					$width = 40;
					$trophy = "";
					if($leaderboardCounter == 1){
						//$width = 50;
						$trophy = "first";
						if(isset($_SESSION['userData']['user_id'])){
						if($_SESSION['userData']['user_id'] == $row["user_id"]){
							$fireworks = true;
						}
						}
					}else if($leaderboardCounter == 2){
						//$width = 45;
						if($last_total != $row["total"]){
							$trophy = "second";
						}else{
							$trophy = "first";
							$leaderboardCounter--;
						}
						if(isset($_SESSION['userData']['user_id'])){
						if($_SESSION['userData']['user_id'] == $row["user_id"]){
							$fireworks = true;
						}
						}
					}else if($leaderboardCounter == 3){
						//$width = 40;
						if($last_total != $row["total"]){
							$trophy = "third";
							$third_total = $row["total"];
						}else{
							$trophy = "second";
							$leaderboardCounter--;
						}
						if(isset($_SESSION['userData']['user_id'])){
						if($_SESSION['userData']['user_id'] == $row["user_id"]){
							$fireworks = true;
						}
						}
					}else if($leaderboardCounter > 3 && $third_total == $row["total"]){
						$trophy = "third";
						$leaderboardCounter--;
						if(isset($_SESSION['userData']['user_id'])){
						if($_SESSION['userData']['user_id'] == $row["user_id"]){
							$fireworks = true;
						}
						}
					}else if($leaderboardCounter > 3 && $last_total == $row["total"]){
						$leaderboardCounter--;
					}
					//$level = floor($row["xp"]/100);
					$highlight = "";
					if(isset($_SESSION['userData']['user_id'])){
						if($row["user_id"] == $_SESSION['userData']['user_id']){
							$highlight = "highlight";
						}
					}
					$current_balance = getCurrentBalance($conn, $row["user_id"], $project_id);
					if($current_balance == "false"){
						$current_balance = 0;
					}
					$delegated = "";
					$diamond_skull_count = "";
					if($project_id == "15"){
						$row["currency"] = "CARBON";
						$delegated = " Delegated";
						$diamond_skull_count = " - ".getDiamondSkullTotal($conn, $row["user_id"])." Diamond Skulls";
					}
					$avatar_url = ($row["avatar"] != "") ? avatar_url($row["discord_id"], $row["avatar"]) : '/staking/icons/skull.png';
					$name_html = "<a href='profile.php?username=".urlencode($row["username"])."'>".htmlspecialchars($row["username"])."</a>";
					$stats = ['NFTs' => $row["total"].$delegated.$diamond_skull_count, 'Points' => (($project_id != 0) ? number_format($current_balance)." ".$row["currency"] : number_format($current_balance))];
					$lb_rows[] = ['rank'=>$leaderboardCounter,'trophy'=>$trophy,'avatar_url'=>$avatar_url,'name'=>$name_html,'highlight'=>($highlight=="highlight"),'stats'=>$stats];
					$last_total = $row["total"];
				}
		  	}
			//echo "</ul>";
			renderLeaderboardList($lb_rows);
			if($fireworks){
				fireworks();
			}
		}
	} else {
	  //echo "0 results";
	}
}

function getTotalMissions($conn){
	$month_sql = "SELECT
    users.id AS user_id,
    SUM(IF(missions.status = '1', 1, 0)) AS success,
    SUM(IF(missions.status = '2', 1, 0)) AS failure,
    SUM(IF(missions.status = '0', 1, 0)) AS progress,
    COUNT(missions.id) AS total,
    SUM(quests.duration) AS total_duration
	FROM users
	INNER JOIN missions ON missions.user_id = users.id
	INNER JOIN quests ON quests.id = missions.quest_id
	WHERE users.id = '".$_SESSION['userData']['user_id']."'
	  AND DATE(missions.created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')
	GROUP BY users.id";

	$month_result = $conn->query($month_sql);

	$sql = "SELECT
    users.id AS user_id,
    SUM(IF(missions.status = '1', 1, 0)) AS success,
    SUM(IF(missions.status = '2', 1, 0)) AS failure,
    SUM(IF(missions.status = '0', 1, 0)) AS progress,
    COUNT(missions.id) AS total,
    SUM(quests.duration) AS total_duration
	FROM users
	INNER JOIN missions ON missions.user_id = users.id
	INNER JOIN quests ON quests.id = missions.quest_id
	WHERE users.id = '".$_SESSION['userData']['user_id']."'
	GROUP BY users.id";

	$result = $conn->query($sql);

	// --- This Month card data ---
	$m_score = 0; $m_total = 0; $m_progress = 0; $m_success = 0; $m_failure = 0; $m_duration = 0;
	if ($month_result && $month_result->num_rows > 0) {
		$month_row = $month_result->fetch_assoc();
		$m_total    = intval($month_row["total"]);
		$m_progress = intval($month_row["progress"]);
		$m_success  = intval($month_row["success"]);
		$m_failure  = intval($month_row["failure"]);
		$m_duration = intval($month_row["total_duration"]);
		$m_score    = calculateScore($m_duration, $m_success, $m_failure, $m_progress);
	}
	$m_completed = $m_total - $m_progress;
	$m_spct = ($m_completed > 0) ? round($m_success / $m_completed * 100, 1) : 0;
	$m_fpct = ($m_completed > 0) ? round($m_failure / $m_completed * 100, 1) : 0;

	echo "<div class='rs-grid'>";

	// This Month card
	echo "<div class='rs-card'>";
	echo "<div class='rs-card-period'><img class='missions-icon' src='icons/calendar.png'/> ".date('F')."</div>";
	echo "<div class='rs-score-label'>Score</div>";
	echo "<div class='rs-score'>".number_format($m_score)."</div>";
	echo "<div class='rs-stat-row'>";
	echo "<div class='rs-stat'><div class='rs-stat-value'>".number_format($m_total)."</div><div class='rs-stat-label'>Total Missions</div></div>";
	echo "<div class='rs-stat'><div class='rs-stat-value'>".$m_progress."</div><div class='rs-stat-label'>In Progress</div></div>";
	echo "<div class='rs-stat rs-success'><div class='rs-stat-value'>".number_format($m_success)." <span class='rs-pct'>".$m_spct."%</span></div><div class='rs-stat-label'>Success</div></div>";
	echo "<div class='rs-stat rs-failure'><div class='rs-stat-value'>".number_format($m_failure)." <span class='rs-pct'>".$m_fpct."%</span></div><div class='rs-stat-label'>Failure</div></div>";
	echo "</div>"; // rs-stat-row
	echo "<div class='rs-lb-link'><form action='leaderboards.php' method='post'><input type='hidden' name='filterby' value='monthly'/><input type='submit' class='small-button' value='".date("F")." Leaderboard'/></form></div>";
	echo "</div>"; // rs-card

	// All Time card
	if ($result && $result->num_rows > 0) {
		$row = $result->fetch_assoc();
		$a_total    = intval($row["total"]);
		$a_progress = intval($row["progress"]);
		$a_success  = intval($row["success"]);
		$a_failure  = intval($row["failure"]);
		$a_duration = intval($row["total_duration"]);
		$a_score    = calculateScore($a_duration, $a_success, $a_failure, $a_progress);
		$a_completed = $a_total - $a_progress;
		$a_spct = ($a_completed > 0) ? round($a_success / $a_completed * 100, 1) : 0;
		$a_fpct = ($a_completed > 0) ? round($a_failure / $a_completed * 100, 1) : 0;
		echo "<div class='rs-card'>";
		echo "<div class='rs-card-period'><img class='missions-icon' src='icons/infinity.png'/> All Time</div>";
		echo "<div class='rs-score-label'>Score</div>";
		echo "<div class='rs-score'>".number_format($a_score)."</div>";
		echo "<div class='rs-stat-row'>";
		echo "<div class='rs-stat'><div class='rs-stat-value'>".number_format($a_total)."</div><div class='rs-stat-label'>Total Missions</div></div>";
		echo "<div class='rs-stat'><div class='rs-stat-value'>".$a_progress."</div><div class='rs-stat-label'>In Progress</div></div>";
		echo "<div class='rs-stat rs-success'><div class='rs-stat-value'>".number_format($a_success)." <span class='rs-pct'>".$a_spct."%</span></div><div class='rs-stat-label'>Success</div></div>";
		echo "<div class='rs-stat rs-failure'><div class='rs-stat-value'>".number_format($a_failure)." <span class='rs-pct'>".$a_fpct."%</span></div><div class='rs-stat-label'>Failure</div></div>";
		echo "</div>"; // rs-stat-row
		echo "<div class='rs-lb-link'><form action='leaderboards.php' method='post'><input type='hidden' name='filterby' value='missions'/><input type='submit' class='small-button' value='All Time Leaderboard'/></form></div>";
		echo "</div>"; // rs-card
	}

	echo "</div>"; // rs-grid

	// Item Inventory
	$consumables = getCurrentAmounts($conn);
	if (!empty($consumables)) {
		echo "<div class='ms-inv-header'>Item Inventory</div>";
		echo "<div class='ms-inventory'>";
		foreach ($consumables as $id => $consumable) {
			$icon_name = strtolower(str_replace("%", "", str_replace(" ", "-", $consumable["name"])));
			echo "<div class='ms-inv-pill'>";
			echo "<img class='icon' style='border:0px' src='icons/".$icon_name.".png'/>";
			echo "<span class='ms-inv-name'>".$consumable["name"]."</span>";
			echo "<span class='ms-inv-amount'>".$consumable["amount"]."</span>";
			echo "</div>";
		}
		echo "</div>";
	}
}

// Calculate score for mission stats and monthly and all time high leaderboards
function calculateScore($total_duration, $success, $failure, $progress){
	return round(((($total_duration+($success*2))-($failure/2))-$progress)+1);
}

//=============================================================================
// DROP SHIP / OCULUS LOUNGE LEADERBOARDS
//
// Drop Ship and Oculus Lounge live in a SEPARATE database on the same MySQL
// server. Oculus Lounge is a Drop Ship reskin, so both are rows in the same
// `results` table separated by project_id: 1 = Drop Ship, 4 = Oculus Lounge.
// One function, two boards.
//
// READ-ONLY, and deliberately so. Drop Ship is quarantined -- it reaches into
// Skulliance to award MOON/DREAD and nothing reaches the other way. This is
// the first read in the opposite direction, so it is kept to the narrowest
// possible shape: one SELECT, no writes, no schema assumptions beyond the
// columns Drop Ship's own leaderboard already selects. If that direction is
// unwanted, the alternative is Drop Ship pushing its top scores into
// leaderboard_snapshots on its own cron -- same table, no reads from here.
//
// Only the hourly snapshot cron calls this, never a page load, so a slow or
// unreachable Drop Ship database degrades to a stale card rather than a
// hanging leaderboards page.
//=============================================================================
define('DROPSHIP_PROJECT_DROPSHIP', 1);
define('DROPSHIP_PROJECT_LOUNGE',   4);
/* The other three, ids straight from dropshipArtThemes() and
   dropshipRewardTokens(). 2 and 3 are reskins of Drop Ship paying DREAD; 5 is
   DHC2 Fighters paying MAXI, which is not a "theme" in dropshipArtThemes()
   but is a Drop Ship game with its own runs and its own board. */
define('DROPSHIP_PROJECT_DREADCITY', 2);
define('DROPSHIP_PROJECT_MERMAID',   3);
define('DROPSHIP_PROJECT_DHC',       5);

// Game art, used as the podium backdrop when the leader has no realm theme
// -- common here, since many Drop Ship players predate Skulliance entirely.
// Both verified live (200) before being referenced; images deploy by FTP
// outside this repo, so a wrong path fails silently as a flat background.
$DROPSHIP_BACKDROPS = array(
	DROPSHIP_PROJECT_DROPSHIP => '/staking/dropship/images/dropshipbackground.jpg',
	DROPSHIP_PROJECT_LOUNGE   => '/staking/dropship/oculus-lounge/oculusloungebackground.png',
	/* Verified 200 like the two above. Dread City and DHC are deliberately
	   absent: neither has a background file on the server, and
	   dropShipBackdrop() returning null is already the "flat background"
	   path -- naming a file that is not there would be a silent 404. */
	DROPSHIP_PROJECT_MERMAID  => '/staking/dropship/filthy-mermaid/filthymermaidbackground.jpg',
);

function dropShipBackdrop($ds_project_id) {
	global $DROPSHIP_BACKDROPS;
	return isset($DROPSHIP_BACKDROPS[$ds_project_id]) ? $DROPSHIP_BACKDROPS[$ds_project_id] : null;
}

// Second mysqli connection, using Drop Ship's own credentials.
//
// The include is FUNCTION-SCOPED on purpose. Both credential files define
// $servername/$username/$password/$dbname, so including Drop Ship's at top
// level would clobber Skulliance's copies. Inside a function they are locals
// and cannot reach the globals that built $conn. Drop Ship does exactly this
// in reverse -- see dropshipConnectedStakeAddresses() in dropship/db.php,
// which has the same reasoning written out at length.
//
// Cached statically: the snapshot refresh asks for two boards in one run and
// there is no reason to connect twice. `false` is a sticky failure so a down
// database is not retried per board.
function dropShipDbConnection() {
	static $ds = null;
	if ($ds !== null) return $ds === false ? null : $ds;

	$path = __DIR__ . '/dropship/credentials/db_credentials.php';
	if (!is_file($path)) {
		$ds = false;
		error_log('dropShipDbConnection: credentials not found at ' . $path);
		return null;
	}
	include $path;   // function scope -- see above
	$c = @new mysqli($servername, $username, $password, $dbname);
	if ($c->connect_error) {
		$ds = false;
		error_log('dropShipDbConnection: ' . $c->connect_error);
		return null;
	}
	$ds = $c;
	return $ds;
}

// $mode mirrors Drop Ship's own three boards:
//   'ath'    -> best single run ever      (its checkATHLeaderboard)
//   'weekly' -> the currently ACTIVE game (its checkLeaderboard)
//   'xp'     -> lifetime total score      (its checkXPLeaderboard)
// Called "weekly" rather than Drop Ship's "current" because its game rounds
// disperse rewards on the same cadence as everything else here, and the hub
// already speaks in All-Time / Weekly / Monthly.
function checkDropShipLeaderboard($conn, $ds_project_id, $mode = 'ath') {
	$ds = dropShipDbConnection();
	if (!$ds) {
		echo "<p>Scores are temporarily unavailable.</p>";
		return;
	}
	$ds_project_id = intval($ds_project_id);

	if ($mode === 'weekly') {
		// Drop Ship reads the active game from the session; from this side it
		// has to be looked up. Same query its own db.php uses.
		$gr = $ds->query("SELECT id FROM games WHERE active = 1 AND project_id = $ds_project_id LIMIT 1");
		$game_id = ($gr && $gr->num_rows > 0) ? intval($gr->fetch_assoc()['id']) : 0;
		if (!$game_id) {
			echo "<p>No game is running right now.</p>";
			return;
		}
		// Individual runs in the active game, not a per-player aggregate --
		// matching Drop Ship's own current board, where one player can hold
		// several places.
		$sql = "SELECT r.user_id, u.username, u.discord_id, u.avatar,
		               r.score AS max_score, 1 AS runs
		        FROM results r
		        INNER JOIN users u ON u.id = r.user_id
		        WHERE r.game_id = $game_id AND r.project_id = $ds_project_id
		        ORDER BY r.score DESC
		        LIMIT 100";
	} else if ($mode === 'xp') {
		$sql = "SELECT r.user_id, u.username, u.discord_id, u.avatar,
		               SUM(r.score) AS max_score, COUNT(*) AS runs
		        FROM results r
		        LEFT JOIN users u ON u.id = r.user_id
		        WHERE r.project_id = $ds_project_id
		        GROUP BY r.user_id
		        ORDER BY max_score DESC
		        LIMIT 100";
	} else {
		$sql = "SELECT r.user_id, u.username, u.discord_id, u.avatar,
		               MAX(r.score) AS max_score, COUNT(*) AS runs
		        FROM results r
		        LEFT JOIN users u ON u.id = r.user_id
		        WHERE r.project_id = $ds_project_id
		        GROUP BY r.user_id
		        ORDER BY max_score DESC
		        LIMIT 100";
	}
	$res = $ds->query($sql);
	if (!$res || $res->num_rows === 0) {
		echo "<p>No scores recorded yet.</p>";
		return;
	}

	$rows = array();
	$discord_ids = array();
	while ($row = $res->fetch_assoc()) {
		if (($row['username'] ?? '') === '') continue;   // orphaned result row
		$rows[] = $row;
		if (($row['discord_id'] ?? '') !== '') $discord_ids[] = $row['discord_id'];
	}
	if (empty($rows)) { echo "<p>No scores recorded yet.</p>"; return; }

	// Drop Ship predates Skulliance, so plenty of its players have no account
	// here. They are still LISTED -- a leaderboard that hid the actual best
	// players because they never signed up would simply be wrong -- they just
	// don't get a profile link. One lookup maps the ones who do.
	$linked = array();
	if (!empty($discord_ids)) {
		$esc = array();
		foreach ($discord_ids as $d) $esc[] = "'" . $conn->real_escape_string($d) . "'";
		$lr = $conn->query("SELECT username, discord_id FROM users WHERE discord_id IN (" . implode(',', $esc) . ")");
		if ($lr) while ($u = $lr->fetch_assoc()) $linked[$u['discord_id']] = $u['username'];
	}

	$fireworks          = false;
	$leaderboardCounter = 0;
	$last_score         = null;
	$third_score        = null;
	$lb_rows            = array();
	$my_discord         = $_SESSION['userData']['discord_id'] ?? '';

	foreach ($rows as $row) {
		$score = intval($row['max_score']);
		$leaderboardCounter++;

		$did        = $row['discord_id'] ?? '';
		$avatar_url = ($did !== '' && ($row['avatar'] ?? '') !== '')
			? avatar_url($did, $row['avatar'])
			: "icons/skull.png";

		if ($leaderboardCounter <= 3) {
			global $leaderboard_top3;
			$leaderboard_top3[] = array(
				'username'   => $row['username'],
				'discord_id' => $did,
				'avatar'     => $row['avatar'] ?? '',
				'visibility' => 1,
				'score'      => number_format($score),
			);
		}

		$trophy = "";
		if ($leaderboardCounter == 1) {
			$trophy = "first";
		} elseif ($leaderboardCounter == 2) {
			$trophy = ($last_score != $score) ? "second" : "first";
			if ($last_score == $score) $leaderboardCounter--;
		} elseif ($leaderboardCounter == 3) {
			if ($last_score != $score) { $trophy = "third"; $third_score = $score; }
			else { $trophy = "second"; $leaderboardCounter--; }
		} elseif ($leaderboardCounter > 3 && $third_score == $score) {
			$trophy = "third"; $leaderboardCounter--;
		} elseif ($leaderboardCounter > 3 && $last_score == $score) {
			$leaderboardCounter--;
		}

		$is_me     = ($my_discord !== '' && $did === $my_discord);
		if ($is_me) $fireworks = true;

		// Linked players get a profile link; everyone else is plain text.
		$name_html = isset($linked[$did])
			? "<a href='profile.php?username=" . urlencode($linked[$did]) . "'>" . htmlspecialchars($linked[$did]) . "</a>"
			: htmlspecialchars($row['username']);

		$lb_rows[] = array(
			'rank' => $leaderboardCounter, 'trophy' => $trophy, 'avatar_url' => $avatar_url,
			'name' => $name_html, 'highlight' => $is_me,
			// Column names follow the mode -- calling a lifetime XP total
			// "Best Score", or a single run's row "Runs: 1", would misdescribe
			// what the number is.
			'stats' => ($mode === 'xp')
				? array('Total XP' => number_format($score), 'Runs' => number_format(intval($row['runs'])))
				: (($mode === 'weekly')
					? array('Score' => number_format($score))
					: array('Best Score' => number_format($score), 'Runs' => number_format(intval($row['runs'])))),
			'reward' => '',
		);
		$last_score = $score;
	}

	renderLeaderboardList($lb_rows);
	if ($fireworks) fireworks();
}

// Missions Unlocked leaderboard -- ranks how FAR players have got through the
// mission ladders, not how many missions they've run.
//
// Deliberately a separate board from checkMissionsLeaderboard() above, which
// counts missions by outcome. Those measure different things and reward
// different play: you could run ten thousand level-1 missions and top the
// count board while having unlocked nothing at all. This one only moves when
// you actually get deeper.
//
// All-time only, and no payout -- it's a showcase board. Nothing here writes
// to the database or touches a balance.
function checkMissionsUnlockedLeaderboard($conn) {
	// Ceiling per project: how many levels that project's ladder has.
	$ceiling = array();
	$cr = $conn->query("SELECT project_id, MAX(level) AS max_level FROM quests GROUP BY project_id");
	if ($cr) {
		while ($row = $cr->fetch_assoc()) $ceiling[(int)$row['project_id']] = (int)$row['max_level'];
	}
	if (empty($ceiling)) {
		echo "<p>No missions are configured yet.</p>";
		return;
	}
	$global_total   = array_sum($ceiling);   // every level in the game
	$project_count  = count($ceiling);

	// Furthest level each user has SUCCESSFULLY completed, per project. One
	// grouped query for the whole board rather than per-user work.
	$progress = array();
	$pr = $conn->query("
		SELECT missions.user_id, quests.project_id, MAX(quests.level) AS max_done
		FROM missions
		INNER JOIN quests ON quests.id = missions.quest_id
		WHERE missions.status = '1'
		GROUP BY missions.user_id, quests.project_id
	");
	if ($pr) {
		while ($row = $pr->fetch_assoc()) {
			$progress[(int)$row['user_id']][(int)$row['project_id']] = (int)$row['max_done'];
		}
	}
	if (empty($progress)) {
		echo "<p>Nobody has completed a mission yet.</p>";
		return;
	}

	// Same unlock rule as the progress bars and autoMissions(): clearing
	// level N opens N+1, capped at the ladder's top. Projects a player has
	// never touched still contribute 1, because their first mission is
	// already open -- which keeps this number identical to the sum of what
	// they see under the icons on the missions page.
	//
	// That baseline is the same for everyone, so it shifts every total by a
	// constant and changes no rankings. Only users with at least one
	// completed mission are listed at all: without that, every registered
	// account would appear tied on the baseline and bury the people who
	// actually climbed anything.
	$totals = array();
	foreach ($progress as $uid => $per_project) {
		$unlocked = 0;
		$complete = 0;
		foreach ($ceiling as $pid => $top) {
			$done = isset($per_project[$pid]) ? $per_project[$pid] : 0;
			$open = min($done + 1, $top);
			$unlocked += $open;
			if ($open >= $top) $complete++;
		}
		$totals[$uid] = array('unlocked' => $unlocked, 'complete' => $complete);
	}

	// Furthest first; ties broken by how many ladders are finished outright.
	uasort($totals, function($a, $b) {
		if ($a['unlocked'] !== $b['unlocked']) return $b['unlocked'] - $a['unlocked'];
		return $b['complete'] - $a['complete'];
	});

	$uid_list = implode(',', array_map('intval', array_keys($totals)));
	$users_r  = $conn->query("SELECT id, username, discord_id, avatar, visibility FROM users WHERE id IN ($uid_list)");
	$users    = array();
	if ($users_r) { while ($u = $users_r->fetch_assoc()) $users[(int)$u['id']] = $u; }

	$fireworks          = false;
	$leaderboardCounter = 0;
	$last_score         = null;
	$third_score        = null;
	$lb_rows            = array();

	foreach ($totals as $uid => $data) {
		if (!isset($users[$uid])) continue;   // deleted account with surviving missions
		$u     = $users[$uid];
		$score = array($data['unlocked'], $data['complete']);
		$leaderboardCounter++;

		if ($leaderboardCounter <= 3) {
			global $leaderboard_top3;
			$leaderboard_top3[] = array(
				'username'   => $u['username'],
				'discord_id' => $u['discord_id'],
				'avatar'     => $u['avatar'],
				'visibility' => $u['visibility'],
				'score'      => number_format($data['unlocked']) . ' / ' . number_format($global_total),
			);
		}

		$trophy = "";
		if ($leaderboardCounter == 1) {
			$trophy = "first";
		} elseif ($leaderboardCounter == 2) {
			$trophy = ($last_score != $score) ? "second" : "first";
			if ($last_score == $score) $leaderboardCounter--;
		} elseif ($leaderboardCounter == 3) {
			if ($last_score != $score) { $trophy = "third"; $third_score = $score; }
			else { $trophy = "second"; $leaderboardCounter--; }
		} elseif ($leaderboardCounter > 3 && $third_score == $score) {
			$trophy = "third"; $leaderboardCounter--;
		} elseif ($leaderboardCounter > 3 && $last_score == $score) {
			$leaderboardCounter--;
		}

		if (isset($_SESSION['userData']['user_id']) && $_SESSION['userData']['user_id'] == $uid) $fireworks = true;

		$highlight  = isset($_SESSION['userData']['user_id']) && $uid == $_SESSION['userData']['user_id'];
		$avatar_url = avatar_url($u['discord_id'], $u['avatar']);
		$name_html  = "<a href='profile.php?username=" . urlencode($u['username']) . "'>" . htmlspecialchars($u['username']) . "</a>";
		$pct        = $global_total > 0 ? (int)round(($data['unlocked'] / $global_total) * 100) : 0;
		$stats      = array(
			'Unlocked'  => number_format($data['unlocked']) . ' / ' . number_format($global_total),
			'Progress'  => $pct . '%',
			'Completed' => number_format($data['complete']) . ' / ' . number_format($project_count),
		);
		$lb_rows[] = array('rank' => $leaderboardCounter, 'trophy' => $trophy, 'avatar_url' => $avatar_url, 'name' => $name_html, 'highlight' => $highlight, 'stats' => $stats, 'reward' => '');
		$last_score = $score;
	}

	renderLeaderboardList($lb_rows);
	if ($fireworks) fireworks();
}

function checkMissionsLeaderboard($conn, $monthly=false, $rewards=false){
	$carbon = 100000;
	$where = "";
	if($monthly){
		$where = "WHERE DATE(missions.created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')";
	}
	if($rewards){
		$where = "WHERE DATE(missions.created_date) >= DATE_FORMAT((CURDATE() - INTERVAL 1 MONTH),'%Y-%m-01')";
	}
	$sql = "SELECT (SELECT COUNT(success_missions.id) FROM missions AS success_missions INNER JOIN users AS success_users ON success_users.id = success_missions.user_id 
					WHERE success_missions.status = '1' AND success_users.id = users.id ".str_replace("WHERE", "AND", str_replace("missions", "success_missions", $where)).") AS success, 
	               
				   (SELECT COUNT(failed_missions.id) FROM missions AS failed_missions INNER JOIN users AS failed_users ON failed_users.id = failed_missions.user_id 
				    WHERE failed_missions.status = '2' AND failed_users.id = users.id ".str_replace("WHERE", "AND", str_replace("missions", "failed_missions", $where)).") AS failure, 
				   
				   (SELECT COUNT(progress_missions.id) FROM missions AS progress_missions INNER JOIN users AS progress_users ON progress_users.id = progress_missions.user_id 
				    WHERE progress_missions.status = '0' AND progress_users.id = users.id ".str_replace("WHERE", "AND", str_replace("missions", "progress_missions", $where)).") AS progress, 
	        
			COUNT(missions.id) AS total, SUM(quests.duration) AS total_duration, users.id AS user_id, discord_id, username, avatar, discord_id, visibility 
		    FROM users INNER JOIN missions ON missions.user_id = users.id INNER JOIN quests ON quests.id = missions.quest_id ".$where." GROUP BY users.id ORDER BY total DESC";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
		$lb_rows = [];
		if($monthly){
			// monthly mode — reward column will be included in lb_rows
		}
		$fireworks = false;
		$leaderboardCounter = 0;
		$last_total = 0;
		$third_total = 0;
		$width = 40;
		$missions = array();
		$index = 0;
		$description = "";
		$counter = 0;
		while($row = $result->fetch_assoc()) {
			$missions[$index] = array();
			$missions[$index]["visibility"] = $row["visibility"];
			$missions[$index]["user_id"] = $row["user_id"];
			$missions[$index]["total"] = $row["total"];
			$missions[$index]["user_id"] = $row["user_id"];
			$missions[$index]["discord_id"] = $row["discord_id"];
			$missions[$index]["avatar"] = $row["avatar"];
			$missions[$index]["username"] = $row["username"];
			$missions[$index]["success"] = $row["success"];
			$missions[$index]["failure"] = $row["failure"];
			$missions[$index]["progress"] = $row["progress"];
			$missions[$index]["score"] = calculateScore($row["total_duration"], $row["success"], $row["failure"], $row["progress"]);
			$index++;
		}
		array_sort_by_column($missions, "score");
		foreach($missions AS $index => $row){
			$leaderboardCounter++;
			$counter++;
			if($leaderboardCounter <= 3){ global $leaderboard_top3; $leaderboard_top3[] = ['username'=>$row['username'],'discord_id'=>$row['discord_id'],'avatar'=>$row['avatar'],'visibility'=>$row['visibility'],'score'=>number_format($row['score']).' pts']; }
			$trophy = "";
			if($leaderboardCounter == 1){
				//$width = 50;
				$trophy = "first";
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 2){
				//$width = 45;
				if($last_total != $row["score"]){
					$trophy = "second";
				}else{
					$trophy = "first";
					$leaderboardCounter--;
				}
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 3){
				//$width = 40;
				if($last_total != $row["score"]){
					$trophy = "third";
					$third_total = $row["score"];
				}else{
					$trophy = "second";
					$leaderboardCounter--;
				}
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $third_total == $row["score"]){
				$trophy = "third";
				$leaderboardCounter--;
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $last_total == $row["score"]){
				$leaderboardCounter--;
			}
			$highlight = "";
			if(isset($_SESSION['userData']['user_id'])){
				if($row["user_id"] == $_SESSION['userData']['user_id']){
					$highlight = "highlight";
				}
			}
			$avatar_url = avatar_url($row["discord_id"], $row["avatar"]);
			$name_html = "<a href='profile.php?username=".urlencode($row["username"])."'>".htmlspecialchars($row["username"])."</a>";
			$stats = ['Score'=>number_format($row["score"]),'Missions'=>number_format($row["total"]),'Success'=>number_format($row["success"]),'Failure'=>number_format($row["failure"]),'In Progress'=>$row["progress"]];
			$reward_col = $monthly ? number_format(round($carbon/$leaderboardCounter))." CARBON = ".number_format(floor(round($carbon/$leaderboardCounter)/100))." DIAMOND" : '';
			$lb_rows[] = ['rank'=>$leaderboardCounter,'trophy'=>$trophy,'avatar_url'=>$avatar_url,'name'=>$name_html,'highlight'=>($highlight=="highlight"),'stats'=>$stats,'reward'=>$reward_col];
			$last_total = $row["score"];
			if($rewards){
				updateBalance($conn, $row["user_id"], 15, round($carbon/$leaderboardCounter));
				logCredit($conn, $row["user_id"], round($carbon/$leaderboardCounter), 15);
				
				// Limit number of rows added to description to prevent going over Discord notification text length limit
				if($counter <= 45){
					$description .= "- ".(($leaderboardCounter<10)?"0":"").$leaderboardCounter." "."<@".$row["discord_id"]."> - Score: ".$row["score"].", Total: ".$row["total"]."\r\n";
					//$description .= "        "."Success: ".$row["success"].", Failure: ".$row["failure"].", In Progress: ".$row["progress"]."\r\n";
					$description .= "        ".number_format(round($carbon/$leaderboardCounter))." CARBON = ".number_format(floor(round($carbon/$leaderboardCounter)/100))." DIAMOND\r\n";
				}
			}
		}
		if($rewards){
			$last_month = date('F', strtotime('last month'));
			$title = $last_month." Missions Leaderboard Results";
			$imageurl = "";
			discordmsg($title, $description, $imageurl, "https://skulliance.io/staking");
		}
		renderLeaderboardList($lb_rows);
		if($fireworks){
			fireworks();
		}
	}
}

function checkRaidsLeaderboard($conn, $monthly=false, $rewards=false){
	$carbon = 1000000;
	$where = "";
	if($monthly){
		$where = "WHERE DATE(raids.created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')";
	}
	if($rewards){
		$where = "WHERE DATE(raids.created_date) >= DATE_FORMAT((CURDATE() - INTERVAL 1 MONTH),'%Y-%m-01')";
	}
	$sql = "SELECT (SELECT COUNT(success_raids.id) FROM raids AS success_raids INNER JOIN realms AS success_realms ON success_realms.id = success_raids.offense_id INNER JOIN users AS success_users ON success_users.id = success_realms.user_id 
					WHERE success_raids.outcome = '1' AND success_users.id = users.id ".str_replace("WHERE", "AND", str_replace("raids", "success_raids", $where)).") AS success, 
	               
				   (SELECT COUNT(failed_raids.id) FROM raids AS failed_raids INNER JOIN realms AS failed_realms ON failed_realms.id = failed_raids.offense_id INNER JOIN users AS failed_users ON failed_users.id = failed_realms.user_id 
				    WHERE failed_raids.outcome = '2' AND failed_users.id = users.id ".str_replace("WHERE", "AND", str_replace("raids", "failed_raids", $where)).") AS failure, 
				   
				   (SELECT COUNT(progress_raids.id) FROM raids AS progress_raids INNER JOIN realms AS progress_realms ON progress_realms.id = progress_raids.offense_id INNER JOIN users AS progress_users ON progress_users.id = progress_realms.user_id 
				    WHERE progress_raids.outcome = '0' AND progress_users.id = users.id ".str_replace("WHERE", "AND", str_replace("raids", "progress_raids", $where)).") AS progress, 
	        
			COUNT(raids.id) AS total, SUM(raids.duration) AS total_duration, users.id AS user_id, users.discord_id AS discord_id, project_id, currency, username, avatar, visibility 
		    FROM users INNER JOIN realms ON users.id = realms.user_id INNER JOIN projects ON projects.id = realms.project_id INNER JOIN raids ON raids.offense_id = realms.id ".($where ? $where." AND realms.active = '1'" : "WHERE realms.active = '1'")." GROUP BY users.id ORDER BY total DESC";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
		$lb_rows = [];
		if($monthly){
			// monthly mode — reward column will be included in lb_rows
		}
		$fireworks = false;
		$leaderboardCounter = 0;
		$last_total = 0;
		$third_total = 0;
		$width = 40;
		$raids = array();
		$index = 0;
		$description = "";
		$counter = 0;
		while($row = $result->fetch_assoc()) {
			$raids[$index] = array();
			$raids[$index]["visibility"] = $row["visibility"];
			$raids[$index]["user_id"] = $row["user_id"];
			$raids[$index]["total"] = $row["total"];
			$raids[$index]["user_id"] = $row["user_id"];
			$raids[$index]["discord_id"] = $row["discord_id"];
			$raids[$index]["avatar"] = $row["avatar"];
			$raids[$index]["username"] = $row["username"];
			$raids[$index]["success"] = $row["success"];
			$raids[$index]["failure"] = $row["failure"];
			$raids[$index]["progress"] = $row["progress"];
			$raids[$index]["currency"] = $row["currency"];
			$raids[$index]["score"] = calculateScore($row["total_duration"], $row["success"], $row["failure"], $row["progress"]);
			$index++;
		}
		array_sort_by_column($raids, "score");
		foreach($raids AS $index => $row){
			$leaderboardCounter++;
			$counter++;
			if($leaderboardCounter <= 3){ global $leaderboard_top3; $leaderboard_top3[] = ['username'=>$row['username'],'discord_id'=>$row['discord_id'],'avatar'=>$row['avatar'],'visibility'=>$row['visibility'],'score'=>number_format($row['score']).' pts']; }
			$trophy = "";
			if($leaderboardCounter == 1){
				//$width = 50;
				$trophy = "first";
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 2){
				//$width = 45;
				if($last_total != $row["score"]){
					$trophy = "second";
				}else{
					$trophy = "first";
					$leaderboardCounter--;
				}
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 3){
				//$width = 40;
				if($last_total != $row["score"]){
					$trophy = "third";
					$third_total = $row["score"];
				}else{
					$trophy = "second";
					$leaderboardCounter--;
				}
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $third_total == $row["score"]){
				$trophy = "third";
				$leaderboardCounter--;
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $last_total == $row["score"]){
				$leaderboardCounter--;
			}
			$highlight = "";
			if(isset($_SESSION['userData']['user_id'])){
				if($row["user_id"] == $_SESSION['userData']['user_id']){
					$highlight = "highlight";
				}
			}
			$avatar_url = avatar_url($row["discord_id"], $row["avatar"]);
			$name_html = "<a href='profile.php?username=".urlencode($row["username"])."'>".htmlspecialchars($row["username"])."</a>";
			$stats = ['Faction'=>$row["currency"],'Score'=>number_format($row["score"]),'Raids'=>number_format($row["total"]),'Rewards'=>number_format($row["success"]),'Penalties'=>number_format($row["failure"]),'In Progress'=>$row["progress"]];
			$reward_col = $monthly ? number_format(round($carbon/$leaderboardCounter))." CARBON = ".number_format(floor(round($carbon/$leaderboardCounter)/100))." DIAMOND" : '';
			$lb_rows[] = ['rank'=>$leaderboardCounter,'trophy'=>$trophy,'avatar_url'=>$avatar_url,'name'=>$name_html,'highlight'=>($highlight=="highlight"),'stats'=>$stats,'reward'=>$reward_col];
			$last_total = $row["score"];
			if($rewards){
				updateBalance($conn, $row["user_id"], 15, round($carbon/$leaderboardCounter));
				logCredit($conn, $row["user_id"], round($carbon/$leaderboardCounter), 15);
				
				// Limit number of rows added to description to prevent going over Discord notification text length limit
				if($counter <= 45){
					$description .= "- ".(($leaderboardCounter<10)?"0":"").$leaderboardCounter." "."<@".$row["discord_id"]."> - Score: ".$row["score"].", Total: ".$row["total"]."\r\n";
					//$description .= "        "."Success: ".$row["success"].", Failure: ".$row["failure"].", In Progress: ".$row["progress"]."\r\n";
					$description .= "        ".number_format(round($carbon/$leaderboardCounter))." CARBON = ".number_format(floor(round($carbon/$leaderboardCounter)/100))." DIAMOND\r\n";
				}
			}
		}
		if($rewards){
			$last_month = date('F', strtotime('last month'));
			$title = $last_month." Raids Leaderboard Results";
			$imageurl = "";
			discordmsg($title, $description, $imageurl, "https://skulliance.io/staking");
		}
		renderLeaderboardList($lb_rows);
		if($fireworks){
			fireworks();
		}
	}
}

function checkFactionsLeaderboard($conn, $monthly=false, $rewards=false){
	$points = 10000;
	$where = "";
	if($monthly){
		$where = "WHERE DATE(raids.created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')";
	}
	if($rewards){
		$where = "WHERE DATE(raids.created_date) >= DATE_FORMAT((CURDATE() - INTERVAL 1 MONTH),'%Y-%m-01')";
	}
	
	$sql = "SELECT 
    realms.project_id AS project_id,
    projects.name AS project_name,
    projects.currency AS currency, -- Currency is from the projects table, no need for aggregation
    SUM(CASE WHEN raids.outcome = '1' THEN 1 ELSE 0 END) AS success,
    SUM(CASE WHEN raids.outcome = '2' THEN 1 ELSE 0 END) AS failure,
    SUM(CASE WHEN raids.outcome = '0' THEN 1 ELSE 0 END) AS progress,
    COUNT(raids.id) AS total,
    SUM(raids.duration) AS total_duration
	FROM 
    users 
    INNER JOIN realms ON users.id = realms.user_id 
    INNER JOIN projects ON projects.id = realms.project_id 
    INNER JOIN raids ON raids.offense_id = realms.id ".$where." 
    GROUP BY 
    realms.project_id
	ORDER BY 
    total DESC;";
	
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
		$lb_rows = [];
		if($monthly){
			// monthly mode — reward column will be included in lb_rows
		}
		$fireworks = false;
		$leaderboardCounter = 0;
		$last_total = 0;
		$third_total = 0;
		$width = 40;
		$raids = array();
		$index = 0;
		$description = "";
		$counter = 0;
		while($row = $result->fetch_assoc()) {
			$raids[$index] = array();
			$raids[$index]["project_id"] = $row["project_id"];
			$raids[$index]["project_name"] = $row["project_name"];
			$raids[$index]["currency"] = $row["currency"];
			$raids[$index]["total"] = $row["total"];
			$raids[$index]["success"] = $row["success"];
			$raids[$index]["failure"] = $row["failure"];
			$raids[$index]["progress"] = $row["progress"];
			$raids[$index]["score"] = calculateScore($row["total_duration"], $row["success"], $row["failure"], $row["progress"]);
			$index++;
		}
		array_sort_by_column($raids, "score");
		foreach($raids AS $index => $row){
			$leaderboardCounter++;
			$counter++;
			if($leaderboardCounter <= 3){ global $leaderboard_top3; $leaderboard_top3[] = ['faction'=>true,'project_id'=>$row['project_id'],'project_name'=>$row['project_name'],'currency'=>$row['currency'],'score'=>number_format($row['score']).' pts']; }
			$trophy = "";
			$realm = getRealmInfo($conn);
			$project_id = $realm["project_id"];
			if($leaderboardCounter == 1){
				//$width = 50;
				$trophy = "first";
				if(isset($project_id)){
					if($project_id == $row["project_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 2){
				//$width = 45;
				if($last_total != $row["score"]){
					$trophy = "second";
				}else{
					$trophy = "first";
					$leaderboardCounter--;
				}
				if(isset($project_id)){
					if($project_id == $row["project_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 3){
				//$width = 40;
				if($last_total != $row["score"]){
					$trophy = "third";
					$third_total = $row["score"];
				}else{
					$trophy = "second";
					$leaderboardCounter--;
				}
				if(isset($project_id)){
					if($project_id == $row["project_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $third_total == $row["score"]){
				$trophy = "third";
				$leaderboardCounter--;
				if(isset($project_id)){
					if($project_id == $row["project_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $last_total == $row["score"]){
				$leaderboardCounter--;
			}
			$highlight = "";
			if(isset($project_id)){
				if($row["project_id"] == $project_id){
					$highlight = "highlight";
				}
			}
			$avatar_url = '/staking/icons/'.strtolower($row["currency"]).'.png';
			$name_html = htmlspecialchars($row["project_name"]);
			$member_count = count(getFactionUserIDs($conn, $row["project_id"]));
			$stats = ['Members'=>$member_count,'Score'=>number_format($row["score"]),'Raids'=>number_format($row["total"]),'Rewards'=>number_format($row["success"]),'Penalties'=>number_format($row["failure"]),'In Progress'=>$row["progress"]];
			$reward_col = $monthly ? number_format(round($points/$leaderboardCounter))." ".$row["currency"] : '';
			$lb_rows[] = ['rank'=>$leaderboardCounter,'trophy'=>$trophy,'avatar_url'=>$avatar_url,'name'=>$name_html,'highlight'=>($highlight=="highlight"),'faction'=>true,'stats'=>$stats,'reward'=>$reward_col];
			$last_total = $row["score"];
			if($rewards){
				$user_ids = getFactionUserIDs($conn, $row["project_id"]);
				foreach($user_ids AS $id => $user_id){
					updateBalance($conn, $user_id, $row["project_id"], round($points/$leaderboardCounter));
					logCredit($conn, $user_id, round($points/$leaderboardCounter), $row["project_id"]);
				}
				
				// Limit number of rows added to description to prevent going over Discord notification text length limit
				if($counter <= 45){
					$description .= "- ".(($leaderboardCounter<10)?"0":"").$leaderboardCounter." "."".$row["project_name"]." - Score: ".$row["score"].", Total: ".$row["total"]."\r\n";
					//$description .= "        "."Success: ".$row["success"].", Failure: ".$row["failure"].", In Progress: ".$row["progress"]."\r\n";
					$description .= "        ".number_format(round($points/$leaderboardCounter))." ".$row["currency"]." rewarded to each member of this faction.\r\n";
				}
			}
		}
		if($rewards){
			$last_month = date('F', strtotime('last month'));
			$title = $last_month." Factions Leaderboard Results";
			$imageurl = "";
			discordmsg($title, $description, $imageurl, "https://skulliance.io/staking");
		}
		renderLeaderboardList($lb_rows);
		if($fireworks){
			fireworks();
		}
	}
}



// Check Daily Rewards Streak Leaderboard
function checkStreaksLeaderboard($conn, $monthly=false, $rewards=false){
	$carbon = 10000;
	$where = "";
	if($monthly){
		$where = "DATE(transactions.date_created) >= DATE_FORMAT(CURDATE(),'%Y-%m-01') AND";
	}
	if($rewards){
		$where = "DATE(transactions.date_created) >= DATE_FORMAT((CURDATE() - INTERVAL 1 MONTH),'%Y-%m-01') AND";
	}
	$sql =" SELECT COUNT(transactions.id) AS streak_total, user_id, discord_id, avatar, visibility, username, streak FROM transactions INNER JOIN users ON users.id = transactions.user_id WHERE ".$where." bonus = '1' AND ".dailyStreakAmountSql()." GROUP BY user_id ORDER BY streak_total DESC, streak DESC";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
		$fireworks = false;
		$leaderboardCounter = 0;
		$last_total = 0;
		$third_total = 0;
		$width = 40;
		$score = 0;
		$description = "";
		$counter = 0;
		$lb_rows = [];
		if($monthly){
			// monthly mode — reward column will be included in lb_rows
		}
		while($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			if($leaderboardCounter <= 3){ global $leaderboard_top3; $leaderboard_top3[] = ['username'=>$row['username'],'discord_id'=>$row['discord_id'],'avatar'=>$row['avatar'],'visibility'=>$row['visibility'],'score'=>number_format($row['streak_total']).' streaks']; }
			$trophy = "";
			$score = $row["streak_total"].$row["streak"];
			if($leaderboardCounter == 1){
				//$width = 50;
				$trophy = "first";
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 2){
				//$width = 45;
				if($last_total != $score){
					$trophy = "second";
				}else{
					$trophy = "first";
					$leaderboardCounter--;
				}
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 3){
				//$width = 40;
				if($last_total != $score){
					$trophy = "third";
					$third_total = $score;
				}else{
					$trophy = "second";
					$leaderboardCounter--;
				}
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $third_total == $score){
				$trophy = "third";
				$leaderboardCounter--;
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $last_total == $score){
				$leaderboardCounter--;
			}
			$highlight = "";
			if(isset($_SESSION['userData']['user_id'])){
				if($row["user_id"] == $_SESSION['userData']['user_id']){
					$highlight = "highlight";
				}
			}
				$avatar_url = avatar_url($row["discord_id"], $row["avatar"]);
			$name_html = "<a href='profile.php?username=".urlencode($row["username"])."'>".htmlspecialchars($row["username"])."</a>";
			$stats = ['Streaks'=>number_format($row["streak_total"]),'Current Streak'=>$row["streak"]." days"];
			$reward_col = $monthly ? number_format(round($carbon/$leaderboardCounter))." CARBON = ".number_format(floor(round($carbon/$leaderboardCounter)/100))." DIAMOND" : '';
			$lb_rows[] = ['rank'=>$leaderboardCounter,'trophy'=>$trophy,'avatar_url'=>$avatar_url,'name'=>$name_html,'highlight'=>($highlight=="highlight"),'stats'=>$stats,'reward'=>$reward_col];
			$last_total = $score;
			if($rewards){
				updateBalance($conn, $row["user_id"], 15, round($carbon/$leaderboardCounter));
				logCredit($conn, $row["user_id"], round($carbon/$leaderboardCounter), 15);
				
				// Limit number of rows added to description to prevent going over Discord notification text length limit
				if($counter <= 45){
					$description .= "- ".(($leaderboardCounter<10)?"0":"").$leaderboardCounter." "."<@".$row["discord_id"]."> Total: ".$row["streak_total"].", Current Streak: ".$row["streak"]."\r\n";
					$description .= "        ".number_format(round($carbon/$leaderboardCounter))." CARBON = ".number_format(floor(round($carbon/$leaderboardCounter)/100))." DIAMOND\r\n";
				}
			}
		}
		if($rewards){
			$last_month = date('F', strtotime('last month'));
			$title = $last_month." Daily Rewards Streaks Leaderboard Results";
			$imageurl = "";
			discordmsg($title, $description, $imageurl, "https://skulliance.io/staking");
		}
		renderLeaderboardList($lb_rows);
		if($fireworks){
			fireworks();
		}
	}else{
		echo "<p>No Streaks have been completed yet for the month of ".date("F").".</p>";
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterbystreak" id="filterbystreak" value="streaks"><input type="submit" class="small-button" value="View All Streaks Leaderboard"></form><br><br>';
		echo '<img style="width:100%;" src="images/todolist.png"/>';
	}
}

// Check Skull Swaps Leaderboard
function checkSkullSwapsLeaderboard($conn, $weekly=false, $rewards=false){
	$carbon = 25000;
	$where = "WHERE project_id = '0'";
	$attempts = "SUM(attempts) AS attempts";
	if($weekly || $rewards){
		$where = "WHERE reward = '0' AND project_id = '0'";
		$attempts = "attempts";
	}
	$sql =" SELECT ".($weekly ? "MAX" : "AVG")."(score) AS max_score, ".$attempts.", user_id, discord_id, avatar, visibility, username FROM scores INNER JOIN users ON users.id = scores.user_id ".$where." GROUP BY user_id ORDER BY max_score DESC";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
		$fireworks = false;
		$leaderboardCounter = 0;
		$last_total = 0;
		$third_total = 0;
		$width = 40;
		$score = 0;
		$description = "";
		$counter = 0;
		$lb_rows = [];
		if($weekly){
			// weekly mode — reward column will be included in lb_rows
		}
		while($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			if($leaderboardCounter <= 3){ global $leaderboard_top3; $leaderboard_top3[] = ['username'=>$row['username'],'discord_id'=>$row['discord_id'],'avatar'=>$row['avatar'],'visibility'=>$row['visibility'],'score'=>number_format($row['max_score']).' pts']; }
			$trophy = "";
			$score = $row["max_score"];
			if($leaderboardCounter == 1){
				//$width = 50;
				$trophy = "first";
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 2){
				//$width = 45;
				if($last_total != $score){
					$trophy = "second";
				}else{
					$trophy = "first";
					$leaderboardCounter--;
				}
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 3){
				//$width = 40;
				if($last_total != $score){
					$trophy = "third";
					$third_total = $score;
				}else{
					$trophy = "second";
					$leaderboardCounter--;
				}
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $third_total == $score){
				$trophy = "third";
				$leaderboardCounter--;
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $last_total == $score){
				$leaderboardCounter--;
			}
			$highlight = "";
			if(isset($_SESSION['userData']['user_id'])){
				if($row["user_id"] == $_SESSION['userData']['user_id']){
					$highlight = "highlight";
				}
			}
			$avatar_url = avatar_url($row["discord_id"], $row["avatar"]);
			$name_html = "<a href='profile.php?username=".urlencode($row["username"])."'>".htmlspecialchars($row["username"])."</a>";
			$score_label = $weekly ? "High Score" : "Avg High Score";
			$stats = [$score_label=>number_format($row["max_score"]),'Attempts'=>number_format($row["attempts"])];
			$reward_col = $weekly ? number_format(round($carbon/$leaderboardCounter))." CARBON = ".number_format(floor(round($carbon/$leaderboardCounter)/100))." DIAMOND" : '';
			$lb_rows[] = ['rank'=>$leaderboardCounter,'trophy'=>$trophy,'avatar_url'=>$avatar_url,'name'=>$name_html,'highlight'=>($highlight=="highlight"),'stats'=>$stats,'reward'=>$reward_col];
			$last_total = $score;
			if($rewards){
				updateBalance($conn, $row["user_id"], 15, round($carbon/$leaderboardCounter));
				logCredit($conn, $row["user_id"], round($carbon/$leaderboardCounter), 15);
				
				// Limit number of rows added to description to prevent going over Discord notification text length limit
				if($counter <= 45){
					$description .= "- ".(($leaderboardCounter<10)?"0":"").$leaderboardCounter." "."<@".$row["discord_id"]."> Score: ".number_format(round($row["max_score"])).", Attempts: ".$row["attempts"]."\r\n";
					$description .= "        ".number_format(round($carbon/$leaderboardCounter))." CARBON = ".number_format(floor(round($carbon/$leaderboardCounter)/100))." DIAMOND\r\n";
				}
			}
		}
		if($rewards){
			// Mark all current scores as rewarded
			resetSwapScores($conn);
				
			$title = "Weekly Skull Swap Leaderboard Results";
			$imageurl = "";
			discordmsg($title, $description, $imageurl, "https://skulliance.io/staking");
		}
		renderLeaderboardList($lb_rows);
		if($fireworks){
			fireworks();
		}
	}else{
		echo "<p>No Skull Swaps have been completed yet for the week.</p>";
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterbyswaps" id="filterbyswaps" value="swaps"><input type="submit" class="small-button" value="View All Swaps Leaderboard"></form><br><br>';
		echo '<img style="width:100%;" src="images/todolist.png"/>';
	}
}

// Check Boss Battles Leaderboard
function checkBossBattlesLeaderboard($conn, $weekly=false, $rewards=false){
	$points = 10000;
	$where = "";
	if($weekly || $rewards){
		$where = "WHERE reward = '0'";
	}
	$sql =" SELECT SUM(damage_dealt) AS damage_dealt_total, SUM(damage_taken) AS damage_taken_total, COUNT(encounters.id) AS encounters_total, user_id, discord_id, avatar, visibility, username FROM encounters INNER JOIN users ON users.id = encounters.user_id ".$where." GROUP BY user_id ORDER BY damage_dealt_total DESC";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
		$fireworks = false;
		$leaderboardCounter = 0;
		$last_total = 0;
		$third_total = 0;
		$width = 40;
		$score = 0;
		$description = "";
		$counter = 0;
		$lb_rows = [];
		if($weekly){
			// weekly mode — reward column will be included in lb_rows
		}
		while($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			if($leaderboardCounter <= 3){ global $leaderboard_top3; $leaderboard_top3[] = ['username'=>$row['username'],'discord_id'=>$row['discord_id'],'avatar'=>$row['avatar'],'visibility'=>$row['visibility'],'score'=>number_format($row['damage_dealt_total']).' dmg']; }
			$trophy = "";
			$score = $row["damage_dealt_total"];
			if($leaderboardCounter == 1){
				//$width = 50;
				$trophy = "first";
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 2){
				//$width = 45;
				if($last_total != $score){
					$trophy = "second";
				}else{
					$trophy = "first";
					$leaderboardCounter--;
				}
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 3){
				//$width = 40;
				if($last_total != $score){
					$trophy = "third";
					$third_total = $score;
				}else{
					$trophy = "second";
					$leaderboardCounter--;
				}
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $third_total == $score){
				$trophy = "third";
				$leaderboardCounter--;
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $last_total == $score){
				$leaderboardCounter--;
			}
			$highlight = "";
			if(isset($_SESSION['userData']['user_id'])){
				if($row["user_id"] == $_SESSION['userData']['user_id']){
					$highlight = "highlight";
				}
			}
			$avatar_url = avatar_url($row["discord_id"], $row["avatar"]);
			$name_html = "<a href='profile.php?username=".urlencode($row["username"])."'>".htmlspecialchars($row["username"])."</a>";
			$stats = ['Dmg Dealt'=>number_format($row["damage_dealt_total"]),'Dmg Taken'=>number_format($row["damage_taken_total"]),'Encounters'=>number_format($row["encounters_total"])];
			$reward_col = $weekly ? number_format(round($points/$leaderboardCounter))." CLAW/CARBON" : '';
			$lb_rows[] = ['rank'=>$leaderboardCounter,'trophy'=>$trophy,'avatar_url'=>$avatar_url,'name'=>$name_html,'highlight'=>($highlight=="highlight"),'stats'=>$stats,'reward'=>$reward_col];
			$last_total = $score;
			if($rewards){
				updateBalance($conn, $row["user_id"], 15, round($points/$leaderboardCounter));
				logCredit($conn, $row["user_id"], round($points/$leaderboardCounter), 15);
				updateBalance($conn, $row["user_id"], 36, round($points/$leaderboardCounter));
				logCredit($conn, $row["user_id"], round($points/$leaderboardCounter), 36);
				
				// Limit number of rows added to description to prevent going over Discord notification text length limit
				if($counter <= 45){
					$description .= "- ".(($leaderboardCounter<10)?"0":"").$leaderboardCounter." "."<@".$row["discord_id"]."> Damage Dealt: ".$row["damage_dealt_total"].", Damage Taken: ".$row["damage_taken_total"].", Encounters: ".$row["encounters_total"]."\r\n";
					$description .= "        ".number_format(round($points/$leaderboardCounter))." CLAW/CARBON \r\n";
				}
			}
		}
		if($rewards){
			// Distribute all Bounties based on damage dealt
			// Mark all current encounters as rewarded
			// Reset Player Health to NULL
			// Reset Boss Health to Max Health
			resetBossBattles($conn);
				
			$title = "Weekly Boss Battle Leaderboard Results";
			$imageurl = "";
			discordmsg($title, $description, $imageurl, "https://skulliance.io/staking");
		}
		renderLeaderboardList($lb_rows);
		if($fireworks){
			fireworks();
		}
	}else{
		echo "<p>No Boss Battles have been completed yet for the week.</p>";
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterbybosses" id="filterbybosses" value="bosses"><input type="submit" class="small-button" value="View All Boss Battles Leaderboard"></form><br><br>';
		echo '<img style="width:100%;" src="images/todolist.png"/>';
	}
}


// Check Gauntlets Leaderboard
// Ranks by sweeps (all 3 wins, no loss in a run) → total wins → fewest losses
function checkGauntletsLeaderboard($conn, $weekly=false, $rewards=false) {
	$carbon    = 25000;
	$max_wins  = GAUNTLET_MAX_WINS;
	$where     = ($weekly || $rewards) ? "WHERE g.reward = 0" : "";

	$sql = "
		SELECT
			u.id AS user_id, u.username, u.discord_id, u.avatar, u.visibility,
			SUM(CASE WHEN stats.wins >= $max_wins AND stats.losses = 0 THEN 1 ELSE 0 END) AS sweeps,
			SUM(stats.wins)   AS wins,
			SUM(stats.losses) AS losses
		FROM gauntlets g
		INNER JOIN users u ON u.id = g.user_id
		INNER JOIN (
			SELECT run_id,
			       SUM(outcome = 'win')  AS wins,
			       SUM(outcome = 'loss') AS losses
			FROM gauntlets_encounters
			WHERE outcome != 'pending'
			GROUP BY run_id
		) stats ON stats.run_id = g.id
		$where
		GROUP BY u.id
		ORDER BY sweeps DESC, wins DESC, losses ASC
	";
	$result = $conn->query($sql);

	if ($result && $result->num_rows > 0) {
		$fireworks          = false;
		$leaderboardCounter = 0;
		$last_score         = null;
		$third_score        = null;
		$description        = "";
		$counter            = 0;
		$lb_rows            = [];

		while ($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			// Composite score tuple for tie-detection
			$score = [$row['sweeps'], $row['wins'], $row['losses']];

			if ($leaderboardCounter <= 3) {
				global $leaderboard_top3;
				$leaderboard_top3[] = [
					'username'   => $row['username'],
					'discord_id' => $row['discord_id'],
					'avatar'     => $row['avatar'],
					'visibility' => $row['visibility'],
					'score'      => number_format($row['sweeps']) . ' sweeps · ' . number_format($row['wins']) . 'W',
				];
			}

			$trophy = "";
			if ($leaderboardCounter == 1) {
				$trophy = "first";
			} elseif ($leaderboardCounter == 2) {
				$trophy = ($last_score != $score) ? "second" : "first";
				if ($last_score == $score) $leaderboardCounter--;
			} elseif ($leaderboardCounter == 3) {
				if ($last_score != $score) { $trophy = "third"; $third_score = $score; }
				else { $trophy = "second"; $leaderboardCounter--; }
			} elseif ($leaderboardCounter > 3 && $third_score == $score) {
				$trophy = "third"; $leaderboardCounter--;
			} elseif ($leaderboardCounter > 3 && $last_score == $score) {
				$leaderboardCounter--;
			}

			if (isset($_SESSION['userData']['user_id']) && $_SESSION['userData']['user_id'] == $row['user_id']) $fireworks = true;

			$highlight   = isset($_SESSION['userData']['user_id']) && $row['user_id'] == $_SESSION['userData']['user_id'];
			$avatar_url  = avatar_url($row['discord_id'], $row['avatar']);
			$name_html   = "<a href='profile.php?username=" . urlencode($row['username']) . "'>" . htmlspecialchars($row['username']) . "</a>";
			$reward_col  = ($weekly || $rewards) ? number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND" : '';
			$stats       = [
				'Sweeps' => number_format($row['sweeps']),
				'Wins'   => number_format($row['wins']),
				'Losses' => number_format($row['losses']),
			];
			$lb_rows[] = ['rank' => $leaderboardCounter, 'trophy' => $trophy, 'avatar_url' => $avatar_url, 'name' => $name_html, 'highlight' => $highlight, 'stats' => $stats, 'reward' => $reward_col];
			$last_score = $score;

			if ($rewards) {
				updateBalance($conn, $row['user_id'], 15, round($carbon / $leaderboardCounter));
				logCredit($conn, $row['user_id'], round($carbon / $leaderboardCounter), 15);
				if ($counter <= 45) {
					$description .= "- " . (($leaderboardCounter < 10) ? "0" : "") . $leaderboardCounter . " <@" . $row['discord_id'] . "> Sweeps: " . $row['sweeps'] . ", Wins: " . $row['wins'] . ", Losses: " . $row['losses'] . "\r\n";
					$description .= "        " . number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND\r\n";
				}
			}
		}

		if ($rewards) {
			resetGauntlets($conn);
			discordmsg("⚔️ Weekly Gauntlet Leaderboard Results", $description, "", "https://skulliance.io/staking/leaderboards.php");
		}
		renderLeaderboardList($lb_rows);
		if ($fireworks) fireworks();
	} else {
		$scope = ($weekly || $rewards) ? "for the week" : "";
		echo "<p>No Gauntlet runs have been completed yet $scope.</p>";
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterby" value="gauntlets"><input type="submit" class="small-button" value="View All Gauntlets Leaderboard"></form><br><br>';
		echo '<img style="width:100%;" src="images/todolist.png"/>';
	}
}

function resetGauntlets($conn) {
	$sql = "UPDATE gauntlets SET reward = 1 WHERE reward = 0";
	if ($conn->query($sql) !== TRUE) {
		echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Crypt Crawl leaderboard -- same shape as checkGauntletsLeaderboard() above:
// $weekly filters to runs not yet counted toward a payout (reward=0, reset by
// resetCryptCrawls() below, same "unrewarded since last cycle" convention as
// Gauntlets rather than a calendar-week date filter); $rewards actually pays
// out and is only ever called from rewards.php's cron-triggered endpoint.
// Only resolved runs count (status won/lost) -- an in-progress delve isn't a
// result yet, same reasoning as Gauntlets excluding outcome='pending'.
// Ranked by wins first, then best single-run crypt depth reached (rooms
// cleared, out of the fixed 15-room deck-clear), then fewest losses.
function checkCryptCrawlLeaderboard($conn, $weekly=false, $rewards=false) {
	$carbon = 50000;
	$where  = ($weekly || $rewards) ? "AND cc.reward = 0" : "";

	$sql = "
		SELECT
			u.id AS user_id, u.username, u.discord_id, u.avatar, u.visibility,
			SUM(cc.status = 'won')  AS wins,
			SUM(cc.status = 'lost') AS losses,
			MAX(cc.rooms_cleared)   AS best_depth
		FROM cryptcrawls cc
		INNER JOIN users u ON u.id = cc.user_id
		WHERE cc.status IN ('won', 'lost') $where
		GROUP BY u.id
		ORDER BY wins DESC, best_depth DESC, losses ASC
	";
	$result = $conn->query($sql);

	if ($result && $result->num_rows > 0) {
		$fireworks          = false;
		$leaderboardCounter = 0;
		$last_score         = null;
		$third_score        = null;
		$description        = "";
		$counter            = 0;
		$lb_rows            = [];

		while ($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			// Composite score tuple for tie-detection
			$score = [intval($row['wins']), intval($row['best_depth']), intval($row['losses'])];

			if ($leaderboardCounter <= 3) {
				global $leaderboard_top3;
				$leaderboard_top3[] = [
					'username'   => $row['username'],
					'discord_id' => $row['discord_id'],
					'avatar'     => $row['avatar'],
					'visibility' => $row['visibility'],
					'score'      => number_format($row['wins']) . 'W · depth ' . min(intval($row['best_depth']), 15) . '/15',
				];
			}

			$trophy = "";
			if ($leaderboardCounter == 1) {
				$trophy = "first";
			} elseif ($leaderboardCounter == 2) {
				$trophy = ($last_score != $score) ? "second" : "first";
				if ($last_score == $score) $leaderboardCounter--;
			} elseif ($leaderboardCounter == 3) {
				if ($last_score != $score) { $trophy = "third"; $third_score = $score; }
				else { $trophy = "second"; $leaderboardCounter--; }
			} elseif ($leaderboardCounter > 3 && $third_score == $score) {
				$trophy = "third"; $leaderboardCounter--;
			} elseif ($leaderboardCounter > 3 && $last_score == $score) {
				$leaderboardCounter--;
			}

			if (isset($_SESSION['userData']['user_id']) && $_SESSION['userData']['user_id'] == $row['user_id']) $fireworks = true;

			$highlight  = isset($_SESSION['userData']['user_id']) && $row['user_id'] == $_SESSION['userData']['user_id'];
			$avatar_url = avatar_url($row['discord_id'], $row['avatar']);
			$name_html  = "<a href='profile.php?username=" . urlencode($row['username']) . "'>" . htmlspecialchars($row['username']) . "</a>";
			$reward_col = ($weekly || $rewards) ? number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND" : '';
			$stats      = [
				'Wins'       => number_format($row['wins']),
				'Best Depth' => min(intval($row['best_depth']), 15) . '/15',
				'Losses'     => number_format($row['losses']),
			];
			$lb_rows[] = ['rank' => $leaderboardCounter, 'trophy' => $trophy, 'avatar_url' => $avatar_url, 'name' => $name_html, 'highlight' => $highlight, 'stats' => $stats, 'reward' => $reward_col];
			$last_score = $score;

			if ($rewards) {
				updateBalance($conn, $row['user_id'], 15, round($carbon / $leaderboardCounter));
				logCredit($conn, $row['user_id'], round($carbon / $leaderboardCounter), 15);
				if ($counter <= 45) {
					$description .= "- " . (($leaderboardCounter < 10) ? "0" : "") . $leaderboardCounter . " <@" . $row['discord_id'] . "> Wins: " . $row['wins'] . ", Best Depth: " . min(intval($row['best_depth']), 15) . "/15, Losses: " . $row['losses'] . "\r\n";
					$description .= "        " . number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND\r\n";
				}
			}
		}

		if ($rewards) {
			resetCryptCrawls($conn);
			// Notifications/default webhook, not the "cryptcrawl" channel -- that
			// one is for live per-round updates as people actually play (see
			// cryptcrawlAnnounceResult()), same split Gauntlets uses (its own
			// weekly summary doesn't pass a channel either).
			discordmsg("💀 Weekly Crypt Crawl Leaderboard Results", $description, "", "https://skulliance.io/staking/leaderboards.php");
		}
		renderLeaderboardList($lb_rows);
		if ($fireworks) fireworks();
	} else {
		$scope = ($weekly || $rewards) ? "for the week" : "";
		echo "<p>No Crypt Crawl delves have been completed yet $scope.</p>";
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterby" value="cryptcrawl"><input type="submit" class="small-button" value="View All Crypt Crawl Leaderboard"></form><br><br>';
		echo '<img style="width:100%;" src="images/todolist.png"/>';
	}
}

function resetCryptCrawls($conn) {
	// AND status IN ('won','lost') for exactly the same reason as
	// resetCryptConquests() -- see its comment. checkCryptCrawlLeaderboard()
	// also only counts status IN ('won','lost'), so flagging still-active
	// delves as already-rewarded silently disqualifies any delve that happens
	// to be in progress when the weekly payout fires.
	$sql = "UPDATE cryptcrawls SET reward = 1 WHERE reward = 0 AND status IN ('won', 'lost')";
	if ($conn->query($sql) !== TRUE) {
		echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// Crypt Conquest leaderboard -- same shape as checkCryptCrawlLeaderboard()
// above, MONTHLY instead of weekly (the owner's own call for this game's
// payout cadence) and a 100,000 CARBON pool instead of 50,000. $monthly
// filters to runs not yet counted toward a payout (reward=0, reset by
// resetCryptConquests() below); $rewards actually pays out and is only
// ever called from rewards.php's cron-triggered endpoint -- an EXTERNAL
// crontab hitting rewards.php?cryptconquest=1 once a month is what
// actually triggers this; nothing in this codebase schedules that itself,
// see MAINTENANCE.md. Only resolved runs count (status won/lost). Ranked
// by wins first, then best single-run depth (enemies_defeated, out of the
// fixed 12 court cards), then fewest losses -- same 3-tuple Crypt Crawl
// ranks by, just with Conquest's own depth metric.
function checkCryptConquestLeaderboard($conn, $monthly=false, $rewards=false) {
	$carbon = 100000;
	$where  = ($monthly || $rewards) ? "AND cq.reward = 0" : "";

	$sql = "
		SELECT
			u.id AS user_id, u.username, u.discord_id, u.avatar, u.visibility,
			SUM(cq.status = 'won')  AS wins,
			SUM(cq.status = 'lost') AS losses,
			MAX(cq.enemies_defeated) AS best_depth
		FROM cryptconquests cq
		INNER JOIN users u ON u.id = cq.user_id
		WHERE cq.status IN ('won', 'lost') $where
		GROUP BY u.id
		ORDER BY wins DESC, best_depth DESC, losses ASC
	";
	$result = $conn->query($sql);

	if ($result && $result->num_rows > 0) {
		$fireworks          = false;
		$leaderboardCounter = 0;
		$last_score         = null;
		$third_score        = null;
		$description        = "";
		$counter            = 0;
		$lb_rows            = [];

		while ($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			$score = [intval($row['wins']), intval($row['best_depth']), intval($row['losses'])];

			if ($leaderboardCounter <= 3) {
				global $leaderboard_top3;
				$leaderboard_top3[] = [
					'username'   => $row['username'],
					'discord_id' => $row['discord_id'],
					'avatar'     => $row['avatar'],
					'visibility' => $row['visibility'],
					'score'      => number_format($row['wins']) . 'W · depth ' . min(intval($row['best_depth']), 12) . '/12',
				];
			}

			$trophy = "";
			if ($leaderboardCounter == 1) {
				$trophy = "first";
			} elseif ($leaderboardCounter == 2) {
				$trophy = ($last_score != $score) ? "second" : "first";
				if ($last_score == $score) $leaderboardCounter--;
			} elseif ($leaderboardCounter == 3) {
				if ($last_score != $score) { $trophy = "third"; $third_score = $score; }
				else { $trophy = "second"; $leaderboardCounter--; }
			} elseif ($leaderboardCounter > 3 && $third_score == $score) {
				$trophy = "third"; $leaderboardCounter--;
			} elseif ($leaderboardCounter > 3 && $last_score == $score) {
				$leaderboardCounter--;
			}

			if (isset($_SESSION['userData']['user_id']) && $_SESSION['userData']['user_id'] == $row['user_id']) $fireworks = true;

			$highlight  = isset($_SESSION['userData']['user_id']) && $row['user_id'] == $_SESSION['userData']['user_id'];
			$avatar_url = avatar_url($row['discord_id'], $row['avatar']);
			$name_html  = "<a href='profile.php?username=" . urlencode($row['username']) . "'>" . htmlspecialchars($row['username']) . "</a>";
			$reward_col = ($monthly || $rewards) ? number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND" : '';
			$stats      = [
				'Wins'       => number_format($row['wins']),
				'Best Depth' => min(intval($row['best_depth']), 12) . '/12',
				'Losses'     => number_format($row['losses']),
			];
			$lb_rows[] = ['rank' => $leaderboardCounter, 'trophy' => $trophy, 'avatar_url' => $avatar_url, 'name' => $name_html, 'highlight' => $highlight, 'stats' => $stats, 'reward' => $reward_col];
			$last_score = $score;

			if ($rewards) {
				updateBalance($conn, $row['user_id'], 15, round($carbon / $leaderboardCounter));
				logCredit($conn, $row['user_id'], round($carbon / $leaderboardCounter), 15);
				if ($counter <= 45) {
					$description .= "- " . (($leaderboardCounter < 10) ? "0" : "") . $leaderboardCounter . " <@" . $row['discord_id'] . "> Wins: " . $row['wins'] . ", Best Depth: " . min(intval($row['best_depth']), 12) . "/12, Losses: " . $row['losses'] . "\r\n";
					$description .= "        " . number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND\r\n";
				}
			}
		}

		if ($rewards) {
			resetCryptConquests($conn);
			// Notifications/default webhook, not the "cryptconquest" channel --
			// that one is for live per-round updates as people actually play
			// (see cryptconquestAnnounceResult()), same split Crypt Crawl uses.
			discordmsg("👑 Monthly Crypt Conquest Leaderboard Results", $description, "", "https://skulliance.io/staking/leaderboards.php");
		}
		renderLeaderboardList($lb_rows);
		if ($fireworks) fireworks();
	} else {
		$scope = ($monthly || $rewards) ? "for the month" : "";
		echo "<p>No Crypt Conquest runs have been completed yet $scope.</p>";
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterby" value="cryptconquest"><input type="submit" class="small-button" value="View All Crypt Conquest Leaderboard"></form><br><br>';
		echo '<img style="width:100%;" src="images/todolist.png"/>';
	}
}

function resetCryptConquests($conn) {
	// AND status IN ('won','lost') is load-bearing -- fixed 2026-09-01 after a
	// user reported completed conquests missing from the monthly board.
	//
	// checkCryptConquestLeaderboard() only ever COUNTS (and therefore only ever
	// pays for) runs with status IN ('won','lost'). This reset used to have no
	// status filter at all, so it also stamped reward = 1 onto runs that were
	// still 'active' -- runs nobody had been paid for. When the player later
	// finished one, cryptconquestSaveRun() faithfully wrote back the reward = 1
	// it had loaded, so the run completed permanently ineligible and could
	// never appear on any future monthly board.
	//
	// Confirmed directly in the data: after the 2026-09-01 00:00:22 payout, a
	// row belonging to another player sat at status='active' with reward=1, and
	// several runs created 08-31 but finished later that day all carried
	// reward=1 despite never having been counted in any payout.
	$sql = "UPDATE cryptconquests SET reward = 1 WHERE reward = 0 AND status IN ('won', 'lost')";
	if ($conn->query($sql) !== TRUE) {
		echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

//=============================================================================
// LEADERBOARD HUB
//
// The filter dropdown had grown to ~31 hardcoded entries plus one per partner
// project (36+ of those), all in one narrow select. The length was structural,
// not cosmetic: nearly every entry is a SUBJECT x a PERIOD (All Missions /
// Monthly Missions, All Gauntlets / Weekly Gauntlets ...), so a grid was being
// flattened into a line. This registry is the subject axis; $periods is the
// other one, and the hub renders them as a card each instead.
//
// Emoji rather than image icons on purpose: images deploy to this server by
// FTP and are not in the repo, so a new icon per board would mean 16 uploads
// that have to land before the page stops looking broken. Emoji ship with the
// code and match what the game buttons and Discord posts already use.
//
// 'periods' keys are display labels; values are the EXISTING ?filterby=
// values, untouched. Every old link, bookmark and game finish-screen button
// keeps working -- this is a navigation layer over the boards, not a change
// to them.
//=============================================================================
$SKULLIANCE_BOARDS = array(
	'activity'          => array('label'=>'Activity',          'icon'=>'⚡', 'group'=>'Platform',
		'blurb'=>'Everything you do, weighted',
		'periods'=>array('All-Time'=>'activity-ath','Monthly'=>'activity-monthly','Weekly'=>'activity-weekly')),
	'streaks'           => array('label'=>'Streaks',           'icon'=>'🔥', 'group'=>'Platform',
		'blurb'=>'Daily reward login streaks',
		'periods'=>array('All-Time'=>'streaks','Monthly'=>'monthly-streaks')),
	'delegations'       => array('label'=>'Delegations',       'icon'=>'💎', 'group'=>'Platform',
		'blurb'=>'Diamond Skull delegations',
		'periods'=>array('All-Time'=>'15')),
	'missions'          => array('label'=>'Missions',          'icon'=>'🗺️', 'group'=>'Missions',
		'blurb'=>'Missions run and completed',
		'periods'=>array('All-Time'=>'missions','Monthly'=>'monthly')),
	'missions-unlocked' => array('label'=>'Missions Unlocked', 'icon'=>'🔓', 'group'=>'Missions',
		'blurb'=>'How far up the ladders',
		'periods'=>array('All-Time'=>'missions-unlocked')),
	'raids'             => array('label'=>'Raids',             'icon'=>'⚔️', 'group'=>'Realms',
		'blurb'=>'Realm raids won',
		'periods'=>array('All-Time'=>'raids','Monthly'=>'monthly-raids')),
	'realms'            => array('label'=>'Realm Power',       'icon'=>'🏰', 'group'=>'Realms',
		'blurb'=>'Strongest realms',
		'periods'=>array('All-Time'=>'realms')),
	'factions'          => array('label'=>'Factions',          'icon'=>'🛡️', 'group'=>'Realms',
		'blurb'=>'Faction standings',
		'periods'=>array('All-Time'=>'factions','Monthly'=>'monthly-factions')),
	// First card in Games on purpose: it's the cross-game aggregate, so it
	// reads as the headline for the section rather than one more game.
	'gamemaster'        => array('label'=>'Game Master',       'icon'=>'🎮', 'group'=>'Games',
		'blurb'=>'Every game, weighted',
		'periods'=>array('All-Time'=>'gamemaster-ath','Monthly'=>'gamemaster-monthly','Weekly'=>'gamemaster-weekly')),
	'cryptcrawl'        => array('label'=>'Crypt Crawl',       'icon'=>'💀', 'group'=>'Games',
		'blurb'=>'Solo dungeon card game',
		'periods'=>array('All-Time'=>'cryptcrawl','Weekly'=>'weekly-cryptcrawl')),
	'cryptconquest'     => array('label'=>'Crypt Conquest',    'icon'=>'👑', 'group'=>'Games',
		'blurb'=>'Regicide-style card game',
		'periods'=>array('All-Time'=>'cryptconquest','Monthly'=>'monthly-cryptconquest')),
	// Sits with Crypt Crawl and Crypt Conquest, behind the aggregate: the three
	// of them are the same shape -- one long solo run, played to a loss, on its
	// own board. Gauntlets moved to the tail beside Obscura for the opposite
	// reason.
	//
	// MONTHLY, not weekly, and that follows from the game: a siege runs half an
	// hour and the long ones an hour, so a weekly board would be decided by who
	// had a free evening. Ranked by waves HELD past your own starting wave, not
	// the raw wave number -- the number you start on is handed to you by your
	// realm, so ranking on it would rank realms rather than play.
	'guardians'         => array('label'=>'Realm Guardians',   'icon'=>'🛡️', 'group'=>'Games',
		'blurb'=>'Waves held against the horde',
		'periods'=>array('All-Time'=>'guardians','Monthly'=>'monthly-guardians')),
	'skullracer'        => array('label'=>'Skull Racer Races', 'icon'=>'🏁', 'group'=>'Games',
		'blurb'=>'Fastest 3-lap total',
		'periods'=>array('All-Time'=>'skullracer','Weekly'=>'weekly-skullracer')),
	'skullracer-laps'   => array('label'=>'Skull Racer Laps',  'icon'=>'🏎️', 'group'=>'Games',
		'blurb'=>'Fastest single lap',
		'periods'=>array('All-Time'=>'skullracer-laps','Weekly'=>'weekly-skullracer-laps')),
	// Sarcophagus sits with the other score-ranked arcade boards. One board,
	// not two: the table already carries four stat columns per row, and a
	// second board ranking (say) deepest floor would be a different ordering
	// of the same handful of players rather than a different contest.
	'sarcophagus'       => array('label'=>'Sarcophagus',       'icon'=>'⚰️', 'group'=>'Games',
		'blurb'=>'Pinball high scores',
		'periods'=>array('All-Time'=>'sarcophagus','Weekly'=>'weekly-sarcophagus')),
	'swaps'             => array('label'=>'Skull Swap',        'icon'=>'🔄', 'group'=>'Games',
		'blurb'=>'Match 3 high scores',
		'periods'=>array('All-Time'=>'swaps','Weekly'=>'weekly-swaps')),
	'monstrocity'       => array('label'=>'Monstrocity',       'icon'=>'👾', 'group'=>'Games',
		'blurb'=>'Match 3 RPG campaign',
		'periods'=>array('All-Time'=>'monstrocity','Monthly'=>'monthly-monstrocity')),
	'dhcfighters'       => array('label'=>'DHC Fighters',      'icon'=>'🧬', 'group'=>'Games',
		'blurb'=>'Rarest assembled Fighter',
		'periods'=>array('All-Time'=>'dhcfighters','Monthly'=>'monthly-dhcfighters')),
	'dhcarena'          => array('label'=>'DHC Arena',         'icon'=>'🏟️', 'group'=>'Games',
		'blurb'=>'Crew battles won',
		'periods'=>array('All-Time'=>'dhcarena','Monthly'=>'monthly-dhcarena')),
	// INFILTRATION. Monthly is the race and the only thing CARBON is paid
	// against; All-Time is the record, ranked on every rung ever climbed
	// rather than on where somebody stands now.
	//
	// Listed here, which is a members-only page -- leaderboards.php
	// redirects to error.php when logged out. The feature stays out of the
	// Skull Paper and off every public page; this is not one.
	'infiltration'      => array('label'=>'Infiltration',     'icon'=>'🎯', 'group'=>'Games',
		'blurb'=>'Rungs climbed on the rarity ladder',
		'periods'=>array('All-Time'=>'infiltration','Monthly'=>'monthly-infiltration')),
	// WEEKLY IS THE SEASON, and it is what the 50,000 CARBON is paid
	// against. This was weekly ONLY, for a reason that was correct at the
	// time: the board ranks damage per Fighter, so across every week ever a
	// player who sent one perfect Crew in March outranks somebody who has
	// turned up every day since.
	//
	// DHCB_LADDER_MIN_RUNS_ALL is the answer to that. The all-time cut asks
	// for ten finished Crews rather than the week's three, so one lucky Crew
	// cannot hold it, and it pays nothing -- it is the record, not the race.
	'dhcbosses'         => array('label'=>'DHC Bosses',        'icon'=>'☠️', 'group'=>'Games',
		'blurb'=>'Damage per Fighter fielded',
		'periods'=>array('Weekly'=>'dhcbosses','All-Time'=>'dhcbosses-all')),
	'bosses'            => array('label'=>'Boss Battles',      'icon'=>'🐉', 'group'=>'Games',
		'blurb'=>'Community boss fights',
		'periods'=>array('All-Time'=>'bosses','Weekly'=>'weekly-bosses')),
	'gauntlets'         => array('label'=>'Gauntlets',         'icon'=>'🥊', 'group'=>'Games',
		'blurb'=>'NFT gauntlet runs',
		'periods'=>array('All-Time'=>'gauntlets','Weekly'=>'weekly-gauntlets')),
	// LAST in Games deliberately. Obscura is the oddball of the set -- it is not
	// a run, a race or a match-3, it is an art-recognition quiz -- so it reads
	// better as the tail of the section than wedged between two arcade games.
	// Game Master stays FIRST for the mirror-image reason: it's the aggregate.
	'obscura'           => array('label'=>'Obscura',           'icon'=>'🔍', 'group'=>'Games',
		'blurb'=>'Longest art-recognition streak',
		'periods'=>array('All-Time'=>'obscura','Weekly'=>'weekly-obscura')),
	// Their own group, which is what puts them on a row of their own rather
	// than flowing into the tail of Games. Also honest: they run on a
	// separate sub-system with its own database. NOT "External": they used to
	// be (madballs.net / oculuslounge.vip) but both migrated onto this server,
	// so external is simply wrong now -- same box, own database, tightly
	// integrated. Not "Sub" either, which reads as lesser for two full games.
	'dropship'          => array('label'=>'Drop Ship',         'icon'=>'🪖', 'group'=>'Specialty Games',
		'blurb'=>'Best single run',
		'periods'=>array('All-Time'=>'dropship','Weekly'=>'dropship-weekly','XP'=>'dropship-xp')),
	'dreadcity'         => array('label'=>'Dread City',        'icon'=>'🌃', 'group'=>'Specialty Games',
		'blurb'=>'Best single run',
		'periods'=>array('All-Time'=>'dreadcity','Weekly'=>'dreadcity-weekly','XP'=>'dreadcity-xp')),
	'filthymermaid'     => array('label'=>'Filthy Mermaid',    'icon'=>'🧜‍♀️', 'group'=>'Specialty Games',
		'blurb'=>'Best single run',
		'periods'=>array('All-Time'=>'filthymermaid','Weekly'=>'filthymermaid-weekly','XP'=>'filthymermaid-xp')),
	'dhcdropship'       => array('label'=>'DHC Drop Ship',     'icon'=>'🚀', 'group'=>'Specialty Games',
		'blurb'=>'Fighters fielded as soldiers',
		'periods'=>array('All-Time'=>'dhcdropship','Weekly'=>'dhcdropship-weekly','XP'=>'dhcdropship-xp')),
	'oculuslounge'      => array('label'=>'Oculus Lounge',     'icon'=>'🪩', 'group'=>'Specialty Games',
		'blurb'=>'Best night at the club',
		'periods'=>array('All-Time'=>'oculuslounge','Weekly'=>'oculuslounge-weekly','XP'=>'oculuslounge-xp')),
);

/*
 * Snapshot table. Run once on the live DB before the cron below:
 *
 *   CREATE TABLE leaderboard_snapshots (
 *     board       VARCHAR(64)  NOT NULL,
 *     rank_pos    TINYINT      NOT NULL,
 *     username    VARCHAR(255) NULL,
 *     discord_id  VARCHAR(32)  NULL,
 *     avatar      VARCHAR(255) NULL,
 *     score       VARCHAR(64)  NULL,
 *     updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
 *     PRIMARY KEY (board, rank_pos)
 *   );
 *
 * The hub does NOT require it to exist -- a missing table just means cards
 * render without champions. That is deliberate: shipping a navigation page
 * that fatals until someone remembers to run a migration is how you take the
 * leaderboards offline. Deploy first, migrate second, cards fill in third.
 */

// Read every stored champion in one query. Returns board => [rank => row].
function getLeaderboardSnapshots($conn) {
	$out = array();
	$r = @$conn->query("SELECT board, rank_pos, username, discord_id, avatar, score, updated_at
	                    FROM leaderboard_snapshots ORDER BY board, rank_pos");
	if (!$r) return $out;   // table not created yet -- see the note above
	while ($row = $r->fetch_assoc()) {
		$out[$row['board']][(int)$row['rank_pos']] = $row;
	}
	return $out;
}

/*
 * Recompute every board's top 3 and store it. Called from
 * rewards.php?leaderboardsnapshot=1 on a cron.
 *
 * Reuses the boards themselves rather than reimplementing their scoring:
 * each display function already populates the global $leaderboard_top3 and
 * echoes its table, so this buffers the output, throws the HTML away, and
 * keeps the array. That guarantees a hub card can never disagree with the
 * board it links to -- there is only one implementation of each ranking.
 *
 * ONLY display variants are called. Nothing here passes $rewards=true, so
 * nothing pays out, resets a reward flag, or posts to Discord. A snapshot
 * refresh is read-only by construction, which is what makes it safe to run
 * on a schedule as often as you like.
 */
function refreshLeaderboardSnapshots($conn) {
	global $SKULLIANCE_BOARDS, $leaderboard_top3;

	// Display-only dispatch for the all-time view of each board. Deliberately
	// NOT shared with leaderboards.php's switch: that one also routes reward
	// runs and project ids, and coupling the two would put payout paths one
	// editing mistake away from a cron that runs unattended.
	$dispatch = array(
		'activity'          => function($c) { checkActivityLeaderboard($c, 'ath'); },
		'gamemaster'        => function($c) { checkActivityLeaderboard($c, 'ath', 'games'); },
		'streaks'           => function($c) { checkStreaksLeaderboard($c); },
		// Delegations is not its own board -- ?filterby=15 is a PROJECT id,
		// routed through the holdings leaderboard like any partner project.
		// It gets a card because it's platform-wide in spirit, but it has to
		// dispatch the way leaderboards.php dispatches it. There is no
		// checkDelegationsLeaderboard(); assuming one existed would have made
		// the whole cron fatal on an undefined function.
		'delegations'       => function($c) { checkLeaderboard($c, false, 15); },
		'missions'          => function($c) { checkMissionsLeaderboard($c); },
		'missions-unlocked' => function($c) { checkMissionsUnlockedLeaderboard($c); },
		'raids'             => function($c) { checkRaidsLeaderboard($c); },
		'realms'            => function($c) { checkRealmsLeaderboard($c); },
		'factions'          => function($c) { checkFactionsLeaderboard($c); },
		'gauntlets'         => function($c) { checkGauntletsLeaderboard($c); },
		'cryptcrawl'        => function($c) { checkCryptCrawlLeaderboard($c); },
		'cryptconquest'     => function($c) { checkCryptConquestLeaderboard($c); },
		'skullracer'        => function($c) { checkSkullRacerLeaderboard($c, false, false, 'race'); },
		'skullracer-laps'   => function($c) { checkSkullRacerLeaderboard($c, false, false, 'lap'); },
		'obscura'           => function($c) { checkObscuraLeaderboard($c); },
		'guardians'         => function($c) { checkGuardiansLeaderboard($c); },
		'dhcfighters'       => function($c) { checkDHCFightersLeaderboard($c); },
		// All-time, like every other entry here: the hub card names the
		// record holder, not this month's leader.
		'infiltration'      => function($c) { checkInfiltrationLeaderboard($c); },
		'dhcarena'          => function($c) { checkDHCArenaLeaderboard($c); },
		/* The WEEK in progress. The hub card shows the live race, not the
		   record -- an all-time card would name the same face for months
		   and stop being a reason to look. */
		'dhcbosses'         => function($c) { checkDHCBossesLeaderboard($c, true); },
		'dreadcity'         => function($c) { checkDropShipLeaderboard($c, DROPSHIP_PROJECT_DREADCITY); },
		'filthymermaid'     => function($c) { checkDropShipLeaderboard($c, DROPSHIP_PROJECT_MERMAID); },
		'dhcdropship'       => function($c) { checkDropShipLeaderboard($c, DROPSHIP_PROJECT_DHC); },
		'swaps'             => function($c) { checkSkullSwapsLeaderboard($c); },
		'monstrocity'       => function($c) { checkMonstrocityLeaderboard($c); },
		'bosses'            => function($c) { checkBossBattlesLeaderboard($c); },
		// Cross-database reads. If Drop Ship's DB is unreachable these throw
		// or return nothing; the try/catch below logs and skips them, and
		// their cards keep whatever champion was last stored rather than the
		// whole refresh failing.
		'dropship'          => function($c) { checkDropShipLeaderboard($c, DROPSHIP_PROJECT_DROPSHIP, 'ath'); },
		'oculuslounge'      => function($c) { checkDropShipLeaderboard($c, DROPSHIP_PROJECT_LOUNGE,   'ath'); },
	);

	$done = 0; $skipped = array();
	foreach ($SKULLIANCE_BOARDS as $key => $meta) {
		if (!isset($dispatch[$key])) { $skipped[] = $key; continue; }

		$leaderboard_top3 = array();
		ob_start();
		try {
			$dispatch[$key]($conn);
		} catch (Throwable $e) {
			// One broken board must not take the whole refresh -- the others
			// still get fresh champions and the hub degrades to a stale card
			// for this one only.
			ob_end_clean();
			error_log('refreshLeaderboardSnapshots: ' . $key . ' failed -- ' . $e->getMessage());
			$skipped[] = $key;
			continue;
		}
		ob_end_clean();   // the rendered table is not wanted, only the top 3

		$conn->query("DELETE FROM leaderboard_snapshots WHERE board = '" . $conn->real_escape_string($key) . "'");
		$pos = 0;
		foreach ((array)$leaderboard_top3 as $entry) {
			$pos++;
			if ($pos > 3) break;

			// FACTIONS IS THE ODD ONE OUT and has to be normalised here.
			// It ranks PROJECTS, not players, so its podium entries carry
			// ['faction'=>true, 'project_name', 'currency'] and no username,
			// discord_id or avatar at all -- which is why its card read "No
			// leader yet" when everything else worked. renderPodium() has
			// always special-cased it the same way ($is_faction).
			//
			// Verified this is the ONLY exception: every other board pushes
			// username/discord_id/avatar/visibility/score.
			//
			// Rather than add a column, the two shapes are folded into the
			// existing ones: the name column carries a project name, and the
			// avatar column carries a ready-made icon PATH with discord_id
			// left empty. The renderer decides which it is by whether
			// discord_id is set -- see the comment there.
			$is_faction = !empty($entry['faction']);
			if ($is_faction) {
				$name   = $entry['project_name'] ?? '';
				$did    = '';
				// Same icon convention getMissionsFilters() uses for the
				// project filter buttons.
				$avatar = ($entry['currency'] ?? '') !== ''
					? 'icons/' . strtolower($entry['currency']) . '.png'
					: '';
			} else {
				$name   = $entry['username'] ?? '';
				$did    = $entry['discord_id'] ?? '';
				$avatar = $entry['avatar'] ?? '';
			}

			$conn->query("INSERT INTO leaderboard_snapshots (board, rank_pos, username, discord_id, avatar, score, updated_at) VALUES ("
				. "'" . $conn->real_escape_string($key) . "', "
				. $pos . ", "
				. "'" . $conn->real_escape_string($name) . "', "
				. "'" . $conn->real_escape_string($did) . "', "
				. "'" . $conn->real_escape_string($avatar) . "', "
				. "'" . $conn->real_escape_string($entry['score'] ?? '') . "', NOW())");
		}
		$done++;
	}

	$leaderboard_top3 = array();   // don't leak the last board's podium
	return array('updated' => $done, 'skipped' => $skipped);
}

/**
 * Which board does this filterby slug belong to, and which period is it?
 *
 * Returns array('key', 'meta', 'current') or null when the slug is not one
 * of the catalogued boards -- a plain project id lands here too, and gets
 * null, which is right.
 *
 * $SKULLIANCE_BOARDS ALREADY KNOWS THIS. The hub cards are built from the
 * same 'periods' map, so the period switcher on a board page cannot drift
 * from the links on the hub: add a period to the catalogue and both grow it.
 */
function leaderboardBoardFor($slug) {
	global $SKULLIANCE_BOARDS;
	if ($slug === null || $slug === '' || $slug === 'hub') return null;
	foreach ($SKULLIANCE_BOARDS as $key => $meta) {
		if (empty($meta['periods'])) continue;
		foreach ($meta['periods'] as $label => $target) {
			/* Compared AS STRINGS because one slug is numeric ('15' is the
			   delegations board) while $filterby arrives as a string from
			   the query and as an int elsewhere. Not a PHP 7 saved-you-once
			   guard: since PHP 8, 0 == 'activity-ath' is already false. */
			if ((string)$target === (string)$slug) {
				return array('key' => $key, 'meta' => $meta, 'current' => $label);
			}
		}
	}
	return null;
}

/**
 * The shortest period a board keeps.
 *
 * The picker below points at THIS rather than at all-time, because the
 * period switcher is right beside it: landing on the live cut of a board
 * and stepping back to all-time is one press, and it means the dropdown
 * lists one entry per board instead of one per board per period.
 */
function leaderboardShortestPeriod($meta) {
	foreach (array('Weekly', 'Monthly', 'All-Time') as $p) {
		if (isset($meta['periods'][$p])) return $meta['periods'][$p];
	}
	return reset($meta['periods']);
}

/**
 * Jump straight to another board.
 *
 * The period switcher solved half the problem -- you could change the
 * timeframe without going back to the hub, but not the BOARD. Comparing
 * two games still meant hub, find card, click. This is the other half, and
 * it is grouped exactly as the hub groups its cards (Platform, Missions,
 * Realms, Games, Specialty Games) so the two read the same way.
 *
 * Same catalogue as everything else on this page, so a board added to
 * $SKULLIANCE_BOARDS appears in the hub, the switcher and here at once.
 */
function renderLeaderboardPicker($slug) {
	global $SKULLIANCE_BOARDS;
	$cur    = leaderboardBoardFor($slug);
	$curKey = $cur ? $cur['key'] : '';
	$groups = array();
	foreach ($SKULLIANCE_BOARDS as $key => $meta) {
		if (!empty($meta['periods'])) $groups[$meta['group']][$key] = $meta;
	}
	if (!$groups) return;
	/* "Games", the player's word for it -- the list also carries the
	   platform, missions and realms boards, but those are a handful beside
	   fifteen games and they are grouped under their own headings. */
	echo "<label class='lb-pick'><span>Games:</span>";
	echo "<select class='dropdown' onchange=\"if(this.value)location.href=this.value;\">";
	/* A project board, or anything not in the catalogue, has nothing to
	   select -- say so rather than showing someone else's board as current. */
	if (!$cur) echo "<option value='' selected>Choose&hellip;</option>";
	foreach ($groups as $gname => $boards) {
		echo "<optgroup label='" . htmlspecialchars($gname, ENT_QUOTES, 'UTF-8') . "'>";
		foreach ($boards as $key => $meta) {
			echo "<option value='leaderboards.php?filterby="
			   . urlencode(leaderboardShortestPeriod($meta)) . "'"
			   . ($key === $curKey ? " selected" : "") . ">"
			   . htmlspecialchars($meta['label'], ENT_QUOTES, 'UTF-8') . "</option>";
		}
		echo "</optgroup>";
	}
	echo "</select></label>";
}

/**
 * The period switcher, shown on a board page.
 *
 * Opening All-Time and then wanting Monthly meant going back to the hub and
 * finding the card again -- two navigations to change one word, and no way
 * to compare the two. The periods are siblings, so they belong together on
 * the board itself.
 *
 * Nothing is printed for a one-period board. On the HUB the period row is
 * rendered even when there is only one, so the cards keep a common height;
 * here there is no row of anything to line up with, and a lone inert
 * "All-Time" is just a label that looks like a control.
 */
function renderLeaderboardPeriods($slug) {
	$b = leaderboardBoardFor($slug);
	if (!$b || count($b['meta']['periods']) < 2) return;
	echo "<nav class='lb-periods' aria-label='Time period'>";
	foreach ($b['meta']['periods'] as $label => $target) {
		if ($label === $b['current']) {
			echo "<span class='lb-period on' aria-current='page'>"
			   . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "</span>";
		} else {
			echo "<a class='lb-period' href='leaderboards.php?filterby="
			   . urlencode($target) . "'>"
			   . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . "</a>";
		}
	}
	echo "</nav>";
}

// The hub itself: a card per board, showing its current leader.
function renderLeaderboardHub($conn) {
	global $SKULLIANCE_BOARDS;
	$snaps = getLeaderboardSnapshots($conn);

	$groups = array();
	foreach ($SKULLIANCE_BOARDS as $key => $meta) $groups[$meta['group']][$key] = $meta;

	$stamp = '';
	foreach ($snaps as $rows) {
		if (isset($rows[1]['updated_at'])) { $stamp = $rows[1]['updated_at']; break; }
	}

	echo "<div class='lb-hub'>";
	// Each group gets its own accent colour, applied via a CSS custom property
	// on the section. That's what gives the three bands a distinct identity
	// at a glance without tinting every card and adding more noise -- the
	// colour lands on the heading rule and the card's top edge only.
	$accents = array(
		'Platform'       => '#00c8a0',   // teal, the site accent
		'Missions'       => '#4fa3ff',   // blue
		'Realms'         => '#8b7bd8',   // violet
		'Games'          => '#ffcc44',   // gold
		'Specialty Games' => '#ff7ad9',   // pink -- the sub-system, visibly its own thing
	);
	// Sections that should lay out in a fixed number of columns rather than
	// the default auto-fit. Specialty Games has exactly two boards and reads
	// better as a deliberate pair than as two tiles trailing off a wide row.
	$fixed_cols = array('Specialty Games' => 2);
	foreach ($groups as $group_name => $boards) {
		$accent = isset($accents[$group_name]) ? $accents[$group_name] : '#00c8a0';
		$cols = isset($fixed_cols[$group_name]) ? intval($fixed_cols[$group_name]) : 0;
		echo "<div class='lb-hub-section' style='--lb-accent:" . $accent . "'>";
		echo "<h3 class='lb-hub-group'>" . htmlspecialchars($group_name) . "</h3>";
		echo "<div class='lb-hub-grid" . ($cols ? " lb-hub-grid--cols-" . $cols : "") . "'>";
		foreach ($boards as $key => $meta) {
			$periods  = $meta['periods'];
			$primary  = reset($periods);          // all-time view is the card's own link
			$champion = isset($snaps[$key][1]) ? $snaps[$key][1] : null;

			// The CARD is a div, not an anchor, so the period links can live
			// INSIDE it -- an <a> cannot contain another <a>, and having them
			// dangle outside the card was what made every tile look like it
			// had a stray tail. The clickable region is .lb-card-main, which
			// stretches to fill, so the whole upper card is still one target.
			echo "<div class='lb-card'>";
			echo "<a class='lb-card-main' title='" . htmlspecialchars($meta['blurb']) . "' href='leaderboards.php?filterby=" . urlencode($primary) . "'>";
			echo "<div class='lb-card-head'><span class='lb-card-icon'>" . $meta['icon'] . "</span>"
			   . "<span class='lb-card-title'>" . htmlspecialchars($meta['label']) . "</span></div>";

			// The blurb is gone from the face of the card and lives in the
			// title tooltip instead. "Solo dungeon card game" does not help
			// anyone choose a leaderboard, and it was a fourth line on every
			// tile competing with the one line people actually came for.
			if ($champion && $champion['username'] !== '') {
				// Two kinds of leader. A player row has a discord_id, so the
				// avatar column holds a Discord avatar HASH and the CDN url
				// gets built here. A faction row has no discord_id, and its
				// avatar column already holds a ready-made icon path (see
				// refreshLeaderboardSnapshots). Presence of discord_id is the
				// discriminator -- which also means rows written before this
				// distinction existed still render, they just fall through to
				// the skull.
				if ($champion['discord_id'] !== '' && $champion['avatar'] !== '') {
					$av = avatar_url($champion['discord_id'], $champion['avatar']);
				} else if ($champion['avatar'] !== '') {
					$av = $champion['avatar'];
				} else {
					$av = "icons/skull.png";
				}
				echo "<div class='lb-card-champ'>"
				   . "<img src='" . htmlspecialchars($av) . "' alt='' loading='lazy' onerror=\"this.src='icons/skull.png';\">"
				   . "<span class='lb-card-name'>" . htmlspecialchars($champion['username']) . "</span>"
				   . "<span class='lb-card-score'>" . htmlspecialchars($champion['score']) . "</span>"
				   . "</div>";
			} else {
				// No snapshot yet (or nobody has played). Say so plainly rather
				// than rendering an empty slot that reads as broken.
				echo "<div class='lb-card-champ lb-card-empty'>No leader yet</div>";
			}
			echo "</a>";

			// The other axis. Always rendered, even for single-period boards,
			// so every card is the same height and the rows stop looking
			// ragged -- a one-period board just shows its single link.
			echo "<div class='lb-card-periods'>";
			foreach ($periods as $plabel => $pfilter) {
				echo "<a href='leaderboards.php?filterby=" . urlencode($pfilter) . "'>" . htmlspecialchars($plabel) . "</a>";
			}
			echo "</div>";
			echo "</div>"; // .lb-card
		}
		echo "</div>";   // .lb-hub-grid
		echo "</div>";   // .lb-hub-section
	}

	// Projects are a lookup, not a browse -- 36+ of them would swamp the grid,
	// so they stay behind the existing dropdown rather than getting cards.
	echo "<h3 class='lb-hub-group'>Projects</h3>";
	echo "<div class='lb-hub-note'>Use <strong>Projects</strong> above to jump to any project's holdings "
	   . "leaderboard, or <a href='leaderboards.php?filterby=0'>view all projects</a>. "
	   . "That selector lists projects only &mdash; every board on this platform has a card on this page.</div>";

	if ($stamp !== '') {
		echo "<div class='lb-hub-stamp'>Leaders updated " . htmlspecialchars($stamp) . "</div>";
	}
	echo "</div>";
}

//=============================================================================
// SHARE ON X -- moved to lib/share-x.php.
//
// Drop Ship needed the same budget, the same tail and the same
// public-page rule, and it cannot include this file: it has its own
// db.php and its own connection, so loading the platform's on top is a
// fatal redeclare. One copy, required by both, rather than two that drift.
//=============================================================================
require_once __DIR__ . '/lib/share-x.php';

//=============================================================================
// GUEST SIGN-UP PROMPT
//
// One line on a finish screen, shown ONLY to logged-out players. All five
// games are public and playable without an account, so a guest can finish a
// strong run and never learn that it went nowhere -- no leaderboard entry, no
// CARBON. This says so at the one moment they're most likely to care: right
// after a result they're pleased with.
//
// Returns '' for logged-in players, so call sites need no conditional of
// their own. Deliberately says the run "wasn't saved" rather than a generic
// "sign up!" -- naming the thing they actually lost is what makes it land.
//
// The link is RELATIVE on purpose. The login cookie is host-only (no domain
// param), so www.skulliance.io and skulliance.io do not share a session; an
// absolute link here could drop someone onto the host they aren't logged in
// on. Same rule as everywhere else that links to a login-requiring page.
//
// Styles are inline rather than a class because these five finish screens
// have five completely separate stylesheets, and a shared class would need
// defining in all of them. Neutral muted text sits acceptably on all five.
//=============================================================================
function guestSignupPrompt() {
	if (isset($_SESSION['userData']['user_id']) && intval($_SESSION['userData']['user_id']) > 0) {
		return '';
	}
	return '<div class="guest-signup-prompt" style="margin-top:10px;font-size:0.8rem;line-height:1.4;'
	     . 'opacity:0.85;text-align:center;max-width:320px;margin-left:auto;margin-right:auto;">'
	     . 'Playing as a guest &mdash; this run wasn\'t saved. '
	     . '<a href="index.php" style="color:inherit;font-weight:bold;">Log in with Discord</a> '
	     . 'to get on the leaderboard and earn CARBON.'
	     . '</div>';
}

// Per-game share text. Deliberately mirrors what each game already posts to
// Discord (cryptcrawlAnnounceResult, cryptconquestAnnounceResult, the
// Monstrocity/Skull Swap announces, skullRacerAnnounceResult) so a player's
// public post says the same thing their Discord post did -- just written in
// first person, since here they are the author rather than the subject.
//
// Every one of these embeds the player's ACTUAL numbers, which matters
// beyond flavour: X's spam policy targets duplicative content, and a hundred
// identical posts is exactly that shape. A hundred different depths and lap
// times is just a community.
function cryptcrawlShareText($run) {
	$fell  = (($run['status'] ?? '') === 'lost');
	$depth = intval($run['rooms_cleared'] ?? 0);
	if ($fell) {
		return "I died in the crypt. 💀\n\n💀 Crypt Depth: {$depth}/15\n\nCrypt Crawl on Skulliance";
	}
	return "I cleared the crypt! 🏆\n\n💀 Crypt Depth: {$depth}/15\n❤️ HP Remaining: "
	     . intval($run['hp'] ?? 0) . "\n\nCrypt Crawl on Skulliance";
}

// Explicit params rather than a $run array: the column is `enemies_defeated`
// (not cards_defeated, as the player-facing wording would suggest), and the
// two render sites already unpack it into locals. Passing the values in means
// a column rename can't silently turn every shared score into a zero.
function cryptconquestShareText($won, $depth, $tier = '') {
	$depth = intval($depth);
	if ($won) {
		return "I conquered the Necropolis! 👑\n\n"
		     . ($tier !== '' ? "👑 {$tier}\n" : "")
		     . "💀 Court Cards Defeated: {$depth}/12\n\nCrypt Conquest on Skulliance";
	}
	return "I fell to the Necropolis. 💀\n\n💀 Court Cards Defeated: {$depth}/12\n\nCrypt Conquest on Skulliance";
}

function monstrocityShareText($opponent, $level, $won) {
	$opponent = trim((string)$opponent);
	if ($won) {
		return "I vanquished " . ($opponent !== '' ? $opponent : 'my opponent')
		     . " on Level " . intval($level) . "! 🏆\n\nMonstrocity on Skulliance";
	}
	return "I was defeated by " . ($opponent !== '' ? $opponent : 'my opponent')
	     . " on Level " . intval($level) . ". 💀\n\nMonstrocity on Skulliance";
}

function skullswapShareText($score, $is_high = false) {
	return "I scored " . number_format(intval($score)) . " in Skull Swap!"
	     . ($is_high ? " 🆕 New High Score!" : "")
	     . "\n\nSkull Swap on Skulliance";
}

// Check Activity Leaderboard — weighted aggregate across all platform features
// Weights: daily claim=1, mission=5, skull swap=5, gauntlet encounter=5,
// crypt crawl=5, crypt conquest=5, skull race=5, raid=15, boss battle=25,
// monstrocity session=50
// $scope 'all' is the Activity board -- everything you do on the platform.
// $scope 'games' is Game Master: the same machinery restricted to the seven
// game sources, dropping daily claims, missions and raids.
//
// One function rather than two on purpose. The weighting, the date windows,
// the per-user merge, the tie handling and the rendering are all identical;
// a second copy would drift, and then two boards would disagree about what a
// Crypt Crawl delve is worth. Game Master deliberately reuses Activity's
// existing weights for the same reason -- inventing a second scale would make
// the two boards rank the same player differently for no stated reason.
//
// Game Master is informational only. Like Activity it has no $rewards path
// and pays nothing; it is scoreboard, not payout.
function checkActivityLeaderboard($conn, $period = 'ath', $scope = 'all') {
	// Which sources count as "a game". Everything else -- daily claims,
	// missions, raids -- is platform activity but not playing a game.
	/* 'arena' is a game and belongs here. 'fighter' is NOT -- assembling a
	   Fighter is a creative act in the Collection, not a round of
	   anything, so it counts as platform activity and sits out of the
	   games-only view. */
	$game_sources = array('skullswap','gauntlet','crawl','conquest','racer','sarcophagus','boss','monstrocity','obscura','guardians','arena');
	// MIGRATIONS DONE -- this block used to say cryptcrawls and cryptconquests
	// each still needed a date_created column added before 'crawl' and
	// 'conquest' could work for monthly/weekly. Both were run; verified
	// against the live DB on 2026-09-08, both columns present as
	// `datetime NOT NULL DEFAULT current_timestamp()`. Monthly and weekly
	// counts for those two sources are live and correct. Left as a note
	// rather than deleted because the stale version of this comment was
	// believed and repeated long after it stopped being true.
	//
	// If another source ever needs the same treatment, do NOT copy the
	// one-liner this comment used to recommend:
	//   ADD COLUMN x DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
	// Adding a column WITH a default backfills every existing row with that
	// default, so the entire back catalogue gets stamped with the moment the
	// migration ran and then counts as "this week" on the weekly board. Add
	// it nullable and defaultless first so history stays NULL (NULL fails the
	// >= comparison below, which is what you want -- we don't know when those
	// rows happened), then MODIFY in the default for new inserts only:
	//   ALTER TABLE t ADD COLUMN date_created DATETIME NULL AFTER <col>;
	//   ALTER TABLE t MODIFY COLUMN date_created DATETIME NULL DEFAULT CURRENT_TIMESTAMP;
	// No PHP-side change is needed either way -- no INSERT here names the
	// column, so the default populates it.
	//
	// A source whose query fails is skipped silently (`if (!$res) continue;`
	// below), so a missing column shows up as all-time looking fine while
	// monthly/weekly quietly report zero -- worth knowing when a count looks
	// wrong on two views out of three.
	/*
	 * THE DEFINITION OF A PLAY LIVES IN activity-sources-lib.php NOW.
	 *
	 * This function had the whole source map written out once per period
	 * -- monthly, weekly, all-time -- which is three copies of twelve
	 * queries whose column names are all different and none guessable
	 * (skull_racer_runs uses created_at, gauntlets ge.resolved_date,
	 * raids r.created_date). It was also copied into the two analytics
	 * endpoints, and MAINTENANCE.md records the rule that kept them
	 * honest: change one, change all three.
	 *
	 * The admin Activity page wanted the same map and would have been a
	 * fourth copy. One definition, one cutoff parameter, and the periods
	 * below just decide which date to pass.
	 */
	require_once __DIR__ . '/activity-sources-lib.php';
	/* THE SAME TWO BOUNDARIES AS BEFORE, and weekly is gauntletGetWeekStart()
	   rather than a plain "monday" -- the platform's week starts where that
	   function says it does, and inventing a Monday here would quietly move
	   the public weekly board. */
	if ($period === 'monthly')      $since = date('Y-m-01');
	elseif ($period === 'weekly')   $since = gauntletGetWeekStart();
	else                            $since = '';
	$sources = activity_sources($since);

	// Game Master runs the same sources with the non-game ones removed. Doing
	// it here rather than with a separate $sources array means a source added
	// later is automatically in both boards or neither, decided by one list.
	if ($scope === 'games') {
		$sources = array_intersect_key($sources, array_flip($game_sources));
	}

	/*
	 * $activity[user_id] = ['daily'=>0, 'mission'=>0, ..., 'total_pts'=>0]
	 *
	 * Zero-filled FROM $sources rather than a hand-written literal. The literal
	 * that used to be here listed every source by hand, so adding 'obscura' to
	 * $sources without also adding it below produced
	 *   Warning: Undefined array key "obscura"
	 * on Game Master for every player. Deriving the keys means a source can
	 * never again be counted without being initialised -- the two lists cannot
	 * drift because there is only one list.
	 *
	 * Correct under both scopes: 'games' filters $sources above, and the render
	 * block below only reads the non-game keys when $scope !== 'games'.
	 */
	$blank = array_fill_keys(array_keys($sources), 0);
	$blank['total_pts'] = 0;

	$activity = [];
	foreach ($sources as $key => [$query, $weight]) {
		$res = $conn->query($query);
		if (!$res) continue;
		while ($row = $res->fetch_assoc()) {
			$uid = intval($row['user_id']);
			if (!isset($activity[$uid])) $activity[$uid] = $blank;
			$cnt = intval($row['cnt']);
			$activity[$uid][$key]       += $cnt;
			$activity[$uid]['total_pts'] += $cnt * $weight;
		}
	}

	if (empty($activity)) {
		// $when, not $scope -- $scope is now this function's parameter, and
		// reassigning it here would shadow it. Harmless today because this
		// branch returns immediately, but it is exactly the sort of thing
		// that bites the next person who adds code after it.
		$when  = $period === 'weekly' ? ' for the week' : ($period === 'monthly' ? ' for the month' : '');
		$what  = ($scope === 'games') ? 'game activity' : 'activity';
		echo "<p>No $what recorded$when.</p>";
		return;
	}

	// Sort by total_pts descending
	uasort($activity, function($a, $b) { return $b['total_pts'] - $a['total_pts']; });

	// Fetch user details for everyone who appears
	$uid_list = implode(',', array_keys($activity));
	$users_r  = $conn->query("SELECT id, username, discord_id, avatar, visibility FROM users WHERE id IN ($uid_list)");
	$users    = [];
	while ($u = $users_r->fetch_assoc()) $users[intval($u['id'])] = $u;

	$result = true; // signal to rendering block below

	$fireworks          = false;
	$leaderboardCounter = 0;
	$last_score         = null;
	$third_score        = null;
	$lb_rows            = [];

	foreach ($activity as $uid => $data) {
		if (!isset($users[$uid])) continue;
		$u     = $users[$uid];
		$score = intval($data['total_pts']);
		$leaderboardCounter++;

		if ($leaderboardCounter <= 3) {
			global $leaderboard_top3;
			$leaderboard_top3[] = [
				'username'   => $u['username'],
				'discord_id' => $u['discord_id'],
				'avatar'     => $u['avatar'],
				'visibility' => $u['visibility'],
				'score'      => number_format($score) . ' pts',
			];
		}

		$trophy = "";
		if ($leaderboardCounter == 1) {
			$trophy = "first";
		} elseif ($leaderboardCounter == 2) {
			$trophy = ($last_score !== $score) ? "second" : "first";
			if ($last_score === $score) $leaderboardCounter--;
		} elseif ($leaderboardCounter == 3) {
			if ($last_score !== $score) { $trophy = "third"; $third_score = $score; }
			else { $trophy = "second"; $leaderboardCounter--; }
		} elseif ($leaderboardCounter > 3 && $third_score === $score) {
			$trophy = "third"; $leaderboardCounter--;
		} elseif ($leaderboardCounter > 3 && $last_score === $score) {
			$leaderboardCounter--;
		}

		if (isset($_SESSION['userData']['user_id']) && $_SESSION['userData']['user_id'] == $uid) $fireworks = true;

		$highlight  = isset($_SESSION['userData']['user_id']) && $uid == $_SESSION['userData']['user_id'];
		$avatar_url = avatar_url($u['discord_id'], $u['avatar']);
		$name_html  = "<a href='profile.php?username=" . urlencode($u['username']) . "'>" . htmlspecialchars($u['username']) . "</a>";
		$stats = [
			'Points'    => number_format($data['total_pts']),
		];
		// Only show the columns this board actually counts -- carrying a
		// Daily/Missions/Raids column of zeroes on Game Master would say the
		// board was broken rather than that those don't count here.
		if ($scope !== 'games') {
			$stats['Daily']    = number_format($data['daily']);
			$stats['Missions'] = number_format($data['mission']);
		}
		$stats['Swaps']     = number_format($data['skullswap']);
		$stats['Gauntlets'] = number_format($data['gauntlet']);
		$stats['Crawls']    = number_format($data['crawl']);
		$stats['Conquests'] = number_format($data['conquest']);
		$stats['Races']     = number_format($data['racer']);
		if ($scope !== 'games') {
			$stats['Raids'] = number_format($data['raid']);
		}
		$stats['Bosses']  = number_format($data['boss']);
		$stats['M3RPG']   = number_format($data['monstrocity']);
		// Last, matching where Obscura sits in the Games group on the hub.
		$stats['Obscura'] = number_format($data['obscura']);
		$stats['Sieges']  = number_format($data['guardians']);
		$lb_rows[] = ['rank' => $leaderboardCounter, 'trophy' => $trophy, 'avatar_url' => $avatar_url, 'name' => $name_html, 'highlight' => $highlight, 'stats' => $stats, 'reward' => ''];
		$last_score = $score;
	}

	renderLeaderboardList($lb_rows);
	if ($fireworks) fireworks();
}

// Check Monstrocity Leaderboard
/**
 * An average level, printed the way a person would write it.
 *
 * The all-time Monstrocity board ranks on AVG(level), and MySQL hands an
 * AVG back as a DECIMAL -- so the hub card read "Lvl 28.0000" and the row
 * under "Avg Level" read the same. The monthly board uses MAX(level) and
 * is a plain integer, which is why only one of the two ever looked wrong.
 *
 * One decimal is the most that means anything for an average of levels,
 * and a whole number drops the point entirely: 28.0000 -> 28,
 * 27.6667 -> 27.7. number_format runs first so the string always contains
 * a '.', which is what stops the rtrim pair turning "20" into "2".
 */
function lbAvgLevel($v) {
	return rtrim(rtrim(number_format(round((float)$v, 1), 1, '.', ''), '0'), '.');
}

function checkMonstrocityLeaderboard($conn, $monthly=false, $rewards=false){
	$claw = 30000;
	$carbon = 30000;
	$where = "WHERE project_id = '36'";
	$attempts = "SUM(attempts) AS completions";
	if($monthly || $rewards){
		$where = "WHERE reward = '0' AND project_id = '36'";
		$attempts = "attempts AS completions";
	}
	$sql =" SELECT ".($monthly ? "MAX" : "AVG")."(score) AS max_score, ".$attempts.", ".($monthly ? "MAX" : "AVG")."(level) AS max_level, user_id, discord_id, avatar, visibility, username FROM scores INNER JOIN users ON users.id = scores.user_id ".$where." GROUP BY user_id ORDER BY max_level DESC, max_score DESC";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
		$fireworks = false;
		$leaderboardCounter = 0;
		$last_total = 0;
		$third_total = 0;
		$width = 40;
		$score = 0;
		$description = "";
		$counter = 0;
		$lb_rows = [];
		if($monthly){
			// monthly mode — reward column will be included in lb_rows
		}
		while($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			if($leaderboardCounter <= 3){ global $leaderboard_top3; $leaderboard_top3[] = ['username'=>$row['username'],'discord_id'=>$row['discord_id'],'avatar'=>$row['avatar'],'visibility'=>$row['visibility'],'score'=>'Lvl '.lbAvgLevel($row['max_level'])]; }
			$trophy = "";
			$level = $row["max_level"];
			$score = $row["max_score"];
			if($leaderboardCounter == 1){
				//$width = 50;
				$trophy = "first";
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 2){
				//$width = 45;
				if($last_total != $score){
					$trophy = "second";
				}else{
					$trophy = "first";
					$leaderboardCounter--;
				}
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter == 3){
				//$width = 40;
				if($last_total != $score){
					$trophy = "third";
					$third_total = $score;
				}else{
					$trophy = "second";
					$leaderboardCounter--;
				}
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $third_total == $score){
				$trophy = "third";
				$leaderboardCounter--;
				if(isset($_SESSION['userData']['user_id'])){
					if($_SESSION['userData']['user_id'] == $row["user_id"]){
						$fireworks = true;
					}
				}
			}else if($leaderboardCounter > 3 && $last_total == $score){
				$leaderboardCounter--;
			}
			$highlight = "";
			if(isset($_SESSION['userData']['user_id'])){
				if($row["user_id"] == $_SESSION['userData']['user_id']){
					$highlight = "highlight";
				}
			}
			$avatar_url = avatar_url($row["discord_id"], $row["avatar"]);
			$name_html = "<a href='profile.php?username=".urlencode($row["username"])."'>".htmlspecialchars($row["username"])."</a>";
			$level_label = $monthly ? "Level" : "Avg Level";
			$score_label = $monthly ? "Score" : "Avg Score";
			$stats = [$level_label=>lbAvgLevel($row["max_level"]),$score_label=>number_format($row["max_score"]),'Completions'=>number_format($row["completions"])];
			$reward_col = $monthly ? number_format(round($claw/$leaderboardCounter))." CLAW + ".number_format(round($carbon/$leaderboardCounter))." CARBON" : '';
			$lb_rows[] = ['rank'=>$leaderboardCounter,'trophy'=>$trophy,'avatar_url'=>$avatar_url,'name'=>$name_html,'highlight'=>($highlight=="highlight"),'stats'=>$stats,'reward'=>$reward_col];
			$last_total = $score;
			if($rewards){
				updateBalance($conn, $row["user_id"], 36, round($claw/$leaderboardCounter));
				logCredit($conn, $row["user_id"], round($claw/$leaderboardCounter), 36);
				updateBalance($conn, $row["user_id"], 15, round($carbon/$leaderboardCounter));
				logCredit($conn, $row["user_id"], round($carbon/$leaderboardCounter), 15);

				// Limit number of rows added to description to prevent going over Discord notification text length limit
				if($counter <= 45){
					$description .= "- ".(($leaderboardCounter<10)?"0":"").$leaderboardCounter." "."<@".$row["discord_id"]."> Level: ".$row["max_level"].", Score: ".$row["max_score"].", Attempts: ".$row["attempts"]."\r\n";
					$description .= "        ".number_format(round($claw/$leaderboardCounter))." CLAW/CARBON\r\n";
				}
			}
		}
		if($rewards){
			// Mark all current scores as rewarded
			resetMonstrocityScores($conn);
			
			// Delete all Monstrocity progress
			deleteMonstrocityProgress($conn);
				
			$title = "Monthly Monstrocity Leaderboard Results";
			$imageurl = "";
			discordmsg($title, $description, $imageurl, "https://skulliance.io/staking");
		}
		renderLeaderboardList($lb_rows);
		if($fireworks){
			fireworks();
		}
	}else{
		echo "<p>No Skull Swaps have been completed yet for the week.</p>";
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterbyswaps" id="filterbyswaps" value="monstrocity"><input type="submit" class="small-button" value="View All Monstrocity Leaderboard"></form><br><br>';
		echo '<img style="width:100%;" src="images/todolist.png"/>';
	}
}

// Return top 3 users for podium display (separate slim query, does not touch existing render functions)
function getLeaderboardTop3($conn, $filterby){
	$rows = [];
	$score_suffix = '';

	if($filterby === 'factions' || $filterby === 'monthly-factions'){
		return null; // No per-user podium for factions
	} else if($filterby === 'missions' || $filterby === 'monthly'){
		$df = ($filterby === 'monthly') ? " AND DATE(missions.created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')" : "";
		$sql = "SELECT COUNT(missions.id) AS total, users.id AS user_id, users.discord_id, users.username, users.avatar, users.visibility FROM users INNER JOIN missions ON missions.user_id = users.id INNER JOIN quests ON quests.id = missions.quest_id WHERE 1=1".$df." GROUP BY users.id ORDER BY total DESC LIMIT 3";
		$score_suffix = ' missions';
	} else if($filterby === 'streaks' || $filterby === 'monthly-streaks'){
		$df = ($filterby === 'monthly-streaks') ? " AND DATE(transactions.created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')" : "";
		$sql = "SELECT COUNT(transactions.id) AS total, transactions.user_id, users.discord_id, users.avatar, users.visibility, users.username FROM transactions INNER JOIN users ON users.id = transactions.user_id WHERE bonus='1' AND ".dailyStreakAmountSql().$df." GROUP BY transactions.user_id ORDER BY total DESC LIMIT 3";
		$score_suffix = ' streaks';
	} else if($filterby === 'raids' || $filterby === 'monthly-raids'){
		$df = ($filterby === 'monthly-raids') ? " AND DATE(raids.created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')" : "";
		$sql = "SELECT COUNT(raids.id) AS total, users.id AS user_id, users.discord_id, users.username, users.avatar, users.visibility FROM users INNER JOIN realms ON users.id = realms.user_id INNER JOIN raids ON raids.offense_id = realms.id WHERE realms.active = '1'".$df." GROUP BY users.id ORDER BY total DESC LIMIT 3";
		$score_suffix = ' raids';
	} else if($filterby === 'swaps' || $filterby === 'weekly-swaps'){
		$rf = ($filterby === 'weekly-swaps') ? " AND reward='0'" : "";
		$sql = "SELECT MAX(score) AS total, user_id, users.discord_id, users.avatar, users.visibility, users.username FROM scores INNER JOIN users ON users.id = scores.user_id WHERE project_id='0'".$rf." GROUP BY user_id ORDER BY total DESC LIMIT 3";
		$score_suffix = ' pts';
	} else if($filterby === 'bosses' || $filterby === 'weekly-bosses'){
		$rf = ($filterby === 'weekly-bosses') ? " WHERE reward='0'" : "";
		$sql = "SELECT SUM(damage_dealt) AS total, user_id, users.discord_id, users.avatar, users.visibility, users.username FROM encounters INNER JOIN users ON users.id = encounters.user_id".$rf." GROUP BY user_id ORDER BY total DESC LIMIT 3";
		$score_suffix = ' dmg';
	} else if($filterby === 'monstrocity' || $filterby === 'monthly-monstrocity'){
		$rf = ($filterby === 'monthly-monstrocity') ? " AND reward='0'" : "";
		$sql = "SELECT MAX(level) AS total, user_id, users.discord_id, users.avatar, users.visibility, users.username FROM scores INNER JOIN users ON users.id = scores.user_id WHERE project_id='36'".$rf." GROUP BY user_id ORDER BY total DESC LIMIT 3";
		$score_suffix = ' lvl';
	} else {
		// NFT count (all projects or specific project)
		$where = "nfts.user_id != 0";
		if($filterby && $filterby != 0){
			$where .= " AND collections.project_id = '".intval($filterby)."'";
		} else {
			$where .= " AND collections.project_id IN(1,2,3,4,5,6)";
		}
		$sql = "SELECT COUNT(nfts.id) AS total, nfts.user_id, users.discord_id, users.avatar, users.visibility, users.username FROM nfts INNER JOIN users ON nfts.user_id=users.id INNER JOIN collections ON collections.id=nfts.collection_id INNER JOIN projects ON projects.id=collections.project_id WHERE ".$where." GROUP BY nfts.user_id ORDER BY total DESC LIMIT 3";
		$score_suffix = ' NFTs';
	}

	$result = $conn->query($sql);
	if(!$result) return null;
	while($row = $result->fetch_assoc()){
		$rows[] = [
			'username'   => $row['username'],
			'discord_id' => $row['discord_id'],
			'avatar'     => $row['avatar'],
			'visibility' => $row['visibility'],
			'score'      => number_format((int)$row['total']).$score_suffix,
		];
	}
	return count($rows) >= 2 ? $rows : null;
}

function deleteMonstrocityProgress($conn){
	// Clear saved progress for all users
	$stmt = $conn->prepare("DELETE FROM progress WHERE project_id = 36");
	$stmt->execute();
	$stmt->close();
}

// Multidimensional array sorting
function array_sort_by_column(&$arr, $col, $dir = SORT_DESC) {
    $sort_col = array();
    foreach ($arr as $key => $row) {
        $sort_col[$key] = $row[$col];
    }

    array_multisort($sort_col, $dir, $arr);
}


// Get Diamond Skull total for specific user
function getDiamondSkullTotal($conn, $user_id=0){
	$sql = "SELECT COUNT(nfts.id) AS total FROM nfts INNER JOIN collections ON nfts.collection_id = collections.id WHERE collections.project_id='7' AND nfts.user_id = '".$user_id."'";
	$result = $conn->query($sql);
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	  	return $row["total"];
	  }
	  //echo "0 results";
	}else{
	  return 0;
	}
}

// Get policy IDs
/**
 * CHAINS THAT ACTUALLY HAVE COLLECTIONS, for the Collections filter.
 *
 * Same rule as the homepage band's hp_chains(): a blockchains row can be
 * configured before anything is on it, and offering a filter that selects
 * nothing is worse than not offering it. INNER JOIN, not LEFT.
 *
 * Returns id => array(slug, name), ordered the way the table is.
 */
function getChainsWithCollections($conn) {
	$out = array();
	$res = @$conn->query(
		"SELECT b.id, b.slug, b.name
		   FROM blockchains b
		   INNER JOIN collections c ON c.blockchain_id = b.id
		  WHERE b.active = 1
		  GROUP BY b.id, b.slug, b.name
		  ORDER BY COUNT(c.id) DESC, b.id ASC");
	while ($res && $row = $res->fetch_assoc())
		$out[(int)$row['id']] = array('slug' => $row['slug'], 'name' => $row['name']);
	return $out;
}

/**
 * The chain's logo, as a table cell. LOGO ONLY -- the name is a tooltip.
 *
 * Four logos down a column are read as a shape, which is the whole point
 * of a logo; repeating the word beside every one of them doubles the
 * column width to restate what the picture already said. The name is on
 * `title`, for the reader who does not recognise a mark.
 *
 * THE alt TEXT IS NOT OPTIONAL AND IS NOT EMPTY. While the name sat next
 * to it the image was decorative and alt='' was right. With the name
 * gone the image IS the information, so an empty alt leaves the column
 * blank to a screen reader and the chain unknowable without a mouse --
 * and `title` is not a substitute, since it is not announced reliably
 * and never appears on touch.
 *
 * Falls back to a lettermark, because icons ship by FTP and a chain
 * added before its logo is uploaded would otherwise put a broken-image
 * glyph in every row of its collections.
 */
function chainBadge($slug, $name) {
	require_once __DIR__ . '/lib/chain-icons.php';
	$file = chain_icon_file($slug);
	$nm   = htmlspecialchars((string)$name, ENT_QUOTES);
	if ($file === '') return "<span class='chain-badge'>" . $nm . "</span>";
	return "<span class='chain-badge' title='" . $nm . "'>"
	     . "<img src='icons/" . rawurlencode($file) . ".png' alt='" . $nm . "' width='24' height='24'"
	     . " loading='lazy' decoding='async' class='chain-badge-i'"
	     . " onerror=\"this.replaceWith(Object.assign(document.createElement('span'),"
	     . "{className:'chain-badge-i chain-badge-m',textContent:'" . chain_icon_mark($slug) . "',"
	     . "title:this.alt,role:'img','aria-label':this.alt}))\">"
	     . "</span>";
}

function getPoliciesListing($conn, $project_id=0, $blockchain_id=0) {
	/*
	 * EVERY COLLECTION, STAKED OR NOT.
	 *
	 * This page is a shop as much as a registry: somebody comparing
	 * reward rates wants to see a collection nobody has staked yet,
	 * because that is the one they can go and buy into. INNER JOIN nfts
	 * hid exactly those -- a collection with no staked NFTs produced no
	 * rows and vanished from its own registry.
	 *
	 * SO THE USER CONDITION MOVES INTO THE JOIN, and this is the one
	 * place it belongs. A LEFT JOIN followed by a WHERE on the right
	 * table's column is an INNER JOIN with extra steps: unmatched rows
	 * come back as NULL and the WHERE then throws them away. The comment
	 * that used to be here warned the old string-appended version was "a
	 * trap the moment anything becomes a LEFT JOIN". This is that
	 * moment.
	 *
	 * The filters stay in WHERE because they are conditions on
	 * COLLECTIONS -- the left table -- so they narrow which collections
	 * are listed rather than which NFTs are counted.
	 *
	 * COUNT(users.id), NOT COUNT(nfts.id). With the join outer, an NFT
	 * whose owner is user 0 or a deleted user still yields a row with
	 * nfts.id set and users.id NULL, and counting nfts.id would credit
	 * the collection with it. Counting users.id counts exactly the pairs
	 * the old INNER JOINs kept: every existing number is unchanged and
	 * the newly visible ones are 0.
	 */
	$cond = array();
	if ((int)$project_id !== 0)    $cond[] = "collections.project_id = '" . (int)$project_id . "'";
	if ((int)$blockchain_id !== 0) $cond[] = "collections.blockchain_id = '" . (int)$blockchain_id . "'";
	$where = $cond ? 'WHERE ' . implode(' AND ', $cond) : '';

	$chains = getChainsWithCollections($conn);

	$sql = "SELECT collections.name AS collection_name, policy, collections.blockchain_id AS blockchain_id, collections.marketplace_slug AS marketplace_slug, rate, projects.name AS project_name, currency, COUNT(users.id) AS total FROM collections INNER JOIN projects ON projects.id = collections.project_id LEFT JOIN nfts ON nfts.collection_id = collections.id LEFT JOIN users ON users.id = nfts.user_id AND users.id != '0' ".$where." GROUP BY collections.id ORDER BY projects.id, collections.name ASC";
	$result = $conn->query($sql);

	/* THE CHAIN COLUMN IS ONLY WORTH ITS WIDTH WHEN THERE IS MORE THAN
	   ONE CHAIN TO TELL APART. On a single-chain platform it is a column
	   of identical logos. */
	$show_chain = count($chains) > 1;

	echo "<table cellspacing='0' id='transactions'>";
	echo "<tr><th align='left'>Collection</th>"
	   . ($show_chain ? "<th align='left'>Chain</th>" : "")
	   . "<th align='left'>Project</th><th align='left'>Reward Rate</th><th align='left'>Total Staked</th></tr>";
	if ($result->num_rows > 0) {
	  // output data of each row
	  	while($row = $result->fetch_assoc()) {
			// Collection name links to the collection on its marketplace, so a
			// staker who sees a reward rate they like can go and buy into it
			// without hunting for the policy themselves.
			//
			// PER CHAIN, because the identifier is not the same thing: Cardano
			// keys on the policy id, XRPL on an artist-chosen slug that cannot
			// be derived from issuer:taxon. collectionMarketUrl() owns that and
			// returns '' when there is nothing safe to link to -- a dead link
			// reads as a broken platform, plain text reads as missing data.
			$gpl_name = htmlspecialchars($row["collection_name"]);
			$gpl_url  = collectionMarketUrl(
				$row["policy"] ?? '',
				$row["blockchain_id"] ?? 1,
				$row["marketplace_slug"] ?? null,
				$conn);
			$gpl_cell = $gpl_url !== ''
				? "<a href='" . htmlspecialchars($gpl_url) . "' target='_blank' rel='noopener'"
				  . " title='View " . $gpl_name . " on its marketplace'>" . $gpl_name . "</a>"
				: $gpl_name;

		  	echo "<tr>";
			echo "<td align='left'>".$gpl_cell."</td>";
			if ($show_chain) {
				$gpl_bid = (int)($row["blockchain_id"] ?? 1);
				echo "<td align='left'>" . (isset($chains[$gpl_bid])
					? chainBadge($chains[$gpl_bid]['slug'], $chains[$gpl_bid]['name'])
					: '') . "</td>";
			}
			echo "<td align='left'>".htmlspecialchars($row["project_name"])."</td>";
			echo "<td align='left'>".$row["rate"]." ".$row["currency"]."</td>";
			echo "<td align='left'>".$row["total"]."</td>";
			echo "</tr>";
	  	}
	} else {
	  //echo "0 results";
	}
	echo "</table>";
}

/* REALMS */

function checkRealm($conn){
	if(isset($_SESSION['userData']['user_id'])){
		$sql = "SELECT id FROM realms WHERE user_id='".$_SESSION['userData']['user_id']."'";
		$result = $conn->query($sql);

		if ($result->num_rows > 0) {
			return true;
		} else {
			return false;
		}
	}
}

/* The founding grant: this many of EVERY core project currency. Named
   because the onboarding page promises it in words and must read the
   same number -- a hand-typed list beside this loop is a promise kept
   in two places, and the page is the half that gets forgotten. */
define('REALM_STARTER_EACH', 1000);

/*
 * $theme_id IS A PROJECT ID, like project_id beside it, and the realm's
 * picture is images/themes/<theme_id>.jpg.
 *
 * IT DEFAULTS TO THE FACTION. It used to be written as a hardcoded 7 --
 * the house theme, which is not a faction anybody can join -- and
 * realms.php then overwrote it with array_rand() over every core AND
 * partner project. So a member picked a faction and was given somebody
 * else's banner, with two writes and a window in between where the realm
 * existed wearing neither.
 *
 * The caller decides, because only it knows whether the posted faction
 * was a real one; 7 remains the fallback for exactly the case where it
 * was not.
 *
 * $faction IS CAST, not escaped. It arrives from a POST field and was
 * interpolated into this INSERT raw.
 */
/**
 * The factions a realm can actually be founded under, as two groups.
 *
 * ONE LIST, BECAUSE THERE WERE TWO AND THEY DISAGREED. realms-onboarding.php
 * offers core factions AND partner factions in its picker; realms.php then
 * validated the posted value against the CORE list alone, so every member
 * who chose a partner -- a perfectly ordinary choice, offered to them on the
 * same screen -- had their realm fall back to the house theme. Two realms in
 * a row came out wearing it, reported as "I don't think themes are working
 * as intended".
 *
 * Returns array('core' => …, 'partner' => …), both keyed by project id, so
 * the picker can still render its two optgroups from the same source the
 * validator uses.
 *
 * 7 IS NOT A FACTION. It is the house theme and nobody joins it, which is
 * why the picker never offered it -- and why a realm landing on it is the
 * signature of this exact bug rather than of anybody's choice.
 *
 * 15 IS ALREADY GONE: getProjects('partner') excludes it, and it is the one
 * id with no images/themes/<id>.jpg. Verified by probing 1-30 on the live
 * server; every other id in both lists has artwork, which is what makes the
 * offered set safe to use as a theme set.
 */
function realmFactions($conn){
	$core = getProjects($conn, "core");
	if(!is_array($core)) $core = array();
	unset($core[7]);
	$partner = getProjects($conn, "partner");
	if(!is_array($partner)) $partner = array();
	return array('core' => $core, 'partner' => $partner);
}

/** The same thing flattened: every id the picker offers, keyed by id. */
function realmFactionIds($conn){
	$f = realmFactions($conn);
	/* Union by key -- core ids are <= 7 and partner ids are > 7, so there is
	   nothing to collide. */
	return $f['core'] + $f['partner'];
}

function createRealm($conn, $realm, $faction, $theme_id = 7){
	if(isset($_SESSION['userData']['user_id'])){
		$faction  = (int)$faction;
		$theme_id = (int)$theme_id;
		$sql = "INSERT INTO realms (name, user_id, project_id, theme_id)
		VALUES ('".mysqli_real_escape_string($conn, $realm)."', '".$_SESSION['userData']['user_id']."', '".$faction."', '".$theme_id."')";

		if ($conn->query($sql) === TRUE) {
		    //echo "New record created successfully";
		    $realm_id = getRealmID($conn);
			foreach(getLocationIDs($conn) AS $location_id){
				$sql = "INSERT INTO realms_locations (realm_id, location_id, level)
				VALUES ('".$realm_id."', '".$location_id."', '0')";

				if ($conn->query($sql) === TRUE) {
				  //echo "New record created successfully";
				} else {
				  //echo "Error: " . $sql . "<br>" . $conn->error;
				}
			}
			// Promotion to provide core project points to realm creators
			$projects = getProjects($conn, "core");
			foreach($projects AS $project_id => $project){
				// Update balance
				updateBalance($conn, $_SESSION['userData']['user_id'], $project_id, REALM_STARTER_EACH);
				// Log transactions
				logCredit($conn, $_SESSION['userData']['user_id'], REALM_STARTER_EACH, $project_id);
			}
			$discord_mention = isset($_SESSION['userData']['discord_id']) ? "<@".$_SESSION['userData']['discord_id'].">" : "A member";
			discordmsg("New Realm Established", $discord_mention." has founded **".$realm."**", "", "https://skulliance.io/staking/realms.php", "realms");
		} else {
		  //echo "Error: " . $sql . "<br>" . $conn->error;
		}
	}
}

function updateRealmTheme($conn, $realm_id, $theme_id){
	$realm_id = (int)$realm_id; $theme_id = (int)$theme_id;
	$sql = "UPDATE realms SET theme_id='".$theme_id."' WHERE id='".$realm_id."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

function updateRealmFaction($conn, $realm_id, $faction){
	$realm_id = (int)$realm_id; $faction = (int)$faction;
	$sql = "UPDATE realms SET project_id='".$faction."' WHERE id='".$realm_id."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

function getRealmFaction($conn, $realm_id){
	$sql = "SELECT project_id FROM realms WHERE id='".$realm_id."'";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			return $row['project_id'];
		}
	} else {

	}
}

function verifyRealmFaction($conn, $faction){
	$sql = "SELECT DISTINCT collections.project_id AS project_id, nfts.user_id AS user_id FROM nfts INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id 
		    WHERE nfts.user_id='".$_SESSION['userData']['user_id']."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			if($row["project_id"] == $faction){
				return true;
			}
		}
	} else {
		return false;
	}
	return false;
}

function verifyRealmTheme($conn, $theme_id){
	$sql = "SELECT DISTINCT collections.project_id AS project_id, nfts.user_id AS user_id FROM nfts INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id 
		    WHERE nfts.user_id='".$_SESSION['userData']['user_id']."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			if($row["project_id"] == $theme_id){
				return true;
			}
		}
	} else {
		return false;
	}
	return false;
}

function getRealmThemeID($conn, $realm_id){
	$sql = "SELECT theme_id FROM realms WHERE id='".$realm_id."'";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			return $row['theme_id'];
		}
	} else {

	}
}

function updateRealmName($conn, $realm_id, $name){
	$sql = "UPDATE realms SET name='".mysqli_real_escape_string($conn, $name)."' WHERE id='".$realm_id."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

function getRealmInfo($conn){
	if(isset($_SESSION['userData']['user_id'])){
		$sql = "SELECT * FROM realms WHERE user_id='".$_SESSION['userData']['user_id']."'";
		$result = $conn->query($sql);
		
		$realm = array();
		if ($result->num_rows > 0) {
			while($row = $result->fetch_assoc()) {
				$realm["id"] = $row["id"];
				$realm["name"] = $row["name"];
				$realm["project_id"] = $row["project_id"];
				$realm["theme_id"] = $row["theme_id"];
				return $realm;
			}
		} else {

		}
	}
}

function getFactionUserIDs($conn, $faction){
	$faction = (int)$faction;
	$sql = "SELECT user_id FROM realms WHERE project_id = '".$faction."' AND active = '1'";
	$result = $conn->query($sql);
	
	$user_ids = array();
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			$user_ids[$row["user_id"]] = $row["user_id"];
		}
	} else {

	}
	return $user_ids;
}

function getRealmID($conn){
	if(isset($_SESSION['userData']['user_id'])){
		$sql = "SELECT id FROM realms WHERE user_id='".$_SESSION['userData']['user_id']."' AND active='1'";
		$result = $conn->query($sql);

		if ($result->num_rows > 0) {
			while($row = $result->fetch_assoc()) {
				return $row['id'];
			}
		} else {

		}
	}
}

function getRealmName($conn){
	if(isset($_SESSION['userData']['user_id'])){
		$sql = "SELECT name FROM realms WHERE user_id='".$_SESSION['userData']['user_id']."'";
		$result = $conn->query($sql);

		if ($result->num_rows > 0) {
			while($row = $result->fetch_assoc()) {
				return $row['name'];
			}
		} else {

		}
	}
}

function getRealmUserID($conn, $realm_id){
	$sql = "SELECT realms.id AS realm_id, users.id AS user_id FROM realms INNER JOIN users ON users.id = realms.user_id WHERE realms.id = '".$realm_id."'";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			return $row["user_id"];
		}
	}else{
		
	}
}

function getLocationInfo($conn){
	$sql = "SELECT name, description, type, project_id FROM locations ORDER BY type DESC";
	$result = $conn->query($sql);
	
	$locations = array();
	$location = array();
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			$location['name'] = $row['name'];
			$location['description'] = $row['description'];
			$location['type'] = $row['type'];
			$locations[$row['project_id']] = $location;
		}
	} else {

	}
	return $locations;
}

function getLocationIDs($conn){
	$sql = "SELECT id FROM locations";
	$result = $conn->query($sql);
	
	$locations = array();
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			$locations[$row['id']] = $row['id'];
		}
	} else {

	}
	return $locations;
}

function getRealmLocationLevels($conn){
	if(isset($_SESSION['userData']['user_id'])){
		$realm_id = getRealmID($conn);
		$sql = "SELECT location_id, level FROM realms_locations WHERE realm_id = '".$realm_id."'";
		$result = $conn->query($sql);
		
		$levels = array();
		if ($result->num_rows > 0) {
			while($row = $result->fetch_assoc()) {
				$levels[$row['location_id']] = $row['level'];
			}
		} else {

		}
		return $levels;
	}
}

function getRealmLocationsWithShields($conn, $realm_id){
	$sql = "SELECT l.name, rl.location_id, rl.id AS rl_id, rl.level, l.type AS location_type FROM realms_locations rl INNER JOIN locations l ON l.id = rl.location_id WHERE rl.realm_id = '".$realm_id."' ORDER BY l.type DESC, l.id ASC";
	$result = $conn->query($sql);
	$_boost_map = array(1=>4, 2=>3, 3=>2, 4=>1);
	$locations = array();
	if($result) while($row = $result->fetch_assoc()){
		$shield_res = $conn->query("SELECT id FROM realms_locations_consumables WHERE realm_location_id='".$row['rl_id']."' AND consumable_id='6' AND raid_id='0' LIMIT 1");
		$boost_res  = $conn->query("SELECT consumable_id FROM realms_locations_consumables WHERE realm_location_id='".$row['rl_id']."' AND consumable_id IN (1,2,3,4) AND raid_id='0'");
		$_loc_boost = 0;
		if($boost_res && $boost_res->num_rows > 0){
			while($br = $boost_res->fetch_assoc()) $_loc_boost += $_boost_map[intval($br['consumable_id'])];
		}
		$locations[] = array(
			'name'          => $row['name'],
			'location_id'   => $row['location_id'],
			'level'         => $row['level'],
			'location_type' => $row['location_type'],
			'has_shield'    => ($shield_res && $shield_res->num_rows > 0),
			'success_boost' => min(10, $_loc_boost),
		);
	}
	return $locations;
}

function getRealmLocationNamesLevels($conn, $realm_id){
	$sql = "SELECT locations.name AS name, location_id, level, locations.type AS location_type FROM realms_locations INNER JOIN locations ON locations.id = realms_locations.location_id WHERE realm_id = '".$realm_id."' ORDER BY locations.type DESC, locations.id ASC";
	$result = $conn->query($sql);
	
	$levels = array();
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			$levels[$row['name']] = $row['level'];
		}
	} else {

	}
	return $levels;
}

/*
 * THE HIGHEST LEVEL AN UPGRADE CAN BUY.
 *
 * Not the highest level a location can BE. Raids credit levels with no cap
 * (updateRealmLocationLevel), and holding a location well above this is a
 * deliberate playstyle -- drift past the ceiling and few realms will attack
 * you. What this caps is the purchase: past it there is nothing left to buy,
 * so nothing is offered.
 */
if (!defined('REALM_UPGRADE_CEILING')) define('REALM_UPGRADE_CEILING', 10);

/**
 * THE PRICE OF AN UPGRADE, DECIDED BY THE SERVER.
 *
 * ajax/upgrade-realm-location.php used to take duration, cost, project_id AND
 * realm_id straight off the query string and hand them to
 * upgradeRealmLocation(), which intval'd them and spent them. The comment in
 * that endpoint said "need to double check duration and cost in case someone
 * tries to manually override these variables in the JS function" and no such
 * check was ever written. A crafted request could therefore buy a level 10
 * upgrade for nothing, and because updateBalance() has no floor and the
 * endpoint spends -$cost, a NEGATIVE cost credited the account instead of
 * debiting it. It could also name somebody else's realm.
 *
 * So nothing about the transaction is taken from the client any more except
 * WHICH location and WHICH currency. Everything else is derived here:
 *
 *   realm       the session user's own, via getRealmID(). Never a parameter.
 *   duration    the next level up, capped at 10 -- the same three lines
 *               realms.php printed, which is why both now call this instead
 *               of each keeping a copy.
 *   cost        duration * 100, doubled when paying in another project's
 *               points (the $points_multiplier the page has always applied).
 *
 * Returns array('ok'=>bool, 'why'=>string, ...quote). Callers render from the
 * quote so the price shown and the price charged cannot drift apart.
 */
function realmUpgradeQuote($conn, $location_id, $project_id = 0){
	$out = array('ok' => false, 'why' => '', 'realm_id' => 0, 'location_id' => 0,
	             'level' => 0, 'duration' => 0, 'cost' => 0, 'project_id' => 0,
	             'currency' => '', 'balance' => 0, 'multiplier' => 1,
	             'at_ceiling' => false);
	if (empty($_SESSION['userData']['user_id'])) { $out['why'] = 'Not signed in.'; return $out; }

	$location_id = (int)$location_id;
	$project_id  = (int)$project_id;
	if ($location_id <= 0) { $out['why'] = 'No location.'; return $out; }

	/* THE REALM IS NOT A PARAMETER. Whatever the client said, this is the
	   signed-in player's realm or there is no transaction. */
	$realm_id = (int)getRealmID($conn);
	if ($realm_id <= 0) { $out['why'] = 'You have no realm.'; return $out; }
	$out['realm_id'] = $realm_id;
	$out['location_id'] = $location_id;

	/* The location has to exist and be part of that realm. */
	$chk = $conn->query("SELECT l.id FROM locations l
	                     INNER JOIN realms_locations rl
	                        ON rl.location_id = l.id AND rl.realm_id = ".$realm_id."
	                     WHERE l.id = ".$location_id." LIMIT 1");
	if (!$chk || !$chk->num_rows) { $out['why'] = 'No such location in your realm.'; return $out; }

	if (checkRealmLocationUpgrade($conn, $realm_id, $location_id)) {
		$out['why'] = 'That location is already being upgraded.';
		return $out;
	}

	$level = (int)getRealmLocationLevel($conn, $realm_id, $location_id);
	$out['level'] = $level;

	/*
	 * NOTHING IS SOLD AT OR ABOVE THE CEILING.
	 *
	 * The page used to offer "Maintain Lv10" here and it could only cost you.
	 * At exactly 10 it took 1,000 currency and ten days of lockout to change
	 * nothing; above 10 -- where raids legitimately push a location, and
	 * where power players deliberately sit -- upgradeRealmLocationLevel()
	 * SET the level back to 10. Measured: a level 21 Portal came out at 10.
	 * Completing an upgrade does nothing else (it sets the level, clears the
	 * row, burns a Fast Forward and posts to Discord), so there is no state
	 * at 10+ in which buying one helps.
	 *
	 * Refused here and not only in the markup, because the button was never
	 * the thing that decided -- see this function's header.
	 */
	if ($level >= REALM_UPGRADE_CEILING) {
		$out['at_ceiling'] = true;
		$out['why'] = 'Already at the upgrade ceiling.';
		return $out;
	}
	$duration = $level + 1;
	$out['duration'] = $duration;

	$base = $duration * 100;

	/* WHICH CURRENCY. The location's own project is the default and costs
	   base; anything else is partner points at the multiplier. Project 15 is
	   excluded here exactly as getLocationBalances() excludes it. */
	$mult = isset($GLOBALS['points_multiplier']) ? (int)$GLOBALS['points_multiplier'] : 2;
	if ($project_id === 0) $project_id = $location_id;
	if ($project_id === $location_id) {
		$out['multiplier'] = 1;
		$cost = $base;
	} else {
		if ($project_id === 15) { $out['why'] = 'That balance cannot be spent here.'; return $out; }
		$pchk = $conn->query("SELECT id FROM projects WHERE id = ".$project_id." LIMIT 1");
		if (!$pchk || !$pchk->num_rows) { $out['why'] = 'No such balance.'; return $out; }
		$out['multiplier'] = $mult;
		$cost = $base * $mult;
	}
	$out['project_id'] = $project_id;
	$out['cost'] = $cost;

	$cur = $conn->query("SELECT currency FROM projects WHERE id = ".$project_id." LIMIT 1");
	if ($cur && ($crow = $cur->fetch_assoc())) $out['currency'] = $crow['currency'];

	/* AND IT HAS TO BE AFFORDABLE. updateBalance() has no floor -- it writes
	   whatever sum it is handed -- so without this a request could simply
	   drive a balance negative. */
	$balance = (int)getBalance($conn, $project_id);
	$out['balance'] = $balance;
	if ($balance < $cost) {
		$out['why'] = 'Need '.number_format($cost - $balance).' more '.$out['currency'].'.';
		return $out;
	}

	$out['ok'] = true;
	return $out;
}

function upgradeRealmLocation($conn, $realm_id, $location_id, $duration, $cost, $project_id){
	if(isset($_SESSION['userData']['user_id'])){
		$realm_id    = intval($realm_id);
		$location_id = intval($location_id);
		$duration    = intval($duration);
		$cost        = intval($cost);
		$project_id  = intval($project_id);
		// level = target level (always the full requested duration).
		// duration = timer days: halved when Fast Forward is equipped, otherwise full.
		$ff_check = $conn->query("SELECT rlc.id FROM realms_locations_consumables rlc INNER JOIN realms_locations rl ON rl.id = rlc.realm_location_id WHERE rl.realm_id='".$realm_id."' AND rl.location_id='".$location_id."' AND rlc.consumable_id='5' AND rlc.raid_id=0");
		$timer = ($ff_check && $ff_check->num_rows > 0)
			? max(1, (int)ceil($duration / 2))
			: $duration;
		$sql = "INSERT INTO upgrades (realm_id, location_id, duration, level, created_date)
		VALUES ('".$realm_id."', '".$location_id."', '".$timer."', '".$duration."', NOW())";

		if ($conn->query($sql) === TRUE) {
		  //echo "New record created successfully";
		  updateBalance($conn, $_SESSION['userData']['user_id'], $project_id, -$cost);
		  logDebit($conn, $_SESSION['userData']['user_id'], 0, $cost, $project_id, $crafting=0, $mission_id=0, $location_id);

		  // Discord webhook — Upgrade Initiated
		  $ug_res = $conn->query("SELECT r.name AS realm_name, r.theme_id, l.name AS loc_name, l.type AS loc_type, p.currency FROM realms r INNER JOIN locations l ON l.id='".$location_id."' INNER JOIN projects p ON p.id='".$project_id."' WHERE r.id='".$realm_id."'");
		  if ($ug_res && ($ug_row = $ug_res->fetch_assoc())) {
		    $ug_username   = !empty($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : (!empty($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : 'Unknown');
		    $ug_discord    = isset($_SESSION['userData']['discord_id']) ? $_SESSION['userData']['discord_id'] : '';
		    $ug_avatar     = isset($_SESSION['userData']['avatar']) ? $_SESSION['userData']['avatar'] : '';
		    $ug_mention    = $ug_discord ? "<@".$ug_discord.">" : $ug_username;
		    $ug_profile    = "https://skulliance.io/staking/profile.php?username=".urlencode($ug_username);
		    $ug_loc_icon   = "https://skulliance.io/staking/icons/locations/".$ug_row['loc_name'].".png";
		    $ug_realm_img  = "https://skulliance.io/staking/images/themes/".$ug_row['theme_id'].".jpg";
		    $ug_cons_res   = $conn->query("SELECT c.name FROM consumables c INNER JOIN realms_locations_consumables rlc ON rlc.consumable_id=c.id INNER JOIN realms_locations rl ON rl.id=rlc.realm_location_id WHERE rl.realm_id='".$realm_id."' AND rl.location_id='".$location_id."' AND rlc.raid_id=0");
		    $ug_cons = [];
		    if ($ug_cons_res) { while ($cr = $ug_cons_res->fetch_assoc()) $ug_cons[] = $cr['name']; }
		    $ug_loc_name = ucwords($ug_row['loc_name']);
		    $ug_desc  = $ug_mention." initiated a **Level ".$duration."** upgrade on **".$ug_loc_name."** in **".$ug_row['realm_name']."**!\n\n";
		    $ug_desc .= "🏰 **Realm:** ".$ug_row['realm_name']."\n";
		    $ug_desc .= "📍 **Location:** ".$ug_loc_name." (".ucfirst($ug_row['loc_type']).")\n";
		    $ug_desc .= "⬆️ **Target Level:** ".$duration."\n";
		    $ug_desc .= "⏱️ **Duration:** ".$timer." ".($timer==1?"day":"days");
		    if ($timer < $duration) $ug_desc .= " *(Fast Forward applied)*";
		    $ug_desc .= "\n💰 **Cost:** ".number_format($cost)." ".$ug_row['currency'];
		    if (!empty($ug_cons)) $ug_desc .= "\n🎒 **Items:** ".implode(", ", $ug_cons);
		    $ug_author = array("name" => $ug_username, "icon_url" => $ug_loc_icon, "url" => $ug_profile);
		    discordmsg("🔨 Upgrade Started: ".$ug_loc_name, $ug_desc, $ug_realm_img, "https://skulliance.io/staking/realms.php", "realms", $ug_loc_icon, "FF9900", $ug_author);
		  }
		} else {
		  //echo "Error: " . $sql . "<br>" . $conn->error;
		}
	}
}

function getRealmLocationUpgrade($conn, $realm_id, $location_id){
	$sql = "SELECT id, location_id, duration, level, created_date FROM upgrades WHERE realm_id = '".$realm_id."' AND location_id = '".$location_id."'";
	$result = $conn->query($sql);

	$status = array();
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			$target_level = ($row['level'] > 0) ? $row['level'] : $row['duration'];
			$date = strtotime('+'.$row["duration"].' day', strtotime($row["created_date"]));
			$remaining = $date - time();
			$days_remaining = floor(($remaining / 86400));
			$hours_remaining = floor(($remaining % 86400) / 3600);
			$minutes_remaining = floor(($remaining % 3600) / 60);
			if($date > time()){
				$time_message  = "<div class='location-meta' style='font-weight:normal;text-align:right;'>";
				$time_message .= "Lv".$target_level." upgrade";
				$time_message .= " &bull; ".$row['duration']." ".(($row['duration']==1)?"day":"days");
				$time_message .= "<br><span class='countdown' data-deadline='".$date."'>".$days_remaining."d ".$hours_remaining."h ".$minutes_remaining."m 0s</span>";
				$time_message .= "</div>";
				$status[$row['location_id']] = $time_message;
			}
		}
	}
	return $status;
}

function checkRealmLocationUpgrade($conn, $realm_id, $location_id){
	$sql = "SELECT id FROM upgrades WHERE realm_id = '".$realm_id."' AND location_id = '".$location_id."'";
	$result = $conn->query($sql);
	
	$status = array();
	if ($result->num_rows > 0) {
		return true;
	}else{
		return false;
	}
}

function getRealmLocationsUpgrades($conn){
	if(isset($_SESSION['userData']['user_id'])){
		$realm_id = getRealmID($conn);
		$sql = "SELECT id, location_id, duration, level, created_date FROM upgrades WHERE realm_id = '".$realm_id."'";
		$result = $conn->query($sql);

		$status = array();
		if ($result->num_rows > 0) {
			while($row = $result->fetch_assoc()) {
				$target_level = ($row['level'] > 0) ? $row['level'] : $row['duration'];
				$date = strtotime('+'.$row["duration"].' day', strtotime($row["created_date"]));
				$remaining = $date - time();
				$days_remaining = floor(($remaining / 86400));
				$hours_remaining = floor(($remaining % 86400) / 3600);
				$minutes_remaining = floor(($remaining % 3600) / 60);
				if($date > time()){
					$time_message  = "<div class='location-meta' style='font-weight:normal;text-align:right;'>";
					$time_message .= "Lv".$target_level." upgrade";
					$time_message .= " &bull; ".$row['duration']." ".(($row['duration']==1)?"day":"days");
					$time_message .= "<br><span class='countdown' data-deadline='".$date."'>".$days_remaining."d ".$hours_remaining."h ".$minutes_remaining."m 0s</span>";
					$time_message .= "</div>";
					$status[$row['location_id']] = $time_message;
				}else{
					upgradeRealmLocationLevel($conn, $realm_id, $row['location_id'], $target_level);
					deleteRealmLocationUpgrade($conn, $realm_id, $row['location_id']);
					//$time_message = "0d 0h 0m";
					// Burn Fast Forward consumable when upgrade completes
					$conn->query("DELETE rlc FROM realms_locations_consumables rlc INNER JOIN realms_locations rl ON rl.id = rlc.realm_location_id WHERE rl.realm_id='".$realm_id."' AND rl.location_id='".$row['location_id']."' AND rlc.consumable_id='5'");

					// Discord webhook — Upgrade Complete
					$uc_res = $conn->query("SELECT r.name AS realm_name, r.theme_id, l.name AS loc_name, l.type AS loc_type FROM realms r INNER JOIN locations l ON l.id='".$row['location_id']."' WHERE r.id='".$realm_id."'");
					if ($uc_res && ($uc_row = $uc_res->fetch_assoc())) {
					  $uc_username   = !empty($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : (!empty($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : 'Unknown');
					  $uc_discord    = isset($_SESSION['userData']['discord_id']) ? $_SESSION['userData']['discord_id'] : '';
					  $uc_mention    = $uc_discord ? "<@".$uc_discord.">" : $uc_username;
					  $uc_profile    = "https://skulliance.io/staking/profile.php?username=".urlencode($uc_username);
					  $uc_loc_icon   = "https://skulliance.io/staking/icons/locations/".$uc_row['loc_name'].".png";
					  $uc_realm_img  = "https://skulliance.io/staking/images/themes/".$uc_row['theme_id'].".jpg";
					  $uc_loc_name = ucwords($uc_row['loc_name']);
					  $uc_desc  = $uc_mention."'s **".$uc_loc_name."** in **".$uc_row['realm_name']."** has reached **Level ".$target_level."**!\n\n";
					  $uc_desc .= "🏰 **Realm:** ".$uc_row['realm_name']."\n";
					  $uc_desc .= "📍 **Location:** ".$uc_loc_name." (".ucfirst($uc_row['loc_type']).") \n";
					  $uc_desc .= "⬆️ **New Level:** ".$target_level."\n";
					  $uc_desc .= "⏱️ **Duration:** ".$row['duration']." ".($row['duration']==1?"day":"days");
					  $uc_author = array("name" => $uc_username, "icon_url" => $uc_loc_icon, "url" => $uc_profile);
					  discordmsg("✅ Upgrade Complete: ".$uc_loc_name, $uc_desc, $uc_realm_img, "https://skulliance.io/staking/realms.php", "realms", $uc_loc_icon, "00C8A0", $uc_author);
					}
				}
			}
		} else {

		}
		return $status;
	}
}

function getRealmLocationLevel($conn, $realm_id, $location_id){
	$sql = "SELECT level FROM realms_locations WHERE realm_id = '".$realm_id."' AND location_id = '".$location_id."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			return $row["level"];
		}
	}else{
		
	}
}

/**
 * WHEN A LOCATION WAS LAST LEVELLED, and whether we can know.
 *
 * ASKED FOR: "if they recently created a realm or are actively leveling
 * locations or actively raiding, that's all considered active for the
 * default view... That's not good for the player who just created a
 * realm to not see themselves on the map."
 *
 * Nothing recorded it. realms_locations carries a level and a
 * created_date for the ROW, so a realm that has been levelled every day
 * for a week was indistinguishable from one untouched since it was
 * made. This adds the column and the two writers stamp it.
 *
 * CHECKED, NOT ASSUMED, AND CACHED FOR THE REQUEST. mysqli_report is off
 * platform-wide, so a query naming a column that is not there returns
 * FALSE rather than throwing -- and the map's own query returning false
 * is an EMPTY MAP, which reads as the feature being broken. So every
 * caller asks first and leaves the clause out when the answer is no.
 */
function realmLevelStampReady($conn) {
	static $ready = null;
	if ($ready !== null) return $ready;
	if (!is_object($conn)) return $ready = false;
	$r = @$conn->query("SHOW COLUMNS FROM realms_locations LIKE 'last_level_at'");
	if ($r && $r->num_rows > 0) return $ready = true;
	/* One attempt, and failure is survivable: without the column the map
	   simply goes back to counting raids and new realms. */
	@$conn->query("ALTER TABLE realms_locations
	               ADD COLUMN last_level_at DATETIME NULL, ADD INDEX (last_level_at)");
	$r = @$conn->query("SHOW COLUMNS FROM realms_locations LIKE 'last_level_at'");
	return $ready = ($r && $r->num_rows > 0);
}

/**
 * Stamp one, in a statement of its own.
 *
 * SEPARATE FROM THE LEVEL WRITE ON PURPOSE. Folding `last_level_at =
 * NOW()` into the UPDATE that sets the level would mean a missing
 * column takes the LEVEL with it -- the player pays and the upgrade does
 * not happen. A level is the thing that matters; the timestamp is for
 * drawing a map.
 */
function stampRealmLocationLevel($conn, $realm_id, $location_id) {
	if (!realmLevelStampReady($conn)) return;
	@$conn->query("UPDATE realms_locations SET last_level_at = NOW()
	                WHERE realm_id = '" . intval($realm_id) . "'
	                  AND location_id = '" . intval($location_id) . "'");
}

function upgradeRealmLocationLevel($conn, $realm_id, $location_id, $duration){
	$current_level = (int)getRealmLocationLevel($conn, $realm_id, $location_id);
	/*
	 * AN UPGRADE CAN NEVER LOWER A LEVEL.
	 *
	 * These were two clauses that cancelled each other out. The first said
	 * "sync upgrade to current level to avoid penalizing owner"; the second,
	 * "safety precaution in case someone manages to level up a location past
	 * 10", immediately capped it back to 10 and undid the protection. A
	 * level 21 Portal finishing a Maintain came out at 10, and the Realms
	 * leaderboard ranks on SUM(level).
	 *
	 * Above 10 is not something anyone "manages" -- raids credit levels with
	 * no cap and holding a location up there is a deliberate playstyle, the
	 * reward for which is that almost nobody attacks you. So the purchased
	 * target is capped, and the level itself is never reduced.
	 */
	$target    = min(REALM_UPGRADE_CEILING, (int)$duration);
	$duration  = max($current_level, $target);
	$sql = "UPDATE realms_locations SET level = '".$duration."' WHERE realm_id='".$realm_id."' AND location_id='".$location_id."'";
	stampRealmLocationLevel($conn, $realm_id, $location_id);
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

function updateRealmLocationLevel($conn, $realm_id, $location_id, $amount, $type){
	$current_level = getRealmLocationLevel($conn, $realm_id, $location_id);
	if($type == "credit"){
		$new_level = $current_level + $amount;
	}else if($type == "debit"){
		if($current_level != 0){
			$new_level = $current_level - $amount;
		}else{
			$new_level = 0;
		}
	}
	$sql = "UPDATE realms_locations SET level = '".$new_level."' WHERE realm_id='".$realm_id."' AND location_id='".$location_id."'";
	stampRealmLocationLevel($conn, $realm_id, $location_id);
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

function deleteRealmLocationUpgrade($conn, $realm_id, $location_id){
	$sql = "DELETE FROM upgrades WHERE realm_id = '".$realm_id."' AND location_id = '".$location_id."'";

	if ($conn->query($sql) === TRUE) {
	  //echo "Record deleted successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

// ── Realm Location Consumables ─────────────────────────────────────────────
// Note: realms_locations_consumables.realm_location_id = realms_locations.id

// Look up the realms_locations.id for a given realm+location pair
function getRealmLocationID($conn, $realm_id, $location_id){
	$realm_id    = intval($realm_id);
	$location_id = intval($location_id);
	$result = $conn->query("SELECT id FROM realms_locations WHERE realm_id='".$realm_id."' AND location_id='".$location_id."' LIMIT 1");
	if($result && $result->num_rows > 0){ $row = $result->fetch_assoc(); return $row['id']; }
	return null;
}

// Returns array[location_id][consumable_id] = true for all equipped consumables on a realm
function getRealmLocationConsumables($conn, $realm_id){
	$realm_id = intval($realm_id);
	$sql = "SELECT rl.location_id, rlc.consumable_id
	        FROM realms_locations_consumables rlc
	        INNER JOIN realms_locations rl ON rl.id = rlc.realm_location_id
	        WHERE rl.realm_id = '".$realm_id."' AND rlc.raid_id = 0";
	$result = $conn->query($sql);
	$equipped = array();
	if($result && $result->num_rows > 0){
		while($row = $result->fetch_assoc()){
			$equipped[$row['location_id']][$row['consumable_id']] = true;
		}
	}
	return $equipped;
}

// Apply a consumable to a location (deducts from inventory, inserts row)
function applyLocationConsumable($conn, $realm_id, $location_id, $consumable_id){
	if(!isset($_SESSION['userData']['user_id'])) return array('error'=>'Not logged in');
	$user_id       = $_SESSION['userData']['user_id'];
	$realm_id      = intval($realm_id);
	$location_id   = intval($location_id);
	$consumable_id = intval($consumable_id);
	$qty = getCurrentAmount($conn, $user_id, $consumable_id);
	if($qty === "false" || $qty <= 0) return array('error'=>'No inventory');
	$rl_id = getRealmLocationID($conn, $realm_id, $location_id);
	if(!$rl_id) return array('error'=>'Location not found');
	$check = $conn->query("SELECT id FROM realms_locations_consumables WHERE realm_location_id='".$rl_id."' AND consumable_id='".$consumable_id."' AND raid_id=0");
	if($check && $check->num_rows > 0) return array('error'=>'Already equipped');
	updateAmount($conn, $user_id, $consumable_id, -1);
	$conn->query("INSERT INTO realms_locations_consumables (realm_location_id, consumable_id) VALUES ('".$rl_id."', '".$consumable_id."')");
	// FF applied to existing upgrade: halve remaining duration
	$upgrade_info = null;
	if($consumable_id == 5){
		$upg = $conn->query("SELECT duration, created_date FROM upgrades WHERE realm_id='".$realm_id."' AND location_id='".$location_id."'");
		if($upg && $upg->num_rows > 0){
			$upg_row    = $upg->fetch_assoc();
			$completion = strtotime('+'.$upg_row['duration'].' day', strtotime($upg_row['created_date']));
			if($completion > time()){
				$remaining_days = (int)ceil(($completion - time()) / 86400);
				$halve          = (int)ceil($remaining_days / 2);
				$new_duration   = max(0, $upg_row['duration'] - $halve);
				$conn->query("UPDATE upgrades SET duration='".$new_duration."' WHERE realm_id='".$realm_id."' AND location_id='".$location_id."'");
				// Re-query for accurate remaining seconds after update
				$upg2 = $conn->query("SELECT duration, created_date FROM upgrades WHERE realm_id='".$realm_id."' AND location_id='".$location_id."'");
				if($upg2 && $upg2->num_rows > 0){
					$row2 = $upg2->fetch_assoc();
					$comp2 = strtotime('+'.$row2['duration'].' day', strtotime($row2['created_date']));
					$upgrade_info = array('duration'=>intval($row2['duration']), 'remaining_seconds'=>max(0, $comp2 - time()));
				}
			}
		}
	}
	$new_qty = getCurrentAmount($conn, $user_id, $consumable_id);
	if($new_qty === "false") $new_qty = 0;
	$ret = array('success'=>true, 'qty'=>intval($new_qty));
	if($upgrade_info !== null) $ret['upgrade'] = $upgrade_info;
	return $ret;
}

// Remove a consumable from a location and refund to inventory (UI unequip)
function removeLocationConsumableRefund($conn, $realm_id, $location_id, $consumable_id){
	if(!isset($_SESSION['userData']['user_id'])) return array('error'=>'Not logged in');
	$user_id       = $_SESSION['userData']['user_id'];
	$consumable_id = intval($consumable_id);
	$rl_id = getRealmLocationID($conn, $realm_id, $location_id);
	if(!$rl_id) return array('error'=>'Location not found');
	$sql = "DELETE FROM realms_locations_consumables WHERE realm_location_id='".$rl_id."' AND consumable_id='".$consumable_id."' AND raid_id=0";
	if($conn->query($sql) === TRUE && $conn->affected_rows > 0){
		updateAmount($conn, $user_id, $consumable_id, 1);
		// FF removed mid-upgrade: restore remaining duration
		$upgrade_info = null;
		if($consumable_id == 5){
			$upg = $conn->query("SELECT duration, created_date FROM upgrades WHERE realm_id='".$realm_id."' AND location_id='".$location_id."'");
			if($upg && $upg->num_rows > 0){
				$upg_row    = $upg->fetch_assoc();
				$completion = strtotime('+'.$upg_row['duration'].' day', strtotime($upg_row['created_date']));
				if($completion > time()){
					$remaining_days = (int)ceil(($completion - time()) / 86400);
					$new_duration   = $upg_row['duration'] + $remaining_days;
					$conn->query("UPDATE upgrades SET duration='".$new_duration."' WHERE realm_id='".$realm_id."' AND location_id='".$location_id."'");
					// Re-query for accurate remaining seconds after update
					$upg2 = $conn->query("SELECT duration, created_date FROM upgrades WHERE realm_id='".$realm_id."' AND location_id='".$location_id."'");
					if($upg2 && $upg2->num_rows > 0){
						$row2 = $upg2->fetch_assoc();
						$comp2 = strtotime('+'.$row2['duration'].' day', strtotime($row2['created_date']));
						$upgrade_info = array('duration'=>intval($row2['duration']), 'remaining_seconds'=>max(0, $comp2 - time()));
					}
				}
			}
		}
		$new_qty = getCurrentAmount($conn, $user_id, $consumable_id);
		if($new_qty === "false") $new_qty = 1;
		$ret = array('success'=>true, 'qty'=>intval($new_qty));
		if($upgrade_info !== null) $ret['upgrade'] = $upgrade_info;
		return $ret;
	}
	return array('error'=>'Not equipped');
}

// Remove a single consumable from a location without refund (internal raid use)
function removeLocationConsumable($conn, $realm_id, $location_id, $consumable_id, $raid_id=0){
	$consumable_id = intval($consumable_id);
	$raid_id       = intval($raid_id);
	$rl_id = getRealmLocationID($conn, $realm_id, $location_id);
	if(!$rl_id) return;
	if($raid_id > 0){
		$conn->query("UPDATE realms_locations_consumables SET raid_id='".$raid_id."' WHERE realm_location_id='".$rl_id."' AND consumable_id='".$consumable_id."' AND raid_id=0");
	} else {
		$conn->query("DELETE FROM realms_locations_consumables WHERE realm_location_id='".$rl_id."' AND consumable_id='".$consumable_id."' AND raid_id=0");
	}
}

// Burn all consumables from a location when it takes real damage (no refund)
// If FF was equipped, restore the upgrade duration before burning
function burnLocationConsumables($conn, $realm_id, $location_id, $raid_id=0){
	$realm_id    = intval($realm_id);
	$location_id = intval($location_id);
	$raid_id     = intval($raid_id);
	$rl_id = getRealmLocationID($conn, $realm_id, $location_id);
	if(!$rl_id) return;
	// Check if FF is stocked — if so, un-accelerate the upgrade timer.
	// Restore duration to the target level and reset created_date so the full timer runs from now.
	$ff_check = $conn->query("SELECT id FROM realms_locations_consumables WHERE realm_location_id='".$rl_id."' AND consumable_id='5' AND raid_id=0");
	if($ff_check && $ff_check->num_rows > 0){
		$upg = $conn->query("SELECT id FROM upgrades WHERE realm_id='".$realm_id."' AND location_id='".$location_id."'");
		if($upg && $upg->num_rows > 0){
			$conn->query("UPDATE upgrades SET duration = level, created_date = NOW() WHERE realm_id='".$realm_id."' AND location_id='".$location_id."' AND level > 0");
		}
	}
	if($raid_id > 0){
		$conn->query("UPDATE realms_locations_consumables SET raid_id='".$raid_id."' WHERE realm_location_id='".$rl_id."' AND raid_id=0");
	} else {
		$conn->query("DELETE FROM realms_locations_consumables WHERE realm_location_id='".$rl_id."' AND raid_id=0");
	}
}

// Returns true if location has Double Rewards shield (consumable_id=6)
function hasDoubleRewardsShield($conn, $realm_id, $location_id){
	$rl_id = getRealmLocationID($conn, $realm_id, $location_id);
	if(!$rl_id) return false;
	$result = $conn->query("SELECT id FROM realms_locations_consumables WHERE realm_location_id='".$rl_id."' AND consumable_id='6' AND raid_id=0");
	return ($result && $result->num_rows > 0);
}

// Average success rate boost across locations of a type
// type 'defense' = locations 3,5,7 | type 'offense' = locations 1,2,4,6 (portal+offense)
function getLocationSuccessRateBoost($conn, $realm_id, $type){
	$realm_id     = intval($realm_id);
	$boost_map    = array(1=>4, 2=>3, 3=>2, 4=>1);
	$location_ids = ($type == 'defense') ? array(3,5,7) : array(1,2,4,6);
	$boosts = array();
	foreach($location_ids as $lid){
		$loc_boost = 0;
		$sql = "SELECT rlc.consumable_id
		        FROM realms_locations_consumables rlc
		        INNER JOIN realms_locations rl ON rl.id = rlc.realm_location_id
		        WHERE rl.realm_id='".$realm_id."' AND rl.location_id='".$lid."' AND rlc.consumable_id IN (1,2,3,4) AND rlc.raid_id=0";
		$result = $conn->query($sql);
		if($result && $result->num_rows > 0){
			while($row = $result->fetch_assoc()) $loc_boost += $boost_map[intval($row['consumable_id'])];
		}
		$boosts[] = min(10, $loc_boost);
	}
	if(empty($boosts)) return 0;
	return (int)ceil(array_sum($boosts) / count($boosts));
}

// Returns true if ALL locations of the given type have Random Reward (consumable_id=7)
function hasRandomReward($conn, $realm_id, $type){
	$realm_id     = intval($realm_id);
	$location_ids = ($type == 'defense') ? array(3,5,7) : array(1,2,4,6);
	foreach($location_ids as $lid){
		$rl_id = getRealmLocationID($conn, $realm_id, $lid);
		if(!$rl_id) return false;
		$result = $conn->query("SELECT id FROM realms_locations_consumables WHERE realm_location_id='".$rl_id."' AND consumable_id='7' AND raid_id=0");
		if(!$result || $result->num_rows == 0) return false;
	}
	return true;
}

// Consume Random Reward from all locations of a type (no refund — game mechanic)
function consumeRandomRewards($conn, $realm_id, $type, $raid_id=0){
	$realm_id     = intval($realm_id);
	$raid_id      = intval($raid_id);
	$location_ids = ($type == 'defense') ? array(3,5,7) : array(1,2,4,6);
	foreach($location_ids as $lid){
		$rl_id = getRealmLocationID($conn, $realm_id, $lid);
		if(!$rl_id) continue;
		if($raid_id > 0){
			$conn->query("UPDATE realms_locations_consumables SET raid_id='".$raid_id."' WHERE realm_location_id='".$rl_id."' AND consumable_id='7' AND raid_id=0");
		} else {
			$conn->query("DELETE FROM realms_locations_consumables WHERE realm_location_id='".$rl_id."' AND consumable_id='7' AND raid_id=0");
		}
	}
}

// Select a random location ID from all 7 locations
function selectRandomLocationIDAny(){
	return array_rand(array(1=>1, 2=>2, 3=>3, 4=>4, 5=>5, 6=>6, 7=>7), 1);
}

// Get array of consumable_ids used for a specific raid
function retreatRaid($conn, $raid_id){
	if(!isset($_SESSION['userData']['user_id'])) return array('error'=>'Not logged in');
	$user_id = $_SESSION['userData']['user_id'];
	$raid_id = intval($raid_id);
	// Verify user owns the offense realm and raid is still pending
	$check = $conn->query("SELECT r.id, r.duration, r.created_date FROM raids r INNER JOIN realms rl ON rl.id = r.offense_id WHERE r.id='".$raid_id."' AND r.outcome='0' AND rl.user_id='".$user_id."'");
	if(!$check || $check->num_rows == 0) return array('error'=>'Not authorized or raid not pending');
	$raid = $check->fetch_assoc();
	// Verify raid has not yet completed
	$completion = strtotime('+'.$raid['duration'].' day', strtotime($raid['created_date']));
	if($completion <= time()) return array('error'=>'Raid has already completed');
	// Refund raid consumables to attacker inventory
	$cons = $conn->query("SELECT consumable_id FROM raids_consumables WHERE raid_id='".$raid_id."'");
	if($cons){
		while($con = $cons->fetch_assoc()){
			updateAmount($conn, $user_id, intval($con['consumable_id']), 1);
		}
	}
	// Get realm/user info for webhook before deleting
	$retreat_info_res = $conn->query("SELECT off_r.name AS off_name, off_u.username AS off_username, off_u.discord_id AS off_discord, off_u.avatar AS off_avatar, def_r.name AS def_name, def_r.theme_id AS def_theme_id, def_u.username AS def_username, def_u.discord_id AS def_discord FROM raids ra INNER JOIN realms off_r ON off_r.id = ra.offense_id INNER JOIN users off_u ON off_u.id = off_r.user_id INNER JOIN realms def_r ON def_r.id = ra.defense_id INNER JOIN users def_u ON def_u.id = def_r.user_id WHERE ra.id='".$raid_id."'");
	$ri = $retreat_info_res ? $retreat_info_res->fetch_assoc() : null;
	// Return soldiers to reserve — no gear degradation on retreat (no combat occurred)
	$conn->query("UPDATE soldiers SET location = 1 WHERE id IN (SELECT soldier_id FROM raids_soldiers WHERE raid_id = '".$raid_id."' AND side = 'offense') AND location = 3");
	$conn->query("DELETE FROM raids_soldiers WHERE raid_id='".$raid_id."'");
	$conn->query("DELETE FROM raids_consumables WHERE raid_id='".$raid_id."'");
	$conn->query("DELETE FROM raids WHERE id='".$raid_id."'");
	if($ri){
		$off_mention    = $ri['off_discord'] ? "<@".$ri['off_discord'].">" : $ri['off_username'];
		$def_mention    = $ri['def_discord'] ? "<@".$ri['def_discord'].">" : $ri['def_username'];
		$off_avatar_url = ($ri['off_discord'] && $ri['off_avatar']) ? avatar_url($ri['off_discord'], $ri['off_avatar']) : "";
		$def_image_url  = $ri['def_theme_id'] ? "https://skulliance.io/staking/images/themes/".$ri['def_theme_id'].".jpg" : "";
		$retreat_desc   = $off_mention." has called off the attack.\n\n";
		$retreat_desc  .= "🏳️ **Retreating:** ".$ri['off_username']." — ".$ri['off_name']."\n";
		$retreat_desc  .= "🛡️ **Spared:** ".$def_mention." — ".$ri['def_name']."\n";
		$retreat_desc  .= "♻️ Consumables have been refunded.";
		$author = array("name" => $ri['off_username']." · ".$ri['off_name'], "icon_url" => $off_avatar_url, "url" => "https://skulliance.io/staking/profile.php?username=".urlencode($ri['off_username']));
		discordmsg("🏳️ Raid Retreated", $retreat_desc, $def_image_url, "https://skulliance.io/staking/realms.php", "raids", $off_avatar_url, "888888", $author);
	}
	return array('success'=>true);
}

function getRaidConsumablesList($conn, $raid_id){
	$raid_id = intval($raid_id);
	$result  = $conn->query("SELECT consumable_id FROM raids_consumables WHERE raid_id='".$raid_id."'");
	$list = array();
	if($result && $result->num_rows > 0){
		while($row = $result->fetch_assoc()) $list[] = intval($row['consumable_id']);
	}
	return $list;
}

// Get consumables burned/shielded on locations during a specific raid (raid_id > 0)
function getRaidBurnedLocationConsumables($conn, $raid_id){
	$raid_id = intval($raid_id);
	$sql = "SELECT rl.location_id, rlc.consumable_id
	        FROM realms_locations_consumables rlc
	        INNER JOIN realms_locations rl ON rl.id = rlc.realm_location_id
	        WHERE rlc.raid_id='".$raid_id."'";
	$result = $conn->query($sql);
	$burned = array();
	if($result && $result->num_rows > 0){
		while($row = $result->fetch_assoc()){
			$burned[$row['location_id']][] = intval($row['consumable_id']);
		}
	}
	return $burned;
}

// Get total success rate boost from raid consumables (items 1-4, cap 10)
function getRaidSuccessRateBoost($conn, $raid_id){
	$raid_id   = intval($raid_id);
	$boost_map = array(1=>4, 2=>3, 3=>2, 4=>1);
	$result    = $conn->query("SELECT consumable_id FROM raids_consumables WHERE raid_id='".$raid_id."' AND consumable_id IN (1,2,3,4)");
	$boost = 0;
	if($result && $result->num_rows > 0){
		while($row = $result->fetch_assoc()) $boost += $boost_map[intval($row['consumable_id'])];
	}
	return min(10, $boost);
}

function getRealms($conn, $sort, $group){
	if(isset($_SESSION['userData']['user_id'])){
		$realm = getRealmInfo($conn);
		$offense_id = $realm["id"];
		$offense_faction = $realm["project_id"];
		$sql = "SELECT DISTINCT realms.id AS realm_id, realms.name AS realm_name, theme_id, project_id, projects.name AS project_name, currency, users.id AS user_id, users.username AS username, users.avatar AS avatar, users.discord_id AS discord_id, realms.active AS active 
			    FROM realms INNER JOIN users ON users.id = realms.user_id INNER JOIN projects ON projects.id = realms.project_id WHERE realms.active = '1' ORDER BY rand()";
				/* WHERE users.id != '".$_SESSION['userData']['user_id']."' AND raids.offense_id != '".$offense_id."' AND raids.outcome != '0'"; */
		$result = $conn->query($sql);
	
		$last_realm_id = 0;
		$balances_display = "";
		$output = array();
		// Pre-compute attacker fixed values (constant across all raid targets)
		$attacker_loc_boost  = getLocationSuccessRateBoost($conn, $offense_id, 'offense');
		$amounts             = getCurrentAmounts($conn);
		$inv_boost_map       = array(1=>4, 2=>3, 3=>2, 4=>1);
		$all_avail_raid_boost = 0;
		foreach($inv_boost_map as $_cid => $_pts){
			if(isset($amounts[$_cid]) && intval($amounts[$_cid]['amount']) > 0) $all_avail_raid_boost += $_pts;
		}
		$all_avail_raid_boost = min(10, $all_avail_raid_boost);
		$all_avail_ff = (isset($amounts[5]) && intval($amounts[5]['amount']) > 0);
		if ($result->num_rows > 0) {
			while($row = $result->fetch_assoc()) {
				$raw_offense = calculateRawRaidOffense($conn, $offense_id);
				$raw_defense = calculateRawRaidDefense($conn, $row['realm_id']);
				$raw_defense_offense = calculateRawRaidOffense($conn, $row['realm_id']);
				$offense = calculateRaidOffense($conn, $offense_id);
				$defense = calculateRaidDefense($conn, $row['realm_id']);
				$total = $defense + $offense;
				$percentage = (100/$total);
				$defense_threshold   = $percentage * $defense;
				$offense_threshold   = $percentage * $offense;
				$duration            = max(2, ceil($defense/$offense));
				$defender_loc_boost  = getLocationSuccessRateBoost($conn, $row['realm_id'], 'defense');
				$init_adj_win = $offense_threshold - $defender_loc_boost + $attacker_loc_boost + $all_avail_raid_boost;
				if($init_adj_win < 1)  $init_adj_win = 1;
				if($init_adj_win > 99) $init_adj_win = 99;
				$init_duration = $all_avail_ff ? max(1, (int)ceil($duration / 2)) : $duration;
				$balances = getRealmBalances($conn, $row['user_id']);
				
				$key = "";
				if($sort == "random"){
					$key = $row['realm_id'];
				}else if($sort == "weakness" || $sort == "strength"){
					$key = $raw_defense.".".$raw_defense_offense.$row['realm_id'];
				}else if($sort == "wealth"){
					$key = array_sum($balances).".".$row['realm_id'];
				}
				if($duration < 2) $duration = 2;
				$output[$key] = "";
				$output[$key] .= "<div class='raid-target-card'>";

				// Header: theme image + key info
				$output[$key] .= "<div class='rtc-header'>";
				/* theme_thumb(): a 180px copy for a 90px slot. MEASURED on the
				   live page -- these were the originals, 2048x1536 and twelve
				   megabytes of decoded bitmap each, thirteen of them on one
				   player's realms page. Falls back to the original whenever a
				   copy cannot be made. */
				$output[$key] .= "<img class='rtc-theme' src='".theme_thumb($row["theme_id"], 180)."' loading='lazy' onerror='this.src=\"/staking/icons/skull.png\"'>";
				$output[$key] .= "<div class='rtc-info'>";
				$output[$key] .= "<div class='rtc-title-row'>";
				$output[$key] .= "<span class='rtc-realm-name'>".ucfirst($row['realm_name'])."</span>";
				$output[$key] .= "<a href='/staking/profile.php?username=".urlencode($row["username"])."' class='rtc-user'>";
				/* avatar_url(): .jpg 404s on some avatars where .png is fine, and
				   .gif is the ONLY form an animated one is served in -- both were
				   wrong here. The inline onerror is gone with it: header.php's
				   listener refreshes a dead hash from Discord before falling back,
				   and an inline handler that jumps straight to the skull takes that
				   chance away. */
				if($row["avatar"] != "") $output[$key] .= "<img src='".htmlspecialchars(avatar_url($row["discord_id"], $row["avatar"]))."' class='rtc-avatar' loading='lazy'>";
				$output[$key] .= "<span>".$row["username"]."</span></a>";
				$output[$key] .= "</div>";
				if($row["currency"] != "") $output[$key] .= "<div class='rtc-faction'><img src='/staking/icons/".strtolower($row["currency"]).".png' class='rtc-faction-icon' onerror='this.src=\"/staking/icons/skull.png\"'><span>".$row["project_name"]."</span></div>";
				$output[$key] .= "<div class='rtc-stats'>";
				$output[$key] .= "<div class='rtc-stat'><span class='rtc-stat-label'>Your Offense</span><span class='rtc-stat-value'>Lv ".$offense."</span></div>";
				$output[$key] .= "<div class='rtc-stat'><span class='rtc-stat-label'>Their Defense</span><span class='rtc-stat-value'>Lv ".$defense."</span></div>";
				$output[$key] .= "<div class='rtc-stat'><span class='rtc-stat-label'>Duration</span><span class='rtc-stat-value' id='raid-duration-".$row['realm_id']."' data-base-duration='".$duration."'>".$init_duration." ".($init_duration==1?"day":"days")."</span></div>";
				$output[$key] .= "<div class='rtc-stat rtc-stat-success'><span class='rtc-stat-label'>Success</span><span class='rtc-stat-value' id='raid-success-".$row['realm_id']."' data-offense-pct='".round($offense_threshold,4)."' data-defender-boost='".$defender_loc_boost."' data-attacker-loc-boost='".$attacker_loc_boost."'>".round($init_adj_win)."%</span></div>";
				$output[$key] .= "</div></div></div>";

				// Locations grouped by category with per-category avg success boost
				$_locs = getRealmLocationsWithShields($conn, $row['realm_id']);
				if(!empty($_locs)){
					// Group by location ID — matches getLocationSuccessRateBoost logic exactly
					// defense = 3,5,7 | offense = 1(portal),2,4,6
					$_defense_ids = array(3,5,7);
					$_by_type = array();
					foreach($_locs as $_loc){
						$_cat = in_array($_loc['location_id'], $_defense_ids) ? 'defense' : 'offense';
						$_by_type[$_cat][] = $_loc;
					}
					// Render defense first, then offense
					$_garrison = getTowerGarrison($conn, $row['realm_id']);
					$_garrison_count = count($_garrison);
					$_type_order = array('defense', 'offense');
					$output[$key] .= "<div class='rtc-locations'>";
					foreach($_type_order as $_type){
						if(empty($_by_type[$_type])) continue;
						$_group = $_by_type[$_type];
						// Compute average boost for this category (rounded)
						$_total_boost = array_sum(array_column($_group, 'success_boost'));
						$_avg_boost   = ($_total_boost > 0) ? (int)ceil($_total_boost / count($_group)) : 0;
						$_cat_label   = ucfirst($_type);
						$output[$key] .= "<div class='rtc-loc-category'>";
						$output[$key] .= "<div class='rtc-loc-cat-header'>";
						$output[$key] .= "<span class='rtc-loc-cat-name ".'rtc-cat-'.$_type."'>".$_cat_label."</span>";
						if($_avg_boost > 0) $output[$key] .= "<span class='rtc-loc-cat-boost' title='Avg success chance boost across ".$_cat_label." locations'>+".$_avg_boost."% avg</span>";
						$output[$key] .= "</div>";
						$output[$key] .= "<div class='rtc-loc-pills'>";
						foreach($_group as $_loc){
							$_sc = $_loc['has_shield'] ? ' rtc-loc-shielded' : '';
							$output[$key] .= "<div class='rtc-loc-pill".$_sc."'>";
							$output[$key] .= "<img class='rtc-loc-pill-icon' src='/staking/icons/locations/".htmlspecialchars($_loc['name']).".png' onerror='this.style.display=\"none\"'>";
							$output[$key] .= "<span class='rtc-loc-level'>".$_loc['level']."</span>";
							$output[$key] .= "<span class='rtc-loc-name'>".ucfirst($_loc['name'])."</span>";
							if($_loc['has_shield']) $output[$key] .= "<span class='rtc-shield-badge' title='Shielded'>&#x1F6E1;</span>";
							$output[$key] .= "</div>";
						}
						$output[$key] .= "</div>"; // rtc-loc-pills
						// Garrison slots inline after defense pills
						if($_type === 'defense'){
							$output[$key] .= "<div class='rtc-garrison-row'>";
							if($_garrison_count > 0){
								$output[$key] .= "<div class='rtc-garrison-grid'>";
								foreach($_garrison as $_sol){
									$_img_url = getIPFS($_sol['ipfs'], $_sol['collection_id'], $_sol['project_id']);
									$output[$key] .= "<div class='rtc-garrison-slot'>";
									$output[$key] .= "<img src='".$_img_url."' loading='lazy' alt='".htmlspecialchars($_sol['nft_name'])."' onerror='this.remove()'>";
									$output[$key] .= "</div>";
								}
								$output[$key] .= "</div>";
							}else{
								$output[$key] .= "<span class='rtc-garrison-empty'>Undefended</span>";
							}
							$output[$key] .= "<span class='rtc-garrison-count'>".$_garrison_count."/10</span>";
							$output[$key] .= "</div>";
						}
						$output[$key] .= "</div>"; // rtc-loc-category
					}
					$output[$key] .= "</div>"; // rtc-locations
				}

				// Wealth
				$output[$key] .= "<div class='rtc-wealth'>";
				$output[$key] .= "<span class='rtc-total-pts'>".number_format(array_sum($balances))." pts</span>";
				$output[$key] .= "<div class='rtc-balances'>";
				foreach(array_slice($balances, 0, 7, true) as $_curr => $_bal){
					$output[$key] .= "<span class='rtc-balance-pill'>".number_format($_bal)." ".$_curr."</span>";
				}
				$output[$key] .= "</div></div>";

				// Action row
				$unset = false;
				$output[$key] .= "<div class='rtc-action'>";
				if(checkRealmRaidStatus($conn, $row["realm_id"])){
					$value = "START RAID";
					$raiding = false;
					if(in_array($offense_id, getRecentRealmsRaiding($conn, $row["realm_id"]))){
						$raiding = true;
						$value = "GET REVENGE";
					}
					if($offense_id == $row["realm_id"] || $offense_faction == $row["project_id"]){
						if(!$raiding){
							if($offense_id == $row["realm_id"]){ $value = "SELF DESTRUCT"; }
							else { $value = "FRIENDLY FIRE"; }
						}else{
							if($offense_id == $row["realm_id"]){ $value = "SELF ANNIHILATE"; }
							else { $value = "PUNISH TRAITOR"; }
						}
					}
					if(($raw_defense == 0 && $raw_offense != 0) && !$raiding){
						$output[$key] .= "<span class='rtc-status-msg'>Establishing Realm</span>";
						$unset = true;
					}else if((($offense-$defense) > 3) && !$raiding){
						$level_range = (($offense-$defense)-3);
						$output[$key] .= "<span class='rtc-status-msg'>".$level_range." ".($level_range==1?"Level":"Levels")." Out of Range</span>";
						$unset = true;
					}else if(!in_array($row['realm_id'], getRecentRaidedRealms($conn)) || $raiding){
						if(checkMaxRaids($conn, $offense_id)){
							$_saved_config = isset($_SESSION['raid_consumable_config']) && !empty($_SESSION['raid_consumable_config']) ? $_SESSION['raid_consumable_config'] : null;
							$_has_saved    = !empty($_saved_config);
							$_cb_mode      = $_has_saved ? 'saved' : 'default';
							$_cb_ids       = $_has_saved ? implode(',', array_map('intval', $_saved_config)) : '';
							$output[$key] .= "<div id='raid-con-row-".$row['realm_id']."' class='raid-con-row'>";
							$_cb_label = $_has_saved ? 'Saved Config' : 'Default Config';
							$output[$key] .= "<span id='raid-all-items-".$row['realm_id']."' class='raid-config-label' data-mode='".$_cb_mode."' data-saved-ids='".$_cb_ids."'>".$_cb_label."</span>";
							$output[$key] .= "<span class='raid-gear-icon' onclick='openRaidConsumablesModal(".$row['realm_id'].", ".$duration.")' title='Customize consumables'>&#9881;</span>";
							$output[$key] .= "</div>";
							$output[$key] .= "<input type='button' id='raid-btn-".$row['realm_id']."' class='raid-button' value='".$value."' onclick='startRaid(this, ".$row['realm_id'].", ".$duration.");'>";
						}else{
							$output[$key] .= "<span class='rtc-status-msg'>Max Raids Reached</span>";
						}
					}else{
						$output[$key] .= "<span class='rtc-status-msg'>Recovering from Raid</span>";
						$unset = true;
					}
				}else{
					$output[$key] .= "<span class='rtc-status-msg'>Raid in Progress</span>";
					$unset = true;
				}
				$output[$key] .= "</div>"; // rtc-action
				$output[$key] .= "</div>"; // raid-target-card
				if($unset && $group == "Eligible"){
					unset($output[$key]);
				}
			} // end while fetch_assoc
			if($sort == "random"){
				// Do nothing
			}else if($sort == "weakness"){
				ksort($output);
			}else if($sort == "strength"){
				ksort($output);
				$output = array_reverse($output);
			}else if($sort == "wealth"){
				ksort($output);
				$output = array_reverse($output);
			}
			
			if(!empty($output)){
				echo "<div class='raid-target-list'>";
				foreach($output AS $key => $val){
					echo $val;
				}
				echo "</div>";
			}else{
				echo "<p>There are no realms currently available for you to raid.<br><br>Please check back later as your location levels and those of your potential opponents can change as raids are completed.<br><br><img src='/staking/images/disappointed.gif'/></p>";
			}
			
		}else{
			
		}
	}
}

// Check if realm is already raiding another realm
function checkRealmRaidStatus($conn, $realm_id){
	if(isset($_SESSION['userData']['user_id'])){
		$offense_id = getRealmID($conn);
		$sql = "SELECT id FROM raids WHERE offense_id = '".$offense_id."' AND defense_id = '".$realm_id."' AND outcome ='0'";
		$result = $conn->query($sql);
	
		if ($result->num_rows > 0) {
			return false;
		}else{
			return true;
		}
	}
}

// Get recent successfully raided realms limited by current portal level
function getRecentRaidedRealms($conn){
	if(isset($_SESSION['userData']['user_id'])){
		$offense_id = getRealmID($conn);
		$portal_level = getRealmLocationLevel($conn, $offense_id, 1);
		if($portal_level == 0){
			$portal_level = 1;
		}
		$sql = "SELECT defense_id, outcome FROM raids WHERE offense_id = '".$offense_id."' AND outcome != '0' ORDER BY id DESC LIMIT ".$portal_level;
		$result = $conn->query($sql);
		
		$recent_realms = array();
		if ($result->num_rows > 0) {
			while($row = $result->fetch_assoc()) {
				// Check successful outcome
				if($row['outcome'] == 1){
					$recent_realms[$row['defense_id']] = $row['defense_id'];
				}
			}
		}
		return $recent_realms;
	}
}

// Get recent realms raiding or raided limited by current portal level.
// Drives revenge eligibility (out-of-range raids are allowed against realms
// that raided you), so "recent" must mean recent in TIME as well: without
// the 30-day window, an inactive realm's final raids sat in this list
// forever - they never raided again, the list never rotated, and their
// victims could revenge-raid them perpetually despite being far out of
// range. 30 days matches the platform's own activity standard (realms
// auto-deactivate after a month without raiding).
function getRecentRealmsRaiding($conn, $realm_id){
	$portal_level = getRealmLocationLevel($conn, $realm_id, 1);
	if($portal_level == 0){
		$portal_level = 1;
	}
	$sql = "SELECT defense_id FROM raids WHERE offense_id = '".$realm_id."' AND created_date >= DATE_SUB(NOW(), INTERVAL 30 DAY) ORDER BY id DESC LIMIT ".$portal_level;
	$result = $conn->query($sql);
	
	$recent_realms = array();
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			$recent_realms[$row['defense_id']] = $row['defense_id'];
		}
	}
	return $recent_realms;
}

// Calculate Raw Raid Defense to better sort Realm results for strength and weakness
function calculateRawRaidDefense($conn, $realm_id){
	$sql = "SELECT locations.name AS name, location_id, level FROM realms_locations INNER JOIN locations ON locations.id = realms_locations.location_id WHERE realm_id = '".$realm_id."'";
	$result = $conn->query($sql);
	
	$defense = 0;
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			if($row['location_id'] == 3){
				$defense += $row["level"];
			}
			if($row['location_id'] == 5){
				$defense += $row["level"];
			}
			if($row['location_id'] == 7){
				$defense += $row["level"];
			}
		}
	}else{

	}
	return $defense;
}

// Calculate Raw Raid Offense to identify newly established or heavily damaged realms
function calculateRawRaidOffense($conn, $realm_id){
	$sql = "SELECT locations.name AS name, location_id, level FROM realms_locations INNER JOIN locations ON locations.id = realms_locations.location_id WHERE realm_id = '".$realm_id."'";
	$result = $conn->query($sql);
	
	$offense = 0;
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			if($row['location_id'] == 2){
				$offense += $row["level"];
			}
			if($row['location_id'] == 4){
				$offense += $row["level"];
			}
			if($row['location_id'] == 6){
				$offense += $row["level"];
			}
		}
	}else{

	}
	return $offense;
}

function calculateRaidDefense($conn, $realm_id){
	$sql = "SELECT locations.name AS name, location_id, level FROM realms_locations INNER JOIN locations ON locations.id = realms_locations.location_id WHERE realm_id = '".$realm_id."'";
	$result = $conn->query($sql);

	$defense = 0;
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			if($row['location_id'] == 3){
				$defense += $row["level"];
			}
			if($row['location_id'] == 5){
				$defense += $row["level"];
			}
			if($row['location_id'] == 7){
				$defense += $row["level"];
			}
		}
		// Tower garrison as 4th input (0-10 scale)
		$tower_score = getTowerScore($conn, $realm_id);
		$defense = ceil(($defense + $tower_score) / 4);
		if($defense == 0){
			$defense = 1;
		}
	}else{

	}
	return $defense;
}

function calculateRaidOffense($conn, $realm_id){
	$sql = "SELECT locations.name AS name, location_id, level FROM realms_locations INNER JOIN locations ON locations.id = realms_locations.location_id WHERE realm_id = '".$realm_id."'";
	$result = $conn->query($sql);

	$offense = 0;
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			if($row['location_id'] == 2){
				$offense += $row["level"];
			}
			if($row['location_id'] == 4){
				$offense += $row["level"];
			}
			if($row['location_id'] == 6){
				$offense += $row["level"];
			}
		}
		// Barracks training score as 4th input (0-10 scale)
		$barracks_score = getBarracksScore($conn, $realm_id);
		$offense = ceil(($offense + $barracks_score) / 4);
		if($offense == 0){
			$offense = 1;
		}
	}else{

	}
	return $offense;
}

// Get realm balances
function getRealmBalances($conn, $user_id){
	$sql = "SELECT balance, project_id, projects.currency AS currency FROM balances INNER JOIN projects ON balances.project_id = projects.id AND user_id = '".$user_id."' ORDER BY balance DESC";
	$result = $conn->query($sql);

	$balances = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    //echo "id: " . $row["id"]. " - Discord ID: " . $row["discord_id"]. " Username: " . $row["username"]. "<br>";
        $balances[$row["currency"]] = $row["balance"];
	  }
	} else {
	  //echo "0 results";
	}
	return $balances;
}

// Get location balances
function getLocationBalances($conn, $user_id){
	$sql = "SELECT balance, project_id, projects.currency AS currency FROM balances INNER JOIN projects ON balances.project_id = projects.id AND user_id = '".$user_id."' WHERE projects.id != '15' ORDER BY balance DESC";
	$result = $conn->query($sql);

	$balances = array();
	if ($result->num_rows > 0) {
	  // output data of each row
	  while($row = $result->fetch_assoc()) {
	    $balances[$row["project_id"]] = array();
		$balances[$row["project_id"]]["currency"] = $row["currency"];
        $balances[$row["project_id"]]["balance"] = $row["balance"];
	  }
	} else {
	  //echo "0 results";
	}
	return $balances;
}

function startRaid($conn, $defense_id, $duration, $consumables = array()){
	if(isset($_SESSION['userData']['user_id'])){
		$user_id    = $_SESSION['userData']['user_id'];
		$offense_id = getRealmID($conn);
		$defense_id = intval($defense_id);
		$duration   = max(2, intval($duration));

		// Server-side eligibility - the realm list UI is not a security
		// boundary (stale pages and direct ajax calls bypass it). Mirrors
		// the listing rules: no duplicate in-progress raid; and unless
		// revenge applies (they raided us within the last 30 days, see
		// getRecentRealmsRaiding), the target must not be establishing
		// (defense 0), must be within 3 defense levels of our offense,
		// and must not have been successfully looted too recently.
		if(!checkRealmRaidStatus($conn, $defense_id)){
			return 0;
		}
		$revenge = in_array($offense_id, getRecentRealmsRaiding($conn, $defense_id));
		if(!$revenge){
			$offense     = calculateRaidOffense($conn, $offense_id);
			$defense     = calculateRaidDefense($conn, $defense_id);
			$raw_offense = calculateRawRaidOffense($conn, $offense_id);
			$raw_defense = calculateRawRaidDefense($conn, $defense_id);
			if(($raw_defense == 0 && $raw_offense != 0)
				|| (($offense - $defense) > 3)
				|| in_array($defense_id, getRecentRaidedRealms($conn))){
				return 0;
			}
		}

		// Resolve which consumable IDs to apply
		$consumable_ids = array();
		if($consumables === 'all'){
			$inventory = getCurrentAmounts($conn);
			foreach($inventory as $cid => $data){
				if($data['amount'] > 0) $consumable_ids[] = intval($cid);
			}
		} else if(is_array($consumables) && !empty($consumables)){
			foreach($consumables as $cid) $consumable_ids[] = intval($cid);
		}

		// Fast Forward (id=5): apply at inception, never stored in raids_consumables
		if(in_array(5, $consumable_ids)){
			$ff_qty = getCurrentAmount($conn, $user_id, 5);
			if($ff_qty !== "false" && $ff_qty > 0){
				$duration = max(1, (int)ceil($duration / 2));
				updateAmount($conn, $user_id, 5, -1);
			}
		}

		$sql = "INSERT INTO raids (offense_id, defense_id, duration)
		VALUES ('".$offense_id."', '".$defense_id."', '".$duration."')";

		if ($conn->query($sql) === TRUE) {
			$raid_id = $conn->insert_id;
			// Store remaining consumables (not FF) and deduct from inventory
			foreach($consumable_ids as $cid){
				if($cid == 5) continue; // FF already handled above
				$qty = getCurrentAmount($conn, $user_id, $cid);
				if($qty !== "false" && $qty > 0){
					updateAmount($conn, $user_id, $cid, -1);
					$conn->query("INSERT INTO raids_consumables (raid_id, consumable_id) VALUES ('".$raid_id."', '".$cid."')");
				}
			}
			$off_name     = getRealmName($conn);
			$off_username = !empty($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : (!empty($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : 'Unknown');
			$off_discord  = isset($_SESSION['userData']['discord_id']) ? $_SESSION['userData']['discord_id'] : '';
			$off_avatar   = isset($_SESSION['userData']['avatar'])     ? $_SESSION['userData']['avatar']     : '';
			$off_mention  = $off_discord ? "<@".$off_discord.">" : $off_username;
			/* u.id as well, so the announce can name the defender as the
			   counterparty -- see the discordmsg() below. */
			$def_info_res = $conn->query("SELECT r.name, r.theme_id, u.id AS user_id, u.username, u.discord_id FROM realms r INNER JOIN users u ON u.id = r.user_id WHERE r.id='".$defense_id."'");
			$def_info     = $def_info_res ? $def_info_res->fetch_assoc() : null;
			$def_user_id  = $def_info ? (int)$def_info['user_id'] : 0;
			$def_name     = $def_info ? $def_info['name']       : 'Unknown Realm';
			$def_username = $def_info ? $def_info['username']   : 'Unknown';
			$def_discord  = $def_info ? $def_info['discord_id'] : '';
			$def_theme_id = $def_info ? $def_info['theme_id']   : '';
			$def_mention  = $def_discord ? "<@".$def_discord.">" : $def_username;
			// Consumables used
			$con_names_res = $conn->query("SELECT id, name FROM consumables");
			$con_names = array();
			if($con_names_res) while($r = $con_names_res->fetch_assoc()) $con_names[$r['id']] = $r['name'];
			$success_boost_map = array(1 => 4, 2 => 3, 3 => 2, 4 => 1);
			$total_success_boost = 0;
			$items_used = array();
			foreach($consumable_ids as $cid){
				if(isset($success_boost_map[$cid])) $total_success_boost += $success_boost_map[$cid];
				elseif(isset($con_names[$cid])) $items_used[] = $con_names[$cid];
			}
			if($total_success_boost > 0) array_unshift($items_used, "+".$total_success_boost."% Success");
			$items_line = !empty($items_used) ? "\n🧪 **Items:** ".implode(" · ", $items_used) : "";
			// Build notification
			$dur_res = $conn->query("SELECT duration FROM raids WHERE id='".$raid_id."'");
			$dur_row = $dur_res ? $dur_res->fetch_assoc() : null;
			$display_duration = $dur_row ? $dur_row['duration'] : $duration;
			$off_avatar_url = ($off_discord && $off_avatar) ? avatar_url($off_discord, $off_avatar) : "";
			$def_image_url  = $def_theme_id ? "https://skulliance.io/staking/images/themes/".$def_theme_id.".jpg" : "";
			$raid_author = array("name" => $off_username." · ".$off_name, "icon_url" => $off_avatar_url, "url" => "https://skulliance.io/staking/profile.php?username=".urlencode($off_username));
			$raid_desc  = $off_mention." has declared war!\n\n";
			$raid_desc .= "⚔️ **Attacker:** ".$off_username." — ".$off_name."\n";
			$raid_desc .= "🛡️ **Target:** ".$def_mention." — ".$def_name."\n";
			$raid_desc .= "⏱️ **Duration:** ".$display_duration." day(s)";
			$raid_desc .= $items_line;
			/* The defender as the counterparty, so a declaration of war
			   reaches the person it was declared on -- their "involving"
			   tab is things done TO them, and this is the definition of
			   one. The attacker is the session, which is correct here:
			   they are the one who clicked. */
			discordmsg("⚔️ Raid Launched", $raid_desc, $def_image_url, "https://skulliance.io/staking/realms.php", "raids", $off_avatar_url, "FF6B35", $raid_author, null, "", null, $def_user_id);
			echo "<strong>Raid Started</strong>";
			return $raid_id;
		} else {
			echo "Error: " . $conn->error;
		}
	}
	return 0;
}

function checkMaxRaids($conn, $realm_id){
	$sql = "SELECT location_id, level FROM realms_locations INNER JOIN locations ON locations.id = realms_locations.location_id WHERE realm_id = '".$realm_id."' AND location_id = '1'";
	$result = $conn->query($sql);
	
	$max_raids = 1;
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			if($row['location_id'] == 1){
				if($row["level"] != 0){
					$max_raids = $row["level"];
				}
			}
		}
	}else{

	}
	
	$raid_count = 0;
	$sql = "SELECT COUNT(id) AS raid_count FROM raids WHERE offense_id = '".$realm_id."' AND outcome = '0'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			$raid_count = $row["raid_count"];
		}
	}else{
		
	}
	
	if($raid_count < $max_raids){
		return true;
	}else{
		return false;
	}
}

function getRaids($conn, $type, $status="pending", $history=false){
	if(isset($_SESSION['userData']['user_id'])){
		$realm_id = getRealmID($conn);
		$id1 = "";
		$id2 = "";
		$results1 = "";
		$results2 = "";
		if($type == "outgoing"){
			$id1 = "defense_id";
			$id2 = "offense_id";
			$results1 = "Your";
			$results2 = "Their";
		}else if($type == "incoming"){
			$id1 = "offense_id";
			$id2 = "defense_id";
			$results1 = "Their";
			$results2 = "Your";
		}
		if($status == "pending"){
			$outcome_operator = " = '0'";
		}else if($status == "completed"){
			$outcome_operator = " != '0'";
		}
		if(!$history){
			$limit = "LIMIT 10";
		}else{
			$limit = "";
		}
		$sql = "SELECT raids.id AS raid_id, outcome, realms.name AS realm_name, realms.theme_id AS theme_id, my_realm.theme_id AS my_theme_id, raids.duration AS duration, raids.created_date AS created_date, username, discord_id, avatar
			    FROM raids INNER JOIN realms ON realms.id = raids.".$id1." INNER JOIN users ON users.id = realms.user_id INNER JOIN realms AS my_realm ON my_realm.id = raids.".$id2." WHERE ".$id2." = '".$realm_id."' AND outcome ".$outcome_operator." ORDER BY raids.id DESC ".$limit;
		$result = $conn->query($sql);
		
		// Handle Toggle Sessions
		$arrow = "down";
		$display = "block";
		if(isset($_SESSION['userData'][$type."-".$status."-raids"])){
			if($_SESSION['userData'][$type."-".$status."-raids"] == "show"){
				$arrow = "down";
				$display = "block";
			}else if($_SESSION['userData'][$type."-".$status."-raids"] == "hide"){
				$arrow = "up";
				$display = "none";
			}
		}
		
		$final_output = "";
		if ($result->num_rows > 0) {
			// output data of each row
			/*
			 * NO DISCLOSURE ARROW. These sections had to be collapsible
			 * because a single raid was a 400px card and four sections of
			 * them buried the page. A raid is one row now, so the arrow was
			 * an extra press standing between the player and the thing they
			 * came to look at -- which was the whole point of tightening the
			 * rows. The heading carries the count instead.
			 *
			 * $arrow and the <type>-<status>-raids session flag are left
			 * alone: raids.php shares this renderer and toggleRaids() is
			 * still defined, so nothing breaks on a stale page.
			 */
			$final_output .= "<div class='rc-section-title'>"
				. "<span class='rc-section-label'>" . strtoupper($type) . " " . strtoupper($status) . "</span>"
				. "<span class='rc-section-count'>" . (int)$result->num_rows . "</span>"
				. "</div>";
			$final_output .= '<div class="content raids" id="'.$type."-".$status.'-raids-container">';
			if ($status == "completed" || $status == "pending") {
				$final_output .= "<div class='rc-anim-all-row'><button class='small-button' onclick='showAllRaidAnimations(this)'>&#9654; Play All</button></div>";
			}
			$status = "";
			$final_output .= "<div class='rc-list'>";
			$rows = array();
			while($row = $result->fetch_assoc()) {
				$date = strtotime('+'.$row["duration"].' day', strtotime($row["created_date"]));
				$remaining = $date - time();
				$days_remaining = floor(($remaining / 86400));
				$hours_remaining = floor(($remaining % 86400) / 3600);
				$minutes_remaining = floor(($remaining % 3600) / 60);
				if($date > time()){
					$time_message = "<span class='countdown' data-deadline='".$date."'>".$days_remaining."d ".$hours_remaining."h ".$minutes_remaining."m 0s</span>";
					$status = "In Progress";

					// Get raid faction realm ID
					$defense_id = getRaidRealmID($conn, $row['raid_id'], "defense");
					$offense_id = getRaidRealmID($conn, $row['raid_id'], "offense");
	
					// Calculate faction score based on locations
					$defense = calculateRaidDefense($conn, $defense_id);
					$offense = calculateRaidOffense($conn, $offense_id);
	
					// Total scores and calculate percentage
					$total = $defense + $offense;
					$percentage = (100/$total);
	
					// Calculate adjusted win chances including consumable and location boosts
					$defense_threshold  = $percentage * $defense;
					$defender_boost     = getLocationSuccessRateBoost($conn, $defense_id, 'defense');
					$attacker_loc_boost = getLocationSuccessRateBoost($conn, $offense_id, 'offense');
					$raid_boost         = getRaidSuccessRateBoost($conn, $row['raid_id']);
					$attacker_boost     = $attacker_loc_boost + $raid_boost;
					$adj_threshold      = $defense_threshold + $defender_boost - $attacker_boost;
					if($adj_threshold < 1)  $adj_threshold = 1;
					if($adj_threshold > 99) $adj_threshold = 99;
					$defense_results = "<span class='rc-pill rc-pill-neutral'>".round($adj_threshold, 2)."% Win</span>";
					$offense_results = "<span class='rc-pill rc-pill-neutral'>".round(100 - $adj_threshold, 2)."% Win</span>";
					// Build offense status tags from raid consumables
					$raid_cons = getRaidConsumablesList($conn, $row['raid_id']);
					$_boost_map = array(1=>4, 2=>3, 3=>2, 4=>1);
					$_off_s_boost = 0; $_off_tags = array();
					foreach($raid_cons as $cid){
						if(isset($_boost_map[$cid])) $_off_s_boost += $_boost_map[$cid];
						if($cid == 5) $_off_tags[] = 'Fast Forward';
						if($cid == 6) $_off_tags[] = 'Double Rewards';
						if($cid == 7) $_off_tags[] = 'Random Reward';
					}
					$_off_s_boost = min(10, $_off_s_boost);
					// FF is burned at inception and never stored in raids_consumables -- infer from duration
					$_expected_duration = max(2, (int)ceil($defense/$offense));
					if(intval($row['duration']) < $_expected_duration) array_unshift($_off_tags, 'Fast Forward');
					if($_off_s_boost > 0) array_unshift($_off_tags, '+'.$_off_s_boost.'% Success');
					foreach($_off_tags as $_t) $offense_results .= "<span class='rc-pill rc-pill-neutral'>".$_t."</span>";
					// Build defense status tags from defender's location boost
					$_def_tags = array();
					if($defender_boost > 0) $_def_tags[] = '+'.$defender_boost.'% Defense';
					foreach($_def_tags as $_t) $defense_results .= "<span class='rc-pill rc-pill-neutral'>".$_t."</span>";
					/* WHAT THE COMPACT ROW SHOWS: this player's own odds and
					   their own modifiers, not both sides'. Outgoing you are
					   the attacker, incoming you are the defender. */
					$_my_pct  = ($type == 'outgoing') ? round(100 - $adj_threshold) : round($adj_threshold);
					/* array_unique: Fast Forward can arrive twice -- once from the
					   consumables list and once from the duration inference above,
					   which exists because FF is burned at inception and normally
					   never stored. If it ever IS stored the row read
					   "Fast Forward - Fast Forward". */
					$_my_tags = array_values(array_unique(
						($type == 'outgoing') ? $_off_tags : $_def_tags));
				}else{
					$time_message = "0d 0h 0m 0s";
					$status = "Completed";
					if($row["outcome"] == 0){
						$outcome = endRaid($conn, $row['raid_id']);
					}else{
						$outcome = $row["outcome"];
					}
					$_raid_cons_comp = getRaidConsumablesList($conn, $row['raid_id']);
					$_has_dr  = in_array(6, $_raid_cons_comp);
					$_has_rr  = in_array(7, $_raid_cons_comp);
					// Offense Success
					if($outcome == 1){
						$offense_results = "<span class='rc-pill rc-pill-success'>Victory</span>";
						$offense_results .= getRaidProjectBalanceAmount($conn, $row['raid_id'], "offense");
						$_off_comp_tags = array();
						if($_has_dr) $_off_comp_tags[] = 'Double Rewards (1000 cap)';
						if($_has_rr) $_off_comp_tags[] = 'Random Reward';
						foreach($_off_comp_tags as $_t) $offense_results .= "<span class='rc-pill rc-pill-neutral'>".$_t."</span>";
						$defense_results = "<span class='rc-pill rc-pill-failure'>Defeat</span>";
						$defense_results .= getRaidProjectBalanceAmount($conn, $row['raid_id'], "defense");
						$defense_results .= getRaidLocationLevelAmount($conn, $row['raid_id'], "defense");
					}
					// Defense Success
					else if($outcome == 2){
						$offense_results = "<span class='rc-pill rc-pill-failure'>Defeat</span>";
						$offense_results .= getRaidLocationLevelAmount($conn, $row['raid_id'], "offense");
						$defense_results = "<span class='rc-pill rc-pill-success'>Victory</span>";
						$defense_results .= getRaidLocationLevelAmount($conn, $row['raid_id'], "defense");
					}
				}
				if($status == "Completed"){
					$decimal = $row["created_date"].$row["raid_id"];
				}else{
					$decimal = $days_remaining.".".(($hours_remaining<10)?"0".$hours_remaining:$hours_remaining).(($minutes_remaining<10)?"0".$minutes_remaining:$minutes_remaining).$row["raid_id"];
				}
				// Compute progress percentage
				if($status == "Completed"){
					$_rc_pct = 100;
				}else{
					$_rc_pct = 100-((($days_remaining+($hours_remaining/24)+($minutes_remaining/1440)) / $row["duration"])*100);
				}
				// Outcome badge for completed cards
				$_rc_outcome_class = '';
				$_rc_outcome_badge = '';
				if($status == "Completed"){
					if($outcome == 1){
						$_rc_outcome_class = ($type == 'outgoing') ? 'rc-victory' : 'rc-defeat';
						$_rc_outcome_badge = ($type == 'outgoing') ? 'Victory' : 'Defeat';
					}else{
						$_rc_outcome_class = ($type == 'outgoing') ? 'rc-defeat' : 'rc-victory';
						$_rc_outcome_badge = ($type == 'outgoing') ? 'Defeat' : 'Victory';
					}
				}
				$_cur_year = date('Y');
				$_date_fmt = function($ts) use ($_cur_year) {
					return date('Y', $ts) == $_cur_year ? date('M j', $ts) : date('M j, Y', $ts);
				};
				$_raid_date_label = ($status == "Completed")
					? 'Completed ' . $_date_fmt($date)
					: 'Initiated ' . $_date_fmt(strtotime($row['created_date']));
				$rows[$decimal] = "";
				$rows[$decimal] .= "<div class='rc-card' id='raid-row-".$row['raid_id']."' data-raid-id='".$row['raid_id']."'>";
				// Progress bar
				$rows[$decimal] .= "<div class='rc-progress-bar'><div class='rc-progress-fill' style='width:".$_rc_pct."%'></div></div>";
				// Realm name — full-width centered row so it sits over the column divider
				$rows[$decimal] .= "<div class='rc-card-realm'>".ucfirst($row['realm_name'])."</div>";
				$rows[$decimal] .= "<div class='rc-card-date'>".$_raid_date_label."</div>";
				// Header: theme image, user info, countdown/badge
				$rows[$decimal] .= "<div class='rc-card-header'>";
				$rows[$decimal] .= "<img class='rc-theme-img' loading='lazy' onerror='this.src=\"/staking/icons/skull.png\";' src='".theme_thumb($row["theme_id"], 180)."'>";
				$rows[$decimal] .= "<a href='/staking/profile.php?username=".urlencode($row['username'])."'  class='rc-user-row'>";
				/* See the note on the rtc-avatar above: correct extension, and the
				   inline onerror removed so the refresh gets its turn. */
				if($row["avatar"] != "") $rows[$decimal] .= "<img class='rc-avatar' loading='lazy' src='".htmlspecialchars(avatar_url($row["discord_id"], $row["avatar"]))."'>";
				$rows[$decimal] .= "<span class='rc-username'>".$row['username']."</span></a>";
				if($status == "Completed"){
					$rows[$decimal] .= "<div class='rc-outcome-badge ".$_rc_outcome_class."'>".$_rc_outcome_badge."</div>";
				}else{
					$rows[$decimal] .= "<div class='rc-countdown-block'><span class='rc-countdown-label'>Time Left</span>".$time_message."</div>";
				}
				$rows[$decimal] .= "</div>"; // rc-card-header
				// Avatars per column: session user vs opponent, assigned by raid direction
				$_sess_avatar_url = (isset($_SESSION['userData']['discord_id'], $_SESSION['userData']['avatar']) && $_SESSION['userData']['avatar'] != '')
					? avatar_url($_SESSION['userData']['discord_id'], $_SESSION['userData']['avatar'])
					: '/staking/icons/skull.png';
				$_opp_avatar_url = ($row['avatar'] != '')
					? avatar_url($row['discord_id'], $row['avatar'])
					: '/staking/icons/skull.png';
				// outgoing: col1=attacker(session), col2=defender(opponent)
				// incoming: col1=attacker(opponent), col2=defender(session)
				$_col1_avatar = ($type == 'outgoing') ? $_sess_avatar_url : $_opp_avatar_url;
				$_col2_avatar = ($type == 'outgoing') ? $_opp_avatar_url : $_sess_avatar_url;
				// outgoing: col1=my theme (attacker), col2=opponent theme (defender)
				// incoming: col1=opponent theme (attacker), col2=my theme (defender)
				$_col1_theme = ($type == 'outgoing') ? $row['my_theme_id'] : $row['theme_id'];
				$_col2_theme = ($type == 'outgoing') ? $row['theme_id'] : $row['my_theme_id'];
				/* A CSS BACKGROUND, so loading="lazy" never applied to these --
				   the only thing keeping them off the wire is the detail panel
				   being collapsed. A 480px copy, because this one is a column
				   rather than a 90px chip. */
				$_col_bg = function($tid) {
					return "background:linear-gradient(rgba(13,32,53,.78),rgba(13,32,53,.78)),url(".theme_thumb($tid, 480).") center/cover no-repeat;";
				};
				// Body: two result columns
				$_raid_logs = ($status == "Completed") ? getRaidLogsDisplay($conn, $row['raid_id']) : array('offense' => '', 'defense' => '');
				$rows[$decimal] .= "<div class='rc-card-body'>";
				$rows[$decimal] .= "<div class='rc-col' style=\"".$_col_bg($_col1_theme)."\">";
				$rows[$decimal] .= "<img class='rc-col-avatar' src='".$_col1_avatar."' loading='lazy' onerror='this.src=\"/staking/icons/skull.png\";'>";
				$rows[$decimal] .= "<span class='rc-col-label'>".$results1." Results</span>";
				$rows[$decimal] .= "<div class='rc-col-content'>".$offense_results."</div>";
				$rows[$decimal] .= $_raid_logs['offense'];
				$rows[$decimal] .= "</div>";
				$rows[$decimal] .= "<div class='rc-col' style=\"".$_col_bg($_col2_theme)."\">";
				$rows[$decimal] .= "<img class='rc-col-avatar' src='".$_col2_avatar."' loading='lazy' onerror='this.src=\"/staking/icons/skull.png\";'>";
				$rows[$decimal] .= "<span class='rc-col-label'>".$results2." Results</span>";
				$rows[$decimal] .= "<div class='rc-col-content'>".$defense_results."</div>";
				$rows[$decimal] .= $_raid_logs['defense'];
				$rows[$decimal] .= "</div>";
				$rows[$decimal] .= "</div>"; // rc-card-body
				$rows[$decimal] .= "</div>"; // rc-card

				/*
				 * THE COMPACT ROW, and the card above becomes its detail.
				 *
				 * Each card is a progress bar, a realm name, a date, a header
				 * with theme art, two full-bleed columns with their own
				 * background images and avatars, a stack of result pills and
				 * an action row -- 400px and more per raid on a phone, which
				 * is why both sections had to be collapsible to be usable at
				 * all. The list is one line per raid now and the card opens
				 * over the page; nothing is lost, and Replay still launches
				 * the battle animation straight from the row.
				 */
				$_rr_av = ($row['avatar'] != '')
					? avatar_url($row['discord_id'], $row['avatar'])
					: "/staking/icons/skull.png";
				if($status == "Completed"){
					$_rr_stat = "<span class='rr-badge ".$_rc_outcome_class."'>".$_rc_outcome_badge."</span>";
					$_rr_when = $_date_fmt($date);
					$_rr_tags = "";
				}else{
					$_rr_stat = "<span class='rr-pct'>".$_my_pct."%</span>";
					$_rr_when = $time_message;
					/* Escape each tag, then join -- escaping the joined string
					   would turn the separator entity into visible text. */
					$_rr_tags = $_my_tags
						? "<span class='rr-tags'>" . implode(' &middot; ',
							array_map(function($t){ return htmlspecialchars($t, ENT_QUOTES); }, $_my_tags))
						  . "</span>"
						: "";
				}
				if($status == "Completed"){
					$_rr_acts = "<button class='rr-btn' onclick='showRaidResultAnimation(".$row['raid_id'].")'>&#9654; Replay</button>";
				}else{
					$_rr_acts = "<button class='rr-btn' onclick='showRaidViewAnimation(".$row['raid_id'].")'>&#9654; Replay</button>";
					if($type == 'outgoing' && $date > time()){
						$_rr_acts .= "<button class='rr-btn quiet' onclick='retreatRaid(".$row['raid_id'].")'>Retreat</button>";
					}
				}
				$_compact  = "<div class='rr' data-raid-id='".$row['raid_id']."'>";
				$_compact .= "<div class='rr-bar'><i style='width:".$_rc_pct."%'></i></div>";
				$_compact .= "<button type='button' class='rr-main' onclick='openRaidDetail(".$row['raid_id'].")'"
				          . " title='See the full result for this raid'>";
				$_compact .= "<img class='rr-av' loading='lazy' src='".$_rr_av."' alt=''"
				          . " onerror='this.src=\"/staking/icons/skull.png\";'>";
				$_compact .= "<span class='rr-who'><b>".ucfirst($row['realm_name'])."</b>"
				          . "<i>".htmlspecialchars($row['username'], ENT_QUOTES)."</i></span>";
				$_compact .= "<span class='rr-meta'>".$_rr_stat."<span class='rr-when'>".$_rr_when."</span></span>";
				$_compact .= "</button>";
				if($_rr_tags !== "") $_compact .= $_rr_tags;
				$_compact .= "<span class='rr-acts'>".$_rr_acts."</span>";
				$_compact .= "</div>";
				/* The rich card, kept exactly as it was, parked for the modal.
				   hidden means its theme art and avatars -- all loading=lazy --
				   are never fetched until something opens it. */
				$rows[$decimal] = $_compact
					. "<div class='rc-detail' id='raid-detail-".$row['raid_id']."' hidden>"
					. $rows[$decimal] . "</div>";
			}
			ksort($rows);
			if(strtolower($status) == "completed"){
				$rows = array_reverse($rows);
			}
			/*
			 * A CAP, NOT A COLLAPSE. Ten pending raids is 790px and the
			 * history page has no LIMIT at all, so a long list still needs
			 * a lid -- but the first few are visible without pressing
			 * anything, which a collapsed section never was. Same shape as
			 * the missions field list.
			 */
			$_rr_i = 0; $_rr_cap = 5; $_rr_total = count($rows);
			foreach($rows AS $duration => $output){
				$_rr_i++;
				if($_rr_i > $_rr_cap){
					$output = str_replace("<div class='rr'", "<div class='rr rr-more' hidden", $output);
				}
				$final_output .= $output;
			}
			$final_output .= "</div>"; // rc-list
			if($_rr_total > $_rr_cap){
				$final_output .= "<div class='rr-showall'><button type='button' class='rr-btn'"
					. " onclick='showAllRaidRows(this)'>Show all " . $_rr_total . "</button></div>";
			}
			/*
			 * NO HISTORY LINK. It was built for one player who asked for it
			 * and is no longer active, and it sat under every completed
			 * list on the page pointing at raids.php -- which is the SAME
			 * renderer with the LIMIT 10 lifted, so the only thing it adds
			 * over "Show all" is rows 11 and beyond.
			 *
			 * raids.php and the $history flag stay. The page is still
			 * reachable by URL and is still listed in dhcfighters-config.php,
			 * and deleting a page is a separate decision from removing a
			 * link to it -- the same call made when the raid stats panel
			 * went and getTotalRaids() stayed.
			 */
			$final_output .= "</div>";
			return $final_output;
		} else {
		  //echo "0 results";
	    }
	}
}

function getTotalRaids($conn){
	$month_sql = "SELECT (SELECT COUNT(success_raids.id) FROM raids AS success_raids INNER JOIN realms AS success_realms ON success_realms.id = success_raids.offense_id INNER JOIN users AS success_users ON success_users.id = success_realms.user_id 
				  WHERE success_raids.outcome = '1' AND success_users.id = users.id AND DATE(success_raids.created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')) AS success, 
	             (SELECT COUNT(failed_raids.id) FROM raids AS failed_raids INNER JOIN realms AS  failed_realms ON failed_realms.id = failed_raids.offense_id INNER JOIN users AS failed_users ON failed_users.id = failed_realms.user_id 
				  WHERE failed_raids.outcome = '2' AND failed_users.id = users.id AND DATE(failed_raids.created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')) AS failure, 
				 (SELECT COUNT(progress_raids.id) FROM raids AS progress_raids INNER JOIN realms AS  progress_realms ON progress_realms.id = progress_raids.offense_id INNER JOIN users AS progress_users ON progress_users.id = progress_realms.user_id 
				  WHERE progress_raids.outcome = '0' AND progress_users.id = users.id AND DATE(progress_raids.created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')) AS progress, 
        	  COUNT(raids.id) AS total, SUM(raids.duration) AS total_duration, users.id AS user_id 
		    	  FROM users INNER JOIN realms ON users.id = realms.user_id INNER JOIN raids ON raids.offense_id = realms.id WHERE users.id = '".$_SESSION['userData']['user_id']."' AND DATE(raids.created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')";
	$month_result = $conn->query($month_sql);

	$arrow = "down";
	$display = "block";
	if(isset($_SESSION['userData']['total_raids'])){
		if($_SESSION['userData']['total_raids'] == "show"){
			$arrow = "down";
			$display = "block";
		}else if($_SESSION['userData']['total_raids'] == "hide"){
			$arrow = "up";
			$display = "none";
		}
	}

	echo "<div class='rc-section-title' onclick='toggleTotalRaids(this.querySelector(\".raid-arrow-icon\"))'>"
	   . "<img class='raid-arrow-icon' id='".$arrow."' src='icons/".$arrow.".png'>"
	   . "<span class='rc-section-label'>RAID STATS</span>"
	   . "</div>";
	echo '<a name="total-missions" id="total-missions"></a>';
	echo '<div class="content" id="total-missions-container" style="display:'.$display.'">';

	// --- This Month card ---
	$m_score = 0; $m_total = 0; $m_progress = 0; $m_success = 0; $m_failure = 0; $m_duration = 0;
	if ($month_result->num_rows > 0) {
		$month_row = $month_result->fetch_assoc();
		$m_total    = intval($month_row["total"]);
		$m_progress = intval($month_row["progress"]);
		$m_success  = intval($month_row["success"]);
		$m_failure  = intval($month_row["failure"]);
		$m_duration = intval($month_row["total_duration"]);
		$m_score    = calculateScore($m_duration, $m_success, $m_failure, $m_progress);
	}
	$m_completed = $m_total - $m_progress;
	$m_spct = ($m_completed > 0) ? round($m_success / $m_completed * 100, 1) : 0;
	$m_fpct = ($m_completed > 0) ? round($m_failure / $m_completed * 100, 1) : 0;

	echo "<div class='rs-grid'>";
	echo "<div class='rs-card'>";
	echo "<div class='rs-card-period'><img class='missions-icon' src='icons/calendar.png'/> ".date('F')."</div>";
	echo "<div class='rs-score-label'>Score</div>";
	echo "<div class='rs-score'>".number_format($m_score)."</div>";
	echo "<div class='rs-stat-row'>";
	echo "<div class='rs-stat'><div class='rs-stat-value'>".number_format($m_total)."</div><div class='rs-stat-label'>Total Raids</div></div>";
	echo "<div class='rs-stat'><div class='rs-stat-value'>".$m_progress."</div><div class='rs-stat-label'>In Progress</div></div>";
	echo "<div class='rs-stat rs-success'><div class='rs-stat-value'>".number_format($m_success)." <span class='rs-pct'>".$m_spct."%</span></div><div class='rs-stat-label'>Success</div></div>";
	echo "<div class='rs-stat rs-failure'><div class='rs-stat-value'>".number_format($m_failure)." <span class='rs-pct'>".$m_fpct."%</span></div><div class='rs-stat-label'>Failure</div></div>";
	echo "</div>"; // rs-stat-row
	echo "<div class='rs-lb-link'><form action='leaderboards.php' method='post'><input type='hidden' name='filterby' value='monthly-raids'/><input type='submit' class='small-button' value='".date("F")." Leaderboard'/></form></div>";
	echo "</div>"; // rs-card

	// --- All Time card ---
	$sql = "SELECT (SELECT COUNT(success_raids.id) FROM raids AS success_raids INNER JOIN realms AS success_realms ON success_realms.id = success_raids.offense_id INNER JOIN users AS success_users ON success_users.id = success_realms.user_id WHERE success_raids.outcome = '1' AND success_users.id = users.id) AS success, 
               (SELECT COUNT(failed_raids.id) FROM raids AS failed_raids INNER JOIN realms AS failed_realms ON failed_realms.id = failed_raids.offense_id INNER JOIN users AS failed_users ON failed_users.id = failed_realms.user_id  WHERE failed_raids.outcome = '2' AND failed_users.id = users.id) AS failure, 
     		   (SELECT COUNT(progress_raids.id) FROM raids AS progress_raids INNER JOIN realms AS progress_realms ON progress_realms.id = progress_raids.offense_id INNER JOIN users AS progress_users ON progress_users.id = progress_realms.user_id  WHERE progress_raids.outcome = '0' AND progress_users.id = users.id) AS progress, 
		        COUNT(raids.id) AS total, SUM(raids.duration) AS total_duration, users.id AS user_id 
			    FROM users INNER JOIN realms ON users.id = realms.user_id INNER JOIN raids ON raids.offense_id = realms.id WHERE users.id = '".$_SESSION['userData']['user_id']."'";
	$result = $conn->query($sql);
	if ($result->num_rows > 0) {
		$row = $result->fetch_assoc();
		$a_total    = intval($row["total"]);
		$a_progress = intval($row["progress"]);
		$a_success  = intval($row["success"]);
		$a_failure  = intval($row["failure"]);
		$a_duration = intval($row["total_duration"]);
		$a_score    = calculateScore($a_duration, $a_success, $a_failure, $a_progress);
		$a_completed = $a_total - $a_progress;
		$a_spct = ($a_completed > 0) ? round($a_success / $a_completed * 100, 1) : 0;
		$a_fpct = ($a_completed > 0) ? round($a_failure / $a_completed * 100, 1) : 0;
		echo "<div class='rs-card'>";
		echo "<div class='rs-card-period'><img class='missions-icon' src='icons/infinity.png'/> All Time</div>";
		echo "<div class='rs-score-label'>Score</div>";
		echo "<div class='rs-score'>".number_format($a_score)."</div>";
		echo "<div class='rs-stat-row'>";
		echo "<div class='rs-stat'><div class='rs-stat-value'>".number_format($a_total)."</div><div class='rs-stat-label'>Total Raids</div></div>";
		echo "<div class='rs-stat'><div class='rs-stat-value'>".$a_progress."</div><div class='rs-stat-label'>In Progress</div></div>";
		echo "<div class='rs-stat rs-success'><div class='rs-stat-value'>".number_format($a_success)." <span class='rs-pct'>".$a_spct."%</span></div><div class='rs-stat-label'>Success</div></div>";
		echo "<div class='rs-stat rs-failure'><div class='rs-stat-value'>".number_format($a_failure)." <span class='rs-pct'>".$a_fpct."%</span></div><div class='rs-stat-label'>Failure</div></div>";
		echo "</div>"; // rs-stat-row
		echo "<div class='rs-lb-link'><form action='leaderboards.php' method='post'><input type='hidden' name='filterby' value='raids'/><input type='submit' class='small-button' value='All Time Leaderboard'/></form></div>";
		echo "</div>"; // rs-card
	}
	echo "</div>"; // rs-grid
	echo "</div>"; // total-missions-container
}



function getTotalFactionRaids($conn){
	$realm_id = getRealmID($conn);
	$project_id = getRealmFaction($conn, $realm_id);

    $month_sql = "SELECT 
    realms.project_id AS project_id, 
    projects.name AS project_name, 
    projects.currency AS currency, 
    SUM(CASE WHEN raids.outcome = '1' THEN 1 ELSE 0 END) AS success,
    SUM(CASE WHEN raids.outcome = '2' THEN 1 ELSE 0 END) AS failure,
    SUM(CASE WHEN raids.outcome = '0' THEN 1 ELSE 0 END) AS progress,
    COUNT(raids.id) AS total,
    SUM(raids.duration) AS total_duration
	FROM 
    users 
    INNER JOIN realms ON users.id = realms.user_id 
    INNER JOIN projects ON projects.id = realms.project_id 
    INNER JOIN raids ON raids.offense_id = realms.id 
	WHERE 
	DATE(raids.created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')  
	AND 
	realms.project_id = '".$project_id."'  
	GROUP BY realms.project_id 
	ORDER BY total DESC;";

	$month_result = $conn->query($month_sql);

	$arrow = "down";
	$display = "block";
	if(isset($_SESSION['userData']['total_factions'])){
		if($_SESSION['userData']['total_factions'] == "show"){
			$arrow = "down";
			$display = "block";
		}else if($_SESSION['userData']['total_factions'] == "hide"){
			$arrow = "up";
			$display = "none";
		}
	}

	$project = getProjectInfo($conn, $project_id);
	echo "<div class='rc-section-title' onclick='toggleTotalFactions(this.querySelector(\".raid-arrow-icon\"))'>"
	   . "<img class='raid-arrow-icon' id='".$arrow."' src='icons/".$arrow.".png'>"
	   . "<span class='rc-section-label'>FACTION STATS</span>"
	   . "</div>";
	echo '<a name="total-factions" id="total-factions"></a>';
	echo '<div class="content" id="total-factions-container" style="display:'.$display.'">';
	echo "<div class='rs-faction-header'>"
	   . "<img class='rs-faction-icon' src='icons/".strtolower($project['currency']).".png' onerror=\"this.src='icons/skull.png'\">"
	   . "<span>".$project["name"]."</span>"
	   . "</div>";

	// --- This Month card ---
	$m_score = 0; $m_total = 0; $m_progress = 0; $m_success = 0; $m_failure = 0; $m_duration = 0;
	if ($month_result->num_rows > 0) {
		$month_row = $month_result->fetch_assoc();
		$m_total    = intval($month_row["total"]);
		$m_progress = intval($month_row["progress"]);
		$m_success  = intval($month_row["success"]);
		$m_failure  = intval($month_row["failure"]);
		$m_duration = intval($month_row["total_duration"]);
		$m_score    = calculateScore($m_duration, $m_success, $m_failure, $m_progress);
	}
	$m_completed = $m_total - $m_progress;
	$m_spct = ($m_completed > 0) ? round($m_success / $m_completed * 100, 1) : 0;
	$m_fpct = ($m_completed > 0) ? round($m_failure / $m_completed * 100, 1) : 0;

	echo "<div class='rs-grid'>";
	echo "<div class='rs-card'>";
	echo "<div class='rs-card-period'><img class='missions-icon' src='icons/calendar.png'/> ".date('F')."</div>";
	echo "<div class='rs-score-label'>Score</div>";
	echo "<div class='rs-score'>".number_format($m_score)."</div>";
	echo "<div class='rs-stat-row'>";
	echo "<div class='rs-stat'><div class='rs-stat-value'>".number_format($m_total)."</div><div class='rs-stat-label'>Total Raids</div></div>";
	echo "<div class='rs-stat'><div class='rs-stat-value'>".$m_progress."</div><div class='rs-stat-label'>In Progress</div></div>";
	echo "<div class='rs-stat rs-success'><div class='rs-stat-value'>".number_format($m_success)." <span class='rs-pct'>".$m_spct."%</span></div><div class='rs-stat-label'>Success</div></div>";
	echo "<div class='rs-stat rs-failure'><div class='rs-stat-value'>".number_format($m_failure)." <span class='rs-pct'>".$m_fpct."%</span></div><div class='rs-stat-label'>Failure</div></div>";
	echo "</div>"; // rs-stat-row
	echo "<div class='rs-lb-link'><form action='leaderboards.php' method='post'><input type='hidden' name='filterby' value='monthly-factions'/><input type='submit' class='small-button' value='".date("F")." Leaderboard'/></form></div>";
	echo "</div>"; // rs-card

	// --- All Time card ---
	$sql = "SELECT 
    realms.project_id AS project_id, 
    projects.name AS project_name, 
    projects.currency AS currency, 
    SUM(CASE WHEN raids.outcome = '1' THEN 1 ELSE 0 END) AS success,
    SUM(CASE WHEN raids.outcome = '2' THEN 1 ELSE 0 END) AS failure,
    SUM(CASE WHEN raids.outcome = '0' THEN 1 ELSE 0 END) AS progress,
    COUNT(raids.id) AS total,
    SUM(raids.duration) AS total_duration
	FROM 
    users 
    INNER JOIN realms ON users.id = realms.user_id 
    INNER JOIN projects ON projects.id = realms.project_id 
    INNER JOIN raids ON raids.offense_id = realms.id 
	WHERE 
	realms.project_id = '".$project_id."' 
	GROUP BY realms.project_id 
	ORDER BY total DESC;";

	$result = $conn->query($sql);
	if ($result->num_rows > 0) {
		$row = $result->fetch_assoc();
		$a_total    = intval($row["total"]);
		$a_progress = intval($row["progress"]);
		$a_success  = intval($row["success"]);
		$a_failure  = intval($row["failure"]);
		$a_duration = intval($row["total_duration"]);
		$a_score    = calculateScore($a_duration, $a_success, $a_failure, $a_progress);
		$a_completed = $a_total - $a_progress;
		$a_spct = ($a_completed > 0) ? round($a_success / $a_completed * 100, 1) : 0;
		$a_fpct = ($a_completed > 0) ? round($a_failure / $a_completed * 100, 1) : 0;
		echo "<div class='rs-card'>";
		echo "<div class='rs-card-period'><img class='missions-icon' src='icons/infinity.png'/> All Time</div>";
		echo "<div class='rs-score-label'>Score</div>";
		echo "<div class='rs-score'>".number_format($a_score)."</div>";
		echo "<div class='rs-stat-row'>";
		echo "<div class='rs-stat'><div class='rs-stat-value'>".number_format($a_total)."</div><div class='rs-stat-label'>Total Raids</div></div>";
		echo "<div class='rs-stat'><div class='rs-stat-value'>".$a_progress."</div><div class='rs-stat-label'>In Progress</div></div>";
		echo "<div class='rs-stat rs-success'><div class='rs-stat-value'>".number_format($a_success)." <span class='rs-pct'>".$a_spct."%</span></div><div class='rs-stat-label'>Success</div></div>";
		echo "<div class='rs-stat rs-failure'><div class='rs-stat-value'>".number_format($a_failure)." <span class='rs-pct'>".$a_fpct."%</span></div><div class='rs-stat-label'>Failure</div></div>";
		echo "</div>"; // rs-stat-row
		echo "<div class='rs-lb-link'><form action='leaderboards.php' method='post'><input type='hidden' name='filterby' value='factions'/><input type='submit' class='small-button' value='All Time Leaderboard'/></form></div>";
		echo "</div>"; // rs-card
	}
	echo "</div>"; // rs-grid
	echo "</div>"; // total-factions-container
}


function getRaidRealmID($conn, $raid_id, $faction){
	$sql = "SELECT ".$faction."_id FROM raids WHERE id = '".$raid_id."'";
	$result = $conn->query($sql);

	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			return $row[$faction."_id"];
		}
	}else{
		
	}
}

function getRaidLocationLevelAmount($conn, $raid_id, $faction){
	$sql = "SELECT amount, raids_locations.type AS type, locations.name AS location_name FROM raids_locations INNER JOIN locations ON locations.id = raids_locations.location_id WHERE raid_id = '".$raid_id."' AND faction = '".$faction."'";
	$result = $conn->query($sql);

	$location_results = "";
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			$sign        = ($row["type"] == "debit") ? "-" : "+";
			$color_class = ($row["type"] == "debit") ? "rc-pill rc-pill-loss" : "rc-pill rc-pill-gain";
			$location_results .= "<span class='".$color_class."'>".$sign.$row["amount"]." ".ucfirst($row["location_name"])."</span>";
		}
	}
	return $location_results;
}

function getRaidProjectBalanceAmount($conn, $raid_id, $faction){
	$sql = "SELECT amount, projects.currency AS project_currency FROM raids_projects INNER JOIN projects ON projects.id = raids_projects.project_id WHERE raid_id = '".$raid_id."'";
	$result = $conn->query($sql);

	$project_results = "";
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			$sign        = ($faction == "defense") ? "-" : "+";
			$color_class = ($faction == "defense") ? "rc-pill rc-pill-loss" : "rc-pill rc-pill-gain";
			$project_results .= "<span class='".$color_class."'>".$sign.number_format($row["amount"])." ".($row["project_currency"])."</span>";
		}
	}
	return $project_results;
}

function endRaid($conn, $raid_id){
	// Get raid faction realm IDs
	$defense_id = getRaidRealmID($conn, $raid_id, "defense");
	$offense_id = getRaidRealmID($conn, $raid_id, "offense");
	
	// Calculate faction score based on locations
	$defense = calculateRaidDefense($conn, $defense_id);
	$offense = calculateRaidOffense($conn, $offense_id);
	
	// Total scores and calculate percentage
	$total = $defense + $offense;
	$percentage = (100/$total);
	
	// Calculate thresholds for random number generation
	$defense_threshold = $percentage * $defense;
	$offense_threshold = $percentage * $offense;
	
	// Apply consumable success rate boosts
	$defender_boost     = getLocationSuccessRateBoost($conn, $defense_id, 'defense');
	$attacker_loc_boost = getLocationSuccessRateBoost($conn, $offense_id, 'offense');
	$raid_boost         = getRaidSuccessRateBoost($conn, $raid_id);
	$attacker_boost     = $attacker_loc_boost + $raid_boost; // 0-20
	
	// Adjusted threshold: defender boost raises it (harder for attacker), attacker boost lowers it
	$adjusted_threshold = $defense_threshold + $defender_boost - $attacker_boost;
	if($adjusted_threshold < 1)  $adjusted_threshold = 1;
	if($adjusted_threshold > 99) $adjusted_threshold = 99;
	
	// Failure = 2, Success = 1
	$outcome = rand(1, 100);
	
	// Determine faction winner based on adjusted threshold
	$winner = "";
	if($outcome < $adjusted_threshold){
		$winner = "defense";
	}else{
		$winner = "offense";
	}
	
	// Determine outcome based on winner
	if($winner == "offense"){
		$outcome = 1;
	}else if($winner == "defense"){
		$outcome = 2;
	}
	
	$sql = "UPDATE raids SET outcome = '".$outcome."' WHERE id='".$raid_id."'";
	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
	
	// Raid consumables for this raid
	$raid_consumables    = getRaidConsumablesList($conn, $raid_id);
	$raid_double_rewards = in_array(6, $raid_consumables);
	$raid_random_reward  = in_array(7, $raid_consumables);
	
	// Based on outcome, determine location leveling and project rewards
	if($outcome == 1){
		// If Defense Offense is above level 10, damage a random offense location to maintain gamification balance
		$defense_offense = calculateRaidOffense($conn, $defense_id);
		if($defense_offense > 10){
			$dmg_loc = selectRandomLocationID($conn, "offense");
		}else{
			$dmg_loc = selectRandomLocationID($conn, "defense");
		}
		// Check for Double Rewards shield on the damaged location (defense realm)
		$hit1_shielded = hasDoubleRewardsShield($conn, $defense_id, $dmg_loc);
		if($hit1_shielded){
			// Shield absorbs the hit — consume DR only, all other consumables survive
			removeLocationConsumable($conn, $defense_id, $dmg_loc, 6, $raid_id);
		}else{
			// Real damage: level down and burn all consumables on that location
			alterRealmLocationLevel($conn, $raid_id, "defense", $dmg_loc, 1, "debit");
			burnLocationConsumables($conn, $defense_id, $dmg_loc, $raid_id);
		}
		// Double Rewards: second hit
		if($raid_double_rewards){
			if($hit1_shielded){
				// Shield was stripped — hit the same location now unshielded
				$dmg_loc2 = $dmg_loc;
			}else{
				// First location already damaged — pick a different defense location
				// If hit 1 targeted an offense location (high-offense balance case), no exclusion needed
				$exclude = in_array($dmg_loc, array(3,5,7)) ? $dmg_loc : null;
				$dmg_loc2 = selectRandomLocationIDExcluding("defense", $exclude);
			}
			if(hasDoubleRewardsShield($conn, $defense_id, $dmg_loc2)){
				removeLocationConsumable($conn, $defense_id, $dmg_loc2, 6, $raid_id);
			}else{
				alterRealmLocationLevel($conn, $raid_id, "defense", $dmg_loc2, 1, "debit");
				burnLocationConsumables($conn, $defense_id, $dmg_loc2, $raid_id);
			}
		}
		// Reward random points to offense from defense
		$project = selectRandomProjectID($conn, $defense_id);
		$project_balance = 0;
		foreach($project AS $id => $balance){
			$project_balance = $balance;
			$project_id = $id;
		}
		$difference = abs($offense-$defense);
		if($difference == 0){
			$difference = 1;
		}
		// Divide balance by 100 and multiply by absolute value of difference
		$amount = round(($balance/100)*$difference);
		// Cap at base 500, then double if Double Rewards is active
		if($amount > 500) $amount = 500;
		if($raid_double_rewards) $amount = $amount * 2;
		// Random Reward: compare before assigning — replace with random project if it pays more
		if($raid_random_reward){
			$rr_project = selectRandomProjectID($conn, $defense_id);
			foreach($rr_project AS $rr_proj_id => $rr_bal){}
			$rr_amount = round(($rr_bal/100)*$difference);
			if($rr_amount > 500) $rr_amount = 500;
			if($raid_double_rewards) $rr_amount = $rr_amount * 2;
			if($rr_amount > $amount){
				$project_id = $rr_proj_id;
				$amount     = $rr_amount;
			}
		}
		assignRealmProjectRewards($conn, $raid_id, $project_id, $amount);
		// Location Random Reward: if offense has all offense/portal locations stocked with RR, credit a random location
		if(hasRandomReward($conn, $offense_id, 'offense')){
			$rr_loc = selectRandomLocationIDAny();
			alterRealmLocationLevel($conn, $raid_id, "offense", $rr_loc, 1, "credit");
			consumeRandomRewards($conn, $offense_id, 'offense', $raid_id);
		}
	}else if($outcome == 2){
		// Damage to random offense location for offense
		$offense_loc = selectRandomLocationID($conn, "offense");
		if(hasDoubleRewardsShield($conn, $offense_id, $offense_loc)){
			removeLocationConsumable($conn, $offense_id, $offense_loc, 6, $raid_id);
		}else{
			alterRealmLocationLevel($conn, $raid_id, "offense", $offense_loc, 1, "debit");
			burnLocationConsumables($conn, $offense_id, $offense_loc, $raid_id);
		}
		// Improve same offense location for defense
		alterRealmLocationLevel($conn, $raid_id, "defense", $offense_loc, 1, "credit");
		// 1 in 3 chance of damage to offense portal
		if(rand(1, 3) == 2){
			$portal_id = 1;
			if(hasDoubleRewardsShield($conn, $offense_id, $portal_id)){
				removeLocationConsumable($conn, $offense_id, $portal_id, 6, $raid_id);
			}else{
				alterRealmLocationLevel($conn, $raid_id, "offense", $portal_id, 1, "debit");
				burnLocationConsumables($conn, $offense_id, $portal_id, $raid_id);
			}
		}
		// Location Random Reward: if defense has all defense locations stocked with RR, credit a random location
		if(hasRandomReward($conn, $defense_id, 'defense')){
			$rr_loc = selectRandomLocationIDAny();
			alterRealmLocationLevel($conn, $raid_id, "defense", $rr_loc, 1, "credit");
			consumeRandomRewards($conn, $defense_id, 'defense', $raid_id);
		}
	}
	$off_info_res = $conn->query("SELECT r.name, r.theme_id, u.id AS user_id, u.username, u.discord_id, u.avatar FROM realms r INNER JOIN users u ON u.id = r.user_id WHERE r.id='".$offense_id."'");
	$off_info     = $off_info_res ? $off_info_res->fetch_assoc() : null;
	$off_user_id  = $off_info ? intval($off_info['user_id']) : 0;
	$off_name     = $off_info ? $off_info['name']       : 'Unknown Realm';
	$off_username = $off_info ? $off_info['username']   : 'Unknown';
	$off_discord  = $off_info ? $off_info['discord_id'] : '';
	$off_avatar   = $off_info ? $off_info['avatar']     : '';
	$off_theme_id = $off_info ? $off_info['theme_id']   : '';
	$def_info_res = $conn->query("SELECT r.name, r.theme_id, u.id AS user_id, u.username, u.discord_id, u.avatar FROM realms r INNER JOIN users u ON u.id = r.user_id WHERE r.id='".$defense_id."'");
	$def_info     = $def_info_res ? $def_info_res->fetch_assoc() : null;
	$def_user_id  = $def_info ? intval($def_info['user_id']) : 0;
	$def_name     = $def_info ? $def_info['name']       : 'Unknown Realm';
	$def_username = $def_info ? $def_info['username']   : 'Unknown';
	$def_discord  = $def_info ? $def_info['discord_id'] : '';
	$def_avatar   = $def_info ? $def_info['avatar']     : '';
	$def_theme_id = $def_info ? $def_info['theme_id']   : '';
	$off_mention  = $off_discord ? "<@".$off_discord.">" : $off_username;
	$def_mention  = $def_discord ? "<@".$def_discord.">" : $def_username;
	$off_avatar_url = ($off_discord && $off_avatar) ? avatar_url($off_discord, $off_avatar) : "";
	$def_avatar_url = ($def_discord && $def_avatar) ? avatar_url($def_discord, $def_avatar) : "";
	$off_image_url  = $off_theme_id ? "https://skulliance.io/staking/images/themes/".$off_theme_id.".jpg" : "";
	$def_image_url  = $def_theme_id ? "https://skulliance.io/staking/images/themes/".$def_theme_id.".jpg" : "";
	// Consumables used in this raid
	$con_used_res = $conn->query("SELECT rc.consumable_id, c.name FROM raids_consumables rc INNER JOIN consumables c ON c.id = rc.consumable_id WHERE rc.raid_id='".$raid_id."'");
	$success_boost_map = array(1 => 4, 2 => 3, 3 => 2, 4 => 1);
	$total_success_boost = 0;
	$con_used = array();
	if($con_used_res) while($r = $con_used_res->fetch_assoc()){
		if(isset($success_boost_map[$r['consumable_id']])) $total_success_boost += $success_boost_map[$r['consumable_id']];
		else $con_used[] = $r['name'];
	}
	if($total_success_boost > 0) array_unshift($con_used, "+".$total_success_boost."% Success");
	$items_line = !empty($con_used) ? "\n🧪 **Items used:** ".implode(" · ", $con_used) : "";
	if($outcome == 1){
		$loot_res = $conn->query("SELECT rp.amount, p.currency FROM raids_projects rp INNER JOIN projects p ON p.id = rp.project_id WHERE rp.raid_id='".$raid_id."' ORDER BY rp.id DESC LIMIT 1");
		$loot_row = $loot_res ? $loot_res->fetch_assoc() : null;
		$loot_line = $loot_row ? "\n💰 **Looted:** ".number_format($loot_row['amount'])." ".$loot_row['currency'] : "";
		$double_dmg_line = $raid_double_rewards ? "\n💥 **Double Damage** — 2 defense locations targeted" : "";
		$raid_desc  = "The battle is over — the attacker prevails!\n\n";
		$raid_desc .= "⚔️ **Attacker:** ".$off_mention." — ".$off_name."\n";
		$raid_desc .= "🛡️ **Defender:** ".$def_mention." — ".$def_name;
		$raid_desc .= $loot_line.$double_dmg_line.$items_line;
		$author = array("name" => $off_username." · ".$off_name, "icon_url" => $off_avatar_url, "url" => "https://skulliance.io/staking/profile.php?username=".urlencode($off_username));
		/*
		 * THE ATTACKER DID THIS, NOT WHOEVER OPENED THE PAGE.
		 *
		 * endRaid() resolves lazily, from getRaids(), on whichever of the
		 * two sides opens their raids list first -- so with no actor passed
		 * activity_actor() reads THAT player's session and files the result
		 * under them. A raid you won, resolved because the loser looked
		 * first, is recorded as a thing the LOSER did and never appears in
		 * your day at all. The daily digest counts rows where user_id is
		 * you, which is why a busy player can open it and read "I did 1
		 * thing".
		 *
		 * The winner is the actor and the other side is the counterparty,
		 * which also puts it in their "involving" tab -- things done to me,
		 * which is exactly what a raid resolved while you were away is.
		 */
		discordmsg("💀 Attacker Victory", $raid_desc, $def_image_url, "https://skulliance.io/staking/realms.php", "raids", $off_avatar_url, "00C8A0", $author, null, "", $off_user_id, $def_user_id);
	} else {
		$raid_desc  = "The battle is over — the defender holds their ground!\n\n";
		$raid_desc .= "⚔️ **Attacker:** ".$off_mention." — ".$off_name."\n";
		$raid_desc .= "🛡️ **Defender:** ".$def_mention." — ".$def_name."\n";
		$raid_desc .= "🏹 The attacker's forces were repelled and took damage.";
		$raid_desc .= $items_line;
		$author = array("name" => $def_username." · ".$def_name, "icon_url" => $def_avatar_url, "url" => "https://skulliance.io/staking/profile.php?username=".urlencode($def_username));
		/* THE DEFENDER held, so the defender is the actor and the attacker
		   is the counterparty -- the reverse of the branch above, and the
		   order is what decides whose "things I did" tab it lands in. */
		discordmsg("🛡️ Defense Holds", $raid_desc, $def_image_url, "https://skulliance.io/staking/realms.php", "raids", $def_avatar_url, "4A90D9", $author, null, "", $def_user_id, $off_user_id);
	}
	/*
	 * DHC FIGHTERS -- a decided raid pays the winner a wildcard trait.
	 *
	 * BOTH SIDES. Paying only attackers would make Realms the one place on the
	 * platform where your drop is another staker's loss. Repelling a raid is
	 * the same "you won the engagement" event, and it is the least grindable
	 * trigger on the platform -- nobody chooses when they are attacked.
	 *
	 * One source key for both, so the cap inside dhcf_award() is three a day
	 * from Realms in total rather than three each way.
	 *
	 * $offense and $defense are the ratings from the top of this function, i.e.
	 * BEFORE this raid's own location damage -- the matchup as it was fought.
	 * The gap is the loser's rating minus the winner's, so beating a stronger
	 * realm rolls a better table and beating a weaker one still pays, on the
	 * routine table.
	 *
	 * Awarded by user_id, never by session: this function resolves lazily from
	 * whoever opens the raids list first, which is routinely the other player.
	 * dhcf_award() scopes the reveal modal to the earning session for that
	 * reason; the winner is told by Discord regardless.
	 *
	 * Buffered like every other dhcf_award() caller in this file -- display_errors
	 * is on platform-wide and this runs inside AJAX endpoints that emit JSON.
	 */
	if (is_file(__DIR__ . '/dhcfighters-lib.php')) {
		ob_start();
		require_once __DIR__ . '/dhcfighters-lib.php';
		if ($outcome == 1) {
			$dhcf_winner = $off_user_id;
			$dhcf_gap    = $defense - $offense;
			$dhcf_detail = 'raid won vs ' . $def_name;
		} else {
			$dhcf_winner = $def_user_id;
			$dhcf_gap    = $offense - $defense;
			$dhcf_detail = 'raid repelled vs ' . $off_name;
		}
		if ($dhcf_winner > 0) {
			dhcf_award($conn, $dhcf_winner, 'wildcard', 'raids', $dhcf_detail,
				dhcf_table_for('raids', $dhcf_gap));
		}
		ob_end_clean();
	}

	// Soldier death rolls — always record both sides for the raid log
	rollTowerSoldierDeaths($conn, $raid_id, $defense_id, 3, $outcome == 1);
	if ($outcome != 1) rollRaidSoldierDeaths($conn, $raid_id);
	// Release raid soldiers back to reserve (alive ones return, dead ones stay dead in location=1)
	releaseRaidSoldiers($conn, $raid_id);

	return $outcome;
}

function selectRandomLocationID($conn, $faction){
	if($faction == "offense"){
		$offense_id = array_rand(array(2=>2,4=>4,6=>6), 1);
		return $offense_id;
	}
	if($faction == "defense"){
		$defense_id = array_rand(array(3=>3,5=>5,7=>7), 1);
		return $defense_id;
	}
}

// Like selectRandomLocationID but excludes a specific location_id from the pool.
// Falls back to the excluded location if it's the only one available.
function selectRandomLocationIDExcluding($faction, $exclude_id = null){
	$pool = ($faction == "offense") ? array(2=>2,4=>4,6=>6) : array(3=>3,5=>5,7=>7);
	if($exclude_id !== null && isset($pool[$exclude_id])) unset($pool[$exclude_id]);
	if(empty($pool)) return $exclude_id;
	return array_rand($pool, 1);
}

function alterRealmLocationLevel($conn, $raid_id, $faction, $location_id, $amount, $type){
	$sql = "INSERT INTO raids_locations (raid_id, faction, location_id, amount, type)
	VALUES ('".$raid_id."', '".$faction."', '".$location_id."', '".$amount."', '".$type."')";

	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
	// Get Realm ID from raid based on faction
	$realm_id = getRaidRealmID($conn, $raid_id, $faction);
	// Use Realm ID to update location level
	updateRealmLocationLevel($conn, $realm_id, $location_id, $amount, $type);
}

function selectRandomProjectID($conn, $realm_id){
	$sql = "SELECT realms.id AS realm_id, balances.project_id AS project_id, balance FROM realms INNER JOIN users ON users.id = realms.user_id INNER JOIN balances ON balances.user_id = users.id WHERE realms.id = '".$realm_id."' AND balance >= 100";
	$result = $conn->query($sql);
	
	$project_ids = array();
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			$project_ids[$row['project_id']] = $row["balance"];
		}
	}else{
		
	}
	$random_project_id = array_rand($project_ids, 1);
	$selected_project = array();
	$selected_project[$random_project_id] = $project_ids[$random_project_id];
	return $selected_project;
}

function assignRealmProjectRewards($conn, $raid_id, $project_id, $amount){
	$sql = "INSERT INTO raids_projects (raid_id, project_id, amount) 
	VALUES ('".$raid_id."', '".$project_id."', '".$amount."')";

	if ($conn->query($sql) === TRUE) {
	  //echo "New record created successfully";
	} else {
	  //echo "Error: " . $sql . "<br>" . $conn->error;
	}
	
	// Get Realm IDs from raid based on factions
	$offense_id = getRaidRealmID($conn, $raid_id, "offense");
	$defense_id = getRaidRealmID($conn, $raid_id, "defense");
	
	// Get User IDs based on realms by faction
	$offense_user_id = getRealmUserID($conn, $offense_id);
	$defense_user_id = getRealmUserID($conn, $defense_id);
	
	// Update balances, credit offense user, debit defense user
	updateBalance($conn, $offense_user_id, $project_id, $amount);
	updateBalance($conn, $defense_user_id, $project_id, -$amount);
	
	// Log transactions
	logCredit($conn, $offense_user_id, $amount, $project_id, $crafting=0, $bonus=0, $mission_id=0, $location_id=0, $raid_id);
	logDebit($conn, $defense_user_id, $item_id=0, $amount, $project_id, $crafting=0, $mission_id=0, $location_id=0, $raid_id);
}

function toggleRealmState($conn, $realm_id, $type){
	$rs_username   = !empty($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : (!empty($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : 'Unknown');
	$rs_discord    = isset($_SESSION['userData']['discord_id']) ? $_SESSION['userData']['discord_id'] : '';
	$rs_avatar     = isset($_SESSION['userData']['avatar']) ? $_SESSION['userData']['avatar'] : '';
	$rs_avatar_url = ($rs_discord && $rs_avatar) ? avatar_url($rs_discord, $rs_avatar) : "";
	$rs_mention    = $rs_discord ? "<@".$rs_discord.">" : $rs_username;
	$rs_profile    = "https://skulliance.io/staking/profile.php?username=".urlencode($rs_username);
	$rs_res        = $conn->query("SELECT r.name AS realm_name, r.theme_id, p.name AS faction_name FROM realms r INNER JOIN projects p ON p.id = r.project_id WHERE r.id='".$realm_id."'");
	$rs_row        = ($rs_res && $rs_res->num_rows > 0) ? $rs_res->fetch_assoc() : null;
	$rs_realm_name = $rs_row ? $rs_row['realm_name'] : 'Unknown Realm';
	$rs_realm_img  = $rs_row ? "https://skulliance.io/staking/images/themes/".$rs_row['theme_id'].".jpg" : "";
	$rs_author     = array("name" => $rs_username, "icon_url" => $rs_avatar_url, "url" => $rs_profile);

	if($type == "deactivate"){
		$sql = "UPDATE realms SET active = '0', created_date = '".date('Y-m-d H:i:s')."' WHERE id='".$realm_id."' AND user_id = '".$_SESSION['userData']['user_id']."'";
		if ($conn->query($sql) === TRUE) {
			echo "Your Realm has been deactivated.\r\n\r\nYou will not be able to reactivate it for 30 days.";
			if ($rs_row) {
				$rs_desc  = $rs_mention." has **deactivated** their realm **".$rs_realm_name."**.\n\n";
				$rs_desc .= "🏰 **Realm:** ".$rs_realm_name."\n";
				$rs_desc .= "⚔️ **Faction:** ".$rs_row['faction_name']."\n";
				$rs_desc .= "⏳ Cannot be reactivated for 30 days.";
				discordmsg("💤 Realm Deactivated", $rs_desc, $rs_realm_img, "https://skulliance.io/staking/realms.php", "realms", $rs_avatar_url, "888888", $rs_author);
			}
		} else {
			echo "Error: " . $sql . "<br>" . $conn->error;
		}
	}else if($type == "reactivate"){
		$sql = "UPDATE realms SET active = '1' WHERE id='".$realm_id."' AND user_id = '".$_SESSION['userData']['user_id']."'";
		if ($conn->query($sql) === TRUE) {
			echo "Your Realm has been reactivated.";
			if ($rs_row) {
				$rs_desc  = $rs_mention." has **reactivated** their realm **".$rs_realm_name."**!\n\n";
				$rs_desc .= "🏰 **Realm:** ".$rs_realm_name."\n";
				$rs_desc .= "⚔️ **Faction:** ".$rs_row['faction_name'];
				discordmsg("⚡ Realm Reactivated", $rs_desc, $rs_realm_img, "https://skulliance.io/staking/realms.php", "realms", $rs_avatar_url, "00C8A0", $rs_author);
			}
		} else {
			echo "Error: " . $sql . "<br>" . $conn->error;
		}
	}
}

function checkRealmState($conn){
	$sql = "SELECT active FROM realms WHERE user_id = '".$_SESSION['userData']['user_id']."'";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
		while($row = $result->fetch_assoc()) {
			return $row['active'];
		}
	}else{
		
	}
}

function checkRealmActivation($conn){
	$sql = "SELECT id FROM realms WHERE user_id = '".$_SESSION['userData']['user_id']."' AND DATE(created_date) <= DATE_FORMAT((CURDATE() - INTERVAL 30 DAY),'%Y-%m-%d')";
	$result = $conn->query($sql);
	
	if ($result->num_rows > 0) {
		return "true";
	}else{
		$sql = "SELECT created_date, DATE_ADD(DATE(created_date), INTERVAL 30 DAY) AS activation_date FROM realms WHERE user_id = '".$_SESSION['userData']['user_id']."'";
		$result = $conn->query($sql);
	
		if ($result->num_rows > 0) {
			while($row = $result->fetch_assoc()) {
				return $row["activation_date"];
			}
		}
	}
}

/*
 * HOW RECENTLY A REALM HAS TO HAVE FOUGHT TO APPEAR ON THE MAP.
 *
 * Raided or defended, either counts -- a realm that has been attacked is
 * as much a part of the map as one doing the attacking.
 */
if (!defined('REALM_MAP_ACTIVE_DAYS')) define('REALM_MAP_ACTIVE_DAYS', 30);

/**
 * THE FIVE WAYS TO LOOK AT THE BOARD, for user 1 only.
 *
 * The map draws one slice -- active realms that have fought recently --
 * and there was no way to see the rest: a realm claimed and abandoned,
 * a realm switched off, or simply every realm ever made. Asked for by
 * the owner, and gated to user 1 at the call site, because the public
 * map should keep showing the living board and nothing else.
 *
 * Returns the WHERE clause only. Keeping the five in one function is
 * what stops the dropdown and the query disagreeing about what a word
 * means -- the label and the SQL are written on the same line.
 */
function realm_map_modes($conn = null) {
	$d = (int) REALM_MAP_ACTIVE_DAYS;
	$raided = 'EXISTS (SELECT 1 FROM raids r WHERE r.created_date >= (NOW() - INTERVAL '
	        . $d . ' DAY) AND (r.offense_id = realms.id OR r.defense_id = realms.id))';
	/*
	 * ---------------------------------------------------------------
	 * THREE WAYS TO BE ALIVE, NOT ONE.
	 * ---------------------------------------------------------------
	 * ASKED FOR: "It shouldn't be based off just raiding. If they are
	 * actively leveling up locations, that's a realm that needs to be
	 * displayed on the map too. We have several that are new but
	 * actively leveling and they are being hidden because they haven't
	 * raided yet. That's not good for the player who just created a
	 * realm to not see themselves on the map."
	 *
	 * Raiding was the only signal, so a realm could be claimed, named,
	 * themed and levelled every day and still be invisible until
	 * somebody picked a fight. The worst possible first week: you build
	 * the thing the map is a map OF, and you are not on it.
	 *
	 * So: FOUGHT recently, BUILT recently, or MADE recently. One window
	 * for all three -- the same REALM_MAP_ACTIVE_DAYS -- because they
	 * are answering one question, "has anything happened here lately",
	 * and three numbers would be three things to keep in step.
	 *
	 * A NEW REALM IS ON THE MAP THE MOMENT IT EXISTS, which is the part
	 * that was actually reported, and it stays for the window whether or
	 * not its owner does anything else. After that it has to earn it
	 * like everybody else.
	 */
	$built = realmLevelStampReady($conn)
	       ? 'EXISTS (SELECT 1 FROM realms_locations rl WHERE rl.realm_id = realms.id'
	         . ' AND rl.last_level_at >= (NOW() - INTERVAL ' . $d . ' DAY))'
	       : '';
	$made  = 'realms.created_date >= (NOW() - INTERVAL ' . $d . ' DAY)';
	$alive = '(' . $raided . ' OR ' . $made . ($built !== '' ? ' OR ' . $built : '') . ')';
	return array(
		/* The default, and what everybody else sees. */
		'active'      => array('label' => 'Active realms (default)',
		                       'where' => 'realms.active = 1 AND ' . $alive),
		/* Switched on, but has not fought inside the window. */
		'technical'   => array('label' => 'Technically active (on, but quiet)',
		                       'where' => 'realms.active = 1'),
		'inactive'    => array('label' => 'Inactive (on, but below the bar)',
		                       'where' => 'realms.active = 1 AND NOT ' . $alive),
		'deactivated' => array('label' => 'Deactivated',
		                       'where' => 'realms.active <> 1'),
		'all'         => array('label' => 'Every realm ever created',
		                       'where' => '1 = 1'),
	);
}

function getFactionsRealmsMapData($conn, $mode = 'active'){
	/*
	 * ONLY REALMS THAT HAVE FOUGHT RECENTLY.
	 *
	 * The map was every active realm ever created, and most of them had
	 * not moved in months. Two things came of that: it was mostly dead
	 * ground, and the dead ones were the ugly ones -- user_image is
	 * built from users.avatar, so somebody who changed their Discord
	 * avatar and never came back renders a 404 and falls through to the
	 * skull icon. Filtering on activity removes most of those as a side
	 * effect, because a player who still raids is a player whose avatar
	 * is current.
	 *
	 * FACTIONS NEED NO FILTER OF THEIR OWN: map.js builds its faction
	 * list by reducing over these rows, so a faction with no surviving
	 * realm never appears.
	 *
	 * DISPLAY ONLY. Raid targeting is getRealms() on realms-attack.php,
	 * a different function on a different page -- hiding a realm here
	 * does not make it unraidable, and an inactive realm can still be
	 * attacked and will reappear here when it is.
	 */
	/*
	 * THE MODE IS A KEY, NEVER A FRAGMENT. It arrives from a query
	 * string, so it indexes a fixed list and anything unrecognised falls
	 * to the default -- no caller-supplied text reaches the SQL.
	 */
	$modes = realm_map_modes($conn);
	if (!is_string($mode) || !isset($modes[$mode])) $mode = 'active';

	$select = 'SELECT users.username AS user_name, realms.id AS realm_id, users.discord_id AS u_discord, users.avatar AS u_avatar, realms.name AS realm_name, concat("https://skulliance.io/staking/images/themes/",realms.theme_id,".jpg") AS realm_image, projects.name AS faction_name, projects.currency AS faction_currency FROM `realms` INNER JOIN projects ON projects.id = realms.project_id INNER JOIN users ON users.id = realms.user_id WHERE ';
	$active_sql = $select . $modes[$mode]['where'] . ' ORDER BY faction_name';
	$all_sql    = $select . $modes['technical']['where'] . ' ORDER BY faction_name';

	$result   = $conn->query($active_sql);
	$fellback = false;
	/*
	 * A QUIET MONTH MUST NOT PRODUCE AN EMPTY MAP, which reads as broken
	 * rather than as quiet. If nobody has fought at all, show everyone
	 * and say so in the console so the fallback is discoverable instead
	 * of looking like the filter did nothing.
	 */
	/*
	 * AND THE FALLBACK IS FOR THE DEFAULT VIEW ONLY. Asking for the
	 * deactivated realms and being shown every active one instead is not
	 * a kindness, it is an answer to a different question -- and the one
	 * person who can ask it is the one person who would be misled by it.
	 */
	if ($mode === 'active' && (!$result || $result->num_rows === 0)) {
		$result = $conn->query($all_sql);
		$fellback = true;
	}
	/* An empty slice stays empty, and says so rather than drawing nothing
	   and leaving it to look like a fault. */
	if (!$result) return;
	if ($mode !== 'active' && $result->num_rows === 0) {
		echo "<script>console.warn('map: no realm matches the \"" . $mode . "\" filter.');</script>";
	}
	if ($fellback) {
		echo "<script>console.warn('map: no realm has raided or defended in the last "
		   . (int)REALM_MAP_ACTIVE_DAYS . " days, so every active realm is shown.');</script>";
	}

	if ($result->num_rows > 0) {
	    echo "<script type='text/javascript'>";
	    echo "window.csvData = `";
	    echo '"user_name","user_image","realm_name","realm_image","faction_name","faction_currency","realm_id","avg_level"';
	    echo "\n";
    	
		$realms = array();
	    while ($row = $result->fetch_assoc()) {
			$levels = getRealmLocationNamesLevels($conn, $row['realm_id']);
			$level = array_sum($levels);
			if($level != 0){
				$avg_level = round($level / count($levels));
				$realms[$row['realm_id']] = array();
				$realms[$row['realm_id']]["user_name"] = $row['user_name'];
				/* BUILT IN PHP, NOT IN SQL. This URL used to be concat()ed in the
				   query with ".jpg" hardcoded -- which 404s on some avatars where
				   .png is fine, and is never right for an animated one. A URL
				   assembled in SQL is also invisible to every search for the
				   places that build avatar URLs, which is why this one survived
				   the conversion that fixed the rest of the map. */
				$realms[$row['realm_id']]["user_image"] = avatar_url($row['u_discord'], $row['u_avatar']);
				$realms[$row['realm_id']]["realm_name"] = $row['realm_name'];
				$realms[$row['realm_id']]["realm_image"] = $row['realm_image'];
				$realms[$row['realm_id']]["faction_name"] = $row['faction_name'];
				$realms[$row['realm_id']]["faction_currency"] = $row['faction_currency'];
				$realms[$row['realm_id']]["avg_level"] = $avg_level;
			}
	    }

		$realm_total = count($realms);
		$realm_count = 0;
		foreach($realms AS $realm_id => $realm){
			$realm_count++;
	        echo '"'.$realm['user_name'].'",';
	        echo '"'.$realm['user_image'].'",';
	        echo '"'.$realm['realm_name'].'",';
	        echo '"'.$realm['realm_image'].'",';
	        echo '"'.$realm['faction_name'].'",';
	        echo '"'.$realm['faction_currency'].'",';
	        echo '"'.$realm_id.'",';
	        echo '"'.$realm['avg_level'].'"';
			if ($realm_count < $realm_total) {
				echo "\n"; // Only add newline if not the last realm
			}
		}
    
	    echo "`;";
	    echo "</script>";
	}
}

function getActiveRaidsMapData($conn){
	$result = $conn->query("SELECT offense_id, defense_id FROM raids WHERE outcome='0' AND DATE(created_date) >= DATE_FORMAT(CURDATE(),'%Y-%m-01')");
	$pairs = [];
	if ($result && $result->num_rows > 0) {
		while ($row = $result->fetch_assoc()) {
			$pairs[] = [(int)$row['offense_id'], (int)$row['defense_id']];
		}
	}
	echo "<script type='text/javascript'>window.raidPairs=" . json_encode($pairs) . ";</script>";
}

/* END REALMS */

/* SKULL SWAP */

function saveSwapScore($conn, $score){
	if(isset($_SESSION['userData']['user_id'])){
		$ss_user_id = $_SESSION['userData']['user_id'];
		// Check if unrewarded score exists.
		// If it exists, check if new score is higher than existing score. If it is, update unrewarded score.
		// If it doesn't exist, create a new score in the database
		$current_score = getSwapScore($conn);
		$ss_is_high = false;
		if(isset($current_score)){
			if($score > $current_score){
				$ss_is_high = true;
				$sql = "UPDATE scores SET score = '".$score."', attempts = attempts + 1 WHERE user_id='".$ss_user_id."' AND reward = '0' AND project_id = '0'";
				if ($conn->query($sql) === TRUE) {
					echo "high";
				} else {
					echo "Error: " . $sql . "<br>" . $conn->error;
				}
			}else{
				$sql = "UPDATE scores SET attempts = attempts + 1 WHERE user_id='".$ss_user_id."' AND reward = '0' AND project_id = '0'";
				if ($conn->query($sql) === TRUE) {
					echo "low";
				} else {
					echo "Error: " . $sql . "<br>" . $conn->error;
				}
			}
		}else{
			$ss_is_high = true;
			// Create new score
			$sql = "INSERT INTO scores (user_id, score, attempts, reward, project_id) 
			VALUES ('".$ss_user_id."', '".$score."', '1', '0', '0')";

			if ($conn->query($sql) === TRUE) {
				echo "new";
			} else {
				echo "Error: " . $sql . "<br>" . $conn->error;
			}
		}
		// Discord webhook — Skull Swap round completed
		$ss_row_res = $conn->query("SELECT score, attempts FROM scores WHERE user_id='".$ss_user_id."' AND reward='0' AND project_id='0'");
		$ss_best = $score; $ss_attempts = 1;
		if($ss_row_res && $ss_row_res->num_rows > 0){ $ss_r = $ss_row_res->fetch_assoc(); $ss_best = $ss_r['score']; $ss_attempts = $ss_r['attempts']; }
		$ss_rank_res = $conn->query("SELECT COUNT(*) + 1 AS rank FROM (SELECT MAX(score) AS best FROM scores WHERE project_id='0' AND reward='0' AND user_id != '".$ss_user_id."' GROUP BY user_id) AS ranked WHERE ranked.best > '".$ss_best."'");
		$ss_rank = 1;
		if($ss_rank_res && $ss_rank_res->num_rows > 0){ $ss_rank = (int)$ss_rank_res->fetch_assoc()['rank']; }
		$ss_rank_sfx = ($ss_rank == 1 ? "st" : ($ss_rank == 2 ? "nd" : ($ss_rank == 3 ? "rd" : "th")));
		$ss_username   = !empty($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : (!empty($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : 'Unknown');
		$ss_discord    = isset($_SESSION['userData']['discord_id']) ? $_SESSION['userData']['discord_id'] : '';
		$ss_avatar     = isset($_SESSION['userData']['avatar']) ? $_SESSION['userData']['avatar'] : '';
		$ss_avatar_url = ($ss_discord && $ss_avatar) ? avatar_url($ss_discord, $ss_avatar) : "";
		$ss_profile    = "https://skulliance.io/staking/profile.php?username=".urlencode($ss_username);
		$ss_mention    = $ss_discord ? "<@".$ss_discord.">" : $ss_username;
		$ss_desc       = $ss_mention." completed a Skull Swap round!".($ss_is_high ? " 🆕 **New High Score!**" : "")."\n\n";
		$ss_desc      .= "🎴 **Round Score:** ".number_format($score)."\n";
		$ss_desc      .= "🏆 **Monthly Best:** ".number_format($ss_best)."\n";
		$ss_desc      .= "🔢 **Attempts This Month:** ".$ss_attempts."\n";
		$ss_desc      .= "📊 **Monthly Rank:** ".$ss_rank.$ss_rank_sfx;
		$ss_author = array("name" => $ss_username, "icon_url" => $ss_avatar_url, "url" => $ss_profile);
		/* THE GAME'S OWN ART, which it had never posted. Skull Swap was the
		   only game announcing with an empty image, so its Discord embeds
		   were a bare block of text and its Activity cards were a title over
		   half a card of nothing. 1207x1207, so it fills the feed's square
		   frame without cropping and sits in the daily digest's collage.
		   skl_local_image_path() resolves this host and uploads the bytes
		   rather than asking Discord to fetch the URL -- see the note there
		   on cached misses. */
		discordmsg("🎴 Skull Swap", $ss_desc, "https://skulliance.io/staking/images/skullswap.png", "https://skulliance.io/staking/skullswap.php", "skullswap", $ss_avatar_url, "F39C12", $ss_author);
	}else{
		echo "User not logged in. Score cannot be saved.";
	}
}

function getSwapScore($conn){
	if(isset($_SESSION['userData']['user_id'])){
		$sql = "SELECT score FROM scores WHERE user_id = '".$_SESSION['userData']['user_id']."' AND reward = '0' AND project_id = '0'";
		$result = $conn->query($sql);
	
		if ($result->num_rows > 0) {
			while($row = $result->fetch_assoc()) {
				return $row['score'];
			}
		}
	}
}

function resetSwapScores($conn){
	$sql = "UPDATE scores SET reward = '1' WHERE reward = '0' AND project_id = '0'";
	if ($conn->query($sql) === TRUE) {
		//echo "All scores marked as rewarded.";
	} else {
		echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

function resetBossBattles($conn){
	// Distribute all Bounties based on damage dealt
	// Mark all current encounters as rewarded
	if (distributeBounties($conn)) {
	    echo "Bounties distributed successfully.";
	} else {
	    echo "Error distributing bounties.";
	}
	// Mark all encounters as rewarded, even those with no damage dealt that didn't receive a bounty
	$sql = "UPDATE encounters SET reward = '1' WHERE reward = '0'";
	if ($conn->query($sql) === TRUE) {
		//echo "All scores marked as rewarded.";
	} else {
		echo "Error: " . $sql . "<br>" . $conn->error;
	}
	// Reset Player Health to NULL
	$sql = "UPDATE health SET health = NULL";
	if ($conn->query($sql) === TRUE) {
		//echo "All scores marked as rewarded.";
	} else {
		echo "Error: " . $sql . "<br>" . $conn->error;
	}
	// Reset Boss Health to Max Health
	$sql = "UPDATE bosses SET health = max_health";
	if ($conn->query($sql) === TRUE) {
		//echo "All scores marked as rewarded.";
	} else {
		echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

function distributeBounties($conn) {
    // Step 1: Fetch unrewarded encounters
    $sql = "SELECT e.id, e.user_id, e.boss_id, e.damage_dealt, e.date_created, 
                   b.health, b.max_health AS bounty, b.project_id 
            FROM encounters e 
            INNER JOIN bosses b ON b.id = e.boss_id 
            WHERE e.reward = '0'";
    $result = $conn->query($sql);

    if (!$result) {
        error_log("Query failed: " . $conn->error);
        return false;
    }

    if ($result->num_rows == 0) {
        error_log("No unrewarded encounters found.");
        return true;
    }

    // Step 2: Group encounters by boss_id
    $boss_encounters = [];
    while ($row = $result->fetch_assoc()) {
        $boss_id = $row['boss_id'];
        if (!isset($boss_encounters[$boss_id])) {
            $boss_encounters[$boss_id] = [
                'bounty' => $row['bounty'],
                'health' => $row['health'],
                'project_id' => $row['project_id'],
                'encounters' => []
            ];
        }
        $boss_encounters[$boss_id]['encounters'][] = [
            'id' => $row['id'],
            'user_id' => $row['user_id'],
            'damage_dealt' => $row['damage_dealt'],
            'date_created' => $row['date_created'] ?? '1970-01-01 00:00:00'
        ];
    }

    // Step 3: Process each boss and its encounters
    foreach ($boss_encounters as $boss_id => $data) {
        $max_health = $data['bounty'];
        $health = $data['health'];
        $project_id = $data['project_id'];
        $encounters = $data['encounters'];

        // Step 4: Update each encounter with reward = damage_dealt
        foreach ($encounters as $enc) {
            $encounter_id = $enc['id'];
            $user_id = $enc['user_id'];
            $damage_dealt = $enc['damage_dealt'];

            // Skip if no damage dealt
            if ($damage_dealt <= 0) {
                error_log("No damage dealt for encounter id: $encounter_id, boss_id: $boss_id, skipping");
                continue;
            }

            // Set reward to damage_dealt
            $reward = (string)$damage_dealt; // Treat reward as string
            $update_sql = "UPDATE encounters SET reward = '$reward' WHERE id = " . $conn->real_escape_string($encounter_id);
            if (!$conn->query($update_sql)) {
                error_log("Failed to update reward for encounter id: $encounter_id, boss_id: $boss_id: " . $conn->error);
                continue;
            }
            if ($conn->affected_rows == 0) {
                error_log("No rows updated for encounter id: $encounter_id (boss_id: $boss_id)");
                continue;
            }

            // Apply reward to user balance
            updateBalance($conn, $user_id, $project_id, $damage_dealt);
            logCredit($conn, $user_id, $damage_dealt, $project_id);
            error_log("Successfully distributed bounty for boss_id: $boss_id, encounter_id: $encounter_id, amount: $damage_dealt, user_id: $user_id");
        }
    }

    return true;
}

function resetMonstrocityScores($conn){
	$sql = "UPDATE scores SET reward = '1' WHERE reward = '0' AND project_id = '36'";
	if ($conn->query($sql) === TRUE) {
		//echo "All scores marked as rewarded.";
	} else {
		echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

/* END SKULL SWAP */

/* MONSTROCITY */

function getMonstrocityAssets($conn){
	if(isset($_SESSION['userData']['user_id'])){
		$sql = "SELECT nfts.id AS id, asset_id, asset_name, policy FROM nfts INNER JOIN collections ON collections.id = nfts.collection_id WHERE user_id = '".$_SESSION['userData']['user_id']."' AND collections.name = 'Monstrocity'";
		$result = $conn->query($sql);
		
		$asset_list = array();
		$asset_list["_asset_list"] = array();
		if ($result->num_rows > 0) {
			$index = 0;
			while($row = $result->fetch_assoc()) {
				$asset_list["_asset_list"][$index] = array($row["policy"], bin2hex($row["asset_name"]));
				$index++;
			}
			return $asset_list;
		}else{
			return false;
		}
	}
}

function saveMonstrocityScore($conn, $user_id, $score, $level) {
  $score = intval($score);
  $level = intval($level);
  $project_id = 36;

  try {
    if (!$conn) throw new Exception("Database connection is null");

    // Check existing score
    $stmt = $conn->prepare("SELECT score, level, attempts FROM scores WHERE user_id = ? AND project_id = ? AND reward = 0");
    $stmt->bind_param("ii", $user_id, $project_id);
    $stmt->execute();
    $stmt->bind_result($stored_score, $stored_level, $stored_attempts);
    $has_result = $stmt->fetch();
    if (!$has_result) {
      $stored_score = 0;
      $stored_level = 0;
      $stored_attempts = 0;
    }
    $stmt->close();

    // Log the comparison for debugging
    error_log("saveMonstrocityScore: user_id=$user_id, level=$level, score=$score, stored_level=$stored_level, stored_score=$stored_score, stored_attempts=$stored_attempts");

    // Save if: (level is higher) OR (level is same AND score is higher)
    $should_save = ($level > $stored_level) || ($level == $stored_level && $score > $stored_score);

    if ($should_save) {
      // Reset attempts if level is less than 28 and was previously higher (indicating a restart)
      $new_attempts = $stored_level > $level && $level < 28 ? 0 : $stored_attempts;
      // Increment attempts only on level 28 completion
      if ($level == 28) $new_attempts += 1;

      // Log the decision
      error_log("saveMonstrocityScore: should_save=true, new_attempts=$new_attempts");

      // Update if exists, insert if not
      if ($has_result) {
        $stmt = $conn->prepare("UPDATE scores SET score = ?, level = ?, attempts = ? WHERE user_id = ? AND project_id = ? AND reward = 0");
        $stmt->bind_param("iiiii", $score, $level, $new_attempts, $user_id, $project_id);
      } else {
        $stmt = $conn->prepare("INSERT INTO scores (user_id, project_id, score, level, attempts, reward, date_created) VALUES (?, ?, ?, ?, ?, 0, NOW())");
        $stmt->bind_param("iiiii", $user_id, $project_id, $score, $level, $new_attempts);
      }
      $stmt->execute();
      $stmt->close();

      return [
        'status' => 'success',
        'message' => 'Score saved',
        'level' => $level,
        'score' => $score,
        'attempts' => $new_attempts
      ];
    }

    // Log the skip decision
    error_log("saveMonstrocityScore: should_save=false, no improvement in level or score");
    return [
      'status' => 'skipped',
      'message' => 'No improvement in level or score',
      'level' => $level,
      'score' => $score,
      'attempts' => $stored_attempts
    ];
  } catch (Exception $e) {
    error_log("saveMonstrocityScore: error=" . $e->getMessage());
    return [
      'status' => 'error',
      'message' => 'Database error: ' . $e->getMessage(),
      'level' => $level,
      'score' => $score,
      'attempts' => isset($stored_attempts) ? $stored_attempts : 0
    ];
  }
}

/* END MONSTROCITY */

/* ============================================================
   REALMS ENHANCEMENT — SOLDIERS, BARRACKS, TOWER, CRYPT,
   MINE, FACTORY, ARMORY
   ============================================================ */

// ── WEAPON & ARMOR LOOKUPS ─────────────────────────────────
function getAllWeapons($conn) {
	$result = $conn->query("SELECT id, name, level FROM weapons ORDER BY level ASC");
	$weapons = array();
	while ($row = $result->fetch_assoc()) $weapons[$row['id']] = $row;
	return $weapons;
}

function getAllArmor($conn) {
	$result = $conn->query("SELECT id, name, level FROM armor ORDER BY level ASC");
	$armor = array();
	while ($row = $result->fetch_assoc()) $armor[$row['id']] = $row;
	return $armor;
}

// ── SOLDIER SLOT HELPERS ───────────────────────────────────
// Deployment cap = barracks level × 10 (max 100)
function getDeploymentCap($conn, $realm_id) {
	$level = getRealmLocationLevel($conn, $realm_id, 4); // Barracks = location 4
	return min(100, intval($level) * 10);
}

// Count of alive soldiers for this realm (all locations, not dead)
function getTotalSoldierCount($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$result = $conn->query("SELECT COUNT(*) AS cnt FROM soldiers WHERE realm_id = $realm_id AND dead IS NULL AND active = 1");
	$row = $result->fetch_assoc();
	return intval($row['cnt']);
}

// Weighted slot cost across all alive soldiers (partner NFTs cost 2 slots, core cost 1)
function getTotalSoldierSlotCost($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$result = $conn->query("SELECT COALESCE(SUM(CASE WHEN collections.project_id > 7 AND collections.project_id != 15 THEN 2 ELSE 1 END), 0) AS slot_cost FROM soldiers INNER JOIN nfts ON nfts.id = soldiers.nft_id INNER JOIN collections ON collections.id = nfts.collection_id WHERE soldiers.realm_id = $realm_id AND soldiers.dead IS NULL AND soldiers.active = 1");
	$row = $result->fetch_assoc();
	return intval($row['slot_cost']);
}

// Count of deployed soldiers (tower + raid, alive)
function getDeployedCount($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$result = $conn->query("SELECT COUNT(*) AS cnt FROM soldiers WHERE realm_id = $realm_id AND location IN(2,3) AND dead IS NULL AND active = 1");
	$row = $result->fetch_assoc();
	return intval($row['cnt']);
}

// NFT slot cost: partner = 2, core = 1
function getSoldierSlotCost($conn, $nft_id) {
	$nft_id = intval($nft_id);
	$result = $conn->query("SELECT projects.id AS project_id FROM nfts INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id WHERE nfts.id = $nft_id");
	if ($result && $result->num_rows > 0) {
		$row = $result->fetch_assoc();
		$pid = intval($row['project_id']);
		return ($pid > 7 && $pid != 15) ? 2 : 1;
	}
	return 1;
}

// Total slot cost of all alive soldiers for realm
function getTotalSlotCost($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$result = $conn->query("SELECT soldiers.nft_id, projects.id AS project_id FROM soldiers INNER JOIN nfts ON nfts.id = soldiers.nft_id INNER JOIN collections ON collections.id = nfts.collection_id INNER JOIN projects ON projects.id = collections.project_id WHERE soldiers.realm_id = $realm_id AND soldiers.dead IS NULL AND soldiers.active = 1");
	$total = 0;
	while ($row = $result->fetch_assoc()) {
		$pid = intval($row['project_id']);
		$total += ($pid > 7 && $pid != 15) ? 2 : 1;
	}
	return $total;
}

// Returns soldier IDs that are over the deployment cap (reserved status)
// Priority: partner NFTs reserved first, then lowest gear score, then oldest
function getReservedSoldierIds($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$cap = getDeploymentCap($conn, $realm_id);
	$sql = "SELECT soldiers.id AS soldier_id,
	               projects.id AS project_id,
	               COALESCE(weapons.level,0) + COALESCE(armor.level,0) AS gear_score
	        FROM soldiers
	        INNER JOIN nfts ON nfts.id = soldiers.nft_id
	        INNER JOIN collections ON collections.id = nfts.collection_id
	        INNER JOIN projects ON projects.id = collections.project_id
	        LEFT JOIN weapons ON weapons.id = soldiers.weapon_id
	        LEFT JOIN armor ON armor.id = soldiers.armor_id
	        WHERE soldiers.realm_id = $realm_id
	          AND soldiers.dead IS NULL
	          AND soldiers.active = 1
	        ORDER BY (projects.id > 7 AND projects.id != 15) ASC,
	                 gear_score DESC,
	                 soldiers.date_created ASC";
	$result = $conn->query($sql);
	$reserved_ids = array();
	$used = 0;
	while ($row = $result->fetch_assoc()) {
		$is_partner = (intval($row['project_id']) > 7 && intval($row['project_id']) != 15);
		$cost = $is_partner ? 2 : 1;
		if ($used + $cost <= $cap) {
			$used += $cost;
		} else {
			$reserved_ids[] = intval($row['soldier_id']);
		}
	}
	return $reserved_ids;
}

// ── PORTAL ─────────────────────────────────────────────────
function getPortalReport($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$portal_level  = intval(getRealmLocationLevel($conn, $realm_id, 1));
	$deployed      = getDeployedCount($conn, $realm_id);
	$cap           = getDeploymentCap($conn, $realm_id);
	$result = $conn->query("SELECT COUNT(*) AS cnt FROM raids WHERE offense_id = $realm_id AND outcome = '0'");
	$row = $result->fetch_assoc();
	$active_raids  = intval($row['cnt']);
	return array(
		'portal_level'  => $portal_level,
		'raids_allowed' => $portal_level,
		'active_raids'  => $active_raids,
		'deployed'      => $deployed,
		'cap'           => $cap,
	);
}

// Returns true if a Fast Forward consumable is active on the given location for the realm.
function hasLocationFastForward($conn, $realm_id, $location_id) {
	$realm_id    = intval($realm_id);
	$location_id = intval($location_id);
	$r = $conn->query("SELECT rlc.id FROM realms_locations_consumables rlc INNER JOIN realms_locations rl ON rl.id = rlc.realm_location_id WHERE rl.realm_id = $realm_id AND rl.location_id = $location_id AND rlc.consumable_id = 5 AND rlc.raid_id = 0 LIMIT 1");
	return $r && $r->num_rows > 0;
}

// ── BARRACKS ───────────────────────────────────────────────
// Training duration: (11 - level) days. Level 0 = no training. Fast Forward halves it.
function getBarracksTrainingHours($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$level = min(intval(getRealmLocationLevel($conn, $realm_id, 4)), 10);
	if ($level == 0) return 0;
	$hours = (11 - $level) * 24;
	if (hasLocationFastForward($conn, $realm_id, 4)) $hours = $hours / 2;
	return $hours;
}

// Get all soldiers for a realm with NFT info and training status
function getBarracksSoldiers($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$training_hours = getBarracksTrainingHours($conn, $realm_id);
	$sql = "SELECT soldiers.id AS soldier_id, soldiers.nft_id, soldiers.location, soldiers.trained, soldiers.dead,
	               soldiers.weapon_id, soldiers.armor_id, soldiers.date_created,
	               nfts.name AS nft_name, nfts.ipfs, nfts.collection_id,
	               collections.rate, projects.id AS project_id,
	               weapons.name AS weapon_name, weapons.level AS weapon_level,
	               armor.name AS armor_name, armor.level AS armor_level,
	               DATE_ADD(soldiers.date_created, INTERVAL $training_hours HOUR) AS ready_at
	        FROM soldiers
	        INNER JOIN nfts ON nfts.id = soldiers.nft_id
	        INNER JOIN collections ON collections.id = nfts.collection_id
	        INNER JOIN projects ON projects.id = collections.project_id
	        LEFT JOIN weapons ON weapons.id = soldiers.weapon_id
	        LEFT JOIN armor ON armor.id = soldiers.armor_id
	        WHERE soldiers.realm_id = $realm_id AND soldiers.dead IS NULL AND soldiers.active = 1
	        ORDER BY COALESCE(weapons.level,0) + COALESCE(armor.level,0) DESC, soldiers.date_created ASC";
	$result = $conn->query($sql);
	$soldiers = array();
	while ($row = $result->fetch_assoc()) $soldiers[] = $row;
	return $soldiers;
}

// Enlist an NFT as a soldier
function enlistSoldier($conn, $realm_id, $nft_id) {
	if (!isset($_SESSION['userData']['user_id'])) return false;
	$realm_id = intval($realm_id);
	$nft_id   = intval($nft_id);
	$user_id  = intval($_SESSION['userData']['user_id']);

	// Verify the NFT belongs to this user
	$check = $conn->query("SELECT id FROM nfts WHERE id = $nft_id AND user_id = $user_id LIMIT 1");
	if (!$check || $check->num_rows == 0) return false;

	// Verify not already an active soldier
	$dup = $conn->query("SELECT id FROM soldiers WHERE nft_id = $nft_id AND dead IS NULL AND active = 1 LIMIT 1");
	if ($dup && $dup->num_rows > 0) return false;

	// Enforce deployment cap
	$cap        = getDeploymentCap($conn, $realm_id);
	$used       = getTotalSlotCost($conn, $realm_id);
	$nft_cost   = getSoldierSlotCost($conn, $nft_id);
	if ($used + $nft_cost > $cap) return false;

	// Reactivate a previously discharged soldier record if one exists
	$inactive = $conn->query("SELECT id FROM soldiers WHERE nft_id = $nft_id AND realm_id = $realm_id AND dead IS NULL AND active = 0 LIMIT 1");
	if ($inactive && $inactive->num_rows > 0) {
		$inactive_id = intval($inactive->fetch_assoc()['id']);
		$conn->query("UPDATE soldiers SET active = 1, location = 1 WHERE id = $inactive_id LIMIT 1");
		return true;
	}

	$sql = "INSERT INTO soldiers (nft_id, realm_id, location, armor_id, weapon_id, trained, date_created, active) VALUES ($nft_id, $realm_id, 1, 0, 0, 0, NOW(), 1)";
	return $conn->query($sql);
}

// Remove a soldier (must belong to this realm)
function removeSoldier($conn, $soldier_id, $realm_id) {
	$soldier_id = intval($soldier_id);
	$realm_id   = intval($realm_id);
	// Only allow removing reserve soldiers (location=1) that are trained and alive
	$conn->query("DELETE FROM soldiers WHERE id = $soldier_id AND realm_id = $realm_id AND location = 1 AND dead IS NULL");
}

// Discharge a soldier: deactivates them, returns gear to inventory, removes from raids_soldiers if on raid.
// Not allowed if dead (crypt).
function dischargeSoldier($conn, $soldier_id, $realm_id) {
	$soldier_id = intval($soldier_id);
	$realm_id   = intval($realm_id);
	$r = $conn->query("SELECT user_id FROM realms WHERE id = $realm_id LIMIT 1");
	if (!$r || $r->num_rows == 0) return false;
	$user_id = intval($r->fetch_assoc()['user_id']);
	// Must be alive and active
	$check = $conn->query("SELECT id, weapon_id, armor_id, location FROM soldiers WHERE id = $soldier_id AND realm_id = $realm_id AND dead IS NULL AND active = 1 LIMIT 1");
	if (!$check || $check->num_rows == 0) return false;
	$s = $check->fetch_assoc();
	// Return gear to inventory
	if (intval($s['weapon_id']) > 0) updateGear($conn, $user_id, 'weapon', intval($s['weapon_id']), 1);
	if (intval($s['armor_id'])  > 0) updateGear($conn, $user_id, 'armor',  intval($s['armor_id']),  1);
	// Pull from raids_soldiers if currently on a raid
	if (intval($s['location']) == 3) $conn->query("DELETE FROM raids_soldiers WHERE soldier_id = $soldier_id");
	// Deactivate: clear gear, reset to reserve, mark inactive
	$conn->query("UPDATE soldiers SET active = 0, location = 1, weapon_id = 0, armor_id = 0 WHERE id = $soldier_id AND realm_id = $realm_id LIMIT 1");
	return true;
}

function dischargeAllSoldiers($conn, $realm_id, $location = null) {
	$realm_id = intval($realm_id);
	$r = $conn->query("SELECT user_id FROM realms WHERE id = $realm_id LIMIT 1");
	if (!$r || $r->num_rows == 0) return 0;
	$user_id = intval($r->fetch_assoc()['user_id']);
	$loc_filter = ($location !== null) ? " AND location = " . intval($location) : "";
	$result = $conn->query("SELECT id, weapon_id, armor_id, location FROM soldiers WHERE realm_id = $realm_id AND dead IS NULL AND active = 1" . $loc_filter);
	$count = 0;
	while ($s = $result->fetch_assoc()) {
		$sid = intval($s['id']);
		if (intval($s['weapon_id']) > 0) updateGear($conn, $user_id, 'weapon', intval($s['weapon_id']), 1);
		if (intval($s['armor_id'])  > 0) updateGear($conn, $user_id, 'armor',  intval($s['armor_id']),  1);
		if (intval($s['location']) == 3) $conn->query("DELETE FROM raids_soldiers WHERE soldier_id = $sid");
		$conn->query("UPDATE soldiers SET active = 0, location = 1, weapon_id = 0, armor_id = 0 WHERE id = $sid AND realm_id = $realm_id LIMIT 1");
		$count++;
	}
	return $count;
}

// Get distinct projects and collections the user owns NFTs in, for dropdown population
function getUserNFTProjectTree($conn) {
	if (!isset($_SESSION['userData']['user_id'])) return array();
	$user_id = intval($_SESSION['userData']['user_id']);
	$sql = "SELECT DISTINCT projects.id AS project_id, projects.name AS project_name,
	               collections.id AS collection_id, collections.name AS collection_name
	        FROM nfts
	        INNER JOIN collections ON collections.id = nfts.collection_id
	        INNER JOIN projects ON projects.id = collections.project_id
	        WHERE nfts.user_id = $user_id
	          AND projects.id != 15
	        ORDER BY projects.id ASC, collections.name ASC";
	$result = $conn->query($sql);
	$core = array();
	$partner = array();
	while ($row = $result->fetch_assoc()) {
		$pid     = $row['project_id'];
		$is_core = ($pid >= 1 && $pid <= 7);
		if ($is_core) {
			if (!isset($core[$pid])) $core[$pid] = array('name' => $row['project_name'], 'group' => 'core', 'collections' => array());
			$core[$pid]['collections'][] = array('id' => $row['collection_id'], 'name' => $row['collection_name']);
		} else {
			if (!isset($partner[$pid])) $partner[$pid] = array('name' => $row['project_name'], 'group' => 'partner', 'collections' => array());
			$partner[$pid]['collections'][] = array('id' => $row['collection_id'], 'name' => $row['collection_name']);
		}
	}
	uasort($partner, function($a, $b) { return strcmp($a['name'], $b['name']); });
	return $core + $partner;
}

// Get eligible NFTs for enlistment: owned by user, not already a soldier, not on mission
function getEligibleEnlistNFTs($conn, $realm_id, $project_id=0, $collection_id=0) {
	if (!isset($_SESSION['userData']['user_id'])) return array();
	$user_id       = intval($_SESSION['userData']['user_id']);
	$project_id    = intval($project_id);
	$collection_id = intval($collection_id);
	$where = "nfts.user_id = $user_id
	          AND nfts.id NOT IN (SELECT nft_id FROM soldiers WHERE dead IS NULL AND active = 1)";
	if ($project_id)    $where .= " AND projects.id = $project_id";
	if ($collection_id) $where .= " AND nfts.collection_id = $collection_id";
	$sql = "SELECT nfts.id AS nft_id, nfts.name AS nft_name, nfts.ipfs, nfts.collection_id,
	               collections.name AS collection_name,
	               projects.id AS project_id, projects.name AS project_name
	        FROM nfts
	        INNER JOIN collections ON collections.id = nfts.collection_id
	        INNER JOIN projects ON projects.id = collections.project_id
	        WHERE $where
	        ORDER BY collections.name ASC, nfts.name ASC";
	$result = $conn->query($sql);
	$nfts = array();
	while ($row = $result->fetch_assoc()) $nfts[] = $row;
	return $nfts;
}

/// Lazy training: mark trained=1 for soldiers in one realm that have completed training (called on modal view)
function updateSoldierTraining($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$hours = getBarracksTrainingHours($conn, $realm_id);
	if ($hours == 0) return; // level 0, training not possible
	$conn->query("UPDATE soldiers SET trained = 1 WHERE realm_id = $realm_id AND trained = 0 AND dead IS NULL AND DATE_ADD(date_created, INTERVAL $hours HOUR) <= NOW()");
}

// Deactivate soldiers whose NFT is no longer owned by the realm's user (called after verifyNFTs).
// Returns equipped gear to the realm owner's inventory, then soft-deletes the soldier (active=0).
// The soldier record is preserved so the original owner can re-enlist the same NFT if it returns.
function verifyRealmSoldiers($conn) {
	$sql = "SELECT soldiers.id, soldiers.weapon_id, soldiers.armor_id, realms.user_id AS realm_user_id
	        FROM soldiers
	        INNER JOIN realms ON realms.id = soldiers.realm_id
	        INNER JOIN nfts ON nfts.id = soldiers.nft_id
	        WHERE nfts.user_id != realms.user_id AND soldiers.active = 1";
	$result = $conn->query($sql);
	while ($row = $result->fetch_assoc()) {
		$sid     = intval($row['id']);
		$user_id = intval($row['realm_user_id']);
		if (intval($row['weapon_id']) > 0) updateGear($conn, $user_id, 'weapon', intval($row['weapon_id']), 1);
		if (intval($row['armor_id'])  > 0) updateGear($conn, $user_id, 'armor',  intval($row['armor_id']),  1);
		$conn->query("UPDATE soldiers SET active = 0, location = 1, weapon_id = 0, armor_id = 0 WHERE id = $sid LIMIT 1");
	}
}

// ── CRYPT ──────────────────────────────────────────────────
// Resurrection duration in hours: (11 - level) days, capped at level 10. Fast Forward halves it.
function getCryptResurrectionHours($conn, $realm_id) {
	$realm_id    = intval($realm_id);
	$crypt_level = min(intval(getRealmLocationLevel($conn, $realm_id, 6)), 10);
	$hours       = (11 - $crypt_level) * 24;
	if (hasLocationFastForward($conn, $realm_id, 6)) $hours = $hours / 2;
	return $hours;
}

function getCryptSoldiers($conn, $realm_id) {
	$realm_id  = intval($realm_id);
	$res_hours = getCryptResurrectionHours($conn, $realm_id);
	$sql = "SELECT soldiers.id AS soldier_id, soldiers.nft_id, soldiers.dead, soldiers.weapon_id, soldiers.armor_id,
	               nfts.name AS nft_name, nfts.ipfs, nfts.collection_id, projects.id AS project_id,
	               DATE_ADD(soldiers.dead, INTERVAL $res_hours HOUR) AS ready_at,
	               (DATE_ADD(soldiers.dead, INTERVAL $res_hours HOUR) <= NOW()) AS eligible,
	               weapons.name AS weapon_name, weapons.level AS weapon_level,
	               armor.name AS armor_name, armor.level AS armor_level
	        FROM soldiers
	        INNER JOIN nfts ON nfts.id = soldiers.nft_id
	        INNER JOIN collections ON collections.id = nfts.collection_id
	        INNER JOIN projects ON projects.id = collections.project_id
	        LEFT JOIN weapons ON weapons.id = soldiers.weapon_id
	        LEFT JOIN armor ON armor.id = soldiers.armor_id
	        WHERE soldiers.realm_id = $realm_id AND soldiers.dead IS NOT NULL AND soldiers.active = 1
	        ORDER BY eligible DESC, COALESCE(weapons.level,0) + COALESCE(armor.level,0) DESC, soldiers.dead ASC";
	$result = $conn->query($sql);
	$soldiers = array();
	while ($row = $result->fetch_assoc()) $soldiers[] = $row;
	return $soldiers;
}

// Resurrect all eligible soldiers (dead timer expired)
function resurrectSoldiers($conn, $realm_id) {
	$realm_id  = intval($realm_id);
	$res_hours = getCryptResurrectionHours($conn, $realm_id);
	// Set location=1 (reserve), trained=1 (already trained), clear dead timestamp
	$conn->query("UPDATE soldiers SET dead = NULL, location = 1, trained = 1 WHERE realm_id = $realm_id AND dead IS NOT NULL AND active = 1 AND DATE_ADD(dead, INTERVAL $res_hours HOUR) <= NOW()");
}

// ── TOWER ──────────────────────────────────────────────────
function getTowerGarrison($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$sql = "SELECT soldiers.id AS soldier_id, soldiers.nft_id, soldiers.weapon_id, soldiers.armor_id,
	               nfts.name AS nft_name, nfts.ipfs, nfts.collection_id, projects.id AS project_id,
	               weapons.name AS weapon_name, weapons.level AS weapon_level,
	               armor.name AS armor_name, armor.level AS armor_level
	        FROM soldiers
	        INNER JOIN nfts ON nfts.id = soldiers.nft_id
	        INNER JOIN collections ON collections.id = nfts.collection_id
	        INNER JOIN projects ON projects.id = collections.project_id
	        LEFT JOIN weapons ON weapons.id = soldiers.weapon_id
	        LEFT JOIN armor ON armor.id = soldiers.armor_id
	        WHERE soldiers.realm_id = $realm_id AND soldiers.location = 2 AND soldiers.dead IS NULL AND soldiers.active = 1
	        ORDER BY COALESCE(weapons.level,0) + COALESCE(armor.level,0) DESC, soldiers.id ASC";
	$result = $conn->query($sql);
	$garrison = array();
	while ($row = $result->fetch_assoc()) $garrison[] = $row;
	return $garrison;
}

function assignToTower($conn, $soldier_id, $realm_id) {
	$soldier_id = intval($soldier_id);
	$realm_id   = intval($realm_id);
	// Max 10 in tower
	if (count(getTowerGarrison($conn, $realm_id)) >= 10) return false;
	// Reserved soldiers may not support tower
	$reserved = getReservedSoldierIds($conn, $realm_id);
	if (in_array($soldier_id, $reserved)) return false;
	// Must be trained, in reserve, and alive
	$conn->query("UPDATE soldiers SET location = 2 WHERE id = $soldier_id AND realm_id = $realm_id AND location = 1 AND trained = 1 AND dead IS NULL LIMIT 1");
	return true;
}

function removeFromTower($conn, $soldier_id, $realm_id) {
	$soldier_id = intval($soldier_id);
	$realm_id   = intval($realm_id);
	$conn->query("UPDATE soldiers SET location = 1 WHERE id = $soldier_id AND realm_id = $realm_id AND location = 2 AND dead IS NULL LIMIT 1");
}

function equipSoldierWeapon($conn, $soldier_id, $realm_id, $weapon_id) {
	$soldier_id = intval($soldier_id);
	$realm_id   = intval($realm_id);
	$weapon_id  = intval($weapon_id);
	$conn->query("UPDATE soldiers SET weapon_id = $weapon_id WHERE id = $soldier_id AND realm_id = $realm_id AND dead IS NULL LIMIT 1");
}

function equipSoldierArmor($conn, $soldier_id, $realm_id, $armor_id) {
	$soldier_id = intval($soldier_id);
	$realm_id   = intval($realm_id);
	$armor_id   = intval($armor_id);
	$conn->query("UPDATE soldiers SET armor_id = $armor_id WHERE id = $soldier_id AND realm_id = $realm_id AND dead IS NULL LIMIT 1");
}

// ── MINE ───────────────────────────────────────────────────
/*
 * THE MINE RATE, in one place.
 *
 * It was `$level * 100` written out three times -- the display in
 * getMineInfo(), the nightly credit in processMineRewards(), and the
 * level table in ajax/get-mine.php -- so the number a player was shown
 * and the number they were paid were two separate constants that
 * happened to agree.
 *
 * IT IS NOW x1000, raised with the daily ladder rather than after it.
 * getRewardTiers() went up 100x; left alone, a free daily click would
 * have out-earned a fully upgraded Mine by ten to one, and the Mine is
 * the thing a Realm is built to own. At this rate a Level 10 Mine makes
 * 10,000 CARBON a night = 700 DIAMOND a week = 4,200 core points, which
 * is exactly what a perfect week of dailies buys. See getRewardTiers()
 * for the whole calculation.
 *
 * UPGRADE COSTS WERE NOT TOUCHED. They are still `next level x 100`, so
 * every point anybody has already banked buys exactly what it bought
 * yesterday. Raising earn rates is generosity; raising costs would have
 * quietly devalued every balance on the platform.
 */
function getMineRate($level) {
	return intval($level) * 1000;
}

function getMineInfo($conn, $realm_id) {
	$realm_id   = intval($realm_id);
	$mine_level = intval(getRealmLocationLevel($conn, $realm_id, 7));
	$nightly    = getMineRate($mine_level);
	$r = $conn->query("SELECT user_id FROM realms WHERE id = $realm_id LIMIT 1");
	$carbon = 0;
	if ($r && $r->num_rows > 0) {
		$carbon = intval(getCurrentBalance($conn, $r->fetch_assoc()['user_id'], 15));
	}
	return array('mine_level' => $mine_level, 'nightly' => $nightly, 'carbon' => $carbon);
}

// ── FACTORY ────────────────────────────────────────────────
function getFactoryInfo($conn, $realm_id) {
	$realm_id      = intval($realm_id);
	$factory_level = intval(getRealmLocationLevel($conn, $realm_id, 5));
	return array('factory_level' => $factory_level, 'drops_per_night' => $factory_level);
}

// ── ARMORY ─────────────────────────────────────────────────
function getArmoryDropsPerNight($level) {
	// Returns max possible drops for display purposes; actual nightly count is rand(1, min(10, level))
	if ($level <= 0) return 0;
	return min(10, $level);
}

function getArmoryInfo($conn, $realm_id) {
	$realm_id     = intval($realm_id);
	$armory_level = intval(getRealmLocationLevel($conn, $realm_id, 2));
	$drops        = getArmoryDropsPerNight($armory_level);
	$all_soldiers = getBarracksSoldiers($conn, $realm_id);
	$soldiers     = array_values(array_filter($all_soldiers, function($s) { return intval($s['trained']) == 1 && intval($s['location']) == 1; }));
	$r = $conn->query("SELECT user_id FROM realms WHERE id = $realm_id LIMIT 1");
	$inventory    = array();
	if ($r && $r->num_rows > 0) $inventory = getGearInventory($conn, intval($r->fetch_assoc()['user_id']));
	return array('armory_level' => $armory_level, 'drops_per_night' => $drops, 'soldiers' => $soldiers, 'inventory' => $inventory);
}

// Roll a weapon/armor tier (1-10) based on armory level
function rollArmoryTier($level) {
	$roll = rand(1, 100);
	if ($level <= 2) {
		// T1:55 T2:30 T3:15
		if ($roll <= 55) return 1;
		if ($roll <= 85) return 2;
		return 3;
	} elseif ($level <= 4) {
		// T1:35 T2:30 T3:20 T4:10 T5:5
		if ($roll <= 35) return 1;
		if ($roll <= 65) return 2;
		if ($roll <= 85) return 3;
		if ($roll <= 95) return 4;
		return 5;
	} elseif ($level <= 6) {
		// T1:15 T2:18 T3:20 T4:18 T5:15 T6:8 T7:5 T8:1
		if ($roll <= 15) return 1;
		if ($roll <= 33) return 2;
		if ($roll <= 53) return 3;
		if ($roll <= 71) return 4;
		if ($roll <= 86) return 5;
		if ($roll <= 94) return 6;
		if ($roll <= 99) return 7;
		return 8;
	} elseif ($level <= 8) {
		// T1:8 T2:10 T3:14 T4:16 T5:18 T6:16 T7:10 T8:5 T9:2 T10:1
		if ($roll <= 8)  return 1;
		if ($roll <= 18) return 2;
		if ($roll <= 32) return 3;
		if ($roll <= 48) return 4;
		if ($roll <= 66) return 5;
		if ($roll <= 82) return 6;
		if ($roll <= 92) return 7;
		if ($roll <= 97) return 8;
		if ($roll <= 99) return 9;
		return 10;
	} else { // level 9+ (handles 10, 11, 12, ...)
		// T1:5 T2:8 T3:12 T4:15 T5:20 T6:18 T7:12 T8:6 T9:3 T10:1
		if ($roll <= 5)  return 1;
		if ($roll <= 13) return 2;
		if ($roll <= 25) return 3;
		if ($roll <= 40) return 4;
		if ($roll <= 60) return 5;
		if ($roll <= 78) return 6;
		if ($roll <= 90) return 7;
		if ($roll <= 96) return 8;
		if ($roll <= 99) return 9;
		return 10;
	}
}

// ── GEAR INVENTORY ─────────────────────────────────────────
function getCurrentGear($conn, $user_id, $type, $item_id) {
	$user_id = intval($user_id);
	$item_id = intval($item_id);
	$type    = mysqli_real_escape_string($conn, $type);
	$result  = $conn->query("SELECT COALESCE(SUM(quantity), 0) AS total FROM gear WHERE user_id = $user_id AND type = '$type' AND item_id = $item_id");
	if ($result) return intval($result->fetch_assoc()['total']);
	return 0;
}

function updateGear($conn, $user_id, $type, $item_id, $delta) {
	$user_id = intval($user_id);
	$item_id = intval($item_id);
	$delta   = intval($delta);
	$type    = mysqli_real_escape_string($conn, $type);
	// Collapse duplicate rows: sum all quantities into the lowest-id row, delete the rest
	$agg = $conn->query("SELECT MIN(id) AS keep_id, COALESCE(SUM(quantity), 0) AS total FROM gear WHERE user_id = $user_id AND type = '$type' AND item_id = $item_id");
	if ($agg && ($row = $agg->fetch_assoc()) && $row['keep_id'] !== null) {
		$new_qty = max(0, intval($row['total']) + $delta);
		$keep_id = intval($row['keep_id']);
		$conn->query("UPDATE gear SET quantity = $new_qty WHERE id = $keep_id");
		$conn->query("DELETE FROM gear WHERE user_id = $user_id AND type = '$type' AND item_id = $item_id AND id != $keep_id");
	} else if ($delta > 0) {
		$conn->query("INSERT INTO gear (user_id, type, item_id, quantity) VALUES ($user_id, '$type', $item_id, $delta)");
	}
}

function getGearInventory($conn, $user_id) {
	$user_id = intval($user_id);
	$result  = $conn->query("
		SELECT g.type, g.item_id, g.quantity,
		       w.name AS weapon_name, w.level AS weapon_level,
		       a.name AS armor_name, a.level AS armor_level
		FROM gear g
		LEFT JOIN weapons w ON g.type = 'weapon' AND w.id = g.item_id
		LEFT JOIN armor a ON g.type = 'armor' AND a.id = g.item_id
		WHERE g.user_id = $user_id AND g.quantity > 0
		ORDER BY g.type ASC, COALESCE(w.level, a.level) DESC
	");
	$inventory = array();
	if ($result) while ($row = $result->fetch_assoc()) $inventory[] = $row;
	return $inventory;
}

// Equip a gear item from inventory to a soldier; returns current gear to inventory
// Equip gear from inventory to a reserve (location=1) soldier; returns displaced gear to inventory
function equipGear($conn, $soldier_id, $realm_id, $item_id, $is_weapon) {
	$soldier_id = intval($soldier_id);
	$realm_id   = intval($realm_id);
	$item_id    = intval($item_id);
	$r = $conn->query("SELECT user_id FROM realms WHERE id = $realm_id LIMIT 1");
	if (!$r || $r->num_rows == 0) return false;
	$user_id = intval($r->fetch_assoc()['user_id']);
	$type    = $is_weapon ? 'weapon' : 'armor';
	$col     = $is_weapon ? 'weapon_id' : 'armor_id';
	if (getCurrentGear($conn, $user_id, $type, $item_id) < 1) return false;
	// Allow equipping to reserve (1) and tower-garrisoned (2) soldiers -
	// raiding soldiers (3) keep their loadout until the raid resolves
	$s = $conn->query("SELECT $col FROM soldiers WHERE id = $soldier_id AND realm_id = $realm_id AND location IN (1, 2) AND dead IS NULL AND active = 1 LIMIT 1");
	if (!$s || $s->num_rows == 0) return false;
	$current_gear_id = intval($s->fetch_assoc()[$col]);
	if ($current_gear_id > 0) updateGear($conn, $user_id, $type, $current_gear_id, 1);
	updateGear($conn, $user_id, $type, $item_id, -1);
	$cnt_col  = $is_weapon ? 'weapon_count' : 'armor_count';
	$lr_table = $is_weapon ? 'weapons' : 'armor';
	$lr       = $conn->query("SELECT level FROM $lr_table WHERE id = $item_id LIMIT 1");
	$gear_lvl = ($lr && $lr->num_rows > 0) ? intval($lr->fetch_assoc()['level']) : 1;
	$conn->query("UPDATE soldiers SET $col = $item_id, $cnt_col = $gear_lvl WHERE id = $soldier_id AND realm_id = $realm_id LIMIT 1");
	return true;
}

// Unequip gear from a reserve (1) or tower-garrisoned (2) soldier and return
// it to inventory (mirrors equipGear's eligibility)
function unequipGear($conn, $soldier_id, $realm_id, $is_weapon) {
	$soldier_id = intval($soldier_id);
	$realm_id   = intval($realm_id);
	$r = $conn->query("SELECT user_id FROM realms WHERE id = $realm_id LIMIT 1");
	if (!$r || $r->num_rows == 0) return false;
	$user_id = intval($r->fetch_assoc()['user_id']);
	$type    = $is_weapon ? 'weapon' : 'armor';
	$col     = $is_weapon ? 'weapon_id' : 'armor_id';
	$s = $conn->query("SELECT $col FROM soldiers WHERE id = $soldier_id AND realm_id = $realm_id AND location IN (1, 2) AND dead IS NULL AND active = 1 LIMIT 1");
	if (!$s || $s->num_rows == 0) return false;
	$gear_id = intval($s->fetch_assoc()[$col]);
	if ($gear_id == 0) return false;
	$cnt_col = $is_weapon ? 'weapon_count' : 'armor_count';
	updateGear($conn, $user_id, $type, $gear_id, 1);
	$conn->query("UPDATE soldiers SET $col = 0, $cnt_col = 0 WHERE id = $soldier_id AND realm_id = $realm_id LIMIT 1");
	return true;
}

// Auto-equip inventory gear to reserve AND tower-garrisoned soldiers, best
// gear first, upgrading weakest slots. Garrison is included so defenders get
// gear upgrades without the pointless unassign-from-tower / auto-equip /
// reassign dance (location 1 = reserve, 2 = tower; raiding soldiers (3) keep
// their loadout until they return).
function autoEquipReserve($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$r = $conn->query("SELECT user_id FROM realms WHERE id = $realm_id LIMIT 1");
	if (!$r || $r->num_rows == 0) return array('equipped' => 0, 'stripped' => 0);
	$user_id = intval($r->fetch_assoc()['user_id']);
	$equipped = 0;
	$stripped = 0;
	foreach (array('weapon', 'armor') as $type) {
		$col   = $type === 'weapon' ? 'weapon_id' : 'armor_id';
		$table = $type === 'weapon' ? 'weapons' : 'armor';
		// Snapshot inventory best-to-worst
		$inv_result = $conn->query("SELECT g.item_id, $table.level FROM gear g INNER JOIN $table ON $table.id = g.item_id WHERE g.user_id = $user_id AND g.type = '$type' AND g.quantity > 0 ORDER BY $table.level DESC");
		if (!$inv_result) continue;
		$inv_items = array();
		while ($row = $inv_result->fetch_assoc()) $inv_items[] = $row;
		foreach ($inv_items as $gear) {
			$gear_id    = intval($gear['item_id']);
			$gear_level = intval($gear['level']);
			// Equip as many copies as available to trained soldiers that would benefit
			while (getCurrentGear($conn, $user_id, $type, $gear_id) > 0) {
				$target = $conn->query("SELECT soldiers.id AS soldier_id, COALESCE($table.level, 0) AS current_level FROM soldiers LEFT JOIN $table ON $table.id = soldiers.$col WHERE soldiers.realm_id = $realm_id AND soldiers.location IN (1, 2) AND soldiers.trained = 1 AND soldiers.dead IS NULL AND soldiers.active = 1 AND COALESCE($table.level, 0) < $gear_level ORDER BY COALESCE($table.level, 0) ASC, soldiers.date_created ASC LIMIT 1");
				if (!$target || $target->num_rows == 0) break;
				$trow = $target->fetch_assoc();
				if (equipGear($conn, intval($trow['soldier_id']), $realm_id, $gear_id, $type === 'weapon')) {
					$equipped++;
					if (intval($trow['current_level']) > 0) $stripped++;
				}
			}
		}
	}
	return array('equipped' => $equipped, 'stripped' => $stripped);
}

// ── REALM LOG ──────────────────────────────────────────────
// Nightly: write CARBON generation to realms_logs for all realms
function processMineRewards($conn) {
	$result = $conn->query("SELECT id FROM realms");
	while ($row = $result->fetch_assoc()) {
		$realm_id   = intval($row['id']);
		$mine_level = intval(getRealmLocationLevel($conn, $realm_id, 7));
		if ($mine_level == 0) continue;
		$amount = getMineRate($mine_level);
		$conn->query("INSERT INTO realms_logs (realm_id, type, item_id, quantity, claimed) VALUES ($realm_id, 'carbon', 0, $amount, 0)");
	}
}

// Factory drop odds scale linearly from DB baseline (level 1) toward level 10 targets.
// Rare items gain pp; Random Reward (worst item) absorbs all reductions.
// Total always sums to 100.
function getFactoryOdds($factory_level) {
	$level = max(1, min(10, intval($factory_level)));
	$t     = ($level - 1) / 9.0; // 0.0 at level 1, 1.0 at level 10
	$id1 = (int) round(5  + $t * 10); // 5%  → 15%
	$id6 = (int) round(5  + $t * 10); // 5%  → 15%
	$id2 = (int) round(10 + $t * 5);  // 10% → 15%
	$id4 = (int) round(20 - $t * 5);  // 20% → 15%
	$id5 = (int) round(20 - $t * 5);  // 20% → 15%
	$id3 = 15;
	$id7 = 100 - ($id1 + $id6 + $id2 + $id4 + $id5 + $id3); // 25% → 10%, absorbs rounding
	return array(7=>$id7, 4=>$id4, 5=>$id5, 3=>$id3, 2=>$id2, 1=>$id1, 6=>$id6);
}

// Nightly: write consumable drops to realms_logs for all realms using level-based rarity rates
function processFactoryDrops($conn) {
	$result = $conn->query("SELECT id FROM realms");
	while ($row = $result->fetch_assoc()) {
		$realm_id      = intval($row['id']);
		$factory_level = intval(getRealmLocationLevel($conn, $realm_id, 5));
		if ($factory_level == 0) continue;
		$odds   = getFactoryOdds($factory_level);
		$ranges = array();
		$cursor = 1;
		foreach ($odds as $cid => $pct) {
			$ranges[$cid] = array($cursor, $cursor + $pct - 1);
			$cursor += $pct;
		}
		$drops = array();
		for ($i = 0; $i < $factory_level; $i++) {
			$random = rand(1, 100);
			foreach ($ranges as $cid => $range) {
				if ($random >= $range[0] && $random <= $range[1]) {
					$drops[$cid] = ($drops[$cid] ?? 0) + 1;
					break;
				}
			}
		}
		foreach ($drops as $consumable_id => $qty) {
			$cid = intval($consumable_id);
			$conn->query("INSERT INTO realms_logs (realm_id, type, item_id, quantity, claimed) VALUES ($realm_id, 'consumable', $cid, $qty, 0)");
		}
	}
}

// Nightly: write gear drops to realms_logs for all realms
function processArmoryDrops($conn) {
	$result = $conn->query("SELECT id FROM realms");
	while ($row = $result->fetch_assoc()) {
		$realm_id     = intval($row['id']);
		$armory_level = intval(getRealmLocationLevel($conn, $realm_id, 2));
		if ($armory_level == 0) continue;
		$drops_per_night = ($armory_level <= 1) ? 1 : rand(1, min(10, $armory_level));
		for ($i = 0; $i < $drops_per_night; $i++) {
			$is_weapon = ($i % 2 == 0);
			$tier = rollArmoryTier($armory_level);
			$table = $is_weapon ? 'weapons' : 'armor';
			$type  = $is_weapon ? 'weapon' : 'armor';
			$r = $conn->query("SELECT id FROM $table WHERE level = $tier LIMIT 1");
			if (!$r || $r->num_rows == 0) continue;
			$gear_id = intval($r->fetch_assoc()['id']);
			$conn->query("INSERT INTO realms_logs (realm_id, type, item_id, quantity, claimed) VALUES ($realm_id, '$type', $gear_id, 1, 0)");
		}
	}
}

// Get all unclaimed log entries for a realm with item names/levels joined
function getUnclaimedRealmLogs($conn, $realm_id, $types = array()) {
	$realm_id    = intval($realm_id);
	$type_filter = '';
	if (!empty($types)) {
		$escaped     = array_map(function($t) use ($conn) { return "'" . $conn->real_escape_string($t) . "'"; }, $types);
		$type_filter = " AND rl.type IN (" . implode(',', $escaped) . ")";
	}
	$result = $conn->query("
		SELECT rl.id, rl.type, rl.item_id, rl.quantity, rl.created_date,
		       w.name AS weapon_name, w.level AS weapon_level,
		       a.name AS armor_name, a.level AS armor_level,
		       c.name AS consumable_name
		FROM realms_logs rl
		LEFT JOIN weapons w ON rl.type = 'weapon' AND w.id = rl.item_id
		LEFT JOIN armor a ON rl.type = 'armor' AND a.id = rl.item_id
		LEFT JOIN consumables c ON rl.type = 'consumable' AND c.id = rl.item_id
		WHERE rl.realm_id = $realm_id AND rl.claimed = 0$type_filter
		ORDER BY rl.created_date ASC
	");
	$logs = array();
	if ($result) while ($row = $result->fetch_assoc()) $logs[] = $row;
	return $logs;
}

// Claim unclaimed log entries for a realm, optionally scoped to specific types
function claimRealmLogs($conn, $realm_id, $types = array()) {
	$realm_id = intval($realm_id);
	$r = $conn->query("SELECT user_id FROM realms WHERE id = $realm_id LIMIT 1");
	if (!$r || $r->num_rows == 0) return false;
	$user_id = intval($r->fetch_assoc()['user_id']);
	$logs = getUnclaimedRealmLogs($conn, $realm_id, $types);
	if (empty($logs)) return false;
	foreach ($logs as $log) {
		$item_id = intval($log['item_id']);
		$qty     = intval($log['quantity']);
		switch ($log['type']) {
			case 'carbon':
				updateBalance($conn, $user_id, 15, $qty);
				logCredit($conn, $user_id, $qty, 15);
				break;
			case 'consumable':
				updateAmount($conn, $user_id, $item_id, $qty);
				break;
			case 'weapon':
				updateGear($conn, $user_id, 'weapon', $item_id, $qty);
				break;
			case 'armor':
				updateGear($conn, $user_id, 'armor', $item_id, $qty);
				break;
		}
	}
	$type_filter = '';
	if (!empty($types)) {
		$escaped     = array_map(function($t) use ($conn) { return "'" . $conn->real_escape_string($t) . "'"; }, $types);
		$type_filter = " AND type IN (" . implode(',', $escaped) . ")";
	}
	$conn->query("UPDATE realms_logs SET claimed = 1 WHERE realm_id = $realm_id AND claimed = 0$type_filter");
	return true;
}

// ── RAID SOLDIERS ──────────────────────────────────────────
// Get trained, alive, reserve soldiers available for a new raid
function getAvailableRaiders($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$reserved = getReservedSoldierIds($conn, $realm_id);
	$exclude  = !empty($reserved) ? 'AND soldiers.id NOT IN (' . implode(',', $reserved) . ')' : '';
	$sql = "SELECT soldiers.id AS soldier_id, soldiers.nft_id, soldiers.weapon_id, soldiers.armor_id,
	               soldiers.date_created,
	               nfts.name AS nft_name, nfts.ipfs, nfts.collection_id, projects.id AS project_id,
	               weapons.name AS weapon_name, weapons.level AS weapon_level,
	               armor.name AS armor_name, armor.level AS armor_level
	        FROM soldiers
	        INNER JOIN nfts ON nfts.id = soldiers.nft_id
	        INNER JOIN collections ON collections.id = nfts.collection_id
	        INNER JOIN projects ON projects.id = collections.project_id
	        LEFT JOIN weapons ON weapons.id = soldiers.weapon_id
	        LEFT JOIN armor ON armor.id = soldiers.armor_id
	        WHERE soldiers.realm_id = $realm_id
	          AND soldiers.location = 1
	          AND soldiers.trained = 1
	          AND soldiers.active = 1
	          AND soldiers.dead IS NULL
	          $exclude
	        ORDER BY COALESCE(weapons.level,0) + COALESCE(armor.level,0) DESC";
	$result = $conn->query($sql);
	$raiders = array();
	while ($row = $result->fetch_assoc()) $raiders[] = $row;
	return $raiders;
}

// Commit soldiers to a raid (set location=3, insert raids_soldiers rows)
function commitRaidSoldiers($conn, $raid_id, $soldier_ids) {
	$raid_id = intval($raid_id);
	foreach ($soldier_ids as $sid) {
		$sid = intval($sid);
		// Verify soldier is in reserve (location=1), trained, alive
		$check = $conn->query("SELECT id, realm_id, weapon_id, armor_id FROM soldiers WHERE id = $sid AND location = 1 AND trained = 1 AND dead IS NULL AND active = 1 LIMIT 1");
		if (!$check || $check->num_rows == 0) continue;
		$srow      = $check->fetch_assoc();
		$weapon_id = intval($srow['weapon_id']);
		$armor_id  = intval($srow['armor_id']);
		$conn->query("INSERT INTO raids_soldiers (raid_id, soldier_id, side, weapon_id, armor_id, dead) VALUES ($raid_id, $sid, 'offense', $weapon_id, $armor_id, 0)");
		$conn->query("UPDATE soldiers SET location = 3 WHERE id = $sid LIMIT 1");
	}
}

// Release raid soldiers back to reserve and decrement gear durability (offense only)
function releaseRaidSoldiers($conn, $raid_id) {
	$raid_id = intval($raid_id);
	$result  = $conn->query("SELECT soldier_id, side FROM raids_soldiers WHERE raid_id = $raid_id");
	while ($row = $result->fetch_assoc()) {
		$sid  = intval($row['soldier_id']);
		$side = $row['side'];
		if ($side !== 'offense') continue;
		$sr = $conn->query("SELECT weapon_id, armor_id, weapon_count, armor_count FROM soldiers WHERE id = $sid AND location = 3 LIMIT 1");
		if (!$sr || $sr->num_rows == 0) continue;
		$s                = $sr->fetch_assoc();
		$set              = array('location = 1');
		$weapon_degraded = 0;
		$armor_degraded  = 0;
		if (intval($s['weapon_id']) > 0) {
			$wc = intval($s['weapon_count']) - 1;
			if ($wc <= 0) { $set[] = 'weapon_id = 0'; $set[] = 'weapon_count = 0'; $weapon_degraded = 1; }
			else            $set[] = "weapon_count = $wc";
		}
		if (intval($s['armor_id']) > 0) {
			$ac = intval($s['armor_count']) - 1;
			if ($ac <= 0) { $set[] = 'armor_id = 0'; $set[] = 'armor_count = 0'; $armor_degraded = 1; }
			else            $set[] = "armor_count = $ac";
		}
		$conn->query("UPDATE soldiers SET " . implode(', ', $set) . " WHERE id = $sid LIMIT 1");
		if ($weapon_degraded || $armor_degraded) {
			$conn->query("UPDATE raids_soldiers SET weapon_degraded = $weapon_degraded, armor_degraded = $armor_degraded WHERE raid_id = $raid_id AND soldier_id = $sid AND side = 'offense' LIMIT 1");
		}
	}
}

// Kill raid soldiers that fail their death roll (called from endRaid on loss)
// $armor_reduction_per_level = 5 (each armor level reduces death chance by 5%, min 5% floor)
function rollRaidSoldierDeaths($conn, $raid_id, $armor_reduction_per_level = 5) {
	$raid_id = intval($raid_id);
	$result  = $conn->query("SELECT raids_soldiers.soldier_id, soldiers.armor_id, COALESCE(armor.level, 0) AS armor_level FROM raids_soldiers INNER JOIN soldiers ON soldiers.id = raids_soldiers.soldier_id LEFT JOIN armor ON armor.id = soldiers.armor_id WHERE raids_soldiers.raid_id = $raid_id AND raids_soldiers.side = 'offense'");
	while ($row = $result->fetch_assoc()) {
		$sid           = intval($row['soldier_id']);
		$armor_level   = intval($row['armor_level']);
		$death_chance  = max(5, 70 - ($armor_level * $armor_reduction_per_level));
		if (rand(1, 100) <= $death_chance) {
			$conn->query("UPDATE soldiers SET dead = NOW(), location = 1, weapon_id = 0, armor_id = 0 WHERE id = $sid LIMIT 1");
			$conn->query("UPDATE raids_soldiers SET dead = 1 WHERE raid_id = $raid_id AND soldier_id = $sid AND side = 'offense' LIMIT 1");
		} else {
			$conn->query("UPDATE raids_soldiers SET dead = 0 WHERE raid_id = $raid_id AND soldier_id = $sid AND side = 'offense' LIMIT 1");
		}
	}
}

// Record tower garrison soldiers and optionally roll deaths (offense win only)
// $apply_deaths = false when defense wins — soldiers recorded but not killed
function rollTowerSoldierDeaths($conn, $raid_id, $defense_realm_id, $weapon_bonus_per_level = 3, $apply_deaths = true) {
	$raid_id          = intval($raid_id);
	$defense_realm_id = intval($defense_realm_id);
	// Sum of weapon levels across offense raiders only
	$wresult = $conn->query("SELECT COALESCE(SUM(COALESCE(weapons.level,0)),0) AS total_weapon_level FROM raids_soldiers INNER JOIN soldiers ON soldiers.id = raids_soldiers.soldier_id LEFT JOIN weapons ON weapons.id = soldiers.weapon_id WHERE raids_soldiers.raid_id = $raid_id AND raids_soldiers.side = 'offense'");
	$wrow         = $wresult->fetch_assoc();
	$total_weapon = intval($wrow['total_weapon_level']);

	$garrison = $conn->query("SELECT soldiers.id AS soldier_id, soldiers.weapon_id, soldiers.armor_id, COALESCE(armor.level,0) AS armor_level FROM soldiers LEFT JOIN armor ON armor.id = soldiers.armor_id WHERE soldiers.realm_id = $defense_realm_id AND soldiers.location = 2 AND soldiers.dead IS NULL AND soldiers.active = 1");
	while ($row = $garrison->fetch_assoc()) {
		$sid         = intval($row['soldier_id']);
		$weapon_id   = intval($row['weapon_id']);
		$armor_id    = intval($row['armor_id']);
		$armor_level = intval($row['armor_level']);
		$dead        = 0;
		if ($apply_deaths) {
			$death_chance = min(95, max(5, 40 + ($total_weapon * $weapon_bonus_per_level) - ($armor_level * 4)));
			$dead         = (rand(1, 100) <= $death_chance) ? 1 : 0;
			if ($dead) {
				$conn->query("UPDATE soldiers SET dead = NOW(), location = 1, weapon_id = 0, armor_id = 0 WHERE id = $sid LIMIT 1");
			}
		}
		$conn->query("INSERT INTO raids_soldiers (raid_id, soldier_id, side, weapon_id, armor_id, dead) VALUES ($raid_id, $sid, 'defense', $weapon_id, $armor_id, $dead)");
	}
}

// Render soldier death summary from raids_soldiers for a completed raid card.
// Returns array('offense' => html, 'defense' => html); empty string for a side with no deaths.
function getRaidLogsDisplay($conn, $raid_id) {
	$raid_id = intval($raid_id);
	$out = array('offense' => '', 'defense' => '');

	// Soldier deaths
	$result = $conn->query("SELECT rs.side, nfts.name AS nft_name FROM raids_soldiers rs INNER JOIN soldiers ON soldiers.id = rs.soldier_id INNER JOIN nfts ON nfts.id = soldiers.nft_id WHERE rs.raid_id = $raid_id AND rs.dead = 1 ORDER BY rs.side");
	if ($result && $result->num_rows > 0) {
		$offense = array(); $defense = array();
		while ($row = $result->fetch_assoc()) {
			if ($row['side'] === 'offense') $offense[] = $row['nft_name'];
			else $defense[] = $row['nft_name'];
		}
		foreach (array('offense' => $offense, 'defense' => $defense) as $side => $names) {
			if (empty($names)) continue;
			$count = count($names);
			$html  = "<span class='rc-pill rc-pill-loss'>-" . $count . " Soldier" . ($count > 1 ? "s" : "") . "</span>";
			foreach ($names as $name) {
				$html .= "<span class='rc-pill rc-pill-dead'>" . htmlspecialchars($name) . "</span>";
			}
			$out[$side] .= $html;
		}
	}

	// Gear degraded to destruction (offense only)
	$gresult = $conn->query("SELECT nfts.name AS nft_name, rs.weapon_degraded, rs.armor_degraded, weapons.name AS weapon_name, weapons.level AS weapon_level, armor.name AS armor_name, armor.level AS armor_level FROM raids_soldiers rs INNER JOIN soldiers ON soldiers.id = rs.soldier_id INNER JOIN nfts ON nfts.id = soldiers.nft_id LEFT JOIN weapons ON weapons.id = rs.weapon_id LEFT JOIN armor ON armor.id = rs.armor_id WHERE rs.raid_id = $raid_id AND rs.side = 'offense' AND (rs.weapon_degraded = 1 OR rs.armor_degraded = 1)");
	if ($gresult && $gresult->num_rows > 0) {
		$gear_lines = array();
		while ($row = $gresult->fetch_assoc()) {
			$pieces = array();
			if ($row['weapon_degraded'] && $row['weapon_name']) $pieces[] = "Lv" . intval($row['weapon_level']) . " " . htmlspecialchars($row['weapon_name']);
			if ($row['armor_degraded']  && $row['armor_name'])  $pieces[] = "Lv" . intval($row['armor_level'])  . " " . htmlspecialchars($row['armor_name']);
			if (!empty($pieces)) {
				$gear_lines[] = "<span class='rc-pill rc-pill-gear'>" . htmlspecialchars($row['nft_name']) . ": " . implode(', ', $pieces) . "</span>";
			}
		}
		if (!empty($gear_lines)) {
			$out['offense'] .= "<span class='rc-pill rc-pill-gear'>-" . count($gear_lines) . " Gear Degraded</span>";
			foreach ($gear_lines as $line) $out['offense'] .= $line;
		}
	}

	return $out;
}

// ── BARRACKS & TOWER SCORE FOR RAID CALCULATIONS ───────────
// Barracks score: (filled_trained_slots / deployment_cap) × 10  →  0–10
function getBarracksScore($conn, $realm_id) {
	$realm_id = intval($realm_id);
	$cap = getDeploymentCap($conn, $realm_id);
	if ($cap == 0) return 0;
	$result = $conn->query("SELECT COUNT(*) AS cnt FROM soldiers WHERE realm_id = $realm_id AND trained = 1 AND dead IS NULL AND active = 1");
	$row    = $result->fetch_assoc();
	$filled = intval($row['cnt']);
	return min(10, ($filled / $cap) * 10);
}

// Tower score: (garrison_count / 10) × 10  →  0–10
function getTowerScore($conn, $realm_id) {
	$count = count(getTowerGarrison($conn, $realm_id));
	return ($count / 10) * 10;
}

// ── AUCTIONS & RAFFLES ────────────────────────────────────────────────────────
//
// bids.status:    0 = outbid, 1 = leading, 2 = won
// tickets.status: 0 = refunded, 1 = active
//
// Normalized value is computed on-the-fly (not stored) for cross-currency comparison.

// Return a normalized weight for a project's currency used to compare bids across currencies.
// Core (id ≤ 6) = 2×, DIAMOND (id=7) = 10×, CARBON (id=15) = 0.01×, partner = 1×.
function getProjectNormalizedValue($project_id) {
	$pid = intval($project_id);
	if ($pid === 7)  return 10.0;
	if ($pid === 15) return 0.01;
	if ($pid <= 6)   return 2.0;
	return 1.0;
}

// Return all auctions (upcoming + active, not completed or canceled) with the current leading
// bid derived from the bids table.
function getActiveAuctions($conn) {
	$sql = "SELECT a.*, u.username AS creator_name, u.discord_id AS creator_discord, u.avatar AS creator_avatar,
	               b.amount AS current_bid, b.project_id AS current_bid_project_id,
	               b.user_id AS current_bidder_id,
	               p.name AS current_bid_project_name, p.currency AS current_bid_currency,
	               wu.username AS winner_name,
	               (SELECT w.address FROM wallets w WHERE w.user_id = a.winner_id AND w.blockchain_id = 1 AND w.address != '' ORDER BY w.main DESC, w.id ASC LIMIT 1) AS winner_address
	        FROM auctions a
	        INNER JOIN users u ON u.id = a.user_id
	        LEFT JOIN bids b ON b.auction_id = a.id AND b.status = 1
	        LEFT JOIN projects p ON p.id = b.project_id
	        LEFT JOIN users wu ON wu.id = a.winner_id
	        WHERE a.completed = 0 AND a.canceled = 0
	        ORDER BY a.start_date ASC, a.end_date ASC";
	$result = $conn->query($sql);
	$rows = [];
	if ($result && $result->num_rows > 0) {
		while ($row = $result->fetch_assoc()) $rows[] = $row;
	}
	return $rows;
}

// Return recent completed/canceled auctions for history display.
function getRecentAuctionHistory($conn, $limit = 20) {
	$lim = intval($limit);
	$sql = "SELECT a.id, a.title, a.image, a.asset_id, a.end_date, a.completed, a.canceled,
	               u.username AS creator_name,
	               wu.username AS winner_name
	        FROM auctions a
	        INNER JOIN users u ON u.id = a.user_id
	        LEFT JOIN users wu ON wu.id = a.winner_id
	        WHERE a.completed = 1 OR a.canceled = 1
	        ORDER BY a.end_date DESC
	        LIMIT $lim";
	$result = $conn->query($sql);
	$rows = [];
	if ($result && $result->num_rows > 0) {
		while ($row = $result->fetch_assoc()) $rows[] = $row;
	}
	return $rows;
}

// Return a single auction by id with its accepted projects (including minimums) and recent bids.
function getAuction($conn, $auction_id) {
	$aid = intval($auction_id);
	$result = $conn->query(
		"SELECT a.*, u.username AS creator_name, u.discord_id AS creator_discord, u.avatar AS creator_avatar,
		        b.id AS leading_bid_id, b.amount AS current_bid, b.project_id AS current_bid_project_id,
		        b.user_id AS current_bidder_id,
		        p.name AS current_bid_project_name, p.currency AS current_bid_currency
		 FROM auctions a
		 INNER JOIN users u ON u.id = a.user_id
		 LEFT JOIN bids b ON b.auction_id = a.id AND b.status = 1
		 LEFT JOIN projects p ON p.id = b.project_id
		 WHERE a.id = $aid LIMIT 1"
	);
	if (!$result || $result->num_rows === 0) return null;
	$auction = $result->fetch_assoc();

	// Accepted projects with minimum bids
	$pr = $conn->query(
		"SELECT ap.project_id, ap.minimum_bid, p.name, p.currency
		 FROM auctions_projects ap INNER JOIN projects p ON p.id = ap.project_id
		 WHERE ap.auction_id = $aid"
	);
	$auction['allowed_projects'] = [];
	if ($pr) { while ($row = $pr->fetch_assoc()) $auction['allowed_projects'][] = $row; }

	// Recent bids (for display)
	$br = $conn->query(
		"SELECT b.*, u.username AS bidder_name, u.discord_id AS bidder_discord, u.avatar AS bidder_avatar, p.name AS project_name, p.currency
		 FROM bids b
		 INNER JOIN users u ON u.id = b.user_id
		 INNER JOIN projects p ON p.id = b.project_id
		 WHERE b.auction_id = $aid
		 ORDER BY b.created_date DESC LIMIT 10"
	);
	$auction['bids'] = [];
	if ($br) { while ($row = $br->fetch_assoc()) $auction['bids'][] = $row; }

	return $auction;
}

// Create a new auction. $projects is array of ['project_id'=>X,'minimum_bid'=>Y].
// Returns new auction id or false on error.
function createAuction($conn, $user_id, $title, $description, $image_path, $asset_id, $start_date, $end_date, $projects, $quantity = 1) {
	$uid   = intval($user_id);
	$title = $conn->real_escape_string($title);
	$desc  = $conn->real_escape_string($description);
	$img   = $conn->real_escape_string($image_path);
	$aid   = $conn->real_escape_string($asset_id);
	$sdate = $conn->real_escape_string($start_date);
	$edate = $conn->real_escape_string($end_date);
	$qty   = max(1, intval($quantity));

	$sql = "INSERT INTO auctions (user_id, title, image, asset_id, start_date, end_date, quantity)
	        VALUES ('$uid', '$title', '$img', '$aid', '$sdate', '$edate', '$qty')";
	if (!$conn->query($sql)) return false;
	$auction_id = $conn->insert_id;

	foreach ($projects as $p) {
		$pid  = intval($p['project_id']);
		$mmin = intval($p['minimum_bid']);
		$conn->query("INSERT INTO auctions_projects (auction_id, project_id, minimum_bid) VALUES ('$auction_id', '$pid', '$mmin')");
	}
	return $auction_id;
}

// Update an existing auction. $projects is array of ['project_id'=>X,'minimum_bid'=>Y].
// Only allowed when no bids have been placed. Returns ['success'=>true] or ['success'=>false,'message'=>'...'].
function updateAuction($conn, $auction_id, $user_id, $title, $description, $image_path, $asset_id, $start_date, $end_date, $projects, $quantity = 1) {
	$aid   = intval($auction_id);
	$uid   = intval($user_id);
	$qty   = max(1, intval($quantity));

	// Verify ownership
	$ar = $conn->query("SELECT user_id, completed, canceled FROM auctions WHERE id='$aid' LIMIT 1");
	if (!$ar || !$ar->num_rows) return ['success'=>false,'message'=>'Auction not found.'];
	$row = $ar->fetch_assoc();
	if (intval($row['user_id']) !== $uid) return ['success'=>false,'message'=>'Not authorized.'];
	if ($row['completed'] || $row['canceled']) return ['success'=>false,'message'=>'Auction is already closed.'];
	if ($row['processing']) return ['success'=>false,'message'=>'Auction is in delivery tracking and cannot be edited.'];

	// Verify zero bids
	$br = $conn->query("SELECT COUNT(*) AS cnt FROM bids WHERE auction_id='$aid'");
	if ($br) { $bc = $br->fetch_assoc(); if (intval($bc['cnt']) > 0) return ['success'=>false,'message'=>'Cannot edit an auction that already has bids.']; }

	$title = $conn->real_escape_string($title);
	$desc  = $conn->real_escape_string($description);
	$aid_e = $conn->real_escape_string($asset_id);
	$sdate = $conn->real_escape_string($start_date);
	$edate = $conn->real_escape_string($end_date);

	if ($image_path !== '') {
		$img  = $conn->real_escape_string($image_path);
		$sql  = "UPDATE auctions SET title='$title', image='$img', asset_id='$aid_e', start_date='$sdate', end_date='$edate', quantity='$qty' WHERE id='$aid'";
	} else {
		$sql  = "UPDATE auctions SET title='$title', asset_id='$aid_e', start_date='$sdate', end_date='$edate', quantity='$qty' WHERE id='$aid'";
	}
	if (!$conn->query($sql)) return ['success'=>false,'message'=>'Database error updating auction.'];

	$conn->query("DELETE FROM auctions_projects WHERE auction_id='$aid'");
	foreach ($projects as $p) {
		$pid  = intval($p['project_id']);
		$mmin = intval($p['minimum_bid']);
		$conn->query("INSERT INTO auctions_projects (auction_id, project_id, minimum_bid) VALUES ('$aid', '$pid', '$mmin')");
	}
	return ['success'=>true];
}

// Place a bid on an auction. Returns ['success'=>bool,'message'=>string].
// Cross-currency comparison: new normalized value must beat current leader by 5%.
// bids.status: 0=outbid, 1=leading.
function placeBid($conn, $auction_id, $user_id, $amount, $project_id) {
	$aid = intval($auction_id);
	$uid = intval($user_id);
	$amt = floatval($amount);
	$pid = intval($project_id);

	$auction = getAuction($conn, $aid);
	if (!$auction) return ['success'=>false,'message'=>'Auction not found.'];
	if ($auction['completed'] || $auction['canceled']) return ['success'=>false,'message'=>'Auction is no longer active.'];
	if (strtotime($auction['end_date']) < time()) return ['success'=>false,'message'=>'Auction has ended.'];
	if (strtotime($auction['start_date']) > time()) return ['success'=>false,'message'=>'Auction has not started yet.'];

	// Verify project is accepted and amount meets minimum
	$accepted = array_column($auction['allowed_projects'], null, 'project_id');
	if (!isset($accepted[$pid])) return ['success'=>false,'message'=>'That currency is not accepted for this auction.'];
	$min_bid = intval($accepted[$pid]['minimum_bid']);
	if ($amt < $min_bid) return ['success'=>false,'message'=>"Minimum bid is $min_bid in that currency."];

	// Balance check
	$balance = getCurrentBalance($conn, $uid, $pid);
	if ($balance === 'false' || floatval($balance) < $amt) return ['success'=>false,'message'=>'Insufficient balance.'];

	// Cross-currency normalized comparison
	$new_norm = $amt * getProjectNormalizedValue($pid);
	$current_bidder = intval($auction['current_bidder_id']);
	if ($current_bidder) {
		$current_norm = floatval($auction['current_bid']) * getProjectNormalizedValue(intval($auction['current_bid_project_id']));
		if ($new_norm < $current_norm * 1.05) {
			$deficit = ceil(($current_norm * 1.05) / getProjectNormalizedValue($pid));
			return ['success'=>false,'message'=>'Bid must be at least ' . number_format($deficit) . ' in that currency (5% above current bid).'];
		}
		// Refund current leader
		updateBalance($conn, $current_bidder, intval($auction['current_bid_project_id']), floatval($auction['current_bid']));
		logCredit($conn, $current_bidder, floatval($auction['current_bid']), intval($auction['current_bid_project_id']));
		// Mark old bid outbid
		$old_bid_id = intval($auction['leading_bid_id']);
		$conn->query("UPDATE bids SET status=0 WHERE id='$old_bid_id'");
	}

	// Deduct and insert new leading bid
	updateBalance($conn, $uid, $pid, -$amt);
	logDebit($conn, $uid, 0, $amt, $pid);
	$conn->query("INSERT INTO bids (auction_id, user_id, amount, project_id, status) VALUES ('$aid','$uid','$amt','$pid','1')");

	return ['success'=>true,'message'=>'Bid placed successfully!'];
}

// Cancel an auction (creator only). Refunds current leader.
function cancelAuction($conn, $auction_id, $user_id) {
	$aid = intval($auction_id);
	$uid = intval($user_id);
	$auction = getAuction($conn, $aid);
	if (!$auction) return ['success'=>false,'message'=>'Auction not found.'];
	if ($auction['completed'] || $auction['canceled']) return ['success'=>false,'message'=>'Auction already closed.'];
	if ($auction['processing']) return ['success'=>false,'message'=>'A winner has been selected and NFT delivery is in progress. This auction cannot be canceled.'];
	if (intval($auction['user_id']) !== $uid) return ['success'=>false,'message'=>'Not authorized.'];

	// Refund current leader
	$current_bidder = intval($auction['current_bidder_id']);
	if ($current_bidder && $auction['current_bid'] > 0) {
		updateBalance($conn, $current_bidder, intval($auction['current_bid_project_id']), floatval($auction['current_bid']));
		logCredit($conn, $current_bidder, floatval($auction['current_bid']), intval($auction['current_bid_project_id']));
		$conn->query("UPDATE bids SET status=0 WHERE auction_id='$aid' AND status=1");
	}

	$conn->query("UPDATE auctions SET canceled=1 WHERE id='$aid'");
	return ['success'=>true,'message'=>'Auction canceled.'];
}

// Return all raffles (upcoming + active, not completed or canceled) with total ticket counts.
function getActiveRaffles($conn) {
	$sql = "SELECT r.*, u.username AS creator_name, u.discord_id AS creator_discord, u.avatar AS creator_avatar,
	               (SELECT COALESCE(SUM(t.quantity),0) FROM tickets t WHERE t.raffle_id = r.id AND t.status = 1) AS total_tickets_sold,
	               wu.username AS winner_name,
	               (SELECT w.address FROM wallets w WHERE w.user_id = r.winner_id AND w.blockchain_id = 1 AND w.address != '' ORDER BY w.main DESC, w.id ASC LIMIT 1) AS winner_address
	        FROM raffles r
	        INNER JOIN users u ON u.id = r.user_id
	        LEFT JOIN users wu ON wu.id = r.winner_id
	        WHERE r.completed = 0 AND r.canceled = 0
	        ORDER BY r.start_date ASC, r.end_date ASC";
	$result = $conn->query($sql);
	$rows = [];
	if ($result && $result->num_rows > 0) {
		while ($row = $result->fetch_assoc()) {
			// Attach lowest-cost ticket option for display
			$rid = intval($row['id']);
			$rp  = $conn->query("SELECT rp.cost, p.name AS project_name, p.currency FROM raffles_projects rp INNER JOIN projects p ON p.id = rp.project_id WHERE rp.raffle_id='$rid' ORDER BY rp.cost ASC LIMIT 1");
			$row['cheapest_ticket'] = ($rp && $rp->num_rows) ? $rp->fetch_assoc() : null;
			$rows[] = $row;
		}
	}
	return $rows;
}

// Return recent completed/canceled raffles for history display.
function getRecentRaffleHistory($conn, $limit = 20) {
	$lim = intval($limit);
	$sql = "SELECT r.id, r.title, r.image, r.asset_id, r.end_date, r.completed, r.canceled,
	               u.username AS creator_name,
	               wu.username AS winner_name
	        FROM raffles r
	        INNER JOIN users u ON u.id = r.user_id
	        LEFT JOIN users wu ON wu.id = r.winner_id
	        WHERE r.completed = 1 OR r.canceled = 1
	        ORDER BY r.end_date DESC
	        LIMIT $lim";
	$result = $conn->query($sql);
	$rows = [];
	if ($result && $result->num_rows > 0) {
		while ($row = $result->fetch_assoc()) $rows[] = $row;
	}
	return $rows;
}

// Return a single raffle with its ticket options and per-user ticket count.
function getRaffle($conn, $raffle_id) {
	$rid = intval($raffle_id);
	$result = $conn->query(
		"SELECT r.*, u.username AS creator_name, u.discord_id AS creator_discord, u.avatar AS creator_avatar
		 FROM raffles r
		 INNER JOIN users u ON u.id = r.user_id
		 WHERE r.id = $rid LIMIT 1"
	);
	if (!$result || $result->num_rows === 0) return null;
	$raffle = $result->fetch_assoc();

	// Ticket options (one per accepted currency)
	$rp = $conn->query(
		"SELECT rp.id, rp.project_id, rp.cost, p.name AS project_name, p.currency
		 FROM raffles_projects rp INNER JOIN projects p ON p.id = rp.project_id
		 WHERE rp.raffle_id='$rid' ORDER BY rp.cost ASC"
	);
	$raffle['ticket_options'] = [];
	if ($rp) { while ($row = $rp->fetch_assoc()) $raffle['ticket_options'][] = $row; }

	// Total tickets sold (active only)
	$tr = $conn->query("SELECT SUM(quantity) AS total FROM tickets WHERE raffle_id='$rid' AND status=1");
	$raffle['total_tickets_sold'] = $tr ? intval($tr->fetch_assoc()['total']) : 0;

	// Per-user ticket count for session user
	$raffle['user_tickets'] = 0;
	if (isset($_SESSION['userData']['user_id'])) {
		$sess_uid = intval($_SESSION['userData']['user_id']);
		$ur = $conn->query("SELECT SUM(quantity) AS qty FROM tickets WHERE raffle_id='$rid' AND user_id='$sess_uid' AND status=1");
		if ($ur) $raffle['user_tickets'] = intval($ur->fetch_assoc()['qty']);
	}
	return $raffle;
}

// Create a new raffle. $ticket_options is array of ['project_id'=>X,'cost'=>Y].
// Returns new raffle id or false on error.
function createRaffle($conn, $user_id, $title, $description, $image_path, $asset_id, $start_date, $end_date, $ticket_options, $quantity = 1, $ticket_minimum = 1) {
	$uid   = intval($user_id);
	$title = $conn->real_escape_string($title);
	$desc  = $conn->real_escape_string($description);
	$img   = $conn->real_escape_string($image_path);
	$aid   = $conn->real_escape_string($asset_id);
	$sdate = $conn->real_escape_string($start_date);
	$edate = $conn->real_escape_string($end_date);
	$qty   = max(1, intval($quantity));
	$tmin  = max(1, intval($ticket_minimum));

	$sql = "INSERT INTO raffles (user_id, title, image, asset_id, start_date, end_date, quantity, ticket_minimum)
	        VALUES ('$uid', '$title', '$img', '$aid', '$sdate', '$edate', '$qty', '$tmin')";
	if (!$conn->query($sql)) return false;
	$raffle_id = $conn->insert_id;

	foreach ($ticket_options as $opt) {
		$pid  = intval($opt['project_id']);
		$cost = intval($opt['cost']);
		$conn->query("INSERT INTO raffles_projects (raffle_id, project_id, cost) VALUES ('$raffle_id','$pid','$cost')");
	}
	return $raffle_id;
}

// Update an existing raffle. $ticket_options is array of ['project_id'=>X,'cost'=>Y].
// Only allowed when no active tickets have been sold. Returns ['success'=>true] or ['success'=>false,'message'=>'...'].
function updateRaffle($conn, $raffle_id, $user_id, $title, $description, $image_path, $asset_id, $start_date, $end_date, $ticket_options, $quantity = 1, $ticket_minimum = 1) {
	$rid  = intval($raffle_id);
	$uid  = intval($user_id);
	$qty  = max(1, intval($quantity));
	$tmin = max(1, intval($ticket_minimum));

	// Verify ownership
	$rr = $conn->query("SELECT user_id, completed, canceled FROM raffles WHERE id='$rid' LIMIT 1");
	if (!$rr || !$rr->num_rows) return ['success'=>false,'message'=>'Raffle not found.'];
	$row = $rr->fetch_assoc();
	if (intval($row['user_id']) !== $uid) return ['success'=>false,'message'=>'Not authorized.'];
	if ($row['completed'] || $row['canceled']) return ['success'=>false,'message'=>'Raffle is already closed.'];
	if ($row['processing']) return ['success'=>false,'message'=>'Raffle is in delivery tracking and cannot be edited.'];

	// Verify zero active tickets
	$tr = $conn->query("SELECT SUM(quantity) AS qty FROM tickets WHERE raffle_id='$rid' AND status=1");
	if ($tr) { $tc = $tr->fetch_assoc(); if (intval($tc['qty']) > 0) return ['success'=>false,'message'=>'Cannot edit a raffle that already has tickets sold.']; }

	$title = $conn->real_escape_string($title);
	$desc  = $conn->real_escape_string($description);
	$aid   = $conn->real_escape_string($asset_id);
	$sdate = $conn->real_escape_string($start_date);
	$edate = $conn->real_escape_string($end_date);

	if ($image_path !== '') {
		$img  = $conn->real_escape_string($image_path);
		$sql  = "UPDATE raffles SET title='$title', image='$img', asset_id='$aid', start_date='$sdate', end_date='$edate', quantity='$qty', ticket_minimum='$tmin' WHERE id='$rid'";
	} else {
		$sql  = "UPDATE raffles SET title='$title', asset_id='$aid', start_date='$sdate', end_date='$edate', quantity='$qty', ticket_minimum='$tmin' WHERE id='$rid'";
	}
	if (!$conn->query($sql)) return ['success'=>false,'message'=>'Database error updating raffle.'];

	$conn->query("DELETE FROM raffles_projects WHERE raffle_id='$rid'");
	foreach ($ticket_options as $opt) {
		$pid  = intval($opt['project_id']);
		$cost = intval($opt['cost']);
		$conn->query("INSERT INTO raffles_projects (raffle_id, project_id, cost) VALUES ('$rid','$pid','$cost')");
	}
	return ['success'=>true];
}

// Purchase raffle tickets. $project_id selects which currency to pay with.
// Returns ['success'=>bool,'message'=>string].
function buyRaffleTickets($conn, $raffle_id, $user_id, $project_id, $quantity) {
	$rid = intval($raffle_id);
	$uid = intval($user_id);
	$pid = intval($project_id);
	$qty = max(1, intval($quantity));

	$raffle = getRaffle($conn, $rid);
	if (!$raffle) return ['success'=>false,'message'=>'Raffle not found.'];
	if ($raffle['completed'] || $raffle['canceled']) return ['success'=>false,'message'=>'Raffle is no longer active.'];
	if (strtotime($raffle['end_date']) < time()) return ['success'=>false,'message'=>'Raffle has ended.'];
	if (strtotime($raffle['start_date']) > time()) return ['success'=>false,'message'=>'Raffle has not started yet.'];

	// Verify currency is accepted and get cost
	$option = null;
	foreach ($raffle['ticket_options'] as $opt) {
		if (intval($opt['project_id']) === $pid) { $option = $opt; break; }
	}
	if (!$option) return ['success'=>false,'message'=>'That currency is not accepted for this raffle.'];

	$cost_each = intval($option['cost']);
	$total     = $cost_each * $qty;

	// Balance check
	$balance = getCurrentBalance($conn, $uid, $pid);
	if ($balance === 'false' || floatval($balance) < $total) return ['success'=>false,'message'=>'Insufficient balance.'];

	// Deduct and record
	updateBalance($conn, $uid, $pid, -$total);
	logDebit($conn, $uid, 0, $total, $pid);
	$conn->query("INSERT INTO tickets (raffle_id, project_id, user_id, quantity, status) VALUES ('$rid','$pid','$uid','$qty','1')");

	return ['success'=>true,'message'=>"Successfully purchased $qty ticket(s)!"];
}

// Cancel a raffle (creator only). Refunds all active ticket buyers and marks tickets refunded.
function cancelRaffle($conn, $raffle_id, $user_id) {
	$rid = intval($raffle_id);
	$uid = intval($user_id);
	$raffle = getRaffle($conn, $rid);
	if (!$raffle) return ['success'=>false,'message'=>'Raffle not found.'];
	if ($raffle['completed'] || $raffle['canceled']) return ['success'=>false,'message'=>'Raffle already closed.'];
	if ($raffle['processing']) return ['success'=>false,'message'=>'A winner has been selected and NFT delivery is in progress. This raffle cannot be canceled.'];
	if (intval($raffle['user_id']) !== $uid) return ['success'=>false,'message'=>'Not authorized.'];

	// Build cost lookup from ticket_options
	$costs = [];
	foreach ($raffle['ticket_options'] as $opt) $costs[intval($opt['project_id'])] = intval($opt['cost']);

	// Refund all active tickets
	$tres = $conn->query("SELECT id, user_id, project_id, quantity FROM tickets WHERE raffle_id='$rid' AND status=1");
	if ($tres) {
		while ($t = $tres->fetch_assoc()) {
			$cost_each = $costs[intval($t['project_id'])] ?? 0;
			$refund    = $cost_each * intval($t['quantity']);
			if ($refund > 0) {
				updateBalance($conn, intval($t['user_id']), intval($t['project_id']), $refund);
				logCredit($conn, intval($t['user_id']), $refund, intval($t['project_id']));
			}
		}
		$conn->query("UPDATE tickets SET status=0 WHERE raffle_id='$rid' AND status=1");
	}

	$conn->query("UPDATE raffles SET canceled=1 WHERE id='$rid'");
	return ['success'=>true,'message'=>'Raffle canceled and all tickets refunded.'];
}

// Return the main stake address for a user (falls back to lowest-id wallet).
/*
 * CARDANO ONLY, and the fallback is why it matters. "Lowest-id wallet with a
 * stake_address" would happily return an XRPL r-address for a user whose
 * only other wallet is XRPL -- as a payout destination for a Cardano NFT.
 * Same gap getAddresses() had, with worse consequences than a failed API
 * call.
 */
function getCreatorStakeAddress($conn, $user_id, $blockchain_id = 1) {
	$uid = intval($user_id);
	$bc  = (int)$blockchain_id;
	$res = $conn->query("SELECT stake_address FROM wallets WHERE user_id='$uid' AND blockchain_id = $bc AND main='1' AND stake_address != '' LIMIT 1");
	if ($res && $res->num_rows) {
		$row = $res->fetch_assoc();
		if (!empty($row['stake_address'])) return $row['stake_address'];
	}
	$res = $conn->query("SELECT stake_address FROM wallets WHERE user_id='$uid' AND blockchain_id = $bc AND stake_address != '' ORDER BY id ASC LIMIT 1");
	if ($res && $res->num_rows) { $row = $res->fetch_assoc(); return $row['stake_address'] ?: null; }
	return null;
}

// Return the main receiving address (addr1...) for a user — for NFT delivery instructions.
// Falls back to oldest wallet if no main is set.
function getWinnerAddress($conn, $user_id, $blockchain_id = 1) {
	$uid = intval($user_id);
	$bc  = (int)$blockchain_id;
	$res = $conn->query("SELECT address FROM wallets WHERE user_id='$uid' AND blockchain_id = $bc AND main='1' AND address != '' LIMIT 1");
	if ($res && $res->num_rows) { $row = $res->fetch_assoc(); if (!empty($row['address'])) return $row['address']; }
	$res = $conn->query("SELECT address FROM wallets WHERE user_id='$uid' AND blockchain_id = $bc AND address != '' ORDER BY id ASC LIMIT 1");
	if ($res && $res->num_rows) { $row = $res->fetch_assoc(); return $row['address'] ?: null; }
	return null;
}

// Verify a Cardano asset_id (policy_id[56] + hex_asset_name) is present in a stake address
// via Koios v1 account_utxos. Returns true if found, false on not found or API error.
// Verify a Cardano asset fingerprint (asset1...) is present in a stake address via Koios v1.
// Uses account_assets which returns fingerprints directly — no hex conversion needed.
function verifyAssetInWallet($stake_address, $asset_fingerprint) {
	if (empty($asset_fingerprint) || empty($stake_address)) return false;

	$ch = curl_init('https://api.koios.rest/api/v1/account_assets');
	curl_setopt($ch, CURLOPT_HTTPHEADER, koios_headers());
	curl_setopt($ch, CURLOPT_POST, 1);
	curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(['_stake_addresses' => [$stake_address]]));
	curl_setopt($ch, CURLOPT_FOLLOWLOCATION, 1);
	curl_setopt($ch, CURLOPT_HEADER, 0);
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
	curl_setopt($ch, CURLOPT_TIMEOUT, 30);
	$response  = curl_exec($ch);
	$http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
	curl_close($ch);
	if ($response === false || $http_code >= 400) return false;

	$data = json_decode($response, true);
	if (!is_array($data)) return false;
	foreach ($data as $item) {
		if (($item['fingerprint'] ?? '') === $asset_fingerprint) return true;
	}
	return false;
}

/* END REALMS ENHANCEMENT */

/* ============================================================
   START GAUNTLET
   ============================================================ */

define('GAUNTLET_HAND_SIZE',   6);
define('GAUNTLET_MAX_WINS',    3);
define('GAUNTLET_WIN_REWARD', 100);

// Consumable IDs
define('GAUNTLET_C_100',    1); // 100% Success
define('GAUNTLET_C_75',     2); // 75%  Success
define('GAUNTLET_C_50',     3); // 50%  Success
define('GAUNTLET_C_25',     4); // 25%  Success
define('GAUNTLET_C_FF',     5); // Fast Forward — swap card
define('GAUNTLET_C_DOUBLE', 6); // Double Rewards
define('GAUNTLET_C_RANDOM', 7); // Random Reward

// Weekly reset cadence mirrors Skull Swap / Boss Battles: Thursday 4pm CST
function gauntletGetWeekStart() {
	$tz   = new DateTimeZone('America/Chicago');
	$now  = new DateTime('now', $tz);
	$dow  = intval($now->format('N')); // 1=Mon … 4=Thu … 7=Sun
	$back = ($dow - 4 + 7) % 7;
	$start = clone $now;
	if ($back > 0) $start->modify("-{$back} days");
	$start->setTime(16, 0, 0);
	if ($start > $now) $start->modify('-7 days'); // Thursday before 4pm
	$start->setTimezone(new DateTimeZone('UTC'));
	return $start->format('Y-m-d H:i:s');
}

// Returns the effective project ID used in the win-chance formula:
//   Core projects 1-6  → their own project_id
//   Diamond Skull (15) → 0  (forces 50/50)
//   Partner (8+, ≠15)  → random core id 1-6 (wildcard)
//   Anything else      → treated as partner
function gauntletGetEffectiveProjectId($project_id) {
	$pid = intval($project_id);
	if ($pid >= 1 && $pid <= 6) return $pid;
	if ($pid === 15)             return 0;
	return rand(1, 6);
}

// Player win chance based on circular weakness chain among core projects 1-6:
//   6 beats 1, 5 beats 2, 4 beats 3, 2 beats 4, 1 beats 5, 3 beats 6
// Strength matchup (player beats opponent): 70%
// Weakness matchup (opponent beats player): 30%
// Same project, neutral, or Diamond Skull involved: 50%
function gauntletCalculateWinChance($player_eff, $opponent_eff) {
	$p = intval($player_eff);
	$o = intval($opponent_eff);
	if ($p === 0 || $o === 0) return 50;
	if ($p === $o)            return 50;
	$beats = [6=>1, 5=>2, 4=>3, 2=>4, 1=>5, 3=>6];
	if (isset($beats[$p]) && $beats[$p] === $o) return 70;
	if (isset($beats[$o]) && $beats[$o] === $p) return 30;
	return 50;
}

// NFT IDs already played by user in any unrewarded gauntlet run
function gauntletGetUsedNFTIds($conn, $user_id) {
	$uid = intval($user_id);
	$r = $conn->query("
		SELECT DISTINCT ge.player_nft_id
		FROM gauntlets_encounters ge
		INNER JOIN gauntlets gr ON gr.id = ge.run_id
		WHERE gr.user_id = $uid AND gr.reward = 0
	");
	$ids = [];
	if ($r) while ($row = $r->fetch_assoc()) $ids[] = intval($row['player_nft_id']);
	return $ids;
}

// True if run has a resolved loss OR 3 resolved wins
/*
 * A RUN ENDS ON A SWEEP OR WHEN THERE IS NOBODY LEFT TO SEND.
 *
 * It used to end on the FIRST loss, which is what made a bad third
 * encounter cost the whole ten minutes -- and the rest of the game was
 * already built for this rule: the deck marks a spent card, labels a
 * dead one "Down", refuses to Fast Forward into one, and carries each
 * card's health between rounds. Only this function was never changed.
 *
 * A card is spent by FIGHTING, win or lose, so six cards and three
 * wins means you can afford exactly three losses. Measured: it takes a
 * player winning 30% of fights from a 2.7% sweep rate to 25.6%, and a
 * player winning 100% from 100% to 100% -- it gives everything to
 * whoever is struggling and nothing to whoever is not.
 *
 * THE hp TEST HAS A TRAP. hp is seeded to GAUNT_HP_BASE when a run
 * starts, so hp <= 0 means dead -- but a run that started BEFORE that
 * column existed has 0 for every card, and reading those as corpses
 * would end a live run the moment this deploys. So hp is only trusted
 * when the run has at least one card carrying health.
 */
function gauntletIsRunOver($conn, $run_id) {
	$rid = intval($run_id);
	$r = $conn->query("SELECT COUNT(*) AS w FROM gauntlets_encounters WHERE run_id=$rid AND outcome='win' AND resolved_date IS NOT NULL");
	if ($r && intval($r->fetch_assoc()['w']) >= GAUNTLET_MAX_WINS) return true;

	$r = $conn->query(
		"SELECT COUNT(*) AS n FROM gauntlets_nfts gn
		  WHERE gn.run_id = $rid
		    AND gn.nft_id NOT IN (SELECT e.player_nft_id FROM gauntlets_encounters e
		                           WHERE e.run_id = $rid)
		    AND (gn.hp > 0
		         OR NOT EXISTS (SELECT 1 FROM gauntlets_nfts z
		                         WHERE z.run_id = $rid AND z.hp > 0))");
	if ($r && $r->num_rows) return intval($r->fetch_assoc()['n']) < 1;
	/* No hand rows at all is not a reason to keep a run open forever. */
	return true;
}

// Most recent run for user regardless of state (for results display)
function gauntletGetMostRecentRun($conn, $user_id) {
	$uid = intval($user_id);
	$r   = $conn->query("SELECT * FROM gauntlets WHERE user_id=$uid ORDER BY id DESC LIMIT 1");
	if ($r && $r->num_rows) return $r->fetch_assoc();
	return null;
}

// Active run = most recent run that is not over
function gauntletGetActiveRun($conn, $user_id) {
	$run = gauntletGetMostRecentRun($conn, $user_id);
	if (!$run)                                      return null;
	if (gauntletIsRunOver($conn, intval($run['id']))) return null;
	return $run;
}

// Wins / losses / total resolved encounters for a run
function gauntletGetRunStats($conn, $run_id) {
	$rid = intval($run_id);
	$r   = $conn->query("
		SELECT
			COUNT(*) AS total,
			SUM(CASE WHEN outcome='win'  THEN 1 ELSE 0 END) AS wins,
			SUM(CASE WHEN outcome='loss' THEN 1 ELSE 0 END) AS losses
		FROM gauntlets_encounters
		WHERE run_id=$rid AND outcome != 'pending'
	");
	if ($r) return $r->fetch_assoc();
	return ['total' => 0, 'wins' => 0, 'losses' => 0];
}

// Create a new run and draw a hand of GAUNTLET_HAND_SIZE NFTs
// Excludes NFTs already played this week
/*
 * HOW MANY CARDS TO TAKE FROM EACH COLLECTION.
 *
 * PURE -- no database, no randomness. $inventory arrives already shuffled by
 * the caller, which is where the randomness lives; everything here is
 * deterministic so it can be driven directly by gauntlets-harness.php.
 *
 * WHY A HAND NEEDS SPREADING AT ALL. The draw used to be one flat
 * `ORDER BY RAND() LIMIT 6` across every NFT the player owns, so a holder of
 * 200 of one collection and a handful of everything else drew a hand of
 * almost nothing but the big collection. Reported from a real run: five of
 * six cards from the same collection.
 *
 * That is not only repetitive, it empties the round of its decision.
 * gauntletGetEffectiveProjectId() maps core projects 1-6 to THEMSELVES, so
 * every card from one core-project collection carries the SAME effective
 * project, and gauntletCalculateWinChance() therefore returns the same odds
 * for all of them against any opponent. Five identical-odds cards is one
 * choice wearing five costumes -- and it makes Fast Forward, which exists to
 * let you swap AFTER seeing the opponent, buy nothing at all.
 *
 * So: one card per collection per lap, and the collections are visited one
 * per PROJECT before any project gets a second one. Project is the finer
 * point of the two -- it is what sets the odds -- while collection is what
 * the player actually sees, and this ordering serves both.
 *
 * It PREFERS variety, it does not demand it. A player with one collection
 * still gets a full hand from it, which is the same behaviour as before and
 * the only correct answer when there is nothing to vary.
 *
 * Returns [collection_id => how many to draw].
 */
function gauntletPlanHand($inventory, $size) {
	$size = intval($size);
	/* A FAST PATH, not a correctness guard, and labelled that way because
	   mutation testing proved it: with it removed, size 0 and a negative
	   size still return an empty plan (`while ($taken < $size)` never
	   enters) and an empty inventory still does (nothing to deal, so the
	   no-progress break fires on the first pass). It saves the work, it
	   does not change the answer. */
	if ($size < 1 || !$inventory) return array();

	/* Group the collections under their project, preserving the caller's
	   shuffled order within each. */
	$by_project = array();
	foreach ($inventory as $row) {
		$by_project[intval($row['project_id'])][] = $row;
	}

	/* Deal the collections out one project at a time, so the first lap below
	   touches as many different projects as the player actually holds. */
	$ordered = array();
	for ($lap = 0; ; $lap++) {
		$took = false;
		foreach ($by_project as $cols) {
			if (isset($cols[$lap])) { $ordered[] = $cols[$lap]; $took = true; }
		}
		if (!$took) break;
	}

	/* One card per collection per pass until the hand is full. A collection
	   is skipped once it has given everything it has. */
	$plan  = array();
	$taken = 0;
	while ($taken < $size) {
		$progress = false;
		foreach ($ordered as $row) {
			if ($taken >= $size) break;
			$cid  = intval($row['collection_id']);
			$have = isset($plan[$cid]) ? $plan[$cid] : 0;
			if ($have >= intval($row['available'])) continue;
			$plan[$cid] = $have + 1;
			$taken++;
			$progress = true;
		}
		/* EVERY collection is exhausted and the hand is still short. Without
		   this the loop never ends -- the player simply owns fewer eligible
		   NFTs than a full hand, which is a normal state late in a week. */
		if (!$progress) break;
	}
	return $plan;
}

/*
 * Draw a hand, spread across collections. Returns rows of [id, project_id],
 * the same shape the single flat query used to return.
 *
 * Two query shapes, not one: a GROUP BY to learn what the player holds, then
 * one small `ORDER BY RAND() LIMIT k` per collection the plan actually uses
 * (at most GAUNTLET_HAND_SIZE of them). Pulling every row to shuffle in PHP
 * was the alternative, and the whole reason this function exists is players
 * holding hundreds of NFTs.
 */
/*
 * WHICH COLLECTIONS GAUNTLETS IS ALLOWED TO DEAL FROM.
 *
 * Gauntlets sends an NFT into a fight, so it only makes sense for
 * collections whose pieces ARE characters. Everything staked was eligible,
 * which put posters, passes and 1-of-1 art cards into the hand and against
 * players as opponents. REPORTED: "there's too many non character NFTs
 * showing up in gauntlets and it doesn't make sense."
 *
 * collections.profile is the flag, set in batches from admin-collections.php.
 *
 * TWO THINGS THIS REFUSES TO DO, both of which would be outages:
 *
 *   1. IT NEVER FILTERS ON A COLUMN THAT IS NOT THERE. mysqli_report is off,
 *      so a query naming a missing column returns false rather than
 *      throwing -- and a false here is an empty hand and a run that cannot
 *      start, with nothing anywhere saying why. The column is probed once
 *      per request.
 *
 *   2. IT NEVER FILTERS WHEN NOTHING IS FLAGGED. Between running the ALTER
 *      and ticking the first box, every collection has profile = 0; applying
 *      the filter then would take Gauntlets off the air for everyone. So an
 *      empty flag set means "not configured yet" and the game behaves
 *      exactly as it did. The moment the first collection is flagged the
 *      filter is live, which is the moment somebody intended it to be.
 *
 *      The trade is that unflagging the LAST collection silently reopens
 *      the game to everything. admin-collections.php says which state it is
 *      in on every load, so that is visible rather than a surprise.
 */
function gauntletProfileReady($conn) {
	static $ready = null;
	if ($ready !== null) return $ready;
	/* A FAST PATH, NOT A GUARD. Mutation testing proved the behaviour is
	   identical without it: on a database with no such column the COUNT
	   below returns false and the next line answers false anyway. It stays
	   because it says what the function depends on, and because SHOW
	   COLUMNS is cheaper than a failed query on a large table. */
	$r = @$conn->query("SHOW COLUMNS FROM `collections` LIKE 'profile'");
	if (!$r || !$r->num_rows) return $ready = false;
	$n = @$conn->query("SELECT COUNT(*) AS n FROM collections WHERE profile = 1");
	if (!$n || !$n->num_rows) return $ready = false;
	return $ready = ((int)$n->fetch_assoc()['n'] > 0);
}

/** The AND clause, or '' when the flag is not in use. $alias is the
    collections alias in the caller's query. */
function gauntletProfileWhere($conn, $alias = 'c') {
	if (!gauntletProfileReady($conn)) return '';
	$a = preg_replace('~[^A-Za-z0-9_]~', '', (string)$alias);
	return " AND $a.profile = 1";
}

function gauntletPickHandNFTs($conn, $user_id, $size, $exclude_ids = array()) {
	$uid     = intval($user_id);
	$ids     = array();
	foreach ($exclude_ids as $x) $ids[] = intval($x);
	$exclude = $ids ? 'AND n.id NOT IN (' . implode(',', $ids) . ')' : '';

	$prof = gauntletProfileWhere($conn, 'c');
	$r = $conn->query("
		SELECT n.collection_id, c.project_id, COUNT(*) AS available
		FROM nfts n
		INNER JOIN collections c ON c.id = n.collection_id
		WHERE n.user_id = $uid $exclude $prof
		GROUP BY n.collection_id, c.project_id
	");
	if (!$r || !$r->num_rows) return array();
	$inventory = array();
	while ($row = $r->fetch_assoc()) $inventory[] = $row;

	/* The ONLY randomness in the draw. Everything downstream is deterministic,
	   which is what makes gauntletPlanHand() testable. */
	shuffle($inventory);

	$out = array();
	foreach (gauntletPlanHand($inventory, $size) as $cid => $take) {
		$cid  = intval($cid);
		$take = intval($take);
		if ($take < 1) continue;
		/* THE SAME FILTER AGAIN, deliberately. The planner above only ever
		   names collections the count returned, but this query is what
		   actually puts rows in the hand and a filter applied in one place
		   and not the other is how the two come to disagree. */
		$q = $conn->query("
			SELECT n.id, c.project_id
			FROM nfts n
			INNER JOIN collections c ON c.id = n.collection_id
			WHERE n.user_id = $uid AND n.collection_id = $cid $exclude $prof
			ORDER BY RAND()
			LIMIT $take
		");
		if ($q) while ($row = $q->fetch_assoc()) $out[] = $row;
	}

	/* gauntletGetHand() renders in insertion order, so without this the hand
	   is laid out collection by collection -- tidy, and a dead giveaway that
	   the draw is grouped rather than dealt. */
	shuffle($out);
	return $out;
}

/*
 * WHY A HAND COULD NOT BE DEALT -- which is not one question but two, and
 * saying the wrong one costs a player a week.
 *
 * REPORTED: a player with 38 NFTs staked was told "No available NFTs to draw
 * a hand. Use your NFTs in staking first." He had staked them. He could see
 * them staked. So he reported a bug, and the first guess from this side was a
 * verification fault -- because the message named the one cause that was not
 * his.
 *
 * His NFTs were all PLAYED this week. That is the documented rule
 * (games-gauntlets.md: "NFTs you've already played in an unrewarded run are
 * excluded from future hands that week, so you rotate through your
 * collection") and it is working exactly as designed. The only thing wrong
 * was that nothing said so.
 *
 * Returns 'none' when there is nothing eligible at all, 'rested' when there
 * is but it has all been played, and 'ok' when a hand can be dealt. Read-only
 * -- gauntletPickHandNFTs() only selects.
 */
function gauntletWhyNoHand($conn, $user_id) {
	$uid  = intval($user_id);
	$used = gauntletGetUsedNFTIds($conn, $uid);

	/*
	 * THE ORDINARY CASE WAS MISSING, AND IT IS THE ONE ALMOST EVERYBODY
	 * IS IN.
	 *
	 * This function never asked whether a hand could be dealt. It drew
	 * with the exclusion LIFTED, and if that found anything -- which it
	 * does for every player who owns a single eligible NFT -- it
	 * answered "rested" and stopped. So it answered "rested" for
	 * everybody, forever.
	 *
	 * And the caller does not merely print that: gauntlets-body.php
	 * DISABLES the New Run button on any answer that is not 'ok', and
	 * 'ok' was never a value this could return. The game was shut to
	 * everyone who had ever played a single encounter.
	 *
	 * Measured on an account holding 1,560 NFTs, 964 of them eligible
	 * and 12 spent: 952 left, a full hand of 6 drawable, and the page
	 * saying "every one of them has been played this week".
	 *
	 * So the real draw comes first and its answer is the answer.
	 */
	if (gauntletPickHandNFTs($conn, $uid, GAUNTLET_HAND_SIZE, $used)) {
		return array('reason' => 'ok', 'used' => count($used));
	}

	/* The same draw with the weekly exclusion lifted. If that finds cards,
	   the player owns fighters and has simply spent them. */
	$ignoring = gauntletPickHandNFTs($conn, $uid, GAUNTLET_HAND_SIZE, array());
	if (!$ignoring) return array('reason' => 'none', 'used' => count($used));

	return array('reason' => 'rested', 'used' => count($used));
}

/*
 * WHEN SPENT FIGHTERS COME BACK: Thursday at 4pm Central, when the weekly
 * rewards run and resetGauntlets() flips reward = 1.
 *
 * COMPUTED IN America/Chicago, NOT AS A FIXED OFFSET. Central is UTC-6 in
 * winter and UTC-5 in summer, so a hardcoded offset is right for half the
 * year and an hour out for the other half -- and the half it is wrong in is
 * the half nobody checks, because the countdown still looks plausible. The
 * timezone database already knows when the change happens.
 *
 * Returns a DateTime in UTC, which is what a countdown wants: the browser
 * renders it in whatever the player's own clock says, and the server's local
 * timezone -- which is NOT UTC here -- never enters into it.
 */
function gauntletNextReset() {
	$tz   = new DateTimeZone('America/Chicago');
	$now  = new DateTime('now', $tz);
	$next = clone $now;
	$next->setTime(16, 0, 0);

	/* Today, if today is Thursday and four o'clock has not passed yet. */
	if ((int) $next->format('N') !== 4 || $next <= $now) {
		$next->modify('next thursday');
		$next->setTime(16, 0, 0);
	}
	$next->setTimezone(new DateTimeZone('UTC'));
	return $next;
}

/** The same moment as a unix timestamp, for a countdown. */
function gauntletNextResetTs() { return gauntletNextReset()->getTimestamp(); }

function gauntletStartRun($conn, $user_id) {
	$uid  = intval($user_id);
	$used = gauntletGetUsedNFTIds($conn, $uid);
	$rows = gauntletPickHandNFTs($conn, $uid, GAUNTLET_HAND_SIZE, $used);
	if (!$rows) return false;
	$conn->query("INSERT INTO gauntlets (user_id) VALUES ($uid)");
	$run_id = intval($conn->insert_id);
	if (!$run_id) return false;
	foreach ($rows as $row) {
		$nft_id  = intval($row['id']);
		$eff_id  = gauntletGetEffectiveProjectId(intval($row['project_id']));
		/* SEEDED AT FULL, so 0 means down rather than "never set". The
		   column defaults to 0 and a corpse is indistinguishable from a
		   fresh card without this; gaunt_nft_hp() carries a fallback for
		   rows dealt before the fight migration. Written separately so a
		   database without the column still deals a hand. */
		$conn->query("INSERT INTO gauntlets_nfts (run_id, nft_id, effective_project_id) VALUES ($run_id, $nft_id, $eff_id)");
		$gn_id = intval($conn->insert_id);
		if ($gn_id) @$conn->query("UPDATE gauntlets_nfts SET hp = " . (defined('GAUNT_HP_BASE') ? GAUNT_HP_BASE : 120) . " WHERE id = $gn_id");
	}
	return $run_id;
}

// Hand NFTs for a run with a 'played' flag for NFTs already in encounters
function gauntletGetHand($conn, $run_id) {
	$rid = intval($run_id);
	$played_r = $conn->query("SELECT player_nft_id FROM gauntlets_encounters WHERE run_id=$rid");
	$played   = [];
	if ($played_r) while ($row = $played_r->fetch_assoc()) $played[] = intval($row['player_nft_id']);
	$r = $conn->query("
		SELECT n.id, n.name, n.ipfs, n.collection_id, c.project_id,
		       p.name AS project_name, p.currency
		FROM gauntlets_nfts grn
		INNER JOIN nfts n        ON n.id   = grn.nft_id
		INNER JOIN collections c ON c.id   = n.collection_id
		INNER JOIN projects p    ON p.id   = c.project_id
		WHERE grn.run_id = $rid
		ORDER BY grn.id ASC
	");
	$hand = [];
	if ($r) while ($row = $r->fetch_assoc()) {
		$row['played'] = in_array(intval($row['id']), $played);
		$hand[] = $row;
	}
	return $hand;
}

// Pending encounter for a run with full NFT / project / user data
function gauntletGetPendingEncounter($conn, $run_id) {
	$rid = intval($run_id);
	$r   = $conn->query("
		SELECT ge.*,
		       grn.effective_project_id AS player_effective_project_id,
		       pn.name      AS player_nft_name,  pn.ipfs AS player_ipfs,  pn.collection_id AS player_collection_id,
		       on2.name     AS opponent_nft_name, on2.ipfs AS opponent_ipfs, on2.collection_id AS opponent_collection_id,
		       pc.project_id AS player_project_id,
		       oc.project_id AS opponent_project_id_real,
		       pp.name      AS player_project_name,
		       op.name      AS opponent_project_name,
		       ou.username   AS opponent_username,
		       ou.discord_id AS opponent_discord_id,
		       ou.avatar     AS opponent_avatar
		FROM gauntlets_encounters ge
		INNER JOIN gauntlets_nfts grn ON grn.run_id = ge.run_id AND grn.nft_id = ge.player_nft_id
		INNER JOIN nfts pn       ON pn.id  = ge.player_nft_id
		INNER JOIN nfts on2      ON on2.id = ge.opponent_nft_id
		INNER JOIN collections pc ON pc.id = pn.collection_id
		INNER JOIN collections oc ON oc.id = on2.collection_id
		INNER JOIN projects pp   ON pp.id  = pc.project_id
		INNER JOIN projects op   ON op.id  = oc.project_id
		LEFT JOIN  users ou      ON ou.id  = ge.opponent_user_id
		WHERE ge.run_id = $rid AND ge.outcome = 'pending'
		LIMIT 1
	");
	if ($r && $r->num_rows) return $r->fetch_assoc();
	return null;
}

// Random opponent NFT from another staker; avoids projects already faced this run
function gauntletSelectOpponent($conn, $user_id, $run_id) {
	$uid = intval($user_id);
	$rid = intval($run_id);
	$used_projects = [];
	$r = $conn->query("
		SELECT DISTINCT c.project_id
		FROM gauntlets_encounters ge
		INNER JOIN nfts n        ON n.id = ge.opponent_nft_id
		INNER JOIN collections c ON c.id = n.collection_id
		WHERE ge.run_id = $rid
	");
	if ($r) while ($row = $r->fetch_assoc()) $used_projects[] = intval($row['project_id']);
	$proj_exclude = $used_projects ? 'AND c.project_id NOT IN (' . implode(',', $used_projects) . ')' : '';
	/* THE OPPONENT IS AN NFT IN A FIGHT TOO. Filtering only the player's
	   hand would leave them swinging at somebody's poster, which is the
	   same complaint from the other side of the board. */
	$prof = gauntletProfileWhere($conn, 'c');
	// Try unique project first
	$r = $conn->query("
		SELECT n.id, n.user_id, n.name, n.ipfs, n.collection_id, c.project_id
		FROM nfts n
		INNER JOIN collections c ON c.id = n.collection_id
		INNER JOIN users u       ON u.id = n.user_id
		WHERE n.user_id != $uid AND n.user_id > 0 AND u.visibility = 2 $proj_exclude $prof
		ORDER BY RAND() LIMIT 1
	");
	if ($r && $r->num_rows) return $r->fetch_assoc();
	/* Fallback: any opponent with visibility -- but STILL a profile one.
	   The fallback exists because every project may already be used in this
	   run, not because the rules relax when the first try finds nothing. */
	$r = $conn->query("
		SELECT n.id, n.user_id, n.name, n.ipfs, n.collection_id, c.project_id
		FROM nfts n
		INNER JOIN collections c ON c.id = n.collection_id
		INNER JOIN users u       ON u.id = n.user_id
		WHERE n.user_id != $uid AND n.user_id > 0 AND u.visibility = 2 $prof
		ORDER BY RAND() LIMIT 1
	");
	if ($r && $r->num_rows) return $r->fetch_assoc();
	return null;
}

// Player picks an NFT from their hand — creates a pending encounter
function gauntletStartEncounter($conn, $user_id, $run_id, $nft_id) {
	$uid    = intval($user_id);
	$rid    = intval($run_id);
	$nft_id = intval($nft_id);
	// Verify NFT is in this run's hand, belongs to user, and read locked effective_project_id
	$r = $conn->query("
		SELECT grn.effective_project_id FROM gauntlets_nfts grn
		INNER JOIN nfts n ON n.id = grn.nft_id
		WHERE grn.run_id=$rid AND grn.nft_id=$nft_id AND n.user_id=$uid LIMIT 1
	");
	if (!$r || !$r->num_rows) return false;
	$player_eff = intval($r->fetch_assoc()['effective_project_id']);
	// Verify not already played in this run
	$r2 = $conn->query("SELECT id FROM gauntlets_encounters WHERE run_id=$rid AND player_nft_id=$nft_id LIMIT 1");
	if ($r2 && $r2->num_rows) return false;
	// Select opponent
	$opponent = gauntletSelectOpponent($conn, $uid, $rid);
	if (!$opponent) return false;
	$opp_eff      = gauntletGetEffectiveProjectId(intval($opponent['project_id']));
	$opp_nft_id   = intval($opponent['id']);
	$opp_user_id  = intval($opponent['user_id']);
	$conn->query("
		INSERT INTO gauntlets_encounters
		(run_id, player_nft_id, opponent_user_id, opponent_nft_id, opponent_effective_project_id)
		VALUES ($rid, $nft_id, $opp_user_id, $opp_nft_id, $opp_eff)
	");
	return intval($conn->insert_id);
}

// Swap player's card mid-encounter using a Fast Forward consumable
function gauntletFastForward($conn, $user_id, $encounter_id, $new_nft_id) {
	$uid    = intval($user_id);
	$enc_id = intval($encounter_id);
	$new_id = intval($new_nft_id);
	// Get pending encounter
	$r = $conn->query("SELECT * FROM gauntlets_encounters WHERE id=$enc_id AND outcome='pending' LIMIT 1");
	if (!$r || !$r->num_rows) return false;
	$enc = $r->fetch_assoc();
	$rid = intval($enc['run_id']);
	// Verify user owns the run
	$r2 = $conn->query("SELECT id FROM gauntlets WHERE id=$rid AND user_id=$uid LIMIT 1");
	if (!$r2 || !$r2->num_rows) return false;
	// Verify user has Fast Forward
	if (getCurrentAmount($conn, $uid, GAUNTLET_C_FF) < 1) return false;
	// Verify new NFT is in hand, not already played, and read locked effective_project_id
	$r3 = $conn->query("SELECT effective_project_id, hp FROM gauntlets_nfts WHERE run_id=$rid AND nft_id=$new_id LIMIT 1");
	if (!$r3 || !$r3->num_rows) {
		/* The hp column is part of the fight migration. Without it the
		   SELECT fails outright, so fall back to the original shape
		   rather than refusing every swap on an un-migrated database. */
		$r3 = $conn->query("SELECT effective_project_id FROM gauntlets_nfts WHERE run_id=$rid AND nft_id=$new_id LIMIT 1");
		if (!$r3 || !$r3->num_rows) return false;
		$row3 = $r3->fetch_assoc();
	} else {
		$row3 = $r3->fetch_assoc();
		/*
		 * A DOWNED FIGHTER CANNOT BE SWAPPED IN. Health carries across a
		 * run and a member at zero is out of it; swapping to one would
		 * lose the encounter the instant it resumed. The overlay greys
		 * these out, but the client decides nothing -- a posted id has
		 * to be refused here too.
		 *
		 * Zero means "never set" on a fresh row as well as "dead", which
		 * is why gaunt_nft_hp() seeds it; a row that has never fought is
		 * only reachable before its first turn and is full health, so
		 * the ambiguity cannot block a live card.
		 */
		if (function_exists('gaunt_nft_hp')
		    && gaunt_nft_hp($conn, $rid, $new_id) <= 0) return false;
	}
	$new_eff = intval($row3['effective_project_id']);
	$r4 = $conn->query("SELECT id FROM gauntlets_encounters WHERE run_id=$rid AND player_nft_id=$new_id AND id!=$enc_id LIMIT 1");
	if ($r4 && $r4->num_rows) return false;
	// Deduct FF consumable and update encounter
	updateAmount($conn, $uid, GAUNTLET_C_FF, -1);
	$conn->query("UPDATE gauntlets_encounters SET player_nft_id=$new_id WHERE id=$enc_id");
	return true;
}

// Apply resources, roll the dice, record outcome, award points
/**
 * $force_outcome -- 'win' or 'loss' to SKIP THE ROLL.
 *
 * The turn-based fight (gauntlets-fight-lib.php) has already decided who
 * won over a dozen exchanges; it calls this only to record the result and
 * pay it out. Everything below the roll -- the transaction, the currency
 * choice, the junction rows -- is the same either way, which is why this
 * takes a parameter instead of growing a second copy of the payout.
 */
function gauntletResolveEncounter($conn, $user_id, $encounter_id, $consumable_ids = [], $weapon_id = 0, $armor_id = 0, $force_outcome = null) {
	$uid       = intval($user_id);
	$enc_id    = intval($encounter_id);
	$weapon_id = intval($weapon_id);
	$armor_id  = intval($armor_id);
	// Load encounter
	$r = $conn->query("SELECT * FROM gauntlets_encounters WHERE id=$enc_id AND outcome='pending' LIMIT 1");
	if (!$r || !$r->num_rows) return false;
	$enc = $r->fetch_assoc();
	// Verify run belongs to user
	$r2 = $conn->query("SELECT id FROM gauntlets WHERE id=".intval($enc['run_id'])." AND user_id=$uid LIMIT 1");
	if (!$r2 || !$r2->num_rows) return false;
	// Base win chance — read player effective_project_id from locked hand record
	$peff_r     = $conn->query("SELECT effective_project_id FROM gauntlets_nfts WHERE run_id=".intval($enc['run_id'])." AND nft_id=".intval($enc['player_nft_id'])." LIMIT 1");
	$player_eff = ($peff_r && $peff_r->num_rows) ? intval($peff_r->fetch_assoc()['effective_project_id']) : 0;
	$win_chance = gauntletCalculateWinChance($player_eff, intval($enc['opponent_effective_project_id']));
	$double_reward      = false;
	$random_reward      = false;
	$used_consumable_ids = [];
	// Apply each consumable (FF handled separately, not stored here)
	foreach ((array)$consumable_ids as $cid) {
		$cid = intval($cid);
		if ($cid <= 0 || $cid === GAUNTLET_C_FF) continue;
		if (getCurrentAmount($conn, $uid, $cid) < 1) continue;
		$valid = false;
		switch ($cid) {
			case GAUNTLET_C_100:    $win_chance = min(100, $win_chance + 4); $valid = true; break;
			case GAUNTLET_C_75:     $win_chance = min(100, $win_chance + 3); $valid = true; break;
			case GAUNTLET_C_50:     $win_chance = min(100, $win_chance + 2); $valid = true; break;
			case GAUNTLET_C_25:     $win_chance = min(100, $win_chance + 1); $valid = true; break;
			case GAUNTLET_C_DOUBLE: $double_reward = true;  $valid = true; break;
			case GAUNTLET_C_RANDOM: $random_reward = true;  $valid = true; break;
		}
		if ($valid) {
			updateAmount($conn, $uid, $cid, -1);
			$used_consumable_ids[] = $cid;
		}
	}
	// Apply weapon (+level% to win chance)
	if ($weapon_id > 0 && getCurrentGear($conn, $uid, 'weapon', $weapon_id) > 0) {
		$wr = $conn->query("SELECT level FROM weapons WHERE id=$weapon_id LIMIT 1");
		if ($wr && $wr->num_rows) $win_chance = min(100, $win_chance + intval($wr->fetch_assoc()['level']));
		updateGear($conn, $uid, 'weapon', $weapon_id, -1);
	} else {
		$weapon_id = 0;
	}
	// Apply armor (+level% to win chance — defensive equivalent)
	if ($armor_id > 0 && getCurrentGear($conn, $uid, 'armor', $armor_id) > 0) {
		$ar = $conn->query("SELECT level FROM armor WHERE id=$armor_id LIMIT 1");
		if ($ar && $ar->num_rows) $win_chance = min(100, $win_chance + intval($ar->fetch_assoc()['level']));
		updateGear($conn, $uid, 'armor', $armor_id, -1);
	} else {
		$armor_id = 0;
	}
	// Roll -- unless the fight already decided it.
	if ($force_outcome === 'win' || $force_outcome === 'loss') {
		$outcome = $force_outcome;
	} else {
		$roll    = rand(1, 100);
		$outcome = ($roll <= $win_chance) ? 'win' : 'loss';
	}
	// Build SET clause for nullable IDs
	$w_sql = $weapon_id ? $weapon_id : 'NULL';
	$a_sql = $armor_id  ? $armor_id  : 'NULL';
	$conn->query("
		UPDATE gauntlets_encounters
		SET weapon_id=$w_sql, armor_id=$a_sql,
		    outcome='$outcome', resolved_date=NOW()
		WHERE id=$enc_id
	");
	// Record consumables used in the junction table
	foreach ($used_consumable_ids as $ucid) {
		$conn->query("INSERT INTO gauntlets_encounters_consumables (encounter_id, consumable_id) VALUES ($enc_id, $ucid)");
	}
	// Determine reward project IDs
	$pr = $conn->query("SELECT c.project_id FROM nfts n INNER JOIN collections c ON c.id=n.collection_id WHERE n.id=".intval($enc['player_nft_id'])." LIMIT 1");
	$player_project_id   = ($pr && $pr->num_rows) ? intval($pr->fetch_assoc()['project_id']) : 0;
	$or2 = $conn->query("SELECT c.project_id FROM nfts n INNER JOIN collections c ON c.id=n.collection_id WHERE n.id=".intval($enc['opponent_nft_id'])." LIMIT 1");
	$opponent_project_id = ($or2 && $or2->num_rows) ? intval($or2->fetch_assoc()['project_id']) : 0;
	// Random reward swaps the reward project to a random core project
	if ($random_reward) {
		$rand_proj = $conn->query("SELECT id FROM projects WHERE id BETWEEN 1 AND 6 ORDER BY RAND() LIMIT 1");
		if ($rand_proj && $rand_proj->num_rows) {
			$rp = intval($rand_proj->fetch_assoc()['id']);
			if ($outcome === 'win') $opponent_project_id = $rp;
			else                    $player_project_id   = $rp;
		}
	}
	$reward = 0;
	if ($outcome === 'win') {
		// Escalating reward: win #1=100, #2=200, #3=300
		$wnum_r = $conn->query("SELECT COUNT(*) AS c FROM gauntlets_encounters WHERE run_id=".intval($enc['run_id'])." AND outcome='win'");
		$wnum   = ($wnum_r && $wnum_r->num_rows) ? intval($wnum_r->fetch_assoc()['c']) : 1;
		$reward = ($wnum * 100) * ($double_reward ? 2 : 1);
		if ($opponent_project_id > 0) {
			updateBalance($conn, $uid, $opponent_project_id, $reward);
			logCredit($conn, $uid, $reward, $opponent_project_id, 0, 0, 0, 0, 0, $enc_id);
		}
	} else {
		// Opponent passively earns a fixed amount in player's project currency
		$reward  = GAUNTLET_WIN_REWARD;
		$opp_uid = intval($enc['opponent_user_id']);
		if ($player_project_id > 0 && $opp_uid > 0) {
			updateBalance($conn, $opp_uid, $player_project_id, $reward);
			logCredit($conn, $opp_uid, $reward, $player_project_id, 0, 0, 0, 0, 0, $enc_id);
		}
	}
	// Webhook — encounter resolved
	$wh_username  = !empty($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : (!empty($_SESSION['userData']['name']) ? $_SESSION['userData']['name'] : 'Unknown');
	$wh_discord   = $_SESSION['userData']['discord_id'] ?? '';
	$wh_avatar    = $_SESSION['userData']['avatar']     ?? '';
	$wh_mention   = $wh_discord ? "<@$wh_discord>" : $wh_username;
	$wh_ava_url   = ($wh_discord && $wh_avatar) ? avatar_url($wh_discord, $wh_avatar) : "";
	$wh_profile   = "https://skulliance.io/staking/profile.php?username=" . urlencode($wh_username);
	// Player NFT
	$wh_pnft_r    = $conn->query("SELECT n.name, n.ipfs, n.collection_id, c.project_id, p.name AS project_name FROM nfts n INNER JOIN collections c ON c.id=n.collection_id INNER JOIN projects p ON p.id=c.project_id WHERE n.id=".intval($enc['player_nft_id'])." LIMIT 1");
	$wh_pnft      = ($wh_pnft_r && $wh_pnft_r->num_rows) ? $wh_pnft_r->fetch_assoc() : [];
	$wh_player_img_raw = !empty($wh_pnft) ? getIPFS($wh_pnft['ipfs'], $wh_pnft['collection_id'], $wh_pnft['project_id']) : '';
	$wh_player_img     = str_starts_with($wh_player_img_raw, '/staking/') ? 'https://skulliance.io' . $wh_player_img_raw : '';
	// Opponent NFT + user
	$wh_onft_r    = $conn->query("SELECT n.name, n.ipfs, n.collection_id, c.project_id, p.name AS project_name, u.username AS opp_username, u.discord_id AS opp_discord, u.avatar AS opp_avatar FROM nfts n INNER JOIN collections c ON c.id=n.collection_id INNER JOIN projects p ON p.id=c.project_id INNER JOIN users u ON u.id=n.user_id WHERE n.id=".intval($enc['opponent_nft_id'])." LIMIT 1");
	$wh_onft      = ($wh_onft_r && $wh_onft_r->num_rows) ? $wh_onft_r->fetch_assoc() : [];
	$wh_opp_img_raw = !empty($wh_onft) ? getIPFS($wh_onft['ipfs'], $wh_onft['collection_id'], $wh_onft['project_id']) : '';
	$wh_opp_img     = str_starts_with($wh_opp_img_raw, '/staking/') ? 'https://skulliance.io' . $wh_opp_img_raw : '';
	$wh_opp_uname  = $wh_onft['opp_username'] ?? 'Unknown';
	$wh_opp_discord = $wh_onft['opp_discord']  ?? '';
	$wh_opp_avatar  = $wh_onft['opp_avatar']   ?? '';
	// Plain-text username tags along right after the mention, same reason as
	// Crypt Conquest's killer line: a bare <@id> sometimes renders as the raw
	// numeric ID instead of a name (Discord resolves it client-side per
	// viewer, and doesn't always have this user cached), so the readable
	// name needs to stand on its own rather than depend on the mention
	// resolving.
	$wh_opp_mention = $wh_opp_discord ? "<@$wh_opp_discord> ($wh_opp_uname)" : $wh_opp_uname;
	$wh_opp_ava_url = ($wh_opp_discord && $wh_opp_avatar) ? avatar_url($wh_opp_discord, $wh_opp_avatar) : "";
	$wh_opp_profile = "https://skulliance.io/staking/profile.php?username=" . urlencode($wh_opp_uname);
	// Real ping (message content, not just the embed) for the OPPONENT only --
	// third-party inclusion is the point (an inactive holder finding out their
	// NFT is fighting in a Gauntlet is the hook to bring them back), while the
	// initiating player already knows the result and doesn't need a ping for
	// their own action. Discord only notifies for mentions in a webhook's
	// content field, not ones embedded in the description -- $wh_opp_mention
	// above still renders inline there, this is what actually pings them.
	// Guarded against self-fights (own NFT as its own opponent) just in case.
	$wh_opp_ping = ($wh_opp_discord && $wh_opp_discord !== $wh_discord) ? "<@$wh_opp_discord>" : "";
	// Reward currency name
	$wh_reward_proj  = ($outcome === 'win') ? $opponent_project_id : $player_project_id;
	$wh_curr_r       = $conn->query("SELECT currency FROM projects WHERE id=$wh_reward_proj LIMIT 1");
	$wh_currency     = ($wh_curr_r && $wh_curr_r->num_rows) ? $wh_curr_r->fetch_assoc()['currency'] : '';
	// Items used
	$wh_items = [];
	if (!empty($used_consumable_ids)) {
		$cids_sql = implode(',', array_map('intval', $used_consumable_ids));
		$ci_r = $conn->query("SELECT name FROM consumables WHERE id IN ($cids_sql)");
		if ($ci_r) while ($ci_row = $ci_r->fetch_assoc()) $wh_items[] = $ci_row['name'];
	}
	if ($weapon_id > 0) { $wi_r = $conn->query("SELECT name FROM weapons WHERE id=$weapon_id LIMIT 1"); if ($wi_r && $wi_r->num_rows) $wh_items[] = $wi_r->fetch_assoc()['name']; }
	if ($armor_id > 0)  { $ai_r = $conn->query("SELECT name FROM armor WHERE id=$armor_id LIMIT 1");   if ($ai_r && $ai_r->num_rows) $wh_items[] = $ai_r->fetch_assoc()['name']; }
	// Run progress
	$wh_stats_r  = $conn->query("SELECT SUM(outcome='win') AS wins, SUM(outcome='loss') AS losses FROM gauntlets_encounters WHERE run_id=".intval($enc['run_id']));
	$wh_stats    = ($wh_stats_r && $wh_stats_r->num_rows) ? $wh_stats_r->fetch_assoc() : ['wins' => 0, 'losses' => 0];
	$wh_wins     = intval($wh_stats['wins']);
	$wh_swept    = ($outcome === 'win' && $wh_wins >= GAUNTLET_MAX_WINS);
	if ($outcome === 'win') {
		if ($wh_swept) {
			$wh_title = "🏆 Gauntlet Swept!";
			$wh_intro = $wh_mention . " swept the Gauntlet — undefeated!\n\n";
			$wh_color = "FFD700";
		} else {
			$wh_title = "⚔️ Gauntlet Victory!";
			$wh_intro = $wh_mention . " defeated " . $wh_opp_mention . "!\n\n";
			$wh_color = "00C8A0";
		}
		$wh_desc  = $wh_intro;
		$wh_desc .= "🦴 **Player:** " . ($wh_pnft['name'] ?? 'Unknown') . " (" . ($wh_pnft['project_name'] ?? '') . ")\n";
		$wh_desc .= "💀 **Defeated:** " . ($wh_onft['name'] ?? 'Unknown') . " (" . ($wh_onft['project_name'] ?? '') . ") — [$wh_opp_uname]($wh_opp_profile)\n";
		$wh_desc .= "🎯 **Odds:** $win_chance%\n";
		$wh_desc .= "💰 **Reward:** " . number_format($reward) . " $wh_currency";
		if ($double_reward) $wh_desc .= " *(2× Double Reward!)*";
		if ($random_reward) $wh_desc .= " *(Random Currency)*";
		$wh_desc .= "\n🏆 **Win #$wh_wins** of " . GAUNTLET_MAX_WINS;
		if (!empty($wh_items)) $wh_desc .= "\n🎒 **Items Used:** " . implode(", ", $wh_items);
		/* The last two args are the Activity feed's, not Discord's. A Gauntlet
		   encounter is two players: the runner, and whoever owns the NFT that
		   was fought. The opponent is not making a request -- that is the
		   whole reason the ping above exists ("an inactive holder finding out
		   their NFT is fighting in a Gauntlet is the hook to bring them
		   back") -- so without the second id the encounter is invisible in
		   their feed, which is exactly the case "Involving me" is for. */
		discordmsg($wh_title, $wh_desc, $wh_opp_img, "https://skulliance.io/staking/gauntlets.php", "gauntlet", $wh_player_img, $wh_color, ["name" => $wh_username, "icon_url" => $wh_ava_url, "url" => $wh_profile], null, $wh_opp_ping, $uid, intval($enc['opponent_user_id']));
	} else {
		$wh_desc  = $wh_mention . " was defeated by $wh_opp_mention — run ends here.\n\n";
		$wh_desc .= "🦴 **Player:** " . ($wh_pnft['name'] ?? 'Unknown') . " (" . ($wh_pnft['project_name'] ?? '') . ")\n";
		$wh_desc .= "💀 **Victor:** " . ($wh_onft['name'] ?? 'Unknown') . " (" . ($wh_onft['project_name'] ?? '') . ") — [$wh_opp_uname]($wh_opp_profile)\n";
		$wh_desc .= "🎯 **Odds:** $win_chance%\n";
		$wh_desc .= "💰 **Opponent Earns:** " . number_format($reward) . " $wh_currency\n";
		$wh_desc .= "🏆 **Final Record:** $wh_wins win" . ($wh_wins !== 1 ? "s" : "") . " / " . intval($wh_stats['losses']) . " loss" . (intval($wh_stats['losses']) !== 1 ? "es" : "");
		if (!empty($wh_items)) $wh_desc .= "\n🎒 **Items Used:** " . implode(", ", $wh_items);
		/* Both players again -- see the victory branch. A defeat is the one a
		   defender most wants to see: their NFT won. */
		discordmsg("💀 Gauntlet Defeat", $wh_desc, $wh_opp_img, "https://skulliance.io/staking/gauntlets.php", "gauntlet", $wh_player_img, "E05555", ["name" => $wh_username, "icon_url" => $wh_ava_url, "url" => $wh_profile], null, $wh_opp_ping, $uid, intval($enc['opponent_user_id']));
	}
	return $outcome;
}

/* ============================================================
   END GAUNTLET
   ============================================================ */

/* ============================================================
   CRYPT CRAWL — PROTOTYPE
   A Scoundrel-style single-player crypt delve played with a
   44-card deck (2-A of clubs/spades = monsters, 2-10 of diamonds
   = weapons, 2-10 of hearts = potions). Card art is a placeholder
   suit/rank badge for now — swap in real NFT art via a per-card
   image_url once that pipeline exists. Weapon flavor names are
   pulled from the real `weapons` table (Realms/Armory) so a
   delve's loot reads as part of the same world. No currency
   payout or Discord broadcast wired up yet — this is a vertical
   slice to test whether the loop is fun before going further.
   Requires table `cryptcrawls` (see skullpaper/MAINTENANCE.md
   once this is promoted out of prototype).
   ============================================================ */

define('CRYPTCRAWL_MAX_HP', 20);

// Decorative card art source: the site owner's own Crypties NFTs, shared
// across every player's deck (not per-player ownership — this is reskinning,
// not a "your NFTs become your deck" system). Change here if the wallet changes.
define('CRYPTCRAWL_ART_USER_ID', 1);

// Deliberate card -> art mapping (curated 2026-09-03, from the owner's real
// Crypties: Season 2 metadata -- see crypties-s2-rarity-report.php and
// cryptcrawl-s2-art-curation.md for the full methodology). Each of the 44
// cards uses one specific NFT, not a shuffled pool. Unlike Crypt Conquest's
// S1 pool, Crypt Crawl's monsters (Clubs+Spades) are aligned by SPECIES, not
// just rarity: the "carcass" trait -- not documented anywhere as a species
// field, but verified by visual/cnft.tools inspection to be the one that
// consistently determines skull shape -- puts every monster Cryptie into one
// of four animal groups. Clubs = monkey (33 owned), Spades = ram (23 owned);
// monkey+ram were picked over tiger (34) and bear (10) as the two suits since
// ram's low native mythic count needed the WTF/guest padding described below,
// and bear (only 10 owned) can't cover a 13-rank suit at all.
//
// Both suits' Ace/King/Queen/Jack are the collection's 8 real WTF-tier
// pieces (the rarest tier that exists -- WTF > Mythic > Legendary > Epic >
// Uncommon > Common, all confirmed via on-chain attributes.rarity, not
// assumed). None of the 8 WTF pieces carry the carcass trait at all (they're
// special collab/chimera 1-of-1s outside the standard schema), so they were
// sorted onto a suit by visual fit instead: 4 are unambiguous ram/goat
// skulls (curled horns) -> Spades; the other 4 are animal-less human/tech
// heads with no carcass to contradict monkey -> Clubs. Rank 10 on both
// suits is a deliberate species exception: the collection's two Mythic-tier
// TIGER pieces (there is no third species-appropriate mythic for either
// suit), one placed as a guest card in each suit per the owner's own pick.
// Spades additionally has its own native Mythic ram at rank 9. Ranks below
// that are plain Legendary (then Epic to round out Spades) pulled straight
// from each suit's own species pool, sorted by Cryptie #.
//
// Diamonds (weapons) and Hearts (potions) never render Crypties art in-game
// at all (cryptcrawl.php's .cc-card-icon-face -- plain black card face plus
// a generic weapon/medkit icon; "curated Crypties art is reserved for
// enemies"), so those 18 slots have no rarity/species curation -- just
// leftover monkey/ram pieces not already used above, so nothing in this
// array collides. Keyed "SUIT+RANK", e.g. "C14" = Ace of Clubs; the value is
// the exact nfts.name string ("Cryptie #NNNNN").
define('CRYPTCRAWL_CARD_ART', array(
	// Clubs (monsters) -- monkey
	'C14' => 'Cryptie #10340', // WTF - Never Engine collab, variant "mardi gras clementine"
	'C13' => 'Cryptie #10208', // WTF - Ada Dolls collab, variant "boombox"
	'C12' => 'Cryptie #11731', // WTF - Ada Dolls collab, variant "horny"
	'C11' => 'Cryptie #10330', // WTF - withspaces collab, variant "static twist"
	'C10' => 'Cryptie #10566', // Mythic - guest tiger "wild" (no monkey-native mythic exists)
	'C9'  => 'Cryptie #10203', // Legendary
	'C8'  => 'Cryptie #10351', // Legendary
	'C7'  => 'Cryptie #10823', // Legendary
	'C6'  => 'Cryptie #11097', // Legendary
	'C5'  => 'Cryptie #11470', // Legendary
	'C4'  => 'Cryptie #11552', // Legendary
	'C3'  => 'Cryptie #11592', // Legendary
	'C2'  => 'Cryptie #11753', // Legendary
	// Spades (monsters) -- ram
	'S14' => 'Cryptie #11120', // WTF - Chimera subset, variant "the one"
	'S13' => 'Cryptie #10873', // WTF - Chimera subset, variant "summon morado"
	'S12' => 'Cryptie #11903', // WTF - Chimera subset, variant "tribe saffron"
	'S11' => 'Cryptie #10316', // WTF - Chimera subset, variant "sketch platinum"
	'S10' => 'Cryptie #10753', // Mythic - guest tiger "frost"
	'S9'  => 'Cryptie #11216', // Mythic (own, native ram)
	'S8'  => 'Cryptie #10552', // Legendary
	'S7'  => 'Cryptie #10760', // Legendary
	'S6'  => 'Cryptie #11279', // Legendary
	'S5'  => 'Cryptie #11356', // Legendary
	'S4'  => 'Cryptie #11543', // Legendary
	'S3'  => 'Cryptie #11566', // Legendary
	'S2'  => 'Cryptie #11221', // Epic
	// Diamonds (weapons) -- art never shown in-game, leftover pieces only
	'D10' => 'Cryptie #11862',
	'D9'  => 'Cryptie #10020',
	'D8'  => 'Cryptie #10431',
	'D7'  => 'Cryptie #11009',
	'D6'  => 'Cryptie #11225',
	'D5'  => 'Cryptie #11984',
	'D4'  => 'Cryptie #11385',
	'D3'  => 'Cryptie #11854',
	'D2'  => 'Cryptie #10218',
	// Hearts (medkits) -- art never shown in-game, leftover pieces only
	'H10' => 'Cryptie #10444',
	'H9'  => 'Cryptie #10462',
	'H8'  => 'Cryptie #10896',
	'H7'  => 'Cryptie #10953',
	'H6'  => 'Cryptie #11376',
	'H5'  => 'Cryptie #11462',
	'H4'  => 'Cryptie #11656',
	'H3'  => 'Cryptie #11771',
	'H2'  => 'Cryptie #11961',
));

// Monster flavor names shown on the card label (see cryptcrawl-render.php's
// $type_label, "enemy" default replaced by this for monster-type cards). The
// default per suit names the species Clubs/Spades were built around (see
// CRYPTCRAWL_CARD_ART's own comment) -- "Cursed Ape" / "Cursed Ram". Every
// WTF-tier card and both Mythic guest-tiger cards get a bespoke name instead,
// since those specific pieces don't fit their suit's default species: the 4
// ram-skulled WTFs share "Chimera" (they're literally the `subset: chimera`
// pieces); the 4 animal-less WTFs each get their own name pulled from their
// on-chain `variant`/`project` field; both guest tigers are "Cursed Tiger".
// Keyed "SUIT+RANK" same as CRYPTCRAWL_CARD_ART; only overrides need an
// entry here, everything else falls through to the per-suit default.
define('CRYPTCRAWL_MONSTER_NAMES', array(
	'C14' => 'Mardi Gras',   // Cryptie #10340 -- Never Engine collab, eyeball skull
	'C13' => 'Boombox',      // Cryptie #10208 -- Ada Dolls collab
	'C12' => 'Horny',        // Cryptie #11731 -- Ada Dolls collab
	'C11' => 'Static',       // Cryptie #10330 -- withspaces collab, TV head
	'C10' => 'Cursed Tiger', // Cryptie #10566 -- Mythic guest tiger "wild"
	'S14' => 'Chimera',      // Cryptie #11120
	'S13' => 'Chimera',      // Cryptie #10873
	'S12' => 'Chimera',      // Cryptie #11903
	'S11' => 'Chimera',      // Cryptie #10316
	'S10' => 'Cursed Tiger', // Cryptie #10753 -- Mythic guest tiger "frost"
));

// Resolves a monster card's flavor name: CRYPTCRAWL_MONSTER_NAMES' override
// if this exact card has one, else the per-suit default ("Cursed Ape" for
// Clubs/monkey, "Cursed Ram" for Spades/ram -- see CRYPTCRAWL_CARD_ART's own
// comment for why those two suits/species were picked). Diamonds/Hearts
// don't call this at all -- they keep the generic "weapon"/"medkit" label,
// since their art (and so their identity) is never curated or shown.
function cryptcrawlMonsterName($suit, $rank) {
	$key = $suit . intval($rank);
	if (isset(CRYPTCRAWL_MONSTER_NAMES[$key])) return CRYPTCRAWL_MONSTER_NAMES[$key];
	return $suit === 'C' ? 'Cursed Ape' : 'Cursed Ram';
}

function cryptcrawlRankLabel($rank) {
	$rank = intval($rank);
	if ($rank === 14) return 'A';
	if ($rank === 13) return 'K';
	if ($rank === 12) return 'Q';
	if ($rank === 11) return 'J';
	return strval($rank);
}

// One theme image per room, in play order (verified: a full clear is always
// exactly 15 rooms, so rooms_cleared runs 0-14 during active play). Shared by
// cryptcrawl.php's own active-room backdrop and cryptcrawlAnnounceResult()'s
// Discord embed image, so there's one list to keep in sync, not two. Clamped
// to the last entry rather than wrapped (%) at rooms_cleared=15 specifically
// -- the one value active play never actually reaches (game_over fires first)
// but a just-completed win passes here, and showing the final crypt's theme
// reads far better than wrapping back around to the first one.
function cryptcrawlRoomThemeFile($rooms_cleared) {
	$room_themes = ['24.jpg','23.jpg','25.jpg','12.jpg','4.jpg','11.jpg','22.jpg','9.jpg','18.jpg','3.jpg','2.jpg','38.jpg','1.jpg','0old.jpg','6.jpg'];
	$idx = min(max(intval($rooms_cleared), 0), count($room_themes) - 1);
	return $room_themes[$idx];
}

// Resolves CRYPTCRAWL_CARD_ART's 44 specific NFT names to real image URLs via
// the same getIPFS() helper gauntlets.php uses (local cache first, IPFS gateway
// fallback), keyed by the same "SUIT+RANK" card key. A single query, matched by
// exact nfts.name -- confirmed against db.php's own dashboard listing query
// (nfts.name is the literal "Cryptie #NNNNN" display string, e.g. the regex
// pull at getDiamondSkullLeaderboard()'s `#(\d+)` match). Any card whose named
// NFT isn't found (renamed, transferred out) is simply missing from the
// returned array -- cryptcrawlBuildDeck() falls back to a plain suit/rank badge
// for it, never fatal.
function cryptcrawlGetCardArt($conn) {
	$user_id = CRYPTCRAWL_ART_USER_ID;
	$names = array_map(function($n) use ($conn) { return "'" . $conn->real_escape_string($n) . "'"; }, array_values(CRYPTCRAWL_CARD_ART));
	$result = $conn->query("
		SELECT nfts.name, nfts.ipfs, nfts.collection_id, collections.project_id
		FROM nfts
		INNER JOIN collections ON collections.id = nfts.collection_id
		WHERE nfts.user_id = $user_id AND nfts.name IN (" . implode(',', $names) . ")
	");
	$by_name = array();
	if ($result) {
		while ($row = $result->fetch_assoc()) {
			$by_name[$row['name']] = getIPFS($row['ipfs'], $row['collection_id'], $row['project_id']);
		}
	}
	$art = array();
	foreach (CRYPTCRAWL_CARD_ART as $key => $name) {
		if (isset($by_name[$name])) {
			$art[$key] = $by_name[$name];
		}
	}
	return $art;
}

// Fresh shuffled 44-card deck: 26 monsters (clubs/spades, rank 2-14),
// 9 weapons (diamonds, rank 2-10), 9 potions (hearts, rank 2-10). Each card
// gets its deliberately-assigned image_url from $card_art (see
// CRYPTCRAWL_CARD_ART) keyed by its own suit+rank when available; otherwise it
// renders as a plain suit/rank badge. Shuffled after art assignment -- the art
// is tied to the card identity, not the card's position in the deck.
function cryptcrawlBuildDeck($card_art = array()) {
	$deck = array();
	foreach (array('C', 'S') as $suit) {
		for ($rank = 2; $rank <= 14; $rank++) {
			$card = array('suit' => $suit, 'rank' => $rank, 'type' => 'monster');
			if (isset($card_art[$suit . $rank])) $card['image_url'] = $card_art[$suit . $rank];
			$deck[] = $card;
		}
	}
	foreach (array('D', 'H') as $suit) {
		$type = ($suit === 'D') ? 'weapon' : 'potion';
		for ($rank = 2; $rank <= 10; $rank++) {
			$card = array('suit' => $suit, 'rank' => $rank, 'type' => $type);
			if (isset($card_art[$suit . $rank])) $card['image_url'] = $card_art[$suit . $rank];
			$deck[] = $card;
		}
	}
	shuffle($deck);
	return $deck;
}

// Best-fit flavor name from the real Armory weapons table for a given
// power level — ties delve loot to the same gear players farm in Realms.
function cryptcrawlWeaponName($conn, $power) {
	$weapons = getAllWeapons($conn);
	if (empty($weapons)) return 'Rusty Blade';
	$best = null;
	foreach ($weapons as $w) {
		if (intval($w['level']) <= $power) $best = $w;
	}
	if (!$best) $best = reset($weapons);
	return $best['name'];
}

// Cheap average-color read for a locally-cached NFT image: resize to 1x1
// with GD's resampler (a well-known fast way to approximate average color)
// and read the resulting pixel. Only works on our own locally-cached files
// under /staking/images/nfts/ (same convention as image.php elsewhere in
// this codebase), not remote IPFS-gateway fallback URLs — returns null for
// anything it can't read locally or decode, so a card's frame just falls
// back to the default gradient rather than breaking the page.
function cryptcrawlDominantColor($web_url) {
	$prefix = '/staking/images/nfts/';
	if (strpos($web_url, $prefix) !== 0) return null;
	$rel  = strtok(substr($web_url, strlen($prefix)), '?'); // drop ?v= cache-buster
	$path = __DIR__ . '/images/nfts/' . $rel;
	if (!is_file($path)) return null;

	$type = @exif_imagetype($path);
	if ($type === IMAGETYPE_JPEG)      $img = @imagecreatefromjpeg($path);
	elseif ($type === IMAGETYPE_PNG)   $img = @imagecreatefrompng($path);
	elseif ($type === IMAGETYPE_GIF)   $img = @imagecreatefromgif($path);
	elseif (function_exists('imagecreatefromwebp') && $type === IMAGETYPE_WEBP) $img = @imagecreatefromwebp($path);
	else return null;
	if (!$img) return null;

	$tiny = imagecreatetruecolor(1, 1);
	imagecopyresampled($tiny, $img, 0, 0, 0, 0, 1, 1, imagesx($img), imagesy($img));
	$rgb = imagecolorat($tiny, 0, 0);
	imagedestroy($img);
	imagedestroy($tiny);

	return [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
}

// Crypt Crawl is public: playable while logged out, but only persisted to
// the DB for a real account. Every storage function below branches on
// $user_id/$run_id > 0 (real account) vs a guest, whose one-and-only run
// lives entirely in $_SESSION['cryptcrawl_guest_run'] (id sentinel 0) —
// never touches the database, and is gone once their session/cookies are.
// Game-logic functions (cryptcrawlRefillRoom, and the mutation bodies of
// PlayCard/FleeRoom below) are storage-agnostic; they just operate on
// whatever $run array they're handed.
function cryptcrawlGetActiveRun($conn, $user_id) {
	$user_id = intval($user_id);
	if ($user_id > 0) {
		$result = $conn->query("SELECT * FROM cryptcrawls WHERE user_id = $user_id AND status = 'active' ORDER BY id DESC LIMIT 1");
		return ($result && $result->num_rows) ? $result->fetch_assoc() : null;
	}
	$run = $_SESSION['cryptcrawl_guest_run'] ?? null;
	return ($run && $run['status'] === 'active') ? $run : null;
}

function cryptcrawlGetMostRecentRun($conn, $user_id) {
	$user_id = intval($user_id);
	if ($user_id > 0) {
		$result = $conn->query("SELECT * FROM cryptcrawls WHERE user_id = $user_id ORDER BY id DESC LIMIT 1");
		return ($result && $result->num_rows) ? $result->fetch_assoc() : null;
	}
	return $_SESSION['cryptcrawl_guest_run'] ?? null;
}

function cryptcrawlStartRun($conn, $user_id) {
	$user_id = intval($user_id);
	$card_art = cryptcrawlGetCardArt($conn);
	$deck = cryptcrawlBuildDeck($card_art);
	$room = array_splice($deck, 0, 4);
	$hp = CRYPTCRAWL_MAX_HP;
	$deck_json = json_encode($deck);
	$room_json = json_encode(array_values($room));

	if ($user_id > 0) {
		// ONE active run per player, always. This guard is the fix for the
		// long-running "the loss screen doesn't show / it restarted my game"
		// bug -- reproduced deterministically 2026-08-31, see
		// cryptcrawl-loss-screen-bug.md.
		//
		// This INSERT used to be unconditional, so a player could end up with
		// SEVERAL rows at status='active' at once. That was trivially easy to
		// hit by accident: cryptcrawlgame.php's "Start Delve" POSTs start_run
		// unconditionally, and that page is the Play-menu nav link -- so
		// simply navigating to Crypt Crawl through the menu while a delve was
		// already in progress silently created a duplicate active row.
		//
		// cryptcrawlGetActiveRun() returns the NEWEST active row
		// (ORDER BY id DESC LIMIT 1), so the older one just went invisible --
		// until the newer run ENDED. At that moment the orphan resurfaced as
		// "the active run", so cryptcrawlRenderGameArea() computed
		// state='active' and rendered a live board INSTEAD of the game-over
		// screen. The player saw their delve end and get replaced by a
		// different, often untouched (HP 20/20, 0 crypts) board -- which
		// reads exactly like "it skipped the loss screen and restarted the
		// game" -- and it kept happening on every subsequent death, because
		// the orphan stayed active indefinitely.
		//
		// Resuming rather than replacing: an in-progress delve is real player
		// progress, and "Start Delve" is a nav link that's easy to hit by
		// accident, so silently discarding (or worse, recording a loss for)
		// that run would be the wrong trade. A player who genuinely wants a
		// fresh delve still has Abandon Run, which is the explicit,
		// already-existing way to end one.
		$existing = cryptcrawlGetActiveRun($conn, $user_id);
		if ($existing) return intval($existing['id']);

		$deck_esc = $conn->real_escape_string($deck_json);
		$room_esc = $conn->real_escape_string($room_json);
		$conn->query("
			INSERT INTO cryptcrawls
				(user_id, status, hp, max_hp, deck, room, weapon_power, weapon_name, weapon_beaten_rank, last_card_type, potion_used_this_room, fled_last_room, rooms_cleared, second_wind_used, reward, carbon_earned)
			VALUES
				($user_id, 'active', $hp, $hp, '$deck_esc', '$room_esc', NULL, NULL, NULL, NULL, 0, 0, 0, 0, 0, 0)
		");
		return $conn->insert_id;
	}

	$_SESSION['cryptcrawl_guest_run'] = array(
		'id' => 0, 'status' => 'active', 'hp' => $hp, 'max_hp' => $hp,
		'deck' => $deck_json, 'room' => $room_json,
		'weapon_power' => null, 'weapon_name' => null, 'weapon_beaten_rank' => null,
		'last_card_type' => null, 'potion_used_this_room' => 0, 'fled_last_room' => 0, 'rooms_cleared' => 0,
		'second_wind_used' => 0, 'reward' => 0, // guest runs never reach the leaderboard anyway (no DB row at all)
		'carbon_earned' => 0, // tracked for display even for guests, just never actually paid out (see cryptcrawlPayoutCarbon)
	);
	return 0;
}

// Draws up to 3 fresh cards into the room (called once 3 of the current
// room's 4 cards have been resolved, leaving 1 behind) and starts a new
// per-room cycle (potion chain + flee-lock both reset here).
function cryptcrawlRefillRoom(&$run) {
	$deck = json_decode($run['deck'], true) ?: array();
	$room = json_decode($run['room'], true) ?: array();
	$draw = array_slice($deck, 0, min(3, count($deck)));
	$deck = array_slice($deck, count($draw));
	$room = array_merge($room, $draw);
	$run['deck'] = json_encode(array_values($deck));
	$run['room'] = json_encode(array_values($room));
	$run['potion_used_this_room'] = 0;
	$run['rooms_cleared'] = intval($run['rooms_cleared']) + 1;
}

// Resolve one card from the room. $use_weapon only matters for monster
// cards. Returns the updated run row (also persisted to the DB).
function cryptcrawlPlayCard($conn, $run_id, $card_index, $use_weapon) {
	$run_id = intval($run_id);
	if ($run_id > 0) {
		$result = $conn->query("SELECT * FROM cryptcrawls WHERE id = $run_id AND status = 'active' LIMIT 1");
		if (!$result || !$result->num_rows) return null;
		$run = $result->fetch_assoc();
	} else {
		$run = $_SESSION['cryptcrawl_guest_run'] ?? null;
		if (!$run || $run['status'] !== 'active') return null;
	}

	$room = json_decode($run['room'], true) ?: array();
	$card_index = intval($card_index);
	if (!isset($room[$card_index])) return $run;
	$card = $room[$card_index];
	array_splice($room, $card_index, 1);
	$room = array_values($room);
	$run['room'] = json_encode($room);

	// CARBON accrues per card resolved -- every type counts (a weapon
	// equipped, a medkit drunk, an enemy fought), 10x the card's own rank, so
	// it stacks up over the whole delve regardless of how it ends. Paid out
	// in one lump via cryptcrawlPayoutCarbon() the moment the run actually
	// ends (see below and cryptcrawlAbandonRun) -- not per card, since a
	// mid-delve balance update would mean a DB write (and a real-money
	// transaction) on every single click.
	$run['carbon_earned'] = intval($run['carbon_earned'] ?? 0) + (10 * intval($card['rank']));

	if ($card['type'] === 'weapon') {
		$run['weapon_power']       = intval($card['rank']);
		$run['weapon_name']        = cryptcrawlWeaponName($conn, intval($card['rank']));
		$run['weapon_beaten_rank'] = null;
		$run['last_card_type']     = 'weapon';

	} elseif ($card['type'] === 'potion') {
		$rank = intval($card['rank']);
		// First medkit in a room heals full value. Any medkit after that in
		// the same room used to do nothing at all -- a "gotcha" players
		// only learned about by wasting one. It now heals for half instead
		// (floor, minimum 1), so hoarding still isn't optimal but is never
		// a punished no-op either.
		$heal = (intval($run['potion_used_this_room']) === 0) ? $rank : max(1, intval($rank / 2));
		$run['hp'] = min(intval($run['max_hp']), intval($run['hp']) + $heal);
		$run['potion_used_this_room'] = 1;
		$run['last_card_type'] = 'potion';

	} else { // monster
		$rank = intval($card['rank']);
		$can_use_weapon = $use_weapon
			&& $run['weapon_power'] !== null
			&& ($run['weapon_beaten_rank'] === null || $rank <= intval($run['weapon_beaten_rank']));
		if ($can_use_weapon) {
			$damage = max(0, $rank - intval($run['weapon_power']));
			$run['weapon_beaten_rank'] = $rank;
		} else {
			$damage = $rank;
		}
		$new_hp = intval($run['hp']) - $damage;
		// Last Stand: the first time in a run a hit would drop HP to 0 or
		// below, survive at 1 HP instead -- once per delve, automatic (no
		// button to remember). This is the one guaranteed out for a
		// bad-luck stretch (weapon already worn out, flee already spent,
		// back-to-back big monsters) that otherwise has no lever to pull
		// at all short of the damage roll itself.
		if ($new_hp <= 0 && intval($run['second_wind_used']) === 0) {
			$new_hp = 1;
			$run['second_wind_used'] = 1;
		}
		$run['hp'] = max(0, $new_hp);
		$run['last_card_type'] = 'monster';
	}

	// Room advances once only 1 card is left unresolved; draw 3 more.
	if (intval($run['hp']) > 0 && count(json_decode($run['room'], true)) === 1) {
		cryptcrawlRefillRoom($run);
	}

	if (intval($run['hp']) <= 0) {
		$run['status'] = 'lost';
	} elseif (empty(json_decode($run['deck'], true)) && empty(json_decode($run['room'], true))) {
		$run['status'] = 'won';
	}

	$run['fled_last_room'] = 0; // resolving a card always clears the flee-lock
	cryptcrawlSaveRun($conn, $run);
	// Queued, not run inline -- see cryptcrawlFlushPendingSideEffects()
	// below (and cryptconquestPersist()'s own comment, same fix) for why:
	// cryptcrawlRenderGameArea() reads carbon_earned straight off the row
	// cryptcrawlSaveRun() just wrote, so payout/announce running later
	// doesn't change what the player sees -- but running them inline HERE
	// used to make the caller (ajax/cryptcrawl-action.php) wait on several
	// DB queries plus a possible Discord webhook POST before it could even
	// start rendering the game-over overlay.
	$GLOBALS['cryptcrawl_pending_side_effects'][] = $run;
	return $run;
}

// Avoid the current room: all 4 cards go back into the deck (reshuffled),
// a fresh room is dealt. Can't be done twice in a row, and only before
// any card from the current room has been resolved.
function cryptcrawlFleeRoom($conn, $run_id) {
	$run_id = intval($run_id);
	if ($run_id > 0) {
		$result = $conn->query("SELECT * FROM cryptcrawls WHERE id = $run_id AND status = 'active' LIMIT 1");
		if (!$result || !$result->num_rows) return null;
		$run = $result->fetch_assoc();
	} else {
		$run = $_SESSION['cryptcrawl_guest_run'] ?? null;
		if (!$run || $run['status'] !== 'active') return null;
	}

	$room = json_decode($run['room'], true) ?: array();
	if (intval($run['fled_last_room']) === 1 || count($room) !== 4) return $run; // not allowed

	$deck = json_decode($run['deck'], true) ?: array();
	$deck = array_merge($deck, $room);
	shuffle($deck);
	$new_room = array_slice($deck, 0, min(4, count($deck)));
	$deck = array_slice($deck, count($new_room));

	$run['deck'] = json_encode(array_values($deck));
	$run['room'] = json_encode(array_values($new_room));
	$run['potion_used_this_room'] = 0;
	$run['fled_last_room'] = 1;
	cryptcrawlSaveRun($conn, $run);
	return $run;
}

// Give up on the current run outright (e.g. a stale run started before a
// game-affecting change like the art pool went live, not worth fighting
// out to a natural loss). Recorded as a loss — there's no separate
// "abandoned" status, and that's the closest honest outcome.
function cryptcrawlAbandonRun($conn, $user_id) {
	$run = cryptcrawlGetActiveRun($conn, $user_id);
	if (!$run) return null;
	$run['status'] = 'lost';
	cryptcrawlSaveRun($conn, $run);
	// Same deferral as cryptcrawlPlayCard() above -- see its own comment.
	$GLOBALS['cryptcrawl_pending_side_effects'][] = $run;
	return $run;
}

// Called once, after the response has already been sent to the client
// (ajax/cryptcrawl-action.php and cryptcrawl.php's own no-JS POST handler
// both call this right before they'd otherwise finish/exit, wrapping it
// in fastcgi_finish_request() where available). Same shape as
// cryptconquestFlushPendingSideEffects() -- see that function's own
// comment for the full rationale. Each call individually try/catch-wrapped
// and logged via error_log(), not left to throw uncaught.
function cryptcrawlFlushPendingSideEffects($conn) {
	if (empty($GLOBALS['cryptcrawl_pending_side_effects'])) return;
	$pending = $GLOBALS['cryptcrawl_pending_side_effects'];
	$GLOBALS['cryptcrawl_pending_side_effects'] = [];
	foreach ($pending as $run) {
		try {
			cryptcrawlPayoutCarbon($conn, $run);
		} catch (\Throwable $e) {
			error_log('cryptcrawlPayoutCarbon failed for run ' . intval($run['id'] ?? 0) . ': ' . $e->getMessage());
		}
		try {
			cryptcrawlAnnounceResult($conn, $run);
		} catch (\Throwable $e) {
			error_log('cryptcrawlAnnounceResult failed for run ' . intval($run['id'] ?? 0) . ': ' . $e->getMessage());
		}
	}
}

// Called from ajax/cryptcrawl-finalize.php -- a genuinely SEPARATE HTTP
// request the client fires only after it has already displayed the win/
// loss screen (see cryptcrawl.php's own JS), not something
// ajax/cryptcrawl-action.php calls itself anymore. This exists because
// three different attempts at making one single request both "answer
// fast" and "still do the slow stuff" all failed in production (tried:
// deferring the slow work after fastcgi_finish_request(); tried adding
// X-Accel-Buffering + an explicit flush() as a portable fallback) -- the
// most likely explanation is a CDN/proxy in front of this server buffers
// the full origin response before relaying it, which no amount of
// origin-side flushing can work around. The only way to GUARANTEE the
// browser has the result before the slow work even starts is to make the
// slow work happen in a request the browser was never waiting on in the
// first place.
//
// Idempotency: since this is now reachable as its own request (a flaky
// connection or an accidental double-fire could call it twice for the
// same run), $_SESSION['cryptcrawl_finalized_runs'][$run_id] guards
// against paying out twice. Deliberately session-based rather than a new
// DB column -- this isn't a payments system, a same-browser-session guard
// against accidental duplicate calls is proportionate, and it ships
// without needing a migration (nothing here can hand a migration to the
// user and wait on it while this bug is live). $conn, not $GLOBALS -- this
// runs in a fresh request with none of ajax/cryptcrawl-action.php's
// in-memory state, so it re-fetches the run from the DB itself rather
// than trusting anything the client claims about it.
function cryptcrawlFinalizeRun($conn, $user_id, $run_id) {
	$run_id = intval($run_id);
	$user_id = intval($user_id);
	if ($run_id <= 0 || $user_id <= 0) return;
	if (!empty($_SESSION['cryptcrawl_finalized_runs'][$run_id])) return;

	$result = $conn->query("SELECT * FROM cryptcrawls WHERE id = $run_id AND user_id = $user_id LIMIT 1");
	if (!$result || !$result->num_rows) return;
	$run = $result->fetch_assoc();
	if (!in_array($run['status'], ['won', 'lost'], true)) return;

	try {
		cryptcrawlPayoutCarbon($conn, $run);
	} catch (\Throwable $e) {
		error_log('cryptcrawlPayoutCarbon failed in cryptcrawlFinalizeRun for run ' . $run_id . ': ' . $e->getMessage());
	}
	try {
		cryptcrawlAnnounceResult($conn, $run);
	} catch (\Throwable $e) {
		error_log('cryptcrawlAnnounceResult failed in cryptcrawlFinalizeRun for run ' . $run_id . ': ' . $e->getMessage());
	}
	// Marked consumed even if one of the calls above failed -- retrying
	// forever isn't the goal here (both are already individually error-
	// logged), and re-attempting on every subsequent page load/action
	// would be worse than a rare missed announce/payout going unnoticed.
	$_SESSION['cryptcrawl_finalized_runs'][$run_id] = true;
}

// Credits the CARBON a run accumulated (10x the rank of every card resolved,
// win or lose -- see cryptcrawlPlayCard) the moment the run actually ends.
// Called from both a natural completion and cryptcrawlAbandonRun; guarded on
// status so it's a no-op on every other call while the run is still active
// (cryptcrawlPlayCard calls this unconditionally after every card, not just
// the run-ending one). Real accounts only -- a guest run has no DB row and
// no balance to credit; carbon_earned still accrues for them, just purely
// for display (see the game_over screen), never paid out.
function cryptcrawlPayoutCarbon($conn, $run) {
	if ($run['status'] !== 'won' && $run['status'] !== 'lost') return;
	$run_id = intval($run['id']);
	$amount = intval($run['carbon_earned'] ?? 0);
	if ($run_id <= 0 || $amount <= 0) return;
	$user_id = intval($run['user_id']);
	updateBalance($conn, $user_id, 15, $amount);
	logCredit($conn, $user_id, $amount, 15);
}

// True if $depth is strictly deeper than this user's best rooms_cleared among
// their OTHER completed runs (the just-finished run's own row is excluded by
// id, since by the time this is called it's already saved and would
// otherwise trivially "match itself"). No prior runs at all also counts as a
// new best -- a first completed delve is your best by definition.
function cryptcrawlIsNewBestDepth($conn, $user_id, $current_run_id, $depth) {
	$user_id = intval($user_id);
	$current_run_id = intval($current_run_id);
	$result = $conn->query("SELECT MAX(rooms_cleared) AS best FROM cryptcrawls WHERE user_id = $user_id AND status IN ('won','lost') AND id != $current_run_id");
	if ($result && $result->num_rows > 0) {
		$row = $result->fetch_assoc();
		$prev_best = ($row['best'] !== null) ? intval($row['best']) : -1;
		return intval($depth) > $prev_best;
	}
	return true;
}

// user_id currently sitting in 1st place -- same ranking as
// checkCryptCrawlLeaderboard() (wins DESC, best depth DESC, losses ASC),
// collapsed to just the winner instead of the full list. Known
// simplification: if multiple users are exactly tied for 1st, only one of
// them is returned (whichever MySQL happens to order first among the tie,
// with no further deterministic tiebreak) -- a fully-tied co-leader may not
// get credited here. Not worth a more elaborate tie-set query for a "did you
// just take the top spot" badge.
function cryptcrawlLeaderboardLeaderUserId($conn, $weekly = false) {
	$where = $weekly ? "AND cc.reward = 0" : "";
	$result = $conn->query("
		SELECT u.id AS user_id
		FROM cryptcrawls cc
		INNER JOIN users u ON u.id = cc.user_id
		WHERE cc.status IN ('won', 'lost') $where
		GROUP BY u.id
		ORDER BY SUM(cc.status = 'won') DESC, MAX(cc.rooms_cleared) DESC, SUM(cc.status = 'lost') ASC
		LIMIT 1
	");
	if ($result && $result->num_rows > 0) {
		return intval($result->fetch_assoc()['user_id']);
	}
	return null;
}

// Posts a live "run finished" update to the Crypt Crawl Discord channel --
// fires from both a natural completion (cryptcrawlPlayCard, win or loss) and
// a deliberate abandon (also recorded as a loss, same as the leaderboard
// counts it). Real accounts only: a guest's session has no discord_id to
// mention or a profile to link, and their run never reaches the leaderboard
// either. This is the live per-round "someone just played" channel -- the
// weekly leaderboard summary (checkCryptCrawlLeaderboard) posts to the
// default/notifications webhook instead, not this one.
function cryptcrawlAnnounceResult($conn, $run) {
	if (intval($run['id']) <= 0) return; // guest run, no DB row, nothing to announce
	if ($run['status'] !== 'won' && $run['status'] !== 'lost') return;

	// Looked up fresh from `users` by the run's own owner column, not
	// $_SESSION['userData'] -- this used to read discord_id/username/avatar
	// straight off the session, which silently no-ops the whole announcement
	// (and used to look wrong even when it fired) whenever that request's
	// session was a stale/partial restore missing those specific keys.
	// Mobile Safari (ITP) routinely drops PHPSESSID while a request still
	// carries a valid SessionCookie/6-month restore that may not carry every
	// field the live session normally would (see db.php's own session-start
	// comment above) -- reported directly by the user: CARBON paid out fine
	// (cryptcrawlPayoutCarbon above already doesn't depend on session, only
	// $run['user_id']) but no Discord post went out for that same loss. This
	// makes the announcement exactly as session-independent as the payout.
	$cc_user_id = intval($run['user_id']);
	if ($cc_user_id <= 0) return;
	$user_r = $conn->query("SELECT username, discord_id, avatar FROM users WHERE id = $cc_user_id LIMIT 1");
	if (!$user_r || !$user_r->num_rows) return;
	$user_row = $user_r->fetch_assoc();
	if (empty($user_row['discord_id'])) return;

	$cc_username   = !empty($user_row['username']) ? $user_row['username'] : 'Unknown';
	$cc_discord    = $user_row['discord_id'];
	$cc_avatar     = $user_row['avatar'] ?? '';
	$cc_avatar_url = ($cc_discord && $cc_avatar) ? avatar_url($cc_discord, $cc_avatar) : "";
	$cc_profile    = "https://skulliance.io/staking/profile.php?username=" . urlencode($cc_username);
	$cc_mention    = "<@" . $cc_discord . ">";
	$cc_depth      = intval($run['rooms_cleared']);
	$cc_author     = array("name" => $cc_username, "icon_url" => $cc_avatar_url, "url" => $cc_profile);
	$cc_theme_url  = "https://skulliance.io/staking/images/themes/" . cryptcrawlRoomThemeFile($cc_depth);

	// Personal-best and leaderboard-leader badges, checked AFTER this run is
	// already saved -- so "best" and "leader" both reflect the world
	// including this very run, which is exactly what "did this run just
	// achieve X" needs to compare against.
	$badges = array();
	if (cryptcrawlIsNewBestDepth($conn, $cc_user_id, intval($run['id']), $cc_depth)) {
		$badges[] = "🏅 **New personal best!**";
	}
	if (cryptcrawlLeaderboardLeaderUserId($conn, false) === $cc_user_id) {
		$badges[] = "👑 **#1 All-Time!**";
	}
	if (cryptcrawlLeaderboardLeaderUserId($conn, true) === $cc_user_id) {
		$badges[] = "🔥 **#1 This Week!**";
	}
	$cc_badge_text = $badges ? ("\n\n" . implode("\n", $badges)) : "";

	// Every card resolved earns CARBON regardless of outcome (see
	// cryptcrawlPlayCard/cryptcrawlPayoutCarbon above) -- shown in the
	// embed footer, icon and all, so the announcement reflects the same
	// payout the player's own result screen already shows them.
	$cc_carbon = intval($run['carbon_earned'] ?? 0);
	$cc_footer = ["text" => "+" . number_format($cc_carbon) . " CARBON earned", "icon_url" => "https://skulliance.io/staking/icons/carbon.png"];

	if ($run['status'] === 'won') {
		$cc_desc = $cc_mention . " cleared the crypt! 🏆\n\n💀 **Crypt Depth:** " . $cc_depth . "/15\n❤️ **HP Remaining:** " . intval($run['hp']) . "/" . intval($run['max_hp']) . $cc_badge_text;
		discordmsg("🏆 Crypt Crawl Cleared", $cc_desc, $cc_theme_url, "https://skulliance.io/staking/cryptcrawl.php", "cryptcrawl", $cc_avatar_url, "00C8A0", $cc_author, $cc_footer);
	} else {
		$cc_desc = $cc_mention . " died in the crypt. 💀\n\n💀 **Crypt Depth Reached:** " . $cc_depth . "/15" . $cc_badge_text;
		discordmsg("💀 Crypt Crawl Ended", $cc_desc, $cc_theme_url, "https://skulliance.io/staking/cryptcrawl.php", "cryptcrawl", $cc_avatar_url, "FF4444", $cc_author, $cc_footer);
	}
}

function cryptcrawlSaveRun($conn, $run) {
	$id = intval($run['id']);
	if ($id <= 0) {
		$_SESSION['cryptcrawl_guest_run'] = $run;
		return;
	}
	$status                = $conn->real_escape_string($run['status']);
	$hp                    = intval($run['hp']);
	$deck                  = $conn->real_escape_string($run['deck']);
	$room                  = $conn->real_escape_string($run['room']);
	$weapon_power          = ($run['weapon_power'] === null) ? 'NULL' : intval($run['weapon_power']);
	$weapon_name           = ($run['weapon_name'] === null) ? 'NULL' : "'" . $conn->real_escape_string($run['weapon_name']) . "'";
	$weapon_beaten_rank    = ($run['weapon_beaten_rank'] === null) ? 'NULL' : intval($run['weapon_beaten_rank']);
	$last_card_type        = ($run['last_card_type'] === null) ? 'NULL' : "'" . $conn->real_escape_string($run['last_card_type']) . "'";
	$potion_used_this_room = intval($run['potion_used_this_room']);
	$fled_last_room        = intval($run['fled_last_room']);
	$rooms_cleared         = intval($run['rooms_cleared']);
	$second_wind_used      = intval($run['second_wind_used'] ?? 0);
	// Persists whatever reward flag the run was fetched with -- nothing in the
	// game logic itself ever sets it; only resetCryptCrawls() does, after a
	// weekly payout. Falls back to 0 for a freshly-inserted run's first save.
	$reward                = intval($run['reward'] ?? 0);
	$carbon_earned         = intval($run['carbon_earned'] ?? 0);

	$conn->query("
		UPDATE cryptcrawls SET
			status = '$status', hp = $hp, deck = '$deck', room = '$room',
			weapon_power = $weapon_power, weapon_name = $weapon_name,
			weapon_beaten_rank = $weapon_beaten_rank, last_card_type = $last_card_type,
			potion_used_this_room = $potion_used_this_room, fled_last_room = $fled_last_room,
			rooms_cleared = $rooms_cleared, second_wind_used = $second_wind_used, reward = $reward,
			carbon_earned = $carbon_earned, updated_at = NOW()
		WHERE id = $id
	");
}

/* ============================================================
   END CRYPT CRAWL
   ============================================================ */

/* ============================================================
   CRYPT CONQUEST — persistence layer wrapping cryptconquest-engine.php's
   pure rules engine (see that file's own header for the ruleset and the
   $run shape this serializes). Same split cryptcrawl-actions.php/
   cryptcrawl-render.php use for Crypt Crawl above: the engine never
   touches $conn or $_SESSION, everything here does.

   Vertical-slice prototype (built 2026-08-30, see cryptconquest.md for
   the research/design handoff): suit/rank badges only, no curated NFT art
   yet (Crypt Crawl itself started the same way -- see its own vertical-
   slice comment further up this file); no Discord announce or leaderboard
   wiring yet either. Requires table `cryptconquests` -- CREATE TABLE
   given directly to the site owner to run (no migrations tooling exists
   on this project, same as every other schema change here), not
   committed anywhere in the repo.
   ============================================================ */
include_once 'cryptconquest-engine.php';

// Split art sourcing, settled 2026-08-30 after two earlier iterations
// (S1-for-player-cards, then S2-for-everything): Season 2's actual subject
// matter is animals, a natural fit for the Animal Companion cards
// specifically -- so those alone draw from S2. Everything else (court
// cards AND ordinary number cards -- "the regency and user cards", the
// owner's own phrasing) draws from Season 1 instead. S1 art is pulled
// from BOTH held wallets (CRYPTCRAWL_ART_USER_ID and this second one) to
// make sure there's enough of a pool for the 48 non-Companion identities;
// the Companion/S2 pool stays scoped to CRYPTCRAWL_ART_USER_ID alone, per
// the owner's own instruction.
define('CRYPTCONQUEST_S1_COLLECTION_ID', 7);
define('CRYPTCONQUEST_S1_EXTRA_USER_ID', 12);

// Curated 2026-09-03 from real on-chain CIP-25 metadata (rarity + the aura/
// head traits), NOT an eyeballed pass like Crypt Crawl's own
// CRYPTCRAWL_CARD_ART -- see cryptconquest-s1-art-curation.md for the full
// methodology (aura-based suits, with a head=tech carve-out into Spades
// once the owner noticed the collection skews heavily toward it), the
// suit/rarity reasoning, and the complete 92-piece dataset this was chosen
// from (kept so this can be revisited without another Koios round-trip).
// Court cards (Jack/Queen/King) are NOT here -- those stay on the
// platform-wide enemy pool, untouched; this only covers the 36 number-card
// identities. Every name below is looked up across BOTH curation wallets
// (CRYPTCRAWL_ART_USER_ID, CRYPTCONQUEST_S1_EXTRA_USER_ID) by
// cryptconquestGetCuratedNumberArt() below -- names are unique mint serials,
// so which of the two wallets currently holds a given piece doesn't matter.
define('CRYPTCONQUEST_NUMBER_CARD_ART', array(
	'H10' => 'Cryptie #08218', // legendary
	'H9'  => 'Cryptie #00317', // epic
	'H8'  => 'Cryptie #00606', // epic
	'H7'  => 'Cryptie #01577', // epic
	'H6'  => 'Cryptie #02040', // epic
	'H5'  => 'Cryptie #03587', // epic
	'H4'  => 'Cryptie #04647', // epic
	'H3'  => 'Cryptie #05214', // epic
	'H2'  => 'Cryptie #06034', // epic

	'D10' => 'Cryptie #00891', // legendary
	'D9'  => 'Cryptie #01896', // legendary
	'D8'  => 'Cryptie #01994', // legendary
	'D7'  => 'Cryptie #08507', // legendary
	'D6'  => 'Cryptie #01614', // epic
	'D5'  => 'Cryptie #01725', // epic
	'D4'  => 'Cryptie #04439', // epic
	'D3'  => 'Cryptie #04665', // epic
	'D2'  => 'Cryptie #05515', // epic

	'C10' => 'Cryptie #03600', // legendary
	'C9'  => 'Cryptie #01916', // epic
	'C8'  => 'Cryptie #04113', // epic
	'C7'  => 'Cryptie #05212', // epic
	'C6'  => 'Cryptie #07564', // epic
	'C5'  => 'Cryptie #08359', // epic
	'C4'  => 'Cryptie #08454', // epic
	'C3'  => 'Cryptie #00351', // common
	'C2'  => 'Cryptie #00780', // common

	'S10' => 'Cryptie #01478', // legendary
	'S9'  => 'Cryptie #00901', // epic
	'S8'  => 'Cryptie #02818', // epic
	'S7'  => 'Cryptie #02869', // epic
	'S6'  => 'Cryptie #03543', // epic
	'S5'  => 'Cryptie #04941', // epic
	'S4'  => 'Cryptie #05609', // epic
	'S3'  => 'Cryptie #06885', // epic
	'S2'  => 'Cryptie #07299', // epic
));

// Themed Necropolis backdrops, one per depth through the Mausoleum
// (enemies_defeated) -- owner-selected subset of the same images/themes/
// *.jpg pool Crypt Crawl's own cryptcrawlRoomThemeFile() draws from, same
// indexed-by-depth pattern: depth beyond the last index just reuses the
// final theme rather than erroring or going bare.
define('CRYPTCONQUEST_KINGDOM_THEMES', ['24.jpg', '23.jpg', '25.jpg', '12.jpg', '4.jpg', '9.jpg', '3.jpg', '2.jpg', '38.jpg', '1.jpg', '6.jpg']);

function cryptconquestKingdomThemeFile($enemies_defeated) {
	$themes = CRYPTCONQUEST_KINGDOM_THEMES;
	$idx = min(max(intval($enemies_defeated), 0), count($themes) - 1);
	return $themes[$idx];
}

// The 12 court-card art keys, in a fixed order (Kings, then Queens, then
// Jacks, cycling suits within each rank) -- used only to zip a name-sorted
// NFT pool onto card identities deterministically. Order here has no
// gameplay meaning, it just needs to be stable across requests so the
// same NFT always lands on the same card.
function cryptconquestCourtArtKeys() {
	$keys = [];
	foreach ([13, 12, 11] as $rank) {
		foreach (CRYPTCONQUEST_SUITS as $suit) $keys[] = $suit . $rank;
	}
	return $keys;
}

// The 36 number-card art keys (no Companions -- those get their own S2
// pool/keys below), high rank first within each suit, cycling suits --
// same "stable order, no gameplay meaning" purpose as
// cryptconquestCourtArtKeys().
function cryptconquestNumberArtKeys() {
	$keys = [];
	foreach (CRYPTCONQUEST_SUITS as $suit) {
		for ($rank = 10; $rank >= 2; $rank--) $keys[] = $suit . $rank;
	}
	return $keys;
}

// The 4 Animal Companion art keys, one per suit.
function cryptconquestCompanionArtKeys() {
	$keys = [];
	foreach (CRYPTCONQUEST_SUITS as $suit) $keys[] = $suit . 'CO';
	return $keys;
}

// Shared by both pools below -- resolves $where_sql (already scoped to
// whichever user_id(s)/collection matters to the caller) into an
// ipfs-resolved, name-sorted list of image URLs. Sorting by name is what
// makes the eventual key assignment stable/deterministic across requests.
function cryptconquestFetchArtPool($conn, $where_sql) {
	$result = $conn->query("
		SELECT nfts.ipfs, nfts.collection_id, collections.project_id
		FROM nfts
		INNER JOIN collections ON collections.id = nfts.collection_id
		WHERE $where_sql
		ORDER BY nfts.name ASC
	");
	$pool = [];
	if ($result) {
		while ($row = $result->fetch_assoc()) {
			$pool[] = getIPFS($row['ipfs'], $row['collection_id'], $row['project_id']);
		}
	}
	return $pool;
}

// Season 1, court cards + number cards (48 identities) -- prioritized:
// CRYPTCRAWL_ART_USER_ID's own S1 holdings are exhausted FIRST (name-sorted,
// same determinism as every other pool here), with
// CRYPTCONQUEST_S1_EXTRA_USER_ID's only reached into to fill whatever's
// still short. This matters most for court cards ("the regency") since
// they claim the FIRST slice of this pool in cryptconquestGetCardArtPools()
// -- two separate queries concatenated in priority order, rather than one
// combined query whose ORDER BY name would interleave the two wallets
// alphabetically and leave which wallet "wins" the early slots to chance.
// No name-exclusion needed here (unlike the S2 pool below) -- Crypt
// Crawl's own art never touches S1 at all, so there's no overlap risk to
// guard against.
function cryptconquestGetS1ArtPool($conn) {
	$primary_id = intval(CRYPTCRAWL_ART_USER_ID);
	$extra_id = intval(CRYPTCONQUEST_S1_EXTRA_USER_ID);
	$s1 = intval(CRYPTCONQUEST_S1_COLLECTION_ID);
	$primary_pool = cryptconquestFetchArtPool($conn, "nfts.user_id = $primary_id AND collections.id = $s1");
	$extra_pool = cryptconquestFetchArtPool($conn, "nfts.user_id = $extra_id AND collections.id = $s1");
	return array_merge($primary_pool, $extra_pool);
}

// Resolves CRYPTCONQUEST_NUMBER_CARD_ART's 36 curated identities to real
// image URLs -- same pattern as cryptcrawlGetCardArt(), but matched by name
// ACROSS both curation wallets (not scoped to one user_id) since names are
// unique mint serials and a piece can legitimately sit in either the
// primary or backup wallet. A key whose named NFT isn't found in either
// (moved out, renamed) is simply missing from the returned array --
// cryptconquestZipArtPool()'s own caller already degrades gracefully for a
// missing entry, same as Crypt Crawl's own plain-badge fallback.
function cryptconquestGetCuratedNumberArt($conn) {
	$primary_id = intval(CRYPTCRAWL_ART_USER_ID);
	$extra_id = intval(CRYPTCONQUEST_S1_EXTRA_USER_ID);
	$s1 = intval(CRYPTCONQUEST_S1_COLLECTION_ID);
	$names = array_map(function ($n) use ($conn) { return "'" . $conn->real_escape_string($n) . "'"; }, array_values(CRYPTCONQUEST_NUMBER_CARD_ART));
	$result = $conn->query("
		SELECT nfts.name, nfts.ipfs, nfts.collection_id, collections.project_id
		FROM nfts
		INNER JOIN collections ON collections.id = nfts.collection_id
		WHERE nfts.user_id IN ($primary_id, $extra_id) AND nfts.collection_id = $s1
		  AND nfts.name IN (" . implode(',', $names) . ")
	");
	$by_name = array();
	if ($result) {
		while ($row = $result->fetch_assoc()) {
			$by_name[$row['name']] = getIPFS($row['ipfs'], $row['collection_id'], $row['project_id']);
		}
	}
	$art = array();
	foreach (CRYPTCONQUEST_NUMBER_CARD_ART as $key => $name) {
		if (isset($by_name[$name])) $art[$key] = $by_name[$name];
	}
	return $art;
}

// Season 2, Animal Companion cards only (4 identities) -- S2's actual
// subject matter is animals, the owner's own observation and the reason
// these specifically get real art instead of the usual plain-badge
// treatment number cards get in Crypt Crawl. Scoped to
// CRYPTCRAWL_ART_USER_ID alone (not the extra S1 wallet -- only 4 slots to
// fill), excludes whatever Crypt Crawl's own CRYPTCRAWL_CARD_ART already
// claimed by name (Crypt Crawl's art pool IS Season 2) so the two games
// don't show identical art.
function cryptconquestGetS2ArtPool($conn) {
	$user_id = CRYPTCRAWL_ART_USER_ID;
	$s1 = intval(CRYPTCONQUEST_S1_COLLECTION_ID);
	$exclude = array_values(CRYPTCRAWL_CARD_ART);
	$exclude_sql = '';
	if ($exclude) {
		$escaped = array_map(function ($n) use ($conn) { return "'" . $conn->real_escape_string($n) . "'"; }, $exclude);
		$exclude_sql = "AND nfts.name NOT IN (" . implode(',', $escaped) . ")";
	}
	return cryptconquestFetchArtPool($conn, "nfts.user_id = $user_id AND collections.name LIKE '%Crypties%' AND collections.id != $s1 $exclude_sql");
}

// PLATFORM-WIDE court-card art (added 2026-09-01). Unlike every other pool
// here, this one is NOT scoped to the owner's own wallets -- it draws the 12
// court cards from Crypties Season 1 held by ANY staker, so the enemies you
// fight are real players' NFTs and their owner can be credited in the UI.
//
// Three rules, all deliberate:
//   1. PRIVACY -- only users with visibility = 2 (public profile) are ever
//      eligible. Same gate gauntlets' own opponent selection already uses
//      when it surfaces another player's NFTs, and the reason this is safe
//      to display a username/avatar/profile link for at all.
//   2. ONE CARD PER OWNER -- the 12 court cards always come from 12
//      DIFFERENT owners, so the run showcases as many holders as possible
//      rather than 12 cards from whoever happens to hold the most.
//   3. DETERMINISTIC PER RUN -- selection is seeded off the run's own id,
//      so every render of the same run resolves to exactly the same 12
//      cards/owners, while a different run gets a completely different
//      lineup. This is what makes per-run rotation possible WITHOUT storing
//      the choice on the row (no schema change, nothing to migrate): the
//      art is recomputed on every action, and recomputing has to be stable
//      or the whole board would reshuffle owners on every click.
//
// Ordering by md5(seed:id) rather than shuffle()/mt_srand() on purpose --
// no global RNG state to disturb, and identical results across PHP
// versions/platforms, which mt_srand() does not guarantee.
function cryptconquestFetchCourtCandidates($conn) {
	$s1 = intval(CRYPTCONQUEST_S1_COLLECTION_ID);
	$result = $conn->query("
		SELECT nfts.id, nfts.ipfs, nfts.collection_id, collections.project_id,
		       nfts.user_id, users.username, users.discord_id, users.avatar
		FROM nfts
		INNER JOIN collections ON collections.id = nfts.collection_id
		INNER JOIN users ON users.id = nfts.user_id
		WHERE collections.id = $s1
		  AND nfts.user_id > 0
		  AND users.visibility = 2
	");
	$rows = [];
	if ($result) { while ($row = $result->fetch_assoc()) $rows[] = $row; }
	return $rows;
}

// Picks up to $slots entries from $rows, at most ONE per owner, ordered
// deterministically by $seed. Falls back to allowing repeat owners only if
// there genuinely aren't enough distinct ones to fill the slots (a tiny/test
// dataset) -- graceful degradation beats leaving cards blank.
// True when this NFT has a locally cached image on disk -- the same lookup
// getIPFS() does before falling back to a public IPFS gateway. Used to PREFER
// art that will actually render: the gateway fallback (ipfs.io) is slow and
// frequently fails, and a court card whose image never loads just shows a
// blank black card. That was invisible while the pool was scoped to the
// owner's own (fully cached) wallets, and surfaced immediately once it went
// platform-wide -- reported 2026-09-01, an NFT from an inactive user whose
// art had never been cached locally.
function cryptconquestHasLocalArt($ipfs, $collection_id, $project_id) {
	if (str_contains($ipfs, 'data:image/svg+xml;base64')) return true;
	if (intval($project_id) <= 0) return false;
	$matches = glob(__DIR__ . '/images/nfts/' . intval($project_id) . '/' . intval($collection_id) . '/' . md5($ipfs) . '.*');
	return !empty($matches);
}

// $hasArtFn: optional callable($row) => bool. When supplied, owners
// represented by a locally-cached NFT are filled FIRST, and an owner's own
// cached pieces are preferred over their uncached ones. Nobody is excluded
// outright -- an owner with no cached art can still be featured if there
// aren't enough cached owners to fill the board, since silently dropping
// holders would defeat the point of opening the pool up.
function cryptconquestPickUniqueOwnerArt($rows, $seed, $slots, $hasArtFn = null) {
	$byOwner = [];
	foreach ($rows as $r) $byOwner[intval($r['user_id'])][] = $r;

	$owners = array_keys($byOwner);
	usort($owners, function ($a, $b) use ($seed) {
		return strcmp(md5($seed . ':owner:' . $a), md5($seed . ':owner:' . $b));
	});

	// One representative per owner, stable within the owner's own holdings so
	// which of their NFTs represents them is fixed for the run rather than
	// depending on row order coming back from MySQL. Cached art sorts first.
	$reps = [];
	foreach ($owners as $uid) {
		$mine = $byOwner[$uid];
		usort($mine, function ($a, $b) use ($seed) {
			return strcmp(md5($seed . ':nft:' . $a['id']), md5($seed . ':nft:' . $b['id']));
		});
		$rep = $mine[0];
		$cached = false;
		if ($hasArtFn) {
			foreach ($mine as $cand) {
				if ($hasArtFn($cand)) { $rep = $cand; $cached = true; break; }
			}
		}
		$reps[] = ['row' => $rep, 'cached' => $cached];
	}
	// Owners whose art will actually render go first.
	$picked = [];
	foreach ([true, false] as $wantCached) {
		foreach ($reps as $r) {
			if (count($picked) >= $slots) break 2;
			if ($hasArtFn && $r['cached'] !== $wantCached) continue;
			if (!$hasArtFn && !$wantCached) continue; // no checker: single pass
			$picked[] = $r['row'];
		}
	}
	// Not enough distinct owners -- top up from everything else, still stable.
	if (count($picked) < $slots) {
		$usedIds = [];
		foreach ($picked as $p) $usedIds[intval($p['id'])] = true;
		$rest = array_values(array_filter($rows, function ($r) use ($usedIds) { return empty($usedIds[intval($r['id'])]); }));
		usort($rest, function ($a, $b) use ($seed) {
			return strcmp(md5($seed . ':fill:' . $a['id']), md5($seed . ':fill:' . $b['id']));
		});
		foreach ($rest as $r) {
			if (count($picked) >= $slots) break;
			$picked[] = $r;
		}
	}
	return $picked;
}

// Zips $keys onto $pool starting at $offset -- pool exhaustion just means
// the remaining keys get no entry, same graceful degradation
// cryptcrawlBuildDeck() already has for Crypt Crawl (a card with no
// entry just falls back to a plain card face).
function cryptconquestZipArtPool($pool, $keys, $offset) {
	$art = [];
	foreach ($keys as $i => $key) {
		$pool_index = $offset + $i;
		if (!isset($pool[$pool_index])) break;
		$art[$key] = $pool[$pool_index];
	}
	return $art;
}

// The actual per-render entry point -- THREE queries now (S1's own two
// wallets, prioritized rather than merged, see cryptconquestGetS1ArtPool();
// S2 is its own separate source with different exclusion rules). The S1
// pool is split into two non-overlapping slices (court gets indices
// 0-11, numbers get 12-47) so a court card and a number card can never
// end up showing the identical S1 NFT. NOT the hand-curated-by-rarity
// pass Crypt Crawl's own CRYPTCRAWL_CARD_ART got (a full review session
// picking WTF/Mythic/Legendary pieces one by one) -- just an
// auto-assignment from current holdings. Resolved fresh on every render
// rather than baked into the run at start -- simpler (no engine/schema
// changes) and always reflects the owner's current holdings, at the cost
// of three queries per action; worth revisiting if that's ever measurably
// slow (see cryptcrawlAnnounceResult's own webhook-latency note elsewhere
// in this file for the same kind of "flagged, not fixed yet" call).
// $seed: the run's own id, so the court lineup is fixed for a run but
// different between runs (see cryptconquestFetchCourtCandidates()). 0 is a
// valid seed -- it just means "the default lineup" (used by the marketing
// page's marquee, which has no run).
//
// Returns the same three url-keyed pools it always did, so existing callers
// are untouched, PLUS 'enemy_owners': key => owner info for the court cards.
// Kept as a separate parallel map rather than nesting owner data inside the
// 'enemy' values specifically so nothing that already reads these pools as
// plain URL strings (cryptconquest-render.php's card faces,
// cryptconquestgame.php's marquee) has to change.
function cryptconquestGetCardArtPools($conn, $seed = 0) {
	$court_keys = cryptconquestCourtArtKeys();

	// Court cards: platform-wide, one per owner, seeded per run.
	$court_rows = cryptconquestPickUniqueOwnerArt(
		cryptconquestFetchCourtCandidates($conn), $seed, count($court_keys),
		function ($row) { return cryptconquestHasLocalArt($row['ipfs'], $row['collection_id'], $row['project_id']); }
	);
	$court_urls = [];
	$court_owners = [];
	foreach ($court_rows as $i => $row) {
		if (!isset($court_keys[$i])) break;
		$key = $court_keys[$i];
		$court_urls[$key] = getIPFS($row['ipfs'], $row['collection_id'], $row['project_id']);
		$avatar_url = (!empty($row['discord_id']) && !empty($row['avatar']))
			? avatar_url($row['discord_id'], $row['avatar'])
			: "";
		$court_owners[$key] = [
			'user_id'    => intval($row['user_id']),
			'username'   => $row['username'],
			'avatar_url' => $avatar_url,
			'discord_id' => $row['discord_id'] ?? null,
		];
	}

	// Player number cards: curated (see CRYPTCONQUEST_NUMBER_CARD_ART's own
	// comment and cryptconquest-s1-art-curation.md), NOT the old
	// auto-assignment via cryptconquestGetS1ArtPool()/cryptconquestNumberArtKeys().
	// Both of those are now unused (nothing else called them directly --
	// the marketing page's own marquee goes through THIS function, so it
	// picks up the curated set automatically); left in place rather than
	// deleted since reverting to auto-assignment is a one-line swap back if
	// this curation ever needs undoing. No court-collision filter needed
	// here the way the old auto-assignment had one: these 36 identities are
	// fixed regardless of render, rather than drawn from the same broad pool
	// court cards sample from, so a same-render duplicate is possible only
	// in the rare case one of these exact 36 NFTs also gets drawn as a
	// random court card that run -- accepted as a low-odds cosmetic edge
	// case rather than engineered around, since fixing it would mean
	// re-rolling a court SLOT rather than filtering a pool entry.
	$s2_pool = cryptconquestGetS2ArtPool($conn);
	return [
		'enemy' => $court_urls,
		'enemy_owners' => $court_owners,
		'player' => cryptconquestGetCuratedNumberArt($conn),
		'companion' => cryptconquestZipArtPool($s2_pool, cryptconquestCompanionArtKeys(), 0),
	];
}

// Thin single-pool wrappers -- kept for direct/standalone use (and test
// coverage) even though cryptconquestGetCardArtPools() above is what the
// render path actually calls, to avoid fetching pools twice per render.
// Calling more than one of THESE together, on the other hand, does
// refetch -- fine outside the hot path, just don't wire more than one
// into a single render.
function cryptconquestGetEnemyCardArt($conn) {
	return cryptconquestGetCardArtPools($conn)['enemy'];
}
function cryptconquestGetPlayerCardArt($conn) {
	return cryptconquestGetCardArtPools($conn)['player'];
}
function cryptconquestGetCompanionCardArt($conn) {
	return cryptconquestGetCardArtPools($conn)['companion'];
}

function cryptconquestRowToRun($row) {
	return [
		'id' => intval($row['id']),
		'user_id' => intval($row['user_id']),
		'status' => $row['status'],
		'phase' => $row['phase'],
		'pending_attack' => intval($row['pending_attack']),
		'castle_deck' => json_decode($row['castle_deck'], true) ?: [],
		'current_enemy' => $row['current_enemy'] !== null ? json_decode($row['current_enemy'], true) : null,
		'tavern_deck' => json_decode($row['tavern_deck'], true) ?: [],
		'hand' => json_decode($row['hand'], true) ?: [],
		'discard' => json_decode($row['discard'], true) ?: [],
		'jesters_used' => intval($row['jesters_used']),
		'last_rally_used' => intval($row['last_rally_used']),
		'enemies_defeated' => intval($row['enemies_defeated']),
		'carbon_earned' => intval($row['carbon_earned']),
		'reward' => intval($row['reward']),
		'log' => [],
	];
}

function cryptconquestGetActiveRun($conn, $user_id) {
	$user_id = intval($user_id);
	if ($user_id > 0) {
		$result = $conn->query("SELECT * FROM cryptconquests WHERE user_id = $user_id AND status = 'active' ORDER BY id DESC LIMIT 1");
		return ($result && $result->num_rows) ? cryptconquestRowToRun($result->fetch_assoc()) : null;
	}
	$run = $_SESSION['cryptconquest_guest_run'] ?? null;
	return ($run && $run['status'] === 'active') ? $run : null;
}

function cryptconquestGetMostRecentRun($conn, $user_id) {
	$user_id = intval($user_id);
	if ($user_id > 0) {
		$result = $conn->query("SELECT * FROM cryptconquests WHERE user_id = $user_id ORDER BY id DESC LIMIT 1");
		return ($result && $result->num_rows) ? cryptconquestRowToRun($result->fetch_assoc()) : null;
	}
	return $_SESSION['cryptconquest_guest_run'] ?? null;
}

// Loads the CALLER's own active run by id (guests: ignores $run_id and
// just reads the session, same simplification cryptcrawlPlayCard() etc.
// make -- a guest only ever has one active run at a time). Used by every
// action wrapper below so none of them can accidentally act on someone
// else's run (the WHERE user_id=... is what actually enforces that).
function cryptconquestLoadOwnActiveRun($conn, $user_id, $run_id) {
	$user_id = intval($user_id);
	if ($user_id > 0) {
		$run_id = intval($run_id);
		$result = $conn->query("SELECT * FROM cryptconquests WHERE id = $run_id AND user_id = $user_id AND status = 'active' LIMIT 1");
		if (!$result || !$result->num_rows) return null;
		return cryptconquestRowToRun($result->fetch_assoc());
	}
	$run = $_SESSION['cryptconquest_guest_run'] ?? null;
	return ($run && $run['status'] === 'active') ? $run : null;
}

function cryptconquestStartRun($conn, $user_id) {
	$user_id = intval($user_id);
	$run = cryptconquestNewGame();
	$run['id'] = 0;
	$run['user_id'] = $user_id;
	$run['carbon_earned'] = 0;
	$run['reward'] = 0;

	if ($user_id > 0) {
		// ONE active run per player -- same guard, same reason, as
		// cryptcrawlStartRun() (see its much longer comment, and
		// cryptcrawl-loss-screen-bug.md). Crypt Conquest has never been
		// reported showing that bug, but the code shape here was identical
		// and therefore exposed to it: this INSERT was unconditional, and
		// cryptconquestgame.php's "Start Conquest" CTA -- which is the
		// Play-menu nav link -- POSTs start_run unconditionally, so
		// navigating to Conquest through the menu mid-run would have
		// silently created a second status='active' row. Since
		// cryptconquestGetActiveRun() also returns the NEWEST active row,
		// the older one would have gone invisible until the newer run
		// ended, then resurfaced and rendered a live board instead of the
		// win/loss result -- permanently.
		//
		// Applied 2026-08-31 at the owner's request right after the Crypt
		// Crawl fix, explicitly on the understanding it's revertible if it
		// disturbs Conquest's current stability. Behaviour only changes for
		// a player who starts a conquest while already having one in
		// progress: they now resume it instead of silently orphaning it.
		// Abandon Run remains the explicit way to end a run.
		$existing = cryptconquestGetActiveRun($conn, $user_id);
		if ($existing) return intval($existing['id']);

		$status  = $conn->real_escape_string($run['status']);
		$phase   = $conn->real_escape_string($run['phase']);
		$pending = intval($run['pending_attack']);
		$castle  = $conn->real_escape_string(json_encode($run['castle_deck']));
		$enemy   = $conn->real_escape_string(json_encode($run['current_enemy']));
		$tavern  = $conn->real_escape_string(json_encode($run['tavern_deck']));
		$hand    = $conn->real_escape_string(json_encode($run['hand']));
		$discard = $conn->real_escape_string(json_encode($run['discard']));
		$conn->query("
			INSERT INTO cryptconquests
				(user_id, status, phase, pending_attack, castle_deck, current_enemy, tavern_deck, hand, discard, jesters_used, last_rally_used, enemies_defeated, carbon_earned, reward)
			VALUES
				($user_id, '$status', '$phase', $pending, '$castle', '$enemy', '$tavern', '$hand', '$discard', 0, 0, 0, 0, 0)
		");
		return $conn->insert_id;
	}

	$_SESSION['cryptconquest_guest_run'] = $run;
	return 0;
}

function cryptconquestSaveRun($conn, $run) {
	$id = intval($run['id']);
	if ($id <= 0) {
		$_SESSION['cryptconquest_guest_run'] = $run;
		return;
	}
	$status           = $conn->real_escape_string($run['status']);
	$phase            = $conn->real_escape_string($run['phase']);
	$pending          = intval($run['pending_attack']);
	$castle           = $conn->real_escape_string(json_encode($run['castle_deck']));
	$enemy            = $conn->real_escape_string(json_encode($run['current_enemy']));
	$tavern           = $conn->real_escape_string(json_encode($run['tavern_deck']));
	$hand             = $conn->real_escape_string(json_encode($run['hand']));
	$discard          = $conn->real_escape_string(json_encode($run['discard']));
	$jesters_used     = intval($run['jesters_used']);
	$last_rally_used  = intval($run['last_rally_used']);
	$enemies_defeated = intval($run['enemies_defeated']);
	$carbon_earned    = intval($run['carbon_earned'] ?? 0);
	$reward           = intval($run['reward'] ?? 0);

	$conn->query("
		UPDATE cryptconquests SET
			status = '$status', phase = '$phase', pending_attack = $pending,
			castle_deck = '$castle', current_enemy = '$enemy', tavern_deck = '$tavern',
			hand = '$hand', discard = '$discard', jesters_used = $jesters_used,
			last_rally_used = $last_rally_used, enemies_defeated = $enemies_defeated,
			carbon_earned = $carbon_earned, reward = $reward, updated_at = NOW()
		WHERE id = $id
	");
}

// Sum of cryptconquestCardValue() across $hand[$i] for each $i in
// $indices -- used to price a play/discard in CARBON BEFORE handing
// $indices to the engine (both cryptconquestPlay()/cryptconquestSufferDamage()
// take $indices by value, not reference, so reading $run['hand'] here first
// is always the pre-action hand, regardless of what the engine call does
// to its own local copy).
function cryptconquestCardsValue($hand, $indices) {
	$sum = 0;
	foreach ($indices as $i) {
		if (isset($hand[$i])) $sum += cryptconquestCardValue($hand[$i]);
	}
	return $sum;
}

// Every card a player resolves -- played for attack, or discarded to cover
// Step 4 damage -- earns 10x its own value, same formula and same "stacks
// up over the whole run, win or lose" spirit as Crypt Crawl's carbon_earned
// (see cryptcrawlPlayCard above). Enemy cards moving to/from the discard
// pile on defeat are NOT hand cards the player resolved, so defeating an
// enemy doesn't itself earn anything extra here -- only what was actually
// spent from hand does.
function cryptconquestApplyCarbon(&$run, $value) {
	$run['carbon_earned'] = intval($run['carbon_earned'] ?? 0) + (10 * $value);
}

// Credits the CARBON a run accumulated the moment it actually ends --
// same guard-on-status, real-accounts-only shape as cryptcrawlPayoutCarbon.
// The NFT owner whose court card landed the killing blow, or null.
//
// Resolved from the SAME seeded pool the board was rendered from
// (cryptconquestGetCardArtPools() keyed off the run id), so no mapping has to
// be stored anywhere. Deliberately resolved AT DEATH TIME rather than
// recomputed later: cryptconquestPickUniqueOwnerArt() prefers locally-cached
// art, which means the mapping depends on what's on disk, and disk state
// changes (e.g. after a bulk pre-cache run). Resolving now, while the run is
// ending, is the only point where the answer is guaranteed to match the board
// the player actually just lost to.
function cryptconquestResolveKiller($conn, $run) {
	if (($run['status'] ?? '') !== 'lost') return null;   // wins have no killer
	if (!empty($run['abandoned'])) return null;            // quitting isn't a kill
	if (intval($run['id'] ?? 0) <= 0) return null;         // guest run, nobody to pay
	$enemy = $run['current_enemy'] ?? null;
	if (empty($enemy['suit']) || !isset($enemy['rank'])) return null;

	$pools = cryptconquestGetCardArtPools($conn, intval($run['id']));
	$key = cryptconquestCardArtKey(['type' => 'court', 'suit' => $enemy['suit'], 'rank' => $enemy['rank']]);
	$owner = $pools['enemy_owners'][$key] ?? null;
	if (!$owner || intval($owner['user_id']) <= 0) return null;
	$owner['card'] = cryptconquestCardLabel(['type' => 'court', 'suit' => $enemy['suit'], 'rank' => $enemy['rank']]);
	return $owner;
}

// Mirrors the run's CARBON to the owner of the NFT that killed the player --
// a second, newly-minted credit of the same amount, not a split of theirs.
// Returns the killer (for the Discord post) even when nothing was paid, so a
// 0-CARBON run still gets credited in the notification.
//
// Self-kills pay nothing: if the player owns the NFT that killed them they'd
// otherwise collect twice for one run. Rare (your card has to be in the
// 12-card lineup AND be the one that finishes you), but it's free to guard,
// and "your own Cryptie killed you" is its own reward. Flip this if you'd
// rather it always pay.
function cryptconquestPayoutKiller($conn, $run) {
	$owner = cryptconquestResolveKiller($conn, $run);
	if (!$owner) return null;
	$amount = intval($run['carbon_earned'] ?? 0);
	$killer_id = intval($owner['user_id']);
	if ($amount > 0 && $killer_id !== intval($run['user_id'])) {
		updateBalance($conn, $killer_id, 15, $amount);
		logCredit($conn, $killer_id, $amount, 15);
	}
	return $owner;
}

function cryptconquestPayoutCarbon($conn, $run) {
	if ($run['status'] !== 'won' && $run['status'] !== 'lost') return;
	$run_id = intval($run['id']);
	$amount = intval($run['carbon_earned'] ?? 0);
	if ($run_id <= 0 || $amount <= 0) return;
	$user_id = intval($run['user_id']);
	updateBalance($conn, $user_id, 15, $amount);
	logCredit($conn, $user_id, $amount, 15);
}

// True if $depth is strictly deeper than this user's best enemies_defeated
// among their OTHER completed runs -- same shape as Crypt Crawl's own
// cryptcrawlIsNewBestDepth(), just against Conquest's own depth metric
// (court cards defeated, out of 12) instead of rooms cleared.
function cryptconquestIsNewBestDepth($conn, $user_id, $current_run_id, $depth) {
	$user_id = intval($user_id);
	$current_run_id = intval($current_run_id);
	$result = $conn->query("SELECT MAX(enemies_defeated) AS best FROM cryptconquests WHERE user_id = $user_id AND status IN ('won','lost') AND id != $current_run_id");
	if ($result && $result->num_rows > 0) {
		$row = $result->fetch_assoc();
		$prev_best = ($row['best'] !== null) ? intval($row['best']) : -1;
		return intval($depth) > $prev_best;
	}
	return true;
}

// user_id currently sitting in 1st place -- same ranking as
// checkCryptConquestLeaderboard() (wins DESC, best depth DESC, losses ASC),
// collapsed to just the winner. Same known simplification as Crypt
// Crawl's own cryptcrawlLeaderboardLeaderUserId(): a fully-tied co-leader
// may not get credited here, not worth a more elaborate tie-set query for
// a "did you just take the top spot" badge.
function cryptconquestLeaderboardLeaderUserId($conn, $monthly = false) {
	$where = $monthly ? "AND cq.reward = 0" : "";
	$result = $conn->query("
		SELECT u.id AS user_id
		FROM cryptconquests cq
		INNER JOIN users u ON u.id = cq.user_id
		WHERE cq.status IN ('won', 'lost') $where
		GROUP BY u.id
		ORDER BY SUM(cq.status = 'won') DESC, MAX(cq.enemies_defeated) DESC, SUM(cq.status = 'lost') ASC
		LIMIT 1
	");
	if ($result && $result->num_rows > 0) {
		return intval($result->fetch_assoc()['user_id']);
	}
	return null;
}

// Posts a live "run finished" update to the Crypt Conquest Discord channel
// -- same shape as cryptcrawlAnnounceResult(), fires from cryptconquestPersist()
// below on any natural completion or a deliberate abandon (also recorded
// as a loss). Real accounts only -- a guest's session has no discord_id/
// profile and never reaches the leaderboard either. Looked up fresh from
// `users` by the run's own owner column, not $_SESSION, for the same
// session-independence reason cryptcrawlAnnounceResult() was fixed to --
// CARBON payout shouldn't ever succeed while the Discord post silently
// no-ops because of a stale/partial session on that particular request.
function cryptconquestAnnounceResult($conn, $run, $killer = null) {
	if (intval($run['id']) <= 0) return; // guest run, no DB row, nothing to announce
	if ($run['status'] !== 'won' && $run['status'] !== 'lost') return;

	$cq_user_id = intval($run['user_id']);
	if ($cq_user_id <= 0) return;
	$user_r = $conn->query("SELECT username, discord_id, avatar FROM users WHERE id = $cq_user_id LIMIT 1");
	if (!$user_r || !$user_r->num_rows) return;
	$user_row = $user_r->fetch_assoc();
	if (empty($user_row['discord_id'])) return;

	$cq_username   = !empty($user_row['username']) ? $user_row['username'] : 'Unknown';
	$cq_discord    = $user_row['discord_id'];
	$cq_avatar     = $user_row['avatar'] ?? '';
	$cq_avatar_url = ($cq_discord && $cq_avatar) ? avatar_url($cq_discord, $cq_avatar) : "";
	$cq_profile    = "https://skulliance.io/staking/profile.php?username=" . urlencode($cq_username);
	$cq_mention    = "<@" . $cq_discord . ">";
	$cq_depth      = intval($run['enemies_defeated']);
	$cq_author     = array("name" => $cq_username, "icon_url" => $cq_avatar_url, "url" => $cq_profile);
	$cq_theme_url  = "https://skulliance.io/staking/images/themes/" . cryptconquestKingdomThemeFile($cq_depth);

	// Personal-best and leaderboard-leader badges, checked AFTER this run is
	// already saved -- so "best" and "leader" both reflect the world
	// including this very run.
	$badges = array();
	if (cryptconquestIsNewBestDepth($conn, $cq_user_id, intval($run['id']), $cq_depth)) {
		$badges[] = "🏅 **New personal best!**";
	}
	if (cryptconquestLeaderboardLeaderUserId($conn, false) === $cq_user_id) {
		$badges[] = "👑 **#1 All-Time!**";
	}
	if (cryptconquestLeaderboardLeaderUserId($conn, true) === $cq_user_id) {
		$badges[] = "🔥 **#1 This Month!**";
	}
	$cq_badge_text = $badges ? ("\n\n" . implode("\n", $badges)) : "";

	$cq_carbon = intval($run['carbon_earned'] ?? 0);
	$cq_footer = ["text" => "+" . number_format($cq_carbon) . " CARBON earned", "icon_url" => "https://skulliance.io/staking/icons/carbon.png"];

	if ($run['status'] === 'won') {
		$cq_tier = cryptconquestTier($run);
		$cq_desc = $cq_mention . " conquered the Necropolis! 👑\n\n👑 **" . $cq_tier . "**\n💀 **Court Cards Defeated:** " . $cq_depth . "/12" . $cq_badge_text;
		// No third party in a win -- nothing to ping. The player already
		// knows they won; a self-ping would just be notification noise.
		discordmsg("👑 Crypt Conquest Won", $cq_desc, $cq_theme_url, "https://skulliance.io/staking/cryptconquest.php", "cryptconquest", $cq_avatar_url, "00C8A0", $cq_author, $cq_footer);
	} else {
		// Name the holder whose NFT landed the killing blow, and how much the
		// mirrored bounty paid them. $killer is null for abandons, guest runs,
		// and self-kills-with-nothing-owed -- in which case this reads exactly
		// as it always did.
		$cq_slain = "";
		// Only the killer (third party) gets a real ping, not the victim --
		// same reasoning as the Gauntlet opponent ping: surfacing an inactive
		// holder's Cryptie doing something cool in a game they don't play is
		// the actual hook to bring them back, while the player who just lost
		// already knows and doesn't need a notification for it.
		$cq_content = "";
		if ($killer && !empty($killer['username'])) {
			// A bare <@id> mention sometimes renders as the raw numeric ID
			// instead of a name -- Discord resolves it client-side per viewer,
			// and it doesn't always have the killer cached (they may not even
			// be in the server). So the mention appears exactly ONCE, in the
			// "Slain by" line, immediately followed by the plain-text
			// username as a fallback that can't fail to render -- and every
			// OTHER reference (the bounty line) uses that plain username
			// alone, no repeated mention. This is purely about what's legible
			// in the embed TEXT; $cq_content below is the separate field that
			// actually fires the notification and stays a bare mention.
			if (!empty($killer['discord_id'])) {
				$cq_killer_link = "<@" . $killer['discord_id'] . "> (" . $killer['username'] . ")";
				if (intval($killer['user_id']) !== $cq_user_id) {
					$cq_content = "<@" . $killer['discord_id'] . ">";
				}
			} else {
				$cq_killer_profile = "https://skulliance.io/staking/profile.php?username=" . urlencode($killer['username']);
				$cq_killer_link = "[" . $killer['username'] . "](" . $cq_killer_profile . ")";
			}
			$cq_slain = "\n\n☠️ **Slain by " . $cq_killer_link . "'s " . ($killer['card'] ?? 'court card') . "**";
			if ($cq_carbon > 0 && intval($killer['user_id']) !== $cq_user_id) {
				$cq_slain .= "\n💰 " . $killer['username'] . " collects **" . number_format($cq_carbon) . " CARBON** as the bounty.";
			}
		}
		$cq_desc = $cq_mention . " fell to the Necropolis. 💀\n\n💀 **Court Cards Defeated:** " . $cq_depth . "/12" . $cq_slain . $cq_badge_text;
		discordmsg("💀 Crypt Conquest Ended", $cq_desc, $cq_theme_url, "https://skulliance.io/staking/cryptconquest.php", "cryptconquest", $cq_avatar_url, "FF4444", $cq_author, $cq_footer, $cq_content);
	}
}

// Saves the run, then pays out and announces if it just ended -- the one
// place every action wrapper below funnels through, so none of them can
// save a completed run without also crediting/announcing it (or vice
// versa).
// Payout + Discord announce are queued here, not run inline -- see
// cryptconquestFlushPendingSideEffects() just below for why: both are
// pure side effects the render step never depends on
// (cryptconquestRenderGameArea() reads carbon_earned straight off the row
// cryptconquestSaveRun() just wrote, confirmed by reading that code path --
// payout/announce never touch that column, they only read it), yet both
// used to run synchronously, sequentially, BEFORE the caller
// (ajax/cryptconquest-action.php) ever got control back to render and
// return the game-over overlay's HTML. That's real latency (several DB
// queries, potentially a Discord webhook POST) sitting directly between
// the action finishing and the player ever seeing the result -- on a
// slow/flaky connection that's enough to make the response feel hung or
// time out client-side, which reads exactly like "the loss screen isn't
// showing." (A prior pass here wrapped both calls in try/catch instead,
// which stops a query error from crashing the whole request -- still true
// and still needed, see cryptconquestFlushPendingSideEffects() -- but
// doesn't address latency from a call that succeeds slowly.) Guest runs
// are unaffected either way: payoutCarbon/announceResult's own
// run_id<=0 guards make queuing-then-flushing them a no-op.
$GLOBALS['cryptconquest_pending_side_effects'] = $GLOBALS['cryptconquest_pending_side_effects'] ?? [];

function cryptconquestPersist($conn, &$run) {
	cryptconquestSaveRun($conn, $run);
	$GLOBALS['cryptconquest_pending_side_effects'][] = $run;
}

// Called once, after the response has already been sent to the client
// (ajax/cryptconquest-action.php and cryptconquest.php's own no-JS POST
// handler both call this right before they'd otherwise finish/exit,
// wrapping it in fastcgi_finish_request() where available so the PHP
// process keeps running these in the background instead of the client
// waiting on them). Each call is still individually try/catch-wrapped --
// this now runs AFTER the response, so a crash here can no longer take
// the overlay down with it, but it also can't just be left to throw
// uncaught (that would still hit the server's error log as a fatal, and
// on a setup without fastcgi_finish_request it would still be running
// before the connection closes) -- logged via error_log() either way.
function cryptconquestFlushPendingSideEffects($conn) {
	if (empty($GLOBALS['cryptconquest_pending_side_effects'])) return;
	$pending = $GLOBALS['cryptconquest_pending_side_effects'];
	$GLOBALS['cryptconquest_pending_side_effects'] = [];
	foreach ($pending as $run) {
		try {
			cryptconquestPayoutCarbon($conn, $run); // no-op unless status is won/lost
		} catch (\Throwable $e) {
			error_log('cryptconquestPayoutCarbon failed for run ' . intval($run['id'] ?? 0) . ': ' . $e->getMessage());
		}
		// Mirrored bounty to whoever's NFT landed the killing blow. Runs
		// BEFORE the announcement so the Discord post can name them.
		$killer = null;
		try {
			$killer = cryptconquestPayoutKiller($conn, $run);
		} catch (\Throwable $e) {
			error_log('cryptconquestPayoutKiller failed for run ' . intval($run['id'] ?? 0) . ': ' . $e->getMessage());
		}
		try {
			cryptconquestAnnounceResult($conn, $run, $killer); // no-op unless status is won/lost
		} catch (\Throwable $e) {
			error_log('cryptconquestAnnounceResult failed for run ' . intval($run['id'] ?? 0) . ': ' . $e->getMessage());
		}
	}
}

function cryptconquestDoPlay($conn, $user_id, $run_id, $indices) {
	$run = cryptconquestLoadOwnActiveRun($conn, $user_id, $run_id);
	if (!$run) return null;
	$value = cryptconquestCardsValue($run['hand'], $indices);
	$res = cryptconquestPlay($run, $indices);
	if ($res['ok']) {
		cryptconquestApplyCarbon($run, $value);
		cryptconquestPersist($conn, $run);
	}
	return ['run' => $run, 'result' => $res];
}

function cryptconquestDoYield($conn, $user_id, $run_id) {
	$run = cryptconquestLoadOwnActiveRun($conn, $user_id, $run_id);
	if (!$run) return null;
	$res = cryptconquestYield($run);
	if ($res['ok']) cryptconquestPersist($conn, $run);
	return ['run' => $run, 'result' => $res];
}

function cryptconquestDoSuffer($conn, $user_id, $run_id, $indices) {
	$run = cryptconquestLoadOwnActiveRun($conn, $user_id, $run_id);
	if (!$run) return null;
	$value = cryptconquestCardsValue($run['hand'], $indices);
	$res = cryptconquestSufferDamage($run, $indices);
	if ($res['ok']) {
		// A rejected short selection (see the engine's own comment on
		// cryptconquestSufferDamage) leaves the hand untouched and $res['ok']
		// false -- so this only ever fires for a selection that actually
		// got spent, whole-hand Last-Rally/loss included.
		cryptconquestApplyCarbon($run, $value);
		cryptconquestPersist($conn, $run);
	}
	return ['run' => $run, 'result' => $res];
}

function cryptconquestDoFlipJester($conn, $user_id, $run_id) {
	$run = cryptconquestLoadOwnActiveRun($conn, $user_id, $run_id);
	if (!$run) return null;
	$res = cryptconquestFlipJester($run);
	if ($res['ok']) cryptconquestSaveRun($conn, $run); // still active either way -- never a payout trigger
	return ['run' => $run, 'result' => $res];
}

function cryptconquestAbandonRun($conn, $user_id) {
	$run = cryptconquestGetActiveRun($conn, $user_id);
	if (!$run) return null;
	$run['status'] = 'lost';
	$run['phase'] = 'over';
	// Transient marker (never a column -- cryptconquestSaveRun() writes an
	// explicit column list). Giving up isn't being slain, so an abandoned run
	// credits no killer and pays no mirrored bounty. It also happens to close
	// the cheapest farm: start, abandon, repeat until your own NFT is the
	// current enemy.
	$run['abandoned'] = true;
	cryptconquestPersist($conn, $run);
	return $run;
}

/* ============================================================
   END CRYPT CONQUEST
   ============================================================ */

/* ============================================================
   SKULL RACER
   Pseudo-3D endless-highway racer (racing/index.html) -- reskinned
   from Jake Gordon's MIT-licensed "javascript-racer" engine, fully
   client-side (no server round-trip per frame, unlike Crypt Crawl's
   per-card action model). The ONLY server interaction is this one:
   a single fire-and-forget POST after the client has already shown
   its own "Race Complete" screen (ajax/skullracer-finalize.php),
   same "client already rendered the result, this is purely
   afterward" shape as cryptcrawl-finalize.php, just without needing
   the separate-request-for-CDN-buffering reason Crypt Crawl's split
   was for -- there's no OTHER slow game logic sharing this request
   to begin with.

   Requires table `skull_racer_runs`:
     CREATE TABLE skull_racer_runs (
       id            INT AUTO_INCREMENT PRIMARY KEY,
       user_id       INT NOT NULL,
       total_time    FLOAT NOT NULL,
       fastest_lap   FLOAT NOT NULL,
       laps          INT NOT NULL,
       carbon_earned INT NOT NULL DEFAULT 0,
       reward        TINYINT NOT NULL DEFAULT 0,
       ghost_trace   LONGTEXT NULL,
       created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
       INDEX (user_id),
       INDEX (reward)
     );
   For an existing install that already has this table:
     ALTER TABLE skull_racer_runs ADD COLUMN ghost_trace LONGTEXT NULL;

   GHOSTS (weekly-leader / all-time-leader, personal-best is 100%
   client-side and never touches this table -- see racing/index.html's
   own comment on ghostRecording/ghostPlayback). ghost_trace is a JSON
   array of [position, playerX] samples for whichever lap of the race
   was that run's OWN fastest -- not the run's full 3 laps, matching the
   same "loop your best single lap, every lap" ghost convention the
   personal-best ghost already uses, just showing someone else's best
   lap instead of your own. Only ever written for a row that, AT INSERT
   TIME, is immediately the new all-time best or the new best among
   this week's not-yet-paid-out runs (skullRacerFinalizeRun() checks
   both right after inserting) -- every other row's ghost_trace stays
   NULL, so storage never grows per-race, only per NEW record actually
   set. A row that gets dethroned later just sits there with a trace
   nobody queries again (the leader lookups always take the current
   MIN(total_time), never a specific row) -- self-limiting, no cleanup
   job needed. The weekly slot naturally rotates out on its own too:
   resetSkullRacerRuns() flips reward to 1, which drops that row out of
   every "AND sr.reward = 0" query, ghost included, without needing a
   separate reset step.

   IMPORTANT: the "is this the new best" check for ghost purposes is
   scoped to rows that ALREADY have a ghost_trace, not literally every
   row in the table. Rows inserted before this column existed can never
   have one -- if the check compared against the true all-time
   MIN(total_time) across everything, an old fast run with no trace
   would permanently block any new run from ever qualifying, and nobody
   would ever see a ghost. This means the FIRST race submitted after
   running the ALTER TABLE below automatically becomes both ghosts
   (nothing to beat yet) -- do NOT truncate/wipe this table to "start
   fresh for ghosts," that's unnecessary and destroys real race/CARBON
   history for no benefit; the scoped comparison already handles it. */

// Flat CARBON credit for simply FINISHING a race (any time), separate from
// the weekly leaderboard pool below -- same two-tier shape as Crypt Crawl
// (which pays per-card regardless of win/loss, on top of its own weekly
// pool). Starting value, not derived from anything -- adjust to taste.
define('SKULLRACER_CARBON_PER_RACE', 1000);

// Sanity floor, NOT a real physics simulation -- rejects an obviously
// fabricated submission (a hand-crafted POST straight to
// ajax/skullracer-finalize.php claiming a 5-second race) without needing
// to re-simulate the actual run server-side. Derived from the track's own
// constants in racing/index.html: trackLength (1341000) / maxSpeed (12000)
// = ~111.75s for one lap at an impossible constant top speed with zero
// curves, collisions, or braking -- the fastest any lap could EVER be,
// even for a theoretical perfect run. Floored to 100s/lap (a hair under
// that theoretical impossible minimum, so it never false-rejects a
// genuine top-tier run) and 3 laps' worth for the whole-race floor.
// MANUALLY kept in sync with racing/index.html's own constants -- nothing
// enforces that automatically, same caveat as common.js's SPRITES object
// (see racing/common.js's own comment on that one). If trackLength,
// maxSpeed, or the lap count ever change there, update these too.
define('SKULLRACER_MIN_LAP_TIME', 100);
define('SKULLRACER_MIN_TOTAL_TIME', 300);
define('SKULLRACER_EXPECTED_LAPS', 3);

// Ghost trace recording rate -- racing/index.html's own `fps` constant
// (update() ticks/sec, one [position, playerX] sample per tick). Same
// manual-sync caveat as the constants above: kept in sync by hand, nothing
// enforces it automatically.
define('SKULLRACER_GHOST_TICK_RATE', 60);
define('SKULLRACER_GHOST_MAX_SAMPLES', 20000); // ~5.5min of recording -- generous upper bound, just to reject an absurdly oversized payload outright

// Structural sanity check on an uploaded ghost trace, NOT a physics replay
// -- same "reject obviously fabricated, don't re-simulate" spirit as the
// SKULLRACER_MIN_* floors above. Returns the decoded array on success, or
// null if anything about it looks wrong. Checked before a trace is ever
// allowed to become a weekly/all-time leader-ghost, since those get
// rendered client-side to EVERY other player, not just shown back to
// whoever submitted it -- a bad trace here is a bad experience for
// everyone, not just self-inflicted.
function skullRacerValidateGhostTrace($trace_json, $claimed_lap_time) {
	if (!is_string($trace_json) || $trace_json === '') return null;
	$trace = json_decode($trace_json, true);
	if (!is_array($trace) || count($trace) < 10 || count($trace) > SKULLRACER_GHOST_MAX_SAMPLES) return null;

	$claimed_lap_time = floatval($claimed_lap_time);
	if ($claimed_lap_time < SKULLRACER_MIN_LAP_TIME) return null; // same impossible-lap floor as the fastest_lap field elsewhere -- a trace can be internally consistent and still claim a physically impossible time
	$expected = $claimed_lap_time * SKULLRACER_GHOST_TICK_RATE;
	if (abs(count($trace) - $expected) > $expected * 0.25) return null; // sample count should roughly match the claimed lap duration

	$last_pos = null;
	foreach ($trace as $sample) {
		if (!is_array($sample) || count($sample) !== 2) return null;
		list($pos, $player_x) = array_values($sample);
		if (!is_numeric($pos) || !is_numeric($player_x)) return null;
		if ($player_x < -3.5 || $player_x > 3.5) return null; // matches the in-game Util.limit(playerX, -3, 3) clamp, with a little float slack
		if ($last_pos !== null) {
			$delta = floatval($pos) - $last_pos;
			// Forward-only cap -- a real collision (hitting a car or an
			// off-road sprite) resets position to just behind whatever was
			// hit, which can be a large BACKWARD jump if you were going fast
			// and the obstacle was some distance down the track from your
			// immediately-preceding position. That's normal, honest,
			// frequent gameplay, not fabrication -- a symmetric bound here
			// rejected real human races that crashed even once during their
			// best lap. Forward progress has no legitimate reason to ever
			// jump like that (BOOST_SPEED is ~300 units/tick, generous
			// headroom at 500), so only that direction is worth capping --
			// there's no cheating incentive to fake a backward jump either.
			if ($delta > 500) return null;
		}
		$last_pos = floatval($pos);
	}
	return $trace;
}

// Called from ajax/skullracer-finalize.php. $token is a client-generated
// one-time string (Date.now()+Math.random(), see racing/index.html) purely
// to guard against the same fetch() firing twice (a flaky connection
// retry, a double-tap on "Race Again" racing to finishRace() twice) --
// not a security boundary, just deduping, same spirit as Crypt Crawl's
// $_SESSION['cryptcrawl_finalized_runs'] guard. Capped list so a long
// session (many races) doesn't grow this unbounded.
function skullRacerFinalizeRun($conn, $user_id, $total_time, $fastest_lap, $laps, $token, $ghost_trace_json = null, $ghost_lap_time = 0) {
	$user_id = intval($user_id);
	if ($user_id <= 0) return; // guest -- no session, nothing to save

	$token = trim(strval($token));
	if ($token !== '') {
		if (!empty($_SESSION['skullracer_finalized_tokens'][$token])) return; // already processed this exact submission
		$_SESSION['skullracer_finalized_tokens'][$token] = true;
		if (count($_SESSION['skullracer_finalized_tokens']) > 20) {
			// Drop the oldest entries -- only recent duplicates are worth
			// guarding against, not a lifetime ledger in the session.
			$_SESSION['skullracer_finalized_tokens'] = array_slice($_SESSION['skullracer_finalized_tokens'], -20, null, true);
		}
	}

	$total_time  = floatval($total_time);
	$fastest_lap = floatval($fastest_lap);
	$laps        = intval($laps);

	// Reject anything that isn't a plausible finished race BEFORE it ever
	// touches the table -- see SKULLRACER_MIN_*'s own comment for where
	// these floors come from.
	if ($laps !== SKULLRACER_EXPECTED_LAPS) return;
	if ($total_time < SKULLRACER_MIN_TOTAL_TIME) return;
	if ($fastest_lap < SKULLRACER_MIN_LAP_TIME) return;
	if ($fastest_lap > $total_time) return; // a single lap can't be longer than the whole race

	$carbon = SKULLRACER_CARBON_PER_RACE;
	$conn->query("
		INSERT INTO skull_racer_runs (user_id, total_time, fastest_lap, laps, carbon_earned, reward, created_at)
		VALUES ($user_id, $total_time, $fastest_lap, $laps, $carbon, 0, NOW())
	");
	$run_id = $conn->insert_id;
	if ($run_id <= 0) return;

	updateBalance($conn, $user_id, 15, $carbon); // 15 = CARBON, same project_id every other weekly-leaderboard game credits through
	logCredit($conn, $user_id, $carbon, 15);

	// Ghost -- only ever persisted if THIS run is immediately the new
	// all-time best or the new best among this week's not-yet-paid-out
	// runs. Deliberately compared against only OTHER rows that ALREADY
	// have a ghost_trace, not literally every row -- rows from before this
	// feature shipped never got a trace recorded and never can, so if this
	// checked against the true all-time MIN(total_time) across everything,
	// an old fast run with no trace would permanently block any new run
	// from ever becoming a ghost, and nobody would ever see one. Comparing
	// against only trace-having rows means the first race submitted after
	// the ALTER TABLE automatically qualifies (nothing to beat yet), and it
	// only gets replaced by something that's actually faster among
	// ghost-eligible runs from then on. The real leaderboard rankings/
	// payouts elsewhere are untouched -- this only decides who holds the
	// ghost slot, not who's actually #1.
	if ($ghost_trace_json !== null) {
		$is_leader = false;
		$best_r = $conn->query("SELECT MIN(total_time) AS best FROM skull_racer_runs WHERE id != $run_id AND ghost_trace IS NOT NULL");
		if ($best_r) {
			$best_row = $best_r->fetch_assoc();
			if ($best_row['best'] === null || $total_time <= floatval($best_row['best'])) $is_leader = true;
		}
		if (!$is_leader) {
			$best_weekly_r = $conn->query("SELECT MIN(total_time) AS best FROM skull_racer_runs WHERE id != $run_id AND reward = 0 AND ghost_trace IS NOT NULL");
			if ($best_weekly_r) {
				$best_weekly_row = $best_weekly_r->fetch_assoc();
				if ($best_weekly_row['best'] === null || $total_time <= floatval($best_weekly_row['best'])) $is_leader = true;
			}
		}
		if ($is_leader) {
			$validated_trace = skullRacerValidateGhostTrace($ghost_trace_json, $ghost_lap_time);
			if ($validated_trace !== null) {
				$escaped_trace = $conn->real_escape_string(json_encode($validated_trace));
				$conn->query("UPDATE skull_racer_runs SET ghost_trace = '$escaped_trace' WHERE id = $run_id");
			}
		}
	}

	$run = ['id' => $run_id, 'user_id' => $user_id, 'total_time' => $total_time, 'fastest_lap' => $fastest_lap, 'carbon_earned' => $carbon];
	try {
		skullRacerAnnounceResult($conn, $run);
	} catch (\Throwable $e) {
		error_log('skullRacerAnnounceResult failed for run ' . $run_id . ': ' . $e->getMessage());
	}
}

// True if $total_time beats this user's best among their OTHER runs (lower
// is better here, opposite of cryptcrawlIsNewBestDepth's "deeper is
// better" -- same exclude-the-just-saved-row-by-id reasoning as that one).
function skullRacerIsNewBest($conn, $user_id, $current_run_id, $total_time) {
	$user_id = intval($user_id);
	$current_run_id = intval($current_run_id);
	$result = $conn->query("SELECT MIN(total_time) AS best FROM skull_racer_runs WHERE user_id = $user_id AND id != $current_run_id");
	if ($result && $result->num_rows > 0) {
		$row = $result->fetch_assoc();
		if ($row['best'] === null) return true; // no prior runs at all -- first finish is your best by definition
		return floatval($total_time) < floatval($row['best']);
	}
	return true;
}

// Same idea as skullRacerIsNewBest above, on the lap rather than the race.
// Worth its own badge because the two genuinely come apart: a scrappy race
// can still contain your quickest lap ever, and that is now a thing you can
// win a payout for.
function skullRacerIsNewBestLap($conn, $user_id, $current_run_id, $fastest_lap) {
	$user_id = intval($user_id);
	$current_run_id = intval($current_run_id);
	$result = $conn->query("SELECT MIN(fastest_lap) AS best FROM skull_racer_runs WHERE user_id = $user_id AND id != $current_run_id");
	if ($result && $result->num_rows > 0) {
		$row = $result->fetch_assoc();
		if ($row['best'] === null) return true;
		return floatval($fastest_lap) < floatval($row['best']);
	}
	return true;
}

// Fetches the CURRENT weekly-leader and all-time-leader ghost traces (each
// possibly null if nobody's set a qualifying time with a valid trace yet).
// Deliberately keyed off "best run that HAS a stored trace" rather than
// literally re-deriving the leaderboard's own #1 spot -- in virtually all
// cases they're the same row (skullRacerFinalizeRun() writes the trace
// exactly when a run becomes a leader), but if a submission's trace ever
// failed validation or never uploaded, this quietly falls back to the best
// run that DID save one rather than showing nothing. Includes each row's
// own id so the client can tell when the weekly and all-time ghost are
// literally the same run (one person holding both records at once) and
// skip rendering the lower tier's duplicate on top of the higher one.
// avatar_url: same discord_id+avatar -> CDN URL convention used by every
// other leaderboard on the platform (see e.g. the realm leaderboard around
// db.php's own $avatar_url = ".../avatars/".$discord_id."/".$avatar.".jpg"
// building), except null instead of the usual skull.png fallback -- the
// racer's own car sprite already IS a skull (see racing/index.html's
// avatar-decal comment), so "no avatar linked" should just leave that
// skull alone rather than stamp a second, generic one on top of it.
function skullRacerAvatarUrl($discord_id, $avatar) {
	return ($discord_id && $avatar) ? avatar_url($discord_id, $avatar) : null;
}

function skullRacerGetGhosts($conn) {
	$ghosts = ['weekly' => null, 'alltime' => null];

	$alltime_r = $conn->query("
		SELECT sr.id, sr.total_time, sr.ghost_trace, u.username, u.discord_id, u.avatar
		FROM skull_racer_runs sr
		INNER JOIN users u ON u.id = sr.user_id
		WHERE sr.ghost_trace IS NOT NULL
		ORDER BY sr.total_time ASC
		LIMIT 1
	");
	if ($alltime_r && $alltime_r->num_rows > 0) {
		$row = $alltime_r->fetch_assoc();
		$ghosts['alltime'] = ['id' => intval($row['id']), 'username' => $row['username'], 'total_time' => floatval($row['total_time']), 'trace' => json_decode($row['ghost_trace'], true), 'avatar_url' => skullRacerAvatarUrl($row['discord_id'], $row['avatar'])];
	}

	$weekly_r = $conn->query("
		SELECT sr.id, sr.total_time, sr.ghost_trace, u.username, u.discord_id, u.avatar
		FROM skull_racer_runs sr
		INNER JOIN users u ON u.id = sr.user_id
		WHERE sr.ghost_trace IS NOT NULL AND sr.reward = 0
		ORDER BY sr.total_time ASC
		LIMIT 1
	");
	if ($weekly_r && $weekly_r->num_rows > 0) {
		$row = $weekly_r->fetch_assoc();
		$ghosts['weekly'] = ['id' => intval($row['id']), 'username' => $row['username'], 'total_time' => floatval($row['total_time']), 'trace' => json_decode($row['ghost_trace'], true), 'avatar_url' => skullRacerAvatarUrl($row['discord_id'], $row['avatar'])];
	}

	return $ghosts;
}

// user_id currently in 1st (lowest best total_time) -- same shape as
// cryptcrawlLeaderboardLeaderUserId, ranking direction flipped since a
// race is won by being FASTEST, not by accumulating the most wins.
// $mode 'race' ranks on best total_time, 'lap' on best fastest_lap -- the same
// two orderings checkSkullRacerLeaderboard() uses, so a "#1" badge in Discord
// always agrees with the board it names.
function skullRacerLeaderboardLeaderUserId($conn, $weekly = false, $mode = 'race') {
	$where = $weekly ? "AND sr.reward = 0" : "";
	$order = ($mode === 'lap') ? "MIN(sr.fastest_lap) ASC" : "MIN(sr.total_time) ASC";
	$result = $conn->query("
		SELECT u.id AS user_id
		FROM skull_racer_runs sr
		INNER JOIN users u ON u.id = sr.user_id
		WHERE 1=1 $where
		GROUP BY u.id
		ORDER BY $order
		LIMIT 1
	");
	if ($result && $result->num_rows > 0) {
		return intval($result->fetch_assoc()['user_id']);
	}
	return null;
}

// Random box-art image for a Discord post's embed image -- front cover,
// back cover, or the front cartridge, picked fresh each call so repeated
// notifications don't all look identical. Back CARTRIDGE deliberately left
// out (it's a plain gray cartridge back with just a caution label -- not
// worth showing off in a notification the way the other three are).
function skullRacerRandomBoxArt() {
	$options = array(
		"https://skulliance.io/staking/racing/images/skullracer.jpg",       // front cover
		"https://skulliance.io/staking/racing/images/backcover.jpg",        // back cover
		"https://skulliance.io/staking/racing/images/front-cartridge.png",  // front cartridge
	);
	return $options[array_rand($options)];
}

// Live "just finished a race" Discord post -- same shape as
// cryptcrawlAnnounceResult (fresh DB lookup by user_id, never
// $_SESSION['userData'], for the same mobile-Safari-session-restore
// reason documented there). Posts to the "skullracer" channel (see
// webhooks.php) -- the weekly leaderboard summary below posts to the
// default/notifications webhook instead, same split every other game
// here uses.
function skullRacerAnnounceResult($conn, $run) {
	$sr_user_id = intval($run['user_id']);
	if ($sr_user_id <= 0) return;
	$user_r = $conn->query("SELECT username, discord_id, avatar FROM users WHERE id = $sr_user_id LIMIT 1");
	if (!$user_r || !$user_r->num_rows) return;
	$user_row = $user_r->fetch_assoc();
	if (empty($user_row['discord_id'])) return;

	$sr_username   = !empty($user_row['username']) ? $user_row['username'] : 'Unknown';
	$sr_discord    = $user_row['discord_id'];
	$sr_avatar     = $user_row['avatar'] ?? '';
	$sr_avatar_url = ($sr_discord && $sr_avatar) ? avatar_url($sr_discord, $sr_avatar) : "";
	$sr_profile    = "https://skulliance.io/staking/profile.php?username=" . urlencode($sr_username);
	$sr_mention    = "<@" . $sr_discord . ">";
	$sr_author     = array("name" => $sr_username, "icon_url" => $sr_avatar_url, "url" => $sr_profile);

	// Checked AFTER this run is already saved, so "best"/"leader" both
	// reflect the world including this very run -- same ordering
	// cryptcrawlAnnounceResult uses for the same reason.
	// Race badges and lap badges are tracked separately because the two
	// boards pay separately now -- a player wants to know they just took the
	// lap crown even in a race they otherwise threw away, and "personal best"
	// alone couldn't tell them which of the two it meant.
	$badges = array();
	if (skullRacerIsNewBest($conn, $sr_user_id, intval($run['id']), floatval($run['total_time']))) {
		$badges[] = "🏅 **New personal best race!**";
	}
	if (skullRacerIsNewBestLap($conn, $sr_user_id, intval($run['id']), floatval($run['fastest_lap']))) {
		$badges[] = "⚡ **New personal best lap!**";
	}
	if (skullRacerLeaderboardLeaderUserId($conn, false, 'race') === $sr_user_id) {
		$badges[] = "👑 **#1 Race All-Time!**";
	}
	if (skullRacerLeaderboardLeaderUserId($conn, true, 'race') === $sr_user_id) {
		$badges[] = "🔥 **#1 Race This Week!**";
	}
	if (skullRacerLeaderboardLeaderUserId($conn, false, 'lap') === $sr_user_id) {
		$badges[] = "👑 **#1 Lap All-Time!**";
	}
	if (skullRacerLeaderboardLeaderUserId($conn, true, 'lap') === $sr_user_id) {
		$badges[] = "🔥 **#1 Lap This Week!**";
	}
	$sr_badge_text = $badges ? ("\n\n" . implode("\n", $badges)) : "";

	$sr_carbon = intval($run['carbon_earned'] ?? 0);
	$sr_footer = ["text" => "+" . number_format($sr_carbon) . " CARBON earned", "icon_url" => "https://skulliance.io/staking/icons/carbon.png"];
	// Same format as the race-complete screen the player just looked at --
	// see skullRacerFormatTime()'s own comment for why that matters.
	$sr_desc   = $sr_mention . " finished a race! 🏁\n\n⏱️ **Total Time:** " . skullRacerFormatTime($run['total_time']) . "\n🏎️ **Fastest Lap:** " . skullRacerFormatTime($run['fastest_lap']) . $sr_badge_text;

	discordmsg("🏁 Skull Racer Finished", $sr_desc, skullRacerRandomBoxArt(), "https://skulliance.io/staking/skullracer.php", "skullracer", $sr_avatar_url, "00C8A0", $sr_author, $sr_footer);
}

// Format a Skull Racer time the way the GAME does, so a player comparing the
// leaderboard against the race-complete screen sees the same string.
//
// This is a deliberate port of formatTime() in racing/index.html (search that
// file for "function formatTime") -- dot-separated M.SS.T, tenths truncated
// rather than rounded, and the minutes part dropped entirely under a minute.
// Keep the two in step; a lap reading 1.44.0 in-game must read 1.44.0 here.
//
// It exists because the leaderboard used to print raw seconds with an "s"
// ("104.1s") while the game printed "1.44.0" for the identical lap. Those are
// the same number, but nobody reading them side by side would guess that, and
// a player duly reported it as the leaderboard showing a lap he'd never
// driven. Two formats for one quantity is the bug; the data was always right.
function skullRacerFormatTime($seconds) {
	$seconds = max(0, floatval($seconds));
	$minutes = floor($seconds / 60);
	$secs    = floor($seconds - ($minutes * 60));
	$tenths  = floor(10 * ($seconds - floor($seconds)));
	if ($minutes > 0)
		return $minutes . '.' . ($secs < 10 ? '0' : '') . $secs . '.' . $tenths;
	return $secs . '.' . $tenths;
}

// Skull Racer leaderboard -- same shape as checkCryptCrawlLeaderboard,
// ranked by each user's own BEST (lowest) total_time instead of most wins,
// fastest_lap as the tiebreak. $weekly filters to runs not yet counted
// toward a payout (reward=0, reset by resetSkullRacerRuns() below);
// $rewards actually pays out and is only ever called from rewards.php's
// cron-triggered endpoint.
function checkSkullRacerLeaderboard($conn, $weekly=false, $rewards=false, $mode='race') {
	$carbon = 50000;
	$where  = ($weekly || $rewards) ? "AND sr.reward = 0" : "";
	$is_lap = ($mode === 'lap');

	// Two boards off the same rows, differing only in what they sort on.
	// 'race' ranks your best 3-lap total; 'lap' ranks your single quickest
	// lap from any race. Each pays its own 50,000 pool, so topping both is
	// 100,000 -- deliberate: they reward different driving. A clean, careful
	// three laps wins the race board; one perfect lap wins the lap board even
	// if you wrecked the rest of that race.
	$order = $is_lap ? "best_lap ASC, best_time ASC" : "best_time ASC, best_lap ASC";

	$sql = "
		SELECT
			u.id AS user_id, u.username, u.discord_id, u.avatar, u.visibility,
			MIN(sr.total_time)  AS best_time,
			MIN(sr.fastest_lap) AS best_lap,
			COUNT(*)            AS races
		FROM skull_racer_runs sr
		INNER JOIN users u ON u.id = sr.user_id
		WHERE 1=1 $where
		GROUP BY u.id
		ORDER BY $order
	";
	$result = $conn->query($sql);

	if ($result && $result->num_rows > 0) {
		$fireworks          = false;
		$leaderboardCounter = 0;
		$last_score         = null;
		$third_score        = null;
		$description        = "";
		$counter            = 0;
		$lb_rows            = [];

		while ($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			// Composite score tuple for tie-detection -- rounded to 0.1s so
			// two runs that differ only in float noise below display
			// precision don't spuriously split into separate ranks.
			// Ordered to match $order above, so the metric this board actually
			// ranks on is the FIRST element -- otherwise two drivers tied on
			// the ranked metric but differing on the other would be treated as
			// separate ranks on the lap board (and vice versa), and the podium
			// would disagree with the ordering.
			$score = $is_lap
				? [round(floatval($row['best_lap']), 1),  round(floatval($row['best_time']), 1)]
				: [round(floatval($row['best_time']), 1), round(floatval($row['best_lap']), 1)];

			if ($leaderboardCounter <= 3) {
				global $leaderboard_top3;
				$leaderboard_top3[] = [
					'username'   => $row['username'],
					'discord_id' => $row['discord_id'],
					'avatar'     => $row['avatar'],
					'visibility' => $row['visibility'],
					'score'      => skullRacerFormatTime($is_lap ? $row['best_lap'] : $row['best_time']),
				];
			}

			$trophy = "";
			if ($leaderboardCounter == 1) {
				$trophy = "first";
			} elseif ($leaderboardCounter == 2) {
				$trophy = ($last_score != $score) ? "second" : "first";
				if ($last_score == $score) $leaderboardCounter--;
			} elseif ($leaderboardCounter == 3) {
				if ($last_score != $score) { $trophy = "third"; $third_score = $score; }
				else { $trophy = "second"; $leaderboardCounter--; }
			} elseif ($leaderboardCounter > 3 && $third_score == $score) {
				$trophy = "third"; $leaderboardCounter--;
			} elseif ($leaderboardCounter > 3 && $last_score == $score) {
				$leaderboardCounter--;
			}

			if (isset($_SESSION['userData']['user_id']) && $_SESSION['userData']['user_id'] == $row['user_id']) $fireworks = true;

			$highlight  = isset($_SESSION['userData']['user_id']) && $row['user_id'] == $_SESSION['userData']['user_id'];
			$avatar_url = avatar_url($row['discord_id'], $row['avatar']);
			$name_html  = "<a href='profile.php?username=" . urlencode($row['username']) . "'>" . htmlspecialchars($row['username']) . "</a>";
			$reward_col = ($weekly || $rewards) ? number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND" : '';
			// Both boards show both numbers; the one being ranked on leads, so
			// the column you're reading down matches the order of the rows.
			//
			// Best Lap is MIN(fastest_lap) across EVERY race this user has run
			// (see the GROUP BY above), not the best lap from their best race
			// -- so it is already the all-time personal best a player expects
			// it to be, which is exactly what makes it rankable on its own.
			$stats      = $is_lap ? [
				'Best Lap'    => skullRacerFormatTime($row['best_lap']),
				'Best Time'   => skullRacerFormatTime($row['best_time']),
				'Races'       => number_format($row['races']),
			] : [
				'Best Time'   => skullRacerFormatTime($row['best_time']),
				'Best Lap'    => skullRacerFormatTime($row['best_lap']),
				'Races'       => number_format($row['races']),
			];
			$lb_rows[] = ['rank' => $leaderboardCounter, 'trophy' => $trophy, 'avatar_url' => $avatar_url, 'name' => $name_html, 'highlight' => $highlight, 'stats' => $stats, 'reward' => $reward_col];
			$last_score = $score;

			if ($rewards) {
				updateBalance($conn, $row['user_id'], 15, round($carbon / $leaderboardCounter));
				logCredit($conn, $row['user_id'], round($carbon / $leaderboardCounter), 15);
				if ($counter <= 45) {
					// Lead with whichever time won them the placing.
					$headline = $is_lap
						? "Best Lap: " . skullRacerFormatTime($row['best_lap']) . ", Best Time: " . skullRacerFormatTime($row['best_time'])
						: "Best Time: " . skullRacerFormatTime($row['best_time']) . ", Best Lap: " . skullRacerFormatTime($row['best_lap']);
					$description .= "- " . (($leaderboardCounter < 10) ? "0" : "") . $leaderboardCounter . " <@" . $row['discord_id'] . "> " . $headline . "\r\n";
					$description .= "        " . number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND\r\n";
				}
			}
		}

		if ($rewards) {
			// NOTE: resetSkullRacerRuns() is deliberately NOT called here any
			// more -- rewards.php runs this function twice (race board, then
			// lap board) off the same reward=0 rows, and resetting inside
			// would flip every row to reward=1 after the FIRST board, leaving
			// the second to find nothing and silently pay nobody. The reset
			// now happens once in rewards.php after both have paid. Keep it
			// there; moving it back in here re-breaks the lap payout in a way
			// that looks like "nobody raced this week".
			discordmsg(
				$is_lap ? "🏎️ Weekly Skull Racer Best Lap Results" : "🏁 Weekly Skull Racer Leaderboard Results",
				$description, skullRacerRandomBoxArt(), "https://skulliance.io/staking/leaderboards.php"
			);
		}
		renderLeaderboardList($lb_rows);
		if ($fireworks) fireworks();
	} else {
		$scope = ($weekly || $rewards) ? "for the week" : "";
		echo "<p>No Skull Racer races have been completed yet $scope.</p>";
		$fallback = $is_lap ? 'skullracer-laps' : 'skullracer';
		$fb_label = $is_lap ? 'View All Skull Racer Laps' : 'View All Skull Racer Races';
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterby" value="' . $fallback . '"><input type="submit" class="small-button" value="' . $fb_label . '"></form><br><br>';
		echo '<img style="width:100%;" src="images/todolist.png"/>';
	}
}

function resetSkullRacerRuns($conn) {
	$sql = "UPDATE skull_racer_runs SET reward = 1 WHERE reward = 0";
	if ($conn->query($sql) !== TRUE) {
		echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

/* ============================================================
   END SKULL RACER
   ============================================================ */

/* ============================================================
   SARCOPHAGUS  (the pinball table, /staking/pinball.php)
   ============================================================
   Soft-launched 2026-12-28. Same two-tier shape as Skull Racer and
   Crypt Crawl: a flat CARBON credit for finishing a game at all, and
   a weekly pool split down a leaderboard.

   Requires table `sarcophagus_runs`:
     CREATE TABLE sarcophagus_runs (
       id            INT AUTO_INCREMENT PRIMARY KEY,
       user_id       INT NOT NULL,
       score         BIGINT NOT NULL,
       best_floor    TINYINT NOT NULL DEFAULT 0,
       skulls        INT NOT NULL DEFAULT 0,
       raids         INT NOT NULL DEFAULT 0,
       wardens       INT NOT NULL DEFAULT 0,
       secs          INT NOT NULL DEFAULT 0,
       carbon_earned INT NOT NULL DEFAULT 0,
       reward        TINYINT NOT NULL DEFAULT 0,
       created_at    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
       INDEX (user_id),
       INDEX (reward),
       INDEX (score)
     );

   sarcophagus-migrate.php creates it; visiting that page as admin is
   the whole migration.

   WHY THE EXTRA COLUMNS. score is what ranks, but a pinball score on
   its own tells a player nothing about HOW the game went, and the
   board is read far more often than it is topped. best_floor, skulls,
   raids and wardens are the four things the table actually asks of
   you -- climb, collect, lock, kill -- so the row reads as a report
   rather than a number. They cost one INT each and no extra query.
   ============================================================ */

/* Flat credit for finishing a game, in line with Skull Racer's
   SKULLRACER_CARBON_PER_RACE. A Sarcophagus game is three balls and
   runs longer than a race, so if anything this is conservative --
   deliberately, for a soft launch. Raise it once there is a week of
   real plays to look at. */
define('SARCOPHAGUS_CARBON_PER_GAME', 1000);

/* The weekly pool, split harmonically down the board exactly as every
   other weekly game splits its own: rank 1 takes the pool, rank 2 half
   of it, rank 3 a third. 50,000 matches Obscura and each of Skull
   Racer's two boards. */
define('SARCOPHAGUS_CARBON', 50000);

/* Sanity floors and ceilings. These reject a hand-crafted POST, not a
   good player -- the same spirit as SKULLRACER_MIN_*, and the same
   caveat: they are kept in step with the game by hand.

   BALLS is exactly what pinball-engine.js calls ballsPerGame. A
   submission claiming any other number did not come from the game.

   SECS floors a complete three-ball game at twenty seconds. The
   shortest honest game is three balls drained straight down the
   middle, which takes longer than that even when the player is not
   trying.

   SCORE's ceiling was set at two billion on the reasoning that the
   only bigger number ever seen -- 24.4 billion -- came from the
   boss-raid exploit closed the same day, so two billion sat
   "comfortably above any honest game observed". That reasoning was
   wrong, and it was wrong in the direction that hurts players.

   WITHIN HOURS OF LAUNCH a member posted a game over the ceiling and
   was told his score could not be counted because it was out of range.
   He lost the lot: no rank, no CARBON, no trait, on what he described
   as the best ball he had ever played. Another member reached 1.8
   billion, which cleared it only by a whisker. "Observed since" meant
   observed over a few hours by two people, and a ceiling derived from
   that is a guess wearing a measurement's clothes.

   THE CEILING CANNOT DO THE JOB IT WAS GIVEN. It was meant to stop a
   fabricated POST, but anybody hand-crafting one would simply write a
   number under the limit -- while an honest player having the game of
   their life writes one over it. It only ever catches the honest case.
   What actually closed the exploit was the qualified-lock gate on the
   Warden, not this number.

   So it is a sanity bound now and nothing more: a trillion, which is
   three orders of magnitude above anything real play has produced and
   still refuses a payload with a nonsense number in it. The column is
   BIGINT and PHP is 64-bit here, so neither overflows. */
define('SARCOPHAGUS_BALLS', 3);
define('SARCOPHAGUS_MIN_SECS', 20);
define('SARCOPHAGUS_MAX_SCORE', 1000000000000);

/*
 * Called from ajax/sarcophagus-finalize.php at GAME OVER, once per
 * game. $token is the client's one-time string, guarding a double
 * fetch the same way skullRacerFinalizeRun() does.
 *
 * Returns the CARBON credited, or 0 if the submission was refused or
 * the player is a guest -- the endpoint reports that back so the page
 * can say "signed out" rather than silently paying nothing.
 *
 * $run_id comes back by reference because sarcophagusIsNewBest() needs
 * to exclude the row this call just wrote, and the caller has no other
 * way to name it. 0 whenever nothing was saved.
 */
function sarcophagusFinalizeRun($conn, $user_id, $score, $balls, $best_floor, $skulls, $raids, $wardens, $secs, $token, &$run_id = null, &$why = null) {
	$run_id = 0; $why = '';
	$user_id = intval($user_id);
	if ($user_id <= 0) return 0;              /* guest -- nothing to save */

	$token = trim(strval($token));
	if ($token !== '') {
		if (!empty($_SESSION['sarcophagus_tokens'][$token])) { $why = 'already saved'; return 0; }
		$_SESSION['sarcophagus_tokens'][$token] = true;
		if (count($_SESSION['sarcophagus_tokens']) > 20) {
			$_SESSION['sarcophagus_tokens'] = array_slice($_SESSION['sarcophagus_tokens'], -20, null, true);
		}
	}

	$score      = (float) $score;
	$balls      = intval($balls);
	$best_floor = intval($best_floor);
	$skulls     = intval($skulls);
	$raids      = intval($raids);
	$wardens    = intval($wardens);
	$secs       = intval($secs);

	/*
	 * EACH REFUSAL NAMES ITSELF NOW. It used to return a bare 0 and the
	 * card said nothing at all, which is how a report of "I played and I
	 * am not on the leaderboard" arrived with no way to tell whether the
	 * game was too short, the player was signed out, or the save was
	 * broken -- the three look identical from the outside and only one of
	 * them is a bug. Silence was the right call for a FAILURE; it is the
	 * wrong call for a RULE the player can do something about.
	 */
	if ($balls !== SARCOPHAGUS_BALLS)   { $why = 'a game is ' . SARCOPHAGUS_BALLS . ' balls'; return 0; }
	if ($score < 0 || $score > SARCOPHAGUS_MAX_SCORE) { $why = 'score out of range'; return 0; }
	if ($secs < SARCOPHAGUS_MIN_SECS)   { $why = 'too short to count'; return 0; }
	/* The four stat columns are reported by the client and ranked on
	   by nothing, but a nonsense value would still print on the board,
	   so they are clamped to what the table can actually produce. */
	if ($best_floor < 0 || $best_floor > 4) $best_floor = 0;
	if ($skulls  < 0 || $skulls  > 999) $skulls  = 0;
	if ($raids   < 0 || $raids   > 999) $raids   = 0;
	if ($wardens < 0 || $wardens > 999) $wardens = 0;
	if ($secs > 86400) $secs = 0;

	$score_i = (int) round($score);
	$carbon  = SARCOPHAGUS_CARBON_PER_GAME;

	$sql = sprintf(
		"INSERT INTO sarcophagus_runs
		   (user_id, score, best_floor, skulls, raids, wardens, secs, carbon_earned, reward, created_at)
		 VALUES (%d, %d, %d, %d, %d, %d, %d, %d, 0, NOW())",
		$user_id, $score_i, $best_floor, $skulls, $raids, $wardens, $secs, $carbon);
	if (!$conn->query($sql)) {
		error_log('sarcophagusFinalizeRun: ' . $conn->error);
		$why = 'could not be saved';
		return 0;
	}
	$run_id = (int) $conn->insert_id;
	if ($run_id <= 0) return 0;

	updateBalance($conn, $user_id, 15, $carbon);   /* 15 = CARBON */
	logCredit($conn, $user_id, $carbon, 15);

	/* AFTER the row and the credit, so the post can say "personal best"
	   and "#1" about the game it is announcing, and quote the CARBON it
	   actually paid. sarcophagusAnnounceResult() is silent for anyone
	   with no Discord linked. */
	sarcophagusAnnounceResult($conn, array(
		'id'            => $run_id,
		'user_id'       => $user_id,
		'score'         => $score_i,
		'best_floor'    => $best_floor,
		'skulls'        => $skulls,
		'wardens'       => $wardens,
		'secs'          => $secs,
		'carbon_earned' => $carbon,
	));

	/*
	 * NO TRAIT IS AWARDED HERE. ajax/dhc-claim-drop.php is the one
	 * endpoint that grants one, and it already carries the daily cap of
	 * three, the qualifying floor, the band-to-tier mapping and the
	 * category rotation. The page claims through it after this returns,
	 * exactly as every other game does -- awarding from here as well
	 * would be a second door into the ledger with none of those rules
	 * behind it.
	 */

	return $carbon;
}

/*
 * A RANDOM FLOOR, as the embed's image.
 *
 * The three images ARE the three playfields: each is that deck's plate
 * decoded straight out of pinball-plate.js, which is the same data the
 * game draws from, so what a post shows is the board somebody just
 * played rather than a piece of promotional art of it.
 *
 * Picked fresh per call, the same reason skullRacerRandomBoxArt() does
 * it: a channel where every post carries one identical picture stops
 * being looked at.
 */
function sarcophagusRandomStageArt() {
	$options = array(
		"https://skulliance.io/staking/images/sarcophagus/the-pit.webp",
		"https://skulliance.io/staking/images/sarcophagus/the-crypt.webp",
		"https://skulliance.io/staking/images/sarcophagus/the-vault.webp",
	);
	return $options[array_rand($options)];
}

/*
 * Who currently leads the board, or null. $weekly reads the unpaid rows,
 * which is what "this week" means here -- see checkSarcophagusLeaderboard().
 */
function sarcophagusLeaderboardLeaderUserId($conn, $weekly = false) {
	$where = $weekly ? "WHERE reward = 0" : "";
	$r = $conn->query("
		SELECT user_id
		FROM sarcophagus_runs
		$where
		ORDER BY score DESC, best_floor DESC, id ASC
		LIMIT 1
	");
	if (!$r || !$r->num_rows) return null;
	return intval($r->fetch_assoc()['user_id']);
}

/*
 * "Somebody just finished a game" -- posted to the game's own Discord
 * channel, the same shape and for the same reasons as
 * skullRacerAnnounceResult(): a fresh lookup by user_id rather than
 * $_SESSION, because a mobile Safari session restore can hand this the
 * wrong player.
 *
 * CALLED AFTER THE ROW IS SAVED, so "personal best" and "#1" both
 * account for the game being announced. A player who just took the
 * lead should read that they took it, not that they nearly did.
 *
 * Silent for anyone with no Discord linked: there is nobody to mention.
 */
function sarcophagusAnnounceResult($conn, $run) {
	$sa_user_id = intval($run['user_id']);
	if ($sa_user_id <= 0) return;
	$u = $conn->query("SELECT username, discord_id, avatar FROM users WHERE id = $sa_user_id LIMIT 1");
	if (!$u || !$u->num_rows) return;
	$row = $u->fetch_assoc();
	if (empty($row['discord_id'])) return;

	$sa_username = !empty($row['username']) ? $row['username'] : 'Unknown';
	$sa_discord  = $row['discord_id'];
	$sa_avatar   = $row['avatar'] ?? '';
	$sa_av_url   = ($sa_discord && $sa_avatar) ? avatar_url($sa_discord, $sa_avatar) : "";
	$sa_profile  = "https://skulliance.io/staking/profile.php?username=" . urlencode($sa_username);
	$sa_author   = array("name" => $sa_username, "icon_url" => $sa_av_url, "url" => $sa_profile);

	$badges = array();
	if (sarcophagusIsNewBest($conn, $sa_user_id, intval($run['id']), floatval($run['score']))) {
		$badges[] = "🏅 **New personal best!**";
	}
	if (sarcophagusLeaderboardLeaderUserId($conn, false) === $sa_user_id) {
		$badges[] = "👑 **#1 All-Time!**";
	}
	if (sarcophagusLeaderboardLeaderUserId($conn, true) === $sa_user_id) {
		$badges[] = "🔥 **#1 This Week!**";
	}
	$floors   = array('THE PIT', 'THE CRYPT', 'THE VAULT', 'THE OSSUARY', 'THE CHAMBERS');
	$fi       = intval($run['best_floor']);
	$floor    = isset($floors[$fi]) ? $floors[$fi] : $floors[0];
	$wardens  = intval($run['wardens']);
	$skulls   = intval($run['skulls']);

	$desc  = "<@" . $sa_discord . "> finished a game! ⚰️\n\n";
	$desc .= "💀 **Score:** " . number_format(intval($run['score'])) . "\n";
	$desc .= "🪜 **Deepest floor:** " . $floor . "\n";
	if ($skulls > 0)  $desc .= "💀 **SKULLs:** " . number_format($skulls) . "\n";
	if ($wardens > 0) $desc .= "⚔️ **Wardens felled:** " . number_format($wardens) . "\n";
	/* HOW LONG IT TOOK. The one fact about a finished game that nobody
	   else in the channel can work out, and the one that makes a big
	   score read as the sitting it was. */
	$secs = intval($run['secs'] ?? 0);
	if ($secs > 0) $desc .= "⏱️ **Time at the table:** " . sarcophagusDuration($secs) . "\n";
	if ($badges) $desc .= "\n" . implode("\n", $badges);

	$carbon = intval($run['carbon_earned'] ?? 0);
	$footer = array("text" => "+" . number_format($carbon) . " CARBON earned",
	                "icon_url" => "https://skulliance.io/staking/icons/carbon.png");

	/* c9bca8 is the cabinet's own bone, straight off .pb-title -- the
	   board is near-monochrome warm charcoal and an accent from outside
	   that range would be the only colour in the post that is not from
	   the game. */
	discordmsg("⚰️ Sarcophagus", $desc, sarcophagusRandomStageArt(),
	           "https://skulliance.io/staking/pinball.php", "sarcophagus",
	           $sa_av_url, "C9BCA8", $sa_author, $footer);
}

/* True if $score beats this player's best among their OTHER runs. */
function sarcophagusIsNewBest($conn, $user_id, $current_run_id, $score) {
	$user_id = intval($user_id); $current_run_id = intval($current_run_id);
	$r = $conn->query("SELECT MAX(score) AS best FROM sarcophagus_runs WHERE user_id = $user_id AND id != $current_run_id");
	if (!$r || $r->num_rows === 0) return true;
	$row = $r->fetch_assoc();
	if ($row['best'] === null) return true;
	return (float) $score > (float) $row['best'];
}

/*
 * The board: highest single score, with the deepest floor as the
 * tie-break.
 *
 * ONE SCORE, NOT A SUM. Every other score-ranked board here ranks a
 * player's best single run, and summing would rank persistence rather
 * than play -- which the activity boards already do, properly, and
 * which would make this board unwinnable for anyone who arrived late
 * in the week.
 */
/**
 * Seconds as a human reads them: mm:ss under an hour, h:mm:ss over it.
 *
 * SHARED, because three places say it -- the board, the per-game Discord
 * post and the game-over card -- and a run that reads 1:05:00 in one place
 * and 65:00 in another is two facts about the same game.
 */
function sarcophagusDuration($secs) {
	$secs = max(0, (int) $secs);
	$h = intdiv($secs, 3600); $m = intdiv($secs % 3600, 60); $s = $secs % 60;
	return $h ? sprintf('%d:%02d:%02d', $h, $m, $s) : sprintf('%d:%02d', $m, $s);
}

function checkSarcophagusLeaderboard($conn, $weekly = false, $rewards = false) {
	$carbon = SARCOPHAGUS_CARBON;
	$where  = ($weekly || $rewards) ? "AND sr.reward = 0" : "";

	$sql = "
		SELECT
			u.id AS user_id, u.username, u.discord_id, u.avatar, u.visibility,
			MAX(sr.score)      AS best_score,
			MAX(sr.best_floor) AS best_floor,
			SUM(sr.raids)      AS raids,
			SUM(sr.skulls)     AS skulls,
			SUM(sr.wardens)    AS wardens,
			SUM(sr.secs)       AS secs,
			COUNT(*)           AS games
		FROM sarcophagus_runs sr
		INNER JOIN users u ON u.id = sr.user_id
		WHERE 1=1 $where
		GROUP BY u.id
		ORDER BY best_score DESC, wardens DESC, skulls DESC
	";
	$result = $conn->query($sql);

	if ($result && $result->num_rows > 0) {
		$fireworks          = false;
		$leaderboardCounter = 0;
		$last_score         = null;
		$third_score        = null;
		$description        = "";
		$counter            = 0;
		$lb_rows            = [];

		while ($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			/* Tuple ordered to match ORDER BY, so the podium cannot
			   disagree with the row order. */
			$score = [floatval($row['best_score']), intval($row['best_floor'])];

			if ($leaderboardCounter <= 3) {
				global $leaderboard_top3;
				$leaderboard_top3[] = [
					'username'   => $row['username'],
					'discord_id' => $row['discord_id'],
					'avatar'     => $row['avatar'],
					'visibility' => $row['visibility'],
					'score'      => number_format($row['best_score']),
				];
			}

			$trophy = "";
			if ($leaderboardCounter == 1) {
				$trophy = "first";
			} elseif ($leaderboardCounter == 2) {
				$trophy = ($last_score != $score) ? "second" : "first";
				if ($last_score == $score) $leaderboardCounter--;
			} elseif ($leaderboardCounter == 3) {
				if ($last_score != $score) { $trophy = "third"; $third_score = $score; }
				else { $trophy = "second"; $leaderboardCounter--; }
			} elseif ($leaderboardCounter > 3 && $third_score == $score) {
				$trophy = "third"; $leaderboardCounter--;
			} elseif ($leaderboardCounter > 3 && $last_score == $score) {
				$leaderboardCounter--;
			}

			if (isset($_SESSION['userData']['user_id']) && $_SESSION['userData']['user_id'] == $row['user_id']) $fireworks = true;

			$highlight  = isset($_SESSION['userData']['user_id']) && $row['user_id'] == $_SESSION['userData']['user_id'];
			$avatar_url = avatar_url($row['discord_id'], $row['avatar']);
			$name_html  = "<a href='profile.php?username=" . urlencode($row['username']) . "'>" . htmlspecialchars($row['username']) . "</a>";
			$reward_col = ($weekly || $rewards) ? number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND" : '';
			/*
			 * NO FLOOR COLUMN. It was the tiebreak and a stat, and it is
			 * barely a measurement: reaching the Vault is easy enough that
			 * practically nobody loses a game on the first two decks, so
			 * the column read THE VAULT down almost the whole board and
			 * separated nobody. The owner called it on sight.
			 *
			 * Raids -- multiballs started -- is the thing it should have
			 * been. It is already collected, it has never been shown, and
			 * it actually spreads: a raid costs a SKULL and three lock
			 * shots, so it cannot be stumbled into the way a ramp can.
			 *
			 * The per-game floor is still worth saying and is still said,
			 * in the Discord post for a single finished game, where
			 * "deepest floor: THE VAULT" is a fact about that run rather
			 * than a column that is the same for everyone.
			 */
			$stats      = [
				'Score'   => number_format($row['best_score']),
				'Raids'   => number_format($row['raids']),
				'Skulls'  => number_format($row['skulls']),
				'Wardens' => number_format($row['wardens']),
				'Games'   => number_format($row['games']),
				/*
				 * TIME AT THE TABLE. Written on every row since this table
				 * existed and shown by nothing -- "why aren't we tracking
				 * time played on sarcophagus?" It was tracked; it was just
				 * invisible, which is the same thing from the outside.
				 *
				 * The TOTAL rather than the best game's length: it is the
				 * one the GROUP BY can give honestly, and it is also the
				 * more interesting of the two on a board already headed by
				 * a best score. Per-game length is per-game, and is said
				 * where that belongs -- the card and the Discord post.
				 */
				'Time'    => sarcophagusDuration($row['secs']),
			];
			$lb_rows[] = ['rank' => $leaderboardCounter, 'trophy' => $trophy, 'avatar_url' => $avatar_url, 'name' => $name_html, 'highlight' => $highlight, 'stats' => $stats, 'reward' => $reward_col];
			$last_score = $score;

			if ($rewards) {
				updateBalance($conn, $row['user_id'], 15, round($carbon / $leaderboardCounter));
				logCredit($conn, $row['user_id'], round($carbon / $leaderboardCounter), 15);
				if ($counter <= 45) {
					$description .= "- " . (($leaderboardCounter < 10) ? "0" : "") . $leaderboardCounter . " <@" . $row['discord_id'] . "> Score: " . number_format($row['best_score']) . ", Wardens: " . number_format($row['wardens']) . "\r\n";
					$description .= "        " . number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND\r\n";
				}
			}
		}

		if ($rewards) {
			/* resetSarcophagusRuns() is NOT called here -- rewards.php
			   closes the period once, after this returns. Same lesson
			   Skull Racer and Obscura both learned the hard way. */
			/* NO CHANNEL ARGUMENT, deliberately: the weekly summary goes to
			   the default notifications webhook while the per-game posts go
			   to the game's own channel. That is the split Skull Racer and
			   every other game here uses -- the weekly result is for
			   everyone, the play-by-play is for the people who went looking
			   for it. */
			discordmsg("⚰️ Weekly Sarcophagus Leaderboard Results", $description,
			           sarcophagusRandomStageArt(),
			           "https://skulliance.io/staking/leaderboards.php");
		}
		renderLeaderboardList($lb_rows);
		if ($fireworks) fireworks();
	} else {
		$scope = ($weekly || $rewards) ? "for the week" : "";
		echo "<p>No Sarcophagus scores have been set yet $scope.</p>";
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterby" value="sarcophagus"><input type="submit" class="small-button" value="View All Sarcophagus Scores"></form><br><br>';
		echo '<img style="width:100%;" src="images/todolist.png"/>';
	}
}

/* Closes the week. Called by rewards.php AFTER the payout, never from
   inside the payout -- see the comment there. */
function resetSarcophagusRuns($conn) {
	$sql = "UPDATE sarcophagus_runs SET reward = 1 WHERE reward = 0";
	if ($conn->query($sql) !== TRUE) {
		error_log('resetSarcophagusRuns: ' . $conn->error);
	}
}

/* ============================================================
   END SARCOPHAGUS
   ============================================================ */



/* ============================================================
   OBSCURA
   ============================================================
   Gameplay lives in obscura-lib.php, which is deliberately NOT included here.
   Only the leaderboard, the payout and the period reset are in db.php, because
   leaderboards.php and rewards.php include db.php and nothing else.
   ============================================================ */

define('OBSCURA_CARBON', 50000);

/*
 * Obscura's board: deepest streak, with total solves as the tie-break.
 *
 * Reads obscura_scores, which carries one row per run and is updated on every
 * solve -- so a streak still in progress ranks. That matters more here than in
 * the other games: the whole point of Obscura is an unbroken run, and a player
 * on a 40-streak they have not lost yet is precisely who the board is for.
 */
function checkObscuraLeaderboard($conn, $weekly=false, $rewards=false) {
	$carbon = OBSCURA_CARBON;
	$where  = ($weekly || $rewards) ? "AND os.reward = 0" : "";

	$sql = "
		SELECT
			u.id AS user_id, u.username, u.discord_id, u.avatar, u.visibility,
			MAX(os.streak) AS best_streak,
			SUM(os.solves) AS solves,
			COUNT(*)       AS runs
		FROM obscura_scores os
		INNER JOIN users u ON u.id = os.user_id
		WHERE 1=1 $where
		GROUP BY u.id
		ORDER BY best_streak DESC, solves DESC
	";
	$result = $conn->query($sql);

	if ($result && $result->num_rows > 0) {
		$fireworks          = false;
		$leaderboardCounter = 0;
		$last_score         = null;
		$third_score        = null;
		$description        = "";
		$counter            = 0;
		$lb_rows            = [];

		while ($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			// Tuple ordered to match ORDER BY, so the ranked metric leads and the
			// podium cannot disagree with the row order.
			$score = [intval($row['best_streak']), intval($row['solves'])];

			if ($leaderboardCounter <= 3) {
				global $leaderboard_top3;
				$leaderboard_top3[] = [
					'username'   => $row['username'],
					'discord_id' => $row['discord_id'],
					'avatar'     => $row['avatar'],
					'visibility' => $row['visibility'],
					'score'      => number_format($row['best_streak']) . ' streak',
				];
			}

			$trophy = "";
			if ($leaderboardCounter == 1) {
				$trophy = "first";
			} elseif ($leaderboardCounter == 2) {
				$trophy = ($last_score != $score) ? "second" : "first";
				if ($last_score == $score) $leaderboardCounter--;
			} elseif ($leaderboardCounter == 3) {
				if ($last_score != $score) { $trophy = "third"; $third_score = $score; }
				else { $trophy = "second"; $leaderboardCounter--; }
			} elseif ($leaderboardCounter > 3 && $third_score == $score) {
				$trophy = "third"; $leaderboardCounter--;
			} elseif ($leaderboardCounter > 3 && $last_score == $score) {
				$leaderboardCounter--;
			}

			if (isset($_SESSION['userData']['user_id']) && $_SESSION['userData']['user_id'] == $row['user_id']) $fireworks = true;

			$highlight  = isset($_SESSION['userData']['user_id']) && $row['user_id'] == $_SESSION['userData']['user_id'];
			$avatar_url = avatar_url($row['discord_id'], $row['avatar']);
			$name_html  = "<a href='profile.php?username=" . urlencode($row['username']) . "'>" . htmlspecialchars($row['username']) . "</a>";
			$reward_col = ($weekly || $rewards) ? number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND" : '';
			$stats      = [
				'Best Streak' => number_format($row['best_streak']),
				'Solved'      => number_format($row['solves']),
				'Runs'        => number_format($row['runs']),
			];
			$lb_rows[] = ['rank' => $leaderboardCounter, 'trophy' => $trophy, 'avatar_url' => $avatar_url, 'name' => $name_html, 'highlight' => $highlight, 'stats' => $stats, 'reward' => $reward_col];
			$last_score = $score;

			if ($rewards) {
				updateBalance($conn, $row['user_id'], 15, round($carbon / $leaderboardCounter));
				logCredit($conn, $row['user_id'], round($carbon / $leaderboardCounter), 15);
				if ($counter <= 45) {
					$description .= "- " . (($leaderboardCounter < 10) ? "0" : "") . $leaderboardCounter . " <@" . $row['discord_id'] . "> Streak: " . number_format($row['best_streak']) . ", Solved: " . number_format($row['solves']) . "\r\n";
					$description .= "        " . number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND\r\n";
				}
			}
		}

		if ($rewards) {
			// resetObscuraRuns() is NOT called here -- same lesson Skull Racer
			// learned. rewards.php closes the period once, after this returns.
			discordmsg("🔍 Weekly Obscura Leaderboard Results", $description, "", "https://skulliance.io/staking/leaderboards.php");
		}
		renderLeaderboardList($lb_rows);
		if ($fireworks) fireworks();
	} else {
		$scope = ($weekly || $rewards) ? "for the week" : "";
		echo "<p>No Obscura streaks have been set yet $scope.</p>";
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterby" value="obscura"><input type="submit" class="small-button" value="View All Obscura Streaks"></form><br><br>';
		echo '<img style="width:100%;" src="images/todolist.png"/>';
	}
}

/**
 * DHC Fighters leaderboard.
 *
 * Ranked on a player's SINGLE BEST Fighter, with the number saved as the
 * tie-break. The game is to build one exceptional character, not to hoard, so
 * volume only separates players who already match on quality.
 *
 * The monthly board filters on when a Fighter was SAVED, which is why a great
 * combination held back and saved after the turn counts for the new month.
 *
 * Scores are recomputed from the traits whenever the rarity maths changes
 * (dhcf_rescore_all), so this reads the cached column rather than recomputing
 * 200 Fighters on every page view.
 */
function checkDHCFightersLeaderboard($conn, $monthly = false, $rewards = false) {
	/*
	 * 100,000 CARBON down the monthly board by rank, the same harmonic split
	 * every other board uses: rank 1 takes the pool, rank 2 half of it, and
	 * so on. Sits alongside Missions and Crypt Conquest; DHC Arena is the
	 * headline at 250,000.
	 *
	 * Paid by rewards.php?dhcfighters=1, which needs its OWN monthly crontab
	 * entry -- nothing in this repo schedules anything.
	 */
	$carbon = 100000;
	/*
	 * MONTHLY = a Fighter BUILT this month that carries a trait EARNED this
	 * month. Both, not either, because each condition alone has a hole and
	 * they are different holes:
	 *
	 *   created_at alone     -- disassemble September's winner on the 1st,
	 *                           rebuild it identically, get a fresh date and
	 *                           the new month for no new play.
	 *   newest_trait_at alone-- keep September's winner, slot in any trait
	 *                           earned in October, and it is back on the board
	 *                           without being a new character at all.
	 *
	 * Requiring both closes each with the other. Re-entering with last month's
	 * champion now costs a disassembly AND a fresh drop -- the same price as
	 * building a new character, which is the point: the monthly board resets so
	 * newer players get a shot, and last month's winner should not re-enter on
	 * an edit.
	 *
	 * Editing an old Fighter still improves it for ALL-TIME. That board has no
	 * window and never needed one.
	 *
	 * Disassembled Fighters are gone from the table entirely, so no period has
	 * to exclude them any more.
	 */
	/*
	 * A REWARD RUN SETTLES THE MONTH THAT JUST CLOSED, so it needs both ends
	 * of the window -- the display board only needs "since the 1st" because
	 * there is no future to exclude.
	 *
	 * Written against NOW() - INTERVAL 1 MONTH rather than a stored season,
	 * which makes it safe to run LATE: on the 5th, last month is still last
	 * month. It is NOT safe to run TWICE for the same month -- there is no
	 * rewarded flag on dhc_fighters to close, exactly as with the Arena
	 * ladder, so a second run pays everybody again. Once, on the 1st.
	 */
	if ($rewards) {
		$where = "WHERE f.disassembled_at IS NULL
		            AND f.created_at      >= DATE_FORMAT(NOW() - INTERVAL 1 MONTH, '%Y-%m-01')
		            AND f.created_at      <  DATE_FORMAT(NOW(), '%Y-%m-01')
		            AND f.newest_trait_at >= DATE_FORMAT(NOW() - INTERVAL 1 MONTH, '%Y-%m-01')
		            AND f.newest_trait_at <  DATE_FORMAT(NOW(), '%Y-%m-01')";
	} else if ($monthly) {
		$where = "WHERE f.disassembled_at IS NULL
		            AND f.created_at      >= DATE_FORMAT(NOW(), '%Y-%m-01')
		            AND f.newest_trait_at >= DATE_FORMAT(NOW(), '%Y-%m-01')";
	} else {
		$where = "WHERE f.disassembled_at IS NULL";
	}
	$sql = "
		SELECT u.id AS user_id, u.username, u.discord_id, u.avatar, u.visibility,
		       MAX(f.rarity_score) AS best_score,
		       COUNT(*)            AS fighters,
		       SUM(f.rarity_score) AS total_score
		FROM dhc_fighters f
		INNER JOIN users u ON u.id = f.user_id
		$where
		GROUP BY u.id
		ORDER BY best_score DESC, fighters DESC
	";
	$result = $conn->query($sql);

	if ($result && $result->num_rows > 0) {
		$fireworks = false; $leaderboardCounter = 0; $last_score = null; $third_score = null;
		$lb_rows = []; $description = ""; $counter = 0;

		while ($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			// Tuple ordered to match ORDER BY, so the podium cannot disagree
			// with the row order.
			$score = [intval($row['best_score']), intval($row['fighters'])];

			if ($leaderboardCounter <= 3) {
				global $leaderboard_top3;
				$leaderboard_top3[] = [
					'username'   => $row['username'],
					'discord_id' => $row['discord_id'],
					'avatar'     => $row['avatar'],
					'visibility' => $row['visibility'],
					'score'      => number_format($row['best_score']) . ' pts',
				];
			}

			$trophy = "";
			if ($leaderboardCounter == 1) {
				$trophy = "first";
			} elseif ($leaderboardCounter == 2) {
				$trophy = ($last_score != $score) ? "second" : "first";
				if ($last_score == $score) $leaderboardCounter--;
			} elseif ($leaderboardCounter == 3) {
				if ($last_score != $score) { $trophy = "third"; $third_score = $score; }
				else { $trophy = "second"; $leaderboardCounter--; }
			} elseif ($leaderboardCounter > 3 && $third_score == $score) {
				$trophy = "third"; $leaderboardCounter--;
			} elseif ($leaderboardCounter > 3 && $last_score == $score) {
				$leaderboardCounter--;
			}

			if (isset($_SESSION['userData']['user_id']) && $_SESSION['userData']['user_id'] == $row['user_id']) $fireworks = true;

			$highlight  = isset($_SESSION['userData']['user_id']) && $row['user_id'] == $_SESSION['userData']['user_id'];
			$avatar_url = avatar_url($row['discord_id'], $row['avatar']);
			$name_html  = "<a href='profile.php?username=" . urlencode($row['username']) . "'>" . htmlspecialchars($row['username']) . "</a>";
			$stats      = [
				'Best Fighter' => number_format($row['best_score']) . ' pts',
				'Fighters'     => number_format($row['fighters']),
				'Total'        => number_format($row['total_score']) . ' pts',
			];
			/* The payout column only means anything on a windowed board --
			   all-time never pays, so it never shows a figure. */
			$reward_col = ($monthly || $rewards)
			            ? number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND"
			            : '';
			$lb_rows[] = ['rank' => $leaderboardCounter, 'trophy' => $trophy, 'avatar_url' => $avatar_url,
			              'name' => $name_html, 'highlight' => $highlight, 'stats' => $stats, 'reward' => $reward_col];
			$last_score = $score;

			if ($rewards) {
				updateBalance($conn, $row['user_id'], 15, round($carbon / $leaderboardCounter));
				logCredit($conn, $row['user_id'], round($carbon / $leaderboardCounter), 15);
				if ($counter <= 45) {
					$description .= "- " . (($leaderboardCounter < 10) ? "0" : "") . $leaderboardCounter . " <@" . $row['discord_id'] . "> Best Fighter: " . number_format($row['best_score']) . " pts, Fighters: " . $row['fighters'] . "\r\n";
					$description .= "        " . number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND\r\n";
				}
			}
		}

		if ($rewards) {
			/* Nothing is reset. The date window partitions the table, so last
			   month's Fighters can never fall into this month's board however
			   often this runs -- the one thing to avoid is running it twice
			   for the SAME month. */
			$last_month = date('F', strtotime('first day of last month'));
			discordmsg("\u{1F9EC} " . $last_month . " DHC Fighters Results", $description, "", "https://skulliance.io/staking/leaderboards.php");
		}

		renderLeaderboardList($lb_rows);
		if ($fireworks) fireworks();
	} else {
		$scope = ($monthly || $rewards) ? "this month" : "";
		echo "<p>No Fighters have been assembled yet $scope.</p>";
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterby" value="dhcfighters"><input type="submit" class="small-button" value="View All DHC Fighters"></form><br><br>';
	}
}

/*
 * INFILTRATION -- the monthly board and its payout.
 *
 * 50,000 CARBON down the board by rank, on the same harmonic split every
 * other board uses: rank 1 takes the pool, rank 2 half, and so on. Half of
 * what DHC Fighters pays, because the effort is a sentence rather than a
 * built character -- and the trait the infiltration already paid is the main
 * reward here, not this.
 *
 * RANKED ON TIERS EARNED IN THE MONTH, never on tier held. The overshoot
 * bank is uncapped on purpose, so a member who was diligent for a long time
 * can sit at the ceiling through a quiet patch -- which is the point of the
 * bank, and would also park them at the top of a board ranked on standing
 * while they did nothing. month_tiers only ever counts gains.
 *
 * SAFE LATE, NOT SAFE TWICE. infil_meter.month_key partitions the table by
 * month so running it on the 5th still settles the right month, but there is
 * no rewarded flag to close, so a second run pays everybody again. Once, on
 * the 1st, via rewards.php?infiltration=1.
 *
 * NO DISCORD POST when there is nobody on the board: a monthly "nobody
 * infiltrated" announcement in a channel members read is a worse silence
 * than silence.
 */
function checkInfiltrationLeaderboard($conn, $monthly = false, $rewards = false) {
	if (!function_exists('infil_leaderboard')) {
		if (is_file(__DIR__ . '/lib/infiltration-lib.php')) {
			require_once __DIR__ . '/dhcfighters-config.php';
			require_once __DIR__ . '/lib/infiltration-lib.php';
		}
	}
	if (!function_exists('infil_leaderboard')) { echo "Infiltration not installed."; return; }

	/* The month that just CLOSED on a reward run, the current one otherwise.
	   Computed from PHP's clock to match infil_month(), which is what wrote
	   the key -- asking MySQL here would disagree with the stored value on
	   this host, where the two clocks are hours apart. */
	/* '' is all time, which pays nothing and is the record rather than the
	   race. A reward run always settles a real month. */
	$month = $rewards ? date('Y-m', strtotime('first day of last month'))
	       : (($monthly) ? date('Y-m') : '');

	$carbon = 50000;
	$rows   = infil_leaderboard($conn, 100, $month);

	if (!$rows) {
		$scope = $rewards ? 'last month' : ($monthly ? 'this month' : 'yet');
		echo "<p>Nobody has infiltrated $scope.</p>";
		return;
	}

	$lb_rows = []; $description = ""; $rank = 0;
	foreach ($rows as $row) {
		$rank++;
		$pay = (int) round($carbon / $rank);

		$avatar_url = (isset($row['discord_id'], $row['avatar']) && $row['avatar'] !== '')
		            ? "https://cdn.discordapp.com/avatars/" . $row['discord_id'] . "/" . $row['avatar'] . ".png"
		            : "icons/skull.png";
		/* AN ARRAY, label => value. renderLeaderboardList() does
		   `foreach($row['stats'] as $label => $value)`, so a string here
		   renders no stats at all and warns on every row. */
		$stats = ($month === '')
		       ? ['Rungs climbed' => (int) $row['total_tiers'],
		          'Rung'          => (int) $row['tier'] . ' of ' . INFIL_MAX_TIER]
		       : ['Rungs this month' => (int) $row['month_tiers'],
		          'Rung'             => (int) $row['tier'] . ' of ' . INFIL_MAX_TIER];
		if ((int) $row['bank'] > 0) $stats['Banked'] = (int) $row['bank'];

		$lb_rows[] = ['rank' => $rank, 'trophy' => '', 'avatar_url' => $avatar_url,
		              'name' => htmlspecialchars($row['username']), 'highlight' => false,
		              'stats' => $stats,
		              'reward' => ($monthly || $rewards) ? number_format($pay) . " CARBON" : ''];

		if ($rewards) {
			updateBalance($conn, $row['user_id'], 15, $pay);
			logCredit($conn, $row['user_id'], $pay, 15);
			if ($rank <= 45) {
				$line = (int) $row['month_tiers'] . ' rungs climbed, now on rung '
				      . (int) $row['tier'] . ' of ' . INFIL_MAX_TIER
				      . ((int) $row['bank'] > 0 ? ', ' . (int) $row['bank'] . ' banked' : '');
				$description .= "- " . (($rank < 10) ? "0" : "") . $rank
				              . " <@" . $row['discord_id'] . "> " . $line . "\r\n";
				$description .= "        " . number_format($pay) . " CARBON\r\n";
			}
		}
	}

	if ($rewards && $description !== '') {
		/*
		 * TO THE INFILTRATIONS CHANNEL, not the general feed. The results
		 * name who has been replying to our posts, which is the one thing
		 * this feature does not broadcast anywhere it does not have to.
		 */
		$last_month = date('F', strtotime('first day of last month'));
		discordmsg("\u{1F5A4} " . $last_month . " Infiltration Results", $description, "",
		           "https://skulliance.io/staking/infiltration.php", "infiltrations");
	}

	renderLeaderboardList($lb_rows);
}

/*
 * DHC ARENA -- the monthly ladder and its payout.
 *
 * Derived from the battle ledger, never stored: dhc_arena_battles is
 * append-only, so standings can be recomputed at any time and a scoring change
 * applies retroactively instead of stranding a stored number nobody can audit.
 *
 * RANKED ON WINS, not win rate -- dhcarena.md §8c. Everyone has the same daily
 * allowance of battles, so with an equal number of attempts ranking on wins IS
 * ranking on win rate, and an unspent battle stays a wasted one. Win rate alone
 * would crown whoever fought twice and got lucky.
 *
 * ATTACKERS ONLY. A defending Crew is played by the AI against an opponent its
 * owner never chose and cannot decline; paying for defensive results would pay
 * for being popular, and it would make losing to a raid something you could be
 * farmed for. Defending is free and costs nothing -- see dhca_finish().
 *
 * The season column is the ladder's window, so unlike the other monthly boards
 * this one does not date-filter: a battle already knows which season it belongs
 * to, and a reward run settles LAST month by name rather than by a date range
 * that has to be got right twice.
 */
function checkDHCArenaLeaderboard($conn, $monthly = false, $rewards = false) {
	$carbon = 250000;
	// Display defaults to the season in progress; a reward run always settles
	// the one that just closed.
	$season = $rewards ? date('Y-m', strtotime('first day of last month')) : date('Y-m');
	$where  = ($monthly || $rewards)
	        ? "AND b.season = '" . $conn->real_escape_string($season) . "'" : "";

	$sql = "
		SELECT
			u.id AS user_id, u.username, u.discord_id, u.avatar, u.visibility,
			SUM(b.outcome = 1) AS wins,
			SUM(b.outcome = 2) AS losses,
			MAX(b.best_chain)  AS best_chain,
			SUM(b.bombs)       AS bombs
		FROM dhc_arena_battles b
		INNER JOIN users u ON u.id = b.attacker_id
		WHERE b.outcome <> 0 $where
		GROUP BY u.id
		ORDER BY wins DESC, losses ASC, best_chain DESC
	";
	$result = $conn->query($sql);

	if ($result && $result->num_rows > 0) {
		$fireworks          = false;
		$leaderboardCounter = 0;
		$last_score         = null;
		$third_score        = null;
		$description        = "";
		$counter            = 0;
		$lb_rows            = [];

		while ($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			$score = [intval($row['wins']), -intval($row['losses']), intval($row['best_chain'])];

			if ($leaderboardCounter <= 3) {
				global $leaderboard_top3;
				$leaderboard_top3[] = [
					'username'   => $row['username'],
					'discord_id' => $row['discord_id'],
					'avatar'     => $row['avatar'],
					'visibility' => $row['visibility'],
					'score'      => number_format($row['wins']) . 'W · chain x' . intval($row['best_chain']),
				];
			}

			$trophy = "";
			if ($leaderboardCounter == 1) {
				$trophy = "first";
			} elseif ($leaderboardCounter == 2) {
				$trophy = ($last_score != $score) ? "second" : "first";
				if ($last_score == $score) $leaderboardCounter--;
			} elseif ($leaderboardCounter == 3) {
				if ($last_score != $score) { $trophy = "third"; $third_score = $score; }
				else { $trophy = "second"; $leaderboardCounter--; }
			} elseif ($leaderboardCounter > 3 && $third_score == $score) {
				$trophy = "third"; $leaderboardCounter--;
			} elseif ($leaderboardCounter > 3 && $last_score == $score) {
				$leaderboardCounter--;
			}

			if (isset($_SESSION['userData']['user_id']) && $_SESSION['userData']['user_id'] == $row['user_id']) $fireworks = true;

			$highlight  = isset($_SESSION['userData']['user_id']) && $row['user_id'] == $_SESSION['userData']['user_id'];
			$avatar_url = avatar_url($row['discord_id'], $row['avatar']);
			$name_html  = "<a href='profile.php?username=" . urlencode($row['username']) . "'>" . htmlspecialchars($row['username']) . "</a>";
			$reward_col = ($monthly || $rewards)
			            ? number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND"
			            : '';
			$stats      = [
				'Wins'       => number_format($row['wins']),
				'Losses'     => number_format($row['losses']),
				'Best Chain' => 'x' . intval($row['best_chain']),
				'Bombs'      => number_format($row['bombs']),
			];
			$lb_rows[] = ['rank' => $leaderboardCounter, 'trophy' => $trophy, 'avatar_url' => $avatar_url,
			              'name' => $name_html, 'highlight' => $highlight, 'stats' => $stats, 'reward' => $reward_col];
			$last_score = $score;

			if ($rewards) {
				updateBalance($conn, $row['user_id'], 15, round($carbon / $leaderboardCounter));
				logCredit($conn, $row['user_id'], round($carbon / $leaderboardCounter), 15);
				if ($counter <= 45) {
					$description .= "- " . (($leaderboardCounter < 10) ? "0" : "") . $leaderboardCounter . " <@" . $row['discord_id'] . "> Wins: " . $row['wins'] . ", Losses: " . $row['losses'] . ", Best Chain: x" . intval($row['best_chain']) . "\r\n";
					$description .= "        " . number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND\r\n";
				}
			}
		}

		if ($rewards) {
			/*
			 * NOTHING IS RESET. There is no reward flag to set and no rows to
			 * close: the season column already partitions the ledger, so last
			 * month's battles can never be counted into this month's board no
			 * matter how often the payout runs. The one thing to be careful of
			 * is running it twice for the SAME month, which would pay twice --
			 * the cron fires once on the 1st, the same as every other monthly
			 * board.
			 */
			$last_month = date('F', strtotime('first day of last month'));
			discordmsg("⚔️ " . $last_month . " DHC Arena Ladder Results", $description, "", "https://skulliance.io/staking/leaderboards.php");
		}
		renderLeaderboardList($lb_rows);
		if ($fireworks) fireworks();
	} else {
		$scope = ($monthly || $rewards) ? "this season" : "";
		echo "<p>No Arena battles have been fought yet $scope.</p>";
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterby" value="dhcarena"><input type="submit" class="small-button" value="View All DHC Arena"></form><br><br>';
	}
}

/**
 * DHC BOSSES -- the monthly board.
 *
 * 50,000 CARBON down the board by rank, the same harmonic split every other
 * board uses: rank 1 takes the pool, rank 2 half of it, and so on. WEEKLY,
 * because the crew it ranks is weekly -- a monthly board over weekly content
 * spends three of its four weeks already decided. Sits with Crypt Crawl and
 * Skull Racer at the flagship weekly rate, about 217,000 a month; DHC Arena
 * stays the headline at 250,000 monthly.
 *
 * THE ROWS COME FROM dhcb_ladder(), NOT FROM A QUERY WRITTEN HERE. The
 * ordering is the feature's business and is deliberately not raw damage; a
 * second copy of the ranking rule living in db.php is a copy that disagrees
 * with the page the day either one changes.
 *
 * RANKED ON DAMAGE PER FIGHTER DEPLOYED, which matters most because of the
 * harmonic curve: rank 1 takes twice rank 2, so ranking on volume would
 * compound the largest roster every single month and the rest of the board
 * would learn to stop looking.
 *
 * Paid by rewards.php?dhcbosses=1, which needs its OWN monthly crontab entry
 * -- nothing in this repo schedules anything.
 */
function checkDHCBossesLeaderboard($conn, $monthly = false, $rewards = false, $allTime = false) {
	/*
	 * THE LIBRARY FIRST, AND THE ORDER WAS A MONEY BUG.
	 *
	 * $carbon was read on the line ABOVE this require, so DHCB_CARBON was
	 * undefined on any page that had not already loaded the library -- which
	 * is leaderboards.php, and rewards.php on the 'dhcbosses' job, because
	 * that job runs BEFORE the 'dhcbosses-week' one that pulls the library
	 * in. The fallback was 100,000. So the board advertised double the real
	 * pool, and the payout run would have PAID double it.
	 */
	if (!function_exists('dhcb_ladder') && is_file(__DIR__ . '/dhcbosses-lib.php'))
		require_once __DIR__ . '/dhcbosses-lib.php';
	if (!function_exists('dhcb_ladder')) { echo "<p>DHC Bosses is not installed.</p>"; return; }
	/* No silent fallback either. A missing constant that money is derived
	   from is a condition to refuse on, not to guess a number for -- the
	   guess is exactly what would have paid double. */
	if (!defined('DHCB_CARBON')) { echo "<p>DHC Bosses is not configured.</p>"; return; }
	$carbon = (int)DHCB_CARBON;

	/* Settles the WEEK that just closed when paying, and shows the week in
	   progress otherwise -- equally safe late and equally unsafe twice.
	   Asked of MySQL, because the two clocks on this host disagree and on a
	   Monday morning that is the difference between last week and this. */
	$wk = null;
	if ($rewards) {
		/*
		 * THE THURSDAY THAT JUST CLOSED, NOT LAST MONDAY.
		 *
		 * This asked MySQL for a Monday, and no row in dhc_boss_runs carries
		 * one -- the platform week turns 4pm Thursday and `day` holds that
		 * Thursday. On the payout path that is the whole board coming back
		 * empty: nobody ranked, nobody paid, and a tidy "no Crews were sent
		 * that week" printed over a week somebody won.
		 *
		 * skl_week_start_sql() is the single home for the rule, in MySQL's
		 * dialect because `day` is written by the database and the two
		 * clocks on this host disagree. Seven days back from the current
		 * boundary IS the week that just ended -- the cron fires after the
		 * turn, so "now" is already inside the new week.
		 */
		require_once __DIR__ . '/lib/week-start.php';
		$wr = $conn->query('SELECT DATE(DATE_SUB(' . skl_week_start_sql()
		                 . ', INTERVAL 7 DAY)) AS w');
		$wk = ($wr && ($wx = $wr->fetch_assoc()))
		    ? $wx['w'] : date('Y-m-d', strtotime('-7 days', strtotime(skl_week_key())));
	}
	/*
	 * THE ALL-TIME CUT NEVER PAYS, AND THE ARGUMENT ORDER PROTECTS THAT.
	 *
	 * $allTime is the LAST parameter and $rewards is separate, so there is
	 * no call shape in which asking for the record accidentally asks for a
	 * settle. Belt and braces, because the rewards path on this board pays
	 * 50,000 CARBON and the previous money bug here came from exactly this
	 * kind of coupling (see the require-order note above).
	 */
	if ($allTime && $rewards) {
		error_log('checkDHCBossesLeaderboard: refused an all-time REWARD run; '
		        . 'the CARBON belongs to the weekly board');
		echo "<p>The all-time board does not pay.</p>";
		return;
	}
	$rows = $allTime
		? dhcb_ladder($conn, DHCB_LADDER_ALL_TIME, 100)
		: dhcb_ladder($conn, $wk, 100);
	/* false is a broken read, not a quiet week -- and on the REWARDS path
	   the difference matters enormously: settling against a board that
	   failed to load would pay nobody and report a clean run. */
	if ($rows === false) {
		echo "<p>The board could not be read.</p>";
		if ($rewards) error_log('checkDHCBossesLeaderboard: ladder query failed, nothing paid');
		return;
	}
	if (!$rows) {
		echo "<p>No Crews have been sent at the Bosses" . ($rewards ? " that week" : " yet") . ".</p>";
		return;
	}

	$lb_rows = array(); $description = ""; $fireworks = false;
	$leaderboardCounter = 0; $counter = 0; $last_score = null;
	foreach ($rows as $row) {
		/*
		 * UNRANKED ROWS ARE NOT ON THIS BOARD AND ARE NEVER PAID.
		 *
		 * dhcb_ladder() returns everybody who turned up now, because the
		 * game's own panel tells a player how many Crews short they are
		 * rather than leaving them invisible. This board is the prize, so
		 * the minimum still decides who is on it -- and this skip is the
		 * only thing standing between that change and paying CARBON to
		 * somebody who sent one Crew.
		 */
		if (isset($row['ranked']) && !$row['ranked']) continue;
		$counter++;
		$score = (int)$row['per'];
		$leaderboardCounter++;
		if ($leaderboardCounter > 3 && $last_score === $score) $leaderboardCounter--;
		/* AN ICON NAME, NOT AN EMOJI. The shared row renderer prints
		   <img src='/staking/icons/{trophy}.png'>, so an emoji here asks the
		   browser for an icon file named with a medal character and draws a
		   broken image beside first place. first/second/third are the files
		   every other board on this page uses. */
		$trophy = ($leaderboardCounter === 1) ? 'first'
		        : (($leaderboardCounter === 2) ? 'second'
		        : (($leaderboardCounter === 3) ? 'third' : ''));

		$me = isset($_SESSION['userData']['user_id']) && (int)$_SESSION['userData']['user_id'] === (int)$row['user_id'];
		if ($me) $fireworks = true;

		/*
		 * THE HUB CARD'S LEADER, WHICH THIS BOARD NEVER PUBLISHED.
		 *
		 * Every other check*Leaderboard() fills $leaderboard_top3, and
		 * refreshLeaderboardSnapshots() is what turns that into the face
		 * and score on the leaderboards hub. This one never did, so the
		 * DHC Bosses card read "No leader yet" over a week with a full
		 * board on it -- which is indistinguishable from nobody having
		 * played, and that is exactly how it was read.
		 *
		 * RANKED ROWS ONLY, because the skip above has already dropped the
		 * rest: a card naming somebody who sent one Crew would advertise a
		 * leader the board itself refuses to pay.
		 */
		if ($leaderboardCounter <= 3) {
			global $leaderboard_top3;
			$leaderboard_top3[] = array(
				'username'   => $row['name'],
				'discord_id' => $row['discord_id'],
				'avatar'     => $row['avatar'],
				/* Carried because every other board carries it; the snapshot
				   INSERT does not store it and nothing reads it, so it is NOT
				   a privacy control. dhcb_ladder() does not select it either,
				   hence the default. */
				'visibility' => isset($row['visibility']) ? $row['visibility'] : 2,
				/* The number the board RANKS on, not the one that is
				   largest. Damage would read as the leader's score and is
				   mostly a measure of roster size. */
				'score'      => number_format($row['per']) . ' per Fighter',
			);
		}

		$stats = array(
			'Per Fighter' => number_format($row['per']),
			'Damage'      => number_format($row['dealt']),
			'Crews'       => number_format($row['runs']),
			'Fighters'    => number_format($row['fighters']),
		);
		$pay = round($carbon / $leaderboardCounter);
		/* NOT ON THE ALL-TIME BOARD. $monthly is true for both cuts -- it is
		   what tells the renderer this is a paying-shaped board -- so
		   without this the record would print a CARBON figure beside every
		   rank and promise a prize that does not exist. */
		$reward_col = (!$allTime && ($monthly || $rewards))
			? number_format($pay) . " CARBON = " . number_format(floor($pay / 100)) . " DIAMOND" : '';
		$lb_rows[] = array('rank' => $leaderboardCounter, 'trophy' => $trophy,
			'avatar_url' => avatar_url($row['discord_id'], $row['avatar']),
			'name' => "<a href='profile.php?username=" . urlencode($row['name']) . "'>" . htmlspecialchars($row['name']) . "</a>",
			'highlight' => $me, 'stats' => $stats, 'reward' => $reward_col);
		$last_score = $score;

		if ($rewards) {
			updateBalance($conn, $row['user_id'], 15, $pay);
			logCredit($conn, $row['user_id'], $pay, 15);
			if ($counter <= 45) {
				$description .= "- " . (($leaderboardCounter < 10) ? "0" : "") . $leaderboardCounter
					. " <@" . $row['discord_id'] . "> " . number_format($row['per']) . " per Fighter, "
					. number_format($row['dealt']) . " damage\r\n";
				$description .= "        " . number_format($pay) . " CARBON = " . number_format(floor($pay / 100)) . " DIAMOND\r\n";
			}
		}
	}

	if ($rewards) {
		/* Nothing is reset. The season column partitions the table, so last
		   month's runs can never fall into this month's board however often
		   this runs -- the one thing to avoid is running it twice for the
		   SAME month. */
		discordmsg("\u{1F480} DHC Bosses — week of " . date('j M', strtotime($wk)) . " results",
		           $description, "",
		           "https://skulliance.io/staking/leaderboards.php", 'dhcbosses');
	}

	renderLeaderboardList($lb_rows);
	if ($fireworks) fireworks();
}

/*
 * Close the week.
 *
 * Marks every outstanding score paid, ends every run, and resets every active
 * streak -- the period ending is the one thing that breaks a streak, which is
 * what makes each week a genuine race rather than a permanent lead for whoever
 * started first.
 *
 * THE CURRENT PUZZLE MUST BE CLEARED, not just the streak. A player at streak
 * 40 has a puzzle stored with 12 options and 1 attempt; drop their streak to 0
 * without clearing it and the board still shows those 12 options while
 * obscuraDifficulty(0) says 6 -- wrong column count, wrong attempt count, and a
 * tier label that contradicts the board. Clearing nft_id makes the next request
 * pick a fresh puzzle at the new tier.
 */
function resetObscuraRuns($conn) {
	$sql = "UPDATE obscura_scores SET reward = 1, active = 0 WHERE reward = 0";
	if ($conn->query($sql) !== TRUE) echo "Error: " . $sql . "<br>" . $conn->error;

	$sql = "UPDATE obscura_runs SET streak = 0, nft_id = NULL, answer_id = NULL,
	        options = NULL, attempts_used = 0, wrong = NULL, seen_collections = NULL,
	        updated_at = NOW()
	        WHERE streak > 0 OR nft_id IS NOT NULL OR seen_collections IS NOT NULL";
	if ($conn->query($sql) !== TRUE) echo "Error: " . $sql . "<br>" . $conn->error;
}

/* ============================================================
   END OBSCURA
   ============================================================ */

/* ============================================================
   REALM GUARDIANS

   Only the leaderboard lives here, because the boards registry does.
   Persistence, scoring and the Discord post are in guardians-lib.php,
   which is deliberately NOT included here -- see its header.
   ============================================================ */

define('GUARDIANS_CARBON', 100000);

/*
 * MONTHLY, not weekly, and that follows from the game rather than taste: a
 * single siege runs about half an hour and the long ones an hour, so a weekly
 * board would be decided by who had a free evening rather than by who played
 * well. Crypt Conquest is monthly for the same reason and uses the same
 * 100,000 CARBON pool.
 *
 * $monthly filters to runs not yet counted toward a payout (reward = 0, reset
 * by resetGuardians() below); $rewards actually pays out and is only ever
 * called from rewards.php's cron-triggered endpoint -- an EXTERNAL crontab
 * hitting rewards.php?guardians=1 once a month is what triggers it. Nothing in
 * this codebase schedules that itself; see MAINTENANCE.md.
 *
 * RANKED BY THE WAVE REACHED, AND TIED ON WAVES HELD.
 *
 * REQUESTED: "if a powerful realm reaches a high wave count but with less
 * actual waves, they should still be ranked next to a new player that reached
 * that level from scratch. In the case of a wave tie, the new player with more
 * waves actually played gets the edge. But I don't want a player that invested
 * in their realm for a head start feeling slighted."
 *
 * It used to rank on waves HELD alone, which is the opposite bias and the
 * reason this changed: a realm that had been built up for months started at
 * wave 80 and could only ever hold a handful, so the board read as a list of
 * people who had NOT invested. Both numbers say something true -- the wave is
 * how far the siege got, the held is how much of it you played -- so the wave
 * ranks and the held breaks the tie. Two players who both fell at wave 92 sit
 * together, and the one who climbed there from wave 3 is listed first.
 *
 * THE TIEBREAK IS TAKEN FROM THE RUN THAT SET THE BEST WAVE, not from the
 * player's best held anywhere. Those are routinely different sieges, because
 * realm power grows DURING a month: an early run might start at wave 40 and
 * hold 20, a later one start at 70 and hold 5. Comparing that player's 20
 * against somebody who genuinely held 20 on the tying wave would credit a
 * tiebreak they did not earn on the run being ranked. Hence the derived table
 * and the CASE -- the row being ranked is one siege, and every number on it
 * comes from that siege.
 *
 * Last tiebreak is fewest guardians lost, again on that same siege.
 */
function checkGuardiansLeaderboard($conn, $monthly=false, $rewards=false) {
	$carbon = GUARDIANS_CARBON;
	$where  = ($monthly || $rewards) ? "AND g.reward = 0" : "";
	/* The same filter, unaliased, for the derived table. If these two ever
	   disagree the board ranks this month's sieges against all-time bests. */
	$wsub   = ($monthly || $rewards) ? "AND reward = 0" : "";

	/* ---- GUARDIANS RANKING SQL (lifted and RUN by guardians-board-harness.php) ---- */
	$sql = "
		SELECT
			u.id AS user_id, u.username, u.discord_id, u.avatar, u.visibility,
			MAX(b.best_wave) AS best_wave,
			MAX(CASE WHEN g.wave = b.best_wave THEN g.held END) AS tie_held,
			MIN(CASE WHEN g.wave = b.best_wave THEN g.lost END) AS tie_lost,
			COUNT(*) AS sieges
		FROM guardians_scores g
		INNER JOIN users u ON u.id = g.user_id
		INNER JOIN (
			SELECT user_id, MAX(wave) AS best_wave
			FROM guardians_scores
			WHERE 1 $wsub
			GROUP BY user_id
		) b ON b.user_id = g.user_id
		WHERE 1 $where
		GROUP BY u.id
		ORDER BY best_wave DESC, tie_held DESC, tie_lost ASC
	";
	/* ---- END GUARDIANS RANKING SQL ---- */
	$result = $conn->query($sql);

	/*
	 * A FAILED QUERY IS NOT AN EMPTY BOARD. mysqli_report is off, so a query
	 * naming a column that does not exist returns FALSE rather than throwing --
	 * and the old shape fell straight through to "no sieges have been fought
	 * yet", which is a board quietly lying about a month of play. Say it.
	 */
	if ($result === false) {
		echo "<p>The leaderboard could not be read just now. Nothing has been lost -- "
		   . "every siege is still recorded. Please try again shortly.</p>";
		error_log('checkGuardiansLeaderboard: ' . $conn->error);
		return;
	}

	if ($result && $result->num_rows > 0) {
		$fireworks          = false;
		$leaderboardCounter = 0;
		$last_score         = null;
		$third_score        = null;
		$description        = "";
		$counter            = 0;
		$lb_rows            = [];

		while ($row = $result->fetch_assoc()) {
			$leaderboardCounter++;
			$counter++;
			/* SAME THREE, IN THE SAME ORDER AS THE ORDER BY. This drives the
			   shared-rank logic below, so if it ever disagrees with the sort,
			   two rows that tie are given different ranks and two that do not
			   are given the same one. The harness compares them. */
			$score = [intval($row['best_wave']), intval($row['tie_held']), intval($row['tie_lost'])];

			if ($leaderboardCounter <= 3) {
				global $leaderboard_top3;
				$leaderboard_top3[] = [
					'username'   => $row['username'],
					'discord_id' => $row['discord_id'],
					'avatar'     => $row['avatar'],
					'visibility' => $row['visibility'],
					'score'      => 'wave ' . number_format($row['best_wave']),
				];
			}

			$trophy = "";
			if ($leaderboardCounter == 1) {
				$trophy = "first";
			} elseif ($leaderboardCounter == 2) {
				$trophy = ($last_score != $score) ? "second" : "first";
				if ($last_score == $score) $leaderboardCounter--;
			} elseif ($leaderboardCounter == 3) {
				if ($last_score != $score) { $trophy = "third"; $third_score = $score; }
				else { $trophy = "second"; $leaderboardCounter--; }
			} elseif ($leaderboardCounter > 3 && $third_score == $score) {
				$trophy = "third"; $leaderboardCounter--;
			} elseif ($leaderboardCounter > 3 && $last_score == $score) {
				$leaderboardCounter--;
			}

			if (isset($_SESSION['userData']['user_id']) && $_SESSION['userData']['user_id'] == $row['user_id']) $fireworks = true;

			$highlight  = isset($_SESSION['userData']['user_id']) && $row['user_id'] == $_SESSION['userData']['user_id'];
			$avatar_url = avatar_url($row['discord_id'], $row['avatar']);
			$name_html  = "<a href='profile.php?username=" . urlencode($row['username']) . "'>" . htmlspecialchars($row['username']) . "</a>";
			$reward_col = ($monthly || $rewards) ? number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND" : '';
			/* Reached Wave first, because that is what the rank is. Waves Held
			   is the held of THAT siege -- the number that broke the tie -- not
			   the player's best from some other run. */
			$stats      = [
				'Reached Wave' => number_format($row['best_wave']),
				'Waves Held'   => number_format($row['tie_held']),
				'Sieges'       => number_format($row['sieges']),
			];
			$lb_rows[] = ['rank' => $leaderboardCounter, 'trophy' => $trophy, 'avatar_url' => $avatar_url, 'name' => $name_html, 'highlight' => $highlight, 'stats' => $stats, 'reward' => $reward_col];
			$last_score = $score;

			if ($rewards) {
				updateBalance($conn, $row['user_id'], 15, round($carbon / $leaderboardCounter));
				logCredit($conn, $row['user_id'], round($carbon / $leaderboardCounter), 15);
				if ($counter <= 45) {
					$description .= "- " . (($leaderboardCounter < 10) ? "0" : "") . $leaderboardCounter . " <@" . $row['discord_id'] . "> Reached Wave: " . $row['best_wave'] . ", Waves Held: " . $row['tie_held'] . "\r\n";
					$description .= "        " . number_format(round($carbon / $leaderboardCounter)) . " CARBON = " . number_format(floor(round($carbon / $leaderboardCounter) / 100)) . " DIAMOND\r\n";
				}
			}
		}

		if ($rewards) {
			resetGuardians($conn);
			// Notifications/default webhook, not the "guardians" channel -- that
			// one is for individual sieges falling as people play. Same split
			// Crypt Crawl and Crypt Conquest use.
			discordmsg("🛡️ Monthly Realm Guardians Leaderboard Results", $description, "", "https://skulliance.io/staking/leaderboards.php");
		}
		renderLeaderboardList($lb_rows);
		if ($fireworks) fireworks();
	} else {
		$scope = ($monthly || $rewards) ? "for the month" : "";
		echo "<p>No sieges have been fought yet $scope.</p>";
		echo '<form action="leaderboards.php" method="post"><input type="hidden" name="filterby" value="guardians"><input type="submit" class="small-button" value="View All Realm Guardians Leaderboard"></form><br><br>';
		echo '<img style="width:100%;" src="images/todolist.png"/>';
	}
}

/*
 * No status filter is needed here, unlike resetCryptConquests() -- and that is
 * worth stating, because the bug it fixed is the one this shape invites.
 *
 * A guardians_scores row is only ever written by guardiansRecordDefeat(), at
 * the moment a run is already over. There is no such thing as an in-progress
 * score row, so there is nothing here that could be stamped reward = 1 without
 * having been counted. The live run lives in guardians_runs and is deleted, not
 * flagged. If a row is ever written before a run resolves, this needs the same
 * filter Conquest has.
 */
function resetGuardians($conn) {
	$sql = "UPDATE guardians_scores SET reward = 1 WHERE reward = 0";
	if ($conn->query($sql) !== TRUE) {
		echo "Error: " . $sql . "<br>" . $conn->error;
	}
}

/* ============================================================
   END REALM GUARDIANS
   ============================================================ */
?>