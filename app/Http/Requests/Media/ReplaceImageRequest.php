<?php

namespace App\Http\Requests\Media;

class ReplaceImageRequest extends MediaRequest
{
    public function rules(): array
    {
        $src = $this->input('source');

        return [
            'source' => ['required', 'in:upload,url,cloudinary'],
            'image' => [$src === 'upload' ? 'required' : 'nullable', 'file', 'image', 'mimes:'.implode(',', config('cloudinary.allowed_mimes')), 'max:'.config('cloudinary.max_kb')],
            'url' => [$src === 'url' ? 'required' : 'nullable', 'string', 'max:2048', $this->urlRule()],
            'copy_to_cloudinary' => ['nullable', 'boolean'],
            'cloudinary_url' => [$src === 'cloudinary' ? 'required' : 'nullable', 'string', 'max:2048'],
            'confirm' => ['accepted'],
        ];
    }
}
