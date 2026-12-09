import { forwardRef, useEffect, useRef } from 'react';
import { PixelRatio, Text, View, type TextStyle, type ViewStyle } from 'react-native';
import { LinearGradient } from 'expo-linear-gradient';
import { useTranslation } from 'react-i18next';
import type { ViewInstance } from 'react-native';
import { appFont } from '@/scaling';
import { TeaserPhotos } from './teaserPhotos';

const W = 1080 / PixelRatio.get();
const u = (n: number) => (n * W) / 360;          // designed on a 360 x 640 canvas, captured at 1080 x 1920

export type TeaserShareData = { headline: string; guess: string | null; answer: string | null; right: boolean | null; date: string | null };

/**
 * "Share my guess" (2026-12-10, slice 2): the triptych, the headline, "My guess: 🇯🇵 Japan", "Where do you think?" and
 * hilads.live/join; after the reveal, a right guess: "I guessed it! Vietnam 🇻🇳" and the start date. 9:16, fixed colors
 * (an image, the same in every theme), text clear of the Stories UI. Plain style objects (no narrow-phone scaling).
 */
export const TeaserShareCard = forwardRef<ViewInstance, { data: TeaserShareData; onReady: () => void }>(function TeaserShareCard({ data, onReady }, ref) {
  const { t } = useTranslation('me');
  const done = useRef(false);
  const ready = () => { if (!done.current) { done.current = true; requestAnimationFrame(() => setTimeout(onReady, 150)); } };
  // The photos are bundled: ready once all three have drawn (or after a timeout).
  useEffect(() => {
    const id = setTimeout(ready, 3000);
    return () => clearTimeout(id);
  }, []); // eslint-disable-line react-hooks/exhaustive-deps
  const won = data.right === true && !!data.answer;
  return (
    <View ref={ref} collapsable={false} style={s.card}>
      <LinearGradient colors={['#FF8A3D', '#E8532A']} start={{ x: 0, y: 0 }} end={{ x: 1, y: 1 }} style={{ position: 'absolute', left: 0, top: 0, right: 0, bottom: 0 }} />
      <TeaserPhotos height={u(300)} chip={u(34)} gap={u(4)} onLoad={ready} />
      <View style={s.body}>
        <Text style={s.kicker}>Hilads · Launch Trip</Text>
        <Text style={s.headline} numberOfLines={3}>{won ? t('trip.teaser.shareWon', { answer: data.answer }) : data.headline}</Text>
        {!won && !!data.guess && (
          <View style={s.box}><Text style={s.boxText} numberOfLines={2}>{t('trip.teaser.shareMine', { guess: data.guess })}</Text></View>
        )}
        <Text style={s.line} numberOfLines={3}>{won && data.date ? t('trip.teaser.shareStarts', { date: data.date }) : t('trip.teaser.shareAsk')}</Text>
      </View>
      <View style={s.cta}><Text style={s.site}>hilads.live/join</Text></View>
    </View>
  );
});

const f = (weight: string, size: number, color: string, extra: TextStyle = {}): TextStyle =>
  ({ fontFamily: appFont(weight), fontWeight: weight as TextStyle['fontWeight'], fontSize: u(size), lineHeight: u(size * 1.18), color, ...extra });

const s: Record<string, ViewStyle & TextStyle> = {
  card:     { width: W, height: u(640), overflow: 'hidden', backgroundColor: '#E8532A' },
  body:     { paddingHorizontal: u(24), paddingTop: u(18), gap: u(10) },
  kicker:   f('800', 13, '#FFD84A'),
  headline: f('900', 30, '#FFFFFF', { letterSpacing: -u(0.5) }),
  box:      { backgroundColor: '#FFFFFF', borderRadius: u(16), paddingHorizontal: u(16), paddingVertical: u(12), alignSelf: 'flex-start' },
  boxText:  f('900', 22, '#2B1A12'),
  line:     f('800', 17, '#FFF1E6'),
  cta:      { position: 'absolute', left: u(18), right: u(18), bottom: u(92), backgroundColor: '#2B1A12', borderRadius: u(20), paddingVertical: u(14), alignItems: 'center' },
  site:     f('800', 18, '#FFD84A'),
};
