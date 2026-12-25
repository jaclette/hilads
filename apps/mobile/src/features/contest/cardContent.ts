/**
 * A card on Today draws only when it has something to say (owner, 2026-12-25: a guest saw the campaign card as an
 * empty orange block). Pure (no imports), so it runs under `node --test` (cardContent.test.ts).
 */
export function hasCardContent(text: { title?: string | null; action?: string | null }): boolean {
  return !!(text.title && text.title.trim()) || !!(text.action && text.action.trim());
}

/**
 * The card's content opacity once a size change settles: always fully shown. A stopped fade (a second size change, or
 * the reduce-motion answer arriving mid-animation, stopped it with the height) must never leave it hidden.
 */
export function settledOpacity(): number {
  return 1;
}
