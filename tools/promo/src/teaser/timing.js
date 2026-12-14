// Teaser timing (pure): scenes in seconds from the config, cuts on the beat, equal screen time per country.
//
// A montage scene shows the three countries one after another in the version's order, turned by the scene's
// `rotate` (0, 1, 2). Its beats are shared out in order, so with 5 beats the first two countries get 2 and the
// last one 1; the three montage scenes turn the order so each country gets the short shot once (2 + 2 + 1 each).
// A `split` scene keeps its last beat for the three side by side (its `split` slot). Every cut lands on a beat of
// `bpm` counted from 0; the scene's last shot runs to the scene's end.

export function beatFrames(bpm, fps) {
  return (fps * 60) / bpm;
}

/** The version's order turned by n: rotate(['a','b','c'], 1) = ['b','c','a']. */
export function rotate(order, n = 0) {
  const k = ((n % order.length) + order.length) % order.length;
  return [...order.slice(k), ...order.slice(0, k)];
}

/** Beats shared out among n shots, the first ones getting the extra: share(5, 3) = [2, 2, 1]. */
export function share(beats, n) {
  const base = Math.floor(beats / n);
  return Array.from({ length: n }, (_, i) => base + (i < beats - base * n ? 1 : 0));
}

/** A value that may be per language ({en: …, es: …}), resolved for one version's language. */
export function pick(v, lang) {
  return v && typeof v === 'object' && !Array.isArray(v) ? v[lang] ?? v.en : v;
}

/** Frames of each line of a scene: the scene shared out on beats, the last line to the scene's end. */
function lineTimes(from, to, n, beat) {
  const beats = Math.round((to - from) / beat);
  const counts = share(beats, n);
  let at = from;
  return counts.map((c, i) => {
    const start = at;
    at = i === n - 1 ? to : Math.round(start + c * beat);
    return { from: start, to: at };
  });
}

/**
 * The timeline of one version: [{kind, from, to, lines: [{text, from, to}], shots: [{country, slot, from, to}] |
 * panels: [{country, slot}], stickers: [frame…], …}], frames from 0. order = ['vietnam', 'japan', 'mexico'].
 */
export function timeline(config, order, fps = 30, lang = 'en') {
  const beat = beatFrames(config.bpm ?? 120, fps);
  return config.scenes.map((s) => {
    const from = Math.round(s.from * fps), to = Math.round(s.to * fps);
    const lines = (pick(s.lines, lang) ?? []).map((text, i, all) => ({ text, ...lineTimes(from, to, all.length, beat)[i] }));
    const scene = { ...s, from, to, lines, stamp: pick(s.stamp, lang), small: pick(s.small, lang) };
    if (s.kind === 'montage') {
      const beats = Math.round((to - from) / beat);
      const splitBeats = s.split ? 1 : 0;
      // `lead` (2026-12-15): the scene opens on its first beat with the three side by side (that slot), so the
      // video's first frame, its cover, points to no country.
      const leadBeats = s.lead ? 1 : 0;
      const counts = share(beats - splitBeats - leadBeats, order.length);
      const turned = rotate(order, s.rotate ?? 0);
      let at = from;
      const lead = s.lead ? [{ split: true, slot: s.lead, countries: order, from, to: (at = Math.round(from + beat)) }] : [];
      scene.shots = turned.map((country, i) => {
        const start = at;
        at = Math.round(start + counts[i] * beat);
        return { country, slot: s.slot, from: start, to: at };
      });
      if (s.split) scene.shots.push({ split: true, slot: s.split, countries: order, from: at, to });
      else scene.shots[scene.shots.length - 1].to = to;
      scene.shots.unshift(...lead);
      // A "?" on each country's shot (2026-12-12), a beat after it comes in.
      if (s.stickers) scene.shots.forEach((shot) => { if (!shot.split) shot.sticker = Math.round(shot.from + Math.min(beat, (shot.to - shot.from) / 3)); });
    } else if (s.kind === 'shots') {
      // Shots that belong to no country (someone taking a photo, a plane window): `use` = slots of config.extras.
      const counts = share(Math.round((to - from) / beat), s.use.length);
      let at = from;
      scene.shots = s.use.map((slot, i) => {
        const start = at;
        at = i === s.use.length - 1 ? to : Math.round(start + counts[i] * beat);
        return { country: '_', slot, from: start, to: at };
      });
    } else if (s.kind === 'sideBySide') {
      scene.panels = order.map((country) => ({ country, slot: s.slot }));
      // The "?" stickers land one per beat, from the scene's second beat.
      scene.stickers = order.map((_, i) => Math.round(from + (i + 1) * beat));
    } else if (s.kind === 'brand') {
      scene.stampAt = Math.round(from + 2 * beat);
    } else if (s.kind === 'bonus') {
      // The last card (2026-12-15): the first line from the start, the second joins it two beats later; both stay.
      scene.lines = scene.lines.map((l, i) => ({ ...l, from: i ? Math.round(from + 2 * beat) : from, to }));
    }
    return scene;
  });
}

/** Frames each country is on screen in a timeline (a split or side-by-side frame counts for every country in it). */
export function screenTime(scenes) {
  const t = {};
  const add = (c, n) => { t[c] = (t[c] ?? 0) + n; };
  for (const s of scenes) {
    for (const shot of s.shots ?? []) {
      if (shot.country === '_') continue;
      if (shot.split) shot.countries.forEach((c) => add(c, shot.to - shot.from));
      else add(shot.country, shot.to - shot.from);
    }
    for (const p of s.panels ?? []) add(p.country, s.to - s.from);
  }
  return t;
}

/** "Love taking *photos*?" → [{text: 'Love taking ', hi: false}, {text: 'photos', hi: true}, {text: '?', hi: false}]. */
export function highlightParts(text) {
  return String(text).split(/(\*[^*]+\*)/).filter(Boolean)
    .map((p) => (p.startsWith('*') && p.endsWith('*') ? { text: p.slice(1, -1), hi: true } : { text: p, hi: false }));
}
