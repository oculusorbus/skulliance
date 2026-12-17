# The Discord front door

How somebody gets from "just joined the server" to "has a role", and every
place that has broken. Not in the Skull Paper and it should not be: the quiz
answers are in `discord-rules-lib.php`, and a public page listing them is the
same as having no front door.

## The path

1. They join the server and get the **Visitor** role.
2. Visitor is what lets them see the rules message and press its button, or
   open **join.php**, which runs the same quiz as a web page with no 3000ms
   interaction deadline on it.
3. Passing swaps Visitor for **Candidate**, and the server opens up.

## Every step has failed at least once

**Step 1 is not ours.** The role on join came from BotGhost, and BotGhost has
stopped working more than once -- most recently reported as *"visitors are
pouring in but not getting visitor roles, then bailing"*. Nothing on this side
can see a join: granting on arrival needs a gateway connection, and there is
no long-running bot process here, only REST calls made from pages.

> **The durable fix is Discord's own.** Server Settings → Onboarding →
> Default Channels & Roles assigns a role to every new member with no bot
> involved and nothing to keep alive. Anything below is for the backlog that
> builds up while something else is supposed to be doing it.

**Step 2 compounds step 1.** `SK_REQUIRE_VISITOR` is true, so the rules button
refuses anybody without the Visitor role -- the one thing that would give them
a role will not run without one. That gate exists so a two-year member cannot
misclick and get kicked (`SK_KICK_ON_WRONG`), and it is worth keeping; it just
means a failure at step 1 is a closed loop rather than a delay. **join.php does
not require Visitor**, so the web route stays open when the Discord route does
not. That is the escape hatch, and it is why the rules message carries a link
button to it.

**Step 3 reaches the website.** `skulliance.php` used to read a session with no
roles as "not a member" and redirect to `discord.gg` -- off the site, into the
Discord app, usually into a server they were already in. Three members reported
it, the last as *"why am I redirected here instead of the staking website?"*
See `sk_gate_bounce()`: an empty roles array is what the login returns for a
brand new member, for somebody not in that guild, **and for a lookup that
failed**, so it is never grounds for turning anybody away. Members whose roles
could not be read fall through as non-members; the rest go to `join.php`.

## A wrong answer refuses, it does not kick

`SK_KICK_ON_WRONG` is **false**. It was true for years because that is what
BotGhost did, and it survived the quiz overhaul by accident: `join.php` was
written with `SKJ_KICK_ON_WRONG = false` and the reasoning stated, but nobody
carried the same decision across to the Discord button. **Two routes through
the same quiz disagreed about whether a wrong answer costs you the server.**

It also explains a symptom that looked like something else: members welcomed
by the bot who later held **no roles at all**. A kick removes every role there
is, and a member who rejoins through the invite comes back with nothing -- so
with the Visitor grant broken as well, it was a dead end they did not come
back from twice.

> **If you are looking for a role-stripper, it is not in the platform code.**
> Every `assignRole(..., 'delete')` was audited: Candidate is never removed
> anywhere; Visitor is removed only as the add-Candidate-then-remove-Visitor
> swap, ordered so a failed grant leaves the member untouched (`sk_replace()`
> exits, so the removal below it is unreachable); and the Member / Elite /
> Inner Circle removals are each guarded by `in_array()` against a role the
> session says is already held. The **Staker** role
> (`1119732763956871199`) is granted in two places and removed in none.
> The kick was the only thing that took everything.

## The fallback at the door

`join.php` grants Visitor itself when somebody turns up holding **no roles at
all** (`visitor_ensure()`). That is the stuck state, and somebody standing on
that page has found their own way to the one route that still works.

* **It reads the member object `skj_member()` already fetched**, so it costs
  no extra request, and the three-way in / out / could-not-tell distinction
  lives in one place rather than two that drift.
* **Only when they hold nothing.** Handing Visitor to a Candidate would undo
  the swap at the end of the quiz.
* **A lookup that failed is not an answer.** `unknown` grants nothing and
  records nothing, so the next page load tries again -- a rate limit must not
  mark somebody checked forever.
* **It writes the roles it just confirmed into the session**, whether it
  granted anything or not. `sk_gate_bounce()` reads the session and nothing
  re-reads it until the next login. Merged, never replaced: the session list
  is the union of four guilds and this answer covers one.
* Once per session, and only on a definite answer.

### "Trapped here"

A member holding Candidate reached `join.php`, was correctly told **"you are
already in"**, pressed **Go to the Launchpad**, and arrived straight back at
`join.php`. Their Discord roles were fine; their **session** still held the
empty list it was handed at login, and the gate reads the session.

The cause is fixed above -- `visitor_ensure()` writes the confirmed roles into
the session on the `has` path, not only when it grants something. But note
that this is the **second** time the same cause produced a loop: the quiz pass
already updated the session, and that was not enough, because "already in" is
a path that passes nothing. The next way for that list to go stale will be a
third one.

So `sk_gate_bounce()` also counts. After `SK_GATE_MAX_BOUNCES` (2) redirects
in one session it stops redirecting and lets them through as a non-member --
which is already what somebody holding a role but not the Member role gets. A
loop between two of our own pages is worse than a page they can read.

This covers the member who makes it to the front door. It does nothing for the
member who joins, sees a locked server and leaves without ever getting there --
which is what the default role under Server Settings is for.

## admin-visitors.php

Re-reads the roster and lists everybody holding **no role at all**, newest
first, then grants Visitor to them in batches of `VISITOR_SWEEP_CAP` (40).
Built on `lib/guild-members.php`, which already cached the roster for the
lapsed-member panel and now captures the bot flag and join time as well --
both come free in the same response.

Two refusals worth keeping:

* **A roster that predates the bot flag is rejected outright** (`'v' => 2`).
  Without it the sweep cannot tell an application from a member, and the
  failure mode is handing the Visitor role to every bot in the server.
* **`null` roles are not an empty list.** `guild_member_roles()` answers null
  for a member the roster knows nothing about, and `empty(null)` is true -- so
  reading null as "holds nothing" would sweep up the entire server. Both are
  checked in `visitor-sweep-harness.php`, which drives a stub `assignRole()`
  so the cap, the remainder and the failure counting are real. 9 mutations,
  all caught.

The sweep runs when somebody runs it, which is late by definition. It is a
catch-up, not a replacement for step 1.
