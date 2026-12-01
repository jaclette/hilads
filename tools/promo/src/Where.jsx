// "Different Worlds by Hilads", where format (guess the place; Admin › Worlds, DwWhere): a silent 1080×1920 video.
// Our own clip plays full screen (cover); the hook at once at the top in the quiz bubble; the choices pop in as pills in
// the lower third (none highlighted); the quiz countdown 3, 2, 1 over the clip, ending as the clip ends; the reveal: the
// right pill turns brand yellow and grows, the others dim; the last frame held and darkened under the reveal card (flag,
// "City, Country", the reveal line); last, the closing question and the "Different Worlds by Hilads" mark (not the
// reaction's closing slide). Soft dark gradients keep the texts readable over a dark, busy scene. Texts stay clear of
// the apps' UI: the top 190 px, the bottom 320 px (SAFE_BOTTOM) and the right 140 px (C_RIGHT).
// Timeline: src/whereTiming.js. worlds.mjs renders the video and two PNGs: 01 the question (every choice in), 02 the reveal.

import { AbsoluteFill, Freeze, Img, OffthreadVideo, spring, staticFile, useCurrentFrame, useVideoConfig } from 'remotion';
import { CountdownDisc, QuizBubble, FONT, Q_FONT, TERRA, STICKER, INK, C_LEFT, C_RIGHT, SAFE_BOTTOM, measure, wrapWords, clamp01 } from './Reaction.jsx';
import { whereTiming } from './whereTiming.js';

const S = (sec) => Math.round(sec * 30);
const SAFE_TOP = 190;
const W = C_RIGHT - C_LEFT;
const MID = (C_LEFT + C_RIGHT) / 2;
const BALOO = `"${Q_FONT}", "${FONT}"`;
const CARD = '#FFF6E9';
const MUTED = '#8A6E5C';
const PILL_H = 112;
const PILL_GAP = 22;
const ROW_H = 104;       // choices_layout 'row': one row of compact pills
const ROW_GAP = 14;

const ACCENT_SCALE = 1.15;   // the accent words: brand yellow, slightly larger

/** Words of a text, each marked hot when inside the accent phrase (its first occurrence, case-insensitive). */
export function accentWords(text, accent) {
  const t = String(text ?? '').trim();
  const a = String(accent ?? '').trim();
  const at = a ? t.toLowerCase().indexOf(a.toLowerCase()) : -1;
  const out = [];
  let pos = 0;
  for (const word of t.split(/\s+/).filter(Boolean)) {
    const start = t.indexOf(word, pos);
    pos = start + word.length;
    const hot = at >= 0 && start >= at && pos <= at + a.length;
    out.push(hot ? { word, hot, scale: ACCENT_SCALE } : { word });
  }
  return out;
}

/** A line's width at px, its accent words at their scale. */
const lineWidth = (words, px) => words.reduce((w, x, i) => w + measure(x.word, px * (x.scale ?? 1), 800, Q_FONT) + (i ? measure(' ', px, 800, Q_FONT) : 0), 0);

/**
 * A text's lines in `width`: one line when it fits from `max` down to `oneMin` px; else two lines, broken just before the
 * accent phrase when there is one (it stays together: "Where is this / crazy bar? 🌍"), else wrapped; else three lines.
 */
export function accentLines(words, width, max, oneMin, min) {
  for (let px = max; px >= oneMin; px -= 2) if (lineWidth(words, px) <= width) return { px, lines: [words] };
  const first = words.findIndex((w) => w.hot);
  if (first > 0) {
    const parts = [words.slice(0, first), words.slice(first)];
    for (let px = max; px >= min; px -= 2) if (parts.every((p) => lineWidth(p, px) <= width)) return { px, lines: parts };
  }
  for (const n of [2, 3]) {
    for (let px = max; px >= min; px -= 2) {
      const ls = wrapWords(words, px, width, n, 800, Q_FONT);
      if (ls && ls.every((l) => lineWidth(l, px) <= width)) return { px, lines: ls };
    }
  }
  return { px: min, lines: [words] };
}

/** The hook's lines in the bubble (its accent words in yellow, slightly larger). */
function hookLines(text, accent) {
  const { px, lines } = accentLines(accentWords(text, accent), W - 2 * 44, 104, 72, 56);
  return lines.map((l) => ({ words: l, px, hot: false }));
}

/** The biggest size from max down to min where the text fits on one line of `width` (Baloo 2). */
function fit(text, max, min, width) {
  for (let px = max; px > min; px -= 1) if (measure(text, px, 800, Q_FONT) <= width) return px;
  return min;
}

/**
 * props: {hook, choices: [{label, correct}], reveal: {flag (file in public/flags or null), emoji, city, country},
 * revealLine, question (the closing question), hookAccent, questionAccent (their words in yellow), clip: {src, seconds} | null,
 * audioSeconds (with the clip's sound: its track's length, the video may end sooner)}.
 */
export function WhereVideo({ hook, hookAccent = null, choices = [], choicesLayout = 'stack', reveal = {}, revealLine = '', question = '', questionAccent = null, clip = null, audioSeconds = null }) {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const t = whereTiming(clip?.seconds ?? 0, choices.length, audioSeconds);
  const clipFrames = clip ? Math.max(1, Math.floor(clip.seconds * fps)) : 0;
  const pop = (at, config = { damping: 9, stiffness: 240, mass: 0.55 }) => spring({ frame: frame - S(at), fps, config });
  const revealed = clamp01((frame - S(t.reveal)) / 8);
  const card = frame >= S(t.card) ? pop(t.card, { damping: 10, stiffness: 200, mass: 0.7 }) : 0;
  const end = frame >= S(t.end) ? clamp01((frame - S(t.end)) / 8) : 0;
  // The darkening: none during the clip, then the held last frame under the card, darker for the closing question.
  const dark = 0.62 * clamp01((frame - S(t.card)) / 8) + 0.18 * end;

  // The countdown: 3, 2, 1 from t.countdown, 1 s each.
  const step = Math.floor((frame - S(t.countdown)) / S(1));
  const n = 3 - step;
  const numPop = spring({ frame: frame - S(t.countdown) - step * S(1), fps, config: { damping: 7, stiffness: 320, mass: 0.45 } });
  const counting = frame >= S(t.countdown) && n >= 1 && n <= 3;

  const lines = hookLines(hook, hookAccent);
  const hookPop = spring({ frame, fps, config: { damping: 9, stiffness: 260, mass: 0.5 } });
  const hookOut = clamp01((frame - S(t.card)) / 6);

  // The pills: bottom-aligned above the apps' caption, the same font size for all (the longest fits). choices_layout
  // 'row' (2026-12-01): one row of compact pills as low as the safe area allows, so a busy middle (the action) stays clear.
  const row = choicesLayout === 'row';
  const rowW = (W - (choices.length - 1) * ROW_GAP) / Math.max(1, choices.length);
  const pillsTop = row ? SAFE_BOTTOM - 40 - ROW_H : SAFE_BOTTOM - 40 - choices.length * (PILL_H + PILL_GAP) + PILL_GAP;
  const labelPx = row
    ? Math.min(...choices.map((c, i) => fit(`${String.fromCharCode(65 + i)}) ${c.label}`, 48, 30, rowW - 2 * 18)))
    : Math.min(...choices.map((c, i) => fit(`${String.fromCharCode(65 + i)}) ${c.label}`, 60, 36, W - 2 * 48 - 40)));
  // The countdown: between the hook and the pills; with the row (the action in the middle), right under the hook.
  const countTop = row ? SAFE_TOP + 420 : (SAFE_TOP + pillsTop) / 2 + 40;

  // The reveal card's place line: as big as fits on one line, else two lines.
  const place = `${reveal.city ?? ''}, ${reveal.country ?? ''}`;
  const cardW = W - 40;
  const placePx = fit(place, 104, 64, cardW - 2 * 56);

  return (
    <AbsoluteFill style={{ background: '#000', fontFamily: FONT, overflow: 'hidden' }}>
      {clip && (frame < clipFrames
        ? <OffthreadVideo src={staticFile(clip.src)} muted style={{ width: '100%', height: '100%', objectFit: 'cover' }} />
        : <Freeze frame={clipFrames - 1}><OffthreadVideo src={staticFile(clip.src)} muted style={{ width: '100%', height: '100%', objectFit: 'cover' }} /></Freeze>)}
      {/* Soft gradients behind the hook and the pills (dark, busy scenes), then the darkening under the card. */}
      <AbsoluteFill style={{ background: 'linear-gradient(to bottom, rgba(0,0,0,0.62) 0px, rgba(0,0,0,0.35) 420px, rgba(0,0,0,0) 680px)' }} />
      <AbsoluteFill style={{ background: 'linear-gradient(to top, rgba(0,0,0,0.7) 0px, rgba(0,0,0,0.5) 520px, rgba(0,0,0,0) 900px)' }} />
      <AbsoluteFill style={{ background: `rgba(0,0,0,${dark})` }} />

      {/* The hook, at once, at the top. */}
      <div style={{ position: 'absolute', left: C_LEFT, top: SAFE_TOP + 20, width: W, display: 'flex', justifyContent: 'center',
                    transform: `scale(${(0.85 + 0.15 * hookPop) * (1 - 0.3 * hookOut)})`, opacity: 1 - hookOut, transformOrigin: 'center top' }}>
        <QuizBubble lines={lines} width={W} />
      </div>

      {/* The countdown, over the clip, between the hook and the pills. */}
      {counting && (
        <div style={{ position: 'absolute', left: MID - 100, top: countTop, width: 200, height: 200 }}>
          <CountdownDisc n={n} pop={numPop} size={200} />
        </div>
      )}

      {/* The choices: pop in one after the other; at the reveal the right one turns yellow and grows, the others dim. */}
      <div style={{ position: 'absolute', left: C_LEFT, top: pillsTop, width: W, opacity: 1 - end,
                    ...(row ? { display: 'flex', gap: ROW_GAP } : {}) }}>
        {row && choices.map((c, i) => {
          const p = pop(t.choices[i]);
          const right = !!c.correct;
          const scale = (0.6 + 0.4 * p) * (right ? 1 + 0.1 * revealed : 1 - 0.06 * revealed);
          return (
            <div key={i} style={{ width: rowW, height: ROW_H, display: 'flex', alignItems: 'center', justifyContent: 'center', borderRadius: ROW_H / 2,
                                  padding: '8px 18px 0', boxSizing: 'border-box',
                                  background: right ? mixWhite(revealed) : 'rgba(255,255,255,0.94)',
                                  boxShadow: right && revealed ? `0 10px 0 rgba(201,148,15,${revealed})` : '0 8px 0 rgba(0,0,0,0.28)',
                                  opacity: frame < S(t.choices[i]) ? 0 : (right ? 1 : 1 - 0.6 * revealed) * clamp01(p * 2),
                                  transform: `translateY(${(1 - p) * 40}px) scale(${scale})`, transformOrigin: 'center center' }}>
              <span style={{ fontFamily: BALOO, fontWeight: 800, fontSize: labelPx, color: INK, whiteSpace: 'nowrap', lineHeight: 1 }}>
                <span style={{ color: right && revealed ? INK : TERRA }}>{String.fromCharCode(65 + i)})</span> {c.label}
              </span>
            </div>
          );
        })}
        {!row && choices.map((c, i) => {
          const p = pop(t.choices[i]);
          const right = !!c.correct;
          const scale = (0.6 + 0.4 * p) * (right ? 1 + 0.08 * revealed : 1 - 0.04 * revealed);
          return (
            <div key={i} style={{ height: PILL_H, marginBottom: PILL_GAP, display: 'flex', alignItems: 'center', borderRadius: PILL_H / 2,
                                  padding: '10px 48px 0', boxSizing: 'border-box', width: right ? W : W - 40 * revealed,
                                  background: right ? mixWhite(revealed) : 'rgba(255,255,255,0.94)',
                                  boxShadow: right && revealed ? `0 10px 0 rgba(201,148,15,${revealed})` : '0 8px 0 rgba(0,0,0,0.28)',
                                  opacity: frame < S(t.choices[i]) ? 0 : (right ? 1 : 1 - 0.6 * revealed) * clamp01(p * 2),
                                  transform: `translateX(${(1 - p) * -60}px) scale(${scale})`, transformOrigin: 'left center' }}>
              <span style={{ fontFamily: BALOO, fontWeight: 800, fontSize: labelPx, color: INK, whiteSpace: 'nowrap', lineHeight: 1 }}>
                <span style={{ color: right && revealed ? INK : TERRA }}>{String.fromCharCode(65 + i)})</span> {c.label}
              </span>
            </div>
          );
        })}
      </div>

      {/* The reveal card over the held, darkened last frame. */}
      {frame >= S(t.card) && (
        <div style={{ position: 'absolute', left: C_LEFT + 20, top: SAFE_TOP + 330, width: cardW, background: CARD, borderRadius: 56,
                      padding: '56px 56px 48px', boxSizing: 'border-box', textAlign: 'center', boxShadow: '0 18px 50px rgba(0,0,0,0.45)',
                      transform: `scale(${(0.5 + 0.5 * card) * (1 - 0.25 * end)}) rotate(${(1 - card) * -6}deg)`, opacity: clamp01(card * 2) * (1 - end) }}>
          {reveal.flag
            ? <Img src={staticFile(reveal.flag)} style={{ width: 150, height: 150 }} />
            : <div style={{ fontSize: 130, lineHeight: 1 }}>{reveal.emoji}</div>}
          <div style={{ marginTop: 18, fontFamily: BALOO, fontWeight: 800, fontSize: placePx, lineHeight: 1.05, color: INK, paddingTop: placePx * 0.08,
                        whiteSpace: placePx > 64 ? 'nowrap' : 'normal' }}>{place}</div>
          {revealLine && <div style={{ marginTop: 22, fontWeight: 700, fontSize: 48, lineHeight: 1.2, color: MUTED }}>{revealLine}</div>}
        </div>
      )}

      {/* The closing question and the mark: the last seconds. */}
      {frame >= S(t.end) && <Closing question={question} accent={questionAccent} from={S(t.end)} />}
    </AbsoluteFill>
  );
}

/** The right pill's background, from white to the brand yellow. */
function mixWhite(x) {
  const to = [0xFF, 0xC9, 0x3C];
  return `rgb(${to.map((c) => Math.round(255 + (c - 255) * x)).join(',')})`;
}

/** The closing question big in white (its accent in yellow), the logo, DIFFERENT WORLDS by Hilads and hilads.live under it, centered in the safe area. */
function Closing({ question, accent = null, from }) {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const q = spring({ frame: frame - from - 2, fps, config: { damping: 8, stiffness: 180, mass: 0.7 } });
  const mark = spring({ frame: frame - from - 10, fps, config: { damping: 10, stiffness: 200, mass: 0.6 } });
  // One line first, else broken before the accent words (in yellow, slightly larger).
  const { px, lines: ls } = accentLines(accentWords(question, accent), W, 116, 84, 64);
  return (
    <div style={{ position: 'absolute', left: C_LEFT, top: SAFE_TOP, width: W, height: SAFE_BOTTOM - SAFE_TOP, display: 'flex', flexDirection: 'column',
                  alignItems: 'center', justifyContent: 'center' }}>
      <div style={{ transform: `scale(${0.6 + 0.4 * q}) rotate(-2deg)`, opacity: clamp01(q * 2), textAlign: 'center' }}>
        {ls.map((l, i) => (
          <div key={i} style={{ fontFamily: BALOO, fontWeight: 800, fontSize: px, lineHeight: 1.02, color: '#fff', whiteSpace: 'nowrap', paddingTop: px * 0.08,
                                textShadow: '0 6px 24px rgba(0,0,0,0.5)' }}>
            {l.map((w, j) => <span key={j}>{j ? ' ' : ''}<span style={w.hot ? { color: STICKER, fontSize: Math.round(px * w.scale) } : undefined}>{w.word}</span></span>)}
          </div>
        ))}
      </div>
      <div style={{ marginTop: 80, display: 'flex', flexDirection: 'column', alignItems: 'center', opacity: clamp01(mark * 2), transform: `scale(${0.7 + 0.3 * mark})` }}>
        <Img src={staticFile('logo.svg')} style={{ width: 112, height: 112 }} />
        <div style={{ marginTop: 14, fontSize: 30, letterSpacing: 3, fontWeight: 800, color: STICKER }}>
          DIFFERENT WORLDS <span style={{ letterSpacing: 0, fontWeight: 600, color: '#fff' }}>by Hilads</span>
        </div>
        {/* The site, plain and small: the comment prompt stays the only call to action. */}
        <div style={{ marginTop: 12, fontSize: 28, fontWeight: 600, color: '#fff', opacity: 0.6 }}>hilads.live</div>
      </div>
    </div>
  );
}
