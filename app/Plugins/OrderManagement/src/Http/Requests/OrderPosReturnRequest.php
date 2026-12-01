<?php

declare(strict_types=1);

namespace App\Plugins\OrderManagement\src\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/** POS → website: a return processed on the POS (ADR 0002). */
final class OrderPosReturnRequest extends FormRequest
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
            'returnId' => ['required', 'string', 'max:100'],
            'type' => ['required', 'string', 'in:full,partial'],
            'refundAmount' => ['required', 'numeric', 'min:0'],
            'lines' => ['sometimes', 'array', 'max:200'],
            'lines.*.name' => ['required', 'string', 'max:255'],
            'lines.*.productRef' => ['nullable', 'string', 'max:100'],
            'lines.*.quantity' => ['required', 'numeric', 'min:0'],
            'lines.*.amount' => ['required', 'numeric', 'min:0'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'orderNumber.required' => 'رقم الطلب مطلوب',
            'returnId.required' => 'رقم المرتجع مطلوب',
            'type.in' => 'نوع المرتجع يجب أن يكون full أو partial',
            'refundAmount.required' => 'مبلغ الاسترداد مطلوب',
        ];
    }
}
