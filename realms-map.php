<?php
/**
 * realms-map.php — the world map, without a login.
 *
 * WHY IT IS ITS OWN PAGE. The map lives on realms.php, which is behind
 * verify.php and skulliance.php, so the one thing on this platform that
 * is worth showing a stranger was the one thing a stranger could not
 * reach. Every share of it was a screenshot.
 *
 * NO skulliance.php AND NO verify.php. Including either redirects to
 * Discord, which is exactly what this page exists not to do -- the same
 * rule skullpaper.php carries at the top of its own header, and there
 * is a harness assertion on it because it is the kind of line somebody
 * adds while fixing something else.
 *
 * NOTHING HERE IS NEW EXPOSURE. The map carries usernames, avatars,
 * realm names and levels; profile.php already serves any username and
 * avatar to anyone without a login, and a realm's levels are what the
 * raid screen shows an attacker before they commit. This publishes the
 * same facts on a nicer surface.
 *
 * header.php, NOT site-header.php. The map needs the platform's
 * stylesheets and its nav renders its member menu inside isset($name),
 * so it degrades to the public nav on its own. site-header.php is
 * self-contained navigation for pages that carry their own CSS, which
 * this one does not: it wants dist/map.css, and header.php is where
 * that link is gated.
 *
 * ROOT-RELATIVE LINKS ONLY. Session cookies here are host-only, so an
 * absolute https://www.skulliance.io link would silently log out anyone
 * browsing the bare domain.
 */
include_once 'db.php';

/*
 * The member nav renders inside isset($name), so a signed-in reader
 * gets their own menu here and a stranger gets the public one. Set only
 * when there is really a session: assigning "" would make isset() true
 * and draw a member navbar with nobody in it.
 */
if (isset($_SESSION['userData'])) {
	$name = $_SESSION['userData']['username'] ?? $_SESSION['userData']['name'] ?? null;
	if ($name === null) unset($name);
}

/*
 * ---------------------------------------------------------------------
 * THE FILTER, FOR USER 1 AND NOBODY ELSE.
 * ---------------------------------------------------------------------
 * The map draws one slice of the board -- active realms that have fought
 * inside REALM_MAP_ACTIVE_DAYS -- and there was no way to look at the
 * rest: a realm claimed and abandoned, a realm switched off, or simply
 * every realm ever made.
 *
 * GATED SERVER-SIDE, NOT JUST HIDDEN. The dropdown is only drawn for
 * user 1, but that is cosmetic; what matters is that the MODE is thrown
 * away for everybody else, so adding ?realms=all by hand shows a
 * stranger exactly what it shows a stranger today. A control that is
 * merely not rendered is not a permission.
 *
 * adminIsSuper() rather than a second hardcoded 1: ADMIN_SUPER_USER is
 * where that number lives, and admin_require() cannot be used here --
 * it answers 404, and this page exists precisely to be public.
 */
require_once __DIR__ . '/admin-lib.php';
$rm_admin = adminIsSuper();
$rm_modes = realm_map_modes();
$rm_mode  = 'active';
if ($rm_admin && isset($_GET['realms']) && isset($rm_modes[(string) $_GET['realms']])) {
	$rm_mode = (string) $_GET['realms'];
}

$page_title_override = 'Skulliance Realms world map';
$extra_head = '<meta name="description" content="The live world map of Skulliance Realms: faction territories, active raids and every realm on the board.">'
	. '<meta property="og:title" content="Skulliance Realms world map">'
	. '<meta property="og:description" content="Faction territories, active raids and every realm on the board, updated as the week turns.">';

include 'header.php';
?>
<div class="row" id="map">
	<div class="main">
		<?php
		/*
		 * NO HEADING AND NO EXPLAINER. There was a title and a
		 * paragraph here describing what the map is, how territory
		 * size works and what a click does. The owner cut it: "we
		 * don't need all this verbiage, the map speaks for itself".
		 * That is right, and it generalises -- a page whose whole point
		 * is a picture should open on the picture. The name of the
		 * page lives in the tab ($page_title_override) and the
		 * sentence that described it lives in the meta description,
		 * where it does its job for search without standing between
		 * the reader and the art.
		 */
		?>
<?php if ($rm_admin): ?>
		<?php /* Navigates rather than re-renders: window.csvData is emitted
		         by PHP further down, so the honest way to change the data
		         is to ask the server again. A reload is the refresh. */ ?>
		<form method="get" class="rm-filter">
			<label for="rm-mode">Show</label>
			<select id="rm-mode" name="realms"
			        onchange="this.form.submit()">
<?php foreach ($rm_modes as $rm_k => $rm_v): ?>
				<option value="<?php echo htmlspecialchars($rm_k); ?>"<?php
					echo $rm_k === $rm_mode ? ' selected' : ''; ?>><?php
					echo htmlspecialchars($rm_v['label']); ?></option>
<?php endforeach; ?>
			</select>
			<noscript><button type="submit">Show</button></noscript>
			<span class="rm-filter-note">Only you can see this.</span>
		</form>
<?php endif; ?>
		<div id="container-wrapper">
			<div id="container"></div>
		</div>
		<div class="popup-overlay" id="popup-overlay">
			<div class="popup-content">
				<button class="popup-close" id="popup-close">&#x2715;</button>
				<img class="popup-image" id="popup-image" src="" alt="Realm Image">
				<div class="popup-footer">
					<img class="popup-avatar" id="popup-avatar" src="" alt="Avatar">
					<div class="popup-info">
						<p class="popup-user" id="popup-user"></p>
						<p class="popup-realm" id="popup-realm"></p>
					</div>
				</div>
				<div class="popup-stats">
					<div class="popup-stat">
						<img class="popup-stat-icon" id="popup-faction-icon" src="" alt="">
						<span id="popup-faction-name"></span>
					</div>
					<div class="popup-stat">
						<span class="popup-stat-label">Avg Level</span>
						<span class="popup-stat-value" id="popup-avg-level"></span>
					</div>
					<div id="popup-raid-chips"></div>
				</div>
				<div class="popup-dossier" id="popup-dossier"></div>
			</div>
		</div>
		<?php if (!isset($name)) { ?>
		<?php
		/*
		 * WHAT IT TAKES TO APPEAR HERE, STATED CORRECTLY.
		 *
		 * This said "you are on this map from the first week", which
		 * the query flatly contradicts: getFactionsRealmsMapData()
		 * selects realms that have raided or been raided inside
		 * REALM_MAP_ACTIVE_DAYS, so a realm claimed today and left
		 * alone is not drawn at all. Telling a newcomer they will be
		 * on the map and then leaving them off it is the worst
		 * possible first week.
		 *
		 * THE NUMBER COMES FROM THE CONSTANT, not from a sentence
		 * somebody typed next to it, so the copy cannot drift from the
		 * filter it describes.
		 *
		 * AND THE BUTTON IS NOT .button. flexbox.css gives that class
		 * width:100%, font-size:2rem and a 6px drop shadow -- the old
		 * platform slab, which is exactly the "old UI style" this
		 * block was called out for. rm-go is the realms-onboarding
		 * treatment instead: same accent, sane size, sized to its text.
		 */
		?>
		<div class="rm-join">
			<div class="rm-join-copy">
				<strong>Claim a plot and play.</strong>
				<span>Free to start. Realms show here once they have raided
				      or been raided in the last <?php echo (int) REALM_MAP_ACTIVE_DAYS; ?> days.</span>
			</div>
			<a class="rm-go" href="realms.php">Start a realm</a>
		</div>
		<?php } ?>
	</div>
</div>
<?php
/* The same two emitters realms.php uses, so the public map is the live
   map and not a second query that can drift from it. */
getFactionsRealmsMapData($conn, $rm_mode);
getActiveRaidsMapData($conn);
$conn->close();
?>
<?php /* map-kit.js FIRST: map.js uses its globals at parse time, and
         map-world.js before map.js because map.js calls mwWorld() to
         build the continent. Same order as realms.php, same reasons. */ ?>
<?php if ($rm_admin): ?>
<style>
/* Scoped to the one control, and it answers dist/flexbox.css's `.dropdown`
   fixed width the same way the admin pickers do -- this select is not
   given that class, but the bare-element rules for colour still reach it. */
.rm-filter { display:flex; align-items:center; gap:10px; flex-wrap:wrap;
  margin:0 0 12px; font-size:.82rem; color:rgba(255,255,255,.65); }
.rm-filter select { max-width:100%; padding:8px 11px; font-size:.9rem;
  border-radius:6px; background:#0d1e2e; color:#D6DDDE;
  border:1px solid rgba(0,200,160,.25); }
.rm-filter-note { color:rgba(255,255,255,.35); font-size:.72rem; }
@media (max-width:560px) { .rm-filter select { width:100%; } }
</style>
<?php endif; ?>
<script type="text/javascript" src="map-kit.js?v=<?php echo skl_asset_v(); ?>"></script>
<script type="text/javascript" src="map-world.js?v=<?php echo skl_asset_v(); ?>"></script>
<script type="text/javascript" src="map.js?v=<?php echo skl_asset_v(); ?>"></script>
</html>
