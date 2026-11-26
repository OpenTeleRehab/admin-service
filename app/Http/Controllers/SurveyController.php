<?php

namespace App\Http\Controllers;

use App\Helpers\LanguageHelper;
use App\Helpers\SurveyHelper;
use App\Http\Resources\SurveyListResource;
use App\Http\Resources\SurveyResource;
use App\Models\Clinic;
use App\Models\Country;
use App\Models\Organization;
use App\Models\PhcService;
use App\Models\Survey;
use App\Models\User;
use App\Models\UserSurvey;
use App\Services\QuestionnaireService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SurveyController extends Controller
{
    protected $questionnaireService;

    public function __construct(Request $request, QuestionnaireService $questionnaireService)
    {
        parent::__construct($request);

        $this->questionnaireService = $questionnaireService;
    }
    /**
     * Display a listing of the resource.
     *
     * @return array
     */
    public function index(Request $request)
    {
        $user = Auth::user();

        $query = null;

        if ($user->type === User::ADMIN_GROUP_SUPER_ADMIN || $user->type === User::GROUP_TRANSLATOR) {
            $query = $this->getSurveysForSuperAdmin();
        }

        if ($user->type === User::ADMIN_GROUP_ORG_ADMIN) {
            $query = $this->getSurveysForOrganizationAdmin();
        }

        if ($user->type === User::ADMIN_GROUP_COUNTRY_ADMIN) {
            $query = $this->getSurveysForCountryAdmin();
        }

        if ($user->type === User::ADMIN_GROUP_REGIONAL_ADMIN) {
            $query = $this->getSurveysForRegionalAdmin();
        }

        if ($user->type === User::ADMIN_GROUP_PHC_SERVICE_ADMIN) {
            $query = $this->getSurveysForPHCServiceAdmin();
        }

        if ($user->type === User::ADMIN_GROUP_CLINIC_ADMIN) {
            $query = $this->getSurveysForClinicAdmin();
        }

        if ($query && $request->filled('role')) {
            $query->where('role', $request->get('role'));
        }

        if ($query && $request->boolean('published')) {
            $query->whereNotNull('published_date');
        }

        if ($request->has('page_size')) {
            if (!$query) {
                return ['success' => true, 'data' => [], 'total' => 0, 'current_page' => 1];
            }
            $surveys = $query->paginate($request->integer('page_size'), ['*'], 'page', $request->integer('page', 1));
            return [
                'success' => true,
                'data' => SurveyListResource::collection($surveys),
                'total' => $surveys->total(),
                'current_page' => $surveys->currentPage(),
            ];
        }

        $surveys = $query ? $query->get() : [];

        return ['success' => true, 'data' => SurveyListResource::collection($surveys)];
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     *
     * @return array
     */
    public function store(Request $request)
    {
        $startDate = null;
        $endDate = null;
        if ($request->input('start_date')) {
            $startDate = date_create_from_format('d/m/Y', $request->input('start_date'));
            $startDate = date_format($startDate, config('settings.defaultTimestampFormat'));
        }

        if ($request->input('end_date')) {
            $endDate = date_create_from_format('d/m/Y', $request->input('end_date'));
            $endDate = date_format($endDate, config('settings.defaultTimestampFormat'));
        }

        $files = $request->allFiles();
        $data = json_decode($request->input('questionnaire'));

        $response = $this->questionnaireService->create($data, $files);

        if ($response['success'] === true) {
            $user = Auth::user();
            $organization = Organization::where('sub_domain_name', env('APP_NAME'))->firstOrFail();

            $surveyData = [
                'role' => $request->input('role'),
                'country' => json_decode($request->input('country'), true),
                'region' => json_decode($request->input('region'), true),
                'province' => json_decode($request->input('province'), true),
                'phc_service' => json_decode($request->input('phc_service'), true),
                'gender' => json_decode($request->input('gender'), true),
                'location' => json_decode($request->input('location'), true),
                'clinic' => json_decode($request->input('clinic'), true),
                'start_date' => $startDate,
                'end_date' => $endDate,
                'questionnaire_id' => $response['id'],
                'include_at_the_start' => $request->boolean('include_at_the_start') ?? false,
                'include_at_the_end' => $request->boolean('include_at_the_end') ?? false,
                'status' => Survey::STATUS_DRAFT,
                'frequency' => $request->string('frequency'),
            ];

            if ($user->type === User::ADMIN_GROUP_SUPER_ADMIN && env('APP_NAME') == 'hi') {
                $surveyData['organization'] = json_decode($request->input('organization'), true);
                $surveyData['global'] = true;
            } else {
                $surveyData['organization'] = [$organization->id];
                $surveyData['global'] = false;
            }

            if ($user->type !== User::ADMIN_GROUP_ORG_ADMIN) {
                $surveyData['country'] = [(int)$user->country_id];
            }

            if ($user->type === User::ADMIN_GROUP_PHC_SERVICE_ADMIN) {
                $surveyData['region'] = [(int)$user->region_id];
                $surveyData['province'] = [(int)$user->phcService->province_id];
                $surveyData['phc_service'] = [(int)$user->phc_service_id];
            }

            if ($user->type === User::ADMIN_GROUP_CLINIC_ADMIN) {
                $surveyData['region'] = [(int)$user->region_id];
                $surveyData['province'] = [(int)$user->clinic->province_id];
                $surveyData['clinic'] = [(int)$user->clinic_id];
            }

            Survey::create($surveyData);
            return ['success' => true, 'message' => 'success_message.survey_add'];
        } else {
            return ['success' => false, 'message' => 'error_message.survey_add'];
        }
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\Survey  $survey
     *
     * @return \App\Http\Resources\SurveyResource
     */
    public function show(Survey $survey)
    {
        return new SurveyResource($survey);
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\Survey  $survey
     *
     * @return array
     */
    public function update(Request $request, Survey $survey)
    {
        LanguageHelper::validateAssignedLanguage($request->input('lang'));

        $startDate = null;
        $endDate = null;
        if ($request->input('start_date')) {
            $startDate = date_create_from_format('d/m/Y', $request->input('start_date'));
            $startDate = date_format($startDate, config('settings.defaultTimestampFormat'));
        }

        if ($request->input('end_date')) {
            $endDate = date_create_from_format('d/m/Y', $request->input('end_date'));
            $endDate = date_format($endDate, config('settings.defaultTimestampFormat'));
        }

        $files = $request->allFiles();
        $data = json_decode($request->input('questionnaire'));
        $noFileQuestions = $request->input('no_file_questions', []);

        $response = $this->questionnaireService->update($survey->questionnaire, $data, $files, $noFileQuestions);

        if ($response['success'] === true) {
            $user = Auth::user();
            $organization = Organization::where('sub_domain_name', env('APP_NAME'))->firstOrFail();

            $surveyData = [
                'role' => $request->input('role'),
                'country' => json_decode($request->input('country'), true),
                'region' => json_decode($request->input('region'), true),
                'province' => json_decode($request->input('province'), true),
                'phc_service' => json_decode($request->input('phc_service'), true),
                'gender' => json_decode($request->input('gender'), true),
                'location' => json_decode($request->input('location'), true),
                'clinic' => json_decode($request->input('clinic'), true),
                'start_date' => $startDate,
                'end_date' => $endDate,
                'include_at_the_start' => $request->boolean('include_at_the_start'),
                'include_at_the_end' => $request->boolean('include_at_the_end'),
                'frequency' => $request->string('frequency'),
            ];

            if ($user->type === User::ADMIN_GROUP_SUPER_ADMIN && env('APP_NAME') == 'hi') {
                $surveyData['organization'] = json_decode($request->input('organization'), true);
                $surveyData['global'] = true;
            } else {
                $surveyData['organization'] = [$organization->id];
                $surveyData['global'] = false;
            }

            if ($user->type !== User::ADMIN_GROUP_ORG_ADMIN) {
                $surveyData['country'] = [(int)$user->country_id];
            }

            if ($user->type === User::ADMIN_GROUP_PHC_SERVICE_ADMIN) {
                $surveyData['region'] = [(int)$user->region_id];
                $surveyData['province'] = [(int)$user->phcService->province_id];
                $surveyData['phc_service'] = [(int)$user->phc_service_id];
            }

            if ($user->type === User::ADMIN_GROUP_CLINIC_ADMIN) {
                $surveyData['region'] = [(int)$user->region_id];
                $surveyData['province'] = [(int)$user->clinic->province_id];
                $surveyData['clinic'] = [(int)$user->clinic_id];
            }

            if ($request->filled('service_type')) {
                $surveyData['clinic'] = $request->input('service_type') === Survey::PHC_SERVICE ? [] : $surveyData['clinic'];
                $surveyData['phc_service'] = $request->input('service_type') === Survey::REHAB_SERVICE ? [] : $surveyData['phc_service'];
            }

            $survey->update($surveyData);
            return ['success' => true, 'message' => 'success_message.survey_update'];
        } else {
            return ['success' => false, 'message' => 'error_message.survey_update'];
        }
    }

    /**
     * Get surveys for Super Admin.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function getSurveysForSuperAdmin()
    {
        return Survey::where('global', true);
    }

    /**
     * Get surveys for Organization Admin.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function getSurveysForOrganizationAdmin()
    {
        $userIds = User::where('type', User::ADMIN_GROUP_ORG_ADMIN)->pluck('id');
        return Survey::whereIn('author', $userIds);
    }

    /**
     * Get surveys for Country Admin.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function getSurveysForCountryAdmin()
    {
        $user = Auth::user();
        $country = Country::firstWhere('id', $user->country_id);
        $userIds = User::where('country_id', $country->id)
            ->where('type', User::ADMIN_GROUP_COUNTRY_ADMIN)
            ->pluck('id');
        return Survey::whereIn('author', $userIds);
    }


    /**
     * Get surveys for Regional Admin.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function getSurveysForRegionalAdmin()
    {
        $user = Auth::user();
        $userIds = User::whereHas('regions', function ($query) use ($user) {
            $query->whereIn('regions.id', $user->regions->pluck('id'));
        })
        ->pluck('id');

        return Survey::whereIn('author', $userIds);
    }

    /**
     * Get surveys for Clinic Admin.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function getSurveysForClinicAdmin()
    {
        $user = Auth::user();
        $clinic = Clinic::firstWhere('id', $user->clinic_id);
        $userIds = User::where('clinic_id', $clinic->id)
            ->where('type', User::ADMIN_GROUP_CLINIC_ADMIN)
            ->pluck('id');
        return Survey::whereIn('author', $userIds);
    }

    /**
     * Get surveys for Phc Service Admin.
     *
     * @return \Illuminate\Database\Eloquent\Builder
     */
    private function getSurveysForPhcServiceAdmin()
    {
        $user = Auth::user();
        $phcService = PhcService::firstWhere('id', $user->phc_service_id);
        $userIds = User::where('phc_service_id', $phcService->id)
            ->where('type', User::ADMIN_GROUP_PHC_SERVICE_ADMIN)
            ->pluck('id');
        return Survey::whereIn('author', $userIds);
    }


    /**
     * @param \App\Models\Survey  $survey
     *
     * @return array
     */
    public function publish(Survey $survey)
    {
        $user = Auth::user();

        if ($user->type === User::ADMIN_GROUP_SUPER_ADMIN) {
            $surveys = $this->getSurveysForSuperAdmin();
        }

        if ($user->type === User::ADMIN_GROUP_ORG_ADMIN) {
            $surveys = $this->getSurveysForOrganizationAdmin();
        }

        if ($user->type === User::ADMIN_GROUP_COUNTRY_ADMIN) {
            $surveys = $this->getSurveysForCountryAdmin();
        }

        if ($user->type === User::ADMIN_GROUP_REGIONAL_ADMIN) {
            $surveys = $this->getSurveysForRegionalAdmin();
        }

        if ($user->type === User::ADMIN_GROUP_PHC_SERVICE_ADMIN) {
            $surveys = $this->getSurveysForPhcServiceAdmin();
        }

        if ($user->type === User::ADMIN_GROUP_CLINIC_ADMIN) {
            $surveys = $this->getSurveysForClinicAdmin();
        }

        if ($survey->role === User::GROUP_PATIENT && !empty($survey->clinic)) {
            // Update the all previous published survey of clinic patient to expired.
            $surveys->where('status', Survey::STATUS_PUBLISHED)->where('role', $survey->role)
                ->whereJsonLength('clinic', '>', 0)
                ->update(['status' => Survey::STATUS_EXPIRED]);
        } elseif ($survey->role === User::GROUP_PATIENT && !empty($survey->phc_service))  {
             // Update the all previous published survey of phc service patient to expired.
            $surveys->where('status', Survey::STATUS_PUBLISHED)->where('role', $survey->role)
                ->whereJsonLength('phc_service', '>', 0)
                ->update(['status' => Survey::STATUS_EXPIRED]);
        } else {
            // Update the all previous published survey to expired.
            $surveys->where('status', Survey::STATUS_PUBLISHED)->where('role', $survey->role)
                ->update(['status' => Survey::STATUS_EXPIRED]);
        }

        // Set the current survey to published.
        $survey->update([
            'status' => Survey::STATUS_PUBLISHED,
            'published_date' => Carbon::now()
        ]);

        return ['success' => true, 'message' => 'success_message.survey_publish'];
    }

    /**
     *
     * @param  \Illuminate\Http\Request  $request
     *
     * @return array
     */
    public function getPublishSurveyByAuthUser(Request $request)
    {
        $authUser = Auth::user();
        $type = $authUser->type;
        $survey = null;
        $organization = Organization::where('sub_domain_name', $request->input('organization') ?? env('APP_NAME'))->first();

        switch ($type) {
            case User::ADMIN_GROUP_ORG_ADMIN:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($authUser) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $authUser->id);
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->select('surveys.*', 'user_surveys.skipped_at')
                    ->get();
                break;
            case User::ADMIN_GROUP_COUNTRY_ADMIN:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($authUser) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $authUser->id);
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $authUser->country_id)
                    ->select('surveys.*', 'user_surveys.skipped_at')
                    ->get();
                break;
            case User::ADMIN_GROUP_REGIONAL_ADMIN:
                $userRegionIds = $authUser->regions->pluck('id');
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($authUser) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $authUser->id);
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $authUser->country_id)
                    ->whereRaw('JSON_OVERLAPS(region, ?)', [json_encode($userRegionIds)])
                    ->select('surveys.*', 'user_surveys.skipped_at')
                    ->get();
                break;
            case User::ADMIN_GROUP_CLINIC_ADMIN:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($authUser) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $authUser->id);
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $authUser->country_id)
                    ->whereJsonContains('region', $authUser->region_id)
                    ->whereJsonContains('province', $authUser->clinic->province_id)
                    ->whereJsonContains('clinic', $authUser->clinic_id)
                    ->select('surveys.*', 'user_surveys.skipped_at')
                    ->get();
                break;
            case User::ADMIN_GROUP_PHC_SERVICE_ADMIN:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($authUser) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $authUser->id);
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $authUser->country_id)
                    ->whereJsonContains('region', $authUser->region_id)
                    ->whereJsonContains('province', $authUser->phcService->province_id)
                    ->whereJsonContains('phc_service', $authUser->phc_service_id)
                    ->select('surveys.*', 'user_surveys.skipped_at')
                    ->get();
                break;
            case User::GROUP_THERAPIST:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($authUser) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $authUser->therapist_user_id);
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $authUser->country_id)
                    ->whereJsonContains('region', $authUser->region_id)
                    ->whereJsonContains('province', $authUser->province_id)
                    ->whereJsonContains('clinic', $authUser->clinic_id)
                    ->select('surveys.*', 'user_surveys.skipped_at')
                    ->get();
                break;
            case User::GROUP_PHC_WORKER:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($authUser) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $authUser->therapist_user_id);
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $authUser->country_id)
                    ->whereJsonContains('region', $authUser->region_id)
                    ->whereJsonContains('province', $authUser->province_id)
                    ->whereJsonContains('phc_service', $authUser->phc_service_id)
                    ->select('surveys.*', 'user_surveys.skipped_at')
                    ->get();
                break;
            case User::GROUP_PATIENT:
                $treatmentSurveyQuery = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($request, $authUser) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', $authUser->patient_user_id)
                            ->where('user_surveys.treatment_plan_id', $request->integer('treatment_plan_id'))
                            ->where('user_surveys.survey_phase', $request->input('survey_phase'));
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereJsonContains('location', $request->input('location'))
                    ->whereJsonContains('gender', $request->input('gender'))
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $authUser->country_id)
                    ->whereJsonContains('region', $authUser->region_id)
                    ->whereJsonContains('province', $authUser->province_id)
                    ->where(function ($query) {
                        $query->where('surveys.include_at_the_start', 1)
                            ->orWhere('surveys.include_at_the_end', 1);
                    })
                    ->select('surveys.*', 'user_surveys.skipped_at');

                $generalSurveyQuery = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($request, $authUser) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $authUser->patient_user_id);
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->whereJsonContains('location', $request->input('location'))
                    ->whereJsonContains('gender', $request->input('gender'))
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $authUser->country_id)
                    ->whereJsonContains('region', $authUser->region_id)
                    ->whereJsonContains('province', $authUser->province_id)
                    // Start / end surveys come from the treatment query, joined per plan and phase: joined here on the
                    // user only, another phase's row would list one already answered, with that row's skipped_at
                    ->where(function ($query) {
                        $query->whereNull('surveys.include_at_the_start')
                            ->orWhere('surveys.include_at_the_start', 0);
                    })
                    ->where(function ($query) {
                        $query->whereNull('surveys.include_at_the_end')
                            ->orWhere('surveys.include_at_the_end', 0);
                    })
                    ->select('surveys.*', 'user_surveys.skipped_at');

                if ($authUser->phc_worker_id) {
                    $treatmentSurveyQuery->whereJsonContains('phc_service', $authUser->phc_service_id);
                    $generalSurveyQuery->whereJsonContains('phc_service', $authUser->phc_service_id);
                } else {
                    $treatmentSurveyQuery->whereJsonContains('clinic', $authUser->clinic_id);
                    $generalSurveyQuery->whereJsonContains('clinic', $authUser->clinic_id);
                }

                $treatmentSurvey = $treatmentSurveyQuery->get();
                $generalSurvey = $generalSurveyQuery->get();

                $survey = $generalSurvey->merge($treatmentSurvey);
                break;
            default:
                return ['success' => false, 'data' => []];
        }
        return ['success' => true, 'data' => SurveyResource::collection($survey)];
    }

    /**
     *
     * @param  \Illuminate\Http\Request  $request
     *
     * @return array
     * @deprecated use getPublishSurveyByAuthUser instead
     */
    public function getPublishSurveyByUserType(Request $request)
    {
        $type = $request->input('type');
        $survey = null;
        $organization = Organization::where('sub_domain_name', $request->input('organization'))->first();
        switch ($type) {
            case User::ADMIN_GROUP_ORG_ADMIN:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($request) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $request->integer('user_id'));
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->select('surveys.*')
                    ->get();
                break;
            case User::ADMIN_GROUP_COUNTRY_ADMIN:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($request) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $request->integer('user_id'));
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $request->integer('country_id'))
                    ->select('surveys.*')
                    ->get();
                break;
            case User::ADMIN_GROUP_REGIONAL_ADMIN:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($request) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $request->integer('user_id'));
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $request->integer('country_id'))
                    ->whereJsonContains('region', $request->integer('region_id'))
                    ->select('surveys.*')
                    ->get();
                break;
            case User::ADMIN_GROUP_CLINIC_ADMIN:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($request) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $request->integer('user_id'));
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $request->integer('country_id'))
                    ->whereJsonContains('region', $request->integer('region_id'))
                    ->whereJsonContains('province', $request->integer('province_id'))
                    ->whereJsonContains('clinic', $request->integer('clinic_id'))
                    ->select('surveys.*')
                    ->get();
                break;
            case User::ADMIN_GROUP_PHC_SERVICE_ADMIN:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($request) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $request->integer('user_id'));
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $request->integer('country_id'))
                    ->whereJsonContains('region', $request->integer('region_id'))
                    ->whereJsonContains('province', $request->integer('province_id'))
                    ->whereJsonContains('phc_service', $request->integer('phc_service_id'))
                    ->select('surveys.*')
                    ->get();
                break;
            case User::GROUP_THERAPIST:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($request) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $request->integer('user_id'));
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $request->integer('country_id'))
                    ->whereJsonContains('region', $request->integer('region_id'))
                    ->whereJsonContains('province', $request->integer('province_id'))
                    ->whereJsonContains('clinic', $request->integer('clinic_id'))
                    ->select('surveys.*')
                    ->get();
                break;
            case User::GROUP_PHC_WORKER:
                $survey = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($request) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $request->integer('user_id'));
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $request->integer('country_id'))
                    ->whereJsonContains('region', $request->integer('region_id'))
                    ->whereJsonContains('province', $request->integer('province_id'))
                    ->whereJsonContains('phc_service', $request->integer('phc_service_id'))
                    ->select('surveys.*')
                    ->get();
                break;
            case User::GROUP_PATIENT:
                $treatmentSurveyQuery = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($request) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', $request->integer('user_id'))
                            ->where('user_surveys.treatment_plan_id', $request->integer('treatment_plan_id'))
                            ->where('user_surveys.survey_phase', $request->input('survey_phase'));
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereJsonContains('location', $request->input('location'))
                    ->whereJsonContains('gender', $request->input('gender'))
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $request->integer('country_id'))
                    ->whereJsonContains('region', $request->integer('region_id'))
                    ->whereJsonContains('province', $request->integer('province_id'))
                    ->where(function ($query) {
                        $query->where('surveys.include_at_the_start', 1)
                            ->orWhere('surveys.include_at_the_end', 1);
                    })
                    ->select('surveys.*');

                $generalSurveyQuery = Survey::where('role', $type)
                    ->leftJoin('user_surveys', function ($join) use ($request) {
                        $join->on('surveys.id', '=', 'user_surveys.survey_id')
                            ->where('user_surveys.user_id', '=', $request->integer('user_id'));
                    })
                    ->where(function ($query) {
                        $query->whereNull('user_surveys.id')
                            ->orWhereNull('user_surveys.answer');
                    })
                    ->whereJsonContains('organization', $organization?->id)
                    ->whereDate('start_date', '<=', Carbon::now())
                    ->whereDate('end_date', '>=', Carbon::now())
                    ->whereJsonContains('location', $request->input('location'))
                    ->whereJsonContains('gender', $request->input('gender'))
                    ->where('surveys.status', Survey::STATUS_PUBLISHED)
                    ->whereJsonContains('country', $request->integer('country_id'))
                    ->whereJsonContains('region', $request->integer('region_id'))
                    ->whereJsonContains('province', $request->integer('province_id'))
                    ->select('surveys.*');

                if ($request->filled('clinic_id')) {
                    $treatmentSurveyQuery->whereJsonContains('clinic', $request->integer('clinic_id'));
                    $generalSurveyQuery->whereJsonContains('clinic', $request->integer('clinic_id'));
                } else {
                    $treatmentSurveyQuery->whereJsonContains('phc_service', $request->integer('phc_service_id'));
                    $generalSurveyQuery->whereJsonContains('phc_service', $request->integer('phc_service_id'));
                }

                $treatmentSurvey = $treatmentSurveyQuery->get();
                $generalSurvey = $generalSurveyQuery->get();

                $survey = $generalSurvey->merge($treatmentSurvey);
                break;
            default:
                return ['success' => false, 'data' => []];
        }
        return ['success' => true, 'data' => SurveyResource::collection($survey)];
    }

    /**
     *
     * @param  \Illuminate\Http\Request  $request
     *
     * @return array
     */
    public function submit(Request $request)
    {
        $survey = Survey::findOrFail($request->integer('survey_id'));
        if ($survey->role === User::GROUP_PATIENT && ($survey->include_at_the_start || $survey->include_at_the_end)) {
            $userSurvey = UserSurvey::updateOrCreate(
                [
                    'user_id' => $request->integer('user_id'),
                    'survey_id' => $request->integer('survey_id'),
                    'treatment_plan_id' => $request->integer('treatment_plan_id'),
                    'survey_phase' => $request->string('survey_phase'),
                ],
                [
                    'answer' => json_decode($request->input('answers')),
                    'status' => UserSurvey::STATUS_COMPLETED,
                    'completed_at' => Carbon::now(),
                    'survey_phase' => $request->string('survey_phase'),
                ]
            );
        } else {
            $userSurvey = UserSurvey::updateOrCreate(
                [
                    'user_id' => $request->integer('user_id'),
                    'survey_id' => $request->integer('survey_id'),
                ],
                [
                    'answer' => json_decode($request->input('answers')),
                    'status' => UserSurvey::STATUS_COMPLETED,
                    'completed_at' => Carbon::now(),
                ]
            );
        }

        $totalScore = SurveyHelper::getTotalScore($userSurvey);
        $userSurvey->update(['score' => $totalScore]);

        return ['success' => true, 'message' => 'success_message.survey_submitted'];
    }

    /**
     *
     * @param  \Illuminate\Http\Request  $request
     *
     * @return array
     */
    public function skipSurvey(Request $request)
    {
        $survey = Survey::findOrFail($request->integer('survey_id'));
        if ($survey->role === User::GROUP_PATIENT && ($survey->include_at_the_start || $survey->include_at_the_end)) {
            UserSurvey::updateOrCreate(
                [
                    'user_id' => $request->integer('user_id'),
                    'survey_id' => $request->integer('survey_id'),
                    'survey_phase' => $request->string('survey_phase'),
                    'treatment_plan_id' => $request->integer('treatment_plan_id'),
                ],
                [
                    'status' => UserSurvey::STATUS_SKIPPED,
                    'skipped_at' => Carbon::now(),
                ]
            );
        } else {
            UserSurvey::updateOrCreate(
                [
                    'user_id' => $request->integer('user_id'),
                    'survey_id' => $request->integer('survey_id'),
                ],
                [
                    'status' => UserSurvey::STATUS_SKIPPED,
                    'skipped_at' => Carbon::now(),
                ]
            );
        }

        return ['success' => true, 'message' => 'success_message.survey_skipped'];
    }
}
