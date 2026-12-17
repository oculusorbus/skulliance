<?php
/*
 * Shared config and helpers for the Discord "Agree to the rules" gate.
 *
 * Included by BOTH discord-interactions.php (the endpoint Discord calls when
 * someone clicks a button) and discord-rules-post.php (the one-off script
 * that puts the rules message in the channel). Defines things only -- no
 * side effects -- so including it is always safe.
 *
 * Replaces the BotGhost rules module. The behavior is deliberately the same
 * one BotGhost implements today, with two exceptions, both noted at their
 * definitions below: the Visitor-role gate (SK_REQUIRE_VISITOR) and the fact
 * that nothing is posted publicly, so nothing needs deleting afterwards.
 */

// ---------------------------------------------------------------------------
// Credentials. All of these live in credentials/webhooks_credentials.php on
// the server (that file is not in the repo). See the checklist in
// discord-rules-post.php for what each one is and where to find it.
// ---------------------------------------------------------------------------
require_once __DIR__ . '/webhooks.php';   // $bot_token, $discordid_oculusorbus, alertAdmin()

// Guild is the same constant role.php has always defaulted to; overridable
// from credentials in case this is ever pointed at another server.
if (!isset($discord_guild_id) || $discord_guild_id === '') {
	$discord_guild_id = "944002913443938306";
}
// Neither of these is a secret -- channel and guild ids are visible to
// anyone in the server -- so they default here and only need to appear in
// credentials if they ever change.
if (!isset($rules_channel_id) || $rules_channel_id === '') {
	$rules_channel_id = "1008121821721272481";
}

// Declared so that referencing them can't raise a notice; the real values
// come from credentials. sk_config_missing() below is what actually enforces
// them -- an unset role id must never be allowed to look like a working gate.
if (!isset($discord_public_key)) $discord_public_key = '';
if (!isset($role_visitor))       $role_visitor       = '';
if (!isset($role_candidate))     $role_candidate     = '';

/**
 * Names any required credential that isn't set yet.
 *
 * Worth being strict about: with $role_visitor empty, the Visitor check in
 * the endpoint matches nobody, so every single click answers "you're already
 * verified" and the gate quietly admits no one while looking perfectly
 * healthy. That's the same silent-failure shape as the role bug, so catch it
 * up front instead.
 */
function sk_config_missing() {
	global $bot_token, $discord_public_key, $role_visitor, $role_candidate, $rules_channel_id;
	$missing = [];
	if (empty($bot_token))          $missing[] = '$bot_token';
	if (empty($discord_public_key)) $missing[] = '$discord_public_key';
	if (empty($role_visitor))       $missing[] = '$role_visitor';
	if (empty($role_candidate))     $missing[] = '$role_candidate';
	if (empty($rules_channel_id))   $missing[] = '$rules_channel_id';
	return $missing;
}

// ---------------------------------------------------------------------------
// The quiz.
//
// THEY PICK THE CHAIN FIRST, AND THAT PICK CANNOT BE WRONG.
//
// This used to be two flat questions -- "who is the founder of our
// blockchain" and "what is its native currency" -- written when Cardano was
// the only chain we were on. Going multichain turned every distractor into a
// defensible answer: the three wrong options were Ethereum, Solana and
// Polygon, which are now three chains the platform actually runs on. A
// Polygon holder reading "our blockchain" had every reason to answer Sandeep
// Nailwal and MATIC, and SK_KICK_ON_WRONG ejected them for it. Reported when
// exactly that happened to one.
//
// So step one asks which chain they know, with no wrong answer, and the two
// questions that follow are about THAT chain. It still filters anyone who
// knows no chain at all, which is the point of the gate, without requiring
// them to know OURS before they have joined.
//
// Keys ('hoskinson', 'ada', ...) are stable identifiers that travel in the
// button's custom_id; the values are only ever display labels. Answers are
// matched on the KEY, never on the label or on the button's position, which
// is what lets the options be shuffled per click without tracking a mapping
// anywhere. Rewording a label can't break grading; changing a key would, so
// don't.
//
// 'correct' IS A LIST, because two of these genuinely have more than one
// right answer and kicking somebody for the less fashionable one is the bug
// this whole rewrite exists to fix. See the notes on Polygon and XRPL below.
//
// DISTRACTORS MUST NOT BE DEFENSIBLE. A name that really did co-found the
// chain in question can never appear as a wrong answer:
//   - Charles Hoskinson is NOT offered on the Ethereum question. He
//     co-founded Ethereum, so marking him wrong would eject the people who
//     know the most.
//   - Jeremy Wood is never offered against Cardano (co-founder), nor Raj
//     Gokal against Solana, nor Jaynti Kanani / Anurag Arjun / Mihailo
//     Bjelic against Polygon, for the same reason.
// Every distractor below belongs to a DIFFERENT chain from the one asked
// about, which makes that property easy to keep.
// ---------------------------------------------------------------------------
$SK_CHAINS = [
	'cardano' => [
		'label'     => 'Cardano',
		'questions' => [
			[
				'prompt'  => 'Who founded Cardano?',
				'correct' => ['hoskinson'],
				'options' => [
					'hoskinson' => 'Charles Hoskinson',
					'buterin'   => 'Vitalik Buterin',
					'yakovenko' => 'Anatoly Yakovenko',
					'nailwal'   => 'Sandeep Nailwal',
				],
			],
			[
				'prompt'  => "What is Cardano's native token?",
				'correct' => ['ada'],
				'options' => ['ada' => 'ADA', 'xrp' => 'XRP', 'sol' => 'SOL', 'eth' => 'ETH'],
			],
		],
	],
	'xrpl' => [
		'label'     => 'XRP Ledger',
		'questions' => [
			[
				// WHO "FOUNDED" THE XRP LEDGER IS GENUINELY CONTESTED -- it was
				// built by David Schwartz, Jed McCaleb and Arthur Britto, and
				// Ripple itself was co-founded by Chris Larsen and McCaleb. All
				// four are accepted; only one is ever shown, and the other three
				// options belong to other chains, so the question stays
				// answerable without picking a side.
				'prompt'  => 'Who is a creator of the XRP Ledger?',
				'correct' => ['schwartz', 'mccaleb', 'britto', 'larsen'],
				'options' => [
					'schwartz'  => 'David Schwartz',
					'buterin'   => 'Vitalik Buterin',
					'yakovenko' => 'Anatoly Yakovenko',
					'nailwal'   => 'Sandeep Nailwal',
				],
			],
			[
				'prompt'  => 'What is the native token of the XRP Ledger?',
				'correct' => ['xrp'],
				'options' => ['xrp' => 'XRP', 'ada' => 'ADA', 'sol' => 'SOL', 'eth' => 'ETH'],
			],
		],
	],
	'solana' => [
		'label'     => 'Solana',
		'questions' => [
			[
				'prompt'  => 'Who co-founded Solana?',
				'correct' => ['yakovenko', 'gokal'],
				'options' => [
					'yakovenko' => 'Anatoly Yakovenko',
					'hoskinson' => 'Charles Hoskinson',
					'schwartz'  => 'David Schwartz',
					'nailwal'   => 'Sandeep Nailwal',
				],
			],
			[
				'prompt'  => "What is Solana's native token?",
				'correct' => ['sol'],
				'options' => ['sol' => 'SOL', 'ada' => 'ADA', 'xrp' => 'XRP', 'eth' => 'ETH'],
			],
		],
	],
	'polygon' => [
		'label'     => 'Polygon',
		'questions' => [
			[
				'prompt'  => 'Who co-founded Polygon?',
				'correct' => ['nailwal', 'kanani', 'arjun', 'bjelic'],
				'options' => [
					'nailwal'   => 'Sandeep Nailwal',
					'hoskinson' => 'Charles Hoskinson',
					'buterin'   => 'Vitalik Buterin',
					'schwartz'  => 'David Schwartz',
				],
			],
			[
				// BOTH TICKERS ARE CORRECT AND BOTH ARE SHOWN. Polygon migrated
				// MATIC to POL in September 2024, so which one a holder names
				// depends entirely on when they learned it, and an awful lot of
				// people still say MATIC. Offering only one would fail the
				// other half of the chain's own community -- which is precisely
				// the failure that prompted this rewrite, reproduced one level
				// down. Two of four correct still filters anyone guessing.
				'prompt'  => "What is Polygon's native token?",
				'correct' => ['pol', 'matic'],
				'options' => ['pol' => 'POL', 'matic' => 'MATIC', 'ada' => 'ADA', 'xrp' => 'XRP'],
			],
		],
	],
	/*
	 * ROBINHOOD CHAIN. Added when PERPs sold out on it and its holders
	 * started arriving at the front door with no chain of their own to
	 * pick -- which is the Polygon bug one chain later: claim a chain you
	 * do not know, answer two questions about it, and on the Discord path
	 * get ejected for guessing.
	 *
	 * THE GAS QUESTION IS ETH, FROM ROBINHOOD'S OWN DOCS: "Robinhood Chain
	 * uses ETH as its native gas token." It is an Arbitrum Orbit chain, so
	 * there is no chain token of its own.
	 *
	 * HOOD IS DELIBERATELY NOT OFFERED as a distractor. Robinhood's stock
	 * ticker is a defensible wrong answer for somebody who knows the
	 * company and not the chain, and marking it wrong would eject exactly
	 * the person this entry exists to let in. The distractors are other
	 * chains' tokens, which are unambiguous.
	 */
	'robinhood' => [
		'label'     => 'Robinhood Chain',
		'questions' => [
			[
				'prompt'  => 'Which company launched Robinhood Chain?',
				'correct' => ['robinhood'],
				'options' => [
					'robinhood' => 'Robinhood',
					'coinbase'  => 'Coinbase',
					'kraken'    => 'Kraken',
					'binance'   => 'Binance',
				],
			],
			[
				'prompt'  => 'What does Robinhood Chain use to pay for gas?',
				'correct' => ['eth'],
				'options' => ['eth' => 'ETH', 'ada' => 'ADA', 'sol' => 'SOL', 'xrp' => 'XRP'],
			],
		],
	],
	'ethereum' => [
		'label'     => 'Ethereum',
		'questions' => [
			[
				// Hoskinson deliberately absent -- see the note above.
				'prompt'  => 'Who proposed Ethereum?',
				'correct' => ['buterin'],
				'options' => [
					'buterin'   => 'Vitalik Buterin',
					'yakovenko' => 'Anatoly Yakovenko',
					'schwartz'  => 'David Schwartz',
					'nailwal'   => 'Sandeep Nailwal',
				],
			],
			[
				'prompt'  => "What is Ethereum's native token?",
				'correct' => ['eth'],
				'options' => ['eth' => 'ETH', 'ada' => 'ADA', 'xrp' => 'XRP', 'sol' => 'SOL'],
			],
		],
	],
];

$SK_WELCOME = 'Welcome to the Skulliance.';

/*
 * A WRONG ANSWER REFUSES. IT DOES NOT KICK.
 *
 * This was true because that is what BotGhost did, and it survived the quiz
 * overhaul by accident: join.php was written with SKJ_KICK_ON_WRONG = false
 * and the reasoning stated plainly -- kicking somebody out of a server from
 * a page they opened is a baffling experience, and the whole reason that
 * page exists is that we are losing people at the door. Nobody carried the
 * same decision across to the button, so the two routes through the SAME
 * quiz disagreed about whether a wrong answer costs you the server. The
 * owner believed it had been turned off everywhere; it had been turned off
 * in one place.
 *
 * It also explains a symptom that looked like something else entirely:
 * members who had been welcomed by the bot and later held no roles at all.
 * A kick removes every role there is, and a member who rejoins through the
 * invite comes back with nothing -- which, with the Visitor grant broken,
 * is a dead end they do not come back from twice.
 *
 * The quiz is a speed bump, not a security boundary. Anybody willing to
 * guess four options twice was never the problem, and the cost of a false
 * positive is somebody who never returns.
 *
 * Flip to true to restore the old behaviour; nothing else in the flow has
 * to change, and discord-interactions.php still has the whole kick path.
 */
define('SK_KICK_ON_WRONG', false);

// Only members holding the Visitor role can take the quiz.
//
// NOT how BotGhost behaves, and the one deliberate behavioral change here.
// The rules button lives in a public channel forever, so any member can
// click it at any time -- including someone who joined two years ago,
// misreads a question and gets kicked out of the server for a misclick.
// Since the interaction payload already carries the clicker's roles, this
// costs nothing and is checked before a single Discord call is made.
define('SK_REQUIRE_VISITOR', true);

define('SK_EPHEMERAL', 64);           // message flag: only the clicker sees it
define('SK_BTN_START', 'sk_rules_start');

/*
 * THE WEB ROUTE. join.php runs the same quiz with no 3000ms deadline on
 * it, which is the whole reason it exists -- see that file's header.
 *
 * It is offered as a LINK BUTTON rather than a URL in the text. A button
 * is a control rendered by Discord inside a message from this server's
 * own application, so it reads as part of the server rather than as a
 * link somebody has to decide whether to trust; and join.php carries
 * Open Graph tags so that even pasted bare it unfurls as a Skulliance
 * card. Discord may still show its own "you are leaving Discord"
 * confirmation -- nothing on our side removes that, and it is arguably
 * the right thing for it to do.
 */
if (!defined('SK_WEB_JOIN_URL')) define('SK_WEB_JOIN_URL', 'https://skulliance.io/staking/join.php');

// ---------------------------------------------------------------------------
// THE GATE MESSAGE ITSELF.
//
// ONE COPY OF THE RULES, because there are now two things that post them:
// discord-rules-post.php from the shell, and the Front Door admin page from
// a phone. Two copies of a six-point rules list and an embed that has to
// describe the quiz accurately WILL drift, and the half that drifts is the
// one nobody reads -- the embed copy is half the gate (see below), so a
// stale second copy would quietly undo the fix that stopped a Polygon
// holder being ejected for knowing Polygon.
//
// The button's custom_id never changes (SK_BTN_START), so a message posted
// by either caller works immediately and an edit keeps working.
// ---------------------------------------------------------------------------
/**
 * The owner, as something clickable.
 *
 * FROM CREDENTIALS, NOT HARDCODED -- $discordid_oculusorbus is already the
 * id every alert in this codebase routes to. Falls back to the plain name
 * when it is unset, because a rules message reading "Contact <@>" would be
 * worse than one with no link in it at all.
 */
function sk_rules_owner_mention() {
	global $discordid_oculusorbus;
	$id = isset($discordid_oculusorbus)
		? preg_replace('/[^0-9]/', '', (string)$discordid_oculusorbus) : '';
	return $id !== '' ? '<@' . $id . '>' : '@Oculus Orbus';
}

function sk_rules_payload() {
	// Through the bot, not discordmsg(). Incoming webhooks can't carry
	// interactive components, so a webhook-posted message simply cannot have a
	// button on it -- this has to go through the bot token.
	// The rules text, verbatim as it reads in the channel today. Kept as the
	// message CONTENT rather than inside the embed so it renders exactly as
	// before -- the embed underneath is only the quiz warning.
	$rules = "The Skulliance Server Rules\xF0\x9F\x91\x87\n"
		. "1\xEF\xB8\x8F\xE2\x83\xA3 Keep Calm and Have Fun.\n\n"
		. "2\xEF\xB8\x8F\xE2\x83\xA3 Respect Others\n"
		. "Treat each other with respect and kindness. In other words don't be a dick! Any form of harassment, spamming, threatening, FUD, trolling, sexism, racism, hating on any person or group, and or any rude/offensive actions or words will not be tolerated.\n\n"
		. "3\xEF\xB8\x8F\xE2\x83\xA3 NSFW Content\n"
		. "Posting any form of NSFW (Not safe for work) content is prohibited. This includes but is not limited to pornographic, sexual, violent, harmful content in the form of text, images, Discord handle, and Discord profile picture.\n\n"
		. "4\xEF\xB8\x8F\xE2\x83\xA3 DMs\n"
		. "No unnecessary pings / mentions / DMs of any of the crew members.\n\n"
		. "5\xEF\xB8\x8F\xE2\x83\xA3 Data Breach/Phishing Attacks\n"
		. "No personal information is to be published. This includes email addresses, passwords, bank account information, credit card information, addresses, etc.\n\n"
		. "6\xEF\xB8\x8F\xE2\x83\xA3 Follow the Discord Community Guidelines (https://discordapp.com/guidelines)";

	$payload = [
		'content' => $rules,
		'embeds' => [[
			/*
			 * THIS COPY IS HALF THE GATE. The previous wording -- "two quick
			 * questions about the chain we're built on" -- is what told a Polygon
			 * holder the questions were about OUR chain, which is exactly the
			 * confusion that got them kicked. Describing the flow accurately is
			 * not decoration; it is the instruction that makes it passable.
			 */
			'description' => "**Agree and verify on our website** using the button below. "
				. "You'll pick the blockchain you know best, then answer **two quick "
				. "questions** about that chain.\n\n"
				. "Any chain is fine — Cardano, XRP Ledger, Solana, Polygon or Ethereum. "
				. "We're multi-chain, so we're not asking you to know ours.\n\n"
				. "Answer correctly and you'll be welcomed in as a Candidate. "
				/*
				 * NO LONGER A THREAT OF REMOVAL, because the website does not
				 * carry one out. join.php sets SKJ_KICK_ON_WRONG to false and
				 * simply lets people try again -- being kicked by a browser tab
				 * is a baffling experience, and the reason this route exists is
				 * that we are losing people at the door. Leaving the old warning
				 * up would have promised a consequence that no longer happens,
				 * which teaches members the rules message is not accurate.
				 */
				. "Get one wrong and you can simply try again.\n\n"
				/*
				 * A WAY OUT THAT IS NOT THE BUTTON.
				 *
				 * Measured 2026-10-31: every press that reaches the endpoint is
				 * answered in 3ms, and the presses members report as failures
				 * never arrive at all -- they are lost between their client and
				 * Discord. Nothing on this server can fix that, so the gate has
				 * to carry its own way out, or the people it loses are exactly
				 * the ones with no way to say so.
				 *
				 * A MENTION, NOT A NAME: rendered from the id so it is one tap
				 * rather than a search, for somebody who is stuck outside the
				 * server and out of patience. A mention inside an EMBED does not
				 * ping, which is how it sits here without breaking rule 4 above.
				 */
				. "This runs on skulliance.io with no time limit, so it cannot fail the "
				. "way the old in-Discord button did.\n\n"
				. "Contact " . sk_rules_owner_mention() . " if you encounter a persistent error "
				. "or have difficulty with the rules.",
			'color'       => hexdec('CC0000'),
		]],
		'components' => [[
			'type' => 1,
			'components' => [[
				/*
				 * ONE BUTTON, AND IT LEAVES DISCORD. The interactive button
				 * that used to sit here is gone: REPORTED repeatedly, and
				 * finally with a screenshot of "Skull Bot didn't respond in
				 * time" under a freshly pressed button. Every press has to be
				 * answered inside a 3000ms interaction deadline and the ones
				 * members report as failures never arrive at all, so there was
				 * nothing left to fix on this side.
				 *
				 * So PRESSING THIS IS THE AGREEMENT now, not just the
				 * verification -- join.php says so in those words on the first
				 * screen, because the act of agreeing has to happen somewhere
				 * and it no longer happens here.
				 *
				 * STYLE 5 IS A LINK BUTTON: it carries a url and MUST NOT
				 * carry a custom_id -- Discord rejects the whole message if it
				 * has both. It never reaches the interactions endpoint, which
				 * is the entire point.
				 */
				'type'  => 2,                 // 2 = button
				'style' => 5,                 // 5 = link
				'label' => 'Agree to the Rules & Verify',
				'emoji' => ['name' => '💀'],
				'url'   => SK_WEB_JOIN_URL,
			]],
		]],
	];
	return $payload;
}

// ---------------------------------------------------------------------------
// Minimal Discord REST helper.
//
// Deliberately NOT MakeRequest() from message.php, for two reasons: that one
// hardcodes POST (this needs PUT and DELETE), and it opens a 'request.txt'
// debug file in the working directory on every single call, which is fine for
// an occasional DM and wrong for an endpoint on a hot path. Same v10 base and
// same bot-token auth as everything else.
//
// Returns ['ok' => bool, 'status' => int, 'body' => array|null].
// ---------------------------------------------------------------------------
function sk_discord_api($method, $path, $payload = null) {
	global $bot_token;

	$ch = curl_init();
	$headers = ['Authorization: Bot ' . $bot_token];
	$opts = [
		CURLOPT_URL            => 'https://discord.com/api/v10' . $path,
		CURLOPT_RETURNTRANSFER => 1,
		CURLOPT_CUSTOMREQUEST  => $method,
		CURLOPT_TIMEOUT        => 5,   // tighter than role.php's 8s: an
		                               // interaction has a 3s budget, so a
		                               // slow call should fail, not hang.
		CURLOPT_SSL_VERIFYPEER => 0,
	];
	if ($payload !== null) {
		$headers[] = 'Content-Type: application/json';
		$opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
	} else if ($method === 'PUT') {
		$headers[] = 'Content-Length: 0';
	}
	$opts[CURLOPT_HTTPHEADER] = $headers;
	curl_setopt_array($ch, $opts);

	$raw    = curl_exec($ch);
	$status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
	$err    = curl_error($ch);

	$ok = ($status >= 200 && $status < 300);
	if (!$ok) {
		$decoded = json_decode((string)$raw, true);
		$detail  = '';
		if (is_array($decoded) && isset($decoded['message'])) {
			$detail = ' discord="' . $decoded['message'] . '"';
			if (isset($decoded['code'])) $detail .= ' code=' . $decoded['code'];
		}
		if ($err !== '') $detail .= ' curl="' . $err . '"';
		error_log('sk_discord_api FAILED ' . $method . ' ' . $path . ' http=' . $status
			. ' token=' . (empty($bot_token) ? 'MISSING' : 'present') . $detail);
	}

	return ['ok' => $ok, 'status' => $status, 'body' => json_decode((string)$raw, true)];
}

// ---------------------------------------------------------------------------
// Step one: which chain do you know? No wrong answer, so this can never kick.
//
// Five chains is exactly Discord's limit of five buttons in an action row,
// which is the ceiling on this list -- a sixth needs a second row.
// ---------------------------------------------------------------------------
function sk_chain_payload() {
	global $SK_CHAINS;
	$buttons = [];
	foreach ($SK_CHAINS as $key => $chain) {
		$buttons[] = [
			'type'      => 2,
			'style'     => 2,                                  // secondary/grey
			'label'     => $chain['label'],
			'custom_id' => 'sk_c:' . $key,
		];
	}
	/*
	 * FIVE BUTTONS TO A ROW, which is Discord's limit and not a style
	 * choice: a sixth in one row renders NOTHING and the gate dead-ends
	 * with no error anywhere. The chain list passed five when Robinhood
	 * Chain was added, so the row is chunked rather than the list being
	 * capped -- Discord allows five rows, so this holds 25 chains before
	 * anybody has to think about it again.
	 */
	$rows = [];
	foreach (array_chunk($buttons, 5) as $chunk) {
		$rows[] = ['type' => 1, 'components' => $chunk];
	}
	return [
		'content'    => "**Which blockchain do you know best?**\n"
		              . 'Pick any one. There is no wrong answer here -- the next two '
		              . 'questions will be about the chain you choose.',
		'flags'      => SK_EPHEMERAL,
		'components' => $rows,
	];
}

// ---------------------------------------------------------------------------
// Build the button payload for question $index of $chain.
//
// Options are shuffled on every render so the correct answer isn't always in
// the same seat -- otherwise the whole gate degrades into "someone posts
// 'it's the 4th one then the 1st' and nobody reads anything". Safe to shuffle
// precisely because grading is by key (see $SK_CHAINS above).
// ---------------------------------------------------------------------------
function sk_question_payload($chain, $index) {
	global $SK_CHAINS;
	$qs = $SK_CHAINS[$chain]['questions'];
	$q  = $qs[$index];

	$keys = array_keys($q['options']);
	shuffle($keys);

	$buttons = [];
	foreach ($keys as $key) {
		$buttons[] = [
			'type'      => 2,
			'style'     => 2,
			'label'     => $q['options'][$key],
			'custom_id' => 'sk_a:' . $chain . ':' . $index . ':' . $key,
		];
	}

	return [
		'content'    => '**' . $SK_CHAINS[$chain]['label'] . ' -- question '
		              . ($index + 1) . ' of ' . count($qs) . '**' . "\n" . $q['prompt'],
		'flags'      => SK_EPHEMERAL,
		'components' => [['type' => 1, 'components' => $buttons]],
	];
}

/** Is $key an accepted answer to question $index of $chain? */
function sk_is_correct($chain, $index, $key) {
	global $SK_CHAINS;
	if (!isset($SK_CHAINS[$chain]['questions'][$index])) return false;
	return in_array($key, $SK_CHAINS[$chain]['questions'][$index]['correct'], true);
}
