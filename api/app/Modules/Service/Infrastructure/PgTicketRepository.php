<?php

declare(strict_types=1);

namespace App\Modules\Service\Infrastructure;

use App\Modules\Identity\Domain\MandateContext;
use App\Modules\Identity\Domain\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PgTicketRepository
{
    /**
     * @param  list<string>  $attachmentIds
     * @return array<string, mixed>
     */
    public function createTicketAtomically(
        MandateContext $mandate,
        string $requestId,
        string $symptom,
        string $impact,
        ?string $assetId,
        array $attachmentIds,
        ?string $observedAt,
    ): array {
        $ticketId = (string) Str::uuid();
        $reportId = (string) Str::uuid();
        $now = CarbonImmutable::now('UTC');
        $firstReportAt = $observedAt !== null ? CarbonImmutable::parse($observedAt)->utc() : $now;
        $number = 'NR-TKT-'.$now->format('Y').'-'.strtoupper(substr(str_replace('-', '', $ticketId), 0, 8));
        $primaryProofId = $attachmentIds[0] ?? null;

        try {
            DB::insert(
                "INSERT INTO svc.ticket (
                    id, client_id, site_id, number, asset_id, first_report_at, symptom, impact, state, revision
                ) VALUES (?::uuid, ?::uuid, ?::uuid, ?, ?::uuid, ?, ?, ?, 'reported', 1)",
                [
                    $ticketId,
                    $mandate->clientId,
                    $mandate->siteId,
                    $number,
                    $assetId,
                    $firstReportAt->toIso8601String(),
                    $symptom,
                    $impact,
                ]
            );

            DB::insert(
                "INSERT INTO svc.report (
                    id, client_id, site_id, ticket_id, channel, source_key, reported_at, reporter, proof_id, body
                ) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, 'pwa', ?, ?, ?::uuid, ?::uuid, ?)",
                [
                    $reportId,
                    $mandate->clientId,
                    $mandate->siteId,
                    $ticketId,
                    $requestId,
                    $firstReportAt->toIso8601String(),
                    $mandate->personId,
                    $primaryProofId,
                    $symptom."\nDampak: ".$impact,
                ]
            );

            foreach ($attachmentIds as $fileId) {
                DB::insert(
                    'INSERT INTO svc.ticket_attachment (
                        client_id, site_id, ticket_id, report_id, file_id
                    ) VALUES (?::uuid, ?::uuid, ?::uuid, ?::uuid, ?::uuid)',
                    [
                        $mandate->clientId,
                        $mandate->siteId,
                        $ticketId,
                        $reportId,
                        $fileId,
                    ]
                );
            }

            DB::insert(
                "INSERT INTO svc.timeline (
                    client_id, site_id, ticket_id, event, occurred_at, actor, reason
                ) VALUES (?::uuid, ?::uuid, ?::uuid, 'reported', ?, ?::uuid, 'Laporan awal melalui PWA')",
                [
                    $mandate->clientId,
                    $mandate->siteId,
                    $ticketId,
                    $now->toIso8601String(),
                    $mandate->mandateId,
                ]
            );

            DB::insert(
                "INSERT INTO iam.audit (
                    client_id, site_id, actor, person_id, role_code, action, object_type, object_id,
                    revision, old_value, new_value, reason, request_id
                ) VALUES (
                    ?::uuid, ?::uuid, ?::uuid, ?::uuid, ?, 'TIK01', 'ticket', ?::uuid,
                    1, NULL, ?::jsonb, 'create_ticket', ?::uuid
                )",
                [
                    $mandate->clientId,
                    $mandate->siteId,
                    $mandate->mandateId,
                    $mandate->personId,
                    $mandate->roleCode,
                    $ticketId,
                    json_encode([
                        'number' => $number,
                        'state' => 'reported',
                        'attachments_count' => count($attachmentIds),
                    ], JSON_THROW_ON_ERROR),
                    $requestId,
                ]
            );

            DB::insert(
                "INSERT INTO bridge.outbox (
                    client_id, site_id, event_key, kind, payload
                ) VALUES (?::uuid, ?::uuid, ?, 'ticket.reported', ?::jsonb)",
                [
                    $mandate->clientId,
                    $mandate->siteId,
                    'ticket.reported/'.$ticketId,
                    json_encode([
                        'ticket_id' => $ticketId,
                        'number' => $number,
                        'site_id' => $mandate->siteId,
                    ], JSON_THROW_ON_ERROR),
                ]
            );
        } catch (QueryException $e) {
            if ($e->getCode() === '23505' && str_contains($e->getMessage(), 'ticket_attachment')) {
                throw ProblemException::conflict('ATTACHMENT_ALREADY_USED', 'Lampiran foto telah ditautkan ke tiket lain.');
            }
            if ($e->getCode() === '23503') {
                throw ProblemException::forbidden('Aset atau lampiran tidak berada pada lokasi tiket yang diizinkan.');
            }
            throw $e;
        }

        return [
            'id' => $ticketId,
            'number' => $number,
            'site_id' => $mandate->siteId,
            'state' => 'reported',
            'revision' => 1,
            'first_report_at' => $firstReportAt->toIso8601String(),
            'symptom' => $symptom,
            'impact' => $impact,
        ];
    }

    /**
     * @return array{rows: list<array<string, mixed>>, has_more: bool}
     */
    public function queryTickets(
        string $siteId,
        ?string $q,
        ?string $state,
        ?string $afterTimestamp,
        ?string $afterId,
        int $limit,
    ): array {
        $sql = 'SELECT id, number, site_id, state, revision, first_report_at, priority, symptom, impact
                FROM svc.ticket
                WHERE site_id = ?::uuid';
        $bindings = [$siteId];

        if ($state !== null && $state !== '') {
            $sql .= ' AND state = ?';
            $bindings[] = $state;
        }

        if ($q !== null && $q !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
            $pattern = '%'.$escaped.'%';
            $sql .= " AND (number ILIKE ? ESCAPE '\\' OR symptom ILIKE ? ESCAPE '\\' OR COALESCE(impact, '') ILIKE ? ESCAPE '\\')";
            $bindings[] = $pattern;
            $bindings[] = $pattern;
            $bindings[] = $pattern;
        }

        if ($afterTimestamp !== null && $afterId !== null) {
            $sql .= ' AND (first_report_at < ?::timestamptz OR (first_report_at = ?::timestamptz AND id < ?::uuid))';
            $bindings[] = $afterTimestamp;
            $bindings[] = $afterTimestamp;
            $bindings[] = $afterId;
        }

        $sql .= ' ORDER BY first_report_at DESC, id DESC LIMIT ?';
        $bindings[] = $limit + 1;

        $raw = DB::select($sql, $bindings);
        $hasMore = count($raw) > $limit;
        if ($hasMore) {
            array_pop($raw);
        }

        $rows = array_map([$this, 'formatTicketRow'], $raw);

        return [
            'rows' => $rows,
            'has_more' => $hasMore,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findTicketById(string $ticketId): ?array
    {
        $row = DB::selectOne(
            'SELECT id, number, site_id, state, revision, first_report_at, priority, symptom, impact
             FROM svc.ticket
             WHERE id = ?::uuid',
            [$ticketId]
        );

        return $row !== null ? $this->formatTicketRow($row) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatTicketRow(object $row): array
    {
        $ticket = [
            'id' => (string) $row->id,
            'number' => (string) $row->number,
            'site_id' => (string) $row->site_id,
            'state' => (string) $row->state,
            'revision' => (int) $row->revision,
            'first_report_at' => CarbonImmutable::parse((string) $row->first_report_at)->toIso8601String(),
            'symptom' => (string) $row->symptom,
            'impact' => (string) ($row->impact ?? ''),
        ];

        if ($row->priority !== null && $row->priority !== '') {
            $ticket['priority'] = (string) $row->priority;
        }

        return $ticket;
    }
}
