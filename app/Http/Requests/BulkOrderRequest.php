<?php

namespace App\Http\Requests;

use App\Http\Controllers\OrderController;
use App\Models\Order;
use App\Services\Orders\BulkOrderService;
use App\Support\OrderStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

class BulkOrderRequest extends FormRequest
{
    public const FILTER_KEYS = ['q', 'order_status', 'payment_status', 'payment_method', 'fulfillment_type', 'gift', 'range', 'from', 'to'];

    public function authorize(): bool
    {
        return Gate::allows('manage-orders');
    }

    public function rules(): array
    {
        return [
            'kind' => ['required', Rule::in(['status', 'payment', 'note', 'export'])],
            'target' => ['nullable', 'string', 'max:40'],
            'ids' => ['nullable', 'array', 'max:'.BulkOrderService::MAX_SELECTION],
            'ids.*' => ['integer', 'min:1'],
            'select_all' => ['nullable', 'boolean'],
            'filters' => ['nullable', 'array'],
            'token' => ['nullable', 'string', 'max:64'],
            'note' => ['nullable', 'string', 'max:400'],
            'text' => [Rule::requiredIf($this->input('kind') === 'note'), 'nullable', 'string', 'max:400'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($v) {
            if (! $this->boolean('select_all') && ! $this->input('ids')) {
                $v->errors()->add('ids', 'Select at least one order.');
            }
            $kind = $this->input('kind');
            if ($kind === 'status' && ! array_key_exists($this->input('target'), OrderStatus::all())) {
                $v->errors()->add('target', 'Choose a valid order status.');
            }
            if ($kind === 'payment' && ! in_array($this->input('target'), OrderController::PAYMENT_STATUSES, true)) {
                $v->errors()->add('target', 'Choose a valid payment status.');
            }
        });
    }

    /**
     * Explicit ids, or every order matching the filters ("select all filtered"). Capped so one click cannot touch an
     * unbounded set; when the cap is hit the caller is told (see truncated()).
     *
     * @return list<int>
     */
    public function orderIds(): array
    {
        if (! $this->boolean('select_all')) {
            return array_values(array_unique(array_map('intval', $this->input('ids', []))));
        }
        $filters = array_intersect_key((array) $this->input('filters', []), array_flip(self::FILTER_KEYS));

        return Order::query()->filter($filters)->orderBy('id')->limit(BulkOrderService::MAX_SELECTION + 1)->pluck('id')->map(fn ($i) => (int) $i)->all();
    }
}
