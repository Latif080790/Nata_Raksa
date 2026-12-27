<?php

declare(strict_types=1);

namespace App\Modules\Assets\Domain;

use App\Modules\Identity\Domain\ProblemException;

/**
 * Aturan Domain Murni Audit Teknis, Aktivasi Cakupan K05, dan Pemisahan Kerusakan Pemeliharaan (AUD02–AUD05, AST04, R19).
 */
final class CoverageActivationPolicy
{
    private const DEFECT_KEYWORDS = [
        'defect',
        'rusak',
        'fail',
        'failed',
        'abnormal',
        'bocor',
        'temuan_baru',
        'kerusakan',
    ];

    public static function assertIndependentReviewer(string $actorPersonId, string $workerPersonId, string $contextLabel): void
    {
        if (strtolower($actorPersonId) === strtolower($workerPersonId)) {
            throw ProblemException::forbidden(
                "Pelanggaran independensi QC ({$contextLabel}): pemeriksa tidak boleh meluluskan pekerjaan yang dikerjakannya sendiri.",
                'CONFLICT_OF_INTEREST'
            );
        }
    }

    public static function assertCohortCanActivate(
        ?string $activationMode,
        int $totalCoverages,
        int $readyCoverages,
        bool $targetReady,
        int $unresolvedRedOnTarget,
    ): string {
        if ($activationMode === null || ! in_array($activationMode, ['gradual', 'simultaneous'], true)) {
            throw ProblemException::conflict(
                'K05_ACTIVATION_RULE_UNSET',
                'Fail-safe K05: mode aktivasi (gradual/simultaneous) belum ditetapkan secara sah sehingga aktivasi ditahan.'
            );
        }

        if ($unresolvedRedOnTarget > 0) {
            throw ProblemException::conflict(
                'RED_FINDINGS_UNRESOLVED',
                "Terdapat {$unresolvedRedOnTarget} temuan kategori merah yang belum lulus uji ulang pada outlet ini."
            );
        }

        if (! $targetReady || $totalCoverages < 1) {
            throw ProblemException::conflict(
                'COVERAGE_PREREQUISITES_INCOMPLETE',
                'Outlet belum memiliki survei rilis, nol temuan merah, dan BAST bertanda tangan lengkap (TP + PK).'
            );
        }

        if ($activationMode === 'simultaneous' && $readyCoverages < $totalCoverages) {
            throw ProblemException::conflict(
                'SIMULTANEOUS_COHORT_NOT_READY',
                "Mode K05 serentak aktif: baru {$readyCoverages} dari {$totalCoverages} outlet dalam kontrak yang siap, sehingga 0 outlet diaktifkan."
            );
        }

        return $activationMode;
    }

    /**
     * Mengekstrak daftar butir pemeriksaan berkala yang menandakan kerusakan baru agar dibuka sebagai tiket korektif terpisah (R19).
     *
     * @param  list<array{item: string, result: string, note?: string}>  $checks
     * @return list<string>
     */
    public static function extractDefectSummaries(array $checks): array
    {
        $defects = [];
        foreach ($checks as $entry) {
            $normalizedResult = strtolower(trim($entry['result']));
            if (in_array($normalizedResult, self::DEFECT_KEYWORDS, true)) {
                $detail = $entry['item'].': '.$entry['result'];
                if (isset($entry['note']) && trim($entry['note']) !== '') {
                    $detail .= ' ('.trim($entry['note']).')';
                }
                $defects[] = $detail;
            }
        }

        return $defects;
    }
}
