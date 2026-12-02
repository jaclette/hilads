import { forwardRef, useEffect, useRef } from 'react';
import { PixelRatio, Text, View, type ImageStyle, type TextStyle, type ViewInstance, type ViewStyle } from 'react-native';
import { Image } from 'expo-image';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { appFont } from '@/scaling';
import { mediumUrl } from '@/lib/imageThumb';
import { breakableHandle } from '@/lib/handleBreak';
import { shortCityName } from '@/i18n/cityName';
import { THEME_KEYS, themeName } from '@/features/daily/themes';
import { useTheme } from '@/context/ThemeContext';
import { FLAGS } from '@/ui/flags';
import { ThemeIcon } from '@/ui/ThemeIcon';
import { themeColor, tint } from '@/ui/joy';
import type { ShareContent } from './content';

const LOGO = require('../../../assets/logo/hilads-icon.svg');
const TAGLINE_EN = 'Same challenge. Different worlds.';
const READY_TIMEOUT_MS = 6000;
// The card is 1080 × 1920 px (as ShareCard's CARD_PX), laid out at that many pixels; designed on a 360 × 640 canvas.
const W = 1080 / PixelRatio.get();
const u = (n: number) => (n * W) / 360;
const CARD_DP = { width: W, height: u(640) };

type Passport = Extract<ShareContent, { type: 'passport' }>;

/**
 * The passport share card, "postcard" (2026-12-03, docs/mockups/hilads_passport_share_card_mockup.html): a 9:16
 * story filled top to bottom. "MY HILADS PASSPORT"; my three most-liked photos as overlapping polaroids with their
 * theme (one or two centred; none: the theme stamps take the space, never an empty frame); my photo, handle, flag
 * and "Local of Saigon"; the stats that aren't zero (photos, likes, stamps); my earned stamps with their icons and
 * "See my Saigon"; optionally a line for the viewer; then the Hilads logo, the tagline and hilads.live.
 * It follows the app's theme: cream paper with a warm hairline by day, the raised night surface with a gold
 * hairline at night. Styles are plain objects (the narrow-phone scaling must not touch a fixed-size image).
 */
export const PassportCard = forwardRef<ViewInstance, { content: Passport; onReady: () => void }>(function PassportCard({ content: c, onReady }, ref) {
  const { t } = useTranslation('daily');
  const { t: tm } = useTranslation('me');
  const { colors, theme: mode } = useTheme();
  const dark = mode === 'dark';
  const done = useRef(false);
  const loaded = useRef(0);
  const photos = c.photos.slice(0, 3);
  const need = 1 + photos.length + (c.photoUrl ? 1 : 0);   // the logo, the polaroids, my photo
  const ready = () => {
    if (done.current) return;
    done.current = true;
    requestAnimationFrame(() => setTimeout(onReady, 120));
  };
  const loadedOne = () => { loaded.current += 1; if (loaded.current >= need) ready(); };
  useEffect(() => {
    const timer = setTimeout(ready, READY_TIMEOUT_MS);
    return () => clearTimeout(timer);
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const ink = colors.text;
  const muted = dark ? tint(colors.text, 0.72) : colors.muted;
  const accent = dark ? colors.primaryText : colors.primaryText;
  const city = c.city?.name ? shortCityName(c.city.name) : null;
  const flag = c.city?.country ? FLAGS[c.city.country.toUpperCase()] : undefined;
  const name = c.username ? `@${c.username}` : '';
  const stats = ([
    ['photos', c.stats.photos, t('share.statPhotos', { count: c.stats.photos })],
    ['likes', c.stats.likes, t('share.statLikes', { count: c.stats.likes })],
    ['stamps', c.stamps.length, t('share.statStamps', { count: c.stamps.length })],
  ] as const).filter(([, n]) => n > 0);
  const tagline = t('worlds.tagline', { defaultValue: TAGLINE_EN });

  // With the viewer's line, the polaroids shrink a little so everything still fits the 9:16 frame.
  const k = c.ask ? 0.86 : 1;
  const s = styles(dark, colors, ink, muted, accent, k);
  return (
    <View ref={ref} collapsable={false} style={s.card}>
      <View style={s.frame} pointerEvents="none" />
      {/* Capitals for scripts that have them only (toUpperCase() broke the Arabic heading's joined letters). */}
      <Text style={s.heading}>{/^[\p{Script=Latin}\p{Script=Cyrillic}\p{Script=Greek}\s\p{P}\d]+$/u.test(t('share.passportKicker')) ? t('share.passportKicker').toUpperCase() : t('share.passportKicker')}</Text>

      {/* The polaroids (or, without a photo, the stamps take their place). */}
      <View style={s.pile}>
        {photos.length > 0 ? photos.map((p, i) => {
          const at = positions(photos.length, k)[i];
          return (
            <View key={i} style={[s.polaroid, { left: at.left, top: at.top, transform: [{ rotate: `${at.rotate}deg` }], zIndex: at.z }]}>
              <Image source={{ uri: mediumUrl(p.url) ?? p.url }} style={[s.polaroidPhoto, { width: at.size, height: at.size }]} contentFit="cover"
                     onLoad={loadedOne} onError={loadedOne} />
              <Text style={s.polaroidLabel} numberOfLines={1}>{p.label ?? (p.theme ? themeName(p.theme) : '')}</Text>
            </View>
          );
        }) : (
          <View style={s.bigStamps}>
            {(c.stamps.length ? c.stamps : THEME_KEYS).map(key => <Stamp key={key} theme={key} size={u(54)} on={c.stamps.length > 0} dark={dark} />)}
          </View>
        )}
      </View>

      <View style={s.who}>
        {c.photoUrl
          ? <Image source={{ uri: mediumUrl(c.photoUrl) ?? c.photoUrl }} style={s.avatar} contentFit="cover" onLoad={loadedOne} onError={loadedOne} />
          : <View style={[s.avatar, s.avatarEmpty]}><Text style={s.avatarLetter}>{(c.username ?? '?').slice(0, 1).toUpperCase()}</Text></View>}
        <View style={s.whoBody}>
          {/* Whole words only: the handle wraps at its own . _ - on two lines and shrinks if it must. */}
          {!!name && <Text style={s.name} numberOfLines={2} adjustsFontSizeToFit minimumFontScale={0.6}>{breakableHandle(name)}</Text>}
          {!!city && (
            <View style={s.cityRow}>
              {flag && <Image source={flag} style={s.flag} contentFit="cover" />}
              <Text style={s.city} numberOfLines={2}>{tm(c.local ? 'passport.localOf' : 'passport.exploring', { city })}</Text>
            </View>
          )}
          {!!c.tier && (
            <View style={s.tierRow}>
              <Ionicons name="ribbon" size={u(15)} color={dark ? colors.gold : colors.primaryText} />
              <Text style={s.tierText} numberOfLines={1}>{tm(`passport.levels.tier.${c.tier}`)}</Text>
            </View>
          )}
        </View>
      </View>

      {stats.length > 0 && (
        <View style={s.stats}>
          {stats.map(([k, n, label]) => (
            <View key={k} style={s.stat}>
              <Text style={s.statValue} numberOfLines={1} adjustsFontSizeToFit>{n}</Text>
              <Text style={s.statLabel} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7}>{label}</Text>
            </View>
          ))}
        </View>
      )}

      {c.stamps.length > 0 && photos.length > 0 && (
        <View style={s.stampRow}>
          <View style={s.stampDiscs}>
            {c.stamps.slice(0, 8).map(key => <Stamp key={key} theme={key} size={u(22)} on dark={dark} />)}
          </View>
          {!!city && <Text style={s.seeCity} numberOfLines={1} adjustsFontSizeToFit minimumFontScale={0.7}>{t('share.seeMyCity', { city })}</Text>}
        </View>
      )}

      <View style={s.flex} />
      {c.ask && <Text style={s.ask}>{t('share.passportAsk')}</Text>}

      <View style={s.footer}>
        <Image source={LOGO} style={s.logo} contentFit="contain" onLoad={loadedOne} onError={loadedOne} />
        <View style={s.brand}>
          <Text style={s.brandName}>Hilads</Text>
          <Text style={s.tagline} numberOfLines={2}>{tagline}</Text>
        </View>
        <View style={s.site}><Text style={s.siteText}>hilads.live</Text></View>
      </View>
    </View>
  );
});

/** A stamp: its theme's colour with the theme's icon and a dashed inner ring (an outline when not earned). */
function Stamp({ theme, size, on, dark }: { theme: string; size: number; on: boolean; dark: boolean }) {
  const tc = themeColor(theme);
  const fill = on ? tc.fill : 'transparent';
  const iconColor = on ? tc.onFill : (dark ? tc.textDark : tc.tone);
  return (
    <View style={{ width: size, height: size, borderRadius: size / 2, backgroundColor: fill, alignItems: 'center', justifyContent: 'center',
                   borderWidth: on ? 0 : u(1.5), borderStyle: 'dashed', borderColor: dark ? tc.textDark : tc.line ?? tc.tone }}>
      {on && <View style={{ position: 'absolute', top: size * 0.08, left: size * 0.08, right: size * 0.08, bottom: size * 0.08, borderRadius: size,
                            borderWidth: Math.max(1, size * 0.03), borderStyle: 'dashed', borderColor: 'rgba(255,255,255,0.6)' }} />}
      <ThemeIcon theme={theme} size={size * 0.5} color={iconColor} />
    </View>
  );
}

// Where the polaroids sit (on the 324-wide pile): three overlapping and tilted, the back two at the edges and the
// front one centred, so the back ones' theme names stay readable; two side by side; one centred. A polaroid is its
// photo + 14. `k` shrinks them when the viewer line shows.
const P = 108;
function positions(n: number, k: number) {
  const z = (v: number) => u(v * k);
  const mid = u(162);
  const all = [
    [{ left: mid - z(80 + 7), top: z(10), rotate: -3, z: 1, size: z(160) }],
    [{ left: mid - z(140), top: z(30), rotate: -7, z: 1, size: z(P + 12) }, { left: mid + z(14), top: z(16), rotate: 6, z: 2, size: z(P + 12) }],
    [{ left: mid - z(162), top: z(30), rotate: -7, z: 1, size: z(P) }, { left: mid + z(162 - P - 14), top: z(10), rotate: 7, z: 1, size: z(P) },
     { left: mid - z((P + 14) / 2), top: z(90), rotate: -1, z: 2, size: z(P) }],
  ];
  return all[n - 1];
}

function styles(dark: boolean, c: ReturnType<typeof useTheme>['colors'], ink: string, muted: string, accent: string, k: number) {
  const ground = dark ? c.bg3 : c.bg;
  const tile = dark ? tint(c.text, 0.08) : c.bg2;
  const hair = dark ? tint(c.gold, 0.55) : c.line;
  const card: ViewStyle = { width: CARD_DP.width, height: CARD_DP.height, backgroundColor: ground, overflow: 'hidden',
                            paddingHorizontal: u(26), paddingTop: u(56), paddingBottom: u(40) };
  return {
    card,
    frame: { position: 'absolute', left: u(10), top: u(10), right: u(10), bottom: u(10), borderRadius: u(20), borderWidth: u(1.5), borderColor: hair } as ViewStyle,
    flex: { flex: 1 } as ViewStyle,
    heading: { fontFamily: appFont('800'), fontSize: u(13), letterSpacing: u(2.4), color: accent, textAlign: 'center' } as TextStyle,
    pile: { height: u(226 * k), marginTop: u(12), marginHorizontal: -u(8) } as ViewStyle,
    polaroid: { position: 'absolute', backgroundColor: '#FFFFFF', paddingTop: u(7), paddingHorizontal: u(7), paddingBottom: u(8), borderRadius: u(4),
                shadowColor: dark ? '#000000' : '#5A3418', shadowOpacity: dark ? 0.45 : 0.22, shadowRadius: u(10), shadowOffset: { width: 0, height: u(6) },
                elevation: 6, alignItems: 'center' } as ViewStyle,
    polaroidPhoto: { borderRadius: u(2), backgroundColor: '#F3EAE0' } as ImageStyle,
    polaroidLabel: { fontFamily: appFont('700'), fontSize: u(12), color: '#2A1C13', marginTop: u(6), maxWidth: u(150) } as TextStyle,
    bigStamps: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'center', alignContent: 'center', gap: u(12), height: '100%', paddingHorizontal: u(36) } as ViewStyle,
    who: { flexDirection: 'row', alignItems: 'center', gap: u(14), marginTop: u(10) } as ViewStyle,
    avatar: { width: u(64), height: u(64), borderRadius: u(32), borderWidth: u(3), borderColor: dark ? c.gold : c.cta } as ImageStyle,
    avatarEmpty: { backgroundColor: dark ? c.primaryTint : c.primaryTint, alignItems: 'center', justifyContent: 'center' } as ViewStyle,
    avatarLetter: { fontFamily: appFont('800'), fontSize: u(28), color: dark ? c.primaryOnTint : c.primaryOnTint } as TextStyle,
    whoBody: { flex: 1, minWidth: 0, gap: u(3) } as ViewStyle,
    name: { fontFamily: appFont('800'), fontSize: u(26), lineHeight: u(30), color: ink, letterSpacing: -u(0.3) } as TextStyle,
    cityRow: { flexDirection: 'row', alignItems: 'center', gap: u(7) } as ViewStyle,
    tierRow: { flexDirection: 'row', alignItems: 'center', gap: u(5), marginTop: u(2) } as ViewStyle,
    tierText: { fontFamily: appFont('800'), fontSize: u(14), color: dark ? c.gold : c.primaryText } as TextStyle,
    flag: { width: u(20), height: u(14), borderRadius: u(2.5) } as ImageStyle,
    city: { fontFamily: appFont('700'), fontSize: u(16), color: ink, flexShrink: 1 } as TextStyle,
    stats: { flexDirection: 'row', gap: u(10), marginTop: u(14) } as ViewStyle,
    stat: { flex: 1, backgroundColor: tile, borderRadius: u(16), paddingVertical: u(11), paddingHorizontal: u(6), alignItems: 'center',
            ...(dark ? {} : { shadowColor: '#5A3418', shadowOpacity: 0.07, shadowRadius: u(6), shadowOffset: { width: 0, height: u(2) } }) } as ViewStyle,
    statValue: { fontFamily: appFont('800'), fontSize: u(26), color: ink } as TextStyle,
    statLabel: { fontFamily: appFont('600'), fontSize: u(14), color: muted } as TextStyle,
    stampRow: { flexDirection: 'row', alignItems: 'center', gap: u(10), marginTop: u(14) } as ViewStyle,
    stampDiscs: { flexDirection: 'row', gap: u(4), flexShrink: 1 } as ViewStyle,
    seeCity: { marginLeft: 'auto', fontFamily: appFont('800'), fontSize: u(15), color: accent, maxWidth: u(130) } as TextStyle,
    ask: { fontFamily: appFont('800'), fontSize: u(20), lineHeight: u(26), color: ink, textAlign: 'center', marginTop: u(14), marginBottom: u(16) } as TextStyle,
    footer: { flexDirection: 'row', alignItems: 'center', gap: u(10), paddingTop: u(14), borderTopWidth: u(1.5), borderStyle: 'dashed', borderColor: hair } as ViewStyle,
    logo: { width: u(40), height: u(40), borderRadius: u(11) } as ImageStyle,
    brand: { flex: 1, minWidth: 0 } as ViewStyle,
    brandName: { fontFamily: appFont('800'), fontSize: u(16), color: ink } as TextStyle,
    tagline: { fontFamily: appFont('600'), fontSize: u(12), color: muted } as TextStyle,
    site: { backgroundColor: c.cta, borderRadius: u(14), paddingHorizontal: u(12), paddingVertical: u(7) } as ViewStyle,
    siteText: { fontFamily: appFont('800'), fontSize: u(14), color: c.onCta } as TextStyle,
  };
}
