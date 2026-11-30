import * as SecureStore from 'expo-secure-store';

/**
 * This guest's KEY (security audit C1): the secret the API knows this device by, issued by POST /guest/session and
 * kept in the Keychain / Keystore, never in AsyncStorage. Sent only as the X-Guest-Key header (and as guestKey to the
 * WebSocket server); every payload shows the guest's PUBLIC id (identity.guestId) instead. Until a key exists (offline
 * first launch), calls carry the older 32-hex guestId in their body, as older builds did.
 */
const KEY = 'hilads_guest_key';
let cached: string | null = null;

export async function loadGuestKey(): Promise<string | null> {
  try {
    cached = await SecureStore.getItemAsync(KEY);
  } catch {
    cached = null;
  }
  return cached;
}

export async function setGuestKey(key: string | null): Promise<void> {
  cached = key;
  try {
    if (key) await SecureStore.setItemAsync(KEY, key, { keychainAccessible: SecureStore.AFTER_FIRST_UNLOCK_THIS_DEVICE_ONLY });
    else await SecureStore.deleteItemAsync(KEY);
  } catch {
    // no secure storage: the key lives for this run only, the next launch exchanges again
  }
}

export function guestKey(): string | null {
  return cached;
}

/** The header every API call carries once the device has its key. */
export function guestKeyHeaders(): Record<string, string> {
  return cached ? { 'X-Guest-Key': cached } : {};
}
