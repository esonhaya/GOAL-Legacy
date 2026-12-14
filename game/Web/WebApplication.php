<?php

declare(strict_types=1);

namespace Goal\Legacy\Web;

use Goal\Legacy\Core\Bootstrap\CoreServices;
use Goal\Legacy\Core\Persistence\DatabaseInterface;
use Goal\Legacy\Core\Persistence\PersistenceException;
use Goal\Legacy\Core\Persistence\SaveMetadata;
use Goal\Legacy\Core\Persistence\SaveDeletionException;
use Goal\Legacy\Core\Persistence\SaveStore;
use Goal\Legacy\Core\Persistence\SqlProfiler;
use Goal\Legacy\Core\Persistence\StorageMaintenanceException;
use Goal\Legacy\Core\Persistence\UnsupportedSaveVersionException;
use Goal\Legacy\Core\Simulation\SimulationMutation;
use Goal\Legacy\Core\Simulation\SimulationPermission;
use Goal\Legacy\Core\Simulation\SimulationToolkit;
use Goal\Legacy\Devtools\BufferedConsoleOutput;
use Goal\Legacy\Devtools\Commands\CareerContinueCommand;
use Goal\Legacy\Devtools\Presentation\CareerPresentationService;
use Goal\Legacy\Devtools\Presentation\CareerLabels;
use Goal\Legacy\Devtools\Presentation\CompetitionLeaderboardProjection;
use Goal\Legacy\Modules\Competition\Persistence\CompetitionRepository;
use Goal\Legacy\Modules\Competition\Domain\CompetitionType;
use Goal\Legacy\Modules\Match\Domain\GameMatch;
use Goal\Legacy\Modules\Match\Domain\MatchStatus;
use Goal\Legacy\Modules\Match\Persistence\MatchRepository;
use Goal\Legacy\Modules\Player\Avatar\AvatarCatalog;
use Goal\Legacy\Modules\Player\Avatar\PlayerAppearanceService;
use Goal\Legacy\Modules\Player\Avatar\PortraitContext;
use Goal\Legacy\Modules\Player\Avatar\PortraitRenderer;
use Goal\Legacy\Modules\Player\Domain\CareerPriority;
use Goal\Legacy\Modules\Player\Domain\CareerStartRequest;
use Goal\Legacy\Modules\Player\Domain\PlayerAppearance;
use Goal\Legacy\Modules\Player\Domain\TrainingFocus;
use Goal\Legacy\Modules\Player\Domain\PlayerPosition;
use Goal\Legacy\Modules\Player\Domain\PlayerFoot;
use Goal\Legacy\Modules\Player\OnPitchRoleService;
use Goal\Legacy\Modules\Player\Finance\LifestyleCatalog;
use Goal\Legacy\Modules\Player\Persistence\CareerPlayerRepository;
use Goal\Legacy\Modules\Player\Persistence\CareerOpportunityRepository;
use Goal\Legacy\Modules\Player\Persistence\PlayerRepository;
use Goal\Legacy\Modules\World\Persistence\PlayerSeasonStatisticsRepository;
use Goal\Legacy\Modules\World\Domain\SeasonId;
use Goal\Legacy\Modules\World\Domain\SimulationDate;
use Goal\Legacy\Modules\Nation\Persistence\NationRepository;
use Goal\Legacy\Modules\Match\Persistence\MatchSelectionRepository;
use Goal\Legacy\Devtools\Simulation\GoalSimulationAdapter;
use RuntimeException;

/** Server-rendered graphical adapter around the existing career services. */
final class WebApplication
{
    private const DRAFT = 'goal_legacy_new_career';

    public function __construct(
        private readonly CoreServices $services,
        private readonly string $projectRoot,
        private readonly ?SaveStore $saveStore = null,
        private readonly ?SqlProfiler $sqlProfiler = null,
    ) {
    }

    /** @param array<string,mixed> $query @param array<string,mixed> $post @param array<string,mixed> $session @return array{status:int,headers:array<string,string>,body:string} */
    public function handle(string $method, string $path, array $query, array $post, array &$session): array
    {
        try {
            if ($path === '/portrait') {
                return $this->portrait($query, $session);
            }
            if ($method === 'POST') {
                return $this->post($post, $query, $session);
            }

            return $this->get($query, $session);
        } catch (\Throwable $exception) {
            return $this->html('GOAL: Legacy — Error', $this->errorPage($this->friendlyError($exception)), null, '', 500, $session);
        }
    }

    /** @param array<string,mixed> $query @param array<string,mixed> $session */
    private function get(array $query, array &$session): array
    {
        $page = (string) ($query['page'] ?? 'menu');
        if ($page === 'action') { return $this->redirect(WebView::url('menu')); }
        if ($page === 'menu') { return $this->html('Main Menu', $this->mainMenu($session), null, '', 200, $session); }
        if ($page === 'new') { return $this->newCareer((string) ($query['step'] ?? 'identity'), $session); }
        if ($page === 'portrait') { return $this->portrait($query, $session); }
        $saveId = $this->saveId($query['save'] ?? null);
        if ($saveId === null) { return $this->redirect(WebView::url('menu')); }
        if (!$this->saveStore()->exists($saveId)) {
            $session['web_flash'] = 'That saved career could not be found.';
            return $this->redirect(WebView::url('menu'));
        }
        $metadata = $this->saveStore()->open($saveId);
        if (!$this->canAccessSave($metadata, $session)) {
            $session['web_flash'] = 'That saved career is not available to this account.';
            return $this->redirect(WebView::url('menu'));
        }

        if ($page === 'developer' && !WebAccessContext::fromSession($session)->isDeveloper()) {
            return $this->html('Developer Console', $this->errorPage('Developer Console access is restricted.'), null, '', 403, $session);
        }
        $access = WebAccessContext::fromSession($session);
        if ($page === 'sandbox' && !$access->canSandbox()) {
            return $this->html('Sandbox', $this->errorPage('Premium Sandbox access is not enabled for this account.'), null, '', 403, $session);
        }
        return match ($page) {
            'delete' => $this->deleteConfirmation($saveId, $metadata, $session),
            'home' => $this->home($saveId, $session),
            'career' => $this->career($saveId, $session),
            'season-review' => $this->seasonReview($saveId, isset($query['season']) ? (string) $query['season'] : null, $session),
            'legacy' => $this->legacy($saveId, $session),
            'trophies' => $this->trophyRoom($saveId, $session),
            'market' => $this->market($saveId, $session),
            'appearance' => $this->existingAppearance($saveId, $session),
            'squad' => $this->squad($saveId, $session, isset($query['club']) ? (string) $query['club'] : null),
            'profile' => $this->profile($saveId, (string) ($query['player'] ?? ''), $session),
            'relationships' => $this->relationships($saveId, $session),
            'pulse' => $this->pulse($saveId, $session),
            'world' => $this->world($saveId, $session),
            'international' => $this->international($saveId, $session),
            'national-team' => $this->nationalTeam($saveId, (string) ($query['team'] ?? ''), $session),
            'competition' => $this->competition($saveId, (string) ($query['competition'] ?? ''), $session),
            'club' => $this->club($saveId, (string) ($query['club'] ?? ''), $session),
            'news' => $this->news($saveId, $session),
            'training' => $this->training($saveId, $session),
            'finances' => $this->finances($saveId, $session),
            'lifestyle' => $this->lifestyle($saveId, $session),
            'event' => $this->event($saveId, $session),
            'decision' => $this->decision($saveId, $session),
            'matchday' => $this->matchday($saveId, (string) ($query['match'] ?? ''), $session),
            'developer' => $this->developerConsole($saveId, $session),
            'sandbox' => $this->sandbox($saveId, $session),
            default => $this->html('Not found', $this->errorPage('That page is not available.'), $saveId, '', 404, $session),
        };
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $query @param array<string,mixed> $session */
    private function post(array $post, array $query, array &$session): array
    {
        $action = (string) ($post['action'] ?? '');
        try {
            $draftAction = in_array($action, ['new_identity', 'new_body', 'new_appearance', 'new_profile', 'new_youth_view', 'select_club', 'save_exit'], true);
            if (!$draftAction && array_key_exists('save', $post)) {
                $saveId = $this->saveId($post['save']);
                if ($saveId === null || !$this->saveStore()->exists($saveId) || !$this->canAccessSave($this->saveStore()->open($saveId), $session)) {
                    $session['web_flash'] = 'That saved career is not available to this account.';
                    return $this->redirect(WebView::url('menu'));
                }
            }
            return match ($action) {
                'new_identity' => $this->postIdentity($post, $session),
                'new_body' => $this->postBody($post, $session),
                'new_appearance' => $this->postAppearance($post, $session),
                'new_profile' => $this->postProfile($post, $session),
                'new_youth_view' => $this->enterYouthCamp($post, $session),
                'select_club' => $this->selectClub($post, $session),
                'set_training' => $this->setTraining($post, $session),
                'set_position_focus' => $this->setPositionFocus($post, $session),
                'cancel_position_focus' => $this->cancelPositionFocus($post, $session),
                'change_primary_position' => $this->changePrimaryPosition($post, $session),
                'set_on_pitch_role' => $this->setOnPitchRole($post, $session),
                'set_priority' => $this->setPriority($post, $session),
                'purchase_lifestyle' => $this->purchaseLifestyle($post, $session),
                'activate_lifestyle' => $this->activateLifestyle($post, $session),
                'continue' => $this->continueCareer($post, $session),
                'advance_match' => $this->advanceMatch($post, $session),
                'save_exit' => $this->saveExit($session),
                'delete_save' => $this->deleteSave($post, $session),
                'optimize_storage' => $this->optimizeStorage($post, $session),
                'resolve_event' => $this->resolveEvent($post, $session),
                'resolve_decision' => $this->resolveDecision($post, $session),
                'counter_contract' => $this->counterContract($post, $session),
                'request_transfer' => $this->transferRequest($post, $session, false),
                'withdraw_transfer' => $this->transferRequest($post, $session, true),
                'accept_transfer_offer' => $this->acceptTransferOffer($post, $session),
                'resolve_pulse' => $this->resolvePulse($post, $session),
                'developer_diagnostics' => $this->developerDiagnostics($post, $session),
                'developer_match' => $this->developerMatch($post, $session),
                'developer_scenario' => $this->developerScenario($post, $session),
                'sandbox_mutate' => $this->sandboxMutate($post, $session),
                'sandbox_clone' => $this->sandboxClone($post, $session),
                'sandbox_restore' => $this->sandboxRestore($post, $session),
                default => throw new RuntimeException('That action is not available.'),
            };
        } catch (\Throwable $exception) {
            $saveId = $this->saveId($post['save'] ?? null);
            if ($action === 'new_identity' || $action === 'new_body' || $action === 'new_appearance' || $action === 'new_profile') {
                $session['web_flash'] = $this->actionError($exception);
                $step = $action === 'new_identity' ? 'identity' : ($action === 'new_body' ? 'body' : ($action === 'new_appearance' ? 'appearance' : 'profile'));
                return $this->redirect(WebView::url('new', ['step' => $step]));
            }
            $session['web_flash'] = $this->actionError($exception);
            if ($saveId !== null && $this->saveStore()->exists($saveId) && str_starts_with($action, 'sandbox')) {
                return $this->redirect(WebView::url('sandbox', ['save' => $saveId]));
            }
            return $this->redirect($saveId === null || !$this->saveStore()->exists($saveId) ? WebView::url('menu') : WebView::url('home', ['save' => $saveId]));
        }
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function postIdentity(array $post, array &$session): array
    {
        if (!$this->consumeToken($session, 'new_identity', (string) ($post['token'] ?? ''))) { throw new RuntimeException('That identity form is no longer available.'); }
        $save = trim((string) ($post['save'] ?? ''));
        $name = trim((string) ($post['name'] ?? ''));
        $nation = trim((string) ($post['nation'] ?? ''));
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $save) !== 1) { throw new RuntimeException('Choose a save name using letters, numbers, hyphens, or underscores.'); }
        if ($this->saveStore()->exists($save)) { throw new RuntimeException('That save name is already in use.'); }
        if ($name === '' || strlen($name) > 80) { throw new RuntimeException('Enter a player name between 1 and 80 characters.'); }
        if ($this->services->nationModule()->service()->loadSelected() === []) { throw new RuntimeException('No Nations are available for a new career.'); }
        $valid = array_map(static fn ($item): string => $item->id()->value(), $this->services->nationModule()->service()->loadSelected());
        if (!in_array($nation, $valid, true)) { throw new RuntimeException('Choose a listed nationality.'); }
        $session[self::DRAFT] = ['save' => $save, 'name' => $name, 'nation' => $nation];
        $this->ensureDraftAppearance($session);

        return $this->redirect(WebView::url('new', ['step' => 'body']));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function postBody(array $post, array &$session): array
    {
        if (!$this->consumeToken($session, 'new_body', (string) ($post['token'] ?? ''))) { throw new RuntimeException('That physical profile form is no longer available.'); }
        $draft = $this->draft($session);
        $height = filter_var($post['height'] ?? null, FILTER_VALIDATE_INT);
        $weight = filter_var($post['weight'] ?? null, FILTER_VALIDATE_INT);
        if ($height === false || $height < 120 || $height > 250) { throw new RuntimeException('Height must be between 120 and 250 cm.'); }
        if ($weight === false || $weight < 30 || $weight > 200) { throw new RuntimeException('Weight must be between 30 and 200 kg.'); }
        $draft['height'] = (int) $height;
        $draft['weight'] = (int) $weight;
        $session[self::DRAFT] = $draft;

        return $this->redirect(WebView::url('new', ['step' => 'appearance']));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function postAppearance(array $post, array &$session): array
    {
        $draft = $this->draft($session);
        $this->ensureDraftAppearance($session);
        $mode = (string) ($post['mode'] ?? 'save');
        $catalog = new AvatarCatalog();
        $existingSave = $this->saveId($post['edit_save'] ?? ($draft['existing_save'] ?? null));
        $tokenKey = $existingSave === null ? 'new_appearance' : 'appearance_' . $existingSave;
        if (!$this->consumeToken($session, $tokenKey, (string) ($post['token'] ?? ''))) { throw new RuntimeException('That appearance form is no longer available.'); }
        if ($mode === 'preset') {
            $preset = $catalog->preset((string) ($post['preset'] ?? ''));
            if ($preset === null || !is_array($preset['appearance'] ?? null)) { throw new RuntimeException('That Avatar preset is unavailable.'); }
            $draft['appearance'] = $preset['appearance'];
        } elseif ($mode === 'randomize') {
            $draft['appearance'] = $this->randomAppearance($catalog);
        } elseif ($mode === 'category') {
            $field = (string) ($post['category'] ?? '');
            $draft['appearance'] = array_replace((array) $draft['appearance'], [$field => $this->randomAppearanceField($catalog, $field)]);
        } elseif ($mode === 'reset') {
            $draft['appearance'] = (array) (($catalog->presets()[0] ?? [])['appearance'] ?? []);
        } else {
            $draft['appearance'] = $this->validatedAppearance($post, $catalog)->toArray();
        }
        if ($mode === 'save' && $existingSave !== null) {
            $database = $this->database($existingSave);
            $career = (new CareerPlayerRepository($database))->get($existingSave);
            (new PlayerAppearanceService())->save($database, (new PlayerRepository($database))->get($career->playerId()), PlayerAppearance::fromArray($draft['appearance']));
            unset($session[self::DRAFT]);
            $session['web_flash'] = 'Appearance saved.';
            return $this->redirect(WebView::url('home', ['save' => $existingSave]));
        }
        $session[self::DRAFT] = $draft;

        return $this->redirect($existingSave === null
            ? WebView::url('new', ['step' => $mode === 'save' ? 'profile' : 'appearance'])
            : WebView::url('appearance', ['save' => $existingSave]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function postProfile(array $post, array &$session): array
    {
        if (!$this->consumeToken($session, 'new_profile', (string) ($post['token'] ?? ''))) { throw new RuntimeException('That football profile form is no longer available.'); }
        $draft = $this->draft($session);
        $position = trim((string) ($post['position'] ?? ''));
        $archetype = trim((string) ($post['archetype'] ?? ''));
        $preferredFoot = PlayerFoot::fromInput((string) ($post['preferred_foot'] ?? 'right'));
        $seed = filter_var($post['seed'] ?? null, FILTER_VALIDATE_INT);
        if ($position === '' || $archetype === '' || $seed === false || $seed < 0) { throw new RuntimeException('Complete the football profile with a position, archetype, and non-negative seed.'); }
        $request = $this->careerRequest($draft, $position, $archetype, (int) $seed, $preferredFoot->value);
        $preview = (new WebCareerStartWorkflow($this->services, $this->projectRoot))->preview($request);
        $draft['position'] = $position;
        $draft['archetype'] = $archetype;
        $draft['seed'] = (int) $seed;
        $draft['preferred_foot'] = $preferredFoot->value;
        $draft['player'] = $preview['player']->toArray();
        $draft['opportunities'] = $preview['opportunities'];
        $session[self::DRAFT] = $draft;

        return $this->redirect(WebView::url('new', ['step' => 'review']));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function selectClub(array $post, array &$session): array
    {
        $draft = $this->draft($session);
        $clubId = trim((string) ($post['club'] ?? ''));
        $token = (string) ($post['token'] ?? '');
        if (!$this->consumeToken($session, 'new_career', $token)) { throw new RuntimeException('That Club selection has already been submitted.'); }
        if (!isset($draft['player'], $draft['opportunities'])) { throw new RuntimeException('Return to Youth Camp before selecting a Club.'); }
        $request = $this->careerRequest($draft, (string) $draft['position'], (string) $draft['archetype'], (int) $draft['seed']);
        $appearance = PlayerAppearance::fromArray((array) ($draft['appearance'] ?? []));
        $accountId = WebAccessContext::fromSession($session)->accountId();
        (new WebCareerStartWorkflow($this->services, $this->projectRoot))->create($request, $clubId, $appearance, is_array($draft['opportunities'] ?? null) ? $draft['opportunities'] : null, $accountId === 'anonymous' ? null : $accountId);
        unset($session[self::DRAFT]);
        $session['web_flash'] = 'Career started. Your first Season is ready.';

        return $this->redirect(WebView::url('home', ['save' => $request->careerId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function enterYouthCamp(array $post, array &$session): array
    {
        if (!$this->consumeToken($session, 'new_youth_view', (string) ($post['token'] ?? ''))) { throw new RuntimeException('That Youth Camp entry is no longer available.'); }

        return $this->redirect(WebView::url('new', ['step' => 'youth']));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function setTraining(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        if (!$this->consumeToken($session, 'set_training_' . $saveId, (string) ($post['token'] ?? ''))) { throw new RuntimeException('That training focus action is no longer available.'); }
        $database = $this->database($saveId);
        $summary = $this->snapshot($saveId, $database);
        $focus = TrainingFocus::fromInput((string) ($post['focus'] ?? 'balanced'));
        $this->services->playerModule()->service()->careerExperienceService()->setTrainingFocus($database, (string) $summary['summary']['player']['id'], $focus, $summary['date']);
        $session['web_flash'] = 'Training focus updated.';

        return $this->redirect(WebView::url('training', ['save' => $saveId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function setPositionFocus(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        $position = (string) ($post['position'] ?? '');
        if (!$this->consumeToken($session, 'set_position_focus_' . $saveId . '_' . $position, (string) ($post['token'] ?? ''))) { throw new RuntimeException('That position-development action is no longer available.'); }
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $this->services->playerModule()->service()->positionDevelopmentService()->setFocus($database, (string) $snapshot['summary']['player']['id'], $position, $snapshot['date']);
        $session['web_flash'] = 'Position development focus updated.';

        return $this->redirect(WebView::url('training', ['save' => $saveId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function cancelPositionFocus(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        if (!$this->consumeToken($session, 'cancel_position_focus_' . $saveId, (string) ($post['token'] ?? ''))) { throw new RuntimeException('That position-development action is no longer available.'); }
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $this->services->playerModule()->service()->positionDevelopmentService()->cancelFocus($database, (string) $snapshot['summary']['player']['id'], $snapshot['date']);
        $session['web_flash'] = 'Position development focus cancelled.';

        return $this->redirect(WebView::url('training', ['save' => $saveId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function changePrimaryPosition(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        $position = (string) ($post['position'] ?? '');
        if (!$this->consumeToken($session, 'change_primary_position_' . $saveId . '_' . $position, (string) ($post['token'] ?? ''))) { throw new RuntimeException('That primary-position action is no longer available.'); }
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $this->services->playerModule()->service()->positionDevelopmentService()->changePrimary($database, (string) $snapshot['summary']['player']['id'], $position, $snapshot['date']);
        $session['web_flash'] = 'Primary position changed. Future selection and career context now use the new position.';

        return $this->redirect(WebView::url('profile', ['save' => $saveId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function setOnPitchRole(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        $matchId = trim((string) ($post['match'] ?? ''));
        if (!$this->consumeToken($session, 'set_on_pitch_role_' . $saveId, (string) ($post['token'] ?? ''))) { throw new RuntimeException('That on-pitch role action is no longer available.'); }
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        if ($matchId !== '') {
            $nextMatch = $snapshot['summary']['next_scheduled_match'] ?? null;
            if (!is_array($nextMatch) || (string) ($nextMatch['match_id'] ?? '') !== $matchId) {
                throw new RuntimeException('Role preferences can only be changed before the next controlled Match.');
            }
        }
        (new OnPitchRoleService())->setPreferredRole($database, (string) $snapshot['summary']['player']['id'], (string) ($post['role'] ?? ''));
        $session['web_flash'] = 'On-pitch role preference updated. It changes action tendencies only while you are playing.';

        return $this->redirect($matchId === ''
            ? WebView::url('profile', ['save' => $saveId])
            : WebView::url('matchday', ['save' => $saveId, 'match' => $matchId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function setPriority(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        if (!$this->consumeToken($session, 'set_priority_' . $saveId, (string) ($post['token'] ?? ''))) { throw new RuntimeException('That Career priority action is no longer available.'); }
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $priority = CareerPriority::fromInput((string) ($post['priority'] ?? 'balanced'));
        $this->services->playerModule()->service()->careerExperienceService()->setPriority($database, (string) $snapshot['summary']['player']['id'], $priority, $snapshot['date']);
        $session['web_flash'] = 'Career priority updated.';

        return $this->redirect(WebView::url('training', ['save' => $saveId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function purchaseLifestyle(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        if (!$this->consumeToken($session, 'purchase_' . $saveId, (string) ($post['token'] ?? ''))) {
            throw new RuntimeException('That purchase action has already been handled.');
        }
        if ((string) ($post['confirm'] ?? '') !== '1') {
            throw new RuntimeException('Confirm the purchase before continuing.');
        }
        $database = $this->database($saveId);
        $career = (new CareerPlayerRepository($database))->get($saveId);
        $worldService = $this->services->worldModule()->service();
        $world = $worldService->load($database, $saveId);
        $itemId = trim((string) ($post['item'] ?? ''));
        $result = $this->services->playerFinanceService()->purchase($database, $career->playerId(), $itemId, $world->currentDate($worldService->calendar()));
        $item = LifestyleCatalog::find($itemId);
        $session['web_flash'] = sprintf('%s purchased for %s. Balance: %s.', $item['label'] ?? 'Item', $this->money((int) ($result['price'] ?? 0)), $this->money((int) ($result['balance'] ?? 0)));

        return $this->redirect(WebView::url('lifestyle', ['save' => $saveId]));
    }

    private function activateLifestyle(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        $itemId = trim((string) ($post['item'] ?? ''));
        if (!$this->consumeToken($session, 'activate_' . $saveId . '_' . $itemId, (string) ($post['token'] ?? ''))) {
            throw new RuntimeException('That lifestyle change has already been handled.');
        }
        $database = $this->database($saveId);
        $career = (new CareerPlayerRepository($database))->get($saveId);
        $this->services->playerFinanceService()->activate($database, $career->playerId(), $itemId);
        $item = LifestyleCatalog::find($itemId);
        $session['web_flash'] = sprintf('%s is now your active %s.', $item['label'] ?? 'Lifestyle item', strtolower((string) ($item['category'] ?? 'lifestyle')));

        return $this->redirect(WebView::url('lifestyle', ['save' => $saveId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function continueCareer(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        if (!$this->consumeToken($session, 'continue_' . $saveId, (string) ($post['token'] ?? ''))) {
            $session['web_flash'] = 'That Continue action has already been handled.';
            return $this->redirect(WebView::url('home', ['save' => $saveId]));
        }
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        if (($snapshot['summary']['pending_decisions'] ?? []) !== []) { return $this->redirect(WebView::url('decision', ['save' => $saveId])); }
        $careerId = (new CareerPlayerRepository($database))->get($saveId)->playerId()->value();
        if ($this->services->playerModule()->service()->careerExperienceService()->pendingEvent($database, $careerId) !== null) {
            return $this->redirect(WebView::url('event', ['save' => $saveId]));
        }
        $next = $snapshot['summary']['next_scheduled_match'] ?? null;
        if (is_array($next) && isset($next['match_id'])) {
            return $this->redirect(WebView::url('matchday', ['save' => $saveId, 'match' => (string) $next['match_id']]));
        }
        $output = new BufferedConsoleOutput();
        (new CareerContinueCommand($this->services, $this->saveStore(), $this->sqlProfiler))->execute([$saveId], $output);
        $snapshot = $this->snapshot($saveId, $database);
        if (($snapshot['summary']['pending_decisions'] ?? []) !== []) { return $this->redirect(WebView::url('decision', ['save' => $saveId])); }
        $careerId = (new CareerPlayerRepository($database))->get($saveId)->playerId()->value();
        if ($this->services->playerModule()->service()->careerExperienceService()->pendingEvent($database, $careerId) !== null) {
            return $this->redirect(WebView::url('event', ['save' => $saveId]));
        }
        $match = $this->latestControlledMatch($database, $snapshot['summary'], $snapshot['date']);
        if ($match !== null) {
            return $this->redirect(WebView::url('matchday', ['save' => $saveId, 'match' => $match->id()->value()]));
        }
        $session['web_flash'] = $output->messages()[0] ?? 'Career updated.';

        return $this->redirect(WebView::url('home', ['save' => $saveId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function advanceMatch(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        $matchId = trim((string) ($post['match'] ?? ''));
        if ($matchId === '' || strlen($matchId) > 128 || !$this->consumeToken($session, 'advance_match_' . $saveId . '_' . $matchId, (string) ($post['token'] ?? ''))) {
            throw new RuntimeException('That Match advance action is no longer available.');
        }
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $next = $snapshot['summary']['next_scheduled_match'] ?? null;
        if (!is_array($next) || (string) ($next['match_id'] ?? '') !== $matchId) {
            throw new RuntimeException('That Match is no longer the next controlled fixture.');
        }
        try {
            $match = (new MatchRepository($database))->get($matchId);
        } catch (\Throwable) {
            throw new RuntimeException('That Match is no longer available in this Career.');
        }
        if ($match->status() !== MatchStatus::Scheduled) {
            throw new RuntimeException('That Match has already been resolved.');
        }
        $output = new BufferedConsoleOutput();
        (new CareerContinueCommand($this->services, $this->saveStore(), $this->sqlProfiler))->execute([$saveId, $matchId], $output);

        return $this->redirect(WebView::url('matchday', ['save' => $saveId, 'match' => $matchId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function resolvePulse(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        $sourceKey = trim((string) ($post['source_key'] ?? ''));
        if ($sourceKey === '' || !$this->consumeToken($session, 'pulse_' . $saveId . '_' . $sourceKey, (string) ($post['token'] ?? ''))) {
            throw new RuntimeException('That Pulse response has already been handled.');
        }
        $database = $this->database($saveId);
        $worldService = $this->services->worldModule()->service();
        $world = $worldService->load($database, $saveId);
        $career = (new CareerPlayerRepository($database))->get($saveId);
        $choice = trim((string) ($post['choice'] ?? ''));
        if ($choice === '' || !$this->services->playerModule()->service()->pulseService()->respond($database, $career->playerId(), $sourceKey, $choice, $world->currentDate($worldService->calendar()))) {
            throw new RuntimeException('That Pulse response is no longer available.');
        }
        $session['web_flash'] = 'Your response is now on Pulse.';

        return $this->redirect(WebView::url('pulse', ['save' => $saveId]));
    }

    /** Saving is already transactional; this action closes the player session cleanly. */
    private function saveExit(array &$session): array
    {
        unset($session[self::DRAFT], $session['web_tokens']);
        $session['web_flash'] = 'Career saved. Choose Load Career to continue.';

        return $this->redirect(WebView::url('menu'));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function deleteSave(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        if (!$this->consumeToken($session, 'delete_save_' . $saveId, (string) ($post['token'] ?? ''))) {
            throw new RuntimeException('That deletion confirmation has expired.');
        }
        if ((string) ($post['confirm'] ?? '') !== '1') {
            throw new RuntimeException('Confirm the irreversible Career deletion before continuing.');
        }
        $metadata = $this->saveStore()->open($saveId);
        if (!$this->canAccessSave($metadata, $session)) {
            throw new RuntimeException('That saved career is not available to this account.');
        }
        $this->saveStore()->delete($saveId);
        unset($session['web_tokens']['delete_save_' . $saveId], $session['web_tokens']['optimize_storage_' . $saveId]);
        $session['web_flash'] = $metadata->isSandbox() ? 'Sandbox deleted.' : 'Career deleted.';

        return $this->redirect(WebView::url('menu'));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function optimizeStorage(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        if (!$this->consumeToken($session, 'optimize_storage_' . $saveId, (string) ($post['token'] ?? ''))) {
            throw new RuntimeException('That storage maintenance action has expired.');
        }
        $this->saveStore()->compact($saveId, fn (DatabaseInterface $database): array => $this->storageSemanticCheckpoint($saveId, $database));
        $session['web_flash'] = 'Storage optimization completed. Career progress was unchanged.';

        return $this->redirect(WebView::url('menu'));
    }

    /** @return array<string,mixed> */
    private function storageSemanticCheckpoint(string $saveId, DatabaseInterface $database): array
    {
        foreach (['career_player_references', 'player_records', 'world_records', 'season_records'] as $table) {
            if (!$this->tableExists($database, $table)) {
                return ['metadata' => $this->saveStore()->open($saveId)->toArray(), 'state_scope' => 'metadata_only'];
            }
        }
        $snapshot = $this->snapshot($saveId, $database);
        $summary = (array) ($snapshot['summary'] ?? []);

        return [
            'controlled_player' => (array) ($summary['player'] ?? []),
            'club' => $summary['current_club'] ?? null,
            'contract' => $summary['current_contract'] ?? null,
            'loan' => $summary['active_loan'] ?? null,
            'role' => $summary['current_role'] ?? ($summary['squad_role'] ?? null),
            'availability' => $summary['availability'] ?? null,
            'season' => $summary['current_season_id'] ?? null,
            'date' => isset($snapshot['date']) && $snapshot['date'] instanceof SimulationDate ? $snapshot['date']->toIsoString() : null,
            'career_history' => [
                'life' => $summary['career_life_history'] ?? [],
                'movement' => $summary['movement_history'] ?? [],
                'development' => $summary['recent_development'] ?? [],
                'roles' => $summary['role_history'] ?? [],
                'stats' => $summary['career_stats'] ?? [],
            ],
        ];
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function resolveEvent(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        if (!$this->consumeToken($session, 'event_' . $saveId, (string) ($post['token'] ?? ''))) { throw new RuntimeException('That event choice has already been submitted.'); }
        $database = $this->database($saveId);
        $career = (new CareerPlayerRepository($database))->get($saveId);
        $worldService = $this->services->worldModule()->service();
        $world = $worldService->load($database, $saveId);
        $choice = filter_var($post['choice'] ?? null, FILTER_VALIDATE_INT);
        if ($choice === false) { throw new RuntimeException('Choose one of the listed event options.'); }
        $resolved = $this->services->playerModule()->service()->careerExperienceService()->resolve($database, (string) ($post['event_id'] ?? ''), (int) $choice, $world->currentDate($worldService->calendar()));
        $session['web_flash'] = (string) (($resolved->consequence()['history'] ?? 'Career event resolved.'));

        return $this->redirect(WebView::url('home', ['save' => $saveId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function resolveDecision(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        if (!$this->consumeToken($session, 'decision_' . $saveId, (string) ($post['token'] ?? ''))) { throw new RuntimeException('That decision has already been submitted.'); }
        $database = $this->database($saveId);
        $career = (new CareerPlayerRepository($database))->get($saveId);
        $worldService = $this->services->worldModule()->service();
        $world = $worldService->load($database, $saveId);
        $date = $world->currentDate($worldService->calendar());
        $opportunity = (new CareerOpportunityRepository($database))->openForPlayer($career->playerId(), $date)[0] ?? null;
        if ($opportunity === null) { throw new RuntimeException('There is no open Career decision.'); }
        $choice = filter_var($post['choice'] ?? null, FILTER_VALIDATE_INT);
        $selected = $choice === false ? null : ($opportunity->context()['options'][(int) $choice - 1] ?? null);
        if (!is_array($selected) || !isset($selected['id'])) { throw new RuntimeException('Choose one of the listed decision options.'); }
        $movement = $this->services->transferModule()->service()->careerMovement();
        $resolved = null;
        $kind = $opportunity->context()['decision_kind'] ?? $opportunity->type()->value;
        if ($kind === 'controlled_transfer') {
            $resolved = $movement->resolveTransferDecision($database, $opportunity->id(), (string) $selected['id'], $date);
        } elseif ($kind === 'controlled_loan') {
            $resolved = $movement->resolveLoanDecision($database, $opportunity->id(), (string) $selected['id'], $date);
        } elseif ($kind === 'contract_boundary' || $opportunity->type()->value === 'contract_renewal') {
            $resolved = $movement->resolveContractDecision($database, $opportunity->id(), (string) $selected['id'], $date);
        } elseif ($kind === 'retirement' || $opportunity->type()->value === 'retirement') {
            $resolved = $this->services->playerModule()->service()->lifecycleService()->resolveRetirementDecision($database, $opportunity->id(), (string) $selected['id'], $date);
        } else { throw new RuntimeException('This Career decision has no player-facing resolver.'); }
        $session['web_flash'] = $resolved === null
            ? 'Career decision resolved.'
            : (new CareerPresentationService($this->services))->decisionOutcome($resolved->toArray());

        return $this->redirect(WebView::url('home', ['save' => $saveId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function counterContract(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        $opportunityId = trim((string) ($post['opportunity_id'] ?? ''));
        $optionId = trim((string) ($post['option_id'] ?? ''));
        $tokenKey = 'counter_decision_' . $saveId . '_' . $opportunityId . '_' . $optionId;
        if ($opportunityId === '' || $optionId === '' || !$this->consumeToken($session, $tokenKey, (string) ($post['token'] ?? ''))) {
            throw new RuntimeException('That counterproposal has already been submitted.');
        }
        $database = $this->database($saveId);
        $worldService = $this->services->worldModule()->service();
        $world = $worldService->load($database, $saveId);
        $updated = $this->services->transferModule()->service()->careerMovement()->counterContractDecision($database, $opportunityId, $optionId, $world->currentDate($worldService->calendar()));
        $response = (string) ($updated->context()['counter_response'] ?? 'rejected');
        $session['web_flash'] = $response === 'accepted'
            ? 'The Club accepted your modest wage counter. Review the revised terms before signing.'
            : 'The Club declined your counter. The original offer remains available.';

        return $this->redirect(WebView::url('decision', ['save' => $saveId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function transferRequest(array $post, array &$session, bool $withdraw): array
    {
        $saveId = $this->requiredSave($post);
        $tokenKey = ($withdraw ? 'withdraw_transfer_' : 'request_transfer_') . $saveId;
        if (!$this->consumeToken($session, $tokenKey, (string) ($post['token'] ?? ''))) {
            throw new RuntimeException('That transfer action has already been handled.');
        }
        if (!$withdraw && (string) ($post['confirm'] ?? '') !== '1') { throw new RuntimeException('Confirm the transfer request before submitting it.'); }
        $database = $this->database($saveId);
        $worldService = $this->services->worldModule()->service();
        $world = $worldService->load($database, $saveId);
        $career = (new CareerPlayerRepository($database))->get($saveId);
        $movement = $this->services->transferModule()->service()->careerMovement();
        if ($withdraw) {
            $movement->withdrawTransferRequest($database, $career->playerId(), $world->currentDate($worldService->calendar()));
            $session['web_flash'] = 'Transfer request withdrawn.';
        } else {
            $movement->requestTransfer($database, $career->playerId(), $worldService->seasonRepository($database)->get($world->currentSeasonId()), $world->currentDate($worldService->calendar()));
            $session['web_flash'] = 'Transfer request submitted.';
        }

        return $this->redirect(WebView::url('home', ['save' => $saveId]));
    }

    /** @param array<string,mixed> $post @param array<string,mixed> $session */
    private function acceptTransferOffer(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        if (!$this->consumeToken($session, 'offer_' . $saveId . '_' . (string) ($post['offer_id'] ?? ''), (string) ($post['token'] ?? ''))) {
            throw new RuntimeException('That transfer offer has already been handled.');
        }
        $database = $this->database($saveId);
        $worldService = $this->services->worldModule()->service();
        $world = $worldService->load($database, $saveId);
        $resolved = $this->services->transferModule()->service()->careerMovement()->accept($database, (string) ($post['offer_id'] ?? ''), $world->currentDate($worldService->calendar()));
        $session['web_flash'] = (new CareerPresentationService($this->services))->decisionOutcome($resolved->toArray());

        return $this->redirect(WebView::url('home', ['save' => $saveId]));
    }

    private function developerConsole(string $saveId, array &$session): array
    {
        $toolkit = $this->toolkit();
        $adapter = new GoalSimulationAdapter($this->services, $this->projectRoot);
        $inspection = $toolkit->inspect($saveId);
        $diagnostics = array_map(static fn ($result): array => $result->toArray(), $toolkit->diagnostics($saveId));
        $capabilities = $toolkit->capabilityDescriptors();
        $player = (array) ($inspection['player'] ?? []);
        $career = (array) ($inspection['career'] ?? []);
        $rows = '';
        foreach ($diagnostics as $diagnostic) {
            $rows .= '<tr><td>' . WebView::e($diagnostic['id']) . '</td><td><strong>' . WebView::e($diagnostic['status']) . '</strong></td><td>' . WebView::e($diagnostic['summary']) . '</td><td>' . WebView::e(implode(' · ', array_map('strval', (array) ($diagnostic['evidence'] ?? [])))) . '</td></tr>';
        }
        $capabilityRows = '';
        foreach ($capabilities as $capability) {
            $capabilityRows .= '<tr><td>' . WebView::e($capability['id']) . '</td><td>' . WebView::e($capability['category']) . '</td><td>' . WebView::e($capability['permission']) . '</td><td>' . WebView::e($capability['read_only'] ? 'READ' : 'WRITE') . '</td></tr>';
        }
        $scenarioRows = '';
        foreach ($adapter->scenarioDescriptors() as $scenario) {
            $scenarioRows .= '<tr><td>' . WebView::e($scenario['id']) . '</td><td>' . WebView::e($scenario['label']) . '</td><td>' . WebView::e($scenario['cost']) . '</td><td>' . WebView::e($scenario['description']) . '</td></tr>';
        }
        $body = '<div class="flow-heading"><div class="eyebrow">HAYA DEVELOPER CONSOLE</div><h1>GOAL state lab</h1><p>Curated state and diagnostics from the same adapter used by CLI and tests. No arbitrary SQL, PHP, shell, or filesystem access is exposed.</p></div>';
        $body .= WebView::section('SAVE', 'Selected Career', '<div class="stat-grid compact">' . WebView::stat('Save', $saveId) . WebView::stat('Player', $player['preferred_name'] ?? 'Player') . WebView::stat('OVR', $player['overall_rating'] ?? '—') . WebView::stat('Club', ((array) ($career['current_club'] ?? []))['name'] ?? 'Free Agent') . WebView::stat('State', $career['career_state'] ?? 'unknown') . '</div><p class="metric-note">Metadata: ' . WebView::e(json_encode($inspection['save'] ?? [], JSON_UNESCAPED_SLASHES) ?: '{}') . '</p>');
        $body .= WebView::section('PLAYER', 'Curated projection', '<div class="stat-grid compact">' . WebView::stat('Position', $player['primary_position'] ?? '—') . WebView::stat('Potential', $player['potential'] ?? '—') . WebView::stat('Role', $career['current_role'] ?? '—') . WebView::stat('Availability', $career['availability'] ?? '—') . WebView::stat('Contract', is_array($career['current_contract'] ?? null) ? ($career['current_contract']['status'] ?? 'active') : 'none') . '</div>');
        $body .= WebView::section('DOCTOR', 'GOAL diagnostics', $rows === '' ? WebView::emptyState('No diagnostics available.') : '<div class="table-scroll"><table><thead><tr><th>ID</th><th>Status</th><th>Summary</th><th>Evidence</th></tr></thead><tbody>' . $rows . '</tbody></table></div>');
        $body .= WebView::section('CAPABILITIES', 'Adapter registry', '<div class="table-scroll"><table><thead><tr><th>ID</th><th>Category</th><th>Permission</th><th>Mode</th></tr></thead><tbody>' . $capabilityRows . '</tbody></table></div>');
        $body .= WebView::section('SIMULATION LAB', 'Canonical Match runner', '<p class="metric-note">Runs at most three upcoming controlled-Club Matches through WorldService and MatchService. Results are shown as bounded checkpoints and state changes.</p><form method="post" action="' . WebView::e(WebView::url('action')) . '" class="panel form-panel" data-busy><input type="hidden" name="action" value="developer_match"><input type="hidden" name="save" value="' . WebView::e($saveId) . '"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'developer_match_' . $saveId)) . '"><label>Matches<input required type="number" min="1" max="3" name="count" value="1"></label><button class="button button-primary" type="submit">Run canonical Matches</button></form><div class="table-scroll"><table><thead><tr><th>ID</th><th>Label</th><th>Cost</th><th>Description</th></tr></thead><tbody>' . $scenarioRows . '</tbody></table></div><form method="post" action="' . WebView::e(WebView::url('action')) . '" class="panel form-panel" data-busy><input type="hidden" name="action" value="developer_scenario"><input type="hidden" name="save" value="' . WebView::e($saveId) . '"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'developer_scenario_' . $saveId)) . '"><label>Scenario<select name="scenario">' . implode('', array_map(static fn (array $scenario): string => '<option value="' . WebView::e((string) $scenario['id']) . '">' . WebView::e((string) $scenario['label']) . '</option>', $adapter->scenarioDescriptors())) . '</select></label><label>Seed<input required type="number" min="0" name="seed" value="3009"></label><button class="button" type="submit">Run isolated scenario</button></form>');
        if (is_array($session['developer_lab_result'] ?? null)) {
            $lab = $session['developer_lab_result'];
            $checkpointRows = '';
            foreach ((array) ($lab['checkpoints'] ?? []) as $checkpoint) {
                $checkpointRows .= '<tr><td>' . WebView::e((string) ($checkpoint['period'] ?? '')) . '</td><td>' . WebView::e(json_encode($checkpoint['state'] ?? [], JSON_UNESCAPED_SLASHES) ?: '{}') . '</td></tr>';
            }
            $diffRows = '';
            foreach ((array) ($lab['diff'] ?? []) as $change) {
                $diffRows .= '<tr><td>' . WebView::e((string) ($change['path'] ?? '')) . '</td><td>' . WebView::e((string) ($change['status'] ?? '')) . '</td><td>' . WebView::e(json_encode($change['before'] ?? null, JSON_UNESCAPED_SLASHES) ?: 'null') . '</td><td>' . WebView::e(json_encode($change['after'] ?? null, JSON_UNESCAPED_SLASHES) ?: 'null') . '</td></tr>';
            }
            $body .= WebView::section('LAB RESULT', (string) ($lab['status'] ?? 'RESULT'), '<div class="table-scroll"><table><thead><tr><th>Checkpoint</th><th>State</th></tr></thead><tbody>' . ($checkpointRows === '' ? '<tr><td colspan="2">No checkpoints.</td></tr>' : $checkpointRows) . '</tbody></table></div><div class="table-scroll"><table><thead><tr><th>Path</th><th>Status</th><th>Before</th><th>After</th></tr></thead><tbody>' . ($diffRows === '' ? '<tr><td colspan="4">No state changes.</td></tr>' : $diffRows) . '</tbody></table></div>');
        }
        if (WebAccessContext::fromSession($session)->canSandbox()) {
            $body .= '<div class="form-actions">' . WebView::link('sandbox', ['save' => $saveId], 'Open Premium Sandbox', 'button button-primary') . '</div>';
        }

        return $this->html('Developer Console', $body, $saveId, 'developer', 200, $session);
    }

    private function sandbox(string $saveId, array &$session): array
    {
        $inspection = $this->toolkit()->inspect($saveId);
        $player = (array) ($inspection['player'] ?? []);
        $career = (array) ($inspection['career'] ?? []);
        $access = WebAccessContext::fromSession($session);
        $isSandbox = (($inspection['save']['sandbox'] ?? false) === true);
        $sandbox = $isSandbox ? '<span class="tag">SANDBOX SAVE</span>' : '<span class="tag">ORIGINAL SAVE</span>';
        $auditRows = '';
        foreach ((new GoalSimulationAdapter($this->services, $this->projectRoot))->audit($saveId) as $audit) {
            $auditRows .= '<tr><td>' . WebView::e((string) ($audit['occurred_at'] ?? '')) . '</td><td>' . WebView::e((string) ($audit['capability'] ?? '')) . '</td><td>' . WebView::e((string) ($audit['status'] ?? '')) . '</td><td>' . WebView::e((string) ($audit['actor'] ?? '')) . '</td></tr>';
        }
        $token = fn (string $key): string => $this->issueToken($session, $key);
        $form = static function (string $action, string $label, array $fields, string $tokenValue) use ($saveId): string {
            $html = '<form method="post" action="' . WebView::e(WebView::url('action')) . '" class="panel form-panel" data-busy><input type="hidden" name="action" value="' . WebView::e($action) . '"><input type="hidden" name="save" value="' . WebView::e($saveId) . '"><input type="hidden" name="token" value="' . WebView::e($tokenValue) . '">';
            foreach ($fields as $field => $input) { $html .= '<label>' . WebView::e($field) . $input . '</label>'; }
            return $html . '<button class="button button-primary" type="submit">' . WebView::e($label) . '</button></form>';
        };
        $body = '<div class="flow-heading"><div class="eyebrow">CAREER LAB · SAVE-SCOPED</div><h1>Sandbox</h1><p>Experiment with this save only. Source files and the original Career remain untouched. ' . $sandbox . '</p></div>';
        $body .= WebView::section('PLAYER', (string) ($player['preferred_name'] ?? 'Controlled Player'), '<div class="stat-grid compact">' . WebView::stat('OVR', $player['overall_rating'] ?? '—') . WebView::stat('Potential', $player['potential'] ?? '—') . WebView::stat('Club', ((array) ($career['current_club'] ?? []))['name'] ?? 'Free Agent') . WebView::stat('Role', $career['current_role'] ?? '—') . WebView::stat('Balance', $inspection['finance']['balance'] ?? 0) . '</div>');
        $mutationForms = $isSandbox || $access->isDeveloper()
            ? $form('sandbox_mutate', 'Set attribute', ['Attribute' => '<select name="name"><option value="pace">pace</option><option value="shooting">shooting</option><option value="passing">passing</option><option value="dribbling">dribbling</option><option value="defending">defending</option><option value="physicality">physicality</option></select>', 'Value' => '<input required type="number" min="0" max="99" name="value">', 'Capability' => '<input type="hidden" name="capability" value="goal.player.set_attribute">'], $token('sandbox_mutate_' . $saveId))
            . $form('sandbox_mutate', 'Set potential', ['Value' => '<input required type="number" min="1" max="99" name="value">', 'Capability' => '<input type="hidden" name="capability" value="goal.player.set_potential">'], $token('sandbox_mutate_potential_' . $saveId))
            . $form('sandbox_mutate', 'Set squad role', ['Role' => '<select name="role"><option value="prospect">Prospect</option><option value="rotation">Rotation</option><option value="regular">Regular</option><option value="key_player">Key Player</option></select>', 'Capability' => '<input type="hidden" name="capability" value="goal.player.set_role">'], $token('sandbox_mutate_role_' . $saveId))
            . $form('sandbox_mutate', 'Set balance', ['Balance' => '<input required type="number" min="0" max="100000000" name="balance">', 'Capability' => '<input type="hidden" name="capability" value="goal.player.set_balance">'], $token('sandbox_mutate_balance_' . $saveId))
            . $form('sandbox_mutate', 'Set Contract wage', ['Wage' => '<input required type="number" min="0" max="500000" name="wage">', 'Capability' => '<input type="hidden" name="capability" value="goal.contract.set_wage">'], $token('sandbox_contract_wage_' . $saveId))
            . $form('sandbox_mutate', 'Set Contract end date', ['End date' => '<input required type="date" name="end_date">', 'Capability' => '<input type="hidden" name="capability" value="goal.contract.set_term">'], $token('sandbox_contract_term_' . $saveId))
            . $form('sandbox_mutate', 'Advance time', ['Days' => '<input required type="number" min="1" max="31" name="days">', 'Capability' => '<input type="hidden" name="capability" value="time.advance">'], $token('sandbox_mutate_time_' . $saveId))
            . $form('sandbox_mutate', 'Apply injury', ['Severity' => '<select name="severity"><option value="minor">Minor</option><option value="moderate">Moderate</option><option value="major">Major</option></select>', 'Capability' => '<input type="hidden" name="capability" value="goal.player.apply_injury">'], $token('sandbox_injury_' . $saveId))
            . $form('sandbox_mutate', 'Clear injury', ['Capability' => '<input type="hidden" name="capability" value="goal.player.clear_injury">'], $token('sandbox_clear_injury_' . $saveId))
            . $form('sandbox_mutate', 'Apply suspension', ['Matches' => '<input required type="number" min="1" max="5" name="matches" value="1">', 'Capability' => '<input type="hidden" name="capability" value="goal.player.apply_suspension">'], $token('sandbox_suspension_' . $saveId))
            . $form('sandbox_mutate', 'Clear suspension', ['Capability' => '<input type="hidden" name="capability" value="goal.player.clear_suspension">'], $token('sandbox_clear_suspension_' . $saveId))
            . $form('sandbox_mutate', 'Request transfer', ['Capability' => '<input type="hidden" name="capability" value="goal.movement.request_transfer">'], $token('sandbox_transfer_request_' . $saveId))
            . $form('sandbox_mutate', 'Return due loan', ['Capability' => '<input type="hidden" name="capability" value="goal.movement.return_loan">'], $token('sandbox_loan_return_' . $saveId))
            : '';
        if ($isSandbox || $access->isDeveloper()) {
            $clubs = '';
            foreach ($this->services->clubModule()->service()->repository($this->database($saveId))->all() as $club) {
                $clubs .= '<option value="' . WebView::e($club->id()->value()) . '">' . WebView::e($club->canonicalName()) . '</option>';
            }
            $mutationForms .= $form('sandbox_mutate', 'Permanent transfer', ['Target Club' => '<select name="club">' . $clubs . '</select>', 'Wage' => '<input required type="number" min="0" max="500000" name="wage" value="1000">', 'End date' => '<input required type="date" name="end_date" value="2025-06-30">', 'Capability' => '<input type="hidden" name="capability" value="goal.movement.permanent_transfer">'], $token('sandbox_permanent_transfer_' . $saveId));
        }
        $body .= WebView::section('MUTATIONS', 'Bounded controls', ($isSandbox || $access->isDeveloper()) ? $mutationForms : '<p class="metric-note">Clone this Career to a SANDBOX SAVE before using gameplay controls. The original save is read-only for Premium Sandbox accounts.</p>');
        $body .= WebView::section('SAFETY', 'Clone and restore', $form('sandbox_clone', 'Clone to Sandbox', ['Destination save ID' => '<input required name="destination" pattern="[A-Za-z0-9][A-Za-z0-9_-]{0,63}">'], $token('sandbox_clone_' . $saveId)) . $form('sandbox_restore', 'Restore last snapshot', [], $token('sandbox_restore_' . $saveId)));
        $body .= WebView::section('AUDIT', 'Recent Sandbox changes', $auditRows === '' ? WebView::emptyState('No Sandbox mutations recorded.') : '<div class="table-scroll"><table><thead><tr><th>Time</th><th>Capability</th><th>Status</th><th>Actor</th></tr></thead><tbody>' . $auditRows . '</tbody></table></div>');

        return $this->html('Career Sandbox', $body, $saveId, 'sandbox', 200, $session);
    }

    private function developerDiagnostics(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        if (!WebAccessContext::fromSession($session)->isDeveloper() || !$this->consumeToken($session, 'developer_diagnostics_' . $saveId, (string) ($post['token'] ?? ''))) { throw new RuntimeException('Developer diagnostic request was not authorized.'); }
        return $this->redirect(WebView::url('developer', ['save' => $saveId]));
    }

    private function developerMatch(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        $context = WebAccessContext::fromSession($session);
        if (!$context->isDeveloper() || !$this->consumeToken($session, 'developer_match_' . $saveId, (string) ($post['token'] ?? ''))) { throw new RuntimeException('Simulation Lab access was not authorized or has already been submitted.'); }
        $before = $this->toolkit()->inspect($saveId);
        $result = (new GoalSimulationAdapter($this->services, $this->projectRoot))->runMatches($saveId, max(1, min(3, (int) ($post['count'] ?? 1))));
        $after = $this->toolkit()->inspect($saveId);
        $session['developer_lab_result'] = ['status' => $result->status(), 'checkpoints' => array_map(static fn ($checkpoint): array => $checkpoint->toArray(), $result->checkpoints()), 'diff' => $this->toolkit()->compare($before, $after), 'metrics' => $result->metrics()];
        return $this->redirect(WebView::url('developer', ['save' => $saveId]));
    }

    private function developerScenario(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        $context = WebAccessContext::fromSession($session);
        if (!$context->isDeveloper() || !$this->consumeToken($session, 'developer_scenario_' . $saveId, (string) ($post['token'] ?? ''))) { throw new RuntimeException('Simulation Lab access was not authorized or has already been submitted.'); }
        $result = (new GoalSimulationAdapter($this->services, $this->projectRoot))->runScenario((string) ($post['scenario'] ?? ''), max(0, (int) ($post['seed'] ?? 3009)));
        $session['developer_lab_result'] = ['status' => $result->status(), 'checkpoints' => array_map(static fn ($checkpoint): array => $checkpoint->toArray(), $result->checkpoints()), 'diff' => [], 'metrics' => $result->metrics()];
        return $this->redirect(WebView::url('developer', ['save' => $saveId]));
    }

    private function sandboxMutate(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        $context = WebAccessContext::fromSession($session);
        $capability = trim((string) ($post['capability'] ?? ''));
        $tokenKey = match ($capability) {
            'goal.player.set_potential' => 'sandbox_mutate_potential_' . $saveId,
            'goal.player.set_role' => 'sandbox_mutate_role_' . $saveId,
            'goal.player.set_balance' => 'sandbox_mutate_balance_' . $saveId,
            'time.advance' => 'sandbox_mutate_time_' . $saveId,
            'goal.player.apply_injury' => 'sandbox_injury_' . $saveId,
            'goal.player.clear_injury' => 'sandbox_clear_injury_' . $saveId,
            'goal.player.apply_suspension' => 'sandbox_suspension_' . $saveId,
            'goal.player.clear_suspension' => 'sandbox_clear_suspension_' . $saveId,
            'goal.contract.set_wage' => 'sandbox_contract_wage_' . $saveId,
            'goal.contract.set_term' => 'sandbox_contract_term_' . $saveId,
            'goal.movement.request_transfer' => 'sandbox_transfer_request_' . $saveId,
            'goal.movement.return_loan' => 'sandbox_loan_return_' . $saveId,
            'goal.movement.permanent_transfer' => 'sandbox_permanent_transfer_' . $saveId,
            default => 'sandbox_mutate_' . $saveId,
        };
        if (!$context->canSandbox() || !$this->consumeToken($session, $tokenKey, (string) ($post['token'] ?? ''))) { throw new RuntimeException('Sandbox mutation was not authorized or has already been submitted.'); }
        $result = $this->toolkit()->mutate(new SimulationMutation($capability, $saveId, $saveId, $post, $context->accountId(), $context->permission()));
        $session['web_flash'] = $result->message();
        return $this->redirect(WebView::url('sandbox', ['save' => $saveId]));
    }

    private function sandboxClone(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        $context = WebAccessContext::fromSession($session);
        if (!$context->canSandbox() || !$this->consumeToken($session, 'sandbox_clone_' . $saveId, (string) ($post['token'] ?? ''))) { throw new RuntimeException('Sandbox cloning was not authorized or has already been submitted.'); }
        $result = $this->toolkit()->mutate(new SimulationMutation('sandbox.clone', $saveId, trim((string) ($post['destination'] ?? '')), ['destination' => (string) ($post['destination'] ?? '')], $context->accountId(), $context->permission()));
        $session['web_flash'] = $result->message();
        return $this->redirect(WebView::url('sandbox', ['save' => (string) ($post['destination'] ?? $saveId)]));
    }

    private function sandboxRestore(array $post, array &$session): array
    {
        $saveId = $this->requiredSave($post);
        $context = WebAccessContext::fromSession($session);
        if (!$context->canSandbox() || !$this->consumeToken($session, 'sandbox_restore_' . $saveId, (string) ($post['token'] ?? ''))) { throw new RuntimeException('Sandbox restore was not authorized or has already been submitted.'); }
        $result = $this->toolkit()->mutate(new SimulationMutation('sandbox.restore_snapshot', $saveId, $saveId, [], $context->accountId(), $context->permission()));
        $session['web_flash'] = $result->message();
        return $this->redirect(WebView::url('sandbox', ['save' => $saveId]));
    }

    private function toolkit(): SimulationToolkit
    {
        return new SimulationToolkit(new GoalSimulationAdapter($this->services, $this->projectRoot));
    }

    /** @param array<string,mixed> $session */
    private function mainMenu(array $session): string
    {
        $cards = '';
        foreach ($this->saveStore()->list() as $metadata) {
            if (!$this->canAccessSave($metadata, $session)) {
                continue;
            }
            $saveId = $metadata->id();
            $player = $club = $season = $playerId = null;
            $available = true;
            try {
                $menu = $this->menuCareer($saveId);
                $player = $menu['player']; $playerId = $menu['player_id']; $club = $menu['club']; $season = $menu['season'];
            } catch (\Throwable) {
                $player = 'Career unavailable';
                $available = false;
            }
            $portrait = $playerId !== null
                ? WebView::portrait($this->portraitUrl($saveId, $playerId, 'career', 64), (string) ($player ?? 'Player'), 'portrait portrait-small')
                : '';
            $size = $this->saveStore()->size($saveId);
            $action = $available
                ? WebView::link('home', ['save' => $saveId], 'Load Career', 'button button-primary')
                : '<span class="muted">Unavailable — choose another Career</span>';
            $sandbox = $metadata->isSandbox() ? ' · SANDBOX' : '';
            $deleteLabel = $metadata->isSandbox() ? 'Delete Sandbox' : 'Delete Career';
            $management = WebView::link('delete', ['save' => $saveId], $deleteLabel, 'button button-secondary')
                . WebView::form('optimize_storage', 'Optimize Storage', ['save' => $saveId, 'token' => $this->issueToken($session, 'optimize_storage_' . $saveId)], 'button button-secondary', 'data-busy');
            $updated = (new \DateTimeImmutable($metadata->updatedAt()))->format('Y-m-d H:i');
            $details = '<small class="muted">Save: ' . WebView::e($saveId) . ' · Last updated: ' . WebView::e($updated) . ' · Size: ' . WebView::e($this->formatBytes($size)) . '</small>';
            $cards .= '<article class="save-card">' . $portrait . '<div class="save-card-copy"><span class="eyebrow">SAVED CAREER' . WebView::e($sandbox) . '</span><h2>' . WebView::e($player ?? $metadata->name()) . '</h2><p>' . WebView::e($club ?? 'Free Agent') . ($season === null ? '' : ' · ' . WebView::e($season)) . '</p>' . $details . '</div><div class="save-card-actions">' . $action . $management . '</div></article>';
        }
        $body = '<div class="hero hero-menu"><div class="eyebrow">FOOTBALL CAREER SIMULATION</div><h1>GOAL: LEGACY</h1><p>Build your football life, shape your development, and make every season your own.</p><div class="hero-actions">' . WebView::link('new', ['step' => 'identity'], 'New Career', 'button button-primary button-large') . '</div></div>';
        $body .= WebView::section('CONTINUE YOUR STORY', 'Load Career', $cards === '' ? WebView::emptyState('No saved careers yet. Start a new career to enter Youth Camp.') : '<div class="save-list">' . $cards . '</div>');

        return WebView::layout('Main Menu', $body, null, '', null);
    }

    /** @param array<string,mixed> $session */
    private function deleteConfirmation(string $saveId, SaveMetadata $metadata, array &$session): array
    {
        $label = $metadata->isSandbox() ? 'Sandbox' : 'Career';
        $body = '<div class="flow-heading"><div class="eyebrow">SAVE MANAGEMENT</div><h1>Delete ' . WebView::e($label) . '?</h1><p>This action permanently removes <strong>' . WebView::e($metadata->name()) . '</strong> and its canonical save file.</p></div>';
        $body .= WebView::section('IRREVERSIBLE ACTION', 'Confirm deletion', '<p>Career progress, world history, and saved records in this file cannot be recovered after deletion. Other Careers and the source Career remain untouched.</p><div class="form-actions">' . WebView::link('menu', [], 'Cancel', 'button button-secondary') . WebView::form('delete_save', 'Delete ' . $label, ['save' => $saveId, 'confirm' => '1', 'token' => $this->issueToken($session, 'delete_save_' . $saveId)], 'button button-primary', 'data-busy') . '</div>');

        return $this->html('Delete ' . $label, $body, null, '', 200, $session);
    }

    /** Lightweight saved-career metadata; avoids advancing the shared world clock while listing saves. */
    private function menuCareer(string $saveId): array
    {
        $database = $this->database($saveId);
        foreach (['career_player_references', 'player_records', 'world_records', 'season_records', 'club_squad_memberships', 'club_records'] as $table) {
            if (!$this->tableExists($database, $table)) {
                throw new RuntimeException('Career metadata is incomplete.');
            }
        }
        $career = (new CareerPlayerRepository($database))->get($saveId);
        $player = (new PlayerRepository($database))->get($career->playerId());
        $worldService = $this->services->worldModule()->service();
        $world = $worldService->repository($database)->get($saveId);
        $season = $world->currentSeasonId() === null ? null : $worldService->seasonRepository($database)->get($world->currentSeasonId());
        $club = null;
        if ($world->currentSeasonId() !== null) {
            $membership = $this->services->clubModule()->service()->squadRepository($database)->byPlayer($player->id(), $world->currentSeasonId())[0] ?? null;
            if ($membership !== null) { $club = $this->services->clubModule()->service()->repository($database)->get($membership->clubId()); }
        }

        return [
            'player' => $player->preferredName(),
            'player_id' => $player->id()->value(),
            'club' => $club?->canonicalName() ?? 'Free Agent',
            'season' => $season?->label(),
        ];
    }

    private function tableExists(DatabaseInterface $database, string $table): bool
    {
        $statement = $database->connection()->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = :name");
        $statement->execute(['name' => $table]);

        return $statement->fetchColumn() !== false;
    }

    /** @param array<string,mixed> $session */
    private function newCareer(string $step, array &$session): array
    {
        if ($step !== 'identity' && !isset($session[self::DRAFT])) { return $this->redirect(WebView::url('new', ['step' => 'identity'])); }
        if ($step === 'appearance') { $this->ensureDraftAppearance($session); }
        $draft = (array) ($session[self::DRAFT] ?? []);
        $content = match ($step) {
            'body' => $this->newBodyView($draft, $session),
            'appearance' => $this->newAppearanceView($draft, $session),
            'profile' => $this->newProfileView($draft, $session),
            'review' => $this->newReviewView($draft, $session),
            'youth' => $this->newYouthView($draft, $session),
            default => $this->newIdentityView($draft, $session),
        };

        return $this->html('New Career', $content, null, '', 200, $session);
    }

    private function newIdentityView(array $draft, array &$session): string
    {
        $options = '';
        foreach ($this->services->nationModule()->service()->loadSelected() as $nation) {
            $selected = ($draft['nation'] ?? '') === $nation->id()->value() ? ' selected' : '';
            $options .= '<option value="' . WebView::e($nation->id()->value()) . '"' . $selected . '>' . WebView::e($nation->displayName()) . '</option>';
        }
        $body = '<div class="flow-heading"><div class="eyebrow">NEW CAREER · 1 OF 6</div><h1>Identity</h1><p>Start with the player you want to become.</p></div>';
        $body .= '<form method="post" action="' . WebView::e(WebView::url('action')) . '" class="panel form-panel" data-busy><input type="hidden" name="action" value="new_identity"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'new_identity')) . '"><label>Save name<input required name="save" value="' . WebView::e($draft['save'] ?? '') . '" placeholder="my-career"></label><label>Player name<input required name="name" value="' . WebView::e($draft['name'] ?? '') . '" placeholder="Alex Rivera"></label><label>Nationality<select name="nation" required>' . $options . '</select></label><div class="form-actions"><a class="button button-secondary" href="' . WebView::e(WebView::url('menu')) . '">Back</a><button class="button button-primary" type="submit">Continue</button></div></form>';

        return WebView::layout('New Career — Identity', $body, null, '', null);
    }

    private function newBodyView(array $draft, array &$session): string
    {
        $body = '<div class="flow-heading"><div class="eyebrow">NEW CAREER · 2 OF 6</div><h1>Body</h1><p>Set the physical profile used by the canonical Player model.</p></div>';
        $body .= '<form method="post" action="' . WebView::e(WebView::url('action')) . '" class="panel form-panel" data-busy><input type="hidden" name="action" value="new_body"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'new_body')) . '"><label>Height <span class="input-unit">cm</span><input type="number" min="120" max="250" name="height" value="' . WebView::e($draft['height'] ?? 180) . '" required></label><label>Weight <span class="input-unit">kg</span><input type="number" min="30" max="200" name="weight" value="' . WebView::e($draft['weight'] ?? 75) . '" required></label><div class="form-actions">' . WebView::link('new', ['step' => 'identity'], 'Back') . '<button class="button button-primary" type="submit">Continue</button></div></form>';

        return WebView::layout('New Career — Body', $body, null, '', null);
    }

    private function newAppearanceView(array $draft, array &$session): string
    {
        $catalog = new AvatarCatalog();
        $appearance = (array) ($draft['appearance'] ?? []);
        $fields = [
            'skin_tone' => ['label' => 'Skin', 'type' => 'palette:skin'], 'face' => ['label' => 'Face', 'type' => 'asset:face'], 'jaw' => ['label' => 'Jaw / Chin', 'type' => 'asset:jaw'], 'ears' => ['label' => 'Ears', 'type' => 'asset:ears'],
            'eyes' => ['label' => 'Eyes', 'type' => 'asset:eyes'], 'eye_color' => ['label' => 'Eye Color', 'type' => 'palette:eye'], 'brows' => ['label' => 'Eyebrows', 'type' => 'asset:brows'], 'nose' => ['label' => 'Nose', 'type' => 'asset:nose'],
            'mouth' => ['label' => 'Mouth', 'type' => 'asset:mouth'], 'hair' => ['label' => 'Hair', 'type' => 'asset:hair'], 'hair_color' => ['label' => 'Hair Color', 'type' => 'palette:hair'], 'facial_hair' => ['label' => 'Facial Hair', 'type' => 'asset:facial_hair'],
            'facial_hair_color' => ['label' => 'Facial Hair Color', 'type' => 'palette:hair'], 'skin_detail' => ['label' => 'Skin Detail', 'type' => 'asset:skin_detail'], 'scar' => ['label' => 'Scar', 'type' => 'asset:scar'], 'accessory' => ['label' => 'Accessory', 'type' => 'asset:accessory'],
        ];
        $controls = '';
        foreach ($fields as $field => $config) {
            [$kind, $category] = explode(':', $config['type'], 2);
            $items = $kind === 'palette' ? $catalog->palettes($category) : array_values(array_filter($catalog->assets($category), static fn (array $item): bool => (bool) ($item['creator_enabled'] ?? false)));
            $options = '';
            foreach ($items as $item) {
                $id = (string) ($item['id'] ?? '');
                $selected = ($appearance[$field] ?? '') === $id ? ' selected' : '';
                $options .= '<option value="' . WebView::e($id) . '"' . $selected . '>' . WebView::e($item['label'] ?? $id) . '</option>';
            }
            $controls .= '<label>' . WebView::e($config['label']) . '<select data-appearance-field="' . WebView::e($field) . '" name="' . WebView::e($field) . '" onchange="updateDraftPortrait()">' . $options . '</select></label>';
        }
        $presets = '<select name="preset"><option value="">Choose a preset</option>';
        foreach ($catalog->presets() as $preset) { $presets .= '<option value="' . WebView::e($preset['id'] ?? '') . '">' . WebView::e($preset['label'] ?? 'Preset') . '</option>'; }
        $presets .= '</select><button class="button button-secondary" name="mode" value="preset">Apply preset</button>';
        $existing = $this->saveId($draft['existing_save'] ?? null);
        $eyebrow = $existing === null ? 'NEW CAREER · 3 OF 6' : 'PLAYER PROFILE · APPEARANCE';
        $heading = $existing === null ? 'Avatar Creator' : 'Update appearance';
        $back = $existing === null ? WebView::link('new', ['step' => 'body'], 'Back') : WebView::link('home', ['save' => $existing], 'Back to Career Home');
        $editHidden = $existing === null ? '' : '<input type="hidden" name="edit_save" value="' . WebView::e($existing) . '">';
        $body = '<div class="flow-heading"><div class="eyebrow">' . $eyebrow . '</div><h1>' . $heading . '</h1><p>Your portrait is cosmetic identity. It never changes football ability or simulation results.</p></div>';
        $tokenKey = $existing === null ? 'new_appearance' : 'appearance_' . $existing;
        $body .= '<div class="creator-layout"><div class="panel creator-preview"><div class="eyebrow">LIVE PREVIEW</div><img data-draft-portrait class="creator-portrait" src="' . WebView::e(WebView::url('portrait', ['draft' => 1, 'size' => 256])) . '" alt="Player portrait"><p class="muted">Change an option to preview it immediately.</p></div><form method="post" action="' . WebView::e(WebView::url('action')) . '" class="panel creator-controls" data-busy><input type="hidden" name="action" value="new_appearance"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, $tokenKey)) . '">' . $editHidden . $controls . '<div class="creator-tools">' . $presets . '<button class="button button-secondary" name="mode" value="randomize">Randomize all</button><select name="category"><option value="hair">Hair</option><option value="face">Face</option><option value="eyes">Eyes</option><option value="nose">Nose</option><option value="mouth">Mouth</option><option value="facial_hair">Facial hair</option></select><button class="button button-secondary" name="mode" value="category">Randomize category</button><button class="button button-secondary" name="mode" value="reset">Reset</button></div><div class="form-actions">' . $back . '<button class="button button-primary" name="mode" value="save" type="submit">' . ($existing === null ? 'Confirm appearance' : 'Save appearance') . '</button></div></form></div>';

        return WebView::layout('New Career — Avatar Creator', $body, null, '', null);
    }

    private function newProfileView(array $draft, array &$session): string
    {
        $positions = ['GK' => 'Goalkeeper', 'CB' => 'Centre Back', 'LB' => 'Left Back', 'RB' => 'Right Back', 'DM' => 'Defensive Midfielder', 'CM' => 'Central Midfielder', 'AM' => 'Attacking Midfielder', 'LW' => 'Left Winger', 'RW' => 'Right Winger', 'ST' => 'Striker'];
        $positionOptions = '';
        foreach ($positions as $id => $label) { $positionOptions .= '<option value="' . $id . '"' . (($draft['position'] ?? '') === $id ? ' selected' : '') . '>' . $label . '</option>'; }
        $archetypes = ['late_bloomer' => 'Late Bloomer', 'regular' => 'Regular', 'prodigy' => 'Prodigy'];
        $archetypeOptions = '';
        foreach ($archetypes as $id => $label) { $archetypeOptions .= '<option value="' . $id . '"' . (($draft['archetype'] ?? '') === $id ? ' selected' : '') . '>' . $label . '</option>'; }
        $footOptions = '';
        foreach (PlayerFoot::cases() as $foot) { $footOptions .= '<option value="' . $foot->value . '"' . (($draft['preferred_foot'] ?? 'right') === $foot->value ? ' selected' : '') . '>' . $foot->label() . '</option>'; }
        $archetypeDescription = match ((string) ($draft['archetype'] ?? 'regular')) {
            'late_bloomer' => 'Late Bloomer: early progress may be quieter; later development still depends on recorded training and football evidence.',
            'prodigy' => 'Prodigy: an earlier development path, not a guarantee of selection, role, or future outcome.',
            default => 'Regular: a balanced development path; actual progress depends on recorded training and football evidence.',
        };
        $body = '<div class="flow-heading"><div class="eyebrow">NEW CAREER · 4 OF 6</div><h1>Football Profile</h1><p>Choose the football identity that Youth Camp will evaluate.</p></div><form method="post" action="' . WebView::e(WebView::url('action')) . '" class="panel form-panel" data-busy><input type="hidden" name="action" value="new_profile"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'new_profile')) . '"><input type="hidden" name="seed" value="' . WebView::e($draft['seed'] ?? 24001) . '"><label>Position<select name="position" required>' . $positionOptions . '</select></label><label>Preferred foot<select name="preferred_foot" required>' . $footOptions . '</select></label><label>Development path<select name="archetype" required>' . $archetypeOptions . '</select></label><p class="muted"><strong>' . WebView::e(CareerLabels::value($draft['archetype'] ?? 'regular')) . ':</strong> ' . WebView::e($archetypeDescription) . '</p><p class="muted">Weak-foot capability is a bounded Player trait derived from the development path; it is not a creator point-buy.</p><p class="muted">Youth Camp will evaluate this profile against the available Clubs.</p><div class="form-actions">' . WebView::link('new', ['step' => 'appearance'], 'Back') . '<button class="button button-primary" type="submit">Review profile</button></div></form>';

        return WebView::layout('New Career — Football Profile', $body, null, '', null);
    }

    private function newReviewView(array $draft, array &$session): string
    {
        $player = (array) ($draft['player'] ?? []);
        $body = '<div class="flow-heading"><div class="eyebrow">NEW CAREER · 5 OF 6</div><h1>Review</h1><p>Everything is ready for Youth Camp.</p></div><div class="panel review-card"><div class="review-avatar"><img class="portrait portrait-large" src="' . WebView::e(WebView::url('portrait', ['draft' => 1, 'size' => 256])) . '" alt="Player portrait"></div><div class="review-facts"><h2>' . WebView::e($draft['name'] ?? '') . '</h2><p>' . WebView::e(CareerLabels::position($draft['position'] ?? null)) . ' · ' . WebView::e(($draft['preferred_foot'] ?? 'right') === 'left' ? 'Left-footed' : 'Right-footed') . ' · ' . WebView::e(CareerLabels::value($draft['archetype'] ?? null)) . '</p><div class="stat-grid compact">' . WebView::stat('Starting OVR', $player['overall_rating'] ?? '—') . WebView::stat('Weak foot', CareerLabels::value($player['weak_foot'] ?? null, 'Derived')) . WebView::stat('Height', ($draft['height'] ?? '—') . ' cm') . WebView::stat('Weight', ($draft['weight'] ?? '—') . ' kg') . '</div></div></div><p class="muted">Youth Camp will present Club opportunities from the current football world. It does not guarantee a future role or outcome.</p><div class="form-actions">' . WebView::link('new', ['step' => 'profile'], 'Back') . WebView::form('new_youth_view', 'Enter Youth Camp', ['token' => $this->issueToken($session, 'new_youth_view')], 'button button-primary', 'data-busy') . '</div>';

        return WebView::layout('New Career — Review', $body, null, '', null);
    }

    private function newYouthView(array $draft, array &$session): string
    {
        $opportunities = is_array($draft['opportunities'] ?? null) ? $draft['opportunities'] : [];
        $cards = '';
        foreach ($opportunities as $opportunity) {
            $cards .= '<article class="opportunity-card"><div><span class="eyebrow">TIER ' . WebView::e($opportunity['tier'] ?? '') . '</span><h2>' . WebView::e($opportunity['club'] ?? 'Club') . '</h2><p>' . WebView::e($opportunity['competition'] ?? '') . ' · ' . WebView::e(CareerLabels::value($opportunity['role'] ?? null)) . '</p><p class="muted">' . WebView::e($opportunity['context'] ?? '') . '</p></div>' . WebView::form('select_club', 'Join this Club', ['club' => $opportunity['club_id'] ?? '', 'token' => $this->issueToken($session, 'new_career')], 'button button-primary', 'data-busy') . '</article>';
        }
        $body = '<div class="flow-heading"><div class="eyebrow">NEW CAREER · 6 OF 6</div><h1>Youth Camp</h1><p>These canonical Club opportunities reflect your Player profile and the current football world.</p></div>' . ($cards === '' ? WebView::emptyState('No starting opportunities are available.') : '<div class="opportunity-list">' . $cards . '</div>') . '<div class="form-actions">' . WebView::link('new', ['step' => 'profile'], 'Back to profile') . '</div>';

        return WebView::layout('New Career — Youth Camp', $body, null, '', null);
    }

    /** @return array{world:object,summary:array<string,mixed>,date:SimulationDate} */
    private function snapshot(string $saveId, DatabaseInterface $database): array
    {
        return (new CareerPresentationService($this->services))->snapshot($database, $saveId, false);
    }

    /** @param array<string,mixed> $session */
    private function home(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $summary = $snapshot['summary'];
        $player = (array) ($summary['player'] ?? []);
        $club = is_array($summary['current_club'] ?? null) ? $summary['current_club'] : null;
        $portrait = $this->portraitUrl($saveId, (string) ($player['id'] ?? ''), 'career', 256);
        $season = (array) ($summary['season_stats'] ?? []);
        $form = (array) ($summary['recent_form'] ?? []);
        $performance = (array) ($summary['season_performance'] ?? []);
        $presentation = new CareerPresentationService($this->services);
        $progression = $presentation->progressionContext($summary);
        $currentCompetition = is_array($summary['current_competition'] ?? null) ? $summary['current_competition'] : null;
        $currentCompetitionId = (string) ($currentCompetition['id'] ?? '');
        $currentSeasonId = (string) ($summary['current_season_id'] ?? '');
        $leaderboardContext = $currentCompetitionId === '' || $currentSeasonId === '' || (string) ($player['id'] ?? '') === ''
            ? []
            : $presentation->competitionLeaderboards($database, $currentCompetitionId, new SeasonId($currentSeasonId), (string) $player['id']);
        $finance = $this->services->playerFinanceService()->summary($database, (string) ($player['id'] ?? ''), $snapshot['date']);
        $next = $presentation->nextMatch($database, $summary);
        $recentMatch = $presentation->recentMatch($database, $summary);
        $homeContext = $presentation->careerHome($summary, $snapshot['date'], $next, $recentMatch);
        $clubContext = $presentation->clubContext($database, $summary);
        $clubSeason = is_array($summary['club_season'] ?? null) ? $summary['club_season'] : null;
        $careerContext = is_array($summary['career_context'] ?? null) ? $summary['career_context'] : [];
        $captaincy = is_array($summary['captaincy'] ?? null) ? $summary['captaincy'] : [];
        $setPiece = is_array($summary['set_piece_responsibility'] ?? null) ? $summary['set_piece_responsibility'] : [];
        $attachment = is_array($careerContext['attachment'] ?? null) ? $careerContext['attachment'] : [];
        $direction = is_array($careerContext['direction'] ?? null) ? $careerContext['direction'] : [];
        $activeLoan = is_array($summary['active_loan'] ?? null) ? $summary['active_loan'] : null;
        $onPitchRole = is_array($summary['on_pitch_role'] ?? null) ? $summary['on_pitch_role'] : [];
        $nextMilestone = is_array($summary['next_career_milestone'] ?? null) ? $summary['next_career_milestone'] : null;
        $recovery = is_array($summary['injury_recovery'] ?? null) ? $summary['injury_recovery'] : [];
        $discipline = is_array($summary['discipline'] ?? null) ? $summary['discipline'] : [];
        $profile = '<div class="profile-hero">' . WebView::portrait($portrait, (string) ($player['preferred_name'] ?? 'Player'), 'portrait portrait-large') . '<div><div class="eyebrow">CAREER HOME · ' . WebView::e($snapshot['date']->toIsoString()) . '</div><h1>' . WebView::e($player['preferred_name'] ?? 'Player') . '</h1><p>' . WebView::e(CareerLabels::position($player['primary_position'] ?? null)) . ' · ' . WebView::e(CareerLabels::nationality($player['primary_nation_id'] ?? null)) . '</p><div class="tag-row"><span class="tag">OVR ' . WebView::e($summary['current_ovr'] ?? '—') . '</span><span class="tag">' . WebView::e($club['name'] ?? 'Free Agent') . '</span><span class="tag">' . WebView::e(CareerLabels::value($summary['current_role'] ?? null)) . '</span><span class="tag">' . WebView::e($onPitchRole['role_label'] ?? 'On-pitch role') . '</span><span class="tag">' . WebView::e(CareerLabels::value($summary['career_phase'] ?? null, 'Active Career')) . '</span></div></div></div>';
        $seasonBody = '<div class="stat-grid">' . WebView::stat('Appearances', $season['appearances'] ?? 0) . WebView::stat('Starts', $season['starts'] ?? 0) . WebView::stat('Minutes', $season['minutes'] ?? 0) . WebView::stat('Goals', $season['goals'] ?? 0) . WebView::stat('Assists', $season['assists'] ?? 0) . WebView::stat('Rating', $this->rating($season['average_match_rating'] ?? null)) . '</div><div class="metric-lines"><p><strong>Recent form</strong> ' . WebView::e($this->formLabel($form)) . '</p><p><strong>Season performance</strong> ' . WebView::e(CareerLabels::value($performance['classification'] ?? null, 'Not enough evidence')) . '</p></div>';
        $racePanel = $this->playerRacePanel($leaderboardContext);
        $financialContext = (array) ($finance['financial_context'] ?? []);
        $availability = (string) ($summary['availability'] ?? 'available');
        $injury = is_array($summary['active_injury'] ?? null) ? $summary['active_injury'] : null;
        $availabilityText = match ($availability) {
            'unavailable' => $injury === null ? 'Unavailable — recovery required' : 'Unavailable — injured until ' . (string) ($injury['recovery_date'] ?? 'recovery'),
            'limited' => 'Limited availability',
            default => 'Available',
        };
        $readiness = (array) ($summary['readiness'] ?? []);
        $readinessLabel = CareerLabels::value($readiness['label'] ?? null, 'Ready');
        $workload = is_array($readiness['workload'] ?? null) ? $readiness['workload'] : [];
        $readinessPanel = '<div class="stat-grid compact">' . WebView::stat('Status', $readinessLabel) . WebView::stat('Workload', CareerLabels::value($workload['label'] ?? null, 'Normal')) . WebView::stat('Recent minutes', (int) ($workload['recent_minutes'] ?? 0)) . WebView::stat('Approach', CareerLabels::value($summary['training_intensity'] ?? 'normal')) . '</div><p class="muted">' . WebView::e((string) ($readiness['description'] ?? 'Available for the next football block.')) . '</p>';
        $recoveryPanel = '';
        if (($recovery['visible'] ?? false) === true) {
            $return = is_array($recovery['first_match_back'] ?? null) ? $recovery['first_match_back'] : null;
            $recoveryBody = '<div class="stat-grid compact">' . WebView::stat('Phase', CareerLabels::value($recovery['phase'] ?? null)) . WebView::stat('Significance', CareerLabels::value($recovery['significance'] ?? null)) . WebView::stat('Medical end', $recovery['medical_end_date'] ?? 'Recorded') . '</div><p>' . WebView::e($recovery['message'] ?? 'Recovery context is based on the recorded availability state.') . '</p>';
            if ($return !== null) {
                $recoveryBody .= '<p><strong>First Match back:</strong> ' . WebView::e($return['date'] ?? 'Recorded') . ' · ' . WebView::e(implode(', ', array_map('strval', (array) ($return['performance'] ?? [])))) . '</p>';
            }
            $recoveryPanel = WebView::section('RETURN TO PLAY', 'Recorded recovery context', $recoveryBody);
        }
        $disciplinePanel = '';
        if (($discipline['active'] ?? false) === true) {
            $disciplineLines = '';
            foreach ((array) ($discipline['suspensions'] ?? []) as $suspension) {
                if (is_array($suspension)) { $disciplineLines .= '<li><strong>' . WebView::e($suspension['scope_label'] ?? 'Competition') . '</strong> · ' . WebView::e($suspension['reason_label'] ?? 'Disciplinary suspension') . ' · ' . (int) ($suspension['remaining'] ?? 0) . ' applicable Match' . ((int) ($suspension['remaining'] ?? 0) === 1 ? '' : 'es') . ' remaining</li>'; }
            }
            $disciplinePanel = WebView::section('DISCIPLINARY ELIGIBILITY', 'Healthy does not mean eligible', '<p class="result-badge">SUSPENDED</p><ul class="fixture-list">' . $disciplineLines . '</ul><p class="muted">The ban is served by completed applicable fixtures; injury and readiness remain separate systems.</p>');
        }
        $captaincyPanel = in_array(($captaincy['status'] ?? 'none'), ['captain', 'vice_captain'], true)
            ? WebView::section('CLUB STATUS', 'Established standing', '<p class="result-badge">' . WebView::e($captaincy['label'] ?? 'Club appointment') . '</p><p class="muted">A Club-scoped status based on football standing. It does not change attributes, selection, ratings or Match outcomes.</p>')
            : '';
        $setPiecePanel = ($setPiece['status'] ?? 'none') !== 'none'
            ? WebView::section('SET PIECES', 'Current Club responsibility', '<p class="result-badge">' . WebView::e($setPiece['label'] ?? 'Penalty responsibility') . '</p><p class="muted">Penalty execution uses Shooting and actual Match eligibility. Direct free kicks and corners are not simulated until their event architecture is supported.</p>')
            : '';
        $managerContext = (array) ($summary['manager_context'] ?? []);
        $positionContext = (array) ($summary['position_development'] ?? []);
        $positionFocus = ($positionContext['developing_position'] ?? null) === null ? '' : ' · Learning ' . CareerLabels::position($positionContext['developing_position']) . ' (' . (int) ($positionContext['progress'] ?? 0) . '%)';
        $disciplineStatus = ($discipline['active'] ?? false) === true ? 'SUSPENDED' : 'Eligible';
        $situation = '<div class="split-list"><p><span>Availability</span><strong>' . WebView::e($availabilityText) . '</strong></p><p><span>Disciplinary eligibility</span><strong>' . WebView::e($disciplineStatus) . '</strong></p><p><span>Readiness</span><strong>' . WebView::e($readinessLabel) . '</strong></p><p><span>On-pitch role</span><strong>' . WebView::e($onPitchRole['role_label'] ?? 'Safe default') . '</strong></p><p><span>Training focus</span><strong>' . WebView::e(CareerLabels::value($summary['training_focus'] ?? 'balanced')) . '</strong></p><p><span>Career priority</span><strong>' . WebView::e(CareerLabels::value($summary['priority'] ?? 'balanced')) . '</strong></p><p><span>Contract</span><strong>' . WebView::e($this->contractText($summary['current_contract'] ?? null)) . '</strong></p><p><span>Career outlook</span><strong>' . WebView::e(CareerLabels::value(((array) ($summary['career_outlook'] ?? []))['category'] ?? null, 'Not available')) . '</strong></p><p><span>Balance</span><strong>' . WebView::e($this->money((int) ($finance['balance'] ?? 0))) . '</strong></p><p><span>Lifestyle</span><strong>' . WebView::e($financialContext['label'] ?? 'Starting out') . '</strong></p></div><p class="muted">' . WebView::e($financialContext['description'] ?? '') . '</p>';
        if ($positionFocus !== '') {
            $situation = str_replace('</div><p class="muted">', '<p><span>Position development</span><strong>' . WebView::e(CareerLabels::position($positionContext['developing_position'])) . ' (' . (int) ($positionContext['progress'] ?? 0) . '%)</strong></p></div><p class="muted">', $situation);
        }
        $competitors = [];
        foreach ((array) (($summary['position_competition']['competitors'] ?? [])) as $competitor) {
            if (is_array($competitor)) { $competitors[] = (string) ($competitor['name'] ?? 'Teammate') . ' (' . CareerLabels::value($competitor['role'] ?? null, 'Squad') . ', OVR ' . (int) ($competitor['overall'] ?? 0) . ')'; }
        }
        $competitionDetail = $competitors === [] ? 'No direct same-position competitor currently listed.' : 'Closest competition: ' . implode(' · ', array_slice($competitors, 0, 3));
        $managerPanel = '<div class="stat-grid compact">' . WebView::stat('Football trust', CareerLabels::value($managerContext['trust_label'] ?? null, 'Not available')) . WebView::stat('Competition', CareerLabels::value($managerContext['competition_status'] ?? null, 'Not available')) . WebView::stat('Minutes', CareerLabels::value($managerContext['playing_time_status'] ?? null, 'Not enough evidence')) . '</div><p><strong>Expected usage:</strong> ' . WebView::e((string) ($managerContext['expected_usage'] ?? 'No established expectation')) . '</p><p>' . WebView::e($competitionDetail) . '</p><p class="muted">' . WebView::e((string) ($managerContext['feedback'] ?? 'Selection context follows role, form, readiness and competition.')) . '</p>';
        $nextLabel = (string) ($next['competition'] ?? 'Fixture');
        if (($next['round'] ?? null) !== null) { $nextLabel .= ' · ' . (string) $next['round']; }
        $nextContext = is_array($next['fixture_context'] ?? null) ? $next['fixture_context'] : [];
        if (($nextContext['display_label'] ?? null) !== null) { $nextLabel .= ' · ' . (string) $nextContext['display_label']; }
        $nextBody = $next === null ? WebView::emptyState('No upcoming fixture currently scheduled.') : '<div class="fixture-card"><span class="eyebrow">' . WebView::e($nextLabel) . '</span><strong>' . WebView::e($next['home_club'] ?? '') . ' <span>vs</span> ' . WebView::e($next['away_club'] ?? '') . '</strong><small>' . WebView::e($next['date'] ?? '') . '</small></div>';
        $international = (array) ($summary['international'] ?? []);
        $social = (array) ($summary['social'] ?? []);
        $socialBody = '<div class="split-list"><p><span>Public profile</span><strong>' . WebView::e($social['public_profile_label'] ?? 'Unknown') . '</strong></p><p><span>Club standing</span><strong>' . WebView::e($social['club_standing_label'] ?? 'New Arrival') . '</strong></p><p><span>Supporters</span><strong>' . WebView::e($social['supporter_sentiment'] ?? 'Neutral') . '</strong></p><p><span>Manager relationship</span><strong>' . WebView::e($social['manager_relationship'] ?? 'Professional') . '</strong></p></div><p>' . WebView::link('relationships', ['save' => $saveId], 'View relationships', 'button button-secondary') . '</p>';
        $pulse = (array) ($summary['pulse'] ?? []);
        $pulseFeed = '';
        foreach ((array) ($summary['pulse_feed'] ?? []) as $item) { if (is_array($item)) { $pulseFeed .= '<li><strong>' . WebView::e($item['actor_name'] ?? 'Football world') . '</strong> ' . WebView::e($item['text'] ?? '') . '</li>'; } }
        $pulseBody = '<div class="stat-grid compact">' . WebView::stat('Audience', $pulse['audience_band'] ?? 'Local Following') . WebView::stat('Following', $pulse['followers_label'] ?? '120') . '</div>' . ($pulseFeed === '' ? WebView::emptyState('Your football story is only starting to get noticed.') : '<ul class="fixture-list">' . $pulseFeed . '</ul>') . '<p>' . WebView::link('pulse', ['save' => $saveId], 'Open Pulse', 'button button-secondary') . '</p>';
        $internationalBody = '<div class="split-list"><p><span>Country</span><strong>' . WebView::e($international['country'] ?? $summary['player']['primary_nation_id'] ?? '') . '</strong></p><p><span>Selection</span><strong>' . WebView::e(CareerLabels::value($international['selection_status'] ?? 'not_selected')) . '</strong></p><p><span>Caps</span><strong>' . WebView::e((int) (($international['stats']['caps'] ?? 0))) . '</strong></p></div>';
        $clubBody = $clubContext === null ? WebView::emptyState('League position is not available for this fixture context.') : '<div class="stat-grid compact">' . WebView::stat('Position', $clubContext['position'] ?? '—') . WebView::stat('Played', $clubContext['played'] ?? 0) . WebView::stat('Points', $clubContext['points'] ?? 0) . '</div>';
        $loanPanel = $activeLoan === null ? '' : WebView::section('ACTIVE LOAN', 'Temporary playing registration', '<p><strong>Playing for:</strong> ' . WebView::e($activeLoan['loan_club']['name'] ?? 'Loan Club') . '</p><p><strong>Parent Contract:</strong> ' . WebView::e($activeLoan['parent_club']['name'] ?? 'Parent Club') . '</p><p><strong>Return:</strong> ' . WebView::e($activeLoan['scheduled_end_date'] ?? 'Season end') . ' · <strong>Expected role:</strong> ' . WebView::e(CareerLabels::value($activeLoan['loan_role'] ?? null)) . '</p><p class="muted">Wage, Contract expiry and Career attachment remain with the parent Club. Selection and Match statistics use the loan Club.</p>');
        $clubSeasonBody = $clubSeason === null
            ? WebView::emptyState('Club Season stakes are not available while you are without a Club.')
            : '<div class="stat-grid compact">'
                . WebView::stat('Expectation', CareerLabels::value($clubSeason['expectation'] ?? null, 'Stable Season'))
                . WebView::stat('Progress', CareerLabels::value($clubSeason['progress'] ?? null, 'Not available'))
                . WebView::stat('Pressure', CareerLabels::value($clubSeason['pressure'] ?? null, 'Normal'))
                . '</div><p class="muted">'
                . WebView::e(CareerLabels::value($clubSeason['season']['phase'] ?? null, 'Current Season'))
                . ' · League position ' . WebView::e($clubSeason['league']['position'] ?? '—')
                . '</p>';
        if ($clubSeason !== null && (($clubSeason['important_fixtures'] ?? []) !== [])) {
            $important = (array) $clubSeason['important_fixtures'][0];
            $clubSeasonBody .= '<p><strong>Important next fixture:</strong> ' . WebView::e(($important['date'] ?? '') . ' · ' . ($important['opponent'] ?? 'Opponent') . ' · ' . CareerLabels::value($important['reason'] ?? null, 'Season stakes')) . '</p>';
        }
        $careerMemoryPanel = $nextMilestone === null ? '' : WebView::section('CAREER MEMORY', 'Next factual landmark', '<p><strong>Approaching ' . WebView::e($nextMilestone['threshold'] . ' ' . $nextMilestone['label']) . '</strong> · ' . WebView::e($nextMilestone['remaining']) . ' to go.</p><p class="muted">This is a record of the football already played, not a quest or reward.</p>');
        foreach ([['label' => 'Cup', 'key' => 'cup'], ['label' => 'Europe', 'key' => 'europe']] as $knockout) {
            $context = is_array($clubSeason[$knockout['key']] ?? null) ? $clubSeason[$knockout['key']] : null;
            if ($context !== null) {
                $clubSeasonBody .= '<p><strong>' . $knockout['label'] . ':</strong> ' . WebView::e($context['competition'] ?? $knockout['label']) . ' · ' . WebView::e(CareerLabels::value($context['status'] ?? null, 'Not started')) . '</p>';
            }
        }
        $careerDirectionPanel = '';
        if (($direction['actionable'] ?? false) === true || in_array($attachment['state'] ?? '', ['strong_connection', 'club_figure'], true)) {
            $directionReasons = implode(' · ', array_map('strval', (array) ($direction['reasons'] ?? [])));
            $careerDirectionBody = '<div class="stat-grid compact">'
                . WebView::stat('Direction', $direction['label'] ?? 'Developing')
                . WebView::stat('Club connection', $attachment['label'] ?? 'No current Club')
                . '</div><p>' . WebView::e($direction['description'] ?? '') . '</p>'
                . (($directionReasons === '') ? '' : '<p class="muted">' . WebView::e($directionReasons) . '</p>');
            $careerDirectionPanel = WebView::section('CAREER DIRECTION', 'Context for the next chapter', $careerDirectionBody);
        }
        $seasonReviewLink = $this->latestCompletedSeasonId($summary) === null ? '' : WebView::link('season-review', ['save' => $saveId], 'Season Review');
        $primaryAction = $this->primaryCareerAction($saveId, $summary, $session, $next, $homeContext);
        $actions = '<div class="action-grid">' . $this->careerHomeQuickLinks($saveId, $homeContext) . '</div>';
        $actions .= $this->contextActions($saveId, $summary, $session) . WebView::form('save_exit', 'Save & Exit', ['save' => $saveId], 'button button-secondary', 'data-busy');
        $now = is_array($homeContext['current_status'] ?? null) ? $homeContext['current_status'] : [];
        $playing = is_array($homeContext['playing_status'] ?? null) ? $homeContext['playing_status'] : [];
        $nowBody = '<div class="stat-grid compact">' . WebView::stat('Availability', $now['label'] ?? 'Available') . WebView::stat('Squad role', CareerLabels::value($playing['role'] ?? null, 'Not set')) . WebView::stat('Appearances', $playing['appearances'] ?? 0) . WebView::stat('Minutes', $playing['minutes'] ?? 0) . '</div><p>' . WebView::e($now['explanation'] ?? '') . '</p><p class="muted">' . WebView::e($playing['explanation'] ?? '') . '</p>';
        $attention = $this->careerHomeAttention($saveId, (array) ($homeContext['needs_attention'] ?? []));
        $story = $this->careerHomeStory($saveId, (array) ($homeContext['recent_story'] ?? []));
        $recentResult = $this->careerHomeRecentResult($saveId, is_array($homeContext['recent_match'] ?? null) ? $homeContext['recent_match'] : null);
        $nextUp = '<div class="next-up-action">' . $primaryAction . '<p class="muted">' . WebView::e($homeContext['next_up']['action']['why'] ?? '') . '</p></div>' . $nextBody;
        $retired = ($homeContext['header']['career_state'] ?? 'active') === 'retired';
        $mainPanels = $retired
            ? WebView::section('CAREER COMPLETE', 'Your playing Career is closed', '<p>The final playing record is preserved. Explore the Career Legacy, Trophy Room, and Season Reviews below.</p><div class="form-actions">' . WebView::link('legacy', ['save' => $saveId], 'Open Career Legacy', 'button button-primary') . WebView::link('trophies', ['save' => $saveId], 'Trophy Room') . $seasonReviewLink . '</div>')
                . WebView::section('DEVELOPMENT', 'Final progression context', $this->progressionSection($progression))
                . WebView::section('FINAL SEASON', $snapshot['summary']['current_season_label'] ?? 'Final Season', $seasonBody)
                . WebView::section('CLUB', $club['name'] ?? 'Final Club', $clubBody)
                . WebView::section('INTERNATIONAL DUTY', 'National-team record', $internationalBody)
                . WebView::section('PULSE', 'Recent football reaction', $pulseBody)
            : WebView::section('CURRENT SEASON', $snapshot['summary']['current_season_label'] ?? 'Current Season', $seasonBody) . WebView::section('DEVELOPMENT', 'What is changing and why', $this->progressionSection($progression, false, WebView::link('training', ['save' => $saveId], 'Open Training', 'button button-secondary'))) . $loanPanel . $racePanel . $careerMemoryPanel . $captaincyPanel . $setPiecePanel . $recoveryPanel . $disciplinePanel . WebView::section('CLUB SEASON', 'What the Club is trying to achieve', $clubSeasonBody) . WebView::section('READINESS', 'Between Matches', $readinessPanel) . WebView::section('MANAGER / SQUAD STATUS', 'Your place in the team', $managerPanel) . WebView::section('CLUB', $club['name'] ?? 'Free Agent', $clubBody) . WebView::section('INTERNATIONAL DUTY', 'National-team context', $internationalBody) . WebView::section('PUBLIC CONTEXT', 'Football reputation', $socialBody) . WebView::section('PULSE', 'Trending on Pulse', $pulseBody);
        $decisionHubPanel = $this->careerDecisionHubSection($saveId, (array) ($homeContext['decision_hub'] ?? []), $session);
        $sidePanels = WebView::section('CAREER SITUATION', 'Your direction', $situation) . $decisionHubPanel . $careerDirectionPanel . WebView::section('ACTIONS', 'Explore your Career', $actions);
        $body = $this->careerIdentityFromSummary($summary) . $profile . WebView::section('NEXT UP', 'Your most important next step', $nextUp, 'career-home-next') . $recentResult . WebView::section('CURRENT STATUS', 'What is happening now', $nowBody) . $attention . $story . '<div class="dashboard-grid"><div class="dashboard-main">' . $mainPanels . '</div><aside class="dashboard-side">' . $sidePanels . '</aside></div>';

        return $this->html('Career Home', $body, $saveId, 'home', 200, $session);
    }

    private function career(string $saveId, array &$session): array
    {
        $snapshot = $this->snapshot($saveId, $this->database($saveId));
        $summary = $snapshot['summary'];
        $player = (array) ($summary['player'] ?? []);
        $history = $this->careerSeasonStories($saveId, (array) ($summary['season_history'] ?? []));
        $roleHistory = $this->careerRoleHistory((array) ($summary['role_history'] ?? []));
        $developmentHistory = $this->careerDevelopmentHistory((array) ($summary['development_history'] ?? []));
        $careerHighlights = $this->careerHighlights((array) ($summary['legacy'] ?? []));
        $cupHistory = '';
        foreach ((array) ($summary['cup_history'] ?? []) as $row) {
            if (!is_array($row)) { continue; }
            $status = (string) ($row['club_status'] ?? 'active');
            $statusLabel = $status === 'eliminated' ? 'Eliminated' : (($row['status'] ?? '') === 'completed' ? 'Completed' : 'In progress');
            $cupHistory .= '<li><strong>' . WebView::e($row['season_id'] ?? '') . '</strong> · ' . WebView::e($row['competition_name'] ?? 'Domestic Cup') . ' · ' . WebView::e($statusLabel) . '</li>';
        }
        $cupHistory = $cupHistory === '' ? WebView::emptyState('No domestic cup history yet.') : '<ul class="timeline">' . $cupHistory . '</ul>';
        $europeHistory = '';
        foreach ((array) ($summary['europe_history'] ?? []) as $row) {
            if (!is_array($row)) { continue; }
            $status = (string) ($row['club_status'] ?? 'active');
            $statusLabel = $status === 'eliminated' ? 'Eliminated' : (($row['status'] ?? '') === 'completed' ? 'Completed' : 'In progress');
            $europeHistory .= '<li><strong>' . WebView::e($row['season_id'] ?? '') . '</strong> · ' . WebView::e($row['competition_name'] ?? 'European Competition') . ' · ' . WebView::e($statusLabel) . '</li>';
        }
        $europeHistory = $europeHistory === '' ? WebView::emptyState('No European history yet.') : '<ul class="timeline">' . $europeHistory . '</ul>';
        $movement = '';
        foreach ((array) ($summary['movement_history'] ?? []) as $row) {
            if (!is_array($row)) { continue; }
            $type = (string) ($row['type'] ?? 'movement');
            $label = match ($type) {
                'transfer' => 'Transfer',
                'loan' => 'Loan',
                'loan_return' => 'Loan return',
                'club_promoted' => 'Club promoted',
                'club_relegated' => 'Club relegated',
                default => CareerLabels::value($type, 'Club movement'),
            };
            $from = trim((string) ($row['from_club'] ?? ''));
            $to = trim((string) ($row['to_club'] ?? ($row['club']['name'] ?? '')));
            $path = $from !== '' || $to !== '' ? ' · ' . ($from === '' ? 'Club' : $from) . ' → ' . ($to === '' ? 'Club' : $to) : '';
            $season = ($row['season_id'] ?? null) === null ? '' : ' · ' . (string) $row['season_id'];
            $movement .= '<li class="career-movement-item"><strong>' . WebView::e($row['date'] ?? 'Recorded') . '</strong><span class="career-movement-type">' . WebView::e($label) . '</span><span>' . WebView::e($path === '' ? 'Career movement' : ltrim($path, ' ·')) . WebView::e($season) . '</span></li>';
        }
        $movement = $movement === '' ? WebView::emptyState('No movement recorded yet.') : '<ul class="timeline">' . $movement . '</ul>';
        $positionHistory = '';
        foreach ((array) ($summary['position_history'] ?? []) as $row) {
            if (!is_array($row)) { continue; }
            $positionHistory .= '<li><strong>' . WebView::e($row['occurred_date'] ?? '') . '</strong> ' . WebView::e(CareerLabels::position($row['from_position'] ?? null)) . ' → ' . WebView::e(CareerLabels::position($row['to_position'] ?? null)) . '</li>';
        }
        $positionHistory = $positionHistory === '' ? WebView::emptyState('No permanent position changes yet.') : '<ul class="timeline">' . $positionHistory . '</ul>';
        $life = '';
        foreach ((array) ($summary['career_life_history'] ?? []) as $row) { if (is_array($row)) { $life .= '<li><strong>' . WebView::e($row['date'] ?? '') . '</strong> ' . WebView::e(((array) ($row['consequence'] ?? []))['history'] ?? $row['title'] ?? 'Career moment') . '</li>'; } }
        $life = $life === '' ? WebView::emptyState('No off-pitch milestones yet.') : '<ul class="timeline">' . $life . '</ul>';
        $decisionHistory = '';
        foreach ((array) ($summary['decision_history'] ?? []) as $decision) { if (is_array($decision) && trim((string) ($decision['outcome'] ?? '')) !== '') { $decisionHistory .= '<li><strong>' . WebView::e($decision['date'] ?? 'Recorded') . '</strong> ' . WebView::e($decision['outcome']) . '</li>'; } }
        $decisionHistory = $decisionHistory === '' ? WebView::emptyState('No significant Career decisions have been resolved yet.') : '<ul class="timeline">' . $decisionHistory . '</ul>';
        $socialHistory = '';
        foreach ((array) ($summary['social_history'] ?? []) as $row) { if (is_array($row)) { $socialHistory .= '<li><strong>' . WebView::e($row['event_date'] ?? '') . '</strong> ' . WebView::e($row['headline'] ?? 'Football social milestone') . '</li>'; } }
        $socialHistory = $socialHistory === '' ? WebView::emptyState('No public or relationship milestones yet.') : '<ul class="timeline">' . $socialHistory . '</ul>';
        $careerContext = is_array($summary['career_context'] ?? null) ? $summary['career_context'] : [];
        $captaincy = is_array($summary['captaincy'] ?? null) ? $summary['captaincy'] : [];
        $journeyRows = '';
        foreach ((array) ($careerContext['club_journey'] ?? []) as $clubChapter) {
            if (!is_array($clubChapter)) { continue; }
            $journeyRows .= '<li><strong>' . WebView::e($clubChapter['club_name'] ?? 'Club') . '</strong> · ' . WebView::e(implode(', ', array_map('strval', (array) ($clubChapter['seasons'] ?? [])))) . ' · ' . (int) ($clubChapter['appearances'] ?? 0) . ' apps · ' . (int) ($clubChapter['goals'] ?? 0) . ' goals · ' . (int) ($clubChapter['assists'] ?? 0) . ' assists</li>';
        }
        $journeyBody = $journeyRows === '' ? WebView::emptyState('No Club journey recorded yet.') : '<ul class="timeline">' . $journeyRows . '</ul>';
        $breakthrough = is_array($careerContext['breakthrough_club'] ?? null) ? $careerContext['breakthrough_club'] : null;
        $journeyNote = $breakthrough === null ? '' : '<p class="muted">Breakthrough Club: ' . WebView::e($breakthrough['club_name'] ?? 'Recorded Club') . '</p>';
        $captaincyHistory = '';
        foreach ((array) ($captaincy['history'] ?? []) as $appointment) {
            if (!is_array($appointment)) { continue; }
            $captaincyHistory .= '<li><strong>' . WebView::e($appointment['appointed_date'] ?? 'Recorded') . '</strong> · ' . WebView::e($appointment['captain_player_id'] === ($summary['player']['id'] ?? null) ? 'Club captain' : 'Vice-Captain') . '</li>';
        }
        $captaincyBody = $captaincyHistory === '' ? WebView::emptyState('No historical captaincy appointment is recorded.') : '<ul class="timeline">' . $captaincyHistory . '</ul>';
        $body = $this->careerIdentityFromSummary($summary) . '<div class="page-heading career-story-heading"><div><div class="eyebrow">CAREER STORY</div><h1>' . WebView::e($player['preferred_name'] ?? 'Player') . '</h1><p>' . WebView::e(CareerLabels::position($player['primary_position'] ?? null)) . ' · OVR ' . WebView::e($summary['current_ovr'] ?? '—') . ' · ' . WebView::e($snapshot['summary']['current_season_label'] ?? 'Current Season') . '</p></div>' . WebView::portrait($this->portraitUrl($saveId, (string) ($player['id'] ?? ''), 'career', 128), 'Player portrait', 'portrait portrait-medium') . '</div>';
        $reviewAction = $this->latestCompletedSeasonId($summary) === null ? WebView::emptyState('A Season review will appear after a completed Season.') : WebView::link('season-review', ['save' => $saveId], 'Open Season Review', 'button button-secondary');
        $body .= '<div class="dashboard-grid"><div class="dashboard-main">' . WebView::section('CURRENT SEASON', $snapshot['summary']['current_season_label'] ?? 'Current Season', $this->seasonFacts($summary), 'career-current-season') . WebView::section('CAREER ARC', 'From first Season to now', '<p class="career-arc-lead">Completed Seasons are the durable record of how the player developed. The current Season stays separate because it is still actionable.</p><div class="career-arc-facts"><span><small>Seasons recorded</small><strong>' . count((array) ($summary['season_history'] ?? [])) . '</strong></span><span><small>Clubs recorded</small><strong>' . count((array) ($careerContext['club_journey'] ?? [])) . '</strong></span><span><small>Current OVR</small><strong>' . WebView::e($summary['current_ovr'] ?? '—') . '</strong></span></div>') . WebView::section('SEASON HISTORY', 'The Career, season by season', $history, 'career-season-history') . WebView::section('ROLE HISTORY', 'How responsibility changed', $roleHistory, 'career-role-history') . WebView::section('DEVELOPMENT HISTORY', 'Recorded progression only', $developmentHistory, 'career-development-history') . WebView::section('CAREER HIGHLIGHTS', 'Awards, trophies and milestones', $careerHighlights, 'career-highlights') . WebView::section('CLUB JOURNEY', 'Chronological senior record', $journeyBody . $journeyNote) . WebView::section('DOMESTIC CUP HISTORY', 'Knockout record', $cupHistory) . WebView::section('EUROPEAN HISTORY', 'Continental record', $europeHistory) . '</div><aside class="dashboard-side">' . WebView::section('CLUB CAPTAINCY', 'Meaningful Club appointments', $captaincyBody) . WebView::section('MOVEMENT HISTORY', 'Clubs', $movement) . WebView::section('POSITION HISTORY', 'Permanent football evolution', $positionHistory) . WebView::section('OFF-PITCH LIFE', 'Milestones', $life) . WebView::section('CAREER DECISIONS', 'Significant choices and outcomes', $decisionHistory) . WebView::section('FOOTBALL SOCIAL HISTORY', 'Public milestones', $socialHistory) . WebView::section('SEASON REVIEW', 'Year-end reflection', $reviewAction) . WebView::section('CAREER ACHIEVEMENTS', 'Read-only record', WebView::link('trophies', ['save' => $saveId], 'Open Trophy Room', 'button button-secondary')) . WebView::section('PROFILE', 'Appearance', WebView::link('appearance', ['save' => $saveId], 'Customize appearance', 'button button-secondary')) . '</aside></div>';

        return $this->html('Career', $body, $saveId, 'career', 200, $session);
    }

    /** @param array<string,mixed> $session */
    private function seasonReview(string $saveId, ?string $seasonId, array &$session): array
    {
        $database = $this->database($saveId);
        $snapshot = (new CareerPresentationService($this->services))->snapshot($database, $saveId, true);
        $review = (new CareerPresentationService($this->services))->seasonReview($database, $snapshot['summary'], $seasonId);
        if (($review['available'] ?? false) !== true) {
            $body = '<div class="page-heading"><div><div class="eyebrow">SEASON REVIEW</div><h1>No completed Season review</h1><p>This Career does not yet have a Season with enough canonical evidence to review.</p></div></div>' . WebView::section('CAREER REVIEW', 'Nothing to summarize yet', WebView::emptyState('Play through a Season and the review will use the recorded Career facts.')) . '<div class="form-actions">' . WebView::link('career', ['save' => $saveId], 'Back to Career', 'button button-secondary') . '</div>';

            return $this->html('Season Review', $body, $saveId, 'career', 200, $session);
        }
        $season = (array) ($review['season'] ?? []);
        $player = (array) ($review['player'] ?? []);
        $statistics = (array) ($review['statistics'] ?? []);
        $totals = (array) ($statistics['totals'] ?? []);
        $performance = (array) ($review['performance'] ?? []);
        $progression = (array) ($review['progression'] ?? []);
        $clubs = '';
        foreach ((array) ($review['club_journey'] ?? []) as $club) {
            if (is_array($club)) { $clubs .= '<li><strong>' . WebView::e($club['club_name'] ?? 'Club') . '</strong> · ' . WebView::e(CareerLabels::value($club['kind'] ?? null, 'Club')) . '</li>'; }
        }
        $clubs = $clubs === '' ? WebView::emptyState('No Club context is retained for this Season.') : '<ul class="timeline">' . $clubs . '</ul>';
        $competitionRows = '';
        foreach ((array) ($statistics['competitions'] ?? []) as $competition) {
            if (!is_array($competition)) { continue; }
            $stats = (array) ($competition['stats'] ?? []);
            $competitionRows .= '<article class="fixture-card"><strong>' . WebView::e($competition['competition'] ?? 'Competition') . '</strong><small>' . (int) ($stats['appearances'] ?? 0) . ' apps · ' . (int) ($stats['minutes'] ?? 0) . ' min · ' . (int) ($stats['goals'] ?? 0) . ' goals · ' . (int) ($stats['assists'] ?? 0) . ' assists · rating ' . WebView::e($this->rating($stats['average_match_rating'] ?? null)) . '</small></article>';
        }
        $competitionRows = $competitionRows === '' ? WebView::emptyState('No completed competition statistics are available.') : $competitionRows;
        $development = '';
        foreach ((array) ($progression['development'] ?? []) as $entry) {
            if (!is_array($entry)) { continue; }
            $changes = [];
            foreach ((array) ($entry['attribute_deltas'] ?? []) as $attribute => $delta) {
                $delta = (int) $delta;
                if ($delta !== 0) { $changes[] = CareerLabels::value($attribute, (string) $attribute) . ' ' . ($delta > 0 ? '+' : '') . $delta; }
            }
            $ovr = array_key_exists('before_ovr', $entry) && array_key_exists('after_ovr', $entry)
                ? ' · OVR ' . (int) $entry['before_ovr'] . ' → ' . (int) $entry['after_ovr']
                : '';
            $development .= '<li><strong>' . WebView::e($entry['date'] ?? 'Recorded') . '</strong>' . $ovr . ($changes === [] ? '' : ' · ' . WebView::e(implode(', ', $changes))) . '</li>';
        }
        $development = $development === '' ? WebView::emptyState('No Season-scoped development change is retained.') : '<ul class="timeline">' . $development . '</ul>';
        $positionDevelopment = '';
        foreach ((array) ($progression['position_changes'] ?? []) as $change) {
            if (is_array($change)) {
                $positionDevelopment .= '<li><strong>' . WebView::e($change['occurred_date'] ?? 'Recorded') . '</strong> · ' . WebView::e(CareerLabels::position($change['from_position'] ?? null)) . ' → ' . WebView::e(CareerLabels::position($change['to_position'] ?? null)) . '</li>';
            }
        }
        $positionDevelopment = $positionDevelopment === '' ? '' : '<p><strong>Position development</strong></p><ul class="timeline">' . $positionDevelopment . '</ul>';
        $roleHistory = '';
        foreach ((array) ($progression['role_history'] ?? []) as $roleEntry) {
            if (!is_array($roleEntry) || trim((string) ($roleEntry['role'] ?? '')) === '') {
                continue;
            }
            $roleHistory .= '<li><strong>' . WebView::e(CareerLabels::value($roleEntry['role'] ?? null)) . '</strong> · ' . WebView::e($roleEntry['occurred_date'] ?? 'Recorded') . '</li>';
        }
        $roleHistory = $roleHistory === '' ? WebView::emptyState('No Season-scoped role change is retained.') : '<p class="story-label">ROLE PATH</p><ul class="timeline season-role-history">' . $roleHistory . '</ul>';
        $events = '';
        foreach ((array) (($review['events']['movements'] ?? [])) as $event) {
            if (is_array($event)) { $events .= '<li><strong>' . WebView::e($event['date'] ?? 'Recorded') . '</strong> · ' . WebView::e(CareerLabels::value($event['type'] ?? null, 'Club movement')) . ' · ' . WebView::e($event['from_club'] ?? '') . ' → ' . WebView::e($event['to_club'] ?? '') . '</li>'; }
        }
        $events = $events === '' ? WebView::emptyState('No transfer or loan movement was recorded in this Season.') : '<ul class="timeline">' . $events . '</ul>';
        $achievements = '';
        foreach (['honours' => 'Honour', 'awards' => 'Award', 'records' => 'Record', 'milestones' => 'Milestone'] as $key => $label) {
            foreach ((array) (($review['achievements'][$key] ?? [])) as $item) {
                if (is_array($item)) { $achievements .= '<li><strong>' . WebView::e($label) . '</strong> · ' . WebView::e($item['label'] ?? CareerLabels::value($item['award_type'] ?? $item['metric'] ?? null, $label)) . '</li>'; }
            }
        }
        foreach ((array) (($review['achievements']['leaderboards'] ?? [])) as $standing) {
            if (is_array($standing) && ($standing['position'] ?? null) !== null) { $achievements .= '<li><strong>Leaderboard</strong> · ' . WebView::e($standing['competition'] ?? 'Competition') . ' ' . WebView::e(CareerLabels::value($standing['category'] ?? null)) . ': ' . (int) $standing['position'] . 'th (' . (int) ($standing['value'] ?? 0) . ')</li>'; }
        }
        $achievements = $achievements === '' ? WebView::emptyState('No honours, awards, records, milestones or final standings are recorded for this Season.') : '<ul class="timeline">' . $achievements . '</ul>';
        $internationalStats = is_array($statistics['international'] ?? null) ? $statistics['international'] : [];
        $internationalSection = '';
        if ($internationalStats !== []) {
            $internationalSection = WebView::section('INTERNATIONAL', 'Separate national-team evidence', '<div class="stat-grid compact">'
                . WebView::stat('Caps', $internationalStats['caps'] ?? 0)
                . WebView::stat('Starts', $internationalStats['starts'] ?? 0)
                . WebView::stat('Minutes', $internationalStats['minutes'] ?? 0)
                . WebView::stat('Goals', $internationalStats['goals'] ?? 0)
                . WebView::stat('Assists', $internationalStats['assists'] ?? 0)
                . '</div>');
        }
        $highlights = '';
        foreach ((array) ($review['highlights'] ?? []) as $highlight) { if (is_array($highlight)) { $highlights .= '<li>' . WebView::e($highlight['label'] ?? 'Career highlight') . '</li>'; } }
        $highlights = $highlights === '' ? WebView::emptyState('A quiet Season with no separately selected highlight.') : '<ul class="timeline">' . $highlights . '</ul>';
        $seasonLinks = '';
        foreach ((array) ($review['available_seasons'] ?? []) as $available) {
            if (is_array($available)) { $seasonLinks .= WebView::link('season-review', ['save' => $saveId, 'season' => $available['id'] ?? ''], (string) ($available['label'] ?? 'Season'), ($available['id'] ?? '') === ($season['id'] ?? '') ? 'button button-primary' : 'button button-secondary'); }
        }
        $statusLabel = ($season['completed'] ?? false) === true ? 'Completed Season' : 'Current Season · in progress';
        $body = '<div class="page-heading season-review-heading"><div><div class="eyebrow">SEASON REVIEW · ' . WebView::e($statusLabel) . '</div><h1>' . WebView::e($season['label'] ?? 'Season') . '</h1><p>' . WebView::e($player['name'] ?? 'Player') . ' · canonical Career reflection, not a Season score.</p><div class="form-actions">' . $seasonLinks . '</div></div></div>';
        $overview = '<div class="stat-grid season-overview-stats"><div class="stat"><span>Club appearances</span><strong>' . (int) ($totals['appearances'] ?? 0) . '</strong></div><div class="stat"><span>Starts</span><strong>' . (int) ($totals['starts'] ?? 0) . '</strong></div><div class="stat"><span>Minutes</span><strong>' . (int) ($totals['minutes'] ?? 0) . '</strong></div><div class="stat"><span>Goals</span><strong>' . (int) ($totals['goals'] ?? 0) . '</strong></div><div class="stat"><span>Assists</span><strong>' . (int) ($totals['assists'] ?? 0) . '</strong></div><div class="stat"><span>Assessment</span><strong>' . WebView::e(CareerLabels::value($performance['classification'] ?? null, 'Insufficient evidence')) . '</strong></div></div><p class="metric-note">' . WebView::e($performance['reason'] ?? 'Assessment uses retained canonical Season evidence.') . '</p>';
        $role = implode(' → ', array_map(static fn (mixed $value): string => CareerLabels::value($value), (array) ($progression['roles'] ?? [])));
        $role = $role === '' ? 'No Season role change retained' : $role;
        $seasonClubNames = [];
        foreach ((array) ($review['club_journey'] ?? []) as $clubContext) {
            if (is_array($clubContext) && trim((string) ($clubContext['club_name'] ?? '')) !== '') {
                $seasonClubNames[] = (string) $clubContext['club_name'];
            }
        }
        $seasonStory = '<div class="season-story-lead"><span class="eyebrow">CANONICAL SEASON SIGNAL</span><strong>' . WebView::e(CareerLabels::value($performance['classification'] ?? null, 'Insufficient evidence')) . '</strong><p>' . WebView::e($performance['reason'] ?? 'Assessment uses retained canonical Season evidence.') . '</p></div><div class="season-story-facts"><span><small>Club</small><strong>' . WebView::e($seasonClubNames === [] ? 'Not retained' : implode(' · ', $seasonClubNames)) . '</strong></span><span><small>Role path</small><strong>' . WebView::e($role) . '</strong></span><span><small>OVR change</small><strong>' . WebView::e(($progression['ovr_before'] ?? '—') . ' → ' . ($progression['ovr_after'] ?? '—')) . '</strong></span></div>';
        $body .= WebView::section('SEASON STORY', 'What this Season meant', $seasonStory, 'season-review-story') . '<div class="dashboard-grid"><div class="dashboard-main">' . WebView::section('OVERVIEW', 'What happened', $overview . WebView::section('CLUB JOURNEY', 'Where the Season was played', $clubs)) . WebView::section('STATISTICS', 'Competition breakdown', $competitionRows . '<p class="muted">Totals reconcile from the displayed competition evidence. International statistics remain separate.</p>') . $internationalSection . WebView::section('CAREER PROGRESSION', 'Development and role', '<p><strong>Role:</strong> ' . WebView::e($role) . '</p><p><strong>OVR:</strong> ' . WebView::e(($progression['ovr_before'] ?? '—') . ' → ' . ($progression['ovr_after'] ?? '—')) . '</p>' . $roleHistory . $development . $positionDevelopment) . WebView::section('ACHIEVEMENTS', 'Canonical Season facts', $achievements) . '</div><aside class="dashboard-side">' . WebView::section('KEY EVENTS', 'Movement and retained context', $events) . WebView::section('HIGHLIGHTS', 'Selected factual moments', $highlights) . WebView::section('OUTLOOK', 'Only for the current Season', ($review['outlook'] ?? null) === null ? WebView::emptyState('Historical reviews do not rewrite the past with the current outlook.') : '<p>' . WebView::e(CareerLabels::value(((array) $review['outlook'])['category'] ?? null, 'Recorded outlook')) . '</p>') . WebView::section('NEXT', 'Related Career surfaces', WebView::link('trophies', ['save' => $saveId], 'Trophy Room', 'button button-secondary') . WebView::link('career', ['save' => $saveId], 'Career History', 'button button-secondary')) . '</aside></div>';

        return $this->html('Season Review · ' . (string) ($season['label'] ?? 'Season'), $body, $saveId, 'career', 200, $session);
    }

    private function legacy(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $snapshot = (new CareerPresentationService($this->services))->snapshot($database, $saveId, true);
        $summary = $snapshot['summary'];
        $player = (array) ($summary['player'] ?? []);
        $legacy = is_array($summary['legacy'] ?? null) ? $summary['legacy'] : [];
        $traits = is_array($legacy['traits'] ?? null) ? $legacy['traits'] : [];
        $clubStats = is_array($legacy['club_stats'] ?? null) ? $legacy['club_stats'] : [];
        $international = is_array($legacy['international_stats'] ?? null) ? $legacy['international_stats'] : [];
        $retirement = is_array($legacy['retirement'] ?? null) ? $legacy['retirement'] : null;
        $span = is_array($legacy['career_span'] ?? null) ? $legacy['career_span'] : [];
        $finalClubId = (string) ($retirement['final_club_id'] ?? '');
        $finalClub = 'Free Agent';
        if ($finalClubId !== '' && $finalClubId !== 'free-agent') {
            $clubRepository = $this->services->clubModule()->service()->repository($database);
            $finalClub = $clubRepository->exists($finalClubId) ? $clubRepository->get($finalClubId)->canonicalName() : 'Historical Club';
        }
        $retirementPanel = $retirement === null ? '' : WebView::section('CAREER COMPLETE', 'Retired playing Career', '<p><strong>RETIRED</strong> · Final Club: ' . WebView::e($finalClub) . ' · Retirement Season: ' . WebView::e($span['retirement'] ?? $retirement['retirement_season_id'] ?? 'Recorded') . '</p><p>Career span: ' . WebView::e($span['start'] ?? 'Recorded') . ' to ' . WebView::e($span['retirement'] ?? $span['latest'] ?? 'Recorded') . ' · ' . WebView::e($span['seasons_played'] ?? 0) . ' Seasons played.</p>');
        $overview = '<div class="stat-grid"><div class="stat"><span>Club appearances</span><strong>' . WebView::e($clubStats['appearances'] ?? 0) . '</strong></div><div class="stat"><span>Club goals</span><strong>' . WebView::e($clubStats['goals'] ?? 0) . '</strong></div><div class="stat"><span>Club assists</span><strong>' . WebView::e($clubStats['assists'] ?? 0) . '</strong></div><div class="stat"><span>International caps</span><strong>' . WebView::e($international['caps'] ?? 0) . '</strong></div><div class="stat"><span>International goals</span><strong>' . WebView::e($international['goals'] ?? 0) . '</strong></div></div>';
        $clubs = (array) ($legacy['clubs'] ?? []);
        $clubJourney = (array) ($legacy['club_journey'] ?? []);
        $clubBody = $clubs === [] ? WebView::emptyState('No Club history yet.') : '<ul class="timeline">' . implode('', array_map(static fn (array $club): string => '<li>' . WebView::e($club['name'] ?? 'Club') . '</li>', $clubs)) . '</ul>';
        if ($clubJourney !== []) {
            $clubBody .= '<ul class="timeline">' . implode('', array_map(static fn (array $club): string => '<li><strong>' . WebView::e($club['club_name'] ?? 'Club') . '</strong> · ' . (int) ($club['season_count'] ?? 0) . ' Seasons · ' . (int) ($club['appearances'] ?? 0) . ' apps</li>', $clubJourney)) . '</ul>';
        }
        if (is_array($legacy['breakthrough_club'] ?? null)) { $clubBody .= '<p class="muted">Breakthrough Club: ' . WebView::e($legacy['breakthrough_club']['club_name'] ?? 'Recorded Club') . '</p>'; }
        if (($legacy['one_club_career'] ?? false) === true) { $clubBody .= '<p class="result-badge">One-Club Career</p>'; }
        foreach ((array) ($legacy['returns'] ?? []) as $return) { if (is_array($return)) { $clubBody .= '<p class="muted">Return to ' . WebView::e($return['club_name'] ?? 'former Club') . ' · ' . WebView::e($return['season'] ?? '') . '</p>'; } }
        $honours = (array) ($legacy['honours'] ?? []);
        $honourBody = $honours === [] ? WebView::emptyState('No earned honours yet. Participation-based honours appear after completed competitions.') : '<ul class="timeline">' . implode('', array_map(static fn (array $row): string => '<li><strong>' . WebView::e($row['season_id'] ?? '') . '</strong> · ' . WebView::e($row['label'] ?? 'Honour') . '</li>', $honours)) . '</ul>';
        $awards = (array) ($legacy['awards'] ?? []);
        $awardBody = $awards === [] ? WebView::emptyState('No individual awards yet. Awards resolve from completed domestic League evidence.') : '<ul class="timeline">' . implode('', array_map(static fn (array $row): string => '<li><strong>' . WebView::e($row['season_id'] ?? '') . '</strong> · ' . WebView::e(CareerLabels::value($row['award_type'] ?? null)) . ' · ' . WebView::e(($row['evidence']['competition_name'] ?? 'League')) . '</li>', $awards)) . '</ul>';
        $records = (array) ($legacy['records'] ?? []);
        $recordBody = $records === [] ? WebView::emptyState('No personal bests recorded yet.') : '<ul class="timeline">' . implode('', array_map(static fn (array $row): string => '<li>' . WebView::e(CareerLabels::value($row['metric'] ?? null)) . ' · <strong>' . WebView::e($row['value'] ?? 0) . '</strong></li>', $records)) . '</ul>';
        $milestones = (array) ($legacy['milestones'] ?? []);
        $milestoneBody = $milestones === [] ? WebView::emptyState('No numeric milestones reached yet.') : '<ul class="timeline">' . implode('', array_map(static fn (array $row): string => '<li><strong>' . WebView::e($row['occurred_date'] ?? '') . '</strong> · ' . WebView::e($row['label'] ?? 'Milestone') . '</li>', $milestones)) . '</ul>';
        $timeline = '';
        foreach ((array) ($legacy['career_timeline'] ?? []) as $item) {
            if (is_array($item)) { $timeline .= '<li><strong>' . WebView::e($item['date'] ?? 'Recorded') . '</strong> · ' . WebView::e($item['title'] ?? 'Career landmark') . '</li>'; }
        }
        $timelineBody = $timeline === '' ? WebView::emptyState('No dated landmark evidence is available yet.') : '<ul class="timeline">' . $timeline . '</ul>';
        $comebackLines = '';
        foreach ((array) ($legacy['injury_comebacks'] ?? []) as $episode) {
            if (!is_array($episode)) { continue; }
            $injury = is_array($episode['injury'] ?? null) ? $episode['injury'] : [];
            $line = CareerLabels::value($episode['significance'] ?? null, 'Recorded injury') . ' · ' . ($injury['start_date'] ?? 'Recorded') . ' → ' . ($episode['medical_end_date'] ?? $injury['recovery_date'] ?? 'recovery');
            $return = is_array($episode['first_match_back'] ?? null) ? $episode['first_match_back'] : null;
            if ($return !== null) { $line .= ' · first Match back ' . ($return['date'] ?? 'Recorded'); }
            $comebackLines .= '<li>' . WebView::e($line) . '</li>';
        }
        $comebackBody = $comebackLines === '' ? WebView::emptyState('No significant injury episode with retained comeback evidence.') : '<ul class="timeline">' . $comebackLines . '</ul>';
        $defining = '';
        foreach ((array) ($legacy['defining_seasons'] ?? []) as $season) {
            if (is_array($season)) { $defining .= '<li><strong>' . WebView::e($season['season_id'] ?? 'Season') . '</strong> · ' . WebView::e(implode(' · ', array_map('strval', (array) ($season['reasons'] ?? [])))) . '</li>'; }
        }
        $definingBody = $defining === '' ? WebView::emptyState('No defining Season has been established yet.') : '<ul class="timeline">' . $defining . '</ul>';
        $identity = (array) ($traits['established'] ?? []);
        $identityBody = $identity === [] ? WebView::emptyState('No established playing identity is supported by the recorded Career evidence.') : '<ul class="timeline">' . implode('', array_map(static fn (array $trait): string => '<li><strong>' . WebView::e($trait['label'] ?? 'Football identity') . '</strong> · ' . WebView::e($trait['description'] ?? '') . '</li>', $identity)) . '</ul>';
        $legacyLinks = WebView::link('trophies', ['save' => $saveId], 'Open Trophy Room', 'button button-secondary');
        if ($this->latestCompletedSeasonId($summary) !== null) { $legacyLinks .= WebView::link('season-review', ['save' => $saveId], 'Open Season Review', 'button button-secondary'); }
        $body = '<div class="page-heading"><div><div class="eyebrow">CAREER LEGACY</div><h1>' . WebView::e($player['preferred_name'] ?? 'Player') . '</h1><p>Descriptive achievement derived from canonical football facts.</p><p>' . $legacyLinks . '</p></div>' . WebView::portrait($this->portraitUrl($saveId, (string) ($player['id'] ?? ''), 'career', 128), 'Player portrait', 'portrait portrait-medium') . '</div>';
        $body .= WebView::section('CAREER OVERVIEW', 'The record so far', $overview) . '<div class="dashboard-grid"><div class="dashboard-main">' . WebView::section('CAREER TIMELINE', 'Meaningful dated moments only', $timelineBody) . WebView::section('INJURY & COMEBACKS', 'Significant recorded episodes', $comebackBody) . WebView::section('PLAYING IDENTITY', 'What the Career demonstrated', $identityBody) . WebView::section('HONOURS', 'Competition achievements', $honourBody) . WebView::section('INDIVIDUAL AWARDS', 'Season recognition', $awardBody) . WebView::section('RECORDS & PERSONAL BESTS', 'Career-era evidence', $recordBody) . WebView::section('DEFINING SEASONS', 'Selected from canonical Season aggregates', $definingBody) . '</div><aside class="dashboard-side">' . WebView::section('CLUBS', 'Career chapters', $clubBody) . WebView::section('MILESTONES', 'Defining numbers', $milestoneBody) . WebView::section('INTERNATIONAL CAREER', 'National-team record', '<p>' . WebView::e($international['caps'] ?? 0) . ' caps · ' . WebView::e($international['goals'] ?? 0) . ' goals</p>' . WebView::link('international', ['save' => $saveId], 'Open International', 'button button-secondary')) . '</aside></div>';

        $body = $retirementPanel . $body;
        return $this->html('Career Legacy', $body, $saveId, 'legacy', 200, $session);
    }

    private function trophyRoom(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $presentation = new CareerPresentationService($this->services);
        $summary = $presentation->trophyRoomSummary($database, $saveId);
        $player = (array) ($summary['player'] ?? []);
        $achievements = $presentation->achievementSummary($summary);
        $counts = (array) ($achievements['counts'] ?? []);

        $rows = static function (array $items, callable $line, string $empty): string {
            if ($items === []) {
                return WebView::emptyState($empty);
            }

            return '<ul class="timeline">' . implode('', array_map($line, $items)) . '</ul>';
        };
        $clubHonours = $rows((array) ($achievements['club_honours'] ?? []), static fn (array $row): string => '<li><strong>' . WebView::e($row['season'] ?? 'Recorded Season') . '</strong> · ' . WebView::e($row['label'] ?? 'Club honour') . ' · ' . WebView::e($row['club'] ?? 'Recorded Club') . '</li>', 'No Club honours yet. Participation-based honours appear after a completed competition and recorded appearance.');
        $internationalHonours = $rows((array) ($achievements['international_honours'] ?? []), static fn (array $row): string => '<li><strong>' . WebView::e($row['season'] ?? 'Recorded Season') . '</strong> · ' . WebView::e($row['label'] ?? 'International honour') . '</li>', 'No supported international honours are recorded yet.');
        $awards = $rows((array) ($achievements['individual_awards'] ?? []), static fn (array $row): string => '<li><strong>' . WebView::e($row['season'] ?? 'Recorded Season') . '</strong> · ' . WebView::e($row['label'] ?? 'Individual award') . ' · ' . WebView::e($row['competition'] ?? 'League') . ' · ' . WebView::e($row['club'] ?? 'Recorded Club') . '</li>', 'No individual awards yet. Awards appear only from canonical completed-Season evidence.');
        $records = $rows((array) ($achievements['career_records'] ?? []), static fn (array $row): string => '<li>' . WebView::e($row['label'] ?? 'Career total') . ' · <strong>' . WebView::e($row['value'] ?? 0) . '</strong></li>', 'No Career totals are recorded yet.');
        $bests = $rows((array) ($achievements['personal_bests'] ?? []), static fn (array $row): string => '<li><strong>' . WebView::e($row['label'] ?? 'Personal best') . '</strong> · ' . WebView::e($row['value'] ?? 'Recorded') . ' · ' . WebView::e($row['season'] ?? 'Recorded Season') . ' · ' . WebView::e($row['club'] ?? 'Recorded Club') . '</li>', 'No personal bests are recorded yet.');
        $bestSeasons = $rows((array) ($achievements['best_seasons'] ?? []), static fn (array $row): string => '<li><strong>' . WebView::e($row['label'] ?? 'Best Season category') . '</strong> · ' . WebView::e($row['value'] ?? 'Recorded') . ' · ' . WebView::e($row['season'] ?? 'Recorded Season') . ' · ' . WebView::e($row['club'] ?? 'Recorded Club') . '</li>', 'No Best Season category has enough recorded evidence yet.');
        $milestones = $rows((array) ($achievements['milestones'] ?? []), static fn (array $row): string => '<li><strong>' . WebView::e($row['occurred_date'] ?? 'Recorded') . '</strong> · ' . WebView::e($row['label'] ?? 'Career milestone') . ' · ' . WebView::e($row['season'] ?? 'Recorded Season') . '</li>', 'No meaningful Career milestones are recorded yet.');
        $journey = $rows((array) ($achievements['club_journey'] ?? []), static fn (array $row): string => '<li><strong>' . WebView::e($row['club_name'] ?? 'Club') . '</strong> · ' . WebView::e(implode(', ', array_map('strval', (array) ($row['seasons'] ?? [])))) . ' · ' . (int) ($row['appearances'] ?? 0) . ' apps</li>', 'No Club journey is recorded yet.');
        $captaincyHistory = [];
        foreach ((array) (($achievements['captaincy'] ?? [])['history'] ?? []) as $appointment) {
            if (is_array($appointment) && ($appointment['captain_player_id'] ?? null) === ($player['id'] ?? null)) {
                $captaincyHistory[] = $appointment;
            }
        }
        $captaincy = $rows($captaincyHistory, static fn (array $row): string => '<li><strong>' . WebView::e($row['appointed_date'] ?? 'Recorded') . '</strong> · Club captain appointment recorded.</li>', 'No Club captaincy appointment is recorded. Captaincy is shown separately and does not turn an honour into a “trophy as captain” claim.');
        $retired = ($achievements['career_state'] ?? 'active') === 'retired' ? WebView::section('CAREER COMPLETE', 'Retired playing Career', '<p>The Trophy Room remains available as a read-only view of the final canonical record.</p>') : '';
        $totals = '<div class="stat-grid">' . WebView::stat('Club honours', $counts['club_honours'] ?? 0) . WebView::stat('International honours', $counts['international_honours'] ?? 0) . WebView::stat('Individual awards', $counts['individual_awards'] ?? 0) . WebView::stat('Personal bests', $counts['personal_bests'] ?? 0) . WebView::stat('Milestones', $counts['milestones'] ?? 0) . '</div>';
        $body = $this->careerIdentityFromSummary($summary) . '<div class="page-heading"><div><div class="eyebrow">TROPHY ROOM · CAREER RECORDS</div><h1>' . WebView::e($player['preferred_name'] ?? 'Player') . '</h1><p>Read-only presentation of canonical honours, awards, records, personal bests and milestones.</p></div>' . WebView::portrait($this->portraitUrl($saveId, (string) ($player['id'] ?? ''), 'career', 128), 'Player portrait', 'portrait portrait-medium') . '</div>';
        $body .= $retired . WebView::section('CAREER ACHIEVEMENTS', 'The record so far', $totals) . '<div class="dashboard-grid"><div class="dashboard-main">' . WebView::section('CLUB HONOURS', 'Competition achievements', $clubHonours) . WebView::section('INTERNATIONAL HONOURS', 'Supported national-team achievements', $internationalHonours) . WebView::section('INDIVIDUAL AWARDS', 'Season recognition', $awards) . WebView::section('CAREER RECORDS', 'Controlled Player totals', $records) . WebView::section('PERSONAL BESTS', 'Canonical Season evidence', $bests) . WebView::section('BEST SEASONS', 'Explicit factual categories', $bestSeasons) . '</div><aside class="dashboard-side">' . WebView::section('MILESTONES', 'Meaningful Career facts', $milestones) . WebView::section('CLUB JOURNEY', 'Achievement context by Club', $journey) . WebView::section('CAPTAINCY CONTEXT', 'Separate canonical appointments', $captaincy) . WebView::section('CAREER TIMELINE', 'Chronological story', WebView::link('legacy', ['save' => $saveId], 'Open Career Timeline', 'button button-secondary')) . '</aside></div>';
        return $this->html('Trophy Room & Career Records', $body, $saveId, 'trophies', 200, $session);
    }

    private function market(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $presentation = new CareerPresentationService($this->services);
        $snapshot = $presentation->snapshot($database, $saveId, false);
        $summary = $snapshot['summary'];
        $hub = $presentation->careerDecisionHub($summary, $snapshot['date']);
        if (($summary['career_state'] ?? 'active') === 'retired') {
            $body = $this->careerIdentityFromSummary($summary) . '<div class="page-heading"><div><div class="eyebrow">TRANSFER MARKET</div><h1>Career complete</h1><p>The playing Career is retired. No new playing offers or movement requests are available.</p></div></div>' . $this->careerDecisionHubSection($saveId, $hub, $session) . WebView::section('MARKET STATUS', 'Read-only', WebView::emptyState('Your final Club, Contracts, and Career movement remain available in Legacy and Career History.')) . '<div class="form-actions">' . WebView::link('legacy', ['save' => $saveId], 'Open Career Legacy', 'button button-primary') . WebView::link('home', ['save' => $saveId], 'Career Home') . '</div>';
            return $this->html('Transfer Market', $body, $saveId, 'market', 200, $session);
        }
        $market = (array) ($summary['market'] ?? []);
        $playerId = (string) (($summary['player']['id'] ?? ''));
        $opportunities = $playerId === '' ? [] : (new CareerOpportunityRepository($database))->openForPlayer(new \Goal\Legacy\Modules\Player\Domain\PlayerId($playerId), $snapshot['date']);
        $cards = '';
        foreach ($opportunities as $opportunity) {
            if (!in_array($opportunity->type()->value, ['transfer_interest', 'contract_renewal', 'loan'], true)) { continue; }
            $context = $opportunity->context();
            if (($context['decision_kind'] ?? null) === 'controlled_transfer') {
                $options = '';
                foreach ((array) ($context['options'] ?? []) as $option) {
                    if (($option['kind'] ?? '') !== 'accept_transfer') { continue; }
                    $reasons = implode(', ', array_map(static fn (mixed $reason): string => ucwords(str_replace('_', ' ', (string) $reason)), (array) ($option['reasons'] ?? [])));
                    $term = isset($option['term_seasons']) ? ' · ' . (int) $option['term_seasons'] . ' Season' . ((int) $option['term_seasons'] === 1 ? '' : 's') : '';
                    $end = isset($option['contract_end_date']) ? ' · Through ' . (string) $option['contract_end_date'] : '';
                    $options .= '<li class="market-offer"><strong>' . WebView::e($option['target_club_name'] ?? 'Destination Club') . '</strong><span>' . WebView::e(CareerLabels::value($option['role'] ?? null, 'Role not recorded')) . ' · ' . WebView::e($this->money((int) ($option['wage'] ?? 0))) . '/week' . WebView::e($term . $end) . '</span>' . ($reasons === '' ? '' : '<small>' . WebView::e($reasons) . '</small>') . '</li>';
                }
                $cards .= WebView::section('TRANSFER INTEREST', 'A Club has opened a Career choice', ($options === '' ? WebView::emptyState('No valid offer remains in this decision.') : '<ul class="fixture-list market-offer-list">' . $options . '</ul>') . '<p class="muted">The destination, recorded role and Contract terms are known. Future selection and playing time are not guaranteed.</p>' . WebView::link('decision', ['save' => $saveId], 'Review Career decision', 'button button-primary'), 'decision-offer-card');
                continue;
            }
            if ($opportunity->type()->value !== 'transfer_interest') {
                $label = $opportunity->type()->value === 'loan' ? 'Loan decision' : 'Contract decision';
                $cards .= WebView::section(strtoupper($label), 'A response is waiting', '<p>' . WebView::e($context['description'] ?? 'Review the recorded options and consequences before choosing.') . '</p>' . WebView::link('decision', ['save' => $saveId], 'Review decision', 'button button-primary'), 'decision-offer-card');
                continue;
            }
            $target = trim((string) ($context['target_club_name'] ?? ''));
            $target = $target === '' ? 'Destination Club' : $target;
            $facts = [];
            if (($context['target_club_level'] ?? null) !== null) { $facts[] = (string) $context['target_club_level']; }
            if (($context['target_competition_name'] ?? null) !== null) { $facts[] = (string) $context['target_competition_name']; }
            if (($context['proposed_role'] ?? null) !== null) { $facts[] = 'Role: ' . CareerLabels::value($context['proposed_role']); }
            if (array_key_exists('wage', $context)) { $facts[] = $this->money((int) $context['wage']) . '/week'; }
            if (($context['term_seasons'] ?? null) !== null) { $facts[] = (int) $context['term_seasons'] . ' Season' . ((int) $context['term_seasons'] === 1 ? '' : 's'); }
            if (($context['contract_end_date'] ?? null) !== null) { $facts[] = 'Through ' . (string) $context['contract_end_date']; }
            $cards .= WebView::section('TRANSFER OFFER', $target, '<p class="offer-facts">' . WebView::e(implode(' · ', $facts) ?: 'Recorded Club opportunity') . '</p><p class="muted">Accepting this offer applies the existing transfer decision immediately. Future selection and playing time are not guaranteed.</p>' . WebView::form('accept_transfer_offer', 'Accept offer', ['save' => $saveId, 'offer_id' => $opportunity->id(), 'token' => $this->issueToken($session, 'offer_' . $saveId . '_' . $opportunity->id())], 'button button-primary', "onsubmit=\"return confirm('Accepting this offer will move your Career to the destination Club. Continue?')\" data-busy"), 'decision-offer-card');
        }
        if ($cards === '') { $cards = WebView::emptyState('No actionable transfer offers are currently available. Requesting a transfer increases search intent during the valid window, but does not create guaranteed offers.'); }
        $body = $this->careerIdentityFromSummary($summary) . '<div class="page-heading"><div><div class="eyebrow">TRANSFER MARKET</div><h1>Contract &amp; career mobility</h1><p>Review current terms, movement requests, offers and the outlook derived from your recorded Career.</p></div></div>'
            . $this->careerDecisionHubSection($saveId, $hub, $session, true)
            . WebView::section('MARKET CONTEXT', 'Derived from canonical football evidence', '<div class="stat-grid compact">' . WebView::stat('Market stature', $market['label'] ?? 'Unknown') . WebView::stat('OVR', $market['overall'] ?? '—') . WebView::stat('Age', $market['age'] ?? '—') . WebView::stat('Recent form', $market['recent_form'] ?? 0) . WebView::stat('Club level', $market['current_club_level'] ?? 'Free Agent') . WebView::stat('International caps', $market['international_caps'] ?? 0) . '</div><p class="metric-note">Interest considers playing evidence, role, Club need, competition level, recognition, Contract context, and bounded age/potential signals.</p>')
            . $cards . '<div class="form-actions">' . WebView::link('profile', ['save' => $saveId, 'player' => $playerId], 'Player Profile') . WebView::link('home', ['save' => $saveId], 'Career Home') . '</div>';

        return $this->html('Transfer Market', $body, $saveId, 'market', 200, $session);
    }

    private function existingAppearance(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $worldService = $this->services->worldModule()->service();
        $world = $worldService->load($database, $saveId);
        $career = (new CareerPlayerRepository($database))->get($saveId);
        $player = (new PlayerRepository($database))->get($career->playerId());
        $appearance = (new PlayerAppearanceService())->getOrGenerate($database, $player, $world->currentDate($worldService->calendar()));
        $session[self::DRAFT] = ['appearance' => $appearance->toArray(), 'existing_save' => $saveId];
        return $this->html('Update Appearance', $this->newAppearanceView($session[self::DRAFT], $session), $saveId, 'career', 200, $session);
    }

    private function squad(string $saveId, array &$session, ?string $requestedClubId = null): array
    {
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $summary = $snapshot['summary'];
        $controlledClubId = (string) (((array) ($summary['current_club'] ?? []))['id'] ?? '');
        $clubId = $requestedClubId !== null && $requestedClubId !== '' ? $requestedClubId : $controlledClubId;
        $seasonId = (string) ($summary['current_season_id'] ?? '');
        $season = $seasonId === '' ? null : new SeasonId($seasonId);
        $groups = ['Goalkeepers' => [], 'Defenders' => [], 'Midfielders' => [], 'Forwards' => []];
        if ($clubId !== '') {
            $memberships = $this->services->clubModule()->service()->squadRepository($database)->byClub($clubId, $season);
            $roles = [];
            foreach ($memberships as $membership) { $roles[$membership->playerId()->value()] = $membership->role()->value; }
            $aggregates = [];
            if ($season !== null) {
                foreach ((new PlayerSeasonStatisticsRepository($database))->bySeason($season) as $row) {
                    if ((string) ($row['club_id'] ?? '') === $clubId) { $aggregates[(string) $row['player_id']] = $row; }
                }
            }
            foreach ($this->services->playerModule()->service()->byClub($database, $clubId, $season) as $player) {
                $groups[$this->positionGroup($player->primaryPosition())][] = [$player, $roles[$player->id()->value()] ?? null, $aggregates[$player->id()->value()] ?? null];
            }
        }
        $clubName = $clubId === '' ? 'Free Agent' : $this->services->clubModule()->service()->repository($database)->get($clubId)->canonicalName();
        $groupsHtml = '';
        foreach ($groups as $label => $players) {
            if ($players === []) { continue; }
            $cards = '';
            foreach ($players as [$player, $role, $aggregate]) {
                $meta = CareerLabels::position($player->primaryPosition()->value) . ' · OVR ' . $player->overallRating() . ' · ' . $player->ageAt($snapshot['date']);
                $context = $role === null ? '' : CareerLabels::value($role);
                if (is_array($aggregate)) { $context .= ($context === '' ? '' : ' · ') . 'Apps ' . (int) ($aggregate['appearances'] ?? 0) . ' · G ' . (int) ($aggregate['goals'] ?? 0); }
                $cards .= WebView::playerCard(WebView::url('profile', ['save' => $saveId, 'player' => $player->id()->value()]), $this->portraitUrl($saveId, $player->id()->value(), 'club', 128), $player->preferredName(), $meta, $context);
            }
            $groupsHtml .= WebView::section('SQUAD', $label, '<div class="squad-grid">' . $cards . '</div>', 'squad-group');
        }
        $back = $requestedClubId !== null && $requestedClubId !== '' ? WebView::link('club', ['save' => $saveId, 'club' => $clubId], 'Back to Club') : '';
        $body = '<div class="page-heading"><div><div class="eyebrow">SQUAD</div><h1>' . WebView::e($clubName) . '</h1><p>Current Players and their compact Season context.</p></div>' . $back . '</div>' . ($groupsHtml === '' ? WebView::emptyState('There is no current Club squad to display.') : $groupsHtml);

        return $this->html('Squad', $body, $saveId, 'squad', 200, $session);
    }

    /** @param array<string, mixed> $progression */
    private function progressionSection(array $progression, bool $includeAttributes = false, string $link = ''): string
    {
        $current = is_array($progression['current'] ?? null) ? $progression['current'] : [];
        $stage = is_array($progression['career_stage'] ?? null) ? $progression['career_stage'] : [];
        $feedback = is_array($progression['feedback'] ?? null) ? $progression['feedback'] : [];
        $training = is_array($progression['training'] ?? null) ? $progression['training'] : [];
        $feedbackCode = in_array(($feedback['code'] ?? null), ['improving', 'declining', 'mixed', 'no_recorded_change'], true) ? (string) $feedback['code'] : 'no_recorded_change';
        $roleChange = is_array($progression['role_change'] ?? null) ? $progression['role_change'] : null;
        $summary = '<div class="progression-summary"><div><span class="eyebrow">DEVELOPMENT SIGNAL</span><strong class="progression-feedback progression-feedback-' . WebView::e($feedbackCode) . '">' . WebView::e($feedback['label'] ?? 'No recent recorded change') . '</strong><p>' . WebView::e($feedback['explanation'] ?? '') . '</p></div><div class="progression-ovr"><span>Current OVR</span><strong>' . WebView::e($current['ovr'] ?? '—') . '</strong></div></div>';
        $body = '<div class="progression-story" data-progression-story>' . $summary . '<div class="stat-grid compact progression-facts">'
            . WebView::stat('OVR', $current['ovr'] ?? '—')
            . WebView::stat('Career stage', $stage['label'] ?? 'Active Career')
            . WebView::stat('Squad role', CareerLabels::value($current['role'] ?? null, 'Not assigned'))
            . WebView::stat('Development', $feedback['label'] ?? 'No recent recorded change')
            . '</div><p class="progression-stage-note">' . WebView::e($stage['description'] ?? '') . '</p>';
        if ($includeAttributes) {
            $attributeCards = '';
            foreach ((array) ($current['attributes'] ?? []) as $attribute => $value) {
                $attributeCards .= WebView::stat(CareerLabels::value($attribute, (string) $attribute), (int) $value);
            }
            $body .= '<div class="progression-subsection"><p class="eyebrow">Current attributes</p><div class="stat-grid compact attribute-grid">' . ($attributeCards === '' ? WebView::emptyState('Current attributes are not available.') : $attributeCards) . '</div></div>';
        }
        $focus = (string) ($training['focus_label'] ?? 'No focus selected');
        $body .= '<div class="progression-subsection progression-context"><p><span>Training focus</span><strong>' . WebView::e($focus) . '</strong></p>';
        if ($roleChange !== null) {
            $body .= '<div class="progression-role-change" data-change-direction="role"><span class="eyebrow">ROLE CHANGED</span><strong>' . WebView::e(CareerLabels::value($roleChange['from'] ?? null)) . ' → ' . WebView::e(CareerLabels::value($roleChange['to'] ?? null)) . '</strong><small>' . WebView::e($roleChange['date'] ?? 'Recorded') . '</small></div>';
        }
        $body .= '</div>';
        $changeLines = '';
        foreach ((array) ($progression['recent_changes'] ?? []) as $change) {
            if (!is_array($change)) { continue; }
            $direction = (int) ($change['ovr_delta'] ?? 0) > 0 ? 'positive' : ((int) ($change['ovr_delta'] ?? 0) < 0 ? 'negative' : 'neutral');
            if (array_key_exists('before_ovr', $change) && array_key_exists('after_ovr', $change) && $change['before_ovr'] !== null && $change['after_ovr'] !== null && (int) $change['ovr_delta'] !== 0) {
                $ovrLine = '<span>OVR <strong>' . (int) $change['before_ovr'] . ' → ' . (int) $change['after_ovr'] . '</strong></span>';
            } else {
                $ovrLine = '';
            }
            $deltas = [];
            foreach ((array) ($change['attribute_changes'] ?? []) as $attributeChange) {
                if (!is_array($attributeChange)) { continue; }
                $delta = (int) ($attributeChange['delta'] ?? 0);
                if ($delta === 0) { continue; }
                if ($direction === 'neutral') { $direction = $delta > 0 ? 'positive' : 'negative'; }
                $deltas[] = WebView::e($attributeChange['label'] ?? 'Attribute') . ' ' . ($delta > 0 ? '+' : '') . $delta;
            }
            $values = $ovrLine . ($deltas === [] ? '' : '<span>' . implode(' · ', $deltas) . '</span>');
            $changeLines .= '<li class="progression-change" data-change-direction="' . WebView::e($direction) . '"><div class="progression-change-top"><strong>' . WebView::e($change['source_label'] ?? 'Recorded development') . '</strong><time>' . WebView::e($change['date'] ?? 'Recorded') . '</time></div><div class="progression-change-values">' . ($values === '' ? '<span>Recorded change</span>' : $values) . '</div></li>';
        }
        $body .= '<div class="progression-subsection"><p class="eyebrow">RECENT RECORDED CHANGES</p>' . ($changeLines === '' ? WebView::emptyState('No recent attribute or OVR change is retained.') : '<ul class="progression-change-list">' . $changeLines . '</ul>') . '</div>';
        $evidence = [];
        $playing = is_array($progression['evidence']['playing_time'] ?? null) ? $progression['evidence']['playing_time'] : [];
        if ((int) ($playing['window'] ?? 0) > 0) {
            $evidence[] = 'Recent playing time: ' . (int) ($playing['appearances'] ?? 0) . ' appearances, ' . (int) ($playing['minutes'] ?? 0) . ' minutes across ' . (int) $playing['window'] . ' recorded selection' . ((int) $playing['window'] === 1 ? '' : 's') . '.';
        }
        $performance = is_array($progression['evidence']['performance'] ?? null) ? $progression['evidence']['performance'] : [];
        if (($performance['classification'] ?? 'insufficient_evidence') !== 'insufficient_evidence' && ($performance['classification'] ?? '') !== '') {
            $evidence[] = 'Season performance evidence: ' . CareerLabels::value($performance['classification']) . '.';
        }
        $form = is_array($progression['evidence']['form'] ?? null) ? $progression['evidence']['form'] : [];
        if (($form['classification'] ?? 'insufficient_evidence') !== 'insufficient_evidence' && ($form['classification'] ?? '') !== '') {
            $evidence[] = 'Recent form evidence: ' . CareerLabels::value($form['classification']) . '.';
        }
        $body .= '<div class="progression-subsection"><p class="eyebrow">EVIDENCE</p>' . ($evidence === [] ? '<p class="muted">Playing time and performance evidence are not yet sufficient for a stronger development explanation.</p>' : '<ul class="fixture-list story-evidence">' . implode('', array_map(static fn (string $line): string => '<li>' . WebView::e($line) . '</li>', $evidence)) . '</ul>') . '</div>';
        if ($link !== '') { $body .= '<div class="form-actions">' . $link . '</div>'; }

        return $body . '</div>';
    }

    private function profile(string $saveId, string $playerId, array &$session): array
    {
        if ($playerId === '') {
            $playerId = (new CareerPlayerRepository($this->database($saveId)))->get($saveId)->playerId()->value();
        }
        $database = $this->database($saveId);
        $data = (new CareerPresentationService($this->services))->playerProfile($database, $saveId, $playerId);
        $player = $data['player'];
        $club = $data['club'];
        $stats = (array) ($data['season_stats'] ?? []);
        $cupStats = is_array($data['cup_stats'] ?? null) ? $data['cup_stats'] : null;
        $europeStats = is_array($data['europe_stats'] ?? null) ? $data['europe_stats'] : [];
        $internationalStats = (array) ($data['international_stats'] ?? []);
        $internationalContext = (array) ($data['international'] ?? []);
        $careerStats = (array) ($data['career_stats'] ?? []);
        $form = (array) ($data['recent_form'] ?? []);
        $market = is_array($data['market'] ?? null) ? $data['market'] : [];
        $recovery = is_array($data['injury_recovery'] ?? null) ? $data['injury_recovery'] : [];
        $discipline = is_array($data['discipline'] ?? null) ? $data['discipline'] : [];
        $captaincy = is_array($data['captaincy'] ?? null) ? $data['captaincy'] : [];
        $setPiece = is_array($data['set_piece_responsibility'] ?? null) ? $data['set_piece_responsibility'] : [];
        $decisionHub = is_array($data['decision_hub'] ?? null) ? $data['decision_hub'] : [];
        $racePanel = ($data['controlled'] ?? false) === true ? $this->playerRacePanel((array) ($data['leaderboard_context'] ?? [])) : '';
        $finance = ($data['controlled'] ?? false) === true ? $this->services->playerFinanceService()->summary($database, $playerId, $this->snapshot($saveId, $database)['date']) : null;
        $clubLink = $club === null ? 'Free Agent' : WebView::link('club', ['save' => $saveId, 'club' => $club->id()->value()], $club->canonicalName(), 'text-link');
        $positionDevelopment = (array) ($data['position_development'] ?? []);
        $secondaryLabel = ($positionDevelopment['secondary_positions'] ?? []) === [] ? 'None' : implode(', ', array_map(static fn (mixed $value): string => CareerLabels::position(is_string($value) ? $value : null), (array) $positionDevelopment['secondary_positions']));
        $onPitchRole = is_array($data['on_pitch_role'] ?? null) ? $data['on_pitch_role'] : [];
        $traits = is_array($data['traits'] ?? null) ? $data['traits'] : [];
        $establishedTraits = (array) ($traits['established'] ?? []);
        $emergingTraits = (array) ($traits['emerging'] ?? []);
        $traitRows = static function (array $items): string {
            return implode('', array_map(static fn (array $trait): string => '<li><strong>' . WebView::e($trait['label'] ?? 'Football identity') . '</strong> · ' . WebView::e($trait['description'] ?? '') . '</li>', $items));
        };
        $playingStyle = $establishedTraits === [] && $emergingTraits === []
            ? WebView::emptyState('No clear playing identity has emerged from the available evidence yet.')
            : ($establishedTraits === [] ? '' : '<p><strong>Established</strong></p><ul class="fixture-list">' . $traitRows($establishedTraits) . '</ul>')
                . ($emergingTraits === [] ? '' : '<p><strong>Emerging</strong></p><ul class="fixture-list">' . $traitRows($emergingTraits) . '</ul>');
        $careerContext = is_array($data['career_context'] ?? null) ? $data['career_context'] : [];
        $progression = is_array($data['progression'] ?? null) ? $data['progression'] : [];
        $activeLoan = is_array($data['active_loan'] ?? null) ? $data['active_loan'] : null;
        $attachment = is_array($careerContext['attachment'] ?? null) ? $careerContext['attachment'] : [];
        $direction = is_array($careerContext['direction'] ?? null) ? $careerContext['direction'] : [];
        $journeyLines = '';
        foreach (array_slice((array) ($careerContext['club_journey'] ?? []), 0, 6) as $chapter) {
            if (is_array($chapter)) {
                $journeyLines .= '<li><strong>' . WebView::e($chapter['club_name'] ?? 'Club') . '</strong> · ' . WebView::e(implode(', ', array_map('strval', (array) ($chapter['seasons'] ?? [])))) . ' · ' . (int) ($chapter['appearances'] ?? 0) . ' apps</li>';
            }
        }
        $careerContextPanel = '<div class="stat-grid compact">' . WebView::stat('Club connection', $attachment['label'] ?? 'No current Club') . WebView::stat('Career direction', $direction['label'] ?? 'Developing') . '</div><p>' . WebView::e($attachment['description'] ?? '') . '</p><p>' . WebView::e($direction['description'] ?? '') . '</p>' . ($journeyLines === '' ? '' : '<p><strong>Club journey</strong></p><ul class="fixture-list">' . $journeyLines . '</ul>');
        $readinessContext = is_array($data['readiness'] ?? null) ? $data['readiness'] : [];
        $availabilityLabel = CareerLabels::value($readinessContext['label'] ?? null, ($data['controlled'] ?? false) === true ? 'Available' : 'Current state not exposed');
        $facts = '<div class="profile-facts">'
            . '<div class="profile-facts-group"><p class="eyebrow">CURRENT PLAYER</p><div class="stat-grid compact profile-facts-current">'
            . WebView::stat('OVR', $player->overallRating())
            . WebView::stat('Age', $data['age'])
            . WebView::stat('Position', CareerLabels::position($player->primaryPosition()->value))
            . WebView::stat('Squad role', CareerLabels::value($data['role'] ?? null, 'Not assigned'))
            . WebView::stat('Availability', $availabilityLabel)
            . WebView::stat('Contract', $this->contractText($data['contract'] ?? null))
            . '</div></div>'
            . '<div class="profile-facts-group"><p class="eyebrow">FOOTBALL IDENTITY</p><div class="stat-grid compact profile-facts-identity">'
            . WebView::stat('Secondary', $secondaryLabel)
            . WebView::stat('Preferred foot', $player->preferredFoot()->label())
            . WebView::stat('Weak foot', $player->weakFoot()->label())
            . WebView::stat('Nationality', $data['nationality'])
            . WebView::stat('On-pitch role', $onPitchRole['role_label'] ?? 'Safe default')
            . WebView::stat('Career phase', CareerLabels::value($data['career_phase'] ?? null, 'Active'))
            . WebView::stat('Season', $data['season_id'])
            . WebView::stat('Status', CareerLabels::value($data['career_state'] ?? 'active'))
            . '</div><p class="profile-facts-note">' . WebView::e($captaincy['label'] ?? 'No current appointment') . ' · ' . WebView::e($setPiece['label'] ?? 'No current responsibility') . ' · ' . WebView::e($market['label'] ?? 'Market context unavailable') . '</p></div>'
            . '</div>';
        $seasonLine = '<div class="stat-grid compact">' . WebView::stat('Appearances', $stats['appearances'] ?? 0) . WebView::stat('Starts', $stats['starts'] ?? 0) . WebView::stat('Minutes', $stats['minutes'] ?? 0) . WebView::stat('Goals', $stats['goals'] ?? 0) . WebView::stat('Assists', $stats['assists'] ?? 0) . WebView::stat('Rating', $this->rating($stats['average_match_rating'] ?? null)) . '</div>';
        $extras = '<p><strong>Recent form:</strong> ' . WebView::e($this->formLabel($form)) . '</p>';
        $recoveryPanel = '';
        if (($data['controlled'] ?? false) === true && ($recovery['visible'] ?? false) === true) {
            $return = is_array($recovery['first_match_back'] ?? null) ? $recovery['first_match_back'] : null;
            $recoveryText = '<div class="stat-grid compact">' . WebView::stat('Phase', CareerLabels::value($recovery['phase'] ?? null)) . WebView::stat('Significance', CareerLabels::value($recovery['significance'] ?? null)) . WebView::stat('Medical end', $recovery['medical_end_date'] ?? 'Recorded') . '</div><p>' . WebView::e($recovery['message'] ?? 'Recovery context is based on the recorded availability state.') . '</p>';
            if ($return !== null) {
                $recoveryText .= '<p><strong>First Match back:</strong> ' . WebView::e($return['date'] ?? 'Recorded') . ' · ' . WebView::e(implode(', ', array_map('strval', (array) ($return['performance'] ?? [])))) . '</p>';
            }
            $recoveryPanel = WebView::section('RETURN TO PLAY', 'Recorded recovery context', $recoveryText);
        }
        $disciplinePanel = '';
        if (($data['controlled'] ?? false) === true && ($discipline['active'] ?? false) === true) {
            $lines = '';
            foreach ((array) ($discipline['suspensions'] ?? []) as $suspension) {
                if (is_array($suspension)) { $lines .= '<li><strong>' . WebView::e($suspension['scope_label'] ?? 'Competition') . '</strong> · ' . WebView::e($suspension['reason_label'] ?? 'Disciplinary suspension') . ' · ' . (int) ($suspension['remaining'] ?? 0) . ' applicable Match' . ((int) ($suspension['remaining'] ?? 0) === 1 ? '' : 'es') . ' remaining</li>'; }
            }
            $disciplinePanel = WebView::section('DISCIPLINARY ELIGIBILITY', 'Current competition sanction', '<p class="result-badge">SUSPENDED</p><ul class="fixture-list">' . $lines . '</ul><p class="muted">Suspension changes eligibility only; it does not change readiness, injury, attributes or rating.</p>');
        }
        $captaincyPanel = in_array(($captaincy['status'] ?? 'none'), ['captain', 'vice_captain'], true)
            ? WebView::section('CLUB CAPTAINCY', 'Current Club appointment', '<p><strong>' . WebView::e($captaincy['label'] ?? 'Club status') . '</strong></p><p class="muted">Separate from squad role, manager trust, on-pitch role and playing style.</p>')
            : '';
        $setPiecePanel = ($setPiece['status'] ?? 'none') !== 'none'
            ? WebView::section('SET PIECES', 'Current Club responsibility', '<p><strong>' . WebView::e($setPiece['label'] ?? 'Penalty responsibility') . '</strong></p><p class="muted">Only supported penalty events use this responsibility. Direct free kicks and corners remain deferred.</p>')
            : '';
        $cupPanel = '';
        if ($cupStats !== null && ((int) ($cupStats['appearances'] ?? 0) > 0 || (int) ($cupStats['minutes'] ?? 0) > 0)) {
            $cupPanel = WebView::section('DOMESTIC CUP', 'Current Season', '<div class="stat-grid compact">' . WebView::stat('Appearances', $cupStats['appearances'] ?? 0) . WebView::stat('Starts', $cupStats['starts'] ?? 0) . WebView::stat('Minutes', $cupStats['minutes'] ?? 0) . WebView::stat('Goals', $cupStats['goals'] ?? 0) . WebView::stat('Assists', $cupStats['assists'] ?? 0) . WebView::stat('Rating', $this->rating($cupStats['average_match_rating'] ?? null)) . '</div>');
        }
        $europePanel = '';
        foreach ($europeStats as $competitionId => $europeStat) {
            if (!is_array($europeStat) || ((int) ($europeStat['appearances'] ?? 0) === 0 && (int) ($europeStat['minutes'] ?? 0) === 0)) { continue; }
            $europePanel .= WebView::section('EUROPE · ' . strtoupper(str_replace('-', ' ', (string) $competitionId)), 'Current Season', '<div class="stat-grid compact">' . WebView::stat('Appearances', $europeStat['appearances'] ?? 0) . WebView::stat('Starts', $europeStat['starts'] ?? 0) . WebView::stat('Minutes', $europeStat['minutes'] ?? 0) . WebView::stat('Goals', $europeStat['goals'] ?? 0) . WebView::stat('Assists', $europeStat['assists'] ?? 0) . WebView::stat('Rating', $this->rating($europeStat['average_match_rating'] ?? null)) . '</div>');
        }
        $internationalPanel = WebView::section('INTERNATIONAL', (string) ($internationalContext['country'] ?? $data['nationality'] ?? 'National Team'), '<p><strong>Selection:</strong> ' . WebView::e(CareerLabels::value($internationalContext['selection_status'] ?? 'not_selected')) . '</p><div class="stat-grid compact">' . WebView::stat('Caps', $internationalStats['caps'] ?? 0) . WebView::stat('Starts', $internationalStats['starts'] ?? 0) . WebView::stat('Minutes', $internationalStats['minutes'] ?? 0) . WebView::stat('Goals', $internationalStats['goals'] ?? 0) . WebView::stat('Assists', $internationalStats['assists'] ?? 0) . WebView::stat('Rating', $this->rating($internationalStats['average_rating'] ?? null)) . '</div>');
        $social = (array) ($data['social'] ?? []);
        $managerContext = (array) ($data['manager_context'] ?? []);
        $clubSeason = is_array($data['club_season'] ?? null) ? $data['club_season'] : null;
        $positionPanel = ($data['controlled'] ?? false) !== true ? '' : '<p><strong>Position development:</strong> ' . WebView::e($secondaryLabel) . (($positionDevelopment['developing_position'] ?? null) === null ? '' : ' · learning ' . WebView::e(CareerLabels::position($positionDevelopment['developing_position'])) . ' (' . (int) ($positionDevelopment['progress'] ?? 0) . '%)') . '</p><p>' . WebView::link('training', ['save' => $saveId], 'Manage position development', 'button button-secondary') . '</p>';
        $roleOptions = '';
        foreach ((array) ($onPitchRole['available_roles'] ?? []) as $roleOption) {
            if (!is_array($roleOption)) { continue; }
            $checked = ($roleOption['key'] ?? null) === ($onPitchRole['role'] ?? null) ? ' checked' : '';
            $roleOptions .= '<label class="choice-card"><input type="radio" name="role" value="' . WebView::e((string) ($roleOption['key'] ?? '')) . '"' . $checked . ' required><span><strong>' . WebView::e($roleOption['label'] ?? 'Role') . '</strong> · ' . WebView::e(CareerLabels::value($roleOption['suitability'] ?? null, 'Developing')) . '<br><small>' . WebView::e($roleOption['description'] ?? '') . ' ' . WebView::e($roleOption['why_it_fits'] ?? '') . '</small></span></label>';
        }
        $rolePanel = ($data['controlled'] ?? false) !== true
            ? WebView::section('ON-PITCH ROLE', $onPitchRole['role_label'] ?? 'Derived usage', '<p>' . WebView::e($onPitchRole['role_description'] ?? '') . '</p>')
            : WebView::section('ON-PITCH ROLE', ($onPitchRole['role_label'] ?? 'Safe default') . ' · ' . CareerLabels::position($player->primaryPosition()->value), '<p>' . WebView::e($onPitchRole['role_description'] ?? '') . ' The role changes action tendencies while you play; it does not change position, selection or rating success.</p><form method="post" action="' . WebView::e(WebView::url('action')) . '" class="choice-panel" data-busy><input type="hidden" name="action" value="set_on_pitch_role"><input type="hidden" name="save" value="' . WebView::e($saveId) . '"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'set_on_pitch_role_' . $saveId)) . '"><div class="choice-list">' . $roleOptions . '</div><button class="button button-secondary" type="submit">Set preferred role</button></form>');
        $clubSeasonPanel = $clubSeason === null ? '' : '<p><strong>Club Season:</strong> ' . WebView::e(CareerLabels::value($clubSeason['expectation'] ?? null)) . ' · ' . WebView::e(CareerLabels::value($clubSeason['progress'] ?? null)) . ' · pressure ' . WebView::e(CareerLabels::value($clubSeason['pressure'] ?? null)) . '</p>';
        $loanPanel = $activeLoan === null ? '' : WebView::section('ACTIVE LOAN', 'Temporary playing registration', '<p><strong>Playing for:</strong> ' . WebView::e($activeLoan['loan_club']['name'] ?? 'Loan Club') . ' · <strong>Parent Contract:</strong> ' . WebView::e($activeLoan['parent_club']['name'] ?? 'Parent Club') . '</p><p><strong>Return:</strong> ' . WebView::e($activeLoan['scheduled_end_date'] ?? 'Season end') . ' · <strong>Expected role:</strong> ' . WebView::e(CareerLabels::value($activeLoan['loan_role'] ?? null)) . '</p>');
        $socialPanel = WebView::section('PUBLIC PROFILE', 'Football context', '<div class="stat-grid compact">' . WebView::stat('Public profile', $social['public_profile_label'] ?? 'Unknown') . WebView::stat('Club standing', $social['club_standing_label'] ?? 'New Arrival') . WebView::stat('Supporters', $social['supporter_sentiment'] ?? 'Neutral') . WebView::stat('Manager', $social['manager_relationship'] ?? 'Professional') . '</div>' . (($data['controlled'] ?? false) === true ? '<p><strong>Football trust:</strong> ' . WebView::e(CareerLabels::value($managerContext['trust_label'] ?? null, 'Not available')) . ' · <strong>Competition:</strong> ' . WebView::e(CareerLabels::value($managerContext['competition_status'] ?? null, 'Not available')) . '</p><p class="muted">' . WebView::e((string) ($managerContext['feedback'] ?? '')) . '</p>' : '') . $clubSeasonPanel . $positionPanel . WebView::link('relationships', ['save' => $saveId], 'Open relationships', 'button button-secondary'));
        $pulseContext = (array) ($data['pulse'] ?? []);
        $pulsePanel = ($data['controlled'] ?? false) === true ? WebView::section('PULSE', 'Public presence', '<div class="stat-grid compact">' . WebView::stat('Audience', $pulseContext['audience_band'] ?? 'Local Following') . WebView::stat('Following', $pulseContext['followers_label'] ?? '120') . '</div>' . WebView::link('pulse', ['save' => $saveId], 'Open Pulse', 'button button-secondary')) : '';
        if (($data['controlled'] ?? false) === true) {
            $financialContext = (array) ($finance['financial_context'] ?? []);
            $notable = array_values(array_filter((array) ($finance['owned'] ?? []), static fn (array $item): bool => LifestyleCatalog::tierRank((string) ($item['tier'] ?? '')) >= 3));
            $notableText = $notable === [] ? 'No major lifestyle assets yet.' : implode(' · ', array_map(static fn (array $item): string => (string) ($item['label'] ?? 'Lifestyle asset'), array_slice($notable, 0, 3)));
            $readiness = (array) ($data['readiness'] ?? []);
            $workload = is_array($readiness['workload'] ?? null) ? $readiness['workload'] : [];
            $extras .= '<p><strong>Readiness:</strong> ' . WebView::e(CareerLabels::value($readiness['label'] ?? null, 'Ready')) . ' · <strong>Workload:</strong> ' . WebView::e(CareerLabels::value($workload['label'] ?? null, 'Normal')) . ' · <strong>Recent minutes:</strong> ' . (int) ($workload['recent_minutes'] ?? 0) . ' · <strong>Training intensity:</strong> ' . WebView::e(CareerLabels::value($data['training_intensity'] ?? 'normal')) . '</p><p><strong>Training focus:</strong> ' . WebView::e(CareerLabels::value($data['training_focus'] ?? null)) . ' · <strong>Priority:</strong> ' . WebView::e(CareerLabels::value($data['priority'] ?? null)) . ' · <strong>Contract:</strong> ' . WebView::e($this->contractText($data['contract'] ?? null)) . ' · <strong>Balance:</strong> ' . WebView::e($this->money((int) (($finance['balance'] ?? 0)))) . '</p><p><strong>Lifestyle:</strong> ' . WebView::e($financialContext['label'] ?? 'Starting out') . ' · <strong>Notable:</strong> ' . WebView::e($notableText) . '</p>';
            $extras .= '<p>' . WebView::link('lifestyle', ['save' => $saveId], 'View Lifestyle', 'button button-secondary') . '</p>';
        }
        $careerLine = '<div class="stat-grid compact">' . WebView::stat('Career apps', $careerStats['appearances'] ?? 0) . WebView::stat('Career goals', $careerStats['goals'] ?? 0) . WebView::stat('Career assists', $careerStats['assists'] ?? 0) . WebView::stat('Cards', ((int) ($careerStats['yellow_cards'] ?? 0)) . 'Y / ' . ((int) ($careerStats['red_cards'] ?? 0)) . 'R') . '</div>';
        $legacyPanel = '';
        if (($data['controlled'] ?? false) === true) {
            $legacy = is_array($data['legacy'] ?? null) ? $data['legacy'] : [];
            $landmarkLines = '';
            foreach (array_slice((array) ($legacy['career_landmarks'] ?? []), 0, 3) as $landmark) {
                if (is_array($landmark)) { $landmarkLines .= '<li><strong>' . WebView::e($landmark['title'] ?? 'Career landmark') . '</strong> · ' . WebView::e($landmark['date'] ?? 'Recorded') . '</li>'; }
            }
            $bestLines = '';
            foreach (array_slice((array) ($legacy['personal_bests'] ?? []), 0, 3) as $best) {
                if (is_array($best)) { $bestLines .= '<li>' . WebView::e($best['label'] ?? 'Personal best') . ' · ' . WebView::e($best['value'] ?? 'Recorded') . '</li>'; }
            }
            $legacyPanel = WebView::section('CAREER LEGACY', 'Historical achievement', '<div class="stat-grid compact">' . WebView::stat('Honours', count((array) ($legacy['honours'] ?? []))) . WebView::stat('Awards', count((array) ($legacy['awards'] ?? []))) . WebView::stat('Milestones', count((array) ($legacy['milestones'] ?? []))) . '</div>' . ($landmarkLines === '' ? '' : '<p><strong>Career landmarks</strong></p><ul class="fixture-list">' . $landmarkLines . '</ul>') . ($bestLines === '' ? '' : '<p><strong>Personal bests</strong></p><ul class="fixture-list">' . $bestLines . '</ul>') . WebView::link('trophies', ['save' => $saveId], 'Open Trophy Room', 'button button-secondary'));
        }
        $history = '';
        foreach ((array) ($data['match_history'] ?? []) as $match) {
            if (!is_array($match)) { continue; }
            $line = ($match['date'] ?? '') . ' · ' . ($match['competition'] ?? 'Competition') . ' · ' . ($match['home'] ?? '') . ' ' . ($match['home_goals'] ?? 0) . '-' . ($match['away_goals'] ?? 0) . ' ' . ($match['away'] ?? '');
            if (($match['detailed'] ?? false) === true && $match['minutes'] !== null) { $line .= ' · ' . $match['minutes'] . ' min · Rating ' . $this->rating($match['rating'] ?? null) . ' · ' . ($match['goals'] ?? 0) . 'G ' . ($match['assists'] ?? 0) . 'A'; }
            $history .= '<li>' . WebView::e($line) . (isset($match['match_id']) && ($match['detailed'] ?? false) === true ? ' ' . WebView::link('matchday', ['save' => $saveId, 'match' => $match['match_id']], 'Open Match', 'text-link') : '') . '</li>';
        }
        $historyBody = $history === '' ? WebView::emptyState('No completed Match history in this Season.') : '<ul class="timeline compact-timeline">' . $history . '</ul>';
        $marketPanel = ($data['controlled'] ?? false) === true && ($data['career_state'] ?? 'active') !== 'retired' ? WebView::section('TRANSFER MARKET', 'Current context', '<p>' . WebView::e($market['label'] ?? 'Unknown') . ' · ' . WebView::e($market['current_club_level'] ?? 'Free Agent') . '</p>' . WebView::link('market', ['save' => $saveId], 'Open Transfer Market', 'button button-secondary')) : '';
        $decisionPanel = ($data['controlled'] ?? false) === true ? $this->careerDecisionHubSection($saveId, $decisionHub, $session) : '';
        $progressionPanel = ($data['controlled'] ?? false) !== true
            ? ''
            : WebView::section('PLAYER DEVELOPMENT', 'Current state and recent evidence', $this->progressionSection($progression, true, WebView::link('training', ['save' => $saveId], 'Open Training', 'button button-secondary')));
        $identity = WebView::careerIdentity([
            'name' => $player->preferredName(),
            'club' => $club?->canonicalName() ?? 'Free Agent',
            'position' => CareerLabels::position($player->primaryPosition()->value),
            'age' => $data['age'],
            'ovr' => $player->overallRating(),
            'role' => CareerLabels::value($data['role'] ?? null, 'Not assigned'),
            'status' => CareerLabels::value($data['career_state'] ?? 'active'),
        ]);
        $body = $identity . '<div class="profile-hero profile-hero-profile">' . WebView::portrait($this->portraitUrl($saveId, $playerId, 'club', 256), $player->preferredName(), 'portrait portrait-large') . '<div><div class="eyebrow">PLAYER PROFILE</div><h1>' . WebView::e($player->preferredName()) . '</h1><p>' . WebView::e($data['age'] . ' years · ' . $data['nationality'] . ' · ') . $clubLink . '</p>' . $facts . '</div></div>' . WebView::section('CURRENT SEASON', 'All competitions', $seasonLine . $extras, 'profile-current-season') . $progressionPanel . $decisionPanel . $loanPanel . $racePanel . $recoveryPanel . $disciplinePanel . $captaincyPanel . $setPiecePanel . $rolePanel . WebView::section('PLAYING STYLE', 'Evidence-based football identity', $playingStyle) . WebView::section('CAREER CONTEXT', 'Club journey and current direction', $careerContextPanel) . $marketPanel . $cupPanel . $europePanel . $internationalPanel . $socialPanel . $pulsePanel . WebView::section('CAREER TOTALS', 'Recorded career evidence', $careerLine, 'profile-career-totals') . $legacyPanel . WebView::section('MATCH HISTORY', 'Recent canonical results', $historyBody, 'profile-match-history') . '<div class="form-actions">' . WebView::link('squad', ['save' => $saveId, 'club' => $club?->id()->value()], 'Back to Squad') . '</div>';

        return $this->html('Player Profile', $body, $saveId, 'profile', 200, $session);
    }

    private function world(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $world = (new CareerPresentationService($this->services))->world($database, $snapshot['summary'], $snapshot['date']);
        $standings = '';
        foreach ((array) ($world['standings'] ?? []) as $index => $row) {
            if (!is_array($row)) { continue; }
            $class = ($row['controlled'] ?? false) ? ' class="controlled-row"' : '';
            $clubLink = WebView::url('club', ['save' => $saveId, 'club' => $row['club_id'] ?? '']);
            $standings .= '<tr' . $class . '><td>' . ($index + 1) . '</td><td><a class="table-link" href="' . WebView::e($clubLink) . '">' . WebView::e($row['club'] ?? '') . '</a>' . (($row['controlled'] ?? false) ? ' <span class="you-mark">YOU</span>' : '') . '</td><td>' . WebView::e($row['played'] ?? 0) . '</td><td>' . WebView::e($row['wins'] ?? 0) . '</td><td>' . WebView::e($row['draws'] ?? 0) . '</td><td>' . WebView::e($row['losses'] ?? 0) . '</td><td>' . WebView::e($row['goal_difference'] ?? $row['gd'] ?? 0) . '</td><td><strong>' . WebView::e($row['points'] ?? 0) . '</strong></td></tr>';
        }
        $table = $standings === '' ? WebView::emptyState('Standings are not available for this competition.') : '<div class="table-scroll"><table><thead><tr><th>Pos</th><th>Club</th><th>P</th><th>W</th><th>D</th><th>L</th><th>GD</th><th>Pts</th></tr></thead><tbody>' . $standings . '</tbody></table></div>';
        $recent = '<ul class="fixture-list">'; foreach ((array) ($world['recent_results'] ?? []) as $item) { $recent .= '<li>' . WebView::e($item) . '</li>'; } $recent .= '</ul>'; if (($world['recent_results'] ?? []) === []) { $recent = WebView::emptyState('No completed results yet.'); }
        $upcoming = '<ul class="fixture-list">'; foreach ((array) ($world['upcoming_fixtures'] ?? []) as $item) { $upcoming .= '<li>' . WebView::e($item) . '</li>'; } $upcoming .= '</ul>'; if (($world['upcoming_fixtures'] ?? []) === []) { $upcoming = WebView::emptyState('No upcoming fixtures currently scheduled.'); }
        $competitionLinks = '';
        foreach ((array) ($world['competitions'] ?? []) as $link) {
            if (!is_array($link)) { continue; }
            $label = match ($link['type'] ?? '') {
                'domestic_cup' => 'Domestic Cup · ',
                'continental' => 'European Competition · ',
                'international' => 'International · ',
                default => 'League · ',
            } . (string) ($link['name'] ?? 'Competition');
            $competitionLinks .= '<li>' . WebView::link('competition', ['save' => $saveId, 'competition' => $link['id'] ?? ''], $label, 'text-link') . (($link['controlled'] ?? false) ? ' <span class="you-mark">YOUR CLUB</span>' : '') . '</li>';
        }
        $competitionSection = $competitionLinks === '' ? '' : WebView::section('COMPETITIONS', 'Follow the football world', '<ul class="fixture-list">' . $competitionLinks . '</ul>');
        $competitionId = (string) (((array) ($snapshot['summary']['current_competition'] ?? []))['id'] ?? '');
        $competitionTitle = $competitionId === '' ? WebView::e($world['competition'] ?? 'Football World') : '<a class="text-link" href="' . WebView::e(WebView::url('competition', ['save' => $saveId, 'competition' => $competitionId])) . '">' . WebView::e($world['competition'] ?? 'Football World') . '</a>';
        $body = '<div class="page-heading"><div><div class="eyebrow">WORLD</div><h1>' . $competitionTitle . '</h1><p>Current competition context, standings, results, and fixtures.</p></div></div>' . $competitionSection . WebView::section('STANDINGS', 'League table', $table) . '<div class="two-column">' . WebView::section('RECENT RESULTS', 'What just happened', $recent) . WebView::section('UPCOMING FIXTURES', 'What comes next', $upcoming) . '</div>';

        return $this->html('World', $body, $saveId, 'world', 200, $session);
    }

    private function competition(string $saveId, string $competitionId, array &$session): array
    {
        $database = $this->database($saveId);
        $presentation = new CareerPresentationService($this->services);
        $snapshot = $presentation->competitionContext($database, $saveId);
        $competitionId = $competitionId !== '' ? $competitionId : (string) (((array) ($snapshot['summary']['current_competition'] ?? []))['id'] ?? '');
        if ($competitionId === '') { return $this->redirect(WebView::url('world', ['save' => $saveId])); }
        $controlledClubId = (string) (((array) ($snapshot['summary']['current_club'] ?? []))['id'] ?? '');
        if ($controlledClubId === '' && (($snapshot['summary']['international']['selected'] ?? false) === true)) { $controlledClubId = (string) ($snapshot['summary']['international']['team_id'] ?? ''); }
        $controlledPlayerId = (string) (($snapshot['summary']['player']['id'] ?? ''));
        $view = $presentation->competitionView($database, $competitionId, new SeasonId((string) $snapshot['summary']['current_season_id']), $snapshot['date'], $controlledClubId, $controlledPlayerId === '' ? null : $controlledPlayerId);
        $competition = $view['competition'];
        $leaderboardSection = $this->competitionLeaderboardSection((array) ($view['leaderboards'] ?? []));
        if ($competition->type() === CompetitionType::Continental) {
            $europe = (array) ($view['europe'] ?? []);
            $groups = '';
            foreach ((array) ($europe['groups'] ?? []) as $group) {
                if (!is_array($group)) { continue; }
                $rows = '';
                foreach ((array) ($group['table'] ?? []) as $index => $row) {
                    if (!is_array($row)) { continue; }
                    $class = ((string) ($row['club_id'] ?? '') === $controlledClubId) ? ' class="controlled-row"' : '';
                    $rows .= '<tr' . $class . '><td>' . ($index + 1) . '</td><td>' . WebView::e($row['club'] ?? $row['club_id'] ?? '') . '</td><td>' . (int) ($row['played'] ?? 0) . '</td><td>' . (int) ($row['wins'] ?? 0) . '</td><td>' . (int) ($row['draws'] ?? 0) . '</td><td>' . (int) ($row['losses'] ?? 0) . '</td><td>' . (int) ($row['goal_difference'] ?? 0) . '</td><td><strong>' . (int) ($row['points'] ?? 0) . '</strong></td></tr>';
                }
                $table = $rows === '' ? WebView::emptyState('No group results yet.') : '<div class="table-scroll"><table><thead><tr><th>Pos</th><th>Club</th><th>P</th><th>W</th><th>D</th><th>L</th><th>GD</th><th>Pts</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
                $groups .= WebView::section('GROUP ' . WebView::e($group['group'] ?? ''), 'Group-stage table', $table);
            }
            $rounds = '';
            foreach ((array) ($europe['rounds'] ?? []) as $round) {
                if (!is_array($round)) { continue; }
                $fixtures = '';
                foreach ((array) ($round['fixtures'] ?? []) as $fixture) {
                    if (!is_array($fixture)) { continue; }
                    $score = ($fixture['status'] ?? '') === 'completed' ? ' · ' . ($fixture['home_goals'] ?? 0) . '-' . ($fixture['away_goals'] ?? 0) : '';
                    $resolution = is_array($fixture['resolution'] ?? null) ? $fixture['resolution'] : [];
                    if (($resolution['extra_time_home_goals'] ?? 0) !== 0 || ($resolution['extra_time_away_goals'] ?? 0) !== 0) { $score .= ' (AET ' . (int) ($resolution['aet_home_goals'] ?? 0) . '-' . (int) ($resolution['aet_away_goals'] ?? 0) . ')'; }
                    if (($resolution['shootout_home_goals'] ?? null) !== null) { $score .= ' (PEN ' . (int) $resolution['shootout_home_goals'] . '-' . (int) $resolution['shootout_away_goals'] . ')'; }
                    $fixtures .= '<li>' . WebView::e(($fixture['date'] ?? '') . ' · ' . ($fixture['home'] ?? '') . ' vs ' . ($fixture['away'] ?? '') . $score) . (($fixture['controlled'] ?? false) ? ' <span class="you-mark">YOUR CLUB</span>' : '') . '</li>';
                }
                $rounds .= WebView::section(strtoupper((string) ($round['stage'] ?? 'ROUND')), 'Fixtures and results', $fixtures === '' ? WebView::emptyState('Fixtures will appear when this stage is drawn.') : '<ul class="fixture-list">' . $fixtures . '</ul>');
            }
            $remaining = array_map(static fn (array $club): string => (string) ($club['name'] ?? 'Club'), array_filter((array) ($europe['remaining_clubs'] ?? []), 'is_array'));
            $body = '<div class="page-heading"><div><div class="eyebrow">EUROPEAN COMPETITION</div><h1>' . WebView::e($competition->name()) . '</h1><p>Season ' . WebView::e($snapshot['summary']['current_season_label'] ?? $snapshot['summary']['current_season_id'] ?? '') . ' · stage: ' . WebView::e($europe['stage'] ?? '—') . ' · status: ' . WebView::e(ucwords(str_replace('_', ' ', (string) ($europe['status'] ?? 'not started')))) . '</p></div>' . WebView::link('world', ['save' => $saveId], 'Back to World') . '</div>' . $leaderboardSection . WebView::section('REMAINING CLUBS', 'Continental field', $remaining === [] ? WebView::emptyState('The field is not available yet.') : '<p>' . WebView::e(implode(' · ', $remaining)) . '</p>') . $groups . $rounds;
            return $this->html('European Competition', $body, $saveId, 'world', 200, $session);
        }
        if ($competition->type() === CompetitionType::International) {
            $international = (array) ($view['international'] ?? []);
            $groups = '';
            foreach ((array) ($international['groups'] ?? []) as $group) {
                if (!is_array($group)) { continue; }
                $rows = '';
                foreach ((array) ($group['table'] ?? []) as $index => $row) {
                    if (!is_array($row)) { continue; }
                    $class = ((string) ($row['team_id'] ?? '') === $controlledClubId) ? ' class="controlled-row"' : '';
                    $rows .= '<tr' . $class . '><td>' . ($index + 1) . '</td><td>' . WebView::e($row['team'] ?? $row['team_id'] ?? '') . '</td><td>' . (int) ($row['played'] ?? 0) . '</td><td>' . (int) ($row['wins'] ?? 0) . '</td><td>' . (int) ($row['draws'] ?? 0) . '</td><td>' . (int) ($row['losses'] ?? 0) . '</td><td>' . (int) ($row['gd'] ?? 0) . '</td><td><strong>' . (int) ($row['points'] ?? 0) . '</strong></td></tr>';
                }
                $groups .= WebView::section('GROUP ' . WebView::e($group['group'] ?? ''), 'National-team table', $rows === '' ? WebView::emptyState('No group results yet.') : '<div class="table-scroll"><table><thead><tr><th>Pos</th><th>Team</th><th>P</th><th>W</th><th>D</th><th>L</th><th>GD</th><th>Pts</th></tr></thead><tbody>' . $rows . '</tbody></table></div>');
            }
            $rounds = '';
            foreach ((array) ($international['rounds'] ?? []) as $round) {
                if (!is_array($round)) { continue; }
                $fixtures = '';
                foreach ((array) ($round['fixtures'] ?? []) as $fixture) {
                    if (!is_array($fixture)) { continue; }
                    $score = ($fixture['status'] ?? '') === 'completed' ? ' · ' . ($fixture['home_goals'] ?? 0) . '-' . ($fixture['away_goals'] ?? 0) : '';
                    $resolution = is_array($fixture['resolution'] ?? null) ? $fixture['resolution'] : [];
                    if (($resolution['extra_time_home_goals'] ?? 0) !== 0 || ($resolution['extra_time_away_goals'] ?? 0) !== 0) { $score .= ' (AET ' . (int) ($resolution['aet_home_goals'] ?? 0) . '-' . (int) ($resolution['aet_away_goals'] ?? 0) . ')'; }
                    if (($resolution['shootout_home_goals'] ?? null) !== null) { $score .= ' (PEN ' . (int) $resolution['shootout_home_goals'] . '-' . (int) $resolution['shootout_away_goals'] . ')'; }
                    $fixtures .= '<li>' . WebView::e(($fixture['date'] ?? '') . ' · ' . ($fixture['home'] ?? '') . ' vs ' . ($fixture['away'] ?? '') . $score) . (($fixture['controlled'] ?? false) ? ' <span class="you-mark">YOUR COUNTRY</span>' : '') . '</li>';
                }
                $rounds .= WebView::section(strtoupper((string) ($round['stage'] ?? 'ROUND')), 'Fixtures and results', $fixtures === '' ? WebView::emptyState('Fixtures will appear when this stage is drawn.') : '<ul class="fixture-list">' . $fixtures . '</ul>');
            }
            $remaining = array_map(static fn (array $team): string => (string) ($team['name'] ?? 'National Team'), array_filter((array) ($international['remaining_teams'] ?? []), 'is_array'));
            $body = '<div class="page-heading"><div><div class="eyebrow">INTERNATIONAL FOOTBALL</div><h1>' . WebView::e($competition->name()) . '</h1><p>Season ' . WebView::e($snapshot['summary']['current_season_id'] ?? '') . ' · stage: ' . WebView::e($international['stage'] ?? '—') . ' · status: ' . WebView::e(ucwords(str_replace('_', ' ', (string) ($international['status'] ?? 'not started')))) . '</p></div>' . WebView::link('international', ['save' => $saveId], 'Back to International') . '</div>' . WebView::section('REMAINING TEAMS', 'Championship field', $remaining === [] ? WebView::emptyState('The field is not available yet.') : '<p>' . WebView::e(implode(' · ', $remaining)) . '</p>') . $groups . $rounds;
            return $this->html('World Championship', $body, $saveId, 'international', 200, $session);
        }
        if ($competition->type() === CompetitionType::DomesticCup) {
            $cup = (array) ($view['cup'] ?? []);
            $rounds = '';
            foreach ((array) ($cup['rounds'] ?? []) as $round) {
                if (!is_array($round)) { continue; }
                $fixtures = '';
                foreach ((array) ($round['fixtures'] ?? []) as $fixture) {
                    if (!is_array($fixture)) { continue; }
                    $score = ($fixture['status'] ?? '') === 'completed' ? ' · ' . ($fixture['home_goals'] ?? 0) . '-' . ($fixture['away_goals'] ?? 0) : '';
                    if (($fixture['extra_time_home_goals'] ?? 0) !== 0 || ($fixture['extra_time_away_goals'] ?? 0) !== 0) { $score .= ' (AET ' . (int) ($fixture['aet_home_goals'] ?? 0) . '-' . (int) ($fixture['aet_away_goals'] ?? 0) . ')'; }
                    if (($fixture['shootout_home_goals'] ?? null) !== null) { $score .= ' (pens ' . (int) $fixture['shootout_home_goals'] . '-' . (int) $fixture['shootout_away_goals'] . ')'; }
                    $fixtures .= '<li>' . WebView::e(($fixture['date'] ?? '') . ' · ' . ($fixture['home'] ?? '') . ' vs ' . ($fixture['away'] ?? '') . $score) . (($fixture['controlled'] ?? false) ? ' <span class="you-mark">YOUR CLUB</span>' : '') . '</li>';
                }
                $rounds .= WebView::section(strtoupper((string) ($round['stage'] ?? 'ROUND')), 'Round fixtures', $fixtures === '' ? WebView::emptyState('Fixtures will appear when this round is drawn.') : '<ul class="fixture-list">' . $fixtures . '</ul>');
            }
            $remaining = array_map(static fn (array $club): string => (string) ($club['name'] ?? 'Club'), array_filter((array) ($cup['remaining_clubs'] ?? []), 'is_array'));
            $body = '<div class="page-heading"><div><div class="eyebrow">DOMESTIC CUP</div><h1>' . WebView::e($competition->name()) . '</h1><p>Season ' . WebView::e($snapshot['summary']['current_season_label'] ?? $snapshot['summary']['current_season_id'] ?? '') . ' · Knockout football · current round: ' . WebView::e($cup['current_round'] ?? '—') . ' · status: ' . WebView::e(ucwords(str_replace('_', ' ', (string) ($cup['status'] ?? 'not started')))) . '</p></div>' . WebView::link('world', ['save' => $saveId], 'Back to World') . '</div>' . $leaderboardSection . WebView::section('REMAINING CLUBS', 'Still in the cup', $remaining === [] ? WebView::emptyState('The draw is not available yet.') : '<p>' . WebView::e(implode(' · ', $remaining)) . '</p>') . $rounds;
            return $this->html('Domestic Cup', $body, $saveId, 'world', 200, $session);
        }
        $rows = '';
        foreach ((array) ($view['standings'] ?? []) as $index => $row) {
            $class = ($row['controlled'] ?? false) ? ' class="controlled-row"' : '';
            $rows .= '<tr' . $class . '><td>' . ($index + 1) . '</td><td><a class="table-link" href="' . WebView::e(WebView::url('club', ['save' => $saveId, 'club' => $row['club_id'] ?? ''])) . '">' . WebView::e($row['club'] ?? '') . '</a></td><td>' . (int) ($row['played'] ?? 0) . '</td><td>' . (int) ($row['wins'] ?? 0) . '</td><td>' . (int) ($row['draws'] ?? 0) . '</td><td>' . (int) ($row['losses'] ?? 0) . '</td><td>' . (int) ($row['goal_difference'] ?? $row['gd'] ?? 0) . '</td><td><strong>' . (int) ($row['points'] ?? 0) . '</strong></td></tr>';
        }
        $table = $rows === '' ? WebView::emptyState('Standings are not available.') : '<div class="table-scroll"><table><thead><tr><th>Pos</th><th>Club</th><th>P</th><th>W</th><th>D</th><th>L</th><th>GD</th><th>Pts</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
        $recent = $this->fixtureList($view['recent_results'] ?? [], 'No completed results yet.');
        $upcoming = $this->fixtureList($view['upcoming_fixtures'] ?? [], 'No upcoming fixtures currently scheduled.');
        $body = '<div class="page-heading"><div><div class="eyebrow">COMPETITION</div><h1>' . WebView::e($competition->name()) . '</h1><p>Season ' . WebView::e($snapshot['summary']['current_season_label'] ?? $snapshot['summary']['current_season_id'] ?? '') . ' · Tier ' . WebView::e($competition->tier()) . ' · canonical standings and fixtures.</p></div>' . WebView::link('world', ['save' => $saveId], 'Back to World') . '</div>' . $leaderboardSection . WebView::section('STANDINGS', 'League table', $table) . '<div class="two-column">' . WebView::section('RECENT RESULTS', 'Latest completed fixtures', $recent) . WebView::section('UPCOMING FIXTURES', 'Next scheduled fixtures', $upcoming) . '</div>';

        return $this->html('Competition', $body, $saveId, 'world', 200, $session);
    }

    private function international(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $seasonId = (string) ($snapshot['summary']['current_season_id'] ?? '');
        $links = '';
        foreach ((new CompetitionRepository($database))->bySeason(new SeasonId($seasonId)) as $competition) {
            if ($competition->type() !== CompetitionType::International) { continue; }
            $links .= '<li>' . WebView::link('competition', ['save' => $saveId, 'competition' => $competition->id()->value()], $competition->name(), 'text-link') . '</li>';
        }
        $teams = '';
        foreach ($this->services->nationalTeams()->teams($database) as $team) {
            $teams .= '<li>' . WebView::link('national-team', ['save' => $saveId, 'team' => $team['id']], $team['name'], 'text-link') . ' · ' . WebView::e($team['pool']) . ' eligible Players · strength ' . WebView::e($team['strength']) . '</li>';
        }
        $body = '<div class="page-heading"><div><div class="eyebrow">WORLD · INTERNATIONAL</div><h1>National Teams</h1><p>Generic national presentation built from the existing Player world. No national-team management or licensed federation content is included.</p></div></div>' . WebView::section('CHAMPIONSHIP', 'Competitions', $links === '' ? WebView::emptyState('The next World Championship is not initialized yet.') : '<ul class="fixture-list">' . $links . '</ul>') . WebView::section('NATIONAL TEAMS', 'Supported countries', '<ul class="fixture-list">' . $teams . '</ul>');

        return $this->html('International Football', $body, $saveId, 'international', 200, $session);
    }

    private function nationalTeam(string $saveId, string $teamId, array &$session): array
    {
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $seasonId = (string) ($snapshot['summary']['current_season_id'] ?? '');
        if ($teamId === '' || $seasonId === '' || !$this->services->nationalTeams()->isNationalTeam($teamId)) {
            return $this->redirect(WebView::url('international', ['save' => $saveId]));
        }
        $team = array_values(array_filter($this->services->nationalTeams()->teams($database), static fn (array $row): bool => $row['id'] === $teamId))[0] ?? null;
        if ($team === null) {
            return $this->redirect(WebView::url('international', ['save' => $saveId]));
        }
        $season = new SeasonId($seasonId);
        $playerRepository = new PlayerRepository($database);
        $clubSquads = $this->services->clubModule()->service()->squadRepository($database);
        $clubRepository = $this->services->clubModule()->service()->repository($database);
        $groups = ['Goalkeepers' => [], 'Defenders' => [], 'Midfielders' => [], 'Forwards' => []];
        foreach ($this->services->nationalTeams()->squad($database, $teamId, $season) as $row) {
            $player = $playerRepository->get(new \Goal\Legacy\Modules\Player\Domain\PlayerId((string) $row['player_id']));
            $memberships = array_values(array_filter($clubSquads->byPlayer($player->id()), static fn ($membership): bool => $membership->seasonId()->value() === $seasonId));
            $clubName = 'Free Agent';
            if ($memberships !== []) {
                $clubName = $clubRepository->get($memberships[0]->clubId())->canonicalName();
            }
            $groups[$this->positionGroup($player->primaryPosition())][] = WebView::playerCard(
                WebView::url('profile', ['save' => $saveId, 'player' => $player->id()->value()]),
                $this->portraitUrl($saveId, $player->id()->value(), 'club', 128),
                $player->preferredName(),
                CareerLabels::position($player->primaryPosition()->value) . ' · OVR ' . $player->overallRating() . ' · ' . $clubName,
                CareerLabels::value((string) ($row['status'] ?? 'selected')) . ' · ' . CareerLabels::value((string) ($row['role'] ?? $player->primaryPosition()->value)),
            );
        }
        $squadHtml = '';
        foreach ($groups as $label => $cards) {
            if ($cards !== []) { $squadHtml .= WebView::section('SQUAD', $label, '<div class="squad-grid">' . implode('', $cards) . '</div>', 'squad-group'); }
        }
        $competitionRepository = new CompetitionRepository($database);
        $fixtures = array_values(array_filter((new MatchRepository($database))->byClub($teamId, $season), static fn (GameMatch $match): bool => $match->status() !== MatchStatus::Scheduled || !$match->scheduledDate()->isBefore($snapshot['date'])));
        usort($fixtures, static fn (GameMatch $left, GameMatch $right): int => strcmp($left->scheduledDate()->toIsoString() . $left->id()->value(), $right->scheduledDate()->toIsoString() . $right->id()->value()));
        $fixtureLines = '';
        foreach (array_slice($fixtures, 0, 8) as $fixture) {
            $opponent = $fixture->homeClubId()->value() === $teamId ? $fixture->awayClubId()->value() : $fixture->homeClubId()->value();
            $opponent = $this->services->nationalTeams()->displayName($database, $opponent);
            $score = $fixture->result() === null ? 'upcoming' : $fixture->result()->homeGoals() . '-' . $fixture->result()->awayGoals();
            $fixtureLines .= '<li>' . WebView::e($fixture->scheduledDate()->toIsoString() . ' · ' . ($fixture->homeClubId()->value() === $teamId ? $team['name'] . ' vs ' . $opponent : $opponent . ' vs ' . $team['name']) . ' · ' . $score . ' · ' . ($competitionRepository->get($fixture->competitionId())->name())) . '</li>';
        }
        $body = '<div class="page-heading"><div><div class="eyebrow">NATIONAL TEAM</div><h1>' . WebView::e($team['name']) . '</h1><p>Season ' . WebView::e($seasonId) . ' · strength ' . WebView::e($team['strength']) . ' · ' . WebView::e($team['pool']) . ' eligible Players</p></div>' . WebView::link('international', ['save' => $saveId], 'Back to International') . '</div>' . ($squadHtml === '' ? WebView::emptyState('This Nation does not yet have a usable senior squad.') : $squadHtml) . WebView::section('FIXTURES', 'Upcoming and recent international football', $fixtureLines === '' ? WebView::emptyState('No national-team fixtures are scheduled.') : '<ul class="fixture-list">' . $fixtureLines . '</ul>');

        return $this->html('National Team', $body, $saveId, 'international', 200, $session);
    }

    private function club(string $saveId, string $clubId, array &$session): array
    {
        if ($clubId === '') { return $this->redirect(WebView::url('world', ['save' => $saveId])); }
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $controlledClubId = (string) (((array) ($snapshot['summary']['current_club'] ?? []))['id'] ?? '');
        $view = (new CareerPresentationService($this->services))->clubView($database, $clubId, new SeasonId((string) $snapshot['summary']['current_season_id']), $snapshot['date'], $controlledClubId);
        $club = $view['club'];
        $competition = $view['competition'];
        $nation = (new NationRepository($database))->find($club->nationId());
        $position = $view['position'] === null ? '—' : (string) $view['position'];
        $clubSeason = is_array($view['club_season'] ?? null) ? $view['club_season'] : null;
        $recent = $this->fixtureList($view['recent_results'] ?? [], 'No completed results yet.');
        $upcoming = $this->fixtureList($view['upcoming_fixtures'] ?? [], 'No upcoming fixtures currently scheduled.');
        $objectiveBody = $clubSeason === null ? WebView::emptyState('No League objective is available for this Club in the current Season.') : '<div class="stat-grid compact">' . WebView::stat('Expectation', CareerLabels::value($clubSeason['expectation'] ?? null)) . WebView::stat('Progress', CareerLabels::value($clubSeason['progress'] ?? null)) . WebView::stat('Pressure', CareerLabels::value($clubSeason['pressure'] ?? null)) . '</div><p class="muted">' . WebView::e(CareerLabels::value($clubSeason['season']['phase'] ?? null, 'Current Season')) . ' · Position ' . WebView::e($clubSeason['league']['position'] ?? '—') . ' of ' . WebView::e($clubSeason['league']['size'] ?? '—') . '</p>';
        foreach ([['label' => 'Cup', 'key' => 'cup'], ['label' => 'Europe', 'key' => 'europe']] as $knockout) {
            $context = $clubSeason === null || !is_array($clubSeason[$knockout['key']] ?? null) ? null : $clubSeason[$knockout['key']];
            if ($context !== null) {
                $objectiveBody .= '<p><strong>' . $knockout['label'] . ':</strong> ' . WebView::e($context['competition'] ?? $knockout['label']) . ' · ' . WebView::e(CareerLabels::value($context['status'] ?? null, 'Not started')) . '</p>';
            }
        }
        $body = '<div class="page-heading"><div><div class="eyebrow">CLUB</div><h1>' . WebView::e($club->canonicalName()) . '</h1><p>' . WebView::e($club->city()) . ' · ' . WebView::e($nation?->displayName() ?? 'Football world') . ($competition === null ? '' : ' · ' . WebView::e($competition->name())) . '</p></div>' . WebView::link('competition', ['save' => $saveId, 'competition' => $competition?->id()->value()], 'Back to Competition') . '</div>' . WebView::section('CLUB CONTEXT', 'Current position', '<div class="stat-grid compact">' . WebView::stat('League position', $position) . WebView::stat('Competition', $competition?->name() ?? 'Not available') . WebView::stat('Tier', $competition?->tier() ?? '—') . '</div>') . WebView::section('SEASON EXPECTATION', 'Football stakes', $objectiveBody) . '<div class="two-column">' . WebView::section('RECENT RESULTS', 'Club results', $recent) . WebView::section('UPCOMING FIXTURES', 'Club schedule', $upcoming) . '</div>' . WebView::section('SQUAD', 'Current Players', WebView::link('squad', ['save' => $saveId, 'club' => $clubId], 'Open Squad'));

        return $this->html('Club', $body, $saveId, 'world', 200, $session);
    }

    private function relationships(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $summary = $snapshot['summary'];
        $social = (array) ($summary['social'] ?? []);
        $socialService = $this->services->playerModule()->service()->socialService();
        $playerId = (string) ($summary['player']['id'] ?? '');
        $relationships = $socialService->relationships($database, $playerId);
        $cards = '';
        foreach ($relationships as $relationship) {
            if (!is_array($relationship)) { continue; }
            $cards .= '<div class="panel relationship-card"><div class="eyebrow">' . WebView::e(strtoupper((string) ($relationship['type'] ?? 'relationship'))) . '</div><h2>' . WebView::e((string) ($relationship['name'] ?? 'Player')) . '</h2><p>' . WebView::e((string) ($relationship['context'] ?? 'Football relationship')) . '</p><small>' . WebView::e(CareerLabels::position($relationship['position'] ?? null)) . '</small></div>';
        }
        $history = '';
        foreach ($socialService->history($database, $playerId, 8) as $item) {
            if (is_array($item)) { $history .= '<li>' . WebView::e((string) ($item['event_date'] ?? '')) . ' · ' . WebView::e((string) ($item['headline'] ?? '')) . '</li>'; }
        }
        $manager = '<div class="stat-grid compact">' . WebView::stat('Public profile', $social['public_profile_label'] ?? 'Unknown') . WebView::stat('Club standing', $social['club_standing_label'] ?? 'New Arrival') . WebView::stat('Supporters', $social['supporter_sentiment'] ?? 'Neutral') . WebView::stat('Manager', $social['manager_relationship'] ?? 'Professional') . '</div><p class="muted">Manager context is Club-scoped; GOAL: Legacy does not simulate manager lives or a world social graph.</p>';
        $body = '<div class="page-heading"><div><div class="eyebrow">CAREER · RELATIONSHIPS</div><h1>Football relationships</h1><p>Meaningful relationships emerge from football moments and remain bounded to your Career.</p></div></div>' . WebView::section('CURRENT CONTEXT', 'Club and public standing', $manager) . ($cards === '' ? WebView::section('RELATIONSHIPS', 'Dressing room and rivals', WebView::emptyState('No persistent football relationships yet.')) : '<div class="two-column">' . $cards . '</div>') . WebView::section('SOCIAL HISTORY', 'Landmark moments', $history === '' ? WebView::emptyState('No landmark social moments yet.') : '<ul class="timeline compact-timeline">' . $history . '</ul>');

        return $this->html('Relationships', $body, $saveId, 'relationships', 200, $session);
    }

    private function pulse(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $summary = $snapshot['summary'];
        $player = (array) ($summary['player'] ?? []);
        $playerId = (string) ($player['id'] ?? '');
        $pulse = $this->services->playerModule()->service()->pulseService();
        $context = $pulse->context($database, $playerId);
        $feed = $pulse->feed($database, $playerId, 40);
        $pending = $pulse->pendingResponse($database, $playerId);
        $posts = '';
        $feedById = [];
        foreach ($feed as $feedItem) { if (is_array($feedItem) && isset($feedItem['id'])) { $feedById[(string) $feedItem['id']] = $feedItem; } }
        $actorLabels = ['fan' => 'Supporters', 'club' => 'Club', 'media' => 'Media', 'teammate' => 'Teammate', 'rival' => 'Rival', 'competition' => 'Competition', 'national' => 'National Team', 'player' => 'You'];
        foreach ($feed as $item) {
            if (!is_array($item)) { continue; }
            $actorType = (string) ($item['actor_type'] ?? 'fan');
            $label = $actorLabels[$actorType] ?? 'Football world';
            $depth = max(0, min(2, (int) ($item['depth'] ?? 0)));
            $reference = '';
            $parentId = (string) ($item['parent_id'] ?? '');
            $quoteId = (string) ($item['quote_id'] ?? '');
            $referenceId = $parentId !== '' ? $parentId : $quoteId;
            if ($referenceId !== '' && isset($feedById[$referenceId])) {
                $referenced = $feedById[$referenceId];
                $referenceLabel = $parentId !== '' ? 'Replying to ' : 'Quote reaction to ';
                $referencedIdentity = ($referenced['identity_name'] ?? null) !== null ? (string) $referenced['identity_name'] . ' · @' . (string) ($referenced['identity_handle'] ?? '') : (string) ($referenced['actor_name'] ?? 'Football world');
                $reference = '<div class="pulse-thread-reference"><strong>' . WebView::e($referenceLabel . $referencedIdentity) . '</strong><span>' . WebView::e((string) ($referenced['text'] ?? '')) . '</span></div>';
            }
            $identityDisplay = ($item['identity_name'] ?? null) !== null ? (string) $item['identity_name'] . ' · @' . (string) ($item['identity_handle'] ?? '') : (string) ($item['actor_name'] ?? 'Football world');
            $posts .= '<article class="pulse-post pulse-depth-' . $depth . '"><div class="pulse-post-meta"><strong>' . WebView::e($identityDisplay) . '</strong><span>' . WebView::e($label) . ' · ' . WebView::e($item['date'] ?? '') . '</span></div>' . $reference . '<p>' . WebView::e($item['text'] ?? '') . '</p><small>' . WebView::e(number_format((int) ($item['engagement'] ?? 0))) . ' reactions</small></article>';
        }
        $response = '';
        if (is_array($pending)) {
            $choices = '';
            foreach ((array) ($pending['choices'] ?? []) as $choice) {
                if (!is_array($choice)) { continue; }
                $choices .= '<label class="choice-card"><input type="radio" name="choice" value="' . WebView::e($choice['id'] ?? '') . '" required><span>' . WebView::e($choice['label'] ?? 'Respond') . '</span></label>';
            }
            $response = WebView::section('PENDING RESPONSE', 'Your voice on Pulse', '<form method="post" action="' . WebView::e(WebView::url('action')) . '" class="panel choice-panel" data-busy><input type="hidden" name="action" value="resolve_pulse"><input type="hidden" name="save" value="' . WebView::e($saveId) . '"><input type="hidden" name="source_key" value="' . WebView::e($pending['source_key'] ?? '') . '"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'pulse_' . $saveId . '_' . (string) ($pending['source_key'] ?? ''))) . '"><div class="choice-list">' . $choices . '</div><button class="button button-primary" type="submit">Post response</button></form>');
        }
        $header = '<div class="page-heading"><div><div class="eyebrow">PULSE · PUBLIC FOOTBALL WORLD</div><h1>' . WebView::e($player['preferred_name'] ?? 'Player') . ' on Pulse</h1><p>Public reaction derived from canonical football facts. Pulse never changes the Match or Career truth.</p></div></div>';
        $profile = WebView::section('PLAYER SOCIAL HEADER', 'Audience', '<div class="stat-grid compact">' . WebView::stat('Audience', $context['audience_band'] ?? 'Local Following') . WebView::stat('Following', $context['followers_label'] ?? '120') . WebView::stat('Public profile', ((array) ($summary['social'] ?? []))['public_profile_label'] ?? 'Unknown') . WebView::stat('Supporters', ((array) ($summary['social'] ?? []))['supporter_sentiment'] ?? 'Neutral') . '</div>');
        $feedBody = $posts === '' ? WebView::emptyState('Your football story is only starting to get noticed.') : '<div class="pulse-feed">' . $posts . '</div>';

        return $this->html('Pulse', $header . $profile . $response . WebView::section('PULSE FEED', 'Reactions on Pulse', $feedBody), $saveId, 'pulse', 200, $session);
    }

    private function news(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $items = '';
        foreach ((new CareerPresentationService($this->services))->news($database, $snapshot['summary'], $snapshot['date']) as $item) { $items .= '<article class="news-item"><time>' . WebView::e($item['date'] ?? '') . '</time><p>' . WebView::e($item['headline'] ?? '') . '</p></article>'; }
        $body = '<div class="page-heading"><div><div class="eyebrow">NEWS</div><h1>Your football world</h1><p>Canonical results, movement, performance, and career moments.</p></div></div>' . ($items === '' ? WebView::emptyState('No career news yet.') : '<div class="news-feed">' . $items . '</div>');

        return $this->html('News', $body, $saveId, 'news', 200, $session);
    }

    private function training(string $saveId, array &$session): array
    {
        $snapshot = $this->snapshot($saveId, $this->database($saveId));
        $summary = $snapshot['summary'];
        $progression = (new CareerPresentationService($this->services))->progressionContext($summary);
        if (($summary['career_state'] ?? 'active') === 'retired') {
            return $this->html('Training', $this->careerIdentityFromSummary($summary) . '<div class="page-heading"><div><div class="eyebrow">TRAINING & PRIORITIES</div><h1>Career complete</h1><p>Training and active playing priorities are closed after retirement.</p></div></div>' . WebView::section('READ-ONLY', 'Final Career state', WebView::emptyState('Your development record remains available in Career Legacy.')) . '<div class="form-actions">' . WebView::link('legacy', ['save' => $saveId], 'Open Career Legacy', 'button button-primary') . '</div>', $saveId, 'training', 200, $session);
        }
        $focus = (string) ($summary['training_focus'] ?? 'balanced');
        $priority = (string) ($summary['priority'] ?? 'balanced');
        $focusOptions = ''; foreach (TrainingFocus::cases() as $item) { $focusOptions .= '<option value="' . $item->value . '"' . ($focus === $item->value ? ' selected' : '') . '>' . WebView::e(CareerLabels::value($item->value)) . '</option>'; }
        $priorityOptions = ''; foreach (CareerPriority::cases() as $item) { $priorityOptions .= '<option value="' . $item->value . '"' . ($priority === $item->value ? ' selected' : '') . '>' . WebView::e(CareerLabels::value($item->value)) . '</option>'; }
        $readiness = (array) ($summary['readiness'] ?? []);
        $workload = is_array($readiness['workload'] ?? null) ? $readiness['workload'] : [];
        $readinessPanel = '<div class="stat-grid compact">' . WebView::stat('Readiness', CareerLabels::value($readiness['label'] ?? null, 'Ready')) . WebView::stat('Workload', CareerLabels::value($workload['label'] ?? null, 'Normal')) . WebView::stat('Recent minutes', (int) ($workload['recent_minutes'] ?? 0)) . WebView::stat('Intensity', CareerLabels::value($summary['training_intensity'] ?? 'normal')) . '</div><p class="muted">' . WebView::e((string) ($readiness['description'] ?? 'Recovery is calculated from simulation time, not page views.')) . '</p>';
        $position = (array) ($summary['position_development'] ?? []);
        $positionActions = '';
        foreach ((array) ($position['eligible_next_positions'] ?? []) as $candidate) {
            if (!is_array($candidate)) { continue; }
            $value = (string) ($candidate['position'] ?? '');
            $positionActions .= '<p><strong>' . WebView::e(CareerLabels::position($value)) . '</strong> · eligible development path ' . WebView::form('set_position_focus', 'Develop this position', ['save' => $saveId, 'position' => $value, 'token' => $this->issueToken($session, 'set_position_focus_' . $saveId . '_' . $value)], 'button button-secondary') . '</p>';
        }
        if (($position['developing_position'] ?? null) !== null) {
            $positionActions .= '<p><strong>Current focus:</strong> ' . WebView::e(CareerLabels::position($position['developing_position'])) . ' · ' . (int) ($position['progress'] ?? 0) . '% complete ' . WebView::form('cancel_position_focus', 'Cancel focus', ['save' => $saveId, 'token' => $this->issueToken($session, 'cancel_position_focus_' . $saveId)], 'button button-secondary') . '</p>';
        } elseif (($position['secondary_positions'] ?? []) !== []) {
            foreach ((array) $position['secondary_positions'] as $secondary) {
                $positionActions .= WebView::form('change_primary_position', 'Make ' . CareerLabels::position(is_string($secondary) ? $secondary : null) . ' primary', ['save' => $saveId, 'position' => (string) $secondary, 'token' => $this->issueToken($session, 'change_primary_position_' . $saveId . '_' . $secondary)], 'button button-secondary');
            }
        }
        $positionPanel = '<div class="stat-grid compact">' . WebView::stat('Primary', CareerLabels::position($position['primary_position'] ?? null)) . WebView::stat('Secondary', ($position['secondary_positions'] ?? []) === [] ? 'None' : implode(', ', array_map(static fn (mixed $value): string => CareerLabels::position(is_string($value) ? $value : null), (array) $position['secondary_positions']))) . WebView::stat('Progress', ($position['developing_position'] ?? null) === null ? 'No active focus' : ((int) ($position['progress'] ?? 0)) . '%') . '</div><p class="muted">Position development is a medium-term training choice. It uses canonical training blocks and does not change attributes or guarantee selection. Making a completed secondary position primary preserves the Player and attributes while changing future football context.</p>' . ($positionActions === '' ? WebView::emptyState('No adjacent position currently fits this Player profile.') : $positionActions);
        $weakFoot = (array) ($summary['weak_foot_development'] ?? []);
        $weakFootPanel = '<div class="stat-grid compact">' . WebView::stat('Preferred foot', (($summary['player']['preferred_foot'] ?? 'right') === 'left') ? 'Left' : 'Right') . WebView::stat('Weak foot', $weakFoot['label'] ?? 'Derived') . WebView::stat('Progress', isset($weakFoot['progress']) ? ((int) $weakFoot['progress']) . '%' : 'Identity') . '</div><p class="muted">Weak-foot focus uses the same bounded training blocks as other development and competes with position focus. It never changes attributes or readiness by itself.</p>';
        $body = $this->careerIdentityFromSummary($summary) . '<div class="page-heading"><div><div class="eyebrow">TRAINING & PRIORITIES</div><h1>Shape the next block</h1><p>Choose where your next block puts its energy. Your focus guides development and recovery.</p></div></div>' . WebView::section('READINESS', 'Current football state', $readinessPanel) . WebView::section('DEVELOPMENT FEEDBACK', 'What has changed recently', $this->progressionSection($progression)) . WebView::section('POSITION DEVELOPMENT', 'Build another football option', $positionPanel) . WebView::section('FOOTBALL IDENTITY', 'Bounded weak-foot development', $weakFootPanel) . '<div class="two-column"><form method="post" action="' . WebView::e(WebView::url('action')) . '" class="panel form-panel" data-busy><input type="hidden" name="action" value="set_training"><input type="hidden" name="save" value="' . WebView::e($saveId) . '"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'set_training_' . $saveId)) . '"><label>Training focus<select name="focus">' . $focusOptions . '</select></label><p class="muted">Focus directs where the next development block can make progress.</p><button class="button button-primary" type="submit">Save training focus</button></form><form method="post" action="' . WebView::e(WebView::url('action')) . '" class="panel form-panel" data-busy><input type="hidden" name="action" value="set_priority"><input type="hidden" name="save" value="' . WebView::e($saveId) . '"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'set_priority_' . $saveId)) . '"><label>Career priority<select name="priority">' . $priorityOptions . '</select></label><p class="muted">Recovery and lifestyle priorities use a light load; Development uses an intense block.</p><button class="button button-primary" type="submit">Save priority</button></form></div>';

        return $this->html('Training', $body, $saveId, 'training', 200, $session);
    }

    private function finances(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $playerId = (string) (($snapshot['summary']['player']['id'] ?? ''));
        $finance = $this->services->playerFinanceService()->summary($database, $playerId, $snapshot['date']);
        $transactionRows = '';
        foreach ((array) ($finance['transactions'] ?? []) as $transaction) {
            if (!is_array($transaction)) { continue; }
            $amount = (int) ($transaction['amount'] ?? 0);
            $transactionRows .= '<tr><td>' . WebView::e($transaction['occurred_date'] ?? '') . '</td><td>' . WebView::e($this->financeType((string) ($transaction['type'] ?? ''))) . '</td><td>' . WebView::e($transaction['context'] ?? '') . '</td><td class="money ' . ($amount < 0 ? 'money-out' : 'money-in') . '">' . WebView::e(($amount < 0 ? '-' : '+') . $this->money(abs($amount))) . '</td><td>' . WebView::e($this->money((int) ($transaction['balance_after'] ?? 0))) . '</td></tr>';
        }
        $transactions = $transactionRows === '' ? WebView::emptyState('No financial transactions yet.') : '<div class="table-scroll"><table><thead><tr><th>Date</th><th>Type</th><th>Context</th><th>Amount</th><th>Balance</th></tr></thead><tbody>' . $transactionRows . '</tbody></table></div>';
        $owned = (array) ($finance['owned'] ?? []);
        $ownedText = $owned === [] ? WebView::emptyState('No lifestyle assets owned yet.') : '<ul class="timeline">' . implode('', array_map(static fn (array $item): string => '<li>' . WebView::e($item['label'] ?? $item['item_id'] ?? 'Lifestyle asset') . ' · ' . WebView::e(($item['active'] ?? false) ? 'Active' : 'Owned') . '</li>', $owned)) . '</ul>';
        $financialContext = (array) ($finance['financial_context'] ?? []);
        $body = '<div class="page-heading"><div><div class="eyebrow">FINANCES</div><h1>Your football earnings</h1><p>Wages arrive through simulated calendar time. Browsing this page never processes payroll.</p><p><strong>' . WebView::e($financialContext['label'] ?? 'Starting out') . ':</strong> ' . WebView::e($financialContext['description'] ?? '') . '</p></div></div>';
        $body .= '<div class="stat-grid"><div class="stat stat-highlight"><span>Balance</span><strong>' . WebView::e($this->money((int) ($finance['balance'] ?? 0))) . '</strong></div>' . WebView::stat('Current wage', $finance['current_wage'] === null ? 'No active wage' : $this->money((int) $finance['current_wage']) . ' / week') . WebView::stat('Wage earnings', $this->money((int) ($finance['wage_income'] ?? 0))) . WebView::stat('All income', $this->money((int) ($finance['income'] ?? 0))) . WebView::stat('Career spending', $this->money((int) ($finance['spending'] ?? 0))) . '</div>';
        $body .= '<div class="dashboard-grid"><div class="dashboard-main">' . WebView::section('RECENT ACTIVITY', 'Financial history', $transactions) . '</div><aside class="dashboard-side">' . WebView::section('LIFESTYLE', 'Owned assets', $ownedText) . WebView::section('NEXT STEP', 'Use your earnings', WebView::link('lifestyle', ['save' => $saveId], 'Browse Lifestyle', 'button button-primary')) . '</aside></div>';

        return $this->html('Finances', $body, $saveId, 'finances', 200, $session);
    }

    private function lifestyle(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $snapshot = $this->snapshot($saveId, $database);
        $playerId = (string) (($snapshot['summary']['player']['id'] ?? ''));
        if (($snapshot['summary']['career_state'] ?? 'active') === 'retired') {
            return $this->html('Lifestyle', '<div class="page-heading"><div><div class="eyebrow">LIFESTYLE</div><h1>Career complete</h1><p>New active Career purchases are closed after retirement.</p></div></div>' . WebView::section('OWNED ASSETS', 'Historical balance', WebView::emptyState('Existing assets and balance remain visible in Finances.')) . '<div class="form-actions">' . WebView::link('finances', ['save' => $saveId], 'Open Finances', 'button button-primary') . WebView::link('legacy', ['save' => $saveId], 'Open Career Legacy') . '</div>', $saveId, 'lifestyle', 200, $session);
        }
        $finance = $this->services->playerFinanceService()->summary($database, $playerId, $snapshot['date']);
        $owned = (array) ($finance['owned_ids'] ?? []);
        $ownedRows = [];
        foreach ((array) ($finance['owned'] ?? []) as $ownedItem) { if (is_array($ownedItem)) { $ownedRows[(string) ($ownedItem['item_id'] ?? $ownedItem['id'] ?? '')] = $ownedItem; } }
        $groups = [];
        foreach (LifestyleCatalog::all() as $item) { $groups[$item['category']][] = $item; }
        $sections = '';
        foreach ($groups as $category => $items) {
            $cards = '';
            foreach ($items as $item) {
                $isOwned = isset($owned[$item['id']]);
                $affordable = (int) ($finance['balance'] ?? 0) >= (int) $item['price'];
                $ownedRow = $ownedRows[$item['id']] ?? null;
                $isActive = is_array($ownedRow) && (bool) ($ownedRow['active'] ?? false);
                $status = $isOwned ? ($isActive ? 'ACTIVE' : 'OWNED') : ($affordable ? 'AFFORDABLE' : 'LOCKED · EARN MORE');
                $action = $isOwned ? ($isActive || LifestyleCatalog::isExperience($item) ? '<span class="tag">' . WebView::e($isActive ? 'Active' : 'Owned') . '</span>' : WebView::form('activate_lifestyle', 'Make active', ['save' => $saveId, 'item' => $item['id'], 'token' => $this->issueToken($session, 'activate_' . $saveId . '_' . $item['id'])], 'button button-secondary', 'data-busy')) : ($affordable ? WebView::form('purchase_lifestyle', 'Purchase', ['save' => $saveId, 'item' => $item['id'], 'confirm' => '1', 'token' => $this->issueToken($session, 'purchase_' . $saveId)], 'button button-primary', 'onsubmit="return confirm(\'Purchase this item?\')" data-busy') : '<span class="muted">Not affordable yet</span>');
                $effects = [];
                foreach ((array) ($item['effects'] ?? []) as $effect => $value) { $effects[] = $this->effectLabel((string) $effect); }
                $cards .= '<article class="lifestyle-card"><div><span class="eyebrow">' . WebView::e($item['tier']) . '</span><h2>' . WebView::e($item['label']) . '</h2><p>' . WebView::e($item['description']) . '</p><small>' . WebView::e($effects === [] ? 'Career flavor' : implode(' · ', $effects)) . '</small></div><div class="lifestyle-action"><strong>' . WebView::e($this->money((int) $item['price'])) . '</strong><span class="tag">' . WebView::e($status) . '</span>' . $action . '</div></article>';
            }
            $sections .= WebView::section('LIFESTYLE', $category, '<div class="lifestyle-list">' . $cards . '</div>');
        }
        $body = '<div class="page-heading"><div><div class="eyebrow">LIFESTYLE</div><h1>Build life around the football</h1><p>Balance: ' . WebView::e($this->money((int) ($finance['balance'] ?? 0))) . '. Purchases are optional, persistent, and never directly change attributes.</p></div></div>' . $sections . '<div class="form-actions">' . WebView::link('finances', ['save' => $saveId], 'Back to Finances') . WebView::link('home', ['save' => $saveId], 'Career Home') . '</div>';

        return $this->html('Lifestyle', $body, $saveId, 'finances', 200, $session);
    }

    private function event(string $saveId, array &$session): array
    {
        $database = $this->database($saveId);
        $career = (new CareerPlayerRepository($database))->get($saveId);
        $event = $this->services->playerModule()->service()->careerExperienceService()->pendingEvent($database, $career->playerId());
        if ($event === null) { return $this->redirect(WebView::url('home', ['save' => $saveId])); }
        $data = $event->toArray(); $choices = ''; foreach ($event->choices() as $index => $choice) { $choices .= '<label class="choice-card"><input type="radio" name="choice" value="' . ($index + 1) . '" required><span><strong>' . ($index + 1) . '.</strong> ' . WebView::e($choice['label'] ?? 'Available choice') . '</span></label>'; }
        $body = '<div class="decision-shell"><div class="eyebrow">CAREER EVENT · ' . WebView::e(CareerLabels::value($data['category'] ?? null)) . '</div><h1>' . WebView::e($data['title'] ?? 'Career moment') . '</h1><p class="lead">' . WebView::e($data['description'] ?? 'A decision is waiting.') . '</p><form method="post" action="' . WebView::e(WebView::url('action')) . '" class="panel choice-panel" data-busy><input type="hidden" name="action" value="resolve_event"><input type="hidden" name="save" value="' . WebView::e($saveId) . '"><input type="hidden" name="event_id" value="' . WebView::e($event->id()) . '"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'event_' . $saveId)) . '"><div class="choice-list">' . $choices . '</div><button class="button button-primary button-large" type="submit">Confirm choice</button></form></div>';

        return $this->html('Career Event', $body, $saveId, 'home', 200, $session);
    }

    private function decision(string $saveId, array &$session): array
    {
        $database = $this->database($saveId); $snapshot = $this->snapshot($saveId, $database); $decision = (new CareerPresentationService($this->services))->decision($snapshot['summary'], $database);
        if ($decision === null) { return $this->redirect(WebView::url('home', ['save' => $saveId])); }
        $options = '';
        $counterForms = '';
        foreach ((array) ($decision['options'] ?? []) as $index => $option) {
            if (!is_array($option)) { continue; }
            $club = is_array($option['club'] ?? null) ? ' · ' . ($option['club']['name'] ?? '') . (isset($option['club']['competition']) ? ' · ' . $option['club']['competition'] : '') : '';
            $details = '';
            if (($option['club_level'] ?? null) !== null) { $details .= ' · ' . (string) $option['club_level']; }
            if (($option['market_path'] ?? null) !== null) { $details .= ' · ' . (string) $option['market_path']; }
            if (($option['projected_role'] ?? null) !== null) { $details .= ' · Role: ' . (string) $option['projected_role']; }
            if (($option['wage'] ?? null) !== null) { $details .= ' · GC ' . number_format((int) $option['wage']) . '/week'; }
            if (($option['current_wage'] ?? null) !== null && ($option['wage'] ?? null) !== null) { $details .= ' · Current: GC ' . number_format((int) $option['current_wage']) . '/week'; }
            if (($option['term_seasons'] ?? null) !== null) { $details .= ' · Term: ' . (int) $option['term_seasons'] . ' Season' . ((int) $option['term_seasons'] === 1 ? '' : 's'); }
            if (($option['contract_end_date'] ?? null) !== null) { $details .= ' · Through ' . (string) $option['contract_end_date']; }
            if (($option['loan_end_date'] ?? null) !== null) { $details .= ' · Return: ' . (string) $option['loan_end_date']; }
            if (($option['parent_club_name'] ?? null) !== null) { $details .= ' · Parent Contract: ' . (string) $option['parent_club_name']; }
            if (($option['european_qualification'] ?? false) === true) { $details .= ' · Europe'; }
            if (($option['journey_context'] ?? null) !== null) { $details .= ' · ' . (string) $option['journey_context']; }
            if (($option['attachment_label'] ?? null) !== null) { $details .= ' · Current connection: ' . (string) $option['attachment_label']; }
            if (($option['reasons'] ?? []) !== []) { $details .= ' · ' . implode(', ', (array) $option['reasons']); }
            if (($option['trade_offs'] ?? []) !== []) { $details .= ' · ' . implode(' · ', array_slice((array) $option['trade_offs'], 0, 2)); }
            if (($option['known_effects'] ?? []) !== []) { $details .= ' · Known: ' . implode(' · ', array_slice((array) $option['known_effects'], 0, 2)); }
            if (($option['uncertain_effects'] ?? []) !== []) { $details .= ' · Not guaranteed: ' . implode(' · ', array_slice((array) $option['uncertain_effects'], 0, 1)); }
            $counter = '';
            if (($option['counter_available'] ?? false) === true) {
                $counterFormId = 'counter-contract-' . $index;
                $counter = '<button class="button button-secondary" type="submit" form="' . WebView::e($counterFormId) . '">Request modest wage increase</button>';
                $counterForms .= '<form id="' . WebView::e($counterFormId) . '" method="post" action="' . WebView::e(WebView::url('action')) . '" class="inline-form" data-busy><input type="hidden" name="action" value="counter_contract"><input type="hidden" name="save" value="' . WebView::e($saveId) . '"><input type="hidden" name="opportunity_id" value="' . WebView::e((string) ($decision['id'] ?? '')) . '"><input type="hidden" name="option_id" value="' . WebView::e((string) ($option['id'] ?? '')) . '"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'counter_decision_' . $saveId . '_' . (string) ($decision['id'] ?? '') . '_' . (string) ($option['id'] ?? ''))) . '"></form>';
            }
            $options .= '<div class="choice-card"><label><input type="radio" name="choice" value="' . ($index + 1) . '" required><span><strong>' . ($index + 1) . '.</strong> ' . WebView::e($option['label'] ?? 'Available choice') . WebView::e($club . $details) . '</span></label>' . $counter . '</div>';
        }
        $currentContext = is_array($decision['current_club_context'] ?? null) ? $decision['current_club_context'] : [];
        $attachmentContext = is_array($currentContext['attachment'] ?? null) ? $currentContext['attachment'] : [];
        $directionContext = is_array($currentContext['direction'] ?? null) ? $currentContext['direction'] : [];
        $currentContextFacts = '';
        if (($currentContext['role'] ?? null) !== null) { $currentContextFacts .= ' · Role: ' . CareerLabels::value($currentContext['role']); }
        if (($currentContext['playing_time'] ?? null) !== null) { $currentContextFacts .= ' · Playing time: ' . CareerLabels::value($currentContext['playing_time']); }
        if (($currentContext['club_objective'] ?? null) !== null) { $currentContextFacts .= ' · Objective: ' . CareerLabels::value($currentContext['club_objective']); }
        $decisionContext = ($attachmentContext !== [] || $directionContext !== [])
            ? '<div class="panel"><p><strong>Current connection:</strong> ' . WebView::e($attachmentContext['label'] ?? 'No current Club') . ' · <strong>Career direction:</strong> ' . WebView::e($directionContext['label'] ?? 'Developing') . WebView::e($currentContextFacts) . '</p><p class="muted">The facts below describe the trade-offs; the Player decides.</p></div>'
            : '';
        $choicePanel = $this->decisionChoicePanel($decision);
        $retirementDetails = ($decision['decision_kind'] ?? null) === 'retirement' ? '<div class="panel"><p><strong>Age:</strong> ' . WebView::e($decision['age'] ?? '—') . ' · <strong>Phase:</strong> ' . WebView::e(CareerLabels::value($decision['career_phase'] ?? null)) . ' · <strong>Role:</strong> ' . WebView::e(CareerLabels::value($decision['role'] ?? null, 'Not assigned')) . '</p><p><strong>Recent performance:</strong> ' . WebView::e(CareerLabels::value($decision['performance'] ?? null, 'Not enough evidence')) . ' · <strong>Career record:</strong> ' . WebView::e(((array) ($decision['career_stats'] ?? []))['appearances'] ?? 0) . ' appearances, ' . WebView::e(((array) ($decision['career_stats'] ?? []))['goals'] ?? 0) . ' goals, ' . WebView::e(((array) ($decision['career_stats'] ?? []))['assists'] ?? 0) . ' assists</p><p><strong>Honours:</strong> ' . WebView::e($decision['honours'] ?? 0) . ' · <strong>Awards:</strong> ' . WebView::e($decision['awards'] ?? 0) . '</p></div>' : '';
        $counterNotice = match ($decision['counter_response'] ?? null) {
            'accepted' => '<div class="panel"><p><strong>Counter accepted.</strong> The revised wage is now shown in the offer. Confirm the decision when ready.</p></div>',
            'rejected' => '<div class="panel"><p><strong>Counter declined.</strong> The original offer remains available and no Contract has changed.</p></div>',
            default => '',
        };
        $body = '<div class="decision-shell"><div class="eyebrow">CAREER DECISION · ' . WebView::e(CareerLabels::value($decision['decision_kind'] ?? null)) . '</div><h1>' . (($decision['decision_kind'] ?? null) === 'retirement' ? 'Your playing Career is at a boundary' : 'A decision is waiting') . '</h1><p class="lead">Current Club: ' . WebView::e($decision['current_club'] ?? 'Free Agent') . ' · ' . WebView::e(((array) ($decision['current_competition'] ?? []))['name'] ?? 'No competition') . '</p>' . (($decision['contract'] ?? '') === '' ? '' : '<p class="metric-note"><strong>Current terms:</strong> ' . WebView::e($decision['contract']) . '</p>') . $decisionContext . $choicePanel . $counterNotice . $retirementDetails . '<form method="post" action="' . WebView::e(WebView::url('action')) . '" class="panel choice-panel" onsubmit="return confirm(\'Apply this Career decision? The selected option will take effect now.\')" data-busy><input type="hidden" name="action" value="resolve_decision"><input type="hidden" name="save" value="' . WebView::e($saveId) . '"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'decision_' . $saveId)) . '"><div class="choice-list">' . $options . '</div><button class="button button-primary button-large" type="submit">Confirm decision</button></form>' . $counterForms . '</div>';

        return $this->html('Career Decision', $body, $saveId, 'home', 200, $session);
    }

    /** @param array<string, mixed> $decision */
    private function decisionChoicePanel(array $decision): string
    {
        $context = is_array($decision['choice_context'] ?? null) ? $decision['choice_context'] : [];
        if ($context === []) { return ''; }
        $comparison = is_array($context['comparison'] ?? null) ? ($context['comparison']['current'] ?? []) : [];
        $currentFacts = [];
        foreach ([
            'club' => 'Club',
            'competition' => 'Competition',
            'role' => 'Role',
            'wage' => 'Weekly wage',
            'end_date' => 'Contract through',
            'parent_club' => 'Parent Club',
        ] as $key => $label) {
            if (($comparison[$key] ?? null) === null || $comparison[$key] === '') { continue; }
            $value = $key === 'wage' ? 'GC ' . number_format((int) $comparison[$key]) . '/week' : (string) $comparison[$key];
            $currentFacts[] = '<span><strong>' . WebView::e($label) . '</strong><br>' . WebView::e($value) . '</span>';
        }
        $known = array_values(array_filter(array_map('strval', (array) ($context['known_effects'] ?? []))));
        $uncertain = array_values(array_filter(array_map('strval', (array) ($context['uncertain_effects'] ?? []))));
        $list = static function (array $items): string {
            return $items === [] ? '' : '<ul class="fixture-list">' . implode('', array_map(static fn (string $item): string => '<li>' . WebView::e($item) . '</li>', $items)) . '</ul>';
        };
        $body = '<p>' . WebView::e($context['summary'] ?? 'Review the facts before choosing.') . '</p>';
        if ($currentFacts !== []) { $body .= '<p class="decision-current-facts"><strong>Current situation</strong></p><div class="stat-grid compact">' . implode('', $currentFacts) . '</div>'; }
        if ($known !== []) { $body .= '<p><strong>Known effects</strong></p>' . $list($known); }
        if ($uncertain !== []) { $body .= '<p><strong>Possible later effects</strong></p>' . $list($uncertain); }

        return WebView::section('BEFORE YOU CHOOSE', 'Known facts and limits of the choice', $body, 'decision-choice-context');
    }

    private function matchday(string $saveId, string $matchId, array &$session): array
    {
        if ($matchId === '') {
            return $this->html('Match unavailable', $this->errorPage('This Match link is missing. Return to Career Home and choose an available Match.'), $saveId, 'home', 404, $session);
        }
        $database = $this->database($saveId); $snapshot = $this->snapshot($saveId, $database); $career = (new CareerPlayerRepository($database))->get($saveId);
        try {
            $match = (new MatchRepository($database))->get($matchId);
        } catch (\Throwable) {
            return $this->html('Match unavailable', $this->errorPage('That Match is no longer available in this Career. No simulation was rerun.'), $saveId, 'home', 404, $session);
        }
        $presentation = new CareerPresentationService($this->services);
        if ($match->status() === MatchStatus::Scheduled) {
            $next = $snapshot['summary']['next_scheduled_match'] ?? null;
            if (!is_array($next) || (string) ($next['match_id'] ?? '') !== $matchId) {
                return $this->html('Match unavailable', $this->errorPage('That Match is not the next controlled fixture. Return to Career Home for the current Matchday.'), $saveId, 'home', 409, $session);
            }
            $controlledClubId = (string) ($next['controlled_team_id'] ?? (((array) ($snapshot['summary']['current_club'] ?? []))['id'] ?? ''));
            $view = $presentation->preMatch($database, $match, $career->playerId()->value(), $controlledClubId, $snapshot['summary']);

            return $this->html('Pre-Match', $this->preMatchPage($saveId, $matchId, $view, $snapshot['summary'], $session), $saveId, 'home', 200, $session);
        }
        if ($match->status() !== MatchStatus::Completed) {
            return $this->html('Match unavailable', $this->errorPage('This Match is not available for presentation. Return to Career Home for the current Matchday.'), $saveId, 'home', 409, $session);
        }
        $view = $presentation->matchday($database, $match, $career->playerId()->value(), (string) (((array) ($snapshot['summary']['current_club'] ?? []))['id'] ?? ''));
        $performance = (array) ($view['performance'] ?? []); $result = (array) ($view['result'] ?? []);
        $cupResolution = is_array($view['cup_resolution'] ?? null) ? $view['cup_resolution'] : null;
        $europeResolution = is_array($view['europe_resolution'] ?? null) ? $view['europe_resolution'] : null;
        $internationalResolution = is_array($view['international_resolution'] ?? null) ? $view['international_resolution'] : null;
        $competitionResolution = $internationalResolution ?? $europeResolution ?? $cupResolution;
        $cupContext = '';
        if ($competitionResolution !== null) {
            $cupContext = '<p class="metric-note">' . WebView::e((string) ($competitionResolution['stage'] ?? 'Competition round'))
                . ' · Regulation ' . (int) ($competitionResolution['regulation_home_goals'] ?? ($result['home_goals'] ?? 0)) . '-' . (int) ($competitionResolution['regulation_away_goals'] ?? ($result['away_goals'] ?? 0));
            if (($competitionResolution['extra_time_home_goals'] ?? 0) !== 0 || ($competitionResolution['extra_time_away_goals'] ?? 0) !== 0) {
                $cupContext .= ' · AET ' . (int) ($competitionResolution['aet_home_goals'] ?? 0) . '-' . (int) ($competitionResolution['aet_away_goals'] ?? 0);
            }
            $cupContext .= ($competitionResolution['shootout_home_goals'] ?? null) === null
                ? ' · Winner decided by ' . str_replace('_', ' ', (string) ($competitionResolution['decided_by'] ?? 'regulation')) . '.'
                : ' · Penalty shootout: ' . (int) $competitionResolution['shootout_home_goals'] . '-' . (int) $competitionResolution['shootout_away_goals'];
            $cupContext .= '</p>';
        }
        $progression = $view['international_progression'] ?? $view['europe_progression'] ?? $view['cup_progression'] ?? null;
        if (is_string($progression)) {
            $cupContext .= '<p class="result-badge">' . WebView::e($progression) . '</p>';
        }
        if (is_array($view['rival_context'] ?? null)) {
            $cupContext .= '<p class="metric-note">Facing rival: ' . WebView::e((string) ($view['rival_context']['name'] ?? 'Opponent')) . '</p>';
        }
        $fixtureContext = is_array($view['fixture_context'] ?? null) ? $view['fixture_context'] : [];
        if (($fixtureContext['display_label'] ?? null) !== null) {
            $cupContext .= '<p class="result-badge">' . WebView::e((string) $fixtureContext['display_label']) . '</p>';
            if (($fixtureContext['relationship_name'] ?? null) !== null) {
                $cupContext .= '<p class="metric-note">' . WebView::e((string) $fixtureContext['relationship_name']) . '</p>';
            }
        }
        $stats = $this->matchStatsHtml($performance);
        $teamStats = $this->matchTeamStatsHtml((array) ($view['team_statistics'] ?? []), (string) ($view['home_club'] ?? 'Home'), (string) ($view['away_club'] ?? 'Away'));
        $teamStatsPanel = WebView::section('MATCH STATISTICS', 'Team picture', $teamStats);
        $teamLineups = $this->matchLineupsHtml((array) ($view['team_lineups'] ?? []), (string) ($view['home_club'] ?? 'Home'), (string) ($view['away_club'] ?? 'Away'));
        $teamLineupsPanel = $teamLineups === '' ? '' : WebView::section('MATCH SQUADS', 'Starting XI and substitutes', $teamLineups);
        $appeared = ($performance['appeared'] ?? false) === true;
        $participationState = $this->matchParticipationState($performance);
        $highlights = ''; foreach ((array) ($view['highlights'] ?? []) as $line) { $highlights .= '<li>' . WebView::e($line) . '</li>'; }
        $playerMoments = ''; foreach ($this->playerMomentLines((array) ($performance['player_highlight_facts'] ?? [])) as $line) { $playerMoments .= '<li>' . WebView::e($line) . '</li>'; }
        $explanation = (array) ($performance['rating_explanation'] ?? []); $factors = ''; foreach (array_merge(array_map(static fn (string $line): string => '+ ' . $line, (array) ($explanation['positive'] ?? [])), array_map(static fn (string $line): string => '− ' . $line, (array) ($explanation['negative'] ?? []))) as $line) { $factors .= '<li>' . WebView::e($line) . '</li>'; }
        $decision = is_array($performance['decisive_contribution'] ?? null) ? '<p class="result-badge">' . WebView::e((string) ($performance['decisive_contribution']['label'] ?? 'Decisive contribution')) . '</p>' : '';
        $potm = ($performance['player_of_match'] ?? false) === true ? '<p class="result-badge">Player of the Match</p>' : '';
        $landmarkLines = '';
        foreach ((array) ($view['landmark_callouts'] ?? []) as $landmark) {
            if (is_array($landmark)) { $landmarkLines .= '<li><strong>' . WebView::e($landmark['title'] ?? 'Career landmark') . '</strong> · ' . WebView::e($landmark['description'] ?? 'Recorded from this Match.') . '</li>'; }
        }
        $landmarkPanel = $landmarkLines === '' ? '' : WebView::section('CAREER LANDMARK', 'A canonical moment from this Match', '<ul class="fixture-list">' . $landmarkLines . '</ul>');
        $comeback = is_array($view['comeback'] ?? null) ? $view['comeback'] : null;
        $comebackPanel = $comeback === null ? '' : WebView::section('RETURN FROM INJURY', 'First actual Match back', '<p>' . WebView::e(implode(', ', array_map('strval', (array) ($comeback['performance'] ?? [])))) . '</p><p class="muted">' . WebView::e(($comeback['minutes'] ?? 0) . ' minutes · Rating ' . $this->rating($comeback['rating'] ?? null) . ' · canonical Match evidence only.') . '</p>');
        $participationDetails = WebView::e($performance['position_label'] ?? CareerLabels::position($performance['position'] ?? ''))
            . (($performance['on_pitch_role_label'] ?? null) === null ? '' : ' · ' . WebView::e($performance['on_pitch_role_label']))
            . (($performance['substitution_on_minute'] ?? null) === null ? '' : ' · Entered ' . (int) $performance['substitution_on_minute'] . "'")
            . (($performance['substitution_off_minute'] ?? null) === null ? '' : ' · Left ' . (int) $performance['substitution_off_minute'] . "'")
            . (($performance['substitution_reason_label'] ?? null) === null ? '' : ' · ' . WebView::e($performance['substitution_reason_label']))
            . (($performance['dismissal_minute'] ?? null) === null ? '' : ' · Dismissed ' . (int) $performance['dismissal_minute'] . "'");
        $participation = '<div class="match-status-card match-state-' . WebView::e($participationState) . '" data-match-state="' . WebView::e($participationState) . '" role="status"><span class="eyebrow">PLAYER STATUS</span><strong>' . WebView::e($performance['participation_label'] ?? 'Match status unavailable') . '</strong><p>' . WebView::e($this->matchParticipationMessage($participationState)) . '</p><p class="metric-note">' . $participationDetails . '</p></div>';
        $captainPanel = ($view['captain'] ?? false) === true ? '<p class="result-badge">Club captain</p>' : '';
        $ratingPanel = !$appeared ? '' : WebView::section('RATING EXPLANATION', (string) ($performance['performance_label'] ?? 'Performance'), '<p><strong>' . WebView::e($this->rating($performance['rating'] ?? null)) . '</strong> from canonical Match evidence.</p>' . ($factors === '' ? WebView::emptyState('No additional rating factors recorded.') : '<ul class="fixture-list">' . $factors . '</ul>'));
        $impact = (array) (($view['post_match']['career_impact'] ?? [])['items'] ?? []); $impactHtml = $impact === [] ? WebView::emptyState('No material Career change recorded.') : '<ul class="fixture-list">' . implode('', array_map(static fn (string $line): string => '<li>' . WebView::e($line) . '</li>', $impact)) . '</ul>';
        $contributionStats = $stats === '' ? '' : '<div class="stat-grid compact match-contribution-stats">' . $stats . '</div>';
        $momentsEmpty = $appeared ? 'No individual Match moments recorded.' : 'No Player contribution was recorded because you did not enter the Match.';
        $yourMatch = '<div class="match-player"><img class="portrait portrait-medium" src="' . WebView::e($this->portraitUrl($saveId, $career->playerId()->value(), 'matchday', 128)) . '" alt="Player portrait"><div>' . $captainPanel . $participation . ($appeared ? '<div class="stat-grid compact">' . WebView::stat('Minutes', $performance['minutes'] ?? 0) . WebView::stat('Rating', $this->rating($performance['rating'] ?? null)) . '</div>' : '') . '</div></div>' . $contributionStats . $decision . $potm;
        $postMatch = (array) ($view['post_match'] ?? []); $postMatch['performance'] = $performance;
        $resultLabel = strtoupper((string) ($view['perspective_result'] ?? 'result'));
        $replayPanel = WebView::section('MATCH REPLAY', 'Follow the match', $this->matchReplay($database, $match, $view, $result), 'match-replay-panel');
        $body = $this->careerIdentityFromSummary($snapshot['summary']) . '<div class="match-header match-result-' . WebView::e(strtolower($resultLabel)) . '" data-match-result="' . WebView::e($resultLabel) . '"><div class="eyebrow">FINAL RESULT · ' . WebView::e($view['competition'] ?? '') . '</div><p>' . WebView::e($view['date'] ?? '') . '</p><div class="scoreline" role="group" aria-label="Final score"><strong>' . WebView::e($view['home_club'] ?? '') . '</strong><span>' . WebView::e($result['home_goals'] ?? 0) . ' — ' . WebView::e($result['away_goals'] ?? 0) . '</span><strong>' . WebView::e($view['away_club'] ?? '') . '</strong></div><div class="result-badge" aria-label="Result: ' . WebView::e($resultLabel) . '">' . WebView::e($resultLabel) . '</div>' . $cupContext . '</div>' . $replayPanel . '<div class="match-grid"><div>' . WebView::section('YOUR MATCH', (string) ($performance['player_name'] ?? 'Player'), $yourMatch) . $landmarkPanel . $comebackPanel . $ratingPanel . WebView::section('YOUR MOMENTS', 'Player impact', $playerMoments === '' ? WebView::emptyState($momentsEmpty) : '<ul class="fixture-list">' . $playerMoments . '</ul>') . WebView::section('MATCH STORY', 'Match timeline', $highlights === '' ? WebView::emptyState('No highlights recorded.') : '<ul class="fixture-list">' . $highlights . '</ul>') . '</div><aside>' . $teamStatsPanel . $teamLineupsPanel . WebView::section('POST-MATCH', 'Updated context', $this->postMatch($postMatch)) . WebView::section('CAREER IMPACT', 'What changed', $impactHtml) . '</aside></div><div class="post-match-next"><p><strong>Next step:</strong> Continue from Career Home when you are ready.</p></div><div class="form-actions">' . WebView::link('home', ['save' => $saveId], 'Career Home', 'button button-primary') . WebView::link('training', ['save' => $saveId], 'Training') . '</div>';

        return $this->html('Matchday', $body, $saveId, 'home', 200, $session);
    }

    /** @param array<string, mixed> $view @param array<string, mixed> $result */
    private function matchReplay(DatabaseInterface $database, GameMatch $match, array $view, array $result): string
    {
        $timeline = array_values(array_filter((array) ($view['timeline'] ?? []), 'is_array'));
        $halfTimeScore = ['home' => 0, 'away' => 0];
        foreach ($timeline as $event) {
            if ((int) ($event['minute'] ?? 0) > 45) { continue; }
            if (is_array($event['score_after'] ?? null)) {
                $halfTimeScore = ['home' => (int) ($event['score_after']['home'] ?? 0), 'away' => (int) ($event['score_after']['away'] ?? 0)];
            }
        }
        $playerIds = [];
        foreach ($timeline as $event) {
            foreach ([$event['player_id'] ?? null, $event['assist_player_id'] ?? null] as $playerId) {
                if (is_string($playerId) && $playerId !== '') { $playerIds[] = $playerId; }
            }
            $data = is_array($event['data'] ?? null) ? $event['data'] : [];
            foreach (['incoming_player_id', 'outgoing_player_id'] as $key) {
                if (is_string($data[$key] ?? null) && $data[$key] !== '') { $playerIds[] = $data[$key]; }
            }
        }
        $playersById = [];
        foreach ((new PlayerRepository($database))->byIds(array_values(array_unique($playerIds))) as $player) {
            $playersById[$player->id()->value()] = $player->preferredName();
        }
        $clubsById = [
            $match->homeClubId()->value() => (string) ($view['home_club'] ?? 'Home'),
            $match->awayClubId()->value() => (string) ($view['away_club'] ?? 'Away'),
        ];
        $events = '';
        $endMinute = 90;
        $replayTimeline = $timeline;
        $replayTimeline[] = ['sequence' => PHP_INT_MAX - 1, 'minute' => 45, 'type' => 'half_time', 'club_id' => null, 'player_id' => null, 'assist_player_id' => null, 'data' => [], 'score_after' => $halfTimeScore];
        $replayTimeline[] = ['sequence' => PHP_INT_MAX, 'minute' => 90, 'type' => 'full_time', 'club_id' => null, 'player_id' => null, 'assist_player_id' => null, 'data' => [], 'score_after' => ['home' => (int) ($result['home_goals'] ?? 0), 'away' => (int) ($result['away_goals'] ?? 0)]];
        usort($replayTimeline, static fn (array $left, array $right): int => ((int) $left['minute'] <=> (int) $right['minute']) ?: ((int) $left['sequence'] <=> (int) $right['sequence']));
        $secondYellowDismissals = [];
        foreach ($timeline as $event) {
            if (($event['type'] ?? null) === 'yellow_card' && (int) (($event['data']['dismissal'] ?? 0)) === 1) {
                $secondYellowDismissals[(string) ($event['player_id'] ?? '') . '|' . (int) ($event['minute'] ?? 0)] = true;
            }
        }
        foreach ($replayTimeline as $event) {
            $minute = max(0, min(120, (int) ($event['minute'] ?? 0)));
            $endMinute = max($endMinute, $minute);
            $type = (string) ($event['type'] ?? '');
            $sequence = (int) ($event['sequence'] ?? 0);
            $data = is_array($event['data'] ?? null) ? $event['data'] : [];
            $playerId = is_string($event['player_id'] ?? null) ? $event['player_id'] : '';
            $assistId = is_string($event['assist_player_id'] ?? null) ? $event['assist_player_id'] : '';
            $playerName = $playersById[$playerId] ?? null;
            $clubName = $clubsById[(string) ($event['club_id'] ?? '')] ?? 'Match officials';
            $score = is_array($event['score_after'] ?? null) ? $event['score_after'] : [];
            $homeScore = max(0, (int) ($score['home'] ?? 0));
            $awayScore = max(0, (int) ($score['away'] ?? 0));
            $variation = (($sequence % 3) + $minute) % 3;
            $description = match ($type) {
                'goal' => (($data['set_piece'] ?? null) === 'penalty'
                    ? 'Penalty converted by ' . ($playerName ?? $clubName)
                    : match ($variation) {
                        0 => ($playerName ?? $clubName) . ' finds the finish for ' . $clubName,
                        1 => 'A goal for ' . $clubName . ' through ' . ($playerName ?? 'a teammate'),
                        default => ($playerName ?? $clubName) . ' turns the chance into a goal for ' . $clubName,
                    })
                    . ($assistId !== '' ? ' · assisted by ' . ($playersById[$assistId] ?? 'a teammate') : '') . ' · ' . $homeScore . '–' . $awayScore,
                'penalty_missed' => 'Penalty not converted by ' . ($playerName ?? $clubName) . ' for ' . $clubName,
                'yellow_card' => ((int) ($data['dismissal'] ?? 0) === 1 ? 'Second yellow card; ' : 'Yellow card for ') . ($playerName ?? $clubName) . ((int) ($data['dismissal'] ?? 0) === 1 ? ' is sent off.' : ' is cautioned.'),
                'red_card' => (isset($secondYellowDismissals[$playerId . '|' . $minute]) ? 'Sent off after a second yellow — ' : 'Straight red card — ') . ($playerName ?? $clubName) . ' (' . $clubName . ')',
                'substitution' => 'Substitution — ' . ($playersById[(string) ($data['incoming_player_id'] ?? $playerId)] ?? 'Player')
                    . ' on for ' . ($playersById[(string) ($data['outgoing_player_id'] ?? '')] ?? 'Player') . ' (' . $clubName . ')',
                'half_time' => 'Half-time — ' . $homeScore . '–' . $awayScore . '. Regroup before the second half.',
                'full_time' => 'Full time — ' . $homeScore . '–' . $awayScore . '.',
                default => CareerLabels::value($type, 'Match event') . ' — ' . ($playerName ?? $clubName),
            };
            $events .= '<li data-replay-event data-replay-type="' . WebView::e($type) . '" data-minute="' . $minute . '" data-home-score="' . $homeScore . '" data-away-score="' . $awayScore . '"><time>' . $minute . '′</time><span data-replay-copy>' . WebView::e($description) . '</span></li>';
        }
        $events = $events === '' ? '<li class="match-replay-empty">No event timeline was recorded for this Match.</li>' : $events;
        $homeScore = max(0, (int) ($result['home_goals'] ?? 0));
        $awayScore = max(0, (int) ($result['away_goals'] ?? 0));

        return '<div class="match-replay" data-match-replay data-end-minute="' . $endMinute . '" data-home-name="' . WebView::e($view['home_club'] ?? 'Home') . '" data-away-name="' . WebView::e($view['away_club'] ?? 'Away') . '">'
            . '<div class="match-replay-scoreboard" role="group" aria-label="Match replay scoreboard"><strong>' . WebView::e($view['home_club'] ?? 'Home') . '</strong><span><span data-replay-home-score>' . $homeScore . '</span> — <span data-replay-away-score>' . $awayScore . '</span></span><strong>' . WebView::e($view['away_club'] ?? 'Away') . '</strong></div>'
            . '<p class="match-replay-clock" data-replay-clock role="status" aria-live="polite">' . $endMinute . '′ · Full time</p>'
            . '<p class="match-replay-commentary" data-replay-commentary role="status" aria-live="polite">Final score: ' . $homeScore . '–' . $awayScore . '.</p>'
            . '<div class="match-replay-controls" data-replay-controls hidden><div class="match-replay-actions"><button class="button button-primary" type="button" data-replay-play aria-label="Play replay">Play replay</button><button class="button button-secondary" type="button" data-replay-pause aria-label="Pause replay" disabled>Pause</button><button class="button button-secondary" type="button" data-replay-half-time>Half-time</button><button class="button button-secondary" type="button" data-replay-full-time>Full time</button></div>'
            . '<fieldset class="match-replay-speeds"><legend>Replay speed</legend><div class="match-replay-actions" role="group" aria-label="Replay speed"><button class="button button-secondary" type="button" data-replay-speed="1" aria-pressed="true">1×</button><button class="button button-secondary" type="button" data-replay-speed="2" aria-pressed="false">2×</button><button class="button button-secondary" type="button" data-replay-speed="4" aria-pressed="false">4×</button><button class="button button-secondary" type="button" data-replay-speed="8" aria-pressed="false">8×</button></div></fieldset>'
            . '<label class="match-replay-scrubber">Match minute<input type="range" min="0" max="' . $endMinute . '" value="' . $endMinute . '" step="1" data-replay-scrubber aria-valuetext="' . $endMinute . ' minutes"></label></div>'
            . '<ol class="match-replay-events" aria-label="Match commentary">' . $events . '</ol><noscript><p class="muted">Interactive replay controls need JavaScript. The full-time score and recorded events remain available here.</p></noscript></div>';
    }

    /** @param array<string,mixed> $view @param array<string,mixed> $session */
    private function preMatchPage(string $saveId, string $matchId, array $view, array $summary, array &$session): string
    {
        $player = is_array($view['player'] ?? null) ? $view['player'] : [];
        $availability = is_array($player['availability'] ?? null) ? $player['availability'] : [];
        $selection = is_array($player['selection'] ?? null) ? $player['selection'] : [];
        $fixture = is_array($view['fixture_context'] ?? null) ? $view['fixture_context'] : [];
        $fixtureLabel = (string) ($view['competition_stage'] ?? $view['competition'] ?? 'Fixture');
        if (($fixture['display_label'] ?? null) !== null) {
            $fixtureLabel .= ' · ' . (string) $fixture['display_label'];
        }
        $contextLines = [];
        if (($fixture['relationship_name'] ?? null) !== null) {
            $contextLines[] = (string) $fixture['relationship_name'];
        }
        if (($fixture['former_club'] ?? null) !== null) {
            $contextLines[] = 'Facing a former Club';
        }
        if (($fixture['season_stakes'] ?? null) !== null) {
            $contextLines[] = 'Club Season stakes are part of this fixture';
        }
        $contextPanel = $contextLines === []
            ? WebView::emptyState('No additional rivalry or Season context recorded for this fixture.')
            : '<ul class="fixture-list">' . implode('', array_map(static fn (string $line): string => '<li>' . WebView::e($line) . '</li>', $contextLines)) . '</ul>';
        $homeAway = match ((string) ($view['home_away'] ?? 'neutral')) {
            'home' => 'Home fixture',
            'away' => 'Away fixture',
            default => 'International fixture',
        };
        $role = CareerLabels::value($player['role'] ?? null, 'Squad role not set');
        $position = CareerLabels::position($player['primary_position'] ?? null);
        $captaincy = ($player['captaincy'] ?? null) === null ? '' : '<p class="result-badge">' . WebView::e($player['captaincy']) . '</p>';
        $setPiece = ($player['set_piece'] ?? null) === null ? '' : '<p class="result-badge">' . WebView::e($player['set_piece']) . '</p>';
        $advance = WebView::form('advance_match', 'Advance to Match', ['save' => $saveId, 'match' => $matchId, 'token' => $this->issueToken($session, 'advance_match_' . $saveId . '_' . $matchId)], 'button button-primary button-large', 'data-busy');
        $roleOptions = '';
        foreach ((array) ($player['on_pitch_role_options'] ?? []) as $roleOption) {
            if (!is_array($roleOption) || !isset($roleOption['key'], $roleOption['label'])) { continue; }
            $selected = (string) $roleOption['key'] === (string) ($player['on_pitch_role_key'] ?? '') ? ' selected' : '';
            $roleOptions .= '<option value="' . WebView::e((string) $roleOption['key']) . '"' . $selected . '>' . WebView::e((string) $roleOption['label']) . '</option>';
        }
        $rolePreparation = $roleOptions === '' ? '' : WebView::section('MATCH ROLE', 'Choose your brief', '<p>' . WebView::e($player['on_pitch_role_description'] ?? 'Your preferred role guides your actions when selected.') . ' This preference affects action tendencies only; it does not promise selection or change success rates.</p><form method="post" action="' . WebView::e(WebView::url('action')) . '" class="form-panel" data-busy><input type="hidden" name="action" value="set_on_pitch_role"><input type="hidden" name="save" value="' . WebView::e($saveId) . '"><input type="hidden" name="match" value="' . WebView::e($matchId) . '"><input type="hidden" name="token" value="' . WebView::e($this->issueToken($session, 'set_on_pitch_role_' . $saveId)) . '"><label>Playing role<select name="role" required>' . $roleOptions . '</select></label><button class="button button-secondary" type="submit">Save match role</button></form>');
        $availabilityCode = (string) ($availability['code'] ?? 'unknown');
        $availabilityClass = in_array($availabilityCode, ['available', 'limited', 'injured', 'unavailable', 'suspended'], true) ? $availabilityCode : 'unknown';
        $playerStatus = '<div class="match-status-card match-state-' . WebView::e($availabilityClass) . '" data-match-state="' . WebView::e($availabilityClass) . '" role="status"><span class="eyebrow">PLAYER STATUS</span><strong>' . WebView::e($availability['label'] ?? 'Status unavailable') . '</strong><p>' . WebView::e($availability['explanation'] ?? 'Availability will be confirmed by the canonical Match path.') . '</p></div>';
        $playerBody = $playerStatus . '<div class="stat-grid compact">'
            . WebView::stat('Availability', $availability['label'] ?? 'Not available')
            . WebView::stat('Selection', $selection['label'] ?? 'Confirmed at kickoff')
            . WebView::stat('Squad role', $role)
            . WebView::stat('Recent form', $player['form_label'] ?? 'Not available')
            . WebView::stat('Position', $position)
            . WebView::stat('Match position', 'Confirmed at kickoff')
            . '</div><p>' . WebView::e($availability['explanation'] ?? '') . '</p><p class="muted">' . WebView::e($selection['explanation'] ?? '') . '</p>'
            . (($player['on_pitch_role'] ?? null) === null ? '' : '<p><strong>On-pitch role:</strong> ' . WebView::e($player['on_pitch_role']) . '</p>')
            . $captaincy . $setPiece;
        $readinessPanel = '<div class="split-list"><p><span>Readiness</span><strong>' . WebView::e(CareerLabels::value($player['readiness']['label'] ?? null, 'Ready')) . '</strong></p><p><span>Workload</span><strong>' . WebView::e(CareerLabels::value($player['readiness']['workload']['label'] ?? null, 'Normal')) . '</strong></p><p><span>Recent minutes</span><strong>' . (int) ($player['readiness']['workload']['recent_minutes'] ?? 0) . '</strong></p><p><span>Training priority</span><strong>' . WebView::e(CareerLabels::value($player['training_priority'] ?? null, 'Balanced')) . '</strong></p><p><span>Next training intensity</span><strong>' . WebView::e(CareerLabels::value($player['training_intensity'] ?? null, 'Normal')) . '</strong></p></div><p>' . WebView::link('training', ['save' => $saveId], 'Manage training and recovery', 'button button-secondary') . '</p>';
        $body = $this->careerIdentityFromSummary($summary)
            . '<div class="match-header" data-match-state="pre-match"><div class="eyebrow">PRE-MATCH · ' . WebView::e($view['competition'] ?? 'Competition') . '</div><h1>' . WebView::e($view['date'] ?? '') . '</h1><p class="metric-note">' . WebView::e($fixtureLabel) . ' · ' . WebView::e($homeAway) . '</p><div class="scoreline" role="group" aria-label="Fixture"><strong>' . WebView::e($view['home_club'] ?? '') . '</strong><span>vs</span><strong>' . WebView::e($view['away_club'] ?? '') . '</strong></div></div>'
            . '<div class="match-grid"><div>' . WebView::section('YOUR MATCH', (string) ($player['name'] ?? 'Player'), $playerBody) . WebView::section('FIXTURE CONTEXT', 'Why this Match matters', $contextPanel) . '</div><aside>'
            . $rolePreparation
            . WebView::section('NEXT STEP', 'The Match is ready', '<p>Kickoff will confirm Starting XI, bench or not selected. Your performance will be read from the completed Match.</p>' . $advance)
            . WebView::section('READINESS', 'Before kickoff', $readinessPanel)
            . '</aside></div><div class="form-actions">' . WebView::link('home', ['save' => $saveId], 'Back to Career Home') . '</div>';

        return $body;
    }

    /** @param array<string,mixed> $performance */
    private function matchStatsHtml(array $performance): string
    {
        if (($performance['appeared'] ?? false) !== true) {
            return '';
        }
        $position = (string) ($performance['position'] ?? '');
        $fields = match ($position) {
            'GK' => ['goals' => 'Goals', 'assists' => 'Assists', 'saves' => 'Saves', 'clean_sheets' => 'Clean sheet', 'passes' => 'Passing', 'cards' => 'Cards'],
            'CB', 'LB', 'RB' => ['goals' => 'Goals', 'assists' => 'Assists', 'tackles' => 'Tackles', 'interceptions' => 'Interceptions', 'blocks' => 'Blocks', 'passes' => 'Passing', 'clean_sheets' => 'Clean sheet', 'cards' => 'Cards'],
            'DM', 'CM', 'AM' => ['goals' => 'Goals', 'assists' => 'Assists', 'passes' => 'Passing', 'tackles' => 'Tackles', 'interceptions' => 'Interceptions', 'cards' => 'Cards'],
            default => ['goals' => 'Goals', 'assists' => 'Assists', 'shots' => 'Shots', 'shots_on_target' => 'Shots on target', 'passes' => 'Passing', 'cards' => 'Cards'],
        };
        $html = '';
        foreach ($fields as $key => $label) {
            if ($key === 'passes') {
                if ((int) ($performance['passes_attempted'] ?? 0) > 0) {
                    $html .= WebView::stat($label, (int) ($performance['passes_completed'] ?? 0) . '/' . (int) $performance['passes_attempted']);
                }
                continue;
            }
            if ($key === 'cards') {
                $yellow = (int) ($performance['yellow_cards'] ?? 0);
                $red = (int) ($performance['red_cards'] ?? 0);
                if ($yellow > 0 || $red > 0) {
                    $html .= WebView::stat($label, $yellow . 'Y/' . $red . 'R');
                }
                continue;
            }
            $value = (int) ($performance[$key] ?? 0);
            if ($value > 0) {
                $html .= WebView::stat($label, $value);
            }
        }

        return $html;
    }

    /** @param array<string,mixed> $statistics */
    private function matchTeamStatsHtml(array $statistics, string $homeName, string $awayName): string
    {
        if (($statistics['available'] ?? false) !== true) {
            return '';
        }
        $home = is_array($statistics['home'] ?? null) ? $statistics['home'] : [];
        $away = is_array($statistics['away'] ?? null) ? $statistics['away'] : [];
        $rows = [
            ['Possession (pass share)', 'possession', '%'],
            ['Shots', 'shots', ''],
            ['On target', 'shots_on_target', ''],
            ['Pass accuracy', 'pass_accuracy', '%'],
            ['Tackles', 'tackles', ''],
            ['Interceptions', 'interceptions', ''],
            ['Saves', 'saves', ''],
            ['Fouls', 'fouls_committed', ''],
        ];
        $html = '<div class="match-team-stats" role="table" aria-label="Team match statistics"><div class="match-team-stats-row match-team-stats-head" role="row"><span role="columnheader">Statistic</span><strong role="columnheader">' . WebView::e($homeName) . '</strong><strong role="columnheader">' . WebView::e($awayName) . '</strong></div>';
        foreach ($rows as [$label, $key, $suffix]) {
            $html .= '<div class="match-team-stats-row" role="row"><span role="rowheader">' . WebView::e($label) . '</span><span role="cell">' . (int) ($home[$key] ?? 0) . $suffix . '</span><span role="cell">' . (int) ($away[$key] ?? 0) . $suffix . '</span></div>';
        }
        $html .= '<p class="muted">Possession is estimated from recorded pass attempts.</p></div>';

        return $html;
    }

    /** @param array<string,mixed> $lineups */
    private function matchLineupsHtml(array $lineups, string $homeName, string $awayName): string
    {
        if (($lineups['available'] ?? false) !== true) { return ''; }
        $html = '<div class="match-lineups">';
        foreach ([['home', $homeName], ['away', $awayName]] as [$side, $clubName]) {
            $team = is_array($lineups[$side] ?? null) ? $lineups[$side] : [];
            $html .= '<section class="match-lineup-team"><h3>' . WebView::e($clubName) . '</h3>';
            foreach ([['starters', 'Starting XI'], ['substitutes', 'Substitutes']] as [$group, $label]) {
                $players = array_values(array_filter((array) ($team[$group] ?? []), 'is_array'));
                $html .= '<h4>' . $label . '</h4>';
                if ($players === []) {
                    $html .= '<p class="muted">No recorded selection.</p>';
                    continue;
                }
                $html .= '<ul class="match-lineup-list">';
                foreach ($players as $player) {
                    $status = (string) ($player['status'] ?? '');
                    $participation = $status === 'unused'
                        ? 'Unused'
                        : ($status === 'substitute' ? 'Played ' . (int) ($player['minutes'] ?? 0) . '′' : 'Started · ' . (int) ($player['minutes'] ?? 0) . '′');
                    $contributions = [];
                    if ((int) ($player['goals'] ?? 0) > 0) { $contributions[] = (int) $player['goals'] . 'G'; }
                    if ((int) ($player['assists'] ?? 0) > 0) { $contributions[] = (int) $player['assists'] . 'A'; }
                    $detail = CareerLabels::position((string) ($player['position'] ?? '')) . ' · ' . $participation;
                    if (($player['rating'] ?? null) !== null) { $detail .= ' · ' . number_format((float) $player['rating'], 1); }
                    if ($contributions !== []) { $detail .= ' · ' . implode(' ', $contributions); }
                    $html .= '<li><span><strong>' . WebView::e($player['name'] ?? 'Player') . '</strong>' . (($player['captain'] ?? false) === true ? ' <span class="lineup-captain">C</span>' : '') . '</span><small>' . WebView::e($detail) . '</small></li>';
                }
                $html .= '</ul>';
            }
            $html .= '</section>';
        }
        $html .= '</div>';

        return $html;
    }

    private function portrait(array $query, array $session): array
    {
        $size = (int) ($query['size'] ?? 256); $size = in_array($size, [32, 64, 128, 256, 512], true) ? $size : 256; $appearance = null; $context = [];
        if ((string) ($query['draft'] ?? '') === '1') {
            $raw = (string) ($query['spec'] ?? ''); $decoded = $raw === '' ? null : base64_decode($raw, true); $values = is_string($decoded) ? json_decode($decoded, true) : null; $values = is_array($values) ? $values : (((array) ($session[self::DRAFT] ?? []))['appearance'] ?? []); $appearance = PlayerAppearance::fromArray((array) $values); $context = ['label' => 'Avatar preview', 'background' => 'career'];
        } else {
            $saveId = $this->saveId($query['save'] ?? null); $playerId = (string) ($query['player'] ?? ''); if ($saveId === null || $playerId === '') { return $this->response('Portrait unavailable', 404, ['Content-Type' => 'text/plain']); }
            $database = $this->database($saveId); $worldService = $this->services->worldModule()->service(); $world = $worldService->load($database, $saveId); $player = (new PlayerRepository($database))->get($playerId); $club = null; $membership = $this->services->clubModule()->service()->squadRepository($database)->byPlayer($playerId, $world->currentSeasonId())[0] ?? null; if ($membership !== null) { $club = $this->services->clubModule()->service()->repository($database)->get($membership->clubId()); } $appearance = (new PlayerAppearanceService())->getOrGenerate($database, $player, $world->currentDate($worldService->calendar())); $context = PortraitContext::forPlayer($player, $world->currentDate($worldService->calendar()), $club, (string) ($query['context'] ?? 'career'), (string) ($query['expression'] ?? 'neutral'));
        }
        $renderer = new PortraitRenderer();
        if ((string) ($query['draft'] ?? '') === '1') {
            $svg = $renderer->renderSvg($appearance, $context, $size);
        } else {
            $path = $renderer->render($appearance, $context, $size);
            $svg = file_get_contents($path);
            if ($svg === false) { throw new RuntimeException('Portrait cache could not be read.'); }
        }

        return $this->response($svg, 200, ['Content-Type' => 'image/svg+xml; charset=UTF-8', 'Cache-Control' => 'private, max-age=31536000']);
    }

    /** @param list<mixed> $rows */
    private function careerSeasonStories(string $saveId, array $rows): string
    {
        $cards = '';
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $completed = ($row['season_status'] ?? '') === 'completed';
            $seasonId = (string) ($row['season_id'] ?? '');
            $performance = is_array($row['performance'] ?? null) ? $row['performance'] : [];
            $classification = CareerLabels::value($performance['classification'] ?? null, 'Not enough evidence');
            $club = (array) ($row['club'] ?? []);
            $competition = (array) ($row['competition'] ?? []);
            $role = CareerLabels::value($row['role'] ?? null, 'Role not recorded');
            $review = $seasonId === '' ? '' : WebView::link('season-review', ['save' => $saveId, 'season' => $seasonId], 'Review Season', 'text-link');
            $stats = '<div class="stat-grid compact career-season-stats">'
                . WebView::stat('Appearances', $row['appearances'] ?? 0)
                . WebView::stat('Starts', $row['starts'] ?? 0)
                . WebView::stat('Minutes', $row['minutes'] ?? 0)
                . WebView::stat('Goals', $row['goals'] ?? 0)
                . WebView::stat('Assists', $row['assists'] ?? 0)
                . WebView::stat('Rating', $this->rating($row['average_match_rating'] ?? null))
                . '</div>';
            $cards .= '<article class="career-season-card ' . ($completed ? 'career-season-completed' : 'career-season-current') . '" data-season-status="' . ($completed ? 'completed' : 'current') . '"><div class="career-season-card-head"><div><span class="eyebrow">' . ($completed ? 'COMPLETED SEASON' : 'CURRENT SEASON') . '</span><h3>' . WebView::e($row['season'] ?? 'Season') . '</h3><p>' . WebView::e($club['name'] ?? 'Free Agent') . ' · ' . WebView::e($competition['name'] ?? 'Competition') . '</p></div><span class="career-season-assessment">' . WebView::e($classification) . '</span></div><div class="career-season-meta"><span><small>Squad role</small><strong>' . WebView::e($role) . '</strong></span><span><small>Season assessment</small><strong>' . WebView::e($classification) . '</strong></span></div>' . $stats . ($performance['reason'] ?? null ? '<p class="metric-note">' . WebView::e($performance['reason']) . '</p>' : '') . '<div class="career-season-card-action">' . $review . '</div></article>';
        }

        return $cards === '' ? WebView::emptyState('No Season history yet.') : '<div class="career-season-list">' . $cards . '</div>';
    }

    /** @param list<mixed> $rows */
    private function careerRoleHistory(array $rows): string
    {
        $items = '';
        $previous = null;
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $role = (string) ($row['role'] ?? '');
            if ($role === '') {
                continue;
            }
            $changed = $previous !== null && $previous !== $role;
            $items .= '<li class="career-story-item' . ($changed ? ' career-story-item-change' : '') . '"><div><strong>' . WebView::e(CareerLabels::value($role)) . '</strong>' . ($changed ? ' <span class="story-change-label">ROLE CHANGED</span>' : '') . '</div><small>' . WebView::e($row['occurred_date'] ?? 'Recorded') . ' · ' . WebView::e($row['season_id'] ?? 'Career record') . '</small></li>';
            $previous = $role;
        }

        return $items === '' ? WebView::emptyState('No retained squad-role history yet.') : '<ol class="career-story-list career-role-list">' . $items . '</ol>';
    }

    /** @param list<mixed> $rows */
    private function careerDevelopmentHistory(array $rows): string
    {
        $entries = array_values(array_filter($rows, 'is_array'));
        if ($entries === []) {
            return WebView::emptyState('No retained development history yet.');
        }
        $visible = array_slice(array_reverse($entries), 0, 12);
        $items = '';
        foreach ($visible as $entry) {
            $changes = [];
            foreach ((array) ($entry['attribute_deltas'] ?? []) as $attribute => $delta) {
                $delta = (int) $delta;
                if ($delta !== 0) {
                    $changes[] = CareerLabels::value($attribute, (string) $attribute) . ' ' . ($delta > 0 ? '+' : '') . $delta;
                }
            }
            $before = $entry['before_ovr'] ?? null;
            $after = $entry['after_ovr'] ?? null;
            $ovr = $before === null || $after === null || (int) $before === (int) $after ? '' : '<span>OVR <strong>' . (int) $before . ' → ' . (int) $after . '</strong></span>';
            $items .= '<li class="career-story-item"><div class="career-development-line"><strong>' . WebView::e(CareerLabels::value($entry['source'] ?? null, 'Recorded development')) . '</strong><time>' . WebView::e($entry['date'] ?? $entry['occurred_date'] ?? 'Recorded') . '</time></div><div class="progression-change-values">' . ($ovr . ($changes === [] ? '<span>Recorded development</span>' : '<span>' . WebView::e(implode(' · ', $changes)) . '</span>')) . '</div></li>';
        }
        $note = count($entries) > count($visible) ? '<p class="metric-note">Showing the 12 most recent retained development records.</p>' : '';

        return '<ol class="career-story-list career-development-list">' . $items . '</ol>' . $note;
    }

    /** @param array<string, mixed> $legacy */
    private function careerHighlights(array $legacy): string
    {
        $items = '';
        foreach ((array) ($legacy['honours'] ?? []) as $row) {
            if (is_array($row)) { $items .= '<li><strong>Trophy</strong><span>' . WebView::e($row['label'] ?? 'Club honour') . '</span><small>' . WebView::e($row['season_id'] ?? 'Recorded Season') . '</small></li>'; }
        }
        foreach ((array) ($legacy['awards'] ?? []) as $row) {
            if (is_array($row)) { $items .= '<li><strong>Award</strong><span>' . WebView::e(CareerLabels::value($row['award_type'] ?? null, 'Individual award')) . '</span><small>' . WebView::e($row['season_id'] ?? 'Recorded Season') . '</small></li>'; }
        }
        foreach ((array) ($legacy['milestones'] ?? []) as $row) {
            if (is_array($row)) { $items .= '<li><strong>Milestone</strong><span>' . WebView::e($row['label'] ?? 'Career milestone') . '</span><small>' . WebView::e($row['occurred_date'] ?? $row['season_id'] ?? 'Recorded') . '</small></li>'; }
        }
        foreach ((array) ($legacy['records'] ?? []) as $row) {
            if (is_array($row)) { $items .= '<li><strong>Record</strong><span>' . WebView::e(CareerLabels::value($row['metric'] ?? null, 'Career record')) . ': ' . WebView::e($row['value'] ?? 0) . '</span><small>' . WebView::e($row['season_id'] ?? 'Career total') . '</small></li>'; }
        }

        return $items === '' ? WebView::emptyState('No awards, trophies or milestones recorded yet.') : '<ul class="career-highlight-list">' . $items . '</ul>';
    }

    private function seasonFacts(array $summary): string
    {
        $stats = (array) ($summary['season_stats'] ?? []);
        return '<div class="stat-grid">' . WebView::stat('Appearances', $stats['appearances'] ?? 0) . WebView::stat('Starts', $stats['starts'] ?? 0) . WebView::stat('Minutes', $stats['minutes'] ?? 0) . WebView::stat('Goals', $stats['goals'] ?? 0) . WebView::stat('Assists', $stats['assists'] ?? 0) . WebView::stat('Average rating', $this->rating($stats['average_match_rating'] ?? null)) . '</div><p class="metric-note">Recent form: ' . WebView::e($this->formLabel((array) ($summary['recent_form'] ?? []))) . ' · Outlook: ' . WebView::e(CareerLabels::value(((array) ($summary['career_outlook'] ?? []))['category'] ?? null, 'Not available')) . '</p>';
    }

    private function postMatch(array $post): string
    {
        $stats = (array) ($post['season_stats'] ?? []);
        $form = (array) ($post['recent_form'] ?? []);
        $performance = (array) ($post['performance'] ?? []);
        $readiness = (array) ($post['readiness'] ?? []);
        $workload = is_array($readiness['workload'] ?? null) ? $readiness['workload'] : [];
        $manager = (array) ($post['manager_context'] ?? []);
        $impact = (array) (($post['career_impact'] ?? [])['items'] ?? []);
        $impactText = $impact === [] ? 'No material change recorded' : implode(' · ', array_slice(array_map('strval', $impact), 0, 2));
        $participation = (string) ($performance['participation_label'] ?? 'Not available');
        if (($performance['substitution_on_minute'] ?? null) !== null) { $participation .= ' · Entered ' . (int) $performance['substitution_on_minute'] . "'"; }
        if (($performance['substitution_off_minute'] ?? null) !== null) { $participation .= ' · Left ' . (int) $performance['substitution_off_minute'] . "'"; }
        if (($performance['substitution_reason_label'] ?? null) !== null) { $participation .= ' · ' . (string) $performance['substitution_reason_label']; }
        $position = ($performance['position_label'] ?? null) ?? CareerLabels::position($performance['position'] ?? null);
        $rows = '<p><span>Participation</span><strong>' . WebView::e($participation) . '</strong></p>'
            . '<p><span>Selection context</span><strong>' . WebView::e($manager['selection_context'] ?? 'Role and availability apply') . '</strong></p>';
        if (($performance['appeared'] ?? false) === true) {
            $rows = '<p><span>Match performance</span><strong>' . WebView::e($performance['performance_label'] ?? 'Recorded performance') . '</strong></p>'
                . $rows
                . '<p><span>Position</span><strong>' . WebView::e($position ?? 'Not deployed') . '</strong></p>'
                . '<p><span>Recent form</span><strong>' . WebView::e($this->formLabel($form)) . '</strong></p>'
                . '<p><span>Readiness after Match</span><strong>' . WebView::e(CareerLabels::value($readiness['label'] ?? null, 'Ready')) . '</strong></p>'
                . '<p><span>Workload</span><strong>' . WebView::e(CareerLabels::value($workload['label'] ?? null, 'Normal')) . '</strong></p>'
                . '<p><span>Recent minutes</span><strong>' . (int) ($workload['recent_minutes'] ?? 0) . '</strong></p>'
                . '<p><span>Season average</span><strong>' . WebView::e($this->rating($stats['average_match_rating'] ?? null)) . '</strong></p>';
        }
        return '<div class="split-list">' . $rows . '<p><span>League position</span><strong>' . WebView::e($post['club_position'] ?? 'Not available') . '</strong></p><p><span>Career impact</span><strong>' . WebView::e($impactText) . '</strong></p></div>';
    }

    private function matchParticipationState(array $performance): string
    {
        $state = (string) ($performance['participation_state'] ?? 'not_selected');

        return in_array($state, ['starter', 'substitute', 'unused_substitute', 'not_selected', 'unavailable', 'suspended'], true) ? $state : 'not_selected';
    }

    private function matchParticipationMessage(string $state): string
    {
        return match ($state) {
            'starter' => 'You started this Match and your performance is included below.',
            'substitute' => 'You entered from the bench; the contribution below covers your minutes on the pitch.',
            'unused_substitute' => 'You were named on the bench but did not enter, so no Player rating or stat line is recorded.',
            'unavailable' => 'You were unavailable for this fixture, so no Player performance was recorded.',
            'suspended' => 'You were suspended for this fixture, so no Player performance was recorded.',
            default => 'You were not selected for this fixture, so no Player performance was recorded.',
        };
    }

    /** @param list<array<string, mixed>> $facts @return list<string> */
    private function playerMomentLines(array $facts): array
    {
        $lines = [];
        foreach ($facts as $fact) {
            $kind = (string) ($fact['kind'] ?? '');
            $lines[] = match ($kind) {
                'goal' => 'Scored at ' . (int) ($fact['minute'] ?? 0) . "'" . (($fact['action_foot'] ?? null) !== null ? ' (' . ucfirst((string) $fact['action_foot']) . '-footed finish)' : ''),
                'penalty_goal' => 'Scored a penalty at ' . (int) ($fact['minute'] ?? 0) . "'",
                'penalty_missed' => 'Missed a penalty at ' . (int) ($fact['minute'] ?? 0) . "'",
                'assist' => 'Provided an assist at ' . (int) ($fact['minute'] ?? 0) . "'" . (($fact['action_foot'] ?? null) !== null ? ' (' . ucfirst((string) $fact['action_foot']) . '-footed delivery)' : ''),
                'yellow_card' => 'Booked at ' . (int) ($fact['minute'] ?? 0) . "'",
                'red_card' => 'Sent off at ' . (int) ($fact['minute'] ?? 0) . "'",
                'substitution' => (($fact['direction'] ?? '') === 'in' ? 'Entered the Match at ' : 'Left the Match at ') . (int) ($fact['minute'] ?? 0) . "'",
                'saves' => 'Made ' . (int) ($fact['count'] ?? 0) . ' saves',
                'shots_on_target' => 'Recorded ' . (int) ($fact['count'] ?? 0) . ' shot' . ((int) ($fact['count'] ?? 0) === 1 ? '' : 's') . ' on target',
                'defending' => 'Made ' . (int) ($fact['tackles'] ?? 0) . ' tackles, ' . (int) ($fact['interceptions'] ?? 0) . ' interceptions and ' . (int) ($fact['blocks'] ?? 0) . ' blocks',
                'passing' => 'Completed ' . (int) ($fact['completed'] ?? 0) . '/' . (int) ($fact['attempted'] ?? 0) . ' passes',
                'clean_sheet' => 'Helped keep a clean sheet',
                default => null,
            };
        }

        return array_values(array_filter($lines, static fn (?string $line): bool => $line !== null));
    }

    private function contextActions(string $saveId, array $summary, array &$session): string
    {
        $html = '<div class="context-actions">';
        $transfer = (array) ($summary['transfer_request'] ?? []);
        $status = (string) ($transfer['status'] ?? '');
        foreach ((array) ($summary['available_actions'] ?? []) as $action) {
            if (!is_array($action)) { continue; }
            $type = $action['type'] ?? '';
            if ($type === 'request_transfer' && $status !== 'requested') {
                $html .= '<p class="muted">A request is based on your current role and playing-time evidence; it creates a transfer opportunity only if canonical Club interest follows.</p>' . $this->careerTransferRequestForm($saveId, false, $session);
            }
            if ($type === 'withdraw_transfer_request' && $status === 'requested') {
                $html .= '<p class="muted">Your request is active; it does not guarantee an offer.</p>' . $this->careerTransferRequestForm($saveId, true, $session);
            }
        }
        return $html . '</div>';
    }

    /** @param array<string, mixed> $session */
    private function careerTransferRequestForm(string $saveId, bool $withdraw, array &$session): string
    {
        $action = $withdraw ? 'withdraw_transfer' : 'request_transfer';
        $tokenKey = ($withdraw ? 'withdraw_transfer_' : 'request_transfer_') . $saveId;
        $label = $withdraw ? 'Withdraw transfer request' : 'Request transfer';
        $confirm = $withdraw
            ? "return confirm('Withdraw your active transfer request?')"
            : "return confirm('Requesting a transfer creates a request, not a guaranteed offer. Continue?')";
        $hidden = ['save' => $saveId, 'token' => $this->issueToken($session, $tokenKey)];
        if (!$withdraw) { $hidden['confirm'] = '1'; }

        return WebView::form($action, $label, $hidden, 'button button-secondary', 'onsubmit="' . $confirm . '" data-busy');
    }

    /** @param array<string,mixed> $summary */
    private function latestCompletedSeasonId(array $summary): ?string
    {
        $latest = null;
        foreach ((array) ($summary['season_history'] ?? []) as $row) {
            if (!is_array($row) || ($row['season_status'] ?? null) !== 'completed') { continue; }
            $latest = (string) ($row['season_id'] ?? '');
        }

        return $latest === '' ? null : $latest;
    }

    /** @param array<string, mixed> $summary @param array<string, mixed> $session @param array<string, mixed>|null $next */
    private function primaryCareerAction(string $saveId, array $summary, array &$session, ?array $next, ?array $homeContext = null): string
    {
        $planned = is_array($homeContext['next_up']['action'] ?? null) ? $homeContext['next_up']['action'] : null;
        if ($planned !== null) {
            $kind = (string) ($planned['kind'] ?? 'continue');
            if ($kind === 'legacy') {
                return WebView::link('legacy', ['save' => $saveId], (string) ($planned['label'] ?? 'Open Career Legacy'), 'button button-primary button-large');
            }
            if (in_array($kind, ['decision', 'event'], true)) {
                return WebView::link($kind, ['save' => $saveId], (string) ($planned['label'] ?? 'Resolve Career decision'), 'button button-primary button-large');
            }
            if ($kind === 'training') {
                return WebView::link('training', ['save' => $saveId], (string) ($planned['label'] ?? 'Open Training'), 'button button-primary button-large');
            }
            if ($kind === 'market') {
                return WebView::link('market', ['save' => $saveId], (string) ($planned['label'] ?? 'Review the transfer market'), 'button button-primary button-large');
            }
            return WebView::form('continue', (string) ($planned['label'] ?? 'Continue Career'), ['save' => $saveId, 'token' => $this->issueToken($session, 'continue_' . $saveId)], 'button button-primary button-large', 'data-busy');
        }
        if (($summary['career_state'] ?? 'active') === 'retired') {
            return WebView::link('legacy', ['save' => $saveId], 'Career Complete — Open Legacy', 'button button-primary button-large');
        }
        if (($summary['pending_decisions'] ?? []) !== []) {
            return WebView::link('decision', ['save' => $saveId], 'Resolve career decision', 'button button-primary button-large');
        }
        if (($summary['pending_career_event'] ?? null) !== null) {
            return WebView::link('event', ['save' => $saveId], 'Resolve career event', 'button button-primary button-large');
        }
        $label = $next === null ? 'Continue Career' : 'Continue to next fixture';

        return WebView::form('continue', $label, ['save' => $saveId, 'token' => $this->issueToken($session, 'continue_' . $saveId)], 'button button-primary button-large', 'data-busy');
    }

    /** @param array<string, mixed> $homeContext */
    private function careerHomeQuickLinks(string $saveId, array $homeContext): string
    {
        $links = '';
        $playerId = (string) (($homeContext['header']['player_id'] ?? '') ?: '');
        foreach ((array) ($homeContext['quick_links'] ?? []) as $link) {
            if (!is_array($link)) { continue; }
            $page = (string) ($link['page'] ?? '');
            if ($page === '') { continue; }
            $parameters = ['save' => $saveId];
            if ($page === 'profile') {
                $playerId = (string) ($link['player'] ?? $playerId);
                if ($playerId === '') { continue; }
                $parameters['player'] = $playerId;
            }
            $links .= WebView::link($page, $parameters, (string) ($link['label'] ?? 'Open'));
        }

        return $links;
    }

    /** @param list<array<string, mixed>> $items */
    private function careerHomeAttention(string $saveId, array $items): string
    {
        if ($items === []) {
            return WebView::section('NEEDS ATTENTION', 'Nothing urgent', WebView::emptyState('No unresolved Career decision needs your attention right now.'));
        }
        $rows = '';
        foreach (array_slice($items, 0, 4) as $item) {
            if (!is_array($item)) { continue; }
            $action = '';
            $destination = $item['destination'] ?? null;
            if (is_string($destination) && in_array($destination, ['decision', 'event', 'training', 'market'], true)) {
                $action = WebView::link($destination, ['save' => $saveId], 'Open');
            }
            $rows .= '<article class="attention-item"><div><strong>' . WebView::e($item['label'] ?? 'Career update') . '</strong><p>' . WebView::e($item['why'] ?? '') . '</p></div>' . $action . '</article>';
        }

        return WebView::section('NEEDS ATTENTION', 'Decisions and important status', '<div class="attention-list">' . $rows . '</div>', 'career-home-attention');
    }

    /** @param list<array<string, mixed>> $items */
    private function careerHomeStory(string $saveId, array $items): string
    {
        if ($items === []) {
            return WebView::section('RECENT STORY', 'What changed recently', WebView::emptyState('No recent Career events are recorded yet.'));
        }
        $rows = '';
        foreach (array_slice($items, 0, 5) as $item) {
            if (!is_array($item)) { continue; }
            $rows .= '<li><time>' . WebView::e($item['date'] ?? 'Recorded') . '</time><span>' . WebView::e($item['headline'] ?? 'Career event') . '</span></li>';
        }

        return WebView::section('RECENT STORY', 'What changed recently', '<ul class="timeline career-home-story">' . $rows . '</ul>' . WebView::link('career', ['save' => $saveId], 'Open Career History', 'button button-secondary'), 'career-home-story-panel');
    }

    /** @param array<string, mixed>|null $recent */
    private function careerHomeRecentResult(string $saveId, ?array $recent): string
    {
        if ($recent === null) {
            return '';
        }
        $contributions = [];
        if (($recent['appeared'] ?? false) === true) {
            $contributions[] = (string) ($recent['participation'] ?? 'Played');
            $contributions[] = (int) ($recent['minutes'] ?? 0) . ' minutes';
            if (($recent['rating'] ?? null) !== null) {
                $contributions[] = 'Rating ' . $this->rating($recent['rating']);
            }
            if ((int) ($recent['goals'] ?? 0) > 0) {
                $contributions[] = (int) $recent['goals'] . ' goal' . ((int) $recent['goals'] === 1 ? '' : 's');
            }
            if ((int) ($recent['assists'] ?? 0) > 0) {
                $contributions[] = (int) $recent['assists'] . ' assist' . ((int) $recent['assists'] === 1 ? '' : 's');
            }
        } else {
            $contributions[] = (string) ($recent['participation'] ?? 'No participation recorded');
            $contributions[] = 'No Player stat line recorded';
        }
        $score = (string) ($recent['home_goals'] ?? 0) . ' — ' . (string) ($recent['away_goals'] ?? 0);
        $review = WebView::link('matchday', ['save' => $saveId, 'match' => $recent['match_id'] ?? ''], 'Review Match', 'button button-secondary');
        $body = '<article class="recent-result-card" data-match-result="' . WebView::e($recent['result'] ?? 'RESULT') . '"><div class="recent-result-top"><div><span class="eyebrow">' . WebView::e(($recent['competition'] ?? 'Competition') . ' · ' . ($recent['date'] ?? '')) . '</span><strong class="recent-result-score">' . WebView::e($recent['home_club'] ?? 'Home') . ' <span>' . WebView::e($score) . '</span> ' . WebView::e($recent['away_club'] ?? 'Away') . '</strong></div><span class="result-badge">' . WebView::e($recent['result'] ?? 'RESULT') . '</span></div><p class="metric-note">' . WebView::e(implode(' · ', $contributions)) . '</p><div class="form-actions">' . $review . '</div></article>';

        return WebView::section('RECENT RESULT', 'What just happened', $body, 'career-home-recent');
    }

    /** @param array<string, mixed> $hub @param array<string, mixed> $session */
    private function careerDecisionHubSection(string $saveId, array $hub, array &$session, bool $includeActions = false): string
    {
        $requiredRows = '';
        foreach (array_slice((array) ($hub['action_required'] ?? []), 0, 4) as $item) {
            if (!is_array($item)) { continue; }
            $details = [];
            if (($item['destination'] ?? null) !== null) { $details[] = (string) $item['destination']; }
            if ((int) ($item['options_count'] ?? 0) > 0) { $details[] = (int) $item['options_count'] . ' option' . ((int) $item['options_count'] === 1 ? '' : 's'); }
            if (($item['expiry_date'] ?? null) !== null) { $details[] = 'through ' . (string) $item['expiry_date']; }
            $requiredRows .= '<article class="decision-hub-item decision-hub-required"><div><strong>' . WebView::e($item['label'] ?? 'Career decision') . '</strong><p>' . WebView::e(implode(' · ', $details) ?: 'A response is waiting.') . '</p></div>' . WebView::link('decision', ['save' => $saveId], 'Review decision', 'button button-primary') . '</article>';
        }
        if ($requiredRows === '') {
            $requiredRows = WebView::emptyState('No contract, transfer or loan decision needs a response right now.');
        }

        $request = is_array($hub['transfer_request'] ?? null) ? $hub['transfer_request'] : [];
        $requestLabel = ($request['active'] ?? false) === true
            ? ($includeActions ? 'Transfer request active' : 'Movement request active')
            : (($request['can_request'] ?? false) ? 'Movement request available' : 'No current movement request');
        $requestExplanation = (string) ($request['explanation'] ?? '');
        if (!$includeActions && ($request['active'] ?? false) !== true && ($request['can_request'] ?? false) === true) {
            $requestExplanation = 'A movement request is available from your current Career state.';
        }
        if (!$includeActions && ($request['active'] ?? false) === true) {
            $requestExplanation = 'Your current movement request is active, but it does not guarantee an offer.';
        }
        $activeRows = '<div class="decision-hub-status"><strong>' . WebView::e($requestLabel) . '</strong><p>' . WebView::e($requestExplanation) . '</p></div>';
        if ($includeActions && ($request['can_withdraw'] ?? false) === true) {
            $activeRows .= $this->careerTransferRequestForm($saveId, true, $session);
        } elseif ($includeActions && ($request['can_request'] ?? false) === true) {
            $activeRows .= $this->careerTransferRequestForm($saveId, false, $session);
        }
        $loan = is_array($hub['loan'] ?? null) ? $hub['loan'] : [];
        if (($loan['active'] ?? false) === true) {
            $activeRows .= '<div class="decision-hub-status"><strong>On loan · ' . WebView::e($loan['loan_club'] ?? 'Loan Club') . '</strong><p>Parent Club: ' . WebView::e($loan['parent_club'] ?? 'Parent Club') . (($loan['return_date'] ?? null) === null ? '' : ' · Return: ' . WebView::e($loan['return_date'])) . '</p></div>';
        }

        $contract = is_array($hub['contract'] ?? null) ? $hub['contract'] : [];
        $contractFacts = '<div class="stat-grid compact">'
            . WebView::stat('Contract', $contract['label'] ?? 'Not available')
            . WebView::stat('Club', $contract['club'] ?? 'Free Agent')
            . WebView::stat('Role', CareerLabels::value($contract['role'] ?? null, 'Not assigned'))
            . '</div><p class="muted">' . WebView::e($contract['explanation'] ?? 'Current Contract details are not available.') . '</p>';
        if (($contract['end_date'] ?? null) !== null) {
            $contractFacts .= '<p><strong>Expiry:</strong> ' . WebView::e($contract['end_date']) . (($contract['remaining_days'] ?? null) === null ? '' : ' · ' . (int) $contract['remaining_days'] . ' days remaining') . '</p>';
        }

        $recentRows = '';
        foreach (array_slice((array) ($hub['recent_outcomes'] ?? []), 0, 3) as $item) {
            if (!is_array($item)) { continue; }
            $recentRows .= '<li><strong>' . WebView::e($item['label'] ?? 'Career update') . '</strong> · ' . WebView::e($item['headline'] ?? 'Recorded outcome') . ' <small>' . WebView::e($item['date'] ?? 'Recorded') . '</small></li>';
        }
        $recentBody = $recentRows === '' ? WebView::emptyState('No recent contract or movement outcome is recorded.') : '<ul class="decision-hub-list">' . $recentRows . '</ul>';

        $outlook = is_array($hub['outlook'] ?? null) ? $hub['outlook'] : [];
        $evidence = '';
        foreach (array_slice((array) ($outlook['evidence'] ?? []), 0, 3) as $fact) {
            if (is_array($fact)) { $evidence .= '<span class="tag">' . WebView::e($fact['label'] ?? 'Evidence') . ': ' . WebView::e($fact['value'] ?? '') . '</span>'; }
        }
        $outlookBody = '<p><strong>' . WebView::e($outlook['label'] ?? 'Not available') . '</strong></p><p>' . WebView::e($outlook['explanation'] ?? '') . '</p>' . ($evidence === '' ? '' : '<div class="tag-row">' . $evidence . '</div>');

        $body = '<div class="decision-hub-grid">'
            . '<div class="decision-hub-block"><div class="eyebrow">ACTION REQUIRED</div>' . $requiredRows . '</div>'
            . '<div class="decision-hub-block"><div class="eyebrow">ACTIVE SITUATION</div>' . $activeRows . '</div>'
            . '<div class="decision-hub-block"><div class="eyebrow">CURRENT STATUS</div>' . $contractFacts . '</div>'
            . '<div class="decision-hub-block"><div class="eyebrow">RECENT OUTCOMES</div>' . $recentBody . '</div>'
            . '<div class="decision-hub-block decision-hub-outlook"><div class="eyebrow">CAREER OUTLOOK</div>' . $outlookBody . '</div>'
            . '</div>';

        return WebView::section('CAREER DECISION HUB', 'Contracts, movement and outlook', $body, 'career-decision-hub');
    }

    /** The shell only formats facts already projected by CareerPresentationService. */
    private function careerIdentityFromSummary(array $summary): string
    {
        $player = is_array($summary['player'] ?? null) ? $summary['player'] : [];
        $club = is_array($summary['current_club'] ?? null) ? $summary['current_club'] : [];

        return WebView::careerIdentity([
            'name' => $player['preferred_name'] ?? 'Player',
            'club' => $club['name'] ?? 'Free Agent',
            'position' => CareerLabels::position($player['primary_position'] ?? null),
            'age' => $summary['age'] ?? null,
            'ovr' => $summary['current_ovr'] ?? ($player['overall_rating'] ?? null),
            'role' => CareerLabels::value($summary['current_role'] ?? $summary['squad_role'] ?? null, 'Not assigned'),
            'status' => CareerLabels::value($summary['career_state'] ?? 'active'),
        ]);
    }

    private function latestControlledMatch(DatabaseInterface $database, array $summary, SimulationDate $date): ?GameMatch
    {
        $clubId = (string) (((array) ($summary['current_club'] ?? []))['id'] ?? ''); $seasonId = (string) ($summary['current_season_id'] ?? ''); if ($clubId === '' || $seasonId === '') { return null; }
        $matches = array_values(array_filter((new MatchRepository($database))->byClub($clubId, new \Goal\Legacy\Modules\World\Domain\SeasonId($seasonId)), static fn (GameMatch $match): bool => $match->status() === MatchStatus::Completed && !$match->scheduledDate()->isAfter($date)));
        usort($matches, static fn (GameMatch $left, GameMatch $right): int => strcmp($right->scheduledDate()->toIsoString() . $right->id()->value(), $left->scheduledDate()->toIsoString() . $left->id()->value()));
        return $matches[0] ?? null;
    }

    private function careerRequest(array $draft, string $position, string $archetype, int $seed, ?string $preferredFoot = null): CareerStartRequest
    {
        return new CareerStartRequest((string) $draft['save'], (string) $draft['name'], (string) $draft['nation'], (int) $draft['height'], (int) $draft['weight'], $position, $archetype, $seed, $preferredFoot ?? (($draft['preferred_foot'] ?? null) !== null ? (string) $draft['preferred_foot'] : null));
    }

    private function ensureDraftAppearance(array &$session): void
    {
        $draft = (array) ($session[self::DRAFT] ?? []); if (isset($draft['appearance']) && is_array($draft['appearance'])) { return; }
        $catalog = new AvatarCatalog(); $draft['appearance'] = (array) (($catalog->presets()[0] ?? [])['appearance'] ?? []); $session[self::DRAFT] = $draft;
    }

    private function validatedAppearance(array $post, AvatarCatalog $catalog): PlayerAppearance
    {
        $map = ['skin_tone' => ['palette', 'skin'], 'face' => ['asset', 'face'], 'jaw' => ['asset', 'jaw'], 'ears' => ['asset', 'ears'], 'eyes' => ['asset', 'eyes'], 'eye_color' => ['palette', 'eye'], 'brows' => ['asset', 'brows'], 'nose' => ['asset', 'nose'], 'mouth' => ['asset', 'mouth'], 'hair' => ['asset', 'hair'], 'hair_color' => ['palette', 'hair'], 'facial_hair' => ['asset', 'facial_hair'], 'facial_hair_color' => ['palette', 'hair'], 'skin_detail' => ['asset', 'skin_detail'], 'scar' => ['asset', 'scar'], 'accessory' => ['asset', 'accessory']]; $values = [];
        foreach ($map as $field => [$kind, $category]) { $value = trim((string) ($post[$field] ?? '')); $valid = $kind === 'palette' ? array_filter($catalog->palettes($category), static fn (array $row): bool => ($row['id'] ?? '') === $value) !== [] : ($catalog->asset($value)['category'] ?? null) === $category; if (!$valid) { throw new RuntimeException('Choose a valid Avatar option for ' . str_replace('_', ' ', $field) . '.'); } $values[$field] = $value; }
        return PlayerAppearance::fromArray($values);
    }

    private function randomAppearance(AvatarCatalog $catalog): array
    {
        $values = []; foreach (['skin_tone' => ['palette', 'skin'], 'face' => ['asset', 'face'], 'jaw' => ['asset', 'jaw'], 'ears' => ['asset', 'ears'], 'eyes' => ['asset', 'eyes'], 'eye_color' => ['palette', 'eye'], 'brows' => ['asset', 'brows'], 'nose' => ['asset', 'nose'], 'mouth' => ['asset', 'mouth'], 'hair' => ['asset', 'hair'], 'hair_color' => ['palette', 'hair'], 'facial_hair' => ['asset', 'facial_hair'], 'facial_hair_color' => ['palette', 'hair'], 'skin_detail' => ['asset', 'skin_detail'], 'scar' => ['asset', 'scar'], 'accessory' => ['asset', 'accessory']] as $field => [$kind, $category]) { $values[$field] = $this->randomAppearanceField($catalog, $field, $kind, $category); } return $values;
    }

    private function randomAppearanceField(AvatarCatalog $catalog, string $field, ?string $kind = null, ?string $category = null): string
    {
        $map = ['skin_tone' => ['palette', 'skin'], 'face' => ['asset', 'face'], 'jaw' => ['asset', 'jaw'], 'ears' => ['asset', 'ears'], 'eyes' => ['asset', 'eyes'], 'eye_color' => ['palette', 'eye'], 'brows' => ['asset', 'brows'], 'nose' => ['asset', 'nose'], 'mouth' => ['asset', 'mouth'], 'hair' => ['asset', 'hair'], 'hair_color' => ['palette', 'hair'], 'facial_hair' => ['asset', 'facial_hair'], 'facial_hair_color' => ['palette', 'hair'], 'skin_detail' => ['asset', 'skin_detail'], 'scar' => ['asset', 'scar'], 'accessory' => ['asset', 'accessory']]; [$kind, $category] = $map[$field] ?? [$kind ?? 'asset', $category ?? $field]; $items = $kind === 'palette' ? $catalog->palettes($category) : array_values(array_filter($catalog->assets($category), static fn (array $item): bool => (bool) ($item['creator_enabled'] ?? false))); if ($items === []) { throw new RuntimeException('No Avatar options are available for ' . $field . '.'); } return (string) $items[array_rand($items)]['id'];
    }

    private function draft(array $session): array
    {
        $draft = $session[self::DRAFT] ?? null; if (!is_array($draft)) { throw new RuntimeException('Start a new career first.'); } return $draft;
    }

    private function saveStore(): SaveStore { return $this->saveStore ?? $this->services->saveStore(); }
    private function database(string $saveId): DatabaseInterface { return $this->saveStore()->openDatabase($saveId, $this->sqlProfiler); }
    private function requiredSave(array $values): string { $save = $this->saveId($values['save'] ?? null); if ($save === null) { throw new RuntimeException('A valid career is required.'); } return $save; }
    private function saveId(mixed $value): ?string { $save = trim((string) ($value ?? '')); return preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,63}$/', $save) === 1 ? $save : null; }
    /** @param array<string,mixed> $session */
    private function canAccessSave(SaveMetadata $metadata, array $session): bool
    {
        $access = WebAccessContext::fromSession($session);

        return $access->isDeveloper() || $metadata->ownerId() === null || $metadata->ownerId() === $access->accountId();
    }
    private function friendlyError(\Throwable $exception): string
    {
        if ($exception instanceof SaveDeletionException) {
            return 'Career deletion did not complete cleanly. Check the Careers list before trying again.';
        }
        if ($exception instanceof StorageMaintenanceException) {
            return 'Storage optimization could not be completed. Career progress was not changed.';
        }
        if ($exception instanceof UnsupportedSaveVersionException) {
            return 'This saved career is not compatible with this version. Return to Careers and choose another save.';
        }
        if ($exception instanceof PersistenceException || $exception instanceof \PDOException) {
            return 'This saved career could not be opened. No career data was changed. Return to Careers and choose another save.';
        }

        return 'We could not complete that request. Return to Careers and try again.';
    }
    private function actionError(\Throwable $exception): string
    {
        return $exception instanceof PersistenceException || $exception instanceof UnsupportedSaveVersionException || $exception instanceof \PDOException
            ? $this->friendlyError($exception)
            : $exception->getMessage();
    }
    private function portraitUrl(string $saveId, string $playerId, string $context, int $size): string { return WebView::url('portrait', ['save' => $saveId, 'player' => $playerId, 'context' => $context, 'size' => $size]); }
    /** @param array<string, mixed> $projection */
    private function competitionLeaderboardSection(array $projection): string
    {
        if ($projection === []) {
            return '';
        }
        $categories = '';
        foreach ((array) ($projection['categories'] ?? []) as $category) {
            if (!is_array($category)) {
                continue;
            }
            $rows = '';
            foreach ((array) ($category['entries'] ?? []) as $entry) {
                if (!is_array($entry)) {
                    continue;
                }
                $rows .= '<tr' . (($entry['controlled'] ?? false) ? ' class="controlled-row"' : '') . '><td>' . WebView::e($this->ordinal((int) ($entry['position'] ?? 0))) . '</td><td>' . WebView::e($entry['player'] ?? 'Player') . (($entry['controlled'] ?? false) ? ' <span class="you-mark">YOU</span>' : '') . '</td><td><strong>' . (int) ($entry['value'] ?? 0) . '</strong></td><td>' . WebView::e(implode(', ', array_map('strval', (array) ($entry['clubs'] ?? [])))) . '</td></tr>';
            }
            $table = $rows === ''
                ? WebView::emptyState('No completed Player statistics are available yet.')
                : '<div class="table-scroll"><table><thead><tr><th>Pos</th><th>Player</th><th>' . WebView::e($category['label'] ?? 'Value') . '</th><th>Club</th></tr></thead><tbody>' . $rows . '</tbody></table></div>';
            $controlled = is_array($category['controlled'] ?? null) ? $category['controlled'] : null;
            $standing = $controlled === null
                ? ''
                : WebView::section('YOUR STANDING', 'Current competition context', '<div class="stat-grid compact">' . WebView::stat('Position', $controlled['position'] === null ? 'Not ranked' : $this->ordinal((int) $controlled['position'])) . WebView::stat($category['label'] ?? 'Value', $controlled['value'] ?? 0) . WebView::stat('Gap to leader', $controlled['gap_to_leader'] === null ? 'Not available' : $controlled['gap_to_leader']) . '</div><p class="muted">' . WebView::e($this->raceStateLabel((string) ($controlled['state'] ?? 'not_started'))) . '</p>');
            $categories .= WebView::section(strtoupper((string) ($category['label'] ?? 'STATISTICS')), 'Top ' . CompetitionLeaderboardProjection::TOP_N . ' · ' . (string) ($projection['season'] ?? 'Current Season'), $table . $standing);
        }

        return WebView::section('STATISTICAL LEADERS', (string) ($projection['competition'] ?? 'Competition') . ' · ' . (string) ($projection['season'] ?? 'Current Season'), $categories === '' ? WebView::emptyState('Leaderboard categories are not available.') : $categories);
    }

    private function ordinal(int $value): string
    {
        if ($value <= 0) {
            return '—';
        }
        $suffix = match (true) {
            $value % 100 >= 11 && $value % 100 <= 13 => 'th',
            $value % 10 === 1 => 'st',
            $value % 10 === 2 => 'nd',
            $value % 10 === 3 => 'rd',
            default => 'th',
        };

        return $value . $suffix;
    }

    private function raceStateLabel(string $state): string
    {
        return match ($state) {
            'leading' => 'Leading the current statistical race.',
            'top_three' => 'Currently inside the top three.',
            'top_ten' => 'Currently inside the top ten.',
            'outside_top_ten' => 'Currently outside the top ten.',
            'no_appearances' => 'No competition appearances recorded yet.',
            default => 'The competition has not produced a ranked total yet.',
        };
    }
    /** @param array<string, mixed> $projection */
    private function playerRacePanel(array $projection): string
    {
        if ($projection === []) {
            return '';
        }
        $lines = '';
        foreach ((array) ($projection['categories'] ?? []) as $category) {
            if (!is_array($category)) {
                continue;
            }
            $controlled = is_array($category['controlled'] ?? null) ? $category['controlled'] : null;
            if ($controlled === null || !in_array((string) ($controlled['state'] ?? ''), ['leading', 'top_three', 'top_ten'], true)) {
                continue;
            }
            $position = $controlled['position'] === null ? 'Not ranked' : $this->ordinal((int) $controlled['position']);
            $lines .= '<p><strong>' . WebView::e($category['label'] ?? 'Statistic') . '</strong> · ' . WebView::e($position) . ' in ' . WebView::e($projection['competition'] ?? 'competition') . ' — ' . (int) ($controlled['value'] ?? 0) . '</p>';
        }
        if ($lines === '') {
            return '';
        }

        return WebView::section('CURRENT RACES', 'Factual competition standing', $lines . '<p class="muted">This is a current statistical position, not a prediction or award.</p>');
    }
    /** @param list<string> $items */
    private function fixtureList(array $items, string $empty): string
    {
        if ($items === []) { return WebView::emptyState($empty); }
        $html = '<ul class="fixture-list">';
        foreach ($items as $item) { $html .= '<li>' . WebView::e($item) . '</li>'; }

        return $html . '</ul>';
    }
    private function positionGroup(PlayerPosition $position): string
    {
        return match ($position) {
            PlayerPosition::Goalkeeper => 'Goalkeepers',
            PlayerPosition::CentreBack, PlayerPosition::LeftBack, PlayerPosition::RightBack => 'Defenders',
            PlayerPosition::DefensiveMidfielder, PlayerPosition::CentralMidfielder, PlayerPosition::AttackingMidfielder => 'Midfielders',
            PlayerPosition::LeftWinger, PlayerPosition::RightWinger, PlayerPosition::Striker => 'Forwards',
        };
    }
    private function rating(mixed $value): string { return $value === null || $value === '' ? 'Not available' : number_format((float) $value, 1); }
    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1024 * 1024) {
            return number_format($bytes / 1024, 1) . ' KB';
        }

        return number_format($bytes / (1024 * 1024), 1) . ' MB';
    }
    private function money(int $amount): string { return 'GC ' . number_format($amount); }
    private function financeType(string $type): string { return match ($type) { 'opening_balance' => 'Career start', 'wage' => 'Wage', 'purchase' => 'Purchase', 'event_income' => 'Career event income', 'event_expense' => 'Career event expense', default => 'Finance activity' }; }
    private function effectLabel(string $effect): string { return match ($effect) { 'recovery_support' => 'Recovery support', 'training_support' => 'Training support', 'lifestyle_event_weight' => 'Lifestyle context', 'professional_event_weight' => 'Professional context', 'media_event_weight' => 'Media context', 'community_event_weight' => 'Community context', 'travel_convenience' => 'Travel convenience', default => 'Career context' }; }
    private function formLabel(array $form): string { return isset($form['classification']) ? CareerLabels::value($form['classification'], 'Not enough matches yet') : 'Not enough matches yet'; }
    private function contractText(mixed $contract): string { if (!is_array($contract)) { return 'No active Contract'; } $status = CareerLabels::value($contract['status'] ?? 'Contract'); $end = trim((string) ($contract['end_date'] ?? '')); return $end === '' ? $status : $status . ' through ' . $end; }
    private function issueToken(array &$session, string $key): string { if (!isset($session['web_tokens'][$key])) { $session['web_tokens'][$key] = bin2hex(random_bytes(16)); } return (string) $session['web_tokens'][$key]; }
    private function consumeToken(array &$session, string $key, string $token): bool { $expected = (string) ($session['web_tokens'][$key] ?? ''); if ($expected === '' || $token === '' || !hash_equals($expected, $token)) { return false; } unset($session['web_tokens'][$key]); return true; }
    private function html(string $title, string $body, ?string $saveId, string $active, int $status, array &$session): array
    {
        if (str_starts_with(ltrim($body), '<!doctype html>')) {
            $flash = isset($session['web_flash']) ? (string) $session['web_flash'] : null;
            unset($session['web_flash']);
            if ($flash !== null && trim($flash) !== '') {
                $flashHtml = '<div class="flash" role="status">' . WebView::e($flash) . '</div>';
                $mainOpen = '<main id="main-content" class="page-shell">';
                $body = str_replace($mainOpen, $mainOpen . $flashHtml, $body, $count);
                if ($count === 0) { $body = str_replace('<main class="page-shell">', '<main class="page-shell">' . $flashHtml, $body); }
            }

            return $this->response($body, $status, ['Content-Type' => 'text/html; charset=UTF-8']);
        }
        $flash = isset($session['web_flash']) ? (string) $session['web_flash'] : null;
        unset($session['web_flash']);
        return $this->response(WebView::layout($title, $body, $saveId, $active, $flash), $status, ['Content-Type' => 'text/html; charset=UTF-8']);
    }
    private function redirect(string $location): array { return $this->response('', 303, ['Location' => $location]); }
    private function response(string $body, int $status, array $headers = []): array { return ['status' => $status, 'headers' => $headers, 'body' => $body]; }
    private function errorPage(string $message): string { return '<div class="error-page"><div class="eyebrow">SOMETHING WENT WRONG</div><h1>We could not complete that action.</h1><p>' . WebView::e($message) . '</p>' . WebView::link('menu', [], 'Return to Main Menu', 'button button-primary') . '</div>'; }
}
