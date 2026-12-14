@extends('layouts.app')

@section('pageHeaderTitle1', $title)
@section('pageHeaderDescription', $subtitle)

@section('content')
    <livewire:payment-manager.daily-reconciliation-component />
@endsection
