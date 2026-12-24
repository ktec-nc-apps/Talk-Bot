# Changelog

All notable changes to Talk-Bot.

## 2.2.5 — 2026-12-25

Three fixes. **Please update if you use the bot in Japanese or Chinese.**
（不具合を 3 つ直しました。**日本語や中国語でお使いの場合は、更新をおすすめします。**）

- Answers with certain characters, among them the kanji 内, 共, 全, 先 and 入, arrive whole and are remembered. They were posted with broken characters and line breaks in the middle, and the bot had forgotten them at the next question.
  （「内」「共」「全」「先」「入」などの漢字を含む回答が、正しく投稿され、記憶にも残るようになりました。これまでは、文字が壊れて途中で改行され、次の質問のときには、そのやり取りを忘れていました。）
- When a long answer stops at the limit and you ask to continue, the bot goes on from there. It took the part that was never posted for told.
  （長い回答が上限で止まった後に「続けて」と頼むと、その続きから答えます。これまでは、投稿されなかった部分も伝えたものとして扱っていました。）
- In a thread, every message of a long answer stays in the thread. From the second one on, they went to the conversation itself.
  （スレッドの中では、長い回答の 2 通目以降も同じスレッドに投稿します。これまでは、会話の本体に出ていました。）

## 2.2.4 — 2026-12-23

Fixes from a second review of the app. AI-Hub 0.1.9 is recommended with it; earlier versions of AI-Hub still work.
（2 回目の点検で見つかった問題を直しました。AI-Hub 0.1.9 と一緒に使うことをおすすめします。それより前の AI-Hub でも動きます。）

- Two messages sent one right after the other are both remembered, and ?reset while an answer is being written really clears the conversation.
  （続けて送った 2 つのメッセージが、両方とも記憶に残るようになりました。回答の作成中に ?reset しても、会話が確実に消えます。）
- ?retry keeps the earlier answer until the new one has been posted; when the retry failed, that exchange was lost.
  （?retry は、新しい回答を投稿できるまで元の回答を残します。これまでは、やり直しに失敗すると、そのやり取りが消えていました。）
- A long answer is posted in several messages instead of being cut off. Code blocks stay whole, and only the first message notifies.
  （長い回答は、途中で切らず、いくつかのメッセージに分けて投稿します。コードの表示は崩れず、通知は最初の 1 通だけです。）
- When there is no answer, the bot says why: the AI service is busy, too slow, not signed in, declined, or the answer was too long.
  （回答できなかったときは、理由（混雑、時間切れ、サインイン切れ、回答の拒否、長すぎる回答）を伝えます。）
- Example code in an answer is no longer missing lines.
  （回答に含まれるコード例の行が欠けることがなくなりました。）

## 2.2.3 — 2026-11-08

Fixes from a review of the app, and every translation reviewed.
（アプリ全体の見直しで見つかった問題を直し、すべての言語の訳を見直しました。）

- A message is answered once only, even when the quick hand-off and the background job both reach it at the same moment, also on servers without a shared cache.
  （素早い受け渡しと後ろの処理の両方が同じメッセージを同時に受け取っても、答えるのは 1 回だけになりました。共有キャッシュの無いサーバーでも同じです。）
- A long message (about 650 Japanese characters or more) is answered again: it no longer overflows the background job's 4,000-byte limit.
  （長いメッセージ（日本語でおよそ 650 文字以上）にも、また答えるようになりました。後ろの処理の 4,000 バイトの上限を超えなくなりました。）
- When AI-Hub is enabled only for some groups, the bot now checks it for the person who wrote, not for the background request with nobody logged in, which made AI-Hub look switched off.
  （AI-Hub を一部のグループだけで有効にしているとき、誰もログインしていない後ろの処理ではなく、書いた本人について確かめるようにしました。これまでは AI-Hub が無効に見えていました。）
- AI-Hub's memory of a conversation is dropped with it when the conversation or the user is deleted, and when an answer is not delivered; turns that are not to be remembered (?summary, ?joke) are not kept by AI-Hub either.
  （会話や利用者を削除したとき、また答えが届かなかったとき、AI-Hub が覚えている会話も一緒に消すようにしました。覚えない決まりのやり取り（?summary・?joke）は、AI-Hub にも残しません。）
- The limit on answers being written at once is counted correctly when several arrive together.
  （同時に作成できる回答の数を、いくつも同時に届いたときにも正しく数えるようにしました。）
- Translations reviewed: the Japanese in full, and every other language line by line for wrong meanings, literal phrasing and inconsistent terms. Talk-Bot is listed in the App Store's AI category as well.
  （訳を見直しました。日本語は全体を、ほかの言語は 1 行ずつ、意味の誤り・直訳・用語の揺れを点検しました。App Store の AI の分類にも載るようにしました。）

## 2.2.2 — 2026-10-19

The bot's replies and settings in twenty-one languages, where until now there were English and Japanese only; and translations corrected after a review, among them the Japanese note shown when AI-Hub is installed but not yet set up. No feature was added or changed.
（ボットの返答と設定画面を 21 の言語に対応させました。これまでは英語と日本語だけでした。あわせて、翻訳の見直しで見つかった誤りを直しました。その中には、AI-Hub をインストール済みで未設定のときに表示される日本語の案内も含まれます。機能の追加や変更はありません。）

## 2.2.1 — 2026-10-11

Only the Japanese text was rewritten — the README, the App Store description and the changelog — to read naturally. No feature was added or changed.
（README・App Store の説明・変更履歴の日本語の文章を、自然な日本語に差し替えただけです。機能の追加や変更はありません。）

## 2.2.0 — 2026-10-08

The AI connection engine has been split out of Talk-Bot into a Hub app of its own,
**AI-Hub**, so that many apps can use AI from one place. From this version, Talk-Bot
requires AI-Hub.
（AI 接続エンジンを Talk-Bot から切り離し、独立した Hub アプリ **AI-Hub** にしました。多くのアプリが、1 か所の設定で AI を使えるようにするためです。このバージョンから、Talk-Bot を使うには AI-Hub のインストールが必要です。）

### Changed

- **The AI connection engine is now the separate app AI-Hub.** One place sets up AI
  — the service, key, model and limits — for Talk-Bot and for the other apps of the
  Base series together. Talk-Bot no longer talks to a model itself; it asks AI-Hub
  for every answer.
  （**AI 接続エンジンを、独立したアプリ AI-Hub に移しました。** AI の設定（サービス・API キー・モデル・利用制限）を 1 か所で行い、Talk-Bot と Base シリーズのほかのアプリで共通に使えます。Talk-Bot は自分でモデルに接続せず、回答のたびに AI-Hub に問い合わせます。）
- **AI-Hub is now required.** Install it and set the AI service, key and model there.
  Talk-Bot's own engine, key and model settings are gone. Until AI-Hub is installed
  and set up, the bot replies with how to do it instead of answering.
  （**AI-Hub が必須になりました。** AI-Hub をインストールし、AI サービス・API キー・モデルを AI-Hub で設定してください。Talk-Bot 側のエンジン・API キー・モデルの設定はなくなりました。AI-Hub をインストールして設定するまでは、ボットは質問に答える代わりに、その手順を返答します。）

### Removed

- **Choosing the AI service, key and model, and the connection test, in Talk-Bot's
  settings** — moved to AI-Hub.
  （**Talk-Bot の設定画面での AI サービス・API キー・モデルの選択と接続テスト** ― AI-Hub に移しました。）
- **The administrator-tools tier** — the path that let an administrator run shell
  tools from a chat message. An administrator who wants a chat assistant with shell
  access uses NetBase's assistant instead.
  （**管理者向けツールの段階** ― 管理者がチャットのメッセージからシェルのツールを実行できる仕組みを廃止しました。シェルを使えるチャットアシスタントが必要な管理者は、NetBase のアシスタントをお使いください。）

### Fixed

- **The same message is answered once, even when it arrives twice at the same moment.** The check was made in two steps and could miss.
  （**同じメッセージが同時に 2 回届いても、回答は 1 回だけになりました。** 重複の確認が 2 段階に分かれていたため、すり抜けることがありました。）
- **When AI-Hub is busy, the bot says so** with a short "please wait" instead of a general "something went wrong".
  （**AI-Hub が混み合っているときは、その旨を伝えるようになりました。** 一般的な「問題が発生しました」ではなく、「しばらくお待ちください」と短く返答します。）
- **The bot's description in Talk** no longer lists the old services.
  （**Talk に表示されるボットの説明** から、古い AI サービスの名前を削除しました。）

## 2.1.0 — 2026-09-29

Switch the model and update Claude Code from the chat.
（チャットから、モデルの切り替えと Claude Code の更新ができるようになりました。）

### New

- **`?model <name or number>` switches the model** (administrators only). Before switching, the
  bot sends the model one short test message and switches only if an answer comes back; a name
  Claude Code does not accept is refused with its reason, and the model stays as it was.
  （**`?model <名前か番号>` でモデルを切り替えられるようになりました**（管理者のみ）。切り替える前にモデルへ短いテストメッセージを送り、回答が返ったときだけ切り替えます。Claude Code が受け付けない名前は理由を示して拒否し、モデルは変わりません。）
- **The short names `fable`, `opus`, `sonnet`, `haiku`** can be used; they always mean the newest
  model of that kind, and the reply says which model actually answers.
  （**短縮名 `fable`・`opus`・`sonnet`・`haiku`** を使えるようになりました。それぞれ、その種類の最新モデルを指します。返答には、実際に回答するモデルの名前を添えます。）
- **`?update` updates the Claude Code the bot uses** (administrators only). The bot says it is
  checking, then posts the old and new version (or that it is up to date) and any models the new
  version adds. Only one update runs at a time.
  （**`?update` で、ボットが使う Claude Code を更新できるようになりました**（管理者のみ）。まず確認中であることを返し、更新前後のバージョン（または最新であること）と、新しいバージョンで使えるようになったモデルを投稿します。更新は同時に 1 つしか実行されません。）

### Fixed

- **`?model` now lists the models the installed Claude Code knows**, read from Claude Code itself.
  The list was written into the app and had fallen behind: `claude-sonnet-5-5` was missing, and
  `?update` would have made it older still.
  （**`?model` で、インストールされている Claude Code が対応するモデルを一覧表示するようになりました。** 一覧は Claude Code 自体から読み取ります。これまでは一覧をアプリに直接書き込んでいたため古くなっており、`claude-sonnet-5-5` が表示されず、`?update` で更新するとさらに差が広がるところでした。）
- **`?model` is a command again.** It was not registered as one, so the model answered it in
  its own words instead of showing the model in use.
  （**`?model` が再びコマンドとして動作するようになりました。** コマンドとして登録されていなかったため、使用中のモデルを表示する代わりに、モデル自身が文章で答えていました。）
- The list of models for the Claude API was brought up to date.
  （Claude API 用のモデル一覧を最新にしました。）

## 2.0.7 — 2026-09-25

A release of fixes. The whole app was reviewed, and everything the review found is fixed here.
Some of the fixes close security gaps, so **updating is recommended**.
（不具合を修正したリリースです。アプリ全体を点検し、見つかった問題をすべて修正しました。セキュリティ上の問題の修正を含むため、**更新をお勧めします**。）

### Security

- **API keys can no longer appear in a conversation.** A network error from Gemini could
  include the key in the message the bot posted; keys are now removed from every error the bot
  reports, and a failed answer posts a short notice instead of the provider's error text.
  （**API キーが会話に表示されないようにしました。** Gemini のネットワークエラーで、キーを含むメッセージがそのまま投稿されることがありました。ボットが報告するすべてのエラーからキーを取り除き、回答に失敗したときは、プロバイダーのエラー文ではなく短い通知を投稿します。）
- **Ordinary users are sandboxed with the Gemini command line tool too**; before, they could
  read files on the server.
  （**Gemini のコマンドラインツールでも、一般ユーザーはサンドボックスで実行されるようになりました。** これまでは、サーバー上のファイルを読めました。）
- **Administrator tools only work where nobody else reads the answer**: an administrator's
  one-to-one conversation with the bot's own account (new setting **The bot's own Talk
  account**), or a conversation they are alone in.
  （**管理者用のツールは、ほかの人に回答が見えない場所でだけ動作するようになりました。** 対象は、管理者とボット用アカウントとの 1 対 1 の会話（新しい設定 **ボット用の Talk アカウント**）か、管理者が 1 人だけ参加している会話です。）
- A signed request can no longer be replayed, and a first message that starts with `-` is no
  longer read as a command-line option.
  （署名付きのリクエストを再送（リプレイ）できないようにしました。また、`-` で始まる最初のメッセージを、コマンドラインのオプションとして解釈しないようにしました。）

### New settings

- **Questions per user per minute** (default 10), **answers in progress at once, per user**
  (default 2) and **for everyone together** (default 4). 0 means no limit.
  （**1 人あたり 1 分間に受け付ける質問の数**（既定 10）、**1 人あたりの同時に作成中の回答の数**（既定 2）、
  **全員合わせて同時に作成中の回答の数**（既定 4）。0 は無制限です。）
- **Days to keep a conversation's history** — forgotten this many days after its last message.
  The default, 0, keeps it until `?reset`, as before.
  （**会話の履歴を残す日数** ― 最後の投稿からこの日数が過ぎると、会話の内容を忘れます。既定値の 0 では、これまでどおり `?reset` するまで残ります。）

### Fixed

- **Nextcloud 31 or later is now required.** On Nextcloud 30 (Talk 20) this kind of bot cannot
  run at all, so it is no longer offered there.
  （**Nextcloud 31 以降が必要になりました。** Nextcloud 30（Talk 20）ではこの種類のボットがまったく動作しないため、対応対象から外しました。）
- Long messages (over about 650 Japanese characters) no longer make Talk fail to send them;
  long conversations no longer exceed the command line's argument limit.
  （長いメッセージ（日本語で約 650 文字を超えるもの）でも、Talk への送信が失敗しないようにしました。長い会話でも、コマンドラインの引数の上限を超えないようにしました。）
- Whether an answer was handed over is decided correctly, so an answer is neither lost nor
  posted twice. On PHP 8.1/8.2 the command line tool's exit code is read correctly, and a timed
  out tool leaves no processes behind.
  （回答の引き渡しに成功したかどうかを正しく判定し、回答が失われたり二重に投稿されたりしないようにしました。PHP 8.1/8.2 でもコマンドラインツールの終了コードを正しく読み取ります。タイムアウトしたコマンドラインツールがプロセスを残さないようにしました。）
- Messages written at the same moment no longer lose part of the history; `?lang` is limited
  to the conversation's moderators.
  （同時に書き込まれたメッセージで、履歴の一部が失われないようにしました。`?lang` を変更できるのは、会話のモデレーターだけになりました。）
- Disabling or removing the app also removes the bot from Talk.
  （アプリを無効化または削除すると、Talk からボットも削除されるようになりました。）
- The command line check in the admin settings ("no path configured", exit code) and
  `?status`'s "Remembered exchanges" are translated; the Japanese wording was reviewed. The app
  description lists the current 15 commands.
  （管理画面のコマンドラインツールの確認結果（パス未設定・終了コード）と、`?status` の「記憶しているやり取り」を翻訳しました。日本語の文言も見直しました。アプリの説明のコマンド一覧を、現在の 15 個に合わせました。）

## 2.0.6 — 2026-09-17

### Changed

- **Nextcloud 35 is now supported. There are no other changes.** The supported range
  is widened from 30–34 to 30–35. The app itself is unchanged from 2.0.5: it was tested
  on Nextcloud 35 against the changes that release makes for apps, and ran without
  modification.
  （**Nextcloud 35 に対応しました。それ以外の変更はありません。** 対応範囲を 30〜34 から 30〜35 に広げました。アプリ本体は 2.0.5 から変わっていません。Nextcloud 35 でアプリ向けに変更された点に照らしてテストし、修正なしで動作することを確認しました。）
