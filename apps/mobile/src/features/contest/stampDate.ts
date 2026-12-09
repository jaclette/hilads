// The start-date stamp's text (2026-12-10, owner): three lines, "STARTS / FEB 1 / 2027", each language's standard short
// month (never a truncated word: French "FÉV", German "FEB.", Russian "ФЕВ"; Arabic has no short form: the full month).
// The app's copy of apps/web/api/_stamp-date.mjs (/join and the web app): keep both the same.
const M: Record<string, string[]> = {
  en: ['JAN', 'FEB', 'MAR', 'APR', 'MAY', 'JUN', 'JUL', 'AUG', 'SEP', 'OCT', 'NOV', 'DEC'],
  fr: ['JAN', 'FÉV', 'MAR', 'AVR', 'MAI', 'JUN', 'JUL', 'AOÛ', 'SEP', 'OCT', 'NOV', 'DÉC'],
  es: ['ENE', 'FEB', 'MAR', 'ABR', 'MAY', 'JUN', 'JUL', 'AGO', 'SEP', 'OCT', 'NOV', 'DIC'],
  it: ['GEN', 'FEB', 'MAR', 'APR', 'MAG', 'GIU', 'LUG', 'AGO', 'SET', 'OTT', 'NOV', 'DIC'],
  pt: ['JAN', 'FEV', 'MAR', 'ABR', 'MAI', 'JUN', 'JUL', 'AGO', 'SET', 'OUT', 'NOV', 'DEZ'],
  de: ['JAN.', 'FEB.', 'MÄRZ', 'APR.', 'MAI', 'JUNI', 'JULI', 'AUG.', 'SEPT.', 'OKT.', 'NOV.', 'DEZ.'],
  nl: ['JAN', 'FEB', 'MRT', 'APR', 'MEI', 'JUN', 'JUL', 'AUG', 'SEP', 'OKT', 'NOV', 'DEC'],
  fil: ['ENE', 'PEB', 'MAR', 'ABR', 'MAY', 'HUN', 'HUL', 'AGO', 'SET', 'OKT', 'NOB', 'DIS'],
  id: ['JAN', 'FEB', 'MAR', 'APR', 'MEI', 'JUN', 'JUL', 'AGU', 'SEP', 'OKT', 'NOV', 'DES'],
  ru: ['ЯНВ', 'ФЕВ', 'МАР', 'АПР', 'МАЯ', 'ИЮН', 'ИЮЛ', 'АВГ', 'СЕН', 'ОКТ', 'НОЯ', 'ДЕК'],
  th: ['ม.ค.', 'ก.พ.', 'มี.ค.', 'เม.ย.', 'พ.ค.', 'มิ.ย.', 'ก.ค.', 'ส.ค.', 'ก.ย.', 'ต.ค.', 'พ.ย.', 'ธ.ค.'],
  hi: ['जन॰', 'फ़र॰', 'मार्च', 'अप्रैल', 'मई', 'जून', 'जुल॰', 'अग॰', 'सित॰', 'अक्तू॰', 'नव॰', 'दिस॰'],
  ar: ['يناير', 'فبراير', 'مارس', 'أبريل', 'مايو', 'يونيو', 'يوليو', 'أغسطس', 'سبتمبر', 'أكتوبر', 'نوفمبر', 'ديسمبر'],
}

/** The stamp's middle line ("FEB 1", "1 FÉV", "2月1日") and its last one (the year), from a YYYY-MM-DD date. */
export function stampDate(date: string, locale: string): { day: string; year: string } {
  const [y, m, d] = String(date).split('-').map(Number)
  const l = String(locale || 'en').toLowerCase()
  const lang = l.startsWith('pt') ? 'pt' : l.split('-')[0]
  let day: string
  if (lang === 'zh' || lang === 'ja') day = `${m}月${d}日`
  else if (lang === 'ko') day = `${m}월 ${d}일`
  else if (lang === 'vi') day = `${d} THG ${m}`
  else if (lang === 'de') day = `${d}. ${M.de[m - 1]}`
  else if (lang === 'en' || lang === 'fil') day = `${M[lang][m - 1]} ${d}`
  else day = `${d} ${(M[lang] ?? M.en)[m - 1]}`
  return { day, year: String(y) }
}

/**
 * The start date in running text, with its year (2026-12-10, owner: its first mention): "February 1, 2027",
 * "1er février 2027", "1º de fevereiro de 2027".
 */
export function longDateYear(date: string, locale: string): string {
  try {
    // Thai: the Gregorian year, as on the stamp (Thai's default calendar counts 2570).
    const s = new Date(`${date}T12:00:00Z`).toLocaleDateString(String(locale).toLowerCase().startsWith('th') ? 'th-u-ca-gregory' : locale, { day: 'numeric', month: 'long', year: 'numeric', timeZone: 'UTC' })
    if (!/-01$/.test(date)) return s
    const l = String(locale).toLowerCase()
    if (l.startsWith('fr')) return s.replace(/^1(?=\s)/, '1er')
    if (l.startsWith('it') || l === 'pt-br') return s.replace(/^1(?=\s)/, '1º')
    return s
  } catch { return date }
}
