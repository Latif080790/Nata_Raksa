<?php

declare(strict_types=1);

namespace App\Modules\Field\Domain;

use App\Modules\Identity\Domain\ProblemException;

/**
 * Aturan Domain Murni Perintah Kerja Lapangan (WO01–WO05, NFB02–NFB03, T14–T15, U09–U11, U22, U24).
 * Menjaga invarians revisi agar field.qc.wo_revision === field.wo.revision saat diterima dan dibayar fin.process.
 */
final class FieldWorkPolicy
{
    public const VISIT_WRITABLE_STATES = [
        'issued',
        'assigned',
        'in_progress',
        'correction',
        'blocked',
    ];

    public const QC_LOCKED_STATES = [
        'qc_pending',
        'awaiting_acceptance',
        'accepted',
        'disputed',
        'cancelled',
    ];

    public static function shouldRouteVisitToSyncReview(
        string $currentWoState,
        int $currentWoRevision,
        int $baseRevision,
    ): bool {
        if (in_array($currentWoState, self::QC_LOCKED_STATES, true)) {
            return true;
        }

        return $currentWoRevision !== $baseRevision;
    }

    public static function assertIndependentQcReviewer(
        string $reviewerPersonId,
        bool $reviewerWasAssignedOnWo,
    ): void {
        if ($reviewerWasAssignedOnWo) {
            throw ProblemException::forbidden(
                'Pelanggaran independensi QC (U10/R01): pelaksana perintah kerja tidak dapat mengesahkan QC milik sendiri.',
                'CONFLICT_OF_INTEREST'
            );
        }
    }

    public static function assertRemoteQcAuthorized(
        string $mode,
        ?array $i03SettingJson,
    ): void {
        if ($mode !== 'remote') {
            return;
        }

        $remoteAllowed = false;
        if ($i03SettingJson !== null) {
            $remoteAllowed = ($i03SettingJson['remote_qc_allowed'] ?? false) === true;
        }

        if (! $remoteAllowed) {
            throw ProblemException::conflict(
                'I03_REMOTE_QC_UNSET',
                'Fail-safe I03: kriteria QC jarak jauh belum disahkan sehingga pemeriksaan wajib dilakukan di lokasi (onsite).'
            );
        }
    }

    /**
     * @return array{next_state: string, next_revision: int}
     */
    public static function transitionAfterQc(int $baseRevision, string $decision): array
    {
        if ($decision === 'pass') {
            // Mempertahankan revision === baseRevision agar field.qc.wo_revision === field.wo.revision untuk fin.process('settle')
            return [
                'next_state' => 'awaiting_acceptance',
                'next_revision' => $baseRevision,
            ];
        }

        return [
            'next_state' => 'correction',
            'next_revision' => $baseRevision + 1,
        ];
    }

    /**
     * @return array{next_state: string, next_revision: int}
     */
    public static function transitionAfterAcceptance(int $baseRevision, string $decision): array
    {
        if ($decision === 'accept') {
            // Mempertahankan revision === baseRevision agar live_revision === field.qc.wo_revision pada fin.process('settle')
            return [
                'next_state' => 'accepted',
                'next_revision' => $baseRevision,
            ];
        }

        return [
            'next_state' => 'disputed',
            'next_revision' => $baseRevision + 1,
        ];
    }
}
