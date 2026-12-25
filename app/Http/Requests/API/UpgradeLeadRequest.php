<?php

namespace App\Http\Requests\API;

use App\Http\Requests\API\Concerns\ValidatesStoreVideo;
use App\Models\Register;
use Illuminate\Foundation\Http\FormRequest;

class UpgradeLeadRequest extends FormRequest
{
    use ValidatesStoreVideo;

    public function authorize(): bool
    {
        $user = $this->user();

        if (! $user) {
            return false;
        }

        return Register::visibleTo($user)
            ->whereKey($this->input('id'))
            ->exists();
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'id' => $this->route('id'),
        ]);
    }

    public function rules(): array
    {
        return [
            'id' => ['required', 'integer', 'exists:registers,id'],
            'noktp' => ['required', 'string', 'max:20'],
            'photo' => ['required', 'file', 'image', 'mimes:jpg,jpeg,png', 'max:10240'],
            'video' => $this->storeVideoRules(isMissing: ! Register::query()->find($this->input('id'))?->hasVideo()),
        ];
    }

    public function messages(): array
    {
        return [
            'id.required' => 'ID register wajib diisi',
            'id.exists' => 'Data register tidak ditemukan',
            'noktp.required' => 'Nomor KTP wajib diisi',
            'noktp.max' => 'Nomor KTP maksimal 20 karakter',
            'photo.required' => 'Foto KTP wajib diupload',
            'photo.image' => 'File harus berupa gambar',
            'photo.mimes' => 'Format gambar harus jpg, jpeg, atau png',
            'photo.max' => 'Ukuran gambar maksimal 10MB',
            ...$this->storeVideoMessages(),
        ];
    }
}
