<?php

namespace App\Http\Controllers;

use App\Events\ApplyStaticPageAutoTranslationEvent;
use App\Helpers\FileHelper;
use App\Helpers\LanguageHelper;
use App\Http\Requests\SaveStaticPageRequest;
use App\Http\Resources\StaticPageResource;
use App\Http\Resources\StaticPageIndexResource;
use App\Models\StaticPage;
use Illuminate\Http\Request;
use App\Models\File;
use Illuminate\Support\Facades\Log;
use OpenApi\Spec as OA;

class StaticPageController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/{pageType}',
        tags: ['Static page'],
        summary: 'Lists the FAQ or About us static pages',
        operationId: 'staticPageList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'pageType',
                in: 'path',
                description: 'Static page endpoint: faq-page (FAQ) or about-us-page (About us)',
                required: true,
                schema: new OA\Schema(type: 'string', enum: ['faq-page', 'about-us-page']),
            ),
            new OA\Parameter(name: 'page', in: 'query', description: 'Page number (used with page_size)', required: false, schema: new OA\Schema(type: 'integer')),
            new OA\Parameter(name: 'page_size', in: 'query', description: 'Items per page; omit to list all', required: false, schema: new OA\Schema(type: 'integer')),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
            new OA\Response(response: 403, description: 'Missing the manage or translate permission for this page type'),
        ],
    )]
    public function index(Request $request)
    {
        $query = StaticPage::select('id', 'title', 'platform', 'url_path_segment')
            ->where('url_path_segment', $request->route('pageType'));

        if ($request->has('page_size')) {
            $staticPages = $query->paginate($request->integer('page_size'), ['*'], 'page', $request->integer('page', 1));
            return [
                'success' => true,
                'data' => StaticPageIndexResource::collection($staticPages),
                'total' => $staticPages->total(),
                'current_page' => $staticPages->currentPage(),
            ];
        }

        $staticPages = $query->get();

        return ['success' => true, 'data' => StaticPageIndexResource::collection($staticPages)];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\StaticPage $staticPage
     *
     * @return \App\Http\Resources\StaticPageResource
     */
    public function show(Request $request, StaticPage $staticPage)
    {
        $this->ensurePageType($request, $staticPage);

        return new StaticPageResource($staticPage);
    }

    /**
     * @param \App\Http\Requests\SaveStaticPageRequest $request
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/{pageType}',
        tags: ['Static page'],
        summary: 'Create a FAQ or About us static page',
        operationId: 'createStaticPage',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'pageType',
                in: 'path',
                description: 'Static page endpoint: faq-page (FAQ) or about-us-page (About us)',
                required: true,
                schema: new OA\Schema(type: 'string', enum: ['faq-page', 'about-us-page']),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: [
                new OA\MediaType(
                    mediaType: 'multipart/form-data',
                    schema: new OA\Schema(
                        required: ['platform', 'title', 'content'],
                        properties: [
                            new OA\Property(
                                property: 'platform',
                                schema: new OA\Schema(type: 'string', description: 'Platform the page is shown on', enum: ['admin_portal', 'therapist_portal', 'patient_app']),
                            ),
                            new OA\Property(property: 'title', schema: new OA\Schema(type: 'string', description: 'Page title', maxLength: 255)),
                            new OA\Property(
                                property: 'content',
                                schema: new OA\Schema(type: 'string', description: 'Page content as rich text HTML; scripts and other unsafe markup are removed before saving'),
                            ),
                            new OA\Property(property: 'private', schema: new OA\Schema(type: 'boolean', description: 'Whether the page is private')),
                            new OA\Property(
                                property: 'background_color',
                                schema: new OA\Schema(type: 'string', nullable: true, pattern: '^#([0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$', description: 'Background color as a hex code, e.g. #ffffff', example: '#ffffff'),
                            ),
                            new OA\Property(
                                property: 'text_color',
                                schema: new OA\Schema(type: 'string', nullable: true, pattern: '^#([0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$', description: 'Text color as a hex code, e.g. #000000', example: '#000000'),
                            ),
                            new OA\Property(property: 'file', schema: new OA\Schema(type: 'string', format: 'binary', description: 'Image to show on the page (jpg, jpeg, png, gif or webp)')),
                        ],
                    ),
                ),
            ],
        ),
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
            new OA\Response(response: 403, description: 'Missing the manage permission for this page type'),
            new OA\Response(response: 409, description: 'A page of this type already exists for the platform'),
            new OA\Response(response: 422, description: 'Validation failed (e.g. invalid platform or color, disallowed file type)'),
        ],
    )]
    public function store(SaveStaticPageRequest $request)
    {
        $pageType = $request->route('pageType');
        $validated = $request->validated();

        $existingUrl = StaticPage::where('url_path_segment', $pageType)
            ->where('platform', $validated['platform'])->count();
        if ($existingUrl) {
            // Todo: message will be replaced.
            return abort(409, 'error_message.url_exists');
        }

        $uploadedFile = $request->file('file');
        $file = null;
        if ($uploadedFile) {
            $file = FileHelper::createFile($uploadedFile, File::STATIC_PAGE_PATH);
        }

        $staticPage = StaticPage::create([
            'title' => $validated['title'],
            'content' => $validated['content'],
            'private' => $request->boolean('private'),
            'platform' => $validated['platform'],
            'url_path_segment' => $pageType,
            'file_id' => $file !== null ? $file->id : $file,
            'background_color' => $validated['background_color'] ?? null,
            'text_color' => $validated['text_color'] ?? null,
        ]);

        // Add automatic translation for Static page.
        try {
            event(new ApplyStaticPageAutoTranslationEvent($staticPage));
        } catch (\Exception $e) {
            Log::warning("Translation failed: " . $e->getMessage());
        }

        return ['success' => true, 'message' => 'success_message.static_page_add'];
    }

    /**
     * @param \App\Http\Requests\SaveStaticPageRequest $request
     * @param \App\Models\StaticPage $staticPage
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/{pageType}/{id}',
        tags: ['Static page'],
        summary: 'Update a FAQ or About us static page',
        description: 'PHP does not parse multipart/form-data bodies on a real PUT request, so the fields would arrive empty '
            . 'and the request fails validation (422). Send the update as POST to /api/{pageType}/{id}?_method=PUT instead, '
            . 'which Laravel routes to this operation; the admin portal does the same. '
            . 'Swagger UI "Try it out" sends a real PUT, so use a client such as curl or Postman to test this endpoint with a body.',
        operationId: 'updateStaticPage',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'pageType',
                in: 'path',
                description: 'Static page endpoint: faq-page (FAQ) or about-us-page (About us)',
                required: true,
                schema: new OA\Schema(type: 'string', enum: ['faq-page', 'about-us-page']),
            ),
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Static page ID; must belong to the page type in the path, otherwise 404',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: [
                new OA\MediaType(
                    mediaType: 'multipart/form-data',
                    schema: new OA\Schema(
                        required: ['platform', 'title', 'content'],
                        properties: [
                            new OA\Property(
                                property: 'lang',
                                schema: new OA\Schema(type: 'integer', description: 'Language ID the title and content are saved in; must be a language assigned to the user'),
                            ),
                            new OA\Property(
                                property: 'platform',
                                schema: new OA\Schema(type: 'string', description: 'Platform the page is shown on', enum: ['admin_portal', 'therapist_portal', 'patient_app']),
                            ),
                            new OA\Property(property: 'title', schema: new OA\Schema(type: 'string', description: 'Page title', maxLength: 255)),
                            new OA\Property(
                                property: 'content',
                                schema: new OA\Schema(type: 'string', description: 'Page content as rich text HTML; scripts and other unsafe markup are removed before saving'),
                            ),
                            new OA\Property(property: 'private', schema: new OA\Schema(type: 'boolean', description: 'Whether the page is private')),
                            new OA\Property(
                                property: 'background_color',
                                schema: new OA\Schema(type: 'string', nullable: true, pattern: '^#([0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$', description: 'Background color as a hex code, e.g. #ffffff', example: '#ffffff'),
                            ),
                            new OA\Property(
                                property: 'text_color',
                                schema: new OA\Schema(type: 'string', nullable: true, pattern: '^#([0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$', description: 'Text color as a hex code, e.g. #000000', example: '#000000'),
                            ),
                            new OA\Property(property: 'file', schema: new OA\Schema(type: 'string', format: 'binary', description: 'Image to show on the page; replaces the current file. Send the string "undefined" to remove the current file.')),
                        ],
                    ),
                ),
            ],
        ),
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
            new OA\Response(response: 403, description: 'Missing the manage or translate permission for this page type'),
            new OA\Response(response: 409, description: 'A page of this type already exists for the platform'),
            new OA\Response(response: 422, description: 'Validation failed (e.g. invalid platform or color, disallowed file type)'),
        ],
    )]
    public function update(SaveStaticPageRequest $request, StaticPage $staticPage)
    {
        $this->ensurePageType($request, $staticPage);
        LanguageHelper::validateAssignedLanguage($request->input('lang'));
        $validated = $request->validated();

        $existingStaticPage = StaticPage::where('url_path_segment', $staticPage->url_path_segment)
            ->where('platform', $validated['platform'])->first();

        if ($existingStaticPage && $existingStaticPage->id !== $staticPage->id) {
            // Todo: message will be replaced.
            return abort(409, 'error_message.url_exists');
        }

        $uploadedFile = $request->file('file');

        if ($uploadedFile) {
            $oldFile = File::find($staticPage->file_id);
            if ($oldFile) {
                $oldFile->delete();
            }

            $newFile = FileHelper::createFile($uploadedFile, File::STATIC_PAGE_PATH);
            $staticPage->update([
                'file_id' => $newFile->id,
            ]);
        }

        if ($request->input('file') === 'undefined') {
            $oldFile = File::find($staticPage->file_id);
            if ($oldFile) {
                $oldFile->delete();
            }
        }

        $staticPage->fill([
            'title' => $validated['title'],
            'content' => $validated['content'],
            'private' => $request->boolean('private'),
            'platform' => $validated['platform'],
            'background_color' => $validated['background_color'] ?? null,
            'text_color' => $validated['text_color'] ?? null,
        ]);

        // Remove auto translation flag.
        if ($staticPage->isDirty(['title', 'content'])) {
            $staticPage->auto_translated = false;
        }

        $staticPage->save();

        return ['success' => true, 'message' => 'success_message.static_file.update'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\View\View
     */
    #[OA\Operation\Get(
        path: '/api/page/static',
        tags: ['Static page'],
        summary: 'get static page data',
        operationId: 'getStaticPage',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'url-segment',
                in: 'query',
                description: 'Url',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'platform',
                in: 'query',
                description: 'Platform',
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
    public function getStaticPage(Request $request)
    {
        $platform = $request->input('platform');
        $page = StaticPage::where('url_path_segment', $request->input('url-segment'))
            ->where('platform', $platform)
            ->firstOrFail();

        return view('templates.default', compact('page', 'platform'));
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/page/static-page-data',
        tags: ['Static page'],
        summary: 'get static page data',
        operationId: 'getStaticPageData',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'url-segment',
                in: 'query',
                description: 'Url',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'platform',
                in: 'query',
                description: 'Platform',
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
    public function getStaticPageData(Request $request)
    {
        $page = StaticPage::where('url_path_segment', $request->input('url-segment'))
            ->where('platform', $request->input('platform'))
            ->first();
        return ['success' => true, 'data' => $page ? new StaticPageResource($page) : []];
    }

    /**
     * Get FAQ static pages
     */
    public function getFaqPages()
    {
        return StaticPage::with('file')->where('url_path_segment', 'faq')->get();
    }

    /**
     * Get FAQ content files by IDs.
     *
     * @param \Illuminate\Http\Request $request
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getFaqContentFiles(Request $request)
    {
        $fileIds = $request->input('file_ids', []);
        return File::whereIn('id', $fileIds)->get();
    }

    /**
     * The FAQ and About us endpoints may only access pages of their own type.
     *
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\StaticPage $staticPage
     *
     * @return void
     */
    private function ensurePageType(Request $request, StaticPage $staticPage)
    {
        abort_if($staticPage->url_path_segment !== $request->route('pageType'), 404);
    }
}
