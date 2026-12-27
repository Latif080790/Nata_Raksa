<?php

declare(strict_types=1);

namespace App\Modules\Service\Application;

use App\Modules\Identity\Application\TransactionalMandateRunner;
use App\Modules\Identity\Domain\IdentityGatewayPort;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Service\Domain\AttachmentVerifierPort;
use App\Modules\Service\Infrastructure\PgTicketRepository;
use Throwable;

final class TicketService
{
    private const CREATE_ROLES = ['OP', 'TP', 'TK', 'FL', 'MK', 'KO'];

    private const DETAIL_ROLES = ['TP', 'OP', 'SP', 'TK', 'FL', 'MK', 'KO'];

    private const VALID_STATES = ['reported', 'triaged', 'active', 'restored', 'closed', 'merged'];

    public function __construct(
        private readonly IdentityGatewayPort $gateway,
        private readonly PgTicketRepository $repository,
        private readonly AttachmentVerifierPort $attachmentVerifier,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function createTicket(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        array $input,
    ): array {
        $siteRaw = $input['site_id'] ?? null;
        if (! is_string($siteRaw)) {
            throw ProblemException::validation('site_id wajib berupa UUID.', [
                ['field' => 'site_id', 'message' => 'Wajib berupa UUID lokasi.'],
            ]);
        }
        $siteId = TransactionalMandateRunner::assertValidUuid($siteRaw, 'site_id');

        ksort($input);
        $canonical = json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'createTicket',
            canonicalPayloadJson: $canonical,
            allowedActions: ['TIK01', 'ticket.create'],
            candidateRoles: self::CREATE_ROLES,
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($input, $idempotencyKey): array {
                $validated = $this->validateCreatePayload($input);

                if ($validated['attachment_ids'] !== []) {
                    $this->attachmentVerifier->assertVerifiedTicketAttachments($mandate, $validated['attachment_ids']);
                }

                $ticket = $this->repository->createTicketAtomically(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    symptom: $validated['symptom'],
                    impact: $validated['impact'],
                    assetId: $validated['asset_id'],
                    attachmentIds: $validated['attachment_ids'],
                    observedAt: $validated['observed_at'],
                );

                return [
                    'status' => 201,
                    'body' => $ticket,
                    'target_id' => (string) $ticket['id'],
                ];
            },
            replayAuthorizationCheck: function (MandateContext $mandate, array $_savedBody, ?string $targetId): void {
                if ($targetId === null || $this->repository->findTicketById($targetId) === null) {
                    throw ProblemException::forbidden('Akses ke hasil tiket sebelumnya tidak lagi diizinkan.');
                }
            }
        );
    }

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor?: string}
     */
    public function listTickets(
        SessionContext $session,
        string $mandateId,
        ?string $siteIdRaw,
        ?string $q,
        ?string $state,
        ?string $cursor,
        mixed $limitRaw,
    ): array {
        if ($siteIdRaw === null || $siteIdRaw === '') {
            throw ProblemException::badRequest('Parameter site_id wajib disertakan.');
        }
        $siteId = TransactionalMandateRunner::assertValidUuid($siteIdRaw, 'site_id');

        $limit = 25;
        if ($limitRaw !== null && $limitRaw !== '') {
            if (! is_string($limitRaw) && ! is_int($limitRaw)) {
                throw ProblemException::badRequest('Limit harus bilangan bulat 1–100.');
            }
            if (is_string($limitRaw) && ! preg_match('/^[0-9]+$/', $limitRaw)) {
                throw ProblemException::badRequest('Limit harus bilangan bulat 1–100.');
            }
            $limit = (int) $limitRaw;
            if ($limit < 1 || $limit > 100) {
                throw ProblemException::badRequest('Limit harus berada pada rentang 1–100.');
            }
        }

        if ($state !== null && $state !== '' && ! in_array($state, self::VALID_STATES, true)) {
            throw ProblemException::validation('Filter state tiket tidak dikenal.', [
                ['field' => 'state', 'message' => 'Nilai state tidak valid.'],
            ]);
        }

        $normalizedQ = $q !== null && trim($q) !== '' ? trim($q) : null;
        $normalizedState = $state !== null && $state !== '' ? $state : null;

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['TIK01', 'ticket.list', 'ticket.create'],
            candidateRoles: self::CREATE_ROLES,
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($siteId, $normalizedQ, $normalizedState, $cursor, $limit): array {
                $afterTs = null;
                $afterId = null;

                if ($cursor !== null && $cursor !== '') {
                    [$afterTs, $afterId] = $this->decodeCursor($cursor, $mandate->personId, $siteId, $normalizedQ, $normalizedState);
                }

                $result = $this->repository->queryTickets(
                    siteId: $siteId,
                    q: $normalizedQ,
                    state: $normalizedState,
                    afterTimestamp: $afterTs,
                    afterId: $afterId,
                    limit: $limit,
                );

                $response = ['items' => $result['rows']];
                if ($result['has_more'] && $result['rows'] !== []) {
                    $last = $result['rows'][array_key_last($result['rows'])];
                    $response['next_cursor'] = $this->encodeCursor(
                        (string) $last['first_report_at'],
                        (string) $last['id'],
                        $mandate->personId,
                        $siteId,
                        $normalizedQ,
                        $normalizedState
                    );
                }

                return $response;
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getTicket(SessionContext $session, string $mandateId, string $ticketIdRaw): array
    {
        $ticketId = TransactionalMandateRunner::assertValidUuid($ticketIdRaw, 'ticketId');

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['TIK05', 'ticket.read'],
            candidateRoles: self::DETAIL_ROLES,
            requiredSiteId: null,
            callback: function () use ($ticketId): array {
                $ticket = $this->repository->findTicketById($ticketId);
                if ($ticket === null) {
                    throw ProblemException::notFound('Tiket tidak ditemukan dalam cakupan lokasi mandat ini.');
                }

                return $ticket;
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{symptom: string, impact: string, asset_id: ?string, attachment_ids: list<string>, observed_at: ?string}
     */
    private function validateCreatePayload(array $input): array
    {
        $violations = [];
        $symptom = $input['symptom'] ?? null;
        $impact = $input['impact'] ?? null;

        if (! is_string($symptom) || trim($symptom) === '' || mb_strlen($symptom) > 4000) {
            $violations[] = ['field' => 'symptom', 'message' => 'Gejala wajib diisi (1–4.000 karakter).'];
        }
        if (! is_string($impact) || trim($impact) === '' || mb_strlen($impact) > 255) {
            $violations[] = ['field' => 'impact', 'message' => 'Dampak wajib diisi (1–255 karakter).'];
        }

        $assetId = null;
        if (array_key_exists('asset_id', $input)) {
            if (! is_string($input['asset_id'])) {
                $violations[] = ['field' => 'asset_id', 'message' => 'asset_id harus berupa UUID.'];
            } else {
                try {
                    $assetId = TransactionalMandateRunner::assertValidUuid($input['asset_id'], 'asset_id');
                } catch (ProblemException) {
                    $violations[] = ['field' => 'asset_id', 'message' => 'asset_id harus berformat UUID valid.'];
                }
            }
        }

        $attachmentIds = [];
        if (array_key_exists('attachment_ids', $input)) {
            $rawList = $input['attachment_ids'];
            if (! is_array($rawList) || ! array_is_list($rawList) || count($rawList) < 1 || count($rawList) > 100) {
                $violations[] = ['field' => 'attachment_ids', 'message' => 'attachment_ids harus berupa array 1–100 UUID (jangan kirim array kosong).'];
            } else {
                foreach ($rawList as $idx => $item) {
                    if (! is_string($item)) {
                        $violations[] = ['field' => "attachment_ids.{$idx}", 'message' => 'Harus berupa UUID.'];
                    } else {
                        try {
                            $attachmentIds[] = TransactionalMandateRunner::assertValidUuid($item, 'attachment_id');
                        } catch (ProblemException) {
                            $violations[] = ['field' => "attachment_ids.{$idx}", 'message' => 'Format UUID tidak sah.'];
                        }
                    }
                }
                if (count(array_unique($attachmentIds)) !== count($attachmentIds)) {
                    $violations[] = ['field' => 'attachment_ids', 'message' => 'Duplikasi ID lampiran tidak diizinkan.'];
                }
            }
        }

        $observedAt = null;
        if (array_key_exists('observed_at', $input)) {
            if (! is_string($input['observed_at']) || strtotime($input['observed_at']) === false) {
                $violations[] = ['field' => 'observed_at', 'message' => 'Harus berformat waktu RFC 3339 yang sah.'];
            } else {
                $observedAt = $input['observed_at'];
            }
        }

        if ($violations !== []) {
            throw ProblemException::validation('Data laporan tiket belum lengkap atau tidak sah.', $violations);
        }

        return [
            'symptom' => trim((string) $symptom),
            'impact' => trim((string) $impact),
            'asset_id' => $assetId,
            'attachment_ids' => $attachmentIds,
            'observed_at' => $observedAt,
        ];
    }

    private function encodeCursor(
        string $timestamp,
        string $id,
        string $personId,
        string $siteId,
        ?string $q,
        ?string $state,
    ): string {
        $contextHash = hash('sha256', implode('|', [strtolower($personId), strtolower($siteId), $q ?? '', $state ?? '']));
        $payload = json_encode(['ts' => $timestamp, 'id' => $id, 'ctx' => $contextHash], JSON_THROW_ON_ERROR);
        $sig = hash_hmac('sha256', $payload, (string) config('app.key', 'nr-cursor-secret'));

        return rtrim(strtr(base64_encode($payload.'.'.$sig), '+/', '-_'), '=');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function decodeCursor(
        string $cursor,
        string $personId,
        string $siteId,
        ?string $q,
        ?string $state,
    ): array {
        try {
            $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
            if (! is_string($raw) || ! str_contains($raw, '.')) {
                throw new ProblemException(400, 'INVALID_CURSOR', 'Kursor tidak sah', 'Format kursor tidak valid.');
            }
            $pos = strrpos($raw, '.');
            $payload = substr($raw, 0, (int) $pos);
            $sig = substr($raw, (int) $pos + 1);
            $expectedSig = hash_hmac('sha256', $payload, (string) config('app.key', 'nr-cursor-secret'));
            if (! hash_equals($expectedSig, $sig)) {
                throw ProblemException::badRequest('Tanda tangan kursor tidak valid.', 'INVALID_CURSOR');
            }

            /** @var array{ts?: string, id?: string, ctx?: string} $data */
            $data = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
            $expectedCtx = hash('sha256', implode('|', [strtolower($personId), strtolower($siteId), $q ?? '', $state ?? '']));
            if (! isset($data['ts'], $data['id'], $data['ctx']) || ! hash_equals($expectedCtx, $data['ctx'])) {
                throw ProblemException::forbidden('Kursor tidak dapat dipakai lintas akun, lokasi, atau filter.', 'CURSOR_CONTEXT_MISMATCH');
            }

            return [$data['ts'], TransactionalMandateRunner::assertValidUuid($data['id'], 'cursor.id')];
        } catch (ProblemException $e) {
            throw $e;
        } catch (Throwable) {
            throw ProblemException::badRequest('Kursor paginasi rusak atau tidak dikenal.', 'INVALID_CURSOR');
        }
    }
}
