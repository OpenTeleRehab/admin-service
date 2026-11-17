<?php

namespace App\Http\Controllers;

use App\Services\HealthConditionService;
use App\Events\ApplyHealthConditionAutoTranslationEvent;
use App\Http\Resources\HealthConditionResource;
use App\Models\HealthCondition;
use App\Models\HealthConditionGroup;
use App\Models\Language;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use OpenApi\Spec as OA;

class HealthConditionController extends Controller
{
    /**
     * @param Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/health-condition',
        tags: ['HealthCondition'],
        summary: 'Lists all health conditions',
        operationId: 'healthConditionList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'parent_id',
                in: 'query',
                description: 'Health condition group id',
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
        $query = HealthCondition::query();

        if ($request->has('parent_id')) {
            $query->where('parent_id', $request->input('parent_id'));
        }

        $healthConditions = $query->get();

        return [
            'success' => true,
            'data' => HealthConditionResource::collection($healthConditions),
        ];
    }

    /**
     * @param HealthCondition $healthCondition
     *
     * @return HealthConditionResource
     */
    public function show(HealthCondition $healthCondition)
    {
        return new HealthConditionResource($healthCondition->load('parent'));
    }

    /**
     * @param Request $request
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/health-condition',
        tags: ['HealthCondition'],
        summary: 'Create health condition',
        operationId: 'createHealthCondition',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'health_condition_group',
                in: 'query',
                description: 'Health condition group',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'health_condition_value',
                in: 'query',
                description: 'Health condition name',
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
        if ($request->input('health_condition_group')) {
            $parent = HealthConditionGroup::find($request->input('health_condition_group'));

            $healthConditionTitles = explode(';', $request->input('health_condition_value', ''));
            foreach ($healthConditionTitles as $healthConditionTitle) {
                if (trim($healthConditionTitle)) {
                    $healthCondition = HealthCondition::create([
                        'title' => $healthConditionTitle,
                        'parent_id' => $parent->id,
                    ]);

                    // Add automatic translation for Health Condition.
                    try {
                        event(new ApplyHealthConditionAutoTranslationEvent($healthCondition));
                    } catch (\Exception $e) {
                        Log::warning("Translation failed: " . $e->getMessage());
                    }
                }
            }

            return ['success' => true, 'message' => 'success_message.health_condition_group_add'];
        }

        return ['success' => false, 'message' => 'error_message.health_condition_group_add'];
    }

    /**
     * @param Request $request
     * @param HealthCondition $healthCondition
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/health-condition/{id}',
        tags: ['HealthCondition'],
        summary: 'Update health condition',
        operationId: 'updateHealthCondition',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Health condition id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'health_condition',
                in: 'query',
                description: 'Health condition',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'lang',
                in: 'query',
                description: 'Language id',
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
    public function update(Request $request, HealthCondition $healthCondition)
    {
        $healthCondition->fill([
            'title' => $request->input('health_condition_value'),
        ]);

        // Remove auto translation flag.
        if ($healthCondition->isDirty()) {
            $healthCondition->auto_translated = false;
        }

        $healthCondition->save();

        return ['success' => true, 'message' => 'success_message.health_condition_update'];
    }

    /**
     * @param HealthCondition $healthCondition
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/health-condition/{id}',
        tags: ['HealthCondition'],
        summary: 'Delete health condition',
        operationId: 'deleteHealthCondition',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Health condition id',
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
    public function destroy(HealthCondition $healthCondition)
    {
        $healthCondition->delete();

        return ['success' => true, 'message' => 'success_message.health_condition_group_delete'];
    }

    public function find(Request $request)
    {
        $ids = $request->query('ids');
        $title = $request->query('title');
        $languageCode = Language::find($request->input('language_id'))?->code ?? config('app.fallback_locale');

        $healthConditionService = new HealthConditionService();
        $healthConditions = $healthConditionService->findHealthConditions($ids, $title, $languageCode);

        return response()->json([
            'success' => true,
            'data' => $healthConditions,
        ]);
    }
}
