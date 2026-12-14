# Match Goal Attribution

DOMAIN-027 keeps `MatchSimulationService` as the scorer/assist owner and
`PlayerMatchStatRepository` as the authoritative persistence and Season
aggregation owner. It does not add a second event or statistics system.

## Attribution policy

Each open-play goal is produced by a deterministic on-target shot attempt.
The Match identity and team side determine bounded attempt volume; active
Players at the attempt minute are weighted by position and their existing
Shooting/Dribbling attributes. Starters removed by a substitution are excluded
and incoming substitutes are eligible after their substitution minute. The
active goalkeeper, the shooter's Shooting, and the attempt key resolve the
outcome. Position and role affect action tendency, while Player attributes
affect the actual attempt or conversion. All active positions remain eligible.

An ordinary goal has at most one assist. A deterministic 65% assist chance is
used, followed by position/Passing/Dribbling weights among active teammates
other than the scorer. The assistant must belong to the scoring Club and can
never be the scorer. Unassisted goals are valid. Penalties use the existing
separate set-piece path; direct free kicks and own goals are not represented.

## Persistence and determinism

`PlayerMatchStat.assists()` defaults to zero for existing callers and legacy
SQLite rows. Repository initialization adds the `assists` column with a
non-destructive default when an older save is opened. Match replacement stays
atomic and idempotent, and Season aggregate queries expose appearances,
starts, minutes, goals, and assists together.

Attempt volume, shooter, accuracy, outcome, assist, and event ordering use
stable deterministic keys. The same Match state, lineup, and player attributes
reproduce the same score and attribution.

The current MatchHighlight record carries `assist_player_id` in its existing
goal data. `MatchService::playerSummary()` exposes the factual assist count
and includes goal highlights for an assisting Player. DOMAIN-022 career
classification and downstream Contract/market/role/development policies do
not consume assists in this milestone.

Detailed event chains and statistics such as ratings, expected assists,
defensive actions, cards, and set-piece/own-goal semantics remain deferred.
