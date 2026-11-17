<?php

namespace App\Http\Controllers;

use App\Helpers\ContentHelper;
use App\Http\Resources\ProfessionResource;
use App\Http\Resources\SystemLimitResource;
use App\Models\Profession;
use App\Models\SystemLimit;
use Illuminate\Http\Request;
use OpenApi\Spec as OA;

class SystemLimitController extends Controller
{
    /**
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/system-limit',
        tags: ['System limit'],
        summary: 'Lists all system limt',
        operationId: 'systemLimitList',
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
        $staticPages = SystemLimit::all();

        return ['success' => true, 'data' => SystemLimitResource::collection($staticPages)];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\SystemLimit $systemLimit
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/system-limit/{id}',
        tags: ['System limit'],
        summary: 'Update system limt',
        operationId: 'updateSystemLimit',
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
                name: 'value',
                in: 'query',
                description: 'Value',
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
    public function update(Request $request, SystemLimit $systemLimit)
    {
        if (!is_null($request->input('value'))) {
            $systemLimit->update([
                'value' => $request->input('value')
            ]);
        }

        return ['success' => true, 'message' => 'success_message.system_limit_update'];
    }

    /**
     * @param Request $request
     * @return int
     */
    #[OA\Operation\Get(
        path: '/api/setting/library-limit',
        tags: ['System limit'],
        summary: 'Get library content limit',
        operationId: 'getLibraryContentLimit',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'type',
                in: 'query',
                description: 'Type',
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
    public function getContentLimitForLibrary(Request $request)
    {
        $type = $request->input('type');
        $contentLimit = ContentHelper::getContentLimitLibray($type);

        return $contentLimit;
    }

    /**
     * @param Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/system-limit/list/by-type',
        tags: ['System limit'],
        summary: 'Get system limit by type',
        operationId: 'getSystemLimitByType',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'type',
                in: 'query',
                description: 'Type',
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
    public function getSystemLimitByType(Request $request)
    {
        $type = $request->input('type');
        $Limit = SystemLimit::where('content_type', $type)->first();

        return ['success' => true, 'data' => $Limit];
    }
}
