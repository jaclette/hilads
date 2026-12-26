import { useEffect, useRef, useState } from 'react';
import { Animated, Easing, Keyboard, Pressable, StyleSheet, Text, TextInput, View } from 'react-native';
import { router } from 'expo-router';
import * as Haptics from 'expo-haptics';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { useSafeAreaInsets } from 'react-native-safe-area-context';
import { KeyboardStickyView } from 'react-native-keyboard-controller';
import { useReducedMotion } from 'react-native-reanimated';
import { Space, FontSizes, Radius, type ThemeColors } from '@/constants';
import { useApp } from '@/context/AppContext';
import { useThemedStyles } from '@/context/ThemeContext';
import { track } from '@/services/analytics';
import type { DailyProof } from '@/types';
import { fetchDailyProofStates, fetchPhotoMentionSuggestions } from '@/api/daily';
import { togglePhotoReaction, type PhotoReactionState } from '@/api/reactions';
import { openReactions } from '@/features/chat/ReactionsSheet';
import type { MentionSuggestion } from '@/api/mentions';
import { MentionSuggestions } from '@/features/chat/MentionSuggestions';
import { detectActiveMention } from '@/lib/mentions';
import { sendComment } from './comments';
import { COMMENT_MAX } from './PhotoCommentsSheet';
import type { TextInputInstance } from 'react-native';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';

const QUICK = ['🔥', '😍', '😂'];

/** The bar's height above the bottom safe area (the content above it leaves this much room). */
export const COMMENT_BAR_H = 60;

/**
 * The photo viewer's inline comment bar (like a Story's "Send message"): a translucent pill
 * "Add a comment…" and three quick reactions. Focused, it rides on the keyboard (its real
 * height on every change: ABC ↔ emoji ↔ GIF) and `onComposing(true)` lets the viewer pause and
 * dim the photo. Typing "@" suggests who to mention (the photo's author and commenters first,
 * as in the comments sheet). Send posts to the photo's thread (the comments sheet's API), a "✓ Sent" toast, the count goes up, the keyboard closes. A reaction
 * posts that emoji at once, floating up, with a haptic. Guests go to sign-up first.
 *
 * Since 2026-12-26 (owner) the three are reactions, not comments: one of each per player per photo, tapping again
 * removes it (the button shows mine), small counters above the bar open who reacted (the likes' sheet). Not on my own
 * photo: there only the counters.
 */
export function StoryCommentBar({ proof, onComposing, focusKey = 0 }: { proof: DailyProof; onComposing: (composing: boolean) => void; focusKey?: number }) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('daily');
  const insets = useSafeAreaInsets();
  const reduced = useReducedMotion();
  const { account } = useApp();
  const [text, setText] = useState('');
  const [focused, setFocused] = useState(false);
  const [notice, setNotice] = useState<string | null>(null);
  const [floats, setFloats] = useState<{ id: number; emoji: string; left: number }[]>([]);
  const input = useRef<TextInputInstance>(null);
  const seq = useRef(0);
  const own = !!proof.isMine;
  const [reactions, setReactions] = useState<PhotoReactionState | null>(null);
  useEffect(() => {
    let live = true;
    setReactions(null);
    fetchDailyProofStates([proof.id]).then(r => { const s = (r.items[proof.id] as { reactions?: PhotoReactionState } | undefined)?.reactions; if (live && s) setReactions(s); }).catch(() => {});
    return () => { live = false; };
  }, [proof.id]);
  // @ autocomplete, as in the comments sheet: the photo's author and its commenters first (server side).
  const cursor = useRef(0);
  const [mention, setMention] = useState<{ query: string; at: number } | null>(null);
  const [suggestions, setSuggestions] = useState<MentionSuggestion[]>([]);
  useEffect(() => {
    if (!mention || !account) { setSuggestions([]); return; }
    let live = true;
    const id = setTimeout(() => {
      fetchPhotoMentionSuggestions(proof.id, mention.query).then(r => { if (live) setSuggestions(r); });
    }, 250);
    return () => { live = false; clearTimeout(id); };
  }, [mention, proof.id, account]);
  const onChangeText = (v: string) => {
    const next = v.slice(0, COMMENT_MAX);
    setText(next);
    setMention(detectActiveMention(next.slice(0, cursor.current || next.length)));
  };
  const onSelectMention = (m: MentionSuggestion) => {
    if (!mention) return;
    Haptics.selectionAsync().catch(() => {});
    const end = mention.at + 1 + mention.query.length;
    setText(`${text.slice(0, mention.at)}@${m.username} ${text.slice(end)}`.slice(0, COMMENT_MAX));
    setMention(null);
  };
  const timer = useRef<ReturnType<typeof setTimeout> | null>(null);

  useEffect(() => { onComposing(focused); }, [focused]); // eslint-disable-line react-hooks/exhaustive-deps
  // "Say thanks to…" (the likes card's viewer): the field opens with the keyboard, empty (the player writes it).
  useEffect(() => { if (focusKey > 0) input.current?.focus(); }, [focusKey]);
  // Another photo: a fresh bar.
  useEffect(() => { setText(''); setMention(null); }, [proof.id]);
  useEffect(() => () => { if (timer.current) clearTimeout(timer.current); onComposing(false); }, []); // eslint-disable-line react-hooks/exhaustive-deps

  const say = (msg: string) => {
    if (timer.current) clearTimeout(timer.current);
    setNotice(msg);
    timer.current = setTimeout(() => setNotice(null), 1800);
  };
  const needAccount = () => {
    if (account) return false;
    Keyboard.dismiss();
    router.push('/auth-gate?reason=daily_comment' as never);
    return true;
  };
  const post = async (body: string, source: 'bar' | 'reaction') => {
    if (!account) return;
    const err = await sendComment(proof.id, body, account, null, !!proof.isMine);
    track('photo_comment_inline', { source, ok: err === null });
    if (err === null) {
      if (source === 'bar') say(`✓ ${t('comments.sent')}`);
    } else if (err === 'moderation_blocked' || err === 'invalid_body' || err === 'rate_limited') {
      if (source === 'bar') setText(body);
      say(t(`comments.errors.${err}`));
    } else if (err === 'signup_required') {
      needAccount();
    } else {
      say(t('comments.failed'));
    }
  };
  const send = () => {
    const body = text.trim();
    if (!body || needAccount()) return;
    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light).catch(() => {});
    setText('');
    setMention(null);
    input.current?.blur();
    Keyboard.dismiss();
    post(body, 'bar');
  };
  const react = (emoji: string, i: number) => {
    if (needAccount()) return;
    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Medium).catch(() => {});
    if (!reduced) {
      const id = ++seq.current;
      setFloats(f => [...f, { id, emoji, left: i }]);
      setTimeout(() => setFloats(f => f.filter(x => x.id !== id)), 1100);
    }
    // A reaction, not a comment (2026-12-26): toggled at once, the server's count after.
    const wasMine = reactions?.mine.includes(emoji) ?? false;
    setReactions(r => {
      const base = r ?? { counts: {}, mine: [] };
      return { counts: { ...base.counts, [emoji]: Math.max(0, (base.counts[emoji] ?? 0) + (wasMine ? -1 : 1)) },
               mine: wasMine ? base.mine.filter(m => m !== emoji) : [...base.mine, emoji] };
    });
    track('photo_reaction_tapped', { emoji, on: !wasMine });
    track('photo_comment_inline', { source: 'reaction', ok: true });   // the old chart keeps counting the taps
    togglePhotoReaction(proof.id, emoji).then(setReactions).catch(() => say(t('comments.failed')));
  };
  const counted = QUICK.filter(e => (reactions?.counts[e] ?? 0) > 0);

  return (
    <KeyboardStickyView offset={{ closed: 0, opened: insets.bottom }} style={styles.wrap} pointerEvents="box-none">
      {!!notice && <View style={styles.toast} pointerEvents="none"><Text style={styles.toastText}>{notice}</Text></View>}
      {/* Typing "@lan": who to mention, right above the bar. */}
      {focused && mention !== null && suggestions.length > 0 && (
        <View style={styles.mentions}><MentionSuggestions suggestions={suggestions} onSelect={onSelectMention} /></View>
      )}
      {/* The reactions so far: small counters, a tap shows who (2026-12-26). */}
      {!focused && counted.length > 0 && (
        <Pressable style={styles.counters} hitSlop={6} accessibilityRole="button" testID="story-reactions"
                   accessibilityLabel={counted.map(e => `${e} ${reactions?.counts[e] ?? 0}`).join(', ')}
                   onPress={() => { track('photo_reactions_opened', { own }); openReactions({ kind: 'photo', messageId: proof.id, place: 'photo', from: 'pill' }); }}>
          {counted.map(e => (
            <View key={e} style={styles.counter}><Text style={styles.counterEmoji}>{e}</Text><Text style={styles.counterText}>{reactions?.counts[e] ?? 0}</Text></View>
          ))}
        </Pressable>
      )}
      <View style={[styles.row, { paddingBottom: insets.bottom + 8 }]}>
        <View style={styles.pill}>
          <TextInput
            ref={input}
            value={text}
            onChangeText={onChangeText}
            onSelectionChange={({ nativeEvent: { selection } }) => { cursor.current = selection.end; }}
            placeholder={account ? t('comments.placeholder') : t('comments.placeholderGuest')}
            placeholderTextColor="rgba(255,255,255,0.75)"
            style={styles.input}
            onFocus={() => { if (needAccount()) { input.current?.blur(); return; } setFocused(true); }}
            onBlur={() => { setFocused(false); setMention(null); }}
            returnKeyType="send"
            submitBehavior="blurAndSubmit"
            onSubmitEditing={send}
            multiline={false}
            maxLength={COMMENT_MAX}
            accessibilityLabel={t('comments.placeholder')}
            testID="story-comment-input"
          />
          {text.trim().length > 0 && (
            <Pressable onPress={send} hitSlop={8} style={styles.send} accessibilityRole="button" accessibilityLabel={t('comments.send', { defaultValue: 'Send' })}>
              <CtaFill />
              <Ionicons name="arrow-up" size={18} color="#FFFFFF" />
            </Pressable>
          )}
        </View>
        {!focused && !own && QUICK.map((e, i) => (
          <Pressable key={e} onPress={() => react(e, i)} hitSlop={4} style={[styles.quick, reactions?.mine.includes(e) && styles.quickOn]} accessibilityRole="button" accessibilityLabel={e}
                     accessibilityState={{ selected: reactions?.mine.includes(e) ?? false }} testID={`story-react-${i}`}>
            <Text style={styles.quickText}>{e}</Text>
            {floats.filter(f => f.left === i).map(f => <Float key={f.id} emoji={f.emoji} />)}
          </Pressable>
        ))}
      </View>
    </KeyboardStickyView>
  );
}

/** A reaction floating up and away from its button. */
function Float({ emoji }: { emoji: string }) {
  const styles = useThemedStyles(makeStyles);
  const t = useRef(new Animated.Value(0)).current;
  useEffect(() => { Animated.timing(t, { toValue: 1, duration: 1000, easing: Easing.out(Easing.quad), useNativeDriver: true }).start(); }, [t]);
  return (
    <Animated.Text pointerEvents="none" style={[styles.float, {
      opacity: t.interpolate({ inputRange: [0, 0.7, 1], outputRange: [1, 1, 0] }),
      transform: [
        { translateY: t.interpolate({ inputRange: [0, 1], outputRange: [0, -170] }) },
        { scale: t.interpolate({ inputRange: [0, 0.25, 1], outputRange: [0.8, 1.5, 1.2] }) },
      ],
    }]}>{emoji}</Animated.Text>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  wrap:      { position: 'absolute', left: 0, right: 0, bottom: 0 },
  row:       { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingHorizontal: Space.md, paddingTop: Space.sm },
  pill:      { flex: 1, flexDirection: 'row', alignItems: 'center', minHeight: 44, paddingLeft: Space.lg, paddingRight: Space.sm, borderRadius: Radius.full,
               borderWidth: 1, borderColor: 'rgba(255,255,255,0.55)', backgroundColor: 'rgba(0,0,0,0.28)' },
  input:     { flex: 1, paddingVertical: Space.md, fontSize: FontSizes.sm, color: c.white },
  send:      { width: 32, height: 32, borderRadius: 16, ...ctaSurface(c), borderBottomWidth: 0, alignItems: 'center', justifyContent: 'center' },
  quick:     { width: 40, height: 44, alignItems: 'center', justifyContent: 'center' },
  quickText: { fontSize: FontSizes.xl },
  quickOn:   { backgroundColor: 'rgba(255,255,255,0.24)', borderRadius: 22 },
  counters:  { flexDirection: 'row', alignSelf: 'flex-start', gap: Space.xs, marginLeft: Space.md, marginBottom: Space.xs },
  counter:   { flexDirection: 'row', alignItems: 'center', gap: 3, paddingHorizontal: Space.sm, paddingVertical: 3, borderRadius: Radius.full, backgroundColor: 'rgba(0,0,0,0.42)' },
  counterEmoji: { fontSize: 13 },
  counterText:  { fontSize: 12, fontWeight: '800', color: '#FFFFFF' },
  float:     { position: 'absolute', top: 0, fontSize: 30 },
  mentions:  { marginHorizontal: Space.md, marginBottom: Space.xs, borderRadius: Radius.card, overflow: 'hidden' },
  toast:     { alignSelf: 'center', marginBottom: Space.sm, paddingHorizontal: Space.lg, paddingVertical: Space.sm, borderRadius: Radius.full, backgroundColor: 'rgba(0,0,0,0.7)' },
  toastText: { fontSize: FontSizes.sm, fontWeight: '800', color: c.white },
});
