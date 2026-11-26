<?php

namespace Tests\Browser;

use PHPUnit\Framework\Attributes\Group;
use App\Models\Country;
use Laravel\Dusk\Browser;
use Tests\DuskTestCase;
use Illuminate\Support\Facades\Auth;

/**
 * @return void
 */
#[Group('CountryTest')]
class CountryTest extends DuskTestCase
{

    /**
     * @return void
     */
    #[Group('ListCountryTest')]
    public function testListCountry()
    {
        $this->browse(function (Browser $browser) {
            $this->loginAsGlobal($browser)
                ->visit('/setting')
                ->assertPathIs('/setting')
                ->pause(1000)
                ->waitForText('Cambodia');
            $this->logout($browser);
        });
    }

    /**
     * @return void
     */
    #[Group('CreateCountryTest')]
    public function testCreateCountry()
    {
        $this->browse(function (Browser $browser) {
            $this->loginAsGlobal($browser)
                ->visit('/setting')
                ->waitForText('New Country')
                ->press('New Country')
                ->pause(1000)
                ->select('country_code', 'VN')
                ->press('Create')
                ->waitForText('Country created successfully')
                ->waitForText('Viet Nam');
            $this->logout($browser);
        });
    }

    /**
     * @return void
     */
    #[Group('EditCountryTest')]
    public function testEditCountry()
    {
        $this->browse(function (Browser $browser) {
            $this->loginAsGlobal($browser)
                ->visit('/setting')
                ->waitForText('New Country')
                ->press('New Country')
                ->pause(1000)
                ->select('country_code', 'VN')
                ->press('Create')
                ->waitForText('Country created successfully')
                ->waitForText('Viet Nam')
                ->press('svg[viewBox="0 0 24 24"]')
                ->pause(1000)
                ->select('country_code', 'FR')
                ->press('Save')
                ->waitForText('Country updated successfully')
                ->waitForText('France');
            $this->logout($browser);
        });
    }
}
