<?php

namespace App\Http\Requests;

use App\Helpers\HtmlSanitizer;
use Illuminate\Foundation\Http\FormRequest;

class UpdateEmailTemplateRequest extends FormRequest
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
        return [
            'title' => 'required|string',
            'content' => 'required|string',
        ];
    }

    /**
     * Sanitize the rich text content before validation so that content made only of unsafe
     * markup fails `required`. The model sanitizes again on save.
     */
    protected function prepareForValidation(): void
    {
        if (is_string($this->input('content'))) {
            $this->merge(['content' => HtmlSanitizer::clean($this->input('content'))]);
        }
    }
}
