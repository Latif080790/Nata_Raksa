<?php

declare(strict_types=1);

namespace App\Modules\Field\Application;

use App\Modules\Delivery\Domain\EvidenceFileVerifierPort;
use App\Modules\Field\Infrastructure\PgFieldRepository;
use App\Modules\Identity\Application\TransactionalMandateRunner;
use App\Modules\Identity\Domain\IdentityGatewayPort;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Domain\SessionContext;
use Throwable;

final class FieldService
{
    private const VALID_STATES = [
        'draft', 'issued', 'assigned', 'in_progress', 'blocked',
        'qc_pending', 'correction', 'awaiting_acceptance', 'accepted', 'disputed', 'cancelled',
    ];

    public function __construct(
        private readonly IdentityGatewayPort $gateway,
        private readonly PgFieldRepository $repository,
        private readonly EvidenceFileVerifierPort $evidenceVerifier,
    ) {}

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor?: string}
     */
    public function workQueue(
        SessionContext $session,
        string $mandateId,
        ?string $siteIdRaw,
        ?string $state,
        ?string $cursor,
        mixed $limitRaw,
    ): array {
        if ($siteIdRaw === null || $siteIdRaw === '') {
            throw ProblemException::badRequest('Parameter site_id wajib disertakan.');
        }
        $siteId = TransactionalMandateRunner::assertValidUuid($siteIdRaw, 'site_id');
        if ($state !== null && $state !== '' && ! in_array($state, self::VALID_STATES, true)) {
            throw ProblemException::validation('Filter status WO tidak dikenal.');
        }
        $limit = $this->parseLimit($limitRaw);

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['WO01', 'work.list'],
            candidateRoles: ['TP', 'PM', 'SP', 'TK', 'FL', 'SK'],
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($siteId, $state, $cursor, $limit): array {
                $afterTs = null;
                $afterId = null;
                if ($cursor !== null && $cursor !== '') {
                    [$afterTs, $afterId] = $this->decodeCursor($cursor, $mandate->personId, 'wo:'.$siteId.':'.($state ?? ''));
                }
                $res = $this->repository->queryWorkOrders($siteId, $state !== '' ? $state : null, $afterTs, $afterId, $limit);
                $items = [];
                $lastTs = null;
                $lastId = null;
                foreach ($res['rows'] as $row) {
                    $lastTs = (string) $row['_cursor_ts'];
                    $lastId = (string) $row['id'];
                    unset($row['_cursor_ts']);
                    $items[] = $row;
                }
                $out = ['items' => $items];
                if ($res['has_more'] && $lastTs !== null && $lastId !== null) {
                    $out['next_cursor'] = $this->encodeCursor($lastTs, $lastId, $mandate->personId, 'wo:'.$siteId.':'.($state ?? ''));
                }

                return $out;
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function createWork(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        array $input,
    ): array {
        $siteId = $this->requireSiteUuid($input);
        $canonical = $this->canonicalJson($input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'createWork',
            canonicalPayloadJson: $canonical,
            allowedActions: ['WO01', 'work.create'],
            candidateRoles: ['TP', 'PM'],
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($siteId, $input, $idempotencyKey): array {
                $violations = [];
                $source = $input['source'] ?? null;
                $sourceKind = '';
                $sourceId = '';
                if (! is_array($source) || array_is_list($source)) {
                    $violations[] = ['field' => 'source', 'message' => 'Wajib objek {kind, id}.'];
                } else {
                    $extra = array_diff(array_keys($source), ['kind', 'id']);
                    if ($extra !== []) {
                        $violations[] = ['field' => 'source', 'message' => 'Bidang source tidak diizinkan.'];
                    }
                    $k = $source['kind'] ?? null;
                    if (! is_string($k) || ! in_array($k, ['ticket', 'schedule', 'project', 'finding'], true)) {
                        $violations[] = ['field' => 'source.kind', 'message' => 'Harus ticket, schedule, project, atau finding.'];
                    } else {
                        $sourceKind = $k;
                    }
                    $sourceId = (string) ($this->checkUuid($source, 'id', $violations) ?? '');
                }
                $scope = $this->checkString($input, 'scope', 4000, $violations);
                $criteria = $this->checkString($input, 'criteria', 4000, $violations);
                $coverageId = array_key_exists('coverage_id', $input) ? $this->checkUuid($input, 'coverage_id', $violations) : null;
                $accessAt = null;
                if (array_key_exists('access_at', $input)) {
                    if (! is_string($input['access_at']) || strtotime($input['access_at']) === false) {
                        $violations[] = ['field' => 'access_at', 'message' => 'Wajib format date-time RFC 3339.'];
                    } else {
                        $accessAt = $input['access_at'];
                    }
                }
                if ($violations !== []) {
                    throw ProblemException::validation('Data pembuatan perintah kerja belum valid.', $violations);
                }

                $work = $this->repository->createWork(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    siteId: $siteId,
                    sourceKind: $sourceKind,
                    sourceId: $sourceId,
                    scope: (string) $scope,
                    criteria: (string) $criteria,
                    coverageId: $coverageId,
                    accessAt: $accessAt,
                );

                return ['status' => 201, 'body' => $work, 'target_id' => (string) $work['id']];
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getWork(SessionContext $session, string $mandateId, string $woIdRaw): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['WO01', 'work.read'],
            candidateRoles: ['TP', 'PM', 'SP', 'TK', 'FL', 'SK'],
            requiredSiteId: null,
            callback: fn (): array => $this->repository->getWork($woId),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function issueWork(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');
        $canonical = $this->canonicalJson(['wo_id' => $woId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'issueWork',
            canonicalPayloadJson: $canonical,
            allowedActions: ['WO01', 'work.issue'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan penerbitan WO tidak valid.', $violations);
                }
                $work = $this->repository->issueWork(
                    $mandate,
                    TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    $woId,
                    (int) $baseRev
                );

                return ['status' => 200, 'body' => $work, 'target_id' => $woId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function assign(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');
        $canonical = $this->canonicalJson(['wo_id' => $woId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'assign',
            canonicalPayloadJson: $canonical,
            allowedActions: ['WO02', 'work.assign'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, $violations);
                $personId = $this->checkUuid($input, 'person_id', $violations);
                $slot = $this->checkString($input, 'slot', 255, $violations);
                $leader = $input['leader'] ?? null;
                if (! is_bool($leader)) {
                    $violations[] = ['field' => 'leader', 'message' => 'Wajib boolean.'];
                }
                $feeIdr = null;
                if (array_key_exists('fee_idr', $input)) {
                    if (! is_int($input['fee_idr']) || $input['fee_idr'] < 0) {
                        $violations[] = ['field' => 'fee_idr', 'message' => 'Wajib bilangan bulat >= 0.'];
                    } else {
                        $feeIdr = $input['fee_idr'];
                    }
                }
                $expiresAt = null;
                if (array_key_exists('expires_at', $input)) {
                    if (! is_string($input['expires_at']) || strtotime($input['expires_at']) === false) {
                        $violations[] = ['field' => 'expires_at', 'message' => 'Wajib format date-time RFC 3339.'];
                    } else {
                        $expiresAt = $input['expires_at'];
                    }
                }
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan penugasan WO belum valid.', $violations);
                }

                $rec = $this->repository->assignPerson(
                    $mandate,
                    TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    $woId,
                    (int) $baseRev,
                    (string) $personId,
                    (string) $slot,
                    (bool) $leader,
                    $feeIdr,
                    $expiresAt
                );

                return ['status' => 201, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor?: string}
     */
    public function myOffers(SessionContext $session, string $mandateId, ?string $cursor, mixed $limitRaw): array
    {
        $limit = $this->parseLimit($limitRaw);

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['WO02', 'offer.list'],
            candidateRoles: ['TP', 'FL'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($cursor, $limit): array {
                $afterTs = null;
                $afterId = null;
                if ($cursor !== null && $cursor !== '') {
                    [$afterTs, $afterId] = $this->decodeCursor($cursor, $mandate->personId, 'offers:'.$mandate->mandateId);
                }
                $res = $this->repository->queryOffers($afterTs, $afterId, $limit);
                $items = [];
                $lastTs = null;
                $lastId = null;
                foreach ($res['rows'] as $row) {
                    $lastTs = (string) $row['_cursor_ts'];
                    $lastId = (string) $row['id'];
                    unset($row['_cursor_ts']);
                    $items[] = $row;
                }
                $out = ['items' => $items];
                if ($res['has_more'] && $lastTs !== null && $lastId !== null) {
                    $out['next_cursor'] = $this->encodeCursor($lastTs, $lastId, $mandate->personId, 'offers:'.$mandate->mandateId);
                }

                return $out;
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function answerOffer(SessionContext $session, string $mandateId, string $idempotencyKey, string $offerIdRaw, array $input): array
    {
        $offerId = TransactionalMandateRunner::assertValidUuid($offerIdRaw, 'offerId');
        $canonical = $this->canonicalJson(['offer_id' => $offerId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'answerOffer',
            canonicalPayloadJson: $canonical,
            allowedActions: ['WO02', 'offer.answer'],
            candidateRoles: ['FL'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($offerId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, $violations);
                $decision = $input['decision'] ?? null;
                if (! is_string($decision) || ! in_array($decision, ['accept', 'decline'], true)) {
                    $violations[] = ['field' => 'decision', 'message' => 'Harus accept atau decline.'];
                }
                $reason = array_key_exists('reason', $input) ? $this->checkString($input, 'reason', 4000, $violations) : null;
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan jawaban tawaran tidak valid.', $violations);
                }

                $rec = $this->repository->answerOffer(
                    $mandate,
                    TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    $offerId,
                    (int) $baseRev,
                    (string) $decision,
                    $reason
                );

                return ['status' => 200, 'body' => $rec, 'target_id' => $offerId];
            }
        );
    }

    /**
     * @return array{synced_at: string, tasks: list<array<string, mixed>>, revoked_ids: list<string>}
     */
    public function syncPull(SessionContext $session, string $mandateId): array
    {
        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['POR02', 'WO01', 'WO03'],
            candidateRoles: ['TK', 'FL', 'SP'],
            requiredSiteId: null,
            callback: fn (MandateContext $mandate): array => $this->repository->syncPull($mandate),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function saveVisit(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');
        $canonical = $this->canonicalJson(['wo_id' => $woId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'saveVisit',
            canonicalPayloadJson: $canonical,
            allowedActions: ['WO03', 'visit.save'],
            candidateRoles: ['SP', 'TK', 'FL', 'SK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, $violations);
                $assignmentId = $this->checkUuid($input, 'assignment_id', $violations);
                $deviceOp = $this->checkUuid($input, 'device_op', $violations);
                $arrivedAt = $input['arrived_at'] ?? null;
                if (! is_string($arrivedAt) || strtotime($arrivedAt) === false) {
                    $violations[] = ['field' => 'arrived_at', 'message' => 'Wajib format date-time RFC 3339.'];
                }
                $departedAt = null;
                if (array_key_exists('departed_at', $input)) {
                    if (! is_string($input['departed_at']) || strtotime($input['departed_at']) === false) {
                        $violations[] = ['field' => 'departed_at', 'message' => 'Wajib format date-time RFC 3339.'];
                    } elseif (is_string($arrivedAt) && strtotime($arrivedAt) !== false && strtotime($input['departed_at']) < strtotime($arrivedAt)) {
                        $violations[] = ['field' => 'departed_at', 'message' => 'Tidak boleh mendahului arrived_at.'];
                    } else {
                        $departedAt = $input['departed_at'];
                    }
                }
                $worklog = $this->checkString($input, 'worklog', 4000, $violations);
                $checks = $this->validateOptionalChecks($input, $violations);
                $proofIds = $this->validateOptionalUuidList($input, 'proof_ids', $violations);
                $position = $this->validateOptionalPosition($input, $violations);

                if ($violations !== []) {
                    throw ProblemException::validation('Data kunjungan lapangan belum valid.', $violations);
                }

                foreach ($proofIds as $pid) {
                    $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, $pid, $mandate->siteId);
                }

                $visit = $this->repository->saveVisit(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    woId: $woId,
                    baseRevision: (int) $baseRev,
                    assignmentId: (string) $assignmentId,
                    deviceOp: (string) $deviceOp,
                    arrivedAt: (string) $arrivedAt,
                    departedAt: $departedAt,
                    worklog: (string) $worklog,
                    checks: $checks,
                    proofIds: $proofIds,
                    position: $position,
                );

                return ['status' => 201, 'body' => $visit, 'target_id' => $visit['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function resumeVisit(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');
        $canonical = $this->canonicalJson(['wo_id' => $woId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'resumeVisit',
            canonicalPayloadJson: $canonical,
            allowedActions: ['WO03', 'work.reschedule'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, $violations);
                $reason = $this->checkString($input, 'reason', 4000, $violations);
                $nextAt = $input['next_at'] ?? null;
                if (! is_string($nextAt) || strtotime($nextAt) === false) {
                    $violations[] = ['field' => 'next_at', 'message' => 'Wajib format date-time RFC 3339.'];
                }
                $proofId = $this->checkUuid($input, 'proof_id', $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan penjadwalan ulang kunjungan tidak valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);

                $work = $this->repository->resumeVisit(
                    $mandate,
                    TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    $woId,
                    (int) $baseRev,
                    (string) $reason,
                    (string) $nextAt,
                    (string) $proofId
                );

                return ['status' => 200, 'body' => $work, 'target_id' => $woId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function submitQc(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');
        $canonical = $this->canonicalJson(['wo_id' => $woId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'submitQc',
            canonicalPayloadJson: $canonical,
            allowedActions: ['WO04', 'qc.submit'],
            candidateRoles: ['SP', 'TK', 'FL', 'SK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, $violations);
                $visitIds = $this->validateRequiredUuidList($input, 'visit_ids', $violations);
                $beforeIds = $this->validateRequiredUuidList($input, 'before_ids', $violations);
                $afterIds = $this->validateRequiredUuidList($input, 'after_ids', $violations);
                $testResult = $this->checkString($input, 'test_result', 4000, $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Pengajuan QC wajib melampirkan kunjungan, foto sebelum, foto sesudah, dan hasil uji.', $violations);
                }

                foreach (array_unique(array_merge($beforeIds, $afterIds)) as $fid) {
                    $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, $fid, $mandate->siteId);
                }

                $work = $this->repository->submitQc(
                    $mandate,
                    TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    $woId,
                    (int) $baseRev,
                    $visitIds,
                    $beforeIds,
                    $afterIds,
                    (string) $testResult
                );

                return ['status' => 201, 'body' => $work, 'target_id' => $woId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function decideQc(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');
        $canonical = $this->canonicalJson(['wo_id' => $woId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'decideQc',
            canonicalPayloadJson: $canonical,
            allowedActions: ['WO04', 'qc.decide'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, $violations);
                $decision = $input['decision'] ?? null;
                if (! is_string($decision) || ! in_array($decision, ['pass', 'correct'], true)) {
                    $violations[] = ['field' => 'decision', 'message' => 'Harus pass atau correct.'];
                }
                $reason = $this->checkString($input, 'reason', 4000, $violations);
                $proofId = $this->checkUuid($input, 'proof_id', $violations);
                $mode = $input['mode'] ?? null;
                if (! is_string($mode) || ! in_array($mode, ['onsite', 'remote'], true)) {
                    $violations[] = ['field' => 'mode', 'message' => 'Harus onsite atau remote.'];
                }
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan keputusan QC tidak valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);

                $work = $this->repository->decideQc(
                    $mandate,
                    TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    $woId,
                    (int) $baseRev,
                    (string) $decision,
                    (string) $reason,
                    (string) $proofId,
                    (string) $mode
                );

                return ['status' => 200, 'body' => $work, 'target_id' => $woId];
            }
        );
    }

    /**
     * @return array{id: string, state: string, revision: int}
     */
    public function latestQc(SessionContext $session, string $mandateId, string $woIdRaw): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['WO05', 'WO04', 'qc.read'],
            candidateRoles: ['TP', 'OP', 'MK', 'KO', 'PK'],
            requiredSiteId: null,
            callback: fn (): array => $this->repository->latestQc($woId),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function receiveWork(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');
        $canonical = $this->canonicalJson(['wo_id' => $woId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'receiveWork',
            canonicalPayloadJson: $canonical,
            allowedActions: ['WO05', 'work.receive'],
            candidateRoles: ['KO', 'PK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, $violations);
                $qcId = $this->checkUuid($input, 'qc_id', $violations);
                $decision = $input['decision'] ?? null;
                if (! is_string($decision) || ! in_array($decision, ['accept', 'reject'], true)) {
                    $violations[] = ['field' => 'decision', 'message' => 'Harus accept atau reject.'];
                }
                $proofId = $this->checkUuid($input, 'proof_id', $violations);
                $reason = array_key_exists('reason', $input) ? $this->checkString($input, 'reason', 4000, $violations) : null;
                if ($decision === 'reject' && ($reason === null || trim($reason) === '')) {
                    $violations[] = ['field' => 'reason', 'message' => 'Alasan wajib diisi saat menolak hasil pekerjaan.'];
                }
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan penerimaan hasil pekerjaan belum valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);

                $work = $this->repository->receiveWork(
                    $mandate,
                    TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    $woId,
                    (int) $baseRev,
                    (string) $qcId,
                    (string) $decision,
                    (string) $proofId,
                    $reason
                );

                return ['status' => 200, 'body' => $work, 'target_id' => $woId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function requireSiteUuid(array $input): string
    {
        $raw = $input['site_id'] ?? null;
        if (! is_string($raw)) {
            throw ProblemException::validation('site_id wajib berupa UUID.');
        }

        return TransactionalMandateRunner::assertValidUuid($raw, 'site_id');
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     * @return list<array{item: string, result: string, note?: string}>|null
     */
    private function validateOptionalChecks(array $input, array &$violations): ?array
    {
        if (! array_key_exists('checks', $input)) {
            return null;
        }
        $raw = $input['checks'];
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) < 1 || count($raw) > 100) {
            $violations[] = ['field' => 'checks', 'message' => 'Harus berupa 1–100 butir checklist.'];

            return null;
        }
        $out = [];
        foreach ($raw as $idx => $entry) {
            if (! is_array($entry) || array_is_list($entry)) {
                $violations[] = ['field' => "checks.{$idx}", 'message' => 'Harus berupa objek checklist.'];

                continue;
            }
            $item = $this->checkString($entry, 'item', 255, $violations);
            $res = $this->checkString($entry, 'result', 255, $violations);
            $note = array_key_exists('note', $entry) ? $this->checkString($entry, 'note', 4000, $violations) : null;
            if ($item !== null && $res !== null) {
                $row = ['item' => $item, 'result' => $res];
                if ($note !== null) {
                    $row['note'] = $note;
                }
                $out[] = $row;
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     * @return list<string>
     */
    private function validateOptionalUuidList(array $input, string $field, array &$violations): array
    {
        if (! array_key_exists($field, $input)) {
            return [];
        }

        return $this->validateRequiredUuidList($input, $field, $violations);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     * @return list<string>
     */
    private function validateRequiredUuidList(array $input, string $field, array &$violations): array
    {
        $raw = $input[$field] ?? null;
        if (! is_array($raw) || ! array_is_list($raw) || count($raw) < 1 || count($raw) > 100) {
            $violations[] = ['field' => $field, 'message' => 'Wajib array berisi 1–100 UUID.'];

            return [];
        }
        $out = [];
        foreach ($raw as $idx => $item) {
            if (! is_string($item)) {
                $violations[] = ['field' => "{$field}.{$idx}", 'message' => 'Wajib UUID.'];
            } else {
                try {
                    $out[] = TransactionalMandateRunner::assertValidUuid($item, $field);
                } catch (ProblemException) {
                    $violations[] = ['field' => "{$field}.{$idx}", 'message' => 'Format UUID tidak sah.'];
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     * @return array{latitude: float, longitude: float, notice_at: string}|null
     */
    private function validateOptionalPosition(array $input, array &$violations): ?array
    {
        if (! array_key_exists('position', $input)) {
            return null;
        }
        $p = $input['position'];
        if (! is_array($p) || array_is_list($p)) {
            $violations[] = ['field' => 'position', 'message' => 'Wajib objek {latitude, longitude, notice_at}.'];

            return null;
        }
        $lat = $p['latitude'] ?? null;
        $lon = $p['longitude'] ?? null;
        $noticeAt = $p['notice_at'] ?? null;
        if ((! is_int($lat) && ! is_float($lat)) || $lat < -90 || $lat > 90) {
            $violations[] = ['field' => 'position.latitude', 'message' => 'Rentang -90 s.d. 90.'];
        }
        if ((! is_int($lon) && ! is_float($lon)) || $lon < -180 || $lon > 180) {
            $violations[] = ['field' => 'position.longitude', 'message' => 'Rentang -180 s.d. 180.'];
        }
        if (! is_string($noticeAt) || strtotime($noticeAt) === false) {
            $violations[] = ['field' => 'position.notice_at', 'message' => 'Wajib menyertakan waktu pemberitahuan lokasi (RFC 3339).'];
        }

        if ($violations !== []) {
            return null;
        }

        return [
            'latitude' => (float) $lat,
            'longitude' => (float) $lon,
            'notice_at' => (string) $noticeAt,
        ];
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
    private function checkRevision(array $input, array &$violations): ?int
    {
        $val = $input['base_revision'] ?? null;
        if (! is_int($val) || $val < 1) {
            $violations[] = ['field' => 'base_revision', 'message' => 'Wajib bilangan bulat >= 1.'];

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
