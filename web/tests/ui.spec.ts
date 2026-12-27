import { describe, expect, it } from 'vitest'
import { operations } from '../src/api/contract.ts'
import { ApiFailure, client } from '../src/api/client.ts'

describe('Frontend Foundation Contract & Client Parity', () => {
  it('exposes all 13 locked foundation operations', () => {
    expect(Object.keys(operations)).toHaveLength(13)
    expect(operations.createTicket.path).toBe('/api/v1/tickets')
    expect(operations.openEvidence.path).toBe('/api/v1/files/{fileId}/content')
  })

  it('rejects stale responses after context reset', async () => {
    const api = client(
      async () => {
        api.reset()
        return Response.json({ person_id: 'a0000000-1111-4222-8333-000000000001', name: 'Uji', roles: [] })
      },
      () => 'xsrf'
    )
    await expect(api.me()).rejects.toThrow(/Konteks/)
  })

  it('maps RFC 9457 Problem responses into ApiFailure without auto-retry', async () => {
    let calls = 0
    const api = client(
      async () => {
        calls++
        return new Response(
          JSON.stringify({
            type: 'urn:nata-raksa:problem:forbidden',
            title: 'Akses ditolak',
            status: 403,
            code: 'FORBIDDEN',
            detail: 'Tidak berwenang atas outlet ini.',
            trace_id: 'a0000000-1111-4222-8333-000000000099',
            retryable: false
          }),
          { status: 403, headers: { 'Content-Type': 'application/problem+json' } }
        )
      },
      () => 'xsrf'
    )

    await expect(
      api.getTicket(
        'a0000000-1111-4222-8333-000000000042',
        'a0000000-1111-4222-8333-000000000002'
      )
    ).rejects.toBeInstanceOf(ApiFailure)
    expect(calls).toBe(1)
  })
})
