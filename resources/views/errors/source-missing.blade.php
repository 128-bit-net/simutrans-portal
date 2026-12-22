@extends('errors.layout')
@section('status', '404')
@section('message', '入手できませんでした')
@section('description', '「'.$article->title.'」のファイルまたは入手先が見つかりません。')
@section('links')
  <a href="{{ $article->showUrl() }}">
    記事に戻る
    <span aria-hidden="true">&rarr;</span>
  </a>
@endsection
