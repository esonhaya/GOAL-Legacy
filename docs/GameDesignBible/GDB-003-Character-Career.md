# GOAL: Legacy
# Game Design Bible

Document ID: GDB-003
Title: Character and Career

---

# DOMAIN-004 Phase 1

A career controls one persistent Player record through a stable Career Player
reference. The reference stores Career ID, Player ID, and the deterministic
career start date. It never embeds a second copy of the Player.

Player creation is explicit and deterministic. The creation request supplies
identity, birth date, Nation references, physical profile, primary position,
potential, development profile, and either headline attributes or an
explicit seed for the compact deterministic generator.

Phase 1 supports the development profiles `late_bloomer`, `regular`, and
`prodigy` through the Player development service. Training is represented by
an explicit deterministic focus block; Match appearances provide a separate
experience stimulus. Age is derived from Player birth date and SimulationDate,
and progression slows near the Player-owned potential ceiling. The profiles
shift the age curve: late bloomers develop later, regular Players develop
steadily, and prodigies develop earlier without a guaranteed ceiling outcome.
Development state and immutable history are Career data. Weekly scheduling,
morale, injuries, contracts, transfers, and international selection remain
outside this milestone.

A starting Club assignment is an explicit season-bound squad relationship.
The relationship is not a Contract and does not imply financial or transfer
state. The youth-camp experience remains deferred because no canonical
initialization flow is defined yet.

Player is the Phase 1 human football entity. A generic Person abstraction is
deferred until Staff or another domain requires a shared canonical record.

When the controlled Player is season-registered and in a Club squad, Match
simulation uses the same eligibility path as every other Player. Participation
and Match stat lines reference the existing Player ID; career summaries do not
duplicate Player state.

Phase 1 creates career Players through the PlayerCreationService rather than
loading a real-world Player content package. Declarative player content can
be added later without changing the persistent Player ownership boundary.

## DOMAIN-007 Career Progression

Player attributes, potential, and development profile remain canonical Player
state. Training blocks and Match completion feed one authoritative
PlayerDevelopmentService. A stable source key makes training and Match
stimulus idempotent across retries and reloads. Match Player statistics remain
owned by Match; season and career appearances, starts, minutes, and goals are
derived read models over those records. Transfer does not reset development.
Training progress accumulates across blocks instead of filling the potential
ceiling after a short run; focused work remains visible in the selected
attribute, while Match minutes provide a separate development stimulus.

Phase 1 does not use Club facilities, coaches, or a daily per-Player tick.
DOMAIN-009 adds bounded fatigue and Injury availability, while DOMAIN-014
adds a once-per-Season age lifecycle source to the same development history.
Young/profile timing remains bounded by potential; prime Players stabilize and
older Players receive deterministic attribute decline. Development still runs
at explicit training, Match, and Season-boundary lifecycle checkpoints.

## DOMAIN-008 Selection Pressure

Squad role belongs to the season-bound Club–Player relationship and is one of
`prospect`, `rotation`, `regular`, or `key_player`. Selection uses the same
contract, registration, and squad eligibility rules as Match simulation. A
Player can be a starter, bench selection, or not selected; role is evidence
for selection, not a guarantee.

Performance evaluation uses only existing Match evidence. Recent form is a
rebuildable projection over actual appearances. Club expectations compare the
role's expected performance band with those evaluations. Two-match evidence is
required for ordinary role promotion or demotion, preventing one Match from
flapping a role.

Career opportunities are durable structured records referencing Player and
Club IDs. Phase 1 supports role and playing-time opportunities plus a bounded
transfer-offer path for the controlled career Player. Interest is evaluated at
an explicit monthly checkpoint across the Player's current competition, and
only a small deterministic shortlist is persisted as actionable offers.
Accepting an offer hands the agreed transaction to the existing Transfer
Service; declining or expiring one leaves the current Club state unchanged.
The controlled career Player receives no selection, ability, or market bonus.

## DOMAIN-009 Availability and Recovery

The controlled Player uses the same bounded availability path as every other
persisted Player. Match minutes and explicit training blocks create fatigue;
fatigue recovers from SimulationDate without a daily Player tick. Active
Injuries block selection until their deterministic recovery date and remain
visible as structured career history. Injury absence produces no synthetic
poor-performance evaluation or direct attribute penalty; its development
effect is indirect through missed training or Match minutes.

## DOMAIN-010 Generated Squad Boundary

The controlled career Player coexists with deterministic generated senior
Players in the same Club squad and uses the same selection, availability,
development, and Match paths. Generated Players are mutable save state, not
static licensed content, and the controlled Player receives no population
or selection bonus. The initial population phase does not include reserves,
youth academies, retirement, or autonomous NPC market behavior. Career
movement does not implement scouting, negotiation, Club budgets, or NPC-to-NPC
market simulation; transfer fees and proposed wages are structured offer
metadata while Contract and Transfer records remain owned by their existing
modules. P2-036 adds only a bounded controlled-Player loan path; it does not
add an NPC loan market.

## DOMAIN-013 Multi-Season Career Boundary

The World now completes the active Season only after its scheduled Matches
are complete, prepares one deterministic successor, and activates it at the
next Season start. Club-specific Contract renewal/release and senior-squad
replenishment happen at that boundary; the next Season receives independent
Competition memberships, registrations, and fixtures while prior history
remains queryable. A released Player is preserved as durable history but is
not silently registered without an active Contract.

This is continuity infrastructure rather than full Club management. The
Phase-1 world has stable league membership and bounded deterministic
renewal/replenishment. DOMAIN-014 adds Player-owned active/retired state,
season-boundary retirement, and true deterministic newgens to replace
retirements and restore senior-squad viability. Newgens enter as ordinary
young senior Players with existing positions, profiles, potential, Contracts,
roles, and registrations; this is not a youth academy. Promotion/relegation,
finance, and autonomous NPC transfer recruitment remain future systems. A
career transfer remains continuous because Player identity, development,
availability, and historical Matches survive while the new Club-scoped role
and seasonal registration are rebuilt.

## P2-016 Playing-Career Completion

The controlled Player's playing Career has a derived phase—youth,
development, prime, experienced, veteran, or decline—based on birth date and
the current SimulationDate. Phase is descriptive; it is not a second rating
and does not force a role or an age cliff. The existing PlayerDevelopmentService
remains the sole owner of attribute growth and bounded age pressure.

At the canonical Season-end review, the P2-016 lifecycle remains the sole
owner of retirement eligibility and closure. P2-042 adds only the bounded
controlled-Player choice: Continue Playing or Retire. The same eligible rule
applies to a contracted Player and a free agent; an already-open movement or
Contract decision retains precedence, while an active loan defers the review
until the canonical loan return. Continue has no Contract, Club, injury,
attribute, role, or History side effect and is suppressed until the next
retirement review. A forced maximum playing age is a safety boundary, not the
normal retirement rule. Retirement closes playing eligibility, terminates
active/pending playing Contracts, preserves completed-Season facts, and does
not create a manager or post-playing Career.

Retirement is resolved after completed-Season Legacy work and before evidence
needed for the summary is compacted. The controlled Player receives one
compact retirement record, one Career History landmark, and one factual
Echo/Pulse source; P2-032 Career Complete, Trophy Room, Profile, History, and
Season Review remain read-only projections of those canonical facts. NPCs
retain the existing bounded retirement/newgen path; they receive no
retirement decisions, summaries, ceremonies, follower state, or post-Career
simulation.

## P2-005 Controlled Player Finance and Lifestyle

Phase 1 deliberately deferred personal earnings and spending. Phase 2
P2-005 activates that layer for the controlled career Player only. Contract
wage remains a Contract-owned weekly term; `PlayerFinanceService` consumes
that term as elapsed-calendar payroll and records every balance change in a
small controlled-Player ledger. The accounting display uses normalized `GC`
units, with a modest deterministic opening balance for new Careers.

Legacy Careers initialize at feature activation without historical wage
backfill. Payroll is keyed by Contract and weekly period, so repeated
Continue, reload, and refresh operations cannot pay the same period twice.
Transfers, renewals, expiry, free agency, and new signings continue to be
owned by the Contract and Transfer modules; finance consumes their canonical
date-bounded state.

## P2-035 Contract Offers and Career Terms

At a controlled Contract boundary, the Player receives one durable,
deterministic decision through the existing Career opportunity path. A Club
offer presents its bounded Season term, weekly GC wage, expected squad role,
Club context, and expiry. The Player may accept, decline into the existing
free-agency path, or make one modest wage counter; no agent, personality,
salary-cap, or Club-budget simulation is introduced. Expected role describes
the Club/Season membership context and never guarantees selection. An
accepted term is applied through the existing Contract/Transfer owners and
feeds the existing weekly finance cadence. Viewing a decision is read-only,
and offer views/counters are not Career History achievements.

P2-005 adds a bounded generic lifestyle catalog and persistent controlled-
Player ownership. Purchases are optional, atomic, server-priced, and recorded
as ledger transactions. Their declarative effects provide small contextual
signals for career presentation and events; they never directly change
attributes, OVR, potential, or Match outcomes. NPC Players have no personal
finance rows, payroll, transactions, or lifestyle ownership.

## P2-036 Temporary Club Loans

A controlled Player may accept one deterministic, Season-bounded loan through
the existing CareerOpportunity and TransferService owners. The loan Club is
the active playing Club for squad membership, registration, selection,
statistics, role, captaincy eligibility, set pieces, and presentation; the
parent Club remains the Contract Club and the source of the unchanged wage.
There is exactly one active squad membership. A loan does not terminate or
duplicate the parent Contract, create a loan fee or wage split, guarantee
minutes, or grant a development bonus. Development remains the existing
training/minutes/performance path.

At the scheduled Season-end boundary the loan returns before outgoing squad
continuity and Contract decisions are derived. Return restores one parent
membership, re-evaluates the ordinary parent role, preserves injury,
discipline, statistics, and movement history, and is idempotent. Existing
honours, leaderboards, Club Journey, and Career History use canonical loan
Club evidence; a loan is not a permanent transfer, rivalry, milestone, or
attachment award. NPC loans, free-agent loans, loan fees, wage sharing, buy
options, recall clauses, and loan negotiation remain out of scope.

---

## Player-Facing Information Boundary

The graphical career lets a Player explore the football world through
competition standings, Clubs, squads, and public Player profiles. Profiles
show recognizable identity and canonical current-Season facts such as
appearances, minutes, goals, assists, discipline, and form where the world
retains those aggregates. They do not reveal potential, hidden simulation
weights, or other internal development information for NPCs. This is an
information view over existing world data, not a scouting system.

## P2-006 Financial Progression

The controlled Player's financial context develops with the football career.
The opening career is deliberately modest; future catalog prices use the
existing wage model so early choices matter while established and elite
Players can reach comfort and luxury through football success. The derived
states are Starting out, Stable, Comfortable, Wealthy, and Elite. They are
context for presentation and event selection, not a hidden attribute or a
second progression engine.

Permanent lifestyle categories have one active choice per category while
older purchases remain historical ownership. Experiences are recorded as
completed moments and are not active equipment. Upgrades never change
attributes, OVR, potential, Match outcomes, or development ownership.
Routine living costs are intentionally deferred: one predictable periodic
expense would add bookkeeping without a stronger football decision in the
current game.

P2-006 adds asset-aware, transfer-aware, free-agent-aware, and Contract-
boundary event context. Monetary event effects still route through the
controlled Player finance ledger, use stable source identities, and are
replay-safe. Contract wages remain the canonical source of income.

## P2-011 Career Coherence

Phase 2 features are presented as one controlled-player Career. Youth Camp
initializes the same social context used after later Club starts, so the first
Career Home has a real Club and manager context before a Match occurs. The
active Contract remains authoritative for current Club presentation; former
Club squad rows are historical and do not make a free agent appear employed.

Career Home has one primary action. Pending decisions and Career Events must
be resolved before time advances; otherwise the action is an explicitly
labelled continuation toward the next fixture or Career checkpoint. The
current availability state, including an active injury recovery date, is
shown beside training, priority, Contract, outlook, and finance context.

Season summaries remain concise but include existing domestic Cup, European,
and international outcomes/statistics when those records exist. No new
simulation or persistence subsystem is introduced: Match, development,
competition, finance, social, and history owners remain unchanged.

## P2-013 Transfer Market Stature

Transfer interest is derived football context, not a second OVR or an
achievement currency. OVR, age, bounded youth potential, canonical minutes,
form, role, public recognition, honours, and international aggregates inform
human-readable market stature. Buying Clubs use existing reputation,
competition tier, European membership, capacity, and positional need. Up to
three deterministic offers present credible upward, sideways, or opportunity
moves with bounded wage, duration, and projected role. NPCs receive no market
stature rows, detailed scouting, finance simulation, or offer-history
expansion.

## P2-017 Training and Player Readiness

The controlled Player's readiness is a projection of the existing bounded
fatigue/load state and active Injury records. There is no second fitness,
energy, or match-sharpness meter. Match minutes and between-Match training
blocks add workload; SimulationDate-based recovery removes it lazily, so
opening a page never advances recovery.

The existing Career priority supplies a small training-intensity policy:
Development uses an intense block, Recovery and Lifestyle use a light block,
and Professional/Balanced use a normal block. Intensity changes workload and
bounded development stimulus through the existing Player Development Service;
it does not create attribute farming or replace training focus. Active Injury
remains a hard selection gate, and selection continues to consume
PlayerAvailabilityService rather than a second lineup system.

Intense training has a modest deterministic Injury exposure when workload is
already high. Match and training sources are keyed for idempotency, injuries
carry a bounded expected recovery date, and recovery/return events use the
existing social/Pulse path. NPCs receive no detailed readiness history or
training-choice simulation.

## P2-018 Manager Trust and Squad Competition

The controlled Player's football standing with the manager is a derived
selection context, not a second OVR, form score, role, reputation, or
guaranteed-selection meter. The existing Club-scoped manager relationship
remains the interpersonal owner. A read-only football-trust label combines
that relationship with bounded recent form, canonical minutes, role,
availability, discipline, and positional competition.

Squad competition is derived from the current Club's same-position Players;
only a deterministic top one-to-three competitor summary is exposed. Role
expectations are simple guidance: Prospect limited developmental minutes,
Rotation regular rotation opportunities, Regular frequent meaningful
minutes, and Key Player a strong starting expectation. Selection remains
owned by MatchSelectionService; trust can only provide a small controlled-
Player tie-break influence after OVR, role, form, position, and readiness.

Sustained below-expectation minutes can produce one existing Career Event
conversation per Season. Its choices route through FootballSocialService and
Career priority/development owners; they cannot change attributes, OVR,
potential, Match outcomes, or guarantee selection. No weekly trust snapshots,
NPC trust rows, manager personalities, or social-manager simulation exist.

## P2-019 Positional Career Evolution

The Player keeps one canonical primary position. A controlled Player may
develop one adjacent, attribute-compatible position at a time through the
existing deterministic TrainingService cadence. Progress is compact current
state, not a daily history or achievement currency. Natural secondary
positions are usable context with a bounded suitability advantage; an
unfinished target remains a developing option and is not treated as a new
role or guaranteed selection.

Goalkeeper-to-outfield retraining is blocked. Supported transitions follow
the coarse existing taxonomy (for example DM/CM, CM/AM, full-back/defensive
or wide adjacent roles, and adjacent attacking roles). When a target reaches
completion the controlled Player explicitly chooses whether to make it the
primary position. Attributes and historical Matches are not rewritten; OVR is
still the existing position-independent derived value. The Match module
stores a position snapshot only for controlled detailed Matches so later
primary-position changes cannot reinterpret historical ratings. Transfer,
international, role, manager-trust, and selection systems consume the current
primary/established capability through their existing owners.

## P2-020 Club Season Stakes

Each controlled Career's current Club receives one deterministic Season
expectation from canonical Club reputation, domestic competition tier, and
existing Cup/European membership. The expectation is stable during the
Season; standings measure progress toward it rather than rewriting it.

Player-facing context shows Season phase, league position, progress, bounded
pressure, and up to three genuinely important upcoming fixtures. Promotion,
relegation, Cup, and European rules remain owned by their existing
competition services. Player contribution is factual context from appearances,
minutes, role, goals, assists, ratings, and availability; it is not a hidden
contribution score and never changes Match outcomes, attributes, or injury
risk.

At rollover, completed Season facts are resolved before compaction. Only a
compact controlled Player/Club/Season outcome is retained so the original
expectation and final assessment survive. NPC Clubs may use the cheap derived
read model, but there are no NPC objective histories, pressure snapshots,
player-contribution tracking, or manager objective conversations.

## P2-021 Player Football Identity

Every Player has a preferred foot, while weak-foot capability is represented
by a small readable tier. The identity creates believable bounded differences
in wide-position context and selected controlled-Match actions, but never
overrides position, attributes, readiness, form, or role. The Player may
choose a private weak-foot training focus through the existing training block;
progress is slow, capped, and competes with positional retraining.

The Player Profile presents preferred foot and weak foot. The creator asks
only for preferred foot; weak-foot capability is derived deterministically from
the creation identity. Legacy saves and NPCs receive stable compact identity,
with no fabricated historical action-foot data or NPC weak-foot training.

## P2-022 Emergent Football Identity

Playing style is derived from demonstrated football, not selected, purchased,
or awarded as a bonus. The bounded catalog currently includes Finisher, Goal
Threat, Creator, Playmaker, Ball Winner, Defensive Anchor, Workhorse,
Consistent Performer, Versatile, and Two-Footed. A trait requires both
appropriate underlying capability and a meaningful canonical Match/Season
sample; one Match or one high attribute is insufficient.

This is separate from the creation development profile (Prodigy, Regular, or
Late Bloomer), position, squad role, manager trust, reputation, Career Outlook,
and awards. Those systems keep their existing meanings and ownership; they do
not become alternate names for playing identity.

Traits are read-only descriptive evidence. They never modify Match outcomes,
ratings, attributes, development, selection, transfer offers, or reputation.
Established identity has a stable presentation order and a five-trait display
limit; a smaller emerging list may appear while evidence is still building.
The service derives controlled and NPC Profile traits on demand from detailed
controlled evidence or compact World Season aggregates. No trait rows,
training choices, unlock dates, or NPC progression history are stored.

## P2-023 Club Attachment and Career Direction

Club attachment is a bounded description of the Player's actual Club journey:
senior Seasons, appearances, minutes, roles, former Clubs, breakthrough Club
where meaningful evidence exists, and returns visible in the canonical record.
It is not loyalty, morality, salary preference, or a 0–100 meter. Attachment
is derived as New Arrival, Settling In, Established, Strong Connection, or
Club Figure and is never a gameplay modifier.

Career direction is likewise a current factual context, not a permanent
personality. It may describe breaking through, establishing oneself, winning
here, seeking a bigger challenge or regular football, securing the future,
recovering a Career, or legacy years. Age/phase, role, playing time, manager
context, Contract boundary, Club level, objectives, and real Career history
provide context; the controlled Player always chooses to stay, move, renew, or
enter free agency.

Existing transfer, Contract, request, objective, reputation, finance, manager,
outlook, Pulse, and Legacy services retain ownership of their mechanics. An
offer presents factual Club/competition, role, wage, term, Europe, objective,
attachment, and trade-offs without ranking the choice or applying a hidden
benefit. Context is read-only, deterministic, save-safe, and absent from NPC
lifecycle decision processing. No attachment snapshots, ambition rows,
decision scores, page-render writes, or fabricated Club history are created.

## P2-024 Position, On-Pitch Role, and Playing Style

Position remains the P2-019 answer to where a Player can play. On-pitch role is
the controlled Player's single, position-compatible preference for how they are
used while playing: for example Central Defender, Creator, Winger, or Poacher.
Playing style remains P2-022's evidence-derived description of what the Player
has demonstrated. Squad Role remains the Club status assigned by the existing
selection/manager context. These are separate concepts and are never collapsed
into a personality or tactical-management system.

The role catalog is small and position-scoped (16 reusable roles across 21
position mappings) with deterministic safe defaults for every canonical
position. Attributes, footedness, and style traits can explain descriptive
suitability, but role choice never grants position capability, an attribute,
success, a rating bonus, development, readiness, or selection. While the
controlled Player actually participates, the role may modestly redistribute
attempted shots, assists, defensive actions, or passing volume; canonical
attributes still decide execution and canonical actions still decide ratings.

Role preference is one compact controlled-Career value. Match role is captured
only through the existing controlled Match position snapshot so Matchday and
Post-Match can show the actual deployed role. NPC profiles may derive a role on
demand, but World simulation creates no role rows, ticks, or scans. Missing
legacy preference defaults safely; no historical role is fabricated, and role
selection uses no RNG.

## P2-025 Career Milestones and Historical Memory

Career Memory is the Player-facing retrospective of canonical football facts.
It distinguishes exact firsts, sparse statistical thresholds, Club movement,
honours, awards, international landmarks, records, personal best Seasons, and
retirement context. The Legacy owner remains authoritative for durable rows;
Career History and Profile merely classify and present them. The system uses
stable source keys and deterministic date/importance ordering, with a bounded
timeline rather than an activity feed.

The memory layer never fabricates chronology, Clubs, competitions, opponents,
Match events, roles, or traits. A retained Match/Event row is required for a
dated first; compact aggregates may support only an undated fact. Matchday can
show a small callout after canonical processing proves a threshold, while
Home may show one nearby factual threshold. No milestone grants attributes,
ratings, development, money, selection, or gameplay effects, and routine
facts do not create Pulse/News spam. NPCs do not receive milestone histories,
ticks, or a World scan.

## P2-029 Club Captaincy and Career Status

Captaincy is a Club-scoped football appointment earned through established
standing: senior Club tenure, meaningful playing evidence, Squad Role, career
phase, and stable appointment review. It is not loyalty morality, a leadership
attribute, a score, a personality type, or a reward. The controlled Player can
be Captain, Vice-Captain, or have no appointment; the Player does not manage
Club tactics or teammates.

The current captain is used when selected to start. The vice-captain is the
fallback, followed by a deterministic senior starter. Unavailability,
suspension, or selection absence prevents Match captaincy but does not strip a
stable Club appointment. A transfer, free agency, or retirement ends active
status at that Club; historical appointment facts may remain in Career memory.
Captaincy never changes attributes, Match action success, ratings, morale,
selection, manager trust, readiness, development, position, footedness, role,
traits, reputation, or Club objectives. International captaincy is deferred.

## P2-026 Injury Recovery and Comebacks

P2-017 remains the only owner of injury severity, planned/actual recovery
dates, availability, fatigue, and readiness. `CareerRecoveryService` derives a
read-only controlled-Player context around those facts: an active meaningful
injury can be shown as rehabilitating, the post-medical boundary can be shown
as returning to training or available but not ready, and a completed Match
appearance can establish the first Match back. It never creates a second
injury clock, readiness value, rehab score, or daily rehabilitation process.

Only moderate and major canonical injuries create historical comeback context;
minor injuries remain ordinary availability facts. An unused bench place is
not a return. A substitute or starter appearance counts only when retained
Match statistics prove it, and any goals, assists, minutes, or rating shown are
the ordinary Match evidence. Comeback context grants no attribute, rating,
morale, manager-trust, selection, or development benefit.

Rehabilitation choices and reinjury/setback simulation are deferred because
the current architecture has no separate safe workload or medical authority.
Career Home and Profile show current context only while it is relevant;
Matchday/Post-Match can show the factual first return, and Career Legacy lists
only significant retained episodes. Reads are idempotent and create no rehab
or comeback rows. Existing availability events remain the only Career
event/Pulse/Echo path, while NPCs receive no rehabilitation ticks, histories,
or World scan.

## P2-027 Suspensions and Return to Eligibility

Match statistics remain the owner of yellow cards, red cards, and dismissals;
P2-017 remains the owner of medical availability and readiness.
`PlayerDisciplineService` adds the single competition-eligibility boundary: a
Player can be healthy and ready while still suspended. The normalized rules
are five yellow cards in a League, Cup, Europe, or International scope within a
Season for a one-Match ban, or one applicable Match for any red dismissal.
Second-yellow and straight red are intentionally not distinguished because the
canonical Match facts do not preserve a reliable conduct taxonomy.

Scope is isolated by competition family. A completed applicable fixture for a
registered team serves one remaining Match even if the Player is injured,
unselected, or suspended; calendar days, friendlies, page reads, and free
agency do not serve a ban. Yellow accumulation resets at the Season boundary;
an active ban carries into the next Season. Transfers do not erase a sanction,
but the new registered competition scope determines where it can be served.

Selection rejects a suspended Player with a distinct disciplinary reason, and
Career Home/Profile show scope, reason, and remaining fixtures. Suspension
does not change attributes, ratings, readiness, injury, manager trust,
development, position, footedness, traits, role, finance, or international
selection. Match-source keys make processing idempotent. Only compact current
state and active/card-bearing source keys are persisted; no daily eligibility
history, narrative sanction ledger, page-render writes, or fabricated legacy
ban is created. World-fidelity Matches remain cheap; detailed eligibility is
consumed only where a detailed selection/Match path exists.

## P2-030 Set-Piece Responsibility

`SetPieceResponsibilityService` owns the single Club-scoped responsibility
projection for the only supported ordinary set-piece category: penalties.
Each explicit controlled-Career Club/Season review may retain one primary and
one fallback taker. Ordering uses canonical Shooting, Squad Role, retained
Club tenure, appearances/minutes, overall evidence, and stable Player-ID
tie-breaking; no specialist score is exposed or persisted. Responsibility is
not captaincy, on-pitch role, playing-style trait, position capability,
footedness, or a Match buff.

Penalty opportunities use an isolated deterministic Match namespace. The
responsibility chooses only the eligible Player who attempts an opportunity;
it does not create more opportunities or improve execution. Shooting remains
the execution evidence, successful attempts become ordinary goals and shots,
and misses become ordinary shot evidence with a factual penalty highlight.
Direct free kicks and corners are deferred because the current Match engine
does not retain clean event/attribution paths for them. International set
pieces are likewise deferred. World-fidelity Matches skip detailed set-piece
execution and do not create NPC appointment rows or scans.

Career Home, Profile, Matchday, and Post-Match show only current or retained
penalty facts. Transfers reevaluate responsibility at the destination Club;
free agents and retirees have no active appointment. Read paths use an
in-memory legacy fallback and never assign responsibilities or fabricate
history. The compact Club/Season row is the only new responsibility state;
Match evidence remains the authority for goals, shots, highlights, ratings,
and history.

## P2-031 Club Rivalries and Fixture Context

Club rivalry context is a small, explicit world fact. The canonical catalog
contains symmetric Derby, Rivalry, and overlapping Derby/Rivalry pairs; it
does not infer relationships from standings, a single final, a transfer, or a
shared nation. Fixture context composes that relationship with competition,
round, existing P2-020 Season stakes, and reliable former-Club history.

Context changes what the Player understands about a Match, not what happens
on the pitch. Rivalry and Derby Matches receive no goal, shot, pass, card,
injury, fatigue, home-advantage, or rating modifier. P2-014 Match story,
Career Home, Matchday, Club/Competition fixture lists, News, and the existing
Echo/Pulse route may describe a genuine result, while P2-010 Player-social
rivalries, P2-020 Season stakes, P2-023 Club context, and P2-025 history keep
their separate ownership.

Relationships are static canonical content with no per-save rows, dynamic
sentiment, rivalry points, NPC ticks, World scan, or international extension.
Read paths never write state; stable Match source keys and deterministic
classification make reloads idempotent. Missing old history shows less rather
than fabricating a former-Club meeting or historical rivalry moment.

## P2-032 Trophy Room and Career Records

The Trophy Room is a read-oriented view of the controlled Player's canonical
Career facts. It groups Club honours, supported international honours,
individual awards, Career totals, personal bests, explicit Best Season
categories, and meaningful milestones. It does not award, score, rank, or
recalculate achievements and it does not replace Career Timeline or Club
journey views.

Honour participation, award resolution, records, personal bests, milestones,
international competition history, captaincy, and retirement remain owned by
their existing systems. Season labels, competition names, and Club context are
preserved from canonical evidence. Rivalry is fixture context, not a trophy;
captaincy is shown separately and is never inferred as “trophy as captain.”
Young and legacy Careers show only what can be proven. No numeric legacy/GOAT
score, fabricated achievement, global record book, NPC Trophy Room, or page
render write is introduced.

## P2-033 Season Leaderboards and Player Standing

Current competition leaderboards are descriptive read models over canonical
completed Match statistics and existing World-fidelity competition aggregates.
Goals and assists are supported for separate current Seasons and competitions
(League, Domestic Cup, and Europe). International, clean-sheet, and
average-rating leaderboards remain deferred where the existing evidence does
not provide a fair bounded comparison. No ranking rows, counters, predictions,
odds, hidden score, or historical Top-10 reconstruction is created.

The controlled Player receives a deterministic position, value, and gap to the
leader. Tied values remain tied even when Player-ID ordering keeps the Top 10
stable. P2-012 completed Top Scorer and Top Assist awards read the same merged
controlled/World evidence, while P2-030 penalties, P2-031 rivalry context,
captaincy, traits, role, trust, attachment, development, and reputation do
not change leaderboard mathematics. Competition pages are the full surface;
Career Home and Profile show only relevant current-race context.

## P2-037 Fatigue, Match Load, and Recovery

P2-017 remains the sole owner of player availability, readiness, compact load,
and injury-risk state; P2-026 remains the owner of rehabilitation and comeback
completion. P2-037 presents a bounded workload projection from canonical Match
minutes and calendar dates. Actual minutes matter (unused bench appearances add
no load), short recovery and congestion are descriptive context, and the
existing Light/Normal/Intense training choices remain the only training-load
inputs. There are no daily fatigue rows, manual recovery action, fatigue
match-math modifier, or arbitrary injury-severity change.

Detailed workload is controlled-player fidelity only. World-fidelity NPC
Matches do not create detailed availability/load rows. Loans, transfers,
international minutes, injury return, and suspension recovery carry through
the same player state rather than resetting it. Career Home, Profile, Training,
Matchday, and Post-Match expose compact factual labels and recent minutes
through read-only deterministic projections.

## P2-038 Career lifecycle integration

Contract, temporary movement, playing evidence, physical state, and Season
transition are one bounded Career flow while remaining separate facts. During a
loan the parent Club still owns the Contract and wage; the loan Club is the
Player's active playing Club. Actual loan-Club minutes, goals, assists,
workload, injury, and discipline remain attached to the Player and actual
competition context. A scheduled return restores the parent playing context
without erasing the loan spell's statistics or physical state.

Return is exactly-once and occurs before Season continuity/role processing.
The Player can then use the normal post-return renewal or transfer path. An
active loan cannot be converted into a permanent transfer, and no contract,
payroll, membership, statistic, or Career-history duplicate is created. These
boundaries are factual integration guarantees, not a new universal Career
state machine; page reads remain read-only and legacy saves do not gain
fabricated loan history.

## P2-041 Season Review

At the end of a completed Season, the controlled Player can review what
actually happened: Clubs and competitions, appearances/minutes/goals/assists,
qualitative canonical performance context, development and role progression,
movement, meaningful availability/discipline facts, and earned honours,
awards, records, milestones, and supported final standings. A loan is shown
as a temporary Club chapter and does not make the loan Club the Contract owner.

This is factual reflection, not a Season score, letter grade, legacy value, or
manager report card. Quiet Seasons have a useful empty/partial presentation;
retired and legacy Careers remain readable without invented history. Current
Season outlook is kept separate from historical Season facts, and Trophy Room,
Career History, and leaderboards remain distinct views.

END OF DOCUMENT
