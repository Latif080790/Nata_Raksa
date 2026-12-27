<?php

declare(strict_types=1);

namespace App\Modules\Service\Http;

use App\Modules\Service\Application\ServiceOperationsService;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class WhatsAppWebhookController
{
    public function __construct(
        private readonly ServiceOperationsService $serviceOperations,
    ) {}

    public function waVerify(Request $request): Response
    {
        $qs = (string) ($request->getQueryString() ?? $request->server('QUERY_STRING', ''));
        $rawQuery = $this->parseRawDotPreservingQuery($qs);

        $mode = $rawQuery['hub.mode'] ?? ($request->query('hub_mode') !== null ? (string) $request->query('hub_mode') : null);
        $challenge = $rawQuery['hub.challenge'] ?? ($request->query('hub_challenge') !== null ? (string) $request->query('hub_challenge') : null);
        $verifyToken = $rawQuery['hub.verify_token'] ?? ($request->query('hub_verify_token') !== null ? (string) $request->query('hub_verify_token') : null);

        $echo = $this->serviceOperations->verifyWhatsAppChallenge($mode, $challenge, $verifyToken);

        return new Response($echo, 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function waReceive(Request $request): Response
    {
        $this->serviceOperations->receiveWhatsAppWebhook(
            rawBody: $request->getContent(),
            signatureHeader: $request->header('X-Hub-Signature-256'),
        );

        return new Response('OK', 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function parseRawDotPreservingQuery(string $queryString): array
    {
        if ($queryString === '') {
            return [];
        }
        $out = [];
        foreach (explode('&', $queryString) as $pair) {
            if ($pair === '') {
                continue;
            }
            $parts = explode('=', $pair, 2);
            $key = rawurldecode(str_replace('+', ' ', $parts[0]));
            $val = isset($parts[1]) ? rawurldecode(str_replace('+', ' ', $parts[1])) : '';
            $out[$key] = $val;
        }

        return $out;
    }
}
