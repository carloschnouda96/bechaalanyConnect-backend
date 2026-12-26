{{-- The vendor page, naming a deleted customer. --}}
@php
    \App\Support\DeletedCustomer::name([$row]);
@endphp
@extends('cms::pages/cms-page/show')
