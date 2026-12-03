<?php

namespace App\Console\Commands;

use App\Models\Clinic;
use App\Models\Country;
use App\Models\Forwarder;
use App\Models\GlobalAssistiveTechnologyPatient;
use App\Models\PhcService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Spatie\Activitylog\Facades\Activity;

class SyncAssistiveTechnologyPatientData extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'hi:sync-assistive-technology-patient-data';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Sync assistive technology provided patient data from global and vietnam hosts';

    /**
     * @return void
     * @throws \Illuminate\Http\Client\RequestException
     */
    public function handle()
    {
        $hosts = config('settings.hosting_country');

        // Disable activity logging for data sync
        Activity::disableLogging();

        // Sync assistive technology provided patient from vn db or other country to new table.
        foreach ($hosts as $host) {
            $access_token = Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $host);
            $response = Http::withHeaders(['Authorization' => 'Bearer ' . $access_token, 'country' => $host])->get(env('PATIENT_SERVICE_URL') . '/assistive-technologies/get-at-patient');

            if (!empty($response) && $response->successful()) {
                $this->savePatientData($response->json());
            }
        }

        // Sync assistive technology provided patient from global db to new table.
        $access_token = Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE);
        $response = Http::withToken($access_token)->get(env('PATIENT_SERVICE_URL') . '/assistive-technologies/get-at-patient');

        if (!empty($response) && $response->successful()) {
            $this->savePatientData($response->json());
        }

        // Re-enable activity logging after data sync
        Activity::enableLogging();

        $this->info('Data has been sync successfully');
    }

    /**
     * Save assistive technology patients, skipping those that reference a country,
     * clinic or PHC service that does not exist in the admin service.
     *
     * @param array $patients
     * @return void
     */
    private function savePatientData(array $patients)
    {
        $countryIds = Country::pluck('id')->flip();
        $clinicIds = Clinic::pluck('id')->flip();
        // Soft deleted PHC services still satisfy the foreign key.
        $phcServiceIds = PhcService::withTrashed()->pluck('id')->flip();

        foreach ($patients as $patient) {
            $invalidReferences = array_filter([
                'country_id' => !$countryIds->has($patient['country_id']),
                'clinic_id' => $patient['clinic_id'] !== null && !$clinicIds->has($patient['clinic_id']),
                'phc_service_id' => $patient['phc_service_id'] !== null && !$phcServiceIds->has($patient['phc_service_id']),
            ]);

            if ($invalidReferences) {
                $details = collect($invalidReferences)->map(fn ($invalid, $key) => $key . '=' . $patient[$key])->implode(', ');
                $this->warn("Skipped patient {$patient['patient_id']}: {$details} not found");
                continue;
            }

            GlobalAssistiveTechnologyPatient::updateOrCreate(
                [
                    'patient_id' => $patient['patient_id'],
                    'country_id' => $patient['country_id'],
                    'assistive_technology_id' => $patient['assistive_technology_id'],
                ],
                [
                    'gender' => $patient['gender'],
                    'date_of_birth' => $patient['date_of_birth'],
                    'identity' => $patient['identity'],
                    'clinic_id' => $patient['clinic_id'],
                    'phc_service_id' => $patient['phc_service_id'],
                    'enabled' => $patient['enabled'],
                    'therapist_id' => $patient['therapist_id'],
                    'provision_date' => $patient['provision_date'],
                    'deleted_at' => $patient['deleted_at'] ? Carbon::parse($patient['deleted_at']) : null,
                ],
            );
        }
    }
}
