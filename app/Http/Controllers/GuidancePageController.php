<?php

namespace App\Http\Controllers;

use App\Events\ApplyGuidanceAutoTranslationEvent;
use App\Helpers\FileHelper;
use App\Helpers\LanguageHelper;
use App\Http\Resources\GuidancePageResource;
use App\Models\Guidance;
use App\Models\StaticPage;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use App\Models\File;
use Illuminate\Support\Facades\Log;
use OpenApi\Spec as OA;

class GuidancePageController extends Controller
{
    /**
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/guidance-page',
        tags: ['Guidance Page'],
        summary: 'Lists all pages',
        operationId: 'guidancePageList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function index(Request $request)
    {
        $validatedData = $request->validate([
            'target_role' => 'required|in:therapist,phc_worker',
        ]);

        $guidancePages = Guidance::where('target_role', $validatedData['target_role'])->get();

        return ['success' => true, 'data' => GuidancePageResource::collection($guidancePages)];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/guidance-page',
        tags: ['Guidance Page'],
        summary: 'Create guidance page',
        operationId: 'createGuidancePage',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'title',
                in: 'query',
                description: 'Title',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'content',
                in: 'query',
                description: 'Content',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'target_role',
                in: 'query',
                description: 'Target Role',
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
        $lastOrderingIndex = Guidance::count() + 1;

        $guidance = Guidance::create([
            'title' => $request->input('title'),
            'content' => $request->input('content'),
            'order' => $lastOrderingIndex,
            'target_role' => $request->input('target_role'),
        ]);

        // Add automatic translation for Guidance.
        try {
            event(new ApplyGuidanceAutoTranslationEvent($guidance));
        } catch (\Exception $e) {
            Log::warning("Translation failed: " . $e->getMessage());
        }

        return ['success' => true, 'message' => 'success_message.guidance_add'];
    }

    /**
     * @param \App\Models\Guidance $guidancePage
     *
     * @return \App\Http\Resources\GuidancePageResource
     */
    public function show(Guidance $guidancePage)
    {
        return new GuidancePageResource($guidancePage);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Guidance $guidancePage
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/guidance-page/{id}',
        tags: ['Guidance Page'],
        summary: 'Update guidance page',
        operationId: 'updateGuidancePage',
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
                name: 'title',
                in: 'query',
                description: 'Title',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'content',
                in: 'query',
                description: 'Content',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'target_role',
                in: 'query',
                description: 'Target Role',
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
    public function update(Request $request, Guidance $guidancePage)
    {
        LanguageHelper::validateAssignedLanguage($request->input('lang'));

        $guidancePage->fill([
            'title' => $request->input('title'),
            'content' => $request->input('content'),
            'target_role' => $request->input('target_role'),
        ]);

        // Remove auto translation flag.
        if ($guidancePage->isDirty(['title', 'content'])) {
            $guidancePage->auto_translated = false;
        }

        $guidancePage->save();

        return ['success' => true, 'message' => 'success_message.guidance.update'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function updateOrder(Request $request)
    {
        $data = json_decode($request->input('data'));
        $guidancePages = $data->guidancePages;
        foreach ($guidancePages as $index => $guidancePage) {
            Guidance::where('id', $guidancePage->id)
                ->update([
                    'order' => $index,
                ]);
        }

        return ['success' => true, 'message' => 'success_message.guidance.update'];
    }

    /**
     * @param \App\Models\Guidance $guidancePage
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/guidance-page/{id}',
        tags: ['Guidance Page'],
        summary: 'Delete guidance page',
        operationId: 'deleteGuidance',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Guidance id',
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
    public function destroy(Guidance $guidancePage)
    {
        if ($guidancePage->delete()) {
            return ['success' => true, 'message' => 'success_message.guidance.delete'];
        }
        return ['success' => true, 'message' => 'error_message.guidance.delete'];
    }

    /**
     * Get all tutorials.
     *
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getTutorials()
    {
        return Guidance::all();
    }

    /**
     * Get tutorial files by IDs.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getTutorialFiles(Request $request)
    {
        $fileIds = $request->input('file_ids', []);
        $files = File::whereIn('id', $fileIds)->get();

        return $files;
    }
}
