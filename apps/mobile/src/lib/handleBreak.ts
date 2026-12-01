/**
 * A handle that may wrap at its own separators (minhanh.sg → "minhanh." / "sg", kitty_3 → "kitty_" / "3") instead of
 * mid-word: a zero-width space after each . _ - (critique fix 2, the Whole Words rule). Display only; never store it.
 */
export const breakableHandle = (name: string | null | undefined): string => (name ?? '').replace(/([._-])(?=\S)/g, '$1​');
