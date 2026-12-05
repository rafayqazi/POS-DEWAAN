<?php
require_once '../includes/db.php';
require_once '../includes/functions.php';

requireLogin();
if (!isRole(['Admin', 'Viewer'])) die("Unauthorized Access");

$pageTitle = "Dormant List";
include '../includes/header.php';

$products       = readCSV('products');
$categories     = readCSV('categories');
$sales          = readCSV('sales');
$sale_items     = readCSV('sale_items');
$restocks       = readCSV('restocks');
$dealer_returns = readCSV('dealer_returns');

// Map sales: id => timestamp & formatted date
$sales_map = [];
foreach ($sales as $s) {
    $d = trim($s['sale_date'] ?? '');
    $ts = $d !== '' ? strtotime($d) : 0;
    $sales_map[$s['id']] = [
        'ts' => $ts ?: 0,
        'date' => $d !== '' ? date('Y-m-d', $ts) : ''
    ];
}

// Product map for unit multiplier lookups
$p_map = [];
foreach ($products as $p) {
    $p_map[$p['id']] = $p;
}

// Aggregate log-based stock, last restock, and last sale per product
$log_in = [];
$log_out = [];
$last_restock_ts = [];
$last_restock_date = [];
$last_sale_ts = [];
$last_sale_date = [];
$sale_count = [];

foreach ($restocks as $r) {
    $pid = $r['product_id'];
    if (!isset($p_map[$pid])) continue;
    $ru = !empty($r['unit']) ? $r['unit'] : $p_map[$pid]['unit'];
    $log_in[$pid] = ($log_in[$pid] ?? 0) + (float)$r['quantity'] * getBaseMultiplier($ru, $p_map[$pid]);

    $r_raw = trim($r['date'] ?? '') ?: trim($r['created_at'] ?? '');
    $r_ts = $r_raw !== '' ? strtotime($r_raw) : 0;
    if ($r_ts > ($last_restock_ts[$pid] ?? 0)) {
        $last_restock_ts[$pid] = $r_ts;
        $last_restock_date[$pid] = date('Y-m-d', $r_ts);
    }
}

foreach ($sale_items as $si) {
    $pid = $si['product_id'];
    if (!isset($p_map[$pid]) || !isset($sales_map[$si['sale_id']])) continue;

    $su = !empty($si['unit']) ? $si['unit'] : $p_map[$pid]['unit'];
    $mult = getBaseMultiplier($su, $p_map[$pid]);
    $qty = (float)$si['quantity'] * $mult;
    $ret = (float)($si['returned_qty'] ?? 0) * $mult;
    $net = max(0, $qty - $ret);

    $log_out[$pid] = ($log_out[$pid] ?? 0) + $net;

    if ($net > 0) {
        $sale_count[$pid] = ($sale_count[$pid] ?? 0) + 1;
        $s_info = $sales_map[$si['sale_id']];
        if ($s_info['ts'] > ($last_sale_ts[$pid] ?? 0)) {
            $last_sale_ts[$pid] = $s_info['ts'];
            $last_sale_date[$pid] = $s_info['date'];
        }
    }
}

foreach ($dealer_returns as $dr) {
    $pid = $dr['product_id'];
    if (!isset($p_map[$pid])) continue;
    $dru = !empty($dr['unit']) ? $dr['unit'] : $p_map[$pid]['unit'];
    $log_out[$pid] = ($log_out[$pid] ?? 0) + (float)$dr['quantity'] * getBaseMultiplier($dru, $p_map[$pid]);
}

$now_ts = time();
$today_start = strtotime(date('Y-m-d', $now_ts));

function formatAgoLabel($ts, $prefix = 'Sold') {
    if (!$ts || $ts <= 0) return 'Never Sold';
    $event_day = strtotime(date('Y-m-d', $ts));
    $today_day = strtotime(date('Y-m-d'));
    $days = (int)floor(($today_day - $event_day) / 86400);
    if ($days <= 0) return $prefix . ' Today';
    if ($days === 1) return $prefix . ' Yesterday';
    if ($days < 30) return $prefix . ' ' . $days . ' Days Ago';
    $months = (int)floor($days / 30);
    if ($months < 12) return $prefix . ' ' . $months . ' ' . ($months === 1 ? 'Month' : 'Months') . ' Ago';
    $years = (int)floor($days / 365);
    return $prefix . ' ' . $years . ' ' . ($years === 1 ? 'Year' : 'Years') . ' Ago';
}

$dormant_items = [];
foreach ($products as $p) {
    $pid = $p['id'];
    $stock_base = ($log_in[$pid] ?? 0) - ($log_out[$pid] ?? 0);

    // Base buy price for stock valuation
    $top_mult = getBaseMultiplier($p['unit'] ?? '', $p);
    $buy_base = ($top_mult > 0) ? ((float)($p['avg_buy_price'] ?: $p['buy_price']) / $top_mult) : (float)($p['buy_price'] ?? 0);
    $stock_value = max(0, $stock_base) * $buy_base;

    $l_restock_ts = $last_restock_ts[$pid] ?? (!empty($p['created_at']) ? strtotime($p['created_at']) : 0);
    $l_restock_dt = $last_restock_date[$pid] ?? (!empty($p['created_at']) ? date('Y-m-d', strtotime($p['created_at'])) : '');

    $l_sale_ts = $last_sale_ts[$pid] ?? 0;
    $l_sale_dt = $last_sale_date[$pid] ?? '';

    $days_since_sale = null;
    if ($l_sale_ts > 0) {
        $sale_day = strtotime(date('Y-m-d', $l_sale_ts));
        $days_since_sale = max(0, (int)floor(($today_start - $sale_day) / 86400));
    }

    $days_since_restock = null;
    if ($l_restock_ts > 0) {
        $restock_day = strtotime(date('Y-m-d', $l_restock_ts));
        $days_since_restock = max(0, (int)floor(($today_start - $restock_day) / 86400));
    }

    $dormant_items[] = [
        'id' => $pid,
        'name' => $p['name'] ?? '',
        'category' => $p['category'] ?? 'General',
        'unit' => $p['unit'] ?? '',
        'stock_base' => $stock_base,
        'stock_html' => formatStockHierarchy($stock_base, $p),
        'stock_value' => round($stock_value, 2),
        'last_restock_ts' => $l_restock_ts,
        'last_restock_date' => $l_restock_dt,
        'last_restock_ago' => $l_restock_ts > 0 ? formatAgoLabel($l_restock_ts, 'Restocked') : 'Unknown',
        'last_sale_ts' => $l_sale_ts,
        'last_sale_date' => $l_sale_dt,
        'last_sale_ago' => formatAgoLabel($l_sale_ts, 'Sold'),
        'days_since_sale' => $days_since_sale,
        'days_since_restock' => $days_since_restock,
        'sale_count' => $sale_count[$pid] ?? 0
    ];
}

// Sort: Never Sold first (oldest restock on top), then oldest Last Sale on top -> most recent at bottom
usort($dormant_items, function ($a, $b) {
    $a_never = ($a['last_sale_ts'] <= 0);
    $b_never = ($b['last_sale_ts'] <= 0);
    if ($a_never && !$b_never) return -1;
    if (!$a_never && $b_never) return 1;
    if ($a_never && $b_never) {
        return $a['last_restock_ts'] <=> $b['last_restock_ts'];
    }
    if ($a['last_sale_ts'] !== $b['last_sale_ts']) {
        return $a['last_sale_ts'] <=> $b['last_sale_ts'];
    }
    return strcasecmp($a['name'], $b['name']);
});
?>

<div class="max-w-7xl mx-auto px-2 sm:px-4 space-y-6">
    <!-- Page Header -->
    <div class="flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
        <div>
            <h2 class="text-3xl font-black text-gray-800 tracking-tight flex items-center gap-3">
                <span class="w-11 h-11 rounded-2xl bg-teal-50 text-teal-700 flex items-center justify-center border border-teal-100">
                    <i class="fas fa-hourglass-half text-xl"></i>
                </span>
                Dormant List
            </h2>
            <p class="text-sm text-gray-500 font-medium mt-1">
                Oldest unsold products at the top, fastest-selling products at the bottom
            </p>
        </div>
        <div class="flex items-center gap-3">
            <a href="check_inventory.php" class="px-5 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-xl font-bold text-xs uppercase tracking-wider transition flex items-center gap-2">
                <i class="fas fa-search"></i> Check Inventory
            </a>
            <button type="button" onclick="printDormantReport()" class="px-5 py-2.5 bg-gray-900 hover:bg-black text-white rounded-xl font-bold text-xs uppercase tracking-wider shadow-sm transition flex items-center gap-2">
                <i class="fas fa-print"></i> Print / Save PDF
            </button>
        </div>
    </div>

    <!-- Summary KPI Cards -->
    <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
        <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100 border-l-4 border-teal-600 glass">
            <div class="text-[10px] font-black text-gray-400 uppercase tracking-widest">Showing Products</div>
            <div class="text-3xl font-black text-gray-800 mt-1" id="kpiTotalProducts">0</div>
            <div class="text-[11px] text-gray-400 font-semibold mt-1">Matching current filters</div>
        </div>
        <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100 border-l-4 border-red-500 glass">
            <div class="text-[10px] font-black text-red-400 uppercase tracking-widest">Never Sold</div>
            <div class="text-3xl font-black text-red-600 mt-1" id="kpiNeverSold">0</div>
            <div class="text-[11px] text-gray-400 font-semibold mt-1">Zero sales recorded</div>
        </div>
        <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100 border-l-4 border-amber-500 glass">
            <div class="text-[10px] font-black text-amber-500 uppercase tracking-widest">Dormant (30+ Days)</div>
            <div class="text-3xl font-black text-amber-600 mt-1" id="kpiDormant30">0</div>
            <div class="text-[11px] text-gray-400 font-semibold mt-1">Unsold for 1+ month</div>
        </div>
        <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100 border-l-4 border-purple-500 glass">
            <div class="text-[10px] font-black text-purple-400 uppercase tracking-widest">Stuck Capital (30+ Days)</div>
            <div class="text-3xl font-black text-purple-700 mt-1" id="kpiStuckValue">Rs. 0</div>
            <div class="text-[11px] text-gray-400 font-semibold mt-1">Stock value of slow/never-sold</div>
        </div>
    </div>

    <!-- Filter Bar -->
    <div class="bg-white p-5 rounded-2xl shadow-sm border border-gray-100 glass">
        <div class="grid grid-cols-1 md:grid-cols-12 gap-3 items-end">
            <div class="md:col-span-4">
                <label class="block text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1.5">Search Product</label>
                <div class="relative">
                    <i class="fas fa-search absolute left-3.5 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                    <input type="text" id="dormantSearch" onkeyup="renderDormantTable()" placeholder="Search by name or category..."
                           class="w-full pl-9 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm font-semibold text-gray-700 outline-none focus:border-teal-600">
                </div>
            </div>
            <div class="md:col-span-2">
                <label class="block text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1.5">Category</label>
                <select id="dormantCategory" onchange="renderDormantTable()" class="w-full px-3 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm font-semibold text-gray-700 outline-none focus:border-teal-600">
                    <option value="">All Categories</option>
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= htmlspecialchars($cat['name']) ?>"><?= htmlspecialchars($cat['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="md:col-span-3">
                <label class="block text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1.5">Dormancy Period</label>
                <select id="dormantPeriod" onchange="renderDormantTable()" class="w-full px-3 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm font-semibold text-gray-700 outline-none focus:border-teal-600">
                    <option value="">All Products</option>
                    <option value="never">Never Sold Only</option>
                    <option value="30">30+ Days Unsold (Incl. Never Sold)</option>
                    <option value="15">15+ Days Unsold (Incl. Never Sold)</option>
                    <option value="7">7+ Days Unsold (Incl. Never Sold)</option>
                    <option value="active">Active (&lt; 7 Days)</option>
                </select>
            </div>
            <div class="md:col-span-2">
                <label class="block text-[10px] font-black text-gray-400 uppercase tracking-widest mb-1.5">Stock Status</label>
                <select id="dormantStockFilter" onchange="renderDormantTable()" class="w-full px-3 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-sm font-semibold text-gray-700 outline-none focus:border-teal-600">
                    <option value="">All Stock</option>
                    <option value="in_stock">In Stock Only (&gt; 0)</option>
                    <option value="out_stock">Zero / Negative Stock</option>
                </select>
            </div>
            <div class="md:col-span-1">
                <button type="button" onclick="resetDormantFilters()" class="w-full py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-xl font-black text-xs uppercase tracking-wider transition">
                    Clear
                </button>
            </div>
        </div>
    </div>

    <!-- Dormant Table -->
    <div class="bg-white rounded-2xl shadow-sm border border-gray-100 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse">
                <thead>
                    <tr class="bg-gray-50 text-[10px] uppercase font-black tracking-widest text-gray-400 border-b border-gray-100">
                        <th class="p-4 text-center w-14">#</th>
                        <th class="p-4">Product Details</th>
                        <th class="p-4 text-center">Current Stock</th>
                        <th class="p-4 text-right">Stock Value</th>
                        <th class="p-4">Last Restocked</th>
                        <th class="p-4">Last Sale</th>
                        <th class="p-4 text-center">Status</th>
                    </tr>
                </thead>
                <tbody id="dormantTableBody" class="divide-y divide-gray-50"></tbody>
            </table>
        </div>
        <div id="dormantEmptyState" class="hidden py-16 text-center">
            <div class="w-16 h-16 bg-gray-100 rounded-full flex items-center justify-center mx-auto mb-3">
                <i class="fas fa-box-open text-2xl text-gray-300"></i>
            </div>
            <p class="text-sm font-bold text-gray-400">No products match your filters.</p>
        </div>
    </div>
</div>

<script>
    var dormantData = <?= json_encode(array_values($dormant_items), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;

    function escapeDormantHtml(str) {
        return String(str || '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    function getDormancyStatus(item) {
        if (item.last_sale_ts <= 0) {
            return { label: 'Never Sold', badge: 'bg-red-50 text-red-700 border-red-200', rowAccent: 'bg-red-50/20' };
        }
        if (item.days_since_sale >= 30) {
            return { label: 'Dormant (30+ Days)', badge: 'bg-red-50 text-red-600 border-red-100', rowAccent: '' };
        }
        if (item.days_since_sale >= 15) {
            return { label: 'Slow Moving', badge: 'bg-amber-50 text-amber-700 border-amber-200', rowAccent: '' };
        }
        if (item.days_since_sale >= 7) {
            return { label: 'Moderate', badge: 'bg-blue-50 text-blue-600 border-blue-100', rowAccent: '' };
        }
        return { label: 'Active / Fast', badge: 'bg-emerald-50 text-emerald-700 border-emerald-200', rowAccent: '' };
    }

    function getFilteredDormantItems() {
        var q = (document.getElementById('dormantSearch').value || '').toLowerCase().trim();
        var cat = document.getElementById('dormantCategory').value;
        var period = document.getElementById('dormantPeriod').value;
        var stockF = document.getElementById('dormantStockFilter').value;

        return dormantData.filter(function (item) {
            if (q && item.name.toLowerCase().indexOf(q) === -1 && item.category.toLowerCase().indexOf(q) === -1) {
                return false;
            }
            if (cat && item.category !== cat) {
                return false;
            }
            if (period === 'never' && item.last_sale_ts > 0) {
                return false;
            }
            if (period === '30' && item.last_sale_ts > 0 && item.days_since_sale < 30) {
                return false;
            }
            if (period === '15' && item.last_sale_ts > 0 && item.days_since_sale < 15) {
                return false;
            }
            if (period === '7' && item.last_sale_ts > 0 && item.days_since_sale < 7) {
                return false;
            }
            if (period === 'active' && (item.last_sale_ts <= 0 || item.days_since_sale >= 7)) {
                return false;
            }
            if (stockF === 'in_stock' && item.stock_base <= 0) {
                return false;
            }
            if (stockF === 'out_stock' && item.stock_base > 0) {
                return false;
            }
            return true;
        });
    }

    function renderDormantTable() {
        var filtered = getFilteredDormantItems();
        var tbody = document.getElementById('dormantTableBody');
        var empty = document.getElementById('dormantEmptyState');

        var neverCount = 0;
        var dormant30Count = 0;
        var stuckValue = 0;
        var html = '';

        filtered.forEach(function (item, idx) {
            var isNever = item.last_sale_ts <= 0;
            var isDormant30 = !isNever && item.days_since_sale >= 30;
            if (isNever) neverCount++;
            if (isDormant30) dormant30Count++;
            if (isNever || isDormant30) stuckValue += (parseFloat(item.stock_value) || 0);

            var st = getDormancyStatus(item);
            var saleTimeBadge = isNever
                ? '<span class="px-2.5 py-1 rounded-full text-xs font-black bg-red-50 text-red-600 border border-red-100">Never Sold</span>'
                : '<span class="px-2.5 py-1 rounded-full text-xs font-black ' + st.badge + ' border">' + escapeDormantHtml(item.last_sale_ago) + '</span>';

            var stockBadgeClass = item.stock_base <= 0 ? 'bg-red-50 text-red-600' : 'bg-teal-50 text-teal-700';

            html += '<tr class="hover:bg-gray-50/80 transition ' + st.rowAccent + '">' +
                '<td class="p-4 text-center text-xs font-mono font-bold text-gray-400">' + (idx + 1) + '</td>' +
                '<td class="p-4">' +
                    '<div class="font-bold text-gray-800 text-sm">' + escapeDormantHtml(item.name) + '</div>' +
                    '<div class="text-[10px] font-bold uppercase tracking-wider text-gray-400 mt-0.5">' + escapeDormantHtml(item.category) + ' • ' + escapeDormantHtml(item.unit) + ' • ' + item.sale_count + ' sales</div>' +
                '</td>' +
                '<td class="p-4 text-center"><span class="px-3 py-1 rounded-full text-xs font-bold ' + stockBadgeClass + '">' + item.stock_html + '</span></td>' +
                '<td class="p-4 text-right font-bold text-gray-700 text-sm">Rs. ' + Math.round(item.stock_value).toLocaleString() + '</td>' +
                '<td class="p-4">' +
                    '<div class="text-xs font-bold text-gray-700">' + escapeDormantHtml(item.last_restock_ago) + '</div>' +
                    '<div class="text-[10px] text-gray-400 font-mono">' + escapeDormantHtml(item.last_restock_date || '-') + '</div>' +
                '</td>' +
                '<td class="p-4">' +
                    '<div>' + saleTimeBadge + '</div>' +
                    '<div class="text-[10px] text-gray-400 font-mono mt-1">' + (item.last_sale_date ? escapeDormantHtml(item.last_sale_date) : 'No sale recorded') + '</div>' +
                '</td>' +
                '<td class="p-4 text-center">' +
                    '<span class="px-2.5 py-1 rounded-lg text-[11px] font-black border ' + st.badge + '">' + st.label + '</span>' +
                '</td>' +
            '</tr>';
        });

        tbody.innerHTML = html;
        empty.classList.toggle('hidden', filtered.length > 0);

        document.getElementById('kpiTotalProducts').innerText = filtered.length.toLocaleString();
        document.getElementById('kpiNeverSold').innerText = neverCount.toLocaleString();
        document.getElementById('kpiDormant30').innerText = dormant30Count.toLocaleString();
        document.getElementById('kpiStuckValue').innerText = 'Rs. ' + Math.round(stuckValue).toLocaleString();
    }

    function resetDormantFilters() {
        document.getElementById('dormantSearch').value = '';
        document.getElementById('dormantCategory').value = '';
        document.getElementById('dormantPeriod').value = '';
        document.getElementById('dormantStockFilter').value = '';
        renderDormantTable();
    }

    function printDormantReport() {
        var filtered = getFilteredDormantItems();
        var win = window.open('', '_blank');
        var rowsHtml = '';
        filtered.forEach(function (item, idx) {
            var st = getDormancyStatus(item);
            rowsHtml += '<tr>' +
                '<td>' + (idx + 1) + '</td>' +
                '<td><strong>' + escapeDormantHtml(item.name) + '</strong><br><small style="color:#666;">' + escapeDormantHtml(item.category) + '</small></td>' +
                '<td>' + item.stock_html + '</td>' +
                '<td style="text-align:right;">Rs. ' + Math.round(item.stock_value).toLocaleString() + '</td>' +
                '<td>' + escapeDormantHtml(item.last_restock_ago) + '<br><small style="color:#666;">' + escapeDormantHtml(item.last_restock_date || '-') + '</small></td>' +
                '<td><strong>' + escapeDormantHtml(item.last_sale_ago) + '</strong><br><small style="color:#666;">' + escapeDormantHtml(item.last_sale_date || 'No sale') + '</small></td>' +
                '<td>' + st.label + '</td>' +
            '</tr>';
        });

        win.document.write('<html><head><title>Dormant List Report</title>');
        win.document.write('<style>body{font-family:Arial,sans-serif;padding:24px;color:#111;} h2{margin:0 0 4px;} .sub{color:#666;font-size:12px;margin-bottom:16px;} table{width:100%;border-collapse:collapse;font-size:12px;} th,td{border:1px solid #e5e7eb;padding:8px;text-align:left;vertical-align:top;} th{background:#f9fafb;font-size:10px;text-transform:uppercase;}</style>');
        win.document.write('</head><body>');
        win.document.write('<h2>Dormant Inventory List</h2>');
        win.document.write('<div class="sub">Generated: ' + new Date().toLocaleString() + ' | Total Items: ' + filtered.length + '</div>');
        win.document.write('<table><thead><tr><th>#</th><th>Product</th><th>Stock</th><th>Value</th><th>Last Restocked</th><th>Last Sale</th><th>Status</th></tr></thead><tbody>' + rowsHtml + '</tbody></table>');
        win.document.write('<div style="margin-top:40px; border-top:1px solid #eee; padding-top:15px; text-align:center; font-size:9px; color:#aaa;"><p style="margin:0; font-weight:bold; color:#888;">Software Developed by Abdul Rafay</p><p style="margin:4px 0 0;">WhatsApp: 03000358189 / 03710273699</p></div>');
        win.document.write('</body></html>');
        win.document.close();
        setTimeout(function () { win.print(); win.close(); }, 400);
    }

    renderDormantTable();
</script>

<?php include '../includes/footer.php'; echo '</main></div></body></html>'; ?>
