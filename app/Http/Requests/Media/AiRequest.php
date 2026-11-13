<?php

namespace App\Http\Requests\Media;

/** Prompt step (prompt) and save step (token + mode + confirm) of the AI edit workflow. */
class AiRequest extends MediaRequest
{
    public function rules(): array
    {
        if ($this->routeIs('image-library.ai.save')) {
            return ['token' => ['required', 'regex:/^[a-f0-9]{32}$/'], 'mode' => ['required', 'in:replace,new'], 'confirm' => ['accepted']];
        }

        return ['prompt' => ['required', 'string', 'min:3', 'max:'.config('media.ai_max_prompt')]];
    }
}
