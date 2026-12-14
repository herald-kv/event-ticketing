<?php

declare(strict_types=1);

namespace App\Http\Requests\Events;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

final class UploadPosterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('event')) ?? false;
    }

    /**
     * `File::image()->types()` checks the type guessed from the file's actual
     * bytes (finfo), not the client-supplied Content-Type or extension.
     * `dimensions` additionally requires the content to decode as an image.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'poster' => [
                'required',
                File::image()
                    ->types(['jpg', 'jpeg', 'png', 'webp'])
                    ->max(2 * 1024)
                    ->dimensions(Rule::dimensions()->minWidth(100)->minHeight(100)->maxWidth(6000)->maxHeight(6000)),
            ],
        ];
    }
}
