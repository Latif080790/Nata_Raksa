<?php

declare(strict_types=1);

namespace App\Modules\Costs\Application;

use App\Modules\Costs\Infrastructure\PgCostRepository;
use App\Modules\Delivery\Domain\EvidenceFileVerifierPort;
use App\Modules\Identity\Application\TransactionalMandateRunner;
use App\Modules\Identity\Domain\IdentityGatewayPort;
use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Identity\Domain\SessionContext;

final class CostService
{
    public function __construct(
        private readonly IdentityGatewayPort $gateway,
        private readonly PgCostRepository $repository,
        private readonly EvidenceFileVerifierPort $evidenceVerifier,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function classify(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'classify',
            canonicalPayloadJson: $this->canonicalJson(['wo_id' => $woId] + $input),
            allowedActions: ['RAB01'],
            candidateRoles: ['TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $duration = $this->checkPositiveInt($input, 'duration_minutes', $v);
                $usesParts = $input['uses_parts'] ?? null;
                if (! is_bool($usesParts)) {
                    $v[] = ['field' => 'uses_parts', 'message' => 'Wajib boolean.'];
                }
                $reason = $this->checkString($input, 'reason', 4000, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan klasifikasi biaya belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $rec = $this->repository->classifyWorkOrder($mandate, $woId, (int) $baseRev, (int) $duration, (bool) $usesParts, (string) $reason, (string) $proofId);

                return ['status' => 200, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function draftQuote(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'draftQuote',
            canonicalPayloadJson: $this->canonicalJson(['wo_id' => $woId] + $input),
            allowedActions: ['RAB02'],
            candidateRoles: ['ES'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $currency = $input['currency'] ?? null;
                if ($currency !== 'IDR') {
                    $v[] = ['field' => 'currency', 'message' => 'Hanya mendukung IDR.'];
                }
                $scope = $this->checkString($input, 'scope', 4000, $v);
                $lines = $this->checkLines($input, $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan penyusunan RAB belum valid.', $v);
                }

                $quote = $this->repository->draftQuote($mandate, $woId, (int) $baseRev, $lines, (string) $currency, (string) $scope);

                return ['status' => 201, 'body' => $quote, 'target_id' => (string) $quote['id']];
            }
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getQuote(SessionContext $session, string $mandateId, string $quoteIdRaw): array
    {
        $quoteId = TransactionalMandateRunner::assertValidUuid($quoteIdRaw, 'quoteId');

        return $this->gateway->runReadWithMandate(
            session: $session,
            mandateId: $mandateId,
            allowedActions: ['RAB02', 'RAB03', 'RAB04', 'RAB05'],
            candidateRoles: ['OW', 'TP', 'ES', 'FK', 'PK', 'PM'],
            requiredSiteId: null,
            callback: fn (): array => $this->repository->getQuote($quoteId),
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function sendQuote(SessionContext $session, string $mandateId, string $idempotencyKey, string $quoteIdRaw, array $input): array
    {
        $quoteId = TransactionalMandateRunner::assertValidUuid($quoteIdRaw, 'quoteId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'sendQuote',
            canonicalPayloadJson: $this->canonicalJson(['quote_id' => $quoteId] + $input),
            allowedActions: ['RAB02'],
            candidateRoles: ['OW'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($quoteId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan pengiriman RAB belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $quote = $this->repository->sendQuote($mandate, $quoteId, (int) $baseRev);

                return ['status' => 200, 'body' => $quote, 'target_id' => $quoteId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function clientDecision(SessionContext $session, string $mandateId, string $idempotencyKey, string $quoteIdRaw, array $input): array
    {
        $quoteId = TransactionalMandateRunner::assertValidUuid($quoteIdRaw, 'quoteId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'clientDecision',
            canonicalPayloadJson: $this->canonicalJson(['quote_id' => $quoteId] + $input),
            allowedActions: ['RAB03'],
            candidateRoles: ['PK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($quoteId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $decision = $input['decision'] ?? null;
                if (! is_string($decision) || ! in_array($decision, ['approved', 'rejected', 'clarify'], true)) {
                    $v[] = ['field' => 'decision', 'message' => 'Harus approved, rejected, atau clarify.'];
                }
                $amountIdr = $this->checkPositiveInt($input, 'amount_idr', $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                $channel = $input['channel'] ?? null;
                if (! is_string($channel) || ! in_array($channel, ['whatsapp', 'email', 'portal'], true)) {
                    $v[] = ['field' => 'channel', 'message' => 'Harus whatsapp, email, atau portal.'];
                }
                $decidedAt = $this->checkDateTime($input, 'decided_at', $v);
                $this->checkString($input, 'reason', 4000, $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan keputusan klien belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $ap = $this->repository->recordClientDecision(
                    $mandate,
                    $quoteId,
                    (int) $baseRev,
                    (string) $decision,
                    (int) $amountIdr,
                    (string) $proofId,
                    (string) $channel,
                    (string) $decidedAt
                );

                return ['status' => 200, 'body' => $ap, 'target_id' => (string) $ap['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function externalProof(SessionContext $session, string $mandateId, string $idempotencyKey, string $quoteIdRaw, array $input): array
    {
        $quoteId = TransactionalMandateRunner::assertValidUuid($quoteIdRaw, 'quoteId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'externalProof',
            canonicalPayloadJson: $this->canonicalJson(['quote_id' => $quoteId] + $input),
            allowedActions: ['RAB04'],
            candidateRoles: ['OP', 'TP', 'PK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($quoteId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $this->checkUuid($input, 'sender_id', $v);
                $channel = $input['channel'] ?? null;
                if (! is_string($channel) || ! in_array($channel, ['whatsapp', 'email'], true)) {
                    $v[] = ['field' => 'channel', 'message' => 'Harus whatsapp atau email.'];
                }
                $amountIdr = $this->checkPositiveInt($input, 'amount_idr', $v);
                $decidedAt = $this->checkDateTime($input, 'decided_at', $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                $decision = $input['decision'] ?? null;
                if (! is_string($decision) || ! in_array($decision, ['approved', 'rejected', 'clarify'], true)) {
                    $v[] = ['field' => 'decision', 'message' => 'Harus approved, rejected, atau clarify.'];
                }
                if ($v !== []) {
                    throw ProblemException::validation('Masukan bukti persetujuan eksternal belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $rec = $this->repository->recordExternalProof(
                    $mandate,
                    $quoteId,
                    (int) $baseRev,
                    (string) $channel,
                    (int) $amountIdr,
                    (string) $decidedAt,
                    (string) $proofId,
                    (string) $decision
                );

                return ['status' => 201, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function verifyDecision(SessionContext $session, string $mandateId, string $idempotencyKey, string $quoteIdRaw, array $input): array
    {
        $quoteId = TransactionalMandateRunner::assertValidUuid($quoteIdRaw, 'quoteId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'verifyDecision',
            canonicalPayloadJson: $this->canonicalJson(['quote_id' => $quoteId] + $input),
            allowedActions: ['RAB04'],
            candidateRoles: ['FK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($quoteId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $evidenceId = $this->checkUuid($input, 'evidence_id', $v);
                $matched = $input['matched'] ?? null;
                if (! is_bool($matched)) {
                    $v[] = ['field' => 'matched', 'message' => 'Wajib boolean.'];
                }
                $this->checkString($input, 'reason', 4000, $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan verifikasi keputusan RAB belum valid.', $v);
                }

                $quote = $this->repository->verifyDecision($mandate, $quoteId, (int) $baseRev, (string) $evidenceId, (bool) $matched);

                return ['status' => 200, 'body' => $quote, 'target_id' => $quoteId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reviseQuote(SessionContext $session, string $mandateId, string $idempotencyKey, string $quoteIdRaw, array $input): array
    {
        $quoteId = TransactionalMandateRunner::assertValidUuid($quoteIdRaw, 'quoteId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'reviseQuote',
            canonicalPayloadJson: $this->canonicalJson(['quote_id' => $quoteId] + $input),
            allowedActions: ['RAB05'],
            candidateRoles: ['ES'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($quoteId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $scope = $this->checkString($input, 'scope', 4000, $v);
                $this->checkString($input, 'reason', 4000, $v);
                $lines = $this->checkLines($input, $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan revisi RAB belum valid.', $v);
                }

                $quote = $this->repository->reviseQuote($mandate, $quoteId, (int) $baseRev, $lines, (string) $scope);

                return ['status' => 201, 'body' => $quote, 'target_id' => (string) $quote['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function reviewRevision(SessionContext $session, string $mandateId, string $idempotencyKey, string $quoteIdRaw, array $input): array
    {
        $quoteId = TransactionalMandateRunner::assertValidUuid($quoteIdRaw, 'quoteId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'reviewRevision',
            canonicalPayloadJson: $this->canonicalJson(['quote_id' => $quoteId] + $input),
            allowedActions: ['RAB05'],
            candidateRoles: ['OW', 'PK'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($quoteId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $decision = $input['decision'] ?? null;
                if (! is_string($decision) || ! in_array($decision, ['approve', 'reject'], true)) {
                    $v[] = ['field' => 'decision', 'message' => 'Harus approve atau reject.'];
                }
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                $this->checkString($input, 'reason', 4000, $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan tinjauan revisi RAB belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $quote = $this->repository->reviewRevision($mandate, $quoteId, (int) $baseRev, (string) $decision);

                return ['status' => 200, 'body' => $quote, 'target_id' => $quoteId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function materials(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'materials',
            canonicalPayloadJson: $this->canonicalJson(['wo_id' => $woId] + $input),
            allowedActions: ['BEL01'],
            candidateRoles: ['SP', 'TK', 'FL', 'TP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input): array {
                $v = [];
                $sku = $this->checkString($input, 'sku', 255, $v);
                $qty = $this->checkDecimal($input, 'quantity', true, $v);
                $unit = $this->checkString($input, 'unit', 255, $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan permintaan material belum valid.', $v);
                }

                $rec = $this->repository->requestMaterials($mandate, $woId, (string) $sku, (string) $qty, (string) $unit);

                return ['status' => 201, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function checkStock(SessionContext $session, string $mandateId, string $idempotencyKey, string $materialIdRaw, array $input): array
    {
        $materialId = TransactionalMandateRunner::assertValidUuid($materialIdRaw, 'materialId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'checkStock',
            canonicalPayloadJson: $this->canonicalJson(['material_id' => $materialId] + $input),
            allowedActions: ['BEL01'],
            candidateRoles: ['GD'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($materialId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan pengecekan stok belum valid.', $v);
                }

                $rec = $this->repository->checkStock($mandate, $materialId, (int) $baseRev);

                return ['status' => 200, 'body' => $rec, 'target_id' => $materialId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function purchase(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'purchase',
            canonicalPayloadJson: $this->canonicalJson(['wo_id' => $woId] + $input),
            allowedActions: ['BEL02'],
            candidateRoles: ['TK', 'PB'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input): array {
                $v = [];
                $quoteId = $this->checkUuid($input, 'quote_id', $v);
                $amountIdr = $this->checkPositiveInt($input, 'amount_idr', $v);
                $description = $this->checkString($input, 'description', 4000, $v);
                $fundSource = $this->checkString($input, 'fund_source', 255, $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan pembelian belum valid.', $v);
                }

                $rec = $this->repository->createPurchase($mandate, $woId, (string) $quoteId, (int) $amountIdr, (string) $description, (string) $fundSource);

                return ['status' => 201, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function spendDecision(SessionContext $session, string $mandateId, string $idempotencyKey, string $purchaseIdRaw, array $input): array
    {
        $purchaseId = TransactionalMandateRunner::assertValidUuid($purchaseIdRaw, 'purchaseId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'spendDecision',
            canonicalPayloadJson: $this->canonicalJson(['purchase_id' => $purchaseId] + $input),
            allowedActions: ['BEL02'],
            candidateRoles: ['OT', 'OW'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($purchaseId, $input): array {
                $v = [];
                $baseRev = $this->checkRevision($input, $v);
                $decision = $input['decision'] ?? null;
                if (! is_string($decision) || ! in_array($decision, ['approve', 'reject'], true)) {
                    $v[] = ['field' => 'decision', 'message' => 'Harus approve atau reject.'];
                }
                $reason = $this->checkString($input, 'reason', 4000, $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan otorisasi pembelian belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $rec = $this->repository->decidePurchase($mandate, $purchaseId, (int) $baseRev, (string) $decision, (string) $reason, (string) $proofId);

                return ['status' => 200, 'body' => $rec, 'target_id' => $purchaseId];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{status: int, body: array<string, mixed>}
     */
    public function stockMovement(SessionContext $session, string $mandateId, string $idempotencyKey, string $woIdRaw, array $input): array
    {
        $woId = TransactionalMandateRunner::assertValidUuid($woIdRaw, 'woId');

        return $this->gateway->runIdempotentWriteWithMandate(
            session: $session,
            mandateId: $mandateId,
            idempotencyKey: $idempotencyKey,
            operation: 'stockMovement',
            canonicalPayloadJson: $this->canonicalJson(['wo_id' => $woId] + $input),
            allowedActions: ['BEL03'],
            candidateRoles: ['GD', 'TK', 'SP'],
            requiredSiteId: null,
            callback: function (MandateContext $mandate) use ($woId, $input): array {
                $v = [];
                $purchaseId = array_key_exists('purchase_id', $input) ? $this->checkUuid($input, 'purchase_id', $v) : null;
                $movement = $input['movement'] ?? null;
                if (! is_string($movement) || ! in_array($movement, ['received', 'used', 'damaged', 'returned'], true)) {
                    $v[] = ['field' => 'movement', 'message' => 'Harus received, used, damaged, atau returned.'];
                }
                $sku = $this->checkString($input, 'sku', 255, $v);
                $qty = $this->checkDecimal($input, 'quantity', true, $v);
                $unit = $this->checkString($input, 'unit', 255, $v);
                $occurredAt = $this->checkDateTime($input, 'occurred_at', $v);
                $proofId = $this->checkUuid($input, 'proof_id', $v);
                if ($v !== []) {
                    throw ProblemException::validation('Masukan mutasi stok belum valid.', $v);
                }

                $this->evidenceVerifier->assertVerifiedEvidenceFile($mandate, (string) $proofId, $mandate->siteId);
                $rec = $this->repository->recordStockMovement(
                    $mandate,
                    $woId,
                    $purchaseId,
                    (string) $movement,
                    (string) $sku,
                    (string) $qty,
                    (string) $unit,
                    (string) $occurredAt,
                    (string) $proofId
                );

                return ['status' => 201, 'body' => $rec, 'target_id' => $rec['id']];
            }
        );
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     * @return list<array{description: string, unit: string, quantity: string, unit_price: string}>
     */
    private function checkLines(array $input, array &$violations): array
    {
        $rawLines = $input['lines'] ?? null;
        if (! is_array($rawLines) || ! array_is_list($rawLines) || $rawLines === [] || count($rawLines) > 100) {
            $violations[] = ['field' => 'lines', 'message' => 'Wajib array 1..100 baris rincian RAB.'];

            return [];
        }
        $lines = [];
        foreach ($rawLines as $idx => $line) {
            if (! is_array($line) || array_is_list($line)) {
                $violations[] = ['field' => "lines.{$idx}", 'message' => 'Wajib objek rincian.'];

                continue;
            }
            $extra = array_diff(array_keys($line), ['description', 'unit', 'quantity', 'unit_price']);
            if ($extra !== []) {
                $violations[] = ['field' => "lines.{$idx}", 'message' => 'Bidang baris RAB tidak diizinkan.'];
            }
            $desc = $this->checkString($line, 'description', 255, $violations, "lines.{$idx}.description");
            $unit = $this->checkString($line, 'unit', 255, $violations, "lines.{$idx}.unit");
            $qty = $this->checkDecimal($line, 'quantity', true, $violations, "lines.{$idx}.quantity");
            $price = $this->checkDecimal($line, 'unit_price', false, $violations, "lines.{$idx}.unit_price");
            if ($desc !== null && $unit !== null && $qty !== null && $price !== null) {
                $lines[] = [
                    'description' => $desc,
                    'unit' => $unit,
                    'quantity' => $qty,
                    'unit_price' => $price,
                ];
            }
        }

        return $lines;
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
     */
    private function checkString(array $input, string $field, int $maxLen, array &$violations, ?string $label = null): ?string
    {
        $val = $input[$field] ?? null;
        if (! is_string($val) || trim($val) === '' || mb_strlen($val) > $maxLen) {
            $violations[] = ['field' => $label ?? $field, 'message' => "Wajib teks tidak kosong maks. {$maxLen} karakter."];

            return null;
        }

        return trim($val);
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     */
    private function checkDecimal(array $input, string $field, bool $strictlyPositive, array &$violations, ?string $label = null): ?string
    {
        $val = $input[$field] ?? null;
        if (! is_string($val) || ! preg_match('/^(?:0|[1-9][0-9]{0,13})(?:\.[0-9]{1,4})?$/', $val)) {
            $violations[] = ['field' => $label ?? $field, 'message' => 'Wajib string desimal valid maks. 4 desimal.'];

            return null;
        }
        if ($strictlyPositive && preg_match('/^0(?:\.0+)?$/', $val)) {
            $violations[] = ['field' => $label ?? $field, 'message' => 'Wajib lebih besar dari 0.'];

            return null;
        }

        return $val;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array{field: string, message: string}>  $violations
     */
    private function checkDateTime(array $input, string $field, array &$violations): ?string
    {
        $val = $input[$field] ?? null;
        if (! is_string($val) || strtotime($val) === false) {
            $violations[] = ['field' => $field, 'message' => 'Wajib format date-time RFC 3339.'];

            return null;
        }

        return $val;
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
