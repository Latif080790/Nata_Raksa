<?php

declare(strict_types=1);

namespace App\Modules\Finance\Http;

use App\Modules\Finance\Application\FinanceService;
use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Identity\Http\AuthenticateSessionMiddleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FinanceController
{
    public function __construct(
        private readonly FinanceService $financeService,
    ) {}

    public function walletSummary(Request $request, string $walletId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        return new JsonResponse(
            $this->financeService->walletSummary($session, (string) $request->header('X-Mandate-Id', ''), $walletId),
            200,
            ['Cache-Control' => 'no-store']
        );
    }

    public function walletEntries(Request $request, string $walletId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        return new JsonResponse(
            $this->financeService->walletEntries(
                $session,
                (string) $request->header('X-Mandate-Id', ''),
                $walletId,
                $request->query('from') !== null ? (string) $request->query('from') : null,
                $request->query('to') !== null ? (string) $request->query('to') : null,
                $request->query('cursor') !== null ? (string) $request->query('cursor') : null,
                $request->query('limit'),
            ),
            200,
            ['Cache-Control' => 'no-store']
        );
    }

    public function topup(Request $request, string $walletId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['site_id', 'amount_idr', 'bank_ref', 'proof_id']);

        $res = $this->financeService->topup(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $walletId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function confirmTopup(Request $request, string $creditId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['base_revision', 'decision', 'proof_id']);

        $res = $this->financeService->confirmTopup(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $creditId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function reserveFunds(Request $request, string $walletId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['quote_id', 'amount_idr']);

        $res = $this->financeService->reserveFunds(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $walletId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function changeFunding(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['base_revision', 'method', 'proof_id', 'decision']);

        $res = $this->financeService->changeFunding(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function verifyReceipt(Request $request, string $receiptId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['base_revision', 'proof_id', 'amount_idr']);

        $res = $this->financeService->verifyReceipt(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $receiptId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function settleFunds(Request $request, string $walletId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['quote_id', 'amount_idr']);

        $res = $this->financeService->settleFunds(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $walletId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function prepareInvoice(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'site_id', 'coverage_id', 'kind', 'period_from', 'period_to', 'due_on', 'source_ids',
        ]);

        $res = $this->financeService->prepareInvoice(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function releaseInvoice(Request $request, string $invoiceId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['decision', 'proof_id']);

        $res = $this->financeService->releaseInvoice(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $invoiceId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function getInvoice(Request $request, string $invoiceId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        return new JsonResponse(
            $this->financeService->getInvoice($session, (string) $request->header('X-Mandate-Id', ''), $invoiceId),
            200,
            ['Cache-Control' => 'no-store']
        );
    }

    public function advance(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['wo_id', 'amount_idr', 'due_on', 'purpose']);

        $res = $this->financeService->advance(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function approveAdvance(Request $request, string $advanceId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['decision', 'proof_id']);

        $res = $this->financeService->approveAdvance(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $advanceId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function receipt(Request $request, string $quoteId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['amount_idr', 'proof_id', 'exception_reason']);

        $res = $this->financeService->receipt(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $quoteId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function receiptException(Request $request, string $receiptId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'decision', 'alternative_file_id', 'reason',
        ]);

        $res = $this->financeService->receiptException(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $receiptId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function payment(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'site_id', 'kind', 'cashbook_id', 'amount_idr', 'proof_id',
            'invoice_id', 'payable_id', 'destination_id',
        ]);

        $res = $this->financeService->payment(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function paymentDecision(Request $request, string $paymentId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['base_revision', 'decision', 'proof_id']);

        $res = $this->financeService->paymentDecision(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $paymentId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function correction(Request $request, string $entryId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['reason', 'proof_id']);

        $res = $this->financeService->correction(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $entryId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function correctionDecision(Request $request, string $correctionId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['base_revision', 'decision', 'proof_id']);

        $res = $this->financeService->correctionDecision(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $correctionId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function reconcile(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'site_id', 'account_id', 'account_type', 'through_date', 'observed_idr', 'proof_id',
        ]);

        $res = $this->financeService->reconcile(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function closePeriod(Request $request, string $reconciliationId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['base_revision', 'proof_id']);

        $res = $this->financeService->closePeriod(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $reconciliationId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }
}
