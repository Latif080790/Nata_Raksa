<?php

declare(strict_types=1);

namespace App\Modules\Field\Domain;

interface FieldWorkPort
{
    /** @return array<string, mixed>|null */
    public function find(string $woId, bool $forUpdate = false): ?array;

    public function updateClassification(
        string $woId,
        string $classification,
        string $classifiedBy,
        string $proofId,
        int $revision,
    ): void;

    public function countIncompleteForTicket(string $ticketId): int;
}
