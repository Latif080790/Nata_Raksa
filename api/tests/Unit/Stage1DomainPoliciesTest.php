<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Modules\Assets\Domain\CoverageActivationPolicy;
use App\Modules\Identity\Domain\ProblemException;
use App\Modules\Service\Domain\SlaClockCalculator;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

final class Stage1DomainPoliciesTest extends TestCase
{
    public function test_t17_overlapping_sla_pauses_subtract_union_once_and_honor_k03_k04_failsafes(): void
    {
        $winStart = CarbonImmutable::parse('2026-07-10T08:00:00Z')->getTimestamp();
        $winEnd = CarbonImmutable::parse('2026-07-10T16:00:00Z')->getTimestamp();

        $pauses = [
            [
                'start' => CarbonImmutable::parse('2026-07-10T10:00:00Z')->getTimestamp(),
                'end' => CarbonImmutable::parse('2026-07-10T12:00:00Z')->getTimestamp(),
            ],
            [
                'start' => CarbonImmutable::parse('2026-07-10T11:30:00Z')->getTimestamp(),
                'end' => CarbonImmutable::parse('2026-07-10T13:00:00Z')->getTimestamp(),
            ],
        ];

        // Fail-safe K03 (belum disahkan OW+PK) -> status wajib 'unassessable', durasi bersih 5 jam (18.000 dtk)
        $unassessable = SlaClockCalculator::evaluateWindow($winStart, $winEnd, $pauses, null, false, true);
        $this->assertSame(28800, $unassessable['gross_seconds']);
        $this->assertSame(10800, $unassessable['paused_seconds']);
        $this->assertSame(18000, $unassessable['net_seconds']);
        $this->assertSame('unassessable', $unassessable['status']);

        // K03 aktif dengan batas 6 jam (21.600 dtk) -> 5 jam <= 6 jam -> 'met'
        $met = SlaClockCalculator::evaluateWindow($winStart, $winEnd, $pauses, 21600, true, true);
        $this->assertSame(18000, $met['net_seconds']);
        $this->assertSame('met', $met['status']);

        // Fail-safe K04 (pengurangan jeda belum diizinkan) -> tidak mengurangi waktu secara otomatis (tetap 8 jam)
        $noDeduction = SlaClockCalculator::evaluateWindow($winStart, $winEnd, $pauses, 21600, true, false);
        $this->assertSame(10800, $noDeduction['paused_seconds']);
        $this->assertSame(28800, $noDeduction['net_seconds']);
        $this->assertSame('breached', $noDeduction['status']);
    }

    public function test_t16_e01_k05_activation_modes_and_r19_defect_detection(): void
    {
        // Fail-safe K05 null -> wajib ditahan
        try {
            CoverageActivationPolicy::assertCohortCanActivate(null, 8, 5, true, 0);
            $this->fail('Expected K05_ACTIVATION_RULE_UNSET');
        } catch (ProblemException $e) {
            $this->assertSame('K05_ACTIVATION_RULE_UNSET', $e->problemCode);
        }

        // E01: 5 dari 8 outlet siap -> mode serentak menolak aktivasi (0 aktif)
        try {
            CoverageActivationPolicy::assertCohortCanActivate('simultaneous', 8, 5, true, 0);
            $this->fail('Expected SIMULTANEOUS_COHORT_NOT_READY');
        } catch (ProblemException $e) {
            $this->assertSame('SIMULTANEOUS_COHORT_NOT_READY', $e->problemCode);
        }

        // E01: 5 dari 8 outlet siap -> mode bertahap mengizinkan outlet yang siap
        $mode = CoverageActivationPolicy::assertCohortCanActivate('gradual', 8, 5, true, 0);
        $this->assertSame('gradual', $mode);

        // Temuan merah belum selesai -> wajib menolak walau mode bertahap
        try {
            CoverageActivationPolicy::assertCohortCanActivate('gradual', 8, 5, true, 1);
            $this->fail('Expected RED_FINDINGS_UNRESOLVED');
        } catch (ProblemException $e) {
            $this->assertSame('RED_FINDINGS_UNRESOLVED', $e->problemCode);
        }

        // R19: Ekstraksi kerusakan baru pada daftar periksa pemeliharaan berkala
        $defects = CoverageActivationPolicy::extractDefectSummaries([
            ['item' => 'Cuci filter evaporator', 'result' => 'ok'],
            ['item' => 'Pipa drainase kondensasi', 'result' => 'rusak', 'note' => 'Retak pada sambungan siku'],
        ]);
        $this->assertCount(1, $defects);
        $this->assertStringContainsString('Pipa drainase kondensasi', $defects[0]);
    }
}
