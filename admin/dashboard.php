

<?php
require_once __DIR__ . '/../auth/auth_check.php';
requireRole(['admin']);
require_once __DIR__ . '/../config/database.php';

function dashboardE($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function countRecords($pdo, $table) {
    $allowed = ['fish_species', 'markets', 'price_records', 'forecasts'];

    if (!in_array($table, $allowed, true)) {
        throw new InvalidArgumentException('Invalid table');
    }

    return (int)$pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
}

// Global system totals
$totalSpecies = countRecords($pdo, 'fish_species');
$totalMarkets = countRecords($pdo, 'markets');
$totalPrices = countRecords($pdo, 'price_records');
$totalForecasts = countRecords($pdo, 'forecasts');

// Validate date inputs
function validDashboardDate($date) {
    if (!is_string($date)) return false;

    $d = DateTime::createFromFormat('!Y-m-d', $date);

    return $d && $d->format('Y-m-d') === $date;
}

$today = date('Y-m-d');
$defaultFrom = date('Y-m-d', strtotime('-29 days'));

$fromDate = $_GET['from'] ?? $defaultFrom;
$toDate = $_GET['to'] ?? $today;

if (!validDashboardDate($fromDate)) {
    $fromDate = $defaultFrom;
}

if (!validDashboardDate($toDate)) {
    $toDate = $today;
}

if ($fromDate > $toDate) {
    [$fromDate, $toDate] = [$toDate, $fromDate];
}

// Filtered analytics
$where = "WHERE observed_on BETWEEN :from_date AND :to_date";

$analyticsStmt = $pdo->prepare("
    SELECT
        COUNT(*) AS total_records,
        ROUND(AVG(price_per_kg), 2) AS average_price,
        ROUND(MAX(price_per_kg), 2) AS highest_price,
        ROUND(MIN(price_per_kg), 2) AS lowest_price,
        COUNT(DISTINCT fish_species_id) AS species_count,
        COUNT(DISTINCT market_id) AS market_count
    FROM price_records
    $where
");

$analyticsStmt->execute([
    ':from_date' => $fromDate,
    ':to_date' => $toDate
]);

$analytics = $analyticsStmt->fetch(PDO::FETCH_ASSOC);

$analytics['total_records'] = (int)$analytics['total_records'];
$analytics['species_count'] = (int)$analytics['species_count'];
$analytics['market_count'] = (int)$analytics['market_count'];

// Daily average price
$stmt = $pdo->prepare("
    SELECT
        observed_on,
        ROUND(AVG(price_per_kg), 2) AS avg_price
    FROM price_records
    $where
    GROUP BY observed_on
    ORDER BY observed_on ASC
");

$stmt->execute([
    ':from_date' => $fromDate,
    ':to_date' => $toDate
]);

$chartData = $stmt->fetchAll(PDO::FETCH_ASSOC);

$chartLabels = array_column($chartData, 'observed_on');
$chartPrices = array_map('floatval', array_column($chartData, 'avg_price'));

// Average price by fish species
$stmt = $pdo->prepare("
    SELECT
        f.common_name,
        ROUND(AVG(p.price_per_kg), 2) AS avg_price,
        MAX(p.price_per_kg) AS highest_price,
        COUNT(p.id) AS records
    FROM price_records p
    INNER JOIN fish_species f
        ON p.fish_species_id = f.id
    WHERE p.observed_on BETWEEN :from_date AND :to_date
    GROUP BY f.id, f.common_name
    ORDER BY avg_price DESC
    LIMIT 10
");

$stmt->execute([
    ':from_date' => $fromDate,
    ':to_date' => $toDate
]);

$speciesAnalytics = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Average price by market
$stmt = $pdo->prepare("
    SELECT
        m.name AS market_name,
        ROUND(AVG(p.price_per_kg), 2) AS avg_price,
        COUNT(p.id) AS records
    FROM price_records p
    INNER JOIN markets m
        ON p.market_id = m.id
    WHERE p.observed_on BETWEEN :from_date AND :to_date
    GROUP BY m.id, m.name
    ORDER BY avg_price DESC
");

$stmt->execute([
    ':from_date' => $fromDate,
    ':to_date' => $toDate
]);

$marketAnalytics = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Most expensive species in selected period
$topSpecies = $speciesAnalytics[0]['common_name'] ?? 'No data';

// Recent records within selected period
$stmt = $pdo->prepare("
    SELECT
        p.observed_on,
        p.price_per_kg,
        f.common_name,
        m.name AS market_name
    FROM price_records p
    INNER JOIN fish_species f
        ON p.fish_species_id = f.id
    INNER JOIN markets m
        ON p.market_id = m.id
    WHERE p.observed_on BETWEEN :from_date AND :to_date
    ORDER BY p.observed_on DESC, p.id DESC
    LIMIT 8
");

$stmt->execute([
    ':from_date' => $fromDate,
    ':to_date' => $toDate
]);

$recentPrices = $stmt->fetchAll(PDO::FETCH_ASSOC);

// Existing global summary cards
$cards = [
    [
        'title' => 'Fish Species',
        'value' => $totalSpecies,
        'icon' => 'fish',
        'description' => 'Registered species'
    ],
    [
        'title' => 'Markets',
        'value' => $totalMarkets,
        'icon' => 'store',
        'description' => 'Registered markets'
    ],
    [
        'title' => 'Price Records',
        'value' => $totalPrices,
        'icon' => 'database',
        'description' => 'All historical observations'
    ],
    [
        'title' => 'Forecasts',
        'value' => $totalForecasts,
        'icon' => 'chart-no-axes-combined',
        'description' => 'Saved forecasts'
    ]
];
?>


<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport"
          content="width=device-width, initial-scale=1.0">

    <title>Dashboard | FishCast</title>

    <script src="https://cdn.tailwindcss.com"></script>

    <script>
        tailwind.config = {
            theme: {
                extend: {
                    colors: {
                        ocean: '#0B3954',
                        marine: '#087E8B',
                        aqua: '#2EC4B6',
                        seamist: '#E8F7F6'
                    },
                    fontFamily: {
                        sans: ['Inter', 'sans-serif'],
                        display: ['Outfit', 'sans-serif']
                    }
                }
            }
        };
    </script>

    <script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
    <script src="https://unpkg.com/lucide@latest"></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

    <link rel="preconnect"
          href="https://fonts.googleapis.com">

    <link rel="preconnect"
          href="https://fonts.gstatic.com"
          crossorigin>

    <link
        href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Outfit:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">

    <style>
        body {
            font-family: 'Inter', sans-serif;
            background: #F6F9FA;
            color: #0B3954;
        }

        h1, h2, h3 {
            font-family: 'Outfit', sans-serif;
        }

        .surface {
            background: #FFFFFF;
            border: 1px solid #E4EBEF;
            border-radius: 16px;
            box-shadow: 0 2px 10px rgba(11,57,84,.025);
        }

        .action-primary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            padding: 11px 17px;
            border-radius: 10px;
            background: #087E8B;
            color: #FFFFFF;
            font-size: 13px;
            font-weight: 700;
            transition: background .2s;
        }

        .action-primary:hover {
            background: #0B3954;
        }

        .action-secondary {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 9px;
            padding: 11px 17px;
            border-radius: 10px;
            background: #FFFFFF;
            border: 1px solid #D7E3E8;
            color: #0B3954;
            font-size: 13px;
            font-weight: 700;
            transition: all .2s;
        }

        .action-secondary:hover {
            border-color: #087E8B;
            color: #087E8B;
        }

        .records-row:hover {
            background: #F7FBFB;
        }

        .swal2-popup {
            border-radius: 16px !important;
            font-family: 'Inter', sans-serif !important;
        }
    </style>
</head>

<body class="min-h-screen">

<?php include __DIR__ . '/../includes/sidebar.php'; ?>

<div class="lg:ml-64 min-h-screen">

    <?php include __DIR__ . '/../includes/header.php'; ?>

    <main class="max-w-[1700px] mx-auto
                 px-5 py-7 lg:px-8 lg:py-9 space-y-7">

        <!-- PAGE HEADING -->
        <section class="flex flex-col md:flex-row
                        md:items-center md:justify-between
                        gap-5">

            <div>
                <h1 class="font-display text-3xl
                           font-bold tracking-tight text-ocean">
                    Dashboard
                </h1>

                <p class="text-sm text-slate-500 mt-2">
                    Monitor fish price data, markets, and historical trends.
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-3">

                <a href="price_records.php"
                   class="action-primary">

                    <i data-lucide="plus"
                       class="w-4 h-4"></i>

                    Add Price Record
                </a>

                <a href="import_prices.php"
                   class="action-secondary">

                    <i data-lucide="upload"
                       class="w-4 h-4"></i>

                    Import Dataset
                </a>

            </div>
        </section>

        <!-- DATE RANGE FILTER -->
        <section class="surface p-5 lg:p-6">
            <form method="GET"
                class="flex flex-col lg:flex-row lg:items-end gap-4">

                <div class="flex-1">
                    <label class="block text-xs font-bold text-slate-500 mb-2">
                        FROM DATE
                    </label>
                    <input type="date"
                        name="from"
                        value="<?= dashboardE($fromDate) ?>"
                        max="<?= dashboardE($toDate) ?>"
                        required
                        class="w-full border border-slate-200 rounded-xl
                                px-4 py-3 text-sm outline-none
                                focus:ring-2 focus:ring-teal-500">
                </div>

                <div class="flex-1">
                    <label class="block text-xs font-bold text-slate-500 mb-2">
                        TO DATE
                    </label>
                    <input type="date"
                        name="to"
                        value="<?= dashboardE($toDate) ?>"
                        min="<?= dashboardE($fromDate) ?>"
                        max="<?= dashboardE($today) ?>"
                        required
                        class="w-full border border-slate-200 rounded-xl
                                px-4 py-3 text-sm outline-none
                                focus:ring-2 focus:ring-teal-500">
                </div>

                <button type="submit"
                        class="action-primary">
                    <i data-lucide="filter" class="w-4 h-4"></i>
                    Apply Filter
                </button>

                <a href="dashboard.php"
                class="action-secondary">
                    <i data-lucide="rotate-ccw" class="w-4 h-4"></i>
                    Reset
                </a>
            </form>

            <p class="text-xs text-slate-400 mt-4">
                Analytics period:
                <strong><?= dashboardE($fromDate) ?></strong>
                to
                <strong><?= dashboardE($toDate) ?></strong>
            </p>
        </section>

        <!-- SUMMARY CARDS -->
        <section class="grid grid-cols-1 sm:grid-cols-2
                        xl:grid-cols-4 gap-4">

            <?php foreach ($cards as $card): ?>

                <div class="surface p-5">

                    <div class="flex items-start
                                justify-between gap-4">

                        <div>
                            <p class="text-sm font-medium text-slate-500">
                                <?= dashboardE($card['title']) ?>
                            </p>

                            <h2 class="font-display text-3xl
                                       font-bold text-ocean mt-3">
                                <?= number_format($card['value']) ?>
                            </h2>
                        </div>

                        <div class="w-11 h-11 rounded-xl
                                    bg-seamist flex items-center
                                    justify-center shrink-0">

                            <i data-lucide="<?= dashboardE($card['icon']) ?>"
                               class="w-5 h-5 text-marine"></i>

                        </div>

                    </div>

                    <p class="text-xs text-slate-400 mt-4">
                        <?= dashboardE($card['description']) ?>
                    </p>

                </div>

            <?php endforeach; ?>

        </section>

<!-- FILTERED ANALYTICS -->
<section>
    <div class="mb-4">
        <h2 class="font-display text-xl font-bold text-ocean">
            Period Analytics
        </h2>
        <p class="text-sm text-slate-500 mt-1">
            Statistical summary based on your selected date range.
        </p>
    </div>

    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">

        <?php
        $analyticsCards = [
            [
                'title' => 'Total Observations',
                'value' => number_format($analytics['total_records']),
                'icon' => 'database'
            ],
            [
                'title' => 'Average Price',
                'value' => '₱' . number_format((float)($analytics['average_price'] ?? 0), 2),
                'icon' => 'chart-line'
            ],
            [
                'title' => 'Highest Price',
                'value' => '₱' . number_format((float)($analytics['highest_price'] ?? 0), 2),
                'icon' => 'trending-up'
            ],
            [
                'title' => 'Lowest Price',
                'value' => '₱' . number_format((float)($analytics['lowest_price'] ?? 0), 2),
                'icon' => 'trending-down'
            ]
        ];
        ?>

        <?php foreach ($analyticsCards as $card): ?>
            <div class="surface p-5">
                <div class="flex justify-between items-start">
                    <div>
                        <p class="text-sm text-slate-500">
                            <?= dashboardE($card['title']) ?>
                        </p>

                        <h3 class="font-display text-2xl font-bold
                                   text-ocean mt-3">
                            <?= dashboardE($card['value']) ?>
                        </h3>
                    </div>

                    <div class="w-11 h-11 rounded-xl bg-seamist
                                flex items-center justify-center">
                        <i data-lucide="<?= dashboardE($card['icon']) ?>"
                           class="w-5 h-5 text-marine"></i>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>

    </div>

    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4 mt-4">

        <div class="surface p-5">
            <p class="text-sm text-slate-500">Species Recorded</p>
            <h3 class="text-2xl font-bold text-ocean mt-2">
                <?= number_format($analytics['species_count']) ?>
            </h3>
        </div>

        <div class="surface p-5">
            <p class="text-sm text-slate-500">Active Markets</p>
            <h3 class="text-2xl font-bold text-ocean mt-2">
                <?= number_format($analytics['market_count']) ?>
            </h3>
        </div>

        <div class="surface p-5">
            <p class="text-sm text-slate-500">Highest Average Species</p>
            <h3 class="text-lg font-bold text-marine mt-2">
                <?= dashboardE($topSpecies) ?>
            </h3>
        </div>

    </div>
</section>

        <!-- HISTORICAL PRICE CHART -->
        
<!-- ANALYTICS CHARTS -->
<section class="space-y-5">

    <!-- DAILY PRICE TREND -->
    <div class="surface p-5 lg:p-7">
        <h2 class="font-display text-xl font-bold text-ocean">
            Daily Fish Price Trends
        </h2>
        <p class="text-sm text-slate-500 mt-2">
            Average recorded prices throughout the selected period.
        </p>

        <div class="relative h-80 mt-6">
            <canvas id="priceChart"></canvas>
        </div>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-2 gap-5">

        <!-- SPECIES COMPARISON -->
        <div class="surface p-5 lg:p-6">
            <h2 class="font-display text-lg font-bold text-ocean">
                Average Price by Fish Species
            </h2>
            <p class="text-sm text-slate-500 mt-2">
                Top 10 species ranked by average price.
            </p>

            <div class="relative h-80 mt-5">
                <canvas id="speciesChart"></canvas>
            </div>
        </div>

        <!-- MARKET COMPARISON -->
        <div class="surface p-5 lg:p-6">
            <h2 class="font-display text-lg font-bold text-ocean">
                Market Price Comparison
            </h2>
            <p class="text-sm text-slate-500 mt-2">
                Average fish prices across registered markets.
            </p>

            <div class="relative h-80 mt-5">
                <canvas id="marketChart"></canvas>
            </div>
        </div>

    </div>

</section>


        <!-- RECENT PRICE RECORDS -->
        <section class="surface overflow-hidden">

            <div class="px-5 py-5 lg:px-7
                        flex flex-col sm:flex-row
                        sm:items-center sm:justify-between
                        gap-4">

                <div>
                    <h2 class="font-display text-xl
                               font-bold text-ocean">
                        Recent Price Records
                    </h2>

                    <p class="text-sm text-slate-500 mt-1">
                        Latest fish price observations entered into the system.
                    </p>
                </div>

                <a href="price_records.php"
                   class="inline-flex items-center gap-2
                          text-sm font-semibold text-marine
                          hover:text-ocean transition">

                    View All Records

                    <i data-lucide="arrow-up-right"
                       class="w-4 h-4"></i>
                </a>

            </div>

            <div class="overflow-x-auto">

                <table class="w-full text-sm text-left">

                    <thead class="bg-[#F5FAFA]
                                  border-y border-[#E4EBEF]">

                        <tr class="text-xs uppercase
                                   tracking-wide text-slate-500">

                            <th class="px-5 lg:px-7 py-4 font-semibold">
                                Date
                            </th>

                            <th class="px-5 py-4 font-semibold">
                                Fish Species
                            </th>

                            <th class="px-5 py-4 font-semibold">
                                Market
                            </th>

                            <th class="px-5 lg:px-7 py-4
                                       font-semibold text-right">
                                Price / kg
                            </th>

                        </tr>
                    </thead>

                    <tbody class="divide-y divide-slate-100">

                        <?php if (empty($recentPrices)): ?>

                            <tr>
                                <td colspan="4"
                                    class="px-6 py-14 text-center">

                                    <i data-lucide="inbox"
                                       class="w-9 h-9 text-slate-300 mx-auto mb-3"></i>

                                    <p class="text-sm font-semibold text-ocean">
                                        No price records found
                                    </p>

                                    <p class="text-xs text-slate-500 mt-2">
                                        New observations will appear here.
                                    </p>

                                </td>
                            </tr>

                        <?php else: ?>

                            <?php foreach ($recentPrices as $record): ?>

                                <tr class="records-row transition">

                                    <td class="px-5 lg:px-7 py-4
                                               whitespace-nowrap
                                               text-slate-500">

                                        <?= dashboardE($record['observed_on']) ?>

                                    </td>

                                    <td class="px-5 py-4
                                               font-semibold text-ocean">

                                        <?= dashboardE($record['common_name']) ?>

                                    </td>

                                    <td class="px-5 py-4 text-slate-600">

                                        <?= dashboardE($record['market_name']) ?>

                                    </td>

                                    <td class="px-5 lg:px-7 py-4
                                               text-right whitespace-nowrap">

                                        <span class="font-bold text-marine">
                                            ₱<?= number_format(
                                                (float)$record['price_per_kg'],
                                                2
                                            ) ?>
                                        </span>

                                    </td>

                                </tr>

                            <?php endforeach; ?>

                        <?php endif; ?>

                    </tbody>

                </table>

            </div>

            <div class="px-5 lg:px-7 py-4
                        bg-slate-50/60 border-t
                        border-slate-100">

                <p class="text-xs text-slate-400">
                    Showing up to 8 recent observations.
                </p>

            </div>

        </section>

    </main>

</div>

<script>
function toggleSidebar() {
    const sidebar = document.getElementById('sidebar');
    const overlay = document.getElementById('sidebarOverlay');

    if (!sidebar || !overlay) {
        return;
    }

    sidebar.classList.toggle('-translate-x-full');
    overlay.classList.toggle('hidden');
}

if (typeof lucide !== 'undefined') {
    lucide.createIcons();
}


const chartLabels = <?= json_encode(
    $chartLabels,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
) ?>;

const chartPrices = <?= json_encode($chartPrices) ?>;

const speciesLabels = <?= json_encode(
    array_column($speciesAnalytics, 'common_name'),
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
) ?>;

const speciesPrices = <?= json_encode(
    array_map('floatval', array_column($speciesAnalytics, 'avg_price'))
) ?>;

const marketLabels = <?= json_encode(
    array_column($marketAnalytics, 'market_name'),
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
) ?>;

const marketPrices = <?= json_encode(
    array_map('floatval', array_column($marketAnalytics, 'avg_price'))
) ?>;

const currency = value => '₱' + Number(value).toLocaleString(
    'en-PH',
    {minimumFractionDigits: 2, maximumFractionDigits: 2}
);

// Common chart configuration
Chart.defaults.font.family = 'Inter';
Chart.defaults.color = '#64748B';

function createPriceChart(id, type, labels, values, label) {
    const canvas = document.getElementById(id);

    if (!canvas) return;

    new Chart(canvas, {
        type: type,

        data: {
            labels: labels,
            datasets: [{
                label: label,
                data: values,
                backgroundColor: type === 'line'
                    ? 'rgba(46,196,182,0.12)'
                    : 'rgba(8,126,139,0.75)',
                borderColor: '#087E8B',
                borderWidth: type === 'line' ? 2.5 : 1,
                fill: type === 'line',
                tension: 0.35,
                pointRadius: type === 'line' ? 3 : 0,
                borderRadius: type === 'bar' ? 6 : 0
            }]
        },

        options: {
            responsive: true,
            maintainAspectRatio: false,

            plugins: {
                legend: {
                    display: false
                },

                tooltip: {
                    callbacks: {
                        label: context => currency(context.parsed.y) + '/kg'
                    }
                }
            },

            scales: {
                x: {
                    grid: {display: false}
                },

                y: {
                    beginAtZero: true,
                    ticks: {
                        callback: value => currency(value)
                    }
                }
            }
        }
    });
}

// Daily price trend
createPriceChart(
    'priceChart',
    'line',
    chartLabels,
    chartPrices,
    'Daily Average Price'
);

// Species comparison
createPriceChart(
    'speciesChart',
    'bar',
    speciesLabels,
    speciesPrices,
    'Average Species Price'
);

// Market comparison
createPriceChart(
    'marketChart',
    'bar',
    marketLabels,
    marketPrices,
    'Average Market Price'
);

</script>

</body>
</html>
