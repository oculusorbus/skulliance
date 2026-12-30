<!doctype html>
<html>
<head>
  <title><?php echo isset($page_title_override) ? htmlspecialchars($page_title_override) : 'Skulliance'; ?></title>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">

  <!-- PWA -->
  <link rel="manifest" href="/staking/manifest.webmanifest">
  <!-- Same VERSION-file mtime signal version.php serves -- see that file's
       own comment. Was filemtime(__FILE__) (header.php's own mtime), which
       missed any push that didn't happen to touch header.php itself. -->
  <meta name="app-version" content="<?php echo @filemtime(__DIR__ . '/VERSION') ?: time(); ?>">
  <meta name="theme-color" content="#161616">
  <meta name="application-name" content="Skulliance">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
  <meta name="apple-mobile-web-app-title" content="Skulliance">
  <meta name="mobile-web-app-capable" content="yes">
<?php include __DIR__ . '/lib/favicon-head.php'; ?>

  <!-- Self-hosted, not loaded from Google's CDN (ajax.googleapis.com) --
       a staker on Brave couldn't use Missions/Realms at all for months:
       Brave's Shields (or a filter list it ships) resolves that specific
       host to nowhere (net::ERR_NAME_NOT_RESOLVED in their own console),
       jQuery never loads, and every $-dependent script on the page --
       skulliance.js, wallet.js, missions.php's own inline script --
       throws "$ is not defined" and silently does nothing. Self-hosting
       removes the cross-origin dependency entirely; nothing left for a
       privacy blocklist to target by domain. dist/jquery-3.6.3.min.js
       pulled directly from code.jquery.com (the jQuery Foundation's own
       CDN, not a third-party mirror), unmodified. -->
  <script src="dist/jquery-3.6.3.min.js"></script>
  <?php /* ------------------------------------------------------------------
       BROKEN DISCORD AVATARS, HEALED ON SIGHT.

       users.avatar holds a Discord avatar HASH and is only written at login.
       Change your avatar on Discord and the hash we hold is dead: the URL is
       still well-formed, the CDN 404s, and the page shows a broken image.
       Players on a long session never log in again, so theirs stays broken --
       and it is the ACTIVE ones it hurts, since a dormant player at least
       reads as dormant.

       ONE LISTENER FOR THE WHOLE PLATFORM, and that is the point of doing it
       here. 101 places across 20 files hand-build this URL; adding an onerror
       to each is 101 edits and the 102nd will forget. Error events do NOT
       bubble, but they DO capture -- so a single capture-phase listener on
       document sees every image that fails anywhere on the page, including
       ones injected later by ajax, which is most of them.

       The cascade: stored hash -> ask Discord once and write it back ->
       placeholder. See avatar-lib.php.
       ------------------------------------------------------------------ */ ?>
  <script>
  (function () {
    var CDN  = 'cdn.discordapp.com/avatars/';
    var SKULL = 'icons/skull.png';
    /* One request per id per page, however many times the avatar appears --
       a leaderboard can show the same broken player twenty times. Holds the
       in-flight promise so later images wait on the first call rather than
       starting their own. */
    var inflight = {};
    /* AND ONE AT A TIME, which is not the same thing. Deduping by id still
       let a page with five different broken avatars fire five refreshes in
       the same instant; each one costs a Discord API call, Discord rate-limits
       the burst, and the endpoint records every rejection as an hour's
       backoff. The next hour's single attempt then lands in the next burst and
       loses again -- one account stayed broken for days that way, and looked
       from the outside exactly like a deleted Discord account.
       Chained, so the calls go out in series with a gap between them. */
    var queue = Promise.resolve();
    var SPACING_MS = 250;

    function placeholder(img) {
      /* Clear the marker last: setting the source fires another error if the
         placeholder itself is missing, and we must not loop on that. */
      var a = avatarAttr(img);
      if (!a || img.getAttribute(a) === SKULL) return;
      img.setAttribute(a, SKULL);
    }

    /* SVG <image> COUNTS TOO, and it is a different attribute. The realms map
       draws its markers as SVG images, whose tagName is the lowercase 'image'
       and whose source is href, not src -- so a listener that tests for 'IMG'
       and reads src skips the one page where every face on screen is an
       avatar. */
    function avatarAttr(el) {
      if (!el || !el.tagName) return null;
      var t = String(el.tagName).toLowerCase();
      if (t === 'img')   return 'src';
      if (t === 'image') return el.hasAttribute('href') ? 'href' : 'xlink:href';
      return null;
    }
    document.addEventListener('error', function (e) {
      var img = e.target;
      var attr = avatarAttr(img);
      if (!attr) return;
      var src = img.getAttribute(attr) || '';
      if (src.indexOf(CDN) === -1) return;
      /* Second failure for this element: the refreshed URL is broken too, so
         stop. Without this the swap below can ping-pong. */
      /* dataset works on SVG elements too, so one guard covers both. */
      if (img.dataset.avatarTried) { placeholder(img); return; }
      img.dataset.avatarTried = '1';

      var m = src.match(/avatars\/(\d{5,25})\//);
      if (!m) { placeholder(img); return; }
      var id = m[1];

      if (!inflight[id]) {
        inflight[id] = queue = queue.then(function () {
          return fetch('ajax/avatar-refresh.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: 'discord_id=' + encodeURIComponent(id)
          }).then(function (r) { return r.json(); })
            .catch(function () { return { url: null }; })
            .then(function (d) {
              /* Space the NEXT one, not this one: the answer is handed on
                 immediately and only the queue waits. */
              return new Promise(function (go) {
                setTimeout(function () { go(d); }, SPACING_MS);
              });
            });
        });
      }
      inflight[id].then(function (d) {
        /* Every copy of this avatar on the page, not just the one that
           failed -- the others are about to fail for the same reason. Both
           element kinds, each by its own attribute. */
        var frag = CDN + id + '/';
        var all = document.querySelectorAll(
          'img[src*="' + frag + '"], image[href*="' + frag + '"]');
        var fix = (d && d.url) ? d.url : SKULL;
        for (var i = 0; i < all.length; i++) {
          var a = avatarAttr(all[i]);
          if (!a) continue;
          all[i].dataset.avatarTried = '1';
          all[i].setAttribute(a, fix);
        }
        if (!all.length) { img.setAttribute(attr, fix); }
      });
    }, true);   /* capture: error does not bubble */
  })();
  </script>
  <!--<link href="dist/output.css" rel="stylesheet">-->
<?php require_once __DIR__ . '/lib/asset-version.php'; /* skl_asset_v() */ ?>
  <link href="dist/flexbox.css?v=<?php echo skl_asset_v(); ?>" rel="stylesheet">
  <link href="dist/modal.css?v=<?php echo skl_asset_v(); ?>" rel="stylesheet">
  <link href="dist/circular-progress-bar.css?v=<?php echo skl_asset_v(); ?>" media="all" rel="stylesheet" />
  <?php /*
   * THE GRADIENT-AND-BORDER LAYER, on trial. Deleting this one link is
   * the whole revert; ?polish=0 on any URL turns it off without one.
   * It must come after flexbox.css: every rule in it matches the
   * specificity of the one it shadows, so document order is the only
   * thing making it win.
   */ ?>
  <?php if (!isset($_GET['polish']) || $_GET['polish'] !== '0'): ?>
  <link href="dist/polish.css?v=<?php echo skl_asset_v(); ?>" rel="stylesheet">
  <?php /* AND THE SWEEP, which does by colour what the stylesheet cannot do
           by name: fifty three pages carry panels in their own inline
           <style>, which outranks any <link>, each with its own class
           names -- but all one palette. defer, because it reads layout
           for every element and must not do that during load. */ ?>
  <script src="dist/polish-sweep.js?v=<?php echo skl_asset_v(); ?>" defer></script>
  <?php endif; ?>
  <?php
  /*
   * THE PATH, NOT THE WHOLE REQUEST URI.
   *
   * This was basename($_SERVER['REQUEST_URI']), which is
   * "realms.php?preview=newcomer" the moment anything is appended --
   * so the comparison failed and the page rendered with NO map.css at
   * all. Found by building the newcomer preview and wondering why the
   * form looked like 2009: it was unstyled, and so was the map on any
   * other realms.php link that ever carries a query string.
   */
  /* realms-map.php is the same map on a public page and needs the same
     stylesheet; without this it renders unstyled for every stranger,
     which is the exact bug the comment above was written about. */
  $sk_path = basename(parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
  if ($sk_path === "realms.php" || $sk_path === "realms-map.php") {
  ?>
	  <link href="dist/map.css?v=<?php echo skl_asset_v(); ?>" media="all" rel="stylesheet" />
	  <link href="dist/realms-onboarding.css?v=<?php echo skl_asset_v(); ?>" media="all" rel="stylesheet" />
  <?php
  }
  /*
   * TESTIMONIALS: EVERY PAGE, NO LIST.
   *
   * This was gated on an allowlist -- realms, the map, profile, index
   * -- back when the ask lived only on the raid screen. Then the ask
   * went platform-wide onto launchpad.php and the list did not, so
   * launchpad served the modal markup with no stylesheet behind it.
   * `.tst-overlay { display: none }` is what hides that markup, so
   * both dialogs rendered as plain content in the footer: a heading,
   * a textarea and two buttons, sitting under the page.
   *
   * An allowlist for a component that can be included anywhere is a
   * standing invitation to repeat that, and the file is small. It
   * loads everywhere now, and the modal also carries its own inline
   * guard so it cannot unroll even if this link fails.
   */
  ?>
	  <link href="dist/testimonials.css?v=<?php echo skl_asset_v(); ?>" media="all" rel="stylesheet" />
  <script type="text/javascript">
	  // Toggle burger menu
	  function toggleMenu(){
	  	if(document.getElementById('burger-icon').src == "https://www.skulliance.io/staking/images/menu.png"){
	  		document.getElementById('burger-icon').src = "https://www.skulliance.io/staking/images/close.png";
	  		document.getElementById("navbar").classList.add('show-menu');
	  		document.getElementById("navbar").classList.remove('hide-menu');
	  		// Auto-expand Play section — most-used on mobile, saves one tap
	  		var playMenu = document.querySelector('.nav-dropdown.navbar-first .nav-dropdown-menu');
	  		if(playMenu) playMenu.classList.add('open');
	  	}else{
	  		document.getElementById('burger-icon').src = "https://www.skulliance.io/staking/images/menu.png";
	  		document.getElementById("navbar").classList.add('hide-menu');
	  		document.getElementById("navbar").classList.remove('show-menu');
	  	}
	  }
	  // Toggle dropdown (mobile)
	  function toggleDropdown(el){
	  	var menu = el.nextElementSibling;
	  	var isOpen = menu.classList.contains('open');
	  	document.querySelectorAll('.nav-dropdown-menu.open').forEach(function(m){ m.classList.remove('open'); });
	  	if(!isOpen) menu.classList.add('open');
	  }
  </script>
  <script type="module" src="wallet.js?v=<?php echo skl_asset_v(); ?>"></script>
  <script>
    // Register service worker — needed for Android PWA install eligibility.
    if ('serviceWorker' in navigator) {
      window.addEventListener('load', function() {
        navigator.serviceWorker.register('/staking/service-worker.js', { scope: '/staking/' });
      });
    }
  </script>
  <?php if(isset($extra_head)) echo $extra_head; ?>
</head>
<body>
<?php
/*
 * VIEWING AS SOMEBODY ELSE, SAID ON EVERY PAGE.
 *
 * The failure mode of an impersonation is not a bug, it is forgetting --
 * doing something ordinary while wearing another person's account, where
 * the points spent and the raids started are theirs. So the bar is fixed,
 * it carries the way out, and it is drawn before anything else on the
 * page. See lib/impersonate-lib.php for the two things that are held back
 * while it is on.
 */
if (is_file(__DIR__ . '/lib/impersonate-lib.php')) {
	require_once __DIR__ . '/lib/impersonate-lib.php';
	echo imp_banner();
}
?>
<!-- Global navigation loader — shown when clicking any internal link -->
<style>
#nav-loader {
    position: fixed; inset: 0;
    background: #07111d;
    z-index: 99999;
    display: none; flex-direction: column;
    align-items: center; justify-content: center; gap: 20px;
    opacity: 0; transition: opacity .25s ease;
}
#nav-loader.active { opacity: 1; }
/* The stall panel. Hidden until the navigation has visibly failed to
   arrive, so a normal load never shows a hint of it. */
#nav-stall { display: none; max-width: 320px; text-align: center; padding: 0 20px; }
#nav-loader.stalled #nav-stall { display: block; }
#nav-loader.stalled .nl-bar-wrap, #nav-loader.stalled .nl-text { display: none; }
#nav-stall .ns-why { font-size: .8rem; color: #9fb4c4; line-height: 1.55; margin: 0 0 14px; }
#nav-stall .ns-why b { color: #c8dce8; }
#nav-stall .ns-row { display: flex; gap: 9px; justify-content: center; flex-wrap: wrap; }
#nav-stall button {
    font: inherit; font-size: .8rem; letter-spacing: .04em; padding: 10px 18px;
    cursor: pointer; border: 1px solid #00c8a0; background: #00c8a0; color: #07111d;
}
#nav-stall button.ghost { background: transparent; color: #00c8a0; }
@keyframes nl-bar { to { width: 90%; } }
@keyframes lp { 0%,100%{opacity:.3;transform:scale(.92)} 50%{opacity:1;transform:scale(1)} }
.nl-bar-wrap { width: 200px; height: 3px; background: rgba(255,255,255,.08); border-radius: 2px; overflow: hidden; }
.nl-bar      { height: 100%; background: #00c8a0; width: 0%; }
.nl-text     { font-size: .78rem; color: rgba(255,255,255,.35); letter-spacing: .1em; text-transform: uppercase; }
</style>
<div id="nav-loader">
    <div style="animation:lp 1.2s ease-in-out infinite;"><img src="/staking/pwa/skulliance-logo-icon.png" alt="" width="35" height="48"></div>
    <div class="nl-bar-wrap"><div class="nl-bar"></div></div>
    <div class="nl-text">Loading&hellip;</div>
    <div id="nav-stall">
        <p class="ns-why" id="ns-why"></p>
        <div class="ns-row">
            <button type="button" id="ns-retry">Try again</button>
            <button type="button" id="ns-cancel" class="ghost">Stay on this page</button>
        </div>
    </div>
</div>
<script>
(function(){
    /*
     * THE LOADER USED TO HAVE NO WAY OUT.
     *
     * It covers the whole screen the moment an internal link is clicked, its
     * bar animates for twelve seconds and then sits at 90%, and nothing ever
     * cancels it. On a good connection that is invisible. On a failing one it
     * is a full-screen spinner with no cancel, no retry and no explanation --
     * and because the app is display:standalone there is no address bar or
     * reload button behind it either. The reported behaviour was closing the
     * app and reopening it, which is the only thing left to do.
     *
     * So the loader now gives up out loud. After STALL_MS it says what it
     * thinks is wrong and offers both ways out: try the same page again, or
     * stay where you were -- the old page is still loaded and perfectly
     * usable underneath.
     *
     * 9 seconds: long enough that a slow-but-working page is not interrupted
     * (the bar's own animation runs 12s, so this lands while it is visibly
     * still going), short enough to beat the point where someone force-quits.
     */
    var STALL_MS = 9000;
    /* ONE SPELLING OF THE BREADCRUMB KEY. It is written by the click
       handler and read by the reporter at the foot of this script, and a
       typo in either is a recorder that silently never reports. */
    var NAV_WANT_KEY = 'sk-nav-want';
    /* The page being left, written only when nothing was pressed to leave
       it -- which is what a back gesture, a back button or a mouse's side
       button looks like from in here. */
    var NAV_LEFT_KEY = 'sk-nav-left';
    var stallTimer = null;
    var pendingDest = null;

    function connectionNote() {
        if (!navigator.onLine) {
            return 'Your device reports <b>no internet connection</b>. Wi-Fi that has ' +
                   'dropped its route out looks like this too - switching to mobile data usually clears it.';
        }
        var c = navigator.connection || navigator.mozConnection || navigator.webkitConnection;
        if (c && (c.effectiveType === 'slow-2g' || c.effectiveType === '2g')) {
            return 'You are online but the connection is <b>very slow</b> (' + c.effectiveType +
                   '), so the page may still be on its way.';
        }
        if (c && c.downlink === 0) {
            return 'Your device says it is online but <b>nothing is getting through</b> - ' +
                   'usually a Wi-Fi network that has lost its route out.';
        }
        return 'You appear to be <b>online</b>, so the request is most likely stuck rather than refused.';
    }

    function showStall() {
        var el = document.getElementById('nav-loader');
        var why = document.getElementById('ns-why');
        if (!el || !why) return;
        why.innerHTML = '<b>This is taking longer than usual.</b><br>' + connectionNote();
        el.classList.add('stalled');
    }

    function hideNavLoader() {
        var el = document.getElementById('nav-loader');
        if (stallTimer) { clearTimeout(stallTimer); stallTimer = null; }
        if (!el) return;
        el.classList.remove('stalled', 'active');
        el.style.display = 'none';
    }

    function showNavLoader() {
        var el = document.getElementById('nav-loader');
        if (!el) return;
        var bar = el.querySelector('.nl-bar');
        if (bar) { var nb = bar.cloneNode(true); nb.style.animation = 'nl-bar 12s ease-out forwards'; bar.parentNode.replaceChild(nb, bar); }
        el.classList.remove('stalled');
        el.style.transition = 'none';
        el.style.opacity = '1';
        el.style.display = 'flex';
        el.classList.add('active');
        if (stallTimer) clearTimeout(stallTimer);
        stallTimer = setTimeout(showStall, STALL_MS);
    }

    document.addEventListener('DOMContentLoaded', function () {
        var r = document.getElementById('ns-retry');
        var c = document.getElementById('ns-cancel');
        /* Retry re-issues the same navigation and restarts the clock, so a
           second stall is reported too rather than hanging silently. */
        if (r) r.addEventListener('click', function () {
            var dest = pendingDest || window.location.href;
            var el = document.getElementById('nav-loader');
            if (el) el.classList.remove('stalled');
            if (stallTimer) clearTimeout(stallTimer);
            stallTimer = setTimeout(showStall, STALL_MS);
            window.location.href = dest;
        });
        /* The page underneath never went anywhere -- it is still loaded and
           still works. Dismissing is a real option, not a placebo. */
        if (c) c.addEventListener('click', hideNavLoader);
    });

    /* Losing the connection while waiting is the one case where we know
       immediately, so do not make them wait out the full nine seconds. */
    window.addEventListener('offline', function () {
        var el = document.getElementById('nav-loader');
        if (el && el.classList.contains('active')) showStall();
    });
    document.addEventListener('click', function(e) {
        var a = e.target.closest('a[href]');
        if (!a || e.ctrlKey || e.metaKey || e.shiftKey || e.altKey) return;
        var href = a.getAttribute('href');
        if (!href || href.charAt(0) === '#' || href.indexOf('javascript') === 0) return;

        /*
         * A DOWNLOAD IS NOT A NAVIGATION.
         *
         * <a download> saves a file and leaves the page exactly where it is,
         * so there is nothing for the loader to wait on. Intercepting it was
         * worse than pointless: preventDefault() cancelled the save, and the
         * replacement `location.href = dest` sent the tab at the href -- a
         * data: URL, which Chrome refuses to navigate to at the top level and
         * refuses silently. The download never happened, the loader never had
         * a page load to hide it, and nine seconds later it announced that the
         * connection was stuck. Nothing had been requested at all.
         *
         * Reported on the avatar wall's Download PNG; admin-flyers.php had it
         * too and nobody had tried it.
         */
        if (a.hasAttribute('download')) return;

        /*
         * Only http(s) is a page. The old test below reads "no http:// prefix
         * means internal", so EVERY other scheme -- data:, blob:, mailto:,
         * tel: -- came through as an internal page load and got the same
         * treatment. There are no mailto: links on the platform today, which
         * is the only reason this has not been reported before.
         */
        if (/^[a-z][a-z0-9+.\-]*:/i.test(href) && !/^https?:/i.test(href)) return;

        // Only internal links
        var isInternal = href.charAt(0) === '/' || href.charAt(0) === '.' ||
                         (!href.match(/^https?:\/\//) || href.indexOf(window.location.hostname) !== -1);
        if (isInternal && a.target !== '_blank') {
            // Prevent default so we can flush DOM changes before navigating.
            // Mobile browsers won't repaint between classList changes and navigation
            // unless we yield back to the rendering engine first.
            e.preventDefault();
            var navbar = document.getElementById('navbar');
            if (navbar && navbar.classList.contains('show-menu')) {
                navbar.classList.remove('show-menu');
                var icon = document.getElementById('burger-icon');
                if (icon) icon.src = 'https://www.skulliance.io/staking/images/menu.png';
            }
            showNavLoader();
            var dest = a.href;
            pendingDest = dest;
            /* WRITE DOWN WHERE THIS WAS MEANT TO GO. The next page compares
               it against where it actually ended up -- see the reporter at
               the foot of this script. Two players landed on pages they had
               not pressed and neither could say what they had pressed. */
            try {
                sessionStorage.setItem(NAV_WANT_KEY, JSON.stringify({
                    p: (a.pathname || '').split('/').pop(),
                    l: (a.textContent || '').replace(/\s+/g, ' ').trim().slice(0, 40),
                    f: (location.pathname || '').split('/').pop(),
                    t: Date.now()
                }));
            } catch (err) {}
            setTimeout(function(){ window.location.href = dest; }, 50);
        }
    });
    /*
     * AND WHERE IT ACTUALLY LANDED.
     *
     * Reported twice in one night: "it goes directly to the DHC Arena
     * page" from the realms Barracks, and "I tried to access the fighters
     * page from the main menu and it took me to a different page". There
     * is no redirect to either page anywhere in the platform, so the only
     * explanations left are a tap landing on a link nobody aimed at, or
     * something navigating that is not in the source. Both leave no trace
     * on the device, which is why this exists.
     *
     * TWO EVENTS, AND THEY ARE DIFFERENT QUESTIONS:
     *   mismatch -- a link was pressed and the page that loaded is not the
     *               page it pointed at.
     *   nolink   -- a page was reached from another platform page with no
     *               link press recorded at all. A form, a redirect, or
     *               something navigating on its own.
     *
     * Only a fresh navigation counts. A reload or a back button is neither
     * of those and would be the bulk of the noise.
     *
     * IT SENDS NOTHING WHEN NOTHING IS WRONG, which is every other click.
     */
    function navSend(kind, wanted, here, from, label, gap) {
        var app = false;
        try {
            app = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
               || window.navigator.standalone === true;
        } catch (err) {}
        var body = 'kind=' + encodeURIComponent(kind)
                 + '&want=' + encodeURIComponent(wanted || '')
                 + '&got='  + encodeURIComponent(here || '')
                 + '&from=' + encodeURIComponent(from || '')
                 + '&label=' + encodeURIComponent(label || '')
                 + '&gap=' + (gap || 0)
                 + '&w=' + (window.innerWidth || 0)
                 + '&app=' + (app ? 1 : 0);
        try {
            fetch('/staking/ajax/nav-trace.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: body,
                keepalive: true
            }).catch(function () {});
        } catch (err) {}
    }

    /*
     * LEAVING WITHOUT PRESSING ANYTHING. The click handler writes a
     * breadcrumb for every link it follows, so its ABSENCE here is the
     * signal: the page is going away and nothing on it was pressed.
     * Written on pagehide rather than beforeunload, which a phone may
     * never fire at all.
     */
    window.addEventListener('pagehide', function () {
        try {
            if (sessionStorage.getItem(NAV_WANT_KEY)) return;   /* a link is being followed */
            sessionStorage.setItem(NAV_LEFT_KEY, JSON.stringify({
                p: (location.pathname || '').split('/').pop(),
                t: Date.now()
            }));
        } catch (err) {}
    });

    (function () {
        var want = null;
        try {
            var raw = sessionStorage.getItem(NAV_WANT_KEY);
            sessionStorage.removeItem(NAV_WANT_KEY);
            if (raw) want = JSON.parse(raw);
        } catch (err) { want = null; }

        var navType = '';
        try {
            var nt = performance.getEntriesByType('navigation');
            navType = (nt && nt[0] && nt[0].type) || '';
        } catch (err) {}

        /*
         * THE BROWSER'S OWN BACK IS THE THIRD CASE, and the evidence now
         * points at it: the page a player lands on is DIFFERENT EACH TIME
         * -- the Arena once, Realm Guardians the next -- and both are
         * pages they had been on before. Nothing on the platform can pick
         * a different destination each time; history can, because it is
         * wherever they came from.
         *
         * A back gesture leaves no click behind it, so the page being
         * LEFT writes that down (see the pagehide handler below) and the
         * page arriving on a back_forward navigation reports it.
         */
        if (navType === 'back_forward') {
            var leftRaw = null;
            try { leftRaw = sessionStorage.getItem(NAV_LEFT_KEY); } catch (err) {}
            if (!leftRaw) return;
            var left = null;
            try { left = JSON.parse(leftRaw); } catch (err) { return; }
            try { sessionStorage.removeItem(NAV_LEFT_KEY); } catch (err) {}
            if (!left || !left.p || left.p === (location.pathname || '').split('/').pop()) return;
            if (Date.now() - (left.t || 0) > 60000) return;
            navSend('wentback', '', (location.pathname || '').split('/').pop(), left.p, '', 0);
            return;
        }
        if (navType && navType !== 'navigate') return;

        var here = (location.pathname || '').split('/').pop();
        if (!here) return;

        var kind = '', from = '', label = '', wanted = '', gap = 0;
        if (want && want.p && (Date.now() - (want.t || 0)) < 60000) {
            if (want.p === here) return;          /* the link worked */
            /*
             * AND WE CAME STRAIGHT HERE FROM THE PAGE THE LINK WAS ON.
             *
             * Caught by the recorder's own first day: a player pressed
             * Logout, logout.php sent them to index.php -- which carries
             * none of this, because it is the cold public page with no
             * db.php -- and whatever they pressed THERE took them to the
             * Launchpad. The breadcrumb from the Logout press was still
             * sitting in sessionStorage eight seconds later, so the
             * Launchpad reported itself as the wrong destination for a
             * link that had done exactly what it said.
             *
             * A redirect keeps the original referrer, so a genuine
             * misfire still matches: press a link on realms.php, land
             * anywhere, and the referrer is still realms.php. A chain
             * through a page that does not report does not match, and
             * that is the whole difference. An empty referrer is not
             * evidence either way and is left alone.
             */
            if (document.referrer && document.referrer.indexOf(location.origin + '/') === 0) {
                var cameFrom = document.referrer.split('#')[0].split('?')[0].split('/').pop();
                if (want.f && cameFrom && cameFrom !== want.f) return;
            }
            kind   = 'mismatch';
            wanted = want.p;
            from   = want.f || '';
            label  = want.l || '';
            gap    = Date.now() - (want.t || 0);
        } else if (!want && document.referrer && document.referrer.indexOf(location.origin + '/') === 0) {
            var ref = document.referrer.split('#')[0].split('?')[0].split('/').pop();
            if (!ref || ref === here) return;     /* a reload by another name */
            kind = 'nolink';
            from = ref;
        }
        if (!kind) return;

        navSend(kind, wanted, here, from, label, gap);
    })();

    // Hide if browser restores page from bfcache
    window.addEventListener('pageshow', function(e) {
        if (e.persisted) {
            if (stallTimer) { clearTimeout(stallTimer); stallTimer = null; }
            var el = document.getElementById('nav-loader');
            if (el) { el.classList.remove('stalled', 'active'); setTimeout(function(){ el.style.display='none'; }, 300); }
        }
    });
})();
</script>
	<div class="container">
		<div id="burger-menu">
			<img id="burger-icon" onclick="javascript:toggleMenu();" src="https://www.skulliance.io/staking/images/menu.png"/>
		</div>
		<!-- Navigation Bar -->
		<div class="navbar" id="navbar">
		  <?php
		  /*
		   * WHAT THIS ACCOUNT HAS, FOR THE MENU. Only inside the signed-in
		   * branch, so a logged-out visitor costs nothing, and memoised so
		   * the Launchpad's own read below is free.
		   *
		   * Three indexed COUNTs on user_id. Every one of them is wrapped
		   * and a failure yields "unknown", which marks NOTHING -- this is
		   * the navigation on sixty-three pages and it must never be the
		   * reason one of them does not draw. $conn is checked rather than
		   * assumed: header.php includes nothing of its own and relies on
		   * the page having loaded db.php first, which is true today and is
		   * not a promise.
		   */
		  $sk_nav_state = array('known' => false, 'wallets' => 0, 'nfts' => 0, 'fighters' => 0);
		  if (isset($name) && isset($conn) && is_object($conn)
		      && is_file(__DIR__ . '/lib/player-state.php')) {
		  	require_once __DIR__ . '/lib/player-state.php';
		  	require_once __DIR__ . '/lib/launchpad-catalogue.php';
		  	$sk_nav_state = player_state($conn);
		  }

		  /*
		   * HOW MANY TRAIT DROPS EACH GAME STILL HAS TODAY, for the Play
		   * menu. Same defensiveness as the block above: the navigation
		   * draws on sixty-three pages and must never be the reason one of
		   * them does not. A failure leaves $sk_glance_uid at 0, and
		   * dhcf_drops_badge() returns '' for every URL -- the menu is
		   * exactly what it was before.
		   *
		   * The library is required here rather than assumed: most pages
		   * carrying this navbar have never heard of DHC.
		   */
		  $sk_glance_uid = 0;
		  if (isset($name) && isset($conn) && is_object($conn)
		      && !empty($_SESSION['userData']['user_id'])
		      && is_file(__DIR__ . '/dhcfighters-lib.php')) {
		  	require_once __DIR__ . '/dhcfighters-config.php';
		  	require_once __DIR__ . '/dhcfighters-lib.php';
		  	if (function_exists('dhcf_drops_badge')) {
		  		$sk_glance_uid = (int) $_SESSION['userData']['user_id'];
		  	}
		  }
		  /* So the menu can echo it unconditionally. The Play block calls
		     dhcf_badge_nav() rather than this, and guards on its own
		     function_exists -- this stub stays because launchpad-tile.php
		     and anything else including header.php still reach for the
		     per-URL form. */
		  if (!function_exists('dhcf_drops_badge')) {
		  	function dhcf_drops_badge($conn, $uid, $url) { return ''; }
		  }
		  ?>
		  <?php if(isset($name)){?>
		  <?php /* THE AVATAR LIVES INSIDE THE LINK NOW.
		           It was a sibling, so on a phone -- where the menu is a
		           column -- it took a row of its own above the name: 56px
		           plus its margins plus the name's row, something like a
		           third of the screen spent before the first menu item,
		           and the picture is only there as a way to the profile.
		           One row now, picture beside name, the same height as
		           every other row. On the desktop bar they were already
		           side by side, so nothing moves there. */ ?>
		  <a class="nav-me" href="profile.php<?php echo (isset($name)) ? '?username='.urlencode($name) : ''; ?>"><?php
		    if(isset($avatar_url)){ ?><img class="rounded-full" src="<?php echo $avatar_url?>" onerror="this.src='icons/skull.png'" /><?php } ?><span class="nav-me-name"><?php echo (isset($name))?$name:"";?></span></a>

		  <!-- Launchpad: a top-level link, deliberately not inside a dropdown.
		       It is the page after login and the way back to everything, so
		       burying it in a menu would defeat the point of it existing. -->
		  <a href="launchpad.php">Launchpad</a>

		  <!-- News: top-level, straight after Launchpad, because it answers
		       "what changed since I was last here" and the Launchpad puts
		       the newest item in front of you on arrival. The page is
		       PUBLIC, so this link is the member's route to it and
		       site-header.php carries the public one. -->
		  <a href="news.php">News</a>

		  <!-- Activity and Feed: top-level alongside Launchpad for the same
		       reason it is. Both answer "what is everyone doing", which is a
		       question you ask on arrival rather than hunt through a menu for,
		       and they answer it two ways -- Activity ranks the PEOPLE by how
		       much they have done, Feed is the running commentary of what
		       Skull Bot announces to Discord. Adjacent because picking between
		       them only makes sense if you can see both.

		       Feed WAS activity.php; the name moved when the ranking page
		       took it. -->
		  <a href="activity.php">Activity</a>
		  <a href="feed.php">Feed</a>

		  <?php
		  /*
		   * THE PLAY MENU IS BUFFERED so every game link in it can be
		   * badged FROM THE DATA -- see dhcf_badge_nav(). The badges used
		   * to be echoed by hand beside each <a>, which meant a new game
		   * was only badged if somebody remembered, and twice nobody did.
		   * Link a game here and it badges itself; link anything that is
		   * not a game and nothing happens.
		   */
		  ob_start();
		  ?>
		  <!-- Play -->
		  <div class="nav-dropdown navbar-first">
		    <span class="nav-dropdown-trigger" onclick="toggleDropdown(this)">Play</span>
		    <div class="nav-dropdown-menu">
		      <!-- EVERY LINK HERE GOES STRAIGHT TO THE GAME.
		           These used to point at the *game.php MARKETING pages on the
		           theory that a member might not know what a game was. In
		           practice it is an extra click on every single attempt to
		           play, forever, to re-read a pitch you have already accepted
		           by signing in.

		           It was also inconsistent: launchpad.php has always linked
		           straight to the games, so the same "Play" intent behaved
		           differently depending on which menu you used.

		           This menu only renders for a signed-in member -- the whole
		           navbar is inside `if(isset($name))` -- so the public pages
		           lose nothing. They are still reached from the homepage, from
		           site-header.php on every public page, and from search, which
		           is who they were written for. -->
		      <?php
		      /*
		       * THE MENU KNOWS WHAT YOU HAVE.
		       *
		       * Five of these go somewhere that needs a staked NFT or a
		       * Fighter first, and until now nothing said so until you had
		       * clicked. For a new member that turns a menu into a series
		       * of small refusals, which is the thing reported as the site
		       * being hard to understand.
		       *
		       * MARKED, NEVER HIDDEN, and still clickable: every one of
		       * these pages explains itself better than a missing menu
		       * entry could, and an entry that vanishes teaches somebody
		       * the platform is smaller than it is.
		       *
		       * THE REQUIREMENTS ARE THE LAUNCHPAD'S, looked up by URL --
		       * not a second list. $sk_nav_state is set just above the
		       * navbar and is false-y for anyone we cannot read, which
		       * marks nothing. See lib/player-state.php.
		       */
		      ?>
		      <a href="missions.php"<?php echo player_nav_attrs('missions.php', $sk_nav_state); ?>>Missions</a>
		      <a href="realms.php"<?php echo player_nav_attrs('realms.php', $sk_nav_state); ?>>Realms</a>
		      <!-- Listed under Realms deliberately: it reads that realm's
		           locations, soldiers and gear to build its starting position. -->
		      <a href="guardians.php">Guardians</a>
		      <a href="dhcfighters.php">DHC Fighters</a>
		      <!-- The real Arena, wired to the platform: real Fighters, a real
		           opponent, a server that owns every rule, real trait drops. The
		           throwaway it grew out of is still in the repo as
		           dhcarena-prototype.php, deliberately unlisted -- it keeps no
		           state and pays nothing, so a player finding it would only be
		           confused about which one counts. See dhcarena.md. -->
		      <a href="dhcarena.php"<?php echo player_nav_attrs('dhcarena.php', $sk_nav_state); ?>>DHC Arena</a>
		      <!-- DHC Bosses has its own address and its own ladder, but it is
		           not a second implementation: dhcbosses.php is dhcarena.php with
		           $DHC_MODE set, so the board, the client and the Crew picker are
		           the same code. It is a page rather than a panel because each
		           Fighter has a separate recovery clock for the two games, and
		           one picker showing both clocks at once could not be read. -->
		      <a href="dhcbosses.php"<?php echo player_nav_attrs('dhcbosses.php', $sk_nav_state); ?>>DHC Bosses</a>
		      <!-- WITH THE OTHER TWO DHC ENTRIES, not down with the Drop Ship
		           themes, because what a player is picking here is DHC and not
		           a battler. Every Fighter they have assembled fields in this
		           one as a soldier, so it is the third thing their Fighters do
		           and it belongs next to the first two.

		           ?project_id=5 for the same reason the two below carry one:
		           all three Drop Ship themes are one codebase switched by a
		           session value, so without it the link opens whichever theme
		           the session was last left on. -->
		      <a href="dropship/dashboard.php?project_id=5">DHC Drop Ship</a>
		      <a href="cryptcrawl.php">Crypt Crawl</a>
		      <a href="cryptconquest.php">Crypt Conquest</a>
		      <a href="monstrocity.php">Monstrocity</a>
		      <a href="monstrocity.php#boss">Boss Battles</a>
		      <a href="skullswap.php">Skull Swap</a>
		      <a href="skullracer.php">Skull Racer</a>
		      <a href="pinball.php">Sarcophagus</a>
              <a href="gauntlets.php"<?php echo player_nav_attrs('gauntlets.php', $sk_nav_state); ?>>Gauntlets</a>		
		      <!-- Obscura has no public page at all; it is internal. It used
		           to be the exception to a rule that no longer exists. -->
		      <a href="obscura.php">Obscura</a>
		      <!-- DHC Fighters and DHC Arena only. The Fighter Collection and
		           Rivalries are deliberately NOT listed here: Play is a list of
		           things to PLAY, and those two are things to look at. Both are
		           chips in dhc-nav.php, the strip across the top of every DHC
		           page, which is where someone already inside DHC will find
		           them -- and the only place they can be without this list
		           turning into every page that mentions a Fighter. -->
		      <!-- ?project_id= on EVERY one: these are a single codebase
		           switched by a session value, so without it each link opens
		           whichever theme the session was last left on.
		           DHC Drop Ship is the fifth, listed up with DHC Fighters and
		           DHC Arena rather than here, because a player picking it is
		           picking DHC. dropship/dropship.php validates the id against
		           getProjects() before storing it.
		           Ids are the ones in dropshipArtThemes(): 1 Drop Ship,
		           2 Dread City, 3 Filthy Mermaid, 4 Oculus Lounge; only the
		           first two are listed, see below. -->
		      <!-- BADGED LIKE EVERY OTHER GAME since Drop Ship joined the trait
		           rotation: the letter is the category it pays today. It had none
		           while it was a wildcard, when the mark would only ever have been
		           a '*'. All five of its boards pay the same category (they carry
		           rotates_as), so the two listed here and DHC Drop Ship above
		           always show the same letter -- which is the point, not a bug. -->
		      <a href="dropship/dashboard.php?project_id=1">Drop Ship</a>
		      <a href="dropship/dashboard.php?project_id=2">Dread City</a>
		      <!-- Filthy Mermaid (3) and Oculus Lounge (4) are deliberately
		           absent: both are reached from inside Drop Ship, and the
		           Lounge is NSFW, so neither belongs in a menu that opens
		           on every page. The ids still resolve if linked directly. -->

		      <!-- LAST, AND THAT IS THE POINT. Infiltration is the loosest
		           thing in here -- it is not a game you play on this site,
		           it is a reply you leave on X -- and a player reading down
		           a list of games will take its position as a claim about
		           what it is. Bottom of the list makes the smaller claim.
		           Same reasoning puts it last on the Launchpad.

		           HERE AND NOWHERE ELSE: it pays DHC traits, so dhc-nav.php
		           looks like its home -- but that strip is included on
		           dhcarena.php, which is PUBLIC, and this must not be put in
		           front of anonymous visitors. This navbar is inside
		           `if(isset($name))`, so the menu is the one place it can sit.

		           NO DROP BADGE, deliberately. dhcf_drops_glance() skips this
		           game three times over (unlisted, carries a limit_note, cap 0)
		           and would render nothing -- but even if it did, the number
		           would be a lie: the ration here is targets, not a daily cap,
		           so "0 left" would mean "none posted" rather than "spent". -->
		      <a href="infiltration.php">Infiltration</a>
		    </div>
		  </div>
		  <?php
		  $sk_play_html = ob_get_clean();
		  echo function_exists('dhcf_badge_nav')
		     ? dhcf_badge_nav($conn, $sk_glance_uid, $sk_play_html)
		     : $sk_play_html;
		  ?>

		  <!-- NFTs -->
		  <div class="nav-dropdown">
		    <span class="nav-dropdown-trigger" onclick="toggleDropdown(this)">NFTs</span>
		    <div class="nav-dropdown-menu">
		      <a href="my-nfts.php">My NFTs</a>
		      <?php /*
		             * UNDER NFTs, NOT UNDER PLAY. Minting is not a game -- you
		             * do not play it, you buy something with it, and a menu
		             * that files it beside the Arena is telling people the
		             * wrong thing about what they are about to do.
		             *
		             * Its own page rather than a panel on the Fighters page: it
		             * needs a wallet, a network and a sequence of steps that
		             * each take real seconds, none of which belongs next to a
		             * trait picker. Hidden entirely while the gate is shut, so
		             * nobody finds a page that can only tell them no.
		             */
		            if (function_exists('dhcmint_is_open')
		                && (dhcmint_is_open($conn, 'preprod') || dhcmint_is_open($conn, 'mainnet'))): ?>
		      <a href="dhcmint.php">Mint DHC Fighter</a>
		      <?php endif; ?>
		      <a href="store.php">Store</a>
		      <a href="auctions.php">Auctions</a>
		      <a href="raffles.php">Raffles</a>
		      <a href="collections.php">Collections</a>
		      <a href="musicvideos.php">Music Videos</a>
		      <a href="gallery.php">Gallery</a>
		      <a href="diamond-skulls.php">Diamond Skulls</a>
		      <a href="skulliverse.php">Skulliverse</a>
		    </div>
		  </div>

		  <!-- Stats -->
		  <div class="nav-dropdown">
		    <span class="nav-dropdown-trigger" onclick="toggleDropdown(this)">Stats</span>
		    <div class="nav-dropdown-menu">
		      <a href="profile.php<?php echo (isset($name)) ? '?username='.urlencode($name) : ''; ?>">Profile</a>
		      <a href="wrapped.php">Yearly Recap</a>
		      <a href="leaderboards.php">Leaderboards</a>
      <a href="analytics.php">Analytics</a>
		    </div>
		  </div>

		  <!-- Account -->
		  <div class="nav-dropdown">
		    <span class="nav-dropdown-trigger" onclick="toggleDropdown(this)">Account</span>
		    <div class="nav-dropdown-menu">
		      <a href="points.php">Points</a>
		      <a href="crafting.php">Crafting</a>
		      <a href="transactions.php">Transactions</a>
		      <a href="wallets.php">Wallets</a>
		    </div>
		  </div>

		  <?php /* ADMIN. Its own dropdown rather than a link buried under
		           Account, because it is three separate jobs and lumping
		           them behind one entry is what made the tabbed version
		           awkward to use.

		           User 1 only -- and each page checks AGAIN rather than
		           trusting that this was not rendered. The nav decides what
		           to DRAW; the page decides what to ALLOW. */
		        if (isset($_SESSION['userData']['user_id']) && (int)$_SESSION['userData']['user_id'] === 1): ?>
		  <div class="nav-dropdown">
		    <span class="nav-dropdown-trigger" onclick="toggleDropdown(this)">Admin</span>
		    <div class="nav-dropdown-menu">
		      <?php /* FROM admin_tabs(), not written out again. This list and
		               admin_chrome()'s tab strip were two hand-kept copies,
		               and a page added to one was missing from the other --
		               which is worse here, because the dropdown is how the
		               panel is actually reached. admin-lib.php echoes nothing
		               and includes nothing, so requiring it from the nav is
		               free. */
		            require_once __DIR__ . '/admin-lib.php';
		            /* GROUPED HERE TOO, from the same list. A dropdown of
		               twenty-eight undifferentiated links is the same problem
		               the tab strip had, and reading them from one source is
		               what stopped the two drifting in the first place. */
		            foreach (admin_tab_groups() as $group => $tabs) {
		                printf('<span class="nav-dd-cat">%s</span>', htmlspecialchars($group));
		                /* Named, not $t: header.php runs in the including
		                   page's scope, so a one-letter loop variable here
		                   silently overwrites one of theirs. It did. */
		                foreach ($tabs as $hdr_tab) {
		                    printf('<a href="%s">%s</a>', htmlspecialchars($hdr_tab[0]), htmlspecialchars($hdr_tab[1]));
		                }
		            } ?>
		    </div>
		  </div>
		  <?php endif; ?>

		  <a href="skullpaper.php">Skull Paper</a>
		  <a href="logout.php">Logout</a>
		  <button id="wallet-nav-btn" onclick="openWalletModal()" aria-label="Connect wallet and stake NFTs" title="Connect Wallet &mdash; stake your NFTs"><img src="icons/wallet.png" class="wallet-nav-icon" alt="Wallet"/><span class="wallet-nav-label">Connect or Refresh Wallet</span></button>
		  <?php } ?>
		</div>
		<div id="revealPoint"></div>
		<button onclick="topFunction()" id="back-to-top-button" title="Go to top">^</button>

		<!-- Confirm Modal -->
		<div id="confirm-overlay" style="display:none"></div>
		<div id="confirm-modal" role="dialog" aria-modal="true" style="display:none">
			<div class="notify-header">
				<span>Confirm</span>
				<button class="notify-close" onclick="closeConfirm()">&times;</button>
			</div>
			<div id="confirm-body" class="notify-body"></div>
			<div class="notify-footer" style="gap:10px;">
				<button onclick="closeConfirm()" class="small-button" style="background:rgba(255,255,255,0.08);color:#e8eaed;">Cancel</button>
				<button id="confirm-ok" class="small-button">Confirm</button>
			</div>
		</div>
		<script>
			function openConfirm(message, onConfirm) {
				document.getElementById('confirm-body').innerHTML = message.replace(/\r?\n/g, '<br>');
				document.getElementById('confirm-overlay').style.display = 'block';
				document.getElementById('confirm-modal').style.display = 'flex';
				document.getElementById('confirm-ok').onclick = function() {
					closeConfirm();
					onConfirm();
				};
			}
			function closeConfirm() {
				document.getElementById('confirm-overlay').style.display = 'none';
				document.getElementById('confirm-modal').style.display = 'none';
			}
			function confirmForm(form, message) {
				openConfirm(message, function() { form.submit(); });
			}
		</script>

		<!-- Notification Modal -->
		<div id="notify-overlay" onclick="closeNotify()" style="display:none"></div>
		<div id="notify-modal" role="dialog" aria-modal="true" style="display:none">
			<div class="notify-header">
				<span>Notification</span>
				<button class="notify-close" onclick="closeNotify()">&times;</button>
			</div>
			<div id="notify-body" class="notify-body"></div>
			<div class="notify-footer">
				<button onclick="closeNotify()" class="small-button">OK</button>
			</div>
		</div>
		<script>
			function openNotify(message) {
				document.getElementById('notify-body').innerHTML = message;
				document.getElementById('notify-overlay').style.display = 'block';
				document.getElementById('notify-modal').style.display = 'flex';
			}
			function closeNotify() {
				document.getElementById('notify-overlay').style.display = 'none';
				document.getElementById('notify-modal').style.display = 'none';
			}
		</script>

		<!-- Wallet Connect Modal -->
		<?php /* One flag, read by the markup below AND handed to the JS, so the
		         two can never disagree about whether there is a chain step. */
		      $wallet_multichain = isset($_SESSION['userData']['user_id']); ?>
		<div id="wallet-modal-overlay" onclick="closeWalletModal()" style="display:none"></div>
		<div id="wallet-modal" role="dialog" aria-modal="true" style="display:none">
			<div class="wallet-modal-header">
				<button type="button" class="wallet-modal-back" id="wallet-back"
				        onclick="walletStep('chain')" style="display:none"
				        aria-label="Back to chains">&#8592;</button>
				<span id="wallet-modal-title">Connect Wallet</span>
				<button class="wallet-modal-close" onclick="closeWalletModal()">&times;</button>
			</div>

			<?php /* THE FIRST-RUN BANNER. Hidden on every ordinary open; shown
			         only when the Launchpad opens this modal by itself for an
			         account with no wallet yet.

			         IT SAYS WHY, AND IT SAYS YOU CAN LEAVE. A modal that
			         appears unasked and offers only an X reads as something
			         that went wrong. Reported the other way round: a new
			         member "complained a lot about not being able to find how
			         to stake their assets", which is this same gap seen from
			         the side where nothing appeared at all. So the banner
			         states what connecting buys, and Not now is a real button
			         sitting next to it rather than a corner glyph to hunt
			         for. */ ?>
			<div id="wallet-firstrun" style="display:none">
				<p>Connect a wallet to stake your NFTs. Skulliance reads what you
				hold and starts paying points on it - <b>nothing leaves your wallet
				and you are never asked to sign anything.</b></p>
				<button type="button" class="wallet-firstrun-later"
				        onclick="closeWalletModal()">Not now, I'll look around first</button>
			</div>

			<?php /* STEP 1: WHICH CHAIN. Both are always offered, never gated on
			         what is installed -- XRPL's main wallet is Xaman, a PHONE
			         APP, so "detect then show" would hide the chain from
			         everybody on a desktop with no extension, which is most
			         people. Detection belongs on step two, where it is about
			         wallets rather than chains.

			         SIGNED-IN ONLY. For a logged-out visitor this modal IS the
			         login, and login is Cardano -- ajax/xrpl-link.php needs a
			         user_id to link to. Showing them a chain they cannot use
			         would add a click to every sign-in to reach a dead end. */ ?>
			<?php if($wallet_multichain): ?>
			<div id="wallet-chain" class="wallet-grid">
				<div class="wallet-panel" onclick="walletStep('cardano')" title="Cardano wallets">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/cardano.png" alt=""
					     onerror="walletMark(this,'ADA')">
					<span class="wallet-panel-name">Cardano<small>Lace, Eternl, Vespr&hellip;</small></span>
				</div>
				<div class="wallet-panel" onclick="walletStep('solana')" title="Solana wallets">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/solana.png" alt=""
					     onerror="walletMark(this,'SOL')">
					<span class="wallet-panel-name">Solana<small>Solflare, Phantom&hellip;</small></span>
				</div>
				<div class="wallet-panel" onclick="walletStep('polygon')" title="Polygon wallets">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/polygon.png" alt=""
					     onerror="walletMark(this,'POL')">
					<span class="wallet-panel-name">Polygon<small>MetaMask, Phantom, Rabby&hellip;</small></span>
				</div>
				<?php /* ROBINHOOD CHAIN -- the full name, and that is a brand
				         requirement rather than a preference: the chain's own
				         guidelines say to refer to the network exclusively as
				         "Robinhood Chain", and prohibit the shorthand "Hood
				         Chain". The icon is their published Feather Symbol,
				         used unaltered -- not recoloured to match the other
				         four, because the same guidelines forbid recolouring,
				         cropping or combining it with other imagery.
				         https://docs.robinhood.com/chain/brand-guidelines/

				         AND IT IS THE SAME DOOR AS POLYGON.
				         Both are EVM, so one browser wallet reports one
				         address that is valid on both -- walletStep() sends
				         this tile to the same step, and the backend links it
				         once and verifies both chains. The tile exists for
				         findability, not because there is a second wallet to
				         connect: a PERPs holder looking for "Robinhood" must
				         not have to know that Polygon is where it lives. */ ?>
				<div class="wallet-panel" onclick="walletStep('robinhood')" title="Robinhood Chain wallets">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/robinhood.png" alt=""
					     onerror="walletMark(this,'RH')">
					<span class="wallet-panel-name">Robinhood Chain<small>MetaMask, Phantom, Rabby&hellip;</small></span>
				</div>
				<div class="wallet-panel" onclick="walletStep('xrpl')" title="XRPL wallets">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/xrp.png" alt=""
					     onerror="walletMark(this,'XRP')">
					<span class="wallet-panel-name">XRPL<small>Xaman, Crossmark&hellip;</small></span>
				</div>
			</div>
			<?php endif; ?>

			<div id="wallet-grid" class="wallet-grid"<?php if($wallet_multichain) echo ' style="display:none"'; ?>>
				<div class="wallet-panel-empty">Detecting wallets&hellip;</div>
			</div>
			<div id="wallet-status" style="display:none"></div>

			<?php if(isset($_SESSION['userData']['user_id'])): ?>
			<?php /* XRPL. Not a wallet the CIP-30 grid can detect, because Xaman
			         is a phone app rather than a browser extension -- so it is
			         offered explicitly rather than "detected".

			         SAY "XRPL", NOT "XRP LEDGER", in anything a user reads here.
			         The hardware-wallet button below is a LEDGER, and a panel
			         offering both "an XRP Ledger wallet" and "a Ledger" reads as
			         two ways to do the same thing. The chain's abbreviation
			         carries no such collision. */ ?>
			<?php /* STEP 2b: XRPL WALLETS. Same tiles as the Cardano grid, on
			         purpose -- the Cardano flow already teaches "pick your
			         wallet by its logo", and a second chain that behaved
			         differently would make the platform feel like two sites.

			         EVERY TILE IS ON SCREEN, DIMMED IF IT IS NOT INSTALLED.
			         Detection decides which are live, not which exist -- see
			         the note over .wallet-panel.is-off for why that changed.
			         Xaman is a phone app and is always live from any browser;
			         Crossmark and GemWallet are extensions; Ledger needs
			         WebHID, which is Chrome/Edge/Opera only. */ ?>
			<?php /* SOLANA. Every wallet here is an injected provider, so this
			         is the Cardano shape rather than the XRPL one: no QR, no
			         websocket, no server credentials, no vendored SDK. The
			         page asks the extension for its pubkey and posts it.

			         ALL THREE TILES SHOW, DIMMED UNTIL DETECTED. Unlike XRPL
			         there is no phone-app equivalent here: a Solana wallet is
			         either injected into this page or not reachable from it
			         at all. A dim tile has to be unclickable for that reason
			         -- "I clicked Solflare and nothing happened" is the bug
			         this grid used to hide the tile to avoid, and
			         pointer-events:none is what prevents it now. */ ?>
			<div id="wallet-solana-list" class="wallet-grid" style="display:none">
				<div class="wallet-panel is-off" id="solflare-btn"
				     onclick="solanaConnect('solflare')" title="Connect with Solflare">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/solflare.png" alt=""
					     onerror="walletMark(this,'SF')">
					<span class="wallet-panel-name">Solflare<small>Browser extension</small></span>
				</div>
				<div class="wallet-panel is-off" id="phantom-btn"
				     onclick="solanaConnect('phantom')" title="Connect with Phantom">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/phantom.png" alt=""
					     onerror="walletMark(this,'PH')">
					<span class="wallet-panel-name">Phantom<small>Browser extension</small></span>
				</div>
				<div class="wallet-panel is-off" id="backpack-btn"
				     onclick="solanaConnect('backpack')" title="Connect with Backpack">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/backpack.png" alt=""
					     onerror="walletMark(this,'BP')">
					<span class="wallet-panel-name">Backpack<small>Browser extension</small></span>
				</div>
				<?php /* THE ANSWER TO THE QUESTION THIS GRID WILL BE ASKED MOST.
				         A large share of this platform's traffic is the phone
				         PWA, and there is no Solana extension on a phone --
				         not in Safari, not in Chrome. The wallet apps each
				         carry their own browser, and the provider IS injected
				         there, so the path exists; it is just not the one
				         somebody is on when they read this. Saying so beats
				         an empty grid. */ ?>
				<p class="wallet-readonly-note">Read-only. Skulliance never asks you to
				sign or send anything, and disconnects as soon as your address is linked.</p>
				<div class="wallet-panel-empty" id="solana-note">
					No wallet detected. On a phone, open
					<strong>skulliance.io/staking</strong> inside the
					<strong>Solflare</strong> or <strong>Phantom</strong> app's own
					browser &mdash; there are no wallet extensions on mobile.
				</div>
			</div>
			<?php /* POLYGON AND ROBINHOOD CHAIN. A GRID, built at runtime
			         from EIP-6963 announcements -- one tile per wallet that
			         actually announced itself, then the rest dimmed.

			         It used to be a single tile, on the reasoning that every
			         EVM wallet injects window.ethereum so there is only ever
			         one provider to talk to. That is exactly the problem
			         EIP-6963 exists to fix: window.ethereum is ONE slot, and
			         with two wallets installed the one a site can reach is
			         whichever won the race. A PERPs holder asked for Phantom
			         and could not get it, because MetaMask had the slot.

			         The tile below is the FALLBACK, for a wallet too old to
			         announce; evmRender() hides it the moment anything
			         announces. Keep it: it is the whole no-EIP-6963 path. */ ?>
			<div id="wallet-polygon-list" class="wallet-grid" style="display:none">
				<div class="wallet-panel is-off" id="evm-btn"
				     onclick="polygonConnect()" title="Connect your EVM wallet">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/metamask.png" alt=""
					     onerror="walletMark(this,'MM')">
					<span class="wallet-panel-name" id="evm-btn-name">MetaMask<small>Browser extension</small></span>
				</div>
				<?php /* SAID BEFORE THEY CLICK, not after. MetaMask's prompt
				         will say this site may "send requests for
				         transactions", and that is true and not declinable
				         -- eth_accounts grants it. Somebody weighing whether
				         to connect their wallet deserves to know what we do
				         with it while they are still deciding. */ ?>
				<?php /* ONE WALLET, BOTH CHAINS, SAID WHERE IT MATTERS. An
				         EVM address is the same string on Polygon and
				         Robinhood Chain, so connecting once covers both and
				         the backend verifies both. Without this a PERPs
				         holder who already linked for Danketsu has no way to
				         know they are done, and connects again -- or worse,
				         waits. */ ?>
				<p class="wallet-readonly-note" id="evm-both-note">One EVM wallet covers
				<b>Polygon</b> and <b>Robinhood Chain</b>. Connect it once and both are
				checked - there is nothing separate to link.</p>
				<p class="wallet-readonly-note">Read-only. Skulliance never asks you to
				sign or send anything, and hands the connection back as soon as your
				address is linked.</p>
				<div class="wallet-panel-empty" id="polygon-note">
					No wallet detected. On a phone, open
					<strong>skulliance.io/staking</strong> inside the
					<strong>MetaMask</strong> or <strong>Phantom</strong> app's own
					browser &mdash; there are no wallet extensions on mobile.
				</div>
			</div>
			<div id="wallet-xrpl-list" class="wallet-grid" style="display:none">
				<div class="wallet-panel" onclick="xamanConnect()" title="Connect with Xaman">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/xaman.png" alt=""
					     onerror="walletMark(this,'XA')">
					<span class="wallet-panel-name">Xaman<small>Scan with your phone</small></span>
				</div>
				<div class="wallet-panel is-off" id="crossmark-btn"
				     onclick="xrplExtConnect('crossmark')" title="Connect with Crossmark">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/crossmark.png" alt=""
					     onerror="walletMark(this,'CM')">
					<span class="wallet-panel-name">Crossmark<small>Browser extension</small></span>
				</div>
				<div class="wallet-panel is-off" id="gemwallet-btn"
				     onclick="xrplExtConnect('gemwallet')" title="Connect with GemWallet">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/gemwallet.png" alt=""
					     onerror="walletMark(this,'GW')">
					<span class="wallet-panel-name">GemWallet<small>Browser extension</small></span>
				</div>
				<?php /* LEDGER. Via xrpl-connect's LedgerAdapter -- one npm package
				         with ZERO dependencies whose tarball is verified against
				         the registry integrity hash, which is what the raw
				         @ledgerhq libraries could never offer (they ship no UMD,
				         so the only browser form came from a transpiling CDN). */ ?>
				<div class="wallet-panel" id="ledger-btn" style="display:none"
				     onclick="ledgerConnect()" title="Connect a Ledger">
					<img class="wallet-panel-icon" loading="lazy" decoding="async" src="icons/ledger.png" alt=""
					     onerror="walletMark(this,'L')">
					<span class="wallet-panel-name">Ledger<small>Hardware wallet</small></span>
				</div>
				<?php /* The one thing a tile grid cannot say by itself. Neither
				         extension connects a hardware wallet -- this file claimed
				         Crossmark did for a while, which is how an evening got
				         spent installing one that could not help. §4g. */ ?>
				<div class="wallet-panel-empty" id="xrpl-note">
					Holding on a hardware wallet? Use <strong>Ledger</strong> &mdash;
					the extensions connect software accounts only.
				</div>
			</div>
			<div class="wallet-xrpl">
				<div id="xaman-panel" hidden>
					<div id="xaman-msg">Creating a sign-in request&hellip;</div>
					<img id="xaman-qr" alt="Scan this with Xaman" hidden>
					<a id="xaman-link" href="#" target="_blank" rel="noopener" hidden>Open Xaman on this device</a>
					<button type="button" class="wallet-xrpl-cancel" onclick="xamanCancel()">Cancel</button>
				</div>
			</div>
			<style>
			.wallet-xrpl{margin:0 12px}
			#xaman-panel{margin-top:10px;text-align:center;font-size:12px}
			#xaman-qr{width:190px;height:190px;margin:8px auto;display:block;background:#fff;border-radius:4px}
			#xaman-link{display:inline-block;margin:4px 0 8px;color:#00c8a0;font-size:12px}
			.wallet-xrpl-cancel{background:none;border:1px solid #1b3346;color:#7a9eb0;
			  border-radius:3px;padding:4px 10px;cursor:pointer;font:inherit;font-size:11px}
			</style>
			<script>
			/* THE BROWSER HOLDS THE WEBSOCKET, not the server.
			   Xaman allows ~60-200 calls a minute. Polling a pending sign-in every
			   couple of seconds is ~30 calls each, so a handful of simultaneous
			   sign-ins would throttle the whole platform -- and launch day is
			   exactly when that happens. refs.websocket_status is addressed by the
			   payload uuid alone and needs no API secret, so this listens directly
			   and the server makes exactly two calls per link. */
			/* XRPL BROWSER EXTENSIONS. Two of them, differing only in how the
			   page asks for an address, so they share everything after that.

			   Each is DETECTED rather than offered blind -- Crossmark sets
			   window.xrpl.isCrossmark, GemWallet sets window.gemWallet -- and
			   detection runs on a short timer rather than once at load,
			   because an extension's content script can land after the page
			   script does and a one-shot check tells somebody who has it
			   installed that they do not. */
			/* Load a vendored UMD bundle once, by script tag, and resolve the
			   global it defines. Served from our own origin: these SDKs run in
			   a page that can reach a wallet, and import() cannot carry
			   Subresource Integrity, so a pinned CDN version protects against a
			   bad release but not a compromised CDN. See vendor/xrpl/README.md. */
			var vendorLoaded = {};
			function loadVendor(src, pick){
				var got = pick();
				if (got) return Promise.resolve(got);
				if (!vendorLoaded[src]) {
					vendorLoaded[src] = new Promise(function(resolve, reject){
						var el = document.createElement('script');
						el.src = src;
						el.onload = function(){
							var v = pick();
							v ? resolve(v) : reject(new Error('Wallet library loaded but exposed nothing.'));
						};
						el.onerror = function(){ reject(new Error('Could not load the wallet library.')); };
						document.head.appendChild(el);
					});
				}
				return vendorLoaded[src];
			}

			var XRPL_EXT = {
				crossmark: {
					el: 'crossmark-btn',
					has: function(){ return typeof window.xrpl !== 'undefined' && !!window.xrpl.isCrossmark; },
					/* Signs the same SignIn pseudo-transaction Xaman uses:
					   signature only, never submitted, no fee. */
					address: function(){
						return loadVendor('vendor/xrpl/crossmark-sdk-0.4.0.umd.js', function(){
							/* The UMD spreads its exports onto window, so the SDK
							   arrives as window.default. Ugly, and the price of a
							   single self-contained file over a 713-file graph. */
							return window.default && window.default.methods ? window.default : null;
						}).then(function(sdk){
							return sdk.methods.signInAndWait();
						}).then(function(r){
							return r && r.response && r.response.data && r.response.data.address;
						});
					}
				},
				gemwallet: {
					el: 'gemwallet-btn',
					/* Set by gemwalletProbe() below, never by the extension. */
					has: function(){ return !!window.gemWallet; },
					address: function(){
						return loadVendor('vendor/xrpl/gemwallet-api-3.8.0.umd.js', function(){
							return window.GemWalletApi || null;
						}).then(function(api){
							return api.getAddress();
						}).then(function(r){
							/* type is "response" or "reject" -- a decline is not
							   an error, it is an answer. */
							if (!r || r.type === 'reject') return null;
							return r.result && r.result.address;
						});
					}
				}
			};
			/* GEMWALLET DOES NOT INJECT ANYTHING, and this cost a bug report.
			   Crossmark sets window.xrpl.isCrossmark the moment its content
			   script runs, so a synchronous check finds it. GemWallet sets
			   NOTHING -- read its own SDK and window.gemWallet is assigned by
			   isInstalled(), inside the page, only after a postMessage
			   handshake with the content script answers. So `typeof
			   window.gemWallet !== 'undefined'` could never be true, and the
			   tile never appeared for anyone who had the extension.

			   The obvious fix -- load the SDK and call isInstalled() -- means
			   63KB on every page view to answer a question most visitors never
			   ask. The handshake itself is four fields, so this does it
			   directly and the SDK still loads only on click.

			   It also repairs the CONNECT path: the SDK refuses every request
			   other than the install check while window.gemWallet is falsy, so
			   setting it here is what lets getAddress() through at all.

			   Protocol read out of vendor/xrpl/gemwallet-api-3.8.0.umd.js.
			   Note `messagedId` in the reply -- that spelling is GemWallet's,
			   not a typo here, and matching on `messageId` silently never
			   resolves. */
			function gemwalletProbe(){
				return new Promise(function(resolve){
					if (window.gemWallet) return resolve(true);
					var id = Date.now() + Math.random(), done = false, timer;
					function finish(ok){
						if (done) return;
						done = true;
						clearTimeout(timer);
						window.removeEventListener('message', onMsg);
						/* The SDK gates every later call on this flag. */
						if (ok) window.gemWallet = true;
						resolve(ok);
					}
					function onMsg(ev){
						if (ev.source !== window || !ev.data) return;
						if (ev.data.source !== 'GEM_WALLET_MSG_RESPONSE') return;
						if (ev.data.messagedId !== id) return;
						finish(!!ev.data.isInstalled);
					}
					window.addEventListener('message', onMsg, false);
					/* No answer means not installed. Silence is the normal
					   negative here -- nothing replies when the extension is
					   absent -- so this must time out rather than hang. */
					timer = setTimeout(function(){ finish(false); }, 1000);
					try {
						window.postMessage({
							source:    'GEM_WALLET_MSG_REQUEST',
							messageId: id,
							app:       'gem-wallet',
							type:      'REQUEST_IS_INSTALLED/V3'
						}, window.location.origin);
					} catch(e) { finish(false); }
				});
			}

			/* Retried, not asked once: a content script can land after this
			   script does, and a single probe at load tells somebody who has
			   GemWallet installed that they do not. */
			(function(){
				var asked = 0;
				(function ask(){
					if (window.gemWallet) return;
					gemwalletProbe().then(function(ok){
						if (!ok && ++asked < 3) setTimeout(ask, 800);
					});
				})();
			})();

			(function(){
				var tries = 0;
				var t = setInterval(function(){
					var found = 0, total = 0;
					for (var k in XRPL_EXT) {
						total++;
						if (walletTile(XRPL_EXT[k].el, XRPL_EXT[k].has(), 'Not installed')) found++;
					}
					/* Xaman is not an extension and is always available -- it
					   is a phone app and the tile is a QR code -- so it stays
					   live and simply sorts with the rest. */
					walletSortInstalled('wallet-xrpl-list');
					/* ~10s. Must outlast the GemWallet probes, which can answer
					   as late as ~5.4s -- a 5s loop would stop before the last
					   one came back and dim a wallet that IS installed. */
					if (found === total || ++tries > 40) clearInterval(t);
				}, 250);
			})();

			/* ---------------- SOLANA ----------------------------------------
			   Injected providers only, so there is no library to vendor and
			   nothing to load: the wallet puts an object on the page and the
			   page asks it for a pubkey. Closer to the Cardano path than to
			   anything in the XRPL block above.

			   EACH WALLET IS MATCHED ON ITS OWN NAMESPACE, not on
			   window.solana. Several wallets claim window.solana and the last
			   one to load wins, so clicking "Solflare" with Phantom also
			   installed could connect Phantom and link the wrong address
			   without ever saying so. window.phantom.solana and
			   window.solflare are each set only by their own extension.
			   window.solana is read ONLY as a fallback and only when it
			   identifies itself as the wallet that was clicked. */
			var SOLANA_EXT = {
				solflare: {
					el: 'solflare-btn',
					get: function(){
						if (window.solflare && window.solflare.isSolflare) return window.solflare;
						if (window.solana && window.solana.isSolflare) return window.solana;
						return null;
					}
				},
				phantom: {
					el: 'phantom-btn',
					get: function(){
						if (window.phantom && window.phantom.solana && window.phantom.solana.isPhantom)
							return window.phantom.solana;
						if (window.solana && window.solana.isPhantom) return window.solana;
						return null;
					}
				},
				backpack: {
					el: 'backpack-btn',
					get: function(){
						if (window.backpack && window.backpack.isBackpack) return window.backpack;
						if (window.solana && window.solana.isBackpack) return window.solana;
						return null;
					}
				}
			};

			/* Polled, not asked once, for the same reason the XRPL probe is:
			   an extension's injection script can land after this one does,
			   and a single check at load tells somebody who HAS the wallet
			   that they do not. The note tile hides itself as soon as any
			   wallet turns up. */
			(function(){
				var tries = 0;
				var t = setInterval(function(){
					/* EVERY TILE EVERY PASS, not "reveal once and stop". The
					   tiles are all on screen from the start now, so this
					   decides which are LIVE -- and an extension that injects
					   late has to be able to turn its own tile on. */
					var found = 0;
					for (var k in SOLANA_EXT)
						if (walletTile(SOLANA_EXT[k].el, !!SOLANA_EXT[k].get(), 'Not installed'))
							found++;
					walletSortInstalled('wallet-solana-list');
					var note = document.getElementById('solana-note');
					if (note) note.style.display = found ? 'none' : '';
					if (found === 3 || ++tries > 40) clearInterval(t);
				}, 250);
			})();

			/* STATUS IS DRIVEN FROM HERE, NOT FROM wallet.js.
			   wallet.js is loaded as type="module", so showWalletConnecting()
			   and showWalletResult() are module-scoped and simply do not
			   exist in this inline script -- a `typeof x === 'function'`
			   guard around them is always false, which would have made the
			   whole Solana flow a click that does nothing visible. The XRPL
			   block above sidesteps the same wall with xamanSay(); this does
			   it by writing #wallet-status with the classes wallet.js uses,
			   so the two paths look identical without sharing scope. */
			function solEsc(t){
				var d = document.createElement('div');
				d.textContent = (t === undefined || t === null) ? '' : String(t);
				return d.innerHTML;
			}
			function solStatus(html){
				if (typeof window.walletHideSteps === 'function') window.walletHideSteps();
				var rf = document.querySelector('.wallet-modal-refresh');
				if (rf) rf.style.display = 'none';
				var st = document.getElementById('wallet-status');
				if (!st) return;
				st.innerHTML = html;
				st.style.display = 'flex';
			}
			function solSay(msg){
				solStatus('<div class="wallet-spinner"></div>'
				        + '<p class="wallet-status-text">' + solEsc(msg) + '</p>');
			}
			function solResult(ok, msg){
				solStatus('<span class="wallet-result-icon ' + (ok ? 'success' : 'error') + '">'
				        + (ok ? '&#10003;' : '&#10007;') + '</span>'
				        + '<p class="wallet-status-text">' + solEsc(msg) + '</p>'
				        + (ok ? '' : '<button class="wallet-refresh-btn wallet-result-action"'
				               + ' onclick="walletStep(\'solana\')">Try Again</button>'));
			}

			/* ---------------- POLYGON (EVM) ----------------------------
			   ONE PROVIDER, NOT A LIST. Every EVM browser wallet injects
			   window.ethereum and the user's default is whichever answers,
			   so unlike Solana there is nothing to match on a namespace --
			   and nothing to get wrong by matching. The tile names whatever
			   actually turned up rather than always saying MetaMask.

			   THE SELECTED NETWORK DOES NOT MATTER for reading ownership.
			   eth_requestAccounts returns the same address whatever chain
			   the wallet is on -- an EVM address is identical across all of
			   them -- and this platform reads Danketsu ownership from its
			   OWN Polygon node, server-side. The switch below is therefore
			   reassurance, not a requirement: somebody who connects while
			   on Ethereum, sees no mention of Polygon and stakes nothing
			   will blame the network. Which is exactly why a DECLINED
			   switch must still link the wallet. */
			/* THE WALLETS WE NAME WHEN THEY ARE NOT THERE, by EIP-6963
			   rdns. A wallet that announces itself is rendered from what IT
			   sent -- its own name and its own icon -- so this list is only
			   what fills the dimmed slots, and adding one here never
			   affects a holder who actually has it installed. */
			var EVM_KNOWN = [
				['io.metamask',        'MetaMask'],
				['app.phantom',        'Phantom'],
				['io.rabby',           'Rabby'],
				['com.coinbase.wallet','Coinbase Wallet'],
				['com.trustwallet.app','Trust Wallet'],
				['com.brave.wallet',   'Brave Wallet']
			];
			/* The legacy flags, for a wallet too old to announce. Phantom is
			   deliberately FIRST: it sets isMetaMask on its EVM provider for
			   compatibility with sites that sniff for the fox, so a check
			   that reached isMetaMask first would call it MetaMask. */
			var EVM_WALLETS = [
				['isPhantom',        'Phantom'],
				['isRabby',          'Rabby'],
				['isCoinbaseWallet', 'Coinbase Wallet'],
				['isBraveWallet',    'Brave Wallet'],
				['isTrust',          'Trust Wallet'],
				['isMetaMask',       'MetaMask']
			];
			/*
			 * WHAT ANNOUNCED ITSELF, keyed by rdns.
			 *
			 * EIP-6963 exists because window.ethereum is ONE slot and every
			 * extension writes to it: with two installed, whichever won the
			 * race is the one a site can reach, and the holder has no say.
			 * That is what a PERPs holder hit asking for Phantom -- Phantom
			 * was installed, MetaMask had the slot, and the old code here
			 * then PREFERRED MetaMask out of .providers because the tile
			 * showed a fox. Discovery makes every installed wallet
			 * reachable, and the holder picks.
			 */
			var EVM_FOUND = {};
			/*
			 * LISTEN FIRST, THEN ASK, AND KEEP LISTENING. A wallet announces
			 * on its own at load and again on request, and an extension can
			 * inject after this script runs -- so the listener is attached
			 * before the request goes out and is never removed.
			 */
			function evmDiscover(){
				if (!window.addEventListener || typeof CustomEvent !== 'function') return;
				window.addEventListener('eip6963:announceProvider', function(ev){
					var d = ev && ev.detail;
					if (!d || !d.info || !d.provider) return;
					var rdns = String(d.info.rdns || d.info.uuid || '');
					/* `EVM_FOUND[rdns]` is a FAST PATH, not a guard: the
					   record is KEYED by rdns, so a wallet announcing twice
					   overwrites its own entry and the grid is identical
					   either way -- mutation confirmed it. It stays because
					   it says that a repeat announcement is expected, and
					   because it skips a rebuild of the whole grid. */
					if (rdns === '' || EVM_FOUND[rdns]) return;
					EVM_FOUND[rdns] = {
						name:     String(d.info.name || 'Wallet'),
						/* The spec REQUIRES a data URI here. Anything else is
						   not rendered -- an announced icon is third-party
						   content and a remote src would phone home from
						   inside the wallet modal. */
						icon:     evmSafeIcon(d.info.icon),
						provider: d.provider
					};
					evmRender();
				});
				try { window.dispatchEvent(new CustomEvent('eip6963:requestProvider')); } catch (e) {}
			}
			/* Named rather than inlined so the harness can run the real
			   discovery against a stub window -- "the listener is attached
			   before the request goes out" is a question about ORDER, and
			   nothing in the source says it. */
			evmDiscover();
			/*
			 * AN ANNOUNCED ICON IS ONLY EVER A data: URI.
			 *
			 * EIP-6963 requires one, and the reason to enforce it rather
			 * than trust it is that this string comes from an extension:
			 * anything remote here would be a third-party URL fetched from
			 * inside the wallet modal, which is a beacon that fires for
			 * every holder who opens Connect Wallet.
			 *
			 * indexOf, not a regex, and that is not style. harness-strip's
			 * comment stripper reads the `//` inside /^data:image\//i as the
			 * start of a line comment and truncates the function, so the
			 * harness ran against source that would not parse.
			 */
			function evmSafeIcon(ic){
				ic = String(ic || '');
				return ic.toLowerCase().indexOf('data:image' + '/') === 0 ? ic : '';
			}
			function evmDiscovered(){
				for (var k in EVM_FOUND) if (EVM_FOUND.hasOwnProperty(k)) return true;
				return false;
			}
			function evmProvider(){
				/* A named wallet wins. Only with nothing announced does this
				   fall back to the single shared slot. */
				for (var k in EVM_FOUND) if (EVM_FOUND.hasOwnProperty(k)) return EVM_FOUND[k].provider;
				var p = window.ethereum;
				if (!p) return null;
				if (p.providers && p.providers.length) {
					for (var i = 0; i < p.providers.length; i++)
						if (p.providers[i] && p.providers[i].isMetaMask) return p.providers[i];
					return p.providers[0];
				}
				return p;
			}
			function evmName(p){
				if (!p) return 'MetaMask';
				for (var i = 0; i < EVM_WALLETS.length; i++)
					if (p[EVM_WALLETS[i][0]]) return EVM_WALLETS[i][1];
				return 'Your wallet';
			}
			/* Two letters for a wallet whose icon did not render. */
			function evmInitials(n){
				n = String(n || '?').trim();
				var parts = n.split(/\s+/);
				return (parts.length > 1 ? parts[0].charAt(0) + parts[1].charAt(0)
				                         : n.slice(0, 2)).toUpperCase();
			}
			/*
			 * `via` IS THE WALLET, LOWER CASED AND FIRST WORD ONLY --
			 * "Coinbase Wallet" is recorded as `coinbase`. The endpoint
			 * whitelists it anyway and writes `evm` for anything it does not
			 * know, so an unexpected name here is a less specific record,
			 * never a bad one.
			 */
			function evmVia(name){
				return String(name || '').toLowerCase().split(/\s+/)[0] || 'evm';
			}
			function evmTile(key, rec, installed){
				var tile = document.createElement('div');
				tile.className = 'wallet-panel evm-disc' + (installed ? '' : ' is-off');
				tile.setAttribute('title', installed ? 'Connect ' + rec.name : rec.name + ' is not installed');
				if (!installed) tile.setAttribute('aria-disabled', 'true');
				if (rec.icon) {
					var img = document.createElement('img');
					img.className = 'wallet-panel-icon';
					img.loading = 'lazy'; img.decoding = 'async';
					img.alt = ''; img.src = rec.icon;
					img.onerror = function(){ walletMark(img, evmInitials(rec.name)); };
					tile.appendChild(img);
				} else {
					var mark = document.createElement('span');
					mark.className = 'wallet-panel-icon wallet-panel-mark';
					mark.textContent = evmInitials(rec.name);
					tile.appendChild(mark);
				}
				/* BUILT AS NODES, NOT MARKUP. The name comes from the
				   extension, so it is third-party text and never goes
				   through innerHTML. */
				var nm = document.createElement('span');
				nm.className = 'wallet-panel-name';
				nm.appendChild(document.createTextNode(rec.name));
				var sm = document.createElement('small');
				sm.textContent = installed ? 'Browser extension' : 'Not installed';
				nm.appendChild(sm);
				tile.appendChild(nm);
				if (installed) tile.onclick = function(){ polygonConnect(key); };
				return tile;
			}
			/*
			 * INSTALLED FIRST, THEN THE REST, DIMMED. The same rule the
			 * Cardano grid follows: showing only what is detected leaves
			 * somebody who has none of them staring at an empty box with no
			 * idea what would fix it.
			 */
			function evmRender(){
				var box = document.getElementById('wallet-polygon-list');
				if (!box) return;
				var legacy = document.getElementById('evm-btn');
				var note   = document.getElementById('polygon-note');
				var anchor = document.getElementById('evm-both-note');
				var old = box.querySelectorAll('.evm-disc');
				for (var i = 0; i < old.length; i++) old[i].parentNode.removeChild(old[i]);

				if (!evmDiscovered()) {
					/* NOTHING ANNOUNCED: the old single tile, named for
					   whatever holds window.ethereum. A wallet that predates
					   EIP-6963 still connects exactly as it did. */
					var p = evmProvider();
					walletTile('evm-btn', !!p, 'Not installed');
					var nm = document.getElementById('evm-btn-name');
					if (nm) nm.innerHTML = p
						? solEsc(evmName(p)) + '<small>Browser extension</small>'
						: 'MetaMask<small>Rabby, Phantom, any EVM wallet</small>';
					if (note) note.style.display = p ? 'none' : '';
					return;
				}

				if (legacy) legacy.style.display = 'none';
				if (note)   note.style.display   = 'none';
				var seen = {}, tiles = [], k, i2;
				for (k in EVM_FOUND) if (EVM_FOUND.hasOwnProperty(k)) {
					seen[k] = 1;
					tiles.push(evmTile(k, EVM_FOUND[k], true));
				}
				for (i2 = 0; i2 < EVM_KNOWN.length; i2++) {
					if (seen[EVM_KNOWN[i2][0]]) continue;
					tiles.push(evmTile(EVM_KNOWN[i2][0], {name: EVM_KNOWN[i2][1], icon: ''}, false));
				}
				for (i2 = 0; i2 < tiles.length; i2++) box.insertBefore(tiles[i2], anchor || null);
			}
			/*
			 * HAND THE PERMISSION BACK THE MOMENT WE ARE DONE WITH IT.
			 *
			 * MetaMask's connect prompt says the site may "send requests for
			 * transactions", and that is accurate and NOT something a site
			 * can decline: per MetaMask's own docs, granting eth_accounts
			 * also grants eth_sendTransaction, personal_sign and
			 * eth_signTypedData_v4. There is no read-only connect. The
			 * permission is the connection.
			 *
			 * What a site CAN do is not keep it. This platform needs the
			 * address exactly once -- ownership is then read from our own
			 * node, server-side, forever after -- so the standing connection
			 * buys us nothing and costs the holder a dapp with transaction
			 * rights sitting in their wallet indefinitely.
			 *
			 * wallet_revokePermissions (MIP-2) gives it back, which also
			 * removes Skulliance from their Connected Sites list. Their
			 * wallet stays linked here; that link lives in our database and
			 * never needed the wallet again.
			 *
			 * BEST EFFORT, ALWAYS. Older builds do not implement it and
			 * MetaMask Mobile has shipped versions where it silently does
			 * nothing. A failure here must never surface -- the link has
			 * already succeeded and there is nothing for the holder to do
			 * about it.
			 */
			function evmRevoke(provider){
				try {
					Promise.resolve(provider.request({
						method: 'wallet_revokePermissions',
						params: [{eth_accounts: {}}]
					})).catch(function(){});
				} catch (e) {}
			}

			function polyResult(ok, msg){
				solStatus('<span class="wallet-result-icon ' + (ok ? 'success' : 'error') + '">'
				        + (ok ? '&#10003;' : '&#10007;') + '</span>'
				        + '<p class="wallet-status-text">' + solEsc(msg) + '</p>'
				        + (ok ? '' : '<button class="wallet-refresh-btn wallet-result-action"'
				               + ' onclick="walletStep(\'polygon\')">Try Again</button>'));
			}

			/* Polled for the same reason the Solana probe is: an extension's
			   injection can land after this script does. An announcement
			   re-renders on its own, so this is the floor rather than the
			   mechanism -- it is what paints the dimmed grid for somebody
			   with no EVM wallet at all, and what catches a wallet that
			   never announces. */
			(function(){
				var tries = 0;
				var t = setInterval(function(){
					evmRender();
					if (evmDiscovered() || window.ethereum || ++tries > 40) clearInterval(t);
				}, 250);
			})();

			/*
			 * THE WALLET THE HOLDER PRESSED, not whichever one holds the
			 * shared slot. `key` is an rdns from the discovery grid; with
			 * no key (the legacy single tile) it falls back to whatever
			 * answered, exactly as before.
			 */
			function polygonConnect(key){
				var rec = (key && EVM_FOUND[key]) ? EVM_FOUND[key] : null;
				var provider = rec ? rec.provider : evmProvider();
				if (!provider) { polyResult(false, 'No Ethereum wallet is available on this page.'); return; }
				var label = rec ? rec.name : evmName(provider);
				solSay('Waiting for ' + label + '\u2026 approve the connection in your wallet.');

				Promise.resolve(provider.request({method: 'eth_requestAccounts'}))
					.then(function(accts){
						if (!accts || !accts.length) throw new Error('The wallet did not return an address.');
						var addr = String(accts[0]);
						/* ASK for Polygon, do not require it. 0x89 is 137.
						   4902 means the chain is not in their wallet yet;
						   offering to add it is a second prompt for something
						   that changes nothing here, so it is not offered.
						   Any refusal at all falls through to the link. */
						return Promise.resolve(provider.request({
								method: 'wallet_switchEthereumChain',
								params: [{chainId: '0x89'}]
							}))
							.catch(function(){ return null; })
							.then(function(){ return addr; });
					})
					.then(function(addr){
						solSay('Linking\u2026 reading what you hold.');
						var fd = new FormData();
						fd.append('address', addr);
						fd.append('via', evmVia(label));
						return fetch('ajax/polygon-link.php',
							{method:'POST', body:fd, credentials:'same-origin'});
					})
					.then(function(r){ return r.text(); })
					.then(function(t){
						var res; try { res = JSON.parse(t); } catch(e){ throw new Error(t.slice(0,120)); }
						if (!res.ok) {
							/* Keep the connection on failure -- Try Again has to
							   work without a second approval. */
							polyResult(false, res.message || 'Could not link.');
							return;
						}
						evmRevoke(provider);
						polyResult(true, res.message || 'Wallet linked.');
						setTimeout(function(){ location.reload(); }, 1600);
					})
					.catch(function(e){
						/* Closing the popup is an ANSWER, not a fault. EIP-1193
						   says 4001 for a user rejection; put them back on the
						   grid rather than showing an error with a Try Again. */
						var m = (e && e.message) ? e.message : 'Could not connect.';
						if ((e && e.code === 4001) || /reject|cancel|denied|closed|user/i.test(m)) {
							if (typeof walletStep === 'function') walletStep('polygon');
							return;
						}
						polyResult(false, m);
					});
			}

			function solanaConnect(which){
				var def = SOLANA_EXT[which];
				var provider = def && def.get();
				if (!provider) {
					solResult(false, 'That wallet is not available on this page.');
					return;
				}
				solSay('Waiting for ' + which.charAt(0).toUpperCase() + which.slice(1)
				     + '\u2026 approve the connection in your wallet.');

				/* connect() resolves differently across wallets -- some return
				   {publicKey}, some resolve empty and set it on the provider --
				   so take whichever is actually populated rather than guessing
				   one and failing silently. */
				Promise.resolve(provider.connect())
					.then(function(res){
						var pk = (res && res.publicKey) || provider.publicKey;
						if (!pk) throw new Error('The wallet did not return an address.');
						/* A PublicKey object, not a string. toBase58() is the
						   documented accessor; String() happens to work on every
						   current wallet and is the fallback, not the plan. */
						return (typeof pk.toBase58 === 'function') ? pk.toBase58() : String(pk);
					})
					.then(function(addr){
						solSay('Linking\u2026 reading what you hold.');
						var fd = new FormData();
						fd.append('address', addr);
						fd.append('via', which);
						return fetch('ajax/solana-link.php',
							{method:'POST', body:fd, credentials:'same-origin'});
					})
					.then(function(r){ return r.text(); })
					.then(function(t){
						var res; try { res = JSON.parse(t); } catch(e){ throw new Error(t.slice(0,120)); }
						if (!res.ok) { solResult(false, res.message || 'Could not link.'); return; }
						/* Same reasoning as evmRevoke(): the address was all we
						   needed and ownership is read server-side from here on,
						   so the session goes back. Best effort -- the link has
						   already succeeded. */
						try { if (provider.disconnect) Promise.resolve(provider.disconnect()).catch(function(){}); } catch (e) {}
						solResult(true, res.message || 'Wallet linked.');
						setTimeout(function(){ location.reload(); }, 1600);
					})
					.catch(function(e){
						/* A user closing the popup is an ANSWER, not a fault, and
						   must not be dressed up as an error with a Try Again
						   button. Wallets report it as code 4001 or a message
						   with "reject"/"cancel" in it; either way, put them back
						   on the grid they came from. */
						var m = (e && e.message) ? e.message : 'Could not connect.';
						if ((e && e.code === 4001) || /reject|cancel|denied|closed|user/i.test(m)) {
							if (typeof walletStep === 'function') walletStep('solana');
							return;
						}
						solResult(false, m);
					});
			}

			/* A DIRECT-LEDGER PATH WAS BUILT AND THEN REMOVED. The browser can
			   talk to a Ledger over WebHID with no wallet provider in the way,
			   which answers a real complaint: Crossmark and GemWallet both make
			   you create a software wallet before they will touch a hardware
			   one.

			   It was pulled because the libraries could not be VERIFIED. They
			   ship no UMD build, so the only browser-ready form came from
			   esm.sh, which transpiles and rewrites rather than serving npm's
			   files -- meaning the vendored copy could never be checked against
			   npm's published hashes the way vendor/xrpl/ is. Asking anybody to
			   plug a hardware wallet into unverified third-party code is not a
			   liability worth carrying for convenience.

			   Recoverable: multichain.md §4g records what a verified vendoring
			   needs. Until then hardware holders add their Ledger inside
			   Crossmark or GemWallet, whose SDKs ARE verified against npm.
			   Removed 2026-09-28; the implementation is in git history. */

			/* WEBHID IS CHROME, EDGE AND OPERA ONLY -- not Firefox, not Safari.
			   Feature-detected, so the button does not appear where it cannot
			   work. */
			if (navigator.hid) {
				var lb = document.getElementById('ledger-btn');
				if (lb) lb.style.display = '';
			}

			function ledgerConnect(){
				xamanCancel();
				var p = document.getElementById('xaman-panel');
				var qr = document.getElementById('xaman-qr'), lk = document.getElementById('xaman-link');
				p.hidden = false; qr.hidden = true; lk.hidden = true;
				xamanSay('Unlock your Ledger and open the XRP app\u2026');

				/* NAME COLLISION, AND IT WOULD BE A NASTY ONE. xrpl-connect's UMD
				   wrapper reads window.xrpl expecting the xrpl.js LIBRARY, while
				   Crossmark injects window.xrpl as its own marker object. Loading
				   the bundle with Crossmark installed would hand it Crossmark's
				   marker and call it a library. Stash it, load, put it back. */
				var stashed = window.xrpl, hadStash = ('xrpl' in window);
				try { delete window.xrpl; } catch(e) { window.xrpl = undefined; }

				var restore = function(){
					if (hadStash) window.xrpl = stashed; else { try { delete window.xrpl; } catch(e){} }
				};

				loadVendor('vendor/xrpl/xrpl-connect-0.8.2.umd.js', function(){
					return (window.XRPLConnect && window.XRPLConnect.LedgerAdapter)
					     ? window.XRPLConnect : null;
				}).then(function(XC){
					restore();
					var adapter = new XC.LedgerAdapter();
					return adapter.connect().then(function(){
						/* Adapters expose the account differently across versions;
						   take whichever of these is actually populated rather
						   than guessing one and failing silently. */
						return adapter.address || adapter.account
						     || (adapter.getAddress && adapter.getAddress());
					});
				}).then(function(addr){
					if (addr && typeof addr === 'object') addr = addr.address || addr.account;
					if (!addr) throw new Error('The Ledger did not return an address.');
					xamanSay('Linking\u2026');
					var fd = new FormData();
					fd.append('address', addr); fd.append('via', 'ledger');
					return fetch('ajax/xrpl-link.php',
						{method:'POST', body:fd, credentials:'same-origin'});
				}).then(function(r){ return r.text(); })
				.then(function(t){
					var res; try { res = JSON.parse(t); } catch(e){ throw new Error(t.slice(0,120)); }
					if (!res.ok) { xamanSay(res.message || 'Could not link.'); return; }
					xamanSay(res.message || 'Wallet linked.');
					setTimeout(function(){ location.reload(); }, 1400);
				}).catch(function(e){
					restore();
					var m = (e && e.message) ? e.message : '';
					xamanSay(/denied|cancel|no device|not selected/i.test(m)
						? 'No device was selected.'
						: (m || 'Could not talk to the Ledger.'));
				});
			}

			function xrplExtConnect(which){
				var ext = XRPL_EXT[which]; if (!ext) return;
				var p = document.getElementById('xaman-panel');
				var qr = document.getElementById('xaman-qr'), lk = document.getElementById('xaman-link');
				xamanCancel(); p.hidden = false; qr.hidden = true; lk.hidden = true;
				xamanSay('Approve the sign-in in your wallet\u2026');
				/* Loaded on click, off a pinned CDN. No build step in this
				   codebase, and importing on click keeps ~60KB per SDK off
				   every page view for the many people who use neither. */
				ext.address().then(function(addr){
					if (!addr) throw new Error('Sign-in was not completed.');
					xamanSay('Linking\u2026');
					var fd = new FormData();
					fd.append('address', addr); fd.append('via', which);
					return fetch('ajax/xrpl-link.php',
						{method:'POST', body:fd, credentials:'same-origin'});
				}).then(function(r){ return r.text(); })
				.then(function(t){
					var res; try { res = JSON.parse(t); } catch(e){ throw new Error(t.slice(0,120)); }
					if (!res.ok) { xamanSay(res.message || 'Could not link.'); return; }
					xamanSay(res.message || 'Wallet linked.');
					setTimeout(function(){ location.reload(); }, 1400);
				}).catch(function(e){
					xamanSay((e && e.message) ? e.message : 'Sign-in was not completed.');
				});
			}

			var xamanSock = null, xamanUuid = null, xamanPoll = null;
			function xamanSay(t){ var e=document.getElementById('xaman-msg'); if(e) e.textContent=t; }
			function xamanCancel(){
				if(xamanSock){ try{ xamanSock.close(); }catch(e){} xamanSock=null; }
				if(xamanPoll){ clearInterval(xamanPoll); xamanPoll=null; }
				xamanUuid=null;
				var p=document.getElementById('xaman-panel'); if(p) p.hidden=true;
			}
			function xamanConnect(){
				var p=document.getElementById('xaman-panel');
				var qr=document.getElementById('xaman-qr'), lk=document.getElementById('xaman-link');
				xamanCancel(); p.hidden=false; qr.hidden=true; lk.hidden=true;
				xamanSay('Creating a sign-in request\u2026');
				var fd=new FormData(); fd.append('do','start');
				fetch('ajax/xaman-start.php',{method:'POST',body:fd,credentials:'same-origin'})
					.then(function(r){ return r.text(); })
					.then(function(t){
						var res; try{ res=JSON.parse(t); }catch(e){ throw new Error(t.slice(0,120)); }
						if(!res.ok) throw new Error(res.message||'Could not start.');
						xamanUuid=res.uuid;
						if(res.qr){ qr.src=res.qr; qr.hidden=false; }
						if(res.link){ lk.href=res.link; lk.hidden=false; }
						xamanSay('Scan with Xaman, or open it on this device.');
						xamanListen(res.websocket);
					})
					.catch(function(e){ xamanSay(e.message||'Could not reach Xaman.'); });
			}
			function xamanListen(url){
				/* A slow 5s poll runs alongside as a fallback -- some networks block
				   wss entirely, and at that rate even the fallback is cheap. */
				xamanPoll = setInterval(function(){ xamanFinish(true); }, 5000);
				if(!url || typeof WebSocket==='undefined') return;
				try{ xamanSock = new WebSocket(url); }catch(e){ return; }
				xamanSock.onmessage = function(ev){
					var m; try{ m=JSON.parse(ev.data); }catch(e){ return; }
					/* Keepalives carry expires_in_seconds. Expiry here is a SCAN
					   deadline, not a resolution deadline -- somebody who already
					   opened the prompt can still finish -- so this offers a fresh
					   code rather than declaring failure. */
					if(m.expired){ xamanSay('That code expired. Tap Connect again for a new one.'); return; }
					if(typeof m.signed !== 'undefined' || m.payload_uuidv4) xamanFinish(false);
				};
			}
			function xamanFinish(quiet){
				if(!xamanUuid) return;
				if(!quiet) xamanSay('Confirming\u2026');
				var fd=new FormData(); fd.append('uuid',xamanUuid);
				fetch('ajax/xaman-done.php',{method:'POST',body:fd,credentials:'same-origin'})
					.then(function(r){ return r.text(); })
					.then(function(t){
						var res; try{ res=JSON.parse(t); }catch(e){ return; }
						if(res.retry) return;               // still pending; the poll or socket retries
						if(!res.ok){ xamanSay(res.message||'Sign-in failed.'); xamanCancel(); return; }
						xamanSay(res.message||'Wallet linked.');
						xamanCancel();
						setTimeout(function(){ location.reload(); }, 1200);
					})
					.catch(function(){ /* a dropped confirm is covered by the next tick */ });
			}
			</script>
			<?php endif; ?>

			<?php /* THE STEP MACHINE, defined for everybody -- wallet.js calls it
			         on every connect, success and failure, and a logged-out page
			         has no XRPL block to define it in. When there is no chain
			         step it collapses to "show the Cardano grid", which is
			         exactly what that page did before any of this existed. */ ?>
			<script>
			var WALLET_MULTICHAIN = <?php echo $wallet_multichain ? 'true' : 'false'; ?>;
			/* robinhood SHARES polygon's container on purpose: one EVM
			   wallet, one address, one button to press. Two containers would
			   mean two copies of the detection that fills #evm-btn, and they
			   would drift. */
			var WALLET_STEPS = {chain:'wallet-chain', cardano:'wallet-grid', xrpl:'wallet-xrpl-list',
			                    solana:'wallet-solana-list', polygon:'wallet-polygon-list',
			                    robinhood:'wallet-polygon-list'};
			var walletStepCur = WALLET_MULTICHAIN ? 'chain' : 'cardano';

			/* SAFETY NET, NOT THE EXPECTED STATE. All six logos are on the
			   server (verified 200) -- but they live there and not in the
			   repo, because images ship by FTP. So a fresh deploy to a host
			   that has not had them uploaded, or one bad path, would
			   otherwise put four broken-image glyphs where the wallet logos
			   go. A missing one becomes a lettermark in the same 52px square
			   instead, and the real file takes over with no code change. */
			function walletMark(img, txt){
				if (!img || !img.parentNode) return;
				var s = document.createElement('span');
				s.className = 'wallet-panel-icon wallet-panel-mark';
				s.textContent = txt;
				img.parentNode.replaceChild(s, img);
			}

			window.walletStep = function(step){
				/* The first-run banner has done its job the moment they pick a
				   chain -- past that it is a paragraph sitting above the
				   wallet they are trying to click. */
				var fr0 = document.getElementById('wallet-firstrun');
				if (fr0 && step !== 'chain') fr0.style.display = 'none';
				if (!WALLET_MULTICHAIN) step = 'cardano';
				if (!WALLET_STEPS[step]) step = 'chain';
				walletStepCur = step;
				/*
				 * COMPARED BY CONTAINER, NOT BY KEY, because two keys share
				 * one container: polygon and robinhood are the same EVM list.
				 * Keyed, this loop showed the container on the matching key
				 * and then HID it again on the other one -- whichever came
				 * later in the object won, so the Polygon step rendered
				 * empty while Robinhood worked. Reported as "I don't see
				 * MetaMask in Polygon anymore".
				 */
				var wantEl = WALLET_STEPS[step];
				for (var k in WALLET_STEPS) {
					var el = document.getElementById(WALLET_STEPS[k]);
					if (el) el.style.display = (WALLET_STEPS[k] === wantEl) ? '' : 'none';
				}
				var back = document.getElementById('wallet-back');
				if (back) back.style.display = (WALLET_MULTICHAIN && step !== 'chain') ? '' : 'none';
				var ttl = document.getElementById('wallet-modal-title');
				if (ttl) ttl.textContent = step === 'cardano'   ? 'Cardano Wallets'
				                         : step === 'xrpl'      ? 'XRPL Wallets'
				                         : step === 'solana'    ? 'Solana Wallets'
				                         : step === 'polygon'   ? 'Polygon Wallets'
				                         : step === 'robinhood' ? 'Robinhood Chain Wallets'
				                         :                        'Connect Wallet';
				/* THE SAME PANEL SAYS WHICH DOOR THEY CAME THROUGH. Reaching
				   "Robinhood Chain Wallets" and reading only the word Polygon
				   reads as the wrong screen, even though it is the right one. */
				var evmNote = document.getElementById('evm-both-note');
				if (evmNote) evmNote.style.display =
					(step === 'polygon' || step === 'robinhood') ? '' : 'none';
				var st = document.getElementById('wallet-status');
				if (st) { st.style.display = 'none'; st.innerHTML = ''; }
				var rf = document.querySelector('.wallet-modal-refresh');
				if (rf) rf.style.display = '';
				/* Leaving the XRPL step must tear down a live sign-in. Otherwise
				   a websocket stays open and a scan completed minutes later
				   reloads the page out from under whatever the user is doing. */
				if (step !== 'xrpl' && typeof xamanCancel === 'function') xamanCancel();
			};

			/*
			 * ONE TILE'S STATE, and the installed ones float to the front.
			 *
			 * Sorting matters as much as dimming: a chain with five
			 * supported wallets and one installed should not make somebody
			 * hunt for the only tile they can press. appendChild MOVES an
			 * existing node, so re-appending the installed ones in order is
			 * the whole sort.
			 */
			window.walletTile = function(id, installed, offText){
				var el = document.getElementById(id);
				if (!el) return false;
				el.style.display = '';                     /* always shown now */
				el.classList.toggle('is-off', !installed);
				el.setAttribute('aria-disabled', installed ? 'false' : 'true');
				var sm = el.querySelector('.wallet-panel-name small');
				if (sm && !installed && offText) sm.textContent = offText;
				return !!installed;
			};
			window.walletSortInstalled = function(containerId){
				var box = document.getElementById(containerId);
				if (!box) return;
				var tiles = [].slice.call(box.querySelectorAll('.wallet-panel'));
				/* Walked BACKWARDS. Each insertBefore puts a tile at the front,
				   so visiting them in reverse leaves the installed ones in
				   their original relative order rather than flipped. */
				tiles.filter(function(t){ return !t.classList.contains('is-off'); })
				     .reverse()
				     .forEach(function(t){ box.insertBefore(t, box.firstChild); });
			};

			/* Used by wallet.js while a connect is in flight: every step hidden,
			   status panel owns the modal. */
			window.walletHideSteps = function(){
				for (var k in WALLET_STEPS) {
					var el = document.getElementById(WALLET_STEPS[k]);
					if (el) el.style.display = 'none';
				}
				var back = document.getElementById('wallet-back');
				if (back) back.style.display = 'none';
			};
			</script>
			<style>
			.wallet-modal-back{background:none;border:none;color:#5a7888;font-size:1.1rem;
			  cursor:pointer;line-height:1;padding:0 8px 0 0;transition:color .2s}
			.wallet-modal-back:hover{color:#00c8a0}
			#wallet-firstrun{padding:13px 16px 0;text-align:left}
			#wallet-firstrun p{margin:0 0 11px;font-size:.84rem;line-height:1.55;color:#9bb3c2;
			  text-align:left;max-width:none}
			#wallet-firstrun b{color:#c8d8e2;font-weight:600}
			.wallet-firstrun-later{display:block;width:100%;margin:0;background:#0a1929;
			  border:1px solid #1b3346;border-radius:4px;color:#7a9eb0;font-size:.76rem;
			  letter-spacing:.08em;text-transform:uppercase;padding:10px 12px;cursor:pointer}
			.wallet-firstrun-later:hover{border-color:#00c8a0;color:#00c8a0}
			/*
 * THE TRAIT-CATEGORY MARK beside a drop count. One letter (two for
 * headgear) saying what that game pays TODAY, because the categories
 * rotate daily and this badge is what people check.
 *
 * Monospace and letter-spaced so H, T and W occupy a predictable width --
 * in a column of badges a proportional letter makes the numbers beside
 * them jitter. currentColor, so it dims with a spent badge instead of
 * staying bright beside a greyed number.
 */
.dhcf-cat{display:inline-block;margin-right:4px;font:700 9px/1 ui-monospace,
  SFMono-Regular,Menlo,monospace;letter-spacing:.06em;opacity:.85;
  vertical-align:middle;text-transform:uppercase;padding:0}
/*
 * AND AGAIN, IN THE NAVBAR, BECAUSE ONE CLASS DOES NOT BEAT `.navbar span`.
 *
 * flexbox.css sets `padding: 14px 20px` on EVERY span inside .navbar --
 * two class-less selectors, which outrank a single class. The drop count
 * beside it already carries a `padding: 0` for exactly this reason and
 * the note above it calls it "the whole bug"; the mark shipped without
 * one and inherited all of it. Measured on the live menu: the letter was
 * a 46x37 box around a 9px glyph, clipped out of sight by the count's
 * overflow:hidden, and it pushed the dropdown 40px wider than its
 * content needs.
 */
.navbar .dhcf-cat{padding:0;display:inline-block}
.wallet-panel-name small{display:block;margin-top:3px;font-weight:normal;
			  font-size:.82em;color:#5a7888}
			.wallet-panel-mark{display:flex;align-items:center;justify-content:center;
			  background:#123049;color:#00c8a0;font-weight:700;font-size:.85rem;
			  letter-spacing:.04em}
			/*
			 * EVERY SUPPORTED WALLET IS SHOWN; THE MISSING ONES ARE DIMMED.
			 *
			 * The steps used to render only what was detected, so somebody
			 * with nothing installed reached a panel with no tiles and a
			 * line of mobile advice -- no way to learn what would work.
			 * Showing all of them turns the empty state into the answer:
			 * these are the wallets, you have none of them, install one.
			 *
			 * pointer-events rather than a guard in every click handler.
			 * There are five entry points across three chains and a sixth
			 * would forget; the tile simply cannot be clicked.
			 */
			.wallet-panel.is-off{opacity:.38;pointer-events:none;filter:grayscale(1)}
			.wallet-panel.is-off .wallet-panel-name small{color:#5a7888}
			.wallet-readonly-note{grid-column:1/-1;margin:0 0 2px;font-size:.72rem;
			  line-height:1.5;color:#5a7888}
			#xrpl-note{font-size:.72rem;padding:4px 0 0;line-height:1.5}
			#xrpl-note strong{color:#c8d8e8}
			</style>

			<?php if(isset($_SESSION['userData']['user_id'])): ?>
			<div class="wallet-modal-refresh">
				<form id="refreshWallet" action="<?php echo basename($_SERVER['PHP_SELF']); ?>" method="post">
					<input type="hidden" name="refresh" value="refresh">
					<button type="submit" class="wallet-refresh-btn">&#8635; Refresh Connected Wallet(s)</button>
				</form>
			</div>
			<?php endif; ?>
		</div>

		<!-- Hidden address form for wallet submission -->
		<form id="addressForm" action="<?php echo basename($_SERVER['PHP_SELF']); ?>" method="post" style="display:none">
			<input type="hidden" id="wallet" name="wallet" value="">
			<input type="hidden" id="address" name="address" value="">
			<input type="hidden" id="stakeaddress" name="stakeaddress" value="">
			<input type="submit" value="Submit" style="display:none;">
		</form>

		<!-- App-version update banner: appears when /staking/version.php returns a
		     mtime newer than the one rendered into the page. Auto-reloads on
		     visibility change after the user has been away. Style is intentionally
		     compact so it doesn't fight the navbar for attention. -->
		<style>
		#app-version-banner {
			position: fixed;
			top: env(safe-area-inset-top, 0px);
			left: 0; right: 0;
			z-index: 99990;
			display: flex;
			align-items: center;
			gap: 10px;
			padding: 10px 14px;
			background: linear-gradient(90deg, #002f44 0%, #165777 100%);
			border-bottom: 1px solid rgba(0,200,160,.5);
			color: #e8eaed;
			font-size: .85rem;
			box-shadow: 0 2px 12px rgba(0,0,0,.35);
			transform: translateY(-110%);
			transition: transform .35s cubic-bezier(.2,.8,.2,1);
		}
		#app-version-banner.show { transform: translateY(0); }
		#app-version-banner .avb-msg { flex: 1; line-height: 1.3; }
		#app-version-banner .avb-refresh {
			background: #00c8a0; color: #0a0a0a;
			border: 0; border-radius: 6px;
			padding: 7px 12px;
			font-weight: 600; font-size: .82rem;
			cursor: pointer;
		}
		#app-version-banner .avb-dismiss {
			background: transparent; border: 0; color: rgba(255,255,255,.6);
			font-size: 1.2rem; line-height: 1; cursor: pointer; padding: 4px 6px;
		}
		#app-version-banner .avb-dismiss:hover { color: #fff; }

		/* Pull-to-refresh indicator — only visible inside an installed PWA where
		   the browser's native pull-to-refresh is gone. Sits below the safe area
		   so it doesn't collide with the OS status bar. */
		#ptr-indicator {
			position: fixed;
			top: env(safe-area-inset-top, 0px);
			left: 0; right: 0;
			height: 3px;
			z-index: 99989;
			pointer-events: none;
			background: rgba(0,200,160,.12);
			opacity: 0;
			transition: opacity .15s;
		}
		#ptr-indicator .ptr-bar {
			height: 100%;
			width: 0%;
			background: #00c8a0;
			box-shadow: 0 0 8px rgba(0,200,160,.55);
			transition: width .08s linear;
		}
		#ptr-indicator.armed .ptr-bar { background: #00ffc8; }
		#ptr-indicator.refreshing {
			opacity: 1;
		}
		#ptr-indicator.refreshing .ptr-bar {
			animation: ptr-loading 1.4s linear infinite;
			width: 40%;
		}
		@keyframes ptr-loading {
			0%   { transform: translateX(-100%); width: 30%; }
			50%  { width: 60%; }
			100% { transform: translateX(250%); width: 30%; }
		}
		</style>

		<div id="app-version-banner" role="status" aria-live="polite" style="display:none;">
			<span class="avb-msg">A new version of Skulliance is available.</span>
			<button type="button" class="avb-refresh">Refresh</button>
			<button type="button" class="avb-dismiss" aria-label="Dismiss">&times;</button>
		</div>

		<div id="ptr-indicator"><div class="ptr-bar"></div></div>

		<script>
		(function(){
			// === App version auto-refresh ===
			var meta = document.querySelector('meta[name="app-version"]');
			if (meta) {
				var currentVersion = (meta.getAttribute('content') || '').trim();
				var POLL_MS = 5 * 60 * 1000; // 5 minutes
				var FIRST_CHECK_MS = 30 * 1000; // first check 30s after load
				var mismatchKnown = false;
				var banner = document.getElementById('app-version-banner');

				function showBanner() {
					if (!banner) return;
					banner.style.display = 'flex';
					// Force a reflow so the transform transition kicks in
					void banner.offsetHeight;
					banner.classList.add('show');
				}
				function hideBanner() {
					if (!banner) return;
					banner.classList.remove('show');
				}
				if (banner) {
					banner.querySelector('.avb-refresh').addEventListener('click', function(){
						window.location.reload();
					});
					banner.querySelector('.avb-dismiss').addEventListener('click', hideBanner);
				}

				function checkVersion() {
					try {
						fetch('/staking/version.php?_=' + Date.now(), { cache: 'no-store' })
							.then(function(r){ return r.ok ? r.text() : null; })
							.then(function(v){
								if (!v) return;
								v = v.trim();
								if (!v || v === currentVersion) return;
								if (mismatchKnown) return;
								mismatchKnown = true;
								if (document.visibilityState === 'visible') {
									showBanner();
								}
							})
							.catch(function(){});
					} catch (e) {}
				}

				document.addEventListener('visibilitychange', function() {
					if (document.visibilityState !== 'visible') return;
					if (mismatchKnown) {
						// User came back to a page with stale code — silent reload
						window.location.reload();
					} else {
						// Opportunistic re-check on focus
						checkVersion();
					}
				});

				setTimeout(checkVersion, FIRST_CHECK_MS);
				setInterval(checkVersion, POLL_MS);
			}

			// === Pull-to-refresh (PWA standalone only) ===
			// Native pull-to-refresh is disabled when the page is launched as
			// an installed PWA, so we add our own. In a regular browser tab the
			// native gesture still works, so we don't intercept there.
			var inStandalone = (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
				|| window.navigator.standalone === true;
			if (!inStandalone) return;
			// Skip PTR on game pages where touchstart/move are needed for
			// gameplay (tile dragging in Skull Swap, etc.). Pages can opt out
			// by adding their basename here or by setting body.dataset.noPtr.
			var skipPtrPages = ['skullswap.php'];
			var currentPage = (location.pathname.split('/').pop() || '').toLowerCase();
			if (skipPtrPages.indexOf(currentPage) !== -1 || document.body.dataset.noPtr === '1') return;

			var ptr = document.getElementById('ptr-indicator');
			if (!ptr) return;
			var ptrBar = ptr.querySelector('.ptr-bar');

			var THRESHOLD = 80;
			var MAX_PULL = 160;
			var startY = 0, currentY = 0, pulling = false, refreshing = false;

			function onTouchStart(e) {
				if (refreshing) return;
				if (window.scrollY > 0) return;
				if (e.touches.length !== 1) return;
				startY = e.touches[0].clientY;
				currentY = startY;
				pulling = true;
			}
			function onTouchMove(e) {
				if (!pulling || refreshing) return;
				currentY = e.touches[0].clientY;
				var delta = currentY - startY;
				if (delta <= 0) {
					ptr.style.opacity = 0;
					ptr.classList.remove('armed');
					ptrBar.style.width = '0%';
					return;
				}
				// Damping past threshold so the user gets resistance feedback
				var pull = Math.min(delta, MAX_PULL);
				var pct = Math.min(pull / THRESHOLD, 1);
				ptr.style.opacity = String(0.4 + pct * 0.6);
				ptrBar.style.width = (pct * 100) + '%';
				if (pull >= THRESHOLD) ptr.classList.add('armed');
				else ptr.classList.remove('armed');
			}
			function onTouchEnd() {
				if (!pulling || refreshing) { pulling = false; return; }
				var delta = currentY - startY;
				pulling = false;
				if (delta >= THRESHOLD) {
					refreshing = true;
					ptr.classList.remove('armed');
					ptr.classList.add('refreshing');
					// Brief visual feedback before navigation tears down the page
					setTimeout(function(){ window.location.reload(); }, 250);
				} else {
					ptr.style.opacity = 0;
					ptrBar.style.width = '0%';
				}
			}

			document.addEventListener('touchstart', onTouchStart, { passive: true });
			document.addEventListener('touchmove', onTouchMove, { passive: true });
			document.addEventListener('touchend', onTouchEnd, { passive: true });
			document.addEventListener('touchcancel', onTouchEnd, { passive: true });
		})();
		</script>

		<?php
		/*
		 * LOGGED IN, AND NOT ON A PAGE THAT IS ITSELF FULL SCREEN.
		 *
		 * isset($name) WAS NOT THE TEST IT LOOKED LIKE. Pages that
		 * render for a signed-out visitor set $name = '' so the header
		 * has something to read -- profile.php has always done it and
		 * wrapped.php does it for shared recaps -- and isset('') is
		 * true. So "logged-in only" was inviting people who have no
		 * account to install the app, including inside the X in-app
		 * browser, where it covered the thing they had clicked through
		 * to see.
		 *
		 * $hide_pwa_prompt lets a page opt out: the Yearly Recap is a
		 * full-screen deck and a modal over it lands on the first
		 * slide of something a player was just sent to.
		 */
		if (!empty($name) && empty($hide_pwa_prompt)): ?>
		<!-- PWA Install Prompt (mobile only, dismissable, logged-in only) -->
		<style>
		#pwa-install-overlay {
			position: fixed; inset: 0;
			background: rgba(0,0,0,0.72);
			z-index: 99998;
			display: none;
			align-items: flex-end;
			justify-content: center;
			animation: pwa-fade-in .25s ease;
		}
		#pwa-install-overlay.show { display: flex; }
		@keyframes pwa-fade-in { from { opacity: 0; } to { opacity: 1; } }
		@keyframes pwa-slide-up { from { transform: translateY(100%); } to { transform: translateY(0); } }
		#pwa-install-panel {
			width: 100%;
			max-width: 480px;
			background: linear-gradient(180deg, #1a1a1a 0%, #121212 100%);
			color: #e8eaed;
			border-top: 2px solid #00c8a0;
			border-radius: 16px 16px 0 0;
			padding: 20px 22px 28px;
			box-shadow: 0 -8px 30px rgba(0,200,160,.15);
			animation: pwa-slide-up .3s cubic-bezier(.2,.8,.2,1);
			max-height: 90vh;
			overflow-y: auto;
		}
		#pwa-install-panel .pwa-header {
			display: flex; align-items: center; gap: 12px; margin-bottom: 14px;
		}
		#pwa-install-panel .pwa-icon {
			width: 48px; height: 48px; border-radius: 12px;
			background: #161616; padding: 4px; flex-shrink: 0;
		}
		#pwa-install-panel .pwa-title {
			font-size: 1.05rem; font-weight: 600; line-height: 1.2;
		}
		#pwa-install-panel .pwa-subtitle {
			font-size: .78rem; color: rgba(255,255,255,.55); margin-top: 2px;
		}
		#pwa-install-panel .pwa-close {
			margin-left: auto;
			background: transparent; border: 0; color: rgba(255,255,255,.5);
			font-size: 1.4rem; cursor: pointer; padding: 4px 8px; line-height: 1;
		}
		#pwa-install-panel .pwa-close:hover { color: #fff; }
		#pwa-install-panel .pwa-blurb {
			font-size: .85rem; color: rgba(255,255,255,.75);
			margin-bottom: 16px; line-height: 1.45;
		}
		#pwa-install-panel ol {
			margin: 0 0 18px; padding-left: 0; list-style: none;
			counter-reset: pwa-step;
		}
		#pwa-install-panel ol li {
			counter-increment: pwa-step;
			position: relative;
			padding: 10px 0 10px 38px;
			font-size: .9rem;
			line-height: 1.4;
			border-bottom: 1px solid rgba(255,255,255,.05);
		}
		#pwa-install-panel ol li:last-child { border-bottom: 0; }
		#pwa-install-panel ol li::before {
			content: counter(pwa-step);
			position: absolute; left: 0; top: 10px;
			width: 26px; height: 26px;
			background: #00c8a0; color: #0a0a0a;
			border-radius: 50%;
			display: flex; align-items: center; justify-content: center;
			font-size: .78rem; font-weight: 700;
		}
		#pwa-install-panel .pwa-glyph {
			display: inline-block;
			vertical-align: middle;
			margin: 0 4px;
			padding: 2px 6px;
			background: rgba(0,200,160,.15);
			border: 1px solid rgba(0,200,160,.3);
			border-radius: 5px;
			font-size: .82rem;
			color: #00c8a0;
		}
		#pwa-install-panel .pwa-actions {
			display: flex; gap: 10px; flex-wrap: wrap;
		}
		#pwa-install-panel .pwa-btn {
			flex: 1; min-width: 120px;
			padding: 11px 14px;
			border-radius: 8px; border: 0;
			font-size: .88rem; font-weight: 600;
			cursor: pointer;
			transition: opacity .15s;
		}
		#pwa-install-panel .pwa-btn:hover { opacity: .85; }
		#pwa-install-panel .pwa-btn-primary {
			background: #00c8a0; color: #0a0a0a;
		}
		#pwa-install-panel .pwa-btn-secondary {
			background: rgba(255,255,255,.08); color: #e8eaed;
		}
		#pwa-install-panel .pwa-btn-ghost {
			background: transparent; color: rgba(255,255,255,.45);
			font-size: .78rem;
			padding: 6px 0;
			text-align: center;
			width: 100%;
			margin-top: 12px;
		}
		#pwa-install-panel .pwa-btn-ghost:hover { color: #fff; }
		@media (min-width: 600px) {
			#pwa-install-overlay { align-items: center; }
			#pwa-install-panel { border-radius: 16px; border-top: 0; border: 2px solid #00c8a0; }
		}
		</style>

		<div id="pwa-install-overlay" role="dialog" aria-modal="true" aria-labelledby="pwa-install-title">
			<div id="pwa-install-panel">
				<div class="pwa-header">
					<img src="/staking/pwa/icon-192.png" alt="" class="pwa-icon">
					<div>
						<div id="pwa-install-title" class="pwa-title">Install Skulliance</div>
						<div class="pwa-subtitle">Get a fullscreen app on your home screen</div>
					</div>
					<button class="pwa-close" type="button" aria-label="Dismiss" data-pwa-action="later">&times;</button>
				</div>
				<div class="pwa-blurb">No app store needed &mdash; this site can be installed straight to your home screen for one-tap access, fullscreen view, and faster loads.</div>

				<!-- iOS instructions (Safari) -->
				<ol id="pwa-steps-ios" style="display:none">
					<li>Tap the <span class="pwa-glyph">Share &#x2191;</span> button at the bottom of Safari.</li>
					<li>Scroll and tap <span class="pwa-glyph">Add to Home Screen</span>.</li>
					<li>Tap <span class="pwa-glyph">Add</span> in the top right.</li>
				</ol>

				<!-- iOS instructions (non-Safari: Chrome / Firefox / Edge / Opera / Brave / in-app browsers / etc.) -->
				<div id="pwa-steps-ios-switch" style="display:none">
					<div class="pwa-blurb" style="background:rgba(255,170,0,.08); border:1px solid rgba(255,170,0,.25); border-radius:8px; padding:10px 12px; margin-bottom:14px;">
						<strong style="color:#ffaa00;">Heads up:</strong> Adding to Home Screen on iPhone only works in <strong>Safari</strong> &mdash; not <span id="pwa-ios-browser-name">your current browser</span>. Open this page in Safari first, then come back to install.
					</div>
					<button class="pwa-btn pwa-btn-primary" type="button" id="pwa-open-in-safari-btn" style="display:none; width:100%; margin-bottom:14px;">Open in Safari &rarr;</button>
					<ol>
						<li>Tap the <span class="pwa-glyph">Share &#x2191;</span> button (or <span class="pwa-glyph">&#x22EF;</span> menu) in this browser.</li>
						<li>Tap <span class="pwa-glyph">Open in Safari</span>.</li>
						<li>Once the page loads in Safari, tap <span class="pwa-glyph">Share &#x2191;</span> &rarr; <span class="pwa-glyph">Add to Home Screen</span>.</li>
					</ol>
					<button class="pwa-btn pwa-btn-secondary" type="button" id="pwa-copy-link-btn" style="width:100%; margin-bottom:10px;">Copy link to paste in Safari</button>
				</div>

				<!-- Android instructions (fallback when beforeinstallprompt unavailable) -->
				<ol id="pwa-steps-android" style="display:none">
					<li>Tap the <span class="pwa-glyph">&#x22EE; menu</span> in your browser's top-right corner.</li>
					<li>Tap <span class="pwa-glyph">Install app</span> or <span class="pwa-glyph">Add to Home screen</span>.</li>
					<li>Tap <span class="pwa-glyph">Install</span> to confirm.</li>
				</ol>

				<!-- Android native install prompt -->
				<div id="pwa-native-android" style="display:none">
					<p class="pwa-blurb" style="margin-bottom:14px;">Tap install to add Skulliance to your home screen.</p>
				</div>

				<div class="pwa-actions">
					<button class="pwa-btn pwa-btn-primary" id="pwa-native-install-btn" type="button" style="display:none" data-pwa-action="install">Install</button>
					<button class="pwa-btn pwa-btn-primary" id="pwa-got-it-btn" type="button" data-pwa-action="later">Got it &mdash; remind me in 7 days</button>
				</div>
			</div>
		</div>

		<script>
		(function(){
			var STORAGE_KEY = 'pwa-prompt-dismissed-until';
			var REMIND_DAYS = 7;
			var SHOW_DELAY_MS = 2500;

			function isStandalone() {
				return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
					|| window.navigator.standalone === true
					|| document.referrer.indexOf('android-app://') === 0;
			}

			function detectPlatform() {
				var ua = navigator.userAgent || '';
				if (/iPad|iPhone|iPod/.test(ua) && !window.MSStream) return 'ios';
				if (/Android/i.test(ua)) return 'android';
				return null;
			}

			// Returns Safari label or third-party iOS browser name. iOS PWA install
			// only works in Safari proper — every third-party iOS browser uses
			// WebKit but cannot Add to Home Screen. Note: Brave on iOS spoofs
			// Safari's UA for privacy, so it can only be detected via the async
			// navigator.brave.isBrave() API — see resolveIOSBrowser.
			function detectIOSBrowserSync() {
				var ua = navigator.userAgent || '';
				if (/CriOS\//.test(ua)) return 'Chrome';
				if (/FxiOS\//.test(ua)) return 'Firefox';
				if (/EdgiOS\//.test(ua)) return 'Edge';
				if (/OPiOS\//.test(ua)) return 'Opera';
				if (/DuckDuckGo/.test(ua)) return 'DuckDuckGo';
				if (/GSA\//.test(ua)) return 'Google App';
				if (/FBAN|FBAV|Instagram|Twitter|Snapchat|Line\/|musical_ly/.test(ua)) return 'in-app browser';
				// Genuine Safari has Safari/ token but none of the above
				if (/Safari\//.test(ua) && /Version\//.test(ua)) return 'Safari';
				return 'this browser';
			}

			// Resolves the iOS browser name asynchronously, upgrading a tentative
			// "Safari" detection to "Brave" when navigator.brave.isBrave() is true.
			// All other browsers resolve immediately via the sync UA check.
			function resolveIOSBrowser(callback) {
				var sync = detectIOSBrowserSync();
				if (sync === 'Safari' && navigator.brave && typeof navigator.brave.isBrave === 'function') {
					try {
						var p = navigator.brave.isBrave();
						if (p && typeof p.then === 'function') {
							p.then(function(isBrave) { callback(isBrave ? 'Brave' : 'Safari'); },
								   function() { callback('Safari'); });
							return;
						}
					} catch (e) {}
				}
				callback(sync);
			}

			// Only in-app browsers reliably honor x-safari-https://. Chrome iOS,
			// Firefox iOS, Edge iOS, Opera iOS, Brave iOS, DuckDuckGo, etc. all
			// either intercept the scheme or stay in their own app, so showing a
			// magic button there would be misleading.
			function iosBrowserSupportsSafariScheme(name) {
				return name === 'in-app browser';
			}

			function isDismissed() {
				try {
					var until = parseInt(localStorage.getItem(STORAGE_KEY) || '0', 10);
					return until && Date.now() < until;
				} catch (e) { return false; }
			}

			function setDismissed(days) {
				try {
					var until = Date.now() + days * 24 * 60 * 60 * 1000;
					localStorage.setItem(STORAGE_KEY, String(until));
				} catch (e) {}
			}

			var deferredPrompt = null;
			window.addEventListener('beforeinstallprompt', function(e) {
				e.preventDefault();
				deferredPrompt = e;
				var btn = document.getElementById('pwa-native-install-btn');
				var gotIt = document.getElementById('pwa-got-it-btn');
				var androidSteps = document.getElementById('pwa-steps-android');
				var nativeBlurb = document.getElementById('pwa-native-android');
				if (btn) btn.style.display = '';
				if (gotIt) gotIt.style.display = 'none';
				if (androidSteps) androidSteps.style.display = 'none';
				if (nativeBlurb) nativeBlurb.style.display = '';
			});

			window.addEventListener('appinstalled', function() {
				setDismissed(365 * 10);
				var ov = document.getElementById('pwa-install-overlay');
				if (ov) ov.classList.remove('show');
			});

			document.addEventListener('click', function(e) {
				var btn = e.target.closest('[data-pwa-action]');
				if (!btn) return;
				var action = btn.getAttribute('data-pwa-action');
				var overlay = document.getElementById('pwa-install-overlay');

				if (action === 'install' && deferredPrompt) {
					deferredPrompt.prompt();
					deferredPrompt.userChoice.then(function(choice) {
						// Either way, dismiss for 7 days. If install succeeded
						// the appinstalled handler upgrades to a 10-year flag.
						setDismissed(REMIND_DAYS);
						deferredPrompt = null;
						if (overlay) overlay.classList.remove('show');
					});
					return;
				}

				// All other dismissals (X close, Got it) re-nag in 7 days.
				// Permanent suppression only happens via successful install
				// (appinstalled event) or detected standalone display mode.
				if (action === 'later') setDismissed(REMIND_DAYS);

				if (overlay) overlay.classList.remove('show');
			});

			function maybeShow() {
				if (isStandalone() || isDismissed()) return;
				var platform = detectPlatform();
				if (!platform) return;
				var overlay = document.getElementById('pwa-install-overlay');
				if (!overlay) return;
				if (platform === 'ios') {
					resolveIOSBrowser(function(iosBrowser) {
						if (iosBrowser === 'Safari') {
							document.getElementById('pwa-steps-ios').style.display = '';
						} else {
							document.getElementById('pwa-ios-browser-name').textContent = iosBrowser;
							document.getElementById('pwa-steps-ios-switch').style.display = '';
							document.getElementById('pwa-install-title').textContent = 'Open in Safari to install';
							if (iosBrowserSupportsSafariScheme(iosBrowser)) {
								document.getElementById('pwa-open-in-safari-btn').style.display = '';
							}
						}
						setTimeout(function(){ overlay.classList.add('show'); }, SHOW_DELAY_MS);
					});
					return;
				} else if (platform === 'android') {
					if (deferredPrompt) {
						document.getElementById('pwa-native-android').style.display = '';
						document.getElementById('pwa-native-install-btn').style.display = '';
						document.getElementById('pwa-got-it-btn').style.display = 'none';
					} else {
						document.getElementById('pwa-steps-android').style.display = '';
					}
				}
				setTimeout(function(){ overlay.classList.add('show'); }, SHOW_DELAY_MS);
			}

			function wireCopyLink() {
				var btn = document.getElementById('pwa-copy-link-btn');
				if (!btn) return;
				btn.addEventListener('click', function(e) {
					e.stopPropagation();
					var url = window.location.href;
					var done = function() {
						var orig = btn.textContent;
						btn.textContent = 'Link copied — paste in Safari';
						btn.style.background = 'rgba(0,200,160,.2)';
						setTimeout(function(){
							btn.textContent = orig;
							btn.style.background = '';
						}, 2200);
					};
					if (navigator.clipboard && navigator.clipboard.writeText) {
						navigator.clipboard.writeText(url).then(done, function(){
							window.prompt('Copy this URL, then open Safari and paste:', url);
						});
					} else {
						window.prompt('Copy this URL, then open Safari and paste:', url);
					}
				});
			}

			function wireOpenInSafari() {
				var btn = document.getElementById('pwa-open-in-safari-btn');
				if (!btn) return;
				btn.addEventListener('click', function(e) {
					e.stopPropagation();
					// x-safari-https:// scheme escapes most in-app browser WebViews
					// (Instagram, Facebook, Twitter, TikTok, Snapchat) and opens
					// the URL in Safari. Strips the https:// prefix and prepends
					// x-safari-https://.
					var url = window.location.href;
					var safariUrl = url.replace(/^https?:\/\//, 'x-safari-https://');
					window.location.href = safariUrl;
				});
			}

			function init() {
				wireCopyLink();
				wireOpenInSafari();
				maybeShow();
			}

			if (document.readyState === 'loading') {
				document.addEventListener('DOMContentLoaded', init);
			} else {
				init();
			}
		})();
		</script>
		<?php endif; ?>

<?php
/*
 * DHC FIGHTERS DROP MODAL, platform-wide.
 *
 * A daily-reward claim can happen from any page, so the reveal has to be
 * available everywhere rather than only on the nine game pages. The include
 * guards itself, so those pages including it directly stays harmless.
 */
if (is_file(__DIR__ . '/dhc-dropmodal.php')) include __DIR__ . '/dhc-dropmodal.php';
/*
 * The holiday chests. Renders nothing on any day that is not one of the
 * eight -- the first guard inside walks the calendar comparing
 * timestamps, with no database behind it -- so this include costs a
 * handful of strtotime calls for the rest of the year. See the file
 * header.
 */
if (is_file(__DIR__ . '/season-chest.php')) include __DIR__ . '/season-chest.php';
/*
 * Getting a picture out of a page: the daily digest's poster and the
 * Rivalries map both want it, and the iOS handling in it is subtle enough
 * that two copies would drift. Loaded here, once, for every page that
 * carries this header.
 */
?>
<script src="/staking/js/save-image.js?v=<?php echo @filemtime(__DIR__ . '/js/save-image.js') ?: 1; ?>"></script>
<?php
/* Yesterday's summary, once a day, for a signed-in player. It returns
   immediately for anyone else and renders nothing when they did nothing. */
if (is_file(__DIR__ . '/player-digest.php')) include __DIR__ . '/player-digest.php';

/*
 * THE TESTIMONIAL ASK, ON EVERY PAGE A PLAYER CAN LAND ON.
 *
 * It was on realms.php and launchpad.php. Launchpad catches everybody
 * at login, which is coverage by accident rather than a good moment:
 * this platform has a lot of games and a lot of ways to win, and
 * somebody who finishes one lands back on whichever page they came
 * from. So it goes here, which is all 66 of them.
 *
 * NOT ON THE GAMES THEMSELVES. Those deliberately skip header.php, and
 * that is the right answer twice over -- nothing should open a dialog
 * over a game in progress, and they carry none of the platform's CSS.
 *
 * AFFORDABLE BECAUSE THE DECISION IS CACHED. testimonial_offer() is
 * three queries; testimonial_offer_cached() keeps a "no" for half an
 * hour in the session, so this costs nothing on almost every load.
 * It renders nothing at all unless somebody is due to be asked.
 */
if (is_file(__DIR__ . '/testimonial-modal.php')) include __DIR__ . '/testimonial-modal.php';
?>
