<?php
require_once '../includes/db.php';
require_once '../includes/functions.php';

requireLogin();

$pageTitle = "Restock History";
include '../includes/header.php';

$restocks = readCSV('restocks');
$dealers = readCSV('dealers');
usort($dealers, function($a, $b) { return strcasecmp($a['name'], $b['name']); });


// Sort by Date descending, then by ID descending
usort($restocks, function($a, $b) {
    $dateA = $a['date'] ?? '';
    $dateB = $b['date'] ?? '';
    if ($dateA != $dateB) {
        return strcmp($dateB, $dateA);
    }
    return (int)($b['id'] ?? 0) - (int)($a['id'] ?? 0);
});

// Pre-format current stock for each product (plain text for JS)
$products = readCSV('products');
$product_map = [];
foreach ($products as $p) {
    $product_map[$p['id']] = $p;
}
$restock_current_stock = []; // product_id => formatted string
foreach ($product_map as $pid => $p) {
    $qty = (float)$p['stock_quantity'];
    $unit = $p['unit'] ?? 'Units';
    $hierarchy = getUnitHierarchy($unit);
    if (count($hierarchy) <= 1) {
        $restock_current_stock[$pid] = ($qty == (int)$qty ? (int)$qty : round($qty,2)) . ' ' . $unit;
    } else {
        $remaining = $qty;
        $parts = [];
        foreach ($hierarchy as $u) {
            $m = getBaseMultiplier($u['id'], $p);
            $count = floor($remaining / $m);
            if ($count > 0) {
                $parts[] = $count . ' ' . $u['name'];
                $remaining = fmod($remaining, $m);
            }
        }
        if (empty($parts)) {
            $restock_current_stock[$pid] = '0 ' . $unit;
        } else {
            if ($remaining > 0) {
                $base_unit = end($hierarchy)['name'];
                $parts[] = round($remaining, 2) . ' ' . $base_unit;
            }
            $restock_current_stock[$pid] = implode(', ', $parts);
        }
    }
}

// Compute Stock at Time of Restock (Before + Added = After) per restock entry
$sales_date_map = [];
foreach (readCSV('sales') as $_s) {
    $sales_date_map[$_s['id']] = trim($_s['sale_date'] ?? '');
}
$all_sale_items_rh = readCSV('sale_items');
$all_dealer_returns_rh = readCSV('dealer_returns');

$events_by_pid = [];
foreach ($restocks as $_r) {
    $pid = $_r['product_id'] ?? '';
    if (!isset($product_map[$pid])) continue;
    $p = $product_map[$pid];
    $ru = !empty($_r['unit']) ? $_r['unit'] : ($p['unit'] ?? '');
    $delta = (float)$_r['quantity'] * getBaseMultiplier($ru, $p);
    $ts_str = trim($_r['created_at'] ?? '') ?: (trim($_r['date'] ?? '') . ' 00:00:00');
    $events_by_pid[$pid][] = [
        'ts' => strtotime($ts_str) ?: 0,
        'kind' => 0, // restock
        'id' => (string)$_r['id'],
        'delta' => $delta
    ];
}
foreach ($all_sale_items_rh as $_si) {
    $pid = $_si['product_id'] ?? '';
    if (!isset($product_map[$pid]) || !isset($sales_date_map[$_si['sale_id']])) continue;
    $p = $product_map[$pid];
    $su = !empty($_si['unit']) ? $_si['unit'] : ($p['unit'] ?? '');
    $mult = getBaseMultiplier($su, $p);
    $net = max(0, (float)$_si['quantity'] - (float)($_si['returned_qty'] ?? 0)) * $mult;
    if ($net <= 0) continue;
    $events_by_pid[$pid][] = [
        'ts' => strtotime($sales_date_map[$_si['sale_id']]) ?: 0,
        'kind' => 1,
        'id' => (string)($_si['id'] ?? ''),
        'delta' => -$net
    ];
}
foreach ($all_dealer_returns_rh as $_dr) {
    $pid = $_dr['product_id'] ?? '';
    if (!isset($product_map[$pid])) continue;
    $p = $product_map[$pid];
    $dru = !empty($_dr['unit']) ? $_dr['unit'] : ($p['unit'] ?? '');
    $delta = (float)$_dr['quantity'] * getBaseMultiplier($dru, $p);
    $ts_str = trim($_dr['created_at'] ?? '') ?: (trim($_dr['date'] ?? '') . ' 00:00:00');
    $events_by_pid[$pid][] = [
        'ts' => strtotime($ts_str) ?: 0,
        'kind' => 2,
        'id' => (string)($_dr['id'] ?? ''),
        'delta' => -$delta
    ];
}

$restock_snapshots = [];
foreach ($events_by_pid as $pid => $evs) {
    usort($evs, function ($a, $b) {
        if ($a['ts'] !== $b['ts']) return $a['ts'] <=> $b['ts'];
        if ($a['kind'] !== $b['kind']) return $a['kind'] <=> $b['kind'];
        return (int)$a['id'] <=> (int)$b['id'];
    });
    $running = (float)($product_map[$pid]['stock_quantity'] ?? 0);
    for ($i = count($evs) - 1; $i >= 0; $i--) {
        $ev = $evs[$i];
        $after = $running;
        $before = $after - $ev['delta'];
        if ($ev['kind'] === 0) {
            $restock_snapshots[$ev['id']] = [
                'before' => round($before, 2),
                'added'  => round($ev['delta'], 2),
                'after'  => round($after, 2)
            ];
        }
        $running = $before;
    }
}

foreach ($restocks as &$_r) {
    $pid = $_r['product_id'] ?? '';
    $p = $product_map[$pid] ?? null;
    $base_unit = $p ? ($p['unit'] ?? 'Units') : 'Units';
    if ($p && !empty($p['unit'])) {
        $h = getUnitHierarchy($p['unit']);
        if (!empty($h)) $base_unit = end($h)['name'];
    }
    $snap = $restock_snapshots[(string)($_r['id'] ?? '')] ?? null;
    $_r['_stock_before'] = $snap ? $snap['before'] : null;
    $_r['_stock_added']  = $snap ? $snap['added'] : (float)($_r['quantity'] ?? 0);
    $_r['_stock_after']  = $snap ? $snap['after'] : null;
    $_r['_base_unit']    = $base_unit;
}
unset($_r);
?>

<div class="mb-6 flex flex-col md:flex-row justify-between items-start md:items-center gap-4">
    <div>
        <h2 class="text-2xl font-bold text-gray-800">Restock Logs</h2>
        <p class="text-sm text-gray-500">Track all inventory replenishment activities and costs.</p>
    </div>
    <a href="inventory.php" class="bg-teal-600 text-white px-6 py-2 rounded-xl hover:bg-teal-700 transition shadow-lg flex items-center w-full md:w-auto justify-center">
        <i class="fas fa-boxes mr-2"></i> Go to Inventory
    </a>
</div>

<!-- Filters -->
<div class="mb-6 bg-white p-4 rounded-xl shadow-sm border border-gray-100">
    <form class="flex flex-wrap items-end gap-3">
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">Quick Range</label>
            <select onchange="applyQuickDate(this.value)" class="p-2 border rounded-lg text-sm focus:ring-2 focus:ring-teal-500 outline-none w-32">
                <option value="">Custom</option>
                <option value="today">Today</option>
                <option value="this_month">This Month</option>
                <option value="last_month">Last Month</option>
                <option value="last_90">Last 90 Days</option>
                <option value="last_year">Last 1 Year</option>
            </select>
        </div>
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">Search Product</label>
            <input type="text" id="productSearch" onkeyup="renderTable()" placeholder="Search by product name..." class="p-2 border rounded-lg text-sm focus:ring-2 focus:ring-teal-500 outline-none w-48">
        </div>
        <div>
            <label class="block text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">From Date</label>
            <input type="date" id="dateFrom" onchange="renderTable()" value="" class="p-2 border rounded-lg text-sm focus:ring-2 focus:ring-teal-500 outline-none">
        </div>
        <div>
            <label class="block text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">To Date</label>
            <input type="date" id="dateTo" onchange="renderTable()" value="" class="p-2 border rounded-lg text-sm focus:ring-2 focus:ring-teal-500 outline-none">
        </div>
        <div>
            <label class="block text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">&nbsp;</label>
            <button type="button" onclick="clearFilters()" class="px-4 py-2 bg-gray-100 text-gray-500 rounded-lg text-sm font-bold hover:bg-gray-200 transition h-[38px] flex items-center border">
                CLEAR
            </button>
        </div>
        
        <div class="flex gap-2">
            <button onclick="printReport()" type="button" class="bg-blue-600 text-white px-4 py-2 rounded-lg hover:bg-blue-700 transition shadow-md font-bold text-sm h-[38px] flex items-center">
                <i class="fas fa-print mr-2"></i> Print / Save PDF
            </button>
            <a href="restock_history.php" class="bg-gray-100 text-gray-600 px-4 py-2 rounded-lg hover:bg-gray-200 transition text-sm h-[38px] flex items-center">Reset</a>
        </div>
    </form>
    <script>
    function applyQuickDate(type) {
        const today = new Date();
        let start, end;
        
        if (type === 'today') {
            start = new Date();
            end = new Date();
        } else if (type === 'this_month') {
            start = new Date(today.getFullYear(), today.getMonth(), 1);
            end = new Date(today.getFullYear(), today.getMonth() + 1, 0);
        } else if (type === 'last_month') {
            start = new Date(today.getFullYear(), today.getMonth() - 1, 1);
            end = new Date(today.getFullYear(), today.getMonth(), 0);
        } else if (type === 'last_90') {
            end = new Date();
            start = new Date();
            start.setDate(today.getDate() - 90);
        } else if (type === 'last_year') {
            end = new Date();
            start = new Date();
            start.setFullYear(today.getFullYear() - 1);
        } else {
            return;
        }
        
        const fmt = d => d.toISOString().split('T')[0];
        document.getElementById('dateFrom').value = fmt(start);
        document.getElementById('dateTo').value = fmt(end);
        renderTable();
    }

    function clearFilters() {
        document.getElementById('dateFrom').value = '';
        document.getElementById('dateTo').value = '';
        document.getElementById('productSearch').value = '';
        const quickRange = document.querySelector('select[onchange^="applyQuickDate"]');
        if(quickRange) quickRange.value = '';
        renderTable();
    }
    </script>
</div>

<div class="bg-white rounded-[2rem] shadow-xl border border-gray-100 overflow-hidden">
    <div id="restockPaginationTop" class="px-6 py-4 bg-white border-b border-gray-100 italic-normal"></div>
    <div class="overflow-x-auto">
        <table class="w-full text-left border-collapse">
            <thead>
                <tr class="bg-teal-700 text-white text-xs uppercase tracking-widest font-black">
                    <th class="p-6 w-12 text-center">Sno#</th>
                    <th class="p-6">Date</th>
                    <th class="p-6">Product</th>
                    <th class="p-6">Expiry & Remarks</th>
                    <th class="p-6">Stock at Restock</th>
                    <th class="p-6">Current Stock</th>
                    <th class="p-6">Purchase Cost</th>
                    <th class="p-6">Selling Rate</th>
                    <th class="p-6">Dealer / Supplier</th>
                    <th class="p-6 text-right">Paid Amount</th>
                    <th class="p-6 text-center">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-100 italic-rows" id="restockBody">
                <!-- JS Rendered -->
            </tbody>
        </table>
    </div>
    <div id="restockPagination" class="px-6 py-4 bg-gray-50 border-t border-gray-100 italic-normal"></div>
</div>

<style>
    .italic-normal { font-style: normal !important; }
</style>

<style>
    .italic-rows tr td { font-style: normal; }
    .italic-rows .line-through { font-style: italic; }
</style>

<!-- Printable Area -->
<div id="printableArea" class="hidden">
    <div style="padding: 40px; font-family: sans-serif;">
        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #0d9488; padding-bottom: 20px; margin-bottom: 30px;">
            <div>
                <h1 style="color: #0f766e; margin: 0; font-size: 28px;"><?= getSetting('business_name', 'Fashion Shines') ?></h1>
                <p style="color: #666; margin: 5px 0 0 0;">Inventory Restock History Report</p>
            </div>
            <div style="text-align: right;">
                <h2 style="margin: 0; color: #333;">Summary Report</h2>
                <p style="color: #888; margin: 5px 0 0 0;">Generated on: <?= date('d M Y, h:i A') ?></p>
            </div>
        </div>

        <table style="width: 100%; border-collapse: collapse; margin-top: 10px;">
            <thead>
                <tr style="background: #0f766e; color: #fff;">
                    <th style="padding: 10px; text-align: left; border: 1px solid #ddd; font-size: 11px;">Date</th>
                    <th style="padding: 10px; text-align: left; border: 1px solid #ddd; font-size: 11px;">Product</th>
                    <th style="padding: 10px; text-align: left; border: 1px solid #ddd; font-size: 11px;">Stock at Restock</th>
                    <th style="padding: 10px; text-align: left; border: 1px solid #ddd; font-size: 11px;">Purchase Cost</th>
                    <th style="padding: 10px; text-align: left; border: 1px solid #ddd; font-size: 11px;">Dealer</th>
                    <th style="padding: 10px; text-align: right; border: 1px solid #ddd; font-size: 11px;">Paid Amount</th>
                </tr>
            </thead>
            <tbody id="printBody">
                <!-- JS Populated -->
            </tbody>
            <tfoot>
                <tr style="background: #f9fafb; font-weight: bold;">
                    <td colspan="5" style="padding: 10px; border: 1px solid #ddd; text-align: right; font-size: 11px;">Total amount paid in this period:</td>
                    <td id="printFooterTotal" style="padding: 10px; border: 1px solid #ddd; text-align: right; color: #0f766e; font-size: 16px;">Rs. 0</td>
                </tr>
            </tfoot>
        </table>

        <div style="border-top: 1px solid #ddd; margin-top: 30px; padding-top: 10px; text-align: center; font-size: 10px; color: #888;">
            <p style="margin: 0; font-weight: bold;">Software by Abdul Rafay</p>
            <p style="margin: 5px 0 0 0;">WhatsApp: 03000358189 / 03710273699</p>
        </div>
    </div>
</div>

<!-- Hidden Delete Form -->
<form id="deleteRestockForm" action="../actions/delete_restock.php" method="POST" style="display:none;">
    <input type="hidden" name="restock_id" id="deleteRestockId">
</form>

<?php 
include '../includes/footer.php'; 
echo '</main></div>';
?>

<!-- Edit Restock Modal -->
<div id="editRestockModal" class="fixed inset-0 bg-black/60 backdrop-blur-sm hidden z-[100] items-center justify-center p-4">
    <div class="bg-white rounded-[2rem] shadow-2xl max-w-2xl w-full max-h-[90vh] overflow-y-auto transform transition-all animate-in fade-in zoom-in duration-200">
        <div class="sticky top-0 bg-white p-6 border-b border-gray-100 flex items-center justify-between z-10">
            <div>
                <h3 class="text-xl font-bold text-gray-800">Edit Restock Entry</h3>
                <p class="text-[10px] text-gray-400 font-bold uppercase tracking-widest mt-1">Update record details</p>
            </div>
            <button onclick="closeEditModal()" class="w-10 h-10 flex items-center justify-center rounded-xl bg-gray-50 text-gray-400 hover:bg-red-50 hover:text-red-500 transition-all">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <form action="../actions/edit_restock.php" method="POST" class="p-6">
            <input type="hidden" name="restock_id" id="edit_restock_id">
            
            <div class="mb-6 p-4 bg-teal-50 rounded-2xl border border-teal-100 flex items-center justify-between">
                <div>
                    <span id="edit_product_id_display" class="text-[10px] font-black text-teal-600 bg-teal-100 px-2 py-0.5 rounded-full">#ID</span>
                    <h4 id="edit_product_name_display" class="text-sm font-bold text-teal-800 mt-1">Product Name</h4>
                </div>
                <i class="fas fa-boxes text-teal-200 text-3xl"></i>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                <div class="space-y-1">
                    <label class="text-[10px] font-bold text-gray-400 uppercase ml-1">Quantity Added</label>
                    <input type="number" step="any" name="quantity" id="edit_quantity" required class="w-full p-3 bg-gray-50 border border-gray-100 rounded-xl text-sm font-bold focus:ring-2 focus:ring-teal-500 outline-none transition-all">
                </div>
                <div class="space-y-1">
                    <label class="text-[10px] font-bold text-gray-400 uppercase ml-1">Restock Date</label>
                    <input type="date" name="date" id="edit_date" required class="w-full p-3 bg-gray-50 border border-gray-100 rounded-xl text-sm font-bold focus:ring-2 focus:ring-teal-500 outline-none transition-all">
                </div>
                <div class="space-y-1">
                    <label class="text-[10px] font-bold text-gray-400 uppercase ml-1">Buy Price (Each)</label>
                    <input type="number" step="any" name="new_buy_price" id="edit_new_buy_price" required class="w-full p-3 bg-gray-50 border border-gray-100 rounded-xl text-sm font-bold focus:ring-2 focus:ring-teal-500 outline-none transition-all">
                </div>
                <div class="space-y-1">
                    <label class="text-[10px] font-bold text-gray-400 uppercase ml-1">Sell Price (New)</label>
                    <input type="number" step="any" name="new_sell_price" id="edit_new_sell_price" required class="w-full p-3 bg-gray-50 border border-gray-100 rounded-xl text-sm font-bold focus:ring-2 focus:ring-teal-500 outline-none transition-all">
                </div>
                <div class="space-y-1">
                    <label class="text-[10px] font-bold text-gray-400 uppercase ml-1">Dealer / Supplier</label>
                    <select name="dealer_id" id="edit_dealer_id" required class="w-full p-3 bg-gray-50 border border-gray-100 rounded-xl text-sm font-bold focus:ring-2 focus:ring-teal-500 outline-none transition-all">
                        <option value="OPEN_MARKET">Open Market</option>
                        <?php foreach($dealers as $d): ?>
                            <option value="<?= $d['id'] ?>"><?= $d['name'] ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="space-y-1">
                    <label class="text-[10px] font-bold text-gray-400 uppercase ml-1">Paid Amount</label>
                    <input type="number" step="any" name="amount_paid" id="edit_amount_paid" required class="w-full p-3 bg-gray-50 border border-gray-100 rounded-xl text-sm font-bold focus:ring-2 focus:ring-teal-500 outline-none transition-all">
                </div>
                <div class="space-y-1">
                    <label class="text-[10px] font-bold text-gray-400 uppercase ml-1">Expiry Date</label>
                    <input type="date" name="expiry_date" id="edit_expiry_date" class="w-full p-3 bg-gray-50 border border-gray-100 rounded-xl text-sm font-bold focus:ring-2 focus:ring-teal-500 outline-none transition-all">
                </div>
                <div class="space-y-1">
                    <label class="text-[10px] font-bold text-gray-400 uppercase ml-1">Remarks</label>
                    <input type="text" name="remarks" id="edit_remarks" class="w-full p-3 bg-gray-50 border border-gray-100 rounded-xl text-sm font-bold focus:ring-2 focus:ring-teal-500 outline-none transition-all">
                </div>
            </div>

            <div class="mt-8 flex gap-3">
                <button type="button" onclick="closeEditModal()" class="flex-1 px-6 py-3 bg-gray-50 text-gray-500 font-bold rounded-xl hover:bg-gray-100 transition-all active:scale-95">Cancel</button>
                <button type="submit" class="flex-1 px-6 py-3 bg-teal-600 text-white font-bold rounded-xl hover:bg-teal-700 shadow-lg shadow-teal-900/20 transition-all active:scale-95">Save Changes</button>
            </div>
        </form>
    </div>
</div>

<script>
    const allRestocks = <?= json_encode($restocks) ?>;
    const productCurrentStock = <?= json_encode($restock_current_stock) ?>; // product_id => formatted string
    let currentPage_Restock = 1;
    const pageSize_Restock = 200;

    const formatCurrency = (amount) => {
        return 'Rs.' + new Intl.NumberFormat('en-US').format(amount);
    };

    const fmtQty = (v) => {
        const n = parseFloat(v) || 0;
        return Number.isInteger(n) ? n : parseFloat(n.toFixed(2));
    };

    function renderTable() {
        const dateFromVal = document.getElementById('dateFrom').value;
        const dateToVal = document.getElementById('dateTo').value;
        const searchVal = document.getElementById('productSearch').value.toLowerCase();
        
        let filtered = allRestocks.filter(r => {
            const rDate = (r.date || "").substring(0, 10);
            const pName = (r.product_name || "").toLowerCase();
            const dName = (r.dealer_name || "").toLowerCase();

            if (dateFromVal && rDate < dateFromVal) return false;
            if (dateToVal && rDate > dateToVal) return false;
            if (searchVal && !(pName.includes(searchVal) || dName.includes(searchVal))) return false;
            return true;
        });

        const body = document.getElementById('restockBody');
        const printBody = document.getElementById('printBody');

        // Pagination
        const totalItems = filtered.length;
        const paginated = Pagination.paginate(filtered, currentPage_Restock, pageSize_Restock);

        let html = '';
        let printHtml = '';
        let totalPaid = 0;

        if (totalItems === 0) {
            html = '<tr><td colspan="10" class="p-20 text-center text-gray-300"><i class="fas fa-history text-6xl mb-4 opacity-20"></i><p class="font-medium">No restock history found for this period.</p></td></tr>';
            printHtml = '<tr><td colspan="6" style="padding: 20px; text-align: center; color: #999;">No records found.</td></tr>';
            renderRestockPagination(0);
        } else {
            paginated.forEach((log, index) => {
                const sn = (currentPage_Restock - 1) * pageSize_Restock + index + 1;                const paid = parseFloat(log.amount_paid || 0);
                totalPaid += paid;

                const dateDisplay = log.date ? new Date(log.date).toLocaleDateString('en-GB', {day:'numeric', month:'short', year:'numeric'}) : '-';
                const timeDisplay = log.created_at ? new Date(log.created_at).toLocaleTimeString([], {hour: '2-digit', minute:'2-digit'}) : '';

                const expiryHtml = log.expiry_date ? 
                    `<div class="text-xs text-red-500 font-bold mb-1"><i class="far fa-calendar-alt mr-1"></i> Exp: ${new Date(log.expiry_date).toLocaleDateString('en-GB', {day:'numeric', month:'short', year:'numeric'})}</div>` : 
                    `<div class="text-[10px] text-gray-400 font-black uppercase tracking-widest mb-1 opacity-60">No Expiry</div>`;
                
                const remarksHtml = log.remarks ? 
                    `<div class="text-xs text-gray-600 bg-gray-50 p-1.5 rounded border border-gray-100 inline-block max-w-[200px] truncate" title="${log.remarks}"><i class="fas fa-sticky-note mr-1 text-teal-500"></i> ${log.remarks}</div>` : 
                    '';

                const totalBill = parseFloat(log.new_buy_price || 0) * parseFloat(log.quantity || 0);

                const hasSnap = log._stock_before !== null && log._stock_before !== undefined && log._stock_after !== null && log._stock_after !== undefined;
                const beforeQty = hasSnap ? fmtQty(log._stock_before) : '-';
                const addedQty = fmtQty(hasSnap ? log._stock_added : log.quantity);
                const afterQty = hasSnap ? fmtQty(log._stock_after) : '-';
                const unitLbl = log._base_unit || '';

                const qtyCellHtml = hasSnap
                    ? `<div class="inline-flex flex-col items-start">
                           <div class="inline-flex items-center gap-1 px-3 py-1 bg-gray-50 border border-gray-200 rounded-full text-xs font-bold shadow-sm whitespace-nowrap">
                               <span class="text-gray-600">${beforeQty}</span>
                               <span class="text-green-600 font-black">+${addedQty}</span>
                               <span class="text-gray-400">=</span>
                               <span class="text-teal-700 font-black">${afterQty}</span>
                           </div>
                           <span class="text-[10px] text-gray-400 font-semibold mt-1 pl-1">${beforeQty} &rarr; ${afterQty} ${unitLbl}</span>
                       </div>`
                    : `<span class="px-3 py-1 bg-green-50 text-green-600 rounded-full font-bold text-sm shadow-sm">+${fmtQty(log.quantity)}</span>`;

                const currStockStr = productCurrentStock[log.product_id] || '-';

                html += `<tr class="hover:bg-teal-50/30 transition">
                    <td class="p-6 text-center text-xs font-mono text-gray-400 italic">${sn}</td>
                    <td class="p-6 text-sm font-medium text-gray-500 font-mono">${dateDisplay}<br><span class="text-[10px] opacity-50">${timeDisplay}</span></td>
                    <td class="p-6">
                        <span class="font-bold text-gray-800 block">${log.product_name || 'Unknown Product'}</span>
                        <span class="text-[10px] text-gray-400 font-bold uppercase">ID: ${log.product_id}</span>
                    </td>
                    <td class="p-6">${expiryHtml}${remarksHtml}</td>
                    <td class="p-6">${qtyCellHtml}</td>
                    <td class="p-6">
                        <span class="px-3 py-1 bg-teal-50 text-teal-700 font-bold text-xs rounded-full border border-teal-100">${currStockStr}</span>
                    </td>
                    <td class="p-6">
                        <div class="text-gray-800 font-bold text-sm">${formatCurrency(parseFloat(log.new_buy_price || 0))}</div>
                        <div class="text-[10px] text-gray-400 line-through italic">Prev: ${formatCurrency(parseFloat(log.old_buy_price || 0))}</div>
                    </td>
                    <td class="p-6 text-teal-600 font-bold text-sm">${formatCurrency(parseFloat(log.new_sell_price || 0))}</td>
                    <td class="p-6">
                        ${log.dealer_id && log.dealer_id !== 'OPEN_MARKET' ? 
                            `<a href="dealer_ledger.php?id=${log.dealer_id}" class="flex items-center gap-2 text-sm font-bold text-teal-600 hover:text-teal-800 transition">
                                <i class="fas fa-truck text-teal-400"></i>${log.dealer_name}
                             </a>` : 
                            (log.dealer_name ? `<span class="flex items-center gap-2 text-sm font-semibold text-gray-700 italic opacity-70"><i class="fas fa-shopping-cart text-gray-300"></i>${log.dealer_name}</span>` : '<span class="text-xs text-gray-400 italic">Self Stock</span>')
                        }
                    </td>
                    <td class="p-6 text-right">
                        <div class="flex flex-col">
                            <span class="text-[10px] font-bold text-gray-400 uppercase tracking-tighter">Total: ${formatCurrency(totalBill)}</span>
                            ${log.amount_paid !== '' ? `<span class="font-black text-gray-800">Paid: ${formatCurrency(paid)}</span>` : '<span class="text-gray-300 font-bold">-</span>'}
                        </div>
                    </td>
                    <td class="p-6 text-center whitespace-nowrap">
                        <button onclick='openEditModal(${JSON.stringify(log).replace(/'/g, "&apos;")})' class="text-teal-600 hover:text-teal-800 hover:bg-teal-50 p-2 rounded-lg transition mr-1"><i class="fas fa-edit"></i></button>
                        <button onclick="confirmDeleteRestock(${log.id})" class="text-red-500 hover:text-red-700 hover:bg-red-50 p-2 rounded-lg transition"><i class="fas fa-trash-alt"></i></button>
                    </td>
                </tr>`;

                printHtml += `<tr>
                    <td style="padding: 8px; border: 1px solid #ddd; font-size: 11px;">${dateDisplay}</td>
                    <td style="padding: 8px; border: 1px solid #ddd; font-size: 11px; font-weight: 600;">${log.product_name}</td>
                    <td style="padding: 8px; border: 1px solid #ddd; font-size: 11px; text-align: center;">
                        ${hasSnap ? `${beforeQty} + ${addedQty} = <strong>${afterQty}</strong> ${unitLbl}` : `+${fmtQty(log.quantity)}`}
                    </td>
                    <td style="padding: 8px; border: 1px solid #ddd; font-size: 11px;">${formatCurrency(parseFloat(log.new_buy_price))}</td>
                    <td style="padding: 8px; border: 1px solid #ddd; font-size: 11px;">${log.dealer_name || 'Self'}</td>
                    <td style="padding: 8px; border: 1px solid #ddd; font-size: 11px; text-align: right;">
                        <div style="font-size: 9px; color: #777;">Bill: ${formatCurrency(totalBill)}</div>
                        <div style="font-weight: bold; color: #333;">Paid: ${formatCurrency(paid)}</div>
                    </td>
                </tr>`;
            });
        }

        body.innerHTML = html;
        printBody.innerHTML = printHtml;
        renderRestockPagination(totalItems);
        document.getElementById('printFooterTotal').innerText = formatCurrency(totalPaid);
    }

    function changePage_Restock(page) {
        currentPage_Restock = page;
        renderTable();
        document.querySelector('.bg-white.rounded-\\[2rem\\]').scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    function renderRestockPagination(totalItems) {
        Pagination.render('restockPaginationTop', totalItems, currentPage_Restock, pageSize_Restock, changePage_Restock);
        Pagination.render('restockPagination', totalItems, currentPage_Restock, pageSize_Restock, changePage_Restock);
        const topFlex = document.querySelector('#restockPaginationTop .flex');
        if (topFlex) topFlex.classList.remove('mt-6');
    }

    function printReport() {
        const content = document.getElementById('printableArea').innerHTML;
        const printWindow = window.open('', '_blank');
        printWindow.document.write('<html><head><title>Restock Report</title><link rel="icon" type="image/png" href="../assets/img/favicon.png"><style>body { font-family: sans-serif; }</style></head><body>');
        printWindow.document.write(content);
        printWindow.document.write('</body></html>');
        printWindow.document.close();
        printWindow.focus();
        setTimeout(() => { printWindow.print(); printWindow.close(); }, 500);
    }

    function confirmDeleteRestock(id) {
        showConfirm('Are you sure you want to revert this restock? \n\nThis will:\n1. Remove the added quantity from stock.\n2. Revert the Average Buy Price.\n3. Delete any linked Dealer Transactions.', () => {
            document.getElementById('deleteRestockId').value = id;
            document.getElementById('deleteRestockForm').submit();
        }, 'Revert Restock');
    }

    function openEditModal(log) {
        document.getElementById('edit_restock_id').value = log.id;
        document.getElementById('edit_product_id_display').innerText = '#' + log.product_id;
        document.getElementById('edit_product_name_display').innerText = log.product_name;
        document.getElementById('edit_quantity').value = log.quantity;
        document.getElementById('edit_new_buy_price').value = log.new_buy_price;
        document.getElementById('edit_new_sell_price').value = log.new_sell_price;
        document.getElementById('edit_dealer_id').value = log.dealer_id || 'OPEN_MARKET';
        document.getElementById('edit_amount_paid').value = log.amount_paid;
        document.getElementById('edit_date').value = (log.date || '').substring(0, 10);
        document.getElementById('edit_expiry_date').value = log.expiry_date || '';
        document.getElementById('edit_remarks').value = log.remarks || '';
        
        document.getElementById('editRestockModal').classList.remove('hidden');
        document.getElementById('editRestockModal').classList.add('flex');
    }

    function closeEditModal() {
        document.getElementById('editRestockModal').classList.add('hidden');
        document.getElementById('editRestockModal').classList.remove('flex');
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.getElementById('dateFrom').addEventListener('change', () => { currentPage_Restock = 1; renderTable(); });
        document.getElementById('dateTo').addEventListener('change', () => { currentPage_Restock = 1; renderTable(); });
        renderTable();
    });
</script>
</body></html>
