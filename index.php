<?php

declare(strict_types=1);

/**
 * Изолированная витрина финансовых и инвестиционных сервисов для invest.tutkursy.ru (РФ).
 *
 * Особенности:
 * - Самодостаточный PHP-шаблон без зависимостей от Laravel и основного меню tutkursy.ru.
 * - Читает офферы из offers.php, внутренние поля (сети, ставки, холды) в HTML не выводит.
 * - Интерактивная таблица сравнения дебетовых карт на чистом JS (фильтры по задачам + сортировка).
 * - Отдельные разделы: Кредитные карты, Вклады, Брокеры и ИИС-3, РКО для ИП/ООО, Страхование (+ слот виджета ОСАГО/Ипотека Pampadu), Зарубежные оплаты, Обучение.
 * - Безопасно пробрасывает UTM и SubID (sub1..sub5) в партнёрские ссылки.
 * - Отправляет в Яндекс.Метрику строго изолированную цель invest_offer_click (не advcake_click).
 * - Выводит обязательную маркировку рекламы РФ (erid) и дисклеймер «не ИИР».
 */

$config = require __DIR__ . '/offers.php';
$site = $config['site'];
$allOffers = $config['offers'] ?? [];

function e(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function cleanParam(string $key, string $default = ''): string
{
    if (!isset($_GET[$key]) || !is_string($_GET[$key])) {
        return $default;
    }
    $clean = preg_replace('/[^a-zA-Z0-9._-]/', '', trim($_GET[$key])) ?? '';
    return substr($clean, 0, 64) !== '' ? substr($clean, 0, 64) : $default;
}

function buildPartnerUrl(array $offer, string $domain, array $utm, string $placement = ''): string
{
    $baseUrl = trim((string)($offer['target_url'] ?? ''));
    if ($baseUrl === '') {
        return '#';
    }

    $sub2 = $placement !== '' ? $placement : ('cat_' . ($offer['category'] ?? 'other'));

    $params = [
        'sub1' => $domain,
        'sub2' => $sub2,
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

function formatAdMark(array $offer, bool $strictLive): string
{
    $legal = trim((string)($offer['advertiser_legal'] ?? ''));
    $erid = trim((string)($offer['erid'] ?? ''));
    $legalText = $legal !== '' ? $legal : 'Рекламодатель уточняется';

    if (!$strictLive && ($erid === '' || str_contains($erid, 'REPLACE_'))) {
        return 'Реклама · ' . $legalText . ' · erid подставляется перед публикацией';
    }
    return 'Реклама · ' . $legalText . ' · erid: ' . ($erid !== '' ? $erid : 'требуется токен');
}

/**
 * Цветовая монограмма банка/бренда для всех разделов каталога.
 *
 * @return array{letter: string, bg: string, fg: string}
 */
function bankAvatar(string $slug, string $fallbackName = ''): array
{
    $map = [
        'alfabank-debet' => ['letter' => 'А', 'bg' => '#fef2f2', 'fg' => '#dc2626'],
        'alfabank-credit-60' => ['letter' => 'А', 'bg' => '#fef2f2', 'fg' => '#dc2626'],
        'alfa-investments' => ['letter' => 'А', 'bg' => '#fef2f2', 'fg' => '#dc2626'],
        'alfabank-business-rko' => ['letter' => 'А', 'bg' => '#fef2f2', 'fg' => '#dc2626'],
        'vtb-debet-mir' => ['letter' => 'В', 'bg' => '#eff6ff', 'fg' => '#1d4ed8'],
        'vtb-credit-karta' => ['letter' => 'В', 'bg' => '#eff6ff', 'fg' => '#1d4ed8'],
        'uralsib-pribyl' => ['letter' => 'У', 'bg' => '#f5f3ff', 'fg' => '#6d28d9'],
        'uralsib-credit-120' => ['letter' => 'У', 'bg' => '#f5f3ff', 'fg' => '#6d28d9'],
        'otpbank-debet' => ['letter' => 'О', 'bg' => '#f0fdf4', 'fg' => '#15803d'],
        'otpbank-credit-120' => ['letter' => 'О', 'bg' => '#f0fdf4', 'fg' => '#15803d'],
        'gazprombank-debet' => ['letter' => 'Г', 'bg' => '#eef2ff', 'fg' => '#1e3a8a'],
        'gazprombank-deposit' => ['letter' => 'Г', 'bg' => '#eef2ff', 'fg' => '#1e3a8a'],
        'mtsbank-debet' => ['letter' => 'М', 'bg' => '#fff1f2', 'fg' => '#e11d48'],
        'ozon-bank-card' => ['letter' => 'O', 'bg' => '#eff6ff', 'fg' => '#005bff'],
        'tbank-platinum' => ['letter' => 'Т', 'bg' => '#fefce8', 'fg' => '#a16207'],
        'tbank-deposit' => ['letter' => 'Т', 'bg' => '#fefce8', 'fg' => '#a16207'],
        'tbank-investments' => ['letter' => 'Т', 'bg' => '#fefce8', 'fg' => '#a16207'],
        'tbank-business-rko' => ['letter' => 'Т', 'bg' => '#fefce8', 'fg' => '#a16207'],
        'tbank-insurance' => ['letter' => 'Т', 'bg' => '#fefce8', 'fg' => '#a16207'],
        'finuslugi' => ['letter' => 'Ф', 'bg' => '#ecfdf5', 'fg' => '#047857'],
        'domrf-deposit' => ['letter' => 'Д', 'bg' => '#ecfdf5', 'fg' => '#065f46'],
        'bks-broker' => ['letter' => 'Б', 'bg' => '#eff6ff', 'fg' => '#0369a1'],
        'finam-broker' => ['letter' => 'Ф', 'bg' => '#eff6ff', 'fg' => '#1e40af'],
        'snowball-income' => ['letter' => 'S', 'bg' => '#f0f9ff', 'fg' => '#0284c7'],
        'tochka-bank-rko' => ['letter' => 'Т', 'bg' => '#f5f3ff', 'fg' => '#5b21b6'],
        'modulbank-rko' => ['letter' => 'М', 'bg' => '#eff6ff', 'fg' => '#1d4ed8'],
        'sberbusiness-rko' => ['letter' => 'С', 'bg' => '#f0fdf4', 'fg' => '#15803d'],
        'moedelo-buh' => ['letter' => 'М', 'bg' => '#fff7ed', 'fg' => '#c2410c'],
        'kontur-elba' => ['letter' => 'Э', 'bg' => '#ecfeff', 'fg' => '#0e7490'],
        'soglasie-insurance' => ['letter' => 'С', 'bg' => '#fff7ed', 'fg' => '#ea580c'],
        'vsk-insurance' => ['letter' => 'В', 'bg' => '#eff6ff', 'fg' => '#1e40af'],
        'platipomiru' => ['letter' => 'П', 'bg' => '#eef2ff', 'fg' => '#4338ca'],
        'wanttopay-foreign' => ['letter' => 'W', 'bg' => '#f0f9ff', 'fg' => '#0369a1'],
        'easypay-foreign' => ['letter' => 'E', 'bg' => '#ecfdf5', 'fg' => '#047857'],
        'sf-education' => ['letter' => 'SF', 'bg' => '#eef2ff', 'fg' => '#3730a3'],
        'salid-bonds-income' => ['letter' => 'О', 'bg' => '#ecfdf5', 'fg' => '#047857'],
        'salid-invest-school' => ['letter' => 'Ш', 'bg' => '#f0f9ff', 'fg' => '#0369a1'],
        'salid-eduson-finance' => ['letter' => 'E', 'bg' => '#f5f3ff', 'fg' => '#6d28d9'],
        'uprav-finance-business' => ['letter' => 'Р', 'bg' => '#fef2f2', 'fg' => '#b91c1c'],
        'netology-finance-analytics' => ['letter' => 'Н', 'bg' => '#f5f3ff', 'fg' => '#7c3aed'],
        'karpov-courses-analytics' => ['letter' => 'K', 'bg' => '#fff7ed', 'fg' => '#c2410c'],
        'zerocoder-ai-business' => ['letter' => 'Z', 'bg' => '#ecfeff', 'fg' => '#0e7490'],
    ];
    if (isset($map[$slug])) {
        return $map[$slug];
    }
    $first = mb_strtoupper(mb_substr(trim($fallbackName), 0, 1, 'UTF-8'), 'UTF-8');
    return ['letter' => $first !== '' ? $first : '•', 'bg' => '#f1f5f9', 'fg' => '#334155'];
}

/**
 * Единый рендер карточки оффера (с монограммой, опциональными метриками и маркировкой).
 */
function renderOfferCard(array $offer, string $domain, array $utm, bool $strictLive, string $placement, string $defaultCta = 'Перейти на сайт'): void
{
    $partnerUrl = buildPartnerUrl($offer, $domain, $utm, $placement);
    $avatar = bankAvatar((string)$offer['slug'], (string)($offer['bank'] ?? $offer['name'] ?? ''));
    ?>
    <article class="offer-card">
        <div>
            <div class="offer-head">
                <div class="bank-id-row">
                    <span class="bank-avatar" style="background: <?= e($avatar['bg']) ?>; color: <?= e($avatar['fg']) ?>;" aria-hidden="true"><?= e($avatar['letter']) ?></span>
                    <div>
                        <?php if (!empty($offer['bank'])): ?>
                            <div class="offer-bank"><?= e((string)$offer['bank']) ?></div>
                        <?php endif; ?>
                        <h3 class="offer-title"><?= e((string)$offer['name']) ?></h3>
                    </div>
                </div>
                <?php if (!empty($offer['badge'])): ?>
                    <span class="offer-badge"><?= e((string)$offer['badge']) ?></span>
                <?php endif; ?>
            </div>
            <?php if (!empty($offer['key_metrics']) && is_array($offer['key_metrics'])): ?>
                <div class="metric-row">
                    <?php foreach ($offer['key_metrics'] as $mLabel => $mVal): ?>
                        <div class="metric-chip">
                            <span><?= e((string)$mLabel) ?></span>
                            <strong><?= e((string)$mVal) ?></strong>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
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
                data-offer-category="<?= e($placement) ?>"
            >
                <?= e((string)($offer['cta_label'] ?? $defaultCta)) ?>
            </a>
            <div class="ad-mark"><?= e(formatAdMark($offer, $strictLive)) ?></div>
        </div>
    </article>
    <?php
}

$utm = [
    'utm_source' => cleanParam('utm_source'),
    'utm_medium' => cleanParam('utm_medium'),
    'utm_campaign' => cleanParam('utm_campaign'),
    'utm_content' => cleanParam('utm_content'),
    'utm_term' => cleanParam('utm_term'),
];

$strictLive = (bool)($site['strict_live_mode'] ?? true);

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

$upcomingOffers = array_values(array_filter(
    $allOffers,
    static function (array $offer) use ($strictLive): bool {
        return !$strictLive && !empty($offer['upcoming']) && empty($offer['is_active']);
    }
));

$byCategory = [
    'cards' => [],
    'credit-cards' => [],
    'deposits' => [],
    'brokers' => [],
    'business' => [],
    'insurance' => [],
    'foreign' => [],
    'courses' => [],
];
foreach ($visibleOffers as $offer) {
    $cat = (string)($offer['category'] ?? 'other');
    if (isset($byCategory[$cat])) {
        $byCategory[$cat][] = $offer;
    }
}

$compareCards = array_values(array_filter(
    $byCategory['cards'],
    static fn(array $offer): bool => !empty($offer['compare']) && is_array($offer['compare'])
));

$upcomingCards = array_values(array_filter(
    $upcomingOffers,
    static fn(array $u): bool => ($u['category'] ?? '') === 'cards'
));

$metrikaId = (int)($site['metrika_id'] ?? 98005629);
$metrikaGoal = (string)($site['metrika_goal'] ?? 'invest_offer_click');
$domain = (string)($site['domain'] ?? 'invest.tutkursy.ru');
$brandName = (string)($site['brand_name'] ?? 'Tutkursy Инвестиции');
$updatedAt = (string)($site['updated_at'] ?? '13.12.2026');
$pampaduOsagoUrl = trim((string)($site['pampadu_osago_widget_url'] ?? ''));
$pampaduMortgageUrl = trim((string)($site['pampadu_mortgage_widget_url'] ?? ''));
?>
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Дебетовые и кредитные карты, вклады, брокеры, РКО и ОСАГО | <?= e($brandName) ?></title>
    <meta name="description" content="Сравнение дебетовых и кредитных карт банков РФ, вкладов с АСВ, брокеров и ИИС-3, РКО для ИП и ООО, онлайн-страхования ОСАГО/ипотеки, зарубежных карт и курсов по финансам.">
    <meta name="robots" content="index, follow">
    <style>
        :root {
            --bg: #f3f6fb;
            --surface: #ffffff;
            --surface-soft: #f8fafd;
            --text: #0f172a;
            --muted: #475569;
            --muted-light: #64748b;
            --border: #dde5f0;
            --border-strong: #c8d4e6;
            --accent: #1d4ed8;
            --accent-hover: #1e40af;
            --accent-soft: #eff4ff;
            --mint-bg: #ecfdf5;
            --mint-text: #047857;
            --radius: 16px;
            --radius-sm: 10px;
            --shadow: 0 2px 12px rgba(15, 23, 42, 0.05);
            --shadow-hover: 0 8px 24px rgba(15, 23, 42, 0.09);
        }

        * { box-sizing: border-box; }
        html { scroll-behavior: smooth; }

        body {
            margin: 0;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, Arial, sans-serif;
            background: var(--bg);
            color: var(--text);
            line-height: 1.5;
            -webkit-font-smoothing: antialiased;
        }

        .container {
            max-width: 1200px;
            margin: 0 auto;
            padding: 0 18px;
        }

        /* Header */
        header {
            position: sticky;
            top: 0;
            z-index: 40;
            background: rgba(255, 255, 255, 0.96);
            backdrop-filter: blur(8px);
            border-bottom: 1px solid var(--border);
            padding: 10px 0;
        }

        .header-row {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .brand-wrap {
            display: flex;
            align-items: center;
            gap: 9px;
            flex-shrink: 0;
        }

        .brand-mark {
            width: 28px;
            height: 28px;
            border-radius: 8px;
            background: linear-gradient(135deg, #1d4ed8, #2563eb);
            color: #fff;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 14px;
        }

        .brand {
            font-weight: 700;
            font-size: 16px;
            color: var(--text);
            text-decoration: none;
            letter-spacing: -0.015em;
            white-space: nowrap;
        }

        .top-nav {
            display: flex;
            align-items: center;
            gap: 4px;
            overflow-x: auto;
            scrollbar-width: none;
            -ms-overflow-style: none;
        }
        .top-nav::-webkit-scrollbar { display: none; }

        .top-nav a {
            text-decoration: none;
            color: var(--muted);
            font-size: 13px;
            font-weight: 500;
            padding: 6px 10px;
            border-radius: 999px;
            white-space: nowrap;
            transition: background 0.15s ease, color 0.15s ease;
        }

        .top-nav a:hover {
            background: var(--accent-soft);
            color: var(--accent);
        }

        .geo-badge {
            font-size: 12px;
            color: var(--muted);
            background: var(--surface-soft);
            border: 1px solid var(--border);
            border-radius: 999px;
            padding: 4px 10px;
            white-space: nowrap;
            flex-shrink: 0;
        }

        /* Compact Hero (P0 Design Lead fix: table visible above the fold) */
        .hero {
            padding: 18px 0 8px;
        }

        .hero-box {
            background: linear-gradient(135deg, #ffffff 0%, #f5f8ff 100%);
            border: 1px solid var(--border);
            border-radius: 18px;
            padding: 20px 22px 16px;
            box-shadow: var(--shadow);
        }

        .hero-top {
            display: flex;
            flex-wrap: wrap;
            align-items: baseline;
            justify-content: space-between;
            gap: 8px 16px;
        }

        .hero h1 {
            margin: 0;
            font-size: clamp(21px, 2.7vw, 30px);
            line-height: 1.2;
            letter-spacing: -0.025em;
        }

        .hero-lead {
            margin: 6px 0 0;
            max-width: 820px;
            color: var(--muted);
            font-size: 14.5px;
        }

        /* Category Hub (8 quick-jump tiles) */
        .cat-hub {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 10px;
            margin-top: 14px;
        }

        .cat-tile {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            padding: 11px 13px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 12px;
            text-decoration: none;
            color: var(--text);
            transition: border-color 0.15s ease, transform 0.12s ease, box-shadow 0.15s ease;
        }

        .cat-tile:hover {
            border-color: var(--accent);
            transform: translateY(-1px);
            box-shadow: var(--shadow-hover);
        }

        .cat-tile strong {
            display: block;
            font-size: 13.5px;
            line-height: 1.25;
        }

        .cat-tile span {
            font-size: 11.5px;
            color: var(--muted);
        }

        .cat-count {
            flex-shrink: 0;
            min-width: 26px;
            height: 26px;
            padding: 0 7px;
            border-radius: 999px;
            background: var(--accent-soft);
            color: var(--accent);
            font-size: 12px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        .disclaimer-inline {
            margin: 12px 0 0;
            padding-top: 10px;
            border-top: 1px solid var(--border);
            font-size: 12px;
            color: var(--muted-light);
        }

        /* Section headers */
        .section {
            margin: 28px 0;
            scroll-margin-top: 72px;
        }

        .section-head {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 14px;
        }

        .section-head h2 {
            margin: 0 0 3px;
            font-size: clamp(19px, 2.3vw, 24px);
            letter-spacing: -0.02em;
        }

        .section-head p {
            margin: 0;
            color: var(--muted);
            font-size: 14px;
            max-width: 760px;
        }

        /* Comparison controls */
        .compare-toolbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 10px;
        }

        .filter-group {
            display: flex;
            flex-wrap: wrap;
            gap: 7px;
        }

        .filter-btn {
            appearance: none;
            border: 1px solid var(--border);
            background: var(--surface);
            color: var(--text);
            padding: 7px 13px;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 500;
            cursor: pointer;
            transition: background 0.15s ease, border-color 0.15s ease, color 0.15s ease;
        }

        .filter-btn:hover { border-color: var(--accent); color: var(--accent); }
        .filter-btn.is-active { background: var(--accent); border-color: var(--accent); color: #ffffff; }

        .sort-wrap {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13px;
            color: var(--muted);
        }

        .sort-select {
            border: 1px solid var(--border-strong);
            background: var(--surface);
            color: var(--text);
            border-radius: 10px;
            padding: 6px 10px;
            font-size: 13px;
            font-family: inherit;
            cursor: pointer;
        }

        .compare-meta-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 8px;
            font-size: 12.5px;
            color: var(--muted);
        }

        .compare-count { font-weight: 700; color: var(--text); }

        /* Comparison table */
        .compare-wrap {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            box-shadow: var(--shadow);
            overflow: hidden;
        }

        .compare-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 13.5px;
        }

        .compare-table thead th {
            background: var(--surface-soft);
            color: var(--muted);
            font-weight: 600;
            font-size: 11.5px;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            text-align: left;
            padding: 12px 13px;
            border-bottom: 1px solid var(--border);
        }

        .compare-table tbody tr {
            border-bottom: 1px solid var(--border);
            transition: background 0.14s ease;
        }
        .compare-table tbody tr:last-child { border-bottom: none; }
        .compare-table tbody tr:hover { background: #f8fbff; }
        .compare-table tbody tr[hidden] { display: none; }

        .compare-table td {
            padding: 14px 13px;
            vertical-align: top;
            color: var(--text);
        }

        .bank-cell { min-width: 190px; }
        .action-cell { min-width: 170px; }

        .bank-id-row {
            display: flex;
            align-items: flex-start;
            gap: 10px;
        }

        .bank-avatar {
            flex-shrink: 0;
            width: 36px;
            height: 36px;
            border-radius: 10px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 14px;
            letter-spacing: -0.02em;
            border: 1px solid rgba(15, 23, 42, 0.06);
        }

        .bank-name {
            font-size: 11.5px;
            color: var(--muted-light);
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.02em;
        }

        .card-name {
            font-size: 15px;
            font-weight: 700;
            color: var(--text);
            margin: 1px 0 5px;
        }

        .mini-badge {
            display: inline-block;
            font-size: 11px;
            font-weight: 600;
            color: var(--accent);
            background: var(--accent-soft);
            padding: 2px 7px;
            border-radius: 999px;
        }

        .pick-pill {
            display: inline-block;
            font-size: 11px;
            font-weight: 700;
            color: #92400e;
            background: #fef3c7;
            padding: 2px 7px;
            border-radius: 999px;
            margin-left: 3px;
        }

        .cell-key {
            display: block;
            font-weight: 700;
            color: var(--text);
            margin-bottom: 2px;
        }

        .free-pill {
            display: inline-block;
            font-size: 12px;
            font-weight: 700;
            color: var(--mint-text);
            background: var(--mint-bg);
            padding: 2px 7px;
            border-radius: 6px;
            margin-bottom: 3px;
        }

        .row-details {
            margin-top: 8px;
            font-size: 12px;
            color: var(--muted);
        }

        .row-details summary {
            cursor: pointer;
            color: var(--accent);
            font-weight: 500;
            list-style: none;
        }

        .row-details summary::-webkit-details-marker { display: none; }
        .row-details ul { margin: 6px 0 0; padding-left: 16px; }
        .row-details li { margin-bottom: 3px; }

        .cta-btn {
            display: inline-block;
            width: 100%;
            text-align: center;
            text-decoration: none;
            background: var(--accent);
            color: #ffffff;
            font-weight: 600;
            font-size: 13.5px;
            padding: 10px 14px;
            border-radius: var(--radius-sm);
            box-shadow: 0 2px 6px rgba(29, 78, 216, 0.22);
            transition: background 0.15s ease, transform 0.12s ease, box-shadow 0.15s ease;
        }

        .cta-btn:hover {
            background: var(--accent-hover);
            transform: translateY(-1px);
            box-shadow: 0 5px 14px rgba(29, 78, 216, 0.28);
        }

        .cta-btn--sm { font-size: 13px; padding: 9px 12px; }

        .ad-mark {
            font-size: 10.5px;
            color: var(--muted-light);
            line-height: 1.35;
            margin-top: 6px;
            word-break: break-word;
        }

        .table-note {
            padding: 10px 15px;
            background: var(--surface-soft);
            border-top: 1px solid var(--border);
            font-size: 12px;
            color: var(--muted);
        }

        .upcoming-strip {
            margin-top: 12px;
            padding: 11px 14px;
            background: var(--surface);
            border: 1px dashed var(--border-strong);
            border-radius: 12px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px 10px;
            font-size: 13px;
            color: var(--muted);
        }

        .upcoming-tag {
            font-size: 12px;
            color: var(--text);
            background: var(--surface-soft);
            border: 1px solid var(--border);
            padding: 3px 9px;
            border-radius: 999px;
        }

        /* Offer Cards Grid */
        .offers-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(330px, 1fr));
            gap: 16px;
        }

        .offer-card {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 18px;
            box-shadow: var(--shadow);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            gap: 12px;
            transition: box-shadow 0.16s ease, border-color 0.16s ease;
        }

        .offer-card:hover {
            box-shadow: var(--shadow-hover);
            border-color: var(--border-strong);
        }

        .offer-head {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 10px;
        }

        .offer-bank {
            font-size: 11.5px;
            font-weight: 600;
            color: var(--muted-light);
            text-transform: uppercase;
            letter-spacing: 0.02em;
            margin-bottom: 2px;
        }

        .offer-title {
            margin: 0;
            font-size: 17px;
            line-height: 1.26;
        }

        .offer-badge {
            flex-shrink: 0;
            font-size: 11.5px;
            font-weight: 600;
            color: var(--accent);
            background: var(--accent-soft);
            padding: 3px 9px;
            border-radius: 999px;
        }

        .metric-row {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 6px;
            margin-top: 10px;
        }

        .metric-chip {
            background: var(--surface-soft);
            border: 1px solid var(--border);
            border-radius: 9px;
            padding: 6px 8px;
        }

        .metric-chip span {
            display: block;
            font-size: 10.5px;
            color: var(--muted-light);
        }

        .metric-chip strong {
            display: block;
            font-size: 12px;
            color: var(--text);
            margin-top: 1px;
        }

        .offer-summary {
            margin: 9px 0 0;
            color: var(--muted);
            font-size: 13.5px;
        }

        .offer-list {
            margin: 10px 0 0;
            padding-left: 17px;
            color: var(--text);
            font-size: 13px;
        }

        .offer-list li { margin-bottom: 4px; }

        .offer-footer {
            display: flex;
            flex-direction: column;
            padding-top: 10px;
            border-top: 1px solid var(--bg);
        }

        /* Insurance Calculator Widget Box (Pampadu slot + interactive preview) */
        .widget-box {
            background: linear-gradient(135deg, #ffffff 0%, #f4f8ff 100%);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 20px 22px;
            margin-bottom: 18px;
            box-shadow: var(--shadow);
        }

        .widget-tabs {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 14px;
        }

        .widget-tab {
            appearance: none;
            border: 1px solid var(--border-strong);
            background: var(--surface);
            color: var(--text);
            padding: 7px 14px;
            border-radius: 999px;
            font-size: 13px;
            font-weight: 600;
            cursor: pointer;
        }

        .widget-tab.is-active {
            background: var(--accent);
            border-color: var(--accent);
            color: #ffffff;
        }

        .widget-form {
            display: grid;
            grid-template-columns: 1.2fr 1fr auto;
            gap: 10px;
            align-items: end;
        }

        .widget-field label {
            display: block;
            font-size: 12px;
            font-weight: 600;
            color: var(--muted);
            margin-bottom: 4px;
        }

        .widget-input {
            width: 100%;
            border: 1px solid var(--border-strong);
            background: var(--surface);
            color: var(--text);
            border-radius: var(--radius-sm);
            padding: 10px 12px;
            font-size: 14px;
            font-family: inherit;
        }

        .widget-hint {
            margin: 10px 0 0;
            font-size: 12px;
            color: var(--muted-light);
        }

        .service-chips {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin: 0 0 14px;
        }

        .service-chip {
            font-size: 12px;
            color: var(--muted);
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 4px 9px;
        }

        /* Guide & Info */
        .guide-box, .info-section {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 22px;
            box-shadow: var(--shadow);
            margin: 28px 0;
        }

        .guide-grid, .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 14px;
            margin-top: 14px;
        }

        .guide-item {
            background: var(--surface-soft);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 14px;
        }

        .guide-item h3, .info-block h3 { margin: 0 0 5px; font-size: 15px; }
        .guide-item p, .info-block p { margin: 0; color: var(--muted); font-size: 13.5px; }

        .checklist-bar {
            margin-top: 16px;
            padding: 14px 16px;
            background: #f8fafc;
            border-left: 3px solid var(--accent);
            border-radius: 0 10px 10px 0;
            font-size: 13.5px;
            color: var(--muted);
        }
        .checklist-bar strong { color: var(--text); }

        footer {
            border-top: 1px solid var(--border);
            background: var(--surface);
            padding: 22px 0 32px;
            color: var(--muted);
            font-size: 12.5px;
        }
        footer p { margin: 0 0 8px; }
        footer p:last-child { margin-bottom: 0; }

        /* P2 Interactive Benefit Sliders (sravni.ru pattern) */
        .calc-strip {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 14px 18px;
            margin-bottom: 14px;
            display: grid;
            grid-template-columns: 1.4fr 1fr;
            gap: 14px 20px;
            align-items: center;
            box-shadow: var(--shadow);
        }

        .calc-controls {
            display: flex;
            flex-direction: column;
            gap: 6px;
        }

        .calc-label-row {
            display: flex;
            justify-content: space-between;
            align-items: baseline;
            font-size: 13px;
            color: var(--muted);
        }

        .calc-label-row strong {
            font-size: 15px;
            color: var(--text);
        }

        .calc-range {
            width: 100%;
            accent-color: var(--accent);
            cursor: pointer;
        }

        .calc-result {
            background: var(--accent-soft);
            border: 1px solid #dbeafe;
            border-radius: 11px;
            padding: 10px 14px;
            display: flex;
            flex-direction: column;
            gap: 2px;
        }

        .calc-result span {
            font-size: 11.5px;
            color: var(--muted);
        }

        .calc-result strong {
            font-size: 18px;
            color: var(--accent);
            letter-spacing: -0.02em;
        }

        .calc-result small {
            font-size: 11px;
            color: var(--muted-light);
        }

        @media (max-width: 960px) {
            .calc-strip { grid-template-columns: 1fr; }
            .cat-hub { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .widget-form { grid-template-columns: 1fr; }
            .compare-table thead { display: none; }
            .compare-table, .compare-table tbody, .compare-table tr, .compare-table td {
                display: block;
                width: 100%;
            }
            .compare-table tbody tr {
                padding: 14px 15px;
                border-bottom: 2px solid var(--bg);
            }
            .compare-table td { padding: 5px 0; border: none; }
            .compare-table td[data-label]::before {
                content: attr(data-label);
                display: block;
                font-size: 10.5px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.03em;
                color: var(--muted-light);
                margin-bottom: 2px;
            }
            .action-cell {
                margin-top: 9px;
                padding-top: 9px !important;
                border-top: 1px solid var(--border) !important;
            }
        }

        @media (max-width: 640px) {
            .header-row { flex-wrap: wrap; }
            .geo-badge { display: none; }
            .top-nav { width: 100%; padding-top: 4px; }
            .hero-box { padding: 16px; }
            .offers-grid { grid-template-columns: 1fr; }
            .metric-row { grid-template-columns: 1fr; }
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
            <div class="brand-wrap">
                <span class="brand-mark" aria-hidden="true">T</span>
                <a class="brand" href="/"><?= e($brandName) ?></a>
            </div>
            <nav class="top-nav" aria-label="Разделы каталога">
                <a href="#compare-cards">Дебетовые</a>
                <a href="#credit-cards">Кредитные</a>
                <a href="#deposits">Вклады</a>
                <a href="#brokers">Брокеры и ИИС-3</a>
                <a href="#business">РКО для ИП</a>
                <a href="#insurance">Страхование</a>
                <a href="#foreign">Зарубежные</a>
                <a href="#courses">Обучение</a>
            </nav>
            <span class="geo-badge">РФ · <?= e($updatedAt) ?></span>
        </div>
    </header>

    <main class="container">
        <section class="hero">
            <div class="hero-box">
                <div class="hero-top">
                    <h1>Финансовые и инвестиционные сервисы для жителей России</h1>
                </div>
                <p class="hero-lead">Сравнивайте дебетовые и кредитные карты, вклады с АСВ, брокеров и ИИС-3, РКО для бизнеса, онлайн-страхование и зарубежные карты в одном каталоге — оформление напрямую на сайте провайдера.</p>

                <div class="cat-hub" aria-label="Быстрый переход по разделам">
                    <a class="cat-tile" href="#compare-cards">
                        <div><strong>Дебетовые карты</strong><span>Кэшбэк и 0 ₽</span></div>
                        <span class="cat-count"><?= count($compareCards) ?></span>
                    </a>
                    <a class="cat-tile" href="#credit-cards">
                        <div><strong>Кредитные карты</strong><span>До 120 дней без %</span></div>
                        <span class="cat-count"><?= count($byCategory['credit-cards']) ?></span>
                    </a>
                    <a class="cat-tile" href="#deposits">
                        <div><strong>Вклады АСВ</strong><span>Финуслуги и банки</span></div>
                        <span class="cat-count"><?= count($byCategory['deposits']) ?></span>
                    </a>
                    <a class="cat-tile" href="#brokers">
                        <div><strong>Брокеры и ИИС-3</strong><span>Счета и трекер</span></div>
                        <span class="cat-count"><?= count($byCategory['brokers']) ?></span>
                    </a>
                    <a class="cat-tile" href="#business">
                        <div><strong>РКО для ИП/ООО</strong><span>Счета и бухгалтерия</span></div>
                        <span class="cat-count"><?= count($byCategory['business']) ?></span>
                    </a>
                    <a class="cat-tile" href="#insurance">
                        <div><strong>Страхование</strong><span>ОСАГО, ипотека, ВЗР</span></div>
                        <span class="cat-count"><?= count($byCategory['insurance']) ?></span>
                    </a>
                    <a class="cat-tile" href="#foreign">
                        <div><strong>Зарубежные оплаты</strong><span>Подписки и поездки</span></div>
                        <span class="cat-count"><?= count($byCategory['foreign']) ?></span>
                    </a>
                    <a class="cat-tile" href="#courses">
                        <div><strong>Обучение</strong><span>Финансы и аналитика</span></div>
                        <span class="cat-count"><?= count($byCategory['courses']) ?></span>
                    </a>
                </div>

                <p class="disclaimer-inline" role="note">
                    Справочный каталог (не является индивидуальной инвестиционной рекомендацией / не ИИР). Условия банков, ПСК и ставки уточняйте на официальном сайте провайдера до оформления.
                </p>
            </div>
        </section>

        <?php if (count($compareCards) > 0): ?>
        <!-- СЕКЦИЯ 1: ИНТЕРАКТИВНОЕ СРАВНЕНИЕ ДЕБЕТОВЫХ КАРТ -->
        <section class="section" id="compare-cards" aria-labelledby="compare-title">
            <div class="section-head">
                <div>
                    <h2 id="compare-title">Сравнение дебетовых карт банков РФ</h2>
                    <p>Отфильтруйте карты под задачу — кэшбэк рублями, накопительный счёт или маркетплейсы. Подробные условия раскрываются внутри строки.</p>
                </div>
            </div>

            <div class="calc-strip" aria-label="Ориентир выгоды по кэшбэку">
                <div class="calc-controls">
                    <div class="calc-label-row">
                        <label for="spend-slider">Ваши ежемесячные траты по карте:</label>
                        <strong id="spend-val">50 000 ₽ / мес</strong>
                    </div>
                    <input id="spend-slider" class="calc-range" type="range" min="10000" max="200000" step="5000" value="50000">
                </div>
                <div class="calc-result">
                    <span>Ориентир кэшбэка за год (при 1–5% в категориях)</span>
                    <strong id="cashback-year">~12 000 – 24 000 ₽ / год</strong>
                    <small>Расчёт справочный (не оферта); лимиты кэшбэка зависят от тарифа банка</small>
                </div>
            </div>

            <div class="compare-toolbar">
                <div class="filter-group" role="group" aria-label="Фильтр дебетовых карт">
                    <button type="button" class="filter-btn is-active" data-compare-filter="all" aria-pressed="true">Все карты (<?= count($compareCards) ?>)</button>
                    <button type="button" class="filter-btn" data-compare-filter="cashback" aria-pressed="false">Для кэшбэка</button>
                    <button type="button" class="filter-btn" data-compare-filter="savings" aria-pressed="false">Накопительный счёт / остаток</button>
                    <button type="button" class="filter-btn" data-compare-filter="ecosystem" aria-pressed="false">Экосистемы и Ozon</button>
                    <button type="button" class="filter-btn" data-compare-filter="free" aria-pressed="false">0 ₽ обслуживание</button>
                </div>

                <label class="sort-wrap">
                    Сортировка:
                    <select class="sort-select" id="compare-sort" aria-label="Сортировка таблицы карт">
                        <option value="default">По умолчанию</option>
                        <option value="cashback">Сначала с сильным кэшбэком</option>
                        <option value="savings">Сначала под накопительный доход</option>
                    </select>
                </label>
            </div>

            <div class="compare-meta-bar">
                <div>Показано: <span class="compare-count" id="compare-count"><?= count($compareCards) ?> из <?= count($compareCards) ?></span> карт</div>
                <div>Все переходы ведут напрямую на официальные страницы банков</div>
            </div>

            <div class="compare-wrap">
                <table class="compare-table" id="compare-table">
                    <thead>
                        <tr>
                            <th>Банк / Карта</th>
                            <th>Обслуживание</th>
                            <th>Кэшбэк</th>
                            <th>Доход на остаток</th>
                            <th>СБП и снятие</th>
                            <th>Переход</th>
                        </tr>
                    </thead>
                    <tbody id="compare-tbody">
                        <?php foreach ($compareCards as $idx => $card): ?>
                            <?php
                            $cmp = $card['compare'];
                            $tags = implode(',', (array)($cmp['tags'] ?? []));
                            $cbRank = (int)($cmp['cashback_rank'] ?? 50);
                            $savRank = (int)($cmp['savings_rank'] ?? 50);
                            $partnerUrl = buildPartnerUrl($card, $domain, $utm, 'compare_table');
                            $avatar = bankAvatar((string)$card['slug'], (string)($card['bank'] ?? ''));
                            $pickLabel = trim((string)($card['pick_label'] ?? ''));
                            ?>
                            <tr
                                data-tags="<?= e($tags) ?>"
                                data-default-order="<?= $idx ?>"
                                data-cashback-rank="<?= $cbRank ?>"
                                data-savings-rank="<?= $savRank ?>"
                            >
                                <td class="bank-cell">
                                    <div class="bank-id-row">
                                        <span class="bank-avatar" style="background: <?= e($avatar['bg']) ?>; color: <?= e($avatar['fg']) ?>;" aria-hidden="true"><?= e($avatar['letter']) ?></span>
                                        <div>
                                            <div class="bank-name"><?= e((string)($card['bank'] ?? '')) ?></div>
                                            <div class="card-name"><?= e((string)$card['name']) ?></div>
                                            <div>
                                                <?php if (!empty($card['badge'])): ?>
                                                    <span class="mini-badge"><?= e((string)$card['badge']) ?></span>
                                                <?php endif; ?>
                                                <?php if ($pickLabel !== ''): ?>
                                                    <span class="pick-pill"><?= e($pickLabel) ?></span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                    <?php if (!empty($card['highlights']) && is_array($card['highlights'])): ?>
                                        <details class="row-details">
                                            <summary>Условия подробнее ▾</summary>
                                            <ul>
                                                <?php foreach ($card['highlights'] as $hl): ?>
                                                    <li><?= e((string)$hl) ?></li>
                                                <?php endforeach; ?>
                                            </ul>
                                        </details>
                                    <?php endif; ?>
                                </td>
                                <td data-label="Обслуживание">
                                    <span class="free-pill">0 ₽</span>
                                    <div><?= e((string)($cmp['maintenance'] ?? '')) ?></div>
                                </td>
                                <td data-label="Кэшбэк">
                                    <?php if (!empty($cmp['cashback_key'])): ?>
                                        <span class="cell-key"><?= e((string)$cmp['cashback_key']) ?></span>
                                    <?php endif; ?>
                                    <?= e((string)($cmp['cashback'] ?? '')) ?>
                                </td>
                                <td data-label="Доход на остаток">
                                    <?php if (!empty($cmp['savings_key'])): ?>
                                        <span class="cell-key"><?= e((string)$cmp['savings_key']) ?></span>
                                    <?php endif; ?>
                                    <?= e((string)($cmp['savings'] ?? '')) ?>
                                </td>
                                <td data-label="СБП и снятие">
                                    <?= e((string)($cmp['sbp_atm'] ?? '')) ?>
                                </td>
                                <td class="action-cell">
                                    <a
                                        class="cta-btn cta-btn--sm"
                                        href="<?= e($partnerUrl) ?>"
                                        target="_blank"
                                        rel="nofollow sponsored noopener noreferrer"
                                        data-offer-click="1"
                                        data-offer-slug="<?= e((string)$card['slug']) ?>"
                                        data-offer-category="cards_compare"
                                    >
                                        <?= e((string)($card['cta_label'] ?? 'Перейти в банк')) ?>
                                    </a>
                                    <div class="ad-mark"><?= e(formatAdMark($card, $strictLive)) ?></div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
                <div class="table-note">
                    Сведения приведены для ориентира на <?= e($updatedAt) ?>. Точные лимиты кэшбэка, приветственные ставки и комиссии за SMS-уведомления проверяйте в тарифе на сайте банка.
                </div>
            </div>

            <?php if (count($upcomingCards) > 0): ?>
                <div class="upcoming-strip">
                    <strong>Скоро добавим в сравнение:</strong>
                    <?php foreach ($upcomingCards as $u): ?>
                        <span class="upcoming-tag"><?= e((string)$u['name']) ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if (count($byCategory['credit-cards']) > 0): ?>
        <!-- СЕКЦИЯ 2: КРЕДИТНЫЕ КАРТЫ С ЛЬГОТНЫМ ПЕРИОДОМ -->
        <section class="section" id="credit-cards" aria-labelledby="credit-title">
            <div class="section-head">
                <div>
                    <h2 id="credit-title">Кредитные карты с льготным периодом</h2>
                    <p>Карты с беспроцентным периодом от 55 до 120 дней на покупки. Оценивайте финансовые возможности и риски; полную стоимость кредита (ПСК) уточняйте в тарифе банка.</p>
                </div>
            </div>
            <div class="offers-grid">
                <?php foreach ($byCategory['credit-cards'] as $offer): ?>
                    <?php renderOfferCard($offer, $domain, $utm, $strictLive, 'credit_cards', 'Узнать лимит'); ?>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if (count($byCategory['deposits']) > 0): ?>
        <!-- СЕКЦИЯ 3: ВКЛАДЫ И НАКОПИТЕЛЬНЫЕ СЧЕТА -->
        <section class="section" id="deposits" aria-labelledby="deposits-title">
            <div class="section-head">
                <div>
                    <h2 id="deposits-title">Вклады с защитой АСВ</h2>
                    <p>Маркетплейс вкладов Московской биржи (Финуслуги) и срочные рублёвые вклады крупных банков со страхованием средств в АСВ.</p>
                </div>
            </div>
            <div class="calc-strip" aria-label="Ориентир дохода по вкладу">
                <div class="calc-controls">
                    <div class="calc-label-row">
                        <label for="deposit-slider">Сумма вклада (ориентир на 6 мес):</label>
                        <strong id="deposit-val">300 000 ₽</strong>
                    </div>
                    <input id="deposit-slider" class="calc-range" type="range" min="50000" max="1400000" step="50000" value="300000">
                </div>
                <div class="calc-result">
                    <span>Ориентир дохода за 6 мес (примерно при 16–20% годовых)</span>
                    <strong id="deposit-income">~24 000 – 30 000 ₽</strong>
                    <small>Справочный ориентир (не оферта); точные ставки смотрите на сайте банка / Финуслуг</small>
                </div>
            </div>

            <div class="offers-grid">
                <?php foreach ($byCategory['deposits'] as $offer): ?>
                    <?php renderOfferCard($offer, $domain, $utm, $strictLive, 'deposits', 'Смотреть ставки'); ?>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if (count($byCategory['brokers']) > 0): ?>
        <!-- СЕКЦИЯ 4: БРОКЕРЫ, ИИС-3 И УЧЁТ ПОРТФЕЛЯ -->
        <section class="section" id="brokers" aria-labelledby="brokers-title">
            <div class="section-head">
                <div>
                    <h2 id="brokers-title">Брокеры, ИИС-3 и учёт портфеля</h2>
                    <p>Российские брокеры с онлайн-открытием брокерского счёта и ИИС-3, плюс независимый трекер купонов и дивидендов.</p>
                </div>
            </div>
            <div class="offers-grid">
                <?php foreach ($byCategory['brokers'] as $offer): ?>
                    <?php renderOfferCard($offer, $domain, $utm, $strictLive, 'brokers', 'Открыть счёт'); ?>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if (count($byCategory['business']) > 0): ?>
        <!-- СЕКЦИЯ 5: РКО И СЕРВИСЫ ДЛЯ ИП / ООО -->
        <section class="section" id="business" aria-labelledby="business-title">
            <div class="section-head">
                <div>
                    <h2 id="business-title">РКО и онлайн-бухгалтерия для ИП и ООО</h2>
                    <p>Расчётные счета с тарифами от 0 ₽/мес, бесплатная регистрация бизнеса и онлайн-сервисы сдачи отчётности для предпринимателей.</p>
                </div>
            </div>
            <div class="offers-grid">
                <?php foreach ($byCategory['business'] as $offer): ?>
                    <?php renderOfferCard($offer, $domain, $utm, $strictLive, 'business_rko', 'Открыть счёт'); ?>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if (count($byCategory['insurance']) > 0): ?>
        <!-- СЕКЦИЯ 6: СТРАХОВАНИЕ (ВИДЖЕТ-КАЛЬКУЛЯТОР ОСАГО/ИПОТЕКА + СТРАХОВЩИКИ) -->
        <section class="section" id="insurance" aria-labelledby="insurance-title">
            <div class="section-head">
                <div>
                    <h2 id="insurance-title">Страхование: калькулятор ОСАГО, ипотека и ВЗР</h2>
                    <p>Онлайн-расчёт и сравнение цен сразу у нескольких российских страховщиков с мгновенной отправкой электронного полиса на почту.</p>
                </div>
            </div>

            <div class="widget-box" id="pampadu-widget-slot">
                <div class="widget-tabs" role="tablist" aria-label="Тип расчёта полиса">
                    <button type="button" class="widget-tab is-active" data-ins-tab="osago" aria-selected="true">Калькулятор ОСАГО (по госномеру)</button>
                    <button type="button" class="widget-tab" data-ins-tab="mortgage" aria-selected="false">Ипотечное страхование</button>
                </div>

                <?php if ($pampaduOsagoUrl !== ''): ?>
                    <div data-ins-panel="osago">
                        <iframe src="<?= e($pampaduOsagoUrl) ?>" title="Калькулятор ОСАГО" style="width:100%; min-height:520px; border:0; border-radius:12px;"></iframe>
                    </div>
                <?php else: ?>
                    <div data-ins-panel="osago">
                        <div class="widget-form">
                            <div class="widget-field">
                                <label for="osago-plate">Госномер автомобиля (например, А123ВС77)</label>
                                <input id="osago-plate" class="widget-input" type="text" placeholder="А 123 ВС 77" maxlength="12">
                            </div>
                            <div class="widget-field">
                                <label for="osago-city">Город регистрации собственника</label>
                                <input id="osago-city" class="widget-input" type="text" placeholder="Москва, Санкт-Петербург...">
                            </div>
                            <a class="cta-btn" href="#insurance-cards" data-widget-jump="osago">Сравнить цены в СК ↓</a>
                        </div>
                        <p class="widget-hint">После подключения виджета Pampadu в <code>offers.php</code> (<code>pampadu_osago_widget_url</code>) здесь автоматически откроется встроенный мультирасчёт ОСАГО по 15+ страховым компаниям.</p>
                    </div>
                <?php endif; ?>

                <?php if ($pampaduMortgageUrl !== ''): ?>
                    <div data-ins-panel="mortgage" hidden>
                        <iframe src="<?= e($pampaduMortgageUrl) ?>" title="Калькулятор ипотечного страхования" style="width:100%; min-height:520px; border:0; border-radius:12px;"></iframe>
                    </div>
                <?php else: ?>
                    <div data-ins-panel="mortgage" hidden>
                        <div class="widget-form">
                            <div class="widget-field">
                                <label for="mort-bank">Банк ипотеки</label>
                                <select id="mort-bank" class="widget-input">
                                    <option>Сбербанк</option>
                                    <option>ВТБ</option>
                                    <option>Альфа-Банк</option>
                                    <option>Газпромбанк</option>
                                    <option>Дом.РФ / другой банк</option>
                                </select>
                            </div>
                            <div class="widget-field">
                                <label for="mort-sum">Остаток долга, ₽</label>
                                <input id="mort-sum" class="widget-input" type="text" placeholder="3 500 000">
                            </div>
                            <a class="cta-btn" href="#insurance-cards" data-widget-jump="mortgage">Подобрать полис ↓</a>
                        </div>
                        <p class="widget-hint">После подключения виджета Pampadu (<code>pampadu_mortgage_widget_url</code>) здесь откроется онлайн-калькулятор аккредитованных банком полисов.</p>
                    </div>
                <?php endif; ?>
            </div>

            <div class="offers-grid" id="insurance-cards">
                <?php foreach ($byCategory['insurance'] as $offer): ?>
                    <?php renderOfferCard($offer, $domain, $utm, $strictLive, 'insurance', 'Рассчитать полис'); ?>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if (count($byCategory['foreign']) > 0): ?>
        <!-- СЕКЦИЯ 7: ЗАРУБЕЖНЫЕ ПЛАТЕЖИ И ПОДПИСКИ -->
        <section class="section" id="foreign" aria-labelledby="foreign-title">
            <div class="section-head">
                <div>
                    <h2 id="foreign-title">Зарубежные платежи и оплата подписок</h2>
                    <p>Сравните варианты оплаты иностранных сервисов, облаков, авиабилетов и бронирований, где не проходят карты российских банков.</p>
                </div>
            </div>
            <div class="service-chips" aria-label="Примеры сервисов">
                <span class="service-chip">ChatGPT / OpenAI</span>
                <span class="service-chip">Figma</span>
                <span class="service-chip">Notion</span>
                <span class="service-chip">GitHub</span>
                <span class="service-chip">Booking / Airbnb</span>
                <span class="service-chip">Apple Pay / App Store</span>
            </div>
            <div class="offers-grid">
                <?php foreach ($byCategory['foreign'] as $offer): ?>
                    <?php renderOfferCard($offer, $domain, $utm, $strictLive, 'foreign', 'Выбрать карту'); ?>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if (count($byCategory['courses']) > 0): ?>
        <!-- СЕКЦИЯ 8: ОБУЧЕНИЕ ИНВЕСТИЦИЯМ, ФИНАНСАМ И РОСТУ ДОХОДА -->
        <section class="section" id="courses" aria-labelledby="courses-title">
            <div class="section-head">
                <div>
                    <h2 id="courses-title">Обучение инвестициям, финансам и росту дохода</h2>
                    <p>Программы по оценке компаний, облигациям, корпоративным финансам, аналитике данных и автоматизации для бизнеса.</p>
                </div>
            </div>
            <div class="offers-grid">
                <?php foreach ($byCategory['courses'] as $offer): ?>
                    <?php renderOfferCard($offer, $domain, $utm, $strictLive, 'courses', 'Смотреть программу'); ?>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <!-- ПРАКТИЧЕСКИЙ РАЗБОР -->
        <section class="guide-box" id="how-to-choose" aria-labelledby="guide-title">
            <h2 id="guide-title" style="margin: 0 0 6px; font-size: 21px;">Как выбрать финансовый продукт под свою задачу</h2>
            <p style="margin: 0; color: var(--muted); font-size: 14px; max-width: 780px;">
                Базовые тарифы у большинства крупных банков сейчас бесплатные, поэтому разница сводится к сценарию использования: повседневные траты, подушка безопасности, инвестиции или бизнес.
            </p>
            <div class="guide-grid">
                <div class="guide-item">
                    <h3>1. Дебетовая карта + накопительный счёт</h3>
                    <p>Сравнивайте не только процент кэшбэка, но и формат возврата (рубли или баллы), месячный потолок и ставку после промо-периода.</p>
                </div>
                <div class="guide-item">
                    <h3>2. Кредитная карта с льготным периодом</h3>
                    <p>Беспроцентный период работает только при своевременном внесении минимального платежа. Перед оформлением проверьте комиссии за переводы и ПСК.</p>
                </div>
                <div class="guide-item">
                    <h3>3. Вклады АСВ и брокерский счёт / ИИС-3</h3>
                    <p>Подушку безопасности удобнее держать на вкладах со страхованием АСВ (до 1,4 млн ₽ в одном банке), а долгосрочный капитал — распределять через ИИС-3.</p>
                </div>
                <div class="guide-item">
                    <h3>4. РКО для ИП/ООО и бухгалтерия</h3>
                    <p>На старте выбирайте тариф за 0 ₽/мес с бесплатной регистрацией ИП и встроенной бухгалтерией на УСН, а при росте оборота смотрите лимит вывода физлицам.</p>
                </div>
            </div>
            <div class="checklist-bar">
                <strong>Три мелочи, которые стоит проверить в тарифе до заказа:</strong> платные SMS-уведомления (часто 59–99 ₽/мес, можно отключить и оставить push), лимит бесплатного снятия в сторонних банкоматах и комиссию за неактивность.
            </div>
        </section>

        <section class="info-section" aria-labelledby="how-to-use-title">
            <h2 id="how-to-use-title" style="margin: 0 0 12px; font-size: 19px;">Как устроен каталог</h2>
            <div class="info-grid">
                <div class="info-block">
                    <h3>Прямые переходы к провайдерам</h3>
                    <p>Мы не собираем паспортные данные и не оформляем заявки на своей стороне. Каждая кнопка ведёт на официальную страницу банка, брокера, страховщика или школы.</p>
                </div>
                <div class="info-block">
                    <h3>Сверка условий перед подписанием</h3>
                    <p>Банки и брокеры регулярно меняют ставки, ПСК, категории кэшбэка и комиссии. Перед подписанием договора проверяйте актуальные документы на сайте организации.</p>
                </div>
                <div class="info-block">
                    <h3>Партнёрское раскрытие</h3>
                    <p>На странице размещены партнёрские ссылки с маркировкой рекламы по закону РФ. Переход по ссылке не увеличивает стоимость обслуживания, полиса или обучения.</p>
                </div>
            </div>
        </section>
    </main>

    <footer>
        <div class="container">
            <p><strong>Правовая информация:</strong> сайт <?= e($domain) ?> предоставляет справочную информацию о банковских, инвестиционных, страховых и образовательных продуктах. Материалы не являются индивидуальной инвестиционной рекомендацией (не ИИР), публичной офертой или гарантией доходности.</p>
            <p>Операции с финансовыми инструментами связаны с риском частичной или полной потери вложенных средств. Оценивайте свои финансовые возможности и риски при оформлении кредитных продуктов.</p>
            <p><strong>Владелец площадки (рекламораспространитель):</strong> ИП Кобец Н.И. Реквизиты рекламодателей и токены маркировки (<code>erid</code>) указаны на карточках соответствующих предложений.</p>
            <p>&copy; <?= date('Y') ?> <?= e($brandName) ?>. Все права на товарные знаки принадлежат их правообладателям.</p>
        </div>
    </footer>

    <script>
        (function () {
            var METRIKA_ID = <?= $metrikaId ?>;
            var METRIKA_GOAL = <?= json_encode($metrikaGoal, JSON_UNESCAPED_UNICODE) ?>;

            // Фильтрация и сортировка таблицы дебетовых карт
            var filterButtons = document.querySelectorAll('[data-compare-filter]');
            var sortSelect = document.getElementById('compare-sort');
            var tbody = document.getElementById('compare-tbody');
            var countEl = document.getElementById('compare-count');

            if (tbody) {
                var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));
                var totalRows = rows.length;

                filterButtons.forEach(function (btn) {
                    btn.addEventListener('click', function () {
                        var selected = btn.getAttribute('data-compare-filter') || 'all';
                        filterButtons.forEach(function (b) {
                            var active = (b === btn);
                            b.classList.toggle('is-active', active);
                            b.setAttribute('aria-pressed', active ? 'true' : 'false');
                        });

                        var visibleCount = 0;
                        rows.forEach(function (row) {
                            var tags = (row.getAttribute('data-tags') || '').split(',');
                            var show = (selected === 'all' || tags.indexOf(selected) !== -1);
                            row.hidden = !show;
                            if (show) { visibleCount++; }
                        });
                        if (countEl) {
                            countEl.textContent = visibleCount + ' из ' + totalRows;
                        }
                    });
                });

                if (sortSelect) {
                    sortSelect.addEventListener('change', function () {
                        var mode = sortSelect.value;
                        rows.sort(function (a, b) {
                            if (mode === 'cashback') {
                                return Number(b.getAttribute('data-cashback-rank') || 0) - Number(a.getAttribute('data-cashback-rank') || 0);
                            }
                            if (mode === 'savings') {
                                return Number(b.getAttribute('data-savings-rank') || 0) - Number(a.getAttribute('data-savings-rank') || 0);
                            }
                            return Number(a.getAttribute('data-default-order') || 0) - Number(b.getAttribute('data-default-order') || 0);
                        });
                        rows.forEach(function (row) { tbody.appendChild(row); });
                    });
                }
            }

            // P2 Ползунки ориентира выгоды (кэшбэк и вклад)
            function fmtRub(n) {
                return Math.round(n).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ') + ' ₽';
            }

            var spendSlider = document.getElementById('spend-slider');
            var spendVal = document.getElementById('spend-val');
            var cbYear = document.getElementById('cashback-year');
            if (spendSlider && spendVal && cbYear) {
                var updateSpend = function () {
                    var s = Number(spendSlider.value || 50000);
                    spendVal.textContent = fmtRub(s) + ' / мес';
                    cbYear.textContent = '~' + fmtRub(s * 12 * 0.02) + ' – ' + fmtRub(s * 12 * 0.04) + ' / год';
                };
                spendSlider.addEventListener('input', updateSpend);
                updateSpend();
            }

            var depSlider = document.getElementById('deposit-slider');
            var depVal = document.getElementById('deposit-val');
            var depInc = document.getElementById('deposit-income');
            if (depSlider && depVal && depInc) {
                var updateDep = function () {
                    var d = Number(depSlider.value || 300000);
                    depVal.textContent = fmtRub(d);
                    depInc.textContent = '~' + fmtRub(d * 0.16 * 0.5) + ' – ' + fmtRub(d * 0.20 * 0.5);
                };
                depSlider.addEventListener('input', updateDep);
                updateDep();
            }

            // Переключение вкладок калькулятора ОСАГО / Ипотека
            var insTabs = document.querySelectorAll('[data-ins-tab]');
            var insPanels = document.querySelectorAll('[data-ins-panel]');
            insTabs.forEach(function (tab) {
                tab.addEventListener('click', function () {
                    var target = tab.getAttribute('data-ins-tab');
                    insTabs.forEach(function (t) {
                        var active = (t === tab);
                        t.classList.toggle('is-active', active);
                        t.setAttribute('aria-selected', active ? 'true' : 'false');
                    });
                    insPanels.forEach(function (p) {
                        p.hidden = (p.getAttribute('data-ins-panel') !== target);
                    });
                });
            });

            // Трекинг кликов в Яндекс.Метрику (изолированная цель invest_offer_click)
            document.addEventListener('click', function (ev) {
                var link = ev.target && ev.target.closest ? ev.target.closest('[data-offer-click="1"]') : null;
                if (!link) { return; }
                try {
                    if (typeof window.ym === 'function') {
                        window.ym(METRIKA_ID, 'reachGoal', METRIKA_GOAL, {
                            offer_slug: link.getAttribute('data-offer-slug') || '',
                            offer_category: link.getAttribute('data-offer-category') || ''
                        });
                    }
                } catch (err) {}
            });
        })();
    </script>
</body>
</html>
