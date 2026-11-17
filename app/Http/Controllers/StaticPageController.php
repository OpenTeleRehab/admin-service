<?php

namespace App\Http\Controllers;

use App\Events\ApplyStaticPageAutoTranslationEvent;
use App\Helpers\FileHelper;
use App\Helpers\LanguageHelper;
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
        path: '/api/static-page',
        tags: ['Static page'],
        summary: 'Lists all static pages',
        operationId: 'staticPageList',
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
        $url = $request->input('url');
        $query = StaticPage::select('id', 'title', 'platform', 'url_path_segment')->where('url_path_segment', $url);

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
     * @param \App\Models\StaticPage $staticPage
     *
     * @return \App\Http\Resources\StaticPageResource
     */
    public function show(StaticPage $staticPage)
    {
        return new StaticPageResource($staticPage);
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/static-page',
        tags: ['Static page'],
        summary: 'Create static pages',
        operationId: 'createStaticPage',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'url',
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
                name: 'private',
                in: 'query',
                description: 'Private',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
            ),
            new OA\Parameter(
                name: 'background_color',
                in: 'query',
                description: 'Background color',
                required: false,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'text_color',
                in: 'query',
                description: 'Text color',
                required: false,
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: [
                new OA\MediaType(
                    mediaType: 'multipart/form-data',
                    schema: new OA\Schema(
                        properties: [
                            new OA\Property(property: 'file', schema: new OA\Schema(description: 'file to upload', type: 'string', format: 'binary')),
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
        ],
    )]
    public function store(Request $request)
    {
        $uploadedFile = $request->file('file');
        $file = null;
        if ($uploadedFile) {
            $file = FileHelper::createFile($uploadedFile, File::STATIC_PAGE_PATH);
        }

        $existingUrl = StaticPage::where('url_path_segment', $request->input('url'))
            ->where('platform', $request->input('platform'))->count();
        if ($existingUrl) {
            // Todo: message will be replaced.
            return abort(409, 'error_message.url_exists');
        }

        $staticPage = StaticPage::create([
            'title' => $request->input('title'),
            'content' => $request->input('content'),
            'private' => $request->boolean('private'),
            'platform' => $request->input('platform'),
            'url_path_segment' => $request->input('url'),
            'file_id' => $file !== null ? $file->id : $file,
            'background_color' => $request->input('background_color'),
            'text_color' => $request->input('text_color')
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
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\StaticPage $staticPage
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/static-page/{id}',
        tags: ['Static page'],
        summary: 'Update static pages',
        operationId: 'updateStaticPage',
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
                name: 'url',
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
                name: 'private',
                in: 'query',
                description: 'Private',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
            ),
            new OA\Parameter(
                name: 'background_color',
                in: 'query',
                description: 'Background color',
                required: false,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'text_color',
                in: 'query',
                description: 'Text color',
                required: false,
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: false,
            content: [
                new OA\MediaType(
                    mediaType: 'multipart/form-data',
                    schema: new OA\Schema(
                        properties: [
                            new OA\Property(property: 'file', schema: new OA\Schema(description: 'file to upload', type: 'string', format: 'binary')),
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
        ],
    )]
    public function update(Request $request, StaticPage $staticPage)
    {
        LanguageHelper::validateAssignedLanguage($request->input('lang'));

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

        $existingStaticPage = StaticPage::where('url_path_segment', $request->input('url'))
            ->where('platform', $request->input('platform'))->first();

        if ($existingStaticPage && $existingStaticPage->id !== $staticPage->id) {
            // Todo: message will be replaced.
            return abort(409, 'error_message.url_exists');
        }

        $staticPage->fill([
            'title' => $request->input('title'),
            'content' => $request->input('content'),
            'private' => $request->boolean('private'),
            'platform' => $request->input('platform'),
            'url_path_segment' => $request->input('url'),
            'background_color' => $request->input('background_color'),
            'text_color' => $request->input('text_color'),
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
}
