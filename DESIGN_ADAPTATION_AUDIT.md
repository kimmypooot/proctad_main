# Design Adaptation — Phase 0 Audit (IMIS → PROCTAD)

> Written 2026-11-18. Goal: adopt the new IMIS design layout in PROCTAD —
> tokens, components, empty/loading/error states, shell, effects and
> animations. This is the audit the later phases build on. Nothing in the
> app has been changed yet.

## 1. Verdict

**Feasible, moderate difficulty, low technical risk.** Both apps run Vue 3.5 +
Inertia 3 + Tailwind 4 + Vite 8, share the CSC brand colours (`#2A338F`,
`#EC1C2D`) and the Poppins typeface, and PROCTAD's component APIs are close to
IMIS's. The work is breadth, not invention: PROCTAD styles with raw palette
classes (~2,800 occurrences), IMIS with semantic tokens — and dark mode depends
on the semantic tokens.

The single largest lever: PROCTAD's shared components are used on many pages
(`BaseButton` 61, `BaseBadge` 41, `BaseCard` 39, `TextInput` 37, `EmptyState`
36, `SelectInput` 35, `BaseModal` 33, `BaseTable` 27). Re-implementing them on
IMIS's design **behind their current names and props** restyles most screens
before any page is touched.

## 2. Stack parity

| | IMIS | PROCTAD |
|---|---|---|
| Vue / Inertia | 3.5.43 / 3.7.1 | 3.5.39 / 3.6.1 |
| Tailwind | 4 (`@tailwindcss/vite`) | 4 (`@tailwindcss/vite`) |
| Vite | 8 | 8 |
| Charts | chart.js 4.5 | own `Components/Charts` |
| Fonts | Poppins | Poppins + Playfair Display (serif accent) |
| Dark mode | yes — `data-theme="dark"`, `useTheme` | none (1 `dark:` class in the codebase) |
| CSS | 739 lines, token-driven | 204 lines, palette-driven |
| Components | UI 25 · Forms 16 · Navigation 6 · Feedback 6 (+ domain) | 46, flat folder |
| Shell | `AppShell` 271 lines + `SidebarNav`, `UserMenu`, `NotificationMenu`, `HelpMenu` | `DashboardLayout` **1,015 lines**, monolithic |

## 3. Design tokens

### 3.1 Colour — PROCTAD class → IMIS token

IMIS uses only 3 raw palette classes in its whole codebase; everything else is
semantic. PROCTAD's usage is heavily concentrated, so most of it maps 1:1.

| PROCTAD (uses) | IMIS token | Notes |
|---|---|---|
| `text-slate-900/800/700` (356) | `text-text` | |
| `text-slate-600/500` (495) | `text-text-muted` | |
| `text-slate-400` (295) | `text-text-muted` | **Accessibility gain**: slate-400 on white is ~2.6:1 (fails AA); `text-muted` is AA |
| `border-slate-200/100` (164) | `border-border` | |
| `border-slate-300` (41) | `border-border-strong` | form-control edges (WCAG 1.4.11) |
| `bg-white` | `bg-surface` | |
| `bg-slate-50/100` (106) | `bg-surface-muted` | |
| `bg-slate-200` (42) | `bg-border` / skeleton | per context (dividers, placeholders) |
| `bg-brand-600`, `text-brand-600/700` | `bg-primary`, `text-link` / `text-primary-hover` | |
| `bg-brand-50`, `bg-brand-50/40`, `border-brand-200` | `bg-info-bg`, `bg-info-bg/40`, `border-info-border` | selection / highlight tints |
| `text-accent-600`, `bg-accent-*` (129) | `text-danger-fg`, `bg-danger*` — or `accent` for decoration only | IMIS reserves brand red for decoration; text uses the darker AA red |
| `amber-*` (171) | `warning`, `warning-bg`, `warning-border`, `warning-fg` | |
| `emerald-*` (91) | `success`, `success-bg`, `success-border`, `success-fg` | |
| `red-*`, `rose-*` (23) | `danger*` | |
| `sky-*` (6) | `info*` | |
| `gold-*` (4) | — | **Decision**: IMIS has no gold. Keep as a PROCTAD extension token (CSC seal accent) or drop |

Mechanically convertible: roughly **80–85 %** of the ~2,800 classes (all the
rows above except where context decides — `bg-slate-200`, `accent` text vs
decoration, brand tints used as status). The rest is a manual pass.

### 3.2 Shape, elevation, type, motion

| | IMIS | PROCTAD | Adapt |
|---|---|---|---|
| Radius | `rounded-md` dominant (185), `rounded-lg` (82); scale sm/md/lg/xl defined | `rounded-lg` dominant (174), `rounded-xl` (74), `rounded-2xl` (13) | Controls/cards step down one size |
| Elevation | **Flat**: containers take a border; only `shadow-menu` (menus) and `shadow-modal` (dialogs); `shadow-sheen` on filled buttons | `shadow-sm/md/lg/xl` on cards and panels (69) | Remove container shadows; adopt the three named shadows |
| Type scale | adds `text-2xs`, `text-compact`, `text-stat` | `text-[…]` arbitrary values (part of 150 arbitrary classes) | Replace arbitrary sizes with the scale |
| Layers | `z-tooltip` 70, `z-dialog` 90, `z-toast` 95 | arbitrary `z-[…]` | Adopt |
| Easing | one curve, `--ease-standard` | default easings | Adopt |
| Focus | `--color-focus-ring` (+ on-dark variant for the navy sidebar) | `outline: brand-600` | Adopt (works in dark) |
| Utilities | `skeleton`, `table-head`, `table-card`, `data-table` (+ phone `data-stack`), `filter-control`, `form-control`, `scrollbar-on-dark`, `stagger`, `card-interactive`, `ripple` | `reveal` (scroll-reveal) | Port all; keep `reveal` for the public site |

### 3.3 Animations

| IMIS | Used for | PROCTAD today |
|---|---|---|
| `animate-fade-in` 0.35s | page/region entry | `fade-in` 0.25s |
| `animate-rise` 0.3s | cards/lists entering | `fade-up` 0.3s (≈ rise) |
| `animate-pop` 0.22s | badges, menus, counters | `scale-in` 0.35s (≈ pop) |
| `animate-shake` | rejected sign-in / invalid form | — |
| `animate-breathe` | idle/attention (splash, live dot) | — |
| `animate-ping-soft` | live/unread indicators | `animate-pulse` |
| `animate-indeterminate` | top progress bar | — |
| `animate-dash` | spinner stroke | `animate-spin` |
| `stagger` | list children enter in sequence | — |
| `ripple` | press feedback on filled buttons | — |
| `card-interactive` | hover lift on clickable cards | ad-hoc hover classes |
| `skeleton` (pulse) | loading placeholders | `TableSkeleton` + `animate-pulse` |
| `<TransitionSplash>` | full-screen page-change splash | `ImisSplash` / boot preloader (**already adopted**) |
| `fade-in-left/right` | — | public-site sections (keep) |

Both apps already honour `prefers-reduced-motion` globally.

## 4. Components

### 4.1 Map — PROCTAD → IMIS

| PROCTAD | Pages | IMIS | API gap | Effort |
|---|---|---|---|---|
| `BaseButton` | 61 | `UI/Button` | IMIS adds `iconRight`, `iconOnly`; PROCTAD has `block` | Low |
| `IconButton` | 20 | `UI/ActionButton` / `Button iconOnly` | `tone` vs `variant` | Low |
| `BaseBadge` | 41 | `UI/Badge` (+ `StatusBadge`) | `variant` → `tone`; IMIS adds `pill`, `dot`, `pulse` | Low |
| `BaseCard` | 39 | `UI/Card` | IMIS has `title/icon/description` header, `interactive` | Low |
| `BaseModal` | 33 | `Feedback/Modal` (+ `ConfirmDialog`, `DialogHost`/`useDialog`) | `show`→`open`, `max-width`→`size`; IMIS adds `tone`, `icon` | Medium (33 call sites + focus trap already in PROCTAD) |
| `BaseTable` | 27 | `UI/Table` (simple) / `UI/DataTable` (server-driven) | `Table` ≈ drop-in; `DataTable` is a per-page upgrade | Low / optional |
| `BasePagination` | — | `UI/Pagination` | Laravel `links[]` vs prev/next+numbers | Low |
| `EmptyState` | 36 | `UI/EmptyState` | identical props | Low |
| `TextInput` | 37 | `Forms/TextInput` + `FormGroup`/`InputLabel`/`HelperText`/`InputError` | PROCTAD's has label/hint/error built in; keep that API, compose IMIS parts inside. Keep `uppercase` | Medium |
| `SelectInput` | 35 | `Forms/Select` | same composition note; keep option groups | Medium |
| `TextArea` | — | `Forms/Textarea` | | Low |
| `CheckboxInput` | — | `Forms/Checkbox` (+ `CheckboxGroup`, `Radio`, `Switch`) | | Low |
| `FileInput` | — | `Forms/FileInput` (+ `PhotoPicker`, `PhotoCropper`) | keep PROCTAD's image compression | Medium |
| `StatCard`, `StatCounter`, `ProgressRing` | 15 | `UI/StatTile` (+ `useCountUp`), `UI/ProgressBar` | `accent` → `tone` | Low |
| `StepTabs` | — | `UI/Tabs` | `steps` → `tabs` | Low |
| `BaseAccordion` | — | `UI/Collapse` | | Low |
| `DropdownMenu` | — | `UI/Dropdown` | | Low |
| `Tooltip` | — | `UI/Tooltip` | | Low |
| `LoadingSpinner`, `TableSkeleton` | — | `UI/Spinner`, `UI/Skeleton`, `UI/LoadingState`, `UI/BusyRegion` | | Low |
| `BaseAlert`, `ToastContainer` | — | `Feedback/Alert`, toasts in `DialogHost` | | Low |
| `PageHeader`, `DashboardPageHeader`, `SectionHeader`, `SectionTitle`, `Breadcrumbs` | — | `UI/PageHeader` (with breadcrumbs), `Navigation/Breadcrumbs` | consolidate 4 → 1 | Medium |
| `UserAvatar` | — | `UI/UserAvatar` | | Low |
| `AppIcon` (67 icons; 54 used) | all | `UI/Icon` (camelCase set) | **name map** kebab → camel; add PROCTAD-only icons to IMIS's set | Medium |
| `AppFooter`, `NavBar` | — | `Navigation/AppFooter`, `SidebarNav`, `UserMenu`, `NotificationMenu`, `HelpMenu` | | (Phase 3) |
| Errors pages | 2 | `UI/ErrorPage` | | Low |

### 4.2 IMIS has, PROCTAD lacks (to add)

`DataTable` (sort, search, page size, export, sticky header, phone card
layout, selection), `BusyRegion`, `Skeleton`, `Switch`, `Radio`,
`CheckboxGroup`, `PasswordInput` + `PasswordRequirements`, `PhotoCropper`,
`ConfirmDialog` + `useDialog` (promise-based confirms), `SessionTimeoutDialog`,
`ProgressBar` (indeterminate), `OrbitCircles` (decorative), `StatusBadge`,
`useTheme` (light / dark / system), `useBusy`, `useCountUp`.

### 4.3 PROCTAD-only (restyle with tokens, no IMIS counterpart)

`MemberIdCard`, `OepIdCard`, `QrCode`, `FlipCard`, `RatingGrid`,
`FormErrorSummary`, `HeroSection`, `ScannerShell` (offline exam-day scanner),
`ImisSplash` / `AuthSplashOverlay`.

**Print outputs (ID cards, rosters, certificates) are out of scope** — they
must render exactly as today, and IMIS's dark theme is already screen-only.

## 5. Shell and layout

| | IMIS (observed 2026-11-18) | PROCTAD |
|---|---|---|
| Top bar | logo + system name left; centred search (`/` shortcut); help, notifications, user menu right | own top bar in `DashboardLayout` |
| Sidebar | navy, grouped sections with collapsible headers, workspace switch (Admin / HR tabs), on-dark focus ring and scrollbar | own sidebar; has a PROCTAD/member workspace switcher already |
| Page frame | title, breadcrumbs, description; content in bordered cards; filter panel card above tables | `DashboardPageHeader` + stat cards + filter card |
| Footer | copyright · version; user guide, what's new, privacy, about, feedback, account settings | `AppFooter` |
| Error page | large brand-blue code with red accent badge, two actions | own `Errors` pages |
| Splash | full-screen navy with seal, "LOADING" | **already adopted** in PROCTAD |

The 1,015-line `DashboardLayout` splits into IMIS's shape: shell + sidebar nav
(data-driven items) + user menu + notification menu + help menu. Its logic
(role-based navigation, workspace switch, approvals badge, offline banner,
IMIS back-link) is preserved and moved, not rewritten.

## 6. Pages — sweep inventory (Phase 4)

Raw colour classes per area (pages incl. partials):

| Area | Files | Colour classes |
|---|---|---|
| Examinations | 10 | 456 |
| Scanner | 4 | 264 — exam-day critical, offline; treat last and test on a phone |
| Settings | 8 | 247 |
| My (member self-service) | 6 | 164 |
| Members | 5 | 99 |
| Locations, Reports, Evaluations, Trainings, Dashboard | 7 | 308 |
| Auth | 7 | 59 |
| Others (16 areas) | 26 | 377 |
| Public site (root pages: Home, About, Benefits, FAQs…) | 13 | — |
| Components / Layouts | 46 / 4 | 310 / 138 |

## 7. Revised estimate

Phase 4 shrinks because most classes convert mechanically; the rest of the
plan stands.

| Phase | Was | Now | Why |
|---|---|---|---|
| 0 Audit | 1–2 d | done (this document) | visual pass of PROCTAD screens pending — §9 |
| 1 Foundation | 2–3 d | 2–3 d | |
| 2 Component kit | 5–7 d | 5–7 d (+2–3 d if shared package) | |
| 3 Shell | 3–4 d | 3–4 d | |
| 4 Page sweep | 8–12 d | **6–9 d** | ~80 % codemod; review is the work |
| 5 Special surfaces | 3–5 d | 3–5 d | public site + scanner |
| 6 QA | 3–4 d | 3–4 d | both themes |
| **Total** | 25–37 d | **22–32 d** | |

## 8. Risks

1. **Scanner** (offline PWA, exam day): restyle after everything else, test on
   a phone with the network off, never in an exam week.
2. **Print** must not change — guard with `print:` and keep dark theme screen-only.
3. **Contrast**: moving to IMIS's tokens *improves* AA (slate-400 text fails
   today); dark mode needs its own pass on every status colour.
4. **Drift**: a copied kit diverges from IMIS. A shared package avoids it.
5. **Feature tests** do not assert classes (Inertia), so restyling should not
   break the suite; visual regressions need screenshots instead.

## 10. Progress

**Decisions (2026-11-18, owner):** dark mode — adopt; shared kit — yes.
Defaults taken, open to change: gold kept as a PROCTAD extension; Playfair
Display kept for the public site only; public site restyled with the tokens,
layout kept.

**Phase 1 — Foundation: done (2026-11-18).**
- Shared kit `@cscro8/ui` created at `C:\xampp\htdocs\csc-ui` (own git repo):
  `css/tokens.css` (moved verbatim from IMIS) and `js/theme.js`.
- IMIS consumes it (`file:../csc-ui`); its compiled CSS is **byte-identical**
  to before. `useTheme` now comes from the kit (same `imis-theme` key).
- PROCTAD consumes it: kit tokens, dark theme, motion, utilities and base
  layer (focus ring, selection, reduced motion, iOS zoom fix) replace
  PROCTAD's own copies; raw brand/accent palettes kept for the transition;
  gold and Playfair kept as extensions. Theme boot script (CSP nonce) in
  `app.blade.php`; `useTheme` (`proctad-theme`); `<body>` on semantic tokens.
- No theme switch is shown yet: pages still use raw palette classes. It comes
  with the user menu in Phase 3 and opens to everyone after Phase 4.
- Local-only preview: `/dev/design-system` (every token, both themes, motion,
  utilities).
- Visible changes now: IMIS's focus ring and text selection tint; the
  `fade-up`/`scale-in` animations now run IMIS's `rise`/`pop` timing.

**Phase 2 — Component kit: built (2026-11-19); visual pass of signed-in pages pending.**
- IMIS's UI, Forms and Feedback components (44) plus `Breadcrumbs`, `tones.js`
  and their helpers (`useDialog`, `useCountUp`, `text`, `focusTrap`) moved into
  `@cscro8/ui/src` (49 files). A script rewrote IMIS's 1,056 imports to
  `@cscro8/ui/…`; IMIS builds, its CSS is identical rule for rule, and its pages
  were checked in the browser. Kept in IMIS (tied to its branding/session):
  `ErrorPage`, `TransitionSplash`, `SessionTimeoutDialog`.
- Kit fixes on the way: `Pagination`/`DataTable` no longer `@reference` an app
  stylesheet (classes inlined); `tokens.css` declares `@source '../src'`; both
  apps `dedupe` Vue/Inertia and allow `../csc-ui` in the dev server.
- One icon set: `Icon` reads kebab-case (`check-circle`), PROCTAD's 27 extra
  icons were added and 11 same-drawing names aliased (`iconsExtra.js`).
- PROCTAD's components now render the kit or its look, props and slots
  unchanged: BaseButton, IconButton (keeps its visible label on phones),
  BaseBadge (ID-card `xs` unchanged), BaseCard, EmptyState, LoadingSpinner,
  TextInput, SelectInput, TextArea, CheckboxInput, FileInput, BaseModal (keeps
  its 8 widths and phone sheet; navy header bar), BaseAlert, ToastContainer,
  Tooltip, StepTabs, BaseAccordion, BaseTable (`table-card`/`data-table`),
  TableSkeleton, BasePagination, StatCard (count-up), DashboardPageHeader
  (navy title), SectionTitle, DropdownMenu, FormErrorSummary, ProgressRing.
- Deferred to Phase 5 (public site): PageHeader, Breadcrumbs, SectionHeader,
  StatCounter, HeroSection. Phase 3 (shell): NavBar, AppFooter, layouts.
- 734 tests pass; builds clean. Checked in the browser: the design-system
  preview (both themes), registration, and public verification.
- Noted: the public verify page shows "—" for an external member's field
  office; their testing center would say more.

**Phase 3 — Shell: built (2026-11-19); visual pass of signed-in pages pending.**
- Kit: `Layouts/AppShell.vue` (top bar, navy sidebar docked on desktop /
  dialog overlay on phones, skip link, `/` and Ctrl/Cmd+K to search; slots for
  brand, search, actions, sidebar header and footer, notices, overlays,
  footer) and `Components/Navigation/SidebarNav.vue` (IMIS's, with permissions,
  badges, roots, storage key and `local` as props).
- IMIS: `AppShell` is now a wrapper filling the kit shell with IMIS's
  branding, search, menus, notice, footer, dialogs and sidebar rules; its
  separate `SidebarNav` is gone. Checked in the browser: admin (sidebar open,
  area switcher, groups) and portal (sidebar closed, headings, sections).
- PROCTAD: `DashboardLayout` rebuilt on the kit shell (1,015 → 651 lines;
  the role navigation kept verbatim): sections become sidebar groups with
  badges; workspace switch and Sign out at the sidebar's foot; new
  `Components/Shell/` NotificationMenu, UserMenu (theme switch in local
  development only), SignOutDialog (IMIS's), AppFooter. Offline and
  maintenance banners, the assignment prompt, toasts, the sign-out splash and
  the cache purge are kept.
- Change from before: PROCTAD's desktop icon rail is gone — the sidebar is
  shown or hidden, as in IMIS.
- Visual pass done (Dashboard, Members, Approvals, Users, menus, sign-out
  dialog, sidebar collapse). Phone width still to be checked by hand.

**Phase 4 — Page sweep: done (2026-11-19).**
- `scripts/theme-sweep.cjs` rewrote 1,687 raw colour classes in 67 files to
  theme tokens (slate → `text`/`text-muted`/`surface*`/`border*`, brand →
  `link`/`primary`/`info-*`, emerald/amber/rose/accent → `success`/`warning`/
  `danger`). It keeps variants and opacity, skips `print:`, leaves faint white
  on navy and the kit's own `brand`/`accent` alone, and is idempotent.
- Unchanged on purpose: navy hero surfaces and their text (as in IMIS), white
  text on fills; out of scope: public pages and the scanner (Phase 5), ID
  cards, QR codes, the email preview (emails are light).
- Charts (line, bar, status bar) draw with theme variables instead of fixed hex.
- Checked in both themes: Dashboard, Members, Examinations (list, detail,
  roster), Settings, Reports, Trainings, the member workspace (dashboard,
  profile, QR / ID card, certificates) and a form dialog. Light mode is
  unchanged apart from darker form-control borders (`border-strong`, as the
  kit's — meets 3:1) and slate-400 text moving to `text-muted` (now AA).
- The appearance switch stays local-only until Phase 5: a staff member who
  chose dark would otherwise get a half-converted scanner on exam day.

**Phase 5 — Public site and scanner: done (2026-11-19); phone test pending.**
- The sweep now covers the public pages, their components and layout, and the
  scanner (551 more classes, 24 files). Never swept: ID cards, QR code, the
  navy sign-in/out splashes, and `ScanVerdictOverlay`, which is drawn on the
  verdict colour and stays the same in both themes.
- Scanner verdicts (`scanOutcome.js`, by hand): the solid chip and full-screen
  overlay colours are unchanged in both themes; the result card tints move to
  success / info / warning / danger tokens (gradients dropped); `markClass`
  keeps a fixed icon colour for the white badge on the overlay.
- Checked in both themes: Home (hero, sections, stats band), FAQs,
  Qualifications, the 404 page, a member verification page, and the staff
  scanner (idle and an identity result).
- The appearance switch is now in everyone's account menu. Light stays the
  default, so nothing changes for anyone until they choose.
- Still to do by hand: the scanner on a phone (portrait layout, verdict
  overlay, camera) with the network off, outside an exam week.

**Phase 6 — QA: done (2026-11-19) except the phone checks.**
- Token contrast (`node scripts/token-contrast.cjs`): all 28 text / fill /
  control pairs meet AA (4.5:1 text, 3:1 borders and focus ring) in both themes.
- On-page contrast (`scripts/page-contrast.js`, run in the browser with
  transitions off, both themes): 33 signed-in pages and 9 public pages, about
  5,600 text elements. One real failure, fixed: "—" placeholders used
  `text-border-strong` (3.3:1); now `text-text-muted`, and the sweep maps
  slate-300 text there too. Public hero text reads as failures only because
  its navy overlay is a sibling layer; checked by eye. The checker catches a
  planted low-contrast element, so the passes are real.
- Print: the kit's dark overrides are wrapped in `@media not print`, so
  printing always uses the light tokens; `print:` classes were never swept.
- Keyboard: the tab order runs skip link, menu toggle, home, bell, account
  menu, sidebar; every control shows the focus ring; menus open with Enter and
  close with Escape, returning focus; dialogs trap Tab both ways and return
  focus on close. Fixed in the kit: the skip link appeared over the logo
  without padding (Tailwind 4's `not-sr-only` zeroes it); it now slides in
  from above the viewport. IMIS gets the same fix.
- Motion: the kit collapses animations and transitions under
  `prefers-reduced-motion`; count-ups jump to their value.
- Left for a phone: the scanner (above) and the sidebar overlay at phone width.

## 9. Decisions needed before Phase 1

1. **Dark mode** — adopt (IMIS has it; needs the full token sweep) or ship light first?
2. **Shared package** — one UI kit used by both apps (recommended), or copy into PROCTAD?
3. **Gold** — keep as a PROCTAD extension token, or drop to match IMIS?
4. **Playfair Display** — keep for the public site's pull-quotes, or Poppins only like IMIS?
5. **Public site** (Home, About, Benefits, FAQs…) — IMIS has no public marketing
   site; restyle with IMIS tokens but keep its own layout, or redesign?
6. **Visual pass** — the browser extension has permission for `localhost:8000`
   (IMIS) only; grant `localhost:8001` (PROCTAD) to finish the side-by-side
   screenshots of matching screens.
