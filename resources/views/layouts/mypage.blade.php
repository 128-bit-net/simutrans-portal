@extends('layouts.base')

@push('styles')
  @vite('resources/js/mypage.ts')
  @vite('resources/css/mypage.css')
@endpush

@section('header')
  @include('components.layout.header-mypage')
@endsection

@section('content')
  <div class="mx-auto v2-page-lg">
    <div class="lg:flex lg:gap-8">
      {{-- fit-viewport: 本文を画面の高さに収めるページでは、メニューを本文の高さに合わせて中でスクロールさせ、ページを縦に伸ばさない --}}
      <aside class="hidden lg:block w-64 shrink-0 border-r border-c-sub/10 @hasSection('fit-viewport') relative @endif">
        <div
          class="@hasSection('fit-viewport') absolute inset-0 overflow-y-auto @else sticky top-6 @endif p-3 lg:py-4 lg:pr-3"
        >
          @include('components.layout.sidebar-mypage')
        </div>
      </aside>
      <main class="min-w-0 flex-1">
        @yield('page-content')
      </main>
    </div>
  </div>
@endsection
