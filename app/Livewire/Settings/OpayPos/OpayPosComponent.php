<?php

namespace App\Livewire\Settings\OpayPos;

use App\Models\OpayPosTerminal;
use App\Models\User;
use App\Traits\SimpleComponentTrait;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Livewire\Component;

class OpayPosComponent extends Component
{
    use SimpleComponentTrait;

    public string $statusFilter = 'all';

    public function mount(): void
    {
        $this->model = OpayPosTerminal::class;
        $this->modalName = 'OPay POS Terminal';
        $this->data = [
            'name' => ['label' => 'Terminal Name / Label', 'type' => 'text'],
            'merchant_id' => ['label' => 'Merchant ID (Branch ID)', 'type' => 'text'],
            'sn' => ['label' => 'POS Serial Number (SN)', 'type' => 'text'],
            'tn' => ['label' => 'OPay TN (10 digits starting with 6)', 'type' => 'text'],
            'user_id' => [
                'label' => 'Assigned User',
                'type' => 'select',
                'options' => $this->activeUsersOptions(),
            ],
            'notes' => ['label' => 'Notes (Optional)', 'type' => 'textarea'],
        ];

        $this->newValidateRules = $this->validationRules();
        $this->updateValidateRules = $this->validationRules();

        $this->initControls();
    }

    public function custom_query()
    {
        $query = OpayPosTerminal::query()->with('user');

        if ($this->statusFilter === 'enabled') {
            $query->where('status', true);
        } elseif ($this->statusFilter === 'disabled') {
            $query->where('status', false);
        }

        $search = trim($this->search ?? '');
        if ($search !== '') {
            $like = '%' . $search . '%';
            $query->where(function ($q) use ($like) {
                $q->where('name', 'like', $like)
                    ->orWhere('merchant_id', 'like', $like)
                    ->orWhere('sn', 'like', $like)
                    ->orWhere('tn', 'like', $like)
                    ->orWhereHas('user', fn ($uq) => $uq->where('name', 'like', $like));
            });
        }

        return $query->orderByDesc('id')->paginate(\App\Classes\Settings::$pagination);
    }

    public function save(): void
    {
        $this->normalizeFormInput();
        $this->validate($this->validationRules());

        $model = $this->parseData(new OpayPosTerminal());
        $model->status = true;
        $model->save();

        $this->dispatch('refreshData', []);
        $this->dispatch(':refresh');
        $this->dispatch('closeModal', []);
    }

    public function update($id): void
    {
        $this->modelId = $id;
        $this->normalizeFormInput();
        $this->validate($this->validationRules((int) $id));

        $model = OpayPosTerminal::findOrFail($id);
        $model = $this->parseData($model);
        $model->save();

        $this->dispatch('refreshData', []);
        $this->dispatch(':refresh');
        $this->dispatch('closeModal', []);
    }

    public function destroy($id): void
    {
        abort(403, 'OPay POS terminals cannot be deleted. Use Enable/Disable instead.');
    }

    public function detachCashier(int $id): void
    {
        $terminal = OpayPosTerminal::findOrFail($id);
        $terminal->user_id = null;
        $terminal->save();

        $this->dispatch('refreshData', []);
        $this->dispatch(':refresh');
    }

    public function render()
    {
        return view('livewire.settings.opay-pos.opay-pos-component');
    }

    private function activeUsersOptions(): array
    {
        return User::query()
            ->where('status', 1)
            ->when(Schema::hasColumn('users', 'is_cashier'), fn ($q) => $q->where('is_cashier', true))
            ->orderBy('name')
            ->get(['id', 'name'])
            ->toArray();
    }

    private function normalizeFormInput(): void
    {
        foreach (['name', 'merchant_id', 'sn', 'tn', 'notes'] as $field) {
            if (isset($this->formData[$field]) && is_string($this->formData[$field])) {
                $this->formData[$field] = trim($this->formData[$field]);
            }
        }
    }

    private function validationRules(?int $ignoreId = null): array
    {
        $snUnique = Rule::unique('opay_pos_terminals', 'sn');
        if ($ignoreId !== null) {
            $snUnique->ignore($ignoreId);
        }

        $compositeUnique = Rule::unique('opay_pos_terminals', 'tn')
            ->where(fn ($q) => $q
                ->where('merchant_id', $this->formData['merchant_id'] ?? '')
                ->where('sn', $this->formData['sn'] ?? ''));

        if ($ignoreId !== null) {
            $compositeUnique->ignore($ignoreId);
        }

        $userExistsRule = Rule::exists('users', 'id')->where('status', 1);
        if (Schema::hasColumn('users', 'is_cashier')) {
            $userExistsRule->where('is_cashier', true);
        }

        return [
            'formData.name' => ['required', 'string', 'min:2', 'max:120'],
            'formData.merchant_id' => ['required', 'string', 'max:64'],
            'formData.sn' => ['required', 'string', 'max:64', $snUnique],
            'formData.tn' => ['required', 'regex:/^6\d{9}$/', $compositeUnique],
            'formData.user_id' => [$ignoreId === null ? 'required' : 'nullable', 'integer', $userExistsRule],
            'formData.notes' => ['nullable', 'string', 'max:1000'],
        ];
    }

    protected function validationAttributes(): array
    {
        return [
            'formData.name' => 'terminal name',
            'formData.merchant_id' => 'merchant ID',
            'formData.sn' => 'POS serial number (SN)',
            'formData.tn' => 'OPay TN',
            'formData.user_id' => 'assigned user',
            'formData.notes' => 'notes',
        ];
    }

    protected function messages(): array
    {
        return [
            'formData.tn.regex' => 'The OPay TN must be a 10-digit number starting with 6 (e.g. 6123456789).',
        ];
    }
}
