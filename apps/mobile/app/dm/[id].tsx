/**
 * DM conversation screen - redesigned for Hilads visual identity.
 *
 * Two open modes (set by route params):
 *   Notification:  conv param present → open existing conversation by conversationId directly
 *   Profile flow:  no conv param → id is a userId, call findOrCreateDM to resolve thread
 */

import { useState, useEffect, useRef, useCallback } from 'react';
import {
  View, Text, FlatList, TextInput, TouchableOpacity, Pressable,
  ActivityIndicator, StyleSheet, Platform,
  Animated, Alert, Linking, Keyboard,
} from 'react-native';
import { EmojiPanel } from '@/features/chat/EmojiPanel';
import { ShareSheet } from '@/features/chat/ShareSheet';
import { LocationPicker } from '@/features/chat/LocationPicker';
import * as Haptics from 'expo-haptics';
import * as ImagePicker from 'expo-image-picker';
import { requestFeatureLocation } from '@/lib/geoFeature';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useRouter, useLocalSearchParams } from 'expo-router';
import { useTranslation } from 'react-i18next';
import i18n from '@/i18n';
import { Ionicons } from '@expo/vector-icons';
import { useDMThread } from '@/hooks/useDMThread';
import { findOrCreateDM, toggleDmReaction, fetchConversations } from '@/api/conversations';
import { api } from '@/api/client';
import { submitBlock } from '@/api/blocks';
import { useApp } from '@/context/AppContext';
import { ProfileActionSheet } from '@/features/profile/ProfileActionSheet';
import { canAccessProfile } from '@/lib/profileAccess';
import { track } from '@/services/analytics';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';
import { openReactions } from '@/features/chat/ReactionsSheet';
import { pickFromLibrary } from '@/lib/photoPicker';
import { linkifyText, extractFirstUrl } from '@/lib/linkify';
import { LinkPreviewCard } from '@/features/chat/LinkPreviewCard';
import * as Clipboard from 'expo-clipboard';
import { Space, Border, FontSizes, Spacing, Radius, type ThemeColors } from '@/constants';
import { Avatar, Button, EmptyState, IconButton } from '@/ui';
import { useChatMute } from '@/features/hi/mute';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { avatarColor } from '@/lib/avatarColors';
import { isSameDay, formatDateLabel, formatSmartTime } from '@/lib/messageTime';
import { ImagePreviewModal } from '@/features/chat/ImagePreviewModal';
import { MessageActionSheet } from '@/features/chat/MessageActionSheet';
import { MessageImage } from '@/features/chat/MessageImage';
import { ReactionPills } from '@/features/chat/ReactionPills';
import { ReactionBurstOverlay } from '@/features/chat/ReactionBurstOverlay';
import { reactionEmitter, EMOJI_TO_TYPE } from '@/lib/reactionEmitter';
import type { DmMessage, ReplyRef } from '@/types';
import { goBack } from '@/lib/nav';
import { KeyboardAvoidingView } from 'react-native-keyboard-controller';
import { openUrl } from '@/lib/openUrl';

// ── Date separator - reused from ChatMessage visual style ─────────────────────

function DateSeparator({ label }: { label: string }) {
  const sepStyles = useThemedStyles(makeSepStyles);
  return (
    <View style={sepStyles.row}>
      <View style={sepStyles.line} />
      <Text style={sepStyles.text}>{label}</Text>
      <View style={sepStyles.line} />
    </View>
  );
}

const makeSepStyles = (c: ThemeColors) => StyleSheet.create({
  row:  { flexDirection: 'row', alignItems: 'center', marginVertical: Space.lg, paddingHorizontal: Spacing.md, gap: Space.md },
  line: { flex: 1, height: 1, backgroundColor: c.line },
  text: { fontSize: FontSizes.xs, fontWeight: '700', color: c.muted },
});

// ── Message row ───────────────────────────────────────────────────────────────
// In a 1:1 DM sender names are omitted - position (left/right) makes it obvious.
// Grouping: consecutive messages from the same sender are visually clustered.
//   isFirst = oldest in the group (top of cluster)
//   isLast  = newest in the group (bottom of cluster, shows timestamp)

interface RowProps {
  msg:                DmMessage;
  isMine:             boolean;
  isFirst:            boolean;   // first (oldest) msg in this sender's run
  isLast:             boolean;   // last  (newest) msg in this sender's run
  color:              string;    // avatar accent color for received messages
  initial:            string;
  dateLabel?:         string;    // if set, render a date separator above this row
  onImagePress:       (uri: string) => void;
  onLongPress?:       (msg: DmMessage) => void;
  onReplyQuotePress?: (replyToId: string) => void;
  isHighlighted?:     boolean;
  onReact?:           (msg: DmMessage, emoji: string) => void;
}

function parseDmLocation(content: string): { line1: string; place: string; lat?: number; lng?: number; addr: string } {
  const parts = content.split('\n');
  const line1 = parts[0] ?? '';
  // Extract the place name from "📍 nick is at Place" - the part after " is at "
  const isAtIdx = line1.indexOf(' is at ');
  const place = isAtIdx !== -1 ? line1.slice(isAtIdx + 7).trim() : '';
  if (parts.length >= 2) {
    const coordParts = (parts[1] ?? '').split(',');
    const lat = parseFloat(coordParts[0] ?? '');
    const lng = parseFloat(coordParts[1] ?? '');
    if (!isNaN(lat) && !isNaN(lng) && coordParts.length === 2) {
      return { line1, place, lat, lng, addr: parts.slice(2).join('\n') };
    }
  }
  return { line1, place, addr: parts.slice(1).join('\n') };
}

function openMaps(lat: number, lng: number, label: string) {
  const encoded = encodeURIComponent(label);
  const url = Platform.OS === 'ios'
    ? `maps://?ll=${lat},${lng}&q=${encoded}`
    : `geo:${lat},${lng}?q=${encoded}`;
  Linking.openURL(url).catch(() => {
    // No maps app answered: OpenStreetMap in the browser (never Google, SPEC 9.5).
    openUrl(`https://www.openstreetmap.org/?mlat=${lat}&mlon=${lng}#map=17/${lat}/${lng}`);
  });
}

function DmLocationBubble({ content, isMine }: { content: string; isMine: boolean }) {
  const dmLocStyles = useThemedStyles(makeDmLocStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('chat');
  const { line1, place, lat, lng, addr } = parseDmLocation(content);
  const hasCoords = lat !== undefined && lng !== undefined;
  const innerContent = (
    <>
      <Ionicons name="location" size={22} color={isMine ? colors.white : colors.primary} style={dmLocStyles.icon} />
      <View style={dmLocStyles.body}>
        <Text style={[dmLocStyles.line1, isMine && dmLocStyles.textMine]} numberOfLines={2}>
          {line1.replace('📍 ', '')}
        </Text>
        {!!addr && <Text style={[dmLocStyles.addr, isMine && dmLocStyles.addrMine]} numberOfLines={2}>{addr}</Text>}
        {hasCoords && <Text style={[dmLocStyles.tapHint, isMine && dmLocStyles.tapHintMine]}>{t('tapMaps')}</Text>}
      </View>
    </>
  );
  const card = <View style={[dmLocStyles.card, isMine ? dmLocStyles.cardMine : dmLocStyles.cardOther]}>{innerContent}</View>;
  if (hasCoords) {
    // Use place name or address as the map label - never the social display wording ("nick is at ...")
    const mapLabel = place || addr;
    return (
      <TouchableOpacity activeOpacity={0.75} onPress={() => openMaps(lat!, lng!, mapLabel)} accessibilityRole="link">
        {card}
      </TouchableOpacity>
    );
  }
  return card;
}

const makeDmLocStyles = (c: ThemeColors) => StyleSheet.create({
  // minWidth required: the bubble row shrinks children to content width, which
  // would collapse the flex body.
  card:        { flexDirection: 'row', alignItems: 'flex-start', gap: Space.md, borderRadius: 18, padding: Space.lg, minWidth: 190, maxWidth: 260 },
  cardOther:   { backgroundColor: c.bg3, borderTopLeftRadius: 6 },
  cardMine:    { backgroundColor: c.caramel, borderTopRightRadius: 6 },
  icon:        { marginTop: 1, flexShrink: 0 },
  body:        { flex: 1, flexShrink: 1, minWidth: 0, gap: Space.xs },
  line1:       { fontSize: FontSizes.sm, fontWeight: '700', color: c.text, lineHeight: 20 },
  addr:        { fontSize: FontSizes.xs, fontWeight: '400', color: c.muted, lineHeight: 17 },
  textMine:    { color: c.white },
  addrMine:    { color: c.onCaramelMuted },
  tapHint:     { fontSize: FontSizes.xs, fontWeight: '600', color: c.primaryText, marginTop: Space.xxs },
  tapHintMine: { color: c.onCaramelMuted },
});

function DmRow({ msg, isMine, isFirst, isLast, color, initial, dateLabel, onImagePress, onLongPress, onReplyQuotePress, isHighlighted, onReact }: RowProps) {
  const { colors } = useTheme();
  const dmReplyStyles = useThemedStyles(makeDmReplyStyles);
  const styles = useThemedStyles(makeStyles);
  const router = useRouter();
  const { t } = useTranslation('dm');
  const { account } = useApp();
  const opacity = useRef(new Animated.Value(0)).current;
  const translateY = useRef(new Animated.Value(6)).current;
  const highlightAnim = useRef(new Animated.Value(0)).current;

  useEffect(() => {
    Animated.parallel([
      Animated.timing(opacity,    { toValue: 1, duration: 180, useNativeDriver: true }),
      Animated.timing(translateY, { toValue: 0, duration: 180, useNativeDriver: true }),
    ]).start();
  }, [opacity, translateY]);

  useEffect(() => {
    if (!isHighlighted) return;
    highlightAnim.setValue(0.22);
    Animated.timing(highlightAnim, { toValue: 0, duration: 1400, useNativeDriver: false }).start();
  }, [isHighlighted, highlightAnim]);

  const isSending = msg.status === 'sending';
  const isFailed  = msg.status === 'failed';

  // Bubble shape: the "tail" corner is only on the first message of each group.
  // Mine (right): bottom-right corner flattened on first.
  // Theirs (left): bottom-left corner flattened on first.
  const bubbleMineShape  = isFirst ? styles.bubbleMineFirst  : undefined;
  const bubbleOtherShape = isFirst ? styles.bubbleOtherFirst : undefined;

  return (
    <>
      {dateLabel && <DateSeparator label={dateLabel} />}
      <Animated.View style={[
        styles.rowWrapper,
        isMine ? styles.rowWrapperMine : styles.rowWrapperOther,
        isFirst ? styles.rowFirst : styles.rowGrouped,
        { opacity, transform: [{ translateY }] },
        { backgroundColor: highlightAnim.interpolate({ inputRange: [0, 0.22], outputRange: ['transparent', colors.primaryTint] }) },
      ]}>
      {/* Received: small avatar dot to the left, visible only on first of group */}
      {/* Tap avatar → open sender's public profile */}
      {!isMine && (
        <View style={styles.avatarSlot}>
          {isFirst && (
            <TouchableOpacity
              onPress={() => {
                if (!canAccessProfile(account)) { router.push('/auth-gate'); return; }
                router.push(`/user/${msg.sender_id}` as Parameters<typeof router.push>[0]);
              }}
              activeOpacity={0.7}
              hitSlop={{ top: 8, bottom: 8, left: 8, right: 8 }}
              accessibilityRole="button"
            >
              <Avatar name={msg.sender_name || initial} size={AVATAR_SIZE} fallback="color" />
            </TouchableOpacity>
          )}
        </View>
      )}

      <View style={[styles.bubbleCol, isMine && styles.bubbleColMine]}>
        {msg.deleted_at ? (
          /* Tombstone - server clears content + image_url, we render a flat italic bubble. */
          <View style={[
            styles.bubble,
            isMine  ? styles.bubbleMine  : styles.bubbleOther,
            isMine  ? bubbleMineShape    : bubbleOtherShape,
            { opacity: 0.6 },
          ]}>
            <Text style={[styles.bubbleText, styles.tombstone]}>
              {i18n.t('messageDeleted', { ns: 'chat' })}
            </Text>
          </View>
        ) : msg.type === 'image' ? (
          <View style={[
            styles.imageBubble,
            isMine  ? styles.bubbleMine  : styles.bubbleOther,
            isMine  ? bubbleMineShape    : bubbleOtherShape,
            isSending && styles.bubbleSending,
            isFailed  && styles.bubbleFailed,
          ]}>
            <MessageImage
              uri={msg.image_url}
              isSending={isSending}
              isFailed={isFailed}
              onPress={msg.image_url ? () => onImagePress(msg.image_url!) : undefined}
              onLongPress={onLongPress ? () => { Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Medium); onLongPress(msg); } : undefined}
              imageStyle={styles.bubbleImage}
              surface="dm"
            />
          </View>
        ) : msg.content?.startsWith('📍') ? (
          <DmLocationBubble content={msg.content} isMine={isMine} />
        ) : (
          <Pressable
            onPress={onLongPress ? () => { Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light); onLongPress(msg); } : undefined}
            onLongPress={onLongPress ? () => { Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Medium); onLongPress(msg); } : undefined}
            delayLongPress={350}
          >
            <View style={[
              styles.bubble,
              isMine  ? styles.bubbleMine  : styles.bubbleOther,
              isMine  ? bubbleMineShape    : bubbleOtherShape,
              isSending && styles.bubbleSending,
              isFailed  && styles.bubbleFailed,
            ]}>
              {msg.replyTo && (
                <TouchableOpacity
                  activeOpacity={msg.replyTo.id && onReplyQuotePress ? 0.65 : 1}
                  onPress={msg.replyTo.id && onReplyQuotePress ? () => onReplyQuotePress!(msg.replyTo!.id!) : undefined}
                  disabled={!msg.replyTo.id || !onReplyQuotePress}
                >
                  <View style={[dmReplyStyles.quote, isMine ? dmReplyStyles.quoteMine : dmReplyStyles.quoteOther]}>
                    <Text style={[dmReplyStyles.name, isMine && dmReplyStyles.nameMine]}>{msg.replyTo.nickname}</Text>
                    <Text style={[dmReplyStyles.text, isMine && dmReplyStyles.textMine]} numberOfLines={2}>
                      {msg.replyTo.type === 'image' ? t('photoLabel', { ns: 'common' }) : (msg.replyTo.content || t('originalUnavailable', { ns: 'chat' }))}
                    </Text>
                  </View>
                </TouchableOpacity>
              )}
              <Text style={[styles.bubbleText, isMine && styles.bubbleTextMine]}>
                {linkifyText(msg.content)}
                {msg.edited_at && (
                  <Text style={[styles.edited, isMine && styles.editedMine]}>
                    {`  ${i18n.t('edited', { ns: 'chat' })}`}
                  </Text>
                )}
              </Text>
              {(() => {
                const u = extractFirstUrl(msg.content);
                return u ? <LinkPreviewCard url={u} isMine={isMine} /> : null;
              })()}
              {msg.payload?.kind === 'welcome' && !!msg.payload.action && !!msg.payload.label && !isMine && (
                // @jaclette's welcome message (Welcome): today's challenge or the profile editor, one tap.
                <Pressable style={styles.winnerFormBtn} accessibilityRole="button" testID="dm-welcome-button"
                           onPress={() => {
                             const action = msg.payload?.action;
                             track('welcome_button_tapped', { action });
                             api.post('/welcome/tapped', { action }).catch(() => {});
                             router.push((action === 'profile' ? '/settings/profile' : '/daily/today?source=welcome_dm') as never);
                           }}>
                  <CtaFill />
                  <Text style={styles.winnerFormText}>{msg.payload.label}</Text>
                </Pressable>
              )}
              {msg.payload?.kind === 'winner_form' && !isMine && (
                // @hilads's message to the day's winner: the form, one tap (WinnerAnnounce).
                <Pressable style={styles.winnerFormBtn} accessibilityRole="button" testID="dm-winner-form"
                           onPress={() => { track('winner_dm_button_tapped', {}); router.push('/daily/winner?from=dm' as never); }}>
                  <CtaFill />
                  <Text style={styles.winnerFormText}>{i18n.t('winner.write', { ns: 'daily' })}</Text>
                </Pressable>
              )}
            </View>
          </Pressable>
        )}

        {/* Reaction pills + burst overlay */}
        {msg.reactions && msg.reactions.length > 0 && onReact && (
          <ReactionPills
            reactions={msg.reactions}
            onReact={e => {
              if (msg.id) reactionEmitter.emit(msg.id, EMOJI_TO_TYPE[e] ?? 'heart');
              onReact(msg, e);
            }}
            isMine={isMine}
            onOpenList={msg.id && !msg.id.startsWith('local-') ? () => openReactions({ kind: 'dm', messageId: msg.id!, place: 'dm', from: 'pill' }) : undefined}
          />
        )}
        {msg.id && <ReactionBurstOverlay messageId={msg.id} isMine={isMine} />}

        {/* Status / timestamp row - only on last message of group */}
        {isLast && (
          <View style={[styles.metaRow, isMine && styles.metaRowMine]}>
            {isSending && (
              <Text style={styles.metaText}>{t('sending')}</Text>
            )}
            {isFailed && (
              <Text style={styles.metaTextFailed}>{t('failedRetry')}</Text>
            )}
            {!isSending && !isFailed && (
              <Text style={styles.metaText}>{formatSmartTime(msg.created_at)}</Text>
            )}
          </View>
        )}
      </View>
    </Animated.View>
    </>
  );
}

// ── Thread - rendered once conversationId is known ────────────────────────────

function DMThread({ conversationId, displayName }: { conversationId: string; displayName: string }) {
  const { colors } = useTheme();
  const dmComposerEditStyles = useThemedStyles(makeDmComposerEditStyles);
  const dmComposerReplyStyles = useThemedStyles(makeDmComposerReplyStyles);
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('dm');
  const { account } = useApp();
  const { messages, loading, loadingOlder, hasMore, sending, error, clearError, sendText, sendImage, loadOlder, setMessageReactions, editMessage, deleteMessage } = useDMThread(conversationId);
  const [text,          setText]          = useState('');
  const [uploading,     setUploading]     = useState(false);
  const [focused,       setFocused]       = useState(false);
  const [showEmoji,     setShowEmoji]     = useState(false);
  const [previewUri,    setPreviewUri]    = useState<string | null>(null);
  const [showShareSheet,  setShowShareSheet]  = useState(false);
  const [locationCoords,  setLocationCoords]  = useState<{ lat: number; lng: number } | null>(null);
  const [replyingTo,    setReplyingTo]    = useState<ReplyRef | null>(null);
  const replyingToRef = useRef<ReplyRef | null>(null);
  replyingToRef.current = replyingTo;
  const [highlightedMsgId, setHighlightedMsgId] = useState<string | null>(null);
  const [actionSheetMsg,   setActionSheetMsg]   = useState<DmMessage | null>(null);
  const [editingMsg,       setEditingMsg]       = useState<{ id: string; content: string } | null>(null);
  const flatListRef = useRef<FlatList<DmMessage>>(null);
  const lastSel   = useRef({ start: 0, end: 0 });

  const scrollToMessage = useCallback((id: string) => {
    const idx = messages.findIndex(m => m.id === id);
    if (idx < 0) return;
    setHighlightedMsgId(id);
    setTimeout(() => setHighlightedMsgId(null), 1500);
    // scrollToIndex can throw synchronously (out-of-range invariant) - NOT
    // caught by onScrollToIndexFailed, so it crashes a release build. Wrap it.
    try {
      flatListRef.current?.scrollToIndex({ index: idx, animated: true, viewPosition: 0.5 });
    } catch { /* not measured / transient - highlight already applied */ }
  }, [messages]);
  const vibScale  = useRef(new Animated.Value(1)).current;

  function vibePressIn() {
    Animated.timing(vibScale, { toValue: 1.1, duration: 150, useNativeDriver: true }).start();
  }
  function vibePressOut() {
    Animated.timing(vibScale, { toValue: 1, duration: 200, useNativeDriver: true }).start();
  }

  const color   = avatarColor(displayName);
  const initial = displayName.slice(0, 1).toUpperCase();
  const busy    = sending || uploading;

  // Seed composer when entering edit mode; clear on exit.
  useEffect(() => {
    if (editingMsg) setText(editingMsg.content);
    else setText('');
  // eslint-disable-next-line react-hooks/exhaustive-deps -- seed once per edited message (keyed on its id), never overwrite what's being typed
  }, [editingMsg?.id]);

  function handleSend() {
    const trimmed = text.trim();
    if (!trimmed || busy) return;
    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light);
    // Edit mode short-circuits normal send: save the edit and exit edit mode.
    if (editingMsg) {
      const idToEdit = editingMsg.id;
      const original = editingMsg.content;
      setEditingMsg(null);
      setText('');
      if (trimmed === original) return;  // no-op when unchanged
      editMessage(idToEdit, trimmed).catch(e => {
        console.warn('[dm] edit failed:', e);
        Alert.alert(i18n.t('editFailed', { ns: 'chat' }));
      });
      return;
    }
    const reply = replyingToRef.current;
    setReplyingTo(null);
    sendText(trimmed, reply);
    setText('');
  }

  async function sendImageUri(uri: string) {
    setUploading(true);
    try {
      await sendImage(uri);
    } finally {
      setUploading(false);
    }
  }

  async function openLibrary() {
    // Android: the system photo picker needs no permission (Play policy, 2026-12-19: no READ_MEDIA_IMAGES); asking
    // would show a prompt for nothing on older builds and be denied on builds without it. iOS: as before.
    if (Platform.OS === 'ios') {
      const { status } = await ImagePicker.requestMediaLibraryPermissionsAsync();
      if (status !== 'granted') {
        Alert.alert(t('composer.photoPermTitle', { ns: 'common' }), t('composer.photoPermBody', { ns: 'common' }));
        return;
      }
    }
    const asset = await pickFromLibrary({ place: 'dm', options: { mediaTypes: ['images'], quality: 0.8 } });
    if (asset?.uri) await sendImageUri(asset.uri);
  }

  async function openCamera() {
    console.log('[camera/dm] openCamera called');
    try {
      if (Platform.OS === 'ios') {
        console.log('[camera/dm] iOS: requesting permission...');
        const { status } = await ImagePicker.requestCameraPermissionsAsync();
        console.log('[camera/dm] iOS permission status:', status);
        if (status !== 'granted') {
          Alert.alert(t('composer.photoPermTitle', { ns: 'common' }), t('composer.cameraPermSettings', { ns: 'common' }));
          return;
        }
      }

      console.log('[camera/dm] launching camera (platform:', Platform.OS, ')...');
      const CAMERA_TIMEOUT_MS = 60_000;
      const result = await Promise.race([
        ImagePicker.launchCameraAsync({ mediaTypes: ['images'], quality: 0.8 }),
        new Promise<never>((_, reject) =>
          setTimeout(
            () => reject(new Error(
              'launchCameraAsync timed out after ' + CAMERA_TIMEOUT_MS + 'ms - ' +
              'activity result was never received (possible FileProvider misconfiguration)',
            )),
            CAMERA_TIMEOUT_MS,
          ),
        ),
      ]);

      console.log('[camera/dm] launchCameraAsync resolved');
      console.log('[camera/dm] full result:', JSON.stringify(result));
      console.log('[camera/dm] result.canceled:', result.canceled);
      console.log('[camera/dm] result.assets:', JSON.stringify(result.assets));

      const uri = result.assets?.[0]?.uri;
      console.log('[camera/dm] asset uri:', uri ?? 'none');

      if (!result.canceled && uri) {
        console.log('[camera/dm] entering upload flow with uri:', uri);
        await sendImageUri(uri);
      } else {
        console.log('[camera/dm] canceled or no uri - no upload');
      }
    } catch (err) {
      console.error('[camera/dm] launch failed:', String(err));
      Alert.alert(t('composer.cameraUnavailTitle', { ns: 'common' }), String(err));
    }
  }

  function handlePickImage() {
    if (busy) return;
    Alert.alert(t('composer.sendPhotoTitle', { ns: 'common' }), undefined, [
      { text: t('composer.takePhoto', { ns: 'common' }),     onPress: () => requestIdleCallback(() => openCamera()) },
      { text: t('composer.chooseLibrary', { ns: 'common' }), onPress: () => { openLibrary(); } },   // the picker waits for this dialog to close
      { text: t('cancel', { ns: 'common' }), style: 'cancel' },
    ]);
  }

  async function handleMySpot() {
    setShowShareSheet(false);
    // Request GPS at share time (reuses granted silently; util emits the
    // share_spot permission funnel). Degrade gracefully on denial.
    const geo = await requestFeatureLocation('share_spot');
    if (!geo.ok) {
      if (geo.permanentlyDenied) {
        Alert.alert(t('composer.locPermTitle', { ns: 'common' }), t('composer.locPermSettings', { ns: 'common' }), [
          { text: t('cancel', { ns: 'common' }), style: 'cancel' },
          { text: t('openSettings', { ns: 'common' }), onPress: () => Linking.openSettings() },
        ]);
      } else if (geo.reason === 'denied') {
        Alert.alert(t('composer.locNeededTitle', { ns: 'common' }), t('composer.locNeededBody', { ns: 'common' }));
      }
      return;
    }
    // LocationPicker refines to accurate GPS internally via injectJavaScript.
    setLocationCoords(geo.coords ?? { lat: 0, lng: 0 });
  }

  function handleLocationConfirm({ place, address, lat, lng }: { place: string; address: string; lat: number; lng: number }) {
    setLocationCoords(null);
    const nickname = account?.display_name ?? displayName ?? 'Someone';
    const label = place || 'somewhere';
    const coordLine = `${lat.toFixed(6)},${lng.toFixed(6)}`;
    const text = address
      ? `📍 ${nickname} is at ${label}\n${coordLine}\n${address}`
      : `📍 ${nickname} is at ${label}\n${coordLine}`;
    sendText(text);
  }

  function insertEmoji(emoji: string) {
    const { start, end } = lastSel.current;
    const next = text.slice(0, start) + emoji + text.slice(end);
    setText(next);
    const pos = start + emoji.length;
    lastSel.current = { start: pos, end: pos };
  }

  function handleEmojiToggle() {
    if (!showEmoji) Keyboard.dismiss();
    setShowEmoji(p => !p);
  }

  // Inverted FlatList: index 0 = newest (bottom), index n-1 = oldest (top).
  // "isFirst" = oldest in sender run → avatar shown here.
  // "isLast"  = newest in sender run → timestamp shown here.
  const renderItem = useCallback(({ item, index }: { item: DmMessage; index: number }) => {
    const isMine  = item.sender_id === account?.id;
    const prevMsg = messages[index + 1]; // older message
    const nextMsg = messages[index - 1]; // newer message
    const isFirst = !prevMsg || prevMsg.sender_id !== item.sender_id;
    const isLast  = !nextMsg || nextMsg.sender_id !== item.sender_id;
    // Show date separator when this item starts a new calendar day vs the older message
    const dateLabel = !isSameDay(item.created_at, prevMsg?.created_at)
      ? formatDateLabel(item.created_at)
      : undefined;
    return (
      <DmRow
        msg={item}
        isMine={isMine}
        isFirst={isFirst}
        isLast={isLast}
        color={color}
        initial={initial}
        dateLabel={dateLabel}
        onImagePress={setPreviewUri}
        isHighlighted={highlightedMsgId === item.id}
        onReplyQuotePress={scrollToMessage}
        onLongPress={(msg) => {
          if (!msg.id || msg.id.startsWith('local-')) return;
          setActionSheetMsg(msg);
        }}
        onReact={async (msg, emoji) => {
          if (!msg.id) return;
          try {
            const reactions = await toggleDmReaction(conversationId, msg.id, emoji);
            setMessageReactions(msg.id, reactions);
          } catch (e) {
            console.warn('[dm] reaction failed:', e);
          }
        }}
      />
    );
  }, [messages, account?.id, color, initial, highlightedMsgId, setMessageReactions, conversationId, scrollToMessage]);

  return (
    <KeyboardAvoidingView
      style={styles.flex}
      // The keyboard rule: the input bar sits on the keyboard, the messages shrink
      // above it (react-native-keyboard-controller: Android edge-to-edge too).
      behavior="padding"
    >
      {error && (
        <TouchableOpacity style={styles.errorBanner} onPress={clearError} activeOpacity={0.8} accessibilityRole="alert">
          <Ionicons name="alert-circle-outline" size={18} color={colors.red} />
          <Text style={styles.errorBannerText}>{t('dismissHint', { ns: 'chat', error })}</Text>
        </TouchableOpacity>
      )}

      {loading ? (
        <View style={styles.center}>
          <ActivityIndicator color={colors.primary} size="large" />
        </View>
      ) : (
        <FlatList
          ref={flatListRef}
          data={messages}
          keyExtractor={(m) => m.id}
          renderItem={renderItem}
          inverted
          contentContainerStyle={styles.listContent}
          keyboardShouldPersistTaps="handled"
          showsVerticalScrollIndicator={false}
          onScrollToIndexFailed={() => {}}
          onEndReached={hasMore ? loadOlder : undefined}
          onEndReachedThreshold={0.2}
          ListFooterComponent={
            loadingOlder ? (
              <View style={styles.loadingOlderWrap}>
                <ActivityIndicator size="small" color={colors.muted} />
              </View>
            ) : (!hasMore && !loading && messages.length > 0) ? (
              <View style={styles.loadingOlderWrap}>
                <Text style={styles.beginningText}>{t('beginning', { ns: 'chat' })}</Text>
              </View>
            ) : undefined
          }
          ListEmptyComponent={
            <View style={styles.emptyWrap}>
              <EmptyState icon="chatbubbles-outline" title={t('emptyTitle')} body={t('emptySub', { name: displayName })} />
            </View>
          }
        />
      )}

      <ImagePreviewModal uri={previewUri} onClose={() => setPreviewUri(null)} />

      {/* ── Emoji panel ── */}
      {showEmoji && <EmojiPanel onSelect={insertEmoji} />}

      {/* ── Location picker ── */}
      {locationCoords && (
        <LocationPicker
          visible={!!locationCoords}
          initialLat={locationCoords.lat}
          initialLng={locationCoords.lng}
          onConfirm={handleLocationConfirm}
          onClose={() => setLocationCoords(null)}
        />
      )}

      {/* ── Share sheet ── */}
      <ShareSheet
        visible={showShareSheet}
        onSnap={() => { setShowShareSheet(false); setTimeout(handlePickImage, 0); }}
        onSpot={handleMySpot}
        onClose={() => setShowShareSheet(false)}
        spotLoading={false}
      />

      {/* ── Reply preview strip ── */}
      {replyingTo && !editingMsg && (
        <View style={dmComposerReplyStyles.strip}>
          <View style={dmComposerReplyStyles.body}>
            <Text style={dmComposerReplyStyles.name}>{replyingTo.nickname}</Text>
            <Text style={dmComposerReplyStyles.preview} numberOfLines={1}>
              {replyingTo.type === 'image' ? t('photoLabel', { ns: 'common' }) : replyingTo.content}
            </Text>
          </View>
          <TouchableOpacity style={dmComposerReplyStyles.close} onPress={() => setReplyingTo(null)} accessibilityRole="button" accessibilityLabel={t('close', { ns: 'common' })}>
            <Ionicons name="close" size={20} color={colors.muted} />
          </TouchableOpacity>
        </View>
      )}

      {/* ── Edit banner - visible while editing one of your own DM messages ── */}
      {editingMsg && (
        <View style={dmComposerEditStyles.strip}>
          <View style={dmComposerEditStyles.body}>
            <Text style={dmComposerEditStyles.name}>{i18n.t('editingBanner', { ns: 'chat' })}</Text>
            <Text style={dmComposerEditStyles.preview} numberOfLines={1}>{editingMsg.content}</Text>
          </View>
          <TouchableOpacity style={dmComposerReplyStyles.close} onPress={() => setEditingMsg(null)} accessibilityRole="button" accessibilityLabel={t('close', { ns: 'common' })}>
            <Ionicons name="close" size={20} color={colors.primaryOnTint} />
          </TouchableOpacity>
        </View>
      )}

      {/* ── Composer ── */}
      <View style={[styles.composer, focused && styles.composerFocused]}>
        <Animated.View style={[styles.vibeBtnGlow, { transform: [{ scale: vibScale }] }, busy && styles.imageBtnDisabled]}>
          <Pressable
            onPress={() => { if (!busy) setShowShareSheet(true); }}
            onPressIn={vibePressIn}
            onPressOut={vibePressOut}
            disabled={busy}
            accessibilityRole="button"
            accessibilityLabel={t('composer.attach', { ns: 'common' })}
          >
            <View style={styles.vibeBtn}>
              {uploading
                ? <ActivityIndicator size="small" color={colors.white} />
                : <Ionicons name="add" size={24} color={colors.white} />
              }
            </View>
          </Pressable>
        </Animated.View>
        <TouchableOpacity
          style={[styles.emojiBtn, showEmoji && styles.emojiBtnActive]}
          onPress={handleEmojiToggle}
          activeOpacity={0.7}
          accessibilityRole="button"
          accessibilityLabel={t('composer.emoji', { ns: 'common' })}
          accessibilityState={{ selected: showEmoji }}
        >
          <Ionicons name="happy-outline" size={24} color={showEmoji ? colors.primaryOnTint : colors.muted} />
        </TouchableOpacity>
        <TextInput
          style={styles.input}
          value={text}
          testID="dm-input"
          onChangeText={setText}
          onSelectionChange={({ nativeEvent: { selection } }) => { lastSel.current = selection; }}
          onFocus={() => { setFocused(true); setShowEmoji(false); }}
          onBlur={() => setFocused(false)}
          placeholder={t('messagePlaceholder', { name: displayName })}
          placeholderTextColor={colors.mutedDim}
          multiline
          maxLength={1000}
          returnKeyType="send"
          blurOnSubmit={Platform.OS !== 'ios'}
          onSubmitEditing={Platform.OS !== 'ios' ? handleSend : undefined}
          editable={!busy}
        />
        <TouchableOpacity
          style={[styles.sendBtn, (!text.trim() || busy) && styles.sendBtnOff]}
          onPress={handleSend}
          disabled={!text.trim() || busy}
          activeOpacity={0.8}
          accessibilityRole="button"
          accessibilityLabel={t('composer.send', { ns: 'common' })}
        >
          {sending
            ? <ActivityIndicator size="small" color={colors.white} />
            : <Ionicons name="send" size={19} color={colors.white} />
          }
        </TouchableOpacity>
      </View>

      <MessageActionSheet
        onSeeReactions={actionSheetMsg?.id && !actionSheetMsg.id.startsWith('local-') ? (() => { const id = actionSheetMsg.id; return () => openReactions({ kind: 'dm', messageId: id, place: 'dm', from: 'menu' }); })() : undefined}
        visible={actionSheetMsg !== null}
        reactions={actionSheetMsg?.reactions ?? []}
        onReact={async (emoji) => {
          if (!actionSheetMsg?.id) return;
          reactionEmitter.emit(actionSheetMsg.id, EMOJI_TO_TYPE[emoji] ?? 'heart');
          try {
            const reactions = await toggleDmReaction(conversationId, actionSheetMsg.id, emoji);
            setMessageReactions(actionSheetMsg.id, reactions);
          } catch (e) {
            console.warn('[dm] reaction failed:', e);
          }
        }}
        onReply={actionSheetMsg ? () => {
          setReplyingTo({ id: actionSheetMsg.id, nickname: actionSheetMsg.sender_name, content: actionSheetMsg.content ?? '', type: actionSheetMsg.type ?? 'text' });
        } : undefined}
        onCopy={actionSheetMsg?.content ? () => {
          Clipboard.setStringAsync(actionSheetMsg.content!).catch(() => {});
          Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light).catch(() => {});
        } : undefined}
        translateText={actionSheetMsg?.content}
        onEdit={(() => {
          if (!actionSheetMsg) return undefined;
          const mine = !!account?.id && actionSheetMsg.sender_id === account.id;
          const editable = (actionSheetMsg.type ?? 'text') === 'text' && !actionSheetMsg.deleted_at && !!actionSheetMsg.content && !actionSheetMsg.content.startsWith('📍');
          return mine && editable ? () => {
            setReplyingTo(null);
            setEditingMsg({ id: actionSheetMsg.id, content: actionSheetMsg.content });
          } : undefined;
        })()}
        onDelete={(() => {
          if (!actionSheetMsg) return undefined;
          const mine = !!account?.id && actionSheetMsg.sender_id === account.id;
          return mine && !actionSheetMsg.deleted_at ? () => {
            const msgId = actionSheetMsg.id;
            Alert.alert(
              i18n.t('deleteConfirmTitle', { ns: 'chat' }),
              i18n.t('deleteConfirmBody', { ns: 'chat' }),
              [
                { text: i18n.t('deleteConfirmCancel', { ns: 'chat' }), style: 'cancel' },
                { text: i18n.t('deleteConfirmCta', { ns: 'chat' }), style: 'destructive',
                  onPress: async () => {
                    try { await deleteMessage(msgId); }
                    catch (e) { console.warn('[dm] delete failed:', e); Alert.alert(i18n.t('deleteFailed', { ns: 'chat' })); }
                  } },
              ],
            );
          } : undefined;
        })()}
        onClose={() => setActionSheetMsg(null)}
      />
    </KeyboardAvoidingView>
  );
}

// ── Screen ────────────────────────────────────────────────────────────────────
// Two open modes:
//   Notification flow: conv param is set → open existing conversation directly by conversationId.
//   User-profile flow: no conv param → id is a userId, call findOrCreateDM to get/create thread.

export default function DMThreadScreen() {
  const { colors } = useTheme();
  const styles = useThemedStyles(makeStyles);
  const router = useRouter();
  const { t } = useTranslation('dm');
  const { id, name, conv, source } = useLocalSearchParams<{ id: string; name?: string; conv?: string; source?: string }>();
  const { account, identity, addBlocked, removeBlocked } = useApp();

  const [conversationId, setConversationId] = useState<string | null>(null);
  // Hi: mute this private chat (no push, never on the header icon).
  const dmMute = useChatMute(conversationId ? `dm:${conversationId}` : null);
  const [resolveError,   setResolveError]   = useState<string | null>(null);

  // Other party's userId. In the profile-flow `id` IS the userId; in the
  // notification-flow `id` is the conversationId so we look it up via the
  // DM list once the screen mounts. Required for the Block button + the
  // View profile action.
  const [otherUserId,    setOtherUserId]    = useState<string | null>(null);

  const [showActionSheet, setShowActionSheet] = useState(false);
  const [blockBusy,       setBlockBusy]       = useState(false);

  const displayName = name ?? t('fallbackName');

  useEffect(() => {
    console.log('[dm-screen] route params = id:', id, '| name:', name, '| conv:', conv);

    if (conv) {
      // Notification flow: conversationId already known - open directly, no API call needed.
      console.log('[dm-screen] opened from notification');
      console.log('[dm-screen] using existing conversationId, skipping findOrCreateDM');
      console.log('[dm-screen] loading conversation', conv);
      setConversationId(conv);
      track('dm_opened', { conversationId: conv, source: 'notification' });

      // Look up the other party's userId so the Block / View profile actions
      // work from notification-opened threads. The DM list is small (cap 50)
      // so this is cheap.
      let cancelledLookup = false;
      fetchConversations()
        .then(rows => {
          if (cancelledLookup) return;
          const match = rows.find(r => r.id === conv);
          if (match?.other_user_id) setOtherUserId(match.other_user_id);
        })
        .catch(() => { /* non-fatal - Block stays disabled */ });
      return () => { cancelledLookup = true; };
    }

    // DMs require a registered account - guests don't have a user_id on either side.
    if (!canAccessProfile(account)) {
      router.replace('/auth-gate?reason=send_dm');
      return;
    }

    if (!id) return;
    let cancelled = false;
    // User-profile flow: id is a userId - find or create the DM thread.
    setOtherUserId(id);  // route param IS the userId in this flow
    console.log('[DM] opening DM → targetUserId:', id, '| name:', displayName);
    findOrCreateDM(id, source === 'hi_answer' ? source : undefined)
      .then(({ conversation }) => {
        if (!cancelled) {
          console.log('[DM] conversationId resolved:', conversation.id);
          setConversationId(conversation.id);
          track('dm_opened', { conversationId: conversation.id, source: 'profile', from: source === 'hi_answer' ? 'hi_answer' : null });
        }
      })
      .catch((err) => {
        console.error('[DM] findOrCreateDM failed:', err);
        if (!cancelled) setResolveError(t('resolveError'));
      });
    return () => { cancelled = true; };
  // eslint-disable-next-line react-hooks/exhaustive-deps -- resolve the thread once per route/account; name/displayName/t only feed logs and the error copy
  }, [id, conv, account]);

  function handleBlockPress() {
    if (!otherUserId || blockBusy) return;
    Alert.alert(
      t('blockTitle', { name: displayName }),
      t('blockBody', { name: displayName }),
      [
        { text: t('cancel', { ns: 'common' }), style: 'cancel' },
        {
          text: t('blockConfirm'), style: 'destructive',
          onPress: async () => {
            setBlockBusy(true);
            try {
              addBlocked({ userId: otherUserId });
              await submitBlock({
                targetUserId:   otherUserId,
                targetNickname: displayName,
                guestId:        account ? undefined : identity?.guestId,
              });
              // Thread is now closed for both sides - return to inbox.
              router.replace('/chats' as never);
            } catch {
              removeBlocked({ userId: otherUserId });
              Alert.alert(t('blockFailTitle'), t('blockFailBody'));
            } finally {
              setBlockBusy(false);
            }
          },
        },
      ],
    );
  }

  function handleViewProfile() {
    if (!otherUserId) return;
    router.push({ pathname: '/user/[id]', params: { id: otherUserId, name: displayName } });
  }

  return (
    <SafeAreaView style={styles.container} edges={['top', 'bottom']}>

      {/* ── Header ── */}
      <View style={styles.header}>
        <IconButton icon="chevron-back" label={t('back', { ns: 'common' })} onPress={() => goBack()} testID="dm-back" />

        {/* Tap the avatar + name to open the other user's profile. */}
        <TouchableOpacity
          style={styles.headerTap}
          activeOpacity={0.7}
          onPress={handleViewProfile}
          disabled={!otherUserId}
          accessibilityRole="button"
          accessibilityLabel={t('viewProfile')}
        >
          <Avatar name={displayName} size={40} fallback="color" />

          <View style={styles.headerInfo}>
            <Text style={styles.headerName} numberOfLines={1}>{displayName}</Text>
            <Text style={styles.headerSub}>{t('directMessage')}</Text>
          </View>
        </TouchableOpacity>

        {/* … menu - Apple G1.2 requires Block + Report visible from chat thread */}
        <IconButton icon="ellipsis-horizontal" label={t('moreOptions')} onPress={() => setShowActionSheet(true)} />
      </View>

      {/* Action sheet - View profile / Report / Block. otherUserId may briefly
          be null in the notification flow while the conversations lookup is in
          flight; in that case all per-user actions are disabled. */}
      <ProfileActionSheet
        visible={showActionSheet}
        title={displayName}
        actions={[
          {
            key:      'view_profile',
            label:    t('viewProfile'),
            icon:     'person-outline',
            disabled: !otherUserId,
            onPress:  handleViewProfile,
          },
          {
            key:      'report',
            label:    t('reportUser'),
            icon:     'flag-outline',
            disabled: !otherUserId,
            onPress:  () => {
              if (!otherUserId) return;
              router.push({ pathname: '/user/[id]', params: { id: otherUserId, name: displayName } });
            },
          },
          {
            key:      'mute',
            label:    dmMute.muted ? t('hiHub.unmute', { ns: 'common' }) : t('hiHub.mute', { ns: 'common' }),
            icon:     dmMute.muted ? 'notifications-outline' : 'notifications-off-outline',
            disabled: !conversationId,
            onPress:  () => { setShowActionSheet(false); dmMute.toggle(); },
          },
          {
            key:         'block',
            label:       blockBusy ? t('blocking') : t('blockUser'),
            icon:        'ban-outline',
            destructive: true,
            disabled:    !otherUserId || blockBusy,
            onPress:     handleBlockPress,
          },
        ]}
        onClose={() => setShowActionSheet(false)}
      />

      {/* ── Body ── */}
      {resolveError ? (
        <View style={styles.center}>
          <EmptyState icon="cloud-offline-outline" body={resolveError}
                      action={<Button variant="secondary" label={t('goBack')} onPress={() => goBack()} />} />
        </View>
      ) : !conversationId ? (
        <View style={styles.center}>
          <ActivityIndicator color={colors.primary} size="large" />
        </View>
      ) : (
        <DMThread conversationId={conversationId} displayName={displayName} />
      )}
    </SafeAreaView>
  );
}

// ── DM Reply quote styles ─────────────────────────────────────────────────────

// DM bubbles: paddingHorizontal 18, paddingVertical 12 (see styles.bubble)
const makeDmReplyStyles = (c: ThemeColors) => StyleSheet.create({
  // Quote of the replied message: a left rule inside the bubble.
  quote:      { marginBottom: Space.sm, paddingLeft: Space.sm, paddingVertical: Space.xxs, borderLeftWidth: 3 },
  quoteOther: { borderLeftColor: c.primary },
  quoteMine:  { borderLeftColor: c.onCaramelMuted },
  name:       { fontSize: FontSizes.xs, fontWeight: '700', color: c.primaryText, lineHeight: 16 },
  nameMine:   { color: c.white },
  text:       { fontSize: FontSizes.xs, fontWeight: '400', color: c.muted, lineHeight: 16 },
  textMine:   { color: c.onCaramelMuted },
});

const makeDmComposerReplyStyles = (c: ThemeColors) => StyleSheet.create({
  strip:   { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingLeft: Spacing.md, paddingRight: Space.sm, paddingVertical: Space.xs,
             backgroundColor: c.bg2, borderTopWidth: 1, borderTopColor: c.line, borderLeftWidth: 3, borderLeftColor: c.primary },
  body:    { flex: 1, minWidth: 0 },
  name:    { fontSize: FontSizes.xs, fontWeight: '700', color: c.primaryText, marginBottom: Space.xxs },
  preview: { fontSize: FontSizes.xs, fontWeight: '400', color: c.muted },
  close:   { width: 44, height: 44, alignItems: 'center', justifyContent: 'center' },
});

const makeDmComposerEditStyles = (c: ThemeColors) => StyleSheet.create({
  strip:   { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingLeft: Spacing.md, paddingRight: Space.sm, paddingVertical: Space.xs,
             backgroundColor: c.primaryTint, borderTopWidth: 1, borderTopColor: c.line },
  body:    { flex: 1, minWidth: 0 },
  name:    { fontSize: FontSizes.xs, fontWeight: '700', color: c.primaryOnTint, marginBottom: Space.xxs },
  preview: { fontSize: FontSizes.xs, fontWeight: '400', color: c.primaryOnTint },
});

// ── Styles ────────────────────────────────────────────────────────────────────

const AVATAR_SIZE = 28;

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  container: { flex: 1, backgroundColor: c.bg },
  flex:      { flex: 1 },

  header:     { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingHorizontal: Spacing.md, paddingVertical: Space.sm,
                borderBottomWidth: 1, borderBottomColor: c.line },
  headerTap:  { flex: 1, flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 44 },
  headerInfo: { flex: 1, minWidth: 0 },
  headerName: { fontSize: FontSizes.md, fontWeight: '800', color: c.text },
  headerSub:  { fontSize: FontSizes.xs, fontWeight: '400', color: c.muted },

  center:          { flex: 1, alignItems: 'center', justifyContent: 'center', padding: Spacing.lg },
  errorBanner:     { flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 44, marginHorizontal: Spacing.md, marginTop: Space.sm,
                     paddingHorizontal: Space.md, borderRadius: Radius.button, borderWidth: Border, borderColor: c.red, backgroundColor: c.bg2 },
  errorBannerText: { flex: 1, fontSize: FontSizes.xs, fontWeight: '600', color: c.red },
  listContent:      { paddingHorizontal: Spacing.md, paddingVertical: Space.lg },
  loadingOlderWrap: { paddingVertical: Space.lg, alignItems: 'center' },
  beginningText:    { fontSize: FontSizes.xs, fontWeight: '600', color: c.muted },
  emptyWrap:        { flex: 1, justifyContent: 'center', padding: Spacing.lg },

  // ── Rows and bubbles (same look as the city chat) ──
  rowWrapper:      { flexDirection: 'row', alignItems: 'flex-end', gap: Space.sm },
  rowWrapperMine:  { justifyContent: 'flex-end' },
  rowWrapperOther: { justifyContent: 'flex-start' },
  rowFirst:        { marginTop: Space.md },
  rowGrouped:      { marginTop: Space.xs },
  avatarSlot:      { width: AVATAR_SIZE },
  bubbleCol:       { maxWidth: '78%' },
  bubbleColMine:   { alignItems: 'flex-end' },
  bubble:          { borderRadius: 18, paddingHorizontal: Space.lg, paddingVertical: Space.sm },
  bubbleOther:     { backgroundColor: c.bg3 },
  bubbleMine:      { backgroundColor: c.caramel },
  bubbleOtherFirst:{ borderTopLeftRadius: 6 },
  bubbleMineFirst: { borderTopRightRadius: 6 },
  bubbleSending:   { opacity: 0.65 },
  bubbleFailed:    { borderWidth: Border, borderColor: c.red },
  bubbleText:      { fontSize: FontSizes.sm, fontWeight: '400', color: c.text, lineHeight: 20 },
  bubbleTextMine:  { color: c.white },
  winnerFormBtn:   { ...ctaSurface(c), marginTop: Space.sm, minHeight: 44, borderRadius: 999, alignItems: 'center', justifyContent: 'center', paddingHorizontal: Space.lg, overflow: 'hidden' },
  winnerFormText:  { fontSize: FontSizes.sm, fontWeight: '800', color: c.onCtaFill },
  tombstone:       { fontStyle: 'italic', color: c.muted },
  edited:          { fontSize: FontSizes.xs, fontWeight: '400', color: c.muted },
  editedMine:      { color: c.onCaramelMuted },
  imageBubble:     { borderRadius: 18, overflow: 'hidden' },
  bubbleImage:     { width: 240, height: 200 },
  metaRow:         { marginTop: Space.xs, paddingHorizontal: Space.xxs },
  metaRowMine:     { alignItems: 'flex-end' },
  metaText:        { fontSize: FontSizes.xs, fontWeight: '400', color: c.mutedDim },
  metaTextFailed:  { fontSize: FontSizes.xs, fontWeight: '600', color: c.red },

  // ── Composer (same look as the city chat composer) ──
  composer:         { flexDirection: 'row', alignItems: 'center', gap: Space.sm, paddingHorizontal: Spacing.md, paddingVertical: Space.md,
                      borderTopWidth: 1, borderTopColor: c.line, backgroundColor: c.bg },
  composerFocused:  {},
  vibeBtnGlow:      { flexShrink: 0 },
  vibeBtn:          { width: 44, height: 44, borderRadius: Radius.full, backgroundColor: c.primary, alignItems: 'center', justifyContent: 'center' },
  imageBtnDisabled: { opacity: 0.35 },
  emojiBtn:         { width: 44, height: 44, flexShrink: 0, alignItems: 'center', justifyContent: 'center', borderRadius: Radius.full, marginHorizontal: -4 },
  emojiBtnActive:   { backgroundColor: c.primaryTint },
  input:            { flex: 1, minWidth: 0, minHeight: 44, maxHeight: 130, backgroundColor: c.bg2, borderRadius: 22, borderWidth: Border,
                      borderColor: c.line, paddingHorizontal: Space.lg, paddingVertical: Space.md, color: c.text, fontSize: FontSizes.body, fontWeight: '400', lineHeight: 20 },
  sendBtn:          { width: 44, height: 44, borderRadius: Radius.full, backgroundColor: c.primary, alignItems: 'center', justifyContent: 'center' },
  sendBtnOff:       { opacity: 0.35 },
});
