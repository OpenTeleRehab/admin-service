<?php

namespace App\Http\Controllers;

use App\Events\ApplyNewLanguageTranslationEvent;
use App\Http\Resources\LanguageResource;
use App\Models\Language;
use Illuminate\Http\Request;
use OpenApi\Spec as OA;

class LanguageController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/language',
        tags: ['Language'],
        summary: 'Lists all languages',
        operationId: 'languageList',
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
            $languages = Language::query()->paginate($request->integer('page_size'), ['*'], 'page', $request->integer('page', 1));
            return [
                'success' => true,
                'data' => LanguageResource::collection($languages),
                'total' => $languages->total(),
                'current_page' => $languages->currentPage(),
            ];
        }

        $languages = Language::all();

        return ['success' => true, 'data' => LanguageResource::collection($languages)];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array|void
     */
    #[OA\Operation\Post(
        path: '/api/language',
        tags: ['Language'],
        summary: 'Create language',
        operationId: 'createlanguage',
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
                name: 'code',
                in: 'query',
                description: 'Code',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'rtl',
                in: 'query',
                description: 'RTL',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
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
        $code = $request->input('code');
        $rtl = $request->boolean('rtl');
        $availableLanguage = Language::where('code', $code)->count();
        if ($availableLanguage) {
            return abort(409, 'error_message.language_exists');
        }

        Language::create([
            'name' => $request->input('name'),
            'code' => $code,
            'rtl' => $rtl,
        ]);

        return ['success' => true, 'message' => 'success_message.language_add'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Language $language
     *
     * @return array|void
     */
    #[OA\Operation\Put(
        path: '/api/language/{id}',
        tags: ['Language'],
        summary: 'Update language',
        operationId: 'updateLanguage',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Language id',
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
                name: 'code',
                in: 'query',
                description: 'Code',
                required: true,
                schema: new OA\Schema(type: 'string'),
            ),
            new OA\Parameter(
                name: 'rtl',
                in: 'query',
                description: 'RTL',
                required: false,
                schema: new OA\Schema(type: 'boolean'),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function update(Request $request, Language $language)
    {
        $code = $request->input('code');
        $rtl = $request->boolean('rtl');
        $availableLanguage = Language::where('id', '<>', $language->id)
            ->where('code', $code)
            ->count();
        if ($availableLanguage) {
            return abort(409, 'error_message.language_exists');
        }

        $language->update([
            'name' => $request->input('name'),
            'code' => $code,
            'rtl' => $rtl,
        ]);

        return ['success' => true, 'message' => 'success_message.language_update'];
    }

    /**
     * @param \App\Models\Language $language
     *
     * @return array|void
     */
    #[OA\Operation\Put(
        path: '/api/language_auto_translate/{id}',
        tags: ['Language'],
        summary: 'Auto translate by language',
        operationId: 'autoTranslateLanguage',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function autoTranslate(Language $language)
    {
        if (!$language || !$language->code) {
            return abort(500, 'error_message.language_exists');
        }

        event(new ApplyNewLanguageTranslationEvent($language->code));
        $language->update(['auto_translated' => true]);

        return ['success' => true, 'message' => 'success_message.auto_translated'];
    }

    /**
     * @param \App\Models\Language $language
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/language/{id}',
        tags: ['Language'],
        summary: 'Delete language',
        operationId: 'deleteLanguage',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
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
    public function destroy(Language $language)
    {
        if (!$language->isUsed()) {
            $language->delete();
            return ['success' => true, 'message' => 'success_message.language_delete'];
        }
        return ['success' => false, 'message' => 'error_message.language_delete'];
    }

    /**
     * @param integer $id
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/language/by-id/{id}',
        tags: ['Language'],
        summary: 'Get language by id',
        operationId: 'GetlanguageById',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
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
    public function getById($id)
    {
        return ['success' => true, 'data' => Language::find($id)];
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection|static[]
     */
    public function getLanguages()
    {
        return Language::all();
    }
}
