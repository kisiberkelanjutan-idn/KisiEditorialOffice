<?php

namespace APP\plugins\generic\kisiEditorialOffice\classes;

use APP\facades\Repo;
use Illuminate\Support\Facades\DB;

class AutoCheckEvaluator
{
    /**
     * Evaluate factual submission indicators from OJS 3.5 entities (read-only).
     * Never throws; degrades gracefully if a repository method is unavailable.
     *
     * @return array<string, mixed>
     */
    public static function evaluate(int $contextId, int $submissionId, int $stageId, int $reviewRoundId = 0, int $minCompletedReviewers = 2): array
    {
        $summary = [
            'submission_id' => $submissionId,
            'stage_id' => $stageId,
            'review_round_id' => $reviewRoundId,
            'article_category' => '',
            'category_template_hint' => '',
            'has_title' => false,
            'has_abstract' => false,
            'has_keywords' => false,
            'authors_count' => 0,
            'submission_files_count' => 0,
            'reviews_total' => 0,
            'reviews_completed' => 0,
            'reviews_pending' => 0,
            'reviews_declined' => 0,
            'reviewer_recommendations' => [],
            'revision_files_count' => 0,
            'quorum_target' => $minCompletedReviewers,
            'quorum_met' => false,
            'signals' => [],
        ];

        try {
            $submission = Repo::submission()->get($submissionId);
            if (!$submission || (int) $submission->getData('contextId') !== $contextId) {
                return $summary;
            }

            $publication = method_exists($submission, 'getCurrentPublication')
                ? $submission->getCurrentPublication()
                : null;

            $sectionTitle = '';
            if ($publication) {
                $titles = array_filter((array) $publication->getData('title'), static fn ($v): bool => trim((string) $v) !== '');
                $abstracts = array_filter((array) $publication->getData('abstract'), static fn ($v): bool => trim(strip_tags((string) $v)) !== '');
                $keywords = (array) $publication->getData('keywords');
                $authors = $publication->getData('authors');

                $summary['has_title'] = !empty($titles);
                $summary['has_abstract'] = !empty($abstracts);
                $summary['has_keywords'] = self::hasNonEmptyKeywords($keywords);
                $summary['authors_count'] = is_countable($authors) ? count($authors) : 0;

                $sectionId = (int) $publication->getData('sectionId');
                if ($sectionId > 0 && method_exists(Repo::class, 'section')) {
                    $section = Repo::section()->get($sectionId);
                    if ($section && method_exists($section, 'getLocalizedTitle')) {
                        $sectionTitle = trim((string) $section->getLocalizedTitle());
                    }
                }
            }

            $summary['article_category'] = $sectionTitle !== '' ? $sectionTitle : 'Original Articles';
            $summary['category_template_hint'] = self::resolveTemplateHint($summary['article_category']);

            $subFilesCount = self::countSubmissionFiles($submissionId, $stageId);
            $summary['submission_files_count'] = $subFilesCount;

            $signals = [];
            $signals[] = [
                'id' => 'meta_basic',
                'ok' => $summary['has_title'] && $summary['has_abstract'] && $summary['authors_count'] > 0,
                'label' => ($summary['has_title'] && $summary['has_abstract'] && $summary['authors_count'] > 0)
                    ? "Metadata dasar lengkap (Judul, Abstrak, {$summary['authors_count']} penulis)"
                    : 'Metadata dasar belum lengkap (cek Judul/Abstrak/Penulis di OJS)',
            ];
            $signals[] = [
                'id' => 'files_stage',
                'ok' => $subFilesCount > 0,
                'label' => $subFilesCount > 0
                    ? "{$subFilesCount} file tercatat di tahap aktif"
                    : 'Belum ada file terunggah di tahap ini',
            ];

            if ($stageId === ChecklistPresetProvider::STAGE_REVIEW) {
                $reviewStats = self::evaluateReviewStage($submissionId, $reviewRoundId, $minCompletedReviewers);
                $summary = array_merge($summary, $reviewStats);
                $signals[] = [
                    'id' => 'review_quorum',
                    'ok' => (bool) $summary['quorum_met'],
                    'label' => sprintf(
                        'Reviewer selesai: %d/%d (Total ditugaskan: %d, Menunggu: %d)',
                        $summary['reviews_completed'],
                        $minCompletedReviewers,
                        $summary['reviews_total'],
                        $summary['reviews_pending']
                    ),
                ];
                if (!empty($summary['reviewer_recommendations'])) {
                    $signals[] = [
                        'id' => 'review_recs',
                        'ok' => true,
                        'label' => 'Rekomendasi reviewer: ' . implode(', ', $summary['reviewer_recommendations']),
                    ];
                }
                if ($summary['review_round_number'] > 1 || $summary['revision_files_count'] > 0) {
                    $signals[] = [
                        'id' => 'revision_files',
                        'ok' => $summary['revision_files_count'] > 0,
                        'label' => $summary['revision_files_count'] > 0
                            ? "Putaran {$summary['review_round_number']}: {$summary['revision_files_count']} file revisi penulis tersedia"
                            : "Putaran {$summary['review_round_number']}: belum ada file revisi penulis",
                    ];
                }
            }

            $summary['signals'] = $signals;
        } catch (\Throwable $e) {
            error_log('[kisiEditorialOffice] AutoCheckEvaluator error: ' . $e->getMessage());
        }

        return $summary;
    }

    /**
     * Resolve category-specific template guidance string.
     */
    public static function resolveTemplateHint(string $sectionTitle): string
    {
        $norm = mb_strtoupper(trim($sectionTitle), 'UTF-8');
        if (preg_match('/\b(?:COMMUNITY\s+SERVICE(?:\s+ARTICLES?)?|PENGABDIAN\s+(?:KEPADA\s+)?MASYARAKAT)\b/u', $norm)) {
            return 'Community Service Articles: Abstrak (Pendahuluan & Metode, Hasil, Kesimpulan & Implikasi Praktis) · Isi (Pendahuluan, Metode, Hasil & Pembahasan, Implikasi Praktis, Sumber Pustaka).';
        }
        if (preg_match('/\b(DATA\s*REPORT|LETTER)\b/u', $norm)) {
            return 'Data Report / Letter: Tanpa abstrak naratif; Keywords & Kontribusi TPB/SDGs tetap wajib diisi.';
        }
        return 'Standar Artikel Riset: Abstrak 3 bagian (Pendahuluan & Metode, Hasil, Kesimpulan & Saran) · IMRAD + Sumber Pustaka Vancouver.';
    }

    private static function hasNonEmptyKeywords(array $keywords): bool
    {
        foreach ($keywords as $val) {
            if (is_string($val) && trim($val) !== '') {
                return true;
            }
            if (is_array($val)) {
                foreach ($val as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        return true;
                    }
                    if (is_array($item) && trim((string) ($item['name'] ?? '')) !== '') {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    private static function countSubmissionFiles(int $submissionId, int $stageId): int
    {
        $fileStage = ($stageId === ChecklistPresetProvider::STAGE_REVIEW) ? 4 : 2;
        try {
            return (int) DB::table('submission_files')
                ->where('submission_id', $submissionId)
                ->where('file_stage', $fileStage)
                ->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * Inspect active review round assignments and recommendations via DB tables for cross-version OJS 3.5 stability.
     *
     * @return array<string, mixed>
     */
    private static function evaluateReviewStage(int $submissionId, int $reviewRoundId, int $minCompletedReviewers): array
    {
        $res = [
            'review_round_id' => $reviewRoundId,
            'review_round_number' => 1,
            'reviews_total' => 0,
            'reviews_completed' => 0,
            'reviews_pending' => 0,
            'reviews_declined' => 0,
            'reviewer_recommendations' => [],
            'revision_files_count' => 0,
            'quorum_met' => false,
        ];

        try {
            $roundRow = null;
            if ($reviewRoundId > 0) {
                $roundRow = DB::table('review_rounds')
                    ->where('submission_id', $submissionId)
                    ->where('review_round_id', $reviewRoundId)
                    ->first();
            }
            if (!$roundRow) {
                $roundRow = DB::table('review_rounds')
                    ->where('submission_id', $submissionId)
                    ->where('stage_id', ChecklistPresetProvider::STAGE_REVIEW)
                    ->orderByDesc('round')
                    ->first();
            }

            if ($roundRow) {
                $res['review_round_id'] = (int) $roundRow->review_round_id;
                $res['review_round_number'] = (int) $roundRow->round;
            }

            $targetRoundId = (int) $res['review_round_id'];
            if ($targetRoundId <= 0) {
                return $res;
            }

            $assignments = DB::table('review_assignments')
                ->where('submission_id', $submissionId)
                ->where('review_round_id', $targetRoundId)
                ->get();

            $recLabels = [
                1 => 'Accept',
                2 => 'Revisions Required',
                3 => 'Resubmit for Review',
                4 => 'Resubmit Elsewhere',
                5 => 'Decline',
                6 => 'See Comments',
            ];

            $recCounts = [];
            foreach ($assignments as $ra) {
                if (!empty($ra->cancelled)) {
                    continue;
                }
                $res['reviews_total']++;
                if (!empty($ra->declined)) {
                    $res['reviews_declined']++;
                    continue;
                }
                if (!empty($ra->date_completed)) {
                    $res['reviews_completed']++;
                    $recCode = (int) ($ra->recommendation ?? 0);
                    if ($recCode > 0 && isset($recLabels[$recCode])) {
                        $label = $recLabels[$recCode];
                        $recCounts[$label] = ($recCounts[$label] ?? 0) + 1;
                    }
                } else {
                    $res['reviews_pending']++;
                }
            }

            foreach ($recCounts as $lbl => $cnt) {
                $res['reviewer_recommendations'][] = "{$lbl} ({$cnt})";
            }

            // SUBMISSION_FILE_REVIEW_REVISION = 15 in PKP/OJS
            $revFiles = (int) DB::table('submission_files')
                ->where('submission_id', $submissionId)
                ->where('file_stage', 15)
                ->where('assoc_type', 523) // ASSOC_TYPE_REVIEW_ROUND
                ->where('assoc_id', $targetRoundId)
                ->count();
            if ($revFiles === 0) {
                $revFiles = (int) DB::table('submission_files')
                    ->where('submission_id', $submissionId)
                    ->where('file_stage', 15)
                    ->count();
            }
            $res['revision_files_count'] = $revFiles;
            $res['quorum_met'] = ($res['reviews_completed'] >= $minCompletedReviewers);
        } catch (\Throwable $e) {
            error_log('[kisiEditorialOffice] Review round evaluation error: ' . $e->getMessage());
        }

        return $res;
    }
}
