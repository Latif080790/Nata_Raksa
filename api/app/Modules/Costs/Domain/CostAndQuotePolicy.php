<?php

declare(strict_types=1);

namespace App\Modules\Costs\Domain;

use App\Modules\Identity\Domain\ProblemException;

/**
 * Kebijakan domain murni untuk klasifikasi biaya (RAB01), perhitungan RAB presisi
 * titik-tetap (RAB02/RAB05), batas otorisasi klien (RAB03/U13), serta pengawasan
 * stok bebas & belanja langsung (BEL01–BEL03).
 *
 * Tidak mengandung tarif komersial hardcoded; seluruh angka dibaca dari data kontrak/pengaturan.
 */
final class CostAndQuotePolicy
{
    private const DECIMAL_PATTERN = '/^(?:0|[1-9][0-9]{0,13})(?:\.([0-9]{1,4}))?$/';

    /**
     * Mengubah string desimal positif/nol (maks. 4 digit pecahan) menjadi string bilangan bulat
     * berskala 10^4 tanpa aritmetika floating-point.
     */
    public static function decimalToScaled4(string $raw, string $field = 'amount'): string
    {
        $trimmed = trim($raw);
        if (! preg_match(self::DECIMAL_PATTERN, $trimmed, $m)) {
            throw ProblemException::validation("Format desimal {$field} tidak valid.", [
                ['field' => $field, 'message' => 'Gunakan angka non-negatif maks. 4 desimal.'],
            ]);
        }
        $parts = explode('.', $trimmed, 2);
        $intPart = ltrim($parts[0], '0');
        if ($intPart === '') {
            $intPart = '0';
        }
        $fracPart = str_pad($parts[1] ?? '', 4, '0', STR_PAD_RIGHT);
        $combined = ltrim($intPart.$fracPart, '0');

        return $combined === '' ? '0' : $combined;
    }

    /**
     * Penjumlahan dua bilangan bulat non-negatif dalam bentuk string digit.
     */
    public static function addUint(string $a, string $b): string
    {
        $a = ltrim($a, '0') ?: '0';
        $b = ltrim($b, '0') ?: '0';
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $carry = 0;
        $res = '';
        while ($i >= 0 || $j >= 0 || $carry > 0) {
            $da = $i >= 0 ? (int) $a[$i] : 0;
            $db = $j >= 0 ? (int) $b[$j] : 0;
            $sum = $da + $db + $carry;
            $res = ($sum % 10).$res;
            $carry = intdiv($sum, 10);
            $i--;
            $j--;
        }

        return ltrim($res, '0') ?: '0';
    }

    /**
     * Pengurangan dua bilangan bulat non-negatif (a >= b wajib).
     */
    public static function subUint(string $a, string $b): string
    {
        $cmp = self::cmpUint($a, $b);
        if ($cmp < 0) {
            throw ProblemException::conflict('INSUFFICIENT_STOCK', 'Saldo stok tidak mencukupi untuk mutasi yang diminta.');
        }
        if ($cmp === 0) {
            return '0';
        }
        $a = ltrim($a, '0') ?: '0';
        $b = ltrim($b, '0') ?: '0';
        $i = strlen($a) - 1;
        $j = strlen($b) - 1;
        $borrow = 0;
        $res = '';
        while ($i >= 0) {
            $da = (int) $a[$i] - $borrow;
            $db = $j >= 0 ? (int) $b[$j] : 0;
            if ($da < $db) {
                $da += 10;
                $borrow = 1;
            } else {
                $borrow = 0;
            }
            $res = ($da - $db).$res;
            $i--;
            $j--;
        }

        return ltrim($res, '0') ?: '0';
    }

    public static function cmpUint(string $a, string $b): int
    {
        $a = ltrim($a, '0') ?: '0';
        $b = ltrim($b, '0') ?: '0';
        $la = strlen($a);
        $lb = strlen($b);
        if ($la !== $lb) {
            return $la <=> $lb;
        }

        return strcmp($a, $b);
    }

    /**
     * Perkalian dua bilangan bulat non-negatif dalam bentuk string digit.
     */
    public static function mulUint(string $a, string $b): string
    {
        $a = ltrim($a, '0') ?: '0';
        $b = ltrim($b, '0') ?: '0';
        if ($a === '0' || $b === '0') {
            return '0';
        }
        $la = strlen($a);
        $lb = strlen($b);
        $acc = array_fill(0, $la + $lb, 0);
        for ($i = $la - 1; $i >= 0; $i--) {
            $da = (int) $a[$i];
            for ($j = $lb - 1; $j >= 0; $j--) {
                $p = $da * (int) $b[$j] + $acc[$i + $j + 1];
                $acc[$i + $j + 1] = $p % 10;
                $acc[$i + $j] += intdiv($p, 10);
            }
        }
        $out = ltrim(implode('', $acc), '0');

        return $out === '' ? '0' : $out;
    }

    /**
     * Membulatkan bilangan bulat string berskala 10^scale ke rupiah bulat (half-up).
     */
    public static function roundHalfUpScaled(string $scaled, int $scale): int
    {
        $scaled = ltrim($scaled, '0') ?: '0';
        if ($scale <= 0) {
            return self::assertSafeJsInteger($scaled, 'amount_idr');
        }
        $len = strlen($scaled);
        if ($len <= $scale) {
            $padded = str_pad($scaled, $scale, '0', STR_PAD_LEFT);

            return ((int) $padded[0]) >= 5 ? 1 : 0;
        }
        $intPart = substr($scaled, 0, $len - $scale);
        $firstFrac = (int) $scaled[$len - $scale];
        if ($firstFrac >= 5) {
            $intPart = self::addUint($intPart, '1');
        }

        return self::assertSafeJsInteger($intPart, 'amount_idr');
    }

    public static function assertSafeJsInteger(string $uintStr, string $field = 'amount_idr'): int
    {
        $maxSafe = '9007199254740991';
        if (self::cmpUint($uintStr, $maxSafe) > 0) {
            throw ProblemException::validation("Nilai {$field} melampaui batas bilangan aman.", [
                ['field' => $field, 'message' => 'Nilai melebihi batas maksimum rupiah aman.'],
            ]);
        }

        return (int) $uintStr;
    }

    /**
     * Menghitung basis_idr, fee_idr, dan amount_idr dari rincian RAB serta tarif kontrak aktif.
     * Fail-safe jika management_fee_pct (K02) belum ditetapkan pada kontrak atau pengaturan.
     *
     * @param  list<array{description: string, unit: string, quantity: string, unit_price: string}>  $lines
     * @param  array<string, mixed>|null  $tariff
     * @param  array<string, mixed>|null  $k02Setting
     * @return array{basis_idr: int, fee_idr: int, amount_idr: int, fee_pct_raw: string}
     */
    public static function calculateQuoteTotals(array $lines, ?array $tariff, ?array $k02Setting): array
    {
        if ($lines === []) {
            throw ProblemException::validation('RAB wajib memiliki minimal satu baris rincian.', [
                ['field' => 'lines', 'message' => 'Minimal satu baris rincian diperlukan.'],
            ]);
        }

        $feePctRaw = null;
        if (is_array($k02Setting) && array_key_exists('management_fee_pct', $k02Setting) && $k02Setting['management_fee_pct'] !== null) {
            $feePctRaw = (string) $k02Setting['management_fee_pct'];
        } elseif (is_array($tariff) && array_key_exists('management_fee_pct', $tariff) && $tariff['management_fee_pct'] !== null) {
            $feePctRaw = (string) $tariff['management_fee_pct'];
        }

        if ($feePctRaw === null || trim($feePctRaw) === '') {
            throw ProblemException::conflict(
                'K02_FEE_BASIS_UNSET',
                'Dasar perhitungan fee pengelolaan (K02) belum ditetapkan pada versi kontrak aktif.'
            );
        }

        $basisScaled8 = '0';
        foreach ($lines as $idx => $line) {
            $qtyScaled4 = self::decimalToScaled4($line['quantity'], "lines.{$idx}.quantity");
            if ($qtyScaled4 === '0') {
                throw ProblemException::validation('Kuantitas baris RAB harus lebih dari nol.', [
                    ['field' => "lines.{$idx}.quantity", 'message' => 'Kuantitas wajib > 0.'],
                ]);
            }
            $priceScaled4 = self::decimalToScaled4($line['unit_price'], "lines.{$idx}.unit_price");
            $lineScaled8 = self::mulUint($qtyScaled4, $priceScaled4);
            $basisScaled8 = self::addUint($basisScaled8, $lineScaled8);
        }

        $basisIdr = self::roundHalfUpScaled($basisScaled8, 8);
        if ($basisIdr < 0) {
            throw ProblemException::validation('Dasar biaya RAB tidak valid.');
        }

        // Hitung fee = basis_idr * fee_pct / 100 menggunakan skala 10^4 (total skala 10^6)
        $feePctScaled4 = self::decimalToScaled4($feePctRaw, 'management_fee_pct');
        $feeProductScaled6 = self::mulUint((string) $basisIdr, $feePctScaled4);
        $feeIdr = self::roundHalfUpScaled($feeProductScaled6, 6);

        $amountStr = self::addUint((string) $basisIdr, (string) $feeIdr);
        $amountIdr = self::assertSafeJsInteger($amountStr, 'amount_idr');
        if ($amountIdr <= 0) {
            throw ProblemException::validation('Total nilai RAB wajib lebih besar dari nol rupiah.');
        }

        return [
            'basis_idr' => $basisIdr,
            'fee_idr' => $feeIdr,
            'amount_idr' => $amountIdr,
            'fee_pct_raw' => $feePctRaw,
        ];
    }

    /**
     * Klasifikasi pekerjaan (RAB01) dengan fail-safe K01 pada batas durasi tepat (= limit)
     * maupun ketika kebijakan batas durasi belum ditetapkan.
     *
     * @param  array<string, mixed>|null  $tariff
     * @param  array<string, mixed>|null  $k01Setting
     */
    public static function classifyWork(
        int $durationMinutes,
        bool $usesParts,
        ?array $tariff,
        ?array $k01Setting,
    ): string {
        $limit = null;
        if (is_array($k01Setting) && array_key_exists('minor_duration_limit_minutes', $k01Setting) && $k01Setting['minor_duration_limit_minutes'] !== null) {
            $limit = (int) $k01Setting['minor_duration_limit_minutes'];
        } elseif (is_array($tariff) && array_key_exists('minor_duration_limit_minutes', $tariff) && $tariff['minor_duration_limit_minutes'] !== null) {
            $limit = (int) $tariff['minor_duration_limit_minutes'];
        }

        if ($limit === null || $limit <= 0) {
            throw ProblemException::conflict(
                'K01_DURATION_POLICY_UNSET',
                'Batas durasi perbaikan minor (K01) belum ditetapkan pada kontrak atau pengaturan.'
            );
        }

        if ($durationMinutes === $limit) {
            $inclusive = is_array($k01Setting) && array_key_exists('boundary_inclusive', $k01Setting) && is_bool($k01Setting['boundary_inclusive'])
                ? $k01Setting['boundary_inclusive']
                : null;
            if ($inclusive === null) {
                throw ProblemException::conflict(
                    'K01_BOUNDARY_DECISION_REQUIRED',
                    "Durasi tepat pada batas ({$limit} menit) membutuhkan keputusan eksplisit K01 sebelum diklasifikasikan."
                );
            }
            if ($inclusive && ! $usesParts) {
                return 'retainer_covered';
            }

            return 'billable_corrective';
        }

        if ($durationMinutes < $limit && ! $usesParts) {
            return 'retainer_covered';
        }

        return 'billable_corrective';
    }

    /**
     * Memeriksa kewenangan plafon pengesahan klien (PK / U13).
     */
    public static function assertClientApprovalCeiling(?int $mandateCeiling, int $amountIdr): void
    {
        if ($mandateCeiling !== null && $amountIdr > $mandateCeiling) {
            throw ProblemException::forbidden(
                'Nilai RAB melampaui plafon mandat persetujuan klien (U13).',
                'CEILING_EXCEEDED'
            );
        }
    }

    /**
     * Menentukan apakah pembelian langsung (BEL02) boleh langsung disetujui atau ditahan
     * karena parameter I01 belum ditetapkan atau batas kumulatif/mandat terlampaui.
     *
     * @param  array<string, mixed>|null  $i01Setting
     */
    public static function evaluateDirectPurchaseState(
        int $cumulativeAmountIdr,
        ?int $mandateCeiling,
        ?array $i01Setting,
    ): string {
        $i01Limit = null;
        if (is_array($i01Setting) && array_key_exists('direct_purchase_limit_idr', $i01Setting) && $i01Setting['direct_purchase_limit_idr'] !== null) {
            $i01Limit = (int) $i01Setting['direct_purchase_limit_idr'];
        } elseif (is_array($i01Setting) && array_key_exists('limit_idr', $i01Setting) && $i01Setting['limit_idr'] !== null) {
            $i01Limit = (int) $i01Setting['limit_idr'];
        }

        if ($i01Limit === null || $i01Limit <= 0 || $mandateCeiling === null) {
            return 'awaiting_authorization';
        }

        if ($cumulativeAmountIdr > $i01Limit || $cumulativeAmountIdr > $mandateCeiling) {
            return 'awaiting_authorization';
        }

        return 'authorized';
    }

    /**
     * Menghitung saldo stok bebas (received + returned - used - damaged - allocated).
     *
     * @param  list<array{movement: string, qty: string}>  $movements
     * @param  list<string>  $otherAllocatedQtys
     */
    public static function computeFreeStockScaled4(array $movements, array $otherAllocatedQtys): string
    {
        $inScaled = '0';
        $outScaled = '0';
        foreach ($movements as $row) {
            $q = self::decimalToScaled4($row['qty'], 'qty');
            if ($row['movement'] === 'received' || $row['movement'] === 'returned') {
                $inScaled = self::addUint($inScaled, $q);
            } elseif ($row['movement'] === 'used' || $row['movement'] === 'damaged') {
                $outScaled = self::addUint($outScaled, $q);
            }
        }
        foreach ($otherAllocatedQtys as $alloc) {
            $outScaled = self::addUint($outScaled, self::decimalToScaled4($alloc, 'allocated_qty'));
        }

        if (self::cmpUint($inScaled, $outScaled) < 0) {
            return '0';
        }

        return self::subUint($inScaled, $outScaled);
    }
}
