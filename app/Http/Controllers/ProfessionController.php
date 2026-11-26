<?php

namespace App\Http\Controllers;

use App\Http\Resources\ProfessionResource;
use App\Models\Forwarder;
use App\Models\Profession;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use OpenApi\Spec as OA;

class ProfessionController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/profession',
        tags: ['Profession'],
        summary: 'Lists all profession',
        operationId: 'professionList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'country_id',
                in: 'query',
                description: 'Country id',
                required: false,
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
        $authUser = Auth::user();
        $countryId = $request->input('country_id') ?? $authUser->country_id;
        $type = $request->input('type');
        $typeFilter = null;

        if (in_array($authUser->type, [User::ADMIN_GROUP_CLINIC_ADMIN, User::GROUP_THERAPIST])) {
            $typeFilter = Profession::TYPE_THERAPIST;
        } elseif (in_array($authUser->type, [User::ADMIN_GROUP_PHC_SERVICE_ADMIN, User::GROUP_PHC_WORKER])) {
            $typeFilter = Profession::TYPE_PHC_WORKER;
        } elseif ($type) {
            $typeFilter = $type;
        }

        $query = Profession::query();

        if ($countryId) {
            $query->where('country_id', $countryId);
        }

        if ($typeFilter) {
            $query->where('type', $typeFilter);
        }

        if ($request->filled('page_size')) {
            $professions = $query->paginate($request->integer('page_size'));
            return [
                'success' => true,
                'data' => ProfessionResource::collection($professions),
                'total' => $professions->total(),
                'current_page' => $professions->currentPage(),
            ];
        }

        $professions = $query->get();
        return ['success' => true, 'data' => ProfessionResource::collection($professions)];
    }


    /**
     * @param \Illuminate\Http\Request $request
     */
    #[OA\Operation\Get(
        path: '/api/profession/list',
        tags: ['Profession'],
        summary: 'Lists professions with pagination',
        operationId: 'professionPaginatedList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'country_id',
                in: 'query',
                description: 'Country id',
                required: false,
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
    public function getList(Request $request)
    {
        $countryId = $request->input('country_id');
        $pageSize = $request->input('page_size', 60);
        $search = $request->input('search', '');

        $query = Profession::query();

         if ($search) {
            $query->where('name' ,'like', '%' . $search . '%');
        }

        if ($request->has('filters')) {
            $filters = $request->input('filters');
            $query->where(function ($query) use ($filters) {
                foreach ($filters as $filter) {
                    $filterObj = json_decode($filter);
                    if ($filterObj->columnName === 'profession_type') {
                        $query->where('type', $filterObj->value);
                    } else {
                        $query->where($filterObj->columnName, 'like', '%' .  $filterObj->value . '%');
                    }
                }
            });
        }

        if (!$countryId && Auth::user()) {
            $countryId = Auth::user()->country_id;
        }

        $professions = $query->where('professions.country_id', $countryId)->paginate($pageSize);

        return response()->json(['data' => ProfessionResource::collection($professions), 'total' => $professions->total(), 'current_page' => $professions->currentPage()]);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|void
     */
    #[OA\Operation\Post(
        path: '/api/profession',
        tags: ['Profession'],
        summary: 'Create profession',
        operationId: 'createProfession',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'name',
                in: 'query',
                description: 'Name',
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
        $countryId = Auth::user()->country_id;
        $name = $request->input('name');
        $type = $request->input('type');
        $existedProfession = Profession::where('country_id', $countryId)
            ->where('name', $name)
            ->count();

        if ($existedProfession) {
            return abort(409, 'error_message.profession_exists');
        }

        Profession::create([
            'name' => $name,
            'country_id' => $countryId,
            'type' => $type,
        ]);

        return ['success' => true, 'message' => 'success_message.profession_create'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Profession $profession
     *
     * @return array|void
     */
    #[OA\Operation\Put(
        path: '/api/profession/{id}',
        tags: ['Profession'],
        summary: 'Update profession',
        operationId: 'updateProfession',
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
                name: 'name',
                in: 'query',
                description: 'Name',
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
    public function update(Request $request, Profession $profession)
    {
        $countryId = Auth::user()->country_id;
        $name = $request->input('name');
        $type = $request->input('type');
        $existedProfession = Profession::where('id', '<>', $profession->id)
            ->where('country_id', $countryId)
            ->where('name', $name)
            ->count();

        if ($existedProfession) {
            return abort(409, 'error_message.profession_exists');
        }

        $profession->update([
            'name' => $name,
            'country_id' => $countryId,
            'type' => $type,
        ]);

        return ['success' => true, 'message' => 'success_message.profession_update'];
    }

    /**
     * @param \App\Models\Profession $profession
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/profession/{id}',
        tags: ['Profession'],
        summary: 'Delete profession',
        operationId: 'deleteProfession',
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
    public function destroy(Profession $profession)
    {
        $isUsed = false;
        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/therapist/get-used-profession?profession_id=' . $profession->id);

        if (!empty($response) && $response->successful()) {
            $isUsed = $response->json();
        }

        if (!$isUsed) {
            $profession->delete();

            return ['success' => true, 'message' => 'success_message.profession_delete'];
        }

        return ['success' => false, 'message' => 'error_message.profession_delete'];
    }
}
