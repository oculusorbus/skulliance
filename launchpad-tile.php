<?php
/**
 * launchpad-tile.php -- one tile on the Launchpad.
 *
 * A PARTIAL BECAUSE THERE ARE TWO GRIDS NOW. The full page renders every
 * section; a new account renders a short starter row instead. Two copies of
 * this markup would drift the moment one of them learned something -- the
 * art fallback, the gating chip, the aspect box -- and the copy that drifted
 * would be the one new members see.
 *
 * Expects in scope: $it (a catalogue item), $lp_need, $lp_ok.
 */
?>
				<?php /*
				 * THE ART IS THE PANEL, and its accent came out of the art.
				 *
				 * An <img> rather than a CSS background, for one reason:
				 * onerror. Images deploy by FTP outside this repo, and a
				 * background-image that 404s is a silently empty tile. This
				 * way a missing upload puts the emoji back and the tile is
				 * what it always was, which is the whole reason the
				 * catalogue chose emoji to begin with. Not lazy: this is the
				 * top of the first page after login.
				 */
				$lp_ico = isset($lp_icons[$it[2]]) ? $lp_icons[$it[2]] : null; ?>
				<?php /* No accent of its own: a tile wears its section's, which
				         .lp-section already sets as --lp-accent. A colour per
				         tile made the grid a swatch book. */ ?>
				<a class="lp-tile<?php echo $lp_ok ? '' : ' lp-tile-later'; ?><?php
				      echo $lp_ico ? ' lp-tile-art-on' : ''; ?>"
				   href="<?php echo htmlspecialchars($it[0]); ?>">
					<span class="lp-tile-icon" data-emoji="<?php echo htmlspecialchars($it[1], ENT_QUOTES, 'UTF-8'); ?>"><?php
						if ($lp_ico): ?><img class="lp-tile-art" src="icons/<?php echo $lp_ico; ?>.webp"
							alt="" decoding="async"
							onerror="this.parentNode.textContent=this.parentNode.dataset.emoji;this.closest('.lp-tile').classList.remove('lp-tile-art-on')"><?php
						else: echo $it[1]; endif; ?></span>
					<span class="lp-tile-name"><?php echo htmlspecialchars($it[2]); ?><?php
						/*
						 * HOW MANY TRAIT DROPS THIS GAME STILL HAS TODAY.
						 *
						 * The one thing somebody wants before choosing what
						 * to play, and the reason the full table on
						 * dhcfighters.php was being opened before every
						 * session. Beside the name rather than in the
						 * description, because the description says what the
						 * game IS and this says whether to bother now.
						 *
						 * Silent for a game with no daily count, and for
						 * anyone we cannot read -- it never becomes a
						 * reason the Launchpad does not draw.
						 */
						echo dhcf_drops_badge($conn, $lp_glance_uid, $it[0]); ?></span>
					<span class="lp-tile-desc"><?php echo htmlspecialchars($it[3]); ?></span>
					<?php if (!$lp_ok): ?>
					<span class="lp-tile-need"><?php
						echo htmlspecialchars(player_need_label($lp_need), ENT_QUOTES); ?></span>
					<?php endif; ?>
				</a>
