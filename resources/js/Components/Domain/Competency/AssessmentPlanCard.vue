<script setup lang="ts">
/**
 * One Area of Development in the assessment form's plans step: how it is
 * planned (with / without key behavior, or removed when re-planning), which of
 * the target level's key behaviors, and the shared plan details. All state and
 * rules live in `useAssessmentPlans`; this is its view of one competency.
 */
import { computed } from 'vue'
import DateInput from '@/Components/UI/DateInput.vue'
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
    /** The level reached, as the scoring step labels it. */
    reachedLabel: string
}>()

const { t } = useLocale()
const { localName } = useCompetencyLabels()

const {
    cards,
    openCard,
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
    unitOptions,
    setModel,
    applyToOthers,
    cancelReplan,
    planComplete,
    planCount,
    firstIncomplete,
    toggleCard,
    finishCard,
    planError,
} = props.plans

const plan = computed(() => props.plans.draft(props.row))
const isOpen = computed(() => openCard.value === props.row.competencyId)

// The collapsed card's one-line summary.
const modelLabel = computed(() => modelOptions.value.find((m) => m.value === String(plan.value.development_model_id))?.label ?? '')
const programLabel = computed(
    () => programOptions(props.row).find((p) => p.value === plan.value.development_program)?.label ?? plan.value.development_program,
)
const unitLabel = computed(() => unitOptions(props.row).find((u) => u.value === plan.value.uom)?.label ?? '')
</script>

<template>
    <div
        class="overflow-hidden rounded-lg border transition"
        :class="isOpen ? 'border-primary/40 shadow-sm' : 'border-border'"
    >
        <!-- Card header: what it is, how far along -->
        <button
            type="button"
            class="flex w-full items-center gap-3 px-3.5 py-3 text-left hover:bg-slate-50"
            @click="toggleCard(row)"
        >
            <span
                class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full text-xs"
                :class="planComplete(row) ? 'bg-emerald-500 text-white' : 'bg-amber-100 text-amber-700'"
            >
                <i :class="planComplete(row) ? 'fa-solid fa-check' : 'fa-solid fa-arrow-trend-up'" />
            </span>
            <div class="min-w-0 flex-1">
                <div class="flex min-w-0 items-center gap-2 text-sm font-semibold text-slate-800">
                    <span v-if="row.competency?.code" class="shrink-0 rounded bg-indigo-50 px-1.5 py-0.5 font-mono text-[11px] font-semibold text-indigo-700">{{ row.competency.code }}</span>
                    <span class="truncate">{{ row.competency ? localName(row.competency) : `#${row.competencyId}` }}</span>
                </div>
                <div class="text-[11px] text-slate-500">
                    {{ t.competency.plan.reachedTarget.replace('{reached}', reachedLabel).replace('{target}', targetLabel) }}
                </div>
                <div
                    v-if="!isOpen && planComplete(row)"
                    class="mt-1 truncate text-xs text-slate-600"
                >
                    <template v-if="plan.mode === 'remove'">{{ t.competency.plan.willRemoveHint }}</template>
                    <template v-else>{{ programLabel }} · {{ modelLabel }} · {{ plan.target }} {{ unitLabel }}</template>
                </div>
            </div>
            <span
                v-if="plan.replan"
                class="shrink-0 rounded-full bg-sky-50 px-2 py-0.5 text-[11px] font-semibold text-sky-700"
            >
                <i class="fa-solid fa-pen text-[9px]" /> {{ t.competency.plan.editing }}
            </span>
            <span
                class="shrink-0 rounded-full px-2 py-0.5 text-[11px] font-semibold"
                :class="!planComplete(row)
                    ? 'bg-slate-100 text-slate-500'
                    : plan.mode === 'remove' ? 'bg-red-50 text-red-600' : 'bg-violet-50 text-violet-700'"
            >
                {{ !planComplete(row)
                    ? t.competency.plan.incomplete
                    : plan.mode === 'remove'
                        ? t.competency.plan.willRemove.replace('{n}', String(plannedCount(row) - lockedCount(row)))
                        : t.competency.plan.willCreate.replace('{n}', String(planCount(row))) }}
            </span>
            <i class="fa-solid fa-chevron-down text-xs text-slate-400 transition" :class="{ 'rotate-180': isOpen }" />
        </button>

        <!-- Card body -->
        <div v-if="isOpen" class="space-y-4 border-t border-border/60 bg-slate-50/40 px-3.5 py-4">
            <p v-if="lockedCount(row)" class="flex items-start gap-2 rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800">
                <i class="fa-solid fa-lock mt-0.5" />
                {{ t.competency.plan.lockedPlans.replace('{n}', String(lockedCount(row))) }}
            </p>
            <!-- How it is planned -->
            <div>
                <div class="mb-1.5 text-xs font-semibold text-slate-600">{{ t.competency.plan.howTitle }}</div>
                <div class="grid grid-cols-1 gap-2" :class="modeOptions(row).length === 3 ? 'sm:grid-cols-3' : 'sm:grid-cols-2'">
                    <button
                        v-for="opt in modeOptions(row)"
                        :key="opt"
                        type="button"
                        :disabled="modeDisabled(row, opt)"
                        class="flex items-start gap-2.5 rounded-lg border bg-white px-3 py-2.5 text-left transition disabled:cursor-not-allowed disabled:opacity-50"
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
                                <template v-else-if="behaviorOptions(row).length">{{ t.competency.plan.withHint.replace('{level}', targetLabel) }}</template>
                                <template v-else>{{ t.competency.plan.noBehaviors.replace('{level}', targetLabel) }}</template>
                            </span>
                        </span>
                    </button>
                </div>
                <p v-if="planError(row, 'mode')" class="mt-1 text-xs text-red-600">{{ planError(row, 'mode') }}</p>
            </div>

            <!-- The target level's key behaviors: one plan each -->
            <div v-if="plan.mode === 'with'">
                <div class="mb-1.5 flex items-center justify-between text-xs">
                    <span class="font-semibold text-slate-600">
                        {{ t.competency.plan.pickBehaviors.replace('{level}', targetLabel) }}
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
                <p v-if="planError(row, 'key_behavior_ids')" class="mt-1 text-xs text-red-600">{{ planError(row, 'key_behavior_ids') }}</p>
            </div>

            <!-- The plan details, shared by every plan of this competency -->
            <div v-if="plan.mode && plan.mode !== 'remove'" class="space-y-3 rounded-lg border border-border bg-white p-3">
                <div class="text-xs font-semibold text-slate-600">{{ t.competency.plan.detailsTitle }}</div>
                <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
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
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">
                            {{ t.idp.form.target }} <span class="text-red-500">*</span>
                        </label>
                        <input
                            v-model="plan.target"
                            type="number"
                            min="0"
                            step="any"
                            class="w-full rounded-lg border px-3 py-2 text-sm tabular-nums focus:border-primary focus:outline-none focus:ring-1 focus:ring-primary"
                            :class="planError(row, 'target') ? 'border-red-500' : 'border-border'"
                            :placeholder="t.idp.form.targetPlaceholder"
                        />
                        <p v-if="planError(row, 'target')" class="mt-1 text-xs text-red-600">{{ planError(row, 'target') }}</p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">
                            {{ t.idp.form.uom }} <span class="text-red-500">*</span>
                        </label>
                        <SearchableSelect
                            v-model="plan.uom"
                            :options="unitOptions(row)"
                            :invalid="!!planError(row, 'uom')"
                        />
                        <p v-if="planError(row, 'uom')" class="mt-1 text-xs text-red-600">{{ planError(row, 'uom') }}</p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">
                            {{ t.idp.form.start }} <span class="text-red-500">*</span>
                        </label>
                        <DateInput v-model="plan.time_frame_start" :invalid="!!planError(row, 'time_frame_start')" />
                        <p v-if="planError(row, 'time_frame_start')" class="mt-1 text-xs text-red-600">{{ planError(row, 'time_frame_start') }}</p>
                    </div>
                    <div>
                        <label class="mb-1 block text-xs font-medium text-slate-600">
                            {{ t.idp.form.end }} <span class="font-normal text-slate-400">{{ t.competency.plan.optional }}</span>
                        </label>
                        <DateInput v-model="plan.time_frame_end" :invalid="!!planError(row, 'time_frame_end')" />
                        <p v-if="planError(row, 'time_frame_end')" class="mt-1 text-xs text-red-600">{{ planError(row, 'time_frame_end') }}</p>
                    </div>
                </div>
            </div>

            <!-- Card actions -->
            <div v-if="plan.mode || plan.replan" class="flex flex-wrap items-center justify-between gap-2">
                <button
                    v-if="plan.replan"
                    type="button"
                    class="inline-flex items-center gap-1.5 text-xs font-medium text-slate-500 hover:text-slate-700"
                    @click="cancelReplan(row)"
                >
                    <i class="fa-solid fa-rotate-left" />
                    {{ t.competency.plan.cancelEdit }}
                </button>
                <button
                    v-if="cards.length > 1 && plan.mode !== 'remove'"
                    type="button"
                    class="inline-flex items-center gap-1.5 text-xs font-medium text-primary hover:underline disabled:cursor-not-allowed disabled:text-slate-400 disabled:no-underline"
                    :disabled="!plan.development_model_id"
                    @click="applyToOthers(row)"
                >
                    <i class="fa-regular fa-copy" />
                    {{ t.competency.plan.applyToOthers }}
                </button>
                <span v-if="appliedFrom === row.competencyId" class="text-xs text-emerald-600">
                    <i class="fa-solid fa-check" /> {{ t.competency.plan.applied }}
                </span>
                <button
                    type="button"
                    class="ml-auto inline-flex items-center gap-1.5 rounded-md bg-primary px-3 py-1.5 text-xs font-semibold text-white hover:bg-primary-hover disabled:opacity-50"
                    :disabled="!planComplete(row)"
                    @click="finishCard(row)"
                >
                    {{ firstIncomplete(row.competencyId) ? t.competency.plan.doneNext : t.competency.plan.done }}
                    <i class="fa-solid fa-arrow-right text-[10px]" />
                </button>
            </div>
        </div>
    </div>
</template>
