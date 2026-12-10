<?php

namespace App\Http\Controllers;

use App\Models\Clinic;
use App\Models\Country;
use App\Models\Forwarder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\Request;
use OpenApi\Spec as OA;

class ChartController extends Controller
{
    const MIN_AGE = 0;
    const MAX_AGE = 80;
    const AGE_GAP = 10;

    /**
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/chart/admin-dashboard',
        tags: ['Dashboard'],
        summary: 'Get admin dashboard data',
        operationId: 'getDashboardData',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getDataForAdminDashboard()
    {
        $globalAdminTotal = User::where('type', User::ADMIN_GROUP_ORG_ADMIN)->where('enabled', '=', 1)->count();
        $countryAdminTotal = User::where('type', User::ADMIN_GROUP_COUNTRY_ADMIN)->where('enabled', '=', 1)->count();
        $clinicAdminTotal = User::where('type', User::ADMIN_GROUP_CLINIC_ADMIN)->where('enabled', '=', 1)->count();
        $clinicAdminsByCountry = DB::table('users')
            ->select(DB::raw('
                country_id,
                COUNT(*) AS total
            '))->where('type', User::ADMIN_GROUP_CLINIC_ADMIN)
            ->where('enabled', '=', 1)
            ->groupBy('country_id')
            ->get();

        $countryAdminsByCountry = DB::table('users')
            ->select(DB::raw('
                country_id,
                COUNT(*) AS total
            '))->where('type', User::ADMIN_GROUP_COUNTRY_ADMIN)
            ->where('enabled', '=', 1)
            ->groupBy('country_id')
            ->get();

        $therapistData = [];

        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/chart/get-data-for-global-admin');

        if (!empty($response) && $response->successful()) {
            $therapistData = $response->json();
        }

        $data = [
            'globalAdminTotal' => $globalAdminTotal,
            'countryAdminTotal' => $countryAdminTotal,
            'clinicAdminTotal' => $clinicAdminTotal,
            'clinicAdminsByCountry' => $clinicAdminsByCountry,
            'therapistData' => $therapistData,
            'countryAdminByCountry' => $countryAdminsByCountry
        ];
        return ['success' => true, 'data' => $data];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/chart/country-admin-dashboard',
        tags: ['Dashboard'],
        summary: 'Get country admin dashboard data',
        operationId: 'getCountryDashboardData',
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
    public function getDataForCountryAdminDashboard(Request $request)
    {
        $country_id = $request->input('country_id');
        $country = Country::find($country_id);

        $clinicAdminTotal = DB::table('users')
            ->select(DB::raw('
                COUNT(*) AS total
            '))->where('type', User::ADMIN_GROUP_CLINIC_ADMIN)
            ->where('country_id', $country_id)
            ->where('enabled', '=', 1)
            ->get();

        $patientData = [];
        $therapistData = [];

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $country->iso_code),
            'country' => $country->iso_code
        ])->get(env('PATIENT_SERVICE_URL') . '/chart/get-data-for-country-admin', [
            'country_id' => [$country_id]
        ]);

        if (!empty($response) && $response->successful()) {
            $patientData = $response->json();
        }

        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))->get(env('THERAPIST_SERVICE_URL') . '/chart/get-data-for-country-admin', [
            'country_id' => [$country_id]
        ]);

        if (!empty($response) && $response->successful()) {
            $therapistData = $response->json();
        }

        $therapistData['therapistLimit'] = $country->therapist_limit;

        $data = [
            'clinicAdminTotal' => $clinicAdminTotal,
            'patientData' => $patientData,
            'therapistData' => $therapistData,
        ];

        return ['success' => true, 'data' => $data];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/chart/clinic-admin-dashboard',
        tags: ['Dashboard'],
        summary: 'Get clinic admin dashboard data',
        operationId: 'getClinicDashboardData',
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
    public function getDataForClinicAdminDashboard(Request $request)
    {
        $clinicId = $request->input('clinic_id');
        $clinic = Clinic::find($clinicId);
        $country = Country::find($clinic->country_id);

        $patientData = [];
        $therapistData = [];

        $response = Http::withHeaders([
            'Authorization' => 'Bearer ' . Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE, $country->iso_code),
            'country' => $country->iso_code
        ])->get(env('PATIENT_SERVICE_URL') . '/chart/get-data-for-clinic-admin', [
            'clinic_id' => [$clinicId]
        ]);

        if (!empty($response) && $response->successful()) {
            $patientData = $response->json();
        }

        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/chart/get-data-for-clinic-admin', ['clinic_id' => [$clinicId]]);

        if (!empty($response) && $response->successful()) {
            $therapistData = $response->json();
        }

        $therapistData['therapistLimit'] = $clinic->therapist_limit;

        $data = [
            'patientData' => $patientData,
            'therapistData' => $therapistData,
        ];
        return ['success' => true, 'data' => $data];
    }
}
