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
    private bool $assetsInjected = false;

    public function register($category, $path, $mainContextId = null): bool
    {
        $success = parent::register($category, $path, $mainContextId);
        if (!$success) {
            return false;
        }

        if ($this->getEnabled($mainContextId)) {
            $this->ensureDatabaseSchema();
            Hook::add('LoadHandler', [$this, 'loadPageHandler']);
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

        return false;
    }

    public function loadPageHandler(string $hookName, array $args): int
    {
        $page = (string) ($args[0] ?? '');
        if ($page !== 'kisiEditorialOffice') {
            return Hook::CONTINUE;
        }

        $args[3] = new KisiEditorialOfficeHandler($this);
        return Hook::ABORT;
    }

    public function injectChecklistAssets(string $hookName, array $args): int
    {
        if ($this->assetsInjected) {
            return Hook::CONTINUE;
        }

        $templateMgr = $args[0] ?? null;
        if (!$templateMgr) {
            return Hook::CONTINUE;
        }

        try {
            $request = Application::get()->getRequest();
            $context = $request ? $request->getContext() : null;
            if (!$request || !$context) {
                return Hook::CONTINUE;
            }

            $contextId = (int) $context->getId();
            if (!$this->getEnabled($contextId)) {
                return Hook::CONTINUE;
            }

            // Strictly visible to editorial roles only (never exposed to Author or Reviewer accounts)
            if (!$this->userHasEditorialRole($request, $contextId)) {
                return Hook::CONTINUE;
            }

            $router = $request->getRouter();
            if (!$router || !method_exists($router, 'getRequestedPage')) {
                return Hook::CONTINUE;
            }

            $page = (string) $router->getRequestedPage($request);
            if (!in_array($page, ['dashboard', 'dashboards', 'workflow', 'submissions', 'decision'], true)) {
                return Hook::CONTINUE;
            }

            $settings = $this->getEffectiveSettings($contextId);
            if (empty($settings['enableSubmissionStage']) && empty($settings['enableReviewStage'])) {
                return Hook::CONTINUE;
            }

            $dispatcher = $request->getDispatcher();
            if (!$dispatcher) {
                return Hook::CONTINUE;
            }

            $apiBaseUrl = $dispatcher->url(
                $request,
                PKPApplication::ROUTE_PAGE,
                $context->getPath(),
                'kisiEditorialOffice'
            );

            $basePluginUrl = rtrim((string) $request->getBaseUrl(), '/') . '/' . ltrim((string) $this->getPluginPath(), '/');
            $cssVer = $this->assetVersion('styles/editorial-checklist.css');
            $jsVer = $this->assetVersion('js/editorial-checklist.js');

            $session = method_exists($request, 'getSession') ? $request->getSession() : null;
            $csrfToken = ($session && method_exists($session, 'token')) ? (string) $session->token() : '';

            $config = [
                'apiBaseUrl' => $apiBaseUrl,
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
                return Hook::CONTINUE;
            }

            $cssHref = htmlspecialchars($basePluginUrl . '/styles/editorial-checklist.css?v=' . $cssVer, ENT_QUOTES, 'UTF-8');
            $jsSrc = htmlspecialchars($basePluginUrl . '/js/editorial-checklist.js?v=' . $jsVer, ENT_QUOTES, 'UTF-8');

            $headHtml = '<link rel="stylesheet" href="' . $cssHref . '" type="text/css" />' . "\n"
                . '<script>window.KisiEditorialOfficeConfig = ' . $configJson . ';</script>' . "\n"
                . '<script src="' . $jsSrc . '" defer></script>';

            $existingHead = (string) $templateMgr->getTemplateVars('additionalHeadData');
            $templateMgr->assign('additionalHeadData', $existingHead . "\n" . $headHtml);
            $this->assetsInjected = true;
        } catch (\Throwable $e) {
            error_log('[kisiEditorialOffice] Failed injecting checklist assets: ' . $e->getMessage());
        }

        return Hook::CONTINUE;
    }

    public function onDecisionAdded(string $hookName, array $args): int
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

    private function assetVersion(string $relativePath): string
    {
        $filePath = __DIR__ . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        return is_file($filePath) ? (string) filemtime($filePath) : '1';
    }
}
