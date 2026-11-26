<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Models\MfaSetting;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;
use App\Helpers\MfaSettingHelper;
use Illuminate\Support\Facades\Auth;
use App\Jobs\ApplyMfaSettings;
use App\Http\Resources\MfaSettingResource;
use App\Models\Clinic;
use App\Models\Country;
use App\Models\JobTracker;
use App\Models\Organization;
use App\Models\PhcService;
use App\Models\Region;
use App\Services\MfaSettingService;
use Illuminate\Support\Str;

class MfaSettingController extends Controller
{
    /**
     * Display a listing of the MFA configurations.
     *
     * @return array<string, mixed>
     */
    public function index(Request $request): array
    {
        $query = $this->scopedQuery(Auth::user())->orderBy('created_at', 'desc');

        $paginator = null;
        if ($request->has('page_size')) {
            $paginator = $query->paginate($request->integer('page_size'), ['*'], 'page', $request->integer('page', 1));
            $mfaSettings = $paginator->getCollection();
        } else {
            $mfaSettings = $query->get();
        }

        $response = [
            'success' => true,
            'data' => MfaSettingResource::collection($this->withEntityNames($mfaSettings)),
        ];

        if ($paginator) {
            $response['total'] = $paginator->total();
            $response['current_page'] = $paginator->currentPage();
        }

        return $response;
    }

    /**
     * Display a single MFA configuration visible to the authenticated user.
     *
     * @param int $id
     * @return array<string, mixed>
     */
    public function show($id): array
    {
        $mfaSetting = $this->scopedQuery(Auth::user())->findOrFail($id);

        return [
            'success' => true,
            'data' => new MfaSettingResource($this->withEntityNames(collect([$mfaSetting]))->first()),
        ];
    }

    /**
     * IDs already covered by other MFA configurations of the given role,
     * so the create/edit form can hide them.
     *
     * @param Request $request
     * @return array<string, mixed>
     */
    public function usedEntities(Request $request): array
    {
        $request->validate([
            'role' => 'required|string',
            'exclude_id' => 'nullable|integer',
        ]);

        $mfaSettings = $this->scopedQuery(Auth::user())
            ->where('role', $request->input('role'))
            ->when($request->filled('exclude_id'), fn ($q) => $q->where('id', '!=', $request->integer('exclude_id')))
            ->get(['organizations', 'country_ids', 'region_ids', 'clinic_ids', 'phc_service_ids']);

        $usedIds = fn (string $column) => $mfaSettings->pluck($column)->flatten()->filter()->unique()->values();

        return [
            'success' => true,
            'data' => [
                'organizations' => $usedIds('organizations'),
                'country_ids' => $usedIds('country_ids'),
                'region_ids' => $usedIds('region_ids'),
                'clinic_ids' => $usedIds('clinic_ids'),
                'phc_service_ids' => $usedIds('phc_service_ids'),
            ],
        ];
    }

    /**
     * MFA configurations created by the user's role, limited to the user's scope.
     *
     * @param User $user
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function scopedQuery($user)
    {
        $query = MfaSetting::where('created_by_role', $user->type);

        if (!in_array($user->type, [User::ADMIN_GROUP_SUPER_ADMIN, User::ADMIN_GROUP_ORG_ADMIN])) {
            $query->whereJsonContains('country_ids', $user->country_id);
        }

        if ($user->type === User::ADMIN_GROUP_REGIONAL_ADMIN) {
            $regionIds = $user->regions()->pluck('id');
            $query->where(function ($q) use ($regionIds) {
                $regionIds->each(fn ($id) =>
                    $q->orWhereJsonContains('region_ids', $id)
                );
            });
        } elseif ($user->type === User::ADMIN_GROUP_CLINIC_ADMIN) {
            $query->whereJsonContains('clinic_ids', $user->clinic_id);
        } elseif ($user->type === User::ADMIN_GROUP_PHC_SERVICE_ADMIN) {
            $query->whereJsonContains('phc_service_ids', $user->phc_service_id);
        }

        return $query;
    }

    /**
     * Attach the names of the linked countries, regions, clinics, PHC services and organizations.
     *
     * @param \Illuminate\Support\Collection $mfaSettings
     * @return \Illuminate\Support\Collection
     */
    private function withEntityNames($mfaSettings)
    {
        $allClinicIds = collect($mfaSettings)->pluck('clinic_ids')->flatten()->unique();
        $allCountryIds = collect($mfaSettings)->pluck('country_ids')->flatten()->unique();
        $allRegionIds = collect($mfaSettings)->pluck('region_ids')->flatten()->unique();
        $allPhcServiceIds = collect($mfaSettings)->pluck('phc_service_ids')->flatten()->unique();
        $allOrganizationIds = collect($mfaSettings)->pluck('organizations')->flatten()->unique();

        $clinics = Clinic::whereIn('id', $allClinicIds)->pluck('name', 'id');
        $countries = Country::whereIn('id', $allCountryIds)->pluck('name', 'id');
        $regions = Region::whereIn('id', $allRegionIds)->pluck('name', 'id');
        $phcServices = PhcService::whereIn('id', $allPhcServiceIds)->pluck('name', 'id');
        $organizations = Organization::whereIn('id', $allOrganizationIds)->pluck('name', 'id');

        return $mfaSettings->map(function ($mfaSetting) use ($clinics, $countries, $regions, $phcServices, $organizations) {
            $countryIds = collect($mfaSetting->country_ids ?? [])->filter(fn($id) => is_int($id) || is_string($id))->all();
            $regionIds = collect($mfaSetting->region_ids ?? [])->filter(fn($id) => is_int($id) || is_string($id))->all();
            $clinicIds = collect($mfaSetting->clinic_ids ?? [])->filter(fn($id) => is_int($id) || is_string($id))->all();
            $phcServiceIds = collect($mfaSetting->phc_service_ids ?? [])->filter(fn($id) => is_int($id) || is_string($id))->all();
            $organizationIds = collect($mfaSetting->organizations ?? [])->filter(fn($id) => is_int($id) || is_string($id))->all();

            $mfaSetting->countries = $countries->only($countryIds)->values();
            $mfaSetting->regions = $regions->only($regionIds)->values();
            $mfaSetting->clinics = $clinics->only($clinicIds)->values();
            $mfaSetting->phc_services = $phcServices->only($phcServiceIds)->values();
            $mfaSetting->organizations_name = $organizations->only($organizationIds)->values();

            return $mfaSetting;
        });
    }

    /**
     * Queue a job to update admin attributes in Keycloak.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function store(Request $request)
    {
        $authUser = Auth::user();
        $role = $request->input('role');
        $validatedData = $request->validate([
            'role' => 'required|string',
            'organizations' => [
                Rule::requiredIf($authUser->type === User::ADMIN_GROUP_SUPER_ADMIN && $role === User::ADMIN_GROUP_ORG_ADMIN),
                'array',
            ],
            'country_ids' => [
                Rule::requiredIf($authUser->type === User::ADMIN_GROUP_ORG_ADMIN && $role === User::ADMIN_GROUP_COUNTRY_ADMIN),
                'array',
            ],
            'region_ids' => [
                Rule::requiredIf(($authUser->type === User::ADMIN_GROUP_COUNTRY_ADMIN && $role === User::ADMIN_GROUP_REGIONAL_ADMIN) || $authUser->type === User::ADMIN_GROUP_REGIONAL_ADMIN),
                'array',
            ],
            'clinic_ids' => [
                Rule::requiredIf($authUser->type === User::ADMIN_GROUP_REGIONAL_ADMIN && ($role === User::ADMIN_GROUP_CLINIC_ADMIN || $role === User::GROUP_THERAPIST)),
                'array',
            ],
            'phc_service_ids' => [
                Rule::requiredIf($authUser->type === User::ADMIN_GROUP_REGIONAL_ADMIN && ($role === User::ADMIN_GROUP_PHC_SERVICE_ADMIN || $role === User::GROUP_PHC_WORKER)),
                'array',
            ],
            'mfa_enforcement' => 'required|in:skip,recommend,force',
            'mfa_expiration_duration' => 'nullable|integer|min:0',
            'skip_mfa_setup_duration' => 'nullable|integer|min:0',
            'mfa_expiration_unit' => 'nullable|string',
            'skip_mfa_setup_unit' => 'nullable|string',
            'region_id' => 'nullable|integer',
        ]);

        if ($authUser->type === User::ADMIN_GROUP_CLINIC_ADMIN && MfaSetting::whereJsonContains('clinic_ids', $authUser->clinic_id)->where('created_by_role', $authUser->type)->count()) {
            return response()->json([
                'message' => 'mfa.mfa_setting.therapist.already_exist',
            ], 422);
        }

        if ($authUser->type === User::ADMIN_GROUP_PHC_SERVICE_ADMIN && MfaSetting::whereJsonContains('phc_service_ids', $authUser->phc_service_id)->where('created_by_role', $authUser->type)->count()) {
            return response()->json([
                'message' => 'mfa.mfa_setting.phc_worker.already_exist',
            ], 422);
        }

        if ($validatedData['mfa_enforcement'] === MfaSetting::MFA_DISABLE) {
            $validatedData['mfa_expiration_duration'] = null;
            $validatedData['skip_mfa_setup_duration'] = null;
            $validatedData['mfa_expiration_unit'] = null;
            $validatedData['skip_mfa_setup_unit'] = null;
        } else if ($validatedData['mfa_enforcement'] === MfaSetting::MFA_ENFORCE) {
            $validatedData['skip_mfa_setup_duration'] = null;
            $validatedData['skip_mfa_setup_unit'] = null;
        }

        if (in_array($validatedData['role'], [User::GROUP_THERAPIST, User::ADMIN_GROUP_CLINIC_ADMIN, User::GROUP_PHC_WORKER, User::ADMIN_GROUP_PHC_SERVICE_ADMIN]) && $authUser->type === User::ADMIN_GROUP_REGIONAL_ADMIN) {
            $service = app(MfaSettingService::class);
            $parentMfaSetting = $service->validateMfaEnforcementForRegionalAdmin($validatedData['region_id'], $validatedData['role']);
        } else {
            $parentMfaSetting = MfaSettingHelper::getMfaSettingAboveRole($authUser, $validatedData['role']);
        }

        if ($parentMfaSetting && !MfaSettingHelper::validateMfaEnforcement($parentMfaSetting, $validatedData['mfa_enforcement'])) {
            return response()->json([
                'message' => 'mfa.enforcement.cannot.weaker.than.parent.role',
            ], 422);
        }

        if ($authUser->type === User::ADMIN_GROUP_SUPER_ADMIN) {
            $validatedData['country_ids'] = null;
            $validatedData['region_ids'] = null;
            $validatedData['clinic_ids'] = null;
            $validatedData['phc_service_ids'] = null;
        } else if ($authUser->type === User::ADMIN_GROUP_ORG_ADMIN) {
            $validatedData['region_ids'] = null;
            $validatedData['clinic_ids'] = null;
            $validatedData['phc_service_ids'] = null;
        } else if ($authUser->type === User::ADMIN_GROUP_COUNTRY_ADMIN) {
            $validatedData['country_ids'] = [$authUser->country_id];
            $validatedData['clinic_ids'] = null;
            $validatedData['phc_service_ids'] = null;
        } else if ($authUser->type === User::ADMIN_GROUP_REGIONAL_ADMIN) {
            $validatedData['country_ids'] = [$authUser->country_id];
        } else if ($authUser->type === User::ADMIN_GROUP_CLINIC_ADMIN) {
            $validatedData['country_ids'] = [$authUser->country_id];
            $validatedData['region_ids'] = [$authUser->region_id];
            $validatedData['clinic_ids'] = [$authUser->clinic_id];
            $validatedData['phc_service_ids'] = null;
        } else if ($authUser->type === User::ADMIN_GROUP_PHC_SERVICE_ADMIN) {
            $validatedData['country_ids'] = [$authUser->country_id];
            $validatedData['region_ids'] = [$authUser->region_id];
            $validatedData['clinic_ids'] = null;
            $validatedData['phc_service_ids'] = [$authUser->phc_service_id];
        }

        $newMfaSetting = MfaSetting::create($validatedData);

        $jobId = Str::uuid()->toString();

        JobTracker::create([
            'job_id' => $jobId,
            'status' => JobTracker::QUEUED,
            'trackable_type' => MfaSetting::class,
            'trackable_id' => $newMfaSetting->id,
        ]);

        ApplyMfaSettings::dispatch($jobId, $newMfaSetting, $authUser, false);

        return ['success' => true, 'message' => 'mfa.setting.success_message.create'];
    }

    /**
     * Queue a job to update admin attributes in Keycloak.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function update(Request $request, MfaSetting $mfaSetting)
    {
        $authUser = Auth::user();
        $role = $request->input('role');
        $hiOrganization = Organization::where('sub_domain_name', env('APP_NAME'))->first();

        $validatedData = $request->validate([
            'role' => 'required|string',
            'organizations' => [
                Rule::requiredIf($authUser->type === User::ADMIN_GROUP_SUPER_ADMIN && $role === User::ADMIN_GROUP_ORG_ADMIN),
                'array',
            ],
            'country_ids' => [
                Rule::requiredIf($authUser->type === User::ADMIN_GROUP_ORG_ADMIN && $role === User::ADMIN_GROUP_COUNTRY_ADMIN),
                'array',
            ],
            'region_ids' => [
                Rule::requiredIf($authUser->type === User::ADMIN_GROUP_COUNTRY_ADMIN && $role === User::ADMIN_GROUP_REGIONAL_ADMIN),
                'array',
            ],
            'clinic_ids' => [
                Rule::requiredIf($authUser->type === User::ADMIN_GROUP_REGIONAL_ADMIN && ($role === User::ADMIN_GROUP_CLINIC_ADMIN || $role === User::GROUP_THERAPIST)),
                'array',
            ],
            'phc_service_ids' => [
                Rule::requiredIf($authUser->type === User::ADMIN_GROUP_REGIONAL_ADMIN && ($role === User::ADMIN_GROUP_PHC_SERVICE_ADMIN || $role === User::GROUP_PHC_WORKER)),
                'array',
            ],
            'mfa_enforcement' => 'required|in:skip,recommend,force',
            'mfa_expiration_duration' => 'nullable|integer|min:0',
            'skip_mfa_setup_duration' => 'nullable|integer|min:0',
            'mfa_expiration_unit' => 'nullable|string',
            'skip_mfa_setup_unit' => 'nullable|string',
            'region_id' => 'nullable|integer',
        ]);

        if ($validatedData['mfa_enforcement'] === MfaSetting::MFA_DISABLE) {
            $validatedData['mfa_expiration_duration'] = null;
            $validatedData['skip_mfa_setup_duration'] = null;
            $validatedData['mfa_expiration_unit'] = null;
            $validatedData['skip_mfa_setup_unit'] = null;
        } else if ($validatedData['mfa_enforcement'] === MfaSetting::MFA_ENFORCE) {
            $validatedData['skip_mfa_setup_duration'] = null;
            $validatedData['skip_mfa_setup_unit'] = null;
        }

        if (in_array($validatedData['role'], [User::GROUP_THERAPIST, User::ADMIN_GROUP_CLINIC_ADMIN, User::GROUP_PHC_WORKER, User::ADMIN_GROUP_PHC_SERVICE_ADMIN]) && $authUser->type === User::ADMIN_GROUP_REGIONAL_ADMIN) {
            $service = app(MfaSettingService::class);
            $parentMfaSetting = $service->validateMfaEnforcementForRegionalAdmin($validatedData['region_id'], $validatedData['role']);
        } else {
            $parentMfaSetting = MfaSettingHelper::getMfaSettingAboveRole($authUser, $validatedData['role']);
        }

        if ($parentMfaSetting && !MfaSettingHelper::validateMfaEnforcement($parentMfaSetting, $validatedData['mfa_enforcement'])) {
            return response()->json([
                'message' => 'mfa.enforcement.cannot.weaker.than.parent.role',
            ], 422);
        }

        if ($authUser->type === User::ADMIN_GROUP_SUPER_ADMIN) {
            $validatedData['country_ids'] = null;
            $validatedData['region_ids'] = null;
            $validatedData['clinic_ids'] = null;
            $validatedData['phc_service_ids'] = null;
        } else if ($authUser->type === User::ADMIN_GROUP_ORG_ADMIN) {
            $validatedData['region_ids'] = null;
            $validatedData['clinic_ids'] = null;
            $validatedData['phc_service_ids'] = null;
        } else if ($authUser->type === User::ADMIN_GROUP_COUNTRY_ADMIN) {
            $validatedData['country_ids'] = [$authUser->country_id];
            $validatedData['clinic_ids'] = null;
            $validatedData['phc_service_ids'] = null;
        } else if ($authUser->type === User::ADMIN_GROUP_REGIONAL_ADMIN) {
            $validatedData['country_ids'] = [$authUser->country_id];
        } else if ($authUser->type === User::ADMIN_GROUP_CLINIC_ADMIN) {
            $validatedData['country_ids'] = [$authUser->country_id];
            $validatedData['region_ids'] = [$authUser->region_id];
            $validatedData['clinic_ids'] = [$authUser->clinic_id];
            $validatedData['phc_service_ids'] = null;
        } else if ($authUser->type === User::ADMIN_GROUP_PHC_SERVICE_ADMIN) {
            $validatedData['country_ids'] = [$authUser->country_id];
            $validatedData['region_ids'] = [$authUser->region_id];
            $validatedData['clinic_ids'] = null;
            $validatedData['phc_service_ids'] = [$authUser->phc_service_id];
        }

        if (!in_array($authUser->type, [User::ADMIN_GROUP_SUPER_ADMIN, User::ADMIN_GROUP_ORG_ADMIN])) {
            $organizationMfaSetting = MfaSetting::where('role', $mfaSetting->role)
                ->where('created_by_role', User::ADMIN_GROUP_ORG_ADMIN)
                ->where('mfa_enforcement', MfaSetting::MFA_RECOMMEND)
                ->whereJsonContains('organizations', $hiOrganization->id)
                ->first();

            if ($organizationMfaSetting && $validatedData['mfa_enforcement'] === MfaSetting::MFA_RECOMMEND) {
                $validatedData['skip_mfa_setup_duration'] = $organizationMfaSetting->skip_mfa_setup_duration;
                $validatedData['skip_mfa_setup_unit'] = $organizationMfaSetting->skip_mfa_setup_unit;
            }
        }

        $mfaSetting->update($validatedData);

        $jobId = Str::uuid()->toString();

        JobTracker::create([
            'job_id' => $jobId,
            'status' => JobTracker::QUEUED,
            'trackable_type' => MfaSetting::class,
            'trackable_id' => $mfaSetting->id,
        ]);

        ApplyMfaSettings::dispatch($jobId, $mfaSetting, $authUser, false);

        return ['success' => true, 'message' => 'mfa.setting.success_message.update'];
    }

    public function validateMfaEnforcement(Request $request)
    {
        $authUser = Auth::user();

        $validatedData = $request->validate([
            'role' => 'required|in:phc_worker,therapist,phc_service_admin,clinic_admin,regional_admin,country_admin,organization_admin,super_admin,translator',
            'region_id' => [
                Rule::requiredIf(fn () => in_array($request->role, ['therapist', 'clinic_admin', 'phc_worker', 'phc_service_admin']) && $authUser->type === User::ADMIN_GROUP_REGIONAL_ADMIN),
                'integer'
            ]
        ]);

        if (in_array($validatedData['role'], [User::GROUP_THERAPIST, User::ADMIN_GROUP_CLINIC_ADMIN, User::GROUP_PHC_WORKER, User::ADMIN_GROUP_PHC_SERVICE_ADMIN]) && $authUser->type === User::ADMIN_GROUP_REGIONAL_ADMIN) {
            $service = app(MfaSettingService::class);
            $mfaSetting = $service->validateMfaEnforcementForRegionalAdmin($validatedData['region_id'], $validatedData['role']);
        } else {
            $mfaSetting = MfaSettingHelper::getMfaSettingAboveRole($authUser, $validatedData['role']);
        }

        return response()->json(['success' => true, 'data' => $mfaSetting?->mfa_enforcement], 200);
    }

    public function destroy(MfaSetting $mfaSetting)
    {
        $authUser = Auth::user();

        $jobId = Str::uuid()->toString();

        JobTracker::create([
            'job_id' => $jobId,
            'status' => JobTracker::QUEUED,
            'trackable_type' => MfaSetting::class,
            'trackable_id' => $mfaSetting->id,
        ]);

        ApplyMfaSettings::dispatch($jobId, $mfaSetting, $authUser, true);

        return response()->json(['message' => 'mfa.delete.success']);
    }
}
