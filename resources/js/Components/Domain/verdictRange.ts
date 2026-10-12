/**
 * The competency-assessment verdict, set per Matrix Grade as counts of
 * competencies met. Mirrors App\Services\Facecard\VerdictRange.
 *
 * A grade stores two cut-offs and the three bands follow from them, so they
 * can never leave a gap or overlap:
 *
 *   met <  needDevelopmentMin                       Not Recommended
 *   needDevelopmentMin <= met < recommendedMin      Need Development
 *   met >= recommendedMin                           Recommended
 *
 * Valid when 1 <= needDevelopmentMin <= recommendedMin <= total.
 */

export type Verdict = 'recommended' | 'needDevelopment' | 'notRecommended'

export interface Ranges {
    recommended_min: number
    need_development_min: number
}

/** The cut-offs that reproduce the original rule (≥ 7/9 and ≥ 5/9 met). */
export function suggestRanges(total: number): Ranges {
    if (total <= 0) return { recommended_min: 0, need_development_min: 0 }
    return {
        recommended_min: Math.max(1, Math.ceil((7 * total) / 9)),
        need_development_min: Math.max(1, Math.ceil((5 * total) / 9)),
    }
}

export type RangeProblem = 'atLeastOne' | 'aboveTotal' | 'aboveRecommended'

/** What is wrong with each cut-off for a grade of `total` competencies. */
export function rangeProblems(
    recommendedMin: number | null,
    needDevelopmentMin: number | null,
    total: number,
): { recommended_min?: RangeProblem; need_development_min?: RangeProblem } {
    const problems: { recommended_min?: RangeProblem; need_development_min?: RangeProblem } = {}

    if (recommendedMin === null || recommendedMin < 1) problems.recommended_min = 'atLeastOne'
    else if (recommendedMin > total) problems.recommended_min = 'aboveTotal'

    if (needDevelopmentMin === null || needDevelopmentMin < 1) problems.need_development_min = 'atLeastOne'
    else if (recommendedMin !== null && needDevelopmentMin > recommendedMin) problems.need_development_min = 'aboveRecommended'

    return problems
}

export function verdictFor(met: number, total: number, ranges: Ranges | null): Verdict | null {
    if (total <= 0) return null
    const r = ranges ?? suggestRanges(total)
    if (met >= r.recommended_min) return 'recommended'
    if (met >= r.need_development_min) return 'needDevelopment'
    return 'notRecommended'
}

export interface Band {
    key: Verdict
    from: number
    to: number
}

/**
 * The three bands, Recommended first, each as an inclusive `from…to` count of
 * competencies met. A band whose `from` is past its `to` is empty (equal
 * cut-offs leave Need Development with nothing).
 */
export function bands(ranges: Ranges, total: number): Band[] {
    return [
        { key: 'recommended', from: ranges.recommended_min, to: total },
        { key: 'needDevelopment', from: ranges.need_development_min, to: ranges.recommended_min - 1 },
        { key: 'notRecommended', from: 0, to: ranges.need_development_min - 1 },
    ]
}

/** "5–6 met" / "7 met" / "—", from the three locale templates. */
export function bandText(
    band: Band,
    labels: { bandRange: string; bandSingle: string; bandEmpty: string },
): string {
    if (band.from > band.to) return labels.bandEmpty
    if (band.from === band.to) return labels.bandSingle.replace('{n}', String(band.from))
    return labels.bandRange.replace('{from}', String(band.from)).replace('{to}', String(band.to))
}

export const VERDICT_TONE: Record<Verdict, string> = {
    recommended: 'bg-emerald-100 text-emerald-800',
    needDevelopment: 'bg-amber-100 text-amber-800',
    notRecommended: 'bg-red-100 text-red-700',
}

/** The solid colour of a band in the range bar. */
export const VERDICT_BAR: Record<Verdict, string> = {
    recommended: 'bg-emerald-400',
    needDevelopment: 'bg-amber-400',
    notRecommended: 'bg-red-400',
}
