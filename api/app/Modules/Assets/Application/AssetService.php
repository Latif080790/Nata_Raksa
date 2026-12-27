<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Assets\Domain\CoverageActivationPolicy;
use App\Modules\Assets\Infrastructure\PgAssetRepository;
use App\Modules\Delivery\Domain\EvidenceFileVerifierPort;
use App\Modules\Identity\Application\TransactionalMandateRunner;
use App\Modules\Identity\Domain\IdentityGatewayPort;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Service\Domain\CorrectiveTicketPort;
use Throwable;

final class AssetService
{
    private const DISCIPLINES = ['plumbing', 'hvac', 'electrical', 'civil'];

    private const SEVERITIES = ['red', 'yellow', 'green'];

    public function __construct(
        private readonly IdentityGatewayPort $gateway,
        private readonly PgAssetRepository $repository,
        private readonly EvidenceFileVerifierPort $evidenceVerifier,
        private readonly CorrectiveTicketPort $correctiveTickets,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function survey(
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
            operation: 'survey',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AUD01', 'survey.create'],
            candidateRoles: ['SP', 'TK', 'FL'],
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($siteId, $input, $idempotencyKey): array {
                $violations = [];
                $surveyedAt = $input['surveyed_at'] ?? null;
                if (! is_string($surveyedAt) || strtotime($surveyedAt) === false) {
                    $violations[] = ['field' => 'surveyed_at', 'message' => 'Wajib berformat date-time RFC 3339.'];
                }
                $coverageId = null;
                if (array_key_exists('coverage_id', $input)) {
                    $coverageId = $this->checkUuid($input, 'coverage_id', $violations);
                }
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan survei audit belum valid.', $violations);
                }

                $record = $this->repository->createSurvey(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    siteId: $siteId,
                    coverageId: $coverageId,
                    surveyedAt: (string) $surveyedAt,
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
    public function addFinding(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $surveyIdRaw,
        array $input,
    ): array {
        $surveyId = TransactionalMandateRunner::assertValidUuid($surveyIdRaw, 'surveyId');
        $canonical = $this->canonicalJson(['survey_id' => $surveyId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'addFinding',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AUD01', 'finding.create'],
            candidateRoles: ['SP', 'TK', 'FL'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($surveyId, $input, $idempotencyKey): array {
                $violations = [];
                $assetId = array_key_exists('asset_id', $input) ? $this->checkUuid($input, 'asset_id', $violations) : null;
                $discipline = $input['discipline'] ?? null;
                if (! is_string($discipline) || ! in_array($discipline, self::DISCIPLINES, true)) {
                    $violations[] = ['field' => 'discipline', 'message' => 'Harus plumbing, hvac, electrical, atau civil.'];
                }
                $point = $this->checkString($input, 'point', 255, $violations);
                $severity = $input['severity'] ?? null;
                if (! is_string($severity) || ! in_array($severity, self::SEVERITIES, true)) {
                    $violations[] = ['field' => 'severity', 'message' => 'Harus red, yellow, atau green.'];
                }
                $reading = array_key_exists('reading', $input) ? $this->checkString($input, 'reading', 255, $violations) : null;
                $unit = array_key_exists('unit', $input) ? $this->checkString($input, 'unit', 255, $violations) : null;
                $photoId = $this->checkUuid($input, 'photo_id', $violations);
                $remarks = $this->checkString($input, 'remarks', 4000, $violations);

                if ($violations !== []) {
                    throw ProblemException::validation('Data temuan audit belum lengkap atau tidak sah.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $photoId, $mandate->siteId);

                $record = $this->repository->addFinding(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    surveyId: $surveyId,
                    assetId: $assetId,
                    discipline: (string) $discipline,
                    point: (string) $point,
                    severity: (string) $severity,
                    readingRaw: $reading,
                    unit: $unit,
                    photoId: (string) $photoId,
                    remarks: (string) $remarks,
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
    public function releaseSurvey(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $surveyIdRaw,
        array $input,
    ): array {
        $surveyId = TransactionalMandateRunner::assertValidUuid($surveyIdRaw, 'surveyId');
        $canonical = $this->canonicalJson(['survey_id' => $surveyId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'releaseSurvey',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AUD02', 'survey.release'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($surveyId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, $violations);
                $fileId = $this->checkUuid($input, 'file_id', $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan rilis survei tidak valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $fileId, $mandate->siteId);

                $record = $this->repository->releaseSurvey(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    surveyId: $surveyId,
                    baseRevision: (int) $baseRev,
                    fileId: (string) $fileId,
                );

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $surveyId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function retest(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $findingIdRaw,
        array $input,
    ): array {
        $findingId = TransactionalMandateRunner::assertValidUuid($findingIdRaw, 'findingId');
        $canonical = $this->canonicalJson(['finding_id' => $findingId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'retest',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AUD03', 'retest.create'],
            candidateRoles: ['SP', 'TK', 'FL'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($findingId, $input, $idempotencyKey): array {
                $violations = [];
                $proofId = $this->checkUuid($input, 'proof_id', $violations);
                $result = $this->checkString($input, 'result', 4000, $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan uji ulang temuan tidak valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);

                $record = $this->repository->createRetest(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    findingId: $findingId,
                    proofId: (string) $proofId,
                    result: (string) $result,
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
    public function inspectRetest(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $retestIdRaw,
        array $input,
    ): array {
        $retestId = TransactionalMandateRunner::assertValidUuid($retestIdRaw, 'retestId');
        $canonical = $this->canonicalJson(['retest_id' => $retestId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'inspectRetest',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AUD03', 'retest.inspect'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($retestId, $input, $idempotencyKey): array {
                $violations = [];
                $passed = $input['passed'] ?? null;
                if (! is_bool($passed)) {
                    $violations[] = ['field' => 'passed', 'message' => 'Wajib bernilai boolean true atau false.'];
                }
                $reason = $this->checkString($input, 'reason', 4000, $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan keputusan uji ulang tidak valid.', $violations);
                }

                $record = $this->repository->inspectRetest(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    retestId: $retestId,
                    passed: (bool) $passed,
                    reason: (string) $reason,
                );

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $retestId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function handover(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        array $input,
    ): array {
        $canonical = $this->canonicalJson($input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'handover',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AUD04', 'handover.create'],
            candidateRoles: ['OP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($input, $idempotencyKey): array {
                $violations = [];
                $coverageId = $this->checkUuid($input, 'coverage_id', $violations);
                $surveyId = $this->checkUuid($input, 'survey_id', $violations);
                $fileId = $this->checkUuid($input, 'file_id', $violations);
                $effectiveDate = $input['effective_date'] ?? null;
                if (! is_string($effectiveDate) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveDate)) {
                    $violations[] = ['field' => 'effective_date', 'message' => 'Harus berformat tanggal YYYY-MM-DD.'];
                }
                if ($violations !== []) {
                    throw ProblemException::validation('Data BAST belum lengkap atau tidak sah.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $fileId, $mandate->siteId);

                $record = $this->repository->createHandover(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    coverageId: (string) $coverageId,
                    surveyId: (string) $surveyId,
                    fileId: (string) $fileId,
                    effectiveDate: (string) $effectiveDate,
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
    public function signHandover(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $handoverIdRaw,
        array $input,
    ): array {
        $handoverId = TransactionalMandateRunner::assertValidUuid($handoverIdRaw, 'handoverId');
        $canonical = $this->canonicalJson(['handover_id' => $handoverId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'signHandover',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AUD04', 'handover.sign'],
            candidateRoles: ['TP', 'PK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($handoverId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, $violations);
                $proofId = $this->checkUuid($input, 'proof_id', $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan tanda tangan BAST tidak valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);

                $record = $this->repository->signHandover(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    handoverId: $handoverId,
                    baseRevision: (int) $baseRev,
                    proofId: (string) $proofId,
                );

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $handoverId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function startCoverage(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $coverageIdRaw,
        array $input,
    ): array {
        $coverageId = TransactionalMandateRunner::assertValidUuid($coverageIdRaw, 'coverageId');
        $canonical = $this->canonicalJson(['coverage_id' => $coverageId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'startCoverage',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AUD05', 'coverage.activate'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($coverageId, $input, $idempotencyKey): array {
                $violations = [];
                $handoverId = $this->checkUuid($input, 'handover_id', $violations);
                $settingId = $this->checkUuid($input, 'setting_id', $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan aktivasi cakupan belum valid.', $violations);
                }

                $record = $this->repository->startCoverage(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    coverageId: $coverageId,
                    handoverId: (string) $handoverId,
                    settingId: (string) $settingId,
                );

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $coverageId,
                ];
            }
        );
    }

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor?: string}
     */
    public function assetList(
        SessionContext $session,
        string $mandateId,
        ?string $siteIdRaw,
        ?string $cursor,
        mixed $limitRaw,
    ): array {
        if ($siteIdRaw === null || $siteIdRaw === '') {
            throw ProblemException::badRequest('Parameter site_id wajib disertakan.');
        }
        $siteId = TransactionalMandateRunner::assertValidUuid($siteIdRaw, 'site_id');
        $limit = $this->parseLimit($limitRaw);

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['AST01', 'asset.list'],
            candidateRoles: ['TP', 'SP', 'TK', 'FL'],
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($siteId, $cursor, $limit): array {
                $afterTs = null;
                $afterId = null;
                if ($cursor !== null && $cursor !== '') {
                    [$afterTs, $afterId] = $this->decodeCursor($cursor, $mandate->personId, 'assets:'.$siteId);
                }

                $res = $this->repository->queryAssets($siteId, $afterTs, $afterId, $limit);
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
                    $out['next_cursor'] = $this->encodeCursor($lastTs, $lastId, $mandate->personId, 'assets:'.$siteId);
                }

                return $out;
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function createAsset(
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
            operation: 'createAsset',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AST01', 'asset.create'],
            candidateRoles: ['TP', 'SP', 'TK', 'FL'],
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($siteId, $input, $idempotencyKey): array {
                $violations = [];
                $code = $this->checkString($input, 'code', 255, $violations);
                $kind = $this->checkString($input, 'kind', 255, $violations);
                $area = array_key_exists('area', $input) ? $this->checkString($input, 'area', 255, $violations) : null;
                $serialNo = array_key_exists('serial_number', $input) ? $this->checkString($input, 'serial_number', 255, $violations) : null;
                $photoId = array_key_exists('photo_id', $input) ? $this->checkUuid($input, 'photo_id', $violations) : null;
                $replacesId = array_key_exists('replaces_id', $input) ? $this->checkUuid($input, 'replaces_id', $violations) : null;

                if ($violations !== []) {
                    throw ProblemException::validation('Data pendaftaran aset belum valid.', $violations);
                }

                if ($photoId !== null) {
                    $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, $photoId, $siteId);
                }

                $asset = $this->repository->createAsset(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    siteId: $siteId,
                    code: (string) $code,
                    kind: (string) $kind,
                    area: $area,
                    serialNumber: $serialNo,
                    photoId: $photoId,
                    replacesId: $replacesId,
                );

                return [
                    'status' => 201,
                    'body' => $asset,
                    'target_id' => (string) $asset['id'],
                ];
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function scanAsset(
        SessionContext $session,
        string $mandateId,
        ?string $siteIdRaw,
        ?string $codeRaw,
    ): array {
        if ($siteIdRaw === null || $siteIdRaw === '') {
            throw ProblemException::badRequest('Parameter site_id wajib disertakan.');
        }
        $siteId = TransactionalMandateRunner::assertValidUuid($siteIdRaw, 'site_id');

        if ($codeRaw === null || trim($codeRaw) === '' || mb_strlen($codeRaw) > 255) {
            throw ProblemException::badRequest('Parameter code/QR wajib diisi (1–255 karakter).');
        }
        $code = trim($codeRaw);

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['AST02', 'AST01', 'asset.lookup'],
            candidateRoles: ['TP', 'SP', 'TK', 'FL', 'MK', 'KO'],
            requiredSiteId: $siteId,
            callback: fn (): array => $this->repository->lookupAssetByCodeOrQr($siteId, $code),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function schedule(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        array $input,
    ): array {
        $canonical = $this->canonicalJson($input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'schedule',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AST03', 'schedule.create'],
            candidateRoles: ['OP', 'TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($input, $idempotencyKey): array {
                $violations = [];
                $assetId = $this->checkUuid($input, 'asset_id', $violations);
                $coverageId = $this->checkUuid($input, 'coverage_id', $violations);
                $plannedAt = $input['planned_at'] ?? null;
                if (! is_string($plannedAt) || strtotime($plannedAt) === false) {
                    $violations[] = ['field' => 'planned_at', 'message' => 'Wajib berformat waktu RFC 3339.'];
                }
                $frequency = $this->checkString($input, 'frequency', 255, $violations);

                if ($violations !== []) {
                    throw ProblemException::validation('Data jadwal pemeliharaan berkala belum valid.', $violations);
                }

                $record = $this->repository->createSchedule(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    assetId: (string) $assetId,
                    coverageId: (string) $coverageId,
                    plannedAt: (string) $plannedAt,
                    frequency: (string) $frequency,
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
    public function confirmSchedule(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $scheduleIdRaw,
        array $input,
    ): array {
        $scheduleId = TransactionalMandateRunner::assertValidUuid($scheduleIdRaw, 'scheduleId');
        $canonical = $this->canonicalJson(['schedule_id' => $scheduleId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'confirmSchedule',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AST03', 'schedule.confirm'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($scheduleId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan persetujuan jadwal tidak valid.', $violations);
                }

                $record = $this->repository->confirmSchedule(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    scheduleId: $scheduleId,
                    baseRevision: (int) $baseRev,
                );

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $scheduleId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function maintenance(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $scheduleIdRaw,
        array $input,
    ): array {
        $scheduleId = TransactionalMandateRunner::assertValidUuid($scheduleIdRaw, 'scheduleId');
        $canonical = $this->canonicalJson(['schedule_id' => $scheduleId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'maintenance',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AST04', 'maintenance.submit'],
            candidateRoles: ['SP', 'TK', 'FL'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($scheduleId, $input, $idempotencyKey): array {
                [$checks, $proofIds] = $this->validateMaintenance($input);

                $locked = $this->repository->lockScheduleForMaintenance($scheduleId);
                if (! in_array($locked['state'], ['approved', 'rejected'], true)) {
                    throw ProblemException::conflict(
                        'SCHEDULE_NOT_APPROVED',
                        "Jadwal berstatus '{$locked['state']}' belum disetujui PIC untuk dikerjakan."
                    );
                }

                foreach ($proofIds as $proofId) {
                    $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, $proofId, $locked['site_id']);
                }

                $requestId = TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key');
                $defects = CoverageActivationPolicy::extractDefectSummaries($checks);
                $correctiveTicketId = null;

                if ($defects !== []) {
                    $correctiveTicketId = $this->correctiveTickets->openPreventiveDefectTicket(
                        mandate: $mandate,
                        requestId: $requestId,
                        coverageId: $locked['coverage_id'],
                        assetId: $locked['asset_id'],
                        scheduleId: $scheduleId,
                        defectSummary: implode('; ', $defects),
                        proofId: $proofIds[0] ?? null,
                    );
                }

                $record = $this->repository->saveMaintenanceChecks(
                    mandate: $mandate,
                    requestId: $requestId,
                    scheduleId: $scheduleId,
                    currentRevision: $locked['revision'],
                    siteId: $locked['site_id'],
                    checks: $checks,
                    proofIds: $proofIds,
                    correctiveTicketId: $correctiveTicketId,
                );

                return [
                    'status' => 201,
                    'body' => $record,
                    'target_id' => $scheduleId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reviewMaintenance(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $scheduleIdRaw,
        array $input,
    ): array {
        $scheduleId = TransactionalMandateRunner::assertValidUuid($scheduleIdRaw, 'scheduleId');
        $canonical = $this->canonicalJson(['schedule_id' => $scheduleId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'reviewMaintenance',
            canonicalPayloadJson: $canonical,
            allowedActions: ['AST04', 'maintenance.review'],
            candidateRoles: ['TP', 'KO'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($scheduleId, $input, $idempotencyKey): array {
                $violations = [];
                $baseRev = $this->checkRevision($input, $violations);
                $decision = $input['decision'] ?? null;
                if (! is_string($decision) || ! in_array($decision, ['approve', 'reject'], true)) {
                    $violations[] = ['field' => 'decision', 'message' => 'Harus approve atau reject.'];
                }
                $proofId = $this->checkUuid($input, 'proof_id', $violations);
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan keputusan pemeliharaan berkala tidak valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);

                $record = $this->repository->reviewMaintenance(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    scheduleId: $scheduleId,
                    baseRevision: (int) $baseRev,
                    decision: (string) $decision,
                    proofId: (string) $proofId,
                );

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $scheduleId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: list<array{item: string, result: string, note?: string}>, 1: list<string>}
     */
    private function validateMaintenance(array $input): array
    {
        $violations = [];
        $checks = [];
        $rawChecks = $input['checks'] ?? null;

        if (! is_array($rawChecks) || ! array_is_list($rawChecks) || count($rawChecks) < 1 || count($rawChecks) > 100) {
            $violations[] = ['field' => 'checks', 'message' => 'Daftar periksa wajib berisi 1–100 butir pemeriksaan.'];
        } else {
            foreach ($rawChecks as $idx => $c) {
                if (! is_array($c) || array_is_list($c)) {
                    $violations[] = ['field' => "checks.{$idx}", 'message' => 'Harus berupa objek checklist.'];

                    continue;
                }
                $extra = array_diff(array_keys($c), ['item', 'result', 'note']);
                if ($extra !== []) {
                    $violations[] = ['field' => "checks.{$idx}", 'message' => 'Bidang checklist di luar kontrak.'];
                }
                $item = $c['item'] ?? null;
                $res = $c['result'] ?? null;
                $note = $c['note'] ?? null;
                if (! is_string($item) || trim($item) === '' || mb_strlen($item) > 255) {
                    $violations[] = ['field' => "checks.{$idx}.item", 'message' => 'Butir wajib diisi (1–255 karakter).'];
                }
                if (! is_string($res) || trim($res) === '' || mb_strlen($res) > 255) {
                    $violations[] = ['field' => "checks.{$idx}.result", 'message' => 'Hasil wajib diisi (tidak boleh kosong).'];
                }
                if ($note !== null && (! is_string($note) || trim($note) === '' || mb_strlen($note) > 4000)) {
                    $violations[] = ['field' => "checks.{$idx}.note", 'message' => 'Catatan harus 1–4.000 karakter.'];
                }
                if (is_string($item) && trim($item) !== '' && is_string($res) && trim($res) !== '') {
                    $entry = ['item' => trim($item), 'result' => trim($res)];
                    if (is_string($note) && trim($note) !== '') {
                        $entry['note'] = trim($note);
                    }
                    $checks[] = $entry;
                }
            }
        }

        $proofIds = [];
        $rawProofs = $input['proof_ids'] ?? null;
        if (! is_array($rawProofs) || ! array_is_list($rawProofs) || count($rawProofs) < 1 || count($rawProofs) > 100) {
            $violations[] = ['field' => 'proof_ids', 'message' => 'Wajib menyertakan 1–100 UUID foto bukti pemeliharaan.'];
        } else {
            foreach ($rawProofs as $idx => $p) {
                if (! is_string($p)) {
                    $violations[] = ['field' => "proof_ids.{$idx}", 'message' => 'Harus berupa UUID.'];
                } else {
                    try {
                        $proofIds[] = TransactionalMandateRunner::assertValidUuid($p, 'proof_id');
                    } catch (ProblemException) {
                        $violations[] = ['field' => "proof_ids.{$idx}", 'message' => 'Format UUID tidak sah.'];
                    }
                }
            }
            if (count(array_unique($proofIds)) !== count($proofIds)) {
                $violations[] = ['field' => 'proof_ids', 'message' => 'Duplikasi proof_id tidak diizinkan.'];
            }
        }

        if ($violations !== []) {
            throw ProblemException::validation('Daftar periksa pemeliharaan berkala belum lengkap.', $violations);
        }

        return [$checks, $proofIds];
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function requireSiteUuid(array $input): string
    {
        $raw = $input['site_id'] ?? null;
        if (! is_string($raw)) {
            throw ProblemException::validation('site_id wajib berupa UUID.', [
                ['field' => 'site_id', 'message' => 'Wajib berupa UUID lokasi.'],
            ]);
        }

        return TransactionalMandateRunner::assertValidUuid($raw, 'site_id');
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
                throw ProblemException::forbidden('Kursor tidak sesuai konteks akun atau lokasi.', 'CURSOR_CONTEXT_MISMATCH');
            }

            return [$data['ts'], TransactionalMandateRunner::assertValidUuid($data['id'], 'cursor.id')];
        } catch (ProblemException $e) {
            throw $e;
        } catch (Throwable) {
            throw ProblemException::badRequest('Kursor paginasi rusak.', 'INVALID_CURSOR');
        }
    }
}
