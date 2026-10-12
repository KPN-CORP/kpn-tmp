<?php

namespace Tests\Unit;

use App\Services\Facecard\VerdictRange;
use PHPUnit\Framework\TestCase;

/**
 * The competency-assessment verdict, set per Matrix Grade as two cut-offs
 * (counts of competencies met).
 */
class VerdictRangeTest extends TestCase
{
    /**
     * The suggestion is what every existing grade was backfilled with, so it
     * must reproduce the old proportional rule exactly, for every size.
     */
    public function test_the_suggestion_reproduces_the_old_seven_ninths_rule(): void
    {
        foreach (range(1, 30) as $total) {
            $r = VerdictRange::suggest($total);

            foreach (range(0, $total) as $met) {
                $share = $met / $total + 1e-9;
                $old = $share >= 7 / 9 ? 'recommended' : ($share >= 5 / 9 ? 'needDevelopment' : 'notRecommended');

                $this->assertSame(
                    $old,
                    VerdictRange::verdict($met, $total, $r['recommended_min'], $r['need_development_min']),
                    "{$met} of {$total}",
                );
            }
        }

        $this->assertSame(['recommended_min' => 7, 'need_development_min' => 5], VerdictRange::suggest(9));
    }

    public function test_the_two_cut_offs_split_the_counts_into_three_bands(): void
    {
        // 9 competencies: 0–4 Not Recommended, 5–6 Need Development, 7–9 Recommended.
        $verdicts = array_map(fn ($met) => VerdictRange::verdict($met, 9, 7, 5), range(0, 9));

        $this->assertSame(
            array_merge(array_fill(0, 5, 'notRecommended'), array_fill(0, 2, 'needDevelopment'), array_fill(0, 3, 'recommended')),
            $verdicts,
        );
    }

    public function test_equal_cut_offs_leave_need_development_empty(): void
    {
        $this->assertSame('notRecommended', VerdictRange::verdict(2, 5, 3, 3));
        $this->assertSame('recommended', VerdictRange::verdict(3, 5, 3, 3));
    }

    public function test_missing_cut_offs_fall_back_to_the_suggestion_and_nothing_to_judge_is_null(): void
    {
        $this->assertSame('recommended', VerdictRange::verdict(7, 9, null, null));
        $this->assertSame('needDevelopment', VerdictRange::verdict(5, 9, null, null));
        $this->assertNull(VerdictRange::verdict(0, 0, 1, 1));
    }

    public function test_the_rules_for_valid_cut_offs(): void
    {
        $this->assertSame([], VerdictRange::errors(7, 5, 9));
        $this->assertSame([], VerdictRange::errors(9, 9, 9));
        $this->assertArrayHasKey('recommended_min', VerdictRange::errors(10, 5, 9));
        $this->assertArrayHasKey('need_development_min', VerdictRange::errors(5, 6, 9));
        $this->assertArrayHasKey('recommended_min', VerdictRange::errors(0, 1, 9));
        $this->assertArrayHasKey('need_development_min', VerdictRange::errors(5, 0, 9));
        $this->assertArrayHasKey('recommended_min', VerdictRange::errors(null, 1, 9));
    }
}
