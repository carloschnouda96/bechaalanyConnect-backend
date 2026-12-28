{{-- The vendor form prints every translatable field, whatever its "hide on edit" flag says. CheckedPageController keeps the stored text of the ones left out. --}}
@php
    $page_translatable_fields = array_values(array_filter($page_translatable_fields, fn ($field) => empty($field['hide_edit'])));
@endphp
@extends('cms::pages/cms-page/form')
