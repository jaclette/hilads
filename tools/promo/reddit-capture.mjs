// Captures the real hilads.live screens of the Reddit demo (reddit.mjs) in an iPhone-sized viewport (393×852 @3x)
// into out/reddit/shots/. Other players' @handles, round avatars and selfie insets are blurred in the page itself
// (styling only, the data is untouched); faces inside photos get boxes in reddit.mjs, set by hand for those photos.
//   node reddit-capture.mjs --login    a Chrome window: log in yourself, the session is kept in out/reddit/state.json
//   node reddit-capture.mjs [step]     every step, or one of today | tour | compare | map | ranks (logged in if state.json exists)
// Uses your installed Google Chrome (playwright-core, no browser download).
import { chromium } from 'playwright-core';
import { existsSync, mkdirSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const here = path.dirname(fileURLToPath(import.meta.url));
const OUT = path.join(here, 'out/reddit/shots');
const STATE = path.join(here, 'out/reddit/state.json');
const ME = 'jaclette';
const IPHONE_UA = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
mkdirSync(OUT, { recursive: true });

if (process.argv.includes('--login')) {
  const b = await chromium.launch({ channel: 'chrome', headless: false });
  const ctx = await b.newContext({ viewport: { width: 393, height: 852 }, isMobile: true, hasTouch: true, userAgent: IPHONE_UA });
  const p = await ctx.newPage();
  await p.goto('https://hilads.live/');
  console.log('Log in in the Chrome window (15 minutes)…');
  for (const end = Date.now() + 15 * 60_000; Date.now() < end; await p.waitForTimeout(3000)) {
    const status = await p.evaluate(() => fetch('https://api.hilads.live/api/v1/auth/me', { credentials: 'include' }).then(r => r.status, () => 0)).catch(() => 0);
    if (status === 200) { await ctx.storageState({ path: STATE }); console.log(`logged in, saved ${STATE}`); break; }
  }
  await b.close();
  process.exit(0);
}

const only = process.argv[2];
const b = await chromium.launch({ channel: 'chrome' });
const state = existsSync(STATE) ? STATE : undefined;
console.log(state ? 'logged in session' : 'guest');
const newCtx = (h = 852) => b.newContext({ viewport: { width: 393, height: h }, deviceScaleFactor: 3, isMobile: true, hasTouch: true, locale: 'en-US',
  userAgent: IPHONE_UA, storageState: state });
let ctx = await newCtx(); ctx.setDefaultTimeout(10000); ctx.setDefaultNavigationTimeout(45000);
let p = await ctx.newPage();

async function privacy(page, { selfie = true } = {}) {
  await page.evaluate(({ me, selfie }) => {
    const walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT);
    const nodes = []; while (walker.nextNode()) nodes.push(walker.currentNode);
    for (const n of nodes) {
      if (n.parentElement?.dataset.blurred) continue;
      const re = /@[\w.]+/g; let m, last = 0, parts = [], hit = false;
      while ((m = re.exec(n.data))) {
        if (m[0].slice(1).toLowerCase() === me) continue;
        hit = true; parts.push(document.createTextNode(n.data.slice(last, m.index)));
        const s = document.createElement('span'); s.textContent = m[0]; s.dataset.blurred = '1';
        s.style.cssText = 'filter:blur(5px);display:inline-block'; parts.push(s); last = m.index + m[0].length;
      }
      if (hit) { parts.push(document.createTextNode(n.data.slice(last))); n.replaceWith(...parts); }
    }
    // Small round avatars next to names.
    for (const img of document.querySelectorAll('img')) {
      const r = img.getBoundingClientRect();
      const round = parseFloat(getComputedStyle(img).borderRadius) >= r.width * 0.4 || getComputedStyle(img).borderRadius.includes('%') || parseFloat(getComputedStyle(img.parentElement).borderRadius) >= r.width * 0.4;
      if (r.width > 0 && r.width <= 48 && round && !/flags|logo|\.svg/.test(img.src)) img.style.filter = 'blur(4px)';
    }
    document.querySelectorAll('.dp-inset').forEach(el => { el.style.filter = selfie ? 'blur(10px)' : ''; });
  }, { me: ME, selfie });
    await page.addStyleTag({ content: '.r6-you{display:none!important}' });
  await page.waitForTimeout(300);
}
// Every image on screen fully loaded (progressive JPEGs paint half-done first).
const loaded = page => page.waitForFunction(() => [...document.images].filter(i => { const r = i.getBoundingClientRect(); return r.width > 0 && r.bottom > 0 && r.top < innerHeight && r.right > 0 && r.left < innerWidth && i.checkVisibility(); }).every(i => i.complete && i.naturalWidth > 0), null, { timeout: 8000 }).catch(() => console.log('  (images still loading)'));
const snap = async (name, opts) => { await loaded(p); await p.waitForTimeout(400); await privacy(p, opts); await p.screenshot({ path: `${OUT}/${name}.png` }); console.log('shot', name); };
async function home() {
  await p.goto('https://hilads.live/', { waitUntil: 'networkidle' }); await p.waitForTimeout(2500);
  await p.locator('text=×').first().click({ timeout: 3000 }).catch(() => {});
  await p.waitForTimeout(800);
}

if (!only || only === 'today') {
  await home(); await snap('1-today');
}
if (!only || only === 'tour') {
  await home();
  await p.getByText('Watch', { exact: true }).click();
  for (let i = 0; i < 5; i++) {
    await p.waitForTimeout(600);
    const meta = await p.locator('.tour-meta').first().innerText().catch(() => '');
    // No blur on my own selfie, nor on @lyndark's (a plush toy, no face).
    await snap(`2-tour-${i}`, { selfie: !meta.includes('@' + ME) && !meta.includes('@lyndark') });
    await p.mouse.click(340, 420);
  }
}
if (!only || only === 'compare') {
  // The compare for the same day as the tour (yesterday), its whole list in one tall shot.
  await home();
  await p.getByText('Watch', { exact: true }).click(); await p.waitForTimeout(1000);
  await p.keyboard.press('Escape'); await p.locator('.tour-close').click({ timeout: 2000 }).catch(() => {});
  await p.goto('https://hilads.live/challenges', { waitUntil: 'networkidle' }); await p.waitForTimeout(2000);
  await p.locator('text=×').first().click({ timeout: 2000 }).catch(() => {});
  const yesterday = new Date(Date.now() - 864e5).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' });
  await p.getByText(yesterday).first().click(); await p.waitForTimeout(2500);
  await p.locator('.wb-text').first().click(); await p.waitForTimeout(3500);
  await snap('3-compare');
  const extra = await p.evaluate(() => { const el = document.querySelector('.dc-body'); return el.scrollHeight - el.clientHeight; });
  console.log('compare scroll', extra);
  await p.setViewportSize({ width: 393, height: 852 + extra }); await p.waitForTimeout(2500);
  await snap('3-compare-tall'); await p.setViewportSize({ width: 393, height: 852 });
}
if (!only || only === 'map') {
  await home();
  await p.getByText('Map', { exact: true }).last().click();
  // The spots arrive after the map: wait for a count above 0 (re-pick 'All' if the first load came back empty).
  const count = async () => Number((await p.locator('text=/spots to explore/').first().innerText().catch(() => '')).match(/\d+/)?.[0] ?? 0)
    || Number((await p.evaluate(() => document.body.innerText.match(/(\d+)\s*spots to explore/)?.[1] ?? 0)));
  for (let i = 0; i < 12 && !(await count()); i++) {
    await p.waitForTimeout(2000);
    if (i === 4) { await p.getByText('Today', { exact: true }).first().click().catch(() => {}); await p.waitForTimeout(1500); await p.getByText('All', { exact: true }).first().click().catch(() => {}); }
  }
  console.log('spots', await count());
  await p.waitForTimeout(4000);
  await snap('4-map-0');
  await p.locator('text=/spots to explore/').first().click().catch(() => {}); await p.waitForTimeout(3000);
  await snap('4-map-1');
}
if (!only || only === 'ranks') {
  await home();
  await p.getByText('Ranks', { exact: true }).last().click(); await p.waitForTimeout(3000);
  await p.getByText('Week', { exact: true }).click().catch(() => {}); await p.waitForTimeout(7000);
  await snap('5-ranks-0');
  await p.locator('button:has-text("Cities")').first().click().catch(e => console.log('cities', e.message.split('\n')[0])); await p.waitForTimeout(7000);
  await snap('5-ranks-1');
}
await b.close();
