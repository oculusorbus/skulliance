<?php
/*
 * dhcarena-bracket-render.php -- the bracket, as a thing worth looking at.
 *
 * THE BRACKET IS THE RECRUITMENT. A list of fixtures persuades nobody;
 * a bracket with faces in it, filling in as results land, is the thing
 * people want to be on. So every slot carries the player's avatar and
 * name from the moment they are seeded, and once a match is played it
 * also carries the Crew they actually fielded -- which is the part
 * that makes it a record of what happened rather than a list of names.
 *
 * Pure rendering. It is handed rows and prints them; it reads no
 * database, which is the mistake that cost a live fatal in Gauntlets.
 */

/** One player cell. $p may be null (undecided) or a row with avatar. */
function dhcab_cell($p, $isWinner, $crew = array(), $you = false) {
	$cls = 'dhcab-p' . ($isWinner ? ' is-win' : '') . ($p ? '' : ' is-tbd')
	     . ($you ? ' is-you' : '');
	echo '<div class="' . $cls . '">';
	if (!$p) {
		echo '<span class="dhcab-tbd">&mdash;</span></div>';
		return;
	}
	$img = (!empty($p['discord_id']) && !empty($p['avatar']))
	     ? avatar_url($p['discord_id'], $p['avatar']) : 'icons/skull.png';
	echo '<img class="dhcab-av" src="' . htmlspecialchars($img) . '" alt=""'
	   . ' onerror="this.src=\'icons/skull.png\'">';
	echo '<span class="dhcab-name">' . htmlspecialchars($p['username']) . '</span>';
	if (!empty($p['seed'])) echo '<span class="dhcab-seed">' . (int)$p['seed'] . '</span>';
	/* The Crew they fielded, once there is one to show. */
	if ($crew) {
		echo '<span class="dhcab-crew">';
		foreach (array_slice($crew, 0, 3) as $f) {
			$fi = !empty($f['img']) ? $f['img'] : 'icons/skull.png';
			echo '<img src="' . htmlspecialchars($fi) . '" alt=""'
			   . ' title="' . htmlspecialchars(isset($f['name']) ? $f['name'] : '') . '"'
			   . ' onerror="this.style.display=\'none\'">';
		}
		echo '</span>';
	}
	echo '</div>';
}

/**
 * $rounds is [[match, ...], ...] oldest round first. Each match:
 *   a, b        player rows or null
 *   winner_id   int or null
 *   a_crew/b_crew  arrays of ['img','name']
 *   when        a line of text under the match ('9pm tonight', 'played')
 */
function dhcab_render($rounds, $size, $you_id = 0) {
	echo '<div class="dhcab" style="--dhcab-rounds:' . count($rounds) . '">';
	foreach ($rounds as $ri => $matches) {
		echo '<div class="dhcab-round">';
		echo '<div class="dhcab-rname">' . htmlspecialchars(dhcat_round_name($size, $ri)) . '</div>';
		echo '<div class="dhcab-col">';
		foreach ($matches as $m) {
			$w = isset($m['winner_id']) ? (int)$m['winner_id'] : 0;
			echo '<div class="dhcab-m">';
			dhcab_cell($m['a'], $w && $m['a'] && (int)$m['a']['id'] === $w,
			           isset($m['a_crew']) ? $m['a_crew'] : array(),
			           $you_id && $m['a'] && (int)$m['a']['id'] === (int)$you_id);
			dhcab_cell($m['b'], $w && $m['b'] && (int)$m['b']['id'] === $w,
			           isset($m['b_crew']) ? $m['b_crew'] : array(),
			           $you_id && $m['b'] && (int)$m['b']['id'] === (int)$you_id);
			if (!empty($m['when']))
				echo '<div class="dhcab-when">' . htmlspecialchars($m['when']) . '</div>';
			echo '</div>';
		}
		echo '</div></div>';
	}
	echo '</div>';
}
