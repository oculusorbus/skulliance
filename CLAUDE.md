# Skulliance — Project Instructions

PHP web app: an NFT-based game dashboard on Cardano. Skulls/NFTs are used for
staking, missions, raids, realms, games, and a marketplace. No ORM — all DB
access goes through `db.php`. Pages live in the repo root and are served under
`/staking/`; AJAX endpoints live in `ajax/`.

## Skull Paper — keep the docs in sync (IMPORTANT)

The **Skull Paper** is the platform's living documentation, served from
`skullpaper.php` with content in `skullpaper/*.md` (Markdown rendered by
`lib/Parsedown.php`). It replaced the old GitBook so docs live next to the code.

**Whenever you make a significant change to a feature, update its Skull Paper
page in the same change.** "Significant" = anything a player would notice:
new features, changed rewards/rates/costs/formulas, new currencies, renamed or
removed mechanics, new games or marketplace/platform tools.

- `skullpaper/MAINTENANCE.md` maps every feature → its doc page → the code that
  defines it, and records the verified constants. **Consult and update it.**
- Cross-link pages with `[[slug]]` (slug = the `.md` filename without extension);
  the renderer resolves these to internal links via the nav in `skullpaper.php`.
- When adding a page: create `skullpaper/<slug>.md`, add it to `$skullpaper_nav`
  in `skullpaper.php`, and add a row to `skullpaper/MAINTENANCE.md`.
- Keep numbers accurate — cite them from code. If you can't verify a value, write
  the mechanic qualitatively rather than guessing.

A `pre-commit` hook (`skullpaper/hooks/pre-commit`) prints a reminder when you
stage feature code without touching `skullpaper/`. It is a non-blocking nudge,
not a gate. Install it with: `cp skullpaper/hooks/pre-commit .git/hooks/ && chmod +x .git/hooks/pre-commit`

## News — judge every commit (IMPORTANT)

`news.xml` is the platform's public feed, rendered by `news.php` and featured
on the Launchpad. **After every commit, decide whether a player would notice
the change. If they would, add an item.**

Newsworthy: a new page or game, a new chain or collection, changed rewards,
rates or rules, a fix for something players reported or could see, anything
that changes what they can do or what they get.

Not newsworthy: refactors, harnesses, comments, docs, schema that no one sees
yet, internal tooling, work that only matters once a later change ships.

Write it **for the community, not the commit log**:

- Plain words. No function names, no table names, no "refactor", "regex",
  "null", "harness", "SQL". If a term is unavoidable, say what it does.
- Lead with what it means for them, not what was changed.
- Two to four sentences. A one-line body is a changelog entry, not an
  explanation; `news-harness.php` rejects anything under 80 characters.
- Say it plainly in the owner's voice — the no-LLM-fluff rule applies.

**Longer articles are optional and encouraged for anything with a story.**
The summary is what the list shows; `<content:encoded>` holds the full
article, which the page renders with Parsedown. Add one when there is more
worth saying than four sentences: what was wrong, how it was spotted, what
changed, what to expect. Keep articles to **paragraphs, bold and links** so
the same text reads correctly in a feed reader as on the page, and do **not**
open by restating the summary -- the article page does not print it.

The shape, newest item first, directly under `<channel>`:

```xml
<item>
  <title>Short, concrete, no jargon</title>
  <link>https://www.skulliance.io/staking/news.php</link>
  <guid isPermaLink="false">YYYY-MM-DD-a-short-slug</guid>
  <pubDate>Day, DD Mon YYYY 00:00:00 +0000</pubDate>
  <category>Platform</category>
  <description>What changed and what it means for you.</description>
  <content:encoded><![CDATA[The long version, in Markdown. Optional.

**A bolded lead-in** then the detail, as many paragraphs as it takes.]]></content:encoded>
</item>
```

Two traps, both of which make the whole feed go silent, and both checked by
`news-harness.php`:

- **No `--` inside an XML comment.** The house style uses it everywhere else;
  XML forbids it and the file stops parsing.
- **The weekday in `pubDate` must be the right one.** `strtotime` believes
  the day name over the date, so `Sat, 13 Dec 2026` reads as 19 December.
  Compute it rather than typing it, or leave the name off.
- **Dates render in UTC** (`news_when()` / `news_iso()` use `gmdate`). Every
  `pubDate` carries `+0000`, and the live server runs behind UTC, so `date()`
  shows the day before. This was invisible on a UTC laptop and wrong on the
  live page.

Run `php news-harness.php` after editing the feed.

## Conventions

- Commit code changes after completing them.
- The Skull Paper is **public** — `skullpaper.php` must not include `skulliance.php`
  (login gate) or `verify.php`. See its header comment.
