// "Different Worlds by Hilads", moment format (Admin › Worlds, DwMoment): one short clip of our own, full screen (cover),
// timed captions shown one at a time in the hook's bubble at the top; at freeze.at the picture holds that frame and
// punches in quickly on its subject (a pre-upscaled still, so the zoom stays as sharp as the footage allows); the
// freeze texts then follow one another in the same bubble (never together), the last one with the "Different Worlds
// by Hilads" mark and hilads.live under it, on the frozen frame (no separate end card). The accent words of any text
// are brand yellow, slightly larger (the where format's rule). A soft dark gradient at the top keeps the texts readable;
// texts stay clear of the apps' UI (the top 190 px, the right 140 px). Timeline: src/momentTiming.js.

import { AbsoluteFill, Easing, Img, OffthreadVideo, interpolate, spring, staticFile, useCurrentFrame, useVideoConfig } from 'remotion';
import { QuizBubble, FONT, STICKER, C_LEFT, C_RIGHT, clamp01 } from './Reaction.jsx';
import { accentLines, accentWords } from './Where.jsx';
import { MOMENT, momentTiming } from './momentTiming.js';

const S = (sec) => Math.round(sec * 30);
const SAFE_TOP = 190;
const W = C_RIGHT - C_LEFT;
const VW = 1080, VH = 1920;

/**
 * accentWords (Where.jsx), tolerant of punctuation: a word whose letters end inside the accent phrase is hot even with a
 * mark after it ("Different worlds" in "Same human. Different worlds." turns both words yellow, the full stop with them).
 */
function momentWords(text, accent) {
  const words = accentWords(text, accent);
  const t = String(text ?? '').trim(), a = String(accent ?? '').trim();
  const at = a ? t.toLowerCase().indexOf(a.toLowerCase()) : -1;
  if (at < 0) return words;
  let pos = 0;
  return words.map((w) => {
    const start = t.indexOf(w.word, pos);
    pos = start + w.word.length;
    const core = w.word.replace(/[.,!?;:…»"')\]]+$/u, '').length;
    return !w.hot && start >= at && start + core <= at + a.length && core > 0 ? { ...w, hot: true, scale: 1.15 } : w;
  });
}

/** A text's lines in the bubble (its accent words in yellow, slightly larger): the where hook's sizes. */
const bubbleLines = (text, accent) => {
  const { px, lines } = accentLines(momentWords(text, accent), W - 2 * 44, 104, 72, 56);
  return lines.map((l) => ({ words: l, px, hot: false }));
};

/** A bubble that pops in at `from` and out at `to` (seconds), at the top. */
function TimedBubble({ text, accent, from, to, last = false, children = null }) {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  if (frame < S(from) || (!last && frame >= S(to))) return null;
  const pop = spring({ frame: frame - S(from), fps, config: { damping: 9, stiffness: 260, mass: 0.5 } });
  const out = last ? 0 : clamp01((frame - (S(to) - S(MOMENT.POP_OUT))) / S(MOMENT.POP_OUT));
  return (
    <div style={{ position: 'absolute', left: C_LEFT, top: SAFE_TOP + 20, width: W, display: 'flex', flexDirection: 'column', alignItems: 'center' }}>
      <div style={{ transform: `scale(${(0.85 + 0.15 * pop) * (1 - 0.25 * out)})`, opacity: clamp01(pop * 2) * (1 - out), transformOrigin: 'center top' }}>
        <QuizBubble lines={bubbleLines(text, accent)} width={W} />
      </div>
      {children}
    </div>
  );
}

/** The mark under the last text: the logo, DIFFERENT WORLDS by Hilads, hilads.live (small: the comment prompt stays the call to action). */
function Mark({ from }) {
  const frame = useCurrentFrame();
  const { fps } = useVideoConfig();
  const m = spring({ frame: frame - S(from), fps, config: { damping: 10, stiffness: 200, mass: 0.6 } });
  if (frame < S(from)) return null;
  return (
    <div style={{ marginTop: 74, display: 'flex', flexDirection: 'column', alignItems: 'center', opacity: clamp01(m * 2), transform: `scale(${0.7 + 0.3 * m})`,
                  filter: 'drop-shadow(0 4px 14px rgba(0,0,0,0.55))' }}>
      <Img src={staticFile('logo.svg')} style={{ width: 92, height: 92 }} />
      <div style={{ marginTop: 12, fontFamily: FONT, fontSize: 30, letterSpacing: 3, fontWeight: 800, color: STICKER }}>
        DIFFERENT WORLDS <span style={{ letterSpacing: 0, fontWeight: 600, color: '#fff' }}>by Hilads</span>
      </div>
      <div style={{ marginTop: 10, fontFamily: FONT, fontSize: 28, fontWeight: 600, color: '#fff', opacity: 0.75 }}>hilads.live</div>
    </div>
  );
}

/**
 * props: {clip: {src, seconds}, still: the freeze frame (public path, the clip's frame at freeze.at, upscaled),
 * captions: [{text, accent, from, to}], freeze: {at, zoom: {x, y, scale, target_y?}, texts: [{text, accent, seconds}]}}.
 * zoom x, y: the subject's point as fractions of the frame; scale: 1 = no zoom; target_y: where that point ends on the
 * screen (fraction of the height, default 0.5).
 */
export function MomentVideo({ clip = null, still = null, captions = [], freeze = {} }) {
  const frame = useCurrentFrame();
  const t = momentTiming({ captions, freeze });
  const frozen = frame >= S(t.freezeAt);

  // The punch-in: the visible window's center moves from the frame's center to the subject while the scale grows (ease out).
  const z = freeze.zoom ?? {};
  const Z = Math.max(1, Number(z.scale) || 1);
  const e = interpolate(frame, [S(t.freezeAt), S(t.zoomEnd)], [0, 1], { extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: Easing.out(Easing.cubic) });
  const s = 1 + (Z - 1) * e;
  const P = { x: (Number(z.x) || 0.5) * VW, y: (Number(z.y) || 0.5) * VH };
  const C = { x: VW / 2, y: (Number(z.target_y) || 0.5) * VH };
  const V = { x: VW / 2 + (P.x - VW / 2) * e, y: VH / 2 + (P.y - VH / 2) * e };   // the image point shown at C
  const Cs = { x: VW / 2 + (C.x - VW / 2) * e, y: VH / 2 + (C.y - VH / 2) * e };
  const tx = Cs.x - s * V.x, ty = Cs.y - s * V.y;

  const last = (freeze.texts ?? []).length - 1;
  return (
    <AbsoluteFill style={{ background: '#000', fontFamily: FONT, overflow: 'hidden' }}>
      {clip && !frozen && <OffthreadVideo src={staticFile(clip.src)} muted style={{ width: '100%', height: '100%', objectFit: 'cover' }} />}
      {frozen && still && (
        <Img src={staticFile(still)} style={{ position: 'absolute', left: 0, top: 0, width: VW, height: VH, objectFit: 'cover',
                                             transformOrigin: '0 0', transform: `translate(${tx}px, ${ty}px) scale(${s})` }} />
      )}
      {/* A soft gradient behind the texts at the top (dark, busy scenes). */}
      <AbsoluteFill style={{ background: 'linear-gradient(to bottom, rgba(0,0,0,0.62) 0px, rgba(0,0,0,0.35) 420px, rgba(0,0,0,0) 680px)' }} />

      {/* A caption running up to the freeze stays through the punch-in, until the first freeze text takes its place. */}
      {captions.map((c, i) => (
        <TimedBubble key={`c${i}`} text={c.text} accent={c.accent ?? null} from={t.captions[i].from}
          to={t.captions[i].to >= t.freezeAt && t.freezeTexts.length ? t.freezeTexts[0].from : t.captions[i].to} />
      ))}
      {(freeze.texts ?? []).map((x, i) => (
        <TimedBubble key={`f${i}`} text={x.text} accent={x.accent ?? null} from={t.freezeTexts[i].from} to={t.freezeTexts[i].to} last={i === last}>
          {i === last && <Mark from={t.mark} />}
        </TimedBubble>
      ))}
    </AbsoluteFill>
  );
}
