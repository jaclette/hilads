import { AccessibilityInfo, findNodeHandle, type ViewInstance } from 'react-native';
import { router } from 'expo-router';
import type { RefObject } from 'react';

/**
 * A person's profile photo, full screen (app/avatar.tsx). Opened only from the main profile photo:
 * the player profile's head and my own Passport card, never from small avatars in lists.
 *
 * Only a real uploaded photo opens it (the initial-letter avatar is not tappable). The photo comes
 * from what the profile screen already received from GET /users/{id}: that endpoint answers 404 for a
 * blocked user (either side) and a photo removed in Admin is null, so the viewer shows nothing else.
 * Opened without that hand-off (a restored or linked route), it asks GET /users/{id} again.
 */
export interface AvatarView {
  userId: string;
  /** The uploaded photo (the original, ≤1600 px). */
  url: string;
  /** The @handle or name, for the photo's spoken label. */
  name: string;
  /** The avatar that opened it: screen readers land back on it when the viewer closes. */
  returnTo?: RefObject<ViewInstance | null>;
}

let pending: AvatarView | null = null;

export function openAvatar(view: AvatarView): void {
  pending = view;
  router.push({ pathname: '/avatar', params: { id: view.userId } } as never);
}

/** The hand-off for this user, if the opener left one. */
export function takeAvatar(userId: string): AvatarView | null {
  return pending && pending.userId === userId ? pending : null;
}

/** After the viewer has gone: screen reader focus back on the avatar that opened it. */
export function returnFocus(view: AvatarView | null): void {
  const target = view?.returnTo?.current;
  if (pending === view) pending = null;
  if (!target) return;
  // After the closing transition, else the focus lands on the screen that is still leaving.
  setTimeout(() => {
    const tag = findNodeHandle(target);
    if (tag) AccessibilityInfo.setAccessibilityFocus(tag);
  }, 450);
}
