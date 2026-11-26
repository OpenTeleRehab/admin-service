@extends('layouts.app')

@section('title')
    {{ $title }}
@endsection

@section('content')
    {!! \App\Helpers\HtmlSanitizer::cleanCached($page->content) !!}
@endsection
