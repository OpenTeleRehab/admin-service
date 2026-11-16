<?php

namespace App\Http\Middleware;

use Closure;
use App\Models\User;
use App\Models\Country;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class VerifyDataAccess
{
    /**
     * Handle an incoming request.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \Closure  $next
     * @return \Symfony\Component\HttpFoundation\Response
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = Auth::user();
        if ($user->email == env('KEYCLOAK_BACKEND_CLIENT')) {
            if (!empty($request->header('int-country-id'))) {
                $user->country_id = (int) $request->header('int-country-id');
            }

            if (!empty($request->header('int-region-id'))) {
                $user->region_id = (int) $request->header('int-region-id');
            }

            if (!empty($request->header('int-user-type'))) {
                $user->type = $request->header('int-user-type');
            }

            if (!empty($request->header('int-therapist-user-id'))) {
                $user->therapist_user_id = (int)$request->header('int-therapist-user-id');
            }

            if (!empty($request->header('int-clinic-id'))) {
                $user->clinic_id = (int)$request->header('int-clinic-id');
            }

            if (!empty($request->header('int-phc-service-id'))) {
                $user->phc_service_id = (int)$request->header('int-phc-service-id');
            }

            if (!empty($request->header('int-patient-user-id'))) {
                $user->patient_user_id = (int)$request->header('int-patient-user-id');
            }

            if (!empty($request->header('int-province-id'))) {
                $user->province_id = (int)$request->header('int-province-id');
            }

            if (!empty($request->header('int-phc-worker-id'))) {
                $user->phc_worker_id = (int)$request->header('int-phc-worker-id');
            }
        }

        $countryHeader = $request->header('Country');
        $countryId = $request->input('country_id') ?? $request->input('country');
        $clinicId = $request->input('clinic_id') ?? $request->input('clinic');

        $deny = fn() => response()->json(['message' => 'Access denied'], 403);

        // Null-safe early exit
        if (
            $user && $user->type === User::ADMIN_GROUP_SUPER_ADMIN ||
            $user && $user->type === User::ADMIN_GROUP_ORG_ADMIN ||
            $user && $user->type === User::GROUP_TRANSLATOR ||
            $user && $user->email === env('KEYCLOAK_BACKEND_CLIENT')
        ) {
            return $next($request);
        }

        // Country ID check
        if ($user && isset($countryId)) {
            $decodedCountryId = json_decode($countryId, true);
            $countryIds = is_array($decodedCountryId) ? $decodedCountryId : [$decodedCountryId];

            if (!empty($countryIds) && !in_array((int)$user->country_id, array_map('intval', $countryIds))) {
                return $deny();
            }
        }

        // Clinic ID check
        if ($user && isset($clinicId) && !in_array($user->type, [User::ADMIN_GROUP_COUNTRY_ADMIN, User::ADMIN_GROUP_REGIONAL_ADMIN])) {
            $decodedClinicId = json_decode($clinicId, true);
            $clinicIds = is_array($decodedClinicId) ? $decodedClinicId : [$decodedClinicId];

            if (!empty($clinicIds) && !in_array((int)$user->clinic_id, array_map('intval', $clinicIds))) {
                return $deny();
            }
        }

        // Admin user targeted by the route (admin/{admin}, admin/updateStatus/{user}, ...) must be in the user's country or region
        $targetUser = $request->route('admin') ?? $request->route('user');
        if ($targetUser && !$targetUser instanceof User) {
            $targetUser = User::find($targetUser);
        }

        if ($targetUser) {
            if ((int) $targetUser->country_id !== (int) $user->country_id) {
                return $deny();
            }

            // the targeted user must also be in one of their regions
            if (
                $user->type === User::ADMIN_GROUP_REGIONAL_ADMIN &&
                !$user->regions()->where('regions.id', $targetUser->region_id)->exists()
            ) {
                return $deny();
            }
        }

        // Country header check (normalize case)
        if ($countryHeader) {
            $country = Country::where('iso_code', $countryHeader)->first();

            if (!$country) {
                return response()->json([
                    'message' => 'Invalid or unrecognized country.'
                ], 404);
            }

            if ($user && (int)$user->country_id !== (int)$country->id) {
                return $deny();
            }
        }

        return $next($request);
    }
}
