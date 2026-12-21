import type { ReactNode } from 'react';
import { View, type Insets, type StyleProp, type ViewStyle } from 'react-native';
import { useTranslation } from 'react-i18next';
import { Tappable } from '@/ui';
import { openLikes, type LikesSurface } from './DailyVotersSheet';

/**
 * A photo's like count that opens who liked it (2026-12-21, every photo, mine or not). Its own tap target, never the
 * heart's: a tap on the number never changes my like. At least 44 pt: `style` gives the box (minWidth/minHeight 44
 * where the layout has room) and `hitSlop` the rest where it hasn't. With 0 likes it is plain text, not a button.
 */
export function LikeCount({ proofId, count, surface, own = false, style, hitSlop, children, testID }: {
  proofId: string;
  count: number;
  surface: LikesSurface;
  /** My own photo (tracking). */
  own?: boolean;
  style?: StyleProp<ViewStyle>;
  hitSlop?: Insets | number;
  /** The number as drawn (and an icon beside it where the place shows one). */
  children: ReactNode;
  testID?: string;
}) {
  const { t } = useTranslation('daily');
  if (count <= 0) return <View style={style} testID={testID}>{children}</View>;
  return (
    <Tappable style={style} hitSlop={hitSlop} onPress={() => openLikes(proofId, surface, own)} accessibilityRole="button"
              accessibilityLabel={`${t('a11y.likes', { count })}, ${t('vote.likersA11y')}`} testID={testID ?? 'like-count'}>
      {children}
    </Tappable>
  );
}
