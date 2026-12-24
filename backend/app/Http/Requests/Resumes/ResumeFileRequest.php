<?php

namespace App\Http\Requests\Resumes;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * A PDF upload (new resume or replacement). The type is checked three ways: the
 * extension, the MIME type detected from the content, and the "%PDF-" signature itself.
 */
class ResumeFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => [
                'required',
                'file',
                'extensions:pdf',
                'mimetypes:application/pdf',
                'max:'.config('hiresense.resumes.max_kb'),
            ],
        ];
    }

    public function messages(): array
    {
        return [
            'file.required' => 'Choose a PDF resume to upload.',
            'file.extensions' => 'Only PDF resumes are accepted.',
            'file.mimetypes' => 'Only PDF resumes are accepted.',
            'file.max' => 'The resume must be 5 MB or smaller.',
        ];
    }

    public function after(): array
    {
        return [function (Validator $validator) {
            if ($validator->errors()->has('file') || ! $this->hasFile('file')) {
                return;
            }
            $head = (string) file_get_contents($this->file('file')->getRealPath(), false, null, 0, 1024);
            if (! str_contains($head, '%PDF-')) {
                $validator->errors()->add('file', 'This file is not a valid PDF.');
            }
        }];
    }
}
