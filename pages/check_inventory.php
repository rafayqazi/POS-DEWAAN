<?php
require_once '../includes/db.php';
require_once '../includes/functions.php';

requireLogin();

$pageTitle = "Check Inventory Movements";
include '../includes/header.php';

// Prepare Data
$products = readCSV('products');
usort($products, function($a, $b) { return strcasecmp($a['name'], $b['name']); });

$categories = readCSV('categories');
usort($categories, function($a, $b) { return strcasecmp($a['name'], $b['name']); });

$restocks = readCSV('restocks');
$sales = readCSV('sales');
$sale_items = readCSV('sale_items');
$dealer_returns = readCSV('dealer_returns');
$units = readCSV('units');

// Map sales to dates for easier lookup
$sales_date_map = [];
foreach ($sales as $s) {
    if (isset($s['id'])) {
        $sales_date_map[$s['id']] = substr($s['sale_date'], 0, 10);
    }
}

// Map products for easy access
$product_map = [];
foreach ($products as $p) {
    $product_map[$p['id']] = $p;
}

// Stats variables
$total_in = 0;
$total_out = 0;
$near_expiry_count = 0;
$total_stock_value = 0;

$today = date('Y-m-d');
$next_30_days = date('Y-m-d', strtotime('+30 days'));

// Current date for default filters (Lifetime = no date restriction)
$default_from = '';
$default_to = '';
?>

<div class="mb-6 bg-white p-6 rounded-[2rem] shadow-sm border border-gray-100 flex flex-col md:flex-row justify-between items-end gap-4 glass no-print">
    <div class="flex flex-wrap items-end gap-3 flex-1">
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">Quick Range</label>
            <select id="invQuickRange" onchange="setQuickRange()" class="p-3 bg-gray-50 border border-gray-100 rounded-xl text-xs font-bold focus:ring-2 focus:ring-teal-500 outline-none w-40 shadow-sm">
                <option value="custom">Custom Range</option>
                <option value="today">Today</option>
                <option value="yesterday">Yesterday</option>
                <option value="week">Last 7 Days</option>
                <option value="30_days">Last 30 Days</option>
                <option value="month">This Month</option>
                <option value="last_month">Last Month</option>
                <option value="year">This Year</option>
                <option value="lifetime" selected>Lifetime</option>
            </select>
        </div>
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">Date From</label>
            <input type="date" id="invDateFrom" value="<?= $default_from ?>" onchange="document.getElementById('invQuickRange').value = 'custom'; renderInventory()" class="p-3 bg-gray-50 border border-gray-100 rounded-xl text-xs font-bold focus:ring-2 focus:ring-teal-500 outline-none w-40 shadow-sm">
        </div>
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">Date To</label>
            <input type="date" id="invDateTo" value="<?= $default_to ?>" onchange="document.getElementById('invQuickRange').value = 'custom'; renderInventory()" class="p-3 bg-gray-50 border border-gray-100 rounded-xl text-xs font-bold focus:ring-2 focus:ring-teal-500 outline-none w-40 shadow-sm">
        </div>
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">Category</label>
            <select id="invCategory" onchange="renderInventory()" class="p-3 bg-gray-50 border border-gray-100 rounded-xl text-xs font-bold focus:ring-2 focus:ring-teal-500 outline-none w-40 shadow-sm">
                <option value="">All Categories</option>
                <?php foreach ($categories as $cat): ?>
                    <option value="<?= htmlspecialchars($cat['name']) ?>"><?= htmlspecialchars($cat['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">Expiry Status</label>
            <select id="invExpiry" onchange="renderInventory()" class="p-3 bg-gray-50 border border-gray-100 rounded-xl text-xs font-bold focus:ring-2 focus:ring-teal-500 outline-none w-40 shadow-sm">
                <option value="all">All Items</option>
                <option value="near">Near Expiry (30 Days)</option>
                <option value="expired">Already Expired</option>
            </select>
        </div>
        <div class="flex flex-col flex-1 min-w-[200px]">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">Search Product</label>
            <div class="relative">
                <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                    <i class="fas fa-search"></i>
                </span>
                <input type="text" id="invSearch" oninput="renderInventory()" placeholder="Search by name..." class="w-full pl-10 pr-4 py-3 bg-gray-50 border border-gray-100 rounded-xl text-xs font-bold focus:ring-2 focus:ring-teal-500 outline-none shadow-sm">
            </div>
        </div>
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">&nbsp;</label>
            <button onclick="resetFilters()" class="p-3 bg-gray-100 text-gray-500 rounded-xl text-xs font-bold hover:bg-gray-200 transition shadow-sm h-[44px]">
                RESET
            </button>
        </div>
    </div>
    
    <div class="flex gap-2">
        <button onclick="syncAllStockToDB()" id="syncStockBtn" class="bg-red-600 text-white px-6 py-3 rounded-xl hover:bg-red-700 shadow-lg font-bold text-xs h-[46px] flex items-center transition active:scale-95" title="DB stock ko transaction logs se sync karo (negative bhi)">
            <i class="fas fa-database mr-2"></i> Sync Stock to DB
        </button>
        <button onclick="printInventoryReport()" class="bg-gray-800 text-white px-6 py-3 rounded-xl hover:bg-black shadow-lg font-bold text-xs h-[46px] flex items-center transition active:scale-95">
            <i class="fas fa-print mr-2"></i> Print / Save PDF
        </button>
    </div>
</div>

<!-- Summary Cards -->
<div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5 gap-6 mb-8">
    <div class="bg-white p-6 rounded-3xl shadow-sm border border-gray-100 border-l-4 border-blue-500 glass">
        <h3 class="text-gray-400 font-bold uppercase text-[10px] tracking-widest">Stock IN (ITEMS)</h3>
        <p id="statIn" class="text-3xl font-black text-blue-600 tracking-tighter mt-1">0</p>
        <div class="mt-4 text-[9px] text-gray-400 font-bold uppercase tracking-wider">Total Units Added</div>
    </div>
    <div class="bg-white p-6 rounded-3xl shadow-sm border border-gray-100 border-l-4 border-orange-500 glass">
        <h3 class="text-gray-400 font-bold uppercase text-[10px] tracking-widest">Stock OUT (ITEMS)</h3>
        <p id="statOut" class="text-3xl font-black text-orange-600 tracking-tighter mt-1">0</p>
        <div class="mt-4 text-[9px] text-gray-400 font-bold uppercase tracking-wider">Total Units Sold</div>
    </div>
    <div class="bg-white p-6 rounded-3xl shadow-sm border border-gray-100 border-l-4 border-teal-500 glass">
        <h3 class="text-gray-400 font-bold uppercase text-[10px] tracking-widest">Total Inventory Value</h3>
        <p id="statValue" class="text-3xl font-black text-teal-600 tracking-tighter mt-1">Rs. 0</p>
        <div class="mt-4 text-[9px] text-gray-400 font-bold uppercase tracking-wider">Based on Current Stock</div>
    </div>
    <div class="bg-white p-6 rounded-3xl shadow-sm border border-gray-100 border-l-4 border-red-500 glass">
        <h3 class="text-gray-400 font-bold uppercase text-[10px] tracking-widest">Expiry Alerts</h3>
        <p id="statExpiry" class="text-3xl font-black text-red-600 tracking-tighter mt-1">0</p>
        <div class="mt-4 text-[9px] text-gray-400 font-bold uppercase tracking-wider">Items Near or Expired</div>
    </div>
    <div class="bg-white p-6 rounded-3xl shadow-sm border border-gray-100 border-l-4 border-purple-500 glass">
        <h3 class="text-gray-400 font-bold uppercase text-[10px] tracking-widest">Total Stock items</h3>
        <p id="statTotalStock" class="text-3xl font-black text-purple-600 tracking-tighter mt-1">0</p>
        <div class="mt-4 text-[9px] text-gray-400 font-bold uppercase tracking-wider">Total Units in Hand</div>
    </div>
</div>

<!-- Main Inventory Table -->
<div class="bg-white rounded-[2rem] shadow-sm border border-gray-100 overflow-hidden glass mb-8">
    <div class="overflow-x-auto">
        <table class="w-full text-left">
            <thead class="bg-gray-50 text-[10px] font-bold text-gray-400 uppercase tracking-[0.2em] border-b border-gray-100">
                <tr>
                    <th class="p-6">Product Details</th>
                    <th class="p-6 text-center">Date</th>
                    <th class="p-6 text-center">Buy Price</th>
                    <th class="p-6 text-center text-blue-600">IN (+)</th>
                    <th class="p-6 text-center text-orange-600">OUT (-)</th>
                    <th class="p-6 text-center font-black text-teal-600">Final Stock <span class="block font-bold text-[8px] tracking-widest text-teal-400/80 normal-case mt-1">Period IN − OUT (Log-Based)</span></th>
                    <th class="p-6 text-center">Expiry</th>
                    <th class="p-6 text-center">Actions</th>
                </tr>
            </thead>
            <tbody id="inventoryBody" class="divide-y divide-gray-50 text-sm">
                <!-- JS Populated -->
            </tbody>
        </table>
    </div>
</div>

<script>
var products = <?= json_encode($products) ?>;
var restocks = <?= json_encode($restocks) ?>;
var sales = <?= json_encode($sales_date_map) ?>;
<?php
$_customers_list = readCSV('customers');
$_cmap = [];
$_cFullMap = [];
foreach($_customers_list as $_c) {
    $_cmap[$_c['id']] = $_c['name'];
    $_cFullMap[$_c['id']] = $_c;
}
$_rawSales = readCSV('sales');
$_salesFull = [];
foreach($_rawSales as $_s) {
    $_cid = $_s['customer_id'] ?? '';
    $_s['customer_name'] = !empty($_cid) ? ($_cmap[$_cid] ?? 'Walk-In') : 'Walk-In';
    $_s['customer_phone'] = !empty($_cid) ? ($_cFullMap[$_cid]['phone'] ?? '') : '';
    $_s['customer_address'] = !empty($_cid) ? ($_cFullMap[$_cid]['address'] ?? '') : '';
    $_salesFull[$_s['id']] = $_s;
}

$_returns_list = readCSV('returns');
$_return_items_list = readCSV('return_items');
$_returns_map = [];
foreach ($_returns_list as $_r) {
    $_returns_map[$_r['id']] = $_r;
}
$_returns_by_sale_product = [];
foreach ($_return_items_list as $_ri) {
    $_rid = $_ri['return_id'] ?? '';
    $_r = $_returns_map[$_rid] ?? null;
    if ($_r) {
        $_cid = $_r['customer_id'] ?? '';
        $_cinfo = $_cFullMap[$_cid] ?? null;
        $_cname = $_cinfo['name'] ?? ($_cmap[$_cid] ?? 'Walk-In Customer');
        $_cphone = $_cinfo['phone'] ?? '';
        $_caddress = $_cinfo['address'] ?? '';

        $_itemReturn = [
            'return_id' => $_r['id'],
            'sale_id' => $_r['sale_id'] ?? '',
            'product_id' => $_ri['product_id'] ?? '',
            'quantity' => (float)($_ri['quantity'] ?? 0),
            'price_per_unit' => (float)($_ri['price_per_unit'] ?? 0),
            'total_price' => (float)($_ri['total_price'] ?? 0),
            'date' => $_r['date'] ?? '',
            'created_at' => $_r['created_at'] ?? '',
            'remarks' => $_r['remarks'] ?? '',
            'customer_id' => $_cid,
            'customer_name' => $_cname,
            'customer_phone' => $_cphone,
            'customer_address' => $_caddress
        ];

        $_key = ($_r['sale_id'] ?? '') . '_' . ($_ri['product_id'] ?? '');
        $_returns_by_sale_product[$_key][] = $_itemReturn;
    }
}
?>
var salesFull = <?= json_encode($_salesFull) ?>;
var saleItems = <?= json_encode($sale_items) ?>;
var dealerReturns = <?= json_encode($dealer_returns) ?>;
var returnsLookup = <?= json_encode($_returns_by_sale_product) ?>;
var availableUnits = <?= json_encode($units) ?>;

function getUnitHierarchyJS(unitName) {
    if (!unitName) return [];
    let startNode = availableUnits.find(u => u.name.toLowerCase() === unitName.toLowerCase());
    if (!startNode) return [];
    let root = startNode;
    while(root.parent_id != 0) {
        let parent = availableUnits.find(u => u.id == root.parent_id);
        if(!parent) break;
        root = parent;
    }
    let chain = [];
    let current = root;
    while(current) {
        chain.push(current);
        let next = availableUnits.find(u => parseInt(u.parent_id) === parseInt(current.id));
        if(!next) break;
        current = next;
    }
    return chain;
}

function getBaseMultiplierForProductJS(unitName, p) {
    const chain = getUnitHierarchyJS(p.unit);
    let targetIdx = chain.findIndex(u => u.name.toLowerCase() === unitName.toLowerCase());
    if (targetIdx === -1) return 1;
    const f2 = parseFloat(p.factor_level2 || 1) || 1;
    const f3 = parseFloat(p.factor_level3 || 1) || 1;
    if (targetIdx === 0) {
        if (chain.length > 2) return f2 * f3;
        if (chain.length > 1) return f2;
    } else if (targetIdx === 1) {
        if (chain.length > 2) return f3;
    }
    return 1;
}

function formatPlainQty(qty) {
    qty = parseFloat(qty) || 0;
    if (Math.abs(qty - Math.round(qty)) < 0.0001) return String(Math.round(qty));
    return String(Math.round(qty * 100) / 100);
}

function qtyToBase(qty, unitName, p) {
    const unit = (unitName && String(unitName).trim() !== '') ? unitName : (p.unit || '');
    return (parseFloat(qty) || 0) * getBaseMultiplierForProductJS(unit, p);
}

function formatStockHierarchyJS(qty, p) {
    qty = parseFloat(qty) || 0;
    const unitName = p.unit || 'Units';
    if (qty === 0) return `0 ${unitName}`;
    const sign = qty < 0 ? '-' : '';
    qty = Math.abs(qty);

    const chain = getUnitHierarchyJS(unitName);
    if (chain.length <= 1) return `${sign}<b>${formatPlainQty(qty)}</b> <span class="text-[9px] uppercase opacity-70">${unitName}</span>`;

    let remaining = qty;
    let parts = [];
    let factors = [];
    
    chain.forEach((u, i) => {
        let mult = getBaseMultiplierForProductJS(u.name, p);
        
        // 1. Hierarchical breakdown
        let count = Math.floor(remaining / mult);
        if (count > 0) {
            parts.push(`<b>${count}</b> <span class="text-[9px] uppercase opacity-70">${u.name}</span>`);
            remaining = remaining % mult;
        }

        // 2. Build factors for clarity (requested by user)
        if (i === 0 && chain.length > 1) {
            const f2 = parseFloat(p.factor_level2 || 1) || 1;
            factors.push(`1 ${u.name} = ${f2} ${chain[1].name}`);
        }
        if (i === 1 && chain.length > 2) {
            const f3 = parseFloat(p.factor_level3 || 1) || 1;
            factors.push(`1 ${u.name} = ${f3} ${chain[2].name}`);
        }
    });

    let display = parts.length === 0 ? `0 ${unitName}` : parts.join(', ');
    
    // Absolute total in base unit
    const baseUnit = chain[chain.length - 1].name;
    display += ` <span class="text-[9px] text-teal-600 font-bold ml-1 tracking-tight italic">[Total: ${sign}${formatPlainQty(qty)} ${baseUnit}]</span>`;
    display = sign + display;
    
    // Factor descriptions
    if (factors.length > 0) {
        display += ` <div class="text-[7px] text-gray-400 font-medium leading-none mt-0.5 opacity-80">Factors: ${factors.join(' | ')}</div>`;
    }
    
    return display;
}

function restockDateYMD(r) {
    const d = (r.date || '').toString().substring(0, 10);
    if (d) return d;
    return (r.created_at || '').toString().substring(0, 10);
}

function restockMatchesProduct(r, p) {
    if (!r || !p) return false;
    const rid = (r.product_id !== undefined && r.product_id !== null) ? String(r.product_id).trim() : '';
    if (rid !== '') return rid == String(p.id);
    const rn = (r.product_name || '').trim().toLowerCase();
    const pn = (p.name || '').trim().toLowerCase();
    return rn !== '' && pn !== '' && rn === pn;
}

function getProductRestocks(p) {
    return restocks.filter(r => restockMatchesProduct(r, p));
}

function restockQtyBase(r, p) {
    return qtyToBase(r.quantity, r.unit, p);
}

function sortRestocksAsc(list) {
    return list.slice().sort((a, b) => {
        const da = restockDateYMD(a);
        const db = restockDateYMD(b);
        if (da !== db) return da.localeCompare(db);
        return (parseInt(a.id) || 0) - (parseInt(b.id) || 0);
    });
}

function isOpeningRestock(r, p, sortedAsc) {
    const remarks = (r.remarks || '').toLowerCase();
    if (remarks.includes('initial') || remarks.includes('opening')) return true;
    if (!sortedAsc || !sortedAsc.length) return false;
    return String(sortedAsc[0].id) === String(r.id);
}

function renderInventory() {
    const from = document.getElementById('invDateFrom').value;
    const to = document.getElementById('invDateTo').value;
    const cat = document.getElementById('invCategory').value;
    const search = document.getElementById('invSearch').value.toLowerCase();
    const expiryFilter = document.getElementById('invExpiry').value;

    let html = '';
    let totalInUnits = 0;
    let totalOutUnits = 0;
    let totalStockValueAmount = 0;
    let totalExpiryAlerts = 0;
    let totalCurrentStockTotal = 0;

    const today = new Date();
    today.setHours(0,0,0,0);
    const next30 = new Date();
    next30.setDate(today.getDate() + 30);

    products.forEach(p => {
        // Basic Filters
        if (cat && p.category !== cat) return;
        if (search && !p.name.toLowerCase().includes(search)) return;

        // Expiry Status Calculation
        let isNearExpiry = false;
        let isExpired = false;
        if (p.expiry_date) {
            const exp = new Date(p.expiry_date);
            if (exp < today) isExpired = true;
            else if (exp <= next30) isNearExpiry = true;
        }

        if (expiryFilter === 'near' && !isNearExpiry) return;
        if (expiryFilter === 'expired' && !isExpired) return;
        if (isExpired || isNearExpiry) totalExpiryAlerts++;

        // Live on-hand stock — same field POS availability uses (products.stock_quantity).
        const currentStock = parseFloat(p.stock_quantity) || 0;

        // IN / OUT columns = restocks / net sales inside the selected date range (base units).
        // Final = live stock rolled back past Date To, so Lifetime / Date To=today matches POS.
        // (IN − OUT from logs can drift because inventory edits, dealer returns, etc. change
        // stock_quantity without a matching restock/sale row.)
        let stockInPeriod = 0;
        let stockInAfterTo = 0;
        getProductRestocks(p).forEach(r => {
            const rDate = restockDateYMD(r);
            const q = restockQtyBase(r, p);
            if (to && rDate && rDate > to) stockInAfterTo += q;
            if ((!from || (rDate && rDate >= from)) && (!to || (rDate && rDate <= to))) stockInPeriod += q;
        });

        let stockOutPeriod = 0;
        let stockOutAfterTo = 0;
        saleItems.forEach(si => {
            if (si.product_id != p.id) return;
            const sDate = sales[si.sale_id];
            if (!sDate) return;
            const qty = qtyToBase(si.quantity, si.unit, p);
            const retQty = qtyToBase(si.returned_qty, si.unit, p);
            const netQty = Math.max(0, qty - retQty);
            if (to && sDate > to) stockOutAfterTo += netQty;
            if ((!from || sDate >= from) && (!to || sDate <= to)) stockOutPeriod += netQty;
        });

        // Dealer Returns OUT (Stock returned back to dealer / supplier)
        let dealerReturnPeriod = 0;
        let dealerReturnAfterTo = 0;
        dealerReturns.forEach(dr => {
            if (dr.product_id != p.id) return;
            const drDate = (dr.date || dr.created_at || '').toString().substring(0, 10);
            const dru = (dr.unit && String(dr.unit).trim() !== '') ? dr.unit : (p.unit || '');
            const q = qtyToBase(dr.quantity, dru, p);
            if (to && drDate && drDate > to) dealerReturnAfterTo += q;
            if ((!from || (drDate && drDate >= from)) && (!to || (drDate && drDate <= to))) dealerReturnPeriod += q;
        });

        const totalOutPeriod = stockOutPeriod + dealerReturnPeriod;

        // Log-based final stock: IN minus Total OUT (Sales + Dealer Returns) within the selected period.
        // If no date filter (Lifetime), this = total restocks ever minus total sales & dealer returns ever.
        // Negative means more was sold than restocked (oversold / DB was manually adjusted).
        const finalStockAtPeriod = stockInPeriod - totalOutPeriod;

        totalInUnits += stockInPeriod;
        totalOutUnits += totalOutPeriod;
        totalStockValueAmount += finalStockAtPeriod * (parseFloat(p.buy_price) || 0);
        totalCurrentStockTotal += finalStockAtPeriod;

        // Expiry Badge
        let expiryBadge = '<span class="text-gray-400 italic text-[10px]">No Expiry</span>';
        if (isExpired) expiryBadge = '<span class="bg-red-100 text-red-600 px-2 py-1 rounded text-[10px] font-bold">EXPIRED</span>';
        else if (isNearExpiry) expiryBadge = '<span class="bg-orange-100 text-orange-600 px-2 py-1 rounded text-[10px] font-bold">NEAR EXPIRY</span>';
        else if (p.expiry_date) expiryBadge = `<span class="bg-teal-50 text-teal-600 px-2 py-1 rounded text-[10px] font-bold">${p.expiry_date}</span>`;

        // Logic for Latest Date and Price
        let latestDate = p.created_at ? p.created_at.substring(0, 10) : '-';
        let latestPrice = parseFloat(p.buy_price) || 0;
        
        // Find latest restock for this product
        const productRestocks = getProductRestocks(p);
        if (productRestocks.length > 0) {
            const latestRestock = productRestocks.slice().sort((a, b) => (parseInt(b.id) || 0) - (parseInt(a.id) || 0))[0];
            latestDate = restockDateYMD(latestRestock) || latestDate;
            latestPrice = parseFloat(latestRestock.new_buy_price) || latestPrice;
        }

        html += `
            <tr class="hover:bg-gray-50 transition border-b border-gray-50 last:border-0 group">
                <td class="p-6">
                    <div class="font-bold text-gray-800">${p.name}</div>
                    <div class="text-[10px] text-gray-400 font-bold uppercase tracking-wider">${p.category} • ${p.unit}</div>
                </td>
                <td class="p-6 text-center font-mono text-[11px] text-gray-500">${latestDate}</td>
                <td class="p-6 text-center font-bold text-gray-700">Rs. ${latestPrice.toLocaleString()}</td>
                <td class="p-6 text-center font-bold text-blue-600">${stockInPeriod > 0 ? '+' + formatStockHierarchyJS(stockInPeriod, p) : '-'}</td>
                <td class="p-6 text-center font-bold text-orange-600" title="${dealerReturnPeriod > 0 ? 'Sales: ' + formatStockHierarchyJS(stockOutPeriod, p).replace(/<[^>]+>/g, '') + ' | Returned to Dealer: ' + formatStockHierarchyJS(dealerReturnPeriod, p).replace(/<[^>]+>/g, '') : 'Total Units Sold'}">${totalOutPeriod > 0 ? '-' + formatStockHierarchyJS(totalOutPeriod, p) : '-'}</td>
                <td class="p-6 text-center font-black ${finalStockAtPeriod < 0 ? 'text-red-600 bg-red-50/40' : 'text-teal-700 bg-teal-50/30'}" title="Log-based: Total IN minus Total OUT for the selected period. Negative means oversold or DB was manually adjusted.">${formatStockHierarchyJS(finalStockAtPeriod, p)}</td>
                <td class="p-6 text-center">
                    <div class="flex flex-col items-center gap-1">
                        ${expiryBadge}
                        ${p.expiry_date && !isExpired && !isNearExpiry ? `<div class="text-[9px] text-gray-400">${p.expiry_date}</div>` : ''}
                    </div>
                </td>
                <td class="p-6 text-center">
                    <div class="flex items-center justify-center gap-2">
                        <button onclick="showRestockLogs('${p.id}')" class="px-3 py-1.5 bg-teal-50 text-teal-600 rounded-lg text-xs font-bold hover:bg-teal-600 hover:text-white transition shadow-sm border border-teal-100 flex items-center gap-1.5 whitespace-nowrap">
                            <i class="fas fa-history"></i> Stock Logs
                        </button>
                        <button onclick="showIssuingHistory('${p.id}')" class="px-3 py-1.5 bg-orange-50 text-orange-600 rounded-lg text-xs font-bold hover:bg-orange-600 hover:text-white transition shadow-sm border border-orange-100 flex items-center gap-1.5 whitespace-nowrap">
                            <i class="fas fa-shopping-bag"></i> Sales History
                        </button>
                        <button onclick="showProductProfit('${p.id}')" class="px-3 py-1.5 bg-emerald-50 text-emerald-600 rounded-lg text-xs font-bold hover:bg-emerald-600 hover:text-white transition shadow-sm border border-emerald-100 flex items-center gap-1.5 whitespace-nowrap">
                            <i class="fas fa-chart-line"></i> Profit
                        </button>
                    </div>
                </td>
            </tr>
        `;
    });

    document.getElementById('inventoryBody').innerHTML = html || '<tr><td colspan="8" class="p-12 text-center text-gray-400 font-medium italic">No products matched your filters.</td></tr>';
    
    // Update Stats
    document.getElementById('statIn').innerText = totalInUnits.toLocaleString();
    document.getElementById('statOut').innerText = totalOutUnits.toLocaleString();
    document.getElementById('statValue').innerText = 'Rs. ' + totalStockValueAmount.toLocaleString();
    document.getElementById('statExpiry').innerText = totalExpiryAlerts;
    document.getElementById('statTotalStock').innerText = totalCurrentStockTotal.toLocaleString();
}

function setQuickRange() {
    const range = document.getElementById('invQuickRange').value;
    const fromEl = document.getElementById('invDateFrom');
    const toEl = document.getElementById('invDateTo');
    
    let fromDate = new Date();
    let toDate = new Date();
    
    if (range === 'today') {
        // Today
    } else if (range === 'yesterday') {
        fromDate.setDate(fromDate.getDate() - 1);
        toDate.setDate(toDate.getDate() - 1);
    } else if (range === 'week') {
        fromDate.setDate(fromDate.getDate() - 7);
    } else if (range === '30_days') {
        fromDate.setDate(fromDate.getDate() - 30);
    } else if (range === 'month') {
        fromDate.setDate(1);
    } else if (range === 'last_month') {
        fromDate.setMonth(fromDate.getMonth() - 1);
        fromDate.setDate(1);
        toDate = new Date(fromDate.getFullYear(), fromDate.getMonth() + 1, 0);
    } else if (range === 'year') {
        fromDate.setMonth(0);
        fromDate.setDate(1);
    } else if (range === 'lifetime') {
        fromEl.value = '';
        toEl.value = '';
        renderInventory();
        return;
    } else {
        return; // Custom logic handled by renderInventory
    }
    
    fromEl.value = toLocalYMD(fromDate);
    toEl.value = toLocalYMD(toDate);
    renderInventory();
}

function toLocalYMD(d) {
    const y = d.getFullYear();
    const m = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return y + '-' + m + '-' + day;
}

function resetFilters() {
    document.getElementById('invQuickRange').value = 'lifetime';
    document.getElementById('invDateFrom').value = '';
    document.getElementById('invDateTo').value = '';
    document.getElementById('invCategory').value = '';
    document.getElementById('invSearch').value = '';
    document.getElementById('invExpiry').value = 'all';
    renderInventory();
}

function printInventoryReport() {
    const from = document.getElementById('invDateFrom').value;
    const to = document.getElementById('invDateTo').value;
    const cat = document.getElementById('invCategory').value;
    const search = document.getElementById('invSearch').value;
    const expiry = document.getElementById('invExpiry').value;
    
    const url = `print/print_inventory_report.php?from=${from}&to=${to}&category=${encodeURIComponent(cat)}&search=${encodeURIComponent(search)}&expiry=${expiry}`;
    window.open(url, '_blank');
}

var reconcileData = [];

function openReconcileModal() {
    var modal = document.getElementById('reconcileModal');
    if (!modal) return;
    modal.classList.remove('hidden');
    modal.classList.add('flex');
    loadReconcilePreview();
}

function closeReconcileModal() {
    var modal = document.getElementById('reconcileModal');
    if (!modal) return;
    modal.classList.add('hidden');
    modal.classList.remove('flex');
}

function loadReconcilePreview() {
    var loading = document.getElementById('recLoading');
    var empty = document.getElementById('recEmpty');
    var container = document.getElementById('recTableContainer');
    var btnSyncAll = document.getElementById('btnSyncAll');
    
    if (loading) loading.classList.remove('hidden');
    if (empty) empty.classList.add('hidden');
    if (container) container.classList.add('hidden');
    if (btnSyncAll) btnSyncAll.classList.add('hidden');

    fetch('../actions/reconcile_stock.php?action=preview')
        .then(function(res) { return res.json(); })
        .then(function(data) {
            if (loading) loading.classList.add('hidden');
            if (data.status === 'success') {
                reconcileData = data.discrepancies || [];
                var elChecked = document.getElementById('recTotalChecked');
                var elMismatched = document.getElementById('recTotalMismatched');
                if (elChecked) elChecked.innerText = data.total_products || 0;
                if (elMismatched) elMismatched.innerText = reconcileData.length;

                if (reconcileData.length > 0) {
                    if (btnSyncAll) btnSyncAll.classList.remove('hidden');
                    if (container) container.classList.remove('hidden');
                    renderReconcileTable(reconcileData);
                } else {
                    if (empty) empty.classList.remove('hidden');
                }
            } else {
                if (typeof showAlert === 'function') showAlert(data.message || 'Failed to load reconciliation data.', 'Error');
            }
        })
        .catch(function(err) {
            if (loading) loading.classList.add('hidden');
            if (typeof showAlert === 'function') showAlert('Network error while auditing inventory.', 'Error');
        });
}

function renderReconcileTable(items) {
    var tbody = document.getElementById('recTableBody');
    if (!tbody) return;
    if (!items || items.length === 0) {
        tbody.innerHTML = '<tr><td colspan="7" class="p-8 text-center text-gray-400 italic">No matching products.</td></tr>';
        return;
    }

    var html = '';
    items.forEach(function(item) {
        var diffText = item.diff > 0 ? ('+' + item.diff + ' surplus') : (item.diff + ' deficit');
        var diffClass = item.diff > 0 ? 'text-blue-600 bg-blue-50 border-blue-100' : 'text-red-600 bg-red-50 border-red-100';
        html += '<tr class="hover:bg-gray-50/60 transition border-b border-gray-50 last:border-0">' +
            '<td class="p-4">' +
                '<div class="font-bold text-gray-800">' + item.name + '</div>' +
                '<div class="text-[10px] text-gray-400 font-bold uppercase tracking-wider">' + (item.unit || '') + ' • ID: ' + item.id + '</div>' +
            '</td>' +
            '<td class="p-4 text-center font-bold text-blue-600">+' + item.total_in + '</td>' +
            '<td class="p-4 text-center font-bold text-orange-600">-' + item.total_out + '</td>' +
            '<td class="p-4 text-center font-black text-teal-700 bg-teal-50/40">' + item.expected + '</td>' +
            '<td class="p-4 text-center font-black text-gray-800">' + item.current + '</td>' +
            '<td class="p-4 text-center font-bold">' +
                '<span class="px-2.5 py-1 rounded-full text-[10px] font-black border ' + diffClass + '">' + diffText + '</span>' +
            '</td>' +
            '<td class="p-4 text-center">' +
                '<button onclick="syncSingleProduct(' + item.id + ', ' + item.expected + ', this)" class="px-3 py-1.5 bg-teal-600 text-white rounded-xl text-xs font-bold hover:bg-teal-700 transition shadow-sm active:scale-95 whitespace-nowrap">' +
                    'Sync (' + item.expected + ')' +
                '</button>' +
            '</td>' +
        '</tr>';
    });
    tbody.innerHTML = html;
}

function filterReconcileList() {
    var input = document.getElementById('recSearchInput');
    var q = (input ? input.value : '').toLowerCase().trim();
    if (!q) {
        renderReconcileTable(reconcileData);
    } else {
        var filtered = reconcileData.filter(function(i) {
            return (i.name || '').toLowerCase().indexOf(q) !== -1 || String(i.id).indexOf(q) !== -1;
        });
        renderReconcileTable(filtered);
    }
}

function syncSingleProduct(productId, expected, btn) {
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin"></i>';
    }

    var formData = new FormData();
    formData.append('action', 'sync');
    formData.append('product_id', productId);

    fetch('../actions/reconcile_stock.php', {
        method: 'POST',
        body: formData
    })
    .then(function(res) { return res.json(); })
    .then(function(data) {
        if (data.status === 'success') {
            if (typeof showAlert === 'function') showAlert(data.message, 'Success');
            var prod = products.find(function(p) { return p.id == productId; });
            if (prod) prod.stock_quantity = expected;
            renderInventory();
            loadReconcilePreview();
        } else {
            if (typeof showAlert === 'function') showAlert(data.message || 'Sync failed.', 'Error');
            if (btn) {
                btn.disabled = false;
                btn.innerHTML = 'Sync (' + expected + ')';
            }
        }
    })
    .catch(function(err) {
        if (typeof showAlert === 'function') showAlert('Network error during sync.', 'Error');
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = 'Sync (' + expected + ')';
        }
    });
}

function syncAllDiscrepancies() {
    if (!confirm('Are you sure you want to synchronize all ' + reconcileData.length + ' mismatched products to match their transaction logs? This will update live stock to match calculated balance.')) return;

    var btn = document.getElementById('btnSyncAll');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i> Syncing All...';
    }

    var formData = new FormData();
    formData.append('action', 'sync');
    formData.append('product_id', 'all');

    fetch('../actions/reconcile_stock.php', {
        method: 'POST',
        body: formData
    })
    .then(function(res) { return res.json(); })
    .then(function(data) {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-magic mr-2"></i> Sync All Mismatched Items';
        }
        if (data.status === 'success') {
            if (typeof showAlert === 'function') showAlert(data.message, 'Success');
            setTimeout(function() { location.reload(); }, 1000);
        } else {
            if (typeof showAlert === 'function') showAlert(data.message || 'Sync failed.', 'Error');
        }
    })
    .catch(function(err) {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-magic mr-2"></i> Sync All Mismatched Items';
        }
        if (typeof showAlert === 'function') showAlert('Network error during sync.', 'Error');
    });
}

function syncAllStockToDB() {
    if (!confirm('Yeh action SARE products ki DB stock ko transaction logs (IN \u2212 OUT) se overwrite karega.\n\nMinus wale products ka stock MINUS ho jaega DB mein.\n\nConfirm karo?')) return;

    var btn = document.getElementById('syncStockBtn');
    if (btn) {
        btn.disabled = true;
        btn.innerHTML = '<i class="fas fa-spinner fa-spin mr-2"></i> Syncing...';
    }

    var formData = new FormData();
    formData.append('action', 'sync');
    formData.append('product_id', 'all');

    fetch('../actions/reconcile_stock.php', {
        method: 'POST',
        body: formData
    })
    .then(function(res) { return res.json(); })
    .then(function(data) {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-database mr-2"></i> Sync Stock to DB';
        }
        if (data.status === 'success') {
            if (typeof showAlert === 'function') showAlert('✅ ' + data.message + '\n\nAb POS aur Inventory mein correct (minus) values nazar aayengi.', 'Sync Complete');
            setTimeout(function() { location.reload(); }, 1500);
        } else {
            if (typeof showAlert === 'function') showAlert(data.message || 'Sync fail ho gaya.', 'Error');
        }
    })
    .catch(function() {
        if (btn) {
            btn.disabled = false;
            btn.innerHTML = '<i class="fas fa-database mr-2"></i> Sync Stock to DB';
        }
        if (typeof showAlert === 'function') showAlert('Network error. XAMPP chal raha hai?', 'Error');
    });
}

window.onload = function() { setQuickRange(); };
</script>

<style>
@media print {
    body { background: #fff !important; }
    .glass { box-shadow: none !important; border: 1px solid #eee !important; }
    .no-print { display: none !important; }
    nav, .sidebar, header { display: none !important; }
    main { padding: 0 !important; margin: 0 !important; }
}
</style>

<!-- Modals rendered below, footer.php is included at end of file -->

<div id="restockLogModal" class="fixed inset-0 bg-black/60 backdrop-blur-md hidden z-[100] items-center justify-center p-4 no-print">
    <div class="bg-white rounded-[2.5rem] shadow-2xl max-w-4xl w-full max-h-[90vh] overflow-hidden transform transition-all animate-in fade-in zoom-in duration-300">
        <!-- Sticky Header -->
        <div class="sticky top-0 bg-white p-8 border-b border-gray-100 flex items-center justify-between z-10">
            <div>
                <h3 class="text-2xl font-black text-gray-800 tracking-tight" id="logModalTitle">Restock History</h3>
                <div class="flex items-center mt-1">
                    <span class="h-2 w-2 rounded-full bg-teal-500 mr-2"></span>
                    <p class="text-[10px] text-gray-400 font-bold uppercase tracking-[0.2em]" id="logModalSubtitle">Transaction Records</p>
                </div>
            </div>
            <div class="flex items-center gap-3">
                <!-- Summary Badges -->
                <div class="hidden md:flex gap-3" id="restockSummaryBadges">
                    <div class="px-4 py-2 bg-blue-50 border border-blue-100 rounded-2xl text-center">
                        <div class="text-[9px] font-black text-blue-400 uppercase tracking-widest">Total In</div>
                        <div class="text-lg font-black text-blue-600" id="restockTotalQty">0</div>
                    </div>
                    <div class="px-4 py-2 bg-teal-50 border border-teal-100 rounded-2xl text-center">
                        <div class="text-[9px] font-black text-teal-400 uppercase tracking-widest">Total Entries</div>
                        <div class="text-lg font-black text-teal-600" id="restockTotalCount">0</div>
                    </div>
                    <div class="px-4 py-2 bg-emerald-50 border border-emerald-100 rounded-2xl text-center">
                        <div class="text-[9px] font-black text-emerald-400 uppercase tracking-widest">Total Cost</div>
                        <div class="text-lg font-black text-emerald-600" id="restockTotalCost">Rs. 0</div>
                    </div>
                </div>
                <button onclick="printRestockLog()" class="w-12 h-12 flex items-center justify-center rounded-2xl bg-teal-50 text-teal-600 hover:bg-teal-600 hover:text-white transition-all shadow-sm border border-teal-100" title="Print Restock Log">
                    <i class="fas fa-print"></i>
                </button>
                <button onclick="closeRestockModal()" class="w-12 h-12 flex items-center justify-center rounded-2xl bg-gray-50 text-gray-400 hover:bg-red-50 hover:text-red-500 transition-all shadow-sm border border-gray-100" title="Close">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>

        <div class="overflow-y-auto p-8" id="logModalBody" style="max-height: calc(90vh - 120px);">
            <div id="logTableContainer" class="rounded-3xl border border-gray-100 overflow-hidden shadow-sm bg-white">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="bg-gray-50 text-[10px] uppercase font-black tracking-widest text-gray-400 border-b border-gray-100">
                            <th class="p-5">#</th>
                            <th class="p-5">Date</th>
                            <th class="p-5">Type</th>
                            <th class="p-5 text-center">Quantity</th>
                            <th class="p-5 text-center">Balance After</th>
                            <th class="p-5 text-right">Buy Price</th>
                            <th class="p-5 text-right">Dealer / Supplier</th>
                        </tr>
                    </thead>
                    <tbody id="logTableBody" class="divide-y divide-gray-50">
                        <!-- JS Rendered -->
                    </tbody>
                </table>
            </div>
            
            <div id="logEmptyState" class="hidden py-20 text-center">
                <div class="w-20 h-20 bg-gray-50 rounded-full flex items-center justify-center mx-auto mb-4 border border-gray-100">
                    <i class="fas fa-folder-open text-3xl text-gray-200"></i>
                </div>
                <p class="text-gray-400 font-bold uppercase text-xs tracking-widest">No restock records found</p>
                <p class="text-gray-400 text-[11px] mt-2 max-w-sm mx-auto">Opening quantity typed at product create is stored as the first restock on that day. If this product was added without a restock log, only later restocks will appear here.</p>
            </div>
        </div>
    </div>
</div>

<!-- Print Only Container -->
<div id="printRestockContainer" class="hidden">
    <div style="padding: 40px; font-family: sans-serif;">
        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 3px solid #0f766e; padding-bottom: 20px; margin-bottom: 30px;">
            <div>
                <h1 style="color: #0f766e; margin: 0; font-size: 32px; font-weight: 900;"><?= getSetting('business_name', 'Fashion Shines') ?></h1>
                <p style="color: #666; margin: 5px 0 0 0; font-weight: bold; text-transform: uppercase; letter-spacing: 2px; font-size: 12px;">Product Restock History Report</p>
            </div>
            <div style="text-align: right;">
                <h2 id="printProductName" style="margin: 0; color: #333; font-size: 20px;">Product Name</h2>
                <p id="printGeneratedOn" style="color: #888; margin: 5px 0 0 0; font-size: 11px;">Generated on: <?= date('d M Y, h:i A') ?></p>
            </div>
        </div>

        <table style="width: 100%; border-collapse: collapse; margin-top: 10px; border-radius: 15px; overflow: hidden; box-shadow: 0 5px 15px rgba(0,0,0,0.05);">
            <thead>
                <tr style="background: #0f766e; color: #fff;">
                    <th style="padding: 15px; text-align: left; font-size: 11px; text-transform: uppercase; font-weight: 900;">Date</th>
                    <th style="padding: 15px; text-align: left; font-size: 11px; text-transform: uppercase; font-weight: 900;">Type</th>
                    <th style="padding: 15px; text-align: center; font-size: 11px; text-transform: uppercase; font-weight: 900;">Qty Added</th>
                    <th style="padding: 15px; text-align: center; font-size: 11px; text-transform: uppercase; font-weight: 900;">Balance After</th>
                    <th style="padding: 15px; text-align: left; font-size: 11px; text-transform: uppercase; font-weight: 900;">Purchase Price</th>
                    <th style="padding: 15px; text-align: right; font-size: 11px; text-transform: uppercase; font-weight: 900;">Dealer</th>
                </tr>
            </thead>
            <tbody id="printRestockBody"></tbody>
        </table>

        <div style="margin-top:40px; border-top:1px solid #eee; padding-top:15px; text-align:center; font-size:9px; color:#aaa;">
            <p style="margin:0; font-weight:bold; color:#888;">Software Developed by Abdul Rafay</p>
            <p style="margin:4px 0 0;">WhatsApp: 03000358189 / 03710273699</p>
        </div>
    </div>
</div>

<!-- Print Only Container for Issuing -->
<div id="printIssuingContainer" class="hidden">
    <div style="padding: 40px; font-family: sans-serif;">
        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 3px solid #f97316; padding-bottom: 20px; margin-bottom: 30px;">
            <div>
                <h1 style="color: #f97316; margin: 0; font-size: 32px; font-weight: 900;"><?= getSetting('business_name', 'Fashion Shines') ?></h1>
                <p style="color: #666; margin: 5px 0 0 0; font-weight: bold; text-transform: uppercase; letter-spacing: 2px; font-size: 12px;">Product Issuing / Sales History Report</p>
            </div>
            <div style="text-align: right;">
                <h2 id="printIssuingProductName" style="margin: 0; color: #333; font-size: 20px;">Product Name</h2>
                <p id="printIssuingGeneratedOn" style="color: #888; margin: 5px 0 0 0; font-size: 11px;">Generated on: <?= date('d M Y, h:i A') ?></p>
            </div>
        </div>

        <table style="width: 100%; border-collapse: collapse; margin-top: 10px; border-radius: 15px; overflow: hidden; box-shadow: 0 5px 15px rgba(0,0,0,0.05);">
            <thead>
                <tr style="background: #f97316; color: #fff;">
                    <th style="padding: 15px; text-align: left; font-size: 11px; text-transform: uppercase; font-weight: 900;">#</th>
                    <th style="padding: 15px; text-align: left; font-size: 11px; text-transform: uppercase; font-weight: 900;">Date</th>
                    <th style="padding: 15px; text-align: left; font-size: 11px; text-transform: uppercase; font-weight: 900;">Customer</th>
                    <th style="padding: 15px; text-align: center; font-size: 11px; text-transform: uppercase; font-weight: 900;">Qty Sold</th>
                    <th style="padding: 15px; text-align: right; font-size: 11px; text-transform: uppercase; font-weight: 900;">Sell Price</th>
                    <th style="padding: 15px; text-align: right; font-size: 11px; text-transform: uppercase; font-weight: 900;">Total</th>
                </tr>
            </thead>
            <tbody id="printIssuingBody"></tbody>
        </table>

        <div style="margin-top:40px; border-top:1px solid #eee; padding-top:15px; text-align:center; font-size:9px; color:#aaa;">
            <p style="margin:0; font-weight:bold; color:#888;">Software Developed by Abdul Rafay</p>
            <p style="margin:4px 0 0;">WhatsApp: 03000358189 / 03710273699</p>
        </div>
    </div>
</div>

<script>
    var currentModalProductId = null;

    function showRestockLogs(productId) {
        currentModalProductId = productId;
        const p = products.find(x => x.id == productId);
        if (!p) return;

        document.getElementById('logModalTitle').innerText = p.name;
        document.getElementById('logModalSubtitle').innerText = (p.category ? p.category + ' • ' : '') + (p.unit || 'Units') + ' (ID: #' + productId + ')';
        
        renderRestockModalTable(productId);
        
        document.getElementById('restockLogModal').classList.remove('hidden');
        document.getElementById('restockLogModal').classList.add('flex');
    }

    function renderRestockModalTable(productId) {
        const p = products.find(x => x.id == productId);
        if (!p) return;

        const productRestocksAsc = sortRestocksAsc(getProductRestocks(p));

        const body = document.getElementById('logTableBody');
        const emptyState = document.getElementById('logEmptyState');
        const tableContainer = document.getElementById('logTableContainer');

        if (productRestocksAsc.length === 0) {
            tableContainer.classList.add('hidden');
            emptyState.classList.remove('hidden');
            document.getElementById('restockTotalQty').innerText = '0';
            document.getElementById('restockTotalCount').innerText = '0 Entries';
            document.getElementById('restockTotalCost').innerText = 'Rs. 0';
            return;
        }

        tableContainer.classList.remove('hidden');
        emptyState.classList.add('hidden');

        let totalQty = 0;
        let totalCost = 0;
        let runningBase = 0;

        // Pre-calculate cumulative running balance in chronological order (ascending)
        const processedRows = productRestocksAsc.map(r => {
            const qty = parseFloat(r.quantity) || 0;
            const qtyBase = restockQtyBase(r, p);
            const price = parseFloat(r.new_buy_price) || 0;
            const rowTotal = qty * price;
            totalQty += qtyBase;
            totalCost += rowTotal;
            runningBase += qtyBase;

            const isInitial = isOpeningRestock(r, p, productRestocksAsc);
            return {
                ...r,
                qty: qty,
                qtyBase: qtyBase,
                price: price,
                runningBase: runningBase,
                isInitial: isInitial
            };
        });

        // Sort descending by date (latest date first), with id tiebreaker
        const productRestocksDesc = processedRows.slice().sort((a, b) => {
            const da = restockDateYMD(a);
            const db = restockDateYMD(b);
            if (da !== db) return db.localeCompare(da);
            return (parseInt(b.id) || 0) - (parseInt(a.id) || 0);
        });

        let html = '';
        let rowNum = 1;

        productRestocksDesc.forEach(r => {
            const ymd = restockDateYMD(r);
            const dateStr = ymd ? new Date(ymd).toLocaleDateString('en-GB', {day:'numeric', month:'short', year:'numeric'}) : '-';
            const isInitial = r.isInitial;
            const typeLabel = isInitial ? 
                '<span class="px-2 py-0.5 bg-amber-50 text-amber-600 rounded text-[9px] font-black uppercase tracking-tighter border border-amber-100">Opening</span>' : 
                '<span class="px-2 py-0.5 bg-teal-50 text-teal-600 rounded text-[9px] font-black uppercase tracking-tighter border border-teal-100">Restock</span>';

            const dealerHtml = r.dealer_id && r.dealer_id !== 'OPEN_MARKET' ? 
                `<a href="dealer_ledger.php?id=${r.dealer_id}" class="text-blue-600 hover:text-blue-800 transition underline-offset-2 hover:underline">${r.dealer_name}</a>` : 
                (r.dealer_name || 'Self Stock');

            const rowBg = isInitial ? 'background:#fffbeb;' : (rowNum % 2 === 0 ? 'background:#f9fafb;' : '');
            const unitLabel = (r.unit && String(r.unit).trim() !== '') ? r.unit : (p.unit || '');

            const retQty = parseFloat(r.returned_qty) || 0;
            const retInfo = retQty > 0 ? `<div class="text-[8px] text-red-500 font-bold uppercase mt-1 flex items-center justify-center gap-1"><i class="fas fa-undo-alt text-[7px]"></i> -${retQty % 1 === 0 ? retQty : retQty.toFixed(2)} Ret to Dealer</div>` : '';

            html += `
                <tr class="hover:bg-teal-50/40 transition" style="${rowBg}">
                    <td class="p-5 text-xs text-gray-400 font-mono">#${r.id || rowNum}</td>
                    <td class="p-5 text-sm font-bold text-gray-500 font-mono">${dateStr}</td>
                    <td class="p-5">${typeLabel}${isInitial ? '<div class="text-[8px] text-amber-500 font-bold uppercase mt-1">Qty at product create</div>' : ''}</td>
                    <td class="p-5 text-center">
                        <span class="px-3 py-1 bg-blue-50 text-blue-600 rounded-full font-black text-xs shadow-sm border border-blue-100">+${r.qty % 1 === 0 ? r.qty.toLocaleString() : r.qty.toFixed(2)} ${unitLabel}</span>
                        ${retInfo}
                    </td>
                    <td class="p-5 text-center text-xs font-black text-teal-700">${formatStockHierarchyJS(r.runningBase, p)}</td>
                    <td class="p-5 text-right text-sm font-black text-gray-800">Rs. ${r.price.toLocaleString()}</td>
                    <td class="p-5 text-right font-bold text-gray-400 text-xs italic">${dealerHtml}</td>
                </tr>
            `;
            rowNum++;
        });

        body.innerHTML = html;
        document.getElementById('restockTotalQty').innerText = formatStockHierarchyJS(totalQty, p).replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();
        document.getElementById('restockTotalCount').innerText = productRestocksDesc.length + ' Entries';
        document.getElementById('restockTotalCost').innerText = 'Rs. ' + Math.round(totalCost).toLocaleString();
    }

    function closeRestockModal() {
        document.getElementById('restockLogModal').classList.add('hidden');
        document.getElementById('restockLogModal').classList.remove('flex');
    }

    function printRestockLog() {
        const productId = currentModalProductId;
        const p = products.find(x => x.id == productId);
        if (!p) return;

        const productRestocksAsc = sortRestocksAsc(getProductRestocks(p));
        let runningBase = 0;
        const processedRows = productRestocksAsc.map(r => {
            runningBase += restockQtyBase(r, p);
            const isInitial = isOpeningRestock(r, p, productRestocksAsc);
            return {
                ...r,
                runningBase: runningBase,
                isInitial: isInitial
            };
        });

        const productRestocksDesc = processedRows.slice().sort((a, b) => {
            const da = restockDateYMD(a);
            const db = restockDateYMD(b);
            if (da !== db) return db.localeCompare(da);
            return (parseInt(b.id) || 0) - (parseInt(a.id) || 0);
        });

        const printBody = document.getElementById('printRestockBody');
        document.getElementById('printProductName').innerText = p.name + ' (' + (p.category || 'Product') + ' • ' + (p.unit || 'Units') + ')';
        
        let html = '';
        productRestocksDesc.forEach(r => {
            const ymd = restockDateYMD(r);
            const dateStr = ymd ? new Date(ymd).toLocaleDateString('en-GB') : '-';
            const isInitial = r.isInitial;
            const typeText = isInitial ? 'OPENING (CREATE)' : 'RESTOCK';
            const balText = formatStockHierarchyJS(r.runningBase, p).replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim();

            html += `
                <tr style="border-bottom: 1px solid #eee; ${isInitial ? 'background:#fffbeb;' : ''}">
                    <td style="padding: 12px 15px; font-size: 11px; font-family: monospace;">${dateStr}</td>
                    <td style="padding: 12px 15px; font-size: 9px; font-weight: 900; color: ${isInitial ? '#92400e' : '#0f766e'};">${typeText}</td>
                    <td style="padding: 12px 15px; font-size: 11px; text-align: center; font-weight: bold; color: #0f766e;">+${r.quantity}</td>
                    <td style="padding: 12px 15px; font-size: 11px; text-align: center; font-weight: bold;">${balText}</td>
                    <td style="padding: 12px 15px; font-size: 11px; font-weight: bold;">Rs. ${parseFloat(r.new_buy_price).toLocaleString()}</td>
                    <td style="padding: 12px 15px; font-size: 10px; text-align: right; color: #666; font-style: italic;">${r.dealer_name || 'Self'}</td>
                </tr>
            `;
        });
        printBody.innerHTML = html;

        const content = document.getElementById('printRestockContainer').innerHTML;
        const printWindow = window.open('', '_blank');
        printWindow.document.write('<html><head><title>Restock Log - ' + p.name + '</title></head><body>');
        printWindow.document.write(content);
        printWindow.document.write('</body></html>');
        printWindow.document.close();
        printWindow.focus();
        setTimeout(() => { printWindow.print(); printWindow.close(); }, 500);
    }

    document.getElementById('restockLogModal').addEventListener('click', function(e) {
        if (e.target === this) closeRestockModal();
    });
</script>

<!-- Issuing / Sales History Modal -->
<div id="issuingHistoryModal" class="fixed inset-0 bg-black/60 backdrop-blur-md hidden z-[100] items-center justify-center p-4 no-print">
    <div class="bg-white rounded-[2.5rem] shadow-2xl max-w-4xl w-full max-h-[90vh] overflow-hidden">
        <!-- Header -->
        <div class="sticky top-0 bg-white p-8 border-b border-gray-100 flex items-center justify-between z-10">
            <div>
                <h3 class="text-2xl font-black text-gray-800 tracking-tight" id="issuingModalTitle">Issuing History</h3>
                <div class="flex items-center mt-1">
                    <span class="h-2 w-2 rounded-full bg-orange-500 mr-2"></span>
                    <p class="text-[10px] text-gray-400 font-bold uppercase tracking-[0.2em]" id="issuingModalSubtitle">Customer Sales Records</p>
                </div>
            </div>
            <div class="flex items-center gap-3">
                <!-- Summary Badges -->
                <div class="hidden md:flex gap-2" id="issuingSummaryBadges">
                    <div class="px-3 py-2 bg-orange-50 border border-orange-100 rounded-2xl text-center">
                        <div class="text-[8px] font-black text-orange-400 uppercase tracking-widest">Total Sold</div>
                        <div class="text-sm font-black text-orange-600" id="issuingTotalQty">0</div>
                    </div>
                    <div class="px-3 py-2 bg-red-50 border border-red-100 rounded-2xl text-center" id="issuingReturnedBadgeBox">
                        <div class="text-[8px] font-black text-red-400 uppercase tracking-widest">Returned</div>
                        <div class="text-sm font-black text-red-600" id="issuingTotalReturned">0</div>
                    </div>
                    <div class="px-3 py-2 bg-purple-50 border border-purple-100 rounded-2xl text-center">
                        <div class="text-[8px] font-black text-purple-400 uppercase tracking-widest">Net Out</div>
                        <div class="text-sm font-black text-purple-600" id="issuingNetQty">0</div>
                    </div>
                    <div class="px-3 py-2 bg-teal-50 border border-teal-100 rounded-2xl text-center">
                        <div class="text-[8px] font-black text-teal-400 uppercase tracking-widest">Net Revenue</div>
                        <div class="text-sm font-black text-teal-600" id="issuingTotalRev">Rs. 0</div>
                    </div>
                </div>
                <button onclick="printIssuingHistory()" class="w-12 h-12 flex items-center justify-center rounded-2xl bg-orange-50 text-orange-600 hover:bg-orange-600 hover:text-white transition-all shadow-sm border border-orange-100">
                    <i class="fas fa-print"></i>
                </button>
                <button onclick="closeIssuingModal()" class="w-12 h-12 flex items-center justify-center rounded-2xl bg-gray-50 text-gray-400 hover:bg-red-50 hover:text-red-500 transition-all shadow-sm border border-gray-100">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>

        <div class="overflow-y-auto p-8" style="max-height: calc(90vh - 120px);">
            <div id="issuingTableContainer" class="rounded-3xl border border-gray-100 overflow-hidden shadow-sm bg-white">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="bg-gray-50 text-[10px] uppercase font-black tracking-widest text-gray-400 border-b border-gray-100">
                            <th class="p-5">#</th>
                            <th class="p-5">Date</th>
                            <th class="p-5">Customer</th>
                            <th class="p-5 text-center">Qty Sold</th>
                            <th class="p-5 text-right">Sell Price</th>
                            <th class="p-5 text-right">Total</th>
                        </tr>
                    </thead>
                    <tbody id="issuingTableBody" class="divide-y divide-gray-50"></tbody>
                </table>
            </div>
            <div id="issuingEmptyState" class="hidden py-20 text-center">
                <div class="w-20 h-20 bg-orange-50 rounded-full flex items-center justify-center mx-auto mb-4 border border-orange-100">
                    <i class="fas fa-shopping-bag text-3xl text-orange-200"></i>
                </div>
                <p class="text-gray-400 font-bold uppercase text-xs tracking-widest">No sales found for this product</p>
            </div>
        </div>
    </div>
</div>

<script>
    function showIssuingHistory(productId) {
        const p = products.find(x => x.id == productId);
        if (!p) return;

        document.getElementById('issuingModalTitle').innerText = p.name;
        document.getElementById('issuingModalSubtitle').innerText = p.category + ' • ' + p.unit;

        // Gather all sale_items for this product
        const items = saleItems.filter(si => si.product_id == productId);

        const tableBody = document.getElementById('issuingTableBody');
        const tableContainer = document.getElementById('issuingTableContainer');
        const emptyState = document.getElementById('issuingEmptyState');

        if (items.length === 0) {
            tableContainer.classList.add('hidden');
            emptyState.classList.remove('hidden');
            document.getElementById('issuingTotalQty').innerText = '0';
            document.getElementById('issuingTotalReturned').innerText = '0';
            document.getElementById('issuingNetQty').innerText = '0';
            document.getElementById('issuingTotalRev').innerText = 'Rs. 0';
        } else {
            tableContainer.classList.remove('hidden');
            emptyState.classList.add('hidden');

            // Sort by sale_date descending (newest first), tiebreaker sale_id descending
            items.sort((a, b) => {
                const saleA = salesFull[a.sale_id];
                const saleB = salesFull[b.sale_id];
                const dateA = (saleA && saleA.sale_date) ? String(saleA.sale_date).trim() : '';
                const dateB = (saleB && saleB.sale_date) ? String(saleB.sale_date).trim() : '';
                if (dateA !== dateB) {
                    return dateB.localeCompare(dateA);
                }
                return (parseInt(b.sale_id) || 0) - (parseInt(a.sale_id) || 0);
            });

            let totalQty = 0;
            let totalReturned = 0;
            let totalRev = 0;
            let rowNum = 1;
            let html = '';

            items.forEach(si => {
                const sale = salesFull[si.sale_id];
                const qty = parseFloat(si.quantity) || 0;
                const retQty = parseFloat(si.returned_qty) || 0;
                const netQty = Math.max(0, qty - retQty);
                const price = parseFloat(si.price_per_unit || 0);
                const total = qty * price;
                const netTotal = netQty * price;
                const customer = sale ? (sale.customer_name || sale.customer || 'Walk-In') : 'Walk-In';
                const dateStr = sale && sale.sale_date ? new Date(sale.sale_date).toLocaleDateString('en-GB', {day:'numeric', month:'short', year:'numeric'}) : '-';
                const saleId = si.sale_id;

                totalQty += qty;
                totalReturned += retQty;
                totalRev += netTotal;

                const rowBg = rowNum % 2 === 0 ? 'background:#f9fafb;' : '';

                let qtyDisplay = `<span class="px-3 py-1 bg-orange-50 text-orange-600 rounded-full font-black text-xs shadow-sm border border-orange-100">${qty % 1 === 0 ? qty : qty.toFixed(2)} ${p.unit}</span>`;
                if (retQty > 0) {
                    qtyDisplay += `
                        <div class="mt-1 flex items-center justify-center gap-1">
                            <button type="button" onclick="showReturnDetailsModal('${saleId}', '${si.product_id}'); event.stopPropagation();" 
                                class="px-2 py-0.5 bg-red-50 hover:bg-red-500 text-red-600 hover:text-white border border-red-200 hover:border-red-500 rounded text-[9px] font-black uppercase tracking-tight transition-all active:scale-95 flex items-center gap-1 shadow-sm cursor-pointer group" 
                                title="Click to view Customer Return Details">
                                <i class="fas fa-undo-alt text-[8px]"></i> -${retQty % 1 === 0 ? retQty : retQty.toFixed(2)} Returned
                                <i class="fas fa-external-link-alt text-[7px] opacity-70 group-hover:opacity-100"></i>
                            </button>
                            <span class="text-[10px] text-gray-500 font-bold">(Net: ${netQty % 1 === 0 ? netQty : netQty.toFixed(2)})</span>
                        </div>
                    `;
                }

                html += `
                    <tr class="hover:bg-orange-50/40 transition" style="${rowBg}">
                        <td class="p-5 text-xs text-gray-400 font-mono">#${saleId}</td>
                        <td class="p-5 text-sm font-bold text-gray-500 font-mono">${dateStr}</td>
                        <td class="p-5">
                            <div class="font-bold text-gray-800 text-sm">${customer}</div>
                            ${sale && sale.customer_phone ? `<div class="text-[10px] text-gray-400">${sale.customer_phone}</div>` : ''}
                        </td>
                        <td class="p-5 text-center">
                            ${qtyDisplay}
                        </td>
                        <td class="p-5 text-right font-bold text-gray-700 text-sm">Rs. ${price.toLocaleString()}</td>
                        <td class="p-5 text-right">
                            <div class="font-black ${retQty > 0 ? 'text-gray-400 line-through text-xs' : 'text-teal-700'}">Rs. ${total.toLocaleString()}</div>
                            ${retQty > 0 ? `<div class="font-black text-teal-700 text-sm">Rs. ${Math.round(netTotal).toLocaleString()}</div>` : ''}
                        </td>
                    </tr>
                `;
                rowNum++;
            });

            const netQtyTotal = totalQty - totalReturned;
            tableBody.innerHTML = html;
            document.getElementById('issuingTotalQty').innerText = (totalQty % 1 === 0 ? totalQty : totalQty.toFixed(2)) + ' ' + p.unit;
            document.getElementById('issuingTotalReturned').innerText = (totalReturned % 1 === 0 ? totalReturned : totalReturned.toFixed(2)) + ' ' + p.unit;
            document.getElementById('issuingNetQty').innerText = (netQtyTotal % 1 === 0 ? netQtyTotal : netQtyTotal.toFixed(2)) + ' ' + p.unit;
            document.getElementById('issuingTotalRev').innerText = 'Rs. ' + Math.round(totalRev).toLocaleString();
        }

        document.getElementById('issuingHistoryModal').classList.remove('hidden');
        document.getElementById('issuingHistoryModal').classList.add('flex');
    }

    function closeIssuingModal() {
        document.getElementById('issuingHistoryModal').classList.add('hidden');
        document.getElementById('issuingHistoryModal').classList.remove('flex');
    }

    function printIssuingHistory() {
        const modalTitle = document.getElementById('issuingModalTitle').innerText;
        const subtitle = document.getElementById('issuingModalSubtitle').innerText;
        const items = document.getElementById('issuingTableBody').innerHTML;

        document.getElementById('printIssuingProductName').innerText = modalTitle + " (" + subtitle + ")";
        document.getElementById('printIssuingBody').innerHTML = items;

        const printContent = document.getElementById('printIssuingContainer').innerHTML;
        const printWindow = window.open('', '_blank');
        printWindow.document.write('<html><head><title>Issuing History - ' + modalTitle + '</title>');
        printWindow.document.write('<link rel="stylesheet" href="' + new URL('../assets/css/all.min.css', window.location.href).href + '">');
        printWindow.document.write('</head><body>');
        printWindow.document.write(printContent);
        printWindow.document.write('</body></html>');
        printWindow.document.close();
        setTimeout(() => { printWindow.print(); printWindow.close(); }, 500);
    }

    document.getElementById('issuingHistoryModal').addEventListener('click', function(e) {
        if (e.target === this) closeIssuingModal();
    });
</script>

<!-- Product Profit Analysis Modal -->
<div id="productProfitModal" class="fixed inset-0 bg-black/60 backdrop-blur-md hidden z-[100] items-center justify-center p-4 no-print">
    <div class="bg-white rounded-[2.5rem] shadow-2xl max-w-5xl w-full max-h-[90vh] flex flex-col overflow-hidden">
        <!-- Header -->
        <div class="sticky top-0 bg-white p-6 md:p-8 border-b border-gray-100 flex items-center justify-between gap-4 z-10">
            <div class="min-w-0">
                <h3 class="text-2xl font-black text-gray-800 tracking-tight truncate" id="profitModalTitle">Product Profit</h3>
                <div class="flex items-center mt-1">
                    <span class="h-2 w-2 rounded-full bg-emerald-500 mr-2"></span>
                    <p class="text-[10px] text-gray-400 font-bold uppercase tracking-[0.2em]" id="profitModalSubtitle">Lifetime Per-Sale Profit Breakdown</p>
                </div>
            </div>
            <div class="flex items-center gap-3 shrink-0">
                <button onclick="printProductProfit()" class="w-11 h-11 flex items-center justify-center rounded-2xl bg-emerald-50 text-emerald-600 hover:bg-emerald-600 hover:text-white transition-all shadow-sm border border-emerald-100" title="Print Profit Report">
                    <i class="fas fa-print"></i>
                </button>
                <button onclick="closeProductProfitModal()" class="w-11 h-11 flex items-center justify-center rounded-2xl bg-gray-50 text-gray-400 hover:bg-red-50 hover:text-red-500 transition-all shadow-sm border border-gray-100" title="Close">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>

        <!-- Body -->
        <div class="overflow-y-auto p-6 md:p-8 space-y-6 flex-1">
            <!-- Summary KPI Grid -->
            <div class="grid grid-cols-2 md:grid-cols-5 gap-3">
                <div class="p-4 bg-slate-50 border border-slate-200 rounded-2xl">
                    <div class="text-[9px] font-black text-slate-400 uppercase tracking-widest mb-1">Net Qty Sold</div>
                    <div class="text-base font-black text-slate-800" id="profitTotalQty">0</div>
                    <div class="text-[10px] text-slate-400 font-bold mt-0.5" id="profitSalesCount">0 sales</div>
                </div>
                <div class="p-4 bg-teal-50 border border-teal-100 rounded-2xl">
                    <div class="text-[9px] font-black text-teal-500 uppercase tracking-widest mb-1">Total Revenue</div>
                    <div class="text-base font-black text-teal-700" id="profitTotalRevenue">Rs. 0</div>
                    <div class="text-[10px] text-teal-500 font-bold mt-0.5">Net of returns</div>
                </div>
                <div class="p-4 bg-orange-50 border border-orange-100 rounded-2xl">
                    <div class="text-[9px] font-black text-orange-500 uppercase tracking-widest mb-1">Total Cost</div>
                    <div class="text-base font-black text-orange-700" id="profitTotalCost">Rs. 0</div>
                    <div class="text-[10px] text-orange-500 font-bold mt-0.5">Buy / AVCO basis</div>
                </div>
                <div class="p-4 bg-emerald-50 border border-emerald-200 rounded-2xl" id="profitTotalBox">
                    <div class="text-[9px] font-black text-emerald-600 uppercase tracking-widest mb-1">Total Profit</div>
                    <div class="text-lg font-black text-emerald-700" id="profitTotalAmount">Rs. 0</div>
                    <div class="text-[10px] text-emerald-600 font-bold mt-0.5">Lifetime Net</div>
                </div>
                <div class="p-4 bg-indigo-50 border border-indigo-100 rounded-2xl">
                    <div class="text-[9px] font-black text-indigo-500 uppercase tracking-widest mb-1">Overall Profit %</div>
                    <div class="text-lg font-black text-indigo-700" id="profitOverallPct">0%</div>
                    <div class="text-[10px] text-indigo-500 font-bold mt-0.5" id="profitMarginPct">Margin: 0%</div>
                </div>
            </div>

            <!-- Modal Search Filter -->
            <div class="flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3">
                <div class="relative flex-1">
                    <i class="fas fa-search absolute left-4 top-1/2 -translate-y-1/2 text-gray-400 text-xs"></i>
                    <input type="text" id="profitModalSearch" onkeyup="filterProfitModalRows()" placeholder="Filter by customer name or sale #..."
                           class="w-full pl-10 pr-4 py-2.5 bg-gray-50 border border-gray-200 rounded-xl text-xs font-bold text-gray-700 outline-none focus:border-emerald-500">
                </div>
                <button type="button" onclick="document.getElementById('profitModalSearch').value=''; filterProfitModalRows();"
                        class="px-4 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-600 rounded-xl text-xs font-black uppercase tracking-wider transition">
                    Clear
                </button>
            </div>

            <!-- Per-Sale Table -->
            <div id="profitTableContainer" class="rounded-3xl border border-gray-100 overflow-x-auto shadow-sm bg-white">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="bg-gray-50 text-[10px] uppercase font-black tracking-widest text-gray-400 border-b border-gray-100">
                            <th class="p-4">Sale #</th>
                            <th class="p-4">Date</th>
                            <th class="p-4">Customer</th>
                            <th class="p-4 text-center">Net Qty</th>
                            <th class="p-4 text-right">Buy Rate</th>
                            <th class="p-4 text-right">Sell Rate</th>
                            <th class="p-4 text-right">Revenue</th>
                            <th class="p-4 text-right">Cost</th>
                            <th class="p-4 text-right">Profit</th>
                            <th class="p-4 text-right">Profit %</th>
                        </tr>
                    </thead>
                    <tbody id="profitTableBody" class="divide-y divide-gray-50"></tbody>
                </table>
            </div>

            <div id="profitEmptyState" class="hidden py-16 text-center">
                <div class="w-20 h-20 bg-emerald-50 rounded-full flex items-center justify-center mx-auto mb-4 border border-emerald-100">
                    <i class="fas fa-chart-line text-3xl text-emerald-200"></i>
                </div>
                <p class="text-gray-400 font-bold uppercase text-xs tracking-widest">No sales found for this product</p>
            </div>
        </div>
    </div>
</div>

<script>
    var currentProfitRows = [];
    var currentProfitSummary = {};

    function showProductProfit(productId) {
        const p = products.find(x => x.id == productId);
        if (!p) return;

        document.getElementById('profitModalTitle').innerText = p.name;
        document.getElementById('profitModalSubtitle').innerText = (p.category || 'General') + ' • ' + (p.unit || 'Units') + ' • Lifetime Profit Analysis';
        document.getElementById('profitModalSearch').value = '';

        const items = saleItems.filter(si => si.product_id == productId);
        items.sort((a, b) => {
            const saleA = salesFull[a.sale_id];
            const saleB = salesFull[b.sale_id];
            const dateA = (saleA && saleA.sale_date) ? String(saleA.sale_date).trim() : '';
            const dateB = (saleB && saleB.sale_date) ? String(saleB.sale_date).trim() : '';
            if (dateA !== dateB) return dateB.localeCompare(dateA);
            return (parseInt(b.sale_id) || 0) - (parseInt(a.sale_id) || 0);
        });

        let totalNetQty = 0;
        let totalRev = 0;
        let totalCost = 0;
        let activeSaleCount = 0;
        currentProfitRows = [];

        items.forEach(si => {
            const sale = salesFull[si.sale_id];
            const qty = parseFloat(si.quantity) || 0;
            const retQty = parseFloat(si.returned_qty) || 0;
            const netQty = Math.max(0, qty - retQty);

            const sellRate = parseFloat(si.price_per_unit || 0);
            let buyRate = 0;
            if (si.avg_buy_price !== undefined && parseFloat(si.avg_buy_price) > 0) {
                buyRate = parseFloat(si.avg_buy_price);
            } else if (si.buy_price !== undefined && parseFloat(si.buy_price) > 0) {
                buyRate = parseFloat(si.buy_price);
            } else {
                buyRate = (p.avg_buy_price && parseFloat(p.avg_buy_price) > 0) ? parseFloat(p.avg_buy_price) : (parseFloat(p.buy_price) || 0);
            }

            const revenue = netQty * sellRate;
            const cost = netQty * buyRate;
            const profit = revenue - cost;
            const profitPct = cost > 0 ? (profit / cost) * 100 : (revenue > 0 ? 100 : 0);

            if (netQty > 0) activeSaleCount++;
            totalNetQty += netQty;
            totalRev += revenue;
            totalCost += cost;

            const customer = sale ? (sale.customer_name || sale.customer || 'Walk-In') : 'Walk-In';
            const dateStr = sale && sale.sale_date ? new Date(sale.sale_date).toLocaleDateString('en-GB', {day:'numeric', month:'short', year:'numeric'}) : '-';
            const unitLabel = si.unit || p.unit || '';

            currentProfitRows.push({
                saleId: String(si.sale_id),
                dateStr: dateStr,
                customer: customer,
                customerPhone: sale && sale.customer_phone ? sale.customer_phone : '',
                qty: qty,
                retQty: retQty,
                netQty: netQty,
                unitLabel: unitLabel,
                buyRate: buyRate,
                sellRate: sellRate,
                revenue: revenue,
                cost: cost,
                profit: profit,
                profitPct: profitPct
            });
        });

        const totalProfit = totalRev - totalCost;
        const overallPct = totalCost > 0 ? (totalProfit / totalCost) * 100 : (totalRev > 0 ? 100 : 0);
        const marginPct = totalRev > 0 ? (totalProfit / totalRev) * 100 : 0;

        currentProfitSummary = {
            productName: p.name,
            subtitle: (p.category || 'General') + ' • ' + (p.unit || 'Units'),
            totalNetQty: totalNetQty,
            unit: p.unit || '',
            activeSaleCount: activeSaleCount,
            totalRev: totalRev,
            totalCost: totalCost,
            totalProfit: totalProfit,
            overallPct: overallPct,
            marginPct: marginPct
        };

        document.getElementById('profitTotalQty').innerText = (totalNetQty % 1 === 0 ? totalNetQty : totalNetQty.toFixed(2)) + ' ' + (p.unit || '');
        document.getElementById('profitSalesCount').innerText = activeSaleCount + ' active sale' + (activeSaleCount === 1 ? '' : 's');
        document.getElementById('profitTotalRevenue').innerText = 'Rs. ' + Math.round(totalRev).toLocaleString();
        document.getElementById('profitTotalCost').innerText = 'Rs. ' + Math.round(totalCost).toLocaleString();

        const totalAmtEl = document.getElementById('profitTotalAmount');
        const totalBoxEl = document.getElementById('profitTotalBox');
        totalAmtEl.innerText = (totalProfit < 0 ? '-Rs. ' : 'Rs. ') + Math.abs(Math.round(totalProfit)).toLocaleString();
        if (totalProfit < 0) {
            totalBoxEl.className = 'p-4 bg-red-50 border border-red-200 rounded-2xl';
            totalAmtEl.className = 'text-lg font-black text-red-700';
        } else {
            totalBoxEl.className = 'p-4 bg-emerald-50 border border-emerald-200 rounded-2xl';
            totalAmtEl.className = 'text-lg font-black text-emerald-700';
        }

        document.getElementById('profitOverallPct').innerText = (overallPct >= 0 ? '+' : '') + overallPct.toFixed(1) + '%';
        document.getElementById('profitMarginPct').innerText = 'Margin: ' + marginPct.toFixed(1) + '%';

        renderProfitModalTable(currentProfitRows);

        document.getElementById('productProfitModal').classList.remove('hidden');
        document.getElementById('productProfitModal').classList.add('flex');
    }

    function renderProfitModalTable(rows) {
        const tableBody = document.getElementById('profitTableBody');
        const tableContainer = document.getElementById('profitTableContainer');
        const emptyState = document.getElementById('profitEmptyState');

        if (!rows || rows.length === 0) {
            tableContainer.classList.add('hidden');
            emptyState.classList.remove('hidden');
            tableBody.innerHTML = '';
            return;
        }

        tableContainer.classList.remove('hidden');
        emptyState.classList.add('hidden');

        let html = '';
        rows.forEach((r, idx) => {
            const rowBg = idx % 2 === 1 ? 'background:#f9fafb;' : '';
            const isLoss = r.profit < -0.005;
            const isReturnedAll = r.netQty <= 0;
            const profitBadge = isReturnedAll
                ? '<span class="px-2 py-0.5 bg-gray-100 text-gray-500 rounded-full text-[10px] font-bold">Returned</span>'
                : `<span class="px-2.5 py-1 rounded-full text-xs font-black ${isLoss ? 'bg-red-50 text-red-600 border border-red-100' : 'bg-emerald-50 text-emerald-700 border border-emerald-100'}">${r.profit < 0 ? '-Rs. ' : 'Rs. '}${Math.abs(Math.round(r.profit)).toLocaleString()}</span>`;
            const pctBadge = isReturnedAll
                ? '<span class="text-xs text-gray-400 font-bold">0%</span>'
                : `<span class="text-xs font-black ${isLoss ? 'text-red-600' : 'text-indigo-600'}">${r.profitPct >= 0 ? '+' : ''}${r.profitPct.toFixed(1)}%</span>`;

            html += `
                <tr class="hover:bg-emerald-50/30 transition" style="${rowBg}">
                    <td class="p-4 text-xs text-gray-500 font-mono font-bold">#${r.saleId}</td>
                    <td class="p-4 text-xs font-bold text-gray-500 font-mono whitespace-nowrap">${r.dateStr}</td>
                    <td class="p-4">
                        <div class="font-bold text-gray-800 text-xs">${r.customer}</div>
                        ${r.customerPhone ? `<div class="text-[10px] text-gray-400">${r.customerPhone}</div>` : ''}
                    </td>
                    <td class="p-4 text-center text-xs font-bold text-gray-700 whitespace-nowrap">
                        ${r.netQty % 1 === 0 ? r.netQty : r.netQty.toFixed(2)} <span class="text-[10px] text-gray-400 uppercase">${r.unitLabel}</span>
                        ${r.retQty > 0 ? `<div class="text-[9px] text-red-500 font-bold">(-${r.retQty % 1 === 0 ? r.retQty : r.retQty.toFixed(2)} ret)</div>` : ''}
                    </td>
                    <td class="p-4 text-right text-xs font-bold text-gray-500 whitespace-nowrap">Rs. ${Number(r.buyRate.toFixed(2)).toLocaleString()}</td>
                    <td class="p-4 text-right text-xs font-black text-teal-700 whitespace-nowrap">Rs. ${Number(r.sellRate.toFixed(2)).toLocaleString()}</td>
                    <td class="p-4 text-right text-xs font-bold text-gray-700 whitespace-nowrap">Rs. ${Math.round(r.revenue).toLocaleString()}</td>
                    <td class="p-4 text-right text-xs font-bold text-orange-600 whitespace-nowrap">Rs. ${Math.round(r.cost).toLocaleString()}</td>
                    <td class="p-4 text-right whitespace-nowrap">${profitBadge}</td>
                    <td class="p-4 text-right whitespace-nowrap">${pctBadge}</td>
                </tr>
            `;
        });
        tableBody.innerHTML = html;
    }

    function filterProfitModalRows() {
        const q = (document.getElementById('profitModalSearch').value || '').toLowerCase().trim();
        if (!q) {
            renderProfitModalTable(currentProfitRows);
            return;
        }
        const filtered = currentProfitRows.filter(r =>
            r.customer.toLowerCase().includes(q) ||
            r.saleId.toLowerCase().includes(q)
        );
        renderProfitModalTable(filtered);
    }

    function closeProductProfitModal() {
        document.getElementById('productProfitModal').classList.add('hidden');
        document.getElementById('productProfitModal').classList.remove('flex');
    }

    function printProductProfit() {
        const s = currentProfitSummary;
        const rowsHtml = document.getElementById('profitTableBody').innerHTML;
        const printWindow = window.open('', '_blank');
        printWindow.document.write('<html><head><title>Profit Report - ' + (s.productName || '') + '</title>');
        printWindow.document.write('<style>body{font-family:Arial,sans-serif;padding:24px;color:#111;} h2{margin:0 0 4px;} .sub{color:#666;font-size:12px;margin-bottom:16px;} .kpis{display:flex;gap:12px;margin-bottom:18px;flex-wrap:wrap;} .kpi{border:1px solid #e5e7eb;border-radius:8px;padding:10px 14px;min-width:120px;} .kpi-label{font-size:10px;color:#6b7280;text-transform:uppercase;font-weight:bold;} .kpi-val{font-size:15px;font-weight:bold;margin-top:2px;} table{width:100%;border-collapse:collapse;font-size:12px;} th,td{border:1px solid #e5e7eb;padding:8px;text-align:left;} th{background:#f9fafb;font-size:10px;text-transform:uppercase;}</style>');
        printWindow.document.write('</head><body>');
        printWindow.document.write('<h2>Profit Report: ' + (s.productName || '') + '</h2>');
        printWindow.document.write('<div class="sub">' + (s.subtitle || '') + ' | Printed: ' + new Date().toLocaleString() + '</div>');
        printWindow.document.write('<div class="kpis">' +
            '<div class="kpi"><div class="kpi-label">Net Sold</div><div class="kpi-val">' + document.getElementById('profitTotalQty').innerText + '</div></div>' +
            '<div class="kpi"><div class="kpi-label">Revenue</div><div class="kpi-val">' + document.getElementById('profitTotalRevenue').innerText + '</div></div>' +
            '<div class="kpi"><div class="kpi-label">Cost</div><div class="kpi-val">' + document.getElementById('profitTotalCost').innerText + '</div></div>' +
            '<div class="kpi"><div class="kpi-label">Total Profit</div><div class="kpi-val">' + document.getElementById('profitTotalAmount').innerText + '</div></div>' +
            '<div class="kpi"><div class="kpi-label">Profit %</div><div class="kpi-val">' + document.getElementById('profitOverallPct').innerText + '</div></div>' +
            '</div>');
        printWindow.document.write('<table><thead><tr><th>Sale #</th><th>Date</th><th>Customer</th><th>Net Qty</th><th>Buy Rate</th><th>Sell Rate</th><th>Revenue</th><th>Cost</th><th>Profit</th><th>Profit %</th></tr></thead><tbody>' + rowsHtml + '</tbody></table>');
        printWindow.document.write('<div style="margin-top:40px; border-top:1px solid #eee; padding-top:15px; text-align:center; font-size:9px; color:#aaa;"><p style="margin:0; font-weight:bold; color:#888;">Software Developed by Abdul Rafay</p><p style="margin:4px 0 0;">WhatsApp: 03000358189 / 03710273699</p></div>');
        printWindow.document.write('</body></html>');
        printWindow.document.close();
        setTimeout(() => { printWindow.print(); printWindow.close(); }, 400);
    }

    document.getElementById('productProfitModal').addEventListener('click', function(e) {
        if (e.target === this) closeProductProfitModal();
    });

    function showReturnDetailsModal(saleId, productId) {
        const p = products.find(x => x.id == productId);
        const sale = salesFull[saleId];
        const key = saleId + '_' + productId;
        let records = (returnsLookup && returnsLookup[key]) ? [...returnsLookup[key]] : [];

        // Fallback search across all returns
        if (records.length === 0 && returnsLookup) {
            Object.values(returnsLookup).forEach(list => {
                list.forEach(r => {
                    if (r.sale_id == saleId && r.product_id == productId) {
                        records.push(r);
                    }
                });
            });
        }

        // Sort returns descending by date/id
        records.sort((a, b) => {
            const da = (a.date || a.created_at || '').toString().trim();
            const db = (b.date || b.created_at || '').toString().trim();
            if (da !== db) return db.localeCompare(da);
            return (parseInt(b.return_id) || 0) - (parseInt(a.return_id) || 0);
        });

        const modal = document.getElementById('returnDetailsModal');
        const modalBody = document.getElementById('returnDetailsModalBody');
        const modalFooter = document.getElementById('returnDetailsModalFooter');
        const productTitle = document.getElementById('retModalProductTitle');

        productTitle.innerText = (p ? p.name : 'Product') + ' • Sale #' + saleId;

        let custId = sale ? (sale.customer_id || '') : '';
        let custName = sale ? (sale.customer_name || 'Walk-In Customer') : 'Walk-In Customer';
        let custPhone = sale ? (sale.customer_phone || '') : '';
        let custAddress = sale ? (sale.customer_address || '') : '';

        let html = '';
        let primaryCustomerId = custId;

        if (records.length > 0) {
            records.forEach(r => {
                if (r.customer_id) primaryCustomerId = r.customer_id;
                const cName = r.customer_name || custName;
                const cPhone = r.customer_phone || custPhone;
                const cAddress = r.customer_address || custAddress;
                const dateStr = r.date ? new Date(r.date).toLocaleDateString('en-GB', {day:'numeric', month:'short', year:'numeric'}) : (r.created_at ? r.created_at.substring(0, 10) : 'Recorded');

                html += `
                    <div class="p-5 rounded-3xl bg-gray-50/70 border border-red-100 shadow-sm space-y-4">
                        <div class="flex items-center justify-between border-b border-gray-200/60 pb-3">
                            <div class="flex items-center gap-2">
                                <span class="px-2.5 py-1 bg-red-500 text-white rounded-lg text-[10px] font-black uppercase tracking-wider shadow-sm">
                                    <i class="fas fa-undo-alt mr-1"></i> Return #${r.return_id}
                                </span>
                                <span class="text-xs font-mono font-bold text-gray-500">Invoice: #${r.sale_id}</span>
                            </div>
                            <div class="text-xs font-bold text-gray-500 font-mono flex items-center gap-1">
                                <i class="far fa-calendar-alt text-teal-600"></i> ${dateStr}
                            </div>
                        </div>

                        <!-- Customer Card -->
                        <div class="p-4 bg-white rounded-2xl border border-gray-100 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                            <div>
                                <div class="text-[9px] font-bold uppercase text-gray-400 tracking-wider">Customer Details</div>
                                <div class="text-sm font-black text-gray-800 flex items-center gap-1.5 mt-0.5">
                                    <i class="fas fa-user-circle text-teal-600 text-base"></i> ${cName}
                                </div>
                                ${cPhone ? `<div class="text-[11px] text-gray-500 font-mono mt-1"><i class="fas fa-phone-alt text-[9px] text-teal-500 mr-1"></i>${cPhone}</div>` : ''}
                                ${cAddress ? `<div class="text-[10px] text-gray-400 italic mt-0.5"><i class="fas fa-map-marker-alt text-[9px] text-orange-400 mr-1"></i>${cAddress}</div>` : ''}
                            </div>
                            ${r.customer_id ? `
                                <a href="customer_ledger.php?id=${r.customer_id}" class="px-3.5 py-2 bg-teal-50 hover:bg-teal-600 text-teal-700 hover:text-white rounded-xl text-xs font-black transition flex items-center gap-1.5 shadow-sm border border-teal-200 whitespace-nowrap self-start sm:self-auto">
                                    <i class="fas fa-file-invoice-dollar"></i> View Ledger <i class="fas fa-arrow-right text-[9px]"></i>
                                </a>
                            ` : ''}
                        </div>

                        <!-- Quantities & Refund -->
                        <div class="grid grid-cols-2 gap-3 text-center">
                            <div class="p-3 bg-red-100/50 rounded-2xl border border-red-200">
                                <div class="text-[9px] font-bold uppercase text-red-500 tracking-wider">Quantity Returned</div>
                                <div class="text-lg font-black text-red-600 mt-0.5">${r.quantity} ${p ? p.unit : 'Units'}</div>
                            </div>
                            <div class="p-3 bg-teal-100/50 rounded-2xl border border-teal-200">
                                <div class="text-[9px] font-bold uppercase text-teal-600 tracking-wider">Total Refunded</div>
                                <div class="text-lg font-black text-teal-700 mt-0.5">Rs. ${Math.round(r.total_price).toLocaleString()}</div>
                                <div class="text-[9px] text-gray-400 mt-0.5">@ Rs. ${r.price_per_unit.toLocaleString()} / unit</div>
                            </div>
                        </div>

                        ${r.remarks ? `
                            <div class="p-3 bg-amber-50 rounded-2xl border border-amber-200 text-xs text-amber-900">
                                <span class="font-bold"><i class="fas fa-comment-dots text-amber-500 mr-1"></i>Remarks:</span> ${r.remarks}
                            </div>
                        ` : ''}
                    </div>
                `;
            });
        } else {
            // Fallback if return was logged via sale_item returned_qty
            const si = saleItems.find(x => x.sale_id == saleId && x.product_id == productId);
            const retQty = si ? (parseFloat(si.returned_qty) || 0) : 0;
            const unitPrice = si ? (parseFloat(si.price_per_unit) || 0) : 0;
            const refundAmt = retQty * unitPrice;
            const saleDate = sale && sale.sale_date ? new Date(sale.sale_date).toLocaleDateString('en-GB', {day:'numeric', month:'short', year:'numeric'}) : 'Recorded';

            html = `
                <div class="p-5 rounded-3xl bg-gray-50/70 border border-red-100 shadow-sm space-y-4">
                    <div class="p-4 bg-white rounded-2xl border border-gray-100 shadow-sm flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                        <div>
                            <div class="text-[9px] font-bold uppercase text-gray-400 tracking-wider">Customer Details</div>
                            <div class="text-sm font-black text-gray-800 flex items-center gap-1.5 mt-0.5">
                                <i class="fas fa-user-circle text-teal-600 text-base"></i> ${custName}
                            </div>
                            ${custPhone ? `<div class="text-[11px] text-gray-500 font-mono mt-1"><i class="fas fa-phone-alt text-[9px] text-teal-500 mr-1"></i>${custPhone}</div>` : ''}
                        </div>
                        ${primaryCustomerId ? `
                            <a href="customer_ledger.php?id=${primaryCustomerId}" class="px-3.5 py-2 bg-teal-50 hover:bg-teal-600 text-teal-700 hover:text-white rounded-xl text-xs font-black transition flex items-center gap-1.5 shadow-sm border border-teal-200 whitespace-nowrap self-start sm:self-auto">
                                <i class="fas fa-file-invoice-dollar"></i> View Ledger <i class="fas fa-arrow-right text-[9px]"></i>
                            </a>
                        ` : ''}
                    </div>

                    <div class="grid grid-cols-2 gap-3 text-center">
                        <div class="p-3 bg-red-100/50 rounded-2xl border border-red-200">
                            <div class="text-[9px] font-bold uppercase text-red-500 tracking-wider">Quantity Returned</div>
                            <div class="text-lg font-black text-red-600 mt-0.5">${retQty} ${p ? p.unit : 'Units'}</div>
                        </div>
                        <div class="p-3 bg-teal-100/50 rounded-2xl border border-teal-200">
                            <div class="text-[9px] font-bold uppercase text-teal-600 tracking-wider">Refund Amount</div>
                            <div class="text-lg font-black text-teal-700 mt-0.5">Rs. ${Math.round(refundAmt).toLocaleString()}</div>
                        </div>
                    </div>
                </div>
            `;
        }

        modalBody.innerHTML = html;

        let footerHtml = `
            <button onclick="closeReturnDetailsModal()" class="px-5 py-2.5 bg-gray-100 hover:bg-gray-200 text-gray-700 rounded-xl text-xs font-bold transition">
                Close
            </button>
        `;
        if (primaryCustomerId) {
            footerHtml = `
                <a href="customer_ledger.php?id=${primaryCustomerId}" class="px-5 py-2.5 bg-teal-600 hover:bg-teal-700 text-white rounded-xl text-xs font-bold transition flex items-center gap-1.5 shadow-sm">
                    <i class="fas fa-user"></i> Open Customer Ledger
                </a>
            ` + footerHtml;
        }
        footerHtml = `
            <a href="return_history.php" class="px-5 py-2.5 bg-orange-50 hover:bg-orange-500 text-orange-600 hover:text-white border border-orange-200 rounded-xl text-xs font-bold transition flex items-center gap-1.5">
                <i class="fas fa-history"></i> Return History
            </a>
        ` + footerHtml;

        modalFooter.innerHTML = footerHtml;

        modal.classList.remove('hidden');
        modal.classList.add('flex');
    }

    function closeReturnDetailsModal() {
        const modal = document.getElementById('returnDetailsModal');
        modal.classList.add('hidden');
        modal.classList.remove('flex');
    }
</script>

<!-- Return Details Modal -->
<div id="returnDetailsModal" class="fixed inset-0 bg-black/60 backdrop-blur-md hidden z-[110] items-center justify-center p-4 no-print">
    <div class="bg-white rounded-[2.5rem] shadow-2xl max-w-lg w-full overflow-hidden transform transition-all animate-in fade-in zoom-in duration-200 border border-gray-100">
        <!-- Header -->
        <div class="p-6 bg-gradient-to-r from-red-50 to-orange-50 border-b border-red-100 flex items-center justify-between">
            <div class="flex items-center gap-3">
                <div class="w-10 h-10 rounded-2xl bg-red-500 text-white flex items-center justify-center shadow-md shadow-red-200">
                    <i class="fas fa-undo-alt text-base"></i>
                </div>
                <div>
                    <h3 class="text-lg font-black text-gray-800 tracking-tight">Return Transaction Details</h3>
                    <p class="text-[10px] text-red-600 font-bold uppercase tracking-wider" id="retModalProductTitle">Product Return</p>
                </div>
            </div>
            <button onclick="closeReturnDetailsModal()" class="w-10 h-10 flex items-center justify-center rounded-xl bg-white/80 text-gray-400 hover:text-red-600 hover:bg-white transition shadow-sm" title="Close">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <!-- Body -->
        <div class="p-6 space-y-4 max-h-[70vh] overflow-y-auto" id="returnDetailsModalBody">
            <!-- Dynamic Content -->
        </div>

        <!-- Footer Actions -->
        <div class="p-4 bg-gray-50 border-t border-gray-100 flex items-center justify-end gap-2" id="returnDetailsModalFooter">
            <!-- Dynamic Buttons -->
        </div>
    </div>
</div>

<!-- Reconcile Modal -->
<div id="reconcileModal" class="fixed inset-0 bg-black/60 backdrop-blur-md hidden z-[100] items-center justify-center p-4 no-print">
    <div class="bg-white rounded-[2.5rem] shadow-2xl max-w-5xl w-full max-h-[90vh] overflow-hidden transform transition-all animate-in fade-in zoom-in duration-300 flex flex-col">
        <!-- Sticky Header -->
        <div class="p-6 md:p-8 border-b border-gray-100 flex items-center justify-between bg-white z-10">
            <div>
                <h3 class="text-2xl font-black text-gray-800 tracking-tight flex items-center gap-3">
                    <span class="w-10 h-10 rounded-2xl bg-teal-50 text-teal-600 flex items-center justify-center text-lg shadow-sm border border-teal-100">
                        <i class="fas fa-sync-alt"></i>
                    </span>
                    Stock Reconciliation & Audit
                </h3>
                <p class="text-xs text-gray-400 font-medium mt-1">Compares lifetime movement logs (Restocks, Sales, Returns) against live POS inventory stock.</p>
            </div>
            <div class="flex items-center gap-3">
                <button onclick="syncAllDiscrepancies()" id="btnSyncAll" class="hidden px-5 py-2.5 bg-teal-600 text-white rounded-xl text-xs font-bold hover:bg-teal-700 transition shadow-md flex items-center gap-2 active:scale-95">
                    <i class="fas fa-magic"></i> Sync All Mismatched Items
                </button>
                <button onclick="closeReconcileModal()" class="w-11 h-11 flex items-center justify-center rounded-2xl bg-gray-50 text-gray-400 hover:bg-red-50 hover:text-red-500 transition shadow-sm border border-gray-100">
                    <i class="fas fa-times"></i>
                </button>
            </div>
        </div>

        <!-- Search & Stats Bar -->
        <div class="px-8 py-4 bg-gray-50/70 border-b border-gray-100 flex flex-wrap items-center justify-between gap-4">
            <div class="flex items-center gap-3">
                <div class="px-4 py-2 bg-white rounded-xl border border-gray-200/80 shadow-xs flex items-center gap-2">
                    <span class="text-[10px] font-bold uppercase text-gray-400">Total Checked:</span>
                    <span id="recTotalChecked" class="text-xs font-black text-gray-700">0</span>
                </div>
                <div class="px-4 py-2 bg-white rounded-xl border border-gray-200/80 shadow-xs flex items-center gap-2">
                    <span class="text-[10px] font-bold uppercase text-gray-400">Mismatched:</span>
                    <span id="recTotalMismatched" class="text-xs font-black text-orange-600">0</span>
                </div>
            </div>
            <div class="w-72 relative">
                <span class="absolute inset-y-0 left-0 flex items-center pl-3 text-gray-400">
                    <i class="fas fa-search text-xs"></i>
                </span>
                <input type="text" id="recSearchInput" oninput="filterReconcileList()" placeholder="Search mismatched product..." class="w-full pl-9 pr-4 py-2 bg-white border border-gray-200 rounded-xl text-xs font-bold focus:ring-2 focus:ring-teal-500 outline-none">
            </div>
        </div>

        <!-- Modal Body / Table -->
        <div class="overflow-y-auto p-6 md:p-8 flex-1" id="reconcileModalBody">
            <div id="recLoading" class="py-16 text-center">
                <i class="fas fa-circle-notch fa-spin text-3xl text-teal-600"></i>
                <p class="text-xs font-bold text-gray-400 uppercase tracking-widest mt-4">Auditing all products & logs...</p>
            </div>
            
            <div id="recEmpty" class="hidden py-16 text-center">
                <div class="w-16 h-16 bg-emerald-50 text-emerald-600 rounded-2xl flex items-center justify-center mx-auto mb-4 border border-emerald-100">
                    <i class="fas fa-check-circle text-2xl"></i>
                </div>
                <h4 class="text-base font-black text-gray-800">100% In Sync!</h4>
                <p class="text-xs text-gray-400 mt-1">All products perfectly match their transaction logs. No discrepancies found.</p>
            </div>

            <div id="recTableContainer" class="hidden rounded-2xl border border-gray-100 overflow-hidden shadow-sm bg-white">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="bg-gray-50 text-[10px] uppercase font-black tracking-widest text-gray-400 border-b border-gray-100">
                            <th class="p-4">Product Details</th>
                            <th class="p-4 text-center text-blue-600">Total IN</th>
                            <th class="p-4 text-center text-orange-600">Total OUT</th>
                            <th class="p-4 text-center text-teal-700 font-black">Logged Balance</th>
                            <th class="p-4 text-center text-gray-700 font-black">POS Live Stock</th>
                            <th class="p-4 text-center text-red-600">Drift / Diff</th>
                            <th class="p-4 text-center">Action</th>
                        </tr>
                    </thead>
                    <tbody id="recTableBody" class="divide-y divide-gray-50 text-xs font-medium">
                        <!-- JS Rendered -->
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</div>

<script>
    var recModalEl = document.getElementById('reconcileModal');
    if (recModalEl) {
        recModalEl.addEventListener('click', function(e) {
            if (e.target === this) closeReconcileModal();
        });
    }
</script>

<?php include '../includes/footer.php'; ?>
