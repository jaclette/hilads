import { useEffect } from 'react';
import { Pressable, Text, View } from 'react-native';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { Ionicons } from '@expo/vector-icons';
import { api } from '@/api/client';
import { track } from '@/services/analytics';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';
import { Space, FontSizes, Border, type ThemeColors } from '@/constants';

import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import type { DmMessage } from '@/types';

/** The destinations a message button can open (backend MessageButton::DESTS). */
export type ButtonDest = 'today' | 'photo' | 'profile_photo' | 'winner_form' | 'friends' | 'invite' | 'photo_view' | 'trip' | 'reply';
const DESTS: ButtonDest[] = ['today', 'photo', 'profile_photo', 'winner_form', 'friends', 'invite', 'photo_view', 'trip', 'reply'];

/** The button of a message, or null: payload.button, else the older welcome (action) and winner (kind) messages. */
export function messageButton(msg: DmMessage): { dest: ButtonDest; proofId?: string; rightId?: string; done: boolean } | null {
  const p = msg.payload;
  if (!p) return null;
  const b = p.button;
  if (b && DESTS.includes(b.dest as ButtonDest)) {
    return { dest: b.dest as ButtonDest, proofId: b.proofId, rightId: b.rightId, done: !!b.done };
  }
  if (p.kind === 'welcome' && p.action) return { dest: p.action === 'profile' ? 'profile_photo' : 'today', done: false };
  if (p.kind === 'winner_form') return { dest: 'winner_form', rightId: p.rightId, done: false };
  return null;
}

const ROUTES: Record<Exclude<ButtonDest, 'reply' | 'photo_view'>, string> = {
  today:         '/daily/today?source=message_button',
  photo:         '/daily/proof',
  profile_photo: '/settings/profile?focus=photo',
  winner_form:   '/daily/winner?from=dm',
  friends:       '/friends',
  invite:        '/invite',
  trip:          '/(tabs)/trip',
};

const shown = new Set<string>();

/**
 * One action button under a message from @jaclette's welcome or @hilads (2026-12-26): full width, the app's orange,
 * attached under the bubble. The receiver taps it; it turns into a quiet "Done" once done and stays tappable. The
 * sender sees it greyed (what the other person got).
 */
export function MessageActionButton({ msg, isMine, otherName, onReply }: {
  msg: DmMessage; isMine: boolean; otherName: string; onReply: () => void;
}) {
  const router = useRouter();
  const { t } = useTranslation('dm');
  const { colors } = useTheme();
  const styles = useThemedStyles(makeStyles);
  const b = messageButton(msg);
  const kind = msg.payload?.kind ?? 'other';

  useEffect(() => {
    if (!b || isMine || !msg.id || shown.has(msg.id)) return;
    shown.add(msg.id);
    track('message_button_shown', { dest: b.dest, kind, done: b.done });
  }, [msg.id, b?.dest, isMine]); // eslint-disable-line react-hooks/exhaustive-deps

  if (!b) return null;
  // "Write to Jacques": the message's sender, on both sides (the sender sees what the other person got).
  const label = t(`button.${b.dest}`, { name: msg.sender_name || otherName });

  if (isMine) {
    return (
      <View style={[styles.btn, styles.sent]} accessibilityLabel={t('button.sentA11y', { label })}>
        <Text style={styles.sentText} numberOfLines={1}>{label}</Text>
      </View>
    );
  }

  const onPress = () => {
    track('message_button_tapped', { dest: b.dest, kind, done: b.done });
    if (kind === 'welcome') api.post('/welcome/tapped', { dest: b.dest }).catch(() => {});
    if (b.dest === 'winner_form') track('winner_dm_button_tapped', {});
    if (b.dest === 'reply') { onReply(); return; }
    if (b.dest === 'photo_view') { if (b.proofId) router.push(`/p/${encodeURIComponent(b.proofId)}` as never); return; }
    router.push(ROUTES[b.dest] as never);
  };

  if (b.done) {
    return (
      <Pressable style={[styles.btn, styles.done]} onPress={onPress} accessibilityRole="button" testID="dm-message-button" accessibilityLabel={`${label}, ${t('button.done')}`}>
        <Ionicons name="checkmark" size={16} color={colors.muted} />
        <Text style={styles.doneText}>{t('button.done')}</Text>
      </Pressable>
    );
  }
  return (
    <Pressable style={styles.btn} onPress={onPress} accessibilityRole="button" testID="dm-message-button">
      <CtaFill />
      <Text style={styles.text} numberOfLines={1}>{label}</Text>
    </Pressable>
  );
}

const makeStyles = (c: ThemeColors) => ({
  btn:      { ...ctaSurface(c), alignSelf: 'stretch' as const, marginTop: Space.sm, minHeight: 44, borderRadius: 999, flexDirection: 'row' as const,
              alignItems: 'center' as const, justifyContent: 'center' as const, gap: 6, paddingHorizontal: Space.lg, overflow: 'hidden' as const },
  text:     { fontSize: FontSizes.sm, fontWeight: '800' as const, color: c.onCtaFill },
  sent:     { backgroundColor: c.bg3, borderWidth: Border, borderColor: c.separator, opacity: 0.7 },
  sentText: { fontSize: FontSizes.sm, fontWeight: '700' as const, color: c.muted },
  done:     { backgroundColor: 'transparent', borderWidth: Border, borderColor: c.separator },
  doneText: { fontSize: FontSizes.sm, fontWeight: '700' as const, color: c.muted },
});
