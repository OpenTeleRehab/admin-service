<?php

namespace App\Http\Controllers;

use App\Helpers\JsonColumnHelper;
use App\Helpers\KeycloakHelper;
use App\Http\Resources\PhcServiceResource;
use App\Jobs\SyncUserRegionProvince;
use App\Jobs\ApplyUserMfaSetting;
use App\Models\PhcService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Helpers\LimitationHelper;
use App\Http\Resources\EntitiesByPhcServiceResource;
use App\Models\Province;
use App\Models\Forwarder;
use App\Models\MfaSetting;
use App\Models\Survey;
use App\Models\User;
use App\Models\UserSurvey;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenApi\Spec as OA;

class PhcServiceController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     */
    #[OA\Operation\Get(
        path: '/api/phc-service',
        tags: ['PHC Service'],
        summary: 'List of phc services',
        operationId: 'getPhcServices',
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
                                    new OA\Property(property: 'region_id', schema: new OA\Schema(type: 'integer', example: 1)),
                                    new OA\Property(property: 'province_id', schema: new OA\Schema(type: 'integer', example: 1)),
                                    new OA\Property(property: 'name', schema: new OA\Schema(type: 'string', example: 'Province Name')),
                                    new OA\Property(
                                        property: 'phone_number',
                                        schema: new OA\Schema(type: 'string', example: '1234567890'),
                                    ),
                                    new OA\Property(property: 'phc_worker_limit', schema: new OA\Schema(type: 'integer', example: 15)),
                                ],
                            )),
                        ),
                    ],
                ),
            ),
        ],
    )]
    public function index(Request $request)
    {
        $searchValue = $request->input('search_value');
        $pageSize = $request->input('page_size');

        $query = $this->scopedQuery();

        if ($searchValue) {
            $query->where('phc_services.name', 'like', '%' . $searchValue . '%');
        }

        if ($request->has('filters')) {
            $filters = $request->input('filters');
            $query->where(function ($query) use ($filters) {
                foreach ($filters as $filter) {
                    $filterObj = json_decode($filter);
                    if ($filterObj->columnName === 'province') {
                        $query->where('province_id', $filterObj->value);
                    } elseif ($filterObj->columnName === 'region') {
                        $query->whereHas('province.region', function ($q) use ($filterObj) {
                            $q->where('id', $filterObj->value);
                        });
                    } elseif ($filterObj->columnName === 'phc_worker_limit') {
                        $query->where('phc_worker_limit', $filterObj->value);
                    } else {
                        $query->where('phc_services.' . $filterObj->columnName, 'like', '%' .  $filterObj->value . '%');
                    }
                }
            });
        }

        $phcServices = $query->paginate($pageSize);

        return response()->json(['data' => PhcServiceResource::collection($phcServices), 'total' => $phcServices->total(), 'current_page' => $phcServices->currentPage()]);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/phc-service',
        tags: ['PHC Service'],
        summary: 'Create a phc service',
        operationId: 'createPhcService',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                required: ['name', 'province_id', 'phone_number', 'dial_code', 'phc_worker_limit'],
                properties: [
                    new OA\Property(property: 'name', schema: new OA\Schema(type: 'string', description: 'Phc service name')),
                    new OA\Property(property: 'province_id', schema: new OA\Schema(type: 'integer', description: 'Province id')),
                    new OA\Property(property: 'phone_number', schema: new OA\Schema(type: 'string', description: 'Phone number')),
                    new OA\Property(property: 'dial_code', schema: new OA\Schema(type: 'string', description: 'Dial code')),
                    new OA\Property(
                        property: 'phc_worker_limit',
                        schema: new OA\Schema(type: 'integer', description: 'PHC worker limit', minimum: 1),
                    ),
                ],
            ),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Successful operation',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean')),
                        new OA\Property(property: 'message', schema: new OA\Schema(type: 'string')),
                    ],
                ),
            ),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 401, description: 'Authentication is required'),
            new OA\Response(response: 404, description: 'Resource not found'),
        ],
    )]
    public function store(Request $request)
    {
        $validatedData = $request->validate([
            'name' => 'required|string|max:255',
            'province_id' => 'required|integer',
            'phone_number' => 'required|string|max:20',
            'dial_code' => 'required|string|max:10',
            'phc_worker_limit' => 'required|integer|min:1',
        ]);
        $province = Province::findOrFail($validatedData['province_id']);
        $provinceLimitation = LimitationHelper::provinceLimitation($province->id);

        if ($validatedData['phc_worker_limit'] > $provinceLimitation['remaining_phc_worker_limit']) {
            abort(422, 'error.phc_service.phc_worker_limit.greater_than.province.phc_worker_limit');
        }

        PhcService::create($validatedData);

        return response()->json(['message' => 'phc_service.success_message.add'], 201);
    }

    /**
     * @param int $id
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function show($id)
    {
        $phcService = $this->scopedQuery()->findOrFail($id);

        return response()->json(['data' => new PhcServiceResource($phcService)]);
    }

    /**
     * PHC services visible to the authenticated user.
     */
    private function scopedQuery()
    {
        $user = Auth::user();
        $limitRegionIds = $user->regions->pluck('id')->toArray();

        if ($user->region_id) {
            $limitRegionIds[] = $user->region_id;
        }

        $limitRegionIds = array_unique($limitRegionIds);

        return PhcService::whereHas('province', function ($query) use ($limitRegionIds) {
            $query->whereIn('region_id', $limitRegionIds);
        });
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Province $province
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/phc-service/{id}',
        tags: ['PHC Service'],
        summary: 'Update the phc service',
        operationId: 'updatePhcService',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType\Json(
                required: ['name', 'province_id', 'phone_number', 'dial_code', 'phc_worker_limit'],
                properties: [
                    new OA\Property(property: 'name', schema: new OA\Schema(type: 'string', description: 'PHC service name')),
                    new OA\Property(property: 'province_id', schema: new OA\Schema(type: 'integer', description: 'Province id')),
                    new OA\Property(property: 'phone_number', schema: new OA\Schema(type: 'string', description: 'Phone number')),
                    new OA\Property(property: 'dial_code', schema: new OA\Schema(type: 'string', description: 'Dial code')),
                    new OA\Property(
                        property: 'phc_worker_limit',
                        schema: new OA\Schema(type: 'integer', description: 'PHC worker limit', minimum: 1),
                    ),
                ],
            ),
        ),
        responses: [
            new OA\Response(
                response: 200,
                description: 'Successful operation',
                content: new OA\MediaType\Json(
                    properties: [
                        new OA\Property(property: 'success', schema: new OA\Schema(type: 'boolean')),
                        new OA\Property(property: 'message', schema: new OA\Schema(type: 'string')),
                    ],
                ),
            ),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 401, description: 'Authentication is required'),
            new OA\Response(response: 404, description: 'Resource not found'),
        ],
    )]
    public function update(Request $request, PhcService $phcService)
    {
        $validatedData = $request->validate([
            'name' => 'required|string|max:255',
            'province_id' => 'required|integer',
            'phone_number' => 'required|string|max:20',
            'dial_code' => 'required|string|max:10',
            'phc_worker_limit' => 'required|integer|min:1',
        ]);

        $province = Province::findOrFail($validatedData['province_id']);
        $provinceLimitation = LimitationHelper::provinceLimitation($province->id);
        $totalPhcWorker = $this->countPhcWorker($phcService->id);

        if ($totalPhcWorker > $validatedData['phc_worker_limit']) {
            abort(422, 'error.province.phc_worker_limit.less_than.total.phc_service.phc_worker_limit');
        }

        if ($validatedData['phc_worker_limit'] > $provinceLimitation['remaining_phc_worker_limit'] + $province->phc_worker_limit) {
            return response()->json([
                'message' => 'error.phc_service.phc_worker_limit.greater_than.province.phc_worker_limit',
                'translate_params' => [
                    'allocated_phc_worker_limit' => $provinceLimitation['allocated_phc_worker_limit'],
                    'remaining_phc_worker_limit' => $provinceLimitation['remaining_phc_worker_limit'] + $province->phc_worker_limit,
                    'phc_worker_limit_used' => $provinceLimitation['phc_worker_limit_used'] - $province->phc_worker_limit,
                ]
            ], 422);
        }

        $phcService->update($validatedData);

        if ($phcService->wasChanged('province_id')) {
            User::where('type', User::ADMIN_GROUP_PHC_SERVICE_ADMIN)
                ->where('phc_service_id', $phcService->id)
                ->update(['region_id' => Province::find($phcService->province_id)?->region_id]);

            $phcServiceAdminIds = User::where('type', User::ADMIN_GROUP_PHC_SERVICE_ADMIN)
                ->where('phc_service_id', $phcService->id)
                ->pluck('id')
                ->all();

            ApplyUserMfaSetting::dispatchIf(!empty($phcServiceAdminIds), $phcServiceAdminIds);

            SyncUserRegionProvince::dispatch(SyncUserRegionProvince::ENTITY_PHC_SERVICE, $phcService->id);
        }

        return response()->json(['message' => 'phc_service.success_message.update'], 200);
    }

    /**
     * @param \App\Models\Language $language
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/phc-service/{id}',
        tags: ['PHC Service'],
        summary: 'Delete PHC Service',
        operationId: 'deletePhcService',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'PHC Service id',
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
    public function destroy(PhcService $phcService)
    {
        $phcServiceId = $phcService->id;
        $country = $phcService->province->region->country;

        $adminUsers = User::where('phc_service_id', $phcServiceId)->get();

        foreach ($adminUsers as $user) {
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

        JsonColumnHelper::removeFromJsonColumn(MfaSetting::class, 'phc_service_ids', [$phcServiceId]);
        JsonColumnHelper::removeFromJsonColumn(Survey::class, 'phc_service', [$phcServiceId]);

        $responses = Http::pool(fn (Pool $pool) => [
            $pool->as('therapist')->withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                ->post(env('THERAPIST_SERVICE_URL') . '/data-clean-up/users/delete', [
                    'entity_name' => 'phc_service',
                    'entity_id' => $phcServiceId,
                ]),
            $pool->as('patient')->withHeaders([
                'Authorization' => 'Bearer ' . Forwarder::getAccessToken(
                    Forwarder::PATIENT_SERVICE,
                    $country->iso_code
                ),
                'country' => $country->iso_code,
            ])
                ->post(env('PATIENT_SERVICE_URL') . '/data-clean-up/users/delete', [
                    'entity_name' => 'phc_service',
                    'entity_id' => $phcServiceId,
                ]),
            $pool->as('phone')->post(
                env('PHONE_SERVICE_URL') . '/data-clean-up/phones/bulk-delete',
                ['clinic_ids' => [$phcServiceId]]
            ),
        ]);

        if (!$responses['therapist']->successful()) {
            Log::error("Therapist deletion failed. Status: {$responses['therapist']->status()}");
        }

        if (!$responses['patient']->successful()) {
            Log::error("Patient deletion failed. Status: {$responses['patient']->status()}");
        }

        $phcService->forceDelete();

        return response()->json(['message' => 'phc_service.success_message.delete'], 200);
    }

    /**
     * @param Request $request
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/phc-service/phc-worker-limit/count/by-province',
        tags: ['PHC Service'],
        summary: 'Total PHC worker limit by province',
        operationId: 'totalPhcWorkerLimit',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'province_id',
                in: 'query',
                description: 'Province id',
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
    public function countPhcWorkerLimitByProvince(Request $request)
    {
        $provinceId = $request->input('provinceId');
        $query = PhcService::where('province_id', $provinceId);
        if ($request->has('phcServiceId')) {
            $phcServiceId = $request->input('phcServiceId');
            $query->where('id', '!=', $phcServiceId);
        }

        $phcWorkerLimitTotal = $query->sum('phc_worker_limit');

        return [
            'success' => true,
            'data' => $phcWorkerLimitTotal
        ];
    }

    /**
     * Get PHC Services by province.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getByProvince(Request $request)
    {
        $province = Province::findOrFail($request->input('province_id'));
        $phcServices = $province->phcServices;

        return response()->json(['data' => PhcServiceResource::collection($phcServices)], 200);
    }

    /**
     * Get the PHC services associated with the user's region.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getOptionList()
    {
        if (Auth::user()->country_id) {
            $phcServices = PhcService::with('province')->whereHas('province.region', function ($q) {
                $q->where('country_id', Auth::user()->country_id);
            })->get();
        } else {
            $phcServices = PhcService::all();
        }

        return response()->json(['data' => $phcServices], 200);
    }

    /**
     * @param Request $request
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/phc-services/count-phc-worker',
        tags: ['PHC Service'],
        summary: 'Total PHC worker by PHC service',
        operationId: 'totalPhcWorkerByPhcService',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function countPhcWorkerByPhcService(Request $request)
    {
        $phcServiceId = Auth::user()->phc_service_id ?? $request->input('phc_service_id');

        $phcWorkerData = $this->countPhcWorker($phcServiceId);

        return [
            'success' => true,
            'data' => $phcWorkerData
        ];
    }

    private function countPhcWorker($phcServiceId)
    {
        $phcWorkerData = [];
        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/phc-workers/count-by-phc-service', [
                'phc_service_id' => $phcServiceId
            ]);

        if (!empty($response) && $response->successful()) {
            $phcWorkerData = $response->json();
        }

        return $phcWorkerData['data'] ?? 0;
    }

    /**
     * Get the counts of entities related to a specific phc service.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getEntitiesByPhcServiceId(PhcService $phcService)
    {
        $phcService->load(['users']);

        $country = $phcService->province->region->country;
        $therapistPortalAccessToken = Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE);
        $patientPortalAccessToken = Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $country->iso_code);

        $responses = Http::pool(fn (Pool $pool) => [
            $pool->as('phc_worker')->withToken($therapistPortalAccessToken)->get(
                env('THERAPIST_SERVICE_URL') . '/data-clean-up/users/count',
                [
                    'entity_name' => 'phc_service',
                    'entity_id' => $phcService->id,
                    'user_type' => User::GROUP_PHC_WORKER,
                ]
            ),
            $pool->as('patient')->withToken($patientPortalAccessToken)->withHeaders(['country' => $country->iso_code])->get(
                env('PATIENT_SERVICE_URL') . '/data-clean-up/users/count',
                [
                    'entity_name' => 'phc_service',
                    'entity_id' => $phcService->id,
                ]
            )
        ]);

        $responses['phc_worker']->throw();
        $responses['patient']->throw();

        $phcService->phc_worker_count = $responses['phc_worker']->json('data', 0);
        $phcService->patient_count = $responses['patient']->json('data', 0);

        return response()->json([
            'data' => new EntitiesByPhcServiceResource($phcService),
        ]);
    }

    /**
     * Get PHC Service by id.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function getById(Request $request)
    {
        $phcService = PhcService::find($request->input('id'));
        if (!$phcService) {
            return response()->json(['message' => 'PHC Service not found'], 404);
        }

        return new PhcServiceResource($phcService);
    }
}
