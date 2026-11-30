// The Reddit demo video (r/SideProject): real hilads.live screens in a phone frame, 1080×1350, silent.
//   node reddit.mjs            → out/reddit/hilads-demo.mp4
//   node reddit.mjs --stills   → out/reddit/frames/*.png, one frame per step to review
// The screens are screenshots of the live web app (393×852 CSS px at 3×) in out/reddit/shots/, captured with
// Playwright in a mobile viewport; other players' @handles, avatars and selfies are blurred in the page at capture,
// faces inside photos by the `blur` boxes below (CSS px of the screen).

import { bundle } from '@remotion/bundler';
import { renderMedia, renderStill, selectComposition } from '@remotion/renderer';
import { cp, mkdir, rm } from 'node:fs/promises';
import { existsSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const repo = path.resolve(here, '../..');
const out = path.join(here, 'out/reddit');
const shots = path.join(out, 'shots');

const BERLIN_FACES = [[0, 498, 340, 46], [0, 528, 58, 72], [78, 578, 94, 104], [230, 528, 84, 92], [238, 676, 112, 84]];
const LAFAYETTE_FACES = [[92, 284, 296, 68]];

const steps = [
  { caption: 'One photo challenge a day', shots: [{ src: 'shots/1-today.png', frames: 95 }] },
  { caption: 'Same challenge for everyone', shots: [
    { src: 'shots/2-tour-1.png', frames: 28 },
    { src: 'shots/2-tour-2.png', frames: 28, move: 'swipe', blur: BERLIN_FACES },
    { src: 'shots/2-tour-3.png', frames: 28, move: 'swipe', blur: LAFAYETTE_FACES },
    { src: 'shots/2-tour-4.png', frames: 28, move: 'swipe' },
  ] },
  { caption: 'See how it looks everywhere', shots: [
    { src: 'shots/3-compare-tall.png', base: 'shots/3-compare.png', height: 852 + 518, pin: [62, 67], frames: 100, move: 'scroll',
      blur: [[44, 672, 125, 66], [16, 988, 170, 48]] },
  ] },
  { caption: 'Explore spots on the map', shots: [
    { src: 'shots/4-map-0.png', frames: 50 },
    { src: 'shots/4-map-1.png', frames: 45, move: 'fade' },
  ] },
  { caption: 'Represent your city', shots: [
    { src: 'shots/5-ranks-0.png', frames: 45 },
    { src: 'shots/5-ranks-1.png', frames: 50, move: 'fade' },
  ] },
];

const work = path.join(here, '.cache/reddit');
const pub = path.join(work, 'public');
await rm(work, { recursive: true, force: true });
await mkdir(pub, { recursive: true });
await cp(path.join(repo, 'apps/mobile/assets/fonts'), path.join(pub, 'fonts'), { recursive: true });
await cp(path.join(here, 'fonts'), path.join(pub, 'fonts'), { recursive: true });   // Baloo 2 (other compositions load it too)
await cp(path.join(repo, 'apps/web/public/logo/icon.svg'), path.join(pub, 'logo.svg'));
for (const s of steps) for (const sh of s.shots) for (const f of [sh.src, sh.base].filter(Boolean)) {
  if (!existsSync(path.join(out, f))) throw new Error(`missing ${f}: capture the screens first`);
}
await cp(shots, path.join(pub, 'shots'), { recursive: true });

console.log('bundling…');
const serveUrl = await bundle({ entryPoint: path.join(here, 'src/index.jsx'), publicDir: pub });
const inputProps = { steps };
const composition = await selectComposition({ serveUrl, id: 'RedditDemo', inputProps });
console.log(`${composition.durationInFrames} frames, ${(composition.durationInFrames / composition.fps).toFixed(1)} s`);

if (process.argv.includes('--stills')) {
  const dir = path.join(out, 'frames');
  await mkdir(dir, { recursive: true });
  let at = 0;
  const picks = [];
  for (const [i, s] of steps.entries()) {
    const len = s.shots.reduce((t, sh) => t + sh.frames, 0);
    picks.push([`step${i + 1}`, at + Math.round(len * 0.55)]);
    at += len;
  }
  picks.push(['end', composition.durationInFrames - 5]);
  for (const f of process.argv.filter(a => /^\d+$/.test(a))) picks.push([`f${f}`, Number(f)]);
  for (const [name, frame] of picks) {
    await renderStill({ composition, serveUrl, inputProps, frame, output: path.join(dir, `${name}.png`) });
    console.log(`  ${name} (frame ${frame})`);
  }
} else {
  const file = path.join(out, 'hilads-demo.mp4');
  await renderMedia({ composition, serveUrl, codec: 'h264', crf: 18, muted: true, outputLocation: file, inputProps });
  console.log(file);
}
