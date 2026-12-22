{{-- 新着カード。一覧ページと同じカード（ArticleCard.tsx）・列数で React が描画する（resources/js/front/pages/LatestCardsPage.tsx）。ページの最後に #app-latest-cards も要る --}}
<script id="data-latest-cards-{{ $key }}" type="application/json">
  @json($cards)
</script>
<div data-latest-cards="data-latest-cards-{{ $key }}" @isset($mobileLimit) data-mobile-limit="{{ $mobileLimit }}" @endisset>読み込み中...</div>
