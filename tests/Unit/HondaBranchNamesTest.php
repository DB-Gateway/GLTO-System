<?php

namespace Tests\Unit;

use App\Support\VehicleBranches;
use PHPUnit\Framework\TestCase;

class HondaBranchNamesTest extends TestCase
{
    public function test_honda_cars_and_honda_names_resolve_case_insensitively(): void
    {
        foreach (['Honda Makati', 'honda cars makati', 'HONDA CARS MAKATI'] as $name) {
            $this->assertSame('HONDA MAKATI', VehicleBranches::find($name)['branch']);
            $this->assertTrue(VehicleBranches::same('Honda Cars Makati', $name));
        }
        $this->assertContains('HONDA CARS MAKATI', VehicleBranches::namesFor('honda makati'));
        $this->assertContains('HONDA CARS FAIRVIEW', VehicleBranches::namesFor('HONDA FAIRVIEW QC'));
        $this->assertSame('HONDA FAIRVIEW QC', VehicleBranches::find('honda cars fairview')['branch']);
        $this->assertSame('HONDA CEBU CITY', VehicleBranches::find('honda cebu')['branch']);
        $this->assertFalse(VehicleBranches::same('Honda Cars Makati', 'Honda Cars Alabang'));
        $this->assertFalse(VehicleBranches::same('Honda Alabang', 'Honda BRP Alabang'));
        $this->assertNull(VehicleBranches::find('Honda Cars Makati Annex'));
    }
}
