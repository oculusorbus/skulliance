<?php
/**
 * gauntlets-fight-render.php -- the fight, as markup.
 *
 * ONE COPY OF THIS MARKUP, rendered by two callers: gauntlets.php's own
 * GET (full page load, and the no-JS POST->redirect->GET fallback) and
 * ajax/gauntlet-fight.php (fragment response after a turn, so the client
 * swaps #gf-area in place without a real navigation).
 *
 * WHY THE AJAX PATH EXISTS AT ALL, and it is not speed: the music. A
 * full page reload tears down and rebuilds the <audio> element every
 * time, which audibly stutters it -- Crypt Crawl hit exactly this and
 * says so in cryptcrawl-render.php. A fight has many more actions than
 * the old three clicks, so on a reload-per-turn page the soundtrack
 * would restart constantly. The <audio> lives OUTSIDE #gf-area in
 * gauntlets.php for the same reason.
 *
 * The fragment carries its own timeline in data-tl, so the client
 * animates and sounds exactly what the server decided and nothing else.
 */

/**
 * Fast Forward: swap the fighter you were dealt.
 *
 * A RUN CONCERN RENDERED INSIDE THE FIGHT, because it is still a thing
 * the player can DO and belongs beside the other choices rather than
 * below the battle log. Extracted so both callers emit it -- without
 * that, the AJAX fragment would drop it and Fast Forward would vanish
 * after the first swing.
 */
/** Health bar with a damage trail and the figure on the bar itself. */
function gf_bar($hp, $max, $side) {
	$max = max(1, (int)$max);
	$pct = max(0, min(100, round(100 * (int)$hp / $max)));
	$cls = $pct > 50 ? 'ok' : ($pct > 25 ? 'warn' : 'crit');
	ob_start(); ?>
	<div class="gf-bar <?php echo $cls; ?>" data-side="<?php echo htmlspecialchars($side); ?>">
		<div class="gf-trail" style="width:<?php echo $pct; ?>%"></div>
		<div class="gf-fill"  style="width:<?php echo $pct; ?>%"></div>
		<?php /* TWO COPIES, clipped at the fill edge. One ink cannot read
		         against both the fill and the empty rail: white measures
		         about 1.6:1 on the yellow band, which is the exact
		         complaint the Monstrocity bar got. Near-black over the
		         colour, white over the rail. */ ?>
		<span class="gf-num" style="--hp-pct:<?php echo $pct; ?>%">
			<span class="gf-ink gf-ink-on"><?php echo max(0, (int)$hp); ?> / <?php echo $max; ?></span>
			<span class="gf-ink gf-ink-off"><?php echo max(0, (int)$hp); ?> / <?php echo $max; ?></span>
		</span>
	</div>
	<?php return ob_get_clean();
}

/**
 * Who is behind a fighter: their avatar and name, under the NFT's.
 *
 * REPORTED: "it's not really apparent who you are battling during a
 * battle because there's no avatars or usernames associated with the
 * NFTs." The run history has always shown this afterwards; the arena
 * is where it matters, because that is the person you are fighting.
 */
function gf_owner($username, $discord_id, $avatar) {
	$u = trim((string)$username);
	if ($u === '') return '';
	$img = ($discord_id && $avatar) ? avatar_url($discord_id, $avatar) : 'icons/skull.png';
	return '<div class="gf-owner"><img src="' . htmlspecialchars($img) . '" alt=""'
	     . ' onerror="this.src=\'icons/skull.png\'"><span>'
	     . htmlspecialchars($u) . '</span></div>';
}

function gauntletRenderFastForward($enc, $ff_count, $ff_hand) {
	if ((int)$ff_count < 1 || !count($ff_hand)) return '';
	ob_start(); ?>
	<?php if ($ff_count > 0 && count($ff_hand) > 0): ?>
	<button class="btn-ff" onclick="toggleFF()" type="button"><img src="icons/fast-forward.png" onerror="this.style.display='none'" style="width:16px;height:16px;object-fit:contain;vertical-align:middle;margin-right:6px;">Fast Forward — Swap Card (<?php echo $ff_count; ?> available)</button>
	<div class="ff-overlay" id="ff-overlay">
		<div class="ff-overlay-title">Pick a replacement card from your hand</div>
		<div class="ff-hand-grid">
		<?php foreach ($ff_hand as $card):
			$img = getIPFS($card['ipfs'], $card['collection_id'], $card['project_id']);
		?>
			<div class="nft-card<?php echo !empty($card['down']) ? ' ff-down' : ''; ?>"
			     <?php if (empty($card['down'])): ?>onclick="submitFF(<?php echo intval($enc['id']); ?>, <?php echo intval($card['id']); ?>)"<?php endif; ?>>
				<img class="nft-img" src="<?php echo htmlspecialchars($img); ?>" alt="<?php echo htmlspecialchars($card['name']); ?>" onload="this.style.background='none'" onerror="this.src='icons/skull.png';this.style.background='none'">
				<div class="nft-card-info">
					<div class="nft-card-name"><?php echo htmlspecialchars($card['name']); ?></div>
					<div class="nft-card-project"><?php echo htmlspecialchars($card['project_name']); ?></div>
					<?php /* THE WHOLE POINT OF THE CHOICE. Health carries across
					         the run, so a swap is a judgement about the
					         replacement's condition -- without it showing, the
					         button offers nothing to decide on. */ ?>
					<?php if (isset($card['hp'])): ?>
						<?php echo gf_bar((int)$card['hp'], (int)$card['max'], 'ff'); ?>
						<?php if (!empty($card['down'])): ?>
							<div class="ff-down-label">Down for this run</div>
						<?php endif; ?>
					<?php endif; ?>
				</div>
			</div>
		<?php endforeach; ?>
		</div>
	</div>
	<form method="POST" id="ff-form">
		<input type="hidden" name="action" value="fast_forward">
		<input type="hidden" name="encounter_id" value="<?php echo intval($enc['id']); ?>">
		<input type="hidden" name="new_nft_id" id="ff-new-nft-id" value="0">
	</form>
	<?php endif; ?>
	<?php
	return ob_get_clean();
}

/**
 * $enc      the encounter row (player + opponent names, art, user)
 * $fight    engine state
 * $loadout  gaunt_loadout() -- the SAME list the turn endpoint validates
 *           against, so what is offered and what is allowed cannot differ
 */
/**
 * $just  the entries from THIS turn only, as returned by
 *        gaunt_fight_turn(). data-tl carries these and nothing else:
 *        handing the client the whole six-entry tail replayed every
 *        shake and every sound on every turn, so a fight got noisier
 *        and noisier as it went.
 */
/**
 * $extra  markup to place with the CHOICES rather than after them --
 *         Fast Forward lives in gauntlets.php (it swaps the fighter,
 *         which is a run concern, not a fight one) but belongs beside
 *         the other things a player can do, not below the battle log.
 */
function gauntletRenderFight($enc, $fight, $loadout, $just = array(), $bg = '', $extra = '') {
	$over = !empty($fight['over']);
	$won  = ($fight['win'] ?? '') === 'you';

	/* Cues for THIS turn only. */
	$sfx = array();
	foreach ($just as $e) if (!empty($e['sfx'])) $sfx[] = $e['sfx'];

	/* The visible log is the tail; what the client animates is $just. */
	$tail = array_slice($fight['log'] ?? array(), -6);
	?>
<div id="gf-area"
     class="gf<?php echo $over ? ($won ? ' gf-won' : ' gf-lost') : ''; ?><?php echo $bg !== '' ? ' gf-has-bg' : ''; ?>"
     <?php if ($bg !== ''): ?>style="--gf-bg:url('<?php echo htmlspecialchars($bg); ?>')"<?php endif; ?>
     <?php /* So "where is the theme" is answerable from view-source next
              time instead of by bisecting the lookup. */ ?>
     data-bg="<?php echo $bg !== '' ? htmlspecialchars($bg) : 'none: no active theme with background=1 for this opponent'; ?>"
     data-sfx="<?php echo htmlspecialchars(implode(' ', $sfx)); ?>"
     data-tl="<?php echo htmlspecialchars(json_encode(array_values($just))); ?>"
     data-hp="<?php echo (int)$fight['you']['hp']; ?>"
     data-hpmax="<?php echo (int)$fight['you']['max']; ?>">

  <?php
  /*
   * FACE EACH OTHER. A Monstrocity theme records which way its art
   * looks, so once a collection is attached to one (see
   * admin-monstrocity-themelink.php) the arena can infer it: the left
   * fighter should look right and the right fighter should look left.
   * The rule and the flip are Monstrocity's own, not a new convention.
   *
   * As a CSS VARIABLE, not transform: the downed state sets its own
   * transform (scale and rotate) and would otherwise un-flip a fallen
   * fighter; this composes into both.
   */
  /*
   * RESOLVED BY THE CALLER, not here. This function is a renderer and
   * has no $conn -- reaching for one was a fatal on the live page the
   * moment a fight drew. Both callers have the connection; they put
   * the answer on $enc the same way they already do for the images.
   */
  $gf_you_flip = !empty($enc['player_flip']);
  $gf_foe_flip = !empty($enc['opponent_flip']);
  ?>
  <div class="gf-arena">
    <div class="gf-side gf-you<?php echo (int)$fight['you']['hp'] <= 0 ? ' is-down' : ''; ?>"
         <?php if ($gf_you_flip) echo 'style="--gf-flip:-1"'; ?>>
      <div class="gf-portrait">
        <img src="<?php echo htmlspecialchars($enc['player_img']); ?>" alt=""
             onerror="this.src='icons/skull.png'">
        <div class="gf-fx"></div>
      </div>
      <div class="gf-name"><?php echo htmlspecialchars($enc['player_nft_name']); ?></div>
      <?php echo gf_owner($_SESSION['userData']['username'] ?? ($_SESSION['userData']['name'] ?? ''),
                          $_SESSION['userData']['discord_id'] ?? '',
                          $_SESSION['userData']['avatar'] ?? ''); ?>
      <?php echo gf_bar($fight['you']['hp'], $fight['you']['max'], 'you'); ?>
      <?php
      /*
       * ALWAYS IN THE DOM, HIDDEN WHEN THERE IS NONE -- the same fix the
       * log carries, and for the same reason.
       *
       * This row used to exist only while armour was above zero, and
       * armour soaks damage every turn, so it appeared and vanished
       * constantly. Every turn re-renders this whole area, so each
       * transition changed .gf-side's height, which pushed the VS row,
       * the matchup line and the entire action form up and down -- and
       * .gf-has-bg's backdrop is `cover` over all of .gf, so it
       * re-cropped the picture at the same time. REPORTED as the field
       * shifting under the player and buttons moving out from under the
       * tap, which in a game played fast is a misclick, not a wobble.
       *
       * visibility, not opacity or display: it holds the box exactly as
       * display:none does not, and keeps the figure out of the
       * accessibility tree as opacity:0 does not.
       */
      $gf_arm_you = (int)$fight['you']['arm'];
      ?>
      <div class="gf-armour<?php echo $gf_arm_you > 0 ? '' : ' is-none'; ?>"
           <?php if ($gf_arm_you > 0) echo 'title="Armour soak remaining"'; ?>>
        <span class="gf-shield">&#9679;</span> <?php echo $gf_arm_you; ?>
      </div>
    </div>

    <div class="gf-vs">VS</div>

    <div class="gf-side gf-foe<?php echo (int)$fight['foe']['hp'] <= 0 ? ' is-down' : ''; ?>"
         <?php if ($gf_foe_flip) echo 'style="--gf-flip:-1"'; ?>>
      <div class="gf-portrait">
        <img src="<?php echo htmlspecialchars($enc['opponent_img']); ?>" alt=""
             onerror="this.src='icons/skull.png'">
        <div class="gf-fx"></div>
      </div>
      <div class="gf-name"><?php echo htmlspecialchars($enc['opponent_nft_name']); ?></div>
      <?php echo gf_owner($enc['opponent_username'] ?? '', $enc['opponent_discord_id'] ?? '',
                          $enc['opponent_avatar'] ?? ''); ?>
      <?php echo gf_bar($fight['foe']['hp'], $fight['foe']['max'], 'foe'); ?>
      <?php /* Reserved on this side too. The two sides are grid items in
               one row, so the row is as tall as the taller of them --
               holding only the player's would still let the opponent's
               armour move everything below. */
      $gf_arm_foe = (int)$fight['foe']['arm']; ?>
      <div class="gf-armour<?php echo $gf_arm_foe > 0 ? '' : ' is-none'; ?>">
        <span class="gf-shield">&#9679;</span> <?php echo $gf_arm_foe; ?>
      </div>
    </div>
  </div>

  <?php
  /*
   * THE MATCHUP, NAMED. It was already in the fight -- the project
   * weakness chain sets the opponent's starting health, 116 / 120 /
   * 124 against your flat 120 -- but nothing on screen said so, and
   * every card in the deck shows the same 120, so the spread looked
   * like it had been dropped. REPORTED as exactly that. Measured, that
   * health edge is worth 70% / 50% / 30% over a fight, which is what
   * the run history has always printed afterwards; this is the same
   * number, before the fight instead of after.
   */
  $gf_wc  = (int)($fight['wc'] ?? 50);
  $gf_mk  = $gf_wc >= 70 ? array('good', 'Strong') :
           ($gf_wc <= 30 ? array('bad',  'Weak')   : array('even', 'Even'));
  ?>
  <div class="gf-match is-<?php echo $gf_mk[0]; ?>"
       title="Your project against theirs. It sets how much health the opponent starts with.">
    <span class="gf-match-k"><?php echo $gf_mk[1]; ?> matchup</span>
    <i><?php echo $gf_wc; ?>%</i>
  </div>

  <?php if ($over): ?>
    <div class="gf-result <?php echo $won ? 'win' : 'loss'; ?>">
      <?php echo $won ? 'Opponent down' : 'Your fighter is down'; ?>
    </div>
    <form method="post" class="gf-done">
      <input type="hidden" name="action" value="close_fight">
      <input type="hidden" name="encounter_id" value="<?php echo (int)$enc['id']; ?>">
      <button type="submit" class="gf-btn gf-go">Continue</button>
    </form>
  <?php else: ?>
    <form method="post" class="gf-actions" id="gf-form">
      <input type="hidden" name="action" value="fight_turn">
      <input type="hidden" name="encounter_id" value="<?php echo (int)$enc['id']; ?>">

      <?php
      /*
       * GROUPED, NOT A HEAP. Everything a player owns in one flex row is
       * a wall of buttons they have to read every turn -- and the three
       * kinds do completely different things: one spends a swing, one
       * spends a turn to prevent damage, one spends a turn to undo it.
       * Labelling them is what makes the decision legible.
       */
      $gf_groups = array(
        'Attack'  => array_merge(array($loadout['bare']), $loadout['weapons']),
        'Defend'  => $loadout['armor'],
        'Recover' => $loadout['heals'],
        /* Payout, not combat -- the only economic decision in the game,
           and kept visually last so it reads as a different kind of
           choice from the three that resolve the fight. */
        'Stake'   => isset($loadout['stakes']) ? $loadout['stakes'] : array(),
      );
      foreach ($gf_groups as $label => $items):
        if (!$items) continue; ?>
        <div class="gf-group">
          <div class="gf-group-label"><?php echo htmlspecialchars($label); ?></div>
          <div class="gf-group-row">
          <?php foreach ($items as $it):
            $t = $it['type'];
            if ($t === 'bare'): ?>
              <button type="submit" name="turn" value="bare" class="gf-btn gf-bare" data-sfx="fist">
                <img src="icons/fist.png" alt="" onerror="this.style.display='none'">
                <span>Bare hands</span>
              </button>
            <?php elseif ($t === 'weapon'): $dis = $it['left'] < 1; ?>
              <button type="submit" name="turn" value="weapon:<?php echo (int)$it['id']; ?>"
                      class="gf-btn gf-wpn<?php echo $dis ? ' is-spent' : ''; ?>"
                      <?php echo $dis ? 'disabled' : ''; ?>
                      data-sfx="<?php echo htmlspecialchars($it['sfx'] ?: 'melee'); ?>">
                <img src="icons/<?php echo htmlspecialchars($it['slug']); ?>.png" alt=""
                     onerror="this.style.display='none'">
                <span><?php echo htmlspecialchars($it['name']); ?><?php
                    if (!empty($it['qty']) && (int)$it['qty'] > 1) echo ' <i class="gf-qty">&times;' . (int)$it['qty'] . '</i>'; ?></span>
                <?php if (!empty($it['loot'])): ?><em class="gf-loot" title="taken off an opponent; gone when the run ends">salvage</em><?php endif; ?>
                <?php /* WORDED, because a bare number beside an item reads as
                         how many you own -- reported exactly that way: two
                         pistols showing 8. The 8 is uses; the x2 is the
                         pistols. A count is always an x, a remaining action
                         is always a word. "Uses" rather than "swings" so a
                         weapon and a piece of armour are counted in the
                         same unit, and because the function that works it
                         out is gaunt_weapon_uses(). */ ?>
                <em class="gf-left" title="<?php echo (int)$it['left']; ?> uses left this run<?php
                    if (!empty($it['qty'])) echo ' — you hold ' . (int)$it['qty']; ?>"><?php echo (int)$it['left']; ?> use<?php echo (int)$it['left'] === 1 ? '' : 's'; ?></em>
              </button>
            <?php elseif ($t === 'armor'): $dis = $it['left'] < 1; ?>
              <button type="submit" name="turn" value="armor:<?php echo (int)$it['id']; ?>"
                      class="gf-btn gf-arm<?php echo $dis ? ' is-spent' : ''; ?>"
                      <?php echo $dis ? 'disabled' : ''; ?> data-sfx="equip">
                <?php if (!empty($it['slug'])): ?><img src="icons/<?php echo htmlspecialchars($it['slug']); ?>.png"
                     alt="" onerror="this.style.display='none'"><?php endif; ?>
                <span><?php echo htmlspecialchars($it['name']); ?><?php
                    if (!empty($it['qty']) && (int)$it['qty'] > 1) echo ' <i class="gf-qty">&times;' . (int)$it['qty'] . '</i>'; ?></span>
                <em class="gf-left" title="<?php echo (int)$it['left']; ?> uses left this run<?php
                    if (!empty($it['qty'])) echo ' — you hold ' . (int)$it['qty']; ?>"><?php echo (int)$it['left']; ?> use<?php echo (int)$it['left'] === 1 ? '' : 's'; ?></em>
              </button>
            <?php elseif ($t === 'stake'): ?>
              <button type="submit" name="turn" value="stake:<?php echo (int)$it['id']; ?>"
                      class="gf-btn gf-stake" data-sfx="equip">
                <?php if (!empty($it['slug'])): ?><img src="icons/<?php echo htmlspecialchars($it['slug']); ?>.png"
                     alt="" onerror="this.style.display='none'"><?php endif; ?>
                <span><?php echo htmlspecialchars($it['name']); ?></span>
                <em class="gf-left" title="how many you hold">&times;<?php echo (int)$it['have']; ?></em>
              </button>
            <?php else: ?>
              <button type="submit" name="turn" value="heal:<?php echo (int)$it['id']; ?>"
                      class="gf-btn gf-heal" data-sfx="heal">
                <?php if (!empty($it['slug'])): ?><img src="icons/<?php echo htmlspecialchars($it['slug']); ?>.png"
                     alt="" onerror="this.style.display='none'"><?php endif; ?>
                <span>Heal <?php echo (int)$it['pct']; ?>%</span>
                <?php /* "Heal 40%" is not a consumable anyone owns -- it is
                         always salvage -- but unlabelled it read as a new
                         item appearing in the inventory. Same tag the
                         salvaged weapons carry. */
                   if (!empty($it['loot'])): ?><em class="gf-loot"
                     title="taken off an opponent; gone when the run ends">salvage</em><?php endif; ?>
                <em class="gf-left" title="<?php echo empty($it['loot'])
                     ? 'how many you hold' : 'salvaged this run'; ?>">&times;<?php echo (int)$it['have']; ?></em>
              </button>
            <?php endif;
          endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </form>
    <p class="gf-hint">Armour, healing and staking all cost you the turn.
       Weapon uses are rationed for the whole run, not this fight.</p>
    <?php if ($extra !== '') echo $extra; ?>
  <?php endif; ?>

<?php /* THE LOG SITS UNDER THE CHOICES. Above them it pushed the
           buttons down the page as it filled, and the thing a player
           reaches for every turn should not move. */ ?>
  <ul class="gf-log">
    <?php if (empty($tail)): ?>
      <li class="gf-li-empty">Moves will show up here as the fight goes.</li>
    <?php endif; ?>
    <?php foreach (array_reverse($tail) as $e): ?>
      <li class="gf-li gf-<?php echo htmlspecialchars($e['who']); ?> gf-k-<?php echo htmlspecialchars($e['kind']); ?>">
        <span class="gf-who"><?php echo $e['who'] === 'you' ? 'You' : 'Them'; ?></span>
        <?php echo htmlspecialchars(($e['name'] ?? '') !== '' ? $e['name'] . ' ' : ''); ?>
        <strong><?php echo htmlspecialchars($e['text']); ?></strong>
        <?php if (!empty($e['soaked'])): ?>
          <span class="gf-soak">(<?php echo (int)$e['soaked']; ?> soaked)</span>
        <?php endif; ?>
      </li>
    <?php endforeach; ?>
  </ul>
</div>
<?php
}
