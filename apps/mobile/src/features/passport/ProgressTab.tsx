import { Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Button, Card, Tappable } from '@/ui';
import { tint } from '@/ui/joy';
import { RankMedal } from '@/features/daily/RankMedal';
import type { Crew } from '@/features/invites/invite';
import { CrewCard, InvitedBy, SeasonMedals, WeekCard } from './ScoringCards';
import { ordinal } from '@/lib/ordinal';
import i18n from '@/i18n';
import type { DailyUserStats } from '@/types';

/**
 * Passport › Progress (2026-12-01): the streak with this week's Perfect week inside it, this season's
 * rank with the all-time row (then the season medals), Bring your crew (then "Invited by"), and
 * How points work. A new player: "No streak yet", the rank card's "Play to enter this season".
 * The rank card is gold (gold = prizes); the streak card stays plain (peach is for what's selected).
 */
export function ProgressTab({ stats, streak, season, alltime, crew, cityName, canPlay, onPlay, onSeason, onAllTime, onHowPoints, onWeekLayout }: {
  stats: DailyUserStats | null;
  streak: number;
  season: number | null;
  alltime: number | null;
  crew: Crew | null;
  cityName: string | null;
  canPlay: boolean;
  onPlay: () => void;
  onSeason: () => void;
  onAllTime: () => void;
  onHowPoints: () => void;
  /** The Perfect week's position inside this tab ("?focus=week"). */
  onWeekLayout?: (y: number) => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('me');
  const best = stats?.bestStreak ?? 0;
  const title = streak > 0 ? t('streak', { ns: 'daily', count: streak }) : best > 0 ? t('passport.streakRestart') : t('passport.streakNone');
  const sub = best > 0 ? t('passport.best', { count: best }) : t('passport.streakStart');

  return (
    <View style={styles.wrap}>
      <Card style={styles.card}>
        <View style={styles.row}>
          <View style={[styles.disc, { backgroundColor: tint(colors.cta, 0.24) }]}>
            <Ionicons name={streak ? 'flame' : 'flame-outline'} size={IconSize.md} color={colors.primaryText} />
          </View>
          <View style={styles.body}>
            <Text style={styles.big}>{title}</Text>
            <Text style={styles.sub}>{sub}</Text>
          </View>
        </View>
        {streak === 0 && canPlay && <Button icon="camera-outline" label={t('passport.playToday')} onPress={onPlay} testID="passport-play" />}
        {!!stats?.week && (
          <View onLayout={e => onWeekLayout?.(e.nativeEvent.layout.y)}>
            <WeekCard week={stats.week} style={styles.inset} />
          </View>
        )}
      </Card>

      <View style={[styles.card, styles.rank]}>
        <Tappable onPress={onSeason} style={styles.row} accessibilityRole="button" testID="passport-week-rank">
          <View style={[styles.disc, { backgroundColor: colors.bg2 }]}>
            <Ionicons name="trophy" size={IconSize.md} color={colors.gold} />
          </View>
          <View style={styles.body}>
            <Text style={styles.big}>{season ? t('passport.seasonRank', { rank: season }) : t('passport.seasonNone')}</Text>
            <Text style={styles.sub}>{cityName ? t('passport.mostLocalIn', { city: cityName }) : t('passport.mostLocalWorld')}</Text>
          </View>
          <Ionicons name="chevron-forward" size={18} color={colors.muted} />
        </Tappable>
        {!!alltime && (
          <Tappable onPress={onAllTime} style={styles.allTime} accessibilityRole="button" testID="passport-alltime">
            {alltime <= 3 && <RankMedal rank={alltime} size={28} />}
            <Text style={styles.allTimeText} numberOfLines={2}>
              {t('passport.allTimeLabel')}: {cityName ? t('passport.allTimeRank', { rank: alltime, city: cityName }) : ordinal(alltime, i18n.language)}
            </Text>
            <Ionicons name="chevron-forward" size={18} color={colors.muted} />
          </Tappable>
        )}
      </View>
      {(stats?.seasonMedals?.length ?? 0) > 0 && <SeasonMedals medals={stats!.seasonMedals!} />}

      <CrewCard crew={crew} secondary={streak === 0 && canPlay} />
      {!!stats?.invitedBy && <InvitedBy by={stats.invitedBy} />}

      <Button variant="link" icon="help-circle-outline" label={t('passport.howPoints')} onPress={onHowPoints} style={styles.center} />
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  wrap:        { gap: Space.md },
  card:        { padding: Space.md, gap: Space.md, borderRadius: Radius.card },
  row:         { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 44 },
  disc:        { width: 44, height: 44, borderRadius: 22, alignItems: 'center', justifyContent: 'center' },
  body:        { flex: 1, gap: 2 },
  big:         { ...Type.title, color: c.text },
  sub:         { ...Type.caption, fontWeight: '500', color: c.muted },
  // Perfect week inside the streak card: a sand inset.
  inset:       { backgroundColor: c.bg3, borderWidth: 0, elevation: 0, shadowOpacity: 0 },
  rank:        { backgroundColor: c.goldTint },
  allTime:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 48, paddingHorizontal: Space.md, borderRadius: Radius.card, backgroundColor: c.bg2 },
  allTimeText: { flex: 1, ...Type.label, color: c.text },
  center:      { alignSelf: 'center' },
});
