<?php

namespace App\Http\Requests\Media;

/** Verify (url only) or change (url + expected_old_url + confirm) an image URL. */
class ImageUrlRequest extends MediaRequest
{
    public function rules(): array
    {
        $change = $this->isMethod('PUT');

        return [
            'url' => ['required', 'string', 'max:2048', $this->urlRule()],
            'expected_old_url' => [$change ? 'required' : 'nullable', 'string', 'max:2048'],
            'confirm' => [$change ? 'accepted' : 'nullable'],
        ];
    }
}
