// Teaser videos (Reels / TikTok / Shorts) from one config file: npm run teaser -- teaser/2026-12-11.json
//
// The config (teaser/*.json) holds everything that changes between versions: the text lines (*word* = yellow
// highlight), the clips per country and shot type, the country orders (one video per order), the beat (bpm) and
// the music track. Edit the text and run again for a new version.
//
//   --only 0          render only the first order
//   --frames 1,6,12   also save these seconds of each video as PNGs (checking the layout)
//   --no-upload       keep the files on the Mac (by default they go to Admin › Growth › Teaser videos)
//
// Each order gives <name>-<order>-silent.mp4, and <name>-<order>-music.mp4 when the config has a track
// ({"track": {"file": "path/to/track.mp3", "start": 12.5, "volume": 1, "title", "author", "page", "license"}}).
// Output: 1080 × 1920, 30 fps, H.264, under 20 MB, into the config's `out` folder with a README listing every clip,
// then uploaded with the captions, the README and the folder's contact-sheet.jpg (if any) to the back office.
// Needs .env: API_URL, PROMO_TOKEN (the Daily promo's). Without them the files stay on the Mac.
import { createWriteStream } from 'node:fs';
import { cp, mkdir, readFile, rm, stat, writeFile, access } from 'node:fs/promises';
import { pipeline } from 'node:stream/promises';
import { Readable } from 'node:stream';
import { execFile } from 'node:child_process';
import { promisify } from 'node:util';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { bundle } from '@remotion/bundler';
import { renderMedia, renderStill, selectComposition } from '@remotion/renderer';
import { timeline, screenTime, pick } from './src/teaser/timing.js';

const run = promisify(execFile);
const here = path.dirname(fileURLToPath(import.meta.url));
const repo = path.resolve(here, '../..');
const cache = path.join(here, '.cache/teaser');
const FPS = 30, W = 1080, H = 1920;
const MAX_BYTES = 20 * 1024 * 1024;
const WINDOW = 4.5;   // seconds kept of each clip from its `start` (the longest use is 4 s)

const args = process.argv.slice(2);
const configPath = args.find((a) => a.endsWith('.json'));
if (!configPath) {
  console.error('usage: npm run teaser -- teaser/<name>.json [--only 0] [--frames 1,6,12]');
  process.exit(1);
}
const opt = (name) => { const i = args.indexOf(name); return i >= 0 ? args[i + 1] : null; };
const only = opt('--only');
const frames = (opt('--frames') ?? '').split(',').filter(Boolean).map(Number);
const upload = !args.includes('--no-upload');
const uploadOnly = args.includes('--upload-only');   // send the files already in the out folder, no rendering
const readmeOnly = args.includes('--readme-only');   // write the README from the config and the files already made, no rendering
const api = (process.env.API_URL ?? 'https://api.hilads.live').replace(/\/$/, '');
const token = process.env.PROMO_TOKEN;

async function apiCall(route, body) {
  const res = await fetch(`${api}${route}`, {
    method: 'POST', headers: { 'X-Promo-Token': token, 'Content-Type': 'application/json' }, body: JSON.stringify(body),
  });
  const json = await res.json().catch(() => ({}));
  if (!res.ok) throw new Error(`${route}: ${res.status} ${json.error ?? ''}`);
  return json;
}

/** The videos, the contact sheet, the captions and the README to Admin › Growth › Teaser videos (each replaces the earlier one). */
async function sendToAdmin(config, made, readmeText, out) {
  const files = made.map((m) => ({ file: m.file, contentType: 'video/mp4', bytes: m.bytes }));
  const sheet = path.join(out, 'contact-sheet.jpg');
  if (await exists(sheet)) files.push({ file: sheet, contentType: 'image/jpeg', bytes: (await stat(sheet)).size });
  console.log(`Uploading ${files.length} files…`);
  const { files: urls } = await apiCall(`/internal/teaser/${config.name}/uploads`, {
    files: files.map((f) => ({ name: path.basename(f.file), contentType: f.contentType })),
  });
  const items = [];
  for (const [i, f] of files.entries()) {
    const res = await fetch(urls[i].putUrl, { method: 'PUT', headers: { 'Content-Type': f.contentType }, body: await readFile(f.file) });
    if (!res.ok) throw new Error(`upload ${path.basename(f.file)}: ${res.status} ${await res.text()}`);
    items.push({ item: path.basename(f.file), url: urls[i].url, bytes: f.bytes });
  }
  items.push({ item: 'readme', content: readmeText });
  if (config.captions && Object.keys(config.captions).length) items.push({ item: 'captions', content: JSON.stringify(config.captions) });
  await apiCall(`/internal/teaser/${config.name}/assets`, { items });
  console.log(`Done: ${api}/admin/teasers`);
}

const exists = (p) => access(p).then(() => true, () => false);

/** A Pixabay clip file, downloaded once (Pixabay asks not to hotlink: we keep our copy). */
async function source(clip) {
  // file (2026-12-15, teaser 4): the owner's own footage, a local file (absolute, or from the repo root).
  if (clip.file) return path.resolve(repo, clip.file);
  const file = path.join(cache, 'src', `${clip.id}.mp4`);
  if (await exists(file)) return file;
  if (!/^https:\/\/(cdn\.pixabay\.com\/video|videos\.pexels\.com\/video-files)\/\S+\.mp4$/.test(clip.url)) throw new Error(`clip ${clip.id}: not a Pixabay or Pexels file URL`);
  await mkdir(path.dirname(file), { recursive: true });
  const res = await fetch(clip.url, { headers: { 'User-Agent': 'HiladsTeaser/1.0' } });
  if (!res.ok) throw new Error(`clip ${clip.id}: HTTP ${res.status}`);
  await pipeline(Readable.fromWeb(res.body), createWriteStream(`${file}.part`));
  await cp(`${file}.part`, file);
  await rm(`${file}.part`);
  return file;
}

/** The clip cut to its window and cropped to 9:16 at 1080 × 1920 (focus: 0 left … 1 right of a landscape clip). */
async function prepare(clip) {
  const start = clip.start ?? 0, focus = clip.focus ?? 0.5;
  // crop: {x, y, w} = a 9:16 window of the source (fractions of its width and height), e.g. to leave out a sign.
  const file = path.join(cache, 'prep', `${clip.id}-${start}-${focus}${clip.crop ? `-${clip.crop.x}-${clip.crop.y}-${clip.crop.w}` : ''}.mp4`);
  if (await exists(file) && (await stat(file)).size > 0) return file; // an empty file = a failed run
  const src = await source(clip);
  await mkdir(path.dirname(file), { recursive: true });
  const { stdout } = await run('ffprobe', ['-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=width,height:stream_side_data=rotation', '-of', 'json', src]);
  // A phone clip is stored landscape with a rotation (ffmpeg turns it upright when it decodes): measure it upright.
  const st = JSON.parse(stdout).streams[0], turned = Math.abs((st.side_data_list ?? []).find((d) => d.rotation != null)?.rotation ?? 0) % 180 === 90;
  const [w, h] = turned ? [st.height, st.width] : [st.width, st.height];
  const c = clip.crop;
  const vf = c
    ? `crop=${Math.round(w * c.w / 2) * 2}:${Math.round(w * c.w * 16 / 9 / 2) * 2}:${Math.round(w * c.x)}:${Math.round(h * c.y)},scale=${W}:${H}:flags=lanczos`
    : w / h > W / H
      ? `crop=trunc(ih*9/16/2)*2:ih:trunc((iw-ih*9/16)*${focus}/2)*2:0,scale=${W}:${H}:flags=lanczos`
      : `scale=${W}:-2:flags=lanczos,crop=${W}:${H}`;
  const cropW = c ? Math.round(w * c.w) : w / h > W / H ? Math.round(h * 9 / 16) : w;
  if (cropW < W) console.warn(`  clip ${clip.id}: ${cropW} px wide after the crop (under ${W})`);
  await run('ffmpeg', ['-v', 'error', '-y', '-ss', String(start), '-t', String(WINDOW), '-i', src, '-vf', `${vf},fps=${FPS}`, '-an',
    '-c:v', 'libx264', '-preset', 'medium', '-crf', '14', '-pix_fmt', 'yuv420p', file]);
  return file;
}

const short = { vietnam: 'vn', japan: 'jp', mexico: 'mx' };
const orderName = (order) => order.map((c) => short[c] ?? c.slice(0, 2)).join('-');

async function main() {
  const config = JSON.parse(await readFile(path.resolve(configPath), 'utf8'));
  const out = path.resolve(repo, config.out);
  await mkdir(out, { recursive: true });

  const work = path.join(os.tmpdir(), `teaser-${process.pid}`);
  const pub = path.join(work, 'public');
  await mkdir(path.join(pub, 'clips'), { recursive: true });
  await mkdir(path.join(pub, 'fonts'), { recursive: true });
  await cp(path.join(here, 'fonts/Lexend-Variable.ttf'), path.join(pub, 'fonts/Lexend-Variable.ttf'));
  await cp(path.join(repo, 'apps/web/public/logo/icon.svg'), path.join(pub, 'logo.svg'));

  if (readmeOnly) {
    const all = config.versions ?? config.orders.map((order) => ({ order, lang: 'en' }));
    const made = [];
    for (const { order, lang } of all) for (const kind of config.track?.file ? ['silent', 'music'] : ['silent']) {
      const file = config.file ? path.join(out, config.file.replace('{lang}', lang)) : `${path.join(out, `${config.name}-${config.versions ? `${lang}-` : ''}${orderName(order)}`)}-${kind}.mp4`;
      made.push({ file, order, kind, lang, bytes: (await stat(file)).size });
    }
    await writeFile(path.join(out, config.readme ?? 'README.md'), readme(config, made));
    return;
  }
  if (uploadOnly) {
    const all = config.versions ?? config.orders.map((order) => ({ order, lang: 'en' }));
    const made = [];
    for (const { order, lang } of all) for (const kind of config.track?.file ? ['silent', 'music'] : ['silent']) {
      const file = config.file ? path.join(out, config.file.replace('{lang}', lang)) : `${path.join(out, `${config.name}-${config.versions ? `${lang}-` : ''}${orderName(order)}`)}-${kind}.mp4`;
      made.push({ file, order, kind, lang, bytes: (await stat(file)).size });
    }
    if (!token) throw new Error('No PROMO_TOKEN in tools/promo/.env');
    if (config.captions && Object.keys(config.captions).length) {
      await writeFile(path.join(out, 'captions.txt'), Object.entries(config.captions).map(([p, t]) => `${p}\n${'-'.repeat(p.length)}\n${t}\n`).join('\n'));
    }
    let readmeText = await readFile(path.join(out, config.readme ?? 'README.md'), 'utf8');
    if (config.captions && !readmeText.includes('## Captions')) {
      readmeText = readmeText.replace('\n## Notes', `## Captions\n\nIn ${config.captionsIn ?? 'captions.txt'}.\n\n## Notes`);
      await writeFile(path.join(out, config.readme ?? 'README.md'), readmeText);
    }
    await sendToAdmin(config, made, readmeText, out);
    return;
  }

  console.log('Clips…');
  const clips = {};
  // Shots that belong to no country (a phone taking a photo, a plane window) are the pseudo-country "_".
  for (const [country, slots] of Object.entries({ ...config.clips, ...(config.extras ? { _: config.extras } : {}) })) {
    clips[country] = {};
    for (const [slot, clip] of Object.entries(slots)) {
      const file = await prepare(clip);
      const name = `clips/${path.basename(file)}`;
      await cp(file, path.join(pub, name));
      clips[country][slot] = { src: name, focus: 0.5, panelFocus: clip.panelFocus ?? 0.5, rate: clip.rate ?? 1 };
      process.stdout.write('.');
    }
  }
  console.log();

  let track = null;
  if (config.track?.file) {
    const ext = path.extname(config.track.file);
    await cp(path.resolve(repo, config.track.file), path.join(pub, `track${ext}`));
    track = { src: `track${ext}`, start: config.track.start ?? 0, volume: config.track.volume ?? 1 };
  }

  console.log('Bundling…');
  const serveUrl = await bundle({ entryPoint: path.join(here, 'src/teaser/index.jsx'), publicDir: pub });
  const total = Math.round(config.scenes[config.scenes.length - 1].to * FPS);
  // One version per language with its own order (config.versions), or the older one version per order (config.orders).
  const all = config.versions ?? config.orders.map((order) => ({ order, lang: 'en' }));
  const versions = only !== null ? [all[Number(only)]] : all;
  const made = [];

  for (const { order, lang } of versions) {
    const scenes = timeline(config, order, FPS, lang);
    const st = screenTime(scenes);
    const times = Object.values(st);
    if (Math.max(...times) - Math.min(...times) > 1) throw new Error(`${lang} ${orderName(order)}: unequal screen time ${JSON.stringify(st)}`);
    const base = path.join(out, `${config.name}-${config.versions ? `${lang}-` : ''}${orderName(order)}`);
    const kinds = track ? [['silent', null], ['music', track]] : [['silent', null]];
    for (const [kind, tr] of kinds) {
      const inputProps = { scenes, clips, track: tr, total };
      const composition = await selectComposition({ serveUrl, id: 'Teaser', inputProps });
      // config.file (2026-12-15): one silent file per language, e.g. "teaser3_{lang}.mp4".
      const file = config.file ? path.join(out, config.file.replace('{lang}', lang)) : `${base}-${kind}.mp4`;
      console.log(`Rendering ${path.basename(file)} (on screen: ${Object.entries(st).map(([c, n]) => `${c} ${(n / FPS).toFixed(2)} s`).join(', ')})…`);
      // CRF first, then a fixed bitrate if a busy cut goes over 20 MB.
      // The fallback bitrate follows the length (a 25 s video at 7 Mb/s is 21 MB): 92 % of the cap, less the audio.
      const kbps = Math.min(7000, Math.floor((MAX_BYTES * 8 * 0.92) / (total / FPS) / 1000 - 128));
      for (const enc of [{ crf: 20 }, { videoBitrate: `${kbps}k` }]) {
        await renderMedia({ composition, serveUrl, codec: 'h264', outputLocation: file, inputProps, muted: !tr && !config.silentAudio, pixelFormat: 'yuv420p',
          // silentAudio: a silent AAC track all the same, which every platform accepts (some refuse a file without audio).
          ...(tr || config.silentAudio ? { audioCodec: 'aac', audioBitrate: '128k', enforceAudioTrack: !tr } : {}), ...enc, x264Preset: 'slow' });
        if ((await stat(file)).size <= MAX_BYTES) break;
        console.log(`  ${((await stat(file)).size / 1048576).toFixed(1)} MB, again at ${kbps} kb/s`);
      }
      made.push({ file, order, kind, lang, bytes: (await stat(file)).size });
    }
    for (const sec of frames) {
      await renderStill({ composition: await selectComposition({ serveUrl, id: 'Teaser', inputProps: { scenes, clips, track: null, total } }),
        serveUrl, output: `${base}-frame-${sec}s.png`, inputProps: { scenes, clips, track: null, total }, frame: Math.min(total - 1, Math.round(sec * FPS)) });
    }
  }

  const readmeText = readme(config, made);
  await writeFile(path.join(out, config.readme ?? 'README.md'), readmeText);
  if (config.captions && Object.keys(config.captions).length) {
    await writeFile(path.join(out, 'captions.txt'), Object.entries(config.captions).map(([p, t]) => `${p}\n${'-'.repeat(p.length)}\n${t}\n`).join('\n'));
  }
  await rm(work, { recursive: true, force: true });
  await rm(serveUrl, { recursive: true, force: true }).catch(() => {});
  for (const m of made) console.log(`  ${path.relative(repo, m.file)}  ${(m.bytes / 1048576).toFixed(1)} MB`);
  if (!upload) console.log('--no-upload: nothing sent to the back office');
  else if (!token) console.log('No PROMO_TOKEN in tools/promo/.env: nothing sent to the back office');
  else await sendToAdmin(config, made, readmeText, out);
}

function readme(config, made) {
  const strip = (t) => String(t).replaceAll('*', '').replaceAll('\n', ' / ');
  const langs = config.versions ? config.versions.map((v) => v.lang) : ['en'];
  const L = [`# ${config.name}`, '', `Short vertical teaser (Reels, TikTok, Shorts): 1080 × 1920, 30 fps, H.264, under ${MAX_BYTES / 1048576} MB, no watermark.`,
    `Made with \`npm run teaser -- ${path.relative(path.join(repo, 'tools/promo'), path.resolve(configPath))}\` in tools/promo (Remotion, src/teaser/).`,
    'Everything that changes between versions is in that config file: edit the text and run it again.', '', '## Videos', ''];
  for (const m of made) L.push(`- \`${path.basename(m.file)}\`: ${m.lang.toUpperCase()}, order ${m.order.map((c) => config.countries[c]).join(', ')}, ${m.kind === 'silent' ? (config.silentAudio ? 'silent audio track' : 'no sound') : 'with the track'}, ${(m.bytes / 1048576).toFixed(1)} MB`);
  const st = screenTime(timeline(config, made[0]?.order ?? Object.keys(config.countries), FPS, langs[0]));
  L.push('', `Each country is on screen exactly as long as the others (${(Object.values(st)[0] / FPS).toFixed(1)} s, side by side counted for each), with shots of the same kind for every country in each card. Cuts are on the beat (${config.bpm} bpm).`, '', '## Cards', '');
  for (const s of config.scenes) {
    const per = langs.map((l) => `${l.toUpperCase()} "${strip(pick(s.lines, l).join(' / '))}"${s.stamp ? ` + stamp "${pick(s.stamp, l)}", "${strip(pick(s.small, l))}"` : ''}`);
    L.push(`- ${s.from}–${s.to} s (${s.note ?? s.kind}): ${per.join(' · ')}`);
  }
  const licence = (x) => (x.own ? { name: x.own } : x.site === 'pexels' ? config.pexelsLicense : config.clipLicense);
  L.push('', '## Clips', '');
  for (const lic of [config.clipLicense, config.pexelsLicense].filter(Boolean)) L.push(`- ${lic.name} (${lic.url}): ${lic.note}`);
  L.push('', `Checked on every clip: no AI-generated tag, no close-up faces, no readable logos or brand signs.${config.clipsReused ? ` ${config.clipsReused}` : ' None of the clips of earlier teasers is reused.'}`, '',
    '| Country | Shot | Page | Author | Licence | Source | Used from |', '|---|---|---|---|---|---|---|');
  const rows = [...Object.entries(config.clips).map(([c, s]) => [config.countries[c], s]), ...(config.extras ? [['(no country)', config.extras]] : [])];
  for (const [name, slots] of rows) for (const [slot, x] of Object.entries(slots)) {
    L.push(`| ${name} | ${x.label ?? slot} | ${x.page} | ${x.author} | ${licence(x).name} | ${x.source} | ${x.start} s |`);
  }
  L.push('', '## Music', '');
  if (config.track?.file) L.push(`"${config.track.title}" by ${config.track.author}: ${config.track.page}. ${config.track.license}. ${config.track.bpm ? `${config.track.bpm} bpm, ` : ''}used from ${config.track.start ?? 0} s, faded out over the last second. ${config.track.note ?? ''}`);
  else L.push(config.silentAudio ? 'No music and no voice: a silent audio track (AAC) so every platform accepts the file.' : 'No track: only the silent versions.');
  L.push('', '## Font', '', 'Lexend (SIL Open Font License 1.1, tools/promo/fonts/Lexend-OFL.txt).', '');
  if (config.captions && Object.keys(config.captions).length) L.push('## Captions', '', `In ${config.captionsIn ?? 'captions.txt'}.`, '');
  if (config.notes?.length) L.push('## Notes', '', ...config.notes.map((n) => `- ${n}`), '');
  return L.join('\n');
}

main().catch((e) => {
  console.error(e.message ?? e);
  process.exit(1);
});
