<?php

declare(strict_types=1);

namespace App\Modules\Identity\Domain;

interface IdentityGatewayPort
{
    /**
     * Menjalankan pembacaan di dalam transaksi READ COMMITTED dengan konteks RLS PostgreSQL
     * (nr.person dan nr.mandate) yang telah diverifikasi terhadap aksi, peran kandidat, dan lokasi opsional.
     *
     * @template T
     *
     * @param  list<string>  $allowedActions
     * @param  list<string>  $candidateRoles
     * @param  callable(MandateContext): T  $callback
     * @return T
     */
    public function runReadWithMandate(
        SessionContext $session,
        string $mandateId,
        array $allowedActions,
        array $candidateRoles,
        ?string $requiredSiteId,
        callable $callback,
    ): mixed;

    /**
     * Menjalankan operasi tulis idempoten di dalam transaksi READ COMMITTED dengan konteks RLS PostgreSQL.
     *
     * @param  list<string>  $allowedActions
     * @param  list<string>  $candidateRoles
     * @param  callable(MandateContext): array{status: int, body: array<string, mixed>, target_id?: string|null}  $callback
     * @param  (callable(MandateContext, array<string, mixed>, ?string): void)|null  $replayAuthorizationCheck
     * @return array{status: int, body: array<string, mixed>}
     */
    public function runIdempotentWriteWithMandate(
        SessionContext $session,
        string $mandateId,
        string $idempotencyKey,
        string $operation,
        string $canonicalPayloadJson,
        array $allowedActions,
        array $candidateRoles,
        ?string $requiredSiteId,
        callable $callback,
        ?callable $replayAuthorizationCheck = null,
    ): array;
}
