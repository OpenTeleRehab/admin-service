<?php

namespace App\Http\Controllers;

use App\Helpers\JsonColumnHelper;
use App\Models\User;
use App\Models\Clinic;
use App\Models\Country;
use Illuminate\Http\Request;
use App\Helpers\KeycloakHelper;
use App\Helpers\LimitationHelper;
use Illuminate\Support\Facades\Http;
use App\Http\Resources\CountryResource;
use App\Http\Resources\EntitiesByCountryResource;
use App\Models\Forwarder;
use App\Models\MfaSetting;
use App\Models\PhcService;
use App\Models\Survey;
use App\Models\UserSurvey;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use OpenApi\Spec as OA;

class CountryController extends Controller
{
    /**
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/country',
        tags: ['Country'],
        summary: 'Lists all countries',
        operationId: 'countryList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(name: 'page', in: 'query', description: 'Page number (used with page_size)', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'page_size', in: 'query', description: 'Items per page; omit to list all', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function index(Request $request)
    {
        if ($request->has('page_size')) {
            $countries = Country::query()->paginate($request->integer('page_size'), ['*'], 'page', $request->integer('page', 1));
            return [
                'success' => true,
                'data' => CountryResource::collection($countries),
                'total' => $countries->total(),
                'current_page' => $countries->currentPage(),
            ];
        }

        $countries = Country::all();

        return [
            'success' => true,
            'data' => CountryResource::collection($countries),
        ];
    }

    /**
     * @param \App\Models\Country $country
     *
     * @return \Illuminate\Http\JsonResponse
     */
    #[OA\Operation\Get(
        path: '/api/country/{country}',
        summary: 'Get a single country',
        description: 'Returns a single country by ID',
        operationId: 'getCountryById',
        tags: ['Countries'],
        parameters: [
            new OA\Parameter(
                name: 'country',
                in: 'path',
                description: 'ID of the country to retrieve',
                required: true,
                schema: new OA\Schema(type: 'integer', format: 'int64'),
            ),
        ],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Successful operation',
                content: new OA\MediaType\Json(
                    type: 'object',
                    properties: [
                        new OA\Property(property: 'data', schema: new OA\Schema(type: 'object', description: 'Country resource')),
                    ],
                ),
            ),
            new OA\Response(
                response: 404,
                description: 'Country not found',
                content: new OA\MediaType\Json(
                    type: 'object',
                    properties: [
                        new OA\Property(
                            property: 'message',
                            schema: new OA\Schema(type: 'string', example: 'No query results for model [App\\\\Models\\\\Country] 1'),
                        ),
                    ],
                ),
            ),
        ],
    )]
    public function show(Country $country)
    {
        return response()->json(['data' => new CountryResource($country)], 200);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|void
     */
    #[OA\Operation\Post(
        path: '/api/country',
        tags: ['Country'],
        summary: 'Create country',
        operationId: 'createCountry',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'name',
                in: 'query',
                description: 'Country name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'iso_code',
                in: 'query',
                description: 'ISO code',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'phone_code',
                in: 'query',
                description: 'Phone code',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'language_id',
                in: 'query',
                description: 'Language id',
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
            new OA\Parameter(
                name: 'phc_worker_limit',
                in: 'query',
                description: 'Phc worker limit',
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
            'iso_code' => 'required|string|max:10|unique:countries,iso_code',
            'name' => 'required|string|max:60',
            'phone_code' => 'required|string|max:10',
            'language_id' => 'nullable|exists:languages,id',
            'therapist_limit' => 'required|integer|min:0',
            'phc_worker_limit' => 'required|integer|min:0',
        ], [
            'iso_code.unique' => 'error_message.country_exists',
        ]);

        $orgLimitation = LimitationHelper::orgLimitation();

        if ($validatedData['therapist_limit'] > $orgLimitation['remaining_therapist_limit']) {
            abort(422, 'error.country.therapist_limit.greater_than.org_therapist_limit');
        }

        if ($validatedData['phc_worker_limit'] > $orgLimitation['remaining_phc_worker_limit']) {
            abort(422, 'error.country.phc_worker_limit.more_than.org_phc_worker_limit');
        }

        Country::create($validatedData);

        return response()->json(['success' => true, 'message' => 'success_message.country_add'], 200);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Country $country
     *
     * @return array|void
     */
    #[OA\Operation\Put(
        path: '/api/country/{id}',
        tags: ['Country'],
        summary: 'Update country',
        operationId: 'updateCountry',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Country id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'name',
                in: 'query',
                description: 'Country name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'iso_code',
                in: 'query',
                description: 'ISO code',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'phone_code',
                in: 'query',
                description: 'Phone code',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'language_id',
                in: 'query',
                description: 'Language id',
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
            new OA\Parameter(
                name: 'phc_worker_limit',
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
    public function update(Request $request, Country $country)
    {
        $validatedData = $request->validate([
            'iso_code' => 'required|string|max:10|unique:countries,iso_code,' . $country->id,
            'name' => 'required|string|max:60',
            'phone_code' => 'required|string|max:10',
            'language_id' => 'nullable|exists:languages,id',
            'therapist_limit' => 'required|integer|min:0',
            'phc_worker_limit' => 'required|integer|min:0',
        ], [
            'iso_code.unique' => 'error_message.country_exists',
        ]);

        $orgLimitation = LimitationHelper::orgLimitation();
        $countryLimitation = LimitationHelper::countryLimitation($country->id);

        if ($validatedData['therapist_limit'] > $orgLimitation['remaining_therapist_limit'] + $country->therapist_limit) {
            abort(422, 'error.country.therapist_limit.greater_than.organization.therapist_limit');
        }

        if ($validatedData['therapist_limit'] < $countryLimitation['therapist_limit_used']) {
            abort(422, 'error.country.therapist_limit.less_than.region.theraist_limit');
        }

        if ($validatedData['phc_worker_limit'] > $orgLimitation['remaining_phc_worker_limit'] + $country->phc_worker_limit) {
            abort(422, 'error.country.phc_worker_limit.greater_than.organization.phc_worker_limit');
        }

        if ($validatedData['phc_worker_limit'] < $countryLimitation['phc_worker_limit_used']) {
            abort(422, 'error.country.phc_worker_limit.less_than.region.phc_worker_limit');
        }

        $country->update($validatedData);

        return ['success' => true, 'message' => 'success_message.country_update'];
    }

    /**
     * @param \App\Models\Country $country
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/country/{id}',
        tags: ['Country'],
        summary: 'Delete country',
        operationId: 'deleteCountry',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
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
    public function destroy(Country $country)
    {
        $countryId = $country->id;
        
        // Admin Users : Country Admin , Regional Admin , Rehab Service Admin , PHC Service Admin [Query By Country ID]
        $adminUsers = User::where('country_id', $countryId)->get();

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

        JsonColumnHelper::removeFromJsonColumn(MfaSetting::class, 'country_ids', [$countryId]);
        JsonColumnHelper::removeFromJsonColumn(Survey::class, 'country', [$countryId]);

        $responses = Http::pool(fn (Pool $pool) => [
            $pool->as('phone')->post(
                env('PHONE_SERVICE_URL') . '/data-clean-up/phones/bulk-delete',
                ['clinic_ids' => array_merge(
                        $country->clinics->pluck('id')->toArray(),
                        $country->regions->flatMap->phcServices->pluck('id')->toArray()
                    )
                ]
            ),
            $pool->as('therapist')->withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
                ->post(env('THERAPIST_SERVICE_URL') . '/data-clean-up/users/delete', [
                    'entity_name' => 'country',
                    'entity_id' => $countryId,
                ]),
            $pool->as('patient')->withHeaders([
                'Authorization' => 'Bearer ' . Forwarder::getAccessToken(
                    Forwarder::PATIENT_SERVICE,
                    $country->iso_code
                ),
                'country' => $country->iso_code,
            ])
                ->post(env('PATIENT_SERVICE_URL') . '/data-clean-up/users/delete', [
                    'entity_name' => 'country',
                    'entity_id' => $countryId,
                ])
        ]);

        if (!$responses['phone']->successful()) {
            Log::error("Phone deletion failed. Status: {$responses['phone']->status()}");
        }

        if (!$responses['therapist']->successful()) {
            Log::error("Therapist deletion failed. Status: {$responses['therapist']->status()}");
        }

        if (!$responses['patient']->successful()) {
            Log::error("Patient deletion failed. Status: {$responses['patient']->status()}");
        }

        $country->delete();

        return ['success' => true, 'message' => 'success_message.country_delete'];
    }

    /**
     * @return array
     */
    public function getDefinedCountries()
    {
        $json = Storage::get("country/countries.json");
        $data = json_decode($json, TRUE) ?? [];
        return [
            'success' => true,
            'data' => $data
        ];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return mixed
     */
    public function getCountryByClinicId(Request $request)
    {
        $serviceType = $request->input('service_type');
        if ($serviceType === PhcService::SERVICE_TYPE) {
            $phcService = PhcService::find($request->input('clinic_id'));
            $country = $phcService?->province?->region?->country;
        } else {
            $clinic = Clinic::find($request->input('clinic_id'));
            $country = $clinic?->province?->region?->country;
        }

        return ['success' => true, 'data' => $country];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function getCountryByIsoCode(Request $request)
    {
        $isoCode = $request->input('iso_code');
        $country = Country::where('iso_code', $isoCode)->first();

        if (!$country) {
            return response()->json(['message' => 'Country not found'], 404);
        }

        return ['success' => true, 'data' => $country];
    }

    /**
     * Get the remaining limit for a the country.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function limitation(Request $request)
    {
        $countryId = $request->query('country_id');

        return response()->json(['data' => LimitationHelper::countryLimitation($countryId)], 200);
    }

    /**
     * Get the counts of entities related to a specific country.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getEntitiesByCountryId(Country $country)
    {
        $country->load([
            'users',
            'regions.provinces',
            'regions.clinics',
            'regions.phcServices',
        ]);

        $therapistPortalAccessToken = Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE);
        $patientPortalAccessToken = Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $country->iso_code);

        $responses = Http::pool(fn (Pool $pool) => [
            $pool->as('therapist')->withToken($therapistPortalAccessToken)->get(
                env('THERAPIST_SERVICE_URL') . '/data-clean-up/users/count',
                [
                    'entity_name' => 'country',
                    'entity_id' => $country->id,
                    'user_type' => User::GROUP_THERAPIST,
                ]
            ),
            $pool->as('phc_worker')->withToken($therapistPortalAccessToken)->get(
                env('THERAPIST_SERVICE_URL') . '/data-clean-up/users/count',
                [
                    'entity_name' => 'country',
                    'entity_id' => $country->id,
                    'user_type' => User::GROUP_PHC_WORKER,
                ]
            ),
            $pool->as('patient')->withToken($patientPortalAccessToken)->withHeaders(['country' => $country->iso_code])->get(
                env('PATIENT_SERVICE_URL') . '/data-clean-up/users/count',
                [
                    'entity_name' => 'country',
                    'entity_id' => $country->id,
                ]
            ),
        ]);

        $responses['therapist']->throw();
        $responses['phc_worker']->throw();
        $responses['patient']->throw();

        $country->therapist_count = $responses['therapist']->json('data', 0);
        $country->phc_worker_count = $responses['phc_worker']->json('data', 0);
        $country->patient_count = $responses['patient']->json('data', 0);

        return response()->json([
            'data' => new EntitiesByCountryResource($country),
        ]);
    }
}
