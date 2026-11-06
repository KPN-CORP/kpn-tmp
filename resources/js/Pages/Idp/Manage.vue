<script setup lang="ts">
import { computed } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AppLayout from '@/Layouts/AppLayout.vue'
import PageHeader from '@/Components/UI/PageHeader.vue'
import IdpPanel from '@/Components/Domain/IdpPanel.vue'
import DownloadMenu from '@/Components/Domain/Idp/DownloadMenu.vue'
import { usePermission } from '@/Composables/usePermission'
import { useLocale } from '@/Composables/useLocale'
import { route } from '@/Config/route'
import type {
    AssessmentPlanOptions,
    DevelopmentModelView,
    IdpOptions,
    PlanningState,
    ProgramOption,
    StageProgress,
} from '@/types/idp'

const { t } = useLocale()

/**
 * Back to whichever list they came from. An admin reaching this page from
 * Administration > Development Plan should not be dropped on their own
 * (possibly empty) team list.
 */
const { can } = usePermission()
const backHref = computed(() => (can('view_all_idp') ? route('idp.all') : route('idp.list')))

const props = defineProps<{
    employee: { data: { employee_id: string; fullname: string; designation_name: string | null } }
    developmentModels: DevelopmentModelView[]
    options: IdpOptions
    competencyMap: Record<string, ProgramOption[]>
    planning: PlanningState
    progress: StageProgress
    idpAssessmentOptions?: AssessmentPlanOptions | null
    /**
     * False when the viewer is here only as an approver on this employee's
     * chain: they may decide, not edit, upload or submit.
     */
    canManage?: boolean
}>()

const emp = props.employee.data
</script>

<template>
    <Head :title="`${t.idp.manage} — ${emp.fullname}`" />

    <AppLayout>
        <PageHeader :title="t.idp.manageTitle">
            <template #actions>
                <DownloadMenu :employee-id="emp.employee_id" />
                <Link
                    :href="backHref"
                    class="inline-flex items-center gap-2 rounded-lg border border-border bg-white px-4 py-2 text-sm font-semibold text-slate-600 shadow-sm transition hover:bg-slate-50"
                >
                    <i class="fa-solid fa-arrow-left text-xs" />
                    {{ t.idp.backToList }}
                </Link>
            </template>
        </PageHeader>

        <IdpPanel
            sticky-header
            :can-edit="canManage !== false"
            :employee="emp"
            :development-models="developmentModels"
            :options="options"
            :competency-map="competencyMap"
            :planning="planning"
            :progress="progress"
            :assessment-options="idpAssessmentOptions"
            :reload-url="route('idp.show', emp.employee_id)"
        />
    </AppLayout>
</template>
