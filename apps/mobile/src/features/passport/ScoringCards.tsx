import { Pressable, Text, View, StyleSheet, type StyleProp, type ViewStyle } from 'react-native';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Space, Radius, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, Button, Card } from '@/ui';
import { tint } from '@/ui/joy';
import { RankMedal } from '@/features/daily/RankMedal';
import type { Crew } from '@/features/invites/invite';
import { seasonName } from '@/features/scoring/points';
import { track } from '@/services/analytics';
import type { DailyUserStats } from '@/types';

/**
 * Scoring v2 on the Passport (docs/scoring-v2-audit.md): this week's Perfect week (7 dots,
 * Monday to Sunday, and its +30), the "Bring your crew" card (3 / 5 friends, the invite
 * button, the friends who joined) and the season medals.
 */

type Week = NonNullable<DailyUserStats['week']>;

/**
 * This week's 7 days: done (filled), today to play (tangerine ring), missed (crossed), to come (an empty ring, drawn
 * strong enough to read at night), no challenge that day (a small dot, no ring: nothing to play). 2026-12-02 critique.
 */
export function WeekCard({ week, style }: { week: Week; style?: StyleProp<ViewStyle> }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('me');
  const days = t('week.days').split(',');
  const status = week.earned ? t('week.earned', { points: week.points })
    : week.missed > 0 ? t('week.missed')
    : t('week.left', { count: week.left, points: week.points });
  return (
    <Card style={[styles.card, style]}>
      <View style={styles.head}>
        <Text style={styles.title} accessibilityRole="header">{t('week.title')}</Text>
        <View style={[styles.pill, week.earned && { backgroundColor: colors.goldTint }]}>
          <Text style={[styles.pillText, week.earned && { color: colors.onGold }]}>{t('week.points', { points: week.points })}</Text>
        </View>
      </View>
      <View style={styles.dots} accessible accessibilityLabel={`${t('week.a11y', { done: week.done, total: week.total })}. ${status}`}>
        {week.days.map((d, i) => (
          <View key={i} style={styles.day}>
            <View style={[styles.dot,
              d === 'done' && { backgroundColor: colors.cta, borderColor: colors.cta },
              d === 'today' && { borderColor: colors.cta, borderWidth: 2 },
              d === 'missed' && { borderColor: colors.line, backgroundColor: colors.bg3 },
              d === 'next' && { borderColor: tint(colors.muted, 0.55), borderWidth: 1.5 },
              d === 'off' && styles.dotOff]}>
              {d === 'off' && <View style={[styles.offMark, { backgroundColor: tint(colors.muted, 0.45) }]} />}
              {d === 'done' && <Ionicons name="checkmark" size={IconSize.sm} color={colors.onCta} />}
              {d === 'missed' && <Ionicons name="close" size={IconSize.sm} color={colors.muted} />}
            </View>
            {/* Today's letter in tangerine and bold: where the week stands at a glance (2026-12-02 critique). */}
            <Text style={[styles.dayLabel, d === 'today' && { color: colors.primaryText, fontWeight: '800' }]} maxFontSizeMultiplier={1.3}>{days[i] ?? ''}</Text>
          </View>
        ))}
      </View>
      <Text style={styles.sub} importantForAccessibility="no" accessibilityElementsHidden>{status}</Text>
    </Card>
  );
}

/**
 * "Bring your crew": this season's friends as slots (an avatar per friend who joined, ringed once their
 * first photo is up; a dashed slot for each still to come), the rule with the scoring settings' values,
 * the invite button. The data comes from the Passport (loaded with its Progress tab).
 */
export function CrewCard({ crew, secondary = false }: { crew: Crew | null; secondary?: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('me');
  const router = useRouter();
  if (!crew) return null;
  // "Bring your crew": the invite screen (share, shortcuts, the friends' statuses).
  const invite = () => { track('invite_opened', { source: 'passport_crew' }); router.push('/invite' as never); };
  const slots = Math.max(crew.max, Math.min(crew.friends.length, 10));
  return (
    <Card style={styles.card}>
      <Pressable style={styles.head} onPress={invite} accessibilityRole="button" accessibilityLabel={`${t('crew.title')}, ${t('crew.a11y', { count: crew.count, max: crew.max })}`}>
        <Text style={[styles.title, { flex: 1 }]} accessibilityRole="header">{t('crew.title')}</Text>
        <Text style={[styles.count, crew.bonus && { color: colors.gold }]}>{crew.count} / {crew.max}</Text>
        <Ionicons name="chevron-forward" size={16} color={colors.muted} />
      </Pressable>
      <View style={styles.slots}>
        {Array.from({ length: slots }, (_, i) => {
          const f = crew.friends[i];
          if (!f) return <View key={i} style={styles.slotEmpty} accessibilityElementsHidden importantForAccessibility="no-hide-descendants" />;
          return (
            <View key={f.id} style={[styles.avatarRing, { borderColor: f.credited ? colors.cta : colors.line }]} accessible
                  accessibilityLabel={`${f.username ? '@' + f.username : f.displayName ?? ''}${f.credited ? '' : `, ${t('crew.pending')}`}`}>
              <Avatar uri={f.photoUrl} name={f.displayName ?? f.username ?? ''} size={38} />
            </View>
          );
        })}
      </View>
      <Text style={styles.sub}>
        {crew.bonus ? t('crew.done', { points: crew.points.crew })
          : t('crew.text', { friend: crew.points.friend, crew: crew.points.crew, max: crew.max })}
      </Text>
      {crew.friends.some(f => !f.credited) && <Text style={styles.hint}>{t('crew.pendingHint')}</Text>}
      {/* One tangerine action per screen: while today's challenge waits, inviting is the quieter one. */}
      <Button icon="person-add-outline" label={t('crew.invite')} onPress={invite} variant={secondary ? 'secondary' : 'primary'} testID="passport-crew-invite" />
    </Card>
  );
}

/** Season medals: "🥇 November 2026", newest first. */
export function SeasonMedals({ medals }: { medals: NonNullable<DailyUserStats['seasonMedals']> }) {
  const styles = useThemedStyles(makeStyles);
  const { t, i18n } = useTranslation('me');
  if (medals.length === 0) return null;
  return (
    <Card style={styles.card}>
      <Text style={styles.title} accessibilityRole="header">{t('seasons.medals')}</Text>
      <View style={styles.medals}>
        {medals.map(m => (
          <View key={m.season} style={styles.medal} accessible
                accessibilityLabel={t('seasons.medalA11y', { rank: m.rank, season: seasonName(m.season, i18n.language), points: m.points })}>
            <RankMedal rank={m.rank} podium size={36} />
            <Text style={styles.medalText} numberOfLines={1}>{seasonName(m.season, i18n.language)}</Text>
          </View>
        ))}
      </View>
    </Card>
  );
}

/** "Invited by @minh". */
export function InvitedBy({ by }: { by: NonNullable<DailyUserStats['invitedBy']> }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('me');
  return (
    <View style={styles.invited}>
      <Avatar uri={by.photoUrl} name={by.displayName ?? by.username ?? ''} size={24} />
      <Text style={styles.invitedText}>{t('crew.invitedBy', { name: by.username ? '@' + by.username : by.displayName ?? '' })}</Text>
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:       { padding: Space.md, gap: Space.sm },
  head:       { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: Space.sm, minHeight: 32 },
  title:      { ...Type.label, color: c.text, flexShrink: 1 },
  count:      { ...Type.label, color: c.primaryText },
  sub:        { ...Type.body, color: c.muted },
  hint:       { ...Type.caption, color: c.muted },
  pill:       { paddingHorizontal: Space.md, minHeight: 28, borderRadius: Radius.control, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  pillText:   { ...Type.caption, fontWeight: '800', color: c.primaryOnTint },
  dots:       { flexDirection: 'row', justifyContent: 'space-between' },
  day:        { alignItems: 'center', gap: Space.xxs, flex: 1 },
  dot:        { width: 32, height: 32, borderRadius: 16, borderWidth: 1, borderColor: c.line, alignItems: 'center', justifyContent: 'center' },
  dayLabel:   { ...Type.caption, color: c.muted },
  dotOff:     { borderWidth: 0 },
  offMark:    { width: 6, height: 6, borderRadius: 3 },
  slots:      { flexDirection: 'row', flexWrap: 'wrap', gap: Space.sm },
  slotEmpty:  { width: 44, height: 44, borderRadius: 22, borderWidth: 1.5, borderStyle: 'dashed', borderColor: c.ticketLine },
  avatarRing: { width: 44, height: 44, borderWidth: 2, borderRadius: 22, alignItems: 'center', justifyContent: 'center' },
  medals:     { flexDirection: 'row', flexWrap: 'wrap', gap: Space.md },
  medal:      { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingRight: Space.sm },
  medalText:  { ...Type.caption, color: c.text },
  invited:    { flexDirection: 'row', alignItems: 'center', gap: Space.sm, alignSelf: 'center' },
  invitedText:{ ...Type.caption, color: c.muted },
});
