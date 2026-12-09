<?php

namespace App\Http\Requests;

use App\Models\SubmissionComment;
use Illuminate\Foundation\Http\FormRequest;

class StoreSubmissionCommentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        // Trimmed before the rules run so a comment of only spaces fails
        // "required" instead of being stored as an empty bubble.
        $this->merge(['body' => trim((string) $this->input('body', ''))]);
    }

    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:'.SubmissionComment::MAX_BODY_LENGTH],
            'parent_id' => ['nullable', 'integer'],
        ];
    }

    public function messages(): array
    {
        return [
            'body.required' => 'Write a comment before posting.',
            'body.max' => 'Comments are capped at '.SubmissionComment::MAX_BODY_LENGTH.' characters.',
        ];
    }
}
