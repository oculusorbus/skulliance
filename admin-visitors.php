<?php
/**
 * admin-visitors.php -- who is in the server holding nothing, and give them
 * the Visitor role.
 *
 * REPORTED AS "visitors are pouring in but not getting visitor roles, then
 * bailing". The bot that grants Visitor on join had stopped, and the same
 * day three members reported being redirected to Discord instead of the
 * site -- which was the same incident seen from the other side, because
 * skulliance.php read "no roles" as "not a member" (see sk_gate_bounce()).
 *
 * A PAGE, NOT A SCRIPT, for the reason admin-frontdoor.php gives: the
 * moment you need this is the moment somebody is telling you in Discord
 * that they cannot get in, and that is rarely at a desk.
 *
 * THE DURABLE FIX IS NOT HERE. Discord can assign a role to every new
 * member itself, under Server Settings, with no bot involved. That is said
 * on the page rather than buried in a comment, because anybody who opens
 * this page is by definition having the problem it prevents.
 *
 * NOTHING HAPPENS ON GET. The grant is POST only and the page redirects
 * back to itself afterwards, so a reload cannot replay it and a browser
 * prefetch cannot fire it.
 */
include 'db.php';
include 'skulliance.php';
require_once __DIR__ . '/admin-lib.php';
admin_require();                       /* before any output, and before header.php */
require_once __DIR__ . '/webhooks.php';            /* $bot_token */
require_once __DIR__ . '/discord-rules-lib.php';   /* $role_visitor, $discord_guild_id */
require_once __DIR__ . '/role.php';                /* assignRole() */
require_once __DIR__ . '/lib/visitor-sweep.php';

$av_guild = isset($discord_guild_id) && $discord_guild_id !== ''
          ? $discord_guild_id : GUILD_MEMBERS_GUILD;
$av_role  = isset($role_visitor) ? (string)$role_visitor : '';

/* ---- actions ---------------------------------------------------------- */
if (isset($_SERVER['REQUEST_METHOD']) && strtoupper($_SERVER['REQUEST_METHOD']) === 'POST') {
	$do = isset($_POST['do']) ? (string)$_POST['do'] : '';
	if ($do === 'refresh') {
		$r = guild_members_refresh(isset($bot_token) ? $bot_token : '', $av_guild);
		$_SESSION['av_msg'] = $r['ok']
			? array('ok', number_format($r['count']) . ' members read from Discord.')
			: array('bad', $r['error']);
	} elseif ($do === 'grant') {
		$miss = visitor_missing(guild_members_load());
		if (!$miss['ok']) {
			$_SESSION['av_msg'] = array('bad', $miss['error']);
		} elseif ($av_role === '') {
			$_SESSION['av_msg'] = array('bad', 'No Visitor role is configured, so there is nothing to grant.');
		} else {
			$s = visitor_sweep($miss['rows'], $av_role, $av_guild);
			$msg = number_format($s['granted']) . ' granted';
			if ($s['failed']) $msg .= ', ' . number_format($s['failed']) . ' failed';
			if ($s['left'])   $msg .= ', ' . number_format($s['left']) . ' still to do -- press it again';
			$msg .= '.';
			/* The roster still says they hold nothing until it is re-read,
			   so it is re-read here rather than leaving the page contradicting
			   what just happened. */
			if ($s['granted']) guild_members_refresh(isset($bot_token) ? $bot_token : '', $av_guild);
			$_SESSION['av_msg'] = array($s['failed'] && !$s['granted'] ? 'bad' : 'ok', $msg);
		}
	}
	header('Location: admin-visitors.php', true, 303);
	exit;
}

$av_msg = isset($_SESSION['av_msg']) ? $_SESSION['av_msg'] : null;
unset($_SESSION['av_msg']);

$av_cache = guild_members_load();
$av_last  = guild_members_last();
$av_miss  = visitor_missing($av_cache);
$av_rows  = $av_miss['rows'];
$av_new   = 0;
foreach ($av_rows as $r) if ($r['joined'] && $r['joined'] > time() - 86400) $av_new++;

include 'header.php';
admin_chrome('visitors');
?>
<?php include 'admin-css.php'; ?>
<div class="av-wrap">
    <p class="av-why">Members in the server holding <b>no role at all</b>. They cannot see the
    server, the rules button refuses them because it requires Visitor, and until recently the
    site sent them back to Discord. Granting Visitor puts them back on the path.</p>

    <?php if ($av_msg): ?>
      <p class="av-msg <?php echo $av_msg[0] === 'ok' ? 'is-ok' : 'is-bad'; ?>">
        <?php echo htmlspecialchars($av_msg[1], ENT_QUOTES, 'UTF-8'); ?></p>
    <?php endif; ?>

    <p class="av-fix"><b>Stop needing this page.</b> Discord can give every new member a role
    on its own: <b>Server Settings &rarr; Onboarding &rarr; Default Channels &amp; Roles</b>.
    No bot, nothing to keep alive. This page is for the people who already arrived without one.</p>

    <div class="av-bar">
      <div class="av-stat"><b><?php echo number_format(count($av_rows)); ?></b><span>holding nothing</span></div>
      <div class="av-stat"><b><?php echo number_format($av_new); ?></b><span>arrived today</span></div>
      <div class="av-stat"><b><?php echo $av_cache ? number_format($av_cache['count']) : '--'; ?></b><span>in the server</span></div>
    </div>

    <p class="av-when">Roster read
      <?php if ($av_cache && !empty($av_cache['at'])): ?>
        <?php echo htmlspecialchars(gmdate('j M Y H:i', (int)$av_cache['at']), ENT_QUOTES, 'UTF-8'); ?> UTC<?php
        echo guild_members_stale($av_cache) ? ' <b>(stale)</b>' : ''; ?>.
      <?php else: ?>never.<?php endif; ?>
      <?php if ($av_last && empty($av_last['ok']) && !empty($av_last['error'])): ?>
        Last attempt failed: <?php echo htmlspecialchars($av_last['error'], ENT_QUOTES, 'UTF-8'); ?>
      <?php endif; ?>
    </p>

    <form method="post" action="admin-visitors.php" class="av-acts">
      <button class="av-btn" type="submit" name="do" value="refresh">Re-read the roster</button>
      <?php if ($av_miss['ok'] && $av_rows && $av_role !== ''): ?>
        <button class="av-btn is-go" type="submit" name="do" value="grant">Grant Visitor to
          <?php echo number_format(min(count($av_rows), VISITOR_SWEEP_CAP)); ?></button>
      <?php endif; ?>
    </form>

    <?php if (!$av_miss['ok']): ?>
      <p class="av-msg is-bad"><?php echo htmlspecialchars($av_miss['error'], ENT_QUOTES, 'UTF-8'); ?></p>
    <?php elseif (!$av_rows): ?>
      <p class="av-none">Nobody in the server is holding an empty role list. Either the grant is
      working or everyone has been caught up.</p>
    <?php else: ?>
      <?php if ($av_role === ''): ?>
        <p class="av-msg is-bad">No Visitor role is configured in discord-rules-lib.php, so this
        page can only show you the list.</p>
      <?php endif; ?>
      <ul class="av-list">
        <?php foreach (array_slice($av_rows, 0, 200) as $r): ?>
          <li>
            <span class="av-name"><?php echo htmlspecialchars($r['name'] !== '' ? $r['name'] : $r['id'],
              ENT_QUOTES, 'UTF-8'); ?></span>
            <span class="av-ago"><?php
              if (!$r['joined']) { echo 'joined at an unknown time'; }
              else {
                $d = time() - $r['joined'];
                echo 'joined ' . ($d < 3600 ? max(1, (int)($d / 60)) . ' min ago'
                     : ($d < 86400 ? (int)($d / 3600) . ' hr ago'
                     : (int)($d / 86400) . ' days ago'));
              } ?></span>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php if (count($av_rows) > 200): ?>
        <p class="av-when">Showing the 200 most recent of <?php echo number_format(count($av_rows)); ?>.</p>
      <?php endif; ?>
    <?php endif; ?>
</div>
<style>
.av-wrap{text-align:left;padding:0 0 24px}
.av-wrap h1{text-align:left}
.av-why,.av-fix,.av-when,.av-none{text-align:left;max-width:none;color:#9bb3c2;font-size:.9rem;
  line-height:1.5;margin:0 0 12px}
.av-fix{background:#0a1929;border:1px solid #1b3346;border-left:3px solid #00c8a0;
  border-radius:4px;padding:11px 13px}
.av-msg{text-align:left;border-radius:4px;padding:10px 12px;margin:0 0 12px;font-size:.9rem}
.av-msg.is-ok{background:#07231c;border:1px solid #0c5a46;color:#58d7b4}
.av-msg.is-bad{background:#2a1115;border:1px solid #5e1f28;color:#e08894}
.av-bar{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 12px}
.av-stat{flex:1 1 120px;background:#0a1929;border:1px solid #1b3346;border-radius:4px;
  padding:12px 14px;text-align:left}
.av-stat b{display:block;font-size:1.6rem;color:#e8f1f6;line-height:1.1;
  font-variant-numeric:tabular-nums}
.av-stat span{font-size:.7rem;letter-spacing:.1em;text-transform:uppercase;color:#5a7888}
.av-acts{display:flex;flex-wrap:wrap;gap:10px;margin:0 0 16px}
.av-btn{flex:0 0 auto;width:auto;background:#0a1929;border:1px solid #1b3346;border-radius:4px;
  color:#9bb3c2;font-size:.78rem;letter-spacing:.09em;text-transform:uppercase;
  padding:11px 16px;cursor:pointer;margin:0}
.av-btn:hover{border-color:#00c8a0;color:#00c8a0}
.av-btn.is-go{border-color:#0c5a46;color:#58d7b4}
.av-list{list-style:none;margin:0;padding:0;text-align:left}
.av-list li{display:flex;justify-content:space-between;gap:12px;align-items:baseline;
  padding:9px 12px;border:1px solid #11253a;border-top:0;background:#071320}
.av-list li:first-child{border-top:1px solid #11253a;border-radius:4px 4px 0 0}
.av-list li:last-child{border-radius:0 0 4px 4px}
.av-name{color:#e8f1f6;font-size:.9rem;overflow-wrap:anywhere}
.av-ago{flex:0 0 auto;color:#5a7888;font-size:.72rem;letter-spacing:.06em;text-transform:uppercase}
</style>
