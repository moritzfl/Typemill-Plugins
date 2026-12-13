import { describe, it, expect, beforeAll } from 'vitest'
import { createSession, apiGet, apiPost, apiDelete } from './helpers/auth.js'

const BASE_URL = process.env.TM_BASE_URL || 'http://127.0.0.1:8080'
const USERNAME = process.env.TM_USER
const PASSWORD = process.env.TM_PASSWORD

const configured = Boolean(USERNAME && PASSWORD)

let session
let sessionError

beforeAll(async () => {
    if (!configured) return
    try {
        session = await createSession(BASE_URL, USERNAME, PASSWORD)
    } catch (err) {
        sessionError = err
    }
})

function requireSession() {
    if (sessionError) throw sessionError
}

describe('Files manager delete → versions trash', () => {
    it.skipIf(!configured)('rejects missing chunks and publishes complete uploads byte for byte', async () => {
        requireSession()
        const uploadId = `chunks${Date.now()}`
        const filename = `${uploadId}.txt`
        const chunk = (index, text) => apiPost(session, `${BASE_URL}/api/v1/files/chunk`, {
            uploadId, total: 2, index, data: Buffer.from(text).toString('base64'),
        })
        const finalize = () => apiPost(session, `${BASE_URL}/api/v1/files/finalize`, { uploadId, filename, total: 2 })
        try {
            expect((await chunk(2, 'extra')).status).toBe(400)
            expect((await chunk(0, 'old')).status).toBe(200)
            expect((await finalize()).status).toBe(400)
            expect((await chunk(1, 'end')).status).toBe(200)
            expect((await finalize()).status).toBe(400)
            expect((await chunk(0, 'start ')).status).toBe(200)
            expect((await chunk(1, 'end')).status).toBe(200)
            expect((await finalize()).status).toBe(200)
            const file = await apiGet(session, `${BASE_URL}/api/v1/files/download?path=${filename}`)
            expect(await file.text()).toBe('start end')
        } finally {
            await apiDelete(session, `${BASE_URL}/api/v1/files/entry`, { path: filename, force_delete: true })
        }
    })

    it.skipIf(!configured)('records deleted files in the recycle bin', async () => {
        requireSession()

        const filename = `tm-trash-test-${Date.now()}.txt`
        const relativePath = filename
        const payload = Buffer.from('recycle bin integration test', 'utf8').toString('base64')

        const uploadResp = await apiPost(session, `${BASE_URL}/api/v1/files/upload`, {
            path: '',
            name: filename,
            file: `data:text/plain;base64,${payload}`,
        })
        expect(uploadResp.status).toBe(200)

        const deleteResp = await apiDelete(session, `${BASE_URL}/api/v1/files/entry`, {
            path: relativePath,
        })
        expect(deleteResp.status).toBe(200)

        const trashResp = await apiGet(session, `${BASE_URL}/api/v1/versions/system`)
        expect(trashResp.status).toBe(200)

        const { trash = [] } = await trashResp.json()
        const match = trash.find((entry) => {
            const path = String(entry.path ?? '')
            const title = String(entry.title ?? '')
            return path.includes(filename) || title === filename
        })

        expect(match, `Expected trash entry for ${filename}`).toBeTruthy()
        expect(match.item_type).toMatch(/asset/)

        const entry = { record_id: match.record_id, version_id: match.version_id, record_type: 'asset' }
        try {
            const restored = await apiPost(session, `${BASE_URL}/api/v1/versions/trash/restore`, entry)
            expect(restored.status).toBe(200)
            const file = await apiGet(session, `${BASE_URL}/api/v1/files/download?path=${encodeURIComponent(filename)}`)
            expect(await file.text()).toBe('recycle bin integration test')
        } finally {
            await apiDelete(session, `${BASE_URL}/api/v1/files/entry`, { path: relativePath, force_delete: true })
            await apiDelete(session, `${BASE_URL}/api/v1/versions/trash/entry`, entry)
        }
    })
})
