// The teaser theme (short vertical ad, Reels / TikTok / Shorts): text cards one line at a time over stock clips of
// the candidate countries, then the brand card. Everything it shows comes from the config (teaser/*.json) through
// teaser.mjs: the lines, the clips, the order of the countries, the beat. 1080 × 1920, 30 fps.
//
// Safe area (2026-12-15, TikTok and Instagram): nothing in the top 220 px nor the bottom 420 px (y > 1500), nor the
// right 15 % (x > 918), where the platforms put their buttons and captions. Text is centred in it.
import { AbsoluteFill, Audio, Img, OffthreadVideo, Sequence, interpolate, spring, staticFile, useCurrentFrame, useVideoConfig } from 'remotion';
import { loadFont } from '../fonts.jsx';
import { highlightParts } from './timing.js';

const FONT = 'Lexend';
loadFont({ family: FONT, url: staticFile('fonts/Lexend-Variable.ttf'), weight: '100 900' });

export const W = 1080, H = 1920;
export const SAFE = { left: 72, right: 918, top: 220, bottom: 1500 };
const CX = (SAFE.left + SAFE.right) / 2;
const TEXT_Y = 840;            // the centre of the text cards
const YELLOW = '#FFD84A';
const SHADOW = '0 3px 18px rgba(0,0,0,0.5), 0 1px 4px rgba(0,0,0,0.6)';
const BRAND_BG = 'linear-gradient(160deg, #C24A38 0%, #B85530 44%, #B87228 100%)';

/** A clip, filling its box, a slow push in over the shot. focus: 0 left … 1 right of the prepared 9:16 clip. */
function Clip({ src, focus = 0.5, length, zoom = 0.06, rate = 1 }) {
  const f = useCurrentFrame();
  const s = 1 + zoom * Math.min(1, f / Math.max(1, length));
  return (
    <AbsoluteFill style={{ overflow: 'hidden', backgroundColor: '#111' }}>
      <OffthreadVideo src={staticFile(src)} muted playbackRate={rate}
        style={{ width: '100%', height: '100%', objectFit: 'cover', objectPosition: `${focus * 100}% 50%`, transform: `scale(${s})` }} />
    </AbsoluteFill>
  );
}

/** Three clips side by side, thin dark gaps between them. */
function Panels({ items, clips, length, stickers = null, from = 0 }) {
  const f = useCurrentFrame();
  const { fps } = useVideoConfig();
  const pw = W / items.length;
  return (
    <AbsoluteFill style={{ backgroundColor: '#111' }}>
      {items.map((it, i) => {
        const c = clips[it.country][it.slot];
        return (
          <div key={i} style={{ position: 'absolute', left: i * pw + (i ? 3 : 0), top: 0, width: pw - (i ? 3 : 0) - (i < items.length - 1 ? 3 : 0), height: H, overflow: 'hidden' }}>
            <Clip src={c.src} focus={c.panelFocus ?? c.focus} length={length} zoom={0.04} />
          </div>
        );
      })}
      {stickers && items.map((_, i) => {
        const at = stickers[i] - from;
        const p = spring({ frame: f - at, fps, config: { damping: 9, stiffness: 160, mass: 0.6 } });
        if (f < at) return null;
        // On each panel, its centre kept inside the safe area (the third panel's centre is past x = 918).
        const size = 150;
        const x = Math.min(i * pw + pw / 2, SAFE.right - size / 2 - 12);
        const wobble = Math.sin((f - at) / 6 + i) * 4;
        return (
          <div key={`q${i}`} style={{ position: 'absolute', left: x - size / 2, top: 1240, width: size, height: size, borderRadius: size / 2,
            backgroundColor: YELLOW, color: '#1d1a16', fontFamily: FONT, fontWeight: 800, fontSize: 104, lineHeight: `${size}px`, textAlign: 'center',
            boxShadow: '0 10px 30px rgba(0,0,0,0.35)', transform: `scale(${p}) rotate(${(i - 1) * 8 + wobble}deg)` }}>?</div>
        );
      })}
    </AbsoluteFill>
  );
}

/** A "?" sticker that pops in at frame `at` (relative to its sequence) and wobbles; x is its centre. */
function Sticker({ at, x, y, size = 150, tilt = 0, i = 0 }) {
  const f = useCurrentFrame();
  const { fps } = useVideoConfig();
  if (f < at) return null;
  const p = spring({ frame: f - at, fps, config: { damping: 9, stiffness: 160, mass: 0.6 } });
  const wobble = Math.sin((f - at) / 6 + i) * 4;
  return (
    <div style={{ position: 'absolute', left: x - size / 2, top: y, width: size, height: size, borderRadius: size / 2,
      backgroundColor: YELLOW, color: '#1d1a16', fontFamily: FONT, fontWeight: 800, fontSize: size * 0.69, lineHeight: `${size}px`, textAlign: 'center',
      boxShadow: '0 10px 30px rgba(0,0,0,0.35)', transform: `scale(${p}) rotate(${tilt + wobble}deg)` }}>?</div>
  );
}

/** One line of text, centred in the safe area: in with a quick rise, out with a short fade unless it ends the video. */
function Line({ text, length, last, size = 88, instant = false, y = TEXT_Y }) {
  const f = useCurrentFrame();
  const { fps } = useVideoConfig();
  // instant: the video's first line is there from frame 0 (the cover frame shows the headline).
  const p = instant ? 1 : spring({ frame: f, fps, config: { damping: 16, stiffness: 190, mass: 0.7 } });
  const out = last ? 1 : interpolate(f, [length - 4, length], [1, 0], { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' });
  const parts = highlightParts(text);
  return (
    <div style={{ position: 'absolute', left: SAFE.left, width: SAFE.right - SAFE.left, top: y, transform: `translateY(-50%) translateY(${(1 - p) * 26}px) scale(${0.94 + 0.06 * p})`,
      opacity: Math.min(p * 1.4, 1) * out, textAlign: 'center', fontFamily: FONT, fontWeight: 700, fontSize: size, lineHeight: 1.14, letterSpacing: -0.5,
      color: '#fff', textShadow: SHADOW, textWrap: 'balance', whiteSpace: 'pre-line' }}>
      {parts.map((pt, i) => <span key={i} style={pt.hi ? { color: YELLOW } : null}>{pt.text}</span>)}
    </div>
  );
}

/** A soft dark veil behind the text so the white reads on any clip. */
function Veil({ y = TEXT_Y }) {
  return <AbsoluteFill style={{ background: `radial-gradient(ellipse 85% 32% at ${(CX / W) * 100}% ${(y / H) * 100}%, rgba(0,0,0,0.55), rgba(0,0,0,0) 74%), linear-gradient(rgba(0,0,0,0.2), rgba(0,0,0,0.08) 40%, rgba(0,0,0,0.22))` }} />;
}

function Brand({ scene }) {
  const f = useCurrentFrame();
  const { fps } = useVideoConfig();
  const logo = spring({ frame: f, fps, config: { damping: 12, stiffness: 150 } });
  const stampIn = scene.stampAt - scene.from;
  const s = spring({ frame: f - stampIn, fps, config: { damping: 11, stiffness: 220, mass: 0.6 } });
  const small = interpolate(f, [stampIn + 6, stampIn + 14], [0, 1], { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' });
  return (
    <AbsoluteFill style={{ background: BRAND_BG }}>
      <AbsoluteFill style={{ background: 'radial-gradient(circle at 46% 38%, rgba(255,255,255,0.14), rgba(255,255,255,0) 55%)' }} />
      <div style={{ position: 'absolute', left: CX - 200, top: 300, width: 400, textAlign: 'center', transform: `scale(${logo})` }}>
        <Img src={staticFile('logo.svg')} style={{ width: 150, height: 150, borderRadius: 36, border: '4px solid rgba(255,255,255,0.85)', boxShadow: '0 12px 34px rgba(0,0,0,0.28)' }} />
        <div style={{ marginTop: 14, fontFamily: FONT, fontWeight: 800, fontSize: 54, color: '#fff', letterSpacing: 0.5, textShadow: '0 2px 10px rgba(0,0,0,0.2)' }}>Hilads</div>
      </div>
      {f >= stampIn && (
        <div style={{ position: 'absolute', left: SAFE.left, top: 1090, width: SAFE.right - SAFE.left, textAlign: 'center', transform: `rotate(-6deg) scale(${1.5 - 0.5 * s})`, opacity: Math.min(1, s * 1.6) }}>
          <div style={{ display: 'inline-block', padding: '20px 38px', border: `7px solid ${YELLOW}`, borderRadius: 22, outline: `3px solid ${YELLOW}`, outlineOffset: 8,
            color: YELLOW, fontFamily: FONT, fontWeight: 800, fontSize: String(scene.stamp).length > 16 ? 46 : 54, letterSpacing: 2, whiteSpace: 'nowrap', textTransform: 'uppercase', textShadow: '0 2px 8px rgba(0,0,0,0.25)' }}>
            {scene.stamp}
          </div>
        </div>
      )}
      <div style={{ position: 'absolute', left: SAFE.left, width: SAFE.right - SAFE.left, top: 1320, textAlign: 'center', opacity: small,
        fontFamily: FONT, fontWeight: 700, fontSize: scene.small && scene.small.length > 24 ? 40 : 56, lineHeight: 1.3, textWrap: 'balance', whiteSpace: 'pre-line', color: '#fff', letterSpacing: scene.small && scene.small.length > 24 ? 0.3 : 1, textShadow: '0 2px 10px rgba(0,0,0,0.2)' }}>{scene.small}</div>
    </AbsoluteFill>
  );
}

/** The last card (2026-12-15): the logo, then the two lines (the second two beats later), both held to the end. */
function Bonus({ scene }) {
  const f = useCurrentFrame();
  const { fps } = useVideoConfig();
  const logo = spring({ frame: f, fps, config: { damping: 12, stiffness: 150 } });
  const [first, second] = scene.lines;
  const line = (l, top, size, weight) => {
    if (!l) return null;
    const at = l.from - scene.from;
    if (f < at) return null;
    const p = spring({ frame: f - at, fps, config: { damping: 15, stiffness: 190, mass: 0.7 } });
    return (
      <div style={{ position: 'absolute', left: SAFE.left, width: SAFE.right - SAFE.left, top, transform: `translateY(${(1 - p) * 24}px) scale(${0.94 + 0.06 * p})`,
        opacity: Math.min(p * 1.4, 1), textAlign: 'center', fontFamily: FONT, fontWeight: weight, fontSize: size, lineHeight: 1.16, letterSpacing: -0.5,
        color: '#fff', textShadow: '0 2px 12px rgba(0,0,0,0.22)', textWrap: 'balance' }}>
        {highlightParts(l.text).map((pt, i) => <span key={i} style={pt.hi ? { color: YELLOW } : null}>{pt.text}</span>)}
      </div>
    );
  };
  return (
    <AbsoluteFill style={{ background: BRAND_BG }}>
      <AbsoluteFill style={{ background: 'radial-gradient(circle at 46% 38%, rgba(255,255,255,0.14), rgba(255,255,255,0) 55%)' }} />
      <div style={{ position: 'absolute', left: CX - 200, top: 330, width: 400, textAlign: 'center', transform: `scale(${logo})` }}>
        <Img src={staticFile('logo.svg')} style={{ width: 130, height: 130, borderRadius: 32, border: '4px solid rgba(255,255,255,0.85)', boxShadow: '0 12px 34px rgba(0,0,0,0.28)' }} />
        <div style={{ marginTop: 12, fontFamily: FONT, fontWeight: 800, fontSize: 48, color: '#fff', letterSpacing: 0.5, textShadow: '0 2px 10px rgba(0,0,0,0.2)' }}>Hilads</div>
      </div>
      {line(first, 720, 92, 800)}
      {line(second, 1010, 68, 700)}
    </AbsoluteFill>
  );
}

/** props: {scenes (timing.js timeline), clips: {country: {slot: {src, focus}}}, track: {src, start, volume} | null, total} */
export function TeaserVideo({ scenes, clips, track = null, total }) {
  return (
    <AbsoluteFill style={{ backgroundColor: '#111' }}>
      {scenes.map((s, k) => (
        <Sequence key={k} from={s.from} durationInFrames={s.to - s.from} name={`${s.kind} ${s.slot ?? ''}`}>
          {(s.kind === 'montage' || s.kind === 'shots') && s.shots.map((shot, i) => (
            <Sequence key={i} from={shot.from - s.from} durationInFrames={shot.to - shot.from}>
              {shot.split
                ? <Panels items={shot.countries.map((country) => ({ country, slot: shot.slot }))} clips={clips} length={shot.to - shot.from} />
                : <Clip src={clips[shot.country][shot.slot].src} focus={clips[shot.country][shot.slot].focus} rate={clips[shot.country][shot.slot].rate ?? 1} length={shot.to - shot.from} />}
              {shot.sticker != null && <Sticker at={shot.sticker - shot.from} x={CX} y={1160} size={190} tilt={i % 2 ? 8 : -8} i={i} />}
            </Sequence>
          ))}
          {s.kind === 'sideBySide' && <Panels items={s.panels} clips={clips} length={s.to - s.from} stickers={s.stickers} from={s.from} />}
          {s.kind === 'brand' && <Brand scene={s} />}
          {s.kind === 'bonus' && <Bonus scene={s} />}
          {s.kind !== 'brand' && s.kind !== 'bonus' && <Veil y={s.textY ?? TEXT_Y} />}
          {s.kind !== 'bonus' && s.lines.map((l, i) => (
            <Sequence key={`l${i}`} from={l.from - s.from} durationInFrames={l.to - l.from}>
              <Line text={l.text} length={l.to - l.from} last={k === scenes.length - 1 && i === s.lines.length - 1} size={s.textSize ?? (s.kind === 'brand' ? 84 : 88)} y={s.textY ?? TEXT_Y} instant={k === 0 && i === 0} />
            </Sequence>
          ))}
        </Sequence>
      ))}
      {track && (
        <Audio src={staticFile(track.src)} startFrom={Math.round((track.start ?? 0) * 30)}
          volume={(f) => (track.volume ?? 1) * interpolate(f, [0, 6, total - 30, total], [0, 1, 1, 0], { extrapolateLeft: 'clamp', extrapolateRight: 'clamp' })} />
      )}
    </AbsoluteFill>
  );
}
