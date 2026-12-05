<?php

namespace APP\plugins\generic\kisiEditorialOffice\classes;

class ChecklistPresetProvider
{
    public const STAGE_SUBMISSION = 1;
    public const STAGE_REVIEW = 3;

    public const TIER_CORE = 'core';
    public const TIER_RECOMMENDED = 'recommended';

    /**
     * Resolve OJS 3.5 Decision constants at runtime with safe fallbacks for offline unit tests.
     *
     * @return array<string, int>
     */
    public static function resolveDecisionConstantsMap(): array
    {
        $cls = class_exists(\APP\decision\Decision::class)
            ? \APP\decision\Decision::class
            : (class_exists(\PKP\decision\Decision::class) ? \PKP\decision\Decision::class : null);

        $defaults = [
            'ACCEPT' => 1,
            'PENDING_REVISIONS' => 2,
            'RESUBMIT' => 3,
            'DECLINE' => 4,
            'SEND_TO_PRODUCTION' => 7,
            'EXTERNAL_REVIEW' => 8,
            'INITIAL_DECLINE' => 9,
            'SKIP_EXTERNAL_REVIEW' => 10,
            'NEW_EXTERNAL_ROUND' => 16,
            'REVERT_DECLINE' => 17,
            'REVERT_INITIAL_DECLINE' => 18,
        ];

        $resolved = [];
        foreach ($defaults as $name => $fallback) {
            if ($cls !== null && defined($cls . '::' . $name)) {
                $resolved[$name] = (int) constant($cls . '::' . $name);
            } else {
                $resolved[$name] = $fallback;
            }
        }

        return $resolved;
    }

    /**
     * Return true when the decision code represents a positive forward editorial progression
     * (Send to Review, Accept & Skip Review, Accept Submission, Send to Production).
     */
    public static function isPositiveProgressionDecision(?int $decisionType, ?array $decisionMap = null): bool
    {
        if ($decisionType === null || $decisionType <= 0) {
            return false;
        }
        $map = $decisionMap ?? self::resolveDecisionConstantsMap();
        $positive = [
            $map['EXTERNAL_REVIEW'],
            $map['SKIP_EXTERNAL_REVIEW'],
            $map['ACCEPT'],
            $map['SEND_TO_PRODUCTION'],
        ];
        return in_array($decisionType, $positive, true);
    }

    /**
     * Return true when the decision code represents a decline / rejection.
     */
    public static function isDeclineDecision(?int $decisionType, ?array $decisionMap = null): bool
    {
        if ($decisionType === null || $decisionType <= 0) {
            return false;
        }
        $map = $decisionMap ?? self::resolveDecisionConstantsMap();
        return in_array($decisionType, [$map['DECLINE'], $map['INITIAL_DECLINE']], true);
    }

    /**
     * Default gold-standard-inspired checklist items adapted for Indonesian national health/medical
     * journals serving students and early-career researchers (tiered Core vs Recommended).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getDefaultItems(array $settings = []): array
    {
        $maxSim = isset($settings['maxSimilarityPercent']) ? (int) $settings['maxSimilarityPercent'] : 20;
        $minRev = isset($settings['minCompletedReviewers']) ? (int) $settings['minCompletedReviewers'] : 2;

        return [
            // ================= STEP SUBMISSION (STAGE 1) =================
            [
                'key' => 'sub_scope',
                'stage_id' => self::STAGE_SUBMISSION,
                'tier' => self::TIER_CORE,
                'standard' => 'MEDLINE',
                'title' => 'Kesesuaian Focus & Scope serta Kategori Artikel',
                'description' => 'Topik relevan dengan Sains Medis, Kesehatan, atau Pengabdian Masyarakat bidang kesehatan, serta sesuai kategori bagian di OJS.',
                'applies_to' => 'positive',
                'feedback_snippet' => 'Mohon pastikan topik dan kategori bagian (Section) naskah telah disesuaikan dengan Focus & Scope Jurnal Kisi Berkelanjutan: Sains Medis dan Kesehatan.',
            ],
            [
                'key' => 'sub_similarity',
                'stage_id' => self::STAGE_SUBMISSION,
                'tier' => self::TIER_CORE,
                'standard' => 'COPE',
                'title' => "Hasil Uji Kemiripan / Plagiarisme (≤ {$maxSim}%)",
                'description' => "Naskah telah diperiksa kemiripannya (Turnitin/iThenticate/sejenis) dengan tingkat kemiripan wajar (≤ {$maxSim}%) serta bebas duplikasi terbitan.",
                'applies_to' => 'positive',
                'feedback_snippet' => "Hasil pemeriksaan kemiripan teks masih melebihi batas {$maxSim}%. Mohon lakukan parafrasa pada bagian dengan kemiripan tinggi sebelum proses telaah berlanjut.",
            ],
            [
                'key' => 'sub_template',
                'stage_id' => self::STAGE_SUBMISSION,
                'tier' => self::TIER_CORE,
                'standard' => 'Kisi Style',
                'title' => 'Kesesuaian Struktur Template Kategori Artikel',
                'description' => 'Memenuhi alur bab kategori (IMRAD untuk riset, atau Pendahuluan–Metode–Hasil & Pembahasan–Implikasi Praktis untuk Community Service Articles).',
                'applies_to' => 'positive',
                'feedback_snippet' => 'Mohon rapikan susunan abstrak dan sub-bab isi artikel sesuai Template Kisi Berkelanjutan 2026 berdasarkan kategori artikel Anda.',
            ],
            [
                'key' => 'sub_ethics_basic',
                'stage_id' => self::STAGE_SUBMISSION,
                'tier' => self::TIER_CORE,
                'standard' => 'ICMJE / COPE',
                'title' => 'Keterangan Etik, Persetujuan Partisipan & Privasi Data',
                'description' => 'Penelitian subjek manusia/hewan mencantumkan persetujuan etik/izin resmi serta menjaga anonimitas identitas pasien/responden.',
                'applies_to' => 'positive',
                'feedback_snippet' => 'Mohon tambahkan keterangan persetujuan etik / izin pelaksanaan (beserta nomor surat bila ada) serta pastikan tidak ada identitas pribadi pasien/responden yang terbuka di naskah.',
            ],
            [
                'key' => 'sub_blind',
                'stage_id' => self::STAGE_SUBMISSION,
                'tier' => self::TIER_CORE,
                'standard' => 'COPE',
                'title' => 'Kesiapan Anonimitas Double-Blind Review',
                'description' => 'File naskah yang dikirim ke mitra bestari bersih dari nama penulis, afiliasi, dan email korespondensi.',
                'applies_to' => 'positive',
                'feedback_snippet' => 'Untuk menjaga objektivitas double-blind peer review, mohon hapus nama penulis, afiliasi, dan ucapan terima kasih yang mengidentifikasi penulis dari file naskah utama.',
            ],
            [
                'key' => 'sub_icmje_meta',
                'stage_id' => self::STAGE_SUBMISSION,
                'tier' => self::TIER_RECOMMENDED,
                'standard' => 'ICMJE / COPE',
                'title' => 'Pernyataan Pendanaan, COI, CRediT & Pengungkapan AI (Pembinaan)',
                'description' => 'Panduan ICMJE: penulis mencantumkan sumber pendanaan, konflik kepentingan, peran kontributor (CRediT), serta pengungkapan penggunaan AI bila ada.',
                'applies_to' => 'positive',
                'feedback_snippet' => 'Sebagai bagian dari pembinaan standar publikasi ICMJE, mohon lengkapi pernyataan sumber pendanaan, konflik kepentingan, dan pembagian peran penulis (CRediT) pada naskah atau metadata OJS.',
            ],
            [
                'key' => 'sub_who_trial',
                'stage_id' => self::STAGE_SUBMISSION,
                'tier' => self::TIER_RECOMMENDED,
                'standard' => 'WHO / ICMJE',
                'title' => 'Registrasi Uji Klinis WHO ICTRP / ClinicalTrials.gov (Jika Uji Klinis)',
                'description' => 'Hanya berlaku bila naskah adalah uji klinis intervensi prospektif pada manusia: cantumkan nomor registrasi di akhir abstrak & metode.',
                'applies_to' => 'positive',
                'feedback_snippet' => 'Jika studi ini merupakan uji klinis intervensi pada manusia, mohon cantumkan nomor registrasi uji klinis (WHO ICTRP / ClinicalTrials.gov / INA-CRR) di akhir abstrak dan metode.',
            ],
            [
                'key' => 'sub_sdgs',
                'stage_id' => self::STAGE_SUBMISSION,
                'tier' => self::TIER_RECOMMENDED,
                'standard' => 'MEDLINE / Kisi',
                'title' => 'Abstrak Bahasa Inggris & Kontribusi TPB/SDGs (Volume 2+)',
                'description' => 'Abstrak berbahasa Inggris terbaca jelas serta terdapat pernyataan singkat kontribusi terhadap Target Pembangunan Berkelanjutan (TPB/SDGs).',
                'applies_to' => 'positive',
                'feedback_snippet' => 'Mohon lengkapi abstrak berbahasa Inggris dan tambahkan satu paragraf singkat mengenai kontribusi artikel terhadap pencapaian TPB/SDGs.',
            ],

            // ================= STEP REVIEW (STAGE 3) =================
            [
                'key' => 'rev_review_done',
                'stage_id' => self::STAGE_REVIEW,
                'tier' => self::TIER_CORE,
                'standard' => 'COPE / MEDLINE',
                'title' => "Laporan Peer Reviewer Memenuhi Kuorum (Target ≥ {$minRev} Reviewer)",
                'description' => "Editor telah membaca laporan mitra bestari yang masuk. Untuk keputusan Accept, disarankan minimal {$minRev} ulasan selesai atau alasan editorial tercatat.",
                'applies_to' => 'positive',
                'feedback_snippet' => 'Berdasarkan masukan mitra bestari, naskah memerlukan perbaikan substansial sebelum dapat dipertimbangkan untuk tahap berikutnya.',
            ],
            [
                'key' => 'rev_method_logic',
                'stage_id' => self::STAGE_REVIEW,
                'tier' => self::TIER_CORE,
                'standard' => 'MEDLINE',
                'title' => 'Validitas Metodologi, Analisis & Kesesuaian Simpulan',
                'description' => 'Desain studi/kegiatan, teknik sampling/sasaran, analisis data, dan kesimpulan atau implikasi praktis selaras dengan data yang disajikan.',
                'applies_to' => 'positive',
                'feedback_snippet' => 'Mohon perjelas uraian metode/analisis data serta pastikan simpulan atau implikasi praktis hanya menyimpulkan hal yang didukung langsung oleh hasil.',
            ],
            [
                'key' => 'rev_revision_reply',
                'stage_id' => self::STAGE_REVIEW,
                'tier' => self::TIER_CORE,
                'standard' => 'COPE',
                'title' => 'Kelengkapan Naskah Revisi & Tanggapan atas Catatan Reviewer',
                'description' => 'Jika sudah melalui revisi (Round ≥ 2), penulis telah mengunggah naskah perbaikan dan menanggapi poin utama dari reviewer.',
                'applies_to' => 'positive',
                'feedback_snippet' => 'Mohon unggah naskah revisi beserta tabel tanggapan poin-per-poin (response letter) yang menjawab seluruh masukan mitra bestari.',
            ],
            [
                'key' => 'rev_ref_vancouver',
                'stage_id' => self::STAGE_REVIEW,
                'tier' => self::TIER_CORE,
                'standard' => 'ICMJE',
                'title' => 'Konsistensi Sitasi Teks & Sumber Pustaka Gaya Vancouver',
                'description' => 'Penomoran sitasi di dalam teks sinkron dengan daftar Sumber Pustaka berformat Vancouver (ICMJE) dan merujuk pustaka mutakhir.',
                'applies_to' => 'positive',
                'feedback_snippet' => 'Mohon selaraskan seluruh sitasi di badan artikel dengan daftar Sumber Pustaka menggunakan penomoran urut gaya Vancouver (ICMJE).',
            ],
            [
                'key' => 'rev_equator',
                'stage_id' => self::STAGE_REVIEW,
                'tier' => self::TIER_RECOMMENDED,
                'standard' => 'EQUATOR',
                'title' => 'Kepatuhan Pelaporan Desain Studi (STROBE / CONSORT / PRISMA / CARE)',
                'description' => 'Panduan pembinaan pelaporan ilmiah sesuai jenis artikel (atau kelengkapan mitra, tahapan, & evaluasi Pra/Post untuk Community Service Articles).',
                'applies_to' => 'positive',
                'feedback_snippet' => 'Sebagai peningkatan kualitas pelaporan ilmiah, mohon lengkapi detail desain dan alur kegiatan/penelitian merujuk pedoman EQUATOR (mis. STROBE/CONSORT/PRISMA/CARE) yang relevan.',
            ],
            [
                'key' => 'rev_prod_ready',
                'stage_id' => self::STAGE_REVIEW,
                'tier' => self::TIER_RECOMMENDED,
                'standard' => 'MEDLINE / Kisi',
                'title' => 'Kesiapan Bahasa, Tabel 3 Garis & Resolusi Gambar untuk Produksi',
                'description' => 'Tata bahasa ID/EN rapi, istilah Latin/asing konsisten, tabel mengikuti standar 3 garis kesehatan, dan gambar beresolusi baik.',
                'applies_to' => 'positive',
                'feedback_snippet' => 'Mohon cek kembali ketepatan ejaan EYD V / bahasa Inggris akademik, format tabel terbuka 3 garis, dan kejelasan resolusi gambar sebelum masuk tahap produksi.',
            ],
        ];
    }

    /**
     * Merge default items with optional custom JSON overrides saved in plugin settings.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getEffectiveItems(array $settings = []): array
    {
        $defaults = self::getDefaultItems($settings);
        $rawCustom = trim((string) ($settings['customChecklistJson'] ?? ''));
        if ($rawCustom === '') {
            return $defaults;
        }

        $decoded = json_decode($rawCustom, true);
        if (!is_array($decoded) || empty($decoded)) {
            return $defaults;
        }

        $sanitized = [];
        foreach ($decoded as $idx => $item) {
            if (!is_array($item)) {
                continue;
            }
            $title = trim((string) ($item['title'] ?? ''));
            if ($title === '') {
                continue;
            }
            $stageId = ((int) ($item['stage_id'] ?? self::STAGE_SUBMISSION) === self::STAGE_REVIEW)
                ? self::STAGE_REVIEW
                : self::STAGE_SUBMISSION;
            $tier = (($item['tier'] ?? self::TIER_CORE) === self::TIER_RECOMMENDED)
                ? self::TIER_RECOMMENDED
                : self::TIER_CORE;
            $key = preg_replace('/[^a-zA-Z0-9_]/', '', (string) ($item['key'] ?? ''));
            if ($key === '') {
                $key = 'custom_' . $stageId . '_' . ($idx + 1);
            }
            $appliesTo = in_array((string) ($item['applies_to'] ?? 'positive'), ['all', 'positive'], true)
                ? (string) $item['applies_to']
                : 'positive';

            $sanitized[] = [
                'key' => $key,
                'stage_id' => $stageId,
                'tier' => $tier,
                'standard' => trim((string) ($item['standard'] ?? 'Kisi')),
                'title' => $title,
                'description' => trim((string) ($item['description'] ?? '')),
                'applies_to' => $appliesTo,
                'feedback_snippet' => trim((string) ($item['feedback_snippet'] ?? '')),
            ];
        }

        return !empty($sanitized) ? $sanitized : $defaults;
    }

    /**
     * Filter checklist items belonging to a specific workflow stage.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getItemsForStage(int $stageId, array $settings = []): array
    {
        $all = self::getEffectiveItems($settings);
        return array_values(array_filter(
            $all,
            static fn (array $item): bool => (int) ($item['stage_id'] ?? 0) === $stageId
        ));
    }

    /**
     * Evaluate readiness of a stage checklist before an editorial decision is recorded.
     *
     * @return array<string, mixed>
     */
    public static function evaluateReadiness(
        array $stageItems,
        array $checkedMap,
        ?int $decisionType,
        string $enforcementMode = 'soft_guidance'
    ): array {
        $decisionMap = self::resolveDecisionConstantsMap();
        $isPositive = self::isPositiveProgressionDecision($decisionType, $decisionMap);
        $isDecline = self::isDeclineDecision($decisionType, $decisionMap);

        $coreTotal = 0;
        $coreChecked = 0;
        $recTotal = 0;
        $recChecked = 0;
        $missingCore = [];
        $missingRecommended = [];

        foreach ($stageItems as $item) {
            $key = (string) ($item['key'] ?? '');
            $tier = (string) ($item['tier'] ?? self::TIER_CORE);
            $isChecked = !empty($checkedMap[$key]['checked']);

            if ($tier === self::TIER_CORE) {
                $coreTotal++;
                if ($isChecked) {
                    $coreChecked++;
                } else {
                    $missingCore[] = [
                        'key' => $key,
                        'title' => (string) ($item['title'] ?? ''),
                        'standard' => (string) ($item['standard'] ?? ''),
                        'feedback_snippet' => (string) ($item['feedback_snippet'] ?? ''),
                    ];
                }
            } else {
                $recTotal++;
                if ($isChecked) {
                    $recChecked++;
                } else {
                    $missingRecommended[] = [
                        'key' => $key,
                        'title' => (string) ($item['title'] ?? ''),
                        'standard' => (string) ($item['standard'] ?? ''),
                        'feedback_snippet' => (string) ($item['feedback_snippet'] ?? ''),
                    ];
                }
            }
        }

        // Negative / revision decisions are never blocked; positive decisions follow enforcementMode.
        $hasMissingCore = !empty($missingCore);
        $canProceed = true;
        $needsConfirmation = false;

        if ($isPositive && $hasMissingCore) {
            if ($enforcementMode === 'hard_gate') {
                $canProceed = false;
            } else {
                $needsConfirmation = true;
            }
        }

        return [
            'enforcement_mode' => $enforcementMode,
            'is_positive_decision' => $isPositive,
            'is_decline_decision' => $isDecline,
            'core_total' => $coreTotal,
            'core_checked' => $coreChecked,
            'recommended_total' => $recTotal,
            'recommended_checked' => $recChecked,
            'total_items' => $coreTotal + $recTotal,
            'total_checked' => $coreChecked + $recChecked,
            'missing_core' => $missingCore,
            'missing_recommended' => $missingRecommended,
            'can_proceed' => $canProceed,
            'needs_confirmation' => $needsConfirmation,
        ];
    }
}
