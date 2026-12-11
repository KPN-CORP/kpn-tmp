<script setup lang="ts">
/**
 * A plan a competency assessment created, in one of two hands:
 *
 *  - **assessor** (`edit_assessment_idp`): the development model and program;
 *  - **employee** (whoever manages the IDP): the target, unit and time frame.
 *
 * The competency and key behavior the assessment set stay fixed. The plan stays
 * approved either way, so saving never touches the employee's own planning
 * approval.
 */
import { computed, watch } from 'vue'
import { useForm } from '@inertiajs/vue3'
import Drawer from '@/Components/Domain/Drawer.vue'
import UnsavedChangesDialog from '@/Components/Domain/UnsavedChangesDialog.vue'
import DateInput from '@/Components/UI/DateInput.vue'
import SearchableSelect from '@/Components/UI/SearchableSelect.vue'
import { uomSelectOptions } from '@/Components/Domain/Idp/uom'
import {
    modelSelectOptions,
    planDetailsComplete,
    planDetailsPayload,
    programSelectOptions,
} from '@/Components/Domain/Idp/assessmentPlanOptions'
import { useLocale } from '@/Composables/useLocale'
import { seedForm, useUnsavedGuard } from '@/Composables/useUnsavedGuard'
import { route } from '@/Config/route'
import type { AssessmentPlanOptions, Plan, UomOption } from '@/types/idp'

const { t, locale } = useLocale()

const props = defineProps<{
    show: boolean
    plan: Plan | null
    options: AssessmentPlanOptions | null
    mode: 'assessor' | 'employee'
    /** The unit catalogue (the employee has no assessor options). */
    units: UomOption[]
    /** The competency's name in the active language. */
    competencyLabel: string
    /** The program's name in the active language. */
    programLabel: string
}>()

const emit = defineEmits<{ (e: 'close'): void }>()

const p = computed(() => t.value.idp.assessmentPlan)

/** The assessor picks the model and program. */
const showProgram = computed(() => props.mode === 'assessor')
/** The target, unit and time frame are the employee's. */
const showTargets = computed(() => props.mode === 'employee')

function blank() {
    return {
        development_model_id: '',
        development_program: '',
        target: '' as string | number,
        uom: '',
        time_frame_start: '',
        time_frame_end: '',
    }
}

const form = useForm(blank())

watch(
    () => props.show,
    (open) => {
        if (!open || !props.plan) return
        seedForm(form, {
            development_model_id: String(props.plan.development_model_id),
            development_program: props.plan.development_program,
            target: props.plan.target ?? '',
            uom: props.plan.uom ?? '',
            time_frame_start: props.plan.time_frame_start?.slice(0, 10) ?? '',
            time_frame_end: props.plan.time_frame_end?.slice(0, 10) ?? '',
        })
    },
)

const modelOptions = computed(() => modelSelectOptions(props.options, locale.value))

// The competency's programs under the chosen model; the stored one stays on
// offer so an unrelated edit never blanks it.
const programOptions = computed(() =>
    programSelectOptions(
        props.options,
        props.plan?.stage.assessment_competency_id,
        Number(form.development_model_id) || null,
        locale.value,
        props.plan?.development_program ?? '',
    ),
)

// A program filed under another model no longer fits once the model changes
// (the stored one stays, as above). Seeding sets both fields in one go and
// keeps the stored program on offer, so opening the drawer never trips this.
watch(
    () => form.development_model_id,
    () => {
        if (form.development_program && !programOptions.value.some((p) => p.value === form.development_program)) {
            form.development_program = ''
        }
    },
)

const unitOptions = computed(() => uomSelectOptions(props.units, locale.value, form.uom))

const complete = computed(() => {
    const data = { ...form.data(), development_model_id: Number(form.development_model_id) || null }
    return props.mode === 'employee'
        ? planDetailsComplete(data, { program: false })
        : planDetailsComplete(data, { targets: false })
})

function close() {
    emit('close')
}

const { confirming, requestClose, discard } = useUnsavedGuard(form, close)

function submit() {
    if (!props.plan) return
    const url = props.mode === 'employee'
        ? route('idp.assessment_plan.details', props.plan.id)
        : route('idp.assessment_plan.update', props.plan.id)
    form.transform((data) => {
        const payload = planDetailsPayload({ ...data, development_model_id: Number(data.development_model_id) || null })
        if (props.mode === 'employee') {
            const { target, uom, time_frame_start, time_frame_end } = payload
            return { target, uom, time_frame_start, time_frame_end }
        }
        return { development_model_id: payload.development_model_id, development_program: payload.development_program }
    }).put(url, {
        preserveScroll: true,
        onSuccess: () => close(),
    })
}

const errors = computed(() => form.errors as Record<string, string>)
</script>

<template>
    <Drawer :show="show" :title="mode === 'employee' ? p.fillTitle : p.editTitle" max-width="max-w-xl" @close="requestClose">
        <form v-if="plan" id="assessment-plan-form" class="space-y-5" @submit.prevent="submit">
            <!-- What the assessment fixed -->
            <div class="rounded-lg border border-violet-200 bg-violet-50/60 px-4 py-3">
                <div class="flex items-center gap-1.5 text-[11px] font-semibold uppercase tracking-wider text-violet-700">
                    <i class="fa-solid fa-clipboard-list" />
                    {{ t.idp.fromAssessment }}
                </div>
                <div class="mt-1 text-sm font-semibold text-slate-800">{{ competencyLabel }}</div>
                <div v-if="plan.key_behavior" class="mt-0.5 text-xs text-slate-600">
                    <i class="fa-solid fa-person-running mr-1 text-[10px] text-slate-400" />{{ plan.key_behavior }}
                </div>
                <div v-if="!showProgram" class="mt-1 text-xs text-slate-600">
                    <i class="fa-solid fa-graduation-cap mr-1 text-[10px] text-slate-400" />{{ programLabel }}
                </div>
                <p class="mt-2 text-[11px] text-slate-500">{{ mode === 'employee' ? p.employeeNote : p.fixedNote }}</p>
            </div>

            <p v-if="errors.plan" class="rounded-md bg-red-50 px-3 py-2 text-xs text-red-700">{{ errors.plan }}</p>

            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div v-if="showProgram" class="sm:col-span-2">
                    <label class="mb-1.5 block text-sm font-medium text-slate-700">
                        {{ t.idp.form.developmentModel }} <span class="text-red-500">*</span>
                    </label>
                    <SearchableSelect v-model="form.development_model_id" :options="modelOptions" :invalid="!!errors.development_model_id" />
                    <p v-if="errors.development_model_id" class="mt-1 text-xs text-red-600">{{ errors.development_model_id }}</p>
                </div>
                <div v-if="showProgram" class="sm:col-span-2">
                    <label class="mb-1.5 block text-sm font-medium text-slate-700">
                        {{ t.idp.form.program }} <span class="text-red-500">*</span>
                    </label>
                    <SearchableSelect v-model="form.development_program" :options="programOptions" :invalid="!!errors.development_program" />
                    <p v-if="errors.development_program" class="mt-1 text-xs text-red-600">{{ errors.development_program }}</p>
                </div>
                <template v-if="showTargets">
                <div>
                    <label class="mb-1.5 block text-sm font-medium text-slate-700">
                        {{ t.idp.form.target }} <span class="text-red-500">*</span>
                    </label>
                    <input
                        v-model="form.target"
                        type="number"
                        min="0"
                        step="any"
                        class="w-full rounded-lg border px-3 py-2 text-sm tabular-nums focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary"
                        :class="errors.target ? 'border-red-500' : 'border-border'"
                        :placeholder="t.idp.form.targetPlaceholder"
                    />
                    <p v-if="errors.target" class="mt-1 text-xs text-red-600">{{ errors.target }}</p>
                </div>
                <div>
                    <label class="mb-1.5 block text-sm font-medium text-slate-700">
                        {{ t.idp.form.uom }} <span class="text-red-500">*</span>
                    </label>
                    <SearchableSelect v-model="form.uom" :options="unitOptions" :invalid="!!errors.uom" />
                    <p v-if="errors.uom" class="mt-1 text-xs text-red-600">{{ errors.uom }}</p>
                </div>
                <div>
                    <label class="mb-1.5 block text-sm font-medium text-slate-700">
                        {{ t.idp.form.start }} <span class="text-red-500">*</span>
                    </label>
                    <DateInput v-model="form.time_frame_start" :invalid="!!errors.time_frame_start" />
                    <p v-if="errors.time_frame_start" class="mt-1 text-xs text-red-600">{{ errors.time_frame_start }}</p>
                </div>
                <div>
                    <label class="mb-1.5 block text-sm font-medium text-slate-700">{{ t.idp.form.end }}</label>
                    <DateInput v-model="form.time_frame_end" :invalid="!!errors.time_frame_end" />
                    <p v-if="errors.time_frame_end" class="mt-1 text-xs text-red-600">{{ errors.time_frame_end }}</p>
                </div>
                </template>
            </div>

            <p class="flex items-start gap-2 rounded-md bg-slate-50 px-3 py-2 text-xs text-slate-500">
                <i class="fa-solid fa-circle-check mt-0.5 text-emerald-500" />
                {{ mode === 'employee' ? p.employeeStaysApproved : p.staysApproved }}
            </p>
        </form>

        <template #footer>
            <button type="button" class="rounded-md border border-border px-4 py-2 text-sm font-medium text-slate-600 hover:bg-slate-50" @click="requestClose">
                {{ t.idp.form.cancel }}
            </button>
            <button
                type="submit"
                form="assessment-plan-form"
                :disabled="form.processing || !complete || !form.isDirty"
                class="rounded-md bg-primary px-4 py-2 text-sm font-semibold text-white hover:bg-primary-hover disabled:opacity-60"
            >
                {{ p.save }}
            </button>
        </template>
    </Drawer>

    <UnsavedChangesDialog :show="confirming" @confirm="discard" @close="confirming = false" />
</template>
