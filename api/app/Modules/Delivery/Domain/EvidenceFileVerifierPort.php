<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Domain;

use App\Modules\Identity\Domain\MandateContext;

interface EvidenceFileVerifierPort
{
    /**
     * Memastikan berkas bukti ada dalam cakupan klien (dan site_id opsional) serta berstatus 'verified'.
     */
    public function assertVerifiedEvidenceFile(
        MandateContext $mandate,
        string $fileId,
        ?string $expectedSiteId = null,
    ): void;
}
