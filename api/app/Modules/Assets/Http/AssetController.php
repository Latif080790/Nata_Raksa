<?php

declare(strict_types=1);

namespace App\Modules\Assets\Http;

use App\Modules\Assets\Application\AssetService;
use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Identity\Http\AuthenticateSessionMiddleware;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class AssetController
{
    public function __construct(
        private readonly AssetService $assetService,
    ) {}

    public function survey(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'site_id',
            'coverage_id',
            'surveyed_at',
        ]);

        $result = $this->assetService->survey(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function addFinding(Request $request, string $surveyId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'asset_id',
            'discipline',
            'point',
            'severity',
            'reading',
            'unit',
            'photo_id',
            'remarks',
        ]);

        $result = $this->assetService->addFinding(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            surveyIdRaw: $surveyId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function releaseSurvey(Request $request, string $surveyId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision',
            'file_id',
        ]);

        $result = $this->assetService->releaseSurvey(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            surveyIdRaw: $surveyId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function retest(Request $request, string $findingId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'proof_id',
            'result',
        ]);

        $result = $this->assetService->retest(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            findingIdRaw: $findingId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function inspectRetest(Request $request, string $retestId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'passed',
            'reason',
        ]);

        $result = $this->assetService->inspectRetest(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            retestIdRaw: $retestId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function handover(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'coverage_id',
            'survey_id',
            'file_id',
            'effective_date',
        ]);

        $result = $this->assetService->handover(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function signHandover(Request $request, string $handoverId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision',
            'proof_id',
        ]);

        $result = $this->assetService->signHandover(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            handoverIdRaw: $handoverId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function startCoverage(Request $request, string $coverageId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'handover_id',
            'setting_id',
        ]);

        $result = $this->assetService->startCoverage(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            coverageIdRaw: $coverageId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function assetList(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $page = $this->assetService->assetList(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            siteIdRaw: $request->query('site_id') !== null ? (string) $request->query('site_id') : null,
            cursor: $request->query('cursor') !== null ? (string) $request->query('cursor') : null,
            limitRaw: $request->query('limit'),
        );

        return new JsonResponse($page, 200, ['Cache-Control' => 'no-store']);
    }

    public function createAsset(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'site_id',
            'code',
            'kind',
            'area',
            'serial_number',
            'photo_id',
            'replaces_id',
        ]);

        $result = $this->assetService->createAsset(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function scanAsset(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $asset = $this->assetService->scanAsset(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            siteIdRaw: $request->query('site_id') !== null ? (string) $request->query('site_id') : null,
            codeRaw: $request->query('code') !== null ? (string) $request->query('code') : null,
        );

        return new JsonResponse($asset, 200, ['Cache-Control' => 'no-store']);
    }

    public function schedule(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'asset_id',
            'coverage_id',
            'planned_at',
            'frequency',
        ]);

        $result = $this->assetService->schedule(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function confirmSchedule(Request $request, string $scheduleId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, ['base_revision']);

        $result = $this->assetService->confirmSchedule(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            scheduleIdRaw: $scheduleId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function maintenance(Request $request, string $scheduleId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'checks',
            'proof_ids',
        ]);

        $result = $this->assetService->maintenance(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            scheduleIdRaw: $scheduleId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function reviewMaintenance(Request $request, string $scheduleId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'base_revision',
            'decision',
            'proof_id',
        ]);

        $result = $this->assetService->reviewMaintenance(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            scheduleIdRaw: $scheduleId,
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }
}
