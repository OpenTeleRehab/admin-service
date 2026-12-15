<?php

namespace App\Http\Controllers;

use App\Helpers\JsonColumnHelper;
use App\Helpers\KeycloakHelper;
use App\Helpers\LimitationHelper;
use App\Http\Resources\ClinicResource;
use App\Http\Resources\EntitiesByClinicResource;
use App\Jobs\SyncUserRegionProvince;
use App\Jobs\ApplyUserMfaSetting;
use App\Models\Clinic;
use App\Models\Country;
use App\Models\Province;
use App\Models\DownloadTracker;
use App\Models\Forwarder;
use App\Models\MfaSetting;
use App\Models\Survey;
use App\Models\User;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenApi\Spec as OA;

class ClinicController extends Controller
{
    /**
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/clinic',
        tags: ['Clinic'],
        summary: 'Lists all clinics',
        operationId: 'clinicList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function index(Request $request)
    {
        $searchValue = $request->input('search_value');
        $pageSize = $request->input('page_size', 99999);

        $query = $this->scopedQuery();

        if ($searchValue) {
            $query->where(function ($q) use ($searchValue) {
                $q->where('name', 'like', '%' . $searchValue . '%');
            });
        }

        if ($request->has('filters')) {
            $filters = $request->input('filters');
            foreach ($filters as $filter) {
                $filterObj = json_decode($filter);
                if ($filterObj->columnName === 'province') {
                    $query->where('province_id', $filterObj->value);
                } elseif ($filterObj->columnName === 'region') {
                    $query->whereHas('province.region', function ($q) use ($filterObj) {
                        $q->where('id', $filterObj->value);
                    });
                } elseif ($filterObj->columnName === 'country_iso') {
                    $query->where(function ($q) use ($filterObj) {
                        $q->where('dial_code', 'like', '%' . $filterObj->value . '%')
                            ->orWhereHas('country', function ($subQ) use ($filterObj) {
                                $subQ->where('iso_code', 'like', '%' . $filterObj->value . '%');
                            });
                    });
                } elseif ($filterObj->columnName === 'therapist_limit') {
                    $query->where('therapist_limit', $filterObj->value);
                } else {
                    $query->where('clinics.' . $filterObj->columnName, 'like', '%' .  $filterObj->value . '%');
                }
            }
        }

        $clinics = $query->paginate($pageSize);
        return ['success' => true, 'data' => ClinicResource::collection($clinics), 'total' => $clinics->total(), 'current_page' => $clinics->currentPage()];
    }
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|void
     */
    #[OA\Operation\Post(
        path: '/api/clinic',
        tags: ['Clinic'],
        summary: 'Create clinic',
        operationId: 'createClinic',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'name',
                in: 'query',
                description: 'Clinic name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'country',
                in: 'query',
                description: 'Country id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'region_id',
                in: 'query',
                description: 'Region',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'province_id',
                in: 'query',
                description: 'Province',
                required: false,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'therapist_limit',
                in: 'query',
                description: 'Therapist limit',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'name' => 'required|string|max:255',
            'country_id' => 'required|exists:countries,id',
            'region_id' => 'required|exists:regions,id',
            'province_id' => 'nullable|exists:provinces,id',
            'therapist_limit' => 'required|integer|min:0',
            'phone' => 'nullable|string|max:20',
            'dial_code' => 'nullable|string|max:10',
        ]);

        $this->validateProvinceRegion($validatedData);

        $provinceLimitation = LimitationHelper::provinceLimitation($validatedData['province_id']);

        if ($validatedData['therapist_limit'] > $provinceLimitation['remaining_therapist_limit']) {
            abort(422, 'error.clinic.therapist_limit.greater_than.province.therapist_limit');
        }

        Clinic::create($validatedData);

        return ['success' => true, 'message' => 'success_message.clinic_add'];
    }

    /**
     * @param int $id
     *
     * @return array
     */
    public function show($id)
    {
        $clinic = $this->scopedQuery()->findOrFail($id);

        return ['success' => true, 'data' => new ClinicResource($clinic)];
    }

    /**
     * Clinics visible to the authenticated user.
     */
    private function scopedQuery()
    {
        $user = Auth::user();

        $query = Clinic::query();

        if ($user->type === User::ADMIN_GROUP_COUNTRY_ADMIN) {
            $query->where('country_id', $user->country_id);
        } else if ($user->type === User::ADMIN_GROUP_REGIONAL_ADMIN) {
            $regionIds = $user->regions->pluck('id')->toArray();

            if ($user->region_id) {
                $regionIds[] = $user->region_id;
            }

            $query->whereIn('region_id', array_unique($regionIds));
        }

        return $query;
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Clinic $clinic
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/clinic/{id}',
        tags: ['Clinic'],
        summary: 'Update clinic',
        operationId: 'updateClinic',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Clinic id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'name',
                in: 'query',
                description: 'Clinic name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'country',
                in: 'query',
                description: 'Country id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'region',
                in: 'query',
                description: 'Region',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'province',
                in: 'query',
                description: 'Province',
                required: false,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'therapist_limit',
                in: 'query',
                description: 'Therapist limit',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function update(Request $request, Clinic $clinic)
    {
        $validatedData = $request->validate([
            'name' => 'required|string|max:255',
            'region_id' => 'required|exists:regions,id',
            'province_id' => 'nullable|exists:provinces,id',
            'therapist_limit' => 'required|integer|min:0',
            'phone' => 'nullable|string|max:20',
            'dial_code' => 'nullable|string|max:10',
        ]);

        $this->validateProvinceRegion($validatedData);

        $provinceLimitation = LimitationHelper::provinceLimitation($validatedData['province_id']);
        $totalTherapist = $this->findTotalTherapistByClinic($clinic->id);

        if ($validatedData['province_id'] !== $clinic->province_id && $validatedData['therapist_limit'] > $provinceLimitation['remaining_therapist_limit']) {
            return response()->json([
                'message' => 'error.clinic.therapist_limit.greater_than.province.therapist_limit',
                'translate_params' => [
                    'allocated_therapist_limit' => $provinceLimitation['allocated_therapist_limit'],
                    'remaining_therapist_limit' => $provinceLimitation['remaining_therapist_limit'],
                    'therapist_limit_used' => $provinceLimitation['therapist_limit_used'],
                ]
            ], 422);
        }

        if ($validatedData['therapist_limit'] > $provinceLimitation['remaining_therapist_limit'] + $clinic->therapist_limit) {
            return response()->json([
                'message' => 'error.clinic.therapist_limit.greater_than.province.therapist_limit',
                'translate_params' => [
                    'allocated_therapist_limit' => $provinceLimitation['allocated_therapist_limit'],
                    'remaining_therapist_limit' => $provinceLimitation['remaining_therapist_limit'] + $clinic->therapist_limit,
                    'therapist_limit_used' => $provinceLimitation['therapist_limit_used'] - $clinic->therapist_limit,
                ]
            ], 422);
        }

        if ($totalTherapist > $validatedData['therapist_limit']) {
            abort(422, 'error.clinic.therapist_limit.less_than.total.therapist');
        }

        $clinic->update($validatedData);

        if ($clinic->wasChanged('region_id')) {
            User::where('type', User::ADMIN_GROUP_CLINIC_ADMIN)
                ->where('clinic_id', $clinic->id)
                ->update(['region_id' => $clinic->region_id]);

            $clinicAdminIds = User::where('type', User::ADMIN_GROUP_CLINIC_ADMIN)
                ->where('clinic_id', $clinic->id)
                ->pluck('id')
                ->all();

            ApplyUserMfaSetting::dispatchIf(!empty($clinicAdminIds), $clinicAdminIds);
        }

        if ($clinic->wasChanged(['region_id', 'province_id'])) {
            SyncUserRegionProvince::dispatch(SyncUserRegionProvince::ENTITY_REHAB_SERVICE, $clinic->id);
        }

        return ['success' => true, 'message' => 'success_message.clinic_update'];
    }

    /**
     * Abort when the selected province does not belong to the selected region.
     *
     * @param array $validatedData
     *
     * @return void
     */
    private function validateProvinceRegion(array $validatedData)
    {
        if (empty($validatedData['province_id'])) {
            return;
        }

        $belongsToRegion = Province::where('id', $validatedData['province_id'])
            ->where('region_id', $validatedData['region_id'])
            ->exists();

        if (!$belongsToRegion) {
            abort(422, 'error.clinic.province.not_in_region');
        }
    }

    /**
     * @param \App\Models\Clinic $clinic
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/clinic/{id}',
        tags: ['Clinic'],
        summary: 'Delete clinic',
        operationId: 'DeleteClinic',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Clinic id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function destroy(Clinic $clinic)
    {
        if (!$clinic->is_used) {
            $clinicId = $clinic->id;
            $country = Country::where('id', $clinic->country_id)->first();

            $users = User::where('clinic_id', $clinicId)->get();

            foreach ($users as $user) {
                $token = KeycloakHelper::getKeycloakAccessToken();
                $response = Http::withToken($token)->get(
                    KeycloakHelper::getUserUrl(),
                    ['email' => $user->email]
                );

                if (!$response->successful()) {
                    Log::error("Failed to fetch Keycloak user for {$user->email}. Status: {$response->status()}");
                    continue;
                }

                $kcUserId = $response->json()[0]['id'] ?? null;

                if (!$kcUserId) {
                    Log::warning("Keycloak user not found for email: {$user->email}");
                    continue;
                }

                if (!KeycloakHelper::deleteUser($token, KeycloakHelper::getUserUrl() . '/' . $kcUserId)) {
                    Log::error("Failed to delete Keycloak user for {$user->email}");
                    continue;
                }

                DownloadTracker::where('author_id', $user->id)->delete();
                $user->delete();
            }

            JsonColumnHelper::removeFromJsonColumn(MfaSetting::class, 'clinic_ids', [$clinicId]);
            JsonColumnHelper::removeFromJsonColumn(Survey::class, 'clinic', [$clinicId]);

            $responses = Http::pool(fn (Pool $pool) => [
                $pool->as('therapist')->withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                    ->post(env('THERAPIST_SERVICE_URL') . '/data-clean-up/users/delete', [
                        'entity_name' => 'rehab_service',
                        'entity_id' => $clinicId,
                    ]),
                $pool->as('patient')->withHeaders([
                    'Authorization' => 'Bearer ' . Forwarder::getAccessToken(
                        Forwarder::PATIENT_SERVICE,
                        $country->iso_code
                    ),
                    'country' => $country->iso_code,
                ])
                    ->post(env('PATIENT_SERVICE_URL') . '/data-clean-up/users/delete', [
                        'entity_name' => 'rehab_service',
                        'entity_id' => $clinicId,
                    ]),
                $pool->as('phone')->post(
                    env('PHONE_SERVICE_URL') . '/data-clean-up/phones/bulk-delete',
                    ['clinic_ids' => [$clinicId]]
                ),
            ]);

            if (!$responses['therapist']->successful()) {
                Log::error("Therapist deletion failed. Status: {$responses['therapist']->status()}");
            }

            if (!$responses['patient']->successful()) {
                Log::error("Patient deletion failed. Status: {$responses['patient']->status()}");
            }

            $clinic->delete();
            return ['success' => true, 'message' => 'success_message.clinic_delete'];
        }

        return ['success' => false, 'message' => 'error_message.clinic_delete'];
    }

    /**
     * @param Request $request
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/clinic/therapist-limit/count/by-country',
        tags: ['Clinic'],
        summary: 'Total therapist limit by country',
        operationId: 'totalTherapistLimit',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'country_id',
                in: 'query',
                description: 'Country id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function countTherapistLimitByCountry(Request $request)
    {
        $countryId = $request->input('country_id');
        $therapistLimitTotal = DB::table('clinics')
            ->select(DB::raw('
                SUM(therapist_limit) AS total
            '))
            ->where('country_id', $countryId)
            ->get()->first();

        return [
            'success' => true,
            'data' => $therapistLimitTotal
        ];
    }

    /**
     * @param Request $request
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/clinic/therapist/count/by-clinic',
        tags: ['Clinic'],
        summary: 'Total therapist by clinic',
        operationId: 'totalTherapistByClinic',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'clinic_id',
                in: 'query',
                description: 'Clinic id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function countTherapistByClinic(Request $request)
    {
        $clinicId = $request->input('clinic_id');

        $therapistData = [];
        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/chart/get-data-for-clinic-admin', [
                'clinic_id' => [$clinicId]
            ]);

        if (!empty($response) && $response->successful()) {
            $therapistData = $response->json();
        }

        return [
            'success' => true,
            'data' => $therapistData
        ];
    }

    /**
     * Display the specified resource.
     *
     * @param Clinic $clinic
     *
     * @return ClinicResource
     */
    public function getById(Clinic $clinic)
    {
        return new ClinicResource($clinic);
    }

    private function findTotalTherapistByClinic($clinicId)
    {
        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/chart/get-data-for-clinic-admin', [
                'clinic_id' => [$clinicId]
            ]);

        if (!empty($response) && $response->successful()) {
            return $response->json()['therapistTotal'];
        }

        return 0;
    }

    /**
     * Get all provinces that belong to the authenticated user's country.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getClinicsByUserCountry()
    {
        $authUser = Auth::user();

        $clinics = $authUser->country->clinics;

        return response()->json(['data' => ClinicResource::collection($clinics)]);
    }

    /**
     * Get the counts of entities related to a specific clinic.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getEntitiesByClinicId(Clinic $clinic)
    {
        $clinic->load(['users']);

        $country = $clinic->province->region->country;

        $therapistPortalAccessToken = Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE);
        $patientPortalAccessToken = Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $country->iso_code);

        $responses = Http::pool(fn (Pool $pool) => [
            $pool->as('therapist')->withToken($therapistPortalAccessToken)->get(
                env('THERAPIST_SERVICE_URL') . '/data-clean-up/users/count',
                [
                    'entity_name' => 'rehab_service',
                    'entity_id' => $clinic->id,
                    'user_type' => User::GROUP_THERAPIST,
                ]
            ),
            $pool->as('patient')->withToken($patientPortalAccessToken)->withHeaders(['country' => $country->iso_code])->get(
                env('PATIENT_SERVICE_URL') . '/data-clean-up/users/count',
                [
                    'entity_name' => 'rehab_service',
                    'entity_id' => $clinic->id,
                ]
            ),
        ]);

        $responses['therapist']->throw();
        $responses['patient']->throw();

        $clinic->therapist_count = $responses['therapist']->json('data', 0);
        $clinic->patient_count = $responses['patient']->json('data', 0);

        return response()->json([
            'data' => new EntitiesByClinicResource($clinic),
        ]);
    }

    /**
     * Get Rehab Services by province.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getByProvince(Request $request)
    {
        $rehabServices = Clinic::where('province_id', $request->input('province_id'))->get();

        return response()->json(['data' => ClinicResource::collection($rehabServices)], 200);
    }
}
