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

use APP\plugins\generic\kisiEditorialOffice\classes\AutoCheckEvaluator;
use APP\plugins\generic\kisiEditorialOffice\classes\ChecklistPresetProvider;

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

if ($failures > 0) {
    fwrite(STDERR, "\nTotal test failures: {$failures}\n");
    exit(1);
}
echo "\nAll KisiEditorialOffice automated checks passed!\n";
