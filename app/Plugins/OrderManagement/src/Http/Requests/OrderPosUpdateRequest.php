<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POS → website: the cashier changed an accepted cash order's lines or totals (ADR 0001). */
final class OrderPosUpdateRequest extends FormRequest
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
            'orderNumber' => ['required', 'string', 'max:100'],
            'updateId' => ['required', 'string', 'max:100'],
            'subTotal' => ['required', 'numeric', 'min:0'],
            'discount' => ['required', 'numeric', 'min:0'],
            'total' => ['required', 'numeric', 'min:0'],
            'lines' => ['sometimes', 'array', 'max:200'],
            'lines.*.name' => ['required', 'string', 'max:255'],
            'lines.*.productRef' => ['nullable', 'string', 'max:100'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0'],
            'lines.*.price' => ['required', 'numeric', 'min:0'],
            'lines.*.total' => ['required', 'numeric', 'min:0'],
            'lines.*.notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'orderNumber.required' => 'رقم الطلب مطلوب',
            'updateId.required' => 'رقم التعديل مطلوب',
            'total.required' => 'إجمالي الطلب مطلوب',
        ];
    }
}
