// The Play Install Referrer → the campaign that led to the install (tracking item 4, 2026-12-04).
// No imports: node --test loads it (installReferrer.test.mjs).

export interface InstallAttribution {
  [k: string]: string;
  install_source: string;
}

const KEYS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid', 'fbclid', 'ttclid', 'ref', 'hilads_action', 'hilads_city'];

/**
 * Play's referrer is a query string ("utm_source=tiktok&utm_medium=paid&ttclid=…"), sometimes
 * URL-encoded once more. An install from the store's own search reads
 * "utm_source=google-play&utm_medium=organic". No referrer → install_source 'none'.
 */
export function parseInstallReferrer(raw: string | null | undefined): InstallAttribution {
  let text = String(raw ?? '').trim();
  if (/%3D|%26/i.test(text)) {
    try { text = decodeURIComponent(text); } catch { /* keep as is */ }
  }
  const out: InstallAttribution = { install_source: 'none' };
  if (!text) return out;
  const p = new URLSearchParams(text);
  for (const k of KEYS) {
    const v = p.get(k);
    if (v) out[k] = v.slice(0, k.endsWith('clid') ? 120 : 80);
  }
  out.install_source = (out.utm_source ?? (out.ttclid ? 'tiktok' : out.fbclid ? 'meta' : out.gclid ? 'google' : 'other')).toLowerCase();
  return out;
}
