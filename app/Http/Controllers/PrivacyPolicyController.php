<?php

namespace App\Http\Controllers;

use App\Events\ApplyPrivacyPolicyAutoTranslationEvent;
use App\Http\Resources\PrivacyPolicyResource;
use App\Http\Resources\PrivacyPolicyIndexResource;
use App\Http\Resources\TermAndConditionResource;
use App\Models\Forwarder;
use App\Models\PrivacyPolicy;
use App\Models\TermAndCondition;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use OpenApi\Spec as OA;

class PrivacyPolicyController extends Controller
{
    /**
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/privacy-policy',
        tags: ['Privacy Policy'],
        summary: 'Lists all privacy policy',
        operationId: 'PrivacyPolicyList',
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
        $query = PrivacyPolicy::select('id', 'version', 'status', 'published_date');

        if ($request->has('page_size')) {
            $privacyPolicies = $query->paginate($request->integer('page_size'), ['*'], 'page', $request->integer('page', 1));
            return [
                'success' => true,
                'data' => PrivacyPolicyIndexResource::collection($privacyPolicies),
                'total' => $privacyPolicies->total(),
                'current_page' => $privacyPolicies->currentPage(),
            ];
        }

        $privacyPolicies = $query->get();

        return ['success' => true, 'data' => PrivacyPolicyIndexResource::collection($privacyPolicies)];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/privacy-policy',
        tags: ['Privacy Policy'],
        summary: 'Create privacy policy',
        operationId: 'CreatePrivacyPolicy',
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
        $privacyPolicy = PrivacyPolicy::create([
            'version' => $request->input('version'),
            'content' => $request->input('content'),
            'status' => PrivacyPolicy::STATUS_DRAFT
        ]);

        // Add automatic translation for Privacy Policy.
        try {
            event(new ApplyPrivacyPolicyAutoTranslationEvent($privacyPolicy));
        } catch (\Exception $e) {
            Log::warning("Translation failed: " . $e->getMessage());
        }

        return ['success' => true, 'message' => 'success_message.privacy_policy_add'];
    }

    /**
     * @param int $id
     *
     * @return \App\Http\Resources\PrivacyPolicyResource
     */
    public function show($id)
    {
        $privacyPolicy = PrivacyPolicy::findOrFail($id);
        return new PrivacyPolicyResource($privacyPolicy);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param string $id
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/privacy-policy/{id}',
        tags: ['Privacy Policy'],
        summary: 'Update privacy policy',
        operationId: 'UpdatePrivacyPolicy',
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
        $privacyPolicy = PrivacyPolicy::findOrFail($id);
        $privacyPolicy->fill([
            'version' => $request->input('version'),
            'content' => $request->input('content'),
        ]);

        // Remove auto translation flag.
        if ($privacyPolicy->isDirty('content')) {
            $privacyPolicy->auto_translated = false;
        }

        $privacyPolicy->save();

        return ['success' => true, 'message' => 'success_message.privacy_policy_update'];
    }

    /**
     * @return \App\Http\Resources\TermAndConditionResource
     */
    #[OA\Operation\Get(
        path: '/api/user-privacy-policy',
        tags: ['Privacy Policy'],
        summary: 'Get user privacy policy',
        operationId: 'getUserPrivacyPolicy',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getUserPrivacyPolicy()
    {
        $privacyPolicy = PrivacyPolicy::where('status', TermAndCondition::STATUS_PUBLISHED)
            ->orderBy('published_date', 'desc')
            ->firstOrFail();

        return new TermAndConditionResource($privacyPolicy);
    }

    /**
     * @param string $id
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/privacy-policy/publish/{id}',
        tags: ['Privacy Policy'],
        summary: 'Publish privacy policy',
        operationId: 'publishPrivacyPolicy',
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
    public function publish($id)
    {
        // Update the all previous published terms to expired.
        PrivacyPolicy::where('status', PrivacyPolicy::STATUS_PUBLISHED)
            ->update(['status' => PrivacyPolicy::STATUS_EXPIRED]);

        // Set the current term to published.
        PrivacyPolicy::findOrFail($id)
            ->update([
                'status' => PrivacyPolicy::STATUS_PUBLISHED,
                'published_date' => Carbon::now()
            ]);

        // Add required action to all users.
        $response = Http::withToken(Forwarder::getAccessToken(Forwarder::THERAPIST_SERVICE))
            ->get(env('THERAPIST_SERVICE_URL') . '/term-condition/send-re-consent');

        return ['success' => true, 'message' => 'success_message.privacy_policy_publish'];
    }

    /**
     * @return \Illuminate\View\View
     */
    #[OA\Operation\Get(
        path: '/api/page/privacy',
        tags: ['Privacy Policy'],
        summary: 'Getprivacy page',
        operationId: 'getPrivacyPage',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getPrivacyPage()
    {
        $page = PrivacyPolicy::where('status', PrivacyPolicy::STATUS_PUBLISHED)
            ->orderBy('published_date', 'desc')
            ->firstOrFail();

        $title = 'Privacy Policy - OpenRehab';

        return view('templates.public', compact('page', 'title'));
    }
}
