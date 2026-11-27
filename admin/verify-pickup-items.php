<?php
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/auth.php';
requireRole('admin');
$admin = currentUser();
$pickupId = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT) ?: (filter_input(INPUT_POST, 'pickup_id', FILTER_VALIDATE_INT) ?: 0);
$connection = db();
$pickupStmt = $connection->prepare('SELECT p.id, p.user_id, p.reference_number, p.status, p.customer_name, p.contact_number, p.pickup_address, p.description, u.full_name, u.email, u.mobile_number FROM pickup_requests p JOIN users u ON u.id = p.user_id WHERE p.id = ? LIMIT 1');
$pickupStmt->bind_param('i', $pickupId);
$pickupStmt->execute();
$pickup = $pickupStmt->get_result()->fetch_assoc();
$pickupStmt->close();
if (!$pickup) { setFlash('error', 'Pickup request not found.'); redirect('admin/pickups.php'); }

$officialRates = officialEcoPointRates();
$rates = $officialRates;

$normalizeCategory = static function (string $category): string {
    $category = trim($category);
    $aliases = [
        'Mobile Phone' => 'Phone', 'Mobile Phones' => 'Phone', 'Mobile phones' => 'Phone',
        'Charger' => 'Charger', 'Chargers' => 'Charger', 'Chargers and cables' => 'Charger',
        'Battery' => 'Battery', 'Batteries' => 'Battery',
        'Earphone' => 'Earphones', 'Earphones' => 'Earphones',
        'Motherboard' => 'Motherboard', 'Keyboard' => 'Keyboard', 'Mouse' => 'Mouse',
        'Phone' => 'Phone'
    ];
    return $aliases[$category] ?? $category;
};

$requestedStmt = $connection->prepare('SELECT item_category, quantity, notes FROM pickup_items WHERE pickup_request_id = ? ORDER BY id');
$requestedStmt->bind_param('i', $pickupId);
$requestedStmt->execute();
$requestedRows = $requestedStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$requestedStmt->close();
$requestedItems = [];
foreach ($requestedRows as $row) {
    $category = $normalizeCategory((string) $row['item_category']);
    if (!isset($rates[$category]) && $category !== 'Other') continue;
    $quantity = max(0, (int) $row['quantity']);
    if (!isset($requestedItems[$category])) $requestedItems[$category] = ['category' => $category, 'quantity' => 0, 'notes' => []];
    $requestedItems[$category]['quantity'] += $quantity;
    if (trim((string) $row['notes']) !== '') $requestedItems[$category]['notes'][] = trim((string) $row['notes']);
}
$requestedItems = array_values($requestedItems);

$existingStmt = $connection->prepare('SELECT id, total_points, phone_value_total, created_at FROM pickup_verifications WHERE pickup_request_id = ? LIMIT 1');
$existingStmt->bind_param('i', $pickupId);
$existingStmt->execute();
$verification = $existingStmt->get_result()->fetch_assoc();
$existingStmt->close();
$transactionOpen = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        if ($pickup['status'] !== 'Collected') throw new RuntimeException('Only a collected pickup can have its received items verified.');
        if ($verification) throw new RuntimeException('Received items for this pickup have already been verified.');
        if (!$requestedItems) throw new RuntimeException('This pickup has no declared items to verify.');

        $submittedCategories = $_POST['category'] ?? [];
        $submittedQuantities = $_POST['quantity'] ?? [];
        $submittedConditions = $_POST['condition_notes'] ?? [];
        if (!is_array($submittedCategories) || !is_array($submittedQuantities) || !is_array($submittedConditions)) throw new RuntimeException('The submitted verification form is invalid.');
        if (count($submittedCategories) !== count($requestedItems)) throw new RuntimeException('The verified item list must match the customer-declared items.');

        $items = [];
        $totalPoints = 0;
        foreach ($requestedItems as $index => $requested) {
            $category = trim((string) ($submittedCategories[$index] ?? ''));
            if ($category !== $requested['category']) throw new RuntimeException('Only the customer-declared items may be verified.');
            $quantityRaw = trim((string) ($submittedQuantities[$index] ?? ''));
            if (!ctype_digit($quantityRaw) || (int) $quantityRaw < 0 || (int) $quantityRaw > 10000) throw new RuntimeException('Received quantities must be whole numbers from 0 to 10,000.');
            $quantity = (int) $quantityRaw;
            if ($quantity > (int) $requested['quantity']) throw new RuntimeException('Received quantity cannot exceed the requested quantity for ' . $category . '.');
            $rate = (int) ($rates[$category] ?? 0);
            $subtotal = $quantity * $rate;
            if ($totalPoints > 2000000000 - $subtotal) throw new RuntimeException('The item total is too large to process.');
            $totalPoints += $subtotal;
            $condition = trim((string) ($submittedConditions[$index] ?? ''));
            if (mb_strlen($condition) > 1000) throw new RuntimeException('Item condition or notes must be 1,000 characters or fewer.');
            $items[] = ['category' => $category, 'quantity' => $quantity, 'rate' => $rate, 'subtotal' => $subtotal, 'condition' => $condition === '' ? null : $condition];
        }

        $connection->begin_transaction();
        $transactionOpen = true;
        $lock = $connection->prepare('SELECT status FROM pickup_requests WHERE id = ? FOR UPDATE');
        $lock->bind_param('i', $pickupId); $lock->execute();
        $lockedPickup = $lock->get_result()->fetch_assoc(); $lock->close();
        if (!$lockedPickup || $lockedPickup['status'] !== 'Collected') throw new RuntimeException('Pickup status changed. Verify items only while status is Collected.');
        $insertVerification = $connection->prepare('INSERT INTO pickup_verifications (pickup_request_id, verified_by, total_points, phone_value_total) VALUES (?, ?, ?, 0)');
        $adminId = (int) $admin['id'];
        $insertVerification->bind_param('iii', $pickupId, $adminId, $totalPoints);
        $insertVerification->execute();
        $verificationId = (int) $insertVerification->insert_id;
        $insertVerification->close();
        $insertItem = $connection->prepare('INSERT INTO pickup_verified_items (verification_id, item_category, quantity, points_per_piece, subtotal_points, monetary_value_per_piece, condition_notes) VALUES (?, ?, ?, ?, ?, 0, ?)');
        foreach ($items as $item) {
            $insertItem->bind_param('isiiis', $verificationId, $item['category'], $item['quantity'], $item['rate'], $item['subtotal'], $item['condition']);
            $insertItem->execute();
        }
        $insertItem->close();
        logAdminAction((int) $admin['id'], 'Collected e-waste verified', 'Pickup ' . $pickup['reference_number'] . ' verification #' . $verificationId . ': ' . count($items) . ' declared item rows, ' . $totalPoints . ' eligible points');
        createNotification((int) $pickup['user_id'], 'Collected items verified', $totalPoints . ' points are awaiting pickup completion for verified items from ' . $pickup['reference_number'] . '.', 'info', $pickupId);
        $connection->commit();
        $transactionOpen = false;
        setFlash('success', 'Received items verified. ' . $totalPoints . ' points will be awarded once an administrator completes this pickup.');
        redirect('admin/pickups.php');
    } catch (RuntimeException $exception) {
        if ($transactionOpen) $connection->rollback();
        setFlash('error', $exception->getMessage());
    } catch (Throwable $exception) {
        if ($transactionOpen) $connection->rollback();
        error_log('EcoLoop item verification failed: ' . $exception->getMessage());
        setFlash('error', 'Items could not be verified. Please try again.');
    }
}

$verifiedItems = [];
if ($verification) {
    $verifiedStmt = $connection->prepare('SELECT item_category, quantity, points_per_piece, subtotal_points, monetary_value_per_piece, condition_notes FROM pickup_verified_items WHERE verification_id = ? ORDER BY id');
    $verifiedStmt->bind_param('i', $verification['id']); $verifiedStmt->execute();
    $verifiedItems = $verifiedStmt->get_result()->fetch_all(MYSQLI_ASSOC); $verifiedStmt->close();
}
$pageTitle = 'Verify Received E-Waste | Eco-Loop';
require __DIR__ . '/../includes/header.php';
?>
<div class="dashboard-shell"><?php require __DIR__.'/../includes/navigation.php';?><main class="main-content">
    <?php renderBackButton('admin/pickups.php', 'Back'); ?>
    <div class="page-header"><div><span class="eyebrow">Admin · Pickup verification</span><h1>Verify received items</h1><p><?php echo e($pickup['reference_number']); ?> · Status: <?php echo e($pickup['status']); ?></p><p><strong>Customer:</strong> <?php echo e($pickup['customer_name'] ?: $pickup['full_name']); ?> · <?php echo e($pickup['contact_number'] ?: $pickup['mobile_number']); ?><br><strong>Address:</strong> <?php echo e($pickup['pickup_address']); ?></p></div></div>
    <?php if ($verification): ?><section class="content-card"><h2>Items already verified</h2><p><strong><?php echo (int) $verification['total_points']; ?> points eligible on pickup completion</strong></p><ul><?php foreach ($verifiedItems as $item): ?><li><?php echo e($item['item_category']); ?> × <?php echo (int) $item['quantity']; ?> · <?php echo (int) $item['points_per_piece']; ?> points each · <?php echo (int) $item['subtotal_points']; ?> points</li><?php endforeach; ?></ul></section>
    <?php elseif ($pickup['status'] === 'Collected'): ?><section class="content-card"><p>Record the actual quantity received for each customer-declared item. A quantity of zero means the item was not received. EcoPoints are credited only when an administrator completes this pickup.</p><div id="item-rate-data" data-rates="<?php echo e(json_encode($rates, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)); ?>"></div>
        <?php if (!$requestedItems): ?><div class="empty-state"><h2>No declared items found</h2><p>This pickup request does not contain any item categories.</p></div>
        <?php else: ?><form method="post" id="verify-items-form"><?php echo csrf_field(); ?><input type="hidden" name="pickup_id" value="<?php echo (int) $pickupId; ?>"><div id="verified-item-rows" class="verified-item-table full-span"><?php foreach ($requestedItems as $index => $item): $category = $item['category']; $requestedQuantity = (int) $item['quantity']; $rate = (int) ($rates[$category] ?? 0); ?><div class="verified-item-row"><input type="hidden" name="category[]" value="<?php echo e($category); ?>"><div class="verified-item-field"><span class="verified-item-label">Item</span><strong><?php echo e($category); ?></strong><?php if ($category === 'Other' && !empty($item['notes'])): ?><br><small><?php echo e(implode('; ', $item['notes'])); ?></small><?php endif; ?></div><div class="verified-item-field"><span class="verified-item-label">Requested Quantity</span><strong><?php echo $requestedQuantity; ?></strong></div><div class="verified-item-field"><label for="received-<?php echo $index; ?>">Received Quantity</label><input id="received-<?php echo $index; ?>" type="number" name="quantity[]" min="0" max="<?php echo $requestedQuantity; ?>" value="<?php echo $requestedQuantity; ?>" required></div><div class="verified-item-field"><label for="condition-<?php echo $index; ?>">Condition Note <span class="muted-text">(optional)</span></label><input id="condition-<?php echo $index; ?>" type="text" name="condition_notes[]" maxlength="1000" placeholder="Condition / notes"></div><div class="verified-item-field verified-item-points"><span class="verified-item-label">Points</span><strong class="row-subtotal" data-rate="<?php echo $rate; ?>"><?php echo $requestedQuantity * $rate; ?> points</strong></div></div><?php endforeach; ?></div><div class="content-card full-span"><p>EcoPoints total: <strong id="verified-point-total">0</strong></p></div><div class="form-actions full-span"><button class="btn btn-primary" type="submit">Save Received E-Waste Verification</button></div></form><?php endif; ?>
    </section>
    <?php else: ?><section class="content-card empty-state"><h2>Pickup not ready for item verification</h2><p>Only requests in Collected status can be verified.</p></section><?php endif; ?>
</main></div>
<script>
document.addEventListener('DOMContentLoaded',function(){
 const rows=document.getElementById('verified-item-rows'); if(!rows)return;
 function recalc(){let points=0;rows.querySelectorAll('.verified-item-row').forEach(function(row){const quantity=Math.max(0,Number(row.querySelector('[name="quantity[]"]')?.value)||0);const subtotal=quantity*(Number(row.querySelector('.row-subtotal')?.dataset.rate)||0);const subtotalLabel=row.querySelector('.row-subtotal');if(subtotalLabel)subtotalLabel.textContent=subtotal+' points';points+=subtotal;});const total=document.getElementById('verified-point-total');if(total)total.textContent=String(points);}
 rows.querySelectorAll('[name="quantity[]"]').forEach(function(input){input.addEventListener('input',recalc);});recalc();
});
</script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
