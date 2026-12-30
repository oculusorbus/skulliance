<?PHP
include_once __DIR__ . '/credentials/webhooks_credentials.php';
/* The Activity feed is written from inside discordmsg() -- see activity-lib.php
   for why it is a log rather than a query across the feature tables. Nothing
   here depends on it: if the include is missing, function_exists() below is
   false and every announce posts exactly as it always has. */
@include_once __DIR__ . '/activity-lib.php';
//
//-- https://gist.github.com/Mo45/cb0813cb8a6ebcd6524f6a36d4f8862c
//
    // $content, if passed, is a SEPARATE top-level message field from
    // $description -- required because Discord only delivers an actual
    // notification/ping for <@id> mentions placed in a webhook message's
    // content field. A mention written inside the embed (title/description/
    // fields) still renders as a clickable highlighted name, but never
    // notifies that user -- verified against Discord's own webhook
    // behavior, not an assumption. Leave $content empty (the default) for
    // every existing call site that doesn't need to actually ping anyone;
    // this is purely additive.
    /*
     * IF THE IMAGE IS OURS, SEND THE BYTES -- DO NOT ASK DISCORD TO FETCH IT.
     *
     * Embeds have been showing broken images intermittently for a long time,
     * across Fighters, trait drops and raids. The origin is not the problem,
     * and that was measured rather than assumed: skulliance.io answers
     * Discordbot in 0.27s, serves 60 requests at 12 concurrency without a
     * stumble, does not discriminate by user agent, has no WAF in front and
     * prunes nothing. The file behind one failed Fighter embed is a valid
     * 224,773-byte PNG that opens fine in a browser.
     *
     * What the three cases share is the only thing left: Discord's proxy has
     * to reach this server at post time, and a miss is cached against the
     * URL. Raids settle it -- those use realm theme art that has existed for
     * months, so nothing about when a file was written explains them.
     *
     * So the dependency goes. Any image URL on our own domain is resolved to
     * its file and uploaded with the post as a multipart attachment, which
     * the embed then references as attachment://<name>. Discord never comes
     * back to us: the image either posts or the post fails, and there is no
     * window to lose. Anything not ours, or too big, or missing, falls back
     * to the URL exactly as before.
     */
    function skl_local_image_path($url) {
        if (!is_string($url) || $url === '') return '';
        $root = realpath(__DIR__);
        if ($root === false) return '';
        foreach (array('https://skulliance.io/staking/',
                       'https://www.skulliance.io/staking/') as $prefix) {
            if (strpos($url, $prefix) !== 0) continue;
            $rel = parse_url(substr($url, strlen($prefix)), PHP_URL_PATH);
            if ($rel === null || $rel === false || $rel === '') return '';
            $abs = realpath($root . '/' . rawurldecode($rel));
            /* realpath + prefix check: a ../ in the URL cannot walk out. */
            if ($abs === false || strpos($abs, $root . DIRECTORY_SEPARATOR) !== 0) return '';
            if (!is_file($abs)) return '';
            /*
             * AN IMAGE, NOT WHATEVER FILE THAT PATH LANDS ON.
             *
             * parse_url() drops the query string, so a dynamic image URL like
             * dhc-card.php?serial=527 resolved to dhc-card.php ON DISK -- and
             * this handed Discord the PHP SOURCE as an attachment. The embed
             * then showed no picture at all, which is how it was found: an
             * approval post with the bot avatar where the Fighter should be.
             *
             * The failure mode worth naming is the other one. This function
             * turns a URL into "a file we will upload", and without an
             * extension check the only thing standing between a mistyped
             * caller and posting a source file to a channel is luck. The
             * fallback is harmless: an empty return means Discord fetches the
             * URL itself, which is what a script-generated image wants anyway.
             */
            $ext = strtolower((string) pathinfo($abs, PATHINFO_EXTENSION));
            if (!in_array($ext, array('png', 'jpg', 'jpeg', 'gif', 'webp'), true)) return '';
            $size = filesize($abs);
            /* Discord refuses oversized uploads; 7MB leaves room under the
               8MB floor. Nothing we post is close, but a fallback beats a
               rejected post. */
            if ($size < 1 || $size > 7340032) return '';
            return $abs;
        }
        return '';
    }

    /*
     * DISCORD'S EMBED LIMITS ARE HARD LIMITS. Over any of them and the whole
     * POST is rejected 400 and NOTHING is posted -- not a truncated embed, not
     * a plain-text fallback, nothing.
     *
     * This is not theoretical. The monthly leaderboard posts list up to 45
     * ranked players at ~107 characters each: 4,815 characters against a 4,096
     * limit, overflowing from the 39th entry. A board quietly stops announcing
     * itself the month it grows past 38 players, and because the response was
     * discarded (see below) there was no way to tell that from "the cron did
     * not run" -- which is exactly how this was reported.
     *
     * Cuts on a line boundary where there is one in reach, so a rank list ends
     * after a whole entry rather than halfway through someone's name.
     */
    function skl_embed_trim($text, $limit) {
        if (!is_string($text) || $text === '' || mb_strlen($text) <= $limit) return $text;
        $note = "\r\n… truncated";
        $keep = $limit - mb_strlen($note);
        if ($keep < 1) return mb_substr($text, 0, $limit);
        $cut  = mb_substr($text, 0, $keep);
        $nl   = mb_strrpos($cut, "\n");
        /* Only snap back to a newline if one is reasonably near the end --
           otherwise a single enormous paragraph would lose most of itself. */
        if ($nl !== false && $nl > $keep * 0.6) $cut = mb_substr($cut, 0, $nl);
        return rtrim($cut) . $note;
    }

    /* Discord's documented per-field caps, and the 6000 ceiling on the sum of
       them all -- which is why description is trimmed twice: once to its own
       limit, and again if title + footer leave it less room than that. */
    define('SKL_EMBED_TITLE_MAX', 256);
    define('SKL_EMBED_DESC_MAX', 4096);
    define('SKL_EMBED_FOOTER_MAX', 2048);
    define('SKL_EMBED_TOTAL_MAX', 6000);

    /*
     * THE REAL SENDER IS skl_discordmsg(). discordmsg() below is a thin alias
     * onto it, and the split exists for exactly one reason.
     *
     * Drop Ship (dropship/) is a separate app on this box with its OWN
     * discordmsg($title, $description, $imageurl, $project_id, $url) -- five
     * parameters, with a project id where this one takes a link. It is the
     * ONLY name that collides between the two apps (checked across
     * webhooks.php, activity-lib.php, avatar-lib.php and
     * dhcfighters-notify.php against every file in dropship/).
     *
     * So a Drop Ship request that needs to post HERE -- a DHC Fighter trait
     * dropping out of a Drop Ship run -- cannot simply include this file:
     * dashboard.php loads db.php, then dropship.php (where the score is
     * written, so where the drop happens), then its own webhooks.php, and
     * declaring discordmsg() here first makes that last include a fatal
     * "cannot redeclare". Guarding BOTH declarations with function_exists
     * would be worse: Drop Ship's own calls would silently land on this
     * function and post a project id into the title-link slot.
     *
     * Defining SKL_WEBHOOKS_NO_ALIAS before including this file skips the
     * alias, so a foreign app gets the sender under a name that cannot clash
     * and keeps its own discordmsg(). Every one of the 150-odd callers in
     * this app is unaffected: the alias is defined exactly as before.
     */
    /*
     * ===== DISCORD POSTS DO NOT HAPPEN ON THE PLAYER'S TIME ================
     *
     * Every post from here is a blocking curl: CURLOPT_TIMEOUT 8 on an
     * embed, 20 on an upload. That sat inside the request that triggered
     * it, so the player waited on Discord before the game loop, the modal
     * or the animation could continue -- in the Arena the pause itself
     * leaked that something notable had just happened, which is a tell in
     * a game where the next move matters.
     *
     * 173 call sites across 55 files, and not one of them uses the return
     * value, so the fix belongs here rather than at any of them: queue the
     * job, answer the browser, post afterwards.
     *
     * THIS WAS BELIEVED IMPOSSIBLE ON THIS SERVER and the belief is
     * recorded in skullpaper/MAINTENANCE.md: three production failures at
     * deferring work past the response. What was tried, though, was
     * fastcgi_finish_request(), which does not exist on this SAPI and was
     * therefore a silent no-op, and X-Accel-Buffering, an nginx header
     * that means nothing to LiteSpeed. litespeed_finish_request() -- the
     * one call that applies -- was never among them. Measured in
     * production via admin-defer.php: reply in 91ms, the server still
     * working three seconds later. It works.
     */

    /** Jobs waiting for the response to go out. */
    $GLOBALS['skl_discord_queue'] = array();

    /**
     * Should this post wait for the response, or go out now?
     *
     * Pure, and separate from dispatch, so the decision can be executed
     * rather than read: a harness can put every combination through it
     * without a webhook, a browser or a Discord account.
     *
     * SYNCHRONOUS IN THREE CASES, each for its own reason. On CLI there is
     * no browser to release and a cron that exits immediately would post
     * nothing. Inside the flush itself, because alertAdmin() calls back in
     * here and a job appended mid-drain could be left in the queue. And
     * under SKL_DISCORD_SYNC, which is how a harness asserts a post was
     * actually made rather than parked.
     */
    function skl_discord_defers($sapi, $sync, $flushing) {
        if ($sapi === 'cli') return false;
        if ($sync) return false;
        if ($flushing) return false;
        return true;
    }

    function skl_discord_dispatch($job) {
        if (!skl_discord_defers(PHP_SAPI,
                defined('SKL_DISCORD_SYNC') && SKL_DISCORD_SYNC,
                !empty($GLOBALS['skl_discord_flushing']))) {
            skl_discord_send($job);
            return;
        }
        if (empty($GLOBALS['skl_discord_queue'])) {
            register_shutdown_function('skl_discord_flush');
        }
        $GLOBALS['skl_discord_queue'][] = $job;
    }

    /**
     * Let go of the browser. Idempotent; safe to call when nothing queued.
     *
     * ORDER MATTERS. The session is closed BEFORE the release and before
     * any posting, or the player's next request queues behind this one on
     * the session lock and the stall has only moved somewhere harder to
     * see. ignore_user_abort because the connection the remaining work
     * would otherwise depend on is the one being closed.
     */
    function skl_discord_release() {
        if (!empty($GLOBALS['skl_discord_released'])) return;
        $GLOBALS['skl_discord_released'] = true;
        if (PHP_SAPI === 'cli') return;
        ignore_user_abort(true);
        if (session_status() === PHP_SESSION_ACTIVE) @session_write_close();
        if (function_exists('litespeed_finish_request'))   { litespeed_finish_request(); return; }
        if (function_exists('fastcgi_finish_request'))     { fastcgi_finish_request(); return; }
        /* Nothing native: flush what there is and keep working. The player
           is no better off, but no worse, and the posts still go out. */
        while (ob_get_level() > 0) { @ob_end_flush(); }
        @flush();
    }

    /**
     * Drain the queue after the response has gone.
     *
     * Runs as a shutdown function, so PHP has finished the script and the
     * body is complete before a single byte is posted anywhere.
     */
    function skl_discord_flush() {
        if (empty($GLOBALS['skl_discord_queue'])) return;
        skl_discord_release();
        @set_time_limit(120);
        $GLOBALS['skl_discord_flushing'] = true;
        /* Drained by index rather than foreach: alertAdmin() posts from
           inside a failing send, and the sync branch above handles that --
           but a job appended here must still be seen. */
        while ($GLOBALS['skl_discord_queue']) {
            $job = array_shift($GLOBALS['skl_discord_queue']);
            try { skl_discord_send($job); }
            catch (Throwable $e) { error_log('discordmsg: queued post threw -- ' . $e->getMessage()); }
        }
        $GLOBALS['skl_discord_flushing'] = false;
    }

    /** The post itself. Everything below here used to run inline. */
    function skl_discord_send($J) {
        static $skl_alerting = false;
        $ch = curl_init( $J['webhook'] );
        if ($J['attachok']) {
            /* Multipart: the embed JSON goes in payload_json and the
               image rides along as files[0]. NO Content-type header --
               curl has to set its own multipart boundary, and forcing
               application/json here makes Discord reject the whole
               post. The timeout is longer because this one carries a
               couple of hundred KB rather than a line of JSON. */
            curl_setopt( $ch, CURLOPT_POST, 1);
            curl_setopt( $ch, CURLOPT_POSTFIELDS, array(
                'payload_json' => $J['msg'],
                'files[0]'     => new CURLFile($J['attachfile'], 'image/png', basename($J['attachfile'])),
            ));
            curl_setopt( $ch, CURLOPT_TIMEOUT, 20);
        } else {
            curl_setopt( $ch, CURLOPT_HTTPHEADER, array('Content-type: application/json'));
            curl_setopt( $ch, CURLOPT_POST, 1);
            curl_setopt( $ch, CURLOPT_POSTFIELDS, $J['msg']);
            curl_setopt( $ch, CURLOPT_TIMEOUT, 8);
        }
        curl_setopt( $ch, CURLOPT_FOLLOWLOCATION, 1);
        curl_setopt( $ch, CURLOPT_HEADER, 0);
        curl_setopt( $ch, CURLOPT_RETURNTRANSFER, 1);
        $response = curl_exec( $ch );
        /*
         * THE RESPONSE USED TO BE READ INTO A VARIABLE AND THROWN AWAY.
         * Every way a Discord post can fail -- a rotated webhook (401), a
         * deleted one (404), an embed over a limit (400), rate limiting
         * (429) -- looked exactly like success from in here, and the cron
         * runner swallows stdout anyway. The reported symptom was "the
         * monthly script didn't run"; it had run, and paid out, and only
         * the announcements were missing. Nothing on the platform could
         * have told anyone that.
         *
         * Discord answers a webhook POST with 204 No Content on success.
         */
        $status = (int) curl_getinfo( $ch, CURLINFO_RESPONSE_CODE );
        $cerr   = curl_error( $ch );
        /* NO curl_close(). It has had no effect since PHP 8.0 -- the
           handle is an object freed when it falls out of scope -- and it
           is DEPRECATED from 8.5, which this machine already runs.
           display_errors is ON here, so on a newer build the notice
           prints wherever discordmsg() was called from: into a page, into
           an AJAX endpoint's JSON, or into an image. Same removal, same
           reasoning, as dhc-card.php and dhcfighters-notify.php. */

        /*
         * MIRROR TO THE ACTIVITY FEED -- only what Discord actually took.
         *
         * Deliberately inside the 2xx branch's sibling check rather than
         * up beside the json_encode(): a post that was rejected (401 from
         * a rotated webhook, 400 from an over-length embed, 429) reached
         * nobody, and a feed whose premise is "this was announced" must
         * not carry it. An unconfigured webhook never gets here at all --
         * the enclosing `if ($J['webhook'] != "")` already skipped it.
         *
         * NOT alertAdmin()'s posts. Those are operational failure reports
         * with an @ping down the default webhook -- a dead cron, a
         * database error, a rejected embed. They are not player activity
         * and they would put internal failure detail on a page every
         * member can read. $skl_alerting covers the alert raised from the
         * failure branch below (statics are shared across calls to the
         * same function, so it is still true inside the nested call);
         * $GLOBALS['skl_ops_alert'] covers alertAdmin() called directly
         * from anywhere else on the platform.
         *
         * Best-effort, like everything else in this function: by the time
         * we are here the announced thing has already happened and been
         * paid for, so a logging problem must not reach the response.
         */
        /*
         * NO activity_log() HERE ANY MORE. It ran on a 2xx from this
         * function, which is a shutdown handler -- by which point the page
         * has usually called $conn->close() and the INSERT throws into
         * activity_log()'s own catch. The row is written at queue time
         * now, in skl_discordmsg(), where the connection is still open.
         * Writing it in both places would double every row.
         */

        if ($status < 200 || $status >= 300) {
            $where = ($J['channel'] !== "" ? $J['channel'] : "default");
            $why   = $cerr !== "" ? $cerr : substr((string)$response, 0, 400);
            error_log("discordmsg: $where webhook returned $status for \"{$J['title']}\" -- $why");
            /*
             * Signature is the channel + status, NOT the message: a board
             * that posts 12 results would otherwise raise 12 alerts, and
             * a NEW kind of failure still gets through immediately
             * because its signature differs.
             */
            if (!$skl_alerting && function_exists('alertAdmin')) {
                $skl_alerting = true;
                alertAdmin(
                    "Discord post rejected ($status)",
                    "**Channel:** " . $where . "\n**Post:** " . $J['title'] . "\n**Response:** " . $why,
                    "discordmsg-" . $where . "-" . $status
                );
                $skl_alerting = false;
            }
        }
    }

    function skl_discordmsg($title, $description, $imageurl, $url="", $channel="", $thumbnail="", $color="000000", $author=null, $footer=null, $content="", $actor_id=null, $actor_id2=0, $weight=1) {
        /*
         * $actor_id / $actor_id2 exist ONLY for the Activity feed -- neither
         * touches the Discord payload. Both are optional and additive, so
         * every one of the 100+ existing call sites is unchanged.
         *
         * $actor_id null (the default) means "work it out from the session",
         * which is right for almost every announce: a player runs a mission,
         * wins a battle, buys from the store, and the announce fires inside
         * that player's own request. Pass it explicitly when the announce is
         * about someone other than whoever owns the request.
         *
         * $actor_id2 is the other player in a two-sided announce and can
         * never be inferred -- see dhca_announce(), which holds both the
         * attacker and the defender and passes both, so an Arena result
         * appears in the defender's feed too.
         *
         * $weight is HOW MANY ACTIONS THIS ONE POST STANDS FOR, and it is
         * 1 for almost everything. The exceptions are the mission batch
         * buttons: "Start All Free" launches every ready mission and posts
         * a single embed -- 41 of them in the case that prompted this --
         * and a digest counting posts told that player they had done one
         * thing. Known here, where the embed is built; never parsed back
         * out of the sentence.
         */
        /*
         * RE-ENTRY GUARD. alertAdmin() reports a failure by calling THIS
         * function, so a post that fails because the default webhook is dead
         * would raise an alert down the same dead webhook, which fails, which
         * alerts... Static, so the flag survives for the whole request.
         */
        static $skl_alerting = false;

		if($url == ""){
			$url = "https://skulliance.io/staking";
		}
		if($channel == "general"){
			$webhook = getGeneralWebhook();
		}else if($channel == "member"){
			$webhook = getMemberWebhook();
		}else if($channel == "elite"){
			$webhook = getEliteWebhook();
		}else if($channel == "innercircle"){
			$webhook = getInnerCircleWebhook();
		}else if($channel == "realms"){
			$webhook = getRealmsWebhook();
		}else if($channel == "raids"){
			$webhook = getRaidsWebhook();
		}else if($channel == "dailyrewards"){
			$webhook = getDailyRewardsWebhook();
		}else if($channel == "missions"){
			$webhook = getMissionsWebhook();
		}else if($channel == "skullswap"){
			$webhook = getSkullSwapWebhook();
		}else if($channel == "monstrocity"){
			$webhook = getMonstrocityWebhook();
		}else if($channel == "bossbattles"){
			$webhook = getBossBattlesWebhook();
		}else if($channel == "store"){
			$webhook = getStoreWebhook();
		}else if($channel == "auctions"){
			$webhook = getAuctionsWebhook();
		}else if($channel == "raffles"){
			$webhook = getRafflesWebhook();
		}else if($channel == "delegations"){
			$webhook = getDelegationsWebhook();
		}else if($channel == "gauntlet"){
			$webhook = getGauntletsWebhook();
		}else if($channel == "cryptcrawl"){
			$webhook = getCryptCrawlWebhook();
		}else if($channel == "cryptconquest"){
			// function_exists guard (unlike every other channel case here) --
			// this is a brand-new channel with no credential added to
			// credentials/webhooks_credentials.php yet. Every other case
			// assumes its getXWebhook() function already exists because it
			// always has by the time that channel went live; this one
			// hasn't, and a plain undefined-function call would fatal the
			// whole request (game action, leaderboard reward run, etc.) that
			// tried to post here, not just silently skip the Discord post.
			// Safe to remove this guard once getCryptConquestWebhook() is
			// actually added.
			$webhook = function_exists('getCryptConquestWebhook') ? getCryptConquestWebhook() : "";
		}else if($channel == "testimonials"){
			// The testimonial archive, posted only when an owner approves
			// one on admin-testimonials.php -- never on submit, because a
			// webhook post cannot be unposted and the point of the channel
			// is that a newcomer can read it.
			// Same function_exists guard as its neighbours: until the
			// credential is added this skips the post rather than fataling
			// the approval that triggered it.
			// Expected in credentials/webhooks_credentials.php as:
			//   function getTestimonialsWebhook(){ return "https://discord.com/api/webhooks/..."; }
			$webhook = function_exists('getTestimonialsWebhook') ? getTestimonialsWebhook() : "";
		}else if($channel == "infiltrations"){
			// Infiltration: one post per verified infiltration, doing two jobs.
			// Members see who is infiltrating and what rung they are on; the
			// owner reads the same channel as his worklist and reacts with an
			// emoji to whatever he has answered, which is why nothing on our
			// side tracks that.
			//
			// THE EMBED URL IS THE MEMBER'S COMMENT, not the target post --
			// an author reply is weighted 75 by X's ranker against a plain
			// reply's 13.5, so making that one tap is the highest-value thing
			// in the feature.
			//
			// Same function_exists guard as its neighbours: until the
			// credential is added this skips the post rather than fataling
			// the infiltration that triggered it, which is already paid by
			// the time this runs.
			// Expected in credentials/webhooks_credentials.php as:
			//   function getInfiltrationsWebhook(){ return "https://discord.com/api/webhooks/..."; }
			$webhook = function_exists('getInfiltrationsWebhook') ? getInfiltrationsWebhook() : "";
		}else if($channel == "obscura"){
			// Same guard as the two below: if the credential has not been added
			// yet -- or was added under a different name -- this skips the post
			// instead of fataling the guess that triggered it. A player losing a
			// run must not see an error because a webhook is misnamed.
			// Expected in credentials/webhooks_credentials.php as:
			//   function getObscuraWebhook(){ return "https://discord.com/api/webhooks/..."; }
			$webhook = function_exists('getObscuraWebhook') ? getObscuraWebhook() : "";
		}else if($channel == "mints"){
			// Same guard as its neighbours. A player asking to mint must never
			// see an error because the webhook is not wired up yet -- the
			// request is already recorded by the time this runs, and the
			// announcement is the convenience, not the act.
			//
			// Expected in credentials/webhooks_credentials.php as:
			//   function getMintsWebhook(){ return "https://discord.com/api/webhooks/..."; }
			$webhook = function_exists('getMintsWebhook') ? getMintsWebhook() : "";
		}else if($channel == "guardians"){
			// Same guard as the neighbours: the credential is being added
			// separately, and a player losing an hour-long siege must not see
			// an error because the webhook is not wired up yet.
			// Expected in credentials/webhooks_credentials.php as:
			//   function getGuardiansWebhook(){ return "https://discord.com/api/webhooks/..."; }
			$webhook = function_exists('getGuardiansWebhook') ? getGuardiansWebhook() : "";
		}else if($channel == "dhcfighters"){
			// Same guard as its neighbours. A player earning a trait must
			// never see an error because the webhook is not wired up yet --
			// the drop is already in the ledger by the time this runs.
			//
			// ONE NAME, like every neighbour. A Skulliance-prefixed alias was
			// supported here briefly, because prefixing is a reasonable
			// defence against the two apps' credentials files colliding in
			// one PHP namespace -- that is how "Cannot redeclare
			// getWebhook()" once took down the play page. It is not needed:
			// the collision was specifically getWebhook(), and it is solved
			// at the source by dropshipGetWebhook() in Drop Ship's own
			// credentials. A second accepted spelling with nothing behind it
			// is just a second thing to keep right.
			//
			// Expected in credentials/webhooks_credentials.php as:
			//   function getDHCFightersWebhook(){ return "https://discord.com/api/webhooks/..."; }
			$webhook = function_exists('getDHCFightersWebhook') ? getDHCFightersWebhook() : "";
		}else if($channel == "dhcarena"){
			// Arena battle results. Same guard as its neighbours, and it earns
			// it twice over: this fires from inside dhca_finish(), AFTER the
			// bench is written, the record is stored and the trait is in the
			// ledger. A fatal here would take down the request carrying the
			// player's own result back to them, for a battle that has already
			// been paid for. dhca_announce() also wraps the call in try/catch
			// for the same reason.
			//   function getDHCArenaWebhook(){ return "https://discord.com/api/webhooks/..."; }
			$webhook = function_exists('getDHCArenaWebhook') ? getDHCArenaWebhook() : "";
		}else if($channel == "dhcbosses"){
			// DHC Bosses, the daily shared-health crew. The credential does
			// not exist yet and that is the intended state: an unresolved
			// webhook is "" and the send below is guarded by
			// `if($webhook != "")`, so the feature simply posts nothing
			// until the line is added.
			//
			// WITHOUT THIS CASE IT WOULD FALL THROUGH TO getWebhook() and
			// put every boss run in the general channel, which at six runs
			// a day per player is the loudest thing on the server.
			//
			// Expected in credentials/webhooks_credentials.php as:
			//   function getDHCBossesWebhook(){ return "https://discord.com/api/webhooks/..."; }
			$webhook = function_exists('getDHCBossesWebhook') ? getDHCBossesWebhook() : "";
		}else if($channel == "sarcophagus"){
			// UNLIKE the two above, this one IS configured --
			// getSarcophagusWebhook() exists in
			// credentials/webhooks_credentials.php. The function_exists()
			// guard stays anyway, because that file is outside the repo:
			// a checkout without it must degrade to posting nothing, not
			// fatal on every finished game.
			$webhook = function_exists('getSarcophagusWebhook') ? getSarcophagusWebhook() : "";
		}else if($channel == "skullracer"){
			// Same not-yet-configured situation as cryptconquest above --
			// getSkullRacerWebhook() doesn't exist in
			// credentials/webhooks_credentials.php yet. Safe to remove
			// this guard once it's added.
			$webhook = function_exists('getSkullRacerWebhook') ? getSkullRacerWebhook() : "";
		}else{
			$webhook = getWebhook();
		}
		if($thumbnail == ""){
			$thumbnail = "https://skulliance.io/staking/icons/skulliance.png";
		}
	    $timestamp = date("c", strtotime("now"));

	    /* SITE-RELATIVE IMAGES MADE ABSOLUTE, before anything reads them.
	       getIPFS() returns '/staking/images/nfts/...' for a locally cached
	       NFT, which is right for a page and fatal here: skl_local_image_path()
	       only recognised a full URL, so the file was not attached, and the
	       relative path went to Discord as the embed's image url -- a 400
	       {"embeds": ["0"]} and nothing posted (seen on a Diamond Skull
	       removal). Absolute, the file is found locally
	       and uploaded as an attachment like every other local image. */
	    foreach (array('imageurl', 'thumbnail') as $v) {
	        if (is_string($$v) && strpos($$v, '/staking/') === 0) {
	            $$v = 'https://www.skulliance.io' . $$v;
	        }
	    }

	    /* Trimmed HERE, once, rather than at ~40 call sites. */
	    $title       = skl_embed_trim($title, SKL_EMBED_TITLE_MAX);
	    $description = skl_embed_trim($description, SKL_EMBED_DESC_MAX);
	    if (is_array($footer) && isset($footer['text'])) {
	        $footer['text'] = skl_embed_trim($footer['text'], SKL_EMBED_FOOTER_MAX);
	    }
	    /* The 6000 ceiling counts every text field together, so a long title
	       and footer steal from the description's own 4096. */
	    $other = mb_strlen((string)$title)
	           + (is_array($footer) && isset($footer['text']) ? mb_strlen((string)$footer['text']) : 0)
	           + (is_array($author) && isset($author['name']) ? mb_strlen((string)$author['name']) : 0);
	    if ($other + mb_strlen((string)$description) > SKL_EMBED_TOTAL_MAX) {
	        $description = skl_embed_trim($description, max(1, SKL_EMBED_TOTAL_MAX - $other));
	    }

	    $embed = [
	        "title"       => $title,
	        "type"        => "rich",
	        "description" => $description,
	        "url"         => $url,
	        "timestamp"   => $timestamp,
	        "color"       => hexdec( $color ?: "000000" ),
	        "thumbnail"   => ["url" => $thumbnail],
	    ];
	    /* attachment:// refers to a file uploaded in the same multipart
	       request -- see the curl block below. */
	    $attachfile = skl_local_image_path($imageurl);
	    $attachok   = ($attachfile !== "");
	    if ($attachok)            $embed["image"] = ["url" => "attachment://" . rawurlencode(basename($attachfile))];
	    elseif ($imageurl !== "") $embed["image"] = ["url" => $imageurl];
	    if($author) $embed["author"] = $author;
	    // $footer is ["text" => ..., "icon_url" => ...] (icon_url optional) --
	    // renders as a small icon + line of text at the very bottom of the
	    // embed, a slot distinct from both $thumbnail (top-right corner) and
	    // $author's own icon_url (top-left, next to the author line), so it
	    // doesn't collide with either even when a caller already uses both --
	    // e.g. Crypt Crawl's own result post, which puts the player's avatar
	    // in $thumbnail and reserves this for the CARBON icon + amount
	    // earned instead. Optional and additive -- every existing call site
	    // that doesn't pass it renders exactly as it always has.
	    if($footer) $embed["footer"] = $footer;

	    $payload = [
	        "username"   => "Skull Bot",
	        "avatar_url" => "https://skulliance.io/staking/icons/skulliance.png",
	        "tts"        => false,
	        "embeds"     => [$embed],
		];
		if ($content !== "") $payload["content"] = $content;

	    $msg = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );

        /*
         * THE ACTOR IS RESOLVED HERE, NOT AT SEND TIME. Passing null means
         * "work it out from the session", and the session is written and
         * closed before a queued job runs -- so this lookup has to happen
         * while the request it belongs to is still standing up.
         */
        $skl_aid = ($actor_id === null && function_exists('activity_actor'))
                 ? activity_actor() : (int) $actor_id;

        $skl_ops = ($skl_alerting || !empty($GLOBALS['skl_ops_alert'])) ? 1 : 0;

        /*
         * THE ACTIVITY ROW IS WRITTEN HERE, NOT AFTER THE POST, AND THAT IS
         * THE WHOLE BUG.
         *
         * It used to be written inside skl_discord_send(), on a 2xx from
         * Discord. Since posts are deferred to a shutdown function, that
         * code runs AFTER the page has finished -- and 174 files on this
         * platform end with $conn->close(). activity_log() does `global
         * $conn`, finds a closed mysqli, and query() throws "already
         * closed"; the function catches Throwable and returns false. The
         * announcement posts perfectly and the row is silently never
         * written.
         *
         * That is exactly what was reported: a player showing Discord posts
         * for 41 missions, two raids and two boss defeats, whose digest
         * said he had done 2 things. ajax/save-boss-health.php closes the
         * connection eight times; missions.php closes it at the end of the
         * page. The posts went out; the record of them did not.
         *
         * At queue time the connection is open, the session is live, and
         * the embed is already built -- everything the row needs.
         *
         * AND IT NO LONGER DEPENDS ON DISCORD ACCEPTING THE POST. A rate
         * limit, a rotated webhook or a bad minute at Discord used to erase
         * a player's day from their own history. Whether a third party
         * accepted a message is not a fact about what the player did.
         *
         * Ops alerts are still excluded: those are internal failure detail
         * and must not reach a feed every member can read.
         */
        if ($webhook != "" && !$skl_ops && function_exists('activity_log')) {
            activity_log($channel, $title, $description, $url, $imageurl,
                         $thumbnail, $color, $author, $footer,
                         $skl_aid, (int) $actor_id2, (int) $weight);
        }

        if ($webhook != "") {
            skl_discord_dispatch(array(
                'webhook'     => $webhook,
                'msg'         => $msg,
                'attachok'    => $attachok,
                'attachfile'  => $attachfile,
                'title'       => $title,
                'description' => $description,
                'url'         => $url,
                'imageurl'    => $imageurl,
                'thumbnail'   => $thumbnail,
                'color'       => $color,
                'author'      => $author,
                'footer'      => $footer,
                'channel'     => $channel,
                'aid'         => $skl_aid,
                'weight'      => (int) $weight,
                'actor_id2'   => (int) $actor_id2,
                /* Request-scoped, so it cannot be read at send time. */
                'ops'         => $skl_ops,
            ));
        }
    }

    /* The name 150-odd call sites use. Variadic so every default stays with
       skl_discordmsg() and an omitted argument behaves identically. */
    if (!defined('SKL_WEBHOOKS_NO_ALIAS') && !function_exists('discordmsg')) {
        function discordmsg(...$args) { return skl_discordmsg(...$args); }
    }

    // Operational alert to the team, pinging $discordid_oculusorbus so it
    // actually raises a notification rather than sitting unread in a channel.
    //
    // Posts to the DEFAULT channel -- the same getWebhook() feed every
    // discordmsg() call without an explicit $channel already uses. No new
    // webhook credential to add, which is the point: this has to work on
    // the next deploy, not once someone remembers to configure it. The
    // <@id> ping is what makes it findable in a busy channel.
    //
    // Why a webhook and not a bot DM: sendDM() in message.php goes through
    // MakeRequest(), which authenticates with $bot_token -- the very thing
    // most likely to be dead when something worth alerting about happens.
    // A DM alert would go silent in precisely the case it exists for. Webhook
    // URLs are self-authenticating and don't touch the token, so this path
    // still works when the bot side is entirely broken. The <@id> in
    // $content gives a real phone notification either way.
    //
    // $signature controls throttling, NOT the message text: alerts fire from
    // request-scoped code that can run on every page load, so an unthrottled
    // version would post hundreds of identical messages an hour and get
    // muted -- another way to end up not knowing. Same signature inside the
    // cooldown is suppressed; a DIFFERENT signature alerts immediately, so a
    // new kind of failure is never hidden behind an older one's cooldown.
    //
    // Never lets a monitoring failure break the page it's monitoring: the
    // webhook post is best-effort and every filesystem call is silenced.
    function alertAdmin($subject, $detail, $signature = "", $cooldown = 900) {
        global $discordid_oculusorbus;

        $key  = md5($subject . '|' . ($signature !== "" ? $signature : $detail));
        $file = rtrim(sys_get_temp_dir(), '/\\') . '/skulliance_alert_' . $key;
        $now  = time();

        // Touch BEFORE sending, so concurrent requests hitting the same
        // failure don't all get through the check while the first is still
        // waiting on curl.
        if (@is_file($file) && ($now - (int)@filemtime($file)) < $cooldown) {
            return false;
        }
        @touch($file);

        // Mentions only notify from the top-level content field -- see the
        // note on discordmsg()'s $content parameter above.
        $content = !empty($discordid_oculusorbus) ? '<@' . $discordid_oculusorbus . '>' : '';

        /* NOT PLAYER ACTIVITY. discordmsg() mirrors what it posts to the
           Activity feed, which every member can read; an ops alert carries
           the failure detail that makes it useful (a stack location, a
           database error, a dead webhook) and belongs nowhere near it. Set
           around the call and always cleared, including if the post throws --
           a leaked flag would silently stop the whole feed for the rest of
           the request. */
        $GLOBALS['skl_ops_alert'] = true;
        try {
            discordmsg(
                '⚠️ ' . $subject,
                $detail,
                "",
                "https://skulliance.io/staking",
                "",
                "",
                "CC0000",
                null,
                ["text" => php_uname('n') . ' · ' . date('Y-m-d H:i:s T')],
                $content
            );
        } finally {
            $GLOBALS['skl_ops_alert'] = false;
        }
        return true;
    }

//    discordmsg($msg, $webhook); // SENDS MESSAGE TO DISCORD
//    echo "sent?";
?>
