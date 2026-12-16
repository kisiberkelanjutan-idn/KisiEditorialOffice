<?php

namespace APP\plugins\generic\kisiEditorialOffice\classes;

use APP\plugins\generic\kisiEditorialOffice\classes\migration\KisiEditorialOfficeMigration;
use APP\plugins\generic\kisiEditorialOffice\KisiEditorialOfficePlugin;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ChecklistStateService
{
    private KisiEditorialOfficePlugin $plugin;

    public function __construct(KisiEditorialOfficePlugin $plugin)
    {
        $this->plugin = $plugin;
    }

    /**
     * Build complete checklist payload for UI rendering (presets + auto-checks + saved draft + history).
     *
     * @return array<string, mixed>
     */
    public function getStatePayload(
        int $contextId,
        int $submissionId,
        int $stageId,
        int $reviewRoundId = 0,
        ?int $decisionType = null,
        int $currentUserId = 0
    ): array {
        $settings = $this->plugin->getEffectiveSettings($contextId);
        $stageItems = ChecklistPresetProvider::getItemsForStage($stageId, $settings);

        $autoCheck = AutoCheckEvaluator::evaluate(
            $contextId,
            $submissionId,
            $stageId,
            $reviewRoundId,
            (int) $settings['minCompletedReviewers']
        );

        $effectiveRoundId = ($stageId === ChecklistPresetProvider::STAGE_REVIEW)
            ? (int) ($autoCheck['review_round_id'] ?? $reviewRoundId)
            : 0;

        $draft = $this->findLatestRecordForReload($contextId, $submissionId, $stageId, $effectiveRoundId);
        $checkedMap = [];
        $editorNote = '';
        $updatedAt = '';
        $lastUpdatedById = 0;

        if ($draft) {
            $decoded = json_decode((string) ($draft->checked_items_json ?? ''), true);
            if (is_array($decoded)) {
                $checkedMap = $decoded;
            }
            $editorNote = (string) ($draft->editor_note ?? '');
            $updatedAt = (string) ($draft->updated_at ?? '');
            $lastUpdatedById = (int) ($draft->updated_by_user_id ?? 0);
        }

        $activeUserIds = [];
        if ($lastUpdatedById > 0) {
            $activeUserIds[$lastUpdatedById] = true;
        }
        foreach ($checkedMap as $entry) {
            if (is_array($entry) && !empty($entry['updated_by'])) {
                $uid = (int) $entry['updated_by'];
                if ($uid > 0) {
                    $activeUserIds[$uid] = true;
                }
            }
        }
        $activeUserNames = $this->resolveUserDisplayNames(array_keys($activeUserIds));
        $lastUpdatedByName = $lastUpdatedById > 0 ? ($activeUserNames[$lastUpdatedById] ?? ('Editor #' . $lastUpdatedById)) : '';
        $itemEditorNames = [];
        foreach ($checkedMap as $k => $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $uid = (int) ($entry['updated_by'] ?? 0);
            if ($uid > 0) {
                $itemEditorNames[(string) $k] = $activeUserNames[$uid] ?? ('Editor #' . $uid);
            }
        }

        $readiness = ChecklistPresetProvider::evaluateReadiness(
            $stageItems,
            $checkedMap,
            $decisionType,
            (string) $settings['enforcementMode']
        );

        $history = $this->getRecordedHistory($contextId, $submissionId, $stageId, $effectiveRoundId, $settings);
        $previousItemNotes = self::extractPreviousItemNotes($history);

        return [
            'ok' => true,
            'submission_id' => $submissionId,
            'stage_id' => $stageId,
            'review_round_id' => $effectiveRoundId,
            'stage_enabled' => ($stageId === ChecklistPresetProvider::STAGE_SUBMISSION)
                ? (bool) $settings['enableSubmissionStage']
                : (bool) $settings['enableReviewStage'],
            'enforcement_mode' => $settings['enforcementMode'],
            'current_user_id' => $currentUserId,
            'items' => $stageItems,
            'checked' => $checkedMap,
            'item_editor_names' => $itemEditorNames,
            'editor_note' => $editorNote,
            'updated_at' => $updatedAt,
            'last_updated_by_id' => $lastUpdatedById,
            'last_updated_by_name' => $lastUpdatedByName,
            'auto_check' => $autoCheck,
            'readiness' => $readiness,
            'history' => $history,
            'previous_item_notes' => $previousItemNotes,
        ];
    }

    /**
     * Save active checklist draft (decision_id = 0).
     *
     * @return array<string, mixed>
     */
    public function saveDraft(
        int $contextId,
        int $submissionId,
        int $stageId,
        int $reviewRoundId,
        array $checkedMap,
        string $editorNote,
        int $userId,
        ?int $targetDecision = null
    ): array {
        $settings = $this->plugin->getEffectiveSettings($contextId);
        $stageItems = ChecklistPresetProvider::getItemsForStage($stageId, $settings);

        $requestedRoundId = ($stageId === ChecklistPresetProvider::STAGE_REVIEW) ? max(0, $reviewRoundId) : 0;
        $autoCheck = AutoCheckEvaluator::evaluate(
            $contextId,
            $submissionId,
            $stageId,
            $requestedRoundId,
            (int) $settings['minCompletedReviewers']
        );
        $effectiveRoundId = ($stageId === ChecklistPresetProvider::STAGE_REVIEW)
            ? max(0, $requestedRoundId > 0 ? $requestedRoundId : (int) ($autoCheck['review_round_id'] ?? 0))
            : 0;

        $nowIso = date('c');
        $nowDb = date('Y-m-d H:i:s');

        $existing = $this->findActiveDraft($contextId, $submissionId, $stageId, $effectiveRoundId);
        if (!$existing && $stageId === ChecklistPresetProvider::STAGE_REVIEW && $effectiveRoundId > 0) {
            $legacyRoundZeroDraft = $this->findActiveDraft($contextId, $submissionId, $stageId, 0);
            if ($legacyRoundZeroDraft) {
                $existing = $legacyRoundZeroDraft;
            }
        }

        $existingCheckedMap = [];
        if ($existing) {
            $decodedExisting = json_decode((string) ($existing->checked_items_json ?? ''), true);
            if (is_array($decodedExisting)) {
                $existingCheckedMap = $decodedExisting;
            }
        }

        $sanitizedChecked = self::mergeCheckedItemsPreservingAuthorship(
            $checkedMap,
            $existingCheckedMap,
            $stageItems,
            $userId,
            $nowIso
        );

        $checkedJson = json_encode($sanitizedChecked, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $autoJson = json_encode($autoCheck, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $trimmedEditorNote = mb_substr(trim($editorNote), 0, 15000, 'UTF-8');

        $handoverArchived = false;
        if ($existing) {
            $prevUserId = (int) ($existing->updated_by_user_id ?? 0);
            $prevCheckedJson = (string) ($existing->checked_items_json ?? '{}');
            $prevEditorNote = trim((string) ($existing->editor_note ?? ''));
            $prevHasContent = self::hasMeaningfulChecklistContent($existingCheckedMap, $prevEditorNote);
            $payloadChanged = ($prevCheckedJson !== $checkedJson || $prevEditorNote !== $trimmedEditorNote);

            // When another editor edits an existing colleague's checklist draft, automatically archive
            // the previous editor's version into shared history so nothing is ever lost across editors.
            if ($prevUserId > 0 && $prevUserId !== $userId && $prevHasContent && $payloadChanged) {
                $handoverArchived = $this->insertHistoryLogRow(
                    $contextId,
                    $submissionId,
                    $stageId,
                    (int) ($existing->review_round_id ?? $effectiveRoundId),
                    0,
                    $existing->target_decision !== null ? (int) $existing->target_decision : null,
                    'editor_handover',
                    $prevCheckedJson,
                    $prevEditorNote,
                    $prevUserId,
                    (string) ($existing->updated_at ?? $nowDb)
                );
            }

            DB::table(KisiEditorialOfficeMigration::TABLE_NAME)
                ->where('checklist_id', (int) $existing->checklist_id)
                ->update([
                    'review_round_id' => $effectiveRoundId,
                    'target_decision' => $targetDecision,
                    'checked_items_json' => $checkedJson,
                    'auto_snapshot_json' => $autoJson,
                    'editor_note' => $trimmedEditorNote,
                    'updated_by_user_id' => $userId,
                    'updated_at' => $nowDb,
                ]);
        } else {
            DB::table(KisiEditorialOfficeMigration::TABLE_NAME)->insert([
                'context_id' => $contextId,
                'submission_id' => $submissionId,
                'stage_id' => $stageId,
                'review_round_id' => $effectiveRoundId,
                'decision_id' => 0,
                'target_decision' => $targetDecision,
                'checked_items_json' => $checkedJson,
                'auto_snapshot_json' => $autoJson,
                'editor_note' => $trimmedEditorNote,
                'updated_by_user_id' => $userId,
                'created_at' => $nowDb,
                'updated_at' => $nowDb,
            ]);
        }

        $readiness = ChecklistPresetProvider::evaluateReadiness(
            $stageItems,
            $sanitizedChecked,
            $targetDecision,
            (string) $settings['enforcementMode']
        );

        $itemUserIds = [$userId => true];
        foreach ($sanitizedChecked as $entry) {
            if (!empty($entry['updated_by'])) {
                $itemUserIds[(int) $entry['updated_by']] = true;
            }
        }
        $resolvedNames = $this->resolveUserDisplayNames(array_keys($itemUserIds));
        $itemEditorNames = [];
        foreach ($sanitizedChecked as $k => $entry) {
            $uid = (int) ($entry['updated_by'] ?? 0);
            if ($uid > 0) {
                $itemEditorNames[(string) $k] = $resolvedNames[$uid] ?? ('Editor #' . $uid);
            }
        }

        $response = [
            'ok' => true,
            'saved_at' => $nowIso,
            'review_round_id' => $effectiveRoundId,
            'checked' => $sanitizedChecked,
            'item_editor_names' => $itemEditorNames,
            'editor_note' => $trimmedEditorNote,
            'last_updated_by_id' => $userId,
            'last_updated_by_name' => $resolvedNames[$userId] ?? ('Editor #' . $userId),
            'handover_archived' => $handoverArchived,
            'readiness' => $readiness,
        ];

        if ($handoverArchived) {
            $history = $this->getRecordedHistory($contextId, $submissionId, $stageId, $effectiveRoundId, $settings);
            $response['history'] = $history;
            $response['previous_item_notes'] = self::extractPreviousItemNotes($history);
        }

        return $response;
    }

    /**
     * Save current checklist draft and append an immutable snapshot entry into `kisi_editorial_checklist_logs`
     * (used when sending notes to authors via Discussion or archiving a manual review pass).
     *
     * @return array<string, mixed>
     */
    public function recordSnapshot(
        int $contextId,
        int $submissionId,
        int $stageId,
        int $reviewRoundId,
        array $checkedMap,
        string $editorNote,
        int $userId,
        string $eventType = 'sent_to_author',
        ?int $targetDecision = null
    ): array {
        $allowedEvents = ['sent_to_author', 'manual_snapshot', 'decision'];
        $cleanEvent = in_array($eventType, $allowedEvents, true) ? $eventType : 'manual_snapshot';

        $saved = $this->saveDraft(
            $contextId,
            $submissionId,
            $stageId,
            $reviewRoundId,
            $checkedMap,
            $editorNote,
            $userId,
            $targetDecision
        );

        $effectiveRoundId = (int) ($saved['review_round_id'] ?? 0);
        $sanitizedChecked = is_array($saved['checked'] ?? null) ? $saved['checked'] : [];
        $trimmedEditorNote = (string) ($saved['editor_note'] ?? '');

        $hasAnyContent = ($trimmedEditorNote !== '');
        if (!$hasAnyContent) {
            foreach ($sanitizedChecked as $entry) {
                if (!empty($entry['checked']) || trim((string) ($entry['note'] ?? '')) !== '') {
                    $hasAnyContent = true;
                    break;
                }
            }
        }

        $logged = false;
        if ($hasAnyContent) {
            $checkedJson = json_encode($sanitizedChecked, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            $logged = $this->insertHistoryLogRow(
                $contextId,
                $submissionId,
                $stageId,
                $effectiveRoundId,
                0,
                $targetDecision,
                $cleanEvent,
                $checkedJson,
                $trimmedEditorNote,
                $userId
            );
        }

        $settings = $this->plugin->getEffectiveSettings($contextId);
        $history = $this->getRecordedHistory($contextId, $submissionId, $stageId, $effectiveRoundId, $settings);

        return [
            'ok' => true,
            'logged' => $logged,
            'saved_at' => (string) ($saved['saved_at'] ?? date('c')),
            'review_round_id' => $effectiveRoundId,
            'checked' => $sanitizedChecked,
            'item_editor_names' => $saved['item_editor_names'] ?? [],
            'editor_note' => $trimmedEditorNote,
            'last_updated_by_id' => $saved['last_updated_by_id'] ?? $userId,
            'last_updated_by_name' => $saved['last_updated_by_name'] ?? '',
            'readiness' => $saved['readiness'] ?? [],
            'history' => $history,
            'previous_item_notes' => self::extractPreviousItemNotes($history),
        ];
    }

    /**
     * Link active draft checklist (decision_id = 0) to a newly recorded OJS editorial decision.
     */
    public function linkDraftToRecordedDecision(
        int $contextId,
        int $submissionId,
        int $stageId,
        int $reviewRoundId,
        int $decisionId,
        int $decisionType
    ): void {
        if ($decisionId <= 0) {
            return;
        }

        $effectiveRoundId = ($stageId === ChecklistPresetProvider::STAGE_REVIEW) ? max(0, $reviewRoundId) : 0;
        $draft = $this->findActiveDraft($contextId, $submissionId, $stageId, $effectiveRoundId);
        if (!$draft && $stageId === ChecklistPresetProvider::STAGE_REVIEW && $effectiveRoundId > 0) {
            // Fallback if draft was saved before reviewRoundId was resolved
            $draft = $this->findActiveDraft($contextId, $submissionId, $stageId, 0);
        }
        if (!$draft) {
            return;
        }

        $nowDb = date('Y-m-d H:i:s');
        DB::table(KisiEditorialOfficeMigration::TABLE_NAME)
            ->where('checklist_id', (int) $draft->checklist_id)
            ->update([
                'decision_id' => $decisionId,
                'target_decision' => $decisionType,
                'updated_at' => $nowDb,
            ]);

        $this->insertHistoryLogRow(
            $contextId,
            $submissionId,
            $stageId,
            (int) ($draft->review_round_id ?? $effectiveRoundId),
            $decisionId,
            $decisionType,
            'decision',
            (string) ($draft->checked_items_json ?? '{}'),
            (string) ($draft->editor_note ?? ''),
            (int) ($draft->updated_by_user_id ?? 0)
        );
    }

    private function insertHistoryLogRow(
        int $contextId,
        int $submissionId,
        int $stageId,
        int $reviewRoundId,
        int $decisionId,
        ?int $targetDecision,
        string $eventType,
        string $checkedJson,
        string $editorNote,
        int $userId,
        ?string $createdAtOverride = null
    ): bool {
        try {
            if (!Schema::hasTable(KisiEditorialOfficeMigration::LOG_TABLE_NAME)) {
                return false;
            }

            // Avoid duplicate rapid-click snapshot rows with identical payload within 20 seconds
            $latest = DB::table(KisiEditorialOfficeMigration::LOG_TABLE_NAME)
                ->where('context_id', $contextId)
                ->where('submission_id', $submissionId)
                ->where('stage_id', $stageId)
                ->where('event_type', $eventType)
                ->orderByDesc('log_id')
                ->first();

            if (
                $latest
                && (int) ($latest->decision_id ?? 0) === $decisionId
                && (int) ($latest->created_by_user_id ?? 0) === $userId
                && (string) ($latest->checked_items_json ?? '') === $checkedJson
                && (string) ($latest->editor_note ?? '') === $editorNote
            ) {
                $prevTs = strtotime((string) ($latest->created_at ?? ''));
                if ($prevTs && (time() - $prevTs) <= 20) {
                    return false;
                }
            }

            $createdAt = trim((string) ($createdAtOverride ?? '')) ?: date('Y-m-d H:i:s');
            DB::table(KisiEditorialOfficeMigration::LOG_TABLE_NAME)->insert([
                'context_id' => $contextId,
                'submission_id' => $submissionId,
                'stage_id' => $stageId,
                'review_round_id' => $reviewRoundId,
                'decision_id' => $decisionId,
                'target_decision' => $targetDecision,
                'event_type' => $eventType,
                'checked_items_json' => $checkedJson,
                'editor_note' => $editorNote,
                'created_by_user_id' => $userId,
                'created_at' => $createdAt,
            ]);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Check whether a non-manager user is strictly assigned as an Author on this specific submission
     * (without any editorial stage assignment), preventing authors from viewing internal editorial notes
     * on their own manuscript while allowing all editorial colleagues full shared visibility.
     */
    public static function isUserAuthorOnlyOnSubmission(int $userId, int $submissionId): bool
    {
        if ($userId <= 0 || $submissionId <= 0) {
            return false;
        }
        try {
            if (!Schema::hasTable('stage_assignments') || !Schema::hasTable('user_groups')) {
                return false;
            }
            $roleIds = DB::table('stage_assignments as sa')
                ->join('user_groups as ug', 'ug.user_group_id', '=', 'sa.user_group_id')
                ->where('sa.submission_id', $submissionId)
                ->where('sa.user_id', $userId)
                ->pluck('ug.role_id')
                ->map(static fn ($v): int => (int) $v)
                ->all();

            if (empty($roleIds)) {
                return false;
            }

            $authorRoleId = defined('\PKP\security\Role::ROLE_ID_AUTHOR')
                ? (int) constant('\PKP\security\Role::ROLE_ID_AUTHOR')
                : 65536;
            $editorialRoleIds = [1, 16, 17, 4097];

            $isAuthor = in_array($authorRoleId, $roleIds, true);
            $hasEditorialAssignment = !empty(array_intersect($editorialRoleIds, $roleIds));

            return $isAuthor && !$hasEditorialAssignment;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Check whether a checklist state contains at least one checked box, item note, or summary note.
     *
     * @param array<string, mixed> $checkedMap
     */
    public static function hasMeaningfulChecklistContent(array $checkedMap, string $editorNote): bool
    {
        if (trim($editorNote) !== '') {
            return true;
        }
        foreach ($checkedMap as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            if (!empty($entry['checked']) || trim((string) ($entry['note'] ?? '')) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * Sanitize incoming checklist items while preserving original `updated_by` and `updated_at`
     * on items that were NOT modified by the current editor, so multi-editor collaboration never
     * erases who originally entered a colleague's check or note.
     *
     * @param array<string, mixed>             $incomingCheckedMap
     * @param array<string, mixed>             $existingCheckedMap
     * @param array<int, array<string, mixed>> $stageItems
     * @return array<string, array<string, mixed>>
     */
    public static function mergeCheckedItemsPreservingAuthorship(
        array $incomingCheckedMap,
        array $existingCheckedMap,
        array $stageItems,
        int $currentUserId,
        string $nowIso
    ): array {
        $allowedKeys = [];
        foreach ($stageItems as $it) {
            $allowedKeys[(string) ($it['key'] ?? '')] = true;
        }

        $sanitized = [];
        foreach ($incomingCheckedMap as $k => $entry) {
            $cleanKey = (string) $k;
            if (!isset($allowedKeys[$cleanKey]) || !is_array($entry)) {
                continue;
            }

            $newChecked = !empty($entry['checked']);
            $newNote = mb_substr(trim((string) ($entry['note'] ?? '')), 0, 500, 'UTF-8');

            $prev = (isset($existingCheckedMap[$cleanKey]) && is_array($existingCheckedMap[$cleanKey]))
                ? $existingCheckedMap[$cleanKey]
                : null;

            $prevChecked = $prev !== null ? !empty($prev['checked']) : false;
            $prevNote = $prev !== null ? trim((string) ($prev['note'] ?? '')) : '';
            $prevUpdatedBy = $prev !== null ? (int) ($prev['updated_by'] ?? 0) : 0;
            $prevUpdatedAt = $prev !== null ? trim((string) ($prev['updated_at'] ?? '')) : '';

            $unchangedFromExisting = ($prev !== null && $prevChecked === $newChecked && $prevNote === $newNote);

            $sanitized[$cleanKey] = [
                'checked' => $newChecked,
                'note' => $newNote,
                'updated_by' => ($unchangedFromExisting && $prevUpdatedBy > 0) ? $prevUpdatedBy : $currentUserId,
                'updated_at' => ($unchangedFromExisting && $prevUpdatedAt !== '') ? $prevUpdatedAt : $nowIso,
            ];
        }

        return $sanitized;
    }

    private function findActiveDraft(int $contextId, int $submissionId, int $stageId, int $reviewRoundId)
    {
        return DB::table(KisiEditorialOfficeMigration::TABLE_NAME)
            ->where('context_id', $contextId)
            ->where('submission_id', $submissionId)
            ->where('stage_id', $stageId)
            ->where('review_round_id', $reviewRoundId)
            ->where('decision_id', 0)
            ->first();
    }

    /**
     * Resolve the latest saved checklist state so returning to Submission/Review later
     * (even after editorial decisions converted prior drafts into decision snapshots)
     * never resets to a blank checklist.
     */
    private function findLatestRecordForReload(int $contextId, int $submissionId, int $stageId, int $reviewRoundId)
    {
        $draft = $this->findActiveDraft($contextId, $submissionId, $stageId, $reviewRoundId);
        if ($draft) {
            return $draft;
        }

        if ($stageId === ChecklistPresetProvider::STAGE_REVIEW && $reviewRoundId > 0) {
            $fallbackDraft = $this->findActiveDraft($contextId, $submissionId, $stageId, 0);
            if ($fallbackDraft) {
                return $fallbackDraft;
            }
        }

        $latestForRound = DB::table(KisiEditorialOfficeMigration::TABLE_NAME)
            ->where('context_id', $contextId)
            ->where('submission_id', $submissionId)
            ->where('stage_id', $stageId)
            ->where('review_round_id', $reviewRoundId)
            ->orderByDesc('updated_at')
            ->orderByDesc('checklist_id')
            ->first();
        if ($latestForRound) {
            return $latestForRound;
        }

        if ($stageId === ChecklistPresetProvider::STAGE_REVIEW && $reviewRoundId > 0) {
            return DB::table(KisiEditorialOfficeMigration::TABLE_NAME)
                ->where('context_id', $contextId)
                ->where('submission_id', $submissionId)
                ->where('stage_id', $stageId)
                ->orderByDesc('updated_at')
                ->orderByDesc('checklist_id')
                ->first();
        }

        return null;
    }

    /**
     * Build structured per-item breakdown (title, tier, checked status, note) for a saved checklist snapshot.
     * Pure static helper so it can be unit-tested offline without OJS DB bootstrap.
     *
     * @param array<string, mixed>             $checkedMap
     * @param array<int, array<string, mixed>> $stageItems
     * @return array<string, mixed>
     */
    public static function buildHistoryItemDetails(array $checkedMap, array $stageItems): array
    {
        $items = [];
        $notedItems = [];
        $checkedCount = 0;
        $coreChecked = 0;
        $coreTotal = 0;
        $seenKeys = [];

        foreach ($stageItems as $it) {
            $key = (string) ($it['key'] ?? '');
            if ($key === '') {
                continue;
            }
            $seenKeys[$key] = true;
            $tier = (string) ($it['tier'] ?? ChecklistPresetProvider::TIER_CORE);
            $title = (string) ($it['title'] ?? $key);
            $entry = isset($checkedMap[$key]) && is_array($checkedMap[$key]) ? $checkedMap[$key] : [];
            $isChecked = !empty($entry['checked']);
            $note = trim((string) ($entry['note'] ?? ''));

            if ($tier !== ChecklistPresetProvider::TIER_RECOMMENDED) {
                $coreTotal++;
                if ($isChecked) {
                    $coreChecked++;
                }
            }
            if ($isChecked) {
                $checkedCount++;
            }

            $detail = [
                'key' => $key,
                'title' => $title,
                'tier' => $tier,
                'checked' => $isChecked,
                'note' => $note,
            ];
            $items[] = $detail;
            if ($note !== '') {
                $notedItems[] = $detail;
            }
        }

        // Preserve any archived custom/legacy item keys that still carry notes or checks
        foreach ($checkedMap as $k => $entry) {
            $key = (string) $k;
            if (isset($seenKeys[$key]) || !is_array($entry)) {
                continue;
            }
            $isChecked = !empty($entry['checked']);
            $note = trim((string) ($entry['note'] ?? ''));
            if (!$isChecked && $note === '') {
                continue;
            }
            if ($isChecked) {
                $checkedCount++;
            }
            $detail = [
                'key' => $key,
                'title' => $key,
                'tier' => ChecklistPresetProvider::TIER_CORE,
                'checked' => $isChecked,
                'note' => $note,
            ];
            $items[] = $detail;
            if ($note !== '') {
                $notedItems[] = $detail;
            }
        }

        return [
            'checked_count' => $checkedCount,
            'total_items' => count($items),
            'core_checked' => $coreChecked,
            'core_total' => $coreTotal,
            'noted_count' => count($notedItems),
            'items' => $items,
            'noted_items' => $notedItems,
        ];
    }

    /**
     * Resolve a clear Indonesian editorial label for a history snapshot's event or OJS Decision type.
     */
    public static function resolveDecisionLabel(?int $decisionType, string $eventType = '', ?array $decisionMap = null): string
    {
        if ($decisionType !== null && $decisionType > 0) {
            $map = $decisionMap ?? ChecklistPresetProvider::resolveDecisionConstantsMap();
            $labelsByCode = [
                (int) $map['EXTERNAL_REVIEW'] => 'Keputusan: Kirim ke Review',
                (int) $map['PENDING_REVISIONS'] => 'Keputusan: Minta Revisi',
                (int) $map['RESUBMIT'] => 'Keputusan: Kirim Ulang untuk Review',
                (int) $map['ACCEPT'] => 'Keputusan: Terima Naskah',
                (int) $map['SEND_TO_PRODUCTION'] => 'Keputusan: Kirim ke Produksi',
                (int) $map['DECLINE'] => 'Keputusan: Tolak Naskah',
                (int) $map['INITIAL_DECLINE'] => 'Keputusan: Tolak Awal (Desk Reject)',
                (int) $map['SKIP_EXTERNAL_REVIEW'] => 'Keputusan: Terima & Lewati Review',
                (int) $map['NEW_EXTERNAL_ROUND'] => 'Keputusan: Putaran Review Baru',
            ];
            if (isset($labelsByCode[$decisionType])) {
                return $labelsByCode[$decisionType];
            }
            return 'Keputusan Editorial #' . $decisionType;
        }

        if ($eventType === 'sent_to_author') {
            return 'Dikirim ke Penulis (Discussion)';
        }
        if ($eventType === 'editor_handover') {
            return 'Pemeriksaan Editor Sebelumnya';
        }
        if ($eventType === 'stage_draft') {
            return 'Ceklist Tahap/Putaran Sebelumnya';
        }
        if ($eventType === 'decision') {
            return 'Keputusan Editorial';
        }
        return 'Riwayat Ceklist Tersimpan';
    }

    /**
     * Extract the most recent historical note per checklist item key (from newest-first history entries)
     * so each checklist item card can display what was previously flagged right inline.
     *
     * @param array<int, array<string, mixed>> $history
     * @return array<string, array<string, mixed>>
     */
    public static function extractPreviousItemNotes(array $history): array
    {
        $out = [];
        foreach ($history as $h) {
            $noted = isset($h['noted_items']) && is_array($h['noted_items']) ? $h['noted_items'] : [];
            foreach ($noted as $it) {
                $key = (string) ($it['key'] ?? '');
                $note = trim((string) ($it['note'] ?? ''));
                if ($key === '' || $note === '' || isset($out[$key])) {
                    continue;
                }
                $out[$key] = [
                    'note' => $note,
                    'checked' => !empty($it['checked']),
                    'stage_label' => (string) ($h['stage_label'] ?? ''),
                    'event_label' => (string) ($h['event_label'] ?? ''),
                    'editor_id' => (int) ($h['editor_id'] ?? 0),
                    'editor_name' => (string) ($h['editor_name'] ?? ''),
                    'updated_at' => (string) ($h['updated_at'] ?? ''),
                ];
            }
        }
        return $out;
    }

    /**
     * Fetch comprehensive previous checklist snapshots across Submission & Review stages for this submission:
     * combines permanent snapshot logs (`kisi_editorial_checklist_logs`), decision-linked snapshots,
     * and earlier-stage/earlier-round saved checklists so editors always see prior flagged items directly.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getRecordedHistory(
        int $contextId,
        int $submissionId,
        int $activeStageId,
        int $activeRoundId = 0,
        array $settings = []
    ): array {
        if (empty($settings)) {
            $settings = $this->plugin->getEffectiveSettings($contextId);
        }
        $itemsByStage = [
            ChecklistPresetProvider::STAGE_SUBMISSION => ChecklistPresetProvider::getItemsForStage(ChecklistPresetProvider::STAGE_SUBMISSION, $settings),
            ChecklistPresetProvider::STAGE_REVIEW => ChecklistPresetProvider::getItemsForStage(ChecklistPresetProvider::STAGE_REVIEW, $settings),
        ];

        $rawEntries = [];
        $loggedDecisionIds = [];
        $userIds = [];
        $roundIds = [];

        // 1. Permanent snapshot logs (sent_to_author, editor_handover, manual_snapshot, decision)
        // Shared across ALL editors assigned to the journal/submission (no per-user filtering)
        try {
            if (Schema::hasTable(KisiEditorialOfficeMigration::LOG_TABLE_NAME)) {
                $logRows = DB::table(KisiEditorialOfficeMigration::LOG_TABLE_NAME)
                    ->where('context_id', $contextId)
                    ->where('submission_id', $submissionId)
                    ->orderByDesc('log_id')
                    ->limit(25)
                    ->get();

                foreach ($logRows as $lr) {
                    $decId = (int) ($lr->decision_id ?? 0);
                    if ($decId > 0) {
                        $loggedDecisionIds[$decId] = true;
                    }
                    $uid = (int) ($lr->created_by_user_id ?? 0);
                    if ($uid > 0) {
                        $userIds[$uid] = true;
                    }
                    $rid = (int) ($lr->review_round_id ?? 0);
                    if ($rid > 0) {
                        $roundIds[$rid] = true;
                    }
                    $rawEntries[] = [
                        'id' => 'log_' . (int) $lr->log_id,
                        'sort_ts' => strtotime((string) ($lr->created_at ?? '')) ?: 0,
                        'sort_seq' => (int) $lr->log_id,
                        'source' => 'log',
                        'event_type' => (string) ($lr->event_type ?? 'manual_snapshot'),
                        'stage_id' => (int) ($lr->stage_id ?? ChecklistPresetProvider::STAGE_SUBMISSION),
                        'review_round_id' => $rid,
                        'decision_id' => $decId,
                        'target_decision' => $lr->target_decision !== null ? (int) $lr->target_decision : null,
                        'checked_items_json' => (string) ($lr->checked_items_json ?? ''),
                        'editor_note' => (string) ($lr->editor_note ?? ''),
                        'user_id' => $uid,
                        'updated_at' => (string) ($lr->created_at ?? ''),
                    ];
                }
            }
        } catch (\Throwable $e) {
            // Gracefully fall back to main checklist table if log table is unavailable
        }

        // 2. Decision-linked snapshots & prior-stage / prior-round drafts from main table (supports all existing data!)
        $tableRows = DB::table(KisiEditorialOfficeMigration::TABLE_NAME)
            ->where('context_id', $contextId)
            ->where('submission_id', $submissionId)
            ->orderByDesc('updated_at')
            ->orderByDesc('checklist_id')
            ->limit(20)
            ->get();

        foreach ($tableRows as $r) {
            $decId = (int) ($r->decision_id ?? 0);
            $rStage = (int) ($r->stage_id ?? ChecklistPresetProvider::STAGE_SUBMISSION);
            $rRound = (int) ($r->review_round_id ?? 0);

            if ($decId > 0 && isset($loggedDecisionIds[$decId])) {
                continue;
            }
            // Skip the currently active editable draft of the active stage+round (already displayed in the main form)
            $isCurrentActiveDraft = ($decId === 0)
                && ($rStage === $activeStageId)
                && ($rStage !== ChecklistPresetProvider::STAGE_REVIEW || $rRound === $activeRoundId || ($activeRoundId > 0 && $rRound === 0));
            if ($isCurrentActiveDraft) {
                continue;
            }

            $uid = (int) ($r->updated_by_user_id ?? 0);
            if ($uid > 0) {
                $userIds[$uid] = true;
            }
            if ($rRound > 0) {
                $roundIds[$rRound] = true;
            }

            $rawEntries[] = [
                'id' => 'chk_' . (int) $r->checklist_id,
                'sort_ts' => strtotime((string) ($r->updated_at ?? '')) ?: 0,
                'sort_seq' => (int) $r->checklist_id,
                'source' => $decId > 0 ? 'decision' : 'stage_draft',
                'event_type' => $decId > 0 ? 'decision' : 'stage_draft',
                'stage_id' => $rStage,
                'review_round_id' => $rRound,
                'decision_id' => $decId,
                'target_decision' => $r->target_decision !== null ? (int) $r->target_decision : null,
                'checked_items_json' => (string) ($r->checked_items_json ?? ''),
                'editor_note' => (string) ($r->editor_note ?? ''),
                'user_id' => $uid,
                'updated_at' => (string) ($r->updated_at ?? ''),
            ];
        }

        usort($rawEntries, static function (array $a, array $b): int {
            if ($b['sort_ts'] !== $a['sort_ts']) {
                return $b['sort_ts'] <=> $a['sort_ts'];
            }
            return $b['sort_seq'] <=> $a['sort_seq'];
        });

        $editorNames = $this->resolveUserDisplayNames(array_keys($userIds));
        $roundNumbers = $this->resolveReviewRoundNumbers(array_keys($roundIds));
        $decisionMap = ChecklistPresetProvider::resolveDecisionConstantsMap();

        $out = [];
        foreach ($rawEntries as $entry) {
            $decoded = json_decode((string) $entry['checked_items_json'], true);
            $checkedMap = is_array($decoded) ? $decoded : [];
            $stgId = (int) $entry['stage_id'];
            $stgItems = $itemsByStage[$stgId] ?? $itemsByStage[ChecklistPresetProvider::STAGE_SUBMISSION];
            $details = self::buildHistoryItemDetails($checkedMap, $stgItems);
            $noteStr = trim((string) $entry['editor_note']);

            // Skip completely empty prior-stage drafts that have zero checks and zero notes
            if ($entry['source'] === 'stage_draft' && $details['checked_count'] === 0 && $details['noted_count'] === 0 && $noteStr === '') {
                continue;
            }

            $rRoundId = (int) $entry['review_round_id'];
            $roundNum = $roundNumbers[$rRoundId] ?? 0;
            $stageLabel = ($stgId === ChecklistPresetProvider::STAGE_REVIEW)
                ? ('Step Review' . ($roundNum > 0 ? (' · Putaran ' . $roundNum) : ''))
                : 'Step Submission';

            $entryUserId = (int) $entry['user_id'];
            $resolvedEditorName = $entryUserId > 0
                ? ($editorNames[$entryUserId] ?? ('Editor #' . $entryUserId))
                : '';

            $out[] = [
                'id' => (string) $entry['id'],
                'source' => (string) $entry['source'],
                'event_type' => (string) $entry['event_type'],
                'event_label' => self::resolveDecisionLabel($entry['target_decision'], (string) $entry['event_type'], $decisionMap),
                'stage_id' => $stgId,
                'stage_label' => $stageLabel,
                'review_round_id' => $rRoundId,
                'review_round_number' => $roundNum,
                'decision_id' => (int) $entry['decision_id'],
                'target_decision' => $entry['target_decision'],
                'editor_id' => $entryUserId,
                'editor_name' => $resolvedEditorName,
                'checked_count' => $details['checked_count'],
                'total_items' => $details['total_items'],
                'core_checked' => $details['core_checked'],
                'core_total' => $details['core_total'],
                'noted_count' => $details['noted_count'],
                'items' => $details['items'],
                'noted_items' => $details['noted_items'],
                'editor_note' => $noteStr,
                'updated_at' => (string) $entry['updated_at'],
            ];

            if (count($out) >= 20) {
                break;
            }
        }

        return $out;
    }

    /**
     * @param array<int, int> $userIds
     * @return array<int, string>
     */
    private function resolveUserDisplayNames(array $userIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), static fn (int $id): bool => $id > 0)));
        if (empty($ids)) {
            return [];
        }
        $names = [];
        try {
            if (Schema::hasTable('user_settings')) {
                $rows = DB::table('user_settings')
                    ->whereIn('user_id', $ids)
                    ->whereIn('setting_name', ['preferredPublicName', 'givenName', 'familyName'])
                    ->get();
                $parts = [];
                foreach ($rows as $row) {
                    $uid = (int) ($row->user_id ?? 0);
                    $sn = (string) ($row->setting_name ?? '');
                    $sv = trim((string) ($row->setting_value ?? ''));
                    if ($uid > 0 && $sv !== '' && empty($parts[$uid][$sn])) {
                        $parts[$uid][$sn] = $sv;
                    }
                }
                foreach ($parts as $uid => $p) {
                    $pref = trim((string) ($p['preferredPublicName'] ?? ''));
                    $full = $pref !== ''
                        ? $pref
                        : trim(((string) ($p['givenName'] ?? '')) . ' ' . ((string) ($p['familyName'] ?? '')));
                    if ($full !== '') {
                        $names[$uid] = $full;
                    }
                }
            }
            $missing = array_diff($ids, array_keys($names));
            if (!empty($missing) && Schema::hasTable('users')) {
                $uRows = DB::table('users')->whereIn('user_id', $missing)->select(['user_id', 'username'])->get();
                foreach ($uRows as $ur) {
                    $uid = (int) ($ur->user_id ?? 0);
                    $un = trim((string) ($ur->username ?? ''));
                    if ($uid > 0 && $un !== '') {
                        $names[$uid] = $un;
                    }
                }
            }
        } catch (\Throwable $e) {
            // Non-fatal
        }
        return $names;
    }

    /**
     * @param array<int, int> $roundIds
     * @return array<int, int>
     */
    private function resolveReviewRoundNumbers(array $roundIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $roundIds), static fn (int $id): bool => $id > 0)));
        if (empty($ids)) {
            return [];
        }
        $out = [];
        try {
            if (Schema::hasTable('review_rounds')) {
                $rows = DB::table('review_rounds')
                    ->whereIn('review_round_id', $ids)
                    ->select(['review_round_id', 'round'])
                    ->get();
                foreach ($rows as $row) {
                    $out[(int) $row->review_round_id] = (int) ($row->round ?? 0);
                }
            }
        } catch (\Throwable $e) {
            // Non-fatal
        }
        return $out;
    }

    /**
     * Constant-time CSRF validation helper accepting form/query vars, X-Csrf-Token header, or JSON payload token.
     *
     * @param array<int, string> $candidates
     */
    public static function matchesCsrfToken(string $sessionToken, array $candidates): bool
    {
        $cleanSession = trim($sessionToken);
        if ($cleanSession === '') {
            return false;
        }
        foreach ($candidates as $candidate) {
            $cleanCandidate = trim((string) $candidate);
            if ($cleanCandidate !== '' && hash_equals($cleanSession, $cleanCandidate)) {
                return true;
            }
        }
        return false;
    }
}
