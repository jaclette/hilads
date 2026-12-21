import { useTranslation } from 'react-i18next'
import { shortCityName } from '../../i18n/cityName'
import { thumbUrl } from '../../lib/imageThumb'
import { thumbFallback } from '../../lib/thumbFallback'
import { placeholderStyle } from '../../lib/thumbhash'
import { CityFlag } from '../CityName'
import Icon from '../Icon'
import { answerText } from './compareShared'
import { useTextMenu } from '../TextMenu'
import PhotoTime from './PhotoTime'

const SHOWN = 6

/** As the app (worldCities): a city per card, my city first with my published photo. */
export function worldCities(groups, myCityId, myProof) {
  const list = (groups ?? []).map(g => ({ city: g.city, photo: g.top, ids: g.ids, mine: g.city.id === myCityId }))
  const i = list.findIndex(c => c.mine)
  if (i > 0) list.unshift(...list.splice(i, 1))
  if (list[0]?.mine && myProof && myProof.status === 'approved') {
    list[0].photo = myProof
    list[0].ids = [myProof.id, ...list[0].ids.filter(id => id !== myProof.id)]
  }
  return list
}

/**
 * Past challenges' "The world, in photos" (2026-12-03, docs/mockups/hilads_challenge_detail_mockup.html, layout B,
 * as the app): a 2-column grid of city cards (one column when the text is large), the photo, flag, city and, on a
 * compare challenge, the answer. My city first, outlined, "You".
 */
export default function WorldPhotos({ cities, total, withAnswer, onOpen, onSeeAll }) {
  const { t, i18n } = useTranslation('challenge', { keyPrefix: 'dc' })
  // Long-press on a card with an answer: Translate + Copy (2026-12-21, as the app); a tap still opens it.
  const menu = useTextMenu('world')
  return (
    <section className="dch-block wp">
      {menu.sheet}
      <div>
        <h2 className="dch-title">{t('worldSays.photosTitle')}</h2>
        {total > 0 && <p className="wp-sub">{t('worldSays.citiesPlayed', { count: total })}</p>}
      </div>
      <div className="wp-grid">
        {cities.slice(0, SHOWN).map(c => {
          const city = shortCityName(c.city.name)
          const answer = withAnswer && c.photo?.answer && !c.photo.backHome ? answerText(c.photo.answer, i18n.language) : null
          return (
            <button key={c.city.id} type="button" className={`wp-card${c.mine ? ' wp-card--mine' : ''}`} onClick={() => onOpen(c)}
                    {...(answer ? menu.holdProps(answer, 'answer', { tile: true }) : {})}
                    aria-label={[city, answer, c.mine ? t('worldSays.you') : null].filter(Boolean).join(', ')}>
              {c.photo?.photoUrl && (
                <span className="wp-photo">
                  <img src={thumbUrl(c.photo.thumbUrl || c.photo.photoUrl)} style={placeholderStyle(c.photo.thumbHash)} onError={thumbFallback(c.photo.photoUrl)} alt="" loading="lazy" />
                  <PhotoTime time={c.photo.localTime} small />
                  {c.mine && <span className="wp-you">{t('worldSays.you')}</span>}
                </span>
              )}
              <span className="wp-cap"><CityFlag country={c.city.country} /><span>{answer ? `${city} · ${answer}` : city}</span></span>
            </button>
          )
        })}
      </div>
      {total > 0 && <button type="button" className="wp-all" onClick={onSeeAll}>{t('worldSays.seeAllCities', { count: total })}<Icon name="arrow-forward" size={16} /></button>}
    </section>
  )
}
