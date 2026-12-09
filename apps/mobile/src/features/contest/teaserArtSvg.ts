/**
 * The guessing teaser's art (2026-12-10, owner's direction A): the three options side by side, equal width, a "?" on
 * each; original drawings made for Hilads (no licence involved). One SVG string for the app (SvgXml) and the web
 * (apps/web/src/components/contest/teaserArtSvg.js is a copy: keep both the same). Fixed colors: the card is the same
 * object in light and dark. Panels: rice terraces + lantern, Fuji + torii, papel picado + cactus + stepped pyramid.
 */
const PANELS = [
  `<defs><linearGradient id="tzva" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#FFC56B"/><stop offset="1" stop-color="#FF8F5A"/></linearGradient></defs><rect width="100" height="160" fill="url(#tzva)"/><circle cx="70" cy="38" r="13" fill="#FFF1C9"/><path d="M0 92 Q30 70 60 86 T100 80 V160 H0Z" fill="#7FB069"/><path d="M0 108 Q35 92 70 104 T100 100 V160 H0Z" fill="#5E9A55"/><path d="M0 128 Q40 114 100 122 V160 H0Z" fill="#3F7D45"/><path d="M6 112 H40 M10 118 H52 M60 108 H96" stroke="#A9D18E" stroke-width="2"/><path d="M22 30 v8" stroke="#2B1A12" stroke-width="1.5"/><ellipse cx="22" cy="48" rx="9" ry="11" fill="#E8392B"/><rect x="17" y="36" width="10" height="3" rx="1" fill="#FFD84A"/><rect x="17" y="57" width="10" height="3" rx="1" fill="#FFD84A"/>`,
  `<defs><linearGradient id="tzja" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#9FD3F0"/><stop offset="1" stop-color="#FCD5E0"/></linearGradient></defs><rect width="100" height="160" fill="url(#tzja)"/><path d="M8 112 L50 52 L92 112Z" fill="#6E7FA8"/><path d="M38 69 L50 52 L62 69 L56 66 L50 72 L44 66Z" fill="#FFFFFF"/><rect y="110" width="100" height="50" fill="#7DB6D8"/><rect x="26" y="88" width="48" height="5" rx="2" fill="#D93A2B"/><rect x="30" y="97" width="40" height="3" fill="#D93A2B"/><rect x="33" y="92" width="4" height="34" fill="#D93A2B"/><rect x="63" y="92" width="4" height="34" fill="#D93A2B"/><circle cx="12" cy="30" r="6" fill="#FFB3C7"/><circle cx="20" cy="24" r="5" fill="#FFB3C7"/><circle cx="8" cy="22" r="4" fill="#FFB3C7"/><circle cx="90" cy="40" r="5" fill="#FFB3C7"/>`,
  `<defs><linearGradient id="tzma" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#FF6F91"/><stop offset="1" stop-color="#FFB25B"/></linearGradient></defs><rect width="100" height="160" fill="url(#tzma)"/><path d="M0 22 H100 V32 L92 38 L84 32 L76 38 L68 32 L60 38 L52 32 L44 38 L36 32 L28 38 L20 32 L12 38 L4 32 L0 36Z" fill="#2FB5A8"/><path d="M0 42 H100 V50 L92 55 L84 50 L76 55 L68 50 L60 55 L52 50 L44 55 L36 50 L28 55 L20 50 L12 55 L4 50 L0 53Z" fill="#FFD84A"/><path d="M0 112 Q50 98 100 110 V160 H0Z" fill="#E9A15C"/><rect x="52" y="84" width="40" height="8" fill="#C0703D"/><rect x="56" y="76" width="32" height="8" fill="#C0703D"/><rect x="61" y="68" width="22" height="8" fill="#C0703D"/><rect x="66" y="61" width="12" height="7" fill="#C0703D"/><rect x="18" y="78" width="9" height="44" rx="4.5" fill="#3F8A55"/><rect x="8" y="88" width="7" height="18" rx="3.5" fill="#3F8A55"/><rect x="10" y="102" width="12" height="5" rx="2.5" fill="#3F8A55"/><rect x="30" y="84" width="7" height="16" rx="3.5" fill="#3F8A55"/><rect x="24" y="96" width="12" height="5" rx="2.5" fill="#3F8A55"/>`,
];
const Q = (x: number, y: number, s: number, r: number) =>
  `<g transform="translate(${x} ${y}) rotate(${r}) scale(${s})"><rect x="-13" y="-17" width="26" height="34" rx="6" fill="#FFD84A"/><text x="0" y="7.5" text-anchor="middle" font-weight="900" font-size="21" fill="#2B1A12">?</text></g>`;

/** One panel cropped (slice) to the box x,y,w,h: a transform + a clip (no nested <svg>: the app's renderer misplaces them).
 *  The clip ids carry the size: two triptychs of different sizes on one web page would otherwise share the first one's clips. */
const panel = (i: number, x: number, w: number, h: number, vy: number, vh: number, id: string): string => {
  const k = Math.max(w / 100, h / vh), tx = x + (w - 100 * k) / 2, ty = (h - vh * k) / 2 - vy * k;
  return `<clipPath id="${id}${i}"><rect x="${x}" y="0" width="${w}" height="${h}"/></clipPath><g clip-path="url(#${id}${i})"><g transform="translate(${tx} ${ty}) scale(${k})">${PANELS[i]}</g></g>`;
};

/** The band: W×H (a card's top, the Trip screen's header), the three panels and a "?" on each. */
export function teaserBand(W: number, H: number): string {
  const w = W / 3, s = Math.min(1.15, Math.max(0.8, H / 100));
  const panels = PANELS.map((_, i) => panel(i, i * w, w, H, 20, 120, `tzb${Math.round(W)}x${Math.round(H)}_`)).join('');
  const qs = [-6, 4, -3].map((r, i) => Q(w * i + w / 2, H * 0.46, s, r)).join('');
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="${H}" viewBox="0 0 ${W} ${H}" preserveAspectRatio="xMidYMid slice">${panels}<path d="M${w} 0V${H}M${2 * w} 0V${H}" stroke="#FFF5EA" stroke-width="3"/>${qs}</svg>`;
}

/** The thumbnail (the small strip): three slivers, one "?". */
export function teaserThumb(S: number): string {
  const w = S / 3;
  const panels = PANELS.map((_, i) => panel(i, i * w, w, S, 30, 100, `tzt${Math.round(S)}_`)).join('');
  return `<svg xmlns="http://www.w3.org/2000/svg" width="${S}" height="${S}" viewBox="0 0 ${S} ${S}">${panels}<path d="M${w} 0V${S}M${2 * w} 0V${S}" stroke="#FFF5EA" stroke-width="2"/>${Q(S / 2, S / 2, S / 64, -4)}</svg>`;
}
