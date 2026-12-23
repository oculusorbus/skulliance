<?php
/*
 * db.php for $conn, because the theme list now comes from monstrocity_themes
 * rather than a literal further down this file. See monstrocity-themes-lib.php.
 *
 * IT MUST COME BEFORE THE session_start() BELOW, and that call has to be
 * guarded. db.php starts a session itself when a cookie is present, and a
 * second session_start() raises an E_WARNING -- which, with display_errors on,
 * prints into the top of the page. The guard keeps the old behaviour exactly
 * (a session always exists here, cookie or not) without the warning.
 */
include 'db.php';
if (session_status() !== PHP_SESSION_ACTIVE) session_start();
require_once __DIR__ . '/monstrocity-themes-lib.php';
/* ipfs_gateways() is required INSIDE ensureNFTImageCached() in db.php, so it
   is not defined until that function runs. The page echoes the list into its
   JS, so it has to ask for it directly. */
require_once __DIR__ . '/lib/ipfs-gateways.php';

// Initialize default variables
$member = false;
$elite = false;
$innercircle = false;
$dev = false;

// Restore session from cookie if logged out
if (!isset($_SESSION['logged_in'])) {
    if (isset($_COOKIE['SessionCookie'])) {
        $cookie = $_COOKIE['SessionCookie'];
        $cookieData = json_decode($cookie, true);
        if (is_array($cookieData)) {
            // Merge, not replace -- see skulliance.php's own fix for why.
            $_SESSION = array_merge((array)$_SESSION, $cookieData);
        }
    }
}

$user_id = isset($_SESSION['userData']['user_id']) ? (int)$_SESSION['userData']['user_id'] : 0;

// Process user data only if valid session exists
if (isset($_SESSION['userData']) && is_array($_SESSION['userData'])) {
    extract($_SESSION['userData']);
    if (isset($roles) && is_array($roles) && !empty($roles)) {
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
    }
	if($_SESSION['userData']['discord_id'] == "772831523899965440"){
		$dev = true;
	}
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<?php require_once __DIR__ . '/lib/game-exit.php'; ?>
<?php include __DIR__ . '/lib/favicon-head.php'; ?>
<?php /* SkSfx: one-shot sounds that fire on a phone, and a mute/volume
         control. This page built an <audio> element per sound, which on
         iOS unlocks one element at a time -- so only the cues that
         happened to play inside a gesture ever worked. See sk-sfx.php. */ ?>
<?php include __DIR__ . '/sk-sfx.php'; ?>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Monstrocity | Free Online Match 3 RPG Game | No Download</title>
  <meta name="description" content="Play Monstrocity now! A free online Match 3 RPG game. No download is required. Featuring original artwork from many talented artists and projects on Cardano.">
  <style>
    body {
      font-family: Arial, sans-serif;
      background-color: #121212;
      color: #fff;
      display: flex;
      justify-content: center;
      align-items: center;
      min-height: 100vh;
      margin: 0;
      background-size: cover;
      background-position: center;
  	  background-attachment: fixed;
    }
	
	#theme-select {
	  padding: 5px;
	  margin: 10px 0;
	  background-color: #165777;
	  color: #fff;
	  border: 1px solid black;
	  font-size: 16px;
	  max-width: 265px;
	}

    h2 {
      margin-top: 0px;
      margin-bottom: 10px;
      font-weight: bold;
	  white-space: nowrap;
    }
	
	a {
		color: white;
		font-weight: bold;
		text-decoration: none;
	}

	.game-container {
	  text-align: center;
	  padding: 20px;
	  background-color: #002f44;
	  box-shadow: 0 0 10px rgba(0, 0, 0, 0.5);
	  width: 100%;
	  min-width: 910px;
	  max-width: 1024px;
	  box-sizing: border-box;
	  border-left: 3px solid black;
	  border-right: 3px solid black;
	  display: none; /* Initially hidden */
	  /*
	   * IT HUGS. This was height:100% (twice) with a 2050px cap, so the
	   * tray was as tall as its parent whatever was in it -- and with the
	   * log and the legend collapsible that is most of the page painted
	   * over the background for no reason. height:auto lets the tray end
	   * where the content ends, so closing both reveals the background.
	   *
	   * The 225px of dead space this would otherwise leave is taken off
	   * .legend; see the margin-bottom there.
	   */
	  height: auto;
	  /*
	   * AND IT STAYS AT THE TOP. body is `display:flex; align-items:center`
	   * with min-height:100vh, which never showed while this was
	   * height:100% -- a full-height child has nothing to centre. Now that
	   * it hugs, a short tray (both panels closed) floated in the middle of
	   * the window instead of staying put.
	   *
	   * align-self HERE rather than changing the body's align-items: the
	   * three select containers are body children too, and those ARE meant
	   * to be centred.
	   */
	  align-self: flex-start;
	}

    .game-logo {
      max-width: 300px;
      height: auto;
      margin: 0 auto 10px;
      display: block;
      -webkit-filter: drop-shadow(2px 5px 10px #000);
      filter: drop-shadow(2px 5px 10px #000);
    }


    .turn-indicator {
      font-size: 1.2em;
      margin-bottom: 20px;
      color: #fff;
      position: relative;
      top: 10px;
      font-weight: bold;
    }

    .battlefield {
      display: flex;
      justify-content: space-between;
      align-items: flex-start;
      gap: 20px;
      margin-bottom: 20px;
    }

    .character {
      /*
       * NO PANEL CHROME. This was a 265px box inside 15px of padding and
       * a border, so the card's own content had 265px to work with while
       * the column occupied 297. Dropping the padding, border, radius and
       * fill and widening to 295 gives the portrait and the bar 30px more
       * to use and leaves the column 2px NARROWER than it was.
       *
       * box-sizing is content-box here (the page sets border-box on
       * #game-board and the select cards, not on this), which is why the
       * width goes up rather than staying put: with no padding or border
       * to subtract, 295 is both the content box and the outer box.
       */
      width: 295px;
      text-align: center;
      flex-shrink: 0;
      position: relative;
      top: -225px;
      /*
       * 584, NOT 552. min-height is content-box like the width, so the
       * old card stood 552 + 30 of padding + 2 of border = 584 tall in
       * flow. Leaving it at 552 with the padding gone made the column
       * 32px shorter, and .log and .legend -- which follow .battlefield
       * and carry their own top:-225px -- both rode up by exactly that.
       * MEASURED, not reasoned: 552 moved them, 584 does not.
       */
      min-height: 584px;
    }

	.character img, .character video {
		width: 100%;
	    height: auto;
	    margin-bottom: 10px;
	    transition: transform 0.1slinear, filter 0.5sease;
	    -webkit-filter: drop-shadow(2px 5px 10px #000);
	    filter: drop-shadow(2px 5px 10px #000);
	    min-height: 265px;
	}
    
    .character p{
      font-weight: bold;
    }
    
    .character table {
      width: 100%;
      text-align: left;
	  margin-top: 10px;
    }
    
    .character td{
      padding-top: 5px;
      width: 58%;
      text-align: right;
    }
    
    .character .attribute-label {
      font-weight: bold;
      width: 42%;
      text-align: left;
    }
    
    .character .attribute {
      font-weight: normal;
    }
	
	#player1 img, #player2 img {
	  display: none;
	}
	
	#p1-image:hover {
	  cursor: pointer;
	}
    
    .health-bar {
      width: 100%;
      height: 20px;
      background-color: #525F65;
      overflow: hidden;
      margin: 5px 0;
	  -webkit-filter: drop-shadow(2px 5px 10px #000);
      filter: drop-shadow(2px 5px 10px #000);
	  border: 1px solid black;
	  display: block !important;
	  visibility: visible !important;
	  z-index: 1;
    }

    .health {
      height: 100%;
      background-color: #4CAF50;
      transition: width 0.3s ease;
	  display: block !important;
	  visibility: visible !important;
	  z-index: 2;
    }

    #game-board {
      box-sizing: border-box;		
      display: grid;
      gap: 0.5vh;
      /* NO PADDING, NO FILL. box-sizing is border-box above, so the 1vh
         of padding was taken OUT of the 342px -- removing it hands those
         pixels to the tiles and the board's footprint does not move. */
      box-sizing: border-box;
      user-select: none;
      position: relative;
      touch-action: none;
      width: 342px;
      height: 342px;
      grid-template-columns: repeat(5, 1fr);
      flex-shrink: 0;
      margin-top: 17px;
      border: 1px solid black;
    }

    .tile {
      box-sizing: border-box;
      width: 100%;
      height: 100%;
      display: flex;
      align-items: center;
      justify-content: center;
      font-size: 1.5vh;
      cursor: pointer;
      transition: transform 0.2s ease;
      position: relative;
      background: #444;
      box-sizing: border-box;
      z-index: 1;
      border: 1px solid black;
      /*
       * THE WASH GOES OVER THE COLOUR, NOT INSTEAD OF IT.
       *
       * The five tile colours are set by class (.first-attack and friends
       * below), and background-image composites on top of background-color
       * -- so one rule lights all five and none of them has to be restated
       * here. Same treatment Skull Swap uses; see admin-swaptiles.php.
       *
       * LIGHTER THAN SKULL SWAP'S, deliberately. That board is dark maroons
       * and teals; these are bright material colours, and the highlight
       * that lifts a dark tile blows out an amber one. .26 against .38.
       */
      background-image: linear-gradient(180deg,
          rgba(255,255,255,.20) 0,
          rgba(255,255,255,.04) 45%,
          rgba(0,0,0,.14) 55%,
          rgba(0,0,0,.34) 100%);
      /* Inset but for the last, so the tile keeps its footprint in the grid.
         The top highlight sits just inside the existing 1px black border,
         which is what reads as a bevelled edge rather than a painted line. */
      box-shadow: inset 0 1px 0 rgba(255,255,255,.26),
                  inset 0 -2px 0 rgba(0,0,0,.38),
                  inset 1px 0 0 rgba(255,255,255,.08),
                  inset -1px 0 0 rgba(0,0,0,.24),
                  0 2px 5px rgba(0,0,0,.65);
    }
	
	/*
	 * HOVER LIGHTS THE WHOLE TILE; SELECTION KEEPS THE WHITE EDGE.
	 *
	 * A white border on hover said the same thing .selected says with its
	 * white outline. Hover lifts the face toward you instead, so the two
	 * states differ in kind rather than in thickness.
	 *
	 * Softer than Skull Swap's: these are bright material colours and the
	 * same lift overexposes the amber.
	 *
	 * :not(.game-over) so hovering a finished board cannot put the colour
	 * back into it -- the rule is only saved here by source order, and
	 * source order is not a thing to rely on.
	 */
	.tile:not(.game-over):hover {
		filter: brightness(1.18);
		box-shadow: inset 0 2px 0 rgba(255,255,255,.48),
		            inset 0 -2px 0 rgba(0,0,0,.40),
		            inset 1px 0 0 rgba(255,255,255,.16),
		            inset -1px 0 0 rgba(0,0,0,.26),
		            0 3px 7px rgba(0,0,0,.7);
	}
    
    .tile img {
      /* 75, matching Skull Swap: the emboss needs a margin of lit face
         around the glyph or the bevel has nowhere to show. */
      width: 75%;
      height: 75%;
      object-fit: contain;
      filter: drop-shadow(0 1px 1px rgba(0,0,0,.5));
    }
    
    .legend-tile img {
      width: 100%;
      height: 100%;
      object-fit: contain;
    }

    .tile.game-over {
      filter: grayscale(100%);
    }

    .tile.first-attack { background-color: #4CAF50; }
    .tile.second-attack { background-color: #2196F3; }
    .tile.special-attack { background-color: #FFC107; }
    .tile.power-up { background-color: #9C27B0; }
    .tile.last-stand { background-color: #F44336; }

    .selected {
      transform: scale(1.05);
      outline: 0.25vh solid white;
      outline-offset: -0.25vh;
      z-index: 10;
      pointer-events: none;
    }

    .matched {
      animation: matchAnimation 0.3s ease forwards;
    }

    .falling {
      transition: transform 0.3s ease-out;
    }

	#game-over-container {
	    position: absolute;
	    top: 430px;
	    left: 50%;
	    width: 260px;
	    max-width: 260px;
	    transform: translate(-50%, -50%);
	    text-align: center;
	    z-index: 30;
	    display: none;
	    background: rgba(0, 0, 0, 0.8);
	    padding: 20px;
	}

    #game-over {
      font-size: 48px;
      font-family: Arial;
      color: #ffffff;
      text-shadow: 2px 2px 4px #000;
      margin: 0 0 20px 0;
      animation: gameOverPulse 1s ease-in-out infinite;
    }

    #try-again {
      font-size: 24px;
      font-family: Arial;
      font-weight: bold;
      color: #ffffff;
      background-color: #444;
      border: 2px solid #fff;
      padding: 10px 20px;
      margin: 10px 0;
      cursor: pointer;
      transition: background-color 0.3s ease, transform 0.2s ease;
      width: 250px;
      box-sizing: border-box;
      text-align: center;
    }

    #try-again:hover {
      background-color: #666;
      transform: scale(1.05);
    }
	
    #leaderboard {
      font-size: 24px;
      font-family: Arial;
      font-weight: bold;
      color: #ffffff;
      background-color: #444;
      border: 2px solid #fff;
      padding: 10px 20px;
      margin: 10px 0;
      cursor: pointer;
      transition: background-color 0.3s ease, transform 0.2s ease;
      width: 250px;
      box-sizing: border-box;
      text-align: center;
    }

    #leaderboard:hover {
      background-color: #666;
      transform: scale(1.05);
    }

    @keyframes matchAnimation {
      0% { transform: scale(1); opacity: 1; }
      50% { transform: scale(1.2); opacity: 0.8; }
      100% { transform: scale(0); opacity: 0; }
    }

    @keyframes gameOverPulse {
      0% { transform: scale(1); opacity: 0.8; }
      50% { transform: scale(1.1); opacity: 1; }
      100% { transform: scale(1); opacity: 0.8; }
    }

    /*
     * RIDES WITH THE LOG. Same -225 as .log below, for the reason given at
     * the markup: without it this draws 225px lower than it reads, which
     * lands it inside the log rather than above it (measured: 846-898
     * against a log of 693-916).
     */
    .mc-sound {
      position: relative;
      top: -225px;
      margin-top: 20px;
    }

    /*
     * THE PAGE PAINTS EVERY <button> TEAL AND 150px WIDE. There is a bare
     * `button` rule setting min-width:150px and margin-bottom:20px, and a
     * later one setting background-color and color with !important. The
     * mute control is twenty pixels of glyph, so it arrived as a bright
     * teal slab wider than the slider next to it with the speaker lost in
     * the middle of it -- measured in a render, not guessed.
     *
     * Scoped by id so it outranks the bare element selector, and
     * !important because that is the only thing the page's own !important
     * loses to. Monstrocity is the only page that needs this; the engine's
     * own styling is untouched.
     */
    #mc-sound .sksfx-btn {
      background: none !important;
      color: inherit !important;
      min-width: 0;
      margin: 0;
      padding: 2px 4px;
      font-size: 1rem;
    }
    #mc-sound .sksfx-btn:hover {
      background: none !important;
      box-shadow: none !important;
      transform: none;
    }

    .log {
      margin-top: 20px;
      text-align: left;
      background-color: #165777;
      padding: 10px;
      /* THE SCROLLER IS #battle-log NOW, not this element. As a <details>
         this is the summary AND the body, so scrolling it would carry the
         summary out of view -- and log() has always set battleLog.scrollTop
         to show the newest entry (they are prepended), which did nothing
         while the overflow lived out here. */
      position: relative;
      top: -225px;
      border: 1px solid black;
    }
    
    .log h3 {
      margin: 0 0 10px;
    }

    /*
     * THE LOG AND THE LEGEND ARE <details>, so their heading is a
     * <summary>. This RESTATES the heading look rather than adding
     * `summary` to the three `.log h3, .legend h3, ...` selector lists:
     * editing one of those lists is exactly what left a dangling comma
     * last time and silently restyled both panels.
     *
     * The colour needs !important for the usual reason on this page --
     * `:where(.game-container, .game-container *)` forces an off-white
     * with !important, which beats any normal declaration however
     * specific.
     */
    .log > summary,
    .legend > summary {
      margin: 0;
      padding: 2px 0;
      cursor: pointer;
      list-style: none;                 /* Firefox's own marker */
      color: #00c8a0 !important;
      letter-spacing: 0.04em;
      text-transform: uppercase;
      font-size: 0.85rem;
      font-weight: bold;
      /* A tap on the words must open the panel, not start a text
         selection -- the same thing that made the missions button feel
         dead when you hit the label instead of the gap around it. */
      user-select: none;
      -webkit-user-select: none;
      display: flex;
      align-items: center;
      gap: 8px;
    }
    .log > summary::-webkit-details-marker,
    .legend > summary::-webkit-details-marker { display: none; }
    /* Drawn, not a glyph, so it can rotate and so it cannot pick up a
       font the rest of the page does not have. */
    .log > summary::before,
    .legend > summary::before {
      content: "";
      width: 0;
      height: 0;
      flex-shrink: 0;
      border-left: 5px solid #00c8a0;
      border-top: 4px solid transparent;
      border-bottom: 4px solid transparent;
      transition: transform 0.15s ease;
    }
    .log[open] > summary::before,
    .legend[open] > summary::before { transform: rotate(90deg); }
    @media (prefers-reduced-motion: reduce) {
      .log > summary::before,
      .legend > summary::before { transition: none; }
    }

    #battle-log { list-style: none; padding: 0;
      /* min-height as well as max, so an open log does not resize
         itself as the first few entries arrive. */
      min-height: 150px; max-height: 150px; overflow-y: auto; }
    #battle-log li { margin: 5px 0; opacity: 0; animation: fadeIn 0.5s forwards; }
    @keyframes fadeIn { to { opacity: 1; } }

	button {
	    padding: 10px 20px;
	    background-color: #49BBE3;
	    border: none;
	    cursor: pointer;
	    font-weight: bold;
	    margin-bottom: 20px;
	    min-width: 150px;
	    font-size: 13px;
	}
	
	button:hover {
	    background-color: #54d4ff;
	}

	.legend {
	  /*
	   * -225 TO MATCH THE top:-225px BELOW. A relative offset does not
	   * change flow, so the legend still occupies its unshifted box and
	   * the tray would end 225px below where the legend visibly ends --
	   * which is the whole gap that stops it hugging. This is the only
	   * one of the four shoves that needs it: .legend is the last child,
	   * and everything above it is shifted by the same amount, so their
	   * spacing is untouched.
	   */
	  margin-bottom: -225px;
	  margin-top: 20px;
	  text-align: left;
	  background-color: #165777;
	  padding: 10px;
	  position: relative;
	  top: -225px;
	  border: 1px solid black;
	}

	.legend h3 {
	  margin: 0 0 10px;
	  color: #fff;
	}

	.legend ul {
	  list-style: none;
	  padding: 0;
	  margin: 0;
	}

	.legend li {
	  display: flex; /* Main flex container for the list item */
	  align-items: flex-start; /* Align items at the top */
	  margin: 5px 0;
	  font-size: 0.9em;
	  line-height: 1.4; /* Improve readability with better line spacing */
	}

	.legend-tile {
	  width: 20px;
	  height: 20px;
	  flex-shrink: 0; /* Prevent the tile from shrinking */
	  margin-right: 10px; /* Space between tile and text */
	  display: inline-block;
	  border: 1px solid black;
	  padding: 3px;
	  margin-top: 3px;
	  box-shadow: 0px 2px 5px black;
	}

	/* Nested flex container for the text content */
	.legend li .text-content {
	  display: flex;
	  flex-direction: column; /* Stack the strong and span vertically */
	  flex: 1; /* Take up the remaining space */
	}

	/* Ensure the description text wraps naturally */
	.legend li .text-content span {
	  display: inline; /* Allow natural text wrapping */
	}

    .legend-tile.first-attack { background-color: #4CAF50; }
    .legend-tile.second-attack { background-color: #2196F3; }
    .legend-tile.special-attack { background-color: #FFC107; }
    .legend-tile.power-up { background-color: #9C27B0; }
    .legend-tile.last-stand { background-color: #F44336; }

    .glow-first-attack { box-shadow: 0 0 10px 5px #4CAF50; }
    .glow-second-attack { box-shadow: 0 0 10px 5px #2196F3; }
    .glow-special-attack { box-shadow: 0 0 10px 5px #FFC107; }
    .glow-last-stand { box-shadow: 0 0 10px 5px #F44336; }
    .glow-power-up { box-shadow: 0 0 10px 5px #9C27B0; }
    .glow-recoil { box-shadow: 0 0 10px 5px #FF0000; }
    .winner { animation: bounce 1.5s infinite, pulseGlow 1.5s infinite; }
    .loser { animation: pulseRedGlow 1.5s infinite; }
    /*
     * NO BATTLE-DAMAGED ART? GREY THE BOSS INSTEAD.
     *
     * The damaged swap used to fall back to icons/skull.png, so a boss
     * without a damaged variant turned into a generic skull at the exact
     * moment you beat it. Falling back to the boss's own art with the
     * same grayscale a defeated player gets reads as defeat rather than
     * as a missing file. grayscale(100%) is deliberately the player's
     * treatment, not the boss picker's sepia, which is a different thing.
     */
    #p2-image.no-damaged-art { filter: grayscale(100%); }
    @keyframes bounce {
      0%, 100% { transform: translateY(0); }
      50% { transform: translateY(-10px); }
    }
    @keyframes pulseGlow {
      0% { box-shadow: 0 0 10px 5px #FFD700; }
      50% { box-shadow: 0 0 20px 10px #FFD700; }
      100% { box-shadow: 0 0 10px 5px #FFD700; }
    }
    @keyframes pulseRedGlow {
      0% { box-shadow: 0 0 10px 5px #FF0000; }
      50% { box-shadow: 0 0 20px 10px #FF0000; }
      100% { box-shadow: 0 0 10px 5px #FF0000; }
    }

	#character-select-container {
	  position: fixed;
	  top: 50%;
	  left: 50%;
	  transform: translate(-50%, -50%);
	  background: #002f44;
	  padding: 20px;
	  z-index: 100;
	  width: 100%;
	  height: 100%;
	  overflow-y: auto;
	  display: block; /* Initially visible */
	  border: 3px solid black;
	  text-align: center;
	  overflow-x: hidden;
	}

    #character-select-container h2 {
      text-align: center;
      margin-bottom: 20px;
	  margin-top: 20px;
    }

    .character-option {
      display: inline-block;
      width: 200px;
      margin: 10px;
      padding: 10px;
      background: #165777;
      cursor: pointer;
      transition: transform 0.2s ease, background 0.2s ease;
	  border: 1px solid black;
    }

    .character-option:hover {
      transform: scale(1.05);
      background: #2080ad;
    }

	.character-option img, .character-option video {
	    width: 100%;
	    height: auto;
	    -webkit-filter: drop-shadow(2px 5px 10px #000);
	    filter: drop-shadow(2px 5px 10px #000);
	}

    .character-option p {
      margin: 5px 0;
      font-size: 0.9em;
    }
	
	/* Use more specific class names to avoid conflicts */
	.progress-modal {
	  position: fixed;
	  top: 0;
	  left: 0;
	  width: 100%;
	  height: 100%;
	  background-color: rgba(0, 0, 0, 0.5);
	  display: flex;
	  justify-content: center;
	  align-items: center;
	  z-index: 1000;
	  margin: 0;
	  padding: 0;
	  box-sizing: border-box;
	}

	.progress-modal-content {
	  background-color: #1a1a1a;
	  padding: 20px;
	  text-align: center;
	  color: #fff;
	  font-family: Arial, sans-serif;
	  box-shadow: 0 0 10px rgba(0, 0, 0, 0.8);
	  max-width: 400px;
	  width: 90%;
	  margin: 0;
	  box-sizing: border-box;
	}

	.progress-modal-content p {
	  margin: 0 0 20px 0;
	  font-size: 18px;
	}

	.progress-modal-buttons {
	  display: flex;
	  justify-content: center;
	  gap: 10px;
	}

	.progress-modal-buttons button {
	  padding: 10px 20px;
	  font-size: 16px;
	  cursor: pointer;
	  border: none;
	  transition: background-color 0.3s;
	}

	#progress-resume {
	  background-color: #4CAF50;
	  color: white;
	}

	#progress-resume:hover {
	  background-color: #45a049;
	}

	#progress-start-fresh {
	  background-color: #f44336;
	  color: white;
	}

	#progress-start-fresh:hover {
	  background-color: #da190b;
	}
	
    #flip-p1, #flip-p2 {
		margin-top: 10px;
		margin-bottom: 0px;
		-webkit-filter: drop-shadow(2px 5px 10px #000);
		filter: drop-shadow(2px 5px 10px #000);
	}
	
	#theme-select-button, #select-boss-button {
	  padding: 10px 20px;
	  background-color: #49BBE3;
	  border: none;
	  cursor: pointer;
	  font-weight: bold;
	  font-size: 16px;
	  margin: 10px 0;
	  min-width: 150px;
	  color: black !important;
      -webkit-appearance: none; /* Remove Safari’s default button styling */
      -webkit-text-fill-color: black; /* Override Safari’s default text fill */
	}

	#theme-select-button:hover, #select-boss-button:hover {
	  background-color: #54d4ff;
	}

	#theme-select-container {
	  position: fixed;
	  top: 50%;
	  left: 50%;
	  transform: translate(-50%, -50%);
	  background: #002f44;
	  padding: 20px;
	  z-index: 101; /* Above character-select-container */
	  width: 100%;
	  height: 100%;
	  overflow-y: auto;
	  border: 3px solid black;
	  text-align: center;
	  display: none;
	}
	
	#theme-select-container h2{
		margin-top: 30px;
	}

	#theme-close-button {
	  position: absolute;
	  top: 20px;
	  right: 20px;
	  padding: 10px 20px;
	  background-color: #f44336;
	  border: none;
	  cursor: pointer;
	  font-weight: bold;
	  font-size: 16px;
	  color: #fff;
	}

	#theme-close-button:hover {
	  background-color: #da190b;
	}

	.theme-group {
	  margin: 20px 0;
	  display: flex;
	  flex-wrap: wrap;
	  justify-content: center; /* Center themes horizontally */
	  text-align: center;
	}

	.theme-group h3 {
	  color: #fff;
	  font-size: 1.5em;
	  margin: 10px 0;
	  width: 100%; /* Ensure title spans container */
	  background-color: #165777;
	  padding: 10px;
	  border-top: 1px solid black;
	  border-bottom: 1px solid black;
	  margin-bottom: 30px;
	}

	.theme-option {
	  display: inline-block;
	  width: 350px;
	  height: 275px;
	  margin: 10px;
	  padding: 10px;
	  background-color: #121212; /* Fallback color */
	  background-size: cover;
	  background-position: center;
	  cursor: pointer;
	  transition: transform 0.2s ease, background 0.2s ease;
	  border: 1px solid black;
	  position: relative;
	  overflow: hidden;
	  text-align: center;
	}

	.theme-option:hover {
	  transform: scale(1.05);
	  background-color: rgba(32, 128, 173, 0.2); /* Blend with fallback on hover */
	}

	.theme-option img {
	  max-width: 80%;
	  max-height: 120px;
	  margin: 20px auto;
	  display: block;
	  -webkit-filter: drop-shadow(2px 5px 10px #000);
	  filter: drop-shadow(2px 5px 10px #000);
	}

	.theme-option img:hover::after {
	  content: attr(data-project);
	  position: absolute;
	  background: rgba(0, 0, 0, 0.8);
	  color: #fff;
	  padding: 5px 10px;
	  font-size: 0.8em;
	  bottom: 140px; /* Above title bar */
	  left: 50%;
	  transform: translateX(-50%);
	  z-index: 10;
	}

	.theme-option p {
	  margin: 0;
	  font-size: 0.9em;
	  color: #fff;
	  background: rgba(0, 0, 0, 0.7);
	  padding: 10px;
	  position: absolute;
	  bottom: 0;
	  left: 0;
	  right: 0;
	  text-align: center;
	  box-sizing: border-box;
	}
	
	#boss-battles-button-container {
	  text-align: center;
	  margin: 10px 0 20px 0; /* Reduced top margin, increased bottom margin */
	}
	
	#boss-select-container {
	  position: fixed;
	  top: 50%;
	  left: 50%;
	  transform: translate(-50%, -50%);
	  background: #002f44;
	  padding: 20px;
	  z-index: 102; /* Above theme-select-container (101) */
	  width: 100%;
	  height: 100%;
	  overflow-y: auto;
	  border: 3px solid black;
	  text-align: center;
	  display: none;
	}

	#boss-select-container h2 {
	  text-align: center;
	  margin-bottom: 10px;
	  margin-top: 30px;
	}

	/* Reuse character-option for boss-option */
	.boss-option {
	  display: inline-block;
	  width: 200px;
	  margin: 10px;
	  padding: 10px;
	  background: #165777;
	  cursor: pointer;
	  transition: transform 0.2s ease, background 0.2s ease;
	  border: 1px solid black;
	  position: relative;
	}

	.boss-option:hover {
	  transform: scale(1.05);
	  background: #2080ad;
	}
	
	.boss-option div {
	  max-height: 200px;
	  overflow: hidden;
	  -webkit-filter: drop-shadow(2px 5px 10px #000);
	  filter: drop-shadow(2px 5px 10px #000);
	}

	.boss-option img {
	  width: 100%;
	  height: auto;
	  -webkit-filter: drop-shadow(2px 5px 10px #000);
	  filter: drop-shadow(2px 5px 10px #000);
	}

	.boss-option p {
	  margin: 5px 0;
	  font-size: 0.9em;
	}

	/* Style for non-fightable bosses */
	.boss-option.disabled {
	  opacity: 0.5;
	  cursor: not-allowed;
	}

	.boss-option.disabled:hover {
	  transform: none;
	  background: #165777;
	}
	
	.boss-option table {
	  width: 100%;
	  margin: 5px 0;
	  border-collapse: collapse;
	  font-size: 0.75em;
	  color: #fff;
	}

	.boss-option table td {
	  padding: 2px 5px;
	  text-align: left;
	}

	.boss-option table td:first-child {
	  font-weight: bold;
	  width: 50%;
	}

	.boss-option table td:last-child {
	  text-align: right;
	}

	@media (max-width: 1025px) {
	  .theme-option {
	    width: 250px;
	    height: 200px;
	  }

	  .theme-option img {
	    max-height: 80px;
	    margin: 10px auto;
	  }

	  .theme-option p {
	    font-size: 0.8em;
	    padding: 8px;
	  }
	  #boss-battles-button-container {
	    margin: 5px 0 15px 0; /* Adjusted for mobile */
	  }
	  .theme-select-button {
	    font-size: 14px;
	    padding: 8px 16px;
	    min-width: 120px;
	  }
	  #boss-select-container {
	    width: 90%;
	    padding: 10px;
	  }
	  .boss-option {
	    width: 140px;
	    margin: 5px;
	  }
	  .boss-option p {
	    font-size: 0.8em;
	  }
	  .boss-option table {
	    font-size: 0.75em;
	  }
	}

    @media (max-width: 1025px) {
      .game-container {
        width: 100%;
        min-width: 320px;
        max-width: 100%;
        /* Top padding clears the level/turn pill; avatars follow fine
           since their absolute positioning anchors to .character
           (position:relative), which moves with the flow. */
        padding: 52px 10px 10px;
        max-height: none;
        margin-top: 0px;
        /* Fill the whole viewport so the container's solid #0d2230 is the
           full-screen backdrop on mobile - the pill sits over the
           container's own top padding (no separate strip needed), and no
           themed body background shows above or around the game. */
        min-height: 100vh;
      }
      .character {
        min-height: 100px;
        text-align: right;
        width: 100%;
        max-width: 330px;
        /*
         * 6 AND 11, WAS 5 AND 10. The narrow card sizes itself with its
         * own padding on top of the base rule's 1px border, and that
         * border is gone now -- so without this the card lost 2px in each
         * axis, which pulled the board up 2px and the log and legend 4px.
         * The content is capped at 330 either way, so the extra pixel of
         * padding costs the card nothing and keeps the narrow layout,
         * which is the one tuned against fixed offsets, pixel-identical.
         */
        padding: 6px 11px;
      }
      
      .character h2 {
        text-align: center;
        display: none;
      }
      
      .character img, .character video {
		  width: 85px;
		  height: auto;
          float: left;
          position: absolute;
          left: 15px;
          top: 55px;
		  min-height: 40px;
      }
      
      .character table{
        width: 70%;
        float: right;
		font-size: 13px;
		width: 65%;
      }
      
      .character td {
        padding-top: 0px;
      }
      
      .game-logo {
        opacity: 0;
      }
      
      /*
       * THREE BUTTONS, NOT TWO. #refresh-board was never in this list,
       * so on a phone it stayed visible while its two siblings did not
       * -- and the mobile layout pulls the board up 225px, which leaves
       * anything still in flow here painted across the character panel.
       * Reported as the button sitting on top of the portrait.
       *
       * opacity, not display: these keep the space their boxes reserve,
       * which the rest of the mobile layout is tuned around. The
       * pointer-events is the other half of hiding something that is
       * still in the page -- without it all three are invisible targets
       * sitting over the stats, and #refresh-board restarts the board.
       */
      #restart, #change-character, #refresh-board {
        opacity: 0;
        pointer-events: none;
      }

      .battlefield {
        flex-direction: column;
        align-items: center;
        gap: 0px;
        /* The turn indicator is now a fixed pill (below) instead of an
           in-flow box; preserve the ~44px its box used to reserve so the
           tuned mobile layout (board offset, game-over position) doesn't
           shift. */
        margin-top: 44px;
      }

      .turn-indicator {
        /* Was opacity:0 - mobile users had no level/turn feedback at all.
           Simply unhiding it doesn't work: the board is pulled up 225px
           on mobile and its tiles paint directly over the indicator's
           flow position. Instead it sits as a pill at the top of the
           page. position:absolute (anchored to the document, NOT fixed):
           it must scroll away with the page so it never rides over the
           board when the player scrolls down mid-game. */
        position: absolute;
        top: 10px;
        left: 50%;
        transform: translateX(-50%);
        z-index: 99980;
        margin: 0;
        font-size: 0.85em;
        background: rgba(7, 17, 29, 0.92);
        border: 1px solid rgba(0, 200, 160, 0.45);
        padding: 7px 14px;
        white-space: nowrap;
        max-width: calc(100vw - 110px);
        overflow: hidden;
        text-overflow: ellipsis;
      }

      #game-board {
        /*
         * 330, OR THE SCREEN IF THE SCREEN IS SMALLER. A flat 330 fits
         * every phone from 360 up (15px clear each side at 360), but a
         * 320px device has only 300 between the tray's 10px gutters and
         * the board hung 13px off the edge -- measured, at a real 320px
         * viewport. min() keeps the asked-for 330 everywhere it fits and
         * degrades on the two or three handsets where it does not.
         *
         * 100% AND NOT 100vw: vw includes the scrollbar, so on a narrow
         * desktop window calc(100vw - 20px) is about 15px wider than the
         * space actually available and the board hangs off the edge
         * again. 100% resolves against .battlefield, which is already
         * inside the tray's gutters. aspect-ratio keeps it square, since
         * a percentage HEIGHT cannot resolve against an auto-height
         * parent.
         */
        width: min(330px, 100%);
        height: auto;
        aspect-ratio: 1 / 1;
        position: relative;
        top: -225px;
        margin-top: 0px;
        background: none;
        border: none;
      }

	  .legend {
	    font-size: 0.8em;
	  }

	  .legend-tile {
	    width: 15px;
	    height: 15px;
	  }

	  .legend li {
	    line-height: 1.3; /* Adjust line spacing for smaller screens */
	  }
      
      #game-over-container {
        top: 317px;
        /* Nudge the win/lose modal down so it sits centered over the board
           after the mobile layout shifts (pill + full-viewport container).
           81, WAS 41: the board grew 250 -> 330 and its top edge is fixed,
           so its centre moved down by half of that. Measured -- the modal
           sat 40px high of where it used to relative to the board. */
        margin-top: 81px;
      }

      #character-select-container {
        width: 90%;
        padding: 10px;
      }

      .character-option {
        width: 140px;
        margin: 5px;
      }
	  
	  #flip-p1, #flip-p2 {
		  display: none;
	  }
    }
  </style>

  <!-- ============================================================
       SKULLIANCE PLATFORM SKIN OVERRIDES
       Isolated block, appended last so cascade order wins. Does NOT
       modify the original game CSS above — delete this entire <style>
       block to revert if anything goes sideways.
       Targets only chrome (colors, buttons, panel borders, modals).
       Does NOT touch:
         - tile colors (gameplay-meaningful: first-attack/last-stand/etc.)
         - board layout / sizing
         - animations (.matched, .falling, .winner, .loser, glow-*)
         - character image dimensions
         - turn-indicator positioning
       ============================================================ -->
  <style>
    /* Page background and text — match platform body */
    body {
      background-color: #07111d;
      color: #e8eaed;
    }
    /* Soften every pure-white text in the original game CSS to the
       platform's off-white #e8eaed. Wrapped in :where() so the whole
       selector has specificity 0,0,0,0 — any subsequent rule with even
       1 unit of specificity + !important wins (especially button colors,
       which were getting dragged to off-white when on a teal bg). */
    :where(
      .game-container, .game-container *,
      #character-select-container, #character-select-container *,
      #theme-select-container, #theme-select-container *,
      #boss-select-container, #boss-select-container *,
      .progress-modal, .progress-modal *
    ) {
      color: #e8eaed !important;
    }
    /* Accent restorations — higher specificity than the universal so these
       still win the cascade. */
    .log h3, .legend h3, .character h2,
    #character-select-container h2,
    #theme-select-container h2,
    #boss-select-container h2,
    .theme-group h3,
    #game-over {
      color: #00c8a0 !important;
    }
    /* Secondary metadata text (card paragraphs, attribute labels) softened
       further for hierarchy — matches platform muted-text convention. */
    .character .attribute-label,
    .character-option p,
    .character-option p strong,
    .boss-option p,
    .boss-option p strong,
    .theme-option p {
      color: rgba(232, 234, 237, 0.78) !important;
    }
    /* Battle log — muted body, teal marker */
    #battle-log li {
      color: rgba(232, 234, 237, 0.85) !important;
    }
    #battle-log li::before {
      color: #00c8a0 !important;
    }
    /* Buttons — dark text on teal bg */
    button,
    #try-again,
    #leaderboard,
    #theme-select-button,
    #select-boss-button,
    #progress-resume {
      color: #0a0a0a !important;
    }
    /* Secondary buttons — off-white on neutral.
       The exit control is NOT in this list any more: it is the platform's
       solid teal button now (lib/game-exit.php) and wants dark text on it,
       so an off-white !important here would make it unreadable. */
    #progress-start-fresh,
    #theme-close-button {
      color: #e8eaed !important;
    }

    /* Layering / elevation — three tiers, each lighter than the one below,
       so nested panels read as lifted not buried. Game container picks up
       a subdued teal hue so the whole frame feels Skulliance.
         L1 (body)                    : #07111d  (already set)
         L2 (.game-container surface) : #0d2230  (subdued teal)
         L3 (inner panels)            : #1a3142  (clearly lifted)
    */
    .game-container {
      background-color: #0d2230 !important;
      border-left: 2px solid rgba(0, 200, 160, 0.22) !important;
      border-right: 2px solid rgba(0, 200, 160, 0.22) !important;
      box-shadow: 0 0 24px rgba(0, 0, 0, 0.55), 0 0 0 1px rgba(0, 200, 160, 0.1) !important;
    }
    /* Inner panels: character (gameplay player), battle log, legend,
       game board — all a step lighter than the container so they read as
       cards on a tray, not pits in the floor. The game board (which holds
       the tiles) shares the same elevation; was the legacy #165777 blue. */
    /*
     * .character AND #game-board ARE OUT OF THIS LIST. Both lost their
     * padding, fill, border and radius so the card's content and the tile
     * grid could use the space the chrome was holding; a fill and a
     * hairline on a panel that is not there just paints it back, and a
     * box-shadow still renders on a transparent box, so both would have
     * left a shadow around nothing. .character's own heavier shadow rule
     * went with them. .log and .legend are still panels and keep all of
     * it.
     *
     * #game-board WAS THE LAST SELECTOR IN THIS LIST, and deleting it
     * without the comma left `.character, .log, .legend,` dangling into
     * the `.log h3, .legend h3, .character h2` rule below -- which put
     * uppercase 0.85rem heading styling on the whole log and legend
     * panels. Nothing errored; the legend just quietly lost 121px of
     * height. Caught by measuring, not by reading.
     */
    .log,
    .legend {
      background-color: #1a3142 !important;
      border: 1px solid rgba(0, 200, 160, 0.18) !important;
      box-shadow: 0 4px 14px rgba(0, 0, 0, 0.4) !important;
    }

    /* Heading accents */
    .log h3,
    .legend h3,
    .character h2 {
      color: #00c8a0 !important;
      letter-spacing: 0.04em;
      text-transform: uppercase;
      font-size: 0.85rem;
    }
    .character h2 {
      text-transform: none;
      font-size: 1.05rem;
      letter-spacing: 0;
    }

    /* Generic game button — was off-brand blue (#49BBE3). Skulliance teal. */
    button {
      background-color: #00c8a0 !important;
      color: #0a0a0a !important;
      border: none !important;
      font-weight: 600 !important;
      transition: background-color 0.15s ease, transform 0.15s ease, box-shadow 0.15s ease !important;
    }
    button:hover {
      background-color: #00e6b8 !important;
      transform: translateY(-1px);
      box-shadow: 0 4px 14px rgba(0, 200, 160, 0.35) !important;
    }
    button:active {
      transform: translateY(0);
    }

    /* Primary game-over buttons */
    #try-again,
    #leaderboard {
      background-color: #00c8a0 !important;
      color: #0a0a0a !important;
      border: 2px solid #00c8a0 !important;
      font-family: Arial, sans-serif !important;
    }
    #try-again:hover,
    #leaderboard:hover {
      background-color: #00e6b8 !important;
      border-color: #00e6b8 !important;
      box-shadow: 0 6px 20px rgba(0, 200, 160, 0.4) !important;
    }

    /* Theme + boss-select primary buttons (sit on the start screen) */
    #theme-select-button,
    #select-boss-button {
      background-color: #00c8a0 !important;
      color: #0a0a0a !important;
      border: none !important;
    }
    #theme-select-button:hover,
    #select-boss-button:hover {
      background-color: #00e6b8 !important;
    }

    /* Theme-picker close button — was likely styled red/X. Make it match
       platform modal close treatment. */
    #theme-close-button {
      background: rgba(255, 255, 255, 0.08) !important;
      color: #e8eaed !important;
      border: 1px solid rgba(255, 255, 255, 0.12) !important;
    }
    #theme-close-button:hover {
      background: rgba(255, 70, 70, 0.18) !important;
      border-color: rgba(255, 70, 70, 0.5) !important;
      color: #fff !important;
    }

    /* Progress-resume modal — primary teal, secondary outlined */
    #progress-resume {
      background-color: #00c8a0 !important;
      color: #0a0a0a !important;
      border: none !important;
    }
    #progress-resume:hover {
      background-color: #00e6b8 !important;
    }
    #progress-start-fresh {
      background-color: rgba(255, 255, 255, 0.08) !important;
      color: #e8eaed !important;
      border: 1px solid rgba(255, 255, 255, 0.15) !important;
    }
    #progress-start-fresh:hover {
      background-color: rgba(255, 255, 255, 0.14) !important;
    }

    /* Modal-style overlays — outer backdrop sits at the dark brand
       color (page body #07111d) so it reads as a continuation of the
       page rather than a separate panel. Contrast comes from the inner
       option cards on each screen. Theme-select and progress-modal
       stay at #121212 (slightly darker neutral, focused-stage feel). */
    #character-select-container,
    #theme-select-container,
    #boss-select-container,
    .progress-modal-content {
      border: 1px solid rgba(0, 200, 160, 0.35) !important;
      box-shadow: 0 12px 40px rgba(0, 0, 0, 0.6), 0 0 0 1px rgba(0, 200, 160, 0.1) !important;
    }
    #character-select-container,
    #boss-select-container,
    #theme-select-container {
      /* Dark brand color with subtle teal undertone (R:7,G:17,B:29). The
         pure-gray #121212 made theme-select look flat black next to the
         teal-tinged boss-select. Now both share the same backdrop. */
      background-color: #07111d !important;
    }
    .progress-modal-content {
      background-color: #121212 !important;
    }

    /* Modal headings */
    #character-select-container h2,
    #theme-select-container h2,
    #boss-select-container h2 {
      color: #00c8a0 !important;
      letter-spacing: 0.04em;
    }

    /* Selection cards (character / theme / boss options) — solid muted
       teal outline at rest. Theme cards get a JS-set inline background-image
       (line 2073), so their card bg is forced transparent. Character/boss
       cards have no bg-image — JS just inserts a video/image child — so
       they need a subtle neutral fill to read as cards on the dark modal. */
    .character-option,
    .theme-option,
    .boss-option {
      border: 2px solid #0d6354 !important;
      transition: box-shadow 0.15s ease, transform 0.15s ease, background-color 0.15s ease, border-color 0.15s ease !important;
    }
    .theme-option {
      background-color: transparent !important;
    }
    .character-option,
    .boss-option {
      /* Solid colors instead of rgba — alpha-based fills compositied
         differently as the modal backdrop changed (used to be #121212,
         now #07111d), making the cards nearly invisible. Solid #1a3142
         matches the gameplay inner-panel tier and reads consistently
         regardless of what's behind. */
      background-color: #1a3142 !important;
    }
    .theme-option:hover {
      background-color: transparent !important;
      border-color: #00c8a0 !important;
      box-shadow: 0 8px 22px rgba(0, 200, 160, 0.35) !important;
      transform: translateY(-2px) scale(1.02);
    }
    /* Character-select layout stability:
       - Card has min-height so it doesn't shrink while images are loading
         (NFT artwork can take seconds to fetch from IPFS)
       - Image / video forced to a 1:1 square via aspect-ratio + object-fit:cover
         so non-square NFT art gets cropped to fit instead of breaking the layout
       - Placeholder background (dark teal + centered skull icon) shows behind
         the image element until the actual image renders, with a subtle pulse
         animation so the user knows something's loading.
       Boss-option cards use the same pattern for the boss preview image. */
    .character-option,
    .boss-option {
      min-height: 360px !important;
      box-sizing: border-box !important;
      /* inline-flex (not flex) so cards keep flowing horizontally like the
         original inline-block — flex/block makes them stack vertically. */
      display: inline-flex !important;
      flex-direction: column !important;
      vertical-align: top !important;
    }
    .character-option img,
    .character-option video,
    .boss-option > div > img,
    .boss-option img:not([src*="skull"]) {
      width: 100% !important;
      aspect-ratio: 1 / 1 !important;
      height: auto !important;
      object-fit: cover !important;
      /* Static placeholder — solid bg + centered skull icon. No animation,
         no paint cycles. Hides as soon as the actual image renders on top. */
      background-color: #1a3142;
      background-image: url('/staking/icons/skull.png');
      background-size: 40%;
      background-position: center;
      background-repeat: no-repeat;
      /*
       * ITS OWN COMPOSITING LAYER. On iOS these images report loaded and
       * then intermittently never paint -- the card renders with correct
       * stats and a blank where the art should be, and switching apps
       * (which forces a recomposite) fills it in. That is the signature
       * of a dropped paint, not a failed download, and promoting the
       * element is the standard answer. The page already stacks the usual
       * triggers: aspect-ratio with object-fit on every card, and a
       * grayscale filter on every defeated boss.
       */
      transform: translateZ(0);
    }
    /*
     * Once onload fires, JS adds .loaded and the skull goes -- but the
     * PANEL COLOUR STAYS. It used to clear both, and that is what turned
     * an iOS paint failure into a hole in the card: the image reports
     * loaded, the placeholder is erased, Safari then fails to paint the
     * decoded image, and there is nothing at all behind it. Keeping the
     * colour costs nothing (a painted image covers it completely) and
     * means the worst case is a dark panel instead of a blank.
     */
    .character-option img.loaded,
    .character-option video.loaded,
    .boss-option img.loaded {
      background-image: none !important;
    }
    @media (max-width: 1024px) {
      .character-option,
      .boss-option {
        min-height: 280px !important;
      }
    }
    /* Boss-select project filter — label stacked above the dropdown,
       both centered. */
    .boss-filter-row {
      text-align: center;
      margin: 0 0 18px;
      padding: 0;
      box-sizing: border-box;
      width: 100%;
    }
    .boss-filter-label {
      display: block;
      margin: 0 0 6px;
      color: rgba(232, 234, 237, 0.7) !important;
      font-size: 0.82rem;
      letter-spacing: 0.04em;
      text-transform: uppercase;
    }
    .boss-project-filter {
      display: inline-block;
      min-width: 180px;
      max-width: 240px;
      padding: 8px 12px !important;
      background-color: #1a3142 !important;
      color: #e8eaed !important;
      border: 1px solid rgba(0, 200, 160, 0.35) !important;
      font-size: 0.9rem !important;
      cursor: pointer;
      /* Center the selected-option text in the closed state. The dropdown
         option list (when opened) renders natively per browser and stays
         left-aligned by default. */
      text-align: center;
      text-align-last: center;
    }
    /* Restore left-align inside the option list itself */
    .boss-project-filter option {
      text-align: left;
    }
    .boss-project-filter:focus {
      outline: none;
      border-color: #00c8a0 !important;
      box-shadow: 0 0 0 3px rgba(0, 200, 160, 0.15) !important;
    }
    .boss-option-hidden {
      display: none !important;
    }

    /* Reserve a fixed 2-line slot for the character/boss name so that
       short names (one line) and long names (wrap to two lines) take the
       same vertical space. Names beyond 2 lines clamp with ellipsis. */
    .character-option > p:first-of-type,
    .boss-option > p:first-of-type {
      min-height: 2.8em !important;
      line-height: 1.3 !important;
      margin: 8px 0 4px !important;
      display: -webkit-box !important;
      -webkit-line-clamp: 2;
      -webkit-box-orient: vertical;
      overflow: hidden !important;
      text-overflow: ellipsis;
    }

    .character-option:hover,
    .boss-option:hover {
      /* Solid hover color — clearly brighter than the resting #1a3142
         so the lift is visible regardless of backdrop. */
      background-color: #23485c !important;
      border-color: #00c8a0 !important;
      box-shadow: 0 8px 22px rgba(0, 200, 160, 0.35) !important;
      transform: translateY(-2px) scale(1.02);
    }
    .boss-option.disabled,
    .boss-option.disabled:hover {
      background-color: transparent !important;
      border-color: rgba(255, 255, 255, 0.1) !important;
      box-shadow: none !important;
      transform: none !important;
      opacity: 0.5;
    }

    /* Theme group headings inside theme-select — drop the blue bar bg
       (was #165777, washed out the teal text). Clean section divider with
       a teal underline instead. */
    .theme-group h3 {
      background-color: transparent !important;
      color: #00c8a0 !important;
      border-top: none !important;
      border-bottom: 1px solid rgba(0, 200, 160, 0.3) !important;
      padding: 6px 0 8px !important;
      letter-spacing: 0.06em;
      text-transform: uppercase;
      font-size: 1rem !important;
    }

    /* Theme-group layout: original used the .theme-group itself as a
       flex-wrap container holding [h3, option, option, ...]. JS now wraps
       the options in a .theme-group-row sibling so we can layer the row
       independently of the heading.
         - Mobile / narrow widths: wrap-and-center grid (matches old behavior)
         - Desktop (>=1025px)    : horizontal scroll-snap carousel,
                                    Netflix-style, one row per theme group */
    .theme-group {
      display: block !important;
      margin: 20px 0 !important;
    }
    .theme-group-row-wrapper {
      position: relative;
    }
    .theme-group-row {
      display: flex;
      flex-wrap: wrap;
      justify-content: center;
      gap: 16px;
      padding: 8px 0;
    }
    /* Theme-select modal padding: top matches boss-select container's
       padding (20px) so the "Select Theme" h2 sits at the same vertical
       position as "Select Boss". Bottom is moderate on the container
       (40px); bulk of the "clear of OS chrome" buffer lives on the last
       theme-group's margin-bottom. */
    #theme-select-container {
      padding: 39px 20px 40px !important;
    }
    /* Spacer below the last theme-group inside theme-options so the last
       row's scrollbar sits well clear of OS chrome (taskbar / dock / home
       indicator). Doing it here instead of as container padding-bottom
       keeps the modal's content height predictable. */
    #theme-options > .theme-group:last-child {
      margin-bottom: calc(env(safe-area-inset-bottom, 0px) + 120px) !important;
    }
    /* Hide nav arrows on mobile — the wrapping grid below 1025px doesn't
       need them. */
    @media (max-width: 1024px) {
      .theme-row-nav { display: none; }
    }
    @media (min-width: 1025px) {
      .theme-group-row {
        flex-wrap: nowrap;
        justify-content: flex-start;
        overflow-x: auto;
        overflow-y: hidden;
        /* Proximity (not mandatory) — mandatory was aggressively re-snapping
           when a card's hover-scale slightly shifted its box, causing the
           row to jump on hover. Proximity only snaps when scroll lands
           naturally close to a snap point. */
        scroll-snap-type: x proximity;
        scroll-padding-left: 50px;
        /* Generous horizontal padding so first/last cards have breathing room
           when they hover-scale and so they don't sit underneath the nav
           arrow buttons. */
        padding: 20px 50px 22px;
        scrollbar-color: rgba(0, 200, 160, 0.55) transparent;
        scroll-behavior: smooth;
      }
      /* Chunky scrollbar (64px channel) for easy mouse / trackpad grab.
         Thumb has an 8px transparent border with background-clip padding-box,
         so it visually reads as ~48px thick inside the channel. */
      .theme-group-row::-webkit-scrollbar {
        height: 64px;
      }
      .theme-group-row::-webkit-scrollbar-thumb {
        background: rgba(0, 200, 160, 0.5);
        border: 8px solid transparent;
        background-clip: padding-box;
      }
      .theme-group-row::-webkit-scrollbar-thumb:hover {
        background: rgba(0, 200, 160, 0.8);
        background-clip: padding-box;
        border: 8px solid transparent;
      }
      .theme-group-row::-webkit-scrollbar-track {
        background: rgba(0, 200, 160, 0.08);
      }
      .theme-group-row > .theme-option {
        flex-shrink: 0;
        scroll-snap-align: start;
      }

      /* Edge gradients + arrows are HIDDEN by default. The wrapper gets
         .can-scroll-left / .can-scroll-right from JS only when there's
         actually content to scroll to in that direction. So if a group
         fits entirely on screen, no arrows or fades show. */
      .theme-group-row-wrapper::before,
      .theme-group-row-wrapper::after {
        content: '';
        position: absolute;
        top: 0;
        bottom: 0; /* cover full wrapper height incl. scrollbar — was
                      bottom: 64px which left the bottom of theme cards
                      hanging out past the fade. The scrollbar still grabs
                      fine in its middle since the gradient is only 60px
                      wide at each edge. */
        width: 60px;
        pointer-events: none;
        z-index: 2;
        opacity: 0;
        transition: opacity 0.25s ease;
      }
      .theme-group-row-wrapper::before {
        left: 0;
        background: linear-gradient(90deg, #121212 20%, transparent);
      }
      .theme-group-row-wrapper::after {
        right: 0;
        background: linear-gradient(270deg, #121212 20%, transparent);
      }
      .theme-group-row-wrapper.can-scroll-left::before { opacity: 1; }
      .theme-group-row-wrapper.can-scroll-right::after { opacity: 1; }

      /* Nav arrow buttons — circular, teal-bordered, backdrop-blur.
         Default opacity:0 + pointer-events:none with !important so they
         stay hidden regardless of any cascade interaction until JS adds
         the can-scroll-{left|right} class to the wrapper. */
      .theme-row-nav {
        position: absolute;
        top: calc(50% - 9px); /* offset for the row's bottom padding so it visually centers on cards */
        transform: translateY(-50%);
        width: 44px;
        height: 44px;
        border: 1px solid rgba(0, 200, 160, 0.45) !important;
        background: rgba(7, 17, 29, 0.85) !important;
        color: #00c8a0 !important;
        font-size: 1.8rem !important;
        line-height: 1 !important;
        cursor: pointer !important;
        z-index: 3;
        padding: 0 !important;
        margin: 0 !important;
        min-width: 44px !important;
        backdrop-filter: blur(8px);
        -webkit-backdrop-filter: blur(8px);
        box-shadow: 0 4px 14px rgba(0, 0, 0, 0.5) !important;
        opacity: 0 !important;
        pointer-events: none !important;
        transition: opacity 0.25s ease, background 0.15s, transform 0.15s, border-color 0.15s !important;
      }
      .theme-row-nav:hover {
        background: rgba(0, 200, 160, 0.2) !important;
        border-color: #00c8a0 !important;
        transform: translateY(-50%) scale(1.08) !important;
      }
      .theme-row-nav-prev { left: 6px; }
      .theme-row-nav-next { right: 6px; }
      .theme-group-row-wrapper.can-scroll-left .theme-row-nav-prev,
      .theme-group-row-wrapper.can-scroll-right .theme-row-nav-next {
        opacity: 1 !important;
        pointer-events: auto !important;
      }
    }

    /* Game-over container — looser, matches modal aesthetic */
    #game-over-container {
      box-shadow: 0 12px 40px rgba(0, 0, 0, 0.7) !important;
    }
    #game-over {
      color: #00c8a0 !important;
      text-shadow: 0 2px 12px rgba(0, 200, 160, 0.4);
    }

    /* Health bar — subtle teal glow on the inner fill */
    .health-bar {
      background-color: rgba(0, 0, 0, 0.45) !important;
      border: 1px solid rgba(255, 255, 255, 0.08) !important;
      overflow: hidden;
    }
    .health {
      box-shadow: 0 0 8px rgba(0, 200, 160, 0.35);
    }

    /* Battle log entries — teal markers */
    #battle-log li {
      padding-left: 14px;
      position: relative;
    }
    #battle-log li::before {
      content: '›';
      position: absolute;
      left: 0;
      color: #00c8a0;
      font-weight: 700;
    }

    /* Theme select dropdown / search if present */
    #theme-select {
      background-color: rgba(0, 0, 0, 0.4) !important;
      color: #e8eaed !important;
      border: 1px solid rgba(0, 200, 160, 0.25) !important;
    }

    /* Mobile: drop the container's side borders and outline ring so the
       game surface (and the pill backdrop strip, which shares #0d2230)
       reads as one solid edge-to-edge backdrop across the phone, instead
       of a bordered panel. Placed after the .game-container override above
       so this wins the !important cascade. Desktop keeps its framed look. */
    @media (max-width: 1025px) {
      .game-container {
        border-left: 0 !important;
        border-right: 0 !important;
        box-shadow: none !important;
      }
    }
  </style>

  <?php /* The gradient-and-border layer. It has to sit AFTER the block
           above: that stylesheet is inline, so it is later in the
           document than any <link> and nothing linked could outrank it.
           Delete this line to revert; ?polish=0 turns it off without a
           deploy. */ ?>
  <!-- ============================================================
       THE HEALTH BAR. Isolated block: delete it to revert.
       Only the bar. No layout, no geometry, nothing outside .health-bar
       -- the battlefield's offsets are a tuned system and this does not
       go near them.
       ============================================================ -->
  <style>
/*
 * THE BAR SHOWS THE HIT, NOT JUST THE TOTAL.
 *
 * It was a flat rail with a flat fill, and the figure lived four rows
 * down the stats table, so the bar itself carried no number at all.
 *
 * HEIGHT IS DELIBERATELY UNCHANGED at the original 20px. The narrow
 * layout is tuned against hard-coded offsets (#game-over-container sits
 * at top:317px, the board at top:-225px), so anything that alters a
 * card's height moves furniture three rules away. A taller bar was part
 * of the version that had to be reverted.
 */
.health-bar {
  /* The containing block for the three children below. Everything else
     about the bar -- height, radius, border, margin -- is left alone. */
  position: relative !important;
  /* A groove with a tick every tenth, so a big hit visibly crosses them.
     background-image only: the skin block's background-COLOR still shows
     through underneath and keeps its own value. */
  background-image:
    repeating-linear-gradient(90deg, rgba(0,0,0,.30) 0 1px, rgba(0,0,0,0) 1px 10%),
    linear-gradient(180deg, rgba(0,0,0,.35) 0%, rgba(0,0,0,.08) 100%) !important;
  box-shadow: inset 0 1px 3px rgba(0,0,0,.5) !important;
}
/*
 * THE TRAIL IS THE POINT. It sits behind the fill and follows it down a
 * beat later, so the red strip between them is exactly the damage just
 * taken. You do not read a health bar, you read how far it moved.
 */
.health-trail {
  position: absolute; left: 0; top: 0; bottom: 0; width: 100%;
  background: linear-gradient(180deg, #ff8a8a 0%, #c0392b 100%);
  transition: width .5s cubic-bezier(.33,1,.68,1) .2s;
  z-index: 1;
}
.health {
  /* Absolute so the trail can sit behind it. The fill COLOUR is still
     chosen per-frame by updateHealth(), and box-shadow is deliberately
     not set here so the skin block's teal glow survives. */
  position: absolute !important;
  left: 0; top: 0; bottom: 0;
  height: 100% !important;
  z-index: 2;
  background-image: linear-gradient(180deg, rgba(255,255,255,.3) 0,
      rgba(255,255,255,.06) 48%, rgba(0,0,0,.18) 100%);
}
.hp-num {
  position: absolute; inset: 0; z-index: 3;
  font: bold 11px/1 Arial, Helvetica, sans-serif;
  letter-spacing: .03em;
  font-variant-numeric: tabular-nums;
  pointer-events: none;
}
/*
 * TWO COPIES OF THE SAME FIGURE, STACKED EXACTLY, each clipped to the
 * stretch of bar it can actually be read against. One ink colour cannot
 * work here: the fill runs #00c8a0 -> #ffc800 -> #ff9632 -> #ff5c5c,
 * where white measures between 1.6:1 and 3:1 -- on the yellow it is
 * effectively invisible -- while the empty rail behind it is #525F65,
 * where near-black would be just as bad.
 *
 * Switching one colour at the halfway mark does not fix it either: at
 * 50% the figure sits exactly astride the boundary, which is the worst
 * case and happens in every fight. Clipping two copies is exact at
 * every width, including that one.
 */
.hp-ink {
  position: absolute; inset: 0;
  display: flex; align-items: center; justify-content: center;
  /* Follows the fill, which eases over 0.3s, so the boundary between the
     two inks travels with the edge instead of jumping ahead of it. */
  transition: clip-path .3s ease;
}
/* Over the remaining health. Near-black measures 6.3:1 on the red and
   12.2:1 on the yellow, so this one copy covers all four fills. */
.hp-ink-on {
  /*
   * !important IS REQUIRED HERE, and it is the page's own convention.
   * A few hundred lines up, `:where(.game-container, .game-container *)`
   * sets `color: #e8eaed !important` to soften every pure white in the
   * original game CSS. :where() makes it specificity 0,0,0 -- its
   * comment says as much, and says a later rule with one unit of
   * specificity plus !important is how you win. Without that, BOTH inks
   * came out off-white and the figure sat on the yellow fill with no
   * dark copy and no outline: worse than the single white copy it
   * replaced, which at least kept its black shadow.
   */
  color: #07140f !important;
  text-shadow: 0 1px 0 rgba(255,255,255,.3);
  clip-path: inset(0 calc(100% - var(--hp-pct, 100%)) 0 0);
}
/* Over the empty rail and the damage trail, where white is the legible
   one: 6.5:1 on the #525F65 groove, 4.7:1 on the trail's deep red. */
.hp-ink-off {
  /* Same override, same reason -- it would otherwise be softened to
     #e8eaed too, which is close but not the colour this was measured at. */
  color: #fff !important;
  text-shadow: 0 1px 2px rgba(0,0,0,.95), 0 0 3px rgba(0,0,0,.8);
  clip-path: inset(0 0 0 var(--hp-pct, 100%));
}
  </style>

  <?php include __DIR__ . '/polish-monstrocity.php'; ?>

  <script type="text/javascript">
    // Pass login status to JavaScript
    window.isLoggedIn = <?php echo json_encode(isset($_SESSION['userData']['user_id']) && !empty($_SESSION['userData']['user_id'])); ?>;
	window.userId = <?php echo json_encode($user_id); ?>;
	// Default character roster - single source of truth shared with the server
	// endpoint (monstrocity-default-characters.php). Used for the logged-out
	// fallback and the fetch-failure fallback so the JS never hardcodes stats.
	window.MONSTROCITY_DEFAULT_CHARACTERS = <?php echo json_encode(require __DIR__ . '/monstrocity-default-characters.php'); ?>;
  </script>
</head>
<body>
  <?php if ($user_id): ?>
  <?php game_exit_button(array(
      'label' => 'Exit',
      'aria'  => 'Exit Monstrocity and return to the Skulliance Launchpad',
    /* No rounded corners anywhere on this page any more. */
    'radius' => 0)); ?>
  <?php endif; ?>
  <div class="game-container">
    <div id="game-over-container">
      <div id="game-over"></div>
      <div id="game-over-buttons">
        <button id="try-again"></button>
		<div id="leaderboard-button"></div> <!-- Placeholder for leaderboard form -->
		<?php // Inlined rather than calling db.php's guestSignupPrompt().
		      // THIS FILE DOES NOT INCLUDE db.php -- it is deliberately
		      // standalone (its own session_start() at the top, no header.php
		      // either, see the exit-button comment above). Calling that
		      // helper here was a fatal on an undefined function, which
		      // truncated the page mid-markup: the game silently failed to
		      // render, with nothing in the console because no script ever
		      // reached the browser. Boss battles went with it, same file.
		      // Keep the copy in step with guestSignupPrompt() by hand; there
		      // is no shared definition to lean on from here.
		      if ($user_id <= 0): ?>
		<div class="guest-signup-prompt" style="margin-top:10px;font-size:0.8rem;line-height:1.4;opacity:0.85;text-align:center;max-width:320px;margin-left:auto;margin-right:auto;">
			Playing as a guest &mdash; this run wasn't saved.
			<a href="index.php" style="color:inherit;font-weight:bold;">Log in with Discord</a>
			to get on the leaderboard and earn CARBON.
		</div>
		<?php endif; ?>
      </div>
    </div>
    <img src="https://www.skulliance.io/staking/images/monstrocity/logo.png" alt="Monstrocity Logo" class="game-logo">
    <button id="restart" class="game-button">Restart Level</button>
    <button id="refresh-board" class="game-button" style="display: none;">Refresh Board</button>
    <button id="change-character" class="game-button" style="display: none;">Switch Character</button>
    <div class="turn-indicator" id="turn-indicator">Player 1's Turn</div>

    <div class="battlefield">
	  <div class="character" id="player1">
	      <h2><span id="p1-name"></span></h2>
	      <img id="p1-image" src="" alt="Player 1 Image">
	      <div class="health-bar">
	        <div class="health-trail" id="p1-trail"></div>
	        <div class="health" id="p1-health"></div>
	        <span class="hp-num" id="p1-hpnum"><span class="hp-ink hp-ink-on"></span><span class="hp-ink hp-ink-off"></span></span>
	      </div>
  	      <button id="flip-p1">Flip Player 1 Image</button>
	      <table>
	          <tr><td class="attribute-label">Strength:</td><td class="attribute"><span id="p1-strength"></span></td></tr>
	          <tr><td class="attribute-label">Speed:</td><td class="attribute"><span id="p1-speed"></span></td></tr>
	          <tr><td class="attribute-label">Tactics:</td><td class="attribute"><span id="p1-tactics"></span></td></tr>
	          <tr><td class="attribute-label">Size:</td><td class="attribute"><span id="p1-size"></span></td></tr>
	          <tr><td class="attribute-label">Power-Up:</td><td class="attribute"><span id="p1-powerup"></span></td></tr>
	          <tr><td class="attribute-label">Type:</td><td class="attribute"><span id="p1-type"></span></td></tr>
	      </table>
	  </div>
      <div id="game-board"></div>
	  <div class="character" id="player2">
	      <h2><span id="p2-name"></span></h2>
	      <img id="p2-image" src="" alt="Player 2 Image">
	      <div class="health-bar">
	        <div class="health-trail" id="p2-trail"></div>
	        <div class="health" id="p2-health"></div>
	        <span class="hp-num" id="p2-hpnum"><span class="hp-ink hp-ink-on"></span><span class="hp-ink hp-ink-off"></span></span>
	      </div>
  	      <button id="flip-p2">Flip Opponent Image</button>
	      <table>
	          <tr><td class="attribute-label">Strength:</td><td class="attribute"><span id="p2-strength"></span></td></tr>
	          <tr><td class="attribute-label">Speed:</td><td class="attribute"><span id="p2-speed"></span></td></tr>
	          <tr><td class="attribute-label">Tactics:</td><td class="attribute"><span id="p2-tactics"></span></td></tr>
	          <tr><td class="attribute-label">Size:</td><td class="attribute"><span id="p2-size"></span></td></tr>
	          <tr><td class="attribute-label">Power-Up:</td><td class="attribute"><span id="p2-powerup"></span></td></tr>
	          <tr><td class="attribute-label">Type:</td><td class="attribute"><span id="p2-type"></span></td></tr>
	      </table>
	  </div>
    </div>
    <?php /*
           * THE SOUND CONTROL SITS ABOVE THE BATTLE LOG, which is the one
           * place on this page with room for it. It started at the top of
           * the tray, over the board; the owner wanted it here.
           *
           * IT HAS TO CARRY THE SAME top:-225px THE LOG DOES, and that is
           * not decoration. .character, .log and .legend are all drawn 225
           * pixels above where they flow (see .character's min-height note
           * for what that number is doing). A relative offset does not
           * change flow -- so a control dropped in here WITHOUT the offset
           * reads as being above the log and draws 225px lower, INSIDE it.
           * Measured at 1280: with the offset the control is 621-673 and
           * the log 693-916; without it the control is 846-898, sitting on
           * the log's own entries.
           *
           * Flow is still paid in full, so the log, the legend and the
           * bottom of the tray all move down by exactly this control's
           * height and the legend's -225px hug compensation is untouched.
           */ ?>
    <div id="mc-sound" class="mc-sound"></div>
    <details class="log" open>
      <summary>Battle Log</summary>
      <ul id="battle-log"></ul>
    </details>
	<details class="legend">
	  <summary>Legend</summary>
	  <ul>
	    <li>
	      <span class="legend-tile first-attack"><img src="https://www.skulliance.io/staking/icons/first-attack.png" alt="First Attack"></span>
	      <div class="text-content">
	        <strong>First Attack (Slash): </strong>
	        <span>Deals damage (Strength × 2/3/4 for 3/4/5 tiles)</span>
	      </div>
	    </li>
	    <li>
	      <span class="legend-tile second-attack"><img src="https://www.skulliance.io/staking/icons/second-attack.png" alt="Second Attack"></span>
	      <div class="text-content">
	        <strong>Second Attack (Bite): </strong>
	        <span>Deals damage (Strength × 2/3/4 for 3/4/5 tiles)</span>
	      </div>
	    </li>
	    <li>
	      <span class="legend-tile special-attack"><img src="https://www.skulliance.io/staking/icons/special-attack.png" alt="Special Attack"></span>
	      <div class="text-content">
	        <strong>Special Attack (Shadow Strike): </strong>
	        <span>Deals 1.2× damage (Strength × 2/3/4 for 3/4/5 tiles)</span>
	      </div>
	    </li>
	    <li>
	      <span class="legend-tile power-up"><img src="https://www.skulliance.io/staking/icons/power-up.png" alt="Power Up"></span>
	      <div class="text-content">
	        <strong>Power-Up: </strong>
	        <span>Activates a random powerup (see below)</span>
	      </div>
	    </li>
	    <li>
	      <span class="legend-tile last-stand"><img src="https://www.skulliance.io/staking/icons/last-stand.png" alt="Last Stand"></span>
	      <div class="text-content">
	        <strong>Last Stand: </strong>
	        <span>Deals damage and mitigates 5 damage on the next attack received</span>
	      </div>
	    </li>
	  </ul>
	  <br>
	  <h3>Power-Up Effects</h3>
	  <ul>
	    <li>
	      <div class="text-content">
	        <strong>Heal (Bloody): </strong>
	        <span>Restores 10 HP (reduced by enemy tactics)</span>
	      </div>
	    </li>
	    <li>
	      <div class="text-content">
	        <strong>Boost Attack (Cardano): </strong>
	        <span>Adds +10 damage to the next attack (reduced by enemy tactics)</span>
	      </div>
	    </li>
	    <li>
	      <div class="text-content">
	        <strong>Regenerate (ADA): </strong>
	        <span>Restores 7 HP (reduced by enemy tactics)</span>
	      </div>
	    </li>
	    <li>
	      <div class="text-content">
	        <strong>Minor Regen (None): </strong>
	        <span>Restores 5 HP (reduced by enemy tactics)</span>
	      </div>
	    </li>
	  </ul>
	  <span>Note: Power-up effects are boosted by 50% for a match-4 and 100% for a match-5+.</span>
	  <br>
	  <br>
	  <h3>Combo Bonuses</h3>
	  <ul>
	    <li>
	      <div class="text-content">
	        <strong>Match-4 Bonus: </strong>
	        <span>50% bonus to damage and score for a single match of 4 tiles</span>
	      </div>
	    </li>
	    <li>
	      <div class="text-content">
	        <strong>Match-5+ Bonus: </strong>
	        <span>100% bonus to damage and score for a single match of 5 or more tiles</span>
	      </div>
	    </li>
	    <li>
	      <div class="text-content">
	        <strong>Multi-Match (6–8 tiles): </strong>
	        <span>20% bonus to score for matching 6–8 tiles across multiple matches in a single move (does not apply to cascades)</span>
	      </div>
	    </li>
	    <li>
	      <div class="text-content">
	        <strong>Mega Multi-Match (9+ tiles): </strong>
	        <span>200% bonus to score for matching 9 or more tiles across multiple matches in a single move (does not apply to cascades)</span>
	      </div>
	    </li>
	  </ul>
	  <br>
	  <h3>Character Traits</h3>
	  <ul>
	    <li>
	      <div class="text-content">
	        <strong>Strength: </strong>
	        <span>Determines base damage for attacks (Strength × 2/3/4 for 3/4/5+ tiles)</span>
	      </div>
	    </li>
	    <li>
	      <div class="text-content">
	        <strong>Speed: </strong>
	        <span>Determines turn order at the start of the level (higher Speed goes first; ties broken by Strength)</span>
	      </div>
	    </li>
	    <li>
	      <div class="text-content">
	        <strong>Tactics: </strong>
	        <span>Gives a (Tactics × 10)% chance to halve incoming damage and reduces enemy power-up effects by (Tactics × 5)%</span>
	      </div>
	    </li>
	    <li>
	      <div class="text-content">
	        <strong>Size: </strong>
	        <span>Large: +20% health, -2 Tactics (if Tactics > 1); Medium: No effect; Small: -20% health, +2 Tactics (max 7)</span>
	      </div>
	    </li>
	    <li>
	      <div class="text-content">
	        <strong>Type: </strong>
	        <span>Base: 85 health; Leader: 100 health; Battle Damaged: 70 health</span>
	      </div>
	    </li>
	  </ul>
	</details>

  </div>
    <script>if(location.hash==='#boss'){document.write('<style>#character-select-container{display:none}</style>');}</script>
    <div id="character-select-container">
	  <h1>Match 3 RPG Game</h1>
	  <h2>Staking Info</h2>
  	  <!--<p><a href="https://www.jpg.store/collection/monstrocity" target="_blank">Purchase Monstrocity NFTs</a> to Add More Characters</p>-->
  	  <p><a href="https://www.skulliance.io/staking" target="_blank">Visit Skulliance Staking</a> to Connect Wallet(s) and Load in Qualifying NFTs</p>
  	  <p>Leaderboards, Game Saves, and Rewards are Available to Skulliance Stakers</p>
      <button id="theme-select-button">Select Theme</button>
	  <button id="select-boss-button" style="display: none;">Select Boss</button>
	  <h2>Select Character</h2>
      <div id="character-options"></div>
    </div>
	<!-- New Theme Select Modal -->
	<!-- Theme Select Template (initially empty, built by JS) -->
	<div id="theme-select-container" style="display: none;"></div>
    <div id="boss-select-container" style="display: none;"></div>
  <script>
	  let updatePending = false;
	  // Theme data extracted from original <select>
	  /*
	   * 1025 IS NOT A GUESS, AND IT IS NOT ALLOWED TO DRIFT.
	   *
	   * REPORTED: "Monstrocity background images aren't necessary on mobile.
	   * They are generally large and slow down load times and they're not
	   * even visible behind the game UI on such a small screen."
	   *
	   * Correct, and the stylesheet already proves the second half. The
	   * @media (max-width: 1025px) block gives .game-container
	   * min-height:100vh, and the comment on that rule says why: the tray is
	   * the full-screen backdrop on mobile, so "no themed body background
	   * shows above or around the game". Below 1026px the picture is
	   * provably behind an opaque panel.
	   *
	   * THE NUMBER HAS TO BE THE SAME NUMBER. One breakpoint hidden in CSS
	   * and another hidden in JavaScript is a band of widths where the
	   * background is skipped and visible, or fetched and covered. The
	   * harness reads both out and compares them, so moving one forces the
	   * other.
	   */
	  const MC_NARROW_PX = 1025;
	  const MC_NARROW = window.matchMedia('(max-width: ' + MC_NARROW_PX + 'px)');

	  /*
	   * A theme card paints its background when it is nearly on screen.
	   *
	   * 300px of rootMargin so it arrives before the card does rather than
	   * fading in under the reader -- the picker scrolls horizontally inside
	   * each group row, and IntersectionObserver accounts for a clipping
	   * ancestor, so a card scrolled off to the right counts as out of view
	   * exactly as one below the fold does.
	   *
	   * ONE-SHOT: unobserved as soon as it is painted, because a background
	   * that is already set has nothing left to do and the picker can hold
	   * fifty cards.
	   *
	   * NO OBSERVER, NO CHANGE. A browser without IntersectionObserver gets
	   * what it always got -- every background at once. Slower, and exactly
	   * as it was; a feature that fails by showing nothing would be worse
	   * than the problem.
	   */
	  const mcCardObs = ('IntersectionObserver' in window)
	    ? new IntersectionObserver(function (entries, obs) {
	        entries.forEach(function (e) {
	          if (!e.isIntersecting) return;
	          const el = e.target;
	          if (el.dataset.bg) { el.style.backgroundImage = 'url(' + el.dataset.bg + ')'; }
	          obs.unobserve(el);
	        });
	      }, { rootMargin: '300px' })
	    : null;
	  function mcWatchCard(el) {
	    if (!el.dataset.bg) return;
	    if (mcCardObs) mcCardObs.observe(el);
	    else el.style.backgroundImage = 'url(' + el.dataset.bg + ')';
	  }

	  const themes = [
<?php /* The trailing newline is part of the echoed string, not a line break
         written after the closing tag: a closing tag swallows the newline
         that follows it, so the first version ran the final brace straight
         into the line that closes the array. Keep it inside the echo. */
   /* THE PLAYER'S OWN PROJECTS LEAD THE PICKER. Empty for a logged out
      visitor, which leaves the order exactly as it has always been. */
   echo monstrocity_themes_js($conn, $innercircle, $dev,
                              monstrocity_held_policies($conn, $user_id)) . "\n"; ?>
	  ];
	  
	  function showThemeSelect(game) {
	      console.time('showThemeSelect');
	      let container = document.getElementById('theme-select-container');
	      const characterContainer = document.getElementById('character-select-container');
	      // Hide the level/turn pill on the theme menu too (boss select, reached
	      // from here, inherits the hidden state until gameplay resumes).
	      var _ti = document.getElementById('turn-indicator');
	      if (_ti) _ti.style.visibility = 'hidden';

	      // Clear boss mode state to ensure default game mode
	      game.selectedBoss = null;
	      game.selectedCharacter = null;
	      game.clearBoardState();
	      console.log('showThemeSelect: Cleared boss mode state (selectedBoss, selectedCharacter, board state)');

	      container.innerHTML = `
	          <h2>Select Theme</h2>
	          <div id="boss-battles-button-container" style="display: ${window.isLoggedIn ? 'block' : 'none'};">
	              <button id="boss-battles-button" class="theme-select-button">Boss Battles</button>
	          </div>
	          <div id="theme-options"></div>
	      `;
	      const optionsDiv = document.getElementById('theme-options');

	      container.style.display = 'block';
	      characterContainer.style.display = 'none';
	      // Always start at the top — defensive against any state where
	      // a previous interaction left the modal scrolled, which would
	      // otherwise hide the "Select Theme" header above the viewport.
	      container.scrollTop = 0;

	      game.toggleGameButtons(false);

	      themes.forEach(group => {
	          const groupDiv = document.createElement('div');
	          groupDiv.className = 'theme-group';
	          const groupTitle = document.createElement('h3');
	          groupTitle.textContent = group.group;
	          groupDiv.appendChild(groupTitle);

	          // Wrapper row — wraps as a grid on mobile / narrow viewports,
	          // becomes a horizontal scroll-snap carousel on desktop (>=1025px)
	          // via CSS in the platform-skin override block. The outer wrapper
	          // hosts edge-fade gradients (::before/::after) and the nav arrows.
	          // Arrows + gradients are HIDDEN by default and only revealed when
	          // .can-scroll-left / .can-scroll-right classes are added by JS.
	          const wrapper = document.createElement('div');
	          wrapper.className = 'theme-group-row-wrapper';

	          const prevBtn = document.createElement('button');
	          prevBtn.type = 'button';
	          prevBtn.className = 'theme-row-nav theme-row-nav-prev';
	          prevBtn.setAttribute('aria-label', 'Scroll left');
	          prevBtn.innerHTML = '‹';

	          const nextBtn = document.createElement('button');
	          nextBtn.type = 'button';
	          nextBtn.className = 'theme-row-nav theme-row-nav-next';
	          nextBtn.setAttribute('aria-label', 'Scroll right');
	          nextBtn.innerHTML = '›';

	          const row = document.createElement('div');
	          row.className = 'theme-group-row';

	          group.items.forEach(theme => {
	              const option = document.createElement('div');
	              option.className = 'theme-option';
	              /*
	               * THE CARD BACKGROUNDS ARE THE REAL LOAD, AND THERE ARE
	               * FORTY-NINE OF THEM.
	               *
	               * Every theme that carries a background puts the SAME
	               * 2000x1500-and-up picture behind a 350x275 card -- the
	               * body background and the card art are one file. Measured
	               * on the live server: 3.7MB for Black Flag, ~1.2MB
	               * average, and eleven to fifteen megabytes of decoded
	               * bitmap each. Set on every card at once, that is the
	               * whole picker trying to hold about sixty megabytes of
	               * compressed art and far more than that decoded, on a
	               * screen showing four of them.
	               *
	               * STASHED, NOT SET. A CSS background cannot be told to
	               * load lazily -- loading="lazy" is an <img> attribute and
	               * there is no equivalent -- so the url is parked on the
	               * element and only becomes a background when the card is
	               * near the viewport. Naming it is what fetches it, so not
	               * naming it is the whole mechanism.
	               *
	               * The art is unchanged wherever it is actually looked at:
	               * this is about WHEN, not whether. On a phone the card is
	               * still the picture it always was.
	               */
	              if (theme.background) {
	                  option.dataset.bg = `https://www.skulliance.io/staking/images/monstrocity/${theme.value}/monstrocity.png`;
	              }
	              const logoUrl = `https://www.skulliance.io/staking/images/monstrocity/${theme.value}/logo.png`;
	              option.innerHTML = `
	                  <img src="${logoUrl}" loading="lazy" alt="${theme.title}" data-project="${theme.project}" onerror="this.src='icons/skull.png'">
	                  <p>${theme.title}</p>
	              `;
	              mcWatchCard(option);
	              option.addEventListener('click', () => {
	                  const characterOptions = document.getElementById('character-options');
	                  if (characterOptions) {
	                      characterOptions.innerHTML = '<p style="color: #fff; text-align: center;">Loading new characters...</p>';
	                  }
	                  container.innerHTML = '';
	                  container.style.display = 'none';
	                  characterContainer.style.display = 'block';
	                  game.updateTheme(theme.value);
	              });
	              row.appendChild(option);
	          });

	          // Arrow click handlers — scroll by ~80% of visible width
	          prevBtn.addEventListener('click', function(e) {
	              e.stopPropagation();
	              row.scrollBy({ left: -row.clientWidth * 0.8, behavior: 'smooth' });
	          });
	          nextBtn.addEventListener('click', function(e) {
	              e.stopPropagation();
	              row.scrollBy({ left: row.clientWidth * 0.8, behavior: 'smooth' });
	          });

	          // Toggle can-scroll-left / can-scroll-right classes so CSS can
	          // reveal the appropriate edge gradient + arrow. Arrows + gradients
	          // start hidden and ONLY appear when there's actually content to
	          // scroll to in that direction. Threshold is 50px so the arrow
	          // doesn't reappear when scroll-snap settles to a slightly-positive
	          // scrollLeft after the user releases the scrollbar near the
	          // start (sub-50px positions still count as "at start").
	          function updateNavState() {
	              var canLeft = row.scrollLeft > 50;
	              var canRight = row.scrollLeft + row.clientWidth < row.scrollWidth - 4;
	              wrapper.classList.toggle('can-scroll-left', canLeft);
	              wrapper.classList.toggle('can-scroll-right', canRight);
	          }
	          row.addEventListener('scroll', updateNavState, { passive: true });
	          window.addEventListener('resize', updateNavState);
	          // Belt + suspenders: explicitly reset scroll to 0 in case the
	          // browser tried to restore a position, and run updateNavState
	          // multiple times to catch late layout shifts (image loads,
	          // font swaps, scroll-snap settling).
	          setTimeout(function(){ row.scrollLeft = 0; updateNavState(); }, 50);
	          setTimeout(updateNavState, 300);
	          setTimeout(updateNavState, 800);

	          wrapper.appendChild(prevBtn);
	          wrapper.appendChild(row);
	          wrapper.appendChild(nextBtn);
	          groupDiv.appendChild(wrapper);
	          optionsDiv.appendChild(groupDiv);
	      });

	      const bossButton = document.getElementById('boss-battles-button');
	      if (bossButton) {
	          bossButton.addEventListener('click', () => {
	              console.log('showThemeSelect: Boss Battles button clicked, entering boss mode');
	              showBossSelect(game);
	          });
	      }

	      console.timeEnd('showThemeSelect');
	  }
	  
	  function showBossSelect(game) {
	      console.time('showBossSelect');
	      const lastBossId = game.selectedBoss ? game.selectedBoss.id : null;
	      const container = document.getElementById('boss-select-container');
	      const themeContainer = document.getElementById('theme-select-container');
	      const characterContainer = document.getElementById('character-select-container');

	      console.log('showBossSelect: Entering boss mode');

	      container.innerHTML = `
	          <h2>Select Boss</h2>
	          <button id="boss-close-button" class="theme-select-button" style="margin-bottom: 10px;">Back to Themes</button>
	          <div class="boss-filter-row">
	              <label for="boss-project-filter" class="boss-filter-label">Select Project:</label>
	              <select id="boss-project-filter" class="boss-project-filter">
	                  <option value="__all__">All projects</option>
	              </select>
	          </div>
	          <div id="boss-options"></div>
	      `;
	      const optionsDiv = document.getElementById('boss-options');
	      const projectFilter = document.getElementById('boss-project-filter');

	      container.style.display = 'block';
	      themeContainer.style.display = 'none';
	      characterContainer.style.display = 'none';

	      const closeButton = document.getElementById('boss-close-button');
	      closeButton.addEventListener('click', () => {
	          // Clear boss mode state to ensure default game mode
	          game.selectedBoss = null;
	          game.selectedCharacter = null;
	          game.clearBoardState();
	          console.log('showBossSelect: Back to Themes clicked, cleared boss mode state');
	          container.style.display = 'none';
	          themeContainer.style.display = 'block';
	          showThemeSelect(game);
	      });

	      fetch('ajax/get-bosses.php', {
	          method: 'GET',
	          headers: { 'Content-Type': 'application/json' }
	      })
	          .then(response => {
	              if (!response.ok) {
	                  throw new Error(`HTTP error! Status: ${response.status}`);
	              }
	              return response.json();
	          })
	          .then(bosses => {
	              if (!Array.isArray(bosses) || bosses.length === 0) {
	                  optionsDiv.innerHTML = '<p style="color: #fff; text-align: center;">No bosses available.</p>';
	                  console.warn('showBossSelect: No bosses returned');
	                  return;
	              }

	              const fragment = document.createDocumentFragment();
	              bosses.forEach(boss => {
	                  console.log(`Boss ${boss.name}: playerHealth=${boss.playerHealth} (type: ${typeof boss.playerHealth})`);

	                  const option = document.createElement('div');
	                  option.className = `boss-option`;
	                  option.dataset.bossId = boss.id;
	                  // Tag with project for the filter dropdown to target.
	                  // get-bosses.php returns projectName (camelCase).
	                  option.dataset.project = boss.projectName || 'Unknown';

	                  const isPlayerDead = boss.playerHealth === 0;
	                  const isBossDead = boss.health <= 0;

	                  if (isPlayerDead || isBossDead) {
	                      option.style.pointerEvents = 'none';
	                      if (isBossDead) {
	                          option.style.filter = 'grayscale(100%) sepia(100%) hue-rotate(0deg) saturate(500%)';
	                          option.style.opacity = '0.6';
	                      } else if (isPlayerDead) {
	                          option.style.filter = 'grayscale(100%)';
	                          option.style.opacity = '0.6';
	                      }
	                  }

	                  const imageSrc = boss.imageUrl.startsWith('/') ? boss.imageUrl.substring(1) : boss.imageUrl;

	                  const healthPercentage = (boss.health || 0) / (boss.maxHealth || 100) * 100;
	                  let healthColor;
	                  if (healthPercentage > 75) {
	                      healthColor = '#00c8a0'; // Skulliance teal for full health
	                  } else if (healthPercentage > 50) {
	                      healthColor = '#ffc800'; // Platform yellow
	                  } else if (healthPercentage > 25) {
	                      healthColor = '#ff9632'; // Platform orange
	                  } else {
	                      healthColor = '#ff5c5c'; // Platform red
	                  }

	                  option.innerHTML = `
	                      <p><strong>${boss.name}</strong></p>
	                      <div><img src="${imageSrc}" alt="${boss.name}" loading="lazy" decoding="async"
	                          onload="this.classList.add('loaded')" onerror="this.src='icons/skull.png'"></div>
	                      <div class="health-bar" style="margin-bottom: 10px;">
	                          <div class="health" style="width: ${healthPercentage}%; background-color: ${healthColor}; filter: none;"></div>
	                      </div>
	                      <table>
	                          <tr><td>Health:</td><td>${boss.health}/${boss.maxHealth}</td></tr>
	                          <tr><td>Strength:</td><td>${boss.strength}</td></tr>
	                          <tr><td>Speed:</td><td>${boss.speed}</td></tr>
	                          <tr><td>Tactics:</td><td>${boss.tactics}</td></tr>
	                          <tr><td>Size:</td><td>${boss.size}</td></tr>
	                          <tr><td>Powerup:</td><td>${boss.powerup}</td></tr>
	                          <tr><td>Players:</td><td>${boss.playerCount}</td></tr>
	                          <tr><td>Bounty:</td><td>${boss.bounty} ${boss.currency}</td></tr>
	                      </table>
	                  `;

	                  if (!isPlayerDead && !isBossDead) {
	                      option.addEventListener('click', () => {
	                          console.log(`Boss selected: ${boss.name} (ID: ${boss.id})`);
	                          /* EVERY COLLECTION THE BOSS ACCEPTS. This posted
	                             one policy, so a holder whose NFTs are in the
	                             same project's collection on another chain got
	                             "No qualifying NFT characters" for their own
	                             project's boss. Older payloads have no
	                             `policies`, so fall back to the single one. */
	                          const bossPolicies = (boss.policies && boss.policies.length)
	                              ? boss.policies : [boss.policy];
	                          console.log(`Fetching NFT characters for policies: ${bossPolicies.join(', ')}`);

	                          container.style.display = 'none';

	                          // Clear existing player characters to prevent unrelated characters from being used
	                          game.playerCharacters = [];
	                          console.log('showBossSelect: Cleared game.playerCharacters before fetching NFTs');

	                          fetch('ajax/get-nft-assets.php', {
	                              method: 'POST',
	                              headers: { 'Content-Type': 'application/json' },
	                              body: JSON.stringify({
	                                  policyIds: bossPolicies,
	                                  theme: game.theme
	                              })
	                          })
	                              .then(response => {
	                                  if (!response.ok) {
	                                      throw new Error(`HTTP error! Status: ${response.status}`);
	                                  }
	                                  return response.json();
	                              })
	                              .then(characters => {
	                                  console.log('NFT characters response:', characters);
	                                  if (characters === false || !Array.isArray(characters) || characters.length === 0) {
	                                      console.warn('showBossSelect: No valid NFT characters returned');
	                                      alert('No qualifying NFT characters available for this boss. Please ensure you own the required NFTs.');
	                                      // Return to boss selection instead of showing character select
	                                      container.style.display = 'block';
	                                      characterContainer.style.display = 'none';
	                                      return;
	                                  }
	                                  game.playerCharacters = characters.map(character => game.createCharacter(character));
	                                  console.log(`showBossSelect: Loaded ${game.playerCharacters.length} NFT characters`);
	                                  game.setSelectedBoss(boss);
	                                  characterContainer.style.display = 'block';
	                                  game.showCharacterSelect(true);
	                              })
	                              .catch(error => {
	                                  console.error('showBossSelect: Error fetching NFT characters:', error);
	                                  alert('Error loading NFT characters. Please try again.');
	                                  // Return to boss selection instead of showing character select
	                                  container.style.display = 'block';
	                                  characterContainer.style.display = 'none';
	                              });
	                      });
	                  }

	                  fragment.appendChild(option);
	              });

	              optionsDiv.appendChild(fragment);
	              console.log(`showBossSelect: Rendered ${bosses.length} bosses`);

	              // Populate the project filter dropdown with unique project
	              // names from the loaded bosses, alphabetized.
	              const projects = Array.from(new Set(
	                  bosses.map(b => b.projectName || 'Unknown')
	              )).sort((a, b) => a.localeCompare(b));
	              projects.forEach(p => {
	                  const opt = document.createElement('option');
	                  opt.value = p;
	                  opt.textContent = p;
	                  projectFilter.appendChild(opt);
	              });

	              // Filter logic — toggles a .boss-option-hidden class on cards
	              // whose project doesn't match the selected filter. CSS hides
	              // those, so the layout reflows around the visible ones.
	              projectFilter.addEventListener('change', function() {
	                  const selected = this.value;
	                  optionsDiv.querySelectorAll('.boss-option').forEach(el => {
	                      const matches = selected === '__all__' || el.dataset.project === selected;
	                      el.classList.toggle('boss-option-hidden', !matches);
	                  });
	              });

	              if (lastBossId) {
	                  requestAnimationFrame(() => {
	                      const lastBossEl = optionsDiv.querySelector(`[data-boss-id="${lastBossId}"]`);
	                      if (lastBossEl) lastBossEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
	                  });
	              }
	          })
	          .catch(error => {
	              console.error('showBossSelect: Error fetching bosses:', error);
	              optionsDiv.innerHTML = '<p style="color: #fff; text-align: center;">Error loading bosses. Please try again.</p>';
	          });

	      console.timeEnd('showBossSelect');
	  }
	  
	  const opponentsConfig = [
	      { name: 'Craig', strength: 1, speed: 1, tactics: 1, size: 'Medium', type: 'Base', powerup: 'Minor Regen', theme: 'monstrocity' },
	      { name: 'Merdock', strength: 1, speed: 1, tactics: 1, size: 'Large', type: 'Base', powerup: 'Minor Regen', theme: 'monstrocity' },
	      { name: 'Goblin Ganger', strength: 2, speed: 2, tactics: 2, size: 'Small', type: 'Base', powerup: 'Minor Regen', theme: 'monstrocity' },
	      { name: 'Texby', strength: 2, speed: 2, tactics: 2, size: 'Medium', type: 'Base', powerup: 'Minor Regen', theme: 'monstrocity' },
	      { name: 'Mandiblus', strength: 3, speed: 3, tactics: 3, size: 'Medium', type: 'Base', powerup: 'Regenerate', theme: 'monstrocity' },
	      { name: 'Koipon', strength: 3, speed: 3, tactics: 3, size: 'Medium', type: 'Base', powerup: 'Regenerate', theme: 'monstrocity' },
	      { name: 'Slime Mind', strength: 4, speed: 4, tactics: 4, size: 'Small', type: 'Base', powerup: 'Regenerate', theme: 'monstrocity' },
	      { name: 'Billandar and Ted', strength: 4, speed: 4, tactics: 4, size: 'Medium', type: 'Base', powerup: 'Regenerate', theme: 'monstrocity' },
	      { name: 'Dankle', strength: 5, speed: 5, tactics: 5, size: 'Medium', type: 'Base', powerup: 'Boost Attack', theme: 'monstrocity' },
	      { name: 'Jarhead', strength: 5, speed: 5, tactics: 5, size: 'Medium', type: 'Base', powerup: 'Boost Attack', theme: 'monstrocity' },
	      { name: 'Spydrax', strength: 6, speed: 6, tactics: 6, size: 'Small', type: 'Base', powerup: 'Heal', theme: 'monstrocity' },
	      { name: 'Katastrophy', strength: 7, speed: 7, tactics: 7, size: 'Large', type: 'Base', powerup: 'Heal', theme: 'monstrocity' },
	      { name: 'Ouchie', strength: 7, speed: 7, tactics: 7, size: 'Medium', type: 'Base', powerup: 'Heal', theme: 'monstrocity' },
	      { name: 'Drake', strength: 8, speed: 7, tactics: 7, size: 'Medium', type: 'Base', powerup: 'Heal', theme: 'monstrocity' },
	      { name: 'Craig', strength: 1, speed: 1, tactics: 1, size: 'Medium', type: 'Leader', powerup: 'Minor Regen', theme: 'monstrocity' },
	      { name: 'Merdock', strength: 1, speed: 1, tactics: 1, size: 'Large', type: 'Leader', powerup: 'Minor Regen', theme: 'monstrocity' },
	      { name: 'Goblin Ganger', strength: 2, speed: 2, tactics: 2, size: 'Small', type: 'Leader', powerup: 'Minor Regen', theme: 'monstrocity' },
	      { name: 'Texby', strength: 2, speed: 2, tactics: 2, size: 'Medium', type: 'Leader', powerup: 'Minor Régén', theme: 'monstrocity' },
	      { name: 'Mandiblus', strength: 3, speed: 3, tactics: 3, size: 'Medium', type: 'Leader', powerup: 'Regenerate', theme: 'monstrocity' },
	      { name: 'Koipon', strength: 3, speed: 3, tactics: 3, size: 'Medium', type: 'Leader', powerup: 'Regenerate', theme: 'monstrocity' },
	      { name: 'Slime Mind', strength: 4, speed: 4, tactics: 4, size: 'Small', type: 'Leader', powerup: 'Regenerate', theme: 'monstrocity' },
	      { name: 'Billandar and Ted', strength: 4, speed: 4, tactics: 4, size: 'Medium', type: 'Leader', powerup: 'Regenerate', theme: 'monstrocity' },
	      { name: 'Dankle', strength: 5, speed: 5, tactics: 5, size: 'Medium', type: 'Leader', powerup: 'Boost Attack', theme: 'monstrocity' },
	      { name: 'Jarhead', strength: 5, speed: 5, tactics: 5, size: 'Medium', type: 'Leader', powerup: 'Boost Attack', theme: 'monstrocity' },
	      { name: 'Spydrax', strength: 6, speed: 6, tactics: 6, size: 'Small', type: 'Leader', powerup: 'Heal', theme: 'monstrocity' },
	      { name: 'Katastrophy', strength: 7, speed: 7, tactics: 7, size: 'Large', type: 'Leader', powerup: 'Heal', theme: 'monstrocity' },
	      { name: 'Ouchie', strength: 7, speed: 7, tactics: 7, size: 'Medium', type: 'Leader', powerup: 'Heal', theme: 'monstrocity' },
	      { name: 'Drake', strength: 8, speed: 7, tactics: 7, size: 'Medium', type: 'Leader', powerup: 'Heal', theme: 'monstrocity' }
	  ];
	
	 /*
    const playerCharactersConfig = [
        { name: "Craig", strength: 4, speed: 4, tactics: 4, size: "Medium", type: "Base", powerup: "Regenerate" },
        { name: "Merdock", strength: 4, speed: 4, tactics: 4, size: "Large", type: "Base", powerup: "Regenerate" },
        { name: "Goblin Ganger", strength: 4, speed: 4, tactics: 4, size: "Small", type: "Base", powerup: "Regenerate" },
        { name: "Texby", strength: 4, speed: 4, tactics: 4, size: "Medium", type: "Base", powerup: "Regenerate" },
        { name: "Mandiblus", strength: 4, speed: 4, tactics: 4, size: "Medium", type: "Base", powerup: "Regenerate" },
        { name: "Koipon", strength: 4, speed: 4, tactics: 4, size: "Medium", type: "Base", powerup: "Regenerate" },
        { name: "Slime Mind", strength: 4, speed: 4, tactics: 4, size: "Small", type: "Base", powerup: "Regenerate" },
        { name: "Billandar and Ted", strength: 4, speed: 4, tactics: 4, size: "Medium", type: "Base", powerup: "Regenerate" },
        { name: "Dankle", strength: 4, speed: 4, tactics: 4, size: "Medium", type: "Base", powerup: "Regenerate" },
        { name: "Jarhead", strength: 4, speed: 4, tactics: 4, size: "Medium", type: "Base", powerup: "Regenerate" },
        { name: "Spydrax", strength: 4, speed: 4, tactics: 4, size: "Small", type: "Base", powerup: "Regenerate" },
        { name: "Katastrophy", strength: 4, speed: 4, tactics: 4, size: "Large", type: "Base", powerup: "Regenerate" },
        { name: "Ouchie", strength: 4, speed: 4, tactics: 4, size: "Medium", type: "Base", powerup: "Regenerate" },
        { name: "Drake", strength: 4, speed: 4, tactics: 4, size: "Medium", type: "Base", powerup: "Regenerate" },
        { name: "Craig", strength: 3, speed: 3, tactics: 3, size: "Medium", type: "Leader", powerup: "Regenerate" },
        { name: "Merdock", strength: 3, speed: 3, tactics: 3, size: "Large", type: "Leader", powerup: "Regenerate" },
        { name: "Goblin Ganger", strength: 3, speed: 3, tactics: 3, size: "Small", type: "Leader", powerup: "Regenerate" },
        { name: "Texby", strength: 3, speed: 3, tactics: 3, size: "Medium", type: "Leader", powerup: "Regenerate" },
        { name: "Mandiblus", strength: 3, speed: 3, tactics: 3, size: "Medium", type: "Leader", powerup: "Regenerate" },
        { name: "Koipon", strength: 3, speed: 3, tactics: 3, size: "Medium", type: "Leader", powerup: "Regenerate" },
        { name: "Slime Mind", strength: 3, speed: 3, tactics: 3, size: "Small", type: "Leader", powerup: "Regenerate" },
        { name: "Billandar and Ted", strength: 3, speed: 3, tactics: 3, size: "Medium", type: "Leader", powerup: "Regenerate" },
        { name: "Dankle", strength: 3, speed: 3, tactics: 3, size: "Medium", type: "Leader", powerup: "Regenerate" },
        { name: "Jarhead", strength: 3, speed: 3, tactics: 3, size: "Medium", type: "Leader", powerup: "Regenerate" },
        { name: "Spydrax", strength: 3, speed: 3, tactics: 3, size: "Small", type: "Leader", powerup: "Regenerate" },
        { name: "Katastrophy", strength: 3, speed: 3, tactics: 3, size: "Large", type: "Leader", powerup: "Regenerate" },
        { name: "Ouchie", strength: 3, speed: 3, tactics: 3, size: "Medium", type: "Leader", powerup: "Regenerate" },
        { name: "Drake", strength: 3, speed: 3, tactics: 3, size: "Medium", type: "Leader", powerup: "Regenerate" },
        { name: "Craig", strength: 5, speed: 5, tactics: 5, size: "Medium", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Merdock", strength: 5, speed: 5, tactics: 5, size: "Large", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Goblin Ganger", strength: 5, speed: 5, tactics: 5, size: "Small", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Texby", strength: 5, speed: 5, tactics: 5, size: "Medium", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Mandiblus", strength: 5, speed: 5, tactics: 5, size: "Medium", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Koipon", strength: 5, speed: 5, tactics: 5, size: "Medium", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Slime Mind", strength: 5, speed: 5, tactics: 5, size: "Small", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Billandar and Ted", strength: 5, speed: 5, tactics: 5, size: "Medium", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Dankle", strength: 5, speed: 5, tactics: 5, size: "Medium", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Jarhead", strength: 5, speed: 5, tactics: 5, size: "Medium", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Spydrax", strength: 5, speed: 5, tactics: 5, size: "Small", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Katastrophy", strength: 5, speed: 5, tactics: 5, size: "Large", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Ouchie", strength: 5, speed: 5, tactics: 5, size: "Medium", type: "Battle Damaged", powerup: "Regenerate" },
        { name: "Drake", strength: 5, speed: 5, tactics: 5, size: "Medium", type: "Battle Damaged", powerup: "Regenerate" }
    ];*/

    /*
     * THE FILENAME RULE, AND IT MUST MATCH monstrocity_char_slug() IN
     * monstrocity-themes-lib.php EXACTLY.
     *
     * This used to be name.toLowerCase().replace(/ /g, '-') written out in
     * six places. That turns "Dr. Vape" into "dr.-vape", and the file is
     * dr-vape.png -- so that boss has been showing a broken image in play.
     *
     * Apostrophes are DELETED rather than treated as separators
     * ("Jack O'Treat" -> jack-otreat, confirmed against the server); every
     * other non-alphanumeric run becomes a single hyphen.
     */
    /*
     * IPFS GATEWAYS, FROM THE PLATFORM'S MEASURED LIST.
     *
     * This page used to hardcode https://ipfs.io/ipfs/ in two places, and
     * every theme's stored ipfsPrefixes says the same. ipfs.io ANSWERS 429
     * TO THIS PLATFORM -- measured 2026-10-05 and recorded in
     * lib/ipfs-gateways.php, and confirmed again against a Happy Hoppers
     * poster: filebase 200 in 2.3s, ipfs.io 429, dweb.link 429.
     *
     * So a theme NFT was being fetched from a gateway that refuses us, which
     * is a failed image and a browser retrying it -- the stuttering that was
     * reported. getIPFS() on the PHP side has avoided ipfs.io for exactly
     * this reason for some time; the game never got the message.
     *
     * A theme may still name its own prefix, but the known-dead ones are
     * dropped from whatever it names and the measured list follows as
     * fallback, so no theme can pin itself to a gateway that cannot answer.
     */
    const MONSTROCITY_GATEWAYS = <?php echo json_encode(array_values(ipfs_gateways())); ?>;
    const MONSTROCITY_DEAD_GATEWAYS = ['ipfs.io', 'dweb.link', 'nftstorage.link', 'w3s.link'];

    /*
     * EVERY PLACE AN NFT IMAGE COULD COME FROM, best first.
     *
     *   1. the locally cached copy, when get-nft-assets.php found one. This
     *      is the whole reason My NFTs is reliable and the game was not --
     *      a file off this server, no gateway involved.
     *   2. each measured gateway in turn.
     *   3. the skull, so a dead CID still draws something.
     *
     * THE THEME'S OWN ipfsPrefixes IS IGNORED. Storing a gateway per theme
     * was the wrong shape: it pinned 49 themes to ipfs.io, which refuses
     * this server, and it meant a gateway going bad was a data migration
     * instead of a one-line change in lib/ipfs-gateways.php. The column is
     * left in place but nothing reads it.
     */
    function monstrocityImageChain(config) {
      var out = [];
      if (config && config.localUrl) out.push(config.localUrl);
      if (config && config.ipfs) {
        /*
         * AN ABSOLUTE URL IS THE PICTURE, NOT A CID TO HANG OFF A GATEWAY.
         *
         * nfts.ipfs holds a bare CID for every Cardano and XRPL row, but a
         * whole https URL for a collection that hosts its own art (Solana's
         * OMEN serves from omenati.com) and a data: URI for an inline SVG.
         * Prepending a gateway to either built
         * "https://gateway/ipfs/https://omenati.com/art/01998.jpg" -- every
         * candidate in the chain dead, so the card fell through to the skull
         * and the stats were the only thing that worked.
         *
         * Same split getIPFS() makes in db.php for My NFTs, which is why
         * those images were fine while the game's were not. The local cache
         * above still wins when it has a copy: it keys on md5(ipfs), which
         * works for either form.
         */
        if (/^(https?:\/\/|data:)/i.test(config.ipfs)) {
          out.push(config.ipfs);
        } else {
          MONSTROCITY_GATEWAYS.forEach(function (g) {
            if (MONSTROCITY_DEAD_GATEWAYS.some(function (d) { return g.indexOf(d) !== -1; })) return;
            out.push(g + config.ipfs);
          });
        }
      }
      out.push('icons/skull.png');
      return out;
    }

    /*
     * Step an image to its next candidate. Called from the element's own
     * onerror, NOT from a document listener: these are written as inline
     * handlers, and an inline onerror pre-empts a listener entirely -- the
     * same trap that stopped the avatar repair firing on the leaderboards.
     */
    function monstrocityNextSrc(el) {
      var chain = (el.getAttribute('data-fb') || '').split('|').filter(Boolean);
      var at = parseInt(el.getAttribute('data-fb-at') || '0', 10) + 1;
      if (at >= chain.length) { el.onerror = null; el.src = 'icons/skull.png'; return; }
      el.setAttribute('data-fb-at', at);
      el.src = chain[at];
    }

    function monstrocitySlug(name) {
      return String(name == null ? '' : name)
        .toLowerCase().trim()
        .replace(/['\u2019`]/g, '')        /* apostrophes vanish: Jack O'Treat -> jack-otreat */
        .replace(/[^a-z0-9]+/g, '-')
        .replace(/^-+|-+$/g, '');
    }

    const characterDirections = {
      "Billandar and Ted": "Left",
      "Craig": "Left",
      "Dankle": "Left",
      "Drake": "Right",
      "Goblin Ganger": "Left",
      "Jarhead": "Right",
      "Katastrophy": "Right",
      "Koipon": "Left",
      "Mandiblus": "Left",
      "Merdock": "Left",
      "Ouchie": "Left",
      "Slime Mind": "Right",
      "Spydrax": "Right",
      "Texby": "Left"
    };

    class MonstrocityMatch3 {
		constructor(playerCharactersConfig, initialTheme) {
		    this.isTouchDevice = 'ontouchstart' in window || navigator.maxTouchPoints > 0 || navigator.msMaxTouchPoints > 0;
		    this.width = 5;
		    this.height = 5;
		    this.board = [];
		    this.selectedTile = null;
		    this.gameOver = false;
		    this.currentTurn = null;
		    this.player1 = null;
		    this.player2 = null;
		    this.gameState = 'initializing';
		    this.isDragging = false;
		    this.targetTile = null;
		    this.dragDirection = null;
		    this.offsetX = 0;
		    this.offsetY = 0;
		    this.currentLevel = 1;
		    this.playerCharactersConfig = playerCharactersConfig;
		    this.playerCharacters = [];
		    this.isCheckingGameOver = false;
		    this.tileTypes = ['first-attack', 'second-attack', 'special-attack', 'power-up', 'last-stand'];
		    this.roundStats = [];
		    this.grandTotalScore = 0;
	        this.selectedBoss = null; // New: Store the selected boss
	        this.selectedCharacter = null; // New: Store the selected character for boss battle
		    // Validate theme
		    const validThemes = themes.flatMap(group => group.items).map(item => item.value);
		    const storedTheme = localStorage.getItem('gameTheme');
		    this.theme = storedTheme && validThemes.includes(storedTheme) ? storedTheme : 
		                 initialTheme && validThemes.includes(initialTheme) ? initialTheme : 'monstrocity';
		    console.log('constructor: initialTheme=' + initialTheme + ', storedTheme=' + storedTheme + ', selected theme=' + this.theme);
		    this.baseImagePath = 'images/monstrocity/' + this.theme + '/';
		/*
		 * ONE DEFINITION, DECODED ONCE, rather than an <audio> element
		 * each. The element form is why these were unreliable on a
		 * phone: iOS unlocks elements individually, so whichever cue
		 * happened to fire inside the first gesture worked and the rest
		 * stayed silent for the session. See sk-sfx.php.
		 *
		 * The second number is that cue's own level, so the quiet ones
		 * stay quiet as the slider moves.
		 */
		const MC_SOUNDS = {
		    match:      ['sounds/select.ogg', 0.7],
		    cascade:    ['sounds/select.ogg', 0.5],
		    badMove:    ['sounds/badmove.ogg', 0.6],
		    gameOver:   ['sounds/voice_gameover.ogg', 1],
		    reset:      ['sounds/voice_go.ogg', 1],
		    loss:       ['sounds/skullcoinlose.ogg', 1],
		    win:        ['sounds/voice_levelcomplete.ogg', 1],
		    finalWin:   ['sounds/badgeawarded.ogg', 1],
		    powerGem:   ['sounds/powergem_created.ogg', 0.85],
		    hyperCube:  ['sounds/hypercube_create.ogg', 0.85],
		    multiMatch: ['sounds/speedmatch1.ogg', 0.8]
		};
		if (window.SkSfx) SkSfx.define(MC_SOUNDS);
		/* One call site for every cue, so the engine, the mute and the
		   volume are decided in one place. */
		this.playSound = function (name) { if (window.SkSfx) SkSfx.play(name); };
		/* opts.test plays a cue when the control is touched, so the
		   slider proves itself rather than being adjusted blind. */
		if (window.SkSfx) SkSfx.strip(document.getElementById('mc-sound'), {test: 'match'});

		    this.updateTileSizeWithGap();
		    this.addEventListeners();
		}
		
		// New method to set the selected boss
		setSelectedBoss(boss) {
		    console.log('Boss selected:');
		    console.log('  Name:', boss.name);
		    console.log('  Health:', boss.health, '/', boss.maxHealth);
		    console.log('  Strength:', boss.strength);
		    this.selectedBoss = boss;
		    console.log(`MonstrocityMatch3: Selected boss set to ${boss.name}`);
		}

	    // New method to set the selected character and start the boss battle
	    setSelectedCharacter(character) {
	        this.selectedCharacter = character;
	        console.log(`MonstrocityMatch3: Selected character set to ${character.name}`);
	        this.startBossBattle();
	    }

		async startBossBattle() {
		    console.log('Starting boss battle...');
		    // Boss gameplay starting - restore the pill hidden by select screens.
		    var _ti = document.getElementById('turn-indicator');
		    if (_ti) _ti.style.visibility = 'visible';
		    console.log('Selected Character:', this.selectedCharacter.name);
		    console.log('Selected Boss:', this.selectedBoss.name);
		    console.log('Boss Theme:', this.selectedBoss.theme);

		    // Preload boss and character images
		    const bossExtension = this.selectedBoss.extension || 'png';
		    const bossImageUrl = this.selectedBoss.imageUrl || `images/monstrocity/bosses/${monstrocitySlug(this.selectedBoss.name)}.${bossExtension}`;
		    const bossBattleDamagedUrl = this.selectedBoss.battleDamagedUrl || `images/monstrocity/bosses/battle-damaged/${monstrocitySlug(this.selectedBoss.name)}.${bossExtension}`;
		    const preloadImages = [bossImageUrl, bossBattleDamagedUrl, this.selectedCharacter.imageUrl];
		    preloadImages.forEach(url => {
		        const img = new Image();
		        img.src = url;
		        img.onload = () => console.log(`Preloaded image: ${url}`);
		        img.onerror = () => console.log(`Failed to preload image: ${url}`);
		    });

		    // Ensure the game is using the boss's theme
		    if (this.theme !== this.selectedBoss.theme) {
		        console.warn(`startBossBattle: Theme mismatch (current: ${this.theme}, boss: ${this.selectedBoss.theme}), updating to boss theme`);
		        const validThemes = themes.flatMap(group => group.items).map(item => item.value);
		        if (this.selectedBoss.theme && validThemes.includes(this.selectedBoss.theme)) {
		            await this.updateTheme(this.selectedBoss.theme, true); // Await the theme update
		        }
		    }

		    // Set the logo based on the boss's theme
		    document.querySelector('.game-logo').src = `images/monstrocity/${this.theme}/logo.png`;

		    // Determine boss orientation
		    let bossOrientation = this.selectedBoss.orientation || 'Right';
		    if (bossOrientation === 'Random') {
		        bossOrientation = Math.random() < 0.5 ? 'Left' : 'Right';
		        console.log(`Random boss orientation resolved to: ${bossOrientation}`);
		    }

		    // Determine player orientation
		    let playerOrientation = this.selectedCharacter.orientation || 'Random';
		    if (playerOrientation === 'Random') {
		        playerOrientation = Math.random() < 0.5 ? 'Left' : 'Right';
		        console.log(`Random player orientation resolved to: ${playerOrientation}`);
		    }

		    // Set up player and boss
		    this.player1 = { ...this.selectedCharacter, orientation: playerOrientation };
		    this.player2 = {
		        name: this.selectedBoss.name,
		        strength: this.selectedBoss.strength || 4,
		        speed: this.selectedBoss.speed || 4,
		        tactics: this.selectedBoss.tactics || 4,
		        size: this.selectedBoss.size || 'Medium',
		        type: 'Boss',
		        powerup: this.selectedBoss.powerup || 'Minor Regen',
		        theme: this.selectedBoss.theme || this.theme,
		        imageUrl: bossImageUrl,
		        extension: bossExtension,
		        battleDamagedUrl: bossBattleDamagedUrl,
		        fallbackUrl: 'icons/skull.png',
		        orientation: bossOrientation,
		        health: this.selectedBoss.health,
		        maxHealth: this.selectedBoss.maxHealth,
		        mediaType: this.selectedBoss.mediaType || 'image',
		        isBossBattle: true // Flag to indicate boss battle mode
		    };

		    // Load saved health for the player
		    const userId = window.userId || null;
		    if (userId && this.selectedBoss && this.selectedBoss.id) {
		        try {
		            const response = await fetch('ajax/get-health.php', {
		                method: 'POST',
		                headers: {
		                    'Content-Type': 'application/x-www-form-urlencoded'
		                },
		                body: `user_id=${encodeURIComponent(userId)}&boss_id=${encodeURIComponent(this.selectedBoss.id)}`
		            });
		            const data = await response.json();
		            if (data.success && data.health !== null) {
		                this.player1.health = data.health;
		                console.log(`Loaded saved health: ${this.player1.health}`);
		            } else {
		                this.player1.health = this.player1.maxHealth;
		                console.log('No saved health found, using max health');
		            }
		        } catch (error) {
		            console.error('Error loading health:', error);
		            this.player1.health = this.player1.maxHealth;
		        }
		    } else {
		        this.player1.health = this.player1.maxHealth;
		        console.log('No userId or bossId, using max health');
		    }

		    // Set boss health
		    this.player2.health = this.selectedBoss.health;

		    // Check if either the player or the boss has zero health
		    if (this.player1.health <= 0 || this.player2.health <= 0) {
		        console.log(`startBossBattle: Immediate game over - player1.health=${this.player1.health}, player2.health=${this.player2.health}`);
		        this.gameOver = true;
		        this.gameState = "gameOver";

		        const gameContainer = document.querySelector('.game-container');
		        const gameBoard = document.getElementById('game-board');
		        gameContainer.style.display = 'block';
		        gameBoard.style.visibility = 'visible';
		        this.setBackground();

		        this.updatePlayerDisplay();
		        this.updateOpponentDisplay();

		        // Apply orientation transforms
		        const currentP1Image = document.getElementById('p1-image');
		        const currentP2Image = document.getElementById('p2-image');
		        if (currentP1Image) {
		            currentP1Image.style.transform = this.player1.orientation === 'Left' ? 'scaleX(-1)' : 'none';
		            console.log(`startBossBattle: player1 orientation set to ${this.player1.orientation}, transform: ${currentP1Image.style.transform}`);
		        }
		        if (currentP2Image) {
		            currentP2Image.style.transform = this.player2.orientation === 'Right' ? 'scaleX(-1)' : 'none';
		            console.log(`startBossBattle: player2 orientation set to ${this.player2.orientation}, transform: ${currentP2Image.style.transform}`);
		        }

		        this.updateHealth(this.player1);
		        this.updateHealth(this.player2);

		        battleLog.innerHTML = '';
		        gameOver.textContent = '';

		        // Toggle buttons for boss battle
		        this.toggleGameButtons(true);

		        // Determine win/loss
		        if (this.player1.health <= 0) {
		            gameOver.textContent = "You Lose!";
		            turnIndicator.textContent = "Game Over";
		            // Second game-over path (boss battle resolved before it
		            // starts). Shows the panel directly instead of going
		            // through checkGameOver, so without this the Share button
		            // is either absent or -- worse -- left holding the
		            // PREVIOUS round's href. Safe to call anywhere: it no-ops
		            // when the button isn't on screen.
		            this.updateShareLink(false);
		            log(`${this.player1.name} has no health left and cannot fight!`);
		            this.playSound('loss');
		        } else if (this.player2.health <= 0) {
		            gameOver.textContent = "You Win!";
		            turnIndicator.textContent = "Game Over";
		            this.updateShareLink(true); // see the loss branch above
		            log(`${this.player2.name} has been defeated before the battle begins!`);
		            this.playSound('win');

		            // Set battle-damaged image for player2
		            let damagedUrl = this.player2.battleDamagedUrl || `images/monstrocity/bosses/battle-damaged/${monstrocitySlug(this.player2.name)}.${this.player2.extension || 'png'}`;
		            const p2Image = document.getElementById('p2-image');
		            if (p2Image.tagName === 'IMG') {
		                const p2Prior = p2Image.currentSrc || p2Image.src || '';
		                p2Image.src = damagedUrl;
		                p2Image.onerror = () => {
		                    p2Image.onerror = null;
		                    if (p2Prior) { p2Image.src = p2Prior; p2Image.classList.add('no-damaged-art'); }
		                    else { p2Image.src = this.player2.fallbackUrl; }
		                };
		            }
		            p2Image.classList.add("loser");
		            currentP1Image.classList.add("winner");
		        }

		        // Configure game over button to return to boss selection
		        const tryAgainButton = document.getElementById("try-again");
		        tryAgainButton.textContent = "SELECT BOSS";
		        const newButton = tryAgainButton.cloneNode(true);
		        tryAgainButton.parentNode.replaceChild(newButton, tryAgainButton);
		        newButton.addEventListener('click', () => this.showBossSelectionScreen());

		        document.getElementById("game-over-container").style.display = "block";
		        this.renderBoard();
		        return;
		    }

		    // Log player details
		    console.log('Player 1 Details:', {
		        Name: this.player1.name,
		        Health: `${this.player1.health}/${this.player1.maxHealth}`,
		        Strength: this.player1.strength,
		        Speed: this.player1.speed,
		        Tactics: this.player1.tactics,
		        Size: this.player1.size,
		        Type: this.player1.type,
		        Powerup: this.player1.powerup,
		        Theme: this.player1.theme,
		        Orientation: this.player1.orientation
		    });
		    console.log('Player 2 Details:', {
		        Name: this.player2.name,
		        Health: `${this.player2.health}/${this.player2.maxHealth}`,
		        Strength: this.player2.strength,
		        Speed: this.player2.speed,
		        Tactics: this.player2.tactics,
		        Size: this.player2.size,
		        Type: this.player2.type,
		        Powerup: this.player2.powerup,
		        Theme: this.player2.theme,
		        ImageUrl: this.player2.imageUrl,
		        BattleDamagedUrl: this.player2.battleDamagedUrl,
		        Extension: this.player2.extension,
		        Orientation: this.player2.orientation,
		        IsBossBattle: this.player2.isBossBattle
		    });

		    // Reset game state
		    const gameContainer = document.querySelector('.game-container');
		    const gameBoard = document.getElementById('game-board');
		    gameContainer.style.display = 'block';
		    gameBoard.style.visibility = 'visible';
		    this.setBackground();

		    this.playSound('reset');
		    log('Starting Boss Battle...');

		    this.currentTurn = this.player1.speed > this.player2.speed 
		        ? this.player1 
		        : this.player2.speed > this.player1.speed 
		        ? this.player2 
		        : this.player1.strength >= this.player2.strength 
		        ? this.player1 
		        : this.player2;
		    this.gameState = 'initializing';
		    this.gameOver = false;
		    // Clear the game-over re-entry latch so (re)starting a level always
		    // recovers, even if a prior checkGameOver left it stuck.
		    this.isCheckingGameOver = false;

		    this.roundStats = [];

		    // Remove winner/loser classes
		    const currentP1Image = document.getElementById('p1-image');
		    const currentP2Image = document.getElementById('p2-image');
		    if (currentP1Image) currentP1Image.classList.remove('winner', 'loser');
		    if (currentP2Image) currentP2Image.classList.remove('winner', 'loser');

		    this.updatePlayerDisplay();
		    this.updateOpponentDisplay();

		    // Apply orientation transforms
		    if (currentP1Image) {
		        currentP1Image.style.transform = this.player1.orientation === 'Left' ? 'scaleX(-1)' : 'none';
		        console.log(`startBossBattle: player1 orientation set to ${this.player1.orientation}, transform: ${currentP1Image.style.transform}`);
		    }
		    if (currentP2Image) {
		        currentP2Image.style.transform = this.player2.orientation === 'Right' ? 'scaleX(-1)' : 'none';
		        console.log(`startBossBattle: player2 orientation set to ${this.player2.orientation}, transform: ${currentP2Image.style.transform}`);
		    }

		    this.updateHealth(this.player1);
		    this.updateHealth(this.player2);

		    battleLog.innerHTML = '';
		    gameOver.textContent = '';

		    // Toggle buttons for boss battle
		    this.toggleGameButtons(true);

		    if (this.player1.size !== 'Medium') {
		        log(`${this.player1.name}'s ${this.player1.size} size ${this.player1.size === 'Large' ? 'boosts health to ' + this.player1.maxHealth + ' but dulls tactics to ' + this.player1.tactics : 'drops health to ' + this.player1.maxHealth + ' but sharpens tactics to ' + this.player1.tactics}!`);
		    }
		    if (this.player2.size !== 'Medium') {
		        log(`${this.player2.name}'s ${this.player2.size} size ${this.player2.size === 'Large' ? 'boosts health to ' + this.player2.maxHealth + ' but dulls tactics to ' + this.player2.tactics : 'drops health to ' + this.player2.maxHealth + ' but sharpens tactics to ' + this.player2.tactics}!`);
		    }

		    log(`${this.player1.name} starts with ${this.player1.health}/${this.player1.maxHealth} HP!`);
		    log(`${this.currentTurn.name} goes first!`);

		    this.initBoard();
		    this.gameState = this.currentTurn === this.player1 ? 'playerTurn' : 'aiTurn';
		    turnIndicator.textContent = 'Boss Battle - ' + (this.currentTurn === this.player1 ? 'Player' : 'Boss') + '\'s Turn';

		    if (this.currentTurn === this.player2) {
		        setTimeout(() => this.aiTurn(), 1000);
		    }

		    log(`Boss battle begins: ${this.player1.name} vs ${this.player2.name}!`);
		}
		
		showBossSelectionScreen() {
		    console.log('Navigating to boss selection screen');

		    // Hide game board and game over popup
		    const gameContainer = document.querySelector('.game-container');
		    const gameOverContainer = document.getElementById('game-over-container');
		    gameContainer.style.display = 'none';
		    gameOverContainer.style.display = 'none';

		    // Show boss selection screen
		    const bossSelectContainer = document.getElementById('boss-select-container');
		    if (bossSelectContainer) {
		        bossSelectContainer.style.display = 'block';
		        // Populate the boss selection UI using the global showBossSelect function
		        if (typeof showBossSelect === 'function') {
		            showBossSelect(this); // Pass the game instance
		            console.log('showBossSelectionScreen: Called global showBossSelect');
		        } else {
		            console.error('showBossSelectionScreen: showBossSelect function not found');
		            bossSelectContainer.innerHTML = '<p style="color: #fff; text-align: center;">Error: Boss selection UI unavailable.</p>';
		        }
		    } else {
		        console.error('showBossSelectionScreen: Boss select container (#boss-select-container) not found');
		    }

		    // Reset boss battle state
		    this.selectedBoss = null;
		    this.selectedCharacter = null;
		    this.gameState = 'initializing';
		    this.gameOver = false;
		    battleLog.innerHTML = '';
		    gameOver.textContent = '';
		}
		
		savePlayerHealth() {
		    if (!this.selectedBoss) {
		        console.log('savePlayerHealth: Not a boss battle, skipping');
		        return;
		    }
		    // Assume userId is passed from PHP; if not, we'll fetch it or alert the issue
		    const userId = window.userId || null;
		    if (!userId) {
		        console.warn('savePlayerHealth: userId not defined. Ensure window.userId is set in PHP.');
		        log('Cannot save health: User not logged in or userId missing.');
		        return;
		    }
		    const bossId = this.selectedBoss.id;
		    const health = this.player1.health;
		    console.log(`savePlayerHealth: Saving - userId=${userId}, bossId=${bossId}, health=${health}`);
		    fetch('ajax/save-health.php', {
		        method: 'POST',
		        headers: {
		            'Content-Type': 'application/x-www-form-urlencoded'
		        },
		        body: `user_id=${encodeURIComponent(userId)}&boss_id=${encodeURIComponent(bossId)}&health=${encodeURIComponent(health)}&characterImageUrl=${encodeURIComponent(this.selectedCharacter?.imageUrl || '')}&bossImageUrl=${encodeURIComponent('https://skulliance.io/staking/' + (this.selectedBoss?.imageUrl || ''))}`
		    })
		    .then(response => {
		        console.log('savePlayerHealth: Response status:', response.status);
		        if (!response.ok) {
		            throw new Error(`HTTP error! Status: ${response.status}`);
		        }
		        return response.json();
		    })
		    .then(data => {
		        if (data.success) {
		            console.log('savePlayerHealth: Health saved successfully');
		            log(`Health saved: ${health} HP for ${this.player1.name} vs ${this.selectedBoss.name}`);
		        } else {
		            console.error('savePlayerHealth: Failed to save health:', data.error || 'Unknown error');
		            log(`Failed to save health: ${data.error || 'Server error'}`);
		        }
		    })
		    .catch(error => {
		        console.error('savePlayerHealth: Error saving health:', error);
		        log(`Error saving health: ${error.message}`);
		    });
		}
		
		saveBossHealth() {
		    if (!this.selectedBoss) {
		        console.log('saveBossHealth: Not a boss battle, skipping');
		        return;
		    }
		    const bossId = this.selectedBoss.id;
		    const health = this.player2.health;
		    console.log(`saveBossHealth: Saving - bossId=${bossId}, health=${health}`);
		    fetch('ajax/save-boss-health.php', {
		        method: 'POST',
		        headers: {
		            'Content-Type': 'application/x-www-form-urlencoded'
		        },
		        body: `user_id=${encodeURIComponent(userId)}&boss_id=${encodeURIComponent(bossId)}&health=${encodeURIComponent(health)}&characterImageUrl=${encodeURIComponent(this.selectedCharacter?.imageUrl || '')}&bossImageUrl=${encodeURIComponent('https://skulliance.io/staking/' + (this.selectedBoss?.imageUrl || ''))}`
		    })
		    .then(response => {
		        console.log('saveBossHealth: Response status:', response.status);
		        if (!response.ok) {
		            throw new Error(`HTTP error! Status: ${response.status}`);
		        }
		        return response.json();
		    })
		    .then(data => {
		        if (data.success) {
		            console.log('saveBossHealth: Boss health saved successfully');
		            log(`Boss health saved: ${health} HP for ${this.selectedBoss.name}`);
		        } else {
		            console.error('saveBossHealth: Failed to save boss health:', data.error || 'Unknown error');
		            log(`Failed to save boss health: ${data.error || 'Server error'}`);
		        }
		    })
		    .catch(error => {
		        console.error('saveBossHealth: Error saving boss health:', error);
		        log(`Error saving boss health: ${error.message}`);
		    });
		}
		
		// Save board state for boss battle in localStorage
		saveBoardState() {
		    if (!this.selectedBoss) {
		        console.log('saveBoardState: Not a boss battle, skipping');
		        return;
		    }
		    const userId = window.userId || 'guest'; // Fallback to 'guest' if userId isn't set
		    if (!userId) {
		        console.warn('saveBoardState: userId not defined. Using "guest" as fallback.');
		    }
		    const bossId = this.selectedBoss.id;
		    const key = `boss_board_${userId}_${bossId}`;
    
		    // Serialize the board state (only the tile types)
		    const boardState = this.board.map(row => row.map(tile => ({ type: tile.type })));
		    console.log(`saveBoardState: Saving - key=${key}, boardState=`, boardState);
    
		    try {
		        localStorage.setItem(key, JSON.stringify(boardState));
		        console.log(`saveBoardState: Board state saved successfully for ${this.selectedBoss.name}`);
		        log(`Board state saved for ${this.selectedBoss.name}`);
		    } catch (error) {
		        console.error('saveBoardState: Error saving board state:', error);
		        log(`Error saving board state: ${error.message}`);
		    }
		}

		// Load board state for boss battle from localStorage
		loadBoardState() {
		    if (!this.selectedBoss) {
		        console.log('loadBoardState: Not a boss battle, skipping');
		        return null;
		    }
		    const userId = window.userId || 'guest';
		    if (!userId) {
		        console.warn('loadBoardState: userId not defined. Using "guest" as fallback.');
		    }
		    const bossId = this.selectedBoss.id;
		    const key = `boss_board_${userId}_${bossId}`;
    
		    console.log(`loadBoardState: Loading - key=${key}`);
		    try {
		        const savedBoard = localStorage.getItem(key);
		        if (savedBoard) {
		            const boardState = JSON.parse(savedBoard);
		            console.log(`loadBoardState: Board state loaded successfully:`, boardState);
		            return boardState.map(row => row.map(tile => ({
		                type: tile.type,
		                element: null // Element will be set during render
		            })));
		        } else {
		            console.log('loadBoardState: No saved board state found');
		            return null;
		        }
		    } catch (error) {
		        console.error('loadBoardState: Error loading board state:', error);
		        log(`Error loading board state: ${error.message}`);
		        return null;
		    }
		}
		
		// Clear board state for boss battle from localStorage
		clearBoardState() {
		    if (!this.selectedBoss) {
		        console.log('clearBoardState: Not a boss battle, skipping');
		        return;
		    }
		    const userId = window.userId || 'guest';
		    if (!userId) {
		        console.warn('clearBoardState: userId not defined. Using "guest" as fallback.');
		    }
		    const bossId = this.selectedBoss.id;
		    const key = `boss_board_${userId}_${bossId}`;
    
		    console.log(`clearBoardState: Clearing - key=${key}`);
		    try {
		        localStorage.removeItem(key);
		        console.log(`clearBoardState: Board state cleared successfully for ${this.selectedBoss.name}`);
		        log(`Board state cleared for ${this.selectedBoss.name}`);
		    } catch (error) {
		        console.error('clearBoardState: Error clearing board state:', error);
		        log(`Error clearing board state: ${error.message}`);
		    }
		}
		
		refreshBoard() {
		    console.log('refreshBoard: Unsticking game board for boss battle');
    
		    // Clear stale input states
		    this.isDragging = false;
		    this.selectedTile = null;
		    this.targetTile = null;

		    // Clear existing tile event listeners
		    const tiles = document.querySelectorAll('.tile');
		    tiles.forEach(tile => {
		        tile.removeEventListener('mousedown', this.handleMouseDown);
		        tile.removeEventListener('touchstart', this.handleTouchStart);
		    });

		    // Re-render the current board without changing tiles
		    this.renderBoard();

		    // Ensure game state and turn indicator are consistent
		    this.gameState = this.currentTurn === this.player1 ? 'playerTurn' : 'aiTurn';
		    turnIndicator.textContent = 'Boss Battle - ' + (this.currentTurn === this.player1 ? 'Player' : 'Boss') + '\'s Turn';
    
		    // Log the action and state for debugging
		    console.log('refreshBoard: Board state preserved', {
		        player1: this.player1.name,
		        player2: this.player2.name,
		        currentTurn: this.currentTurn.name,
		        gameState: this.gameState
		    });
		    log('Board unstuck. Continue the battle!');
    
		    // Trigger AI turn if it's the boss's turn
		    if (this.currentTurn === this.player2) {
		        setTimeout(() => this.aiTurn(), 1000);
		    }
		}
		
		toggleGameButtons(isBossBattle) {
		    console.log(`toggleGameButtons: Setting buttons for ${isBossBattle ? 'boss battle' : 'theme game'}`);
		    const gameContainer = document.querySelector('.game-container');
		    if (!gameContainer) {
		        console.error('toggleGameButtons: game-container not found');
		        return;
		    }

		    const restartButton = document.getElementById('restart');
		    const refreshButton = document.getElementById('refresh-board');
		    const changeCharacterButton = document.getElementById('change-character');

		    if (!restartButton || !refreshButton || !changeCharacterButton) {
		        console.warn('toggleGameButtons: One or more buttons not found', {
		            restart: !!restartButton,
		            refresh: !!refreshButton,
		            changeCharacter: !!changeCharacterButton
		        });
		        return;
		    }

		    restartButton.style.display = isBossBattle ? 'none' : 'inline-block';
		    refreshButton.style.display = isBossBattle ? 'inline-block' : 'none';
		    changeCharacterButton.style.display = this.playerCharacters.length > 1 ? 'inline-block' : 'none';

		    console.log(`toggleGameButtons: Buttons set - restart: ${restartButton.style.display}, refresh: ${refreshButton.style.display}, change: ${changeCharacterButton.style.display}`);
		}
		
		// Simple hash function for tamper-proofing
		createBoardHash(board) {
		  let hash = 0;
		  const str = JSON.stringify(board.map(row => row.map(tile => tile.type)));
		  for (let i = 0; i < str.length; i++) {
		    hash = ((hash << 5) - hash) + str.charCodeAt(i);
		    hash |= 0; // Convert to 32-bit integer
		  }
		  return hash.toString();
		}

		// Save board to localStorage
		saveBoard() {
		  const boardState = {
		    level: this.currentLevel,
		    board: this.board.map(row => row.map(tile => ({ type: tile.type }))), // Store only tile types
		    hash: this.createBoardHash(this.board)
		  };
		  localStorage.setItem(`board_level_${this.currentLevel}`, JSON.stringify(boardState));
		}

		// Load board from localStorage
		loadBoard() {
		  const key = `board_level_${this.currentLevel}`;
		  const boardState = JSON.parse(localStorage.getItem(key));
		  if (boardState && boardState.level === this.currentLevel) {
		    const expectedHash = this.createBoardHash(boardState.board);
		    if (boardState.hash === expectedHash) {
		      return boardState.board.map(row => row.map(tile => ({
		        type: tile.type,
		        element: null // Element will be set during render
		      })));
		    } else {
		      console.warn(`loadBoard: Invalid hash for level ${this.currentLevel}, generating new board`);
		    }
		  }
		  return null;
		}

		// Clear board from localStorage
		clearBoard() {
		  localStorage.removeItem(`board_level_${this.currentLevel}`);
		}
		  
		  async init() {
		      console.log("init: Starting async initialization");
		      // Initialize playerCharacters here after theme is set
		      this.playerCharacters = this.playerCharactersConfig.map(config => this.createCharacter(config));
		      await this.showCharacterSelect(true);

		      const progressData = await this.loadProgress();
		      const { loadedLevel, loadedScore, hasProgress } = progressData;

		      if (hasProgress) {
		        console.log(`init: Prompting with loadedLevel=${loadedLevel}, loadedScore=${loadedScore}`);
		        const userChoice = await this.showProgressPopup(loadedLevel, loadedScore);
		        if (userChoice) {
		          this.currentLevel = loadedLevel;
		          this.grandTotalScore = loadedScore;
		          log(`Resumed at Level ${this.currentLevel}, Score ${this.grandTotalScore}`);
		        } else {
		          this.currentLevel = 1;
		          this.grandTotalScore = 0;
		          await this.clearProgress();
		          log(`Starting fresh at Level 1`);
		        }
		      } else {
		        this.currentLevel = 1;
		        this.grandTotalScore = 0;
		        log(`No saved progress found, starting at Level 1`);
		      }

		      console.log("init: Async initialization completed");
		    }
			
	  	// Set background based on current theme
			setBackground() {
			  const themeData = themes.flatMap(group => group.items).find(item => item.value === this.theme);
			  const backgroundUrl = `images/monstrocity/${this.theme}/monstrocity.png`;
			  /*
			   * NOT ON A PHONE. These are 2000x1500 and up -- measured on the
			   * live server: 2465x1500 for the house theme, 2000x1500 for
			   * Black Flag at 3.7MB, up to fifteen megabytes of DECODED
			   * bitmap each, which is what actually costs the device (width x
			   * height x 4, and nothing to do with how well the PNG
			   * compressed). Behind an opaque full-screen tray, for nothing.
			   *
			   * NEVER SET, RATHER THAN SET AND HIDDEN. A background-image on
			   * an element that is painted over is still fetched and still
			   * decoded -- the browser has no way to know it will not be
			   * seen. The only thing that keeps a CSS background off the wire
			   * is not naming it.
			   */
			  if (themeData && themeData.background && !MC_NARROW.matches) {
			    document.body.style.backgroundImage = `url(${backgroundUrl})`;
			    document.body.style.backgroundSize = 'cover';
			    document.body.style.backgroundPosition = 'center';
			  } else {
			    document.body.style.backgroundImage = 'none';
			  }
			}

	    // Update theme and refresh visuals
			updateTheme(newTheme, isBossBattle = false) {
			    if (updatePending) {
			        console.log('updateTheme: Skipped due to pending update');
			        return Promise.resolve(); // Return a resolved promise for async handling
			    }
			    updatePending = true;
			    console.time('updateTheme_' + newTheme);
			    const self = this;
			    this.theme = newTheme;
			    this.baseImagePath = 'images/monstrocity/' + this.theme + '/';
			    localStorage.setItem('gameTheme', this.theme);
			    this.setBackground();

			    // Clear boss-related overrides only if not in a boss battle context
			    if (!isBossBattle) {
			        console.log('updateTheme: Not a boss battle, clearing selectedBoss and selectedCharacter');
			        this.selectedBoss = null;
			        this.selectedCharacter = null;
			    } else {
			        console.log('updateTheme: Boss battle context, preserving selectedBoss and selectedCharacter');
			    }

			    // Update the logo immediately
			    document.querySelector('.game-logo').src = this.baseImagePath + 'logo.png';

			    // Show loading indicator only if not a boss battle (since boss battle doesn't need character selection here)
			    if (!isBossBattle) {
			        const characterOptions = document.getElementById('character-options');
			        if (characterOptions) {
			            characterOptions.innerHTML = '<p style="color: #fff; text-align: center;">Loading new characters...</p>';
			        }
			    }

			    return getAssets(this.theme).then(function(assets) {
			        console.time('updateCharacters_' + newTheme);
			        self.playerCharactersConfig = assets;
			        self.playerCharacters = [];

			        // Preload assets
			        assets.forEach(config => {
			            const char = self.createCharacter(config);
			            if (char.mediaType === 'image') {
			                const img = new Image();
			                img.src = char.imageUrl;
			                img.onload = () => console.log('Preloaded: ' + char.imageUrl);
			                img.onerror = () => console.log('Failed to preload: ' + char.imageUrl);
			            }
			            self.playerCharacters.push(char);
			        });

			        // Update player and opponent only if game is active
			        if (self.player1 && !isBossBattle) {
			            const newConfig = self.playerCharactersConfig.find(c => c.name === self.player1.name) || self.playerCharactersConfig[0];
			            self.player1 = self.createCharacter(newConfig);
			            self.updatePlayerDisplay();
			        }
			        // Always reset opponent to default for the current level if not a boss battle
			        if (self.player1 && !isBossBattle) {
			            self.player2 = self.createCharacter(opponentsConfig[self.currentLevel - 1]);
			            self.updateOpponentDisplay();
			            console.log('updateTheme: Reset player2 to default opponent: ' + self.player2.name);
			        }

			        // Render board only if game is initialized and not a boss battle
			        if (self.player1 && self.gameState !== 'initializing' && !isBossBattle) {
			            // Clear old event listeners to prevent lockups
			            const tiles = document.querySelectorAll('.tile');
			            tiles.forEach(tile => {
			                tile.removeEventListener('mousedown', self.handleMouseDown);
			                tile.removeEventListener('touchstart', self.handleTouchStart);
			            });
			            self.renderBoard();
			            console.log('updateTheme: Board rendered for active game');
			        } else {
			            console.log('updateTheme: Skipping board render, no active game or boss battle in progress');
			        }

			        // Reset interaction flags only if game is active and not a boss battle
			        if (self.player1 && !isBossBattle) {
			            self.isDragging = false;
			            self.selectedTile = null;
			            self.targetTile = null;
			            self.gameState = self.currentTurn === self.player1 ? 'playerTurn' : 'aiTurn';
			        }

			        // Show character select only if not a boss battle
			        if (!isBossBattle) {
			            const container = document.getElementById('character-select-container');
			            container.style.display = 'block';
			            self.showCharacterSelect(self.player1 === null);
			        }

			        console.timeEnd('updateCharacters_' + newTheme);
			        console.timeEnd('updateTheme_' + newTheme);
			        updatePending = false;
			    }).catch(function(error) {
			        console.error('Error updating theme assets:', error);
			        // Fallback to the shared default monstrocity roster (single
			        // source of truth - monstrocity-default-characters.php).
			        self.playerCharactersConfig = (window.MONSTROCITY_DEFAULT_CHARACTERS || []).map(function (c) {
			            return Object.assign({}, c, { theme: 'monstrocity' });
			        });
			        self.playerCharacters = self.playerCharactersConfig.map(config => self.createCharacter(config));
			        // Clear boss overrides in case of error, unless it's a boss battle
			        if (!isBossBattle) {
			            self.selectedBoss = null;
			            self.selectedCharacter = null;
			        }
			        // Show character select on error only if not a boss battle
			        if (!isBossBattle) {
			            const container = document.getElementById('character-select-container');
			            container.style.display = 'block';
			            self.showCharacterSelect(self.player1 === null);
			        }
			        console.timeEnd('updateTheme_' + newTheme);
			        updatePending = false;
			    });
			}
			
		async saveProgress() {
		  // Logged-out players have no server progress; the endpoint includes
		  // the login gate and would just redirect slowly. Skip instantly.
		  if (!window.isLoggedIn) {
		    console.log("saveProgress skipped: not logged in");
		    return;
		  }
		  const data = {
		    currentLevel: this.currentLevel, // Now 1-28
		    grandTotalScore: this.grandTotalScore
		  };

		  console.log("Sending saveProgress request with data:", data);

		  try {
		    const response = await fetch('ajax/save-monstrocity-progress.php', {
		      method: 'POST',
		      headers: { 'Content-Type': 'application/json' },
		      body: JSON.stringify(data)
		    });

		    console.log("Response status:", response.status);

		    const responseText = await response.text();
		    console.log("Raw response text:", responseText);

		    if (!response.ok) {
		      throw new Error(`HTTP error! Status: ${response.status}`);
		    }

		    const result = JSON.parse(responseText);
		    console.log("Parsed response:", result);

		    if (result.status === 'success') {
		      log('Progress saved: Level ' + this.currentLevel); // No +1 needed
		    } else {
		      console.error('Failed to save progress:', result.message);
		    }
		  } catch (error) {
		    console.error('Error saving progress:', error);
		  }
		}

		async loadProgress() {
		    // Logged-out players always start fresh - skip the slow gate trip.
		    if (!window.isLoggedIn) {
		      return { loadedLevel: 1, loadedScore: 0, hasProgress: false };
		    }
		    try {
		      console.log("Fetching progress from ajax/load-monstrocity-progress.php");
		      const response = await fetch('ajax/load-monstrocity-progress.php', {
		        method: 'GET',
		        headers: { 'Content-Type': 'application/json' }
		      });

		      console.log("Response status:", response.status);
		      if (!response.ok) {
		        throw new Error(`HTTP error! Status: ${response.status}`);
		      }

		      const result = await response.json();
		      console.log("Parsed response:", result);
		      if (result.status === 'success' && result.progress) {
		        const progress = result.progress;
		        return {
		          loadedLevel: progress.currentLevel || 1,
		          loadedScore: progress.grandTotalScore || 0,
		          hasProgress: true
		        };
		      } else {
		        console.log("No progress found or status not success:", result);
		        return { loadedLevel: 1, loadedScore: 0, hasProgress: false };
		      }
		    } catch (error) {
		      console.error('Error loading progress:', error);
		      return { loadedLevel: 1, loadedScore: 0, hasProgress: false };
		    }
		  }

	  async clearProgress() {
	    // Logged-out: nothing on the server to clear - do the local reset
	    // the success path would have done and return immediately.
	    if (!window.isLoggedIn) {
	      this.currentLevel = 1;
	      this.grandTotalScore = 0;
	      this.clearBoard();
	      log('Progress cleared');
	      return;
	    }
	    try {
	      const response = await fetch('ajax/clear-monstrocity-progress.php', {
	        method: 'POST',
	        headers: { 'Content-Type': 'application/json' }
	      });

	      if (!response.ok) {
	        throw new Error(`HTTP error! Status: ${response.status}`);
	      }

	      const result = await response.json();
	      if (result.status === 'success') {
	        this.currentLevel = 1;
	        this.grandTotalScore = 0;
	        this.clearBoard(); // Clear board for level 1
	        log('Progress cleared');
	      }
	    } catch (error) {
	      console.error('Error clearing progress:', error);
	    }
	  }

      updateTileSizeWithGap() {
        const boardElement = document.getElementById("game-board");
        const boardWidth = boardElement.offsetWidth || 300;
        this.tileSizeWithGap = (boardWidth - (0.5 * (this.width - 1))) / this.width;
      }

	  createCharacter(config) {
	      console.log('createCharacter: config=', config);
	      var typeFolder;
	      var imageUrl;
	      var fallbackUrl; // New variable for fallback URL
	      var imageChain = null; // every place this image could come from, best first
	      var orientation = 'Left';
	      var isNFT = false;
	      var mediaType = 'image'; // Default to image

	      // Log specifically for imageUrl to debug
	      console.log('createCharacter: config.imageUrl=', config.imageUrl);

	      // Find the theme data for the current theme
	      const themeData = themes.flatMap(group => group.items).find(item => item.value === this.theme);
	      const extension = themeData?.extension || 'png'; // Default to "png" if not specified
	      const videoExtensions = ['mov', 'mp4']; // Define video extensions

	      // Use config.imageUrl if provided (e.g., for bosses), otherwise proceed with existing logic
	      if (config.imageUrl) {
	          imageUrl = config.imageUrl;
	          fallbackUrl = config.fallbackUrl || 'icons/skull.png';
	          orientation = config.orientation || 'Right'; // Default to Right for bosses if not specified
	      } else if (config.ipfs && config.policyId) {
	          isNFT = true;
	          /* Orientation is still per policy; the gateway is not. */
	          var policyOrientation = 'Right';
	          if (themeData && themeData.policyIds) {
	              var policyIds = themeData.policyIds.split(',').filter(id => id.trim());
	              var orientations = themeData.orientations ? themeData.orientations.split(',').filter(o => o.trim()) : [];
	              var policyIndex = policyIds.indexOf(config.policyId);
	              if (policyIndex !== -1)
	                  policyOrientation = orientations.length === 1
	                      ? orientations[0] : (orientations[policyIndex] || 'Right');
	          }
	          orientation = policyOrientation === 'Random'
	              ? (Math.random() < 0.5 ? 'Left' : 'Right') : policyOrientation;

	          /* Local cache, then every measured gateway, then the skull. */
	          imageChain = monstrocityImageChain(config);
	          imageUrl   = imageChain[0];
	          fallbackUrl = imageChain[1] || 'icons/skull.png';
	          // Determine mediaType from IPFS URL extension if present
	          const urlExtension = imageUrl.split('.').pop().toLowerCase();
	          if (videoExtensions.includes(urlExtension)) {
	              mediaType = 'video';
	          }
	      } else {
	          switch (config.type) {
	              case 'Base': typeFolder = 'base'; break;
	              case 'Leader': typeFolder = 'leader'; break;
	              case 'Battle Damaged': typeFolder = 'battle-damaged'; break;
	              default: typeFolder = 'base';
	          }
	          imageUrl = this.baseImagePath + typeFolder + '/' + monstrocitySlug(config.name) + '.' + extension;
	          fallbackUrl = 'icons/skull.png'; // Fallback for non-NFTs
	          orientation = characterDirections[config.name] || 'Left';
	          // Determine mediaType from extension
	          if (videoExtensions.includes(extension.toLowerCase())) {
	              mediaType = 'video';
	          }
	      }

	      var baseHealth;
	      switch (config.type) {
	          case 'Leader': baseHealth = 100; break;
	          case 'Battle Damaged': baseHealth = 70; break;
	          case 'Base':
	          default: baseHealth = 85;
	      }

	      var healthModifier = 1;
	      var tacticsAdjust = 0;
	      switch (config.size) {
	          case 'Large':
	              healthModifier = 1.2;
	              tacticsAdjust = config.tactics > 1 ? -2 : 0;
	              break;
	          case 'Small':
	              healthModifier = 0.8;
	              tacticsAdjust = config.tactics < 6 ? 2 : 7 - config.tactics;
	              break;
	          case 'Medium':
	              healthModifier = 1;
	              tacticsAdjust = 0;
	              break;
	      }

	      var adjustedHealth = Math.round(baseHealth * healthModifier);
	      var adjustedTactics = Math.max(1, Math.min(7, config.tactics + tacticsAdjust));

	      return {
	          name: config.name,
	          type: config.type,
	          strength: config.strength,
	          speed: config.speed,
	          tactics: adjustedTactics,
	          size: config.size,
	          powerup: config.powerup,
	          health: adjustedHealth,
	          maxHealth: adjustedHealth,
	          boostActive: false,
	          boostValue: 0,
	          lastStandActive: false,
	          imageUrl: imageUrl,
	          fallbackUrl: fallbackUrl, // Add fallbackUrl to character object
	          imageChain: imageChain,   // walked by monstrocityNextSrc on error
	          orientation: orientation,
	          isNFT: isNFT,
	          mediaType: mediaType
	      };
	  }
	  
	  flipCharacter(character, mediaElement, isOpponent = false) {
	      if (character.orientation === 'Left') {
	          character.orientation = 'Right';
	          mediaElement.style.transform = isOpponent ? 'scaleX(-1)' : 'none';
	      } else {
	          character.orientation = 'Left';
	          mediaElement.style.transform = isOpponent ? 'none' : 'scaleX(-1)';
	      }
	      log(`${character.name}'s orientation flipped to ${character.orientation}!`);
	  }

	  showCharacterSelect(isInitial) {
	      console.time('showCharacterSelect');
	      const container = document.getElementById('character-select-container');
	      const optionsDiv = document.getElementById('character-options');
	      optionsDiv.innerHTML = '';
	      container.style.display = 'block';
	      // Hide the level/turn pill while choosing a character - no battle is
	      // in progress, and on mobile its high z-index otherwise floats over
	      // the select screen. Restored when gameplay resumes (initGame /
	      // swapPlayerCharacter / startBossBattle).
	      var _ti = document.getElementById('turn-indicator');
	      if (_ti) _ti.style.visibility = 'hidden';

	      const selectBossButton = document.getElementById('select-boss-button');
	      if (this.selectedBoss && window.isLoggedIn) {
	          selectBossButton.style.display = 'inline-block';
	          selectBossButton.onclick = () => {
	              container.style.display = 'none';
	              showBossSelect(this);
	          };
	      } else {
	          selectBossButton.style.display = 'none';
	      }

	      if (!this.playerCharacters || this.playerCharacters.length === 0) {
	          console.warn('showCharacterSelect: No characters available, using fallback');
	          optionsDiv.innerHTML = '<p style="color: #fff; text-align: center;">No characters available. Please try another theme.</p>';
	          console.timeEnd('showCharacterSelect');
	          return;
	      }

	      document.getElementById('theme-select-button').onclick = () => {
	          showThemeSelect(this);
	      };

	      const fragment = document.createDocumentFragment();
	      this.playerCharacters.forEach(character => {
	          const option = document.createElement('div');
	          option.className = 'character-option';
	          option.innerHTML = character.mediaType === 'video' ?
	              `<video src="${character.imageUrl}" autoplay loop muted alt="${character.name}" onloadeddata="this.classList.add('loaded')"` +
	              ` data-fb="${(character.imageChain || [character.fallbackUrl]).join('|')}" data-fb-at="0"` +
	              ` onerror="monstrocityNextSrc(this)"></video>` +
	              `<p><strong>${character.name}</strong></p>` +
	              `<p>Type: ${character.type}</p>` +
	              `<p>Health: ${character.maxHealth}</p>` +
	              `<p>Strength: ${character.strength}</p>` +
	              `<p>Speed: ${character.speed}</p>` +
	              `<p>Tactics: ${character.tactics}</p>` +
	              `<p>Size: ${character.size}</p>` +
	              `<p>Power-Up: ${character.powerup}</p>` :
	              `<img loading="eager" src="${character.imageUrl}" alt="${character.name}" onload="this.classList.add('loaded')"` +
	              ` data-fb="${(character.imageChain || [character.fallbackUrl]).join('|')}" data-fb-at="0"` +
	              ` onerror="monstrocityNextSrc(this)">` +
	              `<p><strong>${character.name}</strong></p>` +
	              `<p>Type: ${character.type}</p>` +
	              `<p>Health: ${character.maxHealth}</p>` +
	              `<p>Strength: ${character.strength}</p>` +
	              `<p>Speed: ${character.speed}</p>` +
	              `<p>Tactics: ${character.tactics}</p>` +
	              `<p>Size: ${character.size}</p>` +
	              `<p>Power-Up: ${character.powerup}</p>`;
	          option.addEventListener('click', () => {
	              console.log('showCharacterSelect: Character selected: ' + character.name);
	              console.log('showCharacterSelect: Checking for selectedBoss:', this.selectedBoss);
	              container.style.display = 'none';
	              if (isInitial) {
	                  console.log('showCharacterSelect: Initial selection');
	                  if (this.selectedBoss) {
	                      console.log('showCharacterSelect: Boss battle initial - calling setSelectedCharacter');
	                      this.setSelectedCharacter(character);
	                  } else {
	                      console.log('showCharacterSelect: Theme game initial - setting player1 and starting game');
	                      this.player1 = { ...character };
	                      console.log('showCharacterSelect: this.player1 set: ' + this.player1.name);
	                      this.initGame();
	                  }
	              } else {
	                  console.log('showCharacterSelect: Swapping character during game');
	                  this.swapPlayerCharacter(character);
	              }
	          });
	          fragment.appendChild(option);
	      });

	      optionsDiv.appendChild(fragment);
	      console.log(`showCharacterSelect: Rendered ${this.playerCharacters.length} characters`);
	      console.timeEnd('showCharacterSelect');
	  }
	  
	  swapPlayerCharacter(newCharacter) {
	    // Mid-game character swap returns to the board - restore the pill.
	    var _ti = document.getElementById('turn-indicator');
	    if (_ti) _ti.style.visibility = 'visible';
	    const oldHealth = this.player1.health;
	    const oldMaxHealth = this.player1.maxHealth;
	    const newInstance = { ...newCharacter };
  
	    const healthPercentage = Math.min(1, oldHealth / oldMaxHealth);
	    newInstance.health = Math.round(newInstance.maxHealth * healthPercentage);
	    newInstance.health = Math.max(0, Math.min(newInstance.maxHealth, newInstance.health));
  
	    newInstance.boostActive = false;
	    newInstance.boostValue = 0;
	    newInstance.lastStandActive = false;
  
	    this.player1 = newInstance;
	    this.updatePlayerDisplay();
	    this.updateHealth(this.player1);
  
	    log(`${this.player1.name} steps into the fray with ${this.player1.health}/${this.player1.maxHealth} HP!`);
  
	    this.currentTurn = this.player1.speed > this.player2.speed 
	      ? this.player1 
	      : this.player2.speed > this.player1.speed 
	        ? this.player2 
	        : this.player1.strength >= this.player2.strength 
	          ? this.player1 
	          : this.player2;
	    turnIndicator.textContent = `Level ${this.currentLevel} of ${opponentsConfig.length} - ${this.currentTurn === this.player1 ? "Player" : "Opponent"}'s Turn`;
  
	    if (this.currentTurn === this.player2 && this.gameState !== "gameOver") {
	      setTimeout(() => this.aiTurn(), 1000);
	    }
	  }
	  
	  showProgressPopup(loadedLevel, loadedScore) {
	      console.log(`showProgressPopup: Displaying popup for level=${loadedLevel}, score=${loadedScore}`);
	      return new Promise((resolve) => {
	        const modal = document.createElement("div");
	        modal.id = "progress-modal";
	        modal.className = "progress-modal";

	        const modalContent = document.createElement("div");
	        modalContent.className = "progress-modal-content";

	        const message = document.createElement("p");
	        message.id = "progress-message";
	        message.textContent = `Resume from Level ${loadedLevel} with Score of ${loadedScore}?`;
	        modalContent.appendChild(message);

	        const modalButtons = document.createElement("div");
	        modalButtons.className = "progress-modal-buttons";

	        const resumeButton = document.createElement("button");
	        resumeButton.id = "progress-resume";
	        resumeButton.textContent = "Resume";
	        modalButtons.appendChild(resumeButton);

	        const startFreshButton = document.createElement("button");
	        startFreshButton.id = "progress-start-fresh";
	        startFreshButton.textContent = "Restart";
	        modalButtons.appendChild(startFreshButton);

	        modalContent.appendChild(modalButtons);
	        modal.appendChild(modalContent);
	        document.body.appendChild(modal);

	        modal.style.display = "flex";

	        const onResume = () => {
	          console.log("showProgressPopup: User chose Resume");
	          modal.style.display = "none";
	          document.body.removeChild(modal);
	          resumeButton.removeEventListener("click", onResume);
	          startFreshButton.removeEventListener("click", onStartFresh);
	          resolve(true);
	        };

	        const onStartFresh = () => {
	          console.log("showProgressPopup: User chose Restart");
	          modal.style.display = "none";
	          document.body.removeChild(modal);
	          resumeButton.removeEventListener("click", onResume);
	          startFreshButton.removeEventListener("click", onStartFresh);
	          resolve(false);
	        };

	        resumeButton.addEventListener("click", onResume);
	        startFreshButton.addEventListener("click", onStartFresh);
	      });
	    }

		initGame() {
		    var self = this;
		    console.log('initGame: Started with this.currentLevel=' + this.currentLevel);
		    // Invalidate any pending end-level continuation (delayed win
		    // cosmetics behind in-flight saves) - see checkGameOver's winSeq.
		    this._winSeq = (this._winSeq || 0) + 1;
		    // Gameplay is (re)starting - restore the level/turn pill hidden by
		    // the character/theme select screens.
		    var _ti = document.getElementById('turn-indicator');
		    if (_ti) _ti.style.visibility = 'visible';
		    this.selectedBoss = null;
		    this.selectedCharacter = null;
		    console.log('initGame: Cleared selectedBoss and selectedCharacter');

		    var gameContainer = document.querySelector('.game-container');
		    var gameBoard = document.getElementById('game-board');
		    gameContainer.style.display = 'block';
		    gameBoard.style.visibility = 'visible';
		    this.setBackground();

		    this.playSound('reset');
		    log('Starting Level ' + this.currentLevel + '...');
		    this.player2 = this.createCharacter(opponentsConfig[this.currentLevel - 1]);
		    console.log('Loaded opponent for level ' + this.currentLevel + ': ' + this.player2.name + ' (opponentsConfig[' + (this.currentLevel - 1) + '])');

		    this.player1.health = this.player1.maxHealth;

		    this.currentTurn = this.player1.speed > this.player2.speed 
		        ? this.player1 
		        : this.player2.speed > this.player1.speed 
		        ? this.player2 
		        : this.player1.strength >= this.player2.strength 
		        ? this.player1 
		        : this.player2;
		    this.gameState = 'initializing';
		    this.gameOver = false;
		    // Clear the game-over re-entry latch so (re)starting a level always
		    // recovers, even if a prior checkGameOver left it stuck.
		    this.isCheckingGameOver = false;

		    this.roundStats = [];

		    // Remove winner/loser classes
		    const currentP1Image = document.getElementById('p1-image');
		    const currentP2Image = document.getElementById('p2-image');
		    if (currentP1Image) currentP1Image.classList.remove('winner', 'loser');
		    if (currentP2Image) currentP2Image.classList.remove('winner', 'loser');

		    this.updatePlayerDisplay();
		    this.updateOpponentDisplay();

		    // Apply orientation transforms
		    if (currentP1Image) currentP1Image.style.transform = this.player1.orientation === 'Left' ? 'scaleX(-1)' : 'none';
		    if (currentP2Image) currentP2Image.style.transform = this.player2.orientation === 'Right' ? 'scaleX(-1)' : 'none';

		    this.updateHealth(this.player1);
		    this.updateHealth(this.player2);

		    battleLog.innerHTML = '';
		    gameOver.textContent = '';

		    // Toggle buttons for theme game
		    this.toggleGameButtons(false);

		    if (this.player1.size !== 'Medium') {
		        log(this.player1.name + '\'s ' + this.player1.size + ' size ' + (this.player1.size === 'Large' ? 'boosts health to ' + this.player1.maxHealth + ' but dulls tactics to ' + this.player1.tactics : 'drops health to ' + this.player1.maxHealth + ' but sharpens tactics to ' + this.player1.tactics) + '!');
		    }
		    if (this.player2.size !== 'Medium') {
		        log(this.player2.name + '\'s ' + this.player2.size + ' size ' + (this.player2.size === 'Large' ? 'boosts health to ' + this.player2.maxHealth + ' but dulls tactics to ' + this.player2.tactics : 'drops health to ' + this.player2.maxHealth + ' but sharpens tactics to ' + this.player2.tactics) + '!');
		    }

		    log(this.player1.name + ' starts at full strength with ' + this.player1.health + '/' + this.player1.maxHealth + ' HP!');
		    log(this.currentTurn.name + ' goes first!');

		    this.initBoard();
		    this.gameState = this.currentTurn === this.player1 ? 'playerTurn' : 'aiTurn';
		    turnIndicator.textContent = 'Level ' + this.currentLevel + ' of ' + opponentsConfig.length + ' - ' + (this.currentTurn === this.player1 ? 'Player' : 'Opponent') + '\'s Turn';

		    if (this.currentTurn === this.player2) {
		        setTimeout(function() { self.aiTurn(); }, 1000);
		    }
		}

		updatePlayerDisplay() {
		    p1Name.textContent = this.player1.isNFT || this.theme === 'monstrocity' ? this.player1.name : 'Player 1';
		    p1Type.textContent = this.player1.type;
		    p1Strength.textContent = this.player1.strength;
		    p1Speed.textContent = this.player1.speed;
		    p1Tactics.textContent = this.player1.tactics;
		    p1Size.textContent = this.player1.size;
		    p1Powerup.textContent = this.player1.powerup;

		    const p1Image = document.getElementById('p1-image');
		    const parent = p1Image.parentNode;

		    if (this.player1.mediaType === 'video') {
		        // Only replace if current element is not a video
		        if (p1Image.tagName !== 'VIDEO') {
		            const newVideo = document.createElement('video');
		            newVideo.id = 'p1-image';
		            newVideo.src = this.player1.imageUrl;
		            newVideo.autoplay = true;
		            newVideo.loop = true;
		            newVideo.muted = true;
		            newVideo.alt = this.player1.name;
		            newVideo.onerror = () => { newVideo.src = this.player1.fallbackUrl; };
		            parent.replaceChild(newVideo, p1Image);
		        } else {
		            p1Image.src = this.player1.imageUrl;
		            p1Image.onerror = () => { p1Image.src = this.player1.fallbackUrl; };
		        }
		    } else {
		        // Only replace if current element is not an image
		        if (p1Image.tagName !== 'IMG') {
		            const newImage = document.createElement('img');
		            newImage.id = 'p1-image';
		            newImage.src = this.player1.imageUrl;
		            newImage.alt = this.player1.name;
		            newImage.onerror = () => { newImage.src = this.player1.fallbackUrl; };
		            parent.replaceChild(newImage, p1Image);
		        } else {
		            p1Image.src = this.player1.imageUrl;
		            p1Image.onerror = () => { p1Image.src = this.player1.fallbackUrl; };
		        }
		    }

		    const p1ImageNew = document.getElementById('p1-image');
		    p1ImageNew.style.transform = this.player1.orientation === 'Left' ? 'scaleX(-1)' : 'none';
		    // Handle onload for images, ensure videos are visible immediately
		    if (p1ImageNew.tagName === 'IMG') {
		        p1ImageNew.onload = function() { p1ImageNew.style.display = 'block'; };
		    } else {
		        p1ImageNew.style.display = 'block';
		    }

		    // Reattach click event listener
		    p1ImageNew.onclick = () => {
		        console.log("Player 1 media clicked");
		        this.showCharacterSelect(false);
		    };
		}

		updateOpponentDisplay() {
		    // Use actual boss name in boss battles, otherwise follow theme-based logic
		    p2Name.textContent = this.player2.isBossBattle ? this.player2.name : (this.theme === 'monstrocity' ? this.player2.name : 'AI Opponent');
		    p2Type.textContent = this.player2.type;
		    p2Strength.textContent = this.player2.strength;
		    p2Speed.textContent = this.player2.speed;
		    p2Tactics.textContent = this.player2.tactics;
		    p2Size.textContent = this.player2.size;
		    p2Powerup.textContent = this.player2.powerup;

		    const p2Image = document.getElementById('p2-image');
		    const parent = p2Image.parentNode;

		    if (this.player2.mediaType === 'video') {
		        if (p2Image.tagName !== 'VIDEO') {
		            const newVideo = document.createElement('video');
		            newVideo.id = 'p2-image';
		            newVideo.src = this.player2.imageUrl;
		            newVideo.autoplay = true;
		            newVideo.loop = true;
		            newVideo.muted = true;
		            newVideo.alt = this.player2.name;
		            parent.replaceChild(newVideo, p2Image);
		        } else {
		            p2Image.src = this.player2.imageUrl;
		        }
		    } else {
		        if (p2Image.tagName !== 'IMG') {
		            const newImage = document.createElement('img');
		            newImage.id = 'p2-image';
		            newImage.src = this.player2.imageUrl;
		            newImage.alt = this.player2.name;
		            parent.replaceChild(newImage, p2Image);
		        } else {
		            p2Image.src = this.player2.imageUrl;
		        }
		    }

		    const p2ImageNew = document.getElementById('p2-image');
		    p2ImageNew.style.transform = this.player2.orientation === 'Right' ? 'scaleX(-1)' : 'none';
		    if (p2ImageNew.tagName === 'IMG') {
		        p2ImageNew.onload = function() { p2ImageNew.style.display = 'block'; };
		    } else {
		        p2ImageNew.style.display = 'block';
		    }

		    // Ensure no lingering classes
		    p2ImageNew.classList.remove('winner', 'loser');
		}

		initBoard() {
		    if (this.selectedBoss) {
		        console.log('initBoard: Attempting to load board state for boss battle');
		        const savedBoard = this.loadBoardState();
		        if (savedBoard) {
		            this.board = savedBoard;
		            console.log('initBoard: Loaded board from localStorage for boss battle');
		        } else {
		            // Generate new board if no saved state
		            this.board = [];
		            for (let y = 0; y < this.height; y++) {
		                this.board[y] = [];
		                for (let x = 0; x < this.width; x++) {
		                    let tile;
		                    do {
		                        tile = this.createRandomTile();
		                    } while (
		                        (x >= 2 && this.board[y][x-1]?.type === tile.type && this.board[y][x-2]?.type === tile.type) ||
		                        (y >= 2 && this.board[y-1]?.[x]?.type === tile.type && this.board[y-2]?.[x]?.type === tile.type)
		                    );
		                    this.board[y][x] = tile;
		                }
		            }
		            console.log('initBoard: Generated new board for boss battle');
		        }
		        this.renderBoard();
		    } else {
		        // Existing logic for default game mode
		        const savedBoard = this.loadBoard();
		        if (savedBoard) {
		            this.board = savedBoard;
		            console.log('initBoard: Loaded board from localStorage for level', this.currentLevel);
		        } else {
		            this.board = [];
		            for (let y = 0; y < this.height; y++) {
		                this.board[y] = [];
		                for (let x = 0; x < this.width; x++) {
		                    let tile;
		                    do {
		                        tile = this.createRandomTile();
		                    } while (
		                        (x >= 2 && this.board[y][x-1]?.type === tile.type && this.board[y][x-2]?.type === tile.type) ||
		                        (y >= 2 && this.board[y-1]?.[x]?.type === tile.type && this.board[y-2]?.[x]?.type === tile.type)
		                    );
		                    this.board[y][x] = tile;
		                }
		            }
		            this.saveBoard();
		            console.log('initBoard: Generated and saved new board for level', this.currentLevel);
		        }
		        this.renderBoard();
		    }
		}

      createRandomTile() {
        return {
          type: randomChoice(this.tileTypes),
          element: null
        };
      }

	  renderBoard() {
	      this.updateTileSizeWithGap();
	      const boardElement = document.getElementById("game-board");
	      boardElement.innerHTML = "";

	      // Guard against uninitialized board
	      if (!this.board || !Array.isArray(this.board) || this.board.length !== this.height) {
	          console.warn('renderBoard: Board not initialized, skipping render');
	          return;
	      }

	      for (let y = 0; y < this.height; y++) {
	          if (!Array.isArray(this.board[y])) {
	              console.warn(`renderBoard: Row ${y} is not an array, skipping`);
	              continue;
	          }
	          for (let x = 0; x < this.width; x++) {
	              const tile = this.board[y][x];
	              if (!tile || tile.type === null) continue;
	              const tileElement = document.createElement("div");
	              tileElement.className = `tile ${tile.type}`;
	              if (this.gameOver) tileElement.classList.add("game-over");
	              const img = document.createElement('img');
	              img.src = `https://www.skulliance.io/staking/icons/${tile.type}.png`;
	              img.alt = tile.type;
	              tileElement.appendChild(img);
	              tileElement.dataset.x = x;
	              tileElement.dataset.y = y;
	              boardElement.appendChild(tileElement);
	              tile.element = tileElement;

	              if (!this.isDragging || (this.selectedTile && (this.selectedTile.x !== x || this.selectedTile.y !== y))) {
	                  tileElement.style.transform = "translate(0, 0)";
	              }

	              if (this.isTouchDevice && window.innerWidth <= 768) {
	                  tileElement.addEventListener("touchstart", (e) => this.handleTouchStart(e));
	              } else {
	                  tileElement.addEventListener("mousedown", (e) => this.handleMouseDown(e));
	              }
	          }
	      }

	      document.getElementById("game-over-container").style.display = this.gameOver ? "block" : "none";
	      console.log('renderBoard: Board rendered successfully');
	  }

		/*
		 * THE DRAG STARTS ON THE BOARD AND ENDS ON THE WINDOW.
		 *
		 * All six of these used to be on #game-board, which is why pushing a
		 * tile to the edge and letting go did nothing. Once the pointer left
		 * the board, mousemove stopped firing -- so the tile froze mid-slide --
		 * and the mouseup landed on some other element, so the handler never
		 * ran: isDragging stayed true and the swap never committed. The only
		 * way out was to drag back over the board to un-wedge it, by which
		 * point the aim was off. Playing a corner is the worst case, because
		 * overshooting the edge is the natural motion there.
		 *
		 * handleMouseMove has always clamped the target to the last row and
		 * column. Listening on the window is what lets that clamp do its job:
		 * a release anywhere, however far past the edge, commits to the edge
		 * tile. The end handlers return immediately unless a drag is actually
		 * in progress, so a click elsewhere on the page is not mistaken for a
		 * released tile. Same fix as skullswap.php, same engine.
		 */
		addEventListeners() {
		    const board = document.getElementById("game-board");
		    if (this.isTouchDevice && window.innerWidth <= 768) {
		        board.addEventListener("touchstart", (e) => this.handleTouchStart(e), { passive: false });
		        /* passive:false SPELLED OUT: a listener on the board defaults to
		           non-passive, but one on the window defaults to passive, where
		           preventDefault() is ignored with a console warning. */
		        window.addEventListener("touchmove", (e) => this.handleTouchMove(e), { passive: false });
		        window.addEventListener("touchend", (e) => this.handleTouchEnd(e));
		        window.addEventListener("touchcancel", () => this.cancelDrag());
		    } else {
		        board.addEventListener("mousedown", (e) => this.handleMouseDown(e));
		        window.addEventListener("mousemove", (e) => this.handleMouseMove(e));
		        window.addEventListener("mouseup", (e) => this.handleMouseUp(e));
		    }

		    document.getElementById("try-again").addEventListener("click", () => this.handleGameOverButton());
		    document.getElementById("restart").addEventListener("click", () => {
		        this.initGame();
		    });
			
			// Add the missing event listener for the Refresh Board button
		    const refreshButton = document.getElementById("refresh-board");
		    refreshButton.addEventListener("click", () => {
		        console.log("Refresh Board button clicked");
		        this.refreshBoard();
		    });
			
		    const changeCharacterButton = document.getElementById("change-character");
		    const p1Image = document.getElementById("p1-image");
		    const p2Image = document.getElementById("p2-image");

		    changeCharacterButton.addEventListener("click", () => {
		        console.log("addEventListeners: Switch Monster button clicked");
		        this.showCharacterSelect(false);
		    });
		    p1Image.addEventListener("click", () => {
		        console.log("addEventListeners: Player 1 media clicked");
		        this.showCharacterSelect(false);
		    });
		    document.getElementById("flip-p1").addEventListener("click", () => this.flipCharacter(this.player1, document.getElementById("p1-image"), false));
		    document.getElementById("flip-p2").addEventListener("click", () => this.flipCharacter(this.player2, document.getElementById("p2-image"), true));
		}

		handleGameOverButton() {
		  console.log(`handleGameOverButton started: currentLevel=${this.currentLevel}, player2.health=${this.player2.health}`);
		  if (this.player2.health <= 0 && this.currentLevel > opponentsConfig.length) {
		    this.currentLevel = 1; // Reset to Level 1 only after final level win
		    console.log(`Reset to Level 1: currentLevel=${this.currentLevel}`);
		  }
		  // No level reset on loss; keep currentLevel intact
		  this.initGame();
		  console.log(`handleGameOverButton completed: currentLevel=${this.currentLevel}`);
		}

      handleMouseDown(e) {
        if (this.gameOver || this.gameState !== "playerTurn" || this.currentTurn !== this.player1) return;
        e.preventDefault();
        const tile = this.getTileFromEvent(e);
        if (!tile || !tile.element) return;

        this.isDragging = true;
        this.selectedTile = { x: tile.x, y: tile.y };
        tile.element.classList.add("selected");

        const boardRect = document.getElementById("game-board").getBoundingClientRect();
        this.offsetX = e.clientX - (boardRect.left + this.selectedTile.x * this.tileSizeWithGap);
        this.offsetY = e.clientY - (boardRect.top + this.selectedTile.y * this.tileSizeWithGap);
      }

      handleMouseMove(e) {
        if (!this.isDragging || !this.selectedTile || this.gameOver || this.gameState !== "playerTurn") return;
        e.preventDefault();

        const boardRect = document.getElementById("game-board").getBoundingClientRect();
        const mouseX = e.clientX - boardRect.left - this.offsetX;
        const mouseY = e.clientY - boardRect.top - this.offsetY;

        const selectedTileElement = this.board[this.selectedTile.y][this.selectedTile.x].element;
        selectedTileElement.style.transition = "";

        if (!this.dragDirection) {
          const dx = Math.abs(mouseX - (this.selectedTile.x * this.tileSizeWithGap));
          const dy = Math.abs(mouseY - (this.selectedTile.y * this.tileSizeWithGap));
          if (dx > dy && dx > 5) this.dragDirection = "row";
          else if (dy > dx && dy > 5) this.dragDirection = "column";
        }

        if (!this.dragDirection) return;

        if (this.dragDirection === "row") {
          const constrainedX = Math.max(0, Math.min((this.width - 1) * this.tileSizeWithGap, mouseX));
          selectedTileElement.style.transform = `translate(${constrainedX - this.selectedTile.x * this.tileSizeWithGap}px, 0) scale(1.05)`;
          this.targetTile = {
            x: Math.round(constrainedX / this.tileSizeWithGap),
            y: this.selectedTile.y
          };
        } else if (this.dragDirection === "column") {
          const constrainedY = Math.max(0, Math.min((this.height - 1) * this.tileSizeWithGap, mouseY));
          selectedTileElement.style.transform = `translate(0, ${constrainedY - this.selectedTile.y * this.tileSizeWithGap}px) scale(1.05)`;
          this.targetTile = {
            x: this.selectedTile.x,
            y: Math.round(constrainedY / this.tileSizeWithGap)
          };
        }
      }

      handleMouseUp(e) {
        /*
         * The listener is on the window now, so this fires for every
         * release anywhere on the page. Only a drag this board started has
         * anything to finish -- without this, any click would re-render
         * the board.
         */
        if (!this.isDragging) return;
        if (!this.selectedTile || !this.targetTile || this.gameOver || this.gameState !== "playerTurn") {
          if (this.selectedTile) {
            const tile = this.board[this.selectedTile.y][this.selectedTile.x];
            if (tile.element) tile.element.classList.remove("selected");
          }
          this.isDragging = false;
          this.selectedTile = null;
          this.targetTile = null;
          this.dragDirection = null;
          this.renderBoard();
          return;
        }

        const tile = this.board[this.selectedTile.y][this.selectedTile.x];
        if (tile.element) tile.element.classList.remove("selected");

        this.slideTiles(this.selectedTile.x, this.selectedTile.y, this.targetTile.x, this.targetTile.y);

        this.isDragging = false;
        this.selectedTile = null;
        this.targetTile = null;
        this.dragDirection = null;
      }

      handleTouchStart(e) {
        if (this.gameOver || this.gameState !== "playerTurn" || this.currentTurn !== this.player1) return;
        e.preventDefault();
        const tile = this.getTileFromEvent(e.touches[0]);
        if (!tile || !tile.element) return;

        this.isDragging = true;
        this.selectedTile = { x: tile.x, y: tile.y };
        tile.element.classList.add("selected");

        const boardRect = document.getElementById("game-board").getBoundingClientRect();
        this.offsetX = e.touches[0].clientX - (boardRect.left + this.selectedTile.x * this.tileSizeWithGap);
        this.offsetY = e.touches[0].clientY - (boardRect.top + this.selectedTile.y * this.tileSizeWithGap);
      }

      handleTouchMove(e) {
        if (!this.isDragging || !this.selectedTile || this.gameOver || this.gameState !== "playerTurn") return;
        e.preventDefault();

        const boardRect = document.getElementById("game-board").getBoundingClientRect();
        const touchX = e.touches[0].clientX - boardRect.left - this.offsetX;
        const touchY = e.touches[0].clientY - boardRect.top - this.offsetY;

        const selectedTileElement = this.board[this.selectedTile.y][this.selectedTile.x].element;

        requestAnimationFrame(() => {
          /*
           * THE FRAME CAN LAND AFTER THE FINGER IS ALREADY UP. On a quick
           * flick, touchend runs first and nulls selectedTile, and this
           * closure then throws on selectedTile.x -- leaving the tile
           * stranded mid-transform. Same stall, different cause.
           */
          if (!this.isDragging || !this.selectedTile) return;
          if (!this.dragDirection) {
            const dx = Math.abs(touchX - (this.selectedTile.x * this.tileSizeWithGap));
            const dy = Math.abs(touchY - (this.selectedTile.y * this.tileSizeWithGap));
            if (dx > dy && dx > 7) this.dragDirection = "row";
            else if (dy > dx && dy > 7) this.dragDirection = "column";
          }

          selectedTileElement.style.transition = "";

          if (this.dragDirection === "row") {
            const constrainedX = Math.max(0, Math.min((this.width - 1) * this.tileSizeWithGap, touchX));
            selectedTileElement.style.transform = `translate(${constrainedX - this.selectedTile.x * this.tileSizeWithGap}px, 0) scale(1.05)`;
            this.targetTile = {
              x: Math.round(constrainedX / this.tileSizeWithGap),
              y: this.selectedTile.y
            };
          } else if (this.dragDirection === "column") {
            const constrainedY = Math.max(0, Math.min((this.height - 1) * this.tileSizeWithGap, touchY));
            selectedTileElement.style.transform = `translate(0, ${constrainedY - this.selectedTile.y * this.tileSizeWithGap}px) scale(1.05)`;
            this.targetTile = {
              x: this.selectedTile.x,
              y: Math.round(constrainedY / this.tileSizeWithGap)
            };
          }
        });
      }

      handleTouchEnd(e) {
        /*
         * The listener is on the window now, so this fires for every
         * release anywhere on the page. Only a drag this board started has
         * anything to finish -- without this, any click would re-render
         * the board.
         */
        if (!this.isDragging) return;
        if (!this.selectedTile || !this.targetTile || this.gameOver || this.gameState !== "playerTurn") {
          if (this.selectedTile) {
            const tile = this.board[this.selectedTile.y][this.selectedTile.x];
            if (tile.element) tile.element.classList.remove("selected");
          }
          this.isDragging = false;
          this.selectedTile = null;
          this.targetTile = null;
          this.dragDirection = null;
          this.renderBoard();
          return;
        }

        const tile = this.board[this.selectedTile.y][this.selectedTile.x];
        if (tile.element) tile.element.classList.remove("selected");

        this.slideTiles(this.selectedTile.x, this.selectedTile.y, this.targetTile.x, this.targetTile.y);

        this.isDragging = false;
        this.selectedTile = null;
        this.targetTile = null;
        this.dragDirection = null;
      }

      /*
       * A DRAG THE SYSTEM TOOK AWAY -- an incoming call, a system edge
       * gesture. Put the tile back rather than leaving it hung, which is
       * the same stall the window listeners exist to prevent.
       */
      cancelDrag() {
        if (!this.isDragging) return;
        if (this.selectedTile) {
          const tile = this.board[this.selectedTile.y][this.selectedTile.x];
          if (tile && tile.element) tile.element.classList.remove("selected");
        }
        this.isDragging = false;
        this.selectedTile = null;
        this.targetTile = null;
        this.dragDirection = null;
        this.renderBoard();
      }

      getTileFromEvent(e) {
        const boardRect = document.getElementById("game-board").getBoundingClientRect();
        const x = Math.floor((e.clientX - boardRect.left) / this.tileSizeWithGap);
        const y = Math.floor((e.clientY - boardRect.top) / this.tileSizeWithGap);
        if (x >= 0 && x < this.width && y >= 0 && y < this.height) {
          return { x, y, element: this.board[y][x].element };
        }
        return null;
      }

	  slideTiles(startX, startY, endX, endY, afterMove = () => this.endTurn()) {
	      const tileSizeWithGap = this.tileSizeWithGap;
	      let direction;

	      const originalTiles = [];
	      const tileElements = [];
	      if (startY === endY) {
	          direction = startX < endX ? 1 : -1;
	          const minX = Math.min(startX, endX);
	          const maxX = Math.max(startX, endX);
	          for (let x = minX; x <= maxX; x++) {
	              originalTiles.push({ ...this.board[startY][x] });
	              tileElements.push(this.board[startY][x].element);
	          }
	      } else if (startX === endX) {
	          direction = startY < endY ? 1 : -1;
	          const minY = Math.min(startY, endY);
	          const maxY = Math.max(startY, endY);
	          for (let y = minY; y <= maxY; y++) {
	              originalTiles.push({ ...this.board[y][startX] });
	              tileElements.push(this.board[y][startX].element);
	          }
	      }

	      const selectedElement = this.board[startY][startX].element;
	      const dx = (endX - startX) * tileSizeWithGap;
	      const dy = (endY - startY) * tileSizeWithGap;

	      selectedElement.style.transition = "transform 0.2s ease";
	      selectedElement.style.transform = `translate(${dx}px, ${dy}px)`;

	      let i = 0;
	      if (startY === endY) {
	          for (let x = Math.min(startX, endX); x <= Math.max(startX, endX); x++) {
	              if (x === startX) continue;
	              const offsetX = direction * -tileSizeWithGap * (x - startX) / Math.abs(endX - startX);
	              tileElements[i].style.transition = "transform 0.2s ease";
	              tileElements[i].style.transform = `translate(${offsetX}px, 0)`;
	              i++;
	          }
	      } else {
	          for (let y = Math.min(startY, endY); y <= Math.max(startY, endY); y++) {
	              if (y === startY) continue;
	              const offsetY = direction * -tileSizeWithGap * (y - startY) / Math.abs(endY - startY);
	              tileElements[i].style.transition = "transform 0.2s ease";
	              tileElements[i].style.transform = `translate(0, ${offsetY}px)`;
	              i++;
	          }
	      }

	      setTimeout(() => {
	          if (startY === endY) {
	              const row = this.board[startY];
	              const tempRow = [...row];
	              if (startX < endX) {
	                  for (let x = startX; x < endX; x++) row[x] = tempRow[x + 1];
	              } else {
	                  for (let x = startX; x > endX; x--) row[x] = tempRow[x - 1];
	              }
	              row[endX] = tempRow[startX];
	          } else {
	              const tempCol = [];
	              for (let y = 0; y < this.height; y++) tempCol[y] = { ...this.board[y][startX] };
	              if (startY < endY) {
	                  for (let y = startY; y < endY; y++) this.board[y][startX] = tempCol[y + 1];
	              } else {
	                  for (let y = startY; y > endY; y--) this.board[y][startX] = tempCol[y - 1];
	              }
	              this.board[endY][endX] = tempCol[startY];
	          }

	          this.renderBoard();
	          const hasMatches = this.resolveMatches(endX, endY);

	          if (hasMatches) {
	              this.gameState = "animating";
	              // The turn will end naturally after cascades via cascadeTiles calling endTurn
	          } else {
	              log("No match, reverting tiles...");
	              this.playSound('badMove');
	              selectedElement.style.transition = "transform 0.2s ease";
	              selectedElement.style.transform = "translate(0, 0)";
	              tileElements.forEach(element => {
	                  element.style.transition = "transform 0.2s ease";
	                  element.style.transform = "translate(0, 0)";
	              });

	              setTimeout(() => {
	                  if (startY === endY) {
	                      const minX = Math.min(startX, endX);
	                      for (let i = 0; i < originalTiles.length; i++) {
	                          this.board[startY][minX + i] = { ...originalTiles[i], element: tileElements[i] };
	                      }
	                  } else {
	                      const minY = Math.min(startY, endY);
	                      for (let i = 0; i < originalTiles.length; i++) {
	                          this.board[minY + i][startX] = { ...originalTiles[i], element: tileElements[i] };
	                      }
	                  }
	                  this.renderBoard();
	                  this.gameState = this.currentTurn === this.player1 ? "playerTurn" : "aiTurn";
	                  // Do not call afterMove() to prevent ending the turn
	              }, 200);
	          }
	      }, 200);
	  }

	  resolveMatches(selectedX = null, selectedY = null) {
	    console.log("resolveMatches started, gameOver:", this.gameOver);
	    if (this.gameOver) {
	      console.log("Game over, exiting resolveMatches");
	      return false;
	    }

	    const isInitialMove = selectedX !== null && selectedY !== null;
	    console.log(`Is initial move: ${isInitialMove}`);

	    const matches = this.checkMatches();
	    console.log(`Found ${matches.length} matches:`, matches);

	    // Calculate total tiles matched for multi-match bonus (only for initial move)
	    let comboBonus = 1;
	    let comboMessage = "";
	    if (isInitialMove && matches.length > 1) { // Multi-match requires more than one match
	      const totalTilesMatched = matches.reduce((sum, match) => sum + match.totalTiles, 0);
	      console.log(`Total tiles matched from player move: ${totalTilesMatched}`);
	      if (totalTilesMatched >= 6 && totalTilesMatched <= 8) {
	        comboBonus = 1.2; // 20% bonus for multi-match 6-8 tiles
	        comboMessage = `Multi-Match! ${totalTilesMatched} tiles matched for a 20% bonus!`;
	        this.playSound('multiMatch');
	      } else if (totalTilesMatched >= 9) {
	        comboBonus = 3.0; // 200% bonus for multi-match 9+ tiles
	        comboMessage = `Mega Multi-Match! ${totalTilesMatched} tiles matched for a 200% bonus!`;
	        this.playSound('multiMatch');
	      }
	    }

	    if (matches.length > 0) {
	      const allMatchedTiles = new Set();
	      let totalDamage = 0;
	      const attacker = this.currentTurn;
	      const defender = this.currentTurn === this.player1 ? this.player2 : this.player1;

	      try {
	        matches.forEach(match => {
	          console.log("Processing match:", match);
	          match.coordinates.forEach(coord => allMatchedTiles.add(coord));
	          const damage = this.handleMatch(match, isInitialMove);
	          console.log(`Damage from match: ${damage}`);
	          if (this.gameOver) {
	            console.log("Game over detected during match processing, stopping further processing");
	            return;
	          }
	          if (damage > 0) totalDamage += damage;
	        });

	        if (this.gameOver) {
	          console.log("Game over after processing matches, exiting resolveMatches");
	          return true;
	        }

	        console.log(`Total damage dealt: ${totalDamage}, tiles to clear:`, [...allMatchedTiles]);
	        if (totalDamage > 0 && !this.gameOver) {
	          setTimeout(() => {
	            if (this.gameOver) {
	              console.log("Game over, skipping recoil animation");
	              return;
	            }
	            console.log("Animating recoil for defender:", defender.name);
	            this.animateRecoil(defender, totalDamage);
	          }, 100);
	        }

	        setTimeout(() => {
	          if (this.gameOver) {
	            console.log("Game over, skipping match animation and cascading");
	            return;
	          }
	          console.log("Animating matched tiles, allMatchedTiles:", [...allMatchedTiles]);
	          allMatchedTiles.forEach(tile => {
	            const [x, y] = tile.split(",").map(Number);
	            if (this.board[y][x]?.element) {
	              this.board[y][x].element.classList.add("matched");
	            } else {
	              console.warn(`Tile at (${x},${y}) has no element to animate`);
	            }
	          });

	          setTimeout(() => {
	            if (this.gameOver) {
	              console.log("Game over, skipping tile clearing and cascading");
	              return;
	            }
	            console.log("Clearing matched tiles:", [...allMatchedTiles]);
	            allMatchedTiles.forEach(tile => {
	              const [x, y] = tile.split(",").map(Number);
	              if (this.board[y][x]) {
	                this.board[y][x].type = null;
	                this.board[y][x].element = null;
	              }
	            });
	            this.playSound('match');
	            console.log("Cascading tiles");

	            // Apply combo bonus to round points (only for initial move)
	            if (comboBonus > 1 && this.roundStats.length > 0) {
	              const currentRound = this.roundStats[this.roundStats.length - 1];
	              const originalPoints = currentRound.points;
	              currentRound.points = Math.round(currentRound.points * comboBonus);
	              if (comboMessage) {
	                log(comboMessage);
	                log(`Round points increased from ${originalPoints} to ${currentRound.points} after multi-match bonus!`);
	              }
	            }

	            this.cascadeTiles(() => {
	              if (this.gameOver) {
	                console.log("Game over, skipping endTurn");
	                return;
	              }
	              console.log("Cascade complete, ending turn");
	              this.endTurn();
	            });
	          }, 300);
	        }, 200);

	        return true;
	      } catch (error) {
	        console.error("Error in resolveMatches:", error);
	        this.gameState = this.currentTurn === this.player1 ? "playerTurn" : "aiTurn";
	        return false;
	      }
	    }
	    console.log("No matches found, returning false");
	    return false;
	  }

	  checkMatches() {
	    console.log("checkMatches started");
	    const matches = [];

	    try {
	      // Step 1: Detect straight-line matches
	      const straightMatches = [];

	      // Horizontal matches
	      for (let y = 0; y < this.height; y++) {
	        let startX = 0;
	        for (let x = 0; x <= this.width; x++) {
	          const currentType = x < this.width ? this.board[y][x]?.type : null;
	          if (currentType !== this.board[y][startX]?.type || x === this.width) {
	            const matchLength = x - startX;
	            if (matchLength >= 3) {
	              const matchCoordinates = new Set();
	              for (let i = startX; i < x; i++) {
	                matchCoordinates.add(`${i},${y}`);
	              }
	              straightMatches.push({ type: this.board[y][startX].type, coordinates: matchCoordinates });
	              console.log(`Horizontal match found at row ${y}, cols ${startX}-${x-1}:`, [...matchCoordinates]);
	            }
	            startX = x;
	          }
	        }
	      }

	      // Vertical matches
	      for (let x = 0; x < this.width; x++) {
	        let startY = 0;
	        for (let y = 0; y <= this.height; y++) {
	          const currentType = y < this.height ? this.board[y][x]?.type : null;
	          if (currentType !== this.board[startY][x]?.type || y === this.height) {
	            const matchLength = y - startY;
	            if (matchLength >= 3) {
	              const matchCoordinates = new Set();
	              for (let i = startY; i < y; i++) {
	                matchCoordinates.add(`${x},${i}`);
	              }
	              straightMatches.push({ type: this.board[startY][x].type, coordinates: matchCoordinates });
	              console.log(`Vertical match found at col ${x}, rows ${startY}-${y-1}:`, [...matchCoordinates]);
	            }
	            startY = y;
	          }
	        }
	      }

	      // Step 2: Merge overlapping matches of the same tile type
	      const groupedMatches = [];
	      const processedMatches = new Set();

	      straightMatches.forEach((match, index) => {
	        if (processedMatches.has(index)) return;

	        const currentGroup = { type: match.type, coordinates: new Set(match.coordinates) };
	        processedMatches.add(index);

	        // Look for other matches that overlap and are of the same tile type
	        for (let i = 0; i < straightMatches.length; i++) {
	          if (processedMatches.has(i)) continue;

	          const otherMatch = straightMatches[i];
	          if (otherMatch.type === currentGroup.type) {
	            const overlaps = [...otherMatch.coordinates].some(coord => currentGroup.coordinates.has(coord));
	            if (overlaps) {
	              otherMatch.coordinates.forEach(coord => currentGroup.coordinates.add(coord));
	              processedMatches.add(i);
	            }
	          }
	        }

	        groupedMatches.push({
	          type: currentGroup.type,
	          coordinates: currentGroup.coordinates,
	          totalTiles: currentGroup.coordinates.size
	        });
	      });

	      // Step 3: Add grouped matches to the final list
	      matches.push(...groupedMatches);

	      console.log("checkMatches completed, returning matches:", matches);
	      return matches;
	    } catch (error) {
	      console.error("Error in checkMatches:", error);
	      return [];
	    }
	  }
	  
	  handleMatch(match, isInitialMove = true) {
	    console.log("handleMatch started, match:", match, "isInitialMove:", isInitialMove);
	    const attacker = this.currentTurn;
	    const defender = this.currentTurn === this.player1 ? this.player2 : this.player1;
	    const type = match.type;
	    const size = match.totalTiles;
	    let damage = 0;
	    let originalDamage = 0; // Store the original damage before mitigation

	    console.log(`${defender.name} health before match: ${defender.health}`);

	    // Log and play sounds for larger matches
	    if (size == 4) {
	      this.playSound('powerGem');
	      log(`${attacker.name} created a match of ${size} tiles!`);
	    }
	    if (size >= 5) {
	      this.playSound('hyperCube');
	      log(`${attacker.name} created a match of ${size} tiles!`);
	    }

	    if (type === "first-attack" || type === "second-attack" || type === "special-attack" || type === "last-stand") {
	      // Base damage scaling
	      damage = Math.round(attacker.strength * (size === 3 ? 2 : size === 4 ? 3 : 4));

	      // Apply a scoring bonus multiplier for larger matches
	      let matchBonus = 1;
	      if (size === 4) {
	        matchBonus = 1.5; // 50% bonus for match-4
	      } else if (size >= 5) {
	        matchBonus = 2.0; // 100% bonus for match-5+
	      }
	      damage = Math.round(damage * matchBonus);

	      console.log(`Base damage: ${attacker.strength * (size === 3 ? 2 : size === 4 ? 3 : 4)}, Match bonus: ${matchBonus}, Total damage: ${damage}`);

	      if (type === "special-attack") {
	        damage = Math.round(damage * 1.2);
	        console.log(`Special attack multiplier applied, damage: ${damage}`);
	      }
	      if (attacker.boostActive) {
	        damage += attacker.boostValue || 10;
	        attacker.boostActive = false;
	        log(`${attacker.name}'s Boost fades.`);
	        console.log(`Boost applied, damage: ${damage}`);
	      }

	      // Store the original damage before mitigation
	      originalDamage = damage;

	      const tacticsChance = defender.tactics * 10;
	      if (Math.random() * 100 < tacticsChance) {
	        damage = Math.floor(damage / 2);
	        log(`${defender.name}'s tactics halve the blow, taking only ${damage} damage!`);
	        console.log(`Tactics applied, damage reduced to: ${damage}`);
	      }

	      // Apply Last Stand mitigation and log detailed message
	      let mitigatedAmount = 0;
	      if (defender.lastStandActive) {
	        mitigatedAmount = Math.min(damage, 5); // Mitigate up to 5 damage
	        damage = Math.max(0, damage - mitigatedAmount);
	        defender.lastStandActive = false;
	        console.log(`Last Stand applied, mitigated ${mitigatedAmount}, damage: ${damage}`);
	      }

	      // Log the attack with mitigation details
	      const attackType = type === "first-attack" ? "Slash" : type === "second-attack" ? "Bite" : "Shadow Strike";
	      let attackMessage;
	      if (mitigatedAmount > 0) {
	        attackMessage = `${attacker.name} uses ${attackType} on ${defender.name} for ${originalDamage} damage, but ${defender.name}'s Last Stand mitigates ${mitigatedAmount} damage, resulting in ${damage} damage!`;
	      } else if (type === "last-stand") {
	        attackMessage = `${attacker.name} uses Last Stand, dealing ${damage} damage to ${defender.name} and preparing to mitigate 5 damage on the next attack!`;
	      } else {
	        attackMessage = `${attacker.name} uses ${attackType} on ${defender.name} for ${damage} damage!`;
	      }

	      if (isInitialMove) {
	        log(attackMessage);
	      } else {
	        log(`Cascade: ${attackMessage}`);
	      }

	      defender.health = Math.max(0, defender.health - damage);
	      console.log(`${defender.name} health after damage: ${defender.health}`);
	      this.updateHealth(defender);
	      console.log("Calling checkGameOver from handleMatch");
	      this.checkGameOver();
	      if (!this.gameOver) {
	        console.log("Game not over, animating attack");
	        this.animateAttack(attacker, damage, type);
	      }
	    } else if (type === "power-up") {
			  this.usePowerup(attacker, defender, size);
			  if (!this.gameOver) {
			    console.log("Animating powerup");
			    this.animatePowerup(attacker);
			  }
		}

	    // Add points and increment matches for both initial and cascading matches
	    if (!this.roundStats[this.roundStats.length - 1] || this.roundStats[this.roundStats.length - 1].completed) {
	      this.roundStats.push({
	        points: 0,
	        matches: 0,
	        healthPercentage: 0,
	        completed: false
	      });
	    }
	    const currentRound = this.roundStats[this.roundStats.length - 1];
	    currentRound.points += damage;
	    currentRound.matches += 1;

	    console.log(`handleMatch completed, damage dealt: ${damage}`);
	    return damage;
	  }

	  cascadeTiles(callback) {
	    if (this.gameOver) {
	      console.log("Game over, skipping cascadeTiles");
	      return;
	    }

	    const moved = this.cascadeTilesWithoutRender();
	    const fallClass = "falling";

	    for (let x = 0; x < this.width; x++) {
	      for (let y = 0; y < this.height; y++) {
	        const tile = this.board[y][x];
	        if (tile.element && tile.element.style.transform === "translate(0px, 0px)") {
	          const emptyBelow = this.countEmptyBelow(x, y);
	          if (emptyBelow > 0) {
	            tile.element.classList.add(fallClass);
	            tile.element.style.transform = `translate(0, ${emptyBelow * this.tileSizeWithGap}px)`;
	          }
	        }
	      }
	    }

	    this.renderBoard();

	    if (moved) {
	      setTimeout(() => {
	        if (this.gameOver) {
	          console.log("Game over, skipping cascade resolution");
	          return;
	        }
	        this.playSound('cascade');
	        const hasMatches = this.resolveMatches();
	        const tiles = document.querySelectorAll(`.${fallClass}`);
	        tiles.forEach(tile => {
	          tile.classList.remove(fallClass);
	          tile.style.transform = "translate(0, 0)";
	        });
	        if (!hasMatches) {
	          callback();
	        }
	      }, 300);
	    } else {
	      callback();
	    }
	  }

      cascadeTilesWithoutRender() {
        let moved = false;
        for (let x = 0; x < this.width; x++) {
          let emptySpaces = 0;
          for (let y = this.height - 1; y >= 0; y--) {
            if (!this.board[y][x].type) {
              emptySpaces++;
            } else if (emptySpaces > 0) {
              this.board[y + emptySpaces][x] = this.board[y][x];
              this.board[y][x] = { type: null, element: null };
              moved = true;
            }
          }
          for (let i = 0; i < emptySpaces; i++) {
            this.board[i][x] = this.createRandomTile();
            moved = true;
          }
        }
        return moved;
      }

      countEmptyBelow(x, y) {
        let count = 0;
        for (let i = y + 1; i < this.height; i++) {
          if (!this.board[i][x].type) {
            count++;
          } else {
            break;
          }
        }
        return count;
      }

	  usePowerup(player, defender, size) {
	    const reductionFactor = 1 - (defender.tactics * 0.05);
	    let effectValue;
	    let originalValue;
	    let reducedBy;
	    let matchBonus = 1;
	    let bonusMessage = "";

	    // Apply match bonus for larger matches, same as in handleMatch
	    if (size === 4) {
	      matchBonus = 1.5; // 50% bonus for match-4
	      bonusMessage = " (50% bonus for match-4)";
	    } else if (size >= 5) {
	      matchBonus = 2.0; // 100% bonus for match-5+
	      bonusMessage = " (100% bonus for match-5+)";
	    }

	    if (player.powerup === "Heal") {
	      originalValue = 10 * matchBonus;
	      effectValue = Math.floor(originalValue * reductionFactor);
	      reducedBy = originalValue - effectValue;
	      player.health = Math.min(player.maxHealth, player.health + effectValue);
	      log(`${player.name} uses Heal, restoring ${effectValue} HP${bonusMessage}${defender.tactics > 0 ? ` (originally ${originalValue}, reduced by ${reducedBy} due to ${defender.name}'s tactics)` : ""}!`);
	    } else if (player.powerup === "Boost Attack") {
	      originalValue = 10 * matchBonus;
	      effectValue = Math.floor(originalValue * reductionFactor);
	      reducedBy = originalValue - effectValue;
	      player.boostActive = true;
	      player.boostValue = effectValue;
	      log(`${player.name} uses Power Surge, next attack +${effectValue} damage${bonusMessage}${defender.tactics > 0 ? ` (originally ${originalValue}, reduced by ${reducedBy} due to ${defender.name}'s tactics)` : ""}!`);
	    } else if (player.powerup === "Regenerate") {
	      originalValue = 7 * matchBonus;
	      effectValue = Math.floor(originalValue * reductionFactor);
	      reducedBy = originalValue - effectValue;
	      player.health = Math.min(player.maxHealth, player.health + effectValue);
	      log(`${player.name} uses Regen, restoring ${effectValue} HP${bonusMessage}${defender.tactics > 0 ? ` (originally ${originalValue}, reduced by ${reducedBy} due to ${defender.name}'s tactics)` : ""}!`);
	    } else if (player.powerup === "Minor Regen") {
	      originalValue = 5 * matchBonus;
	      effectValue = Math.floor(originalValue * reductionFactor);
	      reducedBy = originalValue - effectValue;
	      player.health = Math.min(player.maxHealth, player.health + effectValue);
	      log(`${player.name} uses Minor Regen, restoring ${effectValue} HP${bonusMessage}${defender.tactics > 0 ? ` (originally ${originalValue}, reduced by ${reducedBy} due to ${defender.name}'s tactics)` : ""}!`);
	    }
	    this.updateHealth(player);
	  }

      updateHealth(player) {
        const healthBar = player === this.player1 ? p1Health : p2Health;

        const percentage = (player.health / player.maxHealth) * 100;
        healthBar.style.width = `${percentage}%`;

        let color;
        if (percentage > 75) {
          color = '#00c8a0'; // Skulliance teal for >75% (full health)
        } else if (percentage > 50) {
          color = '#ffc800'; // Platform yellow for >50%
        } else if (percentage > 25) {
          color = '#ff9632'; // Platform orange for >25%
        } else {
          color = '#ff5c5c'; // Platform red for ≤25%
        }

        healthBar.style.backgroundColor = color;

/* THE FIGURE GOES ON THE BAR, and now ONLY on the bar. It used
           to be a row in the stats table as well, four rows below the
           thing it describes; with the figure sitting on the fill that
           row was saying the same number twice. Removing it is free
           here because the card is held at min-height:584px, so the
           content shrinking does not move the card. */
        const side = (player === this.player1) ? 'p1' : 'p2';
        const num  = document.getElementById(side + '-hpnum');
        if (num) {
          const figure = `${Math.max(0, player.health)} / ${player.maxHealth}`;
          /* The clips read this, so the dark copy covers exactly the fill
             and the white copy exactly the rail. */
          num.style.setProperty('--hp-pct', `${percentage}%`);
          num.querySelectorAll('.hp-ink').forEach(ink => { ink.textContent = figure; });
        }

        /*
         * AND THE TRAIL, WHICH IS WHAT MAKES IT A BATTLER'S BAR. It
         * follows the fill down a beat later, so the red strip between
         * them IS the damage just taken.
         *
         * A HEAL JUMPS INSTEAD OF LAGGING: a trail easing upward behind a
         * rising fill would paint a red strip for damage that never
         * happened, which is the opposite of what it is for.
         */
        const trail = document.getElementById(side + '-trail');
        if (trail) {
          const prev = parseFloat(trail.dataset.pct);
          if (!isNaN(prev) && percentage > prev) {
            trail.style.transition = 'none';
            trail.style.width = `${percentage}%`;
            void trail.offsetWidth;              /* commit before restoring */
            trail.style.transition = '';
          } else {
            trail.style.width = `${percentage}%`;
          }
          trail.dataset.pct = percentage;
        }
      }

	  endTurn() {
	      if (this.gameState === "gameOver" || this.gameOver) {
	          console.log("Game over, skipping endTurn");
	          return;
	      }
	      if (this.selectedBoss) {
	          if (this.currentTurn === this.player1) {
	              // Save boss health after player's turn
	              console.log("endTurn: Player turn ending, saving boss health");
	              this.saveBossHealth();
	              // Save board state after player's turn
	              console.log("endTurn: Player turn ending, saving board state");
	              this.saveBoardState();
	          } else if (this.currentTurn === this.player2) {
	              // Save player health after boss's turn
	              console.log("endTurn: Boss turn ending, saving player health");
	              this.savePlayerHealth();
	              // Save board state after boss's turn
	              console.log("endTurn: Boss turn ending, saving board state");
	              this.saveBoardState();
	          }
	      }
	      this.currentTurn = this.currentTurn === this.player1 ? this.player2 : this.player1;
	      this.gameState = this.currentTurn === this.player1 ? "playerTurn" : "aiTurn";
	      turnIndicator.textContent = this.selectedBoss
	          ? `Boss Battle - ${this.currentTurn === this.player1 ? "Player" : "Boss"}'s Turn`
	          : `Level ${this.currentLevel} - ${this.currentTurn === this.player1 ? "Player" : "Opponent"}'s Turn`;
	      log(`Turn switched to ${this.currentTurn === this.player1 ? "Player" : this.selectedBoss ? "Boss" : "Opponent"}`);

	      if (this.currentTurn === this.player2 && !this.gameOver) {
	          setTimeout(() => this.aiTurn(), 1000);
	      }
	  }

	  aiTurn() {
	      if (this.gameState !== "aiTurn" || this.currentTurn !== this.player2) return;
	      this.gameState = "animating";
	      const move = this.findAIMove();
	      if (move) {
	          log(`${this.player2.name} swaps tiles at (${move.x1}, ${move.y1}) to (${move.x2}, ${move.y2})`);
	          const callback = () => {
	              if (this.selectedBoss) { // Assuming this indicates a boss battle
	                  this.savePlayerHealth(); // Save health after move completes
	              }
	              this.endTurn(); // Switch turn to player
	          };
	          this.slideTiles(move.x1, move.y1, move.x2, move.y2, callback);
	      } else {
	          log(`${this.player2.name} passes...`);
	          if (this.selectedBoss) { // Save health on pass in boss battle
	              this.savePlayerHealth();
	          }
	          this.endTurn();
	      }
	  }

      findAIMove() {
        for (let y = 0; y < this.height; y++) {
          for (let x = 0; x < this.width; x++) {
            if (x < this.width - 1 && this.canMakeMatch(x, y, x + 1, y)) return { x1: x, y1: y, x2: x + 1, y2: y };
            if (y < this.height - 1 && this.canMakeMatch(x, y, x, y + 1)) return { x1: x, y1: y, x2: x, y2: y + 1 };
          }
        }
        return null;
      }

      canMakeMatch(x1, y1, x2, y2) {
        const temp1 = { ...this.board[y1][x1] };
        const temp2 = { ...this.board[y2][x2] };
        this.board[y1][x1] = temp2;
        this.board[y2][x2] = temp1;
        const matches = this.checkMatches().length > 0;
        this.board[y1][x1] = temp1;
        this.board[y2][x2] = temp2;
        return matches;
      }

	  // Pre-fills X's public Web Intent composer with this level's result.
	  // Free -- no API, no OAuth, no per-post charge. url= points at
	  // match3rpg.php, Monstrocity's PUBLIC page, which carries og:image and
	  // twitter:card=summary_large_image, so X renders its artwork as a large
	  // card with nothing uploaded. Must stay a public page: anything behind
	  // the login gate would serve X a redirect and the card would silently
	  // degrade to a bare link. @skulliance is tagged so the main account sees
	  // it. Mirrors the wording of the Discord announce in
	  // ajax/save-monstrocity-score.php.
	  updateShareLink(won) {
	      const link = document.getElementById('share-x');
	      if (!link) return;
	      const lvl = this.currentLevel;
	      let opp = '';
	      if (this.selectedBoss && this.selectedBoss.name) opp = this.selectedBoss.name;
	      else if (typeof opponentsConfig !== 'undefined' && opponentsConfig[lvl - 1]) opp = opponentsConfig[lvl - 1].name;
	      if (!opp) opp = 'my opponent';
	      const body = (won
	              ? 'I vanquished ' + opp + ' on Level ' + lvl + '! 🏆'
	              : 'I was defeated by ' + opp + ' on Level ' + lvl + '. 💀')
	          + '\n\nMonstrocity on Skulliance\n\n@skulliance';
	      link.href = 'https://x.com/intent/post?text=' + encodeURIComponent(body)
	          + '&url=' + encodeURIComponent('https://skulliance.io/staking/match3rpg.php');
	  }

	  async checkGameOver() {
	      if (this.gameOver || this.isCheckingGameOver) {
	          console.log(`checkGameOver skipped: gameOver=${this.gameOver}, isCheckingGameOver=${this.isCheckingGameOver}, currentLevel=${this.currentLevel}`);
	          return;
	      }

	      this.isCheckingGameOver = true;
	      console.log(`checkGameOver started: currentLevel=${this.currentLevel}, player1.health=${this.player1.health}, player2.health=${this.player2.health}, selectedBoss=${this.selectedBoss ? this.selectedBoss.name : 'none'}`);

	      // Everything below runs under try/finally so isCheckingGameOver is
	      // ALWAYS cleared. Previously, if any statement here threw (a rejected
	      // save/fetch, a missing DOM node, an undefined opponent field) or the
	      // stale-win early return fired, the flag stayed true forever - and the
	      // guard at the top of this method then skipped every future check, so
	      // win/loss never registered and both health bars could empty out with
	      // no end-of-level modal. Restart Level (initGame) doesn't clear it,
	      // which is why the lock survived a restart.
	      try {
	      const tryAgainButton = document.getElementById("try-again");
	      const leaderboardButtonDiv = document.getElementById("leaderboard-button");

	      leaderboardButtonDiv.innerHTML = '';

	      let leaderboardForm;
	      if (this.selectedBoss) {
	          leaderboardForm = `
	              <form action="leaderboards.php" method="post">
	                  <input type="hidden" name="filterbybosses" id="filterbybosses" value="weekly-bosses">
	                  <input id="leaderboard" type="submit" value="LEADERBOARD">
	              </form>
	          `;
	      } else {
	          leaderboardForm = `
	              <form action="leaderboards.php" method="post">
	                  <input type="hidden" name="filterbystreak" id="filterbystreak" value="monthly-monstrocity">
	                  <input id="leaderboard" type="submit" value="LEADERBOARD">
	              </form>
	          `;
	      }

	      // Share button rides alongside the leaderboard form. Its href is set
	      // once win/loss is actually known (updateShareLink below), since that
	      // is decided further down in each branch.
	      leaderboardButtonDiv.innerHTML = leaderboardForm
	          + '<a id="share-x" href="https://skulliance.io/staking/match3rpg.php" target="_blank" rel="noopener" style="display:inline-block;text-decoration:none;">&#120143; SHARE</a>';

	      if (this.player1.health <= 0) {
	          console.log("Player 1 health <= 0, triggering game over (loss), boss mode=" + !!this.selectedBoss);

	          if (this.selectedBoss) {
	              this.player1.health = 0;
	              await this.savePlayerHealth();
	              console.log("Health saved as 0 for boss battle");
	              this.clearBoardState();
	          }

	          this.gameOver = true;
	          this.gameState = "gameOver";
	          gameOver.textContent = "You Lose!";
	          this.updateShareLink(false);
	          if (!this.selectedBoss) {
	              fetch('ajax/save-monstrocity-score.php', {
	                  method: 'POST',
	                  headers: { 'Content-Type': 'application/json' },
	                  body: JSON.stringify({
	                      level: this.currentLevel,
	                      score: Math.round(this.grandTotalScore),
	                      outcome: 'loss',
	                      opponentName: (typeof opponentsConfig !== 'undefined' && opponentsConfig[this.currentLevel - 1]) ? opponentsConfig[this.currentLevel - 1].name : '',
	                      theme: this.theme || 'monstrocity',
	                      characterImageUrl: (this.selectedCharacter || this.player1)?.imageUrl || '',
	                      opponentImageUrl: this.player2?.imageUrl || ''
	                  })
	              }).catch(() => {});
	          }
	          turnIndicator.textContent = "Game Over";

	          // Replace try-again button to clear old event listeners
	          const newButton = document.createElement('button');
	          newButton.id = "try-again";
	          newButton.textContent = this.selectedBoss ? "SELECT BOSS" : "TRY AGAIN";
	          tryAgainButton.parentNode.replaceChild(newButton, tryAgainButton);
	          newButton.addEventListener('click', () => {
	              console.log("checkGameOver: Button clicked, text=" + newButton.textContent + ", selectedBoss=" + (this.selectedBoss ? this.selectedBoss.name : 'none'));
	              document.getElementById("game-over-container").style.display = "none";
	              if (this.selectedBoss) {
	                  this.showBossSelectionScreen();
	              } else {
	                  this.handleGameOverButton();
	              }
	          });

	          document.getElementById("game-over-container").style.display = "block";
	          try {
	              this.playSound('loss');
	          } catch (err) {
	              console.error("Error playing lose sound:", err);
	          }
	      } else if (this.player2.health <= 0) {
	          console.log("Player 2 health <= 0, triggering game over (win)");

	          // Stale-continuation token: everything after the awaited saves
	          // below (second win jingle, battle-damaged art swap, end-level
	          // animations) must NOT run if the player has already advanced -
	          // initGame() bumps the sequence, invalidating this continuation.
	          this._winSeq = (this._winSeq || 0) + 1;
	          const winSeq = this._winSeq;

	          if (this.selectedBoss) {
	              this.player2.health = 0;
	              await this.saveBossHealth();
	              console.log("Boss health saved as 0 for boss battle");
	              this.clearBoardState();
	          }

	          this.gameOver = true;
	          this.gameState = "gameOver";
	          gameOver.textContent = "You Win!";
	          this.updateShareLink(true);
	          // Not "Game Over" - that misleads players (especially now the
	          // mobile pill shows this) into thinking the whole game ended
	          // when they only cleared a level. currentLevel hasn't been
	          // incremented yet here, so it's the level just completed.
	          if (this.selectedBoss) {
	              turnIndicator.textContent = "Boss Defeated!";
	              /*
	               * TRAIT DROP -- the wildcard, on every boss defeated.
	               *
	               * Fired HERE, not from saveScoreToDatabase(): that function is
	               * only reached from inside an `if (!this.selectedBoss)` branch,
	               * so a boss win never calls it and the drop hooked there was
	               * dead code. "Boss Defeated!" is the one line that only runs on
	               * an actual boss kill.
	               */
	              if (window.DHC_DROP) {
	                  DHC_DROP({ game: 'bosses', value: Math.round(this.grandTotalScore) || 1, delay: 1400 });
	              }
	          } else if (this.currentLevel === opponentsConfig.length) {
	              turnIndicator.textContent = "Campaign Complete!";
	          } else {
	              turnIndicator.textContent = `Level ${this.currentLevel} Complete`;
	          }
			  if (this.selectedBoss) {
		          try {
	          		  this.playSound('finalWin');
		          } catch (err) {
		              console.error("Error playing finalWin sound:", err);
		          }
		  	  }else{
		          try {
	          		  this.playSound('win');
		          } catch (err) {
		              console.error("Error playing win sound:", err);
		          }
		  	  }

	          // Replace try-again button to clear old event listeners
	          const newButton = document.createElement('button');
	          newButton.id = "try-again";
	          newButton.textContent = this.selectedBoss ? "SELECT BOSS" : (this.currentLevel === opponentsConfig.length ? "START OVER" : "NEXT LEVEL");
	          tryAgainButton.parentNode.replaceChild(newButton, tryAgainButton);
	          newButton.addEventListener('click', () => {
	              console.log("checkGameOver: Button clicked, text=" + newButton.textContent + ", selectedBoss=" + (this.selectedBoss ? this.selectedBoss.name : 'none'));
	              document.getElementById("game-over-container").style.display = "none";
	              if (this.selectedBoss) {
	                  this.showBossSelectionScreen();
	              } else {
	                  this.handleGameOverButton();
	              }
	          });

	          document.getElementById("game-over-container").style.display = "block";

	          if (!this.selectedBoss) {
	              if (this.currentTurn === this.player1) {
	                  const currentRound = this.roundStats[this.roundStats.length - 1];
	                  if (currentRound && !currentRound.completed) {
	                      currentRound.healthPercentage = (this.player1.health / this.player1.maxHealth) * 100;
	                      currentRound.completed = true;

	                      const roundScore = currentRound.matches > 0 
	                          ? (((currentRound.points / currentRound.matches) / 100) * (currentRound.healthPercentage + 20)) * (1 + this.currentLevel / 56)
	                          : 0;

	                      log(`Calculating round score: points=${currentRound.points}, matches=${currentRound.matches}, healthPercentage=${currentRound.healthPercentage.toFixed(2)}, level=${this.currentLevel}`);
	                      log(`Round Score Formula: (((${currentRound.points} / ${currentRound.matches}) / 100) * (${currentRound.healthPercentage} + 20)) * (1 + ${this.currentLevel} / 56) = ${roundScore}`);

	                      this.grandTotalScore += roundScore;

	                      log(`Round Won! Points: ${currentRound.points}, Matches: ${currentRound.matches}, Health Left: ${currentRound.healthPercentage.toFixed(2)}%`);
	                      log(`Round Score: ${roundScore}, Grand Total Score: ${this.grandTotalScore}`);
	                  }
	              }

	              // Mutate game state SYNCHRONOUSLY before any awaits. The
	              // NEXT LEVEL button is already live above; previously the
	              // level increment sat behind the awaited saves, so a fast
	              // click started the SAME level and the delayed continuation
	              // then incremented mid-round. Logged out, the save endpoints
	              // redirect through the login gate, stretching that window to
	              // several seconds and making the race easy to hit.
	              const completedLevel = this.currentLevel;
	              const isFinalLevel = (completedLevel === opponentsConfig.length);
	              if (!isFinalLevel) {
	                  this.clearBoard();
	                  this.currentLevel += 1;
	              }

	              await this.saveScoreToDatabase(completedLevel);

	              if (isFinalLevel) {
	                  try {
	                      this.playSound('finalWin');
	                  } catch (err) {
	                      console.error("Error playing finalWin sound:", err);
	                  }
	                  log(`Final level completed! Final score: ${this.grandTotalScore}`);
	                  this.grandTotalScore = 0;
	                  await this.clearProgress();
	                  log("Game completed! Grand total score reset.");
	              } else {
	                  await this.saveProgress();
	                  console.log(`Progress saved: currentLevel=${this.currentLevel}`);
	                  if (winSeq === this._winSeq) this.playSound('win');
	              }
	          }

	          // Player already advanced while the saves were in flight: skip
	          // the cosmetic tail (battle-damaged art swap + end-level
	          // animations) so it can't ghost into the new round.
	          if (winSeq !== this._winSeq) {
	              console.log("checkGameOver: stale win continuation skipped");
	              return;
	          }

	          let damagedUrl;
	          let fallbackUrl = this.player2.fallbackUrl || 'icons/skull.png';
	          const themeData = themes.flatMap(group => group.items).find(item => item.value === this.theme);
	          const themeExtension = themeData?.extension || 'png';

	          if (this.selectedBoss) {
	              damagedUrl = this.player2.battleDamagedUrl || `images/monstrocity/bosses/battle-damaged/${monstrocitySlug(this.player2.name)}.${this.player2.extension || 'png'}`;
	          } else {
	              damagedUrl = `${this.baseImagePath}battle-damaged/${monstrocitySlug(this.player2.name)}.${themeExtension}`;
	          }

	          const p2Image = document.getElementById('p2-image');
	          const parent = p2Image.parentNode;

	          /*
	           * Restore the art that was showing a moment ago, greyed.
	           * Captured rather than looked up, so it works whichever of
	           * the paths above produced it. onerror is cleared first:
	           * without that, art that is ALSO missing loops forever.
	           */
	          const p2Restore = (el, priorSrc) => () => {
	              el.onerror = null;
	              if (priorSrc) { el.src = priorSrc; el.classList.add('no-damaged-art'); }
	              else { el.src = fallbackUrl; }
	          };

	          if (this.player2.mediaType === 'video') {
	              if (p2Image.tagName !== 'VIDEO') {
	                  const newVideo = document.createElement('video');
	                  newVideo.id = 'p2-image';
	                  const p2PriorV = p2Image.currentSrc || p2Image.src || '';
	                  newVideo.src = damagedUrl;
	                  newVideo.autoplay = true;
	                  newVideo.loop = true;
	                  newVideo.muted = true;
	                  newVideo.alt = this.player2.name;
	                  newVideo.onerror = p2Restore(newVideo, p2PriorV);
	                  parent.replaceChild(newVideo, p2Image);
	              } else {
	                  const p2PriorV2 = p2Image.currentSrc || p2Image.src || '';
	                  p2Image.src = damagedUrl;
	                  p2Image.onerror = p2Restore(p2Image, p2PriorV2);
	              }
	          } else {
	              if (p2Image.tagName !== 'IMG') {
	                  const newImage = document.createElement('img');
	                  newImage.id = 'p2-image';
	                  const p2PriorI = p2Image.currentSrc || p2Image.src || '';
	                  newImage.src = damagedUrl;
	                  newImage.alt = this.player2.name;
	                  newImage.onerror = p2Restore(newImage, p2PriorI);
	                  parent.replaceChild(newImage, p2Image);
	              } else {
	                  const p2PriorI2 = p2Image.currentSrc || p2Image.src || '';
	                  p2Image.src = damagedUrl;
	                  p2Image.onerror = p2Restore(p2Image, p2PriorI2);
	              }
	          }

	          const p2ImageNew = document.getElementById("p2-image");
	          p2ImageNew.style.display = "block";
	          p2ImageNew.classList.add("loser");
	          p1Image.classList.add("winner");
	          this.renderBoard();
	      }
	      } finally {
	          this.isCheckingGameOver = false;
	          console.log(`checkGameOver completed: gameOver=${this.gameOver}, gameState=${this.gameState}`);
	      }
	  }
	  
	  async saveScoreToDatabase(completedLevel) {
	    // Logged-out scores can't be saved (server enforces this anyway);
	    // skip the slow login-gate redirect and tell the player why.
	    if (!window.isLoggedIn) {
	      log(`Level ${completedLevel} complete! Log in through Skulliance to save scores and compete on the leaderboard.`);
	      return;
	    }
	    const data = {
	      level: completedLevel,
	      score: this.grandTotalScore,
	      outcome: 'win',
	      opponentName: (typeof opponentsConfig !== 'undefined' && opponentsConfig[completedLevel - 1]) ? opponentsConfig[completedLevel - 1].name : '',
	      theme: this.theme || 'monstrocity',
	      characterImageUrl: (this.selectedCharacter || this.player1)?.imageUrl || '',
	      opponentImageUrl: this.player2?.imageUrl || ''
	    };
	    console.log(`Saving score: level=${data.level}, score=${data.score}`);

	    /*
	     * TRAIT DROPS. Two different games share this file and pay differently:
	     *
	     *   campaign    -> Arms, on COMPLETING the 28-level campaign. Monstrocity
	     *                  has no fail state, so a level threshold would only be a
	     *                  time tax that could be farmed by quitting and
	     *                  restarting; finishing it is the one un-farmable marker.
	     *   boss battle -> the wildcard, on every boss defeated.
	     *
	     * this.selectedBoss is what the loss path already uses to tell the two
	     * apart, so the same test decides it here.
	     */
	    // Campaign completion only. Boss defeats are handled where the boss
	    // actually dies -- this function is unreachable from a boss win.
	    if (window.DHC_DROP && completedLevel >= 28) {
	      DHC_DROP({ game: 'monstrocity', value: completedLevel, delay: 1200 });
	    }

	    try {
	      const response = await fetch('ajax/save-monstrocity-score.php', {
	        method: 'POST',
	        headers: { 'Content-Type': 'application/json' },
	        body: JSON.stringify(data)
	      });

	      if (!response.ok) {
	        throw new Error(`HTTP error! Status: ${response.status}`);
	      }

	      const result = await response.json();
	      console.log('Save response:', result);

	      // Always log the scores returned from PHP
	      log(`Level ${result.level} Score: ${result.score.toFixed(2)}`);

	      // Log whether the score was saved or not
	      if (result.status === 'success') {
	        log(`Score Saved: Level ${result.level}, Score ${result.score.toFixed(2)}, Completions: ${result.attempts}`);
	      } else {
	        log(`Score Not Saved: ${result.message}`);
	      }
	    } catch (error) {
	      console.error('Error saving to database:', error);
	      log(`Error saving score: ${error.message}`);
	    }
	  }

      applyAnimation(imageElement, shiftX, glowClass, duration) {
        const originalTransform = imageElement.style.transform || '';
        const scalePart = originalTransform.includes('scaleX') ? originalTransform.match(/scaleX\([^)]+\)/)[0] : '';
        imageElement.style.transition = `transform ${duration / 2 / 1000}s linear`;
        imageElement.style.transform = `translateX(${shiftX}px) ${scalePart}`;
        imageElement.classList.add(glowClass);
        setTimeout(() => {
          imageElement.style.transform = scalePart;
          setTimeout(() => {
            imageElement.classList.remove(glowClass);
          }, duration / 2);
        }, duration / 2);
      }

      animateAttack(attacker, damage, type) {
        const imageElement = attacker === this.player1 ? p1Image : p2Image;
        const shiftDirection = attacker === this.player1 ? 1 : -1;
        const shiftDistance = Math.min(10, 2 + damage * 0.4);
        const shiftX = shiftDirection * shiftDistance;
        const glowClass = `glow-${type}`;
        this.applyAnimation(imageElement, shiftX, glowClass, 200);
      }

      animatePowerup(attacker) {
        const imageElement = attacker === this.player1 ? p1Image : p2Image;
        this.applyAnimation(imageElement, 0, 'glow-power-up', 200);
      }

      animateRecoil(defender, totalDamage) {
        const imageElement = defender === this.player1 ? p1Image : p2Image;
        const shiftDirection = defender === this.player1 ? -1 : 1;
        const shiftDistance = Math.min(10, 2 + totalDamage * 0.4);
        const shiftX = shiftDirection * shiftDistance;
        this.applyAnimation(imageElement, shiftX, 'glow-recoil', 200);
      }
    }

    function randomChoice(arr) {
      return arr[Math.floor(Math.random() * arr.length)];
    }

	function log(message) {
	  const battleLog = document.getElementById("battle-log");
	  const li = document.createElement("li");
	  li.textContent = message;
	  battleLog.insertBefore(li, battleLog.firstChild);
	  if (battleLog.children.length > 50) { // Increased from 10 to 50
	    battleLog.removeChild(battleLog.lastChild);
	  }
	  battleLog.scrollTop = 0; // Scroll to the top to show the latest entry
	}

    const turnIndicator = document.getElementById("turn-indicator");
    const p1Name = document.getElementById("p1-name");
    const p1Image = document.getElementById("p1-image");
    const p1Health = document.getElementById("p1-health");
    const p1Strength = document.getElementById("p1-strength");
    const p1Speed = document.getElementById("p1-speed");
    const p1Tactics = document.getElementById("p1-tactics");
    const p1Size = document.getElementById("p1-size");
    const p1Powerup = document.getElementById("p1-powerup");
    const p1Type = document.getElementById("p1-type");
    const p2Name = document.getElementById("p2-name");
    const p2Image = document.getElementById("p2-image");
    const p2Health = document.getElementById("p2-health");
    const p2Strength = document.getElementById("p2-strength");
    const p2Speed = document.getElementById("p2-speed");
    const p2Tactics = document.getElementById("p2-tactics");
    const p2Size = document.getElementById("p2-size");
    const p2Powerup = document.getElementById("p2-powerup");
    const p2Type = document.getElementById("p2-type");
    const battleLog = document.getElementById("battle-log");
    const gameOver = document.getElementById("game-over");
	
	const assetCache = {};
	// Module-level cache for the Monstrocity Koios fetch result. Backed by
	// sessionStorage so it survives page reloads within the same tab session.
	// NFT ownership is stable within a session — users who mint mid-session
	// can refresh the tab to bust the cache.
	let cachedMonstrocityAssets = null;
	// Cache key is scoped by login state: logged-out visitors now receive the
	// default roster as a real (cacheable) JSON array, and we must not let that
	// be served to the same tab after the user logs in (or vice-versa).
	const MONSTROCITY_CACHE_KEY = 'monstrocityAssets_v2_' + (window.isLoggedIn ? 'in' : 'out');
	async function getMonstrocityAssetsCached() {
	    if (cachedMonstrocityAssets !== null) {
	        console.log('getAssets: Monstrocity in-memory cache hit');
	        return cachedMonstrocityAssets;
	    }
	    try {
	        const stored = sessionStorage.getItem(MONSTROCITY_CACHE_KEY);
	        if (stored) {
	            const parsed = JSON.parse(stored);
	            if (Array.isArray(parsed) && parsed.length > 0) {
	                console.log('getAssets: Monstrocity sessionStorage cache hit');
	                cachedMonstrocityAssets = parsed;
	                return parsed;
	            }
	        }
	    } catch (e) {}
	    try {
	        console.log('getAssets: Fetching Monstrocity assets from Koios');
	        // Logged-in fetches do real blockchain lookups server-side (Koios
	        // asset_info, now parallelized) - give them real runway. 5s was
	        // enough only for the logged-out path (instant default roster) and
	        // silently dropped NFT collectors to the default characters.
	        const fetchTimeoutMs = window.isLoggedIn ? 30000 : 5000;
	        const response = await Promise.race([
	            fetch('ajax/get-monstrocity-assets.php', {
	                method: 'POST',
	                headers: { 'Content-Type': 'application/json' },
	                body: JSON.stringify({ theme: 'monstrocity' })
	            }),
	            new Promise((_, reject) => setTimeout(() => reject(new Error('Monstrocity timeout')), fetchTimeoutMs))
	        ]);
	        if (!response.ok) {
	            throw new Error('Monstrocity HTTP error! Status: ' + response.status);
	        }
	        let assets = await response.json();
	        if (!Array.isArray(assets)) assets = [assets];
	        assets = assets.map((asset, index) => ({
	            ...asset,
	            theme: 'monstrocity',
	            name: asset.name || ('Monstrocity_Unknown_' + index),
	            strength: asset.strength || 4,
	            speed: asset.speed || 4,
	            tactics: asset.tactics || 4,
	            size: asset.size || 'Medium',
	            type: asset.type || 'Base',
	            powerup: asset.powerup || 'Regenerate'
	        }));
	        // Only cache successful fetches — never persist the fallback dummies.
	        cachedMonstrocityAssets = assets;
	        try { sessionStorage.setItem(MONSTROCITY_CACHE_KEY, JSON.stringify(assets)); } catch (e) {}
	        return assets;
	    } catch (error) {
	        console.error('getAssets: Monstrocity fetch error:', error);
	        // Offline fallback: the shared default roster injected by PHP
	        // (single source of truth - monstrocity-default-characters.php),
	        // tagged with the theme like the success path does.
	        return (window.MONSTROCITY_DEFAULT_CHARACTERS || []).map(function (c) {
	            return Object.assign({}, c, { theme: 'monstrocity' });
	        });
	    }
	}
	async function getAssets(selectedTheme) {
	    if (assetCache[selectedTheme]) {
	        console.log('getAssets: Cache hit for ' + selectedTheme);
	        return assetCache[selectedTheme];
	    }

	    console.time('getAssets_' + selectedTheme);
	    let monstrocityAssets = await getMonstrocityAssetsCached();

	    if (selectedTheme === 'monstrocity') {
	        assetCache[selectedTheme] = monstrocityAssets;
	        console.timeEnd('getAssets_' + selectedTheme);
	        return monstrocityAssets;
	    }

	    const themeData = themes.flatMap(group => group.items).find(item => item.value === selectedTheme);
	    if (!themeData) {
	        console.warn('getAssets: Theme not found: ' + selectedTheme);
	        assetCache[selectedTheme] = monstrocityAssets;
	        console.timeEnd('getAssets_' + selectedTheme);
	        return monstrocityAssets;
	    }

	    const policyIds = themeData.policyIds ? themeData.policyIds.split(',').filter(id => id.trim()) : [];
	    if (!policyIds.length) {
	        assetCache[selectedTheme] = monstrocityAssets;
	        console.timeEnd('getAssets_' + selectedTheme);
	        return monstrocityAssets;
	    }

	    let nftAssets = [];
	    try {
	        /* No ipfsPrefix: the endpoint returns a localUrl and a bare CID,
	           and monstrocityImageChain() decides where to look. */
	        const policies = policyIds.map((policyId, index) => ({
	            policyId,
	            orientation: themeData.orientations?.split(',')[index] || 'Right'
	        }));
	        const response = await Promise.race([
	            fetch('ajax/get-nft-assets.php', {
	                method: 'POST',
	                headers: { 'Content-Type': 'application/json' },
	                body: JSON.stringify({ policyIds: policies.map(p => p.policyId), theme: selectedTheme })
	            }),
	            new Promise((_, reject) => setTimeout(() => reject(new Error('NFT timeout')), 10000))
	        ]);

	        if (!response.ok) {
	            throw new Error('NFT HTTP error! Status: ' + response.status);
	        }

	        const data = await response.json();
	        nftAssets = Array.isArray(data) ? data : [data];
	        nftAssets = nftAssets.filter(asset => asset && asset.name && asset.ipfs).map((asset, index) => ({
	            ...asset,
	            theme: selectedTheme,
	            name: asset.name || ('NFT_Unknown_' + index),
	            strength: asset.strength || 4,
	            speed: asset.speed || 4,
	            tactics: asset.tactics || 4,
	            size: asset.size || 'Medium',
	            type: asset.type || 'Base',
	            powerup: asset.powerup || 'Regenerate',
	            policyId: asset.policyId || policies[0].policyId,
	            ipfs: asset.ipfs || ''
	        }));
	    } catch (error) {
	        console.error('getAssets: NFT fetch error for theme ' + selectedTheme + ':', error);
	    }

	    const finalAssets = [...monstrocityAssets, ...nftAssets];
	    assetCache[selectedTheme] = finalAssets;
	    console.timeEnd('getAssets_' + selectedTheme);
	    return finalAssets;
	}
	
	// Instantiation
	document.addEventListener('DOMContentLoaded', function() {
	    var initGame = function() {
	        var initialTheme = localStorage.getItem('gameTheme') || 'monstrocity';
	        getAssets(initialTheme).then(function(playerCharactersConfig) {
	            console.log('Main: Player characters loaded:', playerCharactersConfig);
	            var game = new MonstrocityMatch3(playerCharactersConfig, initialTheme);
	            console.log('Main: Game instance created');
	            /*
	             * A WINDOW CAN CROSS THE BREAKPOINT WITHOUT RELOADING.
	             *
	             * Rotate a tablet to landscape and the tray stops being the
	             * full-screen backdrop, so the background is visible again --
	             * and it was never fetched. Rotate back and a picture that is
	             * now behind an opaque panel is still being held. Listening
	             * costs one callback and keeps the two in step; setBackground()
	             * reads MC_NARROW.matches itself, so this only has to ask it
	             * to look again.
	             */
	            if (MC_NARROW.addEventListener) {
	                MC_NARROW.addEventListener('change', function () { game.setBackground(); });
	            } else if (MC_NARROW.addListener) {
	                MC_NARROW.addListener(function () { game.setBackground(); });   // Safari < 14
	            }
	            document.querySelector('.game-logo').src = game.baseImagePath + 'logo.png';
	            // Deep link: monstrocity.php#boss skips campaign init and goes straight to Boss Battles
	            if (window.location.hash === '#boss' && window.isLoggedIn) {
	                showBossSelect(game);
	            } else {
	                game.init().then(function() {
	                    console.log('Main: Game initialized successfully');
	                });
	            }
	        }).catch(function(error) {
	            console.error('Main: Error initializing game:', error);
	        });
	    };
	    initGame();
	});
  </script>
</body>

<?php /* THE SLIDE, EXPLAINED ONCE. Only for an account with no score
         on record here: the score is the record, so nothing is written
         when it is dismissed and a player who finishes one run never
         meets it again. See lib/match3-intro.php. */ ?>
<?php require_once __DIR__ . '/lib/match3-intro.php';
      match3_intro(array('game' => 'Monstrocity',
                         'played' => match3_intro_marks('monstrocity'))); ?>

<?php include 'dhc-dropmodal.php'; ?>
</html>