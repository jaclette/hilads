import Svg, { Path, Text as SvgText } from 'react-native-svg';
import { useTheme } from '@/context/ThemeContext';

/**
 * The header's Hi icon, in the app's line style (docs/mockups/hilads_hi_hub_mockup.html):
 *   1. a speech bubble with "Hi" inside (carries the logo) - the one in use;
 *   2. two bubbles answering each other, one tangerine;
 *   3. a smiling speech bubble.
 * EXPO_PUBLIC_HI_ICON picks another one for comparison builds only.
 */
export type HiIconVariant = 1 | 2 | 3;
const ENV = Number(process.env.EXPO_PUBLIC_HI_ICON);
export const HI_ICON: HiIconVariant = ENV === 2 || ENV === 3 ? ENV : 1;

const BUBBLE = 'M4 5.5h16a1.5 1.5 0 0 1 1.5 1.5v9a1.5 1.5 0 0 1-1.5 1.5h-8l-4.5 3.5v-3.5H4A1.5 1.5 0 0 1 2.5 16V7A1.5 1.5 0 0 1 4 5.5z';

export function HiIcon({ size = 24, variant = HI_ICON }: { size?: number; variant?: HiIconVariant }) {
  const { colors } = useTheme();
  const ink = colors.text;
  const accent = colors.primaryText;
  if (variant === 2) {
    return (
      <Svg width={size} height={size} viewBox="0 0 24 24" accessible={false}>
        <Path d="M3 4.5h11a1.5 1.5 0 0 1 1.5 1.5v6A1.5 1.5 0 0 1 14 13.5H8l-3.5 3v-3H3A1.5 1.5 0 0 1 1.5 12V6A1.5 1.5 0 0 1 3 4.5z"
              fill="none" stroke={ink} strokeWidth={1.7} strokeLinejoin="round" />
        <Path d="M11 9.5h10a1.5 1.5 0 0 1 1.5 1.5v6a1.5 1.5 0 0 1-1.5 1.5h-1.5v3l-3.5-3H11A1.5 1.5 0 0 1 9.5 17v-6A1.5 1.5 0 0 1 11 9.5z"
              fill={colors.cta} stroke={colors.cta} strokeWidth={1.2} strokeLinejoin="round" />
      </Svg>
    );
  }
  return (
    <Svg width={size} height={size} viewBox="0 0 24 24" accessible={false}>
      <Path d={BUBBLE} fill="none" stroke={ink} strokeWidth={1.7} strokeLinejoin="round" />
      {variant === 3 ? (
        <Path d="M8 13c1.2 1.6 2.6 2.2 4 2.2s2.8-.6 4-2.2" fill="none" stroke={accent} strokeWidth={1.7} strokeLinecap="round" />
      ) : (
        <SvgText x={12} y={14.6} textAnchor="middle" fontSize={7.5} fontWeight="900" fill={accent}>Hi</SvgText>
      )}
    </Svg>
  );
}
