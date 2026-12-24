import { api } from './client';

/** "Your next step" (2026-12-24): what the account has done of the three steps. */
export interface NextStepState {
  photo: boolean;
  profile: { photo: boolean; home: boolean; bio: boolean };
  invite: boolean;
}

export const fetchNextStep = () => api.get<NextStepState>('/me/next-step');
export const completeNextStep = (step: 1 | 2 | 3, fromCard: boolean) =>
  api.post<NextStepState>('/me/next-step', { step, fromCard });
