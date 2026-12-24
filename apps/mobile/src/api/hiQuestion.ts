import { api } from './client';

/** The Hi question, new format (2026-12-24, backend HiAnswers): the question screen's data. */
export type HiQKind = 'comparable' | 'tip';
export type HiReactionKind = 'same' | 'noway' | 'want';
export interface HiQChoice { key: string; label: Record<string, string>; sort: boolean }
export interface HiQAnswer {
  messageId: string; choice: string | null; content: string; nickname: string; username: string | null; userId: string | null;
  avatar: string | null; country: string | null; city: string | null; cityId: number;
  reactions?: Record<HiReactionKind, number>; myReaction?: HiReactionKind | null;
}
export interface HiQBoardLine { country: string; choice: string; n: number; total: number; sorted: boolean; index: number; mine: boolean }
export interface HiQSentencePart { country: string; choice: string; one: boolean }
export interface HiQScreen {
  question: { messageId: string; kind: HiQKind; text: string; questionI18n: Record<string, string>; choices: HiQChoice[]; date: string | null } | null;
  mine?: { messageId: string; choice: string | null; content: string; country: string | null; cityId: number } | null;
  countries?: number;
  teaserFrom?: number;
  react?: { ownCountryOnly: boolean; first: boolean; answers: HiQAnswer[] };
  board?: HiQBoardLine[] | null;
  sentence?: { low: HiQSentencePart; high: HiQSentencePart; mine: string | null } | null;
}

const gq = (guestId?: string | null) => (guestId ? `&guestId=${encodeURIComponent(guestId)}` : '');

export const fetchHiQuestion = (cityId: number, guestId?: string | null) =>
  api.get<HiQScreen>(`/hi/question?cityId=${cityId}${gq(guestId)}`);

export const postHiAnswer = (body: { cityId: number; questionId: string; choice?: string | null; words?: string; guestId: string; nickname: string; locale: string }) =>
  api.post<HiQScreen>('/hi/answer', body);

export const postHiReaction = (messageId: string, kind: HiReactionKind | null) =>
  api.post<{ reactions: Record<HiReactionKind, number>; myReaction: HiReactionKind | null }>(`/hi/answers/${messageId}/react`, { kind });

export const fetchHiAnswers = (country: string | null, guestId?: string | null) =>
  api.get<{ answers: HiQAnswer[] }>(`/hi/answers?${country ? `country=${country}` : ''}${gq(guestId)}`);

/** A quick answer's label in the reader's language. */
export function choiceLabel(c: HiQChoice | undefined | null, lang: string): string {
  if (!c) return '';
  return c.label[lang] ?? c.label[lang.split('-')[0]] ?? c.label.en ?? c.key;
}

/** The words of an answer (its chat text without the quick answer in front). */
export function answerWords(content: string): string {
  const i = content.indexOf(' · ');
  return i >= 0 ? content.slice(i + 3) : '';
}
