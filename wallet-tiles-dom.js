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
El.prototype.removeChild = function (n) {
	this._detach(n);
	n.parentNode = null;
	return n;
};
El.prototype.replaceChild = function (fresh, old) {
	var i = this.children.indexOf(old);
	if (i < 0) return old;
	this.children.splice(i, 1, fresh);
	fresh.parentNode = this;
	old.parentNode = null;
	return old;
};
/* textContent reads the tree, because an EVM tile's NAME is built from a
   text node and a <small> and the whole point of building it that way is
   that it never goes near innerHTML. Reading only this node's own text
   would make the name check pass on an empty string. */
Object.defineProperty(El.prototype, 'textContent', {
	get: function () {
		if (this._text !== undefined) return this._text;
		return this.children.map(function (c) { return c.textContent; }).join('');
	},
	set: function (v) { this._text = String(v); this.children = []; }
});
El.prototype.querySelectorAll = function (sel) {
	var c = sel.replace(/^\./, '');
	return this.children.filter(function (n) { return n.classList.contains(c); });
};
El.prototype.querySelector = function () { return this._small; };

var registry = {};
global.document = {
	getElementById: function (id) { return registry[id] || null; },
	createElement: function (t) { return new El(t); },
	/* A text node is an El that is only text. The EVM tile builds its name
	   this way on purpose -- the name comes from a browser extension -- so
	   the stub has to support it or the check for "never innerHTML" cannot
	   run at all. */
	createTextNode: function (t) {
		var n = new El('#text');
		n.textContent = String(t);
		return n;
	}
};
/* A window that really dispatches, so "listen first, then ask" is tested
   rather than assumed: a requestProvider sent before the listener exists
   reaches nobody, and that is exactly the bug this shape prevents. */
var listeners = {};
global.CustomEvent = function (type, init) {
	this.type = type;
	this.detail = init && init.detail;
};
global.window = {
	cardano: {},
	addEventListener: function (type, fn) {
		(listeners[type] = listeners[type] || []).push(fn);
	},
	dispatchEvent: function (ev) {
		(listeners[ev.type] || []).forEach(function (fn) { fn(ev); });
		return true;
	}
};
/* What the wallets would announce when asked. Set by a test before it calls
   evmDiscover(); each entry is announced in response to requestProvider. */
global.__announce = [];
listeners['eip6963:requestProvider'] = [function () {
	global.__announce.forEach(function (d) {
		global.window.dispatchEvent({type: 'eip6963:announceProvider', detail: d});
	});
}];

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

/*
 * ---- the EVM grid (EIP-6963) ----
 *
 * WHY THIS IS RUN AND NOT GREPPED. The bug a PERPs holder reported is a
 * question about WHICH OBJECT a click reaches: Phantom was installed,
 * MetaMask held window.ethereum, and the old code preferred MetaMask out of
 * .providers. No substring match can see that the Phantom tile ends up
 * calling Phantom. So the real discovery, the real render and the real tile
 * handler are executed here, and the check follows the provider identity
 * through the click.
 */
function runEvmChecks(api) {
	var box = new El('div');
	box.id = 'wallet-polygon-list';
	registry['wallet-polygon-list'] = box;
	var legacy = tile('evm-btn', 'wallet-panel is-off');
	registry['evm-btn-name'] = new El('span');
	var note = new El('div');
	note.id = 'polygon-note';
	registry['polygon-note'] = note;
	var anchor = new El('p');
	anchor.id = 'evm-both-note';
	registry['evm-both-note'] = anchor;
	box.appendChild(legacy);
	box.appendChild(anchor);

	var mm      = {isMetaMask: true,  __id: 'mm'};
	var phantom = {isPhantom: true, isMetaMask: true, __id: 'ph'};

	/* ---- nothing announced: the pre-6963 path must still work ---- */
	api.evmRender();
	ok(!api.evmDiscovered(), 'evmDiscovered() reports a wallet before anything announced');
	ok(legacy.style.display !== 'none',
	   'with nothing announced the fallback tile is hidden, so a wallet too old for '
	 + 'EIP-6963 has nothing to click at all');

	/* ---- two wallets announce ---- */
	global.__announce = [
		{info: {rdns: 'io.metamask', name: 'MetaMask', icon: 'data:image/png;base64,AA'},
		 provider: mm},
		{info: {rdns: 'app.phantom', name: 'Phantom', icon: 'data:image/svg+xml;base64,BB'},
		 provider: phantom},
		/* A REMOTE ICON, which the spec forbids and an extension can send
		   anyway. Nothing here may end up in a src. */
		{info: {rdns: 'com.example.sneaky', name: 'Sneaky Wallet',
		        icon: 'https://example.invalid/track.png'}, provider: {__id: 'sn'}}
	];
	api.evmDiscover();
	ok(api.evmDiscovered(), 'nothing was captured from the announcements -- either the '
	 + 'listener is attached AFTER requestProvider is dispatched, or the detail is '
	 + 'being read from the wrong place');

	var panels = box.querySelectorAll('.wallet-panel').filter(function (p) {
		return p.classList.contains('evm-disc');
	});
	ok(legacy.style.display === 'none',
	   'the fallback tile is still showing next to the discovered ones, so the grid '
	 + 'offers the same wallet twice');
	var live = panels.filter(function (p) { return !p.classList.contains('is-off'); });
	ok(live.length === 3,
	   'the grid shows ' + live.length + ' live tiles for three announced wallets');
	ok(panels[0] === live[0] && panels[1] === live[1] && panels[2] === live[2],
	   'the installed wallets are not the first two tiles, so the only pressable ones '
	 + 'are buried among the dimmed');

	var names = panels.map(function (p) { return p.textContent; });
	ok(/Phantom/.test(names.join(' ')),
	   'Phantom announced itself and still has no tile -- this is the reported bug');
	ok(panels.filter(function (p) { return p.classList.contains('is-off'); }).length
	   === api.EVM_KNOWN.length - 2,
	   'the wallets that did NOT announce are missing from the grid, so nobody is told '
	 + 'what they could install');
	ok(panels.filter(function (p) { return /Not installed/.test(p.textContent); }).length
	   === api.EVM_KNOWN.length - 2, 'a dimmed EVM tile does not say it is not installed');

	/* THE FIX ITSELF: the Phantom tile must reach Phantom's provider. */
	var picked = null;
	global.polygonConnect = function (k) { picked = k; };
	var ph = panels.filter(function (p) { return /Phantom/.test(p.textContent); })[0];
	ok(ph && typeof ph.onclick === 'function', 'the Phantom tile has no click handler');
	if (ph && ph.onclick) ph.onclick();
	ok(picked === 'app.phantom',
	   'clicking Phantom asked for "' + picked + '" instead of app.phantom');
	ok(picked && api.EVM_FOUND[picked] && api.EVM_FOUND[picked].provider === phantom,
	   'the Phantom tile resolves to a provider that is not Phantom -- which is exactly '
	 + 'the window.ethereum race EIP-6963 exists to end');
	ok(api.EVM_FOUND['io.metamask'].provider === mm,
	   'MetaMask no longer resolves to MetaMask');

	/* A dimmed tile must not be clickable: pointer-events is a stylesheet
	   rule and the node check cannot see it, so the handler must be absent. */
	var dim = panels.filter(function (p) { return p.classList.contains('is-off'); })[0];
	ok(dim && typeof dim.onclick !== 'function',
	   'a wallet that is not installed still has a connect handler bound');

	/* ---- THE SAME WALLET ANNOUNCING TWICE ---- a wallet re-announces
	   every time anything on the page asks, and the page is not the only
	   thing that can ask. */
	var wasFound = Object.keys(api.EVM_FOUND).length;
	global.window.dispatchEvent({type: 'eip6963:announceProvider', detail: {
		info: {rdns: 'app.phantom', name: 'Phantom', icon: 'data:image/svg+xml;base64,BB'},
		provider: phantom
	}});
	ok(Object.keys(api.EVM_FOUND).length === wasFound,
	   'a repeated announcement added another entry -- the grid then shows the same '
	 + 'wallet twice');
	ok(box.querySelectorAll('.wallet-panel').filter(function (p) {
		return /Phantom/.test(p.textContent);
	}).length === 1, 'Phantom has more than one tile after announcing twice');

	/* ---- announced twice: the grid rebuilds, it does not accumulate ---- */
	panels = box.querySelectorAll('.wallet-panel').filter(function (p) {
		return p.classList.contains('evm-disc');
	});
	var before = panels.length;
	api.evmRender();
	api.evmRender();
	var after = box.querySelectorAll('.wallet-panel').filter(function (p) {
		return p.classList.contains('evm-disc');
	}).length;
	ok(after === before,
	   'two renders left ' + after + ' tiles against ' + before + ' -- the grid is '
	 + 'appending, and it renders on every announcement and every poll pass');
	ok(box.children[box.children.length - 1] === anchor,
	   'the tiles were built AFTER the notes, so the advice sits above the wallets');

	/* ---- a remote icon is not rendered ---- */
	var sneaky = panels.filter(function (p) { return /Sneaky/.test(p.textContent); })[0];
	var simg = sneaky && sneaky.children[0];
	ok(simg && simg.tag !== 'img',
	   'an announced icon that is not a data URI was put in a src -- that is a '
	 + 'third-party URL fetched from inside the wallet modal, for every holder who '
	 + 'opens Connect Wallet');
	ok(simg && simg.textContent === 'SW',
	   'a wallet whose icon was refused shows no mark at all, so the tile is blank');
	var pimg = ph.children[0];
	ok(pimg.tag === 'img' && String(pimg.src).indexOf('data:') === 0,
	   'a legitimate data: icon was thrown away with the remote ones');

	/* ---- the name is a text node, never markup ---- */
	ok(ph.innerHTML === '',
	   'the EVM tile builds its name through innerHTML, and that name comes from a '
	 + 'browser extension');

	/* ---- Phantom sets isMetaMask, so order in EVM_WALLETS is load-bearing ---- */
	ok(api.evmName(phantom) === 'Phantom',
	   'evmName() called Phantom "' + api.evmName(phantom) + '" -- Phantom sets '
	 + 'isMetaMask on its EVM provider for compatibility, so a check that reaches '
	 + 'isMetaMask first renames it');
	ok(api.evmName(mm) === 'MetaMask', 'evmName() no longer recognises MetaMask');

	/* ---- what gets recorded against the wallet row ---- */
	ok(api.evmVia('Phantom') === 'phantom',
	   'a Phantom link would be recorded as "' + api.evmVia('Phantom') + '"');
	ok(api.evmVia('Coinbase Wallet') === 'coinbase',
	   'a two-word wallet name is sent whole, and the endpoint whitelist holds one word');
}
