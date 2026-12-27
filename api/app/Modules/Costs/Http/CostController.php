<?php

declare(strict_types=1);

namespace App\Modules\Costs\Http;

use App\Modules\Costs\Application\CostService;
use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Identity\Http\AuthenticateSessionMiddleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class CostController
{
    public function __construct(
        private readonly CostService $costService,
    ) {}

    public function classify(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'duration_minutes', 'uses_parts', 'reason', 'proof_id',
        ]);

        $res = $this->costService->classify(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function draftQuote(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'lines', 'currency', 'scope',
        ]);

        $res = $this->costService->draftQuote(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function getQuote(Request $request, string $quoteId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        return new JsonResponse(
            $this->costService->getQuote($session, (string) $request->header('X-Mandate-Id', ''), $quoteId),
            200,
            ['Cache-Control' => 'no-store']
        );
    }

    public function sendQuote(Request $request, string $quoteId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['base_revision', 'proof_id']);

        $res = $this->costService->sendQuote(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $quoteId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function clientDecision(Request $request, string $quoteId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'decision', 'amount_idr', 'proof_id', 'channel', 'decided_at', 'reason',
        ]);

        $res = $this->costService->clientDecision(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $quoteId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function externalProof(Request $request, string $quoteId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'sender_id', 'channel', 'amount_idr', 'decided_at', 'proof_id', 'decision',
        ]);

        $res = $this->costService->externalProof(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $quoteId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function verifyDecision(Request $request, string $quoteId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'evidence_id', 'matched', 'reason',
        ]);

        $res = $this->costService->verifyDecision(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $quoteId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function reviseQuote(Request $request, string $quoteId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'lines', 'scope', 'reason',
        ]);

        $res = $this->costService->reviseQuote(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $quoteId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function reviewRevision(Request $request, string $quoteId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'decision', 'proof_id', 'reason',
        ]);

        $res = $this->costService->reviewRevision(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $quoteId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function materials(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['sku', 'quantity', 'unit']);

        $res = $this->costService->materials(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function checkStock(Request $request, string $materialId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['base_revision']);

        $res = $this->costService->checkStock(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $materialId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function purchase(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'quote_id', 'amount_idr', 'description', 'fund_source',
        ]);

        $res = $this->costService->purchase(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function spendDecision(Request $request, string $purchaseId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'decision', 'reason', 'proof_id',
        ]);

        $res = $this->costService->spendDecision(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $purchaseId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function stockMovement(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'purchase_id', 'movement', 'sku', 'quantity', 'unit', 'occurred_at', 'proof_id',
        ]);

        $res = $this->costService->stockMovement(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }
}
