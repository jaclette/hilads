import { useEffect, useState } from 'react';
import { Alert } from 'react-native';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useRouter } from 'expo-router';
import { useTranslation } from 'react-i18next';
import { useApp } from '@/context/AppContext';
import { remindMeLater } from '@/api/daily';
import { hasPushPermission, requestAndRegisterPush } from '@/services/push';
import { track } from '@/services/analytics';
import { HowItWorksSheet } from './HowItWorksSheet';

const HOW_IT_WORKS_KEY = 'hilads_how_it_works_seen';

/**
 * How it works, once, before the first camera (moved from Today's button to the challenge screen's on 2026-12-25:
 * Today's button now opens the challenge screen, where the player reads the challenge first). Signed in only: a guest
 * goes to sign-up, whose screen says why. `intercept()` true = the sheet opened instead; `sheet(onCamera)` mounts it.
 */
export function useHowItWorks(props: Record<string, unknown>, placeTheme: boolean) {
  const router = useRouter();
  const { t } = useTranslation('daily');
  const { account, identity } = useApp();
  const [seen, setSeen] = useState<boolean | null>(null);
  const [open, setOpen] = useState(false);
  useEffect(() => {
    AsyncStorage.getItem(HOW_IT_WORKS_KEY).then(v => setSeen(v === '1')).catch(() => setSeen(true));
  }, []);
  const intercept = () => {
    if (seen !== false || !account) return false;
    setOpen(true);
    track('how_it_works_shown', props as never);
    return true;
  };
  const done = (choice: 'camera' | 'later' | 'dismissed') => {
    setOpen(false);
    setSeen(true);
    AsyncStorage.setItem(HOW_IT_WORKS_KEY, '1').catch(() => {});
    track('how_it_works_choice', { ...props, choice } as never);
  };
  const later = async () => {
    done('later');
    if (!account) return;
    if (!(await hasPushPermission())) await requestAndRegisterPush(identity?.guestId, { prompt: true }).catch(() => null);
    const r = await remindMeLater().catch(() => null);
    if (r?.queued) Alert.alert(t('howItWorks.laterDone'));
  };
  const sheet = (onCamera: () => void) => (
    <HowItWorksSheet visible={open} placeTheme={placeTheme}
                     onCamera={() => { done('camera'); onCamera(); }} onLater={later} onClose={() => done('dismissed')}
                     onRules={() => { setOpen(false); router.push('/photo-rules?source=how_it_works' as never); }} />
  );
  return { intercept, sheet, open };
}
