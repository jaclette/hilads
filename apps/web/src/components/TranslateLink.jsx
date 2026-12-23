import { useTranslation } from 'react-i18next'
import { canTranslate, openTranslate } from '../lib/translate'
import { track } from '../lib/analytics'

/**
 * The "Translate" link under what a player wrote (a comment, a photo caption, a Hi answer, a bio), as the app's
 * TranslateLink. Renders nothing when the text looks like the app's language, is mine, or is too short.
 * ink: white, for captions over a photo.
 */
// messageId / hiAnswer (2026-12-23): what it applies to, and whether it is an answer to the Hi question.
export default function TranslateLink({ text, mine = false, place, ink = false, className = '', messageId = null, hiAnswer = false }) {
  const { t } = useTranslation('chat')
  if (!text || !canTranslate(text, { mine })) return null
  return (
    <button type="button" className={`translate-link${ink ? ' ink' : ''}${className ? ` ${className}` : ''}`}
            onClick={e => { e.stopPropagation(); track('translate_open', { place, message_id: messageId == null ? null : String(messageId), hi_answer: hiAnswer, platform_surface: 'web' }); openTranslate(text) }}>
      {t('actionTranslate', { defaultValue: 'Translate' })}
    </button>
  )
}
