# Gauntlets schema

Columns Gauntlets needs that are added by hand against the live database, in
the order they were introduced. Nothing here is created by code: `db.php` runs
with `mysqli_report` off, so a query naming a missing column returns **false**
rather than throwing, and every reader below probes before it reads.

The turn-based fight's own columns are not repeated here -- `gaunt_schema_sql()`
in gauntlets-fight-lib.php prints them, and gauntlets.php shows that migration
on the page when any of them is missing.


## The profile flag

```sql
ALTER TABLE collections ADD COLUMN profile TINYINT(1) NOT NULL DEFAULT 0 AFTER rate;
ALTER TABLE collections ADD INDEX idx_profile (profile);
```

Which collections hold **characters**. Gauntlets sends an NFT into a fight, so
a poster, a pass or a 1-of-1 art card in the hand is nonsense -- and every
staked collection was eligible, for the player's hand *and* for the opponent.
Reported as "too many non character NFTs showing up in gauntlets".

Set it in batches from **admin-collections.php**: tick the collections and
press *Mark as profile*.

> **Nothing flagged means the filter is OFF.** Between running the ALTER and
> ticking the first box every collection is `profile = 0`, and filtering then
> would empty every hand on the platform. `gauntletProfileReady()` treats an
> empty flag set as "not configured yet" and leaves the game exactly as it
> was. The filter goes live the moment the first collection is flagged.
>
> The trade is that unflagging the *last* collection silently reopens the game
> to everything, so admin-collections.php states which of the two modes the
> platform is in on every load.

Four queries honour it, and they have to agree: the collection count and the
per-collection pick in `gauntletPickHandNFTs()`, and both the unique-project
and the fallback query in `gauntletSelectOpponent()`. A filter applied to some
of them is worse than none -- the planner would budget slots for a collection
the picker then refuses, and the hand comes back short with no explanation.
