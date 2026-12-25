import { useEffect, useRef, useState, useSyncExternalStore } from 'react';
import { StyleSheet, Text, View } from 'react-native';
import Animated, { FadeInDown, useReducedMotion } from 'react-native-reanimated';
import { useSegments } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { Radius, Space, Type, type ThemeColors } from '@/constants';
import { useTheme, useThemedStyles } from '@/context/ThemeContext';
import { Avatar, CityFlag, Tappable } from '@/ui';
import { api } from '@/api/client';
import { countryName } from '@/features/compare/HomeCityPicker';
import { openLikes } from '@/features/daily/DailyVotersSheet';
import { track } from '@/services/analytics';
import { requestStoreReview } from './review';

/**
 * "N people loved your photo" (owner, 2026-12-24, docs/mockups/rate-hilads.html panel 1): at the top of Today when
 * my photo got likes since the card last showed. The countries and the faces of the people who liked, real ones only.
 * A tap opens the likers. Shown once per batch of new likes (the server marks it seen). With 3 likes or more and an
 * account the store accepts, the store's own review window about two seconds after the card is on screen.
 */
type Card = { batch: number; proofId: string; count: number; countries: string[]; thumb: string | null; review: boolean;
  faces: { id: string; name: string | null; photo: string | null; country: string | null }[] };

// The card shows while Today's "While you were away" leaves its likes to it (one place for them).
let showing = false;
const listeners = new Set<() => void>();
export function useLikesCardShowing(): boolean {
  return useSyncExternalStore(l => { listeners.add(l); return () => listeners.delete(l); }, () => showing);
}
let handledBatch = 0;
const setShowing = (v: boolean) => { if (showing !== v) { showing = v; listeners.forEach(l => l()); } };

export function LikesCard({ photoRemoved }: { photoRemoved: boolean }) {
  const { t, i18n } = useTranslation('daily');
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const reduced = useReducedMotion();
  const onTodayNow = useSegments().join('/').includes('today');
  const onToday = useRef(onTodayNow);
  onToday.current = onTodayNow;
  const [card, setCard] = useState<Card | null>(null);
  const asked = useRef(false);

  useEffect(() => {
    let alive = true;
    api.get<{ card: Card | null }>('/me/likes-card').then(r => { if (alive && r?.card) setCard(r.card); }).catch(() => {});
    return () => { alive = false; setShowing(false); };
  }, []);

  useEffect(() => {
    if (!card) return;
    setShowing(true);
    // Once per batch (2026-12-25): Today can mount twice at launch and both fetch before the first "seen" lands, so
    // the same batch came back twice (56 "shown" for 23 people). The card may show again; it counts and asks once.
    if (card.batch <= handledBatch) return;
    handledBatch = card.batch;
    track('likes_card_shown', { likes: card.count, countries: card.countries.join(','), n_countries: card.countries.length });
    void api.post('/me/likes-card/seen', { batch: card.batch }).catch(() => {});
    // The store's window about two seconds after the card is on screen, never on another screen.
    if (asked.current || !card.review || card.count < 3 || photoRemoved) return;
    asked.current = true;
    const id = setTimeout(() => { if (onToday.current) void requestStoreReview('likes_card', card.proofId); }, 2000);
    return () => clearTimeout(id);
  }, [card]); // eslint-disable-line react-hooks/exhaustive-deps

  if (!card) return null;
  const lang = i18n.language;
  const names = card.countries.map(c => countryName(c, lang));
  const from = names.length === 0 ? null : names.length === 1 ? t('likesCard.from1', { a: names[0] })
    : names.length === 2 ? t('likesCard.from2', { a: names[0], b: names[1] }) : t('likesCard.from3', { a: names[0], b: names[1], c: names[2] });
  const open = () => {
    track('likes_card_tapped', { likes: card.count });
    openLikes(card.proofId, 'today', true);
  };

  return (
    <Animated.View entering={reduced ? undefined : FadeInDown.duration(260)}>
      <Tappable onPress={open} style={styles.card} accessibilityRole="button" testID="likes-card"
                accessibilityLabel={[t('likesCard.title', { count: card.count }), from].filter(Boolean).join('. ')}>
        <View style={styles.faces}>
          {card.faces.slice(0, 4).map((f, i) => (
            <View key={f.id} style={[styles.face, i > 0 && { marginLeft: -12 }]}>
              <Avatar uri={f.photo} name={f.name ?? '?'} size={36} />
            </View>
          ))}
        </View>
        <View style={{ flex: 1 }}>
          <Text style={styles.title} numberOfLines={2}>{t('likesCard.title', { count: card.count })}</Text>
          {from && (
            <View style={styles.fromRow}>
              {card.countries.slice(0, 3).map(c => <CityFlag key={c} country={c} size={14} />)}
              <Text style={styles.from} numberOfLines={1}>{from}</Text>
            </View>
          )}
        </View>
        <Ionicons name="heart" size={22} color={colors.primary} />
      </Tappable>
    </Animated.View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card: { flexDirection: 'row', alignItems: 'center', gap: Space.md, padding: Space.lg, borderRadius: Radius.card,
          backgroundColor: c.primaryTint, borderWidth: 1, borderColor: c.ticketLine, minHeight: 72 },
  faces: { flexDirection: 'row' },
  face: { borderRadius: 20, borderWidth: 2, borderColor: c.primaryTint },
  title: { ...Type.label, color: c.primaryOnTint },
  fromRow: { flexDirection: 'row', alignItems: 'center', gap: Space.xs, marginTop: Space.xxs },
  from: { ...Type.caption, color: c.primaryOnTint, flexShrink: 1 },
});
