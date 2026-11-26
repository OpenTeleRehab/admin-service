<?php

namespace App\Http\Controllers;

use App\Services\HealthConditionService;
use App\Events\ApplyHealthConditionAutoTranslationEvent;
use App\Events\ApplyHealthConditionGroupAutoTranslationEvent;
use App\Http\Resources\HealthConditionGroupResource;
use App\Models\HealthCondition;
use App\Models\HealthConditionGroup;
use App\Models\Language;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use OpenApi\Spec as OA;

class HealthConditionGroupController extends Controller
{
    /**
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/health-condition-group',
        tags: ['HealthConditionGroup'],
        summary: 'Lists all health condition groups',
        operationId: 'healthConditionGroupList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function index()
    {
        $healthConditionGroups = HealthConditionGroup::all();

        return [
            'success' => true,
            'data' => HealthConditionGroupResource::collection($healthConditionGroups),
        ];
    }

    /**
     * @param HealthConditionGroup $healthConditionGroup
     *
     * @return HealthConditionGroupResource
     */
    public function show(HealthConditionGroup $healthConditionGroup)
    {
        return new HealthConditionGroupResource($healthConditionGroup);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection|static[]
     */
    public function getHealthConditionGroups()
    {
        return HealthConditionGroup::with('healthConditions')->get();
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/health-condition-group',
        tags: ['HealthConditionGroup'],
        summary: 'Create health condition group',
        operationId: 'createHealthConditionGroup',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'current_health_condition_group',
                in: 'query',
                description: 'Parent health condition group id',
                required: false,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'health_condition_group',
                in: 'query',
                description: 'Health condition group name',
                required: true,
                schema: new OA\Schema(type: 'string'),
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
        if ($request->input('current_health_condition_group')) {
            $parent = HealthConditionGroup::find($request->input('current_health_condition_group'));
        } else {
            $parent = HealthConditionGroup::create([
                'title' => $request->input('health_condition_group'),
            ]);

            // Add automatic translation for Health Condition Group.
            try {
                event(new ApplyHealthConditionGroupAutoTranslationEvent($parent));
            } catch (\Exception $e) {
                Log::warning("Translation failed: " . $e->getMessage());
            }
        }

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

    /**
     * @param Request $request
     * @param HealthConditionGroup $healthConditionGroup
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/health-condition-group/{id}',
        tags: ['HealthConditionGroup'],
        summary: 'Update health condition group',
        operationId: 'updateHealthConditionGroup',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Health condition group id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'health_condition_group',
                in: 'query',
                description: 'Health condition name',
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
    public function update(Request $request, HealthConditionGroup $healthConditionGroup)
    {
        $healthConditionGroup->fill([
            'title' => $request->input('health_condition_group'),
        ]);

        // Remove auto translation flag.
        if ($healthConditionGroup->isDirty()) {
            $healthConditionGroup->auto_translated = false;
        }

        $healthConditionGroup->save();

        return ['success' => true, 'message' => 'success_message.health_condition_group_update'];
    }

    /**
     * @param HealthConditionGroup $healthConditionGroup
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/health-condition-group/{id}',
        tags: ['HealthConditionGroup'],
        summary: 'Delete health condition group',
        operationId: 'deleteHealthConditionGroup',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Health condition group id',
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
    public function destroy(HealthConditionGroup $healthConditionGroup)
    {
        if (!$healthConditionGroup->isUsed()) {
            $healthConditionGroup->healthConditions->each->delete();
            $healthConditionGroup->delete();

            return ['success' => true, 'message' => 'success_message.health_condition_group_delete'];
        }

        return ['success' => false, 'message' => 'error_message.health_condition_group_delete'];
    }

    public function find(Request $request)
    {
        $ids = $request->query('ids');
        $title = $request->query('title');
        $languageCode = Language::find($request->input('language_id'))?->code ?? config('app.fallback_locale');

        $healthConditionService = new HealthConditionService();
        $healthConditionGroups = $healthConditionService->findHealthConditionGroups($ids, $title, $languageCode);

        return response()->json([
            'success' => true,
            'data' => $healthConditionGroups,
        ]);
    }

}
