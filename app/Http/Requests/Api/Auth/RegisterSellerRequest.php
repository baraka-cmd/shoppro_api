<?php

namespace App\Http\Requests\Api\Auth;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rules\File;

class RegisterSellerRequest extends FormRequest
{
    private const SHOP_CATEGORIES = [
        'fashion',
        'phones_accessories',
        'computing',
        'electronics',
        'home_decor',
        'beauty',
        'food',
        'other',
    ];

    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'account_type' => ['required', 'in:seller'],
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'phone' => ['required', 'string', 'max:20'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
            'password_confirmation' => ['required', 'string', 'min:8'],
            'shop_name' => ['required', 'string', 'max:150'],
            'shop_category' => ['required', 'string', 'in:' . implode(',', self::SHOP_CATEGORIES)],
            'description' => ['required', 'string', 'min:10', 'max:2000'],
            'seller_type' => ['required', 'in:individual,business'],
            'shop_phone' => ['required', 'string', 'max:20'],
            'shop_email' => ['nullable', 'email', 'max:150'],
            'country' => ['required', 'string', 'max:100'],
            'city' => ['required', 'string', 'max:100'],
            'address' => ['nullable', 'string', 'max:255'],
            'accept_terms' => ['required', 'accepted'],
            'accept_seller_terms' => ['required', 'accepted'],
            'id_type' => ['required_with:id_number,id_document,business_license', 'nullable', 'in:cni,passport,license,residence'],
            'id_number' => ['required_with:id_type,id_document,business_license', 'nullable', 'string', 'min:5', 'max:50', 'regex:/^[A-Z0-9\s\-]{5,50}$/i'],
            'id_document' => [
                'required_with:id_type,id_number,business_license',
                'nullable',
                File::types(['jpeg', 'jpg', 'png', 'webp', 'pdf'])->max(5 * 1024),
            ],
            'business_license' => [
                'nullable',
                File::types(['jpeg', 'jpg', 'png', 'webp', 'pdf'])->max(5 * 1024),
            ],
        ];
    }

    protected function prepareForValidation(): void
    {
        $data = [];

        if ($this->has('email')) {
            $data['email'] = strtolower(trim($this->input('email')));
        }

        foreach (['name', 'shop_name', 'shop_email', 'country', 'city', 'address', 'id_number'] as $field) {
            if ($this->has($field) && is_string($this->input($field))) {
                $data[$field] = trim($this->input($field));
            }
        }

        if (isset($data['id_number'])) {
            $data['id_number'] = strtoupper($data['id_number']);
        }

        $this->merge($data);
    }

    protected function failedValidation(Validator $validator): void
    {
        throw new HttpResponseException(
            response()->json([
                'success' => false,
                'message' => 'Erreur de validation',
                'errors' => $validator->errors(),
            ], 422)
        );
    }
}
