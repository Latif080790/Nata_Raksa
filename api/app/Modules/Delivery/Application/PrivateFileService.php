<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Application;

use App\Modules\Delivery\Domain\EvidenceFileVerifierPort;
use App\Modules\Delivery\Infrastructure\PgFileRepository;
use App\Modules\Identity\Application\TransactionalMandateRunner;
use App\Modules\Identity\Domain\IdentityGatewayPort;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Service\Domain\AttachmentVerifierPort;
use finfo;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class PrivateFileService implements AttachmentVerifierPort, EvidenceFileVerifierPort
{
    private const ALLOWED_PURPOSES = ['ticket', 'visit', 'qc', 'receipt', 'project', 'document'];

    private const ALLOWED_MIMES = [
        'image/jpeg',
        'image/png',
        'image/webp',
        'application/pdf',
    ];

    public function __construct(
        private readonly IdentityGatewayPort $gateway,
        private readonly PgFileRepository $repository,
    ) {}

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    public function upload(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        ?string $siteIdRaw,
        ?string $purpose,
        ?string $expectedSha256,
        ?UploadedFile $file,
    ): array {
        if ($siteIdRaw === null || $siteIdRaw === '') {
            throw ProblemException::validation('site_id wajib disertakan.', [
                ['field' => 'site_id', 'message' => 'Wajib berupa UUID lokasi.'],
            ]);
        }
        $siteId = TransactionalMandateRunner::assertValidUuid($siteIdRaw, 'site_id');

        if ($purpose === null || ! in_array($purpose, self::ALLOWED_PURPOSES, true)) {
            throw ProblemException::validation('purpose unggahan tidak valid.', [
                ['field' => 'purpose', 'message' => 'Nilai purpose tidak diizinkan.'],
            ]);
        }

        if ($expectedSha256 === null || ! preg_match('/^[0-9a-f]{64}$/', $expectedSha256)) {
            throw ProblemException::validation('sha256 harus berupa 64 karakter heksadesimal huruf kecil.', [
                ['field' => 'sha256', 'message' => 'Format SHA-256 tidak sah.'],
            ]);
        }

        if ($file === null || ! $file->isValid()) {
            throw ProblemException::validation('Berkas unggahan wajib disertakan.', [
                ['field' => 'file', 'message' => 'Berkas tidak ditemukan atau gagal diunggah.'],
            ]);
        }

        $maxBytes = (int) config('nataraksa.max_upload_bytes', 5 * 1024 * 1024);
        $rawBytes = (string) file_get_contents($file->getRealPath());
        $size = strlen($rawBytes);

        if ($size < 1) {
            throw ProblemException::validation('Berkas unggahan tidak boleh kosong.', [
                ['field' => 'file', 'message' => 'Ukuran berkas 0 byte.'],
            ]);
        }

        if ($size > $maxBytes) {
            throw new ProblemException(
                413,
                'FILE_TOO_LARGE',
                'Ukuran berkas melebihi batas',
                "Ukuran berkas ({$size} byte) melampaui batas maksimum {$maxBytes} byte.",
                'urn:nata-raksa:problem:file-too-large',
                false
            );
        }

        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $detectedMime = strtolower((string) $finfo->buffer($rawBytes));
        if (! in_array($detectedMime, self::ALLOWED_MIMES, true)) {
            throw new ProblemException(
                415,
                'MEDIA_UNSUPPORTED',
                'Format media tidak didukung',
                "Tipe konten nyata '{$detectedMime}' tidak diizinkan.",
                'urn:nata-raksa:problem:media-unsupported',
                false
            );
        }

        $actualSha256 = hash('sha256', $rawBytes);
        if (! hash_equals($expectedSha256, $actualSha256)) {
            throw ProblemException::validation('Sidik SHA-256 berkas tidak cocok dengan nilai yang dikirim.', [
                ['field' => 'sha256', 'message' => 'Checksum tidak cocok dengan isi berkas.'],
            ]);
        }

        $canonical = json_encode([
            'site_id' => $siteId,
            'purpose' => $purpose,
            'sha256' => $expectedSha256,
            'bytes' => $size,
        ], JSON_THROW_ON_ERROR);

        $createdFileId = null;

        $result = $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'upload',
            canonicalPayloadJson: $canonical,
            allowedActions: ['INT01', 'file.upload', 'TIK01'],
            candidateRoles: [],
            requiredSiteId: $siteId,
            callback: function () use ($siteId, $purpose, $expectedSha256, $detectedMime, $size, $rawBytes, $idempotencyKey, &$createdFileId): array {
                $fileId = (string) Str::uuid();
                $objectKey = 'quarantine/'.Str::uuid()->toString().'.bin';

                Storage::disk($this->storageDisk())->put($objectKey, $rawBytes);

                $this->repository->registerQuarantineFile(
                    fileId: $fileId,
                    siteId: $siteId,
                    purpose: $purpose,
                    objectKey: $objectKey,
                    sha256: $expectedSha256,
                    mime: $detectedMime,
                    bytes: $size,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                );

                $createdFileId = $fileId;

                return [
                    'status' => 201,
                    'body' => [
                        'id' => $fileId,
                        'state' => 'quarantine',
                    ],
                    'target_id' => $fileId,
                ];
            }
        );

        if ($createdFileId !== null && (bool) config('nataraksa.auto_dispatch_file_verify', true)) {
            VerifyQuarantinedFileJob::dispatch($createdFileId);
        }

        return $result;
    }

    /**
     * @return array{id: string, state: string}
     */
    public function fileStatus(SessionContext $session, string $mandateId, string $fileIdRaw): array
    {
        $fileId = TransactionalMandateRunner::assertValidUuid($fileIdRaw, 'fileId');

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['INT01', 'file.read', 'file.upload', 'TIK01', 'TIK05'],
            candidateRoles: [],
            requiredSiteId: null,
            callback: function () use ($fileId): array {
                $meta = $this->repository->findVisibleFileMetadata($fileId);
                if ($meta === null) {
                    throw ProblemException::notFound('Berkas tidak ditemukan dalam cakupan akses Anda.');
                }

                return [
                    'id' => $meta['id'],
                    'state' => $meta['state'],
                ];
            }
        );
    }

    /**
     * @return array{bytes: string, sha256: string}
     */
    public function openEvidence(SessionContext $session, string $mandateId, string $fileIdRaw): array
    {
        $fileId = TransactionalMandateRunner::assertValidUuid($fileIdRaw, 'fileId');

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['INT01', 'file.read', 'TIK01', 'TIK05'],
            candidateRoles: [],
            requiredSiteId: null,
            callback: function () use ($fileId): array {
                $resolved = $this->repository->resolveAuthorizedEvidence($fileId);
                if ($resolved === null) {
                    throw ProblemException::notFound('Bukti tidak ditemukan dalam cakupan akses Anda.');
                }

                if ($resolved['file_state'] !== 'verified') {
                    throw ProblemException::forbidden(
                        'Berkas belum terverifikasi atau telah ditarik sehingga tidak dapat dibuka.',
                        'FILE_NOT_VERIFIED'
                    );
                }

                $disk = Storage::disk($this->storageDisk());
                if (! $disk->exists($resolved['object_key'])) {
                    throw ProblemException::notFound('Konten objek privat tidak tersedia.');
                }

                $bytes = (string) $disk->get($resolved['object_key']);

                return [
                    'bytes' => $bytes,
                    'sha256' => $resolved['sha256'],
                ];
            }
        );
    }

    /**
     * @return array{ticket_id: string, items: list<array{file_id: string, mime_type: string, size_bytes: int, status: string, uploaded_at: string}>}
     */
    public function listTicketAttachments(SessionContext $session, string $mandateId, string $ticketIdRaw): array
    {
        $ticketId = TransactionalMandateRunner::assertValidUuid($ticketIdRaw, 'ticketId');

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['TIK01', 'TIK05', 'ticket.list', 'ticket.read'],
            candidateRoles: [],
            requiredSiteId: null,
            callback: function () use ($ticketId): array {
                $items = $this->repository->listTicketAttachmentsProjection($ticketId);
                if ($items === null) {
                    throw ProblemException::notFound('Tiket tidak ditemukan pada cakupan klien/cabang pemanggil.');
                }

                return [
                    'ticket_id' => $ticketId,
                    'items' => $items,
                ];
            }
        );
    }

    public function assertVerifiedTicketAttachments(MandateContext $mandate, array $attachmentIds): void
    {
        foreach ($attachmentIds as $fileId) {
            $meta = $this->repository->findVisibleFileMetadata($fileId);
            if ($meta === null) {
                throw ProblemException::forbidden(
                    'Lampiran foto tidak ditemukan atau berasal dari lokasi/pengunggah di luar kewenangan Anda.',
                    'ATTACHMENT_FORBIDDEN'
                );
            }

            if (
                strtolower($meta['client_id']) !== strtolower($mandate->clientId)
                || strtolower($meta['site_id']) !== strtolower($mandate->siteId)
                || strtolower($meta['uploader']) !== strtolower($mandate->personId)
                || $meta['purpose'] !== 'ticket'
            ) {
                throw ProblemException::forbidden(
                    'Lampiran foto tidak sesuai dengan pemilik, tujuan tiket, atau lokasi aktif.',
                    'ATTACHMENT_SCOPE_MISMATCH'
                );
            }

            if ($meta['state'] !== 'verified') {
                throw ProblemException::conflict(
                    'FILE_NOT_VERIFIED',
                    "Lampiran foto masih berstatus '{$meta['state']}' dan belum dapat ditautkan ke tiket."
                );
            }

            if ($this->repository->isFileAlreadyLinkedToTicket($fileId)) {
                throw ProblemException::conflict(
                    'ATTACHMENT_ALREADY_USED',
                    'Lampiran foto ini sudah pernah ditautkan ke tiket lain.'
                );
            }
        }
    }

    public function assertVerifiedEvidenceFile(
        MandateContext $mandate,
        string $fileId,
        ?string $expectedSiteId = null,
    ): void {
        $meta = $this->repository->findVisibleFileMetadata($fileId);
        if ($meta === null) {
            throw ProblemException::forbidden(
                'Berkas bukti tidak ditemukan atau berasal dari cakupan di luar kewenangan Anda.',
                'EVIDENCE_FORBIDDEN'
            );
        }

        if (strtolower($meta['client_id']) !== strtolower($mandate->clientId)) {
            throw ProblemException::forbidden(
                'Berkas bukti berada di luar klien mandat aktif.',
                'EVIDENCE_SCOPE_MISMATCH'
            );
        }

        if ($expectedSiteId !== null && strtolower($meta['site_id']) !== strtolower($expectedSiteId)) {
            throw ProblemException::forbidden(
                'Berkas bukti tidak berada pada lokasi (site_id) yang sesuai.',
                'EVIDENCE_SITE_MISMATCH'
            );
        }

        if ($meta['state'] !== 'verified') {
            throw ProblemException::conflict(
                'FILE_NOT_VERIFIED',
                "Berkas bukti masih berstatus '{$meta['state']}' dan belum dapat digunakan."
            );
        }
    }

    private function storageDisk(): string
    {
        return (string) config('nataraksa.private_disk', config('filesystems.default', 'local'));
    }
}
