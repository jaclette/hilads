import { postHiQuestionEvent } from '../api'
import { track } from './analytics'

/**
 * The Hi question of the day (owner, 2026-12-23), as the app's features/hi/questionEvents.ts:
 * - seen: the question bar (Hi) or the question card (a city chat, World) really on screen; once per session and
 *   place here, the server keeps the first of the day per player, day and place, and hi_question_seen goes only then.
 * - started: the reply box opened on the question (hi_answer_started), with entry and place, every time.
 * Fire and forget.
 */
const sentSeen = new Set()

export function questionSeen(questionId, place, guestId) {
  if (!questionId) return
  const key = `${questionId}:${place}`
  if (sentSeen.has(key)) return
  sentSeen.add(key)
  postHiQuestionEvent({ questionId, kind: 'seen', place }, guestId)
    .then(r => {
      if (r?.first) track('hi_question_seen', { place, day: r.day ?? null, city_id: r.cityId ?? null, city: r.city ?? null, country: r.country ?? null, question_id: questionId, platform_surface: 'web' })
    })
    .catch(() => { sentSeen.delete(key) })
}

export function answerStarted(questionId, place, entry, guestId) {
  if (!questionId) return
  postHiQuestionEvent({ questionId, kind: 'started', place, entry }, guestId)
    .then(r => track('hi_answer_started', { place, entry, first: !!r?.first, day: r?.day ?? null, city_id: r?.cityId ?? null, city: r?.city ?? null, country: r?.country ?? null, question_id: questionId, platform_surface: 'web' }))
    .catch(() => track('hi_answer_started', { place, entry, question_id: questionId, platform_surface: 'web' }))
}

/** "First day" on an answer: the account was created on the question's challenge day. */
export const isFirstDay = (signupDay, questionDay) => (!signupDay || !questionDay ? null : signupDay === questionDay)

/** Calls back once when the element is at least half on screen. */
export function observeSeen(el, onSeen) {
  if (!el || typeof IntersectionObserver === 'undefined') { if (el) onSeen(); return () => {} }
  const io = new IntersectionObserver(entries => {
    if (entries.some(e => e.isIntersecting)) { io.disconnect(); onSeen() }
  }, { threshold: 0.5 })
  io.observe(el)
  return () => io.disconnect()
}
