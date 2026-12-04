=== WP Visit Stats ===
Contributors: noice-man
Tags: analytics, visitors, statistics, pageviews, privacy
Requires at least: 6.0
Requires PHP: 8.2
Stable tag: 1.2.0-rc.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

First-party WordPress analytics with visitors, sessions, pageviews and sortable visit metrics for content. Backup for basic Yandex Metrika traffic metrics.

== Description ==
WP Visit Stats provides independent visitor, session and pageview metrics using a WordPress database table and first-party identifiers. It does not use remote analytics APIs. Admin reports include trends, date filters, visits by page/post/CPT, referring domains, campaign source and device types. Browser events require JavaScript, and consent may be required by applicable law.

== Installation ==
Install the plugin ZIP via the WordPress Plugins screen, activate and open "Статистика визитов". Configure privacy settings before use.

== Frequently Asked Questions ==
= Is this a full Yandex Metrika replacement? =
No. It is a fallback for basic visits, sessions and views, not advanced attribution or replay.

= Does it work if WordPress is down? =
No. Tracking requires your WordPress server, PHP and database to work.

= Is cookie consent supported? =
Yes, use the consent_required option and the JavaScript API documented in docs/SETUP.md.

== Changelog ==
= 1.2.0-rc.1 =
* Тестовая сборка для изолированной копии, не рабочее обновление. WPR Update Hub и автообновление этого плагина отключены.
* Компактные таблицы, пакетная миграция, сверка, управляемое переключение и откат.
* Дневные агрегаты, оптимизированные отчёты, аналитический ZIP, диагностика хранилища.
* Миграция не запускается при активации. Требуются отдельные лабораторные флаги, WP-CLI и проверенная резервная копия.
* Холодный архив и освобождение резервных таблиц — только отдельно подтверждённые операции на тестовой копии.

= 1.1.2 =
* Добавлен конструктор воронок из виртуальных целей и закрепление до трёх воронок на главной странице.
* Дашборд загружает отчёт асинхронно, кеширует результаты на пять минут и показывает время расчёта блоков.
* Упрощён запрос атрибуции источников трафика. Схема БД не изменена.
* Воронки отображают независимые достижения или сеансы с каждым этапом, без проверки последовательности.

= 1.1.1 =
* Добавлены виртуальные цели по правилам совпадения, в том числе «Содержит start».
* Поддержаны условия И/ИЛИ, фильтры по странице, источнику и номеру счётчика.
* Добавлены отчёты за период, по дням и по совпавшим исходным событиям; уникальные сеансы и посетители считаются по объединению событий.
* Виртуальные цели работают с накопленной историей без изменения схемы БД и без дополнительных записей событий.

= 1.1.0 =
* Add NDJSON export and additive, repeat-safe import for pageview and goal events across independent WordPress instances.
* Add stable pseudonymous visitor/session keys and event IDs for cross-instance deduplication.
* Preserve existing records; imported duplicates are skipped by unique event ID.

= 1.0.9 =
* Исправлен автор в окне обновления WordPress: показывается разработчик из заголовка плагина, а не служебное имя WPR.
* Обновлена информация о версиях и их фактических изменениях. Механизм сбора статистики и структура базы данных не менялись.


= 1.0.8 =
* Обновлено описание добровольной статистики установок: теперь прямо указано, что она помогает разработчику на ворд-пресс.рф видеть используемые версии и поддерживать безопасное обновление со старых выпусков.
* Уточнено, какие сведения отправляются, как часто, что происходит после отказа и почему отказ не влияет на получение обновлений.
* Сохранён SDK 1.1.2: ручная проверка обновлений получает свежие метаданные, фоновые запросы используют кеш.

= 1.0.7 =
* При нажатии «Проверить обновления» WordPress получает свежую информацию из WPR Update Hub, а не только ранее сохранённые данные. Фоновая проверка по-прежнему использует кеш и ETag.

= 1.0.6 =
* Add first-party goal events, an admin goals report, and opt-in mirroring of Yandex Metrika JavaScript reachGoal calls.
* Do not collect reachGoal parameters; honor first-party consent, DNT, and event retention.

= 1.0.5 =
* Add traffic channels widget: search engines, social networks, referral websites, direct, paid ads, email and UTM campaigns.
* Retroactive session attribution from stored referrer and UTM data, no database migration.
* Integrate WPR Update Hub SDK v2; preserves independent visitor tracking.
* Identify Yandex Browser separately from Chrome.
* Show native WP auto-update toggle without forcing auto-update on, including when hub has no new release.

= 1.0.4 =
* Add WPR Update Hub client v2 for WordPress native plugin updates.

= 1.0.3 =
* Add Today preset and interactive chart tooltips.

= 1.0.2 =
* Add GitHub release checks (superseded by WPR Hub in 1.0.4).

= 1.0.1 =
* Fix zero visitor and pageview columns on the WordPress post/page/CPT list screens.
* Server-side permalink attribution even if cached pages send an outdated post ID.
* Display legacy unassigned pageviews and incrementally recover their post IDs.

= 1.0.0 =
* Initial release.
