<?php

namespace App\Http\Controllers;

use App\Events\ApplyTermAndConditionAutoTranslationEvent;
use App\Http\Resources\TermAndConditionResource;
use App\Http\Resources\TermAndConditionIndexResource;
use App\Models\Forwarder;
use App\Models\TermAndCondition;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenApi\Spec as OA;

class TermAndConditionController extends Controller
{
    /**
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/term-condition',
        tags: ['Term condition'],
        summary: 'Lists all term condition',
        operationId: 'termConditionList',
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
        $query = TermAndCondition::select('id', 'version', 'status', 'published_date')->orderBy('published_date', 'desc');

        if ($request->has('page_size')) {
            $termAndConditions = $query->paginate($request->integer('page_size'), ['*'], 'page', $request->integer('page', 1));
            return [
                'success' => true,
                'data' => TermAndConditionIndexResource::collection($termAndConditions),
                'total' => $termAndConditions->total(),
                'current_page' => $termAndConditions->currentPage(),
            ];
        }

        $termAndConditions = $query->get();

        return ['success' => true, 'data' => TermAndConditionIndexResource::collection($termAndConditions)];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/term-condition',
        tags: ['Term condition'],
        summary: 'Create term condition',
        operationId: 'createTermCondition',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'version',
                in: 'query',
                description: 'Version',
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
        $termAndConditions = TermAndCondition::create([
            'version' => $request->input('version'),
            'content' => $request->input('content'),
            'status' => TermAndCondition::STATUS_DRAFT
        ]);

        // Add automatic translation for Term and Conditions.
        try {
            event(new ApplyTermAndConditionAutoTranslationEvent($termAndConditions));
        } catch (\Exception $e) {
            Log::warning("Translation failed: " . $e->getMessage());
        }

        return ['success' => true, 'message' => 'success_message.team_and_condition_add'];
    }

    /**
     * @param string $id
     *
     * @return \App\Http\Resources\TermAndConditionResource
     */
    public function show($id)
    {
        $termAndCondition = TermAndCondition::findOrFail($id);
        return new TermAndConditionResource($termAndCondition);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param string $id
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/term-condition/{id}',
        tags: ['Term condition'],
        summary: 'Update term condition',
        operationId: 'updateTermCondition',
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
                name: 'version',
                in: 'query',
                description: 'Version',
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
        $termAndCondition = TermAndCondition::findOrFail($id);
        $termAndCondition->fill([
            'version' => $request->input('version'),
            'content' => $request->input('content'),
            'auto_translated' => false,
        ]);

        // Remove auto translation flag.
        if ($termAndCondition->isDirty('content')) {
            $termAndCondition->auto_translated = false;
        }

        $termAndCondition->save();

        return ['success' => true, 'message' => 'success_message.team_and_condition_update'];
    }

    /**
     * @return \App\Http\Resources\TermAndConditionResource
     */
    #[OA\Operation\Get(
        path: '/api/user-term-condition',
        tags: ['Term condition'],
        summary: 'Get user term condition',
        operationId: 'getUserTermCondition',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getUserTermAndCondition()
    {
        $termAndCondition = TermAndCondition::where('status', TermAndCondition::STATUS_PUBLISHED)
            ->orderBy('published_date', 'desc')
            ->firstOrFail();

        return new TermAndConditionResource($termAndCondition);
    }

    /**
     * @param string $id
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/term-condition/publish/{id}',
        tags: ['Term condition'],
        summary: 'Publish term condition',
        operationId: 'publishUserTermCondition',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'id',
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
    public function publish($id)
    {
        // Update the all previous published terms to expired.
        TermAndCondition::where('status', TermAndCondition::STATUS_PUBLISHED)
            ->update(['status' => TermAndCondition::STATUS_EXPIRED]);

        // Set the current term to published.
        TermAndCondition::findOrFail($id)
            ->update([
                'status' => TermAndCondition::STATUS_PUBLISHED,
                'published_date' => Carbon::now()
            ]);

        // Add required action to all users.
        Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/term-condition/send-re-consent');

        return ['success' => true, 'message' => 'success_message.team_and_condition_publish'];
    }

    /**
     * @return \Illuminate\View\View
     */
    #[OA\Operation\Get(
        path: '/api/page/term-condition',
        tags: ['Term condition'],
        summary: 'Get term condition page',
        operationId: 'getTermConditionPage',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getTermAndConditionPage()
    {
        $page = TermAndCondition::where('status', TermAndCondition::STATUS_PUBLISHED)
            ->orderBy('published_date', 'desc')
            ->firstOrFail();

        $title = 'Terms of Services - OpenRehab';

        return view('templates.public', compact('page', 'title'));
    }
}
