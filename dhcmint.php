<?php
/*
 * dhcmint.php -- mint a Fighter as an NFT.
 *
 * WHAT THIS IS. A Fighter lives in this database: assembled from traits you
 * earned, numbered, named, and playable. Minting puts it on Cardano as a
 * CIP-68 token: a real asset held in the player's own wallet, which they can
 * keep, trade or sell.
 *
 * TESTNET FIRST, WITH THE COMMUNITY. This runs on preprod before it ever runs
 * on mainnet, deliberately and in public: fifty people with different wallets
 * and different UTxO shapes find in an afternoon what one person clicking
 * through finds in a month. Preprod tokens cost nothing, are worth nothing,
 * and sit under a different policy from the real collection -- which the page
 * says plainly, because somebody will otherwise think they have minted a
 * collectible.
 *
 * THE INSTRUCTIONS ARE ON THIS PAGE, NOT IN A DOC. Switching a wallet to a
 * testnet and finding a faucet is where every support question will come
 * from, and nobody goes and finds a guide -- they ask in Discord. So the
 * steps live exactly where somebody gets stuck.
 *
 * NOTHING HERE DECIDES ANYTHING. Every rule -- whether minting is open,
 * whether this Fighter is approved, what it costs, whether the name is taken
 * -- is enforced in ajax/mint-*.php against the gate. This page is a
 * sequence of buttons and an honest description of what each one does.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/dhcfighters-lib.php';
require_once __DIR__ . '/lib/ipfs-lib.php';
require_once __DIR__ . '/lib/dhcmint-lib.php';

$dm_uid = (int) ($_SESSION['userData']['user_id'] ?? 0);
if (!$dm_uid) { header('Location: index.php'); exit; }

/*
 * PREPROD UNTIL MAINNET IS DELIBERATELY OPENED. The network is not a
 * parameter and not a dropdown: a page that can be pointed at mainnet by
 * editing a URL is a page that will be, and the whole value of a public test
 * is that it cannot cost anybody anything.
 */
$dm_net   = dhcmint_is_open($conn, 'mainnet') ? 'mainnet' : 'preprod';
$dm_test  = $dm_net === 'preprod';
$dm_open  = dhcmint_is_open($conn, $dm_net);
$dm_ready = dhcmint_ready($conn, $dm_net);
$dm_price = dhcmint_price_usd($conn, $dm_net);
$dm_appr  = dhcmint_approval_required($conn, $dm_net);

/*
 * CATCH UP ANY MINT STILL RECORDED AS MERELY SUBMITTED, before reading the
 * rows. There is no cron here, so the sweep rides on this page load -- which
 * is the right place, because this is the page where somebody would notice
 * that their finished mint still says "sent". Throttled to one run a minute
 * across the whole site by a conditional update that doubles as the lock, so
 * a hundred people opening the page is still one sweep.
 */
dhcmint_tick($conn, $dm_net);

/* Their Fighters, with whatever each one's mint record says. */
$dm_rows = array();
$r = @$conn->query(sprintf(
	"SELECT f.id, f.serial, f.name, f.traits, f.rarity_score, f.created_at,
	        m.state, m.tx_hash, m.reject_reason, m.approved_at, m.asset_name, m.image_cid,
	        m.datum_stale, m.traits AS minted_traits, f.traits_hash, m.approved_hash
	   FROM dhc_fighters f
	   LEFT JOIN dhc_mints m ON m.fighter_id = f.id AND m.network = '%s'
	  WHERE f.user_id = %d AND f.invalid = 0 AND f.disassembled_at IS NULL
	  ORDER BY f.serial ASC LIMIT 200",
	$conn->real_escape_string($dm_net), $dm_uid));
if ($r) while ($row = $r->fetch_assoc()) $dm_rows[] = $row;

/*
 * MINTABLE FIRST, AND THE REST BEHIND A FILTER.
 *
 * Reported from the live page: "they have to scroll through every single
 * fighter that they own to get to the bottom of the screen where the buttons
 * are". The owner has 107. Serial order is the order they were built, which
 * has nothing to do with which ones can be minted today -- so the one thing
 * the page is for was below a hundred cards that cannot do it.
 *
 * Ranked: ready, then waiting on a review, then needing a name, then done.
 * The sort is STABLE on serial within each group (PHP's sort is not stable,
 * so the serial is the tiebreaker explicitly) -- a grid that reshuffles
 * between visits is one nobody learns the shape of.
 */
function dm_rank($f) {
	global $dm_appr;
	$state = (string) $f['state'];
	/*
	 * A MINTED FIGHTER WHOSE TOKEN IS BEHIND IS NOT "DONE". It is the only
	 * group here with something outstanding that the player can act on right
	 * now, so it ranks above everything except a Fighter that is ready to
	 * mint -- and it gets its own filter, because "I changed one, where is
	 * it" is a question with a hundred cards between it and the answer.
	 */
	if (in_array($state, array('submitted', 'confirmed'), true)) {
		return dm_is_stale($f) ? 3 : 5;
	}
	if (trim((string) $f['name']) === '')                        return 4;  /* unnameable */
	if ($state === 'rejected')                                   return 4;
	if ($state === 'requested')                                  return 2;  /* nearly */
	/*
	 * APPROVED AND NOT-YET-ASKED ARE TWO DIFFERENT ANSWERS TO "WHAT NOW".
	 * They used to share one group called Ready, and a player who had been
	 * approved overnight could not tell which of his Fighters that was --
	 * he asked in Discord whether he was supposed to be waiting for
	 * something. One of these is "press mint", the other is "press ask",
	 * so they are counted and filtered apart.
	 */
	if ($dm_appr && !dm_is_approved($f))                         return 1;  /* ask first */
	return 0;                                                               /* mint now */
}

/**
 * Approved FOR THIS BUILD, which is the question the server's gate asks too.
 * approved_at on its own only says somebody once said yes to something; an
 * empty approved_hash is a row approved before the column existed, and the
 * gate accepts those, so this does.
 */
function dm_is_approved($f) {
	if (empty($f['approved_at'])) return false;
	$h = trim((string) ($f['approved_hash'] ?? ''));
	return $h === '' || $h === (string) ($f['traits_hash'] ?? '');
}
/** Is this one's token behind the Fighter? Flag or comparison, either will do. */
function dm_is_stale($f) {
	return !empty($f['datum_stale'])
	    || dhcmint_datum_behind($f['minted_traits'] ?? '', $f['traits_hash'] ?? '');
}

/** One name for the rank, used by the filter chips and the cards alike. */
function dm_group($f) {
	$names = array('approved', 'ready', 'waiting', 'update', 'blocked', 'done');
	return $names[dm_rank($f)];
}

usort($dm_rows, function ($a, $b) {
	$ra = dm_rank($a); $rb = dm_rank($b);
	if ($ra !== $rb) return $ra - $rb;
	return (int) $a['serial'] - (int) $b['serial'];
});

$dm_counts = array('approved' => 0, 'ready' => 0, 'waiting' => 0,
                   'update' => 0, 'blocked' => 0, 'done' => 0);
foreach ($dm_rows as $f) {
	$dm_counts[dm_group($f)]++;
}

/*
 * THE GRID OPENS ON WHATEVER THERE IS SOMETHING TO DO WITH. It used to open
 * on Ready always, which on an account whose Fighters are all in review is a
 * first screen reading "Nothing here. Try another filter."
 */
$dm_first = 'all';
foreach (array('approved', 'ready', 'update', 'waiting', 'blocked', 'done') as $g) {
	if ($dm_counts[$g]) { $dm_first = $g; break; }
}

/*
 * THE SAME FOUR AXES THE ROSTER AND THE COLLECTION SORT ON.
 *
 * dhcfighters-config.php names them in one place precisely so "Deadliest"
 * cannot mean one thing here and another there -- it is maxHp x power, and
 * POW alone is "Hardest hitting". The roster sort was once wrong about that
 * exact distinction, so this derives the numbers the same way rather than
 * inventing a second answer.
 *
 * Rarity is NOT recomputed: the stored column is what the leaderboard ranks
 * on, so this page must agree with it.
 */
require_once __DIR__ . '/dhcarena-engine.php';
$dm_rar = dhcf_rarity();
foreach ($dm_rows as $i => $f) {
	$t = json_decode((string) $f['traits'], true) ?: array();
	$b = dhca_build_fighter($t, '', 'f' . $f['id'], $dm_rar);
	$dm_rows[$i]['pow'] = (int) $b['power'];
	$dm_rows[$i]['hp']  = (int) $b['maxHp'];
}

$dm_art = dhcf_art_dir();

include 'header.php';
?>
<style>
/* ==================================================================
 * THE MINT STAGE
 *
 * This is the page where somebody parts with money for a thing that
 * cannot be un-bought, so it has to carry itself differently from the
 * rest of the platform: fewer boxes, one subject, and the artwork as
 * the light source rather than a thumbnail beside some controls.
 *
 * THE RULES IT IS BUILT ON. One thing on screen at a time. The Fighter
 * is always the largest element. Every motion is slow and small --
 * nothing bounces, nothing races -- because confidence reads as calm.
 * And every animation is a VISIBLE RESTING STATE first, so the page is
 * correct and complete before a single frame runs.
 * ================================================================== */
:root{
  --dm-ink:#050b12;        /* the ground, darker than the platform's */
  --dm-panel:#0a1724;
  --dm-line:rgba(0,200,160,.14);
  --dm-teal:#00c8a0;
  --dm-gold:#e8b14c;
  --dm-text:#dce9f5;
  --dm-dim:#7e97aa;
  --dm-faint:#44607450;
}
/*
 * THE SAME BOX EVERY OTHER DHC PAGE USES: 14px of padding and the full
 * width. This was centred at 1080px, which put the nav strip in a different
 * place from the strip on Fighters, the Collection and the Arena -- so moving
 * between them jumped, and on a wide monitor it sat in a column with empty
 * space either side.
 */
.dm-wrap{padding:14px 14px 64px;max-width:100%;overflow-x:clip;text-align:left}

/* --- the opening ------------------------------------------------- */
.dm-hero{padding:20px 0 10px}
.dm-hero h1{font-size:clamp(1.9rem,5vw,2.9rem);letter-spacing:.14em;text-transform:uppercase;
  margin:0 0 12px;color:#fff;text-wrap:balance;line-height:1.05}
.dm-lede{font-size:clamp(.98rem,2.1vw,1.12rem);line-height:1.62;color:var(--dm-dim);
  margin:0 0 18px}
.dm-pill{display:inline-flex;align-items:center;gap:10px;flex-wrap:wrap;margin:0;
  font-size:.84rem;color:#c7b184;line-height:1.5;
  border:1px solid rgba(232,177,76,.3);background:rgba(232,177,76,.06);padding:9px 14px}
.dm-pill span{font-size:.64rem;letter-spacing:.16em;text-transform:uppercase;
  color:var(--dm-ink);background:var(--dm-gold);padding:3px 8px;white-space:nowrap}

.dm-note{font-size:.9rem;color:var(--dm-dim);line-height:1.6;margin:8px 0}
.dm-note b{color:var(--dm-text)}
.dm-card{background:var(--dm-panel);border:1px solid var(--dm-line);padding:20px;margin:18px 0}
.dm-card h2{font-size:.78rem;letter-spacing:.16em;text-transform:uppercase;margin:0 0 12px;
  color:var(--dm-teal)}

/* The setup, folded away. Styled as a quiet aside, not a warning. */
.dm-setup{border:1px solid var(--dm-line);background:rgba(10,23,36,.6);margin:18px 0}
.dm-setup summary{cursor:pointer;padding:15px 18px;font-size:.84rem;color:var(--dm-text);
  display:flex;gap:10px;align-items:center;flex-wrap:wrap;list-style:none}
.dm-setup summary::-webkit-details-marker{display:none}
.dm-setup summary::before{content:"\203A";color:var(--dm-teal);font-size:1.2rem;line-height:1;
  transition:transform .25s ease}
.dm-setup[open] summary::before{transform:rotate(90deg)}
.dm-setup summary i{font-style:normal;font-size:.7rem;letter-spacing:.1em;text-transform:uppercase;
  color:var(--dm-faint);margin-left:auto}
.dm-setup ol{margin:0;padding:0 18px 4px 38px;line-height:1.75;color:var(--dm-dim);font-size:.9rem}
.dm-setup ol li{border:0;padding:4px 0}
.dm-setup ol b{color:var(--dm-text)}
.dm-setup ol a,.dm-setup p a{color:var(--dm-teal)}
.dm-setup > .dm-note{padding:0 18px 16px}
.dm-setup code{font-size:.85em;color:var(--dm-teal)}

/* --- choosing ----------------------------------------------------- */
.dm-filter{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin:14px 0 6px}
.dm-filter #dm-search{flex:1 1 190px;min-width:0;font:inherit;font-size:.86rem;
  padding:11px 13px;background:var(--dm-ink);border:1px solid var(--dm-line);
  color:var(--dm-text);transition:border-color .2s ease}
.dm-filter #dm-search:focus{outline:none;border-color:var(--dm-teal)}
.dm-filter #dm-search::placeholder{color:#446074}
.dm-sort{display:inline-flex;align-items:center;gap:8px;font-size:.68rem;letter-spacing:.12em;
  text-transform:uppercase;color:var(--dm-dim)}
.dm-sort select{font:inherit;font-size:.78rem;letter-spacing:normal;text-transform:none;
  padding:9px 10px;min-height:38px;background:var(--dm-ink);color:var(--dm-text);
  border:1px solid var(--dm-line);cursor:pointer}
.dm-sort select:focus{outline:none;border-color:var(--dm-teal)}
.dm-f .st{display:block;font-size:.66rem;color:#3f5a6c;letter-spacing:.06em;
  font-variant-numeric:tabular-nums;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.dm-f .st:first-of-type{margin-top:4px}
.dm-chip{font:inherit;font-size:.68rem;letter-spacing:.12em;text-transform:uppercase;
  padding:9px 12px;min-height:38px;cursor:pointer;background:transparent;
  border:1px solid var(--dm-line);color:var(--dm-dim);display:inline-flex;gap:7px;
  align-items:center;transition:color .2s ease,border-color .2s ease,background .2s ease}
.dm-chip:hover{border-color:rgba(0,200,160,.4);color:var(--dm-text)}
.dm-chip i{font-style:normal;font-variant-numeric:tabular-nums;opacity:.55}
.dm-chip.on{background:var(--dm-teal);border-color:var(--dm-teal);color:var(--dm-ink)}
.dm-chip.on i{opacity:.7}

.dm-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(176px,1fr));gap:16px;
  margin-top:14px}
/* A card is a <button>, so the browser's own styling has to be undone. */
.dm-f{font:inherit;color:inherit;text-align:left;display:block;width:100%;cursor:pointer;
  border:1px solid var(--dm-line);background:var(--dm-ink);padding:10px;position:relative;
  transition:transform .22s cubic-bezier(.2,.7,.3,1),border-color .22s ease,box-shadow .22s ease}
.dm-f:hover{transform:translateY(-4px);border-color:rgba(0,200,160,.45);
  box-shadow:0 12px 28px rgba(0,0,0,.5),0 0 0 1px rgba(0,200,160,.12)}
.dm-f:focus-visible{outline:2px solid var(--dm-teal);outline-offset:2px}
.dm-f[hidden]{display:none}
.dm-f[data-group="done"],.dm-f[data-group="blocked"]{opacity:.55}
.dm-f[data-group="done"]:hover,.dm-f[data-group="blocked"]:hover{opacity:1}
.dm-art{position:relative;width:100%;aspect-ratio:1;background:#040a10;overflow:hidden}
.dm-art img{position:absolute;inset:0;width:100%;height:100%}
.dm-f .nm{display:block;font-size:.86rem;margin-top:9px;color:var(--dm-text);word-break:break-word}
.dm-f .sn{display:block;font-size:.7rem;color:#4e6a7c;letter-spacing:.08em;
  font-variant-numeric:tabular-nums}

/* --- the stage ---------------------------------------------------- */
/*
 * The one panel that matters. Lit from above with a hairline, a slow
 * bloom behind the artwork, and nothing else competing for attention.
 */
.dm-stage{position:relative;overflow:hidden;padding:0;
  background:linear-gradient(180deg,#0c1b2b 0%,#081320 60%,#06111c 100%);
  border-color:rgba(0,200,160,.22);
  box-shadow:0 24px 60px rgba(0,0,0,.45);
  animation:dm-rise .45s cubic-bezier(.2,.7,.3,1) both}
@keyframes dm-rise{from{opacity:0;transform:translateY(10px) scale(.992)}
  to{opacity:1;transform:none}}
/* The lit top edge. */
.dm-stage::before{content:"";position:absolute;inset:0 0 auto;height:1px;
  background:linear-gradient(90deg,transparent,rgba(0,200,160,.55),transparent)}

.dm-bar{height:2px;background:rgba(255,255,255,.05);position:relative;z-index:1}
.dm-bar i{display:block;height:100%;width:0;background:var(--dm-teal);
  box-shadow:0 0 12px rgba(0,200,160,.8);transition:width .55s cubic-bezier(.3,.8,.3,1)}

/* The artwork takes the room the wider page gives it, rather than staying at
   320px with the step list stretched across whatever is left. */
.dm-stage-grid{display:grid;grid-template-columns:minmax(0,clamp(260px,32vw,440px)) minmax(0,1fr);
  gap:34px;padding:28px}
@media (max-width:760px){.dm-stage-grid{grid-template-columns:1fr;gap:22px;padding:20px}}

.dm-stage-art{position:relative;text-align:center}
/* The bloom. Behind the art, never over it. */
.dm-stage-art::before{content:"";position:absolute;left:50%;top:34%;width:150%;padding-bottom:150%;
  transform:translate(-50%,-50%);border-radius:50%;pointer-events:none;z-index:0;
  background:radial-gradient(circle,rgba(0,200,160,.34) 0%,rgba(0,200,160,.13) 34%,
    rgba(0,200,160,.04) 56%,transparent 72%)}
/* The glow is on the ARTWORK, not a radial behind it. A bloom painted on the
   panel reads as a smudge next to art this bright; a shadow in the accent
   colour reads as the piece lighting the panel it sits on. */
.dm-stage-art .dm-art{position:relative;z-index:1;border:1px solid rgba(0,200,160,.38);
  box-shadow:0 18px 40px rgba(0,0,0,.6),0 0 0 1px rgba(0,200,160,.18),
             0 0 60px rgba(0,200,160,.22);
  animation:dm-float 7s ease-in-out infinite}
@keyframes dm-float{0%,100%{transform:translateY(0)}50%{transform:translateY(-6px)}}
.dm-stage-art b{position:relative;z-index:1;display:block;margin:16px 0 2px;
  font-size:1.18rem;color:#fff;letter-spacing:.02em;word-break:break-word}
.dm-stage-art .sn{position:relative;z-index:1;display:block;font-size:.72rem;color:#4e6a7c;
  letter-spacing:.14em;font-variant-numeric:tabular-nums}
#dm-change{position:relative;z-index:1;margin-top:14px;font:inherit;font-size:.66rem;
  letter-spacing:.12em;text-transform:uppercase;padding:9px 14px;min-height:40px;
  cursor:pointer;background:transparent;border:1px solid var(--dm-line);color:var(--dm-dim);
  transition:color .2s ease,border-color .2s ease}
#dm-change:hover{color:var(--dm-teal);border-color:rgba(0,200,160,.45)}

/* --- the steps ---------------------------------------------------- */
/*
 * A rail with the dots threaded on it, filling as you pass each one.
 * The rail is what makes it read as a journey rather than a checklist,
 * and it is drawn on the <ol> so the dots cannot drift off it.
 */
.dm-stepper{list-style:none;counter-reset:dmstep;margin:0 0 22px;padding:0;position:relative;
  --dm-fill:0%}
/* The unlit rail, and the lit one over it. The lit one is a height the
   script sets, so the line fills between the dots as each is passed -- which
   is what makes this read as a journey rather than a checklist. */
/*
 * THE RAIL RUNS DOT-CENTRE TO DOT-CENTRE, which is why both ends are set
 * from script rather than guessed in CSS: a rail that starts at the top of
 * the list hangs out above the first dot, and one measured to the last row's
 * bottom hangs below the last. 2px, not 1 -- a single pixel at ten per cent
 * white on this panel is a line nobody can see, which is how the first
 * version shipped looking like it had no rail at all.
 */
.dm-stepper::before,.dm-stepper::after{content:"";position:absolute;left:11.5px;width:2px}
.dm-stepper::before{top:var(--dm-rail-top,16px);height:var(--dm-rail-h,0);
  background:rgba(255,255,255,.14)}
.dm-stepper::after{top:var(--dm-rail-top,16px);height:var(--dm-fill,0);background:var(--dm-teal);
  box-shadow:0 0 10px rgba(0,200,160,.75);transition:height .5s cubic-bezier(.3,.8,.3,1)}
/*
 * border:0 IS NOT DECORATION. flexbox.css puts a 1px teal rule under every
 * li on the platform, which drew a horizontal line across each step and
 * buried the rail the steps are supposed to be threaded on. A scoped
 * component has to re-state what the global sheet assumes.
 */
/*
 * z-index LIFTS THE DOTS ABOVE THE RAIL.
 *
 * Both the rail and the dots are absolutely positioned with z-index auto, so
 * paint order is tree order -- and ::after is the LAST child of the <ol>,
 * which put the lit rail on top of every circle it passed through. With the
 * glow on it that read as a line drawn straight through each checkmark.
 *
 * The <li> is already position:relative, so one z-index on it takes its
 * ::before circle with it. The rail still shows in the gaps, because only
 * the circle is opaque.
 */
.dm-stepper li{counter-increment:dmstep;position:relative;z-index:1;padding:9px 0 9px 38px;
  font-size:.92rem;color:#3f5a6c;line-height:1.4;border:0;margin:0;list-style:none;
  transition:color .3s ease}
.dm-stepper li::before{content:counter(dmstep);position:absolute;left:0;top:7px;
  width:25px;height:25px;box-sizing:border-box;border:1px solid currentColor;border-radius:50%;
  display:flex;align-items:center;justify-content:center;font-size:.68rem;
  background:#08141f;font-variant-numeric:tabular-nums;
  transition:background .3s ease,border-color .3s ease,color .3s ease,transform .3s ease}
.dm-stepper li.done{color:var(--dm-teal)}
.dm-stepper li.done::before{content:"\2713";background:var(--dm-teal);color:var(--dm-ink);
  border-color:var(--dm-teal);animation:dm-tick .4s cubic-bezier(.2,.9,.3,1.4) both}
@keyframes dm-tick{0%{transform:scale(.6)}60%{transform:scale(1.12)}100%{transform:scale(1)}}
.dm-stepper li.now{color:#fff;font-weight:600}
.dm-stepper li.now::before{border-color:var(--dm-teal);color:var(--dm-teal);
  box-shadow:0 0 0 4px rgba(0,200,160,.13)}
/* Waiting on somebody else: reached, not passed, and nothing you press moves it. */
.dm-stepper li.wait::before{border-style:dashed;border-color:var(--dm-gold);color:var(--dm-gold);
  box-shadow:0 0 0 4px rgba(232,177,76,.12)}
.dm-stepper li.wait{color:var(--dm-gold)}

/* pre-line: a refusal now explains the conflict and the remedy, and the
   admin writes it across several lines. Collapsing them turns a plan into a
   paragraph. */
.dm-said{font-size:1rem;line-height:1.55;color:var(--dm-text);margin:0 0 14px;min-height:1.5em;
  white-space:pre-line}

/* --- the optional tip --------------------------------------------- */
.dm-tip{flex:1 0 100%;border:1px solid var(--dm-line);background:rgba(5,11,18,.6);
  padding:14px 16px;margin:0 0 4px}
.dm-tip-h{margin:0 0 4px;font-size:.9rem;color:var(--dm-text)}
.dm-tip-h span{font-size:.62rem;letter-spacing:.14em;text-transform:uppercase;color:#4e6a7c;
  border:1px solid rgba(255,255,255,.12);padding:2px 6px;margin-left:6px;vertical-align:1px}
.dm-tip-why{margin:0 0 10px;font-size:.8rem;line-height:1.55;color:#54707f;max-width:48em}
.dm-tip-amt,.dm-tip-to{display:flex;flex-wrap:wrap;gap:7px;align-items:center}
.dm-tip-to{margin-top:10px}
.dm-tip-to[hidden]{display:none}
.dm-tip-to > span{font-size:.64rem;letter-spacing:.14em;text-transform:uppercase;color:#4e6a7c;
  margin-right:2px}
.dm-tip button{font:inherit;font-size:.78rem;letter-spacing:.02em;text-transform:none;
  padding:9px 13px;min-height:40px;cursor:pointer;background:transparent;
  border:1px solid var(--dm-line);color:var(--dm-dim);
  transition:color .18s,border-color .18s,background .18s}
.dm-tip button:hover{border-color:rgba(0,200,160,.45);color:var(--dm-text)}
.dm-tip button.on{background:var(--dm-teal);border-color:var(--dm-teal);color:var(--dm-ink)}
.dm-said.bad{color:#ff9a9a}
.dm-said.good{color:var(--dm-teal)}
.dm-reassure{font-size:.8rem;line-height:1.6;color:#54707f;margin:12px 0 0;max-width:40em}
/* Flex-basis 100% so the caution drops onto its own line under the wallet
   buttons rather than queueing up beside them as a third option. */
.dm-warn{flex:1 0 100%;font-size:.8rem;line-height:1.6;color:var(--dm-gold);margin:4px 0 0;
  max-width:40em}

#dm-action{display:flex;flex-wrap:wrap;gap:10px}
#dm-action button,#dm-action a{font:inherit;font-size:.76rem;letter-spacing:.14em;
  text-transform:uppercase;padding:15px 26px;min-height:50px;cursor:pointer;
  display:inline-flex;align-items:center;justify-content:center;text-decoration:none;
  border:1px solid var(--dm-teal);background:var(--dm-teal);color:var(--dm-ink);
  position:relative;overflow:hidden;
  -webkit-user-select:none;user-select:none;touch-action:manipulation;
  transition:transform .15s ease,box-shadow .25s ease,filter .2s ease}
#dm-action button:not(:disabled):hover,#dm-action a:hover{
  box-shadow:0 10px 26px rgba(0,200,160,.3)}
#dm-action button:active:not(:disabled){transform:translateY(1px);filter:brightness(.92)}
#dm-action .ghost{background:transparent;color:var(--dm-teal)}
#dm-action .ghost:hover{background:rgba(0,200,160,.1)}
#dm-action button:disabled{background:transparent;color:#2f4557;border-color:#1b2d3c;
  cursor:wait;box-shadow:none}
/*
 * A SHEEN ACROSS THE ONE BUTTON THAT IS THE NEXT THING TO DO. Slow, every
 * four seconds, and only on the solid primary -- it says "this one" without
 * a colour nothing else on the page uses, and it stops on the disabled
 * state so a request in flight does not look idle-and-inviting.
 */
#dm-action button:not(.ghost):not(:disabled)::after{content:"";position:absolute;
  top:0;bottom:0;width:38%;left:-45%;pointer-events:none;
  background:linear-gradient(100deg,transparent,rgba(255,255,255,.4),transparent);
  animation:dm-sheen 4s ease-in-out 1.2s infinite}
@keyframes dm-sheen{0%{left:-45%}22%,100%{left:125%}}

.dm-details{margin-top:18px;border-top:1px solid rgba(255,255,255,.05)}
.dm-details summary{cursor:pointer;font-size:.66rem;letter-spacing:.14em;
  text-transform:uppercase;color:#3f5a6c;padding:12px 0 8px;list-style:none}
.dm-details summary::-webkit-details-marker{display:none}
.dm-details summary:hover{color:var(--dm-dim)}

/*
 * NOBODY IS MADE ILL BY A MINT. Everything above is decoration on a page
 * that is already correct without it: the float, the sheen, the rise and
 * the tick all stop, and the progress bar jumps instead of sliding.
 */
@media (prefers-reduced-motion:reduce){
  .dm-stage,.dm-stage-art .dm-art,.dm-stepper li.done::before{animation:none}
  #dm-action button:not(.ghost):not(:disabled)::after{display:none}
  .dm-bar i{transition:none}
  .dm-f{transition:none}
  .dm-f:hover{transform:none}
}


/* ================================================================== *
 * THE MOMENT IT LANDS
 *
 * Minting is the one thing on this platform that cannot be undone, and
 * the old ending was a line of text in a log. Somebody who has just
 * signed a transaction with their own wallet needs to be told, without
 * ambiguity, that it worked and that the thing is theirs.
 *
 * IT SHOWS THE ART, not a tick. The Fighter is what they minted and it
 * is the only image that means anything here. The layers are cloned
 * from the card they already selected, so there is no second request
 * and nothing to wait for -- the IPFS copy exists, but a gateway that
 * takes four seconds would put a grey box in the middle of the one
 * screen that has to feel certain.
 *
 * TWO STAGES, BECAUSE THERE ARE TWO FACTS. "Sent" is not "on chain": a
 * node accepting a transaction means it is valid, not that it is in a
 * block. So the overlay opens in a waiting state that says exactly
 * that, and only the confirmation gets the celebration. Reassurance
 * that arrives before the thing is true is not reassurance.
 * ================================================================== */
/*
 * THE TWO ALIGN-ITEMS LINES ARE THE WHOLE POINT AND THE ORDER IS THE
 * MECHANISM. `align-items:center` on a fixed overlay splits the excess
 * equally above and below, and a fixed element has nothing above its top
 * edge -- on a short screen the heading goes off the top and there is no
 * scrolling up to somewhere that does not exist. `safe center` centres while
 * it fits and behaves as flex-start the moment it does not; the flex-start
 * line above it is what a browser too old to parse `safe` falls back to.
 * Dropping it would land those browsers on `stretch`. See
 * overlay-centring-harness.php -- this is the same bug five phones have now
 * reported, and this overlay was about to be the sixth.
 */
#dm-done{position:fixed;inset:0;z-index:90;display:none;overflow:auto;
  align-items:flex-start;
  align-items:safe center;
  justify-content:center;
  background:rgba(3,8,14,.93);backdrop-filter:blur(3px);padding:20px}
#dm-done.on{display:flex}
#dm-done .box{width:100%;max-width:420px;text-align:center;position:relative}

/* The art, and a ring that turns while the chain is deciding. */
#dm-done .art{position:relative;width:min(340px,78vw);aspect-ratio:1;margin:0 auto 18px;
  background:#050c14;overflow:hidden;border:1px solid rgba(0,200,160,.3)}
#dm-done .art img{position:absolute;inset:0;width:100%;height:100%}
#dm-done .ring{position:absolute;inset:-11px;border:2px solid transparent;
  border-top-color:#00c8a0;border-radius:50%;animation:dm-spin 1.1s linear infinite}
#dm-done.landed .ring{display:none}
@keyframes dm-spin{to{transform:rotate(360deg)}}

/* Confirmed: the art is lit rather than merely shown. */
#dm-done.landed .art{animation:dm-pop .7s cubic-bezier(.17,.89,.32,1.28) both;
  border-color:#00c8a0;box-shadow:0 0 0 1px #00c8a0,0 0 42px rgba(0,200,160,.45)}
@keyframes dm-pop{0%{transform:scale(.92)}60%{transform:scale(1.04)}100%{transform:scale(1)}}

/* A sweep across the art, once, as it lands -- the chain closing. */
#dm-done .sweep{position:absolute;inset:0;pointer-events:none;opacity:0;
  background:linear-gradient(105deg,transparent 38%,rgba(255,255,255,.55) 50%,transparent 62%)}
#dm-done.landed .sweep{animation:dm-sweep .9s ease-out .15s both}
@keyframes dm-sweep{0%{opacity:0;transform:translateX(-120%)}
  25%{opacity:1}100%{opacity:0;transform:translateX(120%)}}

/* text-align RE-STATED, because flexbox.css sets `h3 { text-align: left }`
   globally and this rule declared everything about the heading EXCEPT that --
   so the one line that names what just happened sat hard left while the
   artwork, the transaction and the buttons were all centred under it. Same
   lesson as the stepper's li borders: a scoped component has to say what the
   global sheet already assumes. */
#dm-done h3{margin:0 0 6px;font-size:1.3rem;letter-spacing:.04em;color:#e6f2ff;
  text-align:center;text-transform:none}
#dm-done.landed h3{color:#00c8a0}
#dm-done .sub{margin:0 0 14px;font-size:.86rem;color:#9fb6c8;line-height:1.5}
#dm-done .idt{font-size:.74rem;color:#5a7888;letter-spacing:.06em;word-break:break-all;
  margin:0 0 16px;font-family:ui-monospace,SFMono-Regular,Menlo,monospace}
#dm-done .idt b{color:#c8d8e8;font-weight:600}
#dm-done .acts{display:flex;gap:8px;justify-content:center;flex-wrap:wrap}
/* X gets white rather than the teal, so the two links beside each other are
   telling you they go to different places. */
#dm-done .acts .share{border-color:#fff;color:#fff}
#dm-done .acts .share:hover{background:#fff;color:#07111d}
#dm-done .acts a,#dm-done .acts button{font:inherit;font-size:11px;letter-spacing:.08em;
  text-transform:uppercase;text-decoration:none;cursor:pointer;padding:9px 14px;
  border:1px solid #00c8a0;color:#00c8a0;background:transparent}
#dm-done .acts a:hover,#dm-done .acts button:hover{background:#00c8a0;color:#07111d}

/* Sparks. Canvas, because sixty DOM nodes animating is sixty layout
   invalidations, and this fires on a phone the moment a wallet returns. */
#dm-spark{position:absolute;inset:0;width:100%;height:100%;pointer-events:none}

/*
 * NOBODY IS MADE ILL BY A CONFIRMATION. Reduced motion keeps the whole
 * panel -- the art, the words, the link -- and drops only the movement.
 * The information was always the point; the animation was the welcome.
 */
@media (prefers-reduced-motion:reduce){
  #dm-done .ring{animation:none;border-top-color:transparent}
  #dm-done.landed .art,#dm-done.landed .sweep{animation:none}
  #dm-done .sweep{display:none}
}

.dm-tag{display:inline-block;font-size:.66rem;letter-spacing:.08em;text-transform:uppercase;
  padding:2px 6px;margin-top:6px;border:1px solid currentColor}
.dm-minted{color:#00c8a0}.dm-wait{color:#e8b14c}.dm-no{color:#ff5c5c}
/* Approved is the only tag that is an instruction rather than a status, so it
   is the only filled one. Everything else on a card is outlined. */
.dm-go{background:#00c8a0;border-color:#00c8a0;color:#07111d;font-weight:700}

/* --- where you stand, before you have picked anything ------------------ */
.dm-state{display:flex;flex-direction:column;gap:7px;margin:14px 0 2px;padding:13px 15px;
  border:1px solid rgba(0,200,160,.22);background:rgba(0,200,160,.05)}
.dm-state b{color:var(--dm-text)}
.dm-state p{margin:0;font-size:.88rem;line-height:1.5;color:var(--dm-dim)}
.dm-state p.go{color:var(--dm-text)}
.dm-state p.go b{color:var(--dm-teal)}
.dm-steps{display:flex;flex-wrap:wrap;gap:8px;margin:12px 0}
.dm-steps button{font:inherit;font-size:.78rem;letter-spacing:.08em;text-transform:uppercase;
  padding:11px 18px;min-height:44px;cursor:pointer;border:1px solid #00c8a0;background:#00c8a0;color:#07111d;
  -webkit-user-select:none;user-select:none;touch-action:manipulation}
.dm-steps button:disabled{background:transparent;color:#2b3f50;border-color:#1d2d3d;cursor:not-allowed}
.dm-steps button:active:not(:disabled){transform:translateY(1px);filter:brightness(.9)}
.dm-log{background:#050c14;border:1px solid rgba(0,200,160,.12);padding:12px;font-size:.8rem;
  white-space:pre-wrap;word-break:break-word;max-height:22rem;overflow:auto;color:#8fa6b8}
.dm-wrap ol{margin:8px 0 0 20px;line-height:1.7;color:#8fa6b8;font-size:.9rem}
.dm-wrap ol b{color:#c8d8e8}
.dm-wrap a{color:#00c8a0}
</style>

<div class="dm-wrap">
<?php
/*
 * THE STRIP THE REST OF DHC CARRIES, and it goes AFTER the stylesheet rather
 * than before it. Opening the wrapper above <style> renders the chips once
 * unstyled and then again correctly, which is a flash on the first thing a
 * player sees on the page that is supposed to feel the most finished.
 *
 * Minting is the last thing you do with a Fighter, so arriving here should
 * not feel like leaving the game.
 */
$dhcnav_at = 'mint';
include 'dhc-nav.php';
?>
<header class="dm-hero">
  <h1><?php echo $dm_test ? 'Test Mint a Fighter' : 'Mint a Fighter'; ?></h1>
  <p class="dm-lede">Minting turns your Fighter into a real asset on Cardano, held in your
  own wallet &mdash; yours to keep, to trade, or to sell.</p>
  <?php if ($dm_test): ?>
    <?php
    /*
     * SAID THREE TIMES, ON PURPOSE: in the heading, here, and again on the
     * screen that confirms the mint. Somebody who skims this page and comes
     * away believing they minted a collectible has been misled by us, and the
     * one place that cannot happen is the page taking the signature.
     */
    ?>
    <p class="dm-pill"><span>Test mint</span> This is a rehearsal on Cardano&rsquo;s
    <b>Preprod</b> test network. It costs nothing, what you mint is <b>not</b> the real
    collectible and is worth nothing, and the real mint comes later. You are doing us a
    favour by breaking it first.</p>
  <?php endif; ?>
</header>

<?php if ($dm_test): ?>
<?php
/*
 * THE SETUP IS FOLDED AWAY, NOT DELETED.
 *
 * It is five paragraphs about wallets and faucets, and it was the first thing
 * on the page -- so everybody read a manual before seeing the thing they came
 * for, including everybody who had already done it. Open on a first visit is
 * the wrong default too: most people arrive from a Fighter panel having
 * already decided. It stays one click away, and the step that needs it says
 * so at the moment it is needed.
 */
?>
<details class="dm-setup">
  <summary>First time? Point a wallet at Preprod <i>about two minutes</i></summary>
  <ol>
    <li><b>Any Cardano wallet works.</b> If you already have a Preprod wallet set up
      somewhere, use it and skip to step 3. Otherwise
      <a href="https://www.lace.io/" target="_blank" rel="noopener">Lace</a> is the least
      fuss, because it can switch a wallet you already have.</li>
    <li>Point it at <b>Preprod</b>. In Lace: settings &rarr; Network &rarr; <b>Testnet</b>,
      then <b>Preprod</b>. In Eternl you cannot switch an existing wallet, so you would
      create a separate testnet one &mdash; fine if you are happy to.
      <br>Cardano has two testnets and <b>Preview will not work</b> &mdash; it connects
      perfectly and then fails at the last step, because nothing can tell the two apart
      from your address.</li>
    <li>Copy your Preprod address. It starts <code>addr_test1</code>.</li>
    <li>Get free test ADA from the
      <a href="https://docs.cardano.org/cardano-testnets/tools/faucet" target="_blank" rel="noopener">Cardano faucet</a>
      &mdash; paste the address, choose <b>Preprod</b>, and it sends 10,000 tADA. A mint
      costs about <b>4 tADA</b>, so one request covers you for the whole test.</li>
    <li>Come back here and pick a Fighter.</li>
  </ol>
  <p class="dm-note">
    When you are done, switch Lace back to Mainnet and your real wallet returns. It is the
    same wallet either way &mdash; the network is just a view of it. These tokens are minted
    under a <b>different policy</b> from the real collection, so nothing you make here can
    ever be confused for the collectible.
    <br><br>If something breaks, <b>that is the point</b> &mdash; say so in Discord: what you
    clicked and what it said.
  </p>
</details>
<?php endif; ?>

<?php if (!$dm_open || !$dm_ready): ?>
<div class="dm-card">
  <h2>Not open yet</h2>
  <p class="dm-note">Minting is closed at the moment. Watch Discord &mdash; it will be
  announced before it opens.</p>
</div>
<?php else: ?>

<div class="dm-card" id="dm-pick">
  <h2>1. Choose a Fighter</h2>
  <?php if (!$dm_rows): ?>
    <p class="dm-note">You have not built a Fighter yet.
      <a href="dhcfighters.php">Build one first</a>.</p>
  <?php else: ?>
    <p class="dm-note">
      Every Fighter needs a <b>name</b> before it can be minted &mdash; the number is a
      default, not a name, and everything in this collection is called something its
      builder chose. <a href="dhcfighters.php">Name them here</a>.
      <?php if ($dm_appr): ?>
        <br>Each one gets <b>a quick look</b> before it mints. Nine layers of art can collide
        in ways no rule catches, and that is what the check is for &mdash; not whether your
        Fighter is good enough. Nearly everything goes straight through.
      <?php endif; ?>
    </p>

    <?php
    /*
     * WHAT NOW, ANSWERED BEFORE THEY HAVE PICKED ANYTHING.
     *
     * A player asked in Discord whether he was supposed to be waiting for
     * something: he had asked for a review, read "you will be told in
     * Discord", and had no way to tell that two of his Fighters had been
     * approved hours earlier. The page knew. It just never said so until he
     * clicked the right card.
     *
     * So the counts get read out in order of who is being waited on -- you
     * first, then us -- and each line says what the next press is.
     */
    $dm_lines = array();
    if ($dm_counts['approved']) {
        $dm_lines[] = array(true, $dm_counts['approved'] === 1
            ? '<b>One Fighter is approved.</b> You can mint it right now.'
            : '<b>' . $dm_counts['approved'] . ' Fighters are approved.</b> You can mint '
              . 'those right now.');
    }
    if ($dm_appr && $dm_counts['ready']) {
        $dm_lines[] = array(false, $dm_counts['ready'] === 1
            ? 'One is ready to go in for a look. Pick it and press <b>Ask to mint</b>.'
            : $dm_counts['ready'] . ' are ready to go in for a look. Pick one and press '
              . '<b>Ask to mint</b>.');
    }
    if ($dm_counts['update']) {
        $dm_lines[] = array(false, ($dm_counts['update'] === 1 ? 'One minted Fighter has'
                                                               : $dm_counts['update'] . ' minted Fighters have')
            . ' changed since minting. Updating the token brings the NFT back in line.');
    }
    if ($dm_counts['waiting']) {
        $dm_lines[] = array(false, ($dm_counts['waiting'] === 1 ? 'One is in review.'
                                                                : $dm_counts['waiting'] . ' are in review.')
            . ' <b>Nothing for you to do.</b> You get a Discord message when it is looked at,'
            . ' and it turns up here under <b>Mint now</b> the moment it is approved. Checking'
            . ' back on this page works just as well.');
    }
    if ($dm_counts['blocked']) {
        $dm_lines[] = array(false, ($dm_counts['blocked'] === 1 ? 'One cannot be minted yet'
                                                                : $dm_counts['blocked'] . ' cannot be minted yet')
            . ' &mdash; it needs a name, or there is a note on it saying what is being sorted out.');
    }
    if ($dm_lines): ?>
      <div class="dm-state">
        <?php foreach ($dm_lines as $L): ?>
          <p<?php echo $L[0] ? ' class="go"' : ''; ?>><?php echo $L[1]; ?></p>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <?php
    /*
     * THE FILTER DEFAULTS TO WHAT CAN BE MINTED. With a hundred Fighters,
     * "all of them" is not a useful first view -- most cannot be minted
     * today, and the ones that can are what the page is for. Every other
     * group is one click away and says how many it holds, so nothing is
     * hidden, it is just not first.
     */
    ?>
    <div class="dm-filter">
      <input type="search" id="dm-search" placeholder="Search by name" autocomplete="off"
             aria-label="Search your Fighters by name">
      <?php /* The same words, in the same order, as the roster's sort. A
               player who has learned "Deadliest" on one page must not have to
               learn it again here. */ ?>
      <label class="dm-sort"><span>Sort</span>
        <select id="dm-sortby">
          <option value="newest">Newest</option>
          <option value="oldest">Oldest</option>
          <option value="rarest">Rarest</option>
          <option value="commonest">Least rare</option>
          <option value="deadliest">Deadliest</option>
          <option value="toughest">Toughest</option>
          <option value="hardest">Hardest hitting</option>
          <option value="name">Name</option>
        </select>
      </label>
      <?php
      /* Every chip is written the same way, so "which one am I on" is never a
         question of remembering which of them is special. */
      $dm_chip = function ($key, $label) use ($dm_counts, $dm_first) {
          if (!$dm_counts[$key] && $key !== $dm_first) return;
          printf('<button type="button" class="dm-chip%s" data-filter="%s">%s <i>%d</i></button>',
                 $key === $dm_first ? ' on' : '', $key, $label, $dm_counts[$key]);
      };
      if ($dm_appr) {
          $dm_chip('approved', 'Mint now');
          $dm_chip('ready', 'Ask first');
      } else {
          $dm_chip('approved', 'Ready');
      }
      ?>
      <?php if ($dm_counts['update']): ?>
        <button type="button" class="dm-chip" data-filter="update">Needs an update <i><?php echo $dm_counts['update']; ?></i></button>
      <?php endif; ?>
      <?php if ($dm_counts['waiting']): ?>
        <button type="button" class="dm-chip" data-filter="waiting">In review <i><?php echo $dm_counts['waiting']; ?></i></button>
      <?php endif; ?>
      <?php if ($dm_counts['blocked']): ?>
        <button type="button" class="dm-chip" data-filter="blocked">Not yet <i><?php echo $dm_counts['blocked']; ?></i></button>
      <?php endif; ?>
      <?php if ($dm_counts['done']): ?>
        <button type="button" class="dm-chip" data-filter="done">Minted <i><?php echo $dm_counts['done']; ?></i></button>
      <?php endif; ?>
      <button type="button" class="dm-chip" data-filter="all">All <i><?php echo count($dm_rows); ?></i></button>
    </div>

    <div class="dm-grid" id="dm-grid">
      <?php foreach ($dm_rows as $f):
        $nm     = trim((string) $f['name']);
        $state  = (string) $f['state'];
        $done   = in_array($state, array('submitted', 'confirmed'), true);
        $group  = dm_group($f);
        $traits = json_decode((string) $f['traits'], true) ?: array();
      ?>
        <button type="button" class="dm-f" data-id="<?php echo (int) $f['id']; ?>"
             data-serial="<?php echo (int) $f['serial']; ?>"
             data-named="<?php echo $nm !== '' ? '1' : '0'; ?>"
             data-group="<?php echo $group; ?>"
             data-name="<?php echo htmlspecialchars(strtolower($nm)); ?>"
             data-score="<?php echo (int) $f['rarity_score']; ?>"
             data-pow="<?php echo (int) $f['pow']; ?>"
             data-hp="<?php echo (int) $f['hp']; ?>"
             data-created="<?php echo (int) strtotime((string) $f['created_at']); ?>"
             data-approved="<?php echo dm_is_approved($f) ? '1' : '0'; ?>"
             data-prepared="<?php echo trim((string) $f['image_cid']) !== '' ? '1' : '0'; ?>"
             data-tx="<?php echo htmlspecialchars((string) $f['tx_hash']); ?>"
             <?php /* The flag OR the comparison. Either says the token is behind;
                      the comparison is the one that cannot be forgotten. */ ?>
             data-stale="<?php echo dm_is_stale($f) ? '1' : '0'; ?>"
             data-reason="<?php echo htmlspecialchars((string) $f['reject_reason']); ?>"
             data-state="<?php echo htmlspecialchars($state); ?>">
          <div class="dm-art">
            <?php foreach (dhcf_layers($traits, __DIR__ . '/' . $dm_art) as $L) {
              $st = ($L['nudge'] ? 'transform:translateY(' . $L['nudge'] . '%);' : '')
                  . dhcf_layer_clip_css($L['clip']);
              echo '<img loading="lazy" alt="" style="' . htmlspecialchars($st) . '" src="'
                 . htmlspecialchars($dm_art . '/250/' . $L['cat'] . '/' . $L['slug'] . '.png') . '">';
            } ?>
          </div>
          <span class="nm"><?php echo htmlspecialchars($nm !== '' ? $nm : 'Not named yet'); ?></span>
          <span class="sn"><?php echo htmlspecialchars(dhcf_default_name((int) $f['serial'])); ?></span>
          <?php /* Two deliberate lines rather than one that wraps: at this card
                   width all three never fit, and the orphan it produced put the
                   word RARITY alone on the second line. */ ?>
          <span class="st"><?php echo (int) $f['pow']; ?> POW &middot; <?php echo (int) $f['hp']; ?> HP</span>
          <span class="st"><?php echo number_format((int) $f['rarity_score']); ?> RARITY</span>
          <?php if ($done && $group === 'update'): ?>
            <span class="dm-tag dm-wait">Needs an update</span>
          <?php elseif ($done): ?>
            <span class="dm-tag dm-minted">Minted</span>
          <?php elseif ($state === 'requested'): ?>
            <span class="dm-tag dm-wait">Waiting for review</span>
          <?php elseif ($state === 'rejected'): ?>
            <span class="dm-tag dm-no">Not approved</span>
          <?php elseif ($nm === ''): ?>
            <span class="dm-tag dm-no">Needs a name</span>
          <?php elseif (dm_is_approved($f)): ?>
            <span class="dm-tag dm-go">Mint now</span>
          <?php endif; ?>
        </button>
      <?php endforeach; ?>
    </div>
    <p class="dm-note" id="dm-empty" hidden>Nothing here. Try another filter.</p>
  <?php endif; ?>
</div>

<?php
/*
 * ONCE CHOSEN, THE GRID GETS OUT OF THE WAY.
 *
 * This is the other half of the scrolling complaint: even having found the
 * Fighter, the thing you do next was still below a hundred cards. The picker
 * collapses to this one line, and the step you are actually on moves up to
 * where you are looking.
 */
?>
<div class="dm-card dm-stage" id="dm-chosen" hidden>
  <?php /* Fills as the steps are passed. A flow with no sense of how far
           through it you are is a flow people abandon in the middle. */ ?>
  <div class="dm-bar"><i id="dm-bar-fill"></i></div>

  <div class="dm-stage-grid">
    <div class="dm-stage-art">
      <div class="dm-art" id="dm-chosen-art"></div>
      <b id="dm-chosen-name"></b>
      <span class="sn" id="dm-chosen-serial"></span>
      <button type="button" id="dm-change">Choose a different one</button>
    </div>

    <div class="dm-stage-steps" id="dm-flow">
      <?php
      /*
       * EACH STEP HAS TWO NAMES: WHAT IT IS, AND WHAT IT WAS.
       *
       * "Maybe it would be better if they said the steps above in future
       * tense like 'Sign and send' until the step is complete, then change
       * to past tense." -- fomz, and he is right. Every label was written
       * in the past, which is correct for the steps behind you and a lie
       * about the one you are standing on: the stepper said SIGNED AND
       * SENT with the wallet still asking for a signature.
       *
       * The done name is rendered in the markup so the list reads
       * correctly before any script runs; the todo name rides alongside it
       * and the renderer swaps them. Two attributes rather than two lists,
       * because a step whose two names can get out of step with each other
       * is the bug this is fixing, one level up.
       */
      ?>
      <ol class="dm-stepper" id="dm-stepper">
        <?php if ($dm_appr): ?><li data-step="ask" data-todo="Ask for a look">Approved to mint</li><?php endif; ?>
        <li data-step="wallet"  data-todo="Connect a wallet">Wallet connected</li>
        <li data-step="prepare" data-todo="Store the artwork">Artwork stored</li>
        <li data-step="build"   data-todo="Build the transaction">Transaction built</li>
        <li data-step="sign"    data-todo="Sign and send">Signed and sent</li>
      </ol>

      <p class="dm-said" id="dm-said"></p>
      <div id="dm-action"></div>
      <p class="dm-reassure" id="dm-reassure"></p>

      <details class="dm-details">
        <summary>What the page is doing</summary>
        <pre class="dm-log" id="dm-log">Pick a Fighter to begin.</pre>
      </details>
    </div>
  </div>
</div>
<?php endif; ?>
</div>

<script>
(function () {
  var NET = <?php echo json_encode($dm_net); ?>;
  /* Where to send somebody to see it for themselves. The network is in the
     HOSTNAME -- preprod.cardanoscan and cardanoscan are separate sites, and a
     mainnet link to a preprod hash shows "not found", which reads as a failed
     mint on the one screen that must not be ambiguous. */
  var SCAN    = <?php echo json_encode(dhcmint_explorer_base($dm_net)); ?>;
  var TESTNET = <?php echo $dm_test ? 'true' : 'false'; ?>;
  /*
   * A TIP NEEDS SOMEWHERE TO GO. Both payout addresses are optional settings,
   * and on a network with neither configured the payments path is skipped
   * entirely -- so offering to send somebody's money nowhere would be the
   * worst possible version of this.
   */
  var TIPPING = <?php echo (dhcmint_payee($conn, $dm_net, 'artist') !== ''
                         || dhcmint_payee($conn, $dm_net, 'treasury') !== '') ? 'true' : 'false'; ?>;
  var SHARE   = <?php echo (int) dhcmint_artist_share($conn, $dm_net); ?>;
  /* The first gateway that answered when the providers were last measured --
     the same one the Discord announcement uses, so if one is wrong both are
     wrong and it gets noticed once rather than never. */
  var GATEWAY = <?php echo json_encode(dhcmint_gateway_base()); ?>;
  var APPROVAL = <?php echo $dm_appr ? 'true' : 'false'; ?>;
  /*
   * THE SAME TAIL THE FIGHTER PANEL USES, and ALWAYS the one that tags the
   * project.
   *
   * The panel has two: "Join @skulliance ..." for a player sharing, and a
   * showcase variant without it. I copied the showcase gate as `user 1`,
   * which is wrong about what it is for. In the panel it is `ME === 1 &&
   * !mine` -- the Skulliance account sharing SOMEBODY ELSE'S Fighter, where
   * "Join @skulliance" would be the account inviting people to join itself.
   *
   * On this page you can only mint your own Fighter, so that case cannot
   * arise, and the owner posts from his personal account like everybody
   * else. Being user 1 on the platform is not the same as being the project
   * account on X -- which is exactly how the first share from here went out
   * tagging nobody.
   */
  var SHARE_TAIL = "\n\nJoin @skulliance to assemble your own Fighter and battle other "
                 + "players in the Arena!\n\nArt by @MMAXI404";

  /*
   * ONE PLACE BUILDS THE POST. It is offered from two -- the confirmation
   * overlay and the Fighter once it is minted -- and two copies of the
   * wording is how one of them quietly loses the tags.
   */
  function shareUrl(nm, serial) {
    var url = 'https://skulliance.io/staking/dhcgallery.php?fighter=' + serial;
    var txt = (TESTNET
      ? 'Just test-minted ' + nm + ' from Digital Hell Citizens 2: Skulliance Fighters. '
        + 'Helping shake the mint out before it goes live.'
      : 'Just minted ' + nm + ' - Digital Hell Citizens 2: Skulliance Fighters. '
        + 'Assembled from traits I earned, now on Cardano.') + SHARE_TAIL;
    return 'https://x.com/intent/post?text=' + encodeURIComponent(txt)
         + '&url=' + encodeURIComponent(url);
  }

  var api = null, tx = null, card = null;
  var log = document.getElementById('dm-log');
  if (!log) return;

  var elPick    = document.getElementById('dm-pick');
  var elChosen  = document.getElementById('dm-chosen');
  var elAction  = document.getElementById('dm-action');
  var elBar     = document.getElementById('dm-bar-fill');
  var elWhy     = document.getElementById('dm-reassure');
  var elSaid    = document.getElementById('dm-said');
  var elStepper = document.getElementById('dm-stepper');

  function say(s, obj) {
    log.textContent += '\n' + s + (obj !== undefined ? '\n' + JSON.stringify(obj, null, 2) : '');
    log.scrollTop = log.scrollHeight;
  }

  /*
   * THE LOG IS NOT THE INTERFACE. It stays, because "what you clicked and
   * what it said" is exactly what a tester needs to paste into Discord -- but
   * it is behind a disclosure, and the one line that matters is said() in
   * plain words above the button. A scrolling <pre> as the only feedback
   * makes a working step look like a stack trace.
   */
  function said(msg, kind) {
    elSaid.textContent = msg || '';
    elSaid.className = 'dm-note' + (kind ? ' ' + kind : '');
    if (msg) say(msg);
  }

  function post(url, data) {
    var body = new URLSearchParams();
    Object.keys(data).forEach(function (k) {
      if (Array.isArray(data[k])) data[k].forEach(function (v) { body.append(k + '[]', v); });
      else body.append(k, data[k]);
    });
    return fetch(url, { method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString() }).then(function (r) { return r.json(); });
  }

  function picked() { return card ? card.dataset.id : null; }

  /*
   * THE BIG VIEWS USE THE 1000px ART, NOT THE CARD'S 250.
   *
   * The grid is a hundred thumbnails and 250 is right for them. The stage
   * draws that same Fighter at up to 440 and the confirmation at 340, both
   * by cloning the card's layers -- so a 250px image was being stretched
   * nearly twice its size on the two screens where somebody is actually
   * looking at the art, one of them immediately before they sign for it.
   *
   * Rewritten on clone rather than carried twice on every card: the layer
   * order, the nudges and the clip paths all stay the single thing the
   * server rendered, and only the resolution changes. Every trait has a
   * 1000px file -- the assembler canvas and the Fighter panel both draw from
   * that directory.
   */
  function cloneArt(from, into) {
    into.querySelectorAll('img').forEach(function (i) { i.remove(); });
    if (!from) return;
    from.querySelectorAll('img').forEach(function (i) {
      var c = i.cloneNode(true);
      c.removeAttribute('loading');   /* it is on screen; do not defer it */
      var src = c.getAttribute('src') || '';
      if (src.indexOf('/250/') !== -1) c.setAttribute('src', src.replace('/250/', '/1000/'));
      into.appendChild(c);
    });
  }

  /*
   * DISCOVERED BEFORE ANYTHING RENDERS, not after.
   *
   * This sat below render() and below the ?fighter= deep-link that calls it.
   * `var` hoists the name and not the value, so arriving on a Fighter whose
   * next step was the wallet -- which is every deep-link from the Fighter
   * panel onto an approved build, and every Fighter whose token is behind --
   * read WALLETS.length off undefined, threw, and took the rest of the
   * script with it. No buttons, and nothing after that line ever ran.
   *
   * Nothing below depends on the DOM, so there is no reason it was late
   * except the order it happened to be written in.
   */
  /*
   * AND IT IS LOOKED UP EVERY TIME, NOT ONCE.
   *
   * "It's like it's not properly detecting Eternl even after doing the
   * wallet connect"... then, after connecting Lace instead: "it's now
   * showing me both Lace and Eternl buttons on the mint page! Weird!"
   *
   * Not weird. This was a snapshot of window.cardano taken the instant
   * the script ran, and extensions do not all inject by then. Lace is
   * there early; Eternl injects late and sometimes seconds late. The
   * second visit found it only because the page had been open longer by
   * then -- so whether a wallet existed came down to how fast the
   * browser got round to it that time.
   *
   * So nothing is cached. The list is read when it is about to be drawn,
   * and the page keeps looking for a few seconds after load, redrawing
   * if something new turns up. Wallets that announce themselves get
   * picked up on the event as well.
   */
  /* CIP-30 puts wallets on window.cardano keyed by name, each with enable(). */
  /*
   * ETERNL ANSWERS TO TWO NAMES. It injects `eternl` and also `ccvault`,
   * its old brand, and both work -- so without this it draws two buttons
   * for one wallet and whichever one you press, you get the same wallet.
   */
  var ALIAS = { ccvault: 'eternl', nami: 'nami' };
  function scanWallets() {
    var out = [], seen = {};
    var c = window.cardano;
    if (!c) return out;
    Object.keys(c).forEach(function (k) {
      var w = c[k];
      if (!w || typeof w.enable !== 'function' || k === 'enable') return;
      var id = ALIAS[k] || k;
      if (seen[id]) return;
      /* Prefer the modern key when a wallet answers to both. */
      if (id !== k && c[id] && typeof c[id].enable === 'function') return;
      seen[id] = 1;
      out.push(k);
    });
    return out;
  }
  var WALLETS = scanWallets();
  /*
   * NO RANKING. Every CIP-30 wallet gets an equal button, in whatever order
   * the browser reports them.
   *
   * Lace was sorted first and Eternl was drawn as a lesser choice with a
   * warning under it. That steered people away from a wallet they may
   * already have a testnet set up in -- and the warning was wrong about why:
   * Eternl does not ask for a seed phrase, it just cannot switch an existing
   * wallet to a testnet, so a separate one has to be created. That is an
   * inconvenience to mention, not a reason to push somebody off their own
   * wallet.
   */


  /*
   * A STEP THAT TAKES TIME HAS TO SAY SO WHILE IT TAKES IT.
   *
   * Reported from the live page: "I just hit build transaction and it has
   * stalled." Nothing was broken -- the build is a round trip to Koios and
   * the server allows it 25 seconds -- but the page showed one static line
   * and a disabled button, which is indistinguishable from dead. On a screen
   * where the next thing is a signature, looking dead is its own failure.
   *
   * So: the message counts up, and there is a HARD CEILING after which the
   * button comes back and says what to do. A spinner that can spin for ever
   * is a page people reload halfway through a mint.
   */
  function working(msg, promise, limit, give_up) {
    var t0 = Date.now(), done = false;
    var tick = setInterval(function () {
      if (done) return;
      var s = Math.round((Date.now() - t0) / 1000);
      said(msg + (s >= 3 ? '  (' + s + 's)' : ''));
    }, 1000);
    said(msg);

    var stop = function () { done = true; clearInterval(tick); };
    var capped = new Promise(function (resolve, reject) {
      promise.then(function (v) { stop(); resolve(v); },
                   function (e) { stop(); reject(e); });
      setTimeout(function () {
        if (done) return;
        stop();
        reject(new Error(give_up));
      }, limit);
    });
    return capped;
  }

  /*
   * ONE PLACE DECIDES WHERE YOU ARE.
   *
   * It reads the Fighter's own state -- which the server already sent down on
   * the card and the old page threw away -- plus the two things only the
   * browser knows: whether a wallet is connected, and whether a transaction
   * has been built and not yet spent. Every button is drawn from this, so
   * there is no way to be shown an action the gate would refuse.
   */
  function stage() {
    if (!card) return 'pick';
    var st = card.dataset.state || '';
    /*
     * CHANGED SINCE IT WAS MINTED comes BEFORE 'minted', because it is the
     * more specific truth: the token exists and no longer describes the
     * Fighter. Reading it as merely minted would offer a Cardanoscan link to
     * a datum that is out of date and nothing to do about it.
     */
    /*
     * SUBMITTED COUNTS AS MINTED HERE, and therefore as stale-able. A token
     * is on chain the moment the transaction lands, whatever this database
     * has got round to recording -- and the first Fighter edited after
     * minting was refused an update for exactly that reason: six
     * confirmations on chain, 'submitted' in the row.
     */
    var done = (st === 'submitted' || st === 'confirmed');
    /*
     * A CHANGED BUILD WAITS FOR A LOOK, exactly as a first mint does. The
     * server refuses an unapproved update, and the page used to let them
     * press Update and collect that refusal -- which reads as a broken
     * button rather than as a queue.
     */
    if (done && card.dataset.stale === '1') {
      return (APPROVAL && card.dataset.approved !== '1') ? 'stale-wait' : 'stale';
    }
    if (done) return 'minted';
    if (st === 'rejected') return 'rejected';
    if (APPROVAL && card.dataset.approved !== '1') {
      return st === 'requested' ? 'waiting' : 'ask';
    }
    if (!api) return 'wallet';
    if (card.dataset.prepared !== '1') return 'prepare';
    if (!tx) return 'build';
    return 'sign';
  }

  /* The order the stepper is drawn in, and therefore what counts as behind
     you. 'ask' is only in it when approval is switched on for this network. */
  var ORDER = (APPROVAL ? ['ask'] : []).concat(['wallet', 'prepare', 'build', 'sign']);

  function button(label, fn, ghost) {
    var b = document.createElement('button');
    b.type = 'button';
    b.textContent = label;
    if (ghost) b.className = 'ghost';
    b.onclick = function () {
      b.disabled = true;
      var done = function () { b.disabled = false; };
      try { fn(done); } catch (e) { done(); said(String(e && e.message || e), 'bad'); }
    };
    elAction.appendChild(b);
    return b;
  }

  function link(label, href) {
    var a = document.createElement('a');
    a.href = href; a.textContent = label;
    a.target = '_blank'; a.rel = 'noopener';
    elAction.appendChild(a);
    return a;
  }

  /*
   * THE WATCH. Six seconds of looking, then it stops: an extension that
   * has not injected by then is not coming, and a timer that runs for
   * ever on a page somebody leaves open is its own bug. Only redraws
   * when the set actually changed, so it cannot stamp on a button the
   * player is in the middle of pressing.
   */
  function watchWallets() {
    var was = WALLETS.join(','), t0 = Date.now();
    var iv = setInterval(function () {
      var now = scanWallets();
      if (now.join(',') !== was) {
        was = now.join(','); WALLETS = now;
        render();
      }
      if (Date.now() - t0 > 6000) clearInterval(iv);
    }, 300);
  }
  window.addEventListener('cardano#initialized', function () {
    var now = scanWallets();
    if (now.join(',') !== WALLETS.join(',')) { WALLETS = now; render(); }
  });

  function render() {
    var st = stage();

    elPick.hidden   = !!card;
    elChosen.hidden = !card;
    if (!card) { if (elBar) elBar.style.width = '0%'; return; }

    /* The chosen Fighter, where the grid was. */
    cloneArt(card.querySelector('.dm-art'), document.getElementById('dm-chosen-art'));
    document.getElementById('dm-chosen-name').textContent =
      card.querySelector('.nm').textContent;
    document.getElementById('dm-chosen-serial').textContent =
      card.querySelector('.sn').textContent;

    /* Behind you, where you are, and not yet. 'waiting' is its own thing:
       the step is reached but not passed, and nothing you do moves it. */
    var at = ORDER.indexOf(st === 'waiting' ? 'ask' : st);
    /* Minted, and anything that happens to an already-minted Fighter, has
       passed every step on this list -- the list is about getting a token,
       and they have one. */
    if (st === 'minted' || st === 'stale' || st === 'stale-wait') at = ORDER.length;

    /* How far through. A flow with no sense of its own length is one people
       abandon in the middle, and this one has a wallet prompt in it. */
    if (elBar) elBar.style.width = Math.round(Math.max(at, 0) / ORDER.length * 100) + '%';

    /* The rail lights up to the dot you are standing on, not past it: the
       fill stops at the CENTRE of the current step rather than its end. */
    /*
     * DOT_C is where a dot's centre sits inside its row: the circle is 25px
     * tall at top:7px in the stylesheet, so 19.5px down. Stated once, here,
     * because the rail has to agree with the CSS and there is no way to
     * measure a pseudo-element's box.
     */
    var rows = elStepper.children, DOT_C = 19.5;
    if (rows.length) {
      var top0 = rows[0].offsetTop + DOT_C;
      var last = rows[rows.length - 1].offsetTop + DOT_C;
      /* Fill to the dot you have REACHED. At the first step nothing is behind
         you, so nothing is lit -- the first version lit the segment above dot
         one, which is a line going nowhere. */
      var reach = Math.min(Math.max(at, 0), rows.length - 1);
      var lit   = (st === 'minted') ? last - top0 : rows[reach].offsetTop + DOT_C - top0;
      elStepper.style.setProperty('--dm-rail-top', top0 + 'px');
      elStepper.style.setProperty('--dm-rail-h', (last - top0) + 'px');
      elStepper.style.setProperty('--dm-fill', Math.max(lit, 0) + 'px');
    }

    /*
     * WHAT THIS STEP WILL AND WILL NOT DO.
     *
     * Every step before the signature is reversible and costs nothing, and
     * saying so at each one is the difference between a flow people finish
     * and a flow people close. The one step that IS irreversible says that
     * too, in the same voice, so the warning carries weight by contrast
     * rather than by shouting.
     */
    if (elWhy) elWhy.textContent = ({
      ask:     'Nothing is built or charged by asking. You can change your mind afterwards.',
      waiting: 'Nothing has been charged and nothing is on chain yet.',
      wallet:  'Connecting lets the page read what your wallet holds. It cannot move anything, '
             + 'and it cannot spend without you signing.',
      prepare: 'This stores the picture the token will point at. Still nothing on chain, '
             + 'and still nothing charged.',
      build:   'This writes the transaction and shows you the exact cost. Nothing is sent '
             + 'until you sign it in your wallet.',
      sign:    TESTNET
                 ? 'This is the step that goes on chain. On the test network it costs nothing '
                 + 'real, which is the whole point of doing it here first.'
                 : 'This is the step that cannot be undone. Your wallet will show you the '
                 + 'exact amount before you approve it.'
    }[st] || '');
    [].forEach.call(elStepper.children, function (li, i) {
      li.className = '';
      /*
       * PAST TENSE ONLY FOR WHAT HAS ACTUALLY HAPPENED. Behind you it is
       * a record; on you and ahead of you it is an instruction. The
       * markup carries the done name, so the first paint is already
       * right and this only ever swaps forward.
       */
      if (!li.dataset.done) li.dataset.done = li.textContent;
      li.textContent = (i < at) ? li.dataset.done
                                : (li.dataset.todo || li.dataset.done);
      if (i < at) li.className = 'done';
      else if (i === at) li.className = st === 'waiting' ? 'now wait' : 'now';
    });

    elAction.innerHTML = '';

    if (st === 'stale-wait') {
      said('You changed this Fighter after minting it. The new build is waiting for a '
         + 'look before the token can be updated - the artwork changed too, and that is '
         + 'what gets checked.');
      if (elWhy) elWhy.textContent =
        'Your token is untouched and still says what it said before. Nothing is at risk '
      + 'while this waits.';
      button('Check again', function () { location.reload(); }, true);
      if (card.dataset.tx) link('View on Cardanoscan', SCAN + card.dataset.tx);
      return;
    }
    if (st === 'stale') {
      /*
       * THE TOKEN OWES AN UPDATE. This is CIP-68 doing the one thing CIP-25
       * cannot, so the words say that plainly rather than treating it as an
       * error: nothing is wrong, the Fighter moved and the token has not
       * caught up yet.
       */
      said('You changed this Fighter after minting it. The token still describes the old '
         + 'build - update it and the NFT catches up, artwork and all.');
      if (elWhy) elWhy.textContent =
        'Nothing is re-minted and you keep the same token. This rewrites what it says, '
      + 'which is the whole reason it was minted as CIP-68.';
      /* The update spends from their wallet and they sign it, so the wallet
         comes first here exactly as it does for a mint. */
      if (!api) {
        WALLETS = scanWallets();
        if (!WALLETS.length) {
          link('Install Lace', 'https://www.lace.io/');
        } else {
          WALLETS.forEach(function (k) { button(k, function (done) { connect(k, done); }); });
        }
      } else {
        button('Update the token', function (done) { updateToken(done); });
      }
      if (card.dataset.tx) link('View on Cardanoscan', SCAN + card.dataset.tx);
      return;
    }
    if (st === 'minted') {
      said('This one is already minted.', 'good');
      /*
       * SHARE LIVES HERE TOO, not only on the confirmation overlay. That
       * screen can be lost -- a stray Escape used to do it, and a reload
       * still will -- and with it the only route to posting the thing. The
       * same button on the Fighter itself means the moment is recoverable
       * for as long as they want it.
       */
      if (card.dataset.serial) {
        link('\uD835\uDD4F Share',
             shareUrl(card.querySelector('.nm').textContent, card.dataset.serial));
      }
      if (card.dataset.tx) link('View on Cardanoscan', SCAN + card.dataset.tx);
      return;
    }
    if (st === 'rejected') {
      /* "Held back", not "rejected". The usual cause is two layers of ours in
         the wrong order, which is something to go and fix rather than
         something the player did -- and the reason says what happens next. */
      said(card.dataset.reason
             ? 'Held back: ' + card.dataset.reason
             : 'Held back for now - something in the art needs sorting out first.', 'bad');
      return;
    }
    if (st === 'waiting') {
      /*
       * A REVISE NOTE IS NOT A REFUSAL, and the wording has to carry that.
       * It means something has to be sorted out first -- usually our own
       * layer order -- and the Fighter keeps its place in the queue. Saying
       * "not approved" here would read as a verdict on their build.
       */
      if (card.dataset.reason) {
        said('Something to sort out first - it is still in the queue:\n\n'
           + card.dataset.reason);
      } else {
        /*
         * "YOU WILL BE TOLD IN DISCORD" ON ITS OWN IS A DEAD END. It tells
         * them to go somewhere else and watch for something, with no idea
         * what it looks like or how long it takes -- a tester asked in
         * Discord whether he was supposed to be waiting for something, not
         * knowing two of his Fighters had already been approved. So say the
         * three things that were missing: there is nothing left for them to
         * do, the page is a second place to find out, and this is what it
         * will look like when it happens.
         */
        said('Asked, and that is everything you have to do.\n\n'
           + 'You get a Discord message when it has been looked at. This page is the other '
           + 'place to find out: once it is approved the Fighter moves to the MINT NOW '
           + 'group at the top and gets a Mint button.');
      }
      button('Check again', function () { location.reload(); }, true);
      return;
    }
    if (st === 'ask') {
      said('We take a quick look at every Fighter first - checking the layers sit right '
         + 'at full size, not whether it is worth minting. Nearly everything goes through, '
         + 'and you do not have to stay on this page while it happens.');
      button('Ask to mint', function (done) {
        say('--- asking for this Fighter to be reviewed');
        /*
         * WARM THE CARD BEFORE THE SERVER ANNOUNCES IT. dhc-card.php renders
         * a 1200x630 composite on first request and caches it; the Discord
         * post that follows this call points at that URL, and if Discord's
         * fetcher arrives before the render finishes it shows no image AND
         * caches that nothing. One throwaway fetch from the browser here
         * means the file is on disk before anyone asks for it. Same trick,
         * and the same reason, as the X share on the confirmation screen.
         */
        if (card && card.dataset.serial) {
          var warm = new Image();
          warm.src = 'dhc-card.php?serial=' + card.dataset.serial;
        }
        post('ajax/mint-request.php', { fighter_id: picked(), network: NET })
          .then(function (d) {
            done();
            if (!d.ok) return said('No: ' + (d.error || 'could not ask'), 'bad');
            card.dataset.state = 'requested';
            render();
          }).catch(function (e) { done(); said(String(e), 'bad'); });
      });
      return;
    }
    if (st === 'wallet') {
      WALLETS = scanWallets();
      if (!WALLETS.length) {
        said('No Cardano wallet found in this browser.', 'bad');
        link('Install Lace', 'https://www.lace.io/');
        return;
      }
      said(TESTNET ? 'Connect a wallet that is switched to Preprod.'
                   : 'Connect the wallet the token should go to.');
      WALLETS.forEach(function (k) { button(k, function (done) { connect(k, done); }); });
      /*
       * ONE NEUTRAL NOTE, NOT A RECOMMENDATION. Somebody may already have a
       * Preprod wallet in Eternl, and pushing them off it to install Lace is
       * friction we are adding for no benefit. The note exists only so
       * nobody is surprised halfway through.
       */
      if (TESTNET) {
        var note = document.createElement('p');
        note.className = 'dm-warn';
        note.textContent = 'Any Cardano wallet works. Lace can switch an existing wallet to '
                         + 'Preprod; Eternl cannot, so there you would create a separate '
                         + 'testnet wallet - fine if you are happy to, and you may already '
                         + 'have one.';
        elAction.appendChild(note);
      }
      return;
    }
    if (st === 'prepare') {
      said('Draws it at full size and stores the picture the token points at.');
      button('Prepare artwork', function (done) {
        say('--- drawing it at full size and storing the picture');
        working('Drawing it at full size and storing the picture.',
                post('ajax/mint-prepare.php', { fighter_id: picked(), network: NET }),
                120000,
                'That is taking longer than it should. Nothing has been charged and nothing '
              + 'is on chain - press it again, and tell us in Discord if it keeps happening.')
          .then(function (d) {
            done();
            if (!d.ok) return said('No: ' + (d.error || 'could not prepare'), 'bad');
            say('Artwork stored.', { image: d.image_cid, asset: d.asset_name });
            card.dataset.prepared = '1';
            render();
            said('Artwork stored.', 'good');
          }).catch(function (e) { done(); said(String(e), 'bad'); });
      });
      return;
    }
    if (st === 'build') {
      said('Builds the transaction against what is in your wallet right now.');
      /*
       * THE TIP IS OFFERED HERE AND NOWHERE ELSE, because this is the step
       * that decides what goes into the transaction -- after this it is
       * signed, and before it there is nothing to add to.
       *
       * It is drawn BEFORE the button so nobody signs without having seen
       * it, and it starts at nothing: a tip that is on by default is not a
       * tip.
       */
      if (TIPPING) elAction.appendChild(tipUi());
      button('Build the transaction', function (done) { build(done); });
      return;
    }
    /* sign */
    button(TESTNET ? 'Sign and test mint' : 'Sign and mint', function (done) { sign(done); });
  }

  /* --- choosing, filtering, changing your mind ---------------------- */

  var cards = [].slice.call(document.querySelectorAll('.dm-f'));

  function choose(c) {
    if (c.dataset.named !== '1') {
      said('That one has no name yet. Everything in this collection is called something '
         + 'its builder chose - name it on the Fighters page first.', 'bad');
      return;
    }
    cards.forEach(function (o) { o.classList.remove('sel'); });
    c.classList.add('sel');
    card = c;
    tx = null;
    log.textContent = 'Chose ' + c.querySelector('.nm').textContent;
    said('');
    render();
    try { elChosen.scrollIntoView({ block: 'start', behavior: 'smooth' }); } catch (e) {}
  }

  cards.forEach(function (c) { c.addEventListener('click', function () { choose(c); }); });

  var changeBtn = document.getElementById('dm-change');
  if (changeBtn) changeBtn.onclick = function () {
    card = null; tx = null; said(''); render();
    try { elPick.scrollIntoView({ block: 'start', behavior: 'smooth' }); } catch (e) {}
  };

  /*
   * THE FILTER. Defaults to what can be minted, because with a hundred
   * Fighters "all of them" is not a useful first view. The search is on the
   * name the player gave it, lowercased on the server so this does no work
   * per keystroke beyond indexOf.
   */
  var filter = <?php echo json_encode($dm_first); ?>, search = '';
  function applyFilter() {
    var shown = 0;
    cards.forEach(function (c) {
      var ok = (filter === 'all' || c.dataset.group === filter)
            && (search === '' || (c.dataset.name || '').indexOf(search) !== -1);
      c.hidden = !ok;
      if (ok) shown++;
    });
    var none = document.getElementById('dm-empty');
    if (none) none.hidden = shown > 0;
  }
  document.querySelectorAll('.dm-chip').forEach(function (chip) {
    chip.onclick = function () {
      document.querySelectorAll('.dm-chip').forEach(function (c) { c.classList.remove('on'); });
      chip.classList.add('on');
      filter = chip.dataset.filter;
      applyFilter();
    };
  });
  /*
   * THE SAME FOUR AXES, DEFINED THE SAME WAY.
   *
   * Lifted from the roster's comparators rather than re-derived, because the
   * one bug this vocabulary has already had was "Deadliest" meaning POW alone
   * on one page and maxHp x power everywhere else. Might is hp x pow and is
   * computed from the two attributes already on the card -- a third attribute
   * carrying their product is a third thing that can disagree with them.
   */
  function snum(c, k) { var v = parseFloat(c.getAttribute('data-' + k)); return isNaN(v) ? 0 : v; }
  function stie(a, b) {
    return (snum(b, 'score') - snum(a, 'score')) || (snum(b, 'created') - snum(a, 'created'));
  }
  var ORDERS = {
    newest:    function (a, b) { return snum(b, 'created') - snum(a, 'created') || stie(a, b); },
    oldest:    function (a, b) { return snum(a, 'created') - snum(b, 'created') || stie(a, b); },
    rarest:    function (a, b) { return snum(b, 'score') - snum(a, 'score') || stie(a, b); },
    commonest: function (a, b) { return snum(a, 'score') - snum(b, 'score') || stie(a, b); },
    deadliest: function (a, b) {
      return (snum(b, 'hp') * snum(b, 'pow')) - (snum(a, 'hp') * snum(a, 'pow')) || stie(a, b);
    },
    toughest:  function (a, b) { return snum(b, 'hp') - snum(a, 'hp') || stie(a, b); },
    hardest:   function (a, b) { return snum(b, 'pow') - snum(a, 'pow') || stie(a, b); },
    name:      function (a, b) {
      return (a.dataset.name || '').localeCompare(b.dataset.name || '') || stie(a, b);
    }
  };

  var grid   = document.getElementById('dm-grid');
  var sortEl = document.getElementById('dm-sortby');
  var SORT_KEY = 'dhcmint.sort';

  function applySort() {
    if (!grid || !sortEl) return;
    var fn = ORDERS[sortEl.value] || ORDERS.newest;
    /* Sorted as a detached list and put back in one go: reordering in place
       is a reflow per card, and this runs over a hundred of them. */
    cards.slice().sort(fn).forEach(function (c) { grid.appendChild(c); });
  }

  if (sortEl) {
    /* The server hands them over ranked by what can be minted today, which is
       the right FIRST view -- so that stays the default until somebody
       chooses otherwise, and then their choice is what persists. */
    try {
      var saved = localStorage.getItem(SORT_KEY);
      if (saved && ORDERS[saved]) { sortEl.value = saved; applySort(); }
    } catch (e) {}
    sortEl.onchange = function () {
      try { localStorage.setItem(SORT_KEY, sortEl.value); } catch (e) {}
      applySort();
    };
  }

  var searchEl = document.getElementById('dm-search');
  if (searchEl) searchEl.oninput = function () {
    search = searchEl.value.trim().toLowerCase();
    /* A search is across everything -- hunting for a name you remember and
       being told it does not exist, because it was minted last week and the
       filter was on Ready, is the worst possible answer. */
    if (search !== '' && filter !== 'all') {
      document.querySelectorAll('.dm-chip').forEach(function (c) {
        c.classList.toggle('on', c.dataset.filter === 'all');
      });
      filter = 'all';
    }
    applyFilter();
  };
  applyFilter();

  /*
   * ARRIVING FROM A FIGHTER PANEL. ?fighter=<serial> chooses that one, which
   * also collapses the grid -- somebody who clicked Mint on a specific
   * Fighter has already chosen, and being dropped at the top of a grid of a
   * hundred and asked to find it again is the platform forgetting what they
   * just did.
   *
   * It goes through choose() rather than setting the card directly, so the
   * landing gets the same checks as a click: an unnamed Fighter says so here
   * instead of failing three steps later. The serial only ever finds a card
   * already on this page, and the page only draws this user's Fighters.
   */
  (function () {
    var want = (location.search.match(/[?&]fighter=(\d+)/) || [])[1];
    if (!want) return;
    var c = document.querySelector('.dm-f[data-serial="' + want + '"]');
    if (c) choose(c);
  })();

  /* --- the wallet ---------------------------------------------------- */

  function connect(k, done) {
    window.cardano[k].enable().then(function (a) {
      api = a; return api.getNetworkId();
    }).then(function (id) {
      if (id === 1 && NET === 'preprod') {
        api = null; done();
        return said('That wallet is on mainnet. Switch it to Testnet > Preprod and reload.', 'bad');
      }
      done();
      say('Wallet connected: ' + k);
      render();
      said('Connected to ' + k + '.', 'good');
    }).catch(function (e) {
      done();
      said('The wallet would not connect: ' + (e && e.message ? e.message : e), 'bad');
    });
  }

  /*
   * OPTIONAL, OFF BY DEFAULT, AND IT SAYS WHERE IT GOES.
   *
   * The price is one number for everybody, and some people would happily
   * give more -- mostly because the artist's share is what commissions the
   * next traits. Asking lets the price stay low without losing them, which
   * is the whole point: a tip is not a second price, it is the people who
   * want to fund more being allowed to.
   *
   * Three destinations because they are three different intentions, and
   * guessing on somebody's behalf is how a gift turns into a charge they did
   * not mean to make.
   */
  var tipUsd = 0, tipTo = 'artist';

  function tipUi() {
    var wrap = document.createElement('div');
    wrap.className = 'dm-tip';
    wrap.innerHTML =
        '<p class="dm-tip-h">Add something on top? <span>Optional</span></p>'
      + '<p class="dm-tip-why">The artist\u2019s share is what pays for the next traits. '
      + 'Anything extra goes straight through at the rate when you build.</p>'
      + '<div class="dm-tip-amt">'
      +   [0, 5, 10, 25, 50].map(function (n) {
            return '<button type="button" data-tip="' + n + '"'
                 + (n === 0 ? ' class="on"' : '') + '>'
                 + (n === 0 ? 'No thanks' : '$' + n) + '</button>';
          }).join('')
      + '</div>'
      + '<div class="dm-tip-to" hidden>'
      +   '<span>Send it to</span>'
      +   '<button type="button" data-to="artist" class="on">Maxingo</button>'
      +   '<button type="button" data-to="treasury">Skulliance</button>'
      +   '<button type="button" data-to="split">Split it ' + SHARE + '/' + (100 - SHARE) + '</button>'
      + '</div>';

    var amt = wrap.querySelector('.dm-tip-amt');
    var to  = wrap.querySelector('.dm-tip-to');
    amt.addEventListener('click', function (e) {
      var b = e.target.closest('button[data-tip]');
      if (!b) return;
      amt.querySelectorAll('button').forEach(function (o) { o.classList.remove('on'); });
      b.classList.add('on');
      tipUsd = parseFloat(b.dataset.tip) || 0;
      /* Where it goes is only a question once there is something to send. */
      to.hidden = tipUsd <= 0;
    });
    to.addEventListener('click', function (e) {
      var b = e.target.closest('button[data-to]');
      if (!b) return;
      to.querySelectorAll('button').forEach(function (o) { o.classList.remove('on'); });
      b.classList.add('on');
      tipTo = b.dataset.to;
    });
    return wrap;
  }

  function build(done) {
    say('--- building the transaction');
    /* The wallet read is first and is usually instant; the slow part is the
       server asking the chain for its current parameters. Both are inside the
       same budget, because the player does not care which half is slow. */
    working('Building the transaction. Your wallet is not being asked to sign anything yet.',
      Promise.all([api.getUtxos(), api.getChangeAddress()]).then(function (res) {
        return post('ajax/mint-build.php', {
          fighter_id: picked(), network: NET, change_address: res[1], utxos: res[0] || [],
          tip_usd: tipUsd, tip_to: tipTo });
      }),
      60000,
      'The chain did not answer in time. Nothing has been charged and nothing is on chain '
    + '- press Build again.'
    ).then(function (d) {
      done();
      if (!d.ok) return said('No: ' + (d.error || 'could not build'), 'bad');
      tx = d.transaction;
      if (!d.price_usd) say('Ready to sign.', { network_fee: d.fee_ada + ' ADA' });
      else say('Ready to sign.', { cost: '$' + d.price_usd + ' (' + d.price_ada + ' ADA)',
                                   network_fee: d.fee_ada + ' ADA' });
      /*
       * SAY WHY IT IS CHEAPER, ITEM BY ITEM. A discount nobody can see the
       * reasoning for reads as an arbitrary number -- and "5% for your first
       * Diamond Skull, 1% for each after" is the part that makes somebody
       * want a third.
       */
      if (d.discount && d.discount.percent > 0) {
        /* Capped, the per-part figures are not what applied -- twelve
           Diamond Skulls read as 60% against a 25% discount. Named without
           numbers in that case; itemised in full when every figure is real. */
        if (d.discount.capped) {
          /* The raw total is deliberately not named: "these come to 80%,
             capped at 25%" reads as being denied 55 points, which turns the
             most generous outcome on the platform into a takeaway. */
          say('You saved ' + d.discount.percent + '% as a holder - the maximum, '
            + 'and you clear it several times over:\n  '
            + (d.discount.parts || []).map(function (p) { return p.label; }).join(', '));
        } else {
          say('You saved ' + d.discount.percent + '% as a holder:\n'
            + (d.discount.parts || []).map(function (p) {
                return '  ' + p.label + ': ' + p.percent + '%';
              }).join('\n'));
        }
      }
      render();
      /* The price is said in both currencies, because they think in ADA and
         it is set in dollars -- one without the other is a number they
         cannot check against their own wallet. */
      /* The tip is named separately in the confirmation, because somebody
         should be able to see that the extra they chose is actually in the
         number they are about to sign. */
      var tipNote = d.tip_usd > 0
        ? '  Includes your $' + d.tip_usd + ' to '
          + (d.tip_to === 'treasury' ? 'Skulliance'
             : d.tip_to === 'split' ? 'both' : 'Maxingo') + '.'
        : '';
      said(d.price_usd || d.tip_usd
             ? 'Ready to sign: $' + (d.price_usd + d.tip_usd).toFixed(2)
               + ' (' + d.price_ada + ' ADA), plus ' + d.fee_ada + ' ADA network fee.' + tipNote
             : 'Ready to sign. Network fee ' + d.fee_ada + (TESTNET ? ' tADA.' : ' ADA.'), 'good');
    }).catch(function (e) { done(); said('Wallet problem: ' + (e && e.message ? e.message : e), 'bad'); });
  }

  /*
   * THE UPDATE: re-render, re-pin, rewrite the datum, in three calls that
   * mirror the mint's own prepare/build/sign.
   *
   * The player signs because they hold the (222) token and the transaction
   * spends from their wallet to pay for it. We sign too, with the policy key,
   * because the (100) reference token lives at an address only we can spend
   * -- which is exactly the arrangement that makes updating possible at all,
   * and why mint-update-submit.php keeps the transaction server-side rather
   * than trusting whatever the browser hands back.
   */
  function updateToken(done) {
    say('--- re-rendering and rebuilding the datum');
    /*
     * THE WALLET'S UTxOs AND CHANGE ADDRESS, same as a mint.
     *
     * An update is an ordinary transaction that the player pays for: it
     * spends the reference token and recreates it, and the fee and the
     * min-ADA come out of their wallet. This posted only the fighter id, so
     * the server had nothing to build from and answered "your wallet reported
     * nothing to spend" -- which reads as an empty wallet and was nothing of
     * the sort. admin-mint-rehearsal.php had always passed both; this did not
     * mirror it.
     */
    working('Re-rendering the artwork and rebuilding what the token says.',
      Promise.all([api.getUtxos(), api.getChangeAddress()]).then(function (res) {
        return post('ajax/mint-update.php', {
          fighter_id: picked(), network: NET, change_address: res[1], utxos: res[0] || [] });
      }),
      120000,
      'That is taking longer than it should. Your token is untouched and still says what '
    + 'it said before - press Update again.')
      .then(function (d) {
        if (!d.ok) { done(); return said('No: ' + (d.error || 'could not build the update'), 'bad'); }
        say('Update built.', { image: d.image_cid, traits_changed: d.traits_changed });
        said('Your wallet is asking you to sign the update.');
        return api.signTx(d.transaction, true).then(function (witness) {
          return post('ajax/mint-update-submit.php',
                      { fighter_id: picked(), network: NET, witness: witness });
        }).then(function (r) {
          done();
          if (!r.ok) return said('No: ' + (r.error || 'could not submit the update'), 'bad');
          say('UPDATE SENT. Transaction ' + r.tx_hash);
          /* The datum is current again, so the Fighter stops owing one. */
          card.dataset.stale = '0';
          render();
          said('Updated. The token now describes this build - it can take a minute to '
             + 'show in your wallet.', 'good');
        });
      })
      .catch(function (e) { done(); said('Wallet problem: ' + (e && e.message ? e.message : e), 'bad'); });
  }

  function sign(done) {
    say('--- your wallet will ask you to sign');
    said('Your wallet is asking you to sign.');
    api.signTx(tx, true).then(function (witness) {
      say('Signed. Sending it to the chain.');
      said('Signed. Sending it to the chain.');
      return post('ajax/mint-submit.php', { fighter_id: picked(), network: NET, witness: witness });
    }).then(function (d) {
      done();
      if (!d.ok) { say('No: ' + (d.error || 'could not submit')); return said('No: ' + (d.error || 'could not submit'), 'bad'); }
      say('SENT. Transaction ' + d.tx_hash);
      tx = null;
      card.dataset.state = 'submitted';
      card.dataset.tx = d.tx_hash || '';
      render();
      /* "Sent", not "minted" -- and then watch for the block that makes the
         second word true. */
      mintPending(String(d.tx_hash || ''));
      watchForBlock(String(d.tx_hash || ''));
    }).catch(function (e) { done(); said('Wallet problem: ' + (e && e.message ? e.message : e), 'bad'); });
  }

  render();
  /* And keep looking: the first draw is only as good as what had loaded
     by the time it ran. */
  watchWallets();

  /*
   * THE OVERLAY IS BUILT ONCE AND REUSED, and it is created from script
   * rather than sitting in the page because it is meaningless until a
   * transaction exists -- a dialog in the markup is a dialog that shows up in
   * a screen reader's list of regions on a page where nothing has happened.
   */
  var doneEl = null;
  function doneOverlay() {
    if (doneEl) return doneEl;
    doneEl = document.createElement('div');
    doneEl.id = 'dm-done';
    doneEl.setAttribute('role', 'dialog');
    doneEl.setAttribute('aria-modal', 'true');
    doneEl.setAttribute('aria-labelledby', 'dm-done-h');
    doneEl.innerHTML =
        '<canvas id="dm-spark"></canvas>'
      + '<div class="box">'
      +   '<div class="art"><div class="ring"></div><div class="sweep"></div></div>'
      +   '<h3 id="dm-done-h"></h3>'
      +   '<p class="sub"></p>'
      +   '<p class="idt"></p>'
      +   '<div class="acts">'
      +     '<a class="share" href="#" target="_blank" rel="noopener">\uD835\uDD4F Share</a>'
      +     '<a class="scan" href="#" target="_blank" rel="noopener">View on Cardanoscan</a>'
      +     '<button type="button" class="shut">Close</button>'
      +   '</div>'
      + '</div>';
    document.body.appendChild(doneEl);
    doneEl.querySelector('.shut').onclick = function () { doneEl.classList.remove('on'); };
    /*
     * CLOSE IS THE ONLY WAY OUT, AND ESCAPE IS DELIBERATELY NOT ONE.
     *
     * It had an Escape handler on the usual reasoning -- celebratory, nothing
     * pending behind it, do not trap anyone. That was wrong about what this
     * screen holds. Escape is also what you press to dismiss a wallet popup,
     * and the press that closes Lace lands on this page a moment later; the
     * owner lost the screen that way mid-share.
     *
     * What goes with it is not decoration. The transaction hash, the
     * Cardanoscan link and the Share button exist nowhere else at that
     * moment, and the minute after a mint is the only minute anybody wants to
     * post it. A big, obvious Close button is enough of an exit for a panel
     * that blocks nothing.
     */
    return doneEl;
  }

  /*
   * THE ART COMES FROM THE CARD THEY PICKED. Cloned, so the overlay shows the
   * exact Fighter at the exact layer order the page already drew -- no second
   * render, no gateway, nothing that can be slow at the one moment that must
   * not be.
   */
  function showArt(el) {
    /*
     * FROM THE CARD WE ARE HOLDING, not from a class on it.
     *
     * This queried '.dm-f.sel .dm-art' and the rewrite that collapsed the
     * grid stopped setting that class -- so the query found nothing, the
     * guard below returned early, and the confirmation screen showed an EMPTY
     * FRAME at the one moment the artwork is the entire point. Reported from
     * a real mint.
     *
     * `card` is the element itself. A reference cannot fall out of step with
     * a class name.
     */
    cloneArt(card ? card.querySelector('.dm-art') : null, el.querySelector('.art'));
  }

  /* Waiting on a block. Honest about which of the two facts is true. */
  function mintPending(hash) {
    var el = doneOverlay();
    el.classList.remove('landed');
    showArt(el);
    el.querySelector('h3').textContent = 'Sent to the chain';
    el.querySelector('.sub').textContent =
      'Your wallet signed it and a node accepted it. Now we wait for a block - '
      + 'usually under a minute. Leave this open.';
    el.querySelector('.idt').innerHTML = 'TX <b>' + esc(hash.slice(0, 20)) + '...</b>';
    var scan = el.querySelector('.scan');
    scan.href = SCAN + hash;
    el.classList.add('on');
  }

  /* And the moment it is real. */
  function mintLanded(d) {
    var el = doneOverlay();
    showArt(el);
    var nm = (card && card.querySelector('.nm').textContent) || 'Your Fighter';
    el.querySelector('h3').textContent = 'It is on the blockchain';
    el.querySelector('.sub').textContent =
      nm + ' is minted. The token is in your wallet now - yours to keep, to trade, '
      + 'or to sell.'
      + (TESTNET ? ' This is the test network, so it cost nothing and is worth nothing.' : '');
    el.querySelector('.idt').innerHTML =
        (d.asset_name ? 'ASSET <b>' + esc(d.asset_name) + '</b><br>' : '')
      + 'TX <b>' + esc(String(d.tx_hash || '').slice(0, 20)) + '...</b>';
    el.querySelector('.scan').href = SCAN + (d.tx_hash || '');
    el.classList.add('on', 'landed');
    shareOn(el, nm);
    sparks(el);
    realArt(el, d.image_cid);
  }

  /*
   * SHARE IT, AT THE ONLY MOMENT ANYONE WILL.
   *
   * The minute somebody has minted is the minute they want to show it. An
   * hour later nobody goes looking for a share button.
   *
   * THE LINK IS THE GALLERY PAGE FOR THAT FIGHTER, not this one. That page
   * already renders a 1200x630 card for crawlers, so X unfurls the artwork;
   * a link to the mint page would unfurl nothing, and a post about an NFT
   * with no picture is a post nobody stops on. It is also a page a stranger
   * can open, where this one would send them to a login.
   *
   * THE TESTNET WORDING IS DIFFERENT, DELIBERATELY. Boasting about owning
   * something free and worthless is a claim the poster has to live with;
   * boasting about testing it first is true, is the thing worth saying out
   * loud right now, and still carries the artwork.
   */
  function shareOn(el, nm) {
    var a = el.querySelector('.share');
    if (!a) return;
    var serial = card ? card.dataset.serial : '';
    if (!serial) { a.hidden = true; return; }
    a.hidden = false;
    a.href = shareUrl(nm, serial);

    /*
     * WARM THE CARD NOW, not when X asks for it. dhc-card.php renders on
     * demand the first time -- a full composite, then the 1200x630 crop, then
     * a disk write, which is seconds. X's crawler fetches once, shortly after
     * the composer opens, and if it does not get an answer quickly it shows
     * no card AND caches that nothing for the URL, so the next person to open
     * the same link sees no card either. One throwaway fetch here means the
     * file is on disk before the crawler arrives.
     */
    var warm = new Image();
    warm.src = 'dhc-card.php?serial=' + serial;
  }

  /*
   * THEN SWAP IN THE ACTUAL MINTED PICTURE.
   *
   * The clone is the 250px web art: the right Fighter, drawn from a different
   * set of files. The token points at a 2500px render whose torso plates are
   * stamped into the masters, so the two are not pixel-for-pixel the same
   * image -- and this screen is the one saying "this is what you own".
   *
   * So: the clone appears instantly and the real one replaces it WHEN AND IF
   * it arrives. No spinner, no layout shift, no grey box. A gateway having a
   * slow night costs the player nothing, because what is already on screen is
   * the same Fighter.
   */
  function realArt(el, cid) {
    if (!cid) return;
    var img = new Image();
    img.onload = function () {
      var art = el.querySelector('.art');
      if (!art || !el.classList.contains('on')) return;
      art.querySelectorAll('img').forEach(function (i) { i.remove(); });
      img.style.cssText = 'position:absolute;inset:0;width:100%;height:100%';
      art.appendChild(img);
    };
    img.src = GATEWAY + encodeURIComponent(cid);
  }

  function esc(t) {
    return String(t).replace(/[&<>"]/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c];
    });
  }

  /*
   * SPARKS. Thrown from behind the art, falling with a little gravity, over
   * in a second and a half. Deliberately short: a celebration that outstays
   * its welcome is one people start clicking through.
   */
  function sparks(el) {
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    var cv = el.querySelector('#dm-spark'), ctx = cv.getContext && cv.getContext('2d');
    if (!ctx) return;
    var dpr = Math.min(window.devicePixelRatio || 1, 2);
    cv.width = cv.clientWidth * dpr; cv.height = cv.clientHeight * dpr;
    ctx.scale(dpr, dpr);
    var w = cv.clientWidth, h = cv.clientHeight, parts = [], i;
    var box = el.querySelector('.art').getBoundingClientRect();
    var ox = box.left + box.width / 2, oy = box.top + box.height / 2;
    for (i = 0; i < 70; i++) {
      var a = Math.random() * Math.PI * 2, sp = 2.4 + Math.random() * 5.6;
      parts.push({ x: ox, y: oy, vx: Math.cos(a) * sp, vy: Math.sin(a) * sp - 1.6,
                   life: 1, r: 1 + Math.random() * 2.2,
                   c: Math.random() < 0.22 ? '255,255,255' : '0,200,160' });
    }
    /*
     * t0 STARTS NULL, NOT 0, and the loop is entered through
     * requestAnimationFrame rather than by calling frame(0).
     *
     * The first version did both the other way: frame(0) ran with ts = 0, so
     * `if (!t0) t0 = ts` left t0 at 0 -- still falsy -- and the NEXT frame
     * arrived with a real document timestamp in the hundreds of thousands.
     * ts - t0 blew past the 2600ms budget on frame two and the whole
     * celebration was a single frame that vanished.
     */
    var t0 = null;
    requestAnimationFrame(function frame(ts) {
      if (t0 === null) t0 = ts;
      ctx.clearRect(0, 0, w, h);
      var alive = 0;
      for (i = 0; i < parts.length; i++) {
        var p = parts[i];
        if (p.life <= 0) continue;
        alive++;
        p.x += p.vx; p.y += p.vy; p.vy += 0.16; p.vx *= 0.99; p.life -= 0.016;
        ctx.fillStyle = 'rgba(' + p.c + ',' + Math.max(p.life, 0).toFixed(3) + ')';
        ctx.beginPath(); ctx.arc(p.x, p.y, p.r, 0, Math.PI * 2); ctx.fill();
      }
      if (alive && ts - t0 < 2600) requestAnimationFrame(frame);
      else ctx.clearRect(0, 0, w, h);
    });
  }

  /*
   * WATCHING FOR THE BLOCK. Every five seconds for three minutes, then it
   * stops and says so rather than spinning forever -- a ring that never
   * resolves is worse than a sentence admitting we lost track of it. The row
   * is still 'submitted' either way and the hourly sweep will catch it, which
   * is what the message says.
   */
  /*
   * SAY WHAT IS HAPPENING, NOT MERELY THAT SOMETHING IS.
   *
   * A ring going round for two minutes tells the player nothing and starts to
   * read as a hang -- which is how the build came to be reported as stalled.
   * Every poll is a real event with a real answer, so each one is reported:
   * who was asked, what they said, how long it has been. It holds attention
   * because it is TRUE rather than decorated, and somebody watching comes
   * away knowing roughly how Cardano settles.
   */
  function watchSay(el, line) {
    var p = el && el.querySelector('.sub');
    if (p) p.textContent = line;
  }

  function watchForBlock(hash) {
    var tries = 0, t0 = Date.now(), el = doneOverlay();
    var since = function () { return Math.round((Date.now() - t0) / 1000) + 's'; };

    (function tick() {
      watchSay(el, 'Asking Koios whether it is in a block yet\u2026  (' + since() + ')');
      /*
       * picked(), NOT picked. It became a function when the stepper was
       * rewritten and this one call site kept passing the function itself --
       * which URLSearchParams happily stringified into its own source code.
       * The server read fighter_id as 0, answered "no such Fighter", and the
       * watcher retried that for three minutes while the transaction sat on
       * chain with six confirmations. Reported as a mint stuck on "Sent".
       */
      post('ajax/mint-status.php', { fighter_id: picked(), network: NET })
        .then(function (d) {
          if (d.state === 'confirmed') {
            say('CONFIRMED - it is in a block.');
            if (!d.tx_hash) d.tx_hash = hash;
            mintLanded(d);
            return;
          }
          /* The server passes back the chain's own confirmation count, so
             this reports what Koios said rather than guessing. */
          var conf = (d && typeof d.confirmations === 'number') ? d.confirmations : 0;
          if (d && d.error) say('status: ' + d.error);
          watchSay(el, conf > 0
            ? 'Koios sees it: ' + conf + ' confirmation' + (conf === 1 ? '' : 's')
              + '. Finishing up\u2026'
            : 'Koios answered: not in a block yet. Asking again in five seconds.  ('
              + since() + ')');
          if (++tries >= 36) {
            say('Still not in a block after three minutes. The transaction was accepted, '
              + 'so it is almost certainly fine - this page just stopped watching.');
            var el = doneOverlay();
            el.querySelector('.sub').textContent =
              'Still waiting after three minutes. The transaction was accepted, so it is '
              + 'almost certainly on its way; check Cardanoscan, or come back to this page.';
            return;
          }
          setTimeout(tick, 5000);
        })
        .catch(function () { if (++tries < 36) setTimeout(tick, 5000); });
    })();
  }

}());
</script>
</html>
