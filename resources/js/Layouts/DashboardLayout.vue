<script setup>
import { computed, ref, watch } from 'vue';
import { Link, router, usePage } from '@inertiajs/vue3';
import KitAppShell from '@cscro8/ui/Layouts/AppShell.vue';
import Icon from '@cscro8/ui/Components/UI/Icon.vue';
import AuthSplashOverlay from '@/Components/AuthSplashOverlay.vue';
import BaseButton from '@/Components/BaseButton.vue';
import BaseModal from '@/Components/BaseModal.vue';
import ToastContainer from '@/Components/ToastContainer.vue';
import AppFooter from '@/Components/Shell/AppFooter.vue';
import NotificationMenu from '@/Components/Shell/NotificationMenu.vue';
import SignOutDialog from '@/Components/Shell/SignOutDialog.vue';
import UserMenu from '@/Components/Shell/UserMenu.vue';
import { useOnline } from '@/Composables/useOnline';
import { useToasts } from '@/Composables/useToasts';

/**
 * PROCTAD's signed-in frame: the shared AppShell (@cscro8/ui) — the same top
 * bar, navy sidebar, overlay on phones and footer as IMIS — filled with
 * PROCTAD's own parts: the role-based navigation and its badges, the
 * notification bell, the account menu, the staff/member workspace switch,
 * the offline and maintenance banners, the unanswered-assignment prompt and
 * sign-out. The sidebar starts open on desktop and remembers the choice.
 */
const page = usePage();
const user = computed(() => page.props.auth.user);
const { push: pushToast } = useToasts();
watch(() => page.props.flash, (flash) => {
    if (flash?.success) pushToast('success', flash.success);
    if (flash?.error) pushToast('error', flash.error);
}, { immediate: true });
const notifications = computed(() => page.props.notifications ?? { unread_count: 0, items: [] });

/*
 * Deployments the member hasn't answered yet.
 *
 * A prompt rather than a toast: the emailed confirmation link expires after
 * seven days and cannot be resent by the member, so someone who missed the
 * email has no reason to open "My Assignments" and no way back in once it
 * lapses. That is worth interrupting for; a toast is gone in seconds and a
 * banner is scrolled past. Dismissal is keyed to *which* assignments are
 * outstanding, so answering one — or being deployed to another — brings it
 * back, while an ordinary reload does not.
 */
const pendingAssignments = computed(() => page.props.pendingAssignments ?? { count: 0, signature: '', soonest: null });
const PROMPT_DISMISSED_KEY = 'assignment_prompt_dismissed';
const dismissedPromptSignature = ref(sessionStorage.getItem(PROMPT_DISMISSED_KEY) ?? '');
const showAssignmentPrompt = computed(() => pendingAssignments.value.count > 0
    && pendingAssignments.value.signature !== dismissedPromptSignature.value
    // Already looking at the page the prompt would send them to.
    && !page.url.startsWith('/my/assignments'));
const dismissAssignmentPrompt = () => {
    dismissedPromptSignature.value = pendingAssignments.value.signature;
    sessionStorage.setItem(PROMPT_DISMISSED_KEY, dismissedPromptSignature.value);
};
const respondToAssignments = () => {
    dismissAssignmentPrompt();
    router.visit('/my/assignments');
};

/**
 * Sidebar counters, keyed by a nav item's `badge` field. Server-scoped to what
 * the user may actually act on (Certificate::scopePendingApprovalFor), so the
 * number always matches what the linked page will list.
 */
const badgeCounts = computed(() => ({
    pendingApprovals: page.props.pendingApprovalCount ?? 0,
    pendingAssignments: pendingAssignments.value.count,
}));
/** What a badge counts, for screen readers. */
const BADGE_NOUNS = {
    pendingApprovals: 'certificates awaiting your approval',
    pendingAssignments: 'assignments awaiting your confirmation',
};

const maintenanceMode = computed(() => page.props.maintenanceMode ?? false);

// App-wide connectivity signal for the offline banner.
const { online } = useOnline();

/*
 * Resolved server-side (HandleInertiaRequests) rather than hardcoded here, so a
 * role renamed at Administration → Roles shows its new name in the sidebar too.
 * The fallbacks cover the brief window before the shared prop arrives.
 */
const roleLabels = computed(() => page.props.roleLabels ?? {});

const navByRole = {
    member: [
        {
            section: 'Overview',
            items: [
                { label: 'Dashboard', icon: 'home', href: '/dashboard' },
            ],
        },
        {
            section: 'Profile',
            items: [
                { label: 'My Profile', icon: 'user-circle', href: '/my/profile' },
                { label: 'My QR Code', icon: 'qr-code', href: '/my/qr-code' },
            ],
        },
        {
            section: 'Records',
            items: [
                { label: 'My Assignments', icon: 'calendar', href: '/my/assignments', badge: 'pendingAssignments' },
                { label: 'Service History', icon: 'clock', href: '/my/service-history' },
                { label: 'Certificates', icon: 'document-check', href: '/my/certificates' },
                { label: 'Trainings', icon: 'academic-cap', href: '/my/trainings' },
                // Public route by design — it must work on exam day without a
                // login — but it renders inside this layout for signed-in
                // members, so it belongs in their navigation like anything else.
                { label: 'Evaluation', icon: 'clipboard-check', href: '/evaluation' },
            ],
        },
    ],
    fo_admin: [
        {
            section: 'Overview',
            items: [
                { label: 'Dashboard', icon: 'home', href: '/dashboard' },
            ],
        },
        // Sections are ordered to follow the examination lifecycle: set up who
        // and where first (Registry, Locations), run the exam (Examinations),
        // act on exam day (QR Scanner), then review after (Reports). Set-once
        // Configuration and Monitoring sit at the bottom.
        {
            section: 'Registry',
            items: [
                { label: 'PROCTAD Members', icon: 'users', href: '/members' },
                { label: 'Other Examination Personnel', icon: 'user-group', href: '/other-examination-personnel' },
                { label: 'Blacklisted Test Admins', icon: 'exclamation-triangle', href: '/blacklists' },
            ],
        },
        {
            section: 'Locations',
            items: [
                { label: 'Locations', icon: 'map-pin', href: '/locations' },
            ],
        },
        {
            section: 'Examinations',
            items: [
                { label: 'Examinations', icon: 'calendar', href: '/examinations' },
                { label: 'Certificates', icon: 'paper-airplane', href: '/certificates' },
                { label: 'Trainings', icon: 'academic-cap', href: '/trainings' },
            ],
        },
        {
            section: 'Tools',
            items: [
                { label: 'QR Scanner', icon: 'qr-code', href: '/scanner' },
            ],
        },
        {
            section: 'Reports',
            items: [
                { label: 'Reports & Statistics', icon: 'chart-bar', href: '/reports' },
                { label: 'Evaluation Monitoring', icon: 'clipboard-check', href: '/evaluation-monitoring' },
                { label: 'Service History', icon: 'clock', href: '/service-history' },
            ],
        },
        {
            section: 'Configuration',
            items: [
                { label: 'Signatories', icon: 'identification', href: '/signatories' },
            ],
        },
        {
            section: 'Monitoring',
            items: [
                { label: 'Audit Trail', icon: 'eye', href: '/audit-logs' },
            ],
        },
    ],
    field_director: [
        {
            section: 'Overview',
            items: [
                { label: 'Dashboard', icon: 'home', href: '/dashboard' },
            ],
        },
        {
            section: 'Approvals',
            items: [
                { label: 'Pending Approvals', icon: 'clipboard-check', href: '/approvals', badge: 'pendingApprovals' },
            ],
        },
        // Field Directors run their Field Office's operations as well as
        // approving, so this mirrors fo_admin's menu (including its lifecycle
        // ordering) plus Approvals and the Audit Trail.
        {
            section: 'Registry',
            items: [
                { label: 'PROCTAD Members', icon: 'users', href: '/members' },
                { label: 'Other Examination Personnel', icon: 'user-group', href: '/other-examination-personnel' },
                { label: 'Blacklisted Test Admins', icon: 'exclamation-triangle', href: '/blacklists' },
            ],
        },
        {
            section: 'Locations',
            items: [
                { label: 'Locations', icon: 'map-pin', href: '/locations' },
            ],
        },
        {
            section: 'Examinations',
            items: [
                { label: 'Examinations', icon: 'calendar', href: '/examinations' },
                { label: 'Certificates', icon: 'paper-airplane', href: '/certificates' },
                { label: 'Trainings', icon: 'academic-cap', href: '/trainings' },
            ],
        },
        {
            section: 'Tools',
            items: [
                { label: 'QR Scanner', icon: 'qr-code', href: '/scanner' },
            ],
        },
        {
            section: 'Reports',
            items: [
                { label: 'Reports & Statistics', icon: 'chart-bar', href: '/reports' },
                { label: 'Evaluation Monitoring', icon: 'clipboard-check', href: '/evaluation-monitoring' },
                { label: 'Service History', icon: 'clock', href: '/service-history' },
            ],
        },
        {
            section: 'Configuration',
            items: [
                { label: 'Signatories', icon: 'identification', href: '/signatories' },
            ],
        },
        {
            section: 'Monitoring',
            items: [
                { label: 'Audit Trail', icon: 'eye', href: '/audit-logs' },
            ],
        },
    ],
    // Both regional directors get the same console — they differ only in which
    // REC seat they hold, which is an examination concern, not a navigation one.
    // Aliased to director_iii below.
    director_iv: [
        {
            section: 'Overview',
            items: [
                { label: 'Dashboard', icon: 'home', href: '/dashboard' },
            ],
        },
        {
            section: 'Approvals',
            items: [
                { label: 'Appreciation Approvals', icon: 'clipboard-check', href: '/approvals', badge: 'pendingApprovals' },
            ],
        },
        {
            section: 'Reports',
            items: [
                { label: 'Reports & Statistics', icon: 'chart-bar', href: '/reports' },
                { label: 'Evaluation Monitoring', icon: 'clipboard-check', href: '/evaluation-monitoring' },
                { label: 'Service History', icon: 'clock', href: '/service-history' },
            ],
        },
        {
            section: 'Monitoring',
            items: [
                { label: 'Audit Trail', icon: 'eye', href: '/audit-logs' },
            ],
        },
    ],
    esd_admin: [
        {
            section: 'Overview',
            items: [
                { label: 'Dashboard', icon: 'home', href: '/dashboard' },
            ],
        },
        {
            section: 'Approvals',
            items: [
                { label: 'Approvals', icon: 'clipboard-check', href: '/approvals', badge: 'pendingApprovals' },
            ],
        },
        // Same lifecycle ordering as fo_admin: who and where first, then the
        // exam, exam-day tools, review, set-once Configuration, and finally the
        // system-level Administration section.
        {
            section: 'Registry',
            items: [
                { label: 'PROCTAD Registry', icon: 'users', href: '/members' },
                { label: 'Other Examination Personnel', icon: 'user-group', href: '/other-examination-personnel' },
                { label: 'Blacklisted Test Admins', icon: 'exclamation-triangle', href: '/blacklists' },
            ],
        },
        {
            section: 'Locations',
            items: [
                { label: 'Locations', icon: 'map-pin', href: '/locations' },
            ],
        },
        {
            section: 'Examinations',
            items: [
                { label: 'Examinations', icon: 'calendar', href: '/examinations' },
                { label: 'Certificates', icon: 'document-check', href: '/certificates' },
                { label: 'Exam Types', icon: 'clipboard-check', href: '/exam-types' },
                { label: 'Trainings', icon: 'academic-cap', href: '/trainings' },
            ],
        },
        {
            section: 'Tools',
            items: [
                { label: 'QR Scanner', icon: 'qr-code', href: '/scanner' },
            ],
        },
        {
            section: 'Reports',
            items: [
                { label: 'Reports & Statistics', icon: 'chart-bar', href: '/reports' },
                { label: 'Evaluation Monitoring', icon: 'clipboard-check', href: '/evaluation-monitoring' },
                { label: 'Service History', icon: 'clock', href: '/service-history' },
            ],
        },
        {
            section: 'Configuration',
            items: [
                { label: 'Signatories', icon: 'identification', href: '/signatories' },
                { label: 'Letterheads', icon: 'document-text', href: '/letterheads' },
                { label: 'Designations', icon: 'briefcase', href: '/designations' },
            ],
        },
        {
            section: 'Administration',
            items: [
                { label: 'User Accounts', icon: 'user-group', href: '/users' },
                { label: 'Role Permissions', icon: 'lock-closed', href: '/role-permissions' },
                { label: 'System Settings', icon: 'cog-6-tooth', href: '/settings' },
                { label: 'Email Templates', icon: 'envelope', href: '/email-templates' },
            ],
        },
    ],
};

navByRole.director_iii = navByRole.director_iv;

navByRole.super_admin = [
    {
        section: 'Overview',
        items: [
            { label: 'Dashboard', icon: 'home', href: '/dashboard' },
        ],
    },
    {
        section: 'Approvals',
        items: [
            { label: 'Approvals', icon: 'clipboard-check', href: '/approvals', badge: 'pendingApprovals' },
        ],
    },
    {
        section: 'Registry',
        items: [
            { label: 'PROCTAD Registry', icon: 'users', href: '/members' },
            { label: 'Other Examination Personnel', icon: 'user-group', href: '/other-examination-personnel' },
            { label: 'Blacklisted Test Admins', icon: 'exclamation-triangle', href: '/blacklists' },
        ],
    },
    {
        section: 'Examinations',
        items: [
            { label: 'Examinations', icon: 'calendar', href: '/examinations' },
            { label: 'Certificates', icon: 'document-check', href: '/certificates' },
            { label: 'Exam Types', icon: 'clipboard-check', href: '/exam-types' },
            { label: 'Trainings', icon: 'academic-cap', href: '/trainings' },
        ],
    },
    {
        section: 'Locations',
        items: [
            { label: 'Locations', icon: 'map-pin', href: '/locations' },
        ],
    },
    {
        section: 'Configuration',
        items: [
            { label: 'Signatories', icon: 'identification', href: '/signatories' },
            { label: 'Letterheads', icon: 'document-text', href: '/letterheads' },
            { label: 'Designations', icon: 'briefcase', href: '/designations' },
        ],
    },
    {
        section: 'Tools',
        items: [
            { label: 'QR Scanner', icon: 'qr-code', href: '/scanner' },
        ],
    },
    {
        section: 'Reports',
        items: [
            { label: 'Reports & Statistics', icon: 'chart-bar', href: '/reports' },
            { label: 'Evaluation Monitoring', icon: 'clipboard-check', href: '/evaluation-monitoring' },
            { label: 'Service History', icon: 'clock', href: '/service-history' },
            { label: 'Duplicate Members', icon: 'user-group', href: '/reports/duplicate-members' },
        ],
    },
    {
        section: 'Monitoring',
        items: [
            { label: 'Audit Logs', icon: 'eye', href: '/audit-logs' },
        ],
    },
    {
        section: 'Administration',
        items: [
            { label: 'User Accounts', icon: 'user-group', href: '/users' },
            // Renaming roles is Super Admin only, so it is absent from the ESD
            // Admin sidebar above.
            { label: 'Roles', icon: 'identification', href: '/roles' },
            { label: 'Role Permissions', icon: 'lock-closed', href: '/role-permissions' },
            { label: 'System Settings', icon: 'cog-6-tooth', href: '/settings' },
            { label: 'Email Templates', icon: 'envelope', href: '/email-templates' },
        ],
    },
];

/*
 * Dual-role staff (a Field Office Staff who also proctors, a Director who
 * chairs the REC) hold one account with two hats. `workspace` says which is on;
 * it changes navigation and the dashboard only — every page behind these links
 * is still gated on the real role server-side. See App\Support\Workspace.
 */
const workspace = computed(() => page.props.workspace ?? 'staff');
const inMemberWorkspace = computed(() => workspace.value === 'member');
const canSwitchWorkspace = computed(() => page.props.canSwitchWorkspace ?? false);

/**
 * The role's sections as the shared sidebar's groups (headings over links).
 * "Coming soon" placeholders (href '#') are dropped so the sidebar never
 * renders a dead link; a section left empty goes with them.
 */
const navItems = computed(() => {
    const sections = inMemberWorkspace.value
        ? navByRole.member
        : navByRole[user.value?.role] ?? navByRole.member;

    return sections
        .map((section) => ({
            group: section.section,
            items: section.items
                .filter((item) => item.href !== '#')
                .map((item) => (item.badge ? { ...item, badgeLabel: BADGE_NOUNS[item.badge] } : item)),
        }))
        .filter((group) => group.items.length);
});

// In the member workspace a staff user is acting as a PROCTAD member, so the
// header must say so — otherwise "Super Administrator" sits above a member-only
// sidebar and reads as a bug.
const roleLabel = computed(() => (inMemberWorkspace.value
    ? roleLabels.value.member ?? 'PROCTAD Member'
    : roleLabels.value[user.value?.role] ?? 'User'));

const switchWorkspace = (target) => {
    router.post('/workspace', { workspace: target });
};

const confirmingLogout = ref(false);
const loggingOut = ref(false);
const showSignOutSplash = ref(false);
const logout = () => {
    loggingOut.value = true;
    showSignOutSplash.value = true;
    router.post('/logout', {}, {
        onSuccess: () => {
            // Exam-day phones are shared, and the service worker on an older
            // build cached the scanner page HTML — which carries whoever was
            // last scanned. Signing out is the point at which that has to go.
            navigator.serviceWorker?.controller?.postMessage('purge-caches');
        },
        onError: () => { showSignOutSplash.value = false; },
        onFinish: () => {
            loggingOut.value = false;
            confirmingLogout.value = false;
        },
    });
};

// The sidebar foot's controls, on the navy surface.
const sidebarButton = 'flex w-full items-center gap-3 rounded-md px-3 py-2 text-left text-sm font-medium text-white/80 transition-colors duration-150 ease-standard hover:bg-white/10 hover:text-white focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring-on-dark';
</script>

<template>
    <KitAppShell
        :nav-items="navItems"
        storage-key="proctad.sidebar-open"
        default-open
        :nav="{ badges: badgeCounts, roots: ['/dashboard'], storageKey: 'proctad.nav-open' }"
    >
        <template #brand>
            <img :src="'/images/brand/proctad-logo.png'" alt="ProCTAD" class="h-9 w-9 object-contain">
            <span class="hidden flex-col sm:flex">
                <span class="text-lg font-semibold leading-tight text-link">ProCTAD</span>
                <span class="text-2xs leading-tight text-text-muted">Professionalized Corps of Test Administrators</span>
            </span>
        </template>

        <template #actions>
            <!--
                Which hat is on — shown only to a dual-role user in the member
                workspace; the staff console is the default, so labelling that
                too would be noise on every other page.
            -->
            <button
                v-if="canSwitchWorkspace && inMemberWorkspace"
                type="button"
                class="mr-1 hidden items-center gap-1.5 rounded-full bg-info-bg py-1 pl-2.5 pr-2 text-xs font-semibold text-link ring-1 ring-inset ring-info-border transition-colors hover:bg-info-bg/70 focus:outline-none focus-visible:ring-2 focus-visible:ring-focus-ring sm:flex"
                title="Return to the staff console"
                @click="switchWorkspace('staff')"
            >
                <Icon name="identification" size="xs" />
                PROCTAD view
                <Icon name="close" size="xs" />
            </button>
            <NotificationMenu :notifications="notifications" />
            <UserMenu
                v-if="user"
                :user="user"
                :role-label="roleLabel"
                :can-switch-workspace="canSwitchWorkspace"
                :in-member-workspace="inMemberWorkspace"
                :imis-url="page.props.auth?.imis_url ?? null"
                @switch-workspace="switchWorkspace"
                @sign-out="confirmingLogout = true"
            />
        </template>

        <!--
            Switching hats is a frequent move for dual-role staff, so it sits at
            the foot of the sidebar beside signing out, not only in the account
            menu. Only staff who hold an accreditation see it.
        -->
        <template #sidebar-footer="{ close }">
            <button
                v-if="canSwitchWorkspace"
                type="button"
                :class="sidebarButton"
                @click="close(); switchWorkspace(inMemberWorkspace ? 'staff' : 'member')"
            >
                <Icon :name="inMemberWorkspace ? 'building-office' : 'identification'" size="sm" />
                {{ inMemberWorkspace ? 'Back to staff console' : 'Switch to my PROCTAD' }}
            </button>
            <button type="button" :class="sidebarButton" @click="close(); confirmingLogout = true">
                <Icon name="logout" size="sm" />
                Sign out
            </button>
        </template>

        <template #notice>
            <!-- Field offices work over venue wifi and mobile data; a clear,
                 persistent notice beats a silent failure when a save won't go
                 through. -->
            <div
                v-if="!online"
                class="border-b border-border bg-text px-4 py-2.5 text-surface sm:px-6 print:hidden"
                role="status"
                aria-live="polite"
            >
                <div class="flex items-center gap-2 text-sm">
                    <Icon name="exclamation-triangle" size="sm" class="shrink-0 text-warning-fg" />
                    <p class="min-w-0">
                        <span class="font-semibold">You're offline.</span>
                        Changes may not save until your connection returns. Attendance scans are held on your device and sync automatically.
                    </p>
                </div>
            </div>

            <!-- Staff browse normally while the public site is closed, so this
                 is the only thing stopping it being left on by accident. -->
            <div v-if="maintenanceMode" role="status" class="border-b border-warning-border bg-warning-bg px-4 py-2.5 sm:px-6 print:hidden">
                <div class="flex items-center gap-2 text-sm text-text">
                    <Icon name="exclamation-triangle" size="sm" class="shrink-0 text-warning-fg" />
                    <p class="min-w-0">
                        <span class="font-semibold">Maintenance mode is on.</span>
                        Visitors to the public website see a maintenance notice.
                        <Link href="/settings" class="font-semibold text-link underline">Turn it off</Link>
                    </p>
                </div>
            </div>
        </template>

        <template #overlays>
            <SignOutDialog
                v-if="user"
                :open="confirmingLogout"
                :user="user"
                :role-label="roleLabel"
                :loading="loggingOut"
                @close="confirmingLogout = false"
                @confirm="logout"
            />

            <AuthSplashOverlay :visible="showSignOutSplash" title="Signing Out" subtitle="See you next time!" note="Redirecting to the sign-in page…" />

            <!-- Unanswered deployment(s) — see the note on showAssignmentPrompt. -->
            <BaseModal
                :show="showAssignmentPrompt"
                max-width="sm"
                title="Please confirm your assignment"
                @close="dismissAssignmentPrompt"
            >
                <div class="text-center">
                    <span class="mx-auto flex h-12 w-12 animate-pop items-center justify-center rounded-full bg-warning-bg text-warning-fg ring-8 ring-warning-bg/50 motion-reduce:animate-none">
                        <Icon name="calendar" size="lg" />
                    </span>
                    <p class="mt-4 text-sm text-text-muted">
                        You have
                        <strong class="text-text">{{ pendingAssignments.count }}</strong>
                        {{ pendingAssignments.count === 1 ? 'assignment' : 'assignments' }}
                        awaiting your response.
                    </p>
                    <div v-if="pendingAssignments.soonest" class="mt-4 rounded-md border border-warning-border bg-warning-bg px-3 py-2.5 text-left">
                        <p class="text-sm font-semibold text-text">{{ pendingAssignments.soonest.exam_title }}</p>
                        <p class="mt-0.5 text-xs text-text-muted">{{ pendingAssignments.soonest.exam_date }}</p>
                        <p class="mt-0.5 text-xs text-text-muted">As {{ pendingAssignments.soonest.role_label }}</p>
                    </div>
                    <p class="mt-4 text-xs text-text-muted">
                        Your Field Office cannot finalise room staffing until you confirm or decline.
                    </p>
                </div>
                <template #footer>
                    <BaseButton class="flex-1" variant="outline" size="sm" @click="dismissAssignmentPrompt">Later</BaseButton>
                    <BaseButton class="flex-1" variant="primary" size="sm" @click="respondToAssignments">
                        Review now
                    </BaseButton>
                </template>
            </BaseModal>

            <ToastContainer />
        </template>

        <template #footer>
            <AppFooter class="print:hidden" :imis-url="page.props.auth?.imis_url ?? null" />
        </template>

        <div class="mx-auto w-full max-w-screen-2xl">
            <slot />
        </div>
    </KitAppShell>
</template>
