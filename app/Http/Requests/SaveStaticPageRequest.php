<?php

namespace App\Http\Requests;

use App\Helpers\FileHelper;
use App\Helpers\HtmlSanitizer;
use App\Models\Translation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveStaticPageRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $color = ['nullable', 'string', 'regex:/^#([0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/'];

        return [
            'title' => ['required', 'string', 'max:255'],
            'content' => ['required', 'string'],
            'platform' => ['required', Rule::in([Translation::ADMIN_PORTAL, Translation::THERAPIST_PORTAL, Translation::PATIENT_APP])],
            'background_color' => $color,
            'text_color' => $color,
        ];
    }

    /**
     * Reject disallowed uploads, and sanitize the rich text content before validation so that
     * content made only of unsafe markup fails `required`. The model sanitizes again on save.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    protected function prepareForValidation(): void
    {
        FileHelper::ensureAllowedFileTypes($this->allFiles());

        if (is_string($this->input('content'))) {
            $this->merge(['content' => HtmlSanitizer::clean($this->input('content'))]);
        }
    }
}
