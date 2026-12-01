<?php

declare(strict_types=1);

namespace App\Plugins\PosIntegration\src\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class PosCatalogPushRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*.productRef' => ['required', 'string', 'max:100'],
            'items.*.price' => ['nullable', 'numeric', 'min:0'],
            'items.*.isActive' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'قائمة المنتجات مطلوبة',
            'items.*.productRef.required' => 'رقم مرجع المنتج مطلوب',
        ];
    }
}
