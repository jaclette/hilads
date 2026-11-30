// A short product demo for Reddit (r/SideProject), 1080×1350, silent: real screens of the web app
// (captured with Playwright, see reddit.mjs) inside a phone frame on the cream background, a short caption
// above the phone per step, the small logo in a corner, then an end card. Standalone: nothing here is shared
// with the daily promo or the Different Worlds compositions.
//
// Props: { steps: [{ caption, shots: [{ src, frames, move: 'swipe' | 'fade' | 'scroll', blur: [[x, y, w, h], …] }] }] }
// src is a screenshot in the public dir (393×852 CSS px at 3×); blur rects are in CSS px of that screen.
// A 'scroll' shot is a tall screenshot panned from its top to its bottom over the shot.

import { AbsoluteFill, Easing, Img, Sequence, interpolate, staticFile, useCurrentFrame } from 'remotion';
import { loadFont } from './fonts.jsx';

const CREAM = '#FBF5EE';
const INK = '#2A1C13';
const TERRACOTTA = '#C24A38';
const FONT = 'Be Vietnam Pro';

for (const [file, weight] of [['Medium', '500'], ['Bold', '700'], ['ExtraBold', '800']]) {
  loadFont({ family: FONT, url: staticFile(`fonts/BeVietnamPro-${file}.ttf`), weight });
}

export const DEMO_FPS = 30;
const MOVE = 12;          // frames of a move between two shots of a step
const STEP_FADE = 10;     // frames of the cross-fade between steps
export const END_FRAMES = 75;

// The phone: the screen is 393×852 CSS px, drawn at SCALE.
const SCREEN_W = 393, SCREEN_H = 852, SCALE = 1.25;
const W = SCREEN_W * SCALE, H = SCREEN_H * SCALE, BEZEL = 14, RADIUS = 58;

export function demoFrames(steps) {
  return steps.reduce((t, s) => t + stepFrames(s), 0) + END_FRAMES;
}
const stepFrames = s => s.shots.reduce((t, sh) => t + sh.frames, 0);

const ease = Easing.bezier(0.33, 0, 0.2, 1);

function Blur({ rects }) {
  return (rects ?? []).map(([x, y, w, h], i) => (
    // Feathered edges: the blur fades out instead of ending on a hard box.
    <div key={i} style={{ position: 'absolute', left: x - 8, top: y - 8, width: w + 16, height: h + 16,
                          backdropFilter: 'blur(9px)', WebkitBackdropFilter: 'blur(9px)',
                          WebkitMaskImage: 'radial-gradient(closest-side, #000 72%, transparent 100%)', maskImage: 'radial-gradient(closest-side, #000 72%, transparent 100%)' }} />
  ));
}

/** One screenshot on the 393×852 screen; a 'scroll' shot pans its tall image. */
function Shot({ shot, local }) {
  if (shot.move === 'scroll') {
    const tall = shot.height ?? SCREEN_H;
    const y = interpolate(local, [8, shot.frames - 8], [0, -(tall - SCREEN_H)], { extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: ease });
    // The app's header and tab bar stay put while the list scrolls: strips of the normal shot (shot.base) on top.
    const [pinTop, pinBottom] = shot.pin ?? [0, 0];
    const strip = (top, height) => (
      <div style={{ position: 'absolute', left: 0, top, width: SCREEN_W, height, overflow: 'hidden' }}>
        <Img src={staticFile(shot.base)} style={{ position: 'absolute', left: 0, top: -top, width: SCREEN_W, height: SCREEN_H }} />
      </div>
    );
    return (
      <div style={{ position: 'absolute', inset: 0, overflow: 'hidden' }}>
        <div style={{ position: 'absolute', left: 0, top: y, width: SCREEN_W, height: tall }}>
          <Img src={staticFile(shot.src)} style={{ width: SCREEN_W, height: tall, display: 'block' }} />
          <Blur rects={shot.blur} />
        </div>
        {shot.base && pinTop > 0 && strip(0, pinTop)}
        {shot.base && pinBottom > 0 && strip(SCREEN_H - pinBottom, pinBottom)}
      </div>
    );
  }
  return (
    <>
      <Img src={staticFile(shot.src)} style={{ position: 'absolute', inset: 0, width: SCREEN_W, height: SCREEN_H }} />
      <Blur rects={shot.blur} />
    </>
  );
}

/** A step's shots in turn: each next shot swipes in from the right or fades in over the last MOVE frames. */
function Screen({ shots }) {
  const frame = useCurrentFrame();
  let at = 0;
  const layers = [];
  shots.forEach((shot, i) => {
    const start = at, end = at + shot.frames;
    at = end;
    const next = shots[i + 1];
    // Shown from its move in to the next shot's arrival; the last one holds to the step's end.
    if (frame < start - (i > 0 ? MOVE : 0) || (next && frame >= end)) return;
    let x = 0, opacity = 1;
    // Coming in (over the previous shot's last MOVE frames).
    if (i > 0 && frame < start) {
      const p = interpolate(frame, [start - MOVE, start], [0, 1], { easing: ease });
      if (shot.move === 'swipe') x = (1 - p) * SCREEN_W; else opacity = p;
    }
    // Going out (as the next one swipes in).
    if (next && frame >= end - MOVE && next.move === 'swipe') {
      const p = interpolate(frame, [end - MOVE, end], [0, 1], { easing: ease });
      x = -p * SCREEN_W;
    }
    layers.push(
      <div key={i} style={{ position: 'absolute', inset: 0, transform: `translateX(${x}px)`, opacity }}>
        <Shot shot={shot} local={frame - start} />
      </div>
    );
  });
  return layers;
}

function Phone({ shots }) {
  return (
    <div style={{ position: 'absolute', left: (1080 - W) / 2 - BEZEL, top: 1350 - H - BEZEL * 2 - 52, width: W + BEZEL * 2, height: H + BEZEL * 2,
                  borderRadius: RADIUS + BEZEL, background: '#17110D', padding: BEZEL,
                  boxShadow: '0 40px 80px rgba(42,28,19,0.22), 0 8px 20px rgba(42,28,19,0.12), inset 0 0 0 2px #3A2D25' }}>
      <div style={{ position: 'relative', width: W, height: H, borderRadius: RADIUS, overflow: 'hidden', background: CREAM }}>
        <div style={{ position: 'absolute', left: 0, top: 0, width: SCREEN_W, height: SCREEN_H, transform: `scale(${SCALE})`, transformOrigin: '0 0' }}>
          <Screen shots={shots} />
        </div>
      </div>
    </div>
  );
}

function Caption({ text, frames, first }) {
  const frame = useCurrentFrame();
  // A step's caption comes in once the last one has faded out (they share the spot).
  const delay = first ? 0 : STEP_FADE;
  const inP = interpolate(frame, [delay, delay + 14], [0, 1], { extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: ease });
  const outP = interpolate(frame, [frames - STEP_FADE, frames], [1, 0], { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' });
  return (
    <div style={{ position: 'absolute', top: 92, left: 60, right: 60, textAlign: 'center', fontFamily: FONT, fontWeight: 800,
                  fontSize: 64, lineHeight: 1.1, letterSpacing: -1.5, color: INK, textWrap: 'balance',
                  opacity: inP * outP, transform: `translateY(${(1 - inP) * 18}px)` }}>
      {text}
    </div>
  );
}

function Corner() {
  return (
    <div style={{ position: 'absolute', top: 36, left: 40, display: 'flex', alignItems: 'center', gap: 12, fontFamily: FONT }}>
      <Img src={staticFile('logo.svg')} style={{ width: 40, height: 40 }} />
      <span style={{ fontWeight: 800, fontSize: 30, color: TERRACOTTA, letterSpacing: -0.5 }}>hilads</span>
    </div>
  );
}

function EndCard() {
  const frame = useCurrentFrame();
  const rise = d => {
    const p = interpolate(frame, [d, d + 16], [0, 1], { extrapolateLeft: 'clamp', extrapolateRight: 'clamp', easing: ease });
    return { opacity: p, transform: `translateY(${(1 - p) * 24}px)` };
  };
  return (
    <AbsoluteFill style={{ background: CREAM, fontFamily: FONT, color: INK, display: 'flex', flexDirection: 'column', alignItems: 'center',
                           justifyContent: 'center', gap: 44, textAlign: 'center', padding: '0 90px' }}>
      <Img src={staticFile('logo.svg')} style={{ width: 150, height: 150, ...rise(0) }} />
      <div style={{ fontWeight: 800, fontSize: 82, lineHeight: 1.12, letterSpacing: -2, ...rise(5) }}>Same challenge.<br />Different worlds.</div>
      <div style={{ fontWeight: 700, fontSize: 48, color: TERRACOTTA, ...rise(11) }}>hilads.live</div>
    </AbsoluteFill>
  );
}

/** One step: caption + phone, fading in from the last step. */
function Step({ step, frames, first }) {
  const frame = useCurrentFrame();
  const opacity = first ? 1 : interpolate(frame, [0, STEP_FADE], [0, 1], { extrapolateRight: 'clamp' });
  return (
    <AbsoluteFill style={{ opacity }}>
      <Phone shots={step.shots} />
      <Caption text={step.caption} frames={frames} first={first} />
    </AbsoluteFill>
  );
}

export function RedditDemo({ steps }) {
  let at = 0;
  const seqs = steps.map((step, i) => {
    const frames = stepFrames(step);
    // Each step starts STEP_FADE frames early so it fades in over the last one.
    const from = Math.max(0, at - (i ? STEP_FADE : 0));
    const el = (
      <Sequence key={i} from={from} durationInFrames={frames + (i ? STEP_FADE : 0)}>
        <Step step={step} frames={frames + (i ? STEP_FADE : 0)} first={i === 0} />
      </Sequence>
    );
    at += frames;
    return el;
  });
  return (
    <AbsoluteFill style={{ background: CREAM }}>
      {seqs}
      <Corner />
      <Sequence from={at - STEP_FADE} durationInFrames={END_FRAMES + STEP_FADE}>
        <FadeIn><EndCard /></FadeIn>
      </Sequence>
    </AbsoluteFill>
  );
}

function FadeIn({ children }) {
  const frame = useCurrentFrame();
  return <AbsoluteFill style={{ opacity: interpolate(frame, [0, STEP_FADE], [0, 1], { extrapolateRight: 'clamp' }) }}>{children}</AbsoluteFill>;
}
