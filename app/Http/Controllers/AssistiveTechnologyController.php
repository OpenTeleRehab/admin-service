<?php

namespace App\Http\Controllers;

use App\Events\ApplyAssistiveTechnologyAutoTranslationEvent;
use App\Helpers\FileHelper;
use App\Helpers\LanguageHelper;
use App\Http\Resources\AssistiveTechnologyResource;
use App\Http\Resources\AssistiveTechnologyListResource;
use App\Models\AssistiveTechnology;
use App\Models\File;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AssistiveTechnologyController extends Controller
{
    /**
     * Display a listing of the resource.
     *
     * @return array
     */
    public function index(Request $request)
    {
        if ($request->has('page_size')) {
            $assistiveTechnologies = AssistiveTechnology::query()->paginate($request->integer('page_size'), ['*'], 'page', $request->integer('page', 1));
            return [
                'success' => true,
                'data' => AssistiveTechnologyListResource::collection($assistiveTechnologies),
                'total' => $assistiveTechnologies->total(),
                'current_page' => $assistiveTechnologies->currentPage(),
            ];
        }

        return ['success' => true, 'data' => AssistiveTechnologyListResource::collection(AssistiveTechnology::all())];
    }

    /**
     * Store a newly created resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     *
     * @return array
     */
    public function store(Request $request)
    {
        FileHelper::ensureAllowedFileTypes($request->allFiles());

        $existing = AssistiveTechnology::where('code', $request->input('code'))->count();
        $deletedExisting = AssistiveTechnology::onlyTrashed()
            ->where('code', $request->input('code'))
            ->exists();
        $file = null;

        if ($existing) {
            return abort(409, 'error_message.assistive_technology_exists');
        }

        if ($deletedExisting) {
            return abort(409, 'error_message.assistive_technology_deleted_exists');
        }

        if ($request->hasFile('file')) {
            $file = FileHelper::createFile($request->file('file'), File::ASSISTIVE_TECHNOLOGY_PATH);
        }

        $assistive_technology = AssistiveTechnology::create([
            'code' => $request->input('code'),
            'name' => $request->input('name'),
            'description' => $request->input('description'),
            'file_id' => $file ? $file->id : null,
        ]);

        // Add automatic translation for Assistive Technology.
        try {
            event(new ApplyAssistiveTechnologyAutoTranslationEvent($assistive_technology));
        } catch (\Exception $e) {
            Log::warning("Translation failed: " . $e->getMessage());
        }

        return ['success' => true, 'message' => 'success_message.assistive_technology_add'];
    }

    /**
     * Display the specified resource.
     *
     * @param  \App\Models\AssistiveTechnology  $assistiveTechnology
     *
     * @return \App\Http\Resources\AssistiveTechnologyResource
     */
    public function show(AssistiveTechnology $assistiveTechnology)
    {
        return new AssistiveTechnologyResource($assistiveTechnology);
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection
     */
    public function getAssistiveProducts()
    {
        return AssistiveTechnology::withTrashed()->with('file')->get();
    }

    /**
     * Update the specified resource in storage.
     *
     * @param  \Illuminate\Http\Request  $request
     * @param  \App\Models\AssistiveTechnology  $assistiveTechnology
     *
     * @return array
     */
    public function update(Request $request, AssistiveTechnology $assistiveTechnology)
    {
        FileHelper::ensureAllowedFileTypes($request->allFiles());

        LanguageHelper::validateAssignedLanguage($request->input('lang'));

        $existing = AssistiveTechnology::where('id', '<>', $assistiveTechnology->id)
            ->where('code', $request->input('code'))
            ->count();
        $deletedExisting = AssistiveTechnology::onlyTrashed()
            ->where('code', $request->input('code'))
            ->exists();

        if ($existing) {
            return abort(409, 'error_message.assistive_technology_exists');
        }

        if ($deletedExisting) {
            return abort(409, 'error_message.assistive_technology_deleted_exists');
        }

        // Replace new file.
        $file_id = $assistiveTechnology->file_id;

        if ($request->hasFile('file')) {
            $old_file = File::find($assistiveTechnology->file_id);

            if ($old_file) {
                $old_file->delete();
            }

            $file = FileHelper::createFile($request->file('file'), File::ASSISTIVE_TECHNOLOGY_PATH);

            $file_id = $file->id;
        }

        $assistiveTechnology->fill([
            'code' => $request->input('code'),
            'name' => $request->input('name'),
            'description' => $request->input('description'),
            'file_id' => $file_id,
        ]);

        // Remove auto translation flag.
        if ($assistiveTechnology->isDirty(['name', 'description'])) {
            $assistiveTechnology->auto_translated = false;
        }

        $assistiveTechnology->save();

        return ['success' => true, 'message' => 'success_message.assistive_technology_update'];
    }

    /**
     * Remove the specified resource from storage.
     *
     * @param  \App\Models\AssistiveTechnology  $assistiveTechnology
     *
     * @return array
     */
    public function destroy(AssistiveTechnology $assistiveTechnology)
    {
        $assistiveTechnology->delete();

        return ['success' => true, 'message' => 'success_message.assistive_technology_delete'];
    }

    /**
     * @return array
     */
    public function getAllAssistiveTechnology()
    {
        $assistiveTechnologies = AssistiveTechnology::withTrashed()->get();
        return ['success' => true, 'data' => AssistiveTechnologyListResource::collection($assistiveTechnologies)];
    }
}
