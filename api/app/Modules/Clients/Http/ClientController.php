<?php

declare(strict_types=1);

namespace App\Modules\Clients\Http;

use App\Modules\Clients\Application\ClientService;
use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Identity\Http\AuthenticateSessionMiddleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ClientController
{
    public function __construct(
        private readonly ClientService $clientService,
    ) {}

    public function sites(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $page = $this->clientService->listSites(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            cursor: $request->query('cursor') !== null ? (string) $request->query('cursor') : null,
            limitRaw: $request->query('limit'),
        );

        return new JsonResponse($page, 200, ['Cache-Control' => 'no-store']);
    }

    public function createSite(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'client_id',
            'branch_id',
            'name',
            'code',
            'address',
            'zone',
            'timezone',
            'locale',
            'contact',
            'access_hours',
        ]);

        $result = $this->clientService->createSite(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function verifySite(Request $request, string $siteId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['proof_id']);

        $result = $this->clientService->verifySite(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            siteIdRaw: $siteId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function contractTerms(Request $request, string $contractId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $page = $this->clientService->listContractTerms(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            contractIdRaw: $contractId,
            cursor: $request->query('cursor') !== null ? (string) $request->query('cursor') : null,
            limitRaw: $request->query('limit'),
        );

        return new JsonResponse($page, 200, ['Cache-Control' => 'no-store']);
    }

    public function createTerms(Request $request, string $contractId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'starts_on',
            'ends_on',
            'site_ids',
            'fee_idr',
            'document_id',
            'parameters',
        ]);

        $result = $this->clientService->createTerms(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            contractIdRaw: $contractId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function signTerms(Request $request, string $termsId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision',
            'decision',
            'proof_id',
        ]);

        $result = $this->clientService->signTerms(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            termsIdRaw: $termsId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function createOrder(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'site_id',
            'scope',
            'accepted_offer_id',
            'payment_method',
        ]);

        $result = $this->clientService->createOrder(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function acceptOrder(Request $request, string $orderId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision',
            'proof_id',
        ]);

        $result = $this->clientService->acceptOrder(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            orderIdRaw: $orderId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }
}
