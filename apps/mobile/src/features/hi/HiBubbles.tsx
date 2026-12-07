import { ScrollView, Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { LinearGradient } from 'expo-linear-gradient';
import { useTranslation } from 'react-i18next';
import { Gutter, Space, Type, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, CityFlag, FlagBadge, Tappable } from '@/ui';
import { shortCityName } from '@/i18n/cityName';
import { breakableHandle } from '@/lib/handleBreak';
import type { HiBubble, HiChannel, HiFresh } from '@/api/hi';

/**
 * Hi › Chats, the bubbles row (docs/mockups/hilads_hi_screen_v2_mockup.html, option B): New (pick someone in
 * People), my city's chat, the World chat, then people here now (green dot), then the new players from every city
 * (2026-12-07: my city first, newest first, the ones I opened or welcomed after the others without NEW; 8 at most, then
 * "+N new" to People › World › Just landed). Every person carries the flag of their current city's country. The two chats carry their unread marker: a number for mentions and replies to me,
 * a dot for new messages. Always New + the chats, even when nobody is around.
 */
export const BUBBLE = 60;
/** The World chat's ring: the teal of the theme pairs (Hidden gem), a second hue beside the city's warm ring. */
export const WORLD_RING = ['#1FB5A8', '#157E75'] as const;

export function HiBubbles({ channels, people, more, fresh, freshMore = 0, onNew, onChannel, onPerson, onSeeAll, onMoreNew }: {
  channels: HiChannel[];
  people: HiBubble[];
  more: boolean;
  /** The new players to show (already ordered and capped), with `seen` = opened or welcomed (no NEW badge). */
  fresh?: (HiFresh & { seen: boolean })[];
  /** How many more new players than shown: the "+N new" bubble. */
  freshMore?: number;
  onNew: () => void;
  onChannel: (c: HiChannel) => void;
  onPerson: (p: HiBubble) => void;
  onSeeAll: () => void;
  onMoreNew?: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('common');
  const tm = useTranslation('members').t;

  return (
    <ScrollView horizontal showsHorizontalScrollIndicator={false} contentContainerStyle={styles.row} style={styles.scroll} testID="hi-bubbles">
      <Bubble label={t('hiHub.new')} a11y={t('hiHub.newMessageA11y')} onPress={onNew} testID="hi-bubble-new">
        <View style={[styles.circle, styles.newCircle]}>
          <Ionicons name="add" size={28} color={colors.primaryText} />
        </View>
      </Bubble>

      {channels.map(c => {
        const world = c.kind === 'world';
        const name = world ? t('scope.world') : shortCityName(c.name ?? '');
        const marker = c.muted ? null : c.mentions > 0 ? 'count' : c.unread > 0 ? 'dot' : null;
        const a11y = [t('hiHub.chatA11y', { name }),
          c.muted ? t('hiHub.muted') : c.mentions > 0 ? t('hiHub.mentionsA11y', { count: c.mentions }) : c.unread > 0 ? t('hiHub.newMessages') : null,
        ].filter(Boolean).join(', ');
        return (
          <Bubble key={c.id} label={name} a11y={a11y} onPress={() => onChannel(c)} testID={`hi-bubble-${c.kind}`}>
            <LinearGradient colors={world ? [...WORLD_RING] : [colors.cta, colors.primary]} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={styles.ring}>
              <View style={styles.inner}>
                {world ? <Ionicons name="globe-outline" size={26} color={WORLD_RING[1]} /> : <CityFlag country={c.country} size={26} />}
              </View>
            </LinearGradient>
            {marker === 'count' && <Text style={styles.count} maxFontSizeMultiplier={1.2}>{c.mentions > 9 ? '9+' : c.mentions}</Text>}
            {marker === 'dot' && <View style={styles.dot} />}
          </Bubble>
        );
      })}

      {people.map(p => (
        <Bubble key={p.id} label={breakableHandle(p.name)} a11y={p.here ? tm('hereA11y', { name: p.name }) : t('hiHub.newA11y', { name: p.name })}
                onPress={() => onPerson(p)} testID="hi-bubble-person" person>
          <Avatar uri={p.photoUrl} name={p.name ?? ''} size={BUBBLE} />
          <FlagBadge country={p.country} />
          {p.here ? <View style={styles.online} /> : <Text style={styles.newTag} maxFontSizeMultiplier={1.2}>{tm('newTag')}</Text>}
        </Bubble>
      ))}

      {(fresh ?? []).map(p => (
        <Bubble key={`new-${p.id}`} label={breakableHandle(p.name)} a11y={t('hiHub.newA11y', { name: p.name })}
                onPress={() => onPerson({ id: p.id, name: p.name, photoUrl: p.photoUrl, here: false, new: true, country: p.country })}
                testID="hi-bubble-person" person>
          <Avatar uri={p.photoUrl} name={p.name ?? ''} size={BUBBLE} />
          <FlagBadge country={p.country} />
          {!p.seen && <Text style={styles.newTag} maxFontSizeMultiplier={1.2}>{tm('newTag')}</Text>}
        </Bubble>
      ))}

      {freshMore > 0 && !!onMoreNew && (
        <Bubble label={t('hiHub.moreNew', { count: freshMore })} a11y={t('hiHub.moreNewA11y', { count: freshMore })} onPress={onMoreNew} testID="hi-bubble-more-new">
          <View style={[styles.circle, styles.newCircle]}>
            <Text style={styles.moreNew} maxFontSizeMultiplier={1.2}>+{freshMore > 99 ? '99' : freshMore}</Text>
          </View>
        </Bubble>
      )}

      {more && (
        <Bubble label={t('hiHub.seeAll')} a11y={t('hiHub.seeAll')} onPress={onSeeAll} testID="hi-bubble-all">
          <View style={[styles.circle, styles.newCircle]}>
            <Ionicons name="people-outline" size={24} color={colors.primaryText} />
          </View>
        </Bubble>
      )}
    </ScrollView>
  );
}

function Bubble({ label, a11y, onPress, children, testID, person }: {
  label: string; a11y: string; onPress: () => void; children: React.ReactNode; testID?: string; person?: boolean;
}) {
  const styles = useThemedStyles(makeStyles);
  return (
    <Tappable style={styles.bubble} onPress={onPress} accessibilityRole="button" accessibilityLabel={a11y} testID={testID}>
      <View style={styles.face}>{children}</View>
      <Text style={styles.label} numberOfLines={2} maxFontSizeMultiplier={1.4}>{label}</Text>
    </Tappable>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  scroll:    { marginHorizontal: -Gutter, flexGrow: 0 },
  row:       { paddingHorizontal: Gutter, gap: Space.md, paddingTop: Space.sm, paddingBottom: Space.xs },
  bubble:    { width: BUBBLE + 12, alignItems: 'center', gap: Space.xs },
  face:      { width: BUBBLE, height: BUBBLE },
  circle:    { width: BUBBLE, height: BUBBLE, borderRadius: BUBBLE / 2, alignItems: 'center', justifyContent: 'center' },
  newCircle: { backgroundColor: c.bg2, borderWidth: 1.5, borderColor: c.line },
  ring:      { width: BUBBLE, height: BUBBLE, borderRadius: BUBBLE / 2, padding: 3 },
  inner:     { flex: 1, borderRadius: BUBBLE / 2, backgroundColor: c.bg2, alignItems: 'center', justifyContent: 'center' },
  label:     { ...Type.caption, fontSize: 13, fontWeight: '700', color: c.text, maxWidth: BUBBLE + 12, textAlign: 'center' },
  count:     { position: 'absolute', top: -2, right: -4, minWidth: 22, height: 22, borderRadius: 11, paddingHorizontal: 5, overflow: 'hidden',
               backgroundColor: c.red, color: c.bg, fontSize: 13, lineHeight: 22, fontWeight: '800', textAlign: 'center',
               borderWidth: 2, borderColor: c.bg },
  dot:       { position: 'absolute', top: 1, right: 1, width: 14, height: 14, borderRadius: 7, backgroundColor: c.red, borderWidth: 2, borderColor: c.bg },
  online:    { position: 'absolute', right: 1, bottom: 1, width: 16, height: 16, borderRadius: 8, backgroundColor: c.green, borderWidth: 2.5, borderColor: c.bg },
  moreNew:   { ...Type.label, fontWeight: '900', color: c.primaryText },
  newTag:    { position: 'absolute', top: -6, alignSelf: 'center', overflow: 'hidden', borderRadius: 8, paddingHorizontal: 6,
               backgroundColor: c.selected, color: c.onSelected, fontSize: 13, lineHeight: 18, fontWeight: '800' },
});
