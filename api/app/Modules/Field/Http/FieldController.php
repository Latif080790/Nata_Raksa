<?php

declare(strict_types=1);

namespace App\Modules\Field\Http;

use App\Modules\Field\Application\FieldService;
use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Identity\Http\AuthenticateSessionMiddleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class FieldController
{
    public function __construct(
        private readonly FieldService $fieldService,
    ) {}

    public function workQueue(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $page = $this->fieldService->workQueue(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            siteIdRaw: $request->query('site_id') !== null ? (string) $request->query('site_id') : null,
            state: $request->query('state') !== null ? (string) $request->query('state') : null,
            cursor: $request->query('cursor') !== null ? (string) $request->query('cursor') : null,
            limitRaw: $request->query('limit'),
        );

        return new JsonResponse($page, 200, ['Cache-Control' => 'no-store']);
    }

    public function createWork(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'site_id', 'source', 'scope', 'criteria', 'coverage_id', 'access_at',
        ]);

        $res = $this->fieldService->createWork(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function getWork(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        return new JsonResponse(
            $this->fieldService->getWork($session, (string) $request->header('X-Mandate-Id', ''), $woId),
            200,
            ['Cache-Control' => 'no-store']
        );
    }

    public function issueWork(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['base_revision']);

        $res = $this->fieldService->issueWork(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function assign(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'person_id', 'slot', 'leader', 'fee_idr', 'expires_at',
        ]);

        $res = $this->fieldService->assign(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function myOffers(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $page = $this->fieldService->myOffers(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            $request->query('cursor') !== null ? (string) $request->query('cursor') : null,
            $request->query('limit')
        );

        return new JsonResponse($page, 200, ['Cache-Control' => 'no-store']);
    }

    public function answerOffer(Request $request, string $offerId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['base_revision', 'decision', 'reason']);

        $res = $this->fieldService->answerOffer(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $offerId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function syncPull(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        return new JsonResponse(
            $this->fieldService->syncPull($session, (string) $request->header('X-Mandate-Id', '')),
            200,
            ['Cache-Control' => 'no-store']
        );
    }

    public function saveVisit(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'assignment_id', 'device_op', 'arrived_at', 'departed_at',
            'worklog', 'checks', 'proof_ids', 'position',
        ]);

        $res = $this->fieldService->saveVisit(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function resumeVisit(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['base_revision', 'reason', 'next_at', 'proof_id']);

        $res = $this->fieldService->resumeVisit(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function submitQc(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'visit_ids', 'before_ids', 'after_ids', 'test_result',
        ]);

        $res = $this->fieldService->submitQc(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function decideQc(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'decision', 'reason', 'proof_id', 'mode',
        ]);

        $res = $this->fieldService->decideQc(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }

    public function latestQc(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        return new JsonResponse(
            $this->fieldService->latestQc($session, (string) $request->header('X-Mandate-Id', ''), $woId),
            200,
            ['Cache-Control' => 'no-store']
        );
    }

    public function receiveWork(Request $request, string $woId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision', 'qc_id', 'decision', 'proof_id', 'reason',
        ]);

        $res = $this->fieldService->receiveWork(
            $session,
            (string) $request->header('X-Mandate-Id', ''),
            (string) $request->header('Idempotency-Key', ''),
            $woId,
            $body
        );

        return new JsonResponse($res['body'], $res['status'], ['Cache-Control' => 'no-store']);
    }
}
