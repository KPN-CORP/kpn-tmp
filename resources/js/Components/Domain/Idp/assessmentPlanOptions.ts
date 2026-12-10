/**
 * The pickers of an assessment-created plan, shared by the assessment form's
 * plan cards and the IDP page's edit drawer so both offer the same choices and
 * call a plan complete by the same rule.
 */
import type { Locale } from '@/Composables/useLocale'
import type { PlanDetails } from '@/Components/Domain/Competency/types'
import type { AssessmentPlanOptions } from '@/types/idp'

interface SelectOption {
    value: string
    label: string
    description?: string
}

/** The active cycle's development models, with their weighting. */
export function modelSelectOptions(options: AssessmentPlanOptions | null | undefined, locale: Locale): SelectOption[] {
    return (options?.models ?? []).map((m) => ({
        value: String(m.id),
        label: (locale === 'id' ? m.name_id : m.name_en) || m.name,
        description: `${m.percentage}%`,
    }))
}

/**
 * A competency's programs under one development model (a program filed under
 * no model is global). `keep` stays on offer even when it no longer fits, so
 * editing an unrelated field never blanks what a plan already stores.
 */
export function programSelectOptions(
    options: AssessmentPlanOptions | null | undefined,
    competencyId: number | null | undefined,
    modelId: number | null,
    locale: Locale,
    keep = '',
): SelectOption[] {
    const list = (competencyId ? options?.programs[String(competencyId)] : null) ?? []
    const offered = list
        .filter((p) => p.model_id == null || p.model_id === modelId)
        .map((p) => ({ value: p.value, label: ((locale === 'id' ? p.value_id : p.value_en) || p.value) as string }))

    if (keep && !offered.some((p) => p.value === keep)) offered.unshift({ value: keep, label: keep })

    return offered
}

/**
 * Every required field filled, and the time frame the right way round. A plan
 * without key behavior leaves the targets to the employee (`targets: false`);
 * the employee in turn never sets the program (`program: false`).
 */
export function planDetailsComplete(
    plan: PlanDetails,
    { program = true, targets = true }: { program?: boolean; targets?: boolean } = {},
): boolean {
    if (program && (!plan.development_model_id || !plan.development_program)) return false
    if (!targets) return true
    if (plan.time_frame_end && plan.time_frame_start && plan.time_frame_end < plan.time_frame_start) return false
    const target = String(plan.target ?? '').trim()
    return target !== '' && Number(target) >= 0 && !!plan.uom && !!plan.time_frame_start
}

/** The details as the server reads them: numbers as numbers, blanks as null. */
export function planDetailsPayload<T extends PlanDetails>(plan: T): T {
    const target = String(plan.target ?? '').trim()
    return {
        ...plan,
        target: target === '' ? null : Number(target),
        time_frame_end: plan.time_frame_end || null,
    } as T
}
