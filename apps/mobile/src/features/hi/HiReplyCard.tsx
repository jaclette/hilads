import { useEffect, useRef, useState } from 'react';
import { Text, View, StyleSheet } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useTranslation } from 'react-i18next';
import { Space, Type, IconSize, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { Avatar, CityFlag, Tappable } from '@/ui';
import { tint } from '@/ui/joy';
import { track } from '@/services/analytics';
import type { HiReplyCard as Card } from '@/api/hi';
import { WORLD_CARD } from './HiQuestionCard';
import { groupTone } from './HiChatsV2';
import { hiTime } from './time';

/** Closed cards: the newest one closed, by time (this phone). A newer reply or mention shows a card again. */
const KEY = 'hi.replyCard.closedAt.v1';

/**
 * Someone replied to me or mentioned me in my city or World chat (2026-12-26, docs/mockups/hi-new-messages.html,
 * panel 2): one card, the newest, above Conversations. It goes once the message is read (the server stops sending it)
 * or when I close it. Ordinary new messages never make a card: those only use the group row.
 */
export function HiReplyCard({ card, chatName, cityCountry, onReply, onOpen, onMore }: {
  card: Card;
  /** "World chat" / "Paris chat", as the row says it. */
  chatName: string;
  cityCountry: string | null;
  onReply: () => void;
  onOpen: () => void;
  onMore: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors, theme } = useTheme();
  const { t } = useTranslation('common');
  const [closedAt, setClosedAt] = useState<number | null | undefined>(undefined);
  useEffect(() => { AsyncStorage.getItem(KEY).then(v => setClosedAt(v ? Number(v) : null)).catch(() => setClosedAt(null)); }, []);
  const visible = closedAt !== undefined && (closedAt === null || card.at > closedAt);
  const shown = useRef<string | null>(null);
  useEffect(() => {
    if (!visible || shown.current === card.id) return;
    shown.current = card.id;
    track('hi_reply_card_shown', { kind: card.kind, scope: card.scope, more: card.more });
  }, [visible, card.id]); // eslint-disable-line react-hooks/exhaustive-deps
  if (!visible) return null;

  const world = card.scope === 'world';
  const tone = groupTone(card.scope, theme);
  const ground = world ? tint(WORLD_CARD[0], 0.14) : colors.primaryTint;
  const title = t(card.kind === 'reply' ? 'hiHub.repliedToYou' : 'hiHub.mentionedYou', { name: card.from.name, chat: chatName });
  const close = () => {
    track('hi_reply_card_closed', { kind: card.kind, scope: card.scope });
    setClosedAt(card.at);
    AsyncStorage.setItem(KEY, String(card.at)).catch(() => {});
  };
  return (
    <View style={[styles.card, { backgroundColor: ground, borderColor: tone }]} testID="hi-reply-card">
      <View style={styles.head}>
        <View style={styles.icon}>
          {world ? <Ionicons name="globe-outline" size={17} color={tone} /> : <CityFlag country={cityCountry} size={18} />}
        </View>
        <Text style={styles.title} numberOfLines={2}>{title}</Text>
        <Tappable onPress={close} accessibilityRole="button" accessibilityLabel={t('hiHub.cardClose')} hitSlop={10} testID="hi-reply-card-close">
          <Ionicons name="close" size={IconSize.md} color={colors.muted} />
        </Tappable>
      </View>
      <View style={styles.msg}>
        <Avatar uri={card.from.photoUrl} name={card.from.name} size={36} />
        <View style={styles.msgBody}>
          <View style={styles.who}>
            <Text style={styles.name} numberOfLines={1}>{card.from.name}</Text>
            {!!card.from.country && <CityFlag country={card.from.country} size={13} />}
            <Text style={styles.time} maxFontSizeMultiplier={1.3}>{hiTime(card.at)}</Text>
          </View>
          <View style={styles.bubble}>
            <Text style={styles.text} numberOfLines={4}>{card.image ? t('hiHub.photo') : card.text}</Text>
          </View>
        </View>
      </View>
      <View style={styles.actions}>
        <Tappable style={[styles.btn, { backgroundColor: tone }]} onPress={onReply} accessibilityRole="button" testID="hi-reply-card-reply">
          <Text style={styles.btnText} maxFontSizeMultiplier={1.3}>{t('hiHub.cardReply')}</Text>
        </Tappable>
        <Tappable style={[styles.btn, styles.btnOutline, { borderColor: tone }]} onPress={onOpen} accessibilityRole="button" testID="hi-reply-card-open">
          <Text style={[styles.btnText, { color: tone }]} maxFontSizeMultiplier={1.3}>{t('hiHub.cardOpen')}</Text>
        </Tappable>
      </View>
      {card.more > 0 && (
        <Tappable onPress={onMore} accessibilityRole="button" style={styles.more} testID="hi-reply-card-more">
          <Text style={[styles.moreText, { color: tone }]}>{t('hiHub.cardMore', { count: card.more })}</Text>
        </Tappable>
      )}
    </View>
  );
}

const WHITE = '#FFFFFF';
const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:     { borderRadius: 22, borderWidth: 2, paddingVertical: Space.md, paddingHorizontal: Space.md, gap: Space.sm },
  head:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  icon:     { width: 30, height: 30, borderRadius: 10, backgroundColor: c.bg, alignItems: 'center', justifyContent: 'center' },
  title:    { ...Type.label, fontSize: 14.5, fontWeight: '800', color: c.text, flex: 1 },
  msg:      { flexDirection: 'row', gap: Space.sm },
  msgBody:  { flex: 1, minWidth: 0, gap: 3 },
  who:      { flexDirection: 'row', alignItems: 'center', gap: 6 },
  name:     { ...Type.caption, fontSize: 13, fontWeight: '800', color: c.text, flexShrink: 1 },
  time:     { ...Type.caption, fontSize: 12, color: c.muted },
  bubble:   { alignSelf: 'flex-start', backgroundColor: c.bg, borderRadius: 16, borderTopLeftRadius: 4, paddingVertical: Space.xs, paddingHorizontal: Space.md },
  text:     { ...Type.body, fontSize: 14.5, lineHeight: 19, color: c.text },
  actions:  { flexDirection: 'row', gap: Space.sm, marginTop: Space.xs },
  btn:      { flex: 1, minHeight: 44, borderRadius: 999, alignItems: 'center', justifyContent: 'center', paddingHorizontal: Space.sm },
  btnOutline: { backgroundColor: 'transparent', borderWidth: 1.5 },
  btnText:  { ...Type.label, fontSize: 14, fontWeight: '800', color: WHITE },
  more:     { alignSelf: 'center', paddingVertical: Space.xs, minHeight: 32, justifyContent: 'center' },
  moreText: { ...Type.caption, fontSize: 13, fontWeight: '800' },
});
