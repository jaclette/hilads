/** Hi's view for this session (Chats or People): remembered until the app restarts (2026-11-30). */
export type HiView = 'chats' | 'people';
let last: HiView = 'chats';
export const lastHiView = (): HiView => last;
export const rememberHiView = (v: HiView): void => { last = v; };

/** The question card shown last (my city or World), remembered for the session; my city first (2026-12-01). */
let lastCard: 'city' | 'world' = 'city';
export const lastHiCard = (): 'city' | 'world' => lastCard;
export const rememberHiCard = (k: 'city' | 'world'): void => { lastCard = k; };
