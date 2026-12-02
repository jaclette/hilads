import type { ComponentProps } from 'react';
import { Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { useRouter } from 'expo-router';
import { Space, Radius, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Button, CityFlag } from '@/ui';
import { shortCityName } from '@/i18n/cityName';
import { EventStamp, isEventStampId } from '@/features/event/EventStamp';
import { CityPage } from './CityPage';
import type { DailyLocalPassProgress, DailyTheme, DailyThemeKey, DailyUserStats } from '@/types';

type IconName = ComponentProps<typeof Ionicons>['name'];

/**
 * Passport › Stamps (2026-12-01): one page per city I played in (the current city first, then
 * by stamps), each with its 7 stamps and the Local Pass; the special stamps and Pioneer badges as
 * compact cards that wrap; "Your next page". A new player gets the current city's empty page and
 * a Play button, or (no city at all) one card that says how a passport starts.
 */
export function StampsTab({ progress, specials, pioneers, todayTheme, tomorrow, currentCity, canPlay, onStamp, onPlay }: {
  progress: DailyLocalPassProgress[];
  specials: NonNullable<DailyUserStats['specialStamps']>;
  pioneers: NonNullable<DailyUserStats['pioneerOf']>;
  todayTheme: DailyThemeKey | null;
  tomorrow: DailyTheme | null;
  currentCity: number | null;
  /** Today's challenge is open and not played yet. */
  canPlay: boolean;
  onStamp: (s: { date: string; proofId: string }) => void;
  onPlay: () => void;
}) {
  const router = useRouter();
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('me');
  const stamped = progress.some(p => p.themes.length > 0);

  if (progress.length === 0) {
    return (
      <View style={[styles.empty, styles.dashed]}>
        <View style={styles.emptyDisc}><Ionicons name="book-outline" size={26} color={colors.primaryText} /></View>
        <Text style={styles.emptyTitle}>{t('passport.firstPage')}</Text>
        <Text style={styles.emptySub}>{t('passport.firstPageSub')}</Text>
        {canPlay && <Button icon="camera-outline" label={t('passport.playToday')} onPress={onPlay} testID="passport-play" />}
      </View>
    );
  }

  return (
    <View style={styles.wrap}>
      {progress.map(p => (
        <CityPage key={p.city.id} cityName={shortCityName(p.city.name ?? '')} country={p.city.country} themes={p.themes}
                  stamps={p.stamps} total={p.total} earned={p.earned} onStamp={onStamp} levels={p.levels ?? null}
                  onOpenStamp={k => router.push(`/passport-stamp?city=${p.city.id}&theme=${k}` as never)} onOpenLevels={() => router.push(`/passport-levels?city=${p.city.id}` as never)}
                  todayTheme={p.city.id === currentCity ? todayTheme : null} tomorrowTheme={p.city.id === currentCity ? tomorrow : null} />
      ))}
      {!stamped && canPlay && <Button icon="camera-outline" label={t('passport.playToday')} onPress={onPlay} testID="passport-play" />}
      {(specials.length > 0 || pioneers.length > 0) && (
        <View style={styles.tiles}>
          {specials.map(s => {
            const event = isEventStampId(s.id);
            const date = new Date(`${s.date}T12:00:00Z`).toLocaleDateString(i18n.language, { day: 'numeric', month: 'short', year: 'numeric', timeZone: 'UTC' });
            return (
              <View key={s.id} style={styles.tile} accessible accessibilityLabel={`${s.name}, ${event ? t('event.limited', { ns: 'daily' }) + ', ' : ''}${date}`}>
                {event ? <EventStamp size={44} rotation={-6} /> : (
                  <View style={[styles.tileDisc, { borderColor: colors.gold, backgroundColor: colors.goldTint }]}>
                    <Ionicons name={(s.icon || 'sparkles-outline') as IconName} size={20} color={colors.gold} />
                  </View>
                )}
                <View style={styles.tileBody}>
                  <Text style={styles.tileTitle} numberOfLines={2}>{s.name}</Text>
                  <Text style={styles.tileSub} numberOfLines={2}>{event ? t('event.limited', { ns: 'daily' }) : date}</Text>
                </View>
              </View>
            );
          })}
          {pioneers.map(p => {
            const city = shortCityName(p.city.name ?? '');
            return (
              <View key={`pioneer-${p.city.id}`} style={styles.tile} accessible accessibilityLabel={`${t('passport.pioneer')}, ${t('passport.pioneerSub', { city })}`}>
                <View style={[styles.tileDisc, { borderColor: colors.gold, backgroundColor: colors.goldTint }]}>
                  <Ionicons name="flag-outline" size={20} color={colors.gold} />
                </View>
                <View style={styles.tileBody}>
                  <View style={styles.tileHead}><Text style={styles.tileTitle} numberOfLines={1}>{t('passport.pioneer')}</Text><CityFlag country={p.city.country} size={14} /></View>
                  <Text style={styles.tileSub} numberOfLines={2}>{t('passport.pioneerSub', { city })}</Text>
                </View>
              </View>
            );
          })}
        </View>
      )}
      {stamped && (
        <View style={[styles.next, styles.dashed]} accessible accessibilityLabel={`${t('passport.nextPage')}. ${t('passport.nextPageSub')}`}>
          <View style={styles.nextDisc}><Ionicons name="add" size={22} color={colors.muted} /></View>
          <View style={styles.tileBody}>
            <Text style={styles.tileTitle}>{t('passport.nextPage')}</Text>
            <Text style={styles.tileSub}>{t('passport.nextPageSub')}</Text>
          </View>
        </View>
      )}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  wrap:       { gap: Space.md },
  dashed:     { borderWidth: 1.5, borderStyle: 'dashed', borderColor: c.ticketLine, borderRadius: Radius.hero },
  empty:      { alignItems: 'center', gap: Space.sm, padding: Space.xl },
  emptyDisc:  { width: 56, height: 56, borderRadius: 28, alignItems: 'center', justifyContent: 'center', backgroundColor: c.bg3, marginBottom: Space.xs },
  emptyTitle: { ...Type.title, color: c.text, textAlign: 'center' },
  emptySub:   { ...Type.body, color: c.muted, textAlign: 'center', marginBottom: Space.sm },
  // Compact cards, two per row, wrapping onto more rows when there are many.
  tiles:      { flexDirection: 'row', flexWrap: 'wrap', gap: Space.sm },
  tile:       { flexGrow: 1, flexBasis: '45%', flexDirection: 'row', alignItems: 'center', gap: Space.sm, padding: Space.md,
                borderRadius: Radius.card, borderWidth: 1, borderColor: c.line, backgroundColor: c.bg2 },
  tileDisc:   { width: 44, height: 44, borderRadius: 22, borderWidth: 1.5, alignItems: 'center', justifyContent: 'center' },
  tileBody:   { flex: 1, gap: 2, minWidth: 0 },
  tileHead:   { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  tileTitle:  { ...Type.label, color: c.text, flexShrink: 1 },
  tileSub:    { ...Type.caption, color: c.muted },
  next:       { flexDirection: 'row', alignItems: 'center', gap: Space.md, padding: Space.lg },
  nextDisc:   { width: 44, height: 44, borderRadius: 22, borderWidth: 1.5, borderStyle: 'dashed', borderColor: c.line, alignItems: 'center', justifyContent: 'center' },
});
