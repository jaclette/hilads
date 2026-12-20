/**
 * "Translate" for what players write (owner, 2026-12-20): chat messages, comments, photo captions, Hi answers and
 * bios. No on-device translation yet (paused, docs/translation/2026-12-20-on-device-findings.md): the link hands the
 * text to Google Translate. Nothing is sent to our backend.
 *
 * - Builds from 2.2.7 on (expo-web-browser in the binary): https://translate.google.com/?sl=auto&tl={app language}
 *   &text=…&op=translate in the in-app browser (Chrome Custom Tabs on Android, the Safari view on iOS); the player
 *   stays in Hilads. The share sheet only if the browser cannot open.
 * - Older builds (no module; the same JS reaches them by update): iOS opens that URL (Safari or the Google Translate
 *   app both read ?text=); Android the OS share sheet, as the chat menu since July. The Google Translate app catches
 *   translate.google.com links and drops ?text= (it opened blank, 890d1f5f3).
 *
 * Shown only when the text looks like another language than the app's: never on my own text, on emoji-only or very
 * short text. The language guess is a small word list (no native module): a sure match to the app language hides the
 * link; no guess on a real sentence (3+ words) still shows it, with sl=auto.
 */
import { Platform, Share, Linking } from 'react-native';
import { requireOptionalNativeModule } from 'expo';
import i18n from '@/i18n';

const MAX = 500;

/** Google Translate's code for our app language. */
function gtTarget(lang: string): string {
  const map: Record<string, string> = { 'zh-hans': 'zh-CN', 'zh-hant': 'zh-TW', fil: 'tl', 'pt-br': 'pt', 'pt-pt': 'pt' };
  return map[lang] || (lang || 'en').split('-')[0] || 'en';
}

/** Our app language reduced to what guessLang returns. */
function base(lang: string): string {
  if (lang === 'fil') return 'tl';
  if (lang.startsWith('zh')) return 'zh';
  return (lang || 'en').split('-')[0];
}

// Common short words per Latin-script language; Indonesian and Tagalog include chat spellings
// (Indonesian slang often reads as Malay or Javanese: it all counts as id here).
const WORDS: Record<string, string[]> = {
  en: ['the','a','an','and','is','are','be','was','were','you','my','this','that','with','for','it','of','to','have','has','in','on','at','i','me','we','they','so','just','what','who','your','its','it’s',"it's",'not','but','from','very','really','love','here','there','today','best','good','can','will','do','did','got','like','one','our','all'],
  es: ['el','la','los','las','de','que','y','en','un','una','es','por','con','para','mi','me','muy','pero','del','al','lo','yo','como','más','soy','amo'],
  fr: ['le','la','les','de','des','et','est','un','une','je','tu','pour','que','qui','pas','avec','sur','dans','mais','ce','c’est',"c'est",'il','très','du'],
  pt: ['o','a','os','as','de','que','e','em','um','uma','não','com','para','muito','meu','minha','é','do','da','eu','você','mas','isso'],
  it: ['il','lo','la','gli','di','che','e','è','un','una','per','con','non','sono','mi','ma','molto','questo','del','della'],
  de: ['der','die','das','und','ist','ich','nicht','ein','eine','mit','zu','auf','für','sehr','auch','es','du','wir','den','dem'],
  nl: ['de','het','een','en','is','ik','niet','van','met','op','voor','dat','zijn','je','maar','ook','heel','wat'],
  id: ['yang','dan','di','ini','itu','aku','saya','kamu','ada','ke','dari','gak','ga','nggak','tidak','udah','sudah','banget','bgt','sih','dong','ya','juga','mau','lagi','kok','makasih','terima','kasih','wkwk','wkwkwk','apa','siapa','enak','mantap','deket','sama','buat','kalau','kalo','belum','yg'],
  vi: ['là','của','và','không','có','mình','tôi','bạn','quá','này','đi','ăn','được','rất','với','cho','lại','những','ngon','đẹp','quán'],
  tl: ['ang','ng','mga','sa','ako','ko','mo','ka','na','ba','po','yung','ito','dito','siya','tayo','kayo','niyo','sino','ano','saan','salamat','kain','ganda','sarap','naman','talaga','lang','din','rin','hindi','wala','may','kanina','ngayon'],
};
const LATIN = /[a-zà-ÿăâđêôơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ]/i;
const VIET = /[ăđơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ]/i;

/** A guess at the text's language, or null when unsure. */
export function guessLang(text: string): string | null {
  const s = text.normalize('NFC');
  if (/[぀-ヿ]/.test(s)) return 'ja';
  if (/[가-힯]/.test(s)) return 'ko';
  if (/[一-鿿]/.test(s)) return 'zh';
  if (/[฀-๿]/.test(s)) return 'th';
  if (/[؀-ۿ]/.test(s)) return 'ar';
  if (/[ऀ-ॿ]/.test(s)) return 'hi';
  if (/[Ѐ-ӿ]/.test(s)) return 'ru';
  const words = s.toLowerCase().match(/[\p{L}’']+/gu) ?? [];
  // Vietnamese: most words carry its letters (an English line naming Phở Gia Truyền stays English).
  if (words.length && words.filter(w => VIET.test(w)).length / words.length >= 0.4) return 'vi';
  const score: Record<string, number> = {};
  for (const w of words) for (const [lang, list] of Object.entries(WORDS)) if (list.includes(w)) score[lang] = (score[lang] ?? 0) + 1;
  const ranked = Object.entries(score).sort((a, b) => b[1] - a[1]);
  if (!ranked.length) return null;
  const [top, second] = ranked;
  if (second && second[1] === top[1]) {
    // A tie: English wins when it is one of them (most of what players write), else unsure.
    return ranked.some(([l, n]) => l === 'en' && n === top[1]) ? 'en' : null;
  }
  return top[0];
}

/** Whether to offer "Translate" on this text for the current app language. */
export function canTranslate(text: string | null | undefined, opts: { mine?: boolean } = {}): boolean {
  if (!text || opts.mine) return false;
  const letters = text.replace(/[^\p{L}]/gu, '');
  const nonLatin = letters.length > 0 && !LATIN.test(letters);
  if (letters.length < (nonLatin ? 2 : 8)) return false;
  const words = text.match(/\p{L}+/gu) ?? [];
  if (!nonLatin && words.length < 2) return false;
  const lang = guessLang(text);
  if (lang) return lang !== base(i18n.language);
  return nonLatin || new Set(words.map(w => w.toLowerCase())).size >= 3;
}

/** The in-app browser (expo-web-browser), only in builds from 2.2.7 on (runtime 2.2.7); null on older binaries. */
function inAppBrowser(): typeof import('expo-web-browser') | null {
  if (!requireOptionalNativeModule('ExpoWebBrowser')) return null;
  // eslint-disable-next-line @typescript-eslint/no-require-imports
  return require('expo-web-browser') as typeof import('expo-web-browser');
}

/** Hands the text to Google Translate (see the file comment). */
export function openTranslate(text: string): void {
  const t = text.trim().slice(0, MAX);
  if (!t) return;
  const share = () => { Share.share({ message: t }).catch(() => {}); };
  const url = `https://translate.google.com/?sl=auto&tl=${gtTarget(i18n.language)}&text=${encodeURIComponent(t)}&op=translate`;
  const browser = inAppBrowser();
  if (browser) {
    // 2.2.7+: the page inside the app (Chrome Custom Tabs / Safari view), closed with its button; the share sheet only
    // when the browser cannot open (no browser on the phone).
    browser.openBrowserAsync(url, { showTitle: false, enableBarCollapsing: true, createTask: false }).catch(share);
    return;
  }
  if (Platform.OS === 'android') { share(); return; }
  Linking.openURL(url).catch(share);
}
