/** ログインした後に、今のページへ戻るログイン画面の URL。戻り先は LoginController が確かめる */
export const loginUrl = (): string =>
  "/login?redirect=" +
  encodeURIComponent(window.location.pathname + window.location.search);
