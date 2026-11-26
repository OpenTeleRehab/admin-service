<?php

namespace App\Http\Controllers;

use App\Events\ApplyMaterialAutoTranslationEvent;
use App\Helpers\ContentHelper;
use App\Helpers\FileHelper;
use App\Helpers\LanguageHelper;
use App\Http\Resources\EducationMaterialResource;
use App\Http\Resources\EducationMaterialListResource;
use App\Models\EducationMaterial;
use App\Models\EducationMaterialCategory;
use App\Models\File;
use App\Models\SystemLimit;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use OpenApi\Spec as OA;

class EducationMaterialController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/education-material',
        tags: ['Education Material'],
        summary: 'Lists education materials',
        operationId: 'educationMaterialList',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'page_size',
                in: 'query',
                description: 'Limit',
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
    public function index(Request $request)
    {
        $authUser = Auth::user();
        $therapistId = $request->input('therapist_id');
        $filter = json_decode($request->input('filter'), true);

        $query = EducationMaterial::select('education_materials.*')->where('education_materials.parent_id', null);

        if ($authUser->type === User::GROUP_PHC_WORKER) {
            $query->where('share_with_phc_worker', true);
        }

        if (!empty($filter['favorites_only'])) {
            $query->join('favorite_activities_therapists', function ($join) use ($therapistId) {
                $join->on('education_materials.id', 'favorite_activities_therapists.activity_id');
            })->where('favorite_activities_therapists.therapist_id', $therapistId)
                ->where('favorite_activities_therapists.type', 'education_materials')
                ->where('favorite_activities_therapists.is_favorite', true);
        }

        if (!empty($filter['my_contents_only'])) {
            $query->where('education_materials.therapist_id', $therapistId);
        }

        if (!empty($filter['suggestions'])) {
            $authUser = Auth::user();
            $translatorLanguages = $authUser->translatorLanguages->pluck('code');

            $query->whereHas('children', function ($q) use ($translatorLanguages) {
                $q->whereIn('suggested_lang', $translatorLanguages);
            });
        }

        $query->where(function ($query) use ($therapistId) {
            $query->whereNull('education_materials.therapist_id');
            if ($therapistId) {
                $query->orWhere('education_materials.therapist_id', $therapistId);
            }
        });

        if (!empty($filter['search_value'])) {
            $locale = App::getLocale();
            $query->whereRaw("JSON_EXTRACT(LOWER(title), \"$.$locale\") LIKE ?", ['%' . strtolower($filter['search_value']) . '%']);
        }

        if ($request->input('categories')) {
            $categories = $request->input('categories');
            foreach ($categories as $category) {
                $query->whereHas('categories', function ($query) use ($category) {
                    $query->where('categories.id', $category);
                });
            }
        }

        $educationMaterials = $query->paginate($request->input('page_size'));

        $info = [
            'current_page' => $educationMaterials->currentPage(),
            'total_count' => $educationMaterials->total(),
        ];
        return [
            'success' => true,
            'data' => EducationMaterialListResource::collection($educationMaterials),
            'info' => $info,
        ];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/education-material',
        tags: ['Education Material'],
        summary: 'Create education materials',
        operationId: 'createEducationMaterial',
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
                name: 'categories',
                in: 'query',
                description: 'Category id',
                required: false,
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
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
        FileHelper::ensureAllowedFileTypes($request->allFiles());

        $therapistId = $request->input('therapist_id');
        if (!Auth::user() && !$therapistId) {
            return ['success' => false, 'message' => 'error_message.education_material_create'];
        }

        $contentLimit = ContentHelper::getContentLimitLibray(SystemLimit::THERAPIST_CONTENT_LIMIT);
        if ($therapistId) {
            $ownContentCount = ExerciseController::countTherapistLibrary($request);

            if ($ownContentCount && $ownContentCount['data'] >= $contentLimit) {
                return ['success' => false, 'message' => 'error_message.content_create.full_limit'];
            }
        }

        $uploadedFile = $request->file('file');
        if ($uploadedFile) {
            $file = FileHelper::createFile($uploadedFile, File::EDUCATION_MATERIAL_PATH, File::EDUCATION_MATERIAL_THUMBNAIL_PATH);
        }

        $copyId = $request->input('copy_id');
        if ($copyId) {
            // Clone education material.
            $educationMaterial = EducationMaterial::findOrFail($copyId)->replicate();

            // Append (copy) label to all title translations.
            $titleTranslations = $educationMaterial->getTranslations('title');
            $appendedTitles = array_map(function ($value) {
                // TODO: translate copy label to each language.
                return "$value (Copy)";
            }, $titleTranslations);
            $educationMaterial->setTranslations('title', $appendedTitles);
            $educationMaterial->save();

            // CLone files.
            if (empty($file)) {
                $originalFile = File::findOrFail($educationMaterial->file_id);
                $file = FileHelper::replicateFile($originalFile);
            }

            // Update form elements.
            $educationMaterial->update([
                'title' => $request->input('title'),
                'share_to_hi_library' => false,
                'file_id' => $file->id,
                'therapist_id' => $therapistId,
                'global' => env('APP_NAME') == 'hi',
                'share_with_phc_worker' => false,
            ]);
        } elseif (!empty($file)) {
            $educationMaterial = EducationMaterial::create([
                'title' => $request->input('title'),
                'share_to_hi_library' => $request->boolean('share_to_hi_library'),
                'file_id' => $file->id,
                'therapist_id' => $therapistId,
                'global' => env('APP_NAME') == 'hi',
                'share_with_phc_worker' => $request->boolean('share_with_phc_worker'),
            ]);
        }

        if (empty($educationMaterial)) {
            return ['success' => false, 'message' => 'error_message.education_material_create'];
        }

        // Attach category to education material.
        $this->attachCategories($educationMaterial, $request->input('categories'));

        // Add automatic translation for Education material.
        try {
            event(new ApplyMaterialAutoTranslationEvent($educationMaterial));
        } catch (\Exception $e) {
            Log::warning("Translation failed: " . $e->getMessage());
        }

        return ['success' => true, 'message' => 'success_message.education_material_create'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function suggest(Request $request)
    {
        $therapistId = $request->input('therapist_id');
        if (!Auth::user() && !$therapistId) {
            return ['success' => false, 'message' => 'error_message.education_material_suggest'];
        }

        $foundEducationMaterial = EducationMaterial::find($request->input('id'));

        if (!$foundEducationMaterial || !$foundEducationMaterial->auto_translated || (int) $foundEducationMaterial->therapist_id === (int) $therapistId) {
            return ['success' => false, 'message' => 'error_message.education_material_suggest'];
        }

        $educationMaterial = EducationMaterial::create([
            'title' => $request->input('title'),
            'file_id' => $request->input('file_id'),
            'therapist_id' => $therapistId,
            'parent_id' => $foundEducationMaterial->id,
            'global' => env('APP_NAME') == 'hi',
            'suggested_lang' => App::getLocale(),
        ]);

        if (empty($educationMaterial)) {
            return ['success' => false, 'message' => 'error_message.education_material_suggest'];
        }
        return ['success' => true, 'message' => 'success_message.education_material_suggest'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\EducationMaterial $educationMaterial
     *
     * @return array
     */
    public function approveTranslation(Request $request, EducationMaterial $educationMaterial)
    {
        LanguageHelper::validateAssignedLanguageCode($educationMaterial->suggested_lang);

        $parentEducationMaterial = EducationMaterial::find($educationMaterial->parent_id);

        if (!$parentEducationMaterial) {
            return ['success' => false, 'message' => 'error_message.education_material_update'];
        }

        $parentEducationMaterial->update([
            'title' => $request->input('title'),
            'auto_translated' => false,
        ]);

        // Remove submitted translation remaining.
        EducationMaterial::where('suggested_lang', App::getLocale())
            ->where('parent_id', $educationMaterial->parent_id)
            ->delete();

        return ['success' => true, 'message' => 'success_message.education_material_update'];
    }

    /**
     * @param \App\Models\EducationMaterial $educationMaterial
     *
     * @return \App\Http\Resources\EducationMaterialResource
     */
    public function show(EducationMaterial $educationMaterial)
    {
        return new EducationMaterialResource($educationMaterial);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\EducationMaterial $educationMaterial
     *
     * @return array
     */
    #[OA\Operation\Put(
        path: '/api/education-material/{id}',
        tags: ['Education Material'],
        summary: 'Update education materials',
        operationId: 'updateEducationMaterial',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Material id',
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
                name: 'lang',
                in: 'query',
                description: 'Language id',
                required: false,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'categories',
                in: 'query',
                description: 'Category id',
                required: false,
                schema: new OA\Schema(type: 'string'),
            ),
        ],
        requestBody: new OA\RequestBody(
            required: true,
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
    public function update(Request $request, EducationMaterial $educationMaterial)
    {
        FileHelper::ensureAllowedFileTypes($request->allFiles());

        LanguageHelper::validateAssignedLanguage($request->input('lang'));

        $therapistId = $request->input('therapist_id');
        if (!Auth::user() && !$therapistId) {
            return ['success' => false, 'message' => 'error_message.education_material_update'];
        }

        if ((int) $educationMaterial->therapist_id !== (int) $therapistId) {
            return ['success' => false, 'message' => 'error_message.education_material_update'];
        }

        $uploadedFile = $request->file('file');
        if ($uploadedFile) {
            $oldFile = File::find($educationMaterial->file_id_no_fallback);
            if ($oldFile) {
                $oldFile->delete();
            }

            $newFile = FileHelper::createFile($uploadedFile, File::EDUCATION_MATERIAL_PATH, File::EDUCATION_MATERIAL_THUMBNAIL_PATH);
            $educationMaterial->fill([
                'title' => $request->input('title'),
                'share_to_hi_library' => $request->boolean('share_to_hi_library'),
                'share_with_phc_worker' => $request->boolean('share_with_phc_worker'),
                'file_id' => $newFile->id,
            ]);
        } else {
            $educationMaterial->fill([
                'title' => $request->input('title'),
                'share_to_hi_library' => $request->boolean('share_to_hi_library'),
                'share_with_phc_worker' => $request->boolean('share_with_phc_worker'),
            ]);
        }

        // Remove auto translation flag.
        if ($educationMaterial->isDirty('title')) {
            $educationMaterial->auto_translated = false;
        }

        $educationMaterial->save();

        // Attach category to education material.
        EducationMaterialCategory::where('education_material_id', $educationMaterial->id)->delete();
        $this->attachCategories($educationMaterial, $request->input('categories'));

        return ['success' => true, 'message' => 'success_message.education_material_update'];
    }

    /**
     * @param \App\Models\EducationMaterial $educationMaterial
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/education-material/{id}',
        tags: ['Education Material'],
        summary: 'Delete education materials',
        operationId: 'deleteEducationMaterial',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Material id',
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
    public function destroy(EducationMaterial $educationMaterial)
    {
        if ($educationMaterial->suggested_lang) {
            LanguageHelper::validateAssignedLanguageCode($educationMaterial->suggested_lang);
        }

        $educationMaterial->delete();

        return ['success' => true, 'message' => 'success_message.education_material_delete'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    #[OA\Operation\Get(
        path: '/api/education-material/list/by-ids',
        tags: ['Education Material'],
        summary: 'Education material list',
        operationId: 'listEducationMaterialByIds',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'material_ids[]',
                in: 'query',
                description: 'Material id',
                required: true,
                schema: new OA\Schema(type: 'array', items: new OA\Schema\Items(type: 'integer')),
            ),
        ],
        responses: [
            new OA\Response(response: '200', description: 'successful operation'),
            new OA\Response(response: 400, description: 'Bad request'),
            new OA\Response(response: 404, description: 'Resource Not Found'),
            new OA\Response(response: 401, description: 'Authentication is required'),
        ],
    )]
    public function getByIds(Request $request)
    {
        $materialIds = $request->input('material_ids', []);
        $materials = EducationMaterial::withTrashed()->whereIn('id', $materialIds)->get();
        return EducationMaterialResource::collection($materials);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\EducationMaterial $educationMaterial
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/education-material/updateFavorite/by-therapist/{educationMaterial}',
        tags: ['Education Material'],
        summary: 'Update favorite material',
        operationId: 'updateFavoriteMaterial',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'educationMaterial',
                in: 'path',
                description: 'Material id',
                required: true,
                schema: new OA\Schema(type: 'integer'),
            ),
            new OA\Parameter(
                name: 'is_favorite',
                in: 'query',
                description: 'Is favorite exercise',
                required: true,
                schema: new OA\Schema(type: 'integer', enum: [0, 1]),
            ),
            new OA\Parameter(
                name: 'therapist_id',
                in: 'query',
                description: 'Therapist id',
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
    public function updateFavorite(Request $request, EducationMaterial $educationMaterial)
    {
        $favorite = $request->input('is_favorite');
        $therapistId = $request->input('therapist_id');

        ContentHelper::flagFavoriteActivity($favorite, $therapistId, $educationMaterial);
        return ['success' => true, 'message' => 'success_message.education_material_update'];
    }

    /**
     * @param EducationMaterial $educationMaterial
     * @param string $requestCategories
     *
     * @return void
     */
    private function attachCategories($educationMaterial, $requestCategories)
    {
        $categories = $requestCategories ? explode(',', $requestCategories) : [];
        foreach ($categories as $category) {
            $educationMaterial->categories()->attach($category);
        }
    }

    /**
     * @return \App\Models\EducationMaterial[]|\Illuminate\Database\Eloquent\Collection
     */
    public function getEducationMaterials()
    {
        return EducationMaterial::withTrashed()->whereNull('therapist_id')->get();
    }

    /**
     * @return \App\Models\EducationMaterial[]|\Illuminate\Database\Eloquent\Collection
     */
    public function getEducationMaterialsForOpenLibrary()
    {
        $query = EducationMaterial::withTrashed()
            ->where('global', true)
            ->where('share_to_hi_library', true);

        return $query->get();
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \App\Models\EducationMaterialCategory[]|\Illuminate\Database\Eloquent\Collection
     */
    public function getEducationMaterialCategoriesForOpenLibrary(Request $request)
    {
        return EducationMaterialCategory::where('education_material_id', $request->input('id'))->get();
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return mixed
     */
    public function getEducationMaterialFiles(Request $request)
    {
        $fileIDs = $request->input('file_ids', []);
        $files = File::whereIn('id', $fileIDs)->get();
        return $files;
    }
}
