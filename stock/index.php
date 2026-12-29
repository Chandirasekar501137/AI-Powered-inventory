<?php

declare(strict_types=1);

session_start();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/functions.php';

$page = $_GET['page'] ?? 'dashboard';
$action = $_POST['action'] ?? '';

try {
    if ($action === 'save_item') {
        $statement = db()->prepare('INSERT INTO items (item_code,item_name,item_type,mrp,gst_percent,stock_qty,reorder_level) VALUES (?,?,?,?,?,?,?)');
        $statement->execute([$_POST['item_code'], $_POST['item_name'], $_POST['item_type'], $_POST['mrp'], $_POST['gst_percent'], $_POST['stock_qty'], $_POST['reorder_level'] ?: 10]);
        redirect('items', 'Item added successfully.');
    }

    if ($action === 'save_vendor') {
        $statement = db()->prepare('INSERT INTO vendors (vendor_name,vendor_type,contact_no,email,contact_person,address) VALUES (?,?,?,?,?,?)');
        $statement->execute([$_POST['vendor_name'], $_POST['vendor_type'], $_POST['contact_no'], $_POST['email'], $_POST['contact_person'], $_POST['address']]);
        redirect('vendors', 'Vendor added successfully.');
    }

    if ($action === 'save_settings') {
        foreach (['gmail_enabled', 'gmail_email', 'gmail_app_password'] as $key) {
            $value = $key === 'gmail_enabled' ? (isset($_POST[$key]) ? '1' : '0') : ($_POST[$key] ?? '');
            db()->prepare('INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)')->execute([$key, $value]);
        }
        redirect('settings', 'Gmail settings saved.');
    }

    if ($action === 'save_issue') {
        $itemId = (int) $_POST['item_id'];
        $quantity = max(1, (int) $_POST['quantity']);
        if ((int) scalar('SELECT stock_qty FROM items WHERE id = ?', [$itemId]) < $quantity) {
            redirect('stock_issue', 'Not enough stock available for this issue.', 'danger');
        }
        db()->beginTransaction();
        db()->prepare('UPDATE items SET stock_qty = stock_qty - ? WHERE id = ?')->execute([$quantity, $itemId]);
        db()->prepare('INSERT INTO stock_movements (item_id,movement_type,quantity,party_name,party_mobile,reference_no) VALUES (?,"Issue",?,?,?,?)')->execute([$itemId, $quantity, $_POST['party_name'], $_POST['party_mobile'], 'ISS-' . date('YmdHis')]);
        db()->commit();
        redirect('stock_issue', 'Stock issued and inventory updated.');
    }

    if ($action === 'receive_po') {
        $poId = (int) $_POST['po_id'];
        db()->beginTransaction();
        $purchaseOrder = query('SELECT po.*, v.vendor_name FROM purchase_orders po JOIN vendors v ON v.id=po.vendor_id WHERE po.id = ? FOR UPDATE', [$poId])[0] ?? null;
        if (!$purchaseOrder) {
            throw new RuntimeException('Purchase order not found.');
        }
        if ($purchaseOrder['status'] === 'Received') {
            db()->rollBack();
            redirect('po_stock_entry', 'This purchase order has already been entered into stock.', 'warning');
        }

        $orderItems = query('SELECT poi.item_id, poi.quantity FROM purchase_order_items poi WHERE poi.purchase_order_id = ?', [$poId]);
        if (!$orderItems) {
            throw new RuntimeException('This purchase order has no items.');
        }
        foreach ($orderItems as $orderItem) {
            db()->prepare('UPDATE items SET stock_qty = stock_qty + ? WHERE id = ?')->execute([(int) $orderItem['quantity'], (int) $orderItem['item_id']]);
            db()->prepare('INSERT INTO stock_movements (item_id,movement_type,quantity,party_name,reference_no) VALUES (?,"Entry",?,?,?)')->execute([(int) $orderItem['item_id'], (int) $orderItem['quantity'], $purchaseOrder['vendor_name'], $purchaseOrder['po_number']]);
        }
        db()->prepare('UPDATE purchase_orders SET status = "Received" WHERE id = ?')->execute([$poId]);
        db()->commit();
        redirect('po_stock_entry', "{$purchaseOrder['po_number']} entered into stock successfully.");
    }

    if ($action === 'save_po') {
        $vendorId = (int) $_POST['vendor_id'];
        $itemIds = $_POST['item_id'] ?? [];
        $quantities = $_POST['quantity'] ?? [];
        if (!$vendorId || !$itemIds) {
            redirect('purchase_orders', 'Select a vendor and at least one item.', 'danger');
        }
        $vendor = query('SELECT * FROM vendors WHERE id = ?', [$vendorId])[0];
        $poNumber = 'PO-' . date('YmdHis');
        db()->beginTransaction();
        $total = 0;
        foreach ($itemIds as $index => $itemId) {
            $quantity = max(1, (int) ($quantities[$index] ?? 1));
            $item = query('SELECT * FROM items WHERE id = ?', [(int) $itemId])[0];
            $total += $quantity * (float) $item['mrp'];
        }
        db()->prepare('INSERT INTO purchase_orders (po_number,vendor_id,status,total_amount) VALUES (?,?,"Draft",?)')->execute([$poNumber, $vendorId, $total]);
        $poId = (int) db()->lastInsertId();
        foreach ($itemIds as $index => $itemId) {
            $quantity = max(1, (int) ($quantities[$index] ?? 1));
            $item = query('SELECT mrp FROM items WHERE id = ?', [(int) $itemId])[0];
            db()->prepare('INSERT INTO purchase_order_items (purchase_order_id,item_id,quantity,unit_price) VALUES (?,?,?,?)')->execute([$poId, (int) $itemId, $quantity, $item['mrp']]);
        }
        db()->commit();
        $emailBody = "Purchase Order {$poNumber}\n\nDear {$vendor['contact_person']},\nPlease process the attached order request. Total value: ₹" . number_format($total, 2) . "\n\nRegards,\nInventory Desk";
        $emailError = sendVendorEmail($vendor, "Purchase Order {$poNumber}", $emailBody);
        if ($emailError === null) {
            db()->prepare('UPDATE purchase_orders SET status = "Sent" WHERE id = ?')->execute([$poId]);
            redirect('purchase_orders', "{$poNumber} created and emailed to the vendor.");
        }
        redirect('purchase_orders', "{$poNumber} saved as Draft, but the vendor email was not sent: {$emailError}", 'warning');
    }

    if ($action === 'save_ai_po') {
        $_POST['action'] = 'save_po';
        $lowStock = query('SELECT id FROM items WHERE stock_qty < reorder_level ORDER BY stock_qty');
        $_POST['item_id'] = array_column($lowStock, 'id');
        $_POST['quantity'] = array_map(static fn ($row) => max(1, (int) $row['reorder_level'] - (int) $row['stock_qty']), query('SELECT reorder_level,stock_qty FROM items WHERE stock_qty < reorder_level ORDER BY stock_qty'));
        $action = 'save_po';
        $vendorId = (int) $_POST['vendor_id'];
        if ($vendorId && $_POST['item_id']) {
            $vendor = query('SELECT * FROM vendors WHERE id = ?', [$vendorId])[0];
            $poNumber = 'AI-' . date('YmdHis');
            db()->beginTransaction();
            $total = 0;
            db()->prepare('INSERT INTO purchase_orders (po_number,vendor_id,status,total_amount) VALUES (?,?,"Draft",0)')->execute([$poNumber, $vendorId]);
            $poId = (int) db()->lastInsertId();
            foreach ($_POST['item_id'] as $index => $itemId) {
                $item = query('SELECT * FROM items WHERE id = ?', [(int) $itemId])[0];
                $quantity = (int) $_POST['quantity'][$index];
                $total += $quantity * (float) $item['mrp'];
                db()->prepare('INSERT INTO purchase_order_items (purchase_order_id,item_id,quantity,unit_price) VALUES (?,?,?,?)')->execute([$poId, (int) $itemId, $quantity, $item['mrp']]);
            }
            db()->prepare('UPDATE purchase_orders SET total_amount=? WHERE id=?')->execute([$total, $poId]);
            db()->commit();
            $emailError = sendVendorEmail($vendor, "AI Purchase Order {$poNumber}", "AI replenishment order {$poNumber} created for {$vendor['vendor_name']}. Total: ₹" . number_format($total, 2));
            if ($emailError === null) {
                db()->prepare('UPDATE purchase_orders SET status = "Sent" WHERE id = ?')->execute([$poId]);
                redirect('ai_purchase_order', "{$poNumber} created and emailed to the vendor.");
            }
            redirect('ai_purchase_order', "{$poNumber} saved as Draft, but the vendor email was not sent: {$emailError}", 'warning');
        }
        redirect('ai_purchase_order', 'Select a vendor before sending the replenishment order.', 'danger');
    }
} catch (Throwable $exception) {
    if (db()->inTransaction()) db()->rollBack();
    $_SESSION['flash'] = ['message' => 'Action could not be completed: ' . $exception->getMessage(), 'type' => 'danger'];
}

$flash = flash();
$items = query('SELECT * FROM items ORDER BY item_name');
$vendors = query('SELECT * FROM vendors ORDER BY vendor_name');
$lowStockItems = query('SELECT * FROM items WHERE stock_qty < reorder_level ORDER BY stock_qty');
$movements = query('SELECT sm.*, i.item_name, i.item_code FROM stock_movements sm JOIN items i ON i.id=sm.item_id ORDER BY sm.created_at DESC LIMIT 50');
$orders = query('SELECT po.*, v.vendor_name FROM purchase_orders po JOIN vendors v ON v.id=po.vendor_id ORDER BY po.created_at DESC');
$poItems = query('SELECT poi.purchase_order_id, poi.quantity, i.item_name, i.item_code FROM purchase_order_items poi JOIN items i ON i.id=poi.item_id ORDER BY poi.id');
$poItemsByOrder = [];
foreach ($poItems as $poItem) {
    $poItemsByOrder[$poItem['purchase_order_id']][] = $poItem;
}
$dashboard = [
    'items' => (int) scalar('SELECT COUNT(*) FROM items'),
    'vendors' => (int) scalar('SELECT COUNT(*) FROM vendors'),
    'low' => count($lowStockItems),
    'issued' => (int) scalar('SELECT COALESCE(SUM(quantity),0) FROM stock_movements WHERE movement_type="Issue" AND DATE(created_at)=CURDATE()'),
];
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= e(pageTitle($page)) ?> | StockPilot</title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="assets/css/style.css" rel="stylesheet">
</head>
<body>
<div class="app-shell">
    <aside class="sidebar" id="sidebar">
        <div class="brand"><span class="brand-mark"><i class="bi bi-box-seam"></i></span><span>StockPilot<small>Intelligence Suite</small></span></div>
        <div class="nav-label">Workspace</div>
        <nav>
            <a class="nav-link <?= $page === 'dashboard' ? 'active' : '' ?>" href="index.php"><i class="bi bi-grid-1x2-fill"></i> Overview</a>
            <a class="nav-link <?= $page === 'items' ? 'active' : '' ?>" href="?page=items"><i class="bi bi-tags-fill"></i> Item Master</a>
            <a class="nav-link <?= $page === 'vendors' ? 'active' : '' ?>" href="?page=vendors"><i class="bi bi-buildings-fill"></i> Vendor Master</a>
            <a class="nav-link <?= $page === 'purchase_orders' ? 'active' : '' ?>" href="?page=purchase_orders"><i class="bi bi-receipt-cutoff"></i> Purchase Orders</a>
            <a class="nav-link <?= $page === 'po_stock_entry' ? 'active' : '' ?>" href="?page=po_stock_entry"><i class="bi bi-box-arrow-in-down"></i> PO Stock Entry</a>
            <a class="nav-link <?= $page === 'ai_purchase_order' ? 'active' : '' ?>" href="?page=ai_purchase_order"><i class="bi bi-stars"></i> AI Purchase Order <span class="nav-badge">AI</span></a>
        </nav>
        <div class="nav-label">Inventory</div>
        <nav>
            <a class="nav-link <?= $page === 'stock_status' ? 'active' : '' ?>" href="?page=stock_status"><i class="bi bi-bar-chart-fill"></i> Stock Status</a>
            <a class="nav-link <?= $page === 'stock_issue' ? 'active' : '' ?>" href="?page=stock_issue"><i class="bi bi-box-arrow-up-right"></i> Stock Issue</a>
            <a class="nav-link <?= $page === 'stock_movement' ? 'active' : '' ?>" href="?page=stock_movement"><i class="bi bi-arrow-left-right"></i> Stock Movement</a>
        </nav>
        <div class="sidebar-bottom"><a class="nav-link <?= $page === 'settings' ? 'active' : '' ?>" href="?page=settings"><i class="bi bi-sliders2"></i> Settings</a><div class="user-chip"><span>AD</span><div><strong>Admin Desk</strong><small>Operations</small></div><i class="bi bi-three-dots"></i></div></div>
    </aside>
    <main class="main-content">
        <header class="topbar"><button class="mobile-toggle" onclick="document.getElementById('sidebar').classList.toggle('open')"><i class="bi bi-list"></i></button><div><div class="eyebrow">Operations center / <?= e(pageTitle($page)) ?></div><h1><?= e(pageTitle($page)) ?></h1></div><div class="top-actions"><div class="date-pill"><i class="bi bi-calendar3"></i> <?= date('D, d M Y') ?></div><button class="icon-btn"><i class="bi bi-bell"></i><span></span></button></div></header>
        <div class="content-wrap">
            <?php if ($flash): ?><div class="alert alert-<?= e($flash['type']) ?> alert-dismissible fade show shadow-sm" role="alert"><?= e($flash['message']) ?><button type="button" class="btn-close" data-bs-dismiss="alert"></button></div><?php endif; ?>
            <?php if ($page === 'dashboard'): ?>
                <section class="hero-panel"><div><span class="status-dot"></span><span class="hero-kicker">SYSTEM INTELLIGENCE · LIVE</span><h2>Good morning, Admin.<br><em>Your inventory is thinking ahead.</em></h2><p>Monitor stock health, automate replenishment and keep every purchase decision grounded in live data.</p><a href="?page=ai_purchase_order" class="btn btn-light btn-sm px-3">Review AI recommendations <i class="bi bi-arrow-up-right ms-2"></i></a></div><div class="hero-visual"><div class="orbit orbit-one"></div><div class="orbit orbit-two"></div><i class="bi bi-graph-up-arrow"></i></div></section>
                <div class="stat-grid"><div class="stat-card"><div class="stat-icon teal"><i class="bi bi-box-seam"></i></div><span>Total items</span><strong><?= $dashboard['items'] ?></strong><small class="trend-up"><i class="bi bi-arrow-up"></i> Live catalog</small></div><div class="stat-card"><div class="stat-icon amber"><i class="bi bi-exclamation-triangle"></i></div><span>Needs attention</span><strong><?= $dashboard['low'] ?></strong><small class="trend-down">Below reorder point</small></div><div class="stat-card"><div class="stat-icon blue"><i class="bi bi-buildings"></i></div><span>Active vendors</span><strong><?= $dashboard['vendors'] ?></strong><small class="trend-up"><i class="bi bi-check2"></i> Connected</small></div><div class="stat-card"><div class="stat-icon coral"><i class="bi bi-box-arrow-up-right"></i></div><span>Issued today</span><strong><?= $dashboard['issued'] ?></strong><small class="muted-label">Units dispatched</small></div></div>
                <div class="section-heading"><div><span class="section-kicker">ACTION CENTER</span><h3>What needs your attention</h3></div><a href="?page=stock_status" class="text-link">View all inventory <i class="bi bi-arrow-right"></i></a></div>
                <div class="attention-grid"><div class="panel attention-main"><div class="panel-head"><div><h4>Low stock signals</h4><p>Items approaching their reorder threshold</p></div><span class="count-pill warning"><?= count($lowStockItems) ?> alerts</span></div><?php if (!$lowStockItems): ?><div class="empty-state">All stock levels are healthy.</div><?php else: foreach (array_slice($lowStockItems, 0, 4) as $item): ?><div class="stock-row"><div class="item-avatar"><?= e(strtoupper(substr($item['item_name'], 0, 1))) ?></div><div class="item-info"><strong><?= e($item['item_name']) ?></strong><small><?= e($item['item_code']) ?> · <?= e($item['item_type']) ?></small></div><div class="stock-meter"><div class="meter-track"><span style="width: <?= min(100, ($item['stock_qty'] / max(1, $item['reorder_level'])) * 100) ?>%"></span></div><small><?= (int) $item['stock_qty'] ?> / <?= (int) $item['reorder_level'] ?> units</small></div><span class="badge-soft danger">Reorder</span></div><?php endforeach; endif; ?><a href="?page=ai_purchase_order" class="panel-footer-link">Create AI purchase order <i class="bi bi-stars"></i></a></div><div class="panel quick-panel"><div class="panel-head"><div><h4>Quick actions</h4><p>Common operations</p></div></div><a href="?page=purchase_orders&new=1" class="quick-action"><span class="quick-icon purple"><i class="bi bi-plus-lg"></i></span><div><strong>New purchase order</strong><small>Order from a vendor</small></div><i class="bi bi-chevron-right"></i></a><a href="?page=stock_issue" class="quick-action"><span class="quick-icon orange"><i class="bi bi-box-arrow-up-right"></i></span><div><strong>Issue stock</strong><small>Dispatch inventory</small></div><i class="bi bi-chevron-right"></i></a><a href="?page=items" class="quick-action"><span class="quick-icon green"><i class="bi bi-tag"></i></span><div><strong>Add new item</strong><small>Update item master</small></div><i class="bi bi-chevron-right"></i></a></div></div>
            <?php elseif ($page === 'items'): ?>
                <div class="page-toolbar"><div><p class="page-intro">Manage your catalog, pricing and replenishment thresholds.</p></div><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#itemModal"><i class="bi bi-plus-lg"></i> Add item</button></div><div class="panel table-panel"><div class="panel-head"><h4>All items <span class="count-pill"><?= count($items) ?></span></h4><div class="table-search"><i class="bi bi-search"></i><input placeholder="Search items..."></div></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Item</th><th>Type</th><th>MRP</th><th>GST</th><th>Stock</th><th>Reorder at</th><th></th></tr></thead><tbody><?php foreach ($items as $item): ?><tr><td><strong><?= e($item['item_name']) ?></strong><small class="d-block text-muted"><?= e($item['item_code']) ?></small></td><td><span class="type-label"><?= e($item['item_type']) ?></span></td><td>₹<?= number_format((float) $item['mrp'], 2) ?></td><td><?= e($item['gst_percent']) ?>%</td><td><span class="stock-number <?= $item['stock_qty'] < $item['reorder_level'] ? 'critical' : '' ?>"><?= (int) $item['stock_qty'] ?></span> units</td><td><?= (int) $item['reorder_level'] ?></td><td><button class="icon-btn"><i class="bi bi-three-dots"></i></button></td></tr><?php endforeach; ?></tbody></table></div></div>
                <div class="modal fade" id="itemModal" tabindex="-1"><div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content"><form method="post"><input type="hidden" name="action" value="save_item"><div class="modal-header"><h5>Add item</h5><button class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><div class="row g-3"><div class="col-md-4"><label>Item code</label><input name="item_code" class="form-control" required placeholder="STN-003"></div><div class="col-md-8"><label>Item name</label><input name="item_name" class="form-control" required></div><div class="col-md-4"><label>Item type</label><select name="item_type" class="form-select"><option>Stationary</option><option>Food</option><option>Others</option></select></div><div class="col-md-4"><label>MRP</label><input name="mrp" type="number" step="0.01" class="form-control" required></div><div class="col-md-4"><label>GST %</label><input name="gst_percent" type="number" step="0.01" class="form-control" value="18"></div><div class="col-md-6"><label>Opening stock</label><input name="stock_qty" type="number" class="form-control" value="0"></div><div class="col-md-6"><label>Reorder level</label><input name="reorder_level" type="number" class="form-control" value="10"></div></div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save item</button></div></form></div></div></div>
            <?php elseif ($page === 'vendors'): ?>
                <div class="page-toolbar"><p class="page-intro">Keep vendor contacts ready for faster, automated buying.</p><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#vendorModal"><i class="bi bi-plus-lg"></i> Add vendor</button></div><div class="vendor-grid"><?php foreach ($vendors as $vendor): ?><div class="vendor-card"><div class="vendor-top"><div class="vendor-avatar"><?= e(strtoupper(substr($vendor['vendor_name'],0,2))) ?></div><span class="badge-soft success">Active</span></div><h4><?= e($vendor['vendor_name']) ?></h4><small class="text-muted"><?= e($vendor['vendor_type']) ?></small><div class="vendor-detail"><i class="bi bi-person"></i><?= e($vendor['contact_person']) ?></div><div class="vendor-detail"><i class="bi bi-telephone"></i><?= e($vendor['contact_no']) ?></div><div class="vendor-detail"><i class="bi bi-envelope"></i><?= e($vendor['email']) ?></div></div><?php endforeach; ?></div><div class="modal fade" id="vendorModal" tabindex="-1"><div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content"><form method="post"><input type="hidden" name="action" value="save_vendor"><div class="modal-header"><h5>Add vendor</h5><button class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><div class="row g-3"><div class="col-md-7"><label>Vendor name</label><input name="vendor_name" class="form-control" required></div><div class="col-md-5"><label>Vendor type</label><input name="vendor_type" class="form-control" required placeholder="Manufacturer"></div><div class="col-md-6"><label>Contact person</label><input name="contact_person" class="form-control" required></div><div class="col-md-6"><label>Contact no</label><input name="contact_no" class="form-control" required></div><div class="col-md-6"><label>Email ID</label><input name="email" type="email" class="form-control" required></div><div class="col-md-6"><label>Address</label><textarea name="address" class="form-control" rows="2" required></textarea></div></div></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary">Save vendor</button></div></form></div></div></div>
            <?php elseif ($page === 'purchase_orders'): ?>
                <div class="page-toolbar"><p class="page-intro">Create and send purchase orders directly to your vendors.</p><button class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#poModal"><i class="bi bi-plus-lg"></i> Add PO</button></div><div class="panel table-panel"><div class="panel-head"><h4>Purchase orders <span class="count-pill"><?= count($orders) ?></span></h4><span class="muted-label">Latest first</span></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>PO number</th><th>Vendor</th><th>Created</th><th>Amount</th><th>Status</th></tr></thead><tbody><?php foreach ($orders as $order): ?><tr><td><strong><?= e($order['po_number']) ?></strong></td><td><?= e($order['vendor_name']) ?></td><td><?= date('d M Y, H:i', strtotime($order['created_at'])) ?></td><td>₹<?= number_format((float) $order['total_amount'], 2) ?></td><td><span class="badge-soft <?= $order['status'] === 'Sent' ? 'success' : 'warning' ?>"><?= e($order['status']) ?></span></td></tr><?php endforeach; if (!$orders): ?><tr><td colspan="5" class="empty-state">No purchase orders yet.</td></tr><?php endif; ?></tbody></table></div></div><div class="modal fade" id="poModal" tabindex="-1"><div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content"><form method="post"><input type="hidden" name="action" value="save_po"><div class="modal-header"><h5>Create purchase order</h5><button class="btn-close" data-bs-dismiss="modal"></button></div><div class="modal-body"><label>Vendor</label><select name="vendor_id" class="form-select mb-3" required><option value="">Select vendor</option><?php foreach ($vendors as $vendor): ?><option value="<?= $vendor['id'] ?>"><?= e($vendor['vendor_name']) ?> · <?= e($vendor['contact_person']) ?></option><?php endforeach; ?></select><label>Items and quantities</label><?php foreach ($items as $item): ?><div class="order-line"><div class="form-check"><input class="form-check-input" type="checkbox" name="item_id[]" value="<?= $item['id'] ?>" id="item<?= $item['id'] ?>"><label for="item<?= $item['id'] ?>"><?= e($item['item_name']) ?> <small>(<?= e($item['item_code']) ?>)</small></label></div><input class="form-control qty-input" type="number" name="quantity[]" value="1" min="1"></div><?php endforeach; ?></div><div class="modal-footer"><button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button><button class="btn btn-primary"><i class="bi bi-send"></i> Submit & email vendor</button></div></form></div></div></div>
            <?php elseif ($page === 'po_stock_entry'): ?>
                <div class="page-toolbar"><p class="page-intro">Receive purchased items into inventory and keep every PO traceable.</p><a href="?page=stock_movement" class="btn btn-light"><i class="bi bi-arrow-left-right"></i> View stock movement</a></div><div class="panel table-panel"><div class="panel-head"><h4>All purchase orders <span class="count-pill"><?= count($orders) ?></span></h4><span class="muted-label">Receive an order once</span></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>PO number</th><th>Vendor</th><th>Items</th><th>Created</th><th>Status</th><th></th></tr></thead><tbody><?php foreach ($orders as $order): ?><tr><td><strong><?= e($order['po_number']) ?></strong></td><td><?= e($order['vendor_name']) ?></td><td><?php foreach ($poItemsByOrder[$order['id']] ?? [] as $poItem): ?><div><?= e($poItem['item_name']) ?> <small class="text-muted">(<?= (int) $poItem['quantity'] ?>)</small></div><?php endforeach; ?></td><td><?= date('d M Y, H:i', strtotime($order['created_at'])) ?></td><td><span class="badge-soft <?= $order['status'] === 'Received' ? 'success' : 'warning' ?>"><?= e($order['status']) ?></span></td><td class="text-end"><?php if ($order['status'] === 'Received'): ?><span class="text-muted"><i class="bi bi-check2-circle"></i> Added to stock</span><?php else: ?><form method="post" class="d-inline"><input type="hidden" name="action" value="receive_po"><input type="hidden" name="po_id" value="<?= (int) $order['id'] ?>"><button class="btn btn-sm btn-primary"><i class="bi bi-box-arrow-in-down"></i> Enter as stock</button></form><?php endif; ?></td></tr><?php endforeach; if (!$orders): ?><tr><td colspan="6" class="empty-state">No purchase orders yet.</td></tr><?php endif; ?></tbody></table></div></div>
            <?php elseif ($page === 'ai_purchase_order'): ?>
                <div class="ai-banner"><div class="ai-spark"><i class="bi bi-stars"></i></div><div><span class="section-kicker">PREDICTIVE REPLENISHMENT</span><h3>Let the signals do the ordering.</h3><p>StockPilot found <?= count($lowStockItems) ?> items below their reorder point. Review the suggested quantities, select a vendor and send one consolidated order.</p></div></div><form method="post"><input type="hidden" name="action" value="save_ai_po"><div class="page-toolbar"><p class="page-intro">Suggested order quantity brings each item back to its target level.</p><div class="d-flex gap-2"><select name="vendor_id" class="form-select" required><option value="">Select vendor to notify</option><?php foreach ($vendors as $vendor): ?><option value="<?= $vendor['id'] ?>"><?= e($vendor['vendor_name']) ?></option><?php endforeach; ?></select><button class="btn btn-primary"><i class="bi bi-send"></i> Send AI order</button></div></div><div class="panel table-panel"><div class="panel-head"><h4>AI recommendations <span class="count-pill warning"><?= count($lowStockItems) ?> items</span></h4><button type="button" class="btn btn-sm btn-light" onclick="location.reload()"><i class="bi bi-arrow-clockwise"></i> Refresh signals</button></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Item</th><th>Current stock</th><th>Target level</th><th>Suggested order</th><th>Confidence</th></tr></thead><tbody><?php foreach ($lowStockItems as $item): $suggested = max(1, (int) $item['reorder_level'] - (int) $item['stock_qty']); ?><tr><td><strong><?= e($item['item_name']) ?></strong><small class="d-block text-muted"><?= e($item['item_code']) ?></small></td><td><span class="stock-number critical"><?= $item['stock_qty'] ?></span> units</td><td><?= $item['reorder_level'] ?> units</td><td><input name="quantity[]" type="number" min="1" class="form-control qty-input" value="<?= $suggested ?>"><input type="hidden" name="item_id[]" value="<?= $item['id'] ?>"></td><td><span class="confidence"><i class="bi bi-check-circle-fill"></i> High</span></td></tr><?php endforeach; if (!$lowStockItems): ?><tr><td colspan="5" class="empty-state">No recommendations right now. Your inventory is in good shape.</td></tr><?php endif; ?></tbody></table></div></div></form>
            <?php elseif ($page === 'stock_status'): ?>
                <p class="page-intro">A live view of every unit currently available in your inventory.</p><div class="panel table-panel"><div class="panel-head"><h4>Current stock <span class="count-pill"><?= count($items) ?> SKUs</span></h4></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Item</th><th>Category</th><th>Available</th><th>Health</th><th>Reorder point</th></tr></thead><tbody><?php foreach ($items as $item): $percent = min(100, ($item['stock_qty'] / max(1, $item['reorder_level'])) * 100); ?><tr><td><strong><?= e($item['item_name']) ?></strong><small class="d-block text-muted"><?= e($item['item_code']) ?></small></td><td><?= e($item['item_type']) ?></td><td><strong><?= $item['stock_qty'] ?></strong> units</td><td><div class="stock-meter wide"><div class="meter-track"><span class="<?= $percent < 100 ? 'low' : '' ?>" style="width: <?= $percent ?>%"></span></div><small><?= $percent < 100 ? 'Needs reorder' : 'Healthy' ?></small></div></td><td><?= $item['reorder_level'] ?> units</td></tr><?php endforeach; ?></tbody></table></div></div>
            <?php elseif ($page === 'stock_issue'): ?>
                <div class="page-toolbar"><p class="page-intro">Record dispatches with recipient details so every issue is traceable.</p></div><div class="split-layout"><div class="panel form-panel"><div class="panel-head"><div><h4>Issue stock</h4><p>Inventory will reduce immediately after submission.</p></div><span class="form-icon coral"><i class="bi bi-box-arrow-up-right"></i></span></div><form method="post"><input type="hidden" name="action" value="save_issue"><label>Item</label><select name="item_id" class="form-select" required><option value="">Select item</option><?php foreach ($items as $item): ?><option value="<?= $item['id'] ?>"><?= e($item['item_name']) ?> · <?= $item['stock_qty'] ?> available</option><?php endforeach; ?></select><label>Quantity</label><input name="quantity" type="number" min="1" class="form-control" required><div class="row g-3"><div class="col-md-6"><label>Issued to</label><input name="party_name" class="form-control" required placeholder="Recipient name"></div><div class="col-md-6"><label>Mobile no.</label><input name="party_mobile" class="form-control" required></div></div><button class="btn btn-primary w-100 mt-4"><i class="bi bi-check2-circle"></i> Confirm issue</button></form></div><div class="panel side-note"><span class="form-icon teal"><i class="bi bi-shield-check"></i></span><h4>Control with confidence</h4><p>Every stock issue creates an immutable movement record with the recipient and timestamp. Use Stock Movement for a complete audit trail.</p><a href="?page=stock_movement" class="text-link">View movement history <i class="bi bi-arrow-right"></i></a></div></div>
            <?php elseif ($page === 'stock_movement'): ?>
                <p class="page-intro">A chronological audit trail for every inventory entry and issue.</p><div class="panel table-panel"><div class="panel-head"><h4>Movement history <span class="count-pill"><?= count($movements) ?> records</span></h4></div><div class="table-responsive"><table class="table align-middle"><thead><tr><th>Reference</th><th>Item</th><th>Movement</th><th>Quantity</th><th>Party</th><th>Date & time</th></tr></thead><tbody><?php foreach ($movements as $movement): ?><tr><td><strong><?= e($movement['reference_no'] ?: 'SYSTEM') ?></strong></td><td><?= e($movement['item_name']) ?><small class="d-block text-muted"><?= e($movement['item_code']) ?></small></td><td><span class="movement-type <?= $movement['movement_type'] === 'Entry' ? 'entry' : 'issue' ?>"><i class="bi bi-arrow-<?= $movement['movement_type'] === 'Entry' ? 'down-left' : 'up-right' ?>"></i> <?= e($movement['movement_type']) ?></span></td><td><strong><?= $movement['quantity'] ?></strong> units</td><td><?= e($movement['party_name'] ?: 'Purchase order') ?></td><td><?= date('d M Y, H:i', strtotime($movement['created_at'])) ?></td></tr><?php endforeach; if (!$movements): ?><tr><td colspan="6" class="empty-state">No movements recorded yet.</td></tr><?php endif; ?></tbody></table></div></div>
            <?php elseif ($page === 'settings'): ?>
                <p class="page-intro">Connect Gmail to send purchase orders straight from StockPilot.</p><div class="split-layout"><div class="panel form-panel"><div class="panel-head"><div><h4>Gmail integration</h4><p>Use a Gmail app password for secure SMTP delivery.</p></div><span class="form-icon blue"><i class="bi bi-google"></i></span></div><form method="post"><input type="hidden" name="action" value="save_settings"><div class="setting-toggle"><div><strong>Enable email sending</strong><small>Allow purchase orders to notify vendors automatically</small></div><div class="form-check form-switch"><input name="gmail_enabled" class="form-check-input" type="checkbox" <?= setting('gmail_enabled') === '1' ? 'checked' : '' ?>></div></div><label>Gmail address</label><input name="gmail_email" type="email" class="form-control" value="<?= e(setting('gmail_email')) ?>" placeholder="procurement@yourcompany.com"><label>Gmail app password</label><input name="gmail_app_password" type="password" class="form-control" value="<?= e(setting('gmail_app_password')) ?>" placeholder="16-character app password"><div class="security-note"><i class="bi bi-lock-fill"></i><span>Credentials are stored in your local database. Never use your normal Gmail password.</span></div><button class="btn btn-primary mt-4">Save integration</button></form></div><div class="panel side-note"><span class="form-icon blue"><i class="bi bi-envelope-paper"></i></span><h4>How it works</h4><p>When a purchase order is submitted, StockPilot uses the vendor email saved in Vendor Master and sends the PO summary from your configured Gmail account.</p><div class="step"><b>01</b><span>Enable 2-step verification in Google</span></div><div class="step"><b>02</b><span>Create an app password</span></div><div class="step"><b>03</b><span>Save the integration here</span></div></div></div>
            <?php endif; ?>
        </div>
    </main>
</div>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script><script src="assets/js/app.js"></script>
</body></html>
