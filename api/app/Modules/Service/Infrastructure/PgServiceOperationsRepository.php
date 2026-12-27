<?php

declare(strict_types=1);

namespace App\Modules\Service\Infrastructure;

use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Service\Domain\SlaClockCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PgServiceOperationsRepository
{
    /**
     * Membuka tiket korektif terpisah dari temuan kerusakan baru saat pemeliharaan berkala (AST04 / R19 / BP-07).
     */
    public function createPreventiveDefectTicket(
        MandateContext $mandate,
        string $requestId,
        string $coverageId,
        string $assetId,
        string $scheduleId,
        string $defectSummary,
        ?string $proofId,
    ): string {
        $ticketId = (string) Str::uuid();
        $reportId = (string) Str::uuid();
        $now = CarbonImmutable::now('UTC');
        $number = 'NR-TKT-'.$now->format('Y').'-'.strtoupper(substr(str_replace('-', '', $ticketId), 0, 8));

        DB::insert(
            "INSERT INTO svc.ticket (
                id, client_id, site_id, number, coverage_id, asset_id, first_report_at,
                symptom, impact, state, revision
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?::uuid, ?,
                ?, ?, 'reported', 1
            )",
            [
                $ticketId,
                $mandate->clientId,
                $mandate->siteId,
                $number,
                $coverageId,
                $assetId,
                $now->toIso8601String(),
                'Temuan kerusakan pemeliharaan berkala: '.$defectSummary,
                'Memerlukan tindak lanjut tiket korektif terpisah (R19)',
            ]
        );

        DB::insert(
            "INSERT INTO svc.report (
                id, client_id, site_id, ticket_id, original_ticket_id, channel, source_key,
                reported_at, reporter, proof_id, body
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, 'preventive', ?,
                ?, ?::uuid, ?::uuid, ?
            )",
            [
                $reportId,
                $mandate->clientId,
                $mandate->siteId,
                $ticketId,
                $ticketId,
                'schedule:'.$scheduleId.':'.$requestId,
                $now->toIso8601String(),
                $mandate->personId,
                $proofId,
                $defectSummary,
            ]
        );

        DB::insert(
            "INSERT INTO svc.timeline (
                client_id, site_id, ticket_id, event, occurred_at, actor, reason
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, 'reported', ?, ?::uuid, 'Dibuka otomatis dari temuan pemeliharaan berkala (R19)'
            )",
            [
                $mandate->clientId,
                $mandate->siteId,
                $ticketId,
                $now->toIso8601String(),
                $mandate->mandateId,
            ]
        );

        return $ticketId;
    }

    /**
     * @param  array<string, mixed>  $webhookPayload
     */
    public function ingestWhatsAppWebhook(array $webhookPayload): void
    {
        DB::transaction(function () use ($webhookPayload): void {
            DB::statement('SET LOCAL ROLE nr_runtime');

            /** @var list<array<string, mixed>> $entries */
            $entries = $webhookPayload['entry'] ?? [];
            foreach ($entries as $entry) {
                $entryId = (string) ($entry['id'] ?? 'wa_entry');
                /** @var list<array<string, mixed>> $changes */
                $changes = $entry['changes'] ?? [];

                foreach ($changes as $change) {
                    /** @var array<string, mixed> $val */
                    $val = is_array($change['value'] ?? null) ? $change['value'] : [];
                    /** @var array<string, mixed> $meta */
                    $meta = is_array($val['metadata'] ?? null) ? $val['metadata'] : [];
                    $businessNo = (string) ($meta['display_phone_number'] ?? $meta['phone_number_id'] ?? $entryId);

                    /** @var list<array<string, mixed>> $messages */
                    $messages = is_array($val['messages'] ?? null) ? $val['messages'] : [];
                    foreach ($messages as $msg) {
                        $messageId = (string) ($msg['id'] ?? '');
                        if ($messageId === '') {
                            continue;
                        }
                        $fromRaw = (string) ($msg['from'] ?? 'unknown_sender');
                        $senderHash = hash('sha256', trim($fromRaw));
                        $tsRaw = $msg['timestamp'] ?? null;
                        $sentAt = is_numeric($tsRaw)
                            ? CarbonImmutable::createFromTimestampUTC((int) $tsRaw)->toIso8601String()
                            : CarbonImmutable::now('UTC')->toIso8601String();

                        $bodyText = '';
                        if (isset($msg['text']) && is_array($msg['text']) && isset($msg['text']['body']) && is_string($msg['text']['body'])) {
                            $bodyText = $msg['text']['body'];
                        }

                        $rawMsgJson = json_encode($msg, JSON_THROW_ON_ERROR);
                        DB::select(
                            "SELECT * FROM bridge.ingest_whatsapp_message(?, ?, ?::timestamptz, convert_to(?, 'UTF8'), ?, ?)",
                            [$businessNo, $messageId, $sentAt, $rawMsgJson, $senderHash, $bodyText]
                        );
                    }

                    /** @var list<array<string, mixed>> $statuses */
                    $statuses = is_array($val['statuses'] ?? null) ? $val['statuses'] : [];
                    foreach ($statuses as $st) {
                        $stMsgId = (string) ($st['id'] ?? '');
                        $statusName = (string) ($st['status'] ?? '');
                        if ($stMsgId === '' || $statusName === '') {
                            continue;
                        }
                        $stTs = $st['timestamp'] ?? null;
                        $eventAt = is_numeric($stTs)
                            ? CarbonImmutable::createFromTimestampUTC((int) $stTs)->toIso8601String()
                            : CarbonImmutable::now('UTC')->toIso8601String();
                        $eventKey = $statusName.':'.$eventAt;

                        DB::select(
                            'SELECT bridge.ingest_whatsapp_status(?, ?, ?, ?, ?::timestamptz)',
                            [$businessNo, $stMsgId, $eventKey, $statusName, $eventAt]
                        );
                    }
                }
            }
        });
    }

    /**
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    public function queryPendingInbox(?string $afterSentAt, ?string $afterId, int $limit): array
    {
        $raw = DB::select(
            'SELECT * FROM bridge.list_pending_inbox(?::timestamptz, ?::uuid, ?)',
            [$afterSentAt, $afterId, $limit + 1]
        );
        $hasMore = count($raw) > $limit;
        if ($hasMore) {
            array_pop($raw);
        }

        $rows = [];
        foreach ($raw as $row) {
            $iso = CarbonImmutable::parse((string) $row->sent_at)->toIso8601String();
            $rows[] = [
                'id' => (string) $row->id,
                'state' => (string) $row->state,
                'sent_at' => $iso,
            ];
        }

        return [
            'rows' => $rows,
            'has_more' => $hasMore,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function verifyInboxSender(
        string $messageId,
        string $siteId,
        string $contactId,
        string $evidenceId,
        string $requestId,
    ): array {
        try {
            $rows = DB::select(
                'SELECT * FROM bridge.verify_inbox_sender(?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid)',
                [$messageId, $siteId, $contactId, $evidenceId, $requestId]
            );
        } catch (QueryException $e) {
            $msg = $e->getMessage();
            if (str_contains($msg, 'inbox_not_found')) {
                throw ProblemException::notFound('Pesan karantina tidak ditemukan.');
            }
            if (str_contains($msg, 'contact_not_in_site')) {
                throw ProblemException::forbidden('Kontak belum memiliki mandat aktif pada outlet tujuan.', 'CONTACT_NOT_IN_SITE');
            }
            if (str_contains($msg, 'evidence_not_verified')) {
                throw ProblemException::conflict('FILE_NOT_VERIFIED', 'Bukti verifikasi pengirim belum terverifikasi pada outlet tersebut.');
            }
            if (str_contains($msg, 'forbidden_mandate')) {
                throw ProblemException::forbidden('Mandat OP tidak berwenang memverifikasi pengirim pada outlet ini.');
            }
            throw $e;
        }

        if ($rows === []) {
            throw ProblemException::notFound('Pesan karantina tidak ditemukan.');
        }

        $r = $rows[0];

        return [
            'id' => (string) $r->inbox_id,
            'state' => (string) $r->new_state,
            'revision' => (int) $r->new_revision,
        ];
    }

    /**
     * TIK03 (T13): Menggabungkan laporan tiket duplikat lintas kanal pada outlet & klien yang sama
     * dengan mempertahankan seluruh svc.report dan waktu first_report_at paling awal.
     *
     * @return array<string, mixed>
     */
    public function mergeTickets(
        MandateContext $mandate,
        string $requestId,
        string $primaryId,
        int $baseRevision,
        string $duplicateId,
        int $duplicateRevision,
        string $reason,
    ): array {
        if (strtolower($primaryId) === strtolower($duplicateId)) {
            throw ProblemException::conflict('SELF_MERGE_FORBIDDEN', 'Tiket tidak dapat digabungkan ke dirinya sendiri.');
        }

        // Kunci dengan urutan deterministik UUID untuk mencegah deadlock
        $orderedIds = [strtolower($primaryId), strtolower($duplicateId)];
        sort($orderedIds);
        DB::select(
            'SELECT id FROM svc.ticket WHERE id IN (?::uuid, ?::uuid) ORDER BY id ASC FOR UPDATE',
            [$orderedIds[0], $orderedIds[1]]
        );

        $primary = DB::selectOne(
            'SELECT id, client_id, site_id, number, state, revision, first_report_at, priority, symptom, impact
             FROM svc.ticket WHERE id = ?::uuid',
            [$primaryId]
        );
        $duplicate = DB::selectOne(
            'SELECT id, client_id, site_id, number, state, revision, first_report_at, priority, symptom, impact
             FROM svc.ticket WHERE id = ?::uuid',
            [$duplicateId]
        );

        if ($primary === null || $duplicate === null) {
            throw ProblemException::notFound('Salah satu tiket tidak ditemukan dalam cakupan outlet mandat Anda (penggabungan lintas outlet/klien dilarang).');
        }

        if (
            strtolower((string) $primary->client_id) !== strtolower((string) $duplicate->client_id)
            || strtolower((string) $primary->site_id) !== strtolower((string) $duplicate->site_id)
        ) {
            throw ProblemException::forbidden('Penggabungan tiket lintas klien atau lintas outlet dilarang.', 'CROSS_SCOPE_MERGE_FORBIDDEN');
        }

        if ((int) $primary->revision !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi tiket induk telah berubah.', (int) $primary->revision);
        }
        if ((int) $duplicate->revision !== $duplicateRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi tiket duplikat telah berubah.', (int) $duplicate->revision);
        }

        if ((string) $primary->state === 'merged') {
            throw ProblemException::conflict('INVALID_TICKET_STATE', 'Tiket induk berstatus merged tidak dapat menerima penggabungan.');
        }
        if (in_array((string) $duplicate->state, ['merged', 'closed'], true)) {
            throw ProblemException::conflict('INVALID_DUPLICATE_STATE', "Tiket duplikat berstatus '{$duplicate->state}' tidak dapat digabungkan.");
        }

        $primaryTs = CarbonImmutable::parse((string) $primary->first_report_at)->utc();
        $dupTs = CarbonImmutable::parse((string) $duplicate->first_report_at)->utc();
        $earliestTs = $dupTs->lessThan($primaryTs) ? $dupTs : $primaryTs;

        $newPrimaryRev = ((int) $primary->revision) + 1;
        $newDupRev = ((int) $duplicate->revision) + 1;

        // Pertahankan seluruh baris svc.report & lampiran tanpa menghapus catatan sumber asal
        DB::update(
            'UPDATE svc.report
             SET original_ticket_id = COALESCE(original_ticket_id, ticket_id),
                 ticket_id = ?::uuid
             WHERE ticket_id = ?::uuid AND site_id = ?::uuid',
            [$primaryId, $duplicateId, (string) $primary->site_id]
        );

        DB::update(
            'UPDATE svc.ticket_attachment
             SET ticket_id = ?::uuid
             WHERE ticket_id = ?::uuid AND site_id = ?::uuid',
            [$primaryId, $duplicateId, (string) $primary->site_id]
        );

        DB::update(
            "UPDATE svc.ticket
             SET state = 'merged',
                 merged_into_id = ?::uuid,
                 revision = ?
             WHERE id = ?::uuid",
            [$primaryId, $newDupRev, $duplicateId]
        );

        DB::update(
            'UPDATE svc.ticket
             SET first_report_at = ?::timestamptz,
                 revision = ?
             WHERE id = ?::uuid',
            [$earliestTs->toIso8601String(), $newPrimaryRev, $primaryId]
        );

        DB::insert(
            "INSERT INTO svc.timeline (
                client_id, site_id, ticket_id, event, occurred_at, actor, reason
            ) VALUES (?::uuid, ?::uuid, ?::uuid, 'merged', clock_timestamp(), ?::uuid, ?)",
            [$mandate->clientId, (string) $primary->site_id, $primaryId, $mandate->mandateId, $reason]
        );

        $this->writeAudit($mandate, (string) $primary->site_id, 'TIK03', 'ticket', $primaryId, $newPrimaryRev, [
            'first_report_at' => $primaryTs->toIso8601String(),
            'revision' => (int) $primary->revision,
        ], [
            'merged_duplicate_id' => $duplicateId,
            'first_report_at' => $earliestTs->toIso8601String(),
            'revision' => $newPrimaryRev,
        ], $reason, $requestId);

        $updated = DB::selectOne(
            'SELECT id, number, site_id, state, revision, first_report_at, priority, symptom, impact
             FROM svc.ticket WHERE id = ?::uuid',
            [$primaryId]
        );

        return $this->formatTicket($updated);
    }

    /**
     * @return array{job_id: string, state: string}
     */
    public function retryOutboxMessage(
        MandateContext $mandate,
        string $requestId,
        string $eventId,
        string $reason,
    ): array {
        $outbox = DB::selectOne(
            'SELECT id, site_id, attempts, state FROM bridge.outbox WHERE id = ?::uuid FOR UPDATE',
            [$eventId]
        );
        if ($outbox === null) {
            throw ProblemException::notFound('Pekerjaan pengiriman outbox tidak ditemukan pada cakupan outlet Anda.');
        }

        $nextAttempt = ((int) $outbox->attempts) + 1;
        DB::update(
            "UPDATE bridge.outbox
             SET state = 'pending',
                 attempts = ?,
                 next_at = clock_timestamp()
             WHERE id = ?::uuid",
            [$nextAttempt, $eventId]
        );

        DB::insert(
            "INSERT INTO bridge.attempt (
                client_id, site_id, outbox_id, attempt, status
            ) VALUES (?::uuid, ?::uuid, ?::uuid, ?, 'requeued')",
            [$mandate->clientId, (string) $outbox->site_id, $eventId, $nextAttempt]
        );

        $this->writeAudit($mandate, (string) $outbox->site_id, 'TIK04', 'outbox', $eventId, $nextAttempt, [
            'state' => (string) $outbox->state,
        ], [
            'state' => 'pending',
            'attempt' => $nextAttempt,
        ], $reason, $requestId);

        return [
            'job_id' => $eventId,
            'state' => 'queued',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function triageTicket(
        MandateContext $mandate,
        string $requestId,
        string $ticketId,
        int $baseRevision,
        string $priority,
        string $picId,
        string $reason,
        bool $inspectionNeeded,
    ): array {
        $ticket = DB::selectOne(
            'SELECT id, site_id, state, revision, priority FROM svc.ticket WHERE id = ?::uuid FOR UPDATE',
            [$ticketId]
        );
        if ($ticket === null) {
            throw ProblemException::notFound('Tiket tidak ditemukan dalam cakupan outlet Anda.');
        }

        $currentRev = (int) $ticket->revision;
        if ($currentRev !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi tiket telah berubah.', $currentRev);
        }
        if (in_array((string) $ticket->state, ['closed', 'merged'], true)) {
            throw ProblemException::conflict('INVALID_TICKET_STATE', "Tiket berstatus '{$ticket->state}' tidak dapat ditriase.");
        }

        $picCheck = DB::selectOne(
            "SELECT iam.person_has_role_at_site(?::uuid, ?::uuid, ?::uuid, ARRAY['TP']) AS ok",
            [$picId, $mandate->clientId, (string) $ticket->site_id]
        );
        if ($picCheck === null || ! (bool) $picCheck->ok) {
            throw ProblemException::forbidden(
                'PIC tujuan tidak memiliki mandat TP aktif pada outlet tiket ini.',
                'INVALID_PIC_MANDATE'
            );
        }

        $newState = (string) $ticket->state === 'reported' ? 'triaged' : (string) $ticket->state;
        $newRevision = $currentRev + 1;

        DB::update(
            'UPDATE svc.ticket
             SET priority = ?,
                 pic_id = ?::uuid,
                 inspection_needed = ?,
                 state = ?,
                 revision = ?
             WHERE id = ?::uuid',
            [$priority, $picId, $inspectionNeeded, $newState, $newRevision, $ticketId]
        );

        DB::insert(
            "INSERT INTO svc.timeline (
                client_id, site_id, ticket_id, event, occurred_at, actor, reason
            ) VALUES (?::uuid, ?::uuid, ?::uuid, 'triaged', clock_timestamp(), ?::uuid, ?)",
            [$mandate->clientId, (string) $ticket->site_id, $ticketId, $mandate->mandateId, $reason]
        );

        $this->writeAudit($mandate, (string) $ticket->site_id, 'TIK05', 'ticket', $ticketId, $newRevision, [
            'state' => (string) $ticket->state,
            'priority' => $ticket->priority,
            'revision' => $currentRev,
        ], [
            'state' => $newState,
            'priority' => $priority,
            'pic_id' => $picId,
            'inspection_needed' => $inspectionNeeded,
        ], $reason, $requestId);

        $updated = DB::selectOne(
            'SELECT id, number, site_id, state, revision, first_report_at, priority, symptom, impact
             FROM svc.ticket WHERE id = ?::uuid',
            [$ticketId]
        );

        return $this->formatTicket($updated);
    }

    /**
     * @return array<string, mixed>
     */
    public function resolveTicket(
        MandateContext $mandate,
        string $requestId,
        string $ticketId,
        int $baseRevision,
        string $reason,
    ): array {
        $ticket = DB::selectOne(
            'SELECT id, site_id, state, revision FROM svc.ticket WHERE id = ?::uuid FOR UPDATE',
            [$ticketId]
        );
        if ($ticket === null) {
            throw ProblemException::notFound('Tiket tidak ditemukan dalam cakupan outlet Anda.');
        }

        $currentRev = (int) $ticket->revision;
        if ($currentRev !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi tiket telah berubah.', $currentRev);
        }
        if (in_array((string) $ticket->state, ['closed', 'merged'], true)) {
            throw ProblemException::conflict('INVALID_TICKET_STATE', "Tiket berstatus '{$ticket->state}' tidak dapat ditutup.");
        }

        // T14: Tiket induk tidak boleh ditutup apabila masih ada WO aktif yang belum diterima (accepted/cancelled)
        $incompleteWoRow = DB::selectOne(
            "SELECT count(*)::int AS cnt FROM field.wo WHERE ticket_id = ?::uuid AND state NOT IN ('accepted', 'cancelled')",
            [$ticketId]
        );
        $incompleteCount = (int) ($incompleteWoRow->cnt ?? 0);
        if ($incompleteCount > 0) {
            throw ProblemException::conflict(
                'INCOMPLETE_WORK_ORDERS',
                "Tiket belum dapat ditutup karena masih terdapat {$incompleteCount} perintah kerja yang belum diterima."
            );
        }

        $newRevision = $currentRev + 1;
        DB::update(
            "UPDATE svc.ticket
             SET state = 'closed',
                 closure_reason = ?,
                 closed_at = clock_timestamp(),
                 revision = ?
             WHERE id = ?::uuid",
            [$reason, $newRevision, $ticketId]
        );

        DB::insert(
            "INSERT INTO svc.timeline (
                client_id, site_id, ticket_id, event, occurred_at, actor, reason
            ) VALUES (?::uuid, ?::uuid, ?::uuid, 'closed', clock_timestamp(), ?::uuid, ?)",
            [$mandate->clientId, (string) $ticket->site_id, $ticketId, $mandate->mandateId, $reason]
        );

        $this->writeAudit($mandate, (string) $ticket->site_id, 'TIK05', 'ticket', $ticketId, $newRevision, [
            'state' => (string) $ticket->state,
            'revision' => $currentRev,
        ], [
            'state' => 'closed',
            'revision' => $newRevision,
        ], $reason, $requestId);

        $updated = DB::selectOne(
            'SELECT id, number, site_id, state, revision, first_report_at, priority, symptom, impact
             FROM svc.ticket WHERE id = ?::uuid',
            [$ticketId]
        );

        return $this->formatTicket($updated);
    }

    /**
     * SLA01: Pengesahan dua pihak (OW + PK) atas parameter K03 pada versi kontrak.
     *
     * @return array{id: string, state: string, revision: int}
     */
    public function approveSla(
        MandateContext $mandate,
        string $requestId,
        string $termsId,
        int $baseRevision,
        string $proofId,
        string $settingId,
    ): array {
        $terms = DB::selectOne(
            'SELECT id, client_id, row_revision, sla_state, sla_setting_id, sla_ow_approved_by, sla_pk_approved_by
             FROM nr.terms WHERE id = ?::uuid FOR UPDATE',
            [$termsId]
        );
        if ($terms === null) {
            throw ProblemException::notFound('Versi kontrak tidak ditemukan dalam cakupan klien Anda.');
        }

        $currentRev = (int) $terms->row_revision;
        if ($currentRev !== $baseRevision) {
            throw ProblemException::conflict('STALE_REVISION', 'Revisi versi kontrak telah berubah.', $currentRev);
        }

        $setting = DB::selectOne(
            'SELECT s.id, s.value_json, p.code AS param_code
             FROM nr.setting s
             JOIN iam.parameter p ON p.id = s.parameter_id
             WHERE s.id = ?::uuid
               AND s.client_id = ?::uuid
               AND s.withdrawn_at IS NULL',
            [$settingId, (string) $terms->client_id]
        );
        if ($setting === null || (string) $setting->param_code !== 'K03') {
            throw ProblemException::conflict(
                'INVALID_K03_SETTING',
                'Pengaturan SLA wajib merujuk keputusan parameter K03 yang aktif pada klien ini.'
            );
        }

        // Apabila pihak lain menyetujui setting_id yang berbeda, setel ulang persetujuan sebelah agar satu acuan tunggal
        $priorSetting = $terms->sla_setting_id !== null ? (string) $terms->sla_setting_id : null;
        $owBy = ($priorSetting === $settingId && $terms->sla_ow_approved_by !== null) ? (string) $terms->sla_ow_approved_by : null;
        $pkBy = ($priorSetting === $settingId && $terms->sla_pk_approved_by !== null) ? (string) $terms->sla_pk_approved_by : null;

        if ($mandate->roleCode === 'OW') {
            if ($pkBy !== null && strtolower($pkBy) === strtolower($mandate->personId)) {
                throw ProblemException::forbidden('OW dan PK pengesah SLA harus dua identitas berbeda.', 'CONFLICT_OF_INTEREST');
            }
            $owBy = $mandate->personId;
        } else {
            if ($owBy !== null && strtolower($owBy) === strtolower($mandate->personId)) {
                throw ProblemException::forbidden('OW dan PK pengesah SLA harus dua identitas berbeda.', 'CONFLICT_OF_INTEREST');
            }
            $pkBy = $mandate->personId;
        }

        $slaState = ($owBy !== null && $pkBy !== null) ? 'sla_active' : 'sla_partially_approved';
        $newRevision = $currentRev + 1;
        $slaJson = $slaState === 'sla_active' ? (string) $setting->value_json : null;

        DB::update(
            'UPDATE nr.terms
             SET sla_setting_id = ?::uuid,
                 sla_ow_approved_by = ?::uuid,
                 sla_ow_proof_id = CASE WHEN ? = \'OW\' THEN ?::uuid ELSE sla_ow_proof_id END,
                 sla_pk_approved_by = ?::uuid,
                 sla_pk_proof_id = CASE WHEN ? = \'PK\' THEN ?::uuid ELSE sla_pk_proof_id END,
                 sla_state = ?,
                 sla = COALESCE(?::jsonb, sla),
                 row_revision = ?
             WHERE id = ?::uuid',
            [
                $settingId,
                $owBy,
                $mandate->roleCode,
                $proofId,
                $pkBy,
                $mandate->roleCode,
                $proofId,
                $slaState,
                $slaJson,
                $newRevision,
                $termsId,
            ]
        );

        $this->writeAudit($mandate, $mandate->siteId, 'SLA01', 'terms', $termsId, $newRevision, [
            'sla_state' => (string) $terms->sla_state,
            'revision' => $currentRev,
        ], [
            'sla_state' => $slaState,
            'setting_id' => $settingId,
            'revision' => $newRevision,
        ], 'approve_sla_k03', $requestId);

        return [
            'id' => $termsId,
            'state' => $slaState,
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array{id: string, event: string, occurred_at: string}
     */
    public function recordTimelineEvent(
        MandateContext $mandate,
        string $requestId,
        string $ticketId,
        string $event,
        string $occurredAt,
        ?string $note,
    ): array {
        $ticket = DB::selectOne(
            'SELECT id, site_id, state, revision, first_report_at FROM svc.ticket WHERE id = ?::uuid FOR UPDATE',
            [$ticketId]
        );
        if ($ticket === null) {
            throw ProblemException::notFound('Tiket tidak ditemukan dalam cakupan outlet Anda.');
        }

        $occurred = CarbonImmutable::parse($occurredAt)->utc();
        $firstReport = CarbonImmutable::parse((string) $ticket->first_report_at)->utc();
        if ($occurred->lessThan($firstReport)) {
            throw ProblemException::validation('Waktu kejadian operasional tidak boleh mendahului waktu laporan pertama.', [
                ['field' => 'occurred_at', 'message' => 'Tidak boleh lebih awal dari first_report_at tiket.'],
            ]);
        }

        $timelineId = (string) Str::uuid();
        DB::insert(
            'INSERT INTO svc.timeline (
                id, client_id, site_id, ticket_id, event, occurred_at, actor, reason
            ) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::timestamptz, ?::uuid, ?)',
            [
                $timelineId,
                $mandate->clientId,
                (string) $ticket->site_id,
                $ticketId,
                $event,
                $occurred->toIso8601String(),
                $mandate->mandateId,
                $note,
            ]
        );

        $currentState = (string) $ticket->state;
        $nextState = $currentState;
        if (in_array($event, ['response', 'arrival'], true) && $currentState === 'triaged') {
            $nextState = 'active';
        } elseif ($event === 'restoration' && in_array($currentState, ['triaged', 'active'], true)) {
            $nextState = 'restored';
        }

        if ($nextState !== $currentState) {
            DB::update(
                'UPDATE svc.ticket SET state = ?, revision = revision + 1 WHERE id = ?::uuid',
                [$nextState, $ticketId]
            );
        }

        $this->writeAudit($mandate, (string) $ticket->site_id, 'SLA02', 'timeline', $timelineId, 1, null, [
            'ticket_id' => $ticketId,
            'event' => $event,
            'occurred_at' => $occurred->toIso8601String(),
        ], $note ?? "record_{$event}", $requestId);

        return [
            'id' => $timelineId,
            'event' => $event,
            'occurred_at' => $occurred->toIso8601String(),
        ];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    public function queryTimeline(
        string $ticketId,
        ?string $afterOccurredAt,
        ?string $afterId,
        int $limit,
    ): array {
        $ticket = DB::selectOne('SELECT id FROM svc.ticket WHERE id = ?::uuid', [$ticketId]);
        if ($ticket === null) {
            throw ProblemException::notFound('Tiket tidak ditemukan dalam cakupan outlet Anda.');
        }

        $sql = 'SELECT id, event, occurred_at
                FROM svc.timeline
                WHERE ticket_id = ?::uuid';
        $bindings = [$ticketId];

        if ($afterOccurredAt !== null && $afterId !== null) {
            $sql .= ' AND (occurred_at < ?::timestamptz OR (occurred_at = ?::timestamptz AND id < ?::uuid))';
            $bindings[] = $afterOccurredAt;
            $bindings[] = $afterOccurredAt;
            $bindings[] = $afterId;
        }

        $sql .= ' ORDER BY occurred_at DESC, id DESC LIMIT ?';
        $bindings[] = $limit + 1;

        $raw = DB::select($sql, $bindings);
        $hasMore = count($raw) > $limit;
        if ($hasMore) {
            array_pop($raw);
        }

        $rows = [];
        foreach ($raw as $row) {
            $rows[] = [
                'id' => (string) $row->id,
                'event' => (string) $row->event,
                'occurred_at' => CarbonImmutable::parse((string) $row->occurred_at)->toIso8601String(),
            ];
        }

        return [
            'rows' => $rows,
            'has_more' => $hasMore,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createPause(
        MandateContext $mandate,
        string $requestId,
        string $ticketId,
        string $clockType,
        string $startedAt,
        ?string $endedAt,
        string $reason,
        string $proofId,
    ): array {
        $ticket = DB::selectOne('SELECT id, site_id FROM svc.ticket WHERE id = ?::uuid', [$ticketId]);
        if ($ticket === null) {
            throw ProblemException::notFound('Tiket tidak ditemukan dalam cakupan outlet Anda.');
        }

        $startIso = CarbonImmutable::parse($startedAt)->utc()->toIso8601String();
        $endIso = $endedAt !== null ? CarbonImmutable::parse($endedAt)->utc()->toIso8601String() : null;

        $pauseId = (string) Str::uuid();
        DB::insert(
            "INSERT INTO svc.pause (
                id, client_id, site_id, ticket_id, clock_type, started_at, ended_at,
                reason, proof_id, state, revision, requested_by
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?::timestamptz, ?::timestamptz,
                ?, ?::uuid, 'pending', 1, ?::uuid
            )",
            [
                $pauseId,
                $mandate->clientId,
                (string) $ticket->site_id,
                $ticketId,
                $clockType,
                $startIso,
                $endIso,
                $reason,
                $proofId,
                $mandate->personId,
            ]
        );

        $this->writeAudit($mandate, (string) $ticket->site_id, 'SLA03', 'pause', $pauseId, 1, null, [
            'ticket_id' => $ticketId,
            'clock' => $clockType,
            'started_at' => $startIso,
            'ended_at' => $endIso,
            'state' => 'pending',
        ], $reason, $requestId);

        return [
            'id' => $pauseId,
            'state' => 'pending',
            'revision' => 1,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function reviewPause(
        MandateContext $mandate,
        string $requestId,
        string $pauseId,
        string $decision,
        string $endedAt,
        string $reason,
    ): array {
        $pause = DB::selectOne(
            'SELECT id, site_id, ticket_id, clock_type, started_at, state, revision, requested_by
             FROM svc.pause WHERE id = ?::uuid FOR UPDATE',
            [$pauseId]
        );
        if ($pause === null) {
            throw ProblemException::notFound('Pengajuan jeda SLA tidak ditemukan dalam cakupan outlet Anda.');
        }

        if ($pause->requested_by !== null && strtolower((string) $pause->requested_by) === strtolower($mandate->personId)) {
            throw ProblemException::forbidden(
                'Pelanggaran independensi (SLA03): pemohon jeda SLA tidak dapat menyetujui pengajuannya sendiri.',
                'CONFLICT_OF_INTEREST'
            );
        }

        if ((string) $pause->state !== 'pending') {
            throw ProblemException::conflict('PAUSE_ALREADY_DECIDED', "Jeda SLA telah diputuskan ('{$pause->state}').");
        }

        $startCarbon = CarbonImmutable::parse((string) $pause->started_at)->utc();
        $endCarbon = CarbonImmutable::parse($endedAt)->utc();
        if (! $endCarbon->greaterThan($startCarbon)) {
            throw ProblemException::validation('Waktu akhir jeda harus lebih besar dari waktu mulai jeda.', [
                ['field' => 'ended_at', 'message' => 'ended_at harus setelah started_at.'],
            ]);
        }

        $newState = $decision === 'approve' ? 'approved' : 'rejected';
        $newRevision = ((int) $pause->revision) + 1;
        $approvedBy = $decision === 'approve' ? $mandate->mandateId : null;

        DB::update(
            'UPDATE svc.pause
             SET state = ?,
                 ended_at = ?::timestamptz,
                 approved_by = ?::uuid,
                 decision_reason = ?,
                 decided_at = clock_timestamp(),
                 revision = ?
             WHERE id = ?::uuid',
            [$newState, $endCarbon->toIso8601String(), $approvedBy, $reason, $newRevision, $pauseId]
        );

        // Evaluasi union jeda tumpang-tindih (T17) pada tiket terkait untuk jejak audit
        $ticket = DB::selectOne('SELECT first_report_at FROM svc.ticket WHERE id = ?::uuid', [(string) $pause->ticket_id]);
        $approvedRows = DB::select(
            "SELECT started_at, ended_at
             FROM svc.pause
             WHERE ticket_id = ?::uuid AND clock_type = ? AND state = 'approved' AND ended_at IS NOT NULL",
            [(string) $pause->ticket_id, (string) $pause->clock_type]
        );
        $intervals = [];
        foreach ($approvedRows as $ar) {
            $intervals[] = [
                'start' => CarbonImmutable::parse((string) $ar->started_at)->getTimestamp(),
                'end' => CarbonImmutable::parse((string) $ar->ended_at)->getTimestamp(),
            ];
        }
        $winStart = $ticket !== null ? CarbonImmutable::parse((string) $ticket->first_report_at)->getTimestamp() : $startCarbon->getTimestamp();
        $winEnd = max($winStart, $endCarbon->getTimestamp());
        $slaSummary = SlaClockCalculator::evaluateWindow($winStart, $winEnd, $intervals);

        $this->writeAudit($mandate, (string) $pause->site_id, 'SLA03', 'pause', $pauseId, $newRevision, [
            'state' => 'pending',
        ], [
            'state' => $newState,
            'ended_at' => $endCarbon->toIso8601String(),
            'union_paused_seconds' => $slaSummary['paused_seconds'],
            'net_elapsed_seconds' => $slaSummary['net_seconds'],
        ], $reason, $requestId);

        return [
            'id' => $pauseId,
            'state' => $newState,
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array{job_id: string, state: string}
     */
    public function escalateTicket(
        MandateContext $mandate,
        string $requestId,
        string $ticketId,
        string $reason,
    ): array {
        $ticket = DB::selectOne(
            'SELECT id, number, site_id, priority, state FROM svc.ticket WHERE id = ?::uuid',
            [$ticketId]
        );
        if ($ticket === null) {
            throw ProblemException::notFound('Tiket tidak ditemukan dalam cakupan outlet Anda.');
        }

        $outboxId = (string) Str::uuid();
        DB::insert(
            "INSERT INTO svc.timeline (
                client_id, site_id, ticket_id, event, occurred_at, actor, reason
            ) VALUES (?::uuid, ?::uuid, ?::uuid, 'escalated', clock_timestamp(), ?::uuid, ?)",
            [$mandate->clientId, (string) $ticket->site_id, $ticketId, $mandate->mandateId, $reason]
        );

        DB::insert(
            "INSERT INTO bridge.outbox (
                id, client_id, site_id, event_key, kind, payload
            ) VALUES (?::uuid, ?::uuid, ?::uuid, ?, 'ticket.escalated', ?::jsonb)",
            [
                $outboxId,
                $mandate->clientId,
                (string) $ticket->site_id,
                'ticket.escalated/'.$ticketId.'/'.$requestId,
                json_encode([
                    'ticket_id' => $ticketId,
                    'number' => (string) $ticket->number,
                    'priority' => $ticket->priority,
                    'reason' => $reason,
                    'cost_authority_expanded' => false,
                ], JSON_THROW_ON_ERROR),
            ]
        );

        DB::insert(
            'INSERT INTO bridge.notice (
                client_id, site_id, recipient, outbox_id, title
            ) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?)',
            [
                $mandate->clientId,
                (string) $ticket->site_id,
                $mandate->personId,
                $outboxId,
                'Eskalasi SLA Tiket '.(string) $ticket->number,
            ]
        );

        $this->writeAudit($mandate, (string) $ticket->site_id, 'SLA04', 'ticket', $ticketId, 1, null, [
            'outbox_id' => $outboxId,
            'cost_authority_expanded' => false,
        ], $reason, $requestId);

        return [
            'job_id' => $outboxId,
            'state' => 'queued',
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function createWarrantyClaim(
        MandateContext $mandate,
        string $requestId,
        string $ticketId,
        string $originalWoId,
        string $assetId,
        string $point,
        string $proofId,
    ): array {
        $ticket = DB::selectOne(
            'SELECT t.id, t.site_id, (t.first_report_at AT TIME ZONE s.timezone)::date AS report_date
             FROM svc.ticket t
             JOIN nr.site s ON s.id = t.site_id AND s.client_id = t.client_id
             WHERE t.id = ?::uuid',
            [$ticketId]
        );
        if ($ticket === null) {
            throw ProblemException::notFound('Tiket tidak ditemukan dalam cakupan outlet Anda.');
        }

        $wo = DB::selectOne(
            'SELECT id FROM field.wo WHERE id = ?::uuid AND site_id = ?::uuid',
            [$originalWoId, (string) $ticket->site_id]
        );
        if ($wo === null) {
            throw ProblemException::notFound('Perintah kerja (WO) asal tidak ditemukan pada outlet ini.');
        }

        $asset = DB::selectOne(
            'SELECT id FROM assets.asset WHERE id = ?::uuid AND site_id = ?::uuid',
            [$assetId, (string) $ticket->site_id]
        );
        if ($asset === null) {
            throw ProblemException::notFound('Aset tidak ditemukan pada outlet ini.');
        }

        // Cari garansi aktif yang cocok pada (wo_id, asset_id, point) tanpa menolak klaim otomatis (fail-safe K04)
        $matchedWarranty = DB::selectOne(
            'SELECT id FROM svc.warranty
             WHERE site_id = ?::uuid
               AND wo_id = ?::uuid
               AND asset_id = ?::uuid
               AND lower(btrim(point)) = lower(btrim(?))
               AND ?::date BETWEEN starts_on AND ends_on
             ORDER BY ends_on DESC
             LIMIT 1',
            [(string) $ticket->site_id, $originalWoId, $assetId, $point, (string) $ticket->report_date]
        );

        $claimId = (string) Str::uuid();
        DB::insert(
            "INSERT INTO svc.warranty_claim (
                id, client_id, site_id, ticket_id, original_wo_id, asset_id, warranty_id,
                point, proof_id, requested_by, state, revision
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid,
                ?, ?::uuid, ?::uuid, 'pending_review', 1
            )",
            [
                $claimId,
                $mandate->clientId,
                (string) $ticket->site_id,
                $ticketId,
                $originalWoId,
                $assetId,
                $matchedWarranty !== null ? (string) $matchedWarranty->id : null,
                $point,
                $proofId,
                $mandate->personId,
            ]
        );

        $this->writeAudit($mandate, (string) $ticket->site_id, 'SLA05', 'warranty_claim', $claimId, 1, null, [
            'ticket_id' => $ticketId,
            'original_wo_id' => $originalWoId,
            'asset_id' => $assetId,
            'point' => $point,
            'matched_warranty_id' => $matchedWarranty !== null ? (string) $matchedWarranty->id : null,
        ], 'submit_warranty_claim', $requestId);

        return [
            'id' => $claimId,
            'state' => 'pending_review',
            'revision' => 1,
        ];
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function decideWarrantyClaim(
        MandateContext $mandate,
        string $requestId,
        string $claimId,
        string $decision,
        string $reason,
        string $proofId,
    ): array {
        $claim = DB::selectOne(
            'SELECT id, site_id, warranty_id, state, revision
             FROM svc.warranty_claim WHERE id = ?::uuid FOR UPDATE',
            [$claimId]
        );
        if ($claim === null) {
            throw ProblemException::notFound('Klaim garansi tidak ditemukan dalam cakupan outlet Anda.');
        }

        if ((string) $claim->state !== 'pending_review') {
            throw ProblemException::conflict(
                'CLAIM_ALREADY_DECIDED',
                "Klaim garansi telah diputuskan dengan status '{$claim->state}'."
            );
        }

        if ($decision === 'covered' && $claim->warranty_id === null) {
            throw ProblemException::conflict(
                'WARRANTY_NOT_ELIGIBLE',
                'Klaim tidak dapat diputuskan covered karena tidak ada garansi aktif (30/90 hari) pada unit aset dan titik kerja tersebut.'
            );
        }

        $newRevision = ((int) $claim->revision) + 1;
        DB::update(
            'UPDATE svc.warranty_claim
             SET state = ?,
                 decided_by = ?::uuid,
                 decision_reason = ?,
                 decision_proof_id = ?::uuid,
                 decided_at = clock_timestamp(),
                 revision = ?
             WHERE id = ?::uuid',
            [$decision, $mandate->mandateId, $reason, $proofId, $newRevision, $claimId]
        );

        $this->writeAudit($mandate, (string) $claim->site_id, 'SLA05', 'warranty_claim', $claimId, $newRevision, [
            'state' => 'pending_review',
        ], [
            'state' => $decision,
            'proof_id' => $proofId,
        ], $reason, $requestId);

        return [
            'id' => $claimId,
            'state' => $decision,
            'revision' => $newRevision,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatTicket(object $row): array
    {
        $ticket = [
            'id' => (string) $row->id,
            'number' => (string) $row->number,
            'site_id' => (string) $row->site_id,
            'state' => (string) $row->state,
            'revision' => (int) $row->revision,
            'first_report_at' => CarbonImmutable::parse((string) $row->first_report_at)->toIso8601String(),
            'symptom' => (string) $row->symptom,
            'impact' => (string) ($row->impact ?? ''),
        ];
        if ($row->priority !== null && $row->priority !== '') {
            $ticket['priority'] = (string) $row->priority;
        }

        return $ticket;
    }

    /**
     * @param  array<string, mixed>|null  $oldValue
     * @param  array<string, mixed>  $newValue
     */
    private function writeAudit(
        MandateContext $mandate,
        string $siteId,
        string $action,
        string $objectType,
        string $objectId,
        int $revision,
        ?array $oldValue,
        array $newValue,
        string $reason,
        string $requestId,
    ): void {
        DB::insert(
            'INSERT INTO iam.audit (
                client_id, site_id, actor, person_id, role_code, action, object_type, object_id,
                revision, old_value, new_value, reason, request_id
            ) VALUES (
                ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, ?, ?, ?::uuid,
                ?, ?::jsonb, ?::jsonb, ?, ?::uuid
            )',
            [
                $mandate->clientId,
                $siteId,
                $mandate->mandateId,
                $mandate->personId,
                $mandate->roleCode,
                $action,
                $objectType,
                $objectId,
                $revision,
                $oldValue !== null ? json_encode($oldValue, JSON_THROW_ON_ERROR) : null,
                json_encode($newValue, JSON_THROW_ON_ERROR),
                $reason,
                $requestId,
            ]
        );
    }
}
