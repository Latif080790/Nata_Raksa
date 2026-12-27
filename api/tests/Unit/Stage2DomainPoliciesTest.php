<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Costs\Domain\CostAndQuotePolicy;
use App\Modules\Field\Domain\FieldWorkPolicy;
use App\Modules\Finance\Domain\FinProcessErrorMapper;
use App\Modules\Identity\Domain\ProblemException;
use PHPUnit\Framework\TestCase;

final class Stage2DomainPoliciesTest extends TestCase
{
    public function test_t01_to_t03_fixed_point_quote_totals_without_float_drift(): void
    {
        $tariff = ['management_fee_pct' => 20];
        $res = CostAndQuotePolicy::calculateQuoteTotals([
            ['description' => 'Perbaikan pompa', 'unit' => 'paket', 'quantity' => '1', 'unit_price' => '1700000'],
        ], $tariff, null);

        $this->assertSame(1700000, $res['basis_idr']);
        $this->assertSame(340000, $res['fee_idr']);
        $this->assertSame(2040000, $res['amount_idr']);

        // Desimal presisi: 1.5000 * 100000.3334 = 150000.5001 -> round half-up = 150001
        $res2 = CostAndQuotePolicy::calculateQuoteTotals([
            ['description' => 'Pipa khusus', 'unit' => 'm', 'quantity' => '1.5000', 'unit_price' => '100000.3334'],
        ], ['management_fee_pct' => 10], null);
        $this->assertSame(150001, $res2['basis_idr']);
        $this->assertSame(15000, $res2['fee_idr']);
        $this->assertSame(165001, $res2['amount_idr']);
    }

    public function test_k02_missing_fee_pct_fails_safe(): void
    {
        $this->expectException(ProblemException::class);
        $this->expectExceptionMessage('K02');

        CostAndQuotePolicy::calculateQuoteTotals([
            ['description' => 'Tes', 'unit' => 'unit', 'quantity' => '1', 'unit_price' => '50000'],
        ], null, null);
    }

    public function test_t04_k01_duration_boundary_and_unset_policy_fail_safe(): void
    {
        $tariff = ['minor_duration_limit_minutes' => 180];

        $this->assertSame('retainer_covered', CostAndQuotePolicy::classifyWork(120, false, $tariff, null));
        $this->assertSame('billable_corrective', CostAndQuotePolicy::classifyWork(120, true, $tariff, null));
        $this->assertSame('billable_corrective', CostAndQuotePolicy::classifyWork(181, false, $tariff, null));

        // Tepat pada batas 180 tanpa keputusan eksplisit K01 wajib fail-safe 409
        try {
            CostAndQuotePolicy::classifyWork(180, false, $tariff, null);
            $this->fail('Expected K01_BOUNDARY_DECISION_REQUIRED exception.');
        } catch (ProblemException $e) {
            $this->assertSame(409, $e->httpStatus);
            $this->assertSame('K01_BOUNDARY_DECISION_REQUIRED', $e->problemCode);
        }

        // Dengan keputusan eksplisit boundary_inclusive = true
        $this->assertSame(
            'retainer_covered',
            CostAndQuotePolicy::classifyWork(180, false, $tariff, ['boundary_inclusive' => true])
        );
    }

    public function test_t05_to_t08_purchase_limit_ceiling_and_free_stock_math(): void
    {
        $this->assertSame('awaiting_authorization', CostAndQuotePolicy::evaluateDirectPurchaseState(500000, 1000000, null));
        $this->assertSame('authorized', CostAndQuotePolicy::evaluateDirectPurchaseState(500000, 1000000, ['limit_idr' => 750000]));
        $this->assertSame('awaiting_authorization', CostAndQuotePolicy::evaluateDirectPurchaseState(800000, 1000000, ['limit_idr' => 750000]));

        // BP-09 Uji 09: received 5 - used 3 - damaged 1 + returned 1 = 2; dikurangi alokasi lain 0.5 -> 1.5000
        $free = CostAndQuotePolicy::computeFreeStockScaled4([
            ['movement' => 'received', 'qty' => '5'],
            ['movement' => 'used', 'qty' => '3'],
            ['movement' => 'damaged', 'qty' => '1'],
            ['movement' => 'returned', 'qty' => '1'],
        ], ['0.5']);
        $this->assertSame('15000', $free);

        $this->expectException(ProblemException::class);
        CostAndQuotePolicy::assertClientApprovalCeiling(3000000, 3000001);
    }

    public function test_field_work_policy_revisions_and_fail_safe_i03(): void
    {
        $this->assertTrue(FieldWorkPolicy::shouldRouteVisitToSyncReview('in_progress', 4, 3));
        $this->assertTrue(FieldWorkPolicy::shouldRouteVisitToSyncReview('qc_pending', 4, 4));
        $this->assertFalse(FieldWorkPolicy::shouldRouteVisitToSyncReview('in_progress', 3, 3));

        $pass = FieldWorkPolicy::transitionAfterQc(5, 'pass');
        $this->assertSame(['next_state' => 'awaiting_acceptance', 'next_revision' => 5], $pass);

        $accept = FieldWorkPolicy::transitionAfterAcceptance(5, 'accept');
        $this->assertSame(['next_state' => 'accepted', 'next_revision' => 5], $accept);

        $correct = FieldWorkPolicy::transitionAfterQc(5, 'correct');
        $this->assertSame(['next_state' => 'correction', 'next_revision' => 6], $correct);

        $this->expectException(ProblemException::class);
        FieldWorkPolicy::assertRemoteQcAuthorized('remote', null);
    }

    public function test_fin_process_error_mapper_covers_all_tokens(): void
    {
        $tokens = FinProcessErrorMapper::knownErrorTokens();
        $this->assertGreaterThanOrEqual(14, count($tokens));

        foreach ($tokens as $token) {
            $ex = FinProcessErrorMapper::fromDatabaseMessage("SQLSTATE[P0001]: ERROR: {$token}");
            $this->assertNotNull($ex, "Missing mapping for {$token}");
            $this->assertContains($ex->httpStatus, [400, 403, 409]);
        }

        $this->assertSame(403, FinProcessErrorMapper::fromDatabaseMessage('not_authorized')?->httpStatus);
        $this->assertSame(400, FinProcessErrorMapper::fromDatabaseMessage('bad_request')?->httpStatus);
        $this->assertSame(409, FinProcessErrorMapper::fromDatabaseMessage('insufficient_balance')?->httpStatus);
    }
}
