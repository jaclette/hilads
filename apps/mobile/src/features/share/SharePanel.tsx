import { forwardRef, useEffect, useImperativeHandle, useRef, useState, type ComponentProps } from 'react';
import { ActivityIndicator, Alert, AppState, Modal, Pressable, ScrollView, Text, TouchableOpacity, View, StyleSheet, useWindowDimensions } from 'react-native';
import * as Haptics from 'expo-haptics';
import * as MediaLibrary from 'expo-media-library/legacy';   // SDK 58: the root's saveToLibraryAsync throws at runtime
import Animated, { FadeInDown, FadeInRight, FadeOut } from 'react-native-reanimated';
import { Ionicons } from '@expo/vector-icons';
import Svg, { Defs, LinearGradient, Path, Rect, Stop } from 'react-native-svg';
import { captureRef } from 'react-native-view-shot';
import { useTranslation } from 'react-i18next';
import { FontSizes, Radius, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { track } from '@/services/analytics';
import { fetchDailyTodayProofs } from '@/api/daily';
import { useApp } from '@/context/AppContext';
import { fetchCrew } from '@/features/invites/invite';
import { CARD_DP, ShareCard } from './ShareCard';
import { ContestShareCard } from '@/features/contest/ContestShareCard';
import { TeaserShareCard } from '@/features/contest/TeaserShareCard';
import { PROOF_CARD_DP, ProofCard, type ShareFormat, type ShareTemplate, type VersusPhoto } from './ProofCard';
import { shareText, shareUrl, type ShareContent } from './content';
import { IMAGE_CHANNELS, directChannels, shareTo, type ShareChannel } from './targets';
import type { ScrollViewInstance, ViewInstance } from 'react-native';

type IconName = ComponentProps<typeof Ionicons>['name'];

const STORY_CHANNELS: ShareChannel[] = ['instagram_story', 'facebook_story'];
/** The targets: the share channels plus Save image (to the phone's photos). */
type Target = ShareChannel | 'save_image';

// Brand names stay as they are in every language.
const LABEL: Record<ShareChannel, string> = {
  instagram_story: 'Instagram Story', facebook_story: 'Facebook Story', whatsapp: 'WhatsApp', zalo: 'Zalo',
  messenger: 'Messenger', telegram: 'Telegram', x: 'X', copy_link: '', share_sheet: '',
};

/**
 * The card's preview and where to share it (SPEC 9.14): the installed direct
 * targets (Instagram and Facebook Stories with the card image; WhatsApp,
 * Messenger, Telegram and X with the link, whose preview is the card), Copy
 * link, and More (the system share sheet: Zalo, LINE, KakaoTalk, Snapchat,
 * TikTok...). My photo gets three templates to swipe through (ProofCard:
 * Your turn, Versus when other cities played the same day, Result); other
 * content its one card. Story (9:16) or Post (4:5, for a feed post or Save
 * image); Stories always get the 9:16. A card is captured when a target needs
 * it (once per template and format); link targets work before that. Before a
 * Story, the link is copied and a toast says to add it with the Link sticker.
 * share_started / share_opened on mount, share_template_selected on a swipe,
 * share_target on a tap, share_completed per share. Playful: the cards slide
 * in, the "?" wiggles, a tick on each swipe, and "Shared! Let's see who
 * answers 🌍" with a success haptic once a share went out.
 */
/** The compact panel's targets, in order (each one only when its app is installed; … and Save always). */
const COMPACT: Target[] = ['instagram_story', 'zalo', 'whatsapp', 'messenger', 'share_sheet', 'save_image'];

export type SharePanelHandle = {
  /** The system share sheet with the card on screen (the screen's own Share button). */
  shareSheet: () => void;
};

/**
 * `compact` (the screen right after a post): the card swipes between its templates with page
 * dots and opens full screen on a tap; under it one row of targets (Instagram Story, WhatsApp,
 * Zalo, Messenger, …, Save image); feeds (Save, the system sheet) get the 4:5 card, Stories the
 * 9:16; no Story / Post switch. A ref's shareSheet() opens the system sheet.
 */
export const SharePanel = forwardRef<SharePanelHandle, { content: ShareContent; source: string; previewHeight?: number; compact?: boolean }>(
function SharePanel({ content, source, previewHeight = 300, compact = false }, ref) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('daily');
  const proof = content.type === 'proof' ? content : null;
  // My photo's link carries my invite code (?ref=): a friend who signs up from it counts for me.
  const { account } = useApp();
  const [refCode, setRefCode] = useState<string | null>(null);
  useEffect(() => {
    if (!proof || !account) return;
    fetchCrew().then(c => setRefCode(c.code)).catch(() => {});
  }, [proof?.id, account?.id]); // eslint-disable-line react-hooks/exhaustive-deps
  const linked: ShareContent = proof && refCode ? { ...proof, refCode } : content;
  const [channels, setChannels] = useState<ShareChannel[]>([]);
  const [copied, setCopied] = useState(false);
  const [busy, setBusy] = useState<Target | null>(null);
  const [format, setFormat] = useState<ShareFormat>('story');
  const [full, setFull] = useState(false);
  const { width: winW, height: winH } = useWindowDimensions();
  const [toast, setToast] = useState<string | null>(null);
  const toastTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  const [failed, setFailed] = useState(false);
  // My photo: the templates (Versus once other cities' photos of the day are in) and the one on screen.
  const [others, setOthers] = useState<VersusPhoto[] | null>(proof ? null : []);
  // The points reward's "Share my win" opens on the Result card (its rank line).
  const [template, setTemplate] = useState<ShareTemplate>(proof?.rankText ? 'result' : 'turn');
  const [still, setStill] = useState(false);
  const [pageW, setPageW] = useState(0);
  const pager = useRef<ScrollViewInstance>(null);
  // Only the templates that exist, never one twice: Your turn always; Versus when another city played the
  // same challenge (2+ cities); Result once the results are out (the challenge closed, or the points reward's rank).
  const resultsOut = !!proof && (proof.resultsOut === true || !!proof.rankText);
  const templates: ShareTemplate[] = [
    'turn',
    ...(others && others.length > 0 ? ['versus' as const] : []),
    ...(resultsOut ? ['result' as const] : []),
  ];
  const paged = templates.length > 1;
  // Card keys: "<template>:<format>" (my photo), "card:story" (the rest).
  const key = proof ? `${template}:${format}` : 'card:story';
  const storyKey = proof ? `${template}:story` : 'card:story';
  const props = { content_type: content.type === 'today' && content.represent ? 'represent' : content.type, source,
                  ...(proof ? { template } : {}) };

  // Each card: its view, whether it's drawn, and its captured file.
  const cards = useRef(new Map<string, { view: ViewInstance | null; ready: boolean; file: string | null }>());
  const card = (k: string) => {
    let c = cards.current.get(k);
    if (!c) { c = { view: null, ready: false, file: null }; cards.current.set(k, c); }
    return c;
  };

  useEffect(() => {
    track('share_started', props);
    track('share_opened', props);
    directChannels().then(setChannels).catch(() => {});
    if (!proof) return;
    // Versus: one photo per other city, today's challenge only (a past photo has no Versus).
    let alive = true;
    const done = (list: VersusPhoto[]) => { if (alive) setOthers(list); };
    const timer = setTimeout(() => done([]), 2500);
    fetchDailyTodayProofs({ scope: 'cities', limit: 12 }).then(r => {
      clearTimeout(timer);
      if (r.date !== proof.date) return done([]);
      const seen = new Set([proof.city?.name ?? '']);
      done(r.proofs.filter(p => {
        const city = p.city?.name ?? '';
        if (p.id === proof.id || p.suggestion || !p.photoUrl || !city || seen.has(city)) return false;
        seen.add(city);
        return true;
      }).slice(0, 3).map(p => ({ id: p.id, photoUrl: p.photoUrl, city: p.city?.name ?? null, country: p.city?.country ?? null })));
    }).catch(() => { clearTimeout(timer); done([]); });
    return () => { alive = false; clearTimeout(timer); };
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  /** The card's image: captured once it's drawn (the "?" held still), then kept. */
  const fileFor = async (k: string): Promise<string | null> => {
    const c = card(k);
    if (c.file) return c.file;
    for (let i = 0; i < 70 && !c.ready; i++) await wait(100);
    if (!c.view) return null;
    setStill(true);
    await wait(60);
    try {
      // The card is laid out at full size on this screen: captured as is
      // (a width/height option would be read as points on iOS, 3x too big).
      c.file = await captureRef(c.view, { format: 'jpg', quality: 0.92, result: 'tmpfile' });
      return c.file;
    } catch {
      setFailed(true);
      return null;
    } finally {
      setStill(false);
    }
  };

  const say = (text: string, ms = 2600) => {
    if (toastTimer.current) clearTimeout(toastTimer.current);
    setToast(text);
    toastTimer.current = setTimeout(() => setToast(null), ms);
  };
  useEffect(() => () => { if (toastTimer.current) clearTimeout(toastTimer.current); }, []);

  // "Shared! Let's see who answers 🌍" once the share went out, when the player is back in the app.
  const cheer = useRef(false);
  const shared = () => {
    Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {});
    if (AppState.currentState === 'active') say(t('share.card.shared'));
    else cheer.current = true;
  };
  useEffect(() => {
    const sub = AppState.addEventListener('change', st => {
      if (st === 'active' && cheer.current) { cheer.current = false; setTimeout(() => say(t('share.card.shared')), 400); }
    });
    return () => sub.remove();
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const pick = (next: ShareTemplate, method: 'swipe' | 'tap') => {
    if (next === template) return;
    Haptics.selectionAsync().catch(() => {});
    setTemplate(next);
    track('share_template_selected', { ...props, template: next, method });
  };

  useImperativeHandle(ref, () => ({ shareSheet: () => { go('share_sheet'); } }));

  // Compact: Stories take the 9:16 card, the rest (Save, the system sheet: feeds) the 4:5.
  const feedKey = proof ? `${template}:post` : 'card:story';
  const go = async (channel: Target) => {
    if (busy) return;
    setBusy(channel);
    track('share_target', { ...props, channel, ...(proof ? { format } : {}) });
    try {
      if (channel === 'save_image') return await save();
      // Stories take the 9:16 card whatever the format on screen.
      const story = STORY_CHANNELS.includes(channel);
      const file = IMAGE_CHANNELS.includes(channel) ? await fileFor(story ? storyKey : compact ? feedKey : key) : null;
      if (story) {
        if (!file) return;
        // shareTo copies the link: say so (and how to add it) before Instagram opens.
        say(t('share.card.linkCopied'), 3200);
        await wait(900);
      }
      // My photo's link names the template, for the landing's share_link_visit.
      const url = proof ? `${shareUrl(linked)}${shareUrl(linked).includes('?') ? '&' : '?'}tpl=${template}` : shareUrl(content);
      const res = await shareTo(channel, { file, url, text: shareText(content) });
      if (channel === 'copy_link') { setCopied(true); setTimeout(() => setCopied(false), 2000); }
      if (res.done && channel !== 'copy_link') shared();
      if (res.done) track('share_completed', { ...props, channel, ...(proof ? { format: story ? 'story' : format } : {}), ...(res.activity ? { activity: res.activity } : {}) });
    } catch {
      Alert.alert(t('share.failed'));
    } finally {
      setBusy(null);
    }
  };

  /** Save image: the card on screen (Story or Post) to the phone's photos. */
  const save = async () => {
    const perm = await MediaLibrary.requestPermissionsAsync(true /* add only */);
    if (!perm.granted) { Alert.alert(t('share.card.savePermission')); return; }
    const file = await fileFor(compact ? feedKey : key);
    if (!file) { Alert.alert(t('share.failed')); return; }
    await MediaLibrary.saveToLibraryAsync(file);
    say(t('share.card.saved'));
    track('share_completed', { ...props, channel: 'save_image', ...(proof ? { format } : {}) });
  };

  const cardW = previewHeight * 9 / 16;
  type Layer = { k: string; dp: { width: number; height: number }; hidden?: boolean; node: (ref: (v: ViewInstance | null) => void, onReady: () => void) => React.ReactNode };
  /** A preview box: its cards at full size, scaled to the box's height (the last one on top: the one on screen). */
  const scaled = (layers: Layer[], boxW = cardW, boxH = previewHeight) => (
    <View style={[styles.preview, { height: boxH, width: boxW }]}
          accessibilityElementsHidden importantForAccessibility="no-hide-descendants">
      {layers.map(({ k, dp, node, hidden }) => (
        <View key={k} style={{
          position: 'absolute', width: dp.width, height: dp.height, opacity: hidden ? 0 : 1,
          left: (boxW - dp.width) / 2, top: (boxH - dp.height) / 2,
          transform: [{ scale: boxH / dp.height }],
        }}>
          {node(v => { card(k).view = v; }, () => { card(k).ready = true; })}
        </View>
      ))}
    </View>
  );
  const proofLayer = (tp: ShareTemplate, f: ShareFormat): Layer => ({
    k: `${tp}:${f}`, dp: PROOF_CARD_DP[f],
    node: (ref, onReady) => <ProofCard ref={ref} content={proof!} template={tp} format={f} others={others ?? []} still={still || tp !== template} onReady={onReady} />,
  });

  // No card (a capture failed): no Stories; More sends the link alone.
  const all: Target[] = compact
    ? COMPACT.filter(ch => (ch === 'share_sheet' || ch === 'save_image' ? !(failed && ch === 'save_image') : channels.includes(ch) && !(failed && IMAGE_CHANNELS.includes(ch))))
    : [...channels.filter(ch => ch !== 'zalo' && (!failed || !IMAGE_CHANNELS.includes(ch))), 'copy_link', ...(failed ? [] : ['save_image' as const]), 'share_sheet'];
  const index = templates.indexOf(template);
  return (
    <View style={styles.wrap}>
      {/* The card at full size, scaled down to the preview: what gets captured. */}
      {!proof ? scaled([{ k: 'card:story', dp: CARD_DP, node: (ref, onReady) => content.type === 'teaser'
        ? <TeaserShareCard ref={ref} onReady={onReady} data={{ headline: content.text, guess: content.guess, answer: content.answer, right: content.right, date: content.date }} />
        : content.type === 'contest'
        ? <ContestShareCard ref={ref} onReady={onReady} data={{ prize: content.text, subtitle: content.subtitle, when: content.when, username: content.username,
                                                                 rank: content.rank, points: content.points, isTest: content.isTest, photoUrl: content.photoUrl,
                                                                 boarding: content.boarding ?? null }} />
        : <ShareCard ref={ref} content={content} onReady={onReady} /> }]) : others === null ? (
        <View style={[styles.preview, styles.loading, { height: previewHeight, width: cardW }]}><ActivityIndicator /></View>
      ) : (
        <View onLayout={e => setPageW(e.nativeEvent.layout.width)}>
          {pageW > 0 && (
            // One page = the container's width (one card, centered); snaps page by page; one template: no swipe.
            <ScrollView ref={pager} horizontal pagingEnabled scrollEnabled={paged} showsHorizontalScrollIndicator={false}
                        contentOffset={{ x: Math.max(0, templates.indexOf(template)) * pageW, y: 0 }}
                        snapToInterval={pageW} decelerationRate="fast" disableIntervalMomentum
                        onMomentumScrollEnd={e => pick(templates[Math.round(e.nativeEvent.contentOffset.x / pageW)] ?? template, 'swipe')}>
              {templates.map((tp, i) => (
                // The cards slide in one after the other (a plain fade with Reduce motion: reanimated's default).
                <Animated.View key={tp} entering={FadeInRight.delay(i * 90).springify().damping(16)} style={{ width: pageW, alignItems: 'center' }}>
                  {/* The Post (4:5) covers its template's Story, still drawn for the Stories targets. */}
                  {compact ? (
                    // Compact: the Story on screen (a tap: full screen), its Post drawn under it for the feeds.
                    // Slightly tilted, lifted off the page (the hero of the success screen); the capture is the card itself.
                    <Pressable onPress={() => setFull(true)} accessibilityRole="imagebutton" accessibilityLabel={t(`share.card.template.${tp}`)}
                               style={styles.hero}>
                      {scaled(tp === template ? [{ ...proofLayer(tp, 'post'), hidden: true }, proofLayer(tp, 'story')] : [proofLayer(tp, 'story')])}
                    </Pressable>
                  ) : tp === template && format === 'post'
                    ? scaled([proofLayer(tp, 'story'), proofLayer(tp, 'post')], previewHeight * 4 / 5)
                    : scaled([proofLayer(tp, 'story')])}
                </Animated.View>
              ))}
            </ScrollView>
          )}
          {compact ? (!paged ? null : (
            // Compact: page dots and the template's name (only with 2+ templates).
            <View style={styles.dotsRow}>
              <View style={styles.dots} accessibilityRole="tablist">
                {templates.map((tp, i) => (
                  <Pressable key={tp} hitSlop={8} onPress={() => { pager.current?.scrollTo({ x: i * pageW, animated: true }); pick(tp, 'tap'); }}
                             accessibilityRole="tab" accessibilityState={{ selected: tp === template }} accessibilityLabel={t(`share.card.template.${tp}`)}>
                    <View style={[styles.dot, i === index && styles.dotOn]} />
                  </Pressable>
                ))}
              </View>
              <Text style={styles.dotsLabel}>{t(`share.card.template.${template}`)}</Text>
            </View>
          )) : <>
          <View style={styles.tabs} accessibilityRole="tablist">
            {templates.map((tp, i) => (
              <TouchableOpacity key={tp} style={[styles.tab, tp === template && styles.tabOn]} accessibilityRole="tab" accessibilityState={{ selected: tp === template }}
                                onPress={() => { pager.current?.scrollTo({ x: i * pageW, animated: true }); pick(tp, 'tap'); }}>
                <Text style={[styles.tabText, tp === template && styles.tabTextOn]}>{t(`share.card.template.${tp}`)}</Text>
              </TouchableOpacity>
            ))}
          </View>
          <View style={styles.formats} accessibilityRole="radiogroup">
            {(['story', 'post'] as const).map(f => (
              <TouchableOpacity key={f} style={[styles.format, f === format && styles.formatOn]} accessibilityRole="radio" accessibilityState={{ selected: f === format }}
                                onPress={() => setFormat(f)}>
                <Ionicons name={f === 'story' ? 'phone-portrait-outline' : 'square-outline'} size={14} color={f === format ? colors.text : colors.muted} />
                <Text style={[styles.formatText, f === format && styles.formatTextOn]}>{t(`share.card.format.${f}`)}</Text>
              </TouchableOpacity>
            ))}
          </View>
          </>}
        </View>
      )}
      {!!toast && (
        <Animated.View entering={FadeInDown.duration(200)} exiting={FadeOut.duration(200)} style={styles.toast} accessibilityLiveRegion="polite">
          <Text style={styles.toastText}>{toast}</Text>
        </Animated.View>
      )}
      <View style={compact ? styles.row : styles.grid}>
        {all.map(ch => {
          const label = ch === 'copy_link' ? (copied ? t('share.copied') : t('share.copyLink')) : ch === 'share_sheet' ? t('share.more')
            : ch === 'save_image' ? t('share.card.save') : LABEL[ch];
          return (
            <TouchableOpacity key={ch} style={[compact ? styles.rowTarget : styles.target, !!busy && busy !== ch && styles.waiting]} onPress={() => go(ch)} disabled={!!busy}
                              accessibilityRole="button" accessibilityLabel={label}>
              <View>
                <TargetIcon channel={ch} copied={copied} />
                {busy === ch && <View style={styles.spin}><ActivityIndicator color="#FFFFFF" /></View>}
              </View>
              <Text style={styles.label} numberOfLines={2}>{label}</Text>
            </TouchableOpacity>
          );
        })}
      </View>
      {/* Full screen: the card on screen, as big as it fits; a tap anywhere closes it. */}
      {compact && proof && (
        <Modal visible={full} transparent animationType="fade" onRequestClose={() => setFull(false)} statusBarTranslucent>
          <Pressable style={styles.full} onPress={() => setFull(false)} accessibilityRole="button" accessibilityLabel={t('close', { ns: 'common' })}>
            {(() => {
              const h = Math.min(winH * 0.86, (winW - 32) * 16 / 9);
              return scaled([{ ...proofLayer(template, 'story'), k: `full:${template}` }], h * 9 / 16, h);
            })()}
          </Pressable>
        </Modal>
      )}
    </View>
  );
});

const wait = (ms: number) => new Promise(r => setTimeout(r, ms));

const BRAND: Partial<Record<ShareChannel, string>> = {
  facebook_story: '#1877F2', whatsapp: '#25D366', zalo: '#0068FF', messenger: '#0A7CFF', telegram: '#229ED9', x: '#000000',
};
const ICON: Partial<Record<ShareChannel, IconName>> = {
  instagram_story: 'logo-instagram', facebook_story: 'logo-facebook', whatsapp: 'logo-whatsapp', telegram: 'paper-plane',
};
const SIZE = 56;

/** A target's round icon: the app's colours (Instagram's gradient), Copy link and More in the theme. */
function TargetIcon({ channel, copied }: { channel: Target; copied: boolean }) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  if (channel === 'copy_link' || channel === 'share_sheet' || channel === 'save_image') {
    const name: IconName = channel === 'share_sheet' ? 'ellipsis-horizontal' : channel === 'save_image' ? 'download-outline' : copied ? 'checkmark' : 'link-outline';
    return <View style={[styles.icon, styles.plain]}><Ionicons name={name} size={26} color={colors.text} /></View>;
  }
  return (
    <View style={[styles.icon, { backgroundColor: BRAND[channel] ?? 'transparent' }]}>
      {channel === 'instagram_story' && (
        <Svg width={SIZE} height={SIZE} style={StyleSheet.absoluteFill}>
          <Defs>
            <LinearGradient id="ig" x1="0" y1="1" x2="1" y2="0">
              <Stop offset="0" stopColor="#FEDA75" /><Stop offset="0.35" stopColor="#FA7E1E" />
              <Stop offset="0.65" stopColor="#D62976" /><Stop offset="1" stopColor="#4F5BD5" />
            </LinearGradient>
          </Defs>
          <Rect width={SIZE} height={SIZE} fill="url(#ig)" />
        </Svg>
      )}
      {channel === 'x' ? (
        <Svg width={24} height={24} viewBox="0 0 24 24">
          <Path fill="#FFFFFF" d="M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z" />
        </Svg>
      ) : channel === 'zalo' ? (
        <Text style={styles.zalo}>Zalo</Text>
      ) : channel === 'messenger' ? (
        <Svg width={28} height={28} viewBox="0 0 24 24">
          <Path fill="#FFFFFF" d="M12 2C6.36 2 2 6.13 2 11.7c0 2.91 1.19 5.44 3.14 7.17.16.14.26.35.27.57l.05 1.78c.02.57.6.94 1.12.71l1.99-.88c.17-.07.36-.09.53-.04.92.25 1.9.39 2.9.39 5.64 0 10-4.13 10-9.7S17.64 2 12 2zm6 7.46-2.94 4.66c-.47.74-1.47.93-2.17.4l-2.34-1.75a.6.6 0 0 0-.72 0l-3.16 2.4c-.42.32-.97-.18-.69-.63l2.94-4.66c.47-.74 1.47-.93 2.17-.4l2.34 1.75a.6.6 0 0 0 .72 0l3.16-2.4c.42-.32.97.18.69.63z" />
        </Svg>
      ) : (
        <Ionicons name={ICON[channel] ?? 'share-outline'} size={28} color="#FFFFFF" />
      )}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  // Full width even in a centered column (the post screen): one page = this width, the targets row fits.
  wrap:      { gap: 16, alignSelf: 'stretch' },
  preview:   { alignSelf: 'center', borderRadius: 16, overflow: 'hidden', backgroundColor: c.bg3 },
  hero:      { transform: [{ rotate: '-2deg' }], marginVertical: 8, borderRadius: 16, shadowColor: c.shadow, shadowOpacity: 0.28, shadowRadius: 18,
               shadowOffset: { width: 0, height: 12 }, elevation: 10 },
  loading:   { alignItems: 'center', justifyContent: 'center' },
  grid:      { flexDirection: 'row', flexWrap: 'wrap', rowGap: 14 },
  target:    { width: '25%', alignItems: 'center', gap: 6, paddingHorizontal: 2 },
  waiting:   { opacity: 0.4 },
  icon:      { width: SIZE, height: SIZE, borderRadius: Radius.full, overflow: 'hidden', alignItems: 'center', justifyContent: 'center' },
  plain:     { backgroundColor: c.bg3, borderWidth: 1, borderColor: c.line },
  label:     { fontSize: FontSizes.xs, lineHeight: 16, fontWeight: '600', color: c.text, textAlign: 'center' },
  spin:      { ...StyleSheet.absoluteFill, borderRadius: Radius.full, alignItems: 'center', justifyContent: 'center', backgroundColor: c.scrim },
  tabs:      { flexDirection: 'row', justifyContent: 'center', gap: 8, marginTop: 12 },
  tab:       { paddingHorizontal: 14, minHeight: 36, justifyContent: 'center', borderRadius: Radius.full, borderWidth: 1, borderColor: c.line, backgroundColor: c.bg2 },
  tabOn:     { backgroundColor: c.text, borderColor: c.text },
  tabText:   { fontSize: FontSizes.xs, fontWeight: '700', color: c.text },
  tabTextOn: { color: c.bg },
  formats:   { flexDirection: 'row', justifyContent: 'center', gap: 6, marginTop: 8 },
  format:    { flexDirection: 'row', alignItems: 'center', gap: 5, paddingHorizontal: 12, minHeight: 32, borderRadius: Radius.full },
  formatOn:  { backgroundColor: c.bg3 },
  formatText: { fontSize: FontSizes.xs, fontWeight: '700', color: c.muted },
  formatTextOn: { color: c.text },
  row:       { flexDirection: 'row', justifyContent: 'space-between' },
  rowTarget: { flex: 1, alignItems: 'center', gap: 6, paddingHorizontal: 1 },
  dotsRow:   { alignItems: 'center', gap: 4, marginTop: 10 },
  dots:      { flexDirection: 'row', gap: 8 },
  dot:       { width: 7, height: 7, borderRadius: 4, backgroundColor: c.line },
  dotOn:     { width: 20, backgroundColor: c.text },
  dotsLabel: { fontSize: FontSizes.tiny, fontWeight: '700', color: c.muted },
  full:      { flex: 1, backgroundColor: 'rgba(0,0,0,0.88)', alignItems: 'center', justifyContent: 'center' },
  toast:     { alignSelf: 'center', backgroundColor: c.text, borderRadius: Radius.full, paddingHorizontal: 16, paddingVertical: 10, maxWidth: '100%' },
  zalo:      { fontSize: FontSizes.body, fontWeight: '800', color: '#FFFFFF', letterSpacing: -0.3 },
  toastText: { fontSize: FontSizes.xs, fontWeight: '700', color: c.bg, textAlign: 'center' },
});
