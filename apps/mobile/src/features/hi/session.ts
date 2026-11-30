/** Hi's view for this session (Chats or People): remembered until the app restarts (2026-11-30). */
export type HiView = 'chats' | 'people';
let last: HiView = 'chats';
export const lastHiView = (): HiView => last;
export const rememberHiView = (v: HiView): void => { last = v; };
