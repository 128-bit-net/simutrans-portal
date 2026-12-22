<nav aria-label="Sidebar" class="space-y-4">
  <ul class="space-y-4">
    <li>
      <x-ui.link :url="route('admin.index')" :title="'管理トップ'" />
    </li>
    <li>
      X連携
      <ul class="ml-3 space-y-2">
        <li>
          <x-ui.link :url="route('admin.oauth.twitter.authorize')" :title="'認証'" />
        </li>
      </ul>
    </li>
    <li>
      その他
      <ul class="ml-3 space-y-2">
        <li>
          <x-ui.link :url="route('index')" :title="'トップページ'" />
        </li>
        <li>
          <x-ui.link :url="route('mypage.index')" :title="'マイページ'" />
        </li>
      </ul>
    </li>
  </ul>
</nav>
