<?php

declare(strict_types=1);

/**
 * Изолированная витрина финансовых и инвестиционных сервисов для invest.tutkursy.ru (РФ).
 *
 * Особенности:
 * - Самодостаточный PHP-шаблон без зависимостей от Laravel и основного меню tutkursy.ru.
 * - Читает офферы из offers.php, внутренние поля (сети, ставки, холды) в HTML не выводит.
 * - Интерактивная таблица сравнения дебетовых карт на чистом JS (фильтры по задачам + сортировка).
 * - Безопасно пробрасывает UTM и SubID (sub1..sub5) в партнёрские ссылки.
 * - Отправляет в Яндекс.Метрику строго изолированную цель invest_offer_click (не advcake_click).
 * - Выводит обязательную маркировку рекламы РФ (erid) и дисклеймер «не ИИР».
 */

$config = require __DIR__ . '/offers.php';
$site = $config['site'];
$sections = $config['sections'] ?? [];
$allOffers = $config['offers'] ?? [];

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

/**
 * Подпись маркировки рекламы (без фейковых erid).
 */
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
 * Цветовая монограмма банка/бренда для быстрого визуального сканирования в таблице.
 *
 * @return array{letter: string, bg: string, fg: string}
 */
function bankAvatar(string $slug): array
{
    return match ($slug) {
        'alfabank-debet' => ['letter' => 'А', 'bg' => '#fef2f2', 'fg' => '#dc2626'],
        'vtb-debet-mir' => ['letter' => 'В', 'bg' => '#eff6ff', 'fg' => '#1d4ed8'],
        'uralsib-pribyl' => ['letter' => 'У', 'bg' => '#f5f3ff', 'fg' => '#6d28d9'],
        'otpbank-debet' => ['letter' => 'О', 'bg' => '#f0fdf4', 'fg' => '#15803d'],
        'gazprombank-debet' => ['letter' => 'Г', 'bg' => '#eef2ff', 'fg' => '#1e3a8a'],
        'mtsbank-debet' => ['letter' => 'М', 'bg' => '#fff1f2', 'fg' => '#e11d48'],
        'ozon-bank-card' => ['letter' => 'O', 'bg' => '#eff6ff', 'fg' => '#005bff'],
        default => ['letter' => 'Б', 'bg' => '#f1f5f9', 'fg' => '#334155'],
    };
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

// Группировка активных офферов по разделам
$byCategory = [
    'cards' => [],
    'foreign' => [],
    'brokers-deposits' => [],
    'insurance' => [],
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

$upcomingByCat = [
    'cards' => [],
    'brokers-deposits' => [],
];
foreach ($upcomingOffers as $u) {
    $cat = (string)($u['category'] ?? '');
    if (isset($upcomingByCat[$cat])) {
        $upcomingByCat[$cat][] = $u;
    }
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
    <title>Сравнение дебетовых карт, вкладов и инвест-сервисов РФ | <?= e($brandName) ?></title>
    <meta name="description" content="Сравнение дебетовых карт российских банков с кэшбэком и накопительными счетами, зарубежные карты для подписок, брокерские счета, вклады, трекер портфеля и курсы по финансам.">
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
            --warn-bg: #fffbeb;
            --warn-border: #fcd34d;
            --warn-text: #78350f;
            --radius: 16px;
            --radius-sm: 10px;
            --shadow: 0 2px 12px rgba(15, 23, 42, 0.05);
            --shadow-hover: 0 8px 24px rgba(15, 23, 42, 0.08);
        }

        * {
            box-sizing: border-box;
        }

        html {
            scroll-behavior: smooth;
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
            max-width: 1180px;
            margin: 0 auto;
            padding: 0 18px;
        }

        /* Header */
        header {
            position: sticky;
            top: 0;
            z-index: 40;
            background: rgba(255, 255, 255, 0.94);
            backdrop-filter: blur(8px);
            border-bottom: 1px solid var(--border);
            padding: 12px 0;
        }

        .header-row {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
        }

        .brand-wrap {
            display: flex;
            align-items: center;
            gap: 10px;
        }

        .brand-mark {
            width: 30px;
            height: 30px;
            border-radius: 9px;
            background: linear-gradient(135deg, #1d4ed8, #2563eb);
            color: #fff;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 15px;
            letter-spacing: -0.02em;
        }

        .brand {
            font-weight: 700;
            font-size: 17px;
            color: var(--text);
            text-decoration: none;
            letter-spacing: -0.015em;
        }

        .top-nav {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
        }

        .top-nav a {
            text-decoration: none;
            color: var(--muted);
            font-size: 13.5px;
            font-weight: 500;
            padding: 6px 11px;
            border-radius: 999px;
            transition: background 0.15s ease, color 0.15s ease;
        }

        .top-nav a:hover {
            background: var(--accent-soft);
            color: var(--accent);
        }

        .geo-badge {
            font-size: 12.5px;
            color: var(--muted);
            background: var(--surface-soft);
            border: 1px solid var(--border);
            border-radius: 999px;
            padding: 4px 11px;
            white-space: nowrap;
        }

        /* Hero */
        .hero {
            padding: 26px 0 22px;
        }

        .hero-box {
            background: linear-gradient(135deg, #ffffff 0%, #f5f8ff 100%);
            border: 1px solid var(--border);
            border-radius: 20px;
            padding: 28px 28px 24px;
            box-shadow: var(--shadow);
        }

        .hero-eyebrow {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-size: 12.5px;
            font-weight: 600;
            color: var(--accent);
            background: var(--accent-soft);
            padding: 4px 11px;
            border-radius: 999px;
            margin-bottom: 12px;
        }

        .hero h1 {
            margin: 0 0 10px;
            font-size: clamp(24px, 3.4vw, 36px);
            line-height: 1.18;
            letter-spacing: -0.025em;
        }

        .hero p {
            margin: 0;
            max-width: 820px;
            color: var(--muted);
            font-size: 15.5px;
        }

        .hero-stats {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(175px, 1fr));
            gap: 10px;
            margin-top: 20px;
        }

        .stat-pill {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 11px 14px;
        }

        .stat-pill strong {
            display: block;
            font-size: 16px;
            color: var(--text);
            margin-bottom: 2px;
        }

        .stat-pill span {
            font-size: 12.5px;
            color: var(--muted);
        }

        .disclaimer-top {
            margin: 16px 0 0;
            padding: 11px 15px;
            background: var(--warn-bg);
            border: 1px solid var(--warn-border);
            border-radius: 10px;
            color: var(--warn-text);
            font-size: 13px;
        }

        /* Section headers */
        .section {
            margin: 34px 0;
            scroll-margin-top: 76px;
        }

        .section-head {
            display: flex;
            flex-wrap: wrap;
            align-items: flex-end;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 16px;
        }

        .section-head h2 {
            margin: 0 0 4px;
            font-size: clamp(20px, 2.5vw, 26px);
            letter-spacing: -0.02em;
        }

        .section-head p {
            margin: 0;
            color: var(--muted);
            font-size: 14.5px;
            max-width: 720px;
        }

        /* Comparison controls */
        .compare-toolbar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 12px;
            margin-bottom: 14px;
        }

        .filter-group {
            display: flex;
            flex-wrap: wrap;
            gap: 8px;
        }

        .filter-btn {
            appearance: none;
            border: 1px solid var(--border);
            background: var(--surface);
            color: var(--text);
            padding: 8px 14px;
            border-radius: 999px;
            font-size: 13.5px;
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

        .sort-wrap {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 13.5px;
            color: var(--muted);
        }

        .sort-select {
            border: 1px solid var(--border-strong);
            background: var(--surface);
            color: var(--text);
            border-radius: 10px;
            padding: 7px 12px;
            font-size: 13.5px;
            font-family: inherit;
            cursor: pointer;
        }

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
            font-size: 12px;
            text-transform: uppercase;
            letter-spacing: 0.03em;
            text-align: left;
            padding: 13px 14px;
            border-bottom: 1px solid var(--border);
        }

        .compare-table tbody tr {
            border-bottom: 1px solid var(--border);
            transition: background 0.15s ease;
        }

        .compare-table tbody tr:last-child {
            border-bottom: none;
        }

        .compare-table tbody tr:hover {
            background: #fafcff;
        }

        .compare-table tbody tr[hidden] {
            display: none;
        }

        .compare-table td {
            padding: 15px 14px;
            vertical-align: top;
            color: var(--text);
        }

        .bank-cell {
            min-width: 175px;
        }

        .bank-name {
            font-size: 12px;
            color: var(--muted-light);
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.02em;
        }

        .card-name {
            font-size: 15.5px;
            font-weight: 700;
            color: var(--text);
            margin: 2px 0 6px;
        }

        .mini-badge {
            display: inline-block;
            font-size: 11.5px;
            font-weight: 600;
            color: var(--accent);
            background: var(--accent-soft);
            padding: 3px 8px;
            border-radius: 999px;
        }

        .free-pill {
            display: inline-block;
            font-size: 12px;
            font-weight: 600;
            color: var(--mint-text);
            background: var(--mint-bg);
            padding: 2px 8px;
            border-radius: 6px;
            margin-bottom: 4px;
        }

        .action-cell {
            min-width: 165px;
        }

        .cta-btn {
            display: inline-block;
            width: 100%;
            text-align: center;
            text-decoration: none;
            background: var(--accent);
            color: #ffffff;
            font-weight: 600;
            font-size: 14px;
            padding: 11px 14px;
            border-radius: var(--radius-sm);
            box-shadow: 0 2px 6px rgba(29, 78, 216, 0.22);
            transition: background 0.15s ease, transform 0.12s ease, box-shadow 0.15s ease;
        }

        .cta-btn:hover {
            background: var(--accent-hover);
            transform: translateY(-1px);
            box-shadow: 0 5px 14px rgba(29, 78, 216, 0.28);
        }

        .cta-btn--sm {
            font-size: 13px;
            padding: 9px 12px;
        }

        /* Product Category Hub (sravni.ru / banki.ru pattern) */
        .cat-hub {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(190px, 1fr));
            gap: 12px;
            margin: 18px 0 6px;
        }

        .cat-tile {
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            padding: 14px 16px;
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 14px;
            text-decoration: none;
            color: var(--text);
            box-shadow: var(--shadow);
            transition: border-color 0.15s ease, transform 0.12s ease, box-shadow 0.15s ease;
        }

        .cat-tile:hover {
            border-color: var(--accent);
            transform: translateY(-2px);
            box-shadow: var(--shadow-hover);
        }

        .cat-tile strong {
            display: block;
            font-size: 14.5px;
            line-height: 1.25;
        }

        .cat-tile span {
            font-size: 12px;
            color: var(--muted);
        }

        .cat-count {
            flex-shrink: 0;
            min-width: 28px;
            height: 28px;
            padding: 0 8px;
            border-radius: 999px;
            background: var(--accent-soft);
            color: var(--accent);
            font-size: 12.5px;
            font-weight: 700;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }

        /* Bank Monogram Avatar in Comparison Table */
        .bank-id-row {
            display: flex;
            align-items: flex-start;
            gap: 11px;
        }

        .bank-avatar {
            flex-shrink: 0;
            width: 38px;
            height: 38px;
            border-radius: 11px;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-weight: 800;
            font-size: 16px;
            letter-spacing: -0.02em;
            border: 1px solid rgba(15, 23, 42, 0.06);
        }

        .compare-table tbody tr {
            transition: background 0.14s ease;
        }

        .compare-table tbody tr:hover {
            background: #f8fbff;
        }

        .compare-table tbody tr.is-top-pick {
            background: #fcfdff;
        }

        .pick-pill {
            display: inline-block;
            font-size: 11px;
            font-weight: 700;
            color: #92400e;
            background: #fef3c7;
            padding: 2px 7px;
            border-radius: 999px;
            margin-top: 4px;
            margin-left: 4px;
        }

        .compare-meta-bar {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 10px;
            font-size: 13px;
            color: var(--muted);
        }

        .compare-count {
            font-weight: 600;
            color: var(--text);
        }

        .ad-mark {
            font-size: 11px;
            color: var(--muted-light);
            line-height: 1.38;
            margin-top: 7px;
            word-break: break-word;
        }

        .table-note {
            padding: 11px 16px;
            background: var(--surface-soft);
            border-top: 1px solid var(--border);
            font-size: 12.5px;
            color: var(--muted);
        }

        /* Upcoming strip */
        .upcoming-strip {
            margin-top: 14px;
            padding: 13px 16px;
            background: var(--surface);
            border: 1px dashed var(--border-strong);
            border-radius: 12px;
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 8px 12px;
            font-size: 13.5px;
            color: var(--muted);
        }

        .upcoming-tag {
            font-size: 12.5px;
            color: var(--text);
            background: var(--surface-soft);
            border: 1px solid var(--border);
            padding: 4px 10px;
            border-radius: 999px;
        }

        /* Offer Cards Grid */
        .offers-grid {
            display: grid;
            grid-template-columns: repeat(auto-fill, minmax(320px, 1fr));
            gap: 18px;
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
            transition: box-shadow 0.18s ease, border-color 0.18s ease;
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
            font-size: 12px;
            font-weight: 600;
            color: var(--muted-light);
            text-transform: uppercase;
            letter-spacing: 0.02em;
            margin-bottom: 3px;
        }

        .offer-title {
            margin: 0;
            font-size: 18.5px;
            line-height: 1.28;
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
            margin: 9px 0 0;
            color: var(--muted);
            font-size: 14px;
        }

        .offer-list {
            margin: 12px 0 0;
            padding-left: 18px;
            color: var(--text);
            font-size: 13.8px;
        }

        .offer-list li {
            margin-bottom: 5px;
        }

        .offer-footer {
            display: flex;
            flex-direction: column;
            padding-top: 10px;
            border-top: 1px solid var(--bg);
        }

        /* Featured single card (Foreign payments) */
        .featured-box {
            background: linear-gradient(135deg, #ffffff 0%, #f4f8ff 100%);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 24px;
            box-shadow: var(--shadow);
            display: grid;
            grid-template-columns: 1.6fr 1fr;
            gap: 22px;
            align-items: center;
        }

        .featured-aside {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 18px;
        }

        .service-chips {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin: 12px 0 14px;
        }

        .service-chip {
            font-size: 12px;
            color: var(--muted);
            background: var(--surface-soft);
            border: 1px solid var(--border);
            border-radius: 8px;
            padding: 4px 9px;
        }

        /* Guide section */
        .guide-box {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 26px;
            box-shadow: var(--shadow);
        }

        .guide-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(250px, 1fr));
            gap: 16px;
            margin-top: 16px;
        }

        .guide-item {
            background: var(--surface-soft);
            border: 1px solid var(--border);
            border-radius: 12px;
            padding: 16px;
        }

        .guide-item h3 {
            margin: 0 0 6px;
            font-size: 15.5px;
        }

        .guide-item p {
            margin: 0;
            color: var(--muted);
            font-size: 13.8px;
        }

        .checklist-bar {
            margin-top: 18px;
            padding: 16px 18px;
            background: #f8fafc;
            border-left: 3px solid var(--accent);
            border-radius: 0 10px 10px 0;
            font-size: 13.8px;
            color: var(--muted);
        }

        .checklist-bar strong {
            color: var(--text);
        }

        /* Info section */
        .info-section {
            background: var(--surface);
            border: 1px solid var(--border);
            border-radius: var(--radius);
            padding: 24px;
            margin: 34px 0;
        }

        .info-section h2 {
            margin: 0 0 14px;
            font-size: 20px;
        }

        .info-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(240px, 1fr));
            gap: 18px;
        }

        .info-block h3 {
            margin: 0 0 6px;
            font-size: 15px;
        }

        .info-block p {
            margin: 0;
            color: var(--muted);
            font-size: 13.8px;
        }

        footer {
            border-top: 1px solid var(--border);
            background: var(--surface);
            padding: 24px 0 34px;
            color: var(--muted);
            font-size: 13px;
        }

        footer p {
            margin: 0 0 8px;
        }

        footer p:last-child {
            margin-bottom: 0;
        }

        /* Mobile responsive comparison table -> stacked cards */
        @media (max-width: 960px) {
            .featured-box {
                grid-template-columns: 1fr;
            }
            .compare-table thead {
                display: none;
            }
            .compare-table,
            .compare-table tbody,
            .compare-table tr,
            .compare-table td {
                display: block;
                width: 100%;
            }
            .compare-table tbody tr {
                padding: 14px 16px;
                border-bottom: 2px solid var(--bg);
            }
            .compare-table td {
                padding: 6px 0;
                border: none;
            }
            .compare-table td[data-label]::before {
                content: attr(data-label);
                display: block;
                font-size: 11px;
                font-weight: 700;
                text-transform: uppercase;
                letter-spacing: 0.03em;
                color: var(--muted-light);
                margin-bottom: 2px;
            }
            .action-cell {
                margin-top: 10px;
                padding-top: 10px !important;
                border-top: 1px solid var(--border) !important;
            }
        }

        @media (max-width: 640px) {
            .hero-box {
                padding: 20px 18px;
            }
            .top-nav {
                display: none;
            }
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
                <a href="#compare-cards">Сравнение карт</a>
                <a href="#brokers-deposits">Брокеры и вклады</a>
                <a href="#insurance">Страхование</a>
                <a href="#foreign">Зарубежные оплаты</a>
                <a href="#courses">Обучение</a>
                <a href="#how-to-choose">Как выбрать</a>
            </nav>
            <span class="geo-badge">Россия · обновлено <?= e($updatedAt) ?></span>
        </div>
    </header>

    <main class="container">
        <section class="hero">
            <div class="hero-box">
                <span class="hero-eyebrow">Справочный каталог финансовых сервисов РФ</span>
                <h1>Дебетовые карты, вклады, брокеры и страхование для жителей России</h1>
                <p>Сравните дебетовые карты российских банков по обслуживанию, кэшбэку и накопительным счетам в одной таблице, подберите вклад, брокерский счёт, онлайн-страховку, карту для зарубежных подписок или обучение финансам.</p>

                <div class="hero-stats">
                    <div class="stat-pill">
                        <strong><?= count($compareCards) ?> дебетовых карт</strong>
                        <span>В единой таблице сравнения</span>
                    </div>
                    <div class="stat-pill">
                        <strong><?= count($visibleOffers) ?> проверенных сервисов</strong>
                        <span>Карты, брокеры, страхование, обучение</span>
                    </div>
                    <div class="stat-pill">
                        <strong>0 ₽ обслуживание</strong>
                        <span>У базовых тарифов карт из списка</span>
                    </div>
                    <div class="stat-pill">
                        <strong>Прямые переходы</strong>
                        <span>Оформление только на сайте провайдера</span>
                    </div>
                </div>

                <div class="cat-hub" aria-label="Быстрый переход по разделам">
                    <a class="cat-tile" href="#compare-cards">
                        <div><strong>Дебетовые карты</strong><span>Кэшбэк и накопительные</span></div>
                        <span class="cat-count"><?= count($compareCards) ?></span>
                    </a>
                    <a class="cat-tile" href="#brokers-deposits">
                        <div><strong>Брокеры и вклады</strong><span>ИИС, АСВ, трекер</span></div>
                        <span class="cat-count"><?= count($byCategory['brokers-deposits']) ?></span>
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
                        <div><strong>Обучение</strong><span>Финансы, аналитика, ИИ</span></div>
                        <span class="cat-count"><?= count($byCategory['courses']) ?></span>
                    </a>
                </div>

                <div class="disclaimer-top" role="note">
                    <strong>Отказ от ответственности:</strong> материалы на странице носят справочный характер и не являются индивидуальной инвестиционной рекомендацией (не ИИР). Редакция не оказывает услуги инвестиционного консультирования и не имеет лицензии инвестиционного советника ЦБ РФ. Условия банков меняются — перед оформлением сверяйте тариф на официальной странице.
                </div>
            </div>
        </section>

        <?php if (count($compareCards) > 0): ?>
        <!-- СЕКЦИЯ 1: ИНТЕРАКТИВНОЕ СРАВНЕНИЕ ДЕБЕТОВЫХ КАРТ -->
        <section class="section" id="compare-cards" aria-labelledby="compare-title">
            <div class="section-head">
                <div>
                    <h2 id="compare-title">Сравнение дебетовых карт банков РФ</h2>
                    <p>Отфильтруйте карты под свою задачу — кэшбэк рублями, накопительный счёт или покупки в экосистеме — и сравните ключевые параметры в одной таблице.</p>
                </div>
            </div>

            <div class="compare-toolbar">
                <div class="filter-group" role="group" aria-label="Фильтр дебетовых карт">
                    <button type="button" class="filter-btn is-active" data-compare-filter="all" aria-pressed="true">Все карты (<?= count($compareCards) ?>)</button>
                    <button type="button" class="filter-btn" data-compare-filter="cashback" aria-pressed="false">Для кэшбэка</button>
                    <button type="button" class="filter-btn" data-compare-filter="savings" aria-pressed="false">Накопительный счёт / остаток</button>
                    <button type="button" class="filter-btn" data-compare-filter="ecosystem" aria-pressed="false">Экосистемы и Ozon</button>
                    <button type="button" class="filter-btn" data-compare-filter="free" aria-pressed="false">Бесплатное обслуживание</button>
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
                <div>Нажмите на фильтр выше, чтобы сузить таблицу под вашу задачу</div>
            </div>

            <div class="compare-wrap">
                <table class="compare-table" id="compare-table">
                    <thead>
                        <tr>
                            <th>Банк / Карта</th>
                            <th>Обслуживание</th>
                            <th>Кэшбэк (главные категории)</th>
                            <th>Доход на остаток / накопительный счёт</th>
                            <th>Переводы СБП / снятие</th>
                            <th>Кому подходит</th>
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
                            $avatar = bankAvatar((string)$card['slug']);
                            $isTopPick = $idx < 2;
                            ?>
                            <tr
                                class="<?= $isTopPick ? 'is-top-pick' : '' ?>"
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
                                                <?php if ($isTopPick): ?>
                                                    <span class="pick-pill">Популярно</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                </td>
                                <td data-label="Обслуживание">
                                    <span class="free-pill">0 ₽</span>
                                    <div><?= e((string)($cmp['maintenance'] ?? '')) ?></div>
                                </td>
                                <td data-label="Кэшбэк (главные категории)">
                                    <?= e((string)($cmp['cashback'] ?? '')) ?>
                                </td>
                                <td data-label="Доход на остаток / накопительный счёт">
                                    <?= e((string)($cmp['savings'] ?? '')) ?>
                                </td>
                                <td data-label="Переводы СБП / снятие">
                                    <?= e((string)($cmp['sbp_atm'] ?? '')) ?>
                                </td>
                                <td data-label="Кому подходит">
                                    <?= e((string)($cmp['best_for'] ?? '')) ?>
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
                    Сведения в таблице приведены для ориентира на <?= e($updatedAt) ?>. Точные лимиты кэшбэка, приветственные ставки по накопительным счетам и комиссии за уведомления уточняйте в тарифе на сайте банка.
                </div>
            </div>

            <?php if (count($upcomingByCat['cards']) > 0): ?>
                <div class="upcoming-strip">
                    <strong>Скоро добавим в сравнение:</strong>
                    <?php foreach ($upcomingByCat['cards'] as $u): ?>
                        <span class="upcoming-tag"><?= e((string)$u['name']) ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>

        <!-- ПОДРОБНЫЕ КАРТОЧКИ ДЕБЕТОВЫХ КАРТ -->
        <section class="section" id="cards" aria-labelledby="cards-grid-title">
            <div class="section-head">
                <div>
                    <h2 id="cards-grid-title">Подробно о каждой дебетовой карте</h2>
                    <p>Короткие карточки с главными особенностями, если удобнее смотреть условия по очереди.</p>
                </div>
            </div>
            <div class="offers-grid">
                <?php foreach ($byCategory['cards'] as $offer): ?>
                    <?php $partnerUrl = buildPartnerUrl($offer, $domain, $utm, 'cards_grid'); ?>
                    <article class="offer-card">
                        <div>
                            <div class="offer-head">
                                <div>
                                    <?php if (!empty($offer['bank'])): ?>
                                        <div class="offer-bank"><?= e((string)$offer['bank']) ?></div>
                                    <?php endif; ?>
                                    <h3 class="offer-title"><?= e((string)$offer['name']) ?></h3>
                                </div>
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
                                data-offer-category="cards"
                            >
                                <?= e((string)($offer['cta_label'] ?? 'Перейти на сайт')) ?>
                            </a>
                            <div class="ad-mark"><?= e(formatAdMark($offer, $strictLive)) ?></div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if (count($byCategory['foreign']) > 0): ?>
        <!-- СЕКЦИЯ 2: ЗАРУБЕЖНЫЕ ПЛАТЕЖИ И ПОДПИСКИ -->
        <section class="section" id="foreign" aria-labelledby="foreign-title">
            <div class="section-head">
                <div>
                    <h2 id="foreign-title">Зарубежные платежи и оплата подписок</h2>
                    <p>Виртуальные карты для оплаты иностранных сервисов, облаков, курсов и бронирований, где не проходят карты российских банков.</p>
                </div>
            </div>
            <?php foreach ($byCategory['foreign'] as $offer): ?>
                <?php $partnerUrl = buildPartnerUrl($offer, $domain, $utm, 'foreign_block'); ?>
                <article class="featured-box">
                    <div>
                        <div class="offer-head">
                            <div>
                                <div class="offer-bank"><?= e((string)($offer['bank'] ?? 'Зарубежные карты')) ?></div>
                                <h3 class="offer-title"><?= e((string)$offer['name']) ?></h3>
                            </div>
                            <?php if (!empty($offer['badge'])): ?>
                                <span class="offer-badge"><?= e((string)$offer['badge']) ?></span>
                            <?php endif; ?>
                        </div>
                        <p class="offer-summary"><?= e((string)$offer['summary']) ?></p>
                        <div class="service-chips" aria-label="Примеры сервисов">
                            <span class="service-chip">ChatGPT / OpenAI</span>
                            <span class="service-chip">Figma</span>
                            <span class="service-chip">Notion</span>
                            <span class="service-chip">GitHub</span>
                            <span class="service-chip">Coursera</span>
                            <span class="service-chip">Отели и авиабилеты</span>
                        </div>
                        <?php if (!empty($offer['highlights']) && is_array($offer['highlights'])): ?>
                            <ul class="offer-list">
                                <?php foreach ($offer['highlights'] as $item): ?>
                                    <li><?= e((string)$item) ?></li>
                                <?php endforeach; ?>
                            </ul>
                        <?php endif; ?>
                    </div>
                    <div class="featured-aside">
                        <div style="font-size: 13.5px; color: var(--muted); margin-bottom: 12px;">
                            <strong style="color: var(--text); display: block; margin-bottom: 4px;">Перед выпуском проверьте:</strong>
                            комиссию за выпуск, курс пополнения и список поддерживаемых сервисов под вашу задачу (подписки или поездки).
                        </div>
                        <a
                            class="cta-btn"
                            href="<?= e($partnerUrl) ?>"
                            target="_blank"
                            rel="nofollow sponsored noopener noreferrer"
                            data-offer-click="1"
                            data-offer-slug="<?= e((string)$offer['slug']) ?>"
                            data-offer-category="foreign"
                        >
                            <?= e((string)($offer['cta_label'] ?? 'Перейти на сайт')) ?>
                        </a>
                        <div class="ad-mark"><?= e(formatAdMark($offer, $strictLive)) ?></div>
                    </div>
                </article>
            <?php endforeach; ?>
        </section>
        <?php endif; ?>

        <?php if (count($byCategory['brokers-deposits']) > 0): ?>
        <!-- СЕКЦИЯ 3: БРОКЕРЫ, ВКЛАДЫ И УЧЁТ ПОРТФЕЛЯ -->
        <section class="section" id="brokers-deposits" aria-labelledby="brokers-title">
            <div class="section-head">
                <div>
                    <h2 id="brokers-title">Брокеры, вклады и учёт портфеля</h2>
                    <p>Инструменты для накоплений и инвестиций: от рублёвых вкладов со страхованием АСВ до брокерского счёта и трекера доходности.</p>
                </div>
            </div>
            <div class="offers-grid">
                <?php foreach ($byCategory['brokers-deposits'] as $offer): ?>
                    <?php $partnerUrl = buildPartnerUrl($offer, $domain, $utm, 'brokers_deposits'); ?>
                    <article class="offer-card">
                        <div>
                            <div class="offer-head">
                                <div>
                                    <?php if (!empty($offer['bank'])): ?>
                                        <div class="offer-bank"><?= e((string)$offer['bank']) ?></div>
                                    <?php endif; ?>
                                    <h3 class="offer-title"><?= e((string)$offer['name']) ?></h3>
                                </div>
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
                                data-offer-category="brokers-deposits"
                            >
                                <?= e((string)($offer['cta_label'] ?? 'Перейти на сайт')) ?>
                            </a>
                            <div class="ad-mark"><?= e(formatAdMark($offer, $strictLive)) ?></div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>

            <?php if (count($upcomingByCat['brokers-deposits']) > 0): ?>
                <div class="upcoming-strip">
                    <strong>Скоро в этом разделе:</strong>
                    <?php foreach ($upcomingByCat['brokers-deposits'] as $u): ?>
                        <span class="upcoming-tag"><?= e((string)$u['name']) ?></span>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <?php if (count($byCategory['insurance']) > 0): ?>
        <!-- СЕКЦИЯ 3.5: СТРАХОВАНИЕ (ОСАГО, ИПОТЕКА, ВЗР, КВАРТИРА) -->
        <section class="section" id="insurance" aria-labelledby="insurance-title">
            <div class="section-head">
                <div>
                    <h2 id="insurance-title">Страхование: ОСАГО, ипотека, ВЗР и жильё</h2>
                    <p>Онлайн-расчёт и оформление электронных полисов у крупных российских страховщиков без визита в офис.</p>
                </div>
            </div>
            <div class="offers-grid">
                <?php foreach ($byCategory['insurance'] as $offer): ?>
                    <?php $partnerUrl = buildPartnerUrl($offer, $domain, $utm, 'insurance'); ?>
                    <article class="offer-card">
                        <div>
                            <div class="offer-head">
                                <div>
                                    <?php if (!empty($offer['bank'])): ?>
                                        <div class="offer-bank"><?= e((string)$offer['bank']) ?></div>
                                    <?php endif; ?>
                                    <h3 class="offer-title"><?= e((string)$offer['name']) ?></h3>
                                </div>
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
                                data-offer-category="insurance"
                            >
                                <?= e((string)($offer['cta_label'] ?? 'Рассчитать полис')) ?>
                            </a>
                            <div class="ad-mark"><?= e(formatAdMark($offer, $strictLive)) ?></div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <?php if (count($byCategory['courses']) > 0): ?>
        <!-- СЕКЦИЯ 4: ОБУЧЕНИЕ ИНВЕСТИЦИЯМ, ФИНАНСАМ И РОСТУ ДОХОДА -->
        <section class="section" id="courses" aria-labelledby="courses-title">
            <div class="section-head">
                <div>
                    <h2 id="courses-title">Обучение инвестициям, финансам и росту дохода</h2>
                    <p>Программы по оценке компаний, облигациям, корпоративным финансам, аналитике данных и автоматизации для бизнеса.</p>
                </div>
            </div>
            <div class="offers-grid">
                <?php foreach ($byCategory['courses'] as $offer): ?>
                    <?php $partnerUrl = buildPartnerUrl($offer, $domain, $utm, 'courses'); ?>
                    <article class="offer-card">
                        <div>
                            <div class="offer-head">
                                <div>
                                    <?php if (!empty($offer['bank'])): ?>
                                        <div class="offer-bank"><?= e((string)$offer['bank']) ?></div>
                                    <?php endif; ?>
                                    <h3 class="offer-title"><?= e((string)$offer['name']) ?></h3>
                                </div>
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
                                data-offer-category="courses"
                            >
                                <?= e((string)($offer['cta_label'] ?? 'Смотреть программу')) ?>
                            </a>
                            <div class="ad-mark"><?= e(formatAdMark($offer, $strictLive)) ?></div>
                        </div>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <!-- СЕКЦИЯ 5: ПРАКТИЧЕСКИЙ РАЗБОР -->
        <section class="section" id="how-to-choose" aria-labelledby="guide-title">
            <div class="guide-box">
                <h2 id="guide-title" style="margin: 0 0 6px; font-size: 22px;">Как выбрать дебетовую карту под свою задачу</h2>
                <p style="margin: 0; color: var(--muted); font-size: 14.5px; max-width: 780px;">
                    У большинства крупных банков базовое обслуживание сейчас стоит 0 ₽, поэтому разница сводится к тому, как именно вы тратите деньги и где держите подушку безопасности.
                </p>

                <div class="guide-grid">
                    <div class="guide-item">
                        <h3>1. Повседневные покупки и кэшбэк</h3>
                        <p>Смотрите, чем банк возвращает бонусы: рублями на счёт или баллами с ограничением на списание. Проверьте месячный потолок кэшбэка и выпадают ли у вас нужные категории (супермаркеты, аптеки, АЗС).</p>
                    </div>
                    <div class="guide-item">
                        <h3>2. Свободный остаток и накопления</h3>
                        <p>Повышенная ставка по накопительному счёту часто действует первые 2–3 месяца для новых клиентов, а процент на остаток по карте может требовать трат от 10 000 ₽ в месяц. Уточните ставку после окончания промо-периода.</p>
                    </div>
                    <div class="guide-item">
                        <h3>3. Вторая карта под маркетплейсы</h3>
                        <p>Если часто заказываете на Ozon или пользуетесь связью МТС, отдельная бесплатная карта окупается скидками на самой площадке — при этом основную зарплату можно держать в другом банке.</p>
                    </div>
                    <div class="guide-item">
                        <h3>4. Зарубежные подписки и сервисы</h3>
                        <p>Российские карты Мир не проходят на иностранных сайтах. Для ChatGPT, Figma, Notion и зарубежных бронирований удобнее завести отдельную виртуальную карту и пополнять её ровно под списание.</p>
                    </div>
                </div>

                <div class="checklist-bar">
                    <strong>Три мелочи, которые стоит проверить в тарифе до заказа:</strong> платные SMS-уведомления (часто 59–99 ₽/мес, их можно отключить в приложении и оставить push), лимит бесплатного снятия в сторонних банкоматах и комиссию за неактивность, если планируете положить карту на полку.
                </div>
            </div>
        </section>

        <section class="info-section" aria-labelledby="how-to-use-title">
            <h2 id="how-to-use-title">Как устроен каталог</h2>
            <div class="info-grid">
                <div class="info-block">
                    <h3>Прямые переходы к провайдерам</h3>
                    <p>Мы не собираем паспортные данные и не оформляем заявки на своей стороне. Каждая кнопка ведёт на официальную страницу банка, брокера или школы.</p>
                </div>
                <div class="info-block">
                    <h3>Сверка условий перед подписанием</h3>
                    <p>Банки и брокеры регулярно меняют ставки по вкладам, категории кэшбэка и комиссии. Перед подписанием договора проверяйте актуальные документы на сайте организации.</p>
                </div>
                <div class="info-block">
                    <h3>Партнёрское раскрытие</h3>
                    <p>На странице размещены партнёрские ссылки с маркировкой рекламы по закону РФ. Переход по ссылке не увеличивает стоимость обслуживания или обучения для клиента.</p>
                </div>
            </div>
        </section>
    </main>

    <footer>
        <div class="container">
            <p><strong>Правовая информация:</strong> сайт <?= e($domain) ?> предоставляет справочную информацию о банковских, инвестиционных и образовательных продуктах. Материалы не являются индивидуальной инвестиционной рекомендацией (не ИИР), публичной офертой или гарантией доходности.</p>
            <p>Операции с финансовыми инструментами связаны с риском частичной или полной потери вложенных средств. Прошлая доходность не определяет будущие результаты.</p>
            <p>&copy; <?= date('Y') ?> <?= e($brandName) ?>. Все права на товарные знаки принадлежат их правообладателям.</p>
        </div>
    </footer>

    <script>
        (function () {
            var METRIKA_ID = <?= $metrikaId ?>;
            var METRIKA_GOAL = <?= json_encode($metrikaGoal, JSON_UNESCAPED_UNICODE) ?>;

            // Фильтрация и сортировка таблицы сравнения дебетовых карт
            var filterButtons = document.querySelectorAll('[data-compare-filter]');
            var sortSelect = document.getElementById('compare-sort');
            var tbody = document.getElementById('compare-tbody');

            if (tbody) {
                var rows = Array.prototype.slice.call(tbody.querySelectorAll('tr'));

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
                            if (show) { visibleCount += 1; }
                        });
                        var countEl = document.getElementById('compare-count');
                        if (countEl) {
                            countEl.textContent = visibleCount + ' из ' + rows.length;
                        }
                    });
                });

                if (sortSelect) {
                    sortSelect.addEventListener('change', function () {
                        var mode = sortSelect.value;
                        var sorted = rows.slice().sort(function (a, b) {
                            if (mode === 'cashback') {
                                return Number(b.getAttribute('data-cashback-rank')) - Number(a.getAttribute('data-cashback-rank'));
                            }
                            if (mode === 'savings') {
                                return Number(b.getAttribute('data-savings-rank')) - Number(a.getAttribute('data-savings-rank'));
                            }
                            return Number(a.getAttribute('data-default-order')) - Number(b.getAttribute('data-default-order'));
                        });
                        sorted.forEach(function (row) {
                            tbody.appendChild(row);
                        });
                    });
                }
            }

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
