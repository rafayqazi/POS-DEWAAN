<?php
require_once __DIR__ . '/session.php';
// Core System Configuration
if (!is_dir(__DIR__ . '/../.git')) {
    $dir = str_replace('\\', '/', dirname($_SERVER['PHP_SELF']));
    $contact_rel = preg_match('#/pages/[^/]+$#', $dir) ? '../system/contact_developer.php' : (basename($dir) == 'pages' ? 'system/contact_developer.php' : 'pages/system/contact_developer.php');
    if (file_exists(__DIR__ . '/../pages/system/contact_developer.php')) {
        header("Location: " . $contact_rel);
        exit();
    } else {
        die("Critical system folder is missing... contact to developer: 03000358189");
    }
}
define('DATA_DIR', __DIR__ . '/../data/');

// Ensure data and session directories exist
if (!is_dir(DATA_DIR)) {
    mkdir(DATA_DIR, 0777, true);
}
if (!is_dir(DATA_DIR . 'sessions')) {
    mkdir(DATA_DIR . 'sessions', 0777, true);
}

// --- CSV Helper Functions ---

/**
 * Get full path for a table's CSV file
 */
function getCSVPath($table) {
    return DATA_DIR . $table . '.csv';
}

/**
 * Initialize a CSV file with headers if it doesn't exist
 */
function initCSV($table, $headers) {
    $path = getCSVPath($table);
    if (!file_exists($path)) {
        $fp = fopen($path, 'w');
        fputcsv($fp, $headers);
        fclose($fp);
    }
}

/**
 * Read all data from a CSV file
 * Returns an array of associative arrays
 */
/**
 * Read all data from a CSV file with shared lock
 * Returns an array of associative arrays
 */
function readCSV($table) {
    // START TRANSACTION (READ)
    $path = getCSVPath($table);
    if (!file_exists($path)) return [];

    $data = [];
    $handle = fopen($path, "r");
    if ($handle !== FALSE) {
        // Acquire Shared Lock
        if (flock($handle, LOCK_SH)) {
            $headers = fgetcsv($handle);
            if ($headers) {
                while (($row = fgetcsv($handle)) !== FALSE) {
                    if (count($headers) == count($row)) {
                        $data[] = array_combine($headers, $row);
                    }
                }
            }
            flock($handle, LOCK_UN);
        }
        fclose($handle);
    }
    return $data;
}

/**
 * Insert a new row into the CSV with exclusive lock
 */
function insertCSV($table, $row_data) {
    // START TRANSACTION (WRITE)
    $path = getCSVPath($table);
    
    // Ensure file exists and has headers (safely)
    if (!file_exists($path)) {
        $headers = array_keys($row_data);
        if (!in_array('id', $headers)) array_unshift($headers, 'id');
        if (!in_array('created_at', $headers)) $headers[] = 'created_at';
        writeCSV($table, [], $headers); // Initialize
    }

    $retId = false;
    
    $fp = fopen($path, 'r+'); // Open for reading and writing
    if ($fp && flock($fp, LOCK_EX)) {
        // Read headers
        $headers = fgetcsv($fp);
        
        // Read all existing data to find max ID
        $last_id = 0;
        while (($row = fgetcsv($fp)) !== FALSE) {
            if ($headers && count($row) == count($headers)) {
                $id_index = array_search('id', $headers);
                if ($id_index !== false && isset($row[$id_index])) {
                    $id_val = $row[$id_index];
                    // Use regex to ensure it's a pure integer string to avoid scientific notation confusion
                    if (preg_match('/^[0-9]+$/', $id_val)) {
                        $id_int = (int)$id_val;
                        // Only consider IDs within a reasonable range to prevent overflow corruption
                        if ($id_int > $last_id && $id_int < 2000000000) { 
                            $last_id = $id_int;
                        }
                    }
                }
            }
        }

        // Generate ID / Defaults
        if (in_array('id', $headers) && !isset($row_data['id'])) {
            $row_data['id'] = $last_id + 1;
        }
        $retId = $row_data['id'];

        // Prepare new row
        $csv_row = [];
        foreach ($headers as $col) {
            $csv_row[] = isset($row_data[$col]) ? $row_data[$col] : ''; 
        }

        // Move pointer to end to append
        fseek($fp, 0, SEEK_END);
        fputcsv($fp, $csv_row);

        flock($fp, LOCK_UN);
        fclose($fp);
    } elseif ($fp) {
        fclose($fp);
    }

    return $retId;
}

/**
 * Repair corrupted IDs in a CSV file (e.g. scientific notation or huge duplicates)
 */
function repairCSVIds($table) {
    $path = getCSVPath($table);
    if (!file_exists($path)) return false;
    
    $fp = fopen($path, 'r+');
    if (!$fp) return false;
    
    // Acquire Exclusive Lock
    if (flock($fp, LOCK_EX)) {
        $headers = fgetcsv($fp);
        if (!$headers || !in_array('id', $headers)) {
            flock($fp, LOCK_UN);
            fclose($fp);
            return false;
        }
        
        $id_index = array_search('id', $headers);
        $rows = [];
        $needs_repair = false;
        $max_valid_id = 0;
        $seen_ids = [];

        while (($row = fgetcsv($fp)) !== FALSE) {
            if (count($headers) == count($row)) {
                $id_val = $row[$id_index];
                // Check if ID is scientific notation, contains 'E', or is huge, or is duplicate
                $is_corrupted = !preg_match('/^[0-9]+$/', $id_val) || (float)$id_val > 2000000000 || isset($seen_ids[$id_val]);
                
                if ($is_corrupted) {
                    $needs_repair = true;
                } else {
                    $max_valid_id = max($max_valid_id, (int)$id_val);
                    $seen_ids[$id_val] = true;
                }
                $rows[] = $row;
            }
        }
        
        if ($needs_repair) {
            // Re-assign IDs for corrupted or duplicate ones
            $reassigned_count = 0;
            $temp_seen = [];
            foreach ($rows as &$row) {
                $id_val = $row[$id_index];
                $is_corrupted = !preg_match('/^[0-9]+$/', $id_val) || (float)$id_val > 2000000000 || isset($temp_seen[$id_val]);
                
                if ($is_corrupted) {
                    $id_val = ++$max_valid_id;
                    $row[$id_index] = $id_val;
                    $reassigned_count++;
                }
                $temp_seen[$id_val] = true;
            }
            
            // Write back to file
            rewind($fp);
            ftruncate($fp, 0);
            fputcsv($fp, $headers);
            foreach ($rows as $r) {
                fputcsv($fp, $r);
            }
            error_log("Repaired $reassigned_count IDs in $table.csv");
        }
        
        flock($fp, LOCK_UN);
        fclose($fp);
        return $needs_repair;
    }
    fclose($fp);
    return false;
}

/**
 * Update a row by ID with exclusive lock
 */
function updateCSV($table, $id, $new_data) {
    $path = getCSVPath($table);
    if (!file_exists($path)) return false;

    $fp = fopen($path, 'r+');
    if ($fp && flock($fp, LOCK_EX)) {
        $headers = fgetcsv($fp);
        
        if (!$headers) {
            flock($fp, LOCK_UN);
            fclose($fp);
            return false;
        }

        $rows = [];
        
        while (($r = fgetcsv($fp)) !== FALSE) {
             if (count($r) == count($headers)) {
                 $rows[] = array_combine($headers, $r);
             }
        }

        // Rewrite file from scratch (truncate)
        ftruncate($fp, 0);
        rewind($fp);
        fputcsv($fp, $headers);

        foreach ($rows as $row) {
            if ($row['id'] == $id) {
                // Merge data
                foreach ($new_data as $k => $v) {
                    if (array_key_exists($k, $row)) {
                        $row[$k] = $v;
                    }
                }
            }
            // Write row ensuring order
            $csv_row = [];
            foreach ($headers as $h) {
                $csv_row[] = $row[$h];
            }
            fputcsv($fp, $csv_row);
        }

        flock($fp, LOCK_UN);
        fclose($fp);
        return true;
    } elseif ($fp) {
        fclose($fp);
    }
    return false;
}

/**
 * Delete a row by ID with exclusive lock
 */
function deleteCSV($table, $id) {
    $path = getCSVPath($table);
    if (!file_exists($path)) return false;

    $fp = fopen($path, 'r+');
    if ($fp && flock($fp, LOCK_EX)) {
        $headers = fgetcsv($fp);
        
        if (!$headers) {
            flock($fp, LOCK_UN);
            fclose($fp);
            return false;
        }

        $rows = [];
        while (($r = fgetcsv($fp)) !== FALSE) {
             $rows[] = $r;
        }

        ftruncate($fp, 0);
        rewind($fp);
        fputcsv($fp, $headers);

        foreach ($rows as $r) {
            if (count($r) == count($headers)) {
                $row = array_combine($headers, $r);
                if ($row['id'] != $id) {
                    fputcsv($fp, $r);
                }
            }
        }

        flock($fp, LOCK_UN);
        fclose($fp);
        return true;
    } elseif ($fp) {
        fclose($fp);
    }
    return false;
}

/**
 * Write a full array of data to CSV (replaces entire file)
 * USE WITH CAUTION: Overwrites everything.
 */
function writeCSV($table, $data, $custom_headers = null) {
    $path = getCSVPath($table);
    
    // Determine headers
    $headers = $custom_headers;
    if (!$headers && !empty($data)) {
        $headers = array_keys(reset($data));
    }
    
    // Preserve existing headers if not provided
    if (!$headers && file_exists($path)) {
        $f = fopen($path, 'r');
        $headers = fgetcsv($f);
        fclose($f);
    }

    if (!$headers) return false;
    
    $fp = fopen($path, 'w'); // 'w' truncates, but we lock immediately
    if ($fp && flock($fp, LOCK_EX)) {
        fputcsv($fp, $headers);
        foreach ($data as $row) {
            $csv_row = [];
            foreach ($headers as $h) {
                $csv_row[] = isset($row[$h]) ? $row[$h] : '';
            }
            fputcsv($fp, $csv_row);
        }
        flock($fp, LOCK_UN);
        fclose($fp);
    } elseif ($fp) {
        fclose($fp);
    }
    return true;
}

/**
 * Find a single row by ID
 */
function findCSV($table, $id) {
    // readCSV already handles locking
    $rows = readCSV($table);
    foreach ($rows as $row) {
        if ($row['id'] == $id) return $row;
    }
    return null;
}

/**
 * Transaction Helper
 * Reads a table securely, allows modification via callback, and writes back.
 * Ensures no other process changes the file in between read and write.
 */
/**
 * Get a setting value by key
 */
/**
 * Get a setting value by key with static caching
 */
function getSetting($key, $default = '') {
    static $settings_cache = null;
    
    if ($settings_cache === null) {
        $settings_cache = readCSV('settings');
    }
    
    foreach ($settings_cache as $s) {
        if ($s['key'] == $key) return $s['value'];
    }
    return $default;
}

/**
 * Update or insert a setting and invalidate cache
 */
function updateSetting($key, $value) {
    if (findSettingId($key)) {
        updateCSV('settings', findSettingId($key), ['value' => $value]);
    } else {
        insertCSV('settings', ['key' => $key, 'value' => $value]);
    }
}

function findSettingId($key) {
    $settings = readCSV('settings');
    foreach ($settings as $s) {
        if ($s['key'] == $key) return $s['id'];
    }
    return null;
}

function processCSVTransaction($table, $callback) {
    $path = getCSVPath($table);
    if (!file_exists($path)) return false;

    $fp = fopen($path, 'r+');
    if (!$fp) return false;

    if (flock($fp, LOCK_EX)) { // Exclusive Lock
        // 1. Read Data
        $headers = fgetcsv($fp);
        $data = [];
        if ($headers) {
            while (($row = fgetcsv($fp)) !== FALSE) {
                if (count($row) == count($headers)) {
                    $data[] = array_combine($headers, $row);
                }
            }
        }

        // 2. Execute Callback (Modify Data)
        // Callback signature: function($data) { return $modified_data; }
        // Pass $data by reference is also possible, but return is safer for logic
        $newData = $callback($data);

        if ($newData !== false) { // distinct from empty array
            // 3. Write Back
            ftruncate($fp, 0);
            rewind($fp);
            fputcsv($fp, $headers);
            foreach ($newData as $row) {
                 $csv_row = [];
                 foreach ($headers as $h) {
                     $csv_row[] = isset($row[$h]) ? $row[$h] : '';
                 }
                 fputcsv($fp, $csv_row);
            }
        }

        flock($fp, LOCK_UN);
        fclose($fp);
        return true;
    } 
    
    fclose($fp);
    return false;
}

// Initialize tables if they don't exist
initCSV('units', ['id', 'name']);
initCSV('categories', ['id', 'name']);
initCSV('settings', ['id', 'key', 'value']);
initCSV('dealer_transactions', ['id', 'dealer_id', 'type', 'debit', 'credit', 'description', 'date', 'created_at', 'restock_id', 'payment_type', 'payment_proof', 'return_id']);
initCSV('customer_transactions', ['id', 'customer_id', 'type', 'debit', 'credit', 'description', 'date', 'created_at', 'sale_id', 'payment_type', 'payment_proof', 'return_id', 'discount']);
initCSV('restocks', ['id', 'product_id', 'product_name', 'quantity', 'new_buy_price', 'old_buy_price', 'new_sell_price', 'old_sell_price', 'dealer_id', 'dealer_name', 'amount_paid', 'date', 'expiry_date', 'remarks', 'created_at']);
initCSV('expenses', ['id', 'date', 'category', 'title', 'amount', 'description', 'created_at']);
initCSV('users', ['id', 'username', 'password', 'role', 'related_id', 'created_at', 'plain_password']);

// Seed defaults only if files do not exist (fresh install)
if (!file_exists(getCSVPath('users'))) {
    insertCSV('users', [
        'username' => 'admin',
        'password' => password_hash('admin123', PASSWORD_DEFAULT),
        'role' => 'Admin',
        'created_at' => date('Y-m-d H:i:s'),
        'plain_password' => 'admin123'
    ]);
}
if (!file_exists(getCSVPath('settings'))) {
    updateSetting('expiry_notify_days', '7');
    updateSetting('recovery_notify_days', '7');
}

if (!file_exists(getCSVPath('units'))) {
    insertCSV('units', ['name' => 'Katta']);
    insertCSV('units', ['name' => 'Ctn']);
    insertCSV('units', ['name' => 'KG']);
}
if (!file_exists(getCSVPath('categories'))) {
    insertCSV('categories', ['name' => 'Fertilizer']);
    insertCSV('categories', ['name' => 'Pesticide']);
    insertCSV('categories', ['name' => 'Other']);
}

/**
 * Execute all DB migrations only if needed
 */
function runMigrations() {
    $current_version = (int)getSetting('db_schema_version', '0');
    $latest_version = 9;

    if ($current_version >= $latest_version) {
        return; // Already up to date
    }

    // ----------------------------------------------------
    // MIGRATION 1: All legacy header fixes
    // ----------------------------------------------------
    
    // Fix missing headers in restocks.csv
    $restockPath = getCSVPath('restocks');
    if (file_exists($restockPath)) {
        $fp_mig = fopen($restockPath, 'r');
        if ($fp_mig) {
            $headers = fgetcsv($fp_mig);
            fclose($fp_mig);
            if ($headers && !in_array('expiry_date', $headers)) {
                $data = readCSV('restocks');
                $newHeaders = array_merge($headers, ['expiry_date', 'remarks']);
                writeCSV('restocks', $data, array_unique($newHeaders));
            }
        }
    }

    // Fix headers in dealers.csv
    $dealerPath = getCSVPath('dealers');
    if (file_exists($dealerPath)) {
        $fp_mig = fopen($dealerPath, 'r');
        if ($fp_mig) {
            $headers = fgetcsv($fp_mig);
            fclose($fp_mig);
            if ($headers && !in_array('phone', $headers)) {
                $data = readCSV('dealers');
                foreach ($data as &$d) {
                    if (isset($d['contact'])) {
                        $d['phone'] = $d['contact'];
                        unset($d['contact']);
                    }
                    if (!isset($d['address'])) {
                        $d['address'] = '';
                    }
                }
                writeCSV('dealers', $data, ['id', 'name', 'phone', 'address', 'created_at']);
            }
        }
    }

    // Fix headers in sales.csv
    $salesPath = getCSVPath('sales');
    if (file_exists($salesPath)) {
        $fp_mig = fopen($salesPath, 'r');
        if ($fp_mig) {
            $headers = fgetcsv($fp_mig);
            fclose($fp_mig);
            if ($headers && (!in_array('due_date', $headers) || !in_array('discount', $headers))) {
                $data = readCSV('sales');
                foreach ($data as &$s) {
                    if (!isset($s['remarks'])) $s['remarks'] = '';
                    if (!isset($s['due_date'])) $s['due_date'] = '';
                    if (!isset($s['discount'])) $s['discount'] = '0';
                }
                $newHeaders = array_merge($headers, ['remarks', 'due_date', 'discount']);
                writeCSV('sales', $data, array_unique($newHeaders));
            }
        }
    }

    // Add due_date to customer_transactions.csv
    $custTxnPath = getCSVPath('customer_transactions');
    if (file_exists($custTxnPath)) {
        $fp_mig = fopen($custTxnPath, 'r');
        if ($fp_mig) {
            $headers = fgetcsv($fp_mig);
            fclose($fp_mig);
            if ($headers && !in_array('due_date', $headers)) {
                $data = readCSV('customer_transactions');
                $newHeaders = array_merge($headers, ['due_date']);
                writeCSV('customer_transactions', $data, array_unique($newHeaders));
            }
        }
    }

    // Payment Fields for Transactions
    foreach (['customer_transactions', 'dealer_transactions'] as $tbl) {
        $p = getCSVPath($tbl);
        if (file_exists($p)) {
            $fp_mig = fopen($p, 'r');
            if ($fp_mig) {
                $headers = fgetcsv($fp_mig);
                fclose($fp_mig);
                if ($headers && !in_array('payment_type', $headers)) {
                    $data = readCSV($tbl);
                    foreach ($data as &$row) {
                        $row['payment_type'] = (isset($row['type']) && $row['type'] == 'Payment') ? 'Cash' : '';
                        $row['payment_proof'] = '';
                    }
                    $newHeaders = array_merge($headers, ['payment_type', 'payment_proof']);
                    writeCSV($tbl, $data, array_unique($newHeaders));
                }
            }
        }
    }

    // Add returned_qty and unit to sale_items.csv
    $saleItemsPath = getCSVPath('sale_items');
    if (file_exists($saleItemsPath)) {
        $fp_mig = fopen($saleItemsPath, 'r');
        if ($fp_mig) {
            $headers = fgetcsv($fp_mig);
            fclose($fp_mig);
            if ($headers && (!in_array('returned_qty', $headers) || !in_array('unit', $headers))) {
                $data = readCSV('sale_items');
                $newHeaders = array_merge($headers, ['returned_qty', 'unit']);
                writeCSV('sale_items', $data, array_unique($newHeaders));
            }
        }
    }

    // ----------------------------------------------------
    // MIGRATION 2: User Roles and Related IDs
    // ----------------------------------------------------
    $userPath = getCSVPath('users');
    if (file_exists($userPath)) {
        $fp_mig = fopen($userPath, 'r');
        if ($fp_mig) {
            $headers = fgetcsv($fp_mig);
            fclose($fp_mig);
            if ($headers && !in_array('role', $headers)) {
                $data = readCSV('users');
                foreach ($data as &$u) {
                    if (!isset($u['role'])) $u['role'] = 'Admin';
                    if (!isset($u['related_id'])) $u['related_id'] = '';
                }
                writeCSV('users', $data, ['id', 'username', 'password', 'role', 'related_id', 'created_at']);
            }
        }
    }

    // ----------------------------------------------------
    // MIGRATION 3: Plain Password for Admin visibility
    // ----------------------------------------------------
    $userPath = getCSVPath('users');
    if (file_exists($userPath)) {
        $fp_mig = fopen($userPath, 'r');
        if ($fp_mig) {
            $headers = fgetcsv($fp_mig);
            fclose($fp_mig);
            if ($headers && !in_array('plain_password', $headers)) {
                $data = readCSV('users');
                foreach ($data as &$u) {
                    if (!isset($u['plain_password'])) $u['plain_password'] = ''; 
                }
                writeCSV('users', $data, ['id', 'username', 'password', 'role', 'related_id', 'created_at', 'plain_password']);
            }
        }
    }

    // ----------------------------------------------------
    // MIGRATION 4: Add return_id to transactions
    // ----------------------------------------------------
    foreach (['customer_transactions', 'dealer_transactions'] as $tbl) {
        $p = getCSVPath($tbl);
        if (file_exists($p)) {
            $fp_mig = fopen($p, 'r');
            if ($fp_mig) {
                $headers = fgetcsv($fp_mig);
                fclose($fp_mig);
                if ($headers && !in_array('return_id', $headers)) {
                    $data = readCSV($tbl);
                    $newHeaders = array_merge($headers, ['return_id']);
                    writeCSV($tbl, $data, array_unique($newHeaders));
                }
            }
        }
    }

    // ----------------------------------------------------
    // MIGRATION 5: Add discount to customer_transactions
    // ----------------------------------------------------
    $custTxnPath = getCSVPath('customer_transactions');
    if (file_exists($custTxnPath)) {
        $fp_mig = fopen($custTxnPath, 'r');
        if ($fp_mig) {
            $headers = fgetcsv($fp_mig);
            fclose($fp_mig);
            if ($headers && !in_array('discount', $headers)) {
                $data = readCSV('customer_transactions');
                foreach ($data as &$row) {
                    $row['discount'] = '0';
                }
                $newHeaders = array_merge($headers, ['discount']);
                writeCSV('customer_transactions', $data, array_unique($newHeaders));
            }
        }
    }

    // ----------------------------------------------------
    // MIGRATION 6: Add factors and AVCO to products
    // ----------------------------------------------------
    $prodPath = getCSVPath('products');
    if (file_exists($prodPath)) {
        $fp_mig = fopen($prodPath, 'r');
        if ($fp_mig) {
            $headers = fgetcsv($fp_mig);
            fclose($fp_mig);
            if ($headers && !in_array('factor_level2', $headers)) {
                $data = readCSV('products');
                foreach ($data as &$p) {
                    if (!isset($p['factor_level2'])) $p['factor_level2'] = '1';
                    if (!isset($p['factor_level3'])) $p['factor_level3'] = '1';
                    if (!isset($p['avg_buy_price'])) $p['avg_buy_price'] = $p['buy_price'] ?? '0';
                }
                $newHeaders = array_merge($headers, ['factor_level2', 'factor_level3', 'avg_buy_price']);
                writeCSV('products', $data, array_unique($newHeaders));
            }
        }
    }

    // ----------------------------------------------------
    // MIGRATION 7: Add unit to sale_items.csv headers
    // ----------------------------------------------------
    if ($current_version < 7) {
        $saleItemsPath = getCSVPath('sale_items');
        if (file_exists($saleItemsPath)) {
            $fp_mig = fopen($saleItemsPath, 'r');
            if ($fp_mig) {
                $headers = fgetcsv($fp_mig);
                fclose($fp_mig);
                if ($headers && !in_array('unit', $headers)) {
                    $data = readCSV('sale_items');
                    $newHeaders = array_merge($headers, ['unit']);
                    writeCSV('sale_items', $data, array_unique($newHeaders));
                }
            }
        }
    }

    // ----------------------------------------------------
    // MIGRATION 8: Add linked_dealer_id to customers.csv
    // ----------------------------------------------------
    if ($current_version < 8) {
        $customerPath = getCSVPath('customers');
        if (file_exists($customerPath)) {
            $fp_mig = fopen($customerPath, 'r');
            if ($fp_mig) {
                $headers = fgetcsv($fp_mig);
                fclose($fp_mig);
                if ($headers && !in_array('linked_dealer_id', $headers)) {
                    $data = readCSV('customers');
                    foreach ($data as &$c) {
                        if (!isset($c['linked_dealer_id'])) $c['linked_dealer_id'] = '';
                    }
                    $newHeaders = array_merge($headers, ['linked_dealer_id']);
                    writeCSV('customers', $data, array_unique($newHeaders));
                }
            }
        }
    }

    // ----------------------------------------------------
    // MIGRATION 9: Add bilty and cargo to expenses.csv
    // ----------------------------------------------------
    if ($current_version < 9) {
        $expensePath = getCSVPath('expenses');
        if (file_exists($expensePath)) {
            $fp_mig = fopen($expensePath, 'r');
            if ($fp_mig) {
                $headers = fgetcsv($fp_mig);
                fclose($fp_mig);
                if ($headers && !in_array('bilty', $headers)) {
                    $data = readCSV('expenses');
                    foreach ($data as &$e) {
                        if (!isset($e['bilty'])) $e['bilty'] = '';
                        if (!isset($e['cargo'])) $e['cargo'] = '';
                    }
                    $newHeaders = array_merge($headers, ['bilty', 'cargo']);
                    writeCSV('expenses', $data, array_unique($newHeaders));
                }
            }
        }
    }

    // Mark migration as done
    updateSetting('db_schema_version', '9');
}

// Run Migrations (only runs if version < latest)
runMigrations();

/**
 * Ensure a CSV file contains all required headers.
 * Adds missing columns with default values if they are absent.
 */
function ensureCSVHeaders($table, $required_headers) {
    $path = getCSVPath($table);
    if (!file_exists($path)) {
        return;
    }
    
    $fp = fopen($path, 'r');
    if (!$fp) return;
    $headers = fgetcsv($fp);
    fclose($fp);
    
    if (!$headers) return;
    
    $missing = [];
    foreach ($required_headers as $req) {
        if (!in_array($req, $headers)) {
            $missing[] = $req;
        }
    }
    
    if (!empty($missing)) {
        $data = readCSV($table);
        foreach ($data as &$row) {
            foreach ($missing as $col) {
                if (in_array($col, ['discount', 'returned_qty'])) {
                    $row[$col] = '0';
                } else {
                    $row[$col] = '';
                }
            }
        }
        $newHeaders = array_merge($headers, $missing);
        writeCSV($table, $data, array_unique($newHeaders));
    }
}

// Ensure all CSV files have their required headers (fixes any truncation/corruption issues)
ensureCSVHeaders('customer_transactions', ['id', 'customer_id', 'type', 'debit', 'credit', 'description', 'date', 'created_at', 'sale_id', 'payment_type', 'payment_proof', 'return_id', 'discount', 'due_date']);
ensureCSVHeaders('dealer_transactions', ['id', 'dealer_id', 'type', 'debit', 'credit', 'description', 'date', 'created_at', 'restock_id', 'payment_type', 'payment_proof', 'return_id']);
ensureCSVHeaders('sales', ['id', 'customer_id', 'total_amount', 'paid_amount', 'payment_method', 'sale_date', 'remarks', 'due_date', 'discount']);
ensureCSVHeaders('sale_items', ['id', 'sale_id', 'product_id', 'quantity', 'price_per_unit', 'total_price', 'buy_price', 'avg_buy_price', 'returned_qty', 'unit']);
ensureCSVHeaders('customers', ['id', 'name', 'phone', 'address', 'created_at', 'linked_dealer_id']);
ensureCSVHeaders('dealers', ['id', 'name', 'phone', 'address', 'created_at']);
ensureCSVHeaders('expenses', ['id', 'date', 'category', 'title', 'amount', 'description', 'created_at', 'bilty', 'cargo']);
ensureCSVHeaders('users', ['id', 'username', 'password', 'role', 'related_id', 'created_at', 'plain_password']);
?>
