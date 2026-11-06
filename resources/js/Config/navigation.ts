import type { LocaleMessages } from '@/Config/locales'
import { route } from '@/Config/route'

/**
 * The sidebar menu, described as plain data. Labels and section headings are
 * locale keys (resolved in `useNavigation`), not literal strings, so the menu
 * translates for free. `permission`, when set, gates the item against the
 * user's shared permissions — leave it off for always-visible items.
 *
 * An item may either link somewhere (`href`) or act as a collapsible parent
 * that groups `children`. A parent shows in the menu when at least one of its
 * children survives the permission filter.
 *
 * `badge` names a shared Inertia prop holding a count; the sidebar shows it as
 * a pill, and hides it when the count is zero.
 *
 * `requires` gates an item on something that is not a permission — a fact about
 * the signed-in user that the server shares as a flag.
 */

/** Shared boolean flags a nav item may be gated on. */
export type NavFlag = 'hasTeam' | 'hasEmployee'

/** Shared Inertia props a nav item may draw its badge count from. */
export type NavBadge = 'pendingApprovals'

export interface NavChild {
    label: keyof LocaleMessages['nav']
    href: string
    permission?: string
    /** Hidden unless this shared flag is true. */
    requires?: NavFlag
    /** Also active on the pages beneath `href` (see the sidebar's isChildActive). */
    matchPrefix?: boolean
}

export interface NavItem {
    section: keyof LocaleMessages['nav']
    label: keyof LocaleMessages['nav']
    icon: string
    href?: string
    permission?: string
    requires?: NavFlag
    badge?: NavBadge
    children?: NavChild[]
}

export const navigation: NavItem[] = [
    // --- Main ---
    // Dashboard is temporarily hidden from the menu (signing in lands on the
    // Task Box — see App\Support\Landing).
    // {
    //     section: 'main',
    //     label: 'dashboard',
    //     icon: 'fa-solid fa-gauge-high',
    //     href: '/dashboard',
    // },
    {
        section: 'main',
        label: 'approvals',
        icon: 'fa-solid fa-circle-check',
        href: route('approvals.inbox'),
        // How many IDP items are awaiting this user's decision.
        badge: 'pendingApprovals',
    },
    {
        // Split by whose plan it is: the user's own, and their team's.
        section: 'main',
        label: 'idp',
        icon: 'fa-solid fa-seedling',
        children: [
            { label: 'idpMine', href: route('idp.mine'), requires: 'hasEmployee' },
            // One team member's plan (`/idp/{id}`) belongs to this item too.
            // Only for someone who actually has subordinates — an employee with
            // no team would reach an empty list.
            { label: 'idpTeam', href: route('idp.list'), matchPrefix: true, requires: 'hasTeam' },
        ],
    },
    {
        // Same split as the development plan: their own, and their team's.
        section: 'main',
        label: 'facecard',
        icon: 'fa-solid fa-id-card',
        children: [
            { label: 'facecardMine', href: route('facecard.mine'), requires: 'hasEmployee' },
            // One team member's profile (`/employee/{id}`) belongs to this item
            // too. Hidden for someone with no subordinates — they would reach
            // an empty list.
            { label: 'facecardTeam', href: route('facecard.list'), requires: 'hasTeam' },
        ],
    },

    // --- Administration ---
    // Everyone's data, as opposed to the My Account section's own-and-team
    // view. Both still run through EmployeeScopeService, so a business-unit
    // admin sees their unit rather than the company.
    {
        section: 'administration',
        label: 'allIdp',
        icon: 'fa-solid fa-list-ul',
        href: route('idp.all'),
        permission: 'view_all_idp',
    },
    {
        section: 'administration',
        label: 'allFacecard',
        icon: 'fa-solid fa-address-book',
        href: route('facecard.all'),
        permission: 'view_all_facecard',
    },
    {
        section: 'administration',
        label: 'masterData',
        icon: 'fa-solid fa-database',
        children: [
            {
                label: 'masterDataCompetencyType',
                href: route('master_data.competency_type'),
                permission: 'manage_competency_type',
            },
            {
                label: 'masterDataCompetency',
                href: route('master_data.competency'),
                permission: 'manage_competency',
            },
            {
                label: 'masterDataMasterImplementation',
                href: route('master_data.master_implementation'),
                permission: 'manage_master_implementation',
            },
        ],
    },
    {
        section: 'administration',
        label: 'idpSetting',
        icon: 'fa-solid fa-sliders',
        children: [
            {
                label: 'idpSettingDevelopmentModel',
                href: route('idp.setting.development_model'),
                permission: 'manage_development_model',
            },
            {
                label: 'idpSettingMasterTraining',
                href: route('idp.setting.master_training'),
                permission: 'manage_master_training',
            },
            {
                label: 'idpSettingMasterData',
                href: route('idp.setting.master_development'),
                permission: 'manage_master_development',
            },
            {
                label: 'idpSettingReviewTools',
                href: route('idp.setting.review_tools'),
                permission: 'manage_review_tools',
            },
        ],
    },
    {
        section: 'administration',
        label: 'facecardSetting',
        icon: 'fa-solid fa-id-card-clip',
        children: [
            {
                label: 'facecardSettingMatrixGrade',
                href: route('facecard_setting.matrix_grade'),
                permission: 'manage_matrix_grade',
            },
        ],
    },
    {
        section: 'administration',
        label: 'importCenter',
        icon: 'fa-solid fa-file-import',
        href: route('import.index'),
        permission: 'view_import_center',
    },
    {
        section: 'administration',
        label: 'report',
        icon: 'fa-solid fa-chart-column',
        href: route('report.show'),
        permission: 'view_report_menu',
    },
    {
        section: 'administration',
        label: 'approvalSetting',
        icon: 'fa-solid fa-list-check',
        href: route('approval.setting.index'),
        permission: 'view_approval_setting',
    },
    {
        section: 'administration',
        label: 'roles',
        icon: 'fa-solid fa-user-shield',
        href: route('roles.index'),
        permission: 'view_admin_setting',
    },
    {
        section: 'administration',
        label: 'userGuide',
        icon: 'fa-solid fa-book-open',
        href: route('user_guide.index'),
    },
]
