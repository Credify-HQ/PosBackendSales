<?php

namespace Tests;

use App\Models\Business;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Tests\Traits\SeedsPermissions;
use Tests\Traits\UsesStaffPins;

abstract class TestCase extends BaseTestCase
{
    use SeedsPermissions, UsesStaffPins;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seedAllPermissions();
    }

    protected function enableDecimalQuantities(Business $business): void
    {
        $settings = is_array($business->settings) ? $business->settings : [];
        $settings['allow_decimal_quantities'] = true;
        $business->update(['settings' => $settings]);
        $business->refresh();
    }
}
