import { router } from 'expo-router';

/**
 * Back one layer (the navigation rule): the previous screen, else Today. A
 * screen opened from a link or a push with nothing under it goes to Today,
 * never out of the app.
 */
export function goBack(): void {
  if (router.canGoBack()) router.back();
  else router.replace('/(tabs)/today' as never);
}

/**
 * Open a route without stacking a second tab bar (2026-12-25). In this expo-router, push() always adds a screen: a
 * push to "/(tabs)/…" from the root stack put a whole new copy of the tabs (and of Today) on top of the existing one,
 * so Today ran twice (the first run's push to Trip at launch, the celebration's push to Today, a push opened on a
 * tab). A tab route is navigated to (back to the existing tabs, that tab focused); anything else is pushed.
 */
export function openRoute(href: string | { pathname: string; params?: Record<string, unknown> }): void {
  const path = typeof href === 'string' ? href : href.pathname;
  if (path.startsWith('/(tabs)')) router.navigate(href as never);
  else router.push(href as never);
}
