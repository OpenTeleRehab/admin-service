<?php

namespace App\Http\Controllers;

use App\Helpers\KeycloakHelper;
use App\Jobs\ApplyUserMfaSetting;
use App\Http\Resources\UserResource;
use App\Models\Clinic;
use App\Models\EducationMaterial;
use App\Models\Exercise;
use App\Models\PhcService;
use App\Models\Questionnaire;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use OpenApi\Spec as OA;

class AdminController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/admin',
        tags: ['Admin'],
        summary: 'Lists all users',
        operationId: 'userList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'search_value',
                in: 'query',
                description: 'Search value',
                required: false,
                schema: new OA\Schema(type: 'string', default: ' '),
            ),
            new OA\Parameter(
                name: 'admin_type',
                in: 'query',
                description: 'Admin type',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'page_size',
                in: 'query',
                description: 'Limit',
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
    public function index(Request $request)
    {
        $data = $request->all();
        $query = User::select('users.*')
            ->leftJoin('countries', 'countries.id', 'users.country_id')
            ->leftJoin('clinics', 'clinics.id', 'users.clinic_id')
            ->leftJoin('phc_services', 'phc_services.id', 'users.phc_service_id')
            ->with(['phcService.province.region', 'clinic', 'country', 'region'])
            ->where('type', $data['admin_type'])
            ->where(function ($query) use ($data) {
                $query->where('first_name', 'like', '%' . $data['search_value'] . '%')
                    ->orWhere('last_name', 'like', '%' . $data['search_value'] . '%')
                    ->orWhere('email', 'like', '%' . $data['search_value'] . '%')
                    ->orWhere('countries.name', 'like', '%' . $data['search_value'] . '%')
                    ->orWhere('clinics.name', 'like', '%' . $data['search_value'] . '%')
                    ->orWhere('phc_services.name', 'like', '%' . $data['search_value'] . '%');
            });

        $authUser = Auth::user();
        if ($authUser->country_id) {
            $countryId = $authUser->country_id;
            $query->where('users.country_id', $countryId);
        }

        if ($authUser->type === User::ADMIN_GROUP_REGIONAL_ADMIN) {
            $regionIds = $authUser->regions()->pluck('regions.id')->toArray();
            $query->whereIn('users.region_id', $regionIds);
        } elseif ($authUser->region_id) {
            $query->where('users.region_id', $authUser->region_id);
        }
        if (isset($data['filters'])) {
            $filters = $request->input('filters');
            $query->where(function ($query) use ($filters) {
                foreach ($filters as $filter) {
                    $filterObj = json_decode($filter);
                    if ($filterObj->columnName === 'status') {
                        $query->where('enabled', $filterObj->value);
                    } elseif ($filterObj->columnName === 'country') {
                        $query->where('countries.id', $filterObj->value);
                    } elseif ($filterObj->columnName === 'clinic') {
                        $query->where('clinics.id', $filterObj->value);
                    } elseif ($filterObj->columnName === 'last_login') {
                        $dates = explode(' - ', $filterObj->value);
                        $startDate = date_create_from_format('d/m/Y', $dates[0]);
                        $endDate = date_create_from_format('d/m/Y', $dates[1]);
                        $startDate->format('Y-m-d');
                        $endDate->format('Y-m-d');
                        $query->whereDate('last_login', '>=', $startDate)
                            ->whereDate('last_login', '<=', $endDate);
                    } elseif ($filterObj->columnName === 'phc_service') {
                        $query->where('phc_service_id', $filterObj->value);
                    } elseif ($filterObj->columnName === 'region') {
                        $query->where(function ($query) use ($filterObj) {
                            $query->where('users.region_id', $filterObj->value)
                                ->orWhereHas('regions', function ($q) use ($filterObj) {
                                    $q->where('id', $filterObj->value);
                                });
                        });
                    } else {
                        $query->where($filterObj->columnName, 'like', '%' . $filterObj->value . '%');
                    }
                }
            });
        }

        $users = $query->paginate($data['page_size']);
        $info = [
            'current_page' => $users->currentPage(),
            'total_count' => $users->total(),
        ];
        return ['success' => true, 'data' => UserResource::collection($users), 'info' => $info];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|void
     */
    #[OA\Operation\Post(
        path: '/api/admin',
        tags: ['Admin'],
        summary: 'Create user',
        operationId: 'createUser',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'first_name',
                in: 'query',
                description: 'First name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'last_name',
                in: 'query',
                description: 'Last name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'type',
                in: 'query',
                description: 'Type',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'country_id',
                in: 'query',
                description: 'Country id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'clinic_id',
                in: 'query',
                description: 'Clinic id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'email',
                in: 'query',
                description: 'Email',
                required: true,
                schema: new OA\Schema(type: 'string'),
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
        $creatorRole = Auth::user()->type;
        $targetRole = $request->type;
        $roleCreators = [
            User::ADMIN_GROUP_SUPER_ADMIN => [User::ADMIN_GROUP_ORG_ADMIN],
            User::ADMIN_GROUP_ORG_ADMIN => [User::ADMIN_GROUP_ORG_ADMIN, User::ADMIN_GROUP_COUNTRY_ADMIN],
            User::ADMIN_GROUP_COUNTRY_ADMIN => [User::ADMIN_GROUP_REGIONAL_ADMIN],
            User::ADMIN_GROUP_REGIONAL_ADMIN => [
                User::ADMIN_GROUP_CLINIC_ADMIN,
                User::ADMIN_GROUP_PHC_SERVICE_ADMIN,
            ],
        ];

        abort_if(
            empty($roleCreators[$creatorRole]) || !in_array($targetRole, $roleCreators[$creatorRole], true),
            403,
            'You are not allowed to create this user type.'
        );

        $validatedData = $request->validate([
            'email' => 'required|email|unique:users,email',
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'type' => [
                'required',
                Rule::in([
                    User::ADMIN_GROUP_ORG_ADMIN,
                    User::ADMIN_GROUP_COUNTRY_ADMIN,
                    User::ADMIN_GROUP_REGIONAL_ADMIN,
                    User::ADMIN_GROUP_CLINIC_ADMIN,
                    User::ADMIN_GROUP_PHC_SERVICE_ADMIN,
                ]),
            ],

            'country_id' => [
                Rule::requiredIf(fn() => $request->type === User::ADMIN_GROUP_COUNTRY_ADMIN),
                'nullable',
                'exists:countries,id',
                function ($attribute, $value, $fail) use ($request) {
                    if ($request->type !== User::ADMIN_GROUP_COUNTRY_ADMIN) {
                        return;
                    }

                    $exists = User::where('type', User::ADMIN_GROUP_COUNTRY_ADMIN)
                        ->where('country_id', $value)
                        ->where(function ($query) {
                            $query->where('enabled', 1)
                                ->orWhere(function ($query) {
                                    $query->where('enabled', 0)
                                        ->whereNull('last_login');
                                });
                        })
                        ->exists();

                    if ($exists) {
                        $fail('error.country.in_used');
                    }
                },
            ],

            'region_ids' => [
                Rule::requiredIf(fn() => $request->type === User::ADMIN_GROUP_REGIONAL_ADMIN),
                'array',
            ],
            'region_ids.*' => ['exists:regions,id'],

            'region_id' => [
                Rule::requiredIf(fn() => in_array(
                    $request->type,
                    [User::ADMIN_GROUP_CLINIC_ADMIN, User::ADMIN_GROUP_PHC_SERVICE_ADMIN],
                    true
                )),
                'nullable',
                'exists:regions,id',
            ],

            'clinic_id' => [
                Rule::requiredIf(fn() => $request->type === User::ADMIN_GROUP_CLINIC_ADMIN),
                'nullable',
                'exists:clinics,id',
            ],

            'phc_service_id' => [
                Rule::requiredIf(fn() => $request->type === User::ADMIN_GROUP_PHC_SERVICE_ADMIN),
                'nullable',
                'exists:phc_services,id',
            ],
        ], [
            'email.unique' => 'error_message.email_exists',
        ]);

        try {
            DB::beginTransaction();

            $validatedData = $this->setRegionFromEntity($validatedData, $request->type);

            $user = User::create($validatedData);

            // Attach regions to regional admin
            if (!empty($validatedData['region_ids'])) {
                $user->regions()->sync($validatedData['region_ids']);
            }

            if (!$user) {
                return ['success' => false, 'message' => 'error_message.user_add'];
            }

            KeycloakHelper::createUser($user, null, false, $validatedData['type']);

            DB::commit();

            ApplyUserMfaSetting::dispatch([$user->id]);

            return ['success' => true, 'message' => 'success_message.user_add'];
        } catch (\Exception $e) {
            $token = KeycloakHelper::getKeycloakAccessToken();

            $userUrl = KeycloakHelper::getUserUrl() . '?email=' . $validatedData['email'];
            $response = Http::withToken($token)->get($userUrl);

            if ($response->successful()) {
                $keyCloakUsers = $response->json();
                if (!empty($keyCloakUsers)) {
                    KeycloakHelper::deleteUser($token, KeycloakHelper::getUserUrl() . '/' . $keyCloakUsers[0]['id']);
                }
            }

            DB::rollBack();

            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param int $id
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/admin/{id}',
        tags: ['Admin'],
        summary: 'Update user',
        operationId: 'updateUser',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'first_name',
                in: 'query',
                description: 'First name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'last_name',
                in: 'query',
                description: 'Last name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'type',
                in: 'query',
                description: 'Type',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'country_id',
                in: 'query',
                description: 'Country id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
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
    public function update(Request $request, $id)
    {
        $creatorRole = Auth::user()->type;
        $targetRole = $request->type;
        $roleCreators = [
            User::ADMIN_GROUP_SUPER_ADMIN => [User::ADMIN_GROUP_ORG_ADMIN],
            User::ADMIN_GROUP_ORG_ADMIN => [User::ADMIN_GROUP_ORG_ADMIN, User::ADMIN_GROUP_COUNTRY_ADMIN],
            User::ADMIN_GROUP_COUNTRY_ADMIN => [User::ADMIN_GROUP_REGIONAL_ADMIN],
            User::ADMIN_GROUP_REGIONAL_ADMIN => [
                User::ADMIN_GROUP_CLINIC_ADMIN,
                User::ADMIN_GROUP_PHC_SERVICE_ADMIN,
            ],
        ];

        abort_if(
            empty($roleCreators[$creatorRole]) || !in_array($targetRole, $roleCreators[$creatorRole], true),
            403,
            'You are not allowed to create this user type.'
        );

        $validatedData = $request->validate([
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'type' => [
                'required',
                Rule::in([
                    User::ADMIN_GROUP_ORG_ADMIN,
                    User::ADMIN_GROUP_COUNTRY_ADMIN,
                    User::ADMIN_GROUP_REGIONAL_ADMIN,
                    User::ADMIN_GROUP_CLINIC_ADMIN,
                    User::ADMIN_GROUP_PHC_SERVICE_ADMIN,
                ]),
            ],

            'country_id' => [
                Rule::requiredIf(fn() => $request->type === User::ADMIN_GROUP_COUNTRY_ADMIN),
                'nullable',
                'exists:countries,id',
                function ($attribute, $value, $fail) use ($request, $id) {
                    if ($request->type !== User::ADMIN_GROUP_COUNTRY_ADMIN) {
                        return;
                    }

                    $exists = User::where('type', User::ADMIN_GROUP_COUNTRY_ADMIN)
                        ->where('country_id', $value)
                        ->where('id', '<>', $id)
                        ->where(function ($query) {
                            $query->where('enabled', 1)
                                ->orWhere(function ($query) {
                                    $query->where('enabled', 0)
                                        ->whereNull('last_login');
                                });
                        })
                        ->exists();

                    if ($exists) {
                        $fail('error.country.in_used');
                    }
                },
            ],

            'region_ids' => [
                Rule::requiredIf(fn() => $request->type === User::ADMIN_GROUP_REGIONAL_ADMIN),
                'array',
            ],
            'region_ids.*' => ['exists:regions,id'],

            'region_id' => [
                Rule::requiredIf(fn() => in_array(
                    $request->type,
                    [User::ADMIN_GROUP_CLINIC_ADMIN, User::ADMIN_GROUP_PHC_SERVICE_ADMIN],
                    true
                )),
                'nullable',
                'exists:regions,id',
            ],

            'clinic_id' => [
                Rule::requiredIf(fn() => $request->type === User::ADMIN_GROUP_CLINIC_ADMIN),
                'nullable',
                'exists:clinics,id',
            ],

            'phc_service_id' => [
                Rule::requiredIf(fn() => $request->type === User::ADMIN_GROUP_PHC_SERVICE_ADMIN),
                'nullable',
                'exists:phc_services,id',
            ],
        ]);

        DB::beginTransaction();

        try {
            $user = User::findOrFail($id);
            $validatedData = $this->setRegionFromEntity($validatedData, $request->type);
            $user->update($validatedData);

            if ($user->wasChanged(['first_name', 'last_name'])) {
                $isKeycloakUpdated = KeycloakHelper::updateUser($user->email, [
                    'firstName' => $user->first_name,
                    'lastName' => $user->last_name,
                ]);

                if (!$isKeycloakUpdated) {
                    throw new \Exception('error_message.user_update');
                }
            }

            // Type and location decide which MFA setting applies to the user.
            $mfaScopeChanged = $user->wasChanged(['type', 'country_id', 'region_id', 'clinic_id', 'phc_service_id']);

            if (!empty($validatedData['region_ids'])) {
                $regionChanges = $user->regions()->sync($validatedData['region_ids']);
                $mfaScopeChanged = $mfaScopeChanged || !empty($regionChanges['attached']) || !empty($regionChanges['detached']);
            }

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }

        ApplyUserMfaSetting::dispatchIf($mfaScopeChanged, [$user->id]);

        return response()->json(['success' => true, 'message' => 'success_message.user_update'], 200);
    }

    /**
     * @param Request $request
     * @param \App\Models\User $user
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/admin/updateStatus/{id}',
        tags: ['Admin'],
        summary: 'Update user status',
        operationId: 'updateUserStatus',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'enabled',
                in: 'query',
                description: 'Enable',
                required: true,
                schema: new OA\Schema(type: 'boolean'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function updateStatus(Request $request, User $user)
    {
        try {
            $enabled = $request->boolean('enabled');
            $token = KeycloakHelper::getKeycloakAccessToken();
            $userUrl = KeycloakHelper::getUserUrl() . '?email=' . $user->email;
            $user->update(['enabled' => $enabled]);

            $response = Http::withToken($token)->get($userUrl);
            $keyCloakUsers = $response->json();

            if (!$keyCloakUsers) {
                return ['success' => false, 'message' => 'error_message.user_update'];
            }

            $url = KeycloakHelper::getUserUrl() . '/' . $keyCloakUsers[0]['id'];

            $userUpdated = Http::withToken($token)
                ->put($url, ['enabled' => $enabled]);

            if ($userUpdated) {
                return ['success' => true, 'message' => 'success_message.user_update'];
            }
            return ['success' => false, 'message' => 'error_message.user_update'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param integer $id
     *
     * @return false|mixed|string
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/admin/{id}',
        tags: ['Admin'],
        summary: 'Delete user',
        operationId: 'DeleteUser',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Id',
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
    public function destroy($id)
    {
        try {
            $user = User::findOrFail($id);
            $token = KeycloakHelper::getKeycloakAccessToken();

            $userUrl = KeycloakHelper::getUserUrl() . '?email=' . $user->email;
            $response = Http::withToken($token)->get($userUrl);

            if ($response->successful()) {
                $keyCloakUsers = $response->json();

                $isDeleted = KeycloakHelper::deleteUser($token, KeycloakHelper::getUserUrl() . '/' . $keyCloakUsers[0]['id']);
                if ($isDeleted) {
                    $user->delete();
                    return ['success' => true, 'message' => 'success_message.user_delete'];
                }
            }
            return ['success' => false, 'message' => 'error_message.user_delete'];
        } catch (\Exception $e) {
            return ['success' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * @param string $token
     * @param string $userUrl
     * @param string $userGroup
     * @param false $isUnassigned
     *
     * @return bool
     */
    private static function assignUserToGroup($token, $userUrl, $userGroup, $isUnassigned = false)
    {
        $userGroups = KeycloakHelper::getUserGroups($token);

        $url = $userUrl . '/groups/' . $userGroups[$userGroup];
        if ($isUnassigned) {
            $response = Http::withToken($token)->delete($url);
        } else {
            $response = Http::withToken($token)->put($url);
        }
        if ($response->successful()) {
            return true;
        }
        return false;
    }

    /**
     * @param string $userId
     *
     * @return \Illuminate\Http\Client\Response
     */
    public static function sendEmailToNewUser($userId)
    {
        $token = KeycloakHelper::getKeycloakAccessToken();
        $url = KeycloakHelper::getUserUrl() . '/' . $userId . KeycloakHelper::getExecuteEmailUrl();
        $response = Http::withToken($token)->put($url, ['UPDATE_PASSWORD']);

        return $response;
    }

    /**
     * @param User $user
     * @return array
     * @throws \Illuminate\Http\Client\ConnectionException
     */
    public function resendEmailToUser(User $user)
    {
        $federatedDomains = array_map(fn($d) => strtolower(trim($d)), explode(',', env('FEDERATED_DOMAINS', '')));
        $email = strtolower($user->email);

        if (Str::endsWith($email, $federatedDomains)) {
            return ['success' => false, 'message' => 'error_message.cannot_resend_email'];
        }

        $token = KeycloakHelper::getKeycloakAccessToken();

        $response = Http::withToken($token)->withHeaders([
            'Content-Type' => 'application/json'
        ])->get(KeycloakHelper::getUserUrl(), [
            'username' => $user->email,
        ]);

        if ($response->successful()) {
            $userUid = $response->json()[0]['id'];
            $isCanSend = self::sendEmailToNewUser($userUid);

            if ($isCanSend) {
                return ['success' => true, 'message' => 'success_message.resend_email'];
            }
        }

        return ['success' => false, 'message' => 'error_message.cannot_resend_email'];
    }

    /**
     * @param Request $request
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/library/delete/by-therapist',
        tags: ['Exercise'],
        summary: 'Library delete by therapist',
        operationId: 'deleteLibraryByTherapist',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'therapist_id',
                in: 'query',
                description: 'Therapist id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'hard_delete',
                in: 'query',
                description: 'Hard delete',
                required: true,
                schema: new OA\Schema(type: 'boolean'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function deleteLibraryByTherapist(Request $request)
    {
        $therapistId = $request->input('therapist_id');
        $hardDelete = $request->input('hard_delete');

        if ($hardDelete) {
            Exercise::where('therapist_id', $therapistId)->forceDelete();
            EducationMaterial::where('therapist_id', $therapistId)->forceDelete();
            Questionnaire::where('therapist_id', $therapistId)->forceDelete();
        } else {
            Exercise::where('therapist_id', $therapistId)->delete();
            EducationMaterial::where('therapist_id', $therapistId)->delete();
            Questionnaire::where('therapist_id', $therapistId)->delete();
        }
    }

    /**
     * Clinic admins and PHC service admins always take the region of their
     * clinic / PHC service, whatever region was sent in the request.
     *
     * @param array $validatedData
     * @param string|null $type
     *
     * @return array
     */
    private function setRegionFromEntity(array $validatedData, $type)
    {
        $regionId = null;

        if ($type === User::ADMIN_GROUP_CLINIC_ADMIN && !empty($validatedData['clinic_id'])) {
            $regionId = Clinic::find($validatedData['clinic_id'])?->region_id;
        } elseif ($type === User::ADMIN_GROUP_PHC_SERVICE_ADMIN && !empty($validatedData['phc_service_id'])) {
            $regionId = PhcService::find($validatedData['phc_service_id'])?->province?->region_id;
        }

        if ($regionId) {
            $validatedData['region_id'] = $regionId;
        }

        return $validatedData;
    }
}
