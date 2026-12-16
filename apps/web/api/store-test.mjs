/**
 * /join/store-test (2026-12-16, owner): which way of opening the store works from TikTok's and Instagram's in-app
 * browsers. TikTok's Android webview loads the https Google Play link as the Play WEBSITE inside the webview (no
 * Install): 26 store taps on 15 Dec, 0 installs. The owner opens this page from a bio link and taps each button.
 *
 * Not indexed (meta + X-Robots-Tag), no tracking (no PostHog, no Pixel, no error beacon), linked from nowhere. Every
 * Android button points at com.hilads.app with the same test referrer (no guess: a test install must not place one).
 * Under each button the page notes whether it went to the background within 2 s of the tap (the store app opened)
 * or stayed visible (it did not), so the result can be read on the phone without any tracking.
 */

const PKG = 'com.hilads.app'
const APPLE_ID = '6768905591'
const REFERRER = new URLSearchParams({
  utm_source: 'store_test', utm_medium: 'test', utm_campaign: 'store_test', utm_content: 'store_test', hilads_action: 'store_test',
}).toString()
const REF = encodeURIComponent(REFERRER)
const PLAY_HTTPS = `https://play.google.com/store/apps/details?id=${PKG}&referrer=${REF}`
const MARKET = `market://details?id=${PKG}&referrer=${REF}`
const INTENT_MARKET = `intent://details?id=${PKG}&referrer=${REF}#Intent;scheme=market;package=com.android.vending;S.browser_fallback_url=${encodeURIComponent(PLAY_HTTPS)};end`
const INTENT_HTTPS = `intent://play.google.com/store/apps/details?id=${PKG}&referrer=${REF}#Intent;scheme=https;package=com.android.vending;S.browser_fallback_url=${encodeURIComponent(PLAY_HTTPS)};end`
const APP_STORE_HTTPS = `https://apps.apple.com/app/id${APPLE_ID}?mt=8&ct=store_test`
const APP_STORE_ITMS = `itms-apps://apps.apple.com/app/id${APPLE_ID}?mt=8&ct=store_test`

const esc = (s) => String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')

const BUTTONS = [
  { group: 'Android', id: 'A', label: 'A. https://play.google.com link (today\'s /join)', href: PLAY_HTTPS },
  { group: 'Android', id: 'B', label: 'B. market://details', href: MARKET },
  { group: 'Android', id: 'C', label: 'C. intent:// scheme=market, package=com.android.vending, fallback https', href: INTENT_MARKET },
  { group: 'Android', id: 'D', label: 'D. https://play.google.com link, target="_blank"', href: PLAY_HTTPS, blank: true },
  { group: 'Android', id: 'E', label: 'E. extra: intent:// scheme=https (play.google.com), package=com.android.vending, fallback https', href: INTENT_HTTPS },
  { group: 'iPhone', id: 'F', label: 'F. https://apps.apple.com link (today\'s /join)', href: APP_STORE_HTTPS },
  { group: 'iPhone', id: 'G', label: 'G. itms-apps://apps.apple.com', href: APP_STORE_ITMS },
  { group: 'iPhone', id: 'H', label: 'H. https://apps.apple.com link, target="_blank"', href: APP_STORE_HTTPS, blank: true },
]

export function renderStoreTest(ua = '') {
  const groups = ['Android', 'iPhone'].map((g) => `<h2>${g}</h2>` + BUTTONS.filter((b) => b.group === g).map((b) =>
    `<div class="row"><a class="btn" data-id="${b.id}" href="${esc(b.href)}"${b.blank ? ' target="_blank" rel="noopener"' : ''}>${esc(b.label)}</a><div class="res" id="r-${b.id}">Not tapped yet</div></div>`).join('')).join('')
  return `<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow"><meta name="referrer" content="no-referrer"><title>Store test</title>
<style>
body{font:16px/1.4 system-ui,-apple-system,sans-serif;margin:0;padding:16px;background:#fff;color:#111}
h1{font-size:20px;margin:0 0 6px}h2{font-size:17px;margin:22px 0 8px}
p{margin:0 0 8px;color:#444;font-size:14px}
.row{margin:0 0 14px}
.btn{display:block;padding:14px;border-radius:12px;background:#E86520;color:#fff;font-weight:700;text-decoration:none;word-break:break-word}
.res{font-size:13px;color:#666;margin-top:4px}.ok{color:#0a7a2f;font-weight:700}.ko{color:#b00020;font-weight:700}
code{font-size:12px;word-break:break-all;color:#555}
</style></head><body>
<h1>Store test</h1>
<p>Tap one button, see whether the Play Store or App Store app opens with Install (or Open), come back here, then tap the next.
Under each button: "left the page" means this page went to the background within 2 seconds of the tap.</p>
<p>Browser: <b id="br">?</b></p>
<p><code>${esc(ua)}</code></p>
${groups}
<script>
(function(){
  var ua=navigator.userAgent||'';
  var br=/musical_ly|Bytedance|trill|TikTok/i.test(ua)?'TikTok in-app browser':/Instagram/i.test(ua)?'Instagram in-app browser':/FBAN|FBAV|FB_IAB/i.test(ua)?'Facebook in-app browser':'normal browser';
  document.getElementById('br').textContent=br+(/Android/i.test(ua)?' · Android':/iPhone|iPad|iPod/i.test(ua)?' · iPhone':'');
  var pending=null;
  function mark(id,ok,ms){var el=document.getElementById('r-'+id);if(!el)return;el.className='res '+(ok?'ok':'ko');
    el.textContent=(ok?'Left the page after '+ms+' ms (a store app probably opened)':'Stayed on the page for 2 s (no store app)')+' · '+new Date().toLocaleTimeString();}
  document.addEventListener('visibilitychange',function(){ if(document.hidden&&pending&&!pending.done){pending.done=true;clearTimeout(pending.t);mark(pending.id,true,Date.now()-pending.at);} });
  window.addEventListener('pagehide',function(){ if(pending&&!pending.done){pending.done=true;clearTimeout(pending.t);mark(pending.id,true,Date.now()-pending.at);} });
  document.addEventListener('click',function(e){ var a=e.target.closest&&e.target.closest('a.btn'); if(!a)return;
    if(pending&&!pending.done)clearTimeout(pending.t);
    var p={id:a.dataset.id,at:Date.now(),done:false}; pending=p;
    var el=document.getElementById('r-'+p.id); el.className='res'; el.textContent='Tapped, waiting 2 s…';
    p.t=setTimeout(function(){ if(!p.done){p.done=true;mark(p.id,false);} },2000); });
})();
</script>
</body></html>`
}

export default function handler(req, res) {
  res.setHeader('Content-Type', 'text/html; charset=utf-8')
  res.setHeader('Cache-Control', 'no-store')
  res.setHeader('X-Robots-Tag', 'noindex, nofollow')
  res.statusCode = 200
  res.end(renderStoreTest(String(req.headers?.['user-agent'] || '').slice(0, 300)))
}
