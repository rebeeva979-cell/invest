<?php

declare(strict_types=1);

/**
 * Изолированная витрина финансовых и инвестиционных сервисов для invest.tutkursy.ru (РФ).
 *
 * Особенности:
 * - Самодостаточный PHP-шаблон без зависимостей от Laravel и основного меню tutkursy.ru.
 * - Читает офферы из offers.php, внутренние поля (сети, ставки, холды) в HTML не выводит.
 * - Безопасно пробрасывает UTM и SubID (sub1..sub5) в партнёрские ссылки.
 * - Отправляет в Яндекс.Метрику строго изолированную цель invest_offer_click (не advcake_click).
 * - Выводит обязательную маркировку рекламы РФ (erid) и дисклеймер «не ИИР».
 */

$config = require __DIR__ . '/offers.php';
$site = $config['site'];
$categories = $config['categories'];
$allOffers = $config['offers'];

/**
 * Экранирование HTML.
 */
function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Санитизация входящего GET-параметра для UTM/SubID.
 */
function cleanParam(string $key, string $default = ''): string
{
    if (!isset($_GET[$key]) || !is_string($_GET[$key])) {
        return $default;
    }
    $clean = preg_replace('/[^a-zA-Z0-9._-]/', '', trim($_GET[$key])) ?? '';
    return substr($clean, 0, 64) !== '' ? substr($clean, 0, 64) : $default;
}

/**
 * Сборка исходящей партнёрской ссылки с пробросом sub1..sub5 и входящих UTM.
 */
function buildPartnerUrl(array $offer, string $domain, array $utm): string
{
    $baseUrl = trim((string)($offer['target_url'] ?? ''));
    if ($baseUrl === '') {
        return '#';
    }

    $params = [
        'sub1' => $domain,
        'sub2' => 'cat_' . ($offer['category'] ?? 'other'),
        'sub3' => (string)($offer['slug'] ?? 'unknown'),
        'sub4' => $utm['utm_source'] !== '' ? $utm['utm_source'] : 'direct',
        'sub5' => $utm['utm_campaign'] !== '' ? $utm['utm_campaign'] : 'organic',
    ];

    foreach ($utm as $k => $v) {
        if ($v !== '') {
            $params[$k] = $v;
        }
    }

    $separator = str_contains($baseUrl, '?') ? '&' : '?';
    return $baseUrl . $separator . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
}

/**
 * Проверка, готов ли оффер к показу на проде.
 */
function isOfferReadyForLive(array $offer): bool
{
    $url = (string)($offer['target_url'] ?? '');
    $erid = (string)($offer['erid'] ?? '');

    if ($url === '' || str_contains($url, 'REPLACE_')) {
        return false;
    }
    if ($erid === '' || str_contains($erid, 'REPLACE_')) {
        return false;
    }
    return true;
}

$utm = [
    'utm_source' => cleanParam('utm_source'),
    'utm_medium' => cleanParam('utm_medium'),
    'utm_campaign' => cleanParam('utm_campaign'),
    'utm_content' => cleanParam('utm_content'),
    'utm_term' => cleanParam('utm_term'),
];

$strictLive = (bool)($site['strict_live_mode'] ?? true);
$activeCategory = cleanParam('cat', 'all');
if (!array_key_exists($activeCategory, $categories)) {
    $activeCategory = 'all';
}

$visibleOffers = array_values(array_filter(
    $allOffers,
    static function (array $offer) use ($strictLive): bool {
        if (empty($offer['is_active'])) {
            return false;
        }
        if ($strictLive && !isOfferReadyForLive($offer)) {
            return false;
        }
        return true;
    }
));

// Подсчёт карточек по категориям для фильтров
$categoryCounts = ['all' => count($visibleOffers)];
foreach ($visibleOffers as $offer) {
    $cat = (string)($offer['category'] ?? 'other');
    $categoryCounts[$cat] = ($categoryCounts[$cat] ?? 0) + 1;
}

$metrikaId = (int)($site['metrika_id'] ?? 98005629);
$metrikaGoal = (string)($site['metrika_goal'] ?? 'invest_offer_click');
$domain = (string)($site['domain'] ?? 'invest.tutkursy.ru');
$brandName = (string)($site['brand_name'] ?? 'Tutkursy Инвестиции');
$updatedAt = (string)($site['updated_at'] ?? '07.12.2026');
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Финансовые и инвестиционные сервисы для России | <?= e($brandName) ?></title>
    <meta name="description" content="Сравнение дебетовых и зарубежных карт, сервисов учёта портфеля, брокерских счетов и курсов по финансам для жителей России. Справочный каталог с прямыми переходами на сайты провайдеров.">
    <meta name="robots" content="index, follow">
    <style>
        :root {
            --bg: #f6f8fb;
            --surface: #ffffff;
            --text: #141923;
            --muted: #556070;
            --border: #dfe5ef;
            --accent: #1d4ed8;
            --accent-hover: #1e40af;
            --accent-soft: #eff4ff;
            --warn-bg: #fff8eb;
            --warn-border: #f5d393;
            --warn-text: #7a4c00;
            --radius: 14px;
            --shadow: 0 2px 10px rgba(16, 24, 40, 0.05);
        }

        * {
            box-sizing: border-box;
        }

        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.55;
            -webkit-font-smoothing: antialiased;
        }

        .container {
            max-width: 1120px;
            margin: 0 auto;
            padding: 0 18px;
        }

        header {
            background: var(--surface);
            border-bottom: 1px solid var(--border);
            padding: 14px 0;
        }

        .header-row {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
        }

        .brand {
            font-weight: 700;
            font-size: 18px;
            color: var(--text);
            text-decoration: none;
            letter-spacing: -0.01em;
        }

        .geo-badge {
            font-size: 13px;
            color: var(--muted);
            background: var(--bg);
            border: 1px solid var(--border);
            border-radius: 999px;
            padding: 4px 12px;
        }

        .hero {
            padding: 32px 0 18px;
        }

        .hero h1 {
            margin: 0 0 10px;
            font-size: clamp(24px, 3.6vw, 34px);
            line-height: 1.2;
            letter-spacing: -0.02em;
        }

        .hero p {
            margin: 0;
            max-width: 760px;
            color: var(--muted);
            font-size: 16px;
        }

        .disclaimer-top {
            margin: 18px 0 0;
            padding: 12px 16px;
            background: var(--warn-bg);
            border: 1px solid var(--warn-border);
            border-radius: 10px;
            color: var(--warn-text);
            font-size: 13.5px;
        }

        .filters {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin: 22px 0 24px;
        }

        .filter-btn {
            appearance: none;
            border: 1px solid var(--border);
            background: var(--surface);
            color: var(--text);
            padding: 8px 14px;
            border-radius: 999px;
            font-size: 14px;
            font-weight: 500;
            cursor: pointer;
            transition: background 0.15s ease, border-color 0.15s ease, color 0.15s ease;
        }

        .filter-btn:hover {
            border-color: var(--accent);
            color: var(--accent);
        }

        .filter-btn.is-active {
            background: var(--accent);
            border-color: var(--accent);
            color: #ffffff;
        }

        .filter-count {
            opacity: 0.78;
            font-size: 12.5px;
            margin-left: 4px;
        }

        .offers-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(310px, 1fr));
            gap: 18px;
            margin-bottom: 36px;
        }

        .offer-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 20px;
            box-shadow: var(--shadow);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 14px;
        }

        .offer-card[hidden] {
            display: none;
        }

        .offer-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 10px;
        }

        .offer-title {
            margin: 0;
            font-size: 19px;
            line-height: 1.3;
        }

        .offer-badge {
            flex-shrink: 0;
            font-size: 12px;
            font-weight: 600;
            color: var(--accent);
            background: var(--accent-soft);
            padding: 4px 10px;
            border-radius: 999px;
        }

        .offer-summary {
            margin: 8px 0 0;
            color: var(--muted);
            font-size: 14.5px;
        }

        .offer-list {
            margin: 12px 0 0;
            padding-left: 18px;
            color: var(--text);
            font-size: 14px;
        }

        .offer-list li {
            margin-bottom: 5px;
        }

        .offer-footer {
            display: flex;
            flex-direction: column;
            gap: 10px;
            padding-top: 8px;
            border-top: 1px solid var(--bg);
        }

        .cta-btn {
            display: inline-block;
            width: 100%;
            text-align: center;
            text-decoration: none;
            background: var(--accent);
            color: #ffffff;
            font-weight: 600;
            font-size: 15px;
            padding: 11px 16px;
            border-radius: 10px;
            transition: background 0.15s ease;
        }

        .cta-btn:hover {
            background: var(--accent-hover);
        }

        .ad-mark {
            font-size: 11.5px;
            color: var(--muted);
            line-height: 1.4;
            word-break: break-word;
        }

        .empty-state {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 28px;
            text-align: center;
            color: var(--muted);
            margin-bottom: 36px;
        }

        .info-section {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 24px;
            margin-bottom: 36px;
        }

        .info-section h2 {
            margin: 0 0 12px;
            font-size: 20px;
        }

        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 18px;
        }

        .info-block h3 {
            margin: 0 0 6px;
            font-size: 15.5px;
        }

        .info-block p {
            margin: 0;
            color: var(--muted);
            font-size: 14px;
        }

        footer {
            border-top: 1px solid var(--border);
            background: var(--surface);
            padding: 24px 0 32px;
            color: var(--muted);
            font-size: 13px;
        }

        footer p {
            margin: 0 0 8px;
        }

        footer p:last-child {
            margin-bottom: 0;
        }
    </style>

    <!-- Яндекс.Метрика (счётчик <?= $metrikaId ?>, изолированная цель <?= e($metrikaGoal) ?>) -->
    <script>
        (function(m,e,t,r,i,k,a){
            m[i]=m[i]||function(){(m[i].a=m[i].a||[]).push(arguments)};
            m[i].l=1*new Date();
            for (var j = 0; j < document.scripts.length; j++) {
                if (document.scripts[j].src === r) { return; }
            }
            k=e.createElement(t),a=e.getElementsByTagName(t)[0],k.async=1,k.src=r,a.parentNode.insertBefore(k,a);
        })(window, document, 'script', 'https://mc.yandex.ru/metrika/tag.js', 'ym');

        ym(<?= $metrikaId ?>, 'init', {
            clickmap: true,
            trackLinks: true,
            accurateTrackBounce: true
        });
    </script>
    <noscript><div><img src="https://mc.yandex.ru/watch/<?= $metrikaId ?>" style="position:absolute; left:-9999px;" alt=""></div></noscript>
</head>
<body>
    <header>
        <div class="container header-row">
            <a class="brand" href="/"><?= e($brandName) ?></a>
            <span class="geo-badge">Регион: Россия · обновлено <?= e($updatedAt) ?></span>
        </div>
    </header>

    <main class="container">
        <section class="hero">
            <h1>Финансовые и инвестиционные сервисы для жителей России</h1>
            <p>Собрали на одной странице карты для повседневных трат и зарубежных оплат, трекеры для учёта портфеля, банковские продукты и программы обучения финансам. Выберите нужный раздел и сравните условия на официальных сайтах провайдеров.</p>
            <div class="disclaimer-top" role="note">
                <strong>Отказ от ответственности:</strong> материалы на странице носят справочный характер и не являются индивидуальной инвестиционной рекомендацией (не ИИР). Редакция не оказывает услуги инвестиционного консультирования и не имеет лицензии инвестиционного советника ЦБ РФ.
            </div>
        </section>

        <nav class="filters" aria-label="Фильтр по категориям">
            <?php foreach ($categories as $catKey => $catLabel): ?>
                <?php
                $count = $categoryCounts[$catKey] ?? 0;
                if ($catKey !== 'all' && $count === 0) {
                    continue;
                }
                $isActive = ($activeCategory === $catKey);
                ?>
                <button
                    type="button"
                    class="filter-btn<?= $isActive ? ' is-active' : '' ?>"
                    data-filter="<?= e($catKey) ?>"
                    aria-pressed="<?= $isActive ? 'true' : 'false' ?>"
                >
                    <?= e($catLabel) ?><span class="filter-count">(<?= $count ?>)</span>
                </button>
            <?php endforeach; ?>
        </nav>

        <?php if (count($visibleOffers) === 0): ?>
            <div class="empty-state">
                Список предложений обновляется. Проверьте страницу позже.
            </div>
        <?php else: ?>
            <section class="offers-grid" id="offers-grid" aria-label="Каталог предложений">
                <?php foreach ($visibleOffers as $offer): ?>
                    <?php
                    $offerCat = (string)$offer['category'];
                    $isHidden = ($activeCategory !== 'all' && $activeCategory !== $offerCat);
                    $partnerUrl = buildPartnerUrl($offer, $domain, $utm);
                    $erid = trim((string)($offer['erid'] ?? ''));
                    $advertiserLegal = trim((string)($offer['advertiser_legal'] ?? ''));
                    ?>
                    <article
                        class="offer-card"
                        data-category="<?= e($offerCat) ?>"
                        <?= $isHidden ? 'hidden' : '' ?>
                    >
                        <div>
                            <div class="offer-head">
                                <h2 class="offer-title"><?= e((string)$offer['name']) ?></h2>
                                <?php if (!empty($offer['badge'])): ?>
                                    <span class="offer-badge"><?= e((string)$offer['badge']) ?></span>
                                <?php endif; ?>
                            </div>
                            <p class="offer-summary"><?= e((string)$offer['summary']) ?></p>
                            <?php if (!empty($offer['highlights']) && is_array($offer['highlights'])): ?>
                                <ul class="offer-list">
                                    <?php foreach ($offer['highlights'] as $item): ?>
                                        <li><?= e((string)$item) ?></li>
                                    <?php endforeach; ?>
                                </ul>
                            <?php endif; ?>
                        </div>

                        <div class="offer-footer">
                            <a
                                class="cta-btn"
                                href="<?= e($partnerUrl) ?>"
                                target="_blank"
                                rel="nofollow sponsored noopener noreferrer"
                                data-offer-click="1"
                                data-offer-slug="<?= e((string)$offer['slug']) ?>"
                                data-offer-category="<?= e($offerCat) ?>"
                            >
                                <?= e((string)($offer['cta_label'] ?? 'Перейти на сайт')) ?>
                            </a>
                            <div class="ad-mark">
                                Реклама · <?= e($advertiserLegal !== '' ? $advertiserLegal : 'Рекламодатель уточняется') ?> · erid: <?= e($erid !== '' ? $erid : 'требуется токен') ?>
                            </div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </section>
        <?php endif; ?>

        <section class="info-section" aria-labelledby="how-to-use-title">
            <h2 id="how-to-use-title">Как устроен каталог</h2>
            <div class="info-grid">
                <div class="info-block">
                    <h3>Прямые переходы к провайдерам</h3>
                    <p>Мы не собираем паспортные данные и не оформляем заявки на своей стороне. Кнопка ведёт на официальную страницу банка, брокера или сервиса.</p>
                </div>
                <div class="info-block">
                    <h3>Проверка условий перед оформлением</h3>
                    <p>Тарифы, проценты по вкладам, лимиты кешбэка и комиссии брокеров меняются. Перед подписанием договора сверяйте актуальные документы на сайте организации.</p>
                </div>
                <div class="info-block">
                    <h3>Партнёрское раскрытие</h3>
                    <p>На странице размещены партнёрские ссылки с обязательной маркировкой рекламы. Переход и оформление продукта по ссылке не увеличивают стоимость обслуживания для клиента.</p>
                </div>
            </div>
        </section>
    </main>

    <footer>
        <div class="container">
            <p><strong>Правовая информация:</strong> сайт <?= e($domain) ?> предоставляет справочную информацию о банковских, инвестиционных и образовательных продуктах. Материалы не служат индивидуальной инвестиционной рекомендацией, публичной офертой или гарантией доходности.</p>
            <p>Операции с финансовыми инструментами связаны с риском частичной или полной потери вложенных средств. Прошлая доходность не определяет будущие результаты.</p>
            <p>&copy; <?= date('Y') ?> <?= e($brandName) ?>. Все права на товарные знаки принадлежат их правообладателям.</p>
        </div>
    </footer>

    <script>
        (function () {
            var METRIKA_ID = <?= $metrikaId ?>;
            var METRIKA_GOAL = <?= json_encode($metrikaGoal, JSON_UNESCAPED_UNICODE) ?>;

            // Фильтрация карточек без перезагрузки страницы
            var buttons = document.querySelectorAll('.filter-btn');
            var cards = document.querySelectorAll('.offer-card');

            buttons.forEach(function (btn) {
                btn.addEventListener('click', function () {
                    var selected = btn.getAttribute('data-filter') || 'all';

                    buttons.forEach(function (b) {
                        var active = (b === btn);
                        b.classList.toggle('is-active', active);
                        b.setAttribute('aria-pressed', active ? 'true' : 'false');
                    });

                    cards.forEach(function (card) {
                        var cardCat = card.getAttribute('data-category');
                        card.hidden = !(selected === 'all' || cardCat === selected);
                    });

                    if (window.history && window.history.replaceState) {
                        var url = new URL(window.location.href);
                        if (selected === 'all') {
                            url.searchParams.delete('cat');
                        } else {
                            url.searchParams.set('cat', selected);
                        }
                        window.history.replaceState({}, '', url.toString());
                    }
                });
            });

            // Изолированный трекинг кликов в Яндекс.Метрику (ЛКМ + средняя кнопка)
            function trackOfferClick(link) {
                if (typeof window.ym !== 'function') {
                    return;
                }
                window.ym(METRIKA_ID, 'reachGoal', METRIKA_GOAL, {
                    offer: link.getAttribute('data-offer-slug') || '',
                    category: link.getAttribute('data-offer-category') || '',
                    host: window.location.hostname
                });
            }

            document.addEventListener('click', function (e) {
                var link = e.target.closest('a[data-offer-click="1"]');
                if (link) {
                    trackOfferClick(link);
                }
            });

            document.addEventListener('auxclick', function (e) {
                if (e.button !== 1) {
                    return;
                }
                var link = e.target.closest('a[data-offer-click="1"]');
                if (link) {
                    trackOfferClick(link);
                }
            });
        })();
    </script>
</body>
</html>
