<?php

namespace Tests\Browser;

use PHPUnit\Framework\Attributes\Group;
use App\Models\Clinic;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;

/**
 * @package Tests\Browser
 */
#[Group('ClinicTest')]
class ClinicTest extends DuskTestCase
{

    /**
     * @return void
     */
    #[Group('CreateClinicTest')]
    public function testCreateClinic()
    {
        $this->browse(function (Browser $browser) {
            $this->loginAsCountryAdmin($browser)
                ->visit('/setting#clinic')
                ->waitForText('Settings')
                ->press('New Clinic')
                ->type('name', 'Clinic Test')
                ->type('region', 'Cambodia')
                ->type('city', 'Phnom Penh')
                ->type('province', 'Siem Reap')
                ->pause(1000)
                ->press('Create')
                ->waitForText('Clinic created successfully');
            $this->logout($browser);
        });
    }

    /**
     * @return void
     */
    #[Group('DeleteClinicTest')]
    public function testDeleteClinic()
    {
        $this->browse(function (Browser $browser) {
            $this->loginAsCountryAdmin($browser)
                ->visit('/setting#clinic')
                ->waitForText('Settings')
                ->pause(1000)
                ->press('svg[viewBox="0 0 448 512"]')
                ->press('Yes')
                ->waitForText('Clinic deleted successfully');
            $this->logout($browser);
        });
    }
}
