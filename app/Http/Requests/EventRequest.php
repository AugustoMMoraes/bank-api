<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class EventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'in:deposit,withdraw,transfer'],
            'amount' => ['required', 'integer', 'min:1'],
            'destination' => ['required_if:type,deposit,transfer', 'string', 'different:origin'],
            'origin' => ['required_if:type,withdraw,transfer', 'string'],
        ];
    }
}
