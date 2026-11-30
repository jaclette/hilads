// Security audit C1: a guest's key (what a client authenticates with) never reaches another client. Presence holds and
// broadcasts the PUBLIC id only, derived like the API's GuestIdentity::publicId (same vectors as
// backend/api/tests/GuestIdentityTest.php). Starts the real server on a free port. Run: npm test
import { test, before, after } from 'node:test'
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { createServer } from 'node:net'
import { WebSocket } from 'ws'

const LEGACY = '0123456789abcdef0123456789abcdef'
const LEGACY_PUBLIC = '42e6c3eba837595f9f06c3148384fbe6'
const ISSUED = 'gk1_' + 'ab'.repeat(32)
const ISSUED_PUBLIC = '414d47f395417fb925800d64c90b8156'

let server, port

const freePort = () => new Promise((resolve) => {
  const s = createServer().listen(0, () => { const p = s.address().port; s.close(() => resolve(p)) })
})

before(async () => {
  port = await freePort()
  server = spawn(process.execPath, ['server.js'], {
    cwd: new URL('..', import.meta.url).pathname,
    env: { ...process.env, PORT: String(port), NODE_ENV: 'test', WS_INTERNAL_TOKEN: 'test-token' },
    stdio: ['ignore', 'pipe', 'inherit'],
  })
  await new Promise((resolve) => server.stdout.on('data', (d) => { if (String(d).includes('listening')) resolve() }))
})

after(() => server.kill())

async function client(join) {
  const ws = new WebSocket(`ws://127.0.0.1:${port}`)
  const events = []
  ws.on('message', (raw) => events.push(JSON.parse(raw)))
  await new Promise((resolve) => ws.on('open', resolve))
  if (join) ws.send(JSON.stringify(join))
  await new Promise((r) => setTimeout(r, 80))
  return { ws, events, of: (name) => events.filter((e) => e.event === name) }
}

test('presence shows the public id of an old app\'s guestId, never the key', async () => {
  const watcher = await client({ event: 'joinRoom', cityId: 901, sessionId: 'w-1', nickname: 'Watcher' })
  const guest = await client({ event: 'joinRoom', cityId: 901, sessionId: 'g-1', nickname: 'Old', guestId: LEGACY })
  const joined = watcher.of('userJoined').map((e) => e.user)
  assert.equal(joined.length, 1)
  assert.equal(joined[0].guestId, LEGACY_PUBLIC)
  assert.ok(!JSON.stringify(watcher.events).includes(LEGACY), 'the key never reaches another client')
  const late = await client({ event: 'joinRoom', cityId: 901, sessionId: 'w-2', nickname: 'Late' })
  const snap = late.of('presenceSnapshot').at(-1)
  assert.ok(snap.users.some((u) => u.guestId === LEGACY_PUBLIC))
  assert.ok(!JSON.stringify(late.events).includes(LEGACY))
  for (const c of [watcher, guest, late]) c.ws.close()
})

test('a current app\'s issued key (guestKey) shows as its public id', async () => {
  const watcher = await client({ event: 'joinRoom', cityId: 902, sessionId: 'w-3', nickname: 'Watcher' })
  const guest = await client({ event: 'joinRoom', cityId: 902, sessionId: 'g-2', nickname: 'New', guestKey: ISSUED, guestId: ISSUED_PUBLIC })
  const joined = watcher.of('userJoined').map((e) => e.user)
  assert.equal(joined[0].guestId, ISSUED_PUBLIC)
  assert.ok(!JSON.stringify(watcher.events).includes(ISSUED))
  for (const c of [watcher, guest]) c.ws.close()
})

test('a guestId that is not a key (e.g. someone else\'s public id) is not shown as anyone', async () => {
  const watcher = await client({ event: 'joinRoom', cityId: 903, sessionId: 'w-4', nickname: 'Watcher' })
  const forger = await client({ event: 'joinRoom', cityId: 903, sessionId: 'f-1', nickname: 'Forger', guestId: 'not-a-key' })
  assert.equal(watcher.of('userJoined')[0].user.guestId, null)
  // Replaying a victim's public id as a "key" shows a different id, never the victim's.
  const replay = await client({ event: 'joinRoom', cityId: 903, sessionId: 'f-2', nickname: 'Replay', guestId: LEGACY_PUBLIC })
  assert.notEqual(watcher.of('userJoined')[1].user.guestId, LEGACY_PUBLIC)
  for (const c of [watcher, forger, replay]) c.ws.close()
})
