<?php

declare(strict_types=1);

namespace Goal\Legacy\Tests\Integration;

use DateTimeImmutable;
use Goal\Legacy\Core\Bootstrap\Bootstrap;
use Goal\Legacy\Core\Persistence\JsonSerializer;
use Goal\Legacy\Core\Persistence\SaveMetadata;
use Goal\Legacy\Core\Persistence\SqliteSaveStore;
use Goal\Legacy\Modules\Match\Domain\SelectionStatus;
use Goal\Legacy\Modules\Match\MatchSelectionService;
use Goal\Legacy\Modules\Match\MatchSimulationService;
use Goal\Legacy\Modules\Match\MatchStoryService;
use Goal\Legacy\Modules\Player\Persistence\PlayerRepository;
use Goal\Legacy\Modules\World\Domain\Season;
use Goal\Legacy\Modules\World\Domain\SeasonId;
use Goal\Legacy\Modules\World\Domain\SimulationDate;
use Goal\Legacy\Modules\World\Domain\World;
use Goal\Legacy\Modules\World\Domain\WorldId;
use PHPUnit\Framework\TestCase;

final class P5007MatchRealismTest extends TestCase
{
    /** @var list<string> */
    private array $roots = [];

    protected function tearDown(): void
    {
        foreach ($this->roots as $root) {
            foreach (glob($root . '/*') ?: [] as $file) {
                if (is_file($file)) { unlink($file); }
            }
            if (is_dir($root)) { rmdir($root); }
        }
    }

    public function testSeededLeagueSamplingProducesCredibleReconciledFootball(): void
    {
        $services = (new Bootstrap())->create(dirname(__DIR__, 2), ['APP_ENV' => 'test']);
        $nations = $services->nationModule()->service()->loadSelected();
        $competitions = $services->competitionModule()->service()->loadSelected();
        $season = new Season(new SeasonId('season-2024-25'), '2024/25', SimulationDate::fromIsoString('2024-08-01'), SimulationDate::fromIsoString('2025-05-31'));
        $calendar = $services->worldModule()->service()->calendar();
        $saveId = 'p5007-match-realism';
        $world = new World(new WorldId($saveId), 'P5007 disposable realism sample', 507007, new DateTimeImmutable('@0'), $calendar->timeAt(SimulationDate::fromIsoString('2024-07-31')), $season->id(), array_map(static fn ($nation): string => $nation->id()->value(), $nations), array_map(static fn ($competition): string => $competition->id()->value(), $competitions), $services->contentPackages()->selectedIds());
        $root = sys_get_temp_dir() . '/' . $saveId . '-' . bin2hex(random_bytes(5));
        mkdir($root, 0775, true);
        $this->roots[] = $root;
        $store = new SqliteSaveStore($root, new JsonSerializer());
        $store->create(SaveMetadata::create($saveId, $world->label(), $world->currentTime(), new DateTimeImmutable('@0')));
        $database = $store->openDatabase($saveId);
        $services->worldModule()->service()->initialize($database, $world, $season);
        $services->playerModule()->service()->populationService()->populate($database, $season, 507007);
        $fixtures = $services->matchModule()->service()->generateFixtures($database, 'premier-league', $season->id());
        self::assertCount(380, $fixtures);

        $clubRepository = $services->clubModule()->service()->repository($database);
        $reputation = [];
        foreach ($clubRepository->all() as $club) { $reputation[$club->id()->value()] = $club->reputation(); }
        $playersById = [];
        foreach ((new PlayerRepository($database))->all() as $player) { $playersById[$player->id()->value()] = $player; }
        $simulator = new MatchSimulationService($services->clubModule()->service(), new MatchSelectionService($services->clubModule()->service()));
        $totals = ['home_goals' => 0, 'away_goals' => 0, 'home_wins' => 0, 'draws' => 0, 'away_wins' => 0, 'max_match_goals' => 0, 'max_scoreline' => '0-0', 'max_team_goals' => 0, 'seven_plus_goal_matches' => 0, 'shots' => 0, 'shots_on_target' => 0, 'saves' => 0, 'assists' => 0, 'tackles' => 0, 'interceptions' => 0, 'blocks' => 0, 'passes_attempted' => 0, 'passes_completed' => 0, 'yellow_cards' => 0, 'red_cards' => 0, 'fouls' => 0, 'favoured_games' => 0, 'favoured_wins' => 0, 'favoured_losses' => 0, 'home_favoured' => 0, 'home_favoured_wins' => 0, 'scorelines' => []];
        $firstFingerprint = null;
        $samplingStarted = hrtime(true);

        foreach ($fixtures as $fixture) {
            $simulation = $simulator->simulate($database, $fixture);
            if ($firstFingerprint === null) {
                $firstFingerprint = $this->fingerprint($simulation);
                self::assertSame($firstFingerprint, $this->fingerprint($simulator->simulate($database, $fixture)), 'The same seeded Match must replay identically.');
            }
            $homeId = $fixture->homeClubId()->value();
            $awayId = $fixture->awayClubId()->value();
            $homeGoals = $simulation->result()->homeGoals();
            $awayGoals = $simulation->result()->awayGoals();
            if ($homeGoals + $awayGoals >= 7) { ++$totals['seven_plus_goal_matches']; }
            $totals['home_goals'] += $homeGoals;
            $totals['away_goals'] += $awayGoals;
            if ($homeGoals + $awayGoals > $totals['max_match_goals']) {
                $totals['max_match_goals'] = $homeGoals + $awayGoals;
                $totals['max_scoreline'] = $homeGoals . '-' . $awayGoals;
            }
            $totals['max_team_goals'] = max($totals['max_team_goals'], $homeGoals, $awayGoals);
            if ($homeGoals > $awayGoals) { ++$totals['home_wins']; }
            elseif ($awayGoals > $homeGoals) { ++$totals['away_wins']; }
            else { ++$totals['draws']; }
            $score = $homeGoals . '-' . $awayGoals;
            $totals['scorelines'][$score] = ($totals['scorelines'][$score] ?? 0) + 1;

            $starters = [$homeId => [], $awayId => []];
            foreach ($simulation->selections() as $selection) {
                if ($selection->status() === SelectionStatus::Starter && isset($starters[$selection->clubId()->value()], $playersById[$selection->playerId()->value()])) {
                    $starters[$selection->clubId()->value()][] = $playersById[$selection->playerId()->value()];
                }
            }
            $strength = [];
            foreach ([$homeId, $awayId] as $clubId) {
                $averageOverall = (int) floor(array_sum(array_map(static fn ($player): int => $player->overallRating(), $starters[$clubId])) / max(1, count($starters[$clubId])));
                $strength[$clubId] = (int) floor(($reputation[$clubId] + $averageOverall) / 2);
            }
            if (abs($strength[$homeId] - $strength[$awayId]) >= 8) {
                ++$totals['favoured_games'];
                $homeFavoured = $strength[$homeId] > $strength[$awayId];
                if (($homeFavoured && $homeGoals > $awayGoals) || (!$homeFavoured && $awayGoals > $homeGoals)) { ++$totals['favoured_wins']; }
                if (($homeFavoured && $homeGoals < $awayGoals) || (!$homeFavoured && $awayGoals < $homeGoals)) { ++$totals['favoured_losses']; }
            }
            if ($strength[$homeId] > $strength[$awayId]) {
                ++$totals['home_favoured'];
                if ($homeGoals > $awayGoals) { ++$totals['home_favoured_wins']; }
            }

            $teamGoals = [$homeId => 0, $awayId => 0];
            $teamAssists = [$homeId => 0, $awayId => 0];
            $teamShots = [$homeId => 0, $awayId => 0];
            $teamShotsOnTarget = [$homeId => 0, $awayId => 0];
            $teamTackles = [$homeId => 0, $awayId => 0];
            $teamInterceptions = [$homeId => 0, $awayId => 0];
            $teamBlocks = [$homeId => 0, $awayId => 0];
            foreach ($simulation->playerStats() as $stat) {
                $clubId = $stat->clubId()->value();
                self::assertArrayHasKey($clubId, $teamGoals);
                self::assertLessThanOrEqual($stat->shots(), $stat->shotsOnTarget());
                self::assertLessThanOrEqual($stat->shotsOnTarget(), $stat->goals());
                self::assertLessThanOrEqual($stat->passesAttempted(), $stat->passesCompleted());
                $teamGoals[$clubId] += $stat->goals();
                $teamAssists[$clubId] += $stat->assists();
                $teamShots[$clubId] += $stat->shots();
                $teamShotsOnTarget[$clubId] += $stat->shotsOnTarget();
                $teamTackles[$clubId] += $stat->tackles();
                $teamInterceptions[$clubId] += $stat->interceptions();
                $teamBlocks[$clubId] += $stat->blocks();
                $totals['shots'] += $stat->shots();
                $totals['shots_on_target'] += $stat->shotsOnTarget();
                $totals['saves'] += $stat->saves();
                $totals['assists'] += $stat->assists();
                $totals['tackles'] += $stat->tackles();
                $totals['interceptions'] += $stat->interceptions();
                $totals['blocks'] += $stat->blocks();
                $totals['passes_attempted'] += $stat->passesAttempted();
                $totals['passes_completed'] += $stat->passesCompleted();
                $totals['yellow_cards'] += $stat->yellowCards();
                $totals['red_cards'] += $stat->redCards();
                $totals['fouls'] += $stat->foulsCommitted();
            }
            foreach ([$homeId, $awayId] as $clubId) {
                self::assertSame($clubId === $homeId ? $homeGoals : $awayGoals, $teamGoals[$clubId]);
                self::assertLessThanOrEqual($teamGoals[$clubId], $teamAssists[$clubId]);
                self::assertLessThanOrEqual($teamShots[$clubId], $teamShotsOnTarget[$clubId]);
                self::assertGreaterThanOrEqual(7, $teamTackles[$clubId]);
                self::assertLessThanOrEqual(13, $teamTackles[$clubId]);
                self::assertGreaterThanOrEqual(4, $teamInterceptions[$clubId]);
                self::assertLessThanOrEqual(8, $teamInterceptions[$clubId]);
                self::assertGreaterThanOrEqual(1, $teamBlocks[$clubId]);
                self::assertLessThanOrEqual(3, $teamBlocks[$clubId]);
            }
            self::assertLessThanOrEqual(array_sum($teamShotsOnTarget), array_sum($teamGoals) + array_sum(array_map(static fn ($stat): int => $stat->saves(), $simulation->playerStats())));

            $scoreAtHighlight = ['home' => 0, 'away' => 0];
            $lastMinute = 0;
            $yellowSequence = [];
            foreach ($simulation->highlights() as $highlight) {
                self::assertGreaterThanOrEqual($lastMinute, $highlight->minute());
                self::assertGreaterThanOrEqual(1, $highlight->minute());
                self::assertLessThanOrEqual(90, $highlight->minute());
                $lastMinute = $highlight->minute();
                if ($highlight->type() === 'yellow_card') {
                    $yellowSequence[$highlight->playerId()?->value() . '|' . $highlight->minute()] = $highlight->sequence();
                } elseif ($highlight->type() === 'red_card') {
                    $key = $highlight->playerId()?->value() . '|' . $highlight->minute();
                    if (isset($yellowSequence[$key])) { self::assertGreaterThan($yellowSequence[$key], $highlight->sequence(), 'The yellow that causes a second-yellow dismissal must be presented first.'); }
                } elseif ($highlight->type() === 'goal') {
                    $side = (string) ($highlight->data()['side'] ?? '');
                    self::assertContains($side, ['home', 'away']);
                    ++$scoreAtHighlight[$side];
                    self::assertSame($scoreAtHighlight['home'], $highlight->data()['home_goals']);
                    self::assertSame($scoreAtHighlight['away'], $highlight->data()['away_goals']);
                }
            }
            self::assertSame(['home' => $homeGoals, 'away' => $awayGoals], $scoreAtHighlight);
        }

        $matches = count($fixtures);
        $goals = $totals['home_goals'] + $totals['away_goals'];
        $averageGoals = $goals / $matches;
        $averageShots = $totals['shots'] / $matches;
        $averageShotsOnTarget = $totals['shots_on_target'] / $matches;
        $averageSaves = $totals['saves'] / $matches;
        $averageYellow = $totals['yellow_cards'] / $matches;
        $averageRed = $totals['red_cards'] / $matches;
        $assistRate = $totals['assists'] / max(1, $goals);
        $passAccuracy = 100 * $totals['passes_completed'] / max(1, $totals['passes_attempted']);
        $averageCards = ($totals['yellow_cards'] + $totals['red_cards']) / $matches;
        $mostCommonScoreline = max($totals['scorelines']);

        if (getenv('GOAL_P5007_METRICS') === '1') {
            fwrite(STDERR, 'P5007_METRICS ' . json_encode([
                'matches' => $matches,
                'average_goals' => round($averageGoals, 3),
                'most_common_scoreline_count' => $mostCommonScoreline,
                'maximum_match_goals' => $totals['max_match_goals'],
                'maximum_scoreline' => $totals['max_scoreline'],
                'maximum_team_goals' => $totals['max_team_goals'],
                'matches_with_seven_plus_goals' => $totals['seven_plus_goal_matches'],
                'average_shots' => round($averageShots, 3),
                'average_shots_on_target' => round($averageShotsOnTarget, 3),
                'average_saves' => round($averageSaves, 3),
                'average_tackles' => round($totals['tackles'] / $matches, 3),
                'average_interceptions' => round($totals['interceptions'] / $matches, 3),
                'average_blocks' => round($totals['blocks'] / $matches, 3),
                'pass_accuracy' => round($passAccuracy, 2),
                'average_yellows' => round($averageYellow, 3),
                'average_reds' => round($averageRed, 3),
                'average_cards' => round($averageCards, 3),
                'average_assists' => round($totals['assists'] / $matches, 3),
                'assist_rate' => round($assistRate, 3),
                'home_away_draws' => [$totals['home_wins'], $totals['away_wins'], $totals['draws']],
                'scorelines' => count($totals['scorelines']),
                'favourite_games_wins_losses_upsets' => [$totals['favoured_games'], $totals['favoured_wins'], $totals['favoured_losses']],
                'sampling_seconds' => round((hrtime(true) - $samplingStarted) / 1_000_000_000, 2),
            ], JSON_THROW_ON_ERROR) . PHP_EOL);
        }

        self::assertGreaterThan(2.45, $averageGoals, 'Scoring should arise from a credible number of player-attributed attempts.');
        self::assertLessThan(3.8, $averageGoals);
        self::assertGreaterThan(20.0, $averageShots);
        self::assertLessThan(34.0, $averageShots);
        self::assertGreaterThan(7.0, $averageShotsOnTarget);
        self::assertLessThan(14.0, $averageShotsOnTarget);
        self::assertGreaterThan(3.0, $averageSaves);
        self::assertLessThan(8.5, $averageSaves);
        self::assertGreaterThan(55.0, $passAccuracy);
        self::assertLessThan(95.0, $passAccuracy);
        self::assertGreaterThan(3.5, $averageCards);
        self::assertLessThan(5.5, $averageCards);
        self::assertGreaterThan(2.0, $averageYellow);
        self::assertLessThan(6.5, $averageYellow);
        self::assertLessThan(0.22, $averageRed, 'Dismissals should be uncommon.');
        self::assertGreaterThan(0.4, $assistRate);
        self::assertLessThan(0.85, $assistRate);
        self::assertGreaterThan(20, count($totals['scorelines']), 'A full seeded season should produce varied scorelines.');
        self::assertGreaterThan($totals['away_goals'], $totals['home_goals'], 'Home advantage should influence the season aggregate.');
        self::assertGreaterThan(0, $totals['favoured_games']);
        self::assertGreaterThan($totals['favoured_losses'], $totals['favoured_wins'], 'Stronger starting elevens should win more often while still suffering credible upsets.');
        self::assertGreaterThan(0, $totals['favoured_losses']);
        self::assertLessThan(100, $mostCommonScoreline, 'No scoreline should dominate the simulated season.');
        self::assertLessThanOrEqual(11, $totals['max_match_goals'], 'A record-scale score must remain a rare, bounded outlier.');
        self::assertLessThan(20, $totals['seven_plus_goal_matches'], 'Seven-goal scorelines should remain uncommon across a full simulated season.');
        self::assertLessThanOrEqual(9, $totals['max_team_goals']);

        $completed = $services->matchModule()->service()->simulate($database, $fixtures[1]->id());
        $teamStatistics = (new MatchStoryService())->teamStatistics($database, $completed);
        self::assertSame('pass_volume', $teamStatistics['possession_basis']);
        self::assertSame(100, $teamStatistics['home']['possession'] + $teamStatistics['away']['possession']);
        self::assertGreaterThan(0, $teamStatistics['home']['passes_attempted'] + $teamStatistics['away']['passes_attempted']);

        self::assertFalse((new MatchStoryService())->teamStatistics($database, $fixtures[2])['available'], 'Unplayed Matches must not present a fabricated possession split.');
        self::assertFalse((new MatchStoryService())->teamLineups($database, $fixtures[2])['available'], 'Unplayed Matches must not present a fabricated Matchday XI.');
    }

    private function fingerprint(object $simulation): array
    {
        return [
            'result' => $simulation->result()->toArray(),
            'stats' => array_map(static fn ($stat): array => $stat->toArray(), $simulation->playerStats()),
            'highlights' => array_map(static fn ($highlight): array => $highlight->toArray(), $simulation->highlights()),
        ];
    }
}
