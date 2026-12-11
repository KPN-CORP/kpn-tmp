/**
 * How one competency's level reached reads against its target:
 *
 *  - **strength** — above the target;
 *  - **meet** — exactly on it;
 *  - **development** — below it (an Area of Development, which gets an IDP plan).
 *
 * Strength and meet both count as "met" for the verdict; only the label differs.
 */
export type ScoreStatus = 'strength' | 'meet' | 'development'

export function scoreStatus(achieved: number, target: number): ScoreStatus {
    if (achieved > target) return 'strength'
    return achieved === target ? 'meet' : 'development'
}

/** The status's label — the three locale keys both screens read. */
export function scoreStatusLabel(
    status: ScoreStatus,
    t: { strength: string; meet: string; areaOfDevelopment: string },
): string {
    return status === 'strength' ? t.strength : status === 'meet' ? t.meet : t.areaOfDevelopment
}

/** Chip colours + icon per status, shared by the read-out and the scoring form. */
export const SCORE_STATUS_STYLE: Record<ScoreStatus, { chip: string; icon: string }> = {
    strength: { chip: 'bg-emerald-100 text-emerald-700', icon: 'fa-solid fa-star' },
    meet: { chip: 'bg-sky-100 text-sky-700', icon: 'fa-solid fa-check' },
    development: { chip: 'bg-amber-100 text-amber-700', icon: 'fa-solid fa-arrow-trend-up' },
}
