<?php

namespace APP\plugins\generic\kisiEditorialOffice\pages;

use APP\handler\Handler;
use APP\plugins\generic\kisiEditorialOffice\classes\ChecklistPresetProvider;
use APP\plugins\generic\kisiEditorialOffice\classes\ChecklistStateService;
use APP\plugins\generic\kisiEditorialOffice\KisiEditorialOfficePlugin;
use PKP\security\authorization\ContextAccessPolicy;
use PKP\security\authorization\RoleBasedHandlerOperationPolicy;
use PKP\security\Role;

class KisiEditorialOfficeHandler extends Handler
{
    public $_isBackendPage = true;

    private KisiEditorialOfficePlugin $plugin;

    public function __construct(KisiEditorialOfficePlugin $plugin)
    {
        parent::__construct();
        $this->plugin = $plugin;

        $allowedRoles = [
            Role::ROLE_ID_SITE_ADMIN,
            Role::ROLE_ID_MANAGER,
            Role::ROLE_ID_SUB_EDITOR,
            Role::ROLE_ID_ASSISTANT,
        ];
        $this->addRoleAssignment($allowedRoles, [
            'getState',
            'saveState',
            'recordSnapshot',
            'validateBeforeDecision',
        ]);
    }

    public function authorize($request, &$args, $roleAssignments): bool
    {
        $allowedRoles = [
            Role::ROLE_ID_SITE_ADMIN,
            Role::ROLE_ID_MANAGER,
            Role::ROLE_ID_SUB_EDITOR,
            Role::ROLE_ID_ASSISTANT,
        ];
        $this->addPolicy(new ContextAccessPolicy($request, $roleAssignments));
        $this->addPolicy(new RoleBasedHandlerOperationPolicy(
            $request,
            $allowedRoles,
            ['getState', 'saveState', 'recordSnapshot', 'validateBeforeDecision']
        ));

        return parent::authorize($request, $args, $roleAssignments);
    }

    public function getState($args, $request): void
    {
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user || !$this->plugin->userHasEditorialRole($request, (int) $context->getId())) {
            $this->jsonError('Akses ditolak: ceklist hanya tersedia bagi tim editor.', 403);
            return;
        }

        $submissionId = (int) $request->getUserVar('submissionId');
        $stageId = (int) $request->getUserVar('stageId');
        $reviewRoundId = (int) $request->getUserVar('reviewRoundId');
        $rawDecision = $request->getUserVar('decision');
        $decisionType = ($rawDecision !== null && $rawDecision !== '') ? (int) $rawDecision : null;

        if ($submissionId <= 0) {
            $this->jsonError('Parameter submissionId tidak valid.', 400);
            return;
        }

        if (!$this->canUserAccessSubmissionChecklist($request, (int) $context->getId(), (int) $user->getId(), $submissionId)) {
            $this->jsonError('Akses ditolak: ceklist internal tidak ditampilkan bagi penulis naskah ini.', 403);
            return;
        }

        if ($stageId <= 0) {
            $sub = \APP\facades\Repo::submission()->get($submissionId);
            if ($sub && (int) $sub->getData('contextId') === (int) $context->getId()) {
                $stageId = (int) $sub->getData('stageId');
            }
        }

        if (!in_array($stageId, [ChecklistPresetProvider::STAGE_SUBMISSION, ChecklistPresetProvider::STAGE_REVIEW], true)) {
            $this->sendJson([
                'ok' => true,
                'submission_id' => $submissionId,
                'stage_id' => $stageId,
                'stage_enabled' => false,
                'items' => [],
                'checked' => [],
                'readiness' => [],
            ]);
            return;
        }

        $this->plugin->ensureDatabaseSchema();
        $service = new ChecklistStateService($this->plugin);
        $payload = $service->getStatePayload(
            (int) $context->getId(),
            $submissionId,
            $stageId,
            $reviewRoundId,
            $decisionType,
            (int) $user->getId()
        );

        $this->sendJson($payload);
    }

    public function saveState($args, $request): void
    {
        if (!$request->isPost()) {
            $this->jsonError('Metode harus POST.', 405);
            return;
        }

        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user || !$this->plugin->userHasEditorialRole($request, (int) $context->getId())) {
            $this->jsonError('Akses ditolak.', 403);
            return;
        }

        $body = $this->readJsonBody();
        if (!$this->verifyCsrf($request, $body)) {
            $this->jsonError('Token keamanan CSRF tidak valid.', 403);
            return;
        }
        $submissionId = (int) ($body['submissionId'] ?? $request->getUserVar('submissionId'));
        $stageId = (int) ($body['stageId'] ?? $request->getUserVar('stageId'));
        $reviewRoundId = (int) ($body['reviewRoundId'] ?? $request->getUserVar('reviewRoundId') ?? 0);
        $rawDecision = $body['decision'] ?? $request->getUserVar('decision');
        $targetDecision = ($rawDecision !== null && $rawDecision !== '') ? (int) $rawDecision : null;
        $checkedMap = is_array($body['checked'] ?? null) ? $body['checked'] : [];
        $editorNote = (string) ($body['editor_note'] ?? '');

        if ($submissionId <= 0 || !in_array($stageId, [ChecklistPresetProvider::STAGE_SUBMISSION, ChecklistPresetProvider::STAGE_REVIEW], true)) {
            $this->jsonError('Parameter submissionId atau stageId tidak valid.', 400);
            return;
        }

        if (!$this->canUserAccessSubmissionChecklist($request, (int) $context->getId(), (int) $user->getId(), $submissionId)) {
            $this->jsonError('Akses ditolak: ceklist internal tidak tersedia bagi penulis naskah ini.', 403);
            return;
        }

        $this->plugin->ensureDatabaseSchema();
        $service = new ChecklistStateService($this->plugin);
        $result = $service->saveDraft(
            (int) $context->getId(),
            $submissionId,
            $stageId,
            $reviewRoundId,
            $checkedMap,
            $editorNote,
            (int) $user->getId(),
            $targetDecision
        );

        $this->sendJson($result);
    }

    public function recordSnapshot($args, $request): void
    {
        if (!$request->isPost()) {
            $this->jsonError('Metode harus POST.', 405);
            return;
        }

        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user || !$this->plugin->userHasEditorialRole($request, (int) $context->getId())) {
            $this->jsonError('Akses ditolak.', 403);
            return;
        }

        $body = $this->readJsonBody();
        if (!$this->verifyCsrf($request, $body)) {
            $this->jsonError('Token keamanan CSRF tidak valid.', 403);
            return;
        }
        $submissionId = (int) ($body['submissionId'] ?? $request->getUserVar('submissionId'));
        $stageId = (int) ($body['stageId'] ?? $request->getUserVar('stageId'));
        $reviewRoundId = (int) ($body['reviewRoundId'] ?? $request->getUserVar('reviewRoundId') ?? 0);
        $rawDecision = $body['decision'] ?? $request->getUserVar('decision');
        $targetDecision = ($rawDecision !== null && $rawDecision !== '') ? (int) $rawDecision : null;
        $eventType = trim((string) ($body['event_type'] ?? $request->getUserVar('event_type') ?? 'sent_to_author'));
        $checkedMap = is_array($body['checked'] ?? null) ? $body['checked'] : [];
        $editorNote = (string) ($body['editor_note'] ?? '');

        if ($submissionId <= 0 || !in_array($stageId, [ChecklistPresetProvider::STAGE_SUBMISSION, ChecklistPresetProvider::STAGE_REVIEW], true)) {
            $this->jsonError('Parameter submissionId atau stageId tidak valid.', 400);
            return;
        }

        if (!$this->canUserAccessSubmissionChecklist($request, (int) $context->getId(), (int) $user->getId(), $submissionId)) {
            $this->jsonError('Akses ditolak: ceklist internal tidak tersedia bagi penulis naskah ini.', 403);
            return;
        }

        $this->plugin->ensureDatabaseSchema();
        $service = new ChecklistStateService($this->plugin);
        $result = $service->recordSnapshot(
            (int) $context->getId(),
            $submissionId,
            $stageId,
            $reviewRoundId,
            $checkedMap,
            $editorNote,
            (int) $user->getId(),
            $eventType,
            $targetDecision
        );

        $this->sendJson($result);
    }

    public function validateBeforeDecision($args, $request): void
    {
        $context = $request->getContext();
        $user = $request->getUser();
        if (!$context || !$user || !$this->plugin->userHasEditorialRole($request, (int) $context->getId())) {
            $this->jsonError('Akses ditolak.', 403);
            return;
        }

        $submissionId = (int) $request->getUserVar('submissionId');
        $stageId = (int) $request->getUserVar('stageId');
        $reviewRoundId = (int) $request->getUserVar('reviewRoundId');
        $decisionType = (int) $request->getUserVar('decision');

        if ($submissionId <= 0 || !in_array($stageId, [ChecklistPresetProvider::STAGE_SUBMISSION, ChecklistPresetProvider::STAGE_REVIEW], true)) {
            $this->jsonError('Parameter submissionId atau stageId tidak valid.', 400);
            return;
        }

        if (!$this->canUserAccessSubmissionChecklist($request, (int) $context->getId(), (int) $user->getId(), $submissionId)) {
            $this->jsonError('Akses ditolak.', 403);
            return;
        }

        $this->plugin->ensureDatabaseSchema();
        $service = new ChecklistStateService($this->plugin);
        $state = $service->getStatePayload(
            (int) $context->getId(),
            $submissionId,
            $stageId,
            $reviewRoundId,
            $decisionType > 0 ? $decisionType : null,
            (int) $user->getId()
        );

        $this->sendJson([
            'ok' => true,
            'readiness' => $state['readiness'],
        ]);
    }

    private function canUserAccessSubmissionChecklist($request, int $contextId, int $userId, int $submissionId): bool
    {
        if ($this->plugin->userHasManagerRole($request, $contextId)) {
            return true;
        }
        return !ChecklistStateService::isUserAuthorOnlyOnSubmission($userId, $submissionId);
    }

    /**
     * Validate CSRF token from OJS form vars, X-Csrf-Token header, or JSON payload.
     *
     * @param array<string, mixed> $body
     */
    private function verifyCsrf($request, array $body = []): bool
    {
        if (method_exists($request, 'checkCSRF') && (bool) $request->checkCSRF()) {
            return true;
        }

        $session = method_exists($request, 'getSession') ? $request->getSession() : null;
        $sessionToken = '';
        if ($session) {
            foreach (['token', 'getCSRFToken'] as $method) {
                if (method_exists($session, $method)) {
                    $candidate = trim((string) $session->$method());
                    if ($candidate !== '') {
                        $sessionToken = $candidate;
                        break;
                    }
                }
            }
        }
        if ($sessionToken === '') {
            return false;
        }

        $candidates = [
            trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '')),
            trim((string) ($request->getUserVar('csrfToken') ?? '')),
            trim((string) ($body['csrfToken'] ?? '')),
        ];

        return ChecklistStateService::matchesCsrfToken($sessionToken, $candidates);
    }

    /**
     * @return array<string, mixed>
     */
    private function readJsonBody(): array
    {
        $raw = (string) file_get_contents('php://input');
        if (trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    private function sendJson(array $payload, int $status = 200): void
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=UTF-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
        }
        echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function jsonError(string $message, int $status = 400): void
    {
        $this->sendJson(['ok' => false, 'error' => $message], $status);
    }
}
