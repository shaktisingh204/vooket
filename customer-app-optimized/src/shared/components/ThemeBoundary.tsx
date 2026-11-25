import React from 'react';
import { useColorScheme } from '@/shared/theme/appearance';

/**
 * Re-mounts its subtree when the colour scheme flips.
 *
 * Style sheets are module-level (`themedStyles`) and resolve the scheme when a
 * style is read during render, so a subtree only needs to render again to pick
 * up the other appearance. Memoised rows, FlatList cells and sheets would not,
 * so the subtree is keyed on the scheme instead. The root Stack wraps every
 * screen in one (`screenLayout`), which keeps the navigation history: only the
 * screen contents re-mount, and only when the appearance actually changes.
 */
export function ThemeBoundary({ children }: { children: React.ReactNode }) {
  const scheme = useColorScheme();
  return <React.Fragment key={scheme}>{children}</React.Fragment>;
}
