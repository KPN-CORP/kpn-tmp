<script setup lang="ts">
import { computed } from 'vue'
import { Head, Link } from '@inertiajs/vue3'
import AppLayout from '@/Layouts/AppLayout.vue'
import PageHeader from '@/Components/UI/PageHeader.vue'
import IdpPanel from '@/Components/Domain/IdpPanel.vue'
import DownloadMenu from '@/Components/Domain/Idp/DownloadMenu.vue'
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

const props = defineProps<{
    /** Which list this plan was opened from — decided by its URL. */
    listContext: 'team' | 'all'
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

/** Back to the list this plan was opened from. */
const backHref = computed(() => route(props.listContext === 'all' ? 'idp.all' : 'idp.list'))

/** This page's own URL, so a reload stays on the same screen. */
const pageUrl = computed(() =>
    route(props.listContext === 'all' ? 'idp.all.show' : 'idp.show', props.employee.data.employee_id),
)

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
            :reload-url="pageUrl"
        />
    </AppLayout>
</template>
