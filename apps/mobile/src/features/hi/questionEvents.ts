import { postHiQuestionEvent } from '@/api/hi';
import { track } from '@/services/analytics';

/**
 * The Hi question of the day (owner, 2026-12-23, after the Hi questions audit):
 * - seen: the question bar (Hi) or the question card (a city chat, the World chat) really on screen. Sent once per
 *   session and place; the server keeps the first of the day per player, day and place, and the analytics event
 *   (hi_question_seen) goes only then, with the question's day and city.
 * - started: the reply box opened on the question (hi_answer_started), every time, with where it was opened from
 *   (entry) and where (place); the server keeps one row per day, place and entry for Admin › Hi questions.
 * Fire and forget: nothing here may slow down or break the screen.
 */
export type QuestionPlace = 'hi_bar' | 'city_chat' | 'world_chat';
export type AnswerEntry = 'hi_bar' | 'question_card' | 'reply_menu' | 'link' | 'reply_card' | 'other';

const sentSeen = new Set<string>();

export function questionSeen(questionId: string | null | undefined, place: QuestionPlace, guestId?: string | null): void {
  if (!questionId) return;
  const key = `${questionId}:${place}`;
  if (sentSeen.has(key)) return;
  sentSeen.add(key);
  postHiQuestionEvent({ questionId, kind: 'seen', place }, guestId)
    .then(r => {
      if (r?.first) track('hi_question_seen', { place, day: r.day ?? null, city_id: r.cityId ?? null, city: r.city ?? null, country: r.country ?? null, question_id: questionId });
    })
    .catch(() => { sentSeen.delete(key); });
}

export function answerStarted(questionId: string | null | undefined, place: QuestionPlace, entry: AnswerEntry, guestId?: string | null): void {
  if (!questionId) return;
  postHiQuestionEvent({ questionId, kind: 'started', place, entry }, guestId)
    .then(r => track('hi_answer_started', { place, entry, first: !!r?.first, day: r?.day ?? null, city_id: r?.cityId ?? null, city: r?.city ?? null, country: r?.country ?? null, question_id: questionId }))
    .catch(() => track('hi_answer_started', { place, entry, question_id: questionId }));
}

/** "First day" on an answer: the account was created on the question's challenge day (signup_day from /me). */
export function isFirstDay(signupDay: string | null | undefined, questionDay: string | null | undefined): boolean | null {
  if (!signupDay || !questionDay) return null;
  return signupDay === questionDay;
}
