<?php

namespace APP\plugins\generic\kisiEditorialOffice;

spl_autoload_register(static function (string $class): void {
    $prefix = __NAMESPACE__ . '\\';
    if (strncmp($prefix, $class, strlen($prefix)) !== 0) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

use APP\core\Application;
use APP\decision\Decision;
use APP\plugins\generic\kisiEditorialOffice\classes\ChecklistPresetProvider;
use APP\plugins\generic\kisiEditorialOffice\classes\ChecklistStateService;
use APP\plugins\generic\kisiEditorialOffice\classes\form\KisiEditorialOfficeSettingsForm;
use APP\plugins\generic\kisiEditorialOffice\classes\migration\KisiEditorialOfficeMigration;
use APP\plugins\generic\kisiEditorialOffice\pages\KisiEditorialOfficeHandler;
use APP\template\TemplateManager;
use Illuminate\Database\Migrations\Migration;
use PKP\core\JSONMessage;
use PKP\core\PKPApplication;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\notification\Notification;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\security\Role;

class KisiEditorialOfficePlugin extends GenericPlugin
{
    public const MODE_SOFT_GUIDANCE = 'soft_guidance';
    public const MODE_HARD_GATE = 'hard_gate';

    private bool $schemaChecked = false;
    private bool $assetsRegistered = false;

    public function register($category, $path, $mainContextId = null): bool
    {
        $success = parent::register($category, $path, $mainContextId);
        if (!$success) {
            return false;
        }

        if ($this->getEnabled($mainContextId)) {
            $this->ensureDatabaseSchema();
            Hook::add('LoadHandler', [$this, 'loadPageHandler']);
            Hook::add('TemplateManager::setupBackendPage', [$this, 'onSetupBackendPage']);
            Hook::add('TemplateManager::display', [$this, 'injectChecklistAssets']);
            Hook::add('Decision::add', [$this, 'onDecisionAdded']);
        }

        return true;
    }

    public function getDisplayName(): string
    {
        return __('plugins.generic.kisiEditorialOffice.displayName');
    }

    public function getDescription(): string
    {
        return __('plugins.generic.kisiEditorialOffice.description');
    }

    public function getInstallMigration(): Migration
    {
        return new KisiEditorialOfficeMigration();
    }

    public function ensureDatabaseSchema(): void
    {
        if ($this->schemaChecked) {
            return;
        }
        $this->schemaChecked = true;

        try {
            (new KisiEditorialOfficeMigration())->up();
        } catch (\Throwable $e) {
            error_log('[kisiEditorialOffice] Failed ensuring database schema: ' . $e->getMessage());
        }
    }

    public function getEffectiveSettings(int $contextId): array
    {
        $rawMode = (string) ($this->getSetting($contextId, 'enforcementMode') ?? self::MODE_SOFT_GUIDANCE);
        $enforcementMode = ($rawMode === self::MODE_HARD_GATE)
            ? self::MODE_HARD_GATE
            : self::MODE_SOFT_GUIDANCE;

        $rawEnableSub = $this->getSetting($contextId, 'enableSubmissionStage');
        $enableSubmission = ($rawEnableSub === null) ? true : (bool) $rawEnableSub;

        $rawEnableRev = $this->getSetting($contextId, 'enableReviewStage');
        $enableReview = ($rawEnableRev === null) ? true : (bool) $rawEnableRev;

        $rawMinRev = $this->getSetting($contextId, 'minCompletedReviewers');
        $minCompletedReviewers = ($rawMinRev === null || (int) $rawMinRev < 1)
            ? 2
            : min(10, (int) $rawMinRev);

        $rawSimLimit = $this->getSetting($contextId, 'maxSimilarityPercent');
        $maxSimilarityPercent = ($rawSimLimit === null || (int) $rawSimLimit < 1)
            ? 20
            : min(100, (int) $rawSimLimit);

        $customItemsJson = (string) ($this->getSetting($contextId, 'customChecklistJson') ?? '');

        return [
            'enforcementMode' => $enforcementMode,
            'enableSubmissionStage' => $enableSubmission,
            'enableReviewStage' => $enableReview,
            'minCompletedReviewers' => $minCompletedReviewers,
            'maxSimilarityPercent' => $maxSimilarityPercent,
            'customChecklistJson' => $customItemsJson,
        ];
    }

    public function userHasEditorialRole($request, ?int $contextId = null): bool
    {
        if (!$request) {
            return false;
        }
        $user = $request->getUser();
        if (!$user) {
            return false;
        }

        if ($contextId === null) {
            $context = $request->getContext();
            $contextId = $context ? (int) $context->getId() : PKPApplication::SITE_CONTEXT_ID;
        }

        $editorialRoles = [
            Role::ROLE_ID_SITE_ADMIN,
            Role::ROLE_ID_MANAGER,
            Role::ROLE_ID_SUB_EDITOR,
            Role::ROLE_ID_ASSISTANT,
        ];

        $router = $request->getRouter();
        $handler = ($router && method_exists($router, 'getHandler')) ? $router->getHandler() : null;
        if ($handler && method_exists($handler, 'getAuthorizedContextObject')) {
            $ctxRoles = (array) $handler->getAuthorizedContextObject(Application::ASSOC_TYPE_USER_ROLES);
            if (!empty($ctxRoles) && array_intersect($editorialRoles, array_map('intval', $ctxRoles))) {
                return true;
            }
        }

        if (method_exists($user, 'hasRole')) {
            if ($user->hasRole($editorialRoles, $contextId) || $user->hasRole([Role::ROLE_ID_SITE_ADMIN], PKPApplication::CONTEXT_ID_NONE)) {
                return true;
            }
        }

        if (method_exists($user, 'getRoles')) {
            foreach ((array) $user->getRoles($contextId) as $roleObj) {
                if (is_object($roleObj) && method_exists($roleObj, 'getId') && in_array((int) $roleObj->getId(), $editorialRoles, true)) {
                    return true;
                }
            }
        }

        // Resilient DB fallback for active editorial user-group assignments in OJS 3.5
        try {
            $userId = method_exists($user, 'getId') ? (int) $user->getId() : 0;
            if (
                $userId > 0
                && class_exists(\Illuminate\Support\Facades\DB::class)
                && class_exists(\Illuminate\Support\Facades\Schema::class)
                && \Illuminate\Support\Facades\Schema::hasTable('user_user_groups')
                && \Illuminate\Support\Facades\Schema::hasTable('user_groups')
            ) {
                $q = \Illuminate\Support\Facades\DB::table('user_user_groups as uug')
                    ->join('user_groups as ug', 'ug.user_group_id', '=', 'uug.user_group_id')
                    ->where('uug.user_id', $userId)
                    ->whereIn('ug.role_id', $editorialRoles)
                    ->where(static function ($subQ) use ($contextId): void {
                        $subQ->where('ug.context_id', $contextId)
                            ->orWhere('ug.role_id', Role::ROLE_ID_SITE_ADMIN);
                    });

                $now = date('Y-m-d H:i:s');
                if (\Illuminate\Support\Facades\Schema::hasColumn('user_user_groups', 'date_start')) {
                    $q->where(static function ($subQ) use ($now): void {
                        $subQ->whereNull('uug.date_start')->orWhere('uug.date_start', '<=', $now);
                    });
                }
                if (\Illuminate\Support\Facades\Schema::hasColumn('user_user_groups', 'date_end')) {
                    $q->where(static function ($subQ) use ($now): void {
                        $subQ->whereNull('uug.date_end')->orWhere('uug.date_end', '>=', $now);
                    });
                }

                if ($q->exists()) {
                    return true;
                }
            }
        } catch (\Throwable $e) {
            // Non-fatal fallback
        }

        return false;
    }

    public function userHasManagerRole($request, ?int $contextId = null): bool
    {
        if (!$request) {
            return false;
        }
        $user = $request->getUser();
        if (!$user) {
            return false;
        }
        if ($contextId === null) {
            $context = $request->getContext();
            $contextId = $context ? (int) $context->getId() : PKPApplication::SITE_CONTEXT_ID;
        }
        $mgrRoles = [
            Role::ROLE_ID_SITE_ADMIN,
            Role::ROLE_ID_MANAGER,
        ];
        if (method_exists($user, 'hasRole')) {
            if ($user->hasRole($mgrRoles, $contextId) || $user->hasRole([Role::ROLE_ID_SITE_ADMIN], PKPApplication::CONTEXT_ID_NONE)) {
                return true;
            }
        }
        return false;
    }

    public function loadPageHandler(string $hookName, array $args)
    {
        $page = (string) ($args[0] ?? '');
        if (strcasecmp($page, 'kisiEditorialOffice') !== 0) {
            return Hook::CONTINUE;
        }

        $args[3] = new KisiEditorialOfficeHandler($this);
        return Hook::ABORT;
    }

    public function onSetupBackendPage(string $hookName, array $args)
    {
        $request = Application::get()->getRequest();
        $templateMgr = $request ? TemplateManager::getManager($request) : null;
        $this->registerBackendAssets($templateMgr, $request);
        return Hook::CONTINUE;
    }

    public function injectChecklistAssets(string $hookName, array $args)
    {
        $templateMgr = $args[0] ?? null;
        $request = Application::get()->getRequest();
        $this->registerBackendAssets($templateMgr, $request);
        return Hook::CONTINUE;
    }

    private function registerBackendAssets($templateMgr, $request): void
    {
        if ($this->assetsRegistered || !$templateMgr || !$request) {
            return;
        }

        try {
            $context = $request->getContext();
            if (!$context) {
                return;
            }

            $contextId = (int) $context->getId();
            if (!$this->getEnabled($contextId)) {
                return;
            }

            // Strictly visible to editorial roles only (never exposed to Author or Reviewer accounts)
            if (!$this->userHasEditorialRole($request, $contextId)) {
                return;
            }

            $router = $request->getRouter();
            if (!$router || !method_exists($router, 'getRequestedPage')) {
                return;
            }

            $page = strtolower((string) $router->getRequestedPage($request));
            if (!in_array($page, ['dashboard', 'dashboards', 'workflow', 'submissions', 'decision'], true)) {
                return;
            }

            $settings = $this->getEffectiveSettings($contextId);
            if (empty($settings['enableSubmissionStage']) && empty($settings['enableReviewStage'])) {
                return;
            }

            $dispatcher = $request->getDispatcher();
            if (!$dispatcher) {
                return;
            }

            $endpoints = [
                'getState' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'kisiEditorialOffice', 'getState'),
                'saveState' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'kisiEditorialOffice', 'saveState'),
                'recordSnapshot' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'kisiEditorialOffice', 'recordSnapshot'),
                'validateBeforeDecision' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'kisiEditorialOffice', 'validateBeforeDecision'),
            ];

            $basePluginUrl = rtrim((string) $request->getBaseUrl(), '/') . '/' . ltrim((string) $this->getPluginPath(), '/');
            $cssUrl = $basePluginUrl . '/styles/editorial-checklist.css?v=' . $this->assetVersion('styles/editorial-checklist.css');
            $jsUrl = $basePluginUrl . '/js/editorial-checklist.js?v=' . $this->assetVersion('js/editorial-checklist.js');

            $csrfToken = $this->resolveCsrfToken($request);

            $config = [
                'apiBaseUrl' => $dispatcher->url($request, PKPApplication::ROUTE_PAGE, $context->getPath(), 'kisiEditorialOffice'),
                'endpoints' => $endpoints,
                'csrfToken' => $csrfToken,
                'page' => $page,
                'contextPath' => (string) $context->getPath(),
                'enforcementMode' => $settings['enforcementMode'],
                'enableSubmissionStage' => (bool) $settings['enableSubmissionStage'],
                'enableReviewStage' => (bool) $settings['enableReviewStage'],
                'minCompletedReviewers' => (int) $settings['minCompletedReviewers'],
                'stageSubmissionId' => defined('WORKFLOW_STAGE_ID_SUBMISSION') ? (int) WORKFLOW_STAGE_ID_SUBMISSION : 1,
                'stageReviewId' => defined('WORKFLOW_STAGE_ID_EXTERNAL_REVIEW') ? (int) WORKFLOW_STAGE_ID_EXTERNAL_REVIEW : 3,
                'decisionMap' => ChecklistPresetProvider::resolveDecisionConstantsMap(),
            ];

            $configJson = json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if (!is_string($configJson)) {
                return;
            }

            if (method_exists($templateMgr, 'addStyleSheet')) {
                $templateMgr->addStyleSheet('kisiEditorialOfficeStyles', $cssUrl, ['contexts' => 'backend']);
            }
            if (method_exists($templateMgr, 'addJavaScript')) {
                $templateMgr->addJavaScript(
                    'kisiEditorialOfficeConfig',
                    'window.KisiEditorialOfficeConfig = ' . $configJson . ';',
                    ['inline' => true, 'contexts' => 'backend', 'priority' => 90]
                );
                $templateMgr->addJavaScript(
                    'kisiEditorialOfficeScript',
                    $jsUrl,
                    ['contexts' => 'backend', 'priority' => 100]
                );
            }

            $this->assetsRegistered = true;
        } catch (\Throwable $e) {
            error_log('[kisiEditorialOffice] Failed injecting checklist assets: ' . $e->getMessage());
        }
    }

    public function onDecisionAdded(string $hookName, array $args)
    {
        try {
            $decision = $args[0] ?? null;
            if (!is_object($decision) || !method_exists($decision, 'getData')) {
                return Hook::CONTINUE;
            }

            $submissionId = (int) $decision->getData('submissionId');
            $decisionId = method_exists($decision, 'getId') ? (int) $decision->getId() : 0;
            $decisionType = (int) $decision->getData('decision');
            $stageId = (int) $decision->getData('stageId');
            $reviewRoundId = (int) ($decision->getData('reviewRoundId') ?? 0);

            if ($submissionId <= 0 || $decisionId <= 0) {
                return Hook::CONTINUE;
            }

            $subStage = defined('WORKFLOW_STAGE_ID_SUBMISSION') ? (int) WORKFLOW_STAGE_ID_SUBMISSION : 1;
            $revStage = defined('WORKFLOW_STAGE_ID_EXTERNAL_REVIEW') ? (int) WORKFLOW_STAGE_ID_EXTERNAL_REVIEW : 3;
            if (!in_array($stageId, [$subStage, $revStage], true)) {
                return Hook::CONTINUE;
            }

            $submission = \APP\facades\Repo::submission()->get($submissionId);
            if (!$submission) {
                return Hook::CONTINUE;
            }
            $contextId = (int) $submission->getData('contextId');
            if (!$this->getEnabled($contextId)) {
                return Hook::CONTINUE;
            }

            $this->ensureDatabaseSchema();
            $service = new ChecklistStateService($this);
            $service->linkDraftToRecordedDecision(
                $contextId,
                $submissionId,
                $stageId,
                $reviewRoundId,
                $decisionId,
                $decisionType
            );
        } catch (\Throwable $e) {
            error_log('[kisiEditorialOffice] Error linking decision snapshot: ' . $e->getMessage());
        }

        return Hook::CONTINUE;
    }

    public function getActions($request, $verb): array
    {
        $actions = parent::getActions($request, $verb);
        if (!$this->getEnabled()) {
            return $actions;
        }

        $router = $request->getRouter();
        $pluginActions = [
            new LinkAction(
                'settings',
                new AjaxModal(
                    $router->url(
                        $request,
                        null,
                        null,
                        'manage',
                        null,
                        [
                            'verb' => 'settings',
                            'plugin' => $this->getName(),
                            'category' => 'generic',
                        ]
                    ),
                    $this->getDisplayName()
                ),
                __('manager.plugins.settings'),
                null
            ),
        ];

        return array_merge($pluginActions, $actions);
    }

    public function manage($args, $request)
    {
        switch ($request->getUserVar('verb')) {
            case 'settings':
                $context = $request->getContext();
                $contextId = $context ? (int) $context->getId() : PKPApplication::SITE_CONTEXT_ID;
                $form = new KisiEditorialOfficeSettingsForm($this, $contextId);

                if ($request->getUserVar('save')) {
                    $form->readInputData();
                    if ($form->validate()) {
                        $form->execute();
                        if (class_exists(\APP\notification\NotificationManager::class) && $request->getUser()) {
                            $notificationMgr = new \APP\notification\NotificationManager();
                            $notificationMgr->createTrivialNotification(
                                $request->getUser()->getId(),
                                Notification::NOTIFICATION_TYPE_SUCCESS,
                                ['contents' => __('plugins.generic.kisiEditorialOffice.settings.saved')]
                            );
                        }
                        return new JSONMessage(true);
                    }
                } else {
                    $form->initData();
                }

                return new JSONMessage(true, $form->fetch($request));
        }

        return parent::manage($args, $request);
    }

    private function resolveCsrfToken($request): string
    {
        if (!$request || !method_exists($request, 'getSession')) {
            return '';
        }
        $session = $request->getSession();
        if (!$session) {
            return '';
        }
        foreach (['token', 'getCSRFToken'] as $method) {
            if (method_exists($session, $method)) {
                $val = $session->$method();
                if (is_string($val) && $val !== '') {
                    return $val;
                }
            }
        }
        return '';
    }

    private function assetVersion(string $relativePath): string
    {
        $filePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        return is_file($filePath) ? (string) filemtime($filePath) : '1';
    }
}
