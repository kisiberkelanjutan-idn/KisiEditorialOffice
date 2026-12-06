<?php

namespace APP\plugins\generic\kisiEditorialOffice\classes;

use APP\plugins\generic\kisiEditorialOffice\classes\migration\KisiEditorialOfficeMigration;
use APP\plugins\generic\kisiEditorialOffice\KisiEditorialOfficePlugin;
use Illuminate\Support\Facades\DB;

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
        ?int $decisionType = null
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

        if ($draft) {
            $decoded = json_decode((string) ($draft->checked_items_json ?? ''), true);
            if (is_array($decoded)) {
                $checkedMap = $decoded;
            }
            $editorNote = (string) ($draft->editor_note ?? '');
            $updatedAt = (string) ($draft->updated_at ?? '');
        }

        $readiness = ChecklistPresetProvider::evaluateReadiness(
            $stageItems,
            $checkedMap,
            $decisionType,
            (string) $settings['enforcementMode']
        );

        $history = $this->getRecordedHistory($contextId, $submissionId, $stageId);

        return [
            'ok' => true,
            'submission_id' => $submissionId,
            'stage_id' => $stageId,
            'review_round_id' => $effectiveRoundId,
            'stage_enabled' => ($stageId === ChecklistPresetProvider::STAGE_SUBMISSION)
                ? (bool) $settings['enableSubmissionStage']
                : (bool) $settings['enableReviewStage'],
            'enforcement_mode' => $settings['enforcementMode'],
            'items' => $stageItems,
            'checked' => $checkedMap,
            'editor_note' => $editorNote,
            'updated_at' => $updatedAt,
            'auto_check' => $autoCheck,
            'readiness' => $readiness,
            'history' => $history,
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

        $sanitizedChecked = [];
        $allowedKeys = [];
        foreach ($stageItems as $it) {
            $allowedKeys[(string) $it['key']] = true;
        }
        $nowIso = date('c');
        foreach ($checkedMap as $k => $entry) {
            $cleanKey = (string) $k;
            if (!isset($allowedKeys[$cleanKey]) || !is_array($entry)) {
                continue;
            }
            $sanitizedChecked[$cleanKey] = [
                'checked' => !empty($entry['checked']),
                'note' => mb_substr(trim((string) ($entry['note'] ?? '')), 0, 500, 'UTF-8'),
                'updated_by' => $userId,
                'updated_at' => trim((string) ($entry['updated_at'] ?? '')) ?: $nowIso,
            ];
        }

        $checkedJson = json_encode($sanitizedChecked, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $autoJson = json_encode($autoCheck, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
        $trimmedEditorNote = mb_substr(trim($editorNote), 0, 15000, 'UTF-8');
        $nowDb = date('Y-m-d H:i:s');

        $existing = $this->findActiveDraft($contextId, $submissionId, $stageId, $effectiveRoundId);
        if (!$existing && $stageId === ChecklistPresetProvider::STAGE_REVIEW && $effectiveRoundId > 0) {
            $legacyRoundZeroDraft = $this->findActiveDraft($contextId, $submissionId, $stageId, 0);
            if ($legacyRoundZeroDraft) {
                $existing = $legacyRoundZeroDraft;
            }
        }
        if ($existing) {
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

        return [
            'ok' => true,
            'saved_at' => $nowIso,
            'review_round_id' => $effectiveRoundId,
            'checked' => $sanitizedChecked,
            'editor_note' => $trimmedEditorNote,
            'readiness' => $readiness,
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

        DB::table(KisiEditorialOfficeMigration::TABLE_NAME)
            ->where('checklist_id', (int) $draft->checklist_id)
            ->update([
                'decision_id' => $decisionId,
                'target_decision' => $decisionType,
                'updated_at' => date('Y-m-d H:i:s'),
            ]);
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
     * Fetch previously recorded checklist snapshots linked to decisions for this submission & stage.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getRecordedHistory(int $contextId, int $submissionId, int $stageId): array
    {
        $rows = DB::table(KisiEditorialOfficeMigration::TABLE_NAME)
            ->where('context_id', $contextId)
            ->where('submission_id', $submissionId)
            ->where('stage_id', $stageId)
            ->where('decision_id', '>', 0)
            ->orderByDesc('checklist_id')
            ->limit(5)
            ->get();

        $out = [];
        foreach ($rows as $r) {
            $checked = json_decode((string) ($r->checked_items_json ?? ''), true);
            $checkedCount = 0;
            if (is_array($checked)) {
                foreach ($checked as $entry) {
                    if (!empty($entry['checked'])) {
                        $checkedCount++;
                    }
                }
            }
            $out[] = [
                'decision_id' => (int) $r->decision_id,
                'target_decision' => $r->target_decision !== null ? (int) $r->target_decision : null,
                'review_round_id' => (int) $r->review_round_id,
                'checked_count' => $checkedCount,
                'editor_note' => (string) ($r->editor_note ?? ''),
                'updated_at' => (string) ($r->updated_at ?? ''),
            ];
        }

        return $out;
    }
}
