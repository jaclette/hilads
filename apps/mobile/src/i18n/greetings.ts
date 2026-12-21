import i18n from '@/i18n';

/**
 * Hello in a language (owner, 2026-12-21: screen titles as objects, docs/mockups/screen-titles.html).
 * `hello` is the word on its own (the Hi screen's line of hellos); `city` greets a city ({city} is its name).
 * French puts a narrow no-break space before "!". Keyed by language (ISO 639-1; pt-br and pt-pt apart).
 */
export const GREETINGS: Record<string, { hello: string; city: string }> = {
  en:      { hello: 'Hello',     city: 'Hi {city}' },
  fr:      { hello: 'Salut',     city: 'Salut {city} !' },
  es:      { hello: 'Hola',      city: 'Hola {city}' },
  id:      { hello: 'Halo',      city: 'Halo {city}' },
  fil:     { hello: 'Kumusta',   city: 'Kumusta {city}' },
  vi:      { hello: 'Xin chào',  city: 'Xin chào {city}' },
  it:      { hello: 'Ciao',      city: 'Ciao {city}' },
  'pt-br': { hello: 'Oi',        city: 'Oi {city}' },
  'pt-pt': { hello: 'Olá',       city: 'Olá {city}' },
  de:      { hello: 'Hallo',     city: 'Hallo {city}' },
  nl:      { hello: 'Hoi',       city: 'Hoi {city}' },
  zh:      { hello: '你好',       city: '你好 {city}' },
  ja:      { hello: 'こんにちは',  city: 'こんにちは {city}' },
  ko:      { hello: '안녕',        city: '안녕 {city}' },
  th:      { hello: 'สวัสดี',      city: 'สวัสดี {city}' },
  hi:      { hello: 'नमस्ते',      city: 'नमस्ते {city}' },
  ru:      { hello: 'Привет',    city: 'Привет {city}' },
  ar:      { hello: 'مرحبا',      city: 'مرحبا {city}' },
  tr:      { hello: 'Merhaba',   city: 'Merhaba {city}' },
  pl:      { hello: 'Cześć',     city: 'Cześć {city}' },
  uk:      { hello: 'Привіт',    city: 'Привіт {city}' },
  el:      { hello: 'Γεια',      city: 'Γεια {city}' },
  sv:      { hello: 'Hej',       city: 'Hej {city}' },
  da:      { hello: 'Hej',       city: 'Hej {city}' },
  no:      { hello: 'Hei',       city: 'Hei {city}' },
  fi:      { hello: 'Hei',       city: 'Hei {city}' },
  cs:      { hello: 'Ahoj',      city: 'Ahoj {city}' },
  hu:      { hello: 'Szia',      city: 'Szia {city}' },
  ro:      { hello: 'Salut',     city: 'Salut {city}' },
  hr:      { hello: 'Bok',       city: 'Bok {city}' },
  sr:      { hello: 'Zdravo',    city: 'Zdravo {city}' },
  ms:      { hello: 'Hai',       city: 'Hai {city}' },
  sw:      { hello: 'Jambo',     city: 'Jambo {city}' },
  he:      { hello: 'שלום',       city: 'שלום {city}' },
};

/** A country's main language (ISO 3166-1 alpha-2 → a GREETINGS key). Not listed → English ("Hi Berlin"). */
const COUNTRY_LANG: Record<string, string> = {
  // French
  FR: 'fr', BE: 'fr', MC: 'fr', LU: 'fr', HT: 'fr', SN: 'fr', CI: 'fr', CM: 'fr', ML: 'fr', BF: 'fr', NE: 'fr', BJ: 'fr', TG: 'fr',
  GA: 'fr', CD: 'fr', CG: 'fr', MG: 'fr', GN: 'fr', RE: 'fr', GP: 'fr', MQ: 'fr', PF: 'fr', NC: 'fr',
  // Spanish
  ES: 'es', MX: 'es', AR: 'es', CO: 'es', CL: 'es', PE: 'es', VE: 'es', EC: 'es', GT: 'es', CU: 'es', BO: 'es', DO: 'es', HN: 'es',
  PY: 'es', SV: 'es', NI: 'es', CR: 'es', PA: 'es', UY: 'es', PR: 'es', GQ: 'es',
  // Portuguese
  BR: 'pt-br', PT: 'pt-pt', AO: 'pt-pt', MZ: 'pt-pt', CV: 'pt-pt',
  // Others
  ID: 'id', PH: 'fil', VN: 'vi', IT: 'it', SM: 'it', VA: 'it', DE: 'de', AT: 'de', CH: 'de', LI: 'de', NL: 'nl', SR: 'nl',
  CN: 'zh', TW: 'zh', HK: 'zh', MO: 'zh', JP: 'ja', KR: 'ko', TH: 'th', IN: 'hi', RU: 'ru', BY: 'ru', KZ: 'ru', KG: 'ru',
  SA: 'ar', AE: 'ar', EG: 'ar', MA: 'ar', DZ: 'ar', TN: 'ar', JO: 'ar', LB: 'ar', QA: 'ar', KW: 'ar', OM: 'ar', BH: 'ar', IQ: 'ar',
  SY: 'ar', YE: 'ar', LY: 'ar', PS: 'ar', SD: 'ar',
  TR: 'tr', PL: 'pl', UA: 'uk', GR: 'el', CY: 'el', SE: 'sv', DK: 'da', NO: 'no', FI: 'fi', CZ: 'cs', SK: 'cs', HU: 'hu', RO: 'ro', MD: 'ro',
  HR: 'hr', RS: 'sr', BA: 'hr', ME: 'sr', MY: 'ms', BN: 'ms', KE: 'sw', TZ: 'sw', IL: 'he',
};

/** "Salut Paris !", "Hola Medellín", "Hi Berlin" (a language not in the table). */
export function cityGreeting(country: string | null | undefined, city: string): string {
  const g = GREETINGS[COUNTRY_LANG[String(country ?? '').toUpperCase()] ?? 'en'] ?? GREETINGS.en;
  return g.city.replace('{city}', city);
}

/** The players' hellos, the one of the app's language first (it is the bold one). */
const PLAYER_HELLOS = ['Hola', 'Halo', 'Salut', 'Kumusta', 'Hello'];

export function helloLine(lang: string = i18n.language): string[] {
  const l = String(lang || 'en').toLowerCase();
  const key = GREETINGS[l] ? l : l.startsWith('zh') ? 'zh' : l.split('-')[0];
  const mine = GREETINGS[key]?.hello ?? 'Hello';
  return [mine, ...PLAYER_HELLOS.filter(w => w !== mine)];
}
