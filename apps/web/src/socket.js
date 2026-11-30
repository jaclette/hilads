/**
 * Hilads WebSocket client
 *
 * Contract
 * --------
 * Client → Server  : joinRoom(cityId, sessionId, nickname, userId?)
 *                    leaveRoom(cityId, sessionId)
 *                    heartbeat(cityId, sessionId)
 *                    typingStart(cityId, sessionId, nickname)
 *                    typingStop(cityId, sessionId)
 *                    joinEvent(eventId, sessionId)
 *                    leaveEvent(eventId, sessionId)
 *                    joinTopic(topicId, sessionId)
 *                    leaveTopic(topicId, sessionId)
 *                    joinConversation(conversationId, userId)
 *                    leaveConversation(conversationId, userId)
 *                    joinUser(userId)                       - per-user channel
 *
 * Server → Client  : presenceSnapshot(cityId, users[{sessionId,nickname,userId?}], count)
 *                    userJoined(cityId, user)
 *                    userLeft(cityId, user)
 *                    onlineCountUpdated(cityId, count)
 *                    typingUsers(cityId, users[])
 *                    newMessage(channelId, message)
 *                    newConversationMessage(conversationId, message)
 *                    event_presence_update(eventId, count)
 *                    event_participants_update(eventId, count)
 *                    new_event(channelId, hiladsEvent)
 *                    newTopic(channelId, topic)
 *                    friendRequestReceived | friendRequestAccepted |
 *                      friendRequestDeclined | friendRequestCancelled  (per-user)
 *
 * Lifecycle events (synthetic - not from server):
 *                    connected   - fired after onopen + room replays
 *                    disconnected - fired on onclose
 *
 * on(event, handler) returns an unsubscribe function. Multiple handlers
 * can subscribe to the same event name simultaneously (Set-based dispatch),
 * mirroring native HiladsSocket behaviour.
 */

import { loadGuestKey } from './lib/guestKey'

const WS_URL = import.meta.env.VITE_WS_URL ?? 'ws://localhost:8081'
const API_BASE = (import.meta.env.VITE_API_URL ?? '') + '/api/v1'

// Security audit H1: the WS server trusts no id a client sends. Its identity comes from a ticket the API signs
// (POST /ws/ticket, with this browser's session cookie and guest key); a DM room needs a ticket for that conversation.
async function fetchTicket(body = {}) {
  try {
    const res = await fetch(`${API_BASE}/ws/ticket`, {
      method: 'POST', credentials: 'include', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body),
    })
    if (!res.ok) return null
    return (await res.json()).ticket ?? null
  } catch {
    return null
  }
}

// Joins that depend on who this is wait for the ticket (the replay after auth sends them).
const AUTH_GATED = new Set(['joinRoom', 'joinUser', 'joinConversation'])

console.log('[socket] WS_URL =', WS_URL)

export function createSocket() {
  let ws = null
  let reconnectTimer = null
  let reconnectMs = 2000   // used after rapid-retry window expires
  let rapidRetries = 0     // counts fast retries during cold-start window
  let destroyed = false

  // During a Render cold start (~30-50s) the server hasn't bound to the port
  // yet, so every attempt closes with 1006 in <100ms. Rather than letting the
  // exponential backoff climb to 15-30s (making the user wait long after the
  // server is actually up), we retry at a fixed 3s for the first
  // RAPID_RETRY_MAX attempts, then switch to normal backoff.
  const RAPID_RETRY_MAX = 15   // 15 × 3s = 45s fast window
  const RAPID_RETRY_MS  = 3000

  // Multi-handler dispatch: Map<eventName, Set<handler>>
  // Each on() call adds to the Set; the returned fn removes from it.
  const handlers = new Map()

  // Last join payloads - replayed on reconnect to restore room membership
  let pendingJoin             = null
  let pendingEventJoin        = null
  let pendingConversationJoin = null
  let pendingTopicJoin        = null
  let pendingWorldJoin        = null
  let pendingChallengeJoin    = null
  let pendingChallengeThreadJoin = null
  let pendingUserJoin         = null  // per-user channel for friend reqs etc.
  let authReady               = false // the socket sent its ticket (or the API had none to give)
  const watchedProofs = new Map()     // Daily photo id → views showing it (live comments)

  // ── Dispatch ────────────────────────────────────────────────────────────────

  function dispatch(event, data) {
    handlers.get(event)?.forEach(h => {
      try { h(data) } catch (err) { console.error('[socket] handler error:', event, err) }
    })
    // Wildcard - useful for debugging; mirrors native HiladsSocket
    if (event !== '*') handlers.get('*')?.forEach(h => {
      try { h(data) } catch {}
    })
  }

  // ── Connection ──────────────────────────────────────────────────────────────

  function connect() {
    if (destroyed) return
    console.log('[socket] connecting to', WS_URL)
    ws = new WebSocket(WS_URL)

    ws.onopen = () => {
      console.log('[socket] ✓ connected')
      reconnectMs = 2000  // reset backoff
      rapidRetries = 0    // reset cold-start counter

      // Authenticate first (security audit H1), then replay room joins so the server restores membership.
      const opened = ws
      authReady = false
      authenticate().finally(() => {
        if (ws !== opened || ws.readyState !== WebSocket.OPEN) return
        authReady = true
        if (pendingJoin)             send({ event: 'joinRoom',          ...pendingJoin, ...(loadGuestKey() ? { guestKey: loadGuestKey() } : {}) })
        if (pendingEventJoin)        send({ event: 'joinEvent',         ...pendingEventJoin })
        if (pendingConversationJoin) sendConversationJoin(pendingConversationJoin.conversationId)
        if (pendingTopicJoin)        send({ event: 'joinTopic',         ...pendingTopicJoin })
        if (pendingWorldJoin)        send({ event: 'joinWorld',         ...pendingWorldJoin })
        if (pendingChallengeJoin)    send({ event: 'joinChallenge',     ...pendingChallengeJoin })
        if (pendingUserJoin)         send({ event: 'joinUser',          ...pendingUserJoin })
        if (watchedProofs.size > 0)  send({ event: 'watchProofs', proofIds: [...watchedProofs.keys()] })

        // Notify subscribers - useful for catch-up fetches after a disconnect gap
        dispatch('connected', {})
      })
    }

    ws.onmessage = (e) => {
      let msg
      try { msg = JSON.parse(e.data) } catch { return }
      console.debug('[socket] ←', msg.event, msg)
      dispatch(msg.event, msg)
    }

    ws.onclose = (e) => {
      authReady = false
      dispatch('disconnected', { code: e.code })
      if (!destroyed) {
        let delay
        if (rapidRetries < RAPID_RETRY_MAX) {
          // Fast retry: server may be cold-starting (Render free tier).
          // Keep hammering every 3s so we connect quickly once it's up.
          rapidRetries++
          delay = RAPID_RETRY_MS
        } else {
          // Server appears persistently unavailable - back off normally.
          delay = reconnectMs
          reconnectMs = Math.min(reconnectMs * 1.5, 30_000)
        }
        console.warn(`[socket] closed (code=${e.code}). reconnecting in ${delay}ms… (retry ${rapidRetries}/${RAPID_RETRY_MAX})`)
        reconnectTimer = setTimeout(connect, delay)
      } else {
        console.warn(`[socket] closed (code=${e.code}). not reconnecting (destroyed)`)
      }
    }

    ws.onerror = (e) => {
      console.error('[socket] ✗ error - is the WS server running at', WS_URL, '?', e)
      ws.close()
    }
  }

  function send(data) {
    if (!authReady && AUTH_GATED.has(data.event)) return   // sent by the replay once authenticated
    if (ws?.readyState === WebSocket.OPEN) ws.send(JSON.stringify(data))
  }

  // Sends this socket's ticket: who it is, from the API (its session and guest key at this moment).
  async function authenticate() {
    const ticket = await fetchTicket()
    if (ticket && ws?.readyState === WebSocket.OPEN) ws.send(JSON.stringify({ event: 'auth', ticket }))
  }

  // A DM room: a ticket for this conversation (the API checks the participants), then the join.
  function sendConversationJoin(conversationId) {
    fetchTicket({ conversationId }).then((ticket) => {
      if (ticket && pendingConversationJoin?.conversationId === conversationId) send({ event: 'joinConversation', conversationId, ticket })
    })
  }

  // WS server stores city rooms with integer keys (Map<number, …>).
  // The API returns channelId as a string; sending a string joins a different
  // Map entry than the integer key, so web and native users would never see
  // each other. Coerce to int before every city-scoped send.
  function numericCityId(cityId) {
    const n = parseInt(cityId, 10)
    return isNaN(n) ? cityId : n
  }

  connect()

  return {
    /** True when the WebSocket connection is open. */
    get isConnected() {
      return ws?.readyState === WebSocket.OPEN
    },

    /** Join a city room. Replayed automatically on reconnect. */
    joinRoom(cityId, sessionId, nickname, userId = null, mode = null, guestId = null) {
      const cid = numericCityId(cityId)
      console.log('[socket] → joinRoom', { cityId: cid, sessionId, nickname, userId, mode })
      pendingJoin = { cityId: cid, sessionId, nickname, userId, mode, guestId }
      // guestKey: this guest's key (security audit C1); the WS server shows only its public id.
      // A new ticket first (security audit H1): a sign-in since the last one changes who this socket is.
      if (!authReady) return   // the replay after auth sends it
      authenticate().finally(() => {
        const key = loadGuestKey()
        send({ event: 'joinRoom', cityId: cid, sessionId, nickname, userId, ...(mode ? { mode } : {}), ...(guestId ? { guestId } : {}), ...(key ? { guestKey: key } : {}) })
      })
    },

    /** Leave a city room (e.g. before switching cities). */
    leaveRoom(cityId, sessionId) {
      const cid = numericCityId(cityId)
      console.log('[socket] → leaveRoom', { cityId: cid, sessionId })
      pendingJoin = null
      send({ event: 'leaveRoom', cityId: cid, sessionId })
    },

    /** Notify others that this user started typing. */
    typingStart(cityId, sessionId, nickname) {
      send({ event: 'typingStart', cityId: numericCityId(cityId), sessionId, nickname })
    },

    /** Notify others that this user stopped typing. */
    typingStop(cityId, sessionId) {
      send({ event: 'typingStop', cityId: numericCityId(cityId), sessionId })
    },

    /** Join an event room. Replayed automatically on reconnect. */
    joinEvent(eventId, sessionId) {
      console.log('[socket] → joinEvent', { eventId, sessionId })
      pendingEventJoin = { eventId, sessionId }
      send({ event: 'joinEvent', eventId, sessionId })
    },

    /** Leave an event room (e.g. back to city, or switching events). */
    leaveEvent(eventId, sessionId) {
      console.log('[socket] → leaveEvent', { eventId, sessionId })
      pendingEventJoin = null
      send({ event: 'leaveEvent', eventId, sessionId })
    },

    /** Join a topic (pulse) room. Replayed automatically on reconnect. */
    joinTopic(topicId, sessionId) {
      pendingTopicJoin = { topicId, sessionId }
      send({ event: 'joinTopic', topicId, sessionId })
    },

    /** Join the global World room. Additive (keeps the city room). Replayed on reconnect. */
    joinWorld(sessionId) {
      pendingWorldJoin = { sessionId }
      send({ event: 'joinWorld', sessionId })
    },

    /** Leave the World room. */
    leaveWorld(sessionId) {
      pendingWorldJoin = null
      send({ event: 'leaveWorld', sessionId })
    },

    /** Leave a topic room (e.g. on back navigation). */
    leaveTopic(topicId, sessionId) {
      pendingTopicJoin = null
      send({ event: 'leaveTopic', topicId, sessionId })
    },

    /** Join a challenge room. Replayed automatically on reconnect. */
    joinChallenge(challengeId, sessionId) {
      pendingChallengeJoin = { challengeId, sessionId }
      send({ event: 'joinChallenge', challengeId, sessionId })
    },

    /** Leave a challenge room. */
    leaveChallenge(challengeId, sessionId) {
      pendingChallengeJoin = null
      send({ event: 'leaveChallenge', challengeId, sessionId })
    },

    /** Join a per-acceptance thread channel (PR2). 1:1 between creator + acceptor. */
    joinChallengeThread(threadChannelId, sessionId) {
      pendingChallengeThreadJoin = { threadChannelId, sessionId }
      send({ event: 'joinChallengeThread', threadChannelId, sessionId })
    },

    leaveChallengeThread(threadChannelId, sessionId) {
      pendingChallengeThreadJoin = null
      send({ event: 'leaveChallengeThread', threadChannelId, sessionId })
    },

    /** Subscribe to real-time messages for a DM conversation. Replayed automatically on reconnect. */
    joinConversation(conversationId, userId) {
      pendingConversationJoin = { conversationId, userId }
      if (authReady) sendConversationJoin(conversationId)
    },

    /** Unsubscribe from a DM conversation room. */
    leaveConversation(conversationId, userId) {
      pendingConversationJoin = null
      send({ event: 'leaveConversation', conversationId, userId })
    },

    /**
     * Subscribe to the per-user WS channel - friend-request events, future
     * profile-view bursts, etc. Replayed on reconnect. Safe to call before
     * the socket is open: send() drops while closed and the pendingUserJoin
     * payload fires on the 'connected' replay.
     */
    joinUser(userId) {
      if (!userId) return
      pendingUserJoin = { userId }
      // A new ticket first: this user may have just signed in on this socket.
      if (authReady) authenticate().finally(() => send({ event: 'joinUser', userId }))
    },

    /**
     * Live comments of a Daily photo (event 'proofComment'). Refcounted: the
     * server hears once per photo, again after a reconnect. Returns the unwatch.
     */
    watchProof(proofId) {
      const n = watchedProofs.get(proofId) ?? 0
      watchedProofs.set(proofId, n + 1)
      if (n === 0) send({ event: 'watchProofs', proofIds: [proofId] })
      return () => {
        const left = (watchedProofs.get(proofId) ?? 1) - 1
        if (left > 0) { watchedProofs.set(proofId, left); return }
        watchedProofs.delete(proofId)
        send({ event: 'unwatchProofs', proofIds: [proofId] })
      }
    },

    /** Keep presence alive. Call when tab regains focus. */
    heartbeat(cityId, sessionId) {
      const cid = numericCityId(cityId)
      console.debug('[socket] → heartbeat', { cityId: cid, sessionId })
      send({ event: 'heartbeat', cityId: cid, sessionId })
    },

    /**
     * Subscribe to a server event. Returns an unsubscribe function.
     * Multiple handlers for the same event coexist (Set-based dispatch).
     * Special events: 'connected', 'disconnected' (lifecycle), '*' (all events).
     */
    on(event, handler) {
      if (!handlers.has(event)) handlers.set(event, new Set())
      handlers.get(event).add(handler)
      return () => handlers.get(event)?.delete(handler)
    },

    /**
     * Broadcast a reaction animation to everyone in the same city channel.
     * type: 'heart' | 'like' | 'laugh' | 'wow' | 'fire'
     * Purely visual - does not affect stored reaction counts.
     */
    sendReaction(type, messageId, cityId, userId) {
      send({
        event:     'reaction',
        type,
        messageId,
        cityId:    numericCityId(cityId),
        userId:    userId ?? null,
        timestamp: Date.now(),
      })
    },

    /** Close the connection and stop reconnecting. */
    disconnect() {
      destroyed = true
      clearTimeout(reconnectTimer)
      ws?.close()
    },
  }
}
