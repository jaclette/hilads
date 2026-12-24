import { useEffect, useRef, useState } from 'react';
import { holdScreen, settleScoreCelebration } from '@/lib/celebrationQueue';
import { ackScoreCelebration, fetchScoreCelebration } from '@/api/challenges';
import { refreshToday } from '@/hooks/useDaily';
import {
  ActivityIndicator, Alert, AppState, Linking, Platform,
  Text, TextInput, TouchableOpacity, View, StyleSheet,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import * as ImagePicker from 'expo-image-picker';
import { LinearGradient } from 'expo-linear-gradient';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useLocalSearchParams, useNavigation, useRouter } from 'expo-router';
import { usePreventRemove } from 'expo-router/react-navigation';
import { Ionicons } from '@expo/vector-icons';
import { useTranslation } from 'react-i18next';
import { Space, FontSizes, Radius, Spacing, type ThemeColors } from '@/constants';
import { useThemedStyles, useTheme } from '@/context/ThemeContext';
import { useApp } from '@/context/AppContext';
import { blockReview } from '@/features/review/review';
import { track } from '@/services/analytics';
import { askPush } from '@/features/pushAsk/pushAsk';
import { nextStepDone } from '@/features/nextStep/nextStep';
import * as Sentry from '@sentry/react-native';
import { ProposedBy } from '@/features/daily/DailyChannelCard';
import { uploadFile } from '@/api/uploads';
import { ConfirmEmailSheet, ConfirmLaterSheet, needsConfirm } from '@/features/contest/ConfirmEmailSheet';
import { createDailyProof, dailyErrorCode, fetchDailyProof, fetchDailyToday, fetchDailyTodayCountries, fetchUserDaily, updateDailyProof } from '@/api/daily';
import { APP_BUILD_VERSION } from '@/lib/appVersion';
import * as Haptics from 'expo-haptics';
import { ApiError } from '@/api/client';
import { requestFeatureLocation } from '@/lib/geoFeature';
import { resolveLocation } from '@/api/channels';
import { markGpsCity } from '@/lib/gpsCityCorrection';
import { DualCamera, dualPreferred, type DualShot } from '@/features/daily/DualCamera';
import { StickerStep } from '@/features/event/StickerStep';
import { EventStampThunk, isEventStampId } from '@/features/event/EventStamp';
import { AndroidCameraCapture, type CameraEvent } from '@/features/chat/AndroidCameraCapture';
import { clearDraft, keepFile, loadDraft, saveDraft } from '@/features/proof/draft';
import { fetchAppConfig, lastKnownDualPhoto } from '@/api/appConfig';
import { PlaceStep, type PlaceChoice, type Position } from '@/features/proof/PlaceStep';
import { distance } from '@/features/today/format';
import { defaultCurrency } from '@/features/daily/currency';
import { dailyTrackProps } from '@/features/daily/track';
import { isPlaceTheme } from '@/features/daily/themes';
import { PublishProgress, type PublishPhase } from '@/features/daily/PublishProgress';
import { WhereStep } from '@/features/proof/WhereStep';
import { PRECISION_ICON, getPhotoPrecision, type PhotoPrecision } from '@/features/daily/photoLocation';
import * as Location from 'expo-location';
import { PostSuccess } from '@/features/proof/PostSuccess';
import { shortCityName } from '@/i18n/cityName';
import { Button, Card, CityFlag, DualPhoto, IconButton, TextField } from '@/ui';
import { AnswerInput } from '@/features/compare/AnswerInput';
import { HomeCityPicker } from '@/features/compare/HomeCityPicker';
import { answerValue, draftFrom, emptyDraft, hhmm, type AnswerDraft } from '@/features/compare/format';
import type { DailyProof, DailyProofInput, DailyToday, HomeCityRef } from '@/types';
import { goBack as leave } from '@/lib/nav';
import { KeyboardForm, useNextField } from '@/ui/keyboard';
import { SeasonalScope } from '@/features/event/SeasonalArt';
import { setSeasonalEvent, useEventFeature, useSeasonalLive } from '@/features/event/seasonal';
import type { TextInputInstance } from 'react-native';

/** A position older than this is refreshed before posting (the distance check). */
const POSITION_MAX_AGE_MS = 2 * 60 * 1000;

const CAPTION_MAX = 140;
const HOME_LINE_MAX = 80;

/**
 * "45,000" / "45 000" / "2,50" / "2.50" → number. A comma followed by exactly
 * 1-2 final digits is a decimal comma; any other comma or space groups thousands.
 */
function parseAmount(raw: string): number | null {
  const s = raw.trim().replace(/\s/g, '');
  if (s === '') return null;
  const normalized = /^\d+,\d{1,2}$/.test(s) ? s.replace(',', '.') : s.replace(/,/g, '');
  return Number(normalized);
}
const FIRST_PROOF_KEY = 'hilads_daily_first_proof_done';
const PROPOSE_NUDGE_KEY = 'hilads_daily_propose_nudge_at';
const PROPOSE_NUDGE_EVERY_MS = 7 * 24 * 3600 * 1000;

type Photo = { uri: string; mime: string | null; remoteUrl: string | null };

/** How much of the photo (and selfie) is uploaded, 0..1: an uploaded one counts in full. */
function uploadShare(items: (Photo | null)[], progress: Record<string, number>): number {
  const list = items.filter((p): p is Photo => !!p);
  if (list.length === 0) return 1;
  return list.reduce((sum, p) => sum + (p.remoteUrl ? 1 : progress[p.uri] ?? 0), 0) / list.length;
}
type Step = 'where' | 'place' | 'photo' | 'answer' | 'details' | 'home';
/** The steps in their order, for the furthest step reached (daily_proof_left, daily_proof_backgrounded). */
const STEP_ORDER: Step[] = ['photo', 'where', 'place', 'answer', 'details', 'home'];
/** Back home's fields; answerSet = the answer was given (a time wheel always holds a value). */
type HomeDraft = { answer: AnswerDraft; answerSet: boolean; amount: string; currency: string; line: string };
type TooFar = { distanceM: number; radiusM: number };

/**
 * Daily Challenge proof (SPEC 9.4, V3-08), in steps: the photo first (camera
 * only, opened right away from "I'm in"), then for place themes the place
 * suggested from my GPS position (an existing Hilads spot within 100 m, or a
 * new place at my position), then the answer to the comparison question
 * (SPEC 10.2, required when the challenge has one), the caption and price,
 * and "And back home?" (10.4, optional: the same question for my home city).
 * A special day's proofs skip the place. The backend checks I'm within 150 m of the spot; "too far"
 * lets me retry from where I am or pick another place. /daily/proof creates,
 * /daily/proof?edit=<id> edits. Every proof goes to review.
 */
// A seasonal event's live look (Halloween...) re-colors the screen.
export default function DailyProofScreen() {
  return <SeasonalScope><DailyProofScreenContent /></SeasonalScope>;
}

function DailyProofScreenContent() {
  const styles = useThemedStyles(makeStyles);
  const { colors } = useTheme();
  const { t, i18n } = useTranslation('daily');
  const router = useRouter();
  const { edit, from } = useLocalSearchParams<{ edit?: string; from?: string }>();
  // Straight from the after-sign-up celebration (2026-12-24, owner): the camera opens at once (as for every new photo),
  // its own events say how far the player got, and closing the camera without a photo goes back to Today.
  const fromCelebration = from === 'celebration';
  const { account, city, identity, setAccount, setDetectedCity } = useApp();
  const seasonal = useSeasonalLive();

  const [today, setToday]       = useState<DailyToday | null>(null);
  const [original, setOriginal] = useState<DailyProof | null>(null);
  const [loading, setLoading]   = useState(true);
  const [step, setStep]         = useState<Step>('photo');
  // Where a photo stops (2026-12-18: two players took a photo and left without a post, nothing said where): each step
  // shown, a failed post, and leaving without posting with the last step. Recording only.
  const proofPosted = useRef(false);
  const flow = useRef({ step: 'photo' as Step, hasPhoto: false, uploaded: false, sending: false, edit: false });
  // The furthest step reached (going back keeps it): daily_proof_left said only the step on screen, so three
  // people who went back to the photo step read as "left at the photo step" (2026-12-21).
  const furthest = useRef<Step>('photo');
  // The account's first photo (no approved photo yet): a shorter path after the shot (owner, 2026-12-21): no
  // Back home, "where it shows" preselected on City only (still changeable). null = not known yet (or the
  // stats call failed / took over 3 s): today's flow. A first photo still in review doesn't count (approved only).
  const [firstPhoto, setFirstPhoto] = useState<boolean | null>(null);
  const firstRef = useRef<boolean | null>(null);
  firstRef.current = firstPhoto;
  const startedAt = useRef<number | null>(null);
  /** The camera step's events (owner, 2026-12-21): platform, app version, first photo, seconds since the start. */
  const measure = (name: Parameters<typeof track>[0], extra: Record<string, string | number | boolean | null> = {}) => {
    if (flow.current.edit) return;
    if (fromCelebration && name === 'daily_proof_camera_opened') track('celebration_camera_opened', { platform: Platform.OS });
    if (fromCelebration && name === 'daily_proof_photo_taken') track('celebration_photo_taken', { platform: Platform.OS });
    track(name, {
      platform: Platform.OS, app_version: APP_BUILD_VERSION, first_photo: firstRef.current,
      secs: startedAt.current === null ? null : Math.round((Date.now() - startedAt.current) / 1000),
      ...(fromCelebration ? { source: 'celebration' } : {}),
      ...extra,
    });
  };
  const [place, setPlace]       = useState<PlaceChoice | null>(null);
  const [position, setPosition] = useState<Position | null>(null);
  const [photo, setPhoto]       = useState<Photo | null>(null);
  const [sent, setSent]         = useState<{ proof: DailyProof; body: string; next: string; nudge: boolean; cityFirst: boolean } | null>(null);
  const [citiesToday, setCitiesToday] = useState<number | null>(null);
  // The success screen's chips: the points this photo earned, my streak.
  const [won, setWon] = useState<{ points: number } | null>(null);
  const [streak, setStreak] = useState<number | null>(null);
  const [caption, setCaption]   = useState('');
  const [amount, setAmount]     = useState('');
  const [currency, setCurrency] = useState(defaultCurrency(city?.country));
  const [cameraOpen, setCameraOpen] = useState(false);
  const [androidCamera, setAndroidCamera] = useState(false);
  const [dualEnabled, setDualEnabled] = useState(false);
  // iOS hybrid and Add your face: the photo the selfie goes with (the camera opens on the selfie).
  const [selfieFor, setSelfieFor] = useState<string | null>(null);
  // Event mode: the sticker step after a new photo (Halloween's pack, or the event's remote one).
  const stickerEvent = useEventFeature('stickers');
  const hasPack = !!stickerEvent && (stickerEvent.key === 'halloween' || (stickerEvent.event.stickers?.length ?? 0) > 0);
  const [stickersOpen, setStickersOpen] = useState(false);
  const stampEvent = useEventFeature('stamp');
  const [stampThunk, setStampThunk] = useState(false);
  const afterCapture = () => { if (hasPack) setStickersOpen(true); };
  // Dual photo: the selfie taken right after the photo (null: the photo alone).
  const [selfie, setSelfie]     = useState<Photo | null>(null);
  const [sending, setSending]   = useState(false);
  // Uploads by local uri: the photo and selfie start uploading as soon as they are final (camera and
  // stickers closed), while the person picks the place and answers, so Post only waits for the proof.
  const uploads = useRef(new Map<string, Promise<string>>());
  // Finished uploads by local uri (the draft keeps them, so a restored photo isn't sent twice).
  const uploaded = useRef<Record<string, string>>({});
  // Each upload's progress (0..1) by local uri, and the publishing screen's phase (null: not publishing).
  const [upProgress, setUpProgress] = useState<Record<string, number>>({});
  const [publishing, setPublishing] = useState<PublishPhase | null>(null);
  const uploadOf = (p: Photo): Promise<string> => {
    if (p.remoteUrl) return Promise.resolve(p.remoteUrl);
    let job = uploads.current.get(p.uri);
    if (!job) {
      const progress = (f: number) => setUpProgress(prev => (f < 1 && Math.abs((prev[p.uri] ?? 0) - f) < 0.05 ? prev : { ...prev, [p.uri]: f }));   // 5% steps
      job = uploadFile(p.uri, p.mime, progress).then(r => { uploaded.current[p.uri] = r.url; progress(1); return r.url; });
      job.catch(() => uploads.current.delete(p.uri));   // a failed upload is tried again on Post
      uploads.current.set(p.uri, job);
    }
    return job;
  };
  useEffect(() => {
    if (cameraOpen || stickersOpen) return;
    if (photo && !photo.remoteUrl) uploadOf(photo).catch(() => {});
    if (selfie && !selfie.remoteUrl) uploadOf(selfie).catch(() => {});
  }, [photo?.uri, selfie?.uri, cameraOpen, stickersOpen]); // eslint-disable-line react-hooks/exhaustive-deps
  const [tooFar, setTooFar]     = useState<TooFar | null>(null);
  // Photo location privacy: where this photo shows (Settings' default; each post can change it).
  // precisionChanged: an edit sends it only when changed. locationOff: no location permission.
  const [precision, setPrecision] = useState<PhotoPrecision>('area');
  const [precisionChanged, setPrecisionChanged] = useState(false);
  const precisionChangedRef = useRef(false);
  precisionChangedRef.current = precisionChanged;
  const [locationOff, setLocationOff] = useState(false);
  useEffect(() => {
    getPhotoPrecision().then(p => setPrecision(prev => (precisionChanged || restored.current ? prev : p)));
    Location.getForegroundPermissionsAsync().then(r => setLocationOff(r.status === 'denied')).catch(() => {});
  }, []); // eslint-disable-line react-hooks/exhaustive-deps
  // First photo? (my approved photos, from my Passport stats; 3 s at most, else today's flow.)
  useEffect(() => {
    if (edit || !account?.id) return;
    let alive = true;
    Promise.race([fetchUserDaily(account.id).catch(() => null), new Promise<null>(r => setTimeout(() => r(null), 3000))])
      .then(st => {
        if (!alive || !st) return;
        const first = (st.photos ?? st.completed ?? 0) === 0;
        setFirstPhoto(first);
        // A first photo shows for the city only until the player picks otherwise (the least precise choice, every
        // challenge allows it); the details screen's "Change" opens the choice.
        if (first) setPrecision(prev => (precisionChangedRef.current || restored.current ? prev : 'city'));
      });
    return () => { alive = false; };
  }, [edit, account?.id]);
  const [answer, setAnswer]     = useState<AnswerDraft>(emptyDraft());
  const [home, setHome]         = useState<HomeCityRef | null>(account?.home_city_ref ?? null);
  const [homeDraft, setHomeDraft] = useState<HomeDraft>({ answer: emptyDraft(), answerSet: false, amount: '', currency: '', line: '' });
  const [homePicker, setHomePicker] = useState(false);
  const started = useRef(false);
  const restored = useRef(false);   // opened on a saved draft
  const discarded = useRef(false);  // "Discard": the draft goes, and is never saved again
  const autoCamera = useRef(false);   // open the camera once the challenge is loaded (new proof)

  // Proofs need an account (AUDIT Q4).
  useEffect(() => {
    if (!account) router.replace('/auth-gate?reason=daily_proof&returnTo=%2Fdaily%2Fproof' as never);
  }, [account, router]);

  const themeKey = today?.challenge?.theme?.key ?? null;
  const needsPlace = isPlaceTheme(themeKey);
  const compare = today?.challenge?.compare ?? null;
  // Back home (SPEC 10.4): my home city differs from the proof's city, or I'm
  // exploring without one yet. An edit that already has one shows it too.
  const proofCityId = original?.city?.id ?? today?.here?.id ?? null;   // a new proof is posted for where I am
  const showHome = !!original?.backHome
    || (firstPhoto !== true && (home ? home.id === null || home.id !== proofCityId : account?.mode === 'exploring'));
  // A first photo goes from the shot straight to the question (when the challenge has one) or the caption.
  const skipWhere = firstPhoto === true && !original;

  // Back (the navigation rule): every way out (Android back, the arrow, the iOS
  // swipe) goes one step back - home → details → answer → place → photo - and,
  // on the first step, asks before throwing away a new photo. Leaving after a
  // post (leaving.current) is never held; on the sent screen, every way out
  // leaves it (after the first-proof push ask).
  const navigation = useNavigation();
  const leaving = useRef(false);
  // Leaving after a post: the prevent-remove guard off (state), then the navigation (effect below).
  const [left, setLeft] = useState(false);
  const leaveTo = useRef<{ to: string; how: 'dismiss' | 'replace' } | null>(null);
  const stepBack = (): boolean => {
    if (step === 'home') setStep('details');
    else if (step === 'details' && compare) setStep('answer');
    else if ((step === 'details' || step === 'answer') && !original && needsPlace && !skipWhere) setStep(precision === 'exact' ? 'place' : 'where');
    else if ((step === 'answer' || (step === 'details' && !compare)) && skipWhere && photo) setStep('photo');
    else if (step === 'place') setStep('where');
    else if (step === 'where' && photo && skipWhere) setStep(afterPlace);   // a first photo's "Change": back to where it was
    else if (step === 'where' && photo && !original) setStep('photo');
    else if (step === 'where' && original) setStep(compare ? 'answer' : 'details');
    else return false;
    return true;
  };
  const canStepBack = step === 'home' || (step === 'details' && !!compare)
    || ((step === 'details' || step === 'answer') && !original && needsPlace && !skipWhere)
    || ((step === 'answer' || (step === 'details' && !compare)) && skipWhere && !!photo) || step === 'place'
    || (step === 'where' && (!!photo || !!original));
  const unsaved = !sent && !original && !!photo;
  // Next / Done on the raw fields (TextField has it built in).
  const captionRef = useRef<TextInputInstance>(null);
  const amountRef = useRef<TextInputInstance>(null);
  const currencyRef = useRef<TextInputInstance>(null);
  const homeAmountRef = useRef<TextInputInstance>(null);
  const homeCurrencyRef = useRef<TextInputInstance>(null);
  const captionNext = useNextField(captionRef);
  const amountNext = useNextField(amountRef);
  const currencyNext = useNextField(currencyRef);
  const homeAmountNext = useNextField(homeAmountRef);
  const homeCurrencyNext = useNextField(homeCurrencyRef);
  // After a post, every way out (X, Android back, iOS swipe) leaves the whole flow for Today
  // (leaveAfterPost): the guard turns off first (`left`), so it never fights the navigation.
  usePreventRemove(!left && (!!sent || canStepBack || unsaved), ({ data }) => {
    if (sent) { leaveAfterPost('/(tabs)/today', 'dismiss'); return; }
    if (leaving.current || stepBack()) {
      if (leaving.current) navigation.dispatch(data.action);
      return;
    }
    Alert.alert(t('proof.discardTitle'), t('proof.discardBody'), [
      { text: t('proof.keepEditing'), style: 'cancel' },
      { text: t('proof.discard'), style: 'destructive', onPress: () => {
        discarded.current = true;
        if (account?.id) void clearDraft(account.id);
        navigation.dispatch(data.action);
      } },
    ]);
  });

  useEffect(() => {
    let alive = true;
    (async () => {
      let stage = 'load';   // which call failed, in the alert's technical line
      const tag = <T,>(name: string, job: Promise<T>) => job.catch((e: unknown) => { stage = name; throw e; });
      try {
        let [d, p, config] = await Promise.all([
          tag('load:today', fetchDailyToday(city?.channelId)),
          edit ? tag('load:proof', fetchDailyProof(edit)) : Promise.resolve(null),
          // The dual photo switch, known before the camera opens (a failure or 3 s without an answer: off).
          Promise.race([fetchAppConfig().catch(() => null), new Promise<null>(r => setTimeout(() => r(null), 3000))]),
        ]);
        if (!alive) return;
        // No answer in 3 s: the switch as last read (UpdateGate reads it at launch), not "off".
        const dualOn = config ? config.dualPhoto === true : (await lastKnownDualPhoto()) === true;
        if (!alive) return;
        setDualEnabled(dualOn);
        setToday(d);
        setSeasonalEvent(d.event);
        // Already posted today: "new proof" edits that one instead.
        if (!p && d.myProof && d.myProof.status !== 'removed') p = d.myProof;
        if (p) {
          setOriginal(p);
          // Its location as posted (before the choice: a spot, else the city).
          setPrecision(p.locationPrecision ?? (p.spot ? 'exact' : 'city'));
          setPhoto({ uri: p.photoUrl, mime: null, remoteUrl: p.photoUrl });
          setSelfie(p.selfieUrl ? { uri: p.selfieUrl, mime: null, remoteUrl: p.selfieUrl } : null);
          setCaption(p.caption ?? '');
          if (p.price) { setAmount(String(p.price.amount)); setCurrency(p.price.currency); }
          setAnswer(draftFrom(p.answer));
          if (p.backHome) {
            setHome(p.backHome.city);
            setHomeDraft({
              answer: draftFrom(p.backHome.answer), answerSet: !!p.backHome.answer, line: p.backHome.line ?? '',
              amount: p.backHome.price ? String(p.backHome.price.amount) : '',
              currency: p.backHome.price?.currency ?? defaultCurrency(p.backHome.city.country),
            });
          }
          setStep(d.challenge?.compare ? 'answer' : 'details');
        } else {
          // A photo in progress for this challenge, kept on the phone (the app was closed): back where it was,
          // nothing to take again. Else camera first (SPEC 9.3: the button opens it right away).
          const draft = account?.id && d.challenge?.id && d.challenge.isActive ? await loadDraft(account.id, d.challenge.id) : null;
          if (!alive) return;
          if (draft) {
            restored.current = true;
            setPhoto(draft.photo);
            setSelfie(draft.selfie);
            setCaption(draft.caption);
            setAmount(draft.amount);
            if (draft.currency) setCurrency(draft.currency);
            setAnswer(draft.answer);
            setPrecision(draft.precision);
            setPrecisionChanged(draft.precisionChanged);
            setPlace(draft.place);
            if (draft.home) setHome(draft.home);
            setHomeDraft(draft.homeDraft);
            furthest.current = draft.furthest;
            setStep(draft.step);
            track('daily_proof_draft_restored', { step: draft.step, furthest_step: draft.furthest,
                                                  age_s: Math.round((Date.now() - draft.savedAt) / 1000), platform: Platform.OS });
          } else {
            setStep('photo');
            autoCamera.current = true;
          }
        }
      } catch (err) {
        // The screen can't open (no challenge, no camera): a short technical line and Sentry,
        // so a screenshot from a player says which call failed and why.
        Sentry.captureException(err, { tags: { where: 'daily_proof_load', stage } });
        const why = err instanceof ApiError ? `HTTP ${err.status}`
                  : err instanceof Error ? `${err.name}: ${err.message || '(no message)'}`
                  : String(err);
        if (alive) Alert.alert(t('errors.generic'), `v4 · ${stage} · ${why}`.slice(0, 200));
      } finally {
        if (alive) setLoading(false);
      }
    })();
    return () => { alive = false; };
  }, [edit, city?.channelId, t]); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    if (edit || !today?.challenge || started.current) return;
    started.current = true;
    startedAt.current = Date.now();
    track('daily_proof_started', dailyTrackProps(today, account?.mode));
  }, [edit, today, account?.mode]);

  // ── Photo: camera only (SPEC 9.4) ────────────────────────────────────────
  // Dual photo on (remote switch, Admin › App versions): our camera on both
  // platforms, the photo then the selfie (the system camera can't chain one).
  // Off: the previous capture, unchanged.
  /**
   * The system camera's permission (iPhone; the dual camera's photo on iPhone too): asked when never asked, with
   * the answer measured. Refused: an alert with "Open Settings" (owner, 2026-12-21: the alert had no way out).
   */
  const cameraAllowed = async (): Promise<boolean> => {
    const before = await ImagePicker.getCameraPermissionsAsync().catch(() => null);
    if (before?.granted) return true;
    const willAsk = !before || before.canAskAgain !== false;
    if (willAsk) measure('daily_proof_camera_permission_asked', { camera: 'system' });
    const cam = willAsk ? await ImagePicker.requestCameraPermissionsAsync().catch(() => null) : before;
    const result = cam?.granted ? 'allowed' : !willAsk ? 'refused_permanently' : cam?.canAskAgain === false && Platform.OS === 'android' ? 'refused_permanently' : 'refused';
    measure('daily_proof_camera_permission', { camera: 'system', result, asked: willAsk });
    if (cam?.granted) return true;
    blockReview('refusal');
    Alert.alert(t('proof.permCameraTitle'), t('proof.permCameraBody'), [
      { text: t('cancel'), style: 'cancel' },
      { text: t('openSettings', { ns: 'common' }), onPress: () => { measure('daily_proof_settings_opened', { camera: 'system' }); Linking.openSettings().catch(() => {}); } },
    ]);
    return false;
  };
  /** The Android camera's own events, as the photo flow's. */
  const onCameraEvent = (name: CameraEvent, extra?: Record<string, string | number | boolean | null>) => {
    const ev = ({ opened: 'daily_proof_camera_opened', permission_asked: 'daily_proof_camera_permission_asked', permission: 'daily_proof_camera_permission',
                  settings_opened: 'daily_proof_settings_opened', photo_taken: 'daily_proof_photo_taken', retake: 'daily_proof_retake',
                  closed: 'daily_proof_camera_closed' } as const)[name];
    measure(ev, { camera: 'in_app', ...extra });
  };
  /** From the celebration, a camera closed before any photo: Today, its challenge button first (no empty photo step). */
  const closedWithoutPhoto = () => {
    if (!fromCelebration || flow.current.hasPhoto) return;
    leaving.current = true;
    router.dismissTo('/(tabs)/today' as never);
  };
  /** A new shot over a photo already there (Retake). */
  const retakePhoto = () => { measure('daily_proof_retake'); takePhoto(); };
  const takePhoto = async () => {
    if (dualEnabled) {
      // Android: our camera for both. iOS (hybrid): the system camera for the photo (lenses,
      // macro, tap-to-focus, HDR), then ours opens on the selfie at once. A cancel posts nothing.
      if (Platform.OS === 'android') { measure('daily_proof_camera_opened', { camera: 'dual' }); setSelfieFor(null); setCameraOpen(true); return; }
      if (!(await cameraAllowed())) return;
      measure('daily_proof_camera_opened', { camera: 'system' });
      const pick = await ImagePicker.launchCameraAsync({ mediaTypes: ['images'], quality: 0.85, cameraType: ImagePicker.CameraType.back });
      if (pick.canceled || !pick.assets?.[0]) { measure('daily_proof_camera_closed', { screen: 'camera', camera: 'system' }); closedWithoutPhoto(); return; }
      measure('daily_proof_photo_taken', { camera: 'system' });
      const uri = pick.assets[0].uri;
      if (!(await dualPreferred())) {   // Dual turned off by the person: the photo alone
        setSelfie(null);
        gotPhoto({ uri, mime: pick.assets[0].mimeType ?? null, remoteUrl: null });
        afterCapture();
        return;
      }
      setSelfieFor(uri);
      setCameraOpen(true);
      return;
    }
    // Android: in-app camera (launchCameraAsync hangs on Android 14 + singleTask).
    if (Platform.OS === 'android') { setAndroidCamera(true); return; }
    if (!(await cameraAllowed())) return;
    measure('daily_proof_camera_opened', { camera: 'system' });
    const pick = await ImagePicker.launchCameraAsync({ mediaTypes: ['images'], quality: 0.85, cameraType: ImagePicker.CameraType.back });
    if (pick.canceled || !pick.assets?.[0]) { measure('daily_proof_camera_closed', { screen: 'camera', camera: 'system' }); closedWithoutPhoto(); }
    if (!pick.canceled && pick.assets?.[0]) {
      measure('daily_proof_photo_taken', { camera: 'system' });
      setSelfie(null);   // a new photo from the single camera never keeps an earlier selfie
      gotPhoto({ uri: pick.assets[0].uri, mime: pick.assets[0].mimeType ?? null, remoteUrl: null });
      afterCapture();
    }
  };
  const gotShot = (shot: DualShot) => {
    setCameraOpen(false);
    measure('daily_proof_photo_taken', { camera: 'dual' });
    // Add your face on a photo already there: only the selfie changes.
    if (photo && shot.main === photo.uri) {
      setSelfie(shot.selfie ? { uri: shot.selfie, mime: 'image/jpeg', remoteUrl: null } : null);
      return;
    }
    setSelfie(shot.selfie ? { uri: shot.selfie, mime: 'image/jpeg', remoteUrl: null } : null);
    gotPhoto({ uri: shot.main, mime: 'image/jpeg', remoteUrl: null });
    afterCapture();
  };
  /** After the photo and the place: the question when there is one, else the caption and price. */
  const afterPlace: Step = compare ? 'answer' : 'details';
  const gotPhoto = (p: Photo) => {
    setPhoto(p);
    // Place themes: the place, suggested from where I am, comes right after the photo.
    // Retaking the photo from a later step stays on that step.
    // Place themes: where it shows (exact spot, neighborhood, city) comes right after the photo.
    setStep(prev => (needsPlace && !place && !original && !skipWhere && prev === 'photo' ? 'where' : prev === 'photo' ? afterPlace : prev));
  };
  /** On from the photo step when a photo is already there (back from a later step): the step after the shot. */
  const continueWithPhoto = () => setStep(needsPlace && !place && !original && !skipWhere ? 'where' : afterPlace);
  /** The where step's choice: an exact spot goes on to the place; the others need none. */
  const onWhere = () => {
    if (precision === 'exact' && !place && !(original?.spot && !precisionChanged)) { setStep('place'); return; }
    setStep(photo ? afterPlace : 'photo');
  };
  const pickPrecision = (p: PhotoPrecision) => { setPrecision(p); setPrecisionChanged(true); setTooFar(null); };

  const onPlace = (choice: PlaceChoice, pos: Position) => {
    setPlace(choice);
    setPosition(pos);
    setTooFar(null);
    setStep(photo ? afterPlace : 'photo');
  };

  const answerReady = !compare || answerValue(compare.type, answer) !== null;
  const pickHome = (c: HomeCityRef) => {
    setHomePicker(false);
    setHome(c);
    setHomeDraft(d => ({ ...d, currency: defaultCurrency(c.country) }));
  };
  /** The Back home body, or undefined when nothing was filled in. */
  const backHomeInput = (): DailyProofInput['backHome'] | undefined => {
    if (!home) return undefined;
    const a = compare && homeDraft.answerSet ? answerValue(compare.type, homeDraft.answer) : null;
    const answerSet = a !== null;
    const amount = parseAmount(homeDraft.amount);
    const line = homeDraft.line.replace(/\s+/g, ' ').trim();
    if (!answerSet && amount === null && line === '') return undefined;
    return {
      city: home.id !== null ? { id: home.id } : { name: home.name, country: home.country },
      answer: answerSet ? a : null,
      price: amount !== null && Number.isFinite(amount) && amount >= 0 && /^[A-Z]{3}$/.test(homeDraft.currency)
        ? { amount, currency: homeDraft.currency } : null,
      line: line === '' ? null : line,
    };
  };
  /** From the caption and price: Back home when it applies, else post. */
  const afterDetails = () => {
    const parsedAmount = parseAmount(amount);
    if (parsedAmount !== null && (!Number.isFinite(parsedAmount) || parsedAmount < 0 || !/^[A-Z]{3}$/.test(currency))) {
      Alert.alert(t('errors.invalid_price')); return;
    }
    if (showHome) {
      if (!home) setHomePicker(true);
      setStep('home');
    } else {
      submit();
    }
  };

  // An unconfirmed account posts like any other (2026-12-20, owner: the code before the camera stopped 4 of 6 first
  // photos). After its first photo, a gentle step (askConfirm: "Enter code" or "Later", once per account); the code
  // sheet (confirmGate) only when asked for.
  const [confirmGate, setConfirmGate] = useState(false);
  const [askConfirm, setAskConfirm] = useState(false);
  flow.current = { step, hasPhoto: !!photo, uploaded: !!photo && (!!photo.remoteUrl || upProgress[photo.uri] === 1),
                   sending, edit: !!original };
  if (STEP_ORDER.indexOf(step) > STEP_ORDER.indexOf(furthest.current) && (photo || step !== 'photo')) furthest.current = step;
  // The draft (owner, 2026-12-21): from the shot on, every change is kept on the phone, 400 ms after the last one,
  // so the app being closed loses nothing. Not while a camera or the sticker step is open (the photo isn't final).
  const keptFiles = useRef<Record<string, string>>({});
  const photoUploaded = photo ? upProgress[photo.uri] === 1 : false;
  const challengeId = today?.challenge?.id ?? null;
  useEffect(() => {
    if (!photo || original || sent || !account?.id || !challengeId || cameraOpen || androidCamera || stickersOpen) return;
    const accountId = account.id;
    const timer = setTimeout(async () => {
      if (proofPosted.current || discarded.current) return;
      const keep = async (p: Photo | null): Promise<Photo | null> => {
        if (!p) return null;
        const remoteUrl = p.remoteUrl ?? uploaded.current[p.uri] ?? null;
        if (!keptFiles.current[p.uri]) keptFiles.current[p.uri] = remoteUrl ?? await keepFile(p.uri);
        return { uri: remoteUrl ?? keptFiles.current[p.uri], mime: p.mime, remoteUrl };
      };
      const [main, face] = [await keep(photo), await keep(selfie)];
      if (!main || proofPosted.current || discarded.current) return;
      await saveDraft(accountId, {
        v: 1, challengeId, savedAt: Date.now(), step, furthest: furthest.current, photo: main, selfie: face,
        caption, amount, currency, answer, precision, precisionChanged, place, home, homeDraft,
      });
    }, 400);
    return () => clearTimeout(timer);
  }, [photo, selfie, caption, amount, currency, answer, precision, precisionChanged, place, home, homeDraft, step,
      original, sent, account?.id, challengeId, cameraOpen, androidCamera, stickersOpen, photoUploaded]);
  // The app sent to the background during the photo flow (2026-12-21: four people left that way, no stop event):
  // the step on screen, the furthest one, a photo or not, and whether a camera or the system dialog was open.
  const cameraUp = useRef(false);
  cameraUp.current = androidCamera || cameraOpen;
  useEffect(() => {
    const sub = AppState.addEventListener('change', st => {
      if (st !== 'background' || proofPosted.current) return;
      const f = flow.current;
      measure('daily_proof_backgrounded', { step: f.step, furthest_step: furthest.current, has_photo: f.hasPhoto, camera_open: cameraUp.current });
    });
    return () => sub.remove();
  }, []);
  useEffect(() => { if (photo || step !== 'photo') track('daily_proof_step', { step, edit: !!original }); }, [step, !!photo]); // eslint-disable-line react-hooks/exhaustive-deps
  useEffect(() => () => {
    const f = flow.current;
    if (proofPosted.current || f.edit) return;
    const secs = startedAt.current === null ? null : Math.round((Date.now() - startedAt.current) / 1000);
    track('daily_proof_left', { step: f.step, furthest_step: furthest.current, has_photo: f.hasPhoto, uploaded: f.uploaded, sending: f.sending,
                                platform: Platform.OS, app_version: APP_BUILD_VERSION, first_photo: firstRef.current, secs,
                                ...(fromCelebration ? { source: 'celebration' } : {}) });
    if (fromCelebration) track(f.hasPhoto ? 'celebration_left_with_photo' : 'celebration_left_without_photo',
                               { furthest_step: furthest.current, platform: Platform.OS, secs });
  }, []); // eslint-disable-line react-hooks/exhaustive-deps

  useEffect(() => {
    if (loading || !autoCamera.current || !today?.challenge?.isActive) return;
    autoCamera.current = false;
    takePhoto();
  }, [loading, today]); // eslint-disable-line react-hooks/exhaustive-deps

  /** The position to send: the place step's, refreshed when it is old. */
  const freshPosition = async (force = false): Promise<Position | null> => {
    if (!force && position && Date.now() - position.at < POSITION_MAX_AGE_MS) return position;
    const geo = await requestFeatureLocation('challenge_proof', { precise: true });
    if (!geo.ok || !geo.coords) return null;
    const pos = { ...geo.coords, accuracy: geo.accuracy ?? null, at: Date.now() };
    setPosition(pos);
    return pos;
  };

  // ── Submit ───────────────────────────────────────────────────────────────
  const submit = async (forcePosition = false, withHome = true, precisionOverride?: PhotoPrecision) => {
    if (sending) return;
    if (!photo) { Alert.alert(t('proof.photoRequired')); return; }
    const where: PhotoPrecision = precisionOverride ?? precision;
    if (needsPlace && where === 'exact' && !place && !original) { setStep('place'); return; }
    if (!answerReady) { setStep('answer'); return; }
    const parsedAmount = parseAmount(amount);
    if (parsedAmount !== null && (!Number.isFinite(parsedAmount) || parsedAmount < 0 || !/^[A-Z]{3}$/.test(currency))) {
      Alert.alert(t('errors.invalid_price')); return;
    }

    setSending(true);
    setPublishing('upload');
    setTooFar(null);
    let stage = 'start';   // which step failed, in the alert's technical line
    try {
      const input: DailyProofInput = {
        caption: caption.trim() === '' ? null : caption.trim(),
        price:   parsedAmount === null ? null : { amount: parsedAmount, currency },
      };
      if (compare) input.answer = answerValue(compare.type, answer);
      // Back home: skipped = nothing sent (an edit keeps its block); emptied on an edit = removed.
      const backHome = withHome && step === 'home' ? backHomeInput() : undefined;
      if (backHome) input.backHome = backHome;
      else if (withHome && step === 'home' && original?.backHome) input.backHome = null;
      // The position, the photo and the selfie at the same time (the uploads usually finished
      // in the background already); the failing one names the stage.
      const tag = <T,>(name: string, job: Promise<T>) => job.catch((e: unknown) => { stage = name; throw e; });
      // The place, in the V3 format (V3-02), for an exact spot; an edit that keeps its place sends none.
      // Neighborhood: a position if the phone gives one (the server keeps only its ~400 m cell), else the city.
      const sendPrecision = needsPlace && (!original || precisionChanged || !!precisionOverride);
      const needsPos = needsPlace && where === 'exact' && !!place;
      const wantsArea = sendPrecision && where === 'area' && !locationOff;
      const [pos, photoUrl, selfieUrl] = await Promise.all([
        needsPos ? tag('position', freshPosition(forcePosition))
          : wantsArea ? requestFeatureLocation('challenge_proof').then(g => (g.ok && g.coords ? g.coords : null)).catch(() => null)
          : Promise.resolve(null),
        tag('photo', uploadOf(photo)),
        selfie ? tag('selfie', uploadOf(selfie)) : Promise.resolve(null),
      ]);
      // The uploads are done: keep them if a retry is needed.
      if (!photo.remoteUrl) setPhoto({ ...photo, remoteUrl: photoUrl });
      if (selfie && !selfie.remoteUrl && selfieUrl) setSelfie({ ...selfie, remoteUrl: selfieUrl });
      if (sendPrecision) input.locationPrecision = where;
      if (wantsArea && pos) input.position = { lat: pos.lat, lng: pos.lng };
      if (needsPos && place) {
        if (!pos) {
          // No dead end: the photo can still go out for the city, with no position at all.
          const cityName = today?.here?.name ?? today?.city?.name ?? null;
          Alert.alert(t('place.failedTitle'), t('where.noPositionBody'), [
            { text: t('cancel'), style: 'cancel' },
            { text: cityName ? t('where.postForCity', { city: shortCityName(cityName) }) : t('where.postCityOnly'),
              onPress: () => { setPrecision('city'); setPrecisionChanged(true); setTimeout(() => submit(false, withHome, 'city'), 0); } },
          ]);
          return;
        }
        input.position = { lat: pos.lat, lng: pos.lng };
        if (place.kind === 'spot') input.spotId = place.spot.id;
        else input.newPlace = { name: place.name };
      }
      if (!original || photoUrl !== original.photoUrl) input.photoUrl = photoUrl;
      // The selfie, in the same post (atomic): sent when new, changed or removed.
      if (original ? (original.selfieUrl ?? null) !== selfieUrl : selfieUrl !== null) input.selfieUrl = selfieUrl;

      stage = 'post';
      setPublishing('post');
      let cityFirst = false;
      let saved: DailyProof;
      if (original) {
        saved = await updateDailyProof(original.id, input);
      } else {
        const created = await createDailyProof(input);
        saved = created.proof;
        cityFirst = created.cityFirstToday;
      }
      stage = 'after';
      proofPosted.current = true;
      if (!original && account?.id) void clearDraft(account.id);
      track('daily_proof_posted', {
        ...dailyTrackProps({ challenge: today?.challenge ?? null, city: today?.city ?? null, myProof: saved }, account?.mode),
        edit: !!original, has_caption: !!input.caption, has_price: !!input.price,
        has_place: !!saved.spot, new_place: input.newPlace !== undefined, has_answer: input.answer != null,
        // One event per photo (2026-12-04): compare_answer_posted duplicated it; its type rides here.
        compare_type: compare && input.answer != null ? compare.type : null,
      });
      if (input.backHome) {
        track('back_home_added', {
          has_answer: input.backHome.answer != null, has_price: !!input.backHome.price, has_line: !!input.backHome.line,
          home_city_known: 'id' in input.backHome.city ? 'id' : 'custom', edit: !!original,
        });
        // The server remembers the first Back home city as my home city: so does the app.
        if (account && !account.home_city_ref && home) setAccount({ ...account, home_city_ref: home });
      }

      // An existing spot shows on the map at once; a new place after review.
      const spot = saved.spot ?? null;
      const next = spot && !spot.inReview ? `/(tabs)/map?spot=${spot.id}&source=proof` : '/(tabs)/today';
      // The bar's last beat at 100%, then the celebration (or back, for an edit).
      setPublishing('done');
      await new Promise(r => setTimeout(r, 450));
      if (original) { leaving.current = true; router.replace(next as never); return; }
      // "Propose a challenge" nudge (V2-06), at most once a week.
      const lastNudge = Number(await AsyncStorage.getItem(PROPOSE_NUDGE_KEY).catch(() => null)) || 0;
      const nudge = Date.now() - lastNudge > PROPOSE_NUDGE_EVERY_MS;
      if (nudge) AsyncStorage.setItem(PROPOSE_NUDGE_KEY, String(Date.now())).catch(() => {});
      const body = spot?.inReview ? `${t('proof.sentBody')}\n\n${t('place.newOnMapLater')}` : t('proof.sentBody');
      setSent({ proof: saved, body, next, nudge, cityFirst });
      nextStepDone(1);   // Your next step: a first photo (sent once; nothing when a photo was already there)
      if (!original && needsConfirm(account) && account) void maybeAskConfirm(account.id);
      // Event mode: a first photo on the event's special day earns its limited-edition stamp (the thunk).
      if (!original && stampEvent && challenge?.special && isEventStampId(challenge.special.id)) setStampThunk(true);
      Haptics.notificationAsync(Haptics.NotificationFeedbackType.Success).catch(() => {});
      // How many cities are on today's board with mine (the celebration's line).
      fetchDailyTodayCountries({ cityId: saved.city?.id ?? null }).then(d => setCitiesToday(d.cityCount ?? d.items.length)).catch(() => {});
      fetchDailyToday(city?.channelId).then(d => setStreak(d.streak ?? null)).catch(() => {});
      // The points as a chip here. A plain photo reward (the photo, the streak, early, a stamp) is
      // celebrated by this screen only: acknowledged, so the big reward screen doesn't pop up right
      // after. A milestone (a podium, a Perfect week, a friend, the crew bonus) keeps the big screen.
      if (account && !original) setTimeout(() => {
        fetchScoreCelebration().then(r => {
          if (!(r.points > 0) || !r.seen_until) return;
          setWon({ points: r.points });
          const milestone = (r.win?.sources ?? []).some(x => ['top', 'week', 'friends', 'crew'].includes(x.source) && x.points > 0);
          if (!milestone) { void ackScoreCelebration(r.seen_until); settleScoreCelebration(r.seen_until); }
          track('proof_sent_points', { points: r.points, milestone });
        }).catch(() => {});
      }, 900);
    } catch (err) {
      const code = dailyErrorCode(err);
      track('daily_proof_failed', { stage, code: code ?? null, http: err instanceof ApiError ? err.status : null, edit: !!original });
      if (code === 'too_far' && err instanceof ApiError) {
        const far = { distanceM: Number(err.body?.distanceM ?? 0), radiusM: Number(err.body?.radiusM ?? 150) };
        setTooFar(far);
        track('proof_too_far', { distance_m: far.distanceM, radius_m: far.radiusM, theme: themeKey });
        return;
      }
      if (code === 'place_not_found' || code === 'place_required') { setPlace(null); setStep('place'); }
      if (code === 'answer_required' || code === 'invalid_answer') setStep('answer');
      if (code === 'invalid_back_home') setStep('home');
      if (code) { Alert.alert(t(`errors.${code}`, { defaultValue: t('errors.generic') })); return; }
      // No server code (the upload, a 5xx, the network): a short technical line, so a report says what failed.
      Sentry.captureException(err, { tags: { where: 'daily_proof_post', stage } });
      const why = err instanceof ApiError ? `HTTP ${err.status}`
                : err instanceof Error ? `${err.name}: ${err.message || '(no message)'}`
                : String(err);
      Alert.alert(t('errors.generic'), `v3 · ${stage} · ${why}`.slice(0, 200));
    } finally {
      setSending(false);
      setPublishing(null);
    }
  };

  // The gentle "Confirm your email" step, once per account, after the confetti; the reward popup waits while it is open.
  const confirmHold = useRef<(() => void) | null>(null);
  async function maybeAskConfirm(id: string) {
    const key = `hilads_email_confirm_asked_${id}`;
    if (await AsyncStorage.getItem(key).catch(() => null)) return;
    await AsyncStorage.setItem(key, '1').catch(() => {});
    confirmHold.current = holdScreen('confirm_email_ask');
    setTimeout(() => setAskConfirm(true), 1200);
  }
  const releaseConfirmHold = () => { confirmHold.current?.(); confirmHold.current = null; };
  useEffect(() => releaseConfirmHold, []);

  // In-context push ask after the first proof (AUDIT Q9), once, then go on.
  // Once the next screen has settled (an alert presented during a transition can attach to the
  // screen going away), and holding the screen meanwhile: the reward popup waits for it.
  async function askFirstProofPush() {
    const release = holdScreen('first_proof_push');
    try {
      const done = await AsyncStorage.getItem(FIRST_PROOF_KEY).catch(() => null);
      if (!done) {
        await AsyncStorage.setItem(FIRST_PROOF_KEY, '1').catch(() => {});
        await new Promise(r => setTimeout(r, 700));
        // Our own card first (2026-12-24): "Want to know when someone likes your photo?", the system ask on a yes.
        await askPush(account?.id, 'first_photo');
      }
    } catch { /* the push ask never breaks leaving */ } finally { release(); }
  }
  // Where I am, asked after the post and only when the city is still unknown (2026-12-24, owner: never before the first
  // photo; the photo goes out for the city we know, or none). Today's button used to ask before opening the camera.
  async function askCityAfterPost() {
    if (today?.here) return;
    const release = holdScreen('city_after_post');
    try {
      const r = await requestFeatureLocation('challenge_proof');
      track('city_after_post_asked', { result: r.ok && r.coords ? 'allowed' : 'refused' });
      if (!r.ok || !r.coords) return;
      const geo = await Location.reverseGeocodeAsync({ latitude: r.coords.lat, longitude: r.coords.lng }).catch(() => null);
      const c = await resolveLocation(r.coords.lat, r.coords.lng, geo?.[0]?.isoCountryCode ?? null).catch(() => null);
      if (!c?.channelId) return;
      markGpsCity(c.channelId);
      setDetectedCity(c);
    } catch { /* never breaks leaving */ } finally { release(); }
  }
  // Leaving after a post, once: Today (dismissTo: the whole photo flow is closed, never an empty
  // route behind it; from a cold-start deep link it replaces the screen), or a next screen
  // (Compare, the map, Propose) in its place.
  function leaveAfterPost(to: string, how: 'dismiss' | 'replace') {
    if (leaving.current) return;
    leaving.current = true;
    leaveTo.current = { to, how };
    setLeft(true);
  }
  useEffect(() => {
    if (!left || !leaveTo.current) return;
    const { to, how } = leaveTo.current;
    leaveTo.current = null;
    if (how === 'dismiss') router.dismissTo(to as never);
    else router.replace(to as never);
    void askFirstProofPush().then(askCityAfterPost);
  }, [left]); // eslint-disable-line react-hooks/exhaustive-deps
  const afterProof = (to: string) => leaveAfterPost(to, 'replace');
  // Close: back to Today, fetched again (my photo is in).
  const closeSent = () => { refreshToday(); leaveAfterPost('/(tabs)/today', 'dismiss'); };

  const challenge = today?.challenge ?? null;

  // Sent (docs/mockups/hilads_success_share_mockup.html): a compact header (my city is on the board,
  // my photo is live on the map, the points / streak / cities chips), the share card as the hero (swipe:
  // its templates), the targets right under it, one primary action: how the world played.
  if (sent && challenge) {
    return (
      <PostSuccess proof={sent.proof} challenge={challenge} citiesToday={citiesToday} points={won?.points ?? null} streak={streak}
                   halloween={seasonal?.key === 'halloween'} onClose={closeSent}
                   onMap={() => afterProof(sent.next.startsWith('/(tabs)/map') ? sent.next : '/(tabs)/map')}
                   onWorld={() => afterProof('/daily/countries?source=after_proof')}>
        {stampThunk && challenge.special && <EventStampThunk name={challenge.special.name} onDone={() => setStampThunk(false)} />}
        <ConfirmLaterSheet visible={askConfirm}
                           onCode={() => { setAskConfirm(false); setTimeout(() => setConfirmGate(true), 350); }}
                           onLater={() => { setAskConfirm(false); releaseConfirmHold(); }} />
        <ConfirmEmailSheet visible={confirmGate} reason="after_photo" onClose={() => { setConfirmGate(false); releaseConfirmHold(); }}
                           onConfirmed={() => { setConfirmGate(false); releaseConfirmHold(); }} />
      </PostSuccess>
    );
  }

  const closed = !loading && (!challenge || (original !== null && !challenge.isActive));
  const placeName = place ? (place.kind === 'spot' ? place.spot.name : place.name) : original?.spot?.name ?? null;

  return (
    <SafeAreaView style={styles.container} edges={['top', 'bottom']} testID="proof-screen">
      <View style={styles.nav}>
        <IconButton icon="chevron-back" onPress={leave} label={t('back')} testID="header-back" />
        <Text style={styles.navTitle}>{original ? t('proof.titleEdit') : t('proof.titleNew')}</Text>
      </View>
      {challenge && !loading && !closed && <Text style={styles.challenge} numberOfLines={3}>{challenge.text}</Text>}
      {/* A day's winner's challenge: the credit in the photo flow too (2026-12-22). */}
      {challenge && !loading && !closed && challenge.proposedBy?.kind === 'winner' && (
        <View style={styles.credit}><ProposedBy credit={challenge.proposedBy} /></View>
      )}

      {loading ? (
        <View style={styles.center}><ActivityIndicator color={colors.primary} /></View>
      ) : closed ? (
        <View style={styles.center}><Text style={styles.muted}>{challenge ? t('proof.editOnlyActive') : t('errors.no_active_challenge')}</Text></View>
      ) : step === 'where' ? (
        <WhereStep value={precision} onChange={pickPrecision} onContinue={onWhere} locationOff={locationOff}
                   city={(today?.here?.name ?? today?.city?.name) ? shortCityName((today?.here?.name ?? today?.city?.name)!) : null} />
      ) : step === 'place' ? (
        <PlaceStep theme={themeKey === 'special' ? null : themeKey} onPicked={onPlace} />
      ) : step === 'answer' && compare ? (
        // The comparison question (SPEC 10.2): one quick screen, required.
        <KeyboardForm contentContainerStyle={styles.body} footer={(
            <View style={styles.footer}>
              <Button label={t('compare.next')} disabled={!answerReady} onPress={() => setStep('details')} testID="answer-next" />
            </View>
          )}>
          {photo ? (
            // My photo with today's question over it, and my answer appearing on it as I type.
            <View style={styles.qCard}>
              <DualPhoto main={{ uri: photo.uri }} selfie={selfie ? { uri: selfie.uri } : null} style={StyleSheet.absoluteFill} />
              <LinearGradient colors={['rgba(0,0,0,0)', 'rgba(0,0,0,0.55)', 'rgba(0,0,0,0.85)']} locations={[0, 0.45, 1]} style={styles.qShade} />
              <View style={styles.qText}>
                <Text style={styles.qKicker}>{t('compare.kicker')}</Text>
                <Text style={styles.qQuestion} accessibilityRole="header">{compare.question}</Text>
                {!!draftLabel(answer, compare.type) && (
                  <View style={styles.qAnswer}><Text style={styles.qAnswerText} numberOfLines={1}>{draftLabel(answer, compare.type)}</Text></View>
                )}
              </View>
            </View>
          ) : (
            <>
              <Text style={styles.kicker}>{t('compare.kicker')}</Text>
              <Text style={styles.question} accessibilityRole="header">{compare.question}</Text>
            </>
          )}
          <Text style={styles.questionSub}>{t('compare.sub')}</Text>
          <AnswerInput compare={compare} draft={answer} onChange={setAnswer} autoFocus={compare.type !== 'time'} />
        </KeyboardForm>
      ) : step === 'home' ? (
        // "And back home?" (SPEC 10.4): optional, skippable.
        <KeyboardForm contentContainerStyle={styles.body} footer={(
            <View style={[styles.footer, styles.footerRow]}>
              <Button variant="secondary" style={styles.flex} label={t('backHome.skip')} disabled={sending} onPress={() => submit(false, false)} />
              <Button style={styles.flex} loading={sending} label={original ? t('proof.save') : t('proof.submit')} onPress={() => submit()} />
            </View>
          )}>
          <Text style={styles.question} accessibilityRole="header">{t('backHome.title')}</Text>
          <TouchableOpacity style={styles.placeRow} onPress={() => setHomePicker(true)} accessibilityRole="button">
            {home ? <CityFlag country={home.country} size={20} /> : <Ionicons name="home-outline" size={20} color={colors.primaryText} />}
            <Text style={styles.placeName} numberOfLines={1}>
              {home ? t('backHome.homeIn', { city: shortCityName(home.name) }) : t('backHome.pickCity')}
            </Text>
            <Text style={styles.link}>{home ? t('place.change') : t('backHome.choose')}</Text>
          </TouchableOpacity>
          {home && (
            <>
              {compare && (
                <>
                  <Text style={styles.label}>{compare.question}</Text>
                  <AnswerInput compare={compare} draft={homeDraft.answer}
                               onChange={a => setHomeDraft(d => ({ ...d, answer: a, answerSet: true }))}
                               placeholder={t('backHome.answerPlaceholder', { city: shortCityName(home.name) })} />
                </>
              )}
              {parseAmount(amount) !== null && (
                <>
                  <Text style={styles.label}>{t('backHome.price', { city: shortCityName(home.name) })}</Text>
                  <View style={styles.priceRow}>
                    <TextInput
                      ref={homeAmountRef}
                      {...homeAmountNext}
                      style={[styles.input, styles.flex]}
                      value={homeDraft.amount}
                      onChangeText={v => setHomeDraft(d => ({ ...d, amount: v }))}
                      placeholder={t('proof.pricePlaceholder')}
                      placeholderTextColor={colors.muted}
                      keyboardType="decimal-pad"
                    />
                    <TextInput
                      ref={homeCurrencyRef}
                      {...homeCurrencyNext}
                      style={[styles.input, styles.currency]}
                      value={homeDraft.currency || defaultCurrency(home.country)}
                      onChangeText={v => setHomeDraft(d => ({ ...d, currency: v.toUpperCase().replace(/[^A-Z]/g, '').slice(0, 3) }))}
                      autoCapitalize="characters"
                      maxLength={3}
                      accessibilityLabel={t('proof.currencyA11y')}
                    />
                  </View>
                </>
              )}
              <Text style={styles.label}>{t('backHome.line')}</Text>
              <TextField
                value={homeDraft.line}
                testID="home-line"
                onChangeText={v => setHomeDraft(d => ({ ...d, line: v.replace(/\n/g, ' ').slice(0, HOME_LINE_MAX) }))}
                placeholder={t('backHome.linePlaceholder')}
                maxLength={HOME_LINE_MAX}
              />
              <Text style={[styles.counter, homeDraft.line.length > HOME_LINE_MAX - 10 && styles.counterNear]}>{homeDraft.line.length} / {HOME_LINE_MAX}</Text>
            </>
          )}
        </KeyboardForm>
      ) : step === 'photo' && photo ? (
        // Back on the photo step with a photo taken (2026-12-21: three people went back here and saw only "Take your
        // photo" and a Camera button, as if the photo were gone): the photo, Use photo, Retake. Nothing is lost.
        <View style={styles.body}>
          <View style={styles.photoWrap}>
            <DualPhoto main={{ uri: photo.uri }} selfie={selfie ? { uri: selfie.uri } : null} style={styles.photo} />
          </View>
          <Button label={t('camera.usePhoto', { ns: 'common' })} icon="checkmark" onPress={continueWithPhoto} style={styles.cta} testID="photo-use" />
          <Button variant="secondary" label={t('proof.retake')} icon="camera" onPress={retakePhoto} style={styles.cta} />
        </View>
      ) : step === 'photo' ? (
        <View style={styles.center}>
          <View style={styles.icon}><Ionicons name="camera-outline" size={32} color={colors.primaryOnTint} /></View>
          <Text style={styles.stepTitle}>{t('proof.takeTitle')}</Text>
          {placeName && <Text style={styles.muted}>{t('place.at', { name: placeName })}</Text>}
          <Button label={t('proof.camera')} icon="camera" onPress={takePhoto} style={styles.cta} />
        </View>
      ) : (
        <KeyboardForm contentContainerStyle={styles.body} footer={(
            <View style={styles.footer}>
              <Button label={showHome ? t('compare.next') : original ? t('proof.save') : t('proof.submit')}
                      onPress={afterDetails} loading={sending} style={!photo && styles.submitOff} />
            </View>
          )}>
          {photo && (
            <View style={styles.photoWrap}>
              <DualPhoto main={{ uri: photo.uri }} selfie={selfie ? { uri: selfie.uri } : null} style={styles.photo} />
              <View style={styles.photoActions}>
                <TouchableOpacity style={styles.retake} onPress={retakePhoto} accessibilityRole="button">
                  <Ionicons name="camera-outline" size={18} color={colors.text} />
                  <Text style={styles.retakeText}>{t('proof.retake')}</Text>
                </TouchableOpacity>
                {/* Dual photo: a selfie for a photo without one. */}
                {dualEnabled && !selfie && (
                  <TouchableOpacity style={styles.retake} onPress={() => { setSelfieFor(photo.uri); setCameraOpen(true); }} accessibilityRole="button">
                    <Text style={styles.retakeText}>{t('dual.addFace')}</Text>
                  </TouchableOpacity>
                )}
              </View>
            </View>
          )}

          {/* Where it shows: the spot (exact), or around the neighborhood / the city only, with Change. */}
          {needsPlace && (
            <View style={styles.placeRow}>
              <Ionicons name={precision === 'exact' ? 'location-outline' : PRECISION_ICON[precision]} size={20} color={colors.primaryText} />
              <Text style={styles.placeName} numberOfLines={1}>
                {precision === 'exact' ? (placeName ?? t('place.none')) : t(`where.${precision}`)}
              </Text>
              <TouchableOpacity onPress={() => setStep('where')} accessibilityRole="button" hitSlop={8} testID="where-change">
                <Text style={styles.link}>{t('place.change')}</Text>
              </TouchableOpacity>
            </View>
          )}
          {needsPlace && precision === 'area' && <Text style={styles.counter}>{t('where.areaSub')}</Text>}

          {tooFar && (
            <Card variant="tint" style={styles.tooFar} accessibilityRole="alert">
              <Text style={styles.tooFarText}>
                {t('place.tooFar', { distance: distance(tooFar.distanceM, i18n.language), name: placeName ?? '', radius: tooFar.radiusM })}
              </Text>
              <View style={styles.tooFarActions}>
                <Button size="sm" label={t('place.tryAgain')} onPress={() => submit(true)} style={styles.smallBtn} />
                <Button size="sm" variant="secondary" label={t('place.pickAnother')} onPress={() => { setTooFar(null); setPlace(null); setStep('place'); }} style={styles.smallBtn} />
              </View>
            </Card>
          )}

          <Text style={styles.label}>{t('proof.caption')}</Text>
          <TextInput
            style={styles.input}
            value={caption}
            testID="proof-caption"
            onChangeText={v => setCaption(v.replace(/\n/g, ' ').slice(0, CAPTION_MAX))}
            placeholder={t('proof.captionPlaceholder')}
            placeholderTextColor={colors.muted}
            maxLength={CAPTION_MAX}
            ref={captionRef}
            {...captionNext}
          />
          <Text style={[styles.counter, caption.length > CAPTION_MAX - 15 && styles.counterNear]}>{caption.length} / {CAPTION_MAX}</Text>
          {/* Photo rules (2026-12-21): a small link, on its own page (the draft is kept). */}
          <TouchableOpacity onPress={() => router.push('/photo-rules?source=caption' as never)} accessibilityRole="link" hitSlop={8}
                            style={styles.rulesLink} testID="proof-photo-rules">
            <Text style={styles.link}>{t('photoRules.title', { ns: 'common' })}</Text>
          </TouchableOpacity>

          <Text style={styles.label}>{compare?.priceLabel ? t('proof.priceFor', { label: compare.priceLabel }) : t('proof.price')}</Text>
          <View style={styles.priceRow}>
            <TextInput
              ref={amountRef}
              {...amountNext}
              style={[styles.input, styles.flex]}
              value={amount}
              testID="proof-amount"
              onChangeText={setAmount}
              placeholder={t('proof.pricePlaceholder')}
              placeholderTextColor={colors.muted}
              keyboardType="decimal-pad"
            />
            <TextInput
              ref={currencyRef}
              {...currencyNext}
              style={[styles.input, styles.currency]}
              value={currency}
              testID="proof-currency"
              onChangeText={v => setCurrency(v.toUpperCase().replace(/[^A-Z]/g, '').slice(0, 3))}
              autoCapitalize="characters"
              maxLength={3}
              accessibilityLabel={t('proof.currencyA11y')}
            />
          </View>
        </KeyboardForm>
      )}

      <HomeCityPicker visible={homePicker} selected={home} onPick={pickHome} onClose={() => setHomePicker(false)} />

      {dualEnabled && (
        <DualCamera visible={cameraOpen} selfieFor={selfieFor} onCapture={gotShot} onClose={() => { measure('daily_proof_camera_closed', { camera: 'dual' }); setCameraOpen(false); if (!selfieFor) closedWithoutPhoto(); }}
                    onEvent={(name, extra) => measure(name, { camera: 'dual', ...extra })}
                    onRetakeMain={Platform.OS === 'ios' ? () => { setCameraOpen(false); setTimeout(takePhoto, 400); } : undefined}
                    night={today?.challenge?.theme?.key === 'night_out' || !!today?.challenge?.special?.id?.startsWith('halloween')} />
      )}
      {photo && stickersOpen && (
        <StickerStep visible main={photo.uri} selfie={selfie?.uri ?? null} remote={stickerEvent?.event.stickers}
                     onSkip={() => setStickersOpen(false)}
                     onDone={out => {
                       setStickersOpen(false);
                       if (out.main !== photo.uri) setPhoto({ uri: out.main, mime: 'image/jpeg', remoteUrl: null });
                       if (selfie && out.selfie && out.selfie !== selfie.uri) setSelfie({ uri: out.selfie, mime: 'image/jpeg', remoteUrl: null });
                     }} />
      )}
      <AndroidCameraCapture
        visible={androidCamera}
        onCapture={uri => { setAndroidCamera(false); setSelfie(null); gotPhoto({ uri, mime: 'image/jpeg', remoteUrl: null }); afterCapture(); }}
        onClose={() => { setAndroidCamera(false); closedWithoutPhoto(); }}
        onEvent={onCameraEvent}
        prompt={challenge && !closed ? (challenge.headline || challenge.text) : null}
      />
      {/* Publishing: the photo, the real progress and a cheerful line, full screen over the form. */}
      {publishing && photo && (
        <PublishProgress
          photo={photo.uri}
          selfie={selfie?.uri ?? null}
          upload={uploadShare([photo, selfie], upProgress)}
          phase={publishing}
          city={today?.city?.name ? shortCityName(today.city.name) : null}
        />
      )}
    </SafeAreaView>
  );
}

const makeStyles = (c: ThemeColors) => StyleSheet.create({
  container:   { flex: 1, backgroundColor: c.bg },
  flex:        { flex: 1 },
  center:      { flex: 1, alignItems: 'center', justifyContent: 'center', padding: Spacing.lg, gap: Space.md },
  nav:         { flexDirection: 'row', alignItems: 'center', gap: Space.md, paddingHorizontal: Spacing.md, paddingVertical: Space.sm },
  navTitle:    { flex: 1, fontSize: FontSizes.md, fontWeight: '800', color: c.text },
  challenge:   { fontSize: FontSizes.sm, fontWeight: '700', color: c.muted, paddingHorizontal: Spacing.md, paddingBottom: Space.sm },
  credit:      { paddingHorizontal: Spacing.md, paddingBottom: Space.sm },
  icon:        { width: 64, height: 64, borderRadius: Radius.full, backgroundColor: c.primaryTint, alignItems: 'center', justifyContent: 'center' },
  stepTitle:   { fontSize: FontSizes.lg, fontWeight: '800', color: c.text, textAlign: 'center' },
  cta:         { alignSelf: 'stretch' },
  body:        { padding: Spacing.md, gap: Space.sm, paddingBottom: 30 },
  photoWrap:   { gap: Space.sm },
  photoActions: { flexDirection: 'row', flexWrap: 'wrap', justifyContent: 'center', gap: Space.md },
  photo:       { width: '100%', aspectRatio: 1, borderRadius: 18, backgroundColor: c.bg3 },
  rulesLink:   { alignSelf: 'flex-start', minHeight: 32, justifyContent: 'center' },
  retake:      { alignSelf: 'center', flexDirection: 'row', alignItems: 'center', gap: Space.sm, minHeight: 44, paddingHorizontal: Space.lg, borderRadius: Radius.full, borderWidth: 1.5, borderColor: c.line, backgroundColor: c.bg2 },
  retakeText:  { fontSize: FontSizes.sm, fontWeight: '700', color: c.text },
  placeRow:    { flexDirection: 'row', alignItems: 'center', gap: Space.md, minHeight: 52, paddingHorizontal: Space.lg, borderRadius: Radius.card, backgroundColor: c.bg2, borderWidth: 1.5, borderColor: c.line },
  placeName:   { flex: 1, fontSize: FontSizes.md, fontWeight: '700', color: c.text },
  tooFar:      { gap: Space.md, padding: Space.lg },
  tooFarText:  { fontSize: FontSizes.sm, fontWeight: '600', color: c.primaryOnTint },
  tooFarActions: { flexDirection: 'row', gap: Space.sm },
  smallBtn:    { flex: 1, paddingHorizontal: Space.sm },
  label:       { fontSize: FontSizes.sm, fontWeight: '700', color: c.text, marginTop: Space.md },
  input:       { backgroundColor: c.bg2, borderWidth: 1.5, borderColor: c.line, borderRadius: 14, paddingHorizontal: Space.lg, paddingVertical: Space.md, fontSize: FontSizes.sm, color: c.text },
  counter:     { alignSelf: 'flex-end', fontSize: FontSizes.xs, color: c.muted },
  counterNear: { color: c.primaryText, fontWeight: '700' },
  priceRow:    { flexDirection: 'row', gap: Space.sm },
  currency:    { width: 84, textAlign: 'center', fontWeight: '700' },
  muted:       { fontSize: FontSizes.sm, color: c.muted, textAlign: 'center' },
  link:        { fontSize: FontSizes.sm, fontWeight: '700', color: c.primaryText },
  footer:      { padding: Spacing.md, borderTopWidth: 1, borderTopColor: c.line, backgroundColor: c.bg },
  footerRow:   { flexDirection: 'row', gap: Space.md },
  kicker:      { fontSize: FontSizes.xs, fontWeight: '800', color: c.primaryText, textTransform: 'uppercase', letterSpacing: 0.6, marginTop: Space.sm },
  question:    { fontSize: FontSizes.xl, lineHeight: 30, fontWeight: '800', color: c.text, letterSpacing: -0.3 },
  questionSub: { fontSize: FontSizes.sm, color: c.muted, marginBottom: Space.md },
  qCard:       { aspectRatio: 4 / 5, maxHeight: 420, borderRadius: Radius.ticket, overflow: 'hidden', backgroundColor: c.bg3, justifyContent: 'flex-end', marginBottom: Space.sm },
  qShade:      { position: 'absolute', left: 0, right: 0, bottom: 0, height: '60%' },
  qText:       { padding: Space.lg, gap: Space.xs },
  qKicker:     { fontSize: FontSizes.xs, fontWeight: '800', color: '#FFFFFF', textTransform: 'uppercase', letterSpacing: 0.6, opacity: 0.9 },
  qQuestion:   { fontSize: FontSizes.xl, lineHeight: 29, fontWeight: '800', color: '#FFFFFF', letterSpacing: -0.3 },
  qAnswer:     { alignSelf: 'flex-start', marginTop: Space.sm, paddingHorizontal: Space.md, paddingVertical: Space.sm, borderRadius: 999, backgroundColor: '#FFFFFF' },
  qAnswerText: { color: '#2A1C13', fontSize: FontSizes.md, fontWeight: '800' },
  submitOff:   { opacity: 0.5 },
});

/** The answer as it will read (the photo card's live preview): the text, or the time. */
function draftLabel(d: AnswerDraft, type: string): string {
  if (type === 'time') return hhmm(d.minutes);
  return d.text.trim();
}
