/*
 * wallet-tiles-dom.js -- the DOM that wallet-tiles-harness.php runs the real
 * Connect Wallet tile code against.
 *
 * NOT A TEST OF THIS FILE. The harness extracts walletTile(),
 * walletSortInstalled() and populateWalletGrid() from header.php and
 * wallet.js and executes them here, because "installed first" is a question
 * about node ORDER and no amount of grepping can see order. Everything below
 * is only enough of the DOM for those three functions to run: class lists,
 * child order, insertBefore moving an existing node.
 *
 * Node, not a browser, on purpose -- see MAINTENANCE.md. The harness suite
 * must stay runnable from a shell with no display and no network.
 */
function El(tag) {
	this.tag = tag || 'div';
	this.children = [];
	this.parentNode = null;
	this._cls = '';
	this._html = '';
	this._small = null;
	this.style = {};
	this.attrs = {};
	this.id = '';
	this.title = '';
	this.onclick = null;
	var self = this;
	this.classList = {
		contains: function (c) { return self._cls.split(/\s+/).indexOf(c) !== -1; },
		add: function (c) { if (!this.contains(c)) self._cls = (self._cls + ' ' + c).trim(); },
		remove: function (c) {
			self._cls = self._cls.split(/\s+/).filter(function (x) { return x && x !== c; }).join(' ');
		},
		/* Two-argument toggle, which is the form walletTile() uses. */
		toggle: function (c, on) { if (on) this.add(c); else this.remove(c); }
	};
}
Object.defineProperty(El.prototype, 'className', {
	get: function () { return this._cls; },
	set: function (v) { this._cls = v; }
});
Object.defineProperty(El.prototype, 'firstChild', {
	get: function () { return this.children[0] || null; }
});
Object.defineProperty(El.prototype, 'innerHTML', {
	get: function () { return this._html; },
	/* Assigning innerHTML empties the element, which is how the Cardano grid
	   clears itself before a rebuild. Miss that and every poll pass would
	   append another eight tiles. */
	set: function (v) { this._html = v; this.children = []; }
});
El.prototype.setAttribute = function (k, v) { this.attrs[k] = v; };
El.prototype.getAttribute = function (k) { return this.attrs[k]; };
El.prototype._detach = function (n) {
	var i = this.children.indexOf(n);
	if (i > -1) this.children.splice(i, 1);
};
El.prototype.appendChild = function (n) {
	if (n.parentNode) n.parentNode._detach(n);
	n.parentNode = this;
	this.children.push(n);
	return n;
};
/* MOVES the node if it is already a child -- the whole sort depends on it. */
El.prototype.insertBefore = function (n, ref) {
	if (n.parentNode) n.parentNode._detach(n);
	var i = ref ? this.children.indexOf(ref) : this.children.length;
	if (i < 0) i = this.children.length;
	n.parentNode = this;
	this.children.splice(i, 0, n);
	return n;
};
El.prototype.querySelectorAll = function (sel) {
	var c = sel.replace(/^\./, '');
	return this.children.filter(function (n) { return n.classList.contains(c); });
};
El.prototype.querySelector = function () { return this._small; };

var registry = {};
global.document = {
	getElementById: function (id) { return registry[id] || null; },
	createElement: function (t) { return new El(t); }
};
global.window = { cardano: {} };

function tile(id, cls) {
	var e = new El('div');
	e.id = id;
	e.className = cls;
	e._small = new El('small');
	e._small.textContent = 'Browser extension';
	registry[id] = e;
	return e;
}
function order(box) {
	return box.children.map(function (n) { return n.id || n.className; }).join(',');
}
function ok(c, w) { console.log(c ? 'ok ' + w : 'FAIL  ' + w); }

function runChecks(populateWalletGrid, fallbackIcons) {
	var keys = Object.keys(fallbackIcons);

	/* ---- the sort, which is the part a substring match cannot see ---- */
	var box = new El('div');
	registry['box'] = box;
	['a', 'b', 'c', 'd'].forEach(function (id, i) {
		var t = tile(id, 'wallet-panel' + (i % 2 ? ' is-off' : ''));
		box.appendChild(t);
	});
	var note = new El('div');
	note.className = 'wallet-panel-empty';
	box.appendChild(note);

	window.walletSortInstalled('box');
	ok(order(box) === 'a,c,b,d,wallet-panel-empty',
	   'walletSortInstalled() left the tiles as ' + order(box) + ' -- the installed ones '
	 + 'must come first and must keep their own relative order');
	window.walletSortInstalled('box');
	ok(order(box) === 'a,c,b,d,wallet-panel-empty',
	   'a second pass reshuffled the grid to ' + order(box) + ' -- it runs every 250ms '
	 + 'for ten seconds, so the tiles would visibly dance');
	ok(box.children[box.children.length - 1] === note,
	   'the sort hoisted the advice note above the tiles');

	/* ---- walletTile(), per-tile state ---- */
	var t = tile('t1', 'wallet-panel is-off');
	t.style.display = 'none';
	var live = window.walletTile('t1', true, 'Not installed');
	ok(live === true, 'walletTile() does not report an installed wallet as found, so the '
	 + 'detect loop never stops polling');
	ok(t.style.display === '', 'walletTile() left an inline display on a live tile');
	ok(!t.classList.contains('is-off'), 'a detected wallet stays dimmed and unclickable');
	ok(t.attrs['aria-disabled'] === 'false', 'a live tile is still aria-disabled');
	ok(t._small.textContent === 'Browser extension',
	   'walletTile() overwrote a live tile\'s own caption with the off text');

	var u = tile('t2', 'wallet-panel');
	var off = window.walletTile('t2', false, 'Not installed');
	ok(off === false, 'walletTile() counted a missing wallet as found');
	ok(u.classList.contains('is-off'),
	   'a wallet that is NOT installed is left live -- clicking it calls a connect that '
	 + 'cannot work');
	ok(u.attrs['aria-disabled'] === 'true', 'a dimmed tile is not aria-disabled');
	ok(u._small.textContent === 'Not installed', 'a dimmed tile does not say so');

	/* ---- the Cardano grid ---- */
	var grid = new El('div');
	registry['wallet-grid'] = grid;

	window.cardano = { yoroi: { icon: 'x' } };
	populateWalletGrid(['yoroi']);
	var panels = grid.querySelectorAll('.wallet-panel');
	ok(panels.length === keys.length,
	   'the Cardano grid rendered ' + panels.length + ' of ' + keys.length + ' supported '
	 + 'wallets -- all of them must show, installed or not');
	var on = panels.filter(function (p) { return !p.classList.contains('is-off'); });
	ok(on.length === 1 && panels[0] === on[0],
	   'the one installed Cardano wallet is not the first tile, so it is buried among '
	 + 'seven that cannot be clicked');
	ok(panels.filter(function (p) { return /Not installed/.test(p.innerHTML); }).length
	   === keys.length - 1, 'the dimmed Cardano tiles do not say they are not installed');
	ok(panels.every(function (p) { return typeof p.onclick === 'function'; }),
	   'a Cardano tile has no click handler at all');

	/* NOBODY INSTALLED, which is the case the old code had nothing for. */
	window.cardano = {};
	populateWalletGrid([]);
	panels = grid.querySelectorAll('.wallet-panel');
	ok(panels.length === keys.length,
	   'with no Cardano wallet installed the grid shows ' + panels.length + ' tiles -- '
	 + 'this is the whole point: the list IS the answer to "what do I install"');
	ok(panels.every(function (p) { return p.classList.contains('is-off'); }),
	   'a tile is live with nothing installed');
	ok(grid.querySelectorAll('.wallet-panel-empty').length === 1,
	   'nothing tells the holder none of these were detected');

	/* REBUILT, NOT APPENDED TO. The grid is repopulated on every CIP-30
	   poll pass. */
	populateWalletGrid([]);
	ok(grid.querySelectorAll('.wallet-panel').length === keys.length,
	   'a second populate left ' + grid.querySelectorAll('.wallet-panel').length
	 + ' tiles -- the grid is appending instead of rebuilding');

	/* RELATIVE ORDER AMONG THE INSTALLED ONES. */
	window.cardano = { yoroi: {}, eternl: {} };
	populateWalletGrid(['yoroi', 'eternl']);
	panels = grid.querySelectorAll('.wallet-panel');
	var first2 = panels.slice(0, 2).map(function (p) {
		return /alt="([^"]+)"/.exec(p.innerHTML)[1];
	}).join(',');
	ok(first2 === 'Eternl,Yoroi',
	   'two installed Cardano wallets sorted as ' + first2 + ' -- they must lead the grid '
	 + 'in the supported list\'s own order');

	/* THE NAMES, which is why walletLabels exists. */
	populateWalletGrid([]);
	var html = grid.querySelectorAll('.wallet-panel').map(function (p) {
		return p.innerHTML;
	}).join(' ');
	ok(!/Typhoncip30|Gerowallet|Nufi/.test(html),
	   'a tile is labelled with its CIP-30 key (Typhoncip30 / Gerowallet / Nufi) rather '
	 + 'than the name the wallet actually goes by');
	ok(/>Typhon</.test(html) && /Gero/.test(html) && /NuFi/.test(html),
	   'Typhon, Gero or NuFi is missing from the grid');
}
