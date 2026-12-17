<?php
/*
 * NOTHING ON THIS PAGE MAY PRINT, AND ONE THING DID.
 *
 * This opened with print_r($payload) -- left over from building the
 * flow -- and $payload is the Discord token exchange, which for a
 * confidential client carries client_secret. Three lines above it,
 * display_errors was forced ON. So the credential was written into the
 * body of the OAuth callback on every single login.
 *
 * It was latent rather than live: the page ends in a header() redirect,
 * so any output at all would have broken that too, and login works --
 * which means output_buffering is on in php.ini and the body was being
 * discarded. That is not a defence. It is one dropdown in cPanel away
 * from printing a client secret to every player who signs in, and the
 * same flip breaks login in the same instant, so the symptom that would
 * alert anybody arrives at the same moment as the disclosure.
 *
 * The buffer is now this file's own rather than the server's, every
 * error goes to the log instead of the page, and the buffer is thrown
 * away before the redirect.
 */
ob_start();
include 'credentials/process_oauth_credentials.php';
ini_set('display_errors', 0);
ini_set('display_startup_errors', 0);
error_reporting(E_ALL);          /* still reported -- to error_log, not to the page */

$payload_string = http_build_query($payload);
$discord_token_url = "https://discordapp.com/api/oauth2/token";

$ch = curl_init();

curl_setopt($ch, CURLOPT_URL, $discord_token_url);
curl_setopt($ch, CURLOPT_POST, true);
curl_setopt($ch, CURLOPT_POSTFIELDS, $payload_string);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);

$result = curl_exec($ch);

if(!$result){
    /* LOGGED, NOT ECHOED. A curl error here lands mid-callback and
       would both break the redirect below and show a visitor the
       innards of the token exchange. */
    error_log('process-oauth: token exchange failed -- ' . curl_error($ch));
}

$result = json_decode($result,true);
$access_token = $result['access_token'];

$discord_users_url = "https://discordapp.com/api/users/@me";
$header = array("Authorization: Bearer $access_token", "Content-Type: application/x-www-form-urlencoded");

$ch = curl_init();
curl_setopt($ch, CURLOPT_HTTPHEADER, $header);
curl_setopt($ch, CURLOPT_URL, $discord_users_url);
curl_setopt($ch, CURLOPT_POST, false);
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);

curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);

$result = curl_exec($ch);

$result = json_decode($result, true);

/*
function addUserToGuild($discord_ID,$token,$guild_ID){
    $payload = [
        'access_token'=>$token,
    ];

    $discord_api_url = 'https://discordapp.com/api/guilds/'.$guild_ID.'/members/'.$discord_ID;

    $bot_token = "YOUR BOT TOKEN (SAME AS APPLICATION)";
    $header = array("Authorization: Bot $bot_token", "Content-Type: application/json");

    $ch = curl_init();
    //set the url, number of POST vars, POST data
    curl_setopt($ch, CURLOPT_HTTPHEADER,$header);
    curl_setopt($ch,CURLOPT_URL, $discord_api_url);
    curl_setopt($ch, CURLOPT_CUSTOMREQUEST, "PUT"); //must be put for this method..
    curl_setopt($ch,CURLOPT_POSTFIELDS, json_encode($payload)); //must be a json body
    curl_setopt($ch,CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);

    $result = curl_exec($ch);
    
    if(!$result){
        echo curl_error($ch);
    }else{
        return true;
    }
}

function getUsersGuilds($auth_token){
    //url scheme /users/@me/guilds
    $discord_api_url = "https://discordapp.com/api";
    $header = array("Authorization: Bearer $auth_token","Content-Type: application/x-www-form-urlencoded");
    $ch = curl_init();
    //set the url, number of POST vars, POST data
    curl_setopt($ch, CURLOPT_HTTPHEADER,$header);
    curl_setopt($ch,CURLOPT_URL, $discord_api_url.'/users/@me/guilds');
    curl_setopt($ch,CURLOPT_POST, false);
    //curl_setopt($ch,CURLOPT_POSTFIELDS, $fields_string);
    curl_setopt($ch,CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
    $result = curl_exec($ch);
    $result = json_decode($result,true);
    return $result;
}*/



/*
 * EVERY GUILD'S ROLES, AND WHETHER WE ACTUALLY GOT AN ANSWER.
 *
 * `$known` comes back false when ANY of these calls did not give a
 * definitive answer -- a rate limit, a 5xx, a timeout, a connection that
 * never opened. It matters because an empty roles array is what this
 * returns in THREE different situations that are not the same thing:
 *
 *   1. the member is in the guild and holds no roles yet (a brand new
 *      member who has not been through the front door),
 *   2. they are not in that guild at all (404), and
 *   3. we could not ask.
 *
 * The gate in skulliance.php used to treat all three as "not a member" and
 * send them to the Discord invite, so a Discord hiccup during a mint rush
 * bounced real members off the site with no explanation. The roles are the
 * same; what changes is that the caller can now tell case 3 apart.
 */
function getUsersGuildsRoles($discord_ID,$auth_token,$guild_IDs,&$known=null){
	$known = true;
	$final_result = array();
	$final_result["roles"] = array();
	foreach($guild_IDs AS $index => $guild_ID){
	    //url scheme /users/@me/guilds
	    $discord_api_url = "https://discordapp.com/api/users/@me/guilds/".$guild_ID."/member";
	    $header = array("Authorization: Bearer $auth_token","Content-Type: application/x-www-form-urlencoded");
	    $ch = curl_init();
	    //set the url, number of POST vars, POST data

	    curl_setopt($ch, CURLOPT_HTTPHEADER,$header);
	    curl_setopt($ch,CURLOPT_URL, $discord_api_url); // /guilds.$guild_ID.'/members/'.$discord_ID
	    curl_setopt($ch,CURLOPT_POST, false);
	    //curl_setopt($ch,CURLOPT_POSTFIELDS, $fields_string);
	    curl_setopt($ch,CURLOPT_RETURNTRANSFER, true);
	    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
	    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
	    /* Bounded, because this runs inline on the login redirect: without a
	       timeout a Discord stall holds the whole sign-in open until PHP's
	       own limit, and four guilds are asked one after another. */
	    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
	    curl_setopt($ch, CURLOPT_TIMEOUT, 10);
	    $result = curl_exec($ch);
	    $code   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
	    curl_close($ch);

		/* 200 is an answer and so is 404 -- "not in this guild" is a fact,
		   and three of the four guilds below are 404 for most members.
		   ANYTHING ELSE means we did not find out: 429 (rate limited, which
		   is exactly what a mint rush produces), a 5xx, or 0 for a request
		   that never completed. */
		if ($result === false || ($code !== 200 && $code !== 404)) $known = false;

		$result = json_decode($result,true);
		if(isset($result['roles'])){
	    	$final_result['roles'] = array_merge($result['roles'], $final_result['roles']);
		}
	}
    return $final_result['roles'];
}

// Get single guild role
function getUsersGuildRoles($discord_ID,$auth_token,$guild_ID){
    //url scheme /users/@me/guilds
    $discord_api_url = "https://discordapp.com/api/users/@me/guilds/".$guild_ID."/member";
    $header = array("Authorization: Bearer $auth_token","Content-Type: application/x-www-form-urlencoded");
    $ch = curl_init();
    //set the url, number of POST vars, POST data

    curl_setopt($ch, CURLOPT_HTTPHEADER,$header);
    curl_setopt($ch,CURLOPT_URL, $discord_api_url); // /guilds.$guild_ID.'/members/'.$discord_ID
    curl_setopt($ch,CURLOPT_POST, false);
    //curl_setopt($ch,CURLOPT_POSTFIELDS, $fields_string);
    curl_setopt($ch,CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 0);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, 0);
    $result = curl_exec($ch);

    $result = json_decode($result,true);
    return $result['roles'];
}

// Change session timeout value to 1 month = ~2678400 seconds
ini_set('session.gc_maxlifetime', 2678400);

// Each client should remember their session id for EXACTLY 1 month
session_set_cookie_params(2678400);

session_start();

// db.php is included here (after session_start(), not before) so its own
// conditional session_start() -- triggered by isset($_COOKIE[...]) -- can
// never fire ahead of the gc_maxlifetime/cookie_params calls above and
// undo their effect for this exact login.
include_once 'db.php';

$guild_ID = '944002913443938306';
//$addUserToGuild = addUserToGuild($result['id'],$access_token,$guild_ID);

// Skulliance, Ritual Guild (still integrated -- role assignment for its own
// holders, per the user), Ohh Meed (Drop Ship's original guild), Oculus
// Lounge (a Drop Ship reskin, project_id 4 -- see dropship/db.php's
// evaluateText()).
$guild_IDs = array('944002913443938306', '1235869893664964608', '925610311183130644', '966397496978964500');

$_SESSION['logged_in'] = true;
$_SESSION['userData'] = [
    'name'=>$result['username'],
    'discord_id'=>$result['id'],
    'avatar'=>$result['avatar'],
	// Get single guild role
    //'roles'=>getUsersGuildRoles($result['id'],$access_token,$guild_ID)
	// Get multiple guild roles
	'roles'=>getUsersGuildsRoles($result['id'],$access_token,$guild_IDs,$roles_known),
	/* Whether that list can be TRUSTED to be complete. The gate refuses to
	   turn anybody away on a list it could not read -- see skulliance.php. */
	'roles_known'=>$roles_known
/*	'guilds'=>getUsersGuilds($access_token)*/
];

// The actual root cause of "logged in but treated as a guest" on any page
// that doesn't happen to go through skulliance.php first (Crypt Crawl,
// deliberately, since it's guest-playable): $_SESSION['userData']['user_id']
// was never set here at all. Every other gated page backfills it via
// skulliance.php's own checkUser($conn) call, which normally runs before
// the visitor can reach anything -- but a page like cryptcrawl.php reads
// $_SESSION['userData']['user_id'] directly and has no reason to ever call
// checkUser() itself. A fresh login therefore had a fully valid, correctly
// logged-in session (logged_in => true, real discord_id/name/avatar/roles)
// that nonetheless read as user_id 0 -- guest -- for the very first page
// visited after logging in, until some other page happened to backfill it.
// Confirmed directly from a live session dump: userData had no user_id key
// at all immediately after login. Calling checkUser() here means user_id
// is present from the first request onward, same as every other page.
checkUser($conn);

// Land on the Launchpad, not profile.php. A profile page is what you look at
// when you already know your way around; the first thing after login should
// be what the platform actually offers.
/* Anything that leaked into the buffer goes in the bin, so the redirect
   cannot be defeated by a stray notice from anywhere in this file or
   the ones it includes. */
while (ob_get_level() > 0) ob_end_clean();
/*
 * A PAGE MAY ASK TO BE RETURNED TO, from a FIXED LIST and nothing else.
 * join.php sends people through this login and needs them back, because
 * being dropped on the Launchpad mid-way through the rules quiz is the
 * same lost-at-the-door problem that page exists to fix.
 *
 * A whitelist, not a sanitised string: this value decides where a freshly
 * authenticated session lands, so an open redirect here would be worth
 * something to somebody. The session key is consumed either way, so a
 * stale one cannot redirect a later, unrelated login.
 */
$po_after = (string) ($_SESSION['skl_after_login'] ?? '');
unset($_SESSION['skl_after_login']);
$po_allowed = array('join.php');
header('location: ' . (in_array($po_after, $po_allowed, true) ? $po_after : 'launchpad.php'));
exit();
