<?php

namespace Tests\Unit;

use App\Models\Project;
use App\Models\Property;
use App\Services\Listing\ListingService;
use PHPUnit\Framework\TestCase;

/**
 * Saving a listing must never write its title over its project's name (ListingService::propertyNameOnUpdate).
 */
class PropertyNameOnUpdateTest extends TestCase
{
    private function service(): ListingService
    {
        return (new \ReflectionClass(ListingService::class))->newInstanceWithoutConstructor();
    }

    private function projectProperty(): Property
    {
        $property = (new Property)->forceFill(['id' => 1, 'name' => 'City Suites Ultima', 'project_id' => 889, 'is_project' => true]);
        $property->setRelation('project', (new Project)->forceFill(['id' => 889, 'name' => 'City Suites Ultima']));

        return $property;
    }

    public function test_a_project_listing_saved_without_its_project_keeps_the_linked_projects_name(): void
    {
        $title = 'For Rent: City Suites Ultima Studio in Santa Cruz, Cebu City';
        $this->assertSame('City Suites Ultima', $this->service()->propertyNameOnUpdate($this->projectProperty(), null, true, ['name' => $title]));
    }

    public function test_a_project_listing_saved_with_a_project_takes_that_projects_name(): void
    {
        $other = (new Project)->forceFill(['id' => 5, 'name' => 'Apple One Banawa Heights']);
        $this->assertSame('Apple One Banawa Heights', $this->service()->propertyNameOnUpdate($this->projectProperty(), $other, true, ['name' => 'A title']));
    }

    public function test_an_ordinary_listing_still_takes_its_own_name(): void
    {
        $property = (new Property)->forceFill(['id' => 2, 'name' => 'Old title', 'project_id' => null, 'is_project' => false]);
        $this->assertSame('New title', $this->service()->propertyNameOnUpdate($property, null, false, ['name' => 'New title']));
    }

    public function test_a_project_listing_with_no_project_at_all_keeps_its_name(): void
    {
        $property = (new Property)->forceFill(['id' => 3, 'name' => 'Some Project', 'project_id' => null, 'is_project' => true]);
        $this->assertSame('Some Project', $this->service()->propertyNameOnUpdate($property, null, true, ['name' => 'A listing title']));
    }
}
