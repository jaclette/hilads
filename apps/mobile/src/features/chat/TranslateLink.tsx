import { Text, TouchableOpacity, StyleSheet, type StyleProp, type ViewStyle } from 'react-native';
import { useTranslation } from 'react-i18next';
import { FontSizes, type ThemeColors } from '@/constants';
import { useThemedStyles } from '@/context/ThemeContext';
import { canTranslate, openTranslate } from '@/lib/translate';
import { track } from '@/services/analytics';

/**
 * The "Translate" link under what a player wrote (a comment, a photo caption, a Hi answer, a bio). Renders nothing
 * when the text looks like the app's language, is mine, or is too short (src/lib/translate.ts). ink: white, for
 * captions over a photo.
 */
export function TranslateLink({ text, mine, place, ink = false, style, messageId, hiAnswer = false }: {
  text: string | null | undefined; mine?: boolean; place: 'comment' | 'caption' | 'answer' | 'bio' | 'photo_answer';
  ink?: boolean; style?: StyleProp<ViewStyle>;
  /** What it applies to (2026-12-23): the message or comment id, and whether it is an answer to the Hi question. */
  messageId?: string | null; hiAnswer?: boolean;
}) {
  const styles = useThemedStyles(makeStyles);
  const { t } = useTranslation('chat');
  if (!text || !canTranslate(text, { mine })) return null;
  return (
    <TouchableOpacity onPress={() => { track('translate_open', { place, message_id: messageId ?? null, hi_answer: hiAnswer }); openTranslate(text); }} hitSlop={8}
                      accessibilityRole="button" style={[styles.wrap, style]} testID={`translate-${place}`}>
      <Text style={[styles.link, ink && styles.ink]}>{t('actionTranslate')}</Text>
    </TouchableOpacity>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  wrap: { alignSelf: 'flex-start' },
  link: { fontSize: FontSizes.xs, fontWeight: '600', color: c.muted },
  ink:  { color: c.white, opacity: 0.85 },
});
