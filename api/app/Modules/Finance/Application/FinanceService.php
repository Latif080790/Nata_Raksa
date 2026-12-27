<?php

declare(strict_types=1);

namespace App\Modules\Finance\Application;

use App\Modules\Delivery\Domain\EvidenceFileVerifierPort;
use App\Modules\Finance\Infrastructure\PgFinanceRepository;
use App\Modules\Identity\Application\TransactionalMandateRunner;
use App\Modules\Identity\Domain\IdentityGatewayPort;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Domain\SessionContext;

final class FinanceService
{
    public function __construct(
        private readonly IdentityGatewayPort $gateway,
        private readonly PgFinanceRepository $repository,
        private readonly EvidenceFileVerifierPort $evidenceVerifier,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function walletSummary(SessionContext $session, string $mandateId, string $walletIdRaw): array
    {
        $walletId = TransactionalMandateRunner::assertValidUuid($walletIdRaw, 'walletId');

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['DEP01'],
            candidateRoles: ['FK', 'OT', 'OW', 'KK'],
            requiredSiteId: null,
            callback: fn (): array => $this->repository->getWalletSummary($walletId),
        );
    }

    /**
     * @return array{items: list<array<string, mixed>>, next_cursor?: string}
     */
    public function walletEntries(
        SessionContext $session,
        string $mandateId,
        string $walletIdRaw,
        ?string $fromDate,
        ?string $toDate,
        ?string $cursor,
        mixed $limitRaw,
    ): array {
        $walletId = TransactionalMandateRunner::assertValidUuid($walletIdRaw, 'walletId');
        if ($fromDate === null || ! $this->isValidDate($fromDate) || $toDate === null || ! $this->isValidDate($toDate)) {
            throw ProblemException::badRequest('Parameter from dan to wajib berformat tanggal YYYY-MM-DD.');
        }
        $limit = $this->parseLimit($limitRaw);

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['DEP01'],
            candidateRoles: ['FK', 'OT', 'OW', 'KK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($walletId, $fromDate, $toDate, $cursor, $limit): array {
                $afterTs = null;
                $afterId = null;
                if ($cursor !== null && $cursor !== '') {
                    [$afterTs, $afterId] = $this->decodeCursor($cursor, $mandate->personId, 'entries:'.$walletId);
                }
                $res = $this->repository->queryWalletEntries($walletId, $fromDate, $toDate, $afterTs, $afterId, $limit);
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
                    $out['next_cursor'] = $this->encodeCursor($lastTs, $lastId, $mandate->personId, 'entries:'.$walletId);
                }

                return $out;
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function topup(SessionContext $session, string $mandateId, string $idempotencyKey, string $walletIdRaw, array $input): array
    {
        $walletId = TransactionalMandateRunner::assertValidUuid($walletIdRaw, 'walletId');
        $siteId = $this->requireSiteUuid($input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'topup',
            canonicalPayloadJson: $this->canonicalJson(['wallet_id' => $walletId] + $input),
            allowedActions: ['DEP01'],
            candidateRoles: ['FK'],
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($walletId, $siteId, $input): array {
                $v = [];
                $amountIdr = $this->checkPositiveInt($input, 'amount_idr', $v);
                $bankRef = $this->checkString($input, 'bank_ref', 255, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan pengajuan isi saldo belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $siteId);
                $rec = $this->repository->createTopup($mandate, $walletId, $siteId, (int) $amountIdr, (string) $bankRef, (string) $proofId);

                return ['status' => 201, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function confirmTopup(SessionContext $session, string $mandateId, string $idempotencyKey, string $creditIdRaw, array $input): array
    {
        $creditId = TransactionalMandateRunner::assertValidUuid($creditIdRaw, 'creditId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'confirmTopup',
            canonicalPayloadJson: $this->canonicalJson(['credit_id' => $creditId] + $input),
            allowedActions: ['DEP01'],
            candidateRoles: ['OT'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($creditId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $decision = $this->checkApproveReject($input, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan verifikasi isi saldo belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $rec = $this->repository->confirmTopup($mandate, $creditId, (int) $baseRev, (string) $decision, (string) $proofId);

                return ['status' => 200, 'body' => $rec, 'target_id' => $creditId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reserveFunds(SessionContext $session, string $mandateId, string $idempotencyKey, string $walletIdRaw, array $input): array
    {
        $walletId = TransactionalMandateRunner::assertValidUuid($walletIdRaw, 'walletId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'reserveFunds',
            canonicalPayloadJson: $this->canonicalJson(['wallet_id' => $walletId] + $input),
            allowedActions: ['DEP02'],
            candidateRoles: ['OT'],
            requiredSiteId: null,
            callback: function () use ($idempotencyKey, $walletId, $input): array {
                $v = [];
                $quoteId = $this->checkUuid($input, 'quote_id', $v);
                $amountIdr = $this->checkPositiveInt($input, 'amount_idr', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan cadangan dana deposit belum valid.', $v);
                }

                $proof = $this->repository->executeDepositProcess(
                    'reserve',
                    TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    $walletId,
                    (string) $quoteId,
                    (int) $amountIdr
                );

                return ['status' => 200, 'body' => $proof, 'target_id' => (string) $proof['proof_id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function changeFunding(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'changeFunding',
            canonicalPayloadJson: $this->canonicalJson(['wo_id' => $woId] + $input),
            allowedActions: ['DEP03'],
            candidateRoles: ['OT', 'PK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input): array {
                $v = [];
                $this->checkRevision($input, $v);
                $method = $this->checkString($input, 'method', 255, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                $decision = $this->checkApproveReject($input, $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan perubahan metode pendanaan belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $rec = $this->repository->changeFunding($mandate, $woId, (string) $method, (string) $decision);

                return ['status' => 200, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function verifyReceipt(SessionContext $session, string $mandateId, string $idempotencyKey, string $receiptIdRaw, array $input): array
    {
        $receiptId = TransactionalMandateRunner::assertValidUuid($receiptIdRaw, 'receiptId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'verifyReceipt',
            canonicalPayloadJson: $this->canonicalJson(['receipt_id' => $receiptId] + $input),
            allowedActions: ['DEP04'],
            candidateRoles: ['FK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($receiptId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                $amountIdr = $this->checkPositiveInt($input, 'amount_idr', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan verifikasi nota belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $rec = $this->repository->verifyReceipt($mandate, $receiptId, (int) $baseRev, (string) $proofId, (int) $amountIdr);

                return ['status' => 201, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function settleFunds(SessionContext $session, string $mandateId, string $idempotencyKey, string $walletIdRaw, array $input): array
    {
        $walletId = TransactionalMandateRunner::assertValidUuid($walletIdRaw, 'walletId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'settleFunds',
            canonicalPayloadJson: $this->canonicalJson(['wallet_id' => $walletId] + $input),
            allowedActions: ['DEP04'],
            candidateRoles: ['OT'],
            requiredSiteId: null,
            callback: function () use ($idempotencyKey, $walletId, $input): array {
                $v = [];
                $quoteId = $this->checkUuid($input, 'quote_id', $v);
                $amountIdr = $this->checkPositiveInt($input, 'amount_idr', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan pelunasan deposit belum valid.', $v);
                }

                $proof = $this->repository->executeDepositProcess(
                    'settle',
                    TransactionalMandateRunner::assertValidUuid($idempotencyKey, 'Idempotency-Key'),
                    $walletId,
                    (string) $quoteId,
                    (int) $amountIdr
                );

                return ['status' => 200, 'body' => $proof, 'target_id' => (string) $proof['proof_id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function prepareInvoice(SessionContext $session, string $mandateId, string $idempotencyKey, array $input): array
    {
        $siteId = $this->requireSiteUuid($input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'prepareInvoice',
            canonicalPayloadJson: $this->canonicalJson($input),
            allowedActions: ['DEP05'],
            candidateRoles: ['FK'],
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($siteId, $input): array {
                $v = [];
                $coverageId = array_key_exists('coverage_id', $input) ? $this->checkUuid($input, 'coverage_id', $v) : null;
                $kind = $input['kind'] ?? null;
                if (! is_string($kind) || ! in_array($kind, ['audit', 'repair', 'retainer', 'extra'], true)) {
                    $v[] = ['field' => 'kind', 'message' => 'Harus audit, repair, retainer, atau extra.'];
                }
                $periodFrom = $this->checkDate($input, 'period_from', $v);
                $periodTo = $this->checkDate($input, 'period_to', $v);
                $dueOn = $this->checkDate($input, 'due_on', $v);
                $sourceIds = $this->checkUuidList($input, 'source_ids', $v);
                if ($periodFrom !== null && $periodTo !== null && $periodTo < $periodFrom) {
                    $v[] = ['field' => 'period_to', 'message' => 'Tidak boleh mendahului period_from.'];
                }
                if ($v !== []) {
                    throw ProblemException::validation('Masukan pembuatan invoice belum valid.', $v);
                }

                $inv = $this->repository->prepareInvoice($mandate, $siteId, $coverageId, (string) $kind, (string) $periodFrom, (string) $periodTo, (string) $dueOn, $sourceIds);

                return ['status' => 201, 'body' => $inv, 'target_id' => (string) $inv['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function releaseInvoice(SessionContext $session, string $mandateId, string $idempotencyKey, string $invoiceIdRaw, array $input): array
    {
        $invoiceId = TransactionalMandateRunner::assertValidUuid($invoiceIdRaw, 'invoiceId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'releaseInvoice',
            canonicalPayloadJson: $this->canonicalJson(['invoice_id' => $invoiceId] + $input),
            allowedActions: ['DEP05'],
            candidateRoles: ['OT'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($invoiceId, $input): array {
                $v = [];
                $decision = $this->checkApproveReject($input, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan rilis invoice belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $inv = $this->repository->releaseInvoice($mandate, $invoiceId, (string) $decision, (string) $proofId);

                return ['status' => 200, 'body' => $inv, 'target_id' => $invoiceId];
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getInvoice(SessionContext $session, string $mandateId, string $invoiceIdRaw): array
    {
        $invoiceId = TransactionalMandateRunner::assertValidUuid($invoiceIdRaw, 'invoiceId');

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['DEP05', 'KEU03'],
            candidateRoles: ['FK', 'OT', 'KK'],
            requiredSiteId: null,
            callback: fn (): array => $this->repository->getInvoice($invoiceId),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function advance(SessionContext $session, string $mandateId, string $idempotencyKey, array $input): array
    {
        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'advance',
            canonicalPayloadJson: $this->canonicalJson($input),
            allowedActions: ['KEU01'],
            candidateRoles: ['FK', 'TK', 'SP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($input): array {
                $v = [];
                $woId = $this->checkUuid($input, 'wo_id', $v);
                $amountIdr = $this->checkPositiveInt($input, 'amount_idr', $v);
                $dueOn = $this->checkDate($input, 'due_on', $v);
                $purpose = $this->checkString($input, 'purpose', 4000, $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan pengajuan kasbon belum valid.', $v);
                }

                $rec = $this->repository->createAdvance($mandate, (string) $woId, (int) $amountIdr, (string) $dueOn, (string) $purpose);

                return ['status' => 201, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function approveAdvance(SessionContext $session, string $mandateId, string $idempotencyKey, string $advanceIdRaw, array $input): array
    {
        $advanceId = TransactionalMandateRunner::assertValidUuid($advanceIdRaw, 'advanceId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'approveAdvance',
            canonicalPayloadJson: $this->canonicalJson(['advance_id' => $advanceId] + $input),
            allowedActions: ['KEU01'],
            candidateRoles: ['OT'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($advanceId, $input): array {
                $v = [];
                $decision = $this->checkApproveReject($input, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan keputusan kasbon belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $rec = $this->repository->approveAdvance($mandate, $advanceId, (string) $decision, (string) $proofId);

                return ['status' => 200, 'body' => $rec, 'target_id' => $advanceId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function receipt(SessionContext $session, string $mandateId, string $idempotencyKey, string $quoteIdRaw, array $input): array
    {
        $quoteId = TransactionalMandateRunner::assertValidUuid($quoteIdRaw, 'quoteId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'receipt',
            canonicalPayloadJson: $this->canonicalJson(['quote_id' => $quoteId] + $input),
            allowedActions: ['KEU02'],
            candidateRoles: ['TK', 'SP', 'FL', 'FK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($quoteId, $input): array {
                $v = [];
                $amountIdr = $this->checkPositiveInt($input, 'amount_idr', $v);
                $proofId = array_key_exists('proof_id', $input) ? $this->checkUuid($input, 'proof_id', $v) : null;
                $exceptionReason = array_key_exists('exception_reason', $input) ? $this->checkString($input, 'exception_reason', 4000, $v) : null;
                if ($proofId === null && $exceptionReason === null) {
                    $v[] = ['field' => 'proof_id', 'message' => 'Wajib menyertakan proof_id atau exception_reason.'];
                }
                if ($v !== []) {
                    throw ProblemException::validation('Masukan pengajuan nota belum valid.', $v);
                }

                if ($proofId !== null) {
                    $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, $proofId, $mandate->siteId);
                }
                $rec = $this->repository->submitReceipt($mandate, $quoteId, (int) $amountIdr, $proofId, $exceptionReason);

                return ['status' => 201, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function receiptException(SessionContext $session, string $mandateId, string $idempotencyKey, string $receiptIdRaw, array $input): array
    {
        $receiptId = TransactionalMandateRunner::assertValidUuid($receiptIdRaw, 'receiptId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'receiptException',
            canonicalPayloadJson: $this->canonicalJson(['receipt_id' => $receiptId] + $input),
            allowedActions: ['KEU02'],
            candidateRoles: ['OT'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($receiptId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $decision = $this->checkApproveReject($input, $v);
                $altFileId = $this->checkUuid($input, 'alternative_file_id', $v);
                $reason = $this->checkString($input, 'reason', 4000, $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan tinjauan pengecualian nota belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $altFileId, $mandate->siteId);
                $rec = $this->repository->reviewReceiptException($mandate, $receiptId, (int) $baseRev, (string) $decision, (string) $altFileId, (string) $reason);

                return ['status' => 200, 'body' => $rec, 'target_id' => $receiptId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function payment(SessionContext $session, string $mandateId, string $idempotencyKey, array $input): array
    {
        $siteId = $this->requireSiteUuid($input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'payment',
            canonicalPayloadJson: $this->canonicalJson($input),
            allowedActions: ['KEU03'],
            candidateRoles: ['FK'],
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($siteId, $input): array {
                $v = [];
                $kind = $input['kind'] ?? null;
                if (! is_string($kind) || ! in_array($kind, ['incoming', 'outgoing', 'transfer'], true)) {
                    $v[] = ['field' => 'kind', 'message' => 'Harus incoming, outgoing, atau transfer.'];
                }
                $cashbookId = $this->checkUuid($input, 'cashbook_id', $v);
                $amountIdr = $this->checkPositiveInt($input, 'amount_idr', $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                $invoiceId = array_key_exists('invoice_id', $input) ? $this->checkUuid($input, 'invoice_id', $v) : null;
                $payableId = array_key_exists('payable_id', $input) ? $this->checkUuid($input, 'payable_id', $v) : null;
                $destId = array_key_exists('destination_id', $input) ? $this->checkUuid($input, 'destination_id', $v) : null;
                if ($kind === 'transfer' && $destId === null) {
                    $v[] = ['field' => 'destination_id', 'message' => 'Wajib diisi untuk transfer antar rekening.'];
                }
                if ($v !== []) {
                    throw ProblemException::validation('Masukan pengajuan pembayaran belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $siteId);
                $rec = $this->repository->createPayment($mandate, $siteId, (string) $kind, (string) $cashbookId, $destId, $invoiceId, $payableId, (int) $amountIdr, (string) $proofId);

                return ['status' => 201, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function paymentDecision(SessionContext $session, string $mandateId, string $idempotencyKey, string $paymentIdRaw, array $input): array
    {
        $paymentId = TransactionalMandateRunner::assertValidUuid($paymentIdRaw, 'paymentId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'paymentDecision',
            canonicalPayloadJson: $this->canonicalJson(['payment_id' => $paymentId] + $input),
            allowedActions: ['KEU03'],
            candidateRoles: ['OT'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($paymentId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $decision = $this->checkApproveReject($input, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan keputusan pembayaran belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $rec = $this->repository->decidePayment($mandate, $paymentId, (int) $baseRev, (string) $decision, (string) $proofId);

                return ['status' => 200, 'body' => $rec, 'target_id' => $paymentId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function correction(SessionContext $session, string $mandateId, string $idempotencyKey, string $entryIdRaw, array $input): array
    {
        $entryId = TransactionalMandateRunner::assertValidUuid($entryIdRaw, 'entryId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'correction',
            canonicalPayloadJson: $this->canonicalJson(['entry_id' => $entryId] + $input),
            allowedActions: ['KEU04'],
            candidateRoles: ['FK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($entryId, $input): array {
                $v = [];
                $reason = $this->checkString($input, 'reason', 4000, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan pengajuan koreksi belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $rec = $this->repository->createCorrection($mandate, $entryId, (string) $reason, (string) $proofId);

                return ['status' => 201, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function correctionDecision(SessionContext $session, string $mandateId, string $idempotencyKey, string $correctionIdRaw, array $input): array
    {
        $correctionId = TransactionalMandateRunner::assertValidUuid($correctionIdRaw, 'correctionId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'correctionDecision',
            canonicalPayloadJson: $this->canonicalJson(['correction_id' => $correctionId] + $input),
            allowedActions: ['KEU04'],
            candidateRoles: ['OT'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($correctionId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $decision = $this->checkApproveReject($input, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan keputusan koreksi belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $rec = $this->repository->decideCorrection($mandate, $correctionId, (int) $baseRev, (string) $decision, (string) $proofId);

                return ['status' => 200, 'body' => $rec, 'target_id' => $correctionId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reconcile(SessionContext $session, string $mandateId, string $idempotencyKey, array $input): array
    {
        $siteId = $this->requireSiteUuid($input);

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'reconcile',
            canonicalPayloadJson: $this->canonicalJson($input),
            allowedActions: ['KEU04'],
            candidateRoles: ['FK'],
            requiredSiteId: $siteId,
            callback: function (MandateContext $mandate) use ($siteId, $input): array {
                $v = [];
                $accountId = $this->checkUuid($input, 'account_id', $v);
                $accountType = $input['account_type'] ?? null;
                if (! is_string($accountType) || ! in_array($accountType, ['wallet', 'cashbook'], true)) {
                    $v[] = ['field' => 'account_type', 'message' => 'Harus wallet atau cashbook.'];
                }
                $throughDate = $this->checkDate($input, 'through_date', $v);
                $observedIdr = $input['observed_idr'] ?? null;
                if (! is_int($observedIdr) || $observedIdr < 0 || $observedIdr > 9007199254740991) {
                    $v[] = ['field' => 'observed_idr', 'message' => 'Wajib bilangan bulat >= 0.'];
                }
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan rekonsiliasi belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $siteId);
                $rec = $this->repository->createReconciliation($mandate, $siteId, (string) $accountId, (string) $accountType, (string) $throughDate, (int) $observedIdr, (string) $proofId);

                return ['status' => 201, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function closePeriod(SessionContext $session, string $mandateId, string $idempotencyKey, string $reconciliationIdRaw, array $input): array
    {
        $reconciliationId = TransactionalMandateRunner::assertValidUuid($reconciliationIdRaw, 'reconciliationId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'closePeriod',
            canonicalPayloadJson: $this->canonicalJson(['reconciliation_id' => $reconciliationId] + $input),
            allowedActions: ['KEU04'],
            candidateRoles: ['OT'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($reconciliationId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan penutupan periode belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $rec = $this->repository->closePeriod($mandate, $reconciliationId, (int) $baseRev, (string) $proofId);

                return ['status' => 200, 'body' => $rec, 'target_id' => $reconciliationId];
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
            throw ProblemException::badRequest('site_id wajib berformat UUID.');
        }

        return TransactionalMandateRunner::assertValidUuid($raw, 'site_id');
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

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     */
    private function checkApproveReject(array $input, array &$violations): ?string
    {
        $val = $input['decision'] ?? null;
        if (! is_string($val) || ! in_array($val, ['approve', 'reject'], true)) {
            $violations[] = ['field' => 'decision', 'message' => 'Harus approve atau reject.'];

            return null;
        }

        return $val;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     */
    private function checkPositiveInt(array $input, string $field, array &$violations): ?int
    {
        $val = $input[$field] ?? null;
        if (! is_int($val) || $val < 1 || $val > 9007199254740991) {
            $violations[] = ['field' => $field, 'message' => 'Wajib bilangan bulat positif aman.'];

            return null;
        }

        return $val;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     */
    private function checkUuid(array $input, string $field, array &$violations): ?string
    {
        $val = $input[$field] ?? null;
        if (! is_string($val) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $val)) {
            $violations[] = ['field' => $field, 'message' => 'Wajib UUID valid.'];

            return null;
        }

        return strtolower($val);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     * @return list<string>
     */
    private function checkUuidList(array $input, string $field, array &$violations): array
    {
        $val = $input[$field] ?? null;
        if (! is_array($val) || ! array_is_list($val) || $val === [] || count($val) > 100) {
            $violations[] = ['field' => $field, 'message' => 'Wajib array 1..100 UUID.'];

            return [];
        }
        $out = [];
        foreach ($val as $idx => $item) {
            if (! is_string($item) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $item)) {
                $violations[] = ['field' => "{$field}.{$idx}", 'message' => 'Wajib UUID valid.'];
            } else {
                $out[] = strtolower($item);
            }
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     */
    private function checkString(array $input, string $field, int $maxLen, array &$violations): ?string
    {
        $val = $input[$field] ?? null;
        if (! is_string($val) || trim($val) === '' || mb_strlen($val) > $maxLen) {
            $violations[] = ['field' => $field, 'message' => "Wajib teks tidak kosong maks. {$maxLen} karakter."];

            return null;
        }

        return trim($val);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     */
    private function checkDate(array $input, string $field, array &$violations): ?string
    {
        $val = $input[$field] ?? null;
        if (! is_string($val) || ! $this->isValidDate($val)) {
            $violations[] = ['field' => $field, 'message' => 'Wajib tanggal YYYY-MM-DD.'];

            return null;
        }

        return $val;
    }

    private function isValidDate(string $value): bool
    {
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }

    private function parseLimit(mixed $limitRaw): int
    {
        if ($limitRaw === null || $limitRaw === '') {
            return 25;
        }
        $n = (int) $limitRaw;
        if ($n < 1 || $n > 100) {
            throw ProblemException::badRequest('Parameter limit harus antara 1 dan 100.');
        }

        return $n;
    }

    private function encodeCursor(string $ts, string $id, string $personId, string $scope): string
    {
        $payload = json_encode(['ts' => $ts, 'id' => $id, 'scope' => $scope], JSON_UNESCAPED_SLASHES);
        $sig = hash_hmac('sha256', (string) $payload, $personId.':'.config('app.key'));

        return rtrim(strtr(base64_encode($payload.'.'.$sig), '+/', '-_'), '=');
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function decodeCursor(string $cursor, string $personId, string $scope): array
    {
        $raw = base64_decode(strtr($cursor, '-_', '+/'), true);
        if ($raw === false || ! str_contains($raw, '.')) {
            throw ProblemException::badRequest('Cursor tidak valid.');
        }
        $pos = strrpos($raw, '.');
        $payload = substr($raw, 0, (int) $pos);
        $sig = substr($raw, ((int) $pos) + 1);
        $expected = hash_hmac('sha256', $payload, $personId.':'.config('app.key'));
        if (! hash_equals($expected, $sig)) {
            throw ProblemException::badRequest('Cursor tidak cocok dengan sesi.');
        }
        $data = json_decode($payload, true);
        if (! is_array($data) || ($data['scope'] ?? null) !== $scope) {
            throw ProblemException::badRequest('Cursor tidak berlaku untuk cakupan ini.');
        }

        return [(string) $data['ts'], (string) $data['id']];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function canonicalJson(array $data): string
    {
        ksort($data);

        return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
