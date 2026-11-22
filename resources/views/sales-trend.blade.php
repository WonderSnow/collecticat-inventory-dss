@extends('layouts.app')

@section('content')

<style>
.chart-toggle-btn {
    padding: 8px 14px;
    border-radius: 8px;
    font-weight: 600;
    transition: 0.3s;
}

/* ✅ Back to Inventory Button Styles */
.back-btn {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 6px 12px;
    border-radius: 6px;
    font-size: 14px;
    font-weight: 600;
    text-decoration: none;
    margin-bottom: 16px;
    transition: 0.2s;
}

html[data-theme="dark"] .back-btn {
    background: #1f2937;
    color: #e5e7eb;
    border: 1px solid #374151;
}

html[data-theme="dark"] .back-btn:hover {
    background: #374151;
    color: #ffffff;
}

html[data-theme="light"] .back-btn {
    background: #f3f4f6;
    color: #111827;
    border: 1px solid #d1d5db;
}

html[data-theme="light"] .back-btn:hover {
    background: #e5e7eb;
}

/* DARK MODE */
html[data-theme="dark"] .chart-toggle-btn {
    background: #1f2937;
    color: #e5e7eb;
    border: 1px solid #374151;
}

/* LIGHT MODE */
html[data-theme="light"] .chart-toggle-btn {
    background: #111827;
    color: #ffffff;
    border: 1px solid #111827;
}

.chart-box {
    padding: 16px;
    border-radius: 12px;
    display: flex;
    flex-direction: column;
    gap: 16px;
    width: 100%;
}

.form-control.form-select {
    height: 38px;
    font-size: 14px;
}

/* ✅ Stockout Theme Support */
.stockout-box {
    margin-top: 15px;
    padding: 12px;
    border-radius: 8px;
}

html[data-theme="dark"] .stockout-box {
    background: #020617;
    color: #e5e7eb;
    border: 1px solid #334155;
}

html[data-theme="light"] .stockout-box {
    background: #ffffff;
    color: #111827;
    border: 1px solid #d1d5db;
}
</style>

<div class="px-8 py-6">

    <!-- ✅ Back to Inventory Button -->
    <a href="{{ url('/admin/resources/dsses') }}" class="back-btn">
        &larr; Back to Inventory
    </a>

    <h1 class="text-2xl font-bold mb-4">
        {{ $product->name }} Demand Frequency
    </h1>

    <div class="chart-box">
        <div class="mb-4 flex gap-2">
            <select id="trendType" class="form-control form-select">
                <option value="day">Daily</option>
                <option value="week">Weekly</option>
                <option value="month">Monthly</option>
                <option value="year">Yearly</option>
            </select>
        </div>

        <div class="stockout-box">
            <h2 class="text-lg font-bold mb-2">Product's Sale Summary</h2>
            <p id="productPrice" class="font-semibold"></p>
            <p id="totalSales"></p>
            <p id="totalRevenue" class="font-semibold text-green-400"></p>
            <p id="revenueRate" class="font-semibold text-green-400"></p> <!-- ✅ Added Revenue Rate -->
            <p id="totalStocks"></p>
            <p id="salesRate"></p>
        </div>

        <!-- Month selector ABOVE chart -->
        <select id="monthSelector" class="form-control form-select" style="display:none;"></select>

        <!-- ✅ Fixed responsive wrapper container for the chart -->
        <div style="position: relative; width: 100%; height: 380px;">
            <canvas id="chart"></canvas>
        </div>

        <button id="toggleChart" class="chart-toggle-btn" style="width: fit-content;">
            Switch to Bar Graph
        </button>
    </div>

</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js"></script>

<script>
let chart;
let chartType = 'line'; // default
let selectedMonth = null;

function isDarkMode() {
    return document.documentElement.getAttribute('data-theme') === 'dark';
}

function getTheme() {
    return isDarkMode()
        ? { text: "#e5e7eb", grid: "#334155" }
        : { text: "#111827", grid: "#e5e7eb" };
}

function parseFlexibleDate(str) {
    if (!str) return new Date(NaN);
    const trimmed = String(str).trim();

    // Handle YYYY-MM-DD cleanly in local time to avoid UTC off-by-one shifts
    const isoMatch = /^(\d{4})-(\d{1,2})-(\d{1,2})$/.exec(trimmed);
    if (isoMatch) {
        return new Date(Number(isoMatch[1]), Number(isoMatch[2]) - 1, Number(isoMatch[3]));
    }

    // Handle MM/DD/YYYY cleanly in local time
    const slashMatch = /^(\d{1,2})\/(\d{1,2})\/(\d{4})$/.exec(trimmed);
    if (slashMatch) {
        return new Date(Number(slashMatch[3]), Number(slashMatch[1]) - 1, Number(slashMatch[2]));
    }

    return new Date(trimmed);
}

function pad2(num) {
    return String(num).padStart(2, '0');
}

function formatShortMonth(dateObj) {
    const months = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    return months[dateObj.getMonth()];
}

function formatWeekRangeLabel(startDate, endDate) {
    const startDay = pad2(startDate.getDate());
    const endDay = pad2(endDate.getDate());

    const sameMonthAndYear =
        startDate.getFullYear() === endDate.getFullYear() &&
        startDate.getMonth() === endDate.getMonth();

    if (sameMonthAndYear) {
        return `${startDay}-${endDay}`;
    }

    // Cross-month format: e.g., 28-Dec.01
    return `${startDay}-${formatShortMonth(endDate)}.${endDay}`;
}

/* ===== PROCESSING FUNCTIONS ===== */
function processDailyData(labels, sales, revenue = []) {
    let startIndex = 0;
    for (let i = 0; i < sales.length; i++) {
        if (Number(sales[i]) > 0) {
            startIndex = i;
            break;
        }
    }

    let trimmedLabels = labels.slice(startIndex);
    let trimmedSales = sales.slice(startIndex);
    let trimmedRevenue = revenue.length ? revenue.slice(startIndex) : [];

    let newLabels = trimmedLabels.map(l => parseFlexibleDate(l).getDate());

    const latestDate = trimmedLabels.length
        ? new Date(Math.max(...trimmedLabels.map(d => parseFlexibleDate(d).getTime())))
        : new Date();
    const monthYear = `${pad2(latestDate.getMonth() + 1)}-${latestDate.getFullYear()}`;

    return {
        labels: newLabels,
        sales: trimmedSales,
        revenue: trimmedRevenue,
        monthYear,
        startIndex
    };
}

function buildWeeklySeriesForMonth(rawLabels, rawSales, rawRevenue = [], rawStocks = [], monthValue) {
    if (!monthValue) {
        return { labels: [], sales: [], revenue: [], stocks: [] };
    }

    const [year, month] = monthValue.split('-').map(Number);

    // Map any API week entries by week start & end keys so zero-sale weeks are still included
    const apiWeeks = [];
    rawLabels.forEach((label, index) => {
        if (!label.includes(' - ')) return;
        const [startStr, endStr] = label.split(' - ');
        const startDate = parseFlexibleDate(startStr);
        const endDate = parseFlexibleDate(endStr);
        if (isNaN(startDate) || isNaN(endDate)) return;

        apiWeeks.push({
            startDate,
            endDate,
            sale: Number(rawSales[index] ?? 0),
            revenue: Number(rawRevenue[index] ?? 0),
            stock: Number(rawStocks[index] ?? 0)
        });
    });

    // Generate calendar weeks touching the selected month (including carryover first week from prior month)
    const firstOfMonth = new Date(year, month - 1, 1);
    const lastOfMonth = new Date(year, month, 0);

    // Start from the Sunday on or before the 1st of the month
    let cursorStart = new Date(firstOfMonth);
    cursorStart.setDate(firstOfMonth.getDate() - firstOfMonth.getDay());

    const weeks = [];
    while (cursorStart <= lastOfMonth) {
        const weekStart = new Date(cursorStart.getFullYear(), cursorStart.getMonth(), cursorStart.getDate());
        const weekEnd = new Date(weekStart.getFullYear(), weekStart.getMonth(), weekStart.getDate() + 6);

        // Include week if its end date (or start date) falls in the selected month
        const endInMonth = weekEnd.getFullYear() === year && (weekEnd.getMonth() + 1) === month;
        const startInMonth = weekStart.getFullYear() === year && (weekStart.getMonth() + 1) === month;

        if (endInMonth || startInMonth) {
            const matched = apiWeeks.find(w =>
                w.startDate.getFullYear() === weekStart.getFullYear() &&
                w.startDate.getMonth() === weekStart.getMonth() &&
                w.startDate.getDate() === weekStart.getDate()
            ) || apiWeeks.find(w =>
                w.endDate.getFullYear() === weekEnd.getFullYear() &&
                w.endDate.getMonth() === weekEnd.getMonth() &&
                w.endDate.getDate() === weekEnd.getDate()
            );

            weeks.push({
                label: formatWeekRangeLabel(weekStart, weekEnd),
                sale: matched ? matched.sale : 0,
                revenue: matched ? matched.revenue : 0,
                stock: matched ? matched.stock : 0
            });
        }

        cursorStart.setDate(cursorStart.getDate() + 7);
    }

    return {
        labels: weeks.map(w => w.label),
        sales: weeks.map(w => w.sale),
        revenue: weeks.map(w => w.revenue),
        stocks: weeks.map(w => w.stock)
    };
}

/* ===== MONTH SELECTOR ===== */
function populateMonthSelector(labels, mode = 'month') {
    const selector = document.getElementById('monthSelector');
    selector.innerHTML = '';

    if (mode === 'year') {
        const years = getAvailableYears(labels);

        years.forEach(year => {
            const opt = document.createElement('option');
            opt.value = year;
            opt.text = year;
            selector.appendChild(opt);
        });

        if (!selectedMonth && years.length) {
            selectedMonth = String(years[0]);
        }

        selector.value = selectedMonth;
        selector.style.display = 'block';
        return;
    }

    const months = new Set();
    labels.forEach(label => {
        let d;

        if (label.includes(' - ')) {
            const [startStr, endStr] = label.split(' - ');
            const start = parseFlexibleDate(startStr);
            const end = parseFlexibleDate(endStr);

            if (!isNaN(start) && !isNaN(end)) {
                months.add(`${start.getFullYear()}-${start.getMonth() + 1}`);

                if (
                    start.getMonth() !== end.getMonth() ||
                    start.getFullYear() !== end.getFullYear()
                ) {
                    months.add(`${end.getFullYear()}-${end.getMonth() + 1}`);
                }
            }
            return;
        } else {
            d = parseFlexibleDate(label);
        }

        if (!isNaN(d)) {
            months.add(`${d.getFullYear()}-${d.getMonth() + 1}`);
        }
    });

    const sorted = Array.from(months).sort((a, b) => {
        const [yA, mA] = a.split('-').map(Number);
        const [yB, mB] = b.split('-').map(Number);
        return yB * 12 + mB - (yA * 12 + mA);
    });

    sorted.forEach(key => {
        const [y, m] = key.split('-');
        const opt = document.createElement('option');
        opt.value = key;
        opt.text = new Date(y, m - 1).toLocaleString('default', {
            month: 'long',
            year: 'numeric'
        });
        selector.appendChild(opt);
    });

    if (!selectedMonth && sorted.length) {
        selectedMonth = sorted[0];
    }

    selector.value = selectedMonth;
    selector.style.display = 'block';
}

function getLatestMonth(labels) {
    const dates = [];

    labels.forEach(l => {
        if (l.includes(' - ')) {
            const [, endStr] = l.split(' - ');
            const end = parseFlexibleDate(endStr);
            if (!isNaN(end)) dates.push(end);
        } else {
            const d = parseFlexibleDate(l);
            if (!isNaN(d)) dates.push(d);
        }
    });

    if (!dates.length) return null;

    const latest = new Date(Math.max(...dates.map(d => d.getTime())));
    return `${latest.getFullYear()}-${latest.getMonth() + 1}`;
}

function getAvailableYears(labels) {
    const years = new Set();
    labels.forEach(l => {
        const d = parseFlexibleDate(l);
        if (!isNaN(d)) years.add(d.getFullYear());
    });
    return Array.from(years).sort((a, b) => b - a);
}

function filterByMonth(labels, sales, stocks, revenue, monthValue) {
    if (!monthValue) return { labels, sales, stocks, revenue };

    const [year, month] = monthValue.split('-').map(Number);

    let filteredLabels = [];
    let filteredSales = [];
    let filteredStocks = [];
    let filteredRevenue = [];

    labels.forEach((label, index) => {
        let d;

        if (label.includes(' - ')) {
            const [startStr, endStr] = label.split(' - ');
            const start = parseFlexibleDate(startStr);
            const end = parseFlexibleDate(endStr);

            if (isNaN(start) || isNaN(end)) return;

            const startMonthMatch =
                start.getFullYear() === year &&
                (start.getMonth() + 1) === month;

            const endMonthMatch =
                end.getFullYear() === year &&
                (end.getMonth() + 1) === month;

            if (startMonthMatch || endMonthMatch) {
                filteredLabels.push(label);
                filteredSales.push(sales[index]);
                filteredStocks.push(stocks[index] ?? null);
                if (revenue.length) filteredRevenue.push(revenue[index] ?? 0);
            }

            return;
        } else {
            d = parseFlexibleDate(label);
        }

        if (!isNaN(d) &&
            d.getFullYear() === year &&
            (d.getMonth() + 1) === month) {

            filteredLabels.push(label);
            filteredSales.push(sales[index]);
            filteredStocks.push(stocks[index] ?? null);
            if (revenue.length) filteredRevenue.push(revenue[index] ?? 0);
        }
    });

    return {
        labels: filteredLabels,
        sales: filteredSales,
        stocks: filteredStocks,
        revenue: filteredRevenue
    };
}

/* ===== LOAD TREND ===== */
function loadTrend(type, monthValue = null) {
    if (monthValue !== null && (type === 'day' || type === 'week')) {
        selectedMonth = monthValue;
    }

    let url = `/api/product-trend/{{ $product->id }}/${type}`;
    if (monthValue) url += `?month=${monthValue}`;

    fetch(url)
        .then(res => res.json())
        .then(data => {
            if (chart) chart.destroy();
            const theme = getTheme();
            const ctx = document.getElementById('chart').getContext('2d');
            const selector = document.getElementById('monthSelector');

            let productPrice = Number({{ $product->price ?? 0 }});
            document.getElementById('productPrice').innerText =
                `Product Price: ₱${productPrice.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}`;

            const hasAnyRawLabels = Array.isArray(data.labels) && data.labels.length > 0;
            const hasAnyRawSales = Array.isArray(data.sales) && data.sales.some(s => Number(s) > 0);

            // ✅ SAFETY GUARD: Prevent NaN-NaN crashes when data is empty or all zeros
            if (!hasAnyRawLabels || (!hasAnyRawSales && type !== 'week')) {
                document.getElementById('totalSales').innerText = `Total Orders Completed: 0`;
                document.getElementById('totalRevenue').innerText = `Total Revenue: ₱0.00`;
                document.getElementById('revenueRate').innerText = `Revenue Rate: ₱0.00/${type}`;
                document.getElementById('totalStocks').innerText = `Total Stocks Sold: 0`;
                document.getElementById('salesRate').innerText = `Stocks Sold: 0/${type}`;

                chart = new Chart(ctx, {
                    type: chartType,
                    data: {
                        labels: ['No Data Available'],
                        datasets: [{
                            label: 'Completed Order Volume',
                            data: [0],
                            borderColor: '#60a5fa',
                            backgroundColor: chartType === 'bar' ? '#60a5fa' : 'rgba(96,165,250,0.15)',
                            borderWidth: 3
                        }]
                    },
                    options: {
                        responsive: true,
                        maintainAspectRatio: false,
                        scales: {
                            x: {
                                title: { display: true, text: 'Date', color: theme.text, font: { size: 16, weight: 'bold' } },
                                ticks: { color: theme.text },
                                grid: { color: theme.grid }
                            },
                            y: {
                                beginAtZero: true,
                                min: 0,
                                title: { display: true, text: 'Orders', color: theme.text, font: { size: 16, weight: 'bold' } },
                                ticks: { color: theme.text },
                                grid: { color: theme.grid }
                            }
                        }
                    }
                });
                selector.style.display = 'none';
                return;
            }

            if (type === 'year') {
                selectedMonth = null;
                selector.style.display = 'none';
                selector.innerHTML = '';
            }

            let labels = data.labels;
            let sales = data.sales;
            let stocks = data.stocks || [];
            let revenue = data.revenue || [];
            let xAxisTitle = 'Date';

            if (type === 'day') {
                if (!selectedMonth) {
                    selectedMonth = getLatestMonth(data.labels);
                }

                populateMonthSelector(data.labels, 'month');

                const filtered = filterByMonth(labels, sales, stocks, revenue, selectedMonth);

                labels = filtered.labels;
                sales = filtered.sales;
                stocks = filtered.stocks;
                revenue = filtered.revenue;

                const processed = processDailyData(labels, sales, revenue);

                labels = processed.labels;
                sales = processed.sales;
                revenue = processed.revenue;
                stocks = stocks.slice(processed.startIndex);

                xAxisTitle = `Date (${processed.monthYear})`;
            }

            if (type === 'month' && type !== 'year') {
                populateMonthSelector(data.labels, 'year');

                const years = getAvailableYears(data.labels);
                if (!years.length) return;

                selectedMonth = years.includes(Number(selectedMonth))
                    ? selectedMonth
                    : String(years[0]);

                const year = Number(selectedMonth);

                let filteredLabels = [];
                let filteredSales = [];
                let filteredRevenue = [];

                labels.forEach((label, index) => {
                    const d = parseFlexibleDate(label);
                    if (!isNaN(d) && d.getFullYear() === year) {
                        filteredLabels.push(label);
                        filteredSales.push(sales[index]);
                        if (revenue.length) filteredRevenue.push(revenue[index]);
                    }
                });

                labels = filteredLabels;
                sales = filteredSales;
                revenue = filteredRevenue;

                xAxisTitle = `Date (${year})`;
            }

            if (type === 'week') {
                populateMonthSelector(data.labels, 'month');
                selector.style.display = 'block';

                if (!selectedMonth) {
                    selectedMonth = getLatestMonth(data.labels);
                }

                const weeklySeries = buildWeeklySeriesForMonth(
                    data.labels,
                    data.sales,
                    data.revenue || [],
                    data.stocks || [],
                    selectedMonth
                );

                labels = weeklySeries.labels;
                sales = weeklySeries.sales;
                revenue = weeklySeries.revenue;
                stocks = weeklySeries.stocks;

                const [y, m] = selectedMonth.split('-');
                const formattedMonth = new Date(y, m - 1).toLocaleString('default', {
                    month: 'long',
                    year: 'numeric'
                });

                xAxisTitle = `Date (${formattedMonth})`;
            }

            Chart.defaults.font.family = 'Nunito';
            Chart.defaults.color = theme.text;
            Chart.defaults.font.size = 14;

            chart = new Chart(ctx, {
                type: chartType,
                data: {
                    labels: labels,
                    datasets: [{
                        label: 'Completed Order Volume',
                        data: sales,
                        borderColor: '#60a5fa',
                        backgroundColor: chartType === 'bar' ? '#60a5fa' : 'rgba(96,165,250,0.15)',
                        fill: chartType === 'line',
                        pointRadius: chartType === 'line' ? 5 : 0,
                        pointHoverRadius: chartType === 'line' ? 7 : 0,
                        pointBackgroundColor: '#60a5fa',
                        pointBorderColor: '#60a5fa',
                        pointBorderWidth: 2,
                        clip: false,
                        borderWidth: 3,
                        tension: chartType === 'line' ? 0.4 : 0
                    }]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    layout: {
                        padding: { bottom: 10 }
                    },
                    plugins: {
                        tooltip: {
                            callbacks: {
                                title: function(context) {
                                    const index = context[0].dataIndex;
                                    let displayLabel = context[0].chart.data.labels[index];

                                    const selector = document.getElementById('monthSelector');
                                    const selectedValue = selector.value;

                                    if (document.getElementById('trendType').value === 'day' && selectedValue) {
                                        const [year, month] = selectedValue.split('-').map(Number);
                                        const d = new Date(year, month - 1, displayLabel);

                                        if (!isNaN(d)) {
                                            return `Date: ${pad2(d.getMonth() + 1)}/${pad2(d.getDate())}/${d.getFullYear()}`;
                                        }
                                    }

                                    if (document.getElementById('trendType').value === 'week' && selectedValue) {
                                        const [year, month] = selectedValue.split('-').map(Number);
                                        const monthName = new Date(year, month - 1).toLocaleString('default', { month: 'long' });
                                        return `Week (${monthName} ${year}): ${displayLabel}`;
                                    }

                                    return `Period: ${displayLabel}`;
                                },
                                label: function(context) {
                                    return `Orders Confirmed: ${context.raw}`;
                                }
                            }
                        },
                        legend: {
                            labels: { color: theme.text, font: { size: 16, weight: 'bold' } }
                        }
                    },
                    scales: {
                        x: {
                            title: { display: true, text: xAxisTitle, color: theme.text, font: { size: 20, weight: 'bold' } },
                            ticks: { color: theme.text, font: { size: 14 } },
                            grid: { color: theme.grid },
                            min: -0.5
                        },
                        y: {
                            beginAtZero: true,
                            min: 0,
                            title: {
                                display: true,
                                text: 'Orders',
                                color: theme.text,
                                font: { size: 20, weight: 'bold' }
                            },
                            ticks: {
                                color: theme.text,
                                font: { size: 14 }
                            },
                            grid: { color: theme.grid }
                        }
                    }
                }
            });

            let displayedTotalOrders = Number(sales.reduce((a, b) => a + Number(b), 0));
            let displayedTotalStocks = Number(stocks.reduce((a, b) => a + Number(b), 0));
            let totalRevenueAmount = Number(revenue.reduce((a, b) => a + Number(b), 0));

            let countOfDays = sales.length > 0 ? sales.length : 1;

            let rawRate = displayedTotalStocks / countOfDays;
            let formattedRate = Number.isInteger(rawRate) ? rawRate.toLocaleString() : rawRate.toFixed(2);

            let rawRevenueRate = totalRevenueAmount / countOfDays;
            let formattedRevenueRate = rawRevenueRate.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2});

            document.getElementById('totalSales').innerText =
                `Total Orders Completed: ${displayedTotalOrders.toLocaleString()}`;

            document.getElementById('totalRevenue').innerText =
                `Total Revenue: ₱${totalRevenueAmount.toLocaleString(undefined, {minimumFractionDigits: 2, maximumFractionDigits: 2})}`;

            const trendTypeDisplay = document.getElementById('trendType').value;
            document.getElementById('revenueRate').innerText =
                `Revenue Rate: ₱${formattedRevenueRate}/${trendTypeDisplay}`;

            document.getElementById('totalStocks').innerText =
                `Total Stocks Sold: ${displayedTotalStocks.toLocaleString()}`;

            document.getElementById('salesRate').innerText =
                `Stocks Sold: ${formattedRate}/${trendTypeDisplay}`;
        });
}

/* ===== EVENT LISTENERS ===== */
document.getElementById('trendType').addEventListener('change', function () {
    selectedMonth = null;
    loadTrend(this.value);
});

document.getElementById('toggleChart').addEventListener('click', function(){
    chartType = chartType === 'line' ? 'bar' : 'line';
    this.innerText = chartType === 'line' ? 'Switch to Bar Graph' : 'Switch to Line Graph';
    loadTrend(document.getElementById('trendType').value, document.getElementById('monthSelector').value);
});

document.getElementById('monthSelector').addEventListener('change', function() {
    selectedMonth = this.value;
    loadTrend(document.getElementById('trendType').value, selectedMonth);
});

loadTrend('day');

new MutationObserver(() => loadTrend(document.getElementById('trendType').value, document.getElementById('monthSelector').value))
    .observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
</script>
@endsection