<?php

namespace App\Http\Controllers;

use App\Http\Resources\InternationalClassificationDiseaseResource;
use App\Models\Forwarder;
use App\Models\InternationalClassificationDisease;
use App\Models\Language;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use OpenApi\Spec as OA;

class InternationalClassificationDiseaseController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/disease',
        tags: ['International Classification Disease'],
        summary: 'Lists all diseases',
        operationId: 'diseaseList',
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
            $internationalClassificationDiseases = InternationalClassificationDisease::paginate($request->integer('page_size'), ['*'], 'page', $request->integer('page', 1));
            return [
                'success' => true,
                'data' => InternationalClassificationDiseaseResource::collection($internationalClassificationDiseases),
                'total' => $internationalClassificationDiseases->total(),
                'current_page' => $internationalClassificationDiseases->currentPage(),
            ];
        }

        $internationalClassificationDiseases = InternationalClassificationDisease::all();
        return ['success' => true, 'data' => InternationalClassificationDiseaseResource::collection($internationalClassificationDiseases)];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|void
     */
    #[OA\Operation\Post(
        path: '/api/disease',
        tags: ['International Classification Disease'],
        summary: 'Create disease',
        operationId: 'createDisease',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'name',
                in: 'query',
                description: 'Name',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'lang',
                in: 'query',
                description: 'Language id (English is the default language when create)',
                required: true,
                schema: new OA\Schema(type: 'integer', enum: [1]),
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
        $name = $request->input('name');
        $lang = Language::find($request->input('lang'));
        $existedDisease = InternationalClassificationDisease::where('name->'.strtolower($lang->code), '=', $name)->count();

        if ($existedDisease) {
            return abort(409, 'error_message.disease_exists');
        }

        InternationalClassificationDisease::create([
            'name' => $name
        ]);

        return ['success' => true, 'message' => 'success_message.disease_create'];
    }

    /**
     * @param \App\Models\InternationalClassificationDisease $disease
     *
     * @return \App\Http\Resources\InternationalClassificationDiseaseResource
     */
    public function show(InternationalClassificationDisease $disease)
    {
        return new InternationalClassificationDiseaseResource($disease);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\InternationalClassificationDisease $disease
     *
     * @return array|void
     */
    #[OA\Operation\Put(
        path: '/api/disease/{id}',
        tags: ['International Classification Disease'],
        summary: 'Update disease',
        operationId: 'UpdateDisease',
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
            new OA\Parameter(
                name: 'lang',
                in: 'query',
                description: 'Language id',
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
    public function update(Request $request, InternationalClassificationDisease $disease)
    {
        $name = $request->input('name');
        $lang = Language::find($request->input('lang'));
        $existedDisease = InternationalClassificationDisease::where('id', '<>', $disease->id)
            ->where('name->'.strtolower($lang->code), '=', $name)
            ->count();

        if ($existedDisease) {
            return abort(409, 'error_message.disease_exists');
        }

        $disease->update([
            'name' => $name,
        ]);

        return ['success' => true, 'message' => 'success_message.disease_update'];
    }

    /**
     * @param \App\Models\InternationalClassificationDisease $disease
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/disease/{id}',
        tags: ['International Classification Disease'],
        summary: 'Delete disease',
        operationId: 'deleteDisease',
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
    public function destroy(InternationalClassificationDisease $disease)
    {
        $isUsed = false;
        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::PATIENT_SERVICE))
            ->get(env('PATIENT_SERVICE_URL') . '/treatment-plan/get-used-disease?disease_id=' . $disease->id);

        if (!empty($response) && $response->successful()) {
            $isUsed = $response->json();
        }

        if (!$isUsed) {
            $disease->delete();

            return ['success' => true, 'message' => 'success_message.disease_delete'];
        }

        return ['success' => false, 'message' => 'error_message.disease_delete'];
    }

    /**
     * @param Request $request
     * @return int
     */
    #[OA\Operation\Get(
        path: '/api/disease/get-name/by-id',
        tags: ['International Classification Disease'],
        summary: 'Disease name',
        operationId: 'getDiseaseNameById',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'disease_id',
                in: 'query',
                description: 'Disease id',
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
    public function getDiseaseNameById(Request $request)
    {
        $id = $request->input('disease_id');
        $disease = InternationalClassificationDisease::where('id', $id)->first();

        return $disease ? $disease->name : '';
    }
}
