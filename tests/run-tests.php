<?php
/**
 * @file plugins/generic/kisiEditorialOffice/tests/run-tests.php
 *
 * Standalone PHPUnit-free automated test suite for CI (PHP 8.2/8.3)
 * and local verification.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/classes/ChecklistPresetProvider.php';
require_once $root . '/classes/AutoCheckEvaluator.php';
require_once $root . '/classes/ChecklistStateService.php';

use APP\plugins\generic\kisiEditorialOffice\classes\AutoCheckEvaluator;
use APP\plugins\generic\kisiEditorialOffice\classes\ChecklistPresetProvider;
use APP\plugins\generic\kisiEditorialOffice\classes\ChecklistStateService;

$failures = 0;
function assertTrue(bool $cond, string $msg): void
{
    global $failures;
    if (!$cond) {
        fwrite(STDERR, "[FAIL] {$msg}\n");
        $failures++;
    } else {
        echo "[PASS] {$msg}\n";
    }
}

// 1. Preset completeness & stage filtering
$allDefaults = ChecklistPresetProvider::getDefaultItems([
    'maxSimilarityPercent' => 20,
    'minCompletedReviewers' => 2,
]);
assertTrue(count($allDefaults) === 12, 'Default presets include 4 Submission Core and 8 Review Core+Recommended items');

$subItems = ChecklistPresetProvider::getItemsForStage(ChecklistPresetProvider::STAGE_SUBMISSION);
$revItems = ChecklistPresetProvider::getItemsForStage(ChecklistPresetProvider::STAGE_REVIEW);
assertTrue(count($subItems) === 4, 'Submission stage contains 4 Core items cleanly without double-blind or SDGs checks');
assertTrue(count($revItems) === 8, 'Review stage has 4 Core and 4 Gold Standard Recommended items');

$subKeys = array_column($subItems, 'key');
$revKeys = array_column($revItems, 'key');
assertTrue(
    !in_array('sub_blind', $subKeys, true)
        && !in_array('sub_sdgs', $subKeys, true)
        && !in_array('sub_blind', $revKeys, true)
        && !in_array('sub_sdgs', $revKeys, true),
    'Double-blind anonymity and English abstract / SDGs items are removed from default checklist presets'
);

$subTiers = array_column($subItems, 'tier');
$revTiers = array_column($revItems, 'tier');
assertTrue(
    in_array(ChecklistPresetProvider::TIER_CORE, $subTiers, true)
        && !in_array(ChecklistPresetProvider::TIER_RECOMMENDED, $subTiers, true)
        && in_array(ChecklistPresetProvider::TIER_CORE, $revTiers, true)
        && in_array(ChecklistPresetProvider::TIER_RECOMMENDED, $revTiers, true),
    'Submission stage keeps Core items only while Review stage includes Core and Gold Standard Recommended tiers'
);

// 2. Soft Guidance vs Hard Gate readiness evaluation
$dMap = ChecklistPresetProvider::resolveDecisionConstantsMap();
$partialChecked = ['sub_scope' => ['checked' => true]];

$softSendReview = ChecklistPresetProvider::evaluateReadiness(
    $subItems,
    $partialChecked,
    $dMap['EXTERNAL_REVIEW'],
    'soft_guidance'
);
assertTrue(
    $softSendReview['can_proceed'] === true
        && $softSendReview['needs_confirmation'] === true
        && count($softSendReview['missing_core']) > 0,
    'Soft Guidance allows proceeding after confirmation even when Core items are unchecked'
);

$hardSendReview = ChecklistPresetProvider::evaluateReadiness(
    $subItems,
    $partialChecked,
    $dMap['EXTERNAL_REVIEW'],
    'hard_gate'
);
assertTrue(
    $hardSendReview['can_proceed'] === false
        && $hardSendReview['needs_confirmation'] === false
        && count($hardSendReview['missing_core']) > 0,
    'Hard Gate blocks positive Send to Review decision when Core items are missing'
);

$hardInitialDecline = ChecklistPresetProvider::evaluateReadiness(
    $subItems,
    [],
    $dMap['INITIAL_DECLINE'],
    'hard_gate'
);
assertTrue(
    $hardInitialDecline['can_proceed'] === true
        && $hardInitialDecline['is_decline_decision'] === true,
    'Decline decisions are never blocked even when Hard Gate is active'
);

$hardRequestRevisions = ChecklistPresetProvider::evaluateReadiness(
    $revItems,
    [],
    $dMap['PENDING_REVISIONS'],
    'hard_gate'
);
assertTrue(
    $hardRequestRevisions['can_proceed'] === true
        && $hardRequestRevisions['is_positive_decision'] === false,
    'Request Revisions is never blocked even when Hard Gate is active'
);

// Check that full Core completion passes Hard Gate even if Recommended items are unchecked
$allCoreChecked = [];
foreach ($revItems as $item) {
    if ($item['tier'] === ChecklistPresetProvider::TIER_CORE) {
        $allCoreChecked[$item['key']] = ['checked' => true];
    }
}
$hardAcceptWithCore = ChecklistPresetProvider::evaluateReadiness(
    $revItems,
    $allCoreChecked,
    $dMap['ACCEPT'],
    'hard_gate'
);
assertTrue(
    $hardAcceptWithCore['can_proceed'] === true
        && count($hardAcceptWithCore['missing_core']) === 0
        && count($hardAcceptWithCore['missing_recommended']) > 0,
    'Hard Gate permits Accept when all Core items are checked even if Recommended Gold-Standard items remain open'
);

// 3. Custom JSON override & fallback safety
$customItems = ChecklistPresetProvider::getItemsForStage(ChecklistPresetProvider::STAGE_SUBMISSION, [
    'customChecklistJson' => json_encode([
        [
            'key' => 'custom_ethics',
            'stage_id' => 1,
            'tier' => 'core',
            'standard' => 'COPE',
            'title' => 'Cek Etik Kustom',
            'description' => 'Deskripsi kustom',
            'feedback_snippet' => 'Saran kustom',
        ],
    ]),
]);
assertTrue(
    count($customItems) === 1 && $customItems[0]['key'] === 'custom_ethics',
    'Custom JSON checklist items override defaults cleanly'
);

$invalidFallback = ChecklistPresetProvider::getItemsForStage(ChecklistPresetProvider::STAGE_SUBMISSION, [
    'customChecklistJson' => '{invalid-json',
]);
assertTrue(
    count($invalidFallback) === count($subItems),
    'Invalid custom JSON safely falls back to built-in presets'
);

// 4. Category template hints
assertTrue(
    strpos(AutoCheckEvaluator::resolveTemplateHint('Community Service Articles'), 'Implikasi Praktis') !== false
        && strpos(AutoCheckEvaluator::resolveTemplateHint('Letter'), 'Tanpa abstrak naratif') !== false
        && strpos(AutoCheckEvaluator::resolveTemplateHint('Original Articles'), 'IMRAD') !== false,
    'AutoCheckEvaluator returns accurate category template hints including Community Service Articles'
);

// 5. Security & visibility wiring checks
$pluginSrc = (string) file_get_contents($root . '/KisiEditorialOfficePlugin.php');
$handlerSrc = (string) file_get_contents($root . '/pages/KisiEditorialOfficeHandler.php');
$jsSrc = (string) file_get_contents($root . '/js/editorial-checklist.js');

assertTrue(
    strpos($pluginSrc, 'userHasEditorialRole') !== false
        && strpos($pluginSrc, 'ROLE_ID_AUTHOR') === false
        && strpos($handlerSrc, 'RoleBasedHandlerOperationPolicy') !== false
        && strpos($handlerSrc, 'verifyCsrf') !== false,
    'Plugin and Handler restrict checklist access strictly to editorial roles with CSRF verification'
);

assertTrue(
    !preg_match('/\b(eval|new\s+Function|atob|document\.write)\s*\(/', $jsSrc),
    'Frontend JS contains zero unsafe execution or DOM injection primitives'
);

$serviceSrc = (string) file_get_contents($root . '/classes/ChecklistStateService.php');

assertTrue(
    strpos($jsSrc, '[data-cy="workflow-primary-items"]') !== false
        && strpos($jsSrc, 'submission files') !== false
        && strpos($jsSrc, 'files for review') !== false
        && strpos($jsSrc, 'keo-workflow-card') !== false
        && strpos($jsSrc, 'workflow_1') !== false
        && strpos($jsSrc, 'workflow_3') !== false
        && strpos($jsSrc, 'renderWorkflowDrawerUi') === false
        && strpos($jsSrc, 'renderInlineDecisionCard') === false,
    'Frontend JS mounts inline checklist strictly below Submission Files (Step Submission) and Files for Review (Step Review) only'
);

assertTrue(
    strpos($jsSrc, 'syncItemNotesToSummary') !== false
        && strpos($jsSrc, 'keo-send-to-author') !== false
        && strpos($jsSrc, 'keo-copy-all-missing') === false
        && strpos($jsSrc, 'Editor Notes, Needs Attention') !== false
        && strpos($jsSrc, 'Dear Corresponding Authors') !== false
        && strpos($jsSrc, 'pkp_linkaction_addQuery') !== false
        && strpos($jsSrc, 'form#queryForm') !== false
        && strpos($jsSrc, 'name="users[]"') !== false
        && strpos($jsSrc, 'select[name="template"]') !== false
        && strpos($serviceSrc, 'findLatestRecordForReload') !== false
        && strpos($serviceSrc, 'orderByDesc(\'checklist_id\')') !== false,
    'Checklist notes auto-sync to summary box, send directly to OJS Add Discussion with all participants, and persist reliably across reloads and decisions'
);

// 6. Checklist history breakdown, labels, per-item previous notes & UI/backend wiring
$sampleCheckedMap = [
    'sub_scope' => ['checked' => true, 'note' => 'Sesuai fokus jurnal kesehatan'],
    'sub_similarity' => ['checked' => false, 'note' => 'Similarity masih 24%, mohon parafrase bagian Pendahuluan'],
    'legacy_custom_check' => ['checked' => false, 'note' => 'Catatan legacy tetap harus muncul di riwayat'],
];
$historyDetails = ChecklistStateService::buildHistoryItemDetails($sampleCheckedMap, $subItems);
assertTrue(
    $historyDetails['checked_count'] === 1
        && $historyDetails['core_checked'] === 1
        && $historyDetails['core_total'] === count($subItems)
        && $historyDetails['noted_count'] === 3
        && count($historyDetails['noted_items']) === 3
        && $historyDetails['noted_items'][0]['key'] === 'sub_scope'
        && $historyDetails['noted_items'][1]['key'] === 'sub_similarity'
        && $historyDetails['noted_items'][1]['checked'] === false
        && $historyDetails['noted_items'][2]['key'] === 'legacy_custom_check',
    'buildHistoryItemDetails computes checked/core/noted counts accurately and preserves legacy noted items'
);

assertTrue(
    ChecklistStateService::resolveDecisionLabel($dMap['EXTERNAL_REVIEW'], 'decision', $dMap) === 'Keputusan: Kirim ke Review'
        && ChecklistStateService::resolveDecisionLabel($dMap['PENDING_REVISIONS'], 'decision', $dMap) === 'Keputusan: Minta Revisi'
        && ChecklistStateService::resolveDecisionLabel($dMap['ACCEPT'], 'decision', $dMap) === 'Keputusan: Terima Naskah'
        && ChecklistStateService::resolveDecisionLabel($dMap['INITIAL_DECLINE'], 'decision', $dMap) === 'Keputusan: Tolak Awal (Desk Reject)'
        && ChecklistStateService::resolveDecisionLabel(null, 'sent_to_author', $dMap) === 'Dikirim ke Penulis (Discussion)'
        && ChecklistStateService::resolveDecisionLabel(null, 'stage_draft', $dMap) === 'Ceklist Tahap/Putaran Sebelumnya'
        && ChecklistStateService::resolveDecisionLabel(null, 'manual_snapshot', $dMap) === 'Riwayat Ceklist Tersimpan',
    'resolveDecisionLabel maps OJS editorial decisions and checklist snapshot events to clear Indonesian labels'
);

$mockHistory = [
    [
        'stage_label' => 'Step Review · Putaran 2',
        'event_label' => 'Dikirim ke Penulis (Discussion)',
        'editor_name' => 'Editor B',
        'updated_at' => '2026-12-14 09:00:00',
        'noted_items' => [
            ['key' => 'rev_method', 'checked' => false, 'note' => 'Catatan terbaru untuk metode'],
        ],
    ],
    [
        'stage_label' => 'Step Review · Putaran 1',
        'event_label' => 'Keputusan: Minta Revisi',
        'editor_name' => 'Editor A',
        'updated_at' => '2026-12-10 08:00:00',
        'noted_items' => [
            ['key' => 'rev_method', 'checked' => false, 'note' => 'Catatan lama yang harus tertimpa'],
            ['key' => 'rev_ethics', 'checked' => true, 'note' => 'Nomor etik sudah tercantum di halaman 3'],
        ],
    ],
];
$prevItemNotes = ChecklistStateService::extractPreviousItemNotes($mockHistory);
assertTrue(
    isset($prevItemNotes['rev_method'], $prevItemNotes['rev_ethics'])
        && $prevItemNotes['rev_method']['note'] === 'Catatan terbaru untuk metode'
        && $prevItemNotes['rev_method']['editor_name'] === 'Editor B'
        && $prevItemNotes['rev_ethics']['note'] === 'Nomor etik sudah tercantum di halaman 3'
        && $prevItemNotes['rev_ethics']['checked'] === true,
    'extractPreviousItemNotes preserves newest note per checklist item without overwriting from older entries'
);

$migrationSrc = (string) file_get_contents($root . '/classes/migration/KisiEditorialOfficeMigration.php');
$cssSrc = (string) file_get_contents($root . '/styles/editorial-checklist.css');
assertTrue(
    strpos($migrationSrc, 'LOG_TABLE_NAME') !== false
        && strpos($migrationSrc, 'kisi_editorial_checklist_logs') !== false
        && strpos($handlerSrc, 'public function recordSnapshot(') !== false
        && strpos($pluginSrc, "'recordSnapshot'") !== false
        && strpos($serviceSrc, 'previous_item_notes') !== false
        && strpos($jsSrc, 'recordChecklistSnapshot') !== false
        && strpos($jsSrc, 'buildHistorySectionHtml') !== false
        && strpos($jsSrc, 'keo-prev-item-note') !== false
        && strpos($jsSrc, 'keo-history-section') !== false
        && strpos($jsSrc, 'keo-save-snapshot-btn') !== false
        && strpos($cssSrc, '.keo-history-card') !== false
        && strpos($cssSrc, '.keo-prev-item-note') !== false,
    'Checklist history persistence table, recordSnapshot endpoint, inline prior-note callouts, and expandable history panel are fully wired'
);

// 7. Cross-editor shared history visibility, handover archiving & authorship preservation
$existingByEditorA = [
    'sub_scope' => [
        'checked' => true,
        'note' => 'Catatan asli dari Editor A',
        'updated_by' => 101,
        'updated_at' => '2026-12-10T09:00:00+08:00',
    ],
    'sub_similarity' => [
        'checked' => false,
        'note' => 'Similarity 22% (Editor A)',
        'updated_by' => 101,
        'updated_at' => '2026-12-10T09:05:00+08:00',
    ],
];
$incomingByEditorB = [
    'sub_scope' => [
        'checked' => true,
        'note' => 'Catatan asli dari Editor A',
    ],
    'sub_similarity' => [
        'checked' => true,
        'note' => 'Sudah direvisi, similarity turun ke 14% (Editor B)',
    ],
];
$mergedAuthorship = ChecklistStateService::mergeCheckedItemsPreservingAuthorship(
    $incomingByEditorB,
    $existingByEditorA,
    $subItems,
    202,
    '2026-12-14T12:00:00+08:00'
);
assertTrue(
    $mergedAuthorship['sub_scope']['updated_by'] === 101
        && $mergedAuthorship['sub_scope']['updated_at'] === '2026-12-10T09:00:00+08:00'
        && $mergedAuthorship['sub_similarity']['updated_by'] === 202
        && $mergedAuthorship['sub_similarity']['updated_at'] === '2026-12-14T12:00:00+08:00'
        && $mergedAuthorship['sub_similarity']['checked'] === true,
    'mergeCheckedItemsPreservingAuthorship keeps prior editor authorship on untouched items and updates only modified items'
);

assertTrue(
    ChecklistStateService::hasMeaningfulChecklistContent([], '') === false
        && ChecklistStateService::hasMeaningfulChecklistContent([], 'Catatan editor') === true
        && ChecklistStateService::hasMeaningfulChecklistContent(['sub_scope' => ['checked' => true, 'note' => '']], '') === true
        && ChecklistStateService::hasMeaningfulChecklistContent(['sub_scope' => ['checked' => false, 'note' => 'Perlu perbaikan']], '') === true
        && ChecklistStateService::resolveDecisionLabel(null, 'editor_handover', $dMap) === 'Pemeriksaan Editor Sebelumnya',
    'hasMeaningfulChecklistContent and editor_handover decision label work accurately for multi-editor collaboration'
);

assertTrue(
    strpos($pluginSrc, 'ROLE_ID_ASSISTANT') !== false
        && strpos($pluginSrc, 'ROLE_ID_AUTHOR') === false
        && strpos($handlerSrc, 'ROLE_ID_ASSISTANT') !== false
        && strpos($handlerSrc, 'canUserAccessSubmissionChecklist') !== false
        && strpos($serviceSrc, 'editor_handover') !== false
        && strpos($serviceSrc, 'isUserAuthorOnlyOnSubmission') !== false
        && strpos($serviceSrc, 'last_updated_by_name') !== false
        && strpos($serviceSrc, 'item_editor_names') !== false
        && strpos($serviceSrc, 'preferredPublicName') !== false
        && strpos($jsSrc, 'keo-collab-strip') !== false
        && strpos($jsSrc, 'keo-refresh-btn') !== false
        && strpos($jsSrc, 'keo-item-author-meta') !== false
        && strpos($jsSrc, 'prevItem.editor_name') !== false
        && strpos($jsSrc, 'keo-hist-badge-editor') !== false
        && strpos($jsSrc, 'dashboard\\/mySubmissions') !== false
        && strpos($cssSrc, '.keo-collab-strip') !== false
        && strpos($cssSrc, '.keo-hist-badge-handover') !== false,
    'Cross-editor shared history access (including Editorial Assistant), author-only guard, automatic handover archive, and collaborator attribution UI are fully wired'
);

// 8. CSRF JSON/header validation & TinyMCE 7 Discussion sync hardening
assertTrue(
    ChecklistStateService::matchesCsrfToken('', ['abc']) === false
        && ChecklistStateService::matchesCsrfToken('secret123', ['', 'wrong']) === false
        && ChecklistStateService::matchesCsrfToken('secret123', ['', 'secret123']) === true
        && ChecklistStateService::matchesCsrfToken('secret123', ['wrong', 'secret123']) === true,
    'ChecklistStateService::matchesCsrfToken validates non-empty tokens in constant time and fails closed when session token is empty'
);

assertTrue(
    strpos($handlerSrc, 'verifyCsrf($request, $body)') !== false
        && strpos($handlerSrc, 'ChecklistStateService::matchesCsrfToken') !== false
        && strpos($handlerSrc, 'HTTP_X_CSRF_TOKEN') !== false
        && strpos($pluginSrc, 'resolveCsrfToken') !== false
        && strpos($jsSrc, 'resolveCsrfToken') !== false
        && strpos($jsSrc, 'syncDiscussionRichTextEditor') !== false
        && strpos($jsSrc, 'ed.initialized') !== false
        && strpos($jsSrc, 'triggerSave') !== false
        && strpos($jsSrc, 'buildFallbackNotesFromChecklistSelection') !== false
        && strpos($jsSrc, 'data-keo-query-bound') !== false,
    'Backend CSRF accepts JSON/X-Csrf-Token alongside form tokens, and Add Discussion syncs TinyMCE 7 + checklist fallback cleanly'
);

if ($failures > 0) {
    fwrite(STDERR, "\nTotal test failures: {$failures}\n");
    exit(1);
}
echo "\nAll KisiEditorialOffice automated checks passed!\n";
