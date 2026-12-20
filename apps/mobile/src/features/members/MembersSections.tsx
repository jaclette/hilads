import { ScrollView, Text, View, StyleSheet } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Space, Radius, Type, Border, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, CityFlag, FlagBadge, Tappable } from '@/ui';
import { THEME_COLORS } from '@/ui/joy';
import type { Member, MemberCity, SpotlightCard } from '@/api/members';
import { breakableHandle } from '@/lib/handleBreak';
import { Ionicons } from '@expo/vector-icons';
import { WaveButton } from './WaveButton';

/** A section heading with an optional tappable aside ("this week", "See all 14"). */
export function MembersSection({ title, aside, onAside }: { title: string; aside?: string; onAside?: () => void }) {
  const styles = useThemedStyles(makeStyles);
  return (
    <View style={styles.section}>
      <Text style={styles.sectionTitle} accessibilityRole="header">{title}</Text>
      {!!aside && (onAside
        ? <Tappable onPress={onAside} hitSlop={10} accessibilityRole="button"><Text style={styles.asideLink}>{aside}</Text></Tappable>
        : <Text style={styles.aside}>{aside}</Text>)}
    </View>
  );
}

/** Here now: a row of faces with the green ring and their flag; me first (dashed ring); a 👋 badge on the others. */
export function HereNowRow({ people, meId, onOpen }: { people: Member[]; meId?: string | null; onOpen: (m: Member) => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('members');
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.hereRow}>
      {people.map(p => {
        const me = p.id === meId;
        return (
          <View key={p.id} style={styles.hereItem}>
            {/* The 👋 badge sits on the face's corner (inside the face's box, not the item's). */}
            <View>
              <Tappable onPress={() => onOpen(p)} accessibilityRole="button" testID="here-now-person"
                        accessibilityLabel={me ? t('you') : t('hereA11y', { name: p.displayName })}>
                <View style={[styles.ring, me && styles.ringMe]}>
                  <Avatar uri={p.photo} name={p.displayName} size={48} />
                </View>
                {/* The flag of their current city's country (2026-12-07, the same rule as the Hi bubbles). */}
                <FlagBadge country={p.country} size={16} />
              </Tappable>
              {!me && p.canWave && <WaveButton variant="badge" user={p} initial={p.wave} source="here_now" />}
            </View>
            <Text style={styles.hereName} numberOfLines={2} maxFontSizeMultiplier={1.3}>{me ? t('you') : breakableHandle(p.displayName)}</Text>
          </View>
        );
      })}
    </ScrollView>
  );
}

/**
 * Just landed: the scope's latest sign-ups, newest first (a small city topped up with the world's). Each: the face, with a
 * NEW badge only within the first 7 days, @handle (World or a sign-up from elsewhere: the city's flag and name),
 * "joined 2 days ago", a Welcome button and how many welcomed them.
 */
export function JustLandedRow({ people, world, meId, onOpen }: { people: Member[]; world: boolean; meId?: string | null; onOpen: (m: Member) => void }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('members');
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.landedRow}>
      {people.map(p => {
        const me = p.id === meId;
        const away = !world && !!p.fill;
        const fresh = !!p.unseen || (p.isNew ?? true);   // an older server only sent the week's arrivals
        const joined = p.joinedDays === 0 ? t('landed.today') : p.joinedDays === 1 ? t('landed.yesterday') : t('landed.days', { count: p.joinedDays ?? 0 });
        return (
          <View key={p.id} style={styles.landed}>
            <Tappable onPress={() => onOpen(p)} accessibilityRole="button" style={styles.landedTap}
                      accessibilityLabel={[p.displayName, away && p.city ? p.city.name : null, joined, p.welcomes ? t('landed.welcomed', { count: p.welcomes }) : null].filter(Boolean).join(', ')}>
              <View>
                <Avatar uri={p.photo} name={p.displayName} size={52} />
                {fresh && <Text style={styles.newBadge} maxFontSizeMultiplier={1.3}>{t('newTag')}</Text>}
              </View>
              <View style={styles.landedName}>
                {(world || away) && p.city?.country ? <CityFlag country={p.city.country} size={12} /> : null}
                <Text style={styles.landedHandle} numberOfLines={2} maxFontSizeMultiplier={1.3}>{me ? t('you') : breakableHandle(p.displayName)}</Text>
              </View>
              {away && !!p.city?.name && <Text style={styles.landedWhen} numberOfLines={1} maxFontSizeMultiplier={1.3}>{p.city.name}</Text>}
              <Text style={styles.landedWhen} numberOfLines={2} maxFontSizeMultiplier={1.3}>{joined}</Text>
            </Tappable>
            {!me && p.canWave && <WaveButton user={p} initial={p.wave} source="welcome" welcome welcomeFrom="people_just_landed" iconWhenTight />}
            {!!p.welcomes && <Text style={styles.landedWelcomes} numberOfLines={2}>{t('landed.welcomed', { count: p.welcomes })}</Text>}
          </View>
        );
      })}
    </ScrollView>
  );
}

const CARD_COLOR = {
  top_local: THEME_COLORS.sip, top_player: THEME_COLORS.sip,
  streak: THEME_COLORS.taste,
  newest: THEME_COLORS.hidden_gem, new_city: THEME_COLORS.hidden_gem,
  city_week: THEME_COLORS.get_around,
} as const;
// Icons, not emoji, in the spotlight cards (Hi critique fix 4).
const CARD_ICON = { top_local: 'trophy-outline', top_player: 'trophy-outline', streak: 'flame-outline', newest: 'sparkles-outline', new_city: 'sparkles-outline', city_week: 'business-outline' } as const;

/** A friendly hello in a city's language for the "New city" card ("Say hola!"); English otherwise. */
const HELLO: Record<string, string> = {
  ES: 'hola', MX: 'hola', AR: 'hola', CO: 'hola', CL: 'hola', PE: 'hola', FR: 'bonjour', BE: 'bonjour', VN: 'xin chào',
  DE: 'hallo', AT: 'servus', NL: 'hoi', IT: 'ciao', PT: 'olá', BR: 'oi', JP: 'こんにちは', KR: '안녕하세요', TH: 'สวัสดี',
  ID: 'halo', PH: 'kumusta', IN: 'namaste', RU: 'привет', CN: '你好', TW: '你好', TR: 'merhaba', GR: 'yassou',
};

/** The week's three cards; a card without data never shows (the server leaves it out). */
export function Spotlight({ cards, onUser, onCity }: {
  cards: SpotlightCard[];
  onUser: (u: { id: string; displayName: string }) => void;
  onCity: (c: MemberCity) => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('members');
  return (
    <View style={styles.spot}>
      {cards.map((c, i) => {
        const color = CARD_COLOR[c.kind];
        const ink = { color: color.onFill };
        const title = 'user' in c ? c.user.displayName : c.city.name;
        const value =
          c.kind === 'top_local' || c.kind === 'top_player' ? t('spot.points', { count: c.value })
          : c.kind === 'streak' ? t('spot.days', { count: c.value })
          : c.kind === 'newest' ? t('spot.sayWelcome')
          : c.kind === 'city_week' ? t('spot.photos', { count: c.value })
          : t('spot.sayHello', { hello: HELLO[('city' in c && c.city ? c.city.country : null) ?? ''] ?? t('spot.hi') });
        const flag = 'city' in c && c.city ? c.city.country : null;
        return (
          <Tappable key={c.kind} style={[styles.card, { backgroundColor: color.fill }, i === cards.length - 1 && cards.length === 3 && styles.cardTilt]}
                    onPress={() => ('user' in c ? onUser(c.user) : onCity(c.city))} accessibilityRole="button"
                    accessibilityLabel={`${t(`spot.${c.kind}`)}: ${title}, ${value}`} testID={`spotlight-${c.kind}`}>
            {/* The kind wraps (up to 3 lines), then shrinks, clear of the corner icon on person cards (2026-12-19). */}
            <Text style={[styles.cardKind, ink, 'user' in c && styles.cardKindIcon]} numberOfLines={3}
                  adjustsFontSizeToFit minimumFontScale={0.75} maxFontSizeMultiplier={1.3}>{t(`spot.${c.kind}`)}</Text>
            <View style={styles.cardMid}>
              {'user' in c ? <Avatar uri={c.user.photo} name={c.user.displayName} size={28} /> : <Ionicons name={CARD_ICON[c.kind]} size={26} style={ink} />}
            </View>
            <Text style={[styles.cardTitle, ink]} numberOfLines={2}>{title}</Text>
            <View style={styles.cardValueLine}>
              {flag ? <CityFlag country={flag} size={12} /> : null}
              <Text style={[styles.cardValue, ink]} numberOfLines={1}>{value}</Text>
            </View>
            {'user' in c && <Ionicons name={CARD_ICON[c.kind]} size={18} style={[styles.cardCorner, ink]} importantForAccessibility="no" />}
          </Tappable>
        );
      })}
    </View>
  );
}

/** The World's cities: "All 412", then a chip per city with its members; tap to filter. */
export function CityStrip({ total, cities, selected, onSelect }: {
  total: number;
  cities: (MemberCity & { members: number })[];
  selected: number | null;
  onSelect: (id: number | null) => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('members');
  const chip = (key: string, on: boolean, icon: React.ReactNode, name: string, count: number, press: () => void) => (
    <Tappable key={key} style={[styles.city, on && styles.cityOn]} onPress={press} accessibilityRole="button" accessibilityState={{ selected: on }}
              accessibilityLabel={t('cityA11y', { city: name, count })}>
      {icon}
      <Text style={[styles.cityName, on && { color: colors.onSelected }]} numberOfLines={1}>{name}</Text>
      <Text style={[styles.cityCount, on && { color: colors.onSelected }]}>{count}</Text>
    </Tappable>
  );
  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.cities}>
      {chip('all', selected === null, <Ionicons name="globe-outline" size={18} style={selected === null ? styles.globeOn : styles.globe} />, t('allCities'), total, () => onSelect(null))}
      {cities.slice(0, 20).map(c => chip(String(c.id), selected === c.id, <CityFlag country={c.country} size={18} />, c.name, c.members, () => onSelect(c.id)))}
    </ScrollView>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  section:      { flexDirection: 'row', alignItems: 'baseline', justifyContent: 'space-between', marginTop: Space.lg, marginBottom: Space.sm },
  sectionTitle: { ...Type.caption, fontWeight: '800', color: c.muted },
  aside:        { ...Type.caption, color: c.primaryText },
  asideLink:    { ...Type.caption, fontWeight: '800', color: c.primaryText },
  hereRow:      { gap: Space.md, paddingRight: Space.lg },
  hereItem:     { width: 60, alignItems: 'center', gap: Space.xs },
  ring:         { padding: 2, borderRadius: 30, borderWidth: 2.5, borderColor: c.green },
  ringMe:       { borderStyle: 'dashed', borderColor: c.primary },
  hereName:     { ...Type.caption, fontSize: 13, color: c.text, maxWidth: 64, textAlign: 'center' },
  spot:         { flexDirection: 'row', gap: Space.sm },
  landedRow:    { gap: Space.sm, paddingRight: Space.lg },
  landed:       { width: 116, alignItems: 'center', gap: Space.xs, paddingVertical: Space.md, paddingHorizontal: Space.sm,
                  borderRadius: Radius.card, backgroundColor: c.bg2 },
  landedTap:    { alignItems: 'center', gap: Space.xxs },
  newBadge:     { position: 'absolute', bottom: -4, alignSelf: 'center', fontSize: 10, lineHeight: 14, fontWeight: '800', color: c.onGold,
                  backgroundColor: c.gold, borderRadius: Radius.control, paddingHorizontal: 6, overflow: 'hidden' },
  landedName:   { flexDirection: 'row', alignItems: 'center', gap: Space.xs, marginTop: Space.xs, maxWidth: 100 },
  landedHandle: { ...Type.caption, fontWeight: '800', color: c.text, flexShrink: 1 },
  landedWhen:   { ...Type.caption, fontSize: 12, color: c.muted },
  landedWelcomes: { fontSize: 11, lineHeight: 14, fontWeight: '600', color: c.muted, textAlign: 'center' },
  card:         { flex: 1, minWidth: 0, maxWidth: '32%', minHeight: 112, borderRadius: Radius.card, padding: Space.md, gap: Space.xxs, overflow: 'hidden' },
  cardTilt:     { transform: [{ rotate: '1.5deg' }] },
  cardKind:     { fontSize: 13, lineHeight: 17, fontWeight: '800' },
  cardKindIcon: { paddingRight: 18 + Space.xs },   // the corner icon (18) + a gap
  cardMid:      { marginTop: Space.xs, marginBottom: Space.xxs, height: 28, justifyContent: 'center' },
  cardTitle:    { ...Type.caption, fontSize: 14, fontWeight: '800' },
  cardValueLine: { flexDirection: 'row', alignItems: 'center', gap: Space.xs },
  cardValue:    { fontSize: 12, lineHeight: 16, fontWeight: '700', flexShrink: 1 },
  cardCorner:   { position: 'absolute', right: Space.sm, top: Space.sm },
  cities:       { gap: Space.sm, paddingRight: Space.lg },
  city:         { minWidth: 64, alignItems: 'center', gap: Space.xxs, paddingVertical: Space.sm, paddingHorizontal: Space.md,
                  borderRadius: Radius.card, borderWidth: Border, borderColor: c.line, backgroundColor: c.bg2 },
  cityOn:       { backgroundColor: c.selected, borderColor: c.selected },
  globe:        { color: c.text },
  globeOn:      { color: c.onSelected },
  cityName:     { ...Type.caption, fontWeight: '800', color: c.text, maxWidth: 96 },
  cityCount:    { ...Type.caption, fontSize: 12, color: c.muted },
});
