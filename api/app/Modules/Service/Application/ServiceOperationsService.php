<?php

declare(strict_types=1);

namespace App\Modules\Service\Application;

use App\Modules\Delivery\Domain\EvidenceFileVerifierPort;
use App\Modules\Identity\Application\TransactionalMandateRunner;
use App\Modules\Identity\Domain\IdentityGatewayPort;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Service\Domain\CorrectiveTicketPort;
use App\Modules\Service\Infrastructure\PgServiceOperationsRepository;
use Carbon\CarbonImmutable;
use Throwable;

final class ServiceOperationsService implements CorrectiveTicketPort
{
    public function __construct(
        private readonly IdentityGatewayPort $gateway,
        private readonly PgServiceOperationsRepository $repository,
        private readonly EvidenceFileVerifierPort $evidenceVerifier,
    ) {}

    public function openPreventiveDefectTicket(
        MandateContext $mandate,
        string $requestId,
        string $coverageId,
        string $assetId,
        string $scheduleId,
        string $defectSummary,
        ?string $proofId,
    ): string {
        return $this->repository->createPreventiveDefectTicket(
            mandate: $mandate,
            requestId: $requestId,
            coverageId: $coverageId,
            assetId: $assetId,
            scheduleId: $scheduleId,
            defectSummary: $defectSummary,
            proofId: $proofId,
        );
    }

    public function verifyWhatsAppChallenge(?string $mode, ?string $challenge, ?string $verifyToken): string
    {
        if ($mode !== 'subscribe' || $challenge === null || trim($challenge) === '') {
            throw ProblemException::badRequest('Parameter hub.mode=subscribe dan hub.challenge wajib disertakan.');
        }

        $expectedToken = (string) config('nataraksa.whatsapp_verify_token', '');
        if ($verifyToken !== null && $expectedToken !== '' && ! hash_equals($expectedToken, $verifyToken)) {
            throw ProblemException::forbidden('Token verifikasi webhook WhatsApp tidak cocok.', 'INVALID_VERIFY_TOKEN');
        }

        return $challenge;
    }

    public function receiveWhatsAppWebhook(string $rawBody, ?string $signatureHeader): void
    {
        $secret = (string) config('nataraksa.whatsapp_app_secret', '');
        if ($secret === '' || $signatureHeader === null || ! str_starts_with($signatureHeader, 'sha256=')) {
            throw ProblemException::forbidden('Tanda tangan HMAC webhook WhatsApp tidak tersedia.', 'INVALID_WEBHOOK_SIGNATURE');
        }

        $expectedSig = 'sha256='.hash_hmac('sha256', $rawBody, $secret);
        if (! hash_equals($expectedSig, trim($signatureHeader))) {
            throw ProblemException::forbidden('Tanda tangan HMAC webhook WhatsApp tidak sah.', 'INVALID_WEBHOOK_SIGNATURE');
        }

        $decoded = json_decode($rawBody, true);
        if (! is_array($decoded) || array_is_list($decoded)) {
            throw ProblemException::badRequest('Payload webhook harus berupa objek JSON.');
        }

        if (($decoded['object'] ?? null) !== 'whatsapp_business_account') {
            throw ProblemException::validation('Objek webhook bukan whatsapp_business_account.', [
                ['field' => 'object', 'message' => 'Harus bernilai whatsapp_business_account.'],
            ]);
        }

        $entries = $decoded['entry'] ?? null;
        if (! is_array($entries) || ! array_is_list($entries) || $entries === []) {
            throw ProblemException::validation('Daftar entry webhook tidak boleh kosong.', [
                ['field' => 'entry', 'message' => 'Minimal 1 entry perubahan diperlukan.'],
            ]);
        }

        foreach ($entries as $eIdx => $entry) {
            if (! is_array($entry) || ! is_string($entry['id'] ?? null) || trim($entry['id']) === '') {
                throw ProblemException::validation('Entry webhook tidak memiliki id yang sah.', [
                    ['field' => "entry.{$eIdx}.id", 'message' => 'Wajib teks non-kosong.'],
                ]);
            }
            $changes = $entry['changes'] ?? null;
            if (! is_array($changes) || ! array_is_list($changes) || $changes === []) {
                throw ProblemException::validation('Entry webhook wajib memiliki changes.', [
                    ['field' => "entry.{$eIdx}.changes", 'message' => 'Minimal 1 change diperlukan.'],
                ]);
            }
            foreach ($changes as $cIdx => $ch) {
                if (! is_array($ch) || ! is_string($ch['field'] ?? null) || ! is_array($ch['value'] ?? null)) {
                    throw ProblemException::validation('Struktur change webhook tidak sah.', [
                        ['field' => "entry.{$eIdx}.changes.{$cIdx}", 'message' => 'Wajib memiliki field dan objek value.'],
                    ]);
                }
            }
        }

        $this->repository->ingestWhatsAppWebhook($decoded);
    }

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor?: string}
     */
    public function pendingMessages(
        SessionContext $session,
        string $mandateId,
        ?string $cursor,
        mixed $limitRaw,
    ): array {
        $limit = $this->parseLimit($limitRaw);

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['TIK02', 'inbox.list'],
            candidateRoles: ['OP', 'TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($cursor, $limit): array {
                $afterTs = null;
                $afterId = null;
                if ($cursor !== null && $cursor !== '') {
                    [$afterTs, $afterId] = $this->decodeCursor($cursor, $mandate->personId, 'inbox:'.$mandate->clientId);
                }

                $res = $this->repository->queryPendingInbox($afterTs, $afterId, $limit);
                $out = ['items' => $res['rows']];
                if ($res['has_more'] && $res['rows'] !== []) {
                    $last = $res['rows'][array_key_last($res['rows'])];
                    $out['next_cursor'] = $this->encodeCursor(
                        (string) $last['sent_at'],
                        (string) $last['id'],
                        $mandate->personId,
                        'inbox:'.$mandate->clientId
                    );
                }

                return $out;
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function verifySender(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $messageIdRaw,
        array $input,
    ): array {
        $messageId = TransactionalMandateRunner::assertValidUuid($messageIdRaw, 'messageId');
        $siteRaw = $input['site_id'] ?? null;
        if (! is_string($siteRaw)) {
            throw ProblemException::validation('site_id wajib berupa UUID.', [
                ['field' => 'site_id', 'message' => 'Wajib berupa UUID lokasi.'],
            ]);
        }
        $siteId = TransactionalMandateRunner::assertValidUuid($siteRaw, 'site_id');
        $canonical = $this->canonicalJson(['message_id' => $messageId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'verifySender',
            canonicalPayloadJson: $canonical,
            allowedActions: ['TIK02', 'inbox.verify'],
            candidateRoles: ['OP'],
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($messageId, $siteId, $input, $idempotencyKey): array {
                $violations = [];
                $contactId = $this->checkUuid($input, 'contact_id', $violations);
                $evidenceId = $this->checkUuid($input, 'evidence_id', $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan verifikasi pengirim WhatsApp belum valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $evidenceId, $siteId);

                $record = $this->repository->verifyInboxSender(
                    messageId: $messageId,
                    siteId: $siteId,
                    contactId: (string) $contactId,
                    evidenceId: (string) $evidenceId,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                );

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $messageId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function mergeTickets(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $ticketIdRaw,
        array $input,
    ): array {
        $ticketId = TransactionalMandateRunner::assertValidUuid($ticketIdRaw, 'ticketId');
        $canonical = $this->canonicalJson(['ticket_id' => $ticketId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'mergeTickets',
            canonicalPayloadJson: $canonical,
            allowedActions: ['TIK03', 'ticket.merge'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($ticketId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, 'base_revision', $violations);
                $duplicateId = $this->checkUuid($input, 'duplicate_id', $violations);
                $dupRev = $this->checkRevision($input, 'duplicate_revision', $violations);
                $reason = $this->checkString($input, 'reason', 4000, $violations);

                if ($violations !== []) {
                    throw ProblemException::validation('Masukan penggabungan tiket tidak valid.', $violations);
                }

                $ticket = $this->repository->mergeTickets(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    primaryId: $ticketId,
                    baseRevision: (int) $baseRev,
                    duplicateId: (string) $duplicateId,
                    duplicateRevision: (int) $dupRev,
                    reason: (string) $reason,
                );

                return [
                    'status' => 200,
                    'body' => $ticket,
                    'target_id' => $ticketId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function retryMessage(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $eventIdRaw,
        array $input,
    ): array {
        $eventId = TransactionalMandateRunner::assertValidUuid($eventIdRaw, 'eventId');
        $canonical = $this->canonicalJson(['event_id' => $eventId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'retryMessage',
            canonicalPayloadJson: $canonical,
            allowedActions: ['TIK04', 'outbox.retry'],
            candidateRoles: ['OP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($eventId, $input, $idempotencyKey): array {
                $violations = [];
                $reason = $this->checkString($input, 'reason', 4000, $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Alasan pengiriman ulang outbox wajib diisi.', $violations);
                }

                $task = $this->repository->retryOutboxMessage(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    eventId: $eventId,
                    reason: (string) $reason,
                );

                return [
                    'status' => 202,
                    'body' => $task,
                    'target_id' => $eventId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function triage(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $ticketIdRaw,
        array $input,
    ): array {
        $ticketId = TransactionalMandateRunner::assertValidUuid($ticketIdRaw, 'ticketId');
        $canonical = $this->canonicalJson(['ticket_id' => $ticketId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'triage',
            canonicalPayloadJson: $canonical,
            allowedActions: ['TIK05', 'ticket.triage'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($ticketId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, 'base_revision', $violations);
                $priority = $input['priority'] ?? null;
                if (! is_string($priority) || ! in_array($priority, ['P1', 'P2', 'P3'], true)) {
                    $violations[] = ['field' => 'priority', 'message' => 'Harus bernilai P1, P2, atau P3.'];
                }
                $picId = $this->checkUuid($input, 'pic_id', $violations);
                $reason = $this->checkString($input, 'reason', 4000, $violations);
                $inspectionNeeded = $input['inspection_needed'] ?? null;
                if (! is_bool($inspectionNeeded)) {
                    $violations[] = ['field' => 'inspection_needed', 'message' => 'Wajib bernilai boolean.'];
                }

                if ($violations !== []) {
                    throw ProblemException::validation('Masukan triase tiket belum valid.', $violations);
                }

                $ticket = $this->repository->triageTicket(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    ticketId: $ticketId,
                    baseRevision: (int) $baseRev,
                    priority: (string) $priority,
                    picId: (string) $picId,
                    reason: (string) $reason,
                    inspectionNeeded: (bool) $inspectionNeeded,
                );

                return [
                    'status' => 200,
                    'body' => $ticket,
                    'target_id' => $ticketId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function resolveTicket(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $ticketIdRaw,
        array $input,
    ): array {
        $ticketId = TransactionalMandateRunner::assertValidUuid($ticketIdRaw, 'ticketId');
        $canonical = $this->canonicalJson(['ticket_id' => $ticketId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'resolveTicket',
            canonicalPayloadJson: $canonical,
            allowedActions: ['TIK05', 'ticket.close'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($ticketId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, 'base_revision', $violations);
                $reason = $this->checkString($input, 'reason', 4000, $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan penutupan tiket belum valid.', $violations);
                }

                $ticket = $this->repository->resolveTicket(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    ticketId: $ticketId,
                    baseRevision: (int) $baseRev,
                    reason: (string) $reason,
                );

                return [
                    'status' => 200,
                    'body' => $ticket,
                    'target_id' => $ticketId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function approveSla(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $termsIdRaw,
        array $input,
    ): array {
        $termsId = TransactionalMandateRunner::assertValidUuid($termsIdRaw, 'termsId');
        $canonical = $this->canonicalJson(['terms_id' => $termsId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'approveSla',
            canonicalPayloadJson: $canonical,
            allowedActions: ['SLA01', 'sla.approve'],
            candidateRoles: ['OW', 'PK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($termsId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, 'base_revision', $violations);
                $proofId = $this->checkUuid($input, 'proof_id', $violations);
                $settingId = $this->checkUuid($input, 'setting_id', $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan persetujuan SLA belum valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId);

                $record = $this->repository->approveSla(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    termsId: $termsId,
                    baseRevision: (int) $baseRev,
                    proofId: (string) $proofId,
                    settingId: (string) $settingId,
                );

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $termsId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function recordTime(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $ticketIdRaw,
        array $input,
    ): array {
        $ticketId = TransactionalMandateRunner::assertValidUuid($ticketIdRaw, 'ticketId');
        $canonical = $this->canonicalJson(['ticket_id' => $ticketId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'recordTime',
            canonicalPayloadJson: $canonical,
            allowedActions: ['SLA02', 'timeline.record'],
            candidateRoles: ['OP', 'TP', 'SP', 'TK', 'FL'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($ticketId, $input, $idempotencyKey): array {
                $violations = [];
                $event = $input['event'] ?? null;
                if (! is_string($event) || ! in_array($event, ['response', 'arrival', 'restoration', 'follow_up'], true)) {
                    $violations[] = ['field' => 'event', 'message' => 'Harus response, arrival, restoration, atau follow_up.'];
                }
                $occurredAt = $input['occurred_at'] ?? null;
                if (! is_string($occurredAt) || strtotime($occurredAt) === false) {
                    $violations[] = ['field' => 'occurred_at', 'message' => 'Wajib berformat waktu RFC 3339.'];
                }
                $note = array_key_exists('note', $input) ? $this->checkString($input, 'note', 4000, $violations) : null;

                if ($violations !== []) {
                    throw ProblemException::validation('Masukan pencatatan waktu SLA tidak valid.', $violations);
                }

                $timeline = $this->repository->recordTimelineEvent(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    ticketId: $ticketId,
                    event: (string) $event,
                    occurredAt: (string) $occurredAt,
                    note: $note,
                );

                return [
                    'status' => 201,
                    'body' => $timeline,
                    'target_id' => $timeline['id'],
                ];
            }
        );
    }

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor?: string}
     */
    public function timeline(
        SessionContext $session,
        string $mandateId,
        string $ticketIdRaw,
        ?string $cursor,
        mixed $limitRaw,
    ): array {
        $ticketId = TransactionalMandateRunner::assertValidUuid($ticketIdRaw, 'ticketId');
        $limit = $this->parseLimit($limitRaw);

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['SLA02', 'TIK05', 'TIK01', 'timeline.list'],
            candidateRoles: ['OP', 'TP', 'SP', 'TK', 'FL', 'MK', 'KO'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($ticketId, $cursor, $limit): array {
                $afterTs = null;
                $afterId = null;
                if ($cursor !== null && $cursor !== '') {
                    [$afterTs, $afterId] = $this->decodeCursor($cursor, $mandate->personId, 'timeline:'.$ticketId);
                }

                $res = $this->repository->queryTimeline($ticketId, $afterTs, $afterId, $limit);
                $out = ['items' => $res['rows']];
                if ($res['has_more'] && $res['rows'] !== []) {
                    $last = $res['rows'][array_key_last($res['rows'])];
                    $out['next_cursor'] = $this->encodeCursor(
                        (string) $last['occurred_at'],
                        (string) $last['id'],
                        $mandate->personId,
                        'timeline:'.$ticketId
                    );
                }

                return $out;
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function pause(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $ticketIdRaw,
        array $input,
    ): array {
        $ticketId = TransactionalMandateRunner::assertValidUuid($ticketIdRaw, 'ticketId');
        $canonical = $this->canonicalJson(['ticket_id' => $ticketId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'pause',
            canonicalPayloadJson: $canonical,
            allowedActions: ['SLA03', 'pause.create'],
            candidateRoles: ['SP', 'TK', 'FL', 'TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($ticketId, $input, $idempotencyKey): array {
                $violations = [];
                $clock = $input['clock'] ?? null;
                if (! is_string($clock) || ! in_array($clock, ['response', 'completion'], true)) {
                    $violations[] = ['field' => 'clock', 'message' => 'Harus response atau completion.'];
                }
                $startedAt = $input['started_at'] ?? null;
                if (! is_string($startedAt) || strtotime($startedAt) === false) {
                    $violations[] = ['field' => 'started_at', 'message' => 'Wajib berformat waktu RFC 3339.'];
                }
                $endedAt = null;
                if (array_key_exists('ended_at', $input)) {
                    if (! is_string($input['ended_at']) || strtotime($input['ended_at']) === false) {
                        $violations[] = ['field' => 'ended_at', 'message' => 'Wajib berformat waktu RFC 3339.'];
                    } elseif (is_string($startedAt) && strtotime($startedAt) !== false) {
                        if (! CarbonImmutable::parse($input['ended_at'])->greaterThan(CarbonImmutable::parse($startedAt))) {
                            $violations[] = ['field' => 'ended_at', 'message' => 'ended_at harus lebih besar dari started_at.'];
                        } else {
                            $endedAt = $input['ended_at'];
                        }
                    }
                }
                $reason = $this->checkString($input, 'reason', 4000, $violations);
                $proofId = $this->checkUuid($input, 'proof_id', $violations);

                if ($violations !== []) {
                    throw ProblemException::validation('Masukan pengajuan jeda SLA belum valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);

                $record = $this->repository->createPause(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    ticketId: $ticketId,
                    clockType: (string) $clock,
                    startedAt: (string) $startedAt,
                    endedAt: $endedAt,
                    reason: (string) $reason,
                    proofId: (string) $proofId,
                );

                return [
                    'status' => 201,
                    'body' => $record,
                    'target_id' => $record['id'],
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reviewPause(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $pauseIdRaw,
        array $input,
    ): array {
        $pauseId = TransactionalMandateRunner::assertValidUuid($pauseIdRaw, 'pauseId');
        $canonical = $this->canonicalJson(['pause_id' => $pauseId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'reviewPause',
            canonicalPayloadJson: $canonical,
            allowedActions: ['SLA03', 'pause.review'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($pauseId, $input, $idempotencyKey): array {
                $violations = [];
                $decision = $input['decision'] ?? null;
                if (! is_string($decision) || ! in_array($decision, ['approve', 'reject'], true)) {
                    $violations[] = ['field' => 'decision', 'message' => 'Harus approve atau reject.'];
                }
                $endedAt = $input['ended_at'] ?? null;
                if (! is_string($endedAt) || strtotime($endedAt) === false) {
                    $violations[] = ['field' => 'ended_at', 'message' => 'Wajib berformat waktu RFC 3339.'];
                }
                $reason = $this->checkString($input, 'reason', 4000, $violations);

                if ($violations !== []) {
                    throw ProblemException::validation('Masukan keputusan jeda SLA tidak valid.', $violations);
                }

                $record = $this->repository->reviewPause(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    pauseId: $pauseId,
                    decision: (string) $decision,
                    endedAt: (string) $endedAt,
                    reason: (string) $reason,
                );

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $pauseId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function escalate(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $ticketIdRaw,
        array $input,
    ): array {
        $ticketId = TransactionalMandateRunner::assertValidUuid($ticketIdRaw, 'ticketId');
        $canonical = $this->canonicalJson(['ticket_id' => $ticketId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'escalate',
            canonicalPayloadJson: $canonical,
            allowedActions: ['SLA04', 'ticket.escalate'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($ticketId, $input, $idempotencyKey): array {
                $violations = [];
                $reason = $this->checkString($input, 'reason', 4000, $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Alasan eskalasi SLA wajib diisi.', $violations);
                }

                $task = $this->repository->escalateTicket(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    ticketId: $ticketId,
                    reason: (string) $reason,
                );

                return [
                    'status' => 202,
                    'body' => $task,
                    'target_id' => $ticketId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function claimWarranty(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $ticketIdRaw,
        array $input,
    ): array {
        $ticketId = TransactionalMandateRunner::assertValidUuid($ticketIdRaw, 'ticketId');
        $canonical = $this->canonicalJson(['ticket_id' => $ticketId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'claimWarranty',
            canonicalPayloadJson: $canonical,
            allowedActions: ['SLA05', 'warranty.claim'],
            candidateRoles: ['OP', 'TK', 'MK', 'KO'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($ticketId, $input, $idempotencyKey): array {
                $violations = [];
                $woId = $this->checkUuid($input, 'original_wo_id', $violations);
                $assetId = $this->checkUuid($input, 'asset_id', $violations);
                $point = $this->checkString($input, 'point', 255, $violations);
                $proofId = $this->checkUuid($input, 'proof_id', $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan pengajuan klaim garansi belum valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);

                $claim = $this->repository->createWarrantyClaim(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    ticketId: $ticketId,
                    originalWoId: (string) $woId,
                    assetId: (string) $assetId,
                    point: (string) $point,
                    proofId: (string) $proofId,
                );

                return [
                    'status' => 201,
                    'body' => $claim,
                    'target_id' => $claim['id'],
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function warrantyDecision(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $claimIdRaw,
        array $input,
    ): array {
        $claimId = TransactionalMandateRunner::assertValidUuid($claimIdRaw, 'claimId');
        $canonical = $this->canonicalJson(['claim_id' => $claimId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'warrantyDecision',
            canonicalPayloadJson: $canonical,
            allowedActions: ['SLA05', 'warranty.decide'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($claimId, $input, $idempotencyKey): array {
                $violations = [];
                $decision = $input['decision'] ?? null;
                if (! is_string($decision) || ! in_array($decision, ['covered', 'partial', 'declined'], true)) {
                    $violations[] = ['field' => 'decision', 'message' => 'Harus covered, partial, atau declined.'];
                }
                $reason = $this->checkString($input, 'reason', 4000, $violations);
                $proofId = $this->checkUuid($input, 'proof_id', $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan keputusan klaim garansi tidak valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);

                $record = $this->repository->decideWarrantyClaim(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    claimId: $claimId,
                    decision: (string) $decision,
                    reason: (string) $reason,
                    proofId: (string) $proofId,
                );

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $claimId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     */
    private function checkUuid(array $input, string $field, array &$violations): ?string
    {
        $val = $input[$field] ?? null;
        if (! is_string($val)) {
            $violations[] = ['field' => $field, 'message' => 'Wajib berupa UUID.'];

            return null;
        }
        try {
            return TransactionalMandateRunner::assertValidUuid($val, $field);
        } catch (ProblemException) {
            $violations[] = ['field' => $field, 'message' => 'Format UUID tidak sah.'];

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     */
    private function checkString(array $input, string $field, int $maxLen, array &$violations): ?string
    {
        $val = $input[$field] ?? null;
        if (! is_string($val) || trim($val) === '' || mb_strlen($val) > $maxLen) {
            $violations[] = ['field' => $field, 'message' => "Wajib berupa teks 1–{$maxLen} karakter."];

            return null;
        }

        return trim($val);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     */
    private function checkRevision(array $input, string $field, array &$violations): ?int
    {
        $val = $input[$field] ?? null;
        if (! is_int($val) || $val < 1) {
            $violations[] = ['field' => $field, 'message' => 'Wajib bilangan bulat >= 1.'];

            return null;
        }

        return $val;
    }

    private function parseLimit(mixed $limitRaw): int
    {
        if ($limitRaw === null || $limitRaw === '') {
            return 25;
        }
        if ((! is_string($limitRaw) && ! is_int($limitRaw)) || (is_string($limitRaw) && ! preg_match('/^[0-9]+$/', $limitRaw))) {
            throw ProblemException::badRequest('Limit harus bilangan bulat 1–100.');
        }
        $limit = (int) $limitRaw;
        if ($limit < 1 || $limit > 100) {
            throw ProblemException::badRequest('Limit harus berada pada rentang 1–100.');
        }

        return $limit;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function canonicalJson(array $payload): string
    {
        ksort($payload);

        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private function encodeCursor(string $timestamp, string $id, string $personId, string $scope): string
    {
        $ctx = hash('sha256', strtolower($personId).'|'.$scope);
        $payload = json_encode(['ts' => $timestamp, 'id' => $id, 'ctx' => $ctx], JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $payload, (string) config('app.key', 'nr-cursor-secret'));

        return rtrim(strtr(base64_encode($payload.'.'.$sig), '+/', '-_'), '=');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function decodeCursor(string $cursor, string $personId, string $scope): array
    {
        try {
            $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
            if (! is_string($raw) || ! str_contains($raw, '.')) {
                throw ProblemException::badRequest('Format kursor tidak valid.', 'INVALID_CURSOR');
            }
            $pos = (int) strrpos($raw, '.');
            $payload = substr($raw, 0, $pos);
            $sig = substr($raw, $pos + 1);
            $expectedSig = hash_hmac('sha256', $payload, (string) config('app.key', 'nr-cursor-secret'));
            if (! hash_equals($expectedSig, $sig)) {
                throw ProblemException::badRequest('Tanda tangan kursor tidak valid.', 'INVALID_CURSOR');
            }

            /** @var array{ts?: string, id?: string, ctx?: string} $data */
            $data = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $expectedCtx = hash('sha256', strtolower($personId).'|'.$scope);
            if (! isset($data['ts'], $data['id'], $data['ctx']) || ! hash_equals($expectedCtx, $data['ctx'])) {
                throw ProblemException::forbidden('Kursor tidak sesuai konteks akun atau sumber.', 'CURSOR_CONTEXT_MISMATCH');
            }

            return [$data['ts'], TransactionalMandateRunner::assertValidUuid($data['id'], 'cursor.id')];
        } catch (ProblemException $e) {
            throw $e;
        } catch (Throwable) {
            throw ProblemException::badRequest('Kursor paginasi rusak.', 'INVALID_CURSOR');
        }
    }
}
