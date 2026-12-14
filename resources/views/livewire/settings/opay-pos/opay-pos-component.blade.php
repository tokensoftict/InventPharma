@section('pageHeaderTitle','OPay POS Terminals')
@section('pageHeaderDescription','Manage OPay POS Terminals (TN, SN, Merchant ID) and Assigned Staff')

@section('pageHeaderAction')
    @if(userCanView('opay_pos.create'))
        <div class="row">
            <div class="col-sm">
                <div class="mb-4">
                    <button wire:click="new" wire:target="new" wire:loading.attr="disabled" type="button" class="btn btn-primary waves-effect waves-light">
                        <i wire:loading.remove wire:target="new" class="bx bx-plus me-1"></i>
                        <span wire:loading wire:target="new" class="spinner-border spinner-border-sm me-2" role="status"></span>
                        New OPay POS Terminal
                    </button>
                </div>
            </div>
        </div>
    @endif
@endsection

<div>
    @if(View::hasSection('pageHeaderTitle'))
        @include('shared.pageheader')
    @endif

    <div class="card">
        <div class="card-body">
            <div class="row g-2 mb-3 align-items-center">
                <div class="col-md-4">
                    <div class="input-group">
                        <span class="input-group-text"><i class="bx bx-search"></i></span>
                        <input type="text" wire:model.live.debounce.300ms="search" class="form-control" placeholder="Search name, SN, TN, Merchant ID, or user...">
                    </div>
                </div>
                <div class="col-md-3">
                    <select wire:model.live="statusFilter" class="form-select">
                        <option value="all">All Statuses</option>
                        <option value="enabled">Enabled Only</option>
                        <option value="disabled">Disabled Only</option>
                    </select>
                </div>
                <div class="col-md-5 text-md-end text-muted small">
                    POS terminals cannot be deleted because they are linked to transactions. Use Enable / Disable.
                </div>
            </div>

            <div class="table-responsive">
                <table class="table align-middle">
                    <thead>
                    <tr>
                        <th>#</th>
                        <th>Terminal Name</th>
                        <th>Merchant ID</th>
                        <th>POS SN</th>
                        <th>OPay TN</th>
                        <th>Assigned User</th>
                        <th>Status</th>
                        <th>Action</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse($this->get() as $terminal)
                        <tr wire:key="opay-pos-{{ $terminal->id }}">
                            <td>{{ $loop->iteration }}</td>
                            <td>
                                <div class="fw-semibold">{{ $terminal->name }}</div>
                                @if($terminal->notes)
                                    <div class="text-muted small">{{ \Illuminate\Support\Str::limit($terminal->notes, 60) }}</div>
                                @endif
                            </td>
                            <td class="font-monospace">{{ $terminal->merchant_id }}</td>
                            <td class="font-monospace">{{ $terminal->sn }}</td>
                            <td class="font-monospace">{{ $terminal->tn }}</td>
                            <td>{{ $terminal->user?->name ?? '—' }}</td>
                            <td>
                                @if(userCanView('opay_pos.toggle'))
                                    <div class="form-check form-switch mb-0" dir="ltr">
                                        <input wire:change="toggle({{ $terminal->id }})" id="opayPos{{ $terminal->id }}" type="checkbox" class="form-check-input" {{ $terminal->status ? 'checked' : '' }}>
                                        <label class="form-check-label" for="opayPos{{ $terminal->id }}">{{ $terminal->status ? 'Enabled' : 'Disabled' }}</label>
                                    </div>
                                @else
                                    <span class="badge {{ $terminal->status ? 'bg-success' : 'bg-secondary' }}">
                                        {{ $terminal->status ? 'Enabled' : 'Disabled' }}
                                    </span>
                                @endif
                            </td>
                            <td>
                                @if(userCanView('opay_pos.update'))
                                    <a class="btn btn-outline-primary btn-sm edit" wire:click="edit({{ $terminal->id }})" href="javascript:void(0);" title="Edit POS Terminal">
                                        <span wire:loading wire:target="edit({{ $terminal->id }})" class="spinner-border spinner-border-sm me-1" role="status"></span>
                                        <i wire:loading.remove wire:target="edit({{ $terminal->id }})" class="fas fa-pencil-alt"></i>
                                    </a>
                                    @if($terminal->user_id)
                                        <button
                                            type="button"
                                            class="btn btn-outline-warning btn-sm"
                                            wire:click="detachCashier({{ $terminal->id }})"
                                            wire:confirm="Detach {{ $terminal->user?->name ?? 'this cashier' }} from {{ $terminal->name }}?"
                                            title="Detach Cashier from POS Terminal"
                                        >
                                            <span wire:loading wire:target="detachCashier({{ $terminal->id }})" class="spinner-border spinner-border-sm me-1" role="status"></span>
                                            <i wire:loading.remove wire:target="detachCashier({{ $terminal->id }})" class="bx bx-user-x"></i>
                                            Detach
                                        </button>
                                    @endif
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="text-center text-muted py-4">
                                No OPay POS terminals found.
                            </td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>

                {{ $this->get()->links() }}
            </div>
        </div>
    </div>
    @include('component.include.modal')
</div>
