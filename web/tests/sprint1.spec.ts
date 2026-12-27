import { describe, expect, it } from 'vitest'
import { ApiFailure } from '../src/api/client.ts'
import { sprint1Client, sprint1Operations } from '../src/api/sprint1.ts'

describe('Stage 1 API Contract & Adapter Parity', () => {
  it('registers all 37 browser-authenticated Stage 1 operations cleanly', () => {
    expect(Object.keys(sprint1Operations)).toHaveLength(37)
    expect(sprint1Operations.sites.path).toBe('/api/v1/sites')
    expect(sprint1Operations.startCoverage.path).toBe('/api/v1/coverage/{coverageId}/activation')
    expect(sprint1Operations.scanAsset.path).toBe('/api/v1/asset-lookup')
    expect(sprint1Operations.triage.path).toBe('/api/v1/tickets/{ticketId}/triage')
    expect(sprint1Operations.claimWarranty.path).toBe('/api/v1/tickets/{ticketId}/warranty-claims')
  })

  it('enforces site_id and non-empty QR/code on scanAsset (AST02 / U06)', async () => {
    const s1 = sprint1Client(
      async (input) => {
        expect(String(input)).toContain('/api/v1/asset-lookup?site_id=a0000000-1111-4222-8333-000000000001&code=AC-KASIR-01')
        return Response.json({
          id: '50000000-1111-4222-8333-000000000001',
          site_id: 'a0000000-1111-4222-8333-000000000001',
          code: 'AC-KASIR-01',
          kind: 'hvac_split',
          state: 'active'
        })
      },
      () => 'xsrf-token'
    )

    expect(() =>
      s1.scanAsset('31000000-1111-4222-8333-000000000063', 'a0000000-1111-4222-8333-000000000001', '   ')
    ).toThrow(/Kode\/QR/)

    const asset = await s1.scanAsset(
      '31000000-1111-4222-8333-000000000063',
      'a0000000-1111-4222-8333-000000000001',
      'AC-KASIR-01'
    )
    expect(asset.code).toBe('AC-KASIR-01')
  })

  it('surfaces RFC 9457 409 conflict without auto-retry on triage stale revision', async () => {
    let count = 0
    const s1 = sprint1Client(
      async () => {
        count++
        return new Response(
          JSON.stringify({
            type: 'urn:nata-raksa:problem:stale-revision',
            title: 'Konflik keadaan',
            status: 409,
            code: 'STALE_REVISION',
            detail: 'Revisi tiket telah berubah.',
            trace_id: 'a0000000-1111-4222-8333-000000000088',
            retryable: false,
            current_revision: 2
          }),
          { status: 409, headers: { 'Content-Type': 'application/problem+json' } }
        )
      },
      () => 'xsrf-token'
    )

    await expect(
      s1.triage(
        '30000000-1111-4222-8333-000000000002',
        'f0000000-1111-4222-8333-000000000001',
        'a0000000-1111-4222-8333-000000000010',
        {
          base_revision: 1,
          priority: 'P1',
          pic_id: '10000000-1111-4222-8333-000000000001',
          reason: 'Kebocoran pipa utama',
          inspection_needed: true
        }
      )
    ).rejects.toBeInstanceOf(ApiFailure)
    expect(count).toBe(1)
  })
})
