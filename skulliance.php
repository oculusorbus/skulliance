<?php
/* avatar_url() -- required here rather than relied on from a caller: these are
   libraries, and a page that includes one without db.php would fatal on an
   undefined function at render time. require_once, so the usual path where
   db.php already pulled it in costs nothing. */
require_once __DIR__ . '/avatar-lib.php';
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Check if logged in
if(!isset($_SESSION['logged_in'])){
	// Check is session cookie exists
	$cookie = isset($_COOKIE['SessionCookie']) ? json_decode($_COOKIE['SessionCookie'], true) : null;
	if(is_array($cookie)){
		// Merge, don't replace -- $_SESSION = $cookie used to wipe out every
		// other key any other page had already written this session (e.g.
		// Crypt Crawl's own flash/guest-run state), on every single request
		// where the live session hadn't yet picked up 'logged_in' for
		// whatever reason. It also had no validation before the assignment:
		// a malformed/corrupted SessionCookie value (json_decode returning
		// null, e.g. a stale or tampered cookie) would null out the ENTIRE
		// session instead of just failing to restore login -- reported
		// directly by the user as pages elsewhere on the platform (not just
		// Crypt Crawl) intermittently bouncing to the error page and
		// killing an otherwise-valid session.
		// (array) cast, not a bare $_SESSION -- array_merge() throws an
		// uncaught TypeError (fatal, 500) in PHP 8 if $_SESSION isn't
		// already an initialized array at this point, which it isn't
		// guaranteed to be on every code path that reaches here.
		$_SESSION = array_merge((array)$_SESSION, $cookie);
	}else{
		/* Clear it on the way out. A cookie that will not decode -- truncated,
		   oversized, tampered with -- is sent again on every subsequent
		   request, so without this the visitor is pinned to the error page
		   with no way back short of clearing site data by hand. */
		if (isset($_COOKIE['SessionCookie'])) {
			setcookie('SessionCookie', '', time() - 3600);
		}
  		header('Location: error.php');
  		exit();
	}
}

/*
 * A REVEAL QUEUE CANNOT OUTLIVE THE MOMENT IT BELONGS TO.
 *
 * dhcf_unseen holds DHC trait drops awarded but not yet shown, so the next page
 * a player opens can pay the debt. It is ephemeral UI state -- but the tail of
 * this file serialises the whole of $_SESSION into a SIX-MONTH cookie, and on
 * any session without a live PHPSESSID (iOS Safari ITP, PWA standalone) that
 * cookie is restored as the session on every request. So anything left in this
 * key is not pending for a page or two, it is pending for half a year.
 *
 * That is exactly what happened: the clear endpoint ran after this file's
 * cookie write, so it could never remove the queue from the cookie, and a
 * PWA replayed the same drop on every launch until the player signed in from a
 * regular browser -- from inside the PWA there was nothing they could do. That
 * endpoint now rewrites the cookie itself, which fixes the cause; this is the
 * backstop, so any future clear that goes missing costs a few minutes of
 * repeats instead of being unrecoverable without a second device.
 *
 * Fifteen minutes is far longer than the hop from a game page to the next page,
 * which is all the queue is for.
 */
if (!empty($_SESSION['dhcf_unseen'])) {
	$dhcf_q_at = isset($_SESSION['dhcf_unseen_at']) ? (int)$_SESSION['dhcf_unseen_at'] : 0;
	// A queue with no stamp predates it, so it is at least as old as this deploy.
	if ($dhcf_q_at <= 0 || $dhcf_q_at < time() - 900) {
		unset($_SESSION['dhcf_unseen'], $_SESSION['dhcf_unseen_at']);
	}
	unset($dhcf_q_at);
}

extract($_SESSION['userData'] ?? []);
//print_r($_SESSION['userData']);
//print_r($_POST);
//exit();

$avatar_url = avatar_url($discord_id, $avatar);

/* Logic for maintenance mode that allows restriction to specific discord ids for troubleshooting
if($_SESSION['userData']['discord_id'] != "772831523899965440"){
	echo "The staking platform is in maintenance mode. Thanks for your patience.";
	exit;
}*/

// Always resolve the DB user_id into the session
checkUser($conn);

// Update last_login at most once per day to avoid writing on every page load
if (!empty($_SESSION['userData']['discord_id'])) {
	$did = mysqli_real_escape_string($conn, $_SESSION['userData']['discord_id']);

	/*
	 * READ IT BEFORE WRITING IT, and only once.
	 *
	 * Two things downstream need last_login AS IT WAS when this request
	 * started: whether an arrival is a dormant player an invite should pay
	 * for, and which referral traits were granted while the inviter was
	 * away. Asking after the UPDATE below makes every returning player look
	 * active and every invite look already-seen -- a feature that quietly
	 * does nothing, with no error anywhere.
	 *
	 * The guard on the UPDATE is `last_login < NOW() - INTERVAL 1 DAY`, so
	 * on a second page load the same day this value is still yesterday's,
	 * which is what both callers want.
	 */
	$skl_prev_login = null;
	$plr = mysqli_query($conn, "SELECT last_login FROM users WHERE discord_id = '$did' LIMIT 1");
	if ($plr && ($plrow = mysqli_fetch_assoc($plr))) $skl_prev_login = $plrow['last_login'];

	mysqli_query($conn, "UPDATE users SET last_login = NOW() WHERE discord_id = '$did' AND (last_login IS NULL OR last_login < NOW() - INTERVAL 1 DAY)");

	/*
	 * An invite pays out here because this is the one place every arrival
	 * passes through, signed in, with the previous login still readable.
	 * Both calls are no-ops unless there is something to do.
	 */
	if (is_file(__DIR__ . '/lib/referral-lib.php')) {
		require_once __DIR__ . '/lib/referral-lib.php';
		if (!empty($_SESSION['userData']['user_id'])) {
			ref_credit($conn, (int)$_SESSION['userData']['user_id'], $skl_prev_login);

			/* Traits earned while they were away. dhcf_award() does not queue
			   a reveal for a user who was not the one making the request, so
			   the inviter's modal is replayed from the ledger here. */
			$skl_owed = ref_replay($conn, (int)$_SESSION['userData']['user_id'], $skl_prev_login);
			/*
			 * AND TRAITS A CRON AWARDED WHILE THEY WERE AWAY. Same problem,
			 * different fence: a weekly settle has no session to park a
			 * reveal in, so the first DHC Bosses payout reached players
			 * through Discord and nowhere else.
			 *
			 * IT DOES NOT TAKE $skl_prev_login, and that is the whole point.
			 * It used to, and because the UPDATE below moves last_login at
			 * most once a day, the fence sat at a player's first page load
			 * all day and the queue refilled on every navigation -- a modal
			 * that reopened faster than it could be dismissed. It stamps
			 * dhc_trait_drops.revealed_at instead. See
			 * dhcf_replay_unattended().
			 */
			if (function_exists('dhcf_replay_unattended')) {
				$skl_cron = dhcf_replay_unattended($conn,
					(int)$_SESSION['userData']['user_id']);
				if ($skl_cron) $skl_owed = array_merge($skl_owed, $skl_cron);
			}
			if ($skl_owed) {
				if (!isset($_SESSION['dhcf_unseen']) || !is_array($_SESSION['dhcf_unseen'])) {
					$_SESSION['dhcf_unseen'] = array();
					$_SESSION['dhcf_unseen_at'] = time();
				}
				foreach ($skl_owed as $skl_d) {
					if (count($_SESSION['dhcf_unseen']) < DHCF_UNSEEN_MAX) $_SESSION['dhcf_unseen'][] = $skl_d;
				}
			}
		}
	}

	/*
	 * WELCOME BACK. Somebody returning after a month away gets a
	 * background, a torso and a head -- exactly the three slots a legal
	 * Fighter needs -- so there is something to DO on the page they
	 * land on rather than a dashboard of things they have forgotten.
	 *
	 * NOT TIED TO BEING INVITED. The owner's lapsed panel is for
	 * deciding who to write to personally; this fires for everyone who
	 * comes back on their own, which is most of them. The admin preview
	 * and this grant are the same calculation, so a DM promising a
	 * package cannot disagree with what arrives.
	 *
	 * THE CHEAP TEST IS INLINE AND FIRST. return-gift.php pulls in
	 * dhcfighters-lib.php, and this file is included on every signed-in
	 * page load on the platform -- loading the Fighter library for the
	 * 99% of arrivals who were here yesterday is a cost for nothing.
	 * The date arithmetic below is free and false almost always.
	 *
	 * THE 30 HERE MUST MATCH RETURN_GIFT_DAYS, and cannot reference it:
	 * the constant lives in the file this gate exists to avoid loading.
	 * A duplicated number that silently disables a feature is the worst
	 * kind, so lapsed-harness.php reads both and fails if they drift --
	 * lower the constant without lowering this and nobody qualifies,
	 * with nothing in any log to say why.
	 */
	if (!empty($_SESSION['userData']['user_id']) && !empty($skl_prev_login)
	    && is_file(__DIR__ . '/lib/return-gift.php')) {
		$skl_was = strtotime((string)$skl_prev_login);
		if ($skl_was && (time() - $skl_was) >= 30 * 86400) {
			/* Buffered: this reaches the Discord notifier and the
			   credentials chain behind it, and skulliance.php is included
			   by AJAX endpoints where a stray warning is broken JSON. */
			ob_start();
			try {
				require_once __DIR__ . '/lib/return-gift.php';
				if (return_gift_due($conn, (int)$_SESSION['userData']['user_id'], $skl_prev_login)) {
					return_gift_grant($conn, (int)$_SESSION['userData']['user_id'],
					                  $_SESSION['userData']['discord_id']);
				}
			} catch (Throwable $skl_e) {
				/* A present is never worth a white page. This file is on
				   every signed-in request on the platform, so anything
				   thrown in here would take out the Launchpad, the games
				   and every AJAX endpoint at once. */
				error_log('return-gift: ' . $skl_e->getMessage());
			}
			/* Outside the catch: the buffer has to close on both paths or
			   the rest of the page is swallowed. */
			ob_end_clean();
		}
	}
}

// Realm Location Upgrades
$points_multiplier = 2;

// Initiate variables
$member = false;
$elite = false;
$innercircle = false;
$roles = $_SESSION['userData']['roles'];
if(!empty($roles)){
	foreach ($roles as $key => $roleData) {
		switch ($roleData) {
		  case "949930195584954378":
			$member = true;
			break;
  		  case "949930360681140274":
  			$elite = true;
  			break;
		  case "949930529841635348":
		    $innercircle = true;
			break;
		  default:
			break;
		}
	}
	/*
	 * NOT WHILE A VERIFICATION PASS IS REWRITING OWNERSHIP.
	 *
	 * Everything below reads the nfts table through verifyMembershipNFTs()
	 * and deletes any Discord role the answer does not justify. The nightly
	 * cron starts by setting nfts.user_id = 0 for everyone it is about to
	 * re-verify and restores it one wallet at a time, so for the length of
	 * that pass this reads an empty table -- and strips every membership
	 * role from whoever happens to load the page.
	 *
	 * Reported by a player who had to re-verify to get back into Discord
	 * after visiting at 3am, and invisible afterwards: ownership is back
	 * minutes later, the page looks right, and only the roles are gone.
	 *
	 * Skipped entirely rather than made additive-only. The same empty read
	 * is what would be deciding either way, and a role granted from it
	 * would be as wrong as one taken. The next page load after the pass
	 * reconciles normally. See lib/verify-window.php.
	 */
	require_once __DIR__ . '/lib/verify-window.php';
	if(sizeof(getAddressesDiscord($conn)) != 0 && !skl_verify_window_active()
	   && (str_contains($_SERVER['REQUEST_URI'], "my-nfts.php") || str_contains($_SERVER['REQUEST_URI'], "dashboard.php"))){
		$status = array();
		$status = verifyMembershipNFTs($conn, $roles);
		// Member
		if(!$member){
			$member = member($status, true);
			if($member){
				$elite = elite($status, true);
			}
			if($elite){
				$innercircle = innercircle($status, true);
			}
		}else{ // Default to member check in case already a member but no longer own qualifying NFTs
			$member = member($status, false, $roles);
		}
		// Elite
		if($member && !$elite){
			$elite = elite($status, true);
			if($elite){
				$innercircle = innercircle($status, true);
			}
		}else{ // Default to elite check in case already an elite member but no longer own qualifying NFTs
			$elite = elite($status, false, $roles);
		}
		// Inner Circle
		if($member && $elite && !$innercircle){
			$innercircle = innercircle($status, true);
		}else{ // Default to inner circle check in case already an inner circle member but no longer own qualifying NFTs
			$innercircle = innercircle($status, false, $roles);
		}
		if(!$status["diamond"] && in_array("1097916579250978907", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "1097916579250978907", "delete");
		}
		if(!$status["crypties"] && in_array("944816668327166002", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "944816668327166002", "delete");
		}
		if(!$status["kimosabe"] && in_array("944817126705885234", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "944817126705885234", "delete");
		}
		if(!$status["sinder"] && in_array("944817421976490056", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "944817421976490056", "delete");
		}
		if(!$status["hype"] && in_array("952215678100852807", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "952215678100852807", "delete");
		}
		if(!$status["ohhmeed"] && in_array("944816868911370290", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "944816868911370290", "delete");
		}
		if(!$status["galactico"] && in_array("944817486124171324", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "944817486124171324", "delete");
		}
		
		$status = verifyRitualNFTs($conn, $roles);
		if(!$status["BOGEYMAN"] && in_array("1258837960413937695", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "1258837960413937695", "delete", "1235869893664964608");
		}
		if(!$status["RITUAL"] && in_array("1258838665304735785", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "1258838665304735785", "delete", "1235869893664964608");
		}
		if(!$status["V/H/S"] && in_array("1258838325280641075", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "1258838325280641075", "delete", "1235869893664964608");
		}
		if(!$status["JOHN DOE"] && in_array("1258838187929899018", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "1258838187929899018", "delete", "1235869893664964608");
		}
		if(!$status["BEELZEBUB"] && in_array("1258839170194079949", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "1258839170194079949", "delete", "1235869893664964608");
		}
		if(!$status["SKADA"] && in_array("1258848946248220702", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "1258848946248220702", "delete", "1235869893664964608");
		}
		if(!$status["Nemonium x Ritual"] && in_array("1259251384998690866", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "1259251384998690866", "delete", "1235869893664964608");
		}
	}
}
/*
 * THE WHOLE RULE, IN ONE PLACE AND IN ONE PIECE.
 *
 * It used to be the `else` of the role switch above, which made it an
 * ANY-ROLE check wearing a membership check's comment. Pulled out here
 * because the branch it lived in is a hundred lines of Discord calls that
 * cannot be run from a harness, and "who gets turned away" is exactly the
 * part that needed testing -- see frontdoor-roles-harness.php.
 *
 * NO ROLES AT ALL. Three reports of the same thing, the last one worded
	 * "why am I redirected here instead of the staking website?" -- because
	 * this used to send them to discord.gg, which on a phone opens the
	 * Discord app, in a server they are very often already in. They were
	 * thrown off the site with no explanation and nothing to do next.
	 *
	 * AN EMPTY ROLES ARRAY IS NOT A VERDICT. It is what process-oauth.php
	 * returns for a brand new member who has not been through the front
	 * door yet, for somebody not in the guild, AND for a lookup that failed
	 * -- a rate limit during a mint rush looks exactly like "not a member".
	 * So a list we could not read never turns anybody away: they fall
	 * through as a non-member, which is already what somebody holding a
	 * role but not the Member role gets. This branch is an any-role check,
	 * not a membership check; membership is $member, decided below.
	 *
	 * AND THE DESTINATION IS ON THIS SITE. join.php is the front door --
	 * the thing a new member actually needs to do -- and it works out for
	 * itself whether they need the invite or the quiz. RELATIVE, because
	 * the login cookie is host-only and an absolute link to one host is
	 * what caused the earlier sign-in loop.
	 */
/** After this many bounces in one session, stop bouncing. */
if (!defined('SK_GATE_MAX_BOUNCES')) define('SK_GATE_MAX_BOUNCES', 2);

function sk_gate_bounce(&$session) {
	$roles = isset($session['userData']['roles']) && is_array($session['userData']['roles'])
	       ? $session['userData']['roles'] : array();
	if (!empty($roles)) return '';
	$known = !isset($session['userData']['roles_known'])
	      || !empty($session['userData']['roles_known']);
	if (!$known) return '';
	/*
	 * A LOOP BETWEEN TWO OF OUR OWN PAGES IS WORSE THAN LETTING SOMEBODY IN.
	 *
	 * Reported as "Trapped here": a member holding Candidate was sent to
	 * join.php, correctly told "you are already in", pressed Go to the
	 * Launchpad and arrived back at join.php -- because this reads the
	 * SESSION and the session's roles list was the empty one taken at
	 * login. visitor_ensure() now writes what Discord actually says into
	 * it, which fixes the cause.
	 *
	 * This is the backstop, and it exists because the cause had already
	 * been fixed once: the quiz pass updates the session too, and that was
	 * not enough, because "already in" is a path that passes nothing. The
	 * next way for this list to go stale will be a third one. After two
	 * bounces they fall through as a non-member -- which is exactly what
	 * somebody holding a role but not the Member role already gets, and a
	 * page they can read beats a door that will not stop closing.
	 */
	$n = isset($session['sk_gate_bounces']) ? (int)$session['sk_gate_bounces'] : 0;
	if ($n >= SK_GATE_MAX_BOUNCES) return '';
	$session['sk_gate_bounces'] = $n + 1;
	return 'join.php';
}
$sk_bounce = sk_gate_bounce($_SESSION);
if ($sk_bounce !== '') {
	/* exit(), which was missing: this file is INCLUDED, so without it the
	   whole page carried on rendering behind the redirect. */
	header('Location: ' . $sk_bounce);
	exit();
}

function member($status, $message, $roles=array()){
	if($status["crypties"] && $status["kimosabe"] && $status["sinder"]){
		if(!in_array("949930195584954378", $roles)){
			array_push($_SESSION['userData']['roles'], "949930195584954378");
			// Member Role
			assignRole($_SESSION['userData']['discord_id'], "949930195584954378");
		}
		if($message){
			$title = "Congratulations ".$_SESSION['userData']['name']."!";
			$description = "<@".$_SESSION['userData']['discord_id']."> just became an official member of the Skulliance!";
			$imageurl = "https://www.madballs.net/skulliance/gifs/meme3.gif";
			//discordmsg($title, $description, $imageurl, "https://skulliance.io/staking", "general");
			//discordmsg($title, $description, $imageurl, "https://skulliance.io/staking", "member");
		}
		return true;
	}else{
		if(in_array("949930195584954378", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "949930195584954378", "delete");
		}
		return false;
	}
}

function elite($status, $message, $roles=array()){
	if($status["hype"] && $status["ohhmeed"] && $status["galactico"]){
		if(!in_array("949930360681140274", $roles)){
			array_push($_SESSION['userData']['roles'], "949930360681140274");
			// Elite Role
			assignRole($_SESSION['userData']['discord_id'], "949930360681140274");
		}
		if($message){
			$title = "Congratulations ".$_SESSION['userData']['name']."!";
			$description = "<@".$_SESSION['userData']['discord_id']."> just became an elite member of the Skulliance!";
			$imageurl = "https://www.madballs.net/skulliance/gifs/meme2.gif";
			//discordmsg($title, $description, $imageurl, "https://skulliance.io/staking", "general");
			//discordmsg($title, $description, $imageurl, "https://skulliance.io/staking", "elite");
		}
		return true;
	}else{
		if(in_array("949930360681140274", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "949930360681140274", "delete");
		}
		return false;
	}
}

function innercircle($status, $message, $roles=array()){
	if($status["diamond"]){
		if(!in_array("949930529841635348", $roles)){
			array_push($_SESSION['userData']['roles'], "949930529841635348");
			// Inner Circle Role
			assignRole($_SESSION['userData']['discord_id'], "949930529841635348");
		}
		if($message){
			$title = "Congratulations ".$_SESSION['userData']['name']."!";
			$description = "<@".$_SESSION['userData']['discord_id']."> just became an official member of the Skulliance Inner Circle!";
			$imageurl = "https://www.madballs.net/skulliance/gifs/meme1.gif";
			//discordmsg($title, $description, $imageurl, "https://skulliance.io/staking", "general");
			//discordmsg($title, $description, $imageurl, "https://skulliance.io/staking", "innercircle");
		}
		return true;
	}else{
		if(in_array("949930529841635348", $roles)){
			assignRole($_SESSION['userData']['discord_id'], "949930529841635348", "delete");
		}
		return false;
	}
}
/*
if(!$member){
	header("Location: https://skulliance.io/staking/info.php");
}else{
	// Call initial DB functions
	checkUser($conn);
}*/

$projects = array();
$projects = getProjects($conn);
$creators = array();
foreach($projects AS $id => $project){
	$creators[$id] = $project["discord_id"];
}

//Item purchases
if(isset($_POST['item_id'])) {
	if($member){
		if(!checkTransaction($conn, $_POST['item_id'])){
			$quantity = getItemQuantity($conn, $_POST['item_id']);
			if($quantity >= 1){
				$project = array();
				$project = getProjectInfo($conn, $_POST['primary_project_id']);
				$price = getItemPrice($conn, $_POST['item_id']);
				if($_POST['project_id'] == 7 && $_POST['primary_project_id'] != 7){
					$price = $price/$project["divider"];
				}
				$balance = getBalance($conn, $_POST['project_id']);
				if($balance >= $price){
					$item = getItemInfo($conn, $_POST['item_id'], $_POST['project_id']);
					$havoc_worlds = false;
					if(str_contains($item["name"], "S2 Havoc Worlds")){
						$havoc_worlds = true;
					}
					if($havoc_worlds){
						$response = "";
						$response = havocWorlds($havoc_key, getAddress($conn));
						if($response == "error"){
							exit;
						}
					}
					updateBalance($conn, $user_id, $_POST['project_id'], -$price);
					updateQuantity($conn, $_POST['item_id']);
					logDebit($conn, $user_id, $_POST['item_id'], $price, $_POST['project_id']);
					$title = $item["name"]." Purchased";
					$description = $item["name"]." purchased for ".number_format($price)." $".$item["currency"]." by "."<@".getDiscordID($conn).">";
					$imageurl = $item["image_url"];
					discordmsg($title, $description, $imageurl, "https://skulliance.io/staking", "store");
					if($item["override"] == "0"){
						$discord_id = $project["discord_id"];
					}else{
						$discord_id = "772831523899965440";
					}
					if($havoc_worlds){
						$discord_id = getDiscordID($conn);
						$content = "You must use this whitelisted wallet to mint: ".getAddress($conn)."\r\n\r\nHere is the link to mint a S2 Havoc Worlds NFT: ".$response;
					}else{
						$content = $item["name"]." purchased for ".$price." ".$item["currency"]." by "."<@".getDiscordID($conn).">". "\r\n ".$imageurl." \r\n Please send NFT to ".getAddress($conn);
					}
					# Open the DM first
					$newDM = MakeRequest('/users/@me/channels', array("recipient_id" => $discord_id));
					# Check if DM is created, if yes, let's send a message to this channel.
					if(isset($newDM["id"])) {
					    $newMessage = MakeRequest("/channels/".$newDM["id"]."/messages", array("content" => $content));
					}
					if($havoc_worlds){
						alert("Congratulations! You have successfully purchased this item. You have received a DM from Skull Bot with instructions to mint your S2 Havoc NFT.");
					}else{
						alert("Congratulations! You have successfully purchased this item. The creator has received your wallet address and will send the item at their earliest convenience. Please be patient.");
					}
				}else{
					alert("You do not have enough currency to purchase this item.");
				}
			}else{
				alert("You cannot purchase this item because it is out of stock.");
			}
		}else{
			alert("Your purchase has been prevented because you\'ve already purchased this item before. Don\'t be greedy. Let others have a chance to redeem NFT rewards.");
		}
	}else{
		// Redirect non-members to the splash page for membership information
		header("Location: info.php");
	}	
}

function havocWorlds($havoc_key, $address){
	// URL to send the request to
	// Preprod
	//$url = "https://api-testnet.havocworlds.io/havoc/staking/skulliance-claim";
	// Mainnet
	$url = "https://api.havocworlds.io/havoc/staking/skulliance-claim";

	// Data to send (single variable)
	$data = array(
	    'claimer_address' => $address
	);
	
	// Convert data to JSON
	$jsonData = json_encode($data);

	// Set headers array
	$headers = array(
	    "Havoc-Key: " . $havoc_key,       // Correct header as per instructions
	    "Content-Type: application/json",      // Explicitly set to JSON
	    "Accept: application/json"             // Ensure server returns JSON (optional)
	);

	// Initialize CURL
	$ch = curl_init($url);

	// Set CURL options
	curl_setopt($ch, CURLOPT_POST, true);
	curl_setopt($ch, CURLOPT_POSTFIELDS, $jsonData);  // Send raw JSON data
	curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
	curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
	curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);   // Apply headers
	curl_setopt($ch, CURLOPT_VERBOSE, true);          // Enable verbose output for debugging

	// Execute the request
	$response = curl_exec($ch);

	// Check for errors
	if (curl_errno($ch)) {
	    echo 'Error:' . curl_error($ch);
		return "error";
	} else {
	    // Output the response
	    //echo $response;
		// Preprod
		//$mint_url = "https://testnet.havocworlds.io/mint/?rid=";
		// Mainnet
		$mint_url = "https://havocworlds.io/mint/?rid=";
		return $mint_url.$response;
	}

	// Close CURL session
	curl_close($ch);
}

/*
 * Item submission to store.
 *
 * GATED ON THE WHOLE FORM, NOT JUST name.
 *
 * This used to engage on `isset($_POST['name'])` alone, and skulliance.php is
 * included by every page on the platform -- so ANY form that happened to call
 * a field "name" was treated as a store submission. The Monstrocity boss
 * form posts a boss name and a project_id, and got
 * "Please fill out all the fields in the item submission form" on a save that
 * had worked perfectly.
 *
 * The alert was the harmless end of it. A form posting name, image_url,
 * price, quantity and project_id together would have CREATED A STORE LISTING
 * and announced it to Discord, from a page that has nothing to do with the
 * store.
 *
 * Requiring the store's own fields to be PRESENT fixes both. The real form
 * (store.php) sends all of them, so its empty-field alert still works
 * exactly as before -- isset() is about the field existing, the check inside
 * is still about it being filled in.
 */
if(isset($_POST['name'], $_POST['image_url'], $_POST['price'], $_POST['quantity'], $_POST['project_id'])){
	if($_POST['name'] != "" && $_POST['image_url'] != "" && $_POST['price'] != "" && $_POST['quantity'] != "" && $_POST['project_id'] != ""){
		if(isset($_POST['override'])){
			createItem($conn, $_POST['name'], $_POST['image_url'], $_POST['price'], $_POST['quantity'], $_POST['project_id'], $_POST['override']);
		}else{
			createItem($conn, $_POST['name'], $_POST['image_url'], $_POST['price'], $_POST['quantity'], $_POST['project_id']);
		}
		$title = "New Store Listing: ".$_POST['name'];
		$project = getProjectInfo($conn, $_POST['project_id']);
		$description = $_POST['name']." listed for ".number_format($_POST['price'])." $".$project["currency"]." by "."<@".getDiscordID($conn).">"."\r\nQuantity: ".$_POST['quantity'];
		$imageurl = $_POST['image_url'];
		discordmsg($title, $description, $imageurl, "https://skulliance.io/staking", "store");
	}else{
		alert("Please fill out all the fields in the item submission form.");
	}
}

// Handle wallet selection
if(isset($_POST['stakeaddress'])){
	checkUser($conn);
	checkAddress($conn, $_POST['stakeaddress'], $_POST['address']);
	$addresses = array();
	$addresses = getAddresses($conn);
	//$addresses[0] = $_POST['stakeaddress'];
	$policies = array();
	$policies = getPolicies($conn);
	// Get all NFT asset IDs to determine whether to update DB records, saves on DB resources instead of individual DB calls to check NFT presence
	$asset_ids = array();
	$asset_ids = getNFTAssetIDs($conn);
	/* Cardano only: this is followed by verifyNFTs(), which re-verifies Cardano
	   and nothing else. Clearing every chain here would zero this user's XRPL
	   rows with nothing to restore them. */
	removeUser($conn, $_SESSION['userData']['user_id'], 1);
	
	verifyNFTs($conn, $addresses, $policies, $asset_ids);
	/* Ownership is back: stop suppressing role reconciliation. */
	skl_verify_window_close();
	assignRole($_SESSION['userData']['discord_id'], "1119732763956871199");
	alert("YOUR NFTs ARE NOW STAKED! Your wallet with stake address: ".$_POST['stakeaddress']." has been successfully connected. The qualifying NFTs in your wallet have now been verified and will automatically begin accruing rewards nightly. You can connect additional wallets as well. They will not replace the wallet you just connected. You have also been assigned the Staker role in the Skulliance discord. Enjoy Skulliance staking!");
}

// Refresh User Wallets
if(isset($_POST['refresh'])){
	if(isset($_SESSION['userData']['user_id'])){ 
		/*
		 * NEVER CLEAR WHAT WE CANNOT PUT BACK.
		 *
		 * This block drops the user's Cardano NFT associations and then
		 * restores them from their wallets. Those two statements are a
		 * transaction in everything but name: if the second does not run,
		 * the member is left holding nothing, their rewards stop, and
		 * nothing in the interface says why.
		 *
		 * AND THE SECOND ONE COULD NOT ALWAYS RUN. verifyNFTs() lives in
		 * verify.php, and the Refresh Connected Wallet(s) button is in
		 * header.php -- on EVERY page -- posting to whatever page it is
		 * currently on. 42 of the 63 pages that render that button do not
		 * load verify.php, so on any of them the clear committed and the
		 * restore died with
		 *
		 *   Fatal error: Call to undefined function verifyNFTs()
		 *
		 * Found on 2026-10-30 when an admin page posted a field of its own
		 * called `refresh` and the owner's NFTs came off the platform. The
		 * same press from activity.php or collections.php would have done
		 * it to any member.
		 *
		 * So: load it, and if it still is not there, REFUSE. A refresh
		 * that does nothing is a nuisance; one that half-runs costs
		 * somebody their holdings.
		 */
		if (!function_exists('verifyNFTs') && is_file(__DIR__ . '/verify.php')) {
			require_once __DIR__ . '/verify.php';
		}
		if (!function_exists('verifyNFTs')) {
			error_log('wallet refresh refused on ' . basename($_SERVER['PHP_SELF'] ?? '?')
				. ': verifyNFTs() is unavailable, so nothing was cleared.');
			alert("Your wallets could not be refreshed from this page. Nothing has changed — "
				. "please try again from the Wallets page.");
		} else {
		// Get all NFT asset IDs to determine whether to update DB records, saves on DB resources instead of individual DB calls to check NFT presence
		$asset_ids = array();
		$asset_ids = getNFTAssetIDs($conn);
		// Remove user's association with their NFTs in preparation for verification
		removeUser($conn, $_SESSION['userData']['user_id'], 1);   // Cardano: verifyNFTs() below restores only this chain
		// Verify all NFTs from wallets in the DB for a specific user
		verifyNFTs($conn, getAddresses($conn), getPolicies($conn), $asset_ids);
		/* Ownership is back: stop suppressing role reconciliation. */
		skl_verify_window_close();
		alert("Your wallet(s) have been successfully refreshed. Any newly acquired qualifying NFTs have been accounted for in your wallet and will automatically begin accruing rewards nightly. You can connect additional wallets as well. They will not replace the wallets you have already connected. Enjoy Skulliance staking!");
		}
	}
}

/*
 * THE THREE CRAFTING POSTS ARE GONE FROM THE PANEL.
 *
 * convert, shatter and burn are ajax/craft.php now, so the reveal in
 * crafting-modal.php can animate the real outcome rather than guessing
 * one before a page reload. These handlers are KEPT, not deleted: the
 * forms are still in the markup, a browser with no JavaScript still
 * submits them, and that path has to keep paying out. The validation
 * here and the validation in the endpoint are the same validation.
 */
// Crafting
if(isset($_POST['balance'])){
	$minbalance = 0;
	$minbalance = getMinimumBalance($conn);
	// Double check submitted balance before crafting
	if($_POST['balance'] > 0 && $_POST['balance'] <= $minbalance){
		craft($conn, $_POST['balance']);
		alert("You have successfully crafted ".number_format($_POST['balance'])." DIAMOND. ".number_format($_POST['balance'])." of every other project currency has been deducted from your balances.");
	}
}

// Shattering
if(isset($_POST['diamond'])){
	$balances = array();
	$balances = getBalances($conn);
	$diamond = $balances["DIAMOND"];
	// Double check submitted balance before crafting
	if($_POST['diamond'] > 0 && $_POST['diamond'] <= $diamond){
		shatter($conn, $_POST['diamond']);
		alert("You have successfully shattered ".number_format($_POST['diamond'])." DIAMOND. ".number_format($_POST['diamond'])." of every other project currency has been added to your balances.");
	}
}

// Burning
if(isset($_POST['carbon'])){
	$carbon_balance = getBalance($conn, 15);
	if($_POST['carbon'] <= $carbon_balance){
		burn($conn, $_POST['carbon'], 15);
		alert("You have successfully burned ".number_format($_POST['carbon'])." CARBON and formed ".(number_format($_POST['carbon']/100))." DIAMOND.");
	}
}

function renderVisibility($page){
	global $conn;
	
	if(isset($_SESSION['userData']['user_id'])){
		$visibility = 0;
		if(isset($_POST['visibility'])){
			if($_POST['visibility'] == "hidden"){
				$visibility = 1;
			}else if($_POST['visibility'] == "visible"){
				$visibility = 2;
			}
			updateVisibility($conn, $visibility);
		}
	
		$visibility = 0;
		$hidden = "";
		$visible = "";
		$visibility = getVisibility($conn);
		if($visibility == "2"){
			$visible = "checked";
		}else if($visibility == "1"){
			$hidden = "checked";
		}
	
		echo '
		<div class="visibility">
		<li class="role">
			<strong>Visibility of NFT Collection on Public Profile and Leaderboards</strong>
		</li>
		<li class="role">
			<form id="privacyForm" action="'.$page.'.php" method="post">
			  <br>	
			  <input type="radio" id="visible" name="visibility" value="visible" '.$visible.'>
			  <label for="visible">Visible</label><br>
			  <input type="radio" id="hidden" name="visibility" value="hidden" '.$hidden.'>
			  <label for="hidden">Hidden</label><br>
			  <br>
			  <input type="submit" value="Submit" class="small-button" id="visibility-button">
			  <br><br>
			</form>
		</li>
		</div>';
	}
}

/*
 * The button that opens the wallet modal.
 *
 * This was an empty stub, on the reasoning that connecting is "handled by the
 * global modal in header.php". But the only thing that opens that modal is an
 * unlabelled icon in the top nav, so wallets.php listed your wallets, told you
 * you could connect as many as you like, and offered no way to do it. Reported
 * by a user who could not find how to add a second wallet.
 *
 * On the wallets page the button is always shown -- adding another wallet is
 * the entire point of that page. Everywhere else it appears only when the
 * account has NO wallet yet, which is what these call sites originally existed
 * to prompt; showing it to someone already connected is just noise.
 */
function renderWalletConnection($page){
	global $conn;
	if(!isset($_SESSION['userData']['user_id'])) return;

	$wallet_count = 0;
	if(isset($conn) && $conn instanceof mysqli){
		$wallets = getWallets($conn);
		$wallet_count = is_array($wallets) ? count($wallets) : 0;
	}

	$is_wallets_page = ($page === "wallets");
	if(!$is_wallets_page && $wallet_count > 0) return;

	$label = $wallet_count > 0 ? "Connect Another Wallet" : "Connect a Wallet";
	?>
	<li class="role wallet-connect-cta">
		<button type="button" class="small-button wallet-connect-btn" onclick="openWalletModal()">
			<img src="icons/wallet.png" alt="" class="wallet-connect-icon"><?php echo $label; ?>
		</button>
	</li>
	<?php
}

function renderCurrency($conn, $skulliance=true){
	if($skulliance == true){
		$balances = getBalances($conn);
	}else{
		$balances = getBalances($conn, false);
	}
	if(isset($balances)){
	foreach($balances AS $currency => $balance){ 
		?>
		<li class="role"><img class="icon" src="icons/<?php echo strtolower(str_replace("$", "", $currency));?>.png"/>
			<?php
			echo number_format($balance)." ".$currency;
			?>
		</li>
	<?php }} ?>
		</ul>
	<?php
}

function renderDailyRewards($rewards){
	$count = 0;
	// Existing rewards
	if(is_array($rewards)){
		foreach($rewards AS $index => $reward){
			renderDailyReward($reward["day"], $reward["currency"], $reward["amount"]);
		}
		$count = count($rewards);
	}else{
		$count = 0;
	}
	// Potential rewards
	$reward_tiers = getRewardTiers();
	$count++;
	if($count <= 7){
	  renderDailyReward($count, "RANDOM".$count, $reward_tiers[$count], true);
	}
	$count++;
	for ($count; $count <= 7; $count++) {
      renderDailyReward($count, "RANDOM".$count, $reward_tiers[$count]);
	}	
}

function renderDailyReward($day, $currency, $amount, $reward=false) {
	$consumables = array();
	$consumables[1] = "random-reward";
	$consumables[2] = "25-success";
	$consumables[3] = "fast-forward";
	$consumables[4] = "50-success";
	$consumables[5] = "75-success";
	$consumables[6] = "double-rewards";
	$consumables[7] = "100-success";
	$greyed_out = "";
	if(str_contains($currency, "RANDOM")){
		$greyed_out = " greyed-out";
	}
	if($reward){
		echo "<li class='role".$greyed_out."' id='reward'>";
	}else{
		echo "<li class='role".$greyed_out."'>";
	}
	echo "<span style='display:flex;align-items:center;gap:8px;flex-wrap:nowrap;white-space:nowrap;font-size:0.9rem;'>"
		."<strong>Day ".$day.":</strong>"
		."<img class='icon' style='margin-right:0;' src='icons/".$consumables[$day].".png'/>"
		."<span>+</span>"
		."<img class='icon' style='margin-right:0;' src='icons/".strtolower($currency).".png'/>"
		/* number_format, because the ladder is in the thousands now and
		   "+3000" beside the missions page's "+3,000" reads as a bug. */
		."<span>+".number_format((float)$amount)."&nbsp;".preg_replace('/[0-9]+/', '', $currency)."</span>"
		."</span>";
	echo "</li>";
}

function renderDailyRewardsSection(){
	global $conn;
	echo "<ul>";
	if(getDailyRewardEligibility($conn)) {
		// Reset daily reward streak if yesterday's daily reward wasn't claimed
		if(!verifyYesterdaysRewards($conn)){
			resetDailyRewardStreak($conn);
		}
	}
	$days = getStreakRewards($conn);
	renderDailyRewards($days);
	if(getDailyRewardEligibility($conn)) {
		echo '<li class="role no-border-style" id="claimed" style="display:none;">';
		echo '<strong>Daily Reward Claimed</strong>';
		echo '</li>';
		echo '<li class="role" id="progress_bar" style="display:none;">';
		echo '</li>';
		echo '<li class="role" id="remaining" style="display:none;">';
		echo '</li><br>';
			echo '<input id="claimRewardButton" type="button" value="Claim Reward" class="button" onclick="javascript:dailyReward();">';
	} else {
		echo '<li class="role no-border-style">';
		echo '<strong>Daily Reward Already Claimed</strong>';
		echo '</li>';
		echo '<li class="role">';
		echo getRewardProgressBar($conn);
		echo '</li>';
		echo '<li class="role">';
		echo getRewardTimeRemaining($conn);
		echo '</li>';
 	}
	echo "<li class='role' style='margin-top:8px;'>Total Streaks: ".getStreaksTotal($conn)."&nbsp;&nbsp;";
	echo '<form style="position:relative;top:-4px;" action="leaderboards.php" method="post"><input type="hidden" name="filterbystreak" id="filterbystreak" value="monthly-streaks"><input type="submit" class="small-button" value="Leaderboard"></form>';
	echo "</li>";
	echo '</ul>';
}

function getRewardTimeRemaining($conn){
	$maxdate = getMaxDateCreated($conn);
	if(isset($maxdate)){
		$deadline = strtotime('+1 day', strtotime(date('Y-m-d 00:00:00', strtotime($maxdate))));
		$remaining = max(0, $deadline - time());
		$h = floor(($remaining % 86400) / 3600);
		$m = floor(($remaining % 3600) / 60);
		$s = $remaining % 60;
		$initial = "{$h}h {$m}m {$s}s";
		return "Next Reward in&nbsp;<span class='daily-reward-countdown' data-deadline='".$deadline."'>".$initial."</span>";
	}else{
		return "";
	}
}

function getRewardProgressBar($conn){
	$maxdate = getMaxDateCreated($conn);
	if(isset($maxdate)){
		$date = strtotime('+1 day', strtotime(date('Y-m-d 00:00:00', strtotime($maxdate))));
		$remaining = $date - time();
		$hours_remaining = floor(($remaining % 86400) / 3600);
		$minutes_remaining = floor(($remaining % 3600) / 60);
		$progress_bar = "";
		$progress_bar .= "<div class='w3-border-rewards'>";
		$percentage = 100-(((($hours_remaining/24)+($minutes_remaining/1440)))*100);
		$progress_bar .= "<div class='w3-grey-rewards' style='width:".$percentage."%'></div>";
		$progress_bar .= "</div>";
		return $progress_bar;
	}else{
		return "";
	}
}

function renderCrafting($conn, $page){
	?>
	<ul>
	<?php 
	$balances = array();
	$balances = getBalances($conn);
	if(!empty($balances)){
		$diamond = $balances["DIAMOND"];
		unset($balances["DIAMOND"]);
		$carbon = 0;
		// Double check to make sure CARBON exists before referencing it.
		if(isset($balances["CARBON"])){
			$carbon = $balances["CARBON"];
			unset($balances["CARBON"]);
		}
		$zero = false;
		foreach($balances AS $currency => $balance){
			if($balance == 0){
				$zero = true;
			}
		}
		$core_icons = '<div style="display:grid;grid-template-columns:repeat(3,1fr);gap:2px;width:36px;flex-shrink:0;">
			<img src="icons/star.png"   style="width:10px;height:10px;object-fit:contain;" title="STAR">
			<img src="icons/dread.png"  style="width:10px;height:10px;object-fit:contain;" title="DREAD">
			<img src="icons/hype.png"   style="width:10px;height:10px;object-fit:contain;" title="HYPE">
			<img src="icons/sinder.png" style="width:10px;height:10px;object-fit:contain;" title="SINDER">
			<img src="icons/cyber.png"  style="width:10px;height:10px;object-fit:contain;" title="CYBER">
			<img src="icons/crypt.png"  style="width:10px;height:10px;object-fit:contain;" title="CRYPT">
		</div>';
		if($zero){
			echo "<li class='role'>";
			echo "You do not have balances for all core currency listed above to craft.<br><br>Purchase NFTs from every core project in the Skulliance in order to craft DIAMOND.";
			echo "</li>";
		}else{
			?>
			<li class="role">
			<form onsubmit="return false;" id="craftingForm" action="<?php echo $page; ?>.php" method="post">
			  <strong>Convert Core Points to DIAMOND</strong><br><br>
			  <div style="display:flex; align-items:center; gap:8px; margin-bottom:8px;">
			    <?php echo $core_icons; ?>
			    <span id="balance-display" style="font-weight:bold;"><?php echo number_format(min($balances)); ?></span>
			    <span style="color:#888;">→</span>
			    <img class="icon" src="icons/diamond.png" style="flex-shrink:0;">
			    <span id="balance-diamond-display" style="font-weight:bold;color:#00c8a0;"><?php echo number_format(min($balances)); ?></span>
			  </div>
			  <div style="display:flex; align-items:center; gap:8px;">
			    <input type="range" name="balance" id="balance" min="1" max="<?php echo min($balances); ?>" step="1" value="<?php echo min($balances); ?>" style="flex:1;"
			      oninput="document.getElementById('balance-display').textContent=Number(this.value).toLocaleString();document.getElementById('balance-diamond-display').textContent=Number(this.value).toLocaleString();">
			    <button type="button" class="small-button" style="flex-shrink:0;" onclick="SK_CRAFT_OPEN('convert', document.getElementById('balance').value)">Convert</button>
			  </div>
			</form>
			</li>
			<?php
		}
		if($diamond > 0){
			?>
			<li class="role">
			<form onsubmit="return false;" id="diamondForm" action="<?php echo $page; ?>.php" method="post">
			  <br><strong>Shatter DIAMOND to Core Points</strong><br><br>
			  <div style="display:flex; align-items:center; gap:8px; margin-bottom:8px;">
			    <img class="icon" src="icons/diamond.png" style="flex-shrink:0;">
			    <span id="diamond-display" style="font-weight:bold;color:#00c8a0;"><?php echo number_format($diamond); ?></span>
			    <span style="color:#888;">→</span>
			    <span id="diamond-core-display" style="font-weight:bold;"><?php echo number_format($diamond); ?></span>
			    <?php echo $core_icons; ?>
			  </div>
			  <div style="display:flex; align-items:center; gap:8px;">
			    <input type="range" name="diamond" id="diamond" min="1" max="<?php echo $diamond; ?>" step="1" value="<?php echo $diamond; ?>" style="flex:1;"
			      oninput="document.getElementById('diamond-display').textContent=Number(this.value).toLocaleString();document.getElementById('diamond-core-display').textContent=Number(this.value).toLocaleString();">
			    <button type="button" class="small-button" style="flex-shrink:0;" onclick="SK_CRAFT_OPEN('shatter', document.getElementById('diamond').value)">Shatter</button>
			  </div>
			</form>
			</li>
			<?php
		}
		if($carbon >= 100){
			$carbon_max = floor($carbon/100)*100;
			?>
			<li class="role">
			<form onsubmit="return false;" id="carbonForm" action="<?php echo $page; ?>.php" method="post">
			  <br><strong>Burn CARBON to Form DIAMOND</strong><br><br>
			  <div style="display:flex; align-items:center; gap:8px; margin-bottom:8px;">
			    <img class="icon" src="icons/carbon.png" style="flex-shrink:0;">
			    <span id="carbon-display" style="font-weight:bold;"><?php echo number_format($carbon_max); ?></span>
			    <span style="color:#888;">→</span>
			    <img class="icon" src="icons/diamond.png" style="flex-shrink:0;">
			    <span id="burn-diamond-display" style="font-weight:bold;color:#00c8a0;"><?php echo number_format($carbon_max/100); ?></span>
			  </div>
			  <div style="display:flex; align-items:center; gap:8px;">
			    <input type="range" name="carbon" id="carbon" min="100" max="<?php echo $carbon_max; ?>" step="100" value="<?php echo $carbon_max; ?>" style="flex:1;"
			      oninput="document.getElementById('carbon-display').textContent=Number(this.value).toLocaleString();document.getElementById('burn-diamond-display').textContent=Number(this.value/100).toLocaleString();">
			    <button type="button" class="small-button" style="flex-shrink:0;" onclick="SK_CRAFT_OPEN('burn', document.getElementById('carbon').value)">Burn</button>
			  </div>
			</form>
			</li>
			<?php
		}else{
			echo '<li class="role">';
			echo "You need at least 100 CARBON to form DIAMOND.<br><br>Claim daily rewards, participate in missions, or delegate your core project NFTs to Diamond Skulls to earn CARBON.";
			echo '</li>';
		}
	}
	
	?>

	</ul>
	<?php
	/*
	 * THE REVEAL. Included at the end of the panel rather than from
	 * header.php, because it only exists where there is something to
	 * craft -- and because the three buttons above are the only things
	 * that call it.
	 */
	include __DIR__ . '/crafting-modal.php';
}

function renderItemSubmissionForm($creators, $page){
	global $conn;
	$projects = getProjects($conn);
	// Check if user has permissions to submit store items
	if(in_array($_SESSION['userData']['discord_id'], $creators)){
	?>
	<div class="nft offering">
	<h2>Item Submission</h2>
	<form id="itemForm" action="<?php echo $page; ?>.php" method="post" class="nft-data">
	  <table>
		<tr>
	  <td><label for="name">NFT Name:</label></td>
	  <td><input type="text" id="name" name="name"></td>
	    </tr>
		<tr>
	  <td><label for="image_url">Image URL:</label></td>
	  <td><input type="text" id="image_url" name="image_url"></td>
	    </tr>
	    <tr>
	  <td><label for="price">Price:</label></td>
	  <td><input type="number" id="price" name="price"></td>
	    </tr>
	    <tr>
	  <td><label for="quantity">Quantity:</label></td>
	  <td><input type="number" id="quantity" name="quantity"></td>
	    </tr>
	    <tr>
	  <td><label for="project_id">Project:</label></td>
	  <td><select id="project_id" name="project_id">
			<?php
	  		foreach($projects AS $id => $project){
				if($_SESSION['userData']['discord_id'] == $project["discord_id"]){
					echo '<option value="'.$id.'" selected>'.$project["name"].'</option>';
				}else{
					echo '<option value="'.$id.'">'.$project["name"].'</option>';
				}
			}
	  		?>
	  </select></td>
	  </tr>
	  <?php
	  if($_SESSION['userData']['discord_id'] == "772831523899965440"){
	  ?>
	  <tr>
		  <td><label for="override">Override:</label></td>
		  <td><input type="checkbox" id="override" name="override" value="1"></td>
	  </tr>
	  <?php } ?>
	  <tr>	
	  <td>&nbsp;</td>
	  <td><input type="submit" value="Submit" class="small-button"><!--<button class="small-button">Clear</button>--></td>
	    </tr>
	  </table>
	</form>
	</div>
	<?php
	}
}

$filterby = "";
if(!isset($_SESSION['userData']['filterby'])){
	$_SESSION['userData']['filterby'] = "core";
}
if(isset($_POST['filterby'])){
	$filterby = $_POST['filterby'];
	$_SESSION['userData']['filterby'] = $filterby;
}
if(isset($_GET['filterby'])){
	$filterby = $_GET['filterby'];
	$_SESSION['userData']['filterby'] = $filterby;
}
/* The Collections chain filter. Remembered like filterby so the page
   comes back the way it was left. 0 means every chain. */
$filterchain = isset($_SESSION['userData']['filterchain']) ? (int)$_SESSION['userData']['filterchain'] : 0;
if(isset($_POST['filterchain']) || isset($_GET['filterchain'])){
	$filterchain = (int)(isset($_POST['filterchain']) ? $_POST['filterchain'] : $_GET['filterchain']);
	if($filterchain < 0) $filterchain = 0;
	$_SESSION['userData']['filterchain'] = $filterchain;
}
if(isset($_POST['filterbystreak'])){
	$filterby = $_POST['filterbystreak'];
	$_SESSION['userData']['filterby'] = $filterby;
}
if(isset($_POST['filterbyswaps'])){
	$filterby = $_POST['filterbyswaps'];
	$_SESSION['userData']['filterby'] = $filterby;
}
if(isset($_POST['filterbybosses'])){
	$filterby = $_POST['filterbybosses'];
	$_SESSION['userData']['filterby'] = $filterby;
}

$filterbydiamond = "";
if(isset($_POST['filterbydiamond'])){
	$filterbydiamond = $_POST['filterbydiamond'];
	$_SESSION['userData']['diamond_skull_id'] = "";
}

$diamond_skull_id = "";
if(isset($_POST['diamond_skull_id'])){
	$diamond_skull_id = $_POST['diamond_skull_id'];
}

$projects = array();
$projects[1] = 1;
$projects[2] = 2;
$projects[3] = 3;
$projects[4] = 4;
$projects[5] = 4;
$projects[6] = 5;

$project_names = array();
$project_names[1] = "Galactico";
$project_names[2] = "Ohh Meed";
$project_names[3] = "H.Y.P.E.";
$project_names[4] = "Sinder Skullz";
$project_names[5] = "Kimosabe Art";
$project_names[6] = "Crypties";

$nft_id = "";
if(isset($_POST['nft_id']) && isset($_POST['delegate_nft'])){
	if($member == true){
		$nft_id = $_POST['nft_id'];
		$project_id = getNFTProjectID($conn, $nft_id);
		$availability = checkDiamondSkullProjectAvailability($conn, $_SESSION['userData']['diamond_skull_id'], $project_id, $projects);
		if($availability == true){
			// Check whether NFT id is a valid core project that can delegate to prevent hacking
		
			// Check whether NFT has already been delegated
			$delegated = checkNFTDelegationStatus($conn, $nft_id);
			if($delegated == false){
				addDiamondSkullNFT($conn, $_SESSION['userData']['diamond_skull_id'], $nft_id);
			}else{
				alert("Your NFT was not delegated. This NFT has already been delegated to a Diamond Skull.");
			}
		}else{
			alert("All ".$project_names[$project_id]." slots have been taken for this Diamond Skull.");
		}
	}else{
		alert("You must be a member of Skulliance in order to participate in Diamond Skull delegation and earn CARBON rewards. Join Skulliance Discord to verify your wallet and request membership. You will need to logout and login to the staking platform in order for your membership to be recognized.");
	}
}

if(isset($_POST['remove_nft_id'])){
	$nft_id = $_POST['remove_nft_id'];
	// Verify user owns delegated NFT before removing
	// Function here
	
	// Remove Diamond Skull NFT delegation
	removeDiamondSkullNFT($conn, $_SESSION['userData']['diamond_skull_id'], $nft_id);
}

/*
 * $selected added last and optional, so showcase.php and the rest are
 * untouched. Without it the control always reads "Project" even when the
 * page is filtered -- harmless when it was the only dropdown, misleading
 * the moment My NFTs puts a collection dropdown beside it showing a real
 * selection.
 */
function filterNFTs($page, $username="", $method='post', $selected=""){
	global $conn;
	$core_projects = getProjects($conn, "core");
	$partner_projects = getProjects($conn, "partner");
	$anchor = "";
	// "dashboard" kept alongside "my-nfts": the page was renamed but the old
	// identifier may still arrive from a cached form or an old link.
	if($page == "my-nfts" || $page == "dashboard" || $page == "showcase"){
		$anchor = "#holdings";
	}
	$username_hidden = "";
	if($username != "" && $method == 'get'){
		$username_hidden = '<input type="hidden" name="username" value="'.htmlspecialchars($username).'">';
	}
	echo'
	<div id="filter-nfts">
		<label for="filterNFTs"><strong>Filter By:</strong></label>
		<select onchange="javascript:filterNFTs(this.options[this.selectedIndex].value);" name="filterNFTs" id="filterNFTs">
			<option value="None">Project</option>
			<option value="None"'.(($selected === "" || $selected === "None") ? " selected" : "").'>All</option>
			<optgroup label="Core Projects">';
			foreach($core_projects AS $id => $project){
				$sel = ((string)$selected === (string)$id) ? ' selected' : '';
				echo '<option value="'.$id.'"'.$sel.'>'.$project["name"].'</option>';
			}
			echo '</optgroup><optgroup label="Partner Projects">';
			foreach($partner_projects AS $id => $project){
				$sel = ((string)$selected === (string)$id) ? ' selected' : '';
				echo '<option value="'.$id.'"'.$sel.'>'.$project["name"].'</option>';
			}
			echo '</optgroup>';
		echo '
		</select>
		<form id="filterNFTsForm" action="'.$page.'.php'.$anchor.'" method="'.$method.'">
		  '.$username_hidden.'
		  <input type="hidden" id="filterby" name="filterby" value="">
		  <input type="submit" value="Submit" style="display:none;">
		</form>
	</div>';
}

function filterCoreNFTs($page){
	global $conn;
	$core_projects = getProjects($conn, "core");
	$anchor = "#holdings";
	echo'
	<div id="filter-nfts">
		<label for="filterNFTs"><strong>Filter By:</strong></label>
		<select onchange="javascript:filterNFTs(this.options[this.selectedIndex].value);" name="filterNFTs" id="filterNFTs">
			<option value="None">Project</option>';
			foreach($core_projects AS $id => $project){
				if($id != 7){
					echo '<option value="'.$id.'">'.$project["name"].'</option>';
				}
			}
		echo '
		</select>
		<form id="filterNFTsForm" action="'.$page.'.php'.$anchor.'" method="post">
		  <input type="hidden" id="filterby" name="filterby" value="">
		  <input type="submit" value="Submit" style="display:none;">
		</form>
	</div>';
}

function filterDiamondSkulls($page){
	global $conn;
	$anchor = "#diamond-skulls";
	echo'
	<div id="filter-nfts">
		<label for="filterNFTs"><strong>Filter By:</strong></label>
		<select onchange="javascript:filterDiamondSkulls(this.options[this.selectedIndex].value);" name="filterNFTs" id="filterNFTs">
			<option value="MY">Diamond Skulls</option>
			<option value="MY">My Diamond Skulls</option>
			<option value="DELEGATED">My Delegated Diamond Skulls</option>
			<option value="OPEN">Open Slot Diamond Skulls</option>
			<option value="EMPTY">Empty Diamond Skulls</option>
			<option value="ALL DELEGATED">Delegated Diamond Skulls</option>
			<option value="ALL">All Diamond Skulls</option>';
		echo '
		</select>
		<form id="filterDiamondSkullsForm" action="'.$page.'.php'.$anchor.'" method="post">
		  <input type="hidden" id="filterbydiamond" name="filterbydiamond" value="">
		  <input type="submit" value="Submit" style="display:none;">
		</form>
	</div>';
}

function filterLeaderboard($page){
	global $conn, $filterby;
	$core_projects = getProjects($conn, "core");
	$partner_projects = getProjects($conn, "partner");
	$anchor = "";
	/*
	 * THE SAME SHAPE AS THE BOARD PICKER, and standing next to it.
	 *
	 * This used to render as #filter-nfts inside the results panel, with
	 * its own label style and a 190px/20px/8px-radius select from
	 * flexbox.css -- so the two dropdowns on the page looked like they came
	 * from different sites, and this one showed a blank box because nothing
	 * in it matches a board slug. It emits .lb-pick markup now, the same as
	 * renderLeaderboardPicker(), and leaderboards.php places both in the
	 * subhead row.
	 *
	 * NO LEADERBOARD HUB ENTRY. The "All Leaderboards" link sits in the same
	 * row and is a better affordance than an option buried in a project
	 * list.
	 *
	 * Called ONLY from leaderboards.php -- see the note in
	 * skullpaper/MAINTENANCE.md -- so this markup is not shared.
	 */
	$cur = (string)$filterby;
	$is_project = ($cur !== "" && ctype_digit($cur));
	echo '
	<label class="lb-pick" for="filterLeaderboard"><span>Projects:</span>
		<select onchange="javascript:filterLeaderboard(this.options[this.selectedIndex].value);" name="filterLeaderboard" id="filterLeaderboard">';
			/* A board is showing, so no project is current -- say so rather
			   than leaving an empty box, or worse, appearing to claim the
			   first project in the list. */
			if (!$is_project) echo '<option value="" selected>Choose&hellip;</option>';
			/* Board leaderboards deliberately are NOT listed here. They live
			   on the hub and in the Games picker beside this one; mixing ~31
			   board entries in with 36+ projects made this useless for both
			   jobs. Delegations (project 15) is intentionally absent too: it
			   has its own hub card, and ?filterby=15 still resolves through
			   the numeric project branch. */
			echo '<optgroup label="Projects"><option value="0"' . ($cur === "0" ? ' selected' : '') . '>All Projects</option></optgroup>';
			echo '<optgroup label="Core Projects">';
			foreach($core_projects AS $id => $project){
				echo '<option value="'.$id.'"' . ($cur === (string)$id ? ' selected' : '') . '>'.$project["name"].'</option>';
			}
			echo '</optgroup><optgroup label="Partner Projects">';
			foreach($partner_projects AS $id => $project){
				echo '<option value="'.$id.'"' . ($cur === (string)$id ? ' selected' : '') . '>'.$project["name"].'</option>';
			}
			echo '</optgroup>';
		echo '
		</select>
	</label>
	<form id="filterLeaderboardForm" action="'.$page.'.php'.$anchor.'" method="post">
	  <input type="hidden" id="filterby" name="filterby" value="">
	  <input type="submit" value="Submit" style="display:none;">
	</form>';
}

function filterPolicies($page){
	global $conn, $filterchain;
	$core_projects = getProjects($conn, "core");
	$partner_projects = getProjects($conn, "partner");
	$anchor = "";
	/*
	 * THE CHAIN FILTER IS ONLY OFFERED WHEN THERE IS A CHOICE. One chain
	 * means a dropdown whose every option returns the same rows, which
	 * reads as a broken control rather than as a simple platform.
	 */
	$chains = function_exists('getChainsWithCollections') ? getChainsWithCollections($conn) : array();
	$sel    = isset($filterchain) ? (int)$filterchain : 0;
	/* AT REST IT READS "Chain", NOT "All". The project select next to it
	   shows "Project" when nothing is picked -- its first option is the
	   label, and the control names the axis it filters. Marking "All"
	   selected instead put "Project" and "All" side by side, where the
	   second one does not say all of WHAT. So nothing is pre-selected at
	   0 and the first option stands as the label; once a chain is chosen
	   the control shows that chain, which is the same behaviour. */
	echo '
	<div id="filter-nfts">
		<label for="filterPolicies"><strong>Filter By:</strong></label>
		<select onchange="javascript:filterPolicies(this.options[this.selectedIndex].value);" name="filterNFTs" id="filterNFTs">
			<option value="0">Project</option>
			<option value="0">All</option>
			<optgroup label="Core Projects">';
			foreach($core_projects AS $id => $project){
				echo '<option value="'.$id.'">'.$project["name"].'</option>';
			}
			echo '</optgroup><optgroup label="Partner Projects">';
			foreach($partner_projects AS $id => $project){
				echo '<option value="'.$id.'">'.$project["name"].'</option>';
			}
			echo '</optgroup>';
		echo '
		</select>';
		if (count($chains) > 1) {
			/* Its OWN form, posting filterchain, so the two filters do not
			   clear each other: picking a chain keeps the project you were
			   looking at and the other way round. */
			echo '
		<select onchange="javascript:filterChain(this.options[this.selectedIndex].value);" name="filterChainSel" id="filterChainSel">
			<option value="0">Chain</option>
			<option value="0">All</option>';
			foreach($chains AS $cid => $chain){
				echo '<option value="'.(int)$cid.'"'.($sel === (int)$cid ? ' selected' : '').'>'
				   . htmlspecialchars($chain["name"]).'</option>';
			}
			echo '
		</select>
		<form id="filterChainForm" action="'.$page.'.php'.$anchor.'" method="post">
		  <input type="hidden" id="filterchain" name="filterchain" value="">
		  <input type="hidden" name="filterby" value="'.htmlspecialchars((string)(isset($GLOBALS["filterby"]) ? $GLOBALS["filterby"] : 0)).'">
		  <input type="submit" value="Submit" style="display:none;">
		</form>';
		}
		echo '
		<form id="filterPoliciesForm" action="'.$page.'.php'.$anchor.'" method="post">
		  <input type="hidden" id="filterby" name="filterby" value="">
		  <input type="hidden" name="filterchain" value="'.$sel.'">
		  <input type="submit" value="Submit" style="display:none;">
		</form>
	</div>';
}

function filterItems($page){
	global $conn;
	$core_projects = getProjects($conn, "core");
	$partner_projects = getProjects($conn, "partner");
	$anchor = "";
	echo '
	<div id="filter-nfts">
		<label for="filterItems"><strong>Filter By:</strong></label>
		<select onchange="javascript:filterItems(this.options[this.selectedIndex].value);" name="filterNFTs" id="filterNFTs">
			<option value="0">Project</option>
			<option value="0">All</option>
			<option value="exclusive">Exclusive</option>
			<optgroup label="Core Projects">';
			foreach($core_projects AS $id => $project){
				echo '<option value="'.$id.'">'.$project["name"].'</option>';
			}
			echo '</optgroup><optgroup label="Partner Projects">';
			foreach($partner_projects AS $id => $project){
				echo '<option value="'.$id.'">'.$project["name"].'</option>';
			}
			echo '</optgroup>';
		echo '
		</select>
		<form id="filterItemsForm" action="'.$page.'.php'.$anchor.'" method="post">
		  <input type="hidden" id="filterby" name="filterby" value="">
		  <input type="submit" value="Submit" style="display:none;">
		</form>
	</div>';
}

/* ------------------------------------------------------------------ *
 * SESSION COOKIE -- BUDGETED.
 *
 * This used to be json_encode($_SESSION) with no limit, and $_SESSION is not
 * small: userData carries roles, addresses and whatever a page has added, and
 * missions.php writes userData['mission']['nfts'] -- an array of every NFT
 * picked for a mission. Every game adds its own flash and run state on top.
 *
 * A cookie has hard ceilings that a session does not. Browsers reject one over
 * about 4KB outright, and the browser then keeps sending the LAST good one; if
 * it is accepted but the request header grows past Apache's
 * LimitRequestFieldSize (8190 by default) the server answers 400 before PHP
 * runs at all. That second case is unrecoverable from inside the app -- no
 * request succeeds, so nothing can shrink the cookie, and closing or
 * refreshing changes nothing because the browser resends it every time.
 * Reported as exactly that: unable to navigate anywhere after visiting
 * missions, with refreshes and restarts making no difference.
 *
 * So: never write one that can get there.
 * ------------------------------------------------------------------ */
$sc_budget = 3600;                       // well inside every limit
$sc        = (array)$_SESSION;

/* Tier 1 -- purely transient. None of this needs to survive a lost PHPSESSID:
   it is flash messages, per-run game state and the drop reveal queue, all of
   which are rebuilt or simply expire. */
foreach (array('dhcf_unseen','dhcf_unseen_at','cryptcrawl_flash','cryptconquest_flash',
               'merch_flash','gauntlet_flash','gauntlet_last_result',
               'cryptconquest_drawn','cryptcrawl_finalized_runs',
               'skullracer_finalized_tokens') as $sc_k) {
	unset($sc[$sc_k]);
}
/*
 * AND THE RECAP NUDGE'S ONCE-PER-SESSION FLAG, which is transient in
 * the strongest sense: it exists to stop one request redirecting
 * twice, and it has no meaning at all beyond the request that set it.
 *
 * WRITTEN HERE IT SURVIVED LOGGING OUT. $sc is the whole of
 * $_SESSION, so the flag went into the cookie and came back on every
 * subsequent request -- which permanently suppressed the nudge for
 * anybody it had fired for once, and made it look dead. Whether a
 * player has SEEN their recap is the wrapped_seen table's job; this
 * flag must never outlive the request.
 */
foreach (array_keys($sc) as $sc_k) {
	if (strncmp((string)$sc_k, 'wr_nudged_', 10) === 0) unset($sc[$sc_k]);
}
$sc_value = json_encode($sc);

/* Tier 2 -- heavy and rebuildable, shed only if still over budget. Ordered so
   the most disposable goes first; userData['mission'] is last because losing it
   mid-build costs a player their selections. */
if (strlen($sc_value) > $sc_budget) {
	foreach (array('cryptcrawl_guest_run','cryptconquest_guest_run') as $sc_k) unset($sc[$sc_k]);
	foreach (array('nfts','guilds','transaction','current_missions','mission') as $sc_k) {
		if (strlen($sc_value) <= $sc_budget) break;
		unset($sc['userData'][$sc_k]);
		$sc_value = json_encode($sc);
	}
}

/* Tier 3 -- give up on everything but the login itself. A session that can only
   prove who you are still works; one the browser refuses does not. */
if (strlen($sc_value) > $sc_budget) {
	error_log('SessionCookie over budget (' . strlen($sc_value) . 'B) for user '
		. (isset($_SESSION['userData']['user_id']) ? $_SESSION['userData']['user_id'] : '?')
		. ' -- falling back to identity only');
	$sc_ud = isset($_SESSION['userData']) ? (array)$_SESSION['userData'] : array();
	$sc_min = array('logged_in' => true, 'userData' => array());
	foreach (array('user_id','discord_id','username','name','avatar','roles','VIP') as $sc_k) {
		if (isset($sc_ud[$sc_k])) $sc_min['userData'][$sc_k] = $sc_ud[$sc_k];
	}
	$sc_value = json_encode($sc_min);
}

/*
 * NOT WHILE VIEWING AS SOMEBODY ELSE.
 *
 * This cookie carries an identity for six months and is what restores a
 * lapsed login. Written during an impersonation it would stamp the other
 * player's user id and Discord id into the ADMIN's browser -- so the next
 * restore from it signs the admin in as them, after the impersonation was
 * stopped, with nothing on screen to say so. The admin's own cookie is
 * left exactly as it was and still restores the admin.
 */
require_once __DIR__ . '/lib/impersonate-lib.php';
if (!imp_active()) {
	setcookie("SessionCookie", $sc_value, time()+(6*30*24*3600));
}

/*
 * THE YEARLY RECAP, ONCE, FOR SOMEBODY WHO HAS NOT SEEN IT.
 *
 * Here because this is the last thing that runs before a page starts
 * rendering and the only file every signed-in request passes through.
 * It is a hundred and five ajax endpoints as well, which is why
 * wrapped-nudge.php carries the guards rather than this line, and why
 * the library the recap itself needs is not pulled in here.
 */
if (!empty($_SESSION['logged_in']) && empty($_SESSION['wr_nudged_' . date('Y')])
    && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && isset($conn) && !headers_sent()) {
	require_once __DIR__ . '/wrapped-nudge.php';
	wrapped_nudge($conn);
}
?>