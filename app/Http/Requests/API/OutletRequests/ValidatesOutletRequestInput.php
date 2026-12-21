<?php

namespace App\Http\Requests\API\OutletRequests;

use App\Rules\EvidenceFiles;
use App\Rules\VideoMimeOrSignature;

/**
 * Body shared by submit and resubmit: payload as an object or a JSON string
 * (multipart), staged photos under their outlet column names, a video, and
 * optional evidence files.
 */
trait ValidatesOutletRequestInput
{
    protected function prepareForValidation(): void
    {
        $payload = $this->input('payload');

        if (is_string($payload)) {
            $decoded = json_decode($payload, true);
            $this->merge(['payload' => json_last_error() === JSON_ERROR_NONE ? $decoded : $payload]);
        }
    }

    /** @return array<string, mixed> */
    protected function inputRules(): array
    {
        $image = ['nullable', 'file', 'image', 'mimes:jpg,jpeg,png', 'max:10240'];

        return [
            'reason' => ['nullable', 'string', 'max:2000'],
            'draft' => ['sometimes', 'boolean'],
            'payload' => ['sometimes', 'nullable', 'array'],
            'poto_shop_sign' => $image,
            'poto_depan' => $image,
            'poto_kiri' => $image,
            'poto_kanan' => $image,
            // The owner's identity: a profile change or a NOO correction.
            'poto_ktp' => $image,
            'video' => ['nullable', 'file', new VideoMimeOrSignature, 'max:51200'],
            'evidence' => ['nullable', new EvidenceFiles],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'payload.array' => 'Payload harus berupa objek JSON.',
            'poto_*.image' => 'File harus berupa gambar',
            'poto_*.mimes' => 'Format gambar harus jpg, jpeg, atau png',
            'poto_*.max' => 'Ukuran gambar maksimal 10MB',
            'video.max' => 'Ukuran video maksimal 50MB',
        ];
    }
}
