<?php

namespace Tests\Unit;

use App\Services\CorporateScopeService;
use Tests\TestCase;

/**
 * The corporate grade order.
 *
 * This list is not just for display: the development-program form collapses
 * adjacent grades into a range from it. Under a plain string sort the live
 * values come back "10A", "10B", "2A" … "9B", so a mapping covering every grade
 * but the lowest was labelled "Grade Level 10A-9B" — which testing read as
 * "only 9 to 10". Sorted by the number first, the same set reads "2A-10B".
 */
class GradeOrderTest extends TestCase
{
    public function test_the_number_is_compared_as_a_number(): void
    {
        $this->assertSame(
            ['2A', '9B', '10A'],
            CorporateScopeService::sortGrades(['10A', '2A', '9B']),
        );
    }

    public function test_the_live_grade_list_comes_out_in_corporate_order(): void
    {
        // Exactly what the database returns today, in the order it returns it.
        $asStored = [
            '10A', '10B', '2A', '2B', '2C', '2D', '3A', '3B', '4A', '4B',
            '5A', '5B', '6A', '6B', '7A', '7B', '8A', '8B', '9A', '9B',
        ];

        $this->assertSame([
            '2A', '2B', '2C', '2D', '3A', '3B', '4A', '4B', '5A', '5B',
            '6A', '6B', '7A', '7B', '8A', '8B', '9A', '9B', '10A', '10B',
        ], CorporateScopeService::sortGrades($asStored));
    }

    public function test_the_letter_breaks_a_tie_on_the_number(): void
    {
        $this->assertSame(['2A', '2B', '2C', '2D'], CorporateScopeService::sortGrades(['2D', '2B', '2A', '2C']));
    }

    public function test_a_value_outside_the_shape_is_kept_rather_than_dropped(): void
    {
        $sorted = CorporateScopeService::sortGrades(['10A', 'Expat', '2A']);

        $this->assertCount(3, $sorted);
        $this->assertContains('Expat', $sorted);
        $this->assertSame(['2A', '10A'], array_values(array_filter($sorted, fn ($g) => $g !== 'Expat')));
    }

    public function test_an_empty_list_stays_empty(): void
    {
        $this->assertSame([], CorporateScopeService::sortGrades([]));
    }
}
