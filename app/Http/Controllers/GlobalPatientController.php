<?php

namespace App\Http\Controllers;

use App\Models\Clinic;
use App\Models\Country;
use App\Models\Forwarder;
use App\Models\HealthCondition;
use App\Models\HealthConditionGroup;
use App\Models\Language;
use App\Models\PhcService;
use App\Models\User;
use App\Services\HealthConditionService;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;

class GlobalPatientController extends Controller
{
    /**
     * List patients read live from the global and VN patient services, merged and ordered by identity.
     *
     * @param Request $request
     * @return array
     */
    public function index(Request $request)
    {
        $data = $request->all();
        $authUser = Auth::user();
        $pageSize = (int) ($data['page_size'] ?? 60);
        $page = max(1, (int) ($data['page'] ?? 1));
        $emptyResponse = ['success' => true, 'data' => [], 'info' => ['current_page' => $page, 'total_count' => 0]];

        // Conditions sent to the patient services; they are all combined with AND.
        $params = [];
        $countryId = null;
        $locationScopes = [];

        switch ($authUser->type) {
            case User::ADMIN_GROUP_COUNTRY_ADMIN:
                $countryId = $authUser->country_id;
                break;
            case User::ADMIN_GROUP_REGIONAL_ADMIN:
                $countryId = $authUser->country_id;
                $locationScopes[] = $this->regionScope($authUser->regions->pluck('id')->toArray());
                break;
            case User::ADMIN_GROUP_CLINIC_ADMIN:
                $countryId = $authUser->country_id;
                $params['clinic_id'] = $authUser->clinic_id;
                break;
            case User::ADMIN_GROUP_PHC_SERVICE_ADMIN:
                $countryId = $authUser->country_id;
                $params['phc_service_id'] = $authUser->phc_service_id;
                break;
        }

        if (isset($data['search_value'])) {
            $params['search_value'] = $data['search_value'];
            $params['search_identity_only'] = $request->input('type') === User::ADMIN_GROUP_ORG_ADMIN ? 1 : 0;
        }

        $languageCode = Language::find($authUser->language_id)?->code ?? config('app.fallback_locale');
        foreach ($request->input('filters', []) as $filter) {
            $filterObj = json_decode($filter);
            $column = $filterObj->columnName ?? null;
            $value = $filterObj->value ?? '';
            if ($value === '' || $value === null) {
                continue;
            }

            switch ($column) {
                case 'country':
                    if ($countryId && (int) $countryId !== (int) $value) {
                        return $emptyResponse;
                    }
                    $countryId = $value;
                    break;
                case 'clinic':
                case 'phc_service':
                    $key = $column . '_id';
                    if (isset($params[$key]) && (int) $params[$key] !== (int) $value) {
                        return $emptyResponse;
                    }
                    $params[$key] = $value;
                    break;
                case 'region':
                    $locationScopes[] = $this->regionScope([$value]);
                    break;
                case 'gender':
                case 'age':
                case 'treatment_status':
                case 'identity':
                    $params[$column] = $value;
                    break;
                case 'health_condition_groups':
                case 'health_conditions':
                    $model = $column === 'health_conditions' ? HealthCondition::class : HealthConditionGroup::class;
                    $ids = $model::whereRaw(
                        "LOWER(json_unquote(json_extract(title, '$.\"$languageCode\"'))) LIKE ?",
                        ['%' . strtolower($value) . '%']
                    )->pluck('id')->toArray();
                    if (empty($ids)) {
                        return $emptyResponse;
                    }
                    $params[$column === 'health_conditions' ? 'health_condition_ids' : 'health_condition_group_ids'] = $ids;
                    break;
            }
        }

        foreach ($locationScopes as $scope) {
            // An empty scope matches no patient (and would be dropped from the query string).
            if (empty($scope['clinic_ids']) && empty($scope['phc_service_ids'])) {
                return $emptyResponse;
            }
        }
        if ($locationScopes) {
            $params['location_scopes'] = $locationScopes;
        }
        if ($countryId) {
            $params['country_id'] = $countryId;
        }

        // Take the first page * page_size patients of each service, merge them by identity and keep the requested page.
        $total = 0;
        $keys = collect();
        foreach ($this->patientHosts($countryId) as $host) {
            $result = $this->getFromPatientService($host, $params + ['limit' => $page * $pageSize]);
            $total += $result['total'];
            foreach ($result['data'] as $row) {
                $keys->push(['host' => $host, 'id' => $row['id'], 'identity' => (string) $row['identity']]);
            }
        }

        $pageKeys = $keys
            ->sort(fn ($a, $b) => strcasecmp($a['identity'], $b['identity']) ?: strcmp((string) $a['host'], (string) $b['host']) ?: $a['id'] <=> $b['id'])
            ->slice(($page - 1) * $pageSize, $pageSize)
            ->values();

        // Load the full rows of the selected patients from each service, keeping the merged order.
        $rows = collect();
        foreach ($pageKeys->groupBy('host') as $host => $hostKeys) {
            $host = $host === '' ? null : $host;
            $result = $this->getFromPatientService($host, ['ids' => $hostKeys->pluck('id')->all()]);
            foreach ($result['data'] as $patient) {
                $rows->put($host . ':' . $patient['id'], $patient);
            }
        }
        $patients = $pageKeys->map(fn ($key) => $rows->get($key['host'] . ':' . $key['id']))->filter()->values();

        return [
            'success' => true,
            'data' => $this->formatPatients($patients),
            'info' => [
                'current_page' => $page,
                'total_count' => $total,
            ],
        ];
    }

    /**
     * @param Request $request
     * @param integer $patientId
     * @return \Illuminate\Http\JsonResponse
     * @throws \Exception
     */
    public function destroy(Request $request, $patientId)
    {
        $user = Auth::user();

        // Patient ids are per service, so find which service holds this patient.
        $found = [];
        foreach ($this->patientHosts($request->input('country_id') ?? $user->country_id) as $host) {
            foreach ($this->getFromPatientService($host, ['ids' => [$patientId]])['data'] as $row) {
                $found[] = $row;
            }
        }

        if (count($found) !== 1) {
            return response()->json([
                'success' => false,
                'message' => 'fail_message.patient_delete',
                'error' => count($found) ? 'Patient id exists in more than one patient service' : 'Patient not found',
            ], count($found) ? 409 : 404);
        }

        $patient = $found[0];
        $country = Country::find($patient['country_id']);

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $country->iso_code),
            'country' => $country->iso_code,
        ])->post(env('PATIENT_SERVICE_URL') . '/patient/deleteAccount/' . $patientId, [
            'therapist_id' => $patient['therapist_id'],
            'hard_delete' => true,
            'user_id' => $user->id,
            'user_type' => $user->type,
            'region_id' => $user->region_id,
            'province_id' => $user?->clinic?->province_id ?: $user?->phcService?->province_id,
            'clinic_id' => $user->clinic_id,
            'phc_service_id' => $user->phc_service_id,
            'country_id' => $user->country_id,
        ]);

        if ($response->successful()) {
            return response()->json([
                'success' => true,
                'message' => 'success_message.patient_delete',
                'status' => $response->status(),
                'error' => $response->json() ?? $response->body(),
            ], $response->status());
        } else {
            return response()->json([
                'success' => false,
                'message' => 'fail_message.patient_delete',
                'status' => $response->status(),
                'error' => $response->json() ?? $response->body(),
            ], $response->status());
        }
    }

    /**
     * The patient services to query: VN patients live in the VN service, all other countries in the global one.
     *
     * @param integer|null $countryId
     * @return array Hosts as sent in the `country` header (null = global service)
     */
    private function patientHosts($countryId)
    {
        $vnIso = config('settings.hosting_country.vn_country_iso');

        if (!$countryId) {
            return [null, $vnIso];
        }

        return Country::find($countryId)?->iso_code === $vnIso ? [$vnIso] : [null];
    }

    /**
     * @param string|null $host
     * @param array $params
     * @return array
     */
    private function getFromPatientService($host, array $params)
    {
        return Http::withToken(Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $host))
            ->withHeaders($host ? ['country' => $host] : [])
            ->get(env('PATIENT_SERVICE_URL') . '/patient/list/for-global-admin', $params)
            ->throw()
            ->json();
    }

    /**
     * Clinics and PHC services of the given regions.
     *
     * @param array $regionIds
     * @return array
     */
    private function regionScope(array $regionIds)
    {
        return [
            'clinic_ids' => Clinic::whereIn('region_id', $regionIds)->pluck('id')->toArray(),
            'phc_service_ids' => PhcService::whereHas('province', fn ($q) => $q->whereIn('region_id', $regionIds))->pluck('id')->toArray(),
        ];
    }

    /**
     * Add the names kept in the admin database, in the shape the admin portal expects.
     *
     * @param Collection $patients
     * @return array
     */
    private function formatPatients(Collection $patients)
    {
        $countries = Country::whereIn('id', $patients->pluck('country_id')->filter()->unique())->get()->keyBy('id');
        $clinics = Clinic::with('region')->whereIn('id', $patients->pluck('clinic_id')->filter()->unique())->get()->keyBy('id');
        $phcServices = PhcService::with('province.region')->whereIn('id', $patients->pluck('phc_service_id')->filter()->unique())->get()->keyBy('id');
        $healthData = (new HealthConditionService())->getHealthConditions(
            $patients->pluck('health_condition_group_ids')->flatten()->unique()->all(),
            $patients->pluck('health_condition_ids')->flatten()->unique()->all()
        );

        return $patients->map(function ($patient) use ($countries, $clinics, $phcServices, $healthData) {
            $clinic = $clinics->get($patient['clinic_id']);
            $phcService = $phcServices->get($patient['phc_service_id']);
            $titles = fn ($ids, $type) => collect($ids)
                ->map(fn ($id) => $healthData[$type][$id]['title'] ?? null)
                ->filter()
                ->unique()
                ->implode(',');
            $withCountry = fn ($plan) => $plan ? $plan + ['country_id' => $patient['country_id']] : null;

            return [
                'id' => $patient['id'],
                'identity' => $patient['identity'],
                'clinic_id' => $patient['clinic_id'],
                'clinic_name' => $clinic?->name,
                'country_id' => $patient['country_id'],
                'country_name' => $countries->get($patient['country_id'])?->name,
                'phc_service_name' => $phcService?->name,
                'region_name' => $phcService?->province?->region?->name ?? $clinic?->region?->name,
                'date_of_birth' => $patient['date_of_birth'],
                'enabled' => $patient['enabled'],
                'patient_id' => $patient['id'],
                'gender' => $patient['gender'],
                'upcomingTreatmentPlan' => $withCountry($patient['upcomingTreatmentPlan']),
                'ongoingTreatmentPlan' => array_map($withCountry, $patient['ongoingTreatmentPlan']),
                'lastTreatmentPlan' => $withCountry($patient['lastTreatmentPlan']),
                'healthConditionGroups' => $titles($patient['health_condition_group_ids'], 'groups'),
                'healthConditions' => $titles($patient['health_condition_ids'], 'conditions'),
            ];
        })->all();
    }
}
