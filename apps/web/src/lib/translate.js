/**
 * "Translate" for what players write, as the app (apps/mobile/src/lib/translate.ts, 2026-12-20): chat messages,
 * comments, photo captions, Hi answers and bios. Opens Google Translate in a new tab (?sl=auto&tl=<app language>,
 * text cut to 500 characters); nothing goes to our backend. Shown only when the text looks like another language than
 * the app's: never on my own text, emoji-only or short text (a small word-list guess, kept in step with the app).
 */
import i18n from '../i18n'

const MAX = 500

/** Google Translate's code for our app language. */
function gtTarget(lang) {
  const map = { 'zh-hans': 'zh-CN', 'zh-hant': 'zh-TW', fil: 'tl', 'pt-br': 'pt', 'pt-pt': 'pt' }
  return map[lang] || (lang || 'en').split('-')[0] || 'en'
}

/** Our app language reduced to what guessLang returns. */
function base(lang) {
  if (lang === 'fil') return 'tl'
  if (lang.startsWith('zh')) return 'zh'
  return (lang || 'en').split('-')[0]
}

// Common short words per Latin-script language; Indonesian and Tagalog include chat spellings
// (Indonesian slang often reads as Malay or Javanese: it all counts as id here).
const WORDS = {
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
}
const LATIN = /[a-zà-ÿăâđêôơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ]/i
const VIET = /[ăđơưạảấầẩẫậắằẳẵặẹẻẽếềểễệỉịọỏốồổỗộớờởỡợụủứừửữựỳỵỷỹ]/i

/** A guess at the text's language, or null when unsure. */
export function guessLang(text) {
  const s = text.normalize('NFC')
  if (/[぀-ヿ]/.test(s)) return 'ja'
  if (/[가-힯]/.test(s)) return 'ko'
  if (/[一-鿿]/.test(s)) return 'zh'
  if (/[฀-๿]/.test(s)) return 'th'
  if (/[؀-ۿ]/.test(s)) return 'ar'
  if (/[ऀ-ॿ]/.test(s)) return 'hi'
  if (/[Ѐ-ӿ]/.test(s)) return 'ru'
  const words = s.toLowerCase().match(/[\p{L}’']+/gu) ?? []
  // Vietnamese: most words carry its letters (an English line naming Phở Gia Truyền stays English).
  if (words.length && words.filter(w => VIET.test(w)).length / words.length >= 0.4) return 'vi'
  const score = {}
  for (const w of words) for (const [lang, list] of Object.entries(WORDS)) if (list.includes(w)) score[lang] = (score[lang] ?? 0) + 1
  const ranked = Object.entries(score).sort((a, b) => b[1] - a[1])
  if (!ranked.length) return null
  const [top, second] = ranked
  if (second && second[1] === top[1]) {
    // A tie: English wins when it is one of them (most of what players write), else unsure.
    return ranked.some(([l, n]) => l === 'en' && n === top[1]) ? 'en' : null
  }
  return top[0]
}

/** Whether to offer "Translate" on this text for the current app language. */
export function canTranslate(text, opts = {}) {
  if (!text || opts.mine) return false
  const letters = text.replace(/[^\p{L}]/gu, '')
  const nonLatin = letters.length > 0 && !LATIN.test(letters)
  if (letters.length < (nonLatin ? 2 : 8)) return false
  const words = text.match(/\p{L}+/gu) ?? []
  if (!nonLatin && words.length < 2) return false
  const lang = guessLang(text)
  if (lang) return lang !== base(i18n.language)
  return nonLatin || new Set(words.map(w => w.toLowerCase())).size >= 3
}

/** Opens Google Translate on the text in a new tab. */
export function openTranslate(text) {
  const t = (text || '').trim().slice(0, MAX)
  if (!t) return
  const url = `https://translate.google.com/?sl=auto&tl=${gtTarget(i18n.language)}&text=${encodeURIComponent(t)}&op=translate`
  window.open(url, '_blank', 'noopener,noreferrer')
}
