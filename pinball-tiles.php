<?php
/**
 * pinball-tiles.php -- the tile foundry, as a page.
 *
 * CRYPT RAIDER's board is to be a product of its texture rather than a
 * collection of decals: seamless 16-bit tiles underneath everything,
 * so re-skinning the table is a palette swap instead of a commission.
 *
 * And because pixels are only numbers, the tiles are GENERATED. That
 * means the look can be designed, argued over and thrown away for
 * free, before any of it is handed to an image model -- which is both
 * expensive and very hard to steer toward a specific pixel style.
 *
 * This page exists because that argument has to happen somewhere you
 * can see it, on the device it will be played on. Nothing here is
 * loaded from a file; every pixel on screen was computed in the
 * browser by pinball-tiles.js.
 */
/*
 * The include order is admin-verify.php's, because that one is known to
 * work. admin_require() lives in admin-lib.php rather than db.php -- I
 * assumed otherwise and shipped a fatal, having grepped for a CALL to
 * it and read that as proof of a definition.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();   // before any output, and before header.php

$page_title_override = 'Crypt Raider tile foundry';
include 'header.php';
?>
<div class="row">
	<div class="main tf-wrap">

		<h1 class="tf-h">TILE FOUNDRY</h1>
		<p class="tf-lead">Every tile below is generated in code, not loaded.
		Nothing here is an image file. Change a palette and the whole board
		changes with it.</p>

		<div class="tf-controls">
			<label>Zoom
				<select id="tf-zoom">
					<option value="2">2x</option>
					<option value="4" selected>4x</option>
					<option value="6">6x</option>
					<option value="8">8x</option>
				</select>
			</label>
			<label>Tile
				<select id="tf-size">
					<option value="16">16px</option>
					<option value="32" selected>32px</option>
					<option value="64">64px</option>
				</select>
			</label>
			<label>Seed
				<input type="number" id="tf-seed" value="7" min="1" max="999" step="1">
			</label>
		</div>

		<div id="tf-grid" class="tf-grid"></div>

		<h2 class="tf-h2">TILED, AT SIZE</h2>
		<p class="tf-lead">A tile that looks fine alone can still read as a grid
		across an area. This is the test that matters: if you can pick the
		repeat out of the field below, the tile is not finished.</p>
		<div class="tf-controls">
			<label>Surface <select id="tf-field-kind"></select></label>
			<label>Palette <select id="tf-field-pal"></select></label>
		</div>
		<canvas id="tf-field" class="tf-field"></canvas>

	</div>
</div>

<style>
.tf-wrap { padding-bottom: 28px; }
.tf-h { font:bold 1rem/1 'Courier New',monospace; letter-spacing:.3em; color:#00c8a0;
  border:0; padding:0; margin:4px 0 8px; }
.tf-h2 { font:bold .8rem/1 'Courier New',monospace; letter-spacing:.24em; color:#00c8a0;
  border:0; padding:0; margin:26px 0 6px; text-align:left; }
.tf-lead { font-size:.82rem; color:#a9c2d0; margin:0 0 14px; }
.tf-controls { display:flex; flex-wrap:wrap; gap:14px; margin:0 0 16px;
  font:.7rem/1 'Courier New',monospace; letter-spacing:.1em; color:#6c8899; }
.tf-controls label { display:flex; align-items:center; gap:6px; }
.tf-controls select, .tf-controls input { background:#0d1e2e; color:#e8eaed;
  border:1px solid #2d4a5c; border-radius:4px; padding:4px 6px; font:inherit; width:auto; }
.tf-grid { display:grid; grid-template-columns:repeat(auto-fill,minmax(150px,1fr)); gap:14px; }
.tf-cell { background:#070d13; border:1px solid #23394a; border-radius:6px; padding:8px; }
.tf-cell canvas { display:block; width:100%; height:auto; image-rendering:pixelated; border-radius:3px; }
.tf-cap { font:.58rem/1.4 'Courier New',monospace; letter-spacing:.1em;
  color:#6c8899; margin-top:6px; text-transform:uppercase; }
.tf-cap b { color:#00c8a0; font-weight:bold; }
.tf-field { display:block; width:100%; height:auto; image-rendering:pixelated;
  border:1px solid #23394a; border-radius:6px; }
</style>

<script src="pinball-tiles.js?v=<?php echo skl_asset_v(); ?>"></script>
<script>
(function () {
	var grid  = document.getElementById('tf-grid');
	var zoomI = document.getElementById('tf-zoom');
	var sizeI = document.getElementById('tf-size');
	var seedI = document.getElementById('tf-seed');
	var fKind = document.getElementById('tf-field-kind');
	var fPal  = document.getElementById('tf-field-pal');
	var field = document.getElementById('tf-field');
	if (!grid || !window.PBTiles) return;

	var kinds = PBTiles.kinds;
	var pals  = Object.keys(PBTiles.palettes);

	kinds.forEach(function (k) {
		var o = document.createElement('option'); o.value = k; o.textContent = k; fKind.appendChild(o);
	});
	pals.forEach(function (p) {
		var o = document.createElement('option'); o.value = p; o.textContent = p; fPal.appendChild(o);
	});
	fKind.value = 'stone'; fPal.value = 'crypt';

	function build() {
		var size = +sizeI.value, zoom = +zoomI.value, seed = +seedI.value || 1;
		grid.innerHTML = '';
		kinds.forEach(function (kind) {
			pals.forEach(function (pal) {
				var cell = document.createElement('div');
				cell.className = 'tf-cell';
				var cv = document.createElement('canvas');
				/* Drawn 3x3 so the seam is on screen, not just implied. */
				cv.width = size * 3; cv.height = size * 3;
				var ctx = cv.getContext('2d');
				ctx.imageSmoothingEnabled = false;
				ctx.fillStyle = ctx.createPattern(PBTiles.tile(kind, pal, size, seed), 'repeat');
				ctx.fillRect(0, 0, cv.width, cv.height);
				cv.style.maxWidth = (size * 3 * zoom / 2) + 'px';
				var cap = document.createElement('div');
				cap.className = 'tf-cap';
				cap.innerHTML = '<b>' + kind + '</b> / ' + pal;
				cell.appendChild(cv); cell.appendChild(cap);
				grid.appendChild(cell);
			});
		});
		drawField();
	}

	function drawField() {
		var size = +sizeI.value, seed = +seedI.value || 1;
		var w = Math.min(760, field.parentNode.clientWidth || 600);
		field.width = w; field.height = Math.round(w * 1.35);
		var ctx = field.getContext('2d');
		ctx.imageSmoothingEnabled = false;
		ctx.fillStyle = ctx.createPattern(PBTiles.tile(fKind.value, fPal.value, size, seed), 'repeat');
		ctx.fillRect(0, 0, field.width, field.height);
	}

	[zoomI, sizeI, seedI].forEach(function (el) { el.addEventListener('change', build); });
	seedI.addEventListener('input', build);
	[fKind, fPal].forEach(function (el) { el.addEventListener('change', drawField); });
	window.addEventListener('resize', drawField);
	build();
})();
</script>
</html>
