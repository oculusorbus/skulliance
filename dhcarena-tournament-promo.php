<?php
/**
 * dhcarena-tournament-promo.php -- the tournament invitation, in one
 * place because two pages draw it.
 *
 * It lives on dhcarena.php, where a player meets it, and on
 * admin-arena-tournament-run.php, where the owner reviews the wording
 * without having to satisfy the conditions that show it. A second
 * copy of this markup for the preview would drift from the real one
 * within a week, and then the thing being reviewed would not be the
 * thing players see.
 *
 * Set $tnp_state before including:
 *
 *     $tnp_state = 'out' | 'in' | 'paused';
 *     include 'dhcarena-tournament-promo.php';
 *
 * 'out' is the marketing panel; the other two are the quiet
 * acknowledgements for somebody already in the pool.
 *
 * SCOPED TO ITS OWN CLASS, WITH FALLBACKS ON EVERY TOKEN, because the
 * Arena declares --ochre and the admin page does not. Same reasoning
 * as dhc-nav.php, which lands on pages with three different palettes.
 *
 * Relative hrefs, never absolute: the login cookie is host-only.
 */
require_once __DIR__ . '/dhcarena-lib.php';
require_once __DIR__ . '/dhcarena-tournament-db.php';
if (!isset($tnp_state)) $tnp_state = 'out';
/* Defaulted and unset at the end, like $tnr_* in the roster partial:
   the admin page includes this several times in one request and a flag
   left over from an earlier include would show the wrong panel. */
if (!isset($tnp_needs)) $tnp_needs = false;
if (!defined('TNP_CSS_DONE')):
	define('TNP_CSS_DONE', 1);
?>
<style>
/*
 * THE TOURNAMENT CALL-OUT.
 *
 * A marketing panel and not a notice. This is the only place a player
 * ever learns tournaments exist, and the first version was one
 * sentence in an .a-block, which reads as a system message and gets
 * skipped like one.
 *
 * Its own button class on purpose: flexbox.css makes a bare .button a
 * 2rem full-width slab and sets text-align:center on `a`, so both the
 * alignment and the colour are restated here rather than inherited.
 * Hover is behind (hover:hover) because on a phone it sticks after
 * the tap and the button then looks pressed for the rest of the page.
 */
.a-tn{border:1px solid var(--ochre,#00c8a0);border-radius:3px;margin-bottom:14px;
  padding:17px 19px;text-align:left;background:
    linear-gradient(135deg,rgba(0,200,160,.20),rgba(0,200,160,.02) 58%),var(--panel2,#0d1e2e)}
.a-tn.quiet{background:var(--panel2,#0d1e2e);border-color:var(--line,#1b3346)}
.a-tn-k{font-size:9.5px;letter-spacing:.14em;text-transform:uppercase;
  color:var(--ochre,#00c8a0);margin:0 0 7px}
/* flexbox.css sets h2 to uppercase, 300 weight, ochre, with a
   border-bottom. All four are wrong for a headline inside a framed
   panel: a whole sentence in caps is shouting, and the rule drawn
   under it reads as a divider nobody asked for. */
.a-tn h2{font-size:20px;line-height:1.3;margin:0 0 10px;font-weight:700;
  color:var(--bone,#e8eaed);letter-spacing:0;text-align:left;text-transform:none;
  border-bottom:0;padding-bottom:0;font-family:inherit}
.a-tn p{font-size:12.5px;line-height:1.65;margin:0 0 9px;color:var(--bone,#e8eaed);
  opacity:.85;max-width:none}
/*
 * THE TILES ARE DEFINED HERE, NOT BORROWED.
 *
 * These were .a-stat, and .a-stat's real rules live in dhcarena.php
 * under .arena-wrap -- display:flex on the row, display:block on the
 * number, the borders, the uppercase label. Inside the Arena the
 * panel inherited all of it and looked right; on the admin page
 * there was nothing, so it rendered as "72hTo play a round" in a
 * stack with no borders.
 *
 * A shared partial cannot depend on a class its host happens to
 * define. Same reasoning as the token fallbacks above, which I did
 * remember and this is the half I did not.
 */
.a-tn-stats{display:flex;gap:8px;flex-wrap:wrap;margin:13px 0 14px;
  flex:0 1 auto;min-width:0}
.a-tn-stat{border:1px solid rgba(0,200,160,.32);border-radius:3px;
  padding:7px 12px;min-width:0;flex:0 1 auto}
.a-tn-stat b{display:block;font-size:17px;font-variant-numeric:tabular-nums;
  white-space:nowrap;color:var(--bone,#e8eaed);font-weight:700}
.a-tn-stat span{display:block;font-size:9.5px;letter-spacing:.12em;
  text-transform:uppercase;opacity:.6;white-space:nowrap;color:var(--bone,#e8eaed)}
@media (max-width:520px){
  .a-tn-stats{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));width:100%}
  .a-tn-stat{padding:6px 8px}
  .a-tn-stat b{font-size:15px}
  .a-tn-stat span{white-space:normal;letter-spacing:.06em;line-height:1.2;
    overflow-wrap:anywhere}
}
.a-tn-row{display:flex;gap:14px;align-items:center;flex-wrap:wrap}
.a-tn-fine{font-size:11px;line-height:1.55;color:var(--dim,#7a9eb0);margin:0;flex:1 1 220px}
a.a-tn-go{display:inline-block;width:auto;background:var(--ochre,#00c8a0);
  color:var(--ink,#07111d);border:0;border-radius:3px;padding:11px 22px;font-size:12.5px;
  font-weight:700;letter-spacing:.04em;text-decoration:none;text-align:center}
@media (hover:hover){a.a-tn-go:hover{background:#2de0bd;color:var(--ink,#07111d)}}
@media (max-width:520px){
  .a-tn{padding:14px}
  .a-tn h2{font-size:17px}
  a.a-tn-go{display:block;width:100%}
}
</style>
<?php endif; ?>
<?php if ($tnp_state === 'out'): ?>
  <div class="a-tn">
    <p class="a-tn-k">Arena tournament</p>
    <h2>Compete against other players in real time.</h2>
    <p>The tournament considers the hours you play and pits you against another player
      with similar cadence, schedules a time both of you are available, and provides
      3 days to complete a match.</p>
    <p>Upon joining, your avatar will be added to the bracket. After your match, the
      fighters you selected will be added too.</p>
    <div class="a-tn-stats">
      <div class="a-tn-stat"><b><?php echo (int)DHCAT_ROUND_HOURS; ?>h</b><span>To play a round</span></div>
      <div class="a-tn-stat"><b><?php echo (int)DHCAT_MIN_PLAYERS; ?></b><span>To start a bracket</span></div>
      <div class="a-tn-stat"><b><?php echo (int)DHCA_CREW_SIZE; ?></b><span>Fighters you need</span></div>
      <div class="a-tn-stat"><b>0</b><span>Cost to enter</span></div>
    </div>
    <div class="a-tn-row">
      <a class="a-tn-go" href="dhcarena-tournament.php">Join the pool</a>
      <p class="a-tn-fine">Join once and stay in until you pause. You confirm each
        tournament before you are seeded, and a missed match is never a forfeit.</p>
    </div>
  </div>
<?php elseif ($tnp_state === 'paused'): ?>
  <div class="a-tn quiet">
    <p class="a-tn-k">Arena tournament</p>
    <p>Your entry is paused, so you will not be drawn into a bracket.
      <a href="dhcarena-tournament.php">Start again</a> whenever you want.</p>
  </div>
<?php elseif (!empty($tnp_needs)): ?>
  <?php /* BEING IN THE POOL IS NOT BEING IN A TOURNAMENT, and a player
           read it as exactly that. This is not the quiet acknowledgement
           the other in-pool state gets: there is something owed. */ ?>
  <div class="a-tn">
    <p class="a-tn-k">Arena tournament</p>
    <h2>You are in the pool, but not in this tournament.</h2>
    <p>A bracket is forming now and it needs you to confirm before it draws.
      Missing a suggested hour is never a forfeit.</p>
    <div class="a-tn-row">
      <a class="a-tn-go" href="dhcarena-tournament.php">Confirm now</a>
    </div>
  </div>
<?php elseif ($tnp_state !== ''): ?>
  <div class="a-tn quiet">
    <p class="a-tn-k">Arena tournament</p>
    <p>You are in the pool. <a href="dhcarena-tournament.php">See where it stands</a>.</p>
  </div>
<?php endif; ?>
<?php unset($tnp_state, $tnp_needs); ?>
