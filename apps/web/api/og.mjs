/**
 * Vercel serverless function - dynamic OG image generation.
 *
 *   GET /api/og?type=challenge&date=<YYYY-MM-DD> (hilads.live/challenge/{date}-{slug}: its countries' top photos)
 *   GET /api/og?type=today&d=<YYYY-MM-DD>   (the /today page's Daily Challenge)
 *   GET /api/og?type=proof&id=<16-hex>      (hilads.live/p/{id}: the share card)
 *   GET /api/og?type=spot&id=<16-hex>       (hilads.live/s/{id})
 *   GET /api/og?type=day&id=<YYYY-MM-DD>    (hilads.live/d/{date})
 *   GET /api/og?ping=1     -> returns the build marker (deploy verification)
 *   GET /api/og?...&debug=1 -> returns the real error+stack on failure (not a 302)
 *
 * Returns a 1200x630 PNG, the og:image of the server-rendered pages. Anything
 * else (or a failure) is the static mosaic, public/og/og-default.png (made from
 * FallbackCard: `node scripts/og-default.mjs`).
 * WhatsApp, iMessage, Twitter, Slack, etc. fetch this URL directly.
 *
 * WHY .mjs + NO top-level imports + React.createElement (NOT JSX):
 * This started life as api/og.tsx and 500'd with FUNCTION_INVOCATION_FAILED on
 * EVERY request - even ?ping, which does no work. That means the crash was at
 * MODULE LOAD, before the handler ran. On this Vite (non-Next) project, the
 * sibling .mjs functions (sitemap, prerender) load fine but the lone .tsx one
 * never did - Vercel's handling of a .tsx + JSX + top-level-import function here
 * is the unknown. So we remove every variable:
 *   - .mjs  -> Node runs it natively, no TS/JSX compile step.
 *   - no top-level imports -> the module cannot throw at load; the handler
 *     ALWAYS runs (so ?ping / ?debug always work).
 *   - react + @vercel/og imported DYNAMICALLY inside the guarded try, so a
 *     failure there becomes a clean 302 -> static card, never a 500.
 * An og:image must never 500 (a 500 = a broken link preview).
 *
 * OG images are NOT an SEO ranking factor - impact is social-share previews only.
 */

const API_BASE  = process.env.HILADS_API_BASE || 'https://api.hilads.live';  // override: local testing only
const SITE_BASE = 'https://hilads.live';

// Bump on each deploy so `?ping=1` confirms which build is actually live.
const OG_BUILD = 'og-v10-jpeg-pp';

// Brand tokens - kept in sync with apps/web/src/index.css :root vars.
const BG     = '#0d0b09';
const TEXT   = '#ede9e5';
const MUTED  = '#968880';
const MUTED2 = '#635650';
const BORDER = '#272018';
const ACCENT    = '#FF7A3C';   // bright orange (icon glow / dots)
const ACCENT_DR = '#C24A38';   // deep red-orange (CTA)
const ACCENT_AM = '#B87228';   // gradient end

const W = 1200;
const H = 630;

// JSX factory - assigned from the dynamically-imported React at the top of the
// handler (before any card is built). Module-scoped so the builder helpers can
// reference it without threading it through every call.
let h = null;

// ── Data fetcher (1.5 s timeout; null on failure, never throws) ───────────────
async function fetchJson(url, ms = 1500) {
  const ctrl = new AbortController();
  const t = setTimeout(() => ctrl.abort(), ms);
  try {
    // themes=2: the themes v2 keys (the API answers v1 keys without it); themesRev=4: get_around.
    const r = await fetch(url + (url.includes('?') ? '&' : '?') + 'themes=2&themesRev=4', { signal: ctrl.signal, headers: { Accept: 'application/json' } });
    if (!r.ok) return null;
    return await r.json();
  } catch {
    return null;
  } finally {
    clearTimeout(t);
  }
}

/**
 * A photo for the card, small: the API's JPEG thumbnail of an uploaded photo (a tile ~13 KB, w=1080 ~70 KB) instead
 * of the full original, so the card renders fast and stays light (SEO audit 2026-12-03). Other URLs as they are.
 */
function ogPhoto(url, w = null) {
  const m = String(url ?? '').match(/(?:\/|[?&]f=)([a-f0-9]{32}\.(?:jpe?g|png|webp))(?=$|[&#?])/i);
  return m ? `${API_BASE}/api/v1/img-thumb?f=${m[1].toLowerCase()}${w ? `&w=${w}` : ''}` : url;
}

function cityFlag(country) {
  if (!country || country.length !== 2) return '';
  const cc = country.toUpperCase();
  return [...cc].map(c => String.fromCodePoint(0x1F1E6 + (c.charCodeAt(0) - 65))).join('');
}

// ── Shared chrome ─────────────────────────────────────────────────────────────
function HiladsMark(size = 88) {
  const s = (n) => (n * size) / 64;
  return h('div', {
    style: {
      width: size, height: size, borderRadius: s(15),
      background: `linear-gradient(135deg, ${ACCENT} 0%, ${ACCENT_DR} 50%, ${ACCENT_AM} 100%)`,
      position: 'relative', display: 'flex', flexShrink: 0,
    },
  },
    h('div', { style: { position: 'absolute', left: s(9),  top: s(13), width: s(8),  height: s(38), borderRadius: s(2.5), background: '#fff' } }),
    h('div', { style: { position: 'absolute', left: s(26), top: s(13), width: s(8),  height: s(38), borderRadius: s(2.5), background: '#fff' } }),
    h('div', { style: { position: 'absolute', left: s(17), top: s(28), width: s(9),  height: s(6),  borderRadius: s(2),   background: '#fff' } }),
    h('div', { style: { position: 'absolute', left: s(43), top: s(25), width: s(8),  height: s(26), borderRadius: s(2.5), background: '#fff' } }),
    h('div', { style: { position: 'absolute', left: s(47 - 5.5), top: s(15 - 5.5), width: s(11), height: s(11), borderRadius: s(5.5), background: '#fff' } }),
  );
}

function URLFooter(path) {
  return h('div', {
    style: { position: 'absolute', bottom: 40, right: 50, fontSize: 22, color: MUTED2, fontWeight: 500 },
  }, `hilads.live${path}`);
}

// ── Surface 4: Daily Challenge card (/today) ──────────────────────────────────
function TodayCard({ challenge }) {
  return h('div', {
    style: {
      width: W, height: H, display: 'flex', flexDirection: 'column',
      background: `radial-gradient(ellipse 80% 50% at 50% 0%, rgba(194,74,56,0.18) 0%, transparent 60%), ${BG}`,
      padding: 60, color: TEXT, position: 'relative',
    },
  },
    h('div', { style: { display: 'flex', alignItems: 'center', gap: 18 } },
      HiladsMark(72),
      h('div', { style: { display: 'flex', fontSize: 22, color: MUTED2, fontWeight: 600 } }, 'hilads.live'),
    ),
    h('div', { style: { flex: 1, display: 'flex', flexDirection: 'column', justifyContent: 'center', gap: 24 } },
      h('div', {
        style: {
          alignSelf: 'flex-start', display: 'flex', background: 'rgba(255,122,60,0.15)',
          border: `1.5px solid ${ACCENT}`, borderRadius: 999, padding: '8px 20px',
          fontSize: 24, fontWeight: 800, color: ACCENT, letterSpacing: 1,
        },
      }, '🔥 DAILY CHALLENGE'),
      h('div', {
        style: { display: 'flex', fontSize: 62, lineHeight: 1.08, fontWeight: 800, letterSpacing: -2, color: TEXT, maxHeight: 280, overflow: 'hidden' },
      }, challenge.text),
      h('div', { style: { display: 'flex', fontSize: 30, color: MUTED, fontWeight: 600 } }, 'One challenge, the whole world, 24 hours.'),
    ),
    URLFooter('/today'),
  );
}

// ── Sharing V1: proof / spot / day cards (the landscape share card) ───────────
// Photo full-height on the left; on the right the orange wave panel (as the map
// sheet and the share page): its left edge is the same asymmetric wave, turned
// on its side, rising over the photo; brand orange on the crest to terracotta
// under the white text (AA); the Hilads footer (logo, tagline, hilads.live/<path>).
// The 1200x630 sibling of the app's 1080x1920 story card.
const PHOTO_W = 556;
const WAVE_W  = 36;   // how far the wave's crest reaches into the photo
const PEEK_TOP = '#F2783A';
const PEEK_MID = '#C24E1C';
const PEEK_BOTTOM = '#A8401A';

/** The wave (reference path in a 360×30 box) turned on its side: along the height, the crest at the left. */
function waveEdgeSvg() {
  const X = (v) => +(v * WAVE_W / 30).toFixed(2);   // depth: the box's y
  const Y = (v) => +(v * H / 360).toFixed(2);        // along the edge: the box's x
  const d = `M${X(24)} 0 C${X(26)} ${Y(55)} ${X(2)} ${Y(85)} ${X(3)} ${Y(140)}`
    + ` C${X(4)} ${Y(195)} ${X(20)} ${Y(215)} ${X(19)} ${Y(262)}`
    + ` C${X(18)} ${Y(302)} ${X(9)} ${Y(328)} ${X(12)} ${H} L${WAVE_W + 1} ${H} L${WAVE_W + 1} 0Z`;
  const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${WAVE_W + 1}" height="${H}" viewBox="0 0 ${WAVE_W + 1} ${H}">`
    + `<defs><linearGradient id="g" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="${PEEK_TOP}"/><stop offset="1" stop-color="${PEEK_MID}"/></linearGradient></defs>`
    + `<path d="${d}" fill="url(#g)"/></svg>`;
  return `data:image/svg+xml;base64,${Buffer.from(svg).toString('base64')}`;
}

function ShareCard({ photo, kicker, title, lines, badge, path }) {
  const panelX = PHOTO_W;
  return h('div', { style: { width: W, height: H, display: 'flex', position: 'relative', background: BG, color: '#fff' } },
    h('div', { style: { position: 'absolute', left: 0, top: 0, width: PHOTO_W, height: H, display: 'flex', background: '#1e1812' } },
      photo ? h('img', { src: photo, width: PHOTO_W, height: H, style: { width: PHOTO_W, height: H, objectFit: 'cover' } }) : null,
      badge ? h('div', {
        style: { position: 'absolute', top: 28, left: 28, display: 'flex', padding: '8px 18px', borderRadius: 999,
                 background: '#B98A2E', color: '#fff', fontSize: 26, fontWeight: 800 },
      }, badge) : null,
    ),
    // A soft shadow under the wave's edge, then the edge itself.
    h('div', { style: { position: 'absolute', left: panelX - WAVE_W - 14, top: 0, width: WAVE_W + 14, height: H, display: 'flex',
                        background: 'linear-gradient(90deg, rgba(80,30,5,0) 0%, rgba(80,30,5,0.22) 100%)' } }),
    h('img', { src: waveEdgeSvg(), width: WAVE_W + 1, height: H, style: { position: 'absolute', left: panelX - WAVE_W, top: 0 } }),
    h('div', {
      style: { position: 'absolute', left: panelX, top: 0, width: W - panelX, height: H, display: 'flex', flexDirection: 'column', padding: '48px 50px 40px 44px',
               background: `linear-gradient(90deg, ${PEEK_MID} 0%, ${PEEK_BOTTOM} 100%)` },
    },
      kicker ? h('div', {
        style: { alignSelf: 'flex-start', display: 'flex', background: '#fff', borderRadius: 999, padding: '6px 18px', fontSize: 22, fontWeight: 800, color: PEEK_MID },
      }, kicker) : null,
      h('div', { style: { flex: 1, display: 'flex', flexDirection: 'column', justifyContent: 'center', gap: 18 } },
        h('div', { style: { display: 'flex', fontSize: title.length > 70 ? 38 : 46, lineHeight: 1.12, fontWeight: 800, letterSpacing: -1, maxHeight: 270, overflow: 'hidden', color: '#fff' } }, title),
        ...lines.filter(Boolean).map(l => h('div', { style: { display: 'flex', fontSize: 26, color: 'rgba(255,255,255,0.88)', fontWeight: 600 } }, l)),
      ),
      h('div', { style: { display: 'flex', alignItems: 'center', gap: 14 } },
        // The mark on a white tile (its own orange would melt into the panel).
        h('div', { style: { display: 'flex', padding: 4, borderRadius: 15, background: '#fff' } }, HiladsMark(44)),
        h('div', { style: { display: 'flex', flexDirection: 'column' } },
          // SPEC 10.1: share cards say why Hilads is unique.
          h('div', { style: { display: 'flex', fontSize: 22, color: '#fff', fontWeight: 700 } }, 'Same challenge. Different worlds.'),
          h('div', { style: { display: 'flex', fontSize: 20, color: 'rgba(255,255,255,0.88)', fontWeight: 600 } }, `hilads.live${path}`),
        ),
      ),
    ),
  );
}

function themeKicker(theme, special) {
  const name = theme && theme.key === 'special' && special && special.name ? special.name : theme && theme.name;
  return name ? `Daily Challenge · ${name}` : 'Daily Challenge';
}

/** The bundled cover of a theme (a special day without a cover: its own when bundled, else Only here's). */
function themeCoverUrl(theme, special) {
  if (!theme) return null;
  if (theme.key !== 'special') return `${SITE_BASE}/covers/${theme.key}.jpg`;
  const id = special && special.id ? special.id.replace(/-\d{4}$/, '') : '';
  return `${SITE_BASE}/covers/${['halloween'].includes(id) ? id : 'only_here'}.jpg`;
}

// ── Font: Be Vietnam Pro, the app's (semibold + extra bold; Vietnamese and
// Latin extended answers). Fetched once per instance; any failure keeps
// @vercel/og's default font, never a broken image. ─────────────────────────────
let fontsPromise = null;
function loadFonts() {
  fontsPromise ??= Promise.all([600, 800].flatMap(weight => ['latin', 'latin-ext', 'vietnamese'].map(async subset => {
    const ctrl = new AbortController();
    const t = setTimeout(() => ctrl.abort(), 1500);
    try {
      const r = await fetch(`https://cdn.jsdelivr.net/fontsource/fonts/be-vietnam-pro@latest/${subset}-${weight}-normal.woff`, { signal: ctrl.signal });
      return r.ok ? { name: 'Be Vietnam Pro', data: await r.arrayBuffer(), weight, style: 'normal' } : null;
    } catch {
      return null;
    } finally {
      clearTimeout(t);
    }
  }))).then(list => {
    const fonts = list.filter(Boolean);
    if (fonts.length < 6) fontsPromise = null;   // retry on the next image
    return fonts.length ? fonts : undefined;
  });
  return fontsPromise;
}

// ── Mosaic: a challenge's countries side by side (and the static fallback) ───
// Light, like the app: the tagline on top, one photo per country (its top
// photo) with the flag, the country and its answer, the question at the bottom.
const CREAM = '#FBF6F0';
const INK   = '#241A12';
const INK2  = '#6E5D4E';
const TILES = 5;

function MosaicCard({ tiles, bottom }) {
  return h('div', { style: { width: W, height: H, display: 'flex', flexDirection: 'column', background: CREAM, color: INK, padding: '38px 46px 34px' } },
    h('div', { style: { display: 'flex', alignItems: 'center', gap: 18, height: 64 } },
      HiladsMark(56),
      h('div', { style: { display: 'flex', flex: 1, fontSize: 40, fontWeight: 800, letterSpacing: -1 } }, 'Play local. Compare global.'),
      h('div', { style: { display: 'flex', fontSize: 22, color: INK2, fontWeight: 600 } }, 'hilads.live'),
    ),
    h('div', { style: { display: 'flex', gap: 12, height: 340, marginTop: 24 } },
      ...tiles.map(t => h('div', { style: { flex: 1, display: 'flex', position: 'relative', borderRadius: 20, overflow: 'hidden', background: '#F3EAE0' } },
        h('img', { src: t.src, width: 400, height: 340, style: { width: '100%', height: 340, objectFit: 'cover' } }),
        h('div', {
          style: { position: 'absolute', left: 0, right: 0, bottom: 0, display: 'flex', flexDirection: 'column', padding: '40px 14px 12px',
                   background: 'linear-gradient(180deg, rgba(0,0,0,0) 0%, rgba(0,0,0,0.72) 100%)', color: '#fff' },
        },
          h('div', { style: { display: 'flex', fontSize: tiles.length > 3 ? 22 : 26, fontWeight: 800 } }, t.label),
          t.answer ? h('div', { style: { display: 'flex', fontSize: tiles.length > 3 ? 20 : 24, fontWeight: 600, opacity: 0.95, maxHeight: 54, overflow: 'hidden' } }, t.answer) : null,
        ),
      )),
    ),
    h('div', {
      style: { display: 'flex', flex: 1, alignItems: 'center', marginTop: 18, fontSize: bottom.length > 70 ? 36 : 44, lineHeight: 1.15,
               fontWeight: 800, letterSpacing: -1, overflow: 'hidden' },
    }, bottom),
  );
}

const countryNames = (() => {
  try { return new Intl.DisplayNames(['en'], { type: 'region' }); } catch { return null; }
})();

function countryLabel(cc, fallback) {
  const name = cc && countryNames ? countryNames.of(cc.toUpperCase()) : null;
  return `${cityFlag(cc)} ${name || fallback || ''}`.trim();
}

/** The static fallback (public/og/og-default.png): the daily themes' covers as a mosaic. */
function FallbackCard() {
  const themes = [['taste', 'Taste'], ['night_out', 'Night out'], ['sip', 'Drinks'], ['local_find', 'Local find'], ['hidden_gem', 'Hidden gem']];
  return MosaicCard({
    tiles: themes.map(([cover, name]) => ({ src: `${SITE_BASE}/covers/${cover}.jpg`, label: name })),
    bottom: 'One challenge a day, the same in every city.',
  });
}

// ── Public passport (/pp/{username}): the passport, not one of its photos ─────
// Cream page: the player's best photos as three tilted polaroids on the left; on the right the kicker, the
// handle, "Local of Saigon", the photos and stamps, the 7 theme stamps; the Hilads footer.
const STAMP_COLORS = { hidden_gem: '#1F7A6E', taste: '#C2452B', get_around: '#2F5FC2', local_find: '#8A5A12',
  night_out: '#5B3FB8', sip: '#B8306A', only_here: '#3E7A2E' };

function PassportCard({ data }) {
  const u = data.user, city = data.city;
  const photos = (data.photos || []).slice(0, 3);
  const tilt = [-6, 5, -3], pos = [[40, 44], [306, 34], [172, 318]];
  const stamps = new Set(data.stamps || []);
  return h('div', { style: { width: W, height: H, display: 'flex', position: 'relative', background: CREAM, color: INK } },
    ...photos.map((p, i) => h('div', {
      style: { position: 'absolute', left: pos[i][0], top: pos[i][1], width: 220, height: 262, display: 'flex', flexDirection: 'column',
               background: '#fff', padding: '12px 12px 0', borderRadius: 6, transform: `rotate(${tilt[i]}deg)`,
               boxShadow: '0 10px 24px rgba(90,52,24,0.22)' },
    },
      h('img', { src: ogPhoto(p.photoUrl), width: 196, height: 196, style: { width: 196, height: 196, objectFit: 'cover', borderRadius: 3 } }),
      h('div', { style: { display: 'flex', justifyContent: 'center', paddingTop: 10, fontSize: 21, fontWeight: 800, color: INK } }, p.theme?.name || ''),
    )),
    h('div', { style: { position: 'absolute', left: 600, top: 0, width: W - 600, height: H, display: 'flex', flexDirection: 'column', padding: '56px 56px 44px 20px' } },
      h('div', { style: { display: 'flex', fontSize: 22, fontWeight: 800, letterSpacing: 4, color: '#C24A38' } }, 'MY HILADS PASSPORT'),
      h('div', { style: { flex: 1, display: 'flex', flexDirection: 'column', justifyContent: 'center', gap: 14 } },
        h('div', { style: { display: 'flex', fontSize: (u.username || '').length > 14 ? 50 : 62, fontWeight: 800, letterSpacing: -1.5 } }, `@${u.username}`),
        city ? h('div', { style: { display: 'flex', fontSize: 30, fontWeight: 700, color: INK2 } },
          `${cityFlag(city.country)} ${u.local ? 'Local of' : 'Playing in'} ${city.short || city.name}`) : null,
        h('div', { style: { display: 'flex', fontSize: 28, fontWeight: 700, color: INK } },
          `${data.stats?.photos ?? 0} photos · ${data.stats?.stamps ?? 0} of 7 stamps`),
        h('div', { style: { display: 'flex', gap: 12, marginTop: 8 } },
          ...Object.entries(STAMP_COLORS).map(([k, c]) => h('div', {
            style: { width: 40, height: 40, borderRadius: 20, display: 'flex', background: stamps.has(k) ? c : 'transparent',
                     border: stamps.has(k) ? `3px solid ${c}` : '3px dashed #D9C8B8' },
          }))),
      ),
      h('div', { style: { display: 'flex', alignItems: 'center', gap: 14 } },
        HiladsMark(48),
        h('div', { style: { display: 'flex', flexDirection: 'column' } },
          h('div', { style: { display: 'flex', fontSize: 22, color: INK, fontWeight: 700 } }, 'How many can you get in your city?'),
          h('div', { style: { display: 'flex', fontSize: 20, color: INK2, fontWeight: 600 } }, `hilads.live/pp/${u.username}`),
        ),
      ),
    ),
  );
}

// ── Handler ───────────────────────────────────────────────────────────────────
export default async function handler(req, res) {
  const { type, id, ping, debug } = req.query || {};

  // Deploy-verification probe: returns instantly, touches nothing that can fail.
  // If this 200s with the marker, the new code is live and any remaining error is
  // inside the render path (visible via ?debug=1), not a stale deploy.
  if (ping) {
    res.statusCode = 200;
    res.setHeader('Content-Type', 'text/plain');
    res.end(OG_BUILD);
    return;
  }

  try {
    // Dynamic imports - deferred out of module scope so the module can never
    // crash at load. Any failure here lands in the catch -> 302 static card.
    const ReactMod = await import('react');
    const React = ReactMod.default || ReactMod;
    h = React.createElement;
    const { ImageResponse } = await import('@vercel/og');

    let element = null;
    let cacheMaxAge = 60;

    if (type === 'challenge' && typeof req.query.date === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(req.query.date)) {
      // A closed challenge: its countries' top photos (most photos first), the question below.
      const data = await fetchJson(`${API_BASE}/api/v1/daily/web/challenges/${req.query.date}?locale=en`, 2500);
      const rows = (data?.countries ?? []).filter(r => r.photo?.url).slice(0, TILES);
      if (rows.length) {
        element = MosaicCard({
          tiles: rows.map(r => ({ src: ogPhoto(r.photo.url), label: countryLabel(r.country, r.photo.city), answer: r.answer })),
          bottom: data.challenge.question || data.challenge.text,
        });
        cacheMaxAge = 86400;   // closed: it only changes if a photo is removed
      }
    } else if (type === 'today') {
      // d pins the date, so the image never changes once rendered: cache it a day.
      const d = typeof req.query.d === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(req.query.d) ? req.query.d : null;
      const data = await fetchJson(d
        ? `${API_BASE}/api/v1/daily/challenges/${d}?limit=1`
        : `${API_BASE}/api/v1/daily/today`);
      if (data?.challenge?.text) {
        element = TodayCard({ challenge: data.challenge });
        cacheMaxAge = d ? 86400 : 300;
      }
    } else if (type === 'proof' && id && /^[a-f0-9]{16}$/.test(id)) {
      const data = await fetchJson(`${API_BASE}/api/v1/daily/proofs/${id}/share`);
      if (data?.challenge) {
        const p = data.proof;
        // Ranks as words, never "#1" (owner's rule 2026-11-26). Only the podium shows.
        const ORD = ['1st', '2nd', '3rd'];
        const rank = p && p.worldRank && p.worldRank <= 3 ? `${ORD[p.worldRank - 1]} in the world`
          : p && p.cityRank && p.cityRank <= 3 && p.city ? `${ORD[p.cityRank - 1]} in ${p.city.name}` : null;
        element = ShareCard({
          // A proof in review never shows its photo: the challenge's cover instead.
          photo: p ? ogPhoto(p.photoUrl, 1080) : (data.challenge.coverUrl || themeCoverUrl(data.challenge.theme, data.challenge.special)),
          kicker: themeKicker(data.challenge.theme, data.challenge.special),
          title: data.challenge.text,
          lines: p ? [p.city ? `${cityFlag(p.city.country)} ${p.city.name}` : null, p.user?.username ? `@${p.user.username} · ♥ ${p.voteCount}` : null] : [],
          badge: rank, path: `/p/${id}`,
        });
        cacheMaxAge = p ? 300 : 60;
      }
    } else if (type === 'spot' && id && /^[a-f0-9]{16}$/.test(id)) {
      const data = await fetchJson(`${API_BASE}/api/v1/spots/${id}`);
      if (data?.spot) {
        const sp = data.spot;
        element = ShareCard({
          photo: ogPhoto(sp.cover?.photoUrl, 1080) || null, kicker: 'Hilads spot', title: sp.name,
          lines: [sp.city ? `${cityFlag(sp.city.country)} ${sp.city.name}` : null, `♥ ${sp.votes}`, sp.cover?.by ? `Photo by @${sp.cover.by}` : null],
          badge: null, path: `/s/${id}`,
        });
        cacheMaxAge = 300;
      }
    } else if (type === 'day' && id && /^\d{4}-\d{2}-\d{2}$/.test(id)) {
      const data = await fetchJson(`${API_BASE}/api/v1/daily/challenges/${id}?scope=world&limit=30`);
      if (data?.challenge?.text) {
        const best = (data.proofs || []).slice().sort((a, b) => b.voteCount - a.voteCount)[0];
        element = ShareCard({
          photo: (best ? ogPhoto(best.photoUrl, 1080) : null) || data.challenge.coverUrl || themeCoverUrl(data.challenge.theme, data.challenge.special),
          kicker: themeKicker(data.challenge.theme, data.challenge.special), title: data.challenge.text,
          lines: [new Date(`${data.challenge.date}T12:00:00Z`).toLocaleDateString('en-US', { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' })],
          badge: null, path: `/d/${id}`,
        });
        cacheMaxAge = data.challenge.isActive ? 300 : 3600;
      }
    } else if (type === 'pp' && id && /^[a-z0-9_.-]{2,30}$/i.test(id)) {
      const data = await fetchJson(`${API_BASE}/api/v1/passport/${encodeURIComponent(id)}?locale=en`);
      if (data?.user?.username) {
        element = PassportCard({ data });
        cacheMaxAge = 3600;
      }
    }

    if (!element && type === 'default') {
      // The static mosaic's source (scripts/og-default.mjs renders it to public/og/og-default.png).
      element = FallbackCard();
    }
    if (!element) {
      res.statusCode = 302;
      res.setHeader('Location',      `${SITE_BASE}/og/og-default.png`);
      res.setHeader('Cache-Control', 'public, max-age=0, s-maxage=300, stale-while-revalidate=86400');
      res.end();
      return;
    }

    const ir  = new ImageResponse(element, { width: W, height: H, fonts: await loadFonts() });
    let buf = Buffer.from(await ir.arrayBuffer());
    // A JPEG, not the 800 KB PNG (SEO audit 2026-12-03): WhatsApp and others drop previews over ~300 KB.
    // sharp is a direct dependency; if it can't load, the PNG goes out as before.
    let mime = 'image/png';
    try {
      const sharp = (await import('sharp')).default;
      buf = await sharp(buf).jpeg({ quality: 82, mozjpeg: true }).toBuffer();
      mime = 'image/jpeg';
    } catch (e) {
      console.warn('[og] jpeg encode failed, sending png:', String(e));
    }
    res.statusCode = 200;
    res.setHeader('Content-Type',  mime);
    res.setHeader('Cache-Control', `public, max-age=0, s-maxage=${cacheMaxAge}, stale-while-revalidate=86400`);
    res.end(buf);
  } catch (err) {
    console.error('[og] failed:', String(err));
    // ?debug=1 surfaces the real error+stack as text so a curl can see WHY it
    // failed. Normal (scraper) requests get the 302 fallback to a valid preview.
    if (debug) {
      res.statusCode = 500;
      res.setHeader('Content-Type', 'text/plain');
      res.end(`[og ${OG_BUILD}] failed:\n${(err && err.stack) || String(err)}`);
      return;
    }
    res.statusCode = 302;
    res.setHeader('Location',      `${SITE_BASE}/og/og-default.png`);
    res.setHeader('Cache-Control', 'public, max-age=0, s-maxage=300, stale-while-revalidate=86400');
    res.end();
  }
}
