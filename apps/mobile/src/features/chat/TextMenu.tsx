import { useCallback, useEffect, useRef, useState, type ReactNode } from 'react';
import { Pressable, type StyleProp, type ViewStyle } from 'react-native';
import * as Clipboard from 'expo-clipboard';
import * as Haptics from 'expo-haptics';
import { MessageActionSheet } from './MessageActionSheet';
import { track } from '@/services/analytics';

export type TextMenuPlace = 'viewer' | 'feed' | 'spot' | 'tile' | 'world';

/**
 * Long-press on a photo's text (its answer pill, its caption; 2026-12-21): a sheet with Translate and Copy, Translate
 * offered whatever language the text looks like. One sheet per screen part: open(text) shows it; onOpenChange lets a
 * viewer pause while it is open.
 */
export function useTextMenu(place: TextMenuPlace, onOpenChange?: (open: boolean) => void) {
  const [text, setText] = useState<string | null>(null);
  // Told on a change only (opening, closing), never on mount: a new photo's Bottom must not unpause the viewer.
  const wasOpen = useRef(false);
  useEffect(() => {
    const isOpen = text !== null;
    if (isOpen !== wasOpen.current) { wasOpen.current = isOpen; onOpenChange?.(isOpen); }
  }, [text]); // eslint-disable-line react-hooks/exhaustive-deps
  const open = useCallback((value: string | null | undefined, what: 'answer' | 'caption' | 'tile' = 'caption') => {
    const v = value?.trim();
    if (!v) return;
    Haptics.impactAsync(Haptics.ImpactFeedbackStyle.Light).catch(() => {});
    track('text_menu_opened', { place, what });
    setText(v);
  }, [place]);
  const sheet = (
    <MessageActionSheet visible={text !== null} onClose={() => setText(null)} alwaysTranslate translateText={text ?? undefined}
                        onCopy={() => { if (text) Clipboard.setStringAsync(text).catch(() => {}); }} />
  );
  return { open, sheet };
}

/**
 * The text's own touch area: a long press opens the menu. It takes the touch, so the viewer underneath never sees it
 * (no pause, next photo or close); a short tap does nothing, as before.
 */
export function HoldText({ onHold, children, style, testID }: {
  onHold: () => void; children: ReactNode; style?: StyleProp<ViewStyle>; testID?: string;
}) {
  return (
    <Pressable onLongPress={onHold} delayLongPress={300} style={style} testID={testID} unstable_pressDelay={0}>
      {children}
    </Pressable>
  );
}
