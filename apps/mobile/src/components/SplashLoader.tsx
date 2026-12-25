import { useEffect, useState } from 'react';
import { ActivityIndicator, Image, StyleSheet, Text, View } from 'react-native';
import { useTranslation } from 'react-i18next';
import { FontSizes, Space, SplashGround } from '@/constants';
import { Button } from '@/ui';

/**
 * 2.3.1 (owner, 2026-12-25): the native splash is hidden at our first frame and this copy takes its place, the same
 * picture on the same ground, with a loader that moves. A slow boot (SLOW_MS) shows the retry, as the boot screen does
 * on an error. Builds before 2.3.1 never show it (app/_layout.tsx: checksFromJs()).
 */
const SLOW_MS = 6000;

export function SplashLoader({ onRetry }: { onRetry?: () => void }) {
  const { t } = useTranslation('common');
  const [slow, setSlow] = useState(false);
  useEffect(() => { const id = setTimeout(() => setSlow(true), SLOW_MS); return () => clearTimeout(id); }, []);
  return (
    <View style={styles.ground}>
      <Image source={require('../../assets/splash.png')} style={StyleSheet.absoluteFill} resizeMode="contain" />
      <View style={styles.bottom}>
        <ActivityIndicator color={SplashGround.loader} size="small" />
        {slow && (
          <>
            <Text style={styles.hint}>{t('connectionHint')}</Text>
            {onRetry && <Button label={t('retry')} onPress={onRetry} style={styles.retry} />}
          </>
        )}
      </View>
    </View>
  );
}

/** The update screen for a first launch or a critical update: the download's real progress, 10 s at most. */
export function LatestVersionScreen({ progress }: { progress: number | null }) {
  const { t } = useTranslation('common');
  return (
    <View style={styles.ground}>
      <Image source={require('../../assets/splash.png')} style={StyleSheet.absoluteFill} resizeMode="contain" />
      <View style={styles.bottom}>
        <Text style={styles.title}>{t('gettingLatestVersion')}</Text>
        <View style={styles.track} accessibilityRole="progressbar"
          accessibilityValue={progress === null ? undefined : { min: 0, max: 100, now: Math.round(progress * 100) }}>
          {progress === null
            ? <ActivityIndicator color={SplashGround.loader} size="small" />
            : <View style={[styles.fill, { width: `${Math.max(4, Math.round(progress * 100))}%` }]} />}
        </View>
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  ground: { flex: 1, backgroundColor: SplashGround.bg },
  bottom: { position: 'absolute', left: Space.xl, right: Space.xl, bottom: '16%', alignItems: 'center' },
  title:  { color: SplashGround.text, fontSize: FontSizes.md, fontWeight: '600', marginBottom: Space.md, textAlign: 'center' },
  track:  { width: '70%', height: 6, borderRadius: 3, backgroundColor: SplashGround.track, overflow: 'hidden', justifyContent: 'center' },
  fill:   { height: 6, borderRadius: 3, backgroundColor: SplashGround.loader },
  hint:   { color: SplashGround.muted, fontSize: FontSizes.sm, marginTop: Space.md, textAlign: 'center' },
  retry:  { marginTop: Space.md, minWidth: 160 },
});
