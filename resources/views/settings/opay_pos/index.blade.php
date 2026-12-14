@extends('layouts.app')

@section('css')
    <link rel="stylesheet" href="{{ asset('plugins/select2/css/select2.min.css') }}">
@endsection

@section('content')
    <livewire:settings.opay-pos.opay-pos-component />
@endsection

@section('js')
    <script src="{{ asset('plugins/select2/js/select2.min.js') }}"></script>
    <script>
        (function () {
            function initCashierSelect2() {
                const $modal = $('#simpleComponentModal');
                const $select = $modal.find('select[name="user_id"]');
                if (!$select.length || typeof $select.select2 !== 'function') {
                    return;
                }

                if ($select.hasClass('select2-hidden-accessible')) {
                    $select.select2('destroy');
                }

                $select.select2({
                    dropdownParent: $modal,
                    width: '100%',
                    placeholder: 'Search and select cashier...',
                    allowClear: true
                });

                $select.off('change.opayPosSelect2').on('change.opayPosSelect2', function () {
                    const compEl = document.querySelector('[wire\\:id]');
                    if (compEl && window.Livewire) {
                        window.Livewire.find(compEl.getAttribute('wire:id')).set('formData.user_id', $(this).val() || '');
                    }
                });
            }

            document.addEventListener('DOMContentLoaded', function () {
                const modalEl = document.getElementById('simpleComponentModal');
                if (modalEl) {
                    modalEl.addEventListener('shown.bs.modal', function () {
                        initCashierSelect2();
                    });
                }
            });
        })();
    </script>
@endsection
