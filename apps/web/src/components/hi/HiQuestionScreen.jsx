import { useCallback, useEffect, useRef, useState } from 'react'
import { useTranslation } from 'react-i18next'
import BackButton from '../BackButton'
import { CityFlag } from '../CityName'
import { MemberAvatar } from '../MembersScreen'
import { countryName } from '../contest/ContestScreen'
import { fetchHiQuestion, postHiAnswer, postHiReaction, fetchHiAnswers, postHiQuestionEvent } from '../../api'
import { track } from '../../lib/analytics'
import './hiQuestion.css'

/**
 * The Hi question, new format (owner, 2026-12-24, as the app's app/hi-question.tsx): a full page opened from the
 * question's Answer. 1 answer (quick answers or the tip's text, optional words, "Answer for [city]", the teaser from
 * 3 countries); 2 react (others' answers, the one nobody reacted to first; Same here / No way! / I want that; Skip);
 * 3 the world board (comparable, from 2 countries), its sentence, Share, Read the answers with a country filter.
 * Every line and answer on it is a real player's.
 */
const REACTIONS = ['same', 'noway', 'want']
const label = (c, lang) => (c ? c.label?.[lang] ?? c.label?.[lang.split('-')[0]] ?? c.label?.en ?? c.key : '')
const wordsOf = (content) => { const i = content.indexOf(' · '); return i >= 0 ? content.slice(i + 3) : '' }

export default function HiQuestionScreen({ cityId, cityName, account, guest, onClose, onSignUp, entry = 'other' }) {
  const { t, i18n } = useTranslation('chat')
  const lang = i18n.language
  const guestId = account ? null : guest?.guestId ?? null
  const [data, setData] = useState(null)
  const [failed, setFailed] = useState(false)
  const [step, setStep] = useState('answer')
  const [choice, setChoice] = useState(null)
  const [words, setWords] = useState('')
  const [sending, setSending] = useState(false)
  const [error, setError] = useState(null)
  const [changing, setChanging] = useState(false)
  const [read, setRead] = useState(null)
  const [readCountry, setReadCountry] = useState(null)
  const seen = useRef(false)
  const shown = useRef(false)
  const q = data?.question ?? null

  const event = useCallback((kind) => { if (q) postHiQuestionEvent({ questionId: q.messageId, kind, place: 'question_screen' }, guestId) }, [q, guestId])

  useEffect(() => {
    fetchHiQuestion(cityId, guestId).then(d => {
      setData(d)
      if (!d?.question) { onClose('old'); return }
      if (d.mine) {
        setStep('react'); setChoice(d.mine.choice)
        setWords(d.question.kind === 'comparable' ? wordsOf(d.mine.content) : d.mine.content)
      }
    }).catch(() => setFailed(true))
  }, []) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    if (!q || seen.current) return
    seen.current = true
    event('seen')
    track('hi_q_seen', { kind: q.kind, answered: !!data?.mine, entry, platform: 'web' })
  }, [q]) // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => {
    if (step !== 'react' || shown.current || !data?.react) return
    shown.current = true
    event('react_shown')
    track('hi_q_react_shown', { kind: q?.kind, answers: data.react.answers.length, first: data.react.first, own_country_only: data.react.ownCountryOnly, platform: 'web' })
  }, [step, data]) // eslint-disable-line react-hooks/exhaustive-deps

  const choiceOf = (key) => q?.choices?.find(c => c.key === key)
  const questionText = q ? (q.questionI18n?.[lang] ?? q.questionI18n?.[lang.split('-')[0]] ?? q.text) : ''

  const send = async () => {
    if (!q || sending || !guest?.guestId) return
    if (q.kind === 'comparable' ? !choice : !words.trim()) return
    setSending(true); setError(null)
    try {
      const d = await postHiAnswer({ cityId, questionId: q.messageId, choice: q.kind === 'comparable' ? choice : null, words: words.trim(),
        guestId: guest.guestId, nickname: account?.display_name ?? guest?.nickname ?? '', locale: lang })
      track('hi_q_answer_sent', { kind: q.kind, words: words.trim() !== '', changed: !!data?.mine, choice: choice ?? undefined, platform: 'web' })
      setData(d); setChanging(false); setStep('react')
    } catch (e) {
      setError(e?.code === 'moderation_blocked' ? t('hiq.moderation') : e?.code === 'closed' ? t('hiq.closed') : t('hiq.error'))
    } finally { setSending(false) }
  }

  const react = (a, kind) => {
    if (!account) { onSignUp(); return }
    const next = a.myReaction === kind ? null : kind
    const patch = x => {
      if (x.messageId !== a.messageId) return x
      const r = { ...(x.reactions ?? { same: 0, noway: 0, want: 0 }) }
      if (x.myReaction) r[x.myReaction] = Math.max(0, r[x.myReaction] - 1)
      if (next) r[next] += 1
      return { ...x, reactions: r, myReaction: next }
    }
    setData(d => (d?.react ? { ...d, react: { ...d.react, answers: d.react.answers.map(patch) } } : d))
    setRead(r => (r ? r.map(patch) : r))
    if (next) track('hi_q_reaction_sent', { kind: next, changed: !!a.myReaction, same_country: a.country === data?.mine?.country, platform: 'web' })
    postHiReaction(a.messageId, next).catch(() => {})
  }
  const openBoard = () => { setStep('board'); event('board_opened'); track('hi_q_board_opened', { countries: data?.board?.length ?? 0, platform: 'web' }) }
  const openRead = (country) => {
    setStep('read'); setReadCountry(country); setRead(null)
    if (country) track('hi_q_country_opened', { country, platform: 'web' })
    fetchHiAnswers(country, guestId).then(r => setRead((r?.answers ?? []).filter(x => x.messageId !== data?.mine?.messageId))).catch(() => setRead([]))
  }
  const skip = () => { event('react_skipped'); track('hi_q_react_skipped', { kind: q?.kind, platform: 'web' }); if (data?.board) openBoard(); else openRead(null) }
  const share = async () => {
    // The board as text (no names): the countries and their answers, then the link.
    const lines = (data?.board ?? []).map(l => `${countryName(l.country, lang)}: ${label(choiceOf(l.choice), lang)}`)
    const text = `${questionText}\n${lines.join('\n')}`
    event('board_shared'); track('hi_q_board_shared', { countries: data?.board?.length ?? 0, platform: 'web' })
    try {
      if (navigator.share) await navigator.share({ text, url: 'https://hilads.live' })
      else await navigator.clipboard?.writeText(`${text}\nhttps://hilads.live`)
    } catch { /* cancelled */ }
  }
  const back = () => {
    if (step === 'board' || step === 'read') setStep(step === 'read' && data?.board ? 'board' : 'react')
    else if (changing) { setChanging(false); setStep('react') }
    else onClose('closed')
  }
  const sentence = (s) => {
    const part = p => t(p.one ? 'hiq.sentenceOne' : 'hiq.sentenceMost', { country: countryName(p.country, lang), answer: label(choiceOf(p.choice), lang) })
    return [part(s.low), part(s.high), s.mine ? t('hiq.sentenceYou', { answer: label(choiceOf(s.mine), lang) }) : ''].filter(Boolean).join(' ')
  }

  const answered = !!data?.mine && !changing
  const sortedCount = Math.max(1, (q?.choices ?? []).filter(c => c.sort).length)

  return (
    <div className="full-page hiq-page">
      <div className="page-header">
        <BackButton onClick={back} />
        <span className="page-title">{step === 'board' || step === 'read' ? t('hiq.world') : cityName}</span>
      </div>
      <div className="page-body hiq-body">
        {failed ? <p className="hiq-muted">{t('hiq.error')}</p>
          : !q ? <div className="archive-loading"><span className="wm-spinner" aria-hidden="true" /></div>
          : (
          <>
            {(!answered || step === 'answer') && (
              <>
                <div className="hiq-kicker">{t('hiq.kicker', { city: cityName })}</div>
                <h1 className="hiq-question">{questionText}</h1>
                {q.kind === 'comparable' && (
                  <div className="hiq-chips" role="radiogroup">
                    {q.choices.map(c => (
                      <button key={c.key} type="button" role="radio" aria-checked={choice === c.key}
                              className={`hiq-chip${choice === c.key ? ' on' : ''}`}
                              onClick={() => { setChoice(c.key); track('hi_q_choice_tapped', { choice: c.key, platform: 'web' }) }}>{label(c, lang)}</button>
                    ))}
                  </div>
                )}
                {q.kind === 'comparable'
                  ? <input className="hiq-input" value={words} maxLength={500} onChange={e => setWords(e.target.value)} placeholder={t('hiq.wordsPlaceholder')} />
                  : <textarea className="hiq-input hiq-textarea" value={words} maxLength={500} onChange={e => setWords(e.target.value)} placeholder={t('hiq.tipPlaceholder')} />}
                {error && <p className="hiq-error">{error}</p>}
                <button type="button" className="btn-primary hiq-send" disabled={sending || (q.kind === 'comparable' ? !choice : !words.trim())} onClick={send}>
                  {t('hiq.send', { city: cityName })}
                </button>
                {(data?.countries ?? 0) >= (data?.teaserFrom ?? 3) && (
                  <div className="hiq-teaser">
                    <b>{t('hiq.teaser', { count: data.countries })}</b>
                    <span className="hiq-muted">{t('hiq.teaserLine', { city: cityName })}</span>
                    <div className="hiq-blur" aria-hidden="true">{[90, 70, 55, 80].map((w, i) => <div key={i}><i /><span style={{ width: `${w * 0.7}%` }} /></div>)}</div>
                  </div>
                )}
              </>
            )}
            {answered && step === 'react' && data?.react && (
              <>
                <div className="hiq-band">
                  <b>{t('hiq.in', { answer: q.kind === 'comparable' ? label(choiceOf(data.mine?.choice), lang) : data.mine?.content })}</b>
                  {!data.react.first && <span>{t('hiq.reactLine')}</span>}
                </div>
                {data.react.first ? <div className="hiq-card">{t('hiq.first')}</div> : (
                  <>
                    {data.react.ownCountryOnly && data.mine?.country && <p className="hiq-muted">{t('hiq.ownCountryOnly', { country: countryName(data.mine.country, lang) })}</p>}
                    {data.react.answers.slice(0, 8).map((a, i) => <AnswerCard key={a.messageId} a={a} big={i === 0} c={choiceOf(a.choice)} lang={lang} t={t} onReact={k => react(a, k)} />)}
                  </>
                )}
                {data.board ? <button type="button" className="btn-primary" onClick={openBoard}>{t('hiq.seeBoard', { count: data.board.length })}</button>
                  : !data.react.first && <button type="button" className="btn-secondary" onClick={() => openRead(null)}>{t('hiq.readAll')}</button>}
                {!data.react.first && <button type="button" className="hiq-link" onClick={skip}>{t('hiq.skip')}</button>}
                <button type="button" className="hiq-link" onClick={() => { setChanging(true); setStep('answer') }}>{t('hiq.change')}</button>
              </>
            )}
            {answered && step === 'board' && data?.board && (
              <>
                <div className="hiq-board">
                  <div className="hiq-kicker">{t('hiq.boardKicker', { count: data.board.length })}</div>
                  <h2>{questionText}</h2>
                  <p className="hiq-muted">{t('hiq.boardHint')}</p>
                  {data.board.map(l => (
                    <button key={l.country} type="button" className={`hiq-line${l.mine ? ' mine' : ''}`} onClick={() => openRead(l.country)}>
                      <CityFlag country={l.country} size={20} />
                      <span className="hiq-line-name">
                        <b>{l.mine ? t('hiq.you', { country: countryName(l.country, lang) }) : countryName(l.country, lang)}</b>
                        {l.sorted && <span className="hiq-bar"><i style={{ width: `${Math.round(100 * (l.index + 1) / sortedCount)}%` }} /></span>}
                      </span>
                      <span className="hiq-line-value"><b>{label(choiceOf(l.choice), lang)}</b>{l.total === 1 && <small>{t('hiq.oneAnswer')}</small>}</span>
                    </button>
                  ))}
                  {data.sentence && <p className="hiq-sentence">{sentence(data.sentence)}</p>}
                </div>
                <div className="hiq-row">
                  <button type="button" className="btn-primary" onClick={share}>{t('hiq.share')}</button>
                  <button type="button" className="btn-secondary" onClick={() => openRead(null)}>{t('hiq.read')}</button>
                </div>
              </>
            )}
            {answered && step === 'read' && (
              <>
                <h2 className="hiq-read-title">{readCountry ? countryName(readCountry, lang) : t('hiq.allAnswers')}</h2>
                {data?.board && (
                  <div className="hiq-filters">
                    <button type="button" className={`hiq-chip${readCountry === null ? ' on' : ''}`} onClick={() => openRead(null)}>{t('hiq.all')}</button>
                    {data.board.map(l => (
                      <button key={l.country} type="button" className={`hiq-chip${readCountry === l.country ? ' on' : ''}`} onClick={() => openRead(l.country)}>
                        <CityFlag country={l.country} size={14} /> {countryName(l.country, lang)}
                      </button>
                    ))}
                  </div>
                )}
                {read === null ? <div className="archive-loading"><span className="wm-spinner" aria-hidden="true" /></div>
                  : read.length === 0 ? <p className="hiq-muted">{t('hiq.noAnswers')}</p>
                  : read.map(a => <AnswerCard key={a.messageId} a={a} c={choiceOf(a.choice)} lang={lang} t={t} onReact={k => react(a, k)} />)}
              </>
            )}
          </>
        )}
      </div>
    </div>
  )
}

function AnswerCard({ a, big = false, c, lang, t, onReact }) {
  const words = c ? wordsOf(a.content) : a.content
  return (
    <div className={`hiq-card${big ? ' big' : ''}`}>
      <div className="hiq-card-head">
        <MemberAvatar photo={a.avatar} name={a.nickname} size={big ? 40 : 32} />
        <span className="hiq-card-who"><b>{a.nickname}</b><small>{a.country && <CityFlag country={a.country} size={14} />} {a.city ?? (a.country ? countryName(a.country, lang) : '')}</small></span>
        {c && <span className="hiq-pill">{label(c, lang)}</span>}
      </div>
      {words && <p className="hiq-words">{words}</p>}
      <div className="hiq-reacts">
        {REACTIONS.map(k => {
          const n = a.reactions?.[k] ?? 0
          return <button key={k} type="button" aria-pressed={a.myReaction === k} className={`hiq-react${a.myReaction === k ? ' on' : ''}`} onClick={() => onReact(k)}>{t(`hiq.react.${k}`)}{n > 0 ? ` ${n}` : ''}</button>
        })}
      </div>
    </div>
  )
}
