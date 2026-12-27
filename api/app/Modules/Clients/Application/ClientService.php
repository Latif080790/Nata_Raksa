<?php

declare(strict_types=1);

namespace App\Modules\Clients\Application;

use App\Modules\Clients\Infrastructure\PgClientRepository;
use App\Modules\Delivery\Domain\EvidenceFileVerifierPort;
use App\Modules\Identity\Application\TransactionalMandateRunner;
use App\Modules\Identity\Domain\IdentityGatewayPort;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Domain\SessionContext;
use Throwable;

final class ClientService
{
    public function __construct(
        private readonly IdentityGatewayPort $gateway,
        private readonly PgClientRepository $repository,
        private readonly EvidenceFileVerifierPort $evidenceVerifier,
    ) {}

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor?: string}
     */
    public function listSites(
        SessionContext $session,
        string $mandateId,
        ?string $cursor,
        mixed $limitRaw,
    ): array {
        $limit = $this->parseLimit($limitRaw);

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['KLI01', 'site.list', 'site.read'],
            candidateRoles: ['OP', 'TP', 'FK', 'MK', 'KO'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($cursor, $limit): array {
                $afterTs = null;
                $afterId = null;
                if ($cursor !== null && $cursor !== '') {
                    [$afterTs, $afterId] = $this->decodeCursor($cursor, $mandate->personId, 'sites:'.$mandate->mandateId);
                }

                $res = $this->repository->querySites($afterTs, $afterId, $limit);
                $items = [];
                $lastCursorTs = null;
                $lastId = null;

                foreach ($res['rows'] as $row) {
                    $lastCursorTs = (string) $row['_cursor_ts'];
                    $lastId = (string) $row['id'];
                    unset($row['_cursor_ts']);
                    $items[] = $row;
                }

                $out = ['items' => $items];
                if ($res['has_more'] && $lastCursorTs !== null && $lastId !== null) {
                    $out['next_cursor'] = $this->encodeCursor($lastCursorTs, $lastId, $mandate->personId, 'sites:'.$mandate->mandateId);
                }

                return $out;
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function createSite(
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
            operation: 'createSite',
            canonicalPayloadJson: $canonical,
            allowedActions: ['KLI01', 'site.create'],
            candidateRoles: ['OP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($input, $idempotencyKey): array {
                $v = $this->validateCreateSite($input);

                if ($v['client_id'] !== strtolower($mandate->clientId) || $v['branch_id'] !== strtolower($mandate->branchId)) {
                    throw ProblemException::forbidden(
                        'Klien atau cabang outlet baru berada di luar cakupan mandat Admin Layanan.',
                        'SCOPE_MISMATCH'
                    );
                }

                $site = $this->repository->createSite(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    clientId: $v['client_id'],
                    branchId: $v['branch_id'],
                    name: $v['name'],
                    code: $v['code'],
                    address: $v['address'],
                    zone: $v['zone'],
                    timezone: $v['timezone'],
                    locale: $v['locale'],
                    contact: $v['contact'],
                    accessHours: $v['access_hours'],
                );

                return [
                    'status' => 201,
                    'body' => $site,
                    'target_id' => (string) $site['id'],
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function verifySite(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $siteIdRaw,
        array $input,
    ): array {
        $siteId = TransactionalMandateRunner::assertValidUuid($siteIdRaw, 'siteId');
        $canonical = $this->canonicalJson(['site_id' => $siteId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'verifySite',
            canonicalPayloadJson: $canonical,
            allowedActions: ['KLI01', 'site.verify'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($siteId, $input, $idempotencyKey): array {
                $proofRaw = $input['proof_id'] ?? null;
                if (! is_string($proofRaw)) {
                    throw ProblemException::validation('proof_id wajib berupa UUID.', [
                        ['field' => 'proof_id', 'message' => 'Wajib berupa UUID berkas terverifikasi.'],
                    ]);
                }
                $proofId = TransactionalMandateRunner::assertValidUuid($proofRaw, 'proof_id');
                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, $proofId);

                $record = $this->repository->verifySite(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    siteId: $siteId,
                    proofId: $proofId,
                );

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $siteId,
                ];
            }
        );
    }

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor?: string}
     */
    public function listContractTerms(
        SessionContext $session,
        string $mandateId,
        string $contractIdRaw,
        ?string $cursor,
        mixed $limitRaw,
    ): array {
        $contractId = TransactionalMandateRunner::assertValidUuid($contractIdRaw, 'contractId');
        $limit = $this->parseLimit($limitRaw);

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['KLI02', 'SLA01', 'terms.list'],
            candidateRoles: ['OW', 'OP', 'TP', 'FK', 'PK', 'MK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($contractId, $cursor, $limit): array {
                $afterTs = null;
                $afterId = null;
                if ($cursor !== null && $cursor !== '') {
                    [$afterTs, $afterId] = $this->decodeCursor($cursor, $mandate->personId, 'terms:'.$contractId);
                }

                $res = $this->repository->queryContractTerms($contractId, $afterTs, $afterId, $limit);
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
                    $out['next_cursor'] = $this->encodeCursor($lastTs, $lastId, $mandate->personId, 'terms:'.$contractId);
                }

                return $out;
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function createTerms(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $contractIdRaw,
        array $input,
    ): array {
        $contractId = TransactionalMandateRunner::assertValidUuid($contractIdRaw, 'contractId');
        $canonical = $this->canonicalJson(['contract_id' => $contractId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'createTerms',
            canonicalPayloadJson: $canonical,
            allowedActions: ['KLI02', 'terms.create'],
            candidateRoles: ['OP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($contractId, $input, $idempotencyKey): array {
                $v = $this->validateCreateTerms($input);
                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, $v['document_id']);

                $terms = $this->repository->createContractTerms(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    contractId: $contractId,
                    startsOn: $v['starts_on'],
                    endsOn: $v['ends_on'],
                    siteIds: $v['site_ids'],
                    feeIdr: $v['fee_idr'],
                    documentId: $v['document_id'],
                    parameters: $v['parameters'],
                );

                return [
                    'status' => 201,
                    'body' => $terms,
                    'target_id' => (string) $terms['id'],
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function signTerms(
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
            operation: 'signTerms',
            canonicalPayloadJson: $canonical,
            allowedActions: ['KLI02', 'terms.sign'],
            candidateRoles: ['OW', 'PK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($termsId, $input, $idempotencyKey): array {
                $baseRev = $input['base_revision'] ?? null;
                $decision = $input['decision'] ?? null;
                $proofRaw = $input['proof_id'] ?? null;

                $violations = [];
                if (! is_int($baseRev) || $baseRev < 1) {
                    $violations[] = ['field' => 'base_revision', 'message' => 'Harus bilangan bulat >= 1.'];
                }
                if (! is_string($decision) || ! in_array($decision, ['approve', 'reject'], true)) {
                    $violations[] = ['field' => 'decision', 'message' => 'Harus bernilai approve atau reject.'];
                }
                $proofId = null;
                if (! is_string($proofRaw)) {
                    $violations[] = ['field' => 'proof_id', 'message' => 'Harus berupa UUID.'];
                } else {
                    try {
                        $proofId = TransactionalMandateRunner::assertValidUuid($proofRaw, 'proof_id');
                    } catch (ProblemException) {
                        $violations[] = ['field' => 'proof_id', 'message' => 'Format UUID tidak sah.'];
                    }
                }
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan tanda tangan kontrak tidak valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId);

                $record = $this->repository->signTerms(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    termsId: $termsId,
                    baseRevision: (int) $baseRev,
                    decision: (string) $decision,
                    proofId: (string) $proofId,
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
    public function createOrder(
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
        $canonical = $this->canonicalJson($input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'createOrder',
            canonicalPayloadJson: $canonical,
            allowedActions: ['KLI03', 'order.create'],
            candidateRoles: ['OP', 'MK', 'KO'],
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($siteId, $input, $idempotencyKey): array {
                $scope = $input['scope'] ?? null;
                $offerRaw = $input['accepted_offer_id'] ?? null;
                $paymentMethod = $input['payment_method'] ?? null;

                $violations = [];
                if (! is_string($scope) || trim($scope) === '' || mb_strlen($scope) > 4000) {
                    $violations[] = ['field' => 'scope', 'message' => 'Lingkup pekerjaan wajib diisi (1–4.000 karakter).'];
                }
                $offerId = null;
                if (! is_string($offerRaw)) {
                    $violations[] = ['field' => 'accepted_offer_id', 'message' => 'Wajib berupa UUID penawaran.'];
                } else {
                    try {
                        $offerId = TransactionalMandateRunner::assertValidUuid($offerRaw, 'accepted_offer_id');
                    } catch (ProblemException) {
                        $violations[] = ['field' => 'accepted_offer_id', 'message' => 'Format UUID tidak sah.'];
                    }
                }
                if (! is_string($paymentMethod) || trim($paymentMethod) === '' || mb_strlen($paymentMethod) > 255) {
                    $violations[] = ['field' => 'payment_method', 'message' => 'Metode pembayaran wajib diisi (1–255 karakter).'];
                }
                if ($violations !== []) {
                    throw ProblemException::validation('Data pesanan insidental belum valid.', $violations);
                }

                $record = $this->repository->createOrder(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    siteId: $siteId,
                    scope: trim((string) $scope),
                    acceptedOfferId: (string) $offerId,
                    paymentMethod: trim((string) $paymentMethod),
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
    public function acceptOrder(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $orderIdRaw,
        array $input,
    ): array {
        $orderId = TransactionalMandateRunner::assertValidUuid($orderIdRaw, 'orderId');
        $canonical = $this->canonicalJson(['order_id' => $orderId] + $input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'acceptOrder',
            canonicalPayloadJson: $canonical,
            allowedActions: ['KLI03', 'order.accept'],
            candidateRoles: ['PK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($orderId, $input, $idempotencyKey): array {
                $baseRev = $input['base_revision'] ?? null;
                $proofRaw = $input['proof_id'] ?? null;

                $violations = [];
                if (! is_int($baseRev) || $baseRev < 1) {
                    $violations[] = ['field' => 'base_revision', 'message' => 'Harus bilangan bulat >= 1.'];
                }
                $proofId = null;
                if (! is_string($proofRaw)) {
                    $violations[] = ['field' => 'proof_id', 'message' => 'Harus berupa UUID.'];
                } else {
                    try {
                        $proofId = TransactionalMandateRunner::assertValidUuid($proofRaw, 'proof_id');
                    } catch (ProblemException) {
                        $violations[] = ['field' => 'proof_id', 'message' => 'Format UUID tidak sah.'];
                    }
                }
                if ($violations !== []) {
                    throw ProblemException::validation('Masukan persetujuan pesanan insidental tidak valid.', $violations);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);

                $record = $this->repository->acceptOrder(
                    mandate: $mandate,
                    requestId: TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    orderId: $orderId,
                    baseRevision: (int) $baseRev,
                    proofId: (string) $proofId,
                );

                return [
                    'status' => 200,
                    'body' => $record,
                    'target_id' => $orderId,
                ];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{client_id: string, branch_id: string, name: string, code: string, address: string, zone: string, timezone: string, locale: string, contact: array{channel: string, value: string}, access_hours: string}
     */
    private function validateCreateSite(array $input): array
    {
        $violations = [];
        $clientId = $this->checkUuidField($input, 'client_id', $violations);
        $branchId = $this->checkUuidField($input, 'branch_id', $violations);
        $name = $this->checkStringField($input, 'name', 255, $violations);
        $code = $this->checkStringField($input, 'code', 255, $violations);
        $address = $this->checkStringField($input, 'address', 4000, $violations);
        $zone = $this->checkStringField($input, 'zone', 255, $violations);
        $timezone = $this->checkStringField($input, 'timezone', 255, $violations);
        $accessHours = $this->checkStringField($input, 'access_hours', 255, $violations);

        $locale = $input['locale'] ?? null;
        if (! is_string($locale) || ! in_array($locale, ['id_ID', 'en_US'], true)) {
            $violations[] = ['field' => 'locale', 'message' => 'Harus bernilai id_ID atau en_US.'];
        }

        $contact = $input['contact'] ?? null;
        $cleanContact = ['channel' => 'whatsapp', 'value' => ''];
        if (! is_array($contact) || array_is_list($contact)) {
            $violations[] = ['field' => 'contact', 'message' => 'Harus berupa objek kontak {channel, value}.'];
        } else {
            $extra = array_diff(array_keys($contact), ['channel', 'value']);
            if ($extra !== []) {
                $violations[] = ['field' => 'contact', 'message' => 'Bidang kontak tidak diizinkan.'];
            }
            $ch = $contact['channel'] ?? null;
            $val = $contact['value'] ?? null;
            if (! is_string($ch) || ! in_array($ch, ['email', 'whatsapp'], true)) {
                $violations[] = ['field' => 'contact.channel', 'message' => 'Harus email atau whatsapp.'];
            }
            if (! is_string($val) || trim($val) === '' || mb_strlen($val) > 255) {
                $violations[] = ['field' => 'contact.value', 'message' => 'Nilai kontak wajib diisi (1–255 karakter).'];
            }
            if (is_string($ch) && is_string($val)) {
                $cleanContact = ['channel' => $ch, 'value' => trim($val)];
            }
        }

        if ($violations !== []) {
            throw ProblemException::validation('Data pendaftaran outlet baru belum lengkap atau tidak sah.', $violations);
        }

        return [
            'client_id' => (string) $clientId,
            'branch_id' => (string) $branchId,
            'name' => (string) $name,
            'code' => (string) $code,
            'address' => (string) $address,
            'zone' => (string) $zone,
            'timezone' => (string) $timezone,
            'locale' => (string) $locale,
            'contact' => $cleanContact,
            'access_hours' => (string) $accessHours,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{starts_on: string, ends_on: ?string, site_ids: list<string>, fee_idr: int, document_id: string, parameters: list<array{field: string, value: string, unit?: string}>}
     */
    private function validateCreateTerms(array $input): array
    {
        $violations = [];

        $startsOn = $input['starts_on'] ?? null;
        if (! is_string($startsOn) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $startsOn)) {
            $violations[] = ['field' => 'starts_on', 'message' => 'Harus berformat tanggal YYYY-MM-DD.'];
        }

        $endsOn = null;
        if (array_key_exists('ends_on', $input)) {
            if (! is_string($input['ends_on']) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $input['ends_on'])) {
                $violations[] = ['field' => 'ends_on', 'message' => 'Harus berformat tanggal YYYY-MM-DD.'];
            } elseif (is_string($startsOn) && $input['ends_on'] < $startsOn) {
                $violations[] = ['field' => 'ends_on', 'message' => 'Tanggal berakhir tidak boleh sebelum tanggal mulai.'];
            } else {
                $endsOn = $input['ends_on'];
            }
        }

        $siteIds = [];
        $rawSites = $input['site_ids'] ?? null;
        if (! is_array($rawSites) || ! array_is_list($rawSites) || count($rawSites) < 1 || count($rawSites) > 100) {
            $violations[] = ['field' => 'site_ids', 'message' => 'Wajib berupa daftar 1–100 UUID outlet.'];
        } else {
            foreach ($rawSites as $idx => $s) {
                if (! is_string($s)) {
                    $violations[] = ['field' => "site_ids.{$idx}", 'message' => 'Harus berupa UUID.'];
                } else {
                    try {
                        $siteIds[] = TransactionalMandateRunner::assertValidUuid($s, 'site_id');
                    } catch (ProblemException) {
                        $violations[] = ['field' => "site_ids.{$idx}", 'message' => 'Format UUID tidak sah.'];
                    }
                }
            }
            if (count(array_unique($siteIds)) !== count($siteIds)) {
                $violations[] = ['field' => 'site_ids', 'message' => 'Duplikasi site_id dalam satu versi kontrak tidak diizinkan.'];
            }
        }

        $feeIdr = $input['fee_idr'] ?? null;
        if (! is_int($feeIdr) || $feeIdr < 0) {
            $violations[] = ['field' => 'fee_idr', 'message' => 'Harus berupa bilangan bulat >= 0.'];
        }

        $docId = $this->checkUuidField($input, 'document_id', $violations);

        $parameters = [];
        $rawParams = $input['parameters'] ?? null;
        if (! is_array($rawParams) || ! array_is_list($rawParams) || count($rawParams) < 1 || count($rawParams) > 100) {
            $violations[] = ['field' => 'parameters', 'message' => 'Wajib berupa daftar 1–100 parameter kontrak.'];
        } else {
            foreach ($rawParams as $idx => $part) {
                if (! is_array($part) || array_is_list($part)) {
                    $violations[] = ['field' => "parameters.{$idx}", 'message' => 'Harus berupa objek parameter.'];

                    continue;
                }
                $extra = array_diff(array_keys($part), ['field', 'value', 'unit']);
                if ($extra !== []) {
                    $violations[] = ['field' => "parameters.{$idx}", 'message' => 'Bidang parameter di luar kontrak.'];
                }
                $f = $part['field'] ?? null;
                $v = $part['value'] ?? null;
                $u = $part['unit'] ?? null;
                if (! is_string($f) || trim($f) === '' || mb_strlen($f) > 255) {
                    $violations[] = ['field' => "parameters.{$idx}.field", 'message' => 'Wajib teks 1–255 karakter.'];
                }
                if (! is_string($v) || trim($v) === '' || mb_strlen($v) > 255) {
                    $violations[] = ['field' => "parameters.{$idx}.value", 'message' => 'Wajib teks 1–255 karakter.'];
                }
                if ($u !== null && (! is_string($u) || trim($u) === '' || mb_strlen($u) > 255)) {
                    $violations[] = ['field' => "parameters.{$idx}.unit", 'message' => 'Unit harus teks 1–255 karakter.'];
                }
                if (is_string($f) && is_string($v)) {
                    $cleanPart = ['field' => trim($f), 'value' => trim($v)];
                    if (is_string($u) && trim($u) !== '') {
                        $cleanPart['unit'] = trim($u);
                    }
                    $parameters[] = $cleanPart;
                }
            }
        }

        if ($violations !== []) {
            throw ProblemException::validation('Data versi kontrak belum valid.', $violations);
        }

        return [
            'starts_on' => (string) $startsOn,
            'ends_on' => $endsOn,
            'site_ids' => $siteIds,
            'fee_idr' => (int) $feeIdr,
            'document_id' => (string) $docId,
            'parameters' => $parameters,
        ];
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     */
    private function checkUuidField(array $input, string $field, array &$violations): ?string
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
    private function checkStringField(array $input, string $field, int $maxLen, array &$violations): ?string
    {
        $val = $input[$field] ?? null;
        if (! is_string($val) || trim($val) === '' || mb_strlen($val) > $maxLen) {
            $violations[] = ['field' => $field, 'message' => "Wajib berupa teks 1–{$maxLen} karakter."];

            return null;
        }

        return trim($val);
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
