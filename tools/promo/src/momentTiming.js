// "Different Worlds" moment format (one short clip of our own, src/Moment.jsx, worlds.mjs; DwMoment::videoSeconds):
// the clip plays from 0 with its captions, one at a time, each on screen from `from` to `to` (never past the freeze);
// at freeze.at the picture holds that frame and punches in on its subject (freeze.zoom: the point x, y as fractions
// of the frame, the scale; ZOOM_SECONDS), then the freeze texts follow one another (never together), each for its
// `seconds`; the "Different Worlds by Hilads" mark and hilads.live appear under the last one. The video ends with the
// last freeze text. Pure.

export const MOMENT = { ZOOM_SECONDS: 0.35, TEXT_AFTER_FREEZE: 0.2, TEXT_IN: 0.12, POP_OUT: 0.12, MARK_AFTER: 0.35 };

export function momentTiming(content) {
  const freezeAt = Math.max(0.2, Number(content?.freeze?.at) || 0);
  const texts = (content?.freeze?.texts ?? []).map((t) => Math.max(0.6, Number(t.seconds) || 1.5));
  let at = freezeAt;
  const freezeTexts = texts.map((sec, i) => {
    // The first one lands as the zoom settles (TEXT_AFTER_FREEZE: the ease-out has done most of it); the others start
    // when the one before them ends.
    const from = i === 0 ? freezeAt + Math.min(MOMENT.TEXT_AFTER_FREEZE, sec / 2) : at;
    const to = at + sec;
    at = to;
    return { from, to };
  });
  const captions = (content?.captions ?? []).map((c) => ({ from: Math.max(0, Number(c.from) || 0), to: Math.min(freezeAt, Number(c.to) || freezeAt) }))
    .map((c) => ({ ...c, to: Math.max(c.from, c.to) }));
  // Whole frames (30 fps): the composition's length.
  const total = Math.round(at * 30) / 30;
  return { freezeAt, zoomEnd: freezeAt + MOMENT.ZOOM_SECONDS, captions, freezeTexts, mark: freezeTexts.length ? freezeTexts[freezeTexts.length - 1].from + MOMENT.MARK_AFTER : total, total };
}
