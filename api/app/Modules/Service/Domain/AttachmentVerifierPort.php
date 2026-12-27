<?php

declare(strict_types=1);

namespace App\Modules\Service\Domain;

use App\Modules\Identity\Domain\MandateContext;

interface AttachmentVerifierPort
{
    /**
     * Memverifikasi dalam transaksi bahwa seluruh file_id adalah milik pengunggah/lokasi yang sah,
     * bertujuan 'ticket', berstatus 'verified', dan belum ditautkan ke tiket lain.
     *
     * @param  list<string>  $attachmentIds
     */
    public function assertVerifiedTicketAttachments(MandateContext $mandate, array $attachmentIds): void;
}
