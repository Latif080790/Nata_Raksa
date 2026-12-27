<?php

declare(strict_types=1);

namespace App\Modules\Service\Domain;

use InvalidArgumentException;

/**
 * Kalkulator Domain Murni Jam SLA & Gabungan Jeda Tumpang-Tindih (SLA01–SLA03 / T17).
 * Bebas dari ketergantungan HTTP dan ORM.
 */
final class SlaClockCalculator
{
    /**
     * Menghitung durasi bersih SLA dengan menggabungkan (union) seluruh selang jeda yang disetujui
     * sehingga irisan dua jeda yang tumpang-tindih hanya dikurangkan satu kali (T17).
     *
     * Contoh T17: Jendela 08:00–16:00 (28.800 dtk / 8 jam) dengan jeda 10:00–12:00 & 11:30–13:00
     * menghasilkan union jeda 10:00–13:00 (10.800 dtk / 3 jam) -> durasi bersih 18.000 dtk (5 jam).
     *
     * @param  list<array{start: int, end: int}>  $approvedPausesUnix
     * @return array{gross_seconds: int, paused_seconds: int, net_seconds: int, status: string}
     */
    public static function evaluateWindow(
        int $windowStartUnix,
        int $windowEndUnix,
        array $approvedPausesUnix,
        ?int $targetLimitSeconds = null,
        bool $k03Approved = false,
        bool $k04PauseDeductionAllowed = true,
    ): array {
        if ($windowEndUnix < $windowStartUnix) {
            throw new InvalidArgumentException('Waktu akhir SLA tidak boleh mendahului waktu awal.');
        }

        $gross = $windowEndUnix - $windowStartUnix;
        $clipped = [];

        foreach ($approvedPausesUnix as $interval) {
            $s = max($windowStartUnix, $interval['start']);
            $e = min($windowEndUnix, $interval['end']);
            if ($e > $s) {
                $clipped[] = ['start' => $s, 'end' => $e];
            }
        }

        usort(
            $clipped,
            static fn (array $a, array $b): int => $a['start'] <=> $b['start'] ?: $a['end'] <=> $b['end']
        );

        $merged = [];
        foreach ($clipped as $curr) {
            if ($merged === []) {
                $merged[] = $curr;

                continue;
            }

            $lastIdx = count($merged) - 1;
            if ($curr['start'] <= $merged[$lastIdx]['end']) {
                $merged[$lastIdx]['end'] = max($merged[$lastIdx]['end'], $curr['end']);
            } else {
                $merged[] = $curr;
            }
        }

        $pausedUnion = 0;
        foreach ($merged as $m) {
            $pausedUnion += ($m['end'] - $m['start']);
        }

        $effectivePaused = $k04PauseDeductionAllowed ? $pausedUnion : 0;
        $net = max(0, $gross - $effectivePaused);

        // Fail-safe K03: tanpa batas SLA yang disahkan OW + PK, status wajib 'unassessable'
        if (! $k03Approved || $targetLimitSeconds === null || $targetLimitSeconds <= 0) {
            $status = 'unassessable';
        } else {
            $status = $net <= $targetLimitSeconds ? 'met' : 'breached';
        }

        return [
            'gross_seconds' => $gross,
            'paused_seconds' => $pausedUnion,
            'net_seconds' => $net,
            'status' => $status,
        ];
    }
}
