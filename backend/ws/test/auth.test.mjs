// Security audit H1 / M4: the WS server trusts no id a client sends. A private channel (joinUser) or a DM room
// (joinConversation) needs a ticket from the API (backend/api/src/WsTicket.php: same format and key derivation,
// checked against backend/api/tests/WsTicketTest.php's vector); presence and reactions take the account from the
// ticket; the server refuses to start without WS_INTERNAL_TOKEN. Starts the real server. Run: npm test
import { test, before, after } from 'node:test'
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { createServer } from 'node:net'
import { createHmac } from 'node:crypto'
import { WebSocket } from 'ws'

const TOKEN = 'test-token'
const KEY = createHmac('sha256', TOKEN).update('hilads-ws-ticket-v1').digest()
const VICTIM = 'u_victim_0000000000000001'
const ATTACKER = 'u_attacker_00000000000002'
const CONV = 'a'.repeat(32)

const ticket = (claims, key = KEY, ttl = 300) => {
  const payload = Buffer.from(JSON.stringify({ ...claims, exp: Math.floor(Date.now() / 1000) + ttl })).toString('base64url')
  return payload + '.' + createHmac('sha256', key).update(payload).digest('base64url')
}

let server, port

const freePort = () => new Promise((resolve) => {
  const s = createServer().listen(0, () => { const p = s.address().port; s.close(() => resolve(p)) })
})

before(async () => {
  port = await freePort()
  server = spawn(process.execPath, ['server.js'], {
    cwd: new URL('..', import.meta.url).pathname,
    env: { ...process.env, PORT: String(port), NODE_ENV: 'test', WS_INTERNAL_TOKEN: TOKEN },
    stdio: ['ignore', 'pipe', 'inherit'],
  })
  await new Promise((resolve) => server.stdout.on('data', (d) => { if (String(d).includes('listening')) resolve() }))
})

after(() => server.kill())

async function client(...messages) {
  const ws = new WebSocket(`ws://127.0.0.1:${port}`)
  const events = []
  ws.on('message', (raw) => events.push(JSON.parse(raw)))
  await new Promise((resolve) => ws.on('open', resolve))
  for (const m of messages) ws.send(JSON.stringify(m))
  await new Promise((r) => setTimeout(r, 80))
  return { ws, events, of: (name) => events.filter((e) => e.event === name) }
}

async function broadcast(path, body) {
  await fetch(`http://127.0.0.1:${port}${path}`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Internal-Token': TOKEN }, body: JSON.stringify(body) })
  await new Promise((r) => setTimeout(r, 80))
}

test('the attack: joinUser with a victim\'s public id, no ticket, receives nothing', async () => {
  const attacker = await client({ event: 'joinUser', userId: VICTIM })
  await broadcast('/broadcast/user-event', { userId: VICTIM, event: 'newNotification', payload: { secret: 1 } })
  assert.equal(attacker.of('newNotification').length, 0)
  attacker.ws.close()
})

test('a forged or expired ticket is refused; a ticket for one account opens only that account\'s channel', async () => {
  const forged = await client({ event: 'auth', ticket: ticket({ u: VICTIM }, Buffer.from('wrong-key')) }, { event: 'joinUser', userId: VICTIM })
  const expired = await client({ event: 'auth', ticket: ticket({ u: VICTIM }, KEY, -10) }, { event: 'joinUser', userId: VICTIM })
  const other = await client({ event: 'auth', ticket: ticket({ u: ATTACKER }) }, { event: 'joinUser', userId: VICTIM })
  const victim = await client({ event: 'auth', ticket: ticket({ u: VICTIM }) }, { event: 'joinUser', userId: VICTIM })
  assert.equal(forged.of('authFailed').length, 1)
  assert.equal(expired.of('authFailed').length, 1)
  assert.equal(victim.of('authOk').length, 1)
  await broadcast('/broadcast/user-event', { userId: VICTIM, event: 'newNotification', payload: { n: 1 } })
  assert.equal(forged.of('newNotification').length, 0)
  assert.equal(expired.of('newNotification').length, 0)
  assert.equal(other.of('newNotification').length, 0, 'a ticket for another account does not open the victim\'s channel')
  assert.equal(victim.of('newNotification').length, 1, 'the account itself still gets its events')
  for (const c of [forged, expired, other, victim]) c.ws.close()
})

test('a DM room needs a ticket for that conversation; a forged join cannot take the participant\'s place', async () => {
  const participant = await client({ event: 'joinConversation', conversationId: CONV, ticket: ticket({ u: VICTIM, c: CONV }) })
  const noTicket = await client({ event: 'joinConversation', conversationId: CONV, userId: VICTIM })
  const otherConv = await client({ event: 'joinConversation', conversationId: CONV, ticket: ticket({ u: VICTIM, c: 'b'.repeat(32) }) })
  const noConv = await client({ event: 'auth', ticket: ticket({ u: VICTIM }) }, { event: 'joinConversation', conversationId: CONV, ticket: ticket({ u: VICTIM }) })
  await broadcast('/broadcast/conversation-message', { conversationId: CONV, message: { id: 'm1', content: 'private' } })
  for (const c of [noTicket, otherConv, noConv]) assert.equal(c.of('newConversationMessage').length, 0)
  assert.equal(participant.of('newConversationMessage').length, 1, 'the participant still receives the DM live')
  for (const c of [participant, noTicket, otherConv, noConv]) c.ws.close()
})

test('presence shows the ticket\'s account, never a userId the client sends', async () => {
  const watcher = await client({ event: 'joinRoom', cityId: 911, sessionId: 'w-1', nickname: 'Watcher' })
  const forger = await client({ event: 'joinRoom', cityId: 911, sessionId: 'f-1', nickname: 'Victim', userId: VICTIM })
  const real = await client({ event: 'auth', ticket: ticket({ u: ATTACKER, g: 'c'.repeat(32) }) },
    { event: 'joinRoom', cityId: 911, sessionId: 'r-1', nickname: 'Real', userId: VICTIM })
  const joined = watcher.of('userJoined').map((e) => e.user)
  assert.equal(joined[0].userId, null, 'no ticket: no account shown')
  assert.equal(joined[1].userId, ATTACKER, 'the ticket\'s account, not the userId in the message')
  assert.equal(joined[1].guestId, 'c'.repeat(32))
  for (const c of [watcher, forger, real]) c.ws.close()
})

test('a reaction carries the ticket\'s account, never a userId the client sends', async () => {
  const watcher = await client({ event: 'joinRoom', cityId: 912, sessionId: 'w-2', nickname: 'Watcher' })
  const forger = await client({ event: 'joinRoom', cityId: 912, sessionId: 'f-2', nickname: 'X' },
    { event: 'reaction', type: 'heart', messageId: 'm', cityId: 912, userId: VICTIM })
  assert.equal(watcher.of('reaction')[0].userId, null)
  for (const c of [watcher, forger]) c.ws.close()
})

test('the server refuses to start without WS_INTERNAL_TOKEN', async () => {
  const p = await freePort()
  const env = { ...process.env, PORT: String(p), NODE_ENV: 'test' }
  delete env.WS_INTERNAL_TOKEN
  const child = spawn(process.execPath, ['server.js'], { cwd: new URL('..', import.meta.url).pathname, env, stdio: 'ignore' })
  const code = await new Promise((resolve) => child.on('exit', resolve))
  assert.equal(code, 1)
})
