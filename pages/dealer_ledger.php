<?php
require_once '../includes/db.php';
require_once '../includes/functions.php';

requireLogin();

if (!isset($_GET['id'])) {
    redirect('dealers.php');
}

$dealer_id = $_GET['id'];

// RBAC Check: Ensure Dealer only views their own ledger
if (isRole('Dealer') && $dealer_id !== ($_SESSION['related_id'] ?? '')) {
    die("Unauthorized access to this ledger.");
}

$dealer = findCSV('dealers', $dealer_id);

if (!$dealer) die("Dealer not found");

// REPAIR: Automatically fix any corrupted/duplicate IDs if they exist (e.g. from an old database upload)
repairCSVIds('dealer_transactions');

// Handle Date Filtering
$from_date = $_GET['from'] ?? '';
$to_date = $_GET['to'] ?? '';


if ($_SERVER['REQUEST_METHOD'] == 'POST') {
    if (!isRole('Admin')) die("Unauthorized Action");
    $type = $_POST['type'];
    $amount = (float)$_POST['amount'];
    
    $data = [
        'dealer_id' => $dealer_id,
        'type' => $type,
        'debit' => ($type == 'Purchase' || $type == 'Debt') ? $amount : 0,
        'credit' => ($type == 'Payment' || $type == 'Advance') ? $amount : 0,
        'description' => cleanInput($_POST['description']),
        'date' => $_POST['date'],
        'payment_type' => $_POST['payment_type'] ?? '',
        'payment_proof' => $_POST['existing_proof'] ?? ''
    ];

    // Handle File Upload
    if (isset($_FILES['payment_proof']) && $_FILES['payment_proof']['error'] == 0) {
        $upload_dir = '../uploads/payments/';
        if (!is_dir($upload_dir)) mkdir($upload_dir, 0777, true);
        
        $ext = pathinfo($_FILES['payment_proof']['name'], PATHINFO_EXTENSION);
        $filename = 'deal_' . time() . '_' . uniqid() . '.' . $ext;
        if (move_uploaded_file($_FILES['payment_proof']['tmp_name'], $upload_dir . $filename)) {
            $data['payment_proof'] = $filename;
        }
    }
    
    if (isset($_POST['txn_id']) && !empty($_POST['txn_id'])) {
        updateCSV('dealer_transactions', $_POST['txn_id'], $data);
    } else {
        $data['created_at'] = date('Y-m-d H:i:s');
        insertCSV('dealer_transactions', $data);
    }
    
    redirect("dealer_ledger.php?id=$dealer_id" . ($from_date ? "&from=$from_date" : "") . ($to_date ? "&to=$to_date" : ""));
}

// Handle Transaction Deletion
if (isset($_GET['delete_txn'])) {
    if (!isRole('Admin')) die("Unauthorized Action");
    $raw_del_ids = $_GET['delete_txn'];
    // Handle space-to-plus conversion for scientific notation IDs (URL decoding issue)
    $raw_del_ids = str_replace(' ', '+', $raw_del_ids);
    $del_ids = explode(',', $raw_del_ids);
    $del_ids = array_map('trim', $del_ids);
    $count = 0;
    
    // We can do this more efficiently by reading once and writing once
    $all_dealer_txns = readCSV('dealer_transactions');
    $all_restocks = readCSV('restocks');
    $all_products = readCSV('products');
    
    $txns_to_keep = [];
    $restocks_to_delete = [];
    $products_to_update = []; // [product_id => new_stock]

    foreach ($all_dealer_txns as $txn) {
        if (in_array($txn['id'], $del_ids)) {
            if ($txn['dealer_id'] == $dealer_id) {
                $count++;
                // Only revert if it's a Purchase or Restock type. Manual entries (Advance/Payment) shouldn't affect stock.
                if (!empty($txn['restock_id']) && in_array($txn['type'], ['Purchase', 'Restock', 'Purchase (Edited)'])) {
                    // Find restock
                    $found_restock = null;
                    foreach ($all_restocks as $r) {
                        if ($r['id'] == $txn['restock_id']) {
                            $found_restock = $r;
                            break;
                        }
                    }
                    
                    if ($found_restock) {
                        $restocks_to_delete[] = $found_restock['id'];
                        // Revert Product Stock
                        $pid = $found_restock['product_id'];
                        $qty = (float)$found_restock['quantity'];
                        
                        // Find current stock in our already read products
                        foreach ($all_products as &$p) {
                            if ($p['id'] == $pid) {
                                $current_stock = (float)$p['stock_quantity'];
                                $p['stock_quantity'] = max(0, $current_stock - $qty);
                                $products_to_update[$pid] = $p['stock_quantity'];
                                break;
                            }
                        }
                    }
                }
                continue; // Skip adding to txns_to_keep
            }
        }
        $txns_to_keep[] = $txn;
    }
    
    if ($count > 0) {
        // Save Transactions
        writeCSV('dealer_transactions', $txns_to_keep);
        
        // Delete Restocks
        if (!empty($restocks_to_delete)) {
            $remaining_restocks = [];
            foreach ($all_restocks as $r) {
                if (!in_array($r['id'], $restocks_to_delete)) {
                    $remaining_restocks[] = $r;
                }
            }
            writeCSV('restocks', $remaining_restocks);
        }
        
        // Update Products
        if (!empty($products_to_update)) {
            foreach ($products_to_update as $pid => $new_qty) {
                updateCSV('products', $pid, ['stock_quantity' => $new_qty]);
            }
        }
        
        $msg = ($count > 1) ? "$count transactions deleted and stock reverted" : "Transaction deleted and stock reverted";
        redirect("dealer_ledger.php?id=$dealer_id&msg=$msg");
    } else {
        redirect("dealer_ledger.php?id=$dealer_id&error=No transactions were deleted. ID mismatch.");
    }
}

$pageTitle = "Ledger: " . $dealer['name'];
include '../includes/header.php';

// Fetch Transactions
$all_txns = readCSV('dealer_transactions');
$all_restocks = readCSV('restocks');
$all_products = readCSV('products');
$units = readCSV('units');

$products_map = [];
foreach($all_products as $p) $products_map[$p['id']] = $p;

$restocks_map = [];
foreach($all_restocks as $r) {
    if ($r['dealer_id'] == $dealer_id) {
        $restocks_map[$r['id']] = $r;
    }
}

$list = [];

// Get all transactions for this dealer, no PHP filtering
foreach($all_txns as $t) {
    if($t['dealer_id'] == $dealer_id) {
        $list[] = $t;
    }
}

// Stats calculation (Initial total - for before JS kicks in, or just basic)
$total_debit = 0;
$total_credit = 0;
foreach ($list as $t) {
    $total_debit += (float)($t['debit'] ?? 0);
    $total_credit += (float)($t['credit'] ?? 0);
}
$current_balance = $total_debit - $total_credit;
?>

<div class="grid grid-cols-1 lg:grid-cols-3 gap-6 mb-6">
    <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100 border-l-4 border-amber-500 glass">
        <h3 class="text-gray-400 font-bold uppercase text-[10px] tracking-widest">Total Goods Value</h3>
        <p id="statTotalDebit" class="text-3xl font-black text-gray-800 tracking-tighter mt-1"><?= formatCurrency($total_debit) ?></p>
    </div>
    <div class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100 border-l-4 border-emerald-500 glass">
        <h3 class="text-gray-400 font-bold uppercase text-[10px] tracking-widest">Total Paid</h3>
        <p id="statTotalCredit" class="text-3xl font-black text-gray-800 tracking-tighter mt-1"><?= formatCurrency($total_credit) ?></p>
    </div>
    <?php
        $is_surplus = $current_balance < 0;
        $balance_display = abs($current_balance);
        $card_border = $is_surplus ? 'border-emerald-500' : 'border-red-500';
        $card_text = $is_surplus ? 'text-emerald-600' : 'text-red-600';
        $card_title = $is_surplus ? 'Advance Balance (Credit)' : 'Outstanding Debt';
        $card_subtitle = $is_surplus ? '' : '(Dealer Ko Itny Paisai Dene Hen Hamain)';
        $subtitle_class = $is_surplus ? 'hidden' : 'block';
    ?>
    <div id="cardBalanceWrapper" class="bg-white p-6 rounded-2xl shadow-sm border border-gray-100 border-l-4 <?= $card_border ?> glass">
        <h3 id="statBalanceTitle" class="text-gray-400 font-bold uppercase text-[10px] tracking-widest">
            <?= $card_title ?>
            <span id="statBalanceSubtitle" class="<?= $subtitle_class ?> text-[11px] text-black font-black mt-1 normal-case tracking-normal"><?= $card_subtitle ?></span>
        </h3>
        <p id="statBalance" class="text-3xl font-black <?= $card_text ?> tracking-tighter mt-1"><?= formatCurrency($balance_display) ?></p>
    </div>
</div>

<div class="mb-6 bg-white p-6 rounded-[2rem] shadow-sm border border-gray-100 glass">
    <!-- Row 1: Filters -->
    <div class="flex flex-wrap items-end gap-4 pb-6 border-b border-gray-100 w-full">
        <input type="hidden" name="id" value="<?= $dealer_id ?>">
        
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">Quick Range</label>
            <select onchange="applyQuickDate(this.value)" class="p-3 bg-gray-50 border border-gray-100 rounded-xl text-xs font-bold focus:ring-2 focus:ring-amber-500 outline-none w-40 shadow-sm h-[42px]">
                <option value="">Custom</option>
                <option value="all_time">All Time</option>
                <option value="today">Today</option>
                <option value="this_month">This Month</option>
                <option value="last_month">Last Month</option>
                <option value="last_90">Last 90 Days</option>
                <option value="last_year">Last 1 Year</option>
            </select>
        </div>
        
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">From Date</label>
            <input type="date" id="dateFrom" onchange="renderTable()" value="" class="p-3 bg-gray-50 border border-gray-100 rounded-xl text-xs font-bold focus:ring-2 focus:ring-amber-500 outline-none shadow-sm h-[42px]">
        </div>
        
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1">To Date</label>
            <input type="date" id="dateTo" onchange="renderTable()" value="" class="p-3 bg-gray-50 border border-gray-100 rounded-xl text-xs font-bold focus:ring-2 focus:ring-amber-500 outline-none shadow-sm h-[42px]">
        </div>
        
        <div class="flex flex-col">
            <label class="text-[10px] font-bold text-gray-400 uppercase mb-1 ml-1 opacity-0">Action</label>
            <button onclick="clearFilters()" class="px-6 bg-gray-100 text-gray-500 rounded-xl text-xs font-bold hover:bg-gray-200 transition shadow-sm h-[42px] flex items-center justify-center">
                CLEAR
            </button>
        </div>
        
        <!-- No Filter Button - Realtime -->
        <button onclick="renderTable()" class="hidden"></button>
    </div>
    
    <!-- Row 2: Actions -->
    <div class="flex flex-wrap gap-3 mt-6 justify-end">
        <button onclick="printReport()" class="bg-blue-500 text-white px-5 py-3 rounded-xl hover:bg-blue-600 shadow-lg shadow-blue-900/10 font-bold text-xs h-[46px] flex items-center transition active:scale-95">
            <i class="fas fa-print mr-2"></i> Print / Save PDF
        </button>
        <?php if (isRole('Admin')): ?>
        <button onclick="openModal('Advance')" class="bg-amber-500 text-white px-6 py-3 rounded-xl shadow-lg shadow-amber-900/10 font-bold text-xs h-[46px] hover:bg-amber-600 transition active:scale-95">
            <i class="fas fa-coins mr-1"></i> ADD ADVANCE PAYMENT
        </button>
        <button onclick="openModal('Payment')" class="bg-primary text-white px-6 py-3 rounded-xl shadow-lg shadow-teal-900/10 font-bold text-xs h-[46px] hover:bg-secondary transition active:scale-95">
            <i class="fas fa-plus mr-1"></i> PAYMENT
        </button>
        <button onclick="openModal('Debt')" class="bg-red-500 text-white px-6 py-3 rounded-xl shadow-lg shadow-red-900/10 font-bold text-xs h-[46px] hover:bg-red-600 transition active:scale-95">
            <i class="fas fa-file-invoice-dollar mr-1"></i> OUTSTANDING DEBT
        </button>
        <?php endif; ?>
    </div>
</div>

<!-- Readable UI Table -->
<div class="bg-white rounded-[2rem] shadow-sm border border-gray-100 overflow-hidden glass">
    <div class="p-6 border-b border-gray-50 bg-gray-50/50">
        <h4 class="font-bold text-gray-800 flex items-center">
            <i class="fas fa-scroll text-amber-500 mr-2"></i> Transaction History
        </h4>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full text-left">
            <thead class="bg-gray-50 text-[10px] font-bold text-gray-400 uppercase tracking-[0.2em] border-b border-gray-100">
                <tr>
                    <th class="p-6 w-12 text-center">Sno#</th>
                    <th class="p-6">Date</th>
                    <th class="p-6">Products & QTY</th>
                    <th class="p-6">Remarks</th>
                    <th class="p-6 text-center">Type</th>
                    <th class="p-6 text-right">Debit (Goods)</th>
                    <th class="p-6 text-right">Credit (Paid)</th>
                    <th class="p-6 text-right text-amber-600">Balance (Debt)</th>
                    <th class="p-6 text-center">Actions</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-gray-50" id="ledgerBody">
                <!-- JS Rendered -->
            </tbody>
        </table>
    <div id="dealerPagination" class="px-6 py-4 bg-gray-50 border-t border-gray-100 italic-normal"></div>
</div>

    <style>
        .glass { background: rgba(255, 255, 255, 0.8); backdrop-filter: blur(10px); }
        .custom-scrollbar::-webkit-scrollbar { width: 4px; }
        .custom-scrollbar::-webkit-scrollbar-track { background: #f1f1f1; border-radius: 10px; }
        .custom-scrollbar::-webkit-scrollbar-thumb { background: #fbbf24; border-radius: 10px; }
        .custom-scrollbar::-webkit-scrollbar-thumb:hover { background: #d97706; }
    </style>
</head>

<!-- Print/PDF Hidden Area -->
<div id="printableArea" class="hidden">
    <div style="padding: 40px; font-family: sans-serif;">
        <div style="display: flex; justify-content: space-between; align-items: center; border-bottom: 2px solid #0d9488; padding-bottom: 20px; margin-bottom: 30px;">
            <div style="text-align: left;">
                <h1 style="color: #0f766e; margin: 0; font-size: 28px;"><?= getSetting('business_name', 'Fashion Shines') ?></h1>
                <p style="color: #666; margin: 5px 0 0 0;">Management System</p>
            </div>
            <div style="text-align: right;">
                <h2 style="margin: 0; color: #333;">Dealer Ledger Report</h2>
                <p style="color: #888; margin: 5px 0 0 0;">Generated on: <?= date('d M Y, h:i A') ?></p>
            </div>
        </div>

        <div style="display: flex; gap: 40px; margin-bottom: 30px;">
            <div style="flex: 1; background: #f0fdfa; padding: 15px; border-radius: 8px; border-left: 4px solid #0f766e;">
                <h4 style="margin: 0 0 10px 0; color: #0f766e; text-transform: uppercase; font-size: 11px;">Dealer Details</h4>
                <p style="margin: 0; font-weight: bold; font-size: 16px;"><?= htmlspecialchars($dealer['name']) ?></p>
                <p style="margin: 5px 0; color: #555;"><?= htmlspecialchars($dealer['phone'] ?? '') ?></p>
                <p style="margin: 0; color: #888; font-size: 11px;"><?= htmlspecialchars($dealer['address'] ?? '') ?></p>
            </div>
            <div style="flex: 1; background: #fef2f2; padding: 15px; border-radius: 8px; border-left: 4px solid #dc2626; text-align: right;">
                <h4 style="margin: 0 0 10px 0; color: #dc2626; text-transform: uppercase; font-size: 11px;">Outstanding Balance</h4>
                <p id="printTotalDue" style="margin: 0; font-weight: bold; font-size: 24px; color: #dc2626;"><?= formatCurrency($current_balance) ?></p>
                <p id="printDateRange" style="margin: 5px 0 0 0; font-size: 10px; color: #991b1b; display: none;"></p>
            </div>
        </div>

        <table style="width: 100%; border-collapse: collapse; margin-top: 10px;">
            <thead>
                <tr style="background: #0f766e; color: #fff;">
                    <th style="padding: 10px; text-align: left; border: 1px solid #ddd; width: 40px; font-size: 11px;">Sr #</th>
                    <th style="padding: 10px; text-align: left; border: 1px solid #ddd; font-size: 11px;">Date</th>
                    <th style="padding: 10px; text-align: left; border: 1px solid #ddd; font-size: 11px;">Products & QTY</th>
                    <th style="padding: 10px; text-align: left; border: 1px solid #ddd; font-size: 11px;">Remarks</th>
                    <th style="padding: 10px; text-align: right; border: 1px solid #ddd; font-size: 11px;">Debit (Goods)</th>
                    <th style="padding: 10px; text-align: right; border: 1px solid #ddd; font-size: 11px;">Credit (Paid)</th>
                    <th style="padding: 10px; text-align: right; border: 1px solid #ddd; font-size: 11px;">Balance</th>
                </tr>
            </thead>
            <tbody id="printBody">
                <!-- JS Populated -->
            </tbody>
            <tfoot>
                <tr style="background: #f0fdf4; font-weight: bold;">
                    <td colspan="4" style="padding: 10px; border: 1px solid #ddd; text-align: right; font-size: 11px; color: #065f46;">Total Value / Paid:</td>
                    <td id="printFooterDebit" style="padding: 10px; border: 1px solid #ddd; text-align: right; color: #ea580c; font-size: 13px; font-weight: 800;">Rs.0</td>
                    <td id="printFooterCredit" style="padding: 10px; border: 1px solid #ddd; text-align: right; color: #059669; font-size: 13px; font-weight: 800;">Rs.0</td>
                    <td style="padding: 10px; border: 1px solid #ddd; font-size: 10px; color: #666;">Totals</td>
                </tr>
                <tr style="background: #fef2f2; font-weight: bold;">
                    <td colspan="6" style="padding: 10px; border: 1px solid #ddd; text-align: right; font-size: 11px; color: #991b1b; text-transform: uppercase;">Outstanding Balance:</td>
                    <td id="printFooterTotal" style="padding: 10px; border: 1px solid #ddd; text-align: right; color: #dc2626; font-size: 16px; font-weight: 900;"><?= formatCurrency($current_balance) ?></td>
                </tr>
            </tfoot>
        </table>
        <div style="margin-top:40px; border-top:1px solid #eee; padding-top:15px; text-align:center; font-size:9px; color:#aaa;">
            <p style="margin:0; font-weight:bold; color:#888;">Software Developed by Abdul Rafay</p>
            <p style="margin:4px 0 0;">WhatsApp: 03000358189 / 03710273699</p>
        </div>
    </div>
</div>



<!-- Transaction Modal -->
<div id="txnModal" class="fixed inset-0 bg-black/50 hidden items-center justify-center z-50 backdrop-blur-sm">
    <div class="bg-white rounded-2xl shadow-2xl w-full max-w-md p-6 transform transition-all scale-100 zoom-in-95">
        <div class="flex justify-between items-center mb-4">
            <h3 id="modalTitle" class="text-xl font-black text-gray-800">Record Transaction</h3>
            <button type="button" onclick="document.getElementById('txnModal').classList.add('hidden'); document.getElementById('txnModal').classList.remove('flex')" class="text-gray-400 hover:text-gray-600 transition-colors w-8 h-8 flex items-center justify-center rounded-full hover:bg-gray-100">
                <i class="fas fa-times text-lg"></i>
            </button>
        </div>
        
        <!-- Debt Display -->
        <div id="modalDebtDisplay" class="hidden mb-6 bg-red-50 p-3 rounded-xl border border-red-100 flex justify-between items-center">
            <span class="text-xs font-bold text-red-800 uppercase tracking-wider">Current Outstanding Debt</span>
            <span id="modalDebtAmount" class="text-lg font-black text-red-600">Rs. 0</span>
        </div>
        
        <form method="POST" onsubmit="return validateTransaction()" enctype="multipart/form-data">
            <input type="hidden" name="id" value="<?= $dealer_id ?>">
            <input type="hidden" name="type" id="txnType">
            <input type="hidden" name="txn_id" id="txn_id">
            
            <div class="space-y-4">
                <div>
                    <label class="block text-[10px] font-bold text-gray-400 uppercase mb-1">Date</label>
                    <input type="date" name="date" id="txnDate" required class="w-full p-4 bg-gray-50 border border-gray-100 rounded-xl font-bold text-gray-700 outline-none focus:ring-2 focus:ring-amber-500 transition-all text-sm">
                </div>
                
                <div>
                    <label class="block text-[10px] font-bold text-gray-400 uppercase mb-1">Amount</label>
                    <div class="relative">
                        <span class="absolute left-4 top-1/2 -translate-y-1/2 text-gray-400 font-bold">Rs.</span>
                        <input type="number" step="any" name="amount" id="txnAmount" required class="w-full pl-12 p-4 bg-gray-50 border border-gray-100 rounded-xl font-bold text-gray-800 text-lg outline-none focus:ring-2 focus:ring-amber-500 transition-all">
                    </div>
                    <div class="mt-2 flex items-center" id="payTotalWrapper">
                        <input type="checkbox" id="payTotalCheck" onchange="togglePayTotal()" class="w-4 h-4 text-amber-500 rounded border-gray-300 focus:ring-amber-500">
                        <label for="payTotalCheck" class="ml-2 text-xs font-bold text-gray-500 cursor-pointer select-none">Pay Full Outstanding Balance</label>
                    </div>
                </div>
                
                <div>
                    <label class="block text-[10px] font-bold text-gray-400 uppercase mb-1">Description</label>
                    <textarea name="description" id="txnDesc" rows="3" class="w-full p-4 bg-gray-50 border border-gray-100 rounded-xl font-bold text-gray-700 outline-none focus:ring-2 focus:ring-amber-500 transition-all resize-none text-sm"></textarea>
                </div>

                <div id="paymentFields" class="grid grid-cols-2 gap-3">
                    <div>
                        <label class="block text-[10px] font-bold text-gray-400 uppercase mb-1">Payment Type</label>
                        <select name="payment_type" id="txnPaymentType" class="w-full p-3 bg-gray-50 border border-gray-100 rounded-xl font-bold text-gray-700 outline-none focus:ring-2 focus:ring-amber-500 transition-all text-sm">
                            <option value="Cash">Cash</option>
                            <option value="Online">Online</option>
                            <option value="Cheque">By Cheque</option>
                        </select>
                    </div>
                    <div>
                        <label class="block text-[10px] font-bold text-gray-400 uppercase mb-1">Proof <span class="lowercase">(Opt)</span></label>
                        <input type="file" name="payment_proof" id="txnPaymentProof" class="w-full p-2 bg-gray-50 border border-gray-100 rounded-xl text-[10px] outline-none focus:ring-2 focus:ring-amber-500 transition-all">
                        <input type="hidden" name="existing_proof" id="existingProof">
                    </div>
                </div>
            </div>
            
            <button type="submit" class="w-full bg-gradient-to-r from-amber-500 to-amber-600 hover:from-amber-600 hover:to-amber-700 text-white font-bold py-4 rounded-xl mt-6 shadow-lg shadow-amber-500/30 transition-all active:scale-95 text-sm tracking-wide">
                SAVE TRANSACTION
            </button>
        </form>
    </div>
</div>

<script>
    // Pass PHP data to JS
    const allTxns = <?= json_encode($list) ?>;
    const productsMap = <?= json_encode($products_map) ?>;
    const restocksMap = <?= json_encode($restocks_map) ?>;
    const availableUnits = <?= json_encode($units) ?>;
    const initialBalance = <?= $current_balance ?>;
    const canEdit = <?= json_encode(isRole('Admin')) ?>;
    let currentDebtValue = 0; 

    let currentPage_Dealer = 1;
    const pageSize_Dealer = 200;

    // Helper for currency formatting
    const formatCurrency = (amount) => {
        return 'Rs.' + new Intl.NumberFormat('en-US').format(amount);
    };

    function applyQuickDate(type) {
        const today = new Date();
        let start, end;
        
        if (type === 'all_time') {
            document.getElementById('dateFrom').value = '';
            document.getElementById('dateTo').value = '';
            currentPage_Dealer = 1;
            renderTable();
            return;
        } else if (type === 'today') {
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
            return; // Custom
        }
        
        // Format YYYY-MM-DD using local time
        const fmt = d => {
            const y = d.getFullYear();
            const m = String(d.getMonth() + 1).padStart(2, '0');
            const day = String(d.getDate()).padStart(2, '0');
            return `${y}-${m}-${day}`;
        };
        
        document.getElementById('dateFrom').value = fmt(start);
        document.getElementById('dateTo').value = fmt(end);
        currentPage_Dealer = 1;
        renderTable(); 
    }

    function clearFilters() {
        document.getElementById('dateFrom').value = '';
        document.getElementById('dateTo').value = '';
        const quickRange = document.querySelector('select[onchange^="applyQuickDate"]');
        if(quickRange) quickRange.value = '';
        currentPage_Dealer = 1;
        renderTable();
    }

    function renderTable() {
        const dateFromVal = document.getElementById('dateFrom').value;
        const dateToVal = document.getElementById('dateTo').value;
        
        function changePage_Dealer(page) {
            currentPage_Dealer = page;
            renderTable();
            document.querySelector('.bg-white.rounded-\\[2rem\\]').scrollIntoView({ behavior: 'smooth', block: 'start' });
        }

        // Filter Data
        let filteredInfo = filterTransactions(allTxns, dateFromVal, dateToVal);
        const { finalTxns, openingBalance, stats } = filteredInfo;
        
        // Update Global Debt Value (Uses stats.balance which is current debt)
        currentDebtValue = stats.balance;

        // Update Stats Cards
        // Update Stats Cards
        if(document.getElementById('statTotalDebit')) document.getElementById('statTotalDebit').innerText = formatCurrency(stats.totalDebit);
        if(document.getElementById('statTotalCredit')) document.getElementById('statTotalCredit').innerText = formatCurrency(stats.totalCredit);
        
        // Dynamic Balance Card Logic
        const balanceWrapper = document.getElementById('cardBalanceWrapper');
        const balanceTitle = document.getElementById('statBalanceTitle');
        const balanceSubtitle = document.getElementById('statBalanceSubtitle');
        const balanceText = document.getElementById('statBalance');
        
        let displayBalance = stats.balance;
        
        if (stats.balance < 0) {
            // Surplus / Advance Mode
            if(balanceWrapper) {
                balanceWrapper.classList.remove('border-red-500');
                balanceWrapper.classList.add('border-emerald-500');
            }
            if(balanceTitle) balanceTitle.childNodes[0].nodeValue = "Advance Balance (Credit)"; // Update text node only, keep span
            if(balanceSubtitle) {
                balanceSubtitle.classList.add('hidden');
                balanceSubtitle.classList.remove('block');
            }
            if(balanceText) {
                balanceText.classList.remove('text-red-600');
                balanceText.classList.add('text-emerald-600');
                balanceText.innerText = formatCurrency(Math.abs(stats.balance)); // Show positive value
            }
        } else {
            // Debt Mode
            if(balanceWrapper) {
                balanceWrapper.classList.remove('border-emerald-500');
                balanceWrapper.classList.add('border-red-500');
            }
            if(balanceTitle) balanceTitle.childNodes[0].nodeValue = "Outstanding Debt";
            if(balanceSubtitle) {
                balanceSubtitle.innerText = "(Dealer Ko Itny Paisai Dene Hen Hamain)";
                balanceSubtitle.classList.remove('hidden');
                balanceSubtitle.classList.add('block');
            }
            if(balanceText) {
                balanceText.classList.remove('text-emerald-600');
                balanceText.classList.add('text-red-600');
                balanceText.innerText = formatCurrency(stats.balance);
            }
        }

        // Update Print Stats
        if(document.getElementById('printTotalDue')) document.getElementById('printTotalDue').innerText = formatCurrency(stats.balance);
        if(document.getElementById('printFooterTotal')) document.getElementById('printFooterTotal').innerText = formatCurrency(stats.balance);
        if(document.getElementById('printFooterDebit')) document.getElementById('printFooterDebit').innerText = formatCurrency(stats.totalDebit);
        if(document.getElementById('printFooterCredit')) document.getElementById('printFooterCredit').innerText = formatCurrency(stats.totalCredit);
        
        const dateRangeText = document.getElementById('printDateRange');
        if(dateRangeText) {
            if(dateFromVal || dateToVal) {
                dateRangeText.innerText = `Filtered: ${dateFromVal || 'Start'} to ${dateToVal || 'End'}`;
                dateRangeText.style.display = 'block';
            } else {
                dateRangeText.style.display = 'none';
            }
        }

        // Render UI Table
        const paginated = Pagination.paginate(finalTxns, currentPage_Dealer, pageSize_Dealer);
        const uiHtml = generateTableRows(paginated, openingBalance, dateFromVal, false);
        document.getElementById('ledgerBody').innerHTML = uiHtml;

        Pagination.render('dealerPagination', finalTxns.length, currentPage_Dealer, pageSize_Dealer, changePage_Dealer);

        // Render Print Table
        const printHtml = generateTableRows(finalTxns, openingBalance, dateFromVal, true);
        document.getElementById('printBody').innerHTML = printHtml;
    }

    /* Strict String-Based Filter */
    function filterTransactions(txns, fromDate, toDate) {
        let opening = 0;
        let validTxns = [];
        
        // Sort Ascending purely for calculation (optional but safer)
        let sorted = [...txns].sort((a, b) => {
            return (a.date < b.date) ? -1 : ((a.date > b.date) ? 1 : 0);
        });
        
        let rangeDebit = 0;
        let rangeCredit = 0;

        sorted.forEach(t => {
            // YYYY-MM-DD extraction
            const tDate = t.date.substring(0, 10);
            
            // Strict String Comparison
            if (fromDate && tDate < fromDate) {
                opening += parseFloat(t.debit || 0) - parseFloat(t.credit || 0);
            } else if (toDate && tDate > toDate) {
                // Skip future transactions
            } else {
                validTxns.push(t);
            }
        });

        // Group Purchases
        validTxns = groupPurchases(validTxns);

        // Calculate Running Balance for Range
        let running = opening;
        validTxns.forEach(t => {
            running += parseFloat(t.debit || 0);
            running -= parseFloat(t.credit || 0);
            rangeDebit += parseFloat(t.debit || 0);
            rangeCredit += parseFloat(t.credit || 0);
            t.current_running_balance = running; 
        });

        // Return descending for list (UI expects newest first)
        return {
            finalTxns: validTxns.reverse(),
            openingBalance: opening,
            stats: {
                totalDebit: rangeDebit,
                totalCredit: rangeCredit,
                balance: opening + (rangeDebit - rangeCredit)
            }
        };
    }

    function groupPurchases(txns) {
        if (txns.length === 0) return [];
        
        let grouped = [];
        let currentBatch = null;

        txns.forEach(t => {
            if (t.type !== 'Purchase' || !t.restock_id) {
                if (currentBatch) {
                    grouped.push(currentBatch);
                    currentBatch = null;
                }
                grouped.push({ ...t, txn_ids: [t.id] });
                return;
            }

            if (!currentBatch) {
                currentBatch = { 
                    ...t, 
                    txn_ids: [t.id],
                    restock_ids: [t.restock_id],
                    original_debit: parseFloat(t.debit || 0),
                    original_credit: parseFloat(t.credit || 0),
                    is_batch: false
                };
            } else {
                const prevTime = new Date(currentBatch.created_at).getTime();
                const currTime = new Date(t.created_at).getTime();
                const diffMin = Math.abs(currTime - prevTime) / (1000 * 60);

                if (diffMin <= 5 && t.dealer_id === currentBatch.dealer_id && t.date === currentBatch.date && t.payment_type === currentBatch.payment_type) {
                    // Merge into current batch
                    currentBatch.txn_ids.push(t.id);
                    currentBatch.restock_ids.push(t.restock_id);
                    currentBatch.debit = (parseFloat(currentBatch.debit || 0) + parseFloat(t.debit || 0)).toString();
                    currentBatch.credit = (parseFloat(currentBatch.credit || 0) + parseFloat(t.credit || 0)).toString();
                    currentBatch.is_batch = true;
                    // Update description to reflect batch
                    currentBatch.description = `Purchase Batch (${currentBatch.txn_ids.length} items)`;
                } else {
                    // Not part of the same batch
                    grouped.push(currentBatch);
                    currentBatch = { 
                        ...t, 
                        txn_ids: [t.id],
                        restock_ids: [t.restock_id],
                        original_debit: parseFloat(t.debit || 0),
                        original_credit: parseFloat(t.credit || 0),
                        is_batch: false
                    };
                }
            }
        });

        if (currentBatch) grouped.push(currentBatch);
        
        return grouped;
    }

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

    function formatStockHierarchyJS(qty, p) {
        qty = parseFloat(qty);
        const unitName = p.unit || 'Units';
        if (qty <= 0) return `0 ${unitName}`;
        const chain = getUnitHierarchyJS(unitName);
        if (chain.length <= 1) return `<b>${qty.toFixed(0)}</b> <span class="text-[9px] uppercase opacity-70">${unitName}</span>`;
        let remaining = qty;
        let parts = [];
        chain.forEach((u, i) => {
            let mult = getBaseMultiplierForProductJS(u.name, p);
            let count = Math.floor(remaining / mult);
            if (count > 0) {
                parts.push(`<b>${count}</b> <span class="text-[9px] uppercase opacity-70">${u.name}</span>`);
                remaining = remaining % mult;
            }
        });
        let display = parts.length === 0 ? `0 ${unitName}` : parts.join(', ');
        const baseUnit = chain[chain.length - 1].name;
        display += ` <span class="text-[9px] text-teal-600 font-bold ml-1 tracking-tight italic">[Total: ${qty % 1 === 0 ? qty : qty.toFixed(2)} ${baseUnit}]</span>`;
        return display;
    }

    function getProductsHtml(t, isPrint) {
        if (t.type === 'Purchase') {
            const ids = t.restock_ids || [t.restock_id];
            let items = [];
            
            ids.forEach(rid => {
                const r = restocksMap[rid];
                if (r) items.push(r);
            });

            if (items.length > 0) {
                if (isPrint) {
                    const rows = items.map(restock => {
                        const p = productsMap[restock.product_id];
                        const pName = p ? p.name : (restock.product_name || 'Unknown Product');
                        let qtyDisplay = restock.quantity;
                        if(p && p.unit) {
                            const chain = getUnitHierarchyJS(p.unit);
                            if(chain.length > 1) {
                                const mult = getBaseMultiplierForProductJS(restock.unit || p.unit, p);
                                qtyDisplay = formatStockHierarchyJS(restock.quantity * mult, p);
                            } else {
                                qtyDisplay = `x ${restock.quantity} ${restock.unit || p.unit}`;
                            }
                        } else {
                            qtyDisplay = `x ${restock.quantity} ${restock.unit || ''}`;
                        }
                        const qtyPlain = qtyDisplay.toString().replace(/<[^>]+>/g, '').replace(/\s+/g, ' ').trim();
                        const price = parseFloat(restock.new_buy_price) || 0;
                        const total = price * parseFloat(restock.quantity || 0);
                        const priceStr = price > 0 ? 'Rs.' + new Intl.NumberFormat('en-US').format(price) : '-';
                        const totalStr = total > 0 ? 'Rs.' + new Intl.NumberFormat('en-US').format(total) : '-';
                        
                        return `<tr>
                            <td style="padding:4px 8px 4px 0;font-size:10.5px;font-weight:600;color:#111;border-bottom:1px solid #f0f0f0;">${pName}</td>
                            <td style="padding:4px 8px;font-size:10.5px;color:#444;border-bottom:1px solid #f0f0f0;text-align:center;">${qtyPlain}</td>
                            <td style="padding:4px 0 4px 8px;font-size:10.5px;color:#c2410c;font-weight:700;border-bottom:1px solid #f0f0f0;text-align:right;">${totalStr}</td>
                        </tr>`;
                    }).join('');

                    return `<table style="width:100%;border-collapse:collapse;">
                        <thead>
                            <tr>
                                <th style="padding:3px 8px 4px 0;font-size:9px;font-weight:700;color:#888;text-transform:uppercase;border-bottom:2px solid #ddd;text-align:left;">Name</th>
                                <th style="padding:3px 8px 4px 0;font-size:9px;font-weight:700;color:#888;text-transform:uppercase;border-bottom:2px solid #ddd;text-align:center;width:55px;">QTY</th>
                                <th style="padding:3px 0 4px 8px;font-size:9px;font-weight:700;color:#888;text-transform:uppercase;border-bottom:2px solid #ddd;text-align:right;width:70px;">Total</th>
                            </tr>
                        </thead>
                        <tbody>${rows}</tbody>
                    </table>`;
                }

                let html = `<div class="flex flex-col min-w-[270px] bg-amber-50/50 rounded-xl border border-amber-200 p-2 overflow-hidden shadow-inner">
                                <div class="flex justify-between text-[7px] font-black text-gray-700 uppercase tracking-[0.2em] border-b border-amber-200 pb-1.5 mb-2 px-1 gap-2">
                                    <span class="flex-1">Item Description</span>
                                    <span class="w-20 text-center">QTY</span>
                                    <span class="w-20 text-right">Amount</span>
                                </div>`;
                
                html += items.map(restock => {
                    const p = productsMap[restock.product_id];
                    const pName = p ? p.name : (restock.product_name || 'Unknown Product');
                    let qtyDisplay = restock.quantity;
                    if(p && p.unit) {
                        const chain = getUnitHierarchyJS(p.unit);
                        if(chain.length > 1) {
                            const mult = getBaseMultiplierForProductJS(restock.unit || p.unit, p);
                            qtyDisplay = formatStockHierarchyJS(restock.quantity * mult, p);
                        } else {
                            qtyDisplay = `x ${restock.quantity} ${restock.unit || p.unit}`;
                        }
                    } else {
                        qtyDisplay = `x ${restock.quantity} ${restock.unit || ''}`;
                    }

                    const price = parseFloat(restock.new_buy_price) || 0;
                    const total = price * (parseFloat(restock.quantity) || 0);
                    const amountStr = total > 0 ? formatCurrency(total) : '-';

                    return `<div class="flex items-center text-[10px] border-b border-amber-200/50 py-1.5 last:border-0 gap-2 px-1 hover:bg-white/50 transition-colors rounded-md group/item">
                                <span class="font-bold text-gray-800 flex-1 leading-tight group-hover/item:text-black transition-colors">${pName}</span>
                                <span class="text-amber-700 font-black w-20 text-center bg-amber-100/50 rounded py-0.5 px-1.5 border border-amber-200 flex-shrink-0 tabular-nums">${qtyDisplay}</span>
                                <span class="font-black text-blue-700 w-20 text-right flex-shrink-0 tabular-nums">${amountStr}</span>
                            </div>`;
                }).join('');

                html += `</div>`;
                return `<div class="max-h-[200px] overflow-y-auto custom-scrollbar pr-2">${html}</div>`;
            }
        }
        return isPrint ? t.description : `<div class="text-sm font-bold text-amber-600">${t.description}</div>`;
    }

    function generateTableRows(list, opening, fromDate, isPrint) {
        let html = '';
        
        // Opening Balance Row
        if (opening !== 0) {
            // Check formatted date
            let openingDateStr = fromDate;
            try {
                if(fromDate) {
                     const parts = fromDate.split('-');
                     // parts[0] = YYYY, parts[1] = MM, parts[2] = DD
                     // Create date object (months are 0-indexed)
                     const d = new Date(parts[0], parts[1]-1, parts[2]);
                     openingDateStr = d.toLocaleDateString('en-GB', {day: 'numeric', month: 'short', year: 'numeric'});
                } else {
                    openingDateStr = 'Start';
                }
            } catch(e) {}
            
            const dateLabel = fromDate ? `(Before ${openingDateStr})` : '';
            const bgClass = isPrint ? '' : 'bg-amber-50/50';
            const textClass = isPrint ? 'font-style: italic; color: #666; font-size: 11px;' : 'text-xs font-bold text-gray-500 uppercase tracking-widest';
            const cellStyle = isPrint ? 'padding: 8px; border: 1px solid #ddd; font-size: 11px;' : 'p-6';
            const balStyle = isPrint ? 'padding: 8px; border: 1px solid #ddd; text-align: right; color: #dc2626; font-weight: bold; font-size: 11px;' : 'p-6 text-right font-black text-red-600';
            
            html += `<tr class="${bgClass}">
                <td colspan="${isPrint ? 5 : 6}" style="${cellStyle}" class="${textClass}">Opening Balance ${dateLabel}</td>
                <td style="${balStyle}" class="${isPrint ? '' : 'p-6 text-right font-black text-red-600'}">${formatCurrency(opening)}</td>
                ${isPrint ? '' : '<td class="p-6"></td>'}
            </tr>`;
        }

        if (list.length === 0 && opening === 0) {
            html += `<tr><td colspan="${isPrint ? 6 : 8}" style="padding: 50px; text-align: center; color: #999;">No transactions found for this period.</td></tr>`;
            return html;
        }

        list.forEach((t, index) => {
            const dateObj = new Date(t.date);
            const sn = (currentPage_Dealer - 1) * pageSize_Dealer + index + 1;
            const displayDate = dateObj.toLocaleDateString('en-GB', {day: 'numeric', month: 'short', year: 'numeric'});
            
            let displayTime = '';
            if(t.date.includes(' ')) {
                displayTime = t.date.split(' ')[1]; 
                 if(t.created_at) {
                     const createdDate = new Date(t.created_at);
                     displayTime = createdDate.toLocaleTimeString('en-US', {hour: '2-digit', minute: '2-digit'});
                 }
            }
            
            if (isPrint) {
                html += `<tr>
                    <td style="padding: 8px; border: 1px solid #ddd; font-size: 11px; text-align: center;">${sn}</td>
                    <td style="padding: 8px; border: 1px solid #ddd; font-size: 11px;">${displayDate}</td>
                    <td style="padding: 8px; border: 1px solid #ddd; font-size: 11px;">${getProductsHtml(t, true)}</td>
                    <td style="padding: 8px; border: 1px solid #ddd; font-size: 11px; font-weight: 600;">${t.description}</td>
                    <td style="padding: 8px; border: 1px solid #ddd; text-align: right; color: #ea580c; font-size: 11px;">${parseFloat(t.debit) > 0 ? formatCurrency(parseFloat(t.debit)) : '-'}</td>
                    <td style="padding: 8px; border: 1px solid #ddd; text-align: right; color: #059669; font-size: 11px;">${parseFloat(t.credit) > 0 ? formatCurrency(parseFloat(t.credit)) : '-'}</td>
                    <td style="padding: 8px; border: 1px solid #ddd; text-align: right; color: #dc2626; font-weight: bold; font-size: 11px;">${formatCurrency(t.current_running_balance)}</td>
                </tr>`;
            } else {
                const isDebt = parseFloat(t.debit || 0) > parseFloat(t.credit || 0);
                const rowBorder = isDebt ? 'border-l-red-500' : 'border-l-emerald-500';
                const rowBg = isDebt ? 'hover:bg-red-50/20' : 'hover:bg-emerald-50/20';
                const typeIcon = t.type === 'Purchase' ? '<i class="fas fa-truck-loading text-amber-300"></i>' : '<i class="fas fa-wallet text-emerald-300"></i>';

                html += `<tr class="${rowBg} transition-all border-b border-gray-100 last:border-0 border-l-4 ${rowBorder} group">
                    <td class="p-4 text-center align-top">
                        <span class="inline-flex items-center justify-center w-6 h-6 rounded-full bg-gray-200 text-gray-700 text-[10px] font-black group-hover:bg-gray-300 group-hover:text-black transition-colors shadow-inner">${sn}</span>
                    </td>
                    <td class="p-4 align-top">
                        <div class="flex flex-col">
                            <span class="text-[10px] font-black text-gray-900 tracking-tighter">${displayDate}</span>
                            <span class="text-[9px] font-bold text-gray-600 mt-0.5">${new Date(t.date).getFullYear()}</span>
                        </div>
                    </td>
                    <td class="p-4 align-top">
                        ${getProductsHtml(t, false)}
                    </td>
                    <td class="p-4 align-top">
                        <div class="flex items-center gap-2">
                            <span class="opacity-60 group-hover:opacity-100 transition-opacity">${typeIcon}</span>
                            <div class="text-sm font-bold text-gray-800">${t.description}</div>
                        </div>
                        <div class="text-[9px] text-gray-600 font-semibold tracking-wider mt-1 ml-6">${displayTime}</div>
                        ${t.payment_type ? `<div class="mt-2 ml-6 flex items-center gap-2">
                            <span class="text-[9px] bg-amber-100/50 text-amber-700 px-1.5 py-0.5 rounded border border-amber-200 uppercase font-black tracking-tighter">${t.payment_type}</span>
                            ${t.payment_proof ? `<a href="../uploads/payments/${t.payment_proof}" target="_blank" class="text-blue-600 hover:text-blue-800 text-[10px] ml-2"><i class="fas fa-paperclip"></i> Proof</a>` : ''}
                        </div>` : ''}
                    </td>
                    <td class="p-4 text-center align-top">
                        <span class="text-[9px] font-black px-2 py-1 rounded-full ${t.type === 'Purchase' ? 'bg-amber-100 text-amber-700' : 'bg-emerald-100 text-emerald-700'} uppercase tracking-widest">${t.type}</span>
                    </td>
                    <td class="p-4 text-right align-top tabular-nums">
                        ${parseFloat(t.debit) > 0 ? `<span class="font-black text-gray-900 text-sm tracking-tighter">${formatCurrency(t.debit)}</span>` : '<span class="text-gray-400 font-bold">-</span>'}
                    </td>
                    <td class="p-4 text-right align-top tabular-nums">
                        ${parseFloat(t.credit) > 0 ? `<span class="font-black text-emerald-700 text-sm tracking-tighter">${formatCurrency(t.credit)}</span>` : '<span class="text-gray-400 font-bold">-</span>'}
                    </td>
                    <td class="p-4 text-right font-black ${isDebt ? 'text-red-600' : 'text-emerald-600'} bg-gray-50/30 align-top tabular-nums group-hover:bg-gray-100/50 transition-colors shadow-inner">
                        <span class="text-sm tracking-tighter">${formatCurrency(t.current_running_balance)}</span>
                    </td>
                    <td class="p-4 text-center align-top">
                        <div class="flex justify-center space-x-1 opacity-70 group-hover:opacity-100 transition-opacity">
                            ${canEdit ? `
                                <button onclick="prepareEdit('${t.id}')" class="w-8 h-8 flex items-center justify-center text-blue-400 hover:bg-blue-50 rounded-full transition active:scale-90" title="Edit">
                                    <i class="fas fa-edit text-xs"></i>
                                </button>
                                <button onclick="confirmDelete('dealer_ledger.php?id=<?= $dealer_id ?>&delete_txn=${encodeURIComponent(t.txn_ids.join(','))}')" class="w-8 h-8 flex items-center justify-center text-red-400 hover:bg-red-50 rounded-full transition active:scale-90" title="${t.is_batch ? 'Delete Entire Batch' : 'Delete'}">
                                    <i class="fas fa-trash-alt text-xs"></i>
                                </button>
                            ` : '-'}
                        </div>
                    </td>
                </tr>`;
            }
        });
        
        return html;
    }

    function openModal(type) {
        document.getElementById('txnType').value = type;
        document.getElementById('txn_id').value = '';
        document.getElementById('txnDate').value = new Date().toISOString().split('T')[0];
        document.getElementById('txnAmount').value = '';
        document.getElementById('txnDesc').value = '';
        document.getElementById('txnPaymentType').value = 'Cash';
        document.getElementById('existingProof').value = '';
        document.getElementById('txnPaymentProof').value = '';
        document.getElementById('payTotalCheck').checked = false;
        
        let title = "Record Transaction";
        if(type == 'Purchase') title = "Record Goods";
        else if(type == 'Payment') title = "Record Payment";
        else if(type == 'Advance') {
            title = "Record Advance Payment";
            document.getElementById('txnDesc').value = 'Advance Payment';
        }
        else if(type == 'Debt') title = "Record Outstanding Debt";
        
        document.getElementById('modalTitle').innerText = title;
        
        // Handle Debt Display for Payment
        const debtDisplay = document.getElementById('modalDebtDisplay');
        const payTotalWrapper = document.getElementById('payTotalWrapper');
        const paymentFields = document.getElementById('paymentFields');
        
        if (type == 'Payment' || type == 'Advance') {
            if(type == 'Payment') {
                debtDisplay.classList.remove('hidden');
                document.getElementById('modalDebtAmount').innerText = formatCurrency(currentDebtValue);
                if(payTotalWrapper) payTotalWrapper.classList.remove('hidden');
            } else {
                debtDisplay.classList.add('hidden'); // Advance doesn't care about debt limit
                if(payTotalWrapper) payTotalWrapper.classList.add('hidden');
            }
            if(paymentFields) paymentFields.classList.remove('hidden');
        } else {
            debtDisplay.classList.add('hidden');
            if(payTotalWrapper) payTotalWrapper.classList.add('hidden');
            if(paymentFields) paymentFields.classList.add('hidden');
        }
        
        document.getElementById('txnModal').classList.remove('hidden');
        document.getElementById('txnModal').classList.add('flex');
    }
    
    function validateTransaction() {
        const type = document.getElementById('txnType').value;
        if (type === 'Payment') {
            const enteredAmount = parseFloat(document.getElementById('txnAmount').value) || 0;
            // Allow small buffer? No, strict.
            // If currentDebtValue < 0, it means dealer owes us? No, Debt is normally Payable (We owe dealer).
            // If balance is positive, we owe dealer.
            // If entered amount > currentDebtValue, we are paying more than we owe.
            
            if (currentDebtValue > 0 && enteredAmount > currentDebtValue) {
                showAlert(`You cannot pay more than the outstanding debt (${formatCurrency(currentDebtValue)}).`, 'Payment Limit Reached');
                return false;
            }
        }
        return true;
    }

    function togglePayTotal() {
        const check = document.getElementById('payTotalCheck');
        const amountInput = document.getElementById('txnAmount');
        // Use Global currentDebtValue instead of reading DOM
        
        if (check.checked) {
            // Only autofill if debt is positive
            if (currentDebtValue > 0) {
                amountInput.value = currentDebtValue.toFixed(2);
            } else {
                amountInput.value = '0';
            }
        } else {
            amountInput.value = '';
        }
    }

    function prepareEdit(id) {
        const txn = allTxns.find(t => t.id == id);
        if (txn) {
            editTxn(txn);
        }
    }

    function editTxn(data) {
        document.getElementById('txnType').value = data.type;
        document.getElementById('txn_id').value = data.id;
        document.getElementById('txnDate').value = data.date.substring(0, 10);
        document.getElementById('txnAmount').value = (Number(data.debit) > 0) ? data.debit : data.credit;
        document.getElementById('txnDesc').value = data.description;
        document.getElementById('txnPaymentType').value = data.payment_type || 'Cash';
        document.getElementById('existingProof').value = data.payment_proof || '';
        document.getElementById('payTotalCheck').checked = false;
        
        const title = "Edit " + data.type;
        document.getElementById('modalTitle').innerText = title;
        
        // Hide debt limits on edit? Or enforce? 
        // If editing, we might change history. Let's keep it simple and hide extra displays for Edit mode to avoid confusion, 
        // as "current debt" might change if we edit a past transaction.
        document.getElementById('modalDebtDisplay').classList.add('hidden');
        
        const paymentFields = document.getElementById('paymentFields');
        if (data.type === 'Payment') {
            if (paymentFields) paymentFields.classList.remove('hidden');
        } else {
            if (paymentFields) paymentFields.classList.add('hidden');
        }
        
        document.getElementById('txnModal').classList.remove('hidden');
        document.getElementById('txnModal').classList.add('flex');
    }
    
    // RE-INJECT FUNCTIONS AND INIT
    document.addEventListener('DOMContentLoaded', () => {
       renderTable(); // Initial Render
       
       // Move modal to body to fix stacking context/clipping issues
       const modal = document.getElementById('txnModal');
       if(modal) document.body.appendChild(modal);
    });

    function confirmDelete(url) {
        showConfirm("Are you sure? If this transaction is linked to a restock or initial stock, the stock quantity will also be reverted.", function() {
            window.location.href = url;
        }, "Confirm Delete");
    }



    function downloadCompleteLedger() {
        const oldFrom = document.getElementById('dateFrom').value;
        const oldTo = document.getElementById('dateTo').value;
        
        document.getElementById('dateFrom').value = '';
        document.getElementById('dateTo').value = '';
        
        renderTable();
        printReport();
        
        document.getElementById('dateFrom').value = oldFrom;
        document.getElementById('dateTo').value = oldTo;
        renderTable();
    }

    function printReport() {
        const element = document.getElementById('printableArea');
        const content = element.innerHTML;

        const printWindow = window.open('', '_blank');
        printWindow.document.write('<html><head><title>Print Ledger</title><link rel="icon" type="image/png" href="../assets/img/favicon.png"><style>body { font-family: sans-serif; }</style></head><body>');
        printWindow.document.write(content);
        printWindow.document.write('</body></html>');
        printWindow.document.close();
        printWindow.focus();
        setTimeout(() => {
            printWindow.print();
            printWindow.close();
        }, 500);
    }
</script>

<?php include '../includes/footer.php'; echo '</main></div></body></html>'; ?>
