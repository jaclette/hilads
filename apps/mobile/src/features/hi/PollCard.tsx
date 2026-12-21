import { useEffect, useRef, useState } from 'react';
import { ActivityIndicator, Pressable, StyleSheet, Text, View } from 'react-native';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import * as Haptics from 'expo-haptics';
import { Space, Radius, FontSizes, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { CtaFill, ctaSurface } from '@/ui/CtaFill';
import { FlagSticker } from '@/ui/joy';
import { answerPollFollowup, votePoll, type Poll, type PollOption } from '@/api/polls';
import { track } from '@/services/analytics';

type IconName = keyof typeof Ionicons.glyphMap;
const icon = (o: PollOption, fallback: IconName): IconName =>
  (o.icon && o.icon in Ionicons.glyphMap ? o.icon : fallback) as IconName;

/**
 * The player poll pinned at the top of Hi World (2026-12-21, docs/mockups/player-poll.html; backend Polls.php).
 * 1. Before the vote: the options, no numbers. 2. Right after the vote: the results, then the second question in the
 * same card (optional). 3. After that (or on a later visit): the results, "N votes from M countries", Tell us more.
 * Tapping another option changes the vote. compact: one slim line (the keyboard is up, or the feed is in history).
 */
export function PollCard({ poll, compact = false, onChange, onTellMore, onExpand }: {
  poll: Poll; compact?: boolean; onChange: (p: Poll) => void; onTellMore: () => void; onExpand: () => void;
}) {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t } = useTranslation('chat');
  const [busy, setBusy] = useState<string | null>(null);
  const [failed, setFailed] = useState(false);
  // The second question shows right after my vote, in this visit; later the card goes to its final state.
  const [askFollowup, setAskFollowup] = useState(false);
  const shown = useRef<number | null>(null);
  useEffect(() => {
    if (compact || shown.current === poll.id) return;
    shown.current = poll.id;
    track('poll_shown', { poll_id: poll.id, voted: !!poll.myVote });
  }, [poll.id, compact]); // eslint-disable-line react-hooks/exhaustive-deps

  const vote = async (key: string) => {
    if (busy || key === poll.myVote) return;
    const changed = !!poll.myVote;
    setBusy(key); setFailed(false);
    Haptics.selectionAsync().catch(() => {});
    try {
      const next = await votePoll(poll.id, key);
      track('poll_voted', { poll_id: poll.id, option: key, changed });
      if (!changed && next.followup && !next.followup.myAnswer) setAskFollowup(true);
      onChange(next);
    } catch {
      setFailed(true);
    } finally {
      setBusy(null);
    }
  };

  const answer = async (key: string) => {
    if (busy || !poll.followup) return;
    setBusy(key); setFailed(false);
    Haptics.selectionAsync().catch(() => {});
    try {
      await answerPollFollowup(poll.id, key);
      track('poll_followup_answered', { poll_id: poll.id, option: key });
      setAskFollowup(false);
      onChange({ ...poll, followup: { ...poll.followup, myAnswer: key } });
    } catch {
      setFailed(true);
    } finally {
      setBusy(null);
    }
  };

  const label = t('poll.pinned').toUpperCase();
  if (compact) {
    return (
      <Pressable style={styles.slim} onPress={onExpand} accessibilityRole="button" accessibilityLabel={`${t('poll.pinned')}: ${poll.question}`} testID="poll-slim">
        <Ionicons name="pin-outline" size={14} color={colors.primaryText} />
        <Text style={styles.slimText} numberOfLines={1}>{poll.question}</Text>
        <Ionicons name="chevron-down" size={16} color={colors.muted} />
      </Pressable>
    );
  }

  const res = poll.results;
  const final = !!res && !askFollowup;
  const FALLBACK: IconName[] = ['paper-plane-outline', 'camera-outline', 'people-outline', 'globe-outline', 'chatbubble-outline', 'star-outline'];
  return (
    <View style={styles.card} testID="poll-card">
      <View style={styles.kicker}>
        <Ionicons name="pin-outline" size={14} color={colors.primaryText} />
        <Text style={styles.kickerText} numberOfLines={1}>{label}</Text>
      </View>
      <Text style={styles.question} accessibilityRole="header">{poll.question}</Text>

      <View style={styles.options}>
        {poll.options.map((o, i) => {
          const mine = poll.myVote === o.key;
          const r = res?.options.find(x => x.key === o.key);
          return (
            <Pressable key={o.key} onPress={() => vote(o.key)} disabled={!!busy} accessibilityRole="radio"
                       accessibilityState={{ selected: mine, disabled: !!busy }}
                       accessibilityLabel={r ? `${o.label}, ${r.pct}%` : o.label}
                       style={[styles.option, mine && styles.optionMine]} testID={`poll-option-${o.key}`}>
              {r && <View style={[styles.bar, mine ? styles.barMine : null, { width: `${r.pct}%` }]} />}
              <View style={styles.optionRow}>
                <Ionicons name={icon(o, FALLBACK[i % FALLBACK.length])} size={18} color={!res || mine ? colors.primaryText : colors.muted} />
                <Text style={[styles.optionText, res && !mine && styles.optionTextResult]} numberOfLines={2}>{o.label}</Text>
                {busy === o.key ? <ActivityIndicator size="small" color={colors.primaryText} />
                  : mine ? <Ionicons name="checkmark" size={16} color={colors.primaryText} /> : null}
                {r && <Text style={styles.pct}>{r.pct}%</Text>}
              </View>
            </Pressable>
          );
        })}
      </View>

      {!res && <Text style={styles.note}>{t('poll.hint')}</Text>}

      {res && askFollowup && poll.followup && (
        <View style={styles.followup}>
          <Text style={styles.followupQ}>{poll.followup.question}</Text>
          <View style={styles.tiles}>
            {poll.followup.options.map((o, i) => (
              <Pressable key={o.key} onPress={() => answer(o.key)} disabled={!!busy} accessibilityRole="button" style={styles.tile} testID={`poll-followup-${o.key}`}>
                {busy === o.key ? <ActivityIndicator size="small" color={colors.primaryText} />
                  : <Ionicons name={icon(o, (['home-outline', 'briefcase-outline', 'location-outline'] as IconName[])[i % 3])} size={20} color={colors.primaryText} />}
                <Text style={styles.tileText} numberOfLines={3}>{o.label}</Text>
              </Pressable>
            ))}
          </View>
        </View>
      )}

      {final && res && (
        <>
          <View style={styles.votes}>
            {res.flags.length > 0 && (
              <View style={styles.flags}>
                {res.flags.map((f, i) => <FlagSticker key={f} country={f} size={18} style={i > 0 ? styles.flagStack : undefined} />)}
              </View>
            )}
            <Text style={styles.votesText}>
              {t('poll.votesFrom', { votes: t('poll.votes', { count: res.total }), countries: t('poll.countries', { count: res.countries }) })}
            </Text>
          </View>
          <Pressable onPress={() => { track('poll_tell_more', { poll_id: poll.id }); onTellMore(); }} accessibilityRole="button"
                     style={[styles.cta, ctaSurface(colors)]} testID="poll-tell-more">
            <CtaFill />
            <Ionicons name="return-down-back-outline" size={16} color={colors.onCtaFill} />
            <Text style={styles.ctaText}>{t('poll.tellMore')}</Text>
          </Pressable>
          <Text style={styles.note}>{t('poll.footer')}</Text>
        </>
      )}
      {failed && <Text style={styles.error} accessibilityLiveRegion="polite">{t('poll.failed')}</Text>}
    </View>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  card:       { marginHorizontal: Space.md, padding: 14, borderRadius: Radius.card, borderWidth: 2, borderColor: c.primary, backgroundColor: c.bg2 },
  kicker:     { flexDirection: 'row', alignItems: 'center', gap: 6 },
  kickerText: { flexShrink: 1, fontSize: FontSizes.tiny, fontWeight: '800', letterSpacing: 1.2, color: c.primaryText },
  question:   { marginTop: Space.xs, fontSize: 19, lineHeight: 24, fontWeight: '800', color: c.text },
  options:    { gap: Space.sm, marginTop: Space.md },
  option:     { minHeight: 48, borderRadius: 14, borderWidth: 1.5, borderColor: c.line, backgroundColor: c.bg2, overflow: 'hidden', justifyContent: 'center' },
  optionMine: { borderWidth: 2, borderColor: c.primary },
  bar:        { position: 'absolute', left: 0, top: 0, bottom: 0, backgroundColor: c.bg3 },
  barMine:    { backgroundColor: c.primaryTint },
  optionRow:  { flexDirection: 'row', alignItems: 'center', gap: 9, paddingHorizontal: Space.md, paddingVertical: Space.sm },
  optionText: { flex: 1, fontSize: 14, fontWeight: '700', color: c.text },
  optionTextResult: { fontWeight: '600' },
  pct:        { fontSize: 14, fontWeight: '800', color: c.text },
  note:       { marginTop: 10, fontSize: 11.5, lineHeight: 15, color: c.muted, textAlign: 'center' },
  followup:   { marginTop: Space.md, paddingTop: Space.md, borderTopWidth: 1, borderTopColor: c.line },
  followupQ:  { fontSize: 15, fontWeight: '800', color: c.text },
  tiles:      { flexDirection: 'row', gap: Space.sm, marginTop: Space.sm },
  tile:       { flex: 1, minWidth: 0, minHeight: 74, padding: 9, borderRadius: 14, borderWidth: 1.5, borderColor: c.line, backgroundColor: c.bg2, justifyContent: 'space-between', gap: 6 },
  tileText:   { fontSize: 12, lineHeight: 14, fontWeight: '800', color: c.text },
  votes:      { flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: Space.sm, marginTop: Space.md },
  flags:      { flexDirection: 'row', alignItems: 'center' },
  flagStack:  { marginLeft: -7 },
  votesText:  { fontSize: 13, fontWeight: '700', color: c.muted },
  cta:        { marginTop: 10, minHeight: 44, borderRadius: Radius.control, flexDirection: 'row', alignItems: 'center', justifyContent: 'center', gap: 6, overflow: 'hidden' },
  ctaText:    { fontSize: 14.5, fontWeight: '800', color: c.onCtaFill },
  error:      { marginTop: Space.sm, fontSize: 12, color: c.red, textAlign: 'center' },
  slim:       { marginHorizontal: Space.md, minHeight: 40, paddingHorizontal: Space.md, borderRadius: Radius.control, borderWidth: 1.5, borderColor: c.primary,
                backgroundColor: c.bg2, flexDirection: 'row', alignItems: 'center', gap: Space.sm },
  slimText:   { flex: 1, fontSize: 13, fontWeight: '700', color: c.text },
});
