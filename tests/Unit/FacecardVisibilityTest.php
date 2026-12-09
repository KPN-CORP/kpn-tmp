<?php

namespace Tests\Unit;

use App\Services\FacecardVisibility;
use PHPUnit\Framework\TestCase;

/**
 * Data Access roles set the default facecard items; a role the user is a
 * member of overrides them once it ticks any item.
 */
class FacecardVisibilityTest extends TestCase
{
    private const DEFAULT = ['ic_view_facecard', 'view_formal_education', 'view_work_experience'];

    private function visible(array $own, array $data = self::DEFAULT): array
    {
        return array_keys(array_filter(FacecardVisibility::resolve($own, $data)));
    }

    public function test_no_own_role_follows_the_data_access_default(): void
    {
        $this->assertSame(['formal_education', 'work_experience'], $this->visible([]));
    }

    public function test_a_role_ticking_no_item_leaves_the_default_alone(): void
    {
        $this->assertSame(
            ['formal_education', 'work_experience'],
            $this->visible(['view_import_center', 'manage_competency']),
        );
    }

    public function test_a_role_ticking_an_item_replaces_the_default(): void
    {
        // The role allows work experience only: formal education, which the
        // default shows, is withheld.
        $this->assertSame(['work_experience'], $this->visible(['view_work_experience']));
    }

    public function test_a_role_can_grant_beyond_the_default(): void
    {
        $this->assertSame(
            ['critical_position', 'formal_education'],
            $this->visible(['view_formal_education', 'view_critical_position']),
        );
    }

    public function test_an_input_permission_alone_does_not_take_over(): void
    {
        // Editing implies reading that field, but does not make the role the
        // one deciding every other item.
        $this->assertSame(
            ['proposed_grade', 'priority_dev', 'formal_education', 'work_experience'],
            array_values(array_intersect(
                ['proposed_grade', 'priority_dev', 'formal_education', 'work_experience'],
                $this->visible(['input_competency_assessment']),
            )),
        );
        $this->assertNotContains('nine_box', $this->visible(['input_competency_assessment']));
    }
}
