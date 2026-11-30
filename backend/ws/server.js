/**
 * Hilads WebSocket Presence + Messaging Server
 *
 * Contract
 * --------
 * Client → Server  : joinRoom(cityId, sessionId, nickname, userId?)
 *                    leaveRoom(cityId, sessionId)
 *                    heartbeat(cityId, sessionId)
 *                    joinEvent(eventId, sessionId)
 *                    leaveEvent(eventId, sessionId)
 *                    joinTopic(topicId, sessionId)
 *                    leaveTopic(topicId, sessionId)
 *                    joinConversation(conversationId, userId)
 *                    leaveConversation(conversationId, userId)
 *                    joinUser(userId)                       - per-user channel for friend reqs etc.
 *                    watchProofs(proofIds[]) / unwatchProofs(proofIds[]) - Daily photos on screen (comments)
 *                    reaction(type, messageId, cityId, userId?, timestamp)
 *
 * Server → Client  : presenceSnapshot(cityId, users[{sessionId,nickname,userId?}], count)
 *                    userJoined(cityId, user)
 *                    userLeft(cityId, user)
 *                    onlineCountUpdated(cityId, count)
 *                    event_presence_update(eventId, count)
 *                    event_participants_update(eventId, count)
 *                    newConversationMessage(conversationId, message)
 *                    friendRequestReceived | friendRequestAccepted |
 *                      friendRequestDeclined | friendRequestCancelled  (per-user)
 *
 * PHP API → WS (same port as WS, plain HTTP POST - Render proxies both)
 *                    POST /broadcast/event-participants   { eventId, count }
 *                    POST /broadcast/message              { channelId, message }
 *                    POST /broadcast/conversation-message { conversationId, message }
 *                    POST /broadcast/new-event            { channelId, hiladsEvent }
 *                    POST /broadcast/new-topic            { channelId, topic }
 *                    POST /broadcast/new-challenge        { channelId, challenge }
 *                    POST /broadcast/challenge-validated  { channelId, challenge }
 *                    POST /broadcast/challenge-unvalidated { channelId, challenge }
 *                    POST /broadcast/user-event           { userId, event, payload }
 *                    POST /broadcast/proof-comment        { proofId, ...change } → proofComment to the photo's watchers
 *
 * All events are JSON objects with an `event` field.
 *
 * Architecture note: WS upgrades and broadcast HTTP requests share the same
 * port. Render's proxy routes WebSocket upgrades to the WS server and
 * regular HTTP POSTs to the HTTP handler on the same process.
 */

import { WebSocketServer } from 'ws'
import { createHash, createHmac, timingSafeEqual } from 'crypto'
import { createServer, get as httpGet } from 'http'

// Prevent any uncaught exception or unhandled rejection from killing the process.
// The server must stay alive for WebSocket clients - a single bad message or
// timer callback should never take down all connected sessions.
process.on('uncaughtException',  (err) => console.error('[server] uncaughtException:',  err))
process.on('unhandledRejection', (reason) => console.error('[server] unhandledRejection:', reason))

const PORT = process.env.PORT || 8081
const INTERNAL_TOKEN = process.env.WS_INTERNAL_TOKEN || ''
// Security audit M4: without the shared secret, /broadcast/* would accept anyone and no ticket could be checked.
if (!INTERNAL_TOKEN) {
  console.error('[server] WS_INTERNAL_TOKEN is not set: refusing to start (set it on this service and on the API).')
  process.exit(1)
}
// Security audit H1: tickets from the API (backend/api/src/WsTicket.php), signed with a key derived from the shared secret.
const TICKET_KEY = createHmac('sha256', INTERNAL_TOKEN).update('hilads-ws-ticket-v1').digest()

/** Constant-time string comparison (an unequal length is a mismatch). */
function safeEqual(a, b) {
  const x = Buffer.from(String(a ?? '')), y = Buffer.from(String(b ?? ''))
  return x.length === y.length && timingSafeEqual(x, y)
}

/** The claims of a valid, unexpired API ticket ({u?, g?, c?, exp}), else null. */
export function verifyTicket(ticket, key = TICKET_KEY, now = Date.now()) {
  if (typeof ticket !== 'string') return null
  const [payload, sig] = ticket.split('.')
  if (!payload || !sig || !safeEqual(createHmac('sha256', key).update(payload).digest('base64url'), sig)) return null
  try {
    const claims = JSON.parse(Buffer.from(payload, 'base64url').toString('utf8'))
    return claims && Number(claims.exp) * 1000 >= now ? claims : null
  } catch {
    return null
  }
}
const HEARTBEAT_TTL_MS = 300_000  // session expires after 5 min without heartbeat (clients heartbeat every 30s → ~10 missed)
const CLEANUP_INTERVAL_MS = 90_000 // check for stale sessions every 90s
const PING_INTERVAL_MS = 30_000   // detect dead TCP connections
const TYPING_TTL_MS = 8_000       // auto-clear typing if no typingStop within 8s
const PRESENCE_GRACE_MS = 20_000  // keep a user "online" 20s after their socket drops (smooths brief disconnects)
const ALLOWED_ORIGINS = new Set(
  (process.env.WS_ALLOWED_ORIGINS || 'https://hilads.live,https://hilads.vercel.app')
    .split(',')
    .map(v => v.trim())
    .filter(Boolean)
)

// rooms: Map<cityId, Map<sessionId, { sessionId, nickname, userId, guestId, ws, lastSeen }>>
const rooms = new Map()

// typing: Map<cityId, Map<sessionId, { sessionId, nickname, timer }>>
const typing = new Map()

// eventRooms: Map<eventId, Map<sessionId, { sessionId, ws }>>
const eventRooms = new Map()

// topicRooms: Map<topicId, Map<sessionId, { sessionId, ws }>>
const topicRooms = new Map()
// worldRoom: the single global "World" channel. Map<sessionId,{sessionId,ws}>.
// Additive like topics (does NOT evict the user's city room) - a user is in
// their city AND World simultaneously so unread badges update in realtime.
const worldRoom = new Map()

// challengeRooms: Map<challengeId, Map<sessionId, { sessionId, ws }>>. Separate
// from event/topic rooms - a user can sit in an event AND a challenge AND a
// hangout simultaneously; the per-room auto-leave should only fire within the
// same entity type. (If we piggybacked on eventRooms, opening a challenge
// would silently evict you from any open event.)
const challengeRooms = new Map()

// challengeThreadRooms: Map<threadChannelId, Map<sessionId, { sessionId, ws }>>.
// PR2 - per-acceptance 1:1 thread channels (channels.type='challenge_thread').
// Distinct from challengeRooms (the public chat on the challenge ad) so opening
// a thread doesn't evict the user from the parent challenge's chat.
const challengeThreadRooms = new Map()

// dmRooms: Map<conversationId, Map<userId, { userId, ws }>>
// Keyed by userId (not sessionId) because DMs are tied to registered accounts.
const dmRooms = new Map()

// userRooms: Map<userId, Set<ws>>
// Per-user channel for events that target a single registered user (friend
// requests, future profile-view bursts, etc). Multi-device users have multiple
// sockets in the set. Cleaned up when sockets close (see removeWs).
const userRooms = new Map()
// Daily photo id → sockets showing it (comments sheet, chat card, story viewer).
// A photo is watched from any city, so this is not a city room.
const proofWatchers = new Map()

// ── Helpers ────────────────────────────────────────────────────────────────────

function getRoom(cityId) {
  if (!rooms.has(cityId)) rooms.set(cityId, new Map())
  return rooms.get(cityId)
}

function roomUsers(cityId) {
  const room = rooms.get(cityId)
  if (!room) return []
  return [...room.values()].map(s => ({ sessionId: s.sessionId, nickname: s.nickname, userId: s.userId ?? null, guestId: s.guestId ?? null, mode: s.mode ?? null }))
}

function broadcast(cityId, data, exclude = null) {
  const room = rooms.get(cityId)
  if (!room) return
  const msg = JSON.stringify(data)
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws !== exclude && session.ws.readyState === 1 /* OPEN */) {
      session.ws.send(msg)
      recipients++
    }
  }
  console.log(`[WS][emit] event=${data.event} target=city:${cityId} recipients=${recipients}/${room.size}`)
}

function sendSnapshot(ws, cityId) {
  const users = roomUsers(cityId)
  ws.send(JSON.stringify({ event: 'presenceSnapshot', cityId, users, count: users.length }))
}

// ── Typing helpers ─────────────────────────────────────────────────────────────

function getTypingRoom(cityId) {
  if (!typing.has(cityId)) typing.set(cityId, new Map())
  return typing.get(cityId)
}

// Clears a session's typing entry and its auto-expire timer.
// Returns true if something was cleared (so caller knows to re-broadcast).
function clearTyping(cityId, sessionId) {
  const tRoom = typing.get(cityId)
  if (!tRoom) return false
  const entry = tRoom.get(sessionId)
  if (!entry) return false
  clearTimeout(entry.timer)
  tRoom.delete(sessionId)
  return true
}

// Sends the current typing list to everyone in the room.
function broadcastTyping(cityId) {
  const tRoom = typing.get(cityId)
  const users = tRoom
    ? [...tRoom.values()].map(t => ({ sessionId: t.sessionId, nickname: t.nickname }))
    : []
  broadcast(cityId, { event: 'typingUsers', cityId, users })
}

// ── Stale session cleanup ──────────────────────────────────────────────────────

setInterval(() => {
  const now = Date.now()
  for (const [cityId, room] of rooms) {
    for (const [sessionId, session] of room) {
      if (now - session.lastSeen > HEARTBEAT_TTL_MS) {
        console.log(`[WS] cleanup: evicting ${session.nickname} (${sessionId.slice(0, 8)}) from city ${cityId}`)
        // Notify the evicted session itself before removing - its WS connection is still alive
        if (session.ws.readyState === 1 /* OPEN */) {
          session.ws.send(JSON.stringify({
            event: 'userLeft', cityId, user: { sessionId, nickname: session.nickname },
          }))
        }
        room.delete(sessionId)
        if (clearTyping(cityId, sessionId)) broadcastTyping(cityId)
        broadcast(cityId, { event: 'userLeft', cityId, user: { sessionId, nickname: session.nickname } })
        broadcast(cityId, { event: 'onlineCountUpdated', cityId, count: room.size })
      }
    }
  }
}, CLEANUP_INTERVAL_MS)

// ── Event handlers ─────────────────────────────────────────────────────────────

// Security audit C1: a guest's KEY (guestKey from current apps, or the 32-hex guestId an older app sends) is its
// secret; presence only ever holds and broadcasts its PUBLIC id, the same derivation as the API's
// GuestIdentity::publicId. Anything else is dropped.
export function publicGuestId(key) {
  if (typeof key !== 'string' || !/^([a-f0-9]{32}|gk1_[a-f0-9]{64})$/.test(key)) return null
  return createHash('sha256').update('hilads-guest:' + key).digest('hex').slice(0, 32)
}

function handleJoinRoom(ws, { cityId, sessionId, nickname, guestId: rawGuestId, guestKey, mode }) {
  // Who this is comes from the socket's ticket (auth), never from the message (security audit H1). Without one (an
  // older app), no account id is shown, and the guest's public id is derived from the key it sent.
  const userId  = ws._auth?.u ?? null
  const guestId = ws._auth ? (ws._auth.g ?? null) : publicGuestId(guestKey ?? rawGuestId)
  // Defensive: evict this socket from any OTHER city room it's already in.
  // A buggy client that calls joinRoom(20) without a preceding leaveRoom(17)
  // would otherwise sit in both rooms and receive cross-city events
  // (the HCMC↔Berlin typing leak). The client-side fix prevents this in
  // normal operation; this is the safety net.
  for (const [otherCityId, otherRoom] of rooms) {
    if (otherCityId === cityId) continue
    for (const [otherSessionId, otherSession] of otherRoom) {
      if (otherSession.ws === ws) {
        console.log(`[WS] joinRoom: defensive auto-leave ${otherSession.nickname} (${otherSessionId.slice(0, 8)}) from city ${otherCityId} → joining ${cityId}`)
        otherRoom.delete(otherSessionId)
        if (clearTyping(otherCityId, otherSessionId)) broadcastTyping(otherCityId)
        broadcast(otherCityId, { event: 'userLeft', cityId: otherCityId, user: { sessionId: otherSessionId, nickname: otherSession.nickname } })
        broadcast(otherCityId, { event: 'onlineCountUpdated', cityId: otherCityId, count: otherRoom.size })
      }
    }
  }

  const room = getRoom(cityId)

  // Evict any stale sessions for the same real user (same userId or same guestId but
  // different sessionId). This prevents the HERE screen from showing both the old
  // guest-name session and the new registered-name session simultaneously when the
  // app reboots and generates a fresh sessionId.
  if (userId || guestId) {
    for (const [existingSessionId, session] of room) {
      if (existingSessionId === sessionId) continue  // same session - handled below
      const sameUser = (userId && session.userId === userId) || (guestId && session.guestId === guestId)
      if (sameUser) {
        console.log(`[WS] joinRoom: evicting stale session ${existingSessionId.slice(0, 8)} (${session.nickname}) for same user`)
        room.delete(existingSessionId)
        if (clearTyping(cityId, existingSessionId)) broadcastTyping(cityId)
        broadcast(cityId, { event: 'userLeft', cityId, user: { sessionId: existingSessionId, nickname: session.nickname } })
      }
    }
  }

  const existing = room.get(sessionId)
  const isNew = !existing
  // Detect identity change on same-session rejoin (e.g. guest just logged in or out).
  const identityChanged = !isNew && (
    existing.userId !== (userId ?? null) || existing.nickname !== nickname
  )

  console.log(`[WS] joinRoom: ${nickname} (${sessionId.slice(0, 8)}) -> city ${cityId} (${isNew ? 'new' : identityChanged ? 'identity-update' : 'rejoin'})`)
  room.set(sessionId, { sessionId, nickname, userId: userId ?? null, guestId: guestId ?? null, mode: mode ?? null, ws, lastSeen: Date.now() })

  // Always send full snapshot to the joining client (includes themselves)
  sendSnapshot(ws, cityId)

  if (isNew) {
    // Notify existing clients of the new user
    broadcast(cityId, { event: 'userJoined', cityId, user: { sessionId, nickname, userId: userId ?? null, guestId: guestId ?? null, mode: mode ?? null } }, ws)
    broadcast(cityId, { event: 'onlineCountUpdated', cityId, count: room.size }, ws)
  } else if (identityChanged) {
    // Same session re-joined with changed identity (e.g. guest just logged in or logged out).
    // Signal the change to all other clients so their Here screen updates immediately.
    // Online count stays the same - no onlineCountUpdated needed.
    broadcast(cityId, { event: 'userLeft', cityId, user: { sessionId, nickname: existing.nickname } }, ws)
    broadcast(cityId, { event: 'userJoined', cityId, user: { sessionId, nickname, userId: userId ?? null, guestId: guestId ?? null, mode: mode ?? null } }, ws)
  }
}

function handleLeaveRoom(ws, { cityId, sessionId }) {
  const room = rooms.get(cityId)
  if (!room) return
  const session = room.get(sessionId)
  if (!session) return

  console.log(`[WS] leaveRoom: ${session.nickname} (${sessionId.slice(0, 8)}) <- city ${cityId}`)
  room.delete(sessionId)
  if (clearTyping(cityId, sessionId)) broadcastTyping(cityId)
  broadcast(cityId, { event: 'userLeft', cityId, user: { sessionId, nickname: session.nickname } })
  broadcast(cityId, { event: 'onlineCountUpdated', cityId, count: room.size })
}

function handleHeartbeat(ws, { cityId, sessionId }) {
  const session = rooms.get(cityId)?.get(sessionId)
  if (session) {
    session.lastSeen = Date.now()
    console.log(`[WS] heartbeat: ${session.nickname} in city ${cityId}`)
  } else {
    console.log(`[WS] heartbeat: unknown session ${sessionId.slice(0, 8)} in city ${cityId} - ignored`)
  }
}

function handleTypingStart(ws, { cityId, sessionId, nickname }) {
  // Ignore if the session isn't in the room (prevents spoofing from unknown sessions)
  if (!rooms.get(cityId)?.has(sessionId)) return

  const tRoom = getTypingRoom(cityId)
  const existing = tRoom.get(sessionId)
  if (existing) clearTimeout(existing.timer)

  // Auto-clear after TYPING_TTL_MS - safety net for crashed clients
  const timer = setTimeout(() => {
    tRoom.delete(sessionId)
    broadcastTyping(cityId)
  }, TYPING_TTL_MS)

  tRoom.set(sessionId, { sessionId, nickname, timer })
  broadcastTyping(cityId)
}

function handleTypingStop(ws, { cityId, sessionId }) {
  if (clearTyping(cityId, sessionId)) broadcastTyping(cityId)
}

// ── Event presence helpers ──────────────────────────────────────────────────────

function getEventRoom(eventId) {
  if (!eventRooms.has(eventId)) eventRooms.set(eventId, new Map())
  return eventRooms.get(eventId)
}

function broadcastEventCount(eventId) {
  const room = eventRooms.get(eventId)
  if (!room) return
  const count = room.size
  const msg = JSON.stringify({ event: 'event_presence_update', eventId, count })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws.readyState === 1 /* OPEN */) { session.ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=event_presence_update target=event:${eventId} recipients=${recipients}/${room.size}`)
}

function broadcastParticipantCount(eventId, count) {
  const room = eventRooms.get(eventId)
  if (!room) return
  const msg = JSON.stringify({ event: 'event_participants_update', eventId, count })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws.readyState === 1 /* OPEN */) { session.ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=event_participants_update target=event:${eventId} recipients=${recipients}/${room.size}`)
}

function handleJoinEvent(ws, { eventId, sessionId }) {
  // Defensive: evict this socket from any other event room it's already in.
  // Mirror of the city-room auto-leave above. Prevents cross-event chat /
  // presence leaks if a client forgets to leaveEvent before joining a new one.
  for (const [otherEventId, otherRoom] of eventRooms) {
    if (otherEventId === eventId) continue
    for (const [otherSessionId, otherSession] of otherRoom) {
      if (otherSession.ws === ws) {
        console.log(`[WS] joinEvent: defensive auto-leave ${otherSessionId.slice(0, 8)} from event ${otherEventId} → joining ${eventId}`)
        otherRoom.delete(otherSessionId)
        if (otherRoom.size === 0) eventRooms.delete(otherEventId)
        else broadcastEventCount(otherEventId)
      }
    }
  }

  const room = getEventRoom(eventId)
  room.set(sessionId, { sessionId, ws })
  console.log(`[WS] joinEvent: ${sessionId.slice(0, 8)} -> event ${eventId} (${room.size} in room)`)
  broadcastEventCount(eventId)
}

function handleLeaveEvent(ws, { eventId, sessionId }) {
  const room = eventRooms.get(eventId)
  if (!room) return
  room.delete(sessionId)
  console.log(`[WS] leaveEvent: ${sessionId.slice(0, 8)} <- event ${eventId} (${room.size} in room)`)
  if (room.size === 0) eventRooms.delete(eventId)
  else broadcastEventCount(eventId)
}

// ── Topic room helpers ──────────────────────────────────────────────────────────

function handleJoinTopic(ws, { topicId, sessionId }) {
  if (!topicId || !sessionId) return
  if (!topicRooms.has(topicId)) topicRooms.set(topicId, new Map())
  topicRooms.get(topicId).set(sessionId, { sessionId, ws })
  console.log(`[WS] joinTopic: ${sessionId.slice(0, 8)} -> topic ${topicId.slice(0, 8)} (${topicRooms.get(topicId).size} in room)`)
}

function handleLeaveTopic(ws, { topicId, sessionId }) {
  const room = topicRooms.get(topicId)
  if (!room) return
  room.delete(sessionId)
  console.log(`[WS] leaveTopic: ${sessionId.slice(0, 8)} <- topic ${topicId.slice(0, 8)} (${room.size} in room)`)
  if (room.size === 0) topicRooms.delete(topicId)
}

// ── World room helpers ──────────────────────────────────────────────────────────
// Single global room, additive (no city eviction). "N online" for World is the DB
// aggregate (distinct guests across cities), NOT worldRoom.size - membership here
// is purely for message delivery + realtime unread badges.
function handleJoinWorld(ws, { sessionId }) {
  if (!sessionId) return
  worldRoom.set(sessionId, { sessionId, ws })
  console.log(`[WS] joinWorld: ${sessionId.slice(0, 8)} (${worldRoom.size} in room)`)
}

function handleLeaveWorld(ws, { sessionId }) {
  worldRoom.delete(sessionId)
}

// ── Challenge room helpers ─────────────────────────────────────────────────────
// Same shape as topic rooms - open membership, no presence broadcast (we don't
// surface "live in this challenge" the way events do).

function handleJoinChallenge(ws, { challengeId, sessionId }) {
  if (!challengeId || !sessionId) return
  if (!challengeRooms.has(challengeId)) challengeRooms.set(challengeId, new Map())
  challengeRooms.get(challengeId).set(sessionId, { sessionId, ws })
  console.log(`[WS] joinChallenge: ${sessionId.slice(0, 8)} -> challenge ${challengeId.slice(0, 8)} (${challengeRooms.get(challengeId).size} in room)`)
}

function handleLeaveChallenge(ws, { challengeId, sessionId }) {
  const room = challengeRooms.get(challengeId)
  if (!room) return
  room.delete(sessionId)
  console.log(`[WS] leaveChallenge: ${sessionId.slice(0, 8)} <- challenge ${challengeId.slice(0, 8)} (${room.size} in room)`)
  if (room.size === 0) challengeRooms.delete(challengeId)
}

// ── Challenge thread room helpers (PR2) ────────────────────────────────────────
// Same shape as challenge rooms - open membership for the 2 thread participants.
// `threadChannelId` is the channels.id of type='challenge_thread'.

function handleJoinChallengeThread(ws, { threadChannelId, sessionId }) {
  // Disabled (security audit H1): a private 1:1 thread of the removed challenges, joinable by anyone who knew its id;
  // no screen joins it and nothing broadcasts to it any more.
  return
  if (!threadChannelId || !sessionId) return
  if (!challengeThreadRooms.has(threadChannelId)) challengeThreadRooms.set(threadChannelId, new Map())
  challengeThreadRooms.get(threadChannelId).set(sessionId, { sessionId, ws })
  console.log(`[WS] joinChallengeThread: ${sessionId.slice(0, 8)} -> thread ${threadChannelId.slice(0, 8)} (${challengeThreadRooms.get(threadChannelId).size} in room)`)
}

function handleLeaveChallengeThread(ws, { threadChannelId, sessionId }) {
  const room = challengeThreadRooms.get(threadChannelId)
  if (!room) return
  room.delete(sessionId)
  console.log(`[WS] leaveChallengeThread: ${sessionId.slice(0, 8)} <- thread ${threadChannelId.slice(0, 8)} (${room.size} in room)`)
  if (room.size === 0) challengeThreadRooms.delete(threadChannelId)
}

// ── DM conversation helpers ────────────────────────────────────────────────────

function handleJoinConversation(ws, { conversationId, ticket }) {
  // Only with a ticket for this conversation, issued by the API to one of its participants (security audit H1).
  const claims = verifyTicket(ticket)
  if (!claims?.u || claims.c !== conversationId) return
  const userId = claims.u
  if (!conversationId || !userId) return
  if (!dmRooms.has(conversationId)) dmRooms.set(conversationId, new Map())
  dmRooms.get(conversationId).set(userId, { userId, ws })
  console.log(`[WS] joinConversation: user ${userId.slice(0, 8)} -> dm ${conversationId.slice(0, 8)}`)
}

function handleLeaveConversation(ws, { conversationId }) {
  const room = dmRooms.get(conversationId)
  if (!room) return
  // Only this socket's own entry (a forged userId can't drop someone else's).
  let userId = null
  for (const [uid, entry] of room) if (entry.ws === ws) { room.delete(uid); userId = uid }
  if (room.size === 0) dmRooms.delete(conversationId)
  console.log(`[WS] leaveConversation: user ${userId?.slice(0, 8)} <- dm ${conversationId?.slice(0, 8)}`)
}

function broadcastConversationMessage(conversationId, message) {
  const room = dmRooms.get(conversationId)
  if (!room) return
  const payload = JSON.stringify({ event: 'newConversationMessage', conversationId, message })
  let recipients = 0
  for (const { ws } of room.values()) {
    if (ws.readyState === 1 /* OPEN */) { ws.send(payload); recipients++ }
  }
  console.log(`[WS][emit] event=newConversationMessage target=dm:${conversationId.slice(0, 8)} recipients=${recipients}/${room.size}`)
}

// ── Daily photo watchers (comments) ────────────────────────────────────────────

const MAX_WATCHED_PROOFS = 200

function handleWatchProofs(ws, { proofIds }) {
  if (!Array.isArray(proofIds)) return
  if (!ws._proofs) ws._proofs = new Set()
  for (const id of proofIds) {
    if (typeof id !== 'string' || !/^[a-f0-9]{16}$/.test(id) || ws._proofs.size >= MAX_WATCHED_PROOFS) continue
    if (!proofWatchers.has(id)) proofWatchers.set(id, new Set())
    proofWatchers.get(id).add(ws)
    ws._proofs.add(id)
  }
}

function handleUnwatchProofs(ws, { proofIds }) {
  if (!Array.isArray(proofIds) || !ws._proofs) return
  for (const id of proofIds) unwatchProof(ws, id)
}

function unwatchProof(ws, id) {
  const set = proofWatchers.get(id)
  if (set) {
    set.delete(ws)
    if (set.size === 0) proofWatchers.delete(id)
  }
  ws._proofs?.delete(id)
}

// {event:'proofComment', proofId, kind: 'created'|'deleted'|'liked', ...} to the photo's watchers.
function broadcastProofComment(proofId, change) {
  const set = proofWatchers.get(proofId)
  if (!set) return
  const msg = JSON.stringify({ ...change, event: 'proofComment', proofId })
  let recipients = 0
  for (const ws of set) {
    if (ws.readyState === 1 /* OPEN */) { ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=proofComment kind=${change.kind} proof=${proofId} recipients=${recipients}/${set.size}`)
}

// ── Authentication (security audit H1) ─────────────────────────────────────────

// {event:'auth', ticket}: binds the API's identity to this socket. A new ticket for another account (a sign-in on this
// device) drops the previous account's private channel; an invalid ticket leaves the socket anonymous.
function handleAuth(ws, { ticket }) {
  const claims = verifyTicket(ticket)
  if (!claims) {
    ws.send(JSON.stringify({ event: 'authFailed' }))
    return
  }
  if (ws._auth?.u && ws._auth.u !== claims.u && ws._joinedUserIds?.has(ws._auth.u)) {
    userRooms.get(ws._auth.u)?.delete(ws)
    ws._joinedUserIds.delete(ws._auth.u)
  }
  ws._auth = { u: claims.u ?? null, g: claims.g ?? null }
  ws.send(JSON.stringify({ event: 'authOk' }))
}

// ── Per-user channel ───────────────────────────────────────────────────────────

function handleJoinUser(ws, { userId }) {
  // A user's private channel, only for that user's ticket (security audit H1).
  if (!userId || ws._auth?.u !== userId) return
  if (!userRooms.has(userId)) userRooms.set(userId, new Set())
  userRooms.get(userId).add(ws)
  if (!ws._joinedUserIds) ws._joinedUserIds = new Set()
  ws._joinedUserIds.add(userId)
  console.log(`[WS] joinUser: ${userId.slice(0, 8)} (${userRooms.get(userId).size} sockets)`)
}

// Broadcasts an arbitrary {event, ...payload} object to every socket the
// userId currently has open. Called from the /broadcast/user-event handler.
function broadcastToUser(userId, event, payload) {
  const sockets = userRooms.get(userId)
  if (!sockets || sockets.size === 0) return
  const msg = JSON.stringify({ event, ...payload })
  let recipients = 0
  for (const ws of sockets) {
    if (ws.readyState === 1 /* OPEN */) { ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=${event} target=user:${userId.slice(0, 8)} recipients=${recipients}/${sockets.size}`)
}

// Remove a disconnected ws from all rooms it was part of
function removeWs(ws) {
  for (const [cityId, room] of rooms) {
    for (const [sessionId, session] of room) {
      if (session.ws === ws) {
        room.delete(sessionId)
        if (clearTyping(cityId, sessionId)) broadcastTyping(cityId)
        broadcast(cityId, { event: 'userLeft', cityId, user: { sessionId, nickname: session.nickname } })
        broadcast(cityId, { event: 'onlineCountUpdated', cityId, count: room.size })
      }
    }
  }
  for (const [eventId, room] of eventRooms) {
    for (const [sessionId, session] of room) {
      if (session.ws === ws) {
        room.delete(sessionId)
        if (room.size === 0) eventRooms.delete(eventId)
        else broadcastEventCount(eventId)
      }
    }
  }
  for (const [topicId, room] of topicRooms) {
    for (const [sessionId, member] of room) {
      if (member.ws === ws) {
        room.delete(sessionId)
        if (room.size === 0) topicRooms.delete(topicId)
      }
    }
  }
  for (const [sessionId, member] of worldRoom) {
    if (member.ws === ws) worldRoom.delete(sessionId)
  }
  for (const [challengeId, room] of challengeRooms) {
    for (const [sessionId, member] of room) {
      if (member.ws === ws) {
        room.delete(sessionId)
        if (room.size === 0) challengeRooms.delete(challengeId)
      }
    }
  }
  for (const [threadId, room] of challengeThreadRooms) {
    for (const [sessionId, member] of room) {
      if (member.ws === ws) {
        room.delete(sessionId)
        if (room.size === 0) challengeThreadRooms.delete(threadId)
      }
    }
  }
  for (const [conversationId, room] of dmRooms) {
    for (const [userId, member] of room) {
      if (member.ws === ws) {
        room.delete(userId)
        if (room.size === 0) dmRooms.delete(conversationId)
      }
    }
  }
  // Clean up per-user channels - tracked on the ws itself for O(1) cleanup
  // instead of scanning the whole userRooms map.
  if (ws._joinedUserIds) {
    for (const uid of ws._joinedUserIds) {
      const sockets = userRooms.get(uid)
      if (!sockets) continue
      sockets.delete(ws)
      if (sockets.size === 0) userRooms.delete(uid)
    }
    ws._joinedUserIds.clear()
  }
}

// ── HTTP server (shared: WS upgrades + broadcast routes) ───────────────────────
//
// Both WebSocket client connections and PHP broadcast POSTs go through the same
// port. Render's proxy sends WS upgrades to the WS handler and plain HTTP POSTs
// to the HTTP handler - no separate internal port needed.

function handleBroadcastRequest(req, res) {
  // Health check is unauthenticated - Render, Cloudflare, and uptime monitors
  // must be able to reach it without the internal token.
  if (req.method === 'GET' && req.url === '/health') {
    res.writeHead(200, { 'Content-Type': 'application/json' })
    res.end(JSON.stringify({ ok: true, clients: wss ? wss.clients.size : 0 }))
    return
  }

  let body = ''
  req.on('data', chunk => { body += chunk })
  req.on('end', () => {
    console.log(`[internal] ${req.method} ${req.url} from ${req.socket.remoteAddress} body-len=${body.length}`)
    try {
      if (!safeEqual(req.headers['x-internal-token'], INTERNAL_TOKEN)) {
        console.log('[internal] ✗ auth FAILED')
        res.writeHead(403); res.end('forbidden')
        return
      }

      if (req.method === 'POST' && req.url === '/broadcast/event-participants') {
        const { eventId, count } = JSON.parse(body)
        const room = eventRooms.get(eventId)
        console.log(`[internal] broadcast event-participants eventId=${eventId} count=${count} roomSize=${room ? room.size : 0}`)
        broadcastParticipantCount(eventId, count)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/message') {
        const { channelId, message } = JSON.parse(body)
        const isCity = typeof channelId === 'number'
        const room = isCity ? rooms.get(channelId) : eventRooms.get(channelId)
        console.log(`[internal] broadcast message channelId=${JSON.stringify(channelId)} isCity=${isCity} roomSize=${room ? room.size : 0}`)
        broadcastNewMessage(channelId, message)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/conversation-message') {
        const { conversationId, message } = JSON.parse(body)
        const room = dmRooms.get(conversationId)
        console.log(`[internal] broadcast conversation-message convId=${conversationId ? conversationId.slice(0, 8) : 'null'} roomSize=${room ? room.size : 0}`)
        broadcastConversationMessage(conversationId, message)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/new-event') {
        const { channelId, hiladsEvent } = JSON.parse(body)
        const room = rooms.get(channelId)
        console.log(`[internal] broadcast new-event channelId=${channelId} eventId=${hiladsEvent?.id} roomSize=${room ? room.size : 0}`)
        broadcastNewEvent(channelId, hiladsEvent)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/new-topic') {
        const { channelId, topic } = JSON.parse(body)
        const room = rooms.get(channelId)
        console.log(`[internal] broadcast new-topic channelId=${channelId} topicId=${topic?.id} roomSize=${room ? room.size : 0}`)
        broadcastNewTopic(channelId, topic)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/new-challenge') {
        const { channelId, challenge } = JSON.parse(body)
        const room = rooms.get(channelId)
        console.log(`[internal] broadcast new-challenge channelId=${channelId} challengeId=${challenge?.id} roomSize=${room ? room.size : 0}`)
        broadcastNewChallenge(channelId, challenge)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/challenge-validated') {
        const { channelId, challenge } = JSON.parse(body)
        const room = rooms.get(channelId)
        console.log(`[internal] broadcast challenge-validated channelId=${channelId} challengeId=${challenge?.id} roomSize=${room ? room.size : 0}`)
        broadcastChallengeValidated(channelId, challenge)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/challenge-unvalidated') {
        const { channelId, challenge } = JSON.parse(body)
        const room = rooms.get(channelId)
        console.log(`[internal] broadcast challenge-unvalidated channelId=${channelId} challengeId=${challenge?.id} roomSize=${room ? room.size : 0}`)
        broadcastChallengeUnvalidated(channelId, challenge)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/challenge-updated') {
        const { channelId, challenge } = JSON.parse(body)
        const room = rooms.get(channelId)
        console.log(`[internal] broadcast challenge-updated channelId=${channelId} challengeId=${challenge?.id} roomSize=${room ? room.size : 0}`)
        broadcastChallengeUpdated(channelId, challenge)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/proof-comment') {
        const { proofId, ...change } = JSON.parse(body)
        if (typeof proofId === 'string') broadcastProofComment(proofId, change)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/reaction') {
        const { channelId, messageId, reactions } = JSON.parse(body)
        console.log(`[internal] broadcast reaction channelId=${JSON.stringify(channelId)} msgId=${messageId}`)
        broadcastReactionUpdate(channelId, messageId, reactions)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/dm-reaction') {
        const { conversationId, messageId, reactions } = JSON.parse(body)
        console.log(`[internal] broadcast dm-reaction convId=${conversationId ? conversationId.slice(0, 8) : 'null'} msgId=${messageId}`)
        broadcastDmReactionUpdate(conversationId, messageId, reactions)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/message-edited') {
        const { channelId, messageId, content, editedAt } = JSON.parse(body)
        broadcastMessageEdited(channelId, messageId, content, editedAt)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/message-deleted') {
        const { channelId, messageId, deletedAt } = JSON.parse(body)
        broadcastMessageDeleted(channelId, messageId, deletedAt)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/dm-message-edited') {
        const { conversationId, messageId, content, editedAt } = JSON.parse(body)
        broadcastDmMessageEdited(conversationId, messageId, content, editedAt)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/dm-message-deleted') {
        const { conversationId, messageId, deletedAt } = JSON.parse(body)
        broadcastDmMessageDeleted(conversationId, messageId, deletedAt)
        res.writeHead(200); res.end('ok')

      } else if (req.method === 'POST' && req.url === '/broadcast/user-event') {
        const { userId, event, payload } = JSON.parse(body)
        const sockets = userRooms.get(userId)
        console.log(`[internal] broadcast user-event userId=${userId ? userId.slice(0, 8) : 'null'} event=${event} sockets=${sockets ? sockets.size : 0}`)
        if (userId && event) broadcastToUser(userId, event, payload || {})
        res.writeHead(200); res.end('ok')

      } else {
        console.log(`[internal] ✗ unknown route ${req.method} ${req.url}`)
        res.writeHead(404); res.end('not found')
      }
    } catch (err) {
      console.log(`[internal] ✗ error: ${err.message}`)
      res.writeHead(400); res.end('bad request')
    }
  })
}

const httpServer = createServer(handleBroadcastRequest)

const wss = new WebSocketServer({ server: httpServer })

wss.on('connection', (ws, req) => {
  const origin = req.headers.origin
  // Allow connections from:
  //   - no origin header (native apps, curl, server-to-server)
  //   - "null" origin string (React Native on Android via OkHttp)
  //   - the WS server's own hostname (OkHttp computes origin from the WS URL)
  //   - explicitly allowed web origins (browsers)
  const wsHost = req.headers.host  // e.g. "ws.hilads.live"
  const selfOrigin = wsHost ? `https://${wsHost}` : null
  console.log(`[WS] new connection - origin: "${origin ?? 'none'}" host: "${wsHost}"`)
  if (origin && origin !== 'null' && origin !== selfOrigin && !ALLOWED_ORIGINS.has(origin)) {
    console.log(`[WS] rejected origin: "${origin}" (allowed: ${[...ALLOWED_ORIGINS].join(', ')})`)
    ws.close(1008, 'Origin not allowed')
    return
  }

  ws.isAlive = true
  ws.on('pong', () => { ws.isAlive = true })

  ws.on('message', (raw) => {
    let msg
    try { msg = JSON.parse(raw) } catch { return }

    switch (msg.event) {
      case 'auth':               return handleAuth(ws, msg)
      case 'joinRoom':           return handleJoinRoom(ws, msg)
      case 'leaveRoom':          return handleLeaveRoom(ws, msg)
      case 'heartbeat':          return handleHeartbeat(ws, msg)
      case 'typingStart':        return handleTypingStart(ws, msg)
      case 'typingStop':         return handleTypingStop(ws, msg)
      case 'joinEvent':          return handleJoinEvent(ws, msg)
      case 'leaveEvent':         return handleLeaveEvent(ws, msg)
      case 'joinTopic':          return handleJoinTopic(ws, msg)
      case 'leaveTopic':         return handleLeaveTopic(ws, msg)
      case 'joinWorld':          return handleJoinWorld(ws, msg)
      case 'leaveWorld':         return handleLeaveWorld(ws, msg)
      case 'joinChallenge':      return handleJoinChallenge(ws, msg)
      case 'leaveChallenge':     return handleLeaveChallenge(ws, msg)
      case 'joinChallengeThread':  return handleJoinChallengeThread(ws, msg)
      case 'leaveChallengeThread': return handleLeaveChallengeThread(ws, msg)
      case 'joinConversation':   return handleJoinConversation(ws, msg)
      case 'leaveConversation':  return handleLeaveConversation(ws, msg)
      case 'joinUser':           return handleJoinUser(ws, msg)
      case 'watchProofs':        return handleWatchProofs(ws, msg)
      case 'unwatchProofs':      return handleUnwatchProofs(ws, msg)
      case 'reaction':           return handleReactionBurst(ws, msg)
    }
  })

  ws.on('close', () => {
    // Photo watchers have no presence to keep: drop them now.
    for (const id of [...(ws._proofs ?? [])]) unwatchProof(ws, id)
    // Presence grace period: defer cleanup so a brief disconnect - backgrounding
    // the app, a network blip - doesn't flicker the user offline instantly.
    // removeWs only drops entries still pointing at THIS socket, so a reconnect
    // within the window is a natural no-op: a same-session rejoin replaces the
    // socket, and a new-session rejoin by the same user evicts the stale entry in
    // handleJoinRoom. Explicit leaveRoom (city switch / web tab close) is NOT
    // affected - it removes via handleLeaveRoom and stays instant.
    setTimeout(() => removeWs(ws), PRESENCE_GRACE_MS)
  })
  ws.on('error', () => ws.close())
})

// Detect and terminate dead connections (no pong response)
setInterval(() => {
  for (const ws of wss.clients) {
    if (!ws.isAlive) { ws.terminate(); continue }
    ws.isAlive = false
    ws.ping()
  }
}, PING_INTERVAL_MS)

// ── New-event broadcast ─────────────────────────────────────────────────────────

// Pushes a new_event notification to all clients in the city room so in-app
// banners appear without requiring a push notification.
// channelId is an integer (city room key).
function broadcastNewEvent(channelId, hiladsEvent) {
  const room = rooms.get(channelId)
  if (!room) return
  const msg = JSON.stringify({ event: 'new_event', channelId, hiladsEvent })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws.readyState === 1 /* OPEN */) { session.ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=new_event target=city:${channelId} recipients=${recipients}/${room.size}`)
}

// ── New-topic broadcast ─────────────────────────────────────────────────────────

// Pushes a newTopic notification to all clients in the city room so the topic
// pill appears instantly in the chat feed without polling.
// channelId is an integer (city room key).
function broadcastNewTopic(channelId, topic) {
  const room = rooms.get(channelId)
  if (!room) return
  const msg = JSON.stringify({ event: 'newTopic', channelId, topic })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws.readyState === 1 /* OPEN */) { session.ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=newTopic target=city:${channelId} recipients=${recipients}/${room.size}`)
}

// ── Challenge broadcasts ────────────────────────────────────────────────────────

// New challenge created - appears in the NOW feed instantly without a poll.
// channelId is an integer (city room key).
function broadcastNewChallenge(channelId, challenge) {
  const room = rooms.get(channelId)
  if (!room) return
  const msg = JSON.stringify({ event: 'new_challenge', channelId, challenge })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws.readyState === 1 /* OPEN */) { session.ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=new_challenge target=city:${channelId} recipients=${recipients}/${room.size}`)
}

// Challenge moved open → validated. Clients use this to flip the badge live
// and remove the bubble from the active NOW feed without a refetch.
function broadcastChallengeValidated(channelId, challenge) {
  const room = rooms.get(channelId)
  if (!room) return
  const msg = JSON.stringify({ event: 'challenge_validated', channelId, challenge })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws.readyState === 1 /* OPEN */) { session.ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=challenge_validated target=city:${channelId} recipients=${recipients}/${room.size}`)
}

// Reverse - validated → open. Owner tapped the status pill to undo a mistake.
function broadcastChallengeUnvalidated(channelId, challenge) {
  const room = rooms.get(channelId)
  if (!room) return
  const msg = JSON.stringify({ event: 'challenge_unvalidated', channelId, challenge })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws.readyState === 1 /* OPEN */) { session.ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=challenge_unvalidated target=city:${channelId} recipients=${recipients}/${room.size}`)
}

// Challenge edited (validation_method / title / type / …). Clients viewing the
// challenge refresh fields + swap the pipeline live.
function broadcastChallengeUpdated(channelId, challenge) {
  const room = rooms.get(channelId)
  if (!room) return
  const msg = JSON.stringify({ event: 'challenge_updated', channelId, challenge })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws.readyState === 1 /* OPEN */) { session.ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=challenge_updated target=city:${channelId} recipients=${recipients}/${room.size}`)
}

// ── Message broadcast ───────────────────────────────────────────────────────────

// The one place that maps a PHP channelId to a room, shared by new messages,
// reactions, edits and deletes:
//   number or "city_N"  → city room
//   "world"             → the World room
//   any other string    → event / topic / challenge / challenge-thread room
//                         (independent rooms: a user can sit in one of each,
//                         auto-leave is per room type)
// Returns { room, target } - room is undefined when nobody is in it.
function resolveRoom(channelId) {
  if (typeof channelId === 'number') {
    return { room: rooms.get(channelId), target: `city:${channelId}` }
  }
  if (typeof channelId === 'string' && /^city_\d+$/.test(channelId)) {
    return { room: rooms.get(parseInt(channelId.slice(5), 10)), target: `city:${channelId.slice(5)}` }
  }
  if (channelId === 'world') {
    return { room: worldRoom, target: 'world' }
  }
  if (eventRooms.has(channelId))           return { room: eventRooms.get(channelId),           target: `event:${channelId}` }
  if (topicRooms.has(channelId))           return { room: topicRooms.get(channelId),           target: `topic:${channelId}` }
  if (challengeRooms.has(channelId))       return { room: challengeRooms.get(channelId),       target: `challenge:${channelId}` }
  if (challengeThreadRooms.has(channelId)) return { room: challengeThreadRooms.get(channelId), target: `challenge_thread:${channelId}` }
  return { room: undefined, target: `unknown:${channelId}` }
}

// Pushes a newMessage event to all connected clients in that room. City
// channelIds arrive as integers; the payload keeps the channelId PHP sent.
function broadcastNewMessage(channelId, message) {
  const { room, target } = resolveRoom(channelId)
  if (!room) return
  const msg = JSON.stringify({ event: 'newMessage', channelId, message })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws.readyState === 1 /* OPEN */) { session.ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=newMessage target=${target} recipients=${recipients}/${room.size}`)
}

// ── Reaction broadcast ──────────────────────────────────────────────────────────

// PHP sends channelId as "city_N" for city channels, "world" for World, the
// raw id for event / topic / challenge rooms. Pushes a reactionUpdate event so
// all room members see emoji counts instantly.
function broadcastReactionUpdate(channelId, messageId, reactions) {
  const { room, target } = resolveRoom(channelId)
  if (!room) return
  const msg = JSON.stringify({ event: 'reactionUpdate', channelId, messageId, reactions })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws.readyState === 1 /* OPEN */) { session.ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=reactionUpdate target=${target} recipients=${recipients}/${room.size}`)
}

function broadcastDmReactionUpdate(conversationId, messageId, reactions) {
  const room = dmRooms.get(conversationId)
  if (!room) return
  const msg = JSON.stringify({ event: 'dmReactionUpdate', conversationId, messageId, reactions })
  let recipients = 0
  for (const [, { ws }] of room) {
    if (ws.readyState === 1 /* OPEN */) { ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=dmReactionUpdate target=dm:${conversationId.slice(0, 8)} recipients=${recipients}/${room.size}`)
}

// ── Message edit / soft-delete broadcasts ────────────────────────────────────
// Rooms resolve like every other channel broadcast (resolveRoom), World and
// challenge rooms included. Clients listen for messageEdited / messageDeleted
// and patch the message in place (or render the tombstone) without a refetch.

function broadcastMessageEdited(channelId, messageId, content, editedAt) {
  const { room, target } = resolveRoom(channelId)
  if (!room) return
  const msg = JSON.stringify({ event: 'messageEdited', channelId, messageId, content, editedAt })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws.readyState === 1 /* OPEN */) { session.ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=messageEdited target=${target} msgId=${messageId} recipients=${recipients}/${room.size}`)
}

function broadcastMessageDeleted(channelId, messageId, deletedAt) {
  const { room, target } = resolveRoom(channelId)
  if (!room) return
  const msg = JSON.stringify({ event: 'messageDeleted', channelId, messageId, deletedAt })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws.readyState === 1 /* OPEN */) { session.ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=messageDeleted target=${target} msgId=${messageId} recipients=${recipients}/${room.size}`)
}

function broadcastDmMessageEdited(conversationId, messageId, content, editedAt) {
  const room = dmRooms.get(conversationId)
  if (!room) return
  const msg = JSON.stringify({ event: 'dmMessageEdited', conversationId, messageId, content, editedAt })
  let recipients = 0
  for (const [, { ws }] of room) {
    if (ws.readyState === 1 /* OPEN */) { ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=dmMessageEdited target=dm:${conversationId.slice(0, 8)} msgId=${messageId} recipients=${recipients}/${room.size}`)
}

function broadcastDmMessageDeleted(conversationId, messageId, deletedAt) {
  const room = dmRooms.get(conversationId)
  if (!room) return
  const msg = JSON.stringify({ event: 'dmMessageDeleted', conversationId, messageId, deletedAt })
  let recipients = 0
  for (const [, { ws }] of room) {
    if (ws.readyState === 1 /* OPEN */) { ws.send(msg); recipients++ }
  }
  console.log(`[WS][emit] event=dmMessageDeleted target=dm:${conversationId.slice(0, 8)} msgId=${messageId} recipients=${recipients}/${room.size}`)
}

// ── Reaction burst broadcast ────────────────────────────────────────────────────

const VALID_REACTION_TYPES = new Set(['heart', 'like', 'laugh', 'wow', 'fire'])

// Client → Server: { event: 'reaction', type, messageId, cityId, userId?, timestamp }
// Relays to every other session in the same city room (sender excluded). Purely visual.
function handleReactionBurst(ws, { type, messageId, cityId, timestamp }) {
  const userId = ws._auth?.u ?? null
  if (!messageId || !cityId || !VALID_REACTION_TYPES.has(type)) return
  const room = rooms.get(parseInt(cityId, 10))
  if (!room) return
  const payload = JSON.stringify({ event: 'reaction', type, messageId, userId: userId ?? null, timestamp: timestamp ?? Date.now() })
  let recipients = 0
  for (const session of room.values()) {
    if (session.ws !== ws && session.ws.readyState === 1 /* OPEN */) {
      session.ws.send(payload)
      recipients++
    }
  }
  console.log(`[WS][emit] event=reaction target=city:${cityId} recipients=${recipients}/${room.size}`)
}

httpServer.listen(PORT, '0.0.0.0', () => {
  console.log(`Hilads server listening on port ${PORT} (WS + HTTP broadcast)`)
  console.log(`INTERNAL_TOKEN=${INTERNAL_TOKEN ? 'set' : 'none'} ALLOWED_ORIGINS=${[...ALLOWED_ORIGINS].join(',')}`)

  // Self-ping every 5 minutes to prevent Render free-tier sleep (15 min inactivity threshold).
  // A local HTTP request to /health counts as activity and keeps the process warm.
  // Not under test (NODE_ENV=test): the test process starts and stops the server itself.
  if (process.env.NODE_ENV === 'test') return
  setInterval(() => {
    const req = httpGet(`http://localhost:${PORT}/health`, (res) => {
      console.log(`[keepalive] pinged /health → ${res.statusCode}`)
    })
    req.on('error', (err) => console.warn('[keepalive] ping failed:', err.message))
  }, 5 * 60 * 1000)
})
