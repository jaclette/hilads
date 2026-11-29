// "Different Worlds" where format (guess the place) timings (src/Where.jsx, worlds.mjs; DwWhere::videoSeconds): the
// clip plays from 0; the choices pop in from 0.5 s, 0.3 s apart; the 3, 2, 1 countdown (1 s each) ends on the reveal,
// as the clip ends (MIN_REVEAL at the earliest: a short clip holds its last frame); the right pill turns yellow; 0.6 s
// later the last frame darkens under the reveal card; 2.8 s after the reveal, the closing question and the mark until
// the end (AFTER_REVEAL 4.5 s after the reveal). With the clip's sound (keep_audio) and a track that ends before the
// video: when the silent tail would be over MAX_TAIL, the closing part is shortened (END_MIN at the least). Pure.

export const WHERE = { CHOICE_AT: 0.5, CHOICE_GAP: 0.3, COUNT: 3, MIN_REVEAL: 4.6, CARD_AFTER: 0.6, END_AFTER: 2.8, AFTER_REVEAL: 4.5,
                       MAX_TAIL: 1.5, END_MIN: 1.2 };

export function whereTiming(clipSeconds, choices = 3, audioSeconds = null) {
  const reveal = Math.max(WHERE.MIN_REVEAL, Number(clipSeconds) || 0);
  const end = reveal + WHERE.END_AFTER;
  let total = reveal + WHERE.AFTER_REVEAL;
  const audio = Number(audioSeconds) > 0 ? Number(audioSeconds) : null;
  if (audio !== null && total - audio > WHERE.MAX_TAIL) {
    total = Math.max(end + WHERE.END_MIN, audio + WHERE.MAX_TAIL);
  }
  // Whole frames (30 fps): the composition's length.
  total = Math.round(total * 30) / 30;
  return {
    choices: Array.from({ length: choices }, (_, i) => WHERE.CHOICE_AT + i * WHERE.CHOICE_GAP),
    countdown: reveal - WHERE.COUNT,
    reveal,
    card: reveal + WHERE.CARD_AFTER,
    end,
    total,
    tail: audio !== null ? Math.max(0, total - audio) : null,
  };
}
