<?php

declare(strict_types=1);

namespace App\Modules\Delivery\Infrastructure;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class PgFileRepository
{
    public function registerQuarantineFile(
        string $fileId,
        string $siteId,
        string $purpose,
        string $objectKey,
        string $sha256,
        string $mime,
        int $bytes,
        string $requestId,
    ): void {
        DB::select(
            'SELECT docs.register_quarantine_file(?::uuid, ?::uuid, ?, ?, ?, ?, ?, ?::uuid)',
            [$fileId, $siteId, $purpose, $objectKey, $sha256, $mime, $bytes, $requestId]
        );
    }

    public function transitionVerificationState(string $fileId, string $newState): void
    {
        DB::select('SELECT docs.transition_file_verification(?::uuid, ?)', [$fileId, $newState]);
    }

    /**
     * @return array{id: string, state: string, client_id: string, site_id: string, purpose: string, uploader: string}|null
     */
    public function findVisibleFileMetadata(string $fileId): ?array
    {
        $row = DB::selectOne(
            'SELECT id, state, client_id, site_id, purpose, uploader
             FROM docs.file
             WHERE id = ?::uuid',
            [$fileId]
        );
        if ($row === null) {
            return null;
        }

        return [
            'id' => (string) $row->id,
            'state' => (string) $row->state,
            'client_id' => (string) $row->client_id,
            'site_id' => (string) $row->site_id,
            'purpose' => (string) $row->purpose,
            'uploader' => (string) $row->uploader,
        ];
    }

    public function isFileAlreadyLinkedToTicket(string $fileId): bool
    {
        $row = DB::selectOne(
            'SELECT 1 AS found FROM svc.ticket_attachment WHERE file_id = ?::uuid',
            [$fileId]
        );

        return $row !== null;
    }

    /**
     * @return array{object_key: string, mime: string, bytes: int, sha256: string, file_state: string}|null
     */
    public function resolveAuthorizedEvidence(string $fileId): ?array
    {
        $rows = DB::select('SELECT * FROM docs.open_authorized_evidence(?::uuid)', [$fileId]);
        if ($rows === []) {
            return null;
        }
        $row = $rows[0];

        return [
            'object_key' => (string) $row->object_key,
            'mime' => (string) $row->mime,
            'bytes' => (int) $row->bytes,
            'sha256' => (string) $row->sha256,
            'file_state' => (string) $row->file_state,
        ];
    }

    /**
     * Proyeksi ADR-001 Opsi 1: daftar lampiran milik satu tiket yang boleh dilihat pemanggil.
     *
     * @return list<array{file_id: string, mime_type: string, size_bytes: int, status: string, uploaded_at: string}>|null
     */
    public function listTicketAttachmentsProjection(string $ticketId): ?array
    {
        $ticketExists = DB::selectOne('SELECT id FROM svc.ticket WHERE id = ?::uuid', [$ticketId]);
        if ($ticketExists === null) {
            return null;
        }

        $rows = DB::select(
            'SELECT f.id AS file_id, f.mime, f.bytes, f.state, f.created_at
             FROM svc.ticket_attachment ta
             JOIN docs.file f ON f.id = ta.file_id AND f.client_id = ta.client_id AND f.site_id = ta.site_id
             WHERE ta.ticket_id = ?::uuid
             ORDER BY ta.created_at ASC, f.id ASC',
            [$ticketId]
        );

        $items = [];
        foreach ($rows as $row) {
            $mappedStatus = match ((string) $row->state) {
                'verified' => 'clean',
                'withdrawn' => 'rejected',
                default => 'pending',
            };
            $items[] = [
                'file_id' => (string) $row->file_id,
                'mime_type' => (string) $row->mime,
                'size_bytes' => (int) $row->bytes,
                'status' => $mappedStatus,
                'uploaded_at' => CarbonImmutable::parse((string) $row->created_at)->toIso8601String(),
            ];
        }

        return $items;
    }
}
