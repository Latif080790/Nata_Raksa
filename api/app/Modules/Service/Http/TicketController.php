<?php

declare(strict_types=1);

namespace App\Modules\Service\Http;

use App\Modules\Identity\Domain\SessionContext;
use App\Modules\Identity\Http\AuthController;
use App\Modules\Identity\Http\AuthenticateSessionMiddleware;
use App\Modules\Service\Application\TicketService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class TicketController
{
    public function __construct(
        private readonly TicketService $ticketService,
    ) {}

    public function createTicket(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);
        $body = AuthController::decodeStrictJsonObject($request, [
            'site_id',
            'symptom',
            'impact',
            'asset_id',
            'attachment_ids',
            'observed_at',
        ]);

        $result = $this->ticketService->createTicket(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            idempotencyKey: (string) $request->header('Idempotency-Key', ''),
            input: $body,
        );

        return new JsonResponse($result['body'], $result['status'], ['Cache-Control' => 'no-store']);
    }

    public function listTickets(Request $request): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $page = $this->ticketService->listTickets(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            siteIdRaw: $request->query('site_id') !== null ? (string) $request->query('site_id') : null,
            q: $request->query('q') !== null ? (string) $request->query('q') : null,
            state: $request->query('state') !== null ? (string) $request->query('state') : null,
            cursor: $request->query('cursor') !== null ? (string) $request->query('cursor') : null,
            limitRaw: $request->query('limit'),
        );

        return new JsonResponse($page, 200, ['Cache-Control' => 'no-store']);
    }

    public function getTicket(Request $request, string $ticketId): JsonResponse
    {
        /** @var SessionContext $session */
        $session = $request->attributes->get(AuthenticateSessionMiddleware::ATTR_SESSION);

        $ticket = $this->ticketService->getTicket(
            session: $session,
            mandateId: (string) $request->header('X-Mandate-Id', ''),
            ticketIdRaw: $ticketId,
        );

        return new JsonResponse($ticket, 200, ['Cache-Control' => 'no-store']);
    }
}
