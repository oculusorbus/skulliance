import {Lucid} from "https://unpkg.com/lucid-cardano@0.8.7/web/mod.js";
window.Lucid = Lucid;

let walletBusy = false;

/*
 * Connect a wallet.
 *
 * EVERY failure in here used to be silent. There was no try/catch, and the
 * modal was only opened once the whole chain had already succeeded -- so a
 * locked extension, a dismissed approval popup, an unreachable Blockfrost, or
 * a wallet with no stake key all produced exactly one symptom: clicking the
 * icon did nothing at all. Reported by a new user trying to add a second
 * wallet, who had no way to tell any of those apart.
 *
 * So: feedback before the first await, and every path ends in a message.
 */
async function connectWallet(wallet) {
	if (wallet === "none") return;
	if (walletBusy) return;   // a second click used to start a second chain
	walletBusy = true;

	openWalletModal();
	showWalletConnecting(wallet);

	try {
		const the_wallet = window.cardano && window.cardano[wallet];
		if (!the_wallet) throw new Error("missing-extension");

		// enable() FIRST, because it is what raises the wallet's own approval
		// popup. Initialising Lucid first meant waiting on a network round trip
		// before the user saw their wallet ask for anything.
		const api = await the_wallet.enable();

		/*
		 * NO PROVIDER. This is the fix for:
		 *
		 *   Uncaught (in promise) CostModel operation 166 out of bounds. Max is 166
		 *
		 * Passing a Blockfrost provider makes Lucid.new() fetch live protocol
		 * parameters and hand the cost models to CML. Cardano has since grown
		 * more cost-model entries than the pinned lucid-cardano@0.8.7 WASM can
		 * accept, so that call now throws for everyone, on every wallet.
		 *
		 * We never build a transaction here. All we do is read two addresses,
		 * and in Lucid the provider is optional -- every line that touches
		 * protocol parameters and cost models sits behind `if (provider)`.
		 * selectWallet()'s address() and rewardAddress() only decode what the
		 * CIP-30 extension already returned. So dropping the provider skips the
		 * broken path entirely rather than working around it.
		 *
		 * It also removes a Blockfrost API key that was sitting in readable
		 * client-side source. The server uses its own key from config; this one
		 * was separate, and is no longer needed at all.
		 */
		const lucid = await Lucid.new(undefined, "Mainnet");
		lucid.selectWallet(api);
		const address = await lucid.wallet.address();
		const stakeAddress = await lucid.wallet.rewardAddress();
		/*
		 * Previously `if (stakeAddress !== "")` with no else, which was wrong
		 * twice over. Lucid's rewardAddress() returns NULL when the wallet has
		 * no stake key, not "" -- so null !== "" passed, and a wallet with no
		 * staking address was sent to the server as though it had one. And when
		 * it did fail the check, there was no else, so it left silently.
		 */
		if (!stakeAddress) throw new Error("no-stake-address");

		sendAddress(address, stakeAddress, wallet);
	} catch (e) {
		walletBusy = false;
		showWalletResult(false, walletErrorMessage(e, wallet));
	}
}

/*
 * Turn whatever the extension threw into something a player can act on.
 *
 * CIP-30 rejects with a plain {code, info} object, NOT an Error, so this has to
 * read both shapes.
 */
function walletErrorMessage(e, wallet) {
	const name = capitalizeFirstLetter(wallet);
	if (e && e.message === "missing-extension") {
		return name + " did not respond. Make sure the extension is installed, unlocked, and enabled for this site, then try again.";
	}
	if (e && e.message === "no-stake-address") {
		return name + " returned no staking address. A wallet has to be delegated to a stake pool before it can be connected.";
	}
	// code 2 is CIP-30 APIError.Refused -- the approval popup was dismissed.
	// That is a choice, not a fault, so it should not read like a crash.
	if (e && (e.code === 2 || e.code === -3)) {
		return "Connection cancelled in " + name + ". Nothing was changed.";
	}
	const detail = (e && (e.info || e.message)) ? String(e.info || e.message) : "Unknown error.";
	return "Could not connect to " + name + ". " + detail;
}

window.connectWallet = connectWallet;

function sendAddress(address, stakeaddress, wallet) {
	const formData = new FormData();
	formData.append('wallet', wallet);
	formData.append('address', address);
	formData.append('stakeaddress', stakeaddress);

	openWalletModal();
	showWalletLoading();

	fetch('wallet-ajax.php', { method: 'POST', body: formData })
		.then(r => r.json())
		.then(data => { walletBusy = false; showWalletResult(data.success, data.message, data.redirect || null); })
		.catch(() => { walletBusy = false; showWalletResult(false, 'Connection error. Please try again.'); });
}

window.openWalletModal = function() {
	document.getElementById('wallet-modal-overlay').style.display = 'block';
	document.getElementById('wallet-modal').style.display = 'flex';
};

window.closeWalletModal = function() {
	document.getElementById('wallet-modal-overlay').style.display = 'none';
	document.getElementById('wallet-modal').style.display = 'none';
	/* Cleared on the way out, so pressing the wallet icon afterwards opens
	   the ordinary modal rather than the first-run pitch a second time. */
	var fr = document.getElementById('wallet-firstrun');
	if (fr) fr.style.display = 'none';
	/* Closing resets to the top. Reopening into the XRPL grid because that is
	   where you were last week is disorienting, and it is also the only place
	   a stale Xaman panel could survive a close. */
	if (typeof WALLET_MULTICHAIN !== 'undefined' && WALLET_MULTICHAIN) walletStepCur = 'chain';
	resetWalletModal();
};

/*
 * THE MODAL HAS STEPS NOW -- chain picker, Cardano grid, XRPL grid -- so
 * hiding #wallet-grid is no longer the same as clearing the modal. Hiding only
 * that one would leave the chain picker sitting above the spinner. walletStep
 * and walletHideSteps are defined in header.php and exist on every page,
 * including logged-out ones where there is no chain step at all.
 */
function walletClearSteps() {
	if (typeof walletHideSteps === 'function') walletHideSteps();
	else document.getElementById('wallet-grid').style.display = 'none';
}

function showWalletLoading() {
	walletClearSteps();
	const refresh = document.querySelector('.wallet-modal-refresh');
	if (refresh) refresh.style.display = 'none';
	const status = document.getElementById('wallet-status');
	status.innerHTML = '<div class="wallet-spinner"></div><p class="wallet-status-text">Verifying NFTs&hellip;<br><small>This may take a moment.</small></p>';
	status.style.display = 'flex';
}

/*
 * Shown the instant an icon is clicked, before anything can block or fail.
 * Names the wallet, because the next thing the player should see is that
 * extension's own approval popup -- and if it does not appear, knowing which
 * one we are waiting on is the whole diagnosis.
 */
function showWalletConnecting(wallet) {
	walletClearSteps();
	const refresh = document.querySelector('.wallet-modal-refresh');
	if (refresh) refresh.style.display = 'none';
	const status = document.getElementById('wallet-status');
	status.innerHTML = '<div class="wallet-spinner"></div><p class="wallet-status-text">Waiting for ' +
		capitalizeFirstLetter(wallet) + '&hellip;<br><small>Approve the connection in your wallet.</small></p>';
	status.style.display = 'flex';
}

function showWalletResult(success, message, redirect) {
	const status = document.getElementById('wallet-status');
	const iconClass = success ? 'wallet-result-icon success' : 'wallet-result-icon error';
	const icon = success ? '&#10003;' : '&#10007;';
	let actions = '';
	if (success && redirect) {
		actions = '<a href="' + redirect + '" class="wallet-refresh-btn wallet-result-action">Go to Dashboard &rarr;</a>';
	} else if (!success) {
		actions = '<button class="wallet-refresh-btn wallet-result-action" onclick="resetWalletModal()">Try Again</button>';
	}
	status.innerHTML =
		'<span class="' + iconClass + '">' + icon + '</span>' +
		'<p class="wallet-status-text">' + message + '</p>' +
		actions;
}

window.resetWalletModal = function() {
	// Without this, a failed attempt would leave the guard latched and every
	// later click would be swallowed -- reintroducing the exact bug this fixes.
	walletBusy = false;
	/* Back to the step the user was on, not to the top. "Try Again" after a
	   failed Eternl connect should return to the Cardano grid -- sending them
	   to the chain picker would make them re-pick a chain they never left. */
	if (typeof walletStep === 'function') walletStep(walletStepCur);
	else document.getElementById('wallet-grid').style.display = '';
	const refresh = document.querySelector('.wallet-modal-refresh');
	if (refresh) refresh.style.display = '';
	const status = document.getElementById('wallet-status');
	status.style.display = 'none';
	status.innerHTML = '';
};

function capitalizeFirstLetter(string) {
	if (string === "typhoncip30") return "Typhon";
	if (string === "gerowallet") return "Gero";
	if (string === "LodeWallet") return "Lode";
	if (string === "nufi") return "NuFi";
	return string.charAt(0).toUpperCase() + string.slice(1);
}

(function ($) {
	const SupportedWallets = [
		'lace',
		'eternl',
		'vespr',
		'typhoncip30',
		'tokeo',
		'yoroi',
		'gerowallet',
		'LodeWallet',
		'nufi'
	];

	let retries = 10;
	let loop = null;
	const InstalledWallets = [];

	async function findWallets() {
		if (window.cardano !== undefined) {
			SupportedWallets.forEach((wallet) => {
				if (window.cardano[wallet] !== undefined && !InstalledWallets.includes(wallet)) {
					InstalledWallets.push(wallet);
				}
			});
		}

		retries--;

		if (retries <= 0) {
			clearInterval(loop);
			populateWalletGrid(InstalledWallets);
		}
	}

	const fallbackIcons = {
		'lace':        'icons/lace.svg',
		'eternl':      'icons/eternl.png',
		'vespr':       'icons/vespr.svg',
		'typhoncip30': 'icons/typhon.svg',
		'tokeo':       'icons/tokeo.png',
		'yoroi':       'icons/yoroi.svg',
		'gerowallet':  'icons/gero.svg',
		'nufi':        'icons/nufi.svg',
	};

	function populateWalletGrid(wallets) {
		const grid = document.getElementById('wallet-grid');
		if (!grid) return;

		grid.innerHTML = '';

		/*
		 * EVERY SUPPORTED WALLET, WITH THE INSTALLED ONES FIRST.
		 *
		 * It used to render only what CIP-30 reported, so somebody with none
		 * of them reached a line of text and no way to learn what would
		 * work. Showing all of them makes the empty state the answer --
		 * these are the wallets, you have none, install one -- and showing
		 * the installed ones first means a holder with exactly one does not
		 * hunt for the only tile they can press.
		 *
		 * fallbackIcons IS the supported list. It already exists because
		 * some extensions report bad data: URIs, and keeping a second list
		 * beside it is how the two come to disagree.
		 */
		const installed = new Set(wallets);
		const keys = Object.keys(fallbackIcons)
			.sort((a, b) => (installed.has(b) ? 1 : 0) - (installed.has(a) ? 1 : 0));

		keys.forEach((walletKey) => {
			const have = installed.has(walletKey);
			const info = have ? window.cardano[walletKey] : null;
			/* capitalizeFirstLetter already special-cases the keys that are
			   not names -- typhoncip30, gerowallet, nufi. A second lookup
			   table beside it is how the two come to disagree, which is the
			   same argument fallbackIcons wins above. */
			const name = capitalizeFirstLetter(walletKey);
			// Prefer local icons when defined (avoids bad data URIs from some extensions)
			const icon = fallbackIcons[walletKey] || (info && info.icon) || 'icons/wallet.png';

			const panel = document.createElement('div');
			panel.className = 'wallet-panel' + (have ? '' : ' is-off');
			panel.title = have ? 'Connect ' + name : name + ' is not installed';
			panel.setAttribute('aria-disabled', have ? 'false' : 'true');
			/* .is-off is pointer-events:none, so this never fires while it is
			   dimmed -- the guard is the stylesheet's, not a flag here. */
			panel.onclick = function() { connectWallet(walletKey); };
			panel.innerHTML =
				'<img class="wallet-panel-icon" src="' + icon + '" alt="' + name + '">' +
				'<span class="wallet-panel-name">' + name +
				(have ? '' : '<small>Not installed</small>') + '</span>';
			grid.appendChild(panel);
		});

		if (wallets.length === 0) {
			/*
			 * "INSTALL ANY OF THE ABOVE" IS IMPOSSIBLE ADVICE ON A PHONE.
			 *
			 * There are no browser extensions on iOS or Android, so a
			 * Cardano holder on mobile was being told to do something that
			 * cannot be done -- and Cardano is the one chain whose empty
			 * state never mentioned the route that does work. Solana and
			 * the EVM chains have said this for a while; this is the one
			 * that was missed.
			 *
			 * The route is real and needs no code: CIP-30 injects
			 * window.cardano inside a wallet app's own dApp browser exactly
			 * as an extension does on a desktop, so opening the site in
			 * there connects normally.
			 *
			 * BOTH CASES IN ONE LINE, the same shape the other chains use,
			 * rather than sniffing the user agent -- a desktop reader skims
			 * past the phone half, and a phone reader finds the only thing
			 * they can act on.
			 */
			const note = document.createElement('div');
			note.className = 'wallet-panel-empty';
			/* Wrapped so the sentences stay whole. The first cut split
			   "no wallet extensions on mobile" across two fragments, and a
			   check looking for that phrase could not see it -- which is
			   also how a reader skims it. */
			note.innerHTML =
				'No Cardano wallet detected. Install any of the above to connect. ' +
				'On a phone, open <strong>skulliance.io/staking</strong> inside the ' +
				'<strong>Eternl</strong>, <strong>Vespr</strong> or <strong>Typhon</strong> ' +
				'app\'s own browser &mdash; ' +
				'there are no wallet extensions on mobile.';
			grid.appendChild(note);
		}
	}

	$(document).ready(() => {
		loop = setInterval(findWallets, 200);

		const refreshForm = document.getElementById('refreshWallet');
		if (refreshForm) {
			refreshForm.addEventListener('submit', function(e) {
				e.preventDefault();
				showWalletLoading();
				fetch('wallet-ajax.php', { method: 'POST', body: new FormData(this) })
					.then(r => r.json())
					.then(data => showWalletResult(data.success, data.message, data.redirect || null))
					/* NOT "connection error" ANY MORE. The refresh can legitimately
					   take a while -- the Cardano verifier retries each address
					   up to four times -- and the only way this catch fires is a
					   response that never arrived, because wallet-ajax.php
					   returns JSON even on a fatal. The old wording read as "it
					   broke, and who knows what happened to your NFTs", which
					   until the snapshot landed was a fair reading. */
					.catch(() => showWalletResult(false,
						'That took longer than expected, so the refresh may still be '
						+ 'finishing. Nothing has been lost -- reload in a minute, and '
						+ "tonight's pass picks up anything still missing."));
			});
		}
	});
})(jQuery);
