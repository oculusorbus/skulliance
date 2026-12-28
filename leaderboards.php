<?php
include 'db.php';
include 'webhooks.php';
include 'skulliance.php';
// Tell nginx not to buffer — lets the loader flush to the browser before heavy queries run
header('X-Accel-Buffering: no');
include 'header.php';
?>
<style>
#lb-loader {
	position: fixed; inset: 0;
	background: #07111d;
	z-index: 9999;
	display: flex; flex-direction: column;
	align-items: center; justify-content: center; gap: 20px;
	transition: opacity 0.5s ease;
}
#lb-loader.fade-out { opacity: 0; pointer-events: none; }
@keyframes lb-bar { to { width: 90%; } }
.lb-loader-bar-wrap { width: 200px; height: 3px; background: rgba(255,255,255,.08); border-radius: 2px; overflow: hidden; }
.lb-loader-bar      { height: 100%; background: #00c8a0; width: 0%; animation: lb-bar 12s ease-out forwards; }
.lb-loader-text     { font-size: .78rem; color: rgba(255,255,255,.35); letter-spacing: .1em; text-transform: uppercase; }
</style>
<div id="lb-loader">
	<div style="font-size:3rem;">&#x1F3C6;</div>
	<div class="lb-loader-bar-wrap"><div class="lb-loader-bar"></div></div>
	<div class="lb-loader-text">Loading Leaderboard</div>
</div>
<?php if (ob_get_level() > 0) { ob_flush(); flush(); } ?>
<style>
/* overflow:hidden (not clip) creates a BFC that fully contains negative-margin children */
.podium-bleed-clip { overflow: hidden; }
@keyframes podium-user-glow {
  0%, 100% { box-shadow: 0 0 4px 2px rgba(0,200,160,0.15); }
  50%       { box-shadow: 0 0 22px 7px rgba(0,200,160,0.75); }
}
@keyframes podium-rise {
  from { transform: scaleY(0); transform-origin: bottom; }
  to   { transform: scaleY(1); transform-origin: bottom; }
}
@keyframes podium-fade-in {
  from { opacity: 0; transform: translateY(12px); }
  to   { opacity: 1; transform: translateY(0); }
}
.podium-wrap {
  display: flex;
  justify-content: center;
  align-items: flex-end;
  gap: 6px;
  margin: 20px 0 0;
}
@media (max-width: 700px) {
  /* Cancel full-bleed negative margins — match the 700px overflow:hidden breakpoint on #filtered-content */
  /* Reduce side padding: the 10px base was never overridden and was the main source of overflow */
  .podium-section { margin-left: 0; margin-right: 0; border-radius: 8px; padding-left: 2px; padding-right: 2px; }
  /* Slots: fluid flex so they share available space; strip excess slot padding */
  .podium-wrap { justify-content: center; gap: 3px; max-width: 100%; overflow: hidden; padding-bottom: 4px; }
  .podium-slot { width: auto; flex: 1 1 0; min-width: 0; max-width: 110px; padding: 6px 2px 0; }
  /* Compact avatars */
  .podium-rank-1 .podium-avatar { width: 52px; height: 52px; margin-bottom: 4px; }
  .podium-avatar { width: 40px; height: 40px; margin-bottom: 4px; }
  /* Name: clamp to slot width */
  .podium-name { max-width: 100%; font-size: 0.68rem; }
  .podium-rank-1 .podium-name { font-size: 0.75rem; }
  /* Medal: slightly smaller */
  .podium-medal { font-size: 1.2rem; margin-bottom: 2px; }
  /* Score: tighten */
  .podium-score { font-size: 0.62rem; margin-bottom: 4px; }
}
.podium-slot {
  display: flex;
  flex-direction: column;
  align-items: center;
  width: 130px;
}
.podium-medal { font-size: 1.6rem; margin-bottom: 4px; line-height: 1; }
.podium-avatar {
  width: 68px; height: 68px;
  border-radius: 50%;
  border: 3px solid #888;
  object-fit: cover;
  margin-bottom: 7px;
  transition: transform 0.2s;
}
.podium-avatar:hover { transform: scale(1.08); }
.podium-rank-1 .podium-avatar { width: 84px; height: 84px; border-color: #FFD700; box-shadow: 0 0 18px rgba(255,215,0,0.45); }
.podium-rank-2 .podium-avatar { border-color: #C0C0C0; box-shadow: 0 0 10px rgba(192,192,192,0.3); }
.podium-rank-3 .podium-avatar { border-color: #CD7F32; box-shadow: 0 0 10px rgba(205,127,50,0.3); }
.podium-name {
  font-size: 0.82rem; font-weight: bold;
  text-decoration: none;
  margin-bottom: 3px; text-align: center;
  max-width: 120px;
  overflow: hidden; text-overflow: ellipsis; white-space: nowrap;
  display: block;
}
.podium-rank-1 .podium-name { color: #FFD700; font-size: 0.92rem; }
.podium-rank-2 .podium-name { color: #C0C0C0; }
.podium-rank-3 .podium-name { color: #CD7F32; }
.podium-score { font-size: 0.72rem; color: rgba(255,255,255,0.5); margin-bottom: 8px; text-align: center; }
.podium-platform {
  width: 100%; border-radius: 4px 4px 0 0;
  display: flex; align-items: center; justify-content: center;
}
.podium-rank-1 .podium-platform { height: 100px; background: linear-gradient(180deg,rgba(255,215,0,0.22) 0%,rgba(255,215,0,0.06) 100%); border-top: 3px solid #FFD700; }
.podium-rank-2 .podium-platform { height: 70px;  background: linear-gradient(180deg,rgba(192,192,192,0.22) 0%,rgba(192,192,192,0.06) 100%); border-top: 3px solid #C0C0C0; }
.podium-rank-3 .podium-platform { height: 50px;  background: linear-gradient(180deg,rgba(205,127,50,0.22) 0%,rgba(205,127,50,0.06) 100%); border-top: 3px solid #CD7F32; }
.podium-rank-num { font-size: 1.3rem; font-weight: bold; opacity: 0.45; }
.podium-rank-1 .podium-rank-num { color: #FFD700; opacity: 0.6; }
.podium-rank-2 .podium-rank-num { color: #C0C0C0; }
.podium-rank-3 .podium-rank-num { color: #CD7F32; }
.podium-section {
  position: relative;
  padding: 16px 10px 0;
  margin-bottom: 20px;
  border-radius: 0;
  margin-left: calc(-50vw + 50%);
  margin-right: calc(-50vw + 50%);
}
.podium-section.has-theme {
  background-size: cover;
  background-position: center;
  background-attachment: fixed;
}
.podium-section.has-theme::before {
  content: '';
  position: absolute;
  inset: 0;
  background: rgba(0,0,0,0.65);
  pointer-events: none;
  z-index: 0;
}
.podium-section > * { position: relative; z-index: 1; }
.podium-slot {
  background: #1a1a1a;
  border-radius: 8px 8px 0 0;
  padding: 8px 4px 0;
}

/* ---- Leaderboard hub -------------------------------------------------- */
/* Card grid shown when no specific board is selected. Champions come from
   the leaderboard_snapshots table (see refreshLeaderboardSnapshots in
   db.php) rather than being computed here -- rendering 16 live boards on one
   page would mean running every ranking query in the platform per view. */
/* Three bands, each with its own accent (--lb-accent, set per section in
   renderLeaderboardHub). Generous space BETWEEN sections and tight space
   within: that contrast is what separates the groups, rather than more
   lines and borders. */
.lb-hub-section { margin-bottom: 40px; }
.lb-hub-group {
  margin: 0 0 14px;
  font-size: 0.9rem;
  font-weight: bold;
  letter-spacing: 0.16em;
  text-transform: uppercase;
  color: rgba(255,255,255,0.85);
  border-bottom: 2px solid var(--lb-accent, #00c8a0);
  padding-bottom: 8px;
}
.lb-hub-grid {
  display: grid;
  /* auto-fit + minmax rather than fixed columns: the grid reflows from four
     across down to one on a phone with no breakpoints to maintain. */
  grid-template-columns: repeat(auto-fit, minmax(230px, 1fr));
  gap: 14px;
  align-items: stretch;   /* every card in a row the same height */
}
/* Sections that want a deliberate column count instead of auto-fit. Companion
   Games is exactly two boards and reads as a pair rather than two tiles
   trailing off the end of a wide row. minmax(0,1fr) not 1fr, so a long
   champion name can't push a column wider than its share. Collapses to one
   column on a phone, same as the auto-fit grid does. */
.lb-hub-grid--cols-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
@media (max-width: 560px) {
  .lb-hub-grid--cols-2 { grid-template-columns: 1fr; }
}

/* The card is a DIV (period links live inside it, and an <a> cannot nest an
   <a>). Column flex so the champion row can be pushed to the bottom and the
   footer always sits flush, which is what stops rows looking ragged when one
   board has no leader yet. */
.lb-card {
  display: flex;
  flex-direction: column;
  background: #0d1e30;
  border: 1px solid rgba(255,255,255,0.06);
  border-top: 2px solid var(--lb-accent, #00c8a0);
  border-radius: 8px;
  overflow: hidden;
  transition: border-color 0.15s ease, transform 0.15s ease, background-color 0.15s ease;
}
.lb-card:hover { background: #10263c; transform: translateY(-2px); }
.lb-card-main {
  display: flex;
  flex-direction: column;
  flex: 1;                /* fills the card so the whole tile is clickable */
  padding: 14px 14px 10px;
  text-decoration: none;
  color: inherit;
}
.lb-card-head { display: flex; align-items: center; gap: 9px; }
.lb-card-icon { font-size: 1.5rem; line-height: 1; }
.lb-card-title { font-weight: bold; font-size: 1rem; }

/* The champion is the reason anyone looks at this page, so it gets the
   weight the blurb used to take: pushed to the bottom of the card, bigger
   avatar, score in the accent colour. */
.lb-card-champ {
  display: flex; align-items: center; gap: 9px;
  margin-top: auto; padding-top: 14px;
  font-size: 0.82rem;
}
.lb-card-champ img {
  width: 34px; height: 34px; border-radius: 50%;
  border: 2px solid #FFD700; object-fit: cover; flex-shrink: 0;
}
.lb-card-name  { font-weight: bold; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }
.lb-card-score { margin-left: auto; color: var(--lb-accent, #00c8a0); white-space: nowrap; font-weight: bold; }
.lb-card-empty { color: rgba(255,255,255,0.28); font-style: italic; padding-bottom: 4px; }

/* Period links as a proper card footer -- contained, not a dangling tail.
   Always rendered, even for one-period boards, so card heights match. */
.lb-card-periods {
  display: flex; gap: 14px;
  padding: 9px 14px;
  background: rgba(0,0,0,0.22);
  border-top: 1px solid rgba(255,255,255,0.05);
  font-size: 0.7rem;
}
.lb-card-periods a { color: rgba(255,255,255,0.4); text-decoration: none; }
.lb-card-periods a:hover { color: var(--lb-accent, #00c8a0); }
/* Back-to-hub link, shown on every board page. The only route back now that
   the dropdown no longer lists boards. */
.lb-back {
  display: inline-block;
  margin: 0 0 14px;
  font-size: 0.78rem;
  letter-spacing: 0.06em;
  text-transform: uppercase;
  color: rgba(255,255,255,0.45);
  text-decoration: none;
}
.lb-back:hover { color: #00c8a0; }
/* Back-link left, period switcher right, on one line. They wrap onto two on
   a phone rather than squeezing, because the periods are the control you
   came for and must not shrink to fit beside the way out. */
.lb-subhead {
  /* relative + a z-index so nothing pulled up from the panel below can
     paint over the controls again. */
  position: relative; z-index: 1;
  display: flex; align-items: center; gap: 10px 18px; flex-wrap: wrap;
  margin: 0 0 14px;
}
.lb-subhead .lb-back { margin: 0; }
/* NOT margin-left:auto. Pushed right, this landed on top of #filter-nfts
   -- the Find a Project control, which flexbox.css pulls UP 35px and
   right-aligns, so the far right of this row was already occupied. The
   toggle rendered perfectly and sat underneath a <select>, which is why it
   was reachable on a phone (where the pair stack) and invisible on a
   desktop. It reads better here anyway, next to the way back. */
.lb-periods { display: flex; gap: 2px; flex-wrap: wrap; }
.lb-period {
  font-size: 0.72rem; letter-spacing: 0.06em; text-transform: uppercase;
  padding: 5px 11px; text-decoration: none;
  color: rgba(255,255,255,0.45);
  border: 1px solid rgba(255,255,255,0.12);
  border-radius: 0;
}
.lb-period + .lb-period { border-left: 0; }
a.lb-period:hover { color: #e8eaed; background: rgba(0,200,160,0.08); }
.lb-period.on {
  color: #07111d; background: #00c8a0; border-color: #00c8a0; font-weight: bold;
}
/* The two pickers take the right-hand end of the row. */
.lb-picks { margin-left: auto; display: flex; align-items: center; gap: 8px 18px;
  flex-wrap: wrap; }
.lb-pick { display: flex; align-items: center; gap: 8px; }
/* filterLeaderboard() emits a hidden form alongside its label; without this
   it is a zero-size flex ITEM and still collects the row's 18px gap. */
#filterLeaderboardForm { display: none; }
.lb-pick span { font-size: 0.72rem; letter-spacing: 0.06em; text-transform: uppercase;
  color: rgba(255,255,255,0.45); white-space: nowrap; }
/* ONE RULE FOR BOTH. #filterLeaderboard arrives from flexbox.css at 190px
   wide, 30px tall, 20px bold with an 8px radius -- nothing like the board
   picker beside it, which is what made the pair look unrelated. The id
   beats the class, so it is named here rather than relying on .lb-pick
   select alone. */
.lb-pick select,
.lb-pick select#filterLeaderboard { width: auto; min-width: 170px; max-width: 260px;
  margin: 0; font-size: 0.78rem; font-weight: normal; padding: 5px 10px;
  border-radius: 0; height: auto; background-color: #0a1929; color: #e8eaed;
  border: 1px solid rgba(0,200,160,0.18); font-family: inherit; }
/* THE TWO NUDGES THIS PAGE INHERITS. flexbox.css pulls #filtered-content up
   40px and #filter-nfts a further 35 -- tuned for a page whose <h2> sat
   alone above the panel, and shared with store, my-nfts, showcase and
   collections, so they cannot be changed there. With a real subhead row
   between the heading and the panel they drag the whole board up over it:
   measured, the content began 26px ABOVE the bottom of the subhead. Zeroed
   here, the panel sits 14px below it, which is the subhead's own margin. */
#filtered-content { top: 0; }
#filter-nfts { top: 0; }
@media (max-width: 560px) {
  .lb-periods { width: 100%; }
  .lb-period { flex: 1; text-align: center; }
  /* Stacked, each on its own full-width row, so the two read as a pair
     rather than one wrapping awkwardly under the other. */
  .lb-picks { margin-left: 0; width: 100%; }
  .lb-pick { width: 100%; }
  .lb-pick select,
  .lb-pick select#filterLeaderboard { flex: 1; min-width: 0; max-width: none; }
}
.lb-hub-note  { font-size: 0.8rem; color: rgba(255,255,255,0.5); }
.lb-hub-note a { color: #00c8a0; }
.lb-hub-stamp { margin-top: 26px; font-size: 0.68rem; color: rgba(255,255,255,0.25); text-align: center; }
</style>

<?php
// $fallback_image: a direct image URL used when no realm/project theme
// resolves. Drop Ship and Oculus Lounge leaders are frequently players who
// predate Skulliance and have no realm at all, so their podium would render
// on a flat background -- these boards pass their own game art instead.
// Only consulted when the theme lookup comes back empty, so a leader who DOES
// have a realm still gets their own theme.
function renderPodium($top3, $conn=null, $override_theme_id=null, $fallback_image=null){
  if(!$top3 || count($top3) < 2) return;
  $medals  = ['🥇','🥈','🥉'];
  $ranks   = [1,2,3];
  // rise delays: gold first, silver second, bronze third
  $delays  = [0.1, 0.4, 0.7]; // indexed by $pos (1st=0, 2nd=1, 3rd=2)
  $me = isset($_SESSION['userData']['username']) ? $_SESSION['userData']['username'] : '';

  $is_faction = !empty($top3[0]['faction']);

  // Background: project override first, then faction project, then gold user's realm theme
  $gold_theme_id = $override_theme_id;
  if(!$gold_theme_id){
    if($is_faction){
      $gold_theme_id = $top3[0]['project_id'];
    } else if($conn && !empty($top3[0]['username'])){
      $gn = mysqli_real_escape_string($conn, $top3[0]['username']);
      $tr = $conn->query("SELECT theme_id FROM realms INNER JOIN users ON users.id = realms.user_id WHERE users.username = '".$gn."' AND realms.active = 1 LIMIT 1");
      if($tr && $tr->num_rows > 0) $gold_theme_id = $tr->fetch_assoc()['theme_id'];
    }
  }
  // Display order: 2nd (left), 1st (center), 3rd (right)
  $display = [1, 0, 2];
  // Theme wins; the game art is only a fallback for boards that pass one.
  $bg_url = $gold_theme_id
    ? 'images/themes/'.intval($gold_theme_id).'.jpg'
    : ($fallback_image ?: '');
  $section_class = 'podium-section' . ($bg_url ? ' has-theme' : '');
  $section_style = $bg_url ? ' style="background-image:url(\''.htmlspecialchars($bg_url, ENT_QUOTES).'\')"' : '';
  echo '<div class="'.$section_class.'"'.$section_style.'>';
  echo '<div class="podium-wrap">';
  foreach($display as $pos){
    if(!isset($top3[$pos])) continue;
    $u     = $top3[$pos];
    $rank  = $ranks[$pos];
    $delay = $delays[$pos];
    $fade_in     = 'podium-fade-in 0.5s ease '.($delay + 0.3).'s both';
    $above_style = 'animation: '.$fade_in.';';
    $platform_style = 'animation: podium-rise 0.6s cubic-bezier(0.34,1.56,0.64,1) '.$delay.'s both;';
    echo '<div class="podium-slot podium-rank-'.$rank.'">';
    echo   '<div class="podium-medal" style="'.$above_style.'">'.$medals[$pos].'</div>';
    if($is_faction){
      echo '<img class="podium-avatar" src="icons/'.strtolower(htmlspecialchars($u['currency'])).'.png" onerror="this.src=\'icons/skull.png\'" alt="" style="'.$above_style.';border-radius:0;border:none;box-shadow:none;background:none;">';
      echo '<span class="podium-name" style="'.$above_style.'">'.htmlspecialchars($u['project_name']).'</span>';
    } else {
      $prof = 'profile.php?username='.urlencode($u['username']);
      /* avatar_url() validates the row and falls back to the placeholder
         itself, so the ternary and the hand-built URL both go. */
      $av   = htmlspecialchars(avatar_url($u['discord_id'], $u['avatar']));
      $is_me = ($me !== '' && $u['username'] === $me);
      $avatar_style = $is_me
        ? 'animation: '.$fade_in.', podium-user-glow 1.4s ease-in-out '.($delay + 0.9).'s infinite;'
        : $above_style;
      echo '<a href="'.$prof.'" style="'.$above_style.'">';
      echo   '<img class="podium-avatar" src="'.htmlspecialchars($av).'" onerror="this.src=\'icons/skull.png\'" alt="" style="'.$avatar_style.'">';
      echo '</a>';
      echo '<a href="'.$prof.'" class="podium-name" style="'.$above_style.'">'.htmlspecialchars($u['username']).'</a>';
    }
    echo   '<span class="podium-score" style="'.$above_style.'">'.htmlspecialchars($u['score']).'</span>';
    echo   '<div class="podium-platform" style="'.$platform_style.'"><span class="podium-rank-num">#'.$rank.'</span></div>';
    echo '</div>';
  }
  echo '</div>'; // podium-wrap
  echo '</div>'; // podium-section
}
?>

		<a name="leaderboards" id="leaderboards"></a>
		<div class="row" id="row1">
			<div class="col1of3" style="max-width:900px;margin:0 auto;flex:1 1 100%;">
				<?php
				switch (true) {
				    case ($filterby != null && $filterby != 0 && $filterby != "missions" && $filterby != "monthly" &&
				           $filterby != "streaks" && $filterby != "monthly-streaks" && $filterby != "raids" &&
				           $filterby != "monthly-raids" && $filterby != "factions" && $filterby != "monthly-factions" &&
				           $filterby != "swaps" && $filterby != "weekly-swaps" && $filterby != "bosses" &&
				           $filterby != "weekly-bosses" && $filterby != "monstrocity" && $filterby != "monthly-monstrocity" &&
				           $filterby != "gauntlets" && $filterby != "weekly-gauntlets" &&
			           $filterby != "cryptcrawl" && $filterby != "weekly-cryptcrawl" &&
		           $filterby != "cryptconquest" && $filterby != "monthly-cryptconquest" && $filterby != "realms" &&
		           $filterby != "skullracer" && $filterby != "weekly-skullracer" &&
		           $filterby != "skullracer-laps" && $filterby != "weekly-skullracer-laps" &&
				           $filterby != "activity-ath" && $filterby != "activity-monthly" && $filterby != "activity-weekly" &&
				              $filterby != "obscura" && $filterby != "weekly-obscura" &&
				              $filterby != "sarcophagus" && $filterby != "weekly-sarcophagus" &&
				              $filterby != "guardians" && $filterby != "monthly-guardians" &&
				              $filterby != "dhcfighters" && $filterby != "monthly-dhcfighters" &&
				              $filterby != "dhcarena" && $filterby != "monthly-dhcarena" &&
				              $filterby != "infiltration" && $filterby != "monthly-infiltration" &&
				              $filterby != "dhcbosses" && $filterby != "dhcbosses-all" &&
				              $filterby != "missions-unlocked" && $filterby != "hub" &&
				              $filterby != "gamemaster-ath" && $filterby != "gamemaster-monthly" && $filterby != "gamemaster-weekly" &&
				              $filterby != "dropship" && $filterby != "oculuslounge" && $filterby != "dropship-weekly" && $filterby != "dropship-xp" && $filterby != "oculuslounge-weekly" && $filterby != "oculuslounge-xp" && $filterby != "dreadcity" && $filterby != "dreadcity-weekly" && $filterby != "dreadcity-xp" && $filterby != "filthymermaid" && $filterby != "filthymermaid-weekly" && $filterby != "filthymermaid-xp" && $filterby != "dhcdropship" && $filterby != "dhcdropship-weekly" && $filterby != "dhcdropship-xp"):
				        /*
				         * This branch means "not a known board, so treat it as a
				         * project id". getProjectInfo() returns NULL when it is
				         * not one either, and reading ["name"] off that warned:
				         *
				         *   Trying to access array offset on value of type null
				         *
				         * Hit live when a board was added to the registry before
				         * it was added to this switch, so the hub linked to a
				         * filter that fell through to here. Guarding it costs
				         * nothing and covers every future typo'd ?filterby= too.
				         */
				        $project = getProjectInfo($conn, $filterby);
				        $title = is_array($project) && isset($project["name"]) ? $project["name"] : "Leaderboards";
				        break;
				    case ($filterby === "" || $filterby === null):
				    case ($filterby === "hub"):
				        // Landing on leaderboards.php with no filter now shows
				        // the hub instead of dropping straight into All-Time
				        // Activity. Every board is still reachable by its own
				        // ?filterby= value exactly as before.
				        $title = "Leaderboards";
				        $filterby = "hub";
				        break;
				    case ($filterby == 0):
				        $title = "All Projects";
				        $filterby = 0;
				        break;
				    case ($filterby == "missions"):
				        $title = "All Missions";
				        $filterby = "missions";
				        break;
				    case ($filterby == "monthly"):
				        $title = date("F") . " Missions";
				        $filterby = "monthly";
				        break;
				    case ($filterby == "streaks"):
				        $title = "Daily Rewards Streaks";
				        $filterby = "streaks";
				        break;
				    case ($filterby == "monthly-streaks"):
				        $title = date("F") . " Daily Rewards Streaks";
				        $filterby = "monthly-streaks";
				        break;
				    case ($filterby == "raids"):
				        $title = "All Raids";
				        $filterby = "raids";
				        break;
				    case ($filterby == "monthly-raids"):
				        $title = date("F") . " Raids";
				        $filterby = "monthly-raids";
				        break;
				    case ($filterby == "factions"):
				        $title = "All Factions";
				        $filterby = "factions";
				        break;
				    case ($filterby == "monthly-factions"):
				        $title = date("F") . " Factions";
				        $filterby = "monthly-factions";
				        break;
				    case ($filterby == "swaps"):
				        $title = "All Skull Swaps";
				        $filterby = "swaps";
				        break;
				    case ($filterby == "weekly-swaps"):
				        $title = "Weekly Skull Swaps";
				        $filterby = "weekly-swaps";
				        break;
				    case ($filterby == "bosses"):
				        $title = "All Boss Battles";
				        $filterby = "bosses";
				        break;
				    case ($filterby == "weekly-bosses"):
				        $title = "Weekly Boss Battles";
				        $filterby = "weekly-bosses";
				        break;
				    case ($filterby == "monstrocity"):
				        $title = "All Monstrocity";
				        $filterby = "monstrocity";
				        break;
				    case ($filterby == "monthly-monstrocity"):
				        $title = date("F") . " Monstrocity";
				        $filterby = "monthly-monstrocity";
				        break;
				    case ($filterby == "gauntlets"):
				        $title = "All Gauntlets";
				        $filterby = "gauntlets";
				        break;
				    case ($filterby == "weekly-gauntlets"):
				        $title = "Weekly Gauntlets";
				        $filterby = "weekly-gauntlets";
				        break;
				    case ($filterby == "cryptcrawl"):
				        $title = "All Crypt Crawls";
				        $filterby = "cryptcrawl";
				        break;
				    case ($filterby == "weekly-cryptcrawl"):
				        $title = "Weekly Crypt Crawl";
				        $filterby = "weekly-cryptcrawl";
				        break;
				    case ($filterby == "cryptconquest"):
				        $title = "All Crypt Conquests";
				        $filterby = "cryptconquest";
				        break;
				    case ($filterby == "monthly-cryptconquest"):
				        $title = date("F") . " Crypt Conquest";
				        $filterby = "monthly-cryptconquest";
				        break;
				    case ($filterby == "skullracer"):
				        $title = "All Skull Racer Races";
				        $filterby = "skullracer";
				        break;
				    case ($filterby == "weekly-skullracer"):
				        $title = "Weekly Skull Racer Races";
				        $filterby = "weekly-skullracer";
				        break;
				    case ($filterby == "skullracer-laps"):
				        $title = "All Skull Racer Laps";
				        $filterby = "skullracer-laps";
				        break;
				    case ($filterby == "weekly-skullracer-laps"):
				        $title = "Weekly Skull Racer Laps";
				        $filterby = "weekly-skullracer-laps";
				        break;
				    case ($filterby == "sarcophagus"):
				        $title = "All Sarcophagus Scores";
				        $filterby = "sarcophagus";
				        break;
				    case ($filterby == "weekly-sarcophagus"):
				        $title = "Weekly Sarcophagus Scores";
				        $filterby = "weekly-sarcophagus";
				        break;
				    case ($filterby == "obscura"):
				        $title = "All Obscura Streaks";
				        $filterby = "obscura";
				        break;
				    case ($filterby == "weekly-obscura"):
				        $title = "Weekly Obscura Streaks";
				        $filterby = "weekly-obscura";
				        break;
				    case ($filterby == "dhcfighters"):
				        $title = "All DHC Fighters";
				        $filterby = "dhcfighters";
				        break;
				    case ($filterby == "monthly-dhcfighters"):
				        $title = date("F") . " DHC Fighters";
				        $filterby = "monthly-dhcfighters";
				        break;
				    case ($filterby == "dhcarena"):
				        $title = "All DHC Arena Battles";
				        $filterby = "dhcarena";
				        break;
				    case ($filterby == "infiltration"):
				        $title = "All Infiltration";
				        $filterby = "infiltration";
				        break;
				    case ($filterby == "monthly-infiltration"):
				        $title = date("F") . " Infiltration";
				        $filterby = "monthly-infiltration";
				        break;
				    case ($filterby == "monthly-dhcarena"):
				        $title = date("F") . " DHC Arena Ladder";
				        $filterby = "monthly-dhcarena";
				        break;
				    /* WEEKLY ONLY. The board ranks damage per Fighter fielded
				       within one week, and summing that across every week ever
				       would rank one perfect Crew in March above somebody who
				       turns up daily. The week is the season, and it is what
				       the CARBON is paid against. */
				    case ($filterby == "dhcbosses"):
				        $title = "This Week's DHC Bosses Ladder";
				        $filterby = "dhcbosses";
				        break;
				    /* THE RECORD, NOT THE RACE. Same ranking with no week
				       boundary, and it asks for DHCB_LADDER_MIN_RUNS_ALL
				       finished Crews rather than the week's three -- across
				       every week the weekly bar is not a bar, and one lucky
				       Crew of one would hold the top of it forever. It pays
				       nothing; the CARBON is the weekly board's. */
				    case ($filterby == "dhcbosses-all"):
				        $title = "DHC Bosses, All Time";
				        $filterby = "dhcbosses-all";
				        break;
				    case ($filterby == "guardians"):
				        $title = "All Realm Guardians Sieges";
				        $filterby = "guardians";
				        break;
				    // MONTHLY, not weekly -- a siege runs half an hour and the
				    // long ones an hour, so a weekly board would be about who
				    // had a free evening. See checkGuardiansLeaderboard().
				    case ($filterby == "monthly-guardians"):
				        $title = "Monthly Realm Guardians";
				        $filterby = "monthly-guardians";
				        break;
				    case ($filterby == "missions-unlocked"):
				        $title = "Missions Unlocked";
				        $filterby = "missions-unlocked";
				        break;
				    case ($filterby == "dropship-weekly"):
				        $title = "Weekly Drop Ship";
				        $filterby = "dropship-weekly";
				        break;
				    case ($filterby == "dropship-xp"):
				        $title = "Drop Ship XP";
				        $filterby = "dropship-xp";
				        break;
				    case ($filterby == "oculuslounge-weekly"):
				        $title = "Weekly Oculus Lounge";
				        $filterby = "oculuslounge-weekly";
				        break;
				    case ($filterby == "oculuslounge-xp"):
				        $title = "Oculus Lounge XP";
				        $filterby = "oculuslounge-xp";
				        break;
				    case ($filterby == "dropship"):
				        $title = "Drop Ship";
				        $filterby = "dropship";
				        break;
				    case ($filterby == "oculuslounge"):
				        $title = "Oculus Lounge";
				        $filterby = "oculuslounge";
				        break;
				    /* The remaining Drop Ship games. One renderer, three ids -- see
				       DROPSHIP_PROJECT_* in db.php. Each keeps the same three periods
				       the first two have, because it is literally the same board. */
				    case ($filterby == "dreadcity-weekly"):
				        $title = "Weekly Dread City";
				        $filterby = "dreadcity-weekly";
				        break;
				    case ($filterby == "dreadcity-xp"):
				        $title = "Dread City XP";
				        $filterby = "dreadcity-xp";
				        break;
				    case ($filterby == "dreadcity"):
				        $title = "Dread City";
				        $filterby = "dreadcity";
				        break;
				    case ($filterby == "filthymermaid-weekly"):
				        $title = "Weekly Filthy Mermaid";
				        $filterby = "filthymermaid-weekly";
				        break;
				    case ($filterby == "filthymermaid-xp"):
				        $title = "Filthy Mermaid XP";
				        $filterby = "filthymermaid-xp";
				        break;
				    case ($filterby == "filthymermaid"):
				        $title = "Filthy Mermaid";
				        $filterby = "filthymermaid";
				        break;
				    case ($filterby == "dhcdropship-weekly"):
				        $title = "Weekly DHC Drop Ship";
				        $filterby = "dhcdropship-weekly";
				        break;
				    case ($filterby == "dhcdropship-xp"):
				        $title = "DHC Drop Ship XP";
				        $filterby = "dhcdropship-xp";
				        break;
				    case ($filterby == "dhcdropship"):
				        $title = "DHC Drop Ship";
				        $filterby = "dhcdropship";
				        break;
				    case ($filterby == "gamemaster-ath"):
				        $title = "All-Time Game Master";
				        $filterby = "gamemaster-ath";
				        break;
				    case ($filterby == "gamemaster-monthly"):
				        $title = date("F") . " Game Master";
				        $filterby = "gamemaster-monthly";
				        break;
				    case ($filterby == "gamemaster-weekly"):
				        $title = "Weekly Game Master";
				        $filterby = "gamemaster-weekly";
				        break;
				    case ($filterby == "activity-ath"):
				        $title = "All-Time Activity";
				        $filterby = "activity-ath";
				        break;
				    case ($filterby == "activity-monthly"):
				        $title = date("F") . " Activity";
				        $filterby = "activity-monthly";
				        break;
				    case ($filterby == "activity-weekly"):
				        $title = "Weekly Activity";
				        $filterby = "activity-weekly";
				        break;
				    case ($filterby == "realms"):
				        $title = "Realm Power";
				        $filterby = "realms";
				        break;
				}
				echo "<h2>" . $title . "</h2>";
				// Route back to the hub. LOAD-BEARING: the boards are no
				// longer listed in the filter dropdown (that went back to
				// being a project finder), so without this a player who opens
				// one board has no way to reach any other except the browser
				// back button. Hidden on the hub itself, where it would just
				// link to the page you are already on.
				if ($filterby !== "hub") {
					echo "<div class='lb-subhead'>";
					echo "<a class='lb-back' href='leaderboards.php'>&larr; All Leaderboards</a>";
					/* The sibling periods for THIS board, from the same
					   $SKULLIANCE_BOARDS map the hub cards are built from.
					   Opening All-Time and wanting Monthly used to mean
					   going back to the hub and finding the card again. */
					renderLeaderboardPeriods($filterby);
					/* And the other half: jump to a different board without
					   the hub round trip either. No hub entry in it -- the
					   link above already is that. */
					/* The two pickers share a wrapper so they travel
					   together to the right-hand end and stack as a pair on
					   a phone. The project finder used to render inside the
					   panel below with its own label style and a 190px
					   select, which is what made them look unrelated. */
					echo "<div class='lb-picks'>";
					renderLeaderboardPicker($filterby);
					filterLeaderboard("leaderboards");
					echo "</div>";
					echo "</div>";
				}
				?>

				<div class="content" id="filtered-content">
				    <?php
				    $leaderboard_top3 = [];
				    ob_start();
				    switch (true) {
				        case ($filterby != "missions" && $filterby != "monthly" && $filterby != "streaks" &&
				              $filterby != "monthly-streaks" && $filterby != "raids" && $filterby != "monthly-raids" &&
				              $filterby != "factions" && $filterby != "monthly-factions" && $filterby != "swaps" &&
				              $filterby != "weekly-swaps" && $filterby != "bosses" && $filterby != "weekly-bosses" &&
				              $filterby != "monstrocity" && $filterby != "monthly-monstrocity" &&
				              $filterby != "gauntlets" && $filterby != "weekly-gauntlets" &&
				              $filterby != "cryptcrawl" && $filterby != "weekly-cryptcrawl" &&
				              $filterby != "cryptconquest" && $filterby != "monthly-cryptconquest" && $filterby != "realms" &&
				              $filterby != "skullracer" && $filterby != "weekly-skullracer" &&
				              $filterby != "skullracer-laps" && $filterby != "weekly-skullracer-laps" &&
				              $filterby != "activity-ath" && $filterby != "activity-monthly" && $filterby != "activity-weekly" &&
				              $filterby != "obscura" && $filterby != "weekly-obscura" &&
				              $filterby != "sarcophagus" && $filterby != "weekly-sarcophagus" &&
				              $filterby != "guardians" && $filterby != "monthly-guardians" &&
				              $filterby != "dhcfighters" && $filterby != "monthly-dhcfighters" &&
				              $filterby != "dhcarena" && $filterby != "monthly-dhcarena" &&
				              $filterby != "infiltration" && $filterby != "monthly-infiltration" &&
				              $filterby != "dhcbosses" && $filterby != "dhcbosses-all" &&
				              $filterby != "missions-unlocked" && $filterby != "hub" &&
				              $filterby != "gamemaster-ath" && $filterby != "gamemaster-monthly" && $filterby != "gamemaster-weekly" &&
				              $filterby != "dropship" && $filterby != "oculuslounge" && $filterby != "dropship-weekly" && $filterby != "dropship-xp" && $filterby != "oculuslounge-weekly" && $filterby != "oculuslounge-xp" && $filterby != "dreadcity" && $filterby != "dreadcity-weekly" && $filterby != "dreadcity-xp" && $filterby != "filthymermaid" && $filterby != "filthymermaid-weekly" && $filterby != "filthymermaid-xp" && $filterby != "dhcdropship" && $filterby != "dhcdropship-weekly" && $filterby != "dhcdropship-xp"):
				            getTotalNFTs($conn, $filterby);
				            checkLeaderboard($conn, false, $filterby);
				            break;
				        case ($filterby == "realms"):
				            checkRealmsLeaderboard($conn);
				            break;
				        case ($filterby == "missions"):
				            checkMissionsLeaderboard($conn);
				            break;
				        case ($filterby == "monthly"):
				            checkMissionsLeaderboard($conn, true);
				            break;
				        case ($filterby == "streaks"):
				            checkStreaksLeaderboard($conn);
				            break;
				        case ($filterby == "monthly-streaks"):
				            checkStreaksLeaderboard($conn, true);
				            break;
				        case ($filterby == "raids"):
				            checkRaidsLeaderboard($conn);
				            break;
				        case ($filterby == "monthly-raids"):
				            checkRaidsLeaderboard($conn, true);
				            break;
				        case ($filterby == "factions"):
				            checkFactionsLeaderboard($conn);
				            break;
				        case ($filterby == "monthly-factions"):
				            checkFactionsLeaderboard($conn, true);
				            break;
				        case ($filterby == "swaps"):
				            checkSkullSwapsLeaderboard($conn);
				            break;
				        case ($filterby == "weekly-swaps"):
				            checkSkullSwapsLeaderboard($conn, true);
				            break;
				        case ($filterby == "bosses"):
				            checkBossBattlesLeaderboard($conn);
				            break;
				        case ($filterby == "weekly-bosses"):
				            checkBossBattlesLeaderboard($conn, true);
				            break;
				        case ($filterby == "monstrocity"):
				            checkMonstrocityLeaderboard($conn);
				            break;
				        case ($filterby == "monthly-monstrocity"):
				            checkMonstrocityLeaderboard($conn, true);
				            break;
				        case ($filterby == "gauntlets"):
				            checkGauntletsLeaderboard($conn);
				            break;
				        case ($filterby == "weekly-gauntlets"):
				            checkGauntletsLeaderboard($conn, true);
				            break;
				        case ($filterby == "cryptcrawl"):
				            checkCryptCrawlLeaderboard($conn);
				            break;
				        case ($filterby == "weekly-cryptcrawl"):
				            checkCryptCrawlLeaderboard($conn, true);
				            break;
				        case ($filterby == "cryptconquest"):
				            checkCryptConquestLeaderboard($conn);
				            break;
				        case ($filterby == "monthly-cryptconquest"):
				            checkCryptConquestLeaderboard($conn, true);
				            break;
				        case ($filterby == "skullracer"):
				            checkSkullRacerLeaderboard($conn, false, false, 'race');
				            break;
				        case ($filterby == "weekly-skullracer"):
				            checkSkullRacerLeaderboard($conn, true, false, 'race');
				            break;
				        case ($filterby == "skullracer-laps"):
				            checkSkullRacerLeaderboard($conn, false, false, 'lap');
				            break;
				        case ($filterby == "weekly-skullracer-laps"):
				            checkSkullRacerLeaderboard($conn, true, false, 'lap');
				            break;
				        case ($filterby == "sarcophagus"):
				            checkSarcophagusLeaderboard($conn, false);
				            break;
				        case ($filterby == "weekly-sarcophagus"):
				            checkSarcophagusLeaderboard($conn, true);
				            break;
				        case ($filterby == "obscura"):
				            checkObscuraLeaderboard($conn, false);
				            break;
				        case ($filterby == "weekly-obscura"):
				            checkObscuraLeaderboard($conn, true);
				            break;
				        case ($filterby == "dhcfighters"):
				            checkDHCFightersLeaderboard($conn, false);
				            break;
				        case ($filterby == "monthly-dhcfighters"):
				            checkDHCFightersLeaderboard($conn, true);
				            break;
				        case ($filterby == "dhcarena"):
				            checkDHCArenaLeaderboard($conn, false);
				            break;
				        case ($filterby == "monthly-dhcarena"):
				            checkDHCArenaLeaderboard($conn, true);
				            break;
				        case ($filterby == "infiltration"):
				            checkInfiltrationLeaderboard($conn, false);
				            break;
				        case ($filterby == "monthly-infiltration"):
				            checkInfiltrationLeaderboard($conn, true);
				            break;
				        case ($filterby == "dhcbosses"):
				            /* Weekly, like the crew it ranks. The week turns
				               4pm Thursday, not Monday -- this comment said
				               Monday and so did two queries. */
				            checkDHCBossesLeaderboard($conn, true);
				            break;
				        case ($filterby == "dhcbosses-all"):
				            /* The all-time cut. Its higher minimum is what
				               makes ranking damage per Fighter across every
				               week mean anything -- see
				               DHCB_LADDER_MIN_RUNS_ALL. Never a reward run:
				               the third argument stays false and the CARBON
				               belongs to the weekly board. */
				            checkDHCBossesLeaderboard($conn, true, false, true);
				            break;
				        case ($filterby == "guardians"):
				            checkGuardiansLeaderboard($conn, false);
				            break;
				        case ($filterby == "monthly-guardians"):
				            checkGuardiansLeaderboard($conn, true);
				            break;
				        case ($filterby == "hub"):
				            // Card grid. Leaves $leaderboard_top3 empty, so the
				            // renderPodium() call after this switch no-ops --
				            // a podium above a grid of podiums would be odd.
				            renderLeaderboardHub($conn);
				            break;
				        case ($filterby == "missions-unlocked"):
				            checkMissionsUnlockedLeaderboard($conn);
				            break;
				        case ($filterby == "dropship-weekly"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_DROPSHIP, 'weekly');
				            break;
				        case ($filterby == "dropship-xp"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_DROPSHIP, 'xp');
				            break;
				        case ($filterby == "oculuslounge-weekly"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_LOUNGE, 'weekly');
				            break;
				        case ($filterby == "oculuslounge-xp"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_LOUNGE, 'xp');
				            break;
				        case ($filterby == "dropship"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_DROPSHIP);
				            break;
				        case ($filterby == "oculuslounge"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_LOUNGE);
				            break;
				        case ($filterby == "dreadcity-weekly"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_DREADCITY, 'weekly');
				            break;
				        case ($filterby == "dreadcity-xp"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_DREADCITY, 'xp');
				            break;
				        case ($filterby == "dreadcity"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_DREADCITY);
				            break;
				        case ($filterby == "filthymermaid-weekly"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_MERMAID, 'weekly');
				            break;
				        case ($filterby == "filthymermaid-xp"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_MERMAID, 'xp');
				            break;
				        case ($filterby == "filthymermaid"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_MERMAID);
				            break;
				        case ($filterby == "dhcdropship-weekly"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_DHC, 'weekly');
				            break;
				        case ($filterby == "dhcdropship-xp"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_DHC, 'xp');
				            break;
				        case ($filterby == "dhcdropship"):
				            checkDropShipLeaderboard($conn, DROPSHIP_PROJECT_DHC);
				            break;
				        case ($filterby == "gamemaster-ath"):
				            checkActivityLeaderboard($conn, 'ath', 'games');
				            break;
				        case ($filterby == "gamemaster-monthly"):
				            checkActivityLeaderboard($conn, 'monthly', 'games');
				            break;
				        case ($filterby == "gamemaster-weekly"):
				            checkActivityLeaderboard($conn, 'weekly', 'games');
				            break;
				        case ($filterby == "activity-ath"):
				            checkActivityLeaderboard($conn, 'ath');
				            break;
				        case ($filterby == "activity-monthly"):
				            checkActivityLeaderboard($conn, 'monthly');
				            break;
				        case ($filterby == "activity-weekly"):
				            checkActivityLeaderboard($conn, 'weekly');
				            break;
				    }
				    $table_html = ob_get_clean();
				    $project_theme_override = null;
				    if(is_numeric($filterby) && $filterby > 0){
				        $pt = intval($filterby);
				        if(file_exists('images/themes/'.$pt.'.jpg')) $project_theme_override = $pt;
				    }
				    // Drop Ship / Oculus Lounge leaders often have no realm --
				    // many predate Skulliance entirely -- so their podium falls
				    // back to that game's own artwork instead of a flat panel.
				    // Only used when no theme resolves; a leader who has a realm
				    // still gets their own.
				    $podium_fallback_image = null;
				    if (strpos((string)$filterby, 'dropship') === 0) {
				        $podium_fallback_image = dropShipBackdrop(DROPSHIP_PROJECT_DROPSHIP);
				    } else if (strpos((string)$filterby, 'oculuslounge') === 0) {
				        $podium_fallback_image = dropShipBackdrop(DROPSHIP_PROJECT_LOUNGE);
				    }
				    echo '<div class="podium-bleed-clip">';
				    renderPodium($leaderboard_top3, $conn, $project_theme_override, $podium_fallback_image);
				    echo '</div>';
				    echo $table_html;
				    ?>
				</div>
			</div>
		</div>
		<!-- Footer -->
		<div class="footer">
		  <p>Skulliance<br>Copyright © <span id="year"></span>
		</div>
	</div>
  </div>
</body>
<?php
// Close DB Connection
$conn->close();
if($filterby != ""){
	echo "<script type='text/javascript'>document.getElementById('filterLeaderboard').value = '".$filterby."';</script>";
}?>
<script type="text/javascript" src="skulliance.js?v=<?php echo skl_asset_v(); ?>"></script>
<script>
// Fade out loader once page is fully rendered
(function(){
	var loader = document.getElementById('lb-loader');
	if (loader) { loader.classList.add('fade-out'); setTimeout(function(){ loader.style.display='none'; }, 500); }
})();
</script>
</html>