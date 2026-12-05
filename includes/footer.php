</div>
<footer class="mt-8 py-4 text-center text-gray-500 text-xs border-t border-gray-200 bg-gray-50/50">
    <?php $_f_dir = str_replace('\\', '/', dirname($_SERVER['PHP_SELF'])); $_f_base = preg_match('#/pages/[^/]+$#', $_f_dir) ? '../../' : ((basename($_f_dir) == 'pages') ? '../' : ''); ?>
    <div class="flex flex-wrap justify-center gap-4 mb-2">
        <a href="<?= $_f_base ?>pages/system/about_developer.php" class="hover:text-teal-700 font-semibold transition-colors">About Developer</a>
        <span class="text-gray-300">|</span>
        <a href="<?= $_f_base ?>pages/system/license.php" class="hover:text-teal-700 font-semibold transition-colors">Software License</a>
    </div>
    <div class="mb-1">
        Software by <span class="font-bold text-teal-700">Abdul Rafay</span> 
        <span class="mx-2 text-gray-300">|</span> 
        <i class="fab fa-whatsapp text-green-500 text-sm mr-1"></i><span class="font-medium text-gray-700">03000358189 / 03710273699</span>
        <span class="mx-2 text-gray-300">|</span>
        &copy; <?= date('Y') ?> <strong class="text-gray-700"><?= getSetting('business_name', 'Fashion Shines') ?></strong>.
    </div>
</footer>
<?php
// Auto-dispatch global toast notifications for session/query/page flash messages
$_toast_queue = [];
if (!empty($_SESSION['success']) && is_string($_SESSION['success'])) {
    $_toast_queue[] = ['msg' => $_SESSION['success'], 'type' => 'success'];
    unset($_SESSION['success']);
}
if (!empty($_SESSION['error']) && is_string($_SESSION['error'])) {
    $_toast_queue[] = ['msg' => $_SESSION['error'], 'type' => 'error'];
    unset($_SESSION['error']);
}
if (!empty($_SESSION['warning']) && is_string($_SESSION['warning'])) {
    $_toast_queue[] = ['msg' => $_SESSION['warning'], 'type' => 'warning'];
    unset($_SESSION['warning']);
}
if (!empty($_SESSION['info']) && is_string($_SESSION['info'])) {
    $_toast_queue[] = ['msg' => $_SESSION['info'], 'type' => 'info'];
    unset($_SESSION['info']);
}
if (isset($success) && is_string($success) && $success !== '') {
    $_toast_queue[] = ['msg' => $success, 'type' => 'success'];
}
if (isset($error) && is_string($error) && $error !== '') {
    $_toast_queue[] = ['msg' => $error, 'type' => 'error'];
}
if (!empty($_GET['msg']) && is_string($_GET['msg'])) {
    $_msg_map = ['deleted' => 'Record deleted successfully!', 'restocked' => 'Inventory restocked successfully!'];
    $_raw_msg = trim($_GET['msg']);
    $_toast_queue[] = ['msg' => $_msg_map[$_raw_msg] ?? $_raw_msg, 'type' => 'success'];
}
if (!empty($_GET['error']) && is_string($_GET['error'])) {
    $_toast_queue[] = ['msg' => trim($_GET['error']), 'type' => 'error'];
}
if (!empty($_toast_queue)):
?>
<script>
(function () {
    var items = <?= json_encode($_toast_queue, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) ?>;
    if (window.showToast && Array.isArray(items)) {
        items.forEach(function (t, idx) {
            setTimeout(function () { window.showToast(t.msg, t.type); }, idx * 180);
        });
    }
})();
</script>
<?php endif; ?>
