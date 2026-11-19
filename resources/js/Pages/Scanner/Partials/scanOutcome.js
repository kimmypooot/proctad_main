/**
 * The verdict of a scan, and how it is dressed.
 *
 * Shared by the two surfaces that announce it — ScanResultHero at the top of
 * the page, and ScanVerdictOverlay across the viewfinder — because they are the
 * same answer to the same question, and an operator who learns "amber means
 * wrong venue" from one must not meet a different amber in the other.
 */

/** @returns {string} one of the keys of SCAN_STATES */
export const outcomeOf = ({ notFound, outOfReach, attendance, result, oepResult }) => {
    // Ahead of not_found: the code did match somebody, just not somebody this
    // link may record. Telling the two apart is the whole point of the state.
    if (outOfReach) return 'out_of_reach';
    if (notFound) return 'not_found';
    if (attendance?.outcome) return attendance.outcome;
    if (result || oepResult) return 'identity';

    return 'idle';
};

/**
 * Colour carries the verdict before any text is read, so each state gets a
 * distinct hue rather than a shade of the same one. Paired with an icon and
 * wording — colour alone would fail anyone with a colour-vision deficiency,
 * and these are read fast in bad lighting.
 *
 * The solid fills (chip, overlay) are signals with white text and stay the
 * same in both themes; the result card tints follow the theme tokens.
 * `iconClass` colours the icon on the (themed) result card; `markClass` the
 * same icon on the white badge over the verdict overlay, which never changes.
 */
export const SCAN_STATES = {
    confirmed: {
        ring: 'border-success-border bg-success-bg',
        chip: 'bg-emerald-600 text-white',
        overlay: 'bg-emerald-600/95',
        icon: 'check-circle',
        iconClass: 'text-success-fg',
        markClass: 'text-emerald-600',
        heading: 'Attendance recorded',
    },
    already_confirmed: {
        ring: 'border-info-border bg-info-bg',
        chip: 'bg-sky-600 text-white',
        overlay: 'bg-sky-600/95',
        icon: 'check-badge',
        iconClass: 'text-sky-500',
        markClass: 'text-sky-600',
        heading: 'Already checked in',
    },
    venue_required: {
        ring: 'border-warning-border bg-warning-bg',
        chip: 'bg-amber-500 text-white',
        overlay: 'bg-amber-600/95',
        icon: 'exclamation-triangle',
        iconClass: 'text-warning-fg',
        markClass: 'text-amber-600',
        heading: 'Venue needed',
    },
    wrong_venue: {
        ring: 'border-warning-border bg-warning-bg',
        chip: 'bg-amber-500 text-white',
        overlay: 'bg-amber-600/95',
        icon: 'exclamation-triangle',
        iconClass: 'text-warning-fg',
        markClass: 'text-amber-600',
        heading: 'Wrong venue',
    },
    not_assigned: {
        ring: 'border-warning-border bg-warning-bg',
        chip: 'bg-amber-500 text-white',
        overlay: 'bg-amber-600/95',
        icon: 'exclamation-triangle',
        iconClass: 'text-warning-fg',
        markClass: 'text-amber-600',
        heading: 'Not on this roster',
    },
    // Amber, with the other "this scanner cannot do that" states, rather than
    // red: nothing is wrong with the person or the code, only with the pairing
    // of the two to this link.
    out_of_reach: {
        ring: 'border-warning-border bg-warning-bg',
        chip: 'bg-amber-500 text-white',
        overlay: 'bg-amber-600/95',
        icon: 'exclamation-triangle',
        iconClass: 'text-warning-fg',
        markClass: 'text-amber-600',
        heading: 'Outside this scanner',
    },
    members_only: {
        ring: 'border-warning-border bg-warning-bg',
        chip: 'bg-amber-500 text-white',
        overlay: 'bg-amber-600/95',
        icon: 'exclamation-triangle',
        iconClass: 'text-warning-fg',
        markClass: 'text-amber-600',
        heading: 'Members only',
    },
    not_found: {
        ring: 'border-danger-border bg-danger-bg',
        chip: 'bg-accent-600 text-white',
        overlay: 'bg-accent-600/95',
        icon: 'x-circle',
        iconClass: 'text-danger-fg',
        markClass: 'text-accent-600',
        heading: 'No record found',
    },
    identity: {
        ring: 'border-info-border bg-info-bg',
        chip: 'bg-brand-600 text-white',
        overlay: 'bg-brand-700/95',
        icon: 'identification',
        iconClass: 'text-link',
        markClass: 'text-brand-600',
        heading: 'Identity verified',
    },
    idle: {
        ring: 'border-dashed border-border-strong bg-surface',
        chip: 'bg-border text-text-muted',
        overlay: 'bg-slate-800/95',
        icon: 'qr-code',
        iconClass: 'text-text-muted',
        markClass: 'text-slate-400',
        heading: 'Ready to scan',
    },
};

export const scanState = (outcome) => SCAN_STATES[outcome] ?? SCAN_STATES.idle;
