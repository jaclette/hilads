import { api } from './client';
import i18n from '@/i18n';

/** Player polls (2026-12-21; backend src/Polls.php): one poll at a time, pinned at the top of Hi World. */
export interface PollOption { key: string; label: string; icon: string | null }
export interface PollResults {
  total: number;
  countries: number;
  /** The voters' most common countries (ISO), up to three. */
  flags: string[];
  options: { key: string; votes: number; pct: number }[];
}
export interface Poll {
  id: number;
  question: string;
  options: PollOption[];
  myVote: string | null;
  /** The optional second question (its results are never shown). */
  followup: { question: string; options: PollOption[]; myAnswer: string | null } | null;
  /** Totals: only once I voted. */
  results: PollResults | null;
}

const lang = () => i18n.language || 'en';

export const fetchActivePoll = () => api.get<{ poll: Poll | null }>(`/polls/active?lang=${encodeURIComponent(lang())}`).then(r => r.poll);
export const votePoll = (id: number, option: string) => api.post<{ poll: Poll }>(`/polls/${id}/vote`, { option, lang: lang() }).then(r => r.poll);
export const answerPollFollowup = (id: number, option: string) => api.post<{ ok: true }>(`/polls/${id}/followup`, { option });
