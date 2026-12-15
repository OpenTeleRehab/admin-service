<?php

namespace App\Http\Controllers;

use App\Helpers\JsonColumnHelper;
use App\Helpers\KeycloakHelper;
use App\Helpers\LimitationHelper;
use App\Http\Resources\EntitiesByRegionResource;
use App\Http\Resources\RegionResource;
use App\Models\Forwarder;
use App\Models\MfaSetting;
use App\Models\Region;
use App\Models\Survey;
use App\Models\User;
use App\Models\UserSurvey;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenApi\Spec as OA;

class RegionController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     */
    #[OA\Operation\Get(
        path: '/api/regions',
        tags: ['Region'],
        summary: 'List of regions',
        operationId: 'getRegions',
        parameters: [
            new OA\Parameter(
                name: 'filters',
                in: 'query',
                description: 'Filter regions, can be JSON string or query array',
                required: false,
                schema: new OA\Schema(type: 'string', example: '{"country_id":16}'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Successful operation',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean', example: true)),
                        new OA\Property(
                            property: 'data',
                            schema: new OA\Schema(type: 'array', items: new OA\Schema\Items(
                                type: 'object',
                                properties: [
                                    new OA\Property(property: 'id', schema: new OA\Schema(type: 'integer', example: 1)),
                                    new OA\Property(property: 'country_id', schema: new OA\Schema(type: 'integer', example: 1)),
                                    new OA\Property(property: 'name', schema: new OA\Schema(type: 'string', example: 'Region Name')),
                                    new OA\Property(property: 'therapist_limit', schema: new OA\Schema(type: 'integer', example: 10)),
                                    new OA\Property(property: 'phc_worker_limit', schema: new OA\Schema(type: 'integer', example: 15)),
                                ],
                            )),
                        ),
                    ],
                ),
            ),
            new OA\Response(
                response: 500,
                description: 'Internal server error',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean', example: false)),
                        new OA\Property(property: 'message', schema: new OA\Schema(type: 'string', example: 'Something went wrong')),
                    ],
                ),
            ),
        ],
    )]
    public function index(Request $request)
    {
        $searchValue = $request->input('search_value');
        $pageSize = $request->input('page_size', 99999);
        $query = $this->scopedQuery();

        if ($searchValue) {
            $query->where('name', 'like', '%' . $searchValue . '%');
        }
        $regions = $query->paginate($pageSize);
        return response()->json(['success' => true, 'data' => RegionResource::collection($regions), 'total' => $regions->total(), 'current_page' => $regions->currentPage()]);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    #[OA\Operation\Post(
        path: '/api/regions',
        tags: ['Region'],
        summary: 'Create a region',
        operationId: 'createRegion',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                required: ['name', 'therapist_limit', 'phc_worker_limit'],
                properties: [
                    new OA\Property(
                        property: 'country_id',
                        schema: new OA\Schema(type: 'integer', description: 'Country ID (optional)'),
                    ),
                    new OA\Property(property: 'name', schema: new OA\Schema(type: 'string', description: 'Region name')),
                    new OA\Property(
                        property: 'therapist_limit',
                        schema: new OA\Schema(type: 'integer', description: 'Therapist limit', minimum: 0),
                    ),
                    new OA\Property(
                        property: 'phc_worker_limit',
                        schema: new OA\Schema(type: 'integer', description: 'PHC worker limit', minimum: 0),
                    ),
                ],
            ),
        ),
        responses: [
            new OA\Response(
                response: 201,
                description: 'Region created successfully',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean', example: true)),
                        new OA\Property(
                            property: 'message',
                            schema: new OA\Schema(type: 'string', example: 'success_message.create.region'),
                        ),
                    ],
                ),
            ),
            new OA\Response(
                response: 400,
                description: 'Bad request',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean', example: false)),
                        new OA\Property(property: 'message', schema: new OA\Schema(type: 'string', example: 'Validation failed')),
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Authentication is required'),
            new OA\Response(response: 404, description: 'Resource not found'),
            new OA\Response(
                response: 500,
                description: 'Internal server error',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean', example: false)),
                        new OA\Property(property: 'message', schema: new OA\Schema(type: 'string', example: 'Something went wrong')),
                    ],
                ),
            ),
        ],
    )]
    public function store(Request $request)
    {
        $country = Auth::user()->country;

        if (empty($country)) {
            abort(403, 'common.no.permission');
        }

        $validatedData = $request->validate([
            'name' => 'required|string|max:255',
            'therapist_limit' => 'required|integer|min:0',
            'phc_worker_limit' => 'required|integer|min:0',
        ]);

        $countryLimitation = LimitationHelper::countryLimitation($country->id);

        if ($validatedData['therapist_limit'] > $countryLimitation['remaining_therapist_limit']) {
            abort(422, 'region.therapist_limit.cannot_greater_than.country.therapist_limit');
        }

        if ($validatedData['phc_worker_limit'] > $countryLimitation['remaining_phc_worker_limit']) {
            abort(422, 'region.phc_worker_limit.cannot_greater_than.country.phc_worker_limit');
        }

        $validatedData['country_id'] = $country->id;

        Region::create($validatedData);

        return response()->json(['message' => 'region.success_message.add'], 201);
    }

    /**
     * @param int $id
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function show($id)
    {
        $region = $this->scopedQuery()->findOrFail($id);

        return response()->json(['success' => true, 'data' => new RegionResource($region)]);
    }

    /**
     * Regions visible to the authenticated user.
     */
    private function scopedQuery()
    {
        $user = Auth::user();
        if ($user->type === User::ADMIN_GROUP_REGIONAL_ADMIN) {
            return $user->regions();
        }

        if ($user->country_id) {
            return $user->country->regions();
        }

        return Region::query();
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Region $region
     * @return \Illuminate\Http\JsonResponse
     */
    #[OA\Operation\Put(
        path: '/api/regions/{id}',
        tags: ['Region'],
        summary: 'Update the region',
        operationId: 'updateRegion',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Region ID',
                required: true,
                schema: new OA\Schema(type: 'integer', example: 1),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                properties: [
                    new OA\Property(property: 'name', schema: new OA\Schema(type: 'string', description: 'Region name')),
                    new OA\Property(
                        property: 'therapist_limit',
                        schema: new OA\Schema(type: 'integer', description: 'Therapist limit', minimum: 0),
                    ),
                    new OA\Property(
                        property: 'phc_worker_limit',
                        schema: new OA\Schema(type: 'integer', description: 'PHC worker limit', minimum: 0),
                    ),
                ],
            ),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Region updated successfully',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean', example: true)),
                        new OA\Property(
                            property: 'message',
                            schema: new OA\Schema(type: 'string', example: 'success_message.update.region'),
                        ),
                    ],
                ),
            ),
            new OA\Response(
                response: 400,
                description: 'Bad request',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean', example: false)),
                        new OA\Property(property: 'message', schema: new OA\Schema(type: 'string', example: 'Validation failed')),
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Authentication is required'),
            new OA\Response(response: 404, description: 'Region not found'),
            new OA\Response(
                response: 500,
                description: 'Internal server error',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean', example: false)),
                        new OA\Property(property: 'message', schema: new OA\Schema(type: 'string', example: 'Something went wrong')),
                    ],
                ),
            ),
        ],
    )]
    public function update(Request $request, Region $region)
    {
        $country = Auth::user()->country;

        if (empty($country)) {
            abort(403, 'common.no.permission');
        }

        $validatedData = $request->validate([
            'name' => 'required|string|max:255',
            'therapist_limit' => 'required|integer|min:0',
            'phc_worker_limit' => 'required|integer|min:0',
        ]);

        $countryLimitation = LimitationHelper::countryLimitation($country->id);
        $regionLimitation = LimitationHelper::regionLimitation($region);
        $remainingTherapistLimitExcluded = $countryLimitation['remaining_therapist_limit'] + $region->therapist_limit;

        if ($validatedData['therapist_limit'] > $remainingTherapistLimitExcluded) {
            return response()->json([
                'message' => 'error.region.therapist_limit.greater_than.country.therapist_limit',
                'translate_params' => [
                    'allocated_therapist_limit' => $countryLimitation['allocated_therapist_limit'],
                    'remaining_therapist_limit' => $remainingTherapistLimitExcluded,
                    'therapist_limit_used' => $countryLimitation['therapist_limit_used'] - $region->therapist_limit,
                ]
            ], 422);
        }

        if ($validatedData['therapist_limit'] < $regionLimitation['therapist_limit_used']) {
            return response()->json([
                'message' => 'error.region.therapist_limit.less_than.provinces.total.therapist_limit',
                'translate_params' => [
                    'therapist_limit_used' => $countryLimitation['therapist_limit_used'],
                ]
            ], 422);
        }

        if ($validatedData['phc_worker_limit'] > $countryLimitation['remaining_phc_worker_limit'] + $country->phc_worker_limit) {
            return response()->json([
                'message' => 'error.region.phc_worker_limit.greater_than.country.phc_worker_limit',
                'translate_params' => [
                    'allocated_phc_worker_limit' => $countryLimitation['allocated_phc_worker_limit'],
                    'remaining_phc_worker_limit' => $countryLimitation['remaining_phc_worker_limit'] + $country->phc_worker_limit,
                    'phc_worker_limit_used' => $countryLimitation['phc_worker_limit_used'] - $country->phc_worker_limit,
                ]
            ], 422);
        }

        if ($validatedData['phc_worker_limit'] < $regionLimitation['phc_worker_limit_used']) {
            return response()->json([
                'message' => 'error.region.phc_worker_limit.less_than.provinces.total.phc_worker_limit',
                'translate_params' => [
                    'phc_worker_limit_used' => $countryLimitation['phc_worker_limit_used'],
                ]
            ], 422);
        }

        $region->update($validatedData);

        return response()->json(['message' => 'region.success_message.update'], 200);
    }

    /**
     * @param \App\Models\Region $region
     * @return \Illuminate\Http\JsonResponse
     */
    #[OA\Operation\Delete(
        path: '/api/regions/{id}',
        tags: ['Region'],
        summary: 'Delete region',
        operationId: 'deleteRegion',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Region ID',
                required: true,
                schema: new OA\Schema(type: 'integer', example: 1),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Region deleted successfully',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean', example: true)),
                        new OA\Property(
                            property: 'message',
                            schema: new OA\Schema(type: 'string', example: 'success_message.delete.region'),
                        ),
                    ],
                ),
            ),
            new OA\Response(
                response: 400,
                description: 'Bad request',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean', example: false)),
                        new OA\Property(property: 'message', schema: new OA\Schema(type: 'string', example: 'Validation failed')),
                    ],
                ),
            ),
            new OA\Response(response: 401, description: 'Authentication is required'),
            new OA\Response(
                response: 404,
                description: 'Region not found',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean', example: false)),
                        new OA\Property(property: 'message', schema: new OA\Schema(type: 'string', example: 'Region not found')),
                    ],
                ),
            ),
            new OA\Response(
                response: 500,
                description: 'Internal server error',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean', example: false)),
                        new OA\Property(property: 'message', schema: new OA\Schema(type: 'string', example: 'Something went wrong')),
                    ],
                ),
            ),
        ],
    )]
    public function destroy(Region $region)
    {
        $regionId = $region->id;
        $country = $region->country;
        $clinicIds = $region->clinics->pluck('id')->toArray();
        $phcServiceIds = $region->phcServices->pluck('id')->toArray();

        $combinedUsers = User::where(function($query) use ($clinicIds, $phcServiceIds, $regionId) {
            $query->whereIn('clinic_id', $clinicIds)
                ->orWhereIn('phc_service_id', $phcServiceIds)
                ->orWhereHas('regions', fn($q) => $q->where('region_id', $regionId));
        })->get();

        foreach ($combinedUsers as $user) {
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

            UserSurvey::where('user_id', $user->id)->delete();
            $user->delete();
        }

        JsonColumnHelper::removeFromJsonColumn(MfaSetting::class, 'region_ids', [$regionId]);
        JsonColumnHelper::removeFromJsonColumn(Survey::class, 'region', [$regionId]);

        // Phone service
        Http::post(
            env('PHONE_SERVICE_URL') . '/data-clean-up/phones/bulk-delete',
            ['clinic_ids' => array_merge(
                $region->clinics->pluck('id')->toArray(),
                $region->phcServices->pluck('id')->toArray()
            )]
        );

        // Therapist service
        Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->post(env('THERAPIST_SERVICE_URL') . '/data-clean-up/users/delete', [
                'entity_name' => 'region',
                'entity_id' => $regionId,
            ]);

        // Patient service
        Http::withHeaders([
            'Authorization' => 'Bearer ' . Forwarder::getAccessToken(
                Forwarder::PATIENT_SERVICE,
                $country->iso_code
            ),
            'country' => $country->iso_code,
        ])
            ->post(env('PATIENT_SERVICE_URL') . '/data-clean-up/users/delete', [
                'entity_name' => 'region',
                'entity_id' => $regionId,
            ]);

        $region->forceDelete();

        return response()->json(['message' => 'region.success_message.delete'], 200);
    }

    /**
     * Get the region limitation.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getLimitation(Request $request)
    {
        $regionId = $request->input('region_id');

        if ($regionId) {
            $region = Region::findOrFail($regionId);
        } else {
            $region = Auth::user()->region;
        }

        return response()->json(['data' => LimitationHelper::regionLimitation($region)], 200);
    }

    public function getRegionByCountry(Request $request)
    {
        $searchValue = $request->input('search_value');
        $pageSize = $request->input('page_size');
        $query = Auth::user()->country->regions();
        if ($searchValue) {
            $query->where('name', 'like', '%' . $searchValue . '%');
        }

        if ($pageSize) {
            $regions = $query->paginate($pageSize);

            return response()->json([
                'data' => RegionResource::collection($regions),
                'total' => $regions->total(),
                'current_page' => $regions->currentPage()
            ], 200);
        }

        return response()->json(['data' => RegionResource::collection($query->get())]);
    }

    public function getRegionByRegionalAdmin()
    {
        $regions = Auth::user()->regions;

        return response()->json(['data' => RegionResource::collection($regions)]);
    }

    /**
     * Retrieve the list of limitations for all regions within the authenticated user's country.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function countryRegionLimitations()
    {
        $country = Auth::user()->country;

        $regions = $country->regions;

        $data = [];

        foreach ($regions as $region) {
            $regionLimitation = LimitationHelper::regionLimitation($region);

            $data[] = [
                'id' => $region->id,
                'name' => $region->name,
                'therapist_limit_used' => $regionLimitation['therapist_limit_used'],
                'remaining_therapist_limit' => $regionLimitation['remaining_therapist_limit'],
                'phc_worker_limit_used' => $regionLimitation['phc_worker_limit_used'],
                'remaining_phc_worker_limit' => $regionLimitation['remaining_phc_worker_limit'],
            ];
        }

        return response()->json(['data' => $data], 200);
    }


    /**
     * Get the counts of entities related to a specific region.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getEntitiesByRegionId(Region $region)
    {
        $region->load([
            'users',
            'provinces',
            'clinics',
            'phcServices',
        ]);

        $country = $region->country;

        $clinicIds = $region->clinics->pluck('id');
        $phcServiceIds = $region->phcServices->pluck('id');

        $region->rehab_service_admin_count = User::whereIn('clinic_id', $clinicIds)
            ->where('type', User::ADMIN_GROUP_CLINIC_ADMIN)
            ->count();

        $region->regional_admin_count = $region->users->count();

        $region->phc_service_admin_count = User::whereIn('phc_service_id', $phcServiceIds)
            ->where('type', User::ADMIN_GROUP_PHC_SERVICE_ADMIN)
            ->count();

        $therapistPortalAccessToken = Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE);
        $patientPortalAccessToken = Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $country->iso_code);

        $responses = Http::pool(fn (Pool $pool) => [
            $pool->as('therapist')->withToken($therapistPortalAccessToken)->get(
                env('THERAPIST_SERVICE_URL') . '/data-clean-up/users/count',
                [
                    'entity_name' => 'region',
                    'entity_id' => $region->id,
                    'user_type' => User::GROUP_THERAPIST,
                ]
            ),
            $pool->as('phc_worker')->withToken($therapistPortalAccessToken)->get(
                env('THERAPIST_SERVICE_URL') . '/data-clean-up/users/count',
                [
                    'entity_name' => 'region',
                    'entity_id' => $region->id,
                    'user_type' => User::GROUP_PHC_WORKER,
                ]
            ),
            $pool->as('patient')->withToken($patientPortalAccessToken)->withHeaders(['country' => $country->iso_code])->get(
                env('PATIENT_SERVICE_URL') . '/data-clean-up/users/count',
                [
                    'entity_name' => 'region',
                    'entity_id' => $region->id,
                ]
            ),
        ]);

        $responses['therapist']->throw();
        $responses['phc_worker']->throw();
        $responses['patient']->throw();

        $region->therapist_count = $responses['therapist']->json('data', 0);
        $region->phc_worker_count = $responses['phc_worker']->json('data', 0);
        $region->patient_count = $responses['patient']->json('data', 0);

        return response()->json([
            'data' => new EntitiesByRegionResource($region),
        ]);
    }
}
