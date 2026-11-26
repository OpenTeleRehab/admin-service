<?php

namespace App\Http\Controllers;

use App\Models\File;
use App\Models\User;
use App\Models\Exercise;
use App\Models\Language;
use App\Helpers\FileHelper;
use App\Models\SystemLimit;
use Illuminate\Http\Request;
use App\Helpers\ContentHelper;
use App\Helpers\ExerciseHelper;
use App\Models\AdditionalField;
use App\Exports\ExercisesExport;
use App\Models\ExerciseCategory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use App\Helpers\GoogleTranslateHelper;
use App\Http\Resources\ExerciseResource;
use App\Http\Resources\ExerciseListResource;
use App\Events\ApplyExerciseAutoTranslationEvent;
use App\Helpers\LanguageHelper;
use OpenApi\Spec as OA;

class ExerciseController extends Controller
{
    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/exercise',
        tags: ['Exercise'],
        summary: 'Lists exercise',
        operationId: 'exerciseList',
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

        $query = ExerciseHelper::generateFilterQuery($request);

        if ($authUser->type === User::GROUP_PHC_WORKER) {
            $query->where('share_with_phc_worker', true);
        }

        $exercises = $query->paginate($request->input('page_size'));

        $info = [
            'current_page' => $exercises->currentPage(),
            'total_count' => $exercises->total(),
        ];
        return [
            'success' => true,
            'data' => ExerciseListResource::collection($exercises),
            'info' => $info,
        ];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return array
     */
    public function store(Request $request)
    {
        FileHelper::ensureAllowedFileTypes($request->allFiles());

        $therapistId = $request->input('therapist_id');

        if (!Auth::user() && !$therapistId) {
            return ['success' => false, 'message' => 'error_message.exercise_create'];
        }

        $contentLimit = ContentHelper::getContentLimitLibray(SystemLimit::THERAPIST_CONTENT_LIMIT);

        if ($therapistId) {
            $ownContentCount = $this->countTherapistLibrary($request);

            if ($ownContentCount && $ownContentCount['data'] >= $contentLimit) {
                return ['success' => false, 'message' => 'error_message.content_create.full_limit'];
            }
        }

        $copyId = $request->input('copy_id');

        if ($copyId) {
            // Clone exercise.
            $exercise = Exercise::findOrFail($copyId)->replicate();

            // Append (copy) label to all title translations.
            $titleTranslations = $exercise->getTranslations('title');
            $appendedTitles = array_map(function ($value) {
                // TODO: translate copy label to each language.
                return "$value (Copy)";
            }, $titleTranslations);
            $exercise->setTranslations('title', $appendedTitles);
            $exercise->save();

            // Update form elements.
            $exercise->update([
                'title' => $request->input('title'),
                'sets' => $request->input('sets'),
                'reps' => $request->input('reps'),
                'include_feedback' => $request->boolean('include_feedback'),
                'get_pain_level' => $request->boolean('get_pain_level'),
                'share_to_hi_library' => false,
                'therapist_id' => $therapistId,
                'global' => env('APP_NAME') == 'hi',
                'share_with_phc_worker' => false,
            ]);

            // CLone files.
            $mediaFileIDs = $request->input('media_files', []);
            foreach ($mediaFileIDs as $index => $mediaFileID) {
                $originalFile = File::findOrFail($mediaFileID);
                $file = FileHelper::replicateFile($originalFile);
                $exercise->files()->attach($file->id, ['order' => (int) $index]);
            }
        } else {
            $exercise = Exercise::create([
                'title' => $request->input('title'),
                'sets' => $request->input('sets'),
                'reps' => $request->input('reps'),
                'include_feedback' => $request->boolean('include_feedback'),
                'get_pain_level' => $request->boolean('get_pain_level'),
                'share_to_hi_library' => $request->boolean('share_to_hi_library'),
                'therapist_id' => $therapistId,
                'global' => env('APP_NAME') == 'hi',
                'share_with_phc_worker' => $request->boolean('share_with_phc_worker'),
            ]);
        }

        if (empty($exercise)) {
            return ['success' => false, 'message' => 'error_message.exercise_create'];
        }

        $additionalFields = json_decode($request->input('additional_fields'));
        foreach ($additionalFields as $index => $additionalField) {
            AdditionalField::create([
                'field' => $additionalField->field,
                'value' => $additionalField->value,
                'exercise_id' => $exercise->id
            ]);
        }

        // Upload files and attach to Exercise.
        $this->attachFiles($exercise, $request->allFiles());

        // Attach category to exercise.
        $this->attachCategories($exercise, $request->input('categories'));

        // Add automatic translation for Exercise.
        try {
            event(new ApplyExerciseAutoTranslationEvent($exercise));
        } catch (\Exception $e) {
            Log::warning("Translation failed: " . $e->getMessage());
        }

        return ['success' => true, 'message' => 'success_message.exercise_create'];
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
            return ['success' => false, 'message' => 'error_message.exercise_suggest'];
        }

        $foundExercise = Exercise::find($request->input('id'));

        if (!$foundExercise || !$foundExercise->auto_translated || (int) $foundExercise->therapist_id === (int) $therapistId) {
            return ['success' => false, 'message' => 'error_message.exercise_suggest'];
        }

        $exercise = Exercise::create([
            'title' => $request->input('title'),
            'therapist_id' => $therapistId,
            'parent_id' => $foundExercise->id,
            'global' => env('APP_NAME') == 'hi',
            'suggested_lang' => App::getLocale(),
        ]);

        if (empty($exercise)) {
            return ['success' => false, 'message' => 'error_message.exercise_suggest'];
        }

        $additionalFields = json_decode($request->input('additional_fields'));
        foreach ($additionalFields as $index => $additionalField) {
            AdditionalField::create([
                'field' => $additionalField->field,
                'value' => $additionalField->value,
                'exercise_id' => $exercise->id,
                'parent_id' => $additionalField->id,
                'suggested_lang' => App::getLocale(),
            ]);
        }

        return ['success' => true, 'message' => 'success_message.exercise_suggest'];
    }

    /**
     * @param \App\Models\Exercise $exercise
     *
     * @return \App\Http\Resources\ExerciseResource
     */
    public function show(Exercise $exercise)
    {
        return new ExerciseResource($exercise);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Exercise $exercise
     *
     * @return array
     */
    public function update(Request $request, Exercise $exercise)
    {
        FileHelper::ensureAllowedFileTypes($request->allFiles());

        LanguageHelper::validateAssignedLanguage($request->input('lang'));

        $therapistId = $request->input('therapist_id');

        if (!Auth::user() && !$therapistId) {
            return ['success' => false, 'message' => 'error_message.exercise_update'];
        }

        if ((int) $exercise->therapist_id !== (int) $therapistId) {
            return ['success' => false, 'message' => 'error_message.exercise_update'];
        }

        $exercise->fill([
            'title' => $request->input('title'),
            'sets' => $request->input('sets'),
            'reps' => $request->input('reps'),
            'include_feedback' => $request->boolean('include_feedback'),
            'get_pain_level' => $request->boolean('get_pain_level'),
            'share_to_hi_library' => $request->boolean('share_to_hi_library'),
            'share_with_phc_worker' => $request->boolean('share_with_phc_worker'),
        ]);

        $additionalFields = json_decode($request->input('additional_fields'));
        $additionalFieldIds = [];
        $languages = Language::where('code', '<>', config('app.fallback_locale'))->get();
        $translate = new GoogleTranslateHelper();

        foreach ($additionalFields as $additionalField) {
            $additionalField = AdditionalField::updateOrCreate(
                [
                    'id' => $additionalField->id ?? null,
                ],
                [
                    'field' => $additionalField->field,
                    'value' => $additionalField->value,
                    'exercise_id' => $exercise->id
                ]
            );

            // Remove auto translation flag.
            if ($additionalField->wasChanged()) {
                $exercise->auto_translated = false;
            }

            $additionalFieldIds[] = $additionalField->id;
            if ($additionalField->wasRecentlyCreated) {
                foreach ($languages as $language) {
                    $languageCode = $language->code;
                    $translatedField = $translate->translate($additionalField->field, $languageCode);
                    $translatedValue = $translate->translate($additionalField->value, $languageCode);
                    $additionalField->setTranslation('field', $languageCode, $translatedField);
                    $additionalField->setTranslation('value', $languageCode, $translatedValue);
                    $additionalField->setTranslation('auto_translated', $languageCode, true);
                    $additionalField->save();
                }
            }
        }

        // Remove auto translation flag.
        if ($exercise->isDirty('title')) {
            $exercise->auto_translated = false;
        }

        $exercise->save();

        // Remove deleted additional field.
        AdditionalField::where('exercise_id', $exercise->id)
            ->whereNotIn('id', $additionalFieldIds)
            ->get()
            ->each(function ($additionalFieldId) {
                $additionalFieldId->delete();
            });

        // Remove files.
        $exerciseFileIDs = $exercise->files()->pluck('id')->toArray();
        $mediaFiles = (string) $request->input('media_files', '');
        $mediaFileIDs = array_values(array_filter(explode(',', $mediaFiles), fn ($id) => $id !== ''));
        $removeFileIDs = array_diff($exerciseFileIDs, $mediaFileIDs);

        if (!empty($removeFileIDs)) {
            $exercise->files()->detach($removeFileIDs);
        }

        foreach ($removeFileIDs as $removeFileID) {
            $removeFile = File::find($removeFileID);
            if (!$removeFile) {
                continue;
            }
            $removeFile->delete();
        }

        // Update ordering.
        foreach ($mediaFileIDs as $index => $mediaFileID) {
            DB::table('exercise_file')
                ->where('exercise_id', $exercise->id)
                ->where('file_id', $mediaFileID)
                ->update(['order' => $index]);
        }

        // Upload files and attach to Exercise.
        $this->attachFiles($exercise, $request->allFiles());

        // Attach category to exercise.
        ExerciseCategory::where('exercise_id', $exercise->id)->delete();
        $this->attachCategories($exercise, $request->input('categories'));

        return ['success' => true, 'message' => 'success_message.exercise_update'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Exercise $exercise
     *
     * @return array
     */
    public function approveTranslation(Request $request, Exercise $exercise)
    {
        LanguageHelper::validateAssignedLanguageCode($exercise->suggested_lang);

        $parentExercise = Exercise::find($exercise->parent_id);

        if (!$parentExercise) {
            return ['success' => false, 'message' => 'error_message.exercise_update'];
        }

        $parentExercise->update([
            'title' => $request->input('title'),
            'auto_translated' => false,
        ]);

        $additionalFields = json_decode($request->input('additional_fields'));
        foreach ($additionalFields as $index => $additionalField) {
            $foundAdditionalField = AdditionalField::find($additionalField->parent_id);
            if ($foundAdditionalField) {
                $foundAdditionalField->update([
                    'field' => $additionalField->field,
                    'value' => $additionalField->value,
                    'auto_translated' => false
                ]);
            }
        }

        // Remove submitted translation remaining.
        Exercise::where('suggested_lang', App::getLocale())
            ->where('parent_id', $exercise->parent_id)
            ->delete();

        return ['success' => true, 'message' => 'success_message.exercise_update'];
    }

    /**
     * @param Request $request
     * @return array
     */
    #[OA\Operation\Get(
        path: '/api/library/count/by-therapist',
        tags: ['Exercise'],
        summary: 'Count therapist library',
        operationId: 'therapistLibraryCount',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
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
    public static function countTherapistLibrary(Request $request)
    {
        $therapistId = $request->input('therapist_id');

        $totalLibries = ContentHelper::countTherapistContents($therapistId);

        return [
            'success' => true,
            'data' => $totalLibries
        ];
    }

    /**
     * @param \App\Models\Exercise $exercise
     *
     * @return array
     * @throws \Exception
     */
    #[OA\Operation\Delete(
        path: '/api/exercise/{id}',
        tags: ['Exercise'],
        summary: 'Delete exercise',
        operationId: 'deleteExercise',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'id',
                in: 'path',
                description: 'Exercise id',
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
    public function destroy(Exercise $exercise)
    {
        if ($exercise->suggested_lang) {
            LanguageHelper::validateAssignedLanguageCode($exercise->suggested_lang);
        }

        $exercise->delete();

        return ['success' => true, 'message' => 'success_message.exercise_delete'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \Illuminate\Http\Resources\Json\AnonymousResourceCollection
     */
    #[OA\Operation\Get(
        path: '/api/exercise/list/by-ids',
        tags: ['Exercise'],
        summary: 'Exercise list',
        operationId: 'listExerciseByIds',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'exercise_ids[]',
                in: 'query',
                description: 'Exercise id',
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
        $exerciseIds = $request->input('exercise_ids', []);
        $exercises = Exercise::withTrashed()->whereIn('id', $exerciseIds)->get();
        return ExerciseResource::collection($exercises);
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param \App\Models\Exercise $exercise
     *
     * @return array
     */
    #[OA\Operation\Post(
        path: '/api/exercise/updateFavorite/by-therapist/{exercise}',
        tags: ['Exercise'],
        summary: 'Update favorite exercise',
        operationId: 'updateFavoriteExercise',
        security: [new OA\Security\Requirement(scheme: 'oauth2_security')],
        parameters: [
            new OA\Parameter(
                name: 'exercise',
                in: 'path',
                description: 'Exercise id',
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
    public function updateFavorite(Request $request, Exercise $exercise)
    {
        $favorite = $request->input('is_favorite');
        $therapistId = $request->input('therapist_id');

        ContentHelper::flagFavoriteActivity($favorite, $therapistId, $exercise);
        return ['success' => true, 'message' => 'success_message.exercise_update'];
    }

    /**
     * @param \Illuminate\Http\Request $request
     * @param string $type
     *
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse
     */
    public function export(Request $request, $type)
    {
        return Excel::download(new ExercisesExport($request), "exercises.$type");
    }

    /**
     * @param Exercise $exercise
     * @param array $requestFiles
     *
     * @return void
     */
    private function attachFiles($exercise, $requestFiles)
    {
        foreach ($requestFiles as $index => $uploadedFile) {
            $file = FileHelper::createFile($uploadedFile, File::EXERCISE_PATH, File::EXERCISE_THUMBNAIL_PATH);

            if ($file && $file->id) {
                $exercise->files()->attach($file->id, ['order' => (int) $index]);
            }
        }
    }

    /**
     * @param Exercise $exercise
     * @param string $requestCategories
     *
     * @return void
     */
    private function attachCategories($exercise, $requestCategories)
    {
        $categories = $requestCategories ? explode(',', $requestCategories) : [];
        foreach ($categories as $category) {
            $exercise->categories()->attach($category);
        }
    }

    /**
     * @return \App\Models\Exercise[]|\Illuminate\Database\Eloquent\Collection
     */
    public function getExercises()
    {
        return Exercise::withTrashed()->with('additionalFields')->whereNull('therapist_id')->get();
    }

    /**
     * @return \App\Models\Exercise[]|\Illuminate\Database\Eloquent\Collection
     */
    public function getExercisesForOpenLibrary()
    {
        $query = Exercise::withTrashed()
            ->where('global', true)
            ->where('share_to_hi_library', true);

        return $query->get();
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \App\Models\ExerciseCategory[]|\Illuminate\Database\Eloquent\Collection
     */
    public function getExerciseCategoriesForOpenLibrary(Request $request)
    {
        return ExerciseCategory::where('exercise_id', $request->input('id'))->get();
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return \App\Models\ExerciseCategory[]|\Illuminate\Database\Eloquent\Collection
     */
    public function getExerciseAdditionalFieldsForOpenLibrary(Request $request)
    {
        return AdditionalField::where('exercise_id', $request->input('id'))->get();
    }

    /**
     * @param \Illuminate\Http\Request $request
     *
     * @return mixed
     */
    public function getExerciseFiles(Request $request)
    {
        $excercise = Exercise::withTrashed()->findOrFail($request->input('exercise_id'));
        return $excercise->files()->orderBy('order')->get();
    }
}
