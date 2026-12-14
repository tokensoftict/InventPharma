@extends('layouts.app')

@section('pageHeaderTitle1', $title)
@section('pageHeaderDescription', $subtitle)

@section('content')
    <livewire:payment-manager.account-reconciliation-report-component />
@endsection
