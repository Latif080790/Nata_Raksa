<?php

declare(strict_types=1);

namespace App\Modules\Service\Domain;

use App\Modules\Identity\Domain\MandateContext;

interface CorrectiveTicketPort
{
    /**
     * Membuka tiket perbaikan korektif terpisah apabila pemeliharaan berkala menemukan kerusakan baru (R19 / BP-07).
     */
    public function openPreventiveDefectTicket(
        MandateContext $mandate,
        string $requestId,
        string $coverageId,
        string $assetId,
        string $scheduleId,
        string $defectSummary,
        ?string $proofId,
    ): string;
}
