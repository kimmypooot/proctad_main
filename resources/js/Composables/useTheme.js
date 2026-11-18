import { createTheme } from '@cscro8/ui/theme';

/**
 * Light / dark / follow-the-system appearance — the shared implementation in
 * @cscro8/ui, the same one IMIS uses, under PROCTAD's own storage key. The
 * inline script in app.blade.php applies the saved choice before first paint.
 *
 * Not offered in the UI yet: pages still carry raw palette classes that do not
 * follow the dark theme. The switch arrives with the user menu (phase 3) and is
 * opened to everyone once the page sweep (phase 4) is complete.
 */
export const useTheme = createTheme('proctad-theme');
