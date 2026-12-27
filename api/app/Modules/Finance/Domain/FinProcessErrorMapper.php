<?php

declare(strict_types=1);

namespace App\Modules\Finance\Domain;

use App\Modules\Identity\Domain\ProblemException;

/**
 * Pemeta murni untuk seluruh galat yang dilempar fungsi atomik fin.process
 * pada db/baseline/02_controls.sql ke kode masalah HTTP RFC 9457.
 */
final class FinProcessErrorMapper
{
    /**
     * @var array<string, array{status: int, code: string, message: string}>
     */
    private const ERROR_MAP = [
        'bad_request' => [
            'status' => 400,
            'code' => 'BAD_REQUEST',
            'message' => 'Parameter permintaan transaksi deposit tidak valid.',
        ],
        'not_authorized' => [
            'status' => 403,
            'code' => 'NOT_AUTHORIZED',
            'message' => 'Mandat OT tidak berwenang pada rekening deposit, plafon kurang, atau terdapat konflik penerima manfaat (U16).',
        ],
        'use_read_committed' => [
            'status' => 409,
            'code' => 'INVALID_ISOLATION',
            'message' => 'Transaksi deposit wajib berjalan pada tingkat isolasi READ COMMITTED.',
        ],
        'key_reused' => [
            'status' => 409,
            'code' => 'IDEMPOTENCY_KEY_REUSED',
            'message' => 'Kunci permintaan sudah digunakan dengan muatan berbeda.',
        ],
        'wrong_wallet' => [
            'status' => 409,
            'code' => 'WRONG_WALLET',
            'message' => 'RAB ini sudah terikat pada rekening deposit lain.',
        ],
        'amount_mismatch' => [
            'status' => 409,
            'code' => 'AMOUNT_MISMATCH',
            'message' => 'Nominal tidak sesuai dengan total RAB atau cadangan sebelumnya.',
        ],
        'period_closed' => [
            'status' => 409,
            'code' => 'PERIOD_CLOSED',
            'message' => 'Periode rekening deposit telah ditutup (T19).',
        ],
        'quote_not_released' => [
            'status' => 409,
            'code' => 'QUOTE_NOT_RELEASED',
            'message' => 'RAB belum berstatus cleared dengan referensi keputusan resmi.',
        ],
        'no_obligation' => [
            'status' => 409,
            'code' => 'NO_OBLIGATION',
            'message' => 'Kewajiban deposit untuk perintah kerja ini tidak ditemukan.',
        ],
        'wo_unavailable' => [
            'status' => 409,
            'code' => 'WO_UNAVAILABLE',
            'message' => 'Perintah kerja tidak aktif, disengketakan, atau outlet tidak terhubung ke rekening deposit.',
        ],
        'insufficient_balance' => [
            'status' => 409,
            'code' => 'INSUFFICIENT_BALANCE',
            'message' => 'Saldo tersedia pada rekening deposit tidak mencukupi (T09).',
        ],
        'already_paid' => [
            'status' => 409,
            'code' => 'ALREADY_PAID',
            'message' => 'Kewajiban perintah kerja ini sudah pernah dibayar.',
        ],
        'invalid_hold' => [
            'status' => 409,
            'code' => 'INVALID_HOLD',
            'message' => 'Cadangan dana (hold) belum tersedia, sudah dilepas, atau nominal melebihi cadangan.',
        ],
        'receipt_missing' => [
            'status' => 409,
            'code' => 'RECEIPT_MISSING',
            'message' => 'Nota terverifikasi dengan nominal tepat belum tersedia untuk pelunasan.',
        ],
        'acceptance_missing' => [
            'status' => 409,
            'code' => 'ACCEPTANCE_MISSING',
            'message' => 'Bukti QC lulus terbaru yang independen atau berita acara penerimaan belum lengkap.',
        ],
    ];

    public static function fromDatabaseMessage(string $message): ?ProblemException
    {
        foreach (self::ERROR_MAP as $token => $spec) {
            if (str_contains($message, $token)) {
                if ($spec['status'] === 400) {
                    return ProblemException::badRequest($spec['message'], $spec['code']);
                }
                if ($spec['status'] === 403) {
                    return ProblemException::forbidden($spec['message'], $spec['code']);
                }

                return ProblemException::conflict($spec['code'], $spec['message']);
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public static function knownErrorTokens(): array
    {
        return array_keys(self::ERROR_MAP);
    }
}
