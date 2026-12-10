<script setup lang="ts">
/**
 * The development plan of one Area of Development, shown right under its score
 * row in the assessment form and saved with the assessment. A new plan always
 * names the key behaviors of the target level it develops (one plan each); the
 * assessor picks the development model and program, and the employee sets the
 * target and time frame on their IDP. When re-planning, the plans can also be
 * removed once the competency is met. All state and rules live in
 * `useAssessmentPlans`; this is its view of one competency.
 */
import { computed } from 'vue'
import SearchableSelect from '@/Components/UI/SearchableSelect.vue'
import { useLocale } from '@/Composables/useLocale'
import { useCompetencyLabels } from '@/Components/Domain/Competency/useCompetencyLabels'
import type { AssessmentPlans } from '@/Components/Domain/Competency/useAssessmentPlans'
import type { FormRow } from '@/Components/Domain/Competency/types'

const props = defineProps<{
    row: FormRow
    plans: AssessmentPlans
    /** "Proficiency Level - 3": the level the plan works towards. */
    targetLabel: string
}>()

const { t } = useLocale()
const { localName } = useCompetencyLabels()

const {
    cards,
    appliedFrom,
    modelOptions,
    plannedCount,
    lockedCount,
    lockedBehaviorIds,
    behaviorOptions,
    modeOptions,
    modeDisabled,
    setMode,
    toggleBehavior,
    toggleAllBehaviors,
    programOptions,
    setModel,
    applyToOthers,
    cancelReplan,
    planComplete,
    planCount,
    planError,
} = props.plans

const plan = computed(() => props.plans.draft(props.row))

const competencyName = computed(() => (props.row.competency ? localName(props.row.competency) : `#${props.row.competencyId}`))
</script>

<template>
    <div
        class="space-y-3 rounded-lg border bg-white p-3"
        :class="planComplete(row) ? 'border-violet-200' : 'border-amber-300'"
    >
        <!-- What it is, how far along -->
        <div class="flex flex-wrap items-center gap-2">
            <i class="fa-solid fa-route text-xs text-violet-500" />
            <span class="text-xs font-semibold text-slate-700">
                {{ t.competency.plan.planTitle.replace('{name}', competencyName) }}
            </span>
            <span class="text-[11px] text-slate-400">· {{ t.competency.plan.planSavedNote }}</span>
            <span
                class="ml-auto rounded-full px-2 py-0.5 text-[11px] font-semibold"
                :class="!planComplete(row)
                    ? 'bg-amber-100 text-amber-700'
                    : plan.mode === 'remove' ? 'bg-red-50 text-red-600' : 'bg-violet-50 text-violet-700'"
            >
                {{ !planComplete(row)
                    ? t.competency.plan.incomplete
                    : plan.mode === 'remove'
                        ? t.competency.plan.willRemove.replace('{n}', String(plannedCount(row) - lockedCount(row)))
                        : t.competency.plan.willCreate.replace('{n}', String(planCount(row))) }}
            </span>
        </div>

        <!-- Editing plans the assessment already made: say so, and offer the way out -->
        <div
            v-if="plan.replan"
            class="flex flex-wrap items-center gap-2 rounded-md border border-sky-200 bg-sky-50 px-3 py-2"
        >
            <i class="fa-solid fa-pen-to-square text-sky-600" />
            <span class="text-xs font-semibold text-sky-800">{{ t.competency.plan.editing }}</span>
            <button
                type="button"
                class="ml-auto inline-flex items-center gap-1.5 rounded-md border border-red-200 bg-white px-2.5 py-1 text-xs font-semibold text-red-600 shadow-sm transition hover:border-red-300 hover:bg-red-50"
                :title="t.competency.plan.cancelEditHint"
                @click="cancelReplan(row)"
            >
                <i class="fa-solid fa-xmark" />
                {{ t.competency.plan.cancelEdit }}
            </button>
        </div>

        <p v-if="lockedCount(row)" class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
            <i class="fa-solid fa-lock mt-0.5" />
            {{ t.competency.plan.lockedPlans.replace('{n}', String(lockedCount(row))) }}
        </p>

        <!-- Only when re-planning is there more than one way to go -->
        <div v-if="modeOptions(row).length > 1">
            <div class="grid grid-cols-1 gap-2" :class="modeOptions(row).length === 3 ? 'sm:grid-cols-3' : 'sm:grid-cols-2'">
                <button
                    v-for="opt in modeOptions(row)"
                    :key="opt"
                    type="button"
                    :disabled="modeDisabled(row, opt)"
                    class="flex items-start gap-2.5 rounded-lg border bg-white px-3 py-2 text-left transition disabled:cursor-not-allowed disabled:opacity-50"
                    :class="plan.mode === opt ? 'border-primary ring-1 ring-primary' : 'border-border hover:border-slate-300'"
                    @click="setMode(row, opt)"
                >
                    <span
                        class="mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded-full border-2"
                        :class="plan.mode === opt ? 'border-primary' : 'border-slate-300'"
                    >
                        <span v-if="plan.mode === opt" class="h-2 w-2 rounded-full bg-primary" />
                    </span>
                    <span>
                        <span class="block text-sm font-medium" :class="opt === 'remove' ? 'text-red-600' : 'text-slate-800'">
                            {{ opt === 'with' ? t.competency.plan.with : opt === 'remove' ? t.competency.plan.remove : t.competency.plan.without }}
                        </span>
                        <span class="block text-[11px] text-slate-500">
                            <template v-if="opt === 'remove'">{{ t.competency.plan.removeHint }}</template>
                            <template v-else-if="opt === 'without'">{{ t.competency.plan.withoutHint }}</template>
                            <template v-else>{{ t.competency.plan.withHint.replace('{level}', targetLabel) }}</template>
                        </span>
                    </span>
                </button>
            </div>
            <p v-if="planError(row, 'mode')" class="mt-1 text-xs text-red-600">{{ planError(row, 'mode') }}</p>
        </div>
        <p v-else-if="planError(row, 'mode')" class="text-xs text-red-600">{{ planError(row, 'mode') }}</p>

        <!-- The target level's key behaviors: one plan each -->
        <div v-if="plan.mode === 'with'">
            <p
                v-if="!behaviorOptions(row).length"
                class="rounded-md border border-dashed border-amber-300 bg-amber-50 px-3 py-2 text-xs text-amber-700"
            >
                {{ t.competency.plan.noBehaviors.replace('{level}', targetLabel) }}
            </p>
            <template v-else>
                <div class="mb-1.5 flex items-center justify-between text-xs">
                    <span class="font-semibold text-slate-600">
                        {{ t.competency.plan.pickBehaviors.replace('{level}', targetLabel) }} <span class="text-red-500">*</span>
                        <span class="ml-1 font-normal text-slate-400">
                            {{ t.competency.plan.selectedOf.replace('{n}', String(plan.key_behavior_ids.length)).replace('{total}', String(behaviorOptions(row).length)) }}
                        </span>
                    </span>
                    <button type="button" class="font-medium text-primary hover:underline" @click="toggleAllBehaviors(row)">
                        {{ plan.key_behavior_ids.length === behaviorOptions(row).length ? t.competency.plan.clearAll : t.competency.plan.selectAll }}
                    </button>
                </div>
                <div class="space-y-1.5">
                    <button
                        v-for="b in behaviorOptions(row)"
                        :key="b.id"
                        type="button"
                        :title="lockedBehaviorIds(row).includes(b.id) ? t.competency.plan.lockedBehavior : undefined"
                        class="flex w-full items-start gap-2.5 rounded-md border bg-white px-3 py-2 text-left text-sm transition"
                        :class="plan.key_behavior_ids.includes(b.id) ? 'border-primary/50 bg-primary/5 text-slate-800' : 'border-border text-slate-600 hover:border-slate-300'"
                        @click="toggleBehavior(row, b.id)"
                    >
                        <span
                            class="mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded border"
                            :class="plan.key_behavior_ids.includes(b.id) ? 'border-primary bg-primary text-white' : 'border-slate-300'"
                        >
                            <i v-if="plan.key_behavior_ids.includes(b.id)" class="fa-solid fa-check text-[9px]" />
                        </span>
                        <span class="flex-1">{{ localName(b) }}</span>
                        <i v-if="lockedBehaviorIds(row).includes(b.id)" class="fa-solid fa-lock mt-0.5 text-[11px] text-amber-600" />
                    </button>
                </div>
            </template>
            <p v-if="planError(row, 'key_behavior_ids')" class="mt-1 text-xs text-red-600">{{ planError(row, 'key_behavior_ids') }}</p>
        </div>

        <!-- Model + program, shared by every plan of this competency -->
        <div v-if="plan.mode && plan.mode !== 'remove'" class="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div>
                <label class="mb-1 block text-xs font-medium text-slate-600">
                    {{ t.idp.form.developmentModel }} <span class="text-red-500">*</span>
                </label>
                <SearchableSelect
                    :model-value="plan.development_model_id ? String(plan.development_model_id) : ''"
                    :options="modelOptions"
                    :invalid="!!planError(row, 'development_model_id')"
                    @update:model-value="setModel(row, $event)"
                />
                <p v-if="planError(row, 'development_model_id')" class="mt-1 text-xs text-red-600">{{ planError(row, 'development_model_id') }}</p>
            </div>
            <div>
                <label class="mb-1 block text-xs font-medium text-slate-600">
                    {{ t.idp.form.program }} <span class="text-red-500">*</span>
                </label>
                <SearchableSelect
                    v-if="plan.development_model_id"
                    v-model="plan.development_program"
                    :options="programOptions(row)"
                    :invalid="!!planError(row, 'development_program')"
                />
                <p v-else class="rounded-md border border-dashed border-border px-3 py-2 text-xs text-slate-400">
                    {{ t.competency.plan.pickModelFirst }}
                </p>
                <p v-if="planError(row, 'development_program')" class="mt-1 text-xs text-red-600">{{ planError(row, 'development_program') }}</p>
                <p v-else-if="plan.development_model_id && !programOptions(row).length" class="mt-1 text-xs text-amber-700">
                    {{ t.competency.plan.noPrograms }}
                </p>
            </div>
        </div>

        <!-- Footer: who sets the rest, and the shortcuts -->
        <div v-if="plan.mode !== 'remove'" class="flex flex-wrap items-center gap-x-4 gap-y-1.5 text-xs">
            <span class="flex items-start gap-1.5 text-[11px] text-slate-500">
                <i class="fa-solid fa-user-pen mt-0.5 text-slate-400" />
                {{ t.competency.plan.employeeSetsTargets }}
            </span>
            <button
                v-if="cards.length > 1"
                type="button"
                class="ml-auto inline-flex items-center gap-1.5 font-medium text-primary hover:underline disabled:cursor-not-allowed disabled:text-slate-400 disabled:no-underline"
                :disabled="!plan.development_model_id"
                @click="applyToOthers(row)"
            >
                <i class="fa-regular fa-copy" />
                {{ appliedFrom === row.competencyId ? t.competency.plan.applied : t.competency.plan.applyToOthers }}
            </button>
        </div>
    </div>
</template>
